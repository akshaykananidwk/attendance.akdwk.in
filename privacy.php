<?php
session_start();
require_once __DIR__ . '/db.php';
$company = (string) (($conn->query('SELECT name FROM companies ORDER BY id LIMIT 1')->fetch_row()[0] ?? '') ?: app_brand());
$contact = (string) (site_settings($conn)['site_description'] ?? '');
$updated = '1 December 2026';
public_page_start($conn, 'Privacy & Cookie Policy | ' . app_brand(), 'How ' . app_brand() . ' collects, uses and protects staff attendance, payroll and contact data, and which cookies it uses.', '/privacy.php', 'privacy');
$c = htmlspecialchars($company);
?>
<h1>Privacy &amp; Cookie Policy</h1>
<p class="upd">Last updated: <?php echo $updated; ?> · Operated by <b><?php echo $c; ?></b></p>
<p><?php echo htmlspecialchars(app_brand()); ?> (“the App”) is the attendance and payroll system used by <b><?php echo $c; ?></b> (“we”, “us”) for its own staff. This policy explains what personal data the App processes, why, and what choices you have. It is written to meet the Indian Digital Personal Data Protection Act, 2023 and the main principles of the EU GDPR.</p>

<h2 id="data">1. Data we collect</h2>
<table>
<thead><tr><th>Category</th><th>Examples</th><th>Why</th></tr></thead>
<tbody>
<tr><td>Identity &amp; contact</td><td>Name, WhatsApp/mobile number, branch, joining date</td><td>Create your account, log in, send work messages</td></tr>
<tr><td>Attendance</td><td>Punch-in/out, lunch times, leave and early-out requests, late minutes</td><td>Record working time and calculate salary</td></tr>
<tr><td>Payroll</td><td>Salary type and rate, advances (Upad/Jama), penalties, payments</td><td>Calculate and pay salary correctly</td></tr>
<tr><td>Work records</td><td>Tasks, client job details, before/after photos you upload, medical certificates for leave</td><td>Manage work and approve leave</td></tr>
<tr><td>Security &amp; technical</td><td>IP address at punch time, login history, device/browser type, audit log of changes</td><td>Prevent fraud and misuse, keep the account secure</td></tr>
</tbody>
</table>
<p>We do <b>not</b> collect payment-card data, and we do <b>not</b> sell or rent personal data.</p>

<h2 id="use">2. Legal basis and purpose</h2>
<ul>
<li><b>Employment / contract</b> — attendance, leave and salary processing.</li>
<li><b>Legal obligation</b> — keeping wage and attendance records.</li>
<li><b>Legitimate interest</b> — security, fraud prevention and audit logs.</li>
<li><b>Consent</b> — optional analytics cookies only (you can withdraw at any time).</li>
</ul>

<h2 id="share">3. Who we share data with</h2>
<ul>
<li><b>WhatsApp messaging provider</b> — your number and the message text (punch confirmations, OTPs, approvals).</li>
<li><b>Hosting provider</b> — stores the App and its database on our behalf.</li>
<li><b>Google Analytics</b> — only if you click “Accept all” on the cookie banner; IP addresses are anonymised.</li>
<li><b>Authorities</b> — only when required by law.</li>
</ul>

<h2 id="security">4. How we protect your data</h2>
<ul>
<li>Encrypted connection (HTTPS), passwords stored only as secure hashes, OTPs stored hashed.</li>
<li>Account lock after repeated wrong passwords, CAPTCHA on password reset and account creation.</li>
<li>Role-based access (admin, manager, HR, staff), audit log of important changes, regular backups.</li>
</ul>

<h2 id="retention">5. How long we keep data</h2>
<p>Attendance and payroll records are kept for as long as you work with us and afterwards for the period required by labour and tax laws (normally up to 8 years). Staff accounts are archived, not deleted, so that salary history stays correct. Security logs are kept up to 12 months.</p>

<h2 id="rights">6. Your rights</h2>
<p>You may ask to <b>access</b>, <b>correct</b> or (where the law allows) <b>erase</b> your data, <b>withdraw consent</b> for analytics, and raise a <b>grievance</b>. Contact the office administrator of <?php echo $c; ?>. We reply within 30 days. You may also complain to the Data Protection Board of India.</p>

<h2 id="cookies">7. Cookies</h2>
<table>
<thead><tr><th>Name</th><th>Type</th><th>Purpose</th><th>Duration</th></tr></thead>
<tbody>
<tr><td>PHPSESSID</td><td>Essential</td><td>Keeps you logged in during a visit</td><td>Until the browser closes</td></tr>
<tr><td>akdwk_rm</td><td>Essential (only if “Remember me” is ticked)</td><td>Keeps you logged in on this device</td><td>30 days</td></tr>
<tr><td>akdwk_consent</td><td>Essential</td><td>Remembers your cookie choice</td><td>12 months</td></tr>
<tr><td>Theme / install reminder (local storage)</td><td>Preference</td><td>Light/dark mode, app-install reminder</td><td>Until cleared</td></tr>
<tr><td>_ga, _ga_*</td><td>Analytics (optional)</td><td>Anonymous usage statistics (Google Analytics 4)</td><td>Up to 13 months, only after consent</td></tr>
</tbody>
</table>
<p>You can change your choice at any time: <a href="#" onclick="window.akdwkConsent&&akdwkConsent.open();return false;">Cookie settings</a>.</p>

<h2 id="children">8. Children</h2>
<p>The App is meant for employees aged 18 or above and does not knowingly collect data of children.</p>

<h2 id="changes">9. Changes</h2>
<p>We may update this policy. The “Last updated” date above shows the latest version; important changes are announced inside the App.</p>
<p class="note">This policy describes how this App actually works. It is not legal advice — please have it reviewed for your business before relying on it.</p>
<?php public_page_end($conn);
