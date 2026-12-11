<?php
/**
 * Penalty claims: a staff member can claim against an automatic penalty (absence / late punch) by uploading
 * a medical certificate or giving a reason. Admin approves → that day's automatic penalties are removed and the
 * automatic check never adds them again; rejects → the penalty stays and the staff member sees why.
 */

const CLAIM_MAX_DAYS = 15; // kept for older code; the real limit is claim_deadline_ts()

/** A claim (medical certificate / reason) can be sent only until 11:59:59 PM of the penalty day. */
function claim_deadline_ts(string $date): int
{
    return (int) strtotime($date . ' 23:59:59');
}

function claim_open(string $date): bool
{
    return time() <= claim_deadline_ts($date);
}

function penalty_type_label(string $type): string
{
    return [
        'auto_absence_noon' => 'Full-day absence', 'late_punch' => 'Late punch', 'charger_switch' => 'Charger switch not OFF',
        'social_media' => 'Games / social media', 'half_day' => 'Half day', 'double_absence' => 'Double absence', 'custom' => 'Other penalty',
        'outside_punch' => 'Punched from home / outside office',
    ][$type] ?? ucfirst(str_replace('_', ' ', $type));
}

/** All penalties of a month for one staff member, newest first, with ₹ and claim status. */
function staff_month_penalties(mysqli $conn, int $userId, int $year, int $month): array
{
    $from = sprintf('%04d-%02d-01', $year, $month);
    $to = date('Y-m-t', strtotime($from));
    $st = $conn->prepare('SELECT id, penalty_date, penalty_type, deduction_days, reason, created_by FROM staff_penalties WHERE user_id = ? AND penalty_date BETWEEN ? AND ? ORDER BY penalty_date DESC, id DESC');
    $st->bind_param('iss', $userId, $from, $to);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    $claims = claims_for_month($conn, $userId, $from, $to);
    $P = payroll_month($conn, $userId, $year, $month);
    $dv = (float) ($P['day_value'] ?? 0);
    foreach ($rows as &$r) {
        $r['amount'] = round((float) $r['deduction_days'] * $dv, 2);
        $r['auto'] = (int) $r['created_by'] === 0 && in_array($r['penalty_type'], ['auto_absence_noon', 'late_punch'], true);
        $r['claim'] = $claims[$r['penalty_date']] ?? null;
        $r['claim_open'] = $r['auto'] && claim_open($r['penalty_date']);
    }
    unset($r);

    return ['rows' => $rows, 'day_value' => $dv, 'day_basis' => (string) ($P['day_basis'] ?? ''), 'charged' => (float) ($P['penalty_amount'] ?? 0)];
}

function claims_ready(mysqli $conn): bool
{
    static $ok = null;

    return $ok ??= (function () use ($conn): bool {
        $r = @$conn->query("SHOW TABLES LIKE 'penalty_claims'");

        return $r && $r->num_rows > 0;
    })();
}

/** Automatic penalties (absence / late) of one day: [['id','type','days'], ...]. */
function claim_day_penalties(mysqli $conn, int $userId, string $date): array
{
    $st = $conn->prepare("SELECT id, penalty_type, deduction_days FROM staff_penalties WHERE user_id = ? AND penalty_date = ? AND created_by = 0 AND penalty_type IN ('auto_absence_noon','late_punch')");
    $st->bind_param('is', $userId, $date);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    return $rows;
}

/** Latest claim of a day (or null). */
function claim_for_day(mysqli $conn, int $userId, string $date): ?array
{
    if (!claims_ready($conn)) {
        return null;
    }
    $st = $conn->prepare('SELECT * FROM penalty_claims WHERE user_id = ? AND claim_date = ? ORDER BY id DESC LIMIT 1');
    $st->bind_param('is', $userId, $date);
    $st->execute();
    $c = $st->get_result()->fetch_assoc() ?: null;
    $st->close();

    return $c;
}

/** Claims of a month for the attendance list: [date => claim]. */
function claims_for_month(mysqli $conn, int $userId, string $from, string $to): array
{
    $out = [];
    if (!claims_ready($conn)) {
        return $out;
    }
    $st = $conn->prepare('SELECT * FROM penalty_claims WHERE user_id = ? AND claim_date BETWEEN ? AND ? ORDER BY id');
    $st->bind_param('iss', $userId, $from, $to);
    $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $c) {
        $out[$c['claim_date']] = $c; // latest wins
    }
    $st->close();

    return $out;
}

/** An approved claim excuses that day: the automatic check must not add absence / late penalties again. */
function attendance_penalty_exempt(mysqli $conn, int $userId, string $date): bool
{
    if (!claims_ready($conn)) {
        return false;
    }
    $st = $conn->prepare("SELECT id FROM penalty_claims WHERE user_id = ? AND claim_date = ? AND status = 'approved' LIMIT 1");
    $st->bind_param('is', $userId, $date);
    $st->execute();
    $yes = (bool) $st->get_result()->fetch_row();
    $st->close();

    return $yes;
}

function claim_can_submit(mysqli $conn, int $userId, string $date): string
{
    if (!claims_ready($conn)) {
        return 'Claims are being set up. Ask the admin to run the update.';
    }
    if (!v_date($date) || $date > date('Y-m-d')) {
        return 'This date is not valid.';
    }
    if (!claim_open($date)) {
        return 'The time to claim is over. A claim had to be sent on the same day, before 11:59 PM. The penalty stays.';
    }
    if (!claim_day_penalties($conn, $userId, $date)) {
        return 'There is no automatic penalty on this day.';
    }
    $c = claim_for_day($conn, $userId, $date);
    if ($c && $c['status'] === 'pending') {
        return 'Your claim for this day is waiting for the admin.';
    }
    if ($c && $c['status'] === 'approved') {
        return 'Your claim for this day is already approved.';
    }

    return '';
}

/** Staff submits a claim. Returns '' on success or an error message. */
function claim_submit(mysqli $conn, int $userId, int $companyId, string $date, string $type, string $reason, ?array $file): string
{
    $err = claim_can_submit($conn, $userId, $date);
    if ($err !== '') {
        return $err;
    }
    $type = $type === 'other' ? 'other' : 'medical';
    $reason = trim(preg_replace('/\s+/u', ' ', $reason));
    if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
        return 'Please write the reason (3–500 letters).';
    }
    $hasFile = $file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    if ($type === 'medical' && !$hasFile) {
        return 'Please upload the medical certificate (photo or PDF).';
    }
    $meta = null;
    if ($hasFile) {
        [$meta, $e] = staff_doc_store_upload($file, $userId, 'medical');
        if (!$meta) {
            return $e;
        }
    }
    $days = array_sum(array_map(static fn ($p) => (float) $p['deduction_days'], claim_day_penalties($conn, $userId, $date)));
    $now = date('Y-m-d H:i:s');
    $fn = $meta['file'] ?? null;
    $on = $meta['orig'] ?? null;
    $mm = $meta['mime'] ?? null;
    $st = $conn->prepare("INSERT INTO penalty_claims (user_id, company_id, claim_date, claim_type, reason, file_name, original_name, mime, status, penalty_days, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)");
    $st->bind_param('iissssssds', $userId, $companyId, $date, $type, $reason, $fn, $on, $mm, $days, $now);
    $st->execute();
    $id = (int) $conn->insert_id;
    $st->close();
    write_audit_log($conn, 'claim.submit', "claim={$id} date={$date} type={$type} days={$days}", 'user', (string) $userId);
    $adm = $conn->query('SELECT admin_mobile FROM settings LIMIT 1');
    $admMobile = $adm ? (string) ($adm->fetch_row()[0] ?? '') : '';
    if ($admMobile !== '' && function_exists('sendWhatsAppAsync')) {
        $u = payroll_user($conn, $userId);
        sendWhatsAppAsync($admMobile, '📄 Penalty claim from ' . ($u['name'] ?? 'staff') . ' for ' . date('d M Y', strtotime($date)) . ' (' . ($type === 'medical' ? 'medical certificate' : 'reason') . ").\n{$reason}\nApprove or reject in Admin → Approvals.");
    }

    return '';
}

/** Admin decision. Returns '' on success or an error message. */
function claim_decide(mysqli $conn, int $claimId, int $companyId, bool $approve, int $adminId, string $note): string
{
    $st = $conn->prepare("SELECT * FROM penalty_claims WHERE id = ? AND company_id = ? AND status = 'pending'");
    $st->bind_param('ii', $claimId, $companyId);
    $st->execute();
    $c = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$c) {
        return 'Claim not found or already decided.';
    }
    $note = mb_substr(trim($note), 0, 255);
    if (!$approve && $note === '') {
        return 'Please write why the claim is rejected (the staff member sees it).';
    }
    $uid = (int) $c['user_id'];
    $date = (string) $c['claim_date'];
    $now = date('Y-m-d H:i:s');
    $status = $approve ? 'approved' : 'rejected';
    $st = $conn->prepare('UPDATE penalty_claims SET status = ?, admin_note = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ?');
    $st->bind_param('ssisi', $status, $note, $adminId, $now, $claimId);
    $st->execute();
    $st->close();
    $removed = 0.0;
    if ($approve) {
        foreach (claim_day_penalties($conn, $uid, $date) as $p) {
            $removed += (float) $p['deduction_days'];
            $conn->query('DELETE FROM staff_penalties WHERE id = ' . (int) $p['id']);
        }
        // a day without punch-in becomes an excused leave (shown as leave, never re-penalised)
        $label = $c['claim_type'] === 'medical' ? '[Medical leave - claim approved]' : '[Excused - claim approved]';
        $st = $conn->prepare("UPDATE attendance_logs SET is_leave = 1, leave_reason = ? WHERE user_id = ? AND log_date = ? AND punch_in IS NULL");
        $st->bind_param('sis', $label, $uid, $date);
        $st->execute();
        $st->close();
        if (function_exists('payroll_reset_cache')) {
            payroll_reset_cache();
        }
    }
    write_audit_log($conn, 'claim.' . $status, "claim={$claimId} date={$date} removed_days={$removed} note=" . mb_substr($note, 0, 80), 'user', (string) $uid);
    $u = payroll_user($conn, $uid);
    if ($u && !empty($u['phone_number']) && function_exists('sendWhatsAppAsync')) {
        $d = date('d M Y', strtotime($date));
        sendWhatsAppAsync((string) $u['phone_number'], $approve
            ? "✅ Hello {$u['name']}, {$d} નો તમારો claim મંજૂર થયો છે. તે દિવસની પેનલ્ટી રદ કરી છે." . ($note !== '' ? "\nNote: {$note}" : '')
            : "❌ Hello {$u['name']}, {$d} નો તમારો claim નામંજૂર થયો છે, એટલે પેનલ્ટી રહેશે.\nકારણ: {$note}");
    }

    return '';
}

/**
 * Admin penalty with "don't count this day": the day's punches stay, but payroll ignores the day
 * (the same "[Invalid: …]" marker the salary engine already skips). The penalty id is kept in the
 * marker so deleting the penalty makes the day count again.
 */
function penalty_mark_day_not_counted(mysqli $conn, int $userId, string $date, int $penaltyId, string $type, string $reason): int
{
    $label = penalty_type_label($type);
    $marker = ' [Invalid: ' . $label . ' (admin) #p' . $penaltyId . ']';
    $st = $conn->prepare("UPDATE attendance_logs SET leave_reason = CONCAT(COALESCE(leave_reason, ''), ?) WHERE user_id = ? AND log_date = ? AND punch_in IS NOT NULL AND COALESCE(leave_reason, '') NOT LIKE '%[Invalid:%'"); // punch_in is a TIME column: comparing it with '' fails in strict mode
    $st->bind_param('sis', $marker, $userId, $date);
    $st->execute();
    $n = $st->affected_rows;
    $st->close();
    if ($n > 0) {
        write_audit_log($conn, 'attendance.not_counted', "user={$userId} date={$date} penalty={$penaltyId} reason=" . mb_substr($reason, 0, 80), 'user', (string) $userId);
        if (function_exists('payroll_reset_cache')) {
            payroll_reset_cache();
        }
    }

    return max(0, $n);
}

/** Penalty deleted → remove its "not counted" marker so the day is paid again. */
function penalty_unmark_day(mysqli $conn, int $penaltyId): void
{
    $like = '%#p' . $penaltyId . ']%';
    $st = $conn->prepare('SELECT id, leave_reason FROM attendance_logs WHERE leave_reason LIKE ?');
    $st->bind_param('s', $like);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    foreach ($rows as $r) {
        $new = trim((string) preg_replace('/\s*\[Invalid: [^\]]*#p' . $penaltyId . '\]/', '', (string) $r['leave_reason']));
        $new = $new === '' ? null : $new;
        $u = $conn->prepare('UPDATE attendance_logs SET leave_reason = ? WHERE id = ?');
        $rid = (int) $r['id'];
        $u->bind_param('si', $new, $rid);
        $u->execute();
        $u->close();
    }
}

/** Text shown to staff for a day that does not count: "Punched from home / outside office (admin)". */
function attendance_not_counted_label(?string $leaveReason): ?string
{
    if (!preg_match('/\[Invalid: ([^\]#]*)/', (string) $leaveReason, $m)) {
        return null;
    }

    return trim($m[1]);
}
