<?php
declare(strict_types=1);

/**
 * API: Восстановление пароля — шаг 1 (отправка кода)
 * Принимает JSON: { target, type }
 * type: 'email' или 'phone'
 */

header('Content-Type: application/json; charset=utf-8');

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Метод не разрешён.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!$data || !isset($data['target'], $data['type'])) {
    http_response_code(400);
    echo json_encode(['error' => 'Не все поля заполнены.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$target = trim((string) $data['target']);
$type   = (string) $data['type']; // 'email' или 'phone'

// Ищем пользователя
$column = ($type === 'email') ? 'email' : 'phone';
$stmt = $pdo->prepare("SELECT id, username FROM users WHERE {$column} = :t LIMIT 1");
$stmt->execute(['t' => $target]);
$user = $stmt->fetch();

if (!$user) {
    http_response_code(404);
    echo json_encode([
        'error' => 'Пользователь не найден.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$userId = (int) $user['id'];

// Генерируем код
if ($type === 'email') {
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $codeType = 'reset_pass';
    $codeLen = 6;
} else {
    $code = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    $codeType = 'reset_pass';
    $codeLen = 4;
}

$expires = date('Y-m-d H:i:s', time() + 300);

// Очищаем старые коды восстановления
$del = $pdo->prepare(
    'DELETE FROM verification_codes WHERE user_id = :uid AND type = :type'
);
$del->execute(['uid' => $userId, 'type' => 'reset_pass']);

// Сохраняем новый код
$stmt = $pdo->prepare(
    'INSERT INTO verification_codes (user_id, target, code, type, expires_at)
     VALUES (:uid, :t, :c, :type, :exp)'
);
$stmt->execute([
    'uid' => $userId,
    't' => $target,
    'c' => $code,
    'type' => 'reset_pass',
    'exp' => $expires
]);

echo json_encode([
    'status' => 'code_sent',
    'message' => "Код отправлен на " . ($type === 'email' ? 'email' : 'телефон') . ".",
    'debug_code' => $code,
    'code_length' => $codeLen,
    'user_id' => $userId
], JSON_UNESCAPED_UNICODE);
