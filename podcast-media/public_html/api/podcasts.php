<?php
declare(strict_types=1);

/**
 * Подкасты из трёх площадок. Возвращает карточки шоу/выпусков
 * с безопасными проксированными обложками.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/source_settings.php';
require_once dirname(__DIR__, 2) . '/app/Services/YandexMusicService.php';
require_once dirname(__DIR__, 2) . '/app/Services/SpotifyService.php';
require_once dirname(__DIR__, 2) . '/app/Services/VkMusicService.php';

requireMethod('GET');
$user = requireAuth($pdo);
session_write_close();

$cacheKey = 'podcast-sources-v1.json';
$cached = sourceCacheRead('public', $cacheKey, 900);

if (is_array($cached)) {
    jsonOut($cached);
}

$items = [];
$seen = [];
$sources = [];

$add = static function (array $item, string $source) use (&$items, &$seen): void {
    $title = trim((string) ($item['title'] ?? $item['name'] ?? ''));
    $id = trim((string) ($item['id'] ?? $item['trackId'] ?? ''));
    $key = mb_strtolower($source . '|' . ($id !== '' ? $id : $title));

    if ($title === '' || isset($seen[$key])) {
        return;
    }

    $seen[$key] = true;
    $item['source'] = $source;
    $item['sourceLabel'] = match ($source) {
        'spotify' => 'Spotify',
        'vk' => 'VK Музыка',
        default => 'Яндекс Музыка',
    };
    $item['title'] = $title;
    $item['isPodcast'] = true;
    $items[] = $item;
};

try {
    $yandex = new YandexMusicService();
    $landing = $yandex->landingPodcasts();
    foreach ((is_array($landing) ? $landing : []) as $podcast) {
        if (is_array($podcast)) {
            $add($podcast, 'yandex');
        }
    }
    $sources['yandex'] = ['ok' => true, 'label' => 'Яндекс Музыка'];
} catch (Throwable $error) {
    $sources['yandex'] = ['ok' => false, 'label' => 'Яндекс Музыка'];
}

try {
    $spotify = new SpotifyService();
    $result = $spotify->search('подкасты', 12);
    foreach (array_merge($result['albums'] ?? [], $result['artists'] ?? []) as $item) {
        if (is_array($item)) {
            $add($item, 'spotify');
        }
    }
    $sources['spotify'] = ['ok' => (bool) ($result['ok'] ?? false), 'label' => 'Spotify'];
} catch (Throwable $error) {
    $sources['spotify'] = ['ok' => false, 'label' => 'Spotify'];
}

try {
    $vk = new VkMusicService();
    $result = $vk->search('подкасты', 20);
    foreach (($result['tracks'] ?? []) as $track) {
        if (!is_array($track)) {
            continue;
        }
        $track['isPodcast'] = true;
        $add($track, 'vk');
    }
    $sources['vk'] = ['ok' => (bool) ($result['ok'] ?? false), 'label' => 'VK Музыка'];
} catch (Throwable $error) {
    $sources['vk'] = ['ok' => false, 'label' => 'VK Музыка'];
}

$payload = [
    'status' => 'ok',
    'podcasts' => array_slice($items, 0, 30),
    'sources' => $sources,
];

sourceCacheWrite('public', $cacheKey, $payload);
jsonOut($payload);
