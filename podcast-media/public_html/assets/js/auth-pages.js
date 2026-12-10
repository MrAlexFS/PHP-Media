/* VARO SOUND — отдельные страницы входа и регистрации. */
(function () {
    'use strict';

    var body = document.body;
    var mode = body.getAttribute('data-auth-mode') || 'login';
    var redirect = body.getAttribute('data-redirect') || '/';
    var csrf = body.getAttribute('data-csrf') || '';
    var form = document.getElementById('authForm');
    var captchaStep = document.getElementById('captchaStep');
    var verifyStep = document.getElementById('verifyStep');
    var resetStep = document.getElementById('resetStep');
    var resetCodeStep = document.getElementById('resetCodeStep');
    var captchaImage = document.getElementById('captchaImage');
    var captchaCode = document.getElementById('captchaCode');
    var captchaSubmit = document.getElementById('captchaSubmit');
    var authSubmit = document.getElementById('authSubmit');
    var pending = { email: '', phone: '', username: '', password: '', login: '' };
    var reset = { email: '', userId: null };

    function qs(sel) {
        return document.querySelector(sel);
    }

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
        var input = document.getElementById(
            name === 'login' ? 'authLogin' :
            name === 'email' ? 'authEmail' :
            name === 'username' ? 'authUsername' :
            name === 'password' ? 'authPassword' :
            name === 'captcha' ? 'captchaCode' :
            name === 'code' ? 'verifyCode' : ''
        );
        if (input) input.classList.toggle('is-invalid', Boolean(message));
    }

    function showStep(step) {
        [form, captchaStep, verifyStep, resetStep, resetCodeStep].forEach(function (node) {
            if (!node) return;
            node.hidden = node !== step;
        });
        if (step) {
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

    function loadCaptcha() {
        if (captchaCode) captchaCode.value = '';
        if (captchaImage) captchaImage.src = 'api/captcha_image.php?t=' + Date.now();
    }

    function safeRedirect() {
        return redirect && redirect.charAt(0) === '/' && redirect.charAt(1) !== '/' ? redirect : '/';
    }

    function validEmail(value) {
        return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
    }

    function validateRegister() {
        clearErrors();
        var email = (document.getElementById('authEmail') || {}).value || '';
        var password = (document.getElementById('authPassword') || {}).value || '';
        var username = (document.getElementById('authUsername') || {}).value || '';
        var valid = true;

        email = email.trim();
        username = username.trim();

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
        if (!valid) return null;

        return { email: email, password: password, username: username, phone: '' };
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

    function handleLoginError(result) {
        var data = result.data || {};
        if (data.errors) {
            Object.keys(data.errors).forEach(function (key) {
                setError(key === 'login' ? 'login' : key, data.errors[key]);
            });
        }
        if (data.error) setError('captcha', data.error);
        if (result.status === 429) setError('login', data.error || 'Слишком много попыток.');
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

            showStep(captchaStep);
            loadCaptcha();
        });
    }

    document.querySelectorAll('[data-toggle-password]').forEach(function (button) {
        button.addEventListener('click', function () {
            var input = document.getElementById(button.dataset.togglePassword);
            if (!input) return;
            var visible = input.type === 'text';
            input.type = visible ? 'password' : 'text';
            button.textContent = visible ? 'Показать' : 'Скрыть';
            button.setAttribute('aria-label', visible ? 'Показать пароль' : 'Скрыть пароль');
        });
    });

    if (captchaImage) captchaImage.addEventListener('error', function () {
        setError('captcha', 'Не удалось загрузить проверку. Обновите страницу.');
    });

    var refresh = document.getElementById('captchaRefresh');
    if (refresh) refresh.addEventListener('click', loadCaptcha);

    if (captchaSubmit) {
        captchaSubmit.addEventListener('click', async function () {
            var code = (captchaCode.value || '').trim();
            if (code.length < 4) {
                setError('captcha', 'Введите код с картинки.');
                return;
            }

            setBusy(captchaSubmit, true, 'Проверяем…');
            setError('captcha', '');

            try {
                var payload = mode === 'register'
                    ? {
                        username: pending.username,
                        email: pending.email,
                        password: pending.password,
                        phone: '',
                        captcha: code
                    }
                    : {
                        login: pending.login,
                        password: pending.password,
                        captcha: code
                    };

                var result = await api(mode === 'register' ? 'api/register.php' : 'api/login.php', payload);
                var data = result.data || {};

                if (!result.ok || data.status === 'error') {
                    if (data.errors && Object.keys(data.errors).length) {
                        if (data.errors.email || data.errors.username || data.errors.password) {
                            showStep(form);
                            Object.keys(data.errors).forEach(function (key) {
                                setError(key, data.errors[key]);
                            });
                        }
                    }
                    setError('captcha', data.error || 'Проверьте код и попробуйте снова.');
                    loadCaptcha();
                    return;
                }

                if (mode === 'login') {
                    window.location.assign(safeRedirect());
                    return;
                }

                if (data.status === 'registered') {
                    window.location.assign(safeRedirect());
                    return;
                }

                if (data.status === 'codes_sent') {
                    pending.email = data.email || pending.email;
                    pending.phone = data.phone || '';
                    var emailEcho = document.getElementById('verifyEmail');
                    if (emailEcho) emailEcho.textContent = pending.email;

                    var dev = document.getElementById('devCode');
                    var emailCode = data.debug_codes && data.debug_codes.email_code;
                    if (dev && emailCode) {
                        dev.textContent = 'Тестовый режим: код ' + emailCode;
                        dev.classList.remove('hidden');
                    }

                    showStep(verifyStep);
                    var codeInput = document.getElementById('verifyCode');
                    if (codeInput) codeInput.focus();
                }
            } catch (error) {
                setError('captcha', 'Ошибка сети. Попробуйте ещё раз.');
                loadCaptcha();
            } finally {
                setBusy(captchaSubmit, false);
            }
        });
    }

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
                if (data.status === 'registered') {
                    window.location.assign(safeRedirect());
                    return;
                }
                if (data.status === 'email_verified') {
                    // Телефон не запрашивался; сервер завершает регистрацию сам.
                    window.location.assign(safeRedirect());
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

    var verifyBack = document.getElementById('verifyBack');
    if (verifyBack) verifyBack.addEventListener('click', function () { showStep(form); });

    document.querySelectorAll('[data-auth-back]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (resetStep && !resetStep.hidden) {
                showStep(form);
            } else if (resetCodeStep && !resetCodeStep.hidden) {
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
})();
