<?php
declare(strict_types=1);

/**
 * MI PRO Migration 033 — batch 9: take back the drawing-counts save of 2026-12-08 22:04:53 on order 262089911 (id 172).
 * The owner pressed «حفظ أعداد الكروكي» (D-01..D-07) with every count at 0: wo_drawing_counts of 172 was written all 0
 * and the regeneration archived BOQ line 1157 (305020102 MV 500 joints ×19, source 'ocr', user_reviewed — the owner's
 * batch-2 decision 20 → 19) into wo_boq_items_archive (audit data.row_archived, original_ids [1157]). 172 went
 * 1,157,761.74 / 78,666.86 → 1,136,044.74 / 77,220.96 (−19 × 1,143.00 / −19 × 76.10). Owner 2026-12-08 23:30
 * (docs/RECON_172_2026-12-08.md, end): «رجّعه + صلّح القاعدة». The rule is fixed in the same batch
 * (TrenchCalcEngine::saveAndApplyDrawingCounts: a human-decided line is never archived by the regeneration, and a zero
 * save over existing counts / lines needs the explicit confirmation).
 *
 *   1. the archive copy of 1157 must be the one that save made (reason, time, no migration) and its audit event must be
 *      there; no active line of 305020102 and no row 1157 on 172;
 *   2. line 1157 comes back as an active row with EXACTLY the archived row_json (same id, code, quantity, prices, line
 *      totals, review, notes, timestamps — every column of wo_boq_items, nothing typed here); audit data.row_restored;
 *   3. 172 totals are recalculated (BoqRepository::recalculateTotals, as migration 031) and must end at
 *      1,157,761.74 / 78,666.86 (header and sum of lines), else everything is rolled back;
 *   4. wo_drawing_counts of 172: old counts are restored only from an audit event (at or before the save) that recorded
 *      them; none recorded = the row is left as it is and the report says so (no count is ever guessed).
 *
 * Applied once (audit data.migration_033): a re-run writes and checks nothing. --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration033_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/033_restore_drawing_counts_save_order172.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\Database;
use MiPro\RowArchive;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M033_SPEC = 'docs/RECON_172_2026-12-08.md';
const M033_ORDER = ['id' => 172, 'wo_number' => '262089911'];
const M033_REASON = 'حفظ أعداد الكروكي بأصفار (2026-12-08 22:04:53) أرشف السطر المتراجع 305020102 ×19 — قرار المالك 23:30: «رجّعه + صلّح القاعدة»';
/** The archived line and the save that archived it (checked against the archive, never written from here). */
const M033_LINE = ['original_id' => 1157, 'item_code' => '305020102', 'quantity' => 19.0, 'contractor' => 1143.00, 'consultant' => 76.10];
const M033_SAVED_AT = '2026-12-08 22:04:53';
const M033_SAVE_REASON = 'D-01..D-07: حفظ أعداد الكروكي — بنود قواعد الكروكي (ocr) القديمة اتأرشفت قبل التوليد من جديد';
const M033_TOTALS_BEFORE = ['contractor' => 1136044.74, 'consultant' => 77220.96];
const M033_TOTALS_AFTER = ['contractor' => 1157761.74, 'consultant' => 78666.86];

$totals = static function () use ($pdo): array {
    $o = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $o->execute([':id' => M033_ORDER['id']]);
    $row = $o->fetch(PDO::FETCH_ASSOC) ?: ['contractor_total' => null, 'consultant_total' => null];
    $b = $pdo->prepare('SELECT quantity, contractor_unit_price, consultant_unit_price, verification_state FROM wo_boq_items WHERE work_order_id = :id');
    $b->execute([':id' => M033_ORDER['id']]);
    $s = CalculationEngine::summarizeBoq($b->fetchAll(PDO::FETCH_ASSOC));
    return ['contractor' => round((float)$row['contractor_total'], 2), 'consultant' => round((float)$row['consultant_total'], 2),
        'sum_contractor' => round((float)$s['contractor_subtotal'], 2), 'sum_consultant' => round((float)$s['consultant_subtotal'], 2)];
};
$is = static fn(array $t, array $want): bool => abs($t['contractor'] - $want['contractor']) <= 0.01 && abs($t['consultant'] - $want['consultant']) <= 0.01
    && abs($t['sum_contractor'] - $want['contractor']) <= 0.01 && abs($t['sum_consultant'] - $want['consultant']) <= 0.01;
$p2 = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
$countsOf = static function () use ($pdo): ?array {
    $st = $pdo->prepare('SELECT * FROM wo_drawing_counts WHERE work_order_id = :wo LIMIT 1');
    $st->execute([':wo' => M033_ORDER['id']]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
};

$r = ['state' => '', 'archive' => null, 'restored' => null, 'counts' => null, 'counts_events' => [], 'totals_before' => null, 'totals_after' => null];
$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);

$pdo->beginTransaction();
try {
    $o = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id FOR UPDATE');
    $o->execute([':id' => M033_ORDER['id']]);
    $order = $o->fetch(PDO::FETCH_ASSOC);
    if (!is_array($order) || (string)$order['wo_number'] !== M033_ORDER['wo_number'] || $order['deleted_at'] !== null) {
        throw new RuntimeException('order #' . M033_ORDER['id'] . ' is not ' . M033_ORDER['wo_number'] . ' (or deleted) — nothing written.');
    }
    $done = $pdo->prepare("SELECT COUNT(*) FROM audit_events WHERE work_order_id = :wo AND event_type = 'data.migration_033'");
    $done->execute([':wo' => M033_ORDER['id']]);
    $r['state'] = (int)$done->fetchColumn() > 0 ? 'already' : 'before';
    $r['totals_before'] = $totals();
    $r['counts'] = $countsOf();

    if ($r['state'] === 'before') {
        // locked = the batch rule (017 / 018 / 031): approved, an approved version, or a certificate / collection
        $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
            + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");
        $lk->execute([':a' => M033_ORDER['id'], ':b' => M033_ORDER['id']]);
        if ((string)$order['status'] === 'approved' || (int)$lk->fetchColumn() > 0) {
            throw new RuntimeException('order ' . M033_ORDER['wo_number'] . ' is approved / certified (locked) — nothing written.');
        }
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        (new RowArchive($pdo))->requireReady('wo_boq_items');

        // 1. every check before the first write
        $why = [];
        $a = $pdo->prepare('SELECT * FROM wo_boq_items_archive WHERE work_order_id = :wo AND original_id = :oid ORDER BY id DESC LIMIT 1');
        $a->execute([':wo' => M033_ORDER['id'], ':oid' => M033_LINE['original_id']]);
        $arch = $a->fetch(PDO::FETCH_ASSOC);
        $row = is_array($arch) ? json_decode((string)$arch['row_json'], true) : null;
        if (!is_array($arch) || !is_array($row)) {
            $why[] = 'نسخة الأرشيف للسطر ' . M033_LINE['original_id'] . ' مش موجودة (أو row_json مش مقروء)';
        } else {
            $r['archive'] = ['id' => (int)$arch['id'], 'archived_at' => (string)$arch['archived_at'], 'archived_by' => $arch['archived_by'], 'reason' => (string)$arch['reason']];
            if ((string)$arch['archived_at'] !== M033_SAVED_AT || (string)$arch['reason'] !== M033_SAVE_REASON || $arch['migration'] !== null) {
                $why[] = 'نسخة الأرشيف #' . $arch['id'] . ' مش من حفظ أعداد الكروكي ' . M033_SAVED_AT . ' (' . $arch['archived_at'] . ' · ' . mb_substr((string)$arch['reason'], 0, 40) . ' · migration ' . var_export($arch['migration'], true) . ')';
            }
            if ((int)($row['id'] ?? 0) !== M033_LINE['original_id'] || (int)($row['work_order_id'] ?? 0) !== M033_ORDER['id'] || (string)($row['item_code'] ?? '') !== M033_LINE['item_code']
                || abs((float)($row['quantity'] ?? -1) - M033_LINE['quantity']) >= 0.0005 || $p2($row['contractor_unit_price'] ?? null) !== M033_LINE['contractor']
                || $p2($row['consultant_unit_price'] ?? null) !== M033_LINE['consultant'] || (string)($row['verification_state'] ?? '') !== 'user_reviewed'
                || $p2($row['contractor_line_total'] ?? null) !== round(M033_LINE['quantity'] * M033_LINE['contractor'], 2)
                || $p2($row['consultant_line_total'] ?? null) !== round(M033_LINE['quantity'] * M033_LINE['consultant'], 2)) {
                $why[] = 'السطر المؤرشف مش هو المتوقع (' . json_encode(array_intersect_key($row, array_flip(['id', 'work_order_id', 'item_code', 'quantity', 'contractor_unit_price', 'consultant_unit_price', 'contractor_line_total', 'consultant_line_total', 'verification_state'])), JSON_UNESCAPED_UNICODE) . ')';
            }
            // the row comes back column for column: the archived row and the table must have the same columns
            $cols = array_column($pdo->query('SHOW COLUMNS FROM wo_boq_items')->fetchAll(PDO::FETCH_ASSOC), 'Field');
            $missing = array_diff($cols, array_keys($row));
            $extra = array_diff(array_keys($row), $cols);
            if ($missing !== [] || $extra !== []) {
                $why[] = 'أعمدة السطر المؤرشف مش هي أعمدة wo_boq_items (ناقص: ' . implode(',', $missing) . ' · زيادة: ' . implode(',', $extra) . ')';
            }
        }
        $ev = $pdo->prepare("SELECT id FROM audit_events WHERE work_order_id = :wo AND event_type = 'data.row_archived' AND created_at = :at
            AND JSON_CONTAINS(JSON_EXTRACT(after_json, '$.original_ids'), :oid) ORDER BY id");
        $ev->execute([':wo' => M033_ORDER['id'], ':at' => M033_SAVED_AT, ':oid' => (string)M033_LINE['original_id']]);
        $saveEvents = array_map('intval', $ev->fetchAll(PDO::FETCH_COLUMN));
        if (count($saveEvents) !== 1) {
            $why[] = 'حدث الأرشفة (data.row_archived، ' . M033_SAVED_AT . '، السطر ' . M033_LINE['original_id'] . ') مش موجود مرة واحدة (' . json_encode($saveEvents) . ')';
        }
        $act = $pdo->prepare('SELECT id, source, quantity FROM wo_boq_items WHERE work_order_id = :wo AND (item_code = :c OR id = :oid)');
        $act->execute([':wo' => M033_ORDER['id'], ':c' => M033_LINE['item_code'], ':oid' => M033_LINE['original_id']]);
        foreach ($act->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $why[] = "سطر نشط موجود بالفعل على الأمر (#{$x['id']} {$x['source']} ×{$x['quantity']}) — مش هيتضاف سطر تاني";
        }
        $idTaken = $pdo->prepare('SELECT work_order_id FROM wo_boq_items WHERE id = :oid');
        $idTaken->execute([':oid' => M033_LINE['original_id']]);
        if (($w = $idTaken->fetchColumn()) !== false) {
            $why[] = 'الرقم ' . M033_LINE['original_id'] . ' مستخدم في wo_boq_items (أمر #' . $w . ')';
        }
        // 4. older drawing counts of 172: only from an audit event at or before the save that recorded them
        $fields = TrenchCalcEngine::DRAWING_COUNT_FIELDS;
        $like = implode(' OR ', array_map(static fn(string $f): string => "before_json LIKE '%\"{$f}\"%' OR after_json LIKE '%\"{$f}\"%'", $fields));
        $ce = $pdo->prepare("SELECT id, event_type, created_at FROM audit_events WHERE work_order_id = :wo AND created_at <= :at AND ({$like}) ORDER BY id");
        $ce->execute([':wo' => M033_ORDER['id'], ':at' => M033_SAVED_AT]);
        $r['counts_events'] = $ce->fetchAll(PDO::FETCH_ASSOC);
        if ($r['counts_events'] !== []) {
            // a recorded value exists, but its shape is not known to this migration: stop rather than guess
            $why[] = 'فيه أحداث تدقيق فيها أعداد كروكي قديمة (' . implode('، ', array_map(static fn(array $e): string => '#' . $e['id'] . ' ' . $e['event_type'], $r['counts_events']))
                . ') — لازم تتقري وتترجع بنص صريح قبل التشغيل، مش بالتخمين';
        }
        if ($why !== []) {
            throw new RuntimeException('order ' . M033_ORDER['wo_number'] . ' — nothing written: ' . implode(' | ', $why));
        }
        if (!$is($r['totals_before'], M033_TOTALS_BEFORE)) {
            throw new RuntimeException('totals before ' . json_encode($r['totals_before']) . ' ≠ ' . json_encode(M033_TOTALS_BEFORE) . ' — nothing written.');
        }

        // 2. the line back, exactly as archived
        $names = array_keys($row);
        $ins = $pdo->prepare('INSERT INTO wo_boq_items (' . implode(', ', $names) . ') VALUES (:' . implode(', :', $names) . ')');
        $ins->execute(array_combine(array_map(static fn(string $k): string => ':' . $k, $names), array_values($row)));
        $back = $pdo->prepare('SELECT * FROM wo_boq_items WHERE id = :id AND work_order_id = :wo');
        $back->execute([':id' => M033_LINE['original_id'], ':wo' => M033_ORDER['id']]);
        $now = $back->fetch(PDO::FETCH_ASSOC);
        $diff = [];
        foreach ($names as $k) {
            if (!is_array($now) || (string)($now[$k] ?? "\0null") !== (string)($row[$k] ?? "\0null")) {
                $diff[] = $k . ': ' . var_export($row[$k], true) . ' → ' . var_export(is_array($now) ? ($now[$k] ?? null) : null, true);
            }
        }
        if ($diff !== []) {
            throw new RuntimeException('the restored row differs from the archived row_json — rolled back: ' . implode(' | ', $diff));
        }
        $r['restored'] = $now;
        $audit->log(M033_ORDER['id'], 'data.row_restored', $ownerId, 'admin',
            ['table' => 'wo_boq_items_archive', 'archive_id' => (int)$arch['id'], 'original_id' => M033_LINE['original_id'], 'archived_at' => (string)$arch['archived_at'], 'archived_by_event' => $saveEvents[0]],
            ['table' => 'wo_boq_items', 'row_id' => (int)$now['id'], 'item_code' => (string)$now['item_code'], 'quantity' => (float)$now['quantity'],
             'contractor_unit_price' => $p2($now['contractor_unit_price']), 'consultant_unit_price' => $p2($now['consultant_unit_price']),
             'source' => (string)$now['source'], 'verification_state' => (string)$now['verification_state'], 'source_ref' => (string)$now['source_ref'], 'migration' => '033'],
            M033_REASON);

        // 3. totals as migration 031, then the money gate
        $boqRepo->recalculateTotals(M033_ORDER['id']);
        $r['totals_after'] = $totals();
        if (!$is($r['totals_after'], M033_TOTALS_AFTER)) {
            throw new RuntimeException('totals after ' . json_encode($r['totals_after']) . ' ≠ ' . json_encode(M033_TOTALS_AFTER) . ' — rolled back.');
        }
        (new RulesEngine($pdo))->evaluate(M033_ORDER['id']);
        $audit->log(M033_ORDER['id'], 'data.migration_033', $ownerId, 'admin', ['totals' => $r['totals_before'], 'archive_id' => (int)$arch['id']],
            ['restored_row' => M033_LINE['original_id'], 'item_code' => M033_LINE['item_code'], 'totals' => $r['totals_after'],
             'drawing_counts' => 'left as is: no audit event at or before ' . M033_SAVED_AT . ' recorded older counts of this order'], M033_REASON . ' (' . M033_SPEC . ')');
    } else {
        $r['totals_after'] = $r['totals_before'];
    }

    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 033 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$changed = $r['restored'] !== null ? 1 : 0;
$n2 = static fn($v): string => number_format((float)$v, 2);

// ---- markdown report (a re-run on the applied state keeps the report of the run that changed the data)
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration033', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $L = ['# Migration 033 — رجوع السطر 305020102 ×19 على أمر 262089911 بعد حفظ أعداد الكروكي بأصفار', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- السبب: «' . M033_REASON . '» (`' . M033_SPEC . '` آخر الملف). رجوع من الأرشيف، مش إضافة جديدة.',
        '- حالة الأمر قبل التشغيل: ' . ($r['state'] === 'before' ? 'السطر في الأرشيف (رجع نشط)' : 'متطبق من قبل (ولا تغيير)'), ''];
    if ($r['restored'] !== null) {
        $x = $r['restored'];
        $L[] = '## السطر اللي رجع (نفس row_json نسخة الأرشيف #' . $r['archive']['id'] . '، اتأرشف ' . $r['archive']['archived_at'] . ')';
        $L[] = '';
        $L[] = '| الصف | البند | الكمية | سعر المقاول / الاستشاري | القيمة | المصدر | الحالة | source_ref |';
        $L[] = '|---|---|---:|---|---|---|---|---|';
        $L[] = "| {$x['id']} | {$x['item_code']} | {$x['quantity']} | {$n2($x['contractor_unit_price'])} / {$n2($x['consultant_unit_price'])} | {$n2($x['contractor_line_total'])} / {$n2($x['consultant_line_total'])} | {$x['source']} | {$x['verification_state']} | " . str_replace('|', '¦', (string)$x['source_ref']) . ' |';
        $L[] = '';
    }
    $c = $r['counts'];
    $L[] = '## أعداد الكروكي (wo_drawing_counts) لأمر 172';
    $L[] = '';
    $L[] = $c === null ? '- مفيش صف أعداد للأمر.'
        : '- الصف #' . $c['id'] . ' (آخر تعديل ' . $c['updated_at'] . '): ' . implode('، ', array_map(static fn(string $f): string => $f . '=' . (int)$c[$f], TrenchCalcEngine::DRAWING_COUNT_FIELDS)) . '.';
    $L[] = '- **اتساب زي ما هو**: مفيش أي حدث تدقيق على الأمر لحد ' . M033_SAVED_AT . ' مسجّل فيه قيم أعداد قديمة (بحث في before_json / after_json عن '
        . implode(' / ', TrenchCalcEngine::DRAWING_COUNT_FIELDS) . ')، فما فيش مصدر نرجّع منه، وممنوع تخمين أعداد.';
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

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 033 on DB={$dbName}: changed={$changed} state={$r['state']}"
    . ' restored_row=' . ($r['restored'] !== null ? (int)$r['restored']['id'] : 0)
    . ' order172_contractor=' . $n2($r['totals_after']['contractor']) . ' order172_consultant=' . $n2($r['totals_after']['consultant']) . "\n";
echo 'report: ' . $reportFile . "\n";
