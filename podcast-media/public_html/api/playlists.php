<?php
declare(strict_types=1);

/**
 * API плейлистов слушателя.
 *
 * GET  playlists.php                — мои плейлисты;
 * GET  playlists.php?scope=public   — публичные плейлисты;
 * GET  playlists.php?id=5           — плейлист с треками;
 * POST action=create|update|delete  — изменение (нужен CSRF).
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Services/PlaylistCoverService.php';

$coverService = new PlaylistCoverService();

$user = requireAuth($pdo);
$method = requireMethod('GET', 'POST');

/**
 * Проверяет право управлять плейлистом.
 */
function assertPlaylistOwner(PDO $pdo, int $playlistId, array $user): array
{
    $stmt = $pdo->prepare(
        'SELECT id, user_id, name, description, cover_path, is_public
         FROM playlists
         WHERE id = :id
         LIMIT 1'
    );

    $stmt->execute(['id' => $playlistId]);
    $playlist = $stmt->fetch();

    if ($playlist === false) {
        jsonFail(404, 'Плейлист не найден.');
    }

    $isOwner = (int) $playlist['user_id'] === (int) $user['id'];
    $isPublic = (int) $playlist['is_public'] === 1;

    if (!$isOwner && !$isPublic && $user['role'] !== 'admin') {
        jsonFail(403, 'Нет доступа к этому плейлисту.');
    }

    return $playlist;
}

if ($method === 'GET') {
    $playlistId = intParam($_GET, 'id', 1);

    if ($playlistId !== null) {
        $playlist = assertPlaylistOwner($pdo, $playlistId, $user);

        $stmt = $pdo->prepare(
            'SELECT
                 t.id,
                 t.title,
                 t.duration_seconds,
                 t.podcast_id,
                 t.cover_path IS NOT NULL AS has_cover,
                 pt.sort_order,
                 (
                     SELECT COUNT(*)
                     FROM statistics s
                     WHERE s.track_id = t.id
                 ) AS plays
             FROM playlist_tracks pt
             JOIN tracks t ON t.id = pt.track_id
             WHERE pt.playlist_id = :playlist_id
               AND (
                   t.status = \'published\'
                   OR t.uploader_id = :user_id
                   OR :is_admin = 1
               )
             ORDER BY pt.sort_order ASC, pt.added_at ASC'
        );

        $stmt->execute([
            'playlist_id' => $playlistId,
            'user_id' => (int) $user['id'],
            'is_admin' => $user['role'] === 'admin' ? 1 : 0,
        ]);

        $tracks = [];

        foreach ($stmt->fetchAll() as $row) {
            $tracks[] = [
                'id' => (int) $row['id'],
                'uid' => 'db_' . (int) $row['id'],
                'title' => (string) $row['title'],
                'duration' => (int) ($row['duration_seconds'] ?? 0),
                'isPodcast' => $row['podcast_id'] !== null,
                'cover' => 'cover.php?id=' . (int) $row['id'],
                'audio' => 'stream.php?id=' . (int) $row['id'],
                'download' => 'download.php?id=' . (int) $row['id'],
                'sort_order' => (int) $row['sort_order'],
                'plays' => (int) $row['plays'],
            ];
        }

        // Внешние треки (Яндекс.Музыка), сохранённые в плейлист.
        $externalStmt = $pdo->prepare(
            'SELECT external_id, source, title, artist, album,
                    duration_seconds, cover, sort_order
             FROM playlist_external_tracks
             WHERE playlist_id = :playlist_id
             ORDER BY sort_order ASC, added_at ASC'
        );

        $externalStmt->execute(['playlist_id' => $playlistId]);

        foreach ($externalStmt->fetchAll() as $row) {
            $externalId = (string) $row['external_id'];
            $externalSource = strtolower((string) $row['source']);
            $query = ['source' => $externalSource];

            if ($externalSource === 'vk' && str_contains($externalId, '_')) {
                [$ownerId, $audioId] = explode('_', $externalId, 2);
                $query['id'] = $audioId;
                $query['owner_id'] = $ownerId;
            } else {
                $query['id'] = $externalId;
            }

            $query['title'] = (string) $row['title'];
            $query['artist'] = (string) $row['artist'];
            $query['duration'] = (int) ($row['duration_seconds'] ?? 0);
            $streamUrl = $externalSource === 'studio'
                ? 'studio_audio.php?id=' . rawurlencode($externalId)
                : 'stream_remote.php?' . http_build_query($query);

            $tracks[] = [
                'id' => $externalSource . '_' . $externalId,
                'uid' => $externalSource . '_' . $externalId,
                'trackId' => $query['id'],
                'ownerId' => $query['owner_id'] ?? '',
                'source' => $externalSource,
                'title' => (string) $row['title'],
                'author' => (string) $row['artist'],
                'artist' => (string) $row['artist'],
                'album' => (string) ($row['album'] ?? ''),
                'duration' => (int) ($row['duration_seconds'] ?? 0),
                'cover' => (string) ($row['cover'] ?? ''),
                'audio' => $streamUrl,
                'download' => $streamUrl . '&dl=1',
                'sort_order' => (int) $row['sort_order'],
                'plays' => 0,
            ];
        }

        usort($tracks, static function (array $a, array $b): int {
            return ($a['sort_order'] ?? 0) <=> ($b['sort_order'] ?? 0);
        });

        jsonOut([
            'status' => 'ok',
            'playlist' => [
                'id' => (int) $playlist['id'],
                'name' => (string) $playlist['name'],
                'description' => (string) ($playlist['description'] ?? ''),
                'cover' => $coverService->url($playlist['cover_path'] ?? null, (int) $playlist['id']),
                'is_public' => (int) $playlist['is_public'],
                'is_owner' => (int) $playlist['user_id'] === (int) $user['id'],
            ],
            'tracks' => $tracks,
        ]);
    }

    $scope = (string) ($_GET['scope'] ?? 'mine');

    if ($scope === 'public') {
        $stmt = $pdo->prepare(
            'SELECT
                 p.id,
                 p.name,
                 p.description,
                 p.cover_path,
                 p.is_public,
                 p.created_at,
                 u.username,
                 u.display_name,
                 (
                     SELECT COUNT(*) FROM playlist_tracks pt
                     WHERE pt.playlist_id = p.id
                 ) + (
                     SELECT COUNT(*) FROM playlist_external_tracks pet
                     WHERE pet.playlist_id = p.id
                 ) AS tracks_count
             FROM playlists p
             JOIN users u ON u.id = p.user_id
             WHERE p.is_public = 1
               AND p.user_id <> :user_id
             ORDER BY p.created_at DESC
             LIMIT 100'
        );

        $stmt->execute(['user_id' => (int) $user['id']]);
    } else {
        $stmt = $pdo->prepare(
            'SELECT
                 p.id,
                 p.name,
                 p.description,
                 p.cover_path,
                 p.is_public,
                 p.created_at,
                 NULL AS username,
                 NULL AS display_name,
                 (
                     SELECT COUNT(*) FROM playlist_tracks pt
                     WHERE pt.playlist_id = p.id
                 ) + (
                     SELECT COUNT(*) FROM playlist_external_tracks pet
                     WHERE pet.playlist_id = p.id
                 ) AS tracks_count
             FROM playlists p
             WHERE p.user_id = :user_id
             ORDER BY p.created_at DESC
             LIMIT 100'
        );

        $stmt->execute(['user_id' => (int) $user['id']]);
    }

    $playlists = [];

    foreach ($stmt->fetchAll() as $row) {
        $owner = trim((string) ($row['display_name'] ?? ''));

        if ($owner === '') {
            $owner = trim((string) ($row['username'] ?? ''));
        }

        $playlists[] = [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'description' => (string) ($row['description'] ?? ''),
            'cover' => $coverService->url($row['cover_path'] ?? null, (int) $row['id']),
            'is_public' => (int) $row['is_public'],
            'tracks_count' => (int) $row['tracks_count'],
            'owner' => $owner,
            'created_at' => (string) $row['created_at'],
        ];
    }

    jsonOut(['status' => 'ok', 'playlists' => $playlists]);
}

// ==================== Изменения ====================

requireCsrf();

$data = requestData();
$action = (string) ($data['action'] ?? '');

if ($action === 'create') {
    $name = clip((string) ($data['name'] ?? ''), 100);
    $description = clip((string) ($data['description'] ?? ''), 500);
    $isPublic = (int) ($data['is_public'] ?? 0) === 1 ? 1 : 0;

    if ($name === '') {
        jsonFail(422, 'Название плейлиста обязательно.');
    }

    $exists = $pdo->prepare(
        'SELECT id FROM playlists WHERE user_id = :user_id AND name = :name LIMIT 1'
    );

    $exists->execute([
        'user_id' => (int) $user['id'],
        'name' => $name,
    ]);

    if ($exists->fetchColumn() !== false) {
        jsonFail(409, 'Плейлист с таким названием уже существует.');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO playlists (user_id, name, description, is_public)
         VALUES (:user_id, :name, :description, :is_public)'
    );

    $stmt->execute([
        'user_id' => (int) $user['id'],
        'name' => $name,
        'description' => $description !== '' ? $description : null,
        'is_public' => $isPublic,
    ]);

    $newId = (int) $pdo->lastInsertId();
    $coverName = null;

    if (!empty($data['cover_data'])) {
        $coverName = $coverService->saveDataUri((string) $data['cover_data'], $newId);

        if ($coverName !== null) {
            $coverStmt = $pdo->prepare(
                'UPDATE playlists SET cover_path = :cover WHERE id = :id'
            );
            $coverStmt->execute(['cover' => $coverName, 'id' => $newId]);
        }
    }

    jsonOut([
        'status' => 'ok',
        'playlist' => [
            'id' => $newId,
            'name' => $name,
            'description' => $description,
            'cover' => $coverService->url($coverName, $newId),
            'is_public' => $isPublic,
        ],
    ], 201);
}

if ($action === 'update' || $action === 'delete') {
    $playlistId = intParam($data, 'playlist_id', 1);

    if ($playlistId === null) {
        jsonFail(422, 'Не указан плейлист.');
    }

    $playlist = assertPlaylistOwner($pdo, $playlistId, $user);

    if ((int) $playlist['user_id'] !== (int) $user['id']) {
        jsonFail(403, 'Менять плейлист может только его владелец.');
    }

    if ($action === 'delete') {
        $coverService->delete(
            isset($playlist['cover_path']) && is_string($playlist['cover_path'])
                ? $playlist['cover_path']
                : null
        );

        $stmt = $pdo->prepare(
            'DELETE FROM playlists WHERE id = :id AND user_id = :user_id'
        );

        $stmt->execute([
            'id' => $playlistId,
            'user_id' => (int) $user['id'],
        ]);

        jsonOut(['status' => 'ok', 'deleted' => $playlistId]);
    }

    $name = clip((string) ($data['name'] ?? $playlist['name']), 100);
    $description = clip(
        (string) ($data['description'] ?? $playlist['description'] ?? ''),
        500
    );
    $isPublic = array_key_exists('is_public', $data)
        ? ((int) $data['is_public'] === 1 ? 1 : 0)
        : (int) $playlist['is_public'];

    if ($name === '') {
        jsonFail(422, 'Название плейлиста обязательно.');
    }

    $coverName = $playlist['cover_path'] ?? null;

    if (!empty($data['remove_cover'])) {
        $coverService->delete(is_string($coverName) ? $coverName : null);
        $coverName = null;
    } elseif (!empty($data['cover_data'])) {
        $newCover = $coverService->saveDataUri((string) $data['cover_data'], $playlistId);

        if ($newCover !== null) {
            $coverService->delete(is_string($coverName) ? $coverName : null);
            $coverName = $newCover;
        }
    }

    $stmt = $pdo->prepare(
        'UPDATE playlists
         SET name = :name, description = :description, cover_path = :cover,
             is_public = :is_public
         WHERE id = :id AND user_id = :user_id'
    );

    $stmt->execute([
        'name' => $name,
        'description' => $description !== '' ? $description : null,
        'cover' => $coverName,
        'is_public' => $isPublic,
        'id' => $playlistId,
        'user_id' => (int) $user['id'],
    ]);

    jsonOut(['status' => 'ok', 'playlist' => [
        'id' => $playlistId,
        'name' => $name,
        'description' => $description,
        'cover' => $coverService->url(is_string($coverName) ? $coverName : null, $playlistId),
        'is_public' => $isPublic,
    ]]);
}

jsonFail(400, 'Неизвестное действие.');
