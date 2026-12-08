/**
 * Публичная витрина VARO SOUND.
 * Гость может изучать контент, но любые действия прослушивания/создания
 * ведут в модальное окно входа или регистрации.
 */
(function () {
    'use strict';

    function openAuth(tab) {
        if (typeof window.openAuth === 'function') {
            window.openAuth(tab || 'login');
            return;
        }

        var overlay = document.getElementById('authOverlay');
        if (overlay) overlay.classList.add('active');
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

        if (!form) return;

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            openAuth('login');
        });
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
    }

    function bindLanguage() {
        var button = document.getElementById('guestLangBtn');
        var label = document.getElementById('guestLangLabel');
        if (!button || !label) return;

        button.addEventListener('click', function () {
            var english = label.textContent.trim() === 'English';
            label.textContent = english ? 'Русский' : 'English';
            document.documentElement.lang = english ? 'ru' : 'en';
            button.setAttribute('aria-pressed', english ? 'false' : 'true');
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        bindAuthTriggers();
        bindSearch();
        bindInstallModal();
        bindHome();
        bindLanguage();
    });
})();
