<?php
declare(strict_types=1);

/**
 * Устаревший адрес отдачи аудио.
 * Оставлен для обратной совместимости: перенаправляет
 * на единый защищённый контроллер stream.php.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

requireMethod('GET', 'HEAD');

$trackId = intParam($_GET, 'id', 1);

if ($trackId === null) {
    jsonFail(400, 'Некорректный ID аудиоматериала.');
}

$target = 'stream.php?id=' . $trackId;

if (isset($_GET['dl'])) {
    $target .= '&dl=1';
}

redirect($target);
