<?php
declare(strict_types=1);

/**
 * MI PRO Migration 009 — Phase 1 step 2: work-order key = (wo_number, wo_type, contract_no), as in أولاب (OLAP).
 * One OLAP work-order number can carry several jobs (e.g. 801 meter + 802 network, 444 contractor + 915 consultant),
 * so the UNIQUE index on wo_number alone is replaced by a UNIQUE index on the three columns (+ a plain index on the
 * number for lookups). Schema only — no row is changed. DDL auto-commits, so --dry-run only checks and reports.
 * Usage: php database/migrations/009_work_order_composite_key.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\Database;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);

$idx = array_column($pdo->query('SHOW INDEX FROM work_orders')->fetchAll(PDO::FETCH_ASSOC), 'Key_name');
$hasOld = in_array('uq_work_orders_wo_number', $idx, true);
$hasNew = in_array('uq_work_orders_key', $idx, true);
$dups = (int)$pdo->query('SELECT COUNT(*) FROM (SELECT 1 FROM work_orders GROUP BY wo_number, wo_type, contract_no HAVING COUNT(*) > 1) d')->fetchColumn();
if ($dups > 0) {
    fwrite(STDERR, "{$dups} duplicate (number, type, contract) groups — aborting.\n");
    exit(1);
}
$sql = [];
if (!$hasNew) {
    $sql[] = 'ALTER TABLE work_orders ADD UNIQUE KEY uq_work_orders_key (wo_number, wo_type, contract_no)';
}
if ($hasOld) {
    $sql[] = 'ALTER TABLE work_orders DROP INDEX uq_work_orders_wo_number';
}
if (!in_array('idx_work_orders_wo_number', $idx, true)) {
    $sql[] = 'ALTER TABLE work_orders ADD KEY idx_work_orders_wo_number (wo_number)';
}
foreach ($sql as $q) {
    echo ($dryRun ? 'WOULD RUN: ' : 'RUN: ') . $q . "\n";
    if (!$dryRun) {
        $pdo->exec($q);
    }
}
echo ($dryRun ? 'DRY-RUN' : 'APPLIED') . " MIGRATION 009 on DB={$config['db']['name']}: " . ($sql === [] ? 'already applied' : count($sql) . ' statement(s)') . "\n";
