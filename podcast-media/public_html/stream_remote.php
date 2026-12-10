<?php
declare(strict_types=1);

/**
 * Прокси аудиопотока для авторизованных пользователей.
 *
 * stream_remote.php?id=<yandexId>
 * stream_remote.php?source=yandex&id=<id>
 * stream_remote.php?source=vk&id=<audioId>&owner_id=<ownerId>
 * stream_remote.php?source=spotify&id=<spotifyId>&title=...&artist=...&duration=...
 *
 * Если основной источник недоступен, резолвер последовательно
 * пробует Яндекс → VK → локальный yt-dlp (через прокси).
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/stream_service.php';
require_once dirname(__DIR__) . '/app/source_settings.php';
require_once dirname(__DIR__) . '/app/Services/AudioResolverService.php';

requireMethod('GET', 'HEAD');
$user = requireAuth($pdo);

$source = strtolower(trim((string) ($_GET['source'] ?? 'yandex')));

if (!in_array($source, ['yandex', 'vk', 'spotify'], true)) {
    $source = 'yandex';
}

$id = trim((string) ($_GET['id'] ?? ''));
$ownerId = trim((string) ($_GET['owner_id'] ?? ''));
$title = function_exists('clip')
    ? clip((string) ($_GET['title'] ?? ''), 200)
    : (string) ($_GET['title'] ?? '');
$artist = function_exists('clip')
    ? clip((string) ($_GET['artist'] ?? ''), 160)
    : (string) ($_GET['artist'] ?? '');
$duration = max(0, (int) ($_GET['duration'] ?? 0));
$isDownload = isset($_GET['dl']) && $_GET['dl'] !== '0';

if ($id === '') {
    jsonFail(400, 'Не указан идентификатор трека.');
}

if ($source === 'yandex' && !preg_match('/^\d+$/', $id)) {
    jsonFail(400, 'Некорректный ID трека Яндекс.Музыки.');
}

if ($source === 'spotify' && !preg_match('/^[A-Za-z0-9]{10,30}$/', $id)) {
    jsonFail(400, 'Некорректный Spotify ID.');
}

if ($source === 'vk' && (!preg_match('/^\d+$/', $id) || !preg_match('/^-?\d+$/', $ownerId))) {
    jsonFail(400, 'Некорректные параметры VK-аудио.');
}

// Долгий стрим не должен держать блокировку сессии.
session_write_close();

$meta = [
    'source' => $source,
    'id' => $id,
    'owner_id' => $ownerId,
    'title' => $title,
    'artist' => $artist,
    'duration' => $duration,
];

$resolver = new AudioResolverService();
$resolved = $resolver->resolve($meta);

if ($resolved === null || empty($resolved['url'])) {
    jsonFail(404, 'Не удалось найти доступный аудиопоток.');
}

$streamUrl = (string) $resolved['url'];
$provider = (string) ($resolved['provider'] ?? $source);
$proxy = $provider === 'yt-dlp'
    ? (string) (sourceSetting('proxy_url', '') ?? '')
    : '';

$probe = static function (string $url, string $proxy): array {
    $handle = curl_init($url);
    $options = [
        CURLOPT_NOBODY => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER => [
            'User-Agent: Mozilla/5.0',
            'Accept: audio/*,*/*;q=0.8',
        ],
    ];

    if ($proxy !== '') {
        $options[CURLOPT_PROXY] = $proxy;
    }

    curl_setopt_array($handle, $options);
    curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $size = (int) curl_getinfo($handle, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
    $type = (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE);
    curl_close($handle);

    return $status < 400
        ? ['size' => max(0, $size), 'type' => $type]
        : ['size' => 0, 'type' => ''];
};

$probeResult = $probe($streamUrl, $proxy);
$total = (int) ($probeResult['size'] ?: ($resolved['size'] ?? 0));
$contentType = $probeResult['type'] !== ''
    && !str_contains(strtolower($probeResult['type']), 'octet-stream')
    ? $probeResult['type']
    : (string) ($resolved['content_type'] ?? 'audio/mpeg');
$rangeHeader = trim((string) ($_SERVER['HTTP_RANGE'] ?? ''));
$start = 0;
$end = $total > 0 ? $total - 1 : null;
$partial = false;

if ($rangeHeader !== '' && $total > 0) {
    $range = parseByteRange($rangeHeader, $total);

    if ($range === null) {
        http_response_code(416);
        header('Content-Range: bytes */' . $total);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Запрошенный диапазон байтов не поддерживается.');
    }

    [$start, $end] = $range;
    $partial = true;
}

$length = ($start !== null && $end !== null)
    ? ($end - $start + 1)
    : ($total > 0 ? $total : null);

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

while (ob_get_level() > 0) {
    ob_end_clean();
}

http_response_code($partial ? 206 : 200);
header('Content-Type: ' . $contentType);
header('Accept-Ranges: bytes');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

$safeName = preg_replace('/[^a-z0-9_-]+/i', '-', $artist . '-' . $title);
$safeName = trim((string) $safeName, '-');
$fileName = ($safeName !== '' ? $safeName : $source . '-' . $id) . '.mp3';

header(
    'Content-Disposition: ' . ($isDownload ? 'attachment' : 'inline')
    . '; filename="' . $fileName . '"'
);

if ($partial && $length !== null) {
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $total);
}

if ($length !== null && $length > 0) {
    header('Content-Length: ' . $length);
}

if ($method === 'HEAD') {
    exit;
}

set_time_limit(0);

$rangeForCurl = $partial ? ($start . '-' . $end) : null;
$bytesSent = 0;

$send = static function (string $url, ?string $range, string $proxy) use (&$bytesSent): bool {
    $handle = curl_init($url);
    $options = [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 0,
        CURLOPT_LOW_SPEED_LIMIT => 1,
        CURLOPT_LOW_SPEED_TIME => 30,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER => [
            'User-Agent: Mozilla/5.0',
            'Accept: audio/*,*/*;q=0.8',
        ],
    ];

    if ($proxy !== '') {
        $options[CURLOPT_PROXY] = $proxy;
    }

    if ($range !== null) {
        $options[CURLOPT_RANGE] = $range;
    }

    $options[CURLOPT_WRITEFUNCTION] = static function ($curl, string $chunk) use (&$bytesSent): int {
        $bytesSent += strlen($chunk);
        echo $chunk;
        flush();

        return connection_aborted() ? 0 : strlen($chunk);
    };

    curl_setopt_array($handle, $options);
    $ok = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);

    return $ok !== false && $status < 400;
};

$ok = $send($streamUrl, $rangeForCurl, $proxy);

if (!$ok && $bytesSent === 0) {
    // Ссылка могла истечь — один раз пробуем переразрешить.
    $fresh = $resolver->resolve($meta, true);

    if ($fresh !== null && !empty($fresh['url'])) {
        $freshProxy = ($fresh['provider'] ?? '') === 'yt-dlp'
            ? (string) (sourceSetting('proxy_url', '') ?? '')
            : '';
        $send((string) $fresh['url'], $rangeForCurl, $freshProxy);
    }
}

exit;
