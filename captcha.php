<?php
/** Serves the CAPTCHA image for a form (session based; no database needed). */
if (($_GET['s'] ?? '') === 'install') {
    session_name('akdwk_install');
}
session_start();
require_once __DIR__ . '/includes/security.php';
$form = preg_replace('/[^a-z0-9_]/i', '', (string) ($_GET['f'] ?? 'default')) ?: 'default';
// a "new code" click (refresh button sends a fresh t) rotates the code
if (isset($_GET['t'], $_SESSION['captcha'][$form]) && (int) $_GET['t'] > ((int) $_SESSION['captcha'][$form]['at'] + 1) * 1000) {
    captcha_new($form);
}
captcha_render($form);
