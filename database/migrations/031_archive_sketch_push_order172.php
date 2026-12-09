<?php
declare(strict_types=1);

/**
 * MI PRO Migration 031 — batch 8: take back the sketch push on order 262089911 (id 172). On live, 2026-12-08 19:22:38,
 * «نقل أطوال الكروكي إلى جدول الحفريات» (audit 1744 ocr.pushed_to_trench, document 66) added trench rows 649 (7,971 m
 * ترابي), 650 (4 m بلاط) and 651 (9 m بلاط) on top of the 198 detailed drawing segments (8,081 m) — the same lengths
 * again. The recalculations of 19:25 and 20:01 then doubled the trench lines (301010201: 2,604 → 10,588) and 172 went
 * 1,150,702.74 / 78,135.56 → 1,678,529.80 / 111,792.62. Owner 2026-12-08: «Not intended — archive».
 *
 *   1. rows 649 / 650 / 651 must still be exactly as the push added them (id, length, layer, sketch tag, creation time);
 *   2. each one is archived (TrenchCalcEngine::archiveTrenchRow → wo_trench_rows_archive, reason, migration 031);
 *   3. the trench calculation of 172 runs again (calculateAndSyncBoq, migration 031: its replaced lines are archived);
 *   4. the regenerated line of the same item, quantity and prices as the one the owner had reviewed before 19:22
 *      (wo_boq_items_archive, original ids 3309–3313) gets that review back (BoqRepository::carryReview);
 *   5. 172 must end at 1,150,702.74 / 78,135.56 (header and sum of lines), else everything is rolled back and the
 *      message lists the trench lines that differ from 3309–3313. Nothing is forced.
 * The system gap is closed in the same batch: a sketch push is refused when the order already has detailed drawing
 * segments (TrenchCalcEngine::addExtractedRows / detailedSegmentCount).
 *
 * Applied once (audit data.migration_031): a re-run writes and checks nothing. --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration031_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/031_archive_sketch_push_order172.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\RowArchive;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M031_ORDER = ['id' => 172, 'wo_number' => '262089911'];
const M031_REASON = 'نقل أطوال الكروكي (2026-12-08 19:22، مستند 66) كرر أطوال المخطط المفصّلة — قرار المالك: مش مقصود، يتأرشف';
const M031_ADDED_AT = '2026-12-08 19:22:38';
const M031_DOC = 66;
/** trench row id => [length m, street layer, sketch tag] */
const M031_ROWS = [
    649 => [7971.00, 'ترابي', '[sketch:doc66#1:NG]'],
    650 => [4.00, 'بلاط', '[sketch:doc66#2:T]'],
    651 => [9.00, 'بلاط', '[sketch:doc66#3:I]'],
];
/** The trench lines of 172 before the push: archived by the recalculation of 19:25:45 (original ids). */
const M031_PRE_PUSH_LINES = [3309, 3310, 3311, 3312, 3313];
const M031_TOTALS_BEFORE = ['contractor' => 1678529.80, 'consultant' => 111792.62];
const M031_TOTALS_AFTER = ['contractor' => 1150702.74, 'consultant' => 78135.56];

$totals = static function () use ($pdo): array {
    $o = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $o->execute([':id' => M031_ORDER['id']]);
    $row = $o->fetch(PDO::FETCH_ASSOC) ?: ['contractor_total' => null, 'consultant_total' => null];
    $b = $pdo->prepare('SELECT quantity, contractor_unit_price, consultant_unit_price, verification_state FROM wo_boq_items WHERE work_order_id = :id');
    $b->execute([':id' => M031_ORDER['id']]);
    $s = CalculationEngine::summarizeBoq($b->fetchAll(PDO::FETCH_ASSOC));
    return ['contractor' => round((float)$row['contractor_total'], 2), 'consultant' => round((float)$row['consultant_total'], 2),
        'sum_contractor' => round((float)$s['contractor_subtotal'], 2), 'sum_consultant' => round((float)$s['consultant_subtotal'], 2)];
};
$is = static fn(array $t, array $want): bool => abs($t['contractor'] - $want['contractor']) <= 0.01 && abs($t['consultant'] - $want['consultant']) <= 0.01
    && abs($t['sum_contractor'] - $want['contractor']) <= 0.01 && abs($t['sum_consultant'] - $want['consultant']) <= 0.01;
$q3 = static fn($v): float => round((float)$v, 3);
$p2 = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
// the trench lines the engine generated on 172 now: code => line
$trenchLines = static function () use ($pdo): array {
    $st = $pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :wo AND source = \'rules\' AND source_ref LIKE :pfx ORDER BY item_code, id');
    $st->execute([':wo' => M031_ORDER['id'], ':pfx' => TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF . '%']);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
        $out[(string)$x['item_code']] = $x;
    }
    return $out;
};
// the reviewed trench lines of before the push, from the archive: code => row as it was
$preLines = static function () use ($pdo): array {
    $in = implode(',', array_map('intval', M031_PRE_PUSH_LINES));
    $st = $pdo->prepare("SELECT original_id, row_json FROM wo_boq_items_archive WHERE work_order_id = :wo AND original_id IN ({$in}) ORDER BY id");
    $st->execute([':wo' => M031_ORDER['id']]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $row = json_decode((string)$a['row_json'], true);
        if (is_array($row)) {
            $out[(string)$row['item_code']] = $row + ['id' => (int)$a['original_id']];
        }
    }
    return $out;
};

$r = ['state' => '', 'archived' => [], 'recalc' => null, 'review_restored' => [], 'lines' => [], 'pre' => [], 'totals_before' => null, 'totals_after' => null];
$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);
$trench = new TrenchCalcEngine($pdo, new CatalogRepository($pdo), $boqRepo);

$pdo->beginTransaction();
try {
    $o = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id FOR UPDATE');
    $o->execute([':id' => M031_ORDER['id']]);
    $order = $o->fetch(PDO::FETCH_ASSOC);
    if (!is_array($order) || (string)$order['wo_number'] !== M031_ORDER['wo_number'] || $order['deleted_at'] !== null) {
        throw new RuntimeException('order #' . M031_ORDER['id'] . ' is not ' . M031_ORDER['wo_number'] . ' (or deleted) — nothing written.');
    }
    $done = $pdo->prepare("SELECT COUNT(*) FROM audit_events WHERE work_order_id = :wo AND event_type = 'data.migration_031'");
    $done->execute([':wo' => M031_ORDER['id']]);
    $r['state'] = (int)$done->fetchColumn() > 0 ? 'already' : 'before';
    $r['totals_before'] = $totals();

    if ($r['state'] === 'before') {
        // locked = the batch rule (017 / 018): approved, an approved version, or a certificate / collection
        $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
            + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");
        $lk->execute([':a' => M031_ORDER['id'], ':b' => M031_ORDER['id']]);
        if ((string)$order['status'] === 'approved' || (int)$lk->fetchColumn() > 0) {
            throw new RuntimeException('order ' . M031_ORDER['wo_number'] . ' is approved / certified (locked) — nothing written.');
        }
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }

        // every row is checked before the first write
        $rowStmt = $pdo->prepare('SELECT * FROM wo_trench_rows WHERE id = :id AND work_order_id = :wo FOR UPDATE');
        $arch = new RowArchive($pdo);
        $why = [];
        foreach (M031_ROWS as $id => [$len, $layer, $tag]) {
            $rowStmt->execute([':id' => $id, ':wo' => M031_ORDER['id']]);
            $x = $rowStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($x)) {
                $why[] = "#{$id}: الصف مش موجود" . ($arch->isArchived('wo_trench_rows', $id, M031_ORDER['id']) ? ' (متأرشف من مسار تاني)' : '');
            } elseif (abs((float)$x['length_m'] - $len) >= 0.005 || trim((string)$x['street_layer']) !== $layer || (string)$x['created_at'] !== M031_ADDED_AT
                || !TrenchCalcEngine::isAutoExtracted($x) || !str_contains((string)$x['notes'], $tag) || trim((string)($x['ext_key'] ?? '')) !== ''
                || (int)($x['calc_excluded'] ?? 0) !== 0) {
                $why[] = "#{$id}: مش زي ما اتضاف ({$x['street_layer']} {$x['length_m']} م · {$x['created_at']} · " . mb_substr((string)$x['notes'], -24) . ')';
            }
        }
        $pushed = $pdo->prepare("SELECT COUNT(*) FROM audit_events WHERE work_order_id = :wo AND event_type = 'ocr.pushed_to_trench'
            AND created_at = :at AND JSON_UNQUOTE(JSON_EXTRACT(after_json, '$.doc_id')) = :doc");
        $pushed->execute([':wo' => M031_ORDER['id'], ':at' => M031_ADDED_AT, ':doc' => (string)M031_DOC]);
        if ((int)$pushed->fetchColumn() !== 1) {
            $why[] = 'سجل النقل (ocr.pushed_to_trench، مستند ' . M031_DOC . '، ' . M031_ADDED_AT . ') مش موجود';
        }
        $r['pre'] = $preLines();
        if (count($r['pre']) !== count(M031_PRE_PUSH_LINES)) {
            $why[] = 'سطور الحفر قبل النقل (' . implode('، ', M031_PRE_PUSH_LINES) . ') مش كلها في الأرشيف';
        }
        if ($why !== []) {
            throw new RuntimeException('order ' . M031_ORDER['wo_number'] . ' — nothing written: ' . implode(' | ', $why));
        }
        if (!$is($r['totals_before'], M031_TOTALS_BEFORE)) {
            throw new RuntimeException('totals before ' . json_encode($r['totals_before']) . ' ≠ ' . json_encode(M031_TOTALS_BEFORE) . ' — nothing written.');
        }

        foreach (array_keys(M031_ROWS) as $id) {
            $row = $trench->archiveTrenchRow(M031_ORDER['id'], $id, M031_REASON, $ownerId, '031');
            if ($row === null) {
                throw new RuntimeException("trench row #{$id} was not archived.");
            }
            $audit->log(M031_ORDER['id'], 'data.row_archived', $ownerId, 'admin',
                array_intersect_key($row, array_flip(['id', 'street_layer', 'soil_type', 'lv_cables', 'mv_cables', 'length_m', 'notes', 'source_ref', 'confidence_tier', 'calc_excluded'])),
                ['table' => 'wo_trench_rows', 'archived_to' => RowArchive::archiveTableOf('wo_trench_rows'), 'original_id' => $id, 'migration' => '031'], M031_REASON);
            $r['archived'][] = $row;
        }

        $r['recalc'] = $trench->calculateAndSyncBoq(M031_ORDER['id'], $ownerId, '031');

        // the line the owner had reviewed before the push: same item, quantity and prices → its review comes back
        foreach ($trenchLines() as $code => $line) {
            $old = $r['pre'][$code] ?? null;
            if ($old !== null && (string)$line['verification_state'] === 'auto_extracted' && $q3($line['quantity']) === $q3($old['quantity'])
                && $p2($line['contractor_unit_price']) === $p2($old['contractor_unit_price']) && $p2($line['consultant_unit_price']) === $p2($old['consultant_unit_price'])
                && $boqRepo->carryReview(M031_ORDER['id'], (int)$line['id'], $old)) {
                $r['review_restored'][] = ['old_id' => (int)$old['id'], 'new_id' => (int)$line['id'], 'item_code' => $code];
            }
        }
        $r['lines'] = $trenchLines();

        $boqRepo->recalculateTotals(M031_ORDER['id']);
        $r['totals_after'] = $totals();
        if (!$is($r['totals_after'], M031_TOTALS_AFTER)) {
            $diff = [];
            foreach (array_unique(array_merge(array_keys($r['pre']), array_keys($r['lines']))) as $code) {
                $a = $r['pre'][$code] ?? null;
                $b = $r['lines'][$code] ?? null;
                if ($a === null || $b === null || $q3($a['quantity']) !== $q3($b['quantity']) || $p2($a['contractor_line_total']) !== $p2($b['contractor_line_total'])
                    || $p2($a['consultant_line_total']) !== $p2($b['consultant_line_total'])) {
                    $diff[] = $code . ': قبل النقل ' . ($a === null ? '—' : $q3($a['quantity']) . ' = ' . $a['contractor_line_total'] . ' / ' . $a['consultant_line_total'])
                        . ' · بعد إعادة الحساب ' . ($b === null ? '—' : $q3($b['quantity']) . ' = ' . $b['contractor_line_total'] . ' / ' . $b['consultant_line_total']);
                }
            }
            throw new RuntimeException('totals after ' . json_encode($r['totals_after']) . ' ≠ ' . json_encode(M031_TOTALS_AFTER) . ' — rolled back. Trench lines vs before the push: '
                . ($diff === [] ? 'no difference (the gap is in another line)' : implode(' | ', $diff)));
        }
        (new RulesEngine($pdo))->evaluate(M031_ORDER['id']);
        $audit->log(M031_ORDER['id'], 'data.migration_031', $ownerId, 'admin', ['totals' => $r['totals_before']],
            ['archived_trench_rows' => array_keys(M031_ROWS), 'boq_archived' => array_column($r['recalc']['archived'] ?? [], 'id'),
             'review_restored' => $r['review_restored'], 'totals' => $r['totals_after']], M031_REASON);
    } else {
        $r['totals_after'] = $r['totals_before'];
    }

    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 031 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$changed = count($r['archived']);
$n2 = static fn($v): string => number_format((float)$v, 2);

// ---- markdown report (a re-run on the applied state keeps the report of the run that changed the data)
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration031', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $L = ['# Migration 031 — أرشفة صفوف الكروكي المكررة على أمر 262089911 وإعادة حساب الحفر', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- السبب: «' . M031_REASON . '». النقل: ' . M031_ADDED_AT . ' (سجل التدقيق `ocr.pushed_to_trench`، مستند ' . M031_DOC . '). أرشفة مش حذف.',
        '- حالة الأمر قبل التشغيل: ' . ($r['state'] === 'before' ? 'الصفوف موجودة (اتأرشفت)' : 'متطبق من قبل (ولا تغيير)'), '',
        '## صفوف الحفر المتأرشفة', '', '| الصف | الطبقة | الطول (م) | المصدر |', '|---|---|---:|---|'];
    foreach ($r['archived'] as $x) {
        $L[] = "| {$x['id']} | {$x['street_layer']} | {$x['length_m']} | " . (preg_match('/\[sketch:[^\]]+\]/u', (string)$x['notes'], $m) ? $m[0] : '') . ' |';
    }
    $L[] = '';
    $L[] = '## سطور الحفر: قبل النقل (الأرشيف ' . implode('، ', M031_PRE_PUSH_LINES) . ') وبعد إعادة الحساب';
    $L[] = '';
    $L[] = '| البند | قبل النقل | بعد إعادة الحساب | الحالة |';
    $L[] = '|---|---:|---:|---|';
    foreach (array_unique(array_merge(array_keys($r['pre']), array_keys($r['lines']))) as $code) {
        $a = $r['pre'][$code] ?? null;
        $b = $r['lines'][$code] ?? null;
        $L[] = "| {$code} | " . ($a === null ? '—' : $q3($a['quantity']) . ' = ' . $n2($a['contractor_line_total'])) . ' | '
            . ($b === null ? '—' : $q3($b['quantity']) . ' = ' . $n2($b['contractor_line_total'])) . ' | ' . ($b['verification_state'] ?? '—') . ' |';
    }
    foreach ($r['review_restored'] as $x) {
        $L[] = '';
        $L[] = "- المراجعة رجعت للبند {$x['item_code']} (الصف #{$x['new_id']}) من الصف #{$x['old_id']} اللي المالك كان راجعه قبل النقل (نفس البند والكمية والسعر).";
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

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 031 on DB={$dbName}: changed={$changed} state={$r['state']}"
    . ' trench_archived=' . $changed . ' review_restored=' . count($r['review_restored'])
    . ' order172_contractor=' . $n2($r['totals_after']['contractor']) . ' order172_consultant=' . $n2($r['totals_after']['consultant']) . "\n";
echo 'report: ' . $reportFile . "\n";
