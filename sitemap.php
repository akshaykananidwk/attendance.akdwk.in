<?php
/** /sitemap.xml (rewritten here by .htaccess): the public pages only. */
require_once __DIR__ . '/includes/app_config.php';
header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=86400');
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$base = rtrim((string) (app_config()['app_url'] ?? ''), '/') ?: (($https ? 'https' : 'http') . '://' . preg_replace('/[^A-Za-z0-9.\-:]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost')));
$pages = [['/login.php', 'login.php', '1.0', 'monthly'], ['/privacy.php', 'privacy.php', '0.5', 'yearly'], ['/terms.php', 'terms.php', '0.5', 'yearly']];
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($pages as [$u, $f, $prio, $freq]) {
    $mod = is_file(__DIR__ . '/' . $f) ? date('Y-m-d', filemtime(__DIR__ . '/' . $f)) : date('Y-m-d');
    echo "  <url><loc>" . htmlspecialchars($base . $u, ENT_XML1) . "</loc><lastmod>$mod</lastmod><changefreq>$freq</changefreq><priority>$prio</priority></url>\n";
}
echo "</urlset>\n";
