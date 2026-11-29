<?php
declare(strict_types=1);

/**
 * Скачивание аудиоматериала: download.php?id=<track_id>.
 * Делегирует единому контроллеру stream.php в режиме attachment.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

requireMethod('GET');

$trackId = intParam($_GET, 'id', 1)
    ?? intParam($_GET, 'track_id', 1);

if ($trackId === null) {
    jsonFail(400, 'Некорректный ID аудиоматериала.');
}

$_GET['id'] = (string) $trackId;
$_GET['dl'] = '1';

require __DIR__ . '/stream.php';
