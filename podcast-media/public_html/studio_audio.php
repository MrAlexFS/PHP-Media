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

$dir = STORAGE_ROOT . DIRECTORY_SEPARATOR . 'studio-audio';
$real = realpath($dir . DIRECTORY_SEPARATOR . basename((string) $row['audio_path']));
$root = realpath($dir);

if ($real === false || $root === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
    jsonFail(404, 'Аудио не найдено.');
}

$mime = (string) $row['mime_type'];
if ($mime === '') $mime = mime_content_type($real) ?: 'audio/mpeg';

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($real));
header('Accept-Ranges: none');
header('Cache-Control: private, max-age=60');
readfile($real);
