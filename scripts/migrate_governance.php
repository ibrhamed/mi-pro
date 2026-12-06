<?php
declare(strict_types=1);

/**
 * MI PRO — Safe Additive Governance Migration (Zero Data Loss)
 */

$root = dirname(__DIR__);
require_once $root . '/src/Database.php';

use MiPro\Database;

$config = require $root . '/config/config.php';
$pdo = Database::connect($config['db']);

// 1. Apply schema.sql (CREATE TABLE IF NOT EXISTS)
$schemaSql = (string)file_get_contents($root . '/database/schema.sql');
$schemaSql = preg_replace('/^\s*--.*$/m', '', $schemaSql) ?? $schemaSql;
foreach (array_filter(array_map('trim', explode(';', $schemaSql))) as $sql) {
    if ($sql !== '') {
        $pdo->exec($sql);
    }
}

$addCol = static function (PDO $pdo, string $table, string $col, string $sql): void {
    $exists = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE '{$col}'")->fetch();
    if (!$exists) {
        $pdo->exec($sql);
        echo "MIGRATED: Added {$table}.{$col}\n";
    }
};

// 2. users.role (RBAC)
$addCol($pdo, 'users', 'role', "ALTER TABLE users ADD COLUMN role ENUM('admin','engineer','reviewer','approver','finance') NOT NULL DEFAULT 'engineer' AFTER password_hash");
$pdo->exec("UPDATE users SET role = 'admin' WHERE username = 'admin'");

// 3. work_orders financial & contract-binding fields
$addCol($pdo, 'work_orders', 'price_year', "ALTER TABLE work_orders ADD COLUMN price_year SMALLINT UNSIGNED NOT NULL DEFAULT 2026 AFTER contract_no");
$addCol($pdo, 'work_orders', 'price_list_ref', "ALTER TABLE work_orders ADD COLUMN price_list_ref VARCHAR(120) NOT NULL DEFAULT 'العقد الموحد 2026' AFTER price_year");
$addCol($pdo, 'work_orders', 'vat_rate', "ALTER TABLE work_orders ADD COLUMN vat_rate DECIMAL(5,2) NOT NULL DEFAULT 15.00 AFTER consultant_total");
$addCol($pdo, 'work_orders', 'deduction_amount', "ALTER TABLE work_orders ADD COLUMN deduction_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER vat_rate");

// 4. wo_boq_items verification states & nullable prices (Principle 4 & 5)
$addCol($pdo, 'wo_boq_items', 'verification_state', "ALTER TABLE wo_boq_items ADD COLUMN verification_state ENUM('auto_extracted','user_reviewed','approved_locked') NOT NULL DEFAULT 'user_reviewed' AFTER source");
$addCol($pdo, 'wo_boq_items', 'rule_version', "ALTER TABLE wo_boq_items ADD COLUMN rule_version VARCHAR(32) NOT NULL DEFAULT 'MI-PRO-ENG-2026.1' AFTER verification_state");
$addCol($pdo, 'wo_boq_items', 'source_ref', "ALTER TABLE wo_boq_items ADD COLUMN source_ref VARCHAR(180) NULL DEFAULT NULL AFTER rule_version");
$addCol($pdo, 'wo_boq_items', 'verified_by', "ALTER TABLE wo_boq_items ADD COLUMN verified_by INT UNSIGNED NULL DEFAULT NULL AFTER source_ref");
$addCol($pdo, 'wo_boq_items', 'verified_at', "ALTER TABLE wo_boq_items ADD COLUMN verified_at TIMESTAMP NULL DEFAULT NULL AFTER verified_by");
$pdo->exec("ALTER TABLE wo_boq_items MODIFY COLUMN contractor_unit_price DECIMAL(14,2) NULL DEFAULT NULL");
$pdo->exec("ALTER TABLE wo_boq_items MODIFY COLUMN consultant_unit_price DECIMAL(14,2) NULL DEFAULT NULL");

$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
echo "=== GOVERNANCE MIGRATION COMPLETE: " . count($tables) . " tables active in mi_pro ===\n";
