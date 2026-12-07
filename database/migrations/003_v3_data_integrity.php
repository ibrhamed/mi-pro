<?php
declare(strict_types=1);

/**
 * MI PRO v3 Data Integrity Migration 003 (additive, idempotent, no DELETE):
 *  1. Corrects site-question item codes to the official contract catalog (Q-01, Q-06, Q-08, Q-10, Q-14)
 *     and deactivates Q-13 (no contractual item exists for it).
 *  2. Deactivates the 15 non-contract demo catalog entries (D-01..D-15) that carry invented prices.
 *  3. Repairs BOQ rows created from Balady permits under a wrong item code (maintenance board 310000001/311000001
 *     instead of the LV work permit item 308010515/309010515) — returned to human confirmation (D-09).
 *  4. Reconciles every non-approved order's BOQ rows with its own contract catalog (code/description/unit/link).
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\PricingService;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);
$catRepo = new CatalogRepository($pdo);
$pricing = new PricingService($catRepo);

$report = [];

// 1. Site question codes (official catalog verified: 2026 / 2021)
$fixQ = [
    'Q-01' => ['309010515', '308010515'],
    'Q-06' => ['505020002', '505020002'],
    'Q-08' => ['308010101', '307010101'],
    'Q-10' => ['309020203', '308020203'],
    'Q-14' => ['503010001', '503010001'],
];
$qStmt = $pdo->prepare('UPDATE site_questions SET item_code_2021 = :c21, item_code_2026 = :c26 WHERE q_id = :q AND (item_code_2021 <> :c21b OR item_code_2026 <> :c26b)');
$qFixed = 0;
foreach ($fixQ as $qid => [$c21, $c26]) {
    $qStmt->execute([':c21' => $c21, ':c26' => $c26, ':q' => $qid, ':c21b' => $c21, ':c26b' => $c26]);
    $qFixed += $qStmt->rowCount();
}
$q13 = $pdo->prepare("UPDATE site_questions SET is_active = 0 WHERE q_id = 'Q-13' AND is_active = 1");
$q13->execute();
$report['site_questions_fixed'] = $qFixed;
$report['q13_deactivated'] = $q13->rowCount();

// 2. Deactivate non-contract demo catalog items (only if not used by any BOQ row)
$demo = $pdo->prepare("
    UPDATE contract_items ci
    SET ci.is_active = 0
    WHERE ci.item_code NOT REGEXP '^[0-9]{9}$' AND ci.is_active = 1
      AND NOT EXISTS (SELECT 1 FROM wo_boq_items b WHERE b.contract_item_id = ci.id OR b.item_code = ci.item_code)
");
$demo->execute();
$report['demo_catalog_items_deactivated'] = $demo->rowCount();

// 3. Repair Balady-permit BOQ rows that were saved under the wrong (maintenance board) code
$wrong = $pdo->query("
    SELECT b.id, b.work_order_id, b.quantity, w.contract_no, w.price_year, w.wo_number, w.status
    FROM wo_boq_items b JOIN work_orders w ON w.id = b.work_order_id
    WHERE b.item_code IN ('310000001','311000001') AND b.source_ref LIKE '%(S-07)%' AND w.deleted_at IS NULL AND w.status <> 'approved'
")->fetchAll();
$permitFixed = 0;
foreach ($wrong as $r) {
    $order = ['contract_no' => $r['contract_no'], 'price_year' => $r['price_year']];
    $code = CatalogRepository::detectPriceYear($order) === 2021 ? '309010515' : '308010515';
    $res = $pricing->resolveItemForOrder($code, $order);
    if (!$res['found']) {
        continue;
    }
    $qty = (float)$r['quantity'];
    $pdo->prepare("
        UPDATE wo_boq_items
        SET contract_item_id = :cid, item_code = :code, description = :d, unit = :u,
            contractor_unit_price = :cp, consultant_unit_price = :sp,
            contractor_line_total = :ct, consultant_line_total = :st,
            confidence_tier = 'C', verification_state = 'auto_extracted', verified_by = NULL, verified_at = NULL,
            source_ref = 'تصحيح كود: البند التعاقدي الصحيح «إصدار وإغلاق تصريح عمل جهد منخفض» — أكّد أنها تصاريح عمل SEC (S-07)'
        WHERE id = :id
    ")->execute([
        ':cid' => $res['catalog_id'], ':code' => $res['target_code'], ':d' => $res['description'], ':u' => $res['unit'],
        ':cp' => $res['contractor_price'], ':sp' => $res['consultant_price'],
        ':ct' => CalculationEngine::computeLineTotal($qty, $res['contractor_price']) ?? 0.0,
        ':st' => CalculationEngine::computeLineTotal($qty, $res['consultant_price']) ?? 0.0,
        ':id' => (int)$r['id'],
    ]);
    $boqRepo->recalculateTotals((int)$r['work_order_id']);
    $audit->log((int)$r['work_order_id'], 'data.boq_code_corrected', null, 'system', ['item_code' => 'wrong maintenance code'], ['item_code' => $res['target_code']], 'تصحيح كود بند التصاريح إلى بند عقد الأمر الصحيح وإعادته للتأكيد البشري (D-09)');
    $permitFixed++;
}
$report['permit_rows_corrected'] = $permitFixed;

// 4. Reconcile every non-approved order with its own contract catalog
$orders = $pdo->query("SELECT id, contract_no, price_year FROM work_orders WHERE deleted_at IS NULL AND status <> 'approved'")->fetchAll();
$reconciled = 0;
foreach ($orders as $o) {
    $n = $boqRepo->reconcileWithCatalog((int)$o['id'], $o);
    if ($n > 0) {
        $audit->log((int)$o['id'], 'data.boq_reconciled', null, 'system', null, ['rows' => $n], "مطابقة {$n} بند مع كتالوج عقد الأمر (كود/وصف/وحدة/ربط)");
        $reconciled += $n;
    }
}
$report['boq_rows_reconciled'] = $reconciled;

echo 'MIGRATION 003 OK: ' . json_encode($report, JSON_UNESCAPED_UNICODE) . "\n";
