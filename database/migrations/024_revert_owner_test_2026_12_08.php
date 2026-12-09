<?php
declare(strict_types=1);

/**
 * MI PRO Migration 024 — batch 4: take back the owner's trial on live of 2026-12-08 01:04-01:09
 * (owner: «تجربة، أرشفهم» + «أنا اللي كنت بجرب»; the link confirmations are not decisions).
 *
 *  A) order 252042997 (id 4): the six BOQ rows 3296-3301 are archived, and the three site answers given in the trial
 *     (Q-01, Q-04, Q-06) go to wo_site_answers_archive (Q-05, answered before, stays). Suggestion feedback and audit
 *     events stay as the record. Totals 4,579,686.02 / 549,548.19 -> 4,573,114.02 / 548,773.69 (= the backup of 00:35).
 *  B) material_item_links: confirmed_by / confirmed_at of the rows confirmed in the trial are cleared. Their statuses come
 *     back from the seed file: run 023 right after this migration.
 *
 * Every row must still be exactly as the trial left it, else nothing is written. Applied once (audit data.migration_024).
 * --dry-run applies, measures and rolls back (the archive table is then TEMPORARY).
 * Writes docs/reports/migration024_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/024_revert_owner_test_2026_12_08.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\Database;
use MiPro\MaterialLinkRepository;
use MiPro\RowArchive;
use MiPro\RulesEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M024_ORDER = ['id' => 4, 'wo_number' => '252042997'];
const M024_REASON = 'تجربة المالك على live (2026-12-08)';
/** BOQ row id => [item code, contractor unit price, source, creation time] — each added with quantity 1 */
const M024_ROWS = [
    3296 => ['311000018', 3130.00, 'manual', '2026-12-08 01:08:28'],
    3297 => ['311000016', 2939.00, 'rules', '2026-12-08 01:09:04'],
    3298 => ['305010101', 242.00, 'rules', '2026-12-08 01:09:04'],
    3299 => ['506000007', 97.00, 'rules', '2026-12-08 01:09:04'],
    3300 => ['307030001', 95.00, 'rules', '2026-12-08 01:09:04'],
    3301 => ['301010206', 69.00, 'rules', '2026-12-08 01:09:04'],
];
/** site answer id => [question, answer, quantity, saved at] */
const M024_ANSWERS = [
    239 => ['Q-01', 'no', 0.0, '2026-12-08 01:07:59'],
    241 => ['Q-04', 'yes', 1.0, '2026-12-08 01:08:28'],
    242 => ['Q-06', 'no', 0.0, '2026-12-08 01:08:37'],
];
const M024_LINK_WINDOW = ['from' => '2026-12-08 01:04:00', 'to' => '2026-12-08 01:07:00'];
const M024_TOTALS_BEFORE = ['contractor' => 4579686.02, 'consultant' => 549548.19];
const M024_TOTALS_AFTER = ['contractor' => 4573114.02, 'consultant' => 548773.69];

$totals = static function () use ($pdo): array {
    $o = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $o->execute([':id' => M024_ORDER['id']]);
    $row = $o->fetch(PDO::FETCH_ASSOC);
    return ['contractor' => round((float)($row['contractor_total'] ?? 0), 2), 'consultant' => round((float)($row['consultant_total'] ?? 0), 2)];
};
$is = static fn(array $t, array $want): bool => abs($t['contractor'] - $want['contractor']) <= 0.01 && abs($t['consultant'] - $want['consultant']) <= 0.01;

$archivedRows = [];
$archivedAnswers = [];
$links = [];
$state = '';
$boqRepo = new BoqRepository($pdo);
$audit = new AuditLogger($pdo);
$arch = new RowArchive($pdo);

try {
    // DDL auto-commits, so the archive table is made before the transaction (TEMPORARY in a dry run: nothing is left)
    foreach (RowArchive::schemaPlan($pdo, $dryRun, RowArchive::ANSWER_TABLES) as $q) {
        $pdo->exec($q);
    }
    $pdo->beginTransaction();
    $o = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id FOR UPDATE');
    $o->execute([':id' => M024_ORDER['id']]);
    $order = $o->fetch(PDO::FETCH_ASSOC);
    if (!is_array($order) || (string)$order['wo_number'] !== M024_ORDER['wo_number'] || $order['deleted_at'] !== null) {
        throw new RuntimeException('order #' . M024_ORDER['id'] . ' is not ' . M024_ORDER['wo_number'] . ' (or deleted) — nothing written.');
    }
    $done = $pdo->prepare("SELECT COUNT(*) FROM audit_events WHERE work_order_id = :wo AND event_type = 'data.migration_024'");
    $done->execute([':wo' => M024_ORDER['id']]);
    $state = (int)$done->fetchColumn() > 0 ? 'already' : 'before';
    $before = $totals();

    if ($state === 'before') {
        // locked = the batch rule (017 / 018): approved, an approved version, or a certificate / collection
        $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
            + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");
        $lk->execute([':a' => M024_ORDER['id'], ':b' => M024_ORDER['id']]);
        if ((string)$order['status'] === 'approved' || (int)$lk->fetchColumn() > 0) {
            throw new RuntimeException('order ' . M024_ORDER['wo_number'] . ' is approved / certified (locked) — nothing written.');
        }
        $why = [];
        $rowStmt = $pdo->prepare('SELECT * FROM wo_boq_items WHERE id = :id AND work_order_id = :wo FOR UPDATE');
        foreach (M024_ROWS as $id => [$code, $price, $source, $at]) {
            $rowStmt->execute([':id' => $id, ':wo' => M024_ORDER['id']]);
            $x = $rowStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($x)) {
                $why[] = "#{$id}: الصف مش موجود" . ($arch->isArchived('wo_boq_items', $id, M024_ORDER['id']) ? ' (متأرشف من مسار تاني)' : '');
            } elseif ((string)$x['item_code'] !== $code || abs((float)$x['quantity'] - 1.0) >= 0.0005 || abs((float)$x['contractor_unit_price'] - $price) >= 0.005
                || (string)$x['source'] !== $source || (string)$x['created_at'] !== $at) {
                $why[] = "#{$id}: مش زي ما اتضاف ({$x['item_code']} × {$x['quantity']} · {$x['contractor_unit_price']} · {$x['source']} · {$x['created_at']})";
            }
        }
        $ansStmt = $pdo->prepare('SELECT * FROM wo_site_answers WHERE id = :id AND work_order_id = :wo FOR UPDATE');
        foreach (M024_ANSWERS as $id => [$key, $answer, $qty, $at]) {
            $ansStmt->execute([':id' => $id, ':wo' => M024_ORDER['id']]);
            $x = $ansStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($x) || (string)$x['question_key'] !== $key || (string)$x['answer'] !== $answer
                || abs((float)$x['quantity'] - $qty) >= 0.0005 || (string)$x['updated_at'] !== $at) {
                $why[] = "إجابة #{$id} ({$key}) مش زي ما اتحفظت في التجربة";
            }
        }
        if ($why !== []) {
            throw new RuntimeException('order ' . M024_ORDER['wo_number'] . ' — nothing written: ' . implode(' | ', $why));
        }
        if (!$is($before, M024_TOTALS_BEFORE)) {
            throw new RuntimeException('totals before ' . json_encode($before) . ' ≠ ' . json_encode(M024_TOTALS_BEFORE) . ' — nothing written.');
        }
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        foreach (array_keys(M024_ROWS) as $id) {
            $row = $boqRepo->archiveItem(M024_ORDER['id'], $id, M024_REASON, $ownerId, '024');
            if ($row === null) {
                throw new RuntimeException("#{$id} was not archived.");
            }
            $audit->log(M024_ORDER['id'], 'data.row_archived', $ownerId, 'admin',
                array_intersect_key($row, array_flip(['id', 'item_code', 'description', 'unit', 'quantity', 'contractor_unit_price', 'consultant_unit_price', 'source', 'source_ref', 'verification_state'])),
                ['table' => 'wo_boq_items', 'archived_to' => RowArchive::archiveTableOf('wo_boq_items'), 'original_id' => $id, 'migration' => '024'], M024_REASON);
            $archivedRows[] = $row;
        }
        $del = $pdo->prepare('DELETE FROM wo_site_answers WHERE id = :id AND work_order_id = :wo');
        foreach (array_keys(M024_ANSWERS) as $id) {
            $row = $arch->archive('wo_site_answers', $id, M024_ORDER['id'], M024_REASON, $ownerId, '024');
            if ($row === null) {
                throw new RuntimeException("answer #{$id} was not archived.");
            }
            $del->execute([':id' => $id, ':wo' => M024_ORDER['id']]);
            $audit->log(M024_ORDER['id'], 'data.row_archived', $ownerId, 'admin', $row,
                ['table' => 'wo_site_answers', 'archived_to' => RowArchive::archiveTableOf('wo_site_answers'), 'original_id' => $id, 'migration' => '024'], M024_REASON);
            $archivedAnswers[] = $row;
        }
        if (!$is($totals(), M024_TOTALS_AFTER)) {
            throw new RuntimeException('totals after ' . json_encode($totals()) . ' ≠ ' . json_encode(M024_TOTALS_AFTER) . ' — rolled back.');
        }
        (new RulesEngine($pdo))->evaluate(M024_ORDER['id']);

        if ((new MaterialLinkRepository($pdo))->tableExists()) {
            $sel = $pdo->prepare('SELECT id, material_code, price_year, relation, item_code, confirmed_at FROM material_item_links
                WHERE confirmed_at BETWEEN :f AND :t ORDER BY id FOR UPDATE');
            $sel->execute([':f' => M024_LINK_WINDOW['from'], ':t' => M024_LINK_WINDOW['to']]);
            $links = $sel->fetchAll(PDO::FETCH_ASSOC);
            $clear = $pdo->prepare('UPDATE material_item_links SET confirmed_by = NULL, confirmed_at = NULL WHERE id = :id');
            foreach ($links as $l) {
                $clear->execute([':id' => $l['id']]);
            }
        }
        $audit->log(M024_ORDER['id'], 'data.migration_024', $ownerId, 'admin', ['totals' => $before, 'link_confirmations' => $links],
            ['archived_boq' => array_keys(M024_ROWS), 'archived_answers' => array_keys(M024_ANSWERS), 'totals' => $totals()], M024_REASON);
    }
    $after = $totals();
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 024 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$L = ['# Migration 024 — إلغاء تجربة المالك على live (2026-12-08 01:04–01:09)', '',
    '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
    '- السبب: «' . M024_REASON . '» (قرار المالك). أرشفة مش حذف.',
    '- الحالة قبل التشغيل: ' . ($state === 'before' ? 'التجربة موجودة (اتلغت)' : 'ملغية من قبل (ولا تغيير)'), '',
    '| النوع | المرجع | القيمة |', '|---|---|---|'];
foreach ($archivedRows as $x) {
    $L[] = "| بند مقايسة | #{$x['id']} | {$x['item_code']} × {$x['quantity']} · " . number_format((float)$x['contractor_line_total'], 2) . ' |';
}
foreach ($archivedAnswers as $x) {
    $L[] = "| إجابة موقع | #{$x['id']} | {$x['question_key']} = {$x['answer']} ({$x['quantity']}) |";
}
foreach ($links as $l) {
    $L[] = "| تأكيد ربط اتلغى | #{$l['id']} | {$l['material_code']} ← " . ($l['item_code'] !== '' ? $l['item_code'] : '—') . " ({$l['price_year']} · {$l['relation']}) |";
}
$L[] = '';
$L[] = '| إجمالي أمر 252042997 | قبل | بعد |';
$L[] = '|---|---|---|';
$L[] = '| المقاول | ' . number_format($before['contractor'], 2) . ' | ' . number_format($after['contractor'], 2) . ' |';
$L[] = '| الاستشاري | ' . number_format($before['consultant'], 2) . ' | ' . number_format($after['consultant'], 2) . ' |';
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration024', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
// an idempotency re-run (nothing changed) keeps the report of the run that did the work
if (!($state === 'already' && is_file($reportFile))) {
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 024 on DB={$dbName}: boq=" . count($archivedRows) . ' answers=' . count($archivedAnswers)
    . ' links=' . count($links) . " state={$state}" . ' order4_contractor=' . number_format($after['contractor'], 2)
    . ' order4_consultant=' . number_format($after['consultant'], 2) . "\n";
echo 'report: ' . $reportFile . "\n";
