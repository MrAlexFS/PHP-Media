<?php
declare(strict_types=1);

/**
 * Настройки внешних музыкальных источников.
 *
 * Значения могут храниться в app_settings (`source_*`), затем в
 * config.local.php и только потом используется fallback.
 * Секреты никогда не отдаются клиенту — только маска в админке.
 */

require_once __DIR__ . '/yandex_settings.php';

function sourceSetting(string $key, ?string $default = null): ?string
{
    static $cache = [];

    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    $fromDb = appSetting('source_' . $key);

    if (is_string($fromDb) && trim($fromDb) !== '') {
        return $cache[$key] = trim($fromDb);
    }

    $config = appConfig();

    return $cache[$key] = isset($config[$key])
        ? trim((string) $config[$key])
        : $default;
}

function sourceCacheDir(string $source): string{
    $source = preg_replace('/[^a-z0-9_-]/i', '', $source) ?: 'common';
    $root = defined('STORAGE_ROOT')
        ? STORAGE_ROOT
        : dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';
    $dir = $root . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . $source;

    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    return $dir;
}

function sourceCacheRead(string $source, string $name, int $ttl): mixed
{
    $file = sourceCacheDir($source) . DIRECTORY_SEPARATOR . basename($name);

    if (!is_file($file) || (time() - filemtime($file)) > $ttl) {
        return null;
    }

    $raw = file_get_contents($file);

    if (!is_string($raw) || $raw === '') {
        return null;
    }

    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : null;
}

function sourceCacheWrite(string $source, string $name, array $data): void
{
    $file = sourceCacheDir($source) . DIRECTORY_SEPARATOR . basename($name);
    $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if (is_string($encoded)) {
        @file_put_contents($file, $encoded, LOCK_EX);
    }
}

function sourceAudioUrl(array $params): string
{
    return 'stream_remote.php?' . http_build_query($params);
}
