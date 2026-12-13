<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/Services/RecaptchaService.php';

$user = currentUser($pdo);
$recaptchaService = new RecaptchaService();
$recaptchaConfig = $recaptchaService->getPublicConfig();
$recaptchaFallbackToken = $recaptchaService->issueFallbackToken();

$userName = '';
$userInitial = '';
$userAvatar = '';
$isEditor = false;
$isAdmin = false;

if ($user !== null) {
    $userName = trim((string) ($user['display_name'] ?? ''));
    $userAvatar = avatarUrl($user);

    if ($userName === '') {
        $userName = (string) $user['username'];
    }

    $userInitial = mb_strtoupper(mb_substr($userName, 0, 1));
    $isEditor = in_array($user['role'], ['editor', 'admin'], true);
    $isAdmin = $user['role'] === 'admin';
}

$isGuest = $user === null;
$guestTracks = [];
$guestPodcasts = [];
$guestArtists = [];

// Публичная витрина нужна только гостю: не тратим запросы для авторизованного пользователя.
if ($isGuest) {
    $guestTracks = $pdo->query(
        "SELECT t.id, t.title, t.uploaded_at,
                COALESCE(NULLIF(TRIM(u.display_name), ''), u.username) AS author_name
         FROM tracks t
         LEFT JOIN users u ON u.id = t.uploader_id
         WHERE t.status = 'published'
         ORDER BY t.uploaded_at DESC, t.id DESC
         LIMIT 10"
    )->fetchAll();

    $guestPodcasts = $pdo->query(
        "SELECT p.id, p.title, COUNT(t.id) AS episode_count
         FROM podcasts p
         LEFT JOIN tracks t ON t.podcast_id = p.id AND t.status = 'published'
         WHERE p.status = 'published'
         GROUP BY p.id, p.title
         ORDER BY p.created_at DESC, p.id DESC
         LIMIT 8"
    )->fetchAll();

    $guestArtists = $pdo->query(
        "SELECT COALESCE(NULLIF(TRIM(u.display_name), ''), u.username) AS artist_name,
                COUNT(t.id) AS track_count,
                MAX(t.id) AS cover_track_id
         FROM users u
         JOIN tracks t ON t.uploader_id = u.id AND t.status = 'published'
         WHERE u.is_active = 1
         GROUP BY u.id, u.display_name, u.username
         ORDER BY track_count DESC, artist_name ASC
         LIMIT 8"
    )->fetchAll();
}

$favoriteCount = 0;

if ($user !== null) {
    $favoriteStmt = $pdo->prepare('SELECT COUNT(*) FROM favorites WHERE user_id = :user_id');
    $favoriteStmt->execute(['user_id' => (int) $user['id']]);
    $favoriteCount = (int) $favoriteStmt->fetchColumn();
}

// Единый базовый URL: HTTPS определяется с учётом обратного прокси.
$baseUrl = appBaseUrl();
$defaultDescription = 'VARO SOUND — музыка и подкасты: поиск треков, коллекция, '
    . 'плейлисты, исполнители и выпуски подкастов.';
$defaultTitle = 'VARO SOUND — музыка и подкасты';
$ogImage = $baseUrl . 'assets/img/og-image.png';

$requestPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$requestPath = '/' . ltrim($requestPath, '/');
$canonicalUrl = rtrim($baseUrl, '/') . ($requestPath === '/' ? '/' : $requestPath);
$pageTitle = $defaultTitle;
$pageDescription = $defaultDescription;
$pageRobots = 'index,follow';

if (strpos($requestPath, '/artist/') === 0) {
    $pageTitle = 'Исполнитель — VARO SOUND';
    $pageDescription = 'Слушай исполнителя, популярные треки, альбомы и похожих артистов на VARO SOUND.';
} elseif (strpos($requestPath, '/album/') === 0) {
    $pageTitle = 'Альбом — VARO SOUND';
    $pageDescription = 'Альбом, треки и исполнители на VARO SOUND.';
} elseif (strpos($requestPath, '/playlist/') === 0 || $requestPath === '/playlists') {
    $pageTitle = 'Плейлист — VARO SOUND';
    $pageDescription = 'Плейлисты и любимые треки в VARO SOUND.';
} elseif ($requestPath === '/collection/tracks') {
    $pageTitle = 'Любимые треки — VARO SOUND';
    $pageDescription = 'Твоя коллекция любимых треков в VARO SOUND.';
} elseif ($requestPath === '/history') {
    $pageTitle = 'История прослушивания — VARO SOUND';
    $pageDescription = 'Недавно прослушанные треки и выпуски в VARO SOUND.';
    $pageRobots = 'noindex,follow';
} elseif (strpos($requestPath, '/search') === 0) {
    $pageTitle = 'Поиск музыки — VARO SOUND';
    $pageDescription = 'Ищи треки, альбомы и исполнителей в Spotify, Яндекс Музыке и VK.';
    $pageRobots = 'noindex,follow';
} elseif (strpos($requestPath, '/user/') === 0) {
    $pageTitle = 'Профиль — VARO SOUND';
    $pageDescription = 'Профиль слушателя VARO SOUND.';
    $pageRobots = 'noindex,follow';
} elseif ($requestPath === '/queue') {
    $pageTitle = 'Очередь — VARO SOUND';
    $pageRobots = 'noindex,nofollow';
} elseif ($requestPath === '/podcasts') {
    $pageTitle = 'Подкасты — VARO SOUND';
    $pageDescription = 'Слушай подкасты и выпуски на VARO SOUND.';
}


/**
 * URL статики с версией по времени изменения файла.
 */
function assetUrl(string $path): string
{
    $absolute = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
    $version = is_file($absolute) ? (string) filemtime($absolute) : '1';

    return $path . '?v=' . rawurlencode($version);
}
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#000000">
    <meta name="color-scheme" content="dark light">
    <base href="<?= e($baseUrl) ?>">
    <meta name="csrf-token" content="<?= e(csrfToken()) ?>">
    <title><?= e($pageTitle) ?></title>
    <meta name="description" content="<?= e($pageDescription) ?>">
    <meta name="robots" content="<?= e($pageRobots) ?>">
    <meta name="author" content="VARO SOUND">
    <meta name="application-name" content="VARO SOUND">
    <meta name="apple-mobile-web-app-title" content="VARO SOUND">
    <meta name="format-detection" content="telephone=no">
    <link rel="canonical" href="<?= e($canonicalUrl) ?>">
    <link rel="icon" href="/assets/images/icon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="<?= e($baseUrl) ?>assets/img/apple-touch-icon.png">
    <link rel="manifest" href="<?= e($baseUrl) ?>manifest.webmanifest">
    <link rel="preload" href="assets/img/cover-default.svg" as="image" fetchpriority="high">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preconnect" href="https://unpkg.com" crossorigin>
    <meta property="og:site_name" content="VARO SOUND">
    <meta property="og:locale" content="ru_RU">
    <meta property="og:title" content="<?= e($pageTitle) ?>">
    <meta property="og:description" content="<?= e($pageDescription) ?>">
    <meta property="og:type" content="website">
    <meta property="og:url" content="<?= e($canonicalUrl) ?>">
    <meta property="og:image" content="<?= e($ogImage) ?>">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="VARO SOUND — музыка и подкасты">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= e($pageTitle) ?>">
    <meta name="twitter:description" content="<?= e($pageDescription) ?>">
    <meta name="twitter:image" content="<?= e($ogImage) ?>">
    <link rel="preload" as="style"
          href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=optional&subset=cyrillic"
          onload="this.onload=null;this.rel='stylesheet'">
    <noscript>
        <link rel="stylesheet"
              href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=optional&subset=cyrillic">
    </noscript>
    <script type="application/ld+json">
    {
      "@context": "https://schema.org",
      "@graph": [
        {
          "@type": "WebSite",
          "name": "VARO SOUND",
          "url": <?= json_encode($baseUrl, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
          "inLanguage": "ru",
          "potentialAction": {
            "@type": "SearchAction",
            "target": <?= json_encode(rtrim($baseUrl, '/') . '/search/{search_term_string}', JSON_UNESCAPED_SLASHES) ?>,
            "query-input": "required name=search_term_string"
          }
        },
        {
          "@type": "WebApplication",
          "name": "VARO SOUND",
          "description": <?= json_encode($defaultDescription, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
          "url": <?= json_encode($baseUrl, JSON_UNESCAPED_SLASHES) ?>,
          "applicationCategory": "MultimediaApplication",
          "operatingSystem": "Any",
          "inLanguage": "ru"
        }
      ]
    }
    </script>
    <script>
        // Тема применяется до первой отрисовки, чтобы не было вспышки.
        (function () {
            try {
                var saved = localStorage.getItem('mediateka_theme') || 'dark';
                var dark = window.matchMedia
                    && window.matchMedia('(prefers-color-scheme: dark)').matches;
                var theme = saved === 'system'
                    ? (dark ? 'dark' : 'light')
                    : (saved === 'light' ? 'light' : 'dark');
                document.documentElement.dataset.theme = theme;
                var themeMeta = document.querySelector('meta[name="theme-color"]');
                if (themeMeta) themeMeta.setAttribute('content', theme === 'light' ? '#f5f5f7' : '#000000');
            } catch (error) {
                document.documentElement.dataset.theme = 'dark';
            }
        })();
    </script>
    <script>
        window.RECAPTCHA_CONFIG = <?= json_encode(
            $recaptchaConfig,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        ) ?>;
    </script>
    <link rel="stylesheet" href="<?= e(assetUrl('assets/css/style.css')) ?>">
<?php if (!$isGuest): ?>
    <link rel="preload" as="style" href="<?= e(assetUrl('assets/css/auth-modal.css')) ?>"
          onload="this.onload=null;this.rel='stylesheet'">
    <link rel="preload" as="style" href="<?= e(assetUrl('assets/css/settings.css')) ?>"
          onload="this.onload=null;this.rel='stylesheet'">
    <noscript>
        <link rel="stylesheet" href="<?= e(assetUrl('assets/css/auth-modal.css')) ?>">
        <link rel="stylesheet" href="<?= e(assetUrl('assets/css/settings.css')) ?>">
    </noscript>
<?php else: ?>
    <link rel="stylesheet" href="<?= e(assetUrl('assets/css/guest.css')) ?>">
<?php endif; ?>
    <link rel="stylesheet" href="<?= e(assetUrl('assets/css/shell.css')) ?>">
    <link rel="preload" as="style" href="<?= e(assetUrl('assets/css/light.css')) ?>"
          onload="this.onload=null;this.rel='stylesheet'">
    <noscript><link rel="stylesheet" href="<?= e(assetUrl('assets/css/light.css')) ?>"></noscript>
</head>
<body<?= $isGuest ? ' class="guest-mode"' : '' ?>>

<h1 class="sr-only">VARO SOUND — музыка и подкасты</h1>

<div class="app-loader" id="appLoader" role="status" aria-live="polite" aria-label="Загрузка VARO SOUND">
    <div class="app-loader-inner">
        <div class="app-loader-logo">VARO <span>SOUND</span></div>
        <div class="app-loader-eq" aria-hidden="true">
            <i></i><i></i><i></i><i></i><i></i>
        </div>
        <p>Загружаем музыку…</p>
    </div>
</div>
<noscript><style>.app-loader{display:none!important}</style></noscript>

<?php require dirname(__DIR__) . '/app/Views/topbar.php'; ?>

<?php if ($isGuest): ?>
    <?php require dirname(__DIR__) . '/app/Views/guest_landing.php'; ?>
<?php endif; ?>

<?php if (!$isGuest): ?>
<div class="app-layout" id="appLayout">
    <!-- ЛЕВАЯ КОЛОНКА: МОЯ МЕДИАТЕКА -->
    <aside class="sidebar" id="appSidebar">
        <header class="library-head">
            <button class="library-head-icon" type="button" id="libraryCollapseBtn"
                    aria-label="Свернуть медиатеку" aria-expanded="true">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none"
                     stroke="currentColor" stroke-width="1.8" stroke-linecap="round">
                    <rect x="3" y="4" width="7" height="16" rx="1"></rect>
                    <rect x="14" y="4" width="7" height="16" rx="1"></rect>
                </svg>
            </button>
            <h2 id="libraryHeading">Моя медиатека</h2>
            <div class="library-head-actions">
                <button class="library-create" type="button" id="libraryCreateBtn"
                        title="Создать плейлист" aria-label="Создать плейлист">＋</button>
            </div>
        </header>

        <div class="library-toolbar">
            <span class="library-search-icon" aria-hidden="true">⌕</span>
            <input type="search" id="librarySearch" aria-label="Поиск в медиатеке" placeholder="Поиск в медиатеке" autocomplete="off">
            <span class="library-sort" id="librarySortLabel" role="button" tabindex="0">Недавно</span>
            <button class="library-sort-icon" type="button" id="librarySortBtn"
                    aria-label="Сортировка и формат библиотеки" aria-expanded="false">☷</button>

            <div class="library-sort-menu hidden" id="librarySortMenu">
                <div class="library-sort-section">Сортировка</div>
                <button type="button" data-library-sort="recent" class="active">Недавние <span>✓</span></button>
                <button type="button" data-library-sort="added">Недавно добавленные <span></span></button>
                <button type="button" data-library-sort="alpha">По алфавиту <span></span></button>
                <button type="button" data-library-sort="author">По автору <span></span></button>
                <div class="library-sort-divider"></div>
                <div class="library-sort-section">Формат библиотеки</div>
                <div class="library-format-row">
                    <button type="button" data-library-format="list" class="active" aria-label="Списком">☰</button>
                    <button type="button" data-library-format="compact" aria-label="Компактно">≣</button>
                    <button type="button" data-library-format="grid" aria-label="Сеткой">▦</button>
                    <button type="button" data-library-format="tiles" aria-label="Плиткой">⣿</button>
                </div>
            </div>
        </div>

        <button class="library-favorite" type="button" data-view="favorites" id="libraryFavoriteBtn">
            <span class="library-favorite-icon">♥</span>
            <span class="library-favorite-copy">
                <strong>Любимые треки</strong>
                <small><span class="library-pin">⌖</span> Плейлист • <?= (int) ($favoriteCount ?? 0) ?> <?= ((int) ($favoriteCount ?? 0) === 1 ? 'трек' : ((int) ($favoriteCount ?? 0) >= 2 && (int) ($favoriteCount ?? 0) <= 4 ? 'трека' : 'треков')) ?></small>
            </span>
        </button>

        <button class="library-favorite library-history" type="button" data-view="history" id="libraryHistoryBtn">
            <span class="library-favorite-icon" aria-hidden="true">◷</span>
            <span class="library-favorite-copy">
                <strong>История</strong>
                <small>Недавно прослушано</small>
            </span>
        </button>

        <div class="library-list" id="sidebarPlaylists" aria-live="polite"></div>
    </aside>

    <button class="sr-only" id="feedbackOpenProfile" type="button">Обратная связь</button>
    <button class="hidden" id="profileSettingsTrigger" data-action="settings" type="button">Настройки</button>

    <!-- ПРАВАЯ ЧАСТЬ -->
    <main class="main-content">
        <!-- ГЛАВНАЯ: ВИТРИНА -->
        <div id="view-home" class="view-container home-view">
            <div class="home-chips" role="tablist" aria-label="Фильтр главной">
                <button class="home-chip active" type="button" role="tab" aria-selected="true" data-home-filter="all">Все</button>
                <button class="home-chip" type="button" role="tab" aria-selected="false" data-home-filter="music">Музыка</button>
                <button class="home-chip" type="button" role="tab" aria-selected="false" data-home-filter="podcasts">Подкасты</button>
            </div>

            <div class="home-quick-row" id="homeQuickTiles"></div>

            <section class="home-editorial">
                <div class="home-editorial-column">
                    <div class="home-section-head">
                        <h2>С чего начать</h2>
                    </div>
                    <div class="home-start-card">
                        <div class="home-start-copy">
                            <h3>1. Начни слушать</h3>
                            <p>Включай любимых исполнителей и открывай для себя новый контент.</p>
                            <button type="button" class="home-primary" data-view="search">Поиск</button>
                        </div>
                        <div class="home-start-art" id="homeStartArt"></div>
                    </div>
                </div>
                <div class="home-editorial-column">
                    <div class="home-section-head">
                        <h2>Начни с этой музыки</h2>
                        <button class="home-show-all" type="button" data-view="search">Показать всё</button>
                    </div>
                    <div class="home-mix-pair" id="homeMixPair">
                        <button class="home-mix-large" type="button" aria-label="Загрузка подборки">
                            <div class="home-mix-art"></div>
                            <span>Подборка</span>
                            <small>Загружаем…</small>
                        </button>
                        <button class="home-mix-large" type="button" aria-label="Загрузка подборки">
                            <div class="home-mix-art"></div>
                            <span>Подборка</span>
                            <small>Загружаем…</small>
                        </button>
                    </div>
                </div>
            </section>

            <section class="home-section home-section--music" data-home-section="music">
                <div class="home-section-head">
                    <h2>Твои лучшие миксы</h2>
                    <button class="home-show-all" type="button" data-view="search">Показать всё</button>
                </div>
                <div class="home-carousel" data-carousel>
                    <button class="home-carousel-arrow home-carousel-arrow--prev" type="button"
                            data-carousel-prev aria-label="Назад">‹</button>
                    <div class="home-carousel-track" id="homeMixesTrack">
                        <p class="home-empty">Загружаем миксы…</p>
                    </div>
                    <button class="home-carousel-arrow home-carousel-arrow--next" type="button"
                            data-carousel-next aria-label="Вперёд">›</button>
                </div>
            </section>

            <section class="home-section home-section--music" data-home-section="music">
                <div class="home-section-head">
                    <h2>Недавние</h2>
                    <span>История прослушивания</span>
                </div>
                <div class="home-recent-grid" id="homeRecentGrid">
                    <p class="home-empty">Загружаем недавние треки…</p>
                </div>
            </section>

            <section class="home-section home-section--music" data-home-section="music">
                <div class="home-section-head">
                    <h2>Рекомендованные исполнители</h2>
                    <button class="home-show-all" type="button" data-view="search">Показать всё</button>
                </div>
                <div class="home-carousel" data-carousel>
                    <button class="home-carousel-arrow home-carousel-arrow--prev" type="button"
                            data-carousel-prev aria-label="Назад">‹</button>
                    <div class="home-carousel-track" id="homeRecommendedTrack">
                        <p class="home-empty">Собираем рекомендации…</p>
                    </div>
                    <button class="home-carousel-arrow home-carousel-arrow--next" type="button"
                            data-carousel-next aria-label="Вперёд">›</button>
                </div>
            </section>

            <section class="home-section home-section--music" data-home-section="music">
                <div class="home-section-head">
                    <h2>Что-то новенькое</h2>
                    <button class="home-show-all" type="button" data-view="search">Показать всё</button>
                </div>
                <div class="home-carousel" data-carousel>
                    <button class="home-carousel-arrow home-carousel-arrow--prev" type="button"
                            data-carousel-prev aria-label="Назад">‹</button>
                    <div class="home-carousel-track" id="homeNewTrack">
                        <p class="home-empty">Загружаем новинки…</p>
                    </div>
                    <button class="home-carousel-arrow home-carousel-arrow--next" type="button"
                            data-carousel-next aria-label="Вперёд">›</button>
                </div>
            </section>

            <section class="home-section home-section--music" data-home-section="music">
                <div class="home-section-head">
                    <h2>Популярные исполнители</h2>
                    <button class="home-show-all" type="button" data-view="search">Показать всё</button>
                </div>
                <div class="home-carousel" data-carousel>
                    <button class="home-carousel-arrow home-carousel-arrow--prev" type="button"
                            data-carousel-prev aria-label="Назад">‹</button>
                    <div class="home-carousel-track" id="homeArtistsTrack">
                        <p class="home-empty">Загружаем исполнителей…</p>
                    </div>
                    <button class="home-carousel-arrow home-carousel-arrow--next" type="button"
                            data-carousel-next aria-label="Вперёд">›</button>
                </div>
            </section>

            <section class="home-section home-section--music" data-home-section="music">
                <div class="home-section-head">
                    <h2>Популярные треки</h2>
                    <button class="home-show-all" type="button" data-view="search">Показать всё</button>
                </div>
                <div class="home-carousel" data-carousel>
                    <button class="home-carousel-arrow home-carousel-arrow--prev" type="button"
                            data-carousel-prev aria-label="Назад">‹</button>
                    <div class="home-carousel-track" id="homeTracksTrack">
                        <p class="home-empty">Загружаем треки…</p>
                    </div>
                    <button class="home-carousel-arrow home-carousel-arrow--next" type="button"
                            data-carousel-next aria-label="Вперёд">›</button>
                </div>
            </section>

            <section class="home-section home-section--music" data-home-section="music">
                <div class="home-section-head">
                    <h2>Популярные альбомы и синглы</h2>
                    <span>Релизы и сборники</span>
                </div>
                <div class="home-carousel" data-carousel>
                    <button class="home-carousel-arrow home-carousel-arrow--prev" type="button"
                            data-carousel-prev aria-label="Назад">‹</button>
                    <div class="home-carousel-track" id="homeAlbumsTrack">
                        <p class="home-empty">Загружаем альбомы…</p>
                    </div>
                    <button class="home-carousel-arrow home-carousel-arrow--next" type="button"
                            data-carousel-next aria-label="Вперёд">›</button>
                </div>
            </section>

            <section class="home-section home-section--radio" data-home-section="music">
                <div class="home-section-head">
                    <h2>Популярное радио и чарты</h2>
                    <span>Радио по артисту</span>
                </div>
                <div class="home-carousel" data-carousel>
                    <button class="home-carousel-arrow home-carousel-arrow--prev" type="button"
                            data-carousel-prev aria-label="Назад">‹</button>
                    <div class="home-carousel-track home-carousel-track--radio" id="homeRadioTrack">
                        <p class="home-empty">Собираем радиостанции…</p>
                    </div>
                    <button class="home-carousel-arrow home-carousel-arrow--next" type="button"
                            data-carousel-next aria-label="Вперёд">›</button>
                </div>
            </section>
        </div>

        <!-- ВКЛАДКА: ПОИСК -->
        <div id="view-search" class="view-container hidden">
            <div class="search-source-inline" id="searchSourceInline" role="tablist"
                 aria-label="Площадка поиска" hidden>
                <span role="presentation" aria-hidden="true">Площадка</span>
                <button type="button" role="tab" aria-selected="true" class="search-source active" data-search-source="all">Все</button>
                <button type="button" role="tab" aria-selected="false" class="search-source" data-search-source="spotify">Spotify</button>
                <button type="button" role="tab" aria-selected="false" class="search-source" data-search-source="yandex">Яндекс</button>
                <button type="button" role="tab" aria-selected="false" class="search-source" data-search-source="vk">VK</button>
                <button type="button" role="tab" aria-selected="false" class="search-source" data-search-source="varo">VARO SOUND</button>
            </div>

            <div class="search-type-filters" id="searchTypeFilters" role="tablist" aria-label="Тип результата">
                <button class="search-type-chip active" type="button" role="tab" aria-selected="true" data-search-type="all">Все</button>
                <button class="search-type-chip" type="button" role="tab" aria-selected="false" data-search-type="tracks">Треки</button>
                <button class="search-type-chip" type="button" role="tab" aria-selected="false" data-search-type="artists">Исполнители</button>
                <button class="search-type-chip" type="button" role="tab" aria-selected="false" data-search-type="albums">Альбомы</button>
                <button class="search-type-chip" type="button" role="tab" aria-selected="false" data-search-type="playlists">Плейлисты</button>
            </div>

            <div id="yandexSearchPane">
                <div id="yandexSearchHint" class="empty-state">
                    Начните вводить название — ищем в Spotify, Яндекс Музыке и VK.
                </div>
                <div id="yandexSearchResults"></div>
                <div id="yandexDetail" class="hidden"></div>
                <div id="yandexSearchError" class="form-error"></div>
            </div>
        </div>

        <!-- ДИНАМИЧЕСКАЯ СТРАНИЦА: АРТИСТ / АЛЬБОМ / ПРОФИЛЬ -->
        <div id="view-detail" class="view-container hidden"></div>

        <!-- ВКЛАДКА: МОЯ ВОЛНА -->
        <div id="view-wave" class="view-container hidden">
            <canvas id="myWaveVisualizer" class="wave-canvas" aria-hidden="true"></canvas>

            <div class="wave-vis-controls" id="waveVisControls">
                <button class="vis-btn active" data-vis="pulse" type="button">Pulse</button>
                <button class="vis-btn" data-vis="spectrum" type="button">Spectrum</button>
                <button class="vis-btn" data-vis="ghost" type="button">Ghost</button>
                <button class="vis-btn" data-vis="grid" type="button">Grid</button>
                <button class="vis-btn" data-vis="chaos" type="button">Chaos</button>
            </div>

            <div class="wave-center-ui">
                <h2 class="huge-wave-title">Моя волна</h2>

                <button class="wave-track-chip hidden" id="waveTrackReset" type="button"
                        aria-label="Вернуться к общей персональной волне"
                        title="Вернуться к общей персональной волне">
                    <span class="wave-track-chip-text">
                        По треку «<span id="waveTrackName"></span>»
                    </span>
                    <span class="wave-track-chip-close" aria-hidden="true">×</span>
                </button>

                <img src="assets/img/cover-default.svg" alt="" class="wave-cover" id="waveCover"
                     loading="lazy" decoding="async">

                <div class="wave-player-row">
                    <div class="volume-control-wrapper">
                        <div class="volume-popup-container">
                            <div class="volume-track"></div>
                            <div class="volume-fill" id="waveVolFill"></div>
                            <input type="range" class="vertical-slider" id="waveVolSlider" aria-label="Громкость"
                                   min="0" max="100" value="100">
                        </div>
                        <button class="circle-btn" id="waveVolIconBtn" type="button" aria-label="Громкость">
                            <svg id="icon-vol-on" viewBox="0 0 24 24" width="22" height="22"
                                 stroke="currentColor" stroke-width="2" fill="none"
                                 stroke-linecap="round" stroke-linejoin="round">
                                <polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon>
                                <path d="M15.54 8.46a5 5 0 0 1 0 7.07"></path>
                            </svg>
                            <svg id="icon-vol-off" viewBox="0 0 24 24" width="22" height="22"
                                 stroke="currentColor" stroke-width="2" fill="none"
                                 stroke-linecap="round" stroke-linejoin="round"
                                 style="display:none;">
                                <polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon>
                                <line x1="23" y1="9" x2="17" y2="15"></line>
                                <line x1="17" y1="9" x2="23" y2="15"></line>
                            </svg>
                        </button>
                    </div>

                    <button class="circle-btn" id="waveDislikeBtn" type="button"
                            aria-label="Не нравится" title="Не нравится">
                        <svg viewBox="0 0 24 24" width="22" height="22"
                             stroke="currentColor" stroke-width="2" fill="none"
                             stroke-linecap="round" stroke-linejoin="round">
                            <path d="M10 15v4a3 3 0 0 0 3 3l4-9V2H5.72a2 2 0 0 0-2 1.7l-1.38 9a2 2 0 0 0 2 2.3zm7-13h2.67A2.31 2.31 0 0 1 22 4v7a2.31 2.31 0 0 1-2.33 2H17"></path>
                        </svg>
                    </button>

                    <div class="wave-progress-pill" id="waveProgressPill">
                        <div class="pill-fill" id="pillFill"></div>
                        <div class="pill-text">
                            <span id="waveArtistText">Исполнитель</span> —
                            <span id="waveTitleText">Трек</span>
                        </div>
                        <input type="range" class="pill-seek-input" id="waveSeek" aria-label="Перемотка трека"
                               min="0" max="100" value="0">
                    </div>

                    <button class="circle-btn wave-fav-btn" id="waveFavBtn" type="button"
                            aria-label="Добавить в коллекцию"
                            title="В коллекцию" data-i18n-title="player.favorite">
                        <svg class="heart-icon heart-empty" viewBox="0 0 24 24" width="22"
                             height="22" stroke="currentColor" stroke-width="2" fill="none">
                            <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"></path>
                        </svg>
                        <svg class="heart-icon heart-filled" viewBox="0 0 24 24" width="22"
                             height="22" stroke="currentColor" stroke-width="2"
                             fill="currentColor" style="display:none;">
                            <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"></path>
                        </svg>
                    </button>

                    <button class="circle-btn" id="waveAddBtn" type="button"
                            aria-label="Добавить в плейлист"
                            title="В плейлист" data-i18n-title="player.add">＋</button>
                </div>

                <div class="wave-main-controls">
                    <button class="ctrl-icon wave-mode-btn" id="waveShuffle" type="button"
                            aria-label="Перемешать" aria-pressed="false"
                            title="Перемешать" data-i18n-title="player.shuffle">
                        <svg viewBox="0 0 24 24" width="22" height="22" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round">
                            <polyline points="16 3 21 3 21 8"></polyline>
                            <line x1="4" y1="20" x2="21" y2="3"></line>
                            <polyline points="21 16 21 21 16 21"></polyline>
                            <line x1="15" y1="15" x2="21" y2="21"></line>
                            <line x1="4" y1="4" x2="9" y2="9"></line>
                        </svg>
                    </button>
                    <button class="ctrl-icon" id="wavePrev" type="button" aria-label="Предыдущий трек" title="Предыдущий трек" data-i18n-title="player.prev">
                        <svg viewBox="0 0 24 24" width="28" height="28" fill="currentColor"><path d="M6 6h2v12H6zm3.5 6l8.5 6V6z"/></svg>
                    </button>
                    <button class="ctrl-play" id="wavePlay" type="button" aria-label="Играть или пауза" title="Играть / пауза" data-i18n-title="player.playPause">
                        <svg id="icon-play" viewBox="0 0 24 24" width="32" height="32" fill="currentColor"><path d="M8 5v14l11-7z"/></svg>
                        <svg id="icon-pause" viewBox="0 0 24 24" width="32" height="32" fill="currentColor" style="display: none;"><path d="M6 19h4V5H6v14zm8-14v14h4V5h-4z"/></svg>
                    </button>
                    <button class="ctrl-icon" id="waveNext" type="button" aria-label="Следующий трек" title="Следующий трек" data-i18n-title="player.next">
                        <svg viewBox="0 0 24 24" width="28" height="28" fill="currentColor"><path d="M6 18l8.5-6L6 6v12zM16 6v12h2V6h-2z"/></svg>
                    </button>
                    <button class="ctrl-icon wave-mode-btn" id="waveRepeat" type="button"
                            aria-label="Повтор" aria-pressed="false"
                            title="Повтор" data-i18n-title="player.repeat">
                        <svg viewBox="0 0 24 24" width="22" height="22" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round">
                            <polyline points="17 1 21 5 17 9"></polyline>
                            <path d="M3 11V9a4 4 0 0 1 4-4h14"></path>
                            <polyline points="7 23 3 19 7 15"></polyline>
                            <path d="M21 13v2a4 4 0 0 1-4 4H3"></path>
                        </svg>
                    </button>
                </div>
            </div>
        </div>

        <!-- ВКЛАДКА: ПОДКАСТЫ -->
        <div id="view-podcasts" class="view-container home-view podcast-view hidden">
            <div class="home-chips" role="tablist" aria-label="Фильтр подкастов">
                <button class="home-chip active" type="button" role="tab" aria-selected="true" data-podcast-filter="all">Все</button>
                <button class="home-chip" type="button" role="tab" aria-selected="false" data-podcast-filter="music">Музыка</button>
                <button class="home-chip" type="button" role="tab" aria-selected="false" data-podcast-filter="podcasts">Подкасты</button>
            </div>

            <div id="yandexPodcastsPane" class="podcast-home-sections">
                <section class="home-section" data-podcast-section="popular">
                    <div class="home-section-head">
                        <h2>Популярные подкасты</h2>
                        <span>Яндекс Музыка</span>
                    </div>
                    <div class="home-carousel" data-carousel>
                        <button class="home-carousel-arrow home-carousel-arrow--prev" type="button"
                                data-carousel-prev aria-label="Назад">‹</button>
                        <div id="yandexPodcastsGrid" class="home-carousel-track podcasts-carousel-track">
                            <p class="home-empty">Загружаем подкасты…</p>
                        </div>
                        <button class="home-carousel-arrow home-carousel-arrow--next" type="button"
                                data-carousel-next aria-label="Вперёд">›</button>
                    </div>
                </section>

                <section class="home-section" data-podcast-section="new">
                    <div class="home-section-head">
                        <h2>Новые выпуски</h2>
                        <span>Свежие эпизоды</span>
                    </div>
                    <div class="home-carousel" data-carousel>
                        <button class="home-carousel-arrow home-carousel-arrow--prev" type="button"
                                data-carousel-prev aria-label="Назад">‹</button>
                        <div id="podcastNewTrack" class="home-carousel-track podcasts-carousel-track">
                            <p class="home-empty">Загружаем выпуски…</p>
                        </div>
                        <button class="home-carousel-arrow home-carousel-arrow--next" type="button"
                                data-carousel-next aria-label="Вперёд">›</button>
                    </div>
                </section>

                <section class="home-section" data-podcast-section="spotify">
                    <div class="home-section-head">
                        <h2>Подкасты Spotify</h2>
                        <span>Spotify</span>
                    </div>
                    <div class="home-carousel" data-carousel>
                        <button class="home-carousel-arrow home-carousel-arrow--prev" type="button"
                                data-carousel-prev aria-label="Назад">‹</button>
                        <div id="podcastSpotifyTrack" class="home-carousel-track podcasts-carousel-track">
                            <p class="home-empty">Загружаем Spotify…</p>
                        </div>
                        <button class="home-carousel-arrow home-carousel-arrow--next" type="button"
                                data-carousel-next aria-label="Вперёд">›</button>
                    </div>
                </section>

                <section class="home-section" data-podcast-section="sources">
                    <div class="home-section-head">
                        <h2>Подкасты Яндекс Музыки и VK</h2>
                        <span>Яндекс · VK</span>
                    </div>
                    <div class="home-carousel" data-carousel>
                        <button class="home-carousel-arrow home-carousel-arrow--prev" type="button"
                                data-carousel-prev aria-label="Назад">‹</button>
                        <div id="podcastSourcesTrack" class="home-carousel-track podcasts-carousel-track">
                            <p class="home-empty">Загружаем подкасты…</p>
                        </div>
                        <button class="home-carousel-arrow home-carousel-arrow--next" type="button"
                                data-carousel-next aria-label="Вперёд">›</button>
                    </div>
                </section>

                <div id="yandexPodcastError" class="form-error"></div>
            </div>

            <section id="podcastDetail" class="hidden">
                <div class="playlist-detail-head">
                    <button class="btn btn-secondary" id="podcastBack" type="button">
                        ← К подкастам
                    </button>
                    <img src="assets/img/cover-default.svg" alt="" class="podcast-detail-cover" id="podcastDetailCover"
                         loading="lazy" decoding="async">
                    <div>
                        <h2 id="podcastDetailTitle">Подкаст</h2>
                        <p id="podcastDetailMeta" class="page-subtitle"></p>
                    </div>
                    <div class="playlist-detail-actions">
                        <button class="btn" id="podcastPlayAll" type="button">
                            Слушать все
                        </button>
                    </div>
                </div>
                <p id="podcastDetailDescription" class="podcast-description"></p>
                <div id="podcastEpisodesList" class="track-list-view"></div>
            </section>
        </div>

        <!-- ВКЛАДКА: КОЛЛЕКЦИЯ -->
        <div id="view-favorites" class="view-container hidden">
            <div class="detail-hero collection-hero">
                <div class="collection-cover">♥</div>
                <div class="detail-meta">
                    <span class="detail-kicker">Плейлист</span>
                    <h2 class="detail-title">Любимые треки</h2>
                    <span class="detail-subtitle">Сохранённые треки и выпуски · VARO SOUND</span>
                </div>
            </div>
            <div id="favoritesList" class="track-list-view"></div>
            <div id="favoritesEmpty" class="empty-state hidden">
                Пока пусто. Нажмите ♥ на треке, чтобы добавить его в коллекцию.
            </div>
        </div>

        <!-- ВКЛАДКА: ИСТОРИЯ ПРОСЛУШИВАНИЯ -->
        <div id="view-history" class="view-container hidden">
            <div class="history-head">
                <div>
                    <span class="detail-kicker">Моя медиатека</span>
                    <h2 class="page-title">История прослушивания</h2>
                    <p class="page-subtitle">Треки и выпуски, которые вы слушали недавно.</p>
                </div>
                <button class="btn btn-secondary" id="historyClear" type="button">Очистить историю</button>
            </div>
            <div id="historyList" class="history-list"></div>
            <div id="historyEmpty" class="empty-state hidden">История пока пуста. Запустите любой трек.</div>
            <button class="btn btn-secondary history-more hidden" id="historyMore" type="button">Показать ещё</button>
        </div>

    </main>

    <aside class="now-playing-panel" id="nowPlayingPanel" aria-label="Сейчас играет">
        <div class="now-playing-head">
            <strong>Сейчас играет</strong>
            <button type="button" class="now-playing-expand" id="nowPanelExpand" aria-label="Полноэкранный режим">⤢</button>
        </div>
        <div class="now-playing-context" id="nowPanelContext">VARO SOUND</div>
        <img class="now-playing-cover" id="nowPanelCover" src="assets/img/cover-default.svg"
             alt="Обложка текущего трека" loading="lazy" decoding="async">
        <div class="now-playing-info">
            <h2 id="nowPanelTitle">Ничего не играет</h2>
            <p id="nowPanelArtist">Выберите трек</p>
            <div class="now-playing-actions">
                <button type="button" class="now-playing-add" id="nowPanelAdd" aria-label="Добавить в плейлист">＋</button>
                <button type="button" class="now-playing-add" id="nowPanelDownload" aria-label="Скачать трек">↓</button>
                <button type="button" class="now-playing-add" id="nowPanelFav" aria-label="Добавить в коллекцию">♡</button>
            </div>
        </div>
        <div class="now-playing-about">
            <h2 class="now-playing-about-title">Об исполнителе</h2>
            <p id="nowPanelAbout">Информация появится при воспроизведении.</p>
        </div>
    </aside>
</div>

<!-- НИЖНИЙ ПЛЕЕР -->
<div class="bottom-player hidden" id="bottomPlayer">
    <div class="bp-left">
        <img src="assets/img/cover-default.svg" alt="" class="bp-cover" id="bpCover"
             loading="lazy" decoding="async">
        <div class="bp-info">
            <div class="bp-title" id="bpTitle">Трек</div>
            <div class="bp-artist" id="bpArtist">Исполнитель</div>
        </div>
        <button class="bp-btn bp-small-btn" id="bpAddBtn" type="button"
                aria-label="Добавить в плейлист" title="В плейлист" data-i18n-title="player.add">＋</button>
        <button class="bp-btn bp-small-btn" id="bpDownload" type="button"
                aria-label="Скачать текущий трек" title="Скачать">↓</button>
        <button class="bp-btn bp-small-btn" id="bpFav" type="button"
                aria-label="Добавить в коллекцию" title="В коллекцию" data-i18n-title="player.favorite">♥</button>
    </div>

    <div class="bp-center">
        <div class="bp-controls">
            <button class="bp-btn bp-small-btn" id="bpShuffle" type="button"
                    aria-label="Перемешать" aria-pressed="false"
                    title="Перемешать" data-i18n-title="player.shuffle">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round">
                    <polyline points="16 3 21 3 21 8"></polyline>
                    <line x1="4" y1="20" x2="21" y2="3"></line>
                    <polyline points="21 16 21 21 16 21"></polyline>
                    <line x1="15" y1="15" x2="21" y2="21"></line>
                    <line x1="4" y1="4" x2="9" y2="9"></line>
                </svg>
            </button>
            <button class="bp-btn" id="bpPrev" type="button" aria-label="Предыдущий трек" title="Предыдущий трек" data-i18n-title="player.prev">
                <svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor"><path d="M6 6h2v12H6zm3.5 6l8.5 6V6z"/></svg>
            </button>
            <button class="bp-play-btn" id="bpPlay" type="button" aria-label="Играть или пауза" title="Играть / пауза" data-i18n-title="player.playPause">
                <svg id="bp-icon-play" viewBox="0 0 24 24" width="22" height="22" fill="currentColor"><path d="M8 5v14l11-7z"/></svg>
                <svg id="bp-icon-pause" viewBox="0 0 24 24" width="22" height="22" fill="currentColor" style="display: none;"><path d="M6 19h4V5H6v14zm8-14v14h4V5h-4z"/></svg>
            </button>
            <button class="bp-btn" id="bpNext" type="button" aria-label="Следующий трек" title="Следующий трек" data-i18n-title="player.next">
                <svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor"><path d="M6 18l8.5-6L6 6v12zM16 6v12h2V6h-2z"/></svg>
            </button>
            <button class="bp-btn bp-small-btn" id="bpRepeat" type="button"
                    aria-label="Повтор" aria-pressed="false"
                    title="Повтор" data-i18n-title="player.repeat">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round">
                    <polyline points="17 1 21 5 17 9"></polyline>
                    <path d="M3 11V9a4 4 0 0 1 4-4h14"></path>
                    <polyline points="7 23 3 19 7 15"></polyline>
                    <path d="M21 13v2a4 4 0 0 1-4 4H3"></path>
                </svg>
            </button>
        </div>

        <div class="bp-progress-row">
            <span id="bpTimeCur">0:00</span>
            <div class="bp-waveform-container" id="waveform"></div>
            <input type="range" id="bpSeekFallback" class="bp-seek-fallback hidden"
                   min="0" max="1000" value="0" aria-label="Перемотка">
            <span id="bpTimeTot">0:00</span>
        </div>
    </div>

    <div class="bp-right">
        <button class="bp-btn bp-small-btn" id="bpQueue" type="button"
                aria-label="Очередь воспроизведения" title="Очередь">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round">
                <path d="M4 6h11M4 12h11M4 18h7"></path>
                <path d="M19 7v9a2 2 0 1 1-2-2"></path>
            </svg>
        </button>
        <button class="bp-expand" id="bpExpand" type="button"
                aria-label="Развернуть плеер" title="Развернуть плеер">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round"
                 stroke-linejoin="round" aria-hidden="true">
                <path d="M8 3H5a2 2 0 0 0-2 2v3M16 3h3a2 2 0 0 1 2 2v3M8 21H5a2 2 0 0 1-2-2v-3M16 21h3a2 2 0 0 0 2-2v-3"></path>
            </svg>
        </button>
        <div class="bp-volume">
            <span class="vol-icon" id="bpVolIcon">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none"
                     stroke="currentColor" stroke-width="2">
                    <polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon>
                    <path d="M15.54 8.46a5 5 0 0 1 0 7.07"></path>
                </svg>
            </span>
            <input type="range" id="bpVolume" aria-label="Громкость" min="0" max="100" value="100">
        </div>
    </div>
</div>

<!-- Очередь воспроизведения -->
<div class="queue-popover hidden" id="queuePopover" role="dialog"
     aria-label="Очередь воспроизведения">
    <div class="queue-popover-head">
        <h3>Очередь</h3>
        <button type="button" id="queueClose" aria-label="Закрыть">×</button>
    </div>
    <ol class="queue-list" id="queueList"></ol>
</div>

<audio id="audioPlayer" preload="auto" crossorigin="anonymous"></audio>

<div class="app-toast hidden" id="appToast" role="status" aria-live="polite"></div>

<!-- МОДАЛЬНОЕ ОКНО: ВЫБОР ПЛЕЙЛИСТА -->
<div class="modal-overlay hidden" id="playlistPickOverlay">
    <div class="modal-card">
        <div class="modal-head">
            <h3 style="color: #fd70d7;">Добавить в плейлист</h3>
            <button class="modal-close" id="playlistPickClose" type="button" aria-label="Закрыть">×</button>
        </div>
        <p class="modal-track-title" id="playlistPickTrack"></p>
        <div id="playlistPickList" class="playlist-pick-list"></div>
        <div id="playlistPickError" class="form-error"></div>
        <button class="btn btn-secondary" id="playlistPickCreate" type="button">
            Создать новый плейлист
        </button>
    </div>
</div>

<div class="modal-overlay hidden" id="playlistEditOverlay">
    <div class="modal-card playlist-edit-modal">
        <div class="modal-head">
            <h3 id="playlistEditTitle" style="color: #fd70d7;">Создать плейлист</h3>
            <button class="modal-close" id="playlistEditClose" type="button" aria-label="Закрыть">×</button>
        </div>
        <form id="playlistEditForm">
            <div class="playlist-cover-editor">
                <label class="playlist-cover-preview" for="playlistCoverInput">
                    <img id="playlistCoverPreview" src="assets/img/cover-default.svg" alt="Обложка плейлиста">
                    <span>Изменить обложку</span>
                </label>
                <input id="playlistCoverInput" type="file" accept="image/jpeg,image/png,image/webp" hidden>
                <p class="playlist-cover-hint">JPG, PNG или WEBP до 3 МБ</p>
            </div>
            <label class="playlist-field">
                <span>Название *</span>
                <input id="playlistEditName" type="text" maxlength="100" required
                       placeholder="Название плейлиста" autocomplete="off">
            </label>
            <label class="playlist-field">
                <span>Описание</span>
                <textarea id="playlistEditDescription" maxlength="500" rows="3"
                          placeholder="Описание (необязательно)"></textarea>
            </label>
            <label class="checkbox-label playlist-public-label">
                <input id="playlistEditPublic" type="checkbox">
                Публичный плейлист
            </label>
            <div id="playlistEditError" class="form-error"></div>
            <div class="playlist-edit-actions">
                <button class="btn btn-danger hidden" id="playlistEditDelete" type="button">Удалить</button>
                <button class="btn" id="playlistEditSubmit" type="submit">Создать</button>
                <button class="btn btn-secondary" id="playlistEditCancel" type="button">Отмена</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-overlay hidden" id="studioEditOverlay">
    <div class="modal-card profile-edit-modal">
        <div class="modal-head">
            <h3>Студия исполнителя</h3>
            <button class="modal-close" id="studioEditClose" type="button" aria-label="Закрыть">×</button>
        </div>
        <form id="studioEditForm">
            <div class="profile-banner-editor">
                <label class="profile-banner-preview" for="studioBannerInput">
                    <img id="studioBannerPreview" src="assets/img/cover-default.svg" alt="Баннер студии">
                    <span>Изменить баннер</span>
                </label>
                <input id="studioBannerInput" type="file" accept="image/jpeg,image/png,image/webp" hidden>
            </div>
            <div class="profile-avatar-editor">
                <label class="profile-avatar-preview" for="studioAvatarInput">
                    <img id="studioAvatarPreview" src="assets/img/cover-default.svg" alt="Аватар студии">
                    <span>Изменить фото</span>
                </label>
                <input id="studioAvatarInput" type="file" accept="image/jpeg,image/png,image/webp" hidden>
            </div>
            <label class="playlist-field">
                <span>Название студии *</span>
                <input id="studioEditName" type="text" maxlength="150" required placeholder="Название студии">
            </label>
            <label class="playlist-field">
                <span>Описание</span>
                <textarea id="studioEditBio" maxlength="500" rows="3" placeholder="Расскажите о творчестве"></textarea>
            </label>
            <div id="studioEditError" class="form-error"></div>
            <div class="playlist-edit-actions">
                <button class="btn" id="studioEditSubmit" type="submit">Создать</button>
                <button class="btn btn-secondary" id="studioEditCancel" type="button">Отмена</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-overlay hidden" id="studioUploadOverlay">
    <div class="modal-card profile-edit-modal">
        <div class="modal-head">
            <h3>Выложить материал</h3>
            <button class="modal-close" id="studioUploadClose" type="button" aria-label="Закрыть">×</button>
        </div>
        <form id="studioUploadForm">
            <div class="profile-avatar-editor">
                <label class="profile-avatar-preview" for="studioCoverInput">
                    <img id="studioCoverPreview" src="assets/img/cover-default.svg" alt="Обложка трека">
                    <span>Обложка</span>
                </label>
                <input id="studioCoverInput" type="file" accept="image/jpeg,image/png,image/webp" hidden>
            </div>
            <div class="profile-banner-editor hidden" id="studioUploadBannerWrap">
                <label class="profile-banner-preview" for="studioUploadBannerInput">
                    <img id="studioUploadBannerPreview" src="assets/img/cover-default.svg" alt="Баннер">
                    <span>Баннер</span>
                </label>
                <input id="studioUploadBannerInput" type="file" accept="image/jpeg,image/png,image/webp" hidden>
            </div>
            <label class="playlist-field">
                <span>Название *</span>
                <input id="studioTrackTitle" type="text" maxlength="200" required>
            </label>
            <label class="playlist-field" id="studioArtistField">
                <span>Исполнитель *</span>
                <input id="studioTrackArtist" type="text" maxlength="200">
            </label>
            <label class="playlist-field" id="studioAudioField">
                <span>Аудиофайл *</span>
                <input id="studioTrackAudio" type="file" accept="audio/*">
            </label>
            <label class="playlist-field" id="studioLyricsField">
                <span>Полный текст песни *</span>
                <textarea id="studioTrackLyrics" maxlength="50000" rows="8"
                          placeholder="Вставьте полный текст песни"></textarea>
            </label>
            <label class="playlist-field">
                <span>Описание</span>
                <textarea id="studioTrackDescription" maxlength="5000" rows="3"
                          placeholder="Расскажите о материале"></textarea>
            </label>
            <div id="studioUploadError" class="form-error"></div>
            <div class="playlist-edit-actions">
                <button class="btn" id="studioUploadSubmit" type="submit">Выложить</button>
                <button class="btn btn-secondary" id="studioUploadCancel" type="button">Отмена</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-overlay hidden" id="studioSubmissionOverlay">
    <div class="modal-card profile-edit-modal">
        <div class="modal-head">
            <h3>Редактировать материал</h3>
            <button class="modal-close" id="studioSubmissionClose" type="button" aria-label="Закрыть">×</button>
        </div>
        <form id="studioSubmissionForm">
            <input id="studioSubmissionId" type="hidden">
            <input id="studioSubmissionKind" type="hidden">
            <div class="profile-avatar-editor">
                <label class="profile-avatar-preview" for="studioSubmissionCoverInput">
                    <img id="studioSubmissionCoverPreview" src="assets/img/cover-default.svg" alt="Обложка">
                    <span>Обложка</span>
                </label>
                <input id="studioSubmissionCoverInput" type="file" accept="image/jpeg,image/png,image/webp" hidden>
            </div>
            <div class="profile-banner-editor hidden" id="studioSubmissionBannerWrap">
                <label class="profile-banner-preview" for="studioSubmissionBannerInput">
                    <img id="studioSubmissionBannerPreview" src="assets/img/cover-default.svg" alt="Баннер">
                    <span>Баннер</span>
                </label>
                <input id="studioSubmissionBannerInput" type="file" accept="image/jpeg,image/png,image/webp" hidden>
            </div>
            <label class="playlist-field">
                <span>Название *</span>
                <input id="studioSubmissionTitle" type="text" maxlength="200" required>
            </label>
            <label class="playlist-field" id="studioSubmissionArtistField">
                <span>Исполнитель *</span>
                <input id="studioSubmissionArtist" type="text" maxlength="200">
            </label>
            <label class="playlist-field">
                <span>Описание</span>
                <textarea id="studioSubmissionDescription" maxlength="5000" rows="3"></textarea>
            </label>
            <label class="playlist-field" id="studioSubmissionLyricsField">
                <span>Текст песни</span>
                <textarea id="studioSubmissionLyrics" maxlength="50000" rows="7"></textarea>
            </label>
            <div id="studioSubmissionError" class="form-error"></div>
            <div class="playlist-edit-actions">
                <button class="btn" id="studioSubmissionSubmit" type="submit">Сохранить</button>
                <button class="btn btn-secondary" id="studioSubmissionCancel" type="button">Отмена</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-overlay hidden" id="studioCollectionOverlay">
    <div class="modal-card profile-edit-modal">
        <div class="modal-head">
            <h3>Редактировать альбом / плейлист</h3>
            <button class="modal-close" id="studioCollectionClose" type="button" aria-label="Закрыть">×</button>
        </div>
        <form id="studioCollectionForm">
            <div class="profile-avatar-editor">
                <label class="profile-avatar-preview" for="studioCollectionCoverInput">
                    <img id="studioCollectionCoverPreview" src="assets/img/cover-default.svg" alt="Обложка">
                    <span>Обложка</span>
                </label>
                <input id="studioCollectionCoverInput" type="file" accept="image/jpeg,image/png,image/webp" hidden>
            </div>
            <div class="profile-banner-editor">
                <label class="profile-banner-preview" for="studioCollectionBannerInput">
                    <img id="studioCollectionBannerPreview" src="assets/img/cover-default.svg" alt="Баннер">
                    <span>Баннер</span>
                </label>
                <input id="studioCollectionBannerInput" type="file" accept="image/jpeg,image/png,image/webp" hidden>
            </div>
            <label class="playlist-field">
                <span>Название *</span>
                <input id="studioCollectionTitle" type="text" maxlength="200" required>
            </label>
            <label class="playlist-field">
                <span>Описание</span>
                <textarea id="studioCollectionDescription" maxlength="5000" rows="3"></textarea>
            </label>
            <div id="studioCollectionError" class="form-error"></div>
            <div class="playlist-edit-actions">
                <button class="btn" id="studioCollectionSubmit" type="submit">Сохранить</button>
                <button class="btn btn-secondary" id="studioCollectionCancel" type="button">Отмена</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-overlay hidden" id="studioAddTrackOverlay">
    <div class="modal-card profile-edit-modal">
        <div class="modal-head">
            <h3>Добавить музыку</h3>
            <button class="modal-close" id="studioAddTrackClose" type="button" aria-label="Закрыть">×</button>
        </div>
        <div id="studioAddTrackError" class="form-error"></div>
        <div id="studioAddTrackList" class="studio-add-track-list"></div>
    </div>
</div>

<div class="modal-overlay hidden" id="studioPendingOverlay">
    <div class="modal-card history-clear-modal">
        <div class="modal-head"><h3>Материал отправлен</h3></div>
        <p class="history-clear-text">Ваш материал на проверке. Это занимает не более 30 минут.</p>
        <div class="playlist-edit-actions">
            <button class="btn" id="studioPendingOk" type="button">Хорошо</button>
        </div>
    </div>
</div>

<div class="modal-overlay hidden" id="profileEditOverlay">
    <div class="modal-card profile-edit-modal">
        <div class="modal-head">
            <h3>Редактировать профиль</h3>
            <button class="modal-close" id="profileEditClose" type="button" aria-label="Закрыть">×</button>
        </div>
        <form id="profileEditForm">
            <div class="profile-banner-editor">
                <label class="profile-banner-preview" for="profileBannerInput">
                    <img id="profileBannerPreview" src="assets/img/cover-default.svg" alt="Баннер профиля">
                    <span>Изменить баннер</span>
                </label>
                <input id="profileBannerInput" type="file" accept="image/jpeg,image/png,image/webp" hidden>
            </div>
            <div class="profile-avatar-editor">
                <label class="profile-avatar-preview" for="profileAvatarInput">
                    <img id="profileAvatarPreview" src="assets/img/cover-default.svg" alt="Фото профиля">
                    <span>Изменить фото</span>
                </label>
                <input id="profileAvatarInput" type="file" accept="image/jpeg,image/png,image/webp" hidden>
            </div>
            <label class="playlist-field">
                <span>Имя</span>
                <input id="profileEditName" type="text" maxlength="100" required placeholder="Ваше имя">
            </label>
            <label class="playlist-field">
                <span>Описание</span>
                <textarea id="profileEditBio" maxlength="500" rows="3" placeholder="Расскажите о себе"></textarea>
            </label>
            <div id="profileEditError" class="form-error"></div>
            <div class="playlist-edit-actions">
                <button class="btn" id="profileEditSubmit" type="submit">Сохранить</button>
                <button class="btn btn-secondary" id="profileEditCancel" type="button">Отмена</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-overlay hidden" id="playlistDeleteOverlay">
    <div class="modal-card history-clear-modal">
        <div class="modal-head">
            <h3>Удалить плейлист?</h3>
            <button class="modal-close" id="playlistDeleteClose" type="button" aria-label="Закрыть">×</button>
        </div>
        <p class="history-clear-text" id="playlistDeleteText">Вы уверены, что хотите удалить плейлист?</p>
        <div id="playlistDeleteError" class="form-error"></div>
        <div class="playlist-edit-actions">
            <button class="btn btn-danger" id="playlistDeleteConfirm" type="button">Удалить</button>
            <button class="btn btn-secondary" id="playlistDeleteCancel" type="button">Отмена</button>
        </div>
    </div>
</div>

<div class="modal-overlay hidden" id="historyClearOverlay">
    <div class="modal-card history-clear-modal">
        <div class="modal-head">
            <h3>Очистить историю?</h3>
            <button class="modal-close" id="historyClearClose" type="button" aria-label="Закрыть">×</button>
        </div>
        <p class="history-clear-text">Вы точно хотите очистить историю прослушивания? Это действие нельзя отменить.</p>
        <div id="historyClearError" class="form-error"></div>
        <div class="playlist-edit-actions">
            <button class="btn btn-danger" id="historyClearConfirm" type="button">Очистить</button>
            <button class="btn btn-secondary" id="historyClearCancel" type="button">Отмена</button>
        </div>
    </div>
</div>

<!-- ==================== МОДАЛЬНОЕ ОКНО АВТОРИЗАЦИИ ==================== -->
<div class="auth-overlay" id="authOverlay">
    <div class="auth-modal">
        <button class="auth-close" id="authCloseBtn">&times;</button>

        <h2 class="auth-title">VARO SOUND</h2>
        <p class="auth-subtitle" id="authSubtitle">
            Войдите, чтобы слушать музыку и создавать плейлисты
        </p>

        <div class="auth-tabs">
            <button class="auth-tab active" data-tab="register">Регистрация</button>
            <button class="auth-tab" data-tab="login">Вход</button>
        </div>

        <div class="auth-panel active" id="panel-register">
            <form id="regForm">
                <div class="auth-field">
                    <label>Никнейм</label>
                    <input type="text" id="regUsername" placeholder="Придумайте ник"
                           autocomplete="username">
                    <div class="auth-error" id="errUsername"></div>
                </div>
                <div class="auth-field">
                    <label>Почта</label>
                    <input type="email" id="regEmail" placeholder="user@example.com"
                           autocomplete="email">
                    <div class="auth-error" id="errEmail"></div>
                </div>
                <div class="auth-field">
                    <label>Телефон</label>
                    <input type="tel" id="regPhone" placeholder="+7 (999) 999-99-99"
                           autocomplete="tel">
                    <div class="auth-error" id="errPhone"></div>
                </div>
                <div class="auth-field">
                    <label>Пароль</label>
                    <input type="password" id="regPassword" placeholder="Придумайте пароль"
                           autocomplete="new-password">
                    <div class="password-rules">
                        <div class="password-rule" id="rule-len"><span class="check"></span> Минимум 8 символов</div>
                        <div class="password-rule" id="rule-upper"><span class="check"></span> Заглавная буква (A-Z)</div>
                        <div class="password-rule" id="rule-lower"><span class="check"></span> Строчная буква (a-z)</div>
                        <div class="password-rule" id="rule-special"><span class="check"></span> Спец. символ (!@#$...)</div>
                        <div class="password-rule" id="rule-nodup"><span class="check"></span> Без 3+ одинаковых цифр подряд</div>
                    </div>
                    <div class="auth-error" id="errPassword"></div>
                </div>
                <div class="auth-field">
                    <label>Подтверждение пароля</label>
                    <input type="password" id="regConfirmPassword"
                           placeholder="Повторите пароль" autocomplete="new-password">
                    <div class="auth-error" id="errConfirmPassword"></div>
                </div>
                <button type="submit" id="regSubmit" class="auth-submit" disabled>
                    Зарегистрироваться
                </button>
            </form>
        </div>

        <div class="auth-panel" id="panel-login">
            <form id="loginForm">
                <div class="auth-field">
                    <label>Ник или Почта</label>
                    <input type="text" id="loginField" placeholder="Введите ник или email"
                           autocomplete="username">
                    <div class="auth-error" id="errLogin"></div>
                </div>
                <div class="auth-field">
                    <label>Пароль</label>
                    <input type="password" id="loginPassword" placeholder="Введите пароль"
                           autocomplete="current-password">
                    <div class="auth-error" id="errPasswordLogin"></div>
                </div>
                <button type="submit" class="auth-submit">Войти</button>
                <button type="button" class="auth-reset-link" id="authResetLink">
                    Забыли пароль?
                </button>
            </form>
        </div>

        <div class="auth-panel" id="panel-reset">
            <div class="auth-switcher" id="resetSwitcher">
                <button class="auth-switcher-btn active" data-type="email">Почта</button>
                <button class="auth-switcher-btn" data-type="phone">Телефон</button>
            </div>
            <form id="resetForm">
                <div class="auth-field">
                    <label id="resetTargetLabel">Email</label>
                    <input type="text" id="resetTargetField" placeholder="user@example.com">
                </div>
                <button type="button" class="auth-submit" id="resetSubmit">Получить код</button>
            </form>
            <button type="button" class="auth-reset-link" id="resetBackBtn">Назад ко входу</button>
        </div>

        <div class="auth-panel" id="panel-verify">
            <h3 class="auth-title" id="verifyTitle" style="font-size:18px;">Подтверждение</h3>
            <p class="code-label" id="verifyTarget"></p>
            <div class="auth-steps" id="verifySteps">
                <div class="auth-step-dot current"></div>
                <div class="auth-step-dot"></div>
            </div>
            <div class="code-inputs" id="codeInputs"></div>
            <div id="verifyErrorText"></div>
            <button type="button" class="auth-submit" id="verifySubmit" disabled>
                Подтвердить
            </button>
            <div class="code-resend">
                <button type="button" id="resendCode">Отправить код повторно</button>
            </div>
            <button type="button" class="auth-reset-link" id="verifyBackBtn">Назад</button>
        </div>

        <div class="auth-panel" id="panel-reset-password">
            <h3 class="auth-title" style="font-size:18px;">Новый пароль</h3>
            <form id="resetPasswordForm">
                <div class="auth-field">
                    <label>Новый пароль</label>
                    <input type="password" id="resetNewPassword"
                           placeholder="Придумайте пароль" autocomplete="new-password">
                </div>
                <div class="auth-field">
                    <label>Подтвердите пароль</label>
                    <input type="password" id="resetConfirmPassword"
                           placeholder="Повторите пароль" autocomplete="new-password">
                </div>
                <button type="button" class="auth-submit" id="resetPasswordSubmit">
                    Сохранить пароль
                </button>
            </form>
            <button type="button" class="auth-reset-link" id="resetPasswordBack">
                Ко входу
            </button>
        </div>
    </div>
</div>

<!-- ==================== ОБРАТНАЯ СВЯЗЬ ==================== -->
<div class="feedback-overlay hidden" id="feedbackModal">
    <div class="feedback-card" role="dialog" aria-modal="true"
         aria-labelledby="feedbackTitle">
        <button class="feedback-close" id="feedbackClose" type="button" aria-label="Закрыть">×</button>
        <span class="feedback-kicker">Поддержка VARO SOUND</span>
        <h2 id="feedbackTitle">Обратная связь</h2>
        <p class="feedback-lead">
            Расскажите, что понравилось или что стоит улучшить. Обычно отвечаем в течение рабочего дня.
        </p>

        <form id="feedbackForm" novalidate>
            <div class="feedback-grid">
                <label class="feedback-field">
                    <span>Имя</span>
                    <input type="text" id="feedbackName" name="name" maxlength="100"
                           autocomplete="name" required placeholder="Как к вам обращаться">
                </label>
                <label class="feedback-field">
                    <span>Email</span>
                    <input type="email" id="feedbackEmail" name="email" maxlength="254"
                           autocomplete="email" required placeholder="you@example.com">
                </label>
            </div>

            <label class="feedback-field">
                <span>Тема</span>
                <input type="text" id="feedbackSubject" name="subject" maxlength="200"
                       placeholder="Коротко о чём обращение">
            </label>

            <label class="feedback-field">
                <span>Сообщение</span>
                <textarea id="feedbackMessage" name="message" rows="5"
                          maxlength="5000" required
                          placeholder="Опишите вопрос или предложение…"></textarea>
            </label>

            <!-- Honeypot: люди этого поля не видят и не заполняют. -->
            <label class="feedback-honeypot" aria-hidden="true">
                <span>Website</span>
                <input type="text" id="feedbackWebsite" name="website"
                       tabindex="-1" autocomplete="off">
            </label>

            <div id="feedbackRecaptcha" class="recaptcha-v2" data-recaptcha-mount hidden></div>
            <input type="hidden" name="recaptcha_fallback_token" data-recaptcha-fallback
                   value="<?= e($recaptchaFallbackToken ?? '') ?>">

            <div class="feedback-error" id="feedbackError" role="alert"></div>
            <div class="feedback-success hidden" id="feedbackSuccess" role="status">
                Спасибо! Обращение отправлено.
            </div>

            <button type="submit" class="feedback-submit" id="feedbackSubmit">
                Отправить обращение
            </button>
        </form>
    </div>
</div>

<!-- МОДАЛЬНОЕ ОКНО: НАСТРОЙКИ -->
<div class="settings-overlay hidden" id="settingsModal">
    <div class="settings-card" role="dialog" aria-modal="true"
         aria-labelledby="settingsTitle">
        <div class="settings-head">
            <h2 id="settingsTitle" data-i18n="settings.title">Настройки</h2>
            <button class="settings-close" id="settingsClose" type="button"
                    aria-label="Закрыть">×</button>
        </div>

        <div class="settings-body">
            <nav class="settings-nav" aria-label="Настройки">
                <button class="settings-tab active" data-settings-tab="general"
                        type="button">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none"
                         stroke="currentColor" stroke-width="2"
                         stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="3"></circle>
                        <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1.08-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1.08 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
                    </svg>
                    <span data-i18n="settings.general">Общие</span>
                </button>
                <button class="settings-tab" data-settings-tab="profile"
                        type="button">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none"
                         stroke="currentColor" stroke-width="2"
                         stroke-linecap="round" stroke-linejoin="round">
                        <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                        <circle cx="12" cy="7" r="4"></circle>
                    </svg>
                    <span data-i18n="settings.profile">Профиль</span>
                </button>
            </nav>

            <div class="settings-panes">
                <section id="settingsGeneralPane" class="settings-pane">
                    <div class="settings-section-label" data-i18n="settings.theme">Тема</div>
                    <div class="theme-options">
                        <button class="theme-card" data-theme-choice="light" type="button">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none"
                                 stroke="currentColor" stroke-width="2"
                                 stroke-linecap="round">
                                <circle cx="12" cy="12" r="4"></circle>
                                <path d="M12 2v2M12 20v2M4.93 4.93l1.42 1.42M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.42-1.42M17.66 6.34l1.41-1.41"></path>
                            </svg>
                            <span data-i18n="settings.theme.light">Светлая</span>
                        </button>
                        <button class="theme-card active" data-theme-choice="dark" type="button">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none"
                                 stroke="currentColor" stroke-width="2"
                                 stroke-linecap="round" stroke-linejoin="round">
                                <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path>
                            </svg>
                            <span data-i18n="settings.theme.dark">Темная</span>
                        </button>
                        <button class="theme-card" data-theme-choice="system" type="button">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none"
                                 stroke="currentColor" stroke-width="2"
                                 stroke-linecap="round" stroke-linejoin="round">
                                <rect x="2" y="3" width="20" height="14" rx="2"></rect>
                                <path d="M8 21h8M12 17v4"></path>
                            </svg>
                            <span data-i18n="settings.theme.system">Системная</span>
                        </button>
                    </div>

                    <div class="settings-row">
                        <span class="settings-label" data-i18n="settings.language">Язык</span>
                        <select class="settings-select" id="settingsLanguage" aria-label="Язык интерфейса">
                            <option value="ru">Русский</option>
                            <option value="en">English</option>
                        </select>
                    </div>
                </section>

                <section id="settingsProfilePane" class="settings-pane hidden">
                    <div class="settings-avatar-block">
                        <div class="settings-avatar-preview" id="settingsAvatarPreview">
                            <img id="settingsAvatarImage" class="settings-avatar-img"
                                 src="assets/img/cover-default.svg"
                                 alt="Аватар пользователя" loading="lazy" decoding="async" hidden>
                            <span id="settingsAvatarInitial">—</span>
                        </div>
                        <div class="settings-avatar-actions">
                            <button class="settings-link" id="settingsAvatarChange"
                                    type="button" data-i18n="avatar.change">Изменить фото</button>
                            <button class="settings-link settings-avatar-remove"
                                    id="settingsAvatarRemove" type="button"
                                    data-i18n="avatar.remove">Удалить фото</button>
                            <input type="file" id="settingsAvatarInput" aria-label="Загрузить аватар"
                               accept="image/jpeg,image/png,image/webp" hidden>
                        </div>
                    </div>

                    <div class="settings-row" id="settingsNameRow">
                        <span class="settings-label" data-i18n="settings.name">Имя</span>
                        <div class="settings-value-area">
                            <span class="settings-value" id="settingsNameValue">—</span>
                            <button class="settings-link" id="settingsNameEdit"
                                    type="button" data-i18n="settings.change">Изменить</button>
                            <div class="settings-editor hidden" id="settingsNameEditor">
                                <input type="text" id="settingsNameInput" maxlength="100" aria-label="Отображаемое имя">
                                <button class="settings-save" id="settingsNameSave"
                                        type="button" data-i18n="settings.save">Сохранить</button>
                                <button class="settings-cancel" id="settingsNameCancel"
                                        type="button" data-i18n="settings.cancel">Отмена</button>
                            </div>
                        </div>
                    </div>

                    <div class="settings-row">
                        <span class="settings-label" data-i18n="settings.email">Электронная почта</span>
                        <span class="settings-value" id="settingsEmailValue">—</span>
                    </div>

                    <div class="settings-row" id="settingsPhoneRow">
                        <span class="settings-label" data-i18n="settings.phone">Номер телефона</span>
                        <div class="settings-value-area">
                            <span class="settings-value" id="settingsPhoneValue">—</span>
                            <button class="settings-link" id="settingsPhoneEdit"
                                    type="button" data-i18n="settings.change">Изменить</button>
                            <div class="settings-editor hidden" id="settingsPhoneEditor">
                                <input type="tel" id="settingsPhoneInput" maxlength="20" aria-label="Телефон"
                                       placeholder="+7 (999) 999-99-99">
                                <button class="settings-save" id="settingsPhoneSave"
                                        type="button" data-i18n="settings.save">Сохранить</button>
                                <button class="settings-cancel" id="settingsPhoneCancel"
                                        type="button" data-i18n="settings.cancel">Отмена</button>
                            </div>
                        </div>
                    </div>

                    <div class="settings-row">
                        <span class="settings-label" data-i18n="settings.logoutAll">Выйти со всех устройств</span>
                        <button class="settings-pill-btn" id="settingsLogoutAll"
                                type="button" data-i18n="settings.logout">Выйти</button>
                    </div>

                    <div class="settings-row">
                        <span class="settings-label settings-label-danger"
                              data-i18n="settings.deleteAccount">Удалить аккаунт</span>
                        <button class="settings-pill-btn settings-pill-danger"
                                id="settingsDelete" type="button"
                                data-i18n="settings.delete">Удалить</button>
                    </div>
                </section>
            </div>
        </div>

        <div class="settings-error" id="settingsError"></div>

        <div class="settings-confirm hidden" id="settingsConfirm">
            <div class="settings-confirm-card">
                <h3 data-i18n="settings.deleteConfirmTitle">Удалить аккаунт?</h3>
                <p data-i18n="settings.deleteConfirmText">
                    Вы уверены, что хотите безвозвратно удалить аккаунт?
                </p>
                <div class="settings-confirm-actions">
                    <button class="settings-cancel" id="settingsDeleteCancel"
                            type="button" data-i18n="settings.cancel">Отмена</button>
                    <button class="settings-pill-btn settings-pill-danger"
                            id="settingsDeleteConfirm" type="button"
                            data-i18n="settings.delete">Удалить</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- МОДАЛЬНОЕ ОКНО: СКАЧАТЬ ПРИЛОЖЕНИЕ -->
<div class="settings-overlay hidden" id="downloadModal">
    <div class="download-card" role="dialog" aria-modal="true"
         aria-labelledby="downloadTitle">
        <button class="settings-close" id="downloadClose" type="button"
                aria-label="Закрыть">×</button>
        <div class="download-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="30" height="30" fill="none"
                 stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round">
                <path d="M4.5 16.5c-1.5 1.26-2 5-2 5s3.74-.5 5-2c.71-.84.7-2.13-.09-2.91a2.18 2.18 0 0 0-2.91-.09z"></path>
                <path d="M12 15l-3-3a22 22 0 0 1 2-3.95A12.88 12.88 0 0 1 22 2c0 2.72-.78 7.5-6 11a22.35 22.35 0 0 1-4 2z"></path>
                <path d="M9 12H4s.55-3.03 2-4c1.62-1.08 5 0 5 0"></path>
                <path d="M12 15v5s3.03-.55 4-2c1.08-1.62 0-5 0-5"></path>
            </svg>
        </div>
        <h2 id="downloadTitle" data-i18n="download.title">Приложение в разработке</h2>
        <p data-i18n="download.text">
            Мы уже работаем над десктопной и мобильной версиями медиатеки,
            чтобы вы могли слушать музыку и подкасты ещё удобнее.
            Совсем скоро здесь появятся ссылки для скачивания!
        </p>
        <button class="download-ok" id="downloadOk" type="button"
                data-i18n="download.ok">Понятно</button>
    </div>
</div>

<!-- ВСТРОЕННЫЙ РЕДАКТОР АВАТАРА -->
<div class="settings-overlay hidden" id="avatarCropper">
    <div class="avatar-crop-card" role="dialog" aria-modal="true"
         aria-labelledby="avatarCropTitle">
        <div class="avatar-crop-head">
            <h3 id="avatarCropTitle" data-i18n="avatar.cropTitle">Кадрирование фото</h3>
            <button class="settings-close" id="avatarCropClose" type="button"
                    aria-label="Закрыть">×</button>
        </div>
        <div class="avatar-crop-stage" id="avatarCropStage">
            <canvas id="avatarCropCanvas" width="320" height="320"
                    aria-label="Область кадрирования аватара"></canvas>
        </div>
        <p class="avatar-crop-hint" data-i18n="avatar.cropHint">
            Перетаскивайте фото и меняйте масштаб
        </p>
        <div class="avatar-zoom">
            <button type="button" id="avatarZoomOut" aria-label="Уменьшить">−</button>
            <input type="range" id="avatarZoom" min="1" max="3" step="0.01" value="1"
                   aria-label="Масштаб">
            <button type="button" id="avatarZoomIn" aria-label="Увеличить">+</button>
        </div>
        <div class="avatar-crop-error" id="avatarCropError"></div>
        <div class="avatar-crop-actions">
            <button class="settings-cancel" id="avatarCropCancel" type="button"
                    data-i18n="settings.cancel">Отмена</button>
            <button class="settings-save" id="avatarCropSave" type="button"
                    data-i18n="settings.save">Сохранить</button>
        </div>
    </div>
</div>

<!-- ПОЛНОЭКРАННЫЙ ВИЗУАЛЬНЫЙ ПЛЕЕР -->
<div class="fs-player hidden" id="fsPlayer" aria-hidden="true">
    <canvas id="fullscreenVisualizer" class="fs-canvas" aria-hidden="true"></canvas>
    <img class="fs-backdrop" id="fsBackdrop" src="assets/img/cover-default.svg" alt="" aria-hidden="true">
    <header class="fs-topbar">
        <div class="fs-top-left">
            <strong>VARO SOUND</strong>
        </div>
        <div class="fs-vis-controls" id="fsVisControls">
            <button class="vis-btn active" data-vis="pulse" type="button">Pulse</button>
            <button class="vis-btn" data-vis="spectrum" type="button">Spectrum</button>
            <button class="vis-btn" data-vis="ghost" type="button">Ghost</button>
            <button class="vis-btn" data-vis="grid" type="button">Grid</button>
            <button class="vis-btn" data-vis="chaos" type="button">Chaos</button>
        </div>
        <button class="fs-close" id="fsClose" type="button" aria-label="Свернуть плеер">⌄</button>
    </header>
    <div class="fs-center">
        <img class="fs-cover" id="fsCover" src="assets/img/cover-default.svg" alt="">
        <div class="fs-track-info">
            <h2 id="fsTitle">Трек</h2>
            <p id="fsArtist">Исполнитель</p>
        </div>
    </div>
</div>

<?php endif; ?>

<script src="<?= e(assetUrl('assets/js/i18n.js')) ?>" defer></script>
<script src="<?= e(assetUrl('assets/js/scrollbars.js')) ?>" defer></script>
<?php if (!$isGuest): ?>
<script src="https://unpkg.com/wavesurfer.js@7" defer></script>
<script src="<?= e(assetUrl('assets/js/wave-visualizer.js')) ?>" defer></script>
<script src="<?= e(assetUrl('assets/js/player.js')) ?>" defer></script>
<script src="<?= e(assetUrl('assets/js/auth.js')) ?>" defer></script>
<script src="<?= e(assetUrl('assets/js/settings.js')) ?>" defer></script>
<?php endif; ?>
<script src="<?= e(assetUrl('assets/js/guest.js')) ?>" defer></script>
<?php if (!$isGuest): ?>
<script src="<?= e(assetUrl('assets/js/recaptcha-handler.js')) ?>" defer></script>
<script src="<?= e(assetUrl('assets/js/feedback.js')) ?>" defer></script>
<?php endif; ?>
<script>
    (function () {
        var loader = document.getElementById('appLoader');
        if (!loader) return;
        var started = Date.now();
        var hide = function () {
            var wait = Math.max(0, 520 - (Date.now() - started));
            window.setTimeout(function () {
                loader.classList.add('is-hidden');
                loader.setAttribute('aria-hidden', 'true');
            }, wait);
        };
        if (document.readyState === 'complete') hide();
        else window.addEventListener('load', hide, { once: true });
        window.setTimeout(hide, 1600);
    })();
</script>
</body>
</html>
