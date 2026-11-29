<?php
declare(strict_types=1);

/**
 * Прокси аудиопотока Яндекс.Музыки.
 *
 * GET stream_remote.php?id=<trackId>          — воспроизведение;
 * GET stream_remote.php?id=<trackId>&dl=1     — скачивание.
 *
 * Токен остаётся на сервере, браузер получает только наш URL.
 * Поддерживаются Range-запросы (206 Partial Content) — перемотка
 * и предзагрузка в <audio> работают как у локальных файлов.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/stream_service.php';
require_once dirname(__DIR__) . '/app/Services/YandexMusicService.php';

requireMethod('GET', 'HEAD');
$user = requireAuth($pdo);

$trackId = trim((string) ($_GET['id'] ?? ''));

if (!preg_match('/\A\d+\z/', $trackId)) {
    jsonFail(400, 'Некорректный ID трека Яндекс.Музыки.');
}

// Освобождаем сессию до скачивания/стриминга: иначе параллельные
// запросы плеера и AJAX-очереди блокируются на время потока.
session_write_close();

$service = new YandexMusicService();

if (!$service->isConfigured()) {
    jsonOut([
        'status' => 'error',
        'code' => 'token_missing',
        'error' => 'Яндекс.Музыка не подключена: добавьте OAuth-токен в студии.',
    ], 503);
}

$isDownload = isset($_GET['dl']) && $_GET['dl'] !== '0';
$info = $service->streamInfo($trackId);

if ($info === null || $info['url'] === '') {
    jsonFail(404, 'Не удалось получить поток трека.');
}

$total = (int) $info['size'];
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

header('Content-Type: audio/mpeg');
header('Accept-Ranges: bytes');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

$fileName = 'yandex-' . $trackId . '.mp3';

header(
    'Content-Disposition: ' . ($isDownload ? 'attachment' : 'inline')
    . '; filename="' . $fileName . '"'
);

if ($partial && $length !== null) {
    header(
        'Content-Range: bytes ' . $start . '-' . $end . '/' . $total
    );
}

if ($length !== null && $length > 0) {
    header('Content-Length: ' . $length);
}

if ($method === 'HEAD') {
    exit;
}

// Небуферизованная отдача: читаем ответ Яндекса и сразу отдаём клиенту.
set_time_limit(0);

$rangeForCurl = $partial ? ($start . '-' . $end) : null;

$send = static function (string $url, ?string $range) use ($isDownload): bool {
    $handle = curl_init($url);

    $options = [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 0,
        CURLOPT_LOW_SPEED_LIMIT => 1,
        CURLOPT_LOW_SPEED_TIME => 30,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER => [
            'User-Agent: Mozilla/5.0',
            'Accept: audio/*,*/*;q=0.8',
        ],
    ];

    if ($range !== null) {
        $options[CURLOPT_RANGE] = $range;
    }

    $options[CURLOPT_WRITEFUNCTION] = static function ($curl, string $chunk): int {
        echo $chunk;
        flush();

        if (connection_aborted()) {
            return 0;
        }

        return strlen($chunk);
    };

    curl_setopt_array($handle, $options);
    $ok = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);

    return $ok !== false && $status < 400;
};

$ok = $send($info['url'], $rangeForCurl);

if (!$ok) {
    // Ссылка могла истечь — один раз перезапрашиваем и повторяем.
    $fresh = $service->streamInfo($trackId, true);

    if ($fresh !== null && $fresh['url'] !== '') {
        $send($fresh['url'], $rangeForCurl);
    }
}

exit;
