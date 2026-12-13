<?php
declare(strict_types=1);

/**
 * Единая нормализация внешних треков и построение URL для их потока.
 * Сами метаданные хранятся в playlist_external_tracks/favorites,
 * поэтому локальная таблица tracks для внешнего каталога не требуется.
 */
final class TrackCatalogService
{
    private const SOURCES = ['yandex', 'spotify', 'vk', 'studio'];

    public function externalPayload(array $data): ?array
    {
        $source = strtolower(trim((string) ($data['source'] ?? '')));
        $externalId = mb_substr(trim((string) ($data['external_id'] ?? '')), 0, 64);

        if (!in_array($source, self::SOURCES, true)
            || $externalId === ''
            || preg_match('/\A[A-Za-z0-9:_-]{1,64}\z/', $externalId) !== 1
        ) {
            return null;
        }

        return [
            'source' => $source,
            'external_id' => $externalId,
            'title' => mb_substr(trim((string) ($data['title'] ?? '')), 0, 200),
            'artist' => mb_substr(trim((string) ($data['artist'] ?? $data['author'] ?? '')), 0, 200),
            'album' => mb_substr(trim((string) ($data['album'] ?? '')), 0, 200),
            'duration' => max(0, (int) ($data['duration'] ?? 0)),
            'cover' => mb_substr(trim((string) ($data['cover'] ?? $data['cover_url'] ?? '')), 0, 500),
        ];
    }

    /**
     * Разбирает внешний идентификатор, если клиент прислал его в track_id
     * вместо объекта source/external_id (например, spotify:track:...).
     */
    public function externalFromTrackId(string $raw): ?array
    {
        $raw = trim($raw);

        if (preg_match('/\A(?:spotify:track:|spotify:|sp_)([A-Za-z0-9]{10,40})\z/', $raw, $m)) {
            return ['source' => 'spotify', 'external_id' => $m[1]];
        }

        if (preg_match('/\A(?:yandex:|ya_)(\d+)\z/', $raw, $m)) {
            return ['source' => 'yandex', 'external_id' => $m[1]];
        }

        if (preg_match('/\A(?:vk:|vk_)(-?\d+_\d+)\z/', $raw, $m)) {
            return ['source' => 'vk', 'external_id' => $m[1]];
        }

        return null;
    }

    public function streamUrl(string $source, string $externalId, string $title, string $artist, int $duration): string
    {
        if ($source === 'studio') {
            return 'studio_audio.php?id=' . rawurlencode($externalId);
        }

        $query = ['source' => $source];

        if ($source === 'vk' && str_contains($externalId, '_')) {
            [$ownerId, $audioId] = explode('_', $externalId, 2);
            $query['id'] = $audioId;
            $query['owner_id'] = $ownerId;
        } else {
            $query['id'] = $externalId;
        }

        $query += [
            'title' => $title,
            'artist' => $artist,
            'duration' => $duration,
        ];

        return 'stream_remote.php?' . http_build_query($query);
    }
}
