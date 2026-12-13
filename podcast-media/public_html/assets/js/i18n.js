'use strict';

/**
 * Системная локализация интерфейса.
 * Названия треков, альбомов, плейлистов и артистов не переводятся.
 */
(function () {
    const KEY = 'mediateka_lang';
    const EXCLUDE = [
        '[data-no-i18n]',
        '.track-row-title',
        '.track-row-artist',
        '.track-row-source',
        '.home-track-card',
        '.home-artist-card',
        '.guest-track-card',
        '.guest-artist-card',
        '.guest-card',
        '.profile-name',
        '.profile-bio',
        '.library-playlist-name',
        '.library-playlist-meta',
        '.library-playlist-item',
        '.studio-submission-copy',
        '.studio-search-result-copy',
        '.studio-search-detail-hero',
        '.studio-material-hero',
        '.studio-review-list-copy',
        '.studio-review-title',
        '.studio-artist-card',
        '.studio-search-artist-head',
        '.workspace-list-main',
        '.admin-user-copy',
        '.settings-profile-name',
        '.auth-user-name',
        '.user-name',
        '.track-name',
        '.artist-name',
        '.playlist-name',
        '.album-name',
        'td',
        'dd',
        '.cell-strong',
        '.cell-muted',
        '.studio-user-name',
        '.studio-user-role',
        '.studio-hero'
    ].join(',');

    const PAIRS = [
        ['Поиск', 'Search'],
        ['Подкасты', 'Podcasts'],
        ['Моя волна', 'My Wave'],
        ['Коллекция', 'Collection'],
        ['Плейлисты', 'Playlists'],
        ['Альбомы', 'Albums'],
        ['Треки', 'Tracks'],
        ['Студия', 'Studio'],
        ['Моя студия', 'My Studio'],
        ['Редакция', 'Editorial'],
        ['Админ-панель', 'Admin panel'],
        ['Профиль', 'Profile'],
        ['Настройки', 'Settings'],
        ['Обратная связь', 'Feedback'],
        ['Скачать приложение', 'Download app'],
        ['Установить приложение', 'Get the app'],
        ['Выйти', 'Log out'],
        ['Выйти со всех устройств', 'Log out of all devices'],
        ['Моя медиатека', 'My Library'],
        ['Недавно', 'Recent'],
        ['Любимые треки', 'Liked Songs'],
        ['История', 'History'],
        ['Недавно прослушано', 'Recently played'],
        ['Сейчас играет', 'Now playing'],
        ['Ничего не играет', 'Nothing playing'],
        ['Выберите трек', 'Choose a track'],
        ['Об исполнителе', 'About artist'],
        ['Информация появится при воспроизведении.', 'Information will appear during playback.'],
        ['Создать', 'Create'],
        ['Создать плейлист', 'Create playlist'],
        ['Создать студию исполнителя', 'Create artist studio'],
        ['Редактировать студию', 'Edit studio'],
        ['Редактировать', 'Edit'],
        ['Редактировать материал', 'Edit material'],
        ['Добавить', 'Add'],
        ['Добавить музыку', 'Add music'],
        ['Добавить трек', 'Add track'],
        ['Удалить', 'Delete'],
        ['Удалить материал', 'Delete material'],
        ['Сохранить', 'Save'],
        ['Отмена', 'Cancel'],
        ['Закрыть', 'Close'],
        ['Изменить', 'Change'],
        ['Найти', 'Search'],
        ['Показать', 'Show'],
        ['Сбросить', 'Reset'],
        ['Одобрить', 'Approve'],
        ['Отклонить', 'Reject'],
        ['Обложка', 'Cover'],
        ['Баннер', 'Banner'],
        ['Название *', 'Title *'],
        ['Исполнитель *', 'Artist *'],
        ['Описание', 'Description'],
        ['Полный текст песни *', 'Full lyrics *'],
        ['Текст песни', 'Lyrics'],
        ['Аудиофайл *', 'Audio file *'],
        ['Выложить', 'Publish'],
        ['Хорошо', 'OK'],
        ['Музыка', 'Music'],
        ['На проверке', 'Pending review'],
        ['Одобрено', 'Approved'],
        ['Отклонено', 'Rejected'],
        ['Файл недоступен', 'File unavailable'],
        ['Ваш материал на проверке. Это занимает не более 30 минут.', 'Your material is under review. This takes no more than 30 minutes.'],
        ['Материал исполнителя', 'Artist material'],
        ['Исполнители на проверке', 'Artists awaiting review'],
        ['Центр проверки', 'Review center'],
        ['Проверка материалов', 'Material review'],
        ['Поиск по студии', 'Studio search'],
        ['Поиск материалов', 'Search materials'],
        ['Искать', 'Search in'],
        ['Все', 'All'],
        ['Трек', 'Track'],
        ['Исполнитель', 'Artist'],
        ['Альбом', 'Album'],
        ['Плейлист', 'Playlist'],
        ['Назад к результатам', 'Back to results'],
        ['Назад к материалам исполнителя', 'Back to artist materials'],
        ['Ко всем исполнителям', 'All artists'],
        ['Ничего не найдено', 'Nothing found'],
        ['Попробуйте другой запрос.', 'Try another query.'],
        ['Материалы в коллекции', 'Collection tracks'],
        ['Студия', 'Studio'],
        ['Пользователь', 'User'],
        ['Добавлено', 'Added'],
        ['Очередь проверки', 'Review queue'],
        ['Очередь пуста', 'Queue is empty'],
        ['Материалы на проверке', 'Materials awaiting review'],
        ['Рабочая область редактора', 'Editor workspace'],
        ['Каталог редактора', 'Editor catalog'],
        ['Назад к результатам', 'Back to results'],
        ['Загрузка', 'Upload'],
        ['Материалы', 'Materials'],
        ['Теги', 'Tags'],
        ['Пользователи', 'Users'],
        ['Источники', 'Sources'],
        ['Защита', 'Security'],
        ['Защита / CAPTCHA', 'Security / CAPTCHA'],
        ['Яндекс Музыка', 'Yandex Music'],
        ['Отчёты', 'Reports'],
        ['Обзор', 'Overview'],
        ['Единая рабочая область', 'Unified workspace'],
        ['Вернуться на сайт', 'Back to site'],
        ['Новый тег', 'New tag'],
        ['Новый материал', 'New material'],
        ['Все материалы', 'All materials'],
        ['Все роли', 'All roles'],
        ['Все статусы', 'All statuses'],
        ['Слушатель', 'Listener'],
        ['Редактор', 'Editor'],
        ['Администратор', 'Administrator'],
        ['Заблокировать', 'Block'],
        ['Разблокировать', 'Unblock'],
        ['Активен', 'Active'],
        ['Заблокирован', 'Blocked'],
        ['Новое', 'New'],
        ['В работе', 'In progress'],
        ['Закрыто', 'Closed'],
        ['Черновик', 'Draft'],
        ['Опубликован', 'Published'],
        ['Скрыт', 'Hidden'],
        ['Черновики', 'Drafts'],
        ['Опубликовано', 'Published'],
        ['Прослушиваний', 'Plays'],
        ['Черновики', 'Drafts'],
        ['Всего материалов', 'Total materials'],
        ['Ваши загрузки', 'Your uploads'],
        ['Последние материалы', 'Latest materials'],
        ['Пока нет загруженных материалов.', 'No uploaded materials yet.'],
        ['Обращения', 'Messages'],
        ['Обращений пока нет.', 'No messages yet.'],
        ['Настройки источников', 'Source settings'],
        ['Режим работы', 'Mode'],
        ['Порог срабатывания v3', 'v3 threshold'],
        ['Прокси и утилиты', 'Proxy and utilities'],
        ['Подключено', 'Connected'],
        ['Не подключено', 'Not connected'],
        ['Не настроено', 'Not configured'],
        ['Не настроен', 'Not configured'],
        ['Настроен', 'Configured'],
        ['Общие', 'General'],
        ['Тема', 'Theme'],
        ['Светлая', 'Light'],
        ['Темная', 'Dark'],
        ['Системная', 'System'],
        ['Язык', 'Language'],
        ['Имя', 'Name'],
        ['Электронная почта', 'Email address'],
        ['Номер телефона', 'Phone number'],
        ['Удалить аккаунт', 'Delete account'],
        ['Удалить аккаунт?', 'Delete account?'],
        ['Отмена', 'Cancel'],
        ['Понятно', 'Got it'],
        ['Играть / пауза', 'Play / pause'],
        ['Предыдущий трек', 'Previous track'],
        ['Следующий трек', 'Next track'],
        ['В коллекцию', 'Add to collection'],
        ['В плейлист', 'Add to playlist'],
        ['Перемешать', 'Shuffle'],
        ['Повтор', 'Repeat'],
        ['Скачать', 'Download'],
        ['Очередь', 'Queue'],
        ['Следующий', 'Next'],
        ['Предыдущий', 'Previous'],
        ['Понятно', 'Got it'],
        ['В разработке', 'In development'],
        ['Приложение в разработке', 'App in development'],
        ['Что хочешь включить?', 'What do you want to play?'],
        ['Создать пользователя', 'Create user'],
        ['Все роли', 'All roles'],
        ['Все статусы', 'All statuses'],
        ['Никнейм', 'Username'],
        ['Пароль', 'Password'],
        ['Роль', 'Role'],
        ['Статус', 'Status'],
        ['Дата', 'Date'],
        ['Действия', 'Actions'],
        ['Название', 'Title'],
        ['Тема и сообщение', 'Subject and message'],
        ['Отправитель', 'Sender'],
        ['Сообщение', 'Message'],
        ['Обращения:', 'Messages:'],
        ['Загрузить аудио', 'Upload audio'],
        ['Загрузить материал', 'Upload material'],
        ['Новый пользователь', 'New user'],
        ['Редактирование', 'Editing'],
        ['Без категории', 'No category'],
        ['Отдельный материал', 'Standalone material'],
        ['Опубликовать сразу', 'Publish immediately'],
        ['Скрыть', 'Hide'],
        ['Длительность, сек', 'Duration, sec'],
        ['Категория', 'Category'],
        ['Подкаст', 'Podcast'],
        ['Загрузить', 'Upload'],
        ['Найти', 'Find'],
        ['Теги:', 'Tags:'],
        ['Пользователи:', 'Users:'],
        ['Обращения: ', 'Messages: '],
        ['Новый тег', 'New tag'],
        ['Добавить', 'Add'],
        ['Название тега', 'Tag name'],
        ['Переименовать', 'Rename'],
        ['Показать сообщение', 'Show message'],
        ['Все обращения', 'All messages'],
        ['Обращения', 'Messages'],
        ['Проверка студий', 'Studio review'],
        ['Материалы исполнителей', 'Artist materials'],
        ['Исполнители', 'Artists'],
        ['На проверке', 'Pending review'],
        ['Опубликовано', 'Published'],
        ['Черновики', 'Drafts'],
        ['Всего материалов', 'Total materials'],
        ['Ваши загрузки', 'Your uploads'],
        ['Последние материалы', 'Latest materials'],
        ['Прослушиваний', 'Plays'],
        ['Дослушано до конца', 'Completed'],
        ['Часов аудио', 'Hours of audio'],
        ['Редакторов', 'Editors'],
        ['Заблокировано', 'Blocked'],
        ['Популярные треки', 'Popular tracks'],
        ['Активные слушатели', 'Active listeners'],
        ['Популярные теги', 'Popular tags'],
        ['Нет данных.', 'No data.'],
        ['Нет статистики по трекам.', 'No track statistics.'],
        ['Теги пока не созданы.', 'No tags created yet.'],
        ['Сначала выберите исполнителя, затем материал, чтобы увидеть обложку, описание и прослушать трек.', 'First select an artist, then a material to see the cover, description and listen to the track.'],
        ['Создай свой первый плейлист', 'Create your first playlist'],
        ['Это совсем не сложно! Мы поможем.', 'It is easy! We will help you.'],
        ['Создать плейлист', 'Create playlist'],
        ['Подпишись на интересные подкасты', 'Subscribe to interesting podcasts'],
        ['Ты будешь узнавать о новых выпусках.', 'You will learn about new episodes.'],
        ['Медиатека', 'Library'],
        ['Музыка, которая', 'Music that'],
        ['звучит как ты.', 'sounds like you.'],
        ['Треки, подкасты и персональная волна в одном пространстве.', 'Tracks, podcasts and a personal wave in one place.'],
        ['Популярные треки', 'Popular tracks'],
        ['Популярные исполнители', 'Popular artists'],
        ['Популярные альбомы и подкасты', 'Popular albums and podcasts'],
        ['Показать всё', 'Show all'],
        ['Пока нет опубликованных треков.', 'No published tracks yet.'],
        ['Предварительный просмотр VARO SOUND', 'VARO SOUND preview'],
        ['Зарегистрируйся, чтобы слушать музыку и подкасты без ограничений.', 'Sign up to listen to music and podcasts without limits.'],
        ['Зарегистрироваться', 'Sign up'],
        ['Скоро', 'Soon'],
        ['Войти', 'Log in'],
        ['Регистрация', 'Sign up']
    ];

    const en = {};
    const ru = {};

    PAIRS.forEach(function (pair) {
        const source = String(pair[0]);
        const target = String(pair[1]);
        en[source] = target;
        if (!(target in ru)) ru[target] = source;
    });

    const DICTIONARY = { ru: ru, en: en };
    let current = 'ru';
    let observer = null;

    function readLang() {
        try {
            const value = localStorage.getItem(KEY);
            if (value === 'ru' || value === 'en') return value;
        } catch (error) {
            // ignore
        }

        return 'ru';
    }

    function shouldSkip(node) {
        const parent = node.parentElement;
        if (!parent) return true;
        if (parent.closest('[contenteditable="true"]')) return true;
        if (parent.closest('.studio-status, .badge')) return false;
        return Boolean(parent.closest(EXCLUDE));
    }

    function translatePattern(text) {
        if (current === 'en') {
            const playlist = text.match(/^Плейлист\s*•\s*(\d+)\s+треков?$/i);
            if (playlist) return 'Playlist • ' + playlist[1] + ' tracks';

            const tracks = text.match(/^(\d+)\s+треков?$/i);
            if (tracks) return tracks[1] + ' tracks';

            const pending = text.match(/^(\d+)\s+на проверке\s*·\s*(\d+)\s+всего$/i);
            if (pending) return pending[1] + ' pending · ' + pending[2] + ' total';

            const awaiting = text.match(/^(\d+)\s+ожидают решения$/i);
            if (awaiting) return awaiting[1] + ' awaiting review';

            const messages = text.match(/^Обращения:\s*(\d+)$/i);
            if (messages) return 'Messages: ' + messages[1];

            const tags = text.match(/^Теги:\s*(\d+)$/i);
            if (tags) return 'Tags: ' + tags[1];

            const users = text.match(/^Пользователи:\s*(\d+)$/i);
            if (users) return 'Users: ' + users[1];
        }

        if (current === 'ru') {
            const playlist = text.match(/^Playlist\s*•\s*(\d+)\s+tracks?$/i);
            if (playlist) return 'Плейлист • ' + playlist[1] + ' треков';

            const tracks = text.match(/^(\d+)\s+tracks?$/i);
            if (tracks) return tracks[1] + ' треков';

            const pending = text.match(/^(\d+)\s+pending\s*·\s*(\d+)\s+total$/i);
            if (pending) return pending[1] + ' на проверке · ' + pending[2] + ' всего';

            const awaiting = text.match(/^(\d+)\s+awaiting review$/i);
            if (awaiting) return awaiting[1] + ' ожидают решения';

            const messages = text.match(/^Messages:\s*(\d+)$/i);
            if (messages) return 'Обращения: ' + messages[1];

            const tags = text.match(/^Tags:\s*(\d+)$/i);
            if (tags) return 'Теги: ' + tags[1];

            const users = text.match(/^Users:\s*(\d+)$/i);
            if (users) return 'Пользователи: ' + users[1];
        }

        return null;
    }

    function translateTextNode(node) {
        if (!node || node.nodeType !== Node.TEXT_NODE || shouldSkip(node)) return;

        const original = String(node.nodeValue || '');
        const trimmed = original.trim();

        if (trimmed === '') return;

        const replacement = (DICTIONARY[current] && DICTIONARY[current][trimmed])
            || translatePattern(trimmed);

        if (!replacement) return;

        const leading = original.match(/^\s*/)[0];
        const trailing = original.match(/\s*$/)[0];
        node.nodeValue = leading + replacement + trailing;
    }

    function translateAttributes(root) {
        const dictionary = DICTIONARY[current] || {};

        (root || document).querySelectorAll(
            'input[placeholder], textarea[placeholder], [title], [aria-label]'
        ).forEach(function (node) {
            ['placeholder', 'title', 'aria-label'].forEach(function (attribute) {
                if (!node.hasAttribute(attribute)) return;
                if (node.closest(EXCLUDE)) return;

                const value = String(node.getAttribute(attribute) || '').trim();
                if (value !== '' && dictionary[value]) {
                    node.setAttribute(attribute, dictionary[value]);
                }
            });
        });
    }

    function apply(root) {
        const target = root && root.nodeType === 1 ? root : document.body;
        if (!target) return;

        if (target.nodeType === Node.TEXT_NODE) {
            translateTextNode(target);
            return;
        }

        const walker = document.createTreeWalker(target, NodeFilter.SHOW_TEXT);
        const nodes = [];
        let node;

        while ((node = walker.nextNode())) nodes.push(node);
        nodes.forEach(translateTextNode);
        translateAttributes(target);
    }

    function updateControls() {
        const label = document.getElementById('topbarLangLabel');
        if (label) label.textContent = current === 'en' ? 'English' : 'Русский';

        ['settingsLanguage', 'adminLanguage'].forEach(function (id) {
            const select = document.getElementById(id);
            if (select) select.value = current;
        });

        const guestLabel = document.getElementById('guestLangLabel');
        if (guestLabel) guestLabel.textContent = current === 'en' ? 'English' : 'Русский';
    }

    function setLang(lang, persist) {
        current = lang === 'en' ? 'en' : 'ru';

        if (persist !== false) {
            try {
                localStorage.setItem(KEY, current);
            } catch (error) {
                // ignore
            }
        }

        document.documentElement.lang = current;
        updateControls();
        apply(document.body);
        window.dispatchEvent(new CustomEvent('varo:language', { detail: { lang: current } }));
    }

    function toggleLang() {
        setLang(current === 'en' ? 'ru' : 'en');
    }

    function bindControls() {
        document.addEventListener('change', function (event) {
            const target = event.target;
            if (!(target instanceof HTMLSelectElement)) return;

            if (target.id === 'settingsLanguage' || target.id === 'adminLanguage') {
                setLang(target.value);
            }
        });

        document.addEventListener('click', function (event) {
            const button = event.target.closest('#topbarLangBtn, #guestLangBtn');
            if (!button) return;
            event.preventDefault();
            event.stopPropagation();
            toggleLang();
        });
    }

    function startObserver() {
        if (observer || !window.MutationObserver) return;

        observer = new MutationObserver(function (mutations) {
            mutations.forEach(function (mutation) {
                mutation.addedNodes.forEach(function (node) {
                    if (node.nodeType === 1 || node.nodeType === 3) {
                        if (node.nodeType === 3) {
                            translateTextNode(node);
                        } else {
                            apply(node);
                        }
                    }
                });
            });
        });

        observer.observe(document.body, { childList: true, subtree: true });
    }

    window.VARO_I18N = {
        getLang: function () { return current; },
        setLang: setLang,
        toggle: toggleLang
    };

    function init() {
        current = readLang();
        bindControls();
        setLang(current, false);
        updateControls();
        startObserver();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
