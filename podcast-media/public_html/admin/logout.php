<?php
declare(strict_types=1);

/**
 * Выход из студии: уничтожает сессию и возвращает на главную.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('POST');
requireCsrf();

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
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => 'Lax',
        ]
    );
}

session_destroy();

redirect('../index.php');
