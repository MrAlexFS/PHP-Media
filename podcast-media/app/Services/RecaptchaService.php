<?php
declare(strict_types=1);

require_once __DIR__ . '/../yandex_settings.php';

/**
 * Гибридная защита форм: reCAPTCHA v3 с резервным v2.
 *
 * Настройки читаются из app_settings. Секретные ключи никогда не
 * возвращаются в getPublicConfig().
 */
final class RecaptchaService
{
    private const VERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';

    public function getPublicConfig(): array
    {
        $mode = $this->mode();
        $v3Site = $this->setting('recaptcha_v3_site_key');
        $v3Secret = $this->setting('recaptcha_v3_secret_key');
        $v2Site = $this->setting('recaptcha_v2_site_key');
        $v2Secret = $this->setting('recaptcha_v2_secret_key');

        $enabled = $mode === 'v2_only'
            ? ($v2Site !== '' && $v2Secret !== '')
            : ($v3Site !== '' && $v3Secret !== '' && $v2Site !== '' && $v2Secret !== '');

        return [
            'enabled' => $enabled,
            'mode' => $mode,
            'v3_site_key' => $v3Site,
            'v2_site_key' => $v2Site,
            'threshold' => $this->threshold(),
        ];
    }

    /**
     * Выдаёт одноразовый fallback-токен для формы. Он привязан к сессии
     * и живёт 10 минут; используется только если Google недоступен.
     */
    public function issueFallbackToken(): string
    {
        if (!$this->getPublicConfig()['enabled']) {
            return '';
        }

        $token = bin2hex(random_bytes(24));
        $_SESSION['recaptcha_fallback'] = [
            'hash' => hash('sha256', $token),
            'created_at' => time(),
        ];

        return $token;
    }

    public function verifyFallback(string $token): bool
    {
        $state = $_SESSION['recaptcha_fallback'] ?? null;
        unset($_SESSION['recaptcha_fallback']);

        if (!is_array($state) || !isset($state['hash'], $state['created_at'])) {
            return false;
        }

        if ((time() - (int) $state['created_at']) > 600) {
            return false;
        }

        return $token !== '' && hash_equals((string) $state['hash'], hash('sha256', $token));
    }

    /**
     * @return array{success:bool, require_v2?:bool, score?:float, error?:string, action?:string}
     */
    public function verify(string $v3Token, string $v2Token, string $expectedAction = ''): array
    {
        $config = $this->getPublicConfig();

        // Пока администратор не ввёл ключи, защита не должна ломать вход.
        if (!$config['enabled']) {
            return ['success' => true];
        }

        $mode = (string) $config['mode'];
        $v3Secret = $this->setting('recaptcha_v3_secret_key');
        $v2Secret = $this->setting('recaptcha_v2_secret_key');

        if ($mode === 'v2_only') {
            if (trim($v2Token) === '') {
                return [
                    'success' => false,
                    'require_v2' => true,
                    'error' => 'Подтвердите, что вы не робот.',
                ];
            }

            $v2 = $this->verifyToken($v2Secret, $v2Token, '');
            if (!$v2['success']) {
                return [
                    'success' => false,
                    'require_v2' => true,
                    'error' => 'Подтвердите, что вы не робот.',
                ];
            }

            return ['success' => true];
        }

        // Гибридный режим: если пользователь уже прошёл v2 — проверяем v2.
        if (trim($v2Token) !== '') {
            $v2 = $this->verifyToken($v2Secret, $v2Token, '');
            if (!$v2['success']) {
                return [
                    'success' => false,
                    'require_v2' => true,
                    'error' => 'Подтвердите, что вы не робот.',
                ];
            }

            return ['success' => true];
        }

        if (trim($v3Token) === '') {
            return [
                'success' => false,
                'require_v2' => true,
                'error' => 'Требуется дополнительная проверка.',
            ];
        }

        $v3 = $this->verifyToken($v3Secret, $v3Token, $expectedAction);
        $score = isset($v3['score']) ? (float) $v3['score'] : 0.0;

        if ($v3['success'] && $score >= $config['threshold']) {
            return ['success' => true];
        }

        return [
            'success' => false,
            'require_v2' => true,
            'score' => $score,
            'error' => 'Требуется дополнительная проверка.',
        ];
    }

    /**
     * @return array{success:bool, score?:float, action?:string, error?:string}
     */
    private function verifyToken(string $secret, string $token, string $expectedAction): array
    {
        if ($secret === '' || $token === '') {
            return ['success' => false, 'error' => 'CAPTCHA не настроена.'];
        }

        $body = $this->request([
            'secret' => $secret,
            'response' => $token,
        ]);

        if ($body === null) {
            return ['success' => false, 'error' => 'Сервис проверки недоступен.'];
        }

        $data = json_decode($body, true);

        if (!is_array($data) || empty($data['success'])) {
            return ['success' => false, 'error' => 'Проверка не пройдена.'];
        }

        $action = (string) ($data['action'] ?? '');
        if ($expectedAction !== '' && $action !== '' && $action !== $expectedAction) {
            return ['success' => false, 'error' => 'Неверное действие проверки.'];
        }

        return [
            'success' => true,
            'score' => isset($data['score']) ? (float) $data['score'] : 1.0,
            'action' => $action,
        ];
    }

    private function request(array $fields): ?string
    {
        $body = http_build_query($fields);
        $proxy = $this->proxyUrl();

        $direct = $this->curlPost($body, '');
        if ($direct !== null) {
            return $direct;
        }

        // При сетевой ошибке повторяем через прокси из настроек источников.
        if ($proxy !== '') {
            return $this->curlPost($body, $proxy);
        }

        return null;
    }

    private function curlPost(string $body, string $proxy): ?string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init(self::VERIFY_URL);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'VARO SOUND reCAPTCHA/1.0',
            ]);

            if ($proxy !== '') {
                $normalized = preg_replace('#^(socks5h?|http)://#i', '', $proxy) ?: $proxy;
                curl_setopt($ch, CURLOPT_PROXY, $normalized);
                if (stripos($proxy, 'socks5h://') === 0) {
                    curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_SOCKS5_HOSTNAME);
                } elseif (stripos($proxy, 'socks5://') === 0) {
                    curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_SOCKS5);
                }
            }

            $result = curl_exec($ch);
            $error = curl_errno($ch);
            curl_close($ch);

            return ($error === 0 && is_string($result)) ? $result : null;
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => $body,
                'timeout' => 10,
            ],
        ]);
        $result = @file_get_contents(self::VERIFY_URL, false, $context);

        return is_string($result) ? $result : null;
    }

    private function mode(): string
    {
        return $this->setting('recaptcha_mode', 'hybrid') === 'v2_only'
            ? 'v2_only'
            : 'hybrid';
    }

    private function threshold(): float
    {
        $value = (float) ($this->setting('recaptcha_v3_threshold', '0.5'));

        return max(0.1, min(0.9, $value));
    }

    private function setting(string $key, string $default = ''): string
    {
        $value = appSetting($key, $default);

        return is_string($value) ? trim($value) : $default;
    }

    private function proxyUrl(): string
    {
        $fromDb = $this->setting('source_proxy_url');
        if ($fromDb !== '') {
            return $fromDb;
        }

        $config = appConfig();
        $fromConfig = trim((string) ($config['proxy_url'] ?? ''));

        return $fromConfig;
    }
}
