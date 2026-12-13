<?php
declare(strict_types=1);

/**
 * Единый поиск по Spotify, Яндекс Музыке и VK.
 *
 * GET api/music_search.php?q=...&source=all|spotify|yandex|vk
 * Доступ — только авторизованным пользователям.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/source_settings.php';
require_once dirname(__DIR__, 2) . '/app/Services/YandexMusicService.php';
require_once dirname(__DIR__, 2) . '/app/Services/SpotifyService.php';
require_once dirname(__DIR__, 2) . '/app/Services/VkMusicService.php';
require_once dirname(__DIR__, 2) . '/app/Services/StudioMediaService.php';

requireMethod('GET');
$user = requireAuth($pdo);

$query = trim((string) ($_GET['q'] ?? ''));
$source = strtolower(trim((string) ($_GET['source'] ?? 'all')));

if (!in_array($source, ['all', 'spotify', 'yandex', 'vk', 'varo'], true)) {
    $source = 'all';
}

$query = function_exists('clip') ? clip($query, 160) : mb_substr($query, 0, 160);

$studioTracks = [];

if ($query !== '' && ($source === 'all' || $source === 'varo')) {
    $studioStmt = $pdo->prepare(
        "SELECT s.id, s.title, s.artist, s.album, s.description, s.cover_path,
                s.audio_path, s.duration_seconds
         FROM studio_submissions s
         WHERE s.kind = 'music' AND s.status = 'approved'
           AND (
               s.title LIKE :q_title
               OR s.artist LIKE :q_artist
               OR s.album LIKE :q_album
               OR s.description LIKE :q_description
               OR s.lyrics LIKE :q_lyrics
           )
         ORDER BY s.reviewed_at DESC, s.id DESC
         LIMIT 20"
    );
    $searchLike = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query) . '%';
    $studioStmt->execute([
        'q_title' => $searchLike,
        'q_artist' => $searchLike,
        'q_album' => $searchLike,
        'q_description' => $searchLike,
        'q_lyrics' => $searchLike,
    ]);

    foreach ($studioStmt->fetchAll() ?: [] as $studioTrack) {
        $audioPath = (string) ($studioTrack['audio_path'] ?? '');
        $audioFile = $audioPath !== ''
            ? STORAGE_ROOT . DIRECTORY_SEPARATOR . 'studio-audio' . DIRECTORY_SEPARATOR . basename($audioPath)
            : '';

        if ($audioFile === '' || !is_file($audioFile)) {
            $audioFile = $audioPath !== ''
                ? STORAGE_ROOT . DIRECTORY_SEPARATOR . 'studio-audio-backup'
                    . DIRECTORY_SEPARATOR . basename($audioPath)
                : '';
        }

        if ($audioFile === '' || !is_file($audioFile)) {
            continue;
        }

        $studioDuration = (int) ($studioTrack['duration_seconds'] ?? 0);

        if ($studioDuration <= 0 && !empty($studioTrack['audio_path'])) {
            $media = new StudioMediaService();
            $studioDuration = $media->durationSeconds((string) $studioTrack['audio_path']);

            if ($studioDuration > 0) {
                $durationStmt = $pdo->prepare(
                    'UPDATE studio_submissions SET duration_seconds = :duration WHERE id = :id'
                );
                $durationStmt->execute([
                    'duration' => $studioDuration,
                    'id' => (int) $studioTrack['id'],
                ]);
            }
        }

        $studioTracks[] = [
            'id' => 'studio_' . (int) $studioTrack['id'],
            'uid' => 'studio_' . (int) $studioTrack['id'],
            'source' => 'studio',
            'sourceLabel' => 'VARO Studio',
            'title' => (string) $studioTrack['title'],
            'artist' => (string) $studioTrack['artist'],
            'author' => (string) $studioTrack['artist'],
            'album' => (string) ($studioTrack['album'] ?? ''),
            'description' => (string) ($studioTrack['description'] ?? ''),
            'cover' => $studioTrack['cover_path']
                ? 'studio_media.php?type=cover&id=' . (int) $studioTrack['id'] : '',
            'audio' => 'studio_audio.php?id=' . (int) $studioTrack['id'],
            'download' => 'studio_audio.php?id=' . (int) $studioTrack['id'] . '&dl=1',
            'duration' => $studioDuration,
            'isPodcast' => false,
        ];
    }
}

$cacheName = 'search-v3-' . sha1($source . '|' . mb_strtolower($query)) . '.json';
$cachedSearch = sourceCacheRead('public', $cacheName, 180);

if (is_array($cachedSearch)) {
    if ($studioTracks !== []) {
        $cachedTracks = is_array($cachedSearch['tracks'] ?? null) ? $cachedSearch['tracks'] : [];
        $studioByUid = [];

        foreach ($studioTracks as $studioTrack) {
            $studioByUid[(string) ($studioTrack['uid'] ?? '')] = $studioTrack;
        }

        $cachedTracks = array_values(array_filter(
            $cachedTracks,
            static function ($cachedTrack) use ($studioByUid): bool {
                if (!is_array($cachedTrack) || ($cachedTrack['source'] ?? '') !== 'studio') {
                    return true;
                }

                return isset($studioByUid[(string) ($cachedTrack['uid'] ?? '')]);
            }
        ));

        foreach ($cachedTracks as $index => $cachedTrack) {
            $uid = is_array($cachedTrack) ? (string) ($cachedTrack['uid'] ?? '') : '';

            if (isset($studioByUid[$uid])) {
                $cachedTracks[$index] = $studioByUid[$uid];
                unset($studioByUid[$uid]);
            }
        }

        $cachedSearch['tracks'] = array_merge(array_values($studioByUid), $cachedTracks);
    }
    jsonOut($cachedSearch);
}

session_write_close();

if ($query === '') {
    jsonOut([
        'status' => 'ok',
        'query' => '',
        'tracks' => [],
        'artists' => [],
        'albums' => [],
        'playlists' => [],
        'sources' => [],
    ]);
}

$tracks = $studioTracks;
$artists = [];
$albums = [];
$playlists = [];
$sourceStatus = [];

$addTracks = static function (array $items, string $label) use (&$tracks): void {
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }

        $item['sourceLabel'] = $item['sourceLabel'] ?? $label;
        $tracks[] = $item;
    }
};

if ($source === 'spotify' || $source === 'all') {
    try {
        $spotify = new SpotifyService();
        $result = $spotify->search($query, 20);
        $sourceStatus['spotify'] = [
            'ok' => (bool) ($result['ok'] ?? false),
            'label' => 'Spotify',
            'error' => (string) ($result['error'] ?? ''),
        ];

        $addTracks(is_array($result['tracks'] ?? null) ? $result['tracks'] : [], 'Spotify');
        $artists = array_merge($artists, is_array($result['artists'] ?? null) ? $result['artists'] : []);
        $albums = array_merge($albums, is_array($result['albums'] ?? null) ? $result['albums'] : []);
    } catch (Throwable $error) {
        $sourceStatus['spotify'] = [
            'ok' => false,
            'label' => 'Spotify',
            'error' => $error->getMessage(),
        ];
    }
}

if ($source === 'yandex' || $source === 'all') {
    try {
        $yandex = new YandexMusicService();
        $result = $yandex->search($query, 0);

        if (($result['ok'] ?? false) === true) {
            $sourceStatus['yandex'] = ['ok' => true, 'label' => 'Яндекс Музыка', 'error' => ''];
            $addTracks($result['tracks'] ?? [], 'Яндекс Музыка');
            $artists = array_merge($artists, $result['artists'] ?? []);
            $albums = array_merge($albums, $result['albums'] ?? []);
        } else {
            $sourceStatus['yandex'] = [
                'ok' => false,
                'label' => 'Яндекс Музыка',
                'error' => (string) ($result['error'] ?? 'Недоступно'),
            ];
        }
    } catch (Throwable $error) {
        $sourceStatus['yandex'] = [
            'ok' => false,
            'label' => 'Яндекс Музыка',
            'error' => $error->getMessage(),
        ];
    }
}

if ($source === 'vk' || $source === 'all') {
    try {
        $vk = new VkMusicService();
        $result = $vk->search($query, 20);
        $sourceStatus['vk'] = [
            'ok' => (bool) ($result['ok'] ?? false),
            'label' => 'VK Музыка',
            'error' => (string) ($result['error'] ?? ''),
        ];
        $addTracks(is_array($result['tracks'] ?? null) ? $result['tracks'] : [], 'VK Музыка');
        $artists = array_merge($artists, is_array($result['artists'] ?? null) ? $result['artists'] : []);
        $albums = array_merge($albums, is_array($result['albums'] ?? null) ? $result['albums'] : []);
        $playlists = array_merge($playlists, is_array($result['playlists'] ?? null) ? $result['playlists'] : []);
    } catch (Throwable $error) {
        $sourceStatus['vk'] = [
            'ok' => false,
            'label' => 'VK Музыка',
            'error' => $error->getMessage(),
        ];
    }
}

// Объединение без дублей: одинаковые исполнитель + название
// из разных источников не должны занимать несколько строк.
$seen = [];
$unique = [];

foreach ($tracks as $track) {
    $key = mb_strtolower(
        trim((string) ($track['artist'] ?? $track['author'] ?? ''))
        . '|'
        . trim((string) ($track['title'] ?? '')),
        'UTF-8'
    );

    if ($key === '|' || isset($seen[$key])) {
        continue;
    }

    $seen[$key] = true;
    $unique[] = $track;
}

$payload = [
    'status' => 'ok',
    'query' => $query,
    'source' => $source,
    'tracks' => array_slice($unique, 0, 40),
    'artists' => array_slice($artists, 0, 12),
    'albums' => array_slice($albums, 0, 12),
    'playlists' => array_slice($playlists, 0, 12),
    'sources' => $sourceStatus,
];

sourceCacheWrite('public', $cacheName, $payload);
jsonOut($payload);
