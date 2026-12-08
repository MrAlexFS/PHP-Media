<?php
declare(strict_types=1);

/**
 * Обратная связь «Моей волны».
 *
 * POST { action: like|dislike|clear, track_id }
 *   like    — нравится: +1 в wave_feedback и трек добавляется в коллекцию;
 *   dislike — не нравится: -1 и трек убирается из коллекции;
 *   clear   — сброс отметки.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('POST');
$user = requireAuth($pdo);
requireCsrf();

$data = requestData();

$action = (string) ($data['action'] ?? '');
$trackId = intParam($data, 'track_id', 1);

if ($trackId === null) {
    jsonFail(422, 'Не указан трек.');
}

if (!in_array($action, ['like', 'dislike', 'clear'], true)) {
    jsonFail(422, 'Неизвестное действие.');
}

$stmt = $pdo->prepare(
    'SELECT t.id, t.title, t.status, t.uploader_id, t.file_path
     FROM tracks t
     WHERE t.id = :id
     LIMIT 1'
);

$stmt->execute(['id' => $trackId]);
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

$userId = (int) $user['id'];

if ($action === 'clear') {
    $delete = $pdo->prepare(
        'DELETE FROM wave_feedback WHERE user_id = :user_id AND track_id = :track_id'
    );
    $delete->execute(['user_id' => $userId, 'track_id' => $trackId]);

    jsonOut(['status' => 'ok', 'action' => 'clear']);
}

$value = $action === 'like' ? 1 : -1;

$upsert = $pdo->prepare(
    'INSERT INTO wave_feedback (user_id, track_id, value)
     VALUES (:user_id, :track_id, :value)
     ON DUPLICATE KEY UPDATE value = VALUES(value)'
);

$upsert->execute([
    'user_id' => $userId,
    'track_id' => $trackId,
    'value' => $value,
]);

$favoriteKey = 'db_' . $trackId;

if ($value === 1) {
    // ♥ в волне = добавление в коллекцию.
    $insert = $pdo->prepare(
        'INSERT IGNORE INTO favorites
             (user_id, track_id, track_title, track_artist, track_audio, track_cover)
         VALUES
             (:user_id, :track_id, :title, :artist, :audio, :cover)'
    );

    $insert->execute([
        'user_id' => $userId,
        'track_id' => $favoriteKey,
        'title' => clip((string) $track['title'], 200),
        'artist' => 'VARO SOUND',
        'audio' => 'stream.php?id=' . $trackId,
        'cover' => 'cover.php?id=' . $trackId,
    ]);
} else {
    // «Не нравится» убирает трек из коллекции.
    $delete = $pdo->prepare(
        'DELETE FROM favorites WHERE user_id = :user_id AND track_id = :track_id'
    );
    $delete->execute(['user_id' => $userId, 'track_id' => $favoriteKey]);
}

$stats = $pdo->prepare(
    'SELECT
         SUM(value = 1) AS likes,
         SUM(value = -1) AS dislikes
     FROM wave_feedback
     WHERE user_id = :user_id'
);
$stats->execute(['user_id' => $userId]);
$counts = $stats->fetch();

jsonOut([
    'status' => 'ok',
    'action' => $action,
    'track_id' => $trackId,
    'likes' => (int) ($counts['likes'] ?? 0),
    'dislikes' => (int) ($counts['dislikes'] ?? 0),
]);
