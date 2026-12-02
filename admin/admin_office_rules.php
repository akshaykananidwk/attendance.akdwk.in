<?php
session_start();
require_once '../db.php';
check_access(['admin', 'manager', 'hr']);

$company_id = (int) get_company_id();
$canEdit = ($_SESSION['role'] ?? '') === 'admin';
$e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$message = '';
$ready = office_rules_ready($conn) && db_column_exists($conn, 'settings', 'office_rules');

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        die('CSRF Token validation failed.');
    }
    if (!$canEdit) {
        $message = "<div class='alert alert-danger'>Only the admin can change the rules.</div>";
    } elseif (isset($_POST['reset_rules'])) {
        $conn->query('UPDATE settings SET office_rules = NULL');
        write_audit_log($conn, 'rules.reset');
        header('Location: admin_office_rules.php?saved=1');
        exit();
    } elseif (isset($_POST['save_rules'])) {
        $data = [];
        foreach (array_keys(i18n_langs()) as $l) {
            $lines = preg_split('/\r\n|\r|\n/', (string) ($_POST['rules_' . $l] ?? ''));
            $data[$l] = array_values(array_filter(array_map(static fn ($x) => mb_substr(trim(preg_replace('/^\s*(\d+[.)]|[0-9]️⃣|🔟)\s*/u', '', $x)), 0, 500), $lines), static fn ($x) => $x !== ''));
        }
        if (count($data['en']) < 1 || count($data['en']) > 40) {
            $message = "<div class='alert alert-danger'>Write 1–40 rules in English (one rule per line).</div>";
        } else {
            $json = json_encode($data, JSON_UNESCAPED_UNICODE);
            $st = $conn->prepare('UPDATE settings SET office_rules = ?');
            $st->bind_param('s', $json);
            $st->execute();
            $st->close();
            write_audit_log($conn, 'rules.update', 'rules=' . count($data['en']));
            header('Location: admin_office_rules.php?saved=1');
            exit();
        }
    }
}
if (!empty($_GET['saved'])) {
    $message = "<div class='alert alert-success fw-semibold'>Rules saved. Staff will be asked to read and accept the new version.</div>";
}
$rules = office_rules($conn);
$version = $ready ? office_rules_version($conn) : '';
$staff = [];
if ($ready) {
    $activeF = staff_sql_active_filter('u');
    $st = $conn->prepare("SELECT u.id, u.name, u.phone_number, a.accepted_at, a.lang FROM users u
        LEFT JOIN policy_acceptances a ON a.user_id = u.id AND a.version = ?
        WHERE u.role = 'staff' AND u.company_id = ?{$activeF} ORDER BY a.accepted_at IS NOT NULL, u.name");
    $st->bind_param('si', $version, $company_id);
    $st->execute();
    $staff = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
}
$acc = count(array_filter($staff, static fn ($r) => $r['accepted_at']));
$csrf = generate_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Office Rules | <?php echo $e(app_brand()); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link rel="stylesheet" href="../assets/saas_theme.css?v=<?php echo app_asset_version(); ?>">
    <?php echo app_pwa_head(); ?>
</head>
<body>
<div class="saas-sidebar-backdrop" id="saasSidebarBackdrop"></div>
<div class="container-fluid p-0">
    <div class="row g-0">
        <?php require_once __DIR__ . '/../includes/saas_sidebar_admin.php'; ?>
        <div class="col-md-10 main-content p-3 p-md-4">
            <h3 class="fw-bold mb-3"><i class="bi bi-journal-check text-primary"></i> Office Rules &amp; Policy</h3>
            <?php echo $message; ?>
            <?php if (!$ready): ?>
                <div class="alert alert-warning">Open <a href="admin_updates.php">System Update</a> and run the update (migration 0014) first.</div>
            <?php else: ?>
            <div class="card p-3 p-md-4 mb-3">
                <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center mb-2">
                    <div class="fw-bold fs-5"><i class="bi bi-people"></i> Who accepted the current rules</div>
                    <span class="badge <?php echo $acc === count($staff) ? 'bg-success' : 'bg-warning text-dark'; ?> fs-6"><?php echo $acc; ?> / <?php echo count($staff); ?> accepted</span>
                </div>
                <div class="small text-muted mb-2">Staff see the rules in their own language in the app (menu → Office Rules) and on their home screen until they tap "I have read and agree". New staff accept them while registering.</div>
                <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Staff</th><th>Status</th><th>When</th><th>Language</th></tr></thead>
                    <tbody><?php foreach ($staff as $r): ?>
                        <tr><td class="fw-semibold"><?php echo $e($r['name']); ?></td>
                            <td><?php echo $r['accepted_at'] ? '<span class="badge bg-success">Accepted</span>' : '<span class="badge bg-danger">Not yet</span>'; ?></td>
                            <td class="small"><?php echo $r['accepted_at'] ? $e(date('d M Y, h:i A', strtotime($r['accepted_at']))) : '—'; ?></td>
                            <td class="small"><?php echo $r['lang'] ? $e(i18n_langs()[$r['lang']] ?? $r['lang']) : '—'; ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            </div>

            <form method="post" class="card p-3 p-md-4 mb-3">
                <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                <div class="fw-bold fs-5 mb-1"><i class="bi bi-pencil-square"></i> Edit the rules</div>
                <div class="small text-muted mb-3">One rule per line. Keep the same order in every language (line 1 = rule 1). If a language has fewer lines, staff see the English line instead. Saving a change asks all staff to accept again.</div>
                <div class="row g-3">
                    <?php foreach (i18n_langs() as $l => $name): ?>
                    <div class="col-lg-4"><label class="form-label fw-bold" for="rules_<?php echo $l; ?>"><?php echo $e($name); ?></label>
                        <textarea class="form-control" id="rules_<?php echo $l; ?>" name="rules_<?php echo $l; ?>" rows="16" lang="<?php echo $l; ?>" <?php echo $canEdit ? '' : 'readonly'; ?>><?php echo $e(implode("\n", $rules[$l] ?? [])); ?></textarea></div>
                    <?php endforeach; ?>
                </div>
                <?php if ($canEdit): ?>
                <div class="d-flex flex-wrap gap-2 mt-3">
                    <button name="save_rules" value="1" class="btn btn-primary fw-bold"><i class="bi bi-save"></i> Save rules</button>
                    <button name="reset_rules" value="1" class="btn btn-outline-secondary" onclick="return confirm('Go back to the original 14 rules?')">Reset to original rules</button>
                    <a href="../office_rules.php" target="_blank" class="btn btn-outline-primary"><i class="bi bi-eye"></i> Preview staff page</a>
                </div>
                <?php endif; ?>
            </form>
            <?php endif; ?>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?php require_once __DIR__ . '/../includes/saas_sidebar_toggle.php'; ?>
</body>
</html>
