<?php
declare(strict_types=1);

final class PlaylistCoverService
{
    private const MAX_BYTES = 3 * 1024 * 1024;

    private function dir(): string
    {
        $dir = STORAGE_ROOT . DIRECTORY_SEPARATOR . 'playlist-covers';

        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }

    public function saveDataUri(string $dataUri, int $playlistId): ?string
    {
        if (!preg_match('/\Adata:image\/(jpeg|png|webp);base64,([A-Za-z0-9+\/=\s]+)\z/', $dataUri, $m)) {
            return null;
        }

        $binary = base64_decode(preg_replace('/\s+/', '', $m[2]) ?: '', true);

        if ($binary === false || $binary === '' || strlen($binary) > self::MAX_BYTES) {
            return null;
        }

        $extension = $m[1] === 'jpeg' ? 'jpg' : $m[1];
        $fileName = 'playlist-' . $playlistId . '-' . bin2hex(random_bytes(6)) . '.' . $extension;
        $path = $this->dir() . DIRECTORY_SEPARATOR . $fileName;

        if (file_put_contents($path, $binary, LOCK_EX) === false) {
            return null;
        }

        return $fileName;
    }

    public function delete(?string $fileName): void
    {
        if ($fileName === null || $fileName === '') {
            return;
        }

        $path = $this->dir() . DIRECTORY_SEPARATOR . basename($fileName);

        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function url(?string $fileName, int $playlistId): string
    {
        if ($fileName === null || $fileName === '') {
            return '';
        }

        $path = $this->dir() . DIRECTORY_SEPARATOR . basename($fileName);
        $version = is_file($path) ? (int) @filemtime($path) : 0;

        return 'playlist_cover.php?id=' . $playlistId
            . ($version > 0 ? '&v=' . $version : '');
    }
}
