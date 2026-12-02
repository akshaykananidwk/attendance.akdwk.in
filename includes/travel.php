<?php
/**
 * Bike / travel allowance.
 *
 * Staff press Start (say or type where they are going), the phone sends GPS points while the trip page is open,
 * and End closes the trip. Kilometres are always calculated here on the server from the stored points
 * (never trusted from the phone). Completed trips × the staff member's ₹/km are added to that month's salary.
 */

const TRAVEL_MAX_ACCURACY_M = 80;    // ignore fixes worse than this (indoor / cell-tower guesses)
const TRAVEL_MAX_SPEED_KMH = 140;    // a jump faster than this between two fixes is a GPS glitch
const TRAVEL_AUTO_CLOSE_HOURS = 16;  // a trip left running (forgot End) is closed automatically
const TRAVEL_MAX_TRIP_KM = 1500;     // sanity cap per trip

function travel_ready(mysqli $conn): bool
{
    static $ok = null;

    return $ok ??= (function () use ($conn): bool {
        $r = @$conn->query("SHOW TABLES LIKE 'travel_trips'");

        return $r && $r->num_rows > 0 && db_column_exists($conn, 'users', 'travel_enabled');
    })();
}

/** Distance between two GPS points in metres. */
function travel_haversine_m(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $r = 6371000.0;
    $p1 = deg2rad($lat1);
    $p2 = deg2rad($lat2);
    $dp = $p2 - $p1;
    $dl = deg2rad($lng2 - $lng1);
    $a = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;

    return 2 * $r * asin(min(1.0, sqrt($a)));
}

/**
 * Kilometres travelled along a list of points [lat, lng, accuracy|null, unix_ts] (time-ordered).
 * Filters out inaccurate fixes, standing-still jitter and impossible jumps.
 */
function travel_points_km(array $pts): float
{
    $m = 0.0;
    $last = null;
    foreach ($pts as $p) {
        [$lat, $lng, $acc, $ts] = [(float) $p[0], (float) $p[1], $p[2] === null ? null : (float) $p[2], (int) $p[3]];
        if ($acc !== null && $acc > TRAVEL_MAX_ACCURACY_M) {
            continue;
        }
        if ($last === null) {
            $last = [$lat, $lng, $acc ?? 20.0, $ts];
            continue;
        }
        $d = travel_haversine_m($last[0], $last[1], $lat, $lng);
        // movement smaller than the GPS error is just jitter while standing
        if ($d < max(15.0, min(60.0, max($last[2], $acc ?? 20.0)))) {
            continue;
        }
        $dt = max(1, $ts - $last[3]);
        if (($d / $dt) * 3.6 > TRAVEL_MAX_SPEED_KMH) {
            continue; // glitch: keep the previous good point
        }
        $m += $d;
        $last = [$lat, $lng, $acc ?? 20.0, $ts];
    }

    return round(min($m / 1000, TRAVEL_MAX_TRIP_KM), 3);
}

function travel_user(mysqli $conn, int $userId): ?array
{
    $st = $conn->prepare('SELECT id, company_id, name, phone_number, travel_enabled, travel_rate_per_km FROM users WHERE id = ?');
    $st->bind_param('i', $userId);
    $st->execute();
    $u = $st->get_result()->fetch_assoc() ?: null;
    $st->close();

    return $u;
}

function travel_trip(mysqli $conn, int $tripId): ?array
{
    $st = $conn->prepare('SELECT * FROM travel_trips WHERE id = ?');
    $st->bind_param('i', $tripId);
    $st->execute();
    $t = $st->get_result()->fetch_assoc() ?: null;
    $st->close();

    return $t;
}

function travel_active_trip(mysqli $conn, int $userId): ?array
{
    $st = $conn->prepare("SELECT * FROM travel_trips WHERE user_id = ? AND status = 'active' ORDER BY id DESC LIMIT 1");
    $st->bind_param('i', $userId);
    $st->execute();
    $t = $st->get_result()->fetch_assoc() ?: null;
    $st->close();

    return $t;
}

function travel_valid_coord($lat, $lng): bool
{
    return is_numeric($lat) && is_numeric($lng) && abs((float) $lat) <= 90 && abs((float) $lng) <= 180
        && !((float) $lat == 0.0 && (float) $lng == 0.0);
}

/** Start a trip. Returns [trip|null, error]. */
function travel_start(mysqli $conn, int $userId, string $destination, $lat, $lng, $acc, ?int $odometer): array
{
    $u = travel_user($conn, $userId);
    if (!$u || (int) $u['travel_enabled'] !== 1) {
        return [null, 'Bike allowance is not turned on for you. Ask the admin.'];
    }
    $destination = trim(preg_replace('/\s+/u', ' ', $destination));
    if (mb_strlen($destination) < 2 || mb_strlen($destination) > 255) {
        return [null, 'Please say or type where you are going.'];
    }
    if (travel_active_trip($conn, $userId)) {
        return [null, 'A trip is already running. End it first.'];
    }
    if ($odometer !== null && ($odometer < 0 || $odometer > 9999999)) {
        $odometer = null;
    }
    $now = date('Y-m-d H:i:s');
    $today = date('Y-m-d');
    $rate = (float) $u['travel_rate_per_km'];
    $cid = (int) $u['company_id'];
    $okC = travel_valid_coord($lat, $lng);
    $la = $okC ? (float) $lat : null;
    $ln = $okC ? (float) $lng : null;
    $st = $conn->prepare("INSERT INTO travel_trips (company_id, user_id, trip_date, destination, status, started_at, start_lat, start_lng, odometer_start, rate_per_km)
        VALUES (?, ?, ?, ?, 'active', ?, ?, ?, ?, ?)");
    $st->bind_param('iisssddid', $cid, $userId, $today, $destination, $now, $la, $ln, $odometer, $rate);
    $st->execute();
    $id = (int) $conn->insert_id;
    $st->close();
    if ($okC) {
        travel_add_points($conn, travel_trip($conn, $id), [['lat' => $la, 'lng' => $ln, 'acc' => $acc, 't' => time()]]);
    }
    if (function_exists('write_audit_log')) {
        write_audit_log($conn, 'travel.start', "trip={$id} to=" . mb_substr($destination, 0, 80), 'travel_trip', (string) $id);
    }

    return [travel_trip($conn, $id), ''];
}

/**
 * Store GPS points for an active trip. Each point: ['lat','lng','acc','t' (unix seconds)].
 * Points outside the trip's time window or with bad coordinates are dropped.
 */
function travel_add_points(mysqli $conn, ?array $trip, array $points): int
{
    if (!$trip || $trip['status'] !== 'active') {
        return 0;
    }
    $from = strtotime($trip['started_at']) - 120;
    $to = time() + 120;
    $st = $conn->prepare('INSERT IGNORE INTO travel_points (trip_id, lat, lng, accuracy, recorded_at) VALUES (?, ?, ?, ?, ?)');
    $n = 0;
    $tid = (int) $trip['id'];
    foreach (array_slice($points, 0, 600) as $p) {
        if (!is_array($p) || !travel_valid_coord($p['lat'] ?? null, $p['lng'] ?? null)) {
            continue;
        }
        $t = (int) ($p['t'] ?? time());
        if ($t > 100000000000) {
            $t = intdiv($t, 1000); // milliseconds from JavaScript (Date.now / position.timestamp)
        }
        if ($t < $from || $t > $to) {
            continue;
        }
        $lat = round((float) $p['lat'], 7);
        $lng = round((float) $p['lng'], 7);
        $acc = isset($p['acc']) && is_numeric($p['acc']) ? (int) min(32000, max(0, round((float) $p['acc']))) : null;
        $at = date('Y-m-d H:i:s', $t);
        $st->bind_param('iddis', $tid, $lat, $lng, $acc, $at);
        if ($st->execute() && $st->affected_rows > 0) {
            $n++; // duplicates (same point sent twice) are ignored
        }
    }
    $st->close();
    if ($n > 0) {
        travel_recompute($conn, $tid);
    }

    return $n;
}

/** Recalculate GPS km from all stored points of a trip. */
function travel_recompute(mysqli $conn, int $tripId): float
{
    $st = $conn->prepare('SELECT lat, lng, accuracy, UNIX_TIMESTAMP(recorded_at) AS ts FROM travel_points WHERE trip_id = ? ORDER BY recorded_at, id');
    $st->bind_param('i', $tripId);
    $st->execute();
    $res = $st->get_result();
    $pts = [];
    while ($r = $res->fetch_row()) {
        $pts[] = $r;
    }
    $st->close();
    $km = travel_points_km($pts);
    $cnt = count($pts);
    $st = $conn->prepare('UPDATE travel_trips SET gps_km = ?, point_count = ? WHERE id = ?');
    $st->bind_param('dii', $km, $cnt, $tripId);
    $st->execute();
    $st->close();

    return $km;
}

/** End a trip: km from GPS, amount = km × the rate saved when the trip started. */
function travel_finish(mysqli $conn, array $trip, $lat = null, $lng = null, $acc = null, ?int $odometer = null, string $note = '', bool $auto = false): ?array
{
    if ($trip['status'] !== 'active') {
        return $trip;
    }
    $tid = (int) $trip['id'];
    if (!$auto && travel_valid_coord($lat, $lng)) {
        travel_add_points($conn, $trip, [['lat' => $lat, 'lng' => $lng, 'acc' => $acc, 't' => time()]]);
    }
    $km = travel_recompute($conn, $tid);
    $last = $conn->query("SELECT lat, lng, recorded_at FROM travel_points WHERE trip_id = {$tid} ORDER BY recorded_at DESC, id DESC LIMIT 1")->fetch_assoc();
    $endedAt = $auto ? ($last['recorded_at'] ?? $trip['started_at']) : date('Y-m-d H:i:s');
    $finalKm = round($km, 2);
    $amount = round($finalKm * (float) $trip['rate_per_km'], 2);
    if ($odometer !== null && ($odometer < 0 || $odometer > 9999999)) {
        $odometer = null;
    }
    $note = mb_substr(trim($note), 0, 255);
    $note = $auto ? 'Auto-ended: End was not pressed within ' . TRAVEL_AUTO_CLOSE_HOURS . ' hours' : $note;
    $elat = $last['lat'] ?? null;
    $elng = $last['lng'] ?? null;
    $a = $auto ? 1 : 0;
    $st = $conn->prepare("UPDATE travel_trips SET status = 'completed', ended_at = ?, end_lat = ?, end_lng = ?, odometer_end = ?, final_km = ?, amount = ?, end_note = ?, auto_closed = ?
        WHERE id = ? AND status = 'active'");
    $st->bind_param('sddiddsii', $endedAt, $elat, $elng, $odometer, $finalKm, $amount, $note, $a, $tid);
    $st->execute();
    $st->close();
    if (function_exists('write_audit_log')) {
        write_audit_log($conn, $auto ? 'travel.auto_end' : 'travel.end', "trip={$tid} km={$finalKm} amount={$amount}", 'travel_trip', (string) $tid);
    }
    if (function_exists('payroll_reset_cache')) {
        payroll_reset_cache();
    }

    return travel_trip($conn, $tid);
}

/** Close trips that were left running (staff forgot to press End). */
function travel_autoclose(mysqli $conn, ?int $companyId = null): int
{
    if (!travel_ready($conn)) {
        return 0;
    }
    $cut = date('Y-m-d H:i:s', time() - TRAVEL_AUTO_CLOSE_HOURS * 3600);
    $sql = "SELECT * FROM travel_trips WHERE status = 'active' AND started_at < ?" . ($companyId ? ' AND company_id = ' . (int) $companyId : '');
    $st = $conn->prepare($sql);
    $st->bind_param('s', $cut);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    foreach ($rows as $t) {
        travel_finish($conn, $t, null, null, null, null, '', true);
    }

    return count($rows);
}

/** Admin: change km (amount follows) and/or reject / restore a trip. */
function travel_admin_update(mysqli $conn, array $trip, string $action, ?float $km, string $note, int $adminId): string
{
    $tid = (int) $trip['id'];
    $note = mb_substr(trim($note), 0, 255);
    if ($action === 'reject') {
        $st = $conn->prepare("UPDATE travel_trips SET status = 'rejected', amount = 0, admin_note = ?, adjusted_by = ? WHERE id = ? AND status IN ('completed','active')");
        $st->bind_param('sii', $note, $adminId, $tid);
    } elseif ($action === 'save') {
        if ($km === null || $km < 0 || $km > TRAVEL_MAX_TRIP_KM) {
            return 'Kilometres must be between 0 and ' . TRAVEL_MAX_TRIP_KM . '.';
        }
        if ($trip['status'] === 'active') {
            return 'This trip is still running. End it first.';
        }
        $km = round($km, 2);
        $amount = round($km * (float) $trip['rate_per_km'], 2);
        $st = $conn->prepare("UPDATE travel_trips SET status = 'completed', final_km = ?, amount = ?, admin_note = ?, adjusted_by = ? WHERE id = ?");
        $st->bind_param('ddsii', $km, $amount, $note, $adminId, $tid);
    } else {
        return 'Unknown action.';
    }
    $st->execute();
    $st->close();
    if (function_exists('write_audit_log')) {
        write_audit_log($conn, 'travel.admin_' . $action, "trip={$tid} km=" . ($km ?? '-') . ' note=' . mb_substr($note, 0, 60), 'travel_trip', (string) $tid);
    }
    if (function_exists('payroll_reset_cache')) {
        payroll_reset_cache();
    }

    return '';
}

/** Completed trips of one staff member in a month: ['trips','km','amount']. Used by the salary engine. */
function travel_month_totals(mysqli $conn, int $userId, int $year, int $month): array
{
    $out = ['trips' => 0, 'km' => 0.0, 'amount' => 0.0];
    if (!travel_ready($conn)) {
        return $out;
    }
    $from = sprintf('%04d-%02d-01', $year, $month);
    $to = date('Y-m-t', strtotime($from));
    $st = $conn->prepare("SELECT COUNT(*), COALESCE(SUM(final_km),0), COALESCE(SUM(amount),0) FROM travel_trips WHERE user_id = ? AND status = 'completed' AND trip_date BETWEEN ? AND ?");
    $st->bind_param('iss', $userId, $from, $to);
    $st->execute();
    [$n, $km, $amt] = $st->get_result()->fetch_row();
    $st->close();

    return ['trips' => (int) $n, 'km' => round((float) $km, 2), 'amount' => round((float) $amt, 2)];
}

/** Route of a trip for the map: [[lat,lng], ...] (accurate fixes only, thinned to at most ~1500 points). */
function travel_route(mysqli $conn, int $tripId): array
{
    $st = $conn->prepare('SELECT lat, lng, accuracy FROM travel_points WHERE trip_id = ? ORDER BY recorded_at, id');
    $st->bind_param('i', $tripId);
    $st->execute();
    $res = $st->get_result();
    $pts = [];
    while ($r = $res->fetch_row()) {
        if ($r[2] === null || (int) $r[2] <= TRAVEL_MAX_ACCURACY_M) {
            $pts[] = [(float) $r[0], (float) $r[1]];
        }
    }
    $st->close();
    $step = (int) ceil(count($pts) / 1500);
    if ($step > 1) {
        $last = end($pts);
        $pts = array_values(array_filter($pts, static fn ($k) => $k % $step === 0, ARRAY_FILTER_USE_KEY));
        $pts[] = $last;
    }

    return $pts;
}

/**
 * Route with time for live map + replay: [[lat, lng, unix_ts, point_id], ...] (accurate fixes only).
 * $afterId > 0 returns only points newer than that id (live polling).
 */
function travel_route_points(mysqli $conn, int $tripId, int $afterId = 0): array
{
    $st = $conn->prepare('SELECT lat, lng, accuracy, UNIX_TIMESTAMP(recorded_at), id FROM travel_points WHERE trip_id = ? AND id > ? ORDER BY recorded_at, id');
    $st->bind_param('ii', $tripId, $afterId);
    $st->execute();
    $res = $st->get_result();
    $pts = [];
    while ($r = $res->fetch_row()) {
        if ($r[2] === null || (int) $r[2] <= TRAVEL_MAX_ACCURACY_M) {
            $pts[] = [(float) $r[0], (float) $r[1], (int) $r[3], (int) $r[4]];
        }
    }
    $st->close();
    $step = (int) ceil(count($pts) / 3000);
    if ($step > 1) { // very long trips: thin for the browser, keep the last point
        $last = end($pts);
        $pts = array_values(array_filter($pts, static fn ($k) => $k % $step === 0, ARRAY_FILTER_USE_KEY));
        $pts[] = $last;
    }

    return $pts;
}

function travel_duration_text(?string $from, ?string $to): string
{
    if (!$from) {
        return '—';
    }
    $s = max(0, strtotime($to ?: date('Y-m-d H:i:s')) - strtotime($from));

    return sprintf('%dh %02dm', intdiv($s, 3600), intdiv($s % 3600, 60));
}

/** Google Maps link for a point (opens the location on the phone's map app). */
function travel_map_link($lat, $lng): string
{
    return 'https://www.google.com/maps?q=' . rawurlencode((string) $lat . ',' . (string) $lng);
}
