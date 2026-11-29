<?php
declare(strict_types=1);

/**
 * API: коллекция («избранное») текущего пользователя.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('GET');
$user = requireAuth($pdo);

$stmt = $pdo->prepare(
    'SELECT id, track_id, track_title, track_artist, track_audio, track_cover, created_at
     FROM favorites
     WHERE user_id = :user_id
     ORDER BY created_at DESC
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
        'created_at' => (string) $row['created_at'],
    ];
}

jsonOut(['status' => 'ok', 'tracks' => $tracks]);
