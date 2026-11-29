<?php
declare(strict_types=1);

/**
 * Сводный отчёт по медиатеке для роли admin.
 * Все запросы — подготовленные выражения.
 */
function buildReport(PDO $pdo): array
{
    $count = static function (PDO $pdo, string $sql): int {
        $stmt = $pdo->prepare($sql);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    };

    $totals = [
        'tracks' => $count($pdo, 'SELECT COUNT(*) FROM tracks'),
        'published' => $count(
            $pdo,
            "SELECT COUNT(*) FROM tracks WHERE status = 'published'"
        ),
        'drafts' => $count(
            $pdo,
            "SELECT COUNT(*) FROM tracks WHERE status = 'draft'"
        ),
        'users' => $count($pdo, 'SELECT COUNT(*) FROM users'),
        'listeners' => $count(
            $pdo,
            "SELECT COUNT(*) FROM users WHERE role = 'listener'"
        ),
        'editors' => $count(
            $pdo,
            "SELECT COUNT(*) FROM users WHERE role = 'editor'"
        ),
        'admins' => $count(
            $pdo,
            "SELECT COUNT(*) FROM users WHERE role = 'admin'"
        ),
        'blocked' => $count(
            $pdo,
            'SELECT COUNT(*) FROM users WHERE is_active = 0'
        ),
        'listens' => $count($pdo, 'SELECT COUNT(*) FROM statistics'),
        'completed' => $count(
            $pdo,
            'SELECT COUNT(*) FROM statistics WHERE completed = 1'
        ),
        'playlists' => $count($pdo, 'SELECT COUNT(*) FROM playlists'),
        'tags' => $count($pdo, 'SELECT COUNT(*) FROM tags'),
        'listened_hours' => (int) round(
            $count($pdo, 'SELECT COALESCE(SUM(listened_seconds), 0) FROM statistics')
            / 3600
        ),
    ];

    $topTracks = $pdo->prepare(
        'SELECT
             t.id,
             t.title,
             t.duration_seconds,
             COUNT(s.id) AS plays,
             SUM(CASE WHEN s.completed = 1 THEN 1 ELSE 0 END) AS completed,
             COALESCE(SUM(s.listened_seconds), 0) AS seconds
         FROM tracks t
         JOIN statistics s ON s.track_id = t.id
         GROUP BY t.id, t.title, t.duration_seconds
         ORDER BY plays DESC, t.title ASC
         LIMIT 10'
    );
    $topTracks->execute();

    $byDay = $pdo->prepare(
        'SELECT
             DATE(listened_at) AS day,
             COUNT(*) AS plays,
             COUNT(DISTINCT user_id) AS listeners
         FROM statistics
         WHERE listened_at >= (CURRENT_DATE - INTERVAL 13 DAY)
         GROUP BY DATE(listened_at)
         ORDER BY day ASC'
    );
    $byDay->execute();

    $activeUsers = $pdo->prepare(
        'SELECT
             u.id,
             u.username,
             u.role,
             COUNT(s.id) AS plays,
             MAX(s.listened_at) AS last_listen
         FROM users u
         JOIN statistics s ON s.user_id = u.id
         GROUP BY u.id, u.username, u.role
         ORDER BY plays DESC
         LIMIT 10'
    );
    $activeUsers->execute();

    $recentUploads = $pdo->prepare(
        'SELECT
             t.id,
             t.title,
             t.status,
             t.uploaded_at,
             u.username
         FROM tracks t
         LEFT JOIN users u ON u.id = t.uploader_id
         ORDER BY t.uploaded_at DESC
         LIMIT 10'
    );
    $recentUploads->execute();

    $tags = $pdo->prepare(
        'SELECT
             tg.tag_name,
             COUNT(tt.track_id) AS tracks_count
         FROM tags tg
         LEFT JOIN track_tags tt ON tt.tag_id = tg.id
         GROUP BY tg.tag_name
         ORDER BY tracks_count DESC, tg.tag_name ASC
         LIMIT 15'
    );
    $tags->execute();

    return [
        'totals' => $totals,
        'topTracks' => $topTracks->fetchAll(),
        'byDay' => $byDay->fetchAll(),
        'activeUsers' => $activeUsers->fetchAll(),
        'recentUploads' => $recentUploads->fetchAll(),
        'tags' => $tags->fetchAll(),
    ];
}
