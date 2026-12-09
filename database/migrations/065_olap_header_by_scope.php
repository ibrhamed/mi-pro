<?php
declare(strict_types=1);

/**
 * MI PRO Migration 065 — ق-هـ (2): the header of an ambiguous order from أولاب by the work it carries (rule V-30).
 *
 * Source (type A): docs/owner_questions_from_refs_2026-12-09.md, row ق-هـ and its detail section «الأوامر الغامضة» —
 * the order header comes from an OLAP row (MP:51-54 «الصف اللي بيطابق المرفقات»), 402 is in OLAP for none of the four
 * hand-typed orders, and a meter job (401 / 801) carries no LV network laying (V-30, RS:79): 262069331 (#49) → 804,
 * 262076513 (#51) / 262088399 (#58) / 262091405 (#61) → 802. 242170431 (#64: two jobs on two contracts) and 5540260
 * (#22696: no OLAP row) are C — they stay exceptions (listed, unchanged).
 *
 * The rule lives in the engine: OlapReportImporter::pickJobByScope(), run by OlapReportImporter::syncWorkOrderHeaders(
 * $dryRun, resolveByScope: true, onlyOrderIds: the four orders above) — the header sync of migration 010 (type, contract,
 * year, office, audit event per order) restricted to those orders (review M3): no other order and no header-only row is
 * touched (the other OLAP jobs of these numbers get no new row here). An order whose wo_number is not the expected one
 * is skipped. Approved / locked orders are never resolved by the rule. The contract never changes by inference, so the
 * price year and the prices stay; the order's rules are re-evaluated (rules by type: 402 terminations, V-30, site
 * questions) INSIDE the same transaction, and any move of a total rolls everything back — in --dry-run too.
 *
 * Idempotent: a second run changes nothing (the resolved orders now match their OLAP job). --dry-run: applied, measured
 * (money + rules) and rolled back. Writes docs/reports/migration065_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/065_olap_header_by_scope.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';
ini_set('memory_limit', '1G');

use MiPro\Database;
use MiPro\OlapReportImporter;
use MiPro\RulesEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

foreach (['olap_work_orders' => 'migration 007', 'work_orders' => 'the base schema', 'wo_financial_lifecycle' => 'the base schema', 'wo_versions' => 'migration 029'] as $t => $by) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply {$by} first.\n");
        exit(1);
    }
}
$olap = new OlapReportImporter($pdo);
if ($olap->workOrderHeaderSchemaPlan() !== []) {
    fwrite(STDERR, "Migration 010 schema missing — apply migration 010 first.\n");
    exit(1);
}

$t0 = microtime(true);
$totals = static function (array $ids) use ($pdo): array {
    if ($ids === []) {
        return [];
    }
    $st = $pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['id']] = [round((float)$r['contractor_total'], 2), round((float)$r['consultant_total'], 2)];
    }
    return $out;
};

// ق-هـ: the four hand-typed 402 orders of the source (id => wo_number); a row whose number differs is not touched
const M065_TARGETS = [49 => '262069331', 51 => '262076513', 58 => '262088399', 61 => '262091405'];
$targetIds = [];
foreach (M065_TARGETS as $tid => $tno) {
    $st = $pdo->prepare('SELECT wo_number FROM work_orders WHERE id = :id AND deleted_at IS NULL');
    $st->execute([':id' => $tid]);
    if ((string)$st->fetchColumn() === $tno) {
        $targetIds[] = $tid;
    }
}
$rules = new RulesEngine($pdo);
$sig = static function (int $id) use ($pdo): string {
    $w = $pdo->prepare('SELECT rule_code, severity, title, message FROM wo_warnings WHERE work_order_id = :id ORDER BY rule_code, severity, title, message');
    $w->execute([':id' => $id]);
    return md5(json_encode($w->fetchAll(PDO::FETCH_NUM), JSON_UNESCAPED_UNICODE));
};
$before = [];
$after = [];
$rulesChanged = 0;
$moneyMoved = [];
// inside the header-sync transaction, before its commit / dry-run rollback: rules re-evaluated, totals compared
$check = static function (array $rep) use ($rules, $sig, $totals, &$before, &$after, &$rulesChanged, &$moneyMoved): void {
    foreach ($rep['changed'] as $c) {
        $id = (int)$c['id'];
        $before[$id] = [round((float)$c['totals_before'][0], 2), round((float)$c['totals_before'][1], 2)];
        $s0 = $sig($id);
        $rules->evaluate($id);
        $rulesChanged += $sig($id) !== $s0 ? 1 : 0;
    }
    $after = $totals(array_keys($before));
    foreach ($after as $id => $t) {
        if (abs($t[0] - $before[$id][0]) > 0.005 || abs($t[1] - $before[$id][1]) > 0.005) {
            $moneyMoved[] = $id;
        }
    }
    if ($moneyMoved !== []) {
        throw new RuntimeException('the totals of order(s) ' . implode(', ', $moneyMoved) . ' moved — a header-only change must not move money');
    }
};
try {
    $r = $olap->syncWorkOrderHeaders($dryRun, true, $targetIds, $check);
} catch (Throwable $e) {
    fwrite(STDERR, 'MIGRATION 065 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "
");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);

$n2 = static fn($v): string => number_format((float)$v, 2);
$L = [];
$L[] = '# Migration 065 — رأس الأمر الغامض من أولاب بالشغل اللي عليه (ق-هـ (2)، قاعدة V-30)';
$L[] = '';
$L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس — فلوس وقواعد — واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
$L[] = '- المصدر: `docs/owner_questions_from_refs_2026-12-09.md` صف ق-هـ وتفاصيله («الأوامر الغامضة»): رأس الأمر من صف موجود في أولاب (MP:51-54)، و402 مش في أولاب لأي أمر منهم، وأمر العدادات (401 / 801) ما فيهوش تمديد شبكة (V-30، RS:79).';
$L[] = '- القاعدة في المحرك: `OlapReportImporter::pickJobByScope()` عن طريق `syncWorkOrderHeaders(resolveByScope: true)` على الأوامر الأربعة بس (#49 / #51 / #58 / #61) — ولا أمر تاني ولا صف رأس جديد. الأمر المعتمد / المقفول ما بيتحسمش بيها، والعقد ما بيتغيرش بالاستنتاج، فالأسعار هي هي. #64 و#22696 = C (برّه التشغيل ده، ما اتلمسوش).';
$L[] = '';
$L[] = '| البند | العدد |';
$L[] = '|---|---|';
$L[] = '| غامضة اتحسمت بالشغل (V-30) | ' . (int)($r['existing']['resolved_by_scope'] ?? 0) . ' |';
$L[] = '| أوامر موجودة اتحدث رأسها | ' . count($r['changed']) . ' |';
$L[] = '| استثناءات باقية (ما اتغيرتش) | ' . count($r['exceptions']) . ' |';
$L[] = '| أوامر اتغيرت ملاحظاتها بعد تقييم القواعد | ' . $rulesChanged . ' |';
$L[] = '| أوامر اتغير إجماليها (لازم 0) | ' . count($moneyMoved) . ' |';
$L[] = '';
$L[] = '## الأوامر اللي اتحدث رأسها (قبل ← بعد)';
$L[] = '';
if ($r['changed'] === []) {
    $L[] = 'لا شيء.';
} else {
    $L[] = '| id | رقم الأمر | النوع | العقد | الدليل | إجمالي المقاول قبل | بعد | إجمالي الاستشاري قبل | بعد |';
    $L[] = '|---|---|---|---|---|---|---|---|---|';
    foreach ($r['changed'] as $c) {
        $id = (int)$c['id'];
        $a = $after[$id] ?? null; // measured inside the transaction (dry-run too)
        $L[] = sprintf('| %d | %s | %s ← **%s** | %s | %s | %s | %s | %s | %s |', $id, $c['wo_number'], $c['old']['wo_type'], $c['new']['wo_type'],
            $c['new']['contract_no'], $c['evidence'] !== '' ? $c['evidence'] : $c['olap_status'],
            $n2($before[$id][0]), $a === null ? '—' : $n2($a[0]), $n2($before[$id][1]), $a === null ? '—' : $n2($a[1]));
    }
}
$L[] = '';
$L[] = '## الاستثناءات الباقية (C — ما اتغيرتش، من غير قيمة افتراضية)';
$L[] = '';
if ($r['exceptions'] === []) {
    $L[] = 'لا شيء.';
} else {
    $kinds = ['ambiguous' => 'غامض', 'not_in_olap' => 'مش في أولاب', 'collision' => 'تصادم مفتاح', 'plan_only' => 'تخطيط بس'];
    $L[] = '| id | رقم الأمر | النوع | رأس MI PRO (نوع / عقد) | التفاصيل |';
    $L[] = '|---|---|---|---|---|';
    foreach ($r['exceptions'] as $x) {
        $L[] = sprintf('| %d | %s | %s | %s | %s |', $x['id'], $x['wo_number'], $kinds[$x['kind']] ?? $x['kind'], $x['header'], $x['detail']);
    }
}
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration065', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
// a re-run that changes nothing keeps the report of the run that did (state=already)
$state = $r['changed'] === [] && $r['inserted'] === 0 ? 'already' : 'before';
if ($state === 'before' || !is_file($reportFile)) {
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 065 on DB={$dbName}: changed=" . count($r['changed'])
    . ' resolved_by_scope=' . (int)($r['existing']['resolved_by_scope'] ?? 0) . ' inserted=' . $r['inserted']
    . ' exceptions=' . count($r['exceptions']) . ' rules_changed=' . $rulesChanged . " state={$state} ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
