/**
 * Форма обратной связи VARO SOUND.
 * Google reCAPTCHA v3 + резервный v2, honeypot и rate-limit.
 */
(function () {
    'use strict';

    var modal = document.getElementById('feedbackModal');
    var form = document.getElementById('feedbackForm');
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

    function requestFeedback(payload, tokens) {
        return fetch('api/feedback.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrf()
            },
            body: JSON.stringify(Object.assign({}, payload, {
                recaptcha_v3_token: tokens.v3,
                recaptcha_v2_token: tokens.v2,
                recaptcha_fallback_token: tokens.fallback || ''
            }))
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                return { ok: response.ok, status: response.status, data: data };
            });
        });
    }

    function openFeedback() {
        modal.classList.remove('hidden');
        if (successBox) successBox.classList.add('hidden');
        setError('');
        fillProfile();

        if (window.VARO_RECAPTCHA) {
            window.VARO_RECAPTCHA.ensure();
        }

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

    document.addEventListener('varo:captcha-v2', function () {
        if (submit && submit.disabled) {
            submit.disabled = false;
            submit.textContent = 'Подтвердите «Я не робот»';
        }
    });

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
            website: (document.getElementById('feedbackWebsite') || {}).value || ''
        };

        var run = function () {
            if (!window.VARO_RECAPTCHA) {
                return Promise.resolve(requestFeedback(payload, {
                    v3: '',
                    v2: '',
                    fallback: (document.querySelector('[data-recaptcha-fallback]') || {}).value || ''
                }));
            }
            return window.VARO_RECAPTCHA.guard('feedback', function (tokens) {
                return requestFeedback(payload, tokens);
            });
        };

        run()
            .then(function (result) {
                var data = result.data || {};

                if (!result.ok || data.status === 'error') {
                    setError(data.error || data.message || 'Не удалось отправить обращение.');
                    return;
                }

                form.reset();
                if (successBox) successBox.classList.remove('hidden');
            })
            .catch(function () {
                setError('Ошибка сети или проверки. Попробуйте ещё раз.');
            })
            .finally(function () {
                if (submit) {
                    submit.disabled = false;
                    submit.textContent = 'Отправить обращение';
                }
            });
    });
})();
