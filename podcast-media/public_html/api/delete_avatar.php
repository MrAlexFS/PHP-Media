<?php
declare(strict_types=1);

/**
 * API: удаление аватара пользователя.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('POST');
$user = requireAuth($pdo);
requireCsrf();

$oldPath = (string) ($user['avatar_path'] ?? '');

$stmt = $pdo->prepare('UPDATE users SET avatar_path = NULL WHERE id = :id');
$stmt->execute(['id' => (int) $user['id']]);

if ($oldPath !== '') {
    $absolute = AVATAR_STORAGE_DIR . DIRECTORY_SEPARATOR . basename($oldPath);

    if (is_file($absolute)) {
        @unlink($absolute);
    }
}

jsonOut([
    'status' => 'ok',
    'message' => 'Фото профиля удалено.',
    'avatar_url' => '',
]);
