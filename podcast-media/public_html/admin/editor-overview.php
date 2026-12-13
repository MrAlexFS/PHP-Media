<?php
declare(strict_types=1);

if (!defined('ADMIN_FRAGMENT')) {
    header('Location: workspace.php?section=overview');
    exit;
}

/**
 * Обзор для редактора: только его рабочая зона проверки.
 * Выводится как фрагмент внутри workspace.php.
 */

$pendingStmt = $pdo->prepare(
    "SELECT COUNT(*) FROM studio_submissions WHERE status = 'pending'"
);
$pendingStmt->execute();
$pendingCount = (int) $pendingStmt->fetchColumn();

$recentStmt = $pdo->prepare(
    "SELECT s.id, s.title, s.artist, s.kind, s.status, s.created_at,
            st.name AS studio_name
     FROM studio_submissions s
     JOIN artist_studios st ON st.id = s.studio_id
     WHERE s.status = 'pending'
     ORDER BY s.created_at ASC
     LIMIT 8"
);
$recentStmt->execute();
$recent = $recentStmt->fetchAll() ?: [];

$kinds = [
    'music' => 'Музыка',
    'album' => 'Альбомы',
    'playlist' => 'Плейлисты',
];

renderAdminHeader('Обзор', $user, 'overview');
?>
<section class="workspace-overview">
    <div class="workspace-overview-head">
        <div>
            <span class="workspace-kicker">Рабочая область редактора</span>
            <h2>Материалы на проверке</h2>
            <p>Новые работы исполнителей и быстрый переход к проверке.</p>
        </div>
        <div class="workspace-counter">
            <strong><?= $pendingCount ?></strong>
            <span>ожидают решения</span>
        </div>
    </div>

    <div class="workspace-actions">
        <a class="workspace-action workspace-action--primary" href="studio-reviews.php">
            Перейти к проверке
        </a>
        <a class="workspace-action" href="users.php">Пользователи</a>
        <a class="workspace-action" href="feedback.php">Обращения</a>
    </div>

    <div class="workspace-section-head">
        <h3>Очередь проверки</h3>
        <span><?= count($recent) ?> последних</span>
    </div>

    <?php if ($recent === []): ?>
        <div class="workspace-empty">
            <strong>Очередь пуста</strong>
            <p>Новые материалы появятся здесь автоматически после отправки из студии.</p>
        </div>
    <?php else: ?>
        <div class="workspace-list">
            <?php foreach ($recent as $item): ?>
                <a class="workspace-list-row"
                   href="studio-reviews.php?submission=<?= (int) $item['id'] ?>">
                    <span class="workspace-list-main">
                        <strong><?= e($item['title']) ?></strong>
                        <small><?= e($item['artist']) ?> · <?= e($item['studio_name']) ?></small>
                    </span>
                    <span class="workspace-kind"><?= e($kinds[$item['kind']] ?? 'Материал') ?></span>
                    <span class="workspace-date"><?= e($item['created_at']) ?></span>
                    <span class="workspace-arrow">›</span>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php renderAdminFooter(); ?>
