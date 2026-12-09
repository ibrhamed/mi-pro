<?php
declare(strict_types=1);

/**
 * MI PRO Migration 070 — archive (never delete) the second BOQ line a drawing-reader proposal added for an item that was
 * already on the order (decision ق-ط (2): «سطر واحد لكل بند» — a proposal never makes a second line nor sums onto the
 * existing one; the existing line keeps its stronger source). The engine refuses it since f7b2892
 * (POST /orders/{id}/drawing/propose → TrenchCalcEngine::existingLineFor). Owner 2026-12-10 on #172 (262089911): the
 * proposal «SP: count=19» of 00:57 added line 3426 = 305020102 ×19 next to the owner line 1157 (305020102 ×19,
 * owner_decision_batch2), doubling it to 38 (+21,717.00 / +1,445.90) — «archive it».
 *
 * By rule, not by order: every line whose source_ref starts with «قارئ الرسم التفاعلي (proposal_only)» on an order that has
 * an OLDER line (smaller id) of the same item_code. Refused (nothing written) when such an order is approved / has an
 * approved version / a certificate or collection (locked), or the line is approved_locked. Each line goes to
 * wo_boq_items_archive (RowArchive, migration '070') with one data.row_archived audit event; each order's totals must drop
 * by exactly the archived line totals and every other order's totals stay — else everything is rolled back. The rules are
 * evaluated again on each touched order.
 *
 * (2) Owner 2026-12-10 on #172 too (asked: «what adds 884.00 / 66.30?»): auto-prepare of 00:54 wrote line 3422 =
 * 305020201 ×1 (884.00 / 66.30) from S-11 «two MV cable sizes on the order» (185 + 500 mm²). The official quantity is the
 * count of transition-joint kits (owner formula «وصلات انتقالية», material 8121015 / 8121156 — docs/audits/
 * owner_material_links.csv) and 172 has none, so the line has no source: archived when its source_ref is exactly the S-11
 * size inference, it was never confirmed by a person (auto_extracted) and the order has no such kit. The engine keeps
 * that card a site question only since this batch (SmartSuggestionEngine S-11: tier C, suggest_only).
 *
 * Idempotent (no such line left = changed 0; audit data.migration_070 once). --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration070_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/070_drawing_proposal_duplicates.php [--dry-run]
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

const M070_REF_PREFIX = 'قارئ الرسم التفاعلي (proposal_only)';
const M070_S11_REF = 'استنتاج تلقائي من المرفقات (وصلة انتقالية (S-11))';
const M070_REASON_S11 = 'وصلة انتقالية 305020201 اتكتبت من مقاسين كابل بس (S-11) من غير كيت وصلة انتقالية (8121015) في المواد — مالهاش مصدر؛ السطر اتأرشف، مش اتمسح، والكارت بقى سؤال للموقع';
const M070_REASON = 'مقترح قارئ الرسم لبند موجود في المقايسة (القرار ق-ط (2): سطر واحد لكل بند) — السطر التاني اتأرشف، مش اتمسح؛ السطر الأقدم فضل';

foreach (['work_orders', 'wo_boq_items', 'wo_boq_items_archive', 'audit_events', 'wo_versions', 'wo_financial_lifecycle', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

$totalsAll = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $out[(int)$o['id']] = [round((float)$o['contractor_total'], 2), round((float)$o['consultant_total'], 2)];
    }
    return $out;
};

$r = ['orders' => [], 'lines' => [], 'refused' => []];
$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);
$pdo->beginTransaction();
try {
    (new RowArchive($pdo))->requireReady('wo_boq_items');
    $st = $pdo->prepare("SELECT b.*, o.id AS kept_id, o.quantity AS kept_qty, o.source_ref AS kept_ref, w.wo_number, w.status AS wo_status
        FROM wo_boq_items b
        JOIN work_orders w ON w.id = b.work_order_id AND w.deleted_at IS NULL
        JOIN wo_boq_items o ON o.work_order_id = b.work_order_id AND o.item_code = b.item_code AND o.id < b.id
        WHERE b.source_ref LIKE :p AND b.verification_state = 'auto_extracted'
        ORDER BY b.work_order_id, b.id, o.id FOR UPDATE");
    $st->execute([':p' => M070_REF_PREFIX . '%']);
    $plan = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $plan[(int)$b['work_order_id']][(int)$b['id']] ??= $b; // the oldest kept line is the first one
    }
    // (2) the S-11 «two MV cable sizes» line auto-prepare wrote with no transition-joint kit on the order (no source: the
    // official quantity is the count of 8121015 / 8121156 kits, mapped from the materials; never confirmed by a person)
    $st2 = $pdo->prepare("SELECT b.*, NULL AS kept_id, NULL AS kept_qty, '' AS kept_ref, w.wo_number, w.status AS wo_status
        FROM wo_boq_items b
        JOIN work_orders w ON w.id = b.work_order_id AND w.deleted_at IS NULL
        WHERE b.item_code = '305020201' AND b.source_ref = :ref AND b.verification_state = 'auto_extracted'
          AND NOT EXISTS (SELECT 1 FROM wo_materials m WHERE m.work_order_id = b.work_order_id AND TRIM(LEADING '0' FROM m.material_code) IN ('8121015', '8121156'))
        ORDER BY b.work_order_id, b.id FOR UPDATE");
    $st2->execute([':ref' => M070_S11_REF]);
    foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $plan[(int)$b['work_order_id']][(int)$b['id']] ??= $b;
    }
    $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
        + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");
    foreach ($plan as $woId => $lines) {
        $first = reset($lines);
        $lk->execute([':a' => $woId, ':b' => $woId]);
        if ((string)$first['wo_status'] === 'approved' || (int)$lk->fetchColumn() > 0) {
            $r['refused'][] = "الأمر {$woId} ({$first['wo_number']}) معتمد / بنسخة / بشهادة (مقفول)";
        }
        foreach ($lines as $b) {
            if ((string)$b['verification_state'] === 'approved_locked') {
                $r['refused'][] = "الأمر {$woId} سطر #{$b['id']} ({$b['item_code']}) approved_locked";
            }
        }
    }
    if ($r['refused'] !== []) {
        throw new RuntimeException('refused, nothing written: ' . implode(' | ', $r['refused']));
    }

    if ($plan !== []) {
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        $totalsBefore = $totalsAll();
        $rules = new RulesEngine($pdo);
        foreach ($plan as $woId => $lines) {
            $dc = 0.0;
            $ds = 0.0;
            foreach ($lines as $b) {
                $why = $b['kept_id'] === null ? M070_REASON_S11 : M070_REASON;
                $row = $boqRepo->archiveItem($woId, (int)$b['id'], $why, $ownerId, '070');
                if ($row === null) {
                    throw new RuntimeException("order {$woId} line #{$b['id']} was not archived.");
                }
                $audit->log($woId, 'data.row_archived', $ownerId, 'admin',
                    array_intersect_key($row, array_flip(['id', 'item_code', 'description', 'unit', 'quantity', 'contractor_unit_price', 'consultant_unit_price', 'contractor_line_total', 'consultant_line_total', 'source', 'source_ref'])),
                    ['table' => 'wo_boq_items', 'archived_to' => RowArchive::archiveTableOf('wo_boq_items'), 'original_id' => (int)$b['id'], 'migration' => '070', 'kept_line' => $b['kept_id'] === null ? null : (int)$b['kept_id']], $why);
                $dc += (float)$row['contractor_line_total'];
                $ds += (float)$row['consultant_line_total'];
                $r['lines'][] = ['order' => $woId, 'id' => (int)$b['id'], 'item_code' => (string)$b['item_code'], 'qty' => (float)$b['quantity'],
                    'c' => (float)$row['contractor_line_total'], 's' => (float)$row['consultant_line_total'], 'ref' => (string)$b['source_ref'],
                    'kept' => $b['kept_id'] === null ? null : (int)$b['kept_id'], 'kept_qty' => (float)$b['kept_qty'], 'kept_ref' => (string)$b['kept_ref']];
            }
            $boqRepo->recalculateTotals($woId);
            $now = $totalsAll()[$woId];
            $want = [round($totalsBefore[$woId][0] - $dc, 2), round($totalsBefore[$woId][1] - $ds, 2)];
            if (abs($now[0] - $want[0]) > 0.005 || abs($now[1] - $want[1]) > 0.005) {
                throw new RuntimeException("order {$woId} totals " . json_encode($now) . ' ≠ before − archived lines ' . json_encode($want) . ' — rolled back.');
            }
            $rules->evaluate($woId);
            $r['orders'][] = ['id' => $woId, 'wo_number' => (string)reset($lines)['wo_number'], 'lines' => count($lines), 'before' => $totalsBefore[$woId], 'after' => $now];
        }
        $moved = [];
        foreach ($totalsAll() as $id => $tt) {
            if (!isset($plan[$id]) && ($totalsBefore[$id] ?? null) !== $tt) {
                $moved[] = $id . ': ' . json_encode($totalsBefore[$id] ?? null) . ' → ' . json_encode($tt);
            }
        }
        if ($moved !== []) {
            throw new RuntimeException('totals of orders outside the set moved — rolled back: ' . implode(' | ', $moved));
        }
        $audit->log(null, 'data.migration_070', $ownerId, 'admin', ['orders' => array_map(static fn(array $o): array => ['id' => $o['id'], 'totals' => $o['before']], $r['orders'])],
            ['orders' => array_map(static fn(array $o): array => ['id' => $o['id'], 'totals' => $o['after']], $r['orders']),
             'archived_lines' => array_map(static fn(array $l): array => ['order' => $l['order'], 'id' => $l['id'], 'item_code' => $l['item_code'], 'kept_line' => $l['kept']], $r['lines'])], M070_REASON);
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 070 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$changed = count($r['lines']);
$n = static fn($v): string => number_format((float)$v, 2);
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration070', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $L = ['# Migration 070 — أرشفة السطر التاني اللي مقترح قارئ الرسم عمله لبند موجود (القرار ق-ط (2))', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- القاعدة: كل سطر مصدره «' . M070_REF_PREFIX . '» على أمر فيه سطر أقدم لنفس البند — بيتأرشف في `wo_boq_items_archive` (`migration = 070`)، والسطر الأقدم بيفضل زي ما هو.',
        '- المحرك من f7b2892 بيرفض المقترح ده (TrenchCalcEngine::existingLineFor) فمش هيتكرر.', '',
        '## الأوامر (قبل ← بعد)', ''];
    if ($r['orders'] === []) {
        $L[] = '- مفيش سطر من النوع ده.';
    } else {
        $L[] = '| الأمر | الرقم | سطور اتأرشفت | المقاول قبل | المقاول بعد | الاستشاري قبل | الاستشاري بعد |';
        $L[] = '|---:|---|---:|---:|---:|---:|---:|';
        foreach ($r['orders'] as $o) {
            $L[] = "| {$o['id']} | {$o['wo_number']} | {$o['lines']} | {$n($o['before'][0])} | {$n($o['after'][0])} | {$n($o['before'][1])} | {$n($o['after'][1])} |";
        }
    }
    $L[] = '';
    $L[] = '## السطور (' . $changed . ')';
    $L[] = '';
    $L[] = '| الأمر | السطر اللي اتأرشف | البند | الكمية | قيمة المقاول | قيمة الاستشاري | مصدره | السطر اللي فضل (الكمية — المصدر) |';
    $L[] = '|---:|---:|---|---:|---:|---:|---|---|';
    foreach ($r['lines'] as $l) {
        $kept = $l['kept'] === null ? 'مفيش (S-11 من غير كيت — الكارت بقى سؤال للموقع)' : "#{$l['kept']} ({$l['kept_qty']} — {$l['kept_ref']})";
        $L[] = "| {$l['order']} | {$l['id']} | {$l['item_code']} | {$l['qty']} | {$n($l['c'])} | {$n($l['s'])} | {$l['ref']} | {$kept} |";
    }
    $L[] = '';
    $L[] = '- كل الأوامر التانية: الإجماليات زي ما هي (اتقاست قبل وبعد).';
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back) ' : 'APPLIED ') . "MIGRATION 070 on DB={$dbName}: changed={$changed} orders="
    . (count($r['orders']) === 0 ? 'none' : implode(',', array_map(static fn(array $o): string => $o['id'] . ':' . number_format($o['before'][0], 2, '.', '') . '->' . number_format($o['after'][0], 2, '.', ''), $r['orders'])))
    . "\n";
echo 'report: ' . $reportFile . "\n";
