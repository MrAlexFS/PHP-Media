<?php
declare(strict_types=1);

/**
 * Наполнение медиатеки демо-данными.
 *
 * Запуск из консоли:
 *   php tools/seed_demo.php
 *
 * Скрипт:
 *   • создаёт каталоги закрытого хранилища;
 *   • генерирует три коротких WAV-файла (вне public_html);
 *   • создаёт пользователей listener/editor/admin;
 *   • добавляет категории, подкаст, треки, теги, плейлист;
 *   • генерирует демонстрационную статистику прослушиваний.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

$pdo = appDb();

/**
 * Создаёт WAV-файл с простым аккордом.
 */
function makeDemoWav(string $path, float $baseFreq, int $seconds, int $sampleRate = 8000): void
{
    $frames = $sampleRate * $seconds;
    $notes = [$baseFreq, $baseFreq * 1.25, $baseFreq * 1.5, $baseFreq * 2];
    $framesPerNote = (int) ($sampleRate * 0.75);
    $dataSize = $frames * 2;

    $header = pack(
        'a4Va4a4VvvVVvva4V',
        'RIFF',
        36 + $dataSize,
        'WAVE',
        'fmt ',
        16,
        1,
        1,
        $sampleRate,
        $sampleRate * 2,
        2,
        16,
        'data',
        $dataSize
    );

    $buffer = '';

    for ($i = 0; $i < $frames; $i++) {
        $noteIndex = (int) ($i / $framesPerNote) % count($notes);
        $freq = $notes[$noteIndex];
        $position = ($i % $framesPerNote) / $framesPerNote;
        $envelope = sin(M_PI * $position);
        $sample = (int) (9000 * $envelope * sin(2 * M_PI * $freq * $i / $sampleRate));
        $buffer .= pack('v', $sample & 0xFFFF);
    }

    if (file_put_contents($path, $header . $buffer) === false) {
        throw new RuntimeException('Не удалось записать ' . $path);
    }
}

/**
 * Создаёт пользователя, если его ещё нет.
 */
function ensureUser(PDO $pdo, array $data): int
{
    $stmt = $pdo->prepare('SELECT id FROM users WHERE username = :username LIMIT 1');
    $stmt->execute(['username' => $data['username']]);
    $existing = $stmt->fetchColumn();

    if ($existing !== false) {
        $update = $pdo->prepare(
            'UPDATE users
             SET email = :email, phone = :phone, password_hash = :hash,
                 role = :role, is_verified = 1, is_active = 1
             WHERE id = :id'
        );

        $update->execute([
            'email' => $data['email'],
            'phone' => $data['phone'],
            'hash' => password_hash($data['password'], PASSWORD_BCRYPT, ['cost' => 12]),
            'role' => $data['role'],
            'id' => (int) $existing,
        ]);

        return (int) $existing;
    }

    $insert = $pdo->prepare(
        'INSERT INTO users
             (username, email, phone, password_hash, display_name, role, is_verified, is_active)
         VALUES
             (:username, :email, :phone, :hash, :display_name, :role, 1, 1)'
    );

    $insert->execute([
        'username' => $data['username'],
        'email' => $data['email'],
        'phone' => $data['phone'],
        'hash' => password_hash($data['password'], PASSWORD_BCRYPT, ['cost' => 12]),
        'display_name' => $data['display_name'],
        'role' => $data['role'],
    ]);

    return (int) $pdo->lastInsertId();
}

function ensureCategory(PDO $pdo, string $name, string $slug): int
{
    $stmt = $pdo->prepare('SELECT id FROM categories WHERE slug = :slug LIMIT 1');
    $stmt->execute(['slug' => $slug]);
    $id = $stmt->fetchColumn();

    if ($id !== false) {
        return (int) $id;
    }

    $insert = $pdo->prepare(
        'INSERT INTO categories (name, slug) VALUES (:name, :slug)'
    );
    $insert->execute(['name' => $name, 'slug' => $slug]);

    return (int) $pdo->lastInsertId();
}

function ensureTag(PDO $pdo, string $name): int
{
    $name = mb_strtolower(trim($name), 'UTF-8');

    $insert = $pdo->prepare(
        'INSERT INTO tags (tag_name) VALUES (:name)
         ON DUPLICATE KEY UPDATE tag_name = VALUES(tag_name)'
    );
    $insert->execute(['name' => $name]);

    $stmt = $pdo->prepare('SELECT id FROM tags WHERE tag_name = :name LIMIT 1');
    $stmt->execute(['name' => $name]);

    return (int) $stmt->fetchColumn();
}

// ==================== Хранилище ====================

foreach ([AUDIO_STORAGE_DIR, COVER_STORAGE_DIR] as $dir) {
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        exit('Не удалось создать каталог: ' . $dir . PHP_EOL);
    }
}

// ==================== Пользователи ====================

$password = 'Mediateka#2024';

$accounts = [
    'listener' => [
        'username' => 'listener',
        'email' => 'listener@mediateka.local',
        'phone' => '+7 900 000-00-01',
        'display_name' => 'Анна Слушатель',
        'role' => 'listener',
        'password' => $password,
    ],
    'editor' => [
        'username' => 'editor',
        'email' => 'editor@mediateka.local',
        'phone' => '+7 900 000-00-02',
        'display_name' => 'Илья Редактор',
        'role' => 'editor',
        'password' => $password,
    ],
    'admin' => [
        'username' => 'admin',
        'email' => 'admin@mediateka.local',
        'phone' => '+7 900 000-00-03',
        'display_name' => 'Мария Админ',
        'role' => 'admin',
        'password' => $password,
    ],
];

$userIds = [];

foreach ($accounts as $key => $account) {
    $userIds[$key] = ensureUser($pdo, $account);
}

// ==================== Категории и подкаст ====================

$categories = [
    'Подкасты' => ensureCategory($pdo, 'Подкасты', 'podcasts'),
    'Музыка' => ensureCategory($pdo, 'Музыка', 'music'),
    'Обучение' => ensureCategory($pdo, 'Обучение', 'education'),
    'Новости' => ensureCategory($pdo, 'Новости', 'news'),
];

$podcastStmt = $pdo->prepare(
    'SELECT id FROM podcasts WHERE title = :title LIMIT 1'
);
$podcastStmt->execute(['title' => 'Тихий эфир']);
$podcastId = $podcastStmt->fetchColumn();

if ($podcastId === false) {
    $insert = $pdo->prepare(
        'INSERT INTO podcasts (title, description, category_id, created_by, status)
         VALUES (:title, :description, :category_id, :created_by, \'published\')'
    );
    $insert->execute([
        'title' => 'Тихий эфир',
        'description' => 'Демонстрационный подкаст о звуке, внимании и медиа.',
        'category_id' => $categories['Подкасты'],
        'created_by' => $userIds['editor'],
    ]);
    $podcastId = (int) $pdo->lastInsertId();
}

$podcastId = (int) $podcastId;
echo 'Пользователи: listener, editor, admin (пароль ' . $password . ')' . PHP_EOL;

// ==================== Треки ====================

$demoTracks = [
    [
        'title' => 'Выпуск 1. Как звучит утро',
        'description' => 'Короткий демонстрационный выпуск о звуковом ландшафте города.',
        'freq' => 220.0,
        'seconds' => 24,
        'category' => 'Подкасты',
        'tags' => ['подкаст', 'утро', 'звук'],
        'podcast' => $podcastId,
        'episode' => 1,
    ],
    [
        'title' => 'Летний джаз — демо',
        'description' => 'Музыкальный демо-трек для проверки плеера и статистики.',
        'freq' => 261.63,
        'seconds' => 20,
        'category' => 'Музыка',
        'tags' => ['музыка', 'джаз', 'демо'],
        'podcast' => null,
        'episode' => null,
    ],
    [
        'title' => 'Лекция: как слушать подкасты',
        'description' => 'Учебный материал о привычке слушать и запоминать.',
        'freq' => 329.63,
        'seconds' => 18,
        'category' => 'Обучение',
        'tags' => ['обучение', 'лекция', 'подкаст'],
        'podcast' => null,
        'episode' => null,
    ],
    [
        'title' => 'Ночной джаз',
        'description' => 'Спокойный вечерний трек: саксофон, рояль, тишина.',
        'freq' => 174.61,
        'seconds' => 22,
        'category' => 'Музыка',
        'tags' => ['музыка', 'джаз', 'вечер'],
        'podcast' => null,
        'episode' => null,
    ],
    [
        'title' => 'Утренний кофе',
        'description' => 'Лёгкий акустический трек для начала дня.',
        'freq' => 293.66,
        'seconds' => 21,
        'category' => 'Музыка',
        'tags' => ['музыка', 'утро', 'акустика'],
        'podcast' => null,
        'episode' => null,
    ],
    [
        'title' => 'Электронный импульс',
        'description' => 'Ритмичный синтезаторный трек для работы.',
        'freq' => 130.81,
        'seconds' => 23,
        'category' => 'Музыка',
        'tags' => ['музыка', 'электроника', 'работа'],
        'podcast' => null,
        'episode' => null,
    ],
    [
        'title' => 'Выпуск 2. Тишина как инструмент',
        'description' => 'Второй выпуск подкаста «Тихий эфир» о паузах в звуке.',
        'freq' => 196.0,
        'seconds' => 25,
        'category' => 'Подкасты',
        'tags' => ['подкаст', 'звук', 'интервью'],
        'podcast' => $podcastId,
        'episode' => 2,
    ],
    [
        'title' => 'Новости звука: неделя',
        'description' => 'Короткий дайджест новостей аудиоиндустрии.',
        'freq' => 246.94,
        'seconds' => 17,
        'category' => 'Новости',
        'tags' => ['новости', 'аудио', 'дайджест'],
        'podcast' => null,
        'episode' => null,
    ],
    [
        'title' => 'Медитация на 3 минуты',
        'description' => 'Дыхательная практика под мягкий тон.',
        'freq' => 110.0,
        'seconds' => 26,
        'category' => 'Обучение',
        'tags' => ['медитация', 'спокойствие', 'практика'],
        'podcast' => null,
        'episode' => null,
    ],
    [
        'title' => 'Городской фолк',
        'description' => 'Смесь акустической гитары и городского шума.',
        'freq' => 146.83,
        'seconds' => 24,
        'category' => 'Музыка',
        'tags' => ['музыка', 'фолк', 'гитара'],
        'podcast' => null,
        'episode' => null,
    ],
];

$trackIds = [];

foreach ($demoTracks as $index => $track) {
    $stmt = $pdo->prepare('SELECT id FROM tracks WHERE title = :title LIMIT 1');
    $stmt->execute(['title' => $track['title']]);
    $existingId = $stmt->fetchColumn();

    if ($existingId !== false) {
        $trackIds[] = (int) $existingId;
        continue;
    }

    $filename = bin2hex(random_bytes(16)) . '.wav';
    $absolute = AUDIO_STORAGE_DIR . DIRECTORY_SEPARATOR . $filename;

    makeDemoWav($absolute, (float) $track['freq'], (int) $track['seconds']);
    @chmod($absolute, 0640);

    $insert = $pdo->prepare(
        'INSERT INTO tracks (
             podcast_id, episode_number, title, description,
             file_path, mime_type, file_size_bytes, duration_seconds,
             category_id, uploader_id, status
         ) VALUES (
             :podcast_id, :episode_number, :title, :description,
             :file_path, :mime_type, :file_size_bytes, :duration_seconds,
             :category_id, :uploader_id, \'published\'
         )'
    );

    $insert->execute([
        'podcast_id' => $track['podcast'],
        'episode_number' => $track['episode'],
        'title' => $track['title'],
        'description' => $track['description'],
        'file_path' => 'audio/' . $filename,
        'mime_type' => 'audio/wav',
        'file_size_bytes' => filesize($absolute),
        'duration_seconds' => $track['seconds'],
        'category_id' => $categories[$track['category']],
        'uploader_id' => $userIds['editor'],
    ]);

    $trackId = (int) $pdo->lastInsertId();
    $trackIds[] = $trackId;

    $link = $pdo->prepare(
        'INSERT IGNORE INTO track_tags (track_id, tag_id) VALUES (:track_id, :tag_id)'
    );

    foreach ($track['tags'] as $tagName) {
        $link->execute([
            'track_id' => $trackId,
            'tag_id' => ensureTag($pdo, $tagName),
        ]);
    }

    echo 'Добавлен трек #' . $trackId . ': ' . $track['title'] . PHP_EOL;
}

// ==================== Плейлист слушателя ====================

$stmt = $pdo->prepare(
    'SELECT id FROM playlists WHERE user_id = :user_id AND name = :name LIMIT 1'
);
$stmt->execute([
    'user_id' => $userIds['listener'],
    'name' => 'Моё на утро',
]);
$playlistId = $stmt->fetchColumn();

if ($playlistId === false) {
    $insert = $pdo->prepare(
        'INSERT INTO playlists (user_id, name, description, is_public)
         VALUES (:user_id, :name, :description, 1)'
    );
    $insert->execute([
        'user_id' => $userIds['listener'],
        'name' => 'Моё на утро',
        'description' => 'Демонстрационный публичный плейлист.',
    ]);
    $playlistId = (int) $pdo->lastInsertId();

    $link = $pdo->prepare(
        'INSERT IGNORE INTO playlist_tracks (playlist_id, track_id, sort_order)
         VALUES (:playlist_id, :track_id, :sort_order)'
    );

    foreach ($trackIds as $position => $trackId) {
        $link->execute([
            'playlist_id' => $playlistId,
            'track_id' => $trackId,
            'sort_order' => $position + 1,
        ]);
    }
}

// ==================== Демонстрационная статистика ====================

$countStmt = $pdo->query('SELECT COUNT(*) FROM statistics');

if ((int) $countStmt->fetchColumn() === 0) {
    $insert = $pdo->prepare(
        'INSERT INTO statistics (track_id, user_id, listened_at, listened_seconds, completed)
         VALUES (:track_id, :user_id, :listened_at, :seconds, :completed)'
    );

    $listenUsers = [$userIds['listener'], $userIds['editor'], $userIds['admin']];

    foreach ($trackIds as $trackId) {
        for ($i = 0; $i < 14; $i++) {
            $daysAgo = random_int(0, 13);
            $seconds = random_int(5, 20);
            $completed = random_int(0, 1);

            $insert->execute([
                'track_id' => $trackId,
                'user_id' => $listenUsers[array_rand($listenUsers)],
                'listened_at' => date(
                    'Y-m-d H:i:s',
                    strtotime('-' . $daysAgo . ' days ' . random_int(0, 23) . ' hours')
                ),
                'seconds' => $seconds,
                'completed' => $completed,
            ]);
        }
    }

    echo 'Сгенерирована демонстрационная статистика.' . PHP_EOL;
}

echo PHP_EOL . 'Готово. Вход: listener / editor / admin, пароль ' . $password . PHP_EOL;
