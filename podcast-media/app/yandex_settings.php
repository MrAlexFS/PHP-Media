<?php
declare(strict_types=1);

/**
 * Настройки интеграции с Яндекс.Музыкой.
 *
 * Токен хранится в таблице app_settings (его можно обновить через
 * админку), а если записи нет — берётся из app/config.local.php.
 * Наружу токен никогда не отдаётся: только маска.
 */

require_once __DIR__ . '/helpers.php';

/**
 * Читает значение настройки из БД.
 */
function appSetting(string $key, ?string $default = null): ?string
{
    static $cache = [];

    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    try {
        if (!function_exists('appDb')) {
            return $cache[$key] = $default;
        }

        $pdo = appDb();
        $stmt = $pdo->prepare(
            'SELECT setting_value FROM app_settings WHERE setting_key = :key LIMIT 1'
        );
        $stmt->execute(['key' => $key]);
        $value = $stmt->fetchColumn();

        return $cache[$key] = $value === false ? $default : (string) $value;
    } catch (Throwable $e) {
        // Таблицы ещё нет или БД недоступна — используем значение по умолчанию.
        return $cache[$key] = $default;
    }
}

/**
 * Сохраняет значение настройки (INSERT ... ON DUPLICATE KEY UPDATE).
 */
function saveAppSetting(string $key, string $value): void
{
    $pdo = appDb();

    $stmt = $pdo->prepare(
        'INSERT INTO app_settings (setting_key, setting_value)
         VALUES (:key, :value)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );

    $stmt->execute(['key' => $key, 'value' => $value]);
}

function deleteAppSetting(string $key): void
{
    $pdo = appDb();
    $stmt = $pdo->prepare('DELETE FROM app_settings WHERE setting_key = :key');
    $stmt->execute(['key' => $key]);
}

/**
 * Действующий OAuth-токен Яндекс.Музыки.
 */
function yandexToken(): string
{
    static $token = null;

    if (is_string($token)) {
        return $token;
    }

    $fromDb = appSetting('yandex_token');

    if (is_string($fromDb) && trim($fromDb) !== '') {
        return $token = trim($fromDb);
    }

    $config = appConfig();

    return $token = trim((string) ($config['yandex_token'] ?? ''));
}

function yandexTokenConfigured(): bool
{
    return strlen(yandexToken()) >= 20;
}

/**
 * Маска токена для вывода в интерфейсе.
 */
function maskSecret(string $secret): string
{
    $length = strlen($secret);

    if ($length <= 8) {
        return $length === 0 ? '' : str_repeat('•', $length);
    }

    return substr($secret, 0, 4)
        . str_repeat('•', max(4, $length - 8))
        . substr($secret, -4);
}
