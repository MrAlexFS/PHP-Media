/* VARO SOUND — единый контроллер Google reCAPTCHA v3/v2. */
(function () {
    'use strict';

    var config = window.RECAPTCHA_CONFIG || {
        enabled: false,
        mode: 'hybrid',
        v3_site_key: '',
        v2_site_key: ''
    };
    var scriptPromise = null;
    var widgetId = null;
    var v2Resolve = null;
    var v2Reject = null;
    var v2Token = '';

    function mountNode() {
        return document.querySelector('[data-recaptcha-mount]');
    }

    function loadScript() {
        if (!config.enabled) return Promise.resolve(null);
        if (window.grecaptcha && typeof window.grecaptcha.render === 'function') {
            return Promise.resolve(window.grecaptcha);
        }
        if (scriptPromise) return scriptPromise;

        scriptPromise = new Promise(function (resolve, reject) {
            var script = document.createElement('script');
            var key = config.mode === 'v2_only' ? 'explicit' : (config.v3_site_key || 'explicit');
            script.src = 'https://www.google.com/recaptcha/api.js?render=' + encodeURIComponent(key);
            script.async = true;
            script.defer = true;
            script.onload = function () {
                if (!window.grecaptcha) {
                    reject(new Error('reCAPTCHA не загрузилась'));
                    return;
                }
                window.grecaptcha.ready(function () {
                    resolve(window.grecaptcha);
                });
            };
            script.onerror = function () {
                reject(new Error('reCAPTCHA недоступна'));
            };
            document.head.appendChild(script);
        });

        return scriptPromise;
    }

    function renderV2() {
        return loadScript().then(function (grecaptcha) {
            var mount = mountNode();
            if (!mount) throw new Error('Не найден контейнер reCAPTCHA');
            if (!config.v2_site_key) throw new Error('Не задан Site Key v2');

            mount.hidden = false;
            mount.classList.add('is-visible');

            if (widgetId === null) {
                widgetId = grecaptcha.render(mount, {
                    sitekey: config.v2_site_key,
                    theme: 'dark',
                    callback: function (token) {
                        v2Token = token;
                        if (v2Resolve) {
                            var resolve = v2Resolve;
                            v2Resolve = null;
                            v2Reject = null;
                            resolve(token);
                        }
                    },
                    'expired-callback': function () {
                        v2Token = '';
                    },
                    'error-callback': function () {
                        v2Token = '';
                        if (v2Reject) {
                            var reject = v2Reject;
                            v2Resolve = null;
                            v2Reject = null;
                            reject(new Error('Ошибка reCAPTCHA v2'));
                        }
                    }
                });
            }

            return widgetId;
        });
    }

    function waitForV2(reset) {
        return loadScript().then(function (grecaptcha) {
            return renderV2().then(function (id) {
                if (reset && id !== null) {
                    v2Token = '';
                    grecaptcha.reset(id);
                }

                if (v2Token) return v2Token;

                return new Promise(function (resolve, reject) {
                    v2Resolve = resolve;
                    v2Reject = reject;
                });
            });
        });
    }

    function executeV3(action) {
        return loadScript().then(function (grecaptcha) {
            if (!config.v3_site_key) throw new Error('Не задан Site Key v3');
            return grecaptcha.execute(config.v3_site_key, { action: action });
        });
    }

    function ensure() {
        if (!config.enabled) return Promise.resolve();
        if (config.mode === 'v2_only') {
            return renderV2().then(function () { return true; }).catch(function () { return false; });
        }
        return Promise.resolve();
    }

    function resetV2() {
        v2Token = '';
        if (window.grecaptcha && widgetId !== null) {
            try {
                window.grecaptcha.reset(widgetId);
            } catch (error) {
                // ignore
            }
        }
    }

    function guard(action, requestFn) {
        if (!config.enabled) {
            return Promise.resolve(requestFn({ v3: '', v2: '' }));
        }

        if (config.mode === 'v2_only') {
            return waitForV2(false)
                .then(function (v2) {
                    return requestFn({ v3: '', v2: v2 });
                })
                .then(function (result) {
                    if (result && result.data && result.data.status === 'captcha_required') resetV2();
                    return result;
                });
        }

        return executeV3(action).then(function (v3) {
            return requestFn({ v3: v3, v2: '' }).then(function (result) {
                if (
                    result &&
                    result.data &&
                    result.data.status === 'captcha_required' &&
                    result.data.require_v2
                ) {
                    return waitForV2(true).then(function (v2) {
                        return requestFn({ v3: v3, v2: v2 });
                    }).then(function (second) {
                        if (second && second.data && second.data.status === 'captcha_required') {
                            resetV2();
                        }
                        return second;
                    });
                }
                return result;
            });
        });
    }

    window.VARO_RECAPTCHA = {
        config: config,
        ensure: ensure,
        guard: guard,
        showV2: function () {
            return waitForV2(true).catch(function () { return ''; });
        }
    };
})();
