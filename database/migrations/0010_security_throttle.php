<?php
/** Attempt counters for brute-force / bot protection (login, OTP, captcha). */
return function (mysqli $conn, MigrationHelper $m): void {
    $m->exec("CREATE TABLE IF NOT EXISTS security_throttle (
        id INT AUTO_INCREMENT PRIMARY KEY,
        tkey CHAR(64) NOT NULL,
        label VARCHAR(60) NOT NULL DEFAULT '',
        hits INT NOT NULL DEFAULT 0,
        window_start DATETIME NOT NULL,
        locked_until DATETIME NULL,
        UNIQUE KEY uq_key (tkey)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
