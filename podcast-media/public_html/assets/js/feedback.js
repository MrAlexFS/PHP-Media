/**
 * Форма обратной связи VARO SOUND.
 * Автономная CAPTCHA: пример приходит с сервера, ответ проверяется
 * в PHP-сессии. Honeypot и rate-limit также проверяются на сервере.
 */
(function () {
    'use strict';

    var modal = document.getElementById('feedbackModal');
    var form = document.getElementById('feedbackForm');
    var question = document.getElementById('feedbackCaptchaQuestion');
    var captchaInput = document.getElementById('feedbackCaptcha');
    var errorBox = document.getElementById('feedbackError');
    var successBox = document.getElementById('feedbackSuccess');
    var submit = document.getElementById('feedbackSubmit');

    if (!modal || !form) return;

    function csrf() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function setError(message) {
        if (errorBox) errorBox.textContent = message || '';
    }

    function loadCaptcha() {
        if (!question) return;

        question.textContent = 'Загрузка…';

        fetch('api/feedback_captcha.php', {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (data && data.question) {
                    question.textContent = data.question + ' = ?';
                } else {
                    question.textContent = 'Нажмите «Другой пример»';
                }
            })
            .catch(function () {
                question.textContent = 'Нажмите «Другой пример»';
            });
    }

    function fillProfile() {
        var user = window.APP_USER;
        if (!user) return;

        var name = document.getElementById('feedbackName');
        var email = document.getElementById('feedbackEmail');

        if (name && !name.value) {
            name.value = user.display_name || user.username || '';
        }

        if (email && !email.value) {
            email.value = user.email || '';
        }
    }

    function openFeedback() {
        modal.classList.remove('hidden');
        if (successBox) successBox.classList.add('hidden');
        setError('');
        fillProfile();
        loadCaptcha();

        var first = document.getElementById('feedbackName');
        if (first && !first.value) {
            setTimeout(function () { first.focus(); }, 80);
        }
    }

    function closeFeedback() {
        modal.classList.add('hidden');
    }

    document.querySelectorAll('#guestFeedbackBtn, #guestFeedbackBtnSide, #feedbackOpenProfile')
        .forEach(function (button) {
            button.addEventListener('click', function (event) {
                event.preventDefault();
                openFeedback();
            });
        });

    var close = document.getElementById('feedbackClose');
    if (close) close.addEventListener('click', closeFeedback);

    modal.addEventListener('click', function (event) {
        if (event.target === modal) closeFeedback();
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !modal.classList.contains('hidden')) {
            closeFeedback();
        }
    });

    var refresh = document.getElementById('feedbackCaptchaRefresh');
    if (refresh) {
        refresh.addEventListener('click', function () {
            if (captchaInput) captchaInput.value = '';
            loadCaptcha();
        });
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        setError('');

        if (submit) {
            submit.disabled = true;
            submit.textContent = 'Отправляем…';
        }

        var payload = {
            name: (document.getElementById('feedbackName') || {}).value || '',
            email: (document.getElementById('feedbackEmail') || {}).value || '',
            subject: (document.getElementById('feedbackSubject') || {}).value || '',
            message: (document.getElementById('feedbackMessage') || {}).value || '',
            website: (document.getElementById('feedbackWebsite') || {}).value || '',
            captcha: (captchaInput || {}).value || ''
        };

        fetch('api/feedback.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrf()
            },
            body: JSON.stringify(payload)
        })
            .then(function (response) {
                return response.json().then(function (data) {
                    return { ok: response.ok, status: response.status, data: data };
                });
            })
            .then(function (result) {
                if (!result.ok || (result.data && result.data.status === 'error')) {
                    var message = (result.data && result.data.error)
                        || 'Не удалось отправить обращение.';
                    setError(message);
                    return;
                }

                form.reset();
                if (captchaInput) captchaInput.value = '';
                if (successBox) successBox.classList.remove('hidden');
                loadCaptcha();
            })
            .catch(function () {
                setError('Ошибка сети. Попробуйте ещё раз.');
            })
            .finally(function () {
                if (submit) {
                    submit.disabled = false;
                    submit.textContent = 'Отправить обращение';
                }
            });
    });
})();
