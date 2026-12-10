<?php
declare(strict_types=1);

/**
 * Динамический sitemap.xml с абсолютными URL текущего окружения.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

session_write_close();

// Тот же базовый URL, что и в index.php: учитывает X-Forwarded-Proto/SSL.
$baseUrl = appBaseUrl();

header('Content-Type: application/xml; charset=utf-8');

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
    <url>
        <loc><?= htmlspecialchars($baseUrl, ENT_XML1 | ENT_QUOTES, 'UTF-8') ?></loc>
        <changefreq>daily</changefreq>
        <priority>1.0</priority>
    </url>
    <url>
        <loc><?= htmlspecialchars($baseUrl . 'index.php', ENT_XML1 | ENT_QUOTES, 'UTF-8') ?></loc>
        <changefreq>daily</changefreq>
        <priority>0.9</priority>
    </url>
    <url>
        <loc><?= htmlspecialchars($baseUrl . 'podcasts', ENT_XML1 | ENT_QUOTES, 'UTF-8') ?></loc>
        <changefreq>weekly</changefreq>
        <priority>0.7</priority>
    </url>
    <url>
        <loc><?= htmlspecialchars($baseUrl . 'playlists', ENT_XML1 | ENT_QUOTES, 'UTF-8') ?></loc>
        <changefreq>weekly</changefreq>
        <priority>0.6</priority>
    </url>
</urlset>
