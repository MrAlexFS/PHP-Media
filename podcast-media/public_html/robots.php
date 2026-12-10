<?php
declare(strict_types=1);

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=3600');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
$scheme = $https ? 'https' : 'http';
$host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
$base = $host !== '' ? $scheme . '://' . $host : '';
?>
User-agent: *
Allow: /
Disallow: /api/
Disallow: /admin/
Disallow: /stream.php
Disallow: /stream_remote.php
Disallow: /cover.php
Disallow: /avatar.php
Disallow: /download.php
Disallow: /settings.php
Disallow: /queue
Disallow: /user/

Sitemap: <?= htmlspecialchars($base, ENT_QUOTES, 'UTF-8') ?>/sitemap.php
