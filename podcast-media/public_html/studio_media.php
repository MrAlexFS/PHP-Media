<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

requireMethod('GET');
$user = currentUser($pdo);
$type = (string) ($_GET['type'] ?? 'avatar');
$id = intParam($_GET, 'id', 1);

if ($id === null || !in_array($type, ['avatar', 'banner', 'cover'], true)) {
    jsonFail(404, 'Файл не найден.');
}

$isEditor = $user !== null && in_array($user['role'], ['editor', 'admin'], true);
$path = null;
$collectionBanner = $type === 'banner' && !empty($_GET['collection']);

if ($collectionBanner) {
    $stmt = $pdo->prepare(
        'SELECT banner_path AS file, user_id, status
         FROM studio_submissions WHERE id = :id LIMIT 1'
    );
} elseif ($type === 'cover') {
    $stmt = $pdo->prepare(
        'SELECT s.cover_path AS file, s.status, st.user_id, st.id AS studio_id
         FROM studio_submissions s
         JOIN artist_studios st ON st.id = s.studio_id
         WHERE s.id = :id LIMIT 1'
    );
} else {
    $column = $type === 'banner' ? 'banner_path' : 'avatar_path';
    $stmt = $pdo->prepare(
        'SELECT ' . $column . ' AS file, user_id, id AS studio_id
         FROM artist_studios WHERE id = :id LIMIT 1'
    );
}

$stmt->execute(['id' => $id]);
$row = $stmt->fetch();

if ($row === false || empty($row['file'])
    || (
        ! $isEditor
        && ($user === null || (int) $row['user_id'] !== (int) $user['id'])
        && (($row['status'] ?? '') !== 'approved')
    )) {
    jsonFail(404, 'Файл не найден.');
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$dir = STORAGE_ROOT . DIRECTORY_SEPARATOR . ($type === 'avatar' ? 'studio-avatars' : ($type === 'banner' ? 'studio-banners' : 'studio-covers'));
$real = realpath($dir . DIRECTORY_SEPARATOR . basename((string) $row['file']));
$root = realpath($dir);

if ($real === false || $root === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
    jsonFail(404, 'Файл не найден.');
}

$mime = mime_content_type($real) ?: 'image/jpeg';
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) $mime = 'image/jpeg';

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($real));
header('Cache-Control: private, max-age=300');
readfile($real);
