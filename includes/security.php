<?php
/**
 * Bot / brute-force protection helpers.
 *  - Self-hosted image CAPTCHA (no third-party service, no API keys): captcha_html(), captcha_verify()
 *  - Honeypot + minimum fill time for forms: honeypot_html(), honeypot_ok()
 *  - DB-backed attempt throttling: throttle_locked(), throttle_hit(), throttle_clear()
 * Captcha functions need only the PHP session (usable from the installer too).
 */

const CAPTCHA_TTL = 600;          // seconds a captcha stays valid
const CAPTCHA_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O, 1/I

function captcha_new(string $form): void
{
    $code = '';
    for ($i = 0; $i < 5; $i++) {
        $code .= CAPTCHA_CHARS[random_int(0, strlen(CAPTCHA_CHARS) - 1)];
    }
    $_SESSION['captcha'][$form] = ['code' => $code, 'at' => time(), 'tries' => 0];
}

/** Validate and consume (one-time). */
function captcha_verify(string $form, ?string $input): bool
{
    $c = $_SESSION['captcha'][$form] ?? null;
    unset($_SESSION['captcha'][$form]);           // never reusable, even when wrong
    if (!$c || time() - (int) $c['at'] > CAPTCHA_TTL) {
        return false;
    }
    $in = strtoupper(preg_replace('/\s+/', '', (string) $input));

    return $in !== '' && hash_equals((string) $c['code'], $in);
}

/** HTML block: image + refresh + input. $base = relative path to site root ('' or '../'). */
function captcha_html(string $form, string $base = '', string $sess = ''): string
{
    captcha_new($form);
    $f = htmlspecialchars($form, ENT_QUOTES, 'UTF-8');
    $q = 'captcha.php?f=' . rawurlencode($form) . ($sess !== '' ? '&s=' . rawurlencode($sess) : '');
    $src = $base . $q . '&t=' . time();

    return '<div class="captcha-box" style="margin:10px 0">'
        . '<label for="captcha_' . $f . '" style="display:block;font-weight:700;font-size:.86rem;margin-bottom:5px">Security check <span style="font-weight:400;opacity:.75">— type the characters</span></label>'
        . '<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">'
        . '<img src="' . $src . '" alt="Security code image" width="150" height="48" class="captcha-img" style="border-radius:10px;border:1px solid rgba(128,128,128,.35);background:#fff" data-base="' . htmlspecialchars($base . $q, ENT_QUOTES) . '" onerror="if(!this.dataset.svg){this.dataset.svg=1;this.dataset.base+=\'&amp;svg=1\';this.src=this.dataset.base+\'&amp;t=\'+Date.now();}">'
        . '<button type="button" class="captcha-refresh" aria-label="New code" title="New code" style="border:1px solid rgba(128,128,128,.4);background:transparent;color:inherit;border-radius:10px;width:42px;height:42px;font-size:1.1rem;cursor:pointer" onclick="var i=this.previousElementSibling;i.src=i.dataset.base+\'&amp;t=\'+Date.now();">&#x21bb;</button>'
        . '<input type="text" name="captcha" id="captcha_' . $f . '" required maxlength="8" autocomplete="off" autocapitalize="characters" spellcheck="false" inputmode="text" placeholder="Code" '
        . 'style="flex:1;min-width:110px;height:44px;border-radius:10px;padding:0 12px;font-size:1.05rem;letter-spacing:.2em;text-transform:uppercase;border:1px solid rgba(128,128,128,.45)" class="form-control">'
        . '</div></div>';
}

/** Draw the PNG for captcha.php (GD). Falls back to a noisy SVG when GD is missing. */
function captcha_render(string $form, bool $forceSvg = false): void
{
    $c = $_SESSION['captcha'][$form] ?? null;
    if (!$c) {
        captcha_new($form);
        $c = $_SESSION['captcha'][$form];
    } elseif (isset($_GET['t']) && (time() - (int) $c['at']) > 1 && !empty($_GET['r'])) {
        captcha_new($form);
        $c = $_SESSION['captcha'][$form];
    }
    $code = (string) $c['code'];
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Robots-Tag: noindex');
    if (!$forceSvg && function_exists('imagecreatetruecolor') && function_exists('imagepng')) {
        $w = 150;
        $h = 48;
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 246, 248, 255));
        for ($i = 0; $i < 7; $i++) {
            $col = imagecolorallocate($im, random_int(120, 200), random_int(120, 200), random_int(160, 230));
            imagesetthickness($im, random_int(1, 2));
            imageline($im, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), $col);
        }
        for ($i = 0; $i < 220; $i++) {
            imagesetpixel($im, random_int(0, $w - 1), random_int(0, $h - 1), imagecolorallocate($im, random_int(90, 200), random_int(90, 200), random_int(90, 220)));
        }
        // TrueType font if the host allows reading it (open_basedir often blocks /usr/share/fonts)
        $font = null;
        if (function_exists('imagettftext')) {
            foreach ([__DIR__ . '/../assets/fonts/captcha.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf'] as $ff) {
                if (@is_readable($ff)) {
                    $font = $ff;
                    break;
                }
            }
        }
        $x = 12;
        for ($i = 0; $i < strlen($code); $i++) {
            $col = imagecolorallocate($im, random_int(10, 70), random_int(20, 80), random_int(90, 170));
            $drawn = false;
            if ($font) {
                $drawn = (bool) @imagettftext($im, random_int(19, 23), random_int(-22, 22), $x, random_int(32, 40), $col, $font, $code[$i]);
            }
            if (!$drawn) {
                // built-in GD font, drawn small then scaled up 2.4x so it is easy to read
                $g = imagecreatetruecolor(10, 16);
                $bgc = imagecolorallocate($g, 246, 248, 255);
                imagefill($g, 0, 0, $bgc);
                imagecolortransparent($g, $bgc);
                imagestring($g, 5, 1, 0, $code[$i], imagecolorallocate($g, random_int(10, 70), random_int(20, 80), random_int(90, 170)));
                imagecopyresampled($im, $g, $x, random_int(2, 9), 0, 0, 24, 38, 10, 16);
                imagedestroy($g);
            }
            $x += random_int(24, 27);
        }
        header('Content-Type: image/png');
        imagepng($im);
        imagedestroy($im);

        return;
    }
    header('Content-Type: image/svg+xml');
    $out = '<svg xmlns="http://www.w3.org/2000/svg" width="150" height="48"><rect width="150" height="48" fill="#f6f8ff"/>';
    for ($i = 0; $i < 6; $i++) {
        $out .= '<line x1="' . random_int(0, 150) . '" y1="' . random_int(0, 48) . '" x2="' . random_int(0, 150) . '" y2="' . random_int(0, 48) . '" stroke="#9aa8d8"/>';
    }
    for ($i = 0; $i < strlen($code); $i++) {
        $out .= '<text x="' . (14 + $i * 26) . '" y="' . random_int(30, 38) . '" font-family="monospace" font-weight="bold" font-size="24" fill="#1e3a8a" transform="rotate(' . random_int(-20, 20) . ' ' . (20 + $i * 26) . ' 30)">' . $code[$i] . '</text>';
    }
    echo $out . '</svg>';
}

/* ------------------------------------------------------------- honeypot */

function honeypot_html(string $form): string
{
    $t = (int) floor(microtime(true) * 1000); // milliseconds
    $sig = hash_hmac('sha256', $form . '|' . $t, session_id() . '|hp');

    return '<div aria-hidden="true" style="position:absolute;left:-9999px;top:-9999px;height:0;overflow:hidden">'
        . '<label>Leave this empty<input type="text" name="website_url" tabindex="-1" autocomplete="off" value=""></label></div>'
        . '<input type="hidden" name="hp_t" value="' . $t . '"><input type="hidden" name="hp_s" value="' . $sig . '">';
}

/** False for obvious bots: filled hidden field, forged/missing timestamp, or submitted in < 1.2 s. */
function honeypot_ok(string $form): bool
{
    if (trim((string) ($_POST['website_url'] ?? '')) !== '') {
        return false;
    }
    $t = (int) ($_POST['hp_t'] ?? 0);
    $sig = (string) ($_POST['hp_s'] ?? '');
    if ($t <= 0 || !hash_equals(hash_hmac('sha256', $form . '|' . $t, session_id() . '|hp'), $sig)) {
        return false;
    }
    $age = (int) floor(microtime(true) * 1000) - $t;

    return $age >= 1200 && $age < 7200 * 1000; // a human needs > 1.2 s to fill the form
}

/* ------------------------------------------------------------- throttle */

function throttle_ready(mysqli $conn): bool
{
    static $ok = null;

    return $ok ??= (function () use ($conn) {
        $r = @$conn->query("SHOW TABLES LIKE 'security_throttle'");

        return $r && $r->num_rows > 0;
    })();
}

/** Seconds remaining when locked, else 0. */
function throttle_locked(mysqli $conn, string $key): int
{
    if (!throttle_ready($conn)) {
        return 0;
    }
    $k = hash('sha256', $key);
    $stmt = $conn->prepare('SELECT locked_until FROM security_throttle WHERE tkey = ?');
    $stmt->bind_param('s', $k);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($row && $row['locked_until'] && strtotime($row['locked_until']) > time()) {
        return strtotime($row['locked_until']) - time();
    }

    return 0;
}

/** Count one attempt. When $max is reached inside $window seconds the key is locked for $lock seconds. Returns hits. */
function throttle_hit(mysqli $conn, string $key, int $max, int $window, int $lock, string $label = ''): int
{
    if (!throttle_ready($conn)) {
        return 0;
    }
    $k = hash('sha256', $key);
    $now = date('Y-m-d H:i:s');
    $stmt = $conn->prepare('SELECT hits, window_start FROM security_throttle WHERE tkey = ?');
    $stmt->bind_param('s', $k);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row || strtotime($row['window_start']) < time() - $window) {
        $hits = 1;
        $stmt = $conn->prepare('INSERT INTO security_throttle (tkey, label, hits, window_start, locked_until) VALUES (?, ?, 1, ?, NULL)
            ON DUPLICATE KEY UPDATE hits = 1, window_start = VALUES(window_start), locked_until = NULL, label = VALUES(label)');
        $stmt->bind_param('sss', $k, $label, $now);
    } else {
        $hits = (int) $row['hits'] + 1;
        $lockUntil = $hits >= $max ? date('Y-m-d H:i:s', time() + $lock) : null;
        $stmt = $conn->prepare('UPDATE security_throttle SET hits = ?, locked_until = COALESCE(?, locked_until) WHERE tkey = ?');
        $stmt->bind_param('iss', $hits, $lockUntil, $k);
    }
    $stmt->execute();
    $stmt->close();
    if ($hits === $max && function_exists('write_audit_log')) {
        @write_audit_log($conn, 'security.lockout', "label=$label", 'security_throttle', null);
    }

    return $hits;
}

function throttle_clear(mysqli $conn, string $key): void
{
    if (!throttle_ready($conn)) {
        return;
    }
    $k = hash('sha256', $key);
    $stmt = $conn->prepare('DELETE FROM security_throttle WHERE tkey = ?');
    $stmt->bind_param('s', $k);
    $stmt->execute();
    $stmt->close();
}

function security_wait_text(int $sec): string
{
    $m = (int) ceil($sec / 60);

    return $m <= 1 ? 'about a minute' : "$m minutes";
}
