<?php
declare(strict_types=1);

/**
 * Обложки материалов: локальное хранилище + подтягивание из Яндекс.Музыки.
 *
 * Если у трека или подкаста нет собственной обложки, сервис ищет
 * подходящее изображение через Яндекс.Музыку, скачивает его в закрытое
 * хранилище (storage/covers) и запоминает путь в БД. Неудачные попытки
 * кэшируются, чтобы не дёргать API на каждый запрос.
 */

$autoload = dirname(__DIR__) . '/vendor/autoload.php';

if (is_file($autoload)) {
    require_once $autoload;
}

use LuckyWins\YandexMusic\Client as YandexClient;
use LuckyWins\YandexMusic\Model\Search\SearchType;

/**
 * Клиент Яндекс.Музыки (или null, если токен не задан).
 */
function yandexMusicClient(): ?YandexClient
{
    static $client = null;
    static $tried = false;

    if ($tried) {
        return $client;
    }

    $tried = true;

    if (!class_exists(YandexClient::class)) {
        return null;
    }

    try {
        $config = appConfig();
        $token = (string) ($config['yandex_token'] ?? '');

        if (strlen($token) < 20) {
            return null;
        }

        $client = (new YandexClient($token))->init();
    } catch (Throwable $e) {
        error_log('Yandex client error: ' . $e->getMessage());
        $client = null;
    }

    return $client;
}

/**
 * Приводит coverUri из API к абсолютному URL нужного размера.
 */
function normalizeYandexCover(?string $uri, string $size = '400x400'): ?string
{
    $uri = trim((string) $uri);

    if ($uri === '') {
        return null;
    }

    if (str_starts_with($uri, 'http://') || str_starts_with($uri, 'https://')) {
        return str_replace('%%', $size, $uri);
    }

    return 'https://' . str_replace('%%', $size, ltrim($uri, '/'));
}

/**
 * Ищет обложку в Яндекс.Музыке.
 *
 * $kind: 'track' — песня/выпуск, 'podcast' — подкаст/альбом.
 *
 * @return array{url:string,title:string,source:string}|null
 */
function searchYandexCover(string $query, string $kind = 'track'): ?array
{
    static $memo = [];

    $query = clip($query, 120);

    if (mb_strlen($query, 'UTF-8') < 2) {
        return null;
    }

    $cacheKey = $kind . '|' . $query;

    if (array_key_exists($cacheKey, $memo)) {
        return $memo[$cacheKey];
    }

    $client = yandexMusicClient();

    if ($client === null) {
        return $memo[$cacheKey] = null;
    }

    $types = $kind === 'podcast'
        ? [SearchType::Podcast, SearchType::Album]
        : [SearchType::Track, SearchType::PodcastEpisode];

    foreach ($types as $type) {
        try {
            $result = $client->search($query, false, $type, 0);

            if ($result === null) {
                continue;
            }

            $items = null;

            if ($type === SearchType::Track && $result->tracks !== null) {
                $items = $result->tracks->results;
            } elseif ($type === SearchType::PodcastEpisode && $result->podcastEpisodes !== null) {
                $items = $result->podcastEpisodes->results;
            } elseif ($type === SearchType::Podcast && $result->podcasts !== null) {
                $items = $result->podcasts->results;
            } elseif ($type === SearchType::Album && $result->albums !== null) {
                $items = $result->albums->results;
            }

            foreach ((array) $items as $item) {
                $url = normalizeYandexCover($item->coverUri ?? null);

                if ($url !== null) {
                    return $memo[$cacheKey] = [
                        'url' => $url,
                        'title' => (string) ($item->title ?? $query),
                        'source' => $type->value,
                    ];
                }
            }
        } catch (Throwable $e) {
            error_log('Yandex cover search failed: ' . $e->getMessage());
        }
    }

    return $memo[$cacheKey] = null;
}

/**
 * Скачивает изображение и сохраняет его в закрытом хранилище обложек.
 *
 * @return array{relative:string,absolute:string,mime:string}|null
 */
function downloadRemoteCover(string $url): ?array
{
    if (!preg_match('~^https?://~i', $url)) {
        return null;
    }

    $maxBytes = 6 * 1024 * 1024;

    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
        CURLOPT_REFERER => 'https://music.yandex.ru/',
        CURLOPT_HTTPHEADER => ['Accept: image/*'],
    ]);

    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);

    if ($status !== 200 || !is_string($body) || $body === '' || strlen($body) > $maxBytes) {
        return null;
    }

    $info = @getimagesizefromstring($body);

    if ($info === false) {
        return null;
    }

    $extension = match ($info['mime'] ?? '') {
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        default => null,
    };

    if ($extension === null || $info[0] < 32 || $info[1] < 32) {
        return null;
    }

    if (!is_dir(COVER_STORAGE_DIR) && !mkdir(COVER_STORAGE_DIR, 0750, true) && !is_dir(COVER_STORAGE_DIR)) {
        return null;
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $extension;
    $absolute = COVER_STORAGE_DIR . DIRECTORY_SEPARATOR . $filename;

    if (file_put_contents($absolute, $body) === false) {
        return null;
    }

    @chmod($absolute, 0640);

    return [
        'relative' => 'covers/' . $filename,
        'absolute' => $absolute,
        'mime' => (string) $info['mime'],
    ];
}

/**
 * Преобразует относительный путь обложки в проверенный абсолютный.
 */
function resolveStoredCoverPath(string $relativePath): ?string
{
    if (!preg_match(
        '~\Acovers/([a-f0-9]{32}\.(?:jpg|jpeg|png|webp))\z~',
        $relativePath,
        $matches
    )) {
        return null;
    }

    $base = realpath(COVER_STORAGE_DIR);

    if ($base === false) {
        return null;
    }

    $absolute = realpath($base . DIRECTORY_SEPARATOR . $matches[1]);

    if (
        $absolute === false
        || !str_starts_with($absolute, $base . DIRECTORY_SEPARATOR)
        || !is_file($absolute)
        || !is_readable($absolute)
    ) {
        return null;
    }

    return $absolute;
}

function coverCacheDirectory(): string
{
    $dir = STORAGE_ROOT . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'covers';

    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }

    return $dir;
}

/**
 * Ищет обложку для записи и сохраняет результат в БД и файловый кэш.
 *
 * $kind: 'track' | 'podcast'.
 *
 * @return array{absolute:string,mime:string,relative:string}|null
 */
function resolveCover(PDO $pdo, string $kind, int $id, bool $force = false): ?array
{
    $table = $kind === 'podcast' ? 'podcasts' : 'tracks';

    if (!in_array($kind, ['track', 'podcast'], true) || $id < 1) {
        return null;
    }

    $stmt = $pdo->prepare(
        "SELECT id, title, cover_path FROM {$table} WHERE id = :id LIMIT 1"
    );
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();

    if ($row === false) {
        return null;
    }

    if (!$force && !empty($row['cover_path'])) {
        $absolute = resolveStoredCoverPath((string) $row['cover_path']);

        if ($absolute !== null) {
            return [
                'absolute' => $absolute,
                'relative' => (string) $row['cover_path'],
                'mime' => coverMimeByPath($absolute),
            ];
        }
    }

    $cacheDir = coverCacheDirectory();
    $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . $kind . '-' . $id . '.json';
    $lockFile = $cacheDir . DIRECTORY_SEPARATOR . $kind . '-' . $id . '.lock';

    $lock = @fopen($lockFile, 'c');

    if ($lock === false) {
        return null;
    }

    // Не блокируем страницу: если обложку уже качает другой запрос,
    // отдаём заглушку.
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);

        return null;
    }

    try {
        if (!$force && is_file($cacheFile)) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);

            if (is_array($cached)) {
                $age = time() - (int) ($cached['ts'] ?? 0);

                if (!empty($cached['miss']) && $age < 86400) {
                    return null;
                }

                if (!empty($cached['path']) && $age < 2592000) {
                    $absolute = resolveStoredCoverPath((string) $cached['path']);

                    if ($absolute !== null) {
                        // Восстанавливаем путь в БД, если он был сброшен.
                        if (empty($row['cover_path'])) {
                            $restore = $pdo->prepare(
                                "UPDATE {$table} SET cover_path = :cover WHERE id = :id"
                            );
                            $restore->execute([
                                'cover' => (string) $cached['path'],
                                'id' => $id,
                            ]);
                        }

                        return [
                            'absolute' => $absolute,
                            'relative' => (string) $cached['path'],
                            'mime' => coverMimeByPath($absolute),
                        ];
                    }
                }
            }
        }

        // Для выпуска подкаста сначала пробуем обложку самого подкаста.
        $queries = [];

        if ($kind === 'track') {
            $podcastStmt = $pdo->prepare(
                'SELECT p.title
                 FROM tracks t
                 JOIN podcasts p ON p.id = t.podcast_id
                 WHERE t.id = :id
                 LIMIT 1'
            );
            $podcastStmt->execute(['id' => $id]);
            $podcastTitle = $podcastStmt->fetchColumn();

            if (is_string($podcastTitle) && $podcastTitle !== '') {
                $queries[] = [$podcastTitle, 'podcast'];
            }

            $queries[] = [(string) $row['title'], 'track'];
        } else {
            $queries[] = [(string) $row['title'], 'podcast'];
        }

        $found = null;

        foreach ($queries as [$query, $type]) {
            $found = searchYandexCover($query, $type);

            if ($found !== null) {
                break;
            }
        }

        if ($found === null) {
            file_put_contents($cacheFile, json_encode(
                ['miss' => true, 'ts' => time()],
                JSON_UNESCAPED_UNICODE
            ));

            return null;
        }

        $stored = downloadRemoteCover($found['url']);

        if ($stored === null) {
            file_put_contents($cacheFile, json_encode(
                ['miss' => true, 'ts' => time()],
                JSON_UNESCAPED_UNICODE
            ));

            return null;
        }

        $update = $pdo->prepare(
            "UPDATE {$table} SET cover_path = :cover WHERE id = :id"
        );
        $update->execute([
            'cover' => $stored['relative'],
            'id' => $id,
        ]);

        // Удаляем прежний файл обложки, чтобы не копить мусор.
        $oldCover = (string) ($row['cover_path'] ?? '');

        if ($oldCover !== '' && $oldCover !== $stored['relative']) {
            $oldAbsolute = resolveStoredCoverPath($oldCover);

            if ($oldAbsolute !== null) {
                @unlink($oldAbsolute);
            }
        }

        file_put_contents($cacheFile, json_encode([
            'path' => $stored['relative'],
            'query' => $found['title'],
            'source' => $found['source'],
            'ts' => time(),
        ], JSON_UNESCAPED_UNICODE));

        return [
            'absolute' => $stored['absolute'],
            'relative' => $stored['relative'],
            'mime' => $stored['mime'],
        ];
    } catch (Throwable $e) {
        error_log('Cover resolve error: ' . $e->getMessage());

        return null;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function coverMimeByPath(string $path): string
{
    return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
        'png' => 'image/png',
        'webp' => 'image/webp',
        default => 'image/jpeg',
    };
}

/**
 * Брендированная SVG-заглушка, если обложку найти не удалось.
 */
function placeholderCoverSvg(string $title, int $seed = 0): string
{
    $letter = mb_strtoupper(mb_substr(trim($title), 0, 1, 'UTF-8'), 'UTF-8');

    if ($letter === '') {
        $letter = '♪';
    }

    $palette = [
        ['#0f5132', '#071e15'],
        ['#134e3a', '#04120c'],
        ['#0b3d2e', '#061a12'],
        ['#12503c', '#05170f'],
    ];

    [$from, $to] = $palette[$seed % count($palette)];

    $safeLetter = htmlspecialchars($letter, ENT_QUOTES | ENT_XML1, 'UTF-8');

    return '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="400" '
        . 'viewBox="0 0 400 400">'
        . '<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1">'
        . '<stop offset="0" stop-color="' . $from . '"/>'
        . '<stop offset="1" stop-color="' . $to . '"/>'
        . '</linearGradient></defs>'
        . '<rect width="400" height="400" fill="url(#g)"/>'
        . '<circle cx="200" cy="200" r="96" fill="none" '
        . 'stroke="#6ee7a0" stroke-opacity="0.45" stroke-width="8"/>'
        . '<circle cx="200" cy="200" r="16" fill="#6ee7a0"/>'
        . '<text x="200" y="232" font-family="Arial, sans-serif" font-size="120" '
        . 'font-weight="bold" fill="#6ee7a0" fill-opacity="0.85" '
        . 'text-anchor="middle">' . $safeLetter . '</text>'
        . '</svg>';
}
