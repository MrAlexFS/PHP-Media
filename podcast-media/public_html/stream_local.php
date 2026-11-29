<?php
declare(strict_types=1);

/**
 * Устаревший адрес вида stream_local.php?file=<имя>.
 *
 * Больше не отдаёт произвольные файлы: имя сопоставляется
 * с записью в БД, после чего запрос уходит в stream.php.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

requireMethod('GET', 'HEAD');
requireAuth($pdo);

$file = basename((string) ($_GET['file'] ?? ''));

if ($file === '' || !preg_match('/\A[a-f0-9]{32}\.[a-z0-9]{2,5}\z/', $file)) {
    jsonFail(400, 'Некорректное имя файла.');
}

$stmt = $pdo->prepare(
    'SELECT id
     FROM tracks
     WHERE file_path = :path
     LIMIT 1'
);

$stmt->execute(['path' => 'audio/' . $file]);
$trackId = $stmt->fetchColumn();

if ($trackId === false) {
    jsonFail(404, 'Файл не найден.');
}

$_GET['id'] = (string) (int) $trackId;
unset($_GET['file']);

require __DIR__ . '/stream.php';
