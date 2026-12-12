<?php
declare(strict_types=1);

/**
 * API: Проверка кода верификации
 * type: 'email_reg', 'phone_reg', 'reset_pass'
 *
 * Для email_reg / phone_reg — коды хранятся в сессии pending_registration.
 * INSERT INTO users выполняется ТОЛЬКО после подтверждения phone_reg (и email_reg).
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

if (!$data || !isset($data['target'], $data['code'], $data['type'])) {
    http_response_code(400);
    echo json_encode(['error' => 'Не все поля заполнены.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$target = trim((string) $data['target']);
$code   = trim((string) $data['code']);
$type   = (string) $data['type'];

// ==================== RESET_PASS — работает с БД ====================

if ($type === 'reset_pass') {
    // Валидация длины кода
    if (strlen($code) !== 6 || !ctype_digit($code)) {
        http_response_code(400);
        echo json_encode(['error' => 'Код должен содержать 6 цифр.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT id, user_id, expires_at
             FROM verification_codes
             WHERE target = :t AND code = :c AND type = :type AND used = 0
             ORDER BY created_at DESC LIMIT 1'
        );
        $stmt->execute(['t' => $target, 'c' => $code, 'type' => 'reset_pass']);
        $record = $stmt->fetch();

        if (!$record) {
            http_response_code(400);
            echo json_encode(['error' => 'Неверный или истёкший код. Проверьте ещё раз.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $expiresAt = new DateTime($record['expires_at']);
        if ($expiresAt < new DateTime()) {
            http_response_code(400);
            echo json_encode(['error' => 'Код истёк. Запросите новый.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $stmt = $pdo->prepare('UPDATE verification_codes SET used = 1 WHERE id = :id');
        $stmt->execute(['id' => $record['id']]);

        $userId = (int) $record['user_id'];

        // Разрешаем смену пароля только в этой сессии и только 15 минут.
        $_SESSION['password_reset_user'] = $userId;
        $_SESSION['password_reset_at'] = time();

        echo json_encode([
            'status' => 'code_valid',
            'message' => 'Код подтверждён. Введите новый пароль.',
            'user_id' => $userId
        ], JSON_UNESCAPED_UNICODE);
        exit;
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Ошибка сервера.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// ==================== РЕГИСТРАЦИЯ — коды из сессии ====================

// Проверка сессии pending_registration
if (!isset($_SESSION['pending_registration'])) {
    http_response_code(400);
    echo json_encode(['error' => 'Сессия регистрации истекла. Начните заново.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pending = &$_SESSION['pending_registration'];

// Валидация длины кода
$expectedLength = ($type === 'email_reg') ? 6 : 4;
if (strlen($code) !== $expectedLength || !ctype_digit($code)) {
    http_response_code(400);
    echo json_encode(['error' => "Код должен содержать {$expectedLength} цифр."], JSON_UNESCAPED_UNICODE);
    exit;
}

// Проверяем, что target совпадает с данными сессии
if ($type === 'email_reg' && $target !== $pending['email']) {
    http_response_code(400);
    echo json_encode(['error' => 'Неверный target.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($type === 'phone_reg' && $target !== $pending['phone']) {
    http_response_code(400);
    echo json_encode(['error' => 'Неверный target.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ==================== email_reg ====================

if ($type === 'email_reg') {
    if ($code !== $pending['email_code']) {
        http_response_code(400);
        echo json_encode(['error' => 'Неверный код. Проверьте ещё раз.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Помечаем email как подтверждённый
    $pending['email_verified'] = true;

    // Помечаем код в БД как использованный
    $stmt = $pdo->prepare(
        'UPDATE verification_codes SET used = 1 WHERE target = :t AND type = :type AND used = 0 ORDER BY created_at DESC LIMIT 1'
    );
    $stmt->execute(['t' => $target, 'type' => 'email_reg']);

    // Регистрация только по email: телефон не запрашивался.
    if (($pending['phone'] ?? '') === '') {
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO users (username, email, phone, password_hash, role, is_verified, is_active)
                 VALUES (:u, :e, NULL, :h, \'listener\', 1, 1)'
            );
            $stmt->execute([
                'u' => $pending['username'],
                'e' => $pending['email'],
                'h' => $pending['password']
            ]);

            $userId = (int) $pdo->lastInsertId();
            $username = (string) $pending['username'];
            $email = (string) $pending['email'];

            session_regenerate_id(true);
            $_SESSION['user_id'] = $userId;
            $_SESSION['session_version'] = 0;
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            $csrf = (string) $_SESSION['csrf_token'];
            unset($_SESSION['pending_registration']);
            session_write_close();

            echo json_encode([
                'status' => 'registered',
                'message' => 'Регистрация завершена!',
                'user_id' => $userId,
                'authenticated' => true,
                'redirect' => '/',
                'csrf' => $csrf,
                'user' => [
                    'id' => $userId,
                    'username' => $username,
                    'email' => $email,
                    'phone' => '',
                    'avatar_url' => '',
                    'role' => 'listener',
                    'can_upload' => false,
                    'is_admin' => false,
                ]
            ], JSON_UNESCAPED_UNICODE);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Не удалось завершить регистрацию.'], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    echo json_encode([
        'status' => 'email_verified',
        'message' => 'Email подтверждён. Теперь введите код с телефона.',
        'debug_codes' => [
            'phone_code' => $pending['phone_code']
        ]
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ==================== phone_reg ====================

if ($type === 'phone_reg') {
    // Проверяем, что email уже подтверждён
    if (!$pending['email_verified']) {
        http_response_code(400);
        echo json_encode(['error' => 'Сначала подтвердите email.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($code !== $pending['phone_code']) {
        http_response_code(400);
        echo json_encode(['error' => 'Неверный код. Проверьте ещё раз.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Помечаем код в БД как использованный
    $stmt = $pdo->prepare(
        'UPDATE verification_codes SET used = 1 WHERE target = :t AND type = :type AND used = 0 ORDER BY created_at DESC LIMIT 1'
    );
    $stmt->execute(['t' => $target, 'type' => 'phone_reg']);

    // ==================== РЕАЛЬНЫЙ INSERT В USERS ====================
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO users (username, email, phone, password_hash, role, is_verified, is_active)
             VALUES (:u, :e, :p, :h, \'listener\', 1, 1)'
        );
        $stmt->execute([
            'u' => $pending['username'],
            'e' => $pending['email'],
            'p' => $pending['phone'],
            'h' => $pending['password']
        ]);

        $userId = (int) $pdo->lastInsertId();

        // Старт сессии авторизованного пользователя.
        session_regenerate_id(true);
        $_SESSION['user_id'] = $userId;
        $_SESSION['session_version'] = 0;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        // Очищаем pending
        unset($_SESSION['pending_registration']);
        $csrf = (string) $_SESSION['csrf_token'];
        session_write_close();

        echo json_encode([
            'status' => 'registered',
            'message' => 'Регистрация завершена!',
            'user_id' => $userId,
            'authenticated' => true,
            'redirect' => '/',
            'csrf' => $csrf,
            'user' => [
                'id' => $userId,
                'username' => (string) $pending['username'],
                'email' => (string) $pending['email'],
                'phone' => (string) $pending['phone'],
                'avatar_url' => '',
                'role' => 'listener',
                'can_upload' => false,
                'is_admin' => false,
            ]
        ], JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Ошибка БД: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'Неизвестный тип верификации.'], JSON_UNESCAPED_UNICODE);
