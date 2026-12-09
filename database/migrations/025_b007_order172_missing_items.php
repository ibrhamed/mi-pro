<?php
declare(strict_types=1);

/**
 * MI PRO Migration 025 — B-007 (owner approval 2026-12-08 «نفّذه كله»): the missing items of order 262089911 (id 172),
 * binding source docs/reviewer/team/b007_audit_172.md (contracts audit) §1–§2, and the registry row of rule V-42.
 *
 *   - add 307020105 × 9 (ci 449, 3389 / 267.30): concrete base of the 9 unit substations (SAP 8569114 = 9);
 *   - add 308010101 × 32 (ci 453, 336 / 26.40): installation of the 32 steel pillars (SAP 8312027 = 32);
 *   - row 3226 102000002 54 → 50: survey of ground equipment, one per unit (32 + 9 + 9);
 *   - archive rows 2375 (307020001 × 1) and 2376 (307020002 × 1): lab estimates with an empty certificate box and no
 *     asphalt / tiles on the order.
 * 304010201 (cable 8113004) is HELD by the owner («سيبه لحد ما أتأكد»): nothing is added for it.
 *
 * Every row must match its «before» exactly, else the run stops (exit 1) and NOTHING is written. Totals must move
 * 1,099,215.74 / 74,248.06 → 1,140,222.74 / 77,358.56 (±0.01), else everything is rolled back. Once applied (audit
 * data.migration_025) a re-run changes nothing, whatever was edited later. --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration025_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/025_b007_order172_missing_items.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\RowArchive;
use MiPro\RuleRegistry;
use MiPro\RulesEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M025_SPEC = 'docs/reviewer/team/b007_audit_172.md';
const M025_SOURCE_REF = 'owner_decision_b007';
const M025_ORDER = ['id' => 172, 'wo_number' => '262089911'];
const M025_TOTALS_BEFORE = ['contractor' => 1099215.74, 'consultant' => 74248.06];
const M025_TOTALS_AFTER = ['contractor' => 1140222.74, 'consultant' => 77358.56];
const M025_ADD = [
    ['code' => '307020105', 'ci' => 449, 'qty' => 9, 'contractor' => 3389.0, 'consultant' => 267.30,
        'note' => 'قاعدة خرسانية لـ 9 محطات وحدة: SAP 8569114 = 9 · أزبلت S/45141–45149 · C-10 R436 [قرار المالك B-007]'],
    ['code' => '308010101', 'ci' => 453, 'qty' => 32, 'contractor' => 336.0, 'consultant' => 26.40,
        'note' => 'تركيب 32 لوحة توزيع فرعية حديد: SAP 8312027 = 32 · «كلهم راكبين» · C-10 R440 [قرار المالك B-007]'],
];
const M025_EDIT = ['id' => 3226, 'code' => '102000002', 'before' => 54, 'after' => 50,
    'source' => '32 لوحة + 9 RMU + 9 محطات (ملحق شرح البنود R11: بالمعدة الواحدة)'];
const M025_ARCHIVE = [
    ['id' => 2375, 'code' => '307020001', 'qty' => 1,
        'reason' => 'قرار المالك B-007: تقدير مختبر من طول الحفر بلا سند — خانة الشهادة فاضية ومفيش سفلتة (b007_audit_172 §2)'],
    ['id' => 2376, 'code' => '307020002', 'qty' => 1,
        'reason' => 'قرار المالك B-007: تقدير مختبر بلا سند — خانة الشهادة فاضية و«تركيب بلاط: لا يوجد» (b007_audit_172 §2)'],
];

foreach (['wo_boq_items', 'wo_boq_items_archive', 'work_orders', 'contract_items', 'audit_events', 'users', 'rules', 'rule_versions'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema / migration 011 first.\n");
        exit(1);
    }
}

$t0 = microtime(true);
$r = ['state' => '', 'rule_registered' => 0, 'added' => [], 'edited' => 0, 'archived' => [], 'totals_before' => null, 'totals_after' => null];

$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);
$p2 = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
$q3 = static fn($v): float => round((float)$v, 3);
$totals = static function () use ($pdo): array {
    $o = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $o->execute([':id' => M025_ORDER['id']]);
    $row = $o->fetch(PDO::FETCH_ASSOC) ?: ['contractor_total' => null, 'consultant_total' => null];
    $b = $pdo->prepare('SELECT quantity, contractor_unit_price, consultant_unit_price, verification_state FROM wo_boq_items WHERE work_order_id = :id');
    $b->execute([':id' => M025_ORDER['id']]);
    $s = CalculationEngine::summarizeBoq($b->fetchAll(PDO::FETCH_ASSOC));
    return ['contractor' => round((float)$row['contractor_total'], 2), 'consultant' => round((float)$row['consultant_total'], 2),
        'sum_contractor' => round((float)$s['contractor_subtotal'], 2), 'sum_consultant' => round((float)$s['consultant_subtotal'], 2)];
};
$is = static fn(array $t, array $want): bool => abs($t['contractor'] - $want['contractor']) <= 0.01 && abs($t['consultant'] - $want['consultant']) <= 0.01
    && abs($t['sum_contractor'] - $want['contractor']) <= 0.01 && abs($t['sum_consultant'] - $want['consultant']) <= 0.01;

$pdo->beginTransaction();
try {
    // ---- 1. rule V-42 in the registry (same columns as RuleRegistry::seedDefaultRules / migration 016)
    $def = RuleRegistry::canonicalDefinition('V-42');
    if ($def === null) {
        throw new RuntimeException('V-42 is not in RuleRegistry.');
    }
    $insR = $pdo->prepare("INSERT IGNORE INTO rules (rule_id, aliases, kind, title, inputs_json, formula, scope_json, severity, confidence_tier, tolerance, source_ref, current_version, effective_from, fix_actions_json, is_active)
        VALUES ('V-42', '', :kind, :t, '[]', :f, :scope, :sev, :tier, NULL, :src, 1, CURDATE(), '[]', 1)");
    $insR->execute([':kind' => $def['kind'], ':t' => $def['title'], ':f' => $def['formula'],
        ':scope' => json_encode(['contracts' => ['2021', '2026'], 'wo_types' => ['*']], JSON_UNESCAPED_UNICODE), ':sev' => $def['severity'], ':tier' => $def['tier'], ':src' => $def['source_ref']]);
    $r['rule_registered'] = $insR->rowCount();
    $pdo->prepare("INSERT IGNORE INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note) VALUES ('V-42', 1, :f, NULL, :sev, :src, 'B-007: فحص مانع للبند الناقص')")
        ->execute([':f' => $def['formula'], ':sev' => $def['severity'], ':src' => $def['source_ref']]);

    // ---- 2. order 172
    $o = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id FOR UPDATE');
    $o->execute([':id' => M025_ORDER['id']]);
    $order = $o->fetch(PDO::FETCH_ASSOC);
    if (!is_array($order) || (string)$order['wo_number'] !== M025_ORDER['wo_number'] || $order['deleted_at'] !== null) {
        throw new RuntimeException('order #' . M025_ORDER['id'] . ' is not ' . M025_ORDER['wo_number'] . ' (or deleted) — nothing written.');
    }
    $done = $pdo->prepare("SELECT COUNT(*) FROM audit_events WHERE work_order_id = :wo AND event_type = 'data.migration_025'");
    $done->execute([':wo' => M025_ORDER['id']]);
    $r['state'] = (int)$done->fetchColumn() > 0 ? 'already' : 'before';
    $r['totals_before'] = $totals();

    if ($r['state'] === 'before') {
        $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a) AS versions,
            (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending') AS certified");
        $lk->execute([':a' => M025_ORDER['id'], ':b' => M025_ORDER['id']]);
        $lock = $lk->fetch(PDO::FETCH_ASSOC);
        if ((string)$order['status'] === 'approved' || (int)$lock['versions'] > 0 || (int)$lock['certified'] > 0) {
            throw new RuntimeException('order ' . M025_ORDER['wo_number'] . ' is approved / has an approved version / is certified — nothing written.');
        }
        if (CatalogRepository::detectPriceYear($order) !== 2026) {
            throw new RuntimeException('order ' . M025_ORDER['wo_number'] . ': price year is not 2026 — the audit prices do not apply.');
        }
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        if (!$is($r['totals_before'], M025_TOTALS_BEFORE)) {
            throw new RuntimeException('order ' . M025_ORDER['wo_number'] . ': totals before ' . json_encode($r['totals_before']) . ' ≠ ' . json_encode(M025_TOTALS_BEFORE) . ' — nothing written.');
        }

        // every row is checked before the first write
        $why = [];
        $rowStmt = $pdo->prepare('SELECT * FROM wo_boq_items WHERE id = :id AND work_order_id = :wo FOR UPDATE');
        $row = static function (int $id) use ($rowStmt): ?array {
            $rowStmt->execute([':id' => $id, ':wo' => M025_ORDER['id']]);
            $x = $rowStmt->fetch(PDO::FETCH_ASSOC);
            return is_array($x) ? $x : null;
        };
        foreach (array_merge([['id' => M025_EDIT['id'], 'code' => M025_EDIT['code'], 'qty' => M025_EDIT['before']]], M025_ARCHIVE) as $want) {
            $x = $row($want['id']);
            if ($x === null || trim((string)$x['item_code']) !== $want['code'] || abs($q3($x['quantity']) - $want['qty']) >= 0.0005) {
                $why[] = '#' . $want['id'] . ': مش ' . $want['code'] . ' × ' . $want['qty'] . ($x === null ? ' (الصف مش موجود)' : ' (' . $x['item_code'] . ' × ' . $q3($x['quantity']) . ')');
            }
        }
        $catStmt = $pdo->prepare('SELECT * FROM contract_items WHERE id = :id AND is_active = 1');
        $cats = [];
        $exists = $pdo->prepare('SELECT COUNT(*) FROM wo_boq_items WHERE work_order_id = :wo AND item_code = :c');
        foreach (M025_ADD as $a) {
            $catStmt->execute([':id' => $a['ci']]);
            $c = $catStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($c) || (string)$c['item_code'] !== $a['code'] || $p2($c['contractor_price']) !== $a['contractor'] || $p2($c['consultant_price']) !== $a['consultant']) {
                $why[] = 'ci ' . $a['ci'] . ': مش ' . $a['code'] . ' بسعر ' . $a['contractor'] . ' / ' . $a['consultant'];
                continue;
            }
            $cats[$a['code']] = $c;
            $exists->execute([':wo' => M025_ORDER['id'], ':c' => $a['code']]);
            if ((int)$exists->fetchColumn() > 0) {
                $why[] = $a['code'] . ': موجود على الأمر من قبل';
            }
        }
        if ($why !== []) {
            throw new RuntimeException('order ' . M025_ORDER['wo_number'] . ' is not in the state of the audit — nothing written: ' . implode(' | ', $why));
        }

        foreach (M025_ADD as $a) {
            $c = $cats[$a['code']];
            $newId = $boqRepo->addItem(M025_ORDER['id'], ['contract_item_id' => $a['ci'], 'item_code' => $a['code'], 'description' => (string)$c['description'], 'unit' => (string)$c['unit'],
                'quantity' => $a['qty'], 'source' => 'manual', 'verification_state' => 'user_reviewed', 'confidence_tier' => 'A', 'source_ref' => M025_SOURCE_REF, 'notes' => $a['note']], $ownerId);
            $nr = $row($newId);
            if ($nr === null || (int)$nr['contract_item_id'] !== $a['ci'] || $p2($nr['contractor_unit_price']) !== $a['contractor'] || $p2($nr['consultant_unit_price']) !== $a['consultant']) {
                throw new RuntimeException('the added ' . $a['code'] . ' row is not priced from ci ' . $a['ci'] . '.');
            }
            $audit->log(M025_ORDER['id'], 'boq.item_added', $ownerId, 'admin', null,
                ['row_id' => $newId, 'item_code' => $a['code'], 'quantity' => (float)$a['qty'], 'contractor_unit_price' => $a['contractor'], 'consultant_unit_price' => $a['consultant'], 'contract_item_id' => $a['ci'], 'source_ref' => M025_SOURCE_REF],
                'قرار المالك B-007: ' . $a['note']);
            $r['added'][] = ['id' => $newId, 'code' => $a['code'], 'qty' => $a['qty'], 'contractor' => $a['contractor'], 'consultant' => $a['consultant']];
        }

        $x = $row(M025_EDIT['id']);
        $reason = 'قرار المالك B-007: ' . M025_EDIT['code'] . ' ' . M025_EDIT['before'] . ' ← ' . M025_EDIT['after'] . ' — ' . M025_EDIT['source'];
        $notes = trim((string)($x['notes'] ?? ''));
        // the decision mark goes first: the old note (engine counts) may fill the 500 characters
        $notes = \MiPro\Helpers::strSub('[قرار المالك B-007: ' . M025_EDIT['before'] . ' ← ' . M025_EDIT['after'] . ' = ' . M025_EDIT['source'] . '] ' . $notes, 0, 500);
        $boqRepo->updateItem(M025_ORDER['id'], M025_EDIT['id'], (float)M025_EDIT['after'], (float)$x['contractor_unit_price'], (float)$x['consultant_unit_price'], $notes, $ownerId, true, BoqRepository::MANUAL_EDIT_EVENT, $reason);
        $oldRef = trim((string)($x['source_ref'] ?? ''));
        $pdo->prepare('UPDATE wo_boq_items SET source_ref = :s WHERE id = :id AND work_order_id = :wo')
            ->execute([':s' => mb_substr(M025_SOURCE_REF . ($oldRef !== '' ? ' | was: ' . $oldRef : ''), 0, 180), ':id' => M025_EDIT['id'], ':wo' => M025_ORDER['id']]);
        $r['edited'] = 1;

        foreach (M025_ARCHIVE as $a) {
            $archived = $boqRepo->archiveItem(M025_ORDER['id'], $a['id'], $a['reason'], $ownerId, '025');
            if ($archived === null) {
                throw new RuntimeException('#' . $a['id'] . ' was not archived.');
            }
            $audit->log(M025_ORDER['id'], 'data.row_archived', $ownerId, 'admin',
                array_intersect_key($archived, array_flip(['id', 'item_code', 'description', 'unit', 'quantity', 'contractor_unit_price', 'consultant_unit_price', 'source', 'source_ref', 'verification_state'])),
                ['table' => 'wo_boq_items', 'archived_to' => RowArchive::archiveTableOf('wo_boq_items'), 'original_id' => $a['id'], 'migration' => '025'], $a['reason']);
            $r['archived'][] = ['id' => $a['id'], 'code' => $a['code'], 'qty' => $a['qty'], 'value' => $p2($archived['contractor_line_total'])];
        }

        $boqRepo->recalculateTotals(M025_ORDER['id']);
        $r['totals_after'] = $totals();
        if (!$is($r['totals_after'], M025_TOTALS_AFTER)) {
            throw new RuntimeException('order ' . M025_ORDER['wo_number'] . ': totals after ' . json_encode($r['totals_after']) . ' ≠ ' . json_encode(M025_TOTALS_AFTER) . ' — rolled back.');
        }
        (new RulesEngine($pdo))->evaluate(M025_ORDER['id']);
        $audit->log(M025_ORDER['id'], 'data.migration_025', $ownerId, 'admin', ['totals' => $r['totals_before']],
            ['added' => $r['added'], 'edited' => [M025_EDIT['id']], 'archived' => $r['archived'], 'totals' => $r['totals_after']],
            'B-007: البنود الناقصة على أمر 262089911 (' . M025_SPEC . ')');
    } else {
        $r['totals_after'] = $r['totals_before'];
    }

    $open = $pdo->prepare("SELECT rule_code, message FROM wo_warnings WHERE work_order_id = :wo AND rule_code LIKE 'V-42:%' ORDER BY rule_code");
    $open->execute([':wo' => M025_ORDER['id']]);
    $r['open_v42'] = $open->fetchAll(PDO::FETCH_ASSOC);

    if ($dryRun) {
        $pdo->rollBack();
    } else {
        $pdo->commit();
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 025 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);
$changed = $r['rule_registered'] + count($r['added']) + $r['edited'] + count($r['archived']);
$n2 = static fn($v): string => number_format((float)$v, 2);

// ---- markdown report (a re-run on the applied state keeps the report of the run that changed the data)
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration025', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 025 — B-007: البنود الناقصة على أمر 262089911 + قاعدة V-42';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- المصدر الملزم: `' . M025_SPEC . '` (مدقق العقود) + موافقة المالك 2026-12-08.';
    $L[] = '- حالة الأمر قبل التشغيل: **' . ($r['state'] === 'before' ? 'قبل B-007' : 'متطبق من قبل (ولا تغيير)') . '**. قاعدة V-42 اتسجلت: ' . $r['rule_registered'] . '.';
    $L[] = '';
    $L[] = '| الصف | البند | الكمية | سعر المقاول / الاستشاري | الإجراء |';
    $L[] = '|---|---|---|---|---|';
    foreach ($r['added'] as $x) {
        $L[] = "| {$x['id']} (جديد) | {$x['code']} | — ← **{$x['qty']}** | {$n2($x['contractor'])} / {$n2($x['consultant'])} | إضافة |";
    }
    if ($r['edited'] === 1) {
        $L[] = '| ' . M025_EDIT['id'] . ' | ' . M025_EDIT['code'] . ' | ' . M025_EDIT['before'] . ' ← **' . M025_EDIT['after'] . '** | 35 / 35 | تعديل |';
    }
    foreach ($r['archived'] as $x) {
        $L[] = "| {$x['id']} | {$x['code']} | {$x['qty']} ← — | {$n2($x['value'])} ← 0 | **أرشفة** |";
    }
    $L[] = '';
    $L[] = '| الإجمالي | قبل | بعد |';
    $L[] = '|---|---:|---:|';
    $L[] = '| المقاول | ' . $n2($r['totals_before']['contractor']) . ' | ' . $n2($r['totals_after']['contractor']) . ' |';
    $L[] = '| الاستشاري | ' . $n2($r['totals_before']['consultant']) . ' | ' . $n2($r['totals_after']['consultant']) . ' |';
    $L[] = '';
    $L[] = '## موانع V-42 المفتوحة على الأمر بعد التشغيل';
    $L[] = '';
    foreach ($r['open_v42'] as $w) {
        $L[] = '- `' . $w['rule_code'] . '`: ' . $w['message'];
    }
    if ($r['open_v42'] === []) {
        $L[] = '- ولا حاجة.';
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 025 on DB={$dbName}: changed={$changed} state={$r['state']} rule_registered={$r['rule_registered']}"
    . ' rows_added=' . count($r['added']) . " rows_edited={$r['edited']} rows_archived=" . count($r['archived'])
    . ' order172_contractor=' . $n2($r['totals_after']['contractor']) . ' order172_consultant=' . $n2($r['totals_after']['consultant'])
    . ' open_v42=' . count($r['open_v42']) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
