<?php
declare(strict_types=1);

/**
 * MI PRO Migration 029 — batch 8 (owner approved steps 1-4 of docs/DB_ARCHITECTURE_AUDIT_2026-12-08.md §8). Schema only:
 *  1. wo_version_items: the lines of every approved BOQ version (م-2) — filled by the approval itself
 *     (WorkOrderRepository::changeStatus → TrenchCalcEngine::recordApprovedVersion), in the same transaction. Each line
 *     keeps its row id and catalog id, so the approved lines can be read back exactly after a new revision.
 *  2. wo_versions: one row per (work_order_id, version_no) (م-3).
 *  3. wo_materials.planned_qty (+ wo_materials_archive): the UDS estimate quantity, no longer written as disbursed (م-5).
 * No data row is changed. --dry-run writes nothing (DDL cannot be rolled back, so it only reports the plan).
 * Writes docs/reports/migration029_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/029_version_items_planned_qty.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M029_REASON = 'تدقيق قاعدة البيانات 2026-12-08 §8 (م-2، م-3، م-5): بنود النسخة المعتمدة + الكمية المخططة';

$schema = [];
try {
    $has = static fn(string $sql): bool => (bool)$pdo->query($sql)->fetch();
    if (!$has("SHOW TABLES LIKE 'wo_version_items'")) {
        $schema['wo_version_items'] = 'CREATE TABLE wo_version_items (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            version_id INT UNSIGNED NOT NULL,
            boq_item_id INT UNSIGNED NULL COMMENT \'wo_boq_items.id of the line when it was approved\',
            contract_item_id INT UNSIGNED NULL,
            item_code VARCHAR(40) NOT NULL,
            description VARCHAR(500) NOT NULL,
            unit VARCHAR(40) NOT NULL,
            quantity DECIMAL(14,3) NOT NULL,
            contractor_unit_price DECIMAL(14,2) NULL,
            consultant_unit_price DECIMAL(14,2) NULL,
            contractor_line_total DECIMAL(14,2) NOT NULL,
            consultant_line_total DECIMAL(14,2) NOT NULL,
            source VARCHAR(20) NOT NULL,
            source_ref VARCHAR(180) NULL,
            rule_version VARCHAR(32) NOT NULL,
            KEY idx_wo_version_items_version (version_id),
            CONSTRAINT fk_wo_version_items_version FOREIGN KEY (version_id) REFERENCES wo_versions (id)
                ON UPDATE CASCADE ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    }
    if (!$has("SHOW INDEX FROM wo_versions WHERE Key_name = 'uq_wo_versions_order_version'")) {
        $dup = (int)$pdo->query('SELECT COUNT(*) FROM (SELECT 1 FROM wo_versions GROUP BY work_order_id, version_no HAVING COUNT(*) > 1) d')->fetchColumn();
        if ($dup > 0) {
            throw new RuntimeException("wo_versions has {$dup} duplicated (work_order_id, version_no) — nothing written.");
        }
        $schema['wo_versions.uq_wo_versions_order_version'] = 'ALTER TABLE wo_versions ADD UNIQUE KEY uq_wo_versions_order_version (work_order_id, version_no)';
    }
    foreach (['wo_materials', 'wo_materials_archive'] as $table) {
        if (!$has("SHOW TABLES LIKE '{$table}'")) {
            throw new RuntimeException("{$table} is missing (migration 017 first) — nothing written.");
        }
        if (!$has("SHOW COLUMNS FROM {$table} LIKE 'planned_qty'")) {
            $schema["{$table}.planned_qty"] = "ALTER TABLE {$table} ADD COLUMN planned_qty DECIMAL(14,3) NULL DEFAULT NULL AFTER net_qty";
        }
    }
    if (!$dryRun && $schema !== []) {
        foreach ($schema as $sql) {
            $pdo->exec($sql);
        }
        (new AuditLogger($pdo))->log(null, 'data.migration_029', null, 'system', null, ['schema' => array_keys($schema)], M029_REASON);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'MIGRATION 029 FAILED: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$L = ['# Migration 029 — بنود النسخة المعتمدة + مفتاح فريد للنسخة + الكمية المخططة للمواد', '',
    '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (ولا كتابة)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
    '- الجداول/الأعمدة/المفاتيح: ' . ($schema === [] ? 'موجودة من قبل' : implode('، ', array_keys($schema))),
    '- مفيش أي تغيير في صفوف البيانات.'];
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration029', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
// an idempotency re-run (nothing changed) keeps the report of the run that did the work
if (!($schema === [] && is_file($reportFile))) {
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (nothing written)' : 'APPLIED') . " MIGRATION 029 on DB={$dbName}: changed=" . count($schema) . "\n";
echo 'report: ' . $reportFile . "\n";
