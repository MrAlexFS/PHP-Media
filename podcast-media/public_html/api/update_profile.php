<?php
declare(strict_types=1);

/**
 * API: обновление имени и телефона текущего пользователя.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Services/ProfileMediaService.php';

requireMethod('POST');
$user = requireAuth($pdo);
requireCsrf();

$input = requestData();
$fields = [];
$params = ['id' => (int) $user['id']];
$media = new ProfileMediaService();

if (array_key_exists('name', $input)) {
    $name = trim((string) $input['name']);

    if ($name === '' || mb_strlen($name) > 100) {
        jsonFail(422, 'Имя должно содержать от 1 до 100 символов.');
    }

    $fields[] = 'display_name = :name';
    $params['name'] = $name;
}

if (array_key_exists('bio', $input)) {
    $bio = trim((string) $input['bio']);

    if (mb_strlen($bio) > 500) {
        jsonFail(422, 'Описание профиля не должно превышать 500 символов.');
    }

    $fields[] = 'bio = :bio';
    $params['bio'] = $bio !== '' ? $bio : null;
}

if (array_key_exists('phone', $input)) {
    $phone = trim((string) $input['phone']);

    if ($phone === '' || mb_strlen($phone) > 20
        || preg_match('/\A\+?[0-9\s()\-]{5,20}\z/u', $phone) !== 1) {
        jsonFail(422, 'Укажите корректный номер телефона.');
    }

    $fields[] = 'phone = :phone';
    $params['phone'] = $phone;
}

$avatarName = null;

if (!empty($input['avatar_data'])) {
    $avatarName = $media->saveDataUri((string) $input['avatar_data'], (int) $user['id'], 'avatar');

    if ($avatarName === null) {
        jsonFail(422, 'Не удалось загрузить фото профиля.');
    }

    $fields[] = 'avatar_path = :avatar';
    $params['avatar'] = $avatarName;
} elseif (!empty($input['remove_avatar'])) {
    $fields[] = 'avatar_path = NULL';
}

$bannerName = null;

if (!empty($input['banner_data'])) {
    $bannerName = $media->saveDataUri((string) $input['banner_data'], (int) $user['id'], 'banner');

    if ($bannerName === null) {
        jsonFail(422, 'Не удалось загрузить баннер профиля.');
    }

    $fields[] = 'banner_path = :banner';
    $params['banner'] = $bannerName;
} elseif (!empty($input['remove_banner'])) {
    $fields[] = 'banner_path = NULL';
}

if ($fields === []) {
    jsonFail(422, 'Нет данных для обновления.');
}

try {
    $stmt = $pdo->prepare(
        'UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = :id'
    );
    $stmt->execute($params);
} catch (PDOException $error) {
    if ((int) $error->getCode() === 23000) {
        jsonFail(409, 'Этот номер телефона уже используется.');
    }

    jsonFail(500, 'Не удалось сохранить профиль.');
}

if ($avatarName !== null) {
    $media->delete((string) ($user['avatar_path'] ?? ''), 'avatar');
}

if ($bannerName !== null) {
    $media->delete((string) ($user['banner_path'] ?? ''), 'banner');
}

$stmt = $pdo->prepare(
    'SELECT id, username, display_name, bio, email, phone, avatar_path,
            banner_path, role, is_verified, is_active, created_at
     FROM users WHERE id = :id LIMIT 1'
);
$stmt->execute(['id' => (int) $user['id']]);
$fresh = $stmt->fetch();

jsonOut([
    'status' => 'ok',
    'message' => 'Профиль сохранён.',
    'user' => [
        'id' => (int) $fresh['id'],
        'username' => (string) $fresh['username'],
        'display_name' => (string) ($fresh['display_name'] ?? ''),
        'bio' => (string) ($fresh['bio'] ?? ''),
        'email' => (string) $fresh['email'],
        'phone' => (string) ($fresh['phone'] ?? ''),
        'avatar_url' => avatarUrl($fresh),
        'banner_url' => profileBannerUrl($fresh),
        'role' => (string) $fresh['role'],
    ],
]);
