/* ========================================= */
/* --- AUTH.JS — Система авторизации v10 --- */
/* ========================================= */

(function () {
    'use strict';

    // ==================== СОСТОЯНИЕ ====================
    let currentUser = null;
    let verifyStep = 0;
    let resetType = 'email';
    let resetUserId = null;
    let resetTarget = '';
    let pendingPhoneCode = null;
    let verifyType = '';
    let verifyTargetEmail = '';
    let verifyTargetPhone = '';

    // ==================== DOM ====================
    const $ = (s) => document.querySelector(s);
    const $$ = (s) => document.querySelectorAll(s);

    const overlay = $('#authOverlay');
    const closeBtn = $('#authCloseBtn');
    const tabs = $$('.auth-tab');
    const panels = $$('.auth-panel');
    const userProfileBtn = $('#userProfileBtn');
    const profilePopover = $('#profilePopover');

    // Регистрация
    const regForm = $('#regForm');
    const regUsername = $('#regUsername');
    const regEmail = $('#regEmail');
    const regPhone = $('#regPhone');
    const regPassword = $('#regPassword');
    const regConfirmPassword = $('#regConfirmPassword');
    const regSubmit = $('#regSubmit');

    // Вход
    const loginForm = $('#loginForm');
    const loginField = $('#loginField');
    const loginPassword = $('#loginPassword');

    // Код
    const verifyPanel = $('#panel-verify');
    const verifyTitle = $('#verifyTitle');
    const verifyTarget = $('#verifyTarget');
    const codeInputs = $('#codeInputs');
    const verifySteps = $('#verifySteps');
    const verifyErrorText = $('#verifyErrorText');
    const verifySubmitBtn = $('#verifySubmit');
    const verifyBackBtn = $('#verifyBackBtn');
    const resendCodeBtn = $('#resendCode');

    // Восстановление
    const resetLink = $('#authResetLink');
    const resetPanel = $('#panel-reset');
    const resetSwitcher = $('#resetSwitcher');
    const resetSwitchBtns = resetSwitcher ? $$('.auth-switcher-btn') : [];
    const resetTargetField = $('#resetTargetField');
    const resetTargetLabel = $('#resetTargetLabel');
    const resetSubmit = $('#resetSubmit');
    const resetBackBtn = $('#resetBackBtn');
    const resetPasswordPanel = $('#panel-reset-password');
    const resetNewPassword = $('#resetNewPassword');
    const resetConfirmPassword = $('#resetConfirmPassword');
    const resetPasswordSubmit = $('#resetPasswordSubmit');
    const resetPasswordBack = $('#resetPasswordBack');

    // ==================== УТИЛИТЫ ====================
    function showFieldError(id, text) {
        var el = document.getElementById(id);
        if (el && text) {
            el.textContent = text;
            el.style.opacity = '1';
        }
    }

    function clearFieldError(id) {
        var el = document.getElementById(id);
        if (el) {
            el.textContent = '';
            el.style.opacity = '0';
        }
    }

    function showPanel(name) {
        panels.forEach(function (p) {
            p.classList.toggle('active', p.id === 'panel-' + name);
        });
    }

    // ==================== ПРОВЕРКА АВТОРИЗАЦИИ ====================
    async function checkAuth() {
        try {
            var res = await fetch('api/check_auth.php');
            var data = await res.json();
            if (data.authenticated) {
                window.APP_CSRF = data.csrf || '';
                onLoggedIn(data.user);
            } else {
                onNotLoggedIn();
            }
        } catch (e) {
            onNotLoggedIn();
        }
    }

    var roleLabels = {
        listener: 'Слушатель',
        editor: 'Редактор',
        admin: 'Администратор'
    };

    /**
     * Показывает элементы интерфейса, доступные роли.
     * Реальные проверки всё равно выполняются на сервере.
     */
    function applyRoleUi(user) {
        var role = (user && user.role) ? user.role : 'listener';
        var badge = document.getElementById('roleBadge');
        if (badge) {
            badge.textContent = roleLabels[role] || role;
            badge.className = 'role-badge role-' + role;
        }

        var isEditor = role === 'editor' || role === 'admin';
        var isAdmin = role === 'admin';

        document.querySelectorAll('[data-requires="editor"]').forEach(function (el) {
            el.classList.toggle('hidden', !isEditor);
        });
        document.querySelectorAll('[data-requires="admin"]').forEach(function (el) {
            el.classList.toggle('hidden', !isAdmin);
        });

        var studioLink = document.getElementById('navStudioBtn');
        if (studioLink) studioLink.classList.toggle('hidden', !isEditor);
    }

    function onLoggedIn(user) {
        currentUser = user;
        window.APP_USER = user;
        overlay.classList.add('auth-logged-in');
        overlay.classList.remove('active');
        document.body.classList.remove('auth-blocked', 'guest-mode');
        closeBtn.style.display = 'none';

        if (userProfileBtn) {
            var avatar = userProfileBtn.querySelector('.avatar');
            var span = userProfileBtn.querySelector('.user-name');
            var displayName = user.display_name || user.username || '';
            if (avatar) {
                var avatarImg = avatar.querySelector('.avatar-img');
                var avatarInitial = avatar.querySelector('#sidebarAvatarInitial')
                    || avatar.querySelector('span');

                if (avatarImg) {
                    if (user.avatar_url) {
                        avatarImg.src = user.avatar_url;
                        avatarImg.hidden = false;
                    } else {
                        avatarImg.hidden = true;
                        avatarImg.removeAttribute('src');
                    }
                }

                if (avatarInitial) {
                    avatarInitial.textContent = displayName.charAt(0).toUpperCase();
                    avatarInitial.hidden = Boolean(user.avatar_url);
                }
            }
            if (span) span.textContent = displayName;
        }

        var topbarAvatar = document.getElementById('topbarAvatarImage');
        var topbarInitial = document.getElementById('topbarAvatarInitial');

        if (topbarAvatar && user.avatar_url) {
            topbarAvatar.src = user.avatar_url;
            topbarAvatar.hidden = false;
            if (topbarInitial) topbarInitial.hidden = true;
        } else if (topbarInitial) {
            topbarInitial.textContent = (user.display_name || user.username || 'V').charAt(0).toUpperCase();
            topbarInitial.hidden = false;
            if (topbarAvatar) topbarAvatar.hidden = true;
        }

        closeBtn.style.display = 'flex';

        applyRoleUi(user);

        if (window.APP_CSRF) {
            var meta = document.querySelector('meta[name="csrf-token"]');
            if (meta) meta.setAttribute('content', window.APP_CSRF);
        }

        if (typeof window.initPlayerAfterAuth === 'function') {
            window.initPlayerAfterAuth();
        }
    }

    function onNotLoggedIn() {
        currentUser = null;
        window.APP_USER = null;
        overlay.classList.remove('auth-logged-in', 'active');
        document.body.classList.remove('auth-blocked');
        document.body.classList.add('guest-mode');
        closeBtn.style.display = 'none';
    }

    function openAuth(tab) {
        if (currentUser) return;

        overlay.classList.remove('auth-logged-in');
        overlay.classList.add('active');
        closeBtn.style.display = 'flex';

        if (tab === 'login' || tab === 'register') {
            tabs.forEach(function (item) {
                item.classList.toggle('active', item.dataset.tab === tab);
            });
            showPanel(tab);
        }
    }

    function closeAuth() {
        if (currentUser) return;
        overlay.classList.remove('active');
        closeBtn.style.display = 'none';
    }

    window.openAuth = openAuth;
    window.closeAuth = closeAuth;

    function onLoggedOut() {
        currentUser = null;
        window.APP_USER = null;
        window.APP_CSRF = '';
        if (userProfileBtn) {
            var avatar = userProfileBtn.querySelector('.avatar');
            var span = userProfileBtn.querySelector('.user-name');
            if (avatar) {
                var avatarImg = avatar.querySelector('.avatar-img');
                var avatarInitial = avatar.querySelector('#sidebarAvatarInitial')
                    || avatar.querySelector('span');

                if (avatarImg) {
                    avatarImg.hidden = true;
                    avatarImg.removeAttribute('src');
                }

                if (avatarInitial) {
                    avatarInitial.textContent = '';
                    avatarInitial.hidden = false;
                }
            }
            if (span) span.textContent = 'Мой профиль';
        }
        var badge = document.getElementById('roleBadge');
        if (badge) badge.textContent = '';
        closeBtn.style.display = 'none';
        onNotLoggedIn();
    }

    // ==================== ПЕРЕКЛЮЧЕНИЕ ВКЛАДОК ====================
    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            tabs.forEach(function (t) { t.classList.remove('active'); });
            tab.classList.add('active');
            showPanel(tab.dataset.tab);
        });
    });

    // ==================== PUSH-УВЕДОМЛЕНИЯ ====================
    var pushContainer = null;
    function initPushContainer() {
        if (pushContainer) return;
        pushContainer = document.createElement('div');
        pushContainer.id = 'pushContainer';
        pushContainer.style.cssText = 'position:fixed;top:20px;right:20px;z-index:999999;display:flex;flex-direction:column;gap:12px;max-width:380px;pointer-events:none;';
        document.body.appendChild(pushContainer);
    }

    function showPush(title, subtitle, code) {
        initPushContainer();
        var notif = document.createElement('div');
        notif.style.cssText = 'background:#1a1814;color:#e0e0e0;border:1px solid rgba(245,158,11,0.35);border-radius:14px;min-width:330px;max-width:380px;padding:16px 20px;pointer-events:auto;animation:pushSlideIn .3s ease;box-shadow:0 4px 20px rgba(0,0,0,.5);position:relative;';

        // DOM-контейнер для заголовка и подзаголовка.
        // Текст пишется через textContent — без HTML-инъекций.
        var innerDiv = document.createElement('div');
        innerDiv.style.cssText = 'padding-right:28px;';

        var titleEl = document.createElement('div');
        titleEl.style.cssText = 'font-weight:700;font-size:15px;margin-bottom:4px;';
        titleEl.textContent = String(title || '');
        innerDiv.appendChild(titleEl);

        if (subtitle) {
            var subEl = document.createElement('div');
            subEl.style.cssText = 'font-size:14px;opacity:.8;';
            subEl.textContent = String(subtitle);
            innerDiv.appendChild(subEl);
        }

        notif.appendChild(innerDiv);

        // Кнопка «Скопировать и вставить»
        if (code) {
            var copyBtn = document.createElement('button');
            copyBtn.textContent = 'Скопировать и вставить';
            copyBtn.classList.add('push-copy-btn');
            copyBtn.addEventListener('click', function () {
                if (navigator.clipboard) {
                    navigator.clipboard.writeText(code);
                }
                // Находим все видимые ячейки текущего экрана подтверждения
                var cells = codeInputs.querySelectorAll('input');
                var visibleCells = [];
                cells.forEach(function (inp) { if (inp.offsetParent !== null) visibleCells.push(inp); });
                visibleCells.forEach(function (input, idx) {
                    input.value = String(code)[idx] || '';
                });
                // Блокируем кнопку
                copyBtn.classList.add('copied');
                copyBtn.disabled = true;
                // Запускаем проверку кода
                var fullCode = '';
                visibleCells.forEach(function (inp) { fullCode += inp.value; });
                if (fullCode.length >= 1) {
                    submitCode(fullCode);
                }
            });
            notif.appendChild(copyBtn);
        }

        // Кнопка закрытия (крестик)
        var closeBtn2 = document.createElement('button');
        closeBtn2.textContent = '\u00d7';
        closeBtn2.style.cssText = 'position:absolute;top:12px;right:14px;background:none;border:none;color:#888;cursor:pointer;font-size:18px;pointer-events:auto;';
        closeBtn2.addEventListener('click', function () { notif.remove(); });
        notif.appendChild(closeBtn2);

        pushContainer.prepend(notif);
        setTimeout(function () { if (notif.parentNode) notif.remove(); }, 12000);
    }

    // ==================== ЯЧЕЙКИ КОДА ====================
    function showVerifyStep(step, email, phone) {
        verifyStep = step;
        verifyTargetEmail = email || '';
        verifyTargetPhone = phone || '';
        verifyErrorText.textContent = '';
        verifyErrorText.style.opacity = '0';

        if (step === 0) {
            verifyTitle.textContent = 'Подтверждение email';
            verifyTarget.textContent = email;
            verifySteps.innerHTML = '<div class="auth-step-dot current"></div><div class="auth-step-dot"></div>';
            createCodeInputs(6, 'email_reg', email);
        } else {
            verifyTitle.textContent = 'Подтверждение телефона';
            verifyTarget.textContent = phone;
            verifySteps.innerHTML = '<div class="auth-step-dot"></div><div class="auth-step-dot current"></div>';
            createCodeInputs(4, 'phone_reg', phone);
        }

        // Переключаем модальное окно на экран кода
        showPanel('verify');
    }

    function createCodeInputs(count, type, target) {
        verifyType = type;
        codeInputs.innerHTML = '';
        for (var i = 0; i < count; i++) {
            var inp = document.createElement('input');
            inp.type = 'text';
            inp.inputMode = 'numeric';
            inp.maxLength = 1;
            inp.style.cssText = 'width:42px;height:48px;text-align:center;font-size:20px;font-weight:700;outline:none;';
            inp.dataset.index = i;
            inp.classList.add('code-input');

            inp.addEventListener('input', function (e) {
                this.value = this.value.replace(/[^0-9]/g, '');
                if (this.value.length === 1) {
                    var next = codeInputs.querySelectorAll('input')[parseInt(this.dataset.index) + 1];
                    if (next) next.focus();
                    verifyAllInputs();
                }
            });

            inp.addEventListener('keydown', function (e) {
                if (e.key === 'Backspace' && this.value === '' && parseInt(this.dataset.index) > 0) {
                    var prev = codeInputs.querySelectorAll('input')[parseInt(this.dataset.index) - 1];
                    if (prev) { prev.focus(); prev.value = ''; verifyAllInputs(); }
                }
            });

            inp.addEventListener('focus', function () { this.select(); });

            codeInputs.appendChild(inp);
        }
        codeInputs.querySelectorAll('input')[0].focus();
    }

    function verifyAllInputs() {
        var inputs = codeInputs.querySelectorAll('input');
        var code = '';
        var allFilled = true;
        inputs.forEach(function (inp) {
            code += inp.value;
            if (inp.value.length !== 1) allFilled = false;
        });
        if (allFilled && code.length >= 1) {
            submitCode(code);
        }
    }

    async function submitCode(code) {
        try {
            var url = 'api/verify_code.php';
            var body = JSON.stringify({ target: (verifyType === 'email_reg') ? verifyTargetEmail : verifyTargetPhone, code: code, type: verifyType });
            var res = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: body });
            var data = await res.json();

            if (!res.ok || data.error) {
                // ОШИБКА: красная тряска
                shakeInputs();
                verifyErrorText.textContent = data.error || 'Неверный код';
                verifyErrorText.style.opacity = '1';
                verifyErrorText.style.color = '#ef4444';
                return;
            }

            // УСПЕХ: зелёная волна
            successInputs();

            if (data.status === 'email_verified') {
                var emailCells = codeInputs.querySelectorAll('input');
                var emailWait = (emailCells.length * 100) + 450 + 750;
                setTimeout(function () {
                    showPush('📱 Новое сообщение (SMS)', 'Код: ' + (data.debug_codes?.phone_code || ''), data.debug_codes?.phone_code || null);
                    showVerifyStep(1, verifyTargetEmail, verifyTargetPhone);
                }, emailWait);
            } else if (data.status === 'registered') {
                if (data.csrf) {
                    window.APP_CSRF = data.csrf;
                    var registeredCsrf = document.querySelector('meta[name="csrf-token"]');
                    if (registeredCsrf) registeredCsrf.setAttribute('content', data.csrf);
                }

                var phoneCells = codeInputs.querySelectorAll('input');
                var phoneWait = (phoneCells.length * 100) + 450 + 750;
                setTimeout(function () {
                    onLoggedIn(data.user || data);
                    showPush('✅ Добро пожаловать в VARO SOUND!', 'Аккаунт создан успешно');
                }, phoneWait);
            }
        } catch (err) {
            shakeInputs();
            verifyErrorText.textContent = 'Ошибка сети: ' + err.message;
            verifyErrorText.style.opacity = '1';
            verifyErrorText.style.color = '#ef4444';
        }
    }

    function shakeInputs() {
        var inputs = codeInputs.querySelectorAll('input');
        inputs.forEach(function (inp) {
            inp.style.borderColor = '#ef4444';
            inp.style.background = '#fca5a5';
            inp.style.animation = 'shake .4s ease';
        });
        setTimeout(function () {
            inputs.forEach(function (inp) {
                inp.style.animation = '';
            });
        }, 500);
    }

    function successInputs() {
        var cells = codeInputs.querySelectorAll('input');
        cells.forEach(function (cell, i) {
            // Сброс старой анимации
            cell.style.animation = 'none';
            cell.offsetHeight; // reflow
            cell.style.animation = '';
            // Задержка старта по очереди
            cell.style.animationDelay = (i * 100) + 'ms';
            cell.classList.add('success');
        });
    }

    // ==================== ВАЛИДАЦИЯ РЕГИСТРАЦИИ ====================
    var pwRules = [
        { id: 'rule-len', test: function (v) { return v.length >= 8; } },
        { id: 'rule-upper', test: function (v) { return /[A-ZА-ЯЁ]/.test(v); } },
        { id: 'rule-lower', test: function (v) { return /[a-zа-яё]/.test(v); } },
        { id: 'rule-special', test: function (v) { return /[!@#$%^&*()_+\-=\[\]{};':"\\|,.<>\/?`~]/.test(v); } },
        { id: 'rule-nodup', test: function (v) { return !/(\d)\1{2,}/.test(v); } }
    ];

    function checkPwRules() {
        var val = regPassword.value;
        pwRules.forEach(function (r) {
            var el = document.getElementById(r.id);
            if (el) {
                var met = r.test(val);
                el.classList.toggle('met', met);
                var check = el.querySelector('.check');
                if (check) check.textContent = met ? '\u2713' : '';
            }
        });
    }

    function checkRegisterForm() {
        if (!regUsername || !regSubmit) return;
        var u = regUsername.value.trim();
        var e = regEmail.value.trim();
        var p = regPhone.value.trim();
        var pw = regPassword.value;
        var cp = regConfirmPassword.value;
        var uOk = u.length >= 2 && u.length <= 50;
        var eOk = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(e);
        var pOk = p.replace(/\D/g, '').length >= 10;
        var pwOk = pwRules.every(function (r) { return r.test(pw); }) && pw.length > 0;
        var cpOk = cp === pw && cp.length > 0;
        regSubmit.disabled = !(uOk && eOk && pOk && pwOk && cpOk);
        if (cp.length > 0) {
            regConfirmPassword.classList.toggle('valid', cpOk);
            regConfirmPassword.classList.toggle('invalid', !cpOk);
        } else {
            regConfirmPassword.classList.remove('valid', 'invalid');
        }
    }

    function bindInput(el, fn) {
        if (!el) return;
        ['input', 'change', 'keyup'].forEach(function (evt) { el.addEventListener(evt, fn); });
    }

    bindInput(regUsername, function () { clearFieldError('errUsername'); checkRegisterForm(); });
    bindInput(regEmail, function () { clearFieldError('errEmail'); checkRegisterForm(); });
    bindInput(regPhone, function () { clearFieldError('errPhone'); checkRegisterForm(); });
    bindInput(regPassword, function () { clearFieldError('errPassword'); checkPwRules(); checkRegisterForm(); });
    bindInput(regConfirmPassword, function () { clearFieldError('errConfirmPassword'); checkRegisterForm(); });

    // Автозаполнение браузером
    document.addEventListener('DOMContentLoaded', function () {
        setTimeout(function () { checkPwRules(); checkRegisterForm(); }, 300);
        setTimeout(function () { checkPwRules(); checkRegisterForm(); }, 800);
        setTimeout(function () { checkPwRules(); checkRegisterForm(); }, 2000);
        checkAuth();
    });

    // ==================== ОТПРАВКА РЕГИСТРАЦИИ ====================
    regForm.addEventListener('submit', async function (e) {
        e.preventDefault();
        if (regPassword.value !== regConfirmPassword.value) {
            showFieldError('errConfirmPassword', 'Пароли не совпадают.');
            return;
        }
        regSubmit.disabled = true;
        try {
            var res = await fetch('api/register.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    username: regUsername.value.trim(),
                    email: regEmail.value.trim().toLowerCase(),
                    phone: regPhone.value.trim(),
                    password: regPassword.value
                })
            });
            var data = await res.json();
            if (!res.ok) {
                if (data.errors) {
                    if (data.errors.username) showFieldError('errUsername', data.errors.username);
                    if (data.errors.email) showFieldError('errEmail', data.errors.email);
                    if (data.errors.phone) showFieldError('errPhone', data.errors.phone);
                    if (data.errors.password) showFieldError('errPassword', data.errors.password);
                }
                regSubmit.disabled = false;
                return;
            }
            if (data.status === 'codes_sent') {
                pendingPhoneCode = data.debug_codes ? data.debug_codes.phone_code : null;
                showPush('\uD83D\uDCE8 Новое письмо (Email)', 'Код: ' + (data.debug_codes ? data.debug_codes.email_code : ''), data.debug_codes ? data.debug_codes.email_code : null);
                showVerifyStep(0, data.email, data.phone);
            }
        } catch (err) {
            showFieldError('errUsername', 'Ошибка сети: ' + err.message);
        }
        regSubmit.disabled = false;
    });

    // ==================== ФОРМА ВХОДА ====================
    loginForm.addEventListener('submit', async function (e) {
        e.preventDefault();
        clearFieldError('errLogin');
        clearFieldError('errPasswordLogin');
        var login = loginField.value.trim();
        var pw = loginPassword.value;
        if (login === '') { showFieldError('errLogin', 'Введите логин или email.'); return; }
        if (pw === '') { showFieldError('errPasswordLogin', 'Введите пароль.'); return; }
        try {
            var res = await fetch('api/login.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ login: login, password: pw })
            });
            var data = await res.json();
            if (!res.ok || data.error) {
                // Полевые ошибки от бэкенда
                if (data.errors) {
                    if (data.errors.login) showFieldError('errLogin', data.errors.login);
                    if (data.errors.password) showFieldError('errPasswordLogin', data.errors.password);
                } else {
                    showFieldError('errLogin', data.error || 'Неверный логин или пароль.');
                }
                return;
            }
            if (data.csrf) {
                window.APP_CSRF = data.csrf;
                var csrfMeta = document.querySelector('meta[name="csrf-token"]');
                if (csrfMeta) csrfMeta.setAttribute('content', data.csrf);
            }
            onLoggedIn(data.user || data);
            showPush('\u2705 Добро пожаловать!', data.message || 'Вход выполнен');
        } catch (err) {
            showFieldError('errLogin', 'Ошибка сети: ' + err.message);
        }
    });

    // ==================== ВОССТАНОВЛЕНИЕ ПАРОЛЯ ====================
    resetLink.addEventListener('click', function () {
        tabs.forEach(function (t) { t.classList.remove('active'); });
        tabs[1].classList.add('active');
        showPanel('reset');
    });

    resetBackBtn.addEventListener('click', function () {
        tabs.forEach(function (t) { t.classList.remove('active'); });
        tabs[1].classList.add('active');
        showPanel('login');
    });

    if (resetSwitcher) {
        resetSwitchBtns.forEach(function (btn) {
            btn.addEventListener('click', function () {
                resetSwitchBtns.forEach(function (b) { b.classList.remove('active'); });
                btn.classList.add('active');
                resetType = btn.dataset.type;
                resetTargetLabel.textContent = (resetType === 'email') ? 'Email' : 'Телефон';
                resetTargetField.placeholder = (resetType === 'email') ? 'user@example.com' : '+7 (999) 999-99-99';
            });
        });
    }

    resetSubmit.addEventListener('click', async function () {
        var target = resetTargetField.value.trim();
        if (!target) { showFieldError('errLogin', 'Введите email или телефон.'); return; }
        try {
            var res = await fetch('api/reset_password.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ target: target, type: resetType })
            });
            var data = await res.json();
            if (!res.ok || data.error) {
                showFieldError('errLogin', data.error || 'Ошибка.');
                return;
            }
            resetUserId = data.user_id || null;
            resetTarget = target;
            var codeLen = data.code_length || 6;
            showPush('\uD83D\uDCE8 Код восстановления', 'Код: ' + data.debug_code, data.debug_code);
            showResetVerify(codeLen, target);
        } catch (err) {
            showFieldError('errLogin', 'Ошибка сети: ' + err.message);
        }
    });

    function showResetVerify(codeLen, target) {
        verifyTitle.textContent = 'Ввод кода восстановления';
        verifyTarget.textContent = target;
        verifySteps.innerHTML = '<div class="auth-step-dot current"></div>';
        createCodeInputs(codeLen, 'reset_pass', target);
        verifyType = 'reset_pass';
        showPanel('verify');
    }

    resetPasswordSubmit.addEventListener('click', async function () {
        var pw = resetNewPassword.value;
        var cp = resetConfirmPassword.value;
        if (pw.length < 8) { alert('Минимум 8 символов'); return; }
        if (pw !== cp) { alert('Пароли не совпадают'); return; }
        try {
            var res = await fetch('api/change_password.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': (document.querySelector('meta[name="csrf-token"]') || {}).content
                        || window.APP_CSRF || ''
                },
                body: JSON.stringify({ user_id: resetUserId, new_password: pw })
            });
            var data = await res.json();
            if (!res.ok || data.error) { alert(data.error || 'Ошибка'); return; }
            showPush('\u2705 Пароль изменён', 'Теперь войдите в аккаунт');
            tabs.forEach(function (t) { t.classList.remove('active'); });
            tabs[1].classList.add('active');
            showPanel('login');
            resetNewPassword.value = '';
            resetConfirmPassword.value = '';
        } catch (err) {
            alert('Ошибка сети: ' + err.message);
        }
    });

        resetPasswordBack.addEventListener('click', function () {
            tabs.forEach(function (t) { t.classList.remove('active'); });
            tabs[1].classList.add('active');
            showPanel('login');
        });

    // ==================== КНОПКИ ПАНЕЛИ КОДА ====================
    if (verifyBackBtn) {
        verifyBackBtn.addEventListener('click', function () {
            if (verifyType === 'reset_pass') {
                tabs.forEach(function (t) { t.classList.remove('active'); });
                tabs[1].classList.add('active');
                showPanel('login');
            } else {
                showPanel('register');
            }
        });
    }

    if (resendCodeBtn) {
        resendCodeBtn.addEventListener('click', function () {
            if (verifyType === 'email_reg') {
                showVerifyStep(0, verifyTargetEmail, verifyTargetPhone);
                showPush('\uD83D\uDCE8 Код отправлен повторно', 'Проверьте почту');
            } else if (verifyType === 'phone_reg') {
                showVerifyStep(1, verifyTargetEmail, verifyTargetPhone);
                showPush('\uD83D\uDCE2 СМС отправлено повторно', 'Проверьте телефон');
            }
        });
    }

    // ==================== ЗАКРЫТИЕ МОДАЛКИ ====================
    closeBtn.addEventListener('click', function () {
        if (currentUser) {
            overlay.classList.add('auth-logged-in');
        } else {
            closeAuth();
        }
    });

    overlay.addEventListener('click', function (e) {
        if (e.target === overlay && !currentUser) {
            closeAuth();
        }
    });

    // ==================== ПРОФИЛЬНОЕ МЕНЮ (POPOVER) ====================
    let popoverVisible = false;

    /**
     * Поповер спозиционирован в CSS: раскрывается строго вверх
     * над кнопкой профиля (bottom: calc(100% + 10px)).
     */
    function togglePopover() {
        if (!currentUser) return;
        popoverVisible = !popoverVisible;
        profilePopover.classList.toggle('open', popoverVisible);
    }

    function closePopover() {
        popoverVisible = false;
        profilePopover.classList.remove('open');
    }

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && popoverVisible) {
            closePopover();
        }

        if (event.key === 'Escape'
            && overlay.classList.contains('active')
            && !currentUser) {
            closeAuth();
        }
    });

    window.addEventListener('resize', function () {
        if (popoverVisible) closePopover();
    });

    if (userProfileBtn) {
        userProfileBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            togglePopover();
        });
    }

    if (profilePopover) {
        // Делегирование: клик по любому элементу внутри popover
        profilePopover.addEventListener('click', function (e) {
            var btn = e.target.closest('.popover-item');
            if (!btn) return;
            var action = btn.dataset.action;
            if (action === 'logout') {
                e.stopPropagation();
                fetch('api/logout.php', {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': window.APP_CSRF || '' }
                }).catch(function () {});
                if (typeof window.resetPlayerState === 'function') {
                    window.resetPlayerState();
                }
                onLoggedOut();
                showPush('\uD83D\uDEAA Вы вышли', 'До свидания');
                closePopover();
            }
        });
    }

    // Закрытие popover при клике вне его
    document.addEventListener('click', function (e) {
        if (!popoverVisible) return;
        if (!profilePopover.contains(e.target) && e.target !== userProfileBtn && !userProfileBtn.contains(e.target)) {
            closePopover();
        }
    });

    // ==================== ИЗБРАННОЕ ====================
    window.loadFavoritesFromDB = async function () {
        if (!currentUser) return;
        try {
            var res = await fetch('api/get_favorites.php');
            var data = await res.json();
            renderFavorites(data.tracks || []);
        } catch (e) {
            console.error('Failed to load favorites:', e);
        }
    };

    function renderFavorites(tracks) {
        var container = document.getElementById('favoritesList');
        if (!container) return;
        container.innerHTML = '';
        if (!tracks || tracks.length === 0) {
            container.innerHTML = '<p style="color:var(--muted);padding:20px 0;">Пока пусто. Нажмите \u2665 на треке, чтобы добавить.</p>';
            return;
        }
        tracks.forEach(function (track) {
            var row = document.createElement('div');
            row.className = 'track-row';
            row.style.cssText = 'display:flex;align-items:center;padding:10px 12px;border-radius:8px;gap:12px;';
            row.innerHTML = '<div style="flex:1;min-width:0;"><div style="font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + escapeHtml(track.track_title) + '</div><div style="font-size:13px;color:var(--muted);">' + escapeHtml(track.track_artist) + '</div></div>';
            var heartBtn = document.createElement('button');
            heartBtn.className = 'fav-heart-btn';
            heartBtn.style.cssText = 'background:none;border:none;cursor:pointer;font-size:20px;padding:4px;';
            heartBtn.innerHTML = '\u2665';
            heartBtn.style.color = '#22c55e';
            heartBtn.title = 'Удалить из избранного';
            heartBtn.addEventListener('click', function () {
                toggleFavorite(track, false);
            });
            var dlBtn = document.createElement('button');
            dlBtn.className = 'fav-dl-btn';
            dlBtn.style.cssText = 'background:none;border:none;cursor:pointer;font-size:18px;padding:4px;opacity:.6;';
            dlBtn.innerHTML = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>';
            dlBtn.title = 'Скачать';
            dlBtn.addEventListener('click', function () {
                downloadTrack(track);
            });
            row.appendChild(heartBtn);
            row.appendChild(dlBtn);
            container.appendChild(row);
        });
    }

    async function toggleFavorite(track, add) {
        if (!currentUser) return;
        try {
            var body = JSON.stringify({
                track_id: track.track_id,
                track_title: track.track_title,
                track_artist: track.track_artist,
                track_audio: track.track_audio || '',
                track_cover: track.track_cover || ''
            });
            var res = await fetch('api/toggle_favorite.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: body
            });
            var data = await res.json();
            if (res.ok) {
                window.loadFavoritesFromDB();
            }
        } catch (e) {
            console.error('Toggle favorite error:', e);
        }
    }

    function downloadTrack(track) {
        var link = document.createElement('a');
        link.href = 'api/download.php?track_id=' + encodeURIComponent(track.track_id);
        link.download = (track.track_artist || 'artist') + ' - ' + (track.track_title || 'track') + '.mp3';
        link.style.display = 'none';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
    }

    function escapeHtml(str) {
        if (!str) return '';
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    // ==================== WAVE FAV BUTTON ====================
    // Кнопка «сердечко» на экране «Моя волна» обрабатывается
    // в player.js — здесь второй обработчик не нужен.

    // ==================== ИНИЦИАЛИЗАЦИЯ ПЛЕЕРА ====================
    // Плеер инициализируется в player.js (window.initPlayerAfterAuth).
    // Здесь ничего не переопределяем, чтобы не сломать очередь треков.

})();


