<?php
declare(strict_types=1);

/**
 * Отдача обложек треков и подкастов.
 *
 * GET cover.php?id=<track_id>          — обложка трека;
 * GET cover.php?podcast=<podcast_id>   — обложка подкаста.
 *
 * Если своей обложки нет, она подтягивается из Яндекс.Музыки
 * и сохраняется в закрытом хранилище. Если найти не удалось —
 * отдаётся брендированная SVG-заглушка (без 404, чтобы в списках
 * не было «битых» картинок).
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/cover_service.php';

$user = currentUser($pdo);

$kind = 'track';
$id = intParam($_GET, 'id', 1);

if ($id === null) {
    $podcastId = intParam($_GET, 'podcast', 1);

    if ($podcastId === null) {
        jsonFail(400, 'Некорректный идентификатор обложки.');
    }

    $kind = 'podcast';
    $id = $podcastId;
}

if ($kind === 'track') {
    $stmt = $pdo->prepare(
        'SELECT id, title, cover_path, status, uploader_id
         FROM tracks
         WHERE id = :id
         LIMIT 1'
    );
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();

    $isAllowed = $row !== false && (
        $row['status'] === 'published'
        || ($user !== null && canManageTrack($user, $row))
    );

    $title = $row === false ? '' : (string) $row['title'];
} else {
    $stmt = $pdo->prepare(
        'SELECT id, title, cover_path, status, created_by
         FROM podcasts
         WHERE id = :id
         LIMIT 1'
    );
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();

    $isAllowed = $row !== false && (
        $row['status'] === 'published'
        || ($user !== null && $user['role'] === 'admin')
        || (
            $user !== null
            && $row['created_by'] !== null
            && (int) $row['created_by'] === (int) $user['id']
        )
    );

    $title = $row === false ? '' : (string) $row['title'];
}

if (!$isAllowed) {
    jsonFail(404, 'Обложка не найдена.');
}

// Освобождаем сессию до возможного сетевого поиска обложки:
// списки с десятками обложек не должны выстраиваться в очередь.
session_write_close();

$absolute = null;
$mime = null;

if (!empty($row['cover_path'])) {
    $absolute = resolveStoredCoverPath((string) $row['cover_path']);
    $mime = $absolute === null ? null : coverMimeByPath($absolute);
}

if ($absolute === null) {
    $resolved = resolveCover($pdo, $kind, $id);

    if ($resolved !== null) {
        $absolute = $resolved['absolute'];
        $mime = $resolved['mime'];
    }
}

header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');

// Небольшие миниатюры для карточек: не отдаём многомегабайтные оригиналы.
$requestedSize = (int) ($_GET['size'] ?? 0);

if ($absolute !== null && $mime !== null && $requestedSize >= 64 && function_exists('imagecreatefromstring')) {
    $requestedSize = min(480, $requestedSize);
    $thumbDir = STORAGE_ROOT . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'thumbs';
    $thumbKey = hash('sha256', $absolute . '|' . (string) filemtime($absolute) . '|' . $requestedSize) . '.jpg';
    $thumbFile = $thumbDir . DIRECTORY_SEPARATOR . $thumbKey;

    if (!is_file($thumbFile)) {
        if (!is_dir($thumbDir) && !@mkdir($thumbDir, 0775, true) && !is_dir($thumbDir)) {
            $thumbFile = null;
        }

        if ($thumbFile !== null) {
            $sourceData = @file_get_contents($absolute);
            $sourceImage = $sourceData !== false ? @imagecreatefromstring($sourceData) : false;

            if ($sourceImage !== false) {
                $width = imagesx($sourceImage);
                $height = imagesy($sourceImage);
                $ratio = min(1, $requestedSize / max($width, $height));
                $newWidth = max(1, (int) round($width * $ratio));
                $newHeight = max(1, (int) round($height * $ratio));
                $thumb = imagecreatetruecolor($newWidth, $newHeight);
                $black = imagecolorallocate($thumb, 24, 24, 24);
                imagefill($thumb, 0, 0, $black);
                imagecopyresampled($thumb, $sourceImage, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
                $tmp = $thumbFile . '.tmp';
                @imagejpeg($thumb, $tmp, 82);
                @rename($tmp, $thumbFile);
                imagedestroy($thumb);
                imagedestroy($sourceImage);
            }
        }
    }

    if ($thumbFile !== null && is_file($thumbFile)) {
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . (string) filesize($thumbFile));
        header('Cache-Control: public, max-age=31536000, immutable');
        readfile($thumbFile);
        exit;
    }
}

if ($absolute !== null && $mime !== null) {
    $fileSize = filesize($absolute);

    if ($fileSize !== false && $fileSize > 0) {
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . $fileSize);
        header('Content-Disposition: inline; filename="cover-'
            . $id . '.' . pathinfo($absolute, PATHINFO_EXTENSION) . '"');

        readfile($absolute);
        exit;
    }
}

// Заглушка: всегда валидная картинка.
$svg = placeholderCoverSvg($title, $id);
$etag = '"' . md5($svg) . '"';

if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}

header('Content-Type: image/svg+xml; charset=utf-8');
header('Content-Length: ' . strlen($svg));
header('ETag: ' . $etag);
header('Cache-Control: private, max-age=600');

echo $svg;
exit;
