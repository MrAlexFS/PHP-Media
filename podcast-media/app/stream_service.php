<?php
declare(strict_types=1);

/**
 * Отдача аудиофайла из закрытого хранилища с поддержкой
 * HTTP Range (206 Partial Content) и учётом прослушивания.
 *
 * Функция не доверяет пути из запроса: вызывающий код обязан
 * передать уже проверенный абсолютный путь.
 */

/**
 * Преобразует относительный путь из БД в проверенный
 * абсолютный путь внутри закрытого аудиохранилища.
 *
 * Возвращает null, если путь выходит за пределы хранилища.
 */
function resolveStoredAudioPath(string $relativePath): ?string
{
    if (!preg_match(
        '~\Aaudio/([a-f0-9]{32}\.[a-z0-9]{2,5})\z~',
        $relativePath,
        $matches
    )) {
        return null;
    }

    $baseDirectory = realpath(AUDIO_STORAGE_DIR);

    if ($baseDirectory === false) {
        return null;
    }

    $absolute = realpath(
        $baseDirectory . DIRECTORY_SEPARATOR . $matches[1]
    );

    if (
        $absolute === false
        || !str_starts_with($absolute, $baseDirectory . DIRECTORY_SEPARATOR)
        || !is_file($absolute)
        || !is_readable($absolute)
    ) {
        return null;
    }

    return $absolute;
}

/**
 * MIME-тип по расширению файла из белого списка.
 */
function audioMimeType(string $path): ?string
{
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

    return match ($extension) {
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'ogg' => 'audio/ogg',
        'm4a' => 'audio/mp4',
        'mp4' => 'audio/mp4',
        default => null,
    };
}

/**
 * Разбирает заголовок Range.
 *
 * @return array{0:int,1:int}|null null — диапазон некорректен.
 */
function parseByteRange(string $header, int $fileSize): ?array
{
    $start = 0;
    $end = $fileSize - 1;

    if ($fileSize < 1) {
        return null;
    }

    if ($header === '') {
        return [$start, $end];
    }

    if (
        str_contains($header, ',')
        || preg_match('/\Abytes=(\d*)-(\d*)\z/', $header, $range) !== 1
        || ($range[1] === '' && $range[2] === '')
    ) {
        return null;
    }

    if ($range[1] === '') {
        // Суффиксный диапазон: bytes=-500
        $suffix = (int) $range[2];

        if ($suffix <= 0) {
            return null;
        }

        return [max(0, $fileSize - $suffix), $fileSize - 1];
    }

    $start = (int) $range[1];
    $end = $range[2] === '' ? $fileSize - 1 : (int) $range[2];

    if ($start >= $fileSize || $start > $end) {
        return null;
    }

    return [$start, min($end, $fileSize - 1)];
}

/**
 * Отдаёт файл клиенту и завершает запрос.
 */
function serveAudioFile(
    PDO $pdo,
    int $trackId,
    string $filePath,
    string $mimeType,
    string $downloadName,
    bool $asAttachment,
    ?int $userId
): never {
    $fileSize = filesize($filePath);

    if ($fileSize === false || $fileSize < 1) {
        jsonFail(404, 'Файл не найден.');
    }

    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    if (!in_array($method, ['GET', 'HEAD'], true)) {
        if (!headers_sent()) {
            header('Allow: GET, HEAD');
        }

        jsonFail(405, 'Метод запроса не поддерживается.');
    }

    $rangeHeader = trim((string) ($_SERVER['HTTP_RANGE'] ?? ''));
    $range = parseByteRange($rangeHeader, (int) $fileSize);

    if ($range === null) {
        if (!headers_sent()) {
            http_response_code(416);
            header('Content-Range: bytes */' . $fileSize);
            header('Content-Type: text/plain; charset=utf-8');
        }

        exit('Запрошенный диапазон байтов не поддерживается.');
    }

    [$start, $end] = $range;
    $length = $end - $start + 1;
    $isPartial = $rangeHeader !== '';

    $handle = fopen($filePath, 'rb');

    if ($handle === false) {
        jsonFail(500, 'Не удалось открыть аудиофайл.');
    }

    if (fseek($handle, $start) !== 0) {
        fclose($handle);
        jsonFail(500, 'Ошибка чтения аудиофайла.');
    }

    // Учитываем запуск воспроизведения (не каждый Range-запрос).
    if ($method === 'GET' && $start === 0) {
        try {
            $log = $pdo->prepare(
                'INSERT INTO statistics (track_id, user_id, listened_seconds, completed)
                 VALUES (:track_id, :user_id, 0, 0)'
            );

            $log->execute([
                'track_id' => $trackId,
                'user_id' => $userId,
            ]);

            $listenId = (int) $pdo->lastInsertId();
        } catch (Throwable $e) {
            error_log('Не удалось записать статистику: ' . $e->getMessage());
            $listenId = 0;
        }
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code($isPartial ? 206 : 200);
    header('Content-Type: ' . $mimeType);
    header('X-Content-Type-Options: nosniff');
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, no-store');
    header('Content-Length: ' . $length);

    header(
        'Content-Disposition: ' . ($asAttachment ? 'attachment' : 'inline')
        . '; filename="' . rawurlencode($downloadName) . '"'
        . "; filename*=UTF-8''" . rawurlencode($downloadName)
    );

    if ($isPartial) {
        header(
            'Content-Range: bytes ' . $start . '-' . $end . '/' . $fileSize
        );
    }

    if (isset($listenId) && $listenId > 0) {
        header('X-Listen-Id: ' . $listenId);
        header('Access-Control-Expose-Headers: Accept-Ranges, Content-Range, X-Listen-Id');
    }

    if ($method === 'HEAD') {
        fclose($handle);
        exit;
    }

    $remaining = $length;
    $chunkSize = 8192;

    set_time_limit(0);

    while ($remaining > 0 && !feof($handle)) {
        $chunk = fread($handle, min($chunkSize, $remaining));

        if ($chunk === false || $chunk === '') {
            break;
        }

        echo $chunk;

        $remaining -= strlen($chunk);

        flush();

        if (connection_aborted()) {
            break;
        }
    }

    fclose($handle);
    exit;
}
