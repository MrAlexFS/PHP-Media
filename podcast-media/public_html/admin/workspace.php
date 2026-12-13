<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

$user = requireAuthenticatedUser($pdo);
requireEditorOrAdmin($user);

$isAdmin = ($user['role'] ?? '') === 'admin';
$isEditor = ($user['role'] ?? '') === 'editor';
$modeTitle = $isAdmin ? 'Админ-панель' : 'Редакция';

$sections = [
    'overview' => ['label' => 'Обзор', 'title' => 'Обзор'],
    'review' => ['label' => 'Редакция', 'title' => 'Проверка материалов'],
    'search' => ['label' => 'Поиск', 'title' => 'Поиск по студии'],
    'upload' => ['label' => 'Загрузка', 'title' => 'Загрузка аудио'],
    'podcasts' => ['label' => 'Подкасты', 'title' => 'Подкасты'],
    'tracks' => ['label' => 'Материалы', 'title' => 'Материалы'],
    'tags' => ['label' => 'Теги', 'title' => 'Теги'],
    'feedback' => ['label' => 'Обратная связь', 'title' => 'Обратная связь'],
    'users' => ['label' => 'Пользователи', 'title' => 'Пользователи'],
    'sources' => ['label' => 'Источники', 'title' => 'Источники музыки'],
    'captcha' => ['label' => 'Защита', 'title' => 'Защита / CAPTCHA'],
    'yandex' => ['label' => 'Яндекс Музыка', 'title' => 'Яндекс Музыка'],
    'reports' => ['label' => 'Отчёты', 'title' => 'Отчёты'],
];

if ($isAdmin) {
    unset($sections['review'], $sections['search']);
} else {
    unset($sections['sources'], $sections['captcha'], $sections['yandex'], $sections['reports']);
}

$requestedSection = (string) ($_GET['section'] ?? 'overview');
if (!isset($sections[$requestedSection])) {
    $requestedSection = 'overview';
}

$displayName = trim((string) ($user['display_name'] ?? '')) ?: (string) $user['username'];
$roleLabel = $isAdmin ? 'Администратор' : 'Редактор';
$initial = mb_strtoupper(mb_substr($displayName, 0, 1));
$currentTitle = $sections[$requestedSection]['title'];

$reviewUnread = 0;

if (!$isAdmin) {
    try {
        $unreadStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND is_read = 0'
        );
        $unreadStmt->execute(['user_id' => (int) $user['id']]);
        $reviewUnread = (int) $unreadStmt->fetchColumn();
    } catch (Throwable $error) {
        $reviewUnread = 0;
    }
}

$workspaceJs = dirname(__DIR__) . '/assets/js/admin-workspace.js';
$workspaceCss = dirname(__DIR__) . '/assets/css/admin-workspace.css';
$adminLightCss = dirname(__DIR__) . '/assets/css/admin-light.css';
$i18nJs = dirname(__DIR__) . '/assets/js/i18n.js';
$assetVersion = (string) max(
    is_file($workspaceJs) ? (int) filemtime($workspaceJs) : 1,
    is_file($workspaceCss) ? (int) filemtime($workspaceCss) : 1,
    is_file($adminLightCss) ? (int) filemtime($adminLightCss) : 1,
    is_file($i18nJs) ? (int) filemtime($i18nJs) : 1
);
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(csrfToken()) ?>">
    <title><?= e($currentTitle) ?> — VARO SOUND</title>
    <script>
        (function () {
            try {
                var saved = localStorage.getItem('mediateka_theme') || 'dark';
                var dark = window.matchMedia
                    && window.matchMedia('(prefers-color-scheme: dark)').matches;
                var theme = saved === 'system'
                    ? (dark ? 'dark' : 'light')
                    : (saved === 'light' ? 'light' : 'dark');
                document.documentElement.dataset.theme = theme;
            } catch (error) {
                document.documentElement.dataset.theme = 'dark';
            }
        })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=swap&subset=cyrillic" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="../assets/css/admin.css">
    <link rel="stylesheet" href="../assets/css/admin-workspace.css?v=<?= e($assetVersion) ?>">
    <link rel="stylesheet" href="../assets/css/admin-light.css?v=<?= e($assetVersion) ?>">
</head>
<body class="admin-workspace-body">
<div class="admin-workspace" data-workspace>
    <aside class="admin-sidebar">
        <div class="admin-sidebar-top">
            <a class="admin-brand" href="../index.php">
                <span class="admin-brand-name">VARO SOUND</span>
                <span class="admin-brand-caption"><?= e($modeTitle) ?></span>
            </a>

            <nav class="admin-nav" aria-label="<?= e($modeTitle) ?>">
                <?php foreach ($sections as $key => $section): ?>
                    <button type="button"
                            class="admin-nav-item<?= $key === $requestedSection ? ' is-active' : '' ?>"
                            data-admin-section="<?= e($key) ?>">
                        <?= e($section['label']) ?>
                        <?php if ($key === 'review' && $reviewUnread > 0): ?>
                            <b class="admin-nav-badge"><?= $reviewUnread ?></b>
                        <?php endif; ?>
                    </button>
                <?php endforeach; ?>
            </nav>
        </div>

        <div class="admin-sidebar-bottom">
            <div class="admin-user">
                <span class="admin-user-avatar"><?= e($initial) ?></span>
                <span class="admin-user-copy">
                    <strong><?= e($displayName) ?></strong>
                    <small><?= e($roleLabel) ?></small>
                </span>
            </div>
            <a class="admin-site-link" href="../index.php">Вернуться на сайт</a>
            <label class="admin-language">
                <span data-i18n="settings.language">Язык</span>
                <select id="adminLanguage">
                    <option value="ru">Русский</option>
                    <option value="en">English</option>
                </select>
            </label>
            <form method="post" action="logout.php" class="admin-logout">
                <?= csrfField() ?>
                <button type="submit">Выйти</button>
            </form>
        </div>
    </aside>

    <main class="admin-main">
        <header class="admin-main-head">
            <div>
                <span class="admin-eyebrow"><?= e($modeTitle) ?></span>
                <h1 id="adminPageTitle"><?= e($currentTitle) ?></h1>
            </div>
            <span class="admin-head-note">Единая рабочая область</span>
        </header>

        <div class="admin-content" id="adminContent">
            <div class="admin-loading">Загрузка раздела…</div>
        </div>
    </main>
</div>

<script>
window.ADMIN_WORKSPACE = {
    initialSection: <?= json_encode($requestedSection, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
    sections: <?= json_encode(array_map(static fn (array $item): string => $item['title'], $sections), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>
};
</script>
<script src="../assets/js/i18n.js?v=<?= e($assetVersion) ?>"></script>
<script src="../assets/js/admin-workspace.js?v=<?= e($assetVersion) ?>"></script>
</body>
</html>
