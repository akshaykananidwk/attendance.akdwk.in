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
        $alt = preg_replace('/\D/', '', (string) ($P['alt_phone'] ?? ''));
        $gender = (string) ($P['gender'] ?? '');
        $dob = (string) ($P['dob'] ?? '');
        $email = trim((string) ($P['email'] ?? ''));
        $address = trim((string) ($P['address'] ?? ''));
        $city = trim((string) ($P['city'] ?? ''));
        $qual = trim((string) ($P['qualification'] ?? ''));
        $exp = trim((string) ($P['experience'] ?? ''));
        $branch = (int) ($P['branch_id'] ?? ($branches[0]['id'] ?? 0));
        $join = (string) ($P['expected_join'] ?? '');
        $sStart = (string) ($P['shift_start'] ?? '');
        $sEnd = (string) ($P['shift_end'] ?? '');
        $bike = !empty($P['has_bike']) ? 1 : 0;
        $emName = trim((string) ($P['emergency_name'] ?? ''));
        $emPhone = preg_replace('/\D/', '', (string) ($P['emergency_phone'] ?? ''));
        $bHolder = trim((string) ($P['bank_holder'] ?? ''));
        $bName = trim((string) ($P['bank_name'] ?? ''));
        $bAcc = preg_replace('/\D/', '', (string) ($P['bank_account'] ?? ''));
        $bIfsc = strtoupper(trim((string) ($P['bank_ifsc'] ?? '')));
        $pass = (string) ($P['password'] ?? '');

        $age = v_date($dob) ? (int) date_diff(date_create($dob), date_create('today'))->y : -1;
        $checks = [
            'Write your full name (2–100 letters).' => mb_strlen($name) >= 2 && mb_strlen($name) <= 100 && !preg_match('/[<>{}]/', $name),
            'WhatsApp number must be 10–15 digits.' => preg_match('/^\d{10,15}$/', $phone) === 1,
            'Alternate number must be 10–15 digits.' => $alt === '' || preg_match('/^\d{10,15}$/', $alt) === 1,
            'Choose gender.' => in_array($gender, ['male', 'female', 'other'], true),
            'Date of birth is not valid (age must be 14–80).' => $age >= 14 && $age <= 80,
            'Email is not valid.' => $email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
            'Write your full address.' => mb_strlen($address) >= 5 && mb_strlen($address) <= 300,
            'Write your city / village.' => mb_strlen($city) >= 2 && mb_strlen($city) <= 80,
            'Choose a branch.' => !$branches || in_array($branch, array_map('intval', array_column($branches, 'id')), true),
            'Joining date is not valid.' => v_date($join) && $join >= date('Y-m-d', strtotime('-30 days')) && $join <= date('Y-m-d', strtotime('+180 days')),
            'Choose your work start time.' => v_time($sStart, false),
            'Work end time is not valid.' => v_time($sEnd),
            'Emergency contact name and number (10–15 digits) are needed.' => mb_strlen($emName) >= 2 && preg_match('/^\d{10,15}$/', $emPhone) === 1,
            'Bank account number must be 9–18 digits.' => $bAcc === '' || preg_match('/^\d{9,18}$/', $bAcc) === 1,
            'IFSC code looks wrong (example: SBIN0001234).' => $bAcc === '' || preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $bIfsc) === 1,
            'Password: at least 8 characters with letters and numbers.' => validate_password_complexity($pass),
            'The two passwords do not match.' => $pass === (string) ($P['password2'] ?? ''),
            'Please accept the Privacy Policy and Terms.' => !empty($P['agree']),
            'Text is too long.' => mb_strlen($qual) <= 120 && mb_strlen($exp) <= 300 && mb_strlen($bHolder) <= 100 && mb_strlen($bName) <= 100,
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
                $accEnc = $bAcc !== '' ? app_encrypt($bAcc) : null;
                $last4 = $bAcc !== '' ? substr($bAcc, -4) : null;
                $bIfscV = $bAcc !== '' ? $bIfsc : null;
                $n = static fn (string $v) => $v === '' ? null : $v;
                $altV = $n($alt);
                $emailV = $n($email);
                $qualV = $n($qual);
                $expV = $n($exp);
                $bHolderV = $n($bHolder);
                $bNameV = $n($bName);
                $st = $conn->prepare("INSERT INTO staff_profiles (user_id, company_id, source, reg_status, registered_at, docs_required, docs_due_at, gender, dob, email, alt_phone, address, city,
                        qualification, experience, preferred_branch_id, expected_join, has_bike, emergency_name, emergency_phone, bank_holder, bank_name, bank_ifsc, bank_account_enc, bank_account_last4)
                    VALUES (?, ?, 'self', 'pending', ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $st->bind_param('iissssssssssisisssssss', $uid, $cid, $now, $due, $gender, $dob, $emailV, $altV, $address, $city, $qualV, $expV, $bId, $join, $bike, $emName, $emPhone, $bHolderV, $bNameV, $bIfscV, $accEnc, $last4);
                $st->execute();
                $st->close();
                $conn->commit();
            } catch (Throwable $ex) {
                $conn->rollback();
                error_log('registration failed: ' . $ex->getMessage());
                $errors[] = 'Could not save the form. Please try again.';
                $uid = 0;
            }
            if (!$errors && $uid) {
                $docErr = [];
                foreach (array_keys(staff_doc_types()) as $t) {
                    if (!empty($_FILES['doc_' . $t]['name'])) {
                        $err = staff_doc_save($conn, $uid, $cid, $t, $_FILES['doc_' . $t]);
                        if ($err !== '') {
                            $docErr[] = staff_doc_types()[$t][0] . ': ' . $err;
                        }
                    }
                }
                write_audit_log($conn, 'registration.submit', "user={$uid} branch={$branch}", 'user', (string) $uid);
                $adm = $conn->query('SELECT admin_mobile FROM settings LIMIT 1');
                $admMobile = $adm ? (string) ($adm->fetch_row()[0] ?? '') : '';
                if ($admMobile !== '' && function_exists('sendWhatsAppAsync')) {
                    sendWhatsAppAsync($admMobile, "🆕 New staff registration\n{$name} ({$phone})\nCity: {$city}\nPlease review in Admin → New Registrations.");
                }
                // log the applicant in so they can upload documents and see the status
                session_regenerate_on_login();
                $_SESSION['user_id'] = $uid;
                $_SESSION['name'] = $name;
                $_SESSION['role'] = 'applicant';
                $_SESSION['company_id'] = $cid;
                $_SESSION['branch_id'] = $bId;
                $_SESSION['flash_docs'] = $docErr;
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
    <a href="login.php" class="btn btn-sm btn-light fw-bold">Login</a>
</header>
<main class="reg-wrap" id="main">
    <h1 class="h3 fw-bold mb-1">New staff joining form</h1>
    <p class="text-muted mb-3">નવા સ્ટાફ માટે ફોર્મ ભરો. Admin તમારું ફોર્મ જોઈને approve કરશે અને પગાર નક્કી કરશે.</p>

    <?php if (!$ready): ?>
        <div class="alert alert-warning">Registration is being set up. Please try later.</div>
    <?php elseif (!$open): ?>
        <div class="alert alert-info">New registrations are closed right now. Please contact the office.</div>
    <?php else: ?>
    <?php if ($errors): ?>
        <div class="alert alert-danger" role="alert"><b>Please correct:</b><ul class="mb-0"><?php foreach ($errors as $er): ?><li><?php echo $e($er); ?></li><?php endforeach; ?></ul>
        <?php if (!empty($_FILES)): ?><div class="small mt-1">Files you selected must be chosen again (or upload them later after registering).</div><?php endif; ?></div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data" class="needs-validation" novalidate id="regForm">
        <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
        <input type="hidden" name="register" value="1">
        <?php echo honeypot_html('register'); ?>

        <section class="reg-card">
            <h2 class="reg-h"><span>1</span> Personal details</h2>
            <div class="row g-3">
                <div class="col-12"><label class="form-label" for="name">Full name *</label><input class="form-control" id="name" name="name" required maxlength="100" value="<?php echo $val('name'); ?>" autocomplete="name"></div>
                <div class="col-md-6"><label class="form-label" for="phone">WhatsApp number * <small class="text-muted">(you will log in with this)</small></label><input class="form-control" id="phone" name="phone" required inputmode="tel" pattern="[0-9 +]{10,18}" value="<?php echo $val('phone'); ?>" autocomplete="tel"></div>
                <div class="col-md-6"><label class="form-label" for="alt_phone">Alternate number</label><input class="form-control" id="alt_phone" name="alt_phone" inputmode="tel" pattern="[0-9 +]{10,18}" value="<?php echo $val('alt_phone'); ?>"></div>
                <div class="col-6 col-md-4"><label class="form-label" for="gender">Gender *</label><select class="form-select" id="gender" name="gender" required><option value="">Choose…</option><?php foreach (['male' => 'Male / પુરુષ', 'female' => 'Female / સ્ત્રી', 'other' => 'Other'] as $k => $l): ?><option value="<?php echo $k; ?>" <?php echo ($P['gender'] ?? '') === $k ? 'selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></div>
                <div class="col-6 col-md-4"><label class="form-label" for="dob">Date of birth *</label><input type="date" class="form-control" id="dob" name="dob" required max="<?php echo date('Y-m-d', strtotime('-14 years')); ?>" value="<?php echo $val('dob'); ?>"></div>
                <div class="col-md-4"><label class="form-label" for="email">Email</label><input type="email" class="form-control" id="email" name="email" maxlength="120" value="<?php echo $val('email'); ?>" autocomplete="email"></div>
                <div class="col-md-8"><label class="form-label" for="address">Full address *</label><input class="form-control" id="address" name="address" required minlength="5" maxlength="300" value="<?php echo $val('address'); ?>" autocomplete="street-address"></div>
                <div class="col-md-4"><label class="form-label" for="city">City / village *</label><input class="form-control" id="city" name="city" required maxlength="80" value="<?php echo $val('city'); ?>"></div>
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
                <div class="col-12 small text-muted mt-0">Choose the timing you can work. The admin will confirm it.</div>
                <div class="col-md-6"><label class="form-label" for="qualification">Education</label><input class="form-control" id="qualification" name="qualification" maxlength="120" placeholder="e.g. 12th, B.Com, ITI" value="<?php echo $val('qualification'); ?>"></div>
                <div class="col-md-6"><label class="form-label" for="experience">Work experience</label><input class="form-control" id="experience" name="experience" maxlength="300" placeholder="e.g. 2 years in mobile shop" value="<?php echo $val('experience'); ?>"></div>
                <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="has_bike" value="1" id="has_bike" <?php echo !empty($P['has_bike']) ? 'checked' : ''; ?>><label class="form-check-label" for="has_bike">🏍 I have my own bike / scooter for office work</label></div></div>
            </div>
        </section>

        <section class="reg-card">
            <h2 class="reg-h"><span>3</span> Emergency contact &amp; bank</h2>
            <div class="row g-3">
                <div class="col-md-6"><label class="form-label" for="emergency_name">Emergency contact name *</label><input class="form-control" id="emergency_name" name="emergency_name" required maxlength="100" placeholder="Father / mother / spouse" value="<?php echo $val('emergency_name'); ?>"></div>
                <div class="col-md-6"><label class="form-label" for="emergency_phone">Emergency contact number *</label><input class="form-control" id="emergency_phone" name="emergency_phone" required inputmode="tel" pattern="[0-9 +]{10,18}" value="<?php echo $val('emergency_phone'); ?>"></div>
                <div class="col-md-6"><label class="form-label" for="bank_holder">Bank account holder name</label><input class="form-control" id="bank_holder" name="bank_holder" maxlength="100" value="<?php echo $val('bank_holder'); ?>"></div>
                <div class="col-md-6"><label class="form-label" for="bank_name">Bank name</label><input class="form-control" id="bank_name" name="bank_name" maxlength="100" value="<?php echo $val('bank_name'); ?>"></div>
                <div class="col-md-6"><label class="form-label" for="bank_account">Account number</label><input class="form-control" id="bank_account" name="bank_account" inputmode="numeric" pattern="[0-9 ]{9,22}" autocomplete="off" value="<?php echo $val('bank_account'); ?>"></div>
                <div class="col-md-6"><label class="form-label" for="bank_ifsc">IFSC code</label><input class="form-control text-uppercase" id="bank_ifsc" name="bank_ifsc" maxlength="11" pattern="[A-Za-z]{4}0[A-Za-z0-9]{6}" placeholder="SBIN0001234" value="<?php echo $val('bank_ifsc'); ?>"></div>
                <div class="col-12 small text-muted mt-1"><i class="bi bi-lock"></i> The account number is stored encrypted and only the admin can see it.</div>
            </div>
        </section>

        <section class="reg-card">
            <h2 class="reg-h"><span>4</span> Documents</h2>
            <div class="alert alert-warning small py-2"><i class="bi bi-clock-history"></i> You can upload now or later, but <b>all documents must be uploaded within <?php echo STAFF_DOCS_HOURS; ?> hours</b>. After that your staff app will open only the document page until they are uploaded.</div>
            <div class="row g-3">
                <?php foreach (staff_doc_types() as $t => [$label, $hint, $docOk]): ?>
                <div class="col-md-6"><label class="form-label" for="doc_<?php echo $t; ?>"><?php echo $e($label); ?></label>
                    <input type="file" class="form-control" id="doc_<?php echo $t; ?>" name="doc_<?php echo $t; ?>" accept="<?php echo $t === 'resume' ? 'image/*,.pdf,.doc,.docx' : ($docOk ? 'image/*,.pdf' : 'image/*'); ?>" <?php echo $t === 'photo' ? 'capture="user"' : ''; ?>>
                    <div class="form-text"><?php echo $e($hint); ?> · max 10 MB</div></div>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="reg-card">
            <h2 class="reg-h"><span>5</span> Login password</h2>
            <div class="row g-3">
                <div class="col-md-6"><label class="form-label" for="password">Password *</label><input type="password" class="form-control" id="password" name="password" required minlength="8" autocomplete="new-password" placeholder="Min 8 characters, letters + numbers"></div>
                <div class="col-md-6"><label class="form-label" for="password2">Type password again *</label><input type="password" class="form-control" id="password2" name="password2" required minlength="8" autocomplete="new-password"></div>
                <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="agree" value="1" id="agree" required><label class="form-check-label" for="agree">I agree to the <a href="privacy.php" target="_blank">Privacy Policy</a> and <a href="terms.php" target="_blank">Terms</a>, and the details I give are true. *</label></div></div>
                <div class="col-12"><?php echo spam_check_html($conn, 'register', ''); ?></div>
            </div>
        </section>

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
