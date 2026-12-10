<?php
declare(strict_types=1);

/**
 * API: Регистрация пользователя
 * Принимает JSON: { username, email, password, captcha, phone? }
 * НЕ создаёт запись в users сразу. Данные сохраняются в сессию.
 * Реальный INSERT происходит после подтверждения кода email.
 */

header('Content-Type: application/json; charset=utf-8');

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Services/RecaptchaService.php';

// Только POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Метод не разрешён.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Читаем тело
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!$data || !isset($data['username'], $data['email'], $data['password'])) {
    http_response_code(400);
    echo json_encode(['error' => 'Не все поля заполнены.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$username = trim((string) $data['username']);
$email    = trim(strtolower((string) $data['email']));
$phone    = trim((string) ($data['phone'] ?? ''));
$password = (string) $data['password'];

if (trim((string) ($data['website'] ?? '')) !== '') {
    http_response_code(422);
    echo json_encode(['status' => 'error', 'error' => 'Проверка не пройдена.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ==================== ВАЛИДАЦИЯ ПО ПОЛЯМ ====================

$errors = [];

// --- Никнейм ---
if (mb_strlen($username, 'UTF-8') < 2 || mb_strlen($username, 'UTF-8') > 50) {
    $errors['username'] = 'Никнейм: от 2 до 50 символов.';
} elseif (!preg_match('/^[a-zA-Zа-яА-ЯёЁ0-9_-]+$/u', $username)) {
    $errors['username'] = 'Никнейм: только буквы, цифры, _ и -.';
}

// --- Email ---
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors['email'] = 'Введите корректный email.';
}

// --- Телефон (необязателен для регистрации по email) ---
if ($phone !== '' && (mb_strlen($phone, 'UTF-8') < 6 || mb_strlen($phone, 'UTF-8') > 20)) {
    $errors['phone'] = 'Телефон: от 6 до 20 символов.';
}

// --- Пароль ---
if (mb_strlen($password, 'UTF-8') < 8) {
    $errors['password'] = 'Пароль: минимум 8 символов.';
}
if (!preg_match('/[A-ZА-ЯЁ]/u', $password)) {
    $errors['password'] = ($errors['password'] ?? '') . ' Минимум 1 заглавная буква.';
}
if (!preg_match('/[a-zа-яё]/u', $password)) {
    $errors['password'] = ($errors['password'] ?? '') . ' Минимум 1 строчная буква.';
}
// Спец. символ проверяем через strpbrk: для набора из регулярки
// обратные слеши и кавычки слишком легко сломать.
if (strpbrk($password, "!@#$%^&*()_+-=[]{};':\"|,.<>/?`~\\") === false) {
    $errors['password'] = ($errors['password'] ?? '') . ' Минимум 1 спец. символ.';
}
if (preg_match('/(\d)\1{2,}/', $password)) {
    $errors['password'] = ($errors['password'] ?? '') . ' Цифры не должны повторяться подряд более 2 раз.';
}

if (!empty($errors)) {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'errors' => $errors
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$recaptcha = new RecaptchaService();
$captchaResult = $recaptcha->verify(
    (string) ($data['recaptcha_v3_token'] ?? ''),
    (string) ($data['recaptcha_v2_token'] ?? ''),
    'register'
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

    http_response_code(422);
    echo json_encode([
        'status' => 'error',
        'error' => $captchaResult['error'] ?? 'Проверка CAPTCHA не пройдена.',
        'errors' => ['captcha' => $captchaResult['error'] ?? 'Подтвердите, что вы не робот.']
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ==================== ПРОВЕРКА УНИКАЛЬНОСТИ ПО ПОЛЯМ ====================

try {
    // Никнейм
    $stmt = $pdo->prepare('SELECT id FROM users WHERE username = :u LIMIT 1');
    $stmt->execute(['u' => $username]);
    if ($stmt->fetch()) {
        $errors['username'] = 'Этот никнейм уже занят.';
    }

    // Email
    $stmt = $pdo->prepare('SELECT id FROM users WHERE email = :e LIMIT 1');
    $stmt->execute(['e' => $email]);
    if ($stmt->fetch()) {
        $errors['email'] = 'Эта почта уже зарегистрирована.';
    }

    // Телефон
    if ($phone !== '') {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE phone = :p LIMIT 1');
        $stmt->execute(['p' => $phone]);
        if ($stmt->fetch()) {
            $errors['phone'] = 'Этот номер телефона уже используется.';
        }
    }

    if (!empty($errors)) {
        http_response_code(409);
        echo json_encode([
            'status' => 'error',
            'errors' => $errors
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ==================== СОХРАНЕНИЕ В СЕССИЮ ====================

    $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

    // Генерируем коды: email обязателен, телефон — только если указан.
    $emailCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $phoneCode = $phone !== ''
        ? str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT)
        : null;

    // Сохраняем все данные регистрации в сессию
    $_SESSION['pending_registration'] = [
        'username'    => $username,
        'email'       => $email,
        'phone'       => $phone,
        'password'    => $hash,
        'email_code'  => $emailCode,
        'phone_code'  => $phoneCode,
        'email_verified' => false,
        'created_at'  => time()
    ];

    // Вставляем коды в verification_codes с user_id = NULL (связка по сессии)
    $emailExpires = date('Y-m-d H:i:s', time() + 300);
    $phoneExpires = date('Y-m-d H:i:s', time() + 300);

    $stmt = $pdo->prepare(
        'INSERT INTO verification_codes (user_id, target, code, type, expires_at)
         VALUES (NULL, :t, :c, :type, :exp)'
    );

    $stmt->execute([
        't' => $email,
        'c' => $emailCode,
        'type' => 'email_reg',
        'exp' => $emailExpires
    ]);

    if ($phoneCode !== null) {
        $stmt->execute([
            't' => $phone,
            'c' => $phoneCode,
            'type' => 'phone_reg',
            'exp' => $phoneExpires
        ]);
    }

    // Возвращаем коды для отображения в тестовом режиме (письмо/SMS не подключены).
    echo json_encode([
        'status' => 'codes_sent',
        'message' => $phone !== ''
            ? 'Коды отправлены. Проверьте email и телефон.'
            : 'Код отправлен. Проверьте email.',
        'debug_codes' => [
            'email_code' => $emailCode,
            'phone_code' => $phoneCode
        ],
        'email' => $email,
        'phone' => $phone
    ], JSON_UNESCAPED_UNICODE);

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Ошибка БД: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
