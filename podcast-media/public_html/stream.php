<?php
declare(strict_types=1);

/**
 * Единственный контроллер отдачи аудиофайлов.
 *
 * GET stream.php?id=<track_id>            — воспроизведение;
 * GET stream.php?id=<track_id>&dl=1       — скачивание.
 *
 * Файлы лежат вне публичной директории; прямой URL к ним
 * невозможен. Права проверяются до открытия файла.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/stream_service.php';

requireMethod('GET', 'HEAD');

$user = requireAuth($pdo);

$trackId = intParam($_GET, 'id', 1);

if ($trackId === null) {
    jsonFail(400, 'Некорректный ID аудиоматериала.');
}

$stmt = $pdo->prepare(
    'SELECT id, title, file_path, mime_type, status, uploader_id
     FROM tracks
     WHERE id = :id
     LIMIT 1'
);

$stmt->execute(['id' => $trackId]);
$track = $stmt->fetch();

if ($track === false) {
    jsonFail(404, 'Аудиоматериал не найден.');
}

// Права: опубликованное слушают все, скрытое — только владелец
// (editor) и администратор. Существование закрытого материала
// не раскрываем.
$canListen = $track['status'] === 'published'
    || canManageTrack($user, $track);

if (!$canListen) {
    jsonFail(404, 'Аудиоматериал не найден.');
}

$filePath = resolveStoredAudioPath((string) $track['file_path']);

if ($filePath === null) {
    error_log('Недопустимый путь аудиофайла для трека ' . $trackId);

    jsonFail(404, 'Файл не найден.');
}

$mimeType = audioMimeType($filePath);

if ($mimeType === null) {
    jsonFail(404, 'Файл не найден.');
}

$isDownload = isset($_GET['dl']) && $_GET['dl'] !== '0';

// Скачивание фиксируем отдельно от прослушивания.
if ($isDownload) {
    try {
        $log = $pdo->prepare(
            'INSERT INTO download_logs (user_id, track_title, track_artist, track_audio)
             VALUES (:user_id, :title, :artist, :audio)'
        );

        $log->execute([
            'user_id' => (int) $user['id'],
            'title' => clip((string) $track['title'], 200),
            'artist' => 'VARO SOUND',
            'audio' => 'stream.php?id=' . $trackId,
        ]);
    } catch (Throwable $e) {
        error_log('Не удалось записать скачивание: ' . $e->getMessage());
    }
}

$extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

$safeTitle = preg_replace(
    '/[\\\\\/:*?"<>|]+/u',
    ' ',
    (string) $track['title']
);

$downloadName = (trim((string) $safeTitle) !== ''
    ? trim((string) $safeTitle)
    : 'track-' . $trackId)
    . '.' . $extension;

serveAudioFile(
    $pdo,
    $trackId,
    $filePath,
    $mimeType,
    $downloadName,
    $isDownload,
    (int) $user['id']
);
