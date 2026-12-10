<?php
/**
 * Automatic attendance checks — run every 5 minutes so they happen even when nobody opens the site:
 *   every 5 minutes:  php /www/wwwroot/attendance.akdwk.in/cron/attendance_automation.php  (cron "star-slash-5 * * * *")
 * Does: auto-present for fixed-salary staff, "not punched in yet" WhatsApp reminder,
 * late penalty (shift + grace), and the 12 PM absence check.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require_once __DIR__ . '/../db.php';
date_default_timezone_set('Asia/Kolkata');
$r = attendance_automation_tick($conn, true);
echo date('Y-m-d H:i:s') . ' automation ' . ($r === null ? 'skipped (already running)' : 'ok reminders=' . (int) $r['reminders'] . ($r['error'] ? ' error=' . $r['error'] : '')) . PHP_EOL;
