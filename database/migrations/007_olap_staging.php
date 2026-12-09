<?php
declare(strict_types=1);

/**
 * MI PRO Migration 007 — أولاب (OLAP) — نظام التوزيع: staging tables (additive only; nothing existing is changed).
 *  - olap_work_orders: one row per OLAP job, keyed by (wo_number, wo_type_code, contract_no)
 *  - olap_wo_types:    the official work-order-type dictionary (67 types) + its BOQ-scenario mapping
 *  - seeds the reviewed type → BOQ-scenario mapping from data/007_olap_wo_types_mapping.csv. Statuses:
 *    proposed (OLAP name and the system's scenario label agree) | conflict | unmapped. «confirmed» is set ONLY
 *    after the owner approves; a mapping already confirmed is never overwritten.
 * DDL auto-commits in MySQL, so --dry-run only reports what would be created.
 * Usage: php database/migrations/007_olap_staging.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\Database;
use MiPro\OlapReportImporter;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);

$exists = static fn(string $t): bool => (bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn();
foreach (['olap_work_orders', 'olap_wo_types'] as $t) {
    echo ($exists($t) ? 'EXISTS ' : ($dryRun ? 'WOULD CREATE ' : 'CREATE ')) . $t . "\n";
}
$map = array_map('str_getcsv', file(__DIR__ . '/data/007_olap_wo_types_mapping.csv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
if (array_shift($map) !== ['type_code', 'boq_scenario', 'mapping_status', 'notes']) {
    fwrite(STDERR, "Unexpected mapping file header — aborting.
");
    exit(1);
}
if (!$dryRun) {
    (new OlapReportImporter($pdo))->ensureSchema(false); // the later columns come with scripts/import_olap.php
    $up = $pdo->prepare("INSERT INTO olap_wo_types (type_code, type_name, boq_scenario, mapping_status, notes) VALUES (:c, '', :s, :m, :n)
        ON DUPLICATE KEY UPDATE boq_scenario = IF(mapping_status = 'confirmed', boq_scenario, VALUES(boq_scenario)),
            notes = IF(mapping_status = 'confirmed', notes, VALUES(notes)),
            mapping_status = IF(mapping_status = 'confirmed', mapping_status, VALUES(mapping_status))");
    foreach ($map as [$c, $sc, $st, $n]) {
        $up->execute([':c' => $c, ':s' => $sc === '' ? null : $sc, ':m' => $st, ':n' => $n]);
    }
}
echo 'type mappings in seed: ' . count($map) . "
";
// Rules V-36 / V-37 (BOQ total vs OLAP labor cost) — registered here so they appear on live only with this migration.
if (!$dryRun) {
    $insR = $pdo->prepare("INSERT IGNORE INTO rules (rule_id, aliases, kind, title, inputs_json, formula, scope_json, severity, confidence_tier, tolerance, source_ref, current_version, effective_from, fix_actions_json, is_active)
        VALUES (:id, '', 'validation', :t, '[]', :f, '{}', 'warning', 'B', :tol, :src, 1, CURDATE(), '[]', 1)");
    $insV = $pdo->prepare("INSERT IGNORE INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note) VALUES (:id, 1, :f, :tol, 'warning', :src, 'الخطة الرئيسية — المرحلة 1')");
    foreach ([
        ['V-36', 'إجمالي المقايسة أقل بكثير من تكلفة العمالة في أولاب', 'إجمالي المقاول ÷ عمالة أولاب لنفس الشغلانة (رقم+نوع+عقد) < الحد (افتراضي 0.5×)', 0.5],
        ['V-37', 'إجمالي المقايسة أكبر بكثير من تكلفة العمالة في أولاب', 'إجمالي المقاول ÷ عمالة أولاب لنفس الشغلانة (رقم+نوع+عقد) > الحد (افتراضي 3×)', 3.0],
    ] as [$rid, $title, $formula, $tol]) {
        $src = 'أولاب (OLAP) — تقرير موقف أوامر عمل مقاول: تكلفة العمالة (= مبلغ الشهادة في الأوامر المنتهية)';
        $insR->execute([':id' => $rid, ':t' => $title, ':f' => $formula, ':tol' => $tol, ':src' => $src]);
        $insV->execute([':id' => $rid, ':f' => $formula, ':tol' => $tol, ':src' => $src]);
    }
    echo "rules V-36 / V-37 registered
";
}
echo ($dryRun ? 'DRY-RUN' : 'APPLIED') . " MIGRATION 007 on DB={$config['db']['name']}\n";
