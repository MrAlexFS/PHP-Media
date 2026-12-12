<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

$playlistId = intParam($_GET, 'id', 1);

if ($playlistId === null) {
    http_response_code(404);
    exit;
}

$stmt = $pdo->prepare('SELECT cover_path FROM playlists WHERE id = :id LIMIT 1');
$stmt->execute(['id' => $playlistId]);
$cover = $stmt->fetchColumn();

if (!is_string($cover) || $cover === '') {
    http_response_code(404);
    exit;
}

$path = STORAGE_ROOT . DIRECTORY_SEPARATOR . 'playlist-covers' . DIRECTORY_SEPARATOR . basename($cover);

if (!is_file($path)) {
    http_response_code(404);
    exit;
}

$mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
    'png' => 'image/png',
    'webp' => 'image/webp',
    default => 'image/jpeg',
};

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($path));
header('Cache-Control: public, max-age=2592000');
readfile($path);
