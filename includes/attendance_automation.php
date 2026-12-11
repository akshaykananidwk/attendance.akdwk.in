<?php

declare(strict_types=1);

/**
 * Automatic attendance / absence / penalty workflows (no manual admin step).
 */

const ATTENDANCE_NOON_DEADLINE = '12:00:00';
const ATTENDANCE_AUTO_ABSENCE_PENALTY_DAYS = 2.0;

function attendance_automation_ensure_tables(mysqli $conn): void
{
    $conn->query(
        'CREATE TABLE IF NOT EXISTS automation_runs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            run_key VARCHAR(64) NOT NULL,
            run_date DATE NOT NULL,
            company_id INT NOT NULL DEFAULT 0,
            executed_at DATETIME NOT NULL,
            details TEXT NULL,
            UNIQUE KEY uq_run (run_key, run_date, company_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    
    if (!db_column_exists($conn, 'users', 'shift_start_time')) {
        @$conn->query("ALTER TABLE `users` ADD `shift_start_time` TIME NOT NULL DEFAULT '09:30:00'");
    }
    if (salary_table_exists($conn, 'leave_requests') && !db_column_exists($conn, 'leave_requests', 'status')) {
        @$conn->query("ALTER TABLE `leave_requests` ADD `status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending'");
    }
}

function attendance_automation_already_ran(mysqli $conn, string $runKey, string $date, int $companyId): bool
{
    attendance_automation_ensure_tables($conn);
    $stmt = $conn->prepare(
        'SELECT id FROM automation_runs WHERE run_key = ? AND run_date = ? AND company_id = ? LIMIT 1'
    );
    $stmt->bind_param('ssi', $runKey, $date, $companyId);
    $stmt->execute();
    $ok = $stmt->get_result()->num_rows > 0;
    $stmt->close();

    return $ok;
}

function attendance_automation_mark_ran(mysqli $conn, string $runKey, string $date, int $companyId, string $details = ''): void
{
    attendance_automation_ensure_tables($conn);
    $now = date('Y-m-d H:i:s');
    $stmt = $conn->prepare(
        'INSERT INTO automation_runs (run_key, run_date, company_id, executed_at, details) VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE executed_at = VALUES(executed_at), details = VALUES(details)'
    );
    $stmt->bind_param('ssiss', $runKey, $date, $companyId, $now, $details);
    $stmt->execute();
    $stmt->close();
}

/** Staff on approved leave for date. */
function attendance_staff_on_leave(mysqli $conn, int $userId, string $date): bool
{
    $stmt = $conn->prepare(
        'SELECT id FROM attendance_logs WHERE user_id = ? AND log_date = ? AND COALESCE(is_leave, 0) >= 1 LIMIT 1'
    );
    $stmt->bind_param('is', $userId, $date);
    $stmt->execute();
    $yes = $stmt->get_result()->num_rows > 0;
    $stmt->close();

    return $yes;
}

/** Punched in before noon deadline. */
function attendance_staff_has_punch(mysqli $conn, int $userId, string $date): bool
{
    $st = $conn->prepare("SELECT id FROM attendance_logs WHERE user_id = ? AND log_date = ? AND punch_in IS NOT NULL AND punch_in <> '' LIMIT 1");
    $st->bind_param('is', $userId, $date);
    $st->execute();
    $has = (bool) $st->get_result()->fetch_row();
    $st->close();

    return $has;
}

function attendance_staff_punched_before_noon(mysqli $conn, int $userId, string $date): bool
{
    $stmt = $conn->prepare(
        'SELECT punch_in FROM attendance_logs WHERE user_id = ? AND log_date = ? AND punch_in IS NOT NULL AND punch_in != \'\' LIMIT 1'
    );
    $stmt->bind_param('is', $userId, $date);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row || empty($row['punch_in'])) {
        return false;
    }
    $punch = (string) $row['punch_in'];
    if (strlen($punch) === 5) {
        $punch .= ':00';
    }

    return $punch < ATTENDANCE_NOON_DEADLINE;
}

function attendance_apply_auto_absence_penalty(
    mysqli $conn,
    int $userId,
    int $companyId,
    int $branchId,
    string $date,
    string $reason
): void {
    $deduct = (float) payroll_settings($conn)['penalty_absent_days'];
    $reasonFull = '[Auto absence] ' . $reason;

    $stmt = $conn->prepare('SELECT id FROM attendance_logs WHERE user_id = ? AND log_date = ? LIMIT 1');
    $stmt->bind_param('is', $userId, $date);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($existing) {
        $logId = (int) $existing['id'];
        if (db_column_exists($conn, 'attendance_logs', 'policy_violation')) {
            $stmt = $conn->prepare(
                "UPDATE attendance_logs SET leave_reason = ?, policy_violation = 1
                 WHERE id = ? AND (punch_in IS NULL OR punch_in = '')"
            );
            $stmt->bind_param('si', $reasonFull, $logId);
        } else {
            $stmt = $conn->prepare(
                "UPDATE attendance_logs SET leave_reason = ? WHERE id = ? AND (punch_in IS NULL OR punch_in = '')"
            );
            $stmt->bind_param('si', $reasonFull, $logId);
        }
        $stmt->execute();
        $stmt->close();
    } else {
        $stmt = $conn->prepare(
            'INSERT INTO attendance_logs (user_id, company_id, branch_id, log_date, is_leave, leave_reason)
             VALUES (?, ?, ?, ?, 0, ?)'
        );
        $stmt->bind_param('iiiss', $userId, $companyId, $branchId, $date, $reasonFull);
        $stmt->execute();
        $stmt->close();
    }

    if (function_exists('salary_table_exists') && salary_table_exists($conn, 'staff_penalties')) {
        $del = $conn->prepare("DELETE FROM staff_penalties WHERE user_id = ? AND penalty_date = ? AND penalty_type = 'late_punch' AND created_by = 0");
        $del->bind_param('is', $userId, $date);
        $del->execute();
        $del->close();
        $chk = $conn->prepare(
            'SELECT id FROM staff_penalties WHERE user_id = ? AND penalty_date = ? AND penalty_type = ? LIMIT 1'
        );
        $ptype = 'auto_absence_noon';
        $chk->bind_param('iss', $userId, $date, $ptype);
        $chk->execute();
        if ($chk->get_result()->num_rows === 0) {
            $chk->close();
            $stmt = $conn->prepare(
                'INSERT INTO staff_penalties (user_id, company_id, penalty_date, penalty_type, deduction_days, reason, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, 0)'
            );
            $stmt->bind_param('iissds', $userId, $companyId, $date, $ptype, $deduct, $reasonFull);
            $stmt->execute();
            $stmt->close();
            $au = payroll_user($conn, $userId);
            if ($au && !empty($au['phone_number']) && $date === date('Y-m-d') && function_exists('sendWhatsAppDirectMessage')) {
                sendWhatsAppDirectMessage((string) $au['phone_number'], "❌ *Absent today*\n\nHello {$au['name']},\nઆજે તમારું પંચ ઇન થયું નથી, એટલે *" . rtrim(rtrim(number_format($deduct, 2), '0'), '.') . " દિવસ* ની ગેરહાજરી પેનલ્ટી લાગી છે.\n"
                    . 'આવી જાઓ તો પંચ ઇન કરો — તો તે અડધા દિવસમાં બદલાઈ જશે.' . '\n\n📄 મેડિકલ કે બીજું કારણ હોય તો *આજે રાત 11:59 PM સુધી* app માં (Penalties → Claim) સર્ટિફિકેટ / કારણ મોકલો. તે પછી claim નહીં થાય.');
            }
        } else {
            $chk->close();
        }
    }
}

/**
 * After 12:00 PM: staff with no leave and no punch before noon → auto absence + 2-day deduction.
 *
 * @return array{processed:int,penalized:int}
 */
function attendance_process_noon_absence(mysqli $conn, string $date, ?int $companyId = null): array
{
    date_default_timezone_set('Asia/Kolkata');
    $runKey = 'noon_absence';

    if ($date === date('Y-m-d') && date('H:i:s') < ATTENDANCE_NOON_DEADLINE) {
        return ['processed' => 0, 'penalized' => 0];
    }

    $companies = [];
    if ($companyId !== null && $companyId > 0) {
        $companies = [$companyId];
    } else {
        $r = $conn->query(
            "SELECT DISTINCT company_id FROM users WHERE role = 'staff' AND company_id IS NOT NULL" . staff_sql_active_filter('')
        );
        while ($row = $r->fetch_assoc()) {
            $cid = (int) $row['company_id'];
            if ($cid > 0) {
                $companies[] = $cid;
            }
        }
    }

    $totalPenalized = 0;
    $totalProcessed = 0;

    foreach ($companies as $cid) {
        // runs on every check (each person has their own absence time; everything below is idempotent)

        $activeFilter = staff_sql_active_filter('');
        $stmt = $conn->prepare(
            "SELECT * FROM users WHERE role = 'staff' AND company_id = ?{$activeFilter}"
        );
        $stmt->bind_param('i', $cid);
        $stmt->execute();
        $res = $stmt->get_result();
        $penalized = 0;
        $processed = 0;

        while ($u = $res->fetch_assoc()) {
            ++$processed;
            $uid = (int) $u['id'];
            $bid = (int) ($u['branch_id'] ?? 0);

            if (!attendance_penalty_applies($u, $date)) {
                continue;
            }
            if (attendance_staff_on_leave($conn, $uid, $date)) {
                continue;
            }
            if (function_exists('attendance_penalty_exempt') && attendance_penalty_exempt($conn, $uid, $date)) {
                continue; // claim approved for this day
            }
            if (attendance_staff_has_punch($conn, $uid, $date)) {
                attendance_apply_late_after_punch($conn, $uid, $date); // came (maybe late) → never "absent"
                continue;
            }
            if ($date === date('Y-m-d') && time() < attendance_absence_ts($conn, $u, $date)) {
                continue; // afternoon shift: not yet time to call it a full-day absence
            }
            $chkA = $conn->prepare("SELECT id FROM staff_penalties WHERE user_id = ? AND penalty_date = ? AND penalty_type = 'auto_absence_noon'");
            $chkA->bind_param('is', $uid, $date);
            $chkA->execute();
            $already = (bool) $chkA->get_result()->fetch_row();
            $chkA->close();
            if ($already) {
                continue;
            }

            attendance_apply_auto_absence_penalty(
                $conn,
                $uid,
                $cid,
                $bid,
                $date,
                'No approved leave and no punch-in by ' . date('h:i A', attendance_absence_ts($conn, $u, $date)) . ' (full-day absence)'
            );
            ++$penalized;
        }
        $stmt->close();

        attendance_automation_mark_ran(
            $conn,
            $runKey,
            $date,
            $cid,
            "processed={$processed} penalized={$penalized}"
        );
        $totalProcessed += $processed;
        $totalPenalized += $penalized;
    }

    return ['processed' => $totalProcessed, 'penalized' => $totalPenalized];
}

/** When this person is marked absent if still not punched in: 12:00 PM, or later for afternoon shifts. */
function attendance_absence_ts(mysqli $conn, array $u, string $date): int
{
    $noon = strtotime($date . ' ' . ATTENDANCE_NOON_DEADLINE);
    $shift = attendance_shift_ts($u, $date);
    $grace = (int) payroll_settings($conn)['late_grace_minutes'];

    return $shift ? max($noon, $shift + ($grace + 60) * 60) : $noon;
}

/**
 * Call after a punch-in (and from the 5-minute check). Rules for "Self punch" staff:
 *  - punched in later than shift start + grace → late penalty (half day by default);
 *  - had the automatic "absent" penalty (2 days) but did come → absence removed, late penalty instead.
 * Never touches penalties the admin added by hand.
 */
function attendance_apply_late_after_punch(mysqli $conn, int $userId, string $date, bool $notify = true): void
{
    $u = payroll_user($conn, $userId);
    if (!$u || !attendance_penalty_applies($u, $date) || attendance_staff_on_leave($conn, $userId, $date)) {
        return;
    }
    if (function_exists('attendance_penalty_exempt') && attendance_penalty_exempt($conn, $userId, $date)) {
        return; // admin approved a claim for this day
    }
    $st = $conn->prepare("SELECT id, punch_in, leave_reason FROM attendance_logs WHERE user_id = ? AND log_date = ? AND punch_in IS NOT NULL AND punch_in <> '' ORDER BY id LIMIT 1");
    $st->bind_param('is', $userId, $date);
    $st->execute();
    $log = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$log) {
        return;
    }
    $cid = (int) $u['company_id'];
    $phone = (string) ($u['phone_number'] ?? '');
    $punch = date('h:i A', strtotime($date . ' ' . $log['punch_in']));

    // came after all → the automatic absence (2 days) no longer fits
    $st = $conn->prepare("DELETE FROM staff_penalties WHERE user_id = ? AND penalty_date = ? AND penalty_type = 'auto_absence_noon' AND created_by = 0");
    $st->bind_param('is', $userId, $date);
    $st->execute();
    $hadAbsence = $st->affected_rows > 0;
    $st->close();
    if (str_starts_with((string) $log['leave_reason'], '[Auto absence]')) {
        $lid = (int) $log['id'];
        $conn->query("UPDATE attendance_logs SET leave_reason = NULL" . (db_column_exists($conn, 'attendance_logs', 'policy_violation') ? ', policy_violation = 0' : '') . " WHERE id = {$lid}");
    }

    $shift = attendance_shift_ts($u, $date);
    $pset = payroll_settings($conn);
    $pdays = (float) $pset['penalty_late_days'];
    $limit = $shift ? $shift + (int) $pset['late_grace_minutes'] * 60 : null;
    $isLate = $limit !== null && strtotime($date . ' ' . $log['punch_in']) > $limit;
    if ($isLate && $pdays > 0) {
        $st = $conn->prepare("SELECT id FROM staff_penalties WHERE user_id = ? AND penalty_date = ? AND penalty_type = 'late_punch'");
        $st->bind_param('is', $userId, $date);
        $st->execute();
        $has = (bool) $st->get_result()->fetch_row();
        $st->close();
        if (!$has) {
            $ptype = 'late_punch';
            $reason = 'Late Punch - punched in at ' . $punch . ', more than ' . (int) $pset['late_grace_minutes'] . ' min after shift time (' . date('h:i A', $shift) . ')';
            $st = $conn->prepare('INSERT INTO staff_penalties (user_id, company_id, penalty_date, penalty_type, deduction_days, reason, created_by) VALUES (?, ?, ?, ?, ?, ?, 0)');
            $st->bind_param('iissds', $userId, $cid, $date, $ptype, $pdays, $reason);
            $st->execute();
            $st->close();
            if ($notify && $phone !== '') {
                sendWhatsAppDirectMessage($phone, "⚠️ *Penalty Notice* ⚠️\n\nHello {$u['name']},\n"
                    . ($hadAbsence ? "તમે આજે {$punch} એ પંચ ઇન કર્યું, એટલે 2 દિવસની ગેરહાજરીની પેનલ્ટી રદ કરી છે.\n" : '')
                    . 'તમારા સમય (' . date('h:i A', $shift) . ') ના ' . (int) $pset['late_grace_minutes'] . " મિનિટ પછી પંચ ઇન થયું છે, એટલે *Half Day* ની પેનલ્ટી લાગી છે.\n\nજો કોઈ કારણ હોય તો એડમિનનો સંપર્ક કરો.\n\n📄 મેડિકલ કે બીજું કારણ હોય તો *આજે રાત 11:59 PM સુધી* app માં (Penalties → Claim) સર્ટિફિકેટ / કારણ મોકલો. તે પછી claim નહીં થાય.");
            }
        }
    } elseif ($hadAbsence && $notify && $phone !== '') {
        sendWhatsAppDirectMessage($phone, "✅ Hello {$u['name']}, તમે આજે {$punch} એ પંચ ઇન કર્યું, એટલે ગેરહાજરીની પેનલ્ટી રદ કરી છે.");
    }
    if ($hadAbsence) {
        write_audit_log($conn, 'penalty.absence_to_late', "user={$userId} date={$date} punch={$log['punch_in']} late=" . ($isLate ? 1 : 0), 'user', (string) $userId);
    }
}

function attendance_process_late_penalty(mysqli $conn, string $date, ?int $companyId = null): void
{
    if (!employee_lifecycle_ready($conn)) return;
    // For a past day every shift + grace has already passed; only "today" depends on the clock.
    $now = $date < date('Y-m-d') ? '23:59:59' : date('H:i:s');
    
    $cid_filter = $companyId ? " AND company_id = " . (int)$companyId : "";
    $grace = sprintf('%02d:%02d:00', intdiv((int) payroll_settings($conn)['late_grace_minutes'], 60), (int) payroll_settings($conn)['late_grace_minutes'] % 60);
    $stmt = $conn->prepare("SELECT * FROM users WHERE role='staff' AND account_status='active' AND ADDTIME(shift_start_time, '$grace') <= ? $cid_filter");
    if (!$stmt) return;
    
    $stmt->bind_param("s", $now);
    $stmt->execute();
    $res = $stmt->get_result();
    $users = [];
    while ($row = $res->fetch_assoc()) $users[] = $row;
    $stmt->close();

    foreach ($users as $u) {
        $uid = (int) $u['id'];
        $cid = (int) $u['company_id'];
        
        if (!attendance_penalty_applies($u, $date)) continue;
        if (attendance_staff_on_leave($conn, $uid, $date)) continue;
        if (function_exists('attendance_penalty_exempt') && attendance_penalty_exempt($conn, $uid, $date)) continue;
        
        $stmt_chk = $conn->prepare("SELECT punch_in, is_leave FROM attendance_logs WHERE user_id=? AND log_date=? ORDER BY id LIMIT 1");
        $stmt_chk->bind_param("is", $uid, $date);
        $stmt_chk->execute();
        $logRow = $stmt_chk->get_result()->fetch_assoc();
        $stmt_chk->close();
        if ($logRow && (float) $logRow['is_leave'] >= 1) continue;
        if ($logRow && !empty($logRow['punch_in'])) {
            attendance_apply_late_after_punch($conn, $uid, $date); // punched late (or came after being marked absent)
            continue;
        }
        $stmt_abs = $conn->prepare("SELECT id FROM staff_penalties WHERE user_id=? AND penalty_date=? AND penalty_type='auto_absence_noon'");
        $stmt_abs->bind_param("is", $uid, $date);
        $stmt_abs->execute();
        $absent = (bool) $stmt_abs->get_result()->fetch_row();
        $stmt_abs->close();
        if ($absent) continue; // already marked absent (2 days) — no extra half day
        
        $stmt_pchk = $conn->prepare("SELECT id FROM staff_penalties WHERE user_id=? AND penalty_date=? AND penalty_type='late_punch'");
        $stmt_pchk->bind_param("is", $uid, $date);
        $stmt_pchk->execute();
        $penalized = $stmt_pchk->get_result()->num_rows > 0;
        $stmt_pchk->close();
        if ($penalized) continue;
        
        $ptype = 'late_punch';
        $preason = 'Late Punch - No arrival within ' . (int) payroll_settings($conn)['late_grace_minutes'] . ' min of shift time (' . date('h:i A', strtotime($u['shift_start_time'])) . ')';
        $pdays = (float) payroll_settings($conn)['penalty_late_days'];
        if ($pdays <= 0) continue;
        $stmt_ins = $conn->prepare("INSERT INTO staff_penalties (user_id, company_id, penalty_date, penalty_type, deduction_days, reason, created_by) VALUES (?, ?, ?, ?, ?, ?, 0)");
        $stmt_ins->bind_param("iissds", $uid, $cid, $date, $ptype, $pdays, $preason);
        if ($stmt_ins->execute()) {
            if (!empty($u['phone_number'])) {
                $msg = "⚠️ *Penalty Notice* ⚠️\n\n"
                     . "Hello {$u['name']},\n"
                     . "તમે તમારા નિર્ધારિત સમય (" . date('h:i A', strtotime($u['shift_start_time'])) . ") ના " . (int) payroll_settings($conn)['late_grace_minutes'] . " મિનિટ પછી પણ પંચિંગ કર્યું નથી.\n"
                     . "તેથી તમને *Half Day* ની પેનલ્ટી લગાવવામાં આવી છે.\n\n"
                     . "જો કોઈ કારણ હોય તો એડમિનનો સંપર્ક કરો.\n\n📄 મેડિકલ કે બીજું કારણ હોય તો *આજે રાત 11:59 PM સુધી* app માં (Penalties → Claim) સર્ટિફિકેટ / કારણ મોકલો. તે પછી claim નહીં થાય.";
                sendWhatsAppDirectMessage($u['phone_number'], $msg);
            }
        }
        $stmt_ins->close();
    }
}

/**
 * Automatic absence / late penalties only for staff who punch themselves ("self" mode),
 * never on their weekly off day and never before their joining date.
 */
function attendance_penalty_applies(array $u, string $date): bool
{
    if (($u['attendance_mode'] ?? ATT_MODE_SELF) !== ATT_MODE_SELF) {
        return false;
    }
    if (!empty($u['join_date']) && $date < $u['join_date']) {
        return false;
    }

    return !payroll_is_weekly_off($u, $date);
}

/**
 * "Auto" attendance mode (fixed-salary staff): every working day is marked present automatically
 * (shift start → standard hours), except weekly off, approved leave or a day that already has a record.
 * Back-fills missed days (max 62 days) so it works even if nobody opened the site for a while.
 */
function attendance_auto_present(mysqli $conn, ?int $companyId = null): int
{
    if (!db_column_exists($conn, 'users', 'attendance_mode')) {
        return 0;
    }
    $sql = "SELECT * FROM users WHERE role = 'staff' AND attendance_mode = 'auto'" . staff_sql_active_filter('');
    if ($companyId) {
        $sql .= ' AND company_id = ' . (int) $companyId;
    }
    $res = $conn->query($sql);
    $hours = (float) payroll_settings($conn)['hourly_day_hours'];
    $added = 0;
    $now = date('H:i:s');
    while ($res && ($u = $res->fetch_assoc())) {
        $uid = (int) $u['id'];
        $shift = substr((string) ($u['shift_start_time'] ?: '09:30:00'), 0, 8);
        $from = max(
            date('Y-m-d', strtotime('-62 days')),
            (string) ($u['auto_attendance_from'] ?: date('Y-m-d')),
            (string) ($u['join_date'] ?: '2000-01-01')
        );
        $today = date('Y-m-d');
        $to = $now >= $shift ? $today : date('Y-m-d', strtotime('-1 day'));
        $endTime = !empty($u['shift_end_time']) ? substr((string) $u['shift_end_time'], 0, 8) : date('H:i:s', strtotime($shift) + (int) round($hours * 3600));
        $reason = '[Auto present]';
        for ($d = strtotime($from); $d <= strtotime($to); $d = strtotime('+1 day', $d)) {
            $ds = date('Y-m-d', $d);
            if (payroll_is_weekly_off($u, $ds)) {
                continue;
            }
            $chk = $conn->prepare('SELECT * FROM attendance_logs WHERE user_id = ? AND log_date = ? LIMIT 1');
            $chk->bind_param('is', $uid, $ds);
            $chk->execute();
            $existing = $chk->get_result()->fetch_assoc();
            $chk->close();
            $endTs = shift_end_ts(array_merge($u, ['shift_end_time' => $endTime]), $ds) ?? strtotime("$ds $endTime");
            $shiftOver = time() >= $endTs;
            if ($existing) {
                // close today's automatic day once the shift is over
                if ($shiftOver && empty($existing['punch_out']) && str_contains((string) $existing['leave_reason'], '[Auto present]')) {
                    $mins = attendance_minutes_with_out($existing, $endTime);
                    $up = $conn->prepare('UPDATE attendance_logs SET punch_out = ?, total_worked_minutes = ? WHERE id = ?');
                    $up->bind_param('sii', $endTime, $mins, $existing['id']);
                    $up->execute();
                    $up->close();
                }
                continue;
            }
            $cid = (int) $u['company_id'];
            $bid = (int) $u['branch_id'];
            $row = ['punch_in' => $shift, 'lunch_out' => null, 'lunch_in' => null];
            $out = $shiftOver ? $endTime : null;
            $mins = $shiftOver ? attendance_minutes_with_out($row, $endTime) : 0;
            $ins = $conn->prepare('INSERT INTO attendance_logs (user_id, company_id, branch_id, log_date, punch_in, punch_out, total_worked_minutes, is_leave, leave_reason) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?)');
            $ins->bind_param('iiisssis', $uid, $cid, $bid, $ds, $shift, $out, $mins, $reason);
            if ($ins->execute()) {
                $added++;
            }
            $ins->close();
        }
    }

    return $added;
}

function attendance_notices_ready(mysqli $conn): bool
{
    static $ok = null;

    return $ok ??= (function () use ($conn): bool {
        $r = @$conn->query("SHOW TABLES LIKE 'attendance_notices'");

        return $r && $r->num_rows > 0;
    })();
}

/** Shift start for a date as a timestamp (00:00 / empty shift = no time limit → null). */
function attendance_shift_ts(array $u, string $date): ?int
{
    $s = (string) ($u['shift_start_time'] ?? '');
    if ($s === '' || $s === '00:00:00') {
        return null;
    }

    return strtotime($date . ' ' . $s) ?: null;
}

/**
 * Everything the automatic check would do today for each active staff member — used by the admin panel
 * (and by the reminder job). state: punched | leave | skip | waiting | reminder_due | penalty_due | penalized
 */
function attendance_late_plan(mysqli $conn, ?int $companyId, string $date): array
{
    $cid = $companyId ? ' AND company_id = ' . (int) $companyId : '';
    $res = $conn->query("SELECT * FROM users WHERE role = 'staff' AND account_status = 'active'{$cid} ORDER BY shift_start_time, name");
    $penGrace = (int) payroll_settings($conn)['late_grace_minutes'];
    $penDays = (float) payroll_settings($conn)['penalty_late_days'];
    $now = time();
    $rows = [];
    while ($res && ($u = $res->fetch_assoc())) {
        $uid = (int) $u['id'];
        $shift = attendance_shift_ts($u, $date);
        $grace = attendance_user_grace($conn, $u);
        $r = ['user' => $u, 'shift' => $shift, 'reminder_at' => $shift ? $shift + $grace * 60 : null, 'penalty_at' => $shift ? $shift + $penGrace * 60 : null,
            'punch_in' => null, 'state' => 'waiting', 'why' => '', 'reminded' => null, 'penalized' => false];
        $a = $conn->query("SELECT punch_in, is_leave FROM attendance_logs WHERE user_id = {$uid} AND log_date = '" . $conn->real_escape_string($date) . "' ORDER BY id DESC LIMIT 1")->fetch_assoc();
        $r['penalized'] = (bool) $conn->query("SELECT id FROM staff_penalties WHERE user_id = {$uid} AND penalty_date = '" . $conn->real_escape_string($date) . "' AND penalty_type IN ('late_punch','auto_absence_noon') LIMIT 1")->fetch_row();
        if (attendance_notices_ready($conn)) {
            $n = $conn->query("SELECT sent_at FROM attendance_notices WHERE user_id = {$uid} AND notice_date = '" . $conn->real_escape_string($date) . "' AND notice_type = 'not_punched' LIMIT 1")->fetch_row();
            $r['reminded'] = $n[0] ?? null;
        }
        $mode = (string) ($u['attendance_mode'] ?? 'self');
        if ($a && (float) $a['is_leave'] >= 1) {
            [$r['state'], $r['why']] = ['leave', 'On leave'];
        } elseif ($a && !empty($a['punch_in'])) {
            [$r['state'], $r['why'], $r['punch_in']] = ['punched', 'Punched in', $a['punch_in']];
        } elseif ($mode !== 'self') {
            [$r['state'], $r['why']] = ['skip', $mode === 'auto' ? 'Auto attendance — never late' : 'Manual attendance — no auto penalty'];
        } elseif (!empty($u['join_date']) && $date < $u['join_date']) {
            [$r['state'], $r['why']] = ['skip', 'Joins on ' . date('d M', strtotime($u['join_date']))];
        } elseif (payroll_is_weekly_off($u, $date)) {
            [$r['state'], $r['why']] = ['skip', 'Weekly off today'];
        } elseif (attendance_staff_on_leave($conn, $uid, $date)) {
            [$r['state'], $r['why']] = ['leave', 'Approved leave'];
        } elseif (!$shift) {
            [$r['state'], $r['why']] = ['skip', 'No shift start time set'];
        } elseif ($r['penalized']) {
            [$r['state'], $r['why']] = ['penalized', 'Penalty applied'];
        } elseif ($penDays > 0 && $now >= $r['penalty_at']) {
            [$r['state'], $r['why']] = ['penalty_due', 'Not punched — penalty due'];
        } elseif ($now >= $r['reminder_at']) {
            [$r['state'], $r['why']] = ['reminder_due', 'Not punched in yet'];
        } else {
            [$r['state'], $r['why']] = ['waiting', 'Shift not started yet'];
        }
        $rows[] = $r;
    }

    return $rows;
}

/** WhatsApp "you have not punched in yet" once per day, after shift start + branch grace (no penalty yet). */
function attendance_send_late_reminders(mysqli $conn, string $date, ?int $companyId = null): int
{
    if (!attendance_notices_ready($conn) || $date !== date('Y-m-d')) {
        return 0;
    }
    $sent = 0;
    $penGrace = (int) payroll_settings($conn)['late_grace_minutes'];
    foreach (attendance_late_plan($conn, $companyId, $date) as $r) {
        if ($r['state'] !== 'reminder_due' || $r['reminded'] !== null) {
            continue;
        }
        $u = $r['user'];
        $uid = (int) $u['id'];
        $cid = (int) $u['company_id'];
        $now = date('Y-m-d H:i:s');
        $type = 'not_punched';
        $st = $conn->prepare('INSERT IGNORE INTO attendance_notices (user_id, company_id, notice_date, notice_type, sent_at) VALUES (?, ?, ?, ?, ?)');
        $st->bind_param('iisss', $uid, $cid, $date, $type, $now);
        $st->execute();
        $new = $st->affected_rows > 0;
        $st->close();
        if ($new && !empty($u['phone_number'])) {
            $left = max(0, (int) round(($r['penalty_at'] - time()) / 60));
            sendWhatsAppDirectMessage($u['phone_number'], "⏰ *Attendance reminder*\n\nHello {$u['name']},\n"
                . 'તમારો સમય ' . date('h:i A', $r['shift']) . " છે, પણ હજી પંચ ઇન થયું નથી.\n"
                . 'કૃપા કરીને તરત પંચ ઇન કરો. ' . ($left > 0 ? "{$left} મિનિટમાં પંચ નહીં થાય તો" : 'હમણાં પંચ નહીં થાય તો') . " Half Day ની પેનલ્ટી લાગશે.\n\n"
                . "You have not punched in yet (shift " . date('h:i A', $r['shift']) . '). Please punch in now.');
            $sent++;
        }
    }

    return $sent;
}

/**
 * Runs the automatic checks at most every 5 minutes for all companies, whoever opens the site
 * (and from cron/attendance_automation.php). Keeps the last run in storage/cache/automation.json.
 */
function attendance_automation_tick(mysqli $conn, bool $force = false): ?array
{
    $f = APP_STORAGE . '/cache/automation.json';
    $last = is_file($f) ? (json_decode((string) @file_get_contents($f), true) ?: []) : [];
    if (!$force && !empty($last['at']) && time() - (int) $last['at'] < 300) {
        return null;
    }
    if (!is_dir(dirname($f))) {
        @mkdir(dirname($f), 0775, true);
    }
    $lock = @fopen($f . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return null; // another request is running it right now
    }
    $info = ['at' => time(), 'reminders' => 0, 'error' => ''];
    try {
        attendance_run_pending_automation($conn, null);
        $info['reminders'] = attendance_send_late_reminders($conn, date('Y-m-d'), null);
    } catch (Throwable $e) {
        $info['error'] = mb_substr($e->getMessage(), 0, 200);
        error_log('attendance_automation_tick: ' . $e->getMessage());
    }
    @file_put_contents($f, json_encode($info));
    flock($lock, LOCK_UN);
    fclose($lock);

    return $info;
}

function attendance_automation_last(): array
{
    $f = APP_STORAGE . '/cache/automation.json';

    return is_file($f) ? (json_decode((string) @file_get_contents($f), true) ?: []) : [];
}

/** Run today's noon job when due (safe to call on admin dashboard load). */
function attendance_run_pending_automation(mysqli $conn, ?int $companyId = null): void
{
    date_default_timezone_set('Asia/Kolkata');
    $today = date('Y-m-d');
    try {
        attendance_auto_present($conn, $companyId);
    } catch (Throwable $e) {
        error_log('attendance_auto_present: ' . $e->getMessage());
    }
    
    try {
        attendance_process_late_penalty($conn, $today, $companyId);
    } catch (mysqli_sql_exception $e) {
        error_log('attendance_process_late_penalty error: ' . $e->getMessage());
    }
    
    if (date('H:i:s') < ATTENDANCE_NOON_DEADLINE) {
        return;
    }
    try {
        attendance_process_noon_absence($conn, $today, $companyId);
    } catch (mysqli_sql_exception $e) {
        error_log('attendance_run_pending_automation: ' . $e->getMessage());
    }
}
