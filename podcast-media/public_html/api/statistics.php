<?php
declare(strict_types=1);

/**
 * API: отчёты и статистика. Доступ — только admin.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/reports.php';

requireMethod('GET');

$user = requireAuth($pdo);
requireAdminRole($user);

$report = buildReport($pdo);

$days = [];

foreach ($report['byDay'] as $row) {
    $days[] = [
        'day' => (string) $row['day'],
        'plays' => (int) $row['plays'],
        'listeners' => (int) $row['listeners'],
    ];
}

$topTracks = [];

foreach ($report['topTracks'] as $row) {
    $topTracks[] = [
        'id' => (int) $row['id'],
        'title' => (string) $row['title'],
        'plays' => (int) $row['plays'],
        'completed' => (int) $row['completed'],
        'seconds' => (int) $row['seconds'],
    ];
}

$activeUsers = [];

foreach ($report['activeUsers'] as $row) {
    $activeUsers[] = [
        'id' => (int) $row['id'],
        'username' => (string) $row['username'],
        'role' => (string) $row['role'],
        'plays' => (int) $row['plays'],
        'last_listen' => $row['last_listen'],
    ];
}

jsonOut([
    'status' => 'ok',
    'totals' => $report['totals'],
    'top_tracks' => $topTracks,
    'per_day' => $days,
    'active_users' => $activeUsers,
]);
