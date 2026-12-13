<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Services/RecaptchaService.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

redirectLegacyAdminPage('captcha');

$user = requireAuthenticatedUser($pdo);
requireAdminRole($user);

$service = new RecaptchaService();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCsrf();

    $clearKey = (string) ($_POST['clear_key'] ?? '');
    $allowedClear = [
        'recaptcha_v3_secret_key',
        'recaptcha_v2_secret_key',
        'recaptcha_v3_site_key',
        'recaptcha_v2_site_key',
    ];

    if (in_array($clearKey, $allowedClear, true)) {
        deleteAppSetting($clearKey);
        adminRedirect('captcha.php', 'Ключ удалён.');
    }

    $mode = (string) ($_POST['recaptcha_mode'] ?? 'hybrid');
    $mode = $mode === 'v2_only' ? 'v2_only' : 'hybrid';
    saveAppSetting('recaptcha_mode', $mode);

    $threshold = (float) ($_POST['recaptcha_v3_threshold'] ?? 0.5);
    $threshold = max(0.1, min(0.9, $threshold));
    saveAppSetting('recaptcha_v3_threshold', number_format($threshold, 1, '.', ''));

    $fields = [
        'recaptcha_v3_site_key',
        'recaptcha_v3_secret_key',
        'recaptcha_v2_site_key',
        'recaptcha_v2_secret_key',
    ];

    foreach ($fields as $field) {
        $value = trim((string) ($_POST[$field] ?? ''));

        if ($value !== '') {
            saveAppSetting($field, $value);
        }
    }

    adminRedirect('captcha.php', 'Настройки защиты сохранены.');
}

$mode = appSetting('recaptcha_mode', 'hybrid') === 'v2_only' ? 'v2_only' : 'hybrid';
$threshold = (float) appSetting('recaptcha_v3_threshold', '0.5');
$v3Site = (string) appSetting('recaptcha_v3_site_key', '');
$v3Secret = (string) appSetting('recaptcha_v3_secret_key', '');
$v2Site = (string) appSetting('recaptcha_v2_site_key', '');
$v2Secret = (string) appSetting('recaptcha_v2_secret_key', '');
$public = $service->getPublicConfig();

renderAdminHeader('Защита / CAPTCHA', $user, 'captcha');
?>

<div class="captcha-page">
    <section class="sources-hero captcha-hero">
        <div>
            <span class="sources-kicker">Безопасность форм</span>
            <h2 class="sources-hero-title">Защита / CAPTCHA</h2>
            <p>Гибридная проверка Google reCAPTCHA: v3 оценивает поведение, v2 подключается как резерв.</p>
        </div>
        <span class="captcha-status <?= $public['enabled'] ? 'is-on' : 'is-off' ?>">
            <i></i><?= $public['enabled'] ? 'Защита активна' : 'Ключи не заданы' ?>
        </span>
    </section>

    <?php if (!$public['enabled']): ?>
        <div class="captcha-warning">
            Пока ключи выбранного режима не заполнены, вход, регистрация и обратная связь работают без CAPTCHA.
            Это сделано, чтобы не заблокировать сайт до первичной настройки.
        </div>
    <?php endif; ?>

    <form method="post" action="captcha.php" class="sources-form captcha-form">
        <?= csrfField() ?>

        <section class="sources-card">
            <div class="sources-card-head">
                <div>
                    <span class="sources-kicker">01</span>
                    <h2>Режим работы</h2>
                </div>
                <span class="sources-chip">google reCAPTCHA</span>
            </div>

            <div class="captcha-mode-grid">
                <label class="captcha-mode-card <?= $mode === 'hybrid' ? 'is-selected' : '' ?>">
                    <input type="radio" name="recaptcha_mode" value="hybrid"
                           <?= $mode === 'hybrid' ? 'checked' : '' ?>>
                    <span class="captcha-mode-icon">✦</span>
                    <strong>Режим 1 — Гибридный</strong>
                    <small>reCAPTCHA v3 + резервный v2. Если оценка ниже порога, появляется «Я не робот».</small>
                </label>
                <label class="captcha-mode-card <?= $mode === 'v2_only' ? 'is-selected' : '' ?>">
                    <input type="radio" name="recaptcha_mode" value="v2_only"
                           <?= $mode === 'v2_only' ? 'checked' : '' ?>>
                    <span class="captcha-mode-icon">◉</span>
                    <strong>Режим 2 — Только v2</strong>
                    <small>Всегда показывается визуальная проверка reCAPTCHA v2 «Я не робот».</small>
                </label>
            </div>

            <div class="sources-field captcha-threshold">
                <label for="recaptcha_v3_threshold">Порог срабатывания v3</label>
                <div class="sources-input-row">
                    <input id="recaptcha_v3_threshold" name="recaptcha_v3_threshold"
                           type="number" step="0.1" min="0.1" max="0.9"
                           value="<?= e(number_format(max(0.1, min(0.9, $threshold)), 1, '.', '')) ?>">
                    <span class="captcha-threshold-note">0.1 — мягче · 0.9 — строже</span>
                </div>
                <small>Если score v3 ниже порога, сервер вернёт требование пройти v2.</small>
            </div>
        </section>

        <section class="sources-card">
            <div class="sources-card-head">
                <div>
                    <span class="sources-kicker">02</span>
                    <h2>reCAPTCHA v3</h2>
                </div>
                <span class="sources-chip">невидимая оценка</span>
            </div>

            <div class="sources-two-col">
                <div class="sources-field">
                    <label for="recaptcha_v3_site_key">Site Key v3</label>
                    <input id="recaptcha_v3_site_key" name="recaptcha_v3_site_key"
                           type="text" value="<?= e($v3Site) ?>"
                           placeholder="Вставьте site key" autocomplete="off">
                </div>
                <div class="sources-field">
                    <label for="recaptcha_v3_secret_key">Secret Key v3</label>
                    <div class="sources-input-row">
                        <input id="recaptcha_v3_secret_key" name="recaptcha_v3_secret_key"
                               type="password" value=""
                               placeholder="<?= $v3Secret !== '' ? 'Секрет сохранён ••••' : 'Вставьте secret key' ?>"
                               autocomplete="new-password">
                        <?php if ($v3Secret !== ''): ?>
                            <button class="sources-clear" type="submit" name="clear_key"
                                    value="recaptcha_v3_secret_key"
                                    onclick="return confirm('Удалить Secret Key v3?');">Очистить</button>
                        <?php endif; ?>
                    </div>
                    <small><?= $v3Secret !== '' ? 'Секрет сохранён в БД и не выводится на страницу.' : 'Секрет нужен для серверной проверки.' ?></small>
                </div>
            </div>
        </section>

        <section class="sources-card">
            <div class="sources-card-head">
                <div>
                    <span class="sources-kicker">03</span>
                    <h2>reCAPTCHA v2</h2>
                </div>
                <span class="sources-chip">«Я не робот»</span>
            </div>

            <div class="sources-two-col">
                <div class="sources-field">
                    <label for="recaptcha_v2_site_key">Site Key v2</label>
                    <input id="recaptcha_v2_site_key" name="recaptcha_v2_site_key"
                           type="text" value="<?= e($v2Site) ?>"
                           placeholder="Вставьте site key" autocomplete="off">
                </div>
                <div class="sources-field">
                    <label for="recaptcha_v2_secret_key">Secret Key v2</label>
                    <div class="sources-input-row">
                        <input id="recaptcha_v2_secret_key" name="recaptcha_v2_secret_key"
                               type="password" value=""
                               placeholder="<?= $v2Secret !== '' ? 'Секрет сохранён ••••' : 'Вставьте secret key' ?>"
                               autocomplete="new-password">
                        <?php if ($v2Secret !== ''): ?>
                            <button class="sources-clear" type="submit" name="clear_key"
                                    value="recaptcha_v2_secret_key"
                                    onclick="return confirm('Удалить Secret Key v2?');">Очистить</button>
                        <?php endif; ?>
                    </div>
                    <small><?= $v2Secret !== '' ? 'Секрет сохранён в БД и не выводится на страницу.' : 'Нужен для резервной проверки.' ?></small>
                </div>
            </div>
        </section>

        <div class="captcha-actions">
            <span>Изменения применяются сразу после сохранения.</span>
            <button class="sources-save" type="submit">Сохранить настройки</button>
        </div>
    </form>
</div>

<?php renderAdminFooter(); ?>
