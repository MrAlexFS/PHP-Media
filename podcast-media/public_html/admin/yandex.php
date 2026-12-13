<?php
declare(strict_types=1);

/**
 * Настройки интеграции с Яндекс.Музыкой (только администратор).
 *
 * Токен можно вставить или заменить через форму; после сохранения
 * выполняется проверка через /account/status и показывается аккаунт.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/yandex_settings.php';
require_once dirname(__DIR__, 2) . '/app/Services/YandexMusicService.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

redirectLegacyAdminPage('yandex');

$user = requireAuthenticatedUser($pdo);
requireAdminRole($user);

$tableExists = true;

try {
    $pdo->query('SELECT 1 FROM app_settings LIMIT 1');
} catch (Throwable $e) {
    $tableExists = false;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCsrf();

    $action = (string) ($_POST['action'] ?? '');

    if (!$tableExists) {
        adminRedirect(
            'yandex.php',
            'Нет таблицы app_settings: примените migration_app_settings.sql.',
            'error'
        );
    }

    if ($action === 'save') {
        $token = trim((string) ($_POST['token'] ?? ''));

        if (strlen($token) < 20) {
            adminRedirect(
                'yandex.php',
                'Токен слишком короткий. Вставьте полный OAuth-токен Яндекс.Музыки.',
                'error'
            );
        }

        $service = new YandexMusicService($token);
        $account = $service->account();

        if ($account === null) {
            adminRedirect(
                'yandex.php',
                'Токен не подошёл: Яндекс отклонил запрос. Проверьте, что токен действует.',
                'error'
            );
        }

        saveAppSetting('yandex_token', $token);
        saveAppSetting('yandex_uid', $account['uid']);
        saveAppSetting('yandex_login', $account['login']);
        saveAppSetting('yandex_checked_at', date('Y-m-d H:i:s'));

        adminRedirect(
            'yandex.php',
            'Токен сохранён. Аккаунт: ' . $account['login']
        );
    }

    if ($action === 'clear') {
        deleteAppSetting('yandex_token');
        deleteAppSetting('yandex_uid');
        deleteAppSetting('yandex_login');
        deleteAppSetting('yandex_checked_at');

        adminRedirect('yandex.php', 'Токен удалён из настроек приложения.');
    }

    adminRedirect('yandex.php', 'Неизвестное действие.', 'error');
}

$token = yandexToken();
$configured = yandexTokenConfigured();

$service = $configured ? new YandexMusicService() : null;
$account = $service?->account();

$dbToken = appSetting('yandex_token');
$source = is_string($dbToken) && $dbToken !== ''
    ? 'база данных (можно изменить здесь)'
    : 'app/config.local.php';

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

renderAdminHeader('Яндекс.Музыка', $user, 'yandex');
?>

<?php if (is_array($flash)): ?>
    <div class="flash flash-<?= e($flash['type'] ?? 'info') ?>" role="status">
        <?= e($flash['message'] ?? '') ?>
    </div>
<?php endif; ?>

<?php if (!$tableExists): ?>
    <div class="flash flash-error">
        Таблицы <code>app_settings</code> нет. Примените
        <code>migration_app_settings.sql</code> к базе.
    </div>
<?php endif; ?>

<section class="panel">
    <div class="panel-head">
        <h2>OAuth-токен Яндекс.Музыки</h2>
        <span class="badge <?= $account ? 'badge-published' : 'badge-draft' ?>">
            <?= $account ? 'Подключено' : 'Не подключено' ?>
        </span>
    </div>

    <dl class="setting-list">
        <div>
            <dt>Текущий токен</dt>
            <dd><code><?= e($configured ? maskSecret($token) : '—') ?></code></dd>
        </div>
        <div>
            <dt>Источник</dt>
            <dd><?= e($source) ?></dd>
        </div>
        <div>
            <dt>Аккаунт</dt>
            <dd>
                <?php if ($account): ?>
                    <?= e($account['login']) ?>
                    <span class="cell-muted">(uid <?= e($account['uid']) ?>)</span>
                <?php else: ?>
                    <span class="cell-muted">не проверен</span>
                <?php endif; ?>
            </dd>
        </div>
        <div>
            <dt>Проверка</dt>
            <dd><?= e(appSetting('yandex_checked_at') ?? '—') ?></dd>
        </div>
    </dl>

    <form method="post" action="yandex.php" class="form-grid">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save">

        <div class="form-row">
            <label for="token">Новый токен</label>
            <input id="token" name="token" type="password"
                   autocomplete="off" spellcheck="false"
                   placeholder="y0__...">
            <small class="hint">
                Токен хранится на сервере и не попадает в браузер.
                Вставьте полный токен из OAuth-приложения Яндекса.
            </small>
        </div>

        <div class="form-actions">
            <button class="btn" type="submit">Сохранить и проверить</button>
        </div>
    </form>

    <?php if ($configured): ?>
        <form method="post" action="yandex.php" class="danger-zone"
              data-confirm="Удалить токен из настроек? Приложение вернётся к значению из config.local.php.">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="clear">
            <button class="btn btn-danger" type="submit">Удалить токен из БД</button>
        </form>
    <?php endif; ?>
</section>

<section class="panel">
    <div class="panel-head"><h2>Что использует токен</h2></div>
    <ul class="setting-list setting-list-plain">
        <li>«Моя волна» — ротор <code>user:onyourwave</code> (рекомендации и фидбек).</li>
        <li>Поиск — треки, подкасты, выпуски, альбомы и исполнители.</li>
        <li>Подкасты — подборка с лендинга и полные списки выпусков.</li>
        <li>Стриминг — прямые ссылки получаются на сервере
            (<code>stream_remote.php</code>) с поддержкой Range.</li>
        <li>Лайки — синхронизация с Яндекс.Музыкой и локальной коллекцией.</li>
    </ul>
    <p class="hint">
        Если токен отозван или истёк, интерфейс покажет уведомление,
        а «Моя волна» переключится на локальную подборку.
    </p>
</section>

<?php renderAdminFooter(); ?>
