<?php

namespace backend\eai;

use common\models\EaiSession;

/**
 * eai.uz (Granite) uchun HTTP klient — 2026-12 HAR kuzatuvlari asosida (docs/EAI_SESSION_API.md).
 *
 * Sessiya HttpOnly cookie'lar orqali; ular `eai_session.cookies` (JSON)da saqlanadi va har javobdagi
 * Set-Cookie bilan yangilanadi. Login — 2 bosqich: sendEmailCode (GraphQL, /api/granite/login-otp) va
 * Next.js server action (multipart POST /oz/login). Kodni odam admin panelda kiritadi, shuning uchun
 * sessiya o'lsa avtomatik qayta login YO'Q.
 */
class EaiClient
{
    public const BASE = 'https://eai.uz';
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';
    private const ROUTER_TREE = '["",{"children":[["locale","oz","d"],{"children":["(individual)",{"children":["%5F%5Funcached",{"children":[["puckPath","login","oc"],{"children":["__PAGE__",{},null,null]},null,null]},null,null]},null,null]},null,null,true]},null,null]';

    public const PATH_GRAPHQL = '/api/granite/graphql';
    public const PATH_PAYMENT = '/api/granite/payment';
    public const PATH_LOGIN_OTP = '/api/granite/login-otp';

    private EaiSession $session;

    public function __construct(?EaiSession $session = null, private bool $verifySsl = true, private int $timeout = 30)
    {
        $this->session = $session ?? EaiSession::current();
    }

    public function session(): EaiSession
    {
        return $this->session;
    }

    // ---------------------------------------------------------------- login

    /** Emailga tasdiqlash kodini yuboradi; OTP id'ni sessiyaga yozadi. */
    public function requestCode(string $email): array
    {
        $email = trim($email);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException("Email noto'g'ri (hozircha faqat email orqali login qo'llab-quvvatlanadi)");
        }

        $data = $this->graphql(
            'mutation sendEmailCode($email: String!) { sendEmailCode(email: $email) { id expiresIn expiresAt codeLength __typename } }',
            ['email' => $email],
            'sendEmailCode',
            self::PATH_LOGIN_OTP,
            false
        );
        $res = $data['sendEmailCode'] ?? null;
        if (empty($res['id'])) {
            throw new \RuntimeException('EAI kod yubormadi (javobda id yo\'q)');
        }

        // Yangi login boshlandi: eski cookie'lar kerak emas.
        $s = $this->session;
        $s->login = $email;
        $s->otp_id = (string)$res['id'];
        $s->status = EaiSession::STATUS_CODE_SENT;
        $s->setCookieJar([]);
        $s->code_sent_at = date('Y-m-d H:i:s');
        $s->last_error = null;
        $s->touchSave();

        return ['expiresIn' => (int)($res['expiresIn'] ?? 0), 'codeLength' => (int)($res['codeLength'] ?? 6)];
    }

    /** Kodni tasdiqlaydi (server action) va sessiya cookie'larini saqlaydi. */
    public function verifyCode(string $code): void
    {
        $s = $this->session;
        $code = preg_replace('/\D+/', '', $code);
        if ($s->status !== EaiSession::STATUS_CODE_SENT || !$s->otp_id || !$s->login) {
            throw new \RuntimeException('Avval "Kod yuborish"ni bosing');
        }
        if ($code === '') {
            throw new \InvalidArgumentException('Kod kiritilmagan');
        }

        [$html, $deploymentId] = $this->loginPage();
        $candidates = [];
        if ($s->action_id) {
            $candidates[] = $s->action_id;
        }
        foreach ($this->discoverActionIds($html) as $id) {
            if (!in_array($id, $candidates, true)) {
                $candidates[] = $id;
            }
        }
        if (!$candidates) {
            throw new \RuntimeException("Login server action id topilmadi. Admin panelda 'Action id'ni qo'lda kiriting.");
        }

        $lastResponse = null;
        $loginError = null;
        foreach ($candidates as $actionId) {
            $r = $this->postLoginAction($actionId, $deploymentId, $s, $code);
            // Noto'g'ri action id: Next.js 404 / "Failed to find Server Action" qaytaradi — keyingisini sinaymiz.
            if ($r['status'] === 404 || stripos($r['body'], 'Failed to find Server Action') !== false) {
                continue;
            }
            $lastResponse = $r;

            $this->mergeCookies($r['cookies']);
            if ($this->hasSession()) {
                $s->action_id = $actionId;
                $s->deployment_id = $deploymentId;
                $s->status = EaiSession::STATUS_ACTIVE;
                $s->verified_at = date('Y-m-d H:i:s');
                $s->last_checked_at = date('Y-m-d H:i:s');
                $s->last_error = null;
                $s->touchSave();

                return;
            }

            // Login action kod xatosini {"message":"..."} ko'rinishida qaytaradi — bu haqiqiy javob, to'xtaymiz.
            // Boshqa action (masalan, theme/fontSize sozlamasi) message bermaydi — keyingi nomzodni sinaymiz.
            if (preg_match('/"message"\s*:\s*"([^"]+)"/u', $r['body'], $m)) {
                $loginError = $m[1];
                break;
            }
        }

        if ($loginError !== null) {
            throw new \RuntimeException("Tasdiqlanmadi: " . $loginError . ' ' . ($lastResponse ? $this->diagnose($lastResponse) : ''));
        }
        if ($lastResponse !== null) {
            throw new \RuntimeException("EAI sessiya bermadi: hech bir action login bo'lib chiqmadi (kod noto'g'ri yoki action id eskirgan). Action id'ni qo'lda kiriting. " . $this->diagnose($lastResponse));
        }

        throw new \RuntimeException("Login server action id mos kelmadi (EAI sayti yangilangan bo'lishi mumkin). Action id'ni qo'lda kiriting.");
    }

    /** Sessiya tirikmi: agentSaleSession so'rovi. Tirik bo'lmasa false (sessiya expired deb belgilanmaydi). */
    public function hasSession(): bool
    {
        try {
            $d = $this->graphql(
                'query agentSaleSession { currentSession { agentAgencyID requiresAgentOnboarding agentSaleAgencyID agentUnregisteredKaskoAllowed __typename } }',
                [],
                'agentSaleSession',
                self::PATH_GRAPHQL,
                false
            );

            return !empty($d['currentSession']['agentAgencyID']);
        } catch (EaiSessionExpiredException $e) {
            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Sessiya faolligini tekshiradi; o'lgan bo'lsa expired qiladi va exception tashlaydi (probe/job uchun). */
    public function assertSession(): void
    {
        $s = $this->session;
        if ($s->status !== EaiSession::STATUS_ACTIVE) {
            throw new EaiSessionExpiredException('EAI sessiyasi faol emas (admin panelda qayta kiring)');
        }
        if (!$this->hasSession()) {
            $s->markExpired('Sessiya tugagan (agentSaleSession bo\'sh)');
            throw new EaiSessionExpiredException('EAI sessiyasi tugagan');
        }
        $s->last_checked_at = date('Y-m-d H:i:s');
        $s->touchSave();
    }

    // -------------------------------------------------------------- graphql

    /**
     * GraphQL so'rovi. $authExpiredThrows=true bo'lsa auth xatosida sessiya expired qilinadi.
     *
     * @return array<string,mixed> javobning `data` qismi
     */
    public function graphql(string $query, array $variables, string $operation, string $path = self::PATH_GRAPHQL, bool $authExpiredThrows = true): array
    {
        $body = json_encode(['operationName' => $operation, 'query' => $query, 'variables' => (object)$variables], JSON_UNESCAPED_UNICODE);
        $r = $this->http('POST', self::BASE . $path, [
            'accept: application/json',
            'content-type: application/json',
            'x-app-name: Website',
            'origin: ' . self::BASE,
            'referer: ' . self::BASE . '/oz/cabinet/income/sell/osago',
        ], $body);
        $this->mergeCookies($r['cookies']);

        if (in_array($r['status'], [401, 403], true)) {
            if ($authExpiredThrows) {
                $this->session->markExpired("HTTP {$r['status']} ({$operation})");
            }
            throw new EaiSessionExpiredException("EAI sessiyasi rad etildi (HTTP {$r['status']})");
        }
        $json = json_decode($r['body'], true);
        if (!is_array($json)) {
            throw new \RuntimeException("EAI {$operation}: HTTP {$r['status']}, JSON emas javob");
        }
        if (!empty($json['errors'])) {
            $msg = (string)($json['errors'][0]['message'] ?? 'noma\'lum xato');
            if (preg_match('/unauthor|unauthent|not authenticated|forbidden|token|sessi/i', $msg)) {
                if ($authExpiredThrows) {
                    $this->session->markExpired("{$operation}: {$msg}");
                }
                throw new EaiSessionExpiredException("EAI {$operation}: {$msg}");
            }
            throw new \RuntimeException("EAI {$operation}: {$msg}");
        }

        return $json['data'] ?? [];
    }

    // ----------------------------------------------------------- internals

    /** Server action javobining xavfsiz tashxisi: status, cookie nomlari, xato belgilari (qiymatlarsiz). */
    private function diagnose(array $r): string
    {
        $hints = [];
        foreach (['invalid', 'expired', 'incorrect', 'wrong', 'attempt', 'too many', 'not found', 'error', 'xato', 'noto', 'неверн', 'истек', 'ошибк'] as $k) {
            if (stripos($r['body'], $k) !== false) {
                $hints[] = $k;
            }
        }
        $redirect = preg_match('/NEXT_REDIRECT[^"]{0,60}/', $r['body'], $m) ? $m[0] : '';

        // Xato matnidan faqat boshi, raqam/uzun tokenlar yashirilgan.
        $snippet = preg_replace(['/[0-9a-f]{20,}/i', '/\d{3,}/'], ['<id>', '<n>'], mb_substr(trim(strip_tags($r['body'])), 0, 220));

        return sprintf('[HTTP %d, set-cookie: %s, body %d bayt, belgilar: %s%s] %s', $r['status'], implode(',', array_keys($r['cookies'])) ?: '-', strlen($r['body']), implode('/', $hints) ?: '-', $redirect ? ', ' . $redirect : '', $snippet);
    }

    /** Diagnostika: login sahifasidan topilgan server action id'lar va deployment id (login qilmaydi). */
    public function findLoginActionIds(): array
    {
        [$html, $dpl] = $this->loginPage();

        return ['deployment' => $dpl, 'ids' => $this->discoverActionIds($html)];
    }

    /** @return array{0:string,1:?string} [html, deploymentId] */
    private function loginPage(): array
    {
        $r = $this->http('GET', self::BASE . '/oz/login', ['accept: text/html']);
        $html = $r['body'];
        $dpl = preg_match('/dpl=([\w\-]+)/', $html, $m) ? $m[1] : null;

        return [$html, $dpl];
    }

    /**
     * Login sahifasi chunk'laridan server action id'larni yig'adi. Minifikatsiyalangan shakl: `(0,n(14535).$)("<40hex>")`
     * (yoki createServerReference("<40hex>", …callServer…)). Login (sendEmailCode / login-otp) kodi bor chunk'dagi
     * id'lar birinchi — login action o'sha komponentda chaqiriladi.
     *
     * @return string[]
     */
    private function discoverActionIds(string $html): array
    {
        preg_match_all('#static/chunks/[^"\'\\\\\s]+?\.js#', $html, $m);
        $chunks = array_slice(array_unique($m[0]), 0, 80);

        $prefer = [];
        $rest = [];
        foreach ($chunks as $path) {
            $r = $this->http('GET', self::BASE . '/_next/' . $path, ['accept: */*']);
            if ($r['status'] !== 200) {
                continue;
            }
            $ids = [];
            if (preg_match_all('/\.\$\)\(\s*"([0-9a-f]{40,42})"\s*[,)]/', $r['body'], $mm)) {
                $ids = $mm[1];
            }
            if (strpos($r['body'], 'callServer') !== false
                && preg_match_all('/createServerReference\)?\(\s*"([0-9a-f]{40,42})"/', $r['body'], $mm2)) {
                $ids = array_merge($ids, $mm2[1]);
            }
            if (!$ids) {
                continue;
            }
            $isLogin = strpos($r['body'], 'sendEmailCode') !== false || strpos($r['body'], 'login-otp') !== false;
            foreach ($ids as $id) {
                if ($isLogin) {
                    $prefer[$id] = true;
                } else {
                    $rest[$id] = true;
                }
            }
        }

        return array_keys($prefer + $rest);
    }

    /** @return array{status:int,body:string,cookies:array<string,?string>} */
    private function postLoginAction(string $actionId, ?string $deploymentId, EaiSession $s, string $code): array
    {
        $boundary = '----WebKitFormBoundary' . bin2hex(random_bytes(8));
        $fields = [['1_id', (string)$s->otp_id], ['1_phone', ''], ['1_email', (string)$s->login], ['1_method', 'email'], ['1_channel', 'sms']];
        foreach (str_split($code) as $digit) {
            $fields[] = ['1_code', $digit];
        }
        $fields[] = ['0', '[{"message":""},"$K1"]'];

        $body = '';
        foreach ($fields as [$name, $value]) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        $body .= "--{$boundary}--\r\n";

        $headers = [
            'accept: text/x-component',
            "content-type: multipart/form-data; boundary={$boundary}",
            'next-action: ' . $actionId,
            'next-router-state-tree: ' . rawurlencode(self::ROUTER_TREE),
            'origin: ' . self::BASE,
            'referer: ' . self::BASE . '/oz/login?step=2',
        ];
        if ($deploymentId) {
            $headers[] = 'x-deployment-id: ' . $deploymentId;
        }

        return $this->http('POST', self::BASE . '/oz/login', $headers, $body);
    }

    /** @param array<string,?string> $set null = cookie o'chirilgan */
    private function mergeCookies(array $set): void
    {
        if (!$set) {
            return;
        }
        $jar = $this->session->getCookieJar();
        foreach ($set as $name => $value) {
            if ($value === null || $value === '') {
                unset($jar[$name]);
            } else {
                $jar[$name] = $value;
            }
        }
        $this->session->setCookieJar($jar);
        $this->session->touchSave();
    }

    /** @return array{status:int,body:string,cookies:array<string,?string>} */
    private function http(string $method, string $url, array $headers, ?string $body = null): array
    {
        $cookies = [];
        $jar = $this->session->getCookieJar();
        $cookieHeader = [];
        foreach ($jar as $k => $v) {
            $cookieHeader[] = $k . '=' . $v;
        }

        $headers[] = 'user-agent: ' . self::UA;
        $headers[] = 'accept-language: uz,ru;q=0.9';
        if ($cookieHeader) {
            $headers[] = 'cookie: ' . implode('; ', $cookieHeader);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$cookies): int {
                if (stripos($line, 'set-cookie:') === 0) {
                    $c = trim(substr($line, 11));
                    $first = explode(';', $c, 2)[0];
                    if (strpos($first, '=') !== false) {
                        [$n, $v] = explode('=', $first, 2);
                        $expired = (bool)preg_match('/max-age=0|expires=\w{3}, \d{2} \w{3} 19/i', $c);
                        $cookies[trim($n)] = $expired ? null : $v;
                    }
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $resp = curl_exec($ch);
        if ($resp === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException("EAI tarmoq xatosi: {$err}");
        }
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['status' => $status, 'body' => (string)$resp, 'cookies' => $cookies];
    }
}
