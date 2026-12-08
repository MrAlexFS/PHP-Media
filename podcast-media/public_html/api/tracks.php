<?php
declare(strict_types=1);

/**
 * API каталога аудиоматериалов.
 *
 * GET-параметры:
 *   q        — поиск по названию, описанию, тегам и автору;
 *   tag      — фильтр по тегу;
 *   category — фильтр по категории;
 *   podcast  — фильтр по подкасту;
 *   mine     — только свои материалы (editor/admin);
 *   status   — draft|published|hidden|all (только editor/admin);
 *   sort     — new|old|title|popular;
 *   limit    — 1..100 (по умолчанию 50);
 *   offset   — смещение выборки.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('GET');

$user = requireAuth($pdo);

$q = clip((string) ($_GET['q'] ?? ''), 120);
$tag = clip((string) ($_GET['tag'] ?? ''), 80);
$sort = (string) ($_GET['sort'] ?? 'new');
$mine = isset($_GET['mine']) && $_GET['mine'] !== '0';
$status = (string) ($_GET['status'] ?? '');

$limit = intParam($_GET, 'limit', 1) ?? 50;
$limit = min($limit, 100);
$offset = intParam($_GET, 'offset', 0) ?? 0;

$categoryId = intParam($_GET, 'category', 1);
$podcastId = intParam($_GET, 'podcast', 1);

// Значения подставляются только через плейсхолдеры,
// текст SQL собирается из фиксированных фрагментов.
$where = [];
$params = [];

$isManager = in_array($user['role'], ['editor', 'admin'], true);

if ($status === 'all' && $isManager) {
    // Без ограничения по статусу.
} elseif (
    in_array($status, ['draft', 'published', 'hidden'], true)
    && $isManager
) {
    $where[] = 't.status = :status';
    $params['status'] = $status;
} else {
    $where[] = "t.status = 'published'";
}

if ($mine) {
    if (!$isManager) {
        jsonFail(403, 'Фильтр доступен только редакторам и администраторам.');
    }

    $where[] = 't.uploader_id = :mine_user';
    $params['mine_user'] = (int) $user['id'];
}

if ($q !== '') {
    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);

    // PDO с native prepares не позволяет повторно использовать один
    // и тот же именованный параметр, поэтому имена разные.
    $where[] = "(t.title LIKE :search_title
                 OR t.description LIKE :search_desc
                 OR EXISTS (
                     SELECT 1
                     FROM track_tags stt
                     JOIN tags stg ON stg.id = stt.tag_id
                     WHERE stt.track_id = t.id
                       AND stg.tag_name LIKE :search_tag
                 )
                 OR EXISTS (
                     SELECT 1
                     FROM podcasts sp
                     WHERE sp.id = t.podcast_id
                       AND sp.title LIKE :search_podcast
                 ))";

    $searchValue = '%' . $escaped . '%';
    $params['search_title'] = $searchValue;
    $params['search_desc'] = $searchValue;
    $params['search_tag'] = $searchValue;
    $params['search_podcast'] = $searchValue;
}

if ($tag !== '') {
    $where[] = "EXISTS (
        SELECT 1
        FROM track_tags ftt
        JOIN tags ftg ON ftg.id = ftt.tag_id
        WHERE ftt.track_id = t.id
          AND ftg.tag_name = :tag_name
    )";

    $params['tag_name'] = $tag;
}

if ($categoryId !== null) {
    $where[] = 't.category_id = :category_id';
    $params['category_id'] = $categoryId;
}

if ($podcastId !== null) {
    $where[] = 't.podcast_id = :podcast_id';
    $params['podcast_id'] = $podcastId;
}

$orderBy = match ($sort) {
    'old' => 't.uploaded_at ASC, t.id ASC',
    'title' => 't.title ASC, t.id ASC',
    'popular' => 'plays DESC, t.uploaded_at DESC',
    default => 't.uploaded_at DESC, t.id DESC',
};

$whereSql = $where === [] ? '1 = 1' : implode(' AND ', $where);

$sql = "SELECT
            t.id,
            t.title,
            t.description,
            t.duration_seconds,
            t.status,
            t.uploaded_at,
            t.podcast_id,
            t.uploader_id,
            t.category_id,
            t.cover_path IS NOT NULL AS has_cover,
            c.name AS category_name,
            p.title AS podcast_title,
            u.username AS uploader_username,
            u.display_name AS uploader_display_name,
            (
                SELECT COUNT(*)
                FROM statistics s
                WHERE s.track_id = t.id
            ) AS plays,
            (
                SELECT GROUP_CONCAT(
                    DISTINCT tg.tag_name
                    ORDER BY tg.tag_name SEPARATOR ','
                )
                FROM track_tags tt
                JOIN tags tg ON tg.id = tt.tag_id
                WHERE tt.track_id = t.id
            ) AS tag_list
        FROM tracks t
        LEFT JOIN categories c ON c.id = t.category_id
        LEFT JOIN podcasts p ON p.id = t.podcast_id
        LEFT JOIN users u ON u.id = t.uploader_id
        WHERE {$whereSql}
        ORDER BY {$orderBy}
        LIMIT :limit OFFSET :offset";

$stmt = $pdo->prepare($sql);

foreach ($params as $name => $value) {
    $stmt->bindValue(':' . $name, $value, PDO::PARAM_STR);
}

$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();

$rows = $stmt->fetchAll();
$tracks = [];

foreach ($rows as $row) {
    $trackId = (int) $row['id'];
    $tags = $row['tag_list'] === null || $row['tag_list'] === ''
        ? []
        : explode(',', (string) $row['tag_list']);

    $author = trim((string) (
        $row['uploader_display_name'] ?? ''
    ));

    if ($author === '') {
        $author = trim((string) ($row['uploader_username'] ?? ''));
    }

    if ($author === '') {
        $author = 'VARO SOUND';
    }

    $tracks[] = [
        'id' => $trackId,
        'uid' => 'db_' . $trackId,
        'title' => (string) $row['title'],
        'author' => $author,
        'description' => (string) ($row['description'] ?? ''),
        'duration' => (int) ($row['duration_seconds'] ?? 0),
        'status' => (string) $row['status'],
        'plays' => (int) $row['plays'],
        'uploaded_at' => (string) $row['uploaded_at'],
        'category' => $row['category_name'],
        'podcast' => $row['podcast_title'],
        'podcast_id' => $row['podcast_id'] === null
            ? null
            : (int) $row['podcast_id'],
        'isPodcast' => $row['podcast_id'] !== null,
        'podcast_cover' => $row['podcast_id'] === null
            ? null
            : 'cover.php?podcast=' . (int) $row['podcast_id'],
        'tags' => $tags,
        // cover.php сам подтянет изображение из Яндекс.Музыки,
        // если для материала ещё нет своей обложки.
        'cover' => 'cover.php?id=' . $trackId,
        'audio' => 'stream.php?id=' . $trackId,
        'download' => 'download.php?id=' . $trackId,
        'canManage' => canManageTrack($user, [
            'uploader_id' => $row['uploader_id'],
        ]),
    ];
}

// Общее количество для пагинации.
$countStmt = $pdo->prepare(
    "SELECT COUNT(*) AS total
     FROM tracks t
     WHERE {$whereSql}"
);

foreach ($params as $name => $value) {
    $countStmt->bindValue(':' . $name, $value, PDO::PARAM_STR);
}

$countStmt->execute();
$total = (int) $countStmt->fetchColumn();

jsonOut([
    'status' => 'ok',
    'tracks' => $tracks,
    'total' => $total,
    'limit' => $limit,
    'offset' => $offset,
]);
