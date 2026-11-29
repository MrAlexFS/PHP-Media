<?php
declare(strict_types=1);

/**
 * API: смена пароля после подтверждения кода восстановления.
 *
 * Принимает JSON: { new_password }.
 * Пользователь берётся из сессии, установленной в verify_code.php —
 * подставить чужой user_id из браузера нельзя.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('POST');
requireCsrf();

$data = requestJson();
$newPassword = (string) ($data['new_password'] ?? '');

$resetUserId = filter_var(
    $_SESSION['password_reset_user'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

$resetAt = (int) ($_SESSION['password_reset_at'] ?? 0);

if ($resetUserId === false || $resetAt === 0 || (time() - $resetAt) > 900) {
    jsonFail(403, 'Подтвердите код восстановления заново.');
}

$errors = [];

if (mb_strlen($newPassword, 'UTF-8') < 8) {
    $errors['password'] = 'Пароль: минимум 8 символов.';
} elseif (!preg_match('/[A-ZА-ЯЁ]/u', $newPassword)) {
    $errors['password'] = 'Пароль: минимум одна заглавная буква.';
} elseif (!preg_match('/[a-zа-яё]/u', $newPassword)) {
    $errors['password'] = 'Пароль: минимум одна строчная буква.';
} elseif (strpbrk($newPassword, "!@#$%^&*()_+-=[]{};':\"|,.<>/?`~\\") === false) {
    $errors['password'] = 'Пароль: минимум один спец. символ.';
}

if ($errors !== []) {
    jsonFail(422, 'Пароль слишком простой.', $errors);
}

$hash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);

$stmt = $pdo->prepare(
    'UPDATE users SET password_hash = :hash WHERE id = :id'
);

$stmt->execute([
    'hash' => $hash,
    'id' => (int) $resetUserId,
]);

if ($stmt->rowCount() < 1) {
    jsonFail(404, 'Пользователь не найден.');
}

// Коды восстановления больше не нужны.
$del = $pdo->prepare(
    'DELETE FROM verification_codes WHERE user_id = :user_id AND type = :type'
);

$del->execute([
    'user_id' => (int) $resetUserId,
    'type' => 'reset_pass',
]);

unset($_SESSION['password_reset_user'], $_SESSION['password_reset_at']);

jsonOut([
    'status' => 'ok',
    'message' => 'Пароль успешно изменён.',
]);
