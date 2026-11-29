<?php
declare(strict_types=1);

/**
 * Клиент Яндекс.Музыки (api.music.yandex.net).
 *
 * Все запросы идут с сервера: OAuth-токен не попадает в браузер.
 * Сервис нормализует ответы Яндекса в единый формат проекта,
 * чтобы фронтенд одинаково работал с локальными и внешними треками.
 */

require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/yandex_settings.php';

final class YandexMusicService
{
    private const BASE = 'https://api.music.yandex.net';
    private const CLIENT = 'YandexMusicAndroid/24023621';
    private const SIGN_SALT = 'XGRlBW9FXlekgbPrRHuSiA';
    private const STATION = 'user:onyourwave';

    private string $token;

    private static ?array $accountCache = null;

    public function __construct(?string $token = null)
    {
        $this->token = trim($token ?? yandexToken());
    }

    public function isConfigured(): bool
    {
        return strlen($this->token) >= 20;
    }

    // ==================== HTTP ====================

    /**
     * Запрос к API.
     *
     * @return array{ok:bool,status:int,data:mixed,error:?string}
     */
    private function request(
        string $method,
        string $path,
        array $query = [],
        ?array $body = null,
        bool $form = false
    ): array {
        if (!$this->isConfigured()) {
            return [
                'ok' => false,
                'status' => 0,
                'data' => null,
                'error' => 'Яндекс OAuth-токен не задан.',
            ];
        }

        $url = self::BASE . $path;

        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        $headers = [
            'Authorization: OAuth ' . $this->token,
            'X-Yandex-Music-Client: ' . self::CLIENT,
            'Accept-Language: ru',
            'Accept: application/json',
            'User-Agent: YandexMusicAndroid/24023621',
        ];

        $handle = curl_init($url);

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CUSTOMREQUEST => $method,
        ];

        if ($body !== null) {
            if ($form) {
                $options[CURLOPT_POSTFIELDS] = http_build_query($body);
                $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            } else {
                $options[CURLOPT_POSTFIELDS] = json_encode(
                    $body,
                    JSON_UNESCAPED_UNICODE
                );
                $headers[] = 'Content-Type: application/json';
            }
        }

        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($handle, $options);

        $raw = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $curlError = curl_error($handle);
        curl_close($handle);

        if ($raw === false) {
            return [
                'ok' => false,
                'status' => $status,
                'data' => null,
                'error' => 'Не удалось связаться с Яндекс.Музыкой: ' . $curlError,
            ];
        }

        $decoded = json_decode((string) $raw, true);

        if ($status === 401 || $status === 403) {
            return [
                'ok' => false,
                'status' => $status,
                'data' => $decoded,
                'error' => 'Яндекс отклонил токен (истёк или отозван).',
            ];
        }

        if ($status >= 400 || !is_array($decoded)) {
            $message = 'Ошибка Яндекс.Музыки (HTTP ' . $status . ').';

            if (is_array($decoded)) {
                $message = (string) (
                    $decoded['error']['message']
                    ?? $decoded['error']['name']
                    ?? $message
                );
            }

            return [
                'ok' => false,
                'status' => $status,
                'data' => $decoded,
                'error' => $message,
            ];
        }

        return [
            'ok' => true,
            'status' => $status,
            'data' => $decoded,
            'error' => null,
        ];
    }

    // ==================== Аккаунт ====================

    public function account(): ?array
    {
        if (self::$accountCache !== null) {
            return self::$accountCache;
        }

        $response = $this->request('GET', '/account/status');

        if (!$response['ok']) {
            return null;
        }

        $account = $response['data']['result']['account'] ?? null;

        if (!is_array($account)) {
            return null;
        }

        return self::$accountCache = [
            'uid' => (string) ($account['uid'] ?? ''),
            'login' => (string) ($account['login'] ?? ''),
            'displayName' => (string) ($account['displayName'] ?? ''),
        ];
    }

    // ==================== Поиск ====================

    public function search(string $text, int $page = 0): array
    {
        $text = trim($text);

        if ($text === '') {
            return ['ok' => true, 'empty' => true, 'text' => ''];
        }

        $cacheFile = $this->cacheFile(
            'search-' . sha1(mb_strtolower($text)) . '-' . max(0, $page) . '.json'
        );
        $cached = $this->readCache($cacheFile, 300);

        if (is_array($cached)) {
            return $cached;
        }

        $response = $this->request('GET', '/search', [
            'text' => $text,
            'type' => 'all',
            'page' => max(0, $page),
            'nocorrect' => 'False',
            'playlist-in-best' => 'True',
        ]);

        if (!$response['ok']) {
            return ['ok' => false, 'error' => $response['error']];
        }

        $result = $response['data']['result'] ?? [];

        $tracks = $this->mapList($this->listOf($result, 'tracks'), 'track');
        $episodes = $this->mapList($this->listOf($result, 'podcast_episodes'), 'episode');
        $podcasts = $this->mapList($this->listOf($result, 'podcasts'), 'podcast');
        $albums = $this->mapList($this->listOf($result, 'albums'), 'album');
        $artists = $this->mapList($this->listOf($result, 'artists'), 'artist');

        $best = null;
        $bestRaw = $result['best'] ?? null;

        if (is_array($bestRaw) && isset($bestRaw['type'], $bestRaw['result'])) {
            $best = match ((string) $bestRaw['type']) {
                'track' => $this->normalizeTrack($bestRaw['result']),
                'album' => $this->normalizeAlbum($bestRaw['result']),
                'podcast' => $this->normalizePodcast($bestRaw['result']),
                'artist' => $this->normalizeArtist($bestRaw['result']),
                default => null,
            };

            if ($best !== null) {
                $best['type'] = (string) $bestRaw['type'];
            }
        }

        // Если лучший результат — плейлист или видео (мы их не показываем),
        // в качестве «лучшего результата» берём первый найденный трек.
        if ($best === null && $tracks !== []) {
            $best = $tracks[0];
            $best['type'] = 'track';
        }

        $payload = [
            'ok' => true,
            'empty' => false,
            'text' => (string) ($result['text'] ?? $text),
            'misspell' => (bool) ($result['misspellCorrected'] ?? false),
            'best' => $best,
            'tracks' => $tracks,
            'episodes' => $episodes,
            'podcasts' => $podcasts,
            'albums' => $albums,
            'artists' => $artists,
        ];

        $this->writeCache($cacheFile, $payload);

        return $payload;
    }

    // ==================== «Моя волна» ====================

    /**
     * Допустимые станции ротора: общая волна и волна по треку.
     */
    private function normalizeStation(string $station): string
    {
        $station = trim($station);

        if ($station === self::STATION
            || preg_match('/\Atrack:\d+\z/', $station) === 1) {
            return $station;
        }

        return self::STATION;
    }

    public function rotorTracks(
        ?string $queue = null,
        string $station = self::STATION
    ): array {
        $station = $this->normalizeStation($station);
        $query = ['settings2' => 'true'];

        if ($queue !== null && $queue !== '' && ctype_digit($queue)) {
            $query['queue'] = $queue;
        }

        $response = $this->request(
            'GET',
            '/rotor/station/' . $station . '/tracks',
            $query
        );

        if (!$response['ok']) {
            return ['ok' => false, 'error' => $response['error'], 'station' => $station];
        }

        $result = $response['data']['result'] ?? [];
        $batchId = isset($result['batchId']) ? (string) $result['batchId'] : null;
        $tracks = [];
        $lastTrackId = null;

        foreach (($result['sequence'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }

            $rawTrack = $item['track'] ?? null;

            if (!is_array($rawTrack)) {
                continue;
            }

            $track = $this->normalizeTrack($rawTrack);
            $track['source'] = 'yandex';
            $track['rotorBatch'] = $batchId;
            $track['rotorItemType'] = (string) ($item['type'] ?? 'track');
            $tracks[] = $track;
            $lastTrackId = $track['trackId'] ?? null;
        }

        return [
            'ok' => true,
            'tracks' => $tracks,
            'batchId' => $batchId,
            'queue' => $lastTrackId,
            'station' => $station,
        ];
    }

    public function rotorFeedback(
        array $event,
        string $station = self::STATION
    ): array {
        $station = $this->normalizeStation($station);
        $allowed = [
            'radioStarted',
            'trackStarted',
            'trackFinished',
            'skip',
            'like',
            'dislike',
        ];

        $type = (string) ($event['type'] ?? '');

        if (!in_array($type, $allowed, true)) {
            return ['ok' => false, 'error' => 'Недопустимый тип события.'];
        }

        $payload = [
            'type' => $type,
            'timestamp' => date('c'),
        ];

        if (!empty($event['trackId'])) {
            $payload['trackId'] = (string) $event['trackId'];
        }

        if (isset($event['totalPlayedSeconds'])) {
            $payload['totalPlayedSeconds'] = max(0.0, (float) $event['totalPlayedSeconds']);
        }

        if (isset($event['endPositionSeconds'])) {
            $payload['endPositionSeconds'] = max(0.0, (float) $event['endPositionSeconds']);
        }

        if (!empty($event['batchId'])) {
            $payload['batchId'] = (string) $event['batchId'];
        }

        $response = $this->request(
            'POST',
            '/rotor/station/' . $station . '/feedback',
            [],
            $payload
        );

        return $response['ok']
            ? ['ok' => true, 'station' => $station]
            : ['ok' => false, 'error' => $response['error'], 'station' => $station];
    }

    /**
     * Настройки волны: настроение и энергия (POST settings2).
     */
    public function rotorSettings(string $mood, string $energy): array
    {
        $body = [];

        if ($mood !== '') {
            $body['mood'] = $mood;
        }

        if ($energy !== '') {
            $body['energy'] = $energy;
        }

        if ($body === []) {
            return ['ok' => true];
        }

        $response = $this->request(
            'POST',
            '/rotor/station/' . self::STATION . '/settings2',
            [],
            $body
        );

        return $response['ok']
            ? ['ok' => true]
            : ['ok' => false, 'error' => $response['error']];
    }

    // ==================== Поток ====================

    /**
     * Прямая ссылка на MP3 + размер файла (для Range).
     *
     * @return array{url:string,size:int,codec:string,bitrate:int}|null
     */
    public function streamInfo(string $trackId, bool $force = false): ?array
    {
        if (!preg_match('/\A\d+\z/', $trackId)) {
            return null;
        }

        $cacheFile = $this->cacheFile('stream-' . $trackId . '.json');

        if (!$force) {
            $cached = $this->readCache($cacheFile, 1500);

            if (is_array($cached) && !empty($cached['url'])) {
                return [
                    'url' => (string) $cached['url'],
                    'size' => (int) ($cached['size'] ?? 0),
                    'codec' => (string) ($cached['codec'] ?? 'mp3'),
                    'bitrate' => (int) ($cached['bitrate'] ?? 0),
                ];
            }
        }

        $variants = $this->downloadVariants($trackId);

        if ($variants === []) {
            return null;
        }

        usort($variants, static function (array $a, array $b): int {
            $aMp3 = ($a['codec'] ?? '') === 'mp3' ? 1 : 0;
            $bMp3 = ($b['codec'] ?? '') === 'mp3' ? 1 : 0;

            if ($aMp3 !== $bMp3) {
                return $bMp3 <=> $aMp3;
            }

            return (int) ($b['bitrate'] ?? 0) <=> (int) ($a['bitrate'] ?? 0);
        });

        $variant = $variants[0];
        $url = $this->buildDirectUrl($variant);

        if ($url === null) {
            return null;
        }

        $probe = $this->probeStream($url);

        $info = [
            'url' => $url,
            'size' => (int) ($probe['size'] ?? 0),
            'codec' => (string) $variant['codec'],
            'bitrate' => (int) $variant['bitrate'],
        ];

        $this->writeCache($cacheFile, $info + ['ts' => time()]);

        return $info;
    }

    /**
     * Варианты загрузки из /tracks/{id}/download-info.
     */
    private function downloadVariants(string $trackId): array
    {
        $response = $this->request(
            'GET',
            '/tracks/' . $trackId . '/download-info'
        );

        if (!$response['ok']) {
            return [];
        }

        $variants = [];

        foreach (($response['data']['result'] ?? []) as $item) {
            if (!is_array($item) || empty($item['downloadInfoUrl'])) {
                continue;
            }

            $variants[] = [
                'codec' => (string) ($item['codec'] ?? ''),
                'bitrate' => (int) ($item['bitrateInKbps'] ?? 0),
                'direct' => (bool) ($item['direct'] ?? false),
                'url' => (string) $item['downloadInfoUrl'],
            ];
        }

        return $variants;
    }

    private function buildDirectUrl(array $variant): ?string
    {
        if (!empty($variant['direct'])) {
            return $variant['url'];
        }

        $info = $this->fetchRaw($variant['url']);

        if ($info === null) {
            return null;
        }

        $xml = @simplexml_load_string($info);

        if ($xml === false) {
            return null;
        }

        $host = (string) ($xml->host ?? '');
        $path = (string) ($xml->path ?? '');
        $ts = (string) ($xml->ts ?? '');
        $s = (string) ($xml->s ?? '');

        if ($host === '' || $path === '' || $ts === '' || $s === '') {
            return null;
        }

        $sign = md5(
            self::SIGN_SALT . substr($path, 1) . $s
        );

        $codecPath = ($variant['codec'] ?? '') === 'aac' ? 'get-aac' : 'get-mp3';

        return 'https://' . $host . '/' . $codecPath . '/'
            . $sign . '/' . $ts . $path;
    }

    private function fetchRaw(string $url): ?string
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_HTTPHEADER => [
                'Authorization: OAuth ' . $this->token,
                'X-Yandex-Music-Client: ' . self::CLIENT,
                'Accept-Language: ru',
                'User-Agent: YandexMusicAndroid/24023621',
            ],
        ]);

        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        return ($body !== false && $status < 400) ? (string) $body : null;
    }

    /**
     * Узнаёт полный размер файла и тип через Range-запрос.
     *
     * @return array{size:int,type:string}
     */
    private function probeStream(string $url): array
    {
        $headers = [];
        $handle = curl_init($url);

        curl_setopt_array($handle, [
            CURLOPT_NOBODY => false,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_RANGE => '0-0',
            CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0', 'Accept: */*'],
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                $trimmed = trim($line);

                if (str_contains($trimmed, ':')) {
                    [$name, $value] = explode(':', $trimmed, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
        ]);

        curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        $size = 0;
        $contentRange = (string) ($headers['content-range'] ?? '');

        if (preg_match('~bytes\s+\d+-\d+/(\d+)~i', $contentRange, $matches)) {
            $size = (int) $matches[1];
        } elseif (isset($headers['content-length'])) {
            $size = (int) $headers['content-length'];
        }

        if ($status >= 400) {
            $size = 0;
        }

        return [
            'size' => $size,
            'type' => (string) ($headers['content-type'] ?? 'audio/mpeg'),
        ];
    }

    // ==================== Альбомы, артисты, подкасты ====================

    public function albumWithTracks(string $albumId): ?array
    {
        if (!preg_match('/\A\d+\z/', $albumId)) {
            return null;
        }

        $cacheFile = $this->cacheFile('album-' . $albumId . '.json');
        $cached = $this->readCache($cacheFile, 600);

        if (is_array($cached)) {
            return $cached;
        }

        $response = $this->request(
            'GET',
            '/albums/' . $albumId . '/with-tracks'
        );

        if (!$response['ok']) {
            return null;
        }

        $album = $response['data']['result'] ?? null;

        if (!is_array($album)) {
            return null;
        }

        $episodes = [];
        $isPodcastAlbum = in_array(
            (string) ($album['metaType'] ?? $album['type'] ?? ''),
            ['podcast', 'podcast_episode', 'podcast-episode'],
            true
        );

        foreach (($album['volumes'] ?? []) as $volume) {
            if (!is_array($volume)) {
                continue;
            }

            foreach ($volume as $track) {
                if (is_array($track)) {
                    $episode = $this->normalizeTrack($track);

                    if ($isPodcastAlbum) {
                        $episode['isPodcast'] = true;
                    }

                    $episodes[] = $episode;
                }
            }
        }

        $normalized = $this->normalizeAlbum($album);
        $normalized['episodes'] = $episodes;
        $normalized['isPodcast'] = $isPodcastAlbum;
        $normalized['description'] = (string) (
            $album['description'] ?? $album['shortDescription'] ?? ''
        );

        $this->writeCache($cacheFile, $normalized);

        return $normalized;
    }

    public function artistTracks(string $artistId, int $page = 0): array
    {
        if (!preg_match('/\A\d+\z/', $artistId)) {
            return [];
        }

        $cacheFile = $this->cacheFile(
            'artist-' . $artistId . '-' . max(0, $page) . '.json'
        );
        $cached = $this->readCache($cacheFile, 600);

        if (is_array($cached)) {
            return $cached;
        }

        $response = $this->request('GET', '/artists/' . $artistId . '/tracks', [
            'page' => max(0, $page),
            'page-size' => 30,
        ]);

        if (!$response['ok']) {
            return [];
        }

        $tracks = $response['data']['result']['tracks'] ?? [];
        $mapped = $this->mapList($tracks, 'track');

        $this->writeCache($cacheFile, $mapped);

        return $mapped;
    }

    public function landingPodcasts(bool $force = false): array
    {
        $cacheFile = $this->cacheFile('landing-podcasts.json');

        if (!$force) {
            $cached = $this->readCache($cacheFile, 1800);

            if (is_array($cached) && isset($cached['items'])) {
                return $cached['items'];
            }
        }

        $response = $this->request('GET', '/landing3', ['blocks' => 'podcasts']);
        $items = [];

        if ($response['ok']) {
            foreach (($response['data']['result']['blocks'] ?? []) as $block) {
                if (($block['type'] ?? '') !== 'podcasts') {
                    continue;
                }

                foreach (($block['entities'] ?? []) as $entity) {
                    $podcast = $entity['data']['podcast'] ?? null;

                    if (is_array($podcast)) {
                        $normalized = $this->normalizePodcast($podcast);
                        $normalized['description'] = (string) (
                            $entity['description'] ?? ''
                        );
                        $items[] = $normalized;
                    }
                }

                if ($items !== []) {
                    break;
                }
            }
        }

        if ($items === []) {
            $fallback = $this->search('подкаст');
            $items = $fallback['podcasts'] ?? [];
        }

        if ($items !== []) {
            $this->writeCache($cacheFile, ['items' => $items, 'ts' => time()]);
        }

        return $items;
    }

    // ==================== Лайки ====================

    public function likeTrack(string $trackId, bool $like): array
    {
        if (!preg_match('/\A\d+\z/', $trackId)) {
            return ['ok' => false, 'error' => 'Некорректный трек.'];
        }

        $account = $this->account();

        if ($account === null || $account['uid'] === '') {
            return ['ok' => false, 'error' => 'Не удалось получить аккаунт Яндекса.'];
        }

        $path = '/users/' . $account['uid'] . '/likes/tracks/'
            . ($like ? 'add-multiple' : 'remove');

        $response = $this->request(
            'POST',
            $path,
            [],
            ['track-ids' => $trackId],
            true
        );

        return $response['ok']
            ? ['ok' => true, 'liked' => $like]
            : ['ok' => false, 'error' => $response['error']];
    }

    // ==================== Нормализация ====================

    /**
     * Список результатов из блока ответа /search.
     */
    private function listOf(array $result, string $key): array
    {
        $items = $result[$key]['results'] ?? [];

        return is_array($items) ? $items : [];
    }

    private function mapList(array $items, string $kind): array
    {
        $result = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $normalized = match ($kind) {
                'album' => $this->normalizeAlbum($item),
                'artist' => $this->normalizeArtist($item),
                'podcast' => $this->normalizePodcast($item),
                default => $this->normalizeTrack($item),
            };

            if ($normalized !== null) {
                $normalized['type'] = $kind;

                if ($kind === 'episode') {
                    $normalized['isPodcast'] = true;
                }

                $result[] = $normalized;
            }
        }

        return $result;
    }

    public function normalizeTrack(array $track): array
    {
        $id = (string) ($track['id'] ?? $track['realId'] ?? '');

        $artistNames = [];

        foreach (($track['artists'] ?? []) as $artist) {
            if (isset($artist['name']) && $artist['name'] !== '') {
                $artistNames[] = (string) $artist['name'];
            }
        }

        $albumTitle = '';
        $albumId = null;
        $albumCover = null;

        if (!empty($track['albums'][0]) && is_array($track['albums'][0])) {
            $albumTitle = (string) ($track['albums'][0]['title'] ?? '');
            $albumId = isset($track['albums'][0]['id'])
                ? (string) $track['albums'][0]['id']
                : null;
            $albumCover = $track['albums'][0]['coverUri'] ?? null;
        }

        $durationMs = (int) ($track['durationMs'] ?? 0);
        $coverUri = $track['coverUri'] ?? $albumCover;

        return [
            'id' => 'ya_' . $id,
            'uid' => 'ya_' . $id,
            'trackId' => $id,
            'source' => 'yandex',
            'title' => (string) ($track['title'] ?? 'Без названия'),
            'artist' => $artistNames !== []
                ? implode(', ', $artistNames)
                : ($albumTitle !== '' ? $albumTitle : 'Неизвестный исполнитель'),
            'album' => $albumTitle,
            'albumId' => $albumId,
            'duration' => (int) round($durationMs / 1000),
            'durationMs' => $durationMs,
            'cover' => $this->coverUrl($coverUri, '400x400'),
            'coverSmall' => $this->coverUrl($coverUri, '200x200'),
            'coverLarge' => $this->coverUrl($coverUri, '1000x1000'),
            'audio' => 'stream_remote.php?id=' . rawurlencode($id),
            'download' => 'stream_remote.php?id=' . rawurlencode($id) . '&dl=1',
            'explicit' => (bool) ($track['contentWarning'] ?? false),
            'isPodcast' => ($track['type'] ?? '') === 'podcast-episode'
                || !empty($track['podcastEpisodeType']),
            'available' => (bool) ($track['available'] ?? true),
            'description' => (string) ($track['shortDescription'] ?? ''),
            'pubDate' => $track['pubDate'] ?? null,
            'podcast' => $albumTitle,
        ];
    }

    public function normalizeAlbum(array $album): array
    {
        $artistNames = [];

        foreach (($album['artists'] ?? []) as $artist) {
            if (isset($artist['name']) && $artist['name'] !== '') {
                $artistNames[] = (string) $artist['name'];
            }
        }

        return [
            'id' => (string) ($album['id'] ?? ''),
            'uid' => 'ya_album_' . (string) ($album['id'] ?? ''),
            'source' => 'yandex',
            'title' => (string) ($album['title'] ?? ''),
            'artist' => implode(', ', $artistNames),
            'year' => isset($album['year']) ? (int) $album['year'] : null,
            'trackCount' => (int) ($album['trackCount'] ?? 0),
            'cover' => $this->coverUrl($album['coverUri'] ?? null, '400x400'),
            'coverSmall' => $this->coverUrl($album['coverUri'] ?? null, '200x200'),
            'description' => (string) ($album['description'] ?? ''),
            'type' => 'album',
        ];
    }

    public function normalizePodcast(array $podcast): array
    {
        $album = $this->normalizeAlbum($podcast);
        $album['type'] = 'podcast';

        return $album;
    }

    public function normalizeArtist(array $artist): array
    {
        $cover = $artist['cover']['uri'] ?? ($artist['coverUri'] ?? null);

        return [
            'id' => (string) ($artist['id'] ?? ''),
            'uid' => 'ya_artist_' . (string) ($artist['id'] ?? ''),
            'source' => 'yandex',
            'title' => (string) ($artist['name'] ?? ''),
            'name' => (string) ($artist['name'] ?? ''),
            'cover' => $this->coverUrl($cover, '400x400'),
            'coverSmall' => $this->coverUrl($cover, '200x200'),
            'genres' => array_values(array_map(
                static fn ($genre): string => is_array($genre)
                    ? (string) ($genre['name'] ?? '')
                    : (string) $genre,
                (array) ($artist['genres'] ?? [])
            )),
            'trackCount' => (int) ($artist['counts']['tracks'] ?? 0),
            'type' => 'artist',
        ];
    }

    private function coverUrl(?string $uri, string $size): ?string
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

    // ==================== Кэш ====================

    private function cacheFile(string $name): string
    {
        $dir = STORAGE_ROOT . DIRECTORY_SEPARATOR . 'cache'
            . DIRECTORY_SEPARATOR . 'yandex';

        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }

        return $dir . DIRECTORY_SEPARATOR . $name;
    }

    private function readCache(string $file, int $ttl): mixed
    {
        if (!is_file($file)) {
            return null;
        }

        $age = time() - (int) filemtime($file);

        if ($age > $ttl) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($file), true);

        return is_array($decoded) ? $decoded : null;
    }

    private function writeCache(string $file, array $data): void
    {
        @file_put_contents(
            $file,
            json_encode($data, JSON_UNESCAPED_UNICODE)
        );
    }
}
