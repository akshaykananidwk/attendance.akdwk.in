<?php
/** Staff: claim against an automatic penalty of one day (medical certificate or reason). */
session_start();
require_once 'db.php';
require_once __DIR__ . '/includes/staff_portal_guard.php';

$uid = (int) $_SESSION['user_id'];
$e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$date = (string) ($_GET['date'] ?? $_POST['date'] ?? '');
if (!v_date($date)) {
    header('Location: staff_dashboard.php');
    exit();
}
$msg = '';
$msgType = 'danger';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_claim'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        die('CSRF Token validation failed.');
    }
    staff_require_can_mutate();
    $u = payroll_user($conn, $uid);
    $err = claim_submit($conn, $uid, (int) ($u['company_id'] ?? 0), $date, (string) ($_POST['claim_type'] ?? 'medical'), (string) ($_POST['reason'] ?? ''), $_FILES['certificate'] ?? null);
    if ($err === '') {
        header('Location: staff_claim.php?date=' . rawurlencode($date) . '&sent=1');
        exit();
    }
    $msg = t($err);
}
if (!empty($_GET['sent'])) {
    [$msg, $msgType] = [t('Your claim is sent. The admin will check it and you will get a WhatsApp message.'), 'success'];
}
$pens = claim_day_penalties($conn, $uid, $date);
$claim = claim_for_day($conn, $uid, $date);
$canErr = claim_can_submit($conn, $uid, $date);
$P = payroll_month($conn, $uid, (int) substr($date, 0, 4), (int) substr($date, 5, 2));
$dayValue = (float) ($P['day_value'] ?? 0);
$totalDays = array_sum(array_map(static fn ($p) => (float) $p['deduction_days'], $pens));
$typeLabel = ['auto_absence_noon' => 'Full-day absence', 'late_punch' => 'Late punch'];
$csrf = generate_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Penalty claim | <?php echo $e(app_brand()); ?></title>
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
        <a href="staff_dashboard.php" class="small fw-semibold"><i class="bi bi-arrow-left"></i> <?php echo te('Back'); ?></a>
        <h1 class="h3 fw-bold mt-2 mb-3"><i class="bi bi-file-earmark-medical"></i> <?php echo te('Penalty claim'); ?> — <?php echo $e(date('d M Y, l', strtotime($date))); ?></h1>
        <?php if ($msg !== ''): ?><div class="alert alert-<?php echo $msgType; ?> fw-semibold"><?php echo $e($msg); ?></div><?php endif; ?>

        <div class="reg-card">
            <div class="fw-bold mb-2"><?php echo te('Penalty on this day'); ?></div>
            <?php if (!$pens): ?>
                <div class="text-muted"><?php echo te('No automatic penalty on this day.'); ?></div>
            <?php else: foreach ($pens as $p): ?>
                <div class="d-flex justify-content-between border-bottom py-2">
                    <span><?php echo te($typeLabel[$p['penalty_type']] ?? $p['penalty_type']); ?></span>
                    <b class="text-danger"><?php echo (float) $p['deduction_days']; ?> <?php echo te('day(s)'); ?> · −₹<?php echo number_format((float) $p['deduction_days'] * $dayValue, 2); ?></b>
                </div>
            <?php endforeach; ?>
                <div class="small text-muted mt-2"><?php echo te('1 day'); ?> = ₹<?php echo number_format($dayValue, 2); ?> (<?php echo $e($P['day_basis'] ?? ''); ?>)</div>
            <?php endif; ?>
        </div>

        <?php if ($claim): $st = $claim['status']; ?>
        <div class="reg-card <?php echo $st === 'approved' ? 'border-success' : ($st === 'rejected' ? 'border-danger' : 'border-warning'); ?> border-2">
            <div class="d-flex justify-content-between flex-wrap gap-2">
                <div class="fw-bold"><?php echo te('Your claim'); ?> · <?php echo $e(date('d M, h:i A', strtotime($claim['created_at']))); ?></div>
                <?php echo ['pending' => '<span class="badge bg-warning text-dark">' . te('Waiting for admin') . '</span>', 'approved' => '<span class="badge bg-success">' . te('Approved — penalty removed') . '</span>', 'rejected' => '<span class="badge bg-danger">' . te('Rejected') . '</span>'][$st]; ?>
            </div>
            <div class="mt-1"><?php echo te($claim['claim_type'] === 'medical' ? 'Medical certificate' : 'Other reason'); ?>: <?php echo $e($claim['reason']); ?></div>
            <?php if ($claim['file_name']): ?><a class="small" target="_blank" rel="noopener" href="doc_file.php?claim=1&amp;id=<?php echo (int) $claim['id']; ?>"><i class="bi bi-eye"></i> <?php echo te('View uploaded file'); ?></a><?php endif; ?>
            <?php if ($claim['admin_note']): ?><div class="mt-1 <?php echo $st === 'rejected' ? 'text-danger fw-semibold' : ''; ?>"><?php echo te('Admin'); ?>: <?php echo $e($claim['admin_note']); ?></div><?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($canErr === '' && !staff_is_readonly_session()): ?>
        <form method="post" enctype="multipart/form-data" class="reg-card" id="claimForm">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="date" value="<?php echo $e($date); ?>"><input type="hidden" name="submit_claim" value="1">
            <div class="fw-bold fs-5 mb-2"><?php echo $claim ? te('Send a new claim') : te('Claim — ask to remove this penalty'); ?></div>
            <div class="mb-3">
                <div class="form-check"><input class="form-check-input" type="radio" name="claim_type" id="ctm" value="medical" checked><label class="form-check-label fw-semibold" for="ctm">🏥 <?php echo te('Medical — I have a doctor\'s certificate'); ?></label></div>
                <div class="form-check"><input class="form-check-input" type="radio" name="claim_type" id="cto" value="other"><label class="form-check-label fw-semibold" for="cto">📝 <?php echo te('Other reason'); ?></label></div>
            </div>
            <div class="mb-3"><label class="form-label fw-semibold" for="certificate"><?php echo te('Medical certificate (photo or PDF)'); ?> <span id="certReq">*</span></label>
                <input type="file" class="form-control" id="certificate" name="certificate" accept="image/*,.pdf"></div>
            <div class="mb-3"><label class="form-label fw-semibold" for="reason"><?php echo te('Reason'); ?> *</label>
                <textarea class="form-control" id="reason" name="reason" rows="3" maxlength="500" required placeholder="<?php echo $e(t('e.g. Fever, visited Dr. Patel clinic')); ?>"></textarea></div>
            <button class="btn btn-primary btn-lg w-100 fw-bold" id="claimBtn"><i class="bi bi-send"></i> <?php echo te('Send claim to admin'); ?></button>
            <div class="small text-muted mt-2"><?php echo te('If the admin approves, the penalty of this day is removed automatically.'); ?></div>
        </form>
        <?php elseif (!$claim || $claim['status'] === 'rejected'): ?>
            <div class="alert alert-light border"><?php echo $e(t($canErr)); ?></div>
        <?php endif; ?>
    </div>
</div></div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () { var f = document.getElementById('claimForm'); if (!f) return;
  function sync() { var med = document.getElementById('ctm').checked; document.getElementById('certificate').required = med; document.getElementById('certReq').style.display = med ? '' : 'none'; }
  f.querySelectorAll('input[name=claim_type]').forEach(function (r) { r.addEventListener('change', sync); }); sync();
  f.addEventListener('submit', function (ev) { var fl = document.getElementById('certificate').files[0]; if (fl && fl.size > 10485760) { ev.preventDefault(); alert('File is bigger than 10 MB.'); return; } setTimeout(function () { var b = document.getElementById('claimBtn'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span>'; }, 0); });
})();
</script>
<?php require_once __DIR__ . '/includes/saas_sidebar_toggle.php'; ?>
</body>
</html>
