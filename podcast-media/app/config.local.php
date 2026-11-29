<?php
declare(strict_types=1);

return [
    'db' => [
        'dsn' => 'mysql:host=127.0.0.1;dbname=podcast_media;charset=utf8mb4',
        'username' => 'podcast_app',
        'password' => '',
    ],

    'storage_root' => dirname(__DIR__) . '/storage',

    // OAuth-токен Яндекс.Музыки. Можно переопределить в админке
    // (Студия → Яндекс.Музыка), значение из БД имеет приоритет.
    'yandex_token' => '',
];
