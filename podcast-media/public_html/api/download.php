<?php
declare(strict_types=1);

/**
 * Скачивание трека из коллекции.
 * Разрешены только записи медиатеки: произвольные URL и пути
 * из браузера больше не принимаются.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

requireMethod('GET');
$user = requireAuth($pdo);

$trackId = clip((string) ($_GET['track_id'] ?? ''), 100);

if ($trackId === '') {
    jsonFail(400, 'Не указан идентификатор трека.');
}

$targetId = null;

if (preg_match('/\Adb_(\d+)\z/', $trackId, $matches)) {
    $targetId = (int) $matches[1];
} else {
    $stmt = $pdo->prepare(
        'SELECT track_audio
         FROM favorites
         WHERE user_id = :user_id AND track_id = :track_id
         LIMIT 1'
    );

    $stmt->execute([
        'user_id' => (int) $user['id'],
        'track_id' => $trackId,
    ]);

    $audio = $stmt->fetchColumn();

    if (
        is_string($audio)
        && preg_match('/\Astream\.php\?id=(\d+)\z/', $audio, $matches)
    ) {
        $targetId = (int) $matches[1];
    }
}

if ($targetId === null || $targetId < 1) {
    jsonFail(404, 'Скачивание доступно только для аудиоматериалов медиатеки.');
}

$_GET['id'] = (string) $targetId;
$_GET['dl'] = '1';

require dirname(__DIR__) . '/stream.php';
