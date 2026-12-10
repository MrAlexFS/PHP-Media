<?php
declare(strict_types=1);

require_once __DIR__ . '/../source_settings.php';
require_once __DIR__ . '/YandexMusicService.php';
require_once __DIR__ . '/VkMusicService.php';
require_once __DIR__ . '/YtDlpService.php';

/**
 * Каскадный резолвер звука:
 * основной источник → Яндекс → VK → yt-dlp.
 *
 * Прокси используется только внутри YtDlpService. Яндекс и VK — direct.
 */
class AudioResolverService
{
    private YandexMusicService $yandex;
    private VkMusicService $vk;
    private YtDlpService $ytdlp;
    private string $lastError = '';

    public function __construct()
    {
        $this->yandex = new YandexMusicService();
        $this->vk = new VkMusicService();
        $this->ytdlp = new YtDlpService();

        sourceCacheDir('resolved');
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    /**
     * @param array{source?:string,id?:string,owner_id?:string,title?:string,artist?:string,duration?:int} $meta
     * @return array{url:string,provider:string,content_type:string}|null
     */
    public function resolve(array $meta, bool $force = false): ?array
    {
        $source = strtolower((string) ($meta['source'] ?? 'yandex'));
        $id = trim((string) ($meta['id'] ?? ''));
        $ownerId = trim((string) ($meta['owner_id'] ?? ''));
        $title = trim((string) ($meta['title'] ?? ''));
        $artist = trim((string) ($meta['artist'] ?? ''));
        $targetDuration = max(0, (int) ($meta['duration'] ?? 0));

        if ($source === 'yandex' && preg_match('/^\d+$/', $id)) {
            $info = $this->yandex->streamInfo($id, $force);

            if ($info !== null && !empty($info['url'])) {
                return $this->result((string) $info['url'], 'yandex', (int) ($info['size'] ?? 0));
            }
        }

        if ($source === 'vk' && $ownerId !== '' && $id !== '') {
            $info = $this->vk->streamInfo($ownerId, $id);

            if ($info !== null && !empty($info['url'])
                && !str_contains((string) $info['url'], '.m3u8')) {
                return $this->result((string) $info['url'], 'vk', 0);
            }
        }

        if ($title !== '' && $artist !== '') {
            $cacheKey = 'resolved-' . sha1(
                mb_strtolower($source . '|' . $id . '|' . $artist . '|' . $title . '|' . $targetDuration)
            ) . '.json';

            if (!$force) {
                $cached = sourceCacheRead('resolved', $cacheKey, 10800);

                if (is_array($cached) && !empty($cached['url'])) {
                    return $this->result(
                        (string) $cached['url'],
                        (string) ($cached['provider'] ?? 'cache')
                    );
                }
            }

            // 1. Яндекс по точным метаданным.
            $yandexResult = $this->yandex->search($artist . ' ' . $title, 0);
            $yandexTrack = $this->pickTrack($yandexResult['tracks'] ?? [], $targetDuration);

            if ($yandexTrack !== null) {
                $info = $this->yandex->streamInfo((string) $yandexTrack['trackId']);

                if ($info !== null && !empty($info['url'])) {
                    return $this->remember($cacheKey, (string) $info['url'], 'yandex', $artist, $title);
                }
            }

            // 2. VK по точным метаданным.
            if ($this->vk->isConfigured() && !$this->vk->isBlocked()) {
                $vkResult = $this->vk->search($artist . ' ' . $title, 15);
                $vkTrack = $this->pickTrack($vkResult['tracks'] ?? [], $targetDuration);

                if ($vkTrack !== null) {
                    $info = $this->vk->streamInfo(
                        (string) ($vkTrack['ownerId'] ?? ''),
                        (string) ($vkTrack['trackId'] ?? '')
                    );

                    if ($info !== null && !empty($info['url'])
                        && !str_contains((string) $info['url'], '.m3u8')) {
                        return $this->remember($cacheKey, (string) $info['url'], 'vk', $artist, $title);
                    }
                }
            }

            // 3. yt-dlp — только этот шаг идёт через прокси.
            $resolved = $this->ytdlp->resolve($artist, $title, $targetDuration);

            if ($resolved !== null && !empty($resolved['url'])) {
                return $this->remember($cacheKey, (string) $resolved['url'], 'yt-dlp', $artist, $title);
            }

            $this->lastError = $this->ytdlp->getLastError();
        }

        return null;
    }

    private function pickTrack(array $tracks, int $targetDuration): ?array
    {
        foreach ($tracks as $track) {
            if (!is_array($track)) {
                continue;
            }

            $duration = (int) ($track['duration'] ?? 0);

            if ($targetDuration <= 0
                || abs($duration - $targetDuration) <= 4) {
                return $track;
            }
        }

        return null;
    }

    private function remember(
        string $cacheKey,
        string $url,
        string $provider,
        string $artist,
        string $title
    ): array {
        sourceCacheWrite('resolved', $cacheKey, [
            'url' => $url,
            'provider' => $provider,
            'artist' => $artist,
            'title' => $title,
            'resolved_at' => time(),
        ]);

        return $this->result($url, $provider);
    }

    private function result(string $url, string $provider, int $size = 0): array
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));

        $contentType = 'audio/mpeg';

        if (str_ends_with($path, '.m4a') || str_ends_with($path, '.mp4')) {
            $contentType = 'audio/mp4';
        } elseif (str_ends_with($path, '.ogg')) {
            $contentType = 'audio/ogg';
        } elseif (str_ends_with($path, '.webm')) {
            $contentType = 'audio/webm';
        }

        return [
            'url' => $url,
            'provider' => $provider,
            'content_type' => $contentType,
            'size' => $size,
        ];
    }
}
