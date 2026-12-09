<?php
declare(strict_types=1);

/**
 * MI PRO Migration 066 — ق-ط (1): tile reinstatement and curbs 306020012 only on a tile row whose soil is «باستخدام
 * نواتج الحفريه» (the official quantity models of both contracts).
 *
 * Source (type A): docs/owner_questions_from_refs_2026-12-09.md, row ق-ط and its detail section; T21 «2021_نموذج حساب
 * الكميات نسخة 2025.xlsx» Sheet1 and T26 «2026_حساب كميات عقد 2026 النهائي.xlsx» «حساب الكميات»: J9 (tile width) =
 * IF(AND(A9="بلاط", B9="باستخدام نواتج الحفريه", H9>0), V9, ""), BO9 (306020003, K59) = J9×H9, BQ9 (306020012, K61) =
 * IF(AND(A9="بلاط", B9="باستخدام نواتج الحفريه", NOT(ISBLANK(K9)), N9="نعم"), J9, 0). TrenchCalcEngine::accumulate
 * now applies the soil condition; this file brings the stored lines in line with it.
 *
 * Data, per open BOQ order (deleted / approved / locked orders — status approved, an approved version, a certificate /
 * invoice / collection — are refused: listed, unchanged): the R-11 lines the engine generated that the current rule no
 * longer produces (TrenchCalcEngine::r11StaleLines) are archived (wo_boq_items_archive, never deleted), the totals
 * recalculated and the order's rules re-evaluated (T-06 «بلاط على تربة …» note). Only the R-11 family is touched: an
 * order whose trench rows are older than git (RN-059 §1 — #44–#63) keeps every other number until its re-extraction
 * from the drawing. A line a person changed or decided is never archived (V-47). A total moving more than ±30 % stops the
 * whole run (rolled back). Expected on the snapshot (the file's figure): 8 orders, −2,072.64 contractor / −150.54
 * consultant (306020012 958.80 / 61.20 + 306020003 1,113.84 / 89.34).
 *
 * Idempotent: a second run archives nothing (state=already). --dry-run: applied, measured and rolled back.
 * Writes docs/reports/migration066_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/066_r11_tile_curbs_soil.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;
use MiPro\WorkOrderRepository;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M066 = '066';
const M066_EVENT = 'data.migration_066';
const M066_GATE_PCT = 30.0;

foreach (['wo_trench_rows', 'wo_boq_items', 'wo_boq_items_archive', 'audit_events', 'wo_versions', 'wo_financial_lifecycle'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the earlier migrations first.\n");
        exit(1);
    }
}

$t0 = microtime(true);
$boqRepo = new BoqRepository($pdo);
$engine = new TrenchCalcEngine($pdo, new CatalogRepository($pdo), $boqRepo);
$rules = new RulesEngine($pdo);
$audit = new AuditLogger($pdo);
$scopeSql = WorkOrderRepository::boqScopeSql('wo');
$lockedSql = "(wo.status = 'approved' OR EXISTS (SELECT 1 FROM wo_versions v WHERE v.work_order_id = wo.id)"
    . " OR EXISTS (SELECT 1 FROM wo_financial_lifecycle f WHERE f.work_order_id = wo.id AND f.collection_status <> 'pending'))";
// orders with an engine R-11 line (the only ones this rule can change)
$r11In = implode(',', array_map(static fn(string $c): string => $pdo->quote($c), TrenchCalcEngine::r11Codes()));
$cand = $pdo->query("SELECT wo.id, wo.wo_number, wo.status, {$lockedSql} AS locked FROM work_orders wo WHERE wo.deleted_at IS NULL AND {$scopeSql}
    AND EXISTS (SELECT 1 FROM wo_boq_items b WHERE b.work_order_id = wo.id AND b.source = 'rules' AND b.source_ref LIKE " . $pdo->quote(TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF . '%')
    . " AND b.item_code IN ({$r11In})) ORDER BY wo.id")->fetchAll(PDO::FETCH_ASSOC);
$totStmt = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
$tot = static function (int $id) use ($totStmt): array {
    $totStmt->execute([':id' => $id]);
    $r = $totStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    return [round((float)($r['contractor_total'] ?? 0), 2), round((float)($r['consultant_total'] ?? 0), 2)];
};
$warnSig = static function (int $id) use ($pdo): string {
    $w = $pdo->prepare('SELECT rule_code, severity, title, message FROM wo_warnings WHERE work_order_id = :id ORDER BY rule_code, severity, title, message');
    $w->execute([':id' => $id]);
    return md5(json_encode($w->fetchAll(PDO::FETCH_NUM), JSON_UNESCAPED_UNICODE));
};
$pct = static fn(float $b, float $a): float => $b > 0 ? round(($a - $b) / $b * 100, 2) : ($a > 0 ? INF : 0.0);

$res = ['orders' => [], 'refused' => [], 'differs' => [], 'archived' => 0, 'rules_changed' => 0, 'gate' => []];
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
$pdo->beginTransaction();
try {
    foreach ($cand as $o) {
        $id = (int)$o['id'];
        $plan = $engine->r11StaleLines($id);
        foreach ($plan['differs'] as $d) {
            $res['differs'][] = ['id' => $id, 'wo_number' => (string)$o['wo_number'], 'code' => (string)$d['row']['item_code'],
                'stored' => round((float)$d['row']['quantity'], 3), 'engine' => $d['engine_qty']];
        }
        if ($plan['stale'] === []) {
            continue;
        }
        if ((int)$o['locked'] === 1) {
            $res['refused'][] = ['id' => $id, 'wo_number' => (string)$o['wo_number'], 'lines' => count($plan['stale'])];
            continue;
        }
        $before = $tot($id);
        $lines = array_map(static fn(array $l): array => ['id' => (int)$l['id'], 'item_code' => (string)$l['item_code'], 'quantity' => round((float)$l['quantity'], 3),
            'contractor' => round((float)$l['contractor_line_total'], 2), 'consultant' => round((float)$l['consultant_line_total'], 2)], $plan['stale']);
        $boqRepo->archiveItems($id, array_column($lines, 'id'),
            'ق-ط (migration 066): إعادة البلاط / البردورات من غير صف بلاط تربته «باستخدام نواتج الحفريه» — نموذج حساب الكميات الرسمي (T21 / T26 J9 / BO9 / BQ9)', null, M066);
        $boqRepo->recalculateTotals($id);
        $after = $tot($id);
        $w0 = $warnSig($id);
        $rules->evaluate($id);
        $rc = $warnSig($id) !== $w0;
        $res['rules_changed'] += $rc ? 1 : 0;
        $audit->log($id, M066_EVENT, null, 'system',
            ['contractor_total' => $before[0], 'consultant_total' => $before[1], 'lines' => $lines],
            ['contractor_total' => $after[0], 'consultant_total' => $after[1], 'archived_to' => 'wo_boq_items_archive'],
            'ق-ط (docs/owner_questions_from_refs_2026-12-09.md): البلاط والبردورات على صف بلاط تربته «باستخدام نواتج الحفريه» بس (نموذج حساب الكميات 2021 و2026)');
        $p = $pct($before[0], $after[0]);
        $ps = $pct($before[1], $after[1]);
        $res['orders'][$id] = ['wo_number' => (string)$o['wo_number'], 'before' => $before, 'after' => $after, 'pct' => $p, 'cons_pct' => $ps, 'lines' => $lines];
        $res['archived'] += count($lines);
        if (is_infinite($p) || abs($p) > M066_GATE_PCT || is_infinite($ps) || abs($ps) > M066_GATE_PCT) {
            $res['gate'][] = $id;
        }
    }
    $gateFailed = $res['gate'] !== [];
    ($dryRun || $gateFailed) ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 066 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$seconds = round(microtime(true) - $t0, 1);
$state = $res['orders'] === [] ? 'already' : 'before';
$sumB = [0.0, 0.0];
$sumA = [0.0, 0.0];
foreach ($res['orders'] as $r) {
    $sumB[0] += $r['before'][0];
    $sumB[1] += $r['before'][1];
    $sumA[0] += $r['after'][0];
    $sumA[1] += $r['after'][1];
}
$n2 = static fn(float $v): string => number_format($v, 2);
$fp = static fn(float $p): string => is_infinite($p) ? '∞' : (($p > 0 ? '+' : '') . number_format($p, 2) . '%');
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration066', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 066 — البلاط والبردورات على صف بلاط تربته «باستخدام نواتج الحفريه» بس (ق-ط (1))';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع)' : ($gateFailed ? 'اترفض (بوابة ±30%) — اترجع' : 'تطبيق')) . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- المصدر: `docs/owner_questions_from_refs_2026-12-09.md` صف ق-ط؛ نموذج حساب الكميات 2021 (Sheet1) و2026 («حساب الكميات»): J9 وBO9 (K59 = 306020003) وBQ9 (K61 = 306020012) = عرض الخندق على صف «بلاط» تربته «باستخدام نواتج الحفريه» بس.';
    $L[] = '- اللي اتعمل: سطور R-11 اللي المحرك ولّدها ومبقاش بيولّدها اتأرشفت (`wo_boq_items_archive`)، والإجماليات اتحسبت، والقواعد اتقيّمت (ملاحظة T-06). باقي سطور الأمر ما اتلمستش (RN-059 §1 للأوامر الأقدم من git). اليدوي / المتراجع ما بيتأرشفش (V-47).';
    $L[] = '';
    $L[] = '| البند | القيمة |';
    $L[] = '|---|---|';
    $L[] = '| أوامر اتغيرت | ' . count($res['orders']) . ' |';
    $L[] = '| سطور اتأرشفت | ' . $res['archived'] . ' |';
    $L[] = '| إجمالي المقاول قبل ← بعد | ' . $n2($sumB[0]) . ' ← ' . $n2($sumA[0]) . ' (' . $n2($sumA[0] - $sumB[0]) . ') |';
    $L[] = '| إجمالي الاستشاري قبل ← بعد | ' . $n2($sumB[1]) . ' ← ' . $n2($sumA[1]) . ' (' . $n2($sumA[1] - $sumB[1]) . ') |';
    $L[] = '| أوامر معتمدة / مقفولة اترفضت (ما اتغيرتش) | ' . count($res['refused']) . ' |';
    $L[] = '| بوابة ±' . (int)M066_GATE_PCT . '% | ' . ($res['gate'] === [] ? 'نجحت' : 'فشلت: ' . implode('، ', $res['gate'])) . ' |';
    $L[] = '| أوامر اتغيرت ملاحظاتها | ' . $res['rules_changed'] . ' |';
    $L[] = '';
    $L[] = '## الأوامر (قبل ← بعد)';
    $L[] = '';
    $L[] = '| id | رقم الأمر | السطور المتأرشفة (كود × كمية = مقاول / استشاري) | المقاول قبل | بعد | % | الاستشاري قبل | بعد | % |';
    $L[] = '|---|---|---|---|---|---|---|---|---|';
    foreach ($res['orders'] as $id => $r) {
        $ln = implode('، ', array_map(static fn(array $l): string => "{$l['item_code']} × {$l['quantity']} = " . number_format($l['contractor'], 2) . ' / ' . number_format($l['consultant'], 2), $r['lines']));
        $L[] = "| {$id} | {$r['wo_number']} | {$ln} | " . $n2($r['before'][0]) . ' | ' . $n2($r['after'][0]) . ' | ' . $fp($r['pct']) . ' | ' . $n2($r['before'][1]) . ' | ' . $n2($r['after'][1]) . ' | ' . $fp($r['cons_pct']) . ' |';
    }
    if ($res['refused'] !== []) {
        $L[] = '';
        $L[] = '## أوامر معتمدة / مقفولة (ما اتلمستش)';
        $L[] = '';
        foreach ($res['refused'] as $x) {
            $L[] = "- {$x['id']} ({$x['wo_number']}): {$x['lines']} سطر";
        }
    }
    if ($res['differs'] !== []) {
        $L[] = '';
        $L[] = '## سطور R-11 المحرك لسه بيحسبها بكمية تانية (ما اتلمستش — إعادة الحساب / إعادة الاستخراج)';
        $L[] = '';
        foreach ($res['differs'] as $x) {
            $L[] = "- {$x['id']} ({$x['wo_number']}): {$x['code']} المخزّن {$x['stored']}، المحرك {$x['engine']}";
        }
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

if ($gateFailed) {
    fwrite(STDERR, 'MIGRATION 066 REFUSED (rolled back): order(s) ' . implode(', ', $res['gate']) . ' moved more than ±' . (int)M066_GATE_PCT . "% — see {$reportFile}\n");
    exit(4);
}
echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 066 on DB={$dbName}: state={$state} changed=" . count($res['orders'])
    . ' boq_archived=' . $res['archived'] . ' rules_changed=' . $res['rules_changed'] . ' refused=' . count($res['refused'])
    . ' total_before=' . round($sumB[0], 2) . ' total_after=' . round($sumA[0], 2) . ' consultant_before=' . round($sumB[1], 2) . ' consultant_after=' . round($sumA[1], 2) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
