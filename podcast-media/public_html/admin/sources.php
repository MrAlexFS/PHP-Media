<?php
declare(strict_types=1);

/**
 * Источники музыки, прокси и локальные утилиты.
 * Все секреты хранятся в app_settings и показываются только маской.
 */

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/source_settings.php';
require_once dirname(__DIR__, 2) . '/app/Views/layout.php';

redirectLegacyAdminPage('sources');

$user = requireAuthenticatedUser($pdo);
requireAdminRole($user);

$keyMap = [
    'spotify_sp_dc' => 'source_spotify_sp_dc',
    'vk_token' => 'source_vk_token',
    'vk_cookies' => 'source_vk_cookies',
    'vk_user_agent' => 'source_vk_user_agent',
    'proxy_url' => 'source_proxy_url',
    'ytdlp_path' => 'source_ytdlp_path',
    'ffmpeg_path' => 'source_ffmpeg_path',
    'yandex_token' => 'yandex_token',
];

$clearCache = static function (string $source): void {
    $dir = sourceCacheDir($source);
    $files = glob($dir . DIRECTORY_SEPARATOR . '*');

    if (!is_array($files)) {
        return;
    }

    foreach ($files as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
};

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCsrf();

    $clearKey = (string) ($_POST['clear_key'] ?? '');

    if (isset($keyMap[$clearKey])) {
        deleteAppSetting($keyMap[$clearKey]);

        if ($clearKey === 'spotify_sp_dc') {
            $clearCache('spotify');
        } elseif (str_starts_with($clearKey, 'vk_')) {
            $clearCache('vk');
        } elseif ($clearKey === 'yandex_token') {
            $clearCache('yandex');
        } elseif ($clearKey === 'proxy_url') {
            $clearCache('spotify');
            $clearCache('resolved');
        }

        adminRedirect('sources.php', 'Значение удалено, кэш сброшен.');
    }

    foreach ($keyMap as $field => $settingKey) {
        $value = trim((string) ($_POST[$field] ?? ''));

        if ($value !== '') {
            saveAppSetting($settingKey, $value);
        }
    }

    // Устаревшие OAuth-ключи Client Credentials больше не используются.
    deleteAppSetting('source_spotify_client_id');
    deleteAppSetting('source_spotify_client_secret');

    $clearCache('spotify');
    if (isset($_POST['vk_token']) || isset($_POST['vk_cookies'])) {
        $clearCache('vk');
    }

    adminRedirect('sources.php', 'Настройки источников сохранены, кэш обновлён.');
}

$status = [
    'proxy' => (string) (sourceSetting('proxy_url', '') ?? ''),
    'spotify_cookie' => (string) (sourceSetting('spotify_sp_dc', '') ?? ''),
    'vk_token' => (string) (sourceSetting('vk_token', '') ?? ''),
    'vk_cookies' => (string) (sourceSetting('vk_cookies', '') ?? ''),
    'vk_agent' => (string) (sourceSetting('vk_user_agent', '') ?? ''),
    'ytdlp' => (string) (sourceSetting('ytdlp_path', '') ?? ''),
    'ffmpeg' => (string) (sourceSetting('ffmpeg_path', '') ?? ''),
    'yandex' => yandexToken(),
];

$spotifyToken = sourceCacheRead('spotify', 'token.json', 3500);
$spotifyTokenMinutes = is_array($spotifyToken)
    && !empty($spotifyToken['access_token'])
    ? max(0, (int) round(((int) ($spotifyToken['expires_at'] ?? 0) - time()) / 60))
    : null;

renderAdminHeader('Источники музыки', $user, 'sources');
?>

<div class="sources-page">
    <section class="sources-hero">
        <div>
            <span class="sources-kicker">Интеграции</span>
            <h2 class="sources-hero-title">Источники музыки</h2>
            <p>Маршрутизация запросов, ключи и локальные утилиты для Spotify, VK и Яндекс Музыки.</p>
        </div>
        <div class="sources-route">
            <span>Spotify / yt-dlp</span>
            <strong>SOCKS5H</strong>
            <span>Яндекс / VK</span>
            <strong>DIRECT</strong>
        </div>
    </section>

    <section class="sources-status-grid">
        <article class="sources-status-card">
            <span class="sources-status-label">Прокси</span>
            <strong><?= $status['proxy'] !== '' ? 'Настроен' : 'Не настроен' ?></strong>
            <small><?= e($status['proxy'] ?: 'socks5h://127.0.0.1:10808') ?></small>
        </article>
        <article class="sources-status-card">
            <span class="sources-status-label">Spotify</span>
            <strong><?= $spotifyTokenMinutes !== null ? 'Токен активен' : ($status['spotify_cookie'] !== '' ? 'sp_dc задан' : 'Не настроен') ?></strong>
            <small><?= $spotifyTokenMinutes !== null ? 'осталось ~' . $spotifyTokenMinutes . ' мин.' : 'embed / sp_dc' ?></small>
        </article>
        <article class="sources-status-card">
            <span class="sources-status-label">VK Музыка</span>
            <strong><?= strlen($status['vk_token']) >= 20 || $status['vk_cookies'] !== '' ? 'Подключено' : 'Не настроено' ?></strong>
            <small><?= $status['vk_cookies'] !== '' ? 'cookies заданы' : 'токен / cookies' ?></small>
        </article>
        <article class="sources-status-card">
            <span class="sources-status-label">Яндекс Музыка</span>
            <strong><?= yandexTokenConfigured() ? 'Подключено' : 'Нет токена' ?></strong>
            <small>direct API</small>
        </article>
    </section>

    <form method="post" action="sources.php" class="sources-form">
        <?= csrfField() ?>

        <section class="sources-card">
            <div class="sources-card-head">
                <div>
                    <span class="sources-kicker">01</span>
                    <h2>Прокси и утилиты</h2>
                </div>
                <span class="sources-chip">xray · yt-dlp · ffmpeg</span>
            </div>

            <div class="sources-field">
                <label for="proxy_url">Прокси Spotify / yt-dlp</label>
                <div class="sources-input-row">
                    <input id="proxy_url" name="proxy_url" type="text"
                           value="<?= e($status['proxy']) ?>"
                           placeholder="socks5h://127.0.0.1:10808">
                    <button class="sources-clear" type="submit" name="clear_key"
                            value="proxy_url"
                            onclick="return confirm('Удалить значение из БД и очистить кэш?');">
                        Очистить
                    </button>
                </div>
                <small>Используется только Spotify и yt-dlp. В cURL передаётся без префикса схемы.</small>
            </div>

            <div class="sources-two-col">
                <div class="sources-field">
                    <label for="ytdlp_path">Путь к yt-dlp.exe</label>
                    <input id="ytdlp_path" name="ytdlp_path" type="text"
                           value="<?= e($status['ytdlp']) ?>">
                    <small><?= is_file($status['ytdlp']) ? 'Бинарник найден.' : 'Файл не найден.' ?></small>
                </div>
                <div class="sources-field">
                    <label for="ffmpeg_path">Путь к ffmpeg.exe</label>
                    <input id="ffmpeg_path" name="ffmpeg_path" type="text"
                           value="<?= e($status['ffmpeg']) ?>">
                    <small><?= is_file($status['ffmpeg']) ? 'Бинарник найден.' : 'Файл не найден.' ?></small>
                </div>
            </div>

            <div class="sources-note">
                <strong>xray:</strong>
                <?= is_file(dirname(__DIR__, 2) . '/bin/xray.exe') ? 'xray.exe найден в bin.' : 'xray.exe не найден.' ?>
            </div>
        </section>

        <section class="sources-card">
            <div class="sources-card-head">
                <div>
                    <span class="sources-kicker">02</span>
                    <h2>Spotify</h2>
                </div>
                <span class="sources-chip">open.spotify.com</span>
            </div>

            <div class="sources-field">
                <label for="spotify_sp_dc">sp_dc cookie</label>
                <div class="sources-input-row">
                    <input id="spotify_sp_dc" name="spotify_sp_dc" type="password"
                           autocomplete="off"
                           placeholder="<?= $status['spotify_cookie'] !== '' ? 'Сохранено: ' . e(maskSecret($status['spotify_cookie'])) : 'Вставьте sp_dc' ?>">
                    <button class="sources-clear" type="submit" name="clear_key"
                            value="spotify_sp_dc"
                            onclick="return confirm('Удалить sp_dc и очистить кэш Spotify?');">
                        Очистить
                    </button>
                </div>
                <small>Access token берётся с открытого embed-эндпоинта; новый sp_dc перезапишет сохранённый.</small>
            </div>

            <div class="sources-note">
                <strong>Кэш токена:</strong>
                <?= $spotifyTokenMinutes !== null ? 'активен ещё ~' . $spotifyTokenMinutes . ' мин.' : 'будет получен при первом запросе.' ?>
            </div>
        </section>

        <section class="sources-card">
            <div class="sources-card-head">
                <div>
                    <span class="sources-kicker">03</span>
                    <h2>VK Музыка</h2>
                </div>
                <span class="sources-chip">direct</span>
            </div>

            <div class="sources-field">
                <label for="vk_token">access_token</label>
                <div class="sources-input-row">
                    <input id="vk_token" name="vk_token" type="password"
                           autocomplete="off"
                           placeholder="<?= $status['vk_token'] !== '' ? 'Сохранено: ' . e(maskSecret($status['vk_token'])) : 'Вставьте access_token' ?>">
                    <button class="sources-clear" type="submit" name="clear_key"
                            value="vk_token"
                            onclick="return confirm('Удалить VK access_token и очистить кэш?');">
                        Очистить
                    </button>
                </div>
            </div>

            <div class="sources-field">
                <label for="vk_cookies">cookies</label>
                <div class="sources-input-row sources-input-row--textarea">
                    <textarea id="vk_cookies" name="vk_cookies" rows="4"
                              placeholder="<?= $status['vk_cookies'] !== '' ? 'Сохранено: ' . e(maskSecret($status['vk_cookies'])) : 'Вставьте cookies для автообновления токена' ?>"></textarea>
                    <button class="sources-clear" type="submit" name="clear_key"
                            value="vk_cookies"
                            onclick="return confirm('Удалить VK cookies и очистить кэш?');">
                        Очистить
                    </button>
                </div>
                <small>Используются для POST-обновления access_token при ошибке 5.</small>
            </div>

            <div class="sources-field">
                <label for="vk_user_agent">User-Agent</label>
                <input id="vk_user_agent" name="vk_user_agent" type="text"
                       value="<?= e($status['vk_agent']) ?>">
            </div>
        </section>

        <section class="sources-card">
            <div class="sources-card-head">
                <div>
                    <span class="sources-kicker">04</span>
                    <h2>Яндекс Музыка</h2>
                </div>
                <span class="sources-chip">direct</span>
            </div>

            <div class="sources-field">
                <label for="yandex_token">OAuth-токен</label>
                <div class="sources-input-row">
                    <input id="yandex_token" name="yandex_token" type="password"
                           autocomplete="off"
                           placeholder="<?= $status['yandex'] !== '' ? 'Сохранено: ' . e(maskSecret($status['yandex'])) : 'Вставьте OAuth-токен' ?>">
                    <button class="sources-clear" type="submit" name="clear_key"
                            value="yandex_token"
                            onclick="return confirm('Удалить Яндекс-токен и очистить кэш?');">
                        Очистить
                    </button>
                </div>
                <small>Используется для поиска, «Моей волны» и стриминга Яндекс Музыки.</small>
            </div>
        </section>

        <div class="sources-actions">
            <button class="btn" type="submit">Сохранить настройки</button>
            <span>Пустые поля не изменяют сохранённые значения.</span>
        </div>
    </form>
</div>

<?php renderAdminFooter(); ?>
