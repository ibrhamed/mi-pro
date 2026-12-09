<?php
declare(strict_types=1);

/**
 * MI PRO Migration 030 — batch 8: archive AGAIN line 307020002 on order 252065378 (id 74). The owner archived it twice
 * (migrations 021 and 028); it came back on live 2026-12-08 19:07:55 by applying that single suggestion by code (audit
 * events 1739 / 1740). The gap is closed in the same batch: a removed code is not offered as a suggestion on that order
 * and POST /orders/{id}/suggestions/apply refuses it (BoqRepository::rejectedSuggestionCodes).
 *
 * Same guards as 028: the row must still be exactly as it was added (id, code, quantity, unit price, source, creation
 * time) and the totals must go from 2,576,703.26 / 307,523.85 to 2,576,651.26 / 307,523.85, else nothing is written.
 * Applied once (audit data.migration_030): a re-run writes and checks nothing. --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration030_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/030_archive_readded_307020002_order74.php [--dry-run]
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

const M030_ORDER = ['id' => 74, 'wo_number' => '252065378'];
const M030_REASON = 'رجع على live بتطبيق المقترح من تاني (2026-12-08 19:07) بعد ما المالك أرشفه — البند اتشال من الأمر';
const M030_ADDED_AT = '2026-12-08 19:07:55';
/** row id => [item code, quantity, contractor unit price, source] */
const M030_ROWS = [
    3336 => ['307020002', 1.0, 52.00, 'rules'],
];
const M030_TOTALS_BEFORE = ['contractor' => 2576703.26, 'consultant' => 307523.85];
const M030_TOTALS_AFTER = ['contractor' => 2576651.26, 'consultant' => 307523.85];

$totals = static function () use ($pdo): array {
    $o = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $o->execute([':id' => M030_ORDER['id']]);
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
    $o->execute([':id' => M030_ORDER['id']]);
    $order = $o->fetch(PDO::FETCH_ASSOC);
    if (!is_array($order) || (string)$order['wo_number'] !== M030_ORDER['wo_number'] || $order['deleted_at'] !== null) {
        throw new RuntimeException('order #' . M030_ORDER['id'] . ' is not ' . M030_ORDER['wo_number'] . ' (or deleted) — nothing written.');
    }
    $done = $pdo->prepare("SELECT COUNT(*) FROM audit_events WHERE work_order_id = :wo AND event_type = 'data.migration_030'");
    $done->execute([':wo' => M030_ORDER['id']]);
    $state = (int)$done->fetchColumn() > 0 ? 'already' : 'before';
    $before = $totals();

    if ($state === 'before') {
        // locked = the batch rule (017 / 018): approved, an approved version, or a certificate / collection
        $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
            + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");
        $lk->execute([':a' => M030_ORDER['id'], ':b' => M030_ORDER['id']]);
        if ((string)$order['status'] === 'approved' || (int)$lk->fetchColumn() > 0) {
            throw new RuntimeException('order ' . M030_ORDER['wo_number'] . ' is approved / certified (locked) — nothing written.');
        }
        $rowStmt = $pdo->prepare('SELECT * FROM wo_boq_items WHERE id = :id AND work_order_id = :wo FOR UPDATE');
        $why = [];
        foreach (M030_ROWS as $id => [$code, $qty, $price, $source]) {
            $rowStmt->execute([':id' => $id, ':wo' => M030_ORDER['id']]);
            $x = $rowStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($x)) {
                $why[] = "#{$id}: الصف مش موجود" . ($arch->isArchived('wo_boq_items', $id, M030_ORDER['id']) ? ' (متأرشف من مسار تاني)' : '');
            } elseif ((string)$x['item_code'] !== $code || abs((float)$x['quantity'] - $qty) >= 0.0005 || abs((float)$x['contractor_unit_price'] - $price) >= 0.005
                || (string)$x['source'] !== $source || (string)$x['created_at'] !== M030_ADDED_AT) {
                $why[] = "#{$id}: مش زي ما اتضاف ({$x['item_code']} × {$x['quantity']} · {$x['contractor_unit_price']} · {$x['source']} · {$x['created_at']})";
            }
        }
        if ($why !== []) {
            throw new RuntimeException('order ' . M030_ORDER['wo_number'] . ' — nothing written: ' . implode(' | ', $why));
        }
        if (!$is($before, M030_TOTALS_BEFORE)) {
            throw new RuntimeException('totals before ' . json_encode($before) . ' ≠ ' . json_encode(M030_TOTALS_BEFORE) . ' — nothing written.');
        }
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        foreach (array_keys(M030_ROWS) as $id) {
            $row = $boqRepo->archiveItem(M030_ORDER['id'], $id, M030_REASON, $ownerId, '030');
            if ($row === null) {
                throw new RuntimeException("#{$id} was not archived.");
            }
            $audit->log(M030_ORDER['id'], 'data.row_archived', $ownerId, 'admin',
                array_intersect_key($row, array_flip(['id', 'item_code', 'description', 'unit', 'quantity', 'contractor_unit_price', 'consultant_unit_price', 'source', 'source_ref', 'verification_state'])),
                ['table' => 'wo_boq_items', 'archived_to' => RowArchive::archiveTableOf('wo_boq_items'), 'original_id' => $id, 'migration' => '030'], M030_REASON);
            $archived[] = $row;
        }
        if (!$is($totals(), M030_TOTALS_AFTER)) {
            throw new RuntimeException('totals after ' . json_encode($totals()) . ' ≠ ' . json_encode(M030_TOTALS_AFTER) . ' — rolled back.');
        }
        (new RulesEngine($pdo))->evaluate(M030_ORDER['id']);
        $audit->log(M030_ORDER['id'], 'data.migration_030', $ownerId, 'admin', ['totals' => $before], ['archived' => array_keys(M030_ROWS), 'totals' => $totals()], M030_REASON);
    }
    $after = $totals();
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 030 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$L = ['# Migration 030 — أرشفة البند 307020002 على أمر 252065378 (رجع من الاقتراحات)', '',
    '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
    '- السبب: «' . M030_REASON . '». اتضاف بتطبيق مقترح واحد ' . M030_ADDED_AT . ' (سجل التدقيق 1739/1740). أرشفة مش حذف.',
    '- حالة الأمر قبل التشغيل: ' . ($state === 'before' ? 'البند موجود (اتأرشف)' : 'متأرشف من قبل (ولا تغيير)'), '',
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
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration030', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
// an idempotency re-run (nothing changed) keeps the report of the run that did the work
if (!($state === 'already' && is_file($reportFile))) {
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 030 on DB={$dbName}: changed=" . count($archived) . " state={$state}"
    . ' order74_contractor=' . number_format($after['contractor'], 2) . ' order74_consultant=' . number_format($after['consultant'], 2) . "\n";
echo 'report: ' . $reportFile . "\n";
