<?php
/** JSON API for the staff bike-trip page: start / points / end / cancel / status. */
session_start();
require_once 'db.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function travel_json(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'staff') {
    travel_json(['ok' => false, 'error' => 'Please log in again.', 'login' => true], 401);
}
require_once __DIR__ . '/includes/staff_portal_guard.php';
if (!travel_ready($conn)) {
    travel_json(['ok' => false, 'error' => 'Bike tracking is being set up. Ask the admin to run the update.'], 503);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    travel_json(['ok' => false, 'error' => 'POST only'], 405);
}
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) {
    travel_json(['ok' => false, 'error' => 'Bad request'], 400);
}
if (!verify_csrf_token((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($in['csrf'] ?? '')))) {
    travel_json(['ok' => false, 'error' => 'Session expired. Reload the page.', 'reload' => true], 403);
}
if (staff_is_readonly_session()) {
    travel_json(['ok' => false, 'error' => 'Read-only account.'], 403);
}

$uid = (int) $_SESSION['user_id'];
$action = (string) ($in['action'] ?? '');
travel_autoclose($conn);

$view = static function (?array $t): ?array {
    if (!$t) {
        return null;
    }

    return [
        'id' => (int) $t['id'], 'status' => $t['status'], 'destination' => $t['destination'],
        'started_at' => $t['started_at'], 'started_ts' => strtotime($t['started_at']) * 1000,
        'ended_at' => $t['ended_at'], 'km' => round((float) ($t['status'] === 'active' ? $t['gps_km'] : $t['final_km']), 2),
        'rate' => (float) $t['rate_per_km'], 'amount' => (float) $t['amount'], 'points' => (int) $t['point_count'],
    ];
};
$intOrNull = static fn ($v) => ($v === null || $v === '' || !is_numeric($v)) ? null : (int) $v;

switch ($action) {
    case 'status':
        travel_json(['ok' => true, 'trip' => $view(travel_active_trip($conn, $uid))]);

    case 'start':
        if (throttle_locked($conn, 'travel_start:' . $uid) > 0) {
            travel_json(['ok' => false, 'error' => 'Too many trips started. Please wait a few minutes.'], 429);
        }
        throttle_hit($conn, 'travel_start:' . $uid, 30, 3600, 900, 'travel start'); // max 30 trips per hour
        [$trip, $err] = travel_start($conn, $uid, (string) ($in['destination'] ?? ''), $in['lat'] ?? null, $in['lng'] ?? null, $in['acc'] ?? null, $intOrNull($in['odometer'] ?? null));
        if (!$trip) {
            travel_json(['ok' => false, 'error' => $err], 422);
        }
        travel_json(['ok' => true, 'trip' => $view($trip)]);

    case 'points':
        $trip = travel_active_trip($conn, $uid);
        if (!$trip || (int) $trip['id'] !== (int) ($in['trip_id'] ?? 0)) {
            travel_json(['ok' => false, 'error' => 'This trip has already ended.', 'ended' => true], 409);
        }
        $n = travel_add_points($conn, $trip, is_array($in['points'] ?? null) ? $in['points'] : []);
        travel_json(['ok' => true, 'saved' => $n, 'trip' => $view(travel_trip($conn, (int) $trip['id']))]);

    case 'end':
        $trip = travel_active_trip($conn, $uid);
        if (!$trip || (int) $trip['id'] !== (int) ($in['trip_id'] ?? 0)) {
            travel_json(['ok' => false, 'error' => 'This trip has already ended.', 'ended' => true], 409);
        }
        if (is_array($in['points'] ?? null)) {
            travel_add_points($conn, $trip, $in['points']);
        }
        $done = travel_finish($conn, $trip, $in['lat'] ?? null, $in['lng'] ?? null, $in['acc'] ?? null, $intOrNull($in['odometer'] ?? null), (string) ($in['note'] ?? ''));
        travel_json(['ok' => true, 'trip' => $view($done)]);

    case 'cancel':
        $trip = travel_active_trip($conn, $uid);
        if ($trip && (int) $trip['id'] === (int) ($in['trip_id'] ?? 0)) {
            $tid = (int) $trip['id'];
            $now = date('Y-m-d H:i:s');
            $st = $conn->prepare("UPDATE travel_trips SET status = 'cancelled', ended_at = ?, amount = 0 WHERE id = ? AND status = 'active'");
            $st->bind_param('si', $now, $tid);
            $st->execute();
            $st->close();
            write_audit_log($conn, 'travel.cancel', "trip={$tid}", 'travel_trip', (string) $tid);
        }
        travel_json(['ok' => true]);
}
travel_json(['ok' => false, 'error' => 'Unknown action'], 400);
