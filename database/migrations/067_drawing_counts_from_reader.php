<?php
declare(strict_types=1);

/**
 * MI PRO Migration 067 — ق-س (2): the drawing counts (wo_drawing_counts) from the drawing reader, compare mode.
 *
 * Source (type A): docs/owner_questions_from_refs_2026-12-09.md, row ق-س and its detail section — the zeros of
 * wo_drawing_counts id 11 (order 172, saved 2026-12-08 22:04:53; migration 033 found no earlier values) are not data;
 * the row is filled from the drawing reader in compare mode (system_rules_from_owner_2026-12-08.md §4.1, SR:33), with no
 * write to the BOQ, and never by hand. Expected on 172 (AC-03): LV 70 / 185 / 300 = 11 / 20 / 32, SP = 19, MV ends = 18.
 * Money effect = 0.
 *
 * The rule lives in the engine: TrenchCalcEngine::fillDrawingCountsFromReader() with DrawingCompare::readerCounts() of
 * the order's newest reader result (DrawingReader::latest — the order's saved result, else storage/reader_cache). Every
 * open BOQ order with a reader result and no counts (no row, or all zeros) is filled; a saved count is never overwritten;
 * a count the reader did not read stays 0. Approved / locked orders are refused (listed, unchanged). The order's rules
 * are re-evaluated (V-22 / V-24 / D-10 / S1 read the counts); its totals must not move (checked — else the run stops).
 *
 * Idempotent: a second run fills nothing (state=already). --dry-run: applied, measured and rolled back.
 * Writes docs/reports/migration067_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/067_drawing_counts_from_reader.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\DrawingCompare;
use MiPro\DrawingReader;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;
use MiPro\WorkOrderRepository;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M067 = '067';

foreach (['wo_drawing_counts', 'work_orders', 'audit_events', 'wo_versions', 'wo_financial_lifecycle'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the earlier migrations first.\n");
        exit(1);
    }
}

$t0 = microtime(true);
$engine = new TrenchCalcEngine($pdo, new CatalogRepository($pdo), new BoqRepository($pdo));
$reader = new DrawingReader(new DocumentRepository($pdo, $rootDir), $rootDir);
$rules = new RulesEngine($pdo);
$scopeSql = WorkOrderRepository::boqScopeSql('wo');
$lockedSql = "(wo.status = 'approved' OR EXISTS (SELECT 1 FROM wo_versions v WHERE v.work_order_id = wo.id)"
    . " OR EXISTS (SELECT 1 FROM wo_financial_lifecycle f WHERE f.work_order_id = wo.id AND f.collection_status <> 'pending'))";
$orders = $pdo->query("SELECT wo.*, {$lockedSql} AS locked_flag FROM work_orders wo WHERE wo.deleted_at IS NULL AND {$scopeSql} ORDER BY wo.id")->fetchAll(PDO::FETCH_ASSOC);
$warnSig = static function (int $id) use ($pdo): string {
    $w = $pdo->prepare('SELECT rule_code, severity, title, message FROM wo_warnings WHERE work_order_id = :id ORDER BY rule_code, severity, title, message');
    $w->execute([':id' => $id]);
    return md5(json_encode($w->fetchAll(PDO::FETCH_NUM), JSON_UNESCAPED_UNICODE));
};
$codesOf = static function (int $id) use ($pdo): array {
    $w = $pdo->prepare('SELECT DISTINCT rule_code FROM wo_warnings WHERE work_order_id = :id ORDER BY rule_code');
    $w->execute([':id' => $id]);
    return $w->fetchAll(PDO::FETCH_COLUMN);
};
$totals = static function (int $id) use ($pdo): array {
    $t = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $t->execute([':id' => $id]);
    $r = $t->fetch(PDO::FETCH_ASSOC) ?: [];
    return [round((float)($r['contractor_total'] ?? 0), 2), round((float)($r['consultant_total'] ?? 0), 2)];
};
$boqSig = static function (int $id) use ($pdo): string {
    $b = $pdo->prepare('SELECT id, item_code, quantity, contractor_unit_price, consultant_unit_price FROM wo_boq_items WHERE work_order_id = :id ORDER BY id');
    $b->execute([':id' => $id]);
    return md5(json_encode($b->fetchAll(PDO::FETCH_NUM)));
};

$res = ['filled' => [], 'refused' => [], 'rules_changed' => 0, 'money_moved' => []];
$pdo->beginTransaction();
try {
    foreach ($orders as $o) {
        $id = (int)$o['id'];
        $rc = DrawingCompare::readerCounts($o, $reader->latest($o));
        if ($rc === null || array_sum($engine->getDrawingCounts($id)) > 0) {
            continue;
        }
        if ((int)$o['locked_flag'] === 1) {
            $res['refused'][] = ['id' => $id, 'wo_number' => (string)$o['wo_number']];
            continue;
        }
        $t0o = $totals($id);
        $b0 = $boqSig($id);
        $codes0 = $codesOf($id);
        $fill = $engine->fillDrawingCountsFromReader($id, $rc, M067);
        if (!$fill['written']) {
            continue;
        }
        $w0 = $warnSig($id);
        $rules->evaluate($id);
        $res['rules_changed'] += $warnSig($id) !== $w0 ? 1 : 0;
        $t1o = $totals($id);
        if ($t1o !== $t0o || $boqSig($id) !== $b0) {
            $res['money_moved'][] = $id;
        }
        $codes1 = $codesOf($id);
        $res['filled'][$id] = ['wo_number' => (string)$o['wo_number'], 'before' => $fill['before'], 'after' => $fill['after'], 'reader' => $rc,
            'totals' => $t1o, 'rules_added' => array_values(array_diff($codes1, $codes0)), 'rules_removed' => array_values(array_diff($codes0, $codes1))];
    }
    $stop = $res['money_moved'] !== [];
    ($dryRun || $stop) ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 067 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$seconds = round(microtime(true) - $t0, 1);
$state = $res['filled'] === [] ? 'already' : 'before';
$labels = ['lv_70_feeders' => 'LV 70', 'lv_185_feeders' => 'LV 185', 'lv_300_feeders' => 'LV 300', 'pillars_count' => 'كبائن',
    'mv_500_joints' => 'وصلات 500 (SP)', 'mv_500_terms' => 'نهايات 500', 'mv_tests_count' => 'مسارات MV (اختبارات)'];
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration067', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 067 — أعداد المخطط من قارئ المخطط (وضع المقارنة، ق-س (2))';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع)' : ($stop ? 'اترفض (فلوس اتحركت) — اترجع' : 'تطبيق')) . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- المصدر: `docs/owner_questions_from_refs_2026-12-09.md` صف ق-س: أصفار `wo_drawing_counts` مش بيانات، والصف يتملى من قارئ المخطط في وضع المقارنة (SR:33)، ومن غير كتابة في المقايسة، وممنوع إدخال يدوي.';
    $L[] = '- القاعدة في المحرك: `TrenchCalcEngine::fillDrawingCountsFromReader()` + `DrawingCompare::readerCounts()`. العدد اللي القارئ ما قراهوش بيفضل 0 (مش متعدّ). الأعداد المحفوظة ما بتتكتبش فوقها.';
    $L[] = '';
    $L[] = '| البند | القيمة |';
    $L[] = '|---|---|';
    $L[] = '| أوامر اتملت أعدادها | ' . count($res['filled']) . ' |';
    $L[] = '| أوامر معتمدة / مقفولة اترفضت | ' . count($res['refused']) . ' |';
    $L[] = '| أوامر اتغيرت ملاحظاتها | ' . $res['rules_changed'] . ' |';
    $L[] = '| أوامر اتحرك إجماليها أو مقايستها (لازم 0) | ' . count($res['money_moved']) . ' |';
    foreach ($res['filled'] as $id => $f) {
        $L[] = '';
        $L[] = "## الأمر {$id} ({$f['wo_number']}) — الإجمالي " . number_format($f['totals'][0], 2) . ' / ' . number_format($f['totals'][1], 2) . ' (من غير تغيير)';
        $L[] = '';
        $L[] = '- القراءة: ' . (int)$f['reader']['points'] . ' نقطة' . ($f['reader']['document'] !== '' ? ' — ' . $f['reader']['document'] : '') . ($f['reader']['read_at'] !== '' ? ' — ' . $f['reader']['read_at'] : '');
        $L[] = '- ملاحظات اتضافت: ' . ($f['rules_added'] === [] ? '—' : implode('، ', $f['rules_added'])) . ' — اتشالت: ' . ($f['rules_removed'] === [] ? '—' : implode('، ', $f['rules_removed']));
        $L[] = '';
        $L[] = '| العدد | قبل | بعد | من القارئ |';
        $L[] = '|---|---:|---:|---|';
        foreach ($labels as $k => $lb) {
            $rv = $f['reader']['counts'][$k] ?? null;
            $L[] = "| {$lb} | {$f['before'][$k]} | {$f['after'][$k]} | " . ($rv === null ? 'ما اتقراش' : (string)(int)$rv) . ' |';
        }
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}
if ($stop) {
    fwrite(STDERR, 'MIGRATION 067 REFUSED (rolled back): the BOQ / totals of order(s) ' . implode(', ', $res['money_moved']) . " moved — compare mode writes no BOQ. See {$reportFile}\n");
    exit(4);
}
echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 067 on DB={$dbName}: state={$state} changed=" . count($res['filled'])
    . ' rules_changed=' . $res['rules_changed'] . ' refused=' . count($res['refused']) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
