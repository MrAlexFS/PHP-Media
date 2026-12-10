<?php
declare(strict_types=1);

/** @var string $authMode */
/** @var string $authRedirect */

$isRegister = ($authMode ?? 'login') === 'register';
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <base href="<?= e(appBaseUrl()) ?>">
    <meta name="csrf-token" content="<?= e(csrfToken()) ?>">
    <meta name="robots" content="noindex,nofollow">
    <meta name="theme-color" content="#06060a">
    <title><?= $isRegister ? 'Регистрация' : 'Вход' ?> — VARO SOUND</title>
    <meta name="description" content="Вход и регистрация в музыкальной платформе VARO SOUND.">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=swap&subset=cyrillic"
          rel="stylesheet">
    <link rel="stylesheet" href="assets/css/auth-pages.css">
</head>
<body class="auth-page <?= $isRegister ? 'auth-page--register' : 'auth-page--login' ?>"
      data-auth-mode="<?= $isRegister ? 'register' : 'login' ?>"
      data-redirect="<?= e($authRedirect) ?>"
      data-csrf="<?= e(csrfToken()) ?>">

<?php if ($isRegister): ?>
    <div class="auth-shell">
        <aside class="auth-aside">
            <a class="auth-logo" href="/">VARO <span>SOUND</span></a>
            <div class="auth-aside-copy">
                <p class="auth-kicker">Музыка без границ</p>
                <h1>Создай бесплатный аккаунт</h1>
                <p class="auth-lead">Твоя музыка, подкасты и персональные волны — в одном пространстве.</p>
                <ul class="auth-benefits">
                    <li><span class="auth-check">✓</span> Безлимитное прослушивание музыки и подкастов</li>
                    <li><span class="auth-check">✓</span> Умный поиск по Spotify, Яндекс Музыке и VK</li>
                    <li><span class="auth-check">✓</span> Персональные плейлисты и «Моя волна»</li>
                    <li><span class="auth-check">✓</span> Визуальный плеер с эффектами в реальном времени</li>
                </ul>
            </div>
            <div class="auth-visual" aria-hidden="true">
                <div class="auth-glow"></div>
                <div class="auth-waves">
                    <i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i>
                </div>
                <div class="auth-vinyl"></div>
            </div>
        </aside>

        <main class="auth-main">
            <div class="auth-main-top">
                <span>Уже есть аккаунт?</span>
                <a href="login.php<?= $authRedirect !== '/' ? '?redirect=' . rawurlencode($authRedirect) : '' ?>">Войти →</a>
            </div>

            <section class="auth-panel">
                <div class="auth-panel-head">
                    <p class="auth-kicker">Добро пожаловать</p>
                    <h2>Регистрация в VARO SOUND</h2>
                    <p>Заполни данные — остальное займёт меньше минуты.</p>
                </div>

                <form class="auth-form" id="authForm" novalidate>
                    <label class="auth-field">
                        <span>Email</span>
                        <input type="email" id="authEmail" name="email" autocomplete="email"
                               placeholder="you@example.com" maxlength="254" required>
                        <small class="auth-hint">На этот адрес придёт код подтверждения.</small>
                        <em class="auth-error" data-error-for="email"></em>
                    </label>

                    <label class="auth-field">
                        <span>Пароль</span>
                        <div class="auth-password-wrap">
                            <input type="password" id="authPassword" name="password"
                                   autocomplete="new-password" placeholder="Минимум 8 символов"
                                   maxlength="128" required>
                            <button class="auth-eye" type="button" data-toggle-password="authPassword"
                                    aria-label="Показать пароль">Показать</button>
                        </div>
                        <small class="auth-hint">8+ символов, заглавная и строчная буквы, специальный символ (!@#$%…).</small>
                        <em class="auth-error" data-error-for="password"></em>
                    </label>

                    <label class="auth-field">
                        <span>Имя пользователя (Username)</span>
                        <input type="text" id="authUsername" name="username" autocomplete="username"
                               placeholder="Например, alex_music" maxlength="50" required>
                        <small class="auth-hint">Только буквы, цифры, _ и -. От 2 до 50 символов.</small>
                        <em class="auth-error" data-error-for="username"></em>
                    </label>

                    <button class="auth-submit" type="submit" id="authSubmit">
                        <span>Продолжить</span>
                        <span aria-hidden="true">→</span>
                    </button>
                    <p class="auth-note">Создавая аккаунт, ты соглашаешься с правилами сервиса.</p>
                </form>

                <section class="auth-step" id="captchaStep" hidden>
                    <div class="auth-step-head">
                        <p class="auth-kicker">Шаг 2 · Проверка</p>
                        <h2>Введи код с картинки</h2>
                        <p>Это защита от автоматических регистраций.</p>
                    </div>
                    <div class="auth-captcha-box">
                        <img id="captchaImage" src="api/captcha_image.php" width="180" height="56"
                             alt="Код проверки">
                        <button class="auth-refresh" type="button" id="captchaRefresh">↻ Обновить код</button>
                    </div>
                    <label class="auth-field">
                        <span>Код с картинки</span>
                        <input type="text" id="captchaCode" autocomplete="off" spellcheck="false"
                               maxlength="8" placeholder="Например, A7K2M" required>
                        <em class="auth-error" data-error-for="captcha"></em>
                    </label>
                    <button class="auth-submit" type="button" id="captchaSubmit">
                        <span>Продолжить</span><span aria-hidden="true">→</span>
                    </button>
                    <button class="auth-back" type="button" data-auth-back>← Назад к данным</button>
                </section>

                <section class="auth-step" id="verifyStep" hidden>
                    <div class="auth-step-head">
                        <p class="auth-kicker">Шаг 3 · Почта</p>
                        <h2>Подтверди email</h2>
                        <p>Мы отправили 6-значный код на <strong id="verifyEmail"></strong>.</p>
                    </div>
                    <label class="auth-field">
                        <span>Код подтверждения</span>
                        <input type="text" id="verifyCode" inputmode="numeric" autocomplete="one-time-code"
                               maxlength="6" placeholder="000000" required>
                        <em class="auth-error" data-error-for="code"></em>
                    </label>
                    <div class="auth-dev-code hidden" id="devCode"></div>
                    <button class="auth-submit" type="button" id="verifySubmit">
                        <span>Завершить регистрацию</span><span aria-hidden="true">→</span>
                    </button>
                    <button class="auth-back" type="button" id="verifyBack">← Изменить данные</button>
                </section>
            </section>
        </main>
    </div>
<?php else: ?>
    <main class="auth-login-wrap">
        <div class="auth-login-glow" aria-hidden="true"></div>
        <section class="auth-login-card">
            <a class="auth-logo auth-logo--center" href="/">VARO <span>SOUND</span></a>
            <div class="auth-panel-head auth-panel-head--center">
                <p class="auth-kicker">С возвращением</p>
                <h1>Вход в VARO SOUND</h1>
                <p>Продолжи слушать там, где остановился.</p>
            </div>

            <form class="auth-form" id="authForm" novalidate>
                <label class="auth-field">
                    <span>Email или имя пользователя</span>
                    <input type="text" id="authLogin" name="login" autocomplete="username"
                           placeholder="you@example.com или username" maxlength="254" required>
                    <em class="auth-error" data-error-for="login"></em>
                </label>
                <label class="auth-field">
                    <span>Пароль</span>
                    <div class="auth-password-wrap">
                        <input type="password" id="authPassword" name="password"
                               autocomplete="current-password" placeholder="Твой пароль"
                               maxlength="128" required>
                        <button class="auth-eye" type="button" data-toggle-password="authPassword"
                                aria-label="Показать пароль">Показать</button>
                    </div>
                    <em class="auth-error" data-error-for="password"></em>
                </label>
                <div class="auth-row">
                    <a class="auth-link" href="#" id="forgotLink">Забыли пароль?</a>
                </div>
                <button class="auth-submit" type="submit" id="authSubmit">
                    <span>Войти</span><span aria-hidden="true">→</span>
                </button>
            </form>

            <div class="auth-switch-card">
                <span>Впервые в VARO SOUND?</span>
                <a href="register.php<?= $authRedirect !== '/' ? '?redirect=' . rawurlencode($authRedirect) : '' ?>">Создать аккаунт →</a>
            </div>

            <section class="auth-step" id="captchaStep" hidden>
                <div class="auth-step-head">
                    <p class="auth-kicker">Проверка</p>
                    <h2>Введи код с картинки</h2>
                    <p>Остался один шаг до входа.</p>
                </div>
                <div class="auth-captcha-box">
                    <img id="captchaImage" src="api/captcha_image.php" width="180" height="56"
                         alt="Код проверки">
                    <button class="auth-refresh" type="button" id="captchaRefresh">↻ Обновить код</button>
                </div>
                <label class="auth-field">
                    <span>Код с картинки</span>
                    <input type="text" id="captchaCode" autocomplete="off" spellcheck="false"
                           maxlength="8" placeholder="Например, A7K2M" required>
                    <em class="auth-error" data-error-for="captcha"></em>
                </label>
                <button class="auth-submit" type="button" id="captchaSubmit">
                    <span>Войти</span><span aria-hidden="true">→</span>
                </button>
                <button class="auth-back" type="button" data-auth-back>← Назад</button>
            </section>

            <section class="auth-step" id="resetStep" hidden>
                <div class="auth-step-head">
                    <p class="auth-kicker">Восстановление</p>
                    <h2>Сброс пароля</h2>
                    <p>Введите email, на который зарегистрирован аккаунт.</p>
                </div>
                <label class="auth-field">
                    <span>Email</span>
                    <input type="email" id="resetEmail" autocomplete="email" placeholder="you@example.com" required>
                    <em class="auth-error" data-error-for="reset"></em>
                </label>
                <button class="auth-submit" type="button" id="resetSend">
                    <span>Получить код</span><span aria-hidden="true">→</span>
                </button>
                <button class="auth-back" type="button" data-auth-back>← Ко входу</button>
            </section>

            <section class="auth-step" id="resetCodeStep" hidden>
                <div class="auth-step-head">
                    <p class="auth-kicker">Восстановление</p>
                    <h2>Введите код</h2>
                    <p>Код отправлен на <strong id="resetEmailEcho"></strong>.</p>
                </div>
                <label class="auth-field">
                    <span>Код из письма</span>
                    <input type="text" id="resetCode" inputmode="numeric" autocomplete="one-time-code"
                           maxlength="6" placeholder="000000" required>
                    <em class="auth-error" data-error-for="reset"></em>
                </label>
                <label class="auth-field">
                    <span>Новый пароль</span>
                    <input type="password" id="resetPassword" autocomplete="new-password"
                           placeholder="Минимум 8 символов" maxlength="128" required>
                    <em class="auth-error" data-error-for="reset"></em>
                </label>
                <div class="auth-dev-code hidden" id="resetDevCode"></div>
                <button class="auth-submit" type="button" id="resetConfirm">
                    <span>Сменить пароль</span><span aria-hidden="true">→</span>
                </button>
                <button class="auth-back" type="button" data-auth-back>← Ко входу</button>
            </section>
        </section>
    </main>
<?php endif; ?>

<script src="assets/js/auth-pages.js?v=1" defer></script>
</body>
</html>
