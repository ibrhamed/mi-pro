<?php
declare(strict_types=1);

/**
 * MI PRO Migration 028 — batch 7: archive AGAIN the two lines that «إعداد المقايسة التلقائي» re-added to order
 * 252065378 (id 74) on live, 2026-12-08 16:24:52 (admin account) — the same two lines migration 021 archived on the
 * owner's decision of 2026-12-07. Owner 2026-12-08: «مش أنا — أرشفهم» (asked in the pro session).
 *
 * The system gap that re-added them is closed in the same batch: BoqPreparationService::autoPrepare no longer stages a
 * smart suggestion whose code was archived from the same order (BoqRepository::rejectedSuggestionCodes) — an archived
 * suggestion is a rejection. The 16 trench rows the same run rebuilt (3318-3333, same quantities) stay.
 *
 * Same guards as 021: every row must still be exactly as it was added (id, code, quantity, unit price, source, creation
 * time) and the totals must go from 2,577,353.26 / 307,601.85 to 2,576,651.26 / 307,523.85, else nothing is written.
 * Applied once (audit data.migration_028): a re-run writes and checks nothing. --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration028_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/028_rearchive_unwanted_rows_order74.php [--dry-run]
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

const M028_ORDER = ['id' => 74, 'wo_number' => '252065378'];
const M028_REASON = 'إضافة على live من غير قصد المالك (مرة تانية، إعداد تلقائي 2026-12-08 16:24)';
const M028_ADDED_AT = '2026-12-08 16:24:52';
/** row id => [item code, quantity, contractor unit price, source] */
const M028_ROWS = [
    3334 => ['309010515', 13.0, 50.00, 'ocr'],
    3335 => ['307020002', 1.0, 52.00, 'rules'],
];
const M028_TOTALS_BEFORE = ['contractor' => 2577353.26, 'consultant' => 307601.85];
const M028_TOTALS_AFTER = ['contractor' => 2576651.26, 'consultant' => 307523.85];

$totals = static function () use ($pdo): array {
    $o = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $o->execute([':id' => M028_ORDER['id']]);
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
    $o->execute([':id' => M028_ORDER['id']]);
    $order = $o->fetch(PDO::FETCH_ASSOC);
    if (!is_array($order) || (string)$order['wo_number'] !== M028_ORDER['wo_number'] || $order['deleted_at'] !== null) {
        throw new RuntimeException('order #' . M028_ORDER['id'] . ' is not ' . M028_ORDER['wo_number'] . ' (or deleted) — nothing written.');
    }
    $done = $pdo->prepare("SELECT COUNT(*) FROM audit_events WHERE work_order_id = :wo AND event_type = 'data.migration_028'");
    $done->execute([':wo' => M028_ORDER['id']]);
    $state = (int)$done->fetchColumn() > 0 ? 'already' : 'before';
    $before = $totals();

    if ($state === 'before') {
        // locked = the batch rule (017 / 018): approved, an approved version, or a certificate / collection
        $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
            + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");
        $lk->execute([':a' => M028_ORDER['id'], ':b' => M028_ORDER['id']]);
        if ((string)$order['status'] === 'approved' || (int)$lk->fetchColumn() > 0) {
            throw new RuntimeException('order ' . M028_ORDER['wo_number'] . ' is approved / certified (locked) — nothing written.');
        }
        $rowStmt = $pdo->prepare('SELECT * FROM wo_boq_items WHERE id = :id AND work_order_id = :wo FOR UPDATE');
        $why = [];
        foreach (M028_ROWS as $id => [$code, $qty, $price, $source]) {
            $rowStmt->execute([':id' => $id, ':wo' => M028_ORDER['id']]);
            $x = $rowStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($x)) {
                $why[] = "#{$id}: الصف مش موجود" . ($arch->isArchived('wo_boq_items', $id, M028_ORDER['id']) ? ' (متأرشف من مسار تاني)' : '');
            } elseif ((string)$x['item_code'] !== $code || abs((float)$x['quantity'] - $qty) >= 0.0005 || abs((float)$x['contractor_unit_price'] - $price) >= 0.005
                || (string)$x['source'] !== $source || (string)$x['created_at'] !== M028_ADDED_AT) {
                $why[] = "#{$id}: مش زي ما اتضاف ({$x['item_code']} × {$x['quantity']} · {$x['contractor_unit_price']} · {$x['source']} · {$x['created_at']})";
            }
        }
        if ($why !== []) {
            throw new RuntimeException('order ' . M028_ORDER['wo_number'] . ' — nothing written: ' . implode(' | ', $why));
        }
        if (!$is($before, M028_TOTALS_BEFORE)) {
            throw new RuntimeException('totals before ' . json_encode($before) . ' ≠ ' . json_encode(M028_TOTALS_BEFORE) . ' — nothing written.');
        }
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        foreach (array_keys(M028_ROWS) as $id) {
            $row = $boqRepo->archiveItem(M028_ORDER['id'], $id, M028_REASON, $ownerId, '028');
            if ($row === null) {
                throw new RuntimeException("#{$id} was not archived.");
            }
            $audit->log(M028_ORDER['id'], 'data.row_archived', $ownerId, 'admin',
                array_intersect_key($row, array_flip(['id', 'item_code', 'description', 'unit', 'quantity', 'contractor_unit_price', 'consultant_unit_price', 'source', 'source_ref', 'verification_state'])),
                ['table' => 'wo_boq_items', 'archived_to' => RowArchive::archiveTableOf('wo_boq_items'), 'original_id' => $id, 'migration' => '028'], M028_REASON);
            $archived[] = $row;
        }
        if (!$is($totals(), M028_TOTALS_AFTER)) {
            throw new RuntimeException('totals after ' . json_encode($totals()) . ' ≠ ' . json_encode(M028_TOTALS_AFTER) . ' — rolled back.');
        }
        (new RulesEngine($pdo))->evaluate(M028_ORDER['id']);
        $audit->log(M028_ORDER['id'], 'data.migration_028', $ownerId, 'admin', ['totals' => $before], ['archived' => array_keys(M028_ROWS), 'totals' => $totals()], M028_REASON);
    }
    $after = $totals();
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 028 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$L = ['# Migration 028 — أرشفة البندين تاني على أمر 252065378 (رجعوا بالإعداد التلقائي)', '',
    '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
    '- السبب: «' . M028_REASON . '» (قرار المالك 2026-12-08). اتضافت بـ «إعداد المقايسة التلقائي» ' . M028_ADDED_AT . '. أرشفة مش حذف.',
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
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration028', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
// an idempotency re-run (nothing changed) keeps the report of the run that did the work
if (!($state === 'already' && is_file($reportFile))) {
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 028 on DB={$dbName}: changed=" . count($archived) . " state={$state}"
    . ' order74_contractor=' . number_format($after['contractor'], 2) . ' order74_consultant=' . number_format($after['consultant'], 2) . "\n";
echo 'report: ' . $reportFile . "\n";
