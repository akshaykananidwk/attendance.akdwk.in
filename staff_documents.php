<?php
/** Documents + application status for applicants (waiting for approval) and staff. */
session_start();
require_once 'db.php';

$role = (string) ($_SESSION['role'] ?? '');
if (!isset($_SESSION['user_id']) || !in_array($role, ['staff', 'applicant'], true)) {
    header('Location: login.php');
    exit();
}
if ($role === 'staff') {
    require_once __DIR__ . '/includes/staff_portal_guard.php'; // documents page itself is never locked
}
$uid = (int) $_SESSION['user_id'];
$e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$types = staff_doc_types();
$msgs = [];
foreach ((array) ($_SESSION['flash_docs'] ?? []) as $fe) {
    $msgs[] = ['danger', $fe];
}
unset($_SESSION['flash_docs']);

$u = $conn->query('SELECT id, name, phone_number, role, company_id FROM users WHERE id = ' . $uid)->fetch_assoc();
if (!$u) {
    header('Location: logout.php');
    exit();
}
if ($u['role'] !== $role) { // approved while logged in as applicant → refresh the session role
    $_SESSION['role'] = $role = $u['role'];
    if ($role === 'staff') {
        header('Location: staff_documents.php');
        exit();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_docs']) && registration_ready($conn)) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        die('CSRF Token validation failed.');
    }
    if ($role === 'staff') {
        staff_require_can_mutate();
    }
    $n = 0;
    foreach (array_keys($types) as $t) {
        if (!empty($_FILES['doc_' . $t]['name'])) {
            $err = staff_doc_save($conn, $uid, (int) $u['company_id'], $t, $_FILES['doc_' . $t]);
            if ($err !== '') {
                $msgs[] = ['danger', $types[$t][0] . ': ' . $err];
            } else {
                $n++;
            }
        }
    }
    if ($n) {
        $msgs[] = ['success', $n . ' document(s) uploaded. Thank you!'];
    } elseif (!$msgs) {
        $msgs[] = ['warning', 'Please choose a file first.'];
    }
}

$state = staff_docs_state($conn, $uid);
$p = $state['profile'];
$docs = staff_docs_list($conn, $uid);
$missingN = count($state['missing']);
$locked = $role === 'staff' && $state['overdue'];
$csrf = generate_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Documents | <?php echo $e(app_brand()); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/saas_theme.css?v=<?php echo app_asset_version(); ?>">
    <link rel="stylesheet" href="assets/css/register.css?v=<?php echo app_asset_version('assets/css/register.css'); ?>">
    <?php echo app_pwa_head(); ?>
    <?php if ($role === 'applicant'): ?><script>try { var t = localStorage.getItem('akdwk_theme') || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'); document.documentElement.setAttribute('data-bs-theme', t); } catch (e) {}</script><?php endif; ?>
</head>
<body class="<?php echo $role === 'applicant' ? 'reg-body' : ''; ?>">
<?php if ($role === 'applicant'): ?>
<header class="reg-top">
    <span class="reg-brand"><img src="assets/icons/icon-192.png" alt="" width="34" height="34"> <?php echo $e(app_brand()); ?></span>
    <a href="logout.php" class="btn btn-sm btn-light fw-bold">Logout</a>
</header>
<main class="reg-wrap" id="main">
<?php else: ?>
<div class="saas-sidebar-backdrop" id="saasSidebarBackdrop" aria-hidden="true"></div>
<div class="container-fluid p-0"><div class="row g-0">
    <?php require_once __DIR__ . '/includes/saas_sidebar_staff.php'; ?>
    <div class="col-md-10 main-content">
<?php endif; ?>

    <h1 class="h3 fw-bold mb-3"><i class="bi bi-folder2-open"></i> <?php echo $role === 'applicant' ? 'My application' : 'My documents'; ?></h1>

    <?php foreach ($msgs as [$t, $m]): ?><div class="alert alert-<?php echo $t; ?> fw-semibold"><?php echo $e($m); ?></div><?php endforeach; ?>

    <?php if ($role === 'applicant'): ?>
        <?php if (($p['reg_status'] ?? '') === 'rejected'): ?>
            <div class="reg-card border-danger"><div class="fw-bold text-danger fs-5"><i class="bi bi-x-circle"></i> Application not approved</div>
                <?php if (!empty($p['reject_reason'])): ?><div class="mt-1">Reason: <?php echo $e($p['reject_reason']); ?></div><?php endif; ?>
                <div class="small text-muted mt-1">Please contact the office for more details.</div></div>
        <?php else: ?>
            <div class="reg-card"><div class="d-flex gap-3 align-items-center">
                <div class="doc-ico doc-wait"><i class="bi bi-hourglass-split"></i></div>
                <div><div class="fw-bold fs-5"><?php echo !empty($_GET['new']) ? '✅ Form submitted! ' : ''; ?>Waiting for admin approval</div>
                <div class="small text-muted">Hello <?php echo $e($u['name']); ?>. The admin will check your details, set your salary and approve. You will get a WhatsApp message. Then log in with <b><?php echo $e($u['phone_number']); ?></b>.</div></div>
            </div></div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($state['required'] && $missingN): ?>
        <div class="reg-card <?php echo $state['overdue'] ? 'border-danger border-2' : 'border-warning border-2'; ?>">
            <?php if ($state['overdue']): ?>
                <div class="fw-bold text-danger fs-5"><i class="bi bi-lock-fill"></i> <?php echo $locked ? 'Your staff panel is locked' : 'Document deadline is over'; ?></div>
                <div>The <?php echo STAFF_DOCS_HOURS; ?>-hour time to upload documents has ended. Upload the <b><?php echo $missingN; ?> pending document(s)</b> below<?php echo $locked ? ' to open your panel again (punch in, tasks, salary)' : ''; ?>.</div>
            <?php else: ?>
                <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center">
                    <div><div class="fw-bold fs-5 text-body"><i class="bi bi-exclamation-triangle-fill text-warning"></i> <?php echo $missingN; ?> document(s) pending</div>
                    <div class="small text-muted">Upload before <b><?php echo $e(date('d M Y, h:i A', $state['due_ts'])); ?></b>, otherwise your panel will be locked.</div></div>
                    <div class="text-end"><div class="docs-countdown text-danger"><?php echo (int) $state['hours_left']; ?> h</div><div class="small text-muted">left</div></div>
                </div>
            <?php endif; ?>
        </div>
    <?php elseif ($state['required']): ?>
        <div class="alert alert-success fw-semibold"><i class="bi bi-check-circle-fill"></i> All documents are uploaded. Thank you!</div>
    <?php endif; ?>

    <?php if (registration_ready($conn) && ($p || $docs)): ?>
    <form method="post" enctype="multipart/form-data" class="reg-card" id="docForm">
        <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
        <input type="hidden" name="upload_docs" value="1">
        <?php foreach ($types as $t => [$label, $hint, $docOk]):
            $d = $docs[$t] ?? null;
            $st = $d ? $d['status'] : 'missing';
            [$cls, $ico, $txt] = ['missing' => ['doc-miss', 'bi-x-lg', 'Pending'], 'uploaded' => ['doc-wait', 'bi-check-lg', 'Received — admin will verify'], 'approved' => ['doc-ok', 'bi-patch-check-fill', 'Verified ✓'], 'rejected' => ['doc-miss', 'bi-arrow-repeat', 'Rejected — upload again']][$st]; ?>
        <div class="doc-row">
            <div class="doc-ico <?php echo $cls; ?>"><i class="bi <?php echo $ico; ?>"></i></div>
            <div class="flex-fill" style="min-width:180px">
                <div class="fw-bold"><?php echo $e($label); ?></div>
                <div class="small <?php echo in_array($st, ['missing', 'rejected'], true) ? 'text-danger fw-semibold' : 'text-muted'; ?>"><?php echo $e($txt); ?><?php echo $d ? ' · ' . $e(date('d M, h:i A', strtotime($d['uploaded_at']))) : ''; ?></div>
                <?php if ($st === 'rejected' && $d['admin_note']): ?><div class="small text-danger">Admin: <?php echo $e($d['admin_note']); ?></div><?php endif; ?>
                <?php if ($d): ?><a class="small" href="doc_file.php?id=<?php echo (int) $d['id']; ?>" target="_blank" rel="noopener"><i class="bi bi-eye"></i> View</a><?php endif; ?>
            </div>
            <?php if ($st !== 'approved'): ?>
            <div style="min-width:220px;flex:1 1 220px">
                <label class="visually-hidden" for="doc_<?php echo $t; ?>"><?php echo $e(($d ? 'Replace ' : 'Upload ') . $label); ?></label>
                <input type="file" class="form-control form-control-sm" id="doc_<?php echo $t; ?>" name="doc_<?php echo $t; ?>" accept="<?php echo $t === 'resume' ? 'image/*,.pdf,.doc,.docx' : ($docOk ? 'image/*,.pdf' : 'image/*'); ?>">
                <div class="form-text"><?php echo $e($hint); ?><?php echo $d ? ' · choose to replace' : ''; ?></div>
            </div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <button class="btn btn-primary btn-lg w-100 fw-bold mt-3" id="docBtn"><i class="bi bi-cloud-arrow-up"></i> Upload selected documents</button>
        <div class="small text-muted mt-2"><i class="bi bi-shield-lock"></i> Documents are private: only you and the office admin can open them.</div>
    </form>
    <?php elseif ($role === 'staff'): ?>
        <div class="alert alert-light border">No documents are needed from you right now.</div>
    <?php endif; ?>

<?php if ($role === 'applicant'): ?>
</main>
<?php else: ?>
    </div>
</div></div>
<?php endif; ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () { var f = document.getElementById('docForm'); if (!f) return;
  f.addEventListener('submit', function (ev) {
    var big = [].slice.call(f.querySelectorAll('input[type=file]')).filter(function (i) { return i.files[0] && i.files[0].size > 10485760; });
    if (big.length) { ev.preventDefault(); alert('A file is bigger than 10 MB. Please choose a smaller photo.'); return; }
    var b = document.getElementById('docBtn'); setTimeout(function () { b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Uploading…'; }, 0);
  });
})();
</script>
<?php if ($role === 'staff') { require_once __DIR__ . '/includes/saas_sidebar_toggle.php'; } else { echo site_consent_and_analytics($conn, ''); } ?>
</body>
</html>
