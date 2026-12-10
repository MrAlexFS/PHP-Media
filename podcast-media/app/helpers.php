<?php
declare(strict_types=1);

/**
 * Общие помощники приложения: экранирование, JSON-ответы,
 * CSRF, проверки ролей и разбор входных данных.
 *
 * Все функции рассчитаны на строгий режим типов PHP 8.5.
 */

/**
 * Экранирует значение для вывода в HTML-контексте.
 * Является единственным разрешённым способом вывода
 * пользовательских данных в шаблонах.
 */
function e(mixed $value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

/**
 * Определяет HTTPS с учётом обратного прокси (CloudPub, nginx, Cloudflare).
 * Заголовки X-Forwarded-* могут содержать список значений через запятую.
 */
function requestIsHttps(): bool
{
    $https = strtolower(trim((string) ($_SERVER['HTTPS'] ?? '')));

    if ($https !== '' && $https !== 'off' && $https !== '0') {
        return true;
    }

    if ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443') {
        return true;
    }

    if (strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https') {
        return true;
    }

    foreach (['HTTP_X_FORWARDED_PROTO', 'HTTP_X_URL_SCHEME'] as $key) {
        $value = (string) ($_SERVER[$key] ?? '');

        foreach (explode(',', $value) as $proto) {
            if (strtolower(trim($proto)) === 'https') {
                return true;
            }
        }
    }

    if (strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? ''))) === 'on') {
        return true;
    }

    if (strtolower(trim((string) ($_SERVER['HTTP_FRONT_END_HTTPS'] ?? ''))) === 'on') {
        return true;
    }

    $forwarded = (string) ($_SERVER['HTTP_FORWARDED'] ?? '');

    return (bool) preg_match('/(?:^|[;,\s])proto\s*=\s*"?https"?/i', $forwarded);
}

/**
 * Имя локального хоста без порта. Нужно, чтобы не принудительно
 * включать HTTPS для локальной разработки на localhost / 127.0.0.1.
 */
function isLocalHostName(string $host): bool
{
    $host = strtolower(trim($host));

    if ($host === '') {
        return true;
    }

    if (str_starts_with($host, '[')) {
        $end = strpos($host, ']');
        $host = $end !== false ? substr($host, 0, $end + 1) : $host;
    } else {
        $host = (string) preg_replace('/:\d+$/', '', $host);
    }

    return in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1', '0.0.0.0'], true)
        || str_ends_with($host, '.localhost');
}

/**
 * Хост запроса. X-Forwarded-Host нужен для корректных абсолютных ссылок
 * за туннелем/прокси; Host остаётся запасным вариантом.
 */
function requestHost(): string
{
    $host = (string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? '');

    if ($host === '') {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }

    $host = trim(explode(',', $host)[0]);
    $host = (string) preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $host);

    return $host !== '' ? $host : 'localhost';
}

/**
 * Единый абсолютный базовый URL приложения.
 *
 * Приоритет: APP_URL (константа или env), затем текущий запрос.
 * Для внешнего домена схема всегда https, для localhost сохраняется http.
 * Путь берётся из SCRIPT_NAME, поэтому работает и в подкаталоге.
 */
function appBaseUrl(): string
{
    $configured = defined('APP_URL')
        ? (string) constant('APP_URL')
        : (string) (getenv('APP_URL') ?: ($_ENV['APP_URL'] ?? ''));

    if ($configured !== '') {
        $parts = parse_url($configured);

        if (is_array($parts) && !empty($parts['host'])) {
            $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
            $host = (string) $parts['host'];
            $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
            $path = (string) ($parts['path'] ?? '/');

            if (!isLocalHostName($host) && $scheme !== 'https') {
                $scheme = 'https';
            }

            return rtrim($scheme . '://' . $host . $port . '/' . ltrim($path, '/'), '/') . '/';
        }
    }

    $host = requestHost();
    $scheme = requestIsHttps() ? 'https' : 'http';

    // Внешний домен всегда должен отдавать абсолютные URL по HTTPS,
    // даже если прокси не передал X-Forwarded-Proto.
    if (!isLocalHostName($host)) {
        $scheme = 'https';
    }

    $scriptDir = rtrim(
        str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))),
        '/'
    );

    if ($scriptDir === '.' || $scriptDir === '/') {
        $scriptDir = '';
    }

    return $scheme . '://' . $host . ($scriptDir === '' ? '' : $scriptDir) . '/';
}

/**
 * Генерирует новый визуальный CAPTCHA-код и сохраняет его в сессии.
 * Код живёт 5 минут и сбрасывается после первой проверки.
 */
function visualCaptchaGenerate(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code = '';

    for ($i = 0; $i < 5; $i++) {
        $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }

    $_SESSION['visual_captcha'] = [
        'code' => strtolower($code),
        'created_at' => time(),
    ];

    return $code;
}

/**
 * Проверяет визуальный CAPTCHA-код. Любая попытка сбрасывает код,
 * поэтому повторно использовать одно изображение нельзя.
 */
function visualCaptchaVerify(string $input): bool
{
    $state = $_SESSION['visual_captcha'] ?? null;
    unset($_SESSION['visual_captcha']);

    if (!is_array($state) || !isset($state['code'], $state['created_at'])) {
        return false;
    }

    if ((time() - (int) $state['created_at']) > 300) {
        return false;
    }

    $input = strtolower(trim($input));

    return $input !== '' && hash_equals((string) $state['code'], $input);
}

/**
 * Публичный URL аватара пользователя (файл отдаёт avatar.php).
 */
function avatarUrl(array $user): string
{
    $path = (string) ($user['avatar_path'] ?? '');

    if ($path === '') {
        return '';
    }

    return 'avatar.php?id=' . (int) $user['id']
        . '&v=' . substr(sha1($path), 0, 10);
}

/**
 * Экранирует строку для безопасной вставки в JS-строку
 * (например, в атрибут data-*).
 */
function ejs(mixed $value): string
{
    return (string) json_encode(
        (string) ($value ?? ''),
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS
        | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
    );
}

/**
 * Отправляет JSON-ответ и завершает запрос.
 */
function jsonOut(array $payload, int $status = 200): never
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
    }

    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    exit;
}

/**
 * Единый формат ошибки API.
 */
function jsonFail(
    int $status,
    string $message,
    array $errors = []
): never {
    $payload = ['status' => 'error', 'error' => $message];

    if ($errors !== []) {
        $payload['errors'] = $errors;
    }

    jsonOut($payload, $status);
}

/**
 * Разрешает только указанные HTTP-методы.
 */
function requireMethod(string ...$allowed): string
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    if (!in_array($method, $allowed, true)) {
        if (!headers_sent()) {
            header('Allow: ' . implode(', ', $allowed));
        }

        jsonFail(405, 'Метод запроса не поддерживается.');
    }

    return $method;
}

/**
 * Читает JSON-тело запроса. Возвращает пустой массив,
 * если тело не является корректным JSON-объектом.
 */
function requestJson(): array
{
    $raw = file_get_contents('php://input');

    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }

    $data = json_decode($raw, true);

    return is_array($data) ? $data : [];
}

/**
 * Данные запроса: JSON-тело или обычная форма POST.
 */
function requestData(): array
{
    if (str_contains(
        strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')),
        'application/json'
    )) {
        return requestJson();
    }

    return $_POST;
}

/**
 * Возвращает действующий CSRF-токен сессии,
 * создавая его при необходимости.
 */
function csrfToken(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

/**
 * Готовое скрытое поле формы с CSRF-токеном.
 */
function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="'
        . e(csrfToken()) . '">';
}

/**
 * Проверяет CSRF-токен из формы или заголовка X-CSRF-Token.
 * При ошибке завершает запрос ответом 403.
 */
function requireCsrf(string $field = 'csrf_token'): void
{
    $sent = $_POST[$field] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    $known = $_SESSION['csrf_token'] ?? null;

    if (
        !is_string($sent)
        || !is_string($known)
        || $known === ''
        || $sent === ''
        || !hash_equals($known, $sent)
    ) {
        jsonFail(403, 'Ошибка проверки CSRF-токена. Обновите страницу.');
    }
}

/**
 * Поиск пользователя по id с учётом активности.
 */
function findUser(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT id, username, email, phone, role, is_verified, is_active,
                session_version, display_name, avatar_path, created_at
         FROM users
         WHERE id = :id
         LIMIT 1'
    );

    $stmt->execute(['id' => $userId]);
    $user = $stmt->fetch();

    return $user === false ? null : $user;
}

/**
 * Текущий пользователь или null (без завершения запроса).
 */
function currentUser(PDO $pdo): ?array
{
    $userId = filter_var(
        $_SESSION['user_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($userId === false) {
        return null;
    }

    $user = findUser($pdo, (int) $userId);

    if ($user === null || (int) $user['is_active'] !== 1) {
        $_SESSION = [];
        session_regenerate_id(true);

        return null;
    }

    // Выход со всех устройств: версия сессии в БД должна совпадать
    // с версией, сохранённой при входе.
    $sessionVersion = (int) ($_SESSION['session_version'] ?? 0);
    $currentVersion = (int) ($user['session_version'] ?? 0);

    if ($sessionVersion !== $currentVersion) {
        $_SESSION = [];
        session_regenerate_id(true);

        return null;
    }

    return $user;
}

/**
 * Текущий пользователь или JSON-ошибка 401.
 */
function requireAuth(PDO $pdo): array
{
    $user = currentUser($pdo);

    if ($user === null) {
        jsonFail(401, 'Необходима авторизация.');
    }

    return $user;
}

/**
 * Проверяет, что роль пользователя входит в список разрешённых.
 */
function requireRole(array $user, string ...$roles): void
{
    if (!in_array((string) $user['role'], $roles, true)) {
        jsonFail(403, 'Недостаточно прав для выполнения операции.');
    }
}

/**
 * Общие права: редактор и администратор.
 */
function requireContentManager(array $user): void
{
    requireRole($user, 'editor', 'admin');
}

/**
 * Права администратора.
 */
function requireAdminRole(array $user): void
{
    requireRole($user, 'admin');
}

/**
 * Можно ли пользователю видеть и менять конкретный трек.
 */
function canManageTrack(array $user, array $track): bool
{
    if ($user['role'] === 'admin') {
        return true;
    }

    return $user['role'] === 'editor'
        && $track['uploader_id'] !== null
        && (int) $track['uploader_id'] === (int) $user['id'];
}

/**
 * Безопасный разбор целочисленного GET/POST-параметра.
 */
function intParam(array $source, string $key, int $min = 0): ?int
{
    $raw = $source[$key] ?? null;

    if (is_int($raw)) {
        $value = $raw;
    } elseif (is_string($raw) && trim($raw) !== '') {
        $value = filter_var(
            trim($raw),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => $min]]
        );

        if ($value === false) {
            return null;
        }
    } else {
        return null;
    }

    return $value >= $min ? (int) $value : null;
}

/**
 * Обрезает строку по количеству символов UTF-8.
 */
function clip(string $value, int $max): string
{
    $value = trim($value);

    if (mb_strlen($value, 'UTF-8') <= $max) {
        return $value;
    }

    return mb_substr($value, 0, $max, 'UTF-8');
}

/**
 * Перенаправление на внутренний путь приложения.
 */
function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

/**
 * Является ли запрос ожидающим HTML-страницу.
 */
function wantsJson(): bool
{
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));

    return str_contains($accept, 'application/json')
        || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''))
            === 'xmlhttprequest';
}
