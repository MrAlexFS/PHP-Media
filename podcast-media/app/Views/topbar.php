<?php
/**
 * Единая верхняя панель VARO SOUND.
 *
 * @var bool $isGuest
 * @var array<string,mixed>|null $user
 * @var string $userName
 * @var string $userInitial
 * @var string $userAvatar
 * @var bool $isEditor
 * @var bool $isAdmin
 */
$topbarSource = 'all';
?>
<header class="app-topbar" id="appTopbar">
    <div class="topbar-left">
        <button class="topbar-mobile-menu" type="button" id="topbarMenuBtn"
                aria-label="Открыть медиатеку">☰</button>
        <a class="topbar-logo" href="./" id="topbarLogo">VARO SOUND</a>
    </div>

    <div class="topbar-search-zone">
        <button class="topbar-home" type="button"
                id="<?= $isGuest ? 'guestHomeBtn' : 'navHomeBtn' ?>"
                <?= $isGuest ? '' : 'data-view="home"' ?>
                aria-label="На главную" title="На главную">
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"
                 stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M3 10.5 12 3l9 7.5"></path>
                <path d="M5 9.5V21h14V9.5"></path>
            </svg>
        </button>
        <?php if ($isGuest): ?>
            <form class="topbar-search" id="guestSearchForm">
                <span class="topbar-search-icon" aria-hidden="true">⌕</span>
                <input type="search" id="guestSearchInput" placeholder="Что хочешь включить?"
                       aria-label="Поиск по VARO SOUND" autocomplete="off">
                <button class="topbar-search-clear hidden" type="button" id="guestSearchClear"
                        aria-label="Очистить">×</button>
                <button class="topbar-catalog" type="button" id="topbarCatalogBtn" aria-label="Источники" title="Источники">▦</button>
            </form>
        <?php else: ?>
            <form class="topbar-search" id="searchForm">
                <span class="topbar-search-icon" aria-hidden="true">⌕</span>
                <input type="search" id="q" placeholder="Что хочешь включить?"
                       autocomplete="off">
                <button class="topbar-search-clear hidden" id="searchClear" type="button"
                        aria-label="Очистить">×</button>
                <button class="topbar-catalog" type="button" id="topbarCatalogBtn" aria-label="Источники" title="Источники">▦</button>
            </form>
        <?php endif; ?>

        <div class="topbar-source-row" id="searchSources" role="tablist" aria-label="Источник поиска">
            <button type="button" role="tab" aria-selected="true" class="search-source active" data-search-source="all">Все</button>
            <button type="button" role="tab" aria-selected="false" class="search-source" data-search-source="spotify">Spotify</button>
            <button type="button" role="tab" aria-selected="false" class="search-source" data-search-source="yandex">Яндекс</button>
            <button type="button" role="tab" aria-selected="false" class="search-source" data-search-source="vk">VK</button>
        </div>

        <?php if (!$isGuest): ?>
            <div class="search-history-panel hidden" id="searchHistoryPanel">
                <h2>История поиска</h2>
                <div class="search-history-list" id="searchHistoryList"></div>
                <button type="button" class="search-history-clear" id="searchHistoryClear">
                    Очистить историю поиска
                </button>
            </div>
        <?php endif; ?>
    </div>

    <div class="topbar-right">
        <?php if ($isGuest): ?>
            <nav class="topbar-nav" aria-label="Главное меню">
                <button class="topbar-link" type="button" id="guestFeedbackBtn">Обратная связь</button>
                <button class="topbar-link" type="button" id="guestInstallBtn">Установить приложение</button>
            </nav>
            <div class="topbar-auth-actions">
                <button class="topbar-register" type="button" data-auth-tab="register">Зарегистрироваться</button>
                <button class="topbar-login" type="button" data-auth-tab="login">Войти</button>
            </div>
        <?php else: ?>
            <div class="topbar-notifications">
                <button class="topbar-bell" type="button" id="notificationsBtn"
                        aria-label="Уведомления" aria-expanded="false">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round"
                         stroke-linejoin="round" aria-hidden="true">
                        <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"></path>
                        <path d="M10 21h4"></path>
                    </svg>
                    <span class="topbar-bell-badge hidden" id="notificationsBadge">0</span>
                </button>
                <div class="notifications-menu hidden" id="notificationsMenu">
                    <div class="notifications-head">
                        <strong>Уведомления</strong>
                        <button type="button" id="notificationsReadAll">Прочитать все</button>
                    </div>
                    <div class="notifications-list" id="notificationsList"></div>
                </div>
            </div>

            <nav class="topbar-nav" aria-label="Главное меню">
                <button class="topbar-link" type="button" id="appFeedbackBtn">Обратная связь</button>
                <button class="topbar-link" type="button" id="appInstallBtn">Установить приложение</button>
            </nav>

            <div class="topbar-profile">
                <button class="topbar-avatar" type="button" id="topbarProfileBtn"
                        aria-label="Профиль" aria-expanded="false">
                    <img id="topbarAvatarImage" src="<?= e($userAvatar !== '' ? $userAvatar : 'assets/img/cover-default.svg') ?>" alt="<?= e($userName !== '' ? $userName : 'Профиль') ?>"
                         loading="lazy" decoding="async" <?= $userAvatar === '' ? 'hidden' : '' ?>>
                    <span id="topbarAvatarInitial" <?= $userAvatar !== '' ? 'hidden' : '' ?>>
                        <?= e($userInitial !== '' ? $userInitial : 'V') ?>
                    </span>
                </button>
                <div class="topbar-profile-menu hidden" id="topbarProfileMenu">
                    <button class="popover-item" type="button" data-topbar-action="profile">
                        <span>◯</span> Профиль
                    </button>
                    <?php if ($isEditor): ?>
                        <a class="popover-item" href="<?= $isAdmin ? 'admin/workspace.php?section=overview' : 'admin/workspace.php?section=review' ?>">
                            <span>▦</span> <?= $isAdmin ? 'Админ-панель' : 'Редакция' ?>
                            <span class="topbar-external">↗</span>
                        </a>
                    <?php endif; ?>
                    <button class="popover-item" type="button" data-topbar-action="studio">
                        <span>♫</span> Моя студия
                    </button>
                    <button class="popover-item" type="button" id="topbarFeedbackBtn">
                        <span>✉</span> Обратная связь
                    </button>
                    <button class="popover-item" type="button" data-topbar-action="download">
                        <span>↓</span> Скачать приложение
                        <span class="topbar-external">↗</span>
                    </button>
                    <button class="popover-item" type="button" data-topbar-action="settings">
                        <span>⚙</span> Настройки
                    </button>
                    <button class="popover-item" type="button" id="topbarLangBtn">
                        <span>◌</span> <span data-i18n="settings.language">Язык</span>:
                        <span id="topbarLangLabel">Русский</span>
                    </button>
                    <div class="popover-divider"></div>
                    <button class="popover-item popover-logout" type="button" data-topbar-action="logout">
                        <span>⏻</span> Выйти
                    </button>
                </div>
            </div>
        <?php endif; ?>
    </div>
</header>

<div class="install-modal-overlay hidden" id="appInstallModal">
    <div class="install-modal" role="dialog" aria-modal="true" aria-labelledby="appInstallTitle">
        <button class="install-modal-close" type="button" id="appInstallClose" aria-label="Закрыть">×</button>
        <span class="install-modal-badge">Скоро</span>
        <h2 id="appInstallTitle">Приложение в разработке</h2>
        <p>Мы готовим мобильное приложение VARO SOUND. Пока слушай музыку в браузере.</p>
        <button class="auth-submit" type="button" id="appInstallOk">Понятно</button>
    </div>
</div>
