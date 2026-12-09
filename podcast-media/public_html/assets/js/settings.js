'use strict';

/**
 * Настройки, тема, язык и модальные окна профиля.
 * Работает поверх auth.js (использует window.APP_USER / APP_CSRF).
 */
(function () {
    const THEME_KEY = 'mediateka_theme';
    const LANG_KEY = 'mediateka_lang';

    const DICTIONARY = {
        ru: {
            'nav.search': 'Поиск',
            'nav.podcasts': 'Подкасты',
            'nav.wave': 'Моя волна',
            'nav.favorites': 'Коллекция',
            'nav.playlists': 'Плейлисты',
            'nav.studio': 'Студия',
            'search.placeholder': 'Трек, подкаст, исполнитель или альбом...',
            'player.playPause': 'Играть / пауза',
            'player.prev': 'Предыдущий трек',
            'player.next': 'Следующий трек',
            'player.favorite': 'В коллекцию',
            'player.add': 'В плейлист',
            'player.shuffle': 'Перемешать',
            'player.repeat': 'Повтор',
            'player.track': 'Трек',
            'player.artist': 'Исполнитель',
            'profile.settings': 'Настройки',
            'profile.download': 'Скачать приложение',
            'profile.logout': 'Выйти',
            'settings.title': 'Настройки',
            'settings.general': 'Общие',
            'settings.profile': 'Профиль',
            'settings.theme': 'Тема',
            'settings.theme.light': 'Светлая',
            'settings.theme.dark': 'Темная',
            'settings.theme.system': 'Системная',
            'settings.language': 'Язык',
            'settings.name': 'Имя',
            'settings.email': 'Электронная почта',
            'settings.phone': 'Номер телефона',
            'settings.change': 'Изменить',
            'settings.save': 'Сохранить',
            'settings.cancel': 'Отмена',
            'settings.logoutAll': 'Выйти со всех устройств',
            'settings.logout': 'Выйти',
            'settings.deleteAccount': 'Удалить аккаунт',
            'settings.delete': 'Удалить',
            'settings.deleteConfirmTitle': 'Удалить аккаунт?',
            'settings.deleteConfirmText': 'Вы уверены, что хотите безвозвратно удалить аккаунт? Это действие нельзя отменить.',
            'settings.notSet': 'Не указан',
            'settings.saved': 'Профиль сохранён.',
            'avatar.change': 'Изменить фото',
            'avatar.remove': 'Удалить фото',
            'avatar.cropTitle': 'Кадрирование фото',
            'avatar.cropHint': 'Перетаскивайте фото и меняйте масштаб',
            'download.title': 'Приложение в разработке',
            'download.text': 'Мы уже работаем над десктопной и мобильной версиями медиатеки, чтобы вы могли слушать музыку и подкасты ещё удобнее. Совсем скоро здесь появятся ссылки для скачивания!',
            'download.ok': 'Понятно'
        },
        en: {
            'nav.search': 'Search',
            'nav.podcasts': 'Podcasts',
            'nav.wave': 'My Wave',
            'nav.favorites': 'Collection',
            'nav.playlists': 'Playlists',
            'nav.studio': 'Studio',
            'search.placeholder': 'Track, podcast, artist or album...',
            'player.playPause': 'Play / pause',
            'player.prev': 'Previous track',
            'player.next': 'Next track',
            'player.favorite': 'Add to collection',
            'player.add': 'Add to playlist',
            'player.shuffle': 'Shuffle',
            'player.repeat': 'Repeat',
            'player.track': 'Track',
            'player.artist': 'Artist',
            'profile.settings': 'Settings',
            'profile.download': 'Download app',
            'profile.logout': 'Log out',
            'settings.title': 'Settings',
            'settings.general': 'General',
            'settings.profile': 'Profile',
            'settings.theme': 'Theme',
            'settings.theme.light': 'Light',
            'settings.theme.dark': 'Dark',
            'settings.theme.system': 'System',
            'settings.language': 'Language',
            'settings.name': 'Name',
            'settings.email': 'Email address',
            'settings.phone': 'Phone number',
            'settings.change': 'Change',
            'settings.save': 'Save',
            'settings.cancel': 'Cancel',
            'settings.logoutAll': 'Log out of all devices',
            'settings.logout': 'Log out',
            'settings.deleteAccount': 'Delete account',
            'settings.delete': 'Delete',
            'settings.deleteConfirmTitle': 'Delete account?',
            'settings.deleteConfirmText': 'Are you sure you want to permanently delete your account? This action cannot be undone.',
            'settings.notSet': 'Not set',
            'settings.saved': 'Profile saved.',
            'avatar.change': 'Change photo',
            'avatar.remove': 'Remove photo',
            'avatar.cropTitle': 'Crop photo',
            'avatar.cropHint': 'Drag the photo and adjust the zoom',
            'download.title': 'App in development',
            'download.text': 'We are already working on desktop and mobile versions of the media library so you can enjoy music and podcasts even more comfortably. Download links will appear here very soon!',
            'download.ok': 'Got it'
        }
    };

    const state = {
        user: null,
        lang: 'ru',
        themePreference: 'dark',
        systemQuery: null,
        editing: '',
        crop: {
            image: null,
            objectUrl: '',
            baseScale: 1,
            zoom: 1,
            offsetX: 0,
            offsetY: 0,
            stageW: 320,
            stageH: 320,
            dragging: false,
            startX: 0,
            startY: 0,
            startOffsetX: 0,
            startOffsetY: 0
        }
    };

    const $ = function (selector, root) {
        return (root || document).querySelector(selector);
    };

    function t(key) {
        return (DICTIONARY[state.lang] && DICTIONARY[state.lang][key])
            || DICTIONARY.ru[key]
            || key;
    }

    function applyLanguage(lang) {
        state.lang = lang === 'en' ? 'en' : 'ru';

        try {
            localStorage.setItem(LANG_KEY, state.lang);
        } catch (error) {
            // ignore
        }

        document.documentElement.lang = state.lang;

        document.querySelectorAll('[data-i18n]').forEach(function (node) {
            const key = node.getAttribute('data-i18n');
            const value = t(key);

            if (value !== key) node.textContent = value;
        });

        document.querySelectorAll('[data-i18n-placeholder]').forEach(function (node) {
            node.setAttribute(
                'placeholder',
                t(node.getAttribute('data-i18n-placeholder'))
            );
        });

        document.querySelectorAll('[data-i18n-title]').forEach(function (node) {
            node.setAttribute(
                'title',
                t(node.getAttribute('data-i18n-title'))
            );
        });

        const language = $('#settingsLanguage');

        if (language) {
            language.value = state.lang;
            language.options[0].textContent = state.lang === 'en' ? 'Russian' : 'Русский';
            language.options[1].textContent = state.lang === 'en' ? 'English' : 'English';
        }

        // Заглушки плеера переводим, только пока не играет реальный трек.
        const bpTitle = $('#bpTitle');
        const bpArtist = $('#bpArtist');

        if (bpTitle && (bpTitle.textContent === 'Трек' || bpTitle.textContent === 'Track')) {
            bpTitle.textContent = t('player.track');
        }

        if (bpArtist && (bpArtist.textContent === 'Исполнитель' || bpArtist.textContent === 'Artist')) {
            bpArtist.textContent = t('player.artist');
        }

        renderProfile();
    }

    function applyTheme(preference) {
        state.themePreference = ['light', 'dark', 'system'].indexOf(preference) !== -1
            ? preference
            : 'dark';

        try {
            localStorage.setItem(THEME_KEY, state.themePreference);
        } catch (error) {
            // ignore
        }

        const effective = state.themePreference === 'system'
            ? (state.systemQuery && state.systemQuery.matches ? 'dark' : 'light')
            : state.themePreference;

        document.documentElement.dataset.theme = effective;

        const themeMeta = document.querySelector('meta[name="theme-color"]');
        if (themeMeta) themeMeta.setAttribute('content', effective === 'light' ? '#f5f5f7' : '#000000');

        document.querySelectorAll('.theme-card[data-theme-choice]').forEach(function (card) {
            card.classList.toggle(
                'active',
                card.dataset.themeChoice === state.themePreference
            );
        });
    }

    function csrf() {
        if (window.APP_CSRF) return window.APP_CSRF;

        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    async function apiJson(url, body) {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrf()
            },
            body: JSON.stringify(body || {})
        });

        let data = {};

        try {
            data = await response.json();
        } catch (error) {
            // ignore
        }

        if (!response.ok) {
            throw new Error(data.error || 'Ошибка запроса. Попробуйте ещё раз.');
        }

        return data;
    }

    function showError(message, success) {
        const box = $('#settingsError');
        if (!box) return;

        box.textContent = message || '';
        box.classList.toggle('is-success', Boolean(success) && Boolean(message));
    }

    function renderProfile() {
        if (!state.user) return;

        const name = state.user.display_name || state.user.username || '';
        const email = state.user.email || '';
        const phone = state.user.phone || '';

        const nameValue = $('#settingsNameValue');
        const emailValue = $('#settingsEmailValue');
        const phoneValue = $('#settingsPhoneValue');

        if (nameValue) nameValue.textContent = name || '—';
        if (emailValue) emailValue.textContent = email || t('settings.notSet');
        if (phoneValue) phoneValue.textContent = phone || '-';

        const nameInput = $('#settingsNameInput');
        const phoneInput = $('#settingsPhoneInput');

        if (nameInput) nameInput.placeholder = state.lang === 'en' ? 'Your name' : 'Ваше имя';
        if (phoneInput) phoneInput.placeholder = '+7 (999) 999-99-99';
    }

    function applyAvatar(user) {
        const displayName = user && (user.display_name || user.username) || '';
        const initial = displayName.charAt(0).toUpperCase();
        const url = user && user.avatar_url ? user.avatar_url : '';

        [
            ['#sidebarAvatarImage', '#sidebarAvatarInitial'],
            ['#topbarAvatarImage', '#topbarAvatarInitial'],
            ['#settingsAvatarImage', '#settingsAvatarInitial']
        ].forEach(function (pair) {
            const image = $(pair[0]);
            const letter = $(pair[1]);

            if (image) {
                if (url) {
                    image.onerror = function () {
                        image.hidden = true;
                        if (letter) letter.hidden = false;
                    };
                    image.src = url;
                    image.hidden = false;
                } else {
                    image.hidden = true;
                    image.removeAttribute('src');
                }
            }

            if (letter) {
                letter.textContent = initial || '—';
                letter.hidden = Boolean(url);
            }
        });

        const remove = $('#settingsAvatarRemove');
        if (remove) remove.classList.toggle('hidden', !url);
    }

    function setUser(user) {
        state.user = user;
        window.APP_USER = user;

        if (!user) return;

        const displayName = user.display_name || user.username || '';
        const nameNode = document.querySelector('#sidebarUserName');

        if (nameNode) nameNode.textContent = displayName;

        applyAvatar(user);
        renderProfile();
    }

    async function refreshUser() {
        if (!window.APP_USER) return null;

        try {
            const response = await fetch('api/check_auth.php', {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await response.json();

            if (data.authenticated && data.user) {
                setUser(data.user);
                return data.user;
            }
        } catch (error) {
            // Используем данные, полученные при входе.
        }

        setUser(window.APP_USER);
        return window.APP_USER;
    }

    function openModal(modal) {
        if (!modal) return;
        modal.classList.remove('hidden');
        document.body.classList.add('has-modal');
    }

    function closeModal(modal) {
        if (!modal) return;
        modal.classList.add('hidden');
        document.body.classList.remove('has-modal');
    }

    function closePopover() {
        const popover = $('#profilePopover');
        if (popover) popover.classList.remove('open');
    }

    function openSettings() {
        if (!window.APP_USER) return;

        closePopover();
        showError('');
        cancelEditing();

        const modal = $('#settingsModal');
        openModal(modal);

        // Сначала показываем данные из сессии, затем обновляем из БД.
        if (window.APP_USER) setUser(window.APP_USER);

        switchSettingsTab('general');

        refreshUser().catch(function () {
            setUser(window.APP_USER);
        });

        const close = $('#settingsClose');
        if (close) close.focus();
    }

    function openDownload() {
        closePopover();
        openModal($('#downloadModal'));

        const ok = $('#downloadOk');
        if (ok) ok.focus();
    }

    function closeSettings() {
        closeModal($('#settingsModal'));
        closeModal($('#settingsConfirm'));
        cancelEditing();
        showError('');
    }

    function closeDownload() {
        closeModal($('#downloadModal'));
    }

    function switchSettingsTab(tab) {
        const active = tab === 'profile' ? 'profile' : 'general';

        document.querySelectorAll('.settings-tab[data-settings-tab]').forEach(function (button) {
            button.classList.toggle('active', button.dataset.settingsTab === active);
        });

        const general = $('#settingsGeneralPane');
        const profile = $('#settingsProfilePane');

        if (general) general.classList.toggle('hidden', active !== 'general');
        if (profile) profile.classList.toggle('hidden', active !== 'profile');

        showError('');
        cancelEditing();
    }

    function startEditing(kind) {
        state.editing = kind;

        const row = kind === 'name' ? $('#settingsNameRow') : $('#settingsPhoneRow');
        const editor = kind === 'name' ? $('#settingsNameEditor') : $('#settingsPhoneEditor');
        const input = kind === 'name' ? $('#settingsNameInput') : $('#settingsPhoneInput');
        const link = kind === 'name' ? $('#settingsNameEdit') : $('#settingsPhoneEdit');
        const area = row ? row.querySelector('.settings-value-area') : null;

        if (!row || !editor || !input) return;

        if (area) area.classList.add('is-editing');
        editor.classList.remove('hidden');
        if (link) link.classList.add('hidden');

        input.value = kind === 'name'
            ? (state.user && (state.user.display_name || state.user.username) || '')
            : (state.user && state.user.phone || '');

        input.focus();
        input.select();
    }

    function cancelEditing() {
        state.editing = '';

        document.querySelectorAll('.settings-editor').forEach(function (editor) {
            editor.classList.add('hidden');
        });

        document.querySelectorAll('.settings-value-area').forEach(function (area) {
            area.classList.remove('is-editing');
        });

        ['#settingsNameEdit', '#settingsPhoneEdit'].forEach(function (selector) {
            const link = $(selector);
            if (link) link.classList.remove('hidden');
        });
    }

    async function saveField(kind) {
        const input = kind === 'name' ? $('#settingsNameInput') : $('#settingsPhoneInput');

        if (!input || !state.user) return;

        const body = {};
        body[kind] = input.value.trim();

        if (body[kind] === '') {
            showError(kind === 'name'
                ? 'Введите имя.'
                : 'Введите номер телефона.');
            return;
        }

        showError('');

        try {
            const data = await apiJson('api/update_profile.php', body);

            setUser(data.user);
            cancelEditing();
            showError(t('settings.saved'), true);
        } catch (error) {
            showError(error.message, false);
        }
    }

    async function logoutAll() {
        const button = $('#settingsLogoutAll');
        if (button) button.disabled = true;
        showError('');

        try {
            await apiJson('api/logout_all.php', {});
            window.location.href = 'index.php';
        } catch (error) {
            showError(error.message);
            if (button) button.disabled = false;
        }
    }

    async function deleteAccount() {
        const button = $('#settingsDeleteConfirm');
        if (button) button.disabled = true;
        showError('');

        try {
            await apiJson('api/delete_account.php', { confirm: 'DELETE' });
            window.location.href = 'index.php';
        } catch (error) {
            showError(error.message);
            if (button) button.disabled = false;
            closeModal($('#settingsConfirm'));
        }
    }

    function resizeCropCanvas() {
        const canvas = $('#avatarCropCanvas');
        const stage = $('#avatarCropStage');

        if (!canvas || !stage) return;

        const rect = stage.getBoundingClientRect();
        const dpr = Math.min(window.devicePixelRatio || 1, 2);
        const width = Math.max(1, Math.round(rect.width));
        const height = Math.max(1, Math.round(rect.height));

        state.crop.stageW = width;
        state.crop.stageH = height;

        canvas.width = Math.round(width * dpr);
        canvas.height = Math.round(height * dpr);
        canvas.style.width = width + 'px';
        canvas.style.height = height + 'px';

        const ctx = canvas.getContext('2d');

        if (ctx) ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    }

    function clampCrop() {
        const c = state.crop;

        if (!c.image) return;

        const scale = c.baseScale * c.zoom;
        const imageW = c.image.naturalWidth * scale;
        const imageH = c.image.naturalHeight * scale;

        if (imageW <= c.stageW) {
            c.offsetX = (c.stageW - imageW) / 2;
        } else {
            c.offsetX = Math.min(0, Math.max(c.stageW - imageW, c.offsetX));
        }

        if (imageH <= c.stageH) {
            c.offsetY = (c.stageH - imageH) / 2;
        } else {
            c.offsetY = Math.min(0, Math.max(c.stageH - imageH, c.offsetY));
        }
    }

    function drawCrop() {
        const canvas = $('#avatarCropCanvas');
        const c = state.crop;

        if (!canvas || !c.image) return;

        const ctx = canvas.getContext('2d');

        if (!ctx) return;

        clampCrop();
        ctx.clearRect(0, 0, c.stageW, c.stageH);

        const scale = c.baseScale * c.zoom;
        const width = c.image.naturalWidth * scale;
        const height = c.image.naturalHeight * scale;

        ctx.drawImage(c.image, c.offsetX, c.offsetY, width, height);
    }

    function setCropZoom(value) {
        const c = state.crop;

        if (!c.image) return;

        const oldScale = c.baseScale * c.zoom;
        const nextZoom = Math.min(3, Math.max(1, Number(value) || 1));
        const nextScale = c.baseScale * nextZoom;
        const centerX = c.stageW / 2;
        const centerY = c.stageH / 2;
        const imageX = (centerX - c.offsetX) / oldScale;
        const imageY = (centerY - c.offsetY) / oldScale;

        c.zoom = nextZoom;
        c.offsetX = centerX - imageX * nextScale;
        c.offsetY = centerY - imageY * nextScale;

        const zoom = $('#avatarZoom');
        if (zoom) zoom.value = String(nextZoom);

        drawCrop();
    }

    function closeCropper() {
        const modal = $('#avatarCropper');
        if (modal) modal.classList.add('hidden');

        if (state.crop.objectUrl) {
            URL.revokeObjectURL(state.crop.objectUrl);
        }

        state.crop.image = null;
        state.crop.objectUrl = '';
        state.crop.dragging = false;

        const error = $('#avatarCropError');
        if (error) error.textContent = '';

        const input = $('#settingsAvatarInput');
        if (input) input.value = '';
    }

    function openCropper(file) {
        if (!file) return;

        if (['image/jpeg', 'image/png', 'image/webp'].indexOf(file.type) === -1) {
            showError('Выберите JPEG, PNG или WebP.');
            return;
        }

        if (file.size > 5 * 1024 * 1024) {
            showError('Файл больше 5 МБ.');
            return;
        }

        closeCropper();

        const image = new Image();
        const objectUrl = URL.createObjectURL(file);

        image.onload = function () {
            state.crop.image = image;
            state.crop.objectUrl = objectUrl;
            state.crop.zoom = 1;

            openModal($('#avatarCropper'));

            window.requestAnimationFrame(function () {
                resizeCropCanvas();

                const c = state.crop;
                c.baseScale = Math.max(
                    c.stageW / image.naturalWidth,
                    c.stageH / image.naturalHeight
                );
                c.offsetX = (c.stageW - image.naturalWidth * c.baseScale) / 2;
                c.offsetY = (c.stageH - image.naturalHeight * c.baseScale) / 2;

                const zoom = $('#avatarZoom');
                if (zoom) zoom.value = '1';

                drawCrop();
            });
        };

        image.onerror = function () {
            URL.revokeObjectURL(objectUrl);
            showError('Не удалось открыть изображение.');
        };

        image.src = objectUrl;
    }

    async function uploadAvatar(blob) {
        const form = new FormData();
        form.append('avatar', blob, 'avatar.webp');

        const button = $('#avatarCropSave');

        if (button) button.disabled = true;
        const error = $('#avatarCropError');
        if (error) error.textContent = '';

        try {
            const response = await fetch('api/upload_avatar.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-CSRF-Token': csrf()
                },
                body: form
            });

            let data = {};

            try {
                data = await response.json();
            } catch (parseError) {
                // ignore
            }

            if (!response.ok) {
                throw new Error(data.error || 'Не удалось сохранить фото.');
            }

            if (state.user) {
                state.user.avatar_url = data.avatar_url || '';
                window.APP_USER = state.user;
                applyAvatar(state.user);
            }

            closeCropper();
            showError('Фото профиля обновлено.', true);
        } catch (uploadError) {
            if (error) error.textContent = uploadError.message;
        } finally {
            if (button) button.disabled = false;
        }
    }

    function saveCroppedAvatar() {
        const c = state.crop;

        if (!c.image) return;

        const scale = c.baseScale * c.zoom;
        const sourceX = Math.max(0, -c.offsetX / scale);
        const sourceY = Math.max(0, -c.offsetY / scale);
        const sourceSize = Math.min(
            c.stageW / scale,
            c.stageH / scale,
            c.image.naturalWidth - sourceX,
            c.image.naturalHeight - sourceY
        );

        const output = document.createElement('canvas');
        output.width = 256;
        output.height = 256;

        const ctx = output.getContext('2d');

        if (!ctx) return;

        ctx.drawImage(
            c.image,
            sourceX,
            sourceY,
            sourceSize,
            sourceSize,
            0,
            0,
            256,
            256
        );

        const finish = function (blob) {
            if (!blob) {
                const error = $('#avatarCropError');
                if (error) error.textContent = 'Не удалось обработать изображение.';
                return;
            }

            uploadAvatar(blob);
        };

        if (output.toBlob) {
            output.toBlob(finish, 'image/webp', 0.88);
        } else {
            const dataUrl = output.toDataURL('image/jpeg', 0.88);
            const parts = dataUrl.split(',');
            const binary = atob(parts[1]);
            const bytes = new Uint8Array(binary.length);

            for (let i = 0; i < binary.length; i += 1) {
                bytes[i] = binary.charCodeAt(i);
            }

            finish(new Blob([bytes], { type: 'image/jpeg' }));
        }
    }

    async function removeAvatar() {
        const button = $('#settingsAvatarRemove');
        if (button) button.disabled = true;

        try {
            const data = await apiJson('api/delete_avatar.php', {});

            if (state.user) {
                state.user.avatar_url = data.avatar_url || '';
                window.APP_USER = state.user;
                applyAvatar(state.user);
            }

            showError('Фото профиля удалено.', true);
        } catch (error) {
            showError(error.message, false);
        } finally {
            if (button) button.disabled = false;
        }
    }

    function bindAvatarCropper() {
        const change = $('#settingsAvatarChange');
        const input = $('#settingsAvatarInput');
        const remove = $('#settingsAvatarRemove');
        const cropper = $('#avatarCropper');
        const canvas = $('#avatarCropCanvas');

        if (change && input) {
            change.addEventListener('click', function () {
                input.click();
            });
        }

        if (input) {
            input.addEventListener('change', function () {
                openCropper(input.files && input.files[0]);
                input.value = '';
            });
        }

        if (remove) remove.addEventListener('click', removeAvatar);

        const close = $('#avatarCropClose');
        if (close) close.addEventListener('click', closeCropper);

        const cancel = $('#avatarCropCancel');
        if (cancel) cancel.addEventListener('click', closeCropper);

        const save = $('#avatarCropSave');
        if (save) save.addEventListener('click', saveCroppedAvatar);

        const zoom = $('#avatarZoom');
        if (zoom) {
            zoom.addEventListener('input', function () {
                setCropZoom(zoom.value);
            });
        }

        const zoomIn = $('#avatarZoomIn');
        if (zoomIn) {
            zoomIn.addEventListener('click', function () {
                setCropZoom(state.crop.zoom + 0.15);
            });
        }

        const zoomOut = $('#avatarZoomOut');
        if (zoomOut) {
            zoomOut.addEventListener('click', function () {
                setCropZoom(state.crop.zoom - 0.15);
            });
        }

        if (cropper) {
            cropper.addEventListener('click', function (event) {
                if (event.target === cropper) closeCropper();
            });
        }

        if (canvas) {
            canvas.addEventListener('pointerdown', function (event) {
                if (!state.crop.image) return;

                state.crop.dragging = true;
                state.crop.startX = event.clientX;
                state.crop.startY = event.clientY;
                state.crop.startOffsetX = state.crop.offsetX;
                state.crop.startOffsetY = state.crop.offsetY;

                if (canvas.setPointerCapture) {
                    canvas.setPointerCapture(event.pointerId);
                }

                event.preventDefault();
            });

            canvas.addEventListener('pointermove', function (event) {
                if (!state.crop.dragging || !state.crop.image) return;

                state.crop.offsetX = state.crop.startOffsetX
                    + (event.clientX - state.crop.startX);
                state.crop.offsetY = state.crop.startOffsetY
                    + (event.clientY - state.crop.startY);

                drawCrop();
                event.preventDefault();
            });

            const stopDrag = function () {
                state.crop.dragging = false;
            };

            canvas.addEventListener('pointerup', stopDrag);
            canvas.addEventListener('pointercancel', stopDrag);
            canvas.addEventListener('pointerleave', stopDrag);
        }

        window.addEventListener('resize', function () {
            if ($('#avatarCropper') && !$('#avatarCropper').classList.contains('hidden')) {
                resizeCropCanvas();
                drawCrop();
            }
        });
    }

    function bind() {
        const settingsButton = document.querySelector('[data-action="settings"]');
        const downloadButton = document.querySelector('[data-action="download"]');

        if (settingsButton) {
            settingsButton.addEventListener('click', function (event) {
                event.preventDefault();
                openSettings();
            });
        }

        if (downloadButton) {
            downloadButton.addEventListener('click', function (event) {
                event.preventDefault();
                openDownload();
            });
        }

        const settingsClose = $('#settingsClose');
        if (settingsClose) settingsClose.addEventListener('click', closeSettings);

        const downloadClose = $('#downloadClose');
        if (downloadClose) downloadClose.addEventListener('click', closeDownload);

        const downloadOk = $('#downloadOk');
        if (downloadOk) downloadOk.addEventListener('click', closeDownload);

        const settingsModal = $('#settingsModal');
        if (settingsModal) {
            settingsModal.addEventListener('click', function (event) {
                if (event.target === settingsModal) closeSettings();
            });
        }

        const downloadModal = $('#downloadModal');
        if (downloadModal) {
            downloadModal.addEventListener('click', function (event) {
                if (event.target === downloadModal) closeDownload();
            });
        }

        document.querySelectorAll('.settings-tab[data-settings-tab]').forEach(function (button) {
            button.addEventListener('click', function () {
                switchSettingsTab(button.dataset.settingsTab);
            });
        });

        document.querySelectorAll('.theme-card[data-theme-choice]').forEach(function (card) {
            card.addEventListener('click', function () {
                applyTheme(card.dataset.themeChoice);
            });
        });

        const language = $('#settingsLanguage');
        if (language) {
            language.addEventListener('change', function () {
                applyLanguage(language.value);
            });
        }

        const nameEdit = $('#settingsNameEdit');
        if (nameEdit) nameEdit.addEventListener('click', function () { startEditing('name'); });

        const phoneEdit = $('#settingsPhoneEdit');
        if (phoneEdit) phoneEdit.addEventListener('click', function () { startEditing('phone'); });

        const nameSave = $('#settingsNameSave');
        if (nameSave) nameSave.addEventListener('click', function () { saveField('name'); });

        const phoneSave = $('#settingsPhoneSave');
        if (phoneSave) phoneSave.addEventListener('click', function () { saveField('phone'); });

        const nameCancel = $('#settingsNameCancel');
        if (nameCancel) nameCancel.addEventListener('click', cancelEditing);

        const phoneCancel = $('#settingsPhoneCancel');
        if (phoneCancel) phoneCancel.addEventListener('click', cancelEditing);

        document.querySelectorAll('#settingsNameEditor input, #settingsPhoneEditor input')
            .forEach(function (input) {
                input.addEventListener('keydown', function (event) {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        saveField(input.id === 'settingsNameInput' ? 'name' : 'phone');
                    } else if (event.key === 'Escape') {
                        cancelEditing();
                    }
                });
            });

        const logoutAllButton = $('#settingsLogoutAll');
        if (logoutAllButton) logoutAllButton.addEventListener('click', logoutAll);

        const deleteButton = $('#settingsDelete');
        if (deleteButton) {
            deleteButton.addEventListener('click', function () {
                openModal($('#settingsConfirm'));
            });
        }

        const deleteCancel = $('#settingsDeleteCancel');
        if (deleteCancel) {
            deleteCancel.addEventListener('click', function () {
                closeModal($('#settingsConfirm'));
            });
        }

        const deleteConfirm = $('#settingsDeleteConfirm');
        if (deleteConfirm) deleteConfirm.addEventListener('click', deleteAccount);

        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape') return;

            if ($('#avatarCropper') && !$('#avatarCropper').classList.contains('hidden')) {
                closeCropper();
                return;
            }

            if ($('#settingsConfirm') && !$('#settingsConfirm').classList.contains('hidden')) {
                closeModal($('#settingsConfirm'));
                return;
            }

            if ($('#downloadModal') && !$('#downloadModal').classList.contains('hidden')) {
                closeDownload();
                return;
            }

            if ($('#settingsModal') && !$('#settingsModal').classList.contains('hidden')) {
                closeSettings();
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        state.systemQuery = window.matchMedia
            ? window.matchMedia('(prefers-color-scheme: dark)')
            : null;

        let savedTheme = 'dark';
        let savedLang = 'ru';

        try {
            savedTheme = localStorage.getItem(THEME_KEY) || 'dark';
            savedLang = localStorage.getItem(LANG_KEY) || 'ru';
        } catch (error) {
            // ignore
        }

        if (state.systemQuery) {
            const onChange = function () {
                if (state.themePreference === 'system') {
                    applyTheme('system');
                }
            };

            if (typeof state.systemQuery.addEventListener === 'function') {
                state.systemQuery.addEventListener('change', onChange);
            } else if (typeof state.systemQuery.addListener === 'function') {
                state.systemQuery.addListener(onChange);
            }
        }

        applyTheme(savedTheme);
        applyLanguage(savedLang);
        bind();
        bindAvatarCropper();

        // Профиль мог загрузиться до settings.js.
        if (window.APP_USER) setUser(window.APP_USER);
    });
})();
