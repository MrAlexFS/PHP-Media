<?php
declare(strict_types=1);

/**
 * API управления составом плейлиста.
 *
 * POST action=add|remove|move
 *   playlist_id, track_id; для move — direction=up|down
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Services/TrackCatalogService.php';

requireMethod('POST');
$user = requireAuth($pdo);
requireCsrf();

$data = requestData();

$action = (string) ($data['action'] ?? '');
$playlistId = intParam($data, 'playlist_id', 1);
$trackId = intParam($data, 'track_id', 1);

$source = strtolower(trim((string) ($data['source'] ?? 'yandex')));
$catalog = new TrackCatalogService();
$external = $catalog->externalPayload($data);

if ($external === null && $trackId === null) {
    $external = $catalog->externalFromTrackId((string) ($data['track_id'] ?? ''));

    if ($external !== null) {
        $external += [
            'title' => mb_substr(trim((string) ($data['title'] ?? '')), 0, 200),
            'artist' => mb_substr(trim((string) ($data['artist'] ?? $data['author'] ?? '')), 0, 200),
            'album' => mb_substr(trim((string) ($data['album'] ?? '')), 0, 200),
            'duration' => max(0, (int) ($data['duration'] ?? 0)),
            'cover' => mb_substr(trim((string) ($data['cover'] ?? $data['cover_url'] ?? '')), 0, 500),
        ];
    }
}

$isExternal = $external !== null;
$externalId = $isExternal ? (string) $external['external_id'] : '';
$source = $isExternal ? (string) $external['source'] : $source;

if ($playlistId === null || (!$isExternal && $trackId === null)) {
    jsonFail(422, 'Не указан плейлист или трек.');
}

// Плейлист должен принадлежать пользователю.
$stmt = $pdo->prepare(
    'SELECT id, user_id FROM playlists WHERE id = :id LIMIT 1'
);

$stmt->execute(['id' => $playlistId]);
$playlist = $stmt->fetch();

if ($playlist === false) {
    jsonFail(404, 'Плейлист не найден.');
}

if (
    (int) $playlist['user_id'] !== (int) $user['id']
    && $user['role'] !== 'admin'
) {
    jsonFail(403, 'Менять плейлист может только его владелец.');
}

// ==================== Внешние треки (Яндекс.Музыка) ====================

if ($isExternal) {
    if ($action === 'add') {
        $title = $external['title'];
        $artist = $external['artist'];

        if ($title === '' || $artist === '') {
            jsonFail(422, 'Недостаточно данных о треке.');
        }

        $album = $external['album'];
        $cover = $external['cover'];
        $duration = $external['duration'];

        $shiftTracks = $pdo->prepare(
            'UPDATE playlist_tracks
             SET sort_order = sort_order + 1
             WHERE playlist_id = :playlist_id'
        );
        $shiftTracks->execute(['playlist_id' => $playlistId]);

        $shiftExternal = $pdo->prepare(
            'UPDATE playlist_external_tracks
             SET sort_order = sort_order + 1
             WHERE playlist_id = :playlist_id'
        );
        $shiftExternal->execute(['playlist_id' => $playlistId]);

        $insert = $pdo->prepare(
            'INSERT INTO playlist_external_tracks
                 (playlist_id, source, external_id, title, artist, album,
                  duration_seconds, cover, sort_order)
             VALUES
                 (:playlist_id, :source, :external_id, :title, :artist, :album,
                  :duration, :cover, :sort_order)
             ON DUPLICATE KEY UPDATE
                 title = VALUES(title),
                 artist = VALUES(artist),
                 album = VALUES(album),
                 duration_seconds = VALUES(duration_seconds),
                 cover = VALUES(cover),
                 sort_order = VALUES(sort_order)'
        );

        $insert->execute([
            'playlist_id' => $playlistId,
            'source' => $source,
            'external_id' => $externalId,
            'title' => $title,
            'artist' => $artist,
            'album' => $album !== '' ? $album : null,
            'duration' => $duration > 0 ? $duration : null,
            'cover' => $cover !== '' ? $cover : null,
            'sort_order' => 1,
        ]);

        jsonOut([
            'status' => 'ok',
            'added' => $externalId,
            'message' => 'Трек добавлен в плейлист.',
        ]);
    }

    if ($action === 'remove') {
        $delete = $pdo->prepare(
            'DELETE FROM playlist_external_tracks
             WHERE playlist_id = :playlist_id
               AND source = :source
               AND external_id = :external_id'
        );

        $delete->execute([
            'playlist_id' => $playlistId,
            'source' => $source,
            'external_id' => $externalId,
        ]);

        jsonOut([
            'status' => 'ok',
            'removed' => $externalId,
            'message' => 'Трек удалён из плейлиста.',
        ]);
    }

    if ($action === 'move') {
        $direction = (string) ($data['direction'] ?? '');

        if (!in_array($direction, ['up', 'down'], true)) {
            jsonFail(422, 'Некорректное направление перемещения.');
        }

        $stmt = $pdo->prepare(
            'SELECT external_id FROM playlist_external_tracks
             WHERE playlist_id = :playlist_id
             ORDER BY sort_order ASC, added_at ASC'
        );
        $stmt->execute(['playlist_id' => $playlistId]);
        $items = array_map(
            static fn (array $row): string => (string) $row['external_id'],
            $stmt->fetchAll()
        );

        $index = array_search($externalId, $items, true);

        if ($index === false) {
            jsonOut(['status' => 'ok', 'message' => 'Трек не найден.']);
        }

        $target = $direction === 'up' ? $index - 1 : $index + 1;

        if ($target < 0 || $target >= count($items)) {
            jsonOut(['status' => 'ok', 'message' => 'Перемещение не требуется.']);
        }

        [$items[$index], $items[$target]] = [$items[$target], $items[$index]];

        $update = $pdo->prepare(
            'UPDATE playlist_external_tracks
             SET sort_order = :sort_order
             WHERE playlist_id = :playlist_id AND external_id = :external_id'
        );

        foreach ($items as $position => $itemId) {
            $update->execute([
                'sort_order' => $position + 1,
                'playlist_id' => $playlistId,
                'external_id' => $itemId,
            ]);
        }

        jsonOut(['status' => 'ok', 'message' => 'Порядок обновлён.']);
    }

    jsonFail(400, 'Неизвестное действие.');
}

// Трек должен существовать и быть доступным.
$stmt = $pdo->prepare(
    'SELECT id, status, uploader_id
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

if ($action === 'add') {
    $shiftTracks = $pdo->prepare(
        'UPDATE playlist_tracks
         SET sort_order = sort_order + 1
         WHERE playlist_id = :playlist_id'
    );
    $shiftTracks->execute(['playlist_id' => $playlistId]);

    $shiftExternal = $pdo->prepare(
        'UPDATE playlist_external_tracks
         SET sort_order = sort_order + 1
         WHERE playlist_id = :playlist_id'
    );
    $shiftExternal->execute(['playlist_id' => $playlistId]);

    $stmt = $pdo->prepare(
        'INSERT INTO playlist_tracks (playlist_id, track_id, sort_order)
         VALUES (:playlist_id, :track_id, :sort_order)
         ON DUPLICATE KEY UPDATE sort_order = VALUES(sort_order)'
    );

    $stmt->execute([
        'playlist_id' => $playlistId,
        'track_id' => $trackId,
        'sort_order' => 1,
    ]);

    jsonOut([
        'status' => 'ok',
        'added' => $trackId,
        'message' => 'Трек добавлен в плейлист.',
    ]);
}

if ($action === 'remove') {
    $stmt = $pdo->prepare(
        'DELETE FROM playlist_tracks
         WHERE playlist_id = :playlist_id AND track_id = :track_id'
    );

    $stmt->execute([
        'playlist_id' => $playlistId,
        'track_id' => $trackId,
    ]);

    jsonOut([
        'status' => 'ok',
        'removed' => $trackId,
        'message' => 'Трек удалён из плейлиста.',
    ]);
}

if ($action === 'move') {
    $direction = (string) ($data['direction'] ?? '');

    if (!in_array($direction, ['up', 'down'], true)) {
        jsonFail(422, 'Некорректное направление перемещения.');
    }

    $stmt = $pdo->prepare(
        'SELECT track_id, sort_order
         FROM playlist_tracks
         WHERE playlist_id = :playlist_id
         ORDER BY sort_order ASC, added_at ASC'
    );

    $stmt->execute(['playlist_id' => $playlistId]);
    $items = $stmt->fetchAll();

    $index = null;

    foreach ($items as $position => $item) {
        if ((int) $item['track_id'] === $trackId) {
            $index = $position;
            break;
        }
    }

    $target = $direction === 'up'
        ? ($index !== null ? $index - 1 : null)
        : ($index !== null ? $index + 1 : null);

    if (
        $index === null
        || $target === null
        || $target < 0
        || $target >= count($items)
    ) {
        jsonOut(['status' => 'ok', 'message' => 'Перемещение не требуется.']);
    }

    // Меняем элементы местами и перезаписываем порядок.
    [$items[$index], $items[$target]] = [$items[$target], $items[$index]];

    $update = $pdo->prepare(
        'UPDATE playlist_tracks
         SET sort_order = :sort_order
         WHERE playlist_id = :playlist_id AND track_id = :track_id'
    );

    foreach ($items as $position => $item) {
        $update->execute([
            'sort_order' => $position + 1,
            'playlist_id' => $playlistId,
            'track_id' => (int) $item['track_id'],
        ]);
    }

    jsonOut(['status' => 'ok', 'message' => 'Порядок обновлён.']);
}

jsonFail(400, 'Неизвестное действие.');
