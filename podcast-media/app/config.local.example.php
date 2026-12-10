<?php
declare(strict_types=1);

/**
 * Пример локальной конфигурации.
 * Скопируйте файл в config.local.php и заполните значения.
 * config.local.php не должен попадать в Git.
 */
return [
    'db' => [
        'dsn' => getenv('DB_DSN') ?: 'mysql:host=127.0.0.1;dbname=podcast_media;charset=utf8mb4',
        'username' => getenv('DB_USER') ?: 'root',
        'password' => getenv('DB_PASSWORD') ?: '',
    ],

    'storage_root' => dirname(__DIR__) . '/storage',

    // Внешние источники не обязательны для запуска интерфейса.
    'yandex_token' => getenv('YANDEX_TOKEN') ?: '',
    'spotify_sp_dc' => getenv('SPOTIFY_SP_DC') ?: '',
    'vk_token' => getenv('VK_TOKEN') ?: '',
    'vk_user_agent' => getenv('VK_USER_AGENT') ?: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36',
    'vk_cookies' => getenv('VK_COOKIES') ?: '',

    // Необязательный SOCKS/HTTP-прокси для внешних сервисов.
    'proxy_url' => getenv('PROXY_URL') ?: '',

    'ytdlp_path' => dirname(__DIR__) . '/bin/yt-dlp.exe',
    'ffmpeg_path' => dirname(__DIR__) . '/bin/ffmpeg.exe',
];
