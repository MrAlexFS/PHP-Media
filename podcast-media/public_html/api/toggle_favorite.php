<?php
declare(strict_types=1);

/**
 * API: добавление/удаление трека из коллекции («избранное»).
 * POST JSON: { track_id, track_title, track_artist, track_audio, track_cover }
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('POST');
$user = requireAuth($pdo);
requireCsrf();

$data = requestData();

$trackId = clip((string) ($data['track_id'] ?? ''), 100);
$title = clip((string) ($data['track_title'] ?? ''), 200);
$artist = clip((string) ($data['track_artist'] ?? ''), 200);
$audio = clip((string) ($data['track_audio'] ?? ''), 500);
$cover = clip((string) ($data['track_cover'] ?? ''), 500);
$duration = max(0, (int) ($data['duration'] ?? $data['track_duration'] ?? 0));

if ($duration > 36000) {
    $duration = (int) round($duration / 1000);
}

if ($trackId === '' || $title === '' || $artist === '') {
    jsonFail(422, 'Недостаточно данных о треке.');
}

// Для записей из БД метаданные берём с сервера,
// а не из браузера.
if (preg_match('/\Adb_(\d+)\z/', $trackId, $matches)) {
    $stmt = $pdo->prepare(
        'SELECT t.id, t.title, t.duration_seconds, t.status, t.uploader_id,
                t.cover_path IS NOT NULL AS has_cover
         FROM tracks t
         WHERE t.id = :id
         LIMIT 1'
    );

    $stmt->execute(['id' => (int) $matches[1]]);
    $track = $stmt->fetch();

    if (
        $track === false
        || (
            $track['status'] !== 'published'
            && !canManageTrack($user, $track)
        )
    ) {
        jsonFail(404, 'Аудиоматериал не найден.');
    }

    $title = clip((string) $track['title'], 200);
    $artist = 'VARO SOUND';
    $audio = 'stream.php?id=' . (int) $track['id'];
    $cover = (int) $track['has_cover'] === 1
        ? 'cover.php?id=' . (int) $track['id']
        : '';
    $dbDuration = (int) ($track['duration_seconds'] ?? 0);

    if ($duration === 0 && $dbDuration > 0) {
        $duration = $dbDuration;
    } elseif ($duration > 0 && $dbDuration === 0) {
        $durationStmt = $pdo->prepare(
            'UPDATE tracks SET duration_seconds = :duration WHERE id = :id'
        );
        $durationStmt->execute([
            'duration' => $duration,
            'id' => (int) $track['id'],
        ]);
    }
}

$userId = (int) $user['id'];

$stmt = $pdo->prepare(
    'SELECT id FROM favorites WHERE user_id = :user_id AND track_id = :track_id LIMIT 1'
);

$stmt->execute(['user_id' => $userId, 'track_id' => $trackId]);
$existing = $stmt->fetchColumn();

if ($existing !== false) {
    $stmt = $pdo->prepare(
        'DELETE FROM favorites WHERE user_id = :user_id AND track_id = :track_id'
    );

    $stmt->execute(['user_id' => $userId, 'track_id' => $trackId]);

    jsonOut([
        'status' => 'removed',
        'message' => 'Трек удалён из коллекции.',
    ]);
}

$stmt = $pdo->prepare(
    'INSERT INTO favorites
         (user_id, track_id, track_title, track_artist, track_audio, track_cover, track_duration)
     VALUES
         (:user_id, :track_id, :title, :artist, :audio, :cover, :duration)'
);

$stmt->execute([
    'user_id' => $userId,
    'track_id' => $trackId,
    'title' => $title,
    'artist' => $artist,
    'audio' => $audio,
    'cover' => $cover !== '' ? $cover : null,
    'duration' => $duration,
]);

jsonOut([
    'status' => 'added',
    'message' => 'Трек добавлен в коллекцию.',
]);
