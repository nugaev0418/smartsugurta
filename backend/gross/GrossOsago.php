<?php


namespace backend\gross;
use common\models\GrossApiLog;
use RuntimeException;
use Yii;

class GrossOsago
{
    private GrossOsagoClient $http;
    private string $login;
    private string $password;
    private string $senderPinfl;
    private string $userId;
    private int    $markaId;
    private string $openaiApiKey;
    private string $responseDir;
    private int    $chatId;
    private ?string $lastCheckResponse = null;

    /** Bitta run() davomida avtorizatsiya xatosi tufayli qayta login qilishlar soni. */
    private int $reloginCount = 0;
    private const MAX_RELOGIN = 2;

    /**
     * Har bir Gross API so'rovi (vehicle, owner, passport, contract va h.k.) uchun urinishlar soni.
     * Ko'proq qayta urinish GrossOsagoJob darajasida (maxAttempts/maxRounds) bo'ladi.
     */
    private const API_TRIES = 2;

    public function __construct(array $config)
    {
        $this->http         = new GrossOsagoClient($config['cookie_file'] ?? null);
        $this->login        = $config['login'];
        $this->password     = $config['password'];
        $this->senderPinfl  = $config['sender_pinfl'];
        $this->userId       = (string) ($config['user_id'] ?? '');
        $this->markaId      = (int) ($config['marka_id'] ?? 13);
        $this->openaiApiKey = $config['openai_key'];
        $this->responseDir  = $config['response_dir'] ?? __DIR__ . '/responses';
        $this->chatId       = (int) ($config['chat_id'] ?? 0);
    }

    /**
     * Yii::$app->params['gross'] / ['openai'] dan konfiguratsiya yig'adi.
     *
     * Cookie (sessiya) fayli standart holatda `@runtime/gross/gross_cookie.txt` — manba papkasida emas
     * (serverda backend/gross/ git orqali root'ga tegishli, www-data u yerga yoza olmaydi). Navbat worker'i
     * va health/check bitta sessiyadan foydalanadi; `params['gross']['cookieFile']` bilan o'zgartirish mumkin.
     */
    public static function fromParams(int $chatId = 0, ?string $cookieFile = null): self
    {
        $grossCfg = Yii::$app->params['gross'];
        $cookieFile ??= isset($grossCfg['cookieFile'])
            ? Yii::getAlias($grossCfg['cookieFile'])
            : Yii::getAlias('@runtime/gross') . '/gross_cookie.txt';

        return new self([
            'login'        => $grossCfg['login'],
            'password'     => $grossCfg['password'],
            // senderPinfl / userId — zaxira qiymatlar: asosiylari sayt sahifasidan olinadi (senderPinfl(), userId()).
            'sender_pinfl' => $grossCfg['senderPinfl'] ?? '',
            'user_id'      => $grossCfg['userId'] ?? '',
            'marka_id'     => $grossCfg['markaId'] ?? 13,
            'openai_key'   => Yii::$app->params['openai']['apiKey'],
            'response_dir' => isset($grossCfg['responseDir'])
                ? Yii::getAlias($grossCfg['responseDir'])
                : Yii::getAlias('@runtime/gross'),
            'chat_id'      => $chatId,
            'cookie_file'  => $cookieFile,
        ]);
    }

    // ================================================================
    // PUBLIC
    // ================================================================

    /**
     * Polisa to'lovi holatini tekshiradi (avtorizatsiya bilan). Sessiya
     * tugagan bo'lsa bir marta qayta login qilib qayta so'raydi.
     */
    public function checkPayment(string $anketaId): bool
    {
        $this->ensureLoggedIn();

        $response = $this->http->checkOplata($anketaId);

        if (stripos($response, 'name="UserName"') !== false) {
            $this->clearSessionCookie();
            $this->ensureLoggedIn();
            $response = $this->http->checkOplata($anketaId);
        }

        $this->lastCheckResponse = $response;

        return trim($response) === 'SUCCESS';
    }

    /**
     * Tizim holati tekshiruvi (HealthProbe): sessiya tirikmi, aks holda login qilib ko'radi.
     * Polis yaratilmaydi. Muvaffaqiyatsiz bo'lsa exception.
     */
    public function probeSession(): void
    {
        $this->ensureLoggedIn();
    }

    /** Oxirgi checkPayment() da sayt qaytargan xom javob. */
    public function getLastCheckResponse(): ?string
    {
        return $this->lastCheckResponse;
    }

    /**
     * @return array{uuid: string, anketa_id: string, premium: int, gateway: string, payment_url: ?string, session_dir: string}
     */
    public function run(array $policyData): array
    {
        $sessionDir = $this->makeSessionDir();

        $this->ensureLoggedIn();

        $seria     = strtoupper($policyData['vehicle']['seria']);
        $number    = strtoupper($policyData['vehicle']['number']);
        $govNumber = strtoupper($policyData['vehicle']['gov_number']);

        $vehicle = $this->call('vehicle',
            fn() => $this->http->getVehicle($seria, $number, $govNumber),
            $sessionDir,
            self::API_TRIES,
            $this->cacheKey('gross_vehicle', $seria, $number, $govNumber)
        );
        if (!$vehicle) throw new RuntimeException("Vehicle ma'lumoti olinmadi");
        $vehicleResult = $vehicle['result'];


        $isOrg = (bool) $policyData['owner']['is_org'];

        if ($isOrg) {
            $ownerSection = $this->resolveOrg($vehicleResult, $sessionDir);
            $ownerPinfl   = null;
        } else {
            [$ownerSection, $ownerPinfl] = $this->resolvePerson(
                $vehicleResult,
                strtoupper($policyData['owner']['passport'] ?? ''),
                $sessionDir
            );
        }

        $drivers = [];
        if ($policyData['policy_type'] === 'limited') {
            $drivers = $this->resolveDrivers($policyData['drivers'] ?? [], $sessionDir);
        }

        $phone = $policyData['phone'];
        $this->call('phone-checker',
            fn() => $this->http->phoneNumberChecker($phone, 'osago'),
            $sessionDir,
            2 // natijasi ishlatilmaydi: ko'p urinish faqat vaqt yo'qotadi
        );

        $kbm = $isOrg ? 1.0 : $this->resolveKbm($ownerPinfl, $sessionDir);


        $contractData = $this->buildContract($policyData, $vehicleResult, $ownerSection, $drivers, $phone, $kbm);

        $contractResp = $this->call('contract',
            fn() => $this->http->createContract($contractData),
            $sessionDir
        );

        if (!$contractResp) throw new RuntimeException("Shartnoma yaratilmadi");

        $uuid     = $contractResp['uuid']       ?? ($contractResp['data']['uuid'] ?? null);
        $anketaId = (string) ($contractResp['anketa_id'] ?? '');
        $premium  = (int) ($contractResp['premium'] ?? 0);



//        $uuid     = '060162d5-2432-4137-9783-bc25061c680d';
//        $anketaId = '5574337';
//        $premium  = '320000';


        $gateway = strtoupper($policyData['payment_gateway'] ?? 'CLICK');
        if (!in_array($gateway, ['CLICK', 'PAYME'], true)) {
            throw new RuntimeException("Noma'lum to'lov turi: {$gateway}");
        }

        $epolisHtml = $this->http->openEpolisOplata($uuid, $anketaId);
        file_put_contents($sessionDir . '/epolis-oplata.html', $epolisHtml);

        if ($gateway === 'PAYME') {
            $paymentHtml = $this->http->payWithPayme($uuid, $anketaId);
        } else {
            $paymentHtml = $this->http->payWithClick($uuid, $anketaId);
        }
        file_put_contents($sessionDir . '/payment-' . strtolower($gateway) . '.html', $paymentHtml);

        return [
            'uuid'        => $uuid,
            'anketa_id'   => $anketaId,
            'premium'     => $premium,
            'gateway'     => $gateway,
            'payment_url' => $this->http->extractPaymentLink($paymentHtml),
            'session_dir' => $sessionDir,
        ];
    }

    // ================================================================
    // PRIVATE — ACCOUNT
    // ================================================================

    private function senderPinfl(): string
    {
        return $this->http->getApiConfig()['sender_pinfl'] ?? $this->senderPinfl;
    }

    /** Shartnomadagi `user_id` — Gross akkaunti raqami. Noto'g'ri qiymat yuborgandan ko'ra to'xtagan ma'qul. */
    private function userId(): string
    {
        $userId = $this->http->getApiConfig()['user_id'] ?? $this->userId;
        if ($userId === '') {
            throw new RuntimeException("Gross user_id topilmadi (sahifada ham, params['gross']['userId']da ham yo'q)");
        }

        return $userId;
    }

    // ================================================================
    // PRIVATE — SESSION / LOGIN
    // ================================================================

    private function makeSessionDir(): string
    {
        $dir = $this->responseDir . '/' . date('Y-m-d_H-i-s');
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        return $dir;
    }

    private function ensureLoggedIn(int $maxAttempts = 2): void
    {
        if ($this->isSessionAlive()) {
            return;
        }

        $this->clearSessionCookie();
        $runId = 'login-' . date('Y-m-d_H-i-s');

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $html = $this->http->openHome();

                $captchaSrc = $this->http->getCaptchaSrc($html);
                if (!$captchaSrc) throw new RuntimeException("Captcha topilmadi");

                $captchaFile = $this->http->loadCaptcha($captchaSrc);
                try {
                    $captchaCode = $this->http->solveCaptchaWithOpenAI($captchaFile, $this->openaiApiKey);
                } finally {
                    @unlink($captchaFile);
                }

                $loginResponse = $this->http->login($this->login, $this->password, $captchaCode);
            } catch (\Throwable $e) {
                $this->logLogin($runId, $attempt, false, $e->getMessage());
                throw $e;
            }

            if (stripos($loginResponse, 'name="UserName"') === false) {
                $this->logLogin($runId, $attempt, true, null);
                return;
            }

            $this->logLogin($runId, $attempt, false, "Login qabul qilinmadi (captcha noto'g'ri yoki parol xato)");

            if ($attempt < $maxAttempts) {
                sleep(random_int(2, 8));
            }
        }

        throw new RuntimeException("Login muvaffaqiyatsiz ({$maxAttempts} ta urinishdan so'ng)");
    }

    /** Javob "sessiya yo'q" ma'nosini bildiradimi (sayt turli shaklda qaytaradi). */
    private function isAuthFailure(string $body): bool
    {
        return stripos($body, 'Ошибка авторизации') !== false
            || stripos($body, '"Unauthorized"') !== false
            || stripos($body, 'name="UserName"') !== false;
    }

    private function isSessionAlive(): bool
    {
        try {
            $html = $this->http->dashboard();
            return stripos($html, 'name="UserName"') === false;
        } catch (\Throwable) {
            return false;
        }
    }

    private function clearSessionCookie(): void
    {
        $cookieFile = $this->http->getCookieFile();
        if (file_exists($cookieFile)) {
            @unlink($cookieFile) || @file_put_contents($cookieFile, '');
        }
    }

    // ================================================================
    // PRIVATE — API CALL
    // ================================================================

    /**
     * $cacheKey berilsa (vehicle/owner/company/pensioner/coefficient/driver
     * qadamlari uchun — "PRIVATE — HELPERS"dagi cacheKey() ga qarang),
     * avval Yii::$app->cache'dan tekshiriladi — bo'lsa API'ga umuman
     * so'rov yuborilmaydi. Muvaffaqiyatli ($data['error']===0) natija
     * 24 soatga shu kalit bilan keshlanadi — GrossOsagoJob qayta
     * uringanda (tsikl/round) allaqachon olingan qadamlar darhol
     * qaytadi, faqat haqiqatan muvaffaqiyatsiz bo'lgan qadam qayta
     * so'raladi. 'phone-checker' va 'contract' (mutatsiya) uchun
     * $cacheKey berilmaydi — ular hech qachon keshlanmaydi.
     *
     * $isAcceptable berilsa, $data['error']===0 bo'lsa ham javob hali
     * "to'liq" emas deb hisoblanishi mumkin — masalan driver-summary-v2
     * ba'zan error:0 bilan birga DriverInfo'ni bo'sh massiv ([]) qaytaradi
     * (o'zi xato emas, lekin litsenziya ma'lumoti yo'q). Bunday holatda
     * javob CACHE'LANMAYDI va tsikl davom etadi (xuddi error!==0'dagidek
     * qayta so'raladi) — $tries tugagach, agar hech qachon acceptable
     * bo'lmasa, oxirgi (error:0 bo'lgan, lekin to'liqsiz) javob qaytariladi,
     * chunki bu haqiqiy API xatosi emas va ariza yuborishni to'sib
     * qo'ymasligi kerak.
     */
    private function call(string $label, callable $fn, string $sessionDir, int $tries = self::API_TRIES, ?string $cacheKey = null, ?callable $isAcceptable = null): ?array
    {
        if ($cacheKey !== null) {
            $cached = Yii::$app->cache->get($cacheKey);
            if ($cached !== false) {
                return $cached;
            }
        }

        $lastSuccessful = null;

        for ($i = 1; $i <= $tries; $i++) {
            if ($i > 1) sleep(random_int(2, 8));

            try {
                $json = $fn();
            } catch (GrossAuthException $e) {
                // Sessiya yo'q (masalan, sahifa o'rniga login formasi keldi) — qayta login qilib shu urinishni takrorlaymiz.
                if ($this->reloginCount < self::MAX_RELOGIN) {
                    $this->reloginCount++;
                    Yii::warning("Gross sessiya yo'q ({$label}): qayta login ({$this->reloginCount}/" . self::MAX_RELOGIN . ")", 'gross');
                    $this->clearSessionCookie();
                    $this->ensureLoggedIn();
                    $i--;
                    continue;
                }
                throw $e;
            }

            if ($this->isAuthFailure($json) && $this->reloginCount < self::MAX_RELOGIN) {
                // Cookie fayli bor-u, lekin sayt sessiyani qabul qilmayapti: yangidan login qilib, shu qadamni qaytaramiz.
                $this->reloginCount++;
                Yii::warning("Gross avtorizatsiya xatosi ({$label}): qayta login ({$this->reloginCount}/" . self::MAX_RELOGIN . ")", 'gross');
                $this->clearSessionCookie();
                $this->ensureLoggedIn();
                $i--;
                continue;
            }

            if (trim($json) === '') {
                // Bo'sh javob: sababini (HTTP status) logda ko'rish uchun.
                $json = json_encode(['error' => -1, 'http_status' => $this->http->getLastHttpCode(), 'note' => "bo'sh javob"]);
            }
            $this->save($label, $json, $i, $sessionDir);
            $data = json_decode($json, true);
            $this->logApiCall($label, $i, $this->http->getLastRequestBody(), $json, (array) $data, $sessionDir);
            if (($data['error'] ?? -1) === 0) {
                $lastSuccessful = $data;
                if ($isAcceptable !== null && !$isAcceptable($data)) {
                    continue;
                }
                if ($cacheKey !== null) {
                    Yii::$app->cache->set($cacheKey, $data, 86400);
                }
                return $data;
            }
        }
        return $lastSuccessful;
    }

    /**
     * Har bir API chaqiruvini (so'rov+javob) admin panelda ko'rish uchun
     * `gross_api_log` jadvaliga yozadi — `save()`ning fayl-dumpi bilan bir
     * xil granularity (har bir urinish). Yozish muvaffaqiyatsiz bo'lsa ham
     * sug'urta oqimi to'xtamasligi uchun try/catch bilan o'raladi.
     */
    private function logApiCall(string $label, int $attempt, ?string $request, string $response, array $data, string $sessionDir): void
    {
        try {
            (new GrossApiLog([
                'provider_id' => \common\models\Police::PROVIDER_GROSS,
                'chat_id' => $this->chatId,
                'run_id' => basename($sessionDir),
                'label' => $label,
                'attempt' => $attempt,
                'success' => ($data['error'] ?? -1) === 0,
                'request' => $request,
                'response' => $response,
                'error_message' => $data['error_message'] ?? $data['message']
                    ?? (isset($data['errors']) ? json_encode($data['errors'], JSON_UNESCAPED_UNICODE) : null),
            ]))->save(false);
        } catch (\Throwable $e) {
            Yii::warning("GrossApiLog yozishda xato: " . $e->getMessage(), 'gross');
        }
    }

    /**
     * Login urinishini gross_api_log'ga yozadi (label "login") — tizim holati monitoringi Gross'ning
     * o'zi ishlamay qolganini (login/captcha/Cloudflare) arizalar bo'lmasa ham ko'rishi uchun.
     * Faqat haqiqiy login urinishlari yoziladi (sessiya tirik bo'lsa hech narsa yozilmaydi).
     */
    private function logLogin(string $runId, int $attempt, bool $success, ?string $error): void
    {
        try {
            (new GrossApiLog([
                'provider_id' => \common\models\Police::PROVIDER_GROSS,
                'chat_id' => $this->chatId ?: null,
                'run_id' => $runId,
                'label' => 'login',
                'attempt' => $attempt,
                'success' => $success,
                'request' => null,
                'response' => null,
                'error_message' => $error !== null ? mb_substr($error, 0, 512) : null,
            ]))->save(false);
        } catch (\Throwable $e) {
            Yii::warning("GrossApiLog (login) yozishda xato: " . $e->getMessage(), 'gross');
        }
    }

    private function save(string $label, string $json, int $attempt, string $dir): void
    {
        $pretty = json_encode(
            json_decode($json, true),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        file_put_contents("{$dir}/{$label}_attempt{$attempt}.json", $pretty !== false ? $pretty : $json);
    }

    /**
     * `call()`ga uzatiladigan kesh kalitini quradi — bir xil qadam
     * (masalan 'gross_vehicle') uchun identifikatsiya parametrlari bir xil
     * bo'lsa, bir xil kalit chiqadi (EAI kesh kalitlaridan alohida
     * prefikslar bilan).
     */
    private function cacheKey(string $prefix, string ...$parts): string
    {
        return $prefix . '_' . md5(implode('|', $parts));
    }

    // ================================================================
    // PRIVATE — OWNER
    // ================================================================

    private function resolveOrg(array $vehicleResult, string $sessionDir): array
    {
        $inn = $vehicleResult['inn'] ?? null;
        if (!$inn) throw new RuntimeException("Vehicle javobida INN topilmadi");

        $resp = $this->call('company', fn() => $this->http->getCompanyByInn($inn), $sessionDir, self::API_TRIES, $this->cacheKey('gross_company', $inn));
        if (!$resp) throw new RuntimeException("Tashkilot ma'lumoti olinmadi");

        $company = $resp['result'] ?? [];

        return [
            "legal_type"   => 1,
            "person"       => $this->emptyPerson(),
            "organization" => [
                "inn"            => $inn,
                "name"           => $company['name']    ?? null,
                "address"        => $company['address'] ?? null,
                "is_data_loaded" => true,
            ],
        ];
    }

    private function resolvePerson(array $vehicleResult, string $passport, string $sessionDir): array
    {
        $pinfl = $vehicleResult['pinfl'] ?? '';

        preg_match('/^([A-Za-z]+)(\d+)$/', $passport, $m);
        $series = $m[1] ?? '';
        $num    = $m[2] ?? '';

        $ownerResp = $this->call('owner', fn() => $this->http->getOwner(
            $passport, $pinfl, $this->senderPinfl(), (string) round(microtime(true) * 1000)
        ), $sessionDir, self::API_TRIES, $this->cacheKey('gross_owner', $passport, $pinfl));
        if (!$ownerResp) throw new RuntimeException("Owner ma'lumoti olinmadi");

        $data = $ownerResp['result'] ?? [];
        $docs = $data['documents'] ?? [];
        $doc  = current(array_filter($docs, fn($d) => $d['document'] === $passport)) ?: ($docs[0] ?? []);

        $this->call('pensioner',
            fn() => $this->http->getIsPensioner($num, $series, $pinfl),
            $sessionDir,
            self::API_TRIES,
            $this->cacheKey('gross_pensioner', $num, $series, $pinfl)
        );

        $ownerSection = [
            "legal_type"   => 0,
            "person"       => [
                "use_pinfl"            => true,
                "pinfl"                => $pinfl,
                "birthdate"            => $data['birthDate']      ?? null,
                "passport_series"      => $series,
                "passport_number"      => $num,
                "surname"              => $data['lastNameLatin']   ?? null,
                "firstname"            => $data['firstNameLatin']  ?? null,
                "patronym"             => $data['middleNameLatin'] ?? null,
                "passport_given_place" => $doc['docgiveplace']    ?? null,
                "passport_given_date"  => $doc['datebegin']       ?? null,
                "region_id"            => $data['regionId']       ?? 10,
                "district_id"          => $data['districtId']     ?? 1011,
                "has_address"          => (bool) ($data['hasAddress'] ?? false),
                "address"              => $data['address']        ?? null,
                "is_data_loaded"       => true,
                "is_loaded_from_server" => true,
            ],
            "organization" => ["inn" => null, "name" => null, "address" => null, "is_data_loaded" => false],
        ];

        return [$ownerSection, $pinfl];
    }

    // ================================================================
    // PRIVATE — DRIVERS
    // ================================================================

    private function resolveDrivers(array $driversInput, string $sessionDir): array
    {
        $drivers = [];

        foreach ($driversInput as $idx => $input) {
            $n   = $idx + 1;
            $doc = strtoupper($input['document']);

            $passportResp = $this->call("passport-{$n}", fn() => $this->http->getPassportByBirthDate(
                $doc, $input['birth_date'], $this->senderPinfl(), (string) round(microtime(true) * 1000)
            ), $sessionDir, self::API_TRIES, $this->cacheKey('gross_passport', $doc, $input['birth_date']));
            if (!$passportResp) throw new RuntimeException("#{$n} haydovchi passport olinmadi");

            $passport = $passportResp['result'] ?? [];
            $pinfl = $passport['currentPinfl'] ?? '';

            $summaryResp = $this->call(
                "driver-summary-{$n}",
                fn() => $this->http->getDriverSummary(
                    $doc, $pinfl, $this->senderPinfl(), (string) round(microtime(true) * 1000)
                ),
                $sessionDir,
                self::API_TRIES,
                $this->cacheKey('gross_driver_summary', $doc, $pinfl),
                fn(array $data) => !empty($data['result']['DriverInfo']) && !empty($data['result']['DriverPersonInfo'])
            );
            if (!$summaryResp) throw new RuntimeException("#{$n} haydovchi summary olinmadi");

            // F.I.Sh/tug'ilgan sana/hujjatlar passport-birth-date-v2'dan
            // (yuqorida, $passport) olinadi — bu har doim ishonchli flat
            // keladi. driver-summary-v2'ning shaxsiy ma'lumot qismi
            // (DriverPersonInfo) notinch: ba'zan flat, ba'zan o'ralgan,
            // ba'zan butunlay bo'sh massiv ([]) qaytaradi — shuning uchun
            // driver-summary faqat litsenziya (DriverInfo) uchun ishlatiladi.
            $s       = $summaryResp['result'] ?? [];
            $license = $s['DriverInfo'] ?? $s;
            $docs    = $passport['documents'] ?? [];
            $active  = current(array_filter($docs, fn($d) => $d['document'] === $doc)) ?: ($docs[0] ?? []);

            $drivers[] = [
                "use_pinfl"            => false,
                "is_data_loaded"       => true,
                "pinfl"                => $pinfl,
                "passport_series"      => substr($doc, 0, 2),
                "passport_number"      => substr($doc, 2),
                "surname"              => $passport['lastNameLatin']   ?? null,
                "firstname"            => $passport['firstNameLatin']  ?? null,
                "patronym"             => $passport['middleNameLatin'] ?? null,
                "birthdate"            => $passport['birthDate']       ?? null,
                "license_sery"         => $license['licenseSeria']    ?? null,
                "license_number"       => $license['licenseNumber']   ?? null,
                "license_date"         => substr($license['issueDate'] ?? '', 0, 10),
                "passport_given_place" => $active['docgiveplace'] ?? null,
                "passport_given_date"  => $active['datebegin']    ?? null,
                "relative_type"        => (int) ($input['relative_type'] ?? 0),
                "address"              => $passport['address'] ?? null,
                "is_license_info_loaded"     => true,
                "is_loaded_from_server"      => true,
                "is_person_api_not_working"  => false,
                "uniqid"               => (string) round(microtime(true) * 1000),
            ];
        }

        return $drivers;
    }

    // ================================================================
    // PRIVATE — KBM / CONTRACT
    // ================================================================

    private function resolveKbm(string $pinfl, string $sessionDir): float
    {
        $resp = $this->call('coefficient',
            fn() => $this->http->getDriverCoefficient($pinfl),
            $sessionDir,
            self::API_TRIES,
            $this->cacheKey('gross_coefficient', $pinfl)
        );
        return (float) ($resp['result']['coefficient'] ?? 1);
    }

    private function buildContract(
        array  $policyData,
        array  $vehicleResult,
        array  $ownerSection,
        array  $drivers,
        string $phone,
        float  $kbm
    ): array {
        $isOrg      = (bool) $policyData['owner']['is_org'];
        $periodType = (int) $policyData['period_type'];
        $seria      = strtoupper($policyData['vehicle']['seria']);
        $number     = strtoupper($policyData['vehicle']['number']);
        $prefix     = substr($vehicleResult['govNumber'], 0, 2);

        $startDate   = $policyData['start_date'];
        $endDate = match ($periodType) {
            1 => date('Y-m-d', strtotime($startDate . ' +6 months -1 day')),
            8 => date('Y-m-d', strtotime($startDate . ' +20 days -1 day')),
            default => date('Y-m-d', strtotime($startDate . ' +1 year -1 day')),
        };

        // Sayt applicant'ga telefonni " 97 910 05 53" ko'rinishida, citizenship_id'ni (jismoniy shaxs uchun ham) null yuboradi.
        $applicant = array_merge($ownerSection, [
            'phone'          => GrossOsagoClient::formatPhoneLikeSite($phone),
            'citizenship_id' => null,
        ]);
        if (!$isOrg) $applicant['person']['is_address_loaded'] = true;

        return [
            "kbm"                => $kbm,
            "user_id"            => $this->userId(),
            "policy_type"        => $policyData['policy_type'],
            "applicant_is_owner" => true,
            "vehicle" => [
                "gov_number"               => $vehicleResult['govNumber'],
                "tech_sery"                => $seria,
                "tech_number"              => $number,
                "gai_model"                => $vehicleResult['modelName'],
                "vehicle_type_id"          => $vehicleResult['vehicleTypeId'],
                "original_vehicle_type_id" => $vehicleResult['vehicleTypeId'],
                "disabled_vehicle_type"    => true,
                "production_year"          => $vehicleResult['issueYear'],
                "tech_issue_date"          => substr($vehicleResult['techPassportIssueDate'], 0, 10),
                "vin"                      => $vehicleResult['bodyNumber'],
                "engine"                   => $vehicleResult['engineNumber'],
                "use_territory_id"         => $this->useTerritory($prefix),
                "region_id"                => $this->region($prefix),
                "country_id"               => 182,
                "seats"                    => $vehicleResult['seats'],
                "is_data_loaded"           => true,
                "marka_id"                 => $this->markaId,
            ],
            "owner"     => $ownerSection,
            "applicant" => $applicant,
            "drivers"   => $drivers,
            "period"    => [
                "period_type" => $periodType,
                "start_date"  => $startDate,
                "end_date"    => $endDate,
            ],
            "is_discountable"                     => false,
            "discount_type"                       => 1,
            "is_applicant_person_api_not_working" => false,
            "is_owner_person_api_not_working"     => false,
            "reissue"                             => ["is_reissue" => false, "reissue_policy" => null],
            "is_vehicle_api_not_working"          => false,
        ];
    }

    // ================================================================
    // PRIVATE — HELPERS
    // ================================================================

    private function emptyPerson(): array
    {
        return [
            "use_pinfl"            => true,
            "pinfl"                => null,
            "birthdate"            => null,
            "passport_series"      => null,
            "passport_number"      => null,
            "surname"              => null,
            "firstname"            => null,
            "patronym"             => null,
            "passport_given_place" => null,
            "passport_given_date"  => null,
            "region_id"            => null,
            "district_id"          => null,
            "is_data_loaded"       => false,
        ];
    }

    private function useTerritory(string $prefix): int
    {
        $n = (int) $prefix;
        if ($n < 10)  return 1;
        if ($n < 20)  return 2;
        if ($n < 25)  return 34;
        if ($n < 30)  return 33;
        if ($n < 40)  return 10;
        if ($n < 50)  return 7;
        if ($n < 60)  return 8;
        if ($n < 70)  return 9;
        if ($n < 75)  return 13;
        if ($n < 80)  return 14;
        if ($n < 85)  return 11;
        if ($n < 90)  return 12;
        if ($n < 95)  return 32;
        if ($n < 100) return 31;
        return 1;
    }

    private function region(string $prefix): int
    {
        $n = (int) $prefix;
        if ($n < 10)  return 10;
        if ($n < 20)  return 11;
        if ($n < 25)  return 12;
        if ($n < 30)  return 13;
        if ($n < 40)  return 14;
        if ($n < 50)  return 15;
        if ($n < 60)  return 16;
        if ($n < 70)  return 17;
        if ($n < 75)  return 18;
        if ($n < 80)  return 19;
        if ($n < 85)  return 20;
        if ($n < 90)  return 21;
        if ($n < 95)  return 22;
        if ($n < 100) return 23;
        return 10;
    }
}
