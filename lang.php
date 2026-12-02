<?php
/** Switch language: lang.php?l=gu&r=/staff_dashboard.php — saved in a cookie and on the logged-in user. */
session_start();
require_once 'db.php';

$l = (string) ($_GET['l'] ?? 'en');
if (!isset(i18n_langs()[$l])) {
    $l = 'en';
}
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
setcookie('akdwk_lang', $l, ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax', 'secure' => $https, 'httponly' => false]);
$_SESSION['lang'] = $l;
if (!empty($_SESSION['user_id']) && db_column_exists($conn, 'users', 'lang')) {
    $st = $conn->prepare('UPDATE users SET lang = ? WHERE id = ?');
    $uid = (int) $_SESSION['user_id'];
    $st->bind_param('si', $l, $uid);
    $st->execute();
    $st->close();
}
// only go back to a page on this site
$r = (string) ($_GET['r'] ?? '');
if ($r === '' || $r[0] !== '/' || str_starts_with($r, '//') || str_contains($r, '\\') || preg_match('/[\r\n]/', $r)) {
    $r = 'login.php';
}
header('Location: ' . $r, true, 302);
exit;
