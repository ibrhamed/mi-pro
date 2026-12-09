<?php
declare(strict_types=1);

/**
 * MI PRO Migration 032 — batch 8: three lines on order 262089911 (id 172). Owner decision 2026-12-08 «Apply all three»;
 * source docs/RECON_172_2026-12-08.md (UDS / warehouse statement / drawing reconciliation, §3–§5):
 *
 *   - 304010201 × 81 m: 3×70 MV cable, UDS issued 81 m of material 8113004 (owner: «اتمدد»);
 *   - 304010203 × 48 m: material 8113005, used on site 48 m (owner: «اتنفذ»);
 *   - 305020407 × 12: elbow termination 8121037, 12 used.
 *
 * Prices come from the order's contract catalog (PricingService::resolveItemForOrder — the 2026 contract of 172); no
 * price is typed here. Each line is added like the owner lines of migration 025: source 'manual', verification_state
 * 'user_reviewed', confidence A, source_ref 'owner_decision_recon172', the source in the notes, one boq.item_added event.
 * Refused (nothing written) when any of the three codes is already on 172, when a code is not priced in the catalog, or
 * when 172 is not at 1,150,702.74 / 78,135.56 (after migration 031). The money gate = 1,150,702.74 / 78,135.56 + the sum
 * of the three lines computed from the catalog prices (printed), else everything is rolled back.
 * Applied once (audit data.migration_032): a re-run writes and checks nothing. --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration032_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/032_order172_recon_lines.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\PricingService;
use MiPro\RulesEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M032_SPEC = 'docs/RECON_172_2026-12-08.md';
const M032_SOURCE_REF = 'owner_decision_recon172';
const M032_ORDER = ['id' => 172, 'wo_number' => '262089911'];
const M032_TOTALS_BEFORE = ['contractor' => 1150702.74, 'consultant' => 78135.56];
const M032_ADD = [
    ['code' => '304010201', 'qty' => 81, 'note' => 'كابل 3×70 متوسط: UDS صرف 81 م من المادة 8113004 · المالك «اتمدد» (RECON_172 §3)'],
    ['code' => '304010203', 'qty' => 48, 'note' => 'المادة 8113005 مستخدمة بالموقع 48 م · المالك «اتنفذ» (RECON_172 §4)'],
    ['code' => '305020407', 'qty' => 12, 'note' => 'نهاية كوعية 8121037: 12 مستخدمة (RECON_172 §4)'],
];

$totals = static function () use ($pdo): array {
    $o = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $o->execute([':id' => M032_ORDER['id']]);
    $row = $o->fetch(PDO::FETCH_ASSOC) ?: ['contractor_total' => null, 'consultant_total' => null];
    $b = $pdo->prepare('SELECT quantity, contractor_unit_price, consultant_unit_price, verification_state FROM wo_boq_items WHERE work_order_id = :id');
    $b->execute([':id' => M032_ORDER['id']]);
    $s = CalculationEngine::summarizeBoq($b->fetchAll(PDO::FETCH_ASSOC));
    return ['contractor' => round((float)$row['contractor_total'], 2), 'consultant' => round((float)$row['consultant_total'], 2),
        'sum_contractor' => round((float)$s['contractor_subtotal'], 2), 'sum_consultant' => round((float)$s['consultant_subtotal'], 2)];
};
$is = static fn(array $t, array $want): bool => abs($t['contractor'] - $want['contractor']) <= 0.01 && abs($t['consultant'] - $want['consultant']) <= 0.01
    && abs($t['sum_contractor'] - $want['contractor']) <= 0.01 && abs($t['sum_consultant'] - $want['consultant']) <= 0.01;
$p2 = static fn($v): ?float => $v === null ? null : round((float)$v, 2);

$r = ['state' => '', 'added' => [], 'priced' => [], 'expected_after' => null, 'totals_before' => null, 'totals_after' => null];
$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);
$pricing = new PricingService(new CatalogRepository($pdo));

$pdo->beginTransaction();
try {
    $o = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id FOR UPDATE');
    $o->execute([':id' => M032_ORDER['id']]);
    $order = $o->fetch(PDO::FETCH_ASSOC);
    if (!is_array($order) || (string)$order['wo_number'] !== M032_ORDER['wo_number'] || $order['deleted_at'] !== null) {
        throw new RuntimeException('order #' . M032_ORDER['id'] . ' is not ' . M032_ORDER['wo_number'] . ' (or deleted) — nothing written.');
    }
    $done = $pdo->prepare("SELECT COUNT(*) FROM audit_events WHERE work_order_id = :wo AND event_type = 'data.migration_032'");
    $done->execute([':wo' => M032_ORDER['id']]);
    $r['state'] = (int)$done->fetchColumn() > 0 ? 'already' : 'before';
    $r['totals_before'] = $totals();

    if ($r['state'] === 'before') {
        $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
            + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");
        $lk->execute([':a' => M032_ORDER['id'], ':b' => M032_ORDER['id']]);
        if ((string)$order['status'] === 'approved' || (int)$lk->fetchColumn() > 0) {
            throw new RuntimeException('order ' . M032_ORDER['wo_number'] . ' is approved / certified (locked) — nothing written.');
        }
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        if (!$is($r['totals_before'], M032_TOTALS_BEFORE)) {
            throw new RuntimeException('order ' . M032_ORDER['wo_number'] . ': totals before ' . json_encode($r['totals_before']) . ' ≠ ' . json_encode(M032_TOTALS_BEFORE) . ' (migration 031 first) — nothing written.');
        }

        // every line is priced and checked before the first write
        $why = [];
        $exists = $pdo->prepare('SELECT COUNT(*) FROM wo_boq_items WHERE work_order_id = :wo AND item_code = :c');
        $addC = 0.0;
        $addS = 0.0;
        foreach (M032_ADD as $a) {
            $res = $pricing->resolveItemForOrder($a['code'], $order);
            if (!$res['found'] || $res['target_code'] !== $a['code'] || $res['contractor_price'] === null || (float)$res['contractor_price'] <= 0 || $res['consultant_price'] === null) {
                $why[] = $a['code'] . ': مش مسعّر في كتالوج عقد الأمر (' . json_encode(array_diff_key($res, ['catalog_row' => 1]), JSON_UNESCAPED_UNICODE) . ')';
                continue;
            }
            $exists->execute([':wo' => M032_ORDER['id'], ':c' => $a['code']]);
            if ((int)$exists->fetchColumn() > 0) {
                $why[] = $a['code'] . ': موجود على الأمر من قبل';
            }
            $c = round($a['qty'] * $p2($res['contractor_price']), 2);
            $s = round($a['qty'] * $p2($res['consultant_price']), 2);
            $addC = round($addC + $c, 2);
            $addS = round($addS + $s, 2);
            $r['priced'][$a['code']] = $res + ['line_contractor' => $c, 'line_consultant' => $s];
        }
        if ($why !== []) {
            throw new RuntimeException('order ' . M032_ORDER['wo_number'] . ' — nothing written: ' . implode(' | ', $why));
        }
        $r['expected_after'] = ['contractor' => round(M032_TOTALS_BEFORE['contractor'] + $addC, 2), 'consultant' => round(M032_TOTALS_BEFORE['consultant'] + $addS, 2)];

        $rowStmt = $pdo->prepare('SELECT * FROM wo_boq_items WHERE id = :id AND work_order_id = :wo');
        foreach (M032_ADD as $a) {
            $res = $r['priced'][$a['code']];
            $note = $a['note'] . ' [قرار المالك 2026-12-08: «Apply all three»]';
            $newId = $boqRepo->addItem(M032_ORDER['id'], ['contract_item_id' => $res['catalog_id'], 'item_code' => $a['code'], 'description' => (string)$res['description'], 'unit' => (string)$res['unit'],
                'quantity' => $a['qty'], 'contractor_unit_price' => $res['contractor_price'], 'consultant_unit_price' => $res['consultant_price'],
                'source' => 'manual', 'verification_state' => 'user_reviewed', 'confidence_tier' => 'A', 'source_ref' => M032_SOURCE_REF, 'notes' => $note], $ownerId);
            $rowStmt->execute([':id' => $newId, ':wo' => M032_ORDER['id']]);
            $nr = $rowStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($nr) || (int)$nr['contract_item_id'] !== (int)$res['catalog_id'] || $p2($nr['contractor_unit_price']) !== $p2($res['contractor_price'])
                || $p2($nr['consultant_unit_price']) !== $p2($res['consultant_price']) || $p2($nr['contractor_line_total']) !== $res['line_contractor']) {
                throw new RuntimeException('the added ' . $a['code'] . ' row is not priced from catalog row ' . $res['catalog_id'] . '.');
            }
            $audit->log(M032_ORDER['id'], 'boq.item_added', $ownerId, 'admin', null,
                ['row_id' => $newId, 'item_code' => $a['code'], 'quantity' => (float)$a['qty'], 'contractor_unit_price' => $p2($res['contractor_price']),
                 'consultant_unit_price' => $p2($res['consultant_price']), 'contract_item_id' => (int)$res['catalog_id'], 'source_ref' => M032_SOURCE_REF],
                'قرار المالك 2026-12-08 (' . M032_SPEC . '): ' . $a['note']);
            $r['added'][] = ['id' => $newId, 'code' => $a['code'], 'qty' => $a['qty'], 'ci' => (int)$res['catalog_id'], 'contractor' => $p2($res['contractor_price']),
                'consultant' => $p2($res['consultant_price']), 'line_contractor' => $res['line_contractor'], 'line_consultant' => $res['line_consultant']];
        }

        $boqRepo->recalculateTotals(M032_ORDER['id']);
        $r['totals_after'] = $totals();
        if (!$is($r['totals_after'], $r['expected_after'])) {
            throw new RuntimeException('order ' . M032_ORDER['wo_number'] . ': totals after ' . json_encode($r['totals_after']) . ' ≠ ' . json_encode($r['expected_after']) . ' — rolled back.');
        }
        (new RulesEngine($pdo))->evaluate(M032_ORDER['id']);
        $audit->log(M032_ORDER['id'], 'data.migration_032', $ownerId, 'admin', ['totals' => $r['totals_before']],
            ['added' => $r['added'], 'totals' => $r['totals_after']], 'قرار المالك 2026-12-08 «Apply all three» على أمر 262089911 (' . M032_SPEC . ')');
    } else {
        $r['totals_after'] = $r['totals_before'];
    }

    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 032 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$changed = count($r['added']);
$n2 = static fn($v): string => number_format((float)$v, 2);

// ---- markdown report (a re-run on the applied state keeps the report of the run that changed the data)
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration032', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $L = ['# Migration 032 — ثلاث بنود على أمر 262089911 (مطابقة UDS والمستودع والمخطط)', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- المصدر: `' . M032_SPEC . '` + قرار المالك 2026-12-08 «Apply all three». الأسعار من كتالوج عقد الأمر (`PricingService::resolveItemForOrder`).',
        '- حالة الأمر قبل التشغيل: ' . ($r['state'] === 'before' ? 'البنود مش موجودة (اتضافت)' : 'متطبق من قبل (ولا تغيير)'), '',
        '| الصف | البند | الكمية | صف الكتالوج | سعر المقاول / الاستشاري | قيمة المقاول / الاستشاري |', '|---|---|---:|---|---|---|'];
    foreach ($r['added'] as $x) {
        $L[] = "| {$x['id']} | {$x['code']} | {$x['qty']} | contract_items #{$x['ci']} | {$n2($x['contractor'])} / {$n2($x['consultant'])} | {$n2($x['line_contractor'])} / {$n2($x['line_consultant'])} |";
    }
    $L[] = '';
    $L[] = '| إجمالي الأمر | قبل | بعد |';
    $L[] = '|---|---:|---:|';
    $L[] = '| المقاول | ' . $n2($r['totals_before']['contractor']) . ' | ' . $n2($r['totals_after']['contractor']) . ' |';
    $L[] = '| الاستشاري | ' . $n2($r['totals_before']['consultant']) . ' | ' . $n2($r['totals_after']['consultant']) . ' |';
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 032 on DB={$dbName}: changed={$changed} state={$r['state']}"
    . ($r['expected_after'] !== null ? ' money_gate=' . $n2($r['expected_after']['contractor']) . '/' . $n2($r['expected_after']['consultant']) : '')
    . ' order172_contractor=' . $n2($r['totals_after']['contractor']) . ' order172_consultant=' . $n2($r['totals_after']['consultant']) . "\n";
echo 'report: ' . $reportFile . "\n";
