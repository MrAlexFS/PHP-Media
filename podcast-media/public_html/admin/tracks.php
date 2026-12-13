<?php
declare(strict_types=1);

/**
 * Управление аудиоматериалами.
 * Редактор видит и правит только свои загрузки,
 * администратор — все.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/tags_service.php';
require_once dirname(__DIR__, 2) . '/app/stream_service.php';
require_once dirname(__DIR__, 2) . '/app/cover_service.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

redirectLegacyAdminPage('tracks');

$user = requireAuthenticatedUser($pdo);
requireEditorOrAdmin($user);

$isAdmin = $user['role'] === 'admin';
$tagSuggestions = allTagNames($pdo);

/** Загружает трек и проверяет право на управление. */
$loadTrack = static function (PDO $pdo, int $trackId, array $user): array {
    $stmt = $pdo->prepare(
        'SELECT id, title, description, status, category_id, podcast_id,
                uploader_id, file_path, duration_seconds
         FROM tracks
         WHERE id = :id
         LIMIT 1'
    );

    $stmt->execute(['id' => $trackId]);
    $track = $stmt->fetch();

    if ($track === false || !canManageTrack($user, $track)) {
        adminRedirect('tracks.php', 'Материал не найден или нет прав.', 'error');
    }

    return $track;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCsrf();

    $action = (string) ($_POST['action'] ?? '');
    $trackId = intParam($_POST, 'track_id', 1);

    if ($trackId === null) {
        adminRedirect('tracks.php', 'Некорректный материал.', 'error');
    }

    $track = $loadTrack($pdo, $trackId, $user);

    // Подтянуть обложку из Яндекс.Музыки заново.
    if ($action === 'cover') {
        $cover = resolveCover($pdo, 'track', $trackId, true);

        adminRedirect(
            'tracks.php',
            $cover === null
                ? 'Не удалось найти обложку в Яндекс.Музыке.'
                : 'Обложка материала обновлена.',
            $cover === null ? 'error' : 'ok'
        );
    }

    if ($action === 'update') {
        $title = clip((string) ($_POST['title'] ?? ''), 200);
        $description = clip((string) ($_POST['description'] ?? ''), 10000);
        $status = (string) ($_POST['status'] ?? '');
        $tags = (string) ($_POST['tags'] ?? '');
        $duration = intParam($_POST, 'duration_seconds', 0) ?? 0;

        if ($title === '') {
            adminRedirect(
                'tracks.php?edit=' . $trackId,
                'Название не может быть пустым.',
                'error'
            );
        }

        if (!in_array($status, ['draft', 'published', 'hidden'], true)) {
            adminRedirect(
                'tracks.php?edit=' . $trackId,
                'Недопустимый статус.',
                'error'
            );
        }

        // Редактор публикует свои материалы, администратор — любые.
        $stmt = $pdo->prepare(
            'UPDATE tracks
             SET title = :title,
                 description = :description,
                 status = :status,
                 duration_seconds = :duration
             WHERE id = :id'
        );

        $stmt->execute([
            'title' => $title,
            'description' => $description !== '' ? $description : null,
            'status' => $status,
            'duration' => $duration > 0 ? $duration : null,
            'id' => $trackId,
        ]);

        syncTrackTags($pdo, $trackId, $tags);

        adminRedirect(
            'tracks.php',
            'Материал «' . $title . '» обновлён.'
        );
    }

    if ($action === 'delete') {
        if (!$isAdmin) {
            adminRedirect('tracks.php', 'Удалять материалы может только администратор.', 'error');
        }

        $pdo->beginTransaction();

        try {
            foreach ([
                'DELETE FROM statistics WHERE track_id = :id',
                'DELETE FROM playlist_tracks WHERE track_id = :id',
                'DELETE FROM playback_progress WHERE track_id = :id',
                'DELETE FROM reviews WHERE track_id = :id',
            ] as $sql) {
                $stmt = $pdo->prepare($sql);
                $stmt->execute(['id' => $trackId]);
            }

            $stmt = $pdo->prepare('DELETE FROM tracks WHERE id = :id');
            $stmt->execute(['id' => $trackId]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Ошибка удаления трека: ' . $e->getMessage());
            adminRedirect('tracks.php', 'Не удалось удалить материал.', 'error');
        }

        $absolute = resolveStoredAudioPath((string) $track['file_path']);

        if ($absolute !== null) {
            @unlink($absolute);
        }

        adminRedirect('tracks.php', 'Материал удалён.');
    }

    adminRedirect('tracks.php', 'Неизвестное действие.', 'error');
}

// ==================== Форма редактирования ====================

$editId = intParam($_GET, 'edit', 1);
$editTrack = null;
$editTags = '';

if ($editId !== null) {
    $editTrack = $loadTrack($pdo, $editId, $user);
    $editTags = trackTagsString($pdo, $editId);
}

// ==================== Список материалов ====================

$q = clip((string) ($_GET['q'] ?? ''), 120);
$statusFilter = (string) ($_GET['status'] ?? '');

$where = [];
$params = [];

if (!$isAdmin) {
    $where[] = 't.uploader_id = :uploader_id';
    $params['uploader_id'] = (int) $user['id'];
}

if ($q !== '') {
    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
    $where[] = '(t.title LIKE :search_title OR t.description LIKE :search_desc)';
    $params['search_title'] = '%' . $escaped . '%';
    $params['search_desc'] = $params['search_title'];
}

if (in_array($statusFilter, ['draft', 'published', 'hidden'], true)) {
    $where[] = 't.status = :status';
    $params['status'] = $statusFilter;
}

$whereSql = $where === [] ? '1 = 1' : implode(' AND ', $where);

$sql = "SELECT
            t.id,
            t.title,
            t.status,
            t.uploaded_at,
            t.duration_seconds,
            t.file_size_bytes,
            t.category_id,
            u.username,
            c.name AS category_name,
            (SELECT COUNT(*) FROM statistics s WHERE s.track_id = t.id) AS plays
        FROM tracks t
        LEFT JOIN users u ON u.id = t.uploader_id
        LEFT JOIN categories c ON c.id = t.category_id
        WHERE {$whereSql}
        ORDER BY t.uploaded_at DESC
        LIMIT 200";

$stmt = $pdo->prepare($sql);

foreach ($params as $name => $value) {
    $stmt->bindValue(':' . $name, $value, PDO::PARAM_STR);
}

$stmt->execute();
$tracks = $stmt->fetchAll();

$categories = $pdo->query(
    'SELECT id, name FROM categories ORDER BY name ASC'
)->fetchAll();

$statusLabels = [
    'draft' => 'Черновик',
    'published' => 'Опубликован',
    'hidden' => 'Скрыт',
];

renderAdminHeader('Материалы', $user, 'tracks');
?>

<?php if ($editTrack !== null): ?>
    <section class="panel panel-edit">
        <div class="panel-head">
            <h2>Редактирование #<?= e($editTrack['id']) ?></h2>
            <a class="btn btn-secondary" href="tracks.php">Закрыть</a>
        </div>

        <form method="post" action="tracks.php" class="form-grid">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="track_id" value="<?= e($editTrack['id']) ?>">

            <div class="form-row">
                <label for="title">Название</label>
                <input id="title" name="title" type="text" maxlength="200" required
                       value="<?= e($editTrack['title']) ?>">
            </div>

            <div class="form-row">
                <label for="description">Описание</label>
                <textarea id="description" name="description" rows="5"
                          maxlength="10000"><?= e($editTrack['description'] ?? '') ?></textarea>
            </div>

            <div class="form-row form-row-split">
                <div>
                    <label for="status">Статус</label>
                    <select id="status" name="status">
                        <?php foreach ($statusLabels as $value => $label): ?>
                            <option value="<?= e($value) ?>"
                                <?= $editTrack['status'] === $value ? 'selected' : '' ?>>
                                <?= e($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="duration_seconds">Длительность, сек</label>
                    <input id="duration_seconds" name="duration_seconds" type="number"
                           min="0" max="86400"
                           value="<?= e($editTrack['duration_seconds'] ?? '') ?>">
                </div>
            </div>

            <div class="form-row">
                <label for="tags">Теги (через запятую)</label>
                <input id="tags" name="tags" type="text" maxlength="500"
                       value="<?= e($editTags) ?>" placeholder="подкаст, интервью, новости"
                       list="tagSuggestions" autocomplete="off">
                <datalist id="tagSuggestions">
                    <?php foreach ($tagSuggestions as $tagSuggestion): ?>
                        <option value="<?= e($tagSuggestion) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>

            <div class="form-actions">
                <button class="btn" type="submit">Сохранить</button>
            </div>
        </form>

        <?php if ($isAdmin): ?>
            <form method="post" action="tracks.php" class="danger-zone"
                  data-confirm="Удалить материал вместе со статистикой?">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="track_id" value="<?= e($editTrack['id']) ?>">
                <button class="btn btn-danger" type="submit">Удалить материал</button>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>

<form class="filter-bar" method="get" action="tracks.php">
    <input type="search" name="q" value="<?= e($q) ?>"
           placeholder="Поиск по названию или описанию">
    <select name="status">
        <option value="">Все статусы</option>
        <?php foreach ($statusLabels as $value => $label): ?>
            <option value="<?= e($value) ?>"
                <?= $statusFilter === $value ? 'selected' : '' ?>>
                <?= e($label) ?>
            </option>
        <?php endforeach; ?>
    </select>
    <button class="btn" type="submit">Найти</button>
    <a class="btn btn-secondary" href="upload-form.php">Загрузить аудио</a>
</form>

<section class="panel">
    <div class="panel-head">
        <h2>Материалов: <?= e(count($tracks)) ?></h2>
    </div>

    <?php if ($tracks === []): ?>
        <p class="muted">Материалов пока нет. Загрузите первый аудиофайл.</p>
    <?php else: ?>
        <table class="data-table">
            <thead>
            <tr>
                <th>#</th>
                <th>Обложка</th>
                <th>Название</th>
                <th>Автор</th>
                <th>Категория</th>
                <th>Статус</th>
                <th>Прослушиваний</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($tracks as $track): ?>
                <tr>
                    <td><?= e($track['id']) ?></td>
                    <td>
                        <img class="admin-cover"
                             src="../cover.php?id=<?= e($track['id']) ?>"
                             alt="Обложка: <?= e($track['title'] ?? 'трек') ?>" loading="lazy" decoding="async" width="52" height="52">
                    </td>
                    <td>
                        <div class="cell-strong"><?= e($track['title']) ?></div>
                        <div class="cell-muted">
                            <?= e(gmdate('i:s', (int) ($track['duration_seconds'] ?? 0))) ?>
                            · <?= e(number_format((int) $track['file_size_bytes'] / 1048576, 1)) ?> МБ
                            · <?= e($track['uploaded_at']) ?>
                        </div>
                    </td>
                    <td><?= e($track['username'] ?? '—') ?></td>
                    <td><?= e($track['category_name'] ?? '—') ?></td>
                    <td>
                        <span class="badge badge-<?= e($track['status']) ?>">
                            <?= e($statusLabels[$track['status']] ?? $track['status']) ?>
                        </span>
                    </td>
                    <td><?= e($track['plays']) ?></td>
                    <td class="cell-actions">
                        <a class="btn btn-small"
                           href="tracks.php?edit=<?= e($track['id']) ?>">Править</a>
                        <a class="btn btn-small btn-secondary"
                           href="../stream.php?id=<?= e($track['id']) ?>" target="_blank"
                           rel="noopener">Слушать</a>
                        <form method="post" action="tracks.php" class="inline-form">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="cover">
                            <input type="hidden" name="track_id"
                                   value="<?= e($track['id']) ?>">
                            <button class="btn btn-small btn-secondary" type="submit"
                                    title="Подтянуть обложку из Яндекс.Музыки">
                                Обложка ↻
                            </button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<?php renderAdminFooter(); ?>
