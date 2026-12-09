<?php
declare(strict_types=1);

/**
 * MI PRO Migration 016 — RN-037 §2 / RN-041 §2–§3 (reviewer approval 2026-12-07 03:40) + review of 6530b48 (MEDIUM 2).
 *
 *  1. Link the only two BOQ rows of mi_pro without a catalog item (docs/reports/rn037_section2_select.md):
 *     wo_boq_items 862 → contract_items 598 (310000020, code_2021 311000016) and 863 → 601 (310000023 / 311000018), order
 *     74 = 252065378 (2021, contract 4400014765). Written ONLY when every check holds for that row — contract_item_id IS
 *     NULL, the row is on order 74 / 252065378, the order's price year is 2021 and it is not approved, the catalog row is
 *     active and its code_2021 = the row's item_code, the row's contractor / consultant unit prices = price_2021 /
 *     consultant_price_2021 of that catalog row, and order 74 stands at its golden total 2,576,651.26 before. Any
 *     difference = the row is NOT written and the reason is reported. Then: contract_item_id, price_source = 'contract',
 *     description and unit from the catalog row. The quantity and the prices are never touched (total effect = 0).
 *     One audit event per row: data.boq_linked_to_catalog (before / after).
 *  2. contract_items code_2021 901210000 (hourly consumption reader, unit ساعة): price_2021 = 21.25 ONLY while it is NULL.
 *     Source: PriceList212.csv (SHA-256 3866beea…85a, the only 2021 price list — RN-041 §1) record 871 (fgetcsv count,
 *     header = 1), «قارئ استهلاك أجر إضافي», unit ساعة, column «إدارة كهرباء جدة» = 21.25
 *     (docs/reports/missing_price2021.md). 310000032 / 310000033 are NOT touched (RN-041 §3: not the same item).
 *     Audit: data.catalog_price_2021_set (before / after + the source).
 *  3. Rules V-44 (review of 6530b48 MEDIUM 2 — imported trench rows not ready / tier B out of the calculation, warning),
 *     V-45 (RN-041 §3 — an item with no 2021 price on a 2021 order, blocks), V-46 (RN-059 §1 — trench rows older than
 *     git: «يحتاج إعادة استخراج من المخطط», warning) and V-47 (RN-050 «اليدوي يحكم», warning) registered (rules + rule_versions v1,
 *     RuleRegistry::canonicalDefinition — one source, like 012 / 014).
 *  4. Order 74's rules re-evaluated when a row was linked (D-03C «out of catalog» goes away). Golden: order 74's stored
 *     total AND the sum of its BOQ = 2,576,651.26 after, else everything is rolled back (exit 1).
 *
 * Idempotent: a second run changes 0 rows (already linked / already priced / already registered). --dry-run applies the
 * data, reports, rolls back. Approved orders are never touched. Writes docs/reports/migration016_<db>_<dryrun|apply>.md.
 * Run order: after 015 (tests/run_tests.ps1 $pendingSteps).
 * Usage: php database/migrations/016_rn037_link_external_rows.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\RuleRegistry;
use MiPro\RulesEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

/** The two rows and their catalog items (rn037_section2_select.md §2, RN-041 §2). */
const M016_LINKS = [
    ['boq_id' => 862, 'catalog_id' => 598, 'order_id' => 74, 'wo_number' => '252065378'],
    ['boq_id' => 863, 'catalog_id' => 601, 'order_id' => 74, 'wo_number' => '252065378'],
];
/** RN-041 §3: the one 2021 price to import (row A of docs/reports/missing_price2021.md). */
const M016_PRICE = [
    'code_2021' => '901210000',
    'unit'      => 'ساعة',
    'price'     => 21.25,
    'source'    => 'PriceList212.csv صف 871، عمود إدارة كهرباء جدة (SHA-256 3866beea46b65d43f4c5154abd307ec01fa608d89a799b298f507a31fcc8485a، «قارئ استهلاك أجر إضافي»، ساعة) — docs/reports/missing_price2021.md، قرار RN-041 §3',
];
const M016_GOLDEN = [74 => 2576651.26];
const M016_RULES = ['V-44' => 'مراجعة commit 6530b48 (MEDIUM 2) — تنبيه صفوف حفر من ملف مش معتمد / مقاطع B برّه الحساب', 'V-45' => 'RN-041 §3 — منع بند من غير سعر 2021 على أمر 2021',
    'V-46' => 'RN-059 §1 — تنبيه «يحتاج إعادة استخراج من المخطط» لصفوف حفر أقدم من git (الأمر ما بيتعادش حسابه)', 'V-47' => 'RN-050 / مراجعة بوابة الدفعة 1 (M3) — اليدوي يحكم: تنبيه لما المحرك يحسب البند المعدّل يدوياً بقيمة تانية'];

foreach (['wo_boq_items', 'contract_items', 'work_orders', 'rules', 'rule_versions', 'wo_warnings', 'audit_events'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}
foreach (array_keys(M016_RULES) as $rid) {
    if (RuleRegistry::canonicalDefinition($rid) === null) {
        fwrite(STDERR, "RuleRegistry {$rid} missing in the code.\n");
        exit(1);
    }
}

$audit = new AuditLogger($pdo);
$t0 = microtime(true);
$r = ['linked' => [], 'already' => [], 'mismatched' => [], 'price' => null, 'rule_registered' => 0, 'reevaluated' => [], 'golden' => []];
$p2 = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
$orderTotals = static function (int $id) use ($pdo): array {
    $o = $pdo->prepare('SELECT contractor_total FROM work_orders WHERE id = :id');
    $o->execute([':id' => $id]);
    $stored = $o->fetchColumn();
    $b = $pdo->prepare('SELECT quantity, contractor_unit_price, consultant_unit_price, verification_state FROM wo_boq_items WHERE work_order_id = :id');
    $b->execute([':id' => $id]);
    return ['stored' => $stored === false ? null : round((float)$stored, 2), 'sum' => round((float)CalculationEngine::summarizeBoq($b->fetchAll(PDO::FETCH_ASSOC))['contractor_subtotal'], 2)];
};
$goldenBefore = [];
foreach (M016_GOLDEN as $gid => $gv) {
    $goldenBefore[$gid] = $orderTotals($gid);
}

$pdo->beginTransaction();
try {
    // ---- 3. rules V-44 / V-45 / V-46 / V-47 in the registry (same columns as RuleRegistry::seedDefaultRules / migration 014)
    $insR = $pdo->prepare("INSERT IGNORE INTO rules (rule_id, aliases, kind, title, inputs_json, formula, scope_json, severity, confidence_tier, tolerance, source_ref, current_version, effective_from, fix_actions_json, is_active)
        VALUES (:id, '', :kind, :t, '[]', :f, :scope, :sev, :tier, NULL, :src, 1, CURDATE(), '[]', 1)");
    $insV = $pdo->prepare('INSERT IGNORE INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note) VALUES (:id, 1, :f, NULL, :sev, :src, :note)');
    foreach (M016_RULES as $rid => $note) {
        $def = RuleRegistry::canonicalDefinition($rid);
        $insR->execute([':id' => $rid, ':kind' => $def['kind'], ':t' => $def['title'], ':f' => $def['formula'],
            ':scope' => json_encode(['contracts' => ['2021', '2026'], 'wo_types' => ['*']], JSON_UNESCAPED_UNICODE), ':sev' => $def['severity'], ':tier' => $def['tier'], ':src' => $def['source_ref']]);
        $r['rule_registered'] += $insR->rowCount();
        $insV->execute([':id' => $rid, ':f' => $def['formula'], ':sev' => $def['severity'], ':src' => $def['source_ref'], ':note' => $note]);
    }

    // ---- 1. link 862 / 863 to their catalog items — every check per row, any difference = not written
    $rowStmt = $pdo->prepare('SELECT * FROM wo_boq_items WHERE id = :id FOR UPDATE');
    $woStmt = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id');
    $catStmt = $pdo->prepare('SELECT * FROM contract_items WHERE id = :id');
    $upd = $pdo->prepare("UPDATE wo_boq_items SET contract_item_id = :cid, price_source = 'contract', description = :d, unit = :u
        WHERE id = :id AND work_order_id = :wo AND contract_item_id IS NULL");
    foreach (M016_LINKS as $l) {
        $rowStmt->execute([':id' => $l['boq_id']]);
        $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
        $woStmt->execute([':id' => $l['order_id']]);
        $order = $woStmt->fetch(PDO::FETCH_ASSOC);
        $catStmt->execute([':id' => $l['catalog_id']]);
        $cat = $catStmt->fetch(PDO::FETCH_ASSOC);
        $why = [];
        if (!is_array($row)) {
            $why[] = 'الصف مش موجود';
        }
        if (!is_array($order)) {
            $why[] = "الأمر #{$l['order_id']} مش موجود";
        }
        if (!is_array($cat)) {
            $why[] = "بند الكتالوج #{$l['catalog_id']} مش موجود";
        }
        if ($why === [] && (int)($row['contract_item_id'] ?? 0) === $l['catalog_id'] && (string)$row['price_source'] === 'contract'
            && (string)$row['description'] === (string)$cat['description'] && (string)$row['unit'] === (string)$cat['unit']) {
            $r['already'][] = ['boq_id' => $l['boq_id'], 'catalog_id' => $l['catalog_id'], 'item_code' => (string)$row['item_code']];
            continue;
        }
        if ($why === []) {
            if ($row['contract_item_id'] !== null) {
                $why[] = 'الصف مربوط ببند كتالوج تاني (#' . (int)$row['contract_item_id'] . ')';
            }
            if ((int)$row['work_order_id'] !== $l['order_id'] || (string)$order['wo_number'] !== $l['wo_number']) {
                $why[] = 'الصف مش على أمر ' . $l['wo_number'] . " (#{$l['order_id']})";
            }
            if (CatalogRepository::detectPriceYear($order) !== 2021) {
                $why[] = 'سنة أسعار الأمر مش 2021';
            }
            if ((string)$order['status'] === 'approved') {
                $why[] = 'الأمر معتمد (مقفول)';
            }
            if ((int)$cat['is_active'] !== 1) {
                $why[] = 'بند الكتالوج مش نشط';
            }
            if (trim((string)$cat['code_2021']) !== trim((string)$row['item_code'])) {
                $why[] = 'كود 2021 في الكتالوج (' . (string)$cat['code_2021'] . ') ≠ كود الصف (' . (string)$row['item_code'] . ')';
            }
            if ($cat['price_2021'] === null || $p2($row['contractor_unit_price']) !== $p2($cat['price_2021'])) {
                $why[] = 'سعر المقاول (' . (string)$row['contractor_unit_price'] . ') ≠ price_2021 (' . (string)($cat['price_2021'] ?? 'NULL') . ')';
            }
            if ($cat['consultant_price_2021'] === null || $p2($row['consultant_unit_price']) !== $p2($cat['consultant_price_2021'])) {
                $why[] = 'سعر الاستشاري (' . (string)$row['consultant_unit_price'] . ') ≠ consultant_price_2021 (' . (string)($cat['consultant_price_2021'] ?? 'NULL') . ')';
            }
            $g = $goldenBefore[$l['order_id']] ?? null;
            if (isset(M016_GOLDEN[$l['order_id']]) && ($g === null || $g['stored'] === null || abs($g['stored'] - M016_GOLDEN[$l['order_id']]) >= 0.005)) {
                $why[] = 'إجمالي الأمر قبل (' . ($g['stored'] ?? 'NULL') . ') مش الـ golden ' . number_format(M016_GOLDEN[$l['order_id']], 2);
            }
        }
        if ($why !== []) {
            $r['mismatched'][] = ['boq_id' => $l['boq_id'], 'catalog_id' => $l['catalog_id'], 'why' => $why];
            continue;
        }
        $upd->execute([':cid' => $l['catalog_id'], ':d' => (string)$cat['description'], ':u' => (string)$cat['unit'], ':id' => $l['boq_id'], ':wo' => $l['order_id']]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException("wo_boq_items #{$l['boq_id']}: the guarded update changed " . $upd->rowCount() . ' rows.');
        }
        $before = ['contract_item_id' => null, 'price_source' => $row['price_source'], 'description' => $row['description'], 'unit' => $row['unit'],
            'item_code' => $row['item_code'], 'quantity' => (float)$row['quantity'], 'contractor_unit_price' => $p2($row['contractor_unit_price']), 'consultant_unit_price' => $p2($row['consultant_unit_price'])];
        $after = ['contract_item_id' => $l['catalog_id'], 'price_source' => 'contract', 'description' => (string)$cat['description'], 'unit' => (string)$cat['unit'],
            'item_code' => $row['item_code'], 'quantity' => (float)$row['quantity'], 'contractor_unit_price' => $p2($row['contractor_unit_price']), 'consultant_unit_price' => $p2($row['consultant_unit_price']),
            'catalog_item_code' => (string)$cat['item_code'], 'catalog_code_2021' => (string)$cat['code_2021'], 'row_id' => $l['boq_id']];
        $audit->log($l['order_id'], 'data.boq_linked_to_catalog', null, 'system', $before + ['row_id' => $l['boq_id']], $after,
            "RN-037 §2 / RN-041 §2 (migration 016): الصف #{$l['boq_id']} ({$row['item_code']}) اتربط ببند الكتالوج #{$l['catalog_id']} ({$cat['item_code']} / 2021: {$cat['code_2021']}) — السعرين = سعر 2021 للبند، والكمية ما اتلمستش");
        $r['linked'][] = ['boq_id' => $l['boq_id'], 'order_id' => $l['order_id'], 'catalog_id' => $l['catalog_id'], 'item_code' => (string)$row['item_code'], 'before' => $before, 'after' => $after];
    }

    // ---- 2. the one 2021 price (RN-041 §3) — only while it is NULL
    $pc = $pdo->prepare('SELECT * FROM contract_items WHERE code_2021 = :c ORDER BY id FOR UPDATE');
    $pc->execute([':c' => M016_PRICE['code_2021']]);
    $pRows = $pc->fetchAll(PDO::FETCH_ASSOC);
    if (count($pRows) !== 1) {
        $r['price'] = ['state' => 'mismatched', 'why' => 'عدد صفوف الكتالوج بكود 2021 ' . M016_PRICE['code_2021'] . ' = ' . count($pRows) . ' (المتوقع 1)'];
    } elseif (trim((string)$pRows[0]['unit']) !== M016_PRICE['unit']) {
        $r['price'] = ['state' => 'mismatched', 'id' => (int)$pRows[0]['id'], 'why' => 'وحدة الكتالوج «' . (string)$pRows[0]['unit'] . '» مش «' . M016_PRICE['unit'] . '» (وحدة صف المصدر)'];
    } elseif ($pRows[0]['price_2021'] !== null) {
        $same = abs((float)$pRows[0]['price_2021'] - M016_PRICE['price']) < 0.005;
        $r['price'] = ['state' => $same ? 'already' : 'mismatched', 'id' => (int)$pRows[0]['id'], 'item_code' => (string)$pRows[0]['item_code'], 'value' => (float)$pRows[0]['price_2021'],
            'why' => $same ? '' : 'price_2021 موجود بقيمة تانية (' . (string)$pRows[0]['price_2021'] . ') — ما اتلمسش'];
    } else {
        $u = $pdo->prepare('UPDATE contract_items SET price_2021 = :p WHERE id = :id AND price_2021 IS NULL');
        $u->execute([':p' => M016_PRICE['price'], ':id' => (int)$pRows[0]['id']]);
        if ($u->rowCount() !== 1) {
            throw new RuntimeException('contract_items #' . (int)$pRows[0]['id'] . ': the guarded price update changed ' . $u->rowCount() . ' rows.');
        }
        $audit->log(null, 'data.catalog_price_2021_set', null, 'system',
            ['contract_item_id' => (int)$pRows[0]['id'], 'item_code' => $pRows[0]['item_code'], 'code_2021' => $pRows[0]['code_2021'], 'price_2021' => null],
            ['contract_item_id' => (int)$pRows[0]['id'], 'item_code' => $pRows[0]['item_code'], 'code_2021' => $pRows[0]['code_2021'], 'price_2021' => M016_PRICE['price'], 'source' => M016_PRICE['source']],
            'RN-041 §3 (migration 016): سعر 2021 للبند ' . M016_PRICE['code_2021'] . ' = ' . M016_PRICE['price'] . ' — المصدر: ' . M016_PRICE['source']);
        $r['price'] = ['state' => 'set', 'id' => (int)$pRows[0]['id'], 'item_code' => (string)$pRows[0]['item_code'], 'value' => M016_PRICE['price']];
    }

    // ---- 4. rules of the order whose rows were linked; golden totals (no total may move)
    foreach (array_values(array_unique(array_column($r['linked'], 'order_id'))) as $oid) {
        (new RulesEngine($pdo))->evaluate($oid);
        $r['reevaluated'][] = $oid;
    }
    foreach (M016_GOLDEN as $gid => $gv) {
        $now = $orderTotals($gid);
        $was = $goldenBefore[$gid];
        $ok = $now['stored'] !== null && abs($now['stored'] - $gv) < 0.005 && abs($now['sum'] - $gv) < 0.005;
        $r['golden'][$gid] = ['expected' => $gv, 'before' => $was, 'after' => $now, 'ok' => $ok, 'unchanged' => $now == $was];
        if ($now != $was) {
            throw new RuntimeException("order #{$gid}: total moved (" . json_encode($was) . ' → ' . json_encode($now) . ') — linking must change no total.');
        }
        if ($r['linked'] !== [] && !$ok) {
            throw new RuntimeException("order #{$gid}: golden " . number_format($gv, 2) . ' not met after linking (' . json_encode($now) . ').');
        }
    }

    $changed = count($r['linked']) + (($r['price']['state'] ?? '') === 'set' ? 1 : 0) + $r['rule_registered'];
    if ($changed > 0) {
        $audit->log(null, 'data.migration_016', null, 'system', null,
            ['linked' => array_column($r['linked'], 'boq_id'), 'mismatched' => array_column($r['mismatched'], 'boq_id'), 'price_2021' => $r['price'], 'rule_registered' => $r['rule_registered'], 'orders_reevaluated' => $r['reevaluated']],
            'RN-037 §2 / RN-041 §2–§3: ربط 862/863 بالكتالوج + سعر 2021 لـ 901210000 + القاعدتين V-44 / V-45');
    }
    if ($dryRun) {
        $pdo->rollBack();
    } else {
        $pdo->commit();
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 016 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);
$changed = count($r['linked']) + (($r['price']['state'] ?? '') === 'set' ? 1 : 0) + $r['rule_registered'];

// ---- markdown report
$n2 = static fn($v): string => $v === null ? 'NULL' : number_format((float)$v, 2);
$L = [];
$L[] = '# Migration 016 — ربط 862/863 بالكتالوج + سعر 2021 لـ 901210000 + V-44 / V-45 (RN-037 §2، RN-041)';
$L[] = '';
$L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
$L[] = '- أي اختلاف في شروط الصف = الصف ما اتكتبش (مسجل تحت). الكمية والأسعار ما بتتلمسش، فأثر الإجمالي = صفر.';
$L[] = '';
$L[] = '## الملخص';
$L[] = '';
$L[] = '| البند | العدد |';
$L[] = '|---|---|';
$L[] = '| صفوف اتربطت بالكتالوج | ' . count($r['linked']) . ' |';
$L[] = '| صفوف مربوطة من قبل (ولا تغيير) | ' . count($r['already']) . ' |';
$L[] = '| صفوف ما اتكتبتش (اختلاف) | ' . count($r['mismatched']) . ' |';
$L[] = '| سعر 2021 لـ ' . M016_PRICE['code_2021'] . ' | ' . match ($r['price']['state'] ?? '') { 'set' => 'اتسجل ' . M016_PRICE['price'], 'already' => 'موجود من قبل (' . $n2($r['price']['value'] ?? null) . ')', default => 'ما اتكتبش: ' . ($r['price']['why'] ?? '?') } . ' |';
$L[] = '| قواعد اتسجلت (V-44 / V-45 / V-46 / V-47) | ' . $r['rule_registered'] . ' |';
$L[] = '| أوامر اتعاد تقييم قواعدها | ' . count($r['reevaluated']) . ($r['reevaluated'] !== [] ? ' (#' . implode('، #', $r['reevaluated']) . ')' : '') . ' |';
$L[] = '';
$L[] = '## الصفوف (قبل ← بعد)';
$L[] = '';
$L[] = '| الصف | الكود | contract_item_id | price_source | الوصف | الوحدة | الكمية | سعر المقاول / الاستشاري |';
$L[] = '|---|---|---|---|---|---|---|---|';
foreach ($r['linked'] as $x) {
    $b = $x['before'];
    $a = $x['after'];
    $L[] = "| {$x['boq_id']} | {$x['item_code']} | NULL ← {$a['contract_item_id']} ({$a['catalog_item_code']}) | {$b['price_source']} ← contract | {$b['description']} ← {$a['description']} | {$b['unit']} ← {$a['unit']} | {$b['quantity']} (زي ما هي) | {$n2($b['contractor_unit_price'])} / {$n2($b['consultant_unit_price'])} (زي ما هي) |";
}
foreach ($r['already'] as $x) {
    $L[] = "| {$x['boq_id']} | {$x['item_code']} | {$x['catalog_id']} (من قبل) | contract | — | — | — | — |";
}
foreach ($r['mismatched'] as $x) {
    $L[] = "| {$x['boq_id']} | — | ما اتكتبش | — | " . implode(' · ', $x['why']) . ' | — | — | — |';
}
$L[] = '';
$L[] = '## golden';
$L[] = '';
foreach ($r['golden'] as $gid => $g) {
    $L[] = "- أمر #{$gid}: المتوقع " . number_format($g['expected'], 2) . ' — قبل (المخزن / مجموع البنود) ' . $n2($g['before']['stored']) . ' / ' . $n2($g['before']['sum'])
        . ' — بعد ' . $n2($g['after']['stored']) . ' / ' . $n2($g['after']['sum']) . ' — ' . ($g['ok'] ? '**مطابق ✓**' : '**مش مطابق ✗**') . ($g['unchanged'] ? ' (ما اتغيرش)' : '');
}
$L[] = '';
$L[] = '- مصدر سعر 2021: ' . M016_PRICE['source'];
$L[] = '';
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration016', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
file_put_contents($reportFile, implode("\n", $L) . "\n");

$golden74 = $r['golden'][74] ?? null;
echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 016 on DB={$dbName}: changed={$changed} linked=" . count($r['linked']) . ' already_linked=' . count($r['already'])
    . ' mismatched=' . count($r['mismatched']) . ' price_2021=' . ($r['price']['state'] ?? '?') . ' rule_registered=' . $r['rule_registered']
    . ' orders_reevaluated=' . count($r['reevaluated']) . ' golden_74=' . ($golden74 === null ? '?' : ($golden74['ok'] ? 'OK' : 'NOT-MET') . '(' . $n2($golden74['after']['stored']) . ')') . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
