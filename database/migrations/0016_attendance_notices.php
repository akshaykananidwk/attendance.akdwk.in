<?php
/** Records WhatsApp attendance notices (e.g. "not punched in yet" reminder) so each is sent once per day. */
return function (mysqli $conn, MigrationHelper $m): void {
    $m->exec("CREATE TABLE IF NOT EXISTS attendance_notices (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        company_id INT NOT NULL DEFAULT 0,
        notice_date DATE NOT NULL,
        notice_type VARCHAR(30) NOT NULL,
        sent_at DATETIME NOT NULL,
        UNIQUE KEY uq_notice (user_id, notice_date, notice_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
