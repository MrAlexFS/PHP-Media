<?php
declare(strict_types=1);

require_once __DIR__ . '/../source_settings.php';

/**
 * VK Музыка — только прямые запросы БЕЗ прокси.
 *
 * Защита личного аккаунта:
 *  - rate-limit 1 запрос / 1.5 сек;
 *  - кэш поиска 30 мин и ссылок 3 часа;
 *  - при error_code 6/9/14 — стоп-флаг на 10 минут без повторов.
 */
class VkMusicService
{
    private string $token;
    private string $cookies;
    private string $userAgent;
    private string $lastError = '';
    private string $apiBase = 'https://web.api.vk.ru/method/';

    public function __construct()
    {
        $this->cookies = (string) (sourceSetting('vk_cookies', '') ?? '');
        $this->userAgent = (string) (sourceSetting(
            'vk_user_agent',
            'KateMobileAndroid/56 lite-460 (Android 11; SDK 30; arm64-v8a; Xiaomi; ru)'
        ) ?? '');

        $configuredToken = (string) (sourceSetting('vk_token', '') ?? '');
        $cachedToken = sourceCacheRead('vk', 'token.json', 43200);

        if (is_array($cachedToken)
            && !empty($cachedToken['access_token'])
            && (int) ($cachedToken['expires_at'] ?? 0) > time()) {
            $this->token = (string) $cachedToken['access_token'];
        } else {
            $this->token = $configuredToken;
        }

        sourceCacheDir('vk');
    }

    public function isConfigured(): bool
    {
        return strlen($this->token) >= 20 || trim($this->cookies) !== '';
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    public function isBlocked(): bool
    {
        $blocked = sourceCacheRead('vk', 'blocked.json', 700);

        return is_array($blocked)
            && (int) ($blocked['until'] ?? 0) > time();
    }

    /**
     * @return array{ok:bool,tracks:array,error:string}
     */
    public function search(string $query, int $limit = 20): array
    {
        $query = trim($query);

        if ($query === '') {
            return ['ok' => true, 'tracks' => [], 'error' => ''];
        }

        if (!$this->isConfigured()) {
            return ['ok' => false, 'tracks' => [], 'error' => 'VK токен не настроен.'];
        }

        if ($this->isBlocked()) {
            return ['ok' => false, 'tracks' => [], 'error' => 'VK временно приостановлен после ограничения API.'];
        }

        $cacheName = 'search-v2-' . sha1(mb_strtolower($query) . '-' . $limit) . '.json';
        $cached = sourceCacheRead('vk', $cacheName, 1800);

        if (is_array($cached)) {
            return $cached;
        }

        $data = $this->call('audio.search', [
            'q' => $query,
            'count' => max(1, min(30, $limit)),
            'sort' => 0,
            'extended' => 1,
        ]);

        if ($data === null) {
            return ['ok' => false, 'tracks' => [], 'error' => $this->lastError];
        }

        $items = $data['response']['items'] ?? [];

        if (!is_array($items)) {
            $items = [];
        }

        $tracks = [];
        $artists = [];
        $albums = [];
        $seenArtists = [];
        $seenAlbums = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $track = $this->normalizeTrack($item);

            if ($track === null) {
                continue;
            }

            $tracks[] = $track;
            $artistName = trim((string) ($track['artist'] ?? ''));

            if ($artistName !== '') {
                $artistKey = mb_strtolower($artistName);

                if (!isset($seenArtists[$artistKey])) {
                    $seenArtists[$artistKey] = true;
                    $artists[] = [
                        'id' => 'vk_artist_' . sha1($artistKey),
                        'uid' => 'vk_artist_' . sha1($artistKey),
                        'source' => 'vk',
                        'sourceLabel' => 'VK Музыка',
                        'type' => 'artist',
                        'name' => $artistName,
                        'title' => $artistName,
                        'cover' => (string) ($track['cover'] ?? ''),
                    ];
                }
            }

            $albumName = trim((string) ($track['album'] ?? ''));

            if ($albumName !== '') {
                $albumKey = mb_strtolower($artistName . '|' . $albumName);

                if (!isset($seenAlbums[$albumKey])) {
                    $seenAlbums[$albumKey] = true;
                    $albums[] = [
                        'id' => 'vk_album_' . sha1($albumKey),
                        'uid' => 'vk_album_' . sha1($albumKey),
                        'source' => 'vk',
                        'sourceLabel' => 'VK Музыка',
                        'type' => 'album',
                        'title' => $albumName,
                        'name' => $albumName,
                        'artist' => $artistName,
                        'cover' => (string) ($track['cover'] ?? ''),
                        'trackCount' => 0,
                    ];
                }
            }
        }

        $payload = [
            'ok' => true,
            'tracks' => $tracks,
            'artists' => $artists,
            'albums' => $albums,
            'playlists' => array_map(static function (array $album): array {
                $album['id'] = str_replace('vk_album_', 'vk_playlist_', (string) $album['id']);
                $album['uid'] = str_replace('vk_album_', 'vk_playlist_', (string) $album['uid']);
                $album['type'] = 'playlist';
                return $album;
            }, $albums),
            'error' => '',
        ];
        sourceCacheWrite('vk', $cacheName, $payload);

        return $payload;
    }

    /**
     * Свежая прямая ссылка для stream_remote (кэш 3 часа).
     */
    public function streamInfo(string $ownerId, string $audioId): ?array
    {
        if (!$this->isConfigured() || $this->isBlocked()) {
            return null;
        }

        if (!preg_match('/^-?\d+$/', $ownerId) || !preg_match('/^\d+$/', $audioId)) {
            return null;
        }

        $key = $ownerId . '_' . $audioId;
        $cacheName = 'audio-' . sha1($key) . '.json';
        $cached = sourceCacheRead('vk', $cacheName, 10800);

        if (is_array($cached) && !empty($cached['url'])) {
            return $cached;
        }

        $data = $this->call('audio.getById', [
            'audios' => $key,
        ]);

        if ($data === null) {
            return null;
        }

        $items = $data['response'] ?? [];

        if (isset($items['items'])) {
            $items = $items['items'];
        }

        if (!is_array($items) || $items === []) {
            return null;
        }

        $item = $items[0];
        $url = (string) ($item['url'] ?? '');

        if ($url === '') {
            return null;
        }

        $result = [
            'url' => $url,
            'owner_id' => (string) ($item['owner_id'] ?? $ownerId),
            'audio_id' => (string) ($item['id'] ?? $audioId),
            'duration' => (int) ($item['duration'] ?? 0),
            'title' => (string) ($item['title'] ?? ''),
            'artist' => (string) ($item['artist'] ?? ''),
        ];

        sourceCacheWrite('vk', $cacheName, $result);

        return $result;
    }

    public function normalizeTrack(array $item): ?array
    {
        $audioId = (string) ($item['id'] ?? '');
        $ownerId = (string) ($item['owner_id'] ?? '');

        if ($audioId === '' || $ownerId === '') {
            return null;
        }

        $title = (string) ($item['title'] ?? 'Без названия');
        $artist = (string) ($item['artist'] ?? 'VK Музыка');
        $duration = (int) ($item['duration'] ?? 0);
        $cover = '';

        if (isset($item['album']['thumb']['photo_600'])) {
            $cover = (string) $item['album']['thumb']['photo_600'];
        } elseif (isset($item['album']['thumb']['photo_300'])) {
            $cover = (string) $item['album']['thumb']['photo_300'];
        }

        return [
            'id' => 'vk_' . $ownerId . '_' . $audioId,
            'uid' => 'vk_' . $ownerId . '_' . $audioId,
            'trackId' => $audioId,
            'ownerId' => $ownerId,
            'source' => 'vk',
            'sourceLabel' => 'VK Музыка',
            'title' => $title,
            'artist' => $artist,
            'author' => $artist,
            'album' => (string) ($item['album']['title'] ?? ''),
            'duration' => $duration,
            'cover' => $cover,
            'coverSmall' => $cover,
            'coverLarge' => $cover,
            'audio' => sourceAudioUrl([
                'source' => 'vk',
                'id' => $audioId,
                'owner_id' => $ownerId,
                'title' => $title,
                'artist' => $artist,
                'duration' => $duration,
            ]),
            'isPodcast' => false,
            'available' => true,
            'explicit' => (int) ($item['content_restricted'] ?? 0) === 1,
        ];
    }

    private function call(string $method, array $params, bool $retriedAfterRefresh = false): ?array
    {
        if (!$this->isConfigured()) {
            $this->lastError = 'VK токен и cookies не настроены.';
            return null;
        }

        if ($this->isBlocked()) {
            $this->lastError = 'VK временно приостановлен после ограничения API.';
            return null;
        }

        // Если прямого токена нет, сначала пробуем веб-токен по cookies.
        if (strlen($this->token) < 20 && !$retriedAfterRefresh) {
            $authUnavailable = sourceCacheRead('vk', 'auth-unavailable.json', 180);

            if (is_array($authUnavailable) && (int) ($authUnavailable['until'] ?? 0) > time()) {
                $this->lastError = (string) ($authUnavailable['error'] ?? 'VK cookies временно не работают.');
                return null;
            }

            $fresh = $this->refreshWebToken();

            if ($fresh === null) {
                return null;
            }
        }

        $this->waitRateLimit();

        $requestParams = array_merge($params, [
            'access_token' => $this->token,
            'v' => '5.291',
            'client_id' => '6287487',
            'vk_platform' => 'web2',
        ]);

        $url = $this->apiBase . rawurlencode($method)
            . '?' . http_build_query($requestParams, '', '&', PHP_QUERY_RFC3986);

        $handle = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 2,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => [
                'User-Agent: ' . $this->userAgent,
                'Accept: application/json',
                'Accept-Charset: utf-8',
                'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
                'Origin: https://vk.ru',
                'Referer: https://vk.ru/',
            ],
        ];

        // VK работает строго без прокси.
        curl_setopt_array($handle, $options);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($body === false || $status >= 400) {
            $raw = is_string($body) ? substr(trim($body), 0, 200) : '';
            $this->lastError = $error !== ''
                ? 'VK: ' . $error
                : 'VK HTTP ' . $status . ($raw !== '' ? ': ' . $raw : '');
            return null;
        }

        $decoded = json_decode((string) $body, true);

        if (!is_array($decoded)) {
            $this->lastError = 'VK вернул некорректный ответ.';
            return null;
        }

        if (isset($decoded['error'])) {
            $code = (int) ($decoded['error']['error_code'] ?? 0);
            $message = (string) ($decoded['error']['error_msg'] ?? 'Ошибка VK API.');

            // access_token истёк: обновляем веб-токен и повторяем один раз.
            if ($code === 5 && !$retriedAfterRefresh) {
                $this->token = '';
                $fresh = $this->refreshWebToken();

                if ($fresh !== null) {
                    return $this->call($method, $params, true);
                }

                if ($this->lastError === '') {
                    $this->lastError = 'VK: не удалось обновить access_token по cookies.';
                }
                return null;
            }

            if (in_array($code, [6, 9, 14], true)) {
                sourceCacheWrite('vk', 'blocked.json', [
                    'until' => time() + 600,
                    'reason' => $code,
                ]);

                $this->lastError = 'VK HTTP ' . $status
                    . ' [code ' . $code . ']: '
                    . substr(trim((string) $body), 0, 200)
                    . ' — модуль приостановлен на 10 минут.';
            } else {
                $raw = substr(trim((string) $body), 0, 200);
                $this->lastError = 'VK HTTP ' . $status
                    . ' [code ' . $code . ']: ' . $raw;
            }

            return null;
        }

        return $decoded;
    }

    /**
     * POST https://vk.ru → data.access_token.
     * Запрос идёт напрямую, без прокси, с Cookie из vk_cookies.
     */
    private function refreshWebToken(): ?string
    {
        if (trim($this->cookies) === '') {
            $this->lastError = 'VK cookies не заданы.';
            return null;
        }

        if ($this->isBlocked()) {
            $this->lastError = 'VK временно приостановлен после ограничения API.';
            return null;
        }

        $this->waitRateLimit();

        $refreshUrl = 'https://login.vk.ru/?act=web_token&version=1&app_id=6287487';
        $handle = curl_init($refreshUrl);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_POST => true,
            CURLOPT_POSTREDIR => CURL_REDIR_POST_ALL,
            CURLOPT_POSTFIELDS => 'version=1&app_id=6287487',
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => [
                'User-Agent: ' . $this->userAgent,
                'Accept: application/json, text/plain, */*',
                'Content-Type: application/x-www-form-urlencoded',
                'Origin: https://vk.ru',
                'Referer: https://vk.ru/',
                'X-Requested-With: XMLHttpRequest',
                'Cookie: ' . $this->cookies,
            ],
        ];

        // Строго без прокси.
        curl_setopt_array($handle, $options);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($body === false || $status >= 400) {
            $raw = is_string($body) ? substr(trim($body), 0, 200) : '';
            $this->lastError = $error !== ''
                ? 'VK token: ' . $error
                : 'VK token HTTP ' . $status . ($raw !== '' ? ': ' . $raw : '');
            return null;
        }

        $decoded = json_decode((string) $body, true);

        if (!is_array($decoded)) {
            $this->lastError = 'VK token: некорректный JSON. '
                . substr(trim((string) $body), 0, 200);
            return null;
        }

        $token = (string) (
            $decoded['data']['access_token']
            ?? $decoded['access_token']
            ?? ''
        );

        if ($token === '') {
            $this->lastError = 'VK token: access_token отсутствует в ответе. '
                . substr(trim((string) $body), 0, 200);
            return null;
        }

        $this->token = $token;

        sourceCacheWrite('vk', 'token.json', [
            'access_token' => $token,
            'obtained_at' => time(),
            'expires_at' => time() + 86400,
        ]);

        return $token;
    }

    private function waitRateLimit(): void
    {
        $file = sourceCacheDir('vk') . DIRECTORY_SEPARATOR . 'rate.lock';
        $handle = @fopen($file, 'c+');

        if ($handle === false) {
            return;
        }

        if (flock($handle, LOCK_EX)) {
            $last = (float) trim((string) stream_get_contents($handle));
            $now = microtime(true);
            $wait = 1.5 - ($now - $last);

            if ($wait > 0) {
                usleep((int) round($wait * 1000000));
            }

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) microtime(true));
            fflush($handle);
            flock($handle, LOCK_UN);
        }

        fclose($handle);
    }
}
