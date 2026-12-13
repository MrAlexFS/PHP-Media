<?php
declare(strict_types=1);

/**
 * API: проверка текущей сессии.
 * Возвращает пользователя, его роль и CSRF-токен для JS.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('GET');

$user = currentUser($pdo);

if ($user === null) {
    jsonOut([
        'authenticated' => false,
        'message' => 'Необходима авторизация.',
    ], 401);
}

jsonOut([
    'authenticated' => true,
    'csrf' => csrfToken(),
    'user' => [
        'id' => (int) $user['id'],
        'username' => (string) $user['username'],
        'display_name' => (string) ($user['display_name'] ?? ''),
        'bio' => (string) ($user['bio'] ?? ''),
        'email' => (string) $user['email'],
        'phone' => (string) $user['phone'],
        'avatar_url' => avatarUrl($user),
        'banner_url' => profileBannerUrl($user),
        'role' => (string) $user['role'],
        'can_upload' => in_array($user['role'], ['editor', 'admin'], true),
        'is_admin' => $user['role'] === 'admin',
        'created_at' => (string) $user['created_at'],
    ],
]);
