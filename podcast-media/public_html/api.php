<?php
declare(strict_types=1);

/**
 * Поиск во внешнем каталоге (Яндекс.Музыка).
 * Основная медиатека работает через api/tracks.php,
 * этот файл оставлен как дополнительный онлайн-поиск.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/Services/DownloaderService.php';

requireMethod('GET');
requireAuth($pdo);

$query = clip((string) ($_GET['q'] ?? ''), 120);
$isWave = isset($_GET['wave']);

if ($isWave && $query === '') {
    $waves = ['популярное 2024', 'русский рэп', 'лучшие хиты', 'электронная музыка'];
    $query = $waves[array_rand($waves)];
}

if ($query === '') {
    jsonOut(['status' => 'ok', 'tracks' => []]);
}

$downloader = new DownloaderService();
$yandexTracks = $downloader->searchTracks($query, 10);

$tracks = [];

foreach ($yandexTracks as $item) {
    if (!empty($item['isLocal'])) {
        continue;
    }

    $tracks[] = [
        'id' => 'ya_' . $item['id'],
        'uid' => 'ya_' . $item['id'],
        'title' => (string) $item['title'],
        'author' => (string) $item['artist'],
        'duration' => (int) $item['duration'],
        'cover' => (string) ($item['cover'] ?? ''),
        'audio' => 'stream_remote.php?id=' . urlencode((string) $item['id']),
        'download' => 'stream_remote.php?id=' . urlencode((string) $item['id']) . '&dl=1',
        'tags' => ['yandex', 'online'],
        'isRemote' => true,
    ];
}

jsonOut(['status' => 'ok', 'tracks' => $tracks]);
