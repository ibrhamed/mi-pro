<?php
declare(strict_types=1);

/**
 * MI PRO Migration 004 — wo_materials.unit_cost becomes NULLable (FIX_PLAN P0-4 follow-up).
 * A material whose source file carries no cost must be stored as NULL ("ناقصة"), never a fake 0.00.
 *
 * Schema-only and idempotent: existing values are NOT changed (no bulk data edit).
 * Usage:  php database/migrations/004_materials_cost_nullable.php --dry-run   (prints the plan, writes nothing)
 *         php database/migrations/004_materials_cost_nullable.php             (applies)
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\Database;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);

$col = $pdo->query("SHOW COLUMNS FROM `wo_materials` LIKE 'unit_cost'")->fetch();
if (!is_array($col)) {
    fwrite(STDERR, "wo_materials.unit_cost not found — aborting.\n");
    exit(1);
}
$isNullable = strtoupper((string)$col['Null']) === 'YES';
$rows = (int)$pdo->query('SELECT COUNT(*) FROM wo_materials')->fetchColumn();
$zeroCost = (int)$pdo->query('SELECT COUNT(*) FROM wo_materials WHERE unit_cost = 0')->fetchColumn();

echo "DB={$config['db']['name']} | wo_materials rows={$rows} | unit_cost: type={$col['Type']} null={$col['Null']} default=" . var_export($col['Default'], true) . " | rows with cost 0.00 (left unchanged)={$zeroCost}\n";

if ($isNullable) {
    echo "MIGRATION 004: already applied — nothing to do.\n";
    exit(0);
}
$sql = 'ALTER TABLE `wo_materials` MODIFY `unit_cost` DECIMAL(14,2) NULL DEFAULT NULL';
if ($dryRun) {
    echo "DRY-RUN: would execute: {$sql}\n";
    exit(0);
}
$pdo->exec($sql); // MySQL DDL is atomic per statement (implicit commit)
$after = $pdo->query("SHOW COLUMNS FROM `wo_materials` LIKE 'unit_cost'")->fetch();
$rowsAfter = (int)$pdo->query('SELECT COUNT(*) FROM wo_materials')->fetchColumn();
if (strtoupper((string)$after['Null']) !== 'YES' || $rowsAfter !== $rows) {
    fwrite(STDERR, "MIGRATION 004 verification FAILED (null={$after['Null']}, rows {$rows}->{$rowsAfter}).\n");
    exit(2);
}
echo "MIGRATION 004 OK: unit_cost is now NULLable; {$rowsAfter} rows untouched.\n";
