<?php
/** Cost & break-even report settings: office closed days, office hours, extra monthly bills, profit %. */
return function (mysqli $conn, MigrationHelper $m): void {
    $m->addColumn('settings', 'business_costs', 'TEXT NULL');
};
