<?php
declare(strict_types=1);

/**
 * API: вход в систему.
 * Принимает JSON: { login, password }, где login — ник или email.
 * Блокирует неактивные и неподтверждённые аккаунты.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Services/RecaptchaService.php';

requireMethod('POST');

// Мягкое ограничение попыток входа: защита от простого перебора пароля.
$now = time();
$attempts = isset($_SESSION['login_attempts']) && is_array($_SESSION['login_attempts'])
    ? $_SESSION['login_attempts']
    : [];
$attempts = array_values(array_filter($attempts, static function ($timestamp) use ($now) {
    return is_int($timestamp) && ($now - $timestamp) < 900;
}));

if (count($attempts) >= 10) {
    jsonFail(429, 'Слишком много попыток входа. Повторите через 15 минут.');
}

$data = requestJson();

$login = clip((string) ($data['login'] ?? ''), 254);
$password = (string) ($data['password'] ?? '');

if (trim((string) ($data['website'] ?? '')) !== '') {
    jsonFail(422, 'Проверка не пройдена.');
}

$errors = [];

if ($login === '') {
    $errors['login'] = 'Введите логин или email.';
}

if ($password === '') {
    $errors['password'] = 'Введите пароль.';
}

if ($errors !== []) {
    jsonFail(400, 'Заполните все поля.', $errors);
}

$recaptcha = new RecaptchaService();
$captchaResult = $recaptcha->verify(
    (string) ($data['recaptcha_v3_token'] ?? ''),
    (string) ($data['recaptcha_v2_token'] ?? ''),
    'login'
);

if (
    empty($captchaResult['success'])
    && $recaptcha->verifyFallback((string) ($data['recaptcha_fallback_token'] ?? ''))
) {
    $captchaResult = ['success' => true];
}

if (empty($captchaResult['success'])) {
    if (!empty($captchaResult['require_v2'])) {
        http_response_code(422);
        echo json_encode([
            'status' => 'captcha_required',
            'require_v2' => true,
            'message' => $captchaResult['error'] ?? 'Требуется дополнительная проверка.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    jsonFail(422, $captchaResult['error'] ?? 'Проверка CAPTCHA не пройдена.', [
        'captcha' => $captchaResult['error'] ?? 'Подтвердите, что вы не робот.',
    ]);
}

$stmt = $pdo->prepare(
    'SELECT id, username, display_name, email, phone, role, password_hash,
            is_verified, is_active, session_version, avatar_path
     FROM users
     WHERE username = :login OR email = :email
     LIMIT 1'
);

$stmt->execute(['login' => $login, 'email' => $login]);
$user = $stmt->fetch();

if ($user === false || !password_verify($password, (string) $user['password_hash'])) {
    $attempts[] = $now;
    $_SESSION['login_attempts'] = $attempts;

    jsonFail(401, 'Неверный логин или пароль.', [
        'login' => 'Неверный логин или пароль.',
        'password' => 'Неверный логин или пароль.',
    ]);
}

if ((int) $user['is_active'] !== 1) {
    jsonFail(403, 'Учётная запись заблокирована администратором.');
}

if ((int) $user['is_verified'] !== 1) {
    jsonFail(403, 'Аккаунт не подтверждён. Пройдите верификацию.');
}

// Обновляем хеш, если изменились параметры алгоритма.
if (password_needs_rehash((string) $user['password_hash'], PASSWORD_BCRYPT, ['cost' => 12])) {
    $rehash = $pdo->prepare(
        'UPDATE users SET password_hash = :hash WHERE id = :id'
    );

    $rehash->execute([
        'hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]),
        'id' => (int) $user['id'],
    ]);
}

session_regenerate_id(true);

unset($_SESSION['login_attempts']);

$_SESSION['user_id'] = (int) $user['id'];
$_SESSION['session_version'] = (int) ($user['session_version'] ?? 0);
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrf = (string) $_SESSION['csrf_token'];

session_write_close();

jsonOut([
    'status' => 'logged_in',
    'message' => 'Добро пожаловать!',
    'authenticated' => true,
    'redirect' => '/',
    'csrf' => $csrf,
    'user' => [
        'id' => (int) $user['id'],
        'username' => (string) $user['username'],
        'display_name' => (string) ($user['display_name'] ?? ''),
        'email' => (string) $user['email'],
        'phone' => (string) ($user['phone'] ?? ''),
        'avatar_url' => avatarUrl($user),
        'role' => (string) $user['role'],
        'can_upload' => in_array($user['role'], ['editor', 'admin'], true),
        'is_admin' => $user['role'] === 'admin',
    ],
]);
