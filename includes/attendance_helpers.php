<?php

declare(strict_types=1);

/** Whether a column exists on a table (cached per request). */
function db_column_exists(mysqli $conn, string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $t = $conn->real_escape_string($table);
    $c = $conn->real_escape_string($column);
    $r = $conn->query("SHOW COLUMNS FROM `$t` LIKE '$c'");

    return $cache[$key] = ($r && $r->num_rows > 0);
}

/**
 * Office start time for "late" (HH:MM:SS). Default 09:30 until settings column exists.
 */
function attendance_office_start_time(mysqli $conn): string
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $cached = '09:30:00';
    if (db_column_exists($conn, 'settings', 'office_start_time')) {
        $r = $conn->query('SELECT office_start_time FROM settings LIMIT 1');
        if ($r && ($row = $r->fetch_assoc()) && !empty($row['office_start_time'])) {
            $t = trim((string) $row['office_start_time']);
            if (preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $t)) {
                $cached = strlen($t) === 5 ? $t . ':00' : $t;
            }
        }
    }

    return $cached;
}

/**
 * Today's attendance breakdown for admin dashboard (per staff user, company-scoped).
 *
 * @return array{
 *   total_staff:int,present:int,on_leave:int,half_day:int,late:int,absent:int
 * }
 */
function get_today_attendance_stats(mysqli $conn, int $company_id, ?string $today = null): array
{
    $d = attendance_today_details($conn, $company_id, $today);
    $c = ['present' => 0, 'late' => 0, 'half_day' => 0, 'on_leave' => 0, 'weekly_off' => 0, 'not_yet' => 0, 'absent' => 0];
    foreach ($d as $r) {
        $c[$r['status']]++;
    }

    return [
        'total_staff' => count($d),
        'present' => $c['present'] + $c['late'],   // late staff are present too
        'on_leave' => $c['on_leave'],
        'half_day' => $c['half_day'],
        'late' => $c['late'],
        'absent' => $c['absent'],
        'weekly_off' => $c['weekly_off'],
        'not_yet' => $c['not_yet'],
        'details' => $d,
    ];
}

/** Resolve company_id / branch_id for attendance row from user id. */
function attendance_user_tenant(mysqli $conn, int $userId): array
{
    $stmt = $conn->prepare('SELECT company_id, branch_id FROM users WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $u = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return [
        'company_id' => (int) ($u['company_id'] ?? 0),
        'branch_id' => (int) ($u['branch_id'] ?? 0),
    ];
}

/**
 * Staff must complete all assigned non-completed tasks before punch-out counts.
 */
function staff_has_incomplete_tasks(mysqli $conn, int $userId, int $companyId): bool
{
    $stmt = $conn->prepare(
        "SELECT COUNT(*) AS c FROM tasks t
         INNER JOIN task_assignments ta ON ta.task_id = t.id
         WHERE ta.user_id = ? AND t.company_id = ? AND t.status != 'Completed'"
    );
    $stmt->bind_param('ii', $userId, $companyId);
    $stmt->execute();
    $c = (int) ($stmt->get_result()->fetch_assoc()['c'] ?? 0);
    $stmt->close();

    return $c > 0;
}

/**
 * Mark today's attendance invalid when punching out with open tasks (Rule 7).
 */
function attendance_mark_invalid_if_open_tasks(mysqli $conn, int $userId, string $today): void
{
    $tenant = attendance_user_tenant($conn, $userId);
    if ($tenant['company_id'] <= 0 || !staff_has_incomplete_tasks($conn, $userId, $tenant['company_id'])) {
        return;
    }
    $stmt = $conn->prepare(
        "UPDATE attendance_logs SET leave_reason = CONCAT(COALESCE(leave_reason, ''), ' [Invalid: incomplete tasks]')
         WHERE user_id = ? AND log_date = ? LIMIT 1"
    );
    $stmt->bind_param('is', $userId, $today);
    $stmt->execute();
    $stmt->close();
}

/**
 * Today's attendance per staff member with the reason for its status.
 * Late = punch-in later than the staff member's own shift start (or office start)
 *        + the branch "late threshold" grace minutes. Auto-attendance staff are never late.
 * Status: present | late | half_day | on_leave | weekly_off | not_yet (shift not started yet) | absent
 * @return array<int, array<string,mixed>>
 */
function attendance_today_details(mysqli $conn, int $companyId, ?string $date = null): array
{
    $date = $date ?? date('Y-m-d');
    $officeStart = attendance_office_start_time($conn);
    $sql = "SELECT u.*, b.name AS branch_name, COALESCE(b.late_threshold_mins, 0) AS late_grace,
                   a.id AS att_id, a.punch_in, a.punch_out, a.is_leave, a.leave_reason
            FROM users u
            LEFT JOIN branches b ON b.id = u.branch_id
            LEFT JOIN attendance_logs a ON a.user_id = u.id AND a.log_date = ?
            WHERE u.role = 'staff' AND u.company_id = ?" . staff_sql_active_filter('u') . '
            ORDER BY u.name';
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('si', $date, $companyId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $isToday = $date === date('Y-m-d');
    $out = [];
    foreach ($rows as $r) {
        $shift = substr((string) (($r['shift_start_time'] ?? '') ?: $officeStart), 0, 8);
        $grace = max(0, (int) $r['late_grace']);
        $lateAfter = strtotime("$date $shift") + $grace * 60;
        $status = 'absent';
        $lateMins = 0;
        if ($r['att_id'] && (float) ($r['is_leave'] ?? 0) >= 1) {
            $status = str_starts_with((string) $r['leave_reason'], '[Half Day]') ? 'half_day' : 'on_leave';
        } elseif (!empty($r['punch_in'])) {
            $status = 'present';
            $in = strtotime("$date " . $r['punch_in']);
            if (($r['attendance_mode'] ?? 'self') !== 'auto' && $in > $lateAfter) {
                $status = 'late';
                $lateMins = (int) round(($in - strtotime("$date $shift")) / 60);
            }
        } elseif (function_exists('payroll_is_weekly_off') && payroll_is_weekly_off($r, $date)) {
            $status = 'weekly_off';
        } elseif ($isToday && time() <= $lateAfter) {
            $status = 'not_yet';
        }
        $out[] = [
            'id' => (int) $r['id'], 'name' => (string) $r['name'], 'phone' => (string) $r['phone_number'],
            'branch' => (string) ($r['branch_name'] ?? ''), 'shift' => $shift, 'grace' => $grace,
            'punch_in' => $r['punch_in'], 'punch_out' => $r['punch_out'], 'status' => $status, 'late_mins' => $lateMins,
            'mode' => (string) ($r['attendance_mode'] ?? 'self'), 'leave_reason' => (string) ($r['leave_reason'] ?? ''),
        ];
    }

    return $out;
}


/** Branch late grace (minutes) for a user, cached per request. */
function attendance_user_grace(mysqli $conn, array $u): int
{
    static $cache = [];
    $bid = (int) ($u['branch_id'] ?? 0);
    if (!isset($cache[$bid])) {
        $r = $conn->query('SELECT late_threshold_mins FROM branches WHERE id = ' . $bid);
        $cache[$bid] = $r && ($row = $r->fetch_row()) ? max(0, (int) $row[0]) : 0;
    }

    return $cache[$bid];
}

/**
 * Minutes late for one day (0 = on time). Same rule as the admin dashboard:
 * later than own shift start (or office start) + branch grace; auto-attendance staff are never late.
 * Returned minutes are counted from the shift start (what the staff member sees on the clock).
 */
function attendance_late_minutes(mysqli $conn, array $u, string $date, ?string $punchIn): int
{
    if (empty($punchIn) || ($u['attendance_mode'] ?? 'self') === 'auto') {
        return 0;
    }
    $shift = substr((string) (($u['shift_start_time'] ?? '') ?: attendance_office_start_time($conn)), 0, 8);
    $start = strtotime("$date $shift");
    $in = strtotime("$date $punchIn");
    if ($in <= $start + attendance_user_grace($conn, $u) * 60) {
        return 0;
    }

    return (int) round(($in - $start) / 60);
}
