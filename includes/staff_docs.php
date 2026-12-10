<?php
/**
 * Staff registration documents.
 *
 * Files are kept in storage/staff_docs/<user_id>/ (web access denied by storage/.htaccess) and are only
 * served through doc_file.php after a login check — Aadhaar / bank documents are never public URLs.
 * Self-registered staff must upload all required documents within STAFF_DOCS_HOURS of registering;
 * after that the staff panel is locked to the documents page until everything is uploaded.
 */

const STAFF_DOCS_HOURS = 72;
const STAFF_DOC_MAX_BYTES = 10485760; // 10 MB

/** type => [label, hint, accepts documents (pdf/doc) as well as images] */
function staff_doc_types(): array
{
    return [
        'photo' => ['Passport-size photo', 'Clear face photo', false],
        'aadhaar_front' => ['Aadhaar card — front', 'Photo or PDF', true],
        'aadhaar_back' => ['Aadhaar card — back', 'Photo or PDF', true],
        'bank' => ['Bank passbook / cancelled cheque', 'Page showing name, account no. and IFSC', true],
        'resume' => ['Resume / CV', 'PDF, Word or photo', true],
    ];
}

/** Profile details that must be filled after registering (same 72-hour deadline as documents). */
function staff_profile_required(): array
{
    return [
        'dob' => 'Date of birth',
        'address' => 'Full address',
        'city' => 'City / village',
        'emergency' => 'Emergency contact',
        'bank' => 'Bank account details',
    ];
}

function staff_profile_missing(?array $p): array
{
    if (!$p) {
        return [];
    }
    $m = [];
    if (empty($p['dob'])) {
        $m[] = 'dob';
    }
    if (trim((string) ($p['address'] ?? '')) === '') {
        $m[] = 'address';
    }
    if (trim((string) ($p['city'] ?? '')) === '') {
        $m[] = 'city';
    }
    if (trim((string) ($p['emergency_name'] ?? '')) === '' || trim((string) ($p['emergency_phone'] ?? '')) === '') {
        $m[] = 'emergency';
    }
    if (empty($p['bank_account_enc']) || empty($p['bank_ifsc'])) {
        $m[] = 'bank';
    }

    return $m;
}

function registration_ready(mysqli $conn): bool
{
    static $ok = null;

    return $ok ??= (function () use ($conn): bool {
        $r = @$conn->query("SHOW TABLES LIKE 'staff_documents'");

        return $r && $r->num_rows > 0;
    })();
}

function registration_open(mysqli $conn): bool
{
    if (!registration_ready($conn) || !db_column_exists($conn, 'settings', 'registration_open')) {
        return false;
    }
    $r = $conn->query('SELECT registration_open FROM settings LIMIT 1');
    $row = $r ? $r->fetch_row() : null;

    return $row === null || (int) $row[0] === 1;
}

function staff_docs_dir(int $userId): string
{
    $d = APP_STORAGE . '/staff_docs/' . $userId;
    if (!is_dir($d)) {
        @mkdir($d, 0770, true);
    }
    if (function_exists('app_ensure_storage')) {
        app_ensure_storage(); // makes sure storage/.htaccess (deny all) exists
    }

    return $d;
}

/**
 * Validate + store one uploaded file. Images are re-encoded to WebP (strips anything hidden in them);
 * PDF / Word files are checked by their real content, not the name.
 * @return array{0:?array,1:string} [meta|null, error]
 */
function staff_doc_store_upload(array $file, int $userId, string $type): array
{
    $types = staff_doc_types();
    $types['medical'] = ['Medical certificate', 'Photo or PDF', true]; // penalty claims
    if (!isset($types[$type])) {
        return [null, 'Unknown document type.'];
    }
    $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || (int) ($file['size'] ?? 0) > STAFF_DOC_MAX_BYTES) {
        return [null, 'File is too big (max 10 MB).'];
    }
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
        return [null, 'Upload failed. Please try again.'];
    }
    $tmp = (string) $file['tmp_name'];
    $mime = function_exists('finfo_open') ? (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $tmp) : '';
    $dir = staff_docs_dir($userId);
    $prefix = $type . '_' . $userId;
    $orig = mb_substr(preg_replace('/[^\pL\pN ._()-]+/u', '_', basename((string) ($file['name'] ?? 'file'))), 0, 200);

    if (str_starts_with($mime, 'image/')) {
        $name = image_store_upload($file, $dir, $prefix, STAFF_DOC_MAX_BYTES);
        if ($name === null) {
            return [null, 'This photo could not be read. Please take the photo again (JPG / PNG).'];
        }
        $out = $dir . '/' . $name;

        $om = function_exists('finfo_open') ? (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $out) : 'image/webp';

        return [['file' => $name, 'mime' => $om ?: 'image/webp', 'size' => (int) filesize($out), 'orig' => $orig], ''];
    }
    if (!$types[$type][2]) {
        return [null, 'Please upload a photo (JPG / PNG).'];
    }
    $head = (string) file_get_contents($tmp, false, null, 0, 8);
    $ext = null;
    if (str_starts_with($head, '%PDF-')) {
        $ext = 'pdf';
        $mime = 'application/pdf';
    } elseif (str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") && $type === 'resume') {
        $ext = 'doc';
        $mime = 'application/msword';
    } elseif (str_starts_with($head, "PK\x03\x04") && $type === 'resume' && class_exists('ZipArchive')) {
        $z = new ZipArchive();
        if ($z->open($tmp) === true) {
            if ($z->locateName('word/document.xml') !== false && $z->locateName('word/vbaProject.bin') === false) {
                $ext = 'docx';
                $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
            }
            $z->close();
        }
    }
    if ($ext === null) {
        return [null, $type === 'resume' ? 'Resume must be PDF, Word (.doc/.docx) or a photo.' : 'Please upload a photo or a PDF.'];
    }
    if ($ext === 'pdf' && preg_match('/\/JavaScript|\/JS\s|\/Launch|\/EmbeddedFile/', (string) file_get_contents($tmp, false, null, 0, 4194304))) {
        return [null, 'This PDF contains scripts or attachments and cannot be accepted. Please save it again as a plain PDF or upload a photo.'];
    }
    $name = $prefix . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file($tmp, $dir . '/' . $name)) {
        return [null, 'Could not save the file. Please try again.'];
    }
    @chmod($dir . '/' . $name, 0640);

    return [['file' => $name, 'mime' => $mime, 'size' => (int) filesize($dir . '/' . $name), 'orig' => $orig], ''];
}

/** Store an upload as the current document of that type (the older file is deleted). */
function staff_doc_save(mysqli $conn, int $userId, int $companyId, string $type, array $file): string
{
    [$meta, $err] = staff_doc_store_upload($file, $userId, $type);
    if (!$meta) {
        return $err;
    }
    $st = $conn->prepare("SELECT id, file_name FROM staff_documents WHERE user_id = ? AND doc_type = ? AND status <> 'replaced'");
    $st->bind_param('is', $userId, $type);
    $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $old) {
        @unlink(staff_docs_dir($userId) . '/' . basename($old['file_name']));
        $conn->query("UPDATE staff_documents SET status = 'replaced' WHERE id = " . (int) $old['id']);
    }
    $st->close();
    $now = date('Y-m-d H:i:s');
    $st = $conn->prepare("INSERT INTO staff_documents (user_id, company_id, doc_type, file_name, original_name, mime, size_bytes, status, uploaded_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'uploaded', ?)");
    $st->bind_param('iissssis', $userId, $companyId, $type, $meta['file'], $meta['orig'], $meta['mime'], $meta['size'], $now);
    $st->execute();
    $st->close();
    write_audit_log($conn, 'staff_doc.upload', "user={$userId} type={$type}", 'user', (string) $userId);

    return '';
}

/** Current (not replaced) documents of a user, keyed by type. */
function staff_docs_list(mysqli $conn, int $userId): array
{
    $out = [];
    if (!registration_ready($conn)) {
        return $out;
    }
    $st = $conn->prepare("SELECT * FROM staff_documents WHERE user_id = ? AND status <> 'replaced' ORDER BY id");
    $st->bind_param('i', $userId);
    $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
        $out[$d['doc_type']] = $d;
    }
    $st->close();

    return $out;
}

/**
 * Make sure a staff member has a profile row (staff added by the admin have none yet).
 * $required = ask for documents/details with a fresh 72-hour deadline from now.
 */
function staff_profile_ensure(mysqli $conn, int $userId, int $companyId, bool $required = false): void
{
    if (!registration_ready($conn)) {
        return;
    }
    $now = date('Y-m-d H:i:s');
    $due = date('Y-m-d H:i:s', time() + STAFF_DOCS_HOURS * 3600);
    $req = $required ? 1 : 0;
    $st = $conn->prepare("INSERT IGNORE INTO staff_profiles (user_id, company_id, source, reg_status, registered_at, docs_required, docs_due_at) VALUES (?, ?, 'admin', 'approved', ?, ?, ?)");
    $st->bind_param('iisis', $userId, $companyId, $now, $req, $due);
    $st->execute();
    $st->close();
}

/** Ask a person for documents/details: required again, deadline never earlier than 72 hours from now. */
function staff_docs_request(mysqli $conn, int $userId, int $companyId): string
{
    staff_profile_ensure($conn, $userId, $companyId, true);
    $due = date('Y-m-d H:i:s', time() + STAFF_DOCS_HOURS * 3600);
    $st = $conn->prepare('UPDATE staff_profiles SET docs_required = 1, docs_due_at = GREATEST(COALESCE(docs_due_at, ?), ?) WHERE user_id = ?');
    $st->bind_param('ssi', $due, $due, $userId);
    $st->execute();
    $st->close();

    return $due;
}

function staff_profile(mysqli $conn, int $userId): ?array
{
    if (!registration_ready($conn)) {
        return null;
    }
    $st = $conn->prepare('SELECT * FROM staff_profiles WHERE user_id = ?');
    $st->bind_param('i', $userId);
    $st->execute();
    $p = $st->get_result()->fetch_assoc() ?: null;
    $st->close();

    return $p;
}

/**
 * Status of a user: missing (or rejected) documents, missing profile details, and the deadline.
 * @return array{required:bool,missing:array,docs:array,due_ts:int,overdue:bool,hours_left:int,profile:?array}
 */
function staff_docs_state(mysqli $conn, int $userId): array
{
    $p = staff_profile($conn, $userId);
    $s = ['required' => false, 'missing' => [], 'missing_details' => [], 'pending' => 0, 'docs' => [], 'due_ts' => 0, 'overdue' => false, 'hours_left' => 0, 'profile' => $p];
    if (!$p || (int) $p['docs_required'] !== 1) {
        return $s;
    }
    $docs = staff_docs_list($conn, $userId);
    $s['docs'] = $docs;
    $s['required'] = true;
    foreach (array_keys(staff_doc_types()) as $t) {
        if (!isset($docs[$t]) || $docs[$t]['status'] === 'rejected') {
            $s['missing'][] = $t;
        }
    }
    $s['missing_details'] = staff_profile_missing($p);
    $s['pending'] = count($s['missing']) + count($s['missing_details']);
    $s['due_ts'] = strtotime((string) ($p['docs_due_at'] ?: $p['registered_at'])) ?: time();
    $s['overdue'] = $s['pending'] > 0 && time() > $s['due_ts'];
    $s['hours_left'] = max(0, (int) ceil(($s['due_ts'] - time()) / 3600));

    return $s;
}

/** Staff pages: after the 72-hour deadline with documents missing, only the documents page opens. */
function staff_docs_enforce(mysqli $conn): void
{
    if (($_SESSION['role'] ?? '') !== 'staff' || !empty($_SESSION['impersonator_id']) || !registration_ready($conn)) {
        return;
    }
    $page = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (in_array($page, ['staff_documents.php', 'doc_file.php', 'logout.php', 'staff_password.php'], true)) {
        return;
    }
    $s = staff_docs_state($conn, (int) $_SESSION['user_id']);
    if ($s['overdue']) {
        header('Location: staff_documents.php?locked=1');
        exit();
    }
}

function staff_doc_human_size(int $b): string
{
    return $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : max(1, (int) round($b / 1024)) . ' KB';
}
