<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

requireMethod('GET');
$user = currentUser($pdo);
$id = intParam($_GET, 'id', 1);

if ($id === null) {
    jsonFail(404, 'Аудио не найдено.');
}

$stmt = $pdo->prepare(
    'SELECT s.audio_path, s.mime_type, s.user_id, s.status
     FROM studio_submissions s WHERE s.id = :id LIMIT 1'
);
$stmt->execute(['id' => $id]);
$row = $stmt->fetch();

$isEditor = $user !== null && in_array($user['role'], ['editor', 'admin'], true);

if ($row === false
    || (
        $row['status'] !== 'approved'
        && ! $isEditor
        && ($user === null || (int) $row['user_id'] !== (int) $user['id'])
    )) {
    jsonFail(404, 'Аудио не найдено.');
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$dir = STORAGE_ROOT . DIRECTORY_SEPARATOR . 'studio-audio';
$real = realpath($dir . DIRECTORY_SEPARATOR . basename((string) $row['audio_path']));
$root = realpath($dir);

if ($real === false || $root === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
    $backupDir = STORAGE_ROOT . DIRECTORY_SEPARATOR . 'studio-audio-backup';
    $backupReal = realpath($backupDir . DIRECTORY_SEPARATOR . basename((string) $row['audio_path']));
    $backupRoot = realpath($backupDir);

    if ($backupReal !== false && $backupRoot !== false
        && str_starts_with($backupReal, $backupRoot . DIRECTORY_SEPARATOR)) {
        $real = $backupReal;
    } else {
        jsonFail(404, 'Аудио не найдено.');
    }
}

$mime = (string) $row['mime_type'];
if ($mime === '') $mime = mime_content_type($real) ?: 'audio/mpeg';

$size = filesize($real);
$start = 0;
$end = $size - 1;
$range = (string) ($_SERVER['HTTP_RANGE'] ?? '');

if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/i', trim($range), $matches)) {
    if ($matches[1] !== '') {
        $start = (int) $matches[1];
        if ($matches[2] !== '') {
            $end = min((int) $matches[2], $size - 1);
        }
    } elseif ($matches[2] !== '') {
        $start = max(0, $size - (int) $matches[2]);
    }

    if ($start > $end || $start >= $size) {
        header('Content-Range: bytes */' . $size);
        http_response_code(416);
        exit;
    }

    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}

$length = $end - $start + 1;

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) $length);
header('Accept-Ranges: bytes');
header('Cache-Control: private, max-age=60');

$handle = fopen($real, 'rb');

if ($handle === false) {
    jsonFail(404, 'Аудио не найдено.');
}

fseek($handle, $start);

while (!feof($handle) && $length > 0) {
    $chunk = fread($handle, min(8192, $length));
    if ($chunk === false) break;
    echo $chunk;
    $length -= strlen($chunk);
}

fclose($handle);
