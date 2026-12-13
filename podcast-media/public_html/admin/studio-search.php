<?php
declare(strict_types=1);

/**
 * Поиск по материалам студий для редактора.
 * Работает как фрагмент рабочей области.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';
require_once dirname(__DIR__, 2) . '/app/Services/StudioMediaService.php';

redirectLegacyAdminPage('search');

$user = requireAuthenticatedUser($pdo);
requireEditorRole($user);

$typeLabels = [
    'all' => 'Все',
    'track' => 'Трек',
    'artist' => 'Исполнитель',
    'album' => 'Альбом',
    'playlist' => 'Плейлист',
];

$type = strtolower(trim((string) ($_GET['type'] ?? 'all')));
if (!isset($typeLabels[$type])) $type = 'all';

$q = clip(trim((string) ($_GET['q'] ?? '')), 160);
$submissionId = intParam($_GET, 'submission', 1);
$artistId = intParam($_GET, 'artist', 1);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $postedType = strtolower(trim((string) ($_POST['type'] ?? '')));
    $postedQ = clip(trim((string) ($_POST['q'] ?? '')), 160);

    if (isset($typeLabels[$postedType])) $type = $postedType;
    $q = $postedQ;
}

$backUrl = 'studio-search.php?type=' . rawurlencode($type);
if ($q !== '') $backUrl .= '&q=' . rawurlencode($q);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCsrf();

    $deleteId = intParam($_POST, 'submission_id', 1);

    if ($deleteId === null) {
        adminRedirect($backUrl, 'Некорректный материал.', 'error');
    }

    $stmt = $pdo->prepare(
        'SELECT id, title, kind, audio_path, cover_path, banner_path
         FROM studio_submissions WHERE id = :id LIMIT 1'
    );
    $stmt->execute(['id' => $deleteId]);
    $deleteRow = $stmt->fetch();

    if ($deleteRow === false) {
        adminRedirect($backUrl, 'Материал не найден.', 'error');
    }

    $media = new StudioMediaService();

    try {
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM studio_submissions WHERE id = :id')
            ->execute(['id' => $deleteId]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        adminRedirect($backUrl, 'Не удалось удалить материал.', 'error');
    }

    $media->delete($deleteRow['cover_path'] ?? null, 'cover');
    $media->delete($deleteRow['banner_path'] ?? null, 'banner');
    $media->delete($deleteRow['audio_path'] ?? null, 'audio');

    adminRedirect($backUrl, 'Материал «' . $deleteRow['title'] . '» удалён.');
}

$kindLabels = [
    'music' => 'Трек',
    'album' => 'Альбом',
    'playlist' => 'Плейлист',
];

$statusLabels = [
    'pending' => 'На проверке',
    'approved' => 'Одобрено',
    'rejected' => 'Отклонено',
];

$detail = null;
$collectionTracks = [];
$artist = null;
$artistSubmissions = [];
$results = [];
$artistResults = [];

if ($submissionId !== null) {
    $stmt = $pdo->prepare(
        'SELECT s.*, st.id AS studio_id, st.name AS studio_name, st.bio AS studio_bio,
                st.avatar_path AS studio_avatar, u.username, u.display_name
         FROM studio_submissions s
         JOIN artist_studios st ON st.id = s.studio_id
         JOIN users u ON u.id = s.user_id
         WHERE s.id = :id LIMIT 1'
    );
    $stmt->execute(['id' => $submissionId]);
    $detail = $stmt->fetch() ?: null;

    if ($detail !== null && in_array($detail['kind'], ['album', 'playlist'], true)) {
        $stmt = $pdo->prepare(
            'SELECT s.id, s.title, s.artist, s.album, s.status, s.cover_path
             FROM studio_collection_tracks ct
             JOIN studio_submissions s ON s.id = ct.submission_id
             WHERE ct.collection_id = :id
             ORDER BY ct.sort_order ASC, ct.added_at ASC'
        );
        $stmt->execute(['id' => $submissionId]);
        $collectionTracks = $stmt->fetchAll() ?: [];
    }
} elseif ($artistId !== null) {
    $stmt = $pdo->prepare(
        'SELECT st.*, u.username, u.display_name
         FROM artist_studios st JOIN users u ON u.id = st.user_id
         WHERE st.id = :id LIMIT 1'
    );
    $stmt->execute(['id' => $artistId]);
    $artist = $stmt->fetch() ?: null;

    if ($artist !== null) {
        $stmt = $pdo->prepare(
            'SELECT id, title, artist, album, kind, status, created_at, cover_path, audio_path
             FROM studio_submissions
             WHERE studio_id = :studio_id
             ORDER BY created_at DESC, id DESC'
        );
        $stmt->execute(['studio_id' => $artistId]);
        $artistSubmissions = $stmt->fetchAll() ?: [];
    }
} elseif ($type === 'artist') {
    $where = [];
    $params = [];

    if ($q !== '') {
        $where[] = '(st.name LIKE :q_name OR u.username LIKE :q_user OR u.display_name LIKE :q_display)';
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $params['q_name'] = $like;
        $params['q_user'] = $like;
        $params['q_display'] = $like;
    }

    $whereSql = $where === [] ? '1 = 1' : implode(' AND ', $where);

    $stmt = $pdo->prepare(
        "SELECT st.id, st.name, st.bio, st.avatar_path, u.username, u.display_name,
                COUNT(s.id) AS total,
                SUM(CASE WHEN s.status = 'pending' THEN 1 ELSE 0 END) AS pending
         FROM artist_studios st
         JOIN users u ON u.id = st.user_id
         LEFT JOIN studio_submissions s ON s.studio_id = st.id
         WHERE {$whereSql}
         GROUP BY st.id, st.name, st.bio, st.avatar_path, u.username, u.display_name
         ORDER BY st.name ASC
         LIMIT 100"
    );
    $stmt->execute($params);
    $artistResults = $stmt->fetchAll() ?: [];
} else {
    $where = [];
    $params = [];

    $kindMap = ['track' => 'music', 'album' => 'album', 'playlist' => 'playlist'];

    if (isset($kindMap[$type])) {
        $where[] = 's.kind = :kind';
        $params['kind'] = $kindMap[$type];
    }

    if ($q !== '') {
        $where[] = '(s.title LIKE :q_title OR s.artist LIKE :q_artist
            OR s.album LIKE :q_album OR s.description LIKE :q_description
            OR s.lyrics LIKE :q_lyrics OR st.name LIKE :q_studio)';
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $params['q_title'] = $like;
        $params['q_artist'] = $like;
        $params['q_album'] = $like;
        $params['q_description'] = $like;
        $params['q_lyrics'] = $like;
        $params['q_studio'] = $like;
    }

    $whereSql = $where === [] ? '1 = 1' : implode(' AND ', $where);

    $stmt = $pdo->prepare(
        "SELECT s.id, s.title, s.artist, s.album, s.kind, s.status, s.created_at,
                s.cover_path, s.audio_path, st.name AS studio_name, u.username
         FROM studio_submissions s
         JOIN artist_studios st ON st.id = s.studio_id
         JOIN users u ON u.id = s.user_id
         WHERE {$whereSql}
         ORDER BY s.created_at DESC, s.id DESC
         LIMIT 100"
    );
    $stmt->execute($params);
    $results = $stmt->fetchAll() ?: [];
}

function studioSearchUrl(string $type, string $q, array $extra = []): string
{
    $query = ['type' => $type];
    if ($q !== '') $query['q'] = $q;
    $query += $extra;

    return 'studio-search.php?' . http_build_query($query);
}

renderAdminHeader('Поиск по студии', $user, 'search');
?>
<section class="studio-search">
    <div class="studio-search-head">
        <div>
            <span class="workspace-kicker">Каталог редактора</span>
            <h2>Поиск материалов</h2>
            <p>Найдите трек, исполнителя, альбом или плейлист, откройте полную информацию и при необходимости удалите материал.</p>
        </div>
    </div>

    <form method="get" action="studio-search.php" class="studio-search-form">
        <label class="studio-search-query">
            <span>Поисковый запрос</span>
            <input type="search" name="q" value="<?= e($q) ?>" placeholder="Название, исполнитель, студия…" autocomplete="off">
        </label>
        <label class="studio-search-type">
            <span>Искать</span>
            <select name="type">
                <?php foreach ($typeLabels as $key => $label): ?>
                    <option value="<?= e($key) ?>"<?= $type === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="btn studio-search-submit" type="submit">Найти</button>
    </form>

    <div class="studio-search-tabs">
        <?php foreach ($typeLabels as $key => $label): ?>
            <a class="studio-search-tab<?= $type === $key ? ' is-active' : '' ?>"
               href="<?= e(studioSearchUrl($key, $q)) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </div>

    <?php if ($detail): ?>
        <div class="studio-search-back">
            <a href="<?= e($backUrl) ?>">← Назад к результатам</a>
        </div>

        <article class="studio-search-detail">
            <div class="studio-search-detail-hero">
                <?php if (!empty($detail['cover_path'])): ?>
                    <img src="../studio_media.php?type=cover&id=<?= (int) $detail['id'] ?>" alt="">
                <?php else: ?>
                    <span class="studio-search-cover-empty">—</span>
                <?php endif; ?>
                <div>
                    <span class="studio-search-kind"><?= e($kindLabels[$detail['kind']] ?? 'Материал') ?></span>
                    <h3><?= e($detail['title']) ?></h3>
                    <p><?= e($detail['artist']) ?><?= $detail['album'] !== '' ? ' · ' . e($detail['album']) : '' ?></p>
                    <span class="badge badge-<?= e($detail['status']) ?>"><?= e($statusLabels[$detail['status']] ?? $detail['status']) ?></span>
                </div>
            </div>

            <dl class="studio-search-meta">
                <div><dt>Студия</dt><dd><?= e($detail['studio_name']) ?></dd></div>
                <div><dt>Пользователь</dt><dd><?= e($detail['display_name'] ?: $detail['username']) ?></dd></div>
                <div><dt>Добавлено</dt><dd><?= e($detail['created_at']) ?></dd></div>
                <?php if (!empty($detail['album'])): ?><div><dt>Альбом</dt><dd><?= e($detail['album']) ?></dd></div><?php endif; ?>
            </dl>

            <?php if (!empty($detail['description'])): ?>
                <p class="studio-search-description"><?= nl2br(e($detail['description'])) ?></p>
            <?php endif; ?>

            <?php if (!empty($detail['lyrics'])): ?>
                <div class="studio-search-lyrics">
                    <strong>Текст песни</strong>
                    <pre><?= e($detail['lyrics']) ?></pre>
                </div>
            <?php endif; ?>

            <?php if ($detail['kind'] === 'music' && !empty($detail['audio_path'])): ?>
                <audio controls preload="metadata" src="../studio_audio.php?id=<?= (int) $detail['id'] ?>"></audio>
            <?php endif; ?>

            <?php if ($collectionTracks !== []): ?>
                <div class="studio-search-collection">
                    <strong>Материалы в коллекции</strong>
                    <?php foreach ($collectionTracks as $item): ?>
                        <a href="<?= e(studioSearchUrl($type, $q, ['submission' => (int) $item['id']])) ?>">
                            <?= e($item['title']) ?>
                            <small><?= e($item['artist']) ?> · <?= e($statusLabels[$item['status']] ?? $item['status']) ?></small>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <form method="post" action="studio-search.php" class="studio-search-delete" data-confirm="Удалить материал «<?= e($detail['title']) ?>»?">
                <?= csrfField() ?>
                <input type="hidden" name="submission_id" value="<?= (int) $detail['id'] ?>">
                <input type="hidden" name="type" value="<?= e($type) ?>">
                <input type="hidden" name="q" value="<?= e($q) ?>">
                <button class="btn btn-danger" type="submit">Удалить материал</button>
            </form>
        </article>
    <?php elseif ($artist): ?>
        <div class="studio-search-back"><a href="<?= e($backUrl) ?>">← Назад к результатам</a></div>
        <section class="studio-search-artist">
            <div class="studio-search-artist-head">
                <?php if (!empty($artist['avatar_path'])): ?>
                    <img src="../studio_media.php?type=avatar&id=<?= (int) $artist['id'] ?>" alt="">
                <?php else: ?>
                    <span class="studio-search-avatar-empty">—</span>
                <?php endif; ?>
                <div>
                    <span class="studio-search-kind">Исполнитель</span>
                    <h3><?= e($artist['name']) ?></h3>
                    <p><?= e($artist['display_name'] ?: $artist['username']) ?></p>
                    <?php if (!empty($artist['bio'])): ?><p><?= e($artist['bio']) ?></p><?php endif; ?>
                </div>
            </div>

            <div class="studio-search-results">
                <?php foreach ($artistSubmissions as $item): ?>
                    <a class="studio-search-result"
                       href="<?= e(studioSearchUrl($type, $q, ['submission' => (int) $item['id']])) ?>">
                        <span class="studio-search-result-cover<?= empty($item['cover_path']) ? ' is-empty' : '' ?>">
                            <?php if (!empty($item['cover_path'])): ?>
                                <img src="../studio_media.php?type=cover&id=<?= (int) $item['id'] ?>" alt="">
                            <?php else: ?>—<?php endif; ?>
                        </span>
                        <span class="studio-search-result-copy">
                            <strong><?= e($item['title']) ?></strong>
                            <small><?= e($item['artist']) ?> · <?= e($kindLabels[$item['kind']] ?? 'Материал') ?></small>
                        </span>
                        <span class="badge badge-<?= e($item['status']) ?>"><?= e($statusLabels[$item['status']] ?? $item['status']) ?></span>
                        <span class="studio-search-arrow">›</span>
                    </a>
                <?php endforeach; ?>
            </div>
        </section>
    <?php elseif ($type === 'artist'): ?>
        <?php if ($artistResults === []): ?>
            <div class="workspace-empty"><strong>Ничего не найдено</strong><p>Попробуйте другой запрос.</p></div>
        <?php else: ?>
            <div class="studio-search-results">
                <?php foreach ($artistResults as $item): ?>
                    <a class="studio-search-result"
                       href="<?= e(studioSearchUrl('artist', $q, ['artist' => (int) $item['id']])) ?>">
                        <span class="studio-search-result-cover studio-search-result-avatar<?= empty($item['avatar_path']) ? ' is-empty' : '' ?>">
                            <?php if (!empty($item['avatar_path'])): ?>
                                <img src="../studio_media.php?type=avatar&id=<?= (int) $item['id'] ?>" alt="">
                            <?php else: ?>—<?php endif; ?>
                        </span>
                        <span class="studio-search-result-copy">
                            <strong><?= e($item['name']) ?></strong>
                            <small><?= e($item['display_name'] ?: $item['username']) ?> · <?= (int) $item['total'] ?> материалов</small>
                        </span>
                        <span class="studio-search-arrow">›</span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php else: ?>
        <?php if ($results === []): ?>
            <div class="workspace-empty">
                <strong>Ничего не найдено</strong>
                <p><?= $q !== '' ? 'По запросу «' . e($q) . '» материалов нет.' : 'Начните поиск по названию, исполнителю, студии или тексту.' ?></p>
            </div>
        <?php else: ?>
            <div class="studio-search-results">
                <?php foreach ($results as $item): ?>
                    <a class="studio-search-result"
                       href="<?= e(studioSearchUrl($type, $q, ['submission' => (int) $item['id']])) ?>">
                        <span class="studio-search-result-cover<?= empty($item['cover_path']) ? ' is-empty' : '' ?>">
                            <?php if (!empty($item['cover_path'])): ?>
                                <img src="../studio_media.php?type=cover&id=<?= (int) $item['id'] ?>" alt="">
                            <?php else: ?>—<?php endif; ?>
                        </span>
                        <span class="studio-search-result-copy">
                            <strong><?= e($item['title']) ?></strong>
                            <small><?= e($item['artist']) ?> · <?= e($kindLabels[$item['kind']] ?? 'Материал') ?> · <?= e($item['studio_name']) ?></small>
                        </span>
                        <span class="badge badge-<?= e($item['status']) ?>"><?= e($statusLabels[$item['status']] ?? $item['status']) ?></span>
                        <span class="studio-search-arrow">›</span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php renderAdminFooter(); ?>
