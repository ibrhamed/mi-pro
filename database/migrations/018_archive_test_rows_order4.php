<?php
declare(strict_types=1);

/**
 * MI PRO Migration 018 — batch 2: archive the four lines added to order 252042997 (id 4) as a test on live
 * (owner's decision 2026-12-07: «مش أنا، أرشفهم»).
 *
 * The lines: «apply smart suggestions» (S-04 history, tier C, quantity 1) by the shared admin account on 2026-12-07
 * 12:09:00 (audit_events boq.smart_suggestions_applied, estimated_value 503). Archive, never a delete
 * (BoqRepository::archiveItem → wo_boq_items_archive + audit data.row_archived). The suggestion.applied events and
 * wo_suggestion_feedback rows stay as the record of what happened (LearningService learns from «edited» only).
 *
 * Every row must still be exactly as it was added (id, code, quantity, unit price, source, creation time), else nothing
 * is written. The order's totals must go from 4,573,617.02 / 548,819.91 to 4,573,114.02 / 548,773.69 (the figures
 * after batch 1), else rolled back. Applied once (audit data.migration_018): a re-run writes and checks nothing.
 * --dry-run applies, measures and rolls back. Writes docs/reports/migration018_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/018_archive_test_rows_order4.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\Database;
use MiPro\RowArchive;
use MiPro\RulesEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M018_ORDER = ['id' => 4, 'wo_number' => '252042997'];
const M018_REASON = 'إضافة اختبارية على live';
const M018_ADDED_AT = '2026-12-07 12:09:00';
/** row id => [item code, contractor unit price] — each was added with quantity 1 */
const M018_ROWS = [
    3267 => ['305010101', 242.00],
    3268 => ['506000007', 97.00],
    3269 => ['307030001', 95.00],
    3270 => ['301010206', 69.00],
];
const M018_TOTALS_BEFORE = ['contractor' => 4573617.02, 'consultant' => 548819.91];
const M018_TOTALS_AFTER = ['contractor' => 4573114.02, 'consultant' => 548773.69];

$totals = static function () use ($pdo): array {
    $o = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $o->execute([':id' => M018_ORDER['id']]);
    $row = $o->fetch(PDO::FETCH_ASSOC);
    return ['contractor' => round((float)($row['contractor_total'] ?? 0), 2), 'consultant' => round((float)($row['consultant_total'] ?? 0), 2)];
};
$is = static fn(array $t, array $want): bool => abs($t['contractor'] - $want['contractor']) <= 0.01 && abs($t['consultant'] - $want['consultant']) <= 0.01;

$archived = [];
$state = '';
$boqRepo = new BoqRepository($pdo);
$audit = new AuditLogger($pdo);
$arch = new RowArchive($pdo);

$pdo->beginTransaction();
try {
    $o = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id FOR UPDATE');
    $o->execute([':id' => M018_ORDER['id']]);
    $order = $o->fetch(PDO::FETCH_ASSOC);
    if (!is_array($order) || (string)$order['wo_number'] !== M018_ORDER['wo_number'] || $order['deleted_at'] !== null) {
        throw new RuntimeException('order #' . M018_ORDER['id'] . ' is not ' . M018_ORDER['wo_number'] . ' (or deleted) — nothing written.');
    }
    // one-off: once applied (its audit event, written in the same transaction) a re-run checks and writes nothing, so a
    // later legitimate edit or approval of the order never turns the re-run (tests\run_tests.ps1) into a failure
    $done = $pdo->prepare("SELECT COUNT(*) FROM audit_events WHERE work_order_id = :wo AND event_type = 'data.migration_018'");
    $done->execute([':wo' => M018_ORDER['id']]);
    $state = (int)$done->fetchColumn() > 0 ? 'already' : 'before';
    $before = $totals();

    if ($state === 'before') {
        // locked = the batch rule (017 / recalc_all): approved, an approved version, or a certificate / collection
        $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
            + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");
        $lk->execute([':a' => M018_ORDER['id'], ':b' => M018_ORDER['id']]);
        if ((string)$order['status'] === 'approved' || (int)$lk->fetchColumn() > 0) {
            throw new RuntimeException('order ' . M018_ORDER['wo_number'] . ' is approved / certified (locked) — nothing written.');
        }
        $rowStmt = $pdo->prepare('SELECT * FROM wo_boq_items WHERE id = :id AND work_order_id = :wo FOR UPDATE');
        $why = [];
        foreach (M018_ROWS as $id => [$code, $price]) {
            $rowStmt->execute([':id' => $id, ':wo' => M018_ORDER['id']]);
            $x = $rowStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($x)) {
                $why[] = "#{$id}: الصف مش موجود" . ($arch->isArchived('wo_boq_items', $id, M018_ORDER['id']) ? ' (متأرشف من مسار تاني)' : '');
            } elseif ((string)$x['item_code'] !== $code || abs((float)$x['quantity'] - 1.0) >= 0.0005 || abs((float)$x['contractor_unit_price'] - $price) >= 0.005
                || (string)$x['source'] !== 'rules' || (string)$x['created_at'] !== M018_ADDED_AT) {
                $why[] = "#{$id}: مش زي ما اتضاف ({$x['item_code']} × {$x['quantity']} · {$x['contractor_unit_price']} · {$x['source']} · {$x['created_at']})";
            }
        }
        if ($why !== []) {
            throw new RuntimeException('order ' . M018_ORDER['wo_number'] . ' — nothing written: ' . implode(' | ', $why));
        }
        if (!$is($before, M018_TOTALS_BEFORE)) {
            throw new RuntimeException('totals before ' . json_encode($before) . ' ≠ ' . json_encode(M018_TOTALS_BEFORE) . ' — nothing written.');
        }
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        foreach (array_keys(M018_ROWS) as $id) {
            $row = $boqRepo->archiveItem(M018_ORDER['id'], $id, M018_REASON, $ownerId, '018');
            if ($row === null) {
                throw new RuntimeException("#{$id} was not archived.");
            }
            $audit->log(M018_ORDER['id'], 'data.row_archived', $ownerId, 'admin',
                array_intersect_key($row, array_flip(['id', 'item_code', 'description', 'unit', 'quantity', 'contractor_unit_price', 'consultant_unit_price', 'source', 'source_ref', 'verification_state'])),
                ['table' => 'wo_boq_items', 'archived_to' => RowArchive::archiveTableOf('wo_boq_items'), 'original_id' => $id, 'migration' => '018'], M018_REASON);
            $archived[] = $row;
        }
        if (!$is($totals(), M018_TOTALS_AFTER)) {
            throw new RuntimeException('totals after ' . json_encode($totals()) . ' ≠ ' . json_encode(M018_TOTALS_AFTER) . ' — rolled back.');
        }
        (new RulesEngine($pdo))->evaluate(M018_ORDER['id']);
        $audit->log(M018_ORDER['id'], 'data.migration_018', $ownerId, 'admin', ['totals' => $before], ['archived' => array_keys(M018_ROWS), 'totals' => $totals()], M018_REASON);
    }
    $after = $totals();
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 018 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$L = ['# Migration 018 — أرشفة 4 بنود اختبارية على أمر 252042997', '',
    '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
    '- السبب: «' . M018_REASON . '» (قرار المالك 2026-12-07). اتضافت بـ «تطبيق المقترحات الذكية» ' . M018_ADDED_AT . '. أرشفة مش حذف.',
    '- حالة الأمر قبل التشغيل: ' . ($state === 'before' ? 'البنود موجودة (اتأرشفت)' : 'متأرشفة من قبل (ولا تغيير)'), '',
    '| الصف | البند | الكمية | قيمة المقاول | قيمة الاستشاري |', '|---|---|---|---|---|'];
foreach ($archived as $x) {
    $L[] = "| {$x['id']} | {$x['item_code']} | {$x['quantity']} | " . number_format((float)$x['contractor_line_total'], 2) . ' | ' . number_format((float)$x['consultant_line_total'], 2) . ' |';
}
$L[] = '';
$L[] = '| إجمالي الأمر | قبل | بعد |';
$L[] = '|---|---|---|';
$L[] = '| المقاول | ' . number_format($before['contractor'], 2) . ' | ' . number_format($after['contractor'], 2) . ' |';
$L[] = '| الاستشاري | ' . number_format($before['consultant'], 2) . ' | ' . number_format($after['consultant'], 2) . ' |';
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration018', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
file_put_contents($reportFile, implode("\n", $L) . "\n");

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 018 on DB={$dbName}: changed=" . count($archived) . " state={$state}"
    . ' order4_contractor=' . number_format($after['contractor'], 2) . ' order4_consultant=' . number_format($after['consultant'], 2) . "\n";
echo 'report: ' . $reportFile . "\n";
