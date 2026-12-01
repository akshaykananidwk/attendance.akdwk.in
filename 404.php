<?php
http_response_code(404);
session_start();
require_once __DIR__ . '/db.php';
public_page_start($conn, 'Page not found | ' . app_brand(), 'The page you are looking for does not exist.', '/404.php', '', false);
?>
<div style="text-align:center;padding:20px 0">
    <div style="font-size:4.5rem;font-weight:800;line-height:1;background:linear-gradient(90deg,#1a5bd6,#7c3aed);-webkit-background-clip:text;background-clip:text;color:transparent">404</div>
    <h1 style="margin-top:8px">Page not found</h1>
    <p style="color:var(--p-muted)">આ પેજ મળ્યું નથી. The link may be old or mistyped.</p>
    <p><a class="p-btn" href="<?php echo htmlspecialchars(site_base_url()); ?>/login.php">Go to Home / Login</a></p>
</div>
<?php public_page_end($conn);
