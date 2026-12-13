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
        view: 'home',
        yandexAvailable: null,
        yandexAccount: null,
        searchSource: 'all',
        searchType: 'all',
        lastSearchData: null,
        lastSearchQuery: '',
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
        sessionTimer: 0,
        pendingResumeTime: 0,
        pendingResumeAutoplay: false,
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
    const PLAYER_STATE_KEY = 'varo_player_state_v2';
    const SHUFFLE_KEY = 'mediateka_player_shuffle_v1';
    const REPEAT_KEY = 'mediateka_player_repeat_v1';
    const SEARCH_DEBOUNCE = 550;
    const SEARCH_SOURCE_KEY = 'mediateka_search_source';
    const SEARCH_HISTORY_KEY = 'mediateka_search_history_v1';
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
        home: document.getElementById('view-home'),
        search: document.getElementById('view-search'),
        podcasts: document.getElementById('view-podcasts'),
        wave: document.getElementById('view-wave'),
        favorites: document.getElementById('view-favorites'),
        history: document.getElementById('view-history'),
        detail: document.getElementById('view-detail')
    };

    const navBtns = document.querySelectorAll('[data-view]');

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

        schedulePlayerSessionSave();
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

            const download = document.createElement('button');
            download.type = 'button';
            download.className = 'queue-download';
            download.setAttribute('aria-label', 'Скачать трек');
            download.title = 'Скачать';
            prepareDownloadButton(download);
            download.addEventListener('click', function (event) {
                event.stopPropagation();
                downloadTrack(track, download);
            });
            item.appendChild(download);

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
        opts.cache = opts.cache || 'no-store';
        opts.headers = Object.assign(
            { 'X-CSRF-Token': getCsrf() },
            opts.headers || {}
        );
        if (opts.body && typeof opts.body !== 'string' && !(opts.body instanceof FormData)) {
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

    let appToastTimer = 0;

    function showToast(message) {
        const toast = document.getElementById('appToast');

        if (!toast) return;

        toast.textContent = message;
        toast.classList.remove('hidden');
        window.clearTimeout(appToastTimer);
        appToastTimer = window.setTimeout(function () {
            toast.classList.add('hidden');
        }, 2600);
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
            home: ['VARO SOUND — музыка и подкасты', 'Главная витрина VARO SOUND: музыка, подкасты и персональные подборки.'],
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
        img.alt = '';
        img.loading = 'lazy';
        img.decoding = 'async';
        img.src = 'assets/img/cover-default.svg';
        return img;
    }

    function markPriorityImages() {
        document.querySelectorAll('#view-home img').forEach(function (img, index) {
            if (index < 10) {
                img.loading = 'eager';
                img.fetchPriority = 'high';
            }
        });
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

    function normalizeTrackDuration(value) {
        let duration = Math.max(0, Math.round(Number(value) || 0));

        if (duration > 36000) {
            duration = Math.round(duration / 1000);
        }

        return duration;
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

    /**
     * Полное состояние плеера: трек, очередь, позиция, громкость и режимы.
     * Пишем с дебаунсом, чтобы timeupdate не трогал localStorage слишком часто.
     */
    function savePlayerSession() {
        if (!state.playerReady || !state.track || !Array.isArray(state.queue) || state.index < 0) {
            return;
        }

        const snapshot = {
            track: state.track,
            queue: state.queue,
            index: state.index,
            isPlaying: !audioEl.paused,
            currentTime: Number.isFinite(audioEl.currentTime) ? audioEl.currentTime : 0,
            volume: Number.isFinite(audioEl.volume) ? audioEl.volume : 1,
            isShuffle: state.isShuffle,
            repeatMode: state.repeatMode,
            savedAt: Date.now()
        };

        try {
            localStorage.setItem(PLAYER_STATE_KEY, JSON.stringify(snapshot));
        } catch (error) {
            // При переполнении localStorage плеер продолжает работать.
        }
    }

    function schedulePlayerSessionSave() {
        window.clearTimeout(state.sessionTimer);
        state.sessionTimer = window.setTimeout(savePlayerSession, 1200);
    }

    function restorePlayerSession() {
        let saved = null;

        try {
            saved = JSON.parse(localStorage.getItem(PLAYER_STATE_KEY) || 'null');
        } catch (error) {
            return false;
        }

        if (!saved || !Array.isArray(saved.queue) || saved.queue.length === 0
            || !Number.isInteger(saved.index) || saved.index < 0
            || saved.index >= saved.queue.length || !saved.queue[saved.index]) {
            return false;
        }

        if (saved.savedAt && Date.now() - Number(saved.savedAt) > 7 * 24 * 3600 * 1000) {
            return false;
        }

        state.queue = saved.queue;
        state.originalQueue = saved.queue.slice();
        state.index = saved.index;
        state.isShuffle = Boolean(saved.isShuffle);
        state.repeatMode = ['off', 'all', 'one'].includes(saved.repeatMode)
            ? saved.repeatMode
            : 'off';
        state.pendingResumeTime = Math.max(0, Number(saved.currentTime) || 0);
        state.pendingResumeAutoplay = Boolean(saved.isPlaying);
        state.autoStarted = true;

        syncPlaybackModeButtons();
        setVolume(Number.isFinite(Number(saved.volume)) ? Number(saved.volume) : 1);
        playTrack(saved.queue[saved.index], { autoplay: false, resetPosition: true, restore: true });
        return true;
    }
    function trackNumericId(track) {
        if (!track) return null;

        const match = /^db_(\d+)$/.exec(String(track.uid || ''));

        if (match) return Number(match[1]);

        const numeric = Number(track.id);

        return Number.isInteger(numeric) && numeric > 0 ? numeric : null;
    }

    function externalTrackPayload(track) {
        if (!track) return null;

        const source = String(track.source || (isYandexTrack(track) ? 'yandex' : '')).toLowerCase();
        const rawUid = String(track.uid || track.id || '');

        if (source === 'yandex') {
            const id = yandexTrackId(track);
            return id !== '' ? { source: 'yandex', external_id: id } : null;
        }

        if (source === 'spotify') {
            const id = String(track.trackId || rawUid)
                .replace(/^sp_(track_)?/, '');
            return /^[A-Za-z0-9]{10,30}$/.test(id)
                ? { source: 'spotify', external_id: id }
                : null;
        }

        if (source === 'vk') {
            const ownerId = String(track.ownerId || '');
            const audioId = String(track.trackId || rawUid.replace(/^vk_-?\d+_/, ''));
            const id = ownerId !== '' ? ownerId + '_' + audioId : rawUid.replace(/^vk_/, '');
            return /^-?\d+_\d+$/.test(id) ? { source: 'vk', external_id: id } : null;
        }

        if (source === 'studio') {
            const id = String(track.trackId || rawUid).replace(/^studio_/, '');
            return /^\d+$/.test(id) ? { source: 'studio', external_id: id } : null;
        }

        return null;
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

    function prepareDownloadButton(button) {
        if (!button) return button;

        button.classList.add('list-dl-btn');
        button.innerHTML = '<span class="dl-spinner" aria-hidden="true"></span>'
            + '<svg class="dl-icon" viewBox="0 0 24 24" width="18" height="18" fill="none"'
            + ' stroke="currentColor" stroke-width="2" stroke-linecap="round"'
            + ' stroke-linejoin="round" aria-hidden="true">'
            + '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>'
            + '<polyline points="7 10 12 15 17 10"/>'
            + '<line x1="12" y1="15" x2="12" y2="3"/>'
            + '</svg>';

        return button;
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

        if (name === 'home') {
            const homeSearch = document.getElementById('q');

            if (homeSearch) homeSearch.value = '';

            document.getElementById('searchClear')?.classList.add('hidden');

            const homeResults = document.getElementById('yandexSearchResults');
            const homeError = document.getElementById('yandexSearchError');
            const homeHint = document.getElementById('yandexSearchHint');

            if (homeResults) homeResults.textContent = '';
            if (homeError) homeError.textContent = '';
            if (homeHint) homeHint.classList.remove('hidden');

            document.querySelectorAll('[data-home-filter]').forEach(function (chip) {
                const selected = chip.dataset.homeFilter === 'all';
                chip.classList.toggle('active', selected);
                chip.setAttribute('aria-selected', selected ? 'true' : 'false');
            });
            document.querySelectorAll('.home-section').forEach(function (section) {
                section.classList.remove('is-hidden');
            });

            state.searchType = 'all';
            document.querySelectorAll('[data-search-type]').forEach(function (chip) {
                const selected = chip.dataset.searchType === 'all';
                chip.classList.toggle('active', selected);
                chip.setAttribute('aria-selected', selected ? 'true' : 'false');
            });

            document.querySelector('.main-content')?.scrollTo({ top: 0, behavior: 'smooth' });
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
        if (name === 'history') loadHistory(1);
    }

    function pushRoute(path, state) {
        const current = window.location.pathname + window.location.search;

        if (current !== path) {
            window.history.pushState(state || {}, '', path);
        }
    }

    function navigateView(name) {
        const routes = {
            home: '/',
            search: '/search',
            favorites: '/collection/tracks',
            history: '/history',
            wave: '/wave',
            podcasts: '/podcasts'
        };

        pushRoute(routes[name] || '/', { view: name });
        switchView(name);
    }

    function sourceId(item, type) {
        const raw = String(item.trackId || item.id || '');
        const prefixes = ['sp_' + type + '_', 'sp_', 'ya_' + type + '_', 'ya_', 'vk_'];

        for (const prefix of prefixes) {
            if (raw.startsWith(prefix)) return raw.slice(prefix.length);
        }

        return raw;
    }

    function navigateArtist(item) {
        if (!item) return;
        const source = item.source || 'spotify';
        const id = sourceId(item, 'artist');
        if (id === '') return;

        const path = '/artist/' + encodeURIComponent(source) + '/' + encodeURIComponent(id)
            + '?name=' + encodeURIComponent(item.name || item.title || '');
        window.history.pushState({ detail: item, type: 'artist' }, '', path);
        renderDetailPage('artist', source, id, item);
    }

    function navigateAlbum(item) {
        if (!item) return;
        const source = item.source || 'spotify';
        const id = sourceId(item, 'album');
        if (id === '') return;

        const path = '/album/' + encodeURIComponent(source) + '/' + encodeURIComponent(id)
            + '?name=' + encodeURIComponent(item.title || item.name || '');
        window.history.pushState({ detail: item, type: 'album' }, '', path);
        renderDetailPage('album', source, id, item);
    }

    function detailHeader(type, title, subtitle, cover, round) {
        const hero = el('section', 'detail-hero');
        const image = coverImage();
        image.className = round ? 'detail-avatar' : 'detail-cover';
        image.src = safeMediaUrl(cover, 'assets/img/cover-default.svg');
        hero.appendChild(image);

        const meta = el('div', 'detail-meta');
        if (cover) {
            hero.style.backgroundImage = detailHeroGradient() + ', url("'
                + safeMediaUrl(cover, '') + '")';
            hero.style.backgroundSize = 'cover';
            hero.style.backgroundPosition = 'center';
        }
        meta.appendChild(el('span', 'detail-kicker', type));
        const detailTitleNode = el('h2', 'detail-title', title || 'Без названия');
        detailTitleNode.setAttribute('data-no-i18n', 'true');
        meta.appendChild(detailTitleNode);
        const detailSubtitleNode = el('span', 'detail-subtitle', subtitle || 'VARO SOUND');
        detailSubtitleNode.setAttribute('data-no-i18n', 'true');
        meta.appendChild(detailSubtitleNode);
        if (round) {
            meta.appendChild(el('span', 'detail-verified', '✓ Проверенный исполнитель'));
        }
        const actions = el('div', 'detail-actions');
        const play = el('button', 'detail-play', '▶');
        play.type = 'button';
        actions.appendChild(play);
        meta.appendChild(actions);
        hero.appendChild(meta);
        return { hero, play };
    }

    function detailHeroGradient() {
        return document.documentElement.dataset.theme === 'light'
            ? 'linear-gradient(90deg, rgba(255,255,255,.92), rgba(255,255,255,.64))'
            : 'linear-gradient(90deg, rgba(12,12,16,.88), rgba(12,12,16,.55))';
    }

    const coverPaletteCache = new Map();

    function coverPalette(url) {
        if (coverPaletteCache.has(url)) {
            return Promise.resolve(coverPaletteCache.get(url));
        }

        return new Promise(function (resolve) {
            const image = new Image();
            image.decoding = 'async';

            image.onload = function () {
                try {
                    const canvas = document.createElement('canvas');
                    canvas.width = 36;
                    canvas.height = 36;
                    const context = canvas.getContext('2d', { willReadFrequently: true });
                    context.drawImage(image, 0, 0, 36, 36);
                    const pixels = context.getImageData(0, 0, 36, 36).data;
                    const buckets = new Map();

                    for (let i = 0; i < pixels.length; i += 4) {
                        const alpha = pixels[i + 3];
                        if (alpha < 180) continue;

                        const r = pixels[i];
                        const g = pixels[i + 1];
                        const b = pixels[i + 2];
                        const brightness = (r + g + b) / 3;

                        if (brightness < 22 || brightness > 242) continue;

                        const key = (r >> 4) + ':' + (g >> 4) + ':' + (b >> 4);
                        const bucket = buckets.get(key) || { r: 0, g: 0, b: 0, count: 0 };
                        bucket.r += r;
                        bucket.g += g;
                        bucket.b += b;
                        bucket.count += 1;
                        buckets.set(key, bucket);
                    }

                    const colors = Array.from(buckets.values())
                        .sort(function (a, b) { return b.count - a.count; })
                        .slice(0, 8)
                        .map(function (bucket) {
                            return [
                                Math.round(bucket.r / bucket.count),
                                Math.round(bucket.g / bucket.count),
                                Math.round(bucket.b / bucket.count)
                            ];
                        });

                    const selected = [];

                    colors.forEach(function (color) {
                        const distinct = selected.every(function (other) {
                            return Math.abs(color[0] - other[0])
                                + Math.abs(color[1] - other[1])
                                + Math.abs(color[2] - other[2]) > 48;
                        });

                        if (distinct && selected.length < 3) selected.push(color);
                    });

                    if (selected.length < 2) {
                        resolve([]);
                        return;
                    }

                    coverPaletteCache.set(url, selected);
                    resolve(selected);
                } catch (error) {
                    resolve([]);
                }
            };

            image.onerror = function () { resolve([]); };
            image.src = url;
        });
    }

    function applyCoverPalette(hero, cover) {
        if (!hero || !cover) return;

        coverPalette(safeMediaUrl(cover, '')).then(function (colors) {
            if (!hero.isConnected || colors.length < 2) return;

            const stops = colors.map(function (color, index) {
                const alpha = index === 1 ? 0.74 : 0.86;
                const position = Math.round((index / Math.max(1, colors.length - 1)) * 100);
                return 'rgba(' + color[0] + ',' + color[1] + ',' + color[2] + ',' + alpha + ') ' + position + '%';
            });

            const luminance = colors.reduce(function (sum, color) {
                return sum + ((color[0] * 0.299) + (color[1] * 0.587) + (color[2] * 0.114));
            }, 0) / (colors.length * 255);

            hero.dataset.contrast = luminance > 0.58 ? 'light' : 'dark';
            hero.style.backgroundImage = 'linear-gradient(120deg, ' + stops.join(', ') + '), url("'
                + safeMediaUrl(cover, '') + '")';
            hero.style.backgroundSize = 'cover';
            hero.style.backgroundPosition = 'center';
        });
    }

    function detailSkeleton() {
        const wrap = el('div', 'detail-skeleton');
        const hero = el('div', 'detail-skeleton-hero');
        hero.appendChild(el('div', 'skeleton-block detail-skeleton-cover'));
        const copy = el('div', 'detail-skeleton-copy');
        copy.appendChild(el('div', 'skeleton-block detail-skeleton-line detail-skeleton-line--wide'));
        copy.appendChild(el('div', 'skeleton-block detail-skeleton-line'));
        copy.appendChild(el('div', 'skeleton-block detail-skeleton-line detail-skeleton-line--short'));
        hero.appendChild(copy);
        wrap.appendChild(hero);

        for (let i = 0; i < 8; i += 1) {
            const row = el('div', 'detail-skeleton-row');
            row.appendChild(el('div', 'skeleton-block detail-skeleton-dot'));
            row.appendChild(el('div', 'skeleton-block detail-skeleton-cover-sm'));
            const titles = el('div', 'detail-skeleton-row-copy');
            titles.appendChild(el('div', 'skeleton-block detail-skeleton-line'));
            titles.appendChild(el('div', 'skeleton-block detail-skeleton-line detail-skeleton-line--short'));
            row.appendChild(titles);
            row.appendChild(el('div', 'skeleton-block detail-skeleton-line detail-skeleton-line--time'));
            wrap.appendChild(row);
        }

        return wrap;
    }

    async function renderDetailPage(type, source, id, fallback) {
        const container = document.getElementById('view-detail');
        if (!container) return;

        switchView('detail');
        container.textContent = '';
        document.querySelector('.main-content')?.scrollTo({ top: 0 });

        const skeleton = detailSkeleton();
        container.appendChild(skeleton);

        const params = new URLSearchParams(window.location.search);
        const name = params.get('name') || '';
        let title = (fallback && (fallback.name || fallback.title)) || name || 'Без названия';
        let subtitle = fallback && fallback.artist ? fallback.artist : '';
        let cover = (fallback && (fallback.coverLarge || fallback.cover)) || '';
        let tracks = [];
        let albums = [];
        let artists = [];

        const block = detailHeader(
            type === 'artist' ? 'Исполнитель' : 'Альбом',
            title,
            subtitle,
            cover,
            type === 'artist'
        );
        container.appendChild(block.hero);

        try {
            if (type === 'artist' && source === 'yandex') {
                const data = await apiYandex('artist', { id: id, page: 0 });
                tracks = data.tracks || [];
                if (tracks.length) {
                    cover = cover || tracks[0].cover;
                    subtitle = subtitle || (tracks[0].artist || '');
                    if (!fallback && title === 'Без названия') {
                        title = tracks[0].artist || title;
                    }
                }
            } else if (type === 'album' && source === 'yandex') {
                const data = await apiYandex('album', { id: id });
                const album = data.album || {};
                title = album.title || title;
                cover = album.cover || cover;
                tracks = album.tracks || [];
                subtitle = album.artist || subtitle;
            } else {
                const query = name || title;
                const data = await api('api/music_search.php?q=' + encodeURIComponent(query) + '&source=all');
                tracks = data.tracks || [];
                albums = data.albums || [];
                artists = data.artists || [];
            }
        } catch (error) {
            tracks = [];
        }

        const detailTitleNode = block.hero.querySelector('.detail-title');
        const detailSubtitleNode = block.hero.querySelector('.detail-subtitle');
        const detailCoverNode = block.hero.querySelector('img');

        skeleton.remove();

        if (detailTitleNode) detailTitleNode.textContent = title;
        if (detailSubtitleNode) detailSubtitleNode.textContent = subtitle || 'VARO SOUND';
        if (detailCoverNode && cover) detailCoverNode.src = safeMediaUrl(cover, 'assets/img/cover-default.svg');
        if (cover) {
            block.hero.style.backgroundImage = detailHeroGradient() + ', url("'
                + safeMediaUrl(cover, '') + '")';
            block.hero.style.backgroundSize = 'cover';
            block.hero.style.backgroundPosition = 'center';
        }

        if (tracks.length) {
            block.play.addEventListener('click', function () { playQueue(tracks, 0); });
        }

        const section = el('section', 'detail-section');
        section.appendChild(el('h2', '', type === 'artist' ? 'Популярные треки' : 'Треки'));
        const list = el('div', 'detail-track-list');

        const trackLimit = type === 'artist' ? 10 : 20;

        renderTrackRows(list, tracks.slice(0, trackLimit));

        if (tracks.length === 0) {
            list.appendChild(el('p', 'detail-empty', 'Треки не найдены.'));
        }

        section.appendChild(list);
        container.appendChild(section);

        if (type === 'artist' && (albums.length || artists.length)) {
            if (albums.length) container.appendChild(detailCards('Дискография', albums, 'album'));
            if (artists.length) container.appendChild(detailCards('Похожие артисты', artists, 'artist'));
        }
    }

    function detailCards(title, items, kind) {
        const section = el('section', 'detail-section');
        section.appendChild(el('h2', '', title));
        const carousel = el('div', 'home-carousel');
        carousel.dataset.carousel = '';
        const prev = el('button', 'home-carousel-arrow home-carousel-arrow--prev', '‹');
        prev.type = 'button';
        prev.dataset.carouselPrev = '';
        const next = el('button', 'home-carousel-arrow home-carousel-arrow--next', '›');
        next.type = 'button';
        next.dataset.carouselNext = '';
        const track = el('div', 'home-carousel-track');
        items.slice(0, 12).forEach(function (item) {
            const card = el('button', kind === 'artist' ? 'home-artist-card' : 'home-track-card');
            card.type = 'button';
            const image = coverImage();
            image.src = safeMediaUrl(item.coverSmall || item.cover, 'assets/img/cover-default.svg');
            if (kind === 'artist') {
                const avatar = el('div', 'home-artist-avatar');
                avatar.appendChild(image);
                card.appendChild(avatar);
                card.appendChild(el('h3', '', item.name || item.title || 'Исполнитель'));
                card.appendChild(el('p', '', 'Исполнитель'));
            } else {
                const wrap = el('div', 'home-cover-wrap');
                wrap.appendChild(image);
                card.appendChild(wrap);
                card.appendChild(el('h3', '', item.title || item.name || 'Альбом'));
                card.appendChild(el('p', '', item.artist || item.year || ''));
            }
            card.addEventListener('click', function () {
                if (kind === 'artist') navigateArtist(item);
                else navigateAlbum(item);
            });
            track.appendChild(card);
        });
        carousel.appendChild(prev);
        carousel.appendChild(track);
        carousel.appendChild(next);
        section.appendChild(carousel);
        window.setTimeout(function () { initCarousels(section); }, 0);
        return section;
    }

    async function renderPlaylistRoute(id) {
        const container = document.getElementById('view-detail');
        if (!container) return;

        switchView('detail');
        container.textContent = '';

        try {
            const data = await api('api/playlists.php?id=' + encodeURIComponent(id));
            const playlist = data.playlist || {};
            const tracks = data.tracks || playlist.tracks || [];
            state.currentPlaylist = playlist;
            const block = detailHeader(
                'Плейлист',
                playlist.name || 'Плейлист',
                playlist.description || ((tracks.length) + ' треков'),
                playlist.cover || 'assets/img/cover-default.svg',
                false
            );
            container.appendChild(block.hero);

            const coverNode = block.hero.querySelector('.detail-cover');

            if (coverNode) {
                const coverWrap = el('div', 'playlist-cover-edit-wrap');
                coverNode.parentNode.insertBefore(coverWrap, coverNode);
                coverWrap.appendChild(coverNode);

                const editButton = el('button', 'playlist-cover-edit-btn');
                editButton.type = 'button';
                editButton.setAttribute('aria-label', 'Редактировать плейлист');
                const editIcon = el('span', 'playlist-cover-edit-icon');
                const editSvg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                editSvg.setAttribute('viewBox', '0 0 24 24');
                editSvg.setAttribute('width', '24');
                editSvg.setAttribute('height', '24');
                editSvg.setAttribute('aria-hidden', 'true');
                editSvg.setAttribute('fill', 'currentColor');
                const editPath = document.createElementNS('http://www.w3.org/2000/svg', 'path');
                editPath.setAttribute('d', 'M17.318 1.975a3.329 3.329 0 1 1 4.707 4.707L8.451 20.256c-.49.49-1.082.867-1.735 1.103L2.34 22.94a1 1 0 0 1-1.28-1.28l1.581-4.376a4.7 4.7 0 0 1 1.103-1.735zm3.293 1.414a1.33 1.33 0 0 0-1.88 0L5.159 16.963c-.283.283-.5.624-.636 1l-.857 2.372 2.371-.857a2.7 2.7 0 0 0 1.001-.636L20.611 5.268a1.33 1.33 0 0 0 0-1.879');
                editSvg.appendChild(editPath);
                editIcon.appendChild(editSvg);
                editButton.appendChild(editIcon);
                editButton.appendChild(el('span', '', 'Редактировать'));
                editButton.addEventListener('click', function (event) {
                    event.stopPropagation();
                    if (typeof window.openPlaylistEditor === 'function') {
                        window.openPlaylistEditor(playlist);
                    }
                });
                coverWrap.appendChild(editButton);
            }

            if (playlist.cover) {
                applyCoverPalette(block.hero, playlist.cover);
            }

            if (tracks.length) {
                block.play.addEventListener('click', function () { playQueue(tracks, 0); });
            }

            const section = el('section', 'detail-section');
            section.appendChild(el('h2', '', 'Треки'));
            const list = el('div', 'detail-track-list');

            tracks.forEach(function (track, index) {
                track.author = track.author || track.artist || 'VARO SOUND';
                track.artist = track.artist || track.author;
            });

            renderTrackRows(list, tracks);

            if (tracks.length === 0) {
                list.appendChild(el('p', 'detail-empty', 'В плейлисте пока нет треков.'));
            }

            section.appendChild(list);
            container.appendChild(section);
        } catch (error) {
            container.appendChild(el('p', 'detail-empty', 'Плейлист не найден.'));
        }
    }

    async function renderProfileRoute() {
        const container = document.getElementById('view-detail');
        if (!container) return;

        switchView('detail');
        container.textContent = '';

        let user = window.APP_USER || {};

        try {
            const auth = await api('api/check_auth.php');

            if (auth && auth.user) {
                user = auth.user;
                window.APP_USER = user;
            }
        } catch (error) {
            // Профиль отрисуем из уже загруженной сессии.
        }

        const hero = el('section', 'detail-hero profile-hero');
        const avatar = coverImage();
        avatar.className = 'detail-avatar';
        avatar.src = safeMediaUrl(user.avatar_url, 'assets/img/cover-default.svg');
        hero.appendChild(avatar);
        const meta = el('div', 'detail-meta');
        meta.appendChild(el('span', 'detail-kicker', 'Профиль'));
        const profileTitleNode = el('h2', 'detail-title', user.display_name || user.username || 'Профиль');
        profileTitleNode.setAttribute('data-no-i18n', 'true');
        meta.appendChild(profileTitleNode);
        meta.appendChild(el('span', 'detail-subtitle', 'Слушатель VARO SOUND'));

        if (user.bio) {
            meta.appendChild(el('p', 'profile-bio', user.bio));
        }

        hero.appendChild(meta);

        if (user.banner_url) {
            hero.classList.add('has-banner');
            hero.style.backgroundImage = 'linear-gradient(180deg, rgba(0,0,0,.18), rgba(0,0,0,.82)), url("'
                + safeMediaUrl(user.banner_url, '') + '")';
            hero.style.backgroundSize = 'cover';
            hero.style.backgroundPosition = 'center';
        }

        const profileEditBtn = el('button', 'profile-edit-btn', 'Редактировать профиль');
        profileEditBtn.type = 'button';
        profileEditBtn.addEventListener('click', function () {
            if (typeof window.openProfileEditor === 'function') {
                window.openProfileEditor(user);
            }
        });
        hero.appendChild(profileEditBtn);
        container.appendChild(hero);

        const section = el('section', 'detail-section');
        section.appendChild(el('h2', '', 'Плейлисты'));
        const grid = el('div', 'home-card-grid');
        section.appendChild(grid);
        container.appendChild(section);

        try {
            const data = await api('api/playlists.php');
            (data.playlists || []).forEach(function (playlist) {
                const card = el('button', 'home-track-card');
                card.type = 'button';
                card.appendChild(el('h3', '', playlist.name || 'Плейлист'));
                card.appendChild(el('p', '', (playlist.tracks_count || 0) + ' треков'));
                card.addEventListener('click', function () {
                    window.history.pushState({}, '', '/playlist/' + encodeURIComponent(playlist.id));
                    renderPlaylistRoute(playlist.id);
                });
                grid.appendChild(card);
            });
        } catch (error) {
            grid.appendChild(el('p', 'detail-empty', 'Не удалось загрузить плейлисты.'));
        }
    }

    let studioInitialTab = 'music';

    async function renderStudioRoute() {
        const container = document.getElementById('view-detail');
        if (!container) return;

        switchView('detail');
        container.textContent = '';

        let data;

        try {
            data = await api('api/studio.php');
        } catch (error) {
            container.appendChild(el('p', 'detail-empty', error.message));
            return;
        }

        const studio = data.studio;

        if (!studio) {
            const empty = el('section', 'studio-empty');
            empty.appendChild(el('h2', '', 'Создать студию исполнителя'));
            const button = el('button', 'btn studio-create-btn', 'Создать');
            button.type = 'button';
            button.addEventListener('click', function () {
                if (typeof window.openStudioEditor === 'function') {
                    window.openStudioEditor(null);
                }
            });
            empty.appendChild(button);
            container.appendChild(empty);
            return;
        }

        const hero = el('section', 'detail-hero profile-hero studio-hero');
        const avatar = coverImage();
        avatar.className = 'detail-avatar';
        avatar.src = safeMediaUrl(studio.avatar_url, 'assets/img/cover-default.svg');
        hero.appendChild(avatar);

        if (studio.banner_url) {
            hero.classList.add('has-banner');
            hero.style.backgroundImage = 'linear-gradient(180deg, rgba(0,0,0,.18), rgba(0,0,0,.82)), url("'
                + safeMediaUrl(studio.banner_url, '') + '")';
            hero.style.backgroundSize = 'cover';
            hero.style.backgroundPosition = 'center';
        }

        const meta = el('div', 'detail-meta');
        meta.appendChild(el('span', 'detail-kicker', 'Студия исполнителя'));
        const studioTitleNode = el('h2', 'detail-title', studio.name);
        studioTitleNode.setAttribute('data-no-i18n', 'true');
        meta.appendChild(studioTitleNode);
        const studioSubtitleNode = el('span', 'detail-subtitle', studio.bio || 'Музыкальная студия VARO SOUND');
        studioSubtitleNode.setAttribute('data-no-i18n', 'true');
        meta.appendChild(studioSubtitleNode);
        hero.appendChild(meta);

        const edit = el('button', 'profile-edit-btn', 'Редактировать студию');
        edit.type = 'button';
        edit.addEventListener('click', function () {
            if (typeof window.openStudioEditor === 'function') {
                window.openStudioEditor(studio);
            }
        });
        hero.appendChild(edit);
        container.appendChild(hero);

        const tabs = el('div', 'studio-tabs');
        const initialStudioTab = studioInitialTab;
        studioInitialTab = 'music';
        ['music', 'albums', 'playlists'].forEach(function (key) {
            const label = key === 'music' ? 'Музыка' : (key === 'albums' ? 'Альбомы' : 'Плейлисты');
            const button = el('button', 'studio-tab' + (key === initialStudioTab ? ' active' : ''), label);
            button.type = 'button';
            button.dataset.studioTab = key;
            button.addEventListener('click', function () {
                tabs.querySelectorAll('.studio-tab').forEach(function (node) {
                    node.classList.toggle('active', node === button);
                });
                renderTab(key);
            });
            tabs.appendChild(button);
        });
        container.appendChild(tabs);

        const content = el('section', 'studio-content');
        container.appendChild(content);

        const submissions = data.submissions || [];

        function renderTab(tab) {
            content.textContent = '';

            const kindKey = tab === 'albums' ? 'album' : (tab === 'playlists' ? 'playlist' : 'music');
            const tabItems = submissions.filter(function (submission) {
                return (submission.kind || 'music') === kindKey;
            });
            const tabLabel = tab === 'albums' ? 'Альбомы' : (tab === 'playlists' ? 'Плейлисты' : 'Музыка');

            const head = el('div', 'studio-content-head');
            head.appendChild(el('h3', '', tabLabel));
            const add = el('button', 'btn studio-add-btn', '+ Добавить');
            add.type = 'button';
            add.addEventListener('click', function () {
                if (typeof window.openStudioUpload === 'function') {
                    window.openStudioUpload(studio, kindKey);
                }
            });
            head.appendChild(add);
            content.appendChild(head);

            if (tabItems.length === 0) {
                const empty = el('div', 'studio-empty studio-empty--music');
                empty.appendChild(el('h2', '', 'Создать'));
                const plus = el('button', 'studio-plus', '＋');
                plus.type = 'button';
                plus.setAttribute('aria-label', 'Добавить материал');
                plus.addEventListener('click', function () {
                    if (typeof window.openStudioUpload === 'function') {
                        window.openStudioUpload(studio, kindKey);
                    }
                });
                empty.appendChild(plus);
                content.appendChild(empty);
                return;
            }

            const list = el('div', 'studio-submissions');
            tabItems.forEach(function (submission) {
                const row = el('article', 'studio-submission');
                const cover = coverImage();
                cover.src = safeMediaUrl(submission.cover_url, 'assets/img/cover-default.svg');
                cover.alt = '';
                row.appendChild(cover);
                const copy = el('div', 'studio-submission-copy');
                copy.appendChild(el('strong', '', submission.title));
                copy.appendChild(el('small', '', submission.artist
                    + (submission.album ? ' · ' + submission.album : '')));
                copy.appendChild(el('span', 'studio-status studio-status--' + submission.status,
                    submission.status === 'pending' ? 'На проверке'
                        : (submission.status === 'approved' ? 'Одобрено' : 'Отклонено')));
                if (submission.review_note) {
                    copy.appendChild(el('p', 'studio-review-note', submission.review_note));
                }
                if (submission.kind === 'music' && submission.audio_available === false) {
                    copy.appendChild(el('span', 'studio-status studio-status--rejected', 'Файл недоступен'));
                }
                row.appendChild(copy);

                const actions = el('div', 'studio-submission-actions');
                const editButton = el('button', 'studio-row-action', 'Редактировать');
                editButton.type = 'button';
                editButton.addEventListener('click', function (event) {
                    event.stopPropagation();
                    if (typeof window.openStudioSubmissionEditor === 'function') {
                        window.openStudioSubmissionEditor(submission);
                    }
                });
                const deleteButton = el('button', 'studio-row-action studio-row-action--danger', 'Удалить');
                deleteButton.type = 'button';
                deleteButton.addEventListener('click', function (event) {
                    event.stopPropagation();
                    if (typeof window.deleteStudioSubmission === 'function') {
                        window.deleteStudioSubmission(submission);
                    }
                });
                actions.appendChild(editButton);
                actions.appendChild(deleteButton);
                row.appendChild(actions);

                row.tabIndex = 0;
                row.setAttribute('role', 'button');
                row.setAttribute('aria-label', 'Слушать ' + submission.title);

                const isCollection = (submission.kind === 'album' || submission.kind === 'playlist');
                const canOpenCollection = isCollection && submission.status === 'approved';

                const studioTrack = {
                    uid: 'studio_' + submission.id,
                    id: 'studio_' + submission.id,
                    source: 'studio',
                    title: submission.title,
                    artist: submission.artist,
                    author: submission.artist,
                    album: submission.album || '',
                    cover: submission.cover_url || '',
                    audio: submission.audio_url,
                    duration: 0
                };

                row.addEventListener('click', function () {
                    if (canOpenCollection) {
                        window.history.pushState({}, '', '/studio/collection/' + submission.id);
                        renderStudioCollection(submission.id);
                        return;
                    }

                    if (isCollection) return;
                    if (submission.audio_available === false) {
                        showToast('Аудиофайл этого трека недоступен.');
                        return;
                    }
                    playTrack(studioTrack, { autoplay: true, resetPosition: true });
                });
                row.addEventListener('keydown', function (event) {
                    if (event.key === 'Enter' || event.key === ' ') {
                        event.preventDefault();

                        if (canOpenCollection) {
                            window.history.pushState({}, '', '/studio/collection/' + submission.id);
                            renderStudioCollection(submission.id);
                            return;
                        }

                        if (!isCollection) {
                            if (submission.audio_available === false) {
                                showToast('Аудиофайл этого трека недоступен.');
                                return;
                            }
                            playTrack(studioTrack, { autoplay: true, resetPosition: true });
                        }
                    }
                });

                list.appendChild(row);
            });
            content.appendChild(list);
        }

        renderTab(initialStudioTab);
    }

    async function renderStudioCollection(id) {
        const container = document.getElementById('view-detail');
        if (!container) return;

        switchView('detail');
        container.textContent = '';

        let data;

        try {
            data = await api('api/studio.php?collection=' + encodeURIComponent(id));
        } catch (error) {
            container.appendChild(el('p', 'detail-empty', error.message));
            return;
        }

        if (!data.collection) {
            container.appendChild(el('p', 'detail-empty', 'Альбом или плейлист не найден.'));
            return;
        }

        const collection = data.collection;
        const tracks = data.collection_tracks || [];
        const available = data.available_tracks || [];

        const hero = el('section', 'detail-hero profile-hero studio-hero');
        const cover = coverImage();
        cover.className = 'detail-cover';
        cover.src = safeMediaUrl(collection.cover_url, 'assets/img/cover-default.svg');
        hero.appendChild(cover);

        if (collection.banner_url) {
            hero.classList.add('has-banner');
            hero.style.backgroundImage = 'linear-gradient(180deg, rgba(0,0,0,.18), rgba(0,0,0,.82)), url("'
                + safeMediaUrl(collection.banner_url, '') + '")';
            hero.style.backgroundSize = 'cover';
            hero.style.backgroundPosition = 'center';
        }

        const meta = el('div', 'detail-meta');
        meta.appendChild(el('span', 'detail-kicker', collection.kind === 'album' ? 'Альбом' : 'Плейлист'));
        const collectionTitleNode = el('h2', 'detail-title', collection.title);
        collectionTitleNode.setAttribute('data-no-i18n', 'true');
        meta.appendChild(collectionTitleNode);
        if (collection.description) meta.appendChild(el('p', 'profile-bio', collection.description));
        hero.appendChild(meta);

        const edit = el('button', 'profile-edit-btn', 'Редактировать');
        edit.type = 'button';
        edit.addEventListener('click', function () {
            if (typeof window.openCollectionEditor === 'function') {
                window.openCollectionEditor(collection);
            }
        });
        hero.appendChild(edit);

        const removeCollection = el('button', 'btn btn-secondary studio-collection-delete', 'Удалить');
        removeCollection.type = 'button';
        removeCollection.addEventListener('click', function () {
            if (typeof window.deleteStudioSubmission === 'function') {
                window.deleteStudioSubmission({
                    id: collection.id,
                    title: collection.title
                });
            }
        });
        hero.appendChild(removeCollection);
        container.appendChild(hero);

        const back = el('button', 'btn btn-secondary studio-back-btn', '← В студию');
        back.type = 'button';
        back.addEventListener('click', function () {
            window.history.pushState({}, '', '/studio');
            renderStudioRoute();
        });
        container.appendChild(back);

        const head = el('div', 'studio-content-head');
        head.appendChild(el('h3', '', 'Треки'));
        const add = el('button', 'btn studio-add-btn', '+ Добавить музыку');
        add.type = 'button';
        add.addEventListener('click', function () {
            if (typeof window.openStudioAddTrack === 'function') {
                window.openStudioAddTrack(available, collection.id);
            }
        });
        head.appendChild(add);
        container.appendChild(head);

        if (tracks.length === 0) {
            container.appendChild(el('p', 'detail-empty', 'Добавьте в коллекцию одобренные треки из студии.'));
            return;
        }

        const list = el('div', 'studio-submissions');
        tracks.forEach(function (track) {
            const row = el('article', 'studio-submission studio-collection-row');
            const image = coverImage();
            image.src = safeMediaUrl(track.cover_url, 'assets/img/cover-default.svg');
            image.alt = '';
            row.appendChild(image);
            const copy = el('div', 'studio-submission-copy');
            copy.appendChild(el('strong', '', track.title));
            copy.appendChild(el('small', '', track.artist
                + (track.album ? ' · ' + track.album : '')));
            row.appendChild(copy);
            const remove = el('button', 'btn btn-secondary studio-remove-track', 'Убрать');
            remove.type = 'button';
            remove.addEventListener('click', async function (event) {
                event.stopPropagation();
                try {
                    await api('api/studio.php', {
                        method: 'POST',
                        body: {
                            action: 'remove_collection_track',
                            collection_id: collection.id,
                            submission_id: track.id
                        }
                    });
                    renderStudioCollection(id);
                } catch (error) {
                    showToast(error.message);
                }
            });
            row.appendChild(remove);
            row.addEventListener('click', function (event) {
                if (event.target.closest('button')) return;
                playTrack({
                    uid: 'studio_' + track.id,
                    id: 'studio_' + track.id,
                    source: 'studio',
                    title: track.title,
                    artist: track.artist,
                    author: track.artist,
                    album: track.album || '',
                    cover: track.cover_url || '',
                    audio: track.audio_url,
                    duration: 0
                }, { autoplay: true, resetPosition: true });
            });
            list.appendChild(row);
        });
        container.appendChild(list);
    }

    function updateSeoForRoute(path) {
        const clean = String(path || '/').split('?')[0];
        let title = 'VARO SOUND — музыка и подкасты';
        let description = 'Слушай музыку и подкасты, ищи треки, создавай плейлисты и собирай любимые треки на VARO SOUND.';
        let robots = 'index,follow';

        if (clean.startsWith('/search')) {
            const query = clean.startsWith('/search/')
                ? decodeURIComponent(clean.slice('/search/'.length))
                : '';
            title = query ? 'Поиск: ' + query + ' — VARO SOUND' : 'Поиск музыки — VARO SOUND';
            description = 'Ищи треки, альбомы и исполнителей в Spotify, Яндекс Музыке и VK.';
            robots = 'noindex,follow';
        } else if (clean.startsWith('/artist/')) {
            title = 'Исполнитель — VARO SOUND';
            description = 'Популярные треки, альбомы и похожие исполнители на VARO SOUND.';
        } else if (clean.startsWith('/album/')) {
            title = 'Альбом — VARO SOUND';
            description = 'Треки альбома и исполнители на VARO SOUND.';
        } else if (clean.startsWith('/playlist/') || clean === '/playlists') {
            title = 'Плейлист — VARO SOUND';
            description = 'Плейлисты и любимые треки в VARO SOUND.';
        } else if (clean === '/collection/tracks') {
            title = 'Любимые треки — VARO SOUND';
            description = 'Твоя коллекция любимых треков в VARO SOUND.';
        } else if (clean.startsWith('/user/')) {
            title = 'Профиль — VARO SOUND';
            description = 'Профиль слушателя VARO SOUND.';
            robots = 'noindex,follow';
        } else if (clean === '/studio') {
            title = 'Моя студия — VARO SOUND';
            description = 'Студия исполнителя VARO SOUND.';
            robots = 'noindex,follow';
        } else if (clean === '/queue') {
            title = 'Очередь — VARO SOUND';
            robots = 'noindex,nofollow';
        } else if (clean === '/podcasts') {
            title = 'Подкасты — VARO SOUND';
            description = 'Слушай подкасты и выпуски на VARO SOUND.';
        }

        document.title = title;
        document.querySelector('meta[name="description"]')?.setAttribute('content', description);
        document.querySelector('meta[name="robots"]')?.setAttribute('content', robots);
        document.querySelector('meta[property="og:title"]')?.setAttribute('content', title);
        document.querySelector('meta[property="og:description"]')?.setAttribute('content', description);

        try {
            const canonical = new URL(clean, document.baseURI).href;
            document.querySelector('link[rel="canonical"]')?.setAttribute('href', canonical);
            document.querySelector('meta[property="og:url"]')?.setAttribute('content', canonical);
        } catch (error) {
            // ignore
        }
    }

    function renderRoute(path) {
        const clean = decodeURIComponent(String(path || '/').split('?')[0]);
        const params = new URLSearchParams(window.location.search);

        updateSeoForRoute(clean);

        if (clean !== '/queue') {
            document.getElementById('queuePopover')?.classList.add('hidden');
        }

        if (clean === '/' || clean === '') {
            switchView('home');
            return;
        }

        if (clean === '/search' || clean.startsWith('/search/')) {
            const query = clean.startsWith('/search/')
                ? decodeURIComponent(clean.slice('/search/'.length))
                : '';
            const input = document.getElementById('q');
            if (input) input.value = query;
            switchView('search');
            if (query !== '') runSearch();
            return;
        }

        if (clean === '/collection/tracks') {
            switchView('favorites');
            return;
        }

        if (clean === '/history') {
            switchView('history');
            return;
        }

        if (clean === '/playlists') {
            switchView('home');
            return;
        }

        if (clean === '/studio') {
            renderStudioRoute();
            return;
        }

        if (clean.startsWith('/studio/collection/')) {
            const collectionId = clean.slice('/studio/collection/'.length);
            if (collectionId) renderStudioCollection(collectionId);
            return;
        }

        if (clean === '/wave') {
            switchView('wave');
            return;
        }

        if (clean === '/podcasts') {
            switchView('podcasts');
            return;
        }

        if (clean.startsWith('/playlist/')) {
            const id = clean.slice('/playlist/'.length);
            if (id) renderPlaylistRoute(id);
            return;
        }

        if (clean === '/queue') {
            const popover = document.getElementById('queuePopover');
            if (popover && popover.classList.contains('hidden')) toggleQueuePopover();
            return;
        }

        if (clean.startsWith('/user/')) {
            renderProfileRoute();
            return;
        }

        const artistMatch = clean.match(/^\/artist\/([^/]+)\/([^/]+)$/);

        if (artistMatch) {
            renderDetailPage('artist', artistMatch[1], artistMatch[2], history.state && history.state.detail);
            return;
        }

        const albumMatch = clean.match(/^\/album\/([^/]+)\/([^/]+)$/);

        if (albumMatch) {
            renderDetailPage('album', albumMatch[1], albumMatch[2], history.state && history.state.detail);
            return;
        }

        switchView('home');
    }

    function initialRoute() {
        if (window.location.pathname && window.location.pathname !== '/') {
            renderRoute(window.location.pathname);
        } else {
            switchView('home');
        }
    }

    window.addEventListener('popstate', function () {
        if (!state.playerReady) return;
        renderRoute(window.location.pathname);
    });

    navBtns.forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (btn.dataset.view) navigateView(btn.dataset.view);
        });
    });

    // ==================== ОТРИСОВКА СПИСКА ====================

    function renderTrackRows(container, tracks, options) {
        container.textContent = '';

        const fragment = document.createDocumentFragment();

        tracks.forEach(function (track, index) {
            const row = renderTrackRow(track, index, tracks, options);
            row._trackData = track;
            row._queueData = tracks;
            row._queueIndex = index;
            fragment.appendChild(row);
        });

        container.appendChild(fragment);
    }

    function renderTrackRow(track, index, queue, options) {
        const isYa = isYandexTrack(track);
        const row = el('div', 'track-row');
        const rowUid = String(track.uid || track.id);

        row.dataset.trackId = String(track.id);
        row.dataset.uid = rowUid;
        row.tabIndex = 0;

        const cover = coverImage();
        cover.alt = '';
        cover.loading = 'lazy';
        cover.src = safeMediaUrl(
            track.coverSmall || track.cover,
            'assets/img/cover-default.svg'
        );
        cover.addEventListener('error', function () {
            cover.src = 'assets/img/cover-default.svg';
        });
        const coverWrap = el('div', 'track-row-cover');
        coverWrap.appendChild(cover);
        row.appendChild(coverWrap);

        const quickPlay = el('span', 'track-row-cover-play', '▶');
        quickPlay.setAttribute('role', 'button');
        quickPlay.setAttribute('tabindex', '0');
        quickPlay.setAttribute('aria-label', 'Воспроизвести трек');
        quickPlay.addEventListener('click', function (event) {
            event.stopPropagation();
            if (state.track && trackIdentity(state.track) === trackIdentity(track)) {
                togglePlay();
            } else {
                playQueue(queue, index);
            }
        });
        quickPlay.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter' && event.key !== ' ') return;
            event.preventDefault();
            event.stopPropagation();
            quickPlay.click();
        });
        coverWrap.appendChild(quickPlay);

        const info = el('div', 'track-row-info');
        const titleLine = el('div', 'track-row-title', track.title || 'Без названия');

        if (track.explicit) {
            titleLine.appendChild(el('span', 'explicit-badge', 'E'));
        }

        info.appendChild(titleLine);

        const albumLine = track.album || track.podcast;

        if (albumLine && albumLine !== track.title) {
            info.appendChild(el('div', 'track-row-album', albumLine));
        }

        const artistName = track.author || track.artist || 'VARO SOUND';
        const artistLine = el('div', 'track-row-artist', artistName);

        if (track.sourceLabel && track.source !== 'yandex') {
            artistLine.appendChild(el(
                'span',
                'track-row-source',
                track.sourceLabel
            ));
        }

        info.appendChild(artistLine);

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

        const playedAt = track.played_at
            || (options && options.playedAt ? options.playedAt[track.uid || track.id] : '');

        if (playedAt) {
            row.appendChild(el('div', 'track-row-played', historyDateLabel(playedAt)));
        }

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

    // ==================== ЕДИНЫЙ ПОИСК ИСТОЧНИКОВ ====================

    function scheduleSearch() {
        window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(runSearch, SEARCH_DEBOUNCE);
    }

    function runSearch() {
        const input = document.getElementById('q');
        const query = input ? input.value.trim() : '';
        const clearBtn = document.getElementById('searchClear');
        const browse = document.getElementById('searchBrowse');
        const typeFilters = document.getElementById('searchTypeFilters');
        const sourceInline = document.getElementById('searchSourceInline');

        if (clearBtn) clearBtn.classList.toggle('hidden', query === '');
        if (browse) browse.hidden = query !== '';
        if (typeFilters) typeFilters.hidden = query === '';
        if (sourceInline) sourceInline.hidden = query === '';

        if (state.view === 'search') {
            const route = '/search' + (query === '' ? '' : '/' + encodeURIComponent(query));

            if (window.location.pathname !== route) {
                window.history.replaceState({ view: 'search' }, '', route);
            }
        }

        if (query === '') {
            const results = document.getElementById('yandexSearchResults');
            const hint = document.getElementById('yandexSearchHint');
            if (results) results.textContent = '';
            if (hint) {
                hint.textContent = 'Введите запрос — ищем в Spotify, Яндекс Музыке и VK.';
                hint.classList.remove('hidden');
            }
            return;
        }

        multiSourceSearch(query, state.searchSource);
    }

    function setSearchSource(source) {
        if (['all', 'spotify', 'yandex', 'vk', 'varo'].indexOf(source) === -1) {
            source = 'all';
        }

        state.searchSource = source;

        try {
            localStorage.setItem(SEARCH_SOURCE_KEY, source);
        } catch (error) {
            // ignore
        }

        document.querySelectorAll('[data-search-source]').forEach(function (button) {
            button.classList.toggle(
                'active',
                button.dataset.searchSource === source
            );
            button.setAttribute(
                'aria-selected',
                button.dataset.searchSource === source ? 'true' : 'false'
            );
        });

        if (state.view !== 'search') {
            switchView('search');
            return;
        }

        runSearch();
    }

    function restoreSearchSource() {
        let source = 'all';

        try {
            source = localStorage.getItem(SEARCH_SOURCE_KEY) || 'all';
        } catch (error) {
            source = 'all';
        }

        if (['all', 'spotify', 'yandex', 'vk', 'varo'].indexOf(source) === -1) {
            source = 'all';
        }

        state.searchSource = source;

        document.querySelectorAll('[data-search-source]').forEach(function (button) {
            button.classList.toggle(
                'active',
                button.dataset.searchSource === source
            );
        });
    }

    function readSearchHistory() {
        try {
            const raw = localStorage.getItem(SEARCH_HISTORY_KEY);
            const parsed = raw ? JSON.parse(raw) : [];
            return Array.isArray(parsed) ? parsed : [];
        } catch (error) {
            return [];
        }
    }

    function renderSearchHistory() {
        const panel = document.getElementById('searchHistoryPanel');
        const list = document.getElementById('searchHistoryList');
        const clear = document.getElementById('searchHistoryClear');

        if (!panel || !list) return;

        const history = readSearchHistory();
        list.textContent = '';

        if (history.length === 0) {
            list.appendChild(el('p', 'search-empty', 'Пока нет запросов.'));
            if (clear) clear.hidden = true;
            return;
        }

        if (clear) clear.hidden = false;

        history.forEach(function (item) {
            const button = el('button', 'search-history-item');
            button.type = 'button';
            const image = document.createElement('img');
            image.src = safeMediaUrl(item.coverSmall || item.cover, 'assets/img/cover-default.svg');
            image.alt = '';
            image.loading = 'lazy';
            image.decoding = 'async';
            const copy = el('span', 'search-history-copy');
            copy.appendChild(el('strong', '', item.title || item.query || 'Поиск'));
            copy.appendChild(el('small', '', item.subtitle || 'История поиска'));
            button.appendChild(image);
            button.appendChild(copy);
            button.addEventListener('click', function () {
                const input = document.getElementById('q');
                if (input) input.value = item.query || item.title || '';
                hideSearchHistory();
                if (input && input.value.trim() !== '') {
                    pushRoute('/search/' + encodeURIComponent(input.value.trim()), { view: 'search' });
                    switchView('search');
                    runSearch();
                }
            });
            list.appendChild(button);
        });
    }

    function showSearchHistory() {
        const panel = document.getElementById('searchHistoryPanel');
        const input = document.getElementById('q');

        if (!panel || !input || input.value.trim() !== '') return;

        renderSearchHistory();
        panel.classList.remove('hidden');
        document.querySelector('.topbar-search-zone')?.classList.remove('sources-open');
    }

    function hideSearchHistory() {
        document.getElementById('searchHistoryPanel')?.classList.add('hidden');
    }

    function rememberSearch(query, data) {
        if (!query) return;

        const best = (data.artists && data.artists[0])
            || (data.albums && data.albums[0])
            || (data.tracks && data.tracks[0])
            || null;
        const title = best
            ? (best.name || best.title || query)
            : query;
        const subtitle = best
            ? ((best.type === 'artist' ? 'Исполнитель' : (best.type === 'album' ? 'Альбом' : 'Трек'))
                + ' • ' + (best.sourceLabel || 'VARO SOUND'))
            : 'История поиска';

        const history = readSearchHistory().filter(function (item) {
            return String(item.query || '').toLowerCase() !== query.toLowerCase();
        });

        history.unshift({
            query: query,
            title: title,
            subtitle: subtitle,
            cover: best ? safeMediaUrl(best.cover, '') : ''
        });

        try {
            localStorage.setItem(SEARCH_HISTORY_KEY, JSON.stringify(history.slice(0, 8)));
        } catch (error) {
            // ignore
        }
    }

    function refreshCarousel(carousel) {
        const track = carousel.querySelector('.home-carousel-track');
        const prev = carousel.querySelector('[data-carousel-prev]');
        const next = carousel.querySelector('[data-carousel-next]');

        if (!track || !prev || !next) return;

        const max = track.scrollWidth - track.clientWidth;
        const atStart = track.scrollLeft <= 2;
        const atEnd = max <= 2 || track.scrollLeft >= max - 2;

        prev.hidden = atStart;
        next.hidden = atEnd;
    }

    function initCarousels(root) {
        const scope = root || document;

        scope.querySelectorAll('[data-carousel]').forEach(function (carousel) {
            if (carousel.dataset.carouselReady === '1') {
                refreshCarousel(carousel);
                return;
            }

            carousel.dataset.carouselReady = '1';

            const track = carousel.querySelector('.home-carousel-track');
            const prev = carousel.querySelector('[data-carousel-prev]');
            const next = carousel.querySelector('[data-carousel-next]');

            if (!track || !prev || !next) return;

            const scroll = function (direction) {
                track.scrollBy({
                    left: direction * Math.max(220, track.clientWidth * 0.82),
                    behavior: 'smooth'
                });
            };

            prev.addEventListener('click', function () { scroll(-1); });
            next.addEventListener('click', function () { scroll(1); });
            track.addEventListener('scroll', function () { refreshCarousel(carousel); }, { passive: true });
            window.addEventListener('resize', function () { refreshCarousel(carousel); });

            refreshCarousel(carousel);
            window.setTimeout(function () { refreshCarousel(carousel); }, 80);
        });
    }

    async function multiSourceSearch(query, source) {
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
            hint.textContent = 'Начните вводить название — ищем в Spotify, Яндекс Музыке, VK и VARO SOUND.';
            return;
        }

        hint.classList.add('hidden');
        results.appendChild(buildSearchSkeleton());

        try {
            const params = new URLSearchParams();
            params.set('q', query);
            params.set('source', source);

            const data = await api('api/music_search.php?' + params.toString());
            renderUnifiedResults(data, query);
        } catch (error) {
            results.textContent = '';
            errorBox.textContent = error.message || 'Не удалось выполнить поиск.';
        }
    }

    function buildSearchSkeleton() {
        const wrap = el('div', 'search-skeleton');
        const grid = el('div', 'search-skeleton-grid');

        for (let i = 0; i < 4; i++) {
            const card = el('div', 'search-skeleton-card');
            card.appendChild(el('div', 'skeleton-block'));
            grid.appendChild(card);
        }

        wrap.appendChild(grid);

        for (let i = 0; i < 7; i++) {
            wrap.appendChild(el('div', 'search-skeleton-row'));
        }

        return wrap;
    }

    function renderUnifiedResults(data, query) {
        const results = document.getElementById('yandexSearchResults');
        const errorBox = document.getElementById('yandexSearchError');

        if (!results) return;

        state.lastSearchData = data;
        state.lastSearchQuery = query;
        results.textContent = '';
        errorBox.textContent = '';

        const tracks = Array.isArray(data.tracks) ? data.tracks : [];
        const artists = Array.isArray(data.artists) ? data.artists : [];
        const albums = Array.isArray(data.albums) ? data.albums : [];
        const playlists = Array.isArray(data.playlists) ? data.playlists : [];
        const sources = data.sources || {};

        const searchBest = function (item) {
            const q = document.getElementById('q');
            if (q) q.value = item.name || item.title || '';
            setSearchSource('all');
        };

        const bestItem = artists[0] || albums[0] || tracks[0];

        if (bestItem) {
            const best = el('button', 'search-best-card search-best-card--wide');
            best.type = 'button';
            best.dataset.searchGroup = 'tracks';
            if (bestItem.type === 'artist') best.classList.add('search-best-card--artist');
            const bestCover = coverImage();
            bestCover.src = safeMediaUrl(
                bestItem.cover || (tracks[0] && tracks[0].cover),
                'assets/img/cover-default.svg'
            );
            bestCover.alt = '';
            bestCover.addEventListener('error', function () {
                bestCover.src = 'assets/img/cover-default.svg';
            });
            const bestInfo = el('div', 'search-best-info');
            bestInfo.appendChild(el(
                'small',
                '',
                bestItem.type === 'artist' || bestItem.type === 'album'
                    ? 'Лучший результат'
                    : 'Лучший трек'
            ));
            bestInfo.appendChild(el('strong', '', bestItem.title || bestItem.name || query));
            bestInfo.appendChild(el(
                'span',
                '',
                bestItem.artist || (bestItem.type === 'artist' ? 'Исполнитель' : (bestItem.year || ''))
            ));
            const bestPlay = el('span', 'search-best-play', '▶');
            best.appendChild(bestCover);
            best.appendChild(bestInfo);
            best.appendChild(bestPlay);
            best.addEventListener('click', function () {
                if (bestItem.type === 'track' || tracks.indexOf(bestItem) >= 0) {
                    playQueue([bestItem], 0);
                } else if (bestItem.type === 'artist') {
                    navigateArtist(bestItem);
                } else {
                    navigateAlbum(bestItem);
                }
            });
            results.appendChild(best);
        }

        const makeCard = function (item, kind, index) {
            const card = el('button', kind === 'artist' ? 'home-artist-card' : 'home-track-card');
            card.type = 'button';

            if (kind === 'artist') {
                const avatar = el('div', 'home-artist-avatar');
                const image = coverImage();
                image.src = safeMediaUrl(item.coverSmall || item.cover, 'assets/img/cover-default.svg');
                avatar.appendChild(image);
                card.appendChild(avatar);
                card.appendChild(el('h3', '', item.name || item.title || 'Исполнитель'));
                card.appendChild(el('p', '', 'Исполнитель'));
            } else {
                const wrap = el('div', 'home-cover-wrap');
                const image = coverImage();
                image.src = safeMediaUrl(item.coverSmall || item.cover, 'assets/img/cover-default.svg');
                wrap.appendChild(image);
                const play = el('button', 'home-play', '▶');
                play.type = 'button';
                play.addEventListener('click', function (event) {
                    event.stopPropagation();
                    if (kind === 'track') {
                        playQueue(tracks, index);
                    } else if (kind === 'artist') {
                        navigateArtist(item);
                    } else {
                        navigateAlbum(item);
                    }
                });
                wrap.appendChild(play);
                card.appendChild(wrap);
                const cardTitle = el('h3', '', item.title || item.name || '');
                if (kind === 'track' && item.explicit) {
                    cardTitle.appendChild(el('span', 'explicit-badge', 'E'));
                }
                card.appendChild(cardTitle);
                card.appendChild(el('p', '', item.artist || item.year || ''));
            }

            card.addEventListener('click', function () {
                if (kind === 'artist') {
                    navigateArtist(item);
                } else if (kind === 'album') {
                    navigateAlbum(item);
                } else if (kind === 'track') {
                    playQueue(tracks, index);
                }
            });
            return card;
        };

        const carouselSection = function (title, items, kind, group) {
            const section = el('section', 'search-section');
            section.dataset.searchGroup = group;
            const head = el('div', 'search-section-head');
            head.appendChild(el('h3', '', title));
            section.appendChild(head);

            const carousel = el('div', 'home-carousel');
            carousel.dataset.carousel = '';
            const prev = el('button', 'home-carousel-arrow home-carousel-arrow--prev', '‹');
            prev.type = 'button';
            prev.dataset.carouselPrev = '';
            const next = el('button', 'home-carousel-arrow home-carousel-arrow--next', '›');
            next.type = 'button';
            next.dataset.carouselNext = '';
            const track = el('div', 'home-carousel-track');
            items.slice(0, 12).forEach(function (item, index) {
                track.appendChild(makeCard(item, kind, index));
            });
            carousel.appendChild(prev);
            carousel.appendChild(track);
            carousel.appendChild(next);
            section.appendChild(carousel);
            results.appendChild(section);
        };

        if (tracks.length > 0) {
            carouselSection('С участием артиста', tracks, 'track', 'tracks');
        }

        if (albums.length > 0) {
            carouselSection('Альбомы', albums, 'album', 'albums');
        }

        if (artists.length > 0) {
            carouselSection('Исполнители', artists, 'artist', 'artists');
        }

        if (tracks.length > 0) {
            const trackPane = el('div', 'search-track-pane');
            trackPane.dataset.searchGroup = 'tracks';
            trackPane.appendChild(el('h3', '', 'Треки'));
            const list = el('div', 'track-list-view');
            renderTrackRows(list, tracks);
            trackPane.appendChild(list);
            results.appendChild(trackPane);
        }

        const playlistsSection = el('section', 'search-section');
        playlistsSection.dataset.searchGroup = 'playlists';
        const playlistsHead = el('div', 'search-section-head');
        playlistsHead.appendChild(el('h3', '', 'Плейлисты'));
        playlistsSection.appendChild(playlistsHead);
        const playlistsList = el('div', 'home-card-grid');
        playlistsSection.appendChild(playlistsList);
        results.appendChild(playlistsSection);

        if (playlists.length > 0) {
            playlists.slice(0, 12).forEach(function (item, index) {
                playlistsList.appendChild(makeCard(item, 'album', index));
            });
        } else {
            loadSearchPlaylists(query, playlistsList);
        }

        if (tracks.length === 0 && artists.length === 0 && albums.length === 0) {
            results.appendChild(el('p', 'search-empty', 'Ничего не найдено.'));
        }

        const unavailable = Object.keys(sources).filter(function (key) {
            return sources[key] && sources[key].ok === false;
        });

        if (unavailable.length > 0) {
            const note = el(
                'p',
                'form-error',
                'Недоступны: ' + unavailable.map(function (key) {
                    return (sources[key].label || key)
                        + (sources[key].error ? ' (' + sources[key].error + ')' : '');
                }).join('; ')
            );
            results.appendChild(note);
        }

        applySearchTypeFilter();
        initCarousels(results);
        rememberSearch(query, data);

        updateSeo({
            title: 'Поиск: ' + query + ' — VARO SOUND',
            description: 'Результаты поиска «' + query + '» по Spotify, Яндекс Музыке и VK.',
            type: 'website'
        });
    }

    function applySearchTypeFilter() {
        const results = document.getElementById('yandexSearchResults');
        if (!results) return;

        const type = state.searchType || 'all';

        results.querySelectorAll('[data-search-group]').forEach(function (group) {
            group.hidden = type !== 'all' && group.dataset.searchGroup !== type;
        });
    }

    async function loadSearchPlaylists(query, container) {
        if (!container) return;

        container.textContent = '';

        try {
            const data = await api('api/playlists.php');
            const needle = String(query || '').toLowerCase();
            const playlists = (data.playlists || []).filter(function (playlist) {
                return needle === ''
                    || String(playlist.name || '').toLowerCase().includes(needle)
                    || String(playlist.description || '').toLowerCase().includes(needle);
            });

            if (playlists.length === 0) {
                container.appendChild(el('p', 'search-empty', 'Плейлисты не найдены.'));
                return;
            }

            playlists.forEach(function (playlist) {
                const card = el('button', 'home-track-card');
                card.type = 'button';
                const wrap = el('div', 'home-cover-wrap');
                wrap.appendChild(el('div', 'library-playlist-cover', '♫'));
                card.appendChild(wrap);
                card.appendChild(el('h3', '', playlist.name || 'Плейлист'));
                card.appendChild(el('p', '', (playlist.tracks_count || 0) + ' треков'));
                card.addEventListener('click', function () {
                    window.history.pushState({}, '', '/playlist/' + encodeURIComponent(playlist.id));
                    renderPlaylistRoute(playlist.id);
                });
                container.appendChild(card);
            });
        } catch (error) {
            container.appendChild(el('p', 'search-empty', 'Не удалось загрузить плейлисты.'));
        }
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
        cover.alt = '';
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
            cover.alt = '';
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
            cover.alt = '';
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
            backend: 'MediaElement',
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
            // URL и peaks передаются в load() для мгновенной отрисовки.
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

    /**
     * Детерминированные пики: волна появляется сразу, без декодирования
     * всего аудиофайла. Один и тот же трек всегда даёт один и тот же рисунок.
     */
    function deterministicPeaks(track, count) {
        const length = count || 160;
        const seedText = String(
            (track && (track.uid || track.id || track.title || '')) + '|' +
            (track && (track.artist || track.author || '')) + '|' +
            (track && track.duration || '')
        );
        let seed = 2166136261;

        for (let i = 0; i < seedText.length; i++) {
            seed ^= seedText.charCodeAt(i);
            seed = Math.imul(seed, 16777619);
        }

        const peaks = [];

        for (let i = 0; i < length; i++) {
            seed ^= seed << 13;
            seed ^= seed >>> 17;
            seed ^= seed << 5;
            const noise = ((seed >>> 0) % 1000) / 1000;
            const envelope = 0.35 + 0.65 * Math.sin((i / length) * Math.PI);
            const value = 0.08 + (noise * 0.72 + envelope * 0.2);
            peaks.push(Math.max(0.04, Math.min(1, value)));
        }

        return peaks;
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
        audioEl.preload = 'auto';

        try {
            audioEl.currentTime = 0;
        } catch (error) {
            // до загрузки метаданных браузер может запретить seek
        }

        const instance = state.wavesurfer;

        if (!instance) return;

        const expectedSrc = audioEl.src;
        const trackDuration = Math.max(0, Number(track.duration) || 0);
        const peaks = deterministicPeaks(track, 170);

        // Волна рисуется из peaks сразу — без ожидания загрузки/декодирования.
        instance.load(expectedSrc, peaks, trackDuration || undefined)
            .catch(function (error) {
                if (String(error && error.name) === 'AbortError') return;
                console.warn('WaveSurfer load:', error && error.message);
            });

        if (autoplay) {
            audioEl.play().catch(function (error) {
                handlePlayFailure(error);
            });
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
            waveCover.alt = '';
        }

        bp.cover.src = safeMediaUrl(track.coverSmall || track.cover, 'assets/img/cover-default.svg');
        bp.cover.alt = '';
        bp.title.textContent = track.title || '';
        bp.artist.textContent = artist;

        syncFullscreenPlayer(track);
        syncNowPlayingPanel(track);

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
        const restore = Boolean(options && options.restore);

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

        if (!restore) {
            startListenSession(track);
            recordHistory(track);
        }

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

        // Предзапрос следующего трека сразу, не дожидаясь 15 секунд до конца.
        preloadNextTrack();
        schedulePlayerSessionSave();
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
        loadYandexPodcasts().then(loadPodcastSources);
    }

    async function loadPodcastSources() {
        const spotifyTrack = document.getElementById('podcastSpotifyTrack');
        const sourcesTrack = document.getElementById('podcastSourcesTrack');
        const newTrack = document.getElementById('podcastNewTrack');

        if (!spotifyTrack || !sourcesTrack || !newTrack) return;

        spotifyTrack.textContent = '';
        sourcesTrack.textContent = '';
        newTrack.textContent = '';

        try {
            const data = await api('api/podcasts.php');
            const podcasts = Array.isArray(data.podcasts) ? data.podcasts : [];
            const spotify = podcasts.filter(function (item) { return item.source === 'spotify'; });
            const yandexVk = podcasts.filter(function (item) {
                return item.source === 'yandex' || item.source === 'vk';
            });

            const fill = function (node, items) {
                node.textContent = '';

                if (items.length === 0) {
                    node.appendChild(el('p', 'home-empty', 'Пока нет данных.'));
                    return;
                }

                items.forEach(function (item) {
                    node.appendChild(buildPodcastCard(item, function () {
                        if (item.audio) {
                            playQueue([{
                                uid: 'podcast_' + (item.id || item.trackId || item.title),
                                id: item.id || item.trackId,
                                source: item.source || 'spotify',
                                title: item.title || item.name,
                                artist: item.artist || item.author || item.sourceLabel,
                                author: item.artist || item.author || item.sourceLabel,
                                album: item.album || item.title,
                                cover: item.cover,
                                duration: item.duration || 0,
                                audio: item.audio,
                                isPodcast: true
                            }], 0);
                        } else if (item.source === 'yandex') {
                            openPodcastDetail(item.id, item);
                        }
                    }));
                });
            };

            fill(spotifyTrack, spotify);
            fill(sourcesTrack, yandexVk);
            fill(newTrack, yandexVk.slice(0, 12));
            initCarousels(document.getElementById('view-podcasts'));
        } catch (error) {
            // Дополнительные площадки не должны ломать основную подборку.
            [spotifyTrack, sourcesTrack, newTrack].forEach(function (node) {
                if (node && node.children.length === 0) {
                    node.appendChild(el('p', 'home-empty', 'Источник временно недоступен.'));
                }
            });
        }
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
            initCarousels(document.getElementById('view-podcasts'));
        } catch (error) {
            grid.textContent = '';
            errorBox.textContent = error.message || 'Не удалось загрузить подкасты.';
        }
    }

    function buildPodcastCard(podcast, onClick) {
        const card = el('button', 'podcast-card');
        card.type = 'button';

        const cover = coverImage();
        cover.alt = '';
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
            (podcast.sourceLabel ? podcast.sourceLabel + ' · ' : '')
            + (podcast.trackCount || podcast.count || 0) + ' выпусков'
        ));

        const quickPlay = el('span', 'podcast-card-play', '▶');
        quickPlay.setAttribute('role', 'button');
        quickPlay.setAttribute('tabindex', '0');
        quickPlay.setAttribute('aria-label', 'Воспроизвести подкаст');
        quickPlay.addEventListener('click', function (event) {
            event.stopPropagation();

            if (podcast.audio) {
                playQueue([podcast], 0);
            } else if (typeof onClick === 'function') {
                onClick();
            }
        });
        quickPlay.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter' && event.key !== ' ') return;
            event.preventDefault();
            event.stopPropagation();
            quickPlay.click();
        });
        card.appendChild(quickPlay);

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
                const rawId = String(row.track_id || '');
                const match = /^db_(\d+)$/.exec(rawId);
                const externalMatch = /^(ya|sp|vk)_(.+)$/.exec(rawId);
                const sourceMap = { ya: 'yandex', sp: 'spotify', vk: 'vk' };
                const numericId = match ? Number(match[1]) : rawId;

                return {
                    id: numericId,
                    uid: rawId,
                    track_key: rawId,
                    trackId: externalMatch ? externalMatch[2] : '',
                    source: externalMatch ? sourceMap[externalMatch[1]] : 'local',
                    title: row.track_title,
                    author: row.track_artist,
                    artist: row.track_artist,
                    audio: row.track_audio,
                    cover: row.track_cover,
                    duration: normalizeTrackDuration(row.duration)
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
                    track_cover: track.cover || '',
                    duration: normalizeTrackDuration(track.duration)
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

        const nowPanelFav = document.getElementById('nowPanelFav');
        if (nowPanelFav && state.track) {
            const uid = state.track.uid || ('db_' + state.track.id);
            const active = state.favorites.has(uid);
            nowPanelFav.classList.toggle('is-fav', active);
            nowPanelFav.textContent = active ? '♥' : '♡';
        }
    }

    // ==================== ПЛЕЙЛИСТЫ ====================

    async function loadPlaylists() {
        const container = document.getElementById('playlistsList');

        if (!container) {
            window.dispatchEvent(new CustomEvent('varo:playlists-changed'));
            return;
        }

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

                if (playlist.cover) {
                    const cover = el('img', 'playlist-card-cover');
                    cover.src = safeMediaUrl(playlist.cover, 'assets/img/cover-default.svg');
                    cover.alt = '';
                    cover.loading = 'lazy';
                    card.appendChild(cover);
                } else {
                    card.appendChild(el('span', 'playlist-card-icon', '🗂️'));
                }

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
        const detail = document.getElementById('playlistDetail');
        const list = document.getElementById('playlistTracksList');

        if (detail) detail.classList.remove('hidden');
        if (list) {
            list.textContent = '';
            list.appendChild(detailSkeleton());
        }

        try {
            const data = await api('api/playlists.php?id=' + encodeURIComponent(playlistId));
            const playlist = data.playlist;
            state.currentPlaylist = playlist;

            document.getElementById('playlistDetailName').textContent = playlist.name;
            document.getElementById('playlistDetailMeta').textContent =
                (playlist.description || 'Без описания')
                + (playlist.is_public ? ' · публичный' : ' · приватный');

            detail.classList.remove('hidden');

            const deleteBtn = document.getElementById('playlistDelete');
            deleteBtn.classList.toggle('hidden', !playlist.is_owner);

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
            if (list) {
                list.textContent = '';
                list.appendChild(el('p', 'form-error', error.message));
            }
            console.warn(error.message);
        }
    }

    function playlistTrackBody(action, playlistId, track) {
        const body = { action: action, playlist_id: playlistId };
        const external = externalTrackPayload(track);

        if (external) {
            body.source = external.source;
            body.external_id = external.external_id;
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
        const external = externalTrackPayload(track);

        if (external) {
            Object.assign(body, external, {
                title: track.title || '',
                artist: track.artist || track.author || '',
                album: track.album || track.podcast || '',
                duration: track.duration || 0,
                cover: track.cover || ''
            });
        } else {
            body.track_id = trackNumericId(track);
        }

        if (!body.track_id && !body.external_id) {
            errorBox.textContent = 'Не удалось определить трек для добавления.';
            return;
        }

        try {
            await api('api/playlist_tracks.php', {
                method: 'POST',
                body: body
            });
            closePlaylistPicker();
            showToast('Трек добавлен в плейлист');
            window.dispatchEvent(new CustomEvent('varo:playlists-changed'));

            const playlistRoute = /^\/playlist\/(\d+)\/?$/.exec(window.location.pathname);
            if (playlistRoute) renderPlaylistRoute(playlistRoute[1]);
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

    let fsPlayerOpen = false;
    let fsCloseTimer = 0;
    let fsIdleTimer = 0;

    function fsWake() {
        if (!fsPlayerOpen) return;
        const overlay = document.getElementById('fsPlayer');
        if (!overlay) return;
        overlay.classList.remove('fs-ui-hidden');
        document.body.classList.remove('fs-ui-hidden');
        window.clearTimeout(fsIdleTimer);
        fsIdleTimer = window.setTimeout(function () {
            if (!fsPlayerOpen) return;
            overlay.classList.add('fs-ui-hidden');
            document.body.classList.add('fs-ui-hidden');
        }, 3000);
    }

    function syncNowPlayingPanel(track) {
        if (!track) return;

        const cover = safeMediaUrl(track.cover, 'assets/img/cover-default.svg');
        const artist = track.author || track.artist || 'Неизвестный исполнитель';
        const coverNode = document.getElementById('nowPanelCover');
        const title = document.getElementById('nowPanelTitle');
        const artistNode = document.getElementById('nowPanelArtist');
        const context = document.getElementById('nowPanelContext');
        const about = document.getElementById('nowPanelAbout');
        const panel = document.getElementById('nowPlayingPanel');

        if (coverNode) {
            coverNode.src = cover;
            coverNode.alt = '';
        }
        if (title) title.textContent = track.title || 'Трек';
        if (artistNode) artistNode.textContent = artist;
        if (context) context.textContent = (track.sourceLabel || 'VARO SOUND').toUpperCase();
        if (about) {
            about.textContent = track.album
                ? 'Трек из «' + track.album + '». Исполнитель: ' + artist + '.'
                : 'Исполнитель: ' + artist + '.';
        }
        if (panel) panel.dataset.trackId = String(track.id || track.uid || '');
    }

    function syncFullscreenPlayer(track) {
        if (!track) return;

        const cover = safeMediaUrl(track.cover, 'assets/img/cover-default.svg');
        const artist = track.author || track.artist || 'Неизвестный исполнитель';
        const coverNode = document.getElementById('fsCover');
        const backdrop = document.getElementById('fsBackdrop');
        const title = document.getElementById('fsTitle');
        const artistNode = document.getElementById('fsArtist');

        if (coverNode) {
            coverNode.src = cover;
            coverNode.alt = '';
        }

        if (backdrop) backdrop.src = cover;
        if (title) title.textContent = track.title || 'Трек';
        if (artistNode) artistNode.textContent = artist;
    }

    function openFullscreenPlayer() {
        const overlay = document.getElementById('fsPlayer');

        if (!overlay || !state.track) return;

        fsPlayerOpen = true;
        window.clearTimeout(fsCloseTimer);
        syncFullscreenPlayer(state.track);
        overlay.classList.remove('hidden');
        overlay.setAttribute('aria-hidden', 'false');
        document.body.classList.add('fs-open');

        requestAnimationFrame(function () {
            overlay.classList.add('is-open');
        });
        fsWake();

        if (window.WaveVisualizer) {
            window.WaveVisualizer.stop();
            window.WaveVisualizer.start('fullscreenVisualizer');
        }
    }

    function closeFullscreenPlayer() {
        const overlay = document.getElementById('fsPlayer');

        if (!overlay) return;

        fsPlayerOpen = false;
        window.clearTimeout(fsIdleTimer);
        overlay.classList.remove('is-open');
        overlay.classList.remove('fs-ui-hidden');
        overlay.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('fs-ui-hidden');
        document.body.classList.remove('fs-open');

        window.clearTimeout(fsCloseTimer);
        fsCloseTimer = window.setTimeout(function () {
            overlay.classList.add('hidden');
        }, 380);

        if (window.WaveVisualizer) {
            window.WaveVisualizer.stop();

            if (state.view === 'wave') {
                window.WaveVisualizer.start();
            }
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

    // ==================== ИСТОРИЯ ПРОСЛУШИВАНИЯ ====================

    let historyPage = 1;
    let historyItems = [];

    function historyTrackKey(track) {
        if (!track) return '';

        if (track.track_key) return String(track.track_key);

        const numericId = trackNumericId(track);
        if (numericId !== null) return 'db_' + numericId;

        const source = String(track.source || (isYandexTrack(track) ? 'yandex' : '')).toLowerCase();
        const rawUid = String(track.uid || track.id || '');

        if (source === 'yandex') {
            const id = yandexTrackId(track);
            if (id !== '') return 'ya_' + id;
        }

        if (source === 'spotify') {
            const id = String(track.trackId || sourceId(track, 'track') || rawUid)
                .replace(/^sp_(track_)?/, '');
            if (/^[A-Za-z0-9]{10,40}$/.test(id)) return 'sp_' + id;
        }

        if (source === 'vk') {
            const ownerId = String(track.ownerId || '');
            const audioId = String(track.trackId || rawUid.replace(/^vk_-?\d+_/, ''));
            if (/^-?\d+$/.test(ownerId) && /^\d+$/.test(audioId)) {
                return 'vk_' + ownerId + '_' + audioId;
            }
        }

        if (/^(db|ya|sp|vk)_/.test(rawUid)) return rawUid;

        return trackIdentity(track);
    }

    function recordHistory(track) {
        if (!track || !state.playerReady) return;

        const key = historyTrackKey(track);
        if (key === '') return;

        const payload = {
            track_key: key,
            source: track.source || 'local',            title: track.title || 'Без названия',
            artist: track.author || track.artist || '',
            album: track.album || '',
            cover: safeMediaUrl(track.cover, ''),
            duration: Math.max(0, Math.round(Number(track.duration) || 0)),
            audio: safeMediaUrl(track.audio, '')
        };

        api('api/history.php', {
            method: 'POST',
            body: payload
        }).then(function () {
            if (state.view === 'history') loadHistory(1);
        }).catch(function () {
            // История не должна ломать воспроизведение.
        });
    }

    function historyDateLabel(value) {
        const date = new Date(String(value || '').replace(' ', 'T'));

        if (Number.isNaN(date.getTime())) return '';

        const today = new Date();
        const sameDay = date.toDateString() === today.toDateString();

        return sameDay
            ? 'Сегодня, ' + date.toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit' })
            : date.toLocaleDateString('ru-RU', {
                day: 'numeric',
                month: 'short',
                hour: '2-digit',
                minute: '2-digit'
            });
    }

    async function loadHistory(page, append) {
        const list = document.getElementById('historyList');
        const empty = document.getElementById('historyEmpty');
        const more = document.getElementById('historyMore');

        if (!list) return;

        if (!append) {
            historyPage = 1;
            list.textContent = '';
            list.appendChild(el('div', 'history-loading shimmer-block'));
        }

        try {
            const data = await api('api/history.php?page=' + Math.max(1, page || 1) + '&per_page=40');
            const items = Array.isArray(data.items) ? data.items : [];

            if (!append) {
                historyItems = [];
                list.textContent = '';
            }

            historyItems = historyItems.concat(items);
            historyPage = Math.max(1, Number(data.page) || 1);

            if (historyItems.length === 0) {
                list.textContent = '';
                empty?.classList.remove('hidden');
            } else {
                empty?.classList.add('hidden');
                renderHistory(historyItems);
            }

            if (more) more.classList.toggle('hidden', !data.has_more);
        } catch (error) {
            if (!append) {
                list.textContent = '';
                list.appendChild(el('div', 'empty-state', error.message || 'Не удалось загрузить историю.'));
            }
        }
    }

    function renderHistory(items) {
        const list = document.getElementById('historyList');
        if (!list) return;

        const tracks = items.map(function (item) {
            return {
                uid: item.track_key || ('history_' + item.id),
                id: item.track_key || item.id,
                track_key: item.track_key || '',
                source: item.source,
                title: item.title,
                artist: item.artist,
                author: item.artist,
                album: item.album,
                cover: item.cover,
                duration: item.duration,
                audio: item.audio,
                played_at: item.played_at,
                isPodcast: Number(item.duration) > 1200
            };
        });

        renderTrackRows(list, tracks, { history: true });
    }

    function initHistoryControls() {
        document.getElementById('historyMore')?.addEventListener('click', function () {
            loadHistory(historyPage + 1, true);
        });

        const clearOverlay = document.getElementById('historyClearOverlay');
        const clearError = document.getElementById('historyClearError');

        function closeClearDialog() {
            clearOverlay?.classList.add('hidden');
            if (clearError) clearError.textContent = '';
        }

        document.getElementById('historyClear')?.addEventListener('click', function () {
            if (clearError) clearError.textContent = '';
            clearOverlay?.classList.remove('hidden');
        });

        document.getElementById('historyClearCancel')?.addEventListener('click', closeClearDialog);
        document.getElementById('historyClearClose')?.addEventListener('click', closeClearDialog);
        clearOverlay?.addEventListener('click', function (event) {
            if (event.target.id === 'historyClearOverlay') closeClearDialog();
        });

        document.getElementById('historyClearConfirm')?.addEventListener('click', async function () {
            const button = this;
            button.disabled = true;

            try {
                await api('api/history.php', { method: 'DELETE' });
                historyItems = [];
                closeClearDialog();
                await loadHistory(1);
                showToast('История очищена');
            } catch (error) {
                if (clearError) {
                    clearError.textContent = error.message || 'Не удалось очистить историю.';
                }
            } finally {
                button.disabled = false;
            }
        });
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

        schedulePlayerSessionSave();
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
            initialRoute();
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
            schedulePlayerSessionSave();
        });

        audioEl.addEventListener('loadedmetadata', function () {
            if (!state.track || state.pendingResumeTime <= 0) return;

            const duration = Number.isFinite(audioEl.duration) ? audioEl.duration : 0;
            const target = duration > 2
                ? Math.min(state.pendingResumeTime, duration - 1)
                : state.pendingResumeTime;

            try {
                audioEl.currentTime = Math.max(0, target);
            } catch (error) {
                // seek может быть запрещён до готовности метаданных
            }

            const shouldPlay = state.pendingResumeAutoplay;
            state.pendingResumeTime = 0;
            state.pendingResumeAutoplay = false;

            if (shouldPlay) {
                audioEl.play().catch(handlePlayFailure);
            }
        });

        audioEl.addEventListener('play', schedulePlayerSessionSave);
        audioEl.addEventListener('pause', schedulePlayerSessionSave);

        window.addEventListener('pagehide', savePlayerSession);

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
        if (queueButton) queueButton.addEventListener('click', function () {
            const popover = document.getElementById('queuePopover');
            const willOpen = popover && popover.classList.contains('hidden');

            toggleQueuePopover();

            if (willOpen) {
                pushRoute('/queue', { view: 'queue' });
            } else if (window.location.pathname === '/queue') {
                window.history.pushState({ view: state.view }, '', '/');
            }
        });

        const queueClose = document.getElementById('queueClose');
        if (queueClose) {
            queueClose.addEventListener('click', function () {
                const popover = document.getElementById('queuePopover');
                if (popover) popover.classList.add('hidden');
            });
        }

        document.getElementById('fsClose')?.addEventListener('click', closeFullscreenPlayer);

        document.getElementById('nowPanelExpand')?.addEventListener('click', openFullscreenPlayer);
        document.getElementById('nowPanelAdd')?.addEventListener('click', function () {
            if (state.track) openPlaylistPicker(state.track);
        });
        document.getElementById('nowPanelFav')?.addEventListener('click', function () {
            if (state.track) toggleFavorite(state.track);
        });
        document.getElementById('nowPanelDownload')?.addEventListener('click', function () {
            if (state.track) downloadTrack(state.track, this);
        });

        document.querySelectorAll('#fsVisControls .vis-btn[data-vis]').forEach(function (button) {
            button.addEventListener('click', function () {
                if (window.WaveVisualizer) {
                    window.WaveVisualizer.setMode(button.dataset.vis || 'pulse');
                }
            });
        });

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

                if (fsPlayerOpen) {
                    closeFullscreenPlayer();
                } else {
                    openFullscreenPlayer();
                }
            });
        }

        ['mousemove', 'mousedown', 'touchstart', 'keydown'].forEach(function (eventName) {
            document.addEventListener(eventName, function () {
                if (fsPlayerOpen) fsWake();
            }, { passive: true });
        });

        // На мобильном клик по информации о треке тоже раскрывает плеер.
        const bpLeft = document.querySelector('.bp-left');

        bp.title?.addEventListener('click', function (event) {
            event.stopPropagation();
            if (!state.track) return;
            navigateAlbum({
                id: state.track.albumId || 'search',
                title: state.track.album || state.track.title,
                artist: state.track.artist,
                source: state.track.source || 'spotify',
                cover: state.track.cover
            });
        });

        bp.artist?.addEventListener('click', function (event) {
            event.stopPropagation();
            if (!state.track) return;
            const artist = state.track.author || state.track.artist || '';
            if (!artist) return;
            navigateArtist({
                id: 'search',
                name: artist,
                title: artist,
                source: state.track.source || 'spotify',
                cover: state.track.cover
            });
        });

        document.getElementById('nowPanelCover')?.addEventListener('click', function () {
            if (!state.track) return;
            navigateAlbum({
                id: state.track.albumId || 'search',
                title: state.track.album || state.track.title,
                artist: state.track.artist,
                source: state.track.source || 'spotify',
                cover: state.track.cover
            });
        });
        document.getElementById('nowPanelArtist')?.addEventListener('click', function () {
            if (!state.track) return;
            navigateArtist({
                id: 'search',
                name: state.track.author || state.track.artist || '',
                source: state.track.source || 'spotify',
                cover: state.track.cover
            });
        });

        if (bpLeft) {
            bpLeft.addEventListener('click', function (event) {
                if (window.innerWidth > 767) return;
                if (event.target.closest('button')) return;
                openFullscreenPlayer();
            });
        }

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && fsPlayerOpen) {
                closeFullscreenPlayer();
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

        ['bpDownload', 'nowPanelDownload'].forEach(function (id) {
            prepareDownloadButton(document.getElementById(id));
        });

        document.getElementById('bpDownload')?.addEventListener('click', function () {
            if (state.track) downloadTrack(state.track, this);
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

        restoreSearchSource();

        document.querySelectorAll('[data-search-source]').forEach(function (button) {
            button.addEventListener('click', function () {
                setSearchSource(button.dataset.searchSource || 'all');
                document.querySelector('.topbar-search-zone')?.classList.remove('sources-open');
            });
        });

        document.querySelectorAll('[data-search-type]').forEach(function (button) {
            button.addEventListener('click', function () {
                state.searchType = button.dataset.searchType || 'all';
                document.querySelectorAll('[data-search-type]').forEach(function (item) {
                    const selected = item === button;
                    item.classList.toggle('active', selected);
                    item.setAttribute('aria-selected', selected ? 'true' : 'false');
                });

                if (state.searchSource === 'vk' && state.lastSearchQuery) {
                    runSearch();
                } else {
                    applySearchTypeFilter();
                }
            });
        });

        const topbarCatalogBtn = document.getElementById('topbarCatalogBtn');
        const topbarSearchZone = document.querySelector('.topbar-search-zone');

        if (topbarCatalogBtn && topbarSearchZone) {
            topbarCatalogBtn.addEventListener('click', function (event) {
                event.stopPropagation();
                hideSearchHistory();
                topbarSearchZone.classList.toggle('sources-open');
            });

            document.addEventListener('click', function (event) {
                if (!event.target.closest('.topbar-search-zone')) {
                    topbarSearchZone.classList.remove('sources-open');
                }
            });
        }

        document.getElementById('searchForm')?.addEventListener('submit', function (event) {
            event.preventDefault();
            const input = document.getElementById('q');
            const query = input ? input.value.trim() : '';

            hideSearchHistory();

            if (query === '') {
                showSearchHistory();
                return;
            }

            const wasSearch = state.view === 'search';

            pushRoute('/search/' + encodeURIComponent(query), { view: 'search' });

            if (!wasSearch) {
                switchView('search');
            } else {
                runSearch();
            }
        });

        const searchInput = document.getElementById('q');

        document.querySelector('.topbar-search')?.addEventListener('click', function (event) {
            if (event.target.closest('button')) return;
            searchInput?.focus();
        });

        if (searchInput) {
            searchInput.addEventListener('focus', function () {
                if (searchInput.value.trim() === '') showSearchHistory();
            });

            searchInput.addEventListener('input', function () {
                hideSearchHistory();
            });
        }

        document.getElementById('searchClear')?.addEventListener('click', function () {
            if (searchInput) {
                searchInput.value = '';
                searchInput.focus();
            }
            hideSearchHistory();
            if (state.view === 'search') {
                window.history.replaceState({ view: 'search' }, '', '/search');
                runSearch();
            }
            showSearchHistory();
        });

        document.getElementById('searchHistoryClear')?.addEventListener('click', function () {
            try {
                localStorage.removeItem(SEARCH_HISTORY_KEY);
            } catch (error) {
                // ignore
            }
            renderSearchHistory();
        });

        document.addEventListener('click', function (event) {
            if (!event.target.closest('.topbar-search-zone')) hideSearchHistory();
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

        // Плейлисты: единое модальное окно создания/редактирования.
        function openPlaylistEditor(playlist) {
            const overlay = document.getElementById('playlistEditOverlay');
            const preview = document.getElementById('playlistCoverPreview');

            if (!overlay) return;

            state.editingPlaylist = playlist || null;
            state.playlistCoverData = '';
            document.getElementById('playlistEditTitle').textContent = playlist
                ? 'Изменить плейлист'
                : 'Создать плейлист';
            document.getElementById('playlistEditSubmit').textContent = playlist
                ? 'Сохранить'
                : 'Создать';
            document.getElementById('playlistEditName').value = playlist ? playlist.name : '';
            document.getElementById('playlistEditDescription').value = playlist
                ? (playlist.description || '')
                : '';
            document.getElementById('playlistEditPublic').checked = Boolean(playlist && playlist.is_public);
            document.getElementById('playlistEditError').textContent = '';
            document.getElementById('playlistEditDelete')?.classList.toggle('hidden', !playlist);
            preview.src = playlist && playlist.cover
                ? safeMediaUrl(playlist.cover, 'assets/img/cover-default.svg')
                : 'assets/img/cover-default.svg';
            document.getElementById('playlistCoverInput').value = '';
            overlay.classList.remove('hidden');
            window.setTimeout(function () {
                document.getElementById('playlistEditName')?.focus();
            }, 50);
        }

        window.openPlaylistEditor = openPlaylistEditor;

        function closePlaylistEditor() {
            document.getElementById('playlistEditOverlay')?.classList.add('hidden');
            state.editingPlaylist = null;
            state.playlistCoverData = '';
            state.pickerTrack = null;
        }

        let profileAvatarData = '';
        let profileBannerData = '';

        function openProfileEditor(user) {
            const data = user || window.APP_USER || {};

            profileAvatarData = '';
            profileBannerData = '';
            document.getElementById('profileEditName').value =
                data.display_name || data.username || '';
            document.getElementById('profileEditBio').value = data.bio || '';
            document.getElementById('profileAvatarPreview').src =
                safeMediaUrl(data.avatar_url, 'assets/img/cover-default.svg');
            document.getElementById('profileBannerPreview').src =
                safeMediaUrl(data.banner_url, 'assets/img/cover-default.svg');
            document.getElementById('profileEditError').textContent = '';
            document.getElementById('profileEditOverlay')?.classList.remove('hidden');
            window.setTimeout(function () {
                document.getElementById('profileEditName')?.focus();
            }, 50);
        }

        function closeProfileEditor() {
            document.getElementById('profileEditOverlay')?.classList.add('hidden');
            profileAvatarData = '';
            profileBannerData = '';
        }

        function bindProfileImageInput(inputId, previewId, type) {
            document.getElementById(inputId)?.addEventListener('change', function () {
                const file = this.files && this.files[0];
                const errorBox = document.getElementById('profileEditError');

                if (!file) return;

                if (!/^image\/(jpeg|png|webp)$/.test(file.type)
                    || file.size > 5 * 1024 * 1024) {
                    errorBox.textContent = 'Выберите JPG, PNG или WEBP до 5 МБ.';
                    this.value = '';
                    return;
                }

                const reader = new FileReader();
                reader.onload = function () {
                    const value = String(reader.result || '');
                    document.getElementById(previewId).src = value;

                    if (type === 'banner') {
                        profileBannerData = value;
                    } else {
                        profileAvatarData = value;
                    }

                    errorBox.textContent = '';
                };
                reader.readAsDataURL(file);
            });
        }

        bindProfileImageInput('profileAvatarInput', 'profileAvatarPreview', 'avatar');
        bindProfileImageInput('profileBannerInput', 'profileBannerPreview', 'banner');

        window.openProfileEditor = openProfileEditor;

        document.getElementById('profileEditClose')?.addEventListener('click', closeProfileEditor);
        document.getElementById('profileEditCancel')?.addEventListener('click', closeProfileEditor);
        document.getElementById('profileEditOverlay')?.addEventListener('click', function (event) {
            if (event.target.id === 'profileEditOverlay') closeProfileEditor();
        });

        document.getElementById('profileEditForm')?.addEventListener('submit', async function (event) {
            event.preventDefault();

            const errorBox = document.getElementById('profileEditError');
            const name = document.getElementById('profileEditName').value.trim();

            if (name === '') {
                errorBox.textContent = 'Введите имя.';
                return;
            }

            const body = {
                name: name,
                bio: document.getElementById('profileEditBio').value.trim()
            };

            if (profileAvatarData) body.avatar_data = profileAvatarData;
            if (profileBannerData) body.banner_data = profileBannerData;

            const submit = document.getElementById('profileEditSubmit');
            submit.disabled = true;
            errorBox.textContent = '';

            try {
                const data = await api('api/update_profile.php', {
                    method: 'POST',
                    body: body
                });

                window.APP_USER = Object.assign({}, window.APP_USER || {}, data.user || {});
                closeProfileEditor();
                window.location.reload();
            } catch (error) {
                errorBox.textContent = error.message;
            } finally {
                submit.disabled = false;
            }
        });

        let studioAvatarData = '';
        let studioBannerData = '';
        let studioCoverData = '';
        let studioUploadKind = 'music';
        let studioUploadBannerData = '';
        let studioAudioDuration = 0;

        function openStudioEditor(studio) {
            const data = studio || {};
            studioAvatarData = '';
            studioBannerData = '';
            document.getElementById('studioEditName').value = data.name || '';
            document.getElementById('studioEditBio').value = data.bio || '';
            document.getElementById('studioAvatarPreview').src =
                safeMediaUrl(data.avatar_url, 'assets/img/cover-default.svg');
            document.getElementById('studioBannerPreview').src =
                safeMediaUrl(data.banner_url, 'assets/img/cover-default.svg');
            document.getElementById('studioEditSubmit').textContent = data.id ? 'Сохранить' : 'Создать';
            document.getElementById('studioEditError').textContent = '';
            document.getElementById('studioEditOverlay')?.classList.remove('hidden');
        }

        function closeStudioEditor() {
            document.getElementById('studioEditOverlay')?.classList.add('hidden');
        }

        function bindStudioImage(inputId, previewId, kind) {
            document.getElementById(inputId)?.addEventListener('change', function () {
                const file = this.files && this.files[0];
                if (!file) return;

                const reader = new FileReader();
                reader.onload = function () {
                    const value = String(reader.result || '');
                    document.getElementById(previewId).src = value;

                    if (kind === 'avatar') studioAvatarData = value;
                    else if (kind === 'banner') studioBannerData = value;
                    else if (kind === 'upload-banner') studioUploadBannerData = value;
                    else studioCoverData = value;
                };
                reader.readAsDataURL(file);
            });
        }

        bindStudioImage('studioAvatarInput', 'studioAvatarPreview', 'avatar');
        bindStudioImage('studioBannerInput', 'studioBannerPreview', 'banner');
        bindStudioImage('studioCoverInput', 'studioCoverPreview', 'cover');
        bindStudioImage('studioUploadBannerInput', 'studioUploadBannerPreview', 'upload-banner');

        window.openStudioEditor = openStudioEditor;

        document.getElementById('studioEditClose')?.addEventListener('click', closeStudioEditor);
        document.getElementById('studioEditCancel')?.addEventListener('click', closeStudioEditor);
        document.getElementById('studioEditOverlay')?.addEventListener('click', function (event) {
            if (event.target.id === 'studioEditOverlay') closeStudioEditor();
        });

        document.getElementById('studioEditForm')?.addEventListener('submit', async function (event) {
            event.preventDefault();
            const errorBox = document.getElementById('studioEditError');
            const name = document.getElementById('studioEditName').value.trim();

            if (name === '') {
                errorBox.textContent = 'Введите название студии.';
                return;
            }

            const body = {
                action: 'create',
                name: name,
                bio: document.getElementById('studioEditBio').value.trim()
            };

            if (studioAvatarData) body.avatar_data = studioAvatarData;
            if (studioBannerData) body.banner_data = studioBannerData;

            const submit = document.getElementById('studioEditSubmit');
            submit.disabled = true;

            try {
                await api('api/studio.php', { method: 'POST', body: body });
                closeStudioEditor();
                showToast('Студия сохранена');
                renderStudioRoute();
            } catch (error) {
                errorBox.textContent = error.message;
            } finally {
                submit.disabled = false;
            }
        });

        function openStudioUpload(studio, kind) {
            studioCoverData = '';
            studioUploadBannerData = '';
            studioAudioDuration = 0;
            studioUploadKind = kind || 'music';
            const isCollection = studioUploadKind !== 'music';
            document.getElementById('studioCoverPreview').src = 'assets/img/cover-default.svg';
            document.getElementById('studioUploadBannerPreview').src = 'assets/img/cover-default.svg';
            document.getElementById('studioTrackTitle').value = '';
            document.getElementById('studioTrackArtist').value = studio ? studio.name : '';
            document.getElementById('studioTrackDescription').value = '';
            document.getElementById('studioTrackLyrics').value = '';
            document.getElementById('studioTrackAudio').value = '';
            document.getElementById('studioTrackAudio').required = !isCollection;
            document.getElementById('studioTrackArtist').required = !isCollection;
            document.getElementById('studioTrackLyrics').required = !isCollection;
            document.getElementById('studioUploadBannerWrap').classList.toggle('hidden', !isCollection);
            document.getElementById('studioArtistField').classList.toggle('hidden', isCollection);
            document.getElementById('studioAudioField').classList.toggle('hidden', isCollection);
            document.getElementById('studioLyricsField').classList.toggle('hidden', isCollection);
            document.getElementById('studioUploadError').textContent = '';
            document.getElementById('studioUploadOverlay')?.classList.remove('hidden');
        }

        window.openStudioUpload = openStudioUpload;

        function closeStudioUpload() {
            document.getElementById('studioUploadOverlay')?.classList.add('hidden');
        }

        document.getElementById('studioUploadClose')?.addEventListener('click', closeStudioUpload);
        document.getElementById('studioUploadCancel')?.addEventListener('click', closeStudioUpload);
        document.getElementById('studioUploadOverlay')?.addEventListener('click', function (event) {
            if (event.target.id === 'studioUploadOverlay') closeStudioUpload();
        });

        document.getElementById('studioUploadForm')?.addEventListener('submit', async function (event) {
            event.preventDefault();
            const errorBox = document.getElementById('studioUploadError');
            const title = document.getElementById('studioTrackTitle').value.trim();
            const artist = document.getElementById('studioTrackArtist').value.trim();
            const audio = document.getElementById('studioTrackAudio').files[0];
            const lyrics = document.getElementById('studioTrackLyrics').value.trim();
            const isCollection = studioUploadKind !== 'music';

            if (title === '' || (!isCollection && (artist === '' || !audio || lyrics === ''))) {
                errorBox.textContent = isCollection
                    ? 'Введите название.'
                    : 'Заполните название, исполнителя, текст песни и выберите аудио.';
                return;
            }

            const form = new FormData();
            form.append('action', 'submit');
            form.append('title', title);
            form.append('artist', artist || '');
            form.append('description', document.getElementById('studioTrackDescription').value.trim());
            form.append('lyrics', lyrics);
            form.append('kind', studioUploadKind);
            form.append('duration', String(studioAudioDuration || 0));
            if (audio) form.append('audio', audio);
            if (studioCoverData) form.append('cover_data', studioCoverData);
            if (isCollection && studioUploadBannerData) form.append('banner_data', studioUploadBannerData);

            const submit = document.getElementById('studioUploadSubmit');
            submit.disabled = true;

            try {
                await api('api/studio.php', { method: 'POST', body: form });
                closeStudioUpload();
                studioInitialTab = studioUploadKind === 'album'
                    ? 'albums'
                    : (studioUploadKind === 'playlist' ? 'playlists' : 'music');
                document.getElementById('studioPendingOverlay')?.classList.remove('hidden');
            } catch (error) {
                errorBox.textContent = error.message;
            } finally {
                submit.disabled = false;
            }
        });

        document.getElementById('studioPendingOk')?.addEventListener('click', function () {
            document.getElementById('studioPendingOverlay')?.classList.add('hidden');
            renderStudioRoute();
        });

        let studioSubmissionCoverData = '';
        let studioSubmissionBannerData = '';
        let studioSubmissionCurrent = null;

        function openStudioSubmissionEditor(submission) {
            studioSubmissionCurrent = submission;
            studioSubmissionCoverData = '';
            studioSubmissionBannerData = '';

            const isCollection = submission.kind === 'album' || submission.kind === 'playlist';
            document.getElementById('studioSubmissionId').value = submission.id;
            document.getElementById('studioSubmissionKind').value = submission.kind || 'music';
            document.getElementById('studioSubmissionTitle').value = submission.title || '';
            document.getElementById('studioSubmissionArtist').value = submission.artist || '';
            document.getElementById('studioSubmissionDescription').value = submission.description || '';
            document.getElementById('studioSubmissionLyrics').value = submission.lyrics || '';
            document.getElementById('studioSubmissionCoverPreview').src =
                safeMediaUrl(submission.cover_url, 'assets/img/cover-default.svg');
            document.getElementById('studioSubmissionBannerPreview').src =
                safeMediaUrl(submission.banner_url, 'assets/img/cover-default.svg');
            document.getElementById('studioSubmissionBannerWrap').classList.toggle('hidden', !isCollection);
            document.getElementById('studioSubmissionArtistField').classList.toggle('hidden', isCollection);
            document.getElementById('studioSubmissionLyricsField').classList.toggle('hidden', isCollection);
            document.getElementById('studioSubmissionArtist').required = !isCollection;
            document.getElementById('studioSubmissionError').textContent = '';
            document.getElementById('studioSubmissionOverlay')?.classList.remove('hidden');
        }

        function closeStudioSubmissionEditor() {
            document.getElementById('studioSubmissionOverlay')?.classList.add('hidden');
        }

        window.openStudioSubmissionEditor = openStudioSubmissionEditor;

        document.getElementById('studioSubmissionClose')?.addEventListener('click', closeStudioSubmissionEditor);
        document.getElementById('studioSubmissionCancel')?.addEventListener('click', closeStudioSubmissionEditor);
        document.getElementById('studioSubmissionOverlay')?.addEventListener('click', function (event) {
            if (event.target.id === 'studioSubmissionOverlay') closeStudioSubmissionEditor();
        });

        document.getElementById('studioSubmissionCoverInput')?.addEventListener('change', function () {
            const file = this.files && this.files[0];
            if (!file) return;

            const reader = new FileReader();
            reader.onload = function () {
                studioSubmissionCoverData = String(reader.result || '');
                document.getElementById('studioSubmissionCoverPreview').src = studioSubmissionCoverData;
            };
            reader.readAsDataURL(file);
        });

        document.getElementById('studioSubmissionBannerInput')?.addEventListener('change', function () {
            const file = this.files && this.files[0];
            if (!file) return;

            const reader = new FileReader();
            reader.onload = function () {
                studioSubmissionBannerData = String(reader.result || '');
                document.getElementById('studioSubmissionBannerPreview').src = studioSubmissionBannerData;
            };
            reader.readAsDataURL(file);
        });

        document.getElementById('studioSubmissionForm')?.addEventListener('submit', async function (event) {
            event.preventDefault();
            const submission = studioSubmissionCurrent;
            if (!submission) return;

            const errorBox = document.getElementById('studioSubmissionError');
            const title = document.getElementById('studioSubmissionTitle').value.trim();
            const artist = document.getElementById('studioSubmissionArtist').value.trim();
            const isCollection = submission.kind === 'album' || submission.kind === 'playlist';

            if (title === '' || (!isCollection && artist === '')) {
                errorBox.textContent = isCollection ? 'Введите название.' : 'Введите название и исполнителя.';
                return;
            }

            const body = {
                action: 'update_submission',
                submission_id: submission.id,
                title: title,
                artist: artist,
                description: document.getElementById('studioSubmissionDescription').value.trim(),
                lyrics: document.getElementById('studioSubmissionLyrics').value
            };

            if (studioSubmissionCoverData) body.cover_data = studioSubmissionCoverData;
            if (isCollection && studioSubmissionBannerData) body.banner_data = studioSubmissionBannerData;

            try {
                await api('api/studio.php', { method: 'POST', body: body });
                closeStudioSubmissionEditor();
                showToast('Изменения сохранены');
                refreshStudioAfterMutation();
            } catch (error) {
                errorBox.textContent = error.message;
            }
        });

        async function deleteStudioSubmission(submission) {
            if (!submission || !submission.id) return;

            if (!window.confirm('Удалить материал «' + (submission.title || '') + '»?')) {
                return;
            }

            try {
                await api('api/studio.php', {
                    method: 'POST',
                    body: {
                        action: 'delete_submission',
                        submission_id: submission.id
                    }
                });
                showToast('Материал удалён');
                if (window.location.pathname.indexOf('/studio/collection/') === 0) {
                    window.history.pushState({}, '', '/studio');
                    renderStudioRoute();
                } else {
                    refreshStudioAfterMutation();
                }
            } catch (error) {
                showToast(error.message);
            }
        }

        window.deleteStudioSubmission = deleteStudioSubmission;

        function refreshStudioAfterMutation() {
            if (window.location.pathname.indexOf('/studio/collection/') === 0) {
                const id = window.location.pathname.split('/').pop();
                renderStudioCollection(id);
            } else {
                renderStudioRoute();
            }
        }

        let studioCollectionCurrent = null;
        let studioCollectionCoverData = '';
        let studioCollectionBannerData = '';

        function openCollectionEditor(collection) {
            studioCollectionCurrent = collection;
            studioCollectionCoverData = '';
            studioCollectionBannerData = '';
            document.getElementById('studioCollectionTitle').value = collection.title || '';
            document.getElementById('studioCollectionDescription').value = collection.description || '';
            document.getElementById('studioCollectionCoverPreview').src =
                safeMediaUrl(collection.cover_url, 'assets/img/cover-default.svg');
            document.getElementById('studioCollectionBannerPreview').src =
                safeMediaUrl(collection.banner_url, 'assets/img/cover-default.svg');
            document.getElementById('studioCollectionError').textContent = '';
            document.getElementById('studioCollectionOverlay')?.classList.remove('hidden');
        }

        function closeCollectionEditor() {
            document.getElementById('studioCollectionOverlay')?.classList.add('hidden');
        }

        window.openCollectionEditor = openCollectionEditor;

        document.getElementById('studioCollectionClose')?.addEventListener('click', closeCollectionEditor);
        document.getElementById('studioCollectionCancel')?.addEventListener('click', closeCollectionEditor);
        document.getElementById('studioCollectionOverlay')?.addEventListener('click', function (event) {
            if (event.target.id === 'studioCollectionOverlay') closeCollectionEditor();
        });

        document.getElementById('studioCollectionCoverInput')?.addEventListener('change', function () {
            const file = this.files && this.files[0];
            if (!file) return;

            const reader = new FileReader();
            reader.onload = function () {
                studioCollectionCoverData = String(reader.result || '');
                document.getElementById('studioCollectionCoverPreview').src = studioCollectionCoverData;
            };
            reader.readAsDataURL(file);
        });

        document.getElementById('studioCollectionBannerInput')?.addEventListener('change', function () {
            const file = this.files && this.files[0];
            if (!file) return;

            const reader = new FileReader();
            reader.onload = function () {
                studioCollectionBannerData = String(reader.result || '');
                document.getElementById('studioCollectionBannerPreview').src = studioCollectionBannerData;
            };
            reader.readAsDataURL(file);
        });

        document.getElementById('studioCollectionForm')?.addEventListener('submit', async function (event) {
            event.preventDefault();
            const collection = studioCollectionCurrent;
            if (!collection) return;

            const errorBox = document.getElementById('studioCollectionError');
            const title = document.getElementById('studioCollectionTitle').value.trim();

            if (title === '') {
                errorBox.textContent = 'Введите название.';
                return;
            }

            const body = {
                action: 'update_collection',
                collection_id: collection.id,
                title: title,
                description: document.getElementById('studioCollectionDescription').value.trim()
            };

            if (studioCollectionCoverData) body.cover_data = studioCollectionCoverData;
            if (studioCollectionBannerData) body.banner_data = studioCollectionBannerData;

            try {
                await api('api/studio.php', { method: 'POST', body: body });
                closeCollectionEditor();
                showToast('Изменения сохранены');
                renderStudioCollection(collection.id);
            } catch (error) {
                errorBox.textContent = error.message;
            }
        });

        function openStudioAddTrack(available, collectionId) {
            const list = document.getElementById('studioAddTrackList');
            const errorBox = document.getElementById('studioAddTrackError');
            const overlay = document.getElementById('studioAddTrackOverlay');

            list.textContent = '';
            errorBox.textContent = '';

            if (!Array.isArray(available) || available.length === 0) {
                list.appendChild(el('p', 'muted', 'Нет одобренных треков для добавления.'));
            } else {
                available.forEach(function (track) {
                    const button = el('button', 'studio-add-track-item');
                    button.type = 'button';
                    const cover = coverImage();
                    cover.src = safeMediaUrl(track.cover_url, 'assets/img/cover-default.svg');
                    cover.alt = '';
                    button.appendChild(cover);
                    const copy = el('span', '');
                    copy.appendChild(el('strong', '', track.title));
                    copy.appendChild(el('small', '', track.artist));
                    button.appendChild(copy);
                    button.appendChild(el('span', 'studio-add-track-plus', '＋'));
                    button.addEventListener('click', async function () {
                        button.disabled = true;
                        try {
                            await api('api/studio.php', {
                                method: 'POST',
                                body: {
                                    action: 'add_collection_track',
                                    collection_id: collectionId,
                                    submission_id: track.id
                                }
                            });
                            overlay?.classList.add('hidden');
                            renderStudioCollection(collectionId);
                        } catch (error) {
                            errorBox.textContent = error.message;
                            button.disabled = false;
                        }
                    });
                    list.appendChild(button);
                });
            }

            overlay?.classList.remove('hidden');
        }

        window.openStudioAddTrack = openStudioAddTrack;

        document.getElementById('studioAddTrackClose')?.addEventListener('click', function () {
            document.getElementById('studioAddTrackOverlay')?.classList.add('hidden');
        });
        document.getElementById('studioAddTrackOverlay')?.addEventListener('click', function (event) {
            if (event.target.id === 'studioAddTrackOverlay') {
                this.classList.add('hidden');
            }
        });

        document.getElementById('playlistCoverInput')?.addEventListener('change', function () {
            const file = this.files && this.files[0];
            const errorBox = document.getElementById('playlistEditError');

            if (!file) return;

            if (!/^image\/(jpeg|png|webp)$/.test(file.type) || file.size > 3 * 1024 * 1024) {
                errorBox.textContent = 'Выберите JPG, PNG или WEBP до 3 МБ.';
                this.value = '';
                return;
            }

            const reader = new FileReader();
            reader.onload = function () {
                state.playlistCoverData = String(reader.result || '');
                document.getElementById('playlistCoverPreview').src = state.playlistCoverData;
                errorBox.textContent = '';
            };
            reader.readAsDataURL(file);
        });

        document.getElementById('playlistEditForm')?.addEventListener('submit', async function (event) {
            event.preventDefault();

            const errorBox = document.getElementById('playlistEditError');
            const name = document.getElementById('playlistEditName').value.trim();
            const editing = state.editingPlaylist;

            errorBox.textContent = '';

            if (name === '') {
                errorBox.textContent = 'Введите название плейлиста.';
                return;
            }

            const body = {
                action: editing ? 'update' : 'create',
                name: name,
                description: document.getElementById('playlistEditDescription').value.trim(),
                is_public: document.getElementById('playlistEditPublic').checked ? 1 : 0
            };

            if (editing) body.playlist_id = editing.id;
            if (state.playlistCoverData) body.cover_data = state.playlistCoverData;

            try {
                const data = await api('api/playlists.php', { method: 'POST', body: body });
                const pending = state.pickerTrack;

                showToast(editing ? 'Плейлист обновлён' : 'Плейлист создан');
                closePlaylistEditor();
                await loadPlaylists();

                if (pending) {
                    await addTrackToPlaylist(data.playlist.id, pending);
                }

                if (editing
                    && window.location.pathname === '/playlist/' + editing.id) {
                    renderPlaylistRoute(editing.id);
                }
            } catch (error) {
                errorBox.textContent = error.message;
            }
        });

        document.getElementById('playlistCreateBtn')?.addEventListener('click', function () {
            openPlaylistEditor(null);
        });
        document.getElementById('playlistEditBtn')?.addEventListener('click', function () {
            if (state.currentPlaylist) openPlaylistEditor(state.currentPlaylist);
        });
        document.getElementById('playlistEditClose')?.addEventListener('click', closePlaylistEditor);
        document.getElementById('playlistEditCancel')?.addEventListener('click', closePlaylistEditor);
        document.getElementById('playlistEditOverlay')?.addEventListener('click', function (event) {
            if (event.target.id === 'playlistEditOverlay') closePlaylistEditor();
        });

        const playlistDeleteOverlay = document.getElementById('playlistDeleteOverlay');

        function closePlaylistDeleteDialog() {
            playlistDeleteOverlay?.classList.add('hidden');
            state.deletingPlaylist = null;
            const error = document.getElementById('playlistDeleteError');
            if (error) error.textContent = '';
        }

        function openPlaylistDeleteDialog(playlist) {
            if (!playlist) return;

            state.deletingPlaylist = playlist;
            closePlaylistEditor();
            document.getElementById('playlistDeleteText').textContent =
                'Вы уверены, что хотите удалить плейлист «' + playlist.name + '»?';
            document.getElementById('playlistDeleteError').textContent = '';
            playlistDeleteOverlay?.classList.remove('hidden');
        }

        document.getElementById('playlistEditDelete')?.addEventListener('click', function () {
            openPlaylistDeleteDialog(state.editingPlaylist);
        });
        document.getElementById('playlistDeleteCancel')?.addEventListener('click', closePlaylistDeleteDialog);
        document.getElementById('playlistDeleteClose')?.addEventListener('click', closePlaylistDeleteDialog);
        playlistDeleteOverlay?.addEventListener('click', function (event) {
            if (event.target.id === 'playlistDeleteOverlay') closePlaylistDeleteDialog();
        });
        document.getElementById('playlistDeleteConfirm')?.addEventListener('click', async function () {
            const playlist = state.deletingPlaylist;
            if (!playlist) return;

            const button = this;
            button.disabled = true;

            try {
                await api('api/playlists.php', {
                    method: 'POST',
                    body: {
                        action: 'delete',
                        playlist_id: playlist.id
                    }
                });

                closePlaylistDeleteDialog();
                window.dispatchEvent(new CustomEvent('varo:playlists-changed'));

                if (window.location.pathname === '/playlist/' + playlist.id) {
                    window.history.pushState({ view: 'home' }, '', '/');
                    switchView('home');
                }

                showToast('Плейлист удалён');
            } catch (error) {
                document.getElementById('playlistDeleteError').textContent = error.message;
            } finally {
                button.disabled = false;
            }
        });

        document.getElementById('playlistPickClose').addEventListener('click', closePlaylistPicker);
        document.getElementById('playlistPickOverlay').addEventListener('click', function (event) {
            if (event.target.id === 'playlistPickOverlay') closePlaylistPicker();
        });
        document.getElementById('playlistPickCreate').addEventListener('click', function () {
            hidePlaylistPicker();
            openPlaylistEditor(null);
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

        // ==================== ГЛАВНАЯ, МЕДИАТЕКА, ВЕРХНЕЕ МЕНЮ ====================

        const homeView = document.getElementById('view-home');
        const homeTrackCache = { items: null };

        async function getHomeTracks() {
            if (Array.isArray(homeTrackCache.items)) return homeTrackCache.items;

            try {
                const data = await api('api/tracks.php?limit=100&sort=popular');
                homeTrackCache.items = Array.isArray(data.tracks) ? data.tracks : [];
            } catch (error) {
                homeTrackCache.items = [];
            }

            return homeTrackCache.items;
        }

        async function playHomeTrack(trackId) {
            const items = await getHomeTracks();
            const index = items.findIndex(function (item) {
                return String(item.id) === String(trackId);
            });

            if (index >= 0) playQueue(items, index);
        }

        if (homeView) {
            homeView.addEventListener('click', function (event) {
                const trackTarget = event.target.closest('[data-home-track-id]');

                if (trackTarget) {
                    event.preventDefault();
                    playHomeTrack(trackTarget.dataset.homeTrackId);
                    return;
                }

                const mix = event.target.closest('[data-home-mix]');

                if (mix) {
                    event.preventDefault();
                    const input = document.getElementById('q');

                    if (mix.dataset.homeMix === 'wave') {
                        switchView('wave');
                    } else {
                        if (input) {
                            input.value = mix.dataset.homeMix === 'discover'
                                ? 'new releases'
                                : 'top hits';
                        }
                        switchView('search');
                    }
                    return;
                }

                const radio = event.target.closest('[data-home-radio]');

                if (radio) {
                    event.preventDefault();
                    const input = document.getElementById('q');

                    if (input) input.value = radio.dataset.homeRadio;
                    setSearchSource('all');
                }
            });

            document.querySelectorAll('[data-home-filter]').forEach(function (chip) {
                chip.addEventListener('click', function () {
                    document.querySelectorAll('[data-home-filter]').forEach(function (item) {
                        const selected = item === chip;
                        item.classList.toggle('active', selected);
                        item.setAttribute('aria-selected', selected ? 'true' : 'false');
                    });

                    const filter = chip.dataset.homeFilter || 'all';

                    if (filter === 'wave') {
                        pushRoute('/wave', { view: 'wave' });
                        switchView('wave');
                        return;
                    }

                    if (filter === 'podcasts') {
                        pushRoute('/podcasts', { view: 'podcasts' });
                        switchView('podcasts');
                        return;
                    }

                    document.querySelectorAll('.home-section').forEach(function (section) {
                        const kind = section.dataset.homeSection || 'music';
                        section.classList.toggle(
                            'is-hidden',
                            filter !== 'all' && kind !== filter
                        );
                    });
                });
            });
        }

        document.getElementById('homeWaveStart')?.addEventListener('click', function () {
            switchView('wave');
        });

        document.querySelectorAll('[data-podcast-filter]').forEach(function (chip) {
            chip.addEventListener('click', function () {
                const filter = chip.dataset.podcastFilter || 'all';

                if (filter === 'music') {
                    navigateView('home');
                    return;
                }

                document.querySelectorAll('[data-podcast-filter]').forEach(function (item) {
                    const selected = item === chip;
                    item.classList.toggle('active', selected);
                    item.setAttribute('aria-selected', selected ? 'true' : 'false');
                });
                document.querySelectorAll('#view-podcasts [data-podcast-section]').forEach(function (section) {
                    section.classList.remove('is-hidden');
                });
            });
        });

        document.getElementById('libraryCreateBtn')?.addEventListener('click', function () {
            openPlaylistEditor(null);
        });

        const libraryCollapseBtn = document.getElementById('libraryCollapseBtn');

        function setSidebarCollapsed(collapsed) {
            appLayout.classList.toggle('sidebar-collapsed', collapsed);

            if (libraryCollapseBtn) {
                libraryCollapseBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
                libraryCollapseBtn.setAttribute(
                    'aria-label',
                    collapsed ? 'Развернуть медиатеку' : 'Свернуть медиатеку'
                );
            }
        }

        libraryCollapseBtn?.addEventListener('click', function () {
            if (window.matchMedia('(max-width: 720px)').matches) {
                appLayout.classList.toggle('sidebar-open');
                return;
            }

            setSidebarCollapsed(!appLayout.classList.contains('sidebar-collapsed'));
        });

        document.getElementById('libraryHeading')?.addEventListener('click', function () {
            if (!window.matchMedia('(max-width: 720px)').matches) {
                setSidebarCollapsed(true);
            }
        });

        document.getElementById('topbarMenuBtn')?.addEventListener('click', function () {
            appLayout.classList.toggle('sidebar-open');
        });

        document.getElementById('librarySearch')?.addEventListener('input', function (event) {
            const query = event.target.value.trim().toLowerCase();

            document.querySelectorAll('#sidebarPlaylists .library-playlist-item').forEach(function (item) {
                item.hidden = query !== ''
                    && !item.textContent.toLowerCase().includes(query);
            });
        });

        let sidebarSort = 'recent';
        let sidebarFormat = 'list';

        try {
            sidebarSort = localStorage.getItem('varo.sidebarSort') || 'recent';
            sidebarFormat = localStorage.getItem('varo.sidebarFormat') || 'list';
        } catch (error) {
            // localStorage может быть недоступен.
        }

        function syncSidebarView() {
            const list = document.getElementById('sidebarPlaylists');
            const label = document.getElementById('librarySortLabel');

            if (list) {
                list.className = 'library-list'
                    + (sidebarFormat !== 'list' ? ' library-format-' + sidebarFormat : '');
            }

            if (label) {
                const labels = {
                    recent: 'Недавно',
                    added: 'Добавленные',
                    alpha: 'А-Я',
                    author: 'По автору'
                };
                label.textContent = labels[sidebarSort] || 'Недавно';
            }

            document.querySelectorAll('[data-library-sort]').forEach(function (button) {
                const active = button.dataset.librarySort === sidebarSort;
                button.classList.toggle('active', active);
                const check = button.querySelector('span');
                if (check) check.textContent = active ? '✓' : '';
            });

            document.querySelectorAll('[data-library-format]').forEach(function (button) {
                button.classList.toggle(
                    'active',
                    button.dataset.libraryFormat === sidebarFormat
                );
            });
        }

        async function renderSidebarPlaylists(playlists) {
            const list = document.getElementById('sidebarPlaylists');

            if (!list) return;

            let items = playlists;

            if (!Array.isArray(items)) {
                try {
                    items = (await api('api/playlists.php')).playlists || [];
                } catch (error) {
                    // Не стираем уже показанный список при временной ошибке API.
                    return;
                }
            }

            items = items.slice();

            if (sidebarSort === 'alpha') {
                items.sort(function (a, b) {
                    return String(a.name || '').localeCompare(String(b.name || ''), 'ru');
                });
            } else if (sidebarSort === 'author') {
                items.sort(function (a, b) {
                    const owner = String(a.owner || '').localeCompare(String(b.owner || ''), 'ru');
                    return owner !== 0
                        ? owner
                        : String(a.name || '').localeCompare(String(b.name || ''), 'ru');
                });
            } else if (sidebarSort === 'added') {
                items.sort(function (a, b) {
                    return String(b.created_at || '').localeCompare(String(a.created_at || ''));
                });
            }

            list.textContent = '';
            syncSidebarView();

            if (items.length === 0) {
                list.appendChild(el('p', 'library-empty', 'Плейлистов пока нет'));
                return;
            }

            items.forEach(function (playlist, index) {
                const button = el('button', 'library-playlist-item');
                button.type = 'button';
                button.title = playlist.name;
                button.setAttribute('aria-label', playlist.name);
                let cover;

                if (playlist.cover) {
                    cover = el('img', 'library-playlist-cover');
                    cover.src = safeMediaUrl(playlist.cover, 'assets/img/cover-default.svg');
                    cover.alt = '';
                    cover.loading = 'lazy';
                } else {
                    cover = el('span', 'library-playlist-cover', '♫');
                    const gradients = [
                        'linear-gradient(145deg, #51438d, #221d38)',
                        'linear-gradient(145deg, #3f4c55, #1a2024)',
                        'linear-gradient(145deg, #6b3c4a, #29171c)',
                        'linear-gradient(145deg, #2d5c4b, #12251e)'
                    ];
                    cover.style.background = gradients[index % gradients.length];
                }
                const copy = el('span', '');
                copy.appendChild(el('strong', '', playlist.name));
                copy.appendChild(el('small', '', playlist.tracks_count + ' треков'));
                button.appendChild(cover);
                button.appendChild(copy);
                button.addEventListener('click', function () {
                    window.history.pushState({}, '', '/playlist/' + encodeURIComponent(playlist.id));
                    renderPlaylistRoute(playlist.id);
                });
                list.appendChild(button);
            });
        }

        function toggleLibrarySortMenu(event) {
            event.stopPropagation();
            const menu = document.getElementById('librarySortMenu');
            const open = menu?.classList.contains('hidden');
            menu?.classList.toggle('hidden', !open);
            document.getElementById('librarySortBtn')?.setAttribute(
                'aria-expanded',
                open ? 'true' : 'false'
            );
        }

        document.getElementById('librarySortBtn')?.addEventListener('click', toggleLibrarySortMenu);
        document.getElementById('librarySortLabel')?.addEventListener('click', toggleLibrarySortMenu);
        document.getElementById('librarySortLabel')?.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                toggleLibrarySortMenu(event);
            }
        });

        document.querySelectorAll('[data-library-sort]').forEach(function (button) {
            button.addEventListener('click', function () {
                sidebarSort = button.dataset.librarySort || 'recent';
                try {
                    localStorage.setItem('varo.sidebarSort', sidebarSort);
                } catch (error) {
                    // ignore
                }
                renderSidebarPlaylists();
            });
        });

        document.querySelectorAll('[data-library-format]').forEach(function (button) {
            button.addEventListener('click', function () {
                sidebarFormat = button.dataset.libraryFormat || 'list';
                try {
                    localStorage.setItem('varo.sidebarFormat', sidebarFormat);
                } catch (error) {
                    // ignore
                }
                syncSidebarView();
            });
        });

        document.addEventListener('click', function (event) {
            if (event.target.closest('.library-toolbar')) return;
            document.getElementById('librarySortMenu')?.classList.add('hidden');
            document.getElementById('librarySortBtn')?.setAttribute('aria-expanded', 'false');
        });

        syncSidebarView();
        renderSidebarPlaylists();

        window.addEventListener('varo:playlists-changed', function () {
            renderSidebarPlaylists();
        });

        async function loadHomeExternal() {
            const artistsTrack = document.getElementById('homeArtistsTrack');
            const tracksTrack = document.getElementById('homeTracksTrack');
            const albumsTrack = document.getElementById('homeAlbumsTrack');
            const radioTrack = document.getElementById('homeRadioTrack');

            if (!artistsTrack || !tracksTrack || !albumsTrack || !radioTrack) return;

            const empty = function (node, text) {
                node.textContent = '';
                node.appendChild(el('p', 'home-empty', text));
            };

            const searchByText = function (text) {
                const input = document.getElementById('q');
                if (input) input.value = text;
                setSearchSource('all');
            };

            const artistCard = function (artist) {
                const card = el('button', 'home-artist-card');
                card.type = 'button';
                const avatar = el('div', 'home-artist-avatar');
                const image = el('img', '');
                image.src = safeMediaUrl(artist.cover, 'assets/img/cover-default.svg');
                image.alt = '';
                image.loading = 'lazy';
                image.decoding = 'async';
                avatar.appendChild(image);
                card.appendChild(avatar);
                card.appendChild(el('h3', '', artist.name || artist.title || 'Исполнитель'));
                card.appendChild(el('p', '', 'Исполнитель'));
                card.addEventListener('click', function () {
                    navigateArtist(artist);
                });
                return card;
            };

            const trackCard = function (track, queue, index) {
                const card = el('article', 'home-track-card');
                const wrap = el('div', 'home-cover-wrap');
                const image = el('img', '');
                image.src = safeMediaUrl(track.coverSmall || track.cover, 'assets/img/cover-default.svg');
                image.alt = '';
                image.loading = 'lazy';
                image.decoding = 'async';
                const play = el('button', 'home-play', '▶');
                play.type = 'button';
                play.addEventListener('click', function () { playQueue(queue, index); });
                wrap.appendChild(image);
                wrap.appendChild(play);
                card.appendChild(wrap);
                const trackTitle = el('h3', '', track.title || 'Без названия');
                if (track.explicit) trackTitle.appendChild(el('span', 'explicit-badge', 'E'));
                card.appendChild(trackTitle);
                card.appendChild(el('p', '', track.artist || track.sourceLabel || 'VARO SOUND'));
                card.addEventListener('click', function (event) {
                    if (event.target.closest('button')) return;
                    playQueue(queue, index);
                });
                return card;
            };

            const albumCard = function (album) {
                const card = el('article', 'home-track-card');
                const wrap = el('div', 'home-cover-wrap');
                const image = el('img', '');
                image.src = safeMediaUrl(album.coverSmall || album.cover, 'assets/img/cover-default.svg');
                image.alt = '';
                image.loading = 'lazy';
                image.decoding = 'async';
                const play = el('button', 'home-play', '▶');
                play.type = 'button';
                play.addEventListener('click', function () {
                    navigateAlbum(album);
                });
                wrap.appendChild(image);
                wrap.appendChild(play);
                card.appendChild(wrap);
                card.appendChild(el('h3', '', album.title || 'Альбом'));
                card.appendChild(el('p', '', album.artist || album.year || 'VARO SOUND'));
                card.addEventListener('click', function (event) {
                    if (event.target.closest('button')) return;
                    navigateAlbum(album);
                });
                return card;
            };

            const radioClasses = ['violet', 'blue', 'pink', 'green', 'orange', 'red'];
            const radioCard = function (artist, index) {
                const card = el('button', 'home-radio-card home-radio-card--' + radioClasses[index % radioClasses.length]);
                card.type = 'button';
                card.appendChild(el('span', 'home-radio-badge', 'РАДИО'));
                card.appendChild(el('strong', '', artist.name || artist.title || 'Радио'));
                card.appendChild(el('small', '', 'Похожие исполнители'));
                card.addEventListener('click', function () {
                    searchByText(artist.name || artist.title || '');
                });
                return card;
            };

            try {
                const data = await api('api/music_search.php?q=' + encodeURIComponent('top hits') + '&source=all');
                let tracks = Array.isArray(data.tracks) ? data.tracks.slice(0, 12) : [];
                let artists = Array.isArray(data.artists) ? data.artists.slice(0, 12) : [];
                let albums = Array.isArray(data.albums) ? data.albums.slice(0, 12) : [];

                artists = artists.filter(function (artist) {
                    return !/^top|top\s*hits|today.?s top hits/i.test(String(artist.name || artist.title || ''));
                });
                albums = albums.filter(function (album) {
                    return !/^top|top\s*hits|today.?s top hits/i.test(String(album.title || album.name || ''));
                });

                if (artists.length === 0) {
                    const seen = new Set();
                    tracks.forEach(function (track) {
                        const name = String(track.artist || '').trim();
                        if (name && !seen.has(name)) {
                            seen.add(name);
                            artists.push({ name: name, cover: track.cover });
                        }
                    });
                }

                if (albums.length === 0) {
                    const seen = new Set();
                    tracks.forEach(function (track) {
                        const name = String(track.album || '').trim();
                        if (name && !seen.has(name)) {
                            seen.add(name);
                            albums.push({ title: name, artist: track.artist, cover: track.cover });
                        }
                    });
                }

                tracksTrack.textContent = '';
                artistsTrack.textContent = '';
                albumsTrack.textContent = '';
                radioTrack.textContent = '';

                if (tracks.length === 0 && artists.length === 0 && albums.length === 0) {
                    empty(tracksTrack, 'Источники пока не ответили.');
                    empty(artistsTrack, 'Нет данных об исполнителях.');
                    empty(albumsTrack, 'Нет данных об альбомах.');
                    empty(radioTrack, 'Нет данных о радио.');
                    return;
                }

                tracks.forEach(function (track, index) {
                    tracksTrack.appendChild(trackCard(track, tracks, index));
                });

                artists.forEach(function (artist) {
                    artistsTrack.appendChild(artistCard(artist));
                });

                albums.forEach(function (album) {
                    albumsTrack.appendChild(albumCard(album));
                });

                (artists.length ? artists : tracks).slice(0, 6).forEach(function (artist, index) {
                    radioTrack.appendChild(radioCard(artist, index));
                });

                const quickRow = document.getElementById('homeQuickTiles');
                if (quickRow) {
                    quickRow.textContent = '';
                    const quickItems = artists.length ? artists.slice(0, 2) : albums.slice(0, 2);

                    quickItems.forEach(function (item) {
                        const tile = el('button', 'home-quick-tile');
                        tile.type = 'button';
                        const image = coverImage();
                        image.src = safeMediaUrl(item.coverSmall || item.cover, 'assets/img/cover-default.svg');
                        image.alt = '';
                        tile.appendChild(image);
                        tile.appendChild(el('span', '', item.name || item.title || 'Микс'));
                        tile.addEventListener('click', function () {
                            if (item.type === 'artist' || artists.indexOf(item) >= 0) navigateArtist(item);
                            else navigateAlbum(item);
                        });
                        quickRow.appendChild(tile);
                    });
                }

                const startArt = document.getElementById('homeStartArt');
                if (startArt) {
                    startArt.textContent = '';
                    (tracks.length ? tracks : albums).slice(0, 3).forEach(function (item) {
                        const image = coverImage();
                        image.src = safeMediaUrl(item.coverSmall || item.cover, 'assets/img/cover-default.svg');
                        image.alt = '';
                        startArt.appendChild(image);
                    });
                }

                const mixPair = document.getElementById('homeMixPair');
                if (mixPair) {
                    mixPair.textContent = '';
                    const mixItems = tracks.slice(0, 2);

                    mixItems.forEach(function (track, index) {
                        const card = el('button', 'home-mix-large');
                        card.type = 'button';
                        const art = el('div', 'home-mix-art');
                        const hue = String(track.title || track.artist || '').split('')
                            .reduce(function (sum, ch) { return sum + ch.charCodeAt(0); }, 0) % 360;
                        art.style.background = 'linear-gradient(135deg, hsl(' + hue + ',45%,32%), #181818)';
                        card.appendChild(art);
                        card.appendChild(el('span', '', track.title || 'Микс'));
                        card.appendChild(el('small', '', track.artist || 'VARO SOUND'));
                        card.addEventListener('click', function () {
                            playQueue(mixItems, index);
                        });
                        mixPair.appendChild(card);
                    });
                }

                const mixesTrack = document.getElementById('homeMixesTrack');
                if (mixesTrack) {
                    mixesTrack.textContent = '';
                    (albums.length ? albums : artists).slice(0, 12).forEach(function (item) {
                        if (item.type === 'artist' || artists.indexOf(item) >= 0) {
                            mixesTrack.appendChild(artistCard(item));
                        } else {
                            mixesTrack.appendChild(albumCard(item));
                        }
                    });
                }

                const recentGrid = document.getElementById('homeRecentGrid');
                if (recentGrid) {
                    recentGrid.textContent = '';
                    tracks.slice(0, 8).forEach(function (track, index) {
                        const card = el('button', 'home-recent-card');
                        card.type = 'button';
                        const image = coverImage();
                        image.src = safeMediaUrl(track.coverSmall || track.cover, 'assets/img/cover-default.svg');
                        card.appendChild(image);
                        const copy = el('span', '');
                        copy.appendChild(el('strong', '', track.title || 'Без названия'));
                        copy.appendChild(el('small', '', track.artist || 'VARO SOUND'));
                        card.appendChild(copy);
                        card.addEventListener('click', function () { playQueue(tracks, index); });
                        recentGrid.appendChild(card);
                    });
                }

                const recommendedTrack = document.getElementById('homeRecommendedTrack');
                if (recommendedTrack) {
                    recommendedTrack.textContent = '';
                    artists.slice(0, 12).forEach(function (artist) {
                        recommendedTrack.appendChild(artistCard(artist));
                    });
                }

                const newTrack = document.getElementById('homeNewTrack');
                if (newTrack) {
                    newTrack.textContent = '';
                    albums.slice(0, 12).forEach(function (album) {
                        newTrack.appendChild(albumCard(album));
                    });
                }

                initCarousels(document.getElementById('view-home'));
                markPriorityImages();
            } catch (error) {
                empty(tracksTrack, 'Источники временно недоступны.');
                empty(artistsTrack, 'Источники временно недоступны.');
                empty(albumsTrack, 'Источники временно недоступны.');
                empty(radioTrack, 'Источники временно недоступны.');
            }
        }

        loadHomeExternal();
        initCarousels(document.getElementById('view-home'));
        markPriorityImages();

        const homeTrackSection = document.getElementById('homeTracksTrack')?.closest('.home-section');
        const homeArtistSection = document.getElementById('homeArtistsTrack')?.closest('.home-section');
        const homeAlbumSection = document.getElementById('homeAlbumsTrack')?.closest('.home-section');
        const homeRadioSection = document.getElementById('homeRadioTrack')?.closest('.home-section');

        if (homeView && homeTrackSection && homeArtistSection && homeAlbumSection && homeRadioSection) {
            homeView.appendChild(homeTrackSection);
            homeView.appendChild(homeArtistSection);
            homeView.appendChild(homeAlbumSection);
            homeView.appendChild(homeRadioSection);
        }

        const topbarProfileBtn = document.getElementById('topbarProfileBtn');
        const topbarProfileMenu = document.getElementById('topbarProfileMenu');

        const notificationsBtn = document.getElementById('notificationsBtn');
        const notificationsMenu = document.getElementById('notificationsMenu');
        const notificationsBadge = document.getElementById('notificationsBadge');
        const notificationsList = document.getElementById('notificationsList');

        function renderNotifications(data) {
            if (!notificationsList) return;

            const items = (data && data.items) || [];
            const unread = Number(data && data.unread) || 0;

            notificationsList.textContent = '';

            if (notificationsBadge) {
                notificationsBadge.textContent = String(unread);
                notificationsBadge.classList.toggle('hidden', unread === 0);
            }

            notificationsBtn?.classList.toggle('has-unread', unread > 0);

            if (items.length === 0) {
                notificationsList.appendChild(el('p', 'notifications-empty', 'Уведомлений пока нет'));
                return;
            }

            items.forEach(function (item) {
                const button = el('button', 'notification-item');
                button.type = 'button';
                button.classList.toggle('is-unread', Number(item.is_read) === 0);
                button.appendChild(el('strong', '', item.title || 'Уведомление'));
                button.appendChild(el('small', '', item.message || ''));
                button.addEventListener('click', async function () {
                    try {
                        await api('api/notifications.php', {
                            method: 'POST',
                            body: { id: item.id }
                        });
                    } catch (error) {
                        // ignore
                    }

                    notificationsMenu?.classList.add('hidden');
                    notificationsBtn?.setAttribute('aria-expanded', 'false');

                    if (item.link) {
                        const role = window.APP_USER && window.APP_USER.role;
                        const editorOnly = String(item.link).includes('/admin/studio-reviews.php');

                        if (editorOnly && role !== 'editor') {
                            loadNotifications();
                            return;
                        }

                        window.location.href = item.link;
                    } else {
                        loadNotifications();
                    }
                });
                notificationsList.appendChild(button);
            });
        }

        async function loadNotifications() {
            try {
                const data = await api('api/notifications.php');
                renderNotifications(data);
                return data;
            } catch (error) {
                return null;
            }
        }

        notificationsBtn?.addEventListener('click', function (event) {
            event.stopPropagation();
            const willOpen = notificationsMenu?.classList.contains('hidden');
            notificationsMenu?.classList.toggle('hidden', !willOpen);
            this.setAttribute('aria-expanded', willOpen ? 'true' : 'false');

            if (willOpen) loadNotifications();
        });

        notificationsMenu?.addEventListener('click', function (event) {
            event.stopPropagation();
        });

        document.addEventListener('click', function () {
            notificationsMenu?.classList.add('hidden');
            notificationsBtn?.setAttribute('aria-expanded', 'false');
        });

        document.getElementById('notificationsReadAll')?.addEventListener('click', async function () {
            try {
                await api('api/notifications.php', {
                    method: 'POST',
                    body: { all: 1 }
                });
                loadNotifications();
            } catch (error) {
                // ignore
            }
        });

        loadNotifications();
        window.setInterval(loadNotifications, 60000);


        document.getElementById('topbarLogo')?.addEventListener('click', function (event) {
            event.preventDefault();
            navigateView('home');
        });

        if (topbarProfileBtn && topbarProfileMenu) {
            topbarProfileBtn.addEventListener('click', function (event) {
                event.stopPropagation();
                const willOpen = topbarProfileMenu.classList.contains('hidden');
                topbarProfileMenu.classList.toggle('hidden', !willOpen);
                topbarProfileBtn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            });

            document.addEventListener('click', function (event) {
                if (!event.target.closest('.topbar-profile')) {
                    topbarProfileMenu.classList.add('hidden');
                    topbarProfileBtn.setAttribute('aria-expanded', 'false');
                }
            });

            topbarProfileMenu.querySelectorAll('[data-topbar-action="settings"], [data-topbar-action="profile"], [data-topbar-action="studio"]').forEach(function (button) {
                button.addEventListener('click', function () {
                    if (button.dataset.topbarAction === 'profile') {
                        const id = window.APP_USER && window.APP_USER.id
                            ? String(window.APP_USER.id)
                            : 'me';
                        window.history.pushState({}, '', '/user/' + encodeURIComponent(id));
                        renderProfileRoute();
                    } else if (button.dataset.topbarAction === 'studio') {
                        window.history.pushState({}, '', '/studio');
                        renderStudioRoute();
                    } else {
                        document.getElementById('profileSettingsTrigger')?.click();
                    }

                    topbarProfileMenu.classList.add('hidden');
                });
            });

            topbarProfileMenu.querySelector('[data-topbar-action="download"]')?.addEventListener('click', function () {
                document.getElementById('appInstallModal')?.classList.remove('hidden');
                topbarProfileMenu.classList.add('hidden');
            });

            topbarProfileMenu.querySelector('[data-topbar-action="logout"]')?.addEventListener('click', async function () {
                const meta = document.querySelector('meta[name="csrf-token"]');

                try {
                    await fetch('api/logout.php', {
                        method: 'POST',
                        headers: { 'X-CSRF-Token': meta ? meta.getAttribute('content') : '' }
                    });
                } catch (error) {
                    // Выход всё равно завершаем локально.
                }

                if (typeof window.resetPlayerState === 'function') {
                    window.resetPlayerState();
                }

                window.location.reload();
            });
        }

        const installModal = document.getElementById('appInstallModal');
        const openInstall = function () { installModal?.classList.remove('hidden'); };
        const closeInstall = function () { installModal?.classList.add('hidden'); };

        document.getElementById('appInstallBtn')?.addEventListener('click', openInstall);
        document.getElementById('appInstallClose')?.addEventListener('click', closeInstall);
        document.getElementById('appInstallOk')?.addEventListener('click', closeInstall);
        installModal?.addEventListener('click', function (event) {
            if (event.target === installModal) closeInstall();
        });

        document.getElementById('appFeedbackBtn')?.addEventListener('click', function () {
            document.getElementById('feedbackOpenProfile')?.click();
        });
        document.getElementById('topbarFeedbackBtn')?.addEventListener('click', function () {
            document.getElementById('feedbackOpenProfile')?.click();
            topbarProfileMenu?.classList.add('hidden');
        });

        setVolume(1);
        setPlayerProgressMode(false);
        initHistoryControls();
        loadFavorites();
        initialRoute();

        if (!restorePlayerSession()) {
            // Не тянем многомегабайтный аудиопоток при первой загрузке.
            // «Моя волна» стартует после первого осознанного действия.
            document.addEventListener('pointerdown', startInitialWaveAutoplay, {
                once: true,
                passive: true
            });
        }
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

        try {
            localStorage.removeItem(PLAYER_STATE_KEY);
        } catch (error) {
            // ignore
        }

        destroyWaveSurfer();

        if (window.WaveVisualizer) {
            window.WaveVisualizer.stop();
        }

        audioEl.pause();
        audioEl.removeAttribute('src');
        closeFullscreenPlayer();
        setPlayerExpanded(false);
        bp.player.classList.add('hidden');
        appLayout.classList.remove('has-bottom-player');
        setPlayState(false);
        setPlayerProgressMode(false);
    };
})();
