<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

$user = currentUser($pdo);

$userName = '';
$userInitial = '';
$isEditor = false;
$isAdmin = false;

if ($user !== null) {
    $userName = trim((string) ($user['display_name'] ?? ''));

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

// Публичная витрина собирается только из опубликованных материалов.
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

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    ? 'https'
    : 'http';
$host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
$host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $host) ?: 'localhost';
$scriptDir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
$baseUrl = $scheme . '://' . $host . ($scriptDir === '' ? '' : $scriptDir) . '/';
$defaultDescription = 'VARO SOUND — музыка и подкасты: поиск, «Моя волна», '
    . 'коллекция, плейлисты и выпуски подкастов.';
$defaultTitle = 'VARO SOUND — музыка и подкасты';
$ogImage = $baseUrl . 'assets/img/cover-default.svg';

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
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(csrfToken()) ?>">
    <title><?= e($defaultTitle) ?></title>
    <meta name="description" content="<?= e($defaultDescription) ?>">
    <meta name="robots" content="index,follow">
    <link rel="canonical" href="<?= e($baseUrl) ?>">
    <meta property="og:site_name" content="VARO SOUND">
    <meta property="og:title" content="<?= e($defaultTitle) ?>">
    <meta property="og:description" content="<?= e($defaultDescription) ?>">
    <meta property="og:type" content="website">
    <meta property="og:url" content="<?= e($baseUrl) ?>">
    <meta property="og:image" content="<?= e($ogImage) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= e($defaultTitle) ?>">
    <meta name="twitter:description" content="<?= e($defaultDescription) ?>">
    <meta name="twitter:image" content="<?= e($ogImage) ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=swap&subset=cyrillic"
          rel="stylesheet">
    <script type="application/ld+json">
    {
      "@context": "https://schema.org",
      "@type": "WebApplication",
      "name": "VARO SOUND",
      "description": <?= json_encode($defaultDescription, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
      "url": <?= json_encode($baseUrl, JSON_UNESCAPED_SLASHES) ?>,
      "applicationCategory": "MultimediaApplication",
      "operatingSystem": "Any",
      "inLanguage": "ru"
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
            } catch (error) {
                document.documentElement.dataset.theme = 'dark';
            }
        })();
    </script>
    <link rel="stylesheet" href="<?= e(assetUrl('assets/css/style.css')) ?>">
    <link rel="stylesheet" href="<?= e(assetUrl('assets/css/auth-modal.css')) ?>">
    <link rel="stylesheet" href="<?= e(assetUrl('assets/css/settings.css')) ?>">
    <link rel="stylesheet" href="<?= e(assetUrl('assets/css/guest.css')) ?>">
</head>
<body<?= $isGuest ? ' class="guest-mode"' : '' ?>>

<?php require dirname(__DIR__) . '/app/Views/guest_landing.php'; ?>

<div class="app-layout" id="appLayout">
    <!-- ЛЕВАЯ КОЛОНКА: МЕНЮ -->
    <aside class="sidebar">
        <header class="logo">VARO SOUND</header>

        <nav class="nav-menu">
            <button class="nav-item active" id="navSearchBtn" data-view="search" data-i18n="nav.search">
                Поиск
            </button>
            <button class="nav-item" id="navPodcastsBtn" data-view="podcasts" data-i18n="nav.podcasts">
                Подкасты
            </button>
            <button class="nav-item" id="navWaveBtn" data-view="wave" data-i18n="nav.wave">
                Моя волна
            </button>
            <button class="nav-item" id="navFavsBtn" data-view="favorites" data-i18n="nav.favorites">
                Коллекция
            </button>
            <button class="nav-item" id="navPlaylistsBtn" data-view="playlists" data-i18n="nav.playlists">
                Плейлисты
            </button>
            <a class="nav-item hidden" id="navStudioBtn" data-requires="editor"
               href="admin/index.php" data-i18n="nav.studio">
                Студия
            </a>
        </nav>

        <div class="sidebar-bottom">
            <div class="profile-anchor">
                <div class="user-profile" id="userProfileBtn">
                    <div class="avatar" id="sidebarAvatar">
                        <img id="sidebarAvatarImage" class="avatar-img" alt="Аватар пользователя"
                             loading="lazy" decoding="async" hidden>
                        <span id="sidebarAvatarInitial"><?= e($user === null ? '' : $userInitial) ?></span>
                    </div>
                    <div class="user-meta">
                        <span class="user-name" id="sidebarUserName"><?= e($user === null ? 'Мой профиль' : $userName) ?></span>
                        <span class="role-badge role-<?= e($user['role'] ?? 'listener') ?>"
                              id="roleBadge"><?= e($user === null ? '' : [
                                  'listener' => 'Слушатель',
                                  'editor' => 'Редактор',
                                  'admin' => 'Администратор',
                              ][$user['role']] ?? '') ?></span>
                    </div>
                </div>

                <!-- Popover-меню профиля: раскрывается ВВЕРХ над кнопкой -->
                <div class="profile-popover" id="profilePopover">
                    <button class="popover-item" data-action="download">
                        <span>⬇️</span><span data-i18n="profile.download">Скачать приложение</span>
                    </button>
                    <button class="popover-item" data-action="settings">
                        <span>⚙️</span><span data-i18n="profile.settings">Настройки</span>
                    </button>
                    <button class="popover-item" id="feedbackOpenProfile" type="button">
                        <span>✉️</span><span>Обратная связь</span>
                    </button>
                    <a class="popover-item hidden" id="popoverStudio" data-requires="editor"
                       href="admin/index.php">
                        <span>🎛️</span><span>Студия контента</span>
                    </a>
                    <a class="popover-item hidden" data-requires="admin" href="admin/reports.php">
                        <span>📊</span><span>Отчёты</span>
                    </a>
                    <a class="popover-item hidden" data-requires="admin" href="admin/users.php">
                        <span>👥</span><span>Пользователи</span>
                    </a>
                    <a class="popover-item hidden" data-requires="admin" href="admin/yandex.php">
                        <span>🎵</span><span>Яндекс.Музыка</span>
                    </a>
                    <div class="popover-divider"></div>
                    <button class="popover-item popover-logout" data-action="logout">
                        <span>🚪</span><span data-i18n="profile.logout">Выйти</span>
                    </button>
                </div>
            </div>
        </div>
    </aside>

    <!-- ПРАВАЯ ЧАСТЬ -->
    <main class="main-content">
        <h1 class="sr-only">VARO SOUND — музыка и подкасты</h1>

        <!-- ВКЛАДКА: ПОИСК -->
        <div id="view-search" class="view-container">
            <div class="search-header">
                <div class="search-input-wrapper">
                    <span class="search-icon">🔍</span>
                    <form id="searchForm">
                        <input id="q" type="search"
                               placeholder="Трек, подкаст, исполнитель или альбом..."
                               data-i18n-placeholder="search.placeholder"
                               autocomplete="off">
                    </form>
                    <button class="search-clear hidden" id="searchClear"
                            type="button" title="Очистить">×</button>
                </div>
            </div>

            <div id="yandexSearchPane">
                <div id="yandexSearchHint" class="empty-state">
                    Начните вводить название — поиск идёт по трекам, подкастам,
                    выпускам, альбомам и исполнителям Яндекс.Музыки.
                </div>
                <div id="yandexSearchResults"></div>
                <div id="yandexDetail" class="hidden"></div>
                <div id="yandexSearchError" class="form-error"></div>
            </div>
        </div>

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
                        title="Вернуться к общей персональной волне">
                    <span class="wave-track-chip-text">
                        По треку «<span id="waveTrackName"></span>»
                    </span>
                    <span class="wave-track-chip-close" aria-hidden="true">×</span>
                </button>

                <img src="" alt="Обложка текущего трека" class="wave-cover" id="waveCover"
                     loading="lazy" decoding="async">

                <div class="wave-player-row">
                    <div class="volume-control-wrapper">
                        <div class="volume-popup-container">
                            <div class="volume-track"></div>
                            <div class="volume-fill" id="waveVolFill"></div>
                            <input type="range" class="vertical-slider" id="waveVolSlider"
                                   min="0" max="100" value="100">
                        </div>
                        <button class="circle-btn" id="waveVolIconBtn" type="button">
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
                            title="Не нравится">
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
                        <input type="range" class="pill-seek-input" id="waveSeek"
                               min="0" max="100" value="0">
                    </div>

                    <button class="circle-btn wave-fav-btn" id="waveFavBtn" type="button"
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
        <div id="view-podcasts" class="view-container hidden">
            <h2 class="page-title">Подкасты</h2>
            <p class="page-subtitle">
                Подборка подкастов и выпусков
            </p>

            <div id="yandexPodcastsPane">
                <div id="yandexPodcastsGrid" class="podcasts-grid"></div>
                <div id="yandexPodcastError" class="form-error"></div>
            </div>

            <section id="podcastDetail" class="hidden">
                <div class="playlist-detail-head">
                    <button class="btn btn-secondary" id="podcastBack" type="button">
                        ← К подкастам
                    </button>
                    <img src="" alt="Обложка подкаста" class="podcast-detail-cover" id="podcastDetailCover"
                         loading="lazy" decoding="async">
                    <div>
                        <h2 id="podcastDetailTitle"></h2>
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
            <h2 class="page-title">Коллекция</h2>
            <p class="page-subtitle">Ваши сохранённые аудиоматериалы</p>
            <div id="favoritesList" class="track-list-view"></div>
            <div id="favoritesEmpty" class="empty-state hidden">
                Пока пусто. Нажмите ♥ на треке, чтобы добавить его в коллекцию.
            </div>
        </div>

        <!-- ВКЛАДКА: ПЛЕЙЛИСТЫ -->
        <div id="view-playlists" class="view-container hidden">
            <h2 class="page-title">Плейлисты</h2>

            <section class="panel-inline">
                <form id="playlistForm" class="inline-playlist-form">
                    <input id="playlistName" type="text" maxlength="100" required
                           placeholder="Название плейлиста">
                    <input id="playlistDescription" type="text" maxlength="500"
                           placeholder="Описание (необязательно)">
                    <label class="checkbox-label">
                        <input id="playlistPublic" type="checkbox">
                        Публичный
                    </label>
                    <button class="btn" type="submit">Создать</button>
                </form>
                <div id="playlistError" class="form-error"></div>
            </section>

            <div id="playlistsList" class="playlists-grid"></div>

            <section id="playlistDetail" class="hidden">
                <div class="playlist-detail-head">
                    <button class="btn btn-secondary" id="playlistBack" type="button">
                        ← Назад
                    </button>
                    <div>
                        <h2 id="playlistDetailName"></h2>
                        <p id="playlistDetailMeta" class="page-subtitle"></p>
                    </div>
                    <div class="playlist-detail-actions">
                        <button class="btn" id="playlistPlayAll" type="button">Слушать</button>
                        <button class="btn btn-danger" id="playlistDelete" type="button">
                            Удалить
                        </button>
                    </div>
                </div>
                <div id="playlistTracksList" class="track-list-view"></div>
            </section>
        </div>

    </main>
</div>

<!-- НИЖНИЙ ПЛЕЕР -->
<div class="bottom-player hidden" id="bottomPlayer">
    <div class="bp-left">
        <img src="" alt="Обложка текущего трека" class="bp-cover" id="bpCover"
             loading="lazy" decoding="async">
        <div class="bp-info">
            <div class="bp-title" id="bpTitle">Трек</div>
            <div class="bp-artist" id="bpArtist">Исполнитель</div>
        </div>
        <button class="bp-btn bp-small-btn" id="bpFav" type="button"
                title="В коллекцию" data-i18n-title="player.favorite">♥</button>
        <button class="bp-btn bp-small-btn" id="bpAddBtn" type="button"
                title="В плейлист" data-i18n-title="player.add">＋</button>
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
        <button class="bp-btn bp-small-btn" id="bpVisual" type="button"
                aria-label="Визуальный режим" title="Визуальный режим">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round">
                <path d="M3 12h3l2-6 4 12 3-8 2 2h4"></path>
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
            <input type="range" id="bpVolume" min="0" max="100" value="100">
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

<!-- МОДАЛЬНОЕ ОКНО: ВЫБОР ПЛЕЙЛИСТА -->
<div class="modal-overlay hidden" id="playlistPickOverlay">
    <div class="modal-card">
        <div class="modal-head">
            <h3 style="color: #fd70d7;">Добавить в плейлист</h3>
            <button class="modal-close" id="playlistPickClose" type="button">×</button>
        </div>
        <p class="modal-track-title" id="playlistPickTrack"></p>
        <div id="playlistPickList" class="playlist-pick-list"></div>
        <div id="playlistPickError" class="form-error"></div>
        <button class="btn btn-secondary" id="playlistPickCreate" type="button">
            Создать новый плейлист
        </button>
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

            <div class="feedback-captcha">
                <div>
                    <span class="feedback-label">Проверка, что вы не робот</span>
                    <strong id="feedbackCaptchaQuestion">Загрузка…</strong>
                </div>
                <button type="button" class="feedback-refresh" id="feedbackCaptchaRefresh">
                    Другой пример
                </button>
                <label class="feedback-captcha-input">
                    <span class="sr-only">Ответ на пример</span>
                    <input type="number" id="feedbackCaptcha" name="captcha"
                           inputmode="numeric" required placeholder="Ответ">
                </label>
            </div>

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
                        <select class="settings-select" id="settingsLanguage">
                            <option value="ru">Русский</option>
                            <option value="en">English</option>
                        </select>
                    </div>
                </section>

                <section id="settingsProfilePane" class="settings-pane hidden">
                    <div class="settings-avatar-block">
                        <div class="settings-avatar-preview" id="settingsAvatarPreview">
                            <img id="settingsAvatarImage" class="settings-avatar-img"
                                 alt="Аватар пользователя" loading="lazy" decoding="async" hidden>
                            <span id="settingsAvatarInitial">—</span>
                        </div>
                        <div class="settings-avatar-actions">
                            <button class="settings-link" id="settingsAvatarChange"
                                    type="button" data-i18n="avatar.change">Изменить фото</button>
                            <button class="settings-link settings-avatar-remove"
                                    id="settingsAvatarRemove" type="button"
                                    data-i18n="avatar.remove">Удалить фото</button>
                            <input type="file" id="settingsAvatarInput"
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
                                <input type="text" id="settingsNameInput" maxlength="100">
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
                                <input type="tel" id="settingsPhoneInput" maxlength="20"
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

<script src="https://unpkg.com/wavesurfer.js@7"></script>
<script src="<?= e(assetUrl('assets/js/wave-visualizer.js')) ?>"></script>
<script src="<?= e(assetUrl('assets/js/player.js')) ?>"></script>
<script src="<?= e(assetUrl('assets/js/auth.js')) ?>"></script>
<script src="<?= e(assetUrl('assets/js/settings.js')) ?>"></script>
<script src="<?= e(assetUrl('assets/js/guest.js')) ?>"></script>
<script src="<?= e(assetUrl('assets/js/feedback.js')) ?>"></script>
</body>
</html>
