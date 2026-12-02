<?php
/** Live data for the admin bike map: new GPS points of one trip, or the latest position of everyone on the road. */
session_start();
require_once '../db.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['admin', 'manager', 'hr'], true)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'login']);
    exit;
}
if (!travel_ready($conn)) {
    echo json_encode(['ok' => false, 'error' => 'not ready']);
    exit;
}
$cid = (int) get_company_id();
$out = ['ok' => true, 'now' => time()];

if (($_GET['action'] ?? '') === 'trip') {
    $t = travel_trip($conn, (int) ($_GET['id'] ?? 0));
    if (!$t || (int) $t['company_id'] !== $cid) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'not found']);
        exit;
    }
    $out += [
        'status' => $t['status'],
        'km' => round((float) ($t['status'] === 'active' ? $t['gps_km'] : $t['final_km']), 2),
        'amount' => $t['status'] === 'active' ? round((float) $t['gps_km'] * (float) $t['rate_per_km'], 2) : (float) $t['amount'],
        'points' => travel_route_points($conn, (int) $t['id'], max(0, (int) ($_GET['after'] ?? 0))),
        'point_count' => (int) $t['point_count'],
    ];
} else { // everyone on the road
    $st = $conn->prepare("SELECT t.id, t.destination, t.gps_km, t.rate_per_km, t.started_at, u.name,
            (SELECT CONCAT(p.lat, ',', p.lng, ',', UNIX_TIMESTAMP(p.recorded_at)) FROM travel_points p WHERE p.trip_id = t.id ORDER BY p.recorded_at DESC, p.id DESC LIMIT 1) AS lp
        FROM travel_trips t JOIN users u ON u.id = t.user_id WHERE t.company_id = ? AND t.status = 'active' ORDER BY t.started_at");
    $st->bind_param('i', $cid);
    $st->execute();
    $out['trips'] = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $lp = $r['lp'] ? explode(',', $r['lp']) : null;
        $out['trips'][] = ['id' => (int) $r['id'], 'name' => $r['name'], 'to' => $r['destination'], 'km' => round((float) $r['gps_km'], 2),
            'lat' => $lp ? (float) $lp[0] : null, 'lng' => $lp ? (float) $lp[1] : null, 'ts' => $lp ? (int) $lp[2] : null];
    }
    $st->close();
}
echo json_encode($out, JSON_UNESCAPED_UNICODE);
