<?php
declare(strict_types=1);

/**
 * MI PRO Migration 022 — DB-1 Step 1: create `material_item_links` table (utf8mb4_unicode_ci)
 * and seed the 16 existing SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP constants as active links
 * (zero behavior change). Idempotent: safe to re-run.
 *
 * Usage: php database/migrations/022_material_item_links.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\Database;
use MiPro\SmartSuggestionEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);

$ddl = <<<'SQL'
CREATE TABLE IF NOT EXISTS material_item_links (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    material_code VARCHAR(32) NOT NULL,
    material_desc VARCHAR(255) NOT NULL DEFAULT '',
    price_year SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = all years, 2021, or 2026',
    relation VARCHAR(64) NOT NULL DEFAULT 'تمديد',
    item_code VARCHAR(32) NOT NULL DEFAULT '',
    item_desc VARCHAR(255) NOT NULL DEFAULT '',
    unit VARCHAR(32) NOT NULL DEFAULT '',
    price DECIMAL(12,2) NULL DEFAULT NULL,
    qty_basis VARCHAR(64) NOT NULL DEFAULT '',
    qty_multiplier DECIMAL(10,4) NOT NULL DEFAULT 1.0000,
    exclude_wo_types VARCHAR(120) NOT NULL DEFAULT '',
    status ENUM('active','proposed','conflict','unlinked','retired') NOT NULL DEFAULT 'proposed',
    orders_using INT UNSIGNED NOT NULL DEFAULT 0,
    source VARCHAR(500) NOT NULL DEFAULT '',
    confirmed_by INT UNSIGNED NULL DEFAULT NULL,
    confirmed_at DATETIME NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_mat_year_rel_item (material_code, price_year, relation, item_code),
    KEY idx_mat_status_year (material_code, status, price_year),
    KEY idx_item_code (item_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

if ($dryRun) {
    echo "[dry-run] Would ensure table material_item_links (utf8mb4_unicode_ci) and seed " . count(SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP) . " baseline constants.\n";
    exit(0);
}

$created = $pdo->query("SHOW TABLES LIKE 'material_item_links'")->fetchColumn() === false ? 1 : 0;
$pdo->exec($ddl);

$stmt = $pdo->prepare(<<<'SQL'
INSERT INTO material_item_links
    (material_code, material_desc, price_year, relation, item_code, item_desc, exclude_wo_types, status, source)
VALUES
    (:mc, '', 0, 'أساسي', :ic, :idesc, :excl, 'active', 'ثابت الكود: SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP')
ON DUPLICATE KEY UPDATE
    exclude_wo_types = IF(exclude_wo_types = '', VALUES(exclude_wo_types), exclude_wo_types),
    item_desc = IF(item_desc = '', VALUES(item_desc), item_desc)
SQL);

$changed = 0;
foreach (SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP as $mc => $entry) {
    $excl = implode(',', $entry['exclude_wo_types'] ?? []);
    $stmt->execute([
        ':mc'    => ltrim((string)$mc, '0'),
        ':ic'    => (string)$entry['boq_code'],
        ':idesc' => (string)$entry['label'],
        ':excl'  => $excl,
    ]);
    $changed += $stmt->rowCount() > 0 ? 1 : 0; // 0 = the row was already there as it is
}

echo 'APPLIED MIGRATION 022 on DB=' . (string)$config['db']['name'] . ": changed={$changed} table_created={$created} baseline="
    . count(SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP) . "\n";
