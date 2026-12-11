<?php
/** Staff: every penalty of the month (date, type, days, ₹, reason) with the claim option on the same day. */
session_start();
require_once 'db.php';
require_once __DIR__ . '/includes/staff_portal_guard.php';

$uid = (int) $_SESSION['user_id'];
$e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$m = max(1, min(12, (int) ($_GET['month'] ?? date('n'))));
$y = max(2020, min(2100, (int) ($_GET['year'] ?? date('Y'))));
$L = staff_month_penalties($conn, $uid, $y, $m);
$totalDays = array_sum(array_map(static fn ($r) => (float) $r['deduction_days'], $L['rows']));
$monthLabel = date('F Y', strtotime(sprintf('%04d-%02d-01', $y, $m)));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Penalties | <?php echo $e(app_brand()); ?></title>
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
    <div class="col-md-10 main-content">
        <a href="staff_dashboard.php?month=<?php echo $m; ?>&amp;year=<?php echo $y; ?>" class="small fw-semibold"><i class="bi bi-arrow-left"></i> <?php echo te('Back'); ?></a>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2 mb-3">
            <h1 class="h3 fw-bold mb-0"><i class="bi bi-exclamation-octagon text-danger"></i> <?php echo te('My penalties'); ?> <span class="text-muted fw-normal fs-6">(<?php echo $e($monthLabel); ?>)</span></h1>
            <form method="get" class="d-flex gap-2">
                <select name="month" class="form-select form-select-sm w-auto" aria-label="Month"><?php for ($i = 1; $i <= 12; $i++): ?><option value="<?php echo $i; ?>" <?php echo $i === $m ? 'selected' : ''; ?>><?php echo date('F', mktime(0, 0, 0, $i, 1)); ?></option><?php endfor; ?></select>
                <select name="year" class="form-select form-select-sm w-auto" aria-label="Year"><?php for ($i = (int) date('Y'); $i >= (int) date('Y') - 2; $i--): ?><option <?php echo $i === $y ? 'selected' : ''; ?>><?php echo $i; ?></option><?php endfor; ?></select>
                <button class="btn btn-sm btn-primary fw-bold"><?php echo te('View'); ?></button>
            </form>
        </div>

        <div class="reg-card d-flex flex-wrap gap-3 justify-content-between align-items-center">
            <div><div class="small text-muted fw-semibold"><?php echo te('Total this month'); ?></div>
                <div class="fs-4 fw-bold text-danger"><?php echo (float) $totalDays; ?> <?php echo te('day(s)'); ?> · −₹<?php echo number_format($L['charged'], 2); ?></div></div>
            <div class="small text-muted text-end"><?php echo te('1 day'); ?> = ₹<?php echo number_format($L['day_value'], 2); ?><br><?php echo $e($L['day_basis']); ?></div>
        </div>
        <div class="alert alert-info small"><i class="bi bi-info-circle"></i> <?php echo te('For a late punch or absence you can send a medical certificate or reason on the same day only, until 11:59 PM. After that the penalty stays.'); ?></div>

        <?php if (!$L['rows']): ?>
            <div class="reg-card text-center text-muted py-4">🎉 <?php echo te('No penalties this month.'); ?></div>
        <?php else: foreach ($L['rows'] as $r): $c = $r['claim']; ?>
        <div class="reg-card">
            <div class="d-flex justify-content-between gap-2 flex-wrap">
                <div>
                    <div class="fw-bold"><?php echo $e(date('d M Y, l', strtotime($r['penalty_date']))); ?></div>
                    <div class="text-danger fw-semibold"><?php echo te(penalty_type_label($r['penalty_type'])); ?><?php echo $r['auto'] ? '' : ' · <span class="text-muted fw-normal">' . te('added by admin') . '</span>'; ?></div>
                </div>
                <div class="text-end"><div class="fs-5 fw-bold text-danger">−₹<?php echo number_format($r['amount'], 2); ?></div><div class="small text-muted"><?php echo (float) $r['deduction_days']; ?> <?php echo te('day(s)'); ?></div></div>
            </div>
            <?php if (trim((string) $r['reason']) !== ''): ?><div class="small text-muted mt-1"><?php echo $e(preg_replace('/^\[Auto absence\]\s*/', '', (string) $r['reason'])); ?></div><?php endif; ?>
            <div class="mt-2">
                <?php if ($c && $c['status'] === 'pending'): ?>
                    <a href="staff_claim.php?date=<?php echo $e($r['penalty_date']); ?>" class="ui-pill amber text-decoration-none">⏳ <?php echo te('Claim sent — waiting'); ?></a>
                <?php elseif ($c && $c['status'] === 'rejected'): ?>
                    <a href="staff_claim.php?date=<?php echo $e($r['penalty_date']); ?>" class="ui-pill red text-decoration-none">❌ <?php echo te('Claim rejected — see reason'); ?></a>
                <?php endif; ?>
                <?php if ($r['claim_open'] && (!$c || $c['status'] === 'rejected')): ?>
                    <a href="staff_claim.php?date=<?php echo $e($r['penalty_date']); ?>" class="btn btn-sm btn-primary fw-bold"><i class="bi bi-file-earmark-medical"></i> <?php echo te('Claim / medical certificate'); ?></a>
                    <div class="small text-danger fw-semibold mt-1">⏰ <?php echo te('Claim only until {time} tonight', ['time' => date('h:i A', claim_deadline_ts($r['penalty_date']))]); ?></div>
                <?php elseif ($r['auto'] && !$c): ?>
                    <span class="small text-muted"><i class="bi bi-lock"></i> <?php echo te('Claim time over — penalty stays'); ?></span>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; endif; ?>
    </div>
</div></div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?php require_once __DIR__ . '/includes/saas_sidebar_toggle.php'; ?>
</body>
</html>
