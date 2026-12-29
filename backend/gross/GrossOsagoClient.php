<?php

namespace backend\gross;
use DOMDocument;
use Exception;

class GrossOsagoClient
{
    private string $baseUrl = 'https://osago.gross.uz';
    private int $lastHttpCode = 0;
    private string $cookieFile;
    private ?string $lastRequestBody = null;

    public function __construct(?string $cookieFile = null)
    {
        $this->cookieFile = $cookieFile ?? __DIR__ . '/gross_cookie.txt';

        if (!is_dir(dirname($this->cookieFile))) {
            mkdir(dirname($this->cookieFile), 0777, true);
        }

        if (!file_exists($this->cookieFile)) {
            file_put_contents($this->cookieFile, '');
        }
    }

    ////////////////////////////////////////////////////////
    // CURL REQUEST
    ////////////////////////////////////////////////////////
    public function getCookieFile(): string
    {
        return $this->cookieFile;
    }

    private function request(
        string $url,
        string $method = 'GET',
        array $headers = [],
        ?string $postData = null,
        bool $binary = false
    ): string {
        $this->lastRequestBody = $postData;

        $curl = curl_init();

        curl_setopt_array($curl, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR      => $this->cookieFile,
            CURLOPT_COOKIEFILE     => $this->cookieFile,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);

        if (in_array($method, ['POST','PUT','PATCH'])) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $postData);
        }

        // Gross Cloudflare orqali production IP'sini bloklagan bo'lishi mumkin: params['gross']['proxy'] berilsa SOCKS5 orqali chiqamiz.
        $proxy = \Yii::$app->params['gross']['proxy'] ?? null;
        if (!empty($proxy['host'])) {
            curl_setopt($curl, CURLOPT_PROXY, $proxy['host'] . ':' . ($proxy['port'] ?? 1080));
            curl_setopt($curl, CURLOPT_PROXYTYPE, CURLPROXY_SOCKS5_HOSTNAME);
            if (!empty($proxy['user'])) {
                curl_setopt($curl, CURLOPT_PROXYUSERPWD, $proxy['user'] . ':' . ($proxy['pass'] ?? ''));
            }
        }

        $response = curl_exec($curl);
        $this->lastHttpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);

        if (curl_errno($curl)) {
            throw new Exception(curl_error($curl));
        }

        // Cloudflare bo'sh 403 = IP bloklangan. Bo'sh javobni "muvaffaqiyat" deb o'tkazib yubormaslik uchun aniq xato.
        if ($this->lastHttpCode === 403 && trim((string)$response) === '') {
            throw new Exception("Gross (Cloudflare) 403: so'rov bloklandi — IP bloklangan bo'lishi mumkin ({$url})");
        }

        curl_close($curl);

        return $response;
    }

    public function getLastHttpCode(): int
    {
        return $this->lastHttpCode;
    }

    public function getLastRequestBody(): ?string
    {
        return $this->lastRequestBody;
    }

    ////////////////////////////////////////////////////////
    // 1. HOME PAGE
    ////////////////////////////////////////////////////////
    public function openHome(): string
    {
        return $this->request(
            $this->baseUrl . '/',
            'GET',
            [
                'User-Agent: Mozilla/5.0'
            ]
        );
    }

    ////////////////////////////////////////////////////////
    // CAPTCHA IMG SRC TOPISH
    ////////////////////////////////////////////////////////
    public function getCaptchaSrc(string $html): ?string
    {
        // Yangi shakl: base64 data URI (<input id="code"> yonidagi rasm)
        if (preg_match('/<img[^>]+src="(data:image\/[a-z0-9.+-]+;base64,[^"]+)"/i', $html, $match)) {
            return $match[1];
        }

        // Eski shakl: im.php?t=... havolasi
        preg_match('/<img[^>]+src="([^"]*im\.php\?t=[^"]*)"/i', $html, $match);

        return $match[1] ?? null;
    }

    ////////////////////////////////////////////////////////
    // CAPTCHA IMAGE DOWNLOAD
    ////////////////////////////////////////////////////////
    public function loadCaptcha(string $src): string
    {
        if (str_starts_with($src, 'data:image/')) {
            $img = base64_decode(substr($src, strpos($src, ',') + 1), true);
        } else {
            $url = $this->baseUrl . '/' . ltrim($src, '/');

            $img = $this->request(
                $url,
                'GET',
                [
                    'Accept: image/*',
                    'Referer: https://osago.gross.uz/',
                    'User-Agent: Mozilla/5.0'
                ]
            );
        }

        if (!$img || strlen($img) < 100) {
            throw new Exception("Captcha rasm yuklanmadi");
        }

        // Har jarayon uchun alohida vaqtinchalik fayl (worker, police-check va health/check bir vaqtda
        // login qilishi mumkin; manba papkasi esa www-data uchun yozib bo'lmaydigan bo'lishi mumkin).
        // Chaqiruvchi o'qib bo'lgach o'chiradi (GrossOsago::ensureLoggedIn()).
        $file = tempnam(sys_get_temp_dir(), 'gross_captcha_');
        if ($file === false || file_put_contents($file, $img) === false) {
            throw new Exception("Captcha faylga yozilmadi (" . sys_get_temp_dir() . ")");
        }

        return $file;
    }

    ////////////////////////////////////////////////////////
    // LOGIN
    ////////////////////////////////////////////////////////
    public function login(
        string $login,
        string $password,
        string $captcha
    ): string {

        $data = http_build_query([
            'UserName'   => $login,
            'myPassword' => $password,
            'a'          => 'submit',
            'code'       => $captcha,
            'submit'     => 'Войти'
        ]);

        return $this->request(
            $this->baseUrl . '/index.php?ln=0',
            'POST',
            [
                'Content-Type: application/x-www-form-urlencoded',
                'Origin: https://osago.gross.uz',
                'Referer: https://osago.gross.uz/',
                'User-Agent: Mozilla/5.0'
            ],
            $data
        );
    }

    ////////////////////////////////////////////////////////
    // DASHBOARD
    ////////////////////////////////////////////////////////
    public function dashboard(): string
    {
        return $this->request(
            $this->baseUrl . '/main.php?ln=2',
            'GET',
            [
                'User-Agent: Mozilla/5.0'
            ]
        );
    }


////////////////////////////////////////////////////////
// VEHICLE INFO API
////////////////////////////////////////////////////////
    public function getVehicle(
        string $seria,
        string $number,
        string $govNumber
    ): string {

        return $this->providerRequest('osago/vehicle', [
                "techPassportSeria"  => $seria,
                "techPassportNumber" => $number,
                "govNumber"          => $govNumber
            ]);
    }


    public function getOwner(
        string $document,
        string $pinfl,
        string $senderPinfl,
        string $transactionId,
    ): string {

        return $this->providerRequest('pinfl-v2', [
                "document" => $document,
                "isConsent" => "Y",
                "pinfl"     => $pinfl,
                "senderPinfl" => $senderPinfl,
                "transactionId" => $transactionId
            ]);
    }

    public function getIsPensioner(
        string $passportNumber,
        string $passportSeries,
        string $pinfl,
    ): string {

        return $this->providerRequest('is-pensioner', [
                "pinfl"          => $pinfl,
                "passportSeries" => $passportSeries,
                "passportNumber" => $passportNumber,
            ]);
    }

    /**
     * Sayt 9 xonali raqamni " 97 910 05 53" ko'rinishida yozadi (shartnomadagi applicant.phone shu formatda),
     * phoneNumberChecker'ga esa "+998 97 910 05 53" ko'rinishida ($withCountryCode).
     */
    public static function formatPhoneLikeSite(string $phone, bool $withCountryCode = false): string
    {
        $d = substr(preg_replace('/\D+/', '', $phone), -9);
        if (strlen($d) !== 9) {
            return $phone;
        }

        $local = sprintf(' %s %s %s %s', substr($d, 0, 2), substr($d, 2, 3), substr($d, 5, 2), substr($d, 7, 2));

        return $withCountryCode ? '+998' . $local : $local;
    }

    public function phoneNumberChecker(
        string $phone_number,
        string $type,
    ): string {
        return $this->request(
            $this->baseUrl . '/Epolicy/endpoints/phoneNumberChecker.php',
            'POST',
            [
                'Accept: application/json',
                'Content-Type: application/json',
                'Origin: https://osago.gross.uz',
                'Referer: https://osago.gross.uz/osago/index.php?ln=2',
                'User-Agent: Mozilla/5.0'
            ],
            json_encode([
                'phone_number' => self::formatPhoneLikeSite($phone_number, true),
                'type'         => $type,
            ], JSON_UNESCAPED_UNICODE)
        );
    }

////////////////////////////////////////////////////////
// DRIVER COEFFICIENT
////////////////////////////////////////////////////////
    public function getDriverCoefficient(string $pinfl): string
    {
        return $this->providerRequest('driver-coefficient', ["pinfl" => $pinfl]);
    }

////////////////////////////////////////////////////////
// PASSPORT BIRTH DATE V2
////////////////////////////////////////////////////////
    public function getPassportByBirthDate(
        string $document,
        string $birthDate,
        string $senderPinfl,
        string $transactionId,
    ): string {
        return $this->providerRequest('passport-birth-date-v2', [
                "transactionId" => $transactionId,
                "isConsent"     => "Y",
                "senderPinfl"   => $senderPinfl,
                "document"      => $document,
                "birthDate"     => $birthDate,
            ]);
    }

////////////////////////////////////////////////////////
// DRIVER SUMMARY V2
////////////////////////////////////////////////////////
    public function getDriverSummary(
        string $document,
        string $pinfl,
        string $senderPinfl,
        string $transactionId,
    ): string {
        return $this->providerRequest('driver-summary-v2', [
                "transactionId" => $transactionId,
                "isConsent"     => "Y",
                "senderPinfl"   => $senderPinfl,
                "document"      => $document,
                "pinfl"         => $pinfl,
            ]);
    }

////////////////////////////////////////////////////////
// OPENAI CAPTCHA SOLVER
////////////////////////////////////////////////////////
    public function solveCaptchaWithOpenAI(string $imagePath, string $openaiApiKey): string
    {
        $imageData = base64_encode(file_get_contents($imagePath));
        $mimeType  = (@getimagesize($imagePath)['mime'] ?? null) ?: 'image/jpeg'; // Gross endi PNG yuboradi

        $payload = [
            'model'      => 'gpt-4o',
            'max_tokens' => 10,
            'messages'   => [
                [
                    'role'    => 'user',
                    'content' => [
                        [
                            'type' => 'image_url',
                            'image_url' => [
                                'url' => "data:{$mimeType};base64,{$imageData}",
                            ],
                        ],
                        [
                            'type' => 'text',
                            'text' => 'This is a captcha image. Reply with ONLY the digits or characters you see, nothing else.',
                        ],
                    ],
                ],
            ],
        ];

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL            => 'https://api.openai.com/v1/chat/completions',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => 'POST',
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $openaiApiKey,
            ],
            CURLOPT_POSTFIELDS      => json_encode($payload),
            CURLOPT_TIMEOUT         => 30,
            CURLOPT_SSL_VERIFYPEER  => false,
            CURLOPT_SSL_VERIFYHOST  => false,
            CURLOPT_HTTP_VERSION    => CURL_HTTP_VERSION_1_1,
        ]);

        $response = curl_exec($curl);
        if ($response === false) {
            $errNo  = curl_errno($curl);
            $errMsg = curl_error($curl);
            curl_close($curl);
            throw new Exception("OpenAI so'rov xatosi [{$errNo}]: {$errMsg}");
        }
        curl_close($curl);

        $data = json_decode($response, true);

        if (isset($data['error'])) {
            throw new Exception('OpenAI API xatosi: ' . ($data['error']['message'] ?? $response));
        }

        $text = trim($data['choices'][0]['message']['content'] ?? '');

        if ($text === '') {
            throw new Exception('OpenAI captcha javobini aniqlay olmadi. Javob: ' . $response);
        }

        return $text;
    }

////////////////////////////////////////////////////////
// CREATE CONTRACT
////////////////////////////////////////////////////////
    /** api.gross.uz get-data proksisi ichida ERSP'ga murojaat qilinadigan host (sayt shuni yuboradi). */
    private const ERSP_PROXY_BASE = 'https://ersp-proxy.gross.uz/api/provider/';

    /** getApiConfig() keshi: imzo vaqtga bog'liq, shuning uchun qisqa muddat ishlatiladi. */
    private const API_CONFIG_TTL = 120;

    private ?array $apiConfig = null;
    private int $apiConfigAt = 0;

    /**
     * Sayt barcha api.gross.uz so'rovlari (lookup ham, shartnoma ham) uchun kerakli qiymatlarni /osago/index.php
     * HTML'iga tayyor holda yozib beradi:
     *   window.provider_host     = "https://api.gross.uz";
     *   window.api_token         = 'Bearer <token>';          // hamma uchun bitta, faqat lookup (get-data) uchun
     *   window.api_sign_headers  = {"X-Osago-User": "...", "X-Osago-Sign-Ts": "...", "X-Osago-Sign": "..."};
     *   submit_url / submit_headers: {...}                     // shartnoma (contract/create)
     * Imzo serverda hisoblanadi (tanaga bog'liq emas, vaqtga bog'liq) — sahifani sessiya bilan olib, ajratib olamiz.
     *
     * @return array{host: string, token: ?string, sign_headers: string[], submit_url: string, submit_headers: string[], user_id: ?string, sender_pinfl: ?string}
     */
    public function getApiConfig(bool $fresh = false): array
    {
        if (!$fresh && $this->apiConfig !== null && time() - $this->apiConfigAt < self::API_CONFIG_TTL) {
            return $this->apiConfig;
        }

        $html = $this->request(
            $this->baseUrl . '/osago/index.php?ln=2',
            'GET',
            [
                'Referer: https://osago.gross.uz/main.php?ln=2',
                'User-Agent: Mozilla/5.0',
            ]
        );

        if (stripos($html, 'name="UserName"') !== false) {
            throw new GrossAuthException("Gross sessiyasi yo'q: osago sahifasi o'rniga login formasi keldi");
        }

        $signHeaders = [];
        if (preg_match('/window\.api_sign_headers\s*=\s*\{([^}]*)\}/', $html, $b)) {
            $signHeaders = self::parseHeaderPairs($b[1]);
        }
        $submitHeaders = [];
        if (preg_match('/submit_headers\s*:\s*\{([^}]*)\}/', $html, $b)) {
            $submitHeaders = self::parseHeaderPairs($b[1]);
        }

        if (!$signHeaders && !$submitHeaders) {
            $snippet = mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags((string)preg_replace('#<(script|style)\b.*?</\1>#si', '', (string)$html)))), 0, 200);
            throw new Exception(
                "Gross sahifasida api_sign_headers/submit_headers topilmadi (HTTP {$this->lastHttpCode}, "
                . strlen((string)$html) . " bayt, javob: \"{$snippet}\")"
            );
        }

        $host = 'https://api.gross.uz';
        if (preg_match('/^\s*window\.provider_host\s*=\s*["\']([^"\']+)["\']/m', $html, $m)) {
            $host = rtrim($m[1], '/');
        }

        $token = null;
        if (preg_match('/^\s*window\.api_token\s*=\s*["\']([^"\']+)["\']/m', $html, $m)) {
            $token = $m[1];
        }

        $url = $host . '/api/osgo/contract/create';
        if (preg_match('/^\s*submit_url\s*:\s*["\']([^"\']+)["\']/m', $html, $m)) {
            $url = $m[1];
        }

        // Sayt shartnomaga api_sign_headers'ning hammasini (X-Osago-User ham) yuboradi; submit_headers ustun.
        $this->apiConfig = [
            'host'           => $host,
            'token'          => $token,
            'sign_headers'   => array_values($signHeaders ?: $submitHeaders),
            'submit_url'     => $url,
            'submit_headers' => array_values(array_merge($signHeaders, $submitHeaders)),
        ] + self::parseAccount($html);
        $this->apiConfigAt = time();

        return $this->apiConfig;
    }

    /**
     * Akkauntga bog'liq qiymatlar — sayt ularni /osago/index.php ichiga yozadi va so'rovlarda yuboradi
     * (`user_id: \`123\`,`, `sender_pinfl: \`...\``). Login o'zgarsa ular ham o'zgaradi.
     *
     * @return array{user_id: ?string, sender_pinfl: ?string}
     */
    public static function parseAccount(string $html): array
    {
        $find = static fn(string $name, string $digits) => preg_match('/^\s*' . $name . '\s*:\s*[`"\']?(' . $digits . ')\b/m', $html, $m) ? $m[1] : null;

        return [
            'user_id'      => $find('user_id', '\d+'),
            'sender_pinfl' => $find('sender_pinfl', '\d{14}'),
        ];
    }

    /** `"Nom": "qiymat", ...` JS-obyekt ichini ['nom' => 'Nom: qiymat'] ko'rinishiga keltiradi. */
    private static function parseHeaderPairs(string $block): array
    {
        $headers = [];
        if (preg_match_all('/["\']([A-Za-z0-9-]+)["\']\s*:\s*["\']([^"\']*)["\']/', $block, $pairs, PREG_SET_ORDER)) {
            foreach ($pairs as $p) {
                $headers[strtolower($p[1])] = $p[1] . ': ' . $p[2];
            }
        }
        return $headers;
    }

    /**
     * ERSP lookup so'rovi — sayt kabi api.gross.uz/api/provider/get-data orqali (Bearer token + imzo sarlavhalari).
     * Eski osago.gross.uz/api/ersp-integration-v3/endpoints/provider.php endi 403 qaytaradi.
     * Token/imzo eskirgan bo'lsa (401/403), konfiguratsiyani yangilab bir marta qayta yuboradi.
     */
    private function providerRequest(string $path, array $payload): string
    {
        $body = json_encode([
            'url'     => self::ERSP_PROXY_BASE . $path,
            'payload' => $payload,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $response = '';
        foreach ([false, true] as $fresh) {
            $cfg = $this->getApiConfig($fresh);

            $headers = [
                'Accept: application/json',
                'Content-Type: application/json',
                'Origin: https://osago.gross.uz',
                'Referer: https://osago.gross.uz/',
                'User-Agent: Mozilla/5.0',
            ];
            if ($cfg['token']) {
                $headers[] = 'Authorization: ' . $cfg['token'];
            }

            $response = $this->request($cfg['host'] . '/api/provider/get-data', 'POST', array_merge($headers, $cfg['sign_headers']), $body);

            $code = (int)(json_decode((string)$response, true)['error'] ?? 0);
            if (!in_array($this->lastHttpCode, [401, 403], true) && !in_array($code, [401, 403], true)) {
                break;
            }
        }

        return $response;
    }

    public function createContract(array $data): string
    {
        // Imzo vaqtga bog'liq — shartnoma uchun har doim yangidan olinadi. Sayt bu so'rovga Authorization yubormaydi.
        $cfg = $this->getApiConfig(true);

        return $this->request(
            $cfg['submit_url'],
            'POST',
            array_merge([
                'Accept: application/json',
                'Content-Type: application/json',
                'Origin: https://osago.gross.uz',
                'Referer: https://osago.gross.uz/',
                'User-Agent: Mozilla/5.0'
            ], $cfg['submit_headers']),
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }


////////////////////////////////////////////////////////
// CHECK PAYMENT STATUS (avtorizatsiya talab qiladi — cookie-jar orqali)
////////////////////////////////////////////////////////
    public function checkOplata(string $anketaId): string
    {
        return $this->request(
            $this->baseUrl . '/epolis/check_oplata.php?anketa_id=' . urlencode($anketaId),
            'GET',
            [
                'Referer: https://osago.gross.uz/',
                'User-Agent: Mozilla/5.0',
            ]
        );
    }

////////////////////////////////////////////////////////
// OPEN EPOLIS OPLATA PAGE (warm-up GET before payment POSTs)
////////////////////////////////////////////////////////
    public function openEpolisOplata(string $uuid, string $anketaId): string
    {
        return $this->request(
            $this->baseUrl . "/epolis_oplata.php?ln=2&uuid={$uuid}&anketa={$anketaId}",
            'GET',
            [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
                'Accept-Language: ru,en-US;q=0.9,en;q=0.8,uz;q=0.7',
                'Cache-Control: no-cache',
                'Pragma: no-cache',
                'Priority: u=0, i',
                'Referer: https://osago.gross.uz/osago/index.php?ln=2',
                'Sec-Ch-Ua: "Not;A=Brand";v="8", "Chromium";v="150", "Google Chrome";v="150"',
                'Sec-Ch-Ua-Mobile: ?0',
                'Sec-Ch-Ua-Platform: "Windows"',
                'Sec-Fetch-Dest: document',
                'Sec-Fetch-Mode: navigate',
                'Sec-Fetch-Site: same-origin',
                'Sec-Fetch-User: ?1',
                'Upgrade-Insecure-Requests: 1',
                'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/150.0.0.0 Safari/537.36',
            ]
        );
    }

////////////////////////////////////////////////////////
// PAYMENT — CLICK (payment_method=5)
////////////////////////////////////////////////////////
    public function payWithClick(string $uuid, string $anketaId): string
    {
        $data = http_build_query([
            'step'           => '1',
            'payment_method' => '5',
            'anketa_id'      => $anketaId,
        ]);

        return $this->request(
            $this->baseUrl . "/epolis_oplata.php?ln=2&uuid={$uuid}&anketa={$anketaId}",
            'POST',
            $this->paymentFormHeaders($uuid, $anketaId),
            $data
        );
    }

////////////////////////////////////////////////////////
// PAYMENT — PAYME (payment_method=4)
////////////////////////////////////////////////////////
    public function payWithPayme(string $uuid, string $anketaId): string
    {
        $data = http_build_query([
            'step'           => '1',
            'payment_method' => '4',
            'anketa_id'      => $anketaId,
            'payme_type'     => 'cabinet',
            'ccard_number'   => '',
            'ccard_exp_date' => '',
            'phone'          => '',
        ]);

        return $this->request(
            $this->baseUrl . "/epolis_oplata.php?ln=2&uuid={$uuid}&anketa={$anketaId}",
            'POST',
            $this->paymentFormHeaders($uuid, $anketaId),
            $data
        );
    }

////////////////////////////////////////////////////////
// Shared browser-like headers for the payment-method POST — matches the
// full header set openEpolisOplata() sends for the GET, since payWithClick()/
// payWithPayme() previously sent only a bare "User-Agent: Mozilla/5.0",
// unlike a real form submission on this Cloudflare-fronted page.
////////////////////////////////////////////////////////
    private function paymentFormHeaders(string $uuid, string $anketaId): array
    {
        $referer = $this->baseUrl . "/epolis_oplata.php?ln=2&uuid={$uuid}&anketa={$anketaId}";

        return [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
            'Accept-Language: ru,en-US;q=0.9,en;q=0.8,uz;q=0.7',
            'Cache-Control: no-cache',
            'Content-Type: application/x-www-form-urlencoded',
            'Origin: https://osago.gross.uz',
            'Pragma: no-cache',
            'Priority: u=0, i',
            'Referer: ' . $referer,
            'Sec-Ch-Ua: "Not;A=Brand";v="8", "Chromium";v="150", "Google Chrome";v="150"',
            'Sec-Ch-Ua-Mobile: ?0',
            'Sec-Ch-Ua-Platform: "Windows"',
            'Sec-Fetch-Dest: document',
            'Sec-Fetch-Mode: navigate',
            'Sec-Fetch-Site: same-origin',
            'Sec-Fetch-User: ?1',
            'Upgrade-Insecure-Requests: 1',
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/150.0.0.0 Safari/537.36',
        ];
    }

////////////////////////////////////////////////////////
// PARSE PAYMENT LINK FROM HTML
// birinchi .text-center ichidan qidiradi, topilmasa ikkinchidan
////////////////////////////////////////////////////////
    public function extractPaymentLink(string $html): ?string
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML($html, LIBXML_NOERROR);
        $xpath = new \DOMXPath($dom);

        $base = '//div[contains(@class,"epolis")]'
              . '//div[contains(@class,"container")]'
              . '//div[contains(@class,"text-center")]';

        foreach ([1, 2] as $nth) {
            $nodes = $xpath->query("{$base}[{$nth}]//a/@href");
            if ($nodes && $nodes->length > 0) {
                $href   = $nodes->item(0)->nodeValue;
                $parsed = parse_url($href);
                parse_str($parsed['query'] ?? '', $params);
                unset($params['return_url'], $params['card_type']);
                $query = http_build_query($params);
                return $parsed['scheme'] . '://' . $parsed['host'] . $parsed['path']
                     . ($query ? '?' . $query : '');
            }
        }

        return null;
    }

////////////////////////////////////////////////////////
// GET COMPANY BY INN
////////////////////////////////////////////////////////
    public function getCompanyByInn(string $inn): string
    {
        return $this->providerRequest('inn', [
                "inn" => $inn
            ]);
    }

}