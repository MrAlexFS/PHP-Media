/**
 * Публичная витрина VARO SOUND.
 * Гость может изучать контент, но любые действия прослушивания/создания
 * ведут в модальное окно входа или регистрации.
 */
(function () {
    'use strict';

    function openAuth(tab) {
        var page = tab === 'register' ? 'register.php' : 'login.php';
        var back = window.location.pathname + window.location.search;

        if (back.indexOf('/login.php') === 0 || back.indexOf('/register.php') === 0) {
            back = '/';
        }

        window.location.href = page + '?redirect=' + encodeURIComponent(back || '/');
    }

    function isGuest() {
        return document.body.classList.contains('guest-mode');
    }

    function bindAuthTriggers() {
        document.querySelectorAll('[data-auth-tab]').forEach(function (button) {
            button.addEventListener('click', function () {
                if (!isGuest()) return;
                openAuth(button.dataset.authTab === 'register' ? 'register' : 'login');
            });
        });

        document.querySelectorAll('[data-guest-action]').forEach(function (button) {
            button.addEventListener('click', function (event) {
                event.preventDefault();
                event.stopPropagation();
                openAuth('login');
            });
        });
    }

    function bindSearch() {
        var form = document.getElementById('guestSearchForm');
        var input = document.getElementById('guestSearchInput');
        var clear = document.getElementById('guestSearchClear');

        if (!form) return;

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            openAuth('login');
        });

        if (input && clear) {
            input.addEventListener('input', function () {
                clear.classList.toggle('hidden', input.value === '');
            });

            clear.addEventListener('click', function () {
                input.value = '';
                clear.classList.add('hidden');
                input.focus();
            });
        }

        var catalog = document.getElementById('topbarCatalogBtn');
        var zone = document.querySelector('.topbar-search-zone');

        if (catalog && zone) {
            catalog.addEventListener('click', function (event) {
                event.stopPropagation();
                zone.classList.toggle('sources-open');
            });

            document.addEventListener('click', function (event) {
                if (!event.target.closest('.topbar-search-zone')) {
                    zone.classList.remove('sources-open');
                }
            });
        }
    }

    function bindInstallModal() {
        var modal = document.getElementById('guestInstallModal');
        var open = document.getElementById('guestInstallBtn');

        if (!modal) return;

        if (open) {
            open.addEventListener('click', function () {
                modal.classList.remove('hidden');
            });
        }

        modal.querySelectorAll('[data-guest-modal-close]').forEach(function (button) {
            button.addEventListener('click', function () {
                modal.classList.add('hidden');
            });
        });

        modal.addEventListener('click', function (event) {
            if (event.target === modal) modal.classList.add('hidden');
        });
    }

    function bindHome() {
        var home = document.getElementById('guestHomeBtn');
        if (home) {
            home.addEventListener('click', function () {
                window.scrollTo({ top: 0, behavior: 'smooth' });
            });
        }

        var back = document.getElementById('historyBackBtn');
        var forward = document.getElementById('historyForwardBtn');

        if (back) back.addEventListener('click', function () { window.history.back(); });
        if (forward) forward.addEventListener('click', function () { window.history.forward(); });
    }

    function bindLanguage() {
        var button = document.getElementById('guestLangBtn');
        var label = document.getElementById('guestLangLabel');
        if (!button || !label) return;

        if (window.VARO_I18N) return;

        button.addEventListener('click', function () {
            var english = label.textContent.trim() === 'English';
            label.textContent = english ? 'Русский' : 'English';
            document.documentElement.lang = english ? 'ru' : 'en';
            button.setAttribute('aria-pressed', english ? 'false' : 'true');
        });
    }

    function loadShowcase() {
        var tracksGrid = document.getElementById('guestTracksGrid');
        var artistsGrid = document.getElementById('guestArtistsGrid');
        var albumsGrid = document.getElementById('guestAlbumsGrid');

        if (!tracksGrid && !artistsGrid && !albumsGrid) return;

        var makeCover = function (url, alt) {
            var img = document.createElement('img');
            img.src = url || 'assets/img/cover-default.svg';
            img.alt = alt || '';
            img.loading = 'lazy';
            img.decoding = 'async';
            img.width = 240;
            img.height = 240;
            return img;
        };

        var makeTrackCard = function (track) {
            var card = document.createElement('article');
            card.className = 'guest-card guest-track-card';
            var wrap = document.createElement('div');
            wrap.className = 'guest-cover-wrap';
            wrap.appendChild(makeCover(track.cover, track.title || 'Обложка'));
            var play = document.createElement('button');
            play.className = 'guest-card-play';
            play.type = 'button';
            play.textContent = '▶';
            play.setAttribute('aria-label', 'Слушать: ' + (track.title || 'трек'));
            play.addEventListener('click', function () { openAuth('login'); });
            wrap.appendChild(play);
            card.appendChild(wrap);
            var title = document.createElement('h3');
            title.textContent = track.title || 'Без названия';
            var artist = document.createElement('p');
            artist.textContent = track.artist || track.sourceLabel || 'VARO SOUND';
            card.appendChild(title);
            card.appendChild(artist);
            return card;
        };

        var makeAlbumCard = function (album) {
            var card = document.createElement('article');
            card.className = 'guest-card guest-track-card';
            var wrap = document.createElement('div');
            wrap.className = 'guest-cover-wrap';
            wrap.appendChild(makeCover(album.cover, album.title || 'Альбом'));
            var play = document.createElement('button');
            play.className = 'guest-card-play';
            play.type = 'button';
            play.textContent = '▶';
            play.addEventListener('click', function () { openAuth('login'); });
            wrap.appendChild(play);
            card.appendChild(wrap);
            var title = document.createElement('h3');
            title.textContent = album.title || album.name || 'Альбом';
            var meta = document.createElement('p');
            meta.textContent = [album.artist, album.year].filter(Boolean).join(' · ') || 'Альбом';
            card.appendChild(title);
            card.appendChild(meta);
            return card;
        };

        fetch('api/public_showcase.php', { credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                var tracks = data.tracks || [];
                var artists = data.artists || [];
                var albums = data.albums || [];

                if (tracksGrid && tracks.length) {
                    tracksGrid.textContent = '';
                    tracks.slice(0, 8).forEach(function (track) {
                        tracksGrid.appendChild(makeTrackCard(track));
                    });
                }

                if (artistsGrid && artists.length) {
                    artistsGrid.textContent = '';
                    artists.slice(0, 8).forEach(function (artist) {
                        var card = document.createElement('article');
                        card.className = 'guest-card guest-artist-card';
                        var avatar = document.createElement('div');
                        avatar.className = 'guest-artist-avatar';
                        avatar.appendChild(makeCover(artist.cover, artist.name || 'Исполнитель'));
                        card.appendChild(avatar);
                        var title = document.createElement('h3');
                        title.textContent = artist.name || artist.title || 'Исполнитель';
                        var meta = document.createElement('p');
                        meta.textContent = 'Исполнитель';
                        card.appendChild(title);
                        card.appendChild(meta);
                        artistsGrid.appendChild(card);
                    });
                }

                if (albumsGrid && albums.length) {
                    albumsGrid.textContent = '';
                    albums.slice(0, 8).forEach(function (album) {
                        albumsGrid.appendChild(makeAlbumCard(album));
                    });
                }
            })
            .catch(function () {});
    }

    document.addEventListener('DOMContentLoaded', function () {
        bindAuthTriggers();
        bindSearch();
        bindInstallModal();
        bindHome();
        bindLanguage();
        loadShowcase();
    });
})();
