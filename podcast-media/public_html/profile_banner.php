<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

requireMethod('GET');
$user = requireAuth($pdo);
$id = intParam($_GET, 'id', 1);

if ($id === null || $id !== (int) $user['id']) {
    jsonFail(404, 'Баннер не найден.');
}

$path = (string) ($user['banner_path'] ?? '');

if ($path === '') {
    jsonFail(404, 'Баннер не найден.');
}

$fileName = basename($path);
$absolute = PROFILE_BANNER_STORAGE_DIR . DIRECTORY_SEPARATOR . $fileName;
$real = realpath($absolute);
$root = realpath(PROFILE_BANNER_STORAGE_DIR);

if ($real === false || $root === false
    || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)
    || !is_file($real)) {
    jsonFail(404, 'Баннер не найден.');
}

$mime = mime_content_type($real) ?: 'image/jpeg';

if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    $mime = 'image/jpeg';
}

session_write_close();

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($real));
header('Cache-Control: private, max-age=300');
header('X-Content-Type-Options: nosniff');
readfile($real);
