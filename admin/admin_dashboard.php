<?php
session_start();
require_once '../db.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit();
}
deny_auditor_to_reports();
if (!in_array($_SESSION['role'], ['admin', 'manager', 'hr'], true)) {
    header('Location: ../login.php');
    exit();
}

// --- AUTO ADD DAILY OFFICE RENT LOGIC ---
$company_id = get_company_id();
$branch_id = get_branch_id();

$set_q = $conn->query("SELECT monthly_office_rent FROM settings LIMIT 1"); // Settings might need to be multi-tenant later, for now global
if ($set_q && $set_q->num_rows > 0) {
    $settings_data = $set_q->fetch_assoc();
    $monthly_rent = floatval($settings_data['monthly_office_rent']);

    if ($monthly_rent > 0) {
        $today_rent_date = date('Y-m-d');
        
        $stmt_check = $conn->prepare("SELECT id FROM office_expenses WHERE exp_date = ? AND description = 'Daily Office Rent' AND company_id = ?");
        $stmt_check->bind_param("si", $today_rent_date, $company_id);
        $stmt_check->execute();
        $check_rent = $stmt_check->get_result();

        if ($check_rent->num_rows == 0) {
            $total_days_in_month = date('t'); 
            $daily_rent = round($monthly_rent / $total_days_in_month, 2);

            $stmt_ins = $conn->prepare("INSERT INTO office_expenses (exp_date, amount, description, company_id, branch_id) VALUES (?, ?, 'Daily Office Rent', ?, ?)");
            $stmt_ins->bind_param("sdii", $today_rent_date, $daily_rent, $company_id, $branch_id);
            $stmt_ins->execute();
            $stmt_ins->close();
        }
        $stmt_check->close();
    }
}
// ----------------------------------------

$company_id = (int) get_company_id();

$activeStaffSql = staff_sql_active_filter('');
$stmt = $conn->prepare("SELECT COUNT(*) AS total FROM users WHERE role = 'staff' AND company_id = ?{$activeStaffSql}");
$stmt->bind_param('i', $company_id);
$stmt->execute();
$total_staff = (int) ($stmt->get_result()->fetch_assoc()['total'] ?? 0);
$stmt->close();

$stmt = $conn->prepare('SELECT COUNT(*) AS total FROM branches WHERE company_id = ?');
$stmt->bind_param('i', $company_id);
$stmt->execute();
$total_branches = (int) ($stmt->get_result()->fetch_assoc()['total'] ?? 0);
$stmt->close();

$stmt = $conn->prepare("SELECT COUNT(*) AS total FROM tasks WHERE company_id = ? AND status != 'Completed'");
$stmt->bind_param('i', $company_id);
$stmt->execute();
$pending_tasks = (int) ($stmt->get_result()->fetch_assoc()['total'] ?? 0);
$stmt->close();

attendance_run_pending_automation($conn, $company_id);
$autoMsg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['run_checks']) && verify_csrf_token($_POST['csrf_token'] ?? '')) {
    $ri = attendance_automation_tick($conn, true);
    $autoMsg = $ri === null ? 'The check is already running — try again in a moment.' : 'Check done. Reminders sent now: ' . (int) $ri['reminders'] . '.';
}
$autoPlan = attendance_late_plan($conn, $company_id, date('Y-m-d'));
$autoLast = attendance_automation_last();

$todayStats = get_today_attendance_stats($conn, $company_id);
$present_staff = $todayStats['present'];
$leave_staff = $todayStats['on_leave'];
$half_day_staff = $todayStats['half_day'];
$late_staff = $todayStats['late'];
$absent_staff = $todayStats['absent'];
$today_details = $todayStats['details'];
$not_yet_staff = $todayStats['not_yet'];
$weekly_off_staff = $todayStats['weekly_off'];
$byStatus = ['late' => [], 'absent' => [], 'on_leave' => [], 'half_day' => [], 'not_yet' => [], 'weekly_off' => [], 'present' => []];
foreach ($today_details as $d) {
    $byStatus[$d['status']][] = $d;
}
usort($byStatus['late'], static fn ($a, $b) => $b['late_mins'] <=> $a['late_mins']);

$stmt = $conn->prepare(
    "SELECT u.*, b.name AS branch_name FROM users u
     LEFT JOIN branches b ON u.branch_id = b.id
     WHERE u.role = 'staff' AND u.company_id = ?" . staff_sql_active_filter('u') . '
     ORDER BY u.id DESC'
);
$stmt->bind_param('i', $company_id);
$stmt->execute();
$staff_result = $stmt->get_result();

// Weekly trend: staff present per day (last 7 days)
$trend_labels = [];
$trend_values = [];
$stmt = $conn->prepare("SELECT a.log_date, COUNT(DISTINCT a.user_id) AS n FROM attendance_logs a JOIN users u ON u.id = a.user_id
    WHERE u.company_id = ? AND u.role = 'staff' AND a.log_date BETWEEN ? AND ? AND a.punch_in IS NOT NULL AND COALESCE(a.is_leave,0) < 1
    GROUP BY a.log_date");
$from7 = date('Y-m-d', strtotime('-6 days'));
$to7 = date('Y-m-d');
$stmt->bind_param('iss', $company_id, $from7, $to7);
$stmt->execute();
$tr = [];
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
    $tr[$row['log_date']] = (int) $row['n'];
}
$stmt->close();
for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $trend_labels[] = date('d M', strtotime($d));
    $trend_values[] = $tr[$d] ?? 0;
}
$branches_list = [];
$br = $conn->query("SELECT id, name FROM branches WHERE company_id = " . (int) $company_id . " ORDER BY name");
while ($br && ($b = $br->fetch_assoc())) {
    $branches_list[] = $b;
}
$pct = static fn (int $n) => $total_staff > 0 ? round($n * 100 / $total_staff) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard | <?php echo htmlspecialchars(app_brand()); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <link rel="stylesheet" href="../assets/saas_theme.css?v=<?php echo app_asset_version(); ?>">
    <?php echo app_pwa_head(); ?>
    <style>
        .dash-legend li { display:flex; align-items:center; justify-content:space-between; padding:.42rem 0; font-weight:600; font-size:.92rem; }
        .dash-legend .dot { width:11px; height:11px; border-radius:50%; display:inline-block; margin-right:.6rem; }
        .donut-wrap { position:relative; width:190px; height:190px; flex:0 0 190px; }
        .donut-center { position:absolute; inset:0; display:flex; flex-direction:column; align-items:center; justify-content:center; }
        .donut-center b { font-size:1.9rem; font-weight:800; line-height:1; } .donut-center span { color:var(--ui-muted); font-weight:600; }
    </style>
</head>
<body>
<div class="saas-sidebar-backdrop" id="saasSidebarBackdrop" aria-hidden="true"></div>
<div class="container-fluid p-0">
    <div class="row g-0">
        <?php require_once __DIR__ . '/../includes/saas_sidebar_admin.php'; ?>

        <div class="col-md-10 main-content">
            <?php echo ui_hero(
                'Welcome back, ' . ui_e($_SESSION['name'] ?? '') . ' 👋',
                "Here's what's happening in your organization today.",
                '',
                'temple',
                '<span class="ui-chip ui-hide-sm"><i class="bi bi-calendar3"></i>' . date('l, d F, Y') . '</span><span class="ui-chip"><i class="bi bi-clock"></i><span id="clock">' . date('h:i:s A') . '</span></span>'
            ); ?>

            <div class="ui-quick ui-quick-strip mb-3">
                <a href="admin_advance.php" class="ui-c-orange"><i class="bi bi-cash-stack" style="color:#f59e0b"></i>Upad / Jama</a>
                <a href="admin_live_tracking.php" class="ui-c-green"><i class="bi bi-geo-alt text-success"></i>Attendance</a>
                <a href="admin_manual_time.php" class="ui-c-cyan"><i class="bi bi-clock-history" style="color:#0284c7"></i>Manual Time</a>
                <a href="admin_reports.php" class="ui-c-red"><i class="bi bi-currency-rupee" style="color:#e11d48"></i>Salary</a>
                <a href="admin_leaves.php" class="ui-c-purple"><i class="bi bi-calendar2-check" style="color:#7c3aed"></i>Leaves</a>
                <a href="admin_staff.php?add=1" class="ui-c-blue"><i class="bi bi-person-plus text-primary"></i>Add Staff</a>
            </div>

            <div class="ui-stats">
                <?php
                echo ui_stat($total_branches, 'Active Branches', 'bi-building', 'blue', 'admin_branches.php');
                echo ui_stat($present_staff, 'Present', 'bi-people-fill', 'green', 'admin_live_tracking.php');
                echo ui_stat($absent_staff, 'Absent', 'bi-person-x', 'red', '#who-absent');
                echo ui_stat($leave_staff, 'On Leave', 'bi-calendar2-week', 'orange', '#who-on_leave');
                echo ui_stat($half_day_staff, 'Half Day', 'bi-hourglass-split', 'purple', '#who-half_day');
                echo ui_stat($late_staff, 'Late', 'bi-clock', 'cyan', '#who-late');
                echo ui_stat($pending_tasks, 'Pending Tasks', 'bi-check2-square', 'violet', 'admin_tasks.php');
                ?>
            </div>


            <?php
            $tabs = [
                'late' => ['⏰ Late', 'cyan'], 'absent' => ['Absent', 'red'], 'not_yet' => ['Not in yet', 'gray'],
                'on_leave' => ['On leave', 'amber'], 'half_day' => ['Half day', 'purple'], 'weekly_off' => ['Weekly off', 'gray'],
            ];
            $firstTab = $byStatus['late'] ? 'late' : ($byStatus['absent'] ? 'absent' : 'not_yet');
            $fmt = static fn ($t) => $t ? date('h:i A', strtotime((string) $t)) : '—';
            ?>
            <div class="ui-panel mb-3" id="whoPanel">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <h5 class="ui-panel-title"><i class="bi bi-person-lines-fill"></i> Who is late / absent today</h5>
                    <a href="admin_live_tracking.php" class="small fw-semibold">Full attendance →</a>
                </div>
                <div class="ui-tabs mb-2" role="tablist">
                    <?php foreach ($tabs as $k => [$label, $c]): if (!$byStatus[$k] && !in_array($k, ['late', 'absent'], true)) { continue; } ?>
                        <a href="#who-<?php echo $k; ?>" role="tab" data-who="<?php echo $k; ?>" class="<?php echo $k === $firstTab ? 'on' : ''; ?>"><?php echo $label; ?><span class="cnt"><?php echo count($byStatus[$k]); ?></span></a>
                    <?php endforeach; ?>
                </div>
                <?php foreach ($tabs as $k => [$label, $c]): ?>
                    <div class="who-list" data-list="<?php echo $k; ?>" <?php echo $k === $firstTab ? '' : 'hidden'; ?>>
                        <?php if (!$byStatus[$k]): ?>
                            <div class="text-muted small py-2"><?php echo $k === 'late' ? 'Nobody was late today 👍' : ($k === 'absent' ? 'Nobody is absent 👍' : 'None'); ?></div>
                        <?php endif; ?>
                        <?php foreach ($byStatus[$k] as $d): ?>
                            <div class="d-flex align-items-center gap-2 py-2 border-bottom">
                                <?php echo ui_avatar($d['name'], 'sm'); ?>
                                <div class="flex-grow-1 min-w-0">
                                    <div class="fw-bold text-truncate"><?php echo ui_e($d['name']); ?></div>
                                    <div class="small text-muted">Shift <?php echo $fmt($d['shift']); ?><?php echo $d['grace'] ? ' · ' . (int) $d['grace'] . ' min grace' : ''; ?></div>
                                </div>
                                <div class="text-end">
                                    <?php if ($k === 'late'): ?>
                                        <span class="ui-pill amber">⏰ <?php echo (int) $d['late_mins']; ?> min late</span>
                                        <div class="small text-muted mt-1">In <?php echo $fmt($d['punch_in']); ?></div>
                                    <?php elseif ($k === 'absent'): ?>
                                        <span class="ui-pill red">No punch</span>
                                    <?php elseif ($k === 'not_yet'): ?>
                                        <span class="ui-pill gray">Not in yet</span>
                                    <?php elseif ($k === 'on_leave' || $k === 'half_day'): ?>
                                        <span class="ui-pill amber"><?php echo $k === 'half_day' ? 'Half day' : 'On leave'; ?></span>
                                    <?php else: ?>
                                        <span class="ui-pill gray">Weekly off</span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($d['phone'] !== '' && in_array($k, ['late', 'absent', 'not_yet'], true)): ?>
                                    <a class="ui-act view" title="WhatsApp" href="https://wa.me/<?php echo ui_e(preg_replace('/\D/', '', strlen(preg_replace('/\D/', '', $d['phone'])) === 10 ? '91' . $d['phone'] : $d['phone'])); ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp text-success"></i></a>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php
            $apCount = ['reminder_due' => 0, 'penalty_due' => 0, 'penalized' => 0, 'waiting' => 0];
            foreach ($autoPlan as $r) { if (isset($apCount[$r['state']])) { $apCount[$r['state']]++; } }
            $apPill = ['punched' => ['green', 'Punched in'], 'leave' => ['amber', 'Leave'], 'skip' => ['gray', 'Not checked'], 'waiting' => ['gray', 'Waiting'],
                'reminder_due' => ['amber', 'Not in yet'], 'penalty_due' => ['red', 'Penalty due'], 'penalized' => ['red', 'Penalty applied']];
            $hm = static fn ($ts) => $ts ? date('h:i A', $ts) : '—';
            ?>
            <details class="ui-panel mb-3" id="autoPanel" <?php echo $autoMsg !== '' || $apCount['penalty_due'] ? 'open' : ''; ?>>
                <summary class="d-flex flex-wrap align-items-center gap-2" style="cursor:pointer">
                    <span class="ui-panel-title mb-0"><i class="bi bi-robot"></i> Automatic late check (today)</span>
                    <span class="small text-muted">last ran <?php echo !empty($autoLast['at']) ? date('h:i A', (int) $autoLast['at']) . ' (' . max(0, (int) round((time() - (int) $autoLast['at']) / 60)) . ' min ago)' : 'never'; ?></span>
                    <?php if ($apCount['penalized']): ?><span class="ui-pill red"><?php echo $apCount['penalized']; ?> penalty</span><?php endif; ?>
                    <?php if ($apCount['reminder_due']): ?><span class="ui-pill amber"><?php echo $apCount['reminder_due']; ?> not in yet</span><?php endif; ?>
                </summary>
                <?php if ($autoMsg !== ''): ?><div class="alert alert-success small fw-semibold mt-2 mb-2"><?php echo ui_e($autoMsg); ?></div><?php endif; ?>
                <?php if (!empty($autoLast['error'])): ?><div class="alert alert-danger small mt-2 mb-2">Last run error: <?php echo ui_e($autoLast['error']); ?></div><?php endif; ?>
                <div class="small text-muted mt-2 mb-2">For "Self punch" staff: a WhatsApp <b>reminder</b> after shift start + branch grace, and a <b><?php echo (float) payroll_settings($conn)['penalty_late_days']; ?>-day penalty</b> if still not punched <?php echo (int) payroll_settings($conn)['late_grace_minutes']; ?> min after shift start. Runs every 5 minutes on its own.</div>
                <div class="table-responsive"><table class="table table-sm align-middle mb-2">
                    <thead><tr><th>Staff</th><th>Shift</th><th>Reminder at</th><th>Penalty at</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($autoPlan as $r): [$pc, $pl] = $apPill[$r['state']]; ?>
                        <tr>
                            <td class="fw-semibold"><?php echo ui_e($r['user']['name']); ?></td>
                            <td><?php echo $hm($r['shift']); ?></td>
                            <td><?php echo $r['state'] === 'skip' ? '—' : $hm($r['reminder_at']); ?><?php if ($r['reminded']): ?><div class="small text-success">✓ sent <?php echo date('h:i A', strtotime($r['reminded'])); ?></div><?php endif; ?></td>
                            <td><?php echo $r['state'] === 'skip' ? '—' : $hm($r['penalty_at']); ?></td>
                            <td><span class="ui-pill <?php echo $pc; ?>"><?php echo ui_e($pl); ?></span><div class="small text-muted"><?php echo ui_e($r['why'] . ($r['punch_in'] ? ' ' . date('h:i A', strtotime($r['punch_in'])) : '')); ?></div></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <form method="post" class="d-flex flex-wrap gap-2 align-items-center">
                    <input type="hidden" name="csrf_token" value="<?php echo ui_e(generate_csrf_token()); ?>">
                    <button name="run_checks" value="1" class="btn btn-sm btn-primary fw-bold"><i class="bi bi-arrow-repeat"></i> Run check now</button>
                    <a href="admin_payroll_rules.php" class="small">Change grace minutes / penalty →</a>
                </form>
            </details>

            <div class="row g-3 mb-3">
                <div class="col-lg-6">
                    <div class="ui-panel h-100">
                        <h5 class="ui-panel-title mb-3"><i class="bi bi-people-fill"></i> Today's Attendance Status</h5>
                        <div class="d-flex align-items-center gap-4 flex-wrap">
                            <div class="donut-wrap"><canvas id="attendanceChart"></canvas>
                                <div class="donut-center"><b><?php echo $present_staff; ?> / <?php echo $total_staff; ?></b><span>Present</span></div></div>
                            <ul class="list-unstyled dash-legend flex-grow-1 mb-0">
                                <?php foreach ([['Present', $present_staff, '#22c55e', ''], ['On Leave', $leave_staff, '#f59e0b', 'on_leave'], ['Late', $late_staff, '#0ea5e9', 'late'], ['Half Day', $half_day_staff, '#7c3aed', 'half_day'], ['Absent', $absent_staff, '#e11d48', 'absent']] as [$l, $n, $c, $key]): ?>
                                    <li <?php echo $key ? 'role="button" data-who="' . $key . '" style="cursor:pointer"' : ''; ?>><span><span class="dot" style="background:<?php echo $c; ?>"></span><?php echo $l; ?></span><span><?php echo $n; ?> <span class="text-muted">(<?php echo $pct($n); ?>%)</span></span></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="ui-panel h-100">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h5 class="ui-panel-title"><i class="bi bi-graph-up-arrow"></i> Weekly Attendance Trend</h5>
                            <span class="ui-pill gray">Last 7 days</span>
                        </div>
                        <div style="height:220px"><canvas id="trendChart"></canvas></div>
                    </div>
                </div>
            </div>

            <div class="ui-panel">
                <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
                    <h5 class="ui-panel-title"><i class="bi bi-people-fill"></i> Registered Staff Overview</h5>
                    <div class="d-flex gap-2 flex-wrap">
                        <div class="ui-search" style="flex-basis:220px"><i class="bi bi-search"></i><input type="search" id="staffFilter" placeholder="Search staff…" style="padding-right:.8rem"></div>
                        <select class="form-select" id="branchFilter" style="width:auto">
                            <option value="">All Branches</option>
                            <?php foreach ($branches_list as $b): ?><option><?php echo ui_e($b['name']); ?></option><?php endforeach; ?>
                        </select>
                        <button class="btn btn-outline-primary fw-semibold" id="exportCsv" type="button"><i class="bi bi-download"></i> Export</button>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="ui-table ui-cards-sm" id="staffTable">
                        <thead><tr><th>#</th><th>Staff Name</th><th>Branch</th><th><i class="bi bi-whatsapp"></i> WhatsApp Number</th><th>Salary Base</th><th>Message Status</th><th class="text-center">Actions</th></tr></thead>
                        <tbody>
                        <?php $i = 0; if ($staff_result && $staff_result->num_rows > 0): while ($row = $staff_result->fetch_assoc()): $i++; ?>
                            <tr data-branch="<?php echo ui_e($row['branch_name'] ?? ''); ?>">
                                <td><?php echo $i; ?></td>
                                <td><div class="d-flex align-items-center gap-2"><?php echo ui_avatar((string) $row['name'], 'sm'); ?><b><?php echo ui_e($row['name']); ?></b></div></td>
                                <td><span class="ui-branch-tag"><i class="bi bi-shop"></i><?php echo ui_e($row['branch_name'] ?? '—'); ?></span></td>
                                <td><i class="bi bi-whatsapp text-success me-1"></i><?php echo ui_e($row['phone_number']); ?></td>
                                <td><span class="ui-pill gray me-1"><?php echo ui_e(ucfirst((string) $row['salary_type'])); ?></span>₹<?php echo number_format((float) $row['salary_amount'], 2); ?></td>
                                <td><?php echo (int) $row['msg_active'] === 1 ? '<span class="ui-pill solid-green"><i class="bi bi-check-lg"></i> Active</span>' : '<span class="ui-pill solid-red"><i class="bi bi-x-lg"></i> Off</span>'; ?></td>
                                <td class="text-center text-nowrap">
                                    <a class="ui-act view" title="Salary slip" href="admin_salary_slip.php?user_id=<?php echo (int) $row['id']; ?>"><i class="bi bi-eye"></i></a>
                                    <a class="ui-act edit" title="Edit in Staff" href="admin_staff.php?filter=all&q=<?php echo rawurlencode((string) $row['name']); ?>"><i class="bi bi-pencil-square"></i></a>
                                    <a class="ui-act del" title="Deactivate (staff are never deleted)" href="admin_staff.php?filter=all&q=<?php echo rawurlencode((string) $row['name']); ?>"><i class="bi bi-person-dash"></i></a>
                                </td>
                            </tr>
                        <?php endwhile; else: ?>
                            <tr><td colspan="7" class="text-center text-muted py-4">No staff members found.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    setInterval(function () { var c = document.getElementById('clock'); if (c) c.textContent = new Date().toLocaleTimeString('en-IN', {hour: '2-digit', minute: '2-digit', second: '2-digit'}); }, 1000);
    if (window.Chart) {
        new Chart(document.getElementById('attendanceChart'), {
            type: 'doughnut',
            data: { labels: ['Present', 'On Leave', 'Late', 'Half Day', 'Absent'],
                datasets: [{ data: [<?php echo (int) ($present_staff - $late_staff); ?>, <?php echo (int) $leave_staff; ?>, <?php echo (int) $late_staff; ?>, <?php echo (int) $half_day_staff; ?>, <?php echo (int) $absent_staff; ?>],
                    backgroundColor: ['#22c55e', '#f59e0b', '#0ea5e9', '#7c3aed', '#e11d48'], borderWidth: 0 }] },
            options: { responsive: true, maintainAspectRatio: false, cutout: '74%', plugins: { legend: { display: false } } }
        });
        var tctx = document.getElementById('trendChart').getContext('2d');
        var grad = tctx.createLinearGradient(0, 0, 0, 220); grad.addColorStop(0, 'rgba(34,197,94,.35)'); grad.addColorStop(1, 'rgba(34,197,94,0)');
        new Chart(tctx, {
            type: 'line',
            data: { labels: <?php echo json_encode($trend_labels); ?>, datasets: [{ data: <?php echo json_encode($trend_values); ?>, borderColor: '#22c55e', backgroundColor: grad, fill: true, tension: .4, pointBackgroundColor: '#fff', pointBorderColor: '#22c55e', pointBorderWidth: 2, pointRadius: 4 }] },
            options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } },
                scales: { y: { beginAtZero: true, suggestedMax: <?php echo max(1, (int) $total_staff); ?>, ticks: { precision: 0 }, grid: { color: 'rgba(148,163,184,.15)' } }, x: { grid: { display: false } } } }
        });
    }
    (function () {
        function showWho(k) {
            if (!document.querySelector('.who-list[data-list="' + k + '"]')) return;
            document.querySelectorAll('.who-list').forEach(function (l) { l.hidden = l.dataset.list !== k; });
            document.querySelectorAll('#whoPanel .ui-tabs a').forEach(function (a) { a.classList.toggle('on', a.dataset.who === k); });
        }
        document.addEventListener('click', function (e) {
            var a = e.target.closest('[data-who], a[href^="#who-"]'); if (!a) return;
            var k = a.dataset.who || a.getAttribute('href').replace('#who-', ''); e.preventDefault(); showWho(k);
            document.getElementById('whoPanel').scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
        if (location.hash.indexOf('#who-') === 0) showWho(location.hash.replace('#who-', ''));
    })();
    (function () {
        var q = document.getElementById('staffFilter'), b = document.getElementById('branchFilter'), rows = document.querySelectorAll('#staffTable tbody tr[data-branch]');
        function f() { var t = q.value.toLowerCase(), br = b.value; rows.forEach(function (r) { r.style.display = (r.textContent.toLowerCase().indexOf(t) !== -1 && (!br || r.dataset.branch === br)) ? '' : 'none'; }); }
        q.addEventListener('input', f); b.addEventListener('change', f);
        document.getElementById('exportCsv').addEventListener('click', function () {
            var out = [['Staff', 'Branch', 'WhatsApp', 'Salary type', 'Salary', 'Messages']];
            rows.forEach(function (r) { if (r.style.display === 'none') return; var c = r.querySelectorAll('td');
                out.push([c[1].innerText.trim(), c[2].innerText.trim(), c[3].innerText.trim(), c[4].querySelector('.ui-pill').innerText.trim(), c[4].innerText.replace(c[4].querySelector('.ui-pill').innerText, '').trim(), c[5].innerText.trim()]); });
            var csv = out.map(function (r) { return r.map(function (v) { return '"' + String(v).replace(/"/g, '""') + '"'; }).join(','); }).join('\n');
            var a = document.createElement('a'); a.href = URL.createObjectURL(new Blob(['﻿' + csv], {type: 'text/csv'})); a.download = 'staff.csv'; a.click();
        });
    })();
</script>
<?php require_once __DIR__ . '/../includes/saas_sidebar_toggle.php'; ?>
</body>
</html>
