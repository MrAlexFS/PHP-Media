<?php
declare(strict_types=1);

/**
 * Главная страница студии: краткая сводка и быстрые действия.
 * Доступ — editor и admin.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

redirectLegacyAdminPage('overview');

$user = requireAuthenticatedUser($pdo);
requireAdminRole($user);

$counts = [];

$counts['tracks'] = (int) $pdo->query(
    'SELECT COUNT(*) FROM tracks'
)->fetchColumn();

$counts['published'] = (int) $pdo->query(
    "SELECT COUNT(*) FROM tracks WHERE status = 'published'"
)->fetchColumn();

$counts['drafts'] = (int) $pdo->query(
    "SELECT COUNT(*) FROM tracks WHERE status = 'draft'"
)->fetchColumn();

$counts['listens'] = (int) $pdo->query(
    'SELECT COUNT(*) FROM statistics'
)->fetchColumn();

$counts['users'] = (int) $pdo->query(
    'SELECT COUNT(*) FROM users'
)->fetchColumn();

$ownStmt = $pdo->prepare(
    'SELECT COUNT(*) FROM tracks WHERE uploader_id = :user_id'
);
$ownStmt->execute(['user_id' => (int) $user['id']]);
$counts['own'] = (int) $ownStmt->fetchColumn();

$recentStmt = $pdo->prepare(
    'SELECT t.id, t.title, t.status, t.uploaded_at, u.username
     FROM tracks t
     LEFT JOIN users u ON u.id = t.uploader_id
     ORDER BY t.uploaded_at DESC
     LIMIT 6'
);
$recentStmt->execute();

$recent = $recentStmt->fetchAll();

$statusLabels = [
    'draft' => 'Черновик',
    'published' => 'Опубликован',
    'hidden' => 'Скрыт',
];

renderAdminHeader('Студия', $user, 'catalog');
?>

<section class="stat-grid">
    <article class="stat-card">
        <span class="stat-label">Всего материалов</span>
        <span class="stat-value"><?= e($counts['tracks']) ?></span>
    </article>
    <article class="stat-card">
        <span class="stat-label">Опубликовано</span>
        <span class="stat-value"><?= e($counts['published']) ?></span>
    </article>
    <article class="stat-card">
        <span class="stat-label">Черновики</span>
        <span class="stat-value"><?= e($counts['drafts']) ?></span>
    </article>
    <article class="stat-card">
        <span class="stat-label">Прослушиваний</span>
        <span class="stat-value"><?= e($counts['listens']) ?></span>
    </article>
    <article class="stat-card">
        <span class="stat-label">Ваши загрузки</span>
        <span class="stat-value"><?= e($counts['own']) ?></span>
    </article>
    <?php if ($user['role'] === 'admin'): ?>
        <article class="stat-card">
            <span class="stat-label">Пользователей</span>
            <span class="stat-value"><?= e($counts['users']) ?></span>
        </article>
    <?php endif; ?>
</section>

<section class="panel">
    <div class="panel-head">
        <h2>Последние материалы</h2>
        <a class="btn btn-secondary" href="tracks.php">Все материалы</a>
    </div>

    <?php if ($recent === []): ?>
        <p class="muted">Пока нет загруженных материалов.</p>
    <?php else: ?>
        <table class="data-table">
            <thead>
            <tr>
                <th>Название</th>
                <th>Автор</th>
                <th>Статус</th>
                <th>Загружен</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($recent as $track): ?>
                <tr>
                    <td><?= e($track['title']) ?></td>
                    <td><?= e($track['username'] ?? '—') ?></td>
                    <td>
                        <span class="badge badge-<?= e($track['status']) ?>">
                            <?= e($statusLabels[$track['status']] ?? $track['status']) ?>
                        </span>
                    </td>
                    <td><?= e($track['uploaded_at']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<?php renderAdminFooter(); ?>
