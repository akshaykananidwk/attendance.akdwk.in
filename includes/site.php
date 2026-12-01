<?php
/**
 * Public-site helpers: SEO/OG meta tags, analytics (consent-gated), cookie banner, Turnstile.
 * Private pages (admin/staff) are always noindex.
 */

function site_settings(?mysqli $conn = null): array
{
    static $s = null;
    if ($s !== null) {
        return $s;
    }
    $s = ['ga4_id' => '', 'gsc_verification' => '', 'turnstile_site_key' => '', 'turnstile_secret_enc' => '', 'site_description' => ''];
    if ($conn instanceof mysqli) {
        $r = @$conn->query('SELECT * FROM settings LIMIT 1');
        $row = $r ? $r->fetch_assoc() : null;
        foreach ($s as $k => $v) {
            if ($row && isset($row[$k]) && $row[$k] !== null) {
                $s[$k] = (string) $row[$k];
            }
        }
    }

    return $s;
}

function site_base_url(): string
{
    $u = rtrim((string) (app_config()['app_url'] ?? ''), '/');
    if ($u !== '') {
        return $u;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));

    return ($https ? 'https' : 'http') . '://' . $host;
}

/** <head> SEO block for a public page. $path like '/login.php'. */
function site_seo_head(mysqli $conn, string $title, string $description, string $path, bool $index = true): string
{
    $s = site_settings($conn);
    $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $url = site_base_url() . $path;
    $img = site_base_url() . '/assets/images/og-image.jpg';
    $desc = $description !== '' ? $description : ($s['site_description'] ?: 'Attendance, salary and staff management system.');
    $out = '<meta name="description" content="' . $e($desc) . '">'
        . '<link rel="canonical" href="' . $e($url) . '">'
        . '<meta name="robots" content="' . ($index ? 'index, follow' : 'noindex, nofollow') . '">'
        . '<meta property="og:type" content="website"><meta property="og:site_name" content="' . $e(app_brand()) . '">'
        . '<meta property="og:title" content="' . $e($title) . '"><meta property="og:description" content="' . $e($desc) . '">'
        . '<meta property="og:url" content="' . $e($url) . '"><meta property="og:image" content="' . $e($img) . '">'
        . '<meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:image:alt" content="' . $e(app_brand()) . ' — Attendance &amp; Payroll System">'
        . '<meta property="og:locale" content="en_IN">'
        . '<meta name="twitter:card" content="summary_large_image"><meta name="twitter:title" content="' . $e($title) . '"><meta name="twitter:description" content="' . $e($desc) . '"><meta name="twitter:image" content="' . $e($img) . '">';
    if ($s['gsc_verification'] !== '') {
        $out .= '<meta name="google-site-verification" content="' . $e($s['gsc_verification']) . '">';
    }

    return $out;
}

/** Cookie banner + consent-gated GA4 loader (call before </body> on every page). */
function site_consent_and_analytics(?mysqli $conn, string $base = ''): string
{
    $s = site_settings($conn);
    $ga = preg_match('/^G-[A-Z0-9]{4,15}$/', $s['ga4_id']) ? $s['ga4_id'] : '';

    return '<script src="' . $base . 'assets/js/consent.js?v=' . app_asset_version('assets/js/consent.js') . '" data-ga="' . htmlspecialchars($ga, ENT_QUOTES) . '" data-privacy="' . $base . 'privacy.php" defer></script>'
        . ($ga !== '' ? '' : '');
}

/* --------------------------------------------------- Cloudflare Turnstile (optional) */

function turnstile_enabled(mysqli $conn): bool
{
    $s = site_settings($conn);

    return $s['turnstile_site_key'] !== '' && $s['turnstile_secret_enc'] !== '';
}

/** Turnstile widget when configured, otherwise the built-in image CAPTCHA. */
function spam_check_html(mysqli $conn, string $form, string $base = '', string $sess = ''): string
{
    if (turnstile_enabled($conn)) {
        return '<div class="my-2"><div class="cf-turnstile" data-sitekey="' . htmlspecialchars(site_settings($conn)['turnstile_site_key'], ENT_QUOTES) . '" data-theme="auto"></div></div>'
            . '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>';
    }

    return captcha_html($form, $base, $sess);
}

function spam_check_verify(mysqli $conn, string $form): bool
{
    if (!turnstile_enabled($conn)) {
        return captcha_verify($form, $_POST['captcha'] ?? '');
    }
    $token = (string) ($_POST['cf-turnstile-response'] ?? '');
    if ($token === '') {
        return false;
    }
    $secret = (string) app_decrypt(site_settings($conn)['turnstile_secret_enc']);
    $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
        CURLOPT_POSTFIELDS => http_build_query(['secret' => $secret, 'response' => $token, 'remoteip' => get_request_ip()])]);
    $res = curl_exec($ch);
    curl_close($ch);
    if ($res === false) {
        // Server cannot reach Cloudflare (outage / firewall). The image CAPTCHA is not on the form, so failing here
        // would lock every real user out. Accept a widget-issued token; honeypot + rate limits still apply.
        error_log('Turnstile siteverify unreachable for form ' . $form . ' — accepted token without verification');

        return strlen($token) >= 20;
    }
    $j = json_decode((string) $res, true);

    return !empty($j['success']);
}
