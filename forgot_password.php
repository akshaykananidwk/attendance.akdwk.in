<?php
/**
 * Forgot password via WhatsApp OTP.
 * Protection: CAPTCHA + honeypot before an OTP is sent, OTP send limits per number and per IP,
 * max 5 OTP tries, OTP stored hashed, same answer for registered / unknown numbers (no enumeration).
 */
session_start();
require_once 'db.php';

const OTP_TTL = 300;
const OTP_MAX_TRIES = 5;

$error = '';
$success = '';
$step = 1; // 1: request OTP, 2: verify OTP + new password, 3: done

function fp_clear(): void
{
    unset($_SESSION['reset_otp_hash'], $_SESSION['reset_phone'], $_SESSION['reset_otp_expiry'], $_SESSION['reset_tries'], $_SESSION['reset_uid']);
}

if (isset($_SESSION['reset_phone'], $_SESSION['reset_otp_expiry'])) {
    if (time() < (int) $_SESSION['reset_otp_expiry']) {
        $step = 2;
    } else {
        fp_clear();
        $error = 'Your OTP expired. Please request a new one.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token((string) ($_POST['csrf_token'] ?? ''))) {
        die('CSRF Token validation failed.');
    }

    if (isset($_POST['request_otp'])) {
        $phone = preg_replace('/[^0-9A-Za-z@._-]/', '', trim((string) ($_POST['phone'] ?? '')));
        $ipKey = 'otp_ip:' . get_request_ip();
        $phKey = 'otp_ph:' . $phone;
        $lock = max(throttle_locked($conn, $ipKey), throttle_locked($conn, $phKey));
        if (!honeypot_ok('forgot')) {
            $error = 'Please try again.';
        } elseif (!spam_check_verify($conn, 'forgot')) {
            $error = turnstile_enabled($conn) ? 'Security check failed. Please tick the "Verify you are human" box and try again.' : 'Security code is wrong. Please type the characters shown in the image.';
        } elseif ($lock > 0) {
            $error = 'Too many OTP requests. Please try again after ' . security_wait_text($lock) . '.';
        } elseif ($phone === '') {
            $error = 'Please enter your WhatsApp number.';
        } else {
            throttle_hit($conn, $ipKey, 10, 3600, 3600, 'otp-ip');
            throttle_hit($conn, $phKey, 3, 1800, 1800, 'otp-phone');
            $stmt = $conn->prepare("SELECT id, name FROM users WHERE phone_number = ? AND COALESCE(account_status, 'active') <> 'disabled' LIMIT 1");
            $stmt->bind_param('s', $phone);
            $stmt->execute();
            $user = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            $_SESSION['reset_phone'] = $phone;
            $_SESSION['reset_otp_expiry'] = time() + OTP_TTL;
            $_SESSION['reset_tries'] = 0;
            $_SESSION['reset_otp_hash'] = null;
            $_SESSION['reset_uid'] = 0;
            if ($user) {
                $otp = (string) random_int(100000, 999999);
                $_SESSION['reset_otp_hash'] = hash_hmac('sha256', $otp, session_id() . '|otp');
                $_SESSION['reset_uid'] = (int) $user['id'];
                sendWhatsAppDirectMessage($phone, 'Your ' . app_brand() . " password reset OTP is *$otp*. It is valid for 5 minutes. Do not share it with anyone.");
                write_audit_log($conn, 'security.otp_sent', 'password reset OTP', 'user', (string) $user['id']);
            }
            // Same answer whether or not the number exists (bots cannot discover numbers)
            $success = 'If this number is registered, an OTP has been sent to its WhatsApp.';
            $step = 2;
        }
    } elseif (isset($_POST['reset_password'])) {
        $otpIn = preg_replace('/\D/', '', (string) ($_POST['otp'] ?? ''));
        $new = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');
        if ($step !== 2) {
            $error = 'Session expired. Please request a new OTP.';
            $step = 1;
        } else {
            $_SESSION['reset_tries'] = (int) ($_SESSION['reset_tries'] ?? 0) + 1;
            $valid = !empty($_SESSION['reset_otp_hash']) && hash_equals((string) $_SESSION['reset_otp_hash'], hash_hmac('sha256', $otpIn, session_id() . '|otp'));
            if (!$valid) {
                if ($_SESSION['reset_tries'] >= OTP_MAX_TRIES) {
                    fp_clear();
                    $error = 'Too many wrong OTP attempts. Please request a new OTP.';
                    $step = 1;
                } else {
                    $error = 'Invalid OTP. ' . (OTP_MAX_TRIES - $_SESSION['reset_tries']) . ' attempt(s) left.';
                }
            } elseif (!validate_password_complexity($new)) {
                $error = 'Password must be at least 8 characters and contain letters and numbers.';
            } elseif ($new !== $confirm) {
                $error = 'Passwords do not match.';
            } else {
                $uid = (int) $_SESSION['reset_uid'];
                $hash = password_hash($new, PASSWORD_DEFAULT);
                $stmt = $conn->prepare('UPDATE users SET password = ? WHERE id = ?');
                $stmt->bind_param('si', $hash, $uid);
                if ($stmt->execute()) {
                    remember_revoke_user($conn, $uid);
                    throttle_clear($conn, 'login_ph:' . (string) $_SESSION['reset_phone']);
                    $_SESSION['user_id'] = $uid; // so the audit row names the user
                    write_audit_log($conn, 'security.password_reset', 'password reset with WhatsApp OTP', 'user', (string) $uid);
                    unset($_SESSION['user_id']);
                    fp_clear();
                    $success = 'Password changed successfully! You can now log in.';
                    $step = 3;
                } else {
                    $error = 'Failed to update password. Please try again.';
                }
                $stmt->close();
            }
        }
    } elseif (isset($_POST['cancel_reset'])) {
        fp_clear();
        header('Location: login.php');
        exit();
    }
}

$csrf_token = generate_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Reset Password | <?php echo htmlspecialchars(app_brand()); ?></title>
    <meta name="robots" content="noindex, nofollow">
    <meta name="description" content="Reset your <?php echo htmlspecialchars(app_brand()); ?> password with a WhatsApp OTP.">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/login.css?v=<?php echo app_asset_version('assets/css/login.css'); ?>">
    <style>
        .lg-ok { display: flex; gap: 8px; margin-bottom: 10px; padding: 8px 12px; border-radius: 12px; font-size: .84rem; font-weight: 600; background: rgba(16,185,129,.22); border: 1px solid rgba(52,211,153,.55); color: #d1fae5; }
        .lg-sec { width: 100%; height: 46px; margin-top: 8px; border-radius: 13px; border: 1px solid rgba(255,255,255,.35); background: transparent; color: #fff; font-weight: 700; display: flex; align-items: center; justify-content: center; text-decoration: none; }
        .lg-sec:hover { background: rgba(255,255,255,.08); color: #fff; }
        .captcha-box label { color: #fff; }
        .captcha-box input { background: rgba(6,14,52,.42) !important; color: #fff !important; border-color: rgba(255,255,255,.3) !important; }
        .captcha-box input::placeholder { color: rgba(220,228,255,.7); }
        .captcha-refresh { color: #fff !important; border-color: rgba(255,255,255,.35) !important; }
        .lg-steps { display: flex; justify-content: center; gap: 6px; margin-bottom: 12px; }
        .lg-steps span { width: 28px; height: 5px; border-radius: 5px; background: rgba(255,255,255,.25); }
        .lg-steps span.on { background: #60a5fa; }
    </style>
    <?php echo app_pwa_head(); ?>
</head>
<body>
<div class="login-page">
    <div class="lg-lang"><?php echo i18n_picker('i18n-light'); ?></div>
    <main class="login-main" aria-labelledby="fpTitle">
        <header class="lg-brand">
            <h1 class="lg-title">Krishna <span>Attendance</span></h1>
            <p class="lg-sub">Attendance &amp; Payroll System</p>
        </header>
        <section class="lg-card">
            <h2 id="fpTitle"><i class="bi bi-shield-lock" aria-hidden="true"></i> Reset Password</h2>
            <p class="lg-lead"><?php echo $step === 1 ? 'We will send an OTP to your WhatsApp' : ($step === 2 ? 'Enter the OTP and your new password' : 'All done!'); ?></p>
            <div class="lg-steps" aria-hidden="true"><span class="<?php echo $step >= 1 ? 'on' : ''; ?>"></span><span class="<?php echo $step >= 2 ? 'on' : ''; ?>"></span><span class="<?php echo $step >= 3 ? 'on' : ''; ?>"></span></div>
            <?php if ($error !== ''): ?><div class="lg-alert" role="alert"><i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i><span><?php echo htmlspecialchars($error); ?></span></div><?php endif; ?>
            <?php if ($success !== ''): ?><div class="lg-ok" role="status"><i class="bi bi-check-circle-fill" aria-hidden="true"></i><span><?php echo htmlspecialchars($success); ?></span></div><?php endif; ?>

            <?php if ($step === 1): ?>
            <form method="POST" action="" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                <?php echo honeypot_html('forgot'); ?>
                <label class="lg-label" for="phone">WhatsApp Number</label>
                <div class="lg-field"><i class="bi bi-whatsapp lg-icon wa" aria-hidden="true"></i>
                    <input type="text" id="phone" name="phone" inputmode="tel" placeholder="Registered WhatsApp number" required value="<?php echo htmlspecialchars((string) ($_POST['phone'] ?? '')); ?>">
                </div>
                <?php echo spam_check_html($conn, 'forgot'); ?>
                <button type="submit" name="request_otp" value="1" class="lg-btn mt-2"><i class="bi bi-whatsapp" aria-hidden="true"></i> Send OTP</button>
                <a href="login.php" class="lg-sec">Back to login</a>
            </form>
            <?php elseif ($step === 2): ?>
            <form method="POST" action="" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                <p class="small text-center mb-2" style="color:var(--lg-soft)">Number: <b><?php echo htmlspecialchars((string) $_SESSION['reset_phone']); ?></b> · valid 5 minutes</p>
                <label class="lg-label" for="otp">6-digit OTP</label>
                <div class="lg-field"><i class="bi bi-chat-dots lg-icon" aria-hidden="true"></i>
                    <input type="text" id="otp" name="otp" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="\d{6}" placeholder="123456" required>
                </div>
                <label class="lg-label" for="new_password">New password</label>
                <div class="lg-field"><i class="bi bi-lock lg-icon" aria-hidden="true"></i>
                    <input type="password" id="new_password" name="new_password" autocomplete="new-password" minlength="8" placeholder="Min 8 characters, letters + numbers" required>
                </div>
                <label class="lg-label" for="confirm_password">Confirm new password</label>
                <div class="lg-field"><i class="bi bi-lock lg-icon" aria-hidden="true"></i>
                    <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" minlength="8" placeholder="Type it again" required>
                </div>
                <button type="submit" name="reset_password" value="1" class="lg-btn"><i class="bi bi-check-circle" aria-hidden="true"></i> Reset Password</button>
                <button type="submit" name="cancel_reset" value="1" class="lg-sec" formnovalidate>Cancel</button>
            </form>
            <?php else: ?>
                <a href="login.php" class="lg-btn text-decoration-none"><i class="bi bi-box-arrow-in-right" aria-hidden="true"></i> Go to login</a>
            <?php endif; ?>
        </section>
    </main>
    <footer class="login-footer">© <?php echo date('Y'); ?> <?php echo htmlspecialchars(app_brand()); ?>. All Rights Reserved.<br><a href="privacy.php">Privacy Policy</a> · <a href="terms.php">Terms &amp; Conditions</a></footer>
</div>
<?php echo site_consent_and_analytics($conn); ?>
</body>
</html>
