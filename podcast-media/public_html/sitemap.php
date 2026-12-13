<?php
declare(strict_types=1);

/**
 * Динамический sitemap.xml.
 *
 * Содержит только публичные страницы и одобренные коллекции студий.
 * Приватные плейлисты, профили, историю и служебные обработчики не включает.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

session_write_close();
// Sitemap — публичный ресурс; сессионную cookie не выдаём.
header_remove('Set-Cookie');

$baseUrl = rtrim(appBaseUrl(), '/') . '/';

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');
header('X-Content-Type-Options: nosniff');

$urls = [
    ['loc' => $baseUrl, 'changefreq' => 'daily', 'priority' => '1.0'],
    ['loc' => $baseUrl . 'search', 'changefreq' => 'weekly', 'priority' => '0.8'],
    ['loc' => $baseUrl . 'podcasts', 'changefreq' => 'weekly', 'priority' => '0.7'],
];

try {
    $stmt = $pdo->query(
        "SELECT id, reviewed_at, created_at
         FROM studio_submissions
         WHERE status = 'approved'
           AND kind IN ('album', 'playlist')
         ORDER BY COALESCE(reviewed_at, created_at) DESC
         LIMIT 5000"
    );

    foreach ($stmt->fetchAll() as $row) {
        $lastmod = (string) ($row['reviewed_at'] ?: $row['created_at'] ?: '');
        $urls[] = [
            'loc' => $baseUrl . 'studio/collection/' . (int) $row['id'],
            'changefreq' => 'weekly',
            'priority' => '0.6',
            'lastmod' => $lastmod !== '' ? date('Y-m-d', strtotime($lastmod)) : '',
        ];
    }
} catch (Throwable $e) {
    // Sitemap не должен отдавать 500 из-за временной ошибки БД.
    error_log('sitemap: ' . $e->getMessage());
}

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
<?php foreach ($urls as $item): ?>
    <url>
        <loc><?= htmlspecialchars($item['loc'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></loc>
<?php if (!empty($item['lastmod'])): ?>
        <lastmod><?= htmlspecialchars($item['lastmod'], ENT_XML1 | ENT_QUOTES, 'UTF-8') ?></lastmod>
<?php endif; ?>
        <changefreq><?= htmlspecialchars($item['changefreq'], ENT_XML1 | ENT_QUOTES, 'UTF-8') ?></changefreq>
        <priority><?= htmlspecialchars($item['priority'], ENT_XML1 | ENT_QUOTES, 'UTF-8') ?></priority>
    </url>
<?php endforeach; ?>
</urlset>
