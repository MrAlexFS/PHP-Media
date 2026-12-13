'use strict';

(function () {
    const root = document.querySelector('[data-workspace]');
    const content = document.getElementById('adminContent');
    const title = document.getElementById('adminPageTitle');
    const navItems = Array.from(document.querySelectorAll('[data-admin-section]'));
    const sections = window.ADMIN_WORKSPACE && window.ADMIN_WORKSPACE.sections
        ? window.ADMIN_WORKSPACE.sections
        : {};

    if (!root || !content) return;

    let currentSection = window.ADMIN_WORKSPACE
        ? window.ADMIN_WORKSPACE.initialSection
        : 'overview';
    let loading = false;
    let requestToken = 0;

    const fileToSection = {
        'index.php': 'overview',
        'upload-form.php': 'upload',
        'upload-track.php': 'upload-submit',
        'podcasts.php': 'podcasts',
        'tracks.php': 'tracks',
        'tags.php': 'tags',
        'feedback.php': 'feedback',
        'users.php': 'users',
        'sources.php': 'sources',
        'captcha.php': 'captcha',
        'yandex.php': 'yandex',
        'reports.php': 'reports',
        'studio-reviews.php': 'review',
        'studio-search.php': 'search'
    };

    function sectionFromPath(path) {
        if (!path) return '';

        try {
            const url = new URL(path, window.location.href);
            const file = url.pathname.split('/').pop() || '';

            return fileToSection[file] || '';
        } catch (error) {
            return '';
        }
    }

    function setActive(section) {
        navItems.forEach(function (item) {
            item.classList.toggle('is-active', item.dataset.adminSection === section);
        });

        if (title && sections[section]) {
            title.textContent = sections[section];
            document.title = sections[section] + ' — VARO SOUND';
        }
    }

    function setLoading(value) {
        loading = value;
        root.classList.toggle('is-loading', value);
    }

    function showError(message) {
        content.innerHTML = '<div class="workspace-error">' + escapeHtml(message) + '</div>';
    }

    function escapeHtml(value) {
        const div = document.createElement('div');
        div.textContent = String(value || '');
        return div.innerHTML;
    }

    function applyFragment(html) {
        content.innerHTML = html;
    }

    async function loadSection(section, query, pushHistory) {
        if (!sections[section]) {
            showError('Раздел недоступен.');
            return;
        }

        const token = ++requestToken;
        const params = new URLSearchParams();
        params.set('section', section);

        if (query) {
            const extra = new URLSearchParams(query.charAt(0) === '?' ? query.slice(1) : query);
            extra.forEach(function (value, key) {
                if (key !== 'section') params.set(key, value);
            });
        }

        setLoading(true);
        setActive(section);

        try {
            const response = await fetch('section.php?' + params.toString(), {
                cache: 'no-store',
                headers: {
                    'Accept': 'text/html',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'same-origin'
            });
            const html = await response.text();

            if (token !== requestToken) {
                return;
            }

            if (!response.ok) {
                showError('Не удалось открыть раздел (' + response.status + ').');
                return;
            }

            applyFragment(html);
            currentSection = section;

            if (pushHistory !== false) {
                const url = new URL(window.location.href);
                url.search = '';
                url.searchParams.set('section', section);
                extraParamsForHistory(query).forEach(function (value, key) {
                    url.searchParams.set(key, value);
                });
                window.history.pushState({ section: section }, '', url.toString());
            }
        } catch (error) {
            if (token === requestToken) {
                showError('Сеть недоступна. Попробуйте обновить раздел.');
            }
        } finally {
            if (token === requestToken) {
                setLoading(false);
            }
        }
    }

    function extraParamsForHistory(query) {
        const params = new URLSearchParams();

        if (!query) return params;

        new URLSearchParams(query.charAt(0) === '?' ? query.slice(1) : query).forEach(function (value, key) {
            if (key !== 'section') params.set(key, value);
        });

        return params;
    }

    function redirectFromJson(text) {
        try {
            const parsed = JSON.parse(text);

            if (parsed && parsed.redirect) {
                const path = String(parsed.redirect);
                const section = sectionFromPath(path);

                if (section === 'upload-submit') {
                    return { section: 'upload', query: '' };
                }

                let query = '';

                try {
                    query = new URL(path, window.location.href).search;
                } catch (error) {
                    query = '';
                }

                return { section: section || currentSection, query: query };
            }
        } catch (error) {
            return null;
        }

        return null;
    }

    function formDataFor(form, event) {
        const data = new FormData(form);
        const submitter = event && event.submitter;

        if (submitter && submitter.name) {
            data.append(submitter.name, submitter.value || '');
        }

        return data;
    }

    async function submitForm(form, event) {
        if (event) event.preventDefault();

        if (loading) return;

        if (form.hasAttribute('data-confirm')) {
            const message = form.getAttribute('data-confirm') || 'Подтвердить действие?';
            if (!window.confirm(message)) return;
        }

        const method = (form.getAttribute('method') || 'GET').toUpperCase();
        const action = form.getAttribute('action') || window.location.pathname;
        const targetSection = sectionFromPath(action);

        if (!targetSection) {
            form.submit();
            return;
        }

        let actionUrl;

        try {
            actionUrl = new URL(action, window.location.href);
        } catch (error) {
            actionUrl = new URL(window.location.href);
        }

        if (method === 'GET') {
            const params = new URLSearchParams(formDataFor(form, event));
            await loadSection(
                targetSection === 'upload-submit' ? 'upload' : targetSection,
                params.toString(),
                true
            );
            return;
        }

        if (targetSection === 'upload-submit') {
            const params = new URLSearchParams();
            params.set('section', 'upload-submit');
            actionUrl.searchParams.forEach(function (value, key) {
                if (key !== 'section') params.set(key, value);
            });

            setLoading(true);

            try {
                const response = await fetch('section.php?' + params.toString(), {
                    method: 'POST',
                    cache: 'no-store',
                    body: formDataFor(form, event),
                    headers: {
                        'Accept': 'application/json, text/html',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    credentials: 'same-origin'
                });
                const text = await response.text();
                const redirect = redirectFromJson(text);

                if (redirect) {
                    setLoading(false);
                    await loadSection(redirect.section, redirect.query, true);
                } else if (!response.ok) {
                    showError('Не удалось загрузить материал.');
                } else {
                    applyFragment(text);
                }
            } catch (error) {
                showError('Не удалось отправить форму.');
            } finally {
                setLoading(false);
            }

            return;
        }

        const params = new URLSearchParams();
        params.set('section', targetSection);
        actionUrl.searchParams.forEach(function (value, key) {
            if (key !== 'section') params.set(key, value);
        });

        setLoading(true);

        try {
            const response = await fetch('section.php?' + params.toString(), {
                method: 'POST',
                cache: 'no-store',
                body: formDataFor(form, event),
                headers: {
                    'Accept': 'application/json, text/html',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'same-origin'
            });
            const text = await response.text();
            const redirect = redirectFromJson(text);

            if (redirect) {
                setLoading(false);
                await loadSection(redirect.section, redirect.query, true);
            } else if (!response.ok) {
                showError('Не удалось выполнить действие.');
            } else {
                applyFragment(text);
                currentSection = targetSection;
                setActive(targetSection);

                const url = new URL(window.location.href);
                url.search = '';
                url.searchParams.set('section', targetSection);
                window.history.pushState({ section: targetSection }, '', url.toString());
            }
        } catch (error) {
            showError('Не удалось отправить форму.');
        } finally {
            setLoading(false);
        }
    }

    navItems.forEach(function (item) {
        item.addEventListener('click', function () {
            loadSection(item.dataset.adminSection, '', true);
        });
    });

    document.addEventListener('click', function (event) {
        const link = event.target.closest('a[href]');

        if (!link || event.defaultPrevented || event.ctrlKey || event.metaKey
            || event.shiftKey || event.altKey || link.target === '_blank') {
            return;
        }

        const href = link.getAttribute('href');

        if (!href || href.charAt(0) === '#' || href.indexOf('mailto:') === 0
            || href.indexOf('javascript:') === 0 || href.indexOf('../') === 0
            || href.indexOf('/') === 0) {
            return;
        }

        const section = sectionFromPath(href);

        if (!section) return;

        event.preventDefault();
        let query = '';

        try {
            query = new URL(href, window.location.href).search;
        } catch (error) {
            query = '';
        }

        loadSection(section === 'upload-submit' ? 'upload' : section, query, true);
    });

    document.addEventListener('submit', function (event) {
        const form = event.target;

        if (!(form instanceof HTMLFormElement)) return;
        if (form.getAttribute('action') && form.getAttribute('action').includes('logout.php')) return;

        submitForm(form, event);
    });

    window.addEventListener('popstate', function (event) {
        const section = event.state && event.state.section
            ? event.state.section
            : (new URLSearchParams(window.location.search).get('section') || 'overview');

        loadSection(sections[section] ? section : 'overview', window.location.search, false);
    });

    loadSection(
        sections[currentSection] ? currentSection : 'overview',
        window.location.search,
        false
    );
})();
