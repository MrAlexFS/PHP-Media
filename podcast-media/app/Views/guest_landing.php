<?php
/**
 * Публичная витрина VARO SOUND для неавторизованных посетителей.
 *
 * @var array<int,array<string,mixed>> $guestTracks
 * @var array<int,array<string,mixed>> $guestPodcasts
 * @var array<int,array<string,mixed>> $guestArtists
 */
?>
<div class="guest-landing" id="guestLanding">
    <header class="guest-topbar">
        <div class="guest-brand">
            <span>VARO SOUND</span>
        </div>
        <button class="guest-home-btn" type="button" id="guestHomeBtn" aria-label="На главную">
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"
                 stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M3 10.5 12 3l9 7.5"></path>
                <path d="M5 9.5V21h14V9.5"></path>
            </svg>
        </button>
        <form class="guest-search" id="guestSearchForm">
            <span class="guest-search-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"
                     stroke-width="2" stroke-linecap="round">
                    <circle cx="11" cy="11" r="7"></circle>
                    <path d="m20 20-4-4"></path>
                </svg>
            </span>
            <input type="search" id="guestSearchInput" placeholder="Что хочешь включить?"
                   aria-label="Поиск по VARO SOUND" autocomplete="off">
        </form>
        <nav class="guest-topnav" aria-label="Главное меню">
            <button class="guest-link-btn" type="button" id="guestFeedbackBtn">Обратная связь</button>
            <button class="guest-link-btn" type="button" id="guestInstallBtn">Установить приложение</button>
            <button class="guest-register-btn" type="button" data-auth-tab="register">Зарегистрироваться</button>
            <button class="guest-login-btn" type="button" data-auth-tab="login">Войти</button>
        </nav>
    </header>

    <div class="guest-shell">
        <aside class="guest-library" aria-label="Моя медиатека">
            <div class="guest-library-head">
                <div>
                    <span class="guest-eyebrow">Моя</span>
                    <h2>Медиатека</h2>
                </div>
                <button class="guest-create-btn" type="button" data-guest-action="create">
                    <span>＋</span> Создать
                </button>
            </div>

            <div class="guest-library-card guest-library-card--playlist">
                <span class="guest-library-card-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor"
                         stroke-width="2" stroke-linecap="round">
                        <path d="M4 6h11M4 12h11M4 18h7"></path>
                        <path d="M18 12v7"></path>
                        <path d="m18 12 3-2v7"></path>
                    </svg>
                </span>
                <h3>Создай свой первый плейлист</h3>
                <p>Это совсем не сложно! Мы поможем.</p>
                <button type="button" data-auth-tab="register">Создать плейлист</button>
            </div>

            <div class="guest-library-card guest-library-card--podcasts">
                <span class="guest-library-card-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor"
                         stroke-width="2" stroke-linecap="round">
                        <rect x="9" y="3" width="6" height="12" rx="3"></rect>
                        <path d="M5 11a7 7 0 0 0 14 0M12 18v3"></path>
                    </svg>
                </span>
                <h3>Подпишись на интересные подкасты</h3>
                <p>Ты будешь узнавать о новых выпусках.</p>
                <button type="button" data-auth-tab="register">Обзор</button>
            </div>

            <div class="guest-library-bottom">
                <button type="button" class="guest-library-link" data-auth-tab="register">Плейлисты</button>
                <button type="button" class="guest-library-link" data-auth-tab="register">Подкасты</button>
                <button type="button" class="guest-library-link" id="guestFeedbackBtnSide">Обратная связь</button>
                <button type="button" class="guest-lang-btn" id="guestLangBtn">
                    <span aria-hidden="true">◎</span>
                    <span id="guestLangLabel">Русский</span>
                </button>
            </div>
        </aside>

        <main class="guest-main" id="guestMain">
            <section class="guest-hero">
                <div class="guest-hero-copy">
                    <span class="guest-eyebrow">VARO SOUND</span>
                    <h1>Музыка, которая<br>звучит как ты.</h1>
                    <p>Треки, подкасты и персональная волна в одном пространстве.</p>
                    <div class="guest-hero-actions">
                        <button type="button" class="guest-primary-btn" data-auth-tab="register">
                            Слушать бесплатно
                        </button>
                        <button type="button" class="guest-secondary-btn" data-auth-tab="login">
                            Уже есть аккаунт
                        </button>
                    </div>
                </div>
                <div class="guest-hero-visual" aria-hidden="true">
                    <div class="guest-orbit guest-orbit--one"></div>
                    <div class="guest-orbit guest-orbit--two"></div>
                    <div class="guest-hero-disc">
                        <span>V</span>
                    </div>
                </div>
            </section>

            <section class="guest-section">
                <div class="guest-section-head">
                    <h2>Популярные треки</h2>
                    <button type="button" class="guest-show-all" data-guest-action="all">Показать всё</button>
                </div>
                <div class="guest-card-grid">
                    <?php if ($guestTracks === []): ?>
                        <p class="guest-empty">Пока нет опубликованных треков.</p>
                    <?php endif; ?>
                    <?php foreach ($guestTracks as $track): ?>
                        <?php
                        $author = trim((string) ($track['author_name'] ?? ''));
                        if ($author === '') {
                            $author = 'VARO SOUND';
                        }
                        ?>
                        <article class="guest-card guest-track-card">
                            <div class="guest-cover-wrap">
                                <img src="cover.php?id=<?= (int) $track['id'] ?>"
                                     alt="Обложка: <?= e((string) $track['title']) ?>"
                                     loading="lazy" decoding="async" width="240" height="240">
                                <button class="guest-card-play" type="button"
                                        data-guest-action="play"
                                        data-title="<?= e((string) $track['title']) ?>"
                                        aria-label="Слушать: <?= e((string) $track['title']) ?>">
                                    <svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor">
                                        <path d="M8 5v14l11-7z"></path>
                                    </svg>
                                </button>
                            </div>
                            <h3><?= e((string) $track['title']) ?></h3>
                            <p><?= e($author) ?></p>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>

            <section class="guest-section">
                <div class="guest-section-head">
                    <h2>Популярные исполнители</h2>
                    <button type="button" class="guest-show-all" data-guest-action="all">Показать всё</button>
                </div>
                <div class="guest-card-grid guest-card-grid--artists">
                    <?php foreach ($guestArtists as $artist): ?>
                        <article class="guest-card guest-artist-card">
                            <div class="guest-artist-avatar">
                                <?php if (!empty($artist['cover_track_id'])): ?>
                                    <img src="cover.php?id=<?= (int) $artist['cover_track_id'] ?>"
                                         alt="<?= e((string) $artist['artist_name']) ?>"
                                         loading="lazy" decoding="async" width="180" height="180">
                                <?php else: ?>
                                    <span><?= e(mb_strtoupper(mb_substr((string) $artist['artist_name'], 0, 1))) ?></span>
                                <?php endif; ?>
                            </div>
                            <h3><?= e((string) $artist['artist_name']) ?></h3>
                            <p>Исполнитель</p>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>

            <section class="guest-section">
                <div class="guest-section-head">
                    <h2>Популярные альбомы и подкасты</h2>
                    <button type="button" class="guest-show-all" data-guest-action="all">Показать всё</button>
                </div>
                <div class="guest-card-grid">
                    <?php foreach ($guestPodcasts as $podcast): ?>
                        <article class="guest-card guest-track-card">
                            <div class="guest-cover-wrap">
                                <img src="cover.php?podcast=<?= (int) $podcast['id'] ?>"
                                     alt="Обложка: <?= e((string) $podcast['title']) ?>"
                                     loading="lazy" decoding="async" width="240" height="240">
                                <button class="guest-card-play" type="button"
                                        data-guest-action="play"
                                        data-title="<?= e((string) $podcast['title']) ?>"
                                        aria-label="Слушать: <?= e((string) $podcast['title']) ?>">
                                    <svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor">
                                        <path d="M8 5v14l11-7z"></path>
                                    </svg>
                                </button>
                            </div>
                            <h3><?= e((string) $podcast['title']) ?></h3>
                            <p>Подкаст · <?= (int) $podcast['episode_count'] ?> вып.</p>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        </main>
    </div>

    <div class="guest-promo" role="region" aria-label="Предварительный просмотр">
        <div class="guest-promo-copy">
            <strong>Предварительный просмотр VARO SOUND</strong>
            <span>Зарегистрируйся, чтобы слушать музыку и подкасты без ограничений.</span>
        </div>
        <button type="button" class="guest-promo-btn" data-auth-tab="register">Зарегистрироваться</button>
    </div>

    <div class="guest-modal-overlay hidden" id="guestInstallModal">
        <div class="guest-modal" role="dialog" aria-modal="true" aria-labelledby="guestInstallTitle">
            <button class="guest-modal-close" type="button" data-guest-modal-close="guestInstallModal"
                    aria-label="Закрыть">×</button>
            <span class="guest-modal-badge">Скоро</span>
            <h2 id="guestInstallTitle">Приложение в разработке</h2>
            <p>Мы готовим мобильное приложение VARO SOUND. Пока слушай музыку в браузере —
                всё уже работает.</p>
            <button type="button" class="guest-primary-btn" data-guest-modal-close="guestInstallModal">
                Понятно
            </button>
        </div>
    </div>
</div>
