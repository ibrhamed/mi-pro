<?php
declare(strict_types=1);

/**
 * MI PRO v3 Additive Schema Migration (Stage 2 & Stage 4):
 * - wo_boq_items.price_source ('contract' | 'external_supplier') — G-154 / non-SEC price labeling
 * - work_orders.lv_allowance_m (5.00..6.00m per-order configurable LV splice allowance — K-08)
 * - work_orders.operational_stage, stage_updated_at, stage_owner (12-stage operational tracker)
 * - wo_financial_lifecycle.payment_evidence_ref (strict SEC payment evidence before 'collected')
 *
 * Strictly additive & idempotent. Safe to run multiple times.
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\Database;
use MiPro\RuleRegistry;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);

$addColumnIfMissing = static function (PDO $pdo, string $table, string $col, string $definition): bool {
    $cols = array_column($pdo->query("DESCRIBE `{$table}`")->fetchAll(), 'Field');
    if (in_array($col, $cols, true)) {
        return false;
    }
    $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$definition}");
    return true;
};

$added = [];

if ($addColumnIfMissing($pdo, 'wo_boq_items', 'price_source', "ENUM('contract','external_supplier') NOT NULL DEFAULT 'contract' AFTER source")) {
    $added[] = 'wo_boq_items.price_source';
}

if ($addColumnIfMissing($pdo, 'work_orders', 'lv_allowance_m', "DECIMAL(4,2) NOT NULL DEFAULT 5.00 AFTER deduction_amount")) {
    $added[] = 'work_orders.lv_allowance_m';
}

if ($addColumnIfMissing($pdo, 'work_orders', 'operational_stage', "VARCHAR(40) NOT NULL DEFAULT 'prep_boq' AFTER status")) {
    $added[] = 'work_orders.operational_stage';
}

if ($addColumnIfMissing($pdo, 'work_orders', 'stage_updated_at', "TIMESTAMP NULL DEFAULT NULL AFTER operational_stage")) {
    $added[] = 'work_orders.stage_updated_at';
}

if ($addColumnIfMissing($pdo, 'work_orders', 'stage_owner', "VARCHAR(120) NULL DEFAULT NULL AFTER stage_updated_at")) {
    $added[] = 'work_orders.stage_owner';
}

if ($addColumnIfMissing($pdo, 'wo_financial_lifecycle', 'payment_evidence_ref', "VARCHAR(255) NULL DEFAULT NULL AFTER collection_date")) {
    $added[] = 'wo_financial_lifecycle.payment_evidence_ref';
}

// Backfill external_supplier on any existing manual non-catalog priced BOQ item
$pdo->exec("
    UPDATE wo_boq_items
    SET price_source = 'external_supplier'
    WHERE contract_item_id IS NULL
      AND contractor_unit_price IS NOT NULL
      AND contractor_unit_price > 0
      AND price_source = 'contract'
");

// Backfill operational_stage intelligently for existing work orders (only where still default)
$pdo->exec("
    UPDATE work_orders w
    LEFT JOIN wo_financial_lifecycle l ON l.work_order_id = w.id
    SET w.operational_stage = CASE
        WHEN l.collection_status = 'collected' THEN 'collected'
        WHEN l.collection_status IN ('invoiced','partially_collected') THEN 'extract_invoiced'
        WHEN l.collection_status = 'certified' THEN 'cert_300'
        WHEN w.status = 'approved' THEN 'approved_draft'
        ELSE 'prep_boq'
    END
    WHERE w.stage_updated_at IS NULL
");

// Sync canonical rules (including V-35, G-154, K-08)
$reg = new RuleRegistry($pdo);
$reg->ensureSeeded();

echo "MIGRATION 002 OK: added=" . ($added === [] ? 'none (already applied)' : implode(', ', $added)) . "\n";
