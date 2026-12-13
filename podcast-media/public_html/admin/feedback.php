<?php
declare(strict_types=1);

/**
 * Обратная связь: просмотр, смена статуса и удаление обращений.
 * Доступ — editor/admin.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

redirectLegacyAdminPage('feedback');

$user = requireAuthenticatedUser($pdo);
requireEditorOrAdmin($user);

$statuses = [
    'new' => 'Новое',
    'in_progress' => 'В работе',
    'closed' => 'Закрыто',
];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCsrf();

    $action = (string) ($_POST['action'] ?? '');
    $messageId = intParam($_POST, 'message_id', 1);

    if ($messageId === null) {
        adminRedirect('feedback.php', 'Некорректное обращение.', 'error');
    }

    if ($action === 'status') {
        $status = (string) ($_POST['status'] ?? '');

        if (!isset($statuses[$status])) {
            adminRedirect('feedback.php', 'Недопустимый статус.', 'error');
        }

        $stmt = $pdo->prepare(
            'UPDATE feedback_messages SET status = :status WHERE id = :id'
        );
        $stmt->execute(['status' => $status, 'id' => $messageId]);

        adminRedirect('feedback.php', 'Статус обращения обновлён.');
    }

    if ($action === 'delete') {
        $stmt = $pdo->prepare('DELETE FROM feedback_messages WHERE id = :id');
        $stmt->execute(['id' => $messageId]);

        adminRedirect('feedback.php', 'Обращение удалено.');
    }

    adminRedirect('feedback.php', 'Неизвестное действие.', 'error');
}

$statusFilter = (string) ($_GET['status'] ?? '');

if (!isset($statuses[$statusFilter])) {
    $statusFilter = '';
}

$sql = 'SELECT id, user_id, name, email, subject, message, status,
               ip_address, created_at
        FROM feedback_messages';

$params = [];

if ($statusFilter !== '') {
    $sql .= ' WHERE status = :status';
    $params['status'] = $statusFilter;
}

$sql .= ' ORDER BY created_at DESC, id DESC LIMIT 100';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$messages = $stmt->fetchAll();

renderAdminHeader('Обратная связь', $user, 'feedback');
?>

<form class="filter-bar" method="get" action="feedback.php">
    <select name="status">
        <option value="">Все обращения</option>
        <?php foreach ($statuses as $key => $label): ?>
            <option value="<?= e($key) ?>"<?= $statusFilter === $key ? ' selected' : '' ?>>
                <?= e($label) ?>
            </option>
        <?php endforeach; ?>
    </select>
    <button class="btn" type="submit">Показать</button>
    <?php if ($statusFilter !== ''): ?>
        <a class="btn btn-secondary" href="feedback.php">Сбросить</a>
    <?php endif; ?>
</form>

<section class="panel">
    <div class="panel-head">
        <h2>Обращения: <?= e(count($messages)) ?></h2>
    </div>

    <?php if ($messages === []): ?>
        <p class="cell-muted">Обращений пока нет.</p>
    <?php else: ?>
        <table class="data-table">
            <thead>
            <tr>
                <th>Отправитель</th>
                <th>Тема и сообщение</th>
                <th>Статус</th>
                <th>Дата</th>
                <th>Действия</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($messages as $message): ?>
                <tr>
                    <td>
                        <div class="cell-strong"><?= e((string) $message['name']) ?></div>
                        <div class="cell-muted"><?= e((string) $message['email']) ?></div>
                        <?php if (!empty($message['ip_address'])): ?>
                            <div class="cell-muted">IP: <?= e((string) $message['ip_address']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td style="max-width: 420px;">
                        <div class="cell-strong"><?= e((string) ($message['subject'] ?? 'Без темы')) ?></div>
                        <details>
                            <summary class="cell-muted">Показать сообщение</summary>
                            <p style="margin-top: 8px; white-space: pre-wrap; line-height: 1.5;">
                                <?= e((string) $message['message']) ?>
                            </p>
                        </details>
                    </td>
                    <td>
                        <form method="post" action="feedback.php" class="inline-form">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="status">
                            <input type="hidden" name="message_id" value="<?= (int) $message['id'] ?>">
                            <select name="status">
                                <?php foreach ($statuses as $key => $label): ?>
                                    <option value="<?= e($key) ?>"
                                        <?= $message['status'] === $key ? 'selected' : '' ?>>
                                        <?= e($label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button class="btn btn-small" type="submit">OK</button>
                        </form>
                    </td>
                    <td><?= e((string) $message['created_at']) ?></td>
                    <td>
                        <form method="post" action="feedback.php" class="inline-form"
                              onsubmit="return confirm('Удалить обращение?');">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="message_id" value="<?= (int) $message['id'] ?>">
                            <button class="btn btn-small btn-danger" type="submit">Удалить</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
