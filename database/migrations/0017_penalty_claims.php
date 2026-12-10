<?php
/** Staff can claim against an automatic penalty (medical certificate / reason); admin approves or rejects. */
return function (mysqli $conn, MigrationHelper $m): void {
    $m->exec("CREATE TABLE IF NOT EXISTS penalty_claims (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        company_id INT NOT NULL DEFAULT 0,
        claim_date DATE NOT NULL,
        claim_type ENUM('medical','other') NOT NULL DEFAULT 'medical',
        reason VARCHAR(500) NOT NULL,
        file_name VARCHAR(120) NULL,
        original_name VARCHAR(200) NULL,
        mime VARCHAR(80) NULL,
        status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
        penalty_days DECIMAL(5,2) NOT NULL DEFAULT 0,
        admin_note VARCHAR(255) NULL,
        created_at DATETIME NOT NULL,
        reviewed_by INT NULL,
        reviewed_at DATETIME NULL,
        KEY idx_user_date (user_id, claim_date),
        KEY idx_company_status (company_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
