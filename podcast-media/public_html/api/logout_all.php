<?php
declare(strict_types=1);

/**
 * API: выход со всех устройств.
 * Увеличиваем session_version — все ранее выданные сессии становятся
 * недействительными, текущая уничтожается.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('POST');
$user = requireAuth($pdo);
requireCsrf();

$stmt = $pdo->prepare(
    'UPDATE users SET session_version = session_version + 1 WHERE id = :id'
);
$stmt->execute(['id' => (int) $user['id']]);

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();

    setcookie(
        session_name(),
        '',
        [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => (bool) $params['secure'],
            'httponly' => (bool) $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]
    );
}

session_destroy();

jsonOut([
    'status' => 'ok',
    'message' => 'Все сессии завершены.',
]);
