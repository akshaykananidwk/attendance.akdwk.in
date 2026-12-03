<?php
session_start();
require_once '../db.php';
check_access(['admin', 'manager', 'hr', 'auditor']);

$company_id = (int) get_company_id();
$isAdmin = ($_SESSION['role'] ?? '') === 'admin';
$e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$rs = static fn ($v, int $d = 0) => '₹' . number_format((float) $v, $d);
$message = '';
$ready = db_column_exists($conn, 'settings', 'business_costs');

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_costs'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        die('CSRF Token validation failed.');
    }
    if (!$isAdmin) {
        $message = "<div class='alert alert-danger'>Only the admin can change these settings.</div>";
    } else {
        $extra = [];
        foreach ((array) ($_POST['extra_name'] ?? []) as $i => $n) {
            $n = mb_substr(trim((string) $n), 0, 60);
            $a = (float) ($_POST['extra_amount'][$i] ?? 0);
            if ($n !== '' && $a >= 0 && $a <= 100000000) {
                $extra[] = ['name' => $n, 'amount' => round($a, 2)];
            }
        }
        $data = [
            'closed_days' => array_values(array_filter(array_map('intval', (array) ($_POST['closed_days'] ?? [])), static fn ($d) => $d >= 0 && $d <= 6)),
            'hours_per_day' => max(1, min(24, (float) ($_POST['hours_per_day'] ?? 9))),
            'margin' => max(0, min(500, (float) ($_POST['margin'] ?? 0))),
            'extra' => array_slice($extra, 0, 20),
        ];
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        $st = $conn->prepare('UPDATE settings SET business_costs = ?');
        $st->bind_param('s', $json);
        $st->execute();
        $st->close();
        $rent = (string) ($_POST['rent'] ?? '');
        if ($rent !== '' && is_numeric($rent) && (float) $rent >= 0) {
            $rv = round((float) $rent, 2);
            $st = $conn->prepare('UPDATE settings SET monthly_office_rent = ?');
            $st->bind_param('d', $rv);
            $st->execute();
            $st->close();
        }
        write_audit_log($conn, 'cost_report.settings', 'hours=' . $data['hours_per_day'] . ' margin=' . $data['margin'] . ' extra=' . count($extra));
        header('Location: admin_cost_report.php?saved=1' . (isset($_GET['m']) ? '&m=' . rawurlencode((string) $_GET['m']) : ''));
        exit();
    }
}
if (!empty($_GET['saved'])) {
    $message = "<div class='alert alert-success fw-semibold'>Saved. The report below uses the new numbers.</div>";
}
$ym = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['m'] ?? '')) ? (string) $_GET['m'] : date('Y-m');
$R = $ready ? cost_report($conn, $company_id, $ym) : null;
$T = $R['totals'] ?? [];
$S = $R['settings'] ?? cost_settings($conn);
$days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
$csrf = generate_csrf_token();
$monthName = date('F Y', strtotime($ym . '-01'));
$pct = static fn ($part, $whole) => $whole > 0 ? round($part / $whole * 100, 1) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cost &amp; Break-even | <?php echo $e(app_brand()); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link rel="stylesheet" href="../assets/saas_theme.css?v=<?php echo app_asset_version(); ?>">
    <style>
        .cr-big { border-radius: 16px; padding: 16px; height: 100%; border: 1px solid var(--ui-border); background: var(--ui-surface); }
        .cr-big .v { font-size: 1.9rem; font-weight: 800; line-height: 1.1; }
        .cr-big .l { font-weight: 700; color: var(--ui-muted); font-size: .9rem; }
        .cr-big .s { font-size: .82rem; color: var(--ui-muted); }
        .cr-hero { background: linear-gradient(120deg, #0b1d4a, #1d4fd8); color: #fff; border: 0; }
        .cr-hero .l, .cr-hero .s { color: #dbe7ff; }
        .cr-green .v { color: #15803d; } [data-bs-theme="dark"] .cr-green .v { color: #4ade80; }
        .cr-bar { display: flex; height: 18px; border-radius: 9px; overflow: hidden; background: var(--ui-border); }
        .cr-bar span { display: block; height: 100%; }
        .cr-key { display: inline-flex; align-items: center; gap: 6px; margin-right: 14px; font-size: .88rem; }
        .cr-key i { width: 12px; height: 12px; border-radius: 3px; display: inline-block; }
        .cr-table td, .cr-table th { white-space: nowrap; }
        .cr-diff-ok { color: #15803d; } .cr-diff-bad { color: #b91c1c; }
        [data-bs-theme="dark"] .cr-diff-ok { color: #4ade80; } [data-bs-theme="dark"] .cr-diff-bad { color: #fca5a5; }
        @media print { .sidebar, .ui-topbar, .ui-bottom-nav, .d-print-none, details { display: none !important; } .main-content { width: 100% !important; margin: 0 !important; } .cr-hero { color: #000; background: #fff; border: 2px solid #000; } .cr-hero .l, .cr-hero .s { color: #333; } }
    </style>
    <?php echo app_pwa_head(); ?>
</head>
<body>
<div class="saas-sidebar-backdrop" id="saasSidebarBackdrop"></div>
<div class="container-fluid p-0">
    <div class="row g-0">
        <?php require_once __DIR__ . '/../includes/saas_sidebar_admin.php'; ?>
        <div class="col-md-10 main-content p-3 p-md-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div>
                    <h3 class="fw-bold mb-0"><i class="bi bi-graph-up-arrow text-primary"></i> Cost &amp; Break-even</h3>
                    <div class="text-muted small">How much the business must earn to pay all salaries, bike allowance, rent and bills — <?php echo $e($monthName); ?> (estimate)</div>
                </div>
                <form method="get" class="d-flex gap-2 d-print-none">
                    <input type="month" name="m" class="form-control w-auto" value="<?php echo $e($ym); ?>" aria-label="Month">
                    <button class="btn btn-primary fw-bold">Show</button>
                    <button type="button" class="btn btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
                </form>
            </div>
            <?php echo $message; ?>
            <?php if (!$ready): ?>
                <div class="alert alert-warning">Open <a href="admin_updates.php">System Update</a> and run the update (migration 0015) first.</div>
            <?php else: ?>

            <!-- ===== the answer ===== -->
            <div class="row g-3 mb-3">
                <div class="col-12 col-lg-4"><div class="cr-big cr-hero">
                    <div class="l">Must earn every day</div>
                    <div class="v"><?php echo $rs($T['per_day']); ?></div>
                    <div class="s">to cover all costs · <?php echo (int) $T['open_days']; ?> office days this month</div>
                    <div class="mt-2 fw-bold">With <?php echo $e(rtrim(rtrim(number_format($S['margin'], 1), '0'), '.')); ?>% profit: <?php echo $rs($T['per_day_profit']); ?> / day</div>
                </div></div>
                <div class="col-6 col-lg-4"><div class="cr-big">
                    <div class="l">Must earn per office hour</div>
                    <div class="v"><?php echo $rs($T['per_hour']); ?></div>
                    <div class="s"><?php echo $e($S['hours_per_day']); ?> office hours a day</div>
                    <div class="mt-2 fw-bold">With profit: <?php echo $rs($T['per_hour_profit']); ?> / hour</div>
                </div></div>
                <div class="col-6 col-lg-4"><div class="cr-big">
                    <div class="l">Total cost this month</div>
                    <div class="v"><?php echo $rs($T['total']); ?></div>
                    <div class="s">≈ <?php echo $rs($T['per_week']); ?> per week</div>
                    <div class="mt-2 fw-bold">With profit: <?php echo $rs($T['total_profit']); ?></div>
                </div></div>
                <div class="col-6 col-lg-4"><div class="cr-big cr-green">
                    <div class="l">Each hour of staff work must bring</div>
                    <div class="v"><?php echo $rs($T['per_staff_hour']); ?></div>
                    <div class="s"><?php echo number_format($T['staff_hours']); ?> staff hours planned this month (all staff together)</div>
                    <div class="mt-2 fw-bold">With profit: <?php echo $rs($T['per_staff_hour_profit']); ?> / staff hour</div>
                </div></div>
                <div class="col-6 col-lg-4"><div class="cr-big">
                    <div class="l">Salaries + bike to pay</div>
                    <div class="v"><?php echo $rs($T['staff_cost']); ?></div>
                    <div class="s">Salary <?php echo $rs($T['salary']); ?> + bike <?php echo $rs($T['bike']); ?></div>
                    <?php if ($R['is_current']): ?><div class="mt-2 small">Earned so far (day <?php echo (int) $R['days_passed']; ?> of <?php echo (int) $R['days_in_month']; ?>): <b><?php echo $rs($T['actual_so_far']); ?></b></div><?php endif; ?>
                </div></div>
                <div class="col-12 col-lg-4"><div class="cr-big">
                    <div class="l">Rent, bills &amp; office expenses</div>
                    <div class="v"><?php echo $rs($T['overhead']); ?></div>
                    <div class="s">Rent <?php echo $rs($T['rent']); ?> · bills <?php echo $rs($T['extra']); ?> · office <?php echo $rs($T['office']); ?></div>
                    <div class="mt-2 small">Adds <b><?php echo $rs($T['overhead_per_staff_hour'], 2); ?></b> to every staff hour</div>
                </div></div>
            </div>

            <!-- ===== where the money goes ===== -->
            <div class="card p-3 p-md-4 mb-3">
                <div class="fw-bold fs-5 mb-2"><i class="bi bi-pie-chart"></i> Where the money goes</div>
                <?php $parts = [['Salaries', $T['salary'], '#1d4fd8'], ['Bike / petrol', $T['bike'], '#0891b2'], ['Rent', $T['rent'], '#d97706'], ['Bills', $T['extra'], '#7c3aed'], ['Office expenses', $T['office'], '#dc2626']]; ?>
                <div class="cr-bar mb-2" role="img" aria-label="Cost breakdown">
                    <?php foreach ($parts as [$n, $v, $c]): if ($v > 0): ?><span style="width:<?php echo $pct($v, $T['total']); ?>%;background:<?php echo $c; ?>" title="<?php echo $e($n . ' ' . $pct($v, $T['total']) . '%'); ?>"></span><?php endif; endforeach; ?>
                </div>
                <div><?php foreach ($parts as [$n, $v, $c]): ?><span class="cr-key"><i style="background:<?php echo $c; ?>"></i><?php echo $e($n); ?> <b><?php echo $rs($v); ?></b> (<?php echo $pct($v, $T['total']); ?>%)</span><?php endforeach; ?></div>
                <div class="small text-muted mt-2">Office expenses = the higher of this month so far (<?php echo $rs($T['office_this']); ?>) and the average of the last 3 months (<?php echo $rs($T['office_avg']); ?>), from Upad entries on the "Office" account.</div>
            </div>

            <!-- ===== staff-wise ===== -->
            <div class="card p-3 p-md-4 mb-3">
                <div class="fw-bold fs-5 mb-1"><i class="bi bi-people"></i> Staff-wise monthly cost</div>
                <div class="small text-muted mb-2">Full-month estimate. Hourly staff: rate × usual hours per day × their working days. Monthly staff: full salary. "Earn per hour" = their own cost per hour + their share of rent &amp; bills.</div>
                <div class="table-responsive"><table class="table table-sm align-middle cr-table mb-0">
                    <thead><tr><th>Staff</th><th>Pay</th><th class="text-end">Hours / day</th><th class="text-end">Work days</th><th class="text-end">Salary</th><th class="text-end">Bike</th><th class="text-end">Month cost</th><th class="text-end">Cost / day</th><th class="text-end">Cost / hour</th><th class="text-end">Earn / hour</th><th class="text-end">With profit</th></tr></thead>
                    <tbody>
                    <?php foreach ($R['rows'] as $r): ?>
                        <tr>
                            <td class="fw-semibold"><?php echo $e($r['name']); ?></td>
                            <td class="small"><?php echo $r['type'] === 'hourly' ? $rs($r['rate'], 2) . ' / hour' : $rs($r['rate']) . ' / month'; ?><?php if ($r['rate_src'] !== 'Base rate'): ?><div class="text-muted" style="font-size:.75rem"><?php echo $e($r['rate_src']); ?></div><?php endif; ?></td>
                            <td class="text-end" title="<?php echo $e($r['hours_src']); ?>"><?php echo $e($r['hours_per_day']); ?> h<div class="text-muted" style="font-size:.72rem"><?php echo $e($r['hours_src']); ?></div></td>
                            <td class="text-end"><?php echo (int) $r['work_days']; ?></td>
                            <td class="text-end"><?php echo $rs($r['salary']); ?></td>
                            <td class="text-end"><?php echo $r['bike'] > 0 ? $rs($r['bike']) : '—'; ?></td>
                            <td class="text-end fw-bold"><?php echo $rs($r['cost']); ?></td>
                            <td class="text-end"><?php echo $rs($r['cost_per_day']); ?></td>
                            <td class="text-end"><?php echo $rs($r['cost_per_hour'], 2); ?></td>
                            <td class="text-end fw-bold"><?php echo $rs($r['earn_per_hour'], 2); ?></td>
                            <td class="text-end fw-bold text-success"><?php echo $rs($r['earn_per_hour_profit'], 2); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr class="fw-bold"><td colspan="4">Total (<?php echo count($R['rows']); ?> staff · <?php echo number_format($T['staff_hours']); ?> h)</td><td class="text-end"><?php echo $rs($T['salary']); ?></td><td class="text-end"><?php echo $rs($T['bike']); ?></td><td class="text-end"><?php echo $rs($T['staff_cost']); ?></td><td colspan="4"></td></tr></tfoot>
                </table></div>
            </div>

            <!-- ===== is the estimate right? ===== -->
            <?php $lp = $T['last_month_projected']; $la = $T['last_month_actual']; $dd = $la - $lp; $prevName = date('F Y', strtotime($ym . '-01 -1 month')); ?>
            <div class="card p-3 p-md-4 mb-3">
                <div class="fw-bold fs-5 mb-1"><i class="bi bi-check2-circle"></i> Is the estimate right? — check against <?php echo $e($prevName); ?></div>
                <div class="small text-muted mb-2">The same estimate made for last month, compared with what the salary engine really calculated (after attendance, leave and penalties). Staff who joined during last month are left out.</div>
                <div class="row g-2 text-center mb-2">
                    <div class="col-4"><div class="cr-big"><div class="l">Estimated</div><div class="v fs-4"><?php echo $rs($lp); ?></div></div></div>
                    <div class="col-4"><div class="cr-big"><div class="l">Really earned</div><div class="v fs-4"><?php echo $rs($la); ?></div></div></div>
                    <div class="col-4"><div class="cr-big"><div class="l">Difference</div><div class="v fs-4 <?php echo abs($dd) <= max(1, 0.1 * $lp) ? 'cr-diff-ok' : 'cr-diff-bad'; ?>"><?php echo ($dd >= 0 ? '+' : '−') . $rs(abs($dd)); ?></div><div class="s"><?php echo $lp > 0 ? round($dd / $lp * 100, 1) . '%' : '—'; ?></div></div></div>
                </div>
                <details><summary class="small fw-semibold">Show each staff member</summary>
                    <div class="table-responsive mt-2"><table class="table table-sm mb-0">
                        <thead><tr><th>Staff</th><th class="text-end">Estimated</th><th class="text-end">Really earned</th><th class="text-end">Difference</th></tr></thead>
                        <tbody><?php foreach ($R['rows'] as $r): if ($r['last_month_projected'] === null) continue; $d1 = $r['last_month_actual'] - $r['last_month_projected']; ?>
                            <tr><td><?php echo $e($r['name']); ?></td><td class="text-end"><?php echo $rs($r['last_month_projected']); ?></td><td class="text-end"><?php echo $rs($r['last_month_actual']); ?></td><td class="text-end <?php echo $d1 < -1 ? 'cr-diff-bad' : 'cr-diff-ok'; ?>"><?php echo ($d1 >= 0 ? '+' : '−') . $rs(abs($d1)); ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                    <div class="small text-muted mt-1">A minus means staff worked fewer hours / days than planned (leave, absence, penalties), so you paid less than the estimate.</div>
                </details>
            </div>

            <!-- ===== settings ===== -->
            <details class="card p-3 p-md-4 mb-3 d-print-none" <?php echo !empty($_GET['saved']) ? 'open' : ''; ?>>
                <summary class="fw-bold fs-5"><i class="bi bi-sliders"></i> Office days, hours, rent, bills &amp; profit %</summary>
                <form method="post" class="mt-3">
                    <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>"><input type="hidden" name="save_costs" value="1">
                    <div class="row g-3">
                        <div class="col-md-6"><div class="form-label fw-bold">Office closed on</div>
                            <?php foreach ($days as $i => $dn): ?><div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="closed_days[]" value="<?php echo $i; ?>" id="cd<?php echo $i; ?>" <?php echo in_array($i, $S['closed_days'], true) ? 'checked' : ''; ?> <?php echo $isAdmin ? '' : 'disabled'; ?>><label class="form-check-label" for="cd<?php echo $i; ?>"><?php echo $dn; ?></label></div><?php endforeach; ?></div>
                        <div class="col-6 col-md-2"><label class="form-label fw-bold" for="hours_per_day">Office hours / day</label><input type="number" step="0.5" min="1" max="24" class="form-control" id="hours_per_day" name="hours_per_day" value="<?php echo $e($S['hours_per_day']); ?>" <?php echo $isAdmin ? '' : 'disabled'; ?>></div>
                        <div class="col-6 col-md-2"><label class="form-label fw-bold" for="margin">Profit %</label><input type="number" step="1" min="0" max="500" class="form-control" id="margin" name="margin" value="<?php echo $e($S['margin']); ?>" <?php echo $isAdmin ? '' : 'disabled'; ?>></div>
                        <div class="col-6 col-md-2"><label class="form-label fw-bold" for="rent">Monthly rent (₹)</label><input type="number" step="1" min="0" class="form-control" id="rent" name="rent" value="<?php echo $e($T['rent']); ?>" <?php echo $isAdmin ? '' : 'disabled'; ?>></div>
                        <div class="col-12"><div class="form-label fw-bold">Other fixed monthly bills</div>
                            <?php $ex = $S['extra']; $want = count($ex) + 3; while (count($ex) < $want) { $ex[] = ['name' => '', 'amount' => '']; } // 3 empty rows to add new bills ?>
                            <?php foreach ($ex as $i => $x): ?>
                            <div class="row g-2 mb-1"><div class="col-7 col-md-4"><input class="form-control form-control-sm" name="extra_name[<?php echo $i; ?>]" maxlength="60" placeholder="e.g. Electricity, Internet, Software" value="<?php echo $e($x['name']); ?>" aria-label="Bill name" <?php echo $isAdmin ? '' : 'disabled'; ?>></div>
                                <div class="col-5 col-md-2"><input type="number" step="1" min="0" class="form-control form-control-sm" name="extra_amount[<?php echo $i; ?>]" placeholder="₹ / month" value="<?php echo $e($x['amount']); ?>" aria-label="Amount per month" <?php echo $isAdmin ? '' : 'disabled'; ?>></div></div>
                            <?php endforeach; ?>
                            <div class="form-text">Day-to-day expenses (tea, stationery, repairs …) are taken automatically from Upad entries on the "Office" account.</div>
                        </div>
                    </div>
                    <?php if ($isAdmin): ?><button class="btn btn-primary fw-bold mt-3"><i class="bi bi-save"></i> Save &amp; recalculate</button><?php endif; ?>
                </form>
            </details>
            <div class="small text-muted">This is an estimate for planning. The real salary for each person is calculated on the Salary Slip from actual attendance, leave and penalties.</div>
            <?php endif; ?>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?php require_once __DIR__ . '/../includes/saas_sidebar_toggle.php'; ?>
</body>
</html>
