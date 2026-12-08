<?php
declare(strict_types=1);

/**
 * «Моя волна» — персональная бесконечная лента.
 *
 * GET api/wave.php?limit=10&category=&tag=&exclude=1,2,3
 *
 * Алгоритм:
 *   • берём только опубликованные материалы;
 *   • исключаем то, что пользователь отметил «не нравится»;
 *   • повышаем вес треков с любимыми тегами, популярных и свежих;
 *   • понижаем вес недавно прослушанных;
 *   • добавляем немного случайности, чтобы волна не повторялась.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('GET');
$user = requireAuth($pdo);

$limit = intParam($_GET, 'limit', 1) ?? 10;
$limit = min(max($limit, 1), 30);

$categoryId = intParam($_GET, 'category', 1);
$tag = clip((string) ($_GET['tag'] ?? ''), 80);

$exclude = [];

foreach (explode(',', (string) ($_GET['exclude'] ?? '')) as $part) {
    $value = (int) trim($part);

    if ($value > 0) {
        $exclude[] = $value;
    }
}

$exclude = array_values(array_unique(array_slice($exclude, 0, 100)));

$userId = (int) $user['id'];

// Вкусы пользователя по тегам: +1 за ♥, -1 за «не нравится».
$affinityStmt = $pdo->prepare(
    'SELECT tg.tag_name,
            SUM(CASE wf.value WHEN 1 THEN 1 ELSE -1 END) AS score
     FROM wave_feedback wf
     JOIN track_tags tt ON tt.track_id = wf.track_id
     JOIN tags tg ON tg.id = tt.tag_id
     WHERE wf.user_id = :user_id
     GROUP BY tg.tag_name
     HAVING score <> 0
     ORDER BY score DESC
     LIMIT 30'
);

$affinityStmt->execute(['user_id' => $userId]);
$affinity = [];

foreach ($affinityStmt->fetchAll() as $row) {
    $affinity[(string) $row['tag_name']] = (int) $row['score'];
}

$where = ["t.status = 'published'"];
$params = [
    'fb_user' => $userId,
    'recent_user' => $userId,
    'dislike_user' => $userId,
];

if ($categoryId !== null) {
    $where[] = 't.category_id = :category_id';
    $params['category_id'] = $categoryId;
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

$where[] = "NOT EXISTS (
    SELECT 1
    FROM wave_feedback dwf
    WHERE dwf.user_id = :dislike_user
      AND dwf.track_id = t.id
      AND dwf.value = -1
)";

$whereSql = implode(' AND ', $where);

$sql = "SELECT
            t.id,
            t.title,
            t.duration_seconds,
            t.uploaded_at,
            t.podcast_id,
            t.category_id,
            u.username,
            u.display_name,
            (
                SELECT COUNT(*)
                FROM statistics s
                WHERE s.track_id = t.id
            ) AS plays,
            (
                SELECT COUNT(*)
                FROM statistics s
                WHERE s.track_id = t.id
                  AND s.listened_at >= (NOW() - INTERVAL 30 DAY)
            ) AS plays30,
            (
                SELECT MAX(s.listened_at)
                FROM statistics s
                WHERE s.track_id = t.id
                  AND s.user_id = :recent_user
            ) AS last_played,
            (
                SELECT wf.value
                FROM wave_feedback wf
                WHERE wf.user_id = :fb_user
                  AND wf.track_id = t.id
                LIMIT 1
            ) AS feedback,
            (
                SELECT GROUP_CONCAT(DISTINCT tg.tag_name)
                FROM track_tags tt
                JOIN tags tg ON tg.id = tt.tag_id
                WHERE tt.track_id = t.id
            ) AS tag_list
        FROM tracks t
        LEFT JOIN users u ON u.id = t.uploader_id
        WHERE {$whereSql}
        ORDER BY t.uploaded_at DESC
        LIMIT 300";

$stmt = $pdo->prepare($sql);

foreach ($params as $name => $value) {
    $stmt->bindValue(':' . $name, $value, PDO::PARAM_STR);
}

$stmt->execute();
$rows = $stmt->fetchAll();

$scored = [];

foreach ($rows as $row) {
    $trackId = (int) $row['id'];
    $tags = $row['tag_list'] === null || $row['tag_list'] === ''
        ? []
        : explode(',', (string) $row['tag_list']);

    $score = 0.0;

    // Популярность и свежесть.
    $score += min((int) $row['plays30'], 20) * 1.0;
    $score += min((int) $row['plays'], 50) * 0.2;

    $uploadedTs = strtotime((string) $row['uploaded_at']);
    $daysOld = $uploadedTs === false
        ? 30
        : max(0, (int) floor((time() - $uploadedTs) / 86400));
    $score += max(0, 10 - $daysOld) * 0.6;

    // Любимые теги.
    $reason = '';

    foreach ($tags as $tagName) {
        $weight = $affinity[$tagName] ?? 0;

        if ($weight > 0) {
            $score += min($weight, 5) * 2.5;

            if ($reason === '') {
                $reason = 'Потому что вам нравится «' . $tagName . '»';
            }
        } elseif ($weight < 0) {
            $score -= min(abs($weight), 5) * 2.0;
        }
    }

    // Явные отметки.
    if ((int) ($row['feedback'] ?? 0) === 1) {
        $score += 8;
        $reason = 'Вы отметили этот трек ♥';
    }

    // Недавно слушали — снижаем приоритет.
    if (!empty($row['last_played'])) {
        $lastTs = strtotime((string) $row['last_played']);

        if ($lastTs !== false) {
            $hours = (time() - $lastTs) / 3600;

            if ($hours < 24) {
                $score -= 12;
            } elseif ($hours < 72) {
                $score -= 6;
            } elseif ($hours < 168) {
                $score -= 2;
            }
        }
    }

    if (in_array($trackId, $exclude, true)) {
        $score -= 100;
    }

    // Немного случайности, чтобы порядок менялся от запроса к запросу.
    $score += random_int(0, 250) / 100;

    if ($reason === '') {
        $reason = (int) $row['plays30'] > 0
            ? 'Популярно сейчас'
            : 'Новое для вас';
    }

    $author = trim((string) ($row['display_name'] ?? ''));

    if ($author === '') {
        $author = trim((string) ($row['username'] ?? ''));
    }

    if ($author === '') {
        $author = 'VARO SOUND';
    }

    $scored[] = [
        'score' => $score,
        'reason' => $reason,
        'track' => [
            'id' => $trackId,
            'uid' => 'db_' . $trackId,
            'title' => (string) $row['title'],
            'author' => $author,
            'duration' => (int) ($row['duration_seconds'] ?? 0),
            'cover' => 'cover.php?id=' . $trackId,
            'audio' => 'stream.php?id=' . $trackId,
            'download' => 'download.php?id=' . $trackId,
            'tags' => $tags,
            'podcast_id' => $row['podcast_id'] === null
                ? null
                : (int) $row['podcast_id'],
            'isPodcast' => $row['podcast_id'] !== null,
            'podcast_cover' => $row['podcast_id'] === null
                ? null
                : 'cover.php?podcast=' . (int) $row['podcast_id'],
        ],
    ];
}

usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

// Берём пул лучших и перемешиваем: так волна ощущается «живой».
$poolSize = min(count($scored), max($limit * 3, $limit));
$pool = array_slice($scored, 0, $poolSize);
shuffle($pool);

$selected = array_slice($pool, 0, $limit);

// Если всё исключено (небольшая библиотека) — не оставляем пустоту.
$reset = false;

if ($selected === [] && $scored !== []) {
    shuffle($scored);
    $selected = array_slice($scored, 0, $limit);
    $reset = true;
}

$tracks = [];
$reasons = [];

foreach ($selected as $item) {
    $tracks[] = $item['track'];
    $reasons[] = $item['reason'];
}

jsonOut([
    'status' => 'ok',
    'tracks' => $tracks,
    'reasons' => $reasons,
    'reset' => $reset,
    'filters' => [
        'category' => $categoryId,
        'tag' => $tag,
    ],
    'total_published' => count($scored),
]);
