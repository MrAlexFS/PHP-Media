<?php
declare(strict_types=1);

/**
 * Приём обращений обратной связи.
 *
 * Автономная защита: honeypot + математическая CAPTCHA в сессии
 * + ограничение частоты. Внешние сервисы не используются.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('POST');
requireCsrf();

$data = requestData();
$user = currentUser($pdo);

$honeypot = trim((string) ($data['website'] ?? ''));

if ($honeypot !== '') {
    jsonFail(422, 'Сообщение не отправлено.');
}

$captcha = $_SESSION['feedback_captcha'] ?? null;
unset($_SESSION['feedback_captcha']);

$captchaAnswer = (int) ($data['captcha'] ?? -1);
$captchaValid = is_array($captcha)
    && isset($captcha['answer'], $captcha['created_at'])
    && (time() - (int) $captcha['created_at']) <= 600
    && (int) $captcha['answer'] === $captchaAnswer;

if (!$captchaValid) {
    jsonFail(422, 'Неверный ответ на проверку. Обновите пример и попробуйте снова.');
}

$rate = $_SESSION['feedback_rate'] ?? [];
$rate = is_array($rate) ? array_values(array_filter($rate, static function ($timestamp): bool {
    return is_int($timestamp) && $timestamp > time() - 600;
})) : [];

if (count($rate) >= 3) {
    jsonFail(429, 'Слишком много обращений. Попробуйте позже.');
}

$name = trim((string) ($data['name'] ?? ''));
$email = trim((string) ($data['email'] ?? ''));
$subject = trim((string) ($data['subject'] ?? ''));
$message = trim((string) ($data['message'] ?? ''));

if ($user !== null) {
    $profileName = trim((string) ($user['display_name'] ?? ''));

    if ($profileName === '') {
        $profileName = (string) $user['username'];
    }

    $name = $profileName;
    $email = (string) $user['email'];
}

$errors = [];

if (mb_strlen($name, 'UTF-8') < 2 || mb_strlen($name, 'UTF-8') > 100) {
    $errors['name'] = 'Укажите имя (2–100 символов).';
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 254) {
    $errors['email'] = 'Укажите корректный email.';
}

if (mb_strlen($subject, 'UTF-8') > 200) {
    $errors['subject'] = 'Тема не должна превышать 200 символов.';
}

if (mb_strlen($message, 'UTF-8') < 10 || mb_strlen($message, 'UTF-8') > 5000) {
    $errors['message'] = 'Сообщение должно содержать от 10 до 5000 символов.';
}

if ($errors !== []) {
    jsonFail(422, 'Проверьте заполнение формы.', $errors);
}

$subject = $subject === '' ? 'Обращение с сайта' : $subject;
$ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$ip = filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;

$stmt = $pdo->prepare(
    'INSERT INTO feedback_messages
        (user_id, name, email, subject, message, status, ip_address)
     VALUES
        (:user_id, :name, :email, :subject, :message, :status, :ip)'
);

$stmt->execute([
    'user_id' => $user !== null ? (int) $user['id'] : null,
    'name' => clip($name, 100),
    'email' => clip($email, 254),
    'subject' => clip($subject, 200),
    'message' => clip($message, 5000),
    'status' => 'new',
    'ip' => $ip,
]);

$rate[] = time();
$_SESSION['feedback_rate'] = array_slice($rate, -10);

jsonOut([
    'status' => 'ok',
    'message' => 'Спасибо! Обращение отправлено. Мы свяжемся с вами.',
]);
