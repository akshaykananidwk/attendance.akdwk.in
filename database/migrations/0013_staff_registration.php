<?php
/**
 * Staff self-registration: applicants fill a form, upload documents (72-hour deadline),
 * admin approves and sets salary. Applicants use role 'applicant' until approved, so they never
 * appear in salary, attendance or payment lists.
 */
return function (mysqli $conn, MigrationHelper $m): void {
    $r = $conn->query("SHOW COLUMNS FROM users LIKE 'role'");
    $col = $r ? $r->fetch_assoc() : null;
    if ($col && str_starts_with(strtolower((string) $col['Type']), 'enum(') && !str_contains((string) $col['Type'], "'applicant'")) {
        $m->exec("ALTER TABLE users MODIFY role ENUM('admin','manager','hr','staff','auditor','applicant') DEFAULT 'staff'");
    }

    $m->exec("CREATE TABLE IF NOT EXISTS staff_profiles (
        user_id INT PRIMARY KEY,
        company_id INT NOT NULL DEFAULT 0,
        source VARCHAR(20) NOT NULL DEFAULT 'self',
        reg_status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
        registered_at DATETIME NOT NULL,
        docs_required TINYINT(1) NOT NULL DEFAULT 1,
        docs_due_at DATETIME NULL,
        gender VARCHAR(10) NULL,
        dob DATE NULL,
        email VARCHAR(120) NULL,
        alt_phone VARCHAR(20) NULL,
        address VARCHAR(300) NULL,
        city VARCHAR(80) NULL,
        qualification VARCHAR(120) NULL,
        experience VARCHAR(300) NULL,
        preferred_branch_id INT NULL,
        expected_join DATE NULL,
        has_bike TINYINT(1) NOT NULL DEFAULT 0,
        emergency_name VARCHAR(100) NULL,
        emergency_phone VARCHAR(20) NULL,
        bank_holder VARCHAR(100) NULL,
        bank_name VARCHAR(100) NULL,
        bank_ifsc VARCHAR(11) NULL,
        bank_account_enc TEXT NULL,
        bank_account_last4 VARCHAR(4) NULL,
        reject_reason VARCHAR(255) NULL,
        approved_at DATETIME NULL,
        approved_by INT NULL,
        KEY idx_company_status (company_id, reg_status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $m->exec("CREATE TABLE IF NOT EXISTS staff_documents (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        company_id INT NOT NULL DEFAULT 0,
        doc_type VARCHAR(30) NOT NULL,
        file_name VARCHAR(120) NOT NULL,
        original_name VARCHAR(200) NULL,
        mime VARCHAR(80) NOT NULL,
        size_bytes INT NOT NULL DEFAULT 0,
        status ENUM('uploaded','approved','rejected','replaced') NOT NULL DEFAULT 'uploaded',
        admin_note VARCHAR(255) NULL,
        uploaded_at DATETIME NOT NULL,
        reviewed_by INT NULL,
        reviewed_at DATETIME NULL,
        KEY idx_user_type (user_id, doc_type, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $m->addColumn('settings', 'registration_open', 'TINYINT(1) NOT NULL DEFAULT 1');
};
