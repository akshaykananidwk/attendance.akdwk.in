<?php
/** Public staff registration form. The account stays "applicant" (no salary / attendance) until the admin approves it. */
session_start();
require_once 'db.php';

$e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$ready = registration_ready($conn);
$open = $ready && registration_open($conn);
$errors = [];
$P = $_POST;
$val = static fn (string $k, string $d = '') => htmlspecialchars((string) ($P[$k] ?? $d), ENT_QUOTES, 'UTF-8');

$cid = (int) ($conn->query('SELECT id FROM companies ORDER BY id LIMIT 1')->fetch_row()[0] ?? 1);
$branches = [];
$bq = $conn->query('SELECT id, name' . (db_column_exists($conn, 'branches', 'status') ? ', status' : '') . " FROM branches WHERE company_id = {$cid} ORDER BY id");
while ($bq && ($b = $bq->fetch_assoc())) {
    if (!isset($b['status']) || in_array((string) $b['status'], ['', 'active', '1'], true)) {
        $branches[] = $b;
    }
}

if ($open && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register'])) {
    $ipKey = 'register_ip:' . get_request_ip();
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Your session expired. Please fill the form again.';
    } elseif (throttle_locked($conn, $ipKey) > 0) {
        $errors[] = 'Too many registrations from this network. Please try again after an hour.';
    } elseif (!honeypot_ok('register')) {
        $errors[] = 'Please try again.';
    } elseif (!spam_check_verify($conn, 'register')) {
        $errors[] = turnstile_enabled($conn) ? 'Security check failed. Please tick "Verify you are human".' : 'Security code is wrong. Please type the characters shown in the image.';
    } else {
        $name = trim(preg_replace('/\s+/u', ' ', (string) ($P['name'] ?? '')));
        $phone = preg_replace('/\D/', '', (string) ($P['phone'] ?? ''));
        $gender = (string) ($P['gender'] ?? '');
        $branch = (int) ($P['branch_id'] ?? ($branches[0]['id'] ?? 0));
        $join = (string) ($P['expected_join'] ?? '');
        $sStart = (string) ($P['shift_start'] ?? '');
        $sEnd = (string) ($P['shift_end'] ?? '');
        $bike = !empty($P['has_bike']) ? 1 : 0;
        $pass = (string) ($P['password'] ?? '');
        $checks = [
            'Write your full name (2–100 letters).' => mb_strlen($name) >= 2 && mb_strlen($name) <= 100 && !preg_match('/[<>{}]/', $name),
            'WhatsApp number must be 10–15 digits.' => preg_match('/^\d{10,15}$/', $phone) === 1,
            'Choose gender.' => in_array($gender, ['male', 'female', 'other'], true),
            'Choose a branch.' => !$branches || in_array($branch, array_map('intval', array_column($branches, 'id')), true),
            'Joining date is not valid.' => v_date($join) && $join >= date('Y-m-d', strtotime('-30 days')) && $join <= date('Y-m-d', strtotime('+180 days')),
            'Choose your work start time.' => v_time($sStart, false),
            'Work end time is not valid.' => v_time($sEnd),
            'Password: at least 8 characters with letters and numbers.' => validate_password_complexity($pass),
            'The two passwords do not match.' => $pass === (string) ($P['password2'] ?? ''),
            'Please read and accept the Office Rules.' => !empty($P['agree_rules']),
            'Please accept the Privacy Policy and Terms.' => !empty($P['agree']),
        ];
        foreach ($checks as $msg => $ok) {
            if (!$ok) {
                $errors[] = $msg;
            }
        }
        if (!$errors) {
            $st = $conn->prepare('SELECT id FROM users WHERE RIGHT(phone_number, 10) = RIGHT(?, 10) LIMIT 1');
            $st->bind_param('s', $phone);
            $st->execute();
            if ($st->get_result()->fetch_row()) {
                $errors[] = 'This WhatsApp number is already registered. Please log in, or use "Forgot Password".';
            }
            $st->close();
        }
        if (!$errors) {
            throttle_hit($conn, $ipKey, 5, 3600, 3600, 'register');
            $conn->begin_transaction();
            try {
                $hash = password_hash($pass, PASSWORD_DEFAULT);
                $sStart = strlen($sStart) === 5 ? $sStart . ':00' : $sStart;
                $sEndV = $sEnd === '' ? null : (strlen($sEnd) === 5 ? $sEnd . ':00' : $sEnd);
                $bId = $branch ?: null;
                $st = $conn->prepare("INSERT INTO users (company_id, branch_id, name, phone_number, password, role, salary_type, salary_amount, join_date, shift_start_time, account_status, login_allowed)
                    VALUES (?, ?, ?, ?, ?, 'applicant', 'monthly', 0, ?, ?, 'active', 1)");
                $st->bind_param('iisssss', $cid, $bId, $name, $phone, $hash, $join, $sStart);
                $st->execute();
                $uid = (int) $conn->insert_id;
                $st->close();
                if (db_column_exists($conn, 'users', 'shift_end_time')) {
                    $st = $conn->prepare('UPDATE users SET shift_end_time = ? WHERE id = ?');
                    $st->bind_param('si', $sEndV, $uid);
                    $st->execute();
                    $st->close();
                }
                $now = date('Y-m-d H:i:s');
                $due = date('Y-m-d H:i:s', time() + STAFF_DOCS_HOURS * 3600);
                $st = $conn->prepare("INSERT INTO staff_profiles (user_id, company_id, source, reg_status, registered_at, docs_required, docs_due_at, gender, preferred_branch_id, expected_join, has_bike)
                    VALUES (?, ?, 'self', 'pending', ?, 1, ?, ?, ?, ?, ?)");
                $st->bind_param('iisssisi', $uid, $cid, $now, $due, $gender, $bId, $join, $bike);
                $st->execute();
                $st->close();
                if (db_column_exists($conn, 'users', 'lang')) {
                    $lng = i18n_lang();
                    $st = $conn->prepare('UPDATE users SET lang = ? WHERE id = ?');
                    $st->bind_param('si', $lng, $uid);
                    $st->execute();
                    $st->close();
                }
                $conn->commit();
            } catch (Throwable $ex) {
                $conn->rollback();
                error_log('registration failed: ' . $ex->getMessage());
                $errors[] = 'Could not save the form. Please try again.';
                $uid = 0;
            }
            if (!$errors && $uid) {
                office_rules_accept($conn, $uid, $cid); // ticked "I have read the Office Rules"
                write_audit_log($conn, 'registration.submit', "user={$uid} branch={$branch}", 'user', (string) $uid);
                $adm = $conn->query('SELECT admin_mobile FROM settings LIMIT 1');
                $admMobile = $adm ? (string) ($adm->fetch_row()[0] ?? '') : '';
                if ($admMobile !== '' && function_exists('sendWhatsAppAsync')) {
                    sendWhatsAppAsync($admMobile, "🆕 New staff registration\n{$name} ({$phone})\nPlease review in Admin → New Registrations.");
                }
                // log the applicant in so they can upload documents and see the status
                session_regenerate_on_login();
                $_SESSION['user_id'] = $uid;
                $_SESSION['name'] = $name;
                $_SESSION['role'] = 'applicant';
                $_SESSION['company_id'] = $cid;
                $_SESSION['branch_id'] = $bId;
                header('Location: staff_documents.php?new=1');
                exit();
            }
        }
    }
}
$csrf = generate_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Registration | <?php echo $e(app_brand()); ?></title>
    <meta name="robots" content="noindex, nofollow">
    <meta name="description" content="Joining form for new staff of <?php echo $e(app_brand()); ?>.">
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
<main class="reg-wrap" id="main">
    <h1 class="h3 fw-bold mb-1">New staff joining form</h1>
    <p class="text-muted mb-3">Fill this short form. The admin will check it, approve it and set your salary.</p>

    <?php if (!$ready): ?>
        <div class="alert alert-warning">Registration is being set up. Please try later.</div>
    <?php elseif (!$open): ?>
        <div class="alert alert-info">New registrations are closed right now. Please contact the office.</div>
    <?php else: ?>
    <?php if ($errors): ?>
        <div class="alert alert-danger" role="alert"><b>Please correct:</b><ul class="mb-0"><?php foreach ($errors as $er): ?><li><?php echo $e($er); ?></li><?php endforeach; ?></ul>
</div>
    <?php endif; ?>

    <form method="post" class="needs-validation" novalidate id="regForm">
        <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
        <input type="hidden" name="register" value="1">
        <?php echo honeypot_html('register'); ?>

        <section class="reg-card">
            <h2 class="reg-h"><span>1</span> About you</h2>
            <div class="row g-3">
                <div class="col-12"><label class="form-label" for="name">Full name *</label><input class="form-control" id="name" name="name" required maxlength="100" value="<?php echo $val('name'); ?>" autocomplete="name"></div>
                <div class="col-md-7"><label class="form-label" for="phone">WhatsApp number *</label><input class="form-control" id="phone" name="phone" required inputmode="tel" pattern="[0-9 +]{10,18}" value="<?php echo $val('phone'); ?>" autocomplete="tel"><div class="form-text">You will log in with this number.</div></div>
                <div class="col-md-5"><label class="form-label" for="gender">Gender *</label><select class="form-select" id="gender" name="gender" required><option value="">Choose…</option><?php foreach (['male' => 'Male', 'female' => 'Female', 'other' => 'Other'] as $k => $l): ?><option value="<?php echo $k; ?>" <?php echo ($P['gender'] ?? '') === $k ? 'selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></div>
            </div>
        </section>

        <section class="reg-card">
            <h2 class="reg-h"><span>2</span> Work &amp; timing</h2>
            <div class="row g-3">
                <?php if (count($branches) > 1): ?>
                <div class="col-md-6"><label class="form-label" for="branch_id">Branch *</label><select class="form-select" id="branch_id" name="branch_id" required><option value="">Choose…</option><?php foreach ($branches as $b): ?><option value="<?php echo (int) $b['id']; ?>" <?php echo (int) ($P['branch_id'] ?? 0) === (int) $b['id'] ? 'selected' : ''; ?>><?php echo $e($b['name']); ?></option><?php endforeach; ?></select></div>
                <?php endif; ?>
                <div class="col-md-6"><label class="form-label" for="expected_join">Joining date *</label><input type="date" class="form-control" id="expected_join" name="expected_join" required min="<?php echo date('Y-m-d', strtotime('-30 days')); ?>" max="<?php echo date('Y-m-d', strtotime('+180 days')); ?>" value="<?php echo $val('expected_join', date('Y-m-d')); ?>"></div>
                <div class="col-6 col-md-3"><label class="form-label" for="shift_start">Work start time *</label><input type="time" class="form-control" id="shift_start" name="shift_start" required value="<?php echo $val('shift_start', '09:30'); ?>"></div>
                <div class="col-6 col-md-3"><label class="form-label" for="shift_end">Work end time</label><input type="time" class="form-control" id="shift_end" name="shift_end" value="<?php echo $val('shift_end', '18:30'); ?>"></div>
                <div class="col-12 small text-muted mt-1">Choose the timing you can work. The admin will confirm it.</div>
                <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="has_bike" value="1" id="has_bike" <?php echo !empty($P['has_bike']) ? 'checked' : ''; ?>><label class="form-check-label" for="has_bike">🏍 I have my own bike / scooter for office work</label></div></div>
            </div>
        </section>

        <section class="reg-card">
            <h2 class="reg-h"><span>3</span> Password &amp; office rules</h2>
            <div class="row g-3">
                <div class="col-md-6"><label class="form-label" for="password">Password *</label><input type="password" class="form-control" id="password" name="password" required minlength="8" autocomplete="new-password" placeholder="Min 8 characters, letters + numbers"></div>
                <div class="col-md-6"><label class="form-label" for="password2">Type password again *</label><input type="password" class="form-control" id="password2" name="password2" required minlength="8" autocomplete="new-password"></div>
                <div class="col-12"><div class="reg-rules">
                    <div class="fw-bold mb-1">📌 <?php echo te('Office Rules & Policy'); ?></div>
                    <ol class="small mb-2 ps-3"><?php foreach (array_slice(office_rules_for($conn), 0, 3) as $r): ?><li><?php echo $e($r); ?></li><?php endforeach; ?></ol>
                    <a href="office_rules.php" target="_blank" rel="noopener" class="fw-bold"><i class="bi bi-journal-check"></i> <?php echo te('Read all {n} rules', ['n' => count(office_rules_for($conn))]); ?></a>
                    <div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="agree_rules" value="1" id="agree_rules" required <?php echo !empty($P['agree_rules']) ? 'checked' : ''; ?>><label class="form-check-label fw-semibold" for="agree_rules">I have read the Office Rules and I agree to follow them. *</label></div>
                </div></div>
                <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="agree" value="1" id="agree" required <?php echo !empty($P['agree']) ? 'checked' : ''; ?>><label class="form-check-label" for="agree">I agree to the <a href="privacy.php" target="_blank">Privacy Policy</a> and <a href="terms.php" target="_blank">Terms</a>. *</label></div></div>
                <div class="col-12"><?php echo spam_check_html($conn, 'register', ''); ?></div>
            </div>
        </section>

        <div class="alert alert-info small"><i class="bi bi-info-circle"></i> After you register you will fill your address, emergency contact, bank details and upload documents (photo, Aadhaar, bank, resume) in <b>My profile</b> — within <?php echo STAFF_DOCS_HOURS; ?> hours.</div>

        <button type="submit" class="btn btn-success btn-lg w-100 fw-bold py-3 mb-2" id="regBtn"><i class="bi bi-send-check"></i> Submit for approval</button>
        <p class="text-center small text-muted">Already registered? <a href="login.php">Log in</a></p>
    </form>
    <?php endif; ?>
</main>
<script>
(function () {
    var f = document.getElementById('regForm'); if (!f) return;
    f.addEventListener('submit', function (ev) {
        var p = document.getElementById('password'), p2 = document.getElementById('password2');
        p2.setCustomValidity(p.value !== p2.value ? 'Passwords do not match' : '');
        p.setCustomValidity(/[A-Za-z]/.test(p.value) && /\d/.test(p.value) ? '' : 'Use letters and numbers');
        var big = [].slice.call(f.querySelectorAll('input[type=file]')).filter(function (i) { return i.files[0] && i.files[0].size > 10485760; });
        big.forEach(function (i) { i.setCustomValidity('File is bigger than 10 MB'); });
        if (!f.checkValidity()) { ev.preventDefault(); ev.stopPropagation(); var bad = f.querySelector(':invalid'); if (bad) bad.focus(); }
        f.classList.add('was-validated');
        if (f.checkValidity()) { var b = document.getElementById('regBtn'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Sending… please wait'; }
    });
    f.querySelectorAll('input[type=file]').forEach(function (i) { i.addEventListener('change', function () { i.setCustomValidity(''); }); });
})();
</script>
<?php echo site_consent_and_analytics($conn, ''); ?>
</body>
</html>
