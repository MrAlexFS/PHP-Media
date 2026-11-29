<?php
declare(strict_types=1);

/**
 * API: отметка прогресса прослушивания.
 *
 * POST JSON:
 *   listen_id — идентификатор события статистики (X-Listen-Id);
 *   track_id  — ID трека;
 *   position  — текущая позиция в секундах;
 *   completed — 1, если трек дослушан.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('POST');
$user = requireAuth($pdo);
requireCsrf();

$data = requestData();

$trackId = intParam($data, 'track_id', 1);
$position = intParam($data, 'position', 0) ?? 0;
$listenId = intParam($data, 'listen_id', 1);
$completed = (int) ($data['completed'] ?? 0) === 1 ? 1 : 0;

if ($trackId === null) {
    jsonFail(422, 'Не указан трек.');
}

$position = min($position, 24 * 60 * 60);

// Проверяем существование и доступность трека.
$stmt = $pdo->prepare(
    'SELECT id, status, uploader_id, duration_seconds
     FROM tracks
     WHERE id = :id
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

$duration = (int) ($track['duration_seconds'] ?? 0);

if ($duration > 0 && $position >= $duration - 5) {
    $completed = 1;
}

// Обновляем событие, созданное при старте прослушивания.
if ($listenId !== null) {
    $update = $pdo->prepare(
        'UPDATE statistics
         SET listened_seconds = GREATEST(listened_seconds, :seconds),
             completed = GREATEST(completed, :completed)
         WHERE id = :listen_id
           AND user_id = :user_id
           AND track_id = :track_id'
    );

    $update->execute([
        'seconds' => $position,
        'completed' => $completed,
        'listen_id' => $listenId,
        'user_id' => (int) $user['id'],
        'track_id' => $trackId,
    ]);
} else {
    // Если браузер не передал X-Listen-Id, обновляем последнее
    // событие этого трека за последние 10 минут.
    $find = $pdo->prepare(
        'SELECT id
         FROM statistics
         WHERE user_id = :user_id
           AND track_id = :track_id
           AND listened_at >= (NOW() - INTERVAL 10 MINUTE)
         ORDER BY listened_at DESC
         LIMIT 1'
    );

    $find->execute([
        'user_id' => (int) $user['id'],
        'track_id' => $trackId,
    ]);

    $existingId = $find->fetchColumn();

    if ($existingId === false) {
        $insert = $pdo->prepare(
            'INSERT INTO statistics
                 (track_id, user_id, listened_seconds, completed)
             VALUES (:track_id, :user_id, :seconds, :completed)'
        );

        $insert->execute([
            'track_id' => $trackId,
            'user_id' => (int) $user['id'],
            'seconds' => $position,
            'completed' => $completed,
        ]);
    } else {
        $update = $pdo->prepare(
            'UPDATE statistics
             SET listened_seconds = GREATEST(listened_seconds, :seconds),
                 completed = GREATEST(completed, :completed)
             WHERE id = :id'
        );

        $update->execute([
            'seconds' => $position,
            'completed' => $completed,
            'id' => (int) $existingId,
        ]);
    }
}

// Сохраняем позицию для продолжения с того же места.
$progress = $pdo->prepare(
    'INSERT INTO playback_progress (user_id, track_id, position_seconds)
     VALUES (:user_id, :track_id, :position)
     ON DUPLICATE KEY UPDATE
         position_seconds = VALUES(position_seconds),
         updated_at = CURRENT_TIMESTAMP'
);

$progress->execute([
    'user_id' => (int) $user['id'],
    'track_id' => $trackId,
    'position' => $position,
]);

jsonOut([
    'status' => 'ok',
    'completed' => $completed,
    'position' => $position,
]);
