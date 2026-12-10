<?php
declare(strict_types=1);

/**
 * Проксирование и дисковый кэш обложек Spotify.
 * Разрешены только CDN-хосты Spotify.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/source_settings.php';

function imageFail(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $message;
    exit;
}

$rawUrl = trim((string) ($_GET['url'] ?? ''));
$url = filter_var($rawUrl, FILTER_VALIDATE_URL);

if (!is_string($url) || $url === '') {
    imageFail(400, 'Bad image URL.');
}

$parts = parse_url($url);
$host = strtolower((string) ($parts['host'] ?? ''));
$scheme = strtolower((string) ($parts['scheme'] ?? ''));

$allowedHost = str_ends_with($host, '.scdn.co')
    || str_ends_with($host, '.spotifycdn.com')
    || str_ends_with($host, '.yandex.net')
    || str_ends_with($host, '.yandex.ru')
    || str_ends_with($host, '.userapi.com')
    || str_ends_with($host, '.vk.com')
    || str_ends_with($host, '.vkuser.net');

if ($scheme !== 'https' || !$allowedHost || isset($parts['user']) || isset($parts['pass'])) {
    imageFail(403, 'Host is not allowed.');
}

$cacheDir = STORAGE_ROOT . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'covers';

if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
    imageFail(500, 'Cache directory is unavailable.');
}

$key = hash('sha256', $url);
$extensions = ['jpg', 'png', 'webp', 'gif', 'avif'];
$cacheFile = null;

foreach ($extensions as $extension) {
    $candidate = $cacheDir . DIRECTORY_SEPARATOR . $key . '.' . $extension;

    if (is_file($candidate) && (time() - filemtime($candidate)) < 31536000) {
        $cacheFile = $candidate;
        break;
    }
}

if ($cacheFile === null) {
    $proxy = (string) (sourceSetting('image_proxy_url', '127.0.0.1:10888') ?? '');
    $proxy = trim($proxy);
    $proxy = preg_replace('#^socks5h?://#i', '', $proxy);
    $proxy = trim((string) $proxy);

    if (str_contains($proxy, '@')) {
        $proxyParts = explode('@', $proxy);
        $proxy = (string) end($proxyParts);
    }

    $proxy = trim($proxy, "@ \t\n\r\0\x0B");
    $proxy = preg_replace('/\s+/', '', $proxy);

    if ($proxy === '') {
        imageFail(502, 'Image proxy is not configured.');
    }

    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_PROXY => $proxy,
        CURLOPT_PROXYTYPE => CURLPROXY_SOCKS5_HOSTNAME,
        CURLOPT_PROXYAUTH => CURLAUTH_NONE,
        CURLOPT_HTTPHEADER => [
            'Accept: image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0',
        ],
    ]);

    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $contentType = (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE);
    $error = curl_error($handle);
    curl_close($handle);

    if ($body === false || $status !== 200 || $body === '' || $error !== '') {
        imageFail(502, 'Image unavailable.');
    }

    $mime = strtolower(trim(explode(';', $contentType)[0]));
    $extensionMap = [
        'image/jpeg' => 'jpg',
        'image/jpg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/avif' => 'avif',
    ];

    if (!isset($extensionMap[$mime])) {
        imageFail(502, 'Unsupported image type.');
    }

    $extension = $extensionMap[$mime];
    $target = $cacheDir . DIRECTORY_SEPARATOR . $key . '.' . $extension;
    $tmp = tempnam($cacheDir, 'cover_');

    if ($tmp !== false) {
        @unlink($target);
    }

    if ($tmp === false || file_put_contents($tmp, $body, LOCK_EX) === false || !@rename($tmp, $target)) {
        if (is_string($tmp) && is_file($tmp)) {
            @unlink($tmp);
        }

        imageFail(500, 'Could not cache image.');
    }

    $cacheFile = $target;
    $mimeOut = $mime;
} else {
    $extension = strtolower(pathinfo($cacheFile, PATHINFO_EXTENSION));
    $mimeOut = match ($extension) {
        'jpg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'avif' => 'image/avif',
        default => 'application/octet-stream',
    };
}

header('Content-Type: ' . $mimeOut);
header('Content-Length: ' . (string) filesize($cacheFile));
header('Cache-Control: public, max-age=31536000, immutable');
header('X-Content-Type-Options: nosniff');

$etag = '"' . sha1_file($cacheFile) . '"';
header('ETag: ' . $etag);

$etagValue = trim($etag, '"');
$ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
$ifNoneMatch = preg_replace('#^W/#i', '', $ifNoneMatch);
$ifNoneMatch = trim((string) $ifNoneMatch, " \t\n\r\0\x0B\"");

if ($ifNoneMatch !== '' && ($ifNoneMatch === $etagValue || $ifNoneMatch === '*')) {
    http_response_code(304);
    header('Content-Length: 0');
    exit;
}

readfile($cacheFile);
exit;
