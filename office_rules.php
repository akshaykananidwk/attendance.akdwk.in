<?php
/** Office rules & policy — readable by anyone (registration links here); logged-in staff accept with one click. */
session_start();
require_once 'db.php';

$role = (string) ($_SESSION['role'] ?? '');
$isStaff = isset($_SESSION['user_id']) && $role === 'staff';
$isApplicant = isset($_SESSION['user_id']) && $role === 'applicant';
if ($isStaff) {
    require_once __DIR__ . '/includes/staff_portal_guard.php';
}
$uid = (int) ($_SESSION['user_id'] ?? 0);
$e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$done = '';
if (($isStaff || $isApplicant) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accept_rules'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        die('CSRF Token validation failed.');
    }
    office_rules_accept($conn, $uid, (int) ($_SESSION['company_id'] ?? 0));
    $back = (string) ($_POST['back'] ?? '');
    if (preg_match('/^[a-z_]+\.php$/', $back)) {
        header('Location: ' . $back . '?rules_ok=1');
        exit();
    }
    $done = t('Thank you! You accepted the office rules.');
}
$rules = office_rules_for($conn);
$footer = office_rules_footer()[i18n_lang()] ?? office_rules_footer()['en'];
$acceptedAt = ($isStaff || $isApplicant) ? office_rules_accepted_at($conn, $uid) : null;
$csrf = generate_csrf_token();
$nums = ['1️⃣', '2️⃣', '3️⃣', '4️⃣', '5️⃣', '6️⃣', '7️⃣', '8️⃣', '9️⃣', '🔟'];

$body = static function () use ($rules, $footer, $nums, $e, $acceptedAt, $isStaff, $isApplicant, $csrf, $done): void { ?>
    <div class="rules-head">
        <div class="rules-title">📌 <?php echo te('Office Rules & Policy'); ?></div>
        <div class="rules-sub"><?php echo te('These rules are compulsory for all employees.'); ?></div>
    </div>
    <?php if ($done !== ''): ?><div class="alert alert-success fw-semibold rules-alert"><?php echo $e($done); ?></div><?php endif; ?>
    <ol class="rules-list">
        <?php foreach ($rules as $i => $r): ?>
        <li><span class="rules-n" aria-hidden="true"><?php echo $nums[$i] ?? implode('', array_map(static fn ($c) => $c . "\u{FE0F}\u{20E3}", str_split((string) ($i + 1)))); ?></span><span><?php echo $e($r); ?></span></li>
        <?php endforeach; ?>
    </ol>
    <div class="rules-foot">⚠️ <?php echo $e($footer); ?></div>
    <?php if ($isStaff || $isApplicant): ?>
        <?php if ($acceptedAt): ?>
            <div class="rules-ok">✅ <?php echo te('You accepted these rules on {date}.', ['date' => date('d M Y, h:i A', strtotime($acceptedAt))]); ?></div>
        <?php else: ?>
            <form method="post" class="rules-accept">
                <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                <input type="hidden" name="back" value="<?php echo $e(preg_match('/^[a-z_]+\.php$/', (string) ($_GET['back'] ?? '')) ? $_GET['back'] : ''); ?>">
                <button name="accept_rules" value="1" class="btn btn-success btn-lg w-100 fw-bold py-3"><i class="bi bi-check2-circle"></i> <?php echo te('I have read and agree to all rules'); ?></button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
<?php };

if ($isStaff): ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Office Rules | <?php echo $e(app_brand()); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/saas_theme.css?v=<?php echo app_asset_version(); ?>">
    <link rel="stylesheet" href="assets/css/register.css?v=<?php echo app_asset_version('assets/css/register.css'); ?>">
    <?php echo app_pwa_head(); ?>
</head>
<body>
<div class="saas-sidebar-backdrop" id="saasSidebarBackdrop" aria-hidden="true"></div>
<div class="container-fluid p-0"><div class="row g-0">
    <?php require_once __DIR__ . '/includes/saas_sidebar_staff.php'; ?>
    <div class="col-md-10 main-content"><div class="reg-card rules-page"><?php $body(); ?></div></div>
</div></div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?php require_once __DIR__ . '/includes/saas_sidebar_toggle.php'; ?>
</body>
</html>
<?php else: ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Office Rules | <?php echo $e(app_brand()); ?></title>
    <meta name="robots" content="noindex, nofollow">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/saas_theme.css?v=<?php echo app_asset_version(); ?>">
    <link rel="stylesheet" href="assets/css/register.css?v=<?php echo app_asset_version('assets/css/register.css'); ?>">
    <?php echo app_pwa_head(); ?>
    <script>try { var t = localStorage.getItem('akdwk_theme') || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'); document.documentElement.setAttribute('data-bs-theme', t); } catch (e) {}</script>
</head>
<body class="reg-body">
<header class="reg-top">
    <a href="login.php" class="reg-brand"><img src="assets/icons/icon-192.png" alt="" width="34" height="34"> <?php echo $e(app_brand()); ?></a>
    <?php echo i18n_picker('i18n-light'); ?>
</header>
<main class="reg-wrap" id="main"><div class="reg-card rules-page"><?php $body(); ?></div>
    <p class="text-center small mt-2"><?php if ($isApplicant): ?><a href="staff_documents.php"><?php echo te('Back to my application'); ?></a><?php else: ?><a href="register.php"><?php echo te('Back to the joining form'); ?></a> · <a href="login.php"><?php echo te('Login'); ?></a><?php endif; ?></p>
</main>
<?php echo site_consent_and_analytics($conn, ''); ?>
</body>
</html>
<?php endif;
