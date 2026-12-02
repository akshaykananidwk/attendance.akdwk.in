<?php
session_start();
require_once '../db.php';
check_access(['admin', 'manager', 'hr']);

$company_id = (int) get_company_id();
$can_edit = in_array($_SESSION['role'] ?? '', ['admin', 'manager'], true);
$ready = travel_ready($conn);
$message = '';
$e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$alert = static fn (string $type, string $text) => "<div class='alert alert-{$type} fw-semibold'>" . htmlspecialchars($text) . '</div>';

if ($ready) {
    travel_autoclose($conn, $company_id);
}

/* ---------- actions ---------- */
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        die('CSRF Token validation failed.');
    }
    if (!$can_edit) {
        $message = $alert('danger', 'Only admin or manager can change bike trips.');
    } elseif (isset($_POST['save_rates'])) {
        $n = 0;
        foreach ((array) ($_POST['rate'] ?? []) as $uid => $rate) {
            $uid = (int) $uid;
            $rate = is_numeric($rate) ? round(max(0, min(1000, (float) $rate)), 2) : 0.0;
            $on = !empty($_POST['enabled'][$uid]) ? 1 : 0;
            $st = $conn->prepare("UPDATE users SET travel_enabled = ?, travel_rate_per_km = ? WHERE id = ? AND company_id = ? AND role = 'staff'");
            $st->bind_param('idii', $on, $rate, $uid, $company_id);
            $st->execute();
            $n += $st->affected_rows;
            $st->close();
        }
        write_audit_log($conn, 'travel.rates', "changed={$n}");
        $message = $alert('success', 'Bike allowance settings saved. New ₹/km applies to trips started from now.');
    } elseif (isset($_POST['trip_action'])) {
        $trip = travel_trip($conn, (int) ($_POST['trip_id'] ?? 0));
        if (!$trip || (int) $trip['company_id'] !== $company_id) {
            $message = $alert('danger', 'Trip not found.');
        } else {
            $act = (string) $_POST['trip_action'];
            if ($act === 'end_now' && $trip['status'] === 'active') {
                travel_finish($conn, $trip, null, null, null, null, 'Ended by admin');
                $message = $alert('success', 'Trip ended.');
            } else {
                $km = isset($_POST['final_km']) && is_numeric($_POST['final_km']) ? (float) $_POST['final_km'] : null;
                $err = travel_admin_update($conn, $trip, $act, $km, (string) ($_POST['admin_note'] ?? ''), (int) $_SESSION['user_id']);
                $message = $err !== '' ? $alert('danger', $err) : $alert('success', $act === 'reject' ? 'Trip rejected — it will not be paid.' : 'Trip saved. Salary updated.');
            }
        }
    }
}

/* ---------- data ---------- */
$ym = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['m'] ?? '')) ? (string) $_GET['m'] : date('Y-m');
$from = "$ym-01";
$to = date('Y-m-t', strtotime($from));
$fStaff = (int) ($_GET['staff'] ?? 0);
$tripId = (int) ($_GET['trip'] ?? 0);
$staff = [];
$live = [];
$summary = [];
$trips = [];
$detail = null;
if ($ready) {
    $activeF = staff_sql_active_filter('');
    $st = $conn->prepare("SELECT id, name, phone_number, travel_enabled, travel_rate_per_km FROM users WHERE role = 'staff' AND company_id = ?{$activeF} ORDER BY travel_enabled DESC, name");
    $st->bind_param('i', $company_id);
    $st->execute();
    $staff = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $st = $conn->prepare("SELECT t.*, u.name, u.phone_number,
            (SELECT CONCAT(p.lat, ',', p.lng, ',', p.recorded_at) FROM travel_points p WHERE p.trip_id = t.id ORDER BY p.recorded_at DESC, p.id DESC LIMIT 1) AS last_point
        FROM travel_trips t JOIN users u ON u.id = t.user_id WHERE t.company_id = ? AND t.status = 'active' ORDER BY t.started_at");
    $st->bind_param('i', $company_id);
    $st->execute();
    $live = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $st = $conn->prepare("SELECT u.id, u.name, u.travel_rate_per_km, COUNT(t.id) AS trips, COALESCE(SUM(t.final_km),0) AS km, COALESCE(SUM(t.amount),0) AS amount
        FROM travel_trips t JOIN users u ON u.id = t.user_id
        WHERE t.company_id = ? AND t.status = 'completed' AND t.trip_date BETWEEN ? AND ? GROUP BY u.id, u.name, u.travel_rate_per_km ORDER BY amount DESC");
    $st->bind_param('iss', $company_id, $from, $to);
    $st->execute();
    $summary = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $sql = "SELECT t.*, u.name FROM travel_trips t JOIN users u ON u.id = t.user_id
        WHERE t.company_id = ? AND t.trip_date BETWEEN ? AND ? AND t.status <> 'cancelled'" . ($fStaff ? ' AND t.user_id = ?' : '') . ' ORDER BY t.started_at DESC LIMIT 500';
    $st = $conn->prepare($sql);
    if ($fStaff) {
        $st->bind_param('issi', $company_id, $from, $to, $fStaff);
    } else {
        $st->bind_param('iss', $company_id, $from, $to);
    }
    $st->execute();
    $trips = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    if ($tripId) {
        $detail = travel_trip($conn, $tripId);
        if ($detail && (int) $detail['company_id'] === $company_id) {
            $u = travel_user($conn, (int) $detail['user_id']);
            $detail['name'] = $u['name'] ?? '';
            $detail['route'] = travel_route_points($conn, $tripId);
        } else {
            $detail = null;
        }
    }
}
$grand = ['km' => array_sum(array_column($summary, 'km')), 'amount' => array_sum(array_column($summary, 'amount')), 'trips' => array_sum(array_column($summary, 'trips'))];
$csrf = generate_csrf_token();
$q = static fn (array $over) => '?' . http_build_query(array_merge(['m' => $ym, 'staff' => $fStaff ?: null], $over));
$livePins = [];
foreach ($live as $l) {
    if ($l['last_point']) {
        [$la, $ln, $at] = explode(',', $l['last_point'], 3);
        $livePins[] = ['id' => (int) $l['id'], 'lat' => (float) $la, 'lng' => (float) $ln, 'name' => $l['name'], 'to' => $l['destination'], 'km' => round((float) $l['gps_km'], 2), 'ts' => strtotime($at), 'url' => $q(['trip' => (int) $l['id']])];
    }
}
$statusBadge = static fn (string $s) => ['active' => '<span class="badge bg-success">Running</span>', 'completed' => '<span class="badge bg-primary">Done</span>', 'rejected' => '<span class="badge bg-danger">Rejected</span>'][$s] ?? '<span class="badge bg-secondary">' . htmlspecialchars($s) . '</span>';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bike Trips | <?php echo $e(app_brand()); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css">
    <link rel="stylesheet" href="../assets/saas_theme.css?v=<?php echo app_asset_version(); ?>">
    <link rel="stylesheet" href="../assets/css/travel.css?v=<?php echo app_asset_version('assets/css/travel.css'); ?>">
    <?php echo app_pwa_head(); ?>
</head>
<body>
<div class="saas-sidebar-backdrop" id="saasSidebarBackdrop"></div>
<div class="container-fluid p-0">
    <div class="row g-0">
        <?php require_once __DIR__ . '/../includes/saas_sidebar_admin.php'; ?>
        <div class="col-md-10 main-content p-3 p-md-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <h3 class="fw-bold mb-0"><i class="bi bi-bicycle text-primary"></i> Bike Trips &amp; Petrol</h3>
                <form method="get" class="d-flex flex-wrap gap-2">
                    <input type="month" name="m" class="form-control w-auto" value="<?php echo $e($ym); ?>" aria-label="Month">
                    <select name="staff" class="form-select w-auto" aria-label="Staff">
                        <option value="">All staff</option>
                        <?php foreach ($staff as $s): ?><option value="<?php echo (int) $s['id']; ?>" <?php echo $fStaff === (int) $s['id'] ? 'selected' : ''; ?>><?php echo $e($s['name']); ?></option><?php endforeach; ?>
                    </select>
                    <button class="btn btn-primary fw-bold">Show</button>
                </form>
            </div>
            <?php echo $message; ?>

            <?php if (!$ready): ?>
                <div class="alert alert-warning">Bike tracking tables are not created yet. Open <a href="admin_updates.php">Updates</a> and run the update (database migration 0012).</div>
            <?php else: ?>

            <?php if ($detail): ?>
            <!-- ===== TRIP DETAIL ===== -->
            <div class="card p-3 p-md-4 mb-3">
                <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                    <div>
                        <a href="<?php echo $e($q(['trip' => null])); ?>" class="small fw-semibold"><i class="bi bi-arrow-left"></i> All trips</a>
                        <div class="fs-5 fw-bold mt-1"><?php echo $e($detail['name']); ?> → <?php echo $e($detail['destination']); ?></div>
                        <div class="small text-muted"><?php echo $e(date('d M Y, h:i A', strtotime($detail['started_at']))); ?><?php echo $detail['ended_at'] ? ' – ' . $e(date('h:i A', strtotime($detail['ended_at']))) : ''; ?> · <?php echo $e(travel_duration_text($detail['started_at'], $detail['ended_at'])); ?></div>
                    </div>
                    <div class="text-end"><?php echo $statusBadge($detail['status']); ?><?php if ($detail['auto_closed']): ?> <span class="badge bg-warning text-dark">Auto-ended</span><?php endif; ?></div>
                </div>
                <?php if ($detail['status'] === 'active'): ?>
                <div class="tr-livebar mb-2" id="trLiveBar"><span class="tr-dot"></span> <b>Live</b> · <span id="trSeen">waiting for GPS…</span>
                    <label class="ms-auto small"><input type="checkbox" id="trFollow" checked> Follow on map</label></div>
                <?php endif; ?>
                <div id="trAdminMap" class="tr-map tr-map-lg mb-2" role="img" aria-label="Route map"></div>
                <div class="tr-replay mb-3" id="trReplay">
                    <button type="button" class="btn btn-sm btn-primary fw-bold" id="trPlay"><i class="bi bi-play-fill"></i> Play route</button>
                    <div class="btn-group btn-group-sm" role="group" aria-label="Replay speed">
                        <button type="button" class="btn btn-outline-primary" data-speed="1">1×</button>
                        <button type="button" class="btn btn-outline-primary active" data-speed="5">5×</button>
                        <button type="button" class="btn btn-outline-primary" data-speed="20">20×</button>
                    </div>
                    <input type="range" class="form-range flex-fill" id="trSeek" min="0" max="1000" value="1000" aria-label="Replay position">
                    <span class="small fw-semibold text-nowrap" id="trClock">—</span>
                </div>
                <div class="row g-2 text-center mb-3">
                    <div class="col-6 col-md-3"><div class="tr-stat"><div class="tr-num" id="trKmLive"><?php echo number_format((float) $detail['gps_km'], 2); ?></div><div class="tr-lbl">GPS km</div></div></div>
                    <div class="col-6 col-md-3"><div class="tr-stat"><div class="tr-num"><?php
                        $odo = ($detail['odometer_start'] !== null && $detail['odometer_end'] !== null) ? (int) $detail['odometer_end'] - (int) $detail['odometer_start'] : null;
                        echo $odo === null ? '—' : $e($odo); ?></div><div class="tr-lbl">meter km</div></div></div>
                    <div class="col-6 col-md-3"><div class="tr-stat"><div class="tr-num"><?php echo number_format((float) $detail['final_km'], 2); ?></div><div class="tr-lbl">paid km × ₹<?php echo $e(number_format((float) $detail['rate_per_km'], 2)); ?></div></div></div>
                    <div class="col-6 col-md-3"><div class="tr-stat tr-money"><div class="tr-num" id="trAmtLive">₹<?php echo number_format((float) ($detail['status'] === 'active' ? $detail['gps_km'] * $detail['rate_per_km'] : $detail['amount']), 2); ?></div><div class="tr-lbl"><?php echo $detail['status'] === 'active' ? 'so far' : 'amount'; ?></div></div></div>
                </div>
                <?php if ($odo !== null && $detail['gps_km'] > 0 && abs($odo - (float) $detail['gps_km']) > max(2, 0.2 * $odo)): ?>
                    <div class="alert alert-warning small"><i class="bi bi-exclamation-triangle"></i> Meter reading (<?php echo $e($odo); ?> km) and GPS (<?php echo number_format((float) $detail['gps_km'], 1); ?> km) differ a lot — please check. GPS can miss distance if the phone screen was locked.</div>
                <?php endif; ?>
                <div class="small mb-3">
                    <?php if ($detail['start_lat']): ?><a target="_blank" rel="noopener" href="<?php echo $e(travel_map_link($detail['start_lat'], $detail['start_lng'])); ?>"><i class="bi bi-geo-alt-fill text-success"></i> Start point</a><?php endif; ?>
                    <?php if ($detail['end_lat']): ?> · <a target="_blank" rel="noopener" href="<?php echo $e(travel_map_link($detail['end_lat'], $detail['end_lng'])); ?>"><i class="bi bi-geo-alt-fill text-danger"></i> End point</a><?php endif; ?>
                    · <?php echo (int) $detail['point_count']; ?> GPS points
                    <?php if ($detail['end_note']): ?><div class="mt-1"><i class="bi bi-chat-left-text"></i> Staff / system note: <?php echo $e($detail['end_note']); ?></div><?php endif; ?>
                    <?php if ($detail['admin_note']): ?><div class="mt-1"><i class="bi bi-person-check"></i> Admin note: <?php echo $e($detail['admin_note']); ?></div><?php endif; ?>
                </div>
                <?php if ($can_edit): ?>
                <form method="post" class="row g-2 align-items-end">
                    <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                    <input type="hidden" name="trip_id" value="<?php echo (int) $detail['id']; ?>">
                    <?php if ($detail['status'] === 'active'): ?>
                        <div class="col-12"><button name="trip_action" value="end_now" class="btn btn-warning fw-bold" onclick="return confirm('End this running trip now?')"><i class="bi bi-stop-circle"></i> End this trip now</button></div>
                    <?php else: ?>
                        <div class="col-6 col-md-3"><label class="form-label small fw-bold" for="fKm">Paid km</label><input id="fKm" type="number" step="0.01" min="0" max="<?php echo TRAVEL_MAX_TRIP_KM; ?>" name="final_km" class="form-control" value="<?php echo $e(number_format((float) $detail['final_km'], 2, '.', '')); ?>" required></div>
                        <div class="col-6 col-md-5"><label class="form-label small fw-bold" for="fNote">Note</label><input id="fNote" type="text" maxlength="255" name="admin_note" class="form-control" value="<?php echo $e($detail['admin_note']); ?>" placeholder="e.g. corrected from meter"></div>
                        <div class="col-12 col-md-4 d-flex gap-2">
                            <button name="trip_action" value="save" class="btn btn-success fw-bold flex-fill"><i class="bi bi-check2"></i> <?php echo $detail['status'] === 'rejected' ? 'Approve' : 'Save'; ?></button>
                            <?php if ($detail['status'] !== 'rejected'): ?><button name="trip_action" value="reject" formnovalidate class="btn btn-outline-danger fw-bold flex-fill" onclick="return confirm('Reject this trip? It will not be paid.')"><i class="bi bi-x-lg"></i> Reject</button><?php endif; ?>
                        </div>
                    <?php endif; ?>
                </form>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- ===== LIVE NOW ===== -->
            <div class="card p-3 p-md-4 mb-3">
                <div class="fw-bold fs-5 mb-2"><span class="text-success">●</span> On the road now <span class="badge bg-success ms-1"><?php echo count($live); ?></span></div>
                <?php if (!$live): ?>
                    <div class="text-muted">Nobody is on a bike trip right now.</div>
                <?php else: ?>
                    <div id="trLiveMap" class="tr-map mb-3" role="img" aria-label="Live map of staff on trips"></div>
                    <div class="list-group list-group-flush">
                    <?php foreach ($live as $l): ?>
                        <a class="list-group-item list-group-item-action px-0" href="<?php echo $e($q(['trip' => (int) $l['id']])); ?>">
                            <div class="d-flex justify-content-between"><b><?php echo $e($l['name']); ?></b><span class="fw-bold"><span data-live-km="<?php echo (int) $l['id']; ?>"><?php echo number_format((float) $l['gps_km'], 2); ?></span> km</span></div>
                            <div class="small text-muted">→ <?php echo $e($l['destination']); ?> · since <?php echo $e(date('h:i A', strtotime($l['started_at']))); ?><?php echo $l['last_point'] ? ' · last GPS ' . $e(date('h:i A', strtotime(explode(',', $l['last_point'], 3)[2]))) : ' · no GPS yet'; ?></div>
                        </a>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- ===== MONTH SUMMARY ===== -->
            <div class="card p-3 p-md-4 mb-3">
                <div class="fw-bold fs-5 mb-2"><i class="bi bi-fuel-pump"></i> Petrol / bike allowance — <?php echo $e(date('F Y', strtotime($from))); ?></div>
                <div class="row g-2 text-center mb-3">
                    <div class="col-4"><div class="tr-stat"><div class="tr-num"><?php echo (int) $grand['trips']; ?></div><div class="tr-lbl">trips</div></div></div>
                    <div class="col-4"><div class="tr-stat"><div class="tr-num"><?php echo number_format((float) $grand['km'], 1); ?></div><div class="tr-lbl">km</div></div></div>
                    <div class="col-4"><div class="tr-stat tr-money"><div class="tr-num">₹<?php echo number_format((float) $grand['amount'], 0); ?></div><div class="tr-lbl">to pay (in salary)</div></div></div>
                </div>
                <?php if ($summary): ?>
                <div class="table-responsive"><table class="table align-middle mb-0">
                    <thead><tr><th>Staff</th><th class="text-end">Trips</th><th class="text-end">km</th><th class="text-end">₹/km</th><th class="text-end">Amount</th></tr></thead>
                    <tbody><?php foreach ($summary as $s): ?>
                        <tr><td><a href="<?php echo $e($q(['staff' => (int) $s['id'], 'trip' => null])); ?>" class="fw-bold"><?php echo $e($s['name']); ?></a></td><td class="text-end"><?php echo (int) $s['trips']; ?></td><td class="text-end"><?php echo number_format((float) $s['km'], 2); ?></td><td class="text-end">₹<?php echo number_format((float) $s['travel_rate_per_km'], 2); ?></td><td class="text-end fw-bold text-success">₹<?php echo number_format((float) $s['amount'], 2); ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
                <div class="small text-muted mt-2">This amount is added automatically to each staff member's salary for this month (Reports, Salary slip, Staff dashboard).</div>
                <?php endif; ?>
            </div>

            <!-- ===== TRIP LIST ===== -->
            <div class="card p-3 p-md-4 mb-3">
                <div class="fw-bold fs-5 mb-2"><i class="bi bi-list-ul"></i> All trips <?php echo $fStaff ? '— ' . $e(array_column($staff, 'name', 'id')[$fStaff] ?? '') : ''; ?></div>
                <?php if (!$trips): ?>
                    <div class="text-muted">No trips in this month.</div>
                <?php else: ?>
                <div class="table-responsive"><table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Date</th><th>Staff</th><th>Going to</th><th class="text-end">km</th><th class="text-end">₹</th><th>Status</th></tr></thead>
                    <tbody><?php foreach ($trips as $t): $km = $t['status'] === 'active' ? $t['gps_km'] : $t['final_km']; ?>
                        <tr style="cursor:pointer" onclick="location.href='<?php echo $e($q(['trip' => (int) $t['id']])); ?>'">
                            <td class="text-nowrap small"><?php echo $e(date('d M, h:i A', strtotime($t['started_at']))); ?></td>
                            <td class="fw-semibold"><?php echo $e($t['name']); ?></td>
                            <td><a href="<?php echo $e($q(['trip' => (int) $t['id']])); ?>"><?php echo $e($t['destination']); ?></a></td>
                            <td class="text-end"><?php echo number_format((float) $km, 2); ?></td>
                            <td class="text-end fw-bold"><?php echo number_format((float) $t['amount'], 2); ?></td>
                            <td><?php echo $statusBadge($t['status']); ?><?php echo $t['auto_closed'] ? ' <span class="badge bg-warning text-dark">Auto</span>' : ''; ?><?php echo $t['adjusted_by'] ? ' <span class="badge bg-secondary">Edited</span>' : ''; ?></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
                <?php endif; ?>
            </div>

            <!-- ===== SETTINGS: WHO GETS BIKE ALLOWANCE ===== -->
            <details class="card p-3 p-md-4 mb-3" <?php echo !array_filter(array_column($staff, 'travel_enabled')) ? 'open' : ''; ?>>
                <summary class="fw-bold fs-5"><i class="bi bi-gear"></i> Who uses a bike? Set ₹ per km</summary>
                <form method="post" class="mt-3">
                    <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                    <div class="table-responsive"><table class="table align-middle">
                        <thead><tr><th>Staff</th><th>Bike allowance</th><th style="width:150px">₹ per km</th></tr></thead>
                        <tbody><?php foreach ($staff as $s): $sid = (int) $s['id']; ?>
                            <tr>
                                <td class="fw-semibold"><label for="en<?php echo $sid; ?>"><?php echo $e($s['name']); ?></label></td>
                                <td><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="en<?php echo $sid; ?>" name="enabled[<?php echo $sid; ?>]" value="1" <?php echo $s['travel_enabled'] ? 'checked' : ''; ?> <?php echo $can_edit ? '' : 'disabled'; ?>></div></td>
                                <td><input type="number" step="0.01" min="0" max="1000" name="rate[<?php echo $sid; ?>]" class="form-control form-control-sm" value="<?php echo $e(number_format((float) $s['travel_rate_per_km'], 2, '.', '')); ?>" aria-label="Rate per km for <?php echo $e($s['name']); ?>" <?php echo $can_edit ? '' : 'disabled'; ?>></td>
                            </tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                    <?php if ($can_edit): ?><button name="save_rates" value="1" class="btn btn-primary fw-bold"><i class="bi bi-save"></i> Save</button><?php endif; ?>
                    <div class="small text-muted mt-2">Staff with the switch ON see <b>Bike</b> in their app. A changed ₹/km applies to new trips; old trips keep the rate they started with.</div>
                </form>
            </details>
            <?php endif; ?>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?php if ($ready): ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>
<script>
window.TRADMIN = <?php echo json_encode([
    'api' => 'admin_travel_api.php',
    'trip' => $detail ? ['id' => (int) $detail['id'], 'status' => $detail['status'], 'rate' => (float) $detail['rate_per_km'], 'name' => $detail['name']] : null,
    'route' => $detail['route'] ?? [],
    'pins' => $livePins,
    'liveIds' => array_map(static fn ($l) => (int) $l['id'], $live),
    'overview' => !$detail,
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>;
</script>
<script src="../assets/js/travel-admin.js?v=<?php echo app_asset_version('assets/js/travel-admin.js'); ?>"></script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/saas_sidebar_toggle.php'; ?>
</body>
</html>
