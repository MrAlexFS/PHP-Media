<?php
declare(strict_types=1);

/**
 * Динамический robots.txt.
 *
 * Базовый URL берётся из appBaseUrl(), поэтому один и тот же файл
 * корректно работает на localhost, в подкаталоге и на внешнем HTTPS-домене.
 */
require_once dirname(__DIR__) . '/app/helpers.php';

$baseUrl = rtrim(appBaseUrl(), '/');
$sitemapUrl = $baseUrl . '/sitemap.xml';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=3600');
header('X-Content-Type-Options: nosniff');
?>
User-agent: *
# Публичные разделы
Allow: /
Allow: /search
Allow: /podcasts
Allow: /artist/
Allow: /album/
Allow: /studio/collection/
Allow: /sitemap.xml
Allow: /robots.txt

# Служебные каталоги и исходники
Disallow: /app/
Disallow: /storage/
Disallow: /tools/
Disallow: /vendor/
Disallow: /.git/
Disallow: /admin/
Disallow: /api/
Disallow: /api.php

# Приватные разделы SPA
Disallow: /login.php
Disallow: /register.php
Disallow: /settings
Disallow: /profile
Disallow: /studio
Disallow: /history
Disallow: /favorites
Disallow: /collection/
Disallow: /queue
Disallow: /playlists
Disallow: /playlist/
Disallow: /notifications
Disallow: /user/
Disallow: /wave

# Аудио, обложки и служебные обработчики
Disallow: /download.php
Disallow: /stream.php
Disallow: /stream_local.php
Disallow: /stream_remote.php
Disallow: /studio_audio.php
Disallow: /studio_media.php
Disallow: /cover.php
Disallow: /avatar.php
Disallow: /profile_banner.php
Disallow: /playlist_cover.php
Disallow: /audio.php

# Не индексировать параметры аналитики и поисковые дубли
Disallow: /*?utm_
Disallow: /*?yclid=
Disallow: /*?gclid=
Disallow: /*?fbclid=

# Яндекс: склеивать страницы с рекламными параметрами
Clean-param: utm_source&utm_medium&utm_campaign&utm_term&utm_content&yclid&gclid&fbclid

Sitemap: <?= htmlspecialchars($sitemapUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
<?= "\n" ?>