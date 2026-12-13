<?php
declare(strict_types=1);

final class StudioMediaService
{
    private const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    public function dir(string $type): string
    {
        $map = [
            'avatar' => 'studio-avatars',
            'banner' => 'studio-banners',
            'cover' => 'studio-covers',
            'audio' => 'studio-audio',
            'audio_backup' => 'studio-audio-backup',
        ];
        $dir = STORAGE_ROOT . DIRECTORY_SEPARATOR . ($map[$type] ?? 'studio');

        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }

    public function saveImageData(string $dataUri, int $userId, string $type): ?string
    {
        if (!preg_match('/\Adata:image\/(jpeg|png|webp);base64,([A-Za-z0-9+\/=\s]+)\z/', $dataUri, $m)) {
            return null;
        }

        $binary = base64_decode(preg_replace('/\s+/', '', $m[2]) ?: '', true);

        if ($binary === false || $binary === '' || strlen($binary) > self::MAX_IMAGE_BYTES) {
            return null;
        }

        $extension = $m[1] === 'jpeg' ? 'jpg' : $m[1];
        $fileName = $type . '-' . $userId . '-' . bin2hex(random_bytes(6)) . '.' . $extension;
        $path = $this->dir($type) . DIRECTORY_SEPARATOR . $fileName;

        return file_put_contents($path, $binary, LOCK_EX) === false ? null : $fileName;
    }

    public function saveAudio(array $file, int $userId): array
    {
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return [null, null, 0, null];
        }

        $size = (int) ($file['size'] ?? 0);

        if ($size <= 0 || $size > 100 * 1024 * 1024 || !is_uploaded_file((string) $file['tmp_name'])) {
            return [null, null, 0, 'Аудиофайл должен быть не больше 100 МБ.'];
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file((string) $file['tmp_name']);
        $allowed = [
            'audio/mpeg' => 'mp3',
            'audio/mp3' => 'mp3',
            'audio/wav' => 'wav',
            'audio/x-wav' => 'wav',
            'audio/ogg' => 'ogg',
            'audio/mp4' => 'm4a',
            'audio/x-m4a' => 'm4a',
        ];

        if (!isset($allowed[$mime])) {
            return [null, null, 0, 'Разрешены MP3, WAV, OGG и M4A.'];
        }

        $fileName = 'audio-' . $userId . '-' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
        $path = $this->dir('audio') . DIRECTORY_SEPARATOR . $fileName;

        if (!move_uploaded_file((string) $file['tmp_name'], $path)) {
            return [null, null, 0, 'Не удалось сохранить аудио.'];
        }

        // Вторая копия защищает от случайной очистки рабочего каталога.
        @copy($path, $this->dir('audio_backup') . DIRECTORY_SEPARATOR . $fileName);

        return [$fileName, $mime, $size, null];
    }

    public function delete(?string $fileName, string $type): void
    {
        if ($fileName === null || $fileName === '') return;
        $path = $this->dir($type) . DIRECTORY_SEPARATOR . basename($fileName);
        if (is_file($path)) @unlink($path);
        if ($type === 'audio') {
            $backup = $this->dir('audio_backup') . DIRECTORY_SEPARATOR . basename($fileName);
            if (is_file($backup)) @unlink($backup);
        }
    }

    /**
     * Длительность аудио в секундах через ffprobe (если доступен).
     */
    public function durationSeconds(string $fileName): int
    {
        $path = $this->dir('audio') . DIRECTORY_SEPARATOR . basename($fileName);

        if (!is_file($path)) {
            $path = $this->dir('audio_backup') . DIRECTORY_SEPARATOR . basename($fileName);
        }

        if (!is_file($path) || !function_exists('exec')) return 0;

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (in_array('exec', $disabled, true)) return 0;

        $probe = (string) (getenv('FFPROBE_PATH') ?: 'ffprobe');
        $command = escapeshellarg($probe)
            . ' -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 '
            . escapeshellarg($path) . ' 2>&1';

        $output = [];
        $code = 0;
        @exec($command, $output, $code);

        if ($code !== 0 || $output === []) return 0;

        return max(0, (int) round((float) trim((string) $output[0])));
    }
}
