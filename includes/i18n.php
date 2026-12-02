<?php
/**
 * Languages: the site is written in English; each user can switch to Gujarati or Hindi.
 *
 * - t('English text', ['n' => 3]) translates a sentence (with {n} placeholders) in PHP code.
 * - For everything else a page-wide translator replaces exact English text (headings, buttons,
 *   labels, menu items, placeholders, titles) using lang/<code>.php just before the page is sent.
 *   Scripts, styles and typed-in user text (<textarea>) are never changed; English users skip it.
 * Choice is stored on the user (users.lang) and in a cookie for the login / registration pages.
 */

function i18n_langs(): array
{
    return ['en' => 'English', 'gu' => 'ગુજરાતી', 'hi' => 'हिंदी'];
}

function i18n_lang(): string
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $l = (string) ($_SESSION['lang'] ?? ($_COOKIE['akdwk_lang'] ?? 'en'));

    return $cache = isset(i18n_langs()[$l]) ? $l : 'en';
}

function i18n_dict(?string $lang = null): array
{
    static $d = [];
    $lang = $lang ?? i18n_lang();
    if ($lang === 'en') {
        return [];
    }
    if (!isset($d[$lang])) {
        // lang/strings.php: 'English text' => ['ગુજરાતી', 'हिंदी']
        static $all = null;
        if ($all === null) {
            $f = dirname(__DIR__) . '/lang/strings.php';
            $all = is_file($f) ? (include $f) : [];
            $all = is_array($all) ? $all : [];
        }
        $col = ['gu' => 0, 'hi' => 1][$lang] ?? null;
        $d[$lang] = [];
        foreach ($all as $k => $v) {
            if ($col !== null && isset($v[$col]) && $v[$col] !== '') {
                $d[$lang][i18n_key((string) $k)] = (string) $v[$col];
            }
        }
    }

    return $d[$lang];
}

function i18n_key(string $s): string
{
    return trim(preg_replace('/\s+/u', ' ', html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}

/** After login: use the language saved on the account; if none yet, save the one chosen on the login page. */
function i18n_on_login(mysqli $conn, int $userId): void
{
    if (!db_column_exists($conn, 'users', 'lang')) {
        return;
    }
    $st = $conn->prepare('SELECT lang FROM users WHERE id = ?');
    $st->bind_param('i', $userId);
    $st->execute();
    $saved = (string) ($st->get_result()->fetch_row()[0] ?? '');
    $st->close();
    if (isset(i18n_langs()[$saved])) {
        $_SESSION['lang'] = $saved;
    } else {
        $l = (string) ($_COOKIE['akdwk_lang'] ?? 'en');
        $l = isset(i18n_langs()[$l]) ? $l : 'en';
        $_SESSION['lang'] = $l;
        $st = $conn->prepare('UPDATE users SET lang = ? WHERE id = ?');
        $st->bind_param('si', $l, $userId);
        $st->execute();
        $st->close();
    }
}

/** Translate one English sentence; {name} placeholders are filled from $vars. */
function t(string $en, array $vars = []): string
{
    $s = i18n_dict()[i18n_key($en)] ?? $en;
    foreach ($vars as $k => $v) {
        $s = str_replace('{' . $k . '}', (string) $v, $s);
    }

    return $s;
}

/** Escaped t() for HTML output. */
function te(string $en, array $vars = []): string
{
    return htmlspecialchars(t($en, $vars), ENT_QUOTES, 'UTF-8');
}

/** Small dictionary for the site's JavaScript (window.__t). */
function i18n_js(): string
{
    $lang = i18n_lang();
    $keys = [
        'We use cookies.', 'Essential cookies keep you signed in and protect the site.', 'With your permission we also use analytics cookies to improve the app.',
        'Privacy & Cookie Policy', 'Only necessary', 'Accept all',
        'Install the app', 'Install app', 'Later', 'Open it straight from your home screen — fast and easy.', 'Tap the Share ⬆︎ button below', 'Choose "Add to Home Screen" ➕', 'Tap Add',
        'This trip was ended on the server.', 'Location is blocked. Allow location for this site in phone settings, then try again.', 'Could not start.', 'Could not end the trip.', 'This phone/browser does not give GPS location.',
        'Please say or type where you are going.', 'Getting location…', 'Start trip', 'Trip started. Have a safe ride! 🏍', 'End this trip now?', 'Saving…',
        'End trip — reached', 'Cancel this trip? No km will be counted.', 'Trip cancelled.', 'Waiting for GPS…', 'GPS good', 'GPS ok', 'GPS weak — go in open sky',
        'point(s) waiting to send', 'Location is blocked. Allow location for this site in phone settings, then reload.', 'Searching GPS… go in open sky.',
        'Listening… say the place', 'Check the text, then press Start', 'Could not hear clearly — try again or type.', 'Microphone is blocked — allow it or type.',
        'Voice is not supported on this browser — please type. (Use Chrome.)', 'Trip saved:', 'added to this month.', 'Network problem. Try again.',
        'No network. Your route is saved on the phone — press End again when you have signal.', 'Sending… please wait', 'Uploading…', 'Passwords do not match',
        'A file is bigger than 10 MB. Please choose a smaller photo.', 'Link copied',
    ];
    $d = i18n_dict($lang);
    $out = [];
    foreach ($keys as $k) {
        if (isset($d[i18n_key($k)])) {
            $out[$k] = $d[i18n_key($k)];
        }
    }

    return '<script>window.AKDWK_LANG=' . json_encode($lang) . ';window.AKDWK_I18N=' . json_encode($out, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';window.__t=function(s){return (window.AKDWK_I18N||{})[s]||s;};</script>';
}

/** Speech-recognition language for the trip page etc. */
function i18n_speech_lang(): string
{
    return ['gu' => 'gu-IN', 'hi' => 'hi-IN'][i18n_lang()] ?? 'en-IN';
}

/** Language picker (links). $compact = small inline row for public pages. */
function i18n_picker(string $class = ''): string
{
    $cur = i18n_lang();
    $back = rawurlencode((string) ($_SERVER['REQUEST_URI'] ?? '/'));
    $root = function_exists('app_relative_root') ? app_relative_root() : '';
    if ($root === '/' || $root === './') {
        $root = '';
    }
    $h = '<div class="i18n-pick ' . htmlspecialchars($class, ENT_QUOTES) . '" role="group" aria-label="Language">';
    foreach (i18n_langs() as $code => $name) {
        $h .= '<a href="' . $root . 'lang.php?l=' . $code . '&amp;r=' . $back . '" lang="' . $code . '" hreflang="' . $code . '"'
            . ($code === $cur ? ' class="on" aria-current="true"' : '') . '>' . htmlspecialchars($name) . '</a>';
    }

    return $h . '</div>';
}

/** Globe button + dropdown for the staff / admin top bar. */
function i18n_topbar_menu(): string
{
    $cur = i18n_lang();
    $back = rawurlencode((string) ($_SERVER['REQUEST_URI'] ?? '/'));
    $root = function_exists('app_relative_root') ? app_relative_root() : '';
    if ($root === '/' || $root === './') {
        $root = '';
    }
    $short = ['en' => 'EN', 'gu' => 'ગુ', 'hi' => 'हि'][$cur];
    $h = '<div class="dropdown"><button class="ui-icon-btn" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="Language" aria-label="Language">'
        . '<i class="bi bi-translate"></i><span class="small fw-bold ms-1" lang="' . $cur . '">' . $short . '</span></button><ul class="dropdown-menu dropdown-menu-end shadow ui-lang-menu">';
    foreach (i18n_langs() as $code => $name) {
        $h .= '<li><a class="dropdown-item' . ($code === $cur ? ' on' : '') . '" lang="' . $code . '" href="' . $root . 'lang.php?l=' . $code . '&amp;r=' . $back . '">'
            . ($code === $cur ? '✓ ' : '') . htmlspecialchars($name) . '</a></li>';
    }

    return $h . '</ul></div>';
}

/* ------------------------------------------------------------------ page-wide translator */

function i18n_translate_attrs(string $tag, array $d): string
{
    return preg_replace_callback('/\b(placeholder|title|aria-label|alt)="([^"]*)"/i', static function ($m) use ($d) {
        $k = i18n_key($m[2]);
        if ($k === '' || !isset($d[$k])) {
            return $m[0];
        }

        return $m[1] . '="' . htmlspecialchars($d[$k], ENT_QUOTES, 'UTF-8') . '"';
    }, $tag) ?? $tag;
}

function i18n_translate_html(string $html, ?string $lang = null): string
{
    $d = i18n_dict($lang);
    if (!$d || $html === '' || stripos($html, '<') === false) {
        return $html;
    }
    $collect = is_file(APP_STORAGE . '/cache/i18n_collect');
    $miss = [];
    $parts = preg_split('~(<script\b.*?</script>|<style\b.*?</style>|<textarea\b.*?</textarea>|<!--.*?-->|<[^>]*>)~is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) {
        return $html;
    }
    $inTitle = false;
    foreach ($parts as $i => $p) {
        if ($p === '') {
            continue;
        }
        if ($p[0] === '<') {
            $low = strtolower(substr($p, 0, 9));
            if (str_starts_with($low, '<script') || str_starts_with($low, '<style') || str_starts_with($low, '<!--')) {
                continue;
            }
            if (str_starts_with($low, '<textarea')) {
                $end = strpos($p, '>');
                $parts[$i] = i18n_translate_attrs(substr($p, 0, $end + 1), $d) . substr($p, $end + 1);
                continue;
            }
            $inTitle = str_starts_with($low, '<title') ? true : (str_starts_with($low, '</title') ? false : $inTitle);
            if (preg_match('/\b(placeholder|title|aria-label|alt)="/i', $p)) {
                $parts[$i] = i18n_translate_attrs($p, $d);
            }
            continue;
        }
        $k = i18n_key($p);
        if ($k === '' || !preg_match('/\p{L}/u', $k)) {
            continue;
        }
        $tr = $d[$k] ?? null;
        if ($tr === null && $inTitle && str_contains($k, ' | ')) { // "Page | Brand"
            [$a, $b] = explode(' | ', $k, 2);
            $tr = isset($d[$a]) ? $d[$a] . ' | ' . $b : null;
        }
        if ($tr === null && preg_match('/^(.*?)(\s*[:*]+)$/u', $k, $mm) && isset($d[$mm[1]])) { // "Label *" / "Label:"
            $tr = $d[$mm[1]] . $mm[2];
        }
        if ($tr === null) {
            if ($collect && mb_strlen($k) < 300) {
                $miss[$k] = 1;
            }
            continue;
        }
        preg_match('/^\s*/u', $p, $lead);
        preg_match('/\s*$/u', $p, $trail);
        $parts[$i] = $lead[0] . htmlspecialchars($tr, ENT_NOQUOTES, 'UTF-8') . $trail[0];
    }
    if ($collect && $miss) {
        $f = APP_STORAGE . '/cache/i18n_missing.json';
        $all = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
        $page = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        foreach (array_keys($miss) as $k) {
            $all[$k] = $all[$k] ?? $page;
        }
        @file_put_contents($f, json_encode($all, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
    $out = implode('', $parts);
    // <html lang="en"> → chosen language (screen readers, fonts, browser translation)
    return preg_replace('/<html\b([^>]*)\blang="en"/i', '<html$1lang="' . ($lang ?? i18n_lang()) . '"', $out, 1) ?? $out;
}

/** Start the page translator (called from db.php for normal HTML pages). */
function i18n_start_buffer(): void
{
    if (PHP_SAPI === 'cli' || i18n_lang() === 'en') {
        return;
    }
    $skip = ['captcha.php', 'doc_file.php', 'download_backup.php', 'backup.php', 'backup_processor.php', 'db_exporter.php', 'admin_exports.php',
        'admin_backup.php', 'db_backup.php', 'admin_updates_api.php', 'admin_travel_api.php', 'travel_api.php', 'get_clients.php', 'sitemap.php', 'robots.php', 'manifest.php', 'health.php', 'webhook.php', 'lang.php'];
    if (in_array(basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')), $skip, true)) {
        return;
    }
    ob_start(static function (string $buf): string {
        foreach (headers_list() as $h) {
            if (stripos($h, 'content-type:') === 0 && stripos($h, 'text/html') === false) {
                return $buf; // JSON, files, images …
            }
        }

        return i18n_translate_html($buf);
    });
}
