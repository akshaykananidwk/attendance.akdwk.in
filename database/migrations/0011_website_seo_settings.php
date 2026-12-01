<?php
/** Website launch settings: Google Analytics 4, Search Console verification, Cloudflare Turnstile, SEO description. */
return function (mysqli $conn, MigrationHelper $m): void {
    $m->addColumn('settings', 'ga4_id', "VARCHAR(20) NOT NULL DEFAULT ''");
    $m->addColumn('settings', 'gsc_verification', "VARCHAR(120) NOT NULL DEFAULT ''");
    $m->addColumn('settings', 'turnstile_site_key', "VARCHAR(100) NOT NULL DEFAULT ''");
    $m->addColumn('settings', 'turnstile_secret_enc', 'TEXT NULL');
    $m->addColumn('settings', 'site_description', 'VARCHAR(300) NULL');
};
