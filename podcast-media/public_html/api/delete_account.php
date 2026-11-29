<?php
declare(strict_types=1);

/**
 * API: безвозвратное удаление аккаунта текущего пользователя.
 * Связанные данные удаляются каскадно / обнуляются внешними ключами.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('POST');
$user = requireAuth($pdo);
requireCsrf();

$input = requestData();

if (($input['confirm'] ?? '') !== 'DELETE') {
    jsonFail(422, 'Подтвердите удаление аккаунта.');
}

try {
    $pdo->beginTransaction();

    // У download_logs нет внешнего ключа на users — чистим явно.
    $logs = $pdo->prepare('DELETE FROM download_logs WHERE user_id = :id');
    $logs->execute(['id' => (int) $user['id']]);

    // Остальные связанные данные удаляются каскадно/обнуляются FK.
    $stmt = $pdo->prepare('DELETE FROM users WHERE id = :id');
    $stmt->execute(['id' => (int) $user['id']]);

    $pdo->commit();
} catch (PDOException $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    jsonFail(500, 'Не удалось удалить аккаунт. Попробуйте ещё раз.');
}

$avatarPath = (string) ($user['avatar_path'] ?? '');

if ($avatarPath !== '') {
    $avatarFile = AVATAR_STORAGE_DIR . DIRECTORY_SEPARATOR . basename($avatarPath);

    if (is_file($avatarFile)) {
        @unlink($avatarFile);
    }
}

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
    'message' => 'Аккаунт удалён.',
]);
