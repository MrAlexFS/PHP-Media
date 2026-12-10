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

requireMethod('GET');
$user = requireAuth($pdo);

$query = trim((string) ($_GET['q'] ?? ''));
$source = strtolower(trim((string) ($_GET['source'] ?? 'all')));

if (!in_array($source, ['all', 'spotify', 'yandex', 'vk'], true)) {
    $source = 'all';
}

$query = function_exists('clip') ? clip($query, 160) : mb_substr($query, 0, 160);

$cacheName = 'search-v3-' . sha1($source . '|' . mb_strtolower($query)) . '.json';
$cachedSearch = sourceCacheRead('public', $cacheName, 180);

if (is_array($cachedSearch)) {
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

$tracks = [];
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
