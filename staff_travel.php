<?php
session_start();
require_once 'db.php';
require_once __DIR__ . '/includes/staff_portal_guard.php';

$user_id = (int) $_SESSION['user_id'];
$csrf_token = generate_csrf_token();
$ready = travel_ready($conn);
if ($ready) {
    travel_autoclose($conn);
}
$me = $ready ? travel_user($conn, $user_id) : null;
$enabled = $me && (int) $me['travel_enabled'] === 1;
$active = $ready ? travel_active_trip($conn, $user_id) : null;

$ym = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['m'] ?? '')) ? (string) $_GET['m'] : date('Y-m');
[$yy, $mm] = array_map('intval', explode('-', $ym));
$tot = $ready ? travel_month_totals($conn, $user_id, $yy, $mm) : ['trips' => 0, 'km' => 0, 'amount' => 0];
$trips = [];
if ($ready) {
    $from = "$ym-01";
    $to = date('Y-m-t', strtotime($from));
    $st = $conn->prepare("SELECT * FROM travel_trips WHERE user_id = ? AND trip_date BETWEEN ? AND ? AND status <> 'cancelled' ORDER BY started_at DESC");
    $st->bind_param('iss', $user_id, $from, $to);
    $st->execute();
    $trips = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
}
$route = $active ? travel_route($conn, (int) $active['id']) : [];
$e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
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
    <link rel="stylesheet" href="assets/saas_theme.css?v=<?php echo app_asset_version(); ?>">
    <link rel="stylesheet" href="assets/css/travel.css?v=<?php echo app_asset_version('assets/css/travel.css'); ?>">
    <?php echo app_pwa_head(); ?>
</head>
<body>
<div class="saas-sidebar-backdrop" id="saasSidebarBackdrop" aria-hidden="true"></div>
<div class="container-fluid p-0">
    <div class="row g-0">
        <?php require_once __DIR__ . '/includes/saas_sidebar_staff.php'; ?>
        <div class="col-md-10 main-content">
            <h3 class="fw-bold mb-3"><i class="bi bi-bicycle"></i> Bike Trips</h3>

            <?php if (!$ready): ?>
                <div class="alert alert-warning">Bike tracking is being set up. Please ask the admin to run the latest update.</div>
            <?php elseif (!$enabled && !$active): ?>
                <div class="alert alert-info">Bike / petrol allowance is not turned on for you. Ask the admin if you use your bike for office work.</div>
            <?php elseif (staff_is_readonly_session()): ?>
                <div class="alert alert-secondary">Archive mode: you can see old trips only.</div>
            <?php else: ?>

            <!-- START -->
            <div class="card p-3 p-md-4 mb-3 tr-card <?php echo $active ? 'd-none' : ''; ?>" id="trStartCard">
                <div class="fw-bold fs-5 mb-1">Where are you going?</div>
                <div class="small text-muted mb-3">ક્યાં જાઓ છો? બોલો અથવા લખો — Speak or type the place.</div>
                <div class="input-group input-group-lg mb-2">
                    <input type="text" id="trDest" class="form-control" maxlength="255" placeholder="e.g. Jamnagar – Patel Traders" aria-label="Destination" autocomplete="off">
                    <button class="btn btn-outline-primary" type="button" id="trMic" title="Speak" aria-label="Speak the destination"><i class="bi bi-mic-fill"></i></button>
                </div>
                <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                    <select id="trLang" class="form-select form-select-sm w-auto" aria-label="Speech language">
                        <?php foreach (['gu-IN' => 'ગુજરાતી', 'hi-IN' => 'हिंदी', 'en-IN' => 'English'] as $sl => $sn): ?><option value="<?php echo $sl; ?>" <?php echo i18n_speech_lang() === $sl ? 'selected' : ''; ?>><?php echo $sn; ?></option><?php endforeach; ?>
                    </select>
                    <span class="small text-muted" id="trMicMsg"></span>
                </div>
                <details class="mb-3"><summary class="small fw-semibold text-muted">Bike meter reading (optional)</summary>
                    <input type="number" id="trOdoStart" class="form-control mt-2" inputmode="numeric" min="0" max="9999999" placeholder="Meter km at start, e.g. 45210" aria-label="Meter reading at start">
                </details>
                <button type="button" class="btn btn-success btn-lg w-100 fw-bold py-3" id="trStartBtn"><i class="bi bi-play-circle-fill"></i> Start trip</button>
                <div class="small text-muted mt-2"><i class="bi bi-geo-alt"></i> Your phone will ask to allow location. Choose <b>Allow</b>.</div>
            </div>

            <!-- RUNNING -->
            <div class="card p-3 p-md-4 mb-3 tr-card tr-live <?php echo $active ? '' : 'd-none'; ?>" id="trLiveCard">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div>
                        <div class="small text-muted fw-semibold">GOING TO</div>
                        <div class="fw-bold fs-5" id="trLiveDest"><?php echo $e($active['destination'] ?? ''); ?></div>
                    </div>
                    <span class="badge bg-success tr-pulse">● Live</span>
                </div>
                <div class="row g-2 text-center my-3">
                    <div class="col-4"><div class="tr-stat"><div class="tr-num" id="trKm">0.00</div><div class="tr-lbl">km</div></div></div>
                    <div class="col-4"><div class="tr-stat"><div class="tr-num" id="trTime">0:00</div><div class="tr-lbl">time</div></div></div>
                    <div class="col-4"><div class="tr-stat"><div class="tr-num" id="trAmt">₹0</div><div class="tr-lbl">₹<?php echo $e(number_format((float) ($active['rate_per_km'] ?? $me['travel_rate_per_km'] ?? 0), 2)); ?>/km</div></div></div>
                </div>
                <div id="trMap" class="tr-map" role="img" aria-label="Map of your trip"></div>
                <div class="small mt-2" id="trGps">Waiting for GPS…</div>
                <div class="alert alert-warning small py-2 mt-2 mb-3"><i class="bi bi-phone"></i> <b>Keep this screen open</b> while riding (put the phone in a holder). If you close the app or lock the phone, GPS may stop.</div>
                <details class="mb-2"><summary class="small fw-semibold text-muted">Meter reading / note at end (optional)</summary>
                    <input type="number" id="trOdoEnd" class="form-control mt-2" inputmode="numeric" min="0" max="9999999" placeholder="Meter km at end" aria-label="Meter reading at end">
                    <input type="text" id="trNote" class="form-control mt-2" maxlength="255" placeholder="Note, e.g. delivered 2 boxes" aria-label="Note">
                </details>
                <button type="button" class="btn btn-danger btn-lg w-100 fw-bold py-3" id="trEndBtn"><i class="bi bi-stop-circle-fill"></i> End trip — reached</button>
                <button type="button" class="btn btn-link btn-sm text-muted mt-1" id="trCancelBtn">Started by mistake? Cancel this trip</button>
            </div>
            <?php endif; ?>

            <div id="trMsg" role="status" aria-live="polite"></div>

            <!-- MONTH SUMMARY + HISTORY -->
            <?php if ($ready): ?>
            <div class="card p-3 p-md-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <div class="fw-bold fs-5"><i class="bi bi-clock-history"></i> My trips</div>
                    <form method="get" class="d-flex gap-2"><input type="month" name="m" class="form-control form-control-sm" value="<?php echo $e($ym); ?>" aria-label="Month" onchange="this.form.submit()"></form>
                </div>
                <div class="row g-2 text-center mb-3">
                    <div class="col-4"><div class="tr-stat"><div class="tr-num"><?php echo (int) $tot['trips']; ?></div><div class="tr-lbl">trips</div></div></div>
                    <div class="col-4"><div class="tr-stat"><div class="tr-num"><?php echo number_format((float) $tot['km'], 1); ?></div><div class="tr-lbl">km</div></div></div>
                    <div class="col-4"><div class="tr-stat tr-money"><div class="tr-num">₹<?php echo number_format((float) $tot['amount'], 0); ?></div><div class="tr-lbl">added to salary</div></div></div>
                </div>
                <?php if (!$trips): ?>
                    <div class="text-center text-muted py-3">No trips in <?php echo $e(date('F Y', strtotime("$ym-01"))); ?>.</div>
                <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($trips as $t):
                        $km = $t['status'] === 'active' ? (float) $t['gps_km'] : (float) $t['final_km'];
                        $badge = ['active' => ['bg-success', 'Running'], 'completed' => ['bg-primary', 'Done'], 'rejected' => ['bg-danger', 'Rejected']][$t['status']] ?? ['bg-secondary', $t['status']]; ?>
                    <div class="list-group-item px-0">
                        <div class="d-flex justify-content-between gap-2">
                            <div class="fw-bold text-truncate"><?php echo $e($t['destination']); ?></div>
                            <div class="fw-bold text-nowrap <?php echo $t['status'] === 'rejected' ? 'text-danger text-decoration-line-through' : 'text-success'; ?>">₹<?php echo number_format((float) ($t['status'] === 'rejected' ? $km * $t['rate_per_km'] : $t['amount']), 2); ?></div>
                        </div>
                        <div class="small text-muted d-flex flex-wrap gap-2 align-items-center">
                            <span><?php echo $e(date('d M, h:i A', strtotime($t['started_at']))); ?></span>
                            <span>· <?php echo number_format($km, 2); ?> km</span>
                            <span>· <?php echo $e(travel_duration_text($t['started_at'], $t['ended_at'])); ?></span>
                            <span class="badge <?php echo $badge[0]; ?>"><?php echo $e($badge[1]); ?></span>
                            <?php if ($t['auto_closed']): ?><span class="badge bg-warning text-dark">Auto-ended</span><?php endif; ?>
                        </div>
                        <?php if ($t['admin_note']): ?><div class="small mt-1"><i class="bi bi-chat-left-text"></i> <?php echo te('Admin:'); ?> <?php echo $e($t['admin_note']); ?></div><?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?php if ($ready && ($enabled || $active) && !staff_is_readonly_session()): ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>
<script>
window.TRAVEL = <?php echo json_encode([
    'csrf' => $csrf_token,
    'rate' => (float) ($active['rate_per_km'] ?? $me['travel_rate_per_km'] ?? 0),
    'trip' => $active ? ['id' => (int) $active['id'], 'started_ts' => strtotime($active['started_at']) * 1000, 'km' => (float) $active['gps_km'], 'destination' => $active['destination']] : null,
    'route' => $route,
], JSON_UNESCAPED_UNICODE); ?>;
</script>
<script src="assets/js/travel.js?v=<?php echo app_asset_version('assets/js/travel.js'); ?>"></script>
<?php endif; ?>
<?php require_once __DIR__ . '/includes/saas_sidebar_toggle.php'; ?>
</body>
</html>
