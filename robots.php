<?php
/** /robots.txt (rewritten here by .htaccess): only public pages may be crawled. */
require_once __DIR__ . '/includes/app_config.php';
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=86400');
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$base = rtrim((string) (app_config()['app_url'] ?? ''), '/') ?: (($https ? 'https' : 'http') . '://' . preg_replace('/[^A-Za-z0-9.\-:]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost')));
echo "User-agent: *\n";
foreach (['/admin/', '/install/', '/storage/', '/includes/', '/database/', '/uploads/', '/staff_', '/attendance_action.php', '/captcha.php', '/health.php', '/backup', '/download_backup.php', '/db_exporter.php', '/webhook.php', '/process_manual_time.php', '/logout.php', '/forgot_password.php', '/manifest.php', '/sw.js'] as $p) {
    echo "Disallow: $p\n";
}
echo "Allow: /login.php\nAllow: /privacy.php\nAllow: /terms.php\nAllow: /assets/\n\nSitemap: $base/sitemap.xml\n";
