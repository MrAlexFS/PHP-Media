<?php
declare(strict_types=1);

/**
 * Подтягивание обложек из Яндекс.Музыки для треков и подкастов.
 *
 * php tools/fetch_covers.php            — только для записей без обложки;
 * php tools/fetch_covers.php --force    — перезаписать все обложки;
 * php tools/fetch_covers.php --limit=5  — обработать не больше 5 записей.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/cover_service.php';

$force = in_array('--force', $argv, true);
$limit = 0;

foreach ($argv as $argument) {
    if (preg_match('/\A--limit=(\d+)\z/', $argument, $matches)) {
        $limit = (int) $matches[1];
    }
}

if (!is_dir(COVER_STORAGE_DIR) && !mkdir(COVER_STORAGE_DIR, 0750, true) && !is_dir(COVER_STORAGE_DIR)) {
    exit('Не удалось создать каталог обложек.' . PHP_EOL);
}

$targets = [];

$trackStmt = $pdo->prepare(
    'SELECT id, title, cover_path FROM tracks ORDER BY id ASC'
);
$trackStmt->execute();

foreach ($trackStmt->fetchAll() as $row) {
    $targets[] = ['track', (int) $row['id'], (string) $row['title'], (string) ($row['cover_path'] ?? '')];
}

$podcastStmt = $pdo->prepare(
    'SELECT id, title, cover_path FROM podcasts ORDER BY id ASC'
);
$podcastStmt->execute();

foreach ($podcastStmt->fetchAll() as $row) {
    $targets[] = ['podcast', (int) $row['id'], (string) $row['title'], (string) ($row['cover_path'] ?? '')];
}

$done = 0;
$failed = 0;
$skipped = 0;

foreach ($targets as [$kind, $id, $title, $coverPath]) {
    if ($limit > 0 && ($done + $failed) >= $limit) {
        break;
    }

    if (!$force && $coverPath !== '' && resolveStoredCoverPath($coverPath) !== null) {
        $skipped++;
        continue;
    }

    $result = resolveCover($pdo, $kind, $id, $force);

    if ($result === null) {
        $failed++;
        echo '[' . $kind . ' #' . $id . '] не найдено: ' . $title . PHP_EOL;
    } else {
        $done++;
        echo '[' . $kind . ' #' . $id . '] ' . $result['relative'] . ' ← ' . $title . PHP_EOL;
    }
}

echo PHP_EOL;
echo 'Готово: обновлено ' . $done
    . ', не найдено ' . $failed
    . ', пропущено ' . $skipped . PHP_EOL;
