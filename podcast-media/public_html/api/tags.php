<?php
declare(strict_types=1);

/**
 * API: справочники для фильтров каталога.
 * Возвращает теги (с количеством опубликованных треков),
 * категории и подкасты.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('GET');
requireAuth($pdo);

$tagStmt = $pdo->prepare(
    "SELECT
         tg.id,
         tg.tag_name,
         COUNT(DISTINCT t.id) AS tracks_count
     FROM tags tg
     LEFT JOIN track_tags tt ON tt.tag_id = tg.id
     LEFT JOIN tracks t ON t.id = tt.track_id
                       AND t.status = 'published'
     GROUP BY tg.id, tg.tag_name
     HAVING tracks_count > 0
     ORDER BY tracks_count DESC, tg.tag_name ASC"
);

$tagStmt->execute();

$categoryStmt = $pdo->prepare(
    "SELECT
         c.id,
         c.name,
         c.slug,
         COUNT(t.id) AS tracks_count
     FROM categories c
     LEFT JOIN tracks t ON t.category_id = c.id
                       AND t.status = 'published'
     GROUP BY c.id, c.name, c.slug
     ORDER BY c.name ASC"
);

$categoryStmt->execute();

$podcastStmt = $pdo->prepare(
    "SELECT
         p.id,
         p.title,
         COUNT(t.id) AS tracks_count
     FROM podcasts p
     LEFT JOIN tracks t ON t.podcast_id = p.id
                       AND t.status = 'published'
     GROUP BY p.id, p.title
     ORDER BY p.title ASC"
);

$podcastStmt->execute();

$mapRows = static function (array $rows): array {
    $result = [];

    foreach ($rows as $row) {
        $result[] = [
            'id' => (int) $row['id'],
            'name' => (string) ($row['tag_name'] ?? $row['name'] ?? $row['title']),
            'slug' => isset($row['slug']) ? (string) $row['slug'] : null,
            'count' => (int) $row['tracks_count'],
        ];
    }

    return $result;
};

$podcastRows = $podcastStmt->fetchAll();
$podcasts = [];

foreach ($podcastRows as $row) {
    $podcastId = (int) $row['id'];

    $podcasts[] = [
        'id' => $podcastId,
        'name' => (string) $row['title'],
        'slug' => null,
        'count' => (int) $row['tracks_count'],
        'cover' => 'cover.php?podcast=' . $podcastId,
    ];
}

jsonOut([
    'status' => 'ok',
    'tags' => $mapRows($tagStmt->fetchAll()),
    'categories' => $mapRows($categoryStmt->fetchAll()),
    'podcasts' => $podcasts,
]);
