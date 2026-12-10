<?php
declare(strict_types=1);

/**
 * Публичная витрина VARO SOUND для гостя.
 * Данные кэшируются, наружу не отдаются токены источников.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/source_settings.php';
require_once dirname(__DIR__, 2) . '/app/Services/YandexMusicService.php';
require_once dirname(__DIR__, 2) . '/app/Services/VkMusicService.php';

requireMethod('GET');

$cached = sourceCacheRead('public', 'showcase.json', 600);

if (is_array($cached)) {
    jsonOut($cached);
}

$tracks = [];
$artists = [];
$albums = [];
$sources = [];

$seen = [];

try {
    $yandex = new YandexMusicService();
    $result = $yandex->search('хиты', 0);

    if (($result['ok'] ?? false) === true) {
        foreach (($result['tracks'] ?? []) as $track) {
            $key = mb_strtolower(trim((string) ($track['artist'] ?? '')) . '|' . trim((string) ($track['title'] ?? '')));

            if ($key !== '|' && !isset($seen[$key])) {
                $seen[$key] = true;
                $tracks[] = $track;
            }
        }

        $artists = array_merge($artists, $result['artists'] ?? []);
        $albums = array_merge($albums, $result['albums'] ?? []);
        $sources['yandex'] = ['ok' => true, 'label' => 'Яндекс Музыка', 'error' => ''];
    } else {
        $sources['yandex'] = ['ok' => false, 'label' => 'Яндекс Музыка', 'error' => (string) ($result['error'] ?? '')];
    }
} catch (Throwable $error) {
    $sources['yandex'] = ['ok' => false, 'label' => 'Яндекс Музыка', 'error' => 'Недоступно'];
}

try {
    $vk = new VkMusicService();
    $result = $vk->search('хиты', 20);

    if (($result['ok'] ?? false) === true) {
        foreach (($result['tracks'] ?? []) as $track) {
            $key = mb_strtolower(trim((string) ($track['artist'] ?? '')) . '|' . trim((string) ($track['title'] ?? '')));

            if ($key !== '|' && !isset($seen[$key])) {
                $seen[$key] = true;
                $tracks[] = $track;
            }
        }

        $sources['vk'] = ['ok' => true, 'label' => 'VK Музыка', 'error' => ''];
    } else {
        $sources['vk'] = ['ok' => false, 'label' => 'VK Музыка', 'error' => (string) ($result['error'] ?? '')];
    }
} catch (Throwable $error) {
    $sources['vk'] = ['ok' => false, 'label' => 'VK Музыка', 'error' => 'Недоступно'];
}

$payload = [
    'status' => 'ok',
    'tracks' => array_slice($tracks, 0, 12),
    'artists' => array_slice($artists, 0, 8),
    'albums' => array_slice($albums, 0, 8),
    'sources' => $sources,
];

sourceCacheWrite('public', 'showcase.json', $payload);
jsonOut($payload);
