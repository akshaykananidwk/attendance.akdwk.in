<?php
/** Per-user language, office rules (editable, translated) and who accepted which version of the rules. */
return function (mysqli $conn, MigrationHelper $m): void {
    $m->addColumn('users', 'lang', 'VARCHAR(5) NULL');
    $m->addColumn('settings', 'office_rules', 'MEDIUMTEXT NULL');
    $m->exec("CREATE TABLE IF NOT EXISTS policy_acceptances (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        company_id INT NOT NULL DEFAULT 0,
        version CHAR(12) NOT NULL,
        lang VARCHAR(5) NOT NULL DEFAULT 'en',
        accepted_at DATETIME NOT NULL,
        ip VARCHAR(45) NULL,
        UNIQUE KEY uq_user_version (user_id, version)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
