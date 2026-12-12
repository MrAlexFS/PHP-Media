<?php
declare(strict_types=1);

require_once __DIR__ . '/../source_settings.php';

/**
 * Spotify Web API через прокси.
 *
 * ВАЖНО: каждый сетевой запрос Spotify идёт только через source proxy.
 * Это не влияет на Яндекс и VK — у них отдельные клиенты без прокси.
 */
class SpotifyService
{
    private string $proxy;
    private string $spDc;
    private string $userAgent;
    private string $lastError = '';
    private ?string $token = null;
    private int $tokenExpiresAt = 0;

    public function __construct()
    {
        $proxy = (string) (sourceSetting('proxy_url', 'socks5h://127.0.0.1:10808') ?? '');
        $proxy = trim($proxy);
        $proxy = preg_replace('#^socks5h?://#i', '', $proxy);
        $proxy = trim((string) $proxy);

        // Прокси без авторизации: убираем возможный user:pass@ и лишние @.
        if (str_contains($proxy, '@')) {
            $parts = explode('@', $proxy);
            $proxy = (string) end($parts);
        }

        $proxy = trim($proxy, "@ \t\n\r\0\x0B");
        $proxy = preg_replace('/\s+/', '', $proxy);
        $this->proxy = trim((string) $proxy);
        $this->spDc = (string) (sourceSetting('spotify_sp_dc', '') ?? '');
        $this->userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0';

        sourceCacheDir('spotify');
    }

    public function isConfigured(): bool
    {
        return $this->proxy !== '';
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    /**
     * @return array{ok:bool,tracks:array,artists:array,albums:array,error:string}
     */
    public function search(string $query, int $limit = 20): array
    {
        $query = trim($query);

        if ($query === '') {
            return ['ok' => true, 'tracks' => [], 'artists' => [], 'albums' => [], 'error' => ''];
        }

        if (!$this->isConfigured()) {
            return ['ok' => false, 'tracks' => [], 'artists' => [], 'albums' => [], 'error' => 'Spotify proxy не настроен.'];
        }

        $cacheName = 'search-' . sha1(mb_strtolower($query) . '-' . $limit) . '.json';
        $cached = sourceCacheRead('spotify', $cacheName, 3600);

        if (is_array($cached)) {
            return $cached;
        }

        $data = $this->pathfinderSearch($query, $limit);

        if ($data === null) {
            return [
                'ok' => false,
                'tracks' => [],
                'artists' => [],
                'albums' => [],
                'error' => $this->lastError ?: 'Spotify Pathfinder недоступен.',
            ];
        }

        $search = $data['data']['searchV2'] ?? [];

        $tracks = [];

        foreach (($search['tracksV2']['items'] ?? []) as $entry) {
            $track = $this->normalizePathfinderTrack($entry);

            if ($track !== null) {
                $tracks[] = $track;
            }
        }

        $artists = [];

        foreach (($search['artists']['items'] ?? []) as $entry) {
            $artist = $this->normalizePathfinderArtist($entry);

            if ($artist !== null) {
                $artists[] = $artist;
            }
        }

        $albums = [];

        foreach (($search['albumsV2']['items'] ?? []) as $entry) {
            $album = $this->normalizePathfinderAlbum($entry);

            if ($album !== null) {
                $albums[] = $album;
            }
        }

        $payload = [
            'ok' => true,
            'tracks' => $tracks,
            'artists' => $artists,
            'albums' => $albums,
            'error' => '',
        ];

        sourceCacheWrite('spotify', $cacheName, $payload);

        return $payload;
    }

    /**
     * Витрина: несколько тематических подборок Spotify.
     */
    public function featured(): array
    {
        $cached = sourceCacheRead('spotify', 'featured.json', 3600);

        if (is_array($cached)) {
            return $cached;
        }

        $queries = [
            'top hits' => 'Популярные треки',
            'new releases' => 'Новые релизы',
            'chill' => 'Спокойное',
        ];

        $sections = [];

        foreach ($queries as $query => $title) {
            $result = $this->search($query, 8);

            if ($result['ok']) {
                $sections[] = [
                    'title' => $title,
                    'tracks' => $result['tracks'],
                    'artists' => $result['artists'],
                    'albums' => $result['albums'],
                ];
            }
        }

        $payload = ['ok' => $sections !== [], 'sections' => $sections, 'error' => $this->lastError];
        sourceCacheWrite('spotify', 'featured.json', $payload);

        return $payload;
    }

    public function artist(string $id): ?array
    {
        $id = trim($id);

        if (!preg_match('/^[A-Za-z0-9]{10,30}$/', $id)) {
            return null;
        }

        $cacheName = 'artist-' . sha1($id) . '.json';
        $cached = sourceCacheRead('spotify', $cacheName, 1800);

        if (is_array($cached)) {
            return $cached;
        }

        $data = $this->apiGet('/artists/' . rawurlencode($id));

        if ($data === null) {
            return null;
        }

        $normalized = $this->normalizeArtist($data);

        if ($normalized !== null) {
            sourceCacheWrite('spotify', $cacheName, $normalized);
        }

        return $normalized;
    }

    public function album(string $id): ?array
    {
        $id = trim($id);

        if (!preg_match('/^[A-Za-z0-9]{10,30}$/', $id)) {
            return null;
        }

        $cacheName = 'album-' . sha1($id) . '.json';
        $cached = sourceCacheRead('spotify', $cacheName, 1800);

        if (is_array($cached)) {
            return $cached;
        }

        $data = $this->apiGet('/albums/' . rawurlencode($id));

        if ($data === null) {
            return null;
        }

        $album = $this->normalizeAlbum($data);

        if ($album === null) {
            return null;
        }

        $tracks = [];

        foreach (($data['tracks']['items'] ?? []) as $item) {
            $track = $this->normalizeTrack($item);

            if ($track !== null) {
                $tracks[] = $track;
            }
        }

        $album['tracks'] = $tracks;
        sourceCacheWrite('spotify', $cacheName, $album);

        return $album;
    }

    /**
     * Внутренний GraphQL API веб-плеера Spotify.
     */
    private function pathfinderSearch(string $query, int $limit): ?array
    {
        $token = $this->accessToken();
        $clientToken = $this->clientToken();

        if ($token === null || $clientToken === null) {
            return null;
        }

        $payload = [
            'operationName' => 'searchDesktop',
            'variables' => [
                'searchTerm' => $query,
                'offset' => 0,
                'limit' => max(1, min(50, $limit)),
                'numberOfTopResults' => 5,
                'includeAudiobooks' => false,
                'includeArtistHasConcertsField' => false,
                'includePreReleases' => false,
                'includeLocalConcertsField' => false,
            ],
            'extensions' => [
                'persistedQuery' => [
                    'version' => 1,
                    'sha256Hash' => 'fcad5a3e0d5af727fb76966f06971c19cfa2275e6ff7671196753e008611873c',
                ],
            ],
        ];

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (!is_string($body)) {
            $this->lastError = 'Spotify Pathfinder: не удалось собрать запрос.';
            return null;
        }

        $raw = $this->requestRaw(
            'https://api-partner.spotify.com/pathfinder/v1/query',
            [
                'Authorization: Bearer ' . $token,
                'client-token: ' . $clientToken,
                'App-Platform: WebPlayer',
                'Spotify-App-Version: 1.2.52.442.g0c659f64',
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            'POST',
            $body
        );

        if ($raw === null) {
            return null;
        }

        $data = json_decode($raw, true);

        if (!is_array($data)) {
            $this->lastError = 'Spotify Pathfinder: некорректный JSON. '
                . substr(trim($raw), 0, 200);
            return null;
        }

        if (!empty($data['errors'])) {
            $errors = json_encode($data['errors'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->lastError = 'Spotify Pathfinder: ' . substr((string) $errors, 0, 200);
            return null;
        }

        if (empty($data['data']['searchV2'])) {
            $this->lastError = 'Spotify Pathfinder: пустой ответ searchV2.';
            return null;
        }

        return $data;
    }

    /**
     * client-token внутреннего веб-плеера, кэш 10 минут.
     */
    private function clientToken(): ?string
    {
        $cached = sourceCacheRead('spotify', 'client_token.json', 600);

        if (is_array($cached)
            && !empty($cached['token'])
            && (int) ($cached['expires_at'] ?? 0) > time() + 30) {
            return (string) $cached['token'];
        }

        $payload = '{"client_data":{"client_version":"1.2.52.442.g0c659f64","client_id":"d8a5ed958d274c2e8ee717e6a4b0971d","js_sdk_data":{"device_brand":"unknown","device_model":"unknown","os":"windows","os_version":"NT 10.0","device_id":"varosound-web-player","device_type":"computer"}}}';

        $raw = $this->requestRaw(
            'https://clienttoken.spotify.com/v1/clienttoken',
            [
                'Content-Type: application/json',
                'Accept: application/json',
                'Origin: https://open.spotify.com',
                'Referer: https://open.spotify.com/',
            ],
            'POST',
            $payload
        );

        if ($raw === null) {
            return null;
        }

        $data = json_decode($raw, true);

        if (!is_array($data)) {
            $this->lastError = 'Spotify client-token: '
                . substr(trim($raw), 0, 200);
            return null;
        }

        $token = (string) ($data['granted_token']['token'] ?? '');

        if ($token === '') {
            $this->lastError = 'Spotify client-token: '
                . substr(trim($raw), 0, 200);
            return null;
        }

        sourceCacheWrite('spotify', 'client_token.json', [
            'token' => $token,
            'expires_at' => time() + 600,
        ]);

        return $token;
    }

    private function pathfinderEntry(array $entry): array
    {
        if (isset($entry['item']['data']) && is_array($entry['item']['data'])) {
            return $entry['item']['data'];
        }

        if (isset($entry['item']) && is_array($entry['item'])) {
            return $entry['item'];
        }

        if (isset($entry['data']) && is_array($entry['data'])) {
            return $entry['data'];
        }

        return $entry;
    }

    private function idFromUri(string $uri, string $type): string
    {
        if (preg_match('#^spotify:' . preg_quote($type, '#') . ':([^:]+)$#', $uri, $m)) {
            return (string) $m[1];
        }

        return '';
    }

    private function normalizePathfinderTrack(array $entry): ?array
    {
        $data = $this->pathfinderEntry($entry);
        $id = $this->idFromUri((string) ($data['uri'] ?? ''), 'track');

        if ($id === '') {
            return null;
        }

        $artistNames = [];

        foreach (($data['artists']['items'] ?? []) as $artist) {
            $name = (string) ($artist['profile']['name'] ?? $artist['name'] ?? '');

            if ($name !== '') {
                $artistNames[] = $name;
            }
        }

        $album = is_array($data['albumOfTrack'] ?? null) ? $data['albumOfTrack'] : [];
        $albumId = $this->idFromUri((string) ($album['uri'] ?? ''), 'album');
        $images = $album['coverArt']['sources'] ?? [];
        $durationMs = (int) ($data['duration']['totalMilliseconds'] ?? 0);

        return $this->normalizeTrack([
            'id' => $id,
            'name' => (string) ($data['name'] ?? 'Без названия'),
            'duration_ms' => $durationMs,
            'explicit' => (($data['contentRating']['label'] ?? '') === 'EXPLICIT'),
            'artists' => array_map(static fn (string $name): array => ['name' => $name], $artistNames),
            'album' => [
                'id' => $albumId,
                'name' => (string) ($album['name'] ?? ''),
                'images' => is_array($images) ? $images : [],
            ],
        ]);
    }

    private function normalizePathfinderArtist(array $entry): ?array
    {
        $data = $this->pathfinderEntry($entry);
        $id = $this->idFromUri((string) ($data['uri'] ?? ''), 'artist');

        if ($id === '') {
            return null;
        }

        return $this->normalizeArtist([
            'id' => $id,
            'name' => (string) ($data['profile']['name'] ?? 'Исполнитель'),
            'images' => $data['visuals']['avatarImage']['sources'] ?? [],
        ]);
    }

    private function normalizePathfinderAlbum(array $entry): ?array
    {
        $data = $this->pathfinderEntry($entry);
        $id = $this->idFromUri((string) ($data['uri'] ?? ''), 'album');

        if ($id === '') {
            return null;
        }

        $artistNames = [];

        foreach (($data['artists']['items'] ?? []) as $artist) {
            $name = (string) ($artist['profile']['name'] ?? $artist['name'] ?? '');

            if ($name !== '') {
                $artistNames[] = $name;
            }
        }

        return $this->normalizeAlbum([
            'id' => $id,
            'name' => (string) ($data['name'] ?? 'Альбом'),
            'release_date' => (string) ($data['date']['year'] ?? ''),
            'artists' => array_map(static fn (string $name): array => ['name' => $name], $artistNames),
            'images' => $data['coverArt']['sources'] ?? [],
        ]);
    }

    public function normalizeTrack(array $item): ?array
    {
        $id = (string) ($item['id'] ?? '');

        if ($id === '') {
            return null;
        }

        $artists = [];

        foreach (($item['artists'] ?? []) as $artist) {
            if (!empty($artist['name'])) {
                $artists[] = (string) $artist['name'];
            }
        }

        $album = is_array($item['album'] ?? null) ? $item['album'] : [];
        $images = $album['images'] ?? [];
        $cover = $this->image($images, 640);
        $coverSmall = $this->image($images, 200);
        $duration = (int) round(((int) ($item['duration_ms'] ?? 0)) / 1000);
        $artist = $artists !== [] ? implode(', ', $artists) : 'Spotify';
        $title = (string) ($item['name'] ?? 'Без названия');

        return [
            'id' => 'sp_' . $id,
            'uid' => 'sp_' . $id,
            'trackId' => $id,
            'source' => 'spotify',
            'sourceLabel' => 'Spotify',
            'title' => $title,
            'artist' => $artist,
            'author' => $artist,
            'album' => (string) ($album['name'] ?? ''),
            'albumId' => (string) ($album['id'] ?? ''),
            'duration' => $duration,
            'durationMs' => (int) ($item['duration_ms'] ?? 0),
            'cover' => $cover,
            'coverSmall' => $coverSmall ?: $cover,
            'coverLarge' => $cover,
            'audio' => sourceAudioUrl([
                'source' => 'spotify',
                'id' => $id,
                'title' => $title,
                'artist' => $artist,
                'duration' => $duration,
            ]),
            'isPodcast' => false,
            'available' => true,
            'explicit' => (bool) ($item['explicit'] ?? false),
        ];
    }

    public function normalizeArtist(array $item): ?array
    {
        $id = (string) ($item['id'] ?? '');

        if ($id === '') {
            return null;
        }

        return [
            'id' => 'sp_artist_' . $id,
            'uid' => 'sp_artist_' . $id,
            'trackId' => $id,
            'source' => 'spotify',
            'sourceLabel' => 'Spotify',
            'type' => 'artist',
            'title' => (string) ($item['name'] ?? 'Исполнитель'),
            'name' => (string) ($item['name'] ?? 'Исполнитель'),
            'artist' => 'Исполнитель',
            'cover' => $this->image($item['images'] ?? [], 640),
            'coverSmall' => $this->image($item['images'] ?? [], 200),
            'coverLarge' => $this->image($item['images'] ?? [], 640),
        ];
    }

    public function normalizeAlbum(array $item): ?array
    {
        $id = (string) ($item['id'] ?? '');

        if ($id === '') {
            return null;
        }

        $artists = [];

        foreach (($item['artists'] ?? []) as $artist) {
            if (!empty($artist['name'])) {
                $artists[] = (string) $artist['name'];
            }
        }

        return [
            'id' => 'sp_album_' . $id,
            'uid' => 'sp_album_' . $id,
            'trackId' => $id,
            'source' => 'spotify',
            'sourceLabel' => 'Spotify',
            'type' => 'album',
            'title' => (string) ($item['name'] ?? 'Альбом'),
            'artist' => implode(', ', $artists),
            'year' => (string) substr((string) ($item['release_date'] ?? ''), 0, 4),
            'cover' => $this->image($item['images'] ?? [], 640),
            'coverSmall' => $this->image($item['images'] ?? [], 200),
            'coverLarge' => $this->image($item['images'] ?? [], 640),
        ];
    }

    private function image(array $images, int $preferred): string
    {
        $best = '';
        $bestDiff = PHP_INT_MAX;

        foreach ($images as $image) {
            $url = (string) ($image['url'] ?? '');
            $width = (int) ($image['width'] ?? 0);

            if ($url === '') {
                continue;
            }

            $diff = abs($width - $preferred);

            if ($diff < $bestDiff) {
                $best = $url;
                $bestDiff = $diff;
            }
        }

        return $best !== '' ? $this->proxyCover($best) : '';
    }

    /**
     * Обложки Spotify отдаём через локальный кэширующий прокси.
     */
    private function proxyCover(string $url): string
    {
        if ($url === '' || str_contains($url, '/api/image_proxy.php')) {
            return $url;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if (!str_ends_with($host, '.scdn.co')
            && !str_ends_with($host, '.spotifycdn.com')) {
            return $url;
        }

        return '/api/image_proxy.php?url=' . urlencode($url);
    }

    private function clearTokenCache(): void
    {
        $this->token = null;
        $this->tokenExpiresAt = 0;

        $tokenFile = sourceCacheDir('spotify') . DIRECTORY_SEPARATOR . 'token.json';

        if (is_file($tokenFile)) {
            @unlink($tokenFile);
        }
    }

    private function accessToken(): ?string
    {
        if ($this->token !== null && $this->tokenExpiresAt > time() + 60) {
            return $this->token;
        }

        $cached = sourceCacheRead('spotify', 'token.json', 1800);

        if (is_array($cached)
            && isset($cached['access_token'])
            && is_string($cached['access_token'])
            && strlen($cached['access_token']) > 20
            && (int) ($cached['expires_at'] ?? 0) > time() + 60) {
            $this->token = (string) $cached['access_token'];
            $this->tokenExpiresAt = (int) $cached['expires_at'];

            return $this->token;
        }

        // Официальный Client Credentials Flow не используется:
        // новые Spotify-приложения требуют Premium-подписку.
        $failed = sourceCacheRead('spotify', 'unavailable.json', 180);

        if (is_array($failed) && (int) ($failed['until'] ?? 0) > time()) {
            $this->lastError = (string) ($failed['error'] ?? 'Spotify временно недоступен.');
            return null;
        }

        $embed = $this->fetchEmbedToken();
        $accessToken = is_array($embed) ? (string) ($embed['accessToken'] ?? '') : '';

        if (strlen($accessToken) > 20) {
            $expiresAt = (int) floor(
                ((int) ($embed['accessTokenExpirationTimestampMs'] ?? 0)) / 1000
            );

            if ($expiresAt > time() + 60) {
                $expiresAt = min($expiresAt, time() + 1800);
            } else {
                $expiresAt = time() + 1800;
            }

            $this->token = $accessToken;
            $this->tokenExpiresAt = $expiresAt;
            $this->lastError = '';

            sourceCacheWrite('spotify', 'token.json', [
                'access_token' => $this->token,
                'expires_at' => $expiresAt,
            ]);

            @unlink(sourceCacheDir('spotify') . DIRECTORY_SEPARATOR . 'unavailable.json');

            return $this->token;
        }

        $this->lastError = $this->lastError !== ''
            ? $this->lastError
            : 'Не удалось получить Spotify access token.';

        sourceCacheWrite('spotify', 'unavailable.json', [
            'until' => time() + 180,
            'error' => $this->lastError,
        ]);

        return null;
    }

    /**
     * Открытый embed-эндпоинт Spotify: HTML содержит __NEXT_DATA__
     * с accessToken. Запрос идёт только через SOCKS5-прокси.
     */
    private function fetchEmbedToken(): ?array
    {
        $headers = [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language: ru-RU,ru;q=0.9,en;q=0.8',
            'Cache-Control: no-cache',
        ];

        if ($this->spDc !== '') {
            $headers[] = 'Cookie: sp_dc=' . $this->spDc;
        }

        $sessionUrl = 'https://' . 'open.' . 'spotify.com'
            . '/embed/track/4cOdK2wGLETKBW3PvgPWqT';
        $html = $this->requestRaw($sessionUrl, $headers);

        if ($html === null || $html === '') {
            return null;
        }

        $json = $html;

        if (preg_match(
            '/<script[^>]*id=["\']__NEXT_DATA__["\'][^>]*>(.*?)<\/script>/is',
            $html,
            $matches
        )) {
            $json = (string) $matches[1];
        }

        $token = '';
        $expiresMs = 0;

        if (preg_match('/"accessToken"\s*:\s*"([^"]+)"/', $json, $tokenMatch)) {
            $token = (string) $tokenMatch[1];
        }

        if (preg_match(
            '/"accessTokenExpirationTimestampMs"\s*:\s*(\d+)/',
            $json,
            $expiresMatch
        )) {
            $expiresMs = (int) $expiresMatch[1];
        }

        if (strlen($token) <= 20) {
            $this->lastError = 'Spotify embed: accessToken пустой или слишком короткий.';
            return null;
        }

        return [
            'accessToken' => $token,
            'accessTokenExpirationTimestampMs' => $expiresMs,
        ];
    }

    private function apiGet(string $path, array $query = []): ?array
    {
        $token = $this->accessToken();

        if ($token === null) {
            return null;
        }

        $url = 'https://' . 'api.' . 'spotify.com' . '/v1' . $path;

        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        $data = $this->request($url, [
            'Accept: application/json',
            'App-Platform: WebPlayer',
            'Spotify-App-Version: 1.2.50.0',
            'Authorization: Bearer ' . $token,
        ]);

        if ($data === null) {
            // Токен мог истечь раньше расчётного времени — один повтор.
            $this->clearTokenCache();
            $token = $this->accessToken();

            if ($token !== null) {
                $data = $this->request($url, [
                    'Accept: application/json',
                    'App-Platform: WebPlayer',
                    'Spotify-App-Version: 1.2.50.0',
                    'Authorization: Bearer ' . $token,
                ]);
            }
        }

        return $data;
    }

    private function request(string $url, array $headers = []): ?array
    {
        $body = $this->requestRaw($url, $headers);

        if ($body === null) {
            return null;
        }

        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function requestRaw(string $url, array $headers = [], string $method = 'GET', ?string $body = null): ?string
    {
        $allowed = [
            'https://spotify.com',
            'https://www.spotify.com',
            'https://open.spotify.com',
            'https://api.spotify.com',
            'https://clienttoken.spotify.com',
            'https://api-partner.spotify.com',
        ];

        $isAllowed = false;

        foreach ($allowed as $prefix) {
            if ($url === $prefix || str_starts_with($url, $prefix . '/')) {
                $isAllowed = true;
                break;
            }
        }

        if (!$isAllowed) {
            $this->lastError = 'Заблокирован недопустимый домен Spotify.';
            return null;
        }

        if ($this->proxy === '') {
            $this->lastError = 'Для Spotify не настроен прокси.';
            return null;
        }

        $postBody = $body;
        $hasBearer = false;

        foreach ($headers as $header) {
            if (stripos((string) $header, 'Authorization: Bearer ') === 0) {
                $hasBearer = true;
                break;
            }
        }

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $handle = curl_init($url);

            $options = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 4,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_CUSTOMREQUEST => strtoupper($method),
                CURLOPT_HTTPHEADER => array_merge([
                    'User-Agent: ' . $this->userAgent,
                    'Accept-Language: ru-RU,ru;q=0.9,en;q=0.8',
                ], $headers),
            ];

            if ($postBody !== null) {
                $options[CURLOPT_POSTFIELDS] = $postBody;
            }

            // Строгое правило: Spotify — только через прокси.
            $options[CURLOPT_PROXY] = $this->proxy;
            $options[CURLOPT_PROXYTYPE] = CURLPROXY_SOCKS5_HOSTNAME;
            $options[CURLOPT_PROXYAUTH] = CURLAUTH_NONE;

            curl_setopt_array($handle, $options);
            $response = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $error = curl_error($handle);
            curl_close($handle);

            if ($status === 401 && $attempt === 0 && $hasBearer) {
                $this->clearTokenCache();
                $freshToken = $this->accessToken();

                if ($freshToken === null || strlen($freshToken) <= 20) {
                    $this->lastError = 'Spotify HTTP 401: не удалось обновить access token.';
                    return null;
                }

                foreach ($headers as $key => $header) {
                    if (stripos((string) $header, 'Authorization: Bearer ') === 0) {
                        $headers[$key] = 'Authorization: Bearer ' . $freshToken;
                    }
                }

                continue;
            }

            if ($response === false || $status >= 400) {
                $raw = is_string($response) ? substr(trim($response), 0, 200) : '';
                $this->lastError = $error !== ''
                    ? 'Spotify: ' . $error . ($raw !== '' ? ' | ' . $raw : '')
                    : 'Spotify HTTP ' . $status . ($raw !== '' ? ': ' . $raw : '');
                return null;
            }

            return is_string($response) ? $response : null;
        }

        return null;
    }
}
