<?php
declare(strict_types=1);

/**
 * Отчёты и статистика прослушиваний. Доступ — только admin.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/reports.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

redirectLegacyAdminPage('reports');

$user = requireAuthenticatedUser($pdo);
requireAdminRole($user);

$report = buildReport($pdo);
$totals = $report['totals'];

$maxPlays = 1;

foreach ($report['byDay'] as $day) {
    $maxPlays = max($maxPlays, (int) $day['plays']);
}

renderAdminHeader('Отчёты', $user, 'reports');
?>

<section class="stat-grid">
    <article class="stat-card">
        <span class="stat-label">Прослушиваний</span>
        <span class="stat-value"><?= e($totals['listens']) ?></span>
    </article>
    <article class="stat-card">
        <span class="stat-label">Дослушано до конца</span>
        <span class="stat-value"><?= e($totals['completed']) ?></span>
    </article>
    <article class="stat-card">
        <span class="stat-label">Часов аудио</span>
        <span class="stat-value"><?= e($totals['listened_hours']) ?></span>
    </article>
    <article class="stat-card">
        <span class="stat-label">Пользователей</span>
        <span class="stat-value"><?= e($totals['users']) ?></span>
    </article>
    <article class="stat-card">
        <span class="stat-label">Редакторов</span>
        <span class="stat-value"><?= e($totals['editors']) ?></span>
    </article>
    <article class="stat-card">
        <span class="stat-label">Заблокировано</span>
        <span class="stat-value"><?= e($totals['blocked']) ?></span>
    </article>
</section>

<section class="panel">
    <div class="panel-head">
        <h2>Прослушивания за 14 дней</h2>
    </div>

    <?php if ($report['byDay'] === []): ?>
        <p class="muted">Пока нет данных о прослушиваниях.</p>
    <?php else: ?>
        <div class="chart">
            <?php foreach ($report['byDay'] as $day): ?>
                <div class="chart-col" title="<?= e($day['day']) ?>: <?= e($day['plays']) ?>">
                    <div class="chart-bar"
                         style="height: <?= e((int) round(((int) $day['plays'] / $maxPlays) * 100)) ?>%">
                    </div>
                    <span class="chart-label"><?= e(substr((string) $day['day'], 5)) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<section class="panel">
    <div class="panel-head"><h2>Популярные треки</h2></div>

    <?php if ($report['topTracks'] === []): ?>
        <p class="muted">Нет статистики по трекам.</p>
    <?php else: ?>
        <table class="data-table">
            <thead>
            <tr>
                <th>#</th>
                <th>Название</th>
                <th>Прослушиваний</th>
                <th>Дослушали</th>
                <th>Секунд</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($report['topTracks'] as $index => $track): ?>
                <tr>
                    <td><?= e($index + 1) ?></td>
                    <td>
                        <span class="cell-strong"><?= e($track['title']) ?></span>
                    </td>
                    <td><?= e($track['plays']) ?></td>
                    <td><?= e((int) $track['completed']) ?></td>
                    <td><?= e((int) $track['seconds']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<section class="panel-grid">
    <section class="panel">
        <div class="panel-head"><h2>Активные слушатели</h2></div>

        <?php if ($report['activeUsers'] === []): ?>
            <p class="muted">Нет данных.</p>
        <?php else: ?>
            <table class="data-table">
                <thead>
                <tr>
                    <th>Пользователь</th>
                    <th>Роль</th>
                    <th>Прослушиваний</th>
                    <th>Последнее</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($report['activeUsers'] as $row): ?>
                    <tr>
                        <td><?= e($row['username']) ?></td>
                        <td><?= e($row['role']) ?></td>
                        <td><?= e($row['plays']) ?></td>
                        <td class="cell-muted"><?= e($row['last_listen']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <section class="panel">
        <div class="panel-head"><h2>Популярные теги</h2></div>

        <?php if ($report['tags'] === []): ?>
            <p class="muted">Теги пока не созданы.</p>
        <?php else: ?>
            <div class="tag-cloud">
                <?php foreach ($report['tags'] as $tag): ?>
                    <span class="tag-chip">
                        <?= e($tag['tag_name']) ?>
                        <b><?= e($tag['tracks_count']) ?></b>
                    </span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</section>

<?php renderAdminFooter(); ?>
