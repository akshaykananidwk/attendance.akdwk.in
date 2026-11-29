<?php
/** Serves the CAPTCHA image for a form (session based; no database needed). */
ini_set('display_errors', '0');          // a warning text must never corrupt the image
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);
ob_start();
if (($_GET['s'] ?? '') === 'install') {
    session_name('akdwk_install');
}
session_start();
require_once __DIR__ . '/includes/security.php';
$form = preg_replace('/[^a-z0-9_]/i', '', (string) ($_GET['f'] ?? 'default')) ?: 'default';
// a "new code" click (refresh button sends a fresh t in ms) rotates the code
if (isset($_GET['t'], $_SESSION['captcha'][$form]) && (int) $_GET['t'] > ((int) $_SESSION['captcha'][$form]['at'] + 1) * 1000) {
    captcha_new($form);
}
while (ob_get_level() > 0) {
    ob_end_clean();
}
captcha_render($form, !empty($_GET['svg']));
