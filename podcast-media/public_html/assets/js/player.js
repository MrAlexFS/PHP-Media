'use strict';

/**
 * Плеер медиатеки.
 *
 * Работает только с API приложения:
 *   api/tracks.php       — каталог и поиск;
 *   api/tags.php         — фильтры;
 *   stream.php?id=...    — защищённый стриминг с Range;
 *   api/listen.php       — статистика прослушивания;
 *   api/toggle_favorite.php, api/playlists.php — коллекция и плейлисты.
 *
 * Весь текст из API выводится через textContent — без innerHTML.
 */
(function () {
    const state = {
        user: null,
        csrf: '',
        queue: [],
        index: -1,
        track: null,
        originalQueue: null,
        isShuffle: false,
        repeatMode: 'off',
        favorites: new Set(),
        dislikes: new Set(),
        view: 'search',
        yandexAvailable: null,
        yandexAccount: null,
        waveMode: false,
        wave: {
            mode: 'yandex',
            station: 'user:onyourwave',
            trackId: '',
            trackTitle: '',
            exclude: [],
            loading: false,
            total: 0,
            queue: '',
            batchId: ''
        },
        playerReady: false,
        wavesurfer: null,
        wsMetaHandler: null,
        consecutiveErrors: 0,
        saveTimer: 0,
        positionTimer: 0,
        lastSecond: -1,
        lastDurationSecond: -1,
        listenId: null,
        preloadEl: null,
        preloadedKey: '',
        pendingPodcastPlay: false,
        resetPodcastPosition: false,
        autoplayArmed: false,
        autoplayTrackKey: '',
        autoStarted: false,
        pickerTrack: null,
        currentPlaylist: null,
        podcastDetail: null
    };

    const POSITIONS_KEY = 'mediateka_positions_v1';
    const SHUFFLE_KEY = 'mediateka_player_shuffle_v1';
    const REPEAT_KEY = 'mediateka_player_repeat_v1';
    const SEARCH_DEBOUNCE = 350;
    let searchTimer = null;

    const audioEl = document.getElementById('audioPlayer');
    const appLayout = document.getElementById('appLayout');
    const bp = {
        player: document.getElementById('bottomPlayer'),
        cover: document.getElementById('bpCover'),
        title: document.getElementById('bpTitle'),
        artist: document.getElementById('bpArtist')
    };

    const views = {
        search: document.getElementById('view-search'),
        podcasts: document.getElementById('view-podcasts'),
        wave: document.getElementById('view-wave'),
        favorites: document.getElementById('view-favorites'),
        playlists: document.getElementById('view-playlists')
    };

    const navBtns = document.querySelectorAll('.nav-item[data-view]');

    // ==================== УТИЛИТЫ ====================

    function getCsrf() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        const fromMeta = meta ? meta.getAttribute('content') : '';
        state.csrf = fromMeta || state.csrf || '';
        return state.csrf;
    }

    /** Безопасный URL для img/audio: только относительный путь или https. */
    function safeMediaUrl(value, fallback) {
        const url = String(value || '').trim();
        if (url === '') return fallback || '';
        if (/^https?:\/\//i.test(url)) return url;
        if (url.startsWith('//')) return '';
        if (url.startsWith('data:')) return '';
        if (url.startsWith('javascript:')) return '';
        return url;
    }

    function trackIdentity(track) {
        if (!track) return '';
        return String(
            track.uid
            || track.id
            || track.audio
            || track.title
            || ''
        );
    }

    function cloneQueue(queue) {
        return Array.isArray(queue) ? queue.slice() : [];
    }

    function findTrackPosition(queue, key) {
        if (!Array.isArray(queue) || key === '') return -1;

        for (let i = 0; i < queue.length; i += 1) {
            if (trackIdentity(queue[i]) === key) return i;
        }

        return -1;
    }

    /** Fisher–Yates для копии массива. */
    function shuffledCopy(items) {
        const result = items.slice();

        for (let i = result.length - 1; i > 0; i -= 1) {
            const j = Math.floor(Math.random() * (i + 1));
            const tmp = result[i];
            result[i] = result[j];
            result[j] = tmp;
        }

        return result;
    }

    /**
     * Перемешивает только треки после текущей позиции.
     * Сам текущий трек и уже проигранный префикс остаются на местах.
     */
    function shuffledTail(source, currentIndex) {
        const result = source.slice();

        if (currentIndex < 0 || currentIndex >= result.length - 1) {
            return result;
        }

        for (let i = result.length - 1; i > currentIndex + 1; i -= 1) {
            const j = currentIndex + 1
                + Math.floor(Math.random() * (i - currentIndex));
            const tmp = result[i];
            result[i] = result[j];
            result[j] = tmp;
        }

        return result;
    }

    function appendQueueTracks(tracks) {
        if (!Array.isArray(tracks) || tracks.length === 0) return;

        if (!Array.isArray(state.originalQueue)) {
            state.originalQueue = state.queue.slice();
        }

        const original = tracks.slice();
        state.originalQueue = state.originalQueue.concat(original);

        const addition = state.isShuffle
            ? shuffledCopy(original)
            : original;

        state.queue = state.queue.concat(addition);
    }

    /**
     * Применяет/снимает перемешивание, не прерывая текущий звук.
     */
    function applyShuffleState() {
        if (state.queue.length === 0) return;

        const current = state.track || state.queue[state.index] || null;
        const currentKey = trackIdentity(current);

        let source = Array.isArray(state.originalQueue)
            && state.originalQueue.length > 0
            ? state.originalQueue.slice()
            : state.queue.slice();

        let currentPosition = findTrackPosition(source, currentKey);

        if (currentPosition < 0) {
            source = state.queue.slice();
            currentPosition = Math.max(
                0,
                Math.min(state.index, source.length - 1)
            );
        }

        if (state.isShuffle) {
            state.queue = shuffledTail(source, currentPosition);
            state.index = currentPosition;
            state.originalQueue = source;
        } else {
            state.queue = source;
            state.index = currentPosition >= 0 ? currentPosition : 0;
        }
    }

    function persistPlaybackModes() {
        try {
            localStorage.setItem(SHUFFLE_KEY, state.isShuffle ? '1' : '0');
            localStorage.setItem(REPEAT_KEY, state.repeatMode);
        } catch (error) {
            // localStorage может быть недоступен в приватном режиме.
        }
    }

    function syncPlaybackModeButtons() {
        const shuffleButtons = [
            document.getElementById('bpShuffle'),
            document.getElementById('waveShuffle')
        ].filter(Boolean);

        const repeatButtons = [
            document.getElementById('bpRepeat'),
            document.getElementById('waveRepeat')
        ].filter(Boolean);

        const repeatTitles = {
            off: 'Повтор: выключен',
            all: 'Повтор: вся очередь',
            one: 'Повтор: один трек'
        };

        shuffleButtons.forEach(function (button) {
            button.classList.toggle('is-active', state.isShuffle);
            button.setAttribute('aria-pressed', state.isShuffle ? 'true' : 'false');
            button.setAttribute(
                'aria-label',
                state.isShuffle ? 'Перемешать: включено' : 'Перемешать'
            );
            button.title = state.isShuffle
                ? 'Перемешать: включено'
                : 'Перемешать';
        });

        repeatButtons.forEach(function (button) {
            button.classList.toggle(
                'is-active',
                state.repeatMode !== 'off'
            );
            button.dataset.repeat = state.repeatMode;
            button.setAttribute(
                'aria-pressed',
                state.repeatMode !== 'off' ? 'true' : 'false'
            );
            button.setAttribute(
                'aria-label',
                repeatTitles[state.repeatMode] || repeatTitles.off
            );
            button.title = repeatTitles[state.repeatMode] || repeatTitles.off;
        });
    }

    function restorePlaybackModes() {
        try {
            state.isShuffle = localStorage.getItem(SHUFFLE_KEY) === '1';
            const storedRepeat = localStorage.getItem(REPEAT_KEY);

            state.repeatMode = ['off', 'all', 'one'].indexOf(storedRepeat) !== -1
                ? storedRepeat
                : 'off';
        } catch (error) {
            state.isShuffle = false;
            state.repeatMode = 'off';
        }

        syncPlaybackModeButtons();
    }

    function toggleShuffle() {
        state.isShuffle = !state.isShuffle;
        applyShuffleState();
        persistPlaybackModes();
        syncPlaybackModeButtons();

        if (state.isShuffle && state.waveMode) {
            addMoreWaveIfNeeded().catch(function () {
                // Сеть не должна мешать уже играющему треку.
            });
        }
    }

    function cycleRepeatMode() {
        const order = ['off', 'all', 'one'];
        const current = order.indexOf(state.repeatMode);

        state.repeatMode = order[(current + 1) % order.length];
        persistPlaybackModes();
        syncPlaybackModeButtons();
    }

    function restartQueue() {
        if (state.queue.length === 0) return;

        state.index = 0;
        playTrack(state.queue[0], { autoplay: true, resetPosition: true });
    }

    function renderQueuePopover() {
        const popover = document.getElementById('queuePopover');
        const list = document.getElementById('queueList');

        if (!popover || !list) return;

        list.textContent = '';

        if (state.queue.length === 0) {
            const empty = document.createElement('li');
            empty.textContent = 'Очередь пока пуста';
            list.appendChild(empty);
            return;
        }

        state.queue.forEach(function (track, index) {
            const item = document.createElement('li');
            item.classList.toggle('is-current', index === state.index);

            const number = document.createElement('span');
            number.textContent = String(index + 1).padStart(2, '0');
            number.style.flex = '0 0 24px';
            number.style.color = '#7e7e8c';

            const title = document.createElement('span');
            title.textContent = (track.title || 'Трек')
                + ' — '
                + (track.author || track.artist || 'VARO SOUND');

            item.appendChild(number);
            item.appendChild(title);
            list.appendChild(item);
        });
    }

    function toggleQueuePopover() {
        const popover = document.getElementById('queuePopover');
        if (!popover) return;

        const willOpen = popover.classList.contains('hidden');

        if (willOpen) renderQueuePopover();
        popover.classList.toggle('hidden', !willOpen);
    }

    async function api(url, options) {
        const opts = Object.assign({}, options || {});
        opts.headers = Object.assign(
            { 'X-CSRF-Token': getCsrf() },
            opts.headers || {}
        );
        if (opts.body && typeof opts.body !== 'string') {
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(opts.body);
        }
        const response = await fetch(url, opts);
        let data = null;
        try {
            data = await response.json();
        } catch (e) {
            data = null;
        }
        if (!response.ok || (data && data.status === 'error')) {
            const message = (data && (data.error || data.message)) || 'Ошибка запроса';
            const error = new Error(message);
            error.data = data;
            throw error;
        }
        return data || {};
    }

    function formatTime(seconds) {
        const total = Math.max(0, Math.floor(Number(seconds) || 0));
        const min = Math.floor(total / 60);
        const sec = total % 60;
        return min + ':' + String(sec).padStart(2, '0');
    }

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    /**
     * Динамические SEO/Open Graph метаданные для SPA-экранов.
     */
    function updateSeo(options) {
        const opts = options || {};
        const title = opts.title || 'VARO SOUND — музыка и подкасты';
        const description = opts.description
            || 'VARO SOUND — музыка и подкасты: поиск, «Моя волна», коллекция, плейлисты и подкасты.';
        const type = opts.type || 'website';
        const url = window.location.origin + window.location.pathname;
        let image = opts.image || '';

        if (image !== '') {
            try {
                image = new URL(image, window.location.href).href;
            } catch (error) {
                image = '';
            }
        }

        document.title = title;

        const setMeta = function (selector, value) {
            const node = document.querySelector(selector);
            if (node) node.setAttribute('content', value);
        };

        setMeta('meta[name="description"]', description);
        setMeta('meta[property="og:title"]', title);
        setMeta('meta[property="og:description"]', description);
        setMeta('meta[property="og:type"]', type);
        setMeta('meta[property="og:url"]', url);
        setMeta('meta[name="twitter:title"]', title);
        setMeta('meta[name="twitter:description"]', description);

        if (image !== '') {
            setMeta('meta[property="og:image"]', image);
            setMeta('meta[name="twitter:image"]', image);
        }

        const canonical = document.querySelector('link[rel="canonical"]');
        if (canonical) canonical.setAttribute('href', url);

        let script = document.getElementById('dynamic-jsonld');

        if (!script) {
            script = document.createElement('script');
            script.type = 'application/ld+json';
            script.id = 'dynamic-jsonld';
            document.head.appendChild(script);
        }

        script.textContent = JSON.stringify(opts.jsonLd || {
            '@context': 'https://schema.org',
            '@type': 'WebApplication',
            name: 'VARO SOUND',
            description: description,
            url: url,
            applicationCategory: 'MultimediaApplication',
            inLanguage: 'ru'
        });
    }

    function updateSeoForView(name) {
        const pages = {
            search: ['Поиск — VARO SOUND', 'Поиск треков, подкастов, альбомов и исполнителей.'],
            podcasts: ['Подкасты — VARO SOUND', 'Популярные подкасты и выпуски в Медиатеке.'],
            wave: ['Моя волна — VARO SOUND', 'Персональный поток музыки в Медиатеке.'],
            favorites: ['Коллекция — VARO SOUND', 'Избранные треки и выпуски в Медиатеке.'],
            playlists: ['Плейлисты — VARO SOUND', 'Личные плейлисты и сохранённая музыка.']
        };
        const page = pages[name] || pages.search;

        updateSeo({
            title: page[0],
            description: page[1],
            type: 'website'
        });
    }
    /**
     * Обложки: ленивая загрузка и асинхронное декодирование.
     */
    function coverImage() {
        const img = document.createElement('img');
        img.alt = 'Обложка';
        img.loading = 'lazy';
        img.decoding = 'async';
        return img;
    }

    // ==================== ЯНДЕКС.МУЗЫКА: УТИЛИТЫ ====================

    function isYandexTrack(track) {
        return !!track && (track.source === 'yandex'
            || String(track.uid || '').startsWith('ya_')
            || String(track.trackId || '') !== '' && String(track.id || '').startsWith('ya_'));
    }

    function yandexTrackId(track) {
        if (!track) return '';
        if (track.trackId) return String(track.trackId);

        const match = /^ya_(\d+)$/.exec(String(track.uid || track.id || ''));

        return match ? match[1] : '';
    }

    /**
     * Запрос к серверному API Яндекс.Музыки.
     * Токен на фронтенд не попадает.
     */
    async function apiYandex(action, params, options) {
        const opts = Object.assign({}, options || {});
        const payload = params || {};

        let url = 'api/yandex.php';

        if ((opts.method || 'GET') === 'GET') {
            const query = new URLSearchParams();
            query.set('action', action);

            Object.keys(payload).forEach(function (key) {
                const value = payload[key];

                if (value !== undefined && value !== null && value !== '') {
                    query.set(key, String(value));
                }
            });

            url += '?' + query.toString();
        } else {
            opts.method = 'POST';
            opts.body = Object.assign({ action: action }, payload);
        }

        try {
            return await api(url, opts);
        } catch (error) {
            if (error && error.data && error.data.code === 'token_missing') {
                state.yandexAvailable = false;
            }

            throw error;
        }
    }

    function yandexCover(track, size) {
        if (!track) return 'assets/img/cover-default.svg';

        if (size === 'large' && track.coverLarge) {
            return safeMediaUrl(track.coverLarge, 'assets/img/cover-default.svg');
        }

        if (size === 'small' && track.coverSmall) {
            return safeMediaUrl(track.coverSmall, 'assets/img/cover-default.svg');
        }

        return safeMediaUrl(track.cover, 'assets/img/cover-default.svg');
    }

    function formatDuration(seconds) {
        const total = Math.max(0, Math.floor(Number(seconds) || 0));

        if (total >= 3600) {
            const hours = Math.floor(total / 3600);
            const minutes = Math.floor((total % 3600) / 60);

            return hours + ' ч ' + minutes + ' мин';
        }

        return formatTime(total);
    }

    // ==================== ПОЗИЦИИ ПРОСЛУШИВАНИЯ ====================

    function readPositions() {
        try {
            const raw = localStorage.getItem(POSITIONS_KEY);
            const parsed = raw ? JSON.parse(raw) : {};

            return parsed && typeof parsed === 'object' ? parsed : {};
        } catch (error) {
            return {};
        }
    }

    function positionKey(track) {
        if (!track) return '';

        return isYandexTrack(track)
            ? 'ya:' + yandexTrackId(track)
            : 'local:' + String(track.id);
    }

    function getSavedPosition(track) {
        // Позицию запоминаем только для подкастов и длинных выпусков.
        if (!track || !isPodcastTrack(track)) {
            return 0;
        }

        const positions = readPositions();
        const value = Number(positions[positionKey(track)] || 0);

        return Number.isFinite(value) && value > 3 ? value : 0;
    }

    function savePosition(track, seconds) {
        if (!track || !isPodcastTrack(track)) return;
        if (!Number.isFinite(seconds) || seconds < 3) return;

        const positions = readPositions();
        const key = positionKey(track);

        if (state.track && audioEl.duration && seconds >= audioEl.duration - 10) {
            delete positions[key];
        } else {
            positions[key] = Math.floor(seconds);
        }

        try {
            localStorage.setItem(POSITIONS_KEY, JSON.stringify(positions));
        } catch (error) {
            // Переполнение localStorage не должно ломать плеер.
        }
    }

    /** Числовой id трека из БД (для статистики и волны). */
    function trackNumericId(track) {
        if (!track) return null;

        const match = /^db_(\d+)$/.exec(String(track.uid || ''));

        if (match) return Number(match[1]);

        const numeric = Number(track.id);

        return Number.isInteger(numeric) && numeric > 0 ? numeric : null;
    }

    /** Безопасное имя файла для скачивания. */
    function safeFileName(value) {
        return String(value || '')
            .replace(/[\\/:*?"<>|]+/g, ' ')
            .replace(/\s+/g, ' ')
            .trim()
            .slice(0, 120);
    }

    function downloadUrlFor(track) {
        if (track.download) return track.download;

        const audio = String(track.audio || '');
        const match = /stream\.php\?id=(\d+)/.exec(audio);

        if (match) return 'download.php?id=' + match[1];

        if (audio === '') return '';

        return audio + (audio.includes('?') ? '&' : '?') + 'dl=1';
    }

    /**
     * Скачивание с индикацией: во время загрузки крутится белый спиннер,
     * после успеха иконка становится золотистой.
     */
    async function downloadTrack(track, button) {
        if (!button || button.classList.contains('is-loading')) {
            return;
        }

        const url = downloadUrlFor(track);

        if (url === '') return;

        // Повторное скачивание: снова показываем загрузку.
        button.classList.remove('is-done');
        button.classList.add('is-loading');
        button.title = 'Скачиваем...';

        try {
            const response = await fetch(url, { credentials: 'same-origin' });

            if (!response.ok) {
                throw new Error('Сервер вернул ' + response.status);
            }

            const blob = await response.blob();

            if (blob.size === 0) {
                throw new Error('Пустой файл');
            }

            const disposition = response.headers.get('Content-Disposition') || '';
            const type = blob.type || 'audio/mpeg';
            const extension = type.includes('wav')
                ? 'wav'
                : type.includes('ogg')
                    ? 'ogg'
                    : type.includes('mp4') || type.includes('m4a')
                        ? 'm4a'
                        : 'mp3';

            let fileName = '';

            const encoded = /filename\*=UTF-8''([^;]+)/i.exec(disposition);

            if (encoded) {
                try {
                    fileName = decodeURIComponent(encoded[1]);
                } catch (error) {
                    fileName = '';
                }
            }

            if (fileName === '') {
                fileName = safeFileName(
                    (track.author || 'VARO SOUND') + ' - ' + (track.title || 'трек')
                ) + '.' + extension;
            }

            const objectUrl = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = objectUrl;
            link.download = fileName;
            link.style.display = 'none';
            document.body.appendChild(link);
            link.click();
            link.remove();

            setTimeout(function () {
                URL.revokeObjectURL(objectUrl);
            }, 10000);

            button.classList.remove('is-loading');
            button.classList.add('is-done');
            button.title = 'Скачано';
        } catch (error) {
            button.classList.remove('is-loading');
            button.title = 'Ошибка скачивания: ' + error.message;

            setTimeout(function () {
                button.title = 'Скачать';
            }, 4000);
        }
    }

    // ==================== НАВИГАЦИЯ ====================

    function switchView(name) {
        Object.keys(views).forEach(function (key) {
            if (views[key]) views[key].classList.add('hidden');
        });
        navBtns.forEach(function (btn) {
            btn.classList.toggle('active', btn.dataset.view === name);
        });

        if (views[name]) views[name].classList.remove('hidden');
        state.view = name;
        updateSeoForView(name);

        // Визуализатор работает только на экране «Моя волна».
        if (window.WaveVisualizer) {
            if (name === 'wave') {
                window.WaveVisualizer.start();
            } else {
                window.WaveVisualizer.stop();
            }
        }

        if (name === 'wave') {
            bp.player.classList.add('hidden');
            appLayout.classList.remove('has-bottom-player');
        } else if (state.track) {
            bp.player.classList.remove('hidden');
            appLayout.classList.add('has-bottom-player');
        }

        if (name === 'search') runSearch();
        if (name === 'podcasts') loadPodcastsView();
        if (name === 'wave') {
            if (!state.track) {
                // Нет активного трека — запускаем обычную волну.
                state.wave.station = 'user:onyourwave';
                state.wave.trackId = '';
                state.wave.trackTitle = '';
                updateWaveTrackChip();
                loadWave(true);
            } else if (!state.waveMode) {
                // Играет трек из поиска/альбома — подхватываем его без паузы.
                adoptCurrentTrackIntoWave();
            } else if (state.queue.length === 0) {
                loadWave(false);
            }
        }
        if (name === 'favorites') loadFavorites();
        if (name === 'playlists') loadPlaylists();
    }

    navBtns.forEach(function (btn) {
        btn.addEventListener('click', function () {
            switchView(btn.dataset.view);
        });
    });

    // ==================== ОТРИСОВКА СПИСКА ====================

    function renderTrackRows(container, tracks) {
        container.textContent = '';

        const fragment = document.createDocumentFragment();

        tracks.forEach(function (track, index) {
            const row = renderTrackRow(track, index, tracks);
            row._trackData = track;
            row._queueData = tracks;
            row._queueIndex = index;
            fragment.appendChild(row);
        });

        container.appendChild(fragment);
    }

    function renderTrackRow(track, index, queue) {
        const isYa = isYandexTrack(track);
        const row = el('div', 'track-row');
        const rowUid = String(track.uid || track.id);

        row.dataset.trackId = String(track.id);
        row.dataset.uid = rowUid;
        row.tabIndex = 0;

        const cover = coverImage();
        cover.alt = 'Обложка: ' + (track.title || 'трек');
        cover.loading = 'lazy';
        cover.src = safeMediaUrl(
            track.coverSmall || track.cover,
            'assets/img/cover-default.svg'
        );
        cover.addEventListener('error', function () {
            cover.src = 'assets/img/cover-default.svg';
        });
        row.appendChild(cover);

        const info = el('div', 'track-row-info');
        info.appendChild(el('div', 'track-row-title', track.title || 'Без названия'));

        const artistName = track.author || track.artist || 'VARO SOUND';
        const artistLine = el('div', 'track-row-artist', artistName);
        info.appendChild(artistLine);

        const albumLine = track.album || track.podcast;

        if (isYa && albumLine && albumLine !== track.title) {
            info.appendChild(el('div', 'track-row-album', albumLine));
        }

        if (isYa && track.description) {
            const description = String(track.description).trim();

            if (description !== '') {
                info.appendChild(el(
                    'div',
                    'track-row-desc',
                    description.length > 150
                        ? description.slice(0, 150) + '…'
                        : description
                ));
            }
        }

        const tagsWrap = el('div', 'track-row-tags');

        if (isYa) {
            if (track.explicit) {
                tagsWrap.appendChild(el('span', 'tag-mini tag-explicit', 'Explicit'));
            }

            if (track.pubDate) {
                const date = new Date(track.pubDate);
                tagsWrap.appendChild(el(
                    'span',
                    'tag-mini',
                    isNaN(date.getTime()) ? '' : date.toLocaleDateString('ru-RU')
                ));
            }
        }

        if (Array.isArray(track.tags) && track.tags.length > 0) {
            track.tags.slice(0, 5).forEach(function (tag) {
                tagsWrap.appendChild(el('span', 'tag-mini', tag));
            });
        }

        if (tagsWrap.childElementCount > 0) {
            info.appendChild(tagsWrap);
        }

        row.appendChild(info);

        row.appendChild(el(
            'div',
            'track-row-duration',
            formatDuration(track.duration || 0)
        ));

        if (typeof track.plays === 'number' && track.plays > 0) {
            row.appendChild(el('div', 'track-row-plays', '▶ ' + track.plays));
        }

        // Кнопка «в коллекцию».
        const favBtn = el('button', 'list-fav-btn');
        favBtn.type = 'button';
        favBtn.title = 'Добавить в коллекцию';
        const favId = track.uid || ('db_' + track.id);
        favBtn.dataset.uid = favId;
        favBtn.dataset.trackAction = 'favorite';
        const isFav = state.favorites.has(favId);
        favBtn.textContent = isFav ? '♥' : '♡';
        favBtn.classList.toggle('is-fav', isFav);
        row.appendChild(favBtn);

        // Кнопка «скачать» — между сердцем и плюсом.
        const downloadBtn = el('button', 'list-dl-btn');
        downloadBtn.type = 'button';
        downloadBtn.title = 'Скачать';
        downloadBtn.setAttribute('aria-label', 'Скачать трек');
        downloadBtn.dataset.trackAction = 'download';
        downloadBtn.innerHTML = '<span class="dl-spinner" aria-hidden="true"></span>'
            + '<svg class="dl-icon" viewBox="0 0 24 24" width="18" height="18" fill="none"'
            + ' stroke="currentColor" stroke-width="2" stroke-linecap="round"'
            + ' stroke-linejoin="round">'
            + '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>'
            + '<polyline points="7 10 12 15 17 10"/>'
            + '<line x1="12" y1="15" x2="12" y2="3"/>'
            + '</svg>';
        row.appendChild(downloadBtn);

        // Кнопка «в плейлист».
        const addBtn = el('button', 'list-add-btn', '＋');
        addBtn.type = 'button';
        addBtn.title = 'Добавить в плейлист';
        addBtn.dataset.trackAction = 'playlist';
        row.appendChild(addBtn);

        // Ссылка на редактирование для редактора/администратора.
        if (track.canManage) {
            const editLink = el('a', 'list-edit-link', '✎');
            editLink.href = 'admin/tracks.php?edit=' + encodeURIComponent(track.id);
            editLink.title = 'Редактировать материал';
            editLink.dataset.trackAction = 'edit';
            row.appendChild(editLink);
        }

        if (state.track && String(state.track.uid || state.track.id) === rowUid) {
            row.classList.add('is-playing');
        }

        return row;
    }

    function markPlayingRow() {
        const currentUid = state.track
            ? String(state.track.uid || state.track.id)
            : '';

        document.querySelectorAll('.track-row').forEach(function (row) {
            row.classList.toggle(
                'is-playing',
                currentUid !== '' && row.dataset.uid === currentUid
            );
        });
    }

    // ==================== ПОИСК ЯНДЕКС.МУЗЫКИ ====================

    function scheduleSearch() {
        window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(runSearch, SEARCH_DEBOUNCE);
    }

    function runSearch() {
        const input = document.getElementById('q');
        const query = input ? input.value.trim() : '';
        const clearBtn = document.getElementById('searchClear');

        if (clearBtn) clearBtn.classList.toggle('hidden', query === '');

        yandexSearch(query);
    }

    async function yandexSearch(query) {
        const results = document.getElementById('yandexSearchResults');
        const detail = document.getElementById('yandexDetail');
        const hint = document.getElementById('yandexSearchHint');
        const errorBox = document.getElementById('yandexSearchError');

        if (!results) return;

        detail.classList.add('hidden');
        results.classList.remove('hidden');
        errorBox.textContent = '';
        results.textContent = '';

        if (query === '') {
            hint.classList.remove('hidden');
            hint.textContent = state.yandexAvailable === false
                ? 'Сервис не подключён: добавьте OAuth-токен в студии.'
                : 'Начните вводить название — поиск идёт по трекам, подкастам, выпускам, альбомам и исполнителям Яндекс.Музыки.';
            return;
        }

        hint.classList.add('hidden');
        results.appendChild(el('div', 'yx-loading', 'Ищем в Яндекс.Музыке...'));

        try {
            const data = await apiYandex('search', { q: query });
            state.yandexAvailable = true;
            renderYandexResults(data);
        } catch (error) {
            results.textContent = '';
            errorBox.textContent = error.message || 'Не удалось выполнить поиск.';
        }
    }

    function renderYandexResults(data) {
        const results = document.getElementById('yandexSearchResults');
        results.textContent = '';

        const fragment = document.createDocumentFragment();
        const best = data.best;
        const tracks = data.tracks || [];
        const episodes = data.episodes || [];
        const podcasts = data.podcasts || [];
        const albums = data.albums || [];
        const artists = data.artists || [];

        if (best) {
            fragment.appendChild(buildBestCard(best, data.text || ''));
        }

        // Порядок секций: Лучший результат → Исполнители → Альбомы →
        // Треки → Подкасты → Выпуски. Пустые секции не выводятся.
        if (artists.length > 0) {
            fragment.appendChild(buildYandexCardSection('Исполнители', artists));
        }

        if (albums.length > 0) {
            fragment.appendChild(buildYandexCardSection('Альбомы', albums));
        }

        if (tracks.length > 0) {
            fragment.appendChild(buildYandexTrackSection('Треки', tracks));
        }

        if (podcasts.length > 0) {
            fragment.appendChild(buildYandexCardSection('Подкасты', podcasts));
        }

        if (episodes.length > 0) {
            fragment.appendChild(buildYandexTrackSection('Выпуски подкастов', episodes));
        }

        if (fragment.childElementCount === 0) {
            fragment.appendChild(el('p', 'muted', 'Ничего не найдено.'));
        }

        results.appendChild(fragment);

        if (data.text) {
            updateSeo({
                title: 'Поиск: ' + data.text + ' — VARO SOUND',
                description: 'Результаты поиска «' + data.text
                    + '»: треки, альбомы, исполнители и подкасты.',
                type: 'website'
            });
        }
    }

    function buildBestCard(item, query) {
        const best = el('button', 'yx-best');
        best.type = 'button';

        const cover = coverImage();
        cover.alt = 'Обложка: ' + (item.title || item.name || 'результат');
        cover.src = safeMediaUrl(item.cover, 'assets/img/cover-default.svg');
        best.appendChild(cover);

        const info = el('div', 'yx-best-info');
        info.appendChild(el('div', 'yx-best-label', 'Лучший результат'));
        info.appendChild(el('div', 'yx-best-title', item.title || item.name || query));

        const meta = [item.artist || item.name || '', item.album || '']
            .filter(function (value) {
                return value && value !== item.title;
            })
            .join(' · ');

        info.appendChild(el('div', 'yx-best-meta', meta || ''));
        best.appendChild(info);

        best.addEventListener('click', function () {
            if (item.type === 'track') {
                playQueue([item], 0);
            } else if (item.type === 'artist') {
                openYandexArtist(item.id, item);
            } else if (item.type === 'album') {
                openYandexAlbum(item.id, item);
            } else if (item.type === 'podcast') {
                openYandexPodcast(item.id, item);
            }
        });

        return best;
    }

    function buildYandexTrackSection(title, tracks) {
        const section = el('section', 'yx-section');
        section.appendChild(el('h3', 'yx-section-title', title));

        const list = el('div', 'track-list-view');
        renderTrackRows(list, tracks);
        section.appendChild(list);

        return section;
    }

    function buildYandexCardSection(title, items) {
        const section = el('section', 'yx-section');
        section.appendChild(el('h3', 'yx-section-title', title));

        const row = el('div', 'yx-cards');

        const fragment = document.createDocumentFragment();

        items.forEach(function (item) {
            const card = el('button', 'yx-card');
            card.type = 'button';

            const img = coverImage();
            img.src = safeMediaUrl(item.coverSmall || item.cover, 'assets/img/cover-default.svg');
            card.appendChild(img);

            card.appendChild(el(
                'div',
                'yx-card-title',
                item.title || item.name || ''
            ));

            const metaParts = [];

            if (item.artist && item.artist !== item.title) {
                metaParts.push(item.artist);
            }

            if (item.type === 'podcast') {
                metaParts.push((item.trackCount || 0) + ' выпусков');
            } else if (item.type === 'album') {
                metaParts.push((item.year || '') + '');
            } else if (item.type === 'artist') {
                metaParts.push('исполнитель');
            }

            card.appendChild(el(
                'div',
                'yx-card-meta',
                metaParts.filter(Boolean).join(' · ')
            ));

            card._yxItem = item;
            fragment.appendChild(card);
        });

        row.appendChild(fragment);

        row.appendChild(fragment);

        section.appendChild(row);

        return section;
    }

    async function openYandexAlbum(albumId, preloaded) {
        await openYandexCollection(
            'album',
            albumId,
            preloaded,
            'Альбом'
        );
    }

    async function openYandexPodcast(albumId, preloaded) {
        await openYandexCollection(
            'podcast',
            albumId,
            preloaded,
            'Подкаст'
        );
    }

    async function openYandexCollection(kind, albumId, preloaded, label) {
        const detail = document.getElementById('yandexDetail');
        const results = document.getElementById('yandexSearchResults');

        results.classList.add('hidden');
        detail.classList.remove('hidden');
        detail.textContent = '';

        const back = el('button', 'btn btn-secondary', '← Назад к поиску');
        back.type = 'button';
        back.addEventListener('click', function () {
            detail.classList.add('hidden');
            results.classList.remove('hidden');
        });
        detail.appendChild(back);

        const loading = el('div', 'yx-loading', 'Загружаем ' + label.toLowerCase() + '...');
        detail.appendChild(loading);

        try {
            const data = await apiYandex(
                kind === 'podcast' ? 'podcast' : 'album',
                { id: albumId }
            );

            const album = data.album || {};
            const tracks = album.episodes || [];
            const collectionTitle = album.title
                || (preloaded && (preloaded.title || preloaded.name))
                || label;

            updateSeo({
                title: collectionTitle + ' — ' + label + ' — VARO SOUND',
                description: (album.description
                    || (label + ' «' + collectionTitle + '» в Медиатеке'))
                    .slice(0, 300),
                type: 'website',
                image: album.cover || ''
            });

            const head = el('div', 'playlist-detail-head');
            const cover = coverImage();
            cover.alt = 'Обложка';
            cover.className = 'podcast-detail-cover';
            cover.src = safeMediaUrl(
                album.cover || (preloaded && preloaded.cover),
                'assets/img/cover-default.svg'
            );
            head.appendChild(cover);

            const info = el('div', '');
            info.appendChild(el('h2', '', album.title || (preloaded && preloaded.title) || label));
            info.appendChild(el(
                'p',
                'page-subtitle',
                [
                    album.artist || '',
                    tracks.length + ' треков',
                    album.year || ''
                ].filter(Boolean).join(' · ')
            ));
            head.appendChild(info);

            const actions = el('div', 'playlist-detail-actions');
            const playAll = el('button', 'btn', 'Слушать');
            playAll.type = 'button';
            playAll.addEventListener('click', function () {
                if (tracks.length > 0) playQueue(tracks, 0);
            });
            actions.appendChild(playAll);
            head.appendChild(actions);

            detail.replaceChild(head, loading);

            if (album.description) {
                detail.appendChild(el('p', 'podcast-description', album.description));
            }

            const list = el('div', 'track-list-view');
            renderTrackRows(list, tracks);
            detail.appendChild(list);

            if (tracks.length === 0) {
                detail.appendChild(el('p', 'muted', 'Список пуст.'));
            }
        } catch (error) {
            loading.textContent = error.message || 'Не удалось загрузить материалы.';
        }
    }

    async function openYandexArtist(artistId, preloaded) {
        const detail = document.getElementById('yandexDetail');
        const results = document.getElementById('yandexSearchResults');

        results.classList.add('hidden');
        detail.classList.remove('hidden');
        detail.textContent = '';

        const back = el('button', 'btn btn-secondary', '← Назад к поиску');
        back.type = 'button';
        back.addEventListener('click', function () {
            detail.classList.add('hidden');
            results.classList.remove('hidden');
        });
        detail.appendChild(back);

        const loading = el('div', 'yx-loading', 'Загружаем исполнителя...');
        detail.appendChild(loading);

        try {
            const data = await apiYandex('artist', { id: artistId });
            const tracks = data.tracks || [];

            const head = el('div', 'playlist-detail-head');
            const cover = coverImage();
            cover.alt = 'Обложка';
            cover.className = 'podcast-detail-cover';
            cover.src = safeMediaUrl(
                (preloaded && preloaded.cover) || (tracks[0] && tracks[0].cover),
                'assets/img/cover-default.svg'
            );
            head.appendChild(cover);

            const info = el('div', '');
            info.appendChild(el('h2', '', (preloaded && preloaded.name) || 'Исполнитель'));
            info.appendChild(el('p', 'page-subtitle', tracks.length + ' треков'));
            head.appendChild(info);
            detail.replaceChild(head, loading);

            const list = el('div', 'track-list-view');
            renderTrackRows(list, tracks);
            detail.appendChild(list);

            if (tracks.length === 0) {
                detail.appendChild(el('p', 'muted', 'У исполнителя нет доступных треков.'));
            }
        } catch (error) {
            loading.textContent = error.message || 'Не удалось загрузить исполнителя.';
        }
    }

    // ==================== ВОСПРОИЗВЕДЕНИЕ ====================

    /**
     * Подкаст или длинный выпуск: для них WaveSurfer не используем,
     * чтобы не декодировать 30–120 минут аудио в браузере.
     */
    function isPodcastTrack(track) {
        if (!track) return false;

        if (track.isPodcast === true) return true;

        const type = String(track.type || '').toLowerCase();

        if (type === 'podcast' || type === 'podcast_episode'
            || type === 'podcast-episode' || type === 'episode') {
            return true;
        }

        // Страховка по длительности: всё, что длиннее 20 минут,
        // считаем подкастом/длинным выпуском.
        return Number(track.duration || 0) > 1200;
    }

    function trackKey(track) {
        return track ? String(track.uid || track.id || '') : '';
    }

    function disarmAutoplayRecovery() {
        if (state.autoplayRetry) {
            ['pointerdown', 'keydown', 'click'].forEach(function (eventName) {
                document.removeEventListener(eventName, state.autoplayRetry);
            });
        }

        state.autoplayRetry = null;
        state.autoplayArmed = false;
        state.autoplayTrackKey = '';
    }

    /**
     * Если браузер запретил autoplay, ждём первое действие пользователя
     * и запускаем уже загруженный трек без перезагрузки и сброса позиции.
     */
    function armAutoplayRecovery() {
        if (!state.track) return;

        const key = trackKey(state.track);

        if (state.autoplayArmed && state.autoplayTrackKey === key) return;

        disarmAutoplayRecovery();

        state.autoplayArmed = true;
        state.autoplayTrackKey = key;

        const retry = function () {
            disarmAutoplayRecovery();

            // Даём обработаться клику по новому треку: если трек успел
            // смениться, старый запускать нельзя.
            window.setTimeout(function () {
                if (!state.track || trackKey(state.track) !== key) return;
                if (!audioEl.paused) return;

                audioEl.play().catch(function (error) {
                    handlePlayFailure(error);
                });
            }, 0);
        };

        state.autoplayRetry = retry;

        ['pointerdown', 'keydown', 'click'].forEach(function (eventName) {
            document.addEventListener(eventName, retry, {
                once: true,
                passive: true
            });
        });
    }

    function handlePlayFailure(error) {
        if (error && error.name === 'AbortError') return;

        if (error && error.name === 'NotAllowedError') {
            setPlayState(false);
            armAutoplayRecovery();
            return;
        }

        console.warn('Playback:', error && error.message);
    }

    function ensureWaveSurfer() {
        if (state.wavesurfer !== null) return state.wavesurfer;
        if (typeof window.WaveSurfer === 'undefined') return null;

        const container = document.getElementById('waveform');
        if (!container) return null;

        // Чистим возможные остатки предыдущего экземпляра.
        container.textContent = '';

        state.wavesurfer = window.WaveSurfer.create({
            container: '#waveform',
            waveColor: '#2f7f58',
            progressColor: '#7ee2a8',
            cursorColor: '#7ee2a8',
            cursorWidth: 2,
            barWidth: 2,
            barGap: 3,
            barRadius: 2,
            height: 34,
            media: audioEl,
            normalize: true
            // URL не передаём: аудио уже играет через наш <audio>.
        });

        state.wavesurfer.on('error', function (error) {
            if (String(error && error.name) === 'AbortError') return;

            // Ошибка декодирования волны не должна прерывать музыку.
            console.warn('WaveSurfer waveform:', error && error.message);
        });

        // Источником управляет плеер. WaveSurfer нужен только для
        // отрисовки волны и не должен подменять src на blob.
        if (typeof state.wavesurfer.setSrc === 'function') {
            state.wavesurfer.setSrc = function () {};
        }

        return state.wavesurfer;
    }

    /** Освобождает память при переходе на подкаст. */
    function destroyWaveSurfer() {
        if (state.wsMetaHandler) {
            audioEl.removeEventListener('loadedmetadata', state.wsMetaHandler);
            state.wsMetaHandler = null;
        }

        if (!state.wavesurfer) return;

        try {
            if (typeof state.wavesurfer.unAll === 'function') {
                state.wavesurfer.unAll();
            }

            state.wavesurfer.destroy();
        } catch (error) {
            console.warn('WaveSurfer destroy:', error && error.message);
        }

        state.wavesurfer = null;
    }

    /**
     * Переключает нижний плеер между волной (музыка) и лёгким
     * ползунком (подкасты).
     */
    function setPlayerProgressMode(isPodcast) {
        const waveform = document.getElementById('waveform');
        const fallback = document.getElementById('bpSeekFallback');

        if (waveform) waveform.classList.toggle('hidden', isPodcast);
        if (fallback) fallback.classList.toggle('hidden', !isPodcast);
    }

    function playMusicWithWaveform(src, track, autoplay) {
        setPlayerProgressMode(false);

        audioEl.pause();
        destroyWaveSurfer();

        // Сбрасываем старый источник до создания WaveSurfer, чтобы он
        // не начал автоматически загружать предыдущий трек.
        audioEl.removeAttribute('src');

        try {
            audioEl.load();
        } catch (error) {
            // ignore
        }

        ensureWaveSurfer();

        // Сначала источник и позиция, только потом play().
        audioEl.src = src;

        try {
            audioEl.currentTime = 0;
        } catch (error) {
            // до загрузки метаданных браузер может запретить seek
        }

        if (autoplay) {
            audioEl.play().catch(function (error) {
                handlePlayFailure(error);
            });
        }

        const instance = state.wavesurfer;

        if (!instance) return;

        const expectedSrc = audioEl.src;

        const loadWaveform = function () {
            if (state.wavesurfer !== instance || state.track !== track) return;

            // Берём именно то значение, с которым WaveSurfer сравнивает src
            // в setSrc(): это гарантирует, что он не заменит поток на blob.
            const currentSrc = (typeof instance.getSrc === 'function'
                ? instance.getSrc()
                : '') || audioEl.currentSrc || expectedSrc;

            if (!currentSrc) return;

            instance.load(currentSrc).catch(function (error) {
                if (String(error && error.name) === 'AbortError') return;
                console.warn('WaveSurfer load:', error && error.message);
            });
        };

        if (audioEl.readyState >= 1) {
            loadWaveform();
        } else {
            const onMetadata = function () {
                audioEl.removeEventListener('loadedmetadata', onMetadata);
                state.wsMetaHandler = null;
                loadWaveform();
            };

            state.wsMetaHandler = onMetadata;
            audioEl.addEventListener('loadedmetadata', onMetadata, { once: true });
        }
    }

    function playPodcastWithRange(src, track, autoplay, resetPosition) {
        // Волну уничтожаем: длинные файлы не декодируем.
        destroyWaveSurfer();
        setPlayerProgressMode(true);

        state.resetPodcastPosition = Boolean(resetPosition);
        audioEl.pause();

        let absolute = src;

        try {
            absolute = new URL(src, window.location.href).href;
        } catch (error) {
            // ignore
        }

        const sameSource = audioEl.currentSrc !== ''
            && audioEl.currentSrc === absolute;

        if (sameSource && audioEl.readyState >= 1) {
            const saved = resetPosition ? 0 : getSavedPosition(track);

            try {
                audioEl.currentTime = saved;
            } catch (error) {
                // ignore
            }

            state.pendingPodcastPlay = false;
            state.resetPodcastPosition = false;

            if (autoplay) {
                audioEl.play().catch(function (error) {
                    handlePlayFailure(error);
                });
            }

            return;
        }

        audioEl.src = src;
        state.pendingPodcastPlay = Boolean(autoplay);
    }

    function playQueue(queue, index) {
        if (!Array.isArray(queue) || index < 0 || index >= queue.length) return;

        const source = queue.slice();

        state.originalQueue = source.slice();
        state.queue = state.isShuffle
            ? shuffledTail(source, index)
            : source;
        state.index = index;
        state.waveMode = state.view === 'wave';
        playTrack(state.queue[index], { autoplay: true });
    }

    function feedbackEnabled() {
        return state.waveMode
            && state.wave.mode === 'yandex'
            && state.yandexAvailable !== false;
    }

    /**
     * Событие обучения «Моей волны» (ротор Яндекса).
     */
    function sendRotorFeedback(type, track, playedSeconds, endSeconds) {
        if (!feedbackEnabled() || !isYandexTrack(track)) return;

        const trackId = yandexTrackId(track);

        if (trackId === '') return;

        const payload = {
            type: type,
            trackId: trackId,
            totalPlayedSeconds: Math.max(0, Math.floor(Number(playedSeconds) || 0)),
            endPositionSeconds: Math.max(
                0,
                Math.floor(Number(endSeconds === undefined ? playedSeconds : endSeconds) || 0)
            ),
            station: state.wave.station || 'user:onyourwave'
        };

        if (state.wave.batchId) {
            payload.batchId = state.wave.batchId;
        }

        apiYandex('feedback', payload, { method: 'POST' }).catch(function () {
            // Обратная связь не должна ломать воспроизведение.
        });
    }

    function currentPlayedSeconds() {
        return Number.isFinite(audioEl.currentTime) ? audioEl.currentTime : 0;
    }

    /**
     * Обновляет карточку «сейчас играет» в волне и нижнем плеере,
     * не запуская воспроизведение заново.
     */
    function syncNowPlayingUi(track) {
        if (!track) return;

        const artist = track.author || track.artist || 'Неизвестный исполнитель';

        document.getElementById('waveArtistText').textContent = artist;
        document.getElementById('waveTitleText').textContent = track.title || '';

        const waveCover = document.getElementById('waveCover');

        if (waveCover) {
            waveCover.src = yandexCover(track, 'medium');
            waveCover.alt = track.title
                ? 'Обложка: ' + track.title
                : 'Обложка трека';
        }

        bp.cover.src = safeMediaUrl(track.cover, 'assets/img/cover-default.svg');
        bp.cover.alt = track.title
            ? 'Обложка: ' + track.title
            : 'Обложка трека';
        bp.title.textContent = track.title || '';
        bp.artist.textContent = artist;

        updateFavoriteButtons();
        markPlayingRow();

        const seoImage = /^(https?:|assets\/)/.test(String(track.cover || ''))
            ? track.cover
            : (track.coverLarge || '');
        const isPodcast = isPodcastTrack(track);

        updateSeo({
            title: (track.title || 'Трек') + ' — ' + artist + ' — VARO SOUND',
            description: (isPodcast ? 'Выпуск подкаста' : 'Трек')
                + ' «' + (track.title || '') + '» — ' + artist + '.',
            type: isPodcast ? 'website' : 'music.song',
            image: seoImage,
            jsonLd: isPodcast ? {
                '@context': 'https://schema.org',
                '@type': 'PodcastEpisode',
                name: track.title || '',
                partOfSeries: {
                    '@type': 'PodcastSeries',
                    name: track.podcast || track.album || ''
                }
            } : {
                '@context': 'https://schema.org',
                '@type': 'MusicRecording',
                name: track.title || '',
                byArtist: {
                    '@type': 'MusicGroup',
                    name: artist
                },
                duration: track.duration
                    ? 'PT' + Math.max(1, Math.round(track.duration)) + 'S'
                    : undefined
            }
        });
    }

    function playTrack(track, options) {
        if (!track) return;

        const autoplay = !options || options.autoplay !== false;
        const resetPosition = Boolean(options && options.resetPosition);

        disarmAutoplayRecovery();

        state.track = track;
        state.consecutiveErrors = 0;
        state.listenId = null;
        state.preloadedKey = '';
        state.pendingPodcastPlay = false;
        state.lastSecond = -1;
        state.lastDurationSecond = -1;

        syncNowPlayingUi(track);

        if (state.view !== 'wave') {
            bp.player.classList.remove('hidden');
            appLayout.classList.add('has-bottom-player');
        }

        const src = safeMediaUrl(track.audio, '');

        if (src === '') return;

        startListenSession(track);

        if (isPodcastTrack(track)) {
            // Подкасты и длинные выпуски — лёгкий прогресс-бар без волны.
            playPodcastWithRange(src, track, autoplay, resetPosition);
        } else {
            // Музыка — интерактивная волна WaveSurfer.
            playMusicWithWaveform(src, track, autoplay);
        }

        if (state.waveMode) {
            sendRotorFeedback('trackStarted', track, 0);
        }

        // Волна бесконечная: заранее догружаем следующий блок.
        addMoreWaveIfNeeded();
    }

    async function playNext(auto) {
        if (state.queue.length === 0) {
            if (state.waveMode) {
                const started = await loadWave(true);

                if (!started) setPlayState(false);
            } else {
                setPlayState(false);
            }

            return;
        }

        if (!auto && state.track) {
            sendRotorFeedback('skip', state.track, currentPlayedSeconds());
        }

        savePosition(state.track, currentPlayedSeconds());

        if (state.waveMode) {
            // Предзагрузка могла ещё идти — дожидаемся её, чтобы
            // не запускать волну заново при последнем треке.
            if (state.wave.loading) {
                await waitForWaveLoading();
            }

            if (state.index + 1 >= state.queue.length) {
                const added = await loadWave(false);

                if (added === 0) {
                    // Очередь исчерпана — начинаем волну заново.
                    const restarted = await loadWave(true);

                    if (!restarted) setPlayState(false);

                    return;
                }
            }

            state.index += 1;

            if (!state.queue[state.index]) {
                setPlayState(false);
                return;
            }

            playTrack(state.queue[state.index]);
            return;
        }

        const nextIndex = state.index + 1;

        if (nextIndex >= state.queue.length) {
            if (state.repeatMode === 'all'
                || (!auto && state.repeatMode !== 'off')) {
                restartQueue();
                return;
            }

            setPlayState(false);
            return;
        }

        state.index = nextIndex;
        playTrack(state.queue[nextIndex]);
    }

    function playPrev() {
        if (state.queue.length === 0) return;

        if (state.track) {
            sendRotorFeedback('skip', state.track, currentPlayedSeconds());
        }

        if (state.index <= 0) {
            if (state.repeatMode === 'all') {
                state.index = state.queue.length - 1;
                playTrack(state.queue[state.index]);
            } else {
                playTrack(state.queue[0]);
            }

            return;
        }

        state.index -= 1;
        playTrack(state.queue[state.index]);
    }

    function togglePlay() {
        if (!state.track) {
            if (state.queue.length > 0) {
                playTrack(state.queue[0]);
            }
            return;
        }

        if (audioEl.paused) {
            audioEl.play().catch(function (error) {
                handlePlayFailure(error);
            });
        } else {
            audioEl.pause();
        }
    }

    // ==================== МОЯ ВОЛНА ====================

    function updateWaveTrackChip() {
        const chip = document.getElementById('waveTrackReset');
        const name = document.getElementById('waveTrackName');

        if (!chip) return;

        const isTrackStation = state.wave.station.indexOf('track:') === 0;

        chip.classList.toggle('hidden', !isTrackStation);

        if (isTrackStation && name) {
            name.textContent = state.wave.trackTitle || 'трек';
        }
    }

    /**
     * Привязывает волну к текущему треку (rotor station track:{id}).
     */
    function setWaveStationForTrack(track) {
        const trackId = isYandexTrack(track) ? yandexTrackId(track) : '';

        state.wave.trackId = trackId;
        state.wave.trackTitle = trackId !== '' ? (track.title || '') : '';
        state.wave.station = trackId !== ''
            ? 'track:' + trackId
            : 'user:onyourwave';
        state.wave.queue = '';
        state.wave.batchId = '';

        updateWaveTrackChip();
    }

    /**
     * Пользователь перешёл в «Мою волну», слушая трек вне её.
     * Текущий трек не прерываем: он становится первым в очереди,
     * а похожие треки догружаются после него.
     */
    async function adoptCurrentTrackIntoWave() {
        const track = state.track;

        if (!track) return;

        state.waveMode = true;
        state.wave.mode = isYandexTrack(track) ? 'yandex' : 'local';
        state.queue = [track];
        state.originalQueue = [track];
        state.index = 0;

        setWaveStationForTrack(track);
        syncNowPlayingUi(track);

        await loadWave(false);

        // Запускаем обучение ротора уже для станции по треку.
        if (state.wave.mode === 'yandex' && state.wave.batchId) {
            apiYandex('feedback', {
                type: 'radioStarted',
                batchId: state.wave.batchId,
                station: state.wave.station
            }, { method: 'POST' }).catch(function () {});
        }
    }

    /**
     * Сбрасывает привязку к треку: текущий трек продолжает играть,
     * а следующие берутся из общей персональной волны.
     */
    async function resetWaveStationToUser() {
        state.wave.station = 'user:onyourwave';
        state.wave.trackId = '';
        state.wave.trackTitle = '';
        state.wave.queue = '';
        state.wave.batchId = '';

        updateWaveTrackChip();

        const head = state.queue.slice(0, state.index + 1);

        try {
            const data = await apiYandex('wave', {
                station: 'user:onyourwave'
            });

            const fresh = data.tracks || [];

            state.wave.batchId = data.batchId || '';
            state.wave.queue = data.queue || '';
            state.wave.mode = 'yandex';
            state.waveMode = true;

            const source = head.concat(fresh);
            state.originalQueue = source.slice();
            state.queue = head.concat(
                state.isShuffle ? shuffledCopy(fresh) : fresh
            );
            state.index = Math.max(0, head.length - 1);
        } catch (error) {
            // Если Яндекс недоступен, оставляем текущую очередь как есть.
            console.warn('Wave reset:', error.message);
        }
    }

    /**
     * Загружает очередную порцию волны.
     *
     * Обычная волна — user:onyourwave, волна по треку — track:{id}.
     * Если станция по треку недоступна, мягко откатываемся
     * на общую персональную волну.
     */
    async function loadWave(reset, options) {
        const opts = options || {};

        // Автозапуск при входе не должен перебивать трек,
        // который пользователь уже выбрал вручную.
        if (reset && opts.skipIfTrack && state.track) return 0;

        if (state.wave.loading) return 0;

        state.wave.loading = true;

        if (reset) {
            state.queue = [];
            state.index = -1;
            state.wave.exclude = [];
            state.wave.queue = '';
            state.wave.batchId = '';
            state.waveMode = true;

            document.getElementById('waveArtistText').textContent = 'Подбираем...';
            document.getElementById('waveTitleText').textContent = 'треки';
        }

        let tracks = [];
        let mode = 'local';

        // ---------- 1. Ротор Яндекса ----------
        if (state.yandexAvailable !== false) {
            let data = null;

            try {
                data = await apiYandex('wave', {
                    queue: state.wave.queue || '',
                    station: state.wave.station || 'user:onyourwave'
                });
            } catch (error) {
                if (error && error.data && error.data.code === 'token_missing') {
                    state.yandexAvailable = false;
                } else if (state.wave.station.indexOf('track:') === 0) {
                    // Станция конкретного трека не сработала — возвращаемся
                    // к общей волне, не прерывая воспроизведение.
                    state.wave.station = 'user:onyourwave';
                    state.wave.trackId = '';
                    state.wave.trackTitle = '';
                    state.wave.queue = '';
                    updateWaveTrackChip();

                    try {
                        data = await apiYandex('wave', {
                            station: 'user:onyourwave'
                        });
                    } catch (retryError) {
                        console.warn('Wave fallback:', retryError.message);
                    }
                }
            }

            if (data && Array.isArray(data.tracks) && data.tracks.length > 0) {
                tracks = data.tracks;
                mode = 'yandex';
                state.yandexAvailable = true;
                state.wave.station = data.station || state.wave.station;
                state.wave.batchId = data.batchId || '';
                state.wave.queue = data.queue || state.wave.queue;

                if (reset && data.batchId) {
                    apiYandex('feedback', {
                        type: 'radioStarted',
                        batchId: data.batchId,
                        station: state.wave.station
                    }, { method: 'POST' }).catch(function () {});
                }
            }
        }

        // ---------- 2. Локальная волна (фолбэк) ----------
        if (tracks.length === 0) {
            try {
                const params = new URLSearchParams();
                params.set('limit', '10');

                if (state.wave.exclude.length > 0) {
                    params.set('exclude', state.wave.exclude.slice(-50).join(','));
                }

                const data = await api('api/wave.php?' + params.toString());
                tracks = data.tracks || [];
                mode = 'local';

                state.wave.total = Number(data.total_published || 0);

                if (data.reset) {
                    state.wave.exclude = [];
                }

                tracks.forEach(function (track) {
                    state.wave.exclude.push(Number(track.id));
                });

                state.wave.exclude = state.wave.exclude.slice(-60);
            } catch (error) {
                state.wave.loading = false;
                console.warn('Wave load:', error.message);

                return 0;
            }
        }

        state.wave.loading = false;
        state.wave.mode = mode;
        state.waveMode = true;

        // Если Яндекс недоступен и играет локальный фолбэк,
        // привязка к треку больше не имеет смысла.
        if (mode === 'local' && state.wave.station.indexOf('track:') === 0) {
            state.wave.station = 'user:onyourwave';
            state.wave.trackId = '';
            state.wave.trackTitle = '';
        }

        updateWaveTrackChip();

        if (tracks.length === 0) {
            if (reset) {
                document.getElementById('waveTitleText').textContent = 'нет материалов';
            }

            return 0;
        }

        if (reset) {
            if (opts.skipIfTrack && state.track) {
                return 0;
            }

            const source = tracks.slice();

            state.originalQueue = source.slice();
            state.queue = state.isShuffle
                ? shuffledCopy(source)
                : source;
            state.index = 0;
            playTrack(state.queue[0], { autoplay: true });
        } else {
            appendQueueTracks(tracks);
        }

        return tracks.length;
    }

    /**
     * Ждёт завершения текущей загрузки партии волны (с таймаутом).
     */
    function waitForWaveLoading(timeout) {
        const limit = timeout || 6000;
        const started = Date.now();

        return new Promise(function (resolve) {
            const check = function () {
                if (!state.wave.loading || Date.now() - started > limit) {
                    resolve();
                    return;
                }

                window.setTimeout(check, 80);
            };

            check();
        });
    }

    /**
     * Как в Яндекс.Музыке: волна не заканчивается — при подходе к концу
     * очереди догружаем новую порцию.
     */
    async function addMoreWaveIfNeeded() {
        if (!state.waveMode) return;

        const left = state.queue.length - state.index - 1;

        if (left > 2 || state.wave.loading) return;

        await loadWave(false);
    }

    async function rateWave(track, value) {
        const isYandex = isYandexTrack(track);

        if (isYandex) {
            const trackId = yandexTrackId(track);
            const uid = track.uid || ('ya_' + trackId);

            if (value > 0) {
                state.favorites.add(uid);
            } else {
                state.favorites.delete(uid);
            }

            updateFavoriteButtons();
            markPlayingRow();

            if (trackId === '') return;

            // Обучаем ротор и синхронизируем лайк с Яндекс.Музыкой.
            sendRotorFeedback(value > 0 ? 'like' : 'dislike', track, currentPlayedSeconds());

            apiYandex('like', {
                track_id: trackId,
                value: value > 0 ? 1 : 0
            }, { method: 'POST' }).catch(function () {
                // Локальная коллекция остаётся источником истины.
            });

            return;
        }

        const trackId = trackNumericId(track);

        if (trackId === null) return;

        try {
            await api('api/wave_feedback.php', {
                method: 'POST',
                body: {
                    action: value > 0 ? 'like' : 'dislike',
                    track_id: trackId
                }
            });

            const uid = track.uid || ('db_' + trackId);

            if (value > 0) {
                state.favorites.add(uid);
            } else {
                state.favorites.delete(uid);
            }

            updateFavoriteButtons();
            markPlayingRow();
        } catch (error) {
            console.warn('Wave feedback:', error.message);
        }
    }

    // ==================== ПОДКАСТЫ ====================

    function loadPodcastsView() {
        document.getElementById('yandexPodcastsPane').classList.remove('hidden');
        document.getElementById('podcastDetail').classList.add('hidden');
        loadYandexPodcasts();
    }

    async function loadYandexPodcasts(force) {
        const grid = document.getElementById('yandexPodcastsGrid');
        const errorBox = document.getElementById('yandexPodcastError');

        if (!grid) return;

        grid.textContent = '';
        errorBox.textContent = '';
        grid.appendChild(el('p', 'muted', 'Загружаем подборку подкастов...'));

        try {
            const data = await apiYandex('podcasts', force ? { force: 1 } : {});
            const podcasts = data.podcasts || [];

            state.yandexAvailable = true;
            grid.textContent = '';

            if (podcasts.length === 0) {
                grid.appendChild(el('p', 'muted', 'Подборка пуста.'));
                return;
            }

            const fragment = document.createDocumentFragment();

            podcasts.forEach(function (podcast) {
                fragment.appendChild(buildPodcastCard(
                    podcast,
                    function () {
                        openPodcastDetail(podcast.id, podcast);
                    }
                ));
            });

            grid.appendChild(fragment);
        } catch (error) {
            grid.textContent = '';
            errorBox.textContent = error.message || 'Не удалось загрузить подкасты.';
        }
    }

    function buildPodcastCard(podcast, onClick) {
        const card = el('button', 'podcast-card');
        card.type = 'button';

        const cover = coverImage();
        cover.alt = 'Обложка';
        cover.loading = 'lazy';
        cover.src = safeMediaUrl(podcast.coverSmall || podcast.cover, 'assets/img/cover-default.svg');
        cover.addEventListener('error', function () {
            cover.src = 'assets/img/cover-default.svg';
        });

        card.appendChild(cover);
        card.appendChild(el(
            'span',
            'podcast-card-title',
            podcast.title || podcast.name || ''
        ));
        card.appendChild(el(
            'span',
            'podcast-card-meta',
            (podcast.trackCount || podcast.count || 0) + ' выпусков'
        ));

        card._podcastClick = onClick;

        return card;
    }

    async function openPodcastDetail(albumId, preloaded) {
        const detail = document.getElementById('podcastDetail');
        const yandexPane = document.getElementById('yandexPodcastsPane');

        yandexPane.classList.add('hidden');
        detail.classList.remove('hidden');

        const cover = document.getElementById('podcastDetailCover');
        const title = document.getElementById('podcastDetailTitle');
        const meta = document.getElementById('podcastDetailMeta');
        const description = document.getElementById('podcastDetailDescription');
        const list = document.getElementById('podcastEpisodesList');

        cover.src = safeMediaUrl(
            preloaded && preloaded.cover,
            'assets/img/cover-default.svg'
        );
        title.textContent = (preloaded && (preloaded.title || preloaded.name)) || 'Подкаст';
        meta.textContent = 'Загружаем выпуски...';
        description.textContent = '';
        list.textContent = '';

        try {
            const data = await apiYandex('podcast', { id: albumId });
            const album = data.album || {};
            const episodes = album.episodes || [];

            state.podcastDetail = album;
            state.podcastDetail.episodes = episodes;

            cover.src = safeMediaUrl(album.cover, cover.src);
            title.textContent = album.title || title.textContent;
            meta.textContent = [
                album.artist || '',
                episodes.length + ' выпусков',
                album.year || ''
            ].filter(Boolean).join(' · ');
            description.textContent = album.description || '';

            const podcastTitle = album.title || title.textContent || 'Подкаст';

            updateSeo({
                title: podcastTitle + ' — подкаст — VARO SOUND',
                description: (album.description || ('Подкаст «' + podcastTitle + '»'))
                    .slice(0, 300),
                type: 'website',
                image: album.cover || '',
                jsonLd: {
                    '@context': 'https://schema.org',
                    '@type': 'PodcastSeries',
                    name: podcastTitle,
                    numberOfEpisodes: episodes.length,
                    image: album.cover || undefined
                }
            });

            if (episodes.length === 0) {
                list.appendChild(el('p', 'muted', 'У подкаста нет доступных выпусков.'));
                return;
            }

            renderTrackRows(list, episodes);
        } catch (error) {
            meta.textContent = '';
            list.appendChild(el('p', 'form-error', error.message));
        }
    }

    // ==================== КОЛЛЕКЦИЯ ====================

    async function loadFavorites() {
        const container = document.getElementById('favoritesList');
        if (!container) return;

        container.textContent = '';
        container.appendChild(el('p', 'muted', 'Загружаем...'));

        try {
            const data = await api('api/get_favorites.php');
            const rows = data.tracks || [];

            state.favorites = new Set(rows.map(function (row) {
                return row.track_id;
            }));

            container.textContent = '';
            const empty = document.getElementById('favoritesEmpty');

            if (rows.length === 0) {
                if (empty) empty.classList.remove('hidden');
                return;
            }

            if (empty) empty.classList.add('hidden');

            const tracks = rows.map(function (row) {
                const match = /^db_(\d+)$/.exec(String(row.track_id));
                const yaMatch = /^ya_(\d+)$/.exec(String(row.track_id));
                const numericId = match ? Number(match[1]) : row.track_id;

                return {
                    id: numericId,
                    uid: row.track_id,
                    trackId: yaMatch ? yaMatch[1] : '',
                    source: yaMatch ? 'yandex' : 'local',
                    title: row.track_title,
                    author: row.track_artist,
                    artist: row.track_artist,
                    audio: row.track_audio,
                    cover: row.track_cover,
                    duration: 0
                };
            });

            renderTrackRows(container, tracks);
            markPlayingRow();
        } catch (error) {
            container.textContent = '';
            container.appendChild(el('p', 'form-error', error.message));
        }
    }

    async function toggleFavorite(track, button) {
        const uid = track.uid || ('db_' + track.id);
        const isYandex = isYandexTrack(track);
        const artist = track.author || track.artist || '';

        try {
            const data = await api('api/toggle_favorite.php', {
                method: 'POST',
                body: {
                    track_id: uid,
                    track_title: track.title || '',
                    track_artist: artist,
                    track_audio: track.audio || '',
                    track_cover: track.cover || ''
                }
            });

            const added = data.status === 'added';

            if (added) {
                state.favorites.add(uid);
            } else {
                state.favorites.delete(uid);
            }

            updateFavoriteButtons(button);

            if (isYandex) {
                const trackId = yandexTrackId(track);

                if (trackId !== '') {
                    apiYandex('like', {
                        track_id: trackId,
                        value: added ? 1 : 0
                    }, { method: 'POST' }).catch(function () {});

                    if (added && state.waveMode) {
                        sendRotorFeedback('like', track, currentPlayedSeconds());
                    }
                }
            } else {
                // ♥ влияет на «Мою волну»: лайк поднимает похожие треки,
                // снятие лайка сбрасывает отметку.
                const numericId = trackNumericId(track);

                if (numericId !== null) {
                    api('api/wave_feedback.php', {
                        method: 'POST',
                        body: {
                            action: added ? 'like' : 'clear',
                            track_id: numericId
                        }
                    }).catch(function () {});
                }
            }

            if (state.view === 'favorites') {
                loadFavorites();
            }
        } catch (error) {
            console.warn(error.message);
        }
    }

    function updateFavoriteButtons(button) {
        if (button) {
            const uid = String(button.dataset.uid || '');
            const active = state.favorites.has(uid);
            button.classList.toggle('is-fav', active);
            button.textContent = active ? '♥' : '♡';
        }

        document.querySelectorAll('.track-row').forEach(function (row) {
            const track = state.queue.find(function (item) {
                return String(item.id) === row.dataset.trackId;
            });
            const favBtn = row.querySelector('.list-fav-btn');
            if (!favBtn) return;
            const uid = track ? (track.uid || ('db_' + track.id)) : '';
            const active = state.favorites.has(uid);
            favBtn.classList.toggle('is-fav', active);
            favBtn.textContent = active ? '♥' : '♡';
        });

        const waveHeart = document.getElementById('waveFavBtn');
        if (waveHeart && state.track) {
            const uid = state.track.uid || ('db_' + state.track.id);
            const active = state.favorites.has(uid);
            waveHeart.classList.toggle('is-fav', active);
            const empty = waveHeart.querySelector('.heart-empty');
            const filled = waveHeart.querySelector('.heart-filled');
            if (empty && filled) {
                empty.style.display = active ? 'none' : 'block';
                filled.style.display = active ? 'block' : 'none';
            }
        }

        const bpFav = document.getElementById('bpFav');
        if (bpFav && state.track) {
            const uid = state.track.uid || ('db_' + state.track.id);
            bpFav.classList.toggle('is-fav', state.favorites.has(uid));
        }
    }

    // ==================== ПЛЕЙЛИСТЫ ====================

    async function loadPlaylists() {
        const container = document.getElementById('playlistsList');
        if (!container) return;

        container.textContent = '';
        const detail = document.getElementById('playlistDetail');
        if (detail) detail.classList.add('hidden');

        try {
            const data = await api('api/playlists.php');
            const playlists = data.playlists || [];
            container.textContent = '';

            if (playlists.length === 0) {
                container.appendChild(el(
                    'p',
                    'muted',
                    'Плейлистов пока нет. Создайте первый выше.'
                ));
                return;
            }

            const fragment = document.createDocumentFragment();

            playlists.forEach(function (playlist) {
                const card = el('button', 'playlist-card');
                card.type = 'button';
                card.appendChild(el('span', 'playlist-card-icon', '🗂️'));
                card.appendChild(el('span', 'playlist-card-name', playlist.name));
                card.appendChild(el(
                    'span',
                    'playlist-card-meta',
                    playlist.tracks_count + ' треков'
                    + (playlist.is_public ? ' · публичный' : '')
                ));
                card.addEventListener('click', function () {
                    openPlaylist(playlist.id);
                });
                fragment.appendChild(card);
            });

            container.appendChild(fragment);
        } catch (error) {
            container.textContent = '';
            container.appendChild(el('p', 'form-error', error.message));
        }
    }

    async function openPlaylist(playlistId) {
        try {
            const data = await api('api/playlists.php?id=' + encodeURIComponent(playlistId));
            const playlist = data.playlist;
            state.currentPlaylist = playlist;

            document.getElementById('playlistDetailName').textContent = playlist.name;
            document.getElementById('playlistDetailMeta').textContent =
                (playlist.description || 'Без описания')
                + (playlist.is_public ? ' · публичный' : ' · приватный');

            const detail = document.getElementById('playlistDetail');
            detail.classList.remove('hidden');

            const deleteBtn = document.getElementById('playlistDelete');
            deleteBtn.classList.toggle('hidden', !playlist.is_owner);

            const list = document.getElementById('playlistTracksList');
            list.textContent = '';

            const tracks = (data.tracks || []).map(function (track) {
                return Object.assign({}, track, {
                    author: track.author || track.artist || playlist.name,
                    artist: track.artist || track.author || playlist.name
                });
            });

            if (tracks.length === 0) {
                list.appendChild(el('p', 'muted', 'Плейлист пуст.'));
            } else {
                renderTrackRows(list, tracks);
                list.querySelectorAll('.track-row').forEach(function (row, index) {
                    const controls = el('div', 'playlist-row-controls');

                    const upBtn = el('button', 'list-add-btn', '↑');
                    upBtn.type = 'button';
                    upBtn.title = 'Выше';
                    upBtn.disabled = index === 0;
                    upBtn.addEventListener('click', function (event) {
                        event.stopPropagation();
                        movePlaylistTrack(playlist.id, tracks[index], 'up');
                    });

                    const downBtn = el('button', 'list-add-btn', '↓');
                    downBtn.type = 'button';
                    downBtn.title = 'Ниже';
                    downBtn.disabled = index === tracks.length - 1;
                    downBtn.addEventListener('click', function (event) {
                        event.stopPropagation();
                        movePlaylistTrack(playlist.id, tracks[index], 'down');
                    });

                    const removeBtn = el('button', 'list-add-btn list-remove', '−');
                    removeBtn.type = 'button';
                    removeBtn.title = 'Убрать из плейлиста';
                    removeBtn.addEventListener('click', function (event) {
                        event.stopPropagation();
                        removeFromPlaylist(playlist.id, tracks[index]);
                    });

                    controls.appendChild(upBtn);
                    controls.appendChild(downBtn);
                    controls.appendChild(removeBtn);
                    row.appendChild(controls);
                });
            }

            document.getElementById('playlistPlayAll').onclick = function () {
                if (tracks.length > 0) playQueue(tracks, 0);
            };
        } catch (error) {
            console.warn(error.message);
        }
    }

    function playlistTrackBody(action, playlistId, track) {
        const body = { action: action, playlist_id: playlistId };

        if (isYandexTrack(track)) {
            body.source = 'yandex';
            body.external_id = yandexTrackId(track);
        } else {
            body.track_id = trackNumericId(track);
        }

        return body;
    }

    async function removeFromPlaylist(playlistId, track) {
        try {
            await api('api/playlist_tracks.php', {
                method: 'POST',
                body: playlistTrackBody('remove', playlistId, track)
            });
            openPlaylist(playlistId);
        } catch (error) {
            alert(error.message);
        }
    }

    async function movePlaylistTrack(playlistId, track, direction) {
        try {
            const body = playlistTrackBody('move', playlistId, track);
            body.direction = direction;

            await api('api/playlist_tracks.php', {
                method: 'POST',
                body: body
            });
            openPlaylist(playlistId);
        } catch (error) {
            alert(error.message);
        }
    }

    // ==================== ВЫБОР ПЛЕЙЛИСТА ====================

    async function openPlaylistPicker(track) {
        state.pickerTrack = track;

        const overlay = document.getElementById('playlistPickOverlay');
        const list = document.getElementById('playlistPickList');
        const errorBox = document.getElementById('playlistPickError');
        const trackLabel = document.getElementById('playlistPickTrack');

        trackLabel.textContent = (track.title || '')
            + ' — ' + (track.artist || track.author || '');
        errorBox.textContent = '';
        list.textContent = '';
        overlay.classList.remove('hidden');

        try {
            const data = await api('api/playlists.php');
            const playlists = data.playlists || [];

            if (playlists.length === 0) {
                list.appendChild(el(
                    'p',
                    'muted',
                    'Плейлистов нет. Создайте новый — трек добавится автоматически.'
                ));
                return;
            }

            playlists.forEach(function (playlist) {
                const button = el('button', 'playlist-pick-item');
                button.type = 'button';
                button.appendChild(el('span', 'playlist-pick-name', playlist.name));
                button.appendChild(el(
                    'span',
                    'playlist-pick-count',
                    playlist.tracks_count + ' треков'
                ));
                button.addEventListener('click', function () {
                    addTrackToPlaylist(playlist.id, track);
                });
                list.appendChild(button);
            });
        } catch (error) {
            errorBox.textContent = error.message;
        }
    }

    async function addTrackToPlaylist(playlistId, track) {
        const errorBox = document.getElementById('playlistPickError');
        errorBox.textContent = '';

        const body = { action: 'add', playlist_id: playlistId };

        if (isYandexTrack(track)) {
            const trackId = yandexTrackId(track);

            if (trackId === '') {
                errorBox.textContent = 'Не удалось определить трек Яндекс.Музыки.';
                return;
            }

            Object.assign(body, {
                source: 'yandex',
                external_id: trackId,
                title: track.title || '',
                artist: track.artist || track.author || '',
                album: track.album || track.podcast || '',
                duration: track.duration || 0,
                cover: track.cover || ''
            });
        } else {
            body.track_id = trackNumericId(track);
        }

        try {
            await api('api/playlist_tracks.php', {
                method: 'POST',
                body: body
            });
            closePlaylistPicker();
            if (state.view === 'playlists') loadPlaylists();
        } catch (error) {
            errorBox.textContent = error.message;
        }
    }

    function closePlaylistPicker() {
        document.getElementById('playlistPickOverlay').classList.add('hidden');
        state.pickerTrack = null;
    }

    /** Закрывает окно, но запоминает трек для нового плейлиста. */
    function hidePlaylistPicker() {
        document.getElementById('playlistPickOverlay').classList.add('hidden');
    }

    // ==================== СТАТИСТИКА ====================

    function startListenSession(track) {
        state.listenSent = false;
        state.saveTimer = 0;

        if (!isYandexTrack(track)) {
            saveProgress(track, 0, 0);
        }
    }

    function saveProgress(track, position, completed) {
        const trackId = trackNumericId(track);

        if (trackId === null || isYandexTrack(track)) return;

        api('api/listen.php', {
            method: 'POST',
            body: {
                track_id: trackId,
                position: Math.floor(position || 0),
                completed: completed ? 1 : 0
            }
        }).catch(function () {});
    }

    // ==================== ВОЛНОВАЯ ДОРОЖКА ====================

    function setPlayerExpanded(expanded) {
        const player = bp.player;
        const button = document.getElementById('bpExpand');

        if (!player) return;

        player.classList.toggle('is-expanded', expanded);
        document.body.classList.toggle('player-expanded', expanded);

        if (button) {
            const label = expanded ? 'Свернуть плеер' : 'Развернуть плеер';
            button.setAttribute('aria-label', label);
            button.setAttribute('title', label);
        }
    }

    function setPlayState(isPlaying) {
        const wavePlayBtn = document.getElementById('wavePlay');
        const waveIconPlay = document.getElementById('icon-play');
        const waveIconPause = document.getElementById('icon-pause');
        const bpPlayBtn = document.getElementById('bpPlay');
        const bpIconPlay = document.getElementById('bp-icon-play');
        const bpIconPause = document.getElementById('bp-icon-pause');

        if (waveIconPlay) waveIconPlay.style.display = isPlaying ? 'none' : 'block';
        if (waveIconPause) waveIconPause.style.display = isPlaying ? 'block' : 'none';
        if (bpIconPlay) bpIconPlay.style.display = isPlaying ? 'none' : 'block';
        if (bpIconPause) bpIconPause.style.display = isPlaying ? 'block' : 'none';
        if (wavePlayBtn) wavePlayBtn.classList.toggle('is-playing', isPlaying);
        if (bpPlayBtn) bpPlayBtn.classList.toggle('is-playing', isPlaying);
    }

    function updateProgress(current, duration) {
        const pillFill = document.getElementById('pillFill');
        const waveSeek = document.getElementById('waveSeek');
        const percent = duration > 0 ? (current / duration) * 100 : 0;
        const currentSecond = Math.floor(current || 0);
        const durationSecond = Math.floor(duration || 0);

        // Текст таймера обновляем только при смене целой секунды,
        // а прогресс-бар — на каждом timeupdate.
        if (currentSecond !== state.lastSecond
            || durationSecond !== state.lastDurationSecond) {
            state.lastSecond = currentSecond;
            state.lastDurationSecond = durationSecond;

            document.getElementById('bpTimeCur').textContent = formatTime(current);
            document.getElementById('bpTimeTot').textContent = formatTime(duration);
        }

        if (pillFill) pillFill.style.width = percent + '%';
        if (waveSeek) waveSeek.value = String(percent);

        const fallbackSeek = document.getElementById('bpSeekFallback');

        if (fallbackSeek && !fallbackSeek.classList.contains('hidden')) {
            fallbackSeek.value = String(Math.round(percent * 10));
        }

        if (!state.track || duration <= 0) return;

        // Позицию храним локально — работает и для локальных треков,
        // и для подкастов Яндекса (длинные выпуски можно продолжать).
        const positionNow = Date.now();

        if (positionNow - state.positionTimer > 5000) {
            state.positionTimer = positionNow;
            savePosition(state.track, current);
        }

        if (!isYandexTrack(state.track)) {
            const now = Date.now();

            if (now - state.saveTimer > 10000) {
                state.saveTimer = now;
                saveProgress(state.track, current, 0);
            }
        }

        // Предзагрузка следующего трека и следующей партии волны
        // за 15 секунд до конца — без паузы в тишине.
        if (duration - current <= 15) {
            preloadNextTrack();

            if (state.waveMode) {
                addMoreWaveIfNeeded().catch(function () {
                    // Ошибка сети не должна ломать текущее воспроизведение.
                });
            }
        }
    }

    function preloadNextTrack() {
        const next = state.queue[state.index + 1];

        if (!next || !next.audio) return;

        const key = String(next.uid || next.id);

        if (state.preloadedKey === key) return;

        state.preloadedKey = key;

        if (state.preloadEl) {
            try {
                state.preloadEl.removeAttribute('src');
                state.preloadEl.load();
            } catch (error) {
                // ignore
            }
        }

        const preloader = new Audio();
        preloader.preload = 'auto';
        preloader.volume = 0;
        preloader.src = safeMediaUrl(next.audio, '');
        preloader.load();

        state.preloadEl = preloader;
    }

    // ==================== ГРОМКОСТЬ ====================

    function setVolume(value) {
        const volume = Math.min(1, Math.max(0, Number(value) || 0));
        audioEl.volume = volume;
        if (state.wavesurfer) state.wavesurfer.setVolume(volume);

        const bpVolume = document.getElementById('bpVolume');
        const waveVol = document.getElementById('waveVolSlider');
        const waveFill = document.getElementById('waveVolFill');

        if (bpVolume) bpVolume.value = String(volume * 100);
        if (waveVol) waveVol.value = String(volume * 100);
        if (waveFill) waveFill.style.height = (volume * 150) + 'px';

        const iconOn = document.getElementById('icon-vol-on');
        const iconOff = document.getElementById('icon-vol-off');

        if (iconOn) iconOn.style.display = volume === 0 ? 'none' : 'block';
        if (iconOff) iconOff.style.display = volume === 0 ? 'block' : 'none';
    }

    // ==================== ИНИЦИАЛИЗАЦИЯ ====================

    /**
     * Автозапуск первого трека «Моей волны» после входа.
     * Если браузер блокирует autoplay — сработает один раз при
     * первом клике/клавише (см. armAutoplayRecovery).
     */
    function startInitialWaveAutoplay() {
        if (state.autoStarted || state.track) return;

        state.autoStarted = true;

        loadWave(true, { skipIfTrack: true }).catch(function (error) {
            console.warn('Initial wave autoplay:', error && error.message);
        });
    }

    window.initPlayerAfterAuth = function () {
        if (state.playerReady) {
            // Повторный вход — обновляем токен и данные.
            state.csrf = getCsrf();
            loadFavorites();
            switchView('search');
            syncPlaybackModeButtons();
            startInitialWaveAutoplay();
            return;
        }

        state.playerReady = true;
        state.csrf = getCsrf();
        restorePlaybackModes();

        if (window.WaveVisualizer) {
            window.WaveVisualizer.attach(audioEl);
        }

        // ==================== АУДИО ====================

        audioEl.addEventListener('timeupdate', function () {
            updateProgress(audioEl.currentTime, audioEl.duration || 0);
        });

        // Подкасты продолжаем с сохранённого места, музыку — с 0:00,
        // который выставлен до вызова play().
        audioEl.addEventListener('loadedmetadata', function () {
            if (!state.track) return;

            // Если тип не был известен заранее, но файл длинный —
            // переключаемся на лёгкий ползунок и освобождаем WaveSurfer.
            if (!state.track.isPodcast && Number.isFinite(audioEl.duration)
                && audioEl.duration > 1200) {
                state.track.isPodcast = true;
                destroyWaveSurfer();
                setPlayerProgressMode(true);
            }

            if (!isPodcastTrack(state.track)) {
                state.pendingPodcastPlay = false;
                return;
            }

            const saved = state.resetPodcastPosition
                ? 0
                : getSavedPosition(state.track);
            state.resetPodcastPosition = false;

            if (saved > 3 && Number.isFinite(audioEl.duration)
                && saved < audioEl.duration - 10) {
                try {
                    audioEl.currentTime = saved;
                } catch (error) {
                    // некоторые браузеры запрещают seek до загрузки
                }
            }

            // Podcast стартует только после восстановления позиции —
            // без рывка «0:00 → сохранённое время».
            if (state.pendingPodcastPlay) {
                state.pendingPodcastPlay = false;

                audioEl.play().catch(function (error) {
                    handlePlayFailure(error);
                });
            }
        });

        audioEl.addEventListener('ended', function () {
            // «Повтор одного» — именно автоматическое окончание трека.
            // Ручной Next/Prev обрабатывается отдельно и всегда переключает.
            if (state.repeatMode === 'one') {
                try {
                    audioEl.currentTime = 0;
                } catch (error) {
                    // ignore
                }

                const replay = audioEl.play();

                setPlayState(true);

                if (replay && typeof replay.catch === 'function') {
                    replay.catch(function (error) {
                        handlePlayFailure(error);
                    });
                }

                return;
            }

            const finished = state.track;

            if (finished) {
                const duration = audioEl.duration || audioEl.currentTime || 0;

                savePosition(finished, duration);
                saveProgress(finished, duration, 1);
                sendRotorFeedback('trackFinished', finished, duration);
            }

            // Не оставляем «вечный Play» на кнопке между треками.
            setPlayState(false);

            playNext(true).catch(function (error) {
                console.warn('Next track:', error && error.message);
                setPlayState(false);
            });
        });

        audioEl.addEventListener('play', function () {
            disarmAutoplayRecovery();
            setPlayState(true);
        });

        audioEl.addEventListener('pause', function () {
            setPlayState(false);

            if (state.track) {
                savePosition(state.track, currentPlayedSeconds());
            }
        });

        audioEl.addEventListener('error', function () {
            if (!state.track || !audioEl.currentSrc) return;

            state.consecutiveErrors += 1;

            if (state.consecutiveErrors < 3) {
                setTimeout(function () {
                    playNext(true);
                }, 1000);
            }
        });

        // Кнопки плеера: ручной переход считается «skip» для ротора.
        const shuffleButtons = [
            document.getElementById('bpShuffle'),
            document.getElementById('waveShuffle')
        ];
        const repeatButtons = [
            document.getElementById('bpRepeat'),
            document.getElementById('waveRepeat')
        ];

        shuffleButtons.forEach(function (button) {
            if (!button) return;
            button.addEventListener('click', toggleShuffle);
        });

        repeatButtons.forEach(function (button) {
            if (!button) return;
            button.addEventListener('click', cycleRepeatMode);
        });

        const queueButton = document.getElementById('bpQueue');
        if (queueButton) queueButton.addEventListener('click', toggleQueuePopover);

        const queueClose = document.getElementById('queueClose');
        if (queueClose) {
            queueClose.addEventListener('click', function () {
                const popover = document.getElementById('queuePopover');
                if (popover) popover.classList.add('hidden');
            });
        }

        const visualButton = document.getElementById('bpVisual');
        if (visualButton) {
            visualButton.addEventListener('click', function () {
                const waveNav = document.getElementById('navWaveBtn');
                if (waveNav) waveNav.click();
            });
        }

        document.getElementById('bpPlay').addEventListener('click', togglePlay);
        document.getElementById('wavePlay').addEventListener('click', togglePlay);
        document.getElementById('bpNext').addEventListener('click', function () {
            playNext(false);
        });

        // Делегирование кликов по большим спискам треков: один
        // обработчик вместо сотен слушателей на строках.
        document.addEventListener('click', function (event) {
            const yxCard = event.target.closest('.yx-card');

            if (yxCard && yxCard._yxItem) {
                const item = yxCard._yxItem;

                if (item.type === 'artist') {
                    openYandexArtist(item.id, item);
                } else if (item.type === 'podcast') {
                    openYandexPodcast(item.id, item);
                } else {
                    openYandexAlbum(item.id, item);
                }

                return;
            }

            const podcastCard = event.target.closest('.podcast-card');

            if (podcastCard && typeof podcastCard._podcastClick === 'function') {
                podcastCard._podcastClick();
                return;
            }

            const row = event.target.closest('.track-row');

            if (!row || !row._trackData) return;

            const actionNode = event.target.closest('[data-track-action]');

            if (actionNode && row.contains(actionNode)) {
                const action = actionNode.dataset.trackAction;

                if (action === 'edit') return;

                event.stopPropagation();
                event.preventDefault();

                if (action === 'favorite') {
                    toggleFavorite(row._trackData, actionNode);
                } else if (action === 'download') {
                    downloadTrack(row._trackData, actionNode);
                } else if (action === 'playlist') {
                    openPlaylistPicker(row._trackData);
                }

                return;
            }

            if (event.target.closest('a,button,input,select,textarea')) return;

            playQueue(row._queueData, row._queueIndex);
        });

        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter' && event.key !== ' ') return;

            const row = event.target.closest('.track-row');

            if (!row || !row._trackData) return;
            if (event.target.closest('a,button,input,select,textarea')) return;

            event.preventDefault();
            playQueue(row._queueData, row._queueIndex);
        });

        const expandButton = document.getElementById('bpExpand');

        if (expandButton) {
            expandButton.addEventListener('click', function (event) {
                event.stopPropagation();
                setPlayerExpanded(!bp.player.classList.contains('is-expanded'));
            });
        }

        // На мобильном клик по информации о треке тоже раскрывает плеер.
        const bpLeft = document.querySelector('.bp-left');

        if (bpLeft) {
            bpLeft.addEventListener('click', function (event) {
                if (window.innerWidth > 767) return;
                if (event.target.closest('button')) return;
                if (!bp.player.classList.contains('is-expanded')) {
                    setPlayerExpanded(true);
                }
            });
        }

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape'
                && bp.player.classList.contains('is-expanded')) {
                setPlayerExpanded(false);
            }
        });
        document.getElementById('bpPrev').addEventListener('click', playPrev);
        document.getElementById('waveNext').addEventListener('click', function () {
            playNext(false);
        });
        document.getElementById('wavePrev').addEventListener('click', playPrev);

        const bpVolume = document.getElementById('bpVolume');
        const waveVol = document.getElementById('waveVolSlider');

        if (bpVolume) bpVolume.addEventListener('input', function (event) {
            setVolume(event.target.value / 100);
        });
        if (waveVol) waveVol.addEventListener('input', function (event) {
            setVolume(event.target.value / 100);
        });

        document.getElementById('bpVolIcon').addEventListener('click', function () {
            setVolume(audioEl.volume > 0 ? 0 : 1);
        });
        document.getElementById('waveVolIconBtn').addEventListener('click', function () {
            setVolume(audioEl.volume > 0 ? 0 : 1);
        });

        // Сердечко в волне и в нижней панели.
        document.getElementById('waveFavBtn').addEventListener('click', function () {
            if (state.track) toggleFavorite(state.track);
        });
        document.getElementById('bpFav').addEventListener('click', function () {
            if (state.track) toggleFavorite(state.track);
        });

        // Добавление в плейлист из панелей.
        ['bpAddBtn', 'waveAddBtn'].forEach(function (id) {
            const button = document.getElementById(id);
            if (button) button.addEventListener('click', function () {
                if (state.track) openPlaylistPicker(state.track);
            });
        });

        // Дизлайк: трек исключается из волны и убирается из коллекции.
        document.getElementById('waveDislikeBtn').addEventListener('click', async function () {
            if (!state.track) return;

            const disliked = state.track;

            await rateWave(disliked, -1);

            document.getElementById('waveDislikeBtn').classList.add('active');

            setTimeout(function () {
                document.getElementById('waveDislikeBtn').classList.remove('active');
            }, 1200);

            playNext(true);
        });

        // Сброс волны по треку: возврат к общей персональной волне.
        const waveTrackReset = document.getElementById('waveTrackReset');

        if (waveTrackReset) {
            waveTrackReset.addEventListener('click', function () {
                resetWaveStationToUser();
            });
        }

        // ==================== ПОИСК ====================

        document.getElementById('searchForm').addEventListener('submit', function (event) {
            event.preventDefault();
            runSearch();
        });

        const searchInput = document.getElementById('q');

        if (searchInput) {
            searchInput.addEventListener('input', scheduleSearch);
        }

        document.getElementById('searchClear').addEventListener('click', function () {
            searchInput.value = '';
            runSearch();
        });

        // ==================== ПОДКАСТЫ ====================

        document.getElementById('podcastBack').addEventListener('click', function () {
            document.getElementById('podcastDetail').classList.add('hidden');
            document.getElementById('yandexPodcastsPane').classList.remove('hidden');
            loadPodcastsView();
        });

        document.getElementById('podcastPlayAll').addEventListener('click', function () {
            if (state.podcastDetail && state.podcastDetail.episodes) {
                playQueue(state.podcastDetail.episodes, 0);
            }
        });

        // Плейлисты.
        document.getElementById('playlistForm').addEventListener('submit', async function (event) {
            event.preventDefault();
            const errorBox = document.getElementById('playlistError');
            errorBox.textContent = '';

            const name = document.getElementById('playlistName').value.trim();
            if (name === '') {
                errorBox.textContent = 'Введите название плейлиста.';
                return;
            }

            try {
                const data = await api('api/playlists.php', {
                    method: 'POST',
                    body: {
                        action: 'create',
                        name: name,
                        description: document.getElementById('playlistDescription').value.trim(),
                        is_public: document.getElementById('playlistPublic').checked ? 1 : 0
                    }
                });

                document.getElementById('playlistForm').reset();
                await loadPlaylists();

                if (state.pickerTrack) {
                    const pending = state.pickerTrack;
                    state.pickerTrack = null;
                    await addTrackToPlaylist(data.playlist.id, pending);
                }
            } catch (error) {
                errorBox.textContent = error.message;
            }
        });

        document.getElementById('playlistBack').addEventListener('click', function () {
            document.getElementById('playlistDetail').classList.add('hidden');
        });

        document.getElementById('playlistDelete').addEventListener('click', async function () {
            if (!state.currentPlaylist) return;
            if (!confirm('Удалить плейлист «' + state.currentPlaylist.name + '»?')) return;

            try {
                await api('api/playlists.php', {
                    method: 'POST',
                    body: {
                        action: 'delete',
                        playlist_id: state.currentPlaylist.id
                    }
                });
                loadPlaylists();
            } catch (error) {
                alert(error.message);
            }
        });

        document.getElementById('playlistPickClose').addEventListener('click', closePlaylistPicker);
        document.getElementById('playlistPickOverlay').addEventListener('click', function (event) {
            if (event.target.id === 'playlistPickOverlay') closePlaylistPicker();
        });
        document.getElementById('playlistPickCreate').addEventListener('click', function () {
            hidePlaylistPicker();
            switchView('playlists');
            document.getElementById('playlistName').focus();
        });

        // Управление позицией в «волне» (работает для любых треков).
        const waveSeek = document.getElementById('waveSeek');
        if (waveSeek) waveSeek.addEventListener('input', function (event) {
            const duration = audioEl.duration;

            if (Number.isFinite(duration) && duration > 0) {
                audioEl.currentTime = (Number(event.target.value) / 100) * duration;
            }
        });

        // Лёгкий ползунок для подкастов (WaveSurfer для них отключён).
        const fallbackSeek = document.getElementById('bpSeekFallback');

        if (fallbackSeek) {
            fallbackSeek.addEventListener('input', function (event) {
                const duration = audioEl.duration;

                if (Number.isFinite(duration) && duration > 0) {
                    audioEl.currentTime = (Number(event.target.value) / 1000) * duration;
                }
            });
        }

        // Проверяем доступность Яндекса (токен мог быть отозван).
        apiYandex('status').then(function (data) {
            state.yandexAvailable = true;
            state.yandexAccount = data.account || null;
        }).catch(function (error) {
            if (error && error.data && error.data.code === 'token_missing') {
                state.yandexAvailable = false;
            }
        });

        setVolume(1);
        setPlayerProgressMode(false);
        loadFavorites();
        switchView('search');
        startInitialWaveAutoplay();
    };

    /** Сброс состояния при выходе из аккаунта. */
    window.resetPlayerState = function () {
        state.queue = [];
        state.index = -1;
        state.track = null;
        state.originalQueue = [];
        state.favorites = new Set();
        state.autoStarted = false;
        state.pendingPodcastPlay = false;
        disarmAutoplayRecovery();
        state.lastSecond = -1;
        state.lastDurationSecond = -1;

        destroyWaveSurfer();

        if (window.WaveVisualizer) {
            window.WaveVisualizer.stop();
        }

        audioEl.pause();
        audioEl.removeAttribute('src');
        setPlayerExpanded(false);
        bp.player.classList.add('hidden');
        appLayout.classList.remove('has-bottom-player');
        setPlayState(false);
        setPlayerProgressMode(false);
    };
})();
