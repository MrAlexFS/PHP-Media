<?php
declare(strict_types=1);

/**
 * Внутренний endpoint рабочей области администратора/редактора.
 * Возвращает только содержимое выбранного раздела; общий каркас
 * остаётся на странице workspace.php и не перезагружается.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

$user = requireAuthenticatedUser($pdo);
requireEditorOrAdmin($user);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

$sections = [
    'overview' => 'index.php',
    'upload' => 'upload-form.php',
    'upload-submit' => 'upload-track.php',
    'podcasts' => 'podcasts.php',
    'tracks' => 'tracks.php',
    'tags' => 'tags.php',
    'feedback' => 'feedback.php',
    'users' => 'users.php',
    'sources' => 'sources.php',
    'captcha' => 'captcha.php',
    'yandex' => 'yandex.php',
    'reports' => 'reports.php',
    'review' => 'studio-reviews.php',
    'search' => 'studio-search.php',
];

$section = strtolower(trim((string) ($_GET['section'] ?? 'overview')));

if ($section === 'overview' && ($user['role'] ?? '') === 'editor') {
    $sections['overview'] = 'editor-overview.php';
}

if (!isset($sections[$section])) {
    http_response_code(404);
    echo '<div class="workspace-error">Раздел не найден.</div>';
    exit;
}

$adminOnly = ['sources', 'captcha', 'yandex', 'reports'];

if (in_array($section, $adminOnly, true) && ($user['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo '<div class="workspace-error">Недостаточно прав для этого раздела.</div>';
    exit;
}

if (in_array($section, ['review', 'search'], true) && ($user['role'] ?? '') !== 'editor') {
    http_response_code(403);
    echo '<div class="workspace-error">Раздел доступен только редактору.</div>';
    exit;
}

define('ADMIN_FRAGMENT', true);

$file = __DIR__ . DIRECTORY_SEPARATOR . $sections[$section];

if (!is_file($file)) {
    http_response_code(404);
    echo '<div class="workspace-error">Раздел не найден.</div>';
    exit;
}

ob_start();

try {
    require $file;
    $html = (string) ob_get_clean();
    echo $html;
} catch (AdminFragmentRedirect $redirect) {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'status' => 'ok',
        'redirect' => $redirect->path(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $error) {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }

    error_log('Admin section error: ' . $error->getMessage());
    http_response_code(500);
    echo '<div class="workspace-error">Не удалось загрузить раздел. Попробуйте ещё раз.</div>';
}
