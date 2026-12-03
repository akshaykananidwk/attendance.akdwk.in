<?php
/**
 * Cost & break-even report: what the business has to pay in a month (salaries, bike allowance, rent,
 * fixed bills, office expenses) and how much it must earn per day / per hour to cover it.
 * Salary numbers come from the same payroll engine as the salary slip (payroll_rate / payroll_month).
 */

function cost_settings(mysqli $conn): array
{
    $d = ['closed_days' => [0], 'hours_per_day' => 9.0, 'margin' => 20.0, 'extra' => [['name' => 'Electricity', 'amount' => 0], ['name' => 'Internet & phone', 'amount' => 0]]];
    if (db_column_exists($conn, 'settings', 'business_costs')) {
        $r = $conn->query('SELECT business_costs FROM settings LIMIT 1');
        $j = $r ? json_decode((string) ($r->fetch_row()[0] ?? ''), true) : null;
        if (is_array($j)) {
            $d = array_merge($d, array_intersect_key($j, $d));
        }
    }
    $d['closed_days'] = array_values(array_unique(array_filter(array_map('intval', (array) $d['closed_days']), static fn ($x) => $x >= 0 && $x <= 6)));
    $d['hours_per_day'] = max(1.0, min(24.0, (float) $d['hours_per_day']));
    $d['margin'] = max(0.0, min(500.0, (float) $d['margin']));
    $d['extra'] = array_values(array_filter(array_map(static fn ($x) => ['name' => mb_substr(trim((string) ($x['name'] ?? '')), 0, 60), 'amount' => max(0, round((float) ($x['amount'] ?? 0), 2))], (array) $d['extra']), static fn ($x) => $x['name'] !== ''));

    return $d;
}

function cost_rent(mysqli $conn): float
{
    $r = $conn->query('SELECT monthly_office_rent FROM settings LIMIT 1');

    return $r ? (float) ($r->fetch_row()[0] ?? 0) : 0.0;
}

/** Office expenses entered as Upad on the "Office" account for one month. */
function cost_office_expense(mysqli $conn, int $companyId, string $ym): float
{
    $from = $ym . '-01';
    $to = date('Y-m-t', strtotime($from));
    $st = $conn->prepare("SELECT COALESCE(SUM(a.amount),0) FROM advance_payments a JOIN users u ON u.id = a.user_id WHERE u.name = 'Office' AND u.company_id = ? AND a.transaction_type = 'Upad' AND a.date BETWEEN ? AND ?");
    $st->bind_param('iss', $companyId, $from, $to);
    $st->execute();
    $v = (float) $st->get_result()->fetch_row()[0];
    $st->close();

    return $v;
}

/** Days in the month that are not closed (office) / not this person's weekly off. */
function cost_open_days(string $ym, array $closedDays): int
{
    $n = 0;
    $d = strtotime($ym . '-01');
    $end = strtotime(date('Y-m-t', $d));
    for (; $d <= $end; $d = strtotime('+1 day', $d)) {
        if (!in_array((int) date('w', $d), $closedDays, true)) {
            $n++;
        }
    }

    return $n;
}

/** Usual hours per working day of one person: real average (last 60 days) → shift length → payroll default. */
function cost_hours_per_day(mysqli $conn, array $u, float $default): array
{
    $from = date('Y-m-d', strtotime('-60 days'));
    $uid = (int) $u['id'];
    $st = $conn->prepare("SELECT COUNT(DISTINCT log_date), COALESCE(SUM(total_worked_minutes),0) FROM attendance_logs WHERE user_id = ? AND log_date >= ? AND punch_in IS NOT NULL AND COALESCE(is_leave,0) < 1 AND COALESCE(total_worked_minutes,0) > 0");
    $st->bind_param('is', $uid, $from);
    $st->execute();
    [$days, $mins] = $st->get_result()->fetch_row();
    $st->close();
    $avg = (int) $days > 0 ? $mins / 60 / $days : 0;
    if ((int) $days >= 5 && $avg >= 2 && $avg <= 16) { // ignore odd data (a few test punches, forgotten punch-outs)
        return [round($avg, 2), 'average of last ' . (int) $days . ' working days'];
    }
    $s = (string) ($u['shift_start_time'] ?? '');
    $e = (string) ($u['shift_end_time'] ?? '');
    if ($s !== '' && $e !== '' && $s !== '00:00:00' && $e !== $s) {
        $h = (strtotime("2000-01-01 $e") - strtotime("2000-01-01 $s")) / 3600;
        if ($h <= 0) {
            $h += 24;
        }
        if ($h >= 2 && $h <= 16) {
            return [round($h, 2), 'shift ' . substr($s, 0, 5) . '–' . substr($e, 0, 5)];
        }
    }

    return [$default, 'standard day (' . $default . ' h)'];
}

/**
 * Full report for one month.
 * @return array{rows:array,totals:array,settings:array,ym:string}
 */
function cost_report(mysqli $conn, int $companyId, string $ym): array
{
    $set = cost_settings($conn);
    $pset = payroll_settings($conn);
    $y = (int) substr($ym, 0, 4);
    $m = (int) substr($ym, 5, 2);
    $prevYm = date('Y-m', strtotime($ym . '-01 -1 month'));
    $dim = (int) date('t', strtotime($ym . '-01'));
    $isCurrent = $ym === date('Y-m');
    $daysPassed = $isCurrent ? (int) date('j') : $dim;
    $legacyFrom = (string) $pset['payroll_v2_from'];

    $activeF = staff_sql_active_filter('');
    $st = $conn->prepare("SELECT * FROM users WHERE role = 'staff' AND company_id = ? AND name <> 'Office'{$activeF} ORDER BY name");
    $st->bind_param('i', $companyId);
    $st->execute();
    $users = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $rows = [];
    $T = ['salary' => 0.0, 'bike' => 0.0, 'staff_cost' => 0.0, 'staff_hours' => 0.0, 'actual_so_far' => 0.0, 'last_month_actual' => 0.0, 'last_month_projected' => 0.0];
    foreach ($users as $u) {
        $u = payroll_user($conn, (int) $u['id']) ?: $u;
        [$rate, $rateSrc] = payroll_rate($conn, $u, $y, $m, $ym < $legacyFrom);
        [$hpd, $hSrc] = cost_hours_per_day($conn, $u, (float) $pset['hourly_day_hours']);
        $offDays = array_map('intval', array_filter(explode(',', (string) ($u['weekly_off'] ?? '')), 'strlen'));
        $workDays = cost_open_days($ym, $offDays);
        $hours = $hpd * $workDays;
        $salary = $u['salary_type'] === 'hourly' ? $rate * $hours : $rate;

        // bike: this month so far, scaled to the full month (or the full month if it is over)
        $tr = function_exists('travel_month_totals') ? travel_month_totals($conn, (int) $u['id'], $y, $m) : ['amount' => 0, 'km' => 0];
        $trPrev = function_exists('travel_month_totals') ? travel_month_totals($conn, (int) $u['id'], (int) substr($prevYm, 0, 4), (int) substr($prevYm, 5, 2)) : ['amount' => 0];
        $bike = $isCurrent ? max((float) $trPrev['amount'], (float) $tr['amount'] / max(1, $daysPassed) * $dim) : (float) $tr['amount'];

        $cost = $salary + $bike;
        $now = payroll_month($conn, (int) $u['id'], $y, $m);
        $prev = payroll_month($conn, (int) $u['id'], (int) substr($prevYm, 0, 4), (int) substr($prevYm, 5, 2));
        // same projection for last month, to show how close the estimate is to what was really earned
        [$pRate] = payroll_rate($conn, $u, (int) substr($prevYm, 0, 4), (int) substr($prevYm, 5, 2), $prevYm < $legacyFrom);
        $pDays = cost_open_days($prevYm, $offDays);
        $joinedBeforePrev = empty($u['join_date']) || $u['join_date'] <= $prevYm . '-01';
        $prevProj = $joinedBeforePrev ? ($u['salary_type'] === 'hourly' ? $pRate * $hpd * $pDays : $pRate) + (float) $trPrev['amount'] : null;

        $rows[] = [
            'id' => (int) $u['id'], 'name' => $u['name'], 'type' => $u['salary_type'], 'rate' => round($rate, 2), 'rate_src' => $rateSrc,
            'hours_per_day' => $hpd, 'hours_src' => $hSrc, 'work_days' => $workDays, 'hours' => round($hours, 1),
            'salary' => round($salary, 2), 'bike' => round($bike, 2), 'cost' => round($cost, 2),
            'cost_per_hour' => $hours > 0 ? round($cost / $hours, 2) : 0, 'cost_per_day' => $workDays > 0 ? round($cost / $workDays, 2) : 0,
            'actual_so_far' => (float) ($now['earned_display'] ?? 0), 'last_month_actual' => (float) ($prev['earned_display'] ?? 0),
            'last_month_projected' => $prevProj === null ? null : round($prevProj, 2),
        ];
        $T['salary'] += $salary;
        $T['bike'] += $bike;
        $T['staff_cost'] += $cost;
        $T['staff_hours'] += $hours;
        $T['actual_so_far'] += (float) ($now['earned_display'] ?? 0);
        if ($prevProj !== null) {
            $T['last_month_actual'] += (float) ($prev['earned_display'] ?? 0);
            $T['last_month_projected'] += $prevProj;
        }
    }

    $rent = cost_rent($conn);
    $extra = array_sum(array_column($set['extra'], 'amount'));
    // office expenses: average of the last 3 complete months (this month's entries may not be in yet)
    $oe = [];
    for ($i = 1; $i <= 3; $i++) {
        $oe[] = cost_office_expense($conn, $companyId, date('Y-m', strtotime($ym . "-01 -{$i} month")));
    }
    $officeAvg = round(array_sum($oe) / 3, 2);
    $officeThis = cost_office_expense($conn, $companyId, $ym);
    $office = max($officeAvg, $officeThis);
    $overhead = $rent + $extra + $office;
    $total = $T['staff_cost'] + $overhead;
    $openDays = cost_open_days($ym, $set['closed_days']);
    $perDay = $openDays > 0 ? $total / $openDays : 0;
    $perHour = $perDay / $set['hours_per_day'];
    $k = 1 + $set['margin'] / 100;
    $overheadPerStaffHour = $T['staff_hours'] > 0 ? $overhead / $T['staff_hours'] : 0;
    foreach ($rows as &$r) {
        $r['earn_per_hour'] = round($r['cost_per_hour'] + $overheadPerStaffHour, 2); // own cost + share of rent & bills
        $r['earn_per_hour_profit'] = round($r['earn_per_hour'] * $k, 2);
    }
    unset($r);

    return [
        'ym' => $ym, 'settings' => $set, 'rows' => $rows, 'days_in_month' => $dim, 'days_passed' => $daysPassed, 'is_current' => $isCurrent,
        'totals' => array_map(static fn ($v) => round($v, 2), $T) + [
            'rent' => round($rent, 2), 'extra' => round($extra, 2), 'office' => round($office, 2), 'office_avg' => $officeAvg, 'office_this' => round($officeThis, 2),
            'overhead' => round($overhead, 2), 'total' => round($total, 2), 'open_days' => $openDays,
            'per_day' => round($perDay, 2), 'per_hour' => round($perHour, 2), 'per_week' => round($perDay * (7 - count($set['closed_days'])), 2),
            'per_day_profit' => round($perDay * $k, 2), 'per_hour_profit' => round($perHour * $k, 2), 'total_profit' => round($total * $k, 2),
            'per_staff_hour' => $T['staff_hours'] > 0 ? round($total / $T['staff_hours'], 2) : 0,
            'per_staff_hour_profit' => $T['staff_hours'] > 0 ? round($total / $T['staff_hours'] * $k, 2) : 0,
            'overhead_per_staff_hour' => round($overheadPerStaffHour, 2),
        ],
    ];
}
