<?php
declare(strict_types=1);

/**
 * Общий каркас страниц студии (admin/editor).
 * Все динамические значения выводятся через e().
 */

function adminNavItems(array $user): array
{
    $items = [
        ['href' => '../index.php', 'label' => 'Каталог', 'icon' => '🎧', 'key' => 'catalog'],
        ['href' => 'upload-form.php', 'label' => 'Загрузить аудио', 'icon' => '⬆️', 'key' => 'upload'],
        ['href' => 'podcasts.php', 'label' => 'Подкасты', 'icon' => '🎙️', 'key' => 'podcasts'],
        ['href' => 'tracks.php', 'label' => 'Материалы', 'icon' => '🎚️', 'key' => 'tracks'],
        ['href' => 'tags.php', 'label' => 'Теги', 'icon' => '🏷️', 'key' => 'tags'],
        ['href' => 'feedback.php', 'label' => 'Обратная связь', 'icon' => '✉️', 'key' => 'feedback'],
        ['href' => 'users.php', 'label' => 'Пользователи', 'icon' => '👥', 'key' => 'users'],
    ];

    if ($user['role'] === 'editor') {
        $items[] = ['href' => 'studio-reviews.php', 'label' => 'Проверка студий', 'icon' => '🎧', 'key' => 'studio-reviews'];
    }

    if ($user['role'] === 'admin') {
        $items[] = ['href' => 'sources.php', 'label' => 'Источники', 'icon' => '🌐', 'key' => 'sources'];
        $items[] = ['href' => 'captcha.php', 'label' => 'Защита / CAPTCHA', 'icon' => '🛡️', 'key' => 'captcha'];
        $items[] = ['href' => 'yandex.php', 'label' => 'Яндекс.Музыка', 'icon' => '🎵', 'key' => 'yandex'];
        $items[] = ['href' => 'reports.php', 'label' => 'Отчёты', 'icon' => '📊', 'key' => 'reports'];
    }

    return $items;
}

function renderAdminHeader(string $title, array $user, string $active = ''): void
{
    $roleLabels = [
        'listener' => 'Слушатель',
        'editor' => 'Редактор',
        'admin' => 'Администратор',
    ];

    $displayName = trim((string) ($user['display_name'] ?? ''));

    if ($displayName === '') {
        $displayName = (string) $user['username'];
    }

    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);

    $unreadNotifications = 0;

    if (($user['role'] ?? '') === 'editor' && isset($GLOBALS['pdo'])) {
        try {
            $unreadStmt = $GLOBALS['pdo']->prepare(
                'SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND is_read = 0'
            );
            $unreadStmt->execute(['user_id' => (int) $user['id']]);
            $unreadNotifications = (int) $unreadStmt->fetchColumn();
        } catch (Throwable $error) {
            $unreadNotifications = 0;
        }
    }
    ?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(csrfToken()) ?>">
    <title><?= e($title) ?> — VARO SOUND</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=swap&subset=cyrillic" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="../assets/css/admin.css">
</head>
<body class="studio-body">
<div class="app-layout studio-layout">
    <aside class="sidebar studio-sidebar">
        <div class="logo">VARO SOUND</div>
        <div class="studio-subtitle">Студия контента</div>

        <nav class="nav-menu">
            <?php foreach (adminNavItems($user) as $item): ?>
                <a class="nav-item studio-nav-item<?= $active === $item['key'] ? ' active' : '' ?>"
                   href="<?= e($item['href']) ?>">
                    <span class="icon"><?= e($item['icon']) ?></span>
                    <?= e($item['label']) ?>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="sidebar-bottom">
            <div class="studio-user">
                <div class="avatar"><?= e(mb_strtoupper(mb_substr($displayName, 0, 1))) ?></div>
                <div>
                    <div class="studio-user-name"><?= e($displayName) ?></div>
                    <div class="studio-user-role">
                        <?= e($roleLabels[$user['role']] ?? $user['role']) ?>
                    </div>
                </div>
            </div>
            <form method="post" action="logout.php" class="studio-logout-form">
                <?= csrfField() ?>
                <button type="submit" class="studio-logout">Выйти</button>
            </form>
        </div>
    </aside>

    <main class="main-content studio-main">
        <header class="studio-header">
            <h1><?= e($title) ?></h1>
            <?php if (($user['role'] ?? '') === 'editor'): ?>
                <a class="studio-header-notify" href="studio-reviews.php">
                    <span>Проверка студий</span>
                    <?php if ($unreadNotifications > 0): ?>
                        <b><?= $unreadNotifications ?></b>
                    <?php endif; ?>
                </a>
            <?php endif; ?>
        </header>

        <?php if (is_array($flash) && isset($flash['message'])): ?>
            <div class="flash flash-<?= e($flash['type'] ?? 'info') ?>" role="status">
                <?= e($flash['message']) ?>
            </div>
        <?php endif; ?>
    <?php
}

function renderAdminFooter(): void
{
    ?>
    </main>
</div>
<script src="../assets/js/admin.js"></script>
</body>
</html>
    <?php
}

/**
 * Сохраняет сообщение и возвращает редирект.
 */
function adminRedirect(string $path, string $message, string $type = 'ok'): never
{
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];

    redirect($path);
}
