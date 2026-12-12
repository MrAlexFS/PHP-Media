<?php
declare(strict_types=1);

/**
 * API: коллекция («избранное») текущего пользователя.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('GET');
$user = requireAuth($pdo);

$stmt = $pdo->prepare(
    'SELECT f.id, f.track_id, f.track_title, f.track_artist, f.track_audio,
            f.track_cover, f.created_at,
            COALESCE(NULLIF(f.track_duration, 0), t.duration_seconds, 0) AS track_duration
     FROM favorites f
     LEFT JOIN tracks t ON f.track_id = CONCAT(\'db_\', t.id)
     WHERE f.user_id = :user_id
     ORDER BY f.created_at DESC
     LIMIT 500'
);

$stmt->execute(['user_id' => (int) $user['id']]);

$tracks = [];

foreach ($stmt->fetchAll() as $row) {
    $tracks[] = [
        'id' => (int) $row['id'],
        'uid' => 'fav_' . (int) $row['id'],
        'track_id' => (string) $row['track_id'],
        'track_title' => (string) $row['track_title'],
        'track_artist' => (string) $row['track_artist'],
        'track_audio' => (string) $row['track_audio'],
        'track_cover' => (string) ($row['track_cover'] ?? ''),
        'duration' => (int) ($row['track_duration'] ?? 0),
        'created_at' => (string) $row['created_at'],
    ];
}

jsonOut(['status' => 'ok', 'tracks' => $tracks]);
