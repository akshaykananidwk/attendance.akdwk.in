<?php
/** Shared header/footer for public pages (privacy, terms, 404). */
function public_page_start(mysqli $conn, string $title, string $description, string $path, string $current = '', bool $index = true): void
{
    $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $r = public_root();
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<title>' . $e($title) . '</title>' . site_seo_head($conn, $title, $description, $path, $index)
        . '<link rel="stylesheet" href="' . $r . 'assets/css/public.css?v=' . app_asset_version('assets/css/public.css') . '">' . app_pwa_head($r) . '</head><body>'
        . '<a href="#main" class="visually-hidden-focusable" style="position:absolute;left:-999px">Skip to content</a>'
        . '<header class="p-top"><div class="in"><a class="p-brand" href="' . $r . 'login.php"><img src="' . $r . 'assets/icons/icon-192.png" alt="' . $e(app_brand()) . ' logo" width="36" height="36">' . $e(app_brand()) . '</a>'
        . '<nav aria-label="Main"><a href="' . $r . 'login.php">Login</a><a href="' . $r . 'privacy.php"' . ($current === 'privacy' ? ' aria-current="page"' : '') . '>Privacy</a><a href="' . $r . 'terms.php"' . ($current === 'terms' ? ' aria-current="page"' : '') . '>Terms</a></nav></div></header>'
        . '<main class="p-doc" id="main">';
}

function public_page_end(mysqli $conn): void
{
    $r = public_root();
    echo '</main><footer class="p-foot">© ' . date('Y') . ' ' . htmlspecialchars(app_brand()) . ' · <a href="' . $r . 'privacy.php">Privacy Policy</a> · <a href="' . $r . 'terms.php">Terms &amp; Conditions</a> · <a href="#" onclick="window.akdwkConsent&&akdwkConsent.open();return false;">Cookie settings</a></footer>'
        . site_consent_and_analytics($conn, $r) . '</body></html>';
}

/** Web path of the app root ("/" or "/sub/"), safe for pages served as ErrorDocument from any folder. */
function public_root(): string
{
    $d = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');

    return $d . '/';
}
