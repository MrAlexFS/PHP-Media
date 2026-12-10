<?php
declare(strict_types=1);

require_once __DIR__ . '/../source_settings.php';

/**
 * Резервный резолвер yt-dlp.
 * Запускается локально и только при наличии прокси использует его.
 */
class YtDlpService
{
    private string $binary;
    private string $proxy;
    private string $lastError = '';

    public function __construct()
    {
        $this->binary = (string) (sourceSetting('ytdlp_path', dirname(__DIR__, 2) . '/bin/yt-dlp.exe') ?? '');
        $this->proxy = (string) (sourceSetting('proxy_url', '') ?? '');

        sourceCacheDir('resolved');
    }

    public function isConfigured(): bool
    {
        return $this->binary !== '' && is_file($this->binary);
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    public function resolve(string $artist, string $title, int $targetDuration = 0): ?array
    {
        $artist = trim($artist);
        $title = trim($title);

        if ($title === '' || !$this->isConfigured()) {
            $this->lastError = 'yt-dlp не найден.';
            return null;
        }

        $query = trim($artist . ' - ' . $title . ' Official Audio');
        $key = sha1(mb_strtolower($query) . '|' . $targetDuration);
        $cacheName = 'yt-' . $key . '.json';
        $cached = sourceCacheRead('resolved', $cacheName, 10800);

        if (is_array($cached) && !empty($cached['url'])) {
            return $cached;
        }

        $args = [
            $this->binary,
            '--no-playlist',
            '-f',
            'bestaudio[ext=m4a]/bestaudio',
            '-g',
            '--no-warnings',
            '--socket-timeout',
            '15',
        ];

        if ($this->proxy !== '') {
            $args[] = '--proxy';
            $args[] = $this->proxy;
        }

        $args[] = 'ytsearch1:' . $query;

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($args, $descriptors, $pipes);

        if (!is_resource($process)) {
            $this->lastError = 'Не удалось запустить yt-dlp.';
            return null;
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $started = microtime(true);

        while (true) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($process);

            if (!$status['running']) {
                break;
            }

            if ((microtime(true) - $started) > 20) {
                proc_terminate($process);
                $this->lastError = 'yt-dlp не ответил за 20 секунд.';
                break;
            }

            usleep(120000);
        }

        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $lines = preg_split('/\R+/', trim($stdout)) ?: [];
        $url = '';

        foreach (array_reverse($lines) as $line) {
            $line = trim($line);

            if (preg_match('#^https?://#i', $line)) {
                $url = $line;
                break;
            }
        }

        if ($url === '') {
            $this->lastError = trim($stderr) !== ''
                ? trim($stderr)
                : 'yt-dlp не вернул ссылку.';
            return null;
        }

        $result = [
            'url' => $url,
            'title' => $title,
            'artist' => $artist,
            'duration' => $targetDuration,
            'provider' => 'yt-dlp',
        ];

        sourceCacheWrite('resolved', $cacheName, $result);

        return $result;
    }
}
