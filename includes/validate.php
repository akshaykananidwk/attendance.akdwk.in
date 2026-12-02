<?php
/** Small server-side validators (every form is also validated in the browser with HTML5 attributes). */
function v_date(?string $d): bool
{
    $dt = DateTime::createFromFormat('Y-m-d', (string) $d);

    return $dt && $dt->format('Y-m-d') === $d && $d >= '2000-01-01' && $d <= date('Y-m-d', strtotime('+1 year'));
}
/** A real calendar date of birth (any year from 1900), not in the future. */
function v_birth_date(?string $d): bool
{
    $dt = DateTime::createFromFormat('!Y-m-d', (string) $d);

    return $dt && $dt->format('Y-m-d') === $d && $d >= '1900-01-01' && $d <= date('Y-m-d');
}
function v_time(?string $t, bool $allowEmpty = true): bool
{
    $t = trim((string) $t);

    return ($allowEmpty && $t === '') || (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $t);
}
function v_amount($v, float $min = 0.01, float $max = 10000000): bool
{
    return is_numeric($v) && (float) $v >= $min && (float) $v <= $max;
}
function v_phone(?string $p): bool
{
    return (bool) preg_match('/^\d{10,15}$/', (string) $p);
}
function v_user_in_company(mysqli $conn, $userId, int $companyId): bool
{
    $id = (int) $userId;
    if ($id <= 0) {
        return false;
    }
    $st = $conn->prepare('SELECT 1 FROM users WHERE id = ? AND company_id = ? LIMIT 1');
    $st->bind_param('ii', $id, $companyId);
    $st->execute();
    $ok = $st->get_result()->num_rows > 0;
    $st->close();

    return $ok;
}
/** Run checks; on failure cancel the form action and return an alert. */
function v_guard(array $checks, string $actionKey): string
{
    $errs = [];
    foreach ($checks as $msg => $ok) {
        if (!$ok) {
            $errs[] = $msg;
        }
    }
    if (!$errs) {
        return '';
    }
    unset($_POST[$actionKey]);

    return "<div class='alert alert-danger alert-dismissible fade show fw-semibold'><i class='bi bi-exclamation-triangle-fill'></i> Not saved: "
        . implode(' ', array_map(static fn ($e) => htmlspecialchars($e), $errs)) . "<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
}

/**
 * Safely store an uploaded photo: only real images are accepted (checked by content, not by name),
 * then resized to max 1600 px and saved as WebP (≈ 90 % smaller). HEIC/HEIF that GD cannot read is kept as is.
 * Returns the stored file name or null.
 */
function image_store_upload(array $file, string $dir, string $prefix, int $maxBytes = 15728640): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name']) || (int) $file['size'] > $maxBytes) {
        return null;
    }
    $tmp = (string) $file['tmp_name'];
    $mime = function_exists('finfo_open') ? (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $tmp) : '';
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/heic' => 'heic', 'image/heif' => 'heif'];
    if (!isset($allowed[$mime])) {
        return null;
    }
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $base = preg_replace('/[^A-Za-z0-9_\-]/', '', $prefix) . '_' . time() . '_' . bin2hex(random_bytes(3));
    $src = null;
    if (function_exists('imagewebp')) {
        $src = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($tmp),
            'image/png' => @imagecreatefrompng($tmp),
            'image/webp' => @imagecreatefromwebp($tmp),
            'image/gif' => @imagecreatefromgif($tmp),
            default => null,
        };
    }
    if ($src) {
        if (!imageistruecolor($src)) { // GIF / 8-bit PNG: WebP needs true colour
            imagepalettetotruecolor($src);
        }
        imagealphablending($src, false);
        imagesavealpha($src, true);
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) { // keep phone photos upright
            $o = (int) (@exif_read_data($tmp)['Orientation'] ?? 1);
            $rot = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
            if ($rot) {
                $src = imagerotate($src, $rot, 0) ?: $src;
            }
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, 1600 / max($w, $h));
        if ($scale < 1) {
            $dst = imagecreatetruecolor((int) round($w * $scale), (int) round($h * $scale));
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
            imagedestroy($src);
            $src = $dst;
        }
        $name = $base . '.webp';
        $out = rtrim($dir, '/') . '/' . $name;
        $ok = @imagewebp($src, $out, 80);
        imagedestroy($src);
        clearstatcache(true, $out);
        if (!$ok || !is_file($out) || filesize($out) === 0) {
            @unlink($out);

            return null;
        }

        return $name;
    }
    if (function_exists('imagewebp') && in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
        return null; // claims to be an image but GD cannot decode it → broken or disguised file
    }
    $head = (string) @file_get_contents($tmp, false, null, 0, 1048576);
    if (preg_match('/<\?(php|=)|<script|<%/i', $head)) {
        return null; // stored as-is (HEIC / no GD), so refuse anything carrying code
    }
    $name = $base . '.' . $allowed[$mime];

    return move_uploaded_file($tmp, rtrim($dir, '/') . '/' . $name) ? $name : null;
}
