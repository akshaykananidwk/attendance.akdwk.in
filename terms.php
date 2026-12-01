<?php
session_start();
require_once __DIR__ . '/db.php';
$company = (string) (($conn->query('SELECT name FROM companies ORDER BY id LIMIT 1')->fetch_row()[0] ?? '') ?: app_brand());
$c = htmlspecialchars($company);
public_page_start($conn, 'Terms & Conditions | ' . app_brand(), 'Rules for using ' . app_brand() . ': accounts, attendance punching, leave, salary records and acceptable use.', '/terms.php', 'terms');
?>
<h1>Terms &amp; Conditions</h1>
<p class="upd">Last updated: 1 December 2026 · Operated by <b><?php echo $c; ?></b></p>
<p>These terms apply to everyone who uses <?php echo htmlspecialchars(app_brand()); ?> (“the App”) provided by <b><?php echo $c; ?></b>. By logging in you agree to them.</p>

<h2>1. Who may use the App</h2>
<p>The App is only for staff, managers and administrators of <?php echo $c; ?>. Accounts are created by the administrator. You must not share your login or let anyone else punch attendance for you.</p>

<h2>2. Your account and password</h2>
<ul>
<li>Keep your password secret and change it if you think someone knows it.</li>
<li>“Remember me” keeps you logged in on that device for 30 days — do not use it on shared phones.</li>
<li>Repeated wrong passwords lock the account for a short time for your protection.</li>
</ul>

<h2>3. Attendance and timing</h2>
<ul>
<li>Punch in, lunch and punch out must reflect the real time you work.</li>
<li>Punching out before your shift end needs administrator approval.</li>
<li>Late arrival, absence and penalties follow the company rules shown in the App (Payroll rules).</li>
<li>Falsifying attendance, using another person’s account or tampering with the App may lead to disciplinary action.</li>
</ul>

<h2>4. Leave, salary and advances</h2>
<p>Leave requests, salary, advances (Upad/Jama) and penalties are calculated by the App from the recorded attendance and company rules. If you think a record is wrong, tell the administrator within 7 days so it can be checked and corrected.</p>

<h2>5. Acceptable use</h2>
<ul>
<li>Do not try to break, scan, overload or bypass the security of the App.</li>
<li>Do not upload illegal, offensive or unrelated content.</li>
<li>Use the data you can see (for example client details) only for your work.</li>
</ul>

<h2>6. Availability</h2>
<p>We try to keep the App available at all times but cannot guarantee it will never be interrupted (for example during updates or internet problems). Attendance can be corrected by the administrator when needed.</p>

<h2>7. Privacy</h2>
<p>How we handle personal data is explained in our <a href="privacy.php">Privacy &amp; Cookie Policy</a>.</p>

<h2>8. Liability</h2>
<p>To the extent permitted by law, <?php echo $c; ?> is not liable for indirect losses caused by temporary unavailability of the App. Nothing in these terms limits rights that cannot be limited by law.</p>

<h2>9. Changes and law</h2>
<p>We may update these terms; the date above shows the latest version. These terms are governed by the laws of India, and courts of Gujarat have jurisdiction.</p>
<p class="note">These terms describe how this App works. They are not legal advice — please have them reviewed for your business.</p>
<?php public_page_end($conn);
