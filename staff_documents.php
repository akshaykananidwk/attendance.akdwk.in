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
if ($u && $u['role'] === 'staff' && registration_ready($conn) && !staff_profile($conn, $uid)) {
    staff_profile_ensure($conn, $uid, (int) $u['company_id']); // staff added by the admin: profile page always available
}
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_profile']) && registration_ready($conn) && staff_profile($conn, $uid)) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        die('CSRF Token validation failed.');
    }
    if ($role === 'staff') {
        staff_require_can_mutate();
    }
    $P = $_POST;
    $set = [];
    $bad = [];
    $str = static fn (string $k, int $max) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($P[$k] ?? ''))), 0, $max);
    $dob = (string) ($P['dob'] ?? '');
    if ($dob !== '') {
        $age = v_birth_date($dob) ? (int) date_diff(date_create($dob), date_create('today'))->y : -1;
        $age >= 14 && $age <= 80 ? $set['dob'] = $dob : $bad[] = t('Date of birth is not valid (age must be 14–80).');
    }
    foreach (['address' => [300, 5], 'city' => [80, 2], 'qualification' => [120, 1], 'experience' => [300, 1], 'emergency_name' => [100, 2], 'bank_holder' => [100, 2], 'bank_name' => [100, 2]] as $k => [$max, $min]) {
        $v = $str($k, $max);
        if ($v === '') {
            continue;
        }
        mb_strlen($v) >= $min && !preg_match('/[<>{}]/', $v) ? $set[$k] = $v : $bad[] = t('Please check: {f}', ['f' => t(ucfirst(str_replace('_', ' ', $k)))]);
    }
    foreach (['alt_phone' => 'Alternate number', 'emergency_phone' => 'Emergency contact number'] as $k => $lbl) {
        $v = preg_replace('/\D/', '', (string) ($P[$k] ?? ''));
        if ($v === '') {
            continue;
        }
        preg_match('/^\d{10,15}$/', $v) ? $set[$k] = $v : $bad[] = t('{f} must be 10–15 digits.', ['f' => t($lbl)]);
    }
    $email = trim((string) ($P['email'] ?? ''));
    if ($email !== '') {
        filter_var($email, FILTER_VALIDATE_EMAIL) && mb_strlen($email) <= 120 ? $set['email'] = $email : $bad[] = t('Email is not valid.');
    }
    $acc = preg_replace('/\D/', '', (string) ($P['bank_account'] ?? ''));
    $ifsc = strtoupper(trim((string) ($P['bank_ifsc'] ?? '')));
    if ($acc !== '') {
        if (!preg_match('/^\d{9,18}$/', $acc)) {
            $bad[] = t('Bank account number must be 9–18 digits.');
        } else {
            $set['bank_account_enc'] = app_encrypt($acc);
            $set['bank_account_last4'] = substr($acc, -4);
        }
    }
    if ($ifsc !== '') {
        preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc) ? $set['bank_ifsc'] = $ifsc : $bad[] = t('IFSC code looks wrong (example: SBIN0001234).');
    }
    if ($set) {
        $cols = implode(', ', array_map(static fn ($c) => "`$c` = ?", array_keys($set)));
        $st = $conn->prepare("UPDATE staff_profiles SET {$cols} WHERE user_id = ?");
        $vals = array_values($set);
        $vals[] = $uid;
        $st->bind_param(str_repeat('s', count($set)) . 'i', ...$vals);
        $st->execute();
        $st->close();
        write_audit_log($conn, 'profile.update', 'fields=' . implode(',', array_keys($set)), 'user', (string) $uid);
        $msgs[] = ['success', t('Your details are saved.')];
    }
    foreach ($bad as $b) {
        $msgs[] = ['danger', $b];
    }
    if (!$set && !$bad) {
        $msgs[] = ['warning', t('Nothing to save — fill at least one field.')];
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
    <title>My Profile | <?php echo $e(app_brand()); ?></title>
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

    <h1 class="h3 fw-bold mb-3"><i class="bi bi-folder2-open"></i> <?php echo $role === 'applicant' ? te('My application') : te('My profile & documents'); ?></h1>

    <?php foreach ($msgs as [$t, $m]): ?><div class="alert alert-<?php echo $t; ?> fw-semibold"><?php echo $e($m); ?></div><?php endforeach; ?>

    <?php if ($role === 'applicant'): ?>
        <?php if (($p['reg_status'] ?? '') === 'rejected'): ?>
            <div class="reg-card border-danger"><div class="fw-bold text-danger fs-5"><i class="bi bi-x-circle"></i> Application not approved</div>
                <?php if (!empty($p['reject_reason'])): ?><div class="mt-1"><?php echo te('Reason'); ?>: <?php echo $e($p['reject_reason']); ?></div><?php endif; ?>
                <div class="small text-muted mt-1">Please contact the office for more details.</div></div>
        <?php else: ?>
            <div class="reg-card"><div class="d-flex gap-3 align-items-center">
                <div class="doc-ico doc-wait"><i class="bi bi-hourglass-split"></i></div>
                <div><div class="fw-bold fs-5"><?php echo !empty($_GET['new']) ? '✅ Form submitted! ' : ''; ?>Waiting for admin approval</div>
                <div class="small text-muted">Hello <?php echo $e($u['name']); ?>. The admin will check your details, set your salary and approve. You will get a WhatsApp message. Then log in with <b><?php echo $e($u['phone_number']); ?></b>.</div></div>
            </div></div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($state['required'] && $state['pending']): ?>
        <div class="reg-card <?php echo $state['overdue'] ? 'border-danger border-2' : 'border-warning border-2'; ?>">
            <?php if ($state['overdue']): ?>
                <div class="fw-bold text-danger fs-5"><i class="bi bi-lock-fill"></i> <?php echo $locked ? te('Your staff panel is locked') : te('The deadline is over'); ?></div>
                <div><?php echo te('The {h}-hour time is over. Complete the pending items below to open your panel again (punch in, tasks, salary).', ['h' => STAFF_DOCS_HOURS]); ?></div>
            <?php else: ?>
                <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center">
                    <div><div class="fw-bold fs-5 text-body"><i class="bi bi-exclamation-triangle-fill text-warning"></i> <?php echo te('You have {d} document(s) and {p} detail(s) pending.', ['d' => count($state['missing']), 'p' => count($state['missing_details'])]); ?></div>
                    <div class="small text-muted"><?php echo te('Complete before {date}, otherwise your panel will be locked.', ['date' => date('d M Y, h:i A', $state['due_ts'])]); ?></div></div>
                    <div class="text-end"><div class="docs-countdown text-danger"><?php echo (int) $state['hours_left']; ?> h</div><div class="small text-muted"><?php echo te('left'); ?></div></div>
                </div>
            <?php endif; ?>
            <ul class="pend-list mt-2 mb-0">
                <?php foreach ($state['missing_details'] as $k): ?><li><i class="bi bi-pencil-square"></i> <?php echo te(staff_profile_required()[$k]); ?></li><?php endforeach; ?>
                <?php foreach ($state['missing'] as $k): ?><li><i class="bi bi-file-earmark-arrow-up"></i> <?php echo te($types[$k][0]); ?></li><?php endforeach; ?>
            </ul>
        </div>
    <?php elseif ($state['required']): ?>
        <div class="alert alert-success fw-semibold"><i class="bi bi-check-circle-fill"></i> <?php echo te('Your profile is complete. Thank you!'); ?></div>
    <?php endif; ?>

    <?php if ($p): $req = array_flip($state['missing_details']); $mk = static fn (string $k) => isset($req[$k]) ? ' pend-field' : ''; ?>
    <form method="post" class="reg-card" id="profileForm">
        <h2 class="reg-h"><span>1</span> <?php echo te('My details'); ?></h2>
        <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="save_profile" value="1">
        <div class="row g-3">
            <div class="col-6 col-md-4<?php echo $mk('dob'); ?>"><label class="form-label" for="dob">Date of birth *</label><input type="date" class="form-control" id="dob" name="dob" max="<?php echo date('Y-m-d', strtotime('-14 years')); ?>" value="<?php echo $e($p['dob']); ?>"></div>
            <div class="col-6 col-md-4"><label class="form-label" for="alt_phone">Alternate number</label><input class="form-control" id="alt_phone" name="alt_phone" inputmode="tel" value="<?php echo $e($p['alt_phone']); ?>"></div>
            <div class="col-md-4"><label class="form-label" for="email">Email</label><input type="email" class="form-control" id="email" name="email" maxlength="120" value="<?php echo $e($p['email']); ?>"></div>
            <div class="col-md-8<?php echo $mk('address'); ?>"><label class="form-label" for="address">Full address *</label><input class="form-control" id="address" name="address" maxlength="300" value="<?php echo $e($p['address']); ?>" autocomplete="street-address"></div>
            <div class="col-md-4<?php echo $mk('city'); ?>"><label class="form-label" for="city">City / village *</label><input class="form-control" id="city" name="city" maxlength="80" value="<?php echo $e($p['city']); ?>"></div>
            <div class="col-md-6"><label class="form-label" for="qualification">Education</label><input class="form-control" id="qualification" name="qualification" maxlength="120" placeholder="e.g. 12th, B.Com, ITI" value="<?php echo $e($p['qualification']); ?>"></div>
            <div class="col-md-6"><label class="form-label" for="experience">Work experience</label><input class="form-control" id="experience" name="experience" maxlength="300" value="<?php echo $e($p['experience']); ?>"></div>
            <div class="col-md-6<?php echo $mk('emergency'); ?>"><label class="form-label" for="emergency_name">Emergency contact name *</label><input class="form-control" id="emergency_name" name="emergency_name" maxlength="100" placeholder="Father / mother / spouse" value="<?php echo $e($p['emergency_name']); ?>"></div>
            <div class="col-md-6<?php echo $mk('emergency'); ?>"><label class="form-label" for="emergency_phone">Emergency contact number *</label><input class="form-control" id="emergency_phone" name="emergency_phone" inputmode="tel" value="<?php echo $e($p['emergency_phone']); ?>"></div>
            <div class="col-md-6"><label class="form-label" for="bank_holder">Bank account holder name</label><input class="form-control" id="bank_holder" name="bank_holder" maxlength="100" value="<?php echo $e($p['bank_holder']); ?>"></div>
            <div class="col-md-6"><label class="form-label" for="bank_name">Bank name</label><input class="form-control" id="bank_name" name="bank_name" maxlength="100" value="<?php echo $e($p['bank_name']); ?>"></div>
            <div class="col-md-6<?php echo $mk('bank'); ?>"><label class="form-label" for="bank_account">Account number *</label><input class="form-control" id="bank_account" name="bank_account" inputmode="numeric" autocomplete="off" placeholder="<?php echo $p['bank_account_last4'] ? $e(t('Saved') . ' ••••' . $p['bank_account_last4'] . ' — ' . t('type to change')) : ''; ?>"></div>
            <div class="col-md-6<?php echo $mk('bank'); ?>"><label class="form-label" for="bank_ifsc">IFSC code *</label><input class="form-control text-uppercase" id="bank_ifsc" name="bank_ifsc" maxlength="11" placeholder="SBIN0001234" value="<?php echo $e($p['bank_ifsc']); ?>"></div>
        </div>
        <div class="small text-muted mt-2"><i class="bi bi-lock"></i> <?php echo te('The account number is stored encrypted and only the admin can see it.'); ?></div>
        <button class="btn btn-primary btn-lg w-100 fw-bold mt-3"><i class="bi bi-save"></i> <?php echo te('Save my details'); ?></button>
    </form>
    <?php endif; ?>

    <?php if (registration_ready($conn) && ($p || $docs)): ?>
    <form method="post" enctype="multipart/form-data" class="reg-card" id="docForm">
        <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
        <input type="hidden" name="upload_docs" value="1">
        <h2 class="reg-h"><span><?php echo $p ? 2 : 1; ?></span> <?php echo te('My documents'); ?></h2>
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
    <?php if (office_rules_ready($conn)): $ra = office_rules_accepted_at($conn, $uid); ?>
        <a href="office_rules.php<?php echo $ra ? '' : '?back=staff_documents.php'; ?>" class="reg-card d-flex align-items-center gap-3 text-decoration-none">
            <div class="doc-ico <?php echo $ra ? 'doc-ok' : 'doc-miss'; ?>"><i class="bi bi-journal-check"></i></div>
            <div class="flex-fill"><div class="fw-bold text-body"><?php echo te('Office Rules & Policy'); ?></div><div class="small <?php echo $ra ? 'text-muted' : 'text-danger fw-semibold'; ?>"><?php echo $ra ? te('Accepted on {date}', ['date' => date('d M Y', strtotime($ra))]) : te('Not accepted yet — tap to read and accept'); ?></div></div>
            <i class="bi bi-chevron-right text-muted"></i>
        </a>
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
