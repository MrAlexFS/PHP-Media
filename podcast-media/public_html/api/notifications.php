<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('GET', 'POST');
$user = requireAuth($pdo);
$userId = (int) $user['id'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCsrf();
    $data = requestData();

    if (!empty($data['all'])) {
        $stmt = $pdo->prepare(
            'UPDATE notifications SET is_read = 1 WHERE user_id = :user_id AND is_read = 0'
        );
        $stmt->execute(['user_id' => $userId]);
    } elseif (!empty($data['id'])) {
        $stmt = $pdo->prepare(
            'UPDATE notifications SET is_read = 1 WHERE id = :id AND user_id = :user_id'
        );
        $stmt->execute(['id' => (int) $data['id'], 'user_id' => $userId]);
    }

    jsonOut(['status' => 'ok']);
}

$stmt = $pdo->prepare(
    'SELECT id, type, title, message, link, is_read, created_at
     FROM notifications
     WHERE user_id = :user_id
     ORDER BY is_read ASC, created_at DESC, id DESC
     LIMIT 50'
);
$stmt->execute(['user_id' => $userId]);
$items = $stmt->fetchAll() ?: [];

$unreadStmt = $pdo->prepare(
    'SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND is_read = 0'
);
$unreadStmt->execute(['user_id' => $userId]);

jsonOut([
    'status' => 'ok',
    'unread' => (int) $unreadStmt->fetchColumn(),
    'items' => $items,
]);
