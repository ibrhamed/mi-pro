<?php
declare(strict_types=1);

/**
 * MI PRO Migration 026 — owner decision 2026-12-08 on order 262089911 (id 172): the as-built drawing governs three
 * quantities (rule of the owner: everything on the drawing was executed).
 * Source: storage/uploads/wo_172/20261206_054549_7d0f2b72.pdf p.1 (drawing table «تمديد», 2026-07-30), analysis
 * docs/reviewer/team/order262089911_feeders.md.
 *
 *   - row 3220 304010102 7,737 → 8,192 m (LV 4×300);
 *   - row 3225 304010101 540 → 1,036 m (LV 4×185 760 + 4×70 276);
 *   - row 3221 305010302 62 → 64 (32 LV feeders × 2 ends: substation and pillar) — replaces the batch-2 figure of
 *     migration 017 for this row only; 305010301 stays 31.
 *
 * Hand edits (BoqRepository::updateItem → boq.item_edited with the old value, «اليدوي يحكم» M3), source_ref
 * «owner_decision_drawing | was: <old>». Every row must match its «before» exactly, else the run stops (exit 1) and
 * NOTHING is written. Totals must move 1,140,547.74 / 77,378.56 → 1,150,702.74 / 78,135.56 (±0.01), else everything is
 * rolled back. Once applied (audit data.migration_026) a re-run changes nothing. --dry-run applies, measures and rolls
 * back. Writes docs/reports/migration026_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/026_order172_drawing_quantities.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\Database;
use MiPro\RulesEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M026_SPEC = 'docs/reviewer/team/order262089911_feeders.md';
const M026_SOURCE_REF = 'owner_decision_drawing';
const M026_ORDER = ['id' => 172, 'wo_number' => '262089911'];
const M026_TOTALS_BEFORE = ['contractor' => 1140547.74, 'consultant' => 77378.56];
const M026_TOTALS_AFTER = ['contractor' => 1150702.74, 'consultant' => 78135.56];
const M026_EDITS = [
    ['id' => 3220, 'code' => '304010102', 'before' => 7737, 'after' => 8192, 'contractor' => 11.0, 'consultant' => 0.80,
        'source' => 'جدول «تمديد» بمخطط التنفيذ (30-07-2026) ص1: 4×300 = 8192 م'],
    ['id' => 3225, 'code' => '304010101', 'before' => 540, 'after' => 1036, 'contractor' => 9.0, 'consultant' => 0.70,
        'source' => 'جدول «تمديد» بمخطط التنفيذ ص1: 4×185 = 760 م + 4×70 = 276 م'],
    ['id' => 3221, 'code' => '305010302', 'before' => 62, 'after' => 64, 'contractor' => 343.0, 'consultant' => 22.90,
        'source' => '32 مغذي 4×300 × طرفين (المحطة والكبينة) — بيلغي رقم الدفعة 2 للصف ده'],
];

foreach (['wo_boq_items', 'work_orders', 'audit_events', 'users', 'wo_versions', 'wo_financial_lifecycle'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

$t0 = microtime(true);
$r = ['state' => '', 'edits' => [], 'totals_before' => null, 'totals_after' => null, 'findings_before' => [], 'findings_after' => []];

$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);
$p2 = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
$q3 = static fn($v): float => round((float)$v, 3);
$totals = static function () use ($pdo): array {
    $o = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $o->execute([':id' => M026_ORDER['id']]);
    $row = $o->fetch(PDO::FETCH_ASSOC) ?: ['contractor_total' => null, 'consultant_total' => null];
    $b = $pdo->prepare('SELECT quantity, contractor_unit_price, consultant_unit_price, verification_state FROM wo_boq_items WHERE work_order_id = :id');
    $b->execute([':id' => M026_ORDER['id']]);
    $s = CalculationEngine::summarizeBoq($b->fetchAll(PDO::FETCH_ASSOC));
    return ['contractor' => round((float)$row['contractor_total'], 2), 'consultant' => round((float)$row['consultant_total'], 2),
        'sum_contractor' => round((float)$s['contractor_subtotal'], 2), 'sum_consultant' => round((float)$s['consultant_subtotal'], 2)];
};
$is = static fn(array $t, array $want): bool => abs($t['contractor'] - $want['contractor']) <= 0.01 && abs($t['consultant'] - $want['consultant']) <= 0.01
    && abs($t['sum_contractor'] - $want['contractor']) <= 0.01 && abs($t['sum_consultant'] - $want['consultant']) <= 0.01;
$findings = static function () use ($pdo): array {
    $w = $pdo->prepare('SELECT rule_code, severity, message FROM wo_warnings WHERE work_order_id = :wo ORDER BY rule_code');
    $w->execute([':wo' => M026_ORDER['id']]);
    return $w->fetchAll(PDO::FETCH_ASSOC);
};

$pdo->beginTransaction();
try {
    $o = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id FOR UPDATE');
    $o->execute([':id' => M026_ORDER['id']]);
    $order = $o->fetch(PDO::FETCH_ASSOC);
    if (!is_array($order) || (string)$order['wo_number'] !== M026_ORDER['wo_number'] || $order['deleted_at'] !== null) {
        throw new RuntimeException('order #' . M026_ORDER['id'] . ' is not ' . M026_ORDER['wo_number'] . ' (or deleted) — nothing written.');
    }
    $done = $pdo->prepare("SELECT COUNT(*) FROM audit_events WHERE work_order_id = :wo AND event_type = 'data.migration_026'");
    $done->execute([':wo' => M026_ORDER['id']]);
    $r['state'] = (int)$done->fetchColumn() > 0 ? 'already' : 'before';
    $r['totals_before'] = $totals();

    if ($r['state'] === 'before') {
        $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a) AS versions,
            (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending') AS certified");
        $lk->execute([':a' => M026_ORDER['id'], ':b' => M026_ORDER['id']]);
        $lock = $lk->fetch(PDO::FETCH_ASSOC);
        if ((string)$order['status'] === 'approved' || (int)$lock['versions'] > 0 || (int)$lock['certified'] > 0) {
            throw new RuntimeException('order ' . M026_ORDER['wo_number'] . ' is approved / has an approved version / is certified — nothing written.');
        }
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        if (!$is($r['totals_before'], M026_TOTALS_BEFORE)) {
            throw new RuntimeException('order ' . M026_ORDER['wo_number'] . ': totals before ' . json_encode($r['totals_before']) . ' ≠ ' . json_encode(M026_TOTALS_BEFORE) . ' — nothing written.');
        }

        // every row is checked before the first write
        $rowStmt = $pdo->prepare('SELECT * FROM wo_boq_items WHERE id = :id AND work_order_id = :wo FOR UPDATE');
        $rows = [];
        $why = [];
        foreach (M026_EDITS as $e) {
            $rowStmt->execute([':id' => $e['id'], ':wo' => M026_ORDER['id']]);
            $x = $rowStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($x) || trim((string)$x['item_code']) !== $e['code'] || abs($q3($x['quantity']) - $e['before']) >= 0.0005
                || $p2($x['contractor_unit_price']) !== $e['contractor'] || $p2($x['consultant_unit_price']) !== $e['consultant']) {
                $why[] = '#' . $e['id'] . ': مش ' . $e['code'] . ' × ' . $e['before'] . ' بسعر ' . $e['contractor'] . ' / ' . $e['consultant']
                    . (is_array($x) ? ' (' . $x['item_code'] . ' × ' . $q3($x['quantity']) . ' ' . $x['contractor_unit_price'] . '/' . $x['consultant_unit_price'] . ')' : ' (الصف مش موجود)');
                continue;
            }
            $rows[$e['id']] = $x;
        }
        if ($why !== []) {
            throw new RuntimeException('order ' . M026_ORDER['wo_number'] . ' is not in the expected state — nothing written: ' . implode(' | ', $why));
        }

        (new RulesEngine($pdo))->evaluate(M026_ORDER['id']);
        $r['findings_before'] = $findings();

        foreach (M026_EDITS as $e) {
            $x = $rows[$e['id']];
            $mark = '[قرار المالك 2026-12-08 (المخطط): ' . $e['before'] . ' ← ' . $e['after'] . ' = ' . $e['source'] . ']';
            // the decision mark goes first: the old note (engine counts) may fill the 500 characters
            $notes = \MiPro\Helpers::strSub($mark . ' ' . trim((string)($x['notes'] ?? '')), 0, 500);
            $reason = 'قرار المالك 2026-12-08 (المخطط): ' . $e['code'] . ' ' . $e['before'] . ' ← ' . $e['after'] . ' — ' . $e['source'] . ' (' . M026_SPEC . ')';
            $boqRepo->updateItem(M026_ORDER['id'], $e['id'], (float)$e['after'], (float)$x['contractor_unit_price'], (float)$x['consultant_unit_price'], $notes, $ownerId, true, BoqRepository::MANUAL_EDIT_EVENT, $reason);
            $oldRef = trim((string)($x['source_ref'] ?? ''));
            $newRef = mb_substr(M026_SOURCE_REF . ($oldRef !== '' ? ' | was: ' . $oldRef : ''), 0, 180);
            $pdo->prepare('UPDATE wo_boq_items SET source_ref = :s WHERE id = :id AND work_order_id = :wo')
                ->execute([':s' => $newRef, ':id' => $e['id'], ':wo' => M026_ORDER['id']]);
            $r['edits'][] = ['id' => $e['id'], 'code' => $e['code'], 'before' => $e['before'], 'after' => $e['after'],
                'contractor' => $e['contractor'], 'consultant' => $e['consultant'], 'source' => $e['source'], 'source_ref_before' => $oldRef];
        }

        $boqRepo->recalculateTotals(M026_ORDER['id']);
        $r['totals_after'] = $totals();
        if (!$is($r['totals_after'], M026_TOTALS_AFTER)) {
            throw new RuntimeException('order ' . M026_ORDER['wo_number'] . ': totals after ' . json_encode($r['totals_after']) . ' ≠ ' . json_encode(M026_TOTALS_AFTER) . ' — rolled back.');
        }
        (new RulesEngine($pdo))->evaluate(M026_ORDER['id']);
        $r['findings_after'] = $findings();
        $audit->log(M026_ORDER['id'], 'data.migration_026', $ownerId, 'admin', ['totals' => $r['totals_before']],
            ['edited' => array_column($r['edits'], 'id'), 'totals' => $r['totals_after']],
            'قرار المالك 2026-12-08: كميات مخطط التنفيذ لأمر 262089911 (' . M026_SPEC . ')');
    } else {
        $r['totals_after'] = $r['totals_before'];
        $r['findings_before'] = $r['findings_after'] = $findings();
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
    fwrite(STDERR, 'MIGRATION 026 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);
$changed = count($r['edits']);
$n2 = static fn($v): string => number_format((float)$v, 2);

// ---- markdown report (a re-run on the applied state keeps the report of the run that changed the data)
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration026', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 026 — كميات مخطط التنفيذ على أمر 262089911';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- المصدر: `' . M026_SPEC . '` + قرار المالك 2026-12-08.';
    $L[] = '- حالة الأمر قبل التشغيل: **' . ($r['state'] === 'before' ? 'قبل القرار' : 'متطبق من قبل (ولا تغيير)') . '**. القيم القديمة في سجل التدقيق (`boq.item_edited`) وفي `source_ref`.';
    $L[] = '';
    $L[] = '| الصف | البند | الكمية | سعر المقاول / الاستشاري | المصدر |';
    $L[] = '|---|---|---|---|---|';
    foreach ($r['edits'] as $x) {
        $L[] = "| {$x['id']} | {$x['code']} | {$x['before']} ← **{$x['after']}** | {$n2($x['contractor'])} / {$n2($x['consultant'])} | {$x['source']} |";
    }
    $L[] = '';
    $L[] = '| الإجمالي | قبل | بعد |';
    $L[] = '|---|---:|---:|';
    $L[] = '| المقاول | ' . $n2($r['totals_before']['contractor']) . ' | ' . $n2($r['totals_after']['contractor']) . ' |';
    $L[] = '| الاستشاري | ' . $n2($r['totals_before']['consultant']) . ' | ' . $n2($r['totals_after']['consultant']) . ' |';
    foreach (['findings_before' => 'تنبيهات الأمر قبل', 'findings_after' => 'تنبيهات الأمر بعد'] as $k => $title) {
        $L[] = '';
        $L[] = '## ' . $title;
        $L[] = '';
        foreach ($r[$k] as $w) {
            $L[] = '- `' . $w['rule_code'] . '` (' . $w['severity'] . '): ' . $w['message'];
        }
        if ($r[$k] === []) {
            $L[] = '- ولا حاجة.';
        }
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 026 on DB={$dbName}: changed={$changed} state={$r['state']} rows_edited={$changed}"
    . ' order172_contractor=' . $n2($r['totals_after']['contractor']) . ' order172_consultant=' . $n2($r['totals_after']['consultant']) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
