<?php
/** Serves one private staff document to its owner or to admin / manager / HR of the same company. */
session_start();
require_once 'db.php';

$id = (int) ($_GET['id'] ?? 0);
$role = (string) ($_SESSION['role'] ?? '');
if (!isset($_SESSION['user_id']) || $id <= 0 || !registration_ready($conn)) {
    http_response_code(403);
    exit('Not allowed');
}
if (!empty($_GET['claim']) && function_exists('claims_ready') && claims_ready($conn)) { // medical certificate of a penalty claim
    $st = $conn->prepare("SELECT id, user_id, company_id, 'medical' AS doc_type, file_name, mime FROM penalty_claims WHERE id = ? AND file_name IS NOT NULL");
} else {
    $st = $conn->prepare("SELECT * FROM staff_documents WHERE id = ? AND status <> 'replaced'");
}
$st->bind_param('i', $id);
$st->execute();
$d = $st->get_result()->fetch_assoc();
$st->close();
$isOwner = $d && (int) $d['user_id'] === (int) $_SESSION['user_id'];
$isAdmin = $d && in_array($role, ['admin', 'manager', 'hr'], true) && (int) $d['company_id'] === (int) get_company_id();
if (!$d || (!$isOwner && !$isAdmin)) {
    http_response_code(404);
    exit('Document not found');
}
$path = staff_docs_dir((int) $d['user_id']) . '/' . basename((string) $d['file_name']);
if (!is_file($path)) {
    http_response_code(404);
    exit('File missing');
}
$inline = in_array($d['mime'], ['image/webp', 'image/jpeg', 'image/png', 'image/gif', 'application/pdf'], true);
$ext = pathinfo($path, PATHINFO_EXTENSION);
$label = preg_replace('/[^A-Za-z0-9_-]/', '_', $d['doc_type']) . '_' . (int) $d['user_id'] . '.' . $ext;
if ($isAdmin && !$isOwner) {
    write_audit_log($conn, 'staff_doc.view', "doc={$id} user={$d['user_id']} type={$d['doc_type']}", 'user', (string) $d['user_id']);
}
while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: ' . ($inline ? $d['mime'] : 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $label . '"');
header('X-Content-Type-Options: nosniff');
if ($d['mime'] !== 'application/pdf') { // Chrome will not show PDFs under a sandbox policy; PDFs with scripts are refused at upload
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
}
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
readfile($path);
