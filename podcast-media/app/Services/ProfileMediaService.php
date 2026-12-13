<?php
declare(strict_types=1);

final class ProfileMediaService
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    private function dir(string $type): string
    {
        $dir = $type === 'banner' ? PROFILE_BANNER_STORAGE_DIR : AVATAR_STORAGE_DIR;

        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        return $dir;
    }

    public function saveDataUri(string $dataUri, int $userId, string $type): ?string
    {
        if (!preg_match('/\Adata:image\/(jpeg|png|webp);base64,([A-Za-z0-9+\/=\s]+)\z/', $dataUri, $m)) {
            return null;
        }

        $binary = base64_decode(preg_replace('/\s+/', '', $m[2]) ?: '', true);

        if ($binary === false || $binary === '' || strlen($binary) > self::MAX_BYTES) {
            return null;
        }

        $extension = $m[1] === 'jpeg' ? 'jpg' : $m[1];
        $prefix = $type === 'banner' ? 'b' : 'u';
        $fileName = $prefix . $userId . '-' . bin2hex(random_bytes(8)) . '.' . $extension;
        $path = $this->dir($type) . DIRECTORY_SEPARATOR . $fileName;

        return file_put_contents($path, $binary, LOCK_EX) === false ? null : $fileName;
    }

    public function delete(?string $fileName, string $type): void
    {
        if ($fileName === null || $fileName === '') {
            return;
        }

        $path = $this->dir($type) . DIRECTORY_SEPARATOR . basename($fileName);

        if (is_file($path)) {
            @unlink($path);
        }
    }
}
