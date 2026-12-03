<?php
session_start();
require_once '../db.php';
check_access(['admin', 'manager', 'hr']);

$company_id = (int) get_company_id();
$me = (int) $_SESSION['user_id'];
$isAdmin = ($_SESSION['role'] ?? '') === 'admin';
$canApprove = in_array($_SESSION['role'] ?? '', ['admin', 'manager'], true);
$ready = registration_ready($conn);
$e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$message = '';
$alert = static fn (string $t, string $m) => "<div class='alert alert-{$t} fw-semibold'>" . htmlspecialchars($m) . '</div>';
$id = (int) ($_GET['id'] ?? $_POST['user_id'] ?? 0);

/** user + profile of this company (applicant or staff) */
$load = static function (int $uid) use ($conn, $company_id): ?array {
    // staff added from Admin → Staff have no profile yet: create one so their documents can be managed here
    $chk = $conn->prepare("SELECT id FROM users WHERE id = ? AND company_id = ? AND role = 'staff'");
    $chk->bind_param('ii', $uid, $company_id);
    $chk->execute();
    if ($chk->get_result()->fetch_row()) {
        staff_profile_ensure($conn, $uid, $company_id);
    }
    $chk->close();
    $st = $conn->prepare("SELECT u.*, p.* , u.id AS uid FROM users u JOIN staff_profiles p ON p.user_id = u.id WHERE u.id = ? AND u.company_id = ? AND u.role IN ('applicant','staff')");
    $st->bind_param('ii', $uid, $company_id);
    $st->execute();
    $r = $st->get_result()->fetch_assoc() ?: null;
    $st->close();

    return $r;
};

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        die('CSRF Token validation failed.');
    }
    $act = (string) ($_POST['act'] ?? '');
    if (!$canApprove) {
        $message = $alert('danger', 'Only admin or manager can change registrations.');
    } elseif ($act === 'toggle_open') {
        $v = !empty($_POST['open']) ? 1 : 0;
        $conn->query("UPDATE settings SET registration_open = {$v}");
        write_audit_log($conn, 'registration.toggle', "open={$v}");
        $message = $alert('success', $v ? 'Registration form is ON.' : 'Registration form is OFF.');
    } elseif ($R = $load($id)) {
        if ($act === 'approve' && $R['role'] === 'applicant') {
            $type = in_array($_POST['salary_type'] ?? '', ['hourly', 'monthly'], true) ? $_POST['salary_type'] : '';
            $amt = $_POST['salary_amount'] ?? '';
            $join = (string) ($_POST['join_date'] ?? '');
            $s1 = (string) ($_POST['shift_start'] ?? '');
            $s2 = (string) ($_POST['shift_end'] ?? '');
            $mode = in_array($_POST['attendance_mode'] ?? '', ['self', 'auto', 'manual'], true) ? $_POST['attendance_mode'] : 'self';
            $branch = (int) ($_POST['branch_id'] ?? 0);
            $off = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['weekly_off'] ?? [])), static fn ($d) => $d >= 0 && $d <= 6)));
            sort($off);
            $offS = implode(',', $off);
            $inc = max(0, round((float) ($_POST['rate_increment'] ?? 0), 2));
            $bike = !empty($_POST['travel_enabled']) ? 1 : 0;
            $brate = round(max(0, min(1000, (float) ($_POST['travel_rate_per_km'] ?? 0))), 2);
            $errs = array_keys(array_filter([
                'Choose Hourly or Monthly.' => $type === '',
                'Salary / rate must be more than 0.' => !v_amount($amt, 0.01, 10000000),
                'Joining date is not valid.' => !v_date($join),
                'Shift times must be HH:MM.' => !v_time($s1, false) || !v_time($s2),
                'Choose a valid branch.' => $branch > 0 && !$conn->query("SELECT id FROM branches WHERE id = {$branch} AND company_id = {$company_id}")->fetch_row(),
            ]));
            if ($errs) {
                $message = "<div class='alert alert-danger fw-semibold'>Not approved: " . htmlspecialchars(implode(' ', $errs)) . '</div>';
            } else {
                $amt = round((float) $amt, 2);
                $s1 = strlen($s1) === 5 ? $s1 . ':00' : $s1;
                $s2v = $s2 === '' ? null : (strlen($s2) === 5 ? $s2 . ':00' : $s2);
                $bId = $branch ?: ($R['branch_id'] ?: null);
                $autoFrom = $mode === 'auto' ? min($join, date('Y-m-d')) : null;
                $conn->begin_transaction();
                $st = $conn->prepare("UPDATE users SET role = 'staff', account_status = 'active', login_allowed = 1, msg_active = 1, salary_type = ?, salary_amount = ?, join_date = ?, shift_start_time = ?, branch_id = ?,
                        attendance_mode = ?, weekly_off = ?, rate_increment = ?, auto_attendance_from = ? WHERE id = ? AND company_id = ? AND role = 'applicant'");
                $st->bind_param('sdssissdsii', $type, $amt, $join, $s1, $bId, $mode, $offS, $inc, $autoFrom, $id, $company_id);
                $st->execute();
                $done = $st->affected_rows;
                $st->close();
                if ($done) {
                    if (db_column_exists($conn, 'users', 'shift_end_time')) {
                        $st = $conn->prepare('UPDATE users SET shift_end_time = ? WHERE id = ?');
                        $st->bind_param('si', $s2v, $id);
                        $st->execute();
                        $st->close();
                    }
                    if (db_column_exists($conn, 'users', 'travel_enabled')) {
                        $st = $conn->prepare('UPDATE users SET travel_enabled = ?, travel_rate_per_km = ? WHERE id = ?');
                        $st->bind_param('idi', $bike, $brate, $id);
                        $st->execute();
                        $st->close();
                    }
                    $now = date('Y-m-d H:i:s');
                    $st = $conn->prepare("UPDATE staff_profiles SET reg_status = 'approved', approved_at = ?, approved_by = ?, reject_reason = NULL WHERE user_id = ?");
                    $st->bind_param('sii', $now, $me, $id);
                    $st->execute();
                    $st->close();
                }
                $conn->commit();
                if ($done) {
                    write_audit_log($conn, 'registration.approve', "user={$id} type={$type} amount={$amt} mode={$mode}", 'user', (string) $id);
                    $st8 = staff_docs_state($conn, $id);
                    $docLine = $st8['pending'] ? "\nPlease complete " . $st8['pending'] . ' pending item(s) (documents / profile) in the app before ' . date('d M, h:i A', $st8['due_ts']) . '.' : '';
                    if (function_exists('sendWhatsAppAsync')) {
                        sendWhatsAppAsync((string) $R['phone_number'], "✅ Welcome to " . app_brand() . ", {$R['name']}!\nYour joining is approved. Log in with your number {$R['phone_number']}.\nShift: " . date('h:i A', strtotime($s1)) . ($s2v ? ' – ' . date('h:i A', strtotime($s2v)) : '') . $docLine);
                    }
                    $message = $alert('success', "{$R['name']} is approved and added to staff. They can log in now.");
                } else {
                    $message = $alert('warning', 'Already approved.');
                }
            }
        } elseif ($act === 'reject' && $R['role'] === 'applicant') {
            $reason = mb_substr(trim((string) ($_POST['reason'] ?? '')), 0, 255);
            $st = $conn->prepare("UPDATE staff_profiles SET reg_status = 'rejected', reject_reason = ? WHERE user_id = ?");
            $st->bind_param('si', $reason, $id);
            $st->execute();
            $st->close();
            write_audit_log($conn, 'registration.reject', "user={$id} reason=" . mb_substr($reason, 0, 80), 'user', (string) $id);
            $message = $alert('success', 'Application rejected. The person sees the reason when they log in.');
        } elseif ($act === 'reopen' && $R['role'] === 'applicant') {
            $conn->query("UPDATE staff_profiles SET reg_status = 'pending', reject_reason = NULL WHERE user_id = {$id}");
            $message = $alert('success', 'Application moved back to pending.');
        } elseif ($act === 'extend') {
            $base = max(time(), strtotime((string) $R['docs_due_at']) ?: time());
            $due = date('Y-m-d H:i:s', $base + STAFF_DOCS_HOURS * 3600);
            $st = $conn->prepare('UPDATE staff_profiles SET docs_due_at = ? WHERE user_id = ?');
            $st->bind_param('si', $due, $id);
            $st->execute();
            $st->close();
            write_audit_log($conn, 'registration.extend', "user={$id} due={$due}", 'user', (string) $id);
            $message = $alert('success', 'Document deadline extended to ' . date('d M Y, h:i A', strtotime($due)) . '.');
        } elseif ($act === 'not_required') {
            $v = !empty($_POST['required']) ? 1 : 0;
            if ($v) {
                $due = staff_docs_request($conn, $id, $company_id); // fresh 72 hours from now, never an instant lock
                if (function_exists('sendWhatsAppAsync')) {
                    sendWhatsAppAsync((string) $R['phone_number'], '📄 Please upload your documents and fill your details in the app (My Profile) before ' . date('d M, h:i A', strtotime($due)) . '. Photo, Aadhaar (front + back), bank passbook / cheque and resume.');
                }
                $message = $alert('success', 'Documents requested. Deadline: ' . date('d M Y, h:i A', strtotime($due)) . ' (WhatsApp sent).');
            } else {
                $conn->query("UPDATE staff_profiles SET docs_required = 0 WHERE user_id = {$id}");
                $message = $alert('success', 'Documents are no longer required for this person (panel will not lock).');
            }
        } elseif (in_array($act, ['doc_ok', 'doc_reject'], true)) {
            $did = (int) ($_POST['doc_id'] ?? 0);
            $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 255);
            $status = $act === 'doc_ok' ? 'approved' : 'rejected';
            $now = date('Y-m-d H:i:s');
            $st = $conn->prepare("UPDATE staff_documents SET status = ?, admin_note = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ? AND user_id = ? AND company_id = ? AND status <> 'replaced'");
            $st->bind_param('ssisiii', $status, $note, $me, $now, $did, $id, $company_id);
            $st->execute();
            $st->close();
            if ($status === 'rejected') {
                // give a fresh window to upload again, never less than 24 hours from now
                $due = date('Y-m-d H:i:s', max(strtotime((string) $R['docs_due_at']) ?: 0, time() + 24 * 3600));
                $st = $conn->prepare('UPDATE staff_profiles SET docs_due_at = ? WHERE user_id = ?');
                $st->bind_param('si', $due, $id);
                $st->execute();
                $st->close();
                if (function_exists('sendWhatsAppAsync')) {
                    $tl = staff_doc_types()[(string) $conn->query("SELECT doc_type FROM staff_documents WHERE id = {$did}")->fetch_row()[0]][0] ?? 'A document';
                    sendWhatsAppAsync((string) $R['phone_number'], "⚠️ {$tl} needs to be uploaded again." . ($note !== '' ? "\nReason: {$note}" : '') . "\nPlease upload it in the app before " . date('d M, h:i A', strtotime($due)) . '.');
                }
            }
            write_audit_log($conn, 'staff_doc.' . $status, "doc={$did} user={$id}", 'user', (string) $id);
            $message = $alert('success', $status === 'approved' ? 'Document verified.' : 'Document rejected — the person is asked to upload it again.');
        }
    } else {
        $message = $alert('danger', 'Registration not found.');
    }
}

/* ---------- data ---------- */
$tab = in_array($_GET['tab'] ?? '', ['pending', 'rejected', 'approved'], true) ? $_GET['tab'] : 'pending';
$counts = ['pending' => 0, 'rejected' => 0, 'approved' => 0];
$rows = [];
$open = $ready && registration_open($conn);
$branches = [];
if ($ready) {
    $r = $conn->query("SELECT p.reg_status, COUNT(*) FROM staff_profiles p JOIN users u ON u.id = p.user_id WHERE u.company_id = {$company_id} AND p.source = 'self' GROUP BY p.reg_status");
    while ($r && ($x = $r->fetch_row())) {
        $counts[$x[0]] = (int) $x[1];
    }
    $st = $conn->prepare("SELECT u.id, u.name, u.phone_number, u.role, u.shift_start_time, p.city, p.registered_at, p.reg_status, p.docs_due_at, p.expected_join
        FROM staff_profiles p JOIN users u ON u.id = p.user_id WHERE u.company_id = ? AND p.source = 'self' AND p.reg_status = ? ORDER BY p.registered_at DESC LIMIT 300");
    $st->bind_param('is', $company_id, $tab);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    $br = $conn->query("SELECT id, name FROM branches WHERE company_id = {$company_id} ORDER BY id");
    while ($br && ($b = $br->fetch_assoc())) {
        $branches[] = $b;
    }
}
$R = ($ready && $id) ? $load($id) : null;
$state = $R ? staff_docs_state($conn, (int) $R['uid']) : null;
$link = site_base_url() . '/register.php';
$csrf = generate_csrf_token();
$days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>New Registrations | <?php echo $e(app_brand()); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link rel="stylesheet" href="../assets/saas_theme.css?v=<?php echo app_asset_version(); ?>">
    <link rel="stylesheet" href="../assets/css/register.css?v=<?php echo app_asset_version('assets/css/register.css'); ?>">
    <?php echo app_pwa_head(); ?>
</head>
<body>
<div class="saas-sidebar-backdrop" id="saasSidebarBackdrop"></div>
<div class="container-fluid p-0">
    <div class="row g-0">
        <?php require_once __DIR__ . '/../includes/saas_sidebar_admin.php'; ?>
        <div class="col-md-10 main-content p-3 p-md-4">
            <h3 class="fw-bold mb-3"><i class="bi bi-person-plus-fill text-primary"></i> New Staff Registrations</h3>
            <?php echo $message; ?>
            <?php if (!$ready): ?>
                <div class="alert alert-warning">Registration tables are not created yet. Open <a href="admin_updates.php">System Update</a> and run the update (migration 0013).</div>
            <?php else: ?>

            <?php if ($R): ?>
            <!-- ================= DETAIL ================= -->
            <div class="card p-3 p-md-4 mb-3">
                <a href="?tab=<?php echo $e($R['reg_status']); ?>" class="small fw-semibold"><i class="bi bi-arrow-left"></i> Back to list</a>
                <div class="d-flex flex-wrap gap-3 align-items-center mt-2 mb-3">
                    <?php $photo = $state['docs']['photo'] ?? null; ?>
                    <?php if ($photo && str_starts_with($photo['mime'], 'image/')): ?><img src="../doc_file.php?id=<?php echo (int) $photo['id']; ?>" alt="Photo of <?php echo $e($R['name']); ?>" class="doc-thumb" style="width:76px;height:76px"><?php else: echo ui_avatar((string) $R['name']); endif; ?>
                    <div class="flex-fill">
                        <div class="fs-4 fw-bold"><?php echo $e($R['name']); ?></div>
                        <div class="text-muted"><?php echo $e($R['phone_number']); ?> · <?php echo $e(ucfirst((string) $R['gender'])); ?> · <?php echo $R['dob'] ? (int) date_diff(date_create($R['dob']), date_create('today'))->y . ' yrs' : ''; ?> · <?php echo $e($R['city']); ?></div>
                    </div>
                    <div><?php echo ['pending' => '<span class="badge bg-warning text-dark fs-6">Waiting for approval</span>', 'approved' => '<span class="badge bg-success fs-6">Approved · staff</span>', 'rejected' => '<span class="badge bg-danger fs-6">Rejected</span>'][$R['reg_status']] ?? ''; ?></div>
                </div>

                <div class="row g-3">
                    <div class="col-lg-6">
                        <div class="fw-bold mb-2"><i class="bi bi-person-vcard"></i> Details</div>
                        <table class="table table-sm align-middle mb-3"><tbody>
                            <?php $bankAcc = $R['bank_account_enc'] ? ($isAdmin ? (app_decrypt((string) $R['bank_account_enc']) ?? '—') : '••••' . $R['bank_account_last4']) : '—';
                            foreach ([
                                'Registered' => date('d M Y, h:i A', strtotime($R['registered_at'])),
                                'Date of birth' => $R['dob'] ? date('d M Y', strtotime($R['dob'])) : '—',
                                'Alternate no.' => $R['alt_phone'] ?: '—', 'Email' => $R['email'] ?: '—',
                                'Address' => trim(($R['address'] ?? '') . ', ' . ($R['city'] ?? ''), ' ,') ?: '—',
                                'Education' => $R['qualification'] ?: '—', 'Experience' => $R['experience'] ?: '—',
                                'Wants to join' => $R['expected_join'] ? date('d M Y', strtotime($R['expected_join'])) : '—',
                                'Wants timing' => date('h:i A', strtotime((string) $R['shift_start_time'])) . (!empty($R['shift_end_time']) ? ' – ' . date('h:i A', strtotime((string) $R['shift_end_time'])) : ''),
                                'Own bike' => $R['has_bike'] ? 'Yes 🏍' : 'No',
                                'Emergency' => trim($R['emergency_name'] . ' · ' . $R['emergency_phone'], ' ·'),
                                'Bank' => trim(($R['bank_holder'] ?: '') . ' · ' . ($R['bank_name'] ?: ''), ' ·') ?: '—',
                                'Account / IFSC' => $bankAcc . ($R['bank_ifsc'] ? ' · ' . $R['bank_ifsc'] : ''),
                            ] as $k => $v): ?>
                            <tr><th class="text-muted fw-semibold" style="width:38%"><?php echo $e($k); ?></th><td><?php echo $e($v); ?></td></tr>
                            <?php endforeach; ?>
                        </tbody></table>
                        <?php if ($state['missing_details']): ?><div class="alert alert-warning small py-2">Not filled yet: <?php echo $e(implode(', ', array_map(static fn ($k) => staff_profile_required()[$k], $state['missing_details']))); ?></div><?php endif; ?>
                    </div>
                    <div class="col-lg-6">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <div class="fw-bold"><i class="bi bi-folder2-open"></i> Documents <?php if ($state['required']): ?><span class="badge <?php echo $state['missing'] ? 'bg-danger' : 'bg-success'; ?>"><?php echo $state['missing'] ? count($state['missing']) . ' pending' : 'complete'; ?></span><?php endif; ?></div>
                            <?php if ($state['required'] && $state['pending']): ?><div class="small <?php echo $state['overdue'] ? 'text-danger fw-bold' : 'text-muted'; ?>"><?php echo $state['overdue'] ? '⛔ deadline over' : '⏳ ' . (int) $state['hours_left'] . ' h left'; ?></div><?php endif; ?>
                        </div>
                        <?php foreach (staff_doc_types() as $t => [$label]): $d = $state['docs'][$t] ?? null; ?>
                        <div class="doc-row">
                            <?php if ($d && str_starts_with($d['mime'], 'image/')): ?>
                                <a href="../doc_file.php?id=<?php echo (int) $d['id']; ?>" target="_blank" rel="noopener"><img src="../doc_file.php?id=<?php echo (int) $d['id']; ?>" alt="<?php echo $e($label); ?>" class="doc-thumb" loading="lazy"></a>
                            <?php else: ?>
                                <div class="doc-ico <?php echo $d ? 'doc-wait' : 'doc-miss'; ?>"><i class="bi <?php echo $d ? 'bi-file-earmark-pdf' : 'bi-x-lg'; ?>"></i></div>
                            <?php endif; ?>
                            <div class="flex-fill" style="min-width:150px">
                                <div class="fw-bold"><?php echo $e($label); ?></div>
                                <?php if ($d): ?>
                                    <div class="small text-muted"><?php echo $e(date('d M, h:i A', strtotime($d['uploaded_at']))); ?> · <?php echo $e(staff_doc_human_size((int) $d['size_bytes'])); ?> · <a href="../doc_file.php?id=<?php echo (int) $d['id']; ?>" target="_blank" rel="noopener">Open</a></div>
                                    <div class="small"><?php echo ['uploaded' => '<span class="badge bg-warning text-dark">To check</span>', 'approved' => '<span class="badge bg-success">Verified</span>', 'rejected' => '<span class="badge bg-danger">Rejected</span>'][$d['status']] ?? ''; ?> <?php echo $d['admin_note'] ? $e($d['admin_note']) : ''; ?></div>
                                <?php else: ?><div class="small text-danger fw-semibold">Not uploaded</div><?php endif; ?>
                            </div>
                            <?php if ($d && $canApprove && $d['status'] !== 'rejected'): ?>
                            <form method="post" class="d-flex gap-1 flex-wrap">
                                <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="user_id" value="<?php echo (int) $R['uid']; ?>"><input type="hidden" name="doc_id" value="<?php echo (int) $d['id']; ?>">
                                <?php if ($d['status'] !== 'approved'): ?><button name="act" value="doc_ok" class="btn btn-sm btn-success" title="Verified"><i class="bi bi-check-lg"></i></button><?php endif; ?>
                                <input type="text" name="note" class="form-control form-control-sm" style="width:130px" maxlength="255" placeholder="Reason" aria-label="Reason to reject <?php echo $e($label); ?>">
                                <button name="act" value="doc_reject" class="btn btn-sm btn-outline-danger" title="Ask to upload again"><i class="bi bi-arrow-repeat"></i></button>
                            </form>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                        <?php if ($canApprove): ?>
                        <form method="post" class="d-flex flex-wrap gap-2 mt-2">
                            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="user_id" value="<?php echo (int) $R['uid']; ?>">
                            <?php if ($state['required'] && $state['pending']): ?><button name="act" value="extend" class="btn btn-sm btn-outline-primary"><i class="bi bi-clock"></i> Give <?php echo STAFF_DOCS_HOURS; ?> more hours</button><?php endif; ?>
                            <input type="hidden" name="required" value="<?php echo $state['required'] ? 0 : 1; ?>">
                            <button name="act" value="not_required" class="btn btn-sm btn-outline-secondary"><?php echo $state['required'] ? 'Documents not needed' : 'Ask for documents (' . STAFF_DOCS_HOURS . ' h)'; ?></button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($R['role'] === 'applicant' && $R['reg_status'] !== 'approved' && $canApprove): ?>
                <hr>
                <form method="post" class="reg-card mb-2" id="approveForm">
                    <div class="fw-bold fs-5 mb-3"><i class="bi bi-check2-circle text-success"></i> Approve &amp; set salary</div>
                    <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="user_id" value="<?php echo (int) $R['uid']; ?>"><input type="hidden" name="act" value="approve">
                    <div class="row g-3">
                        <div class="col-md-4"><label class="form-label" for="salary_type">Salary type *</label>
                            <select class="form-select" id="salary_type" name="salary_type" required><option value="">Choose…</option><option value="hourly">Hourly (₹ per hour)</option><option value="monthly">Monthly (fixed ₹ per month)</option></select></div>
                        <div class="col-md-4"><label class="form-label" for="salary_amount" id="amtLabel">Salary / rate (₹) *</label><input type="number" class="form-control" id="salary_amount" name="salary_amount" min="0.01" step="0.01" required placeholder="e.g. 50 per hour or 12000 per month"></div>
                        <div class="col-md-4"><label class="form-label" for="join_date">Joining date *</label><input type="date" class="form-control" id="join_date" name="join_date" required value="<?php echo $e($R['expected_join'] ?: date('Y-m-d')); ?>"></div>
                        <div class="col-6 col-md-3"><label class="form-label" for="shift_start">Shift start *</label><input type="time" class="form-control" id="shift_start" name="shift_start" required value="<?php echo $e(substr((string) $R['shift_start_time'], 0, 5)); ?>"></div>
                        <div class="col-6 col-md-3"><label class="form-label" for="shift_end">Shift end</label><input type="time" class="form-control" id="shift_end" name="shift_end" value="<?php echo $e(substr((string) ($R['shift_end_time'] ?? ''), 0, 5)); ?>"></div>
                        <?php if (count($branches) > 1): ?>
                        <div class="col-md-3"><label class="form-label" for="branch_id">Branch</label><select class="form-select" id="branch_id" name="branch_id"><?php foreach ($branches as $b): ?><option value="<?php echo (int) $b['id']; ?>" <?php echo (int) $b['id'] === (int) $R['branch_id'] ? 'selected' : ''; ?>><?php echo $e($b['name']); ?></option><?php endforeach; ?></select></div>
                        <?php else: ?><input type="hidden" name="branch_id" value="<?php echo (int) ($branches[0]['id'] ?? 0); ?>"><?php endif; ?>
                        <div class="col-md-3"><label class="form-label" for="attendance_mode">Attendance</label><select class="form-select" id="attendance_mode" name="attendance_mode"><option value="self">Staff punches (mobile)</option><option value="auto">Auto present (fixed salary)</option><option value="manual">Admin enters manually</option></select></div>
                        <div class="col-md-6"><div class="form-label">Weekly off</div><?php foreach ($days as $i => $dn): ?><div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="weekly_off[]" value="<?php echo $i; ?>" id="wo<?php echo $i; ?>"><label class="form-check-label small" for="wo<?php echo $i; ?>"><?php echo $dn; ?></label></div><?php endforeach; ?></div>
                        <div class="col-md-3"><label class="form-label" for="rate_increment">Auto increment / month (₹)</label><input type="number" class="form-control" id="rate_increment" name="rate_increment" min="0" step="0.01" value="0"></div>
                        <div class="col-md-3"><div class="form-check form-switch mt-md-4"><input class="form-check-input" type="checkbox" role="switch" name="travel_enabled" value="1" id="travel_enabled" <?php echo $R['has_bike'] ? 'checked' : ''; ?>><label class="form-check-label" for="travel_enabled">🏍 Bike allowance</label></div>
                            <input type="number" class="form-control form-control-sm mt-1" name="travel_rate_per_km" min="0" max="1000" step="0.01" value="0" aria-label="₹ per km" placeholder="₹ per km"></div>
                    </div>
                    <button class="btn btn-success btn-lg fw-bold mt-3 px-4"><i class="bi bi-person-check"></i> Approve &amp; add to staff</button>
                    <?php if ($state['required'] && $state['pending']): ?><div class="small text-muted mt-2">You can approve now; the <?php echo (int) $state['pending']; ?> pending item(s) must still be uploaded by <?php echo $e(date('d M, h:i A', $state['due_ts'])); ?> or their panel locks.</div><?php endif; ?>
                </form>
                <form method="post" class="d-flex flex-wrap gap-2 align-items-center">
                    <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="user_id" value="<?php echo (int) $R['uid']; ?>">
                    <?php if ($R['reg_status'] === 'rejected'): ?>
                        <button name="act" value="reopen" class="btn btn-outline-primary">Move back to pending</button>
                    <?php else: ?>
                        <input type="text" name="reason" class="form-control" style="max-width:340px" maxlength="255" placeholder="Reason (shown to the person)" aria-label="Reject reason">
                        <button name="act" value="reject" class="btn btn-outline-danger" onclick="return confirm('Reject this application?')"><i class="bi bi-x-circle"></i> Reject application</button>
                    <?php endif; ?>
                </form>
                <?php elseif ($R['role'] === 'staff'): ?>
                    <div class="alert alert-success mt-3 mb-0">This person is active staff. Change salary / timing in <a href="admin_staff.php">Staff</a>.</div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- ================= FORM LINK ================= -->
            <div class="card p-3 mb-3">
                <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
                    <div><div class="fw-bold"><i class="bi bi-link-45deg"></i> Registration form link</div>
                        <div class="small text-muted text-break" id="regLink"><?php echo $e($link); ?></div></div>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-sm btn-outline-primary" onclick="navigator.clipboard.writeText(document.getElementById('regLink').textContent).then(function(){alert('Link copied')})"><i class="bi bi-clipboard"></i> Copy</button>
                        <a class="btn btn-sm btn-success" target="_blank" rel="noopener" href="https://wa.me/?text=<?php echo rawurlencode('Joining form – ' . app_brand() . ': ' . $link); ?>"><i class="bi bi-whatsapp"></i> Share</a>
                        <?php if ($canApprove): ?>
                        <form method="post" class="d-inline"><input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="act" value="toggle_open"><input type="hidden" name="open" value="<?php echo $open ? 0 : 1; ?>">
                            <button class="btn btn-sm <?php echo $open ? 'btn-outline-danger' : 'btn-primary'; ?>"><?php echo $open ? 'Turn form OFF' : 'Turn form ON'; ?></button></form>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="small mt-1"><?php echo $open ? '<span class="text-success fw-semibold">● Form is ON</span> — anyone with the link can apply; nobody becomes staff until you approve.' : '<span class="text-danger fw-semibold">● Form is OFF</span> — the link shows "registrations closed".'; ?></div>
            </div>

            <!-- ================= LIST ================= -->
            <ul class="nav nav-pills mb-2">
                <?php foreach (['pending' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Rejected'] as $k => $l): ?>
                <li class="nav-item"><a class="nav-link <?php echo $tab === $k ? 'active' : ''; ?>" href="?tab=<?php echo $k; ?>"><?php echo $l; ?> <span class="badge <?php echo $tab === $k ? 'bg-light text-dark' : 'bg-secondary'; ?>"><?php echo $counts[$k]; ?></span></a></li>
                <?php endforeach; ?>
            </ul>
            <div class="card p-0">
                <?php if (!$rows): ?>
                    <div class="p-4 text-center text-muted">No <?php echo $e($tab === 'pending' ? 'waiting' : $tab); ?> registrations.</div>
                <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($rows as $x): $s = staff_docs_state($conn, (int) $x['id']); ?>
                    <a class="list-group-item list-group-item-action p-3" href="?id=<?php echo (int) $x['id']; ?>">
                        <div class="d-flex justify-content-between gap-2 flex-wrap">
                            <div><b><?php echo $e($x['name']); ?></b> <span class="text-muted small"><?php echo $e($x['phone_number']); ?> · <?php echo $e($x['city']); ?></span></div>
                            <div class="small text-muted"><?php echo $e(date('d M, h:i A', strtotime($x['registered_at']))); ?></div>
                        </div>
                        <div class="small mt-1 d-flex flex-wrap gap-2">
                            <span><i class="bi bi-clock"></i> <?php echo $e(date('h:i A', strtotime((string) $x['shift_start_time']))); ?></span>
                            <?php if ($s['required']): ?><span class="badge <?php echo !$s['pending'] ? 'bg-success' : ($s['overdue'] ? 'bg-danger' : 'bg-warning text-dark'); ?>"><?php echo !$s['pending'] ? 'Profile complete' : count($s['missing']) . ' doc(s) · ' . count($s['missing_details']) . ' detail(s) pending' . ($s['overdue'] ? ' · overdue' : ' · ' . $s['hours_left'] . ' h left'); ?></span><?php endif; ?>
                        </div>
                    </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () { var t = document.getElementById('salary_type'), l = document.getElementById('amtLabel'), a = document.getElementById('salary_amount'); if (!t) return;
  t.addEventListener('change', function () { l.textContent = t.value === 'hourly' ? '₹ per hour *' : t.value === 'monthly' ? '₹ per month *' : 'Salary / rate (₹) *'; a.placeholder = t.value === 'hourly' ? 'e.g. 50' : 'e.g. 12000'; }); })();
</script>
<?php require_once __DIR__ . '/../includes/saas_sidebar_toggle.php'; ?>
</body>
</html>
