<?php
declare(strict_types=1);

// Корень проекта: каталог, содержащий app и public_html.
define('PROJECT_ROOT', dirname(__DIR__));

/**
 * Загружает закрытую конфигурацию.
 */
function appConfig(): array
{
    static $config = null;

    if ($config === null) {
        $configFile = __DIR__ . '/config.local.php';

        if (!is_file($configFile)) {
            throw new RuntimeException(
                'Не найден файл конфигурации приложения.'
            );
        }

        $config = require $configFile;
    }

    return $config;
}

$config = appConfig();

// Абсолютные пути к закрытому файловому хранилищу.
define(
    'STORAGE_ROOT',
    rtrim(
        (string) $config['storage_root'],
        DIRECTORY_SEPARATOR
    )
);

define(
    'AUDIO_STORAGE_DIR',
    STORAGE_ROOT . DIRECTORY_SEPARATOR . 'audio'
);

define(
    'COVER_STORAGE_DIR',
    STORAGE_ROOT . DIRECTORY_SEPARATOR . 'covers'
);

define(
    'AVATAR_STORAGE_DIR',
    STORAGE_ROOT . DIRECTORY_SEPARATOR . 'avatars'
);

define(
    'PROFILE_BANNER_STORAGE_DIR',
    STORAGE_ROOT . DIRECTORY_SEPARATOR . 'profile-banners'
);

// Настройки сессии.
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');

if (session_status() !== PHP_SESSION_ACTIVE) {
    // private_no_expire не ставит no-store и не блокирует bfcache.
    session_cache_limiter('private_no_expire');
    session_name('PODCASTSESSID');

    $sessionDir = STORAGE_ROOT . DIRECTORY_SEPARATOR . 'sessions';

    if (!is_dir($sessionDir)) {
        @mkdir($sessionDir, 0775, true);
    }

    if (is_dir($sessionDir) && is_writable($sessionDir)) {
        ini_set('session.save_path', $sessionDir);
    }

    ini_set('session.gc_maxlifetime', '2592000');
    ini_set('session.cookie_lifetime', '2592000');
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

    session_set_cookie_params([
        'lifetime' => 2592000,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

/**
 * Возвращает подключение PDO.
 * Подключение создаётся только один раз за запрос.
 * Также определяет глобальную переменную $pdo.
 */
function appDb(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = appConfig()['db'];

    // При необходимости параметры можно переопределить
    // переменными окружения сервера.
    $dsn = getenv('DB_DSN')
        ?: ($config['dsn'] ?? '');

    $username = getenv('DB_USER')
        ?: ($config['username'] ?? '');

    $envPassword = getenv('DB_PASS');

    $password = $envPassword !== false
        ? $envPassword
        : ($config['password'] ?? '');

    if ($dsn === '' || $username === '') {
        throw new RuntimeException(
            'Не настроены параметры подключения к БД.'
        );
    }

    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    // Определяем глобальную переменную $pdo для обратной совместимости
    $GLOBALS['pdo'] = $pdo;

    return $pdo;
}

/**
 * Общие помощники: экранирование, CSRF, JSON, RBAC.
 */
require_once __DIR__ . '/helpers.php';

// Инициализируем PDO при загрузке bootstrap
$pdo = appDb();

/**
 * Возвращает текущего активного пользователя.
 * Роль проверяется по БД, а не только по данным сессии.
 * Возвращает полную запись (id, username, email, role, is_active и т.д.).
 */
function requireAuthenticatedUser(PDO $pdo): array
{
    $user = currentUser($pdo);

    if ($user === null) {
        sendPlainError(401, 'Необходима авторизация.');
    }

    return $user;
}

/**
 * Допускает только редактора и администратора.
 */
function requireEditorOrAdmin(array $user): void
{
    if (!in_array(
        $user['role'],
        ['editor', 'admin'],
        true
    )) {
        sendPlainError(
            403,
            'Недостаточно прав для выполнения операции.'
        );
    }
}

/**
 * Завершает запрос с безопасным текстовым сообщением.
 */
function sendPlainError(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');

    exit($message);
}