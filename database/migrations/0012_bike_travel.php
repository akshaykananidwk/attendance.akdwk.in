<?php
/** Bike / travel allowance: per-staff ₹ per km, trips with GPS route, monthly amount added to salary. */
return function (mysqli $conn, MigrationHelper $m): void {
    $m->addColumn('users', 'travel_enabled', 'TINYINT(1) NOT NULL DEFAULT 0');
    $m->addColumn('users', 'travel_rate_per_km', 'DECIMAL(8,2) NOT NULL DEFAULT 0.00');

    $m->exec("CREATE TABLE IF NOT EXISTS travel_trips (
        id INT AUTO_INCREMENT PRIMARY KEY,
        company_id INT NOT NULL DEFAULT 0,
        user_id INT NOT NULL,
        trip_date DATE NOT NULL,
        destination VARCHAR(255) NOT NULL,
        status ENUM('active','completed','rejected','cancelled') NOT NULL DEFAULT 'active',
        started_at DATETIME NOT NULL,
        ended_at DATETIME NULL,
        start_lat DECIMAL(10,7) NULL, start_lng DECIMAL(10,7) NULL,
        end_lat DECIMAL(10,7) NULL, end_lng DECIMAL(10,7) NULL,
        odometer_start INT NULL, odometer_end INT NULL,
        gps_km DECIMAL(9,3) NOT NULL DEFAULT 0,
        final_km DECIMAL(9,2) NOT NULL DEFAULT 0,
        rate_per_km DECIMAL(8,2) NOT NULL DEFAULT 0,
        amount DECIMAL(10,2) NOT NULL DEFAULT 0,
        point_count INT NOT NULL DEFAULT 0,
        end_note VARCHAR(255) NULL,
        admin_note VARCHAR(255) NULL,
        adjusted_by INT NULL,
        auto_closed TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_user_date (user_id, trip_date),
        KEY idx_company_status (company_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $m->exec("CREATE TABLE IF NOT EXISTS travel_points (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        trip_id INT NOT NULL,
        lat DECIMAL(10,7) NOT NULL,
        lng DECIMAL(10,7) NOT NULL,
        accuracy SMALLINT NULL,
        recorded_at DATETIME NOT NULL,
        KEY idx_trip_time (trip_id, recorded_at),
        UNIQUE KEY uq_point (trip_id, recorded_at, lat, lng)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
