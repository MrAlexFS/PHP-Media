/* VARO SOUND — вход/регистрация с Google reCAPTCHA v3 + резервным v2. */
(function () {
    'use strict';

    var body = document.body;
    var mode = body.getAttribute('data-auth-mode') || 'login';
    var redirect = body.getAttribute('data-redirect') || '/';
    var csrf = body.getAttribute('data-csrf') || '';
    var form = document.getElementById('authForm');
    var verifyStep = document.getElementById('verifyStep');
    var resetStep = document.getElementById('resetStep');
    var resetCodeStep = document.getElementById('resetCodeStep');
    var pending = { email: '', phone: '', username: '', password: '', login: '' };
    var reset = { email: '', userId: null };

    function errorFor(name) {
        return document.querySelector('[data-error-for="' + name + '"]');
    }

    function clearErrors() {
        document.querySelectorAll('.auth-error').forEach(function (node) {
            node.textContent = '';
        });
        document.querySelectorAll('.auth-field input').forEach(function (input) {
            input.classList.remove('is-invalid');
        });
    }

    function setError(name, message) {
        var node = errorFor(name);
        if (node) node.textContent = message || '';
        var map = {
            login: 'authLogin',
            email: 'authEmail',
            username: 'authUsername',
            password: 'authPassword',
            code: 'verifyCode'
        };
        var input = map[name] ? document.getElementById(map[name]) : null;
        if (input) input.classList.toggle('is-invalid', Boolean(message));
    }

    function showStep(step) {
        [form, verifyStep, resetStep, resetCodeStep].forEach(function (node) {
            if (!node) return;
            node.hidden = node !== step;
        });
        if (step && step !== form) {
            var first = step.querySelector('input:not([type="hidden"])');
            if (first) window.setTimeout(function () { first.focus(); }, 60);
        }
    }

    function setBusy(button, busy, text) {
        if (!button) return;
        if (busy) {
            button.dataset.original = button.innerHTML;
            button.disabled = true;
            button.innerHTML = text || 'Подождите…';
        } else {
            button.disabled = false;
            if (button.dataset.original) {
                button.innerHTML = button.dataset.original;
                delete button.dataset.original;
            }
        }
    }

    function api(url, payload) {
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify(payload)
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                return { ok: response.ok, status: response.status, data: data };
            });
        });
    }

    function safeRedirect() {
        return redirect && redirect.charAt(0) === '/' && redirect.charAt(1) !== '/' ? redirect : '/';
    }

    function validEmail(value) {
        return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
    }

    function validateRegister() {
        clearErrors();
        var email = ((document.getElementById('authEmail') || {}).value || '').trim();
        var password = (document.getElementById('authPassword') || {}).value || '';
        var username = ((document.getElementById('authUsername') || {}).value || '').trim();
        var valid = true;

        if (!validEmail(email)) {
            setError('email', 'Введите корректный email.');
            valid = false;
        }
        if (password.length < 8) {
            setError('password', 'Пароль должен быть не короче 8 символов.');
            valid = false;
        } else if (!/[A-ZА-ЯЁ]/.test(password) || !/[a-zа-яё]/.test(password)) {
            setError('password', 'Добавьте заглавную и строчную буквы.');
            valid = false;
        } else if (!/[!@#$%^&*()_+\-=\[\]{};':"\\|,.<>\/?`~]/.test(password)) {
            setError('password', 'Добавьте специальный символ.');
            valid = false;
        }
        if (username.length < 2 || username.length > 50 || !/^[a-zA-Zа-яА-ЯёЁ0-9_-]+$/.test(username)) {
            setError('username', '2–50 символов: буквы, цифры, _ и -.');
            valid = false;
        }

        return valid ? { email: email, password: password, username: username, phone: '' } : null;
    }

    function validateLogin() {
        clearErrors();
        var login = ((document.getElementById('authLogin') || {}).value || '').trim();
        var password = (document.getElementById('authPassword') || {}).value || '';
        var valid = true;

        if (login === '') {
            setError('login', 'Введите email или имя пользователя.');
            valid = false;
        }
        if (password === '') {
            setError('password', 'Введите пароль.');
            valid = false;
        }

        return valid ? { login: login, password: password } : null;
    }

    function applyServerErrors(data) {
        if (!data || !data.errors) return false;
        var shown = false;
        Object.keys(data.errors).forEach(function (key) {
            if (key === 'login' || key === 'email' || key === 'username' || key === 'password') {
                setError(key, data.errors[key]);
                shown = true;
            }
        });
        return shown;
    }

    function fallbackToken() {
        var input = document.querySelector('[data-recaptcha-fallback]');
        return input ? input.value : '';
    }

    function runCaptcha(action, requestFn) {
        if (window.VARO_RECAPTCHA) {
            return window.VARO_RECAPTCHA.guard(action, requestFn);
        }

        // Сам контроллер не загрузился — используем серверный fallback-токен.
        return Promise.resolve(requestFn({ v3: '', v2: '', fallback: fallbackToken() }));
    }

    async function requestAuth(data) {
        var action = mode === 'register' ? 'register' : 'login';
        var endpoint = mode === 'register' ? 'api/register.php' : 'api/login.php';
        var button = document.getElementById('authSubmit');

        setBusy(button, true, mode === 'register' ? 'Создаём…' : 'Входим…');
        setError('captcha', '');

        try {
            var result = await runCaptcha(action, function (tokens) {
                return api(endpoint, Object.assign({}, data, {
                    website: (document.querySelector('input[name="website"]') || {}).value || '',
                    recaptcha_v3_token: tokens.v3,
                    recaptcha_v2_token: tokens.v2,
                    recaptcha_fallback_token: tokens.fallback || ''
                }));
            });

            var payload = result.data || {};

            if (!result.ok || payload.status === 'error') {
                if (applyServerErrors(payload)) showStep(form);
                setError('captcha', payload.error || payload.message || 'Не удалось выполнить проверку.');
                return;
            }

            if (mode === 'login') {
                window.location.replace(payload.redirect || safeRedirect());
                return;
            }

            if (payload.status === 'registered') {
                window.location.replace(payload.redirect || safeRedirect());
                return;
            }

            if (payload.status === 'codes_sent') {
                pending.email = payload.email || data.email;
                pending.phone = payload.phone || '';
                var emailEcho = document.getElementById('verifyEmail');
                if (emailEcho) emailEcho.textContent = pending.email;

                var dev = document.getElementById('devCode');
                var emailCode = payload.debug_codes && payload.debug_codes.email_code;
                if (dev && emailCode) {
                    dev.textContent = 'Тестовый режим: код ' + emailCode;
                    dev.classList.remove('hidden');
                }

                showStep(verifyStep);
                var codeInput = document.getElementById('verifyCode');
                if (codeInput) codeInput.focus();
                return;
            }

            if (payload.status === 'captcha_required') {
                setError('captcha', payload.message || 'Подтвердите, что вы не робот.');
                return;
            }

            setError('captcha', payload.error || 'Неизвестный ответ сервера.');
        } catch (error) {
            setError('captcha', 'Ошибка сети или проверки. Попробуйте ещё раз.');
        } finally {
            setBusy(button, false);
        }
    }

    if (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var data = mode === 'register' ? validateRegister() : validateLogin();
            if (!data) return;

            if (mode === 'register') {
                pending.email = data.email;
                pending.password = data.password;
                pending.username = data.username;
            } else {
                pending.login = data.login;
                pending.password = data.password;
            }

            requestAuth(data);
        });
    }

    document.addEventListener('varo:captcha-v2', function () {
        var button = document.getElementById('authSubmit');
        var token = window.VARO_RECAPTCHA && typeof window.VARO_RECAPTCHA.getResponse === 'function'
            ? window.VARO_RECAPTCHA.getResponse()
            : '';

        if (!token && button && button.disabled) {
            setBusy(button, false);
            setError('captcha', 'Отметьте «Я не робот», чтобы продолжить.');
        } else if (token) {
            setError('captcha', '');
        }
    });

    document.querySelectorAll('[data-toggle-password]').forEach(function (button) {        button.addEventListener('click', function () {
            var input = document.getElementById(button.dataset.togglePassword);
            if (!input) return;
            var visible = input.type === 'text';
            input.type = visible ? 'password' : 'text';
            button.textContent = visible ? 'Показать' : 'Скрыть';
            button.setAttribute('aria-label', visible ? 'Показать пароль' : 'Скрыть пароль');
        });
    });

    var verifySubmit = document.getElementById('verifySubmit');
    if (verifySubmit) {
        verifySubmit.addEventListener('click', async function () {
            var input = document.getElementById('verifyCode');
            var code = (input.value || '').trim();
            if (!/^\d{6}$/.test(code)) {
                setError('code', 'Введите 6 цифр из письма.');
                return;
            }

            setBusy(verifySubmit, true, 'Подтверждаем…');
            setError('code', '');

            try {
                var result = await api('api/verify_code.php', {
                    target: pending.email,
                    code: code,
                    type: 'email_reg'
                });
                var data = result.data || {};

                if (!result.ok) {
                    setError('code', data.error || 'Неверный код.');
                    return;
                }
                if (data.status === 'registered' || data.status === 'email_verified') {
                    window.location.replace(data.redirect || safeRedirect());
                    return;
                }
                setError('code', data.error || 'Не удалось подтвердить код.');
            } catch (error) {
                setError('code', 'Ошибка сети. Попробуйте ещё раз.');
            } finally {
                setBusy(verifySubmit, false);
            }
        });
    }

    document.getElementById('verifyBack')?.addEventListener('click', function () {
        showStep(form);
    });

    document.querySelectorAll('[data-auth-back]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (resetCodeStep && !resetCodeStep.hidden) {
                showStep(resetStep);
            } else {
                showStep(form);
            }
        });
    });

    var forgot = document.getElementById('forgotLink');
    if (forgot) {
        forgot.addEventListener('click', function (event) {
            event.preventDefault();
            clearErrors();
            showStep(resetStep);
        });
    }

    var resetSend = document.getElementById('resetSend');
    if (resetSend) {
        resetSend.addEventListener('click', async function () {
            var input = document.getElementById('resetEmail');
            var email = (input.value || '').trim();
            if (!validEmail(email)) {
                setError('reset', 'Введите корректный email.');
                return;
            }

            setBusy(resetSend, true, 'Отправляем…');
            setError('reset', '');
            try {
                var result = await api('api/reset_password.php', { target: email, type: 'email' });
                var data = result.data || {};
                if (!result.ok) {
                    setError('reset', data.error || 'Аккаунт не найден.');
                    return;
                }
                reset.email = email;
                reset.userId = data.user_id || null;
                var echo = document.getElementById('resetEmailEcho');
                if (echo) echo.textContent = email;
                var dev = document.getElementById('resetDevCode');
                if (dev && data.debug_code) {
                    dev.textContent = 'Тестовый режим: код ' + data.debug_code;
                    dev.classList.remove('hidden');
                }
                showStep(resetCodeStep);
            } catch (error) {
                setError('reset', 'Ошибка сети. Попробуйте ещё раз.');
            } finally {
                setBusy(resetSend, false);
            }
        });
    }

    var resetConfirm = document.getElementById('resetConfirm');
    if (resetConfirm) {
        resetConfirm.addEventListener('click', async function () {
            var code = ((document.getElementById('resetCode') || {}).value || '').trim();
            var pass = (document.getElementById('resetPassword') || {}).value || '';
            if (!/^\d{6}$/.test(code)) {
                setError('reset', 'Введите 6 цифр из письма.');
                return;
            }
            if (pass.length < 8) {
                setError('reset', 'Новый пароль должен быть не короче 8 символов.');
                return;
            }

            setBusy(resetConfirm, true, 'Меняем пароль…');
            setError('reset', '');
            try {
                var verify = await api('api/verify_code.php', {
                    target: reset.email,
                    code: code,
                    type: 'reset_pass'
                });
                var vdata = verify.data || {};
                if (!verify.ok) {
                    setError('reset', vdata.error || 'Неверный код.');
                    return;
                }
                var userId = vdata.user_id || reset.userId;
                var change = await api('api/change_password.php', {
                    user_id: userId,
                    new_password: pass
                });
                var cdata = change.data || {};
                if (!change.ok) {
                    setError('reset', cdata.error || 'Не удалось изменить пароль.');
                    return;
                }
                window.location.assign('login.php?reset=1' + (redirect !== '/' ? '&redirect=' + encodeURIComponent(redirect) : ''));
            } catch (error) {
                setError('reset', 'Ошибка сети. Попробуйте ещё раз.');
            } finally {
                setBusy(resetConfirm, false);
            }
        });
    }

    document.querySelectorAll('.auth-field input').forEach(function (input) {
        input.addEventListener('input', function () {
            var error = input.closest('.auth-field')?.querySelector('.auth-error');
            if (error) error.textContent = '';
            input.classList.remove('is-invalid');
        });
    });

    if (window.VARO_RECAPTCHA) {
        window.VARO_RECAPTCHA.ensure();
    }
})();
