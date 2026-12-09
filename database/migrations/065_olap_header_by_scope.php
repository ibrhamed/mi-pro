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
 * $dryRun, resolveByScope: true, onlyOrderIds: the four orders above, headerRowNumbers: their four numbers) — the header
 * sync of migration 010 (type, contract, year, office, audit event per order) restricted to those orders (review M3): no
 * other existing order is touched. An order whose wo_number is not the expected one is skipped. Approved / locked orders
 * are never resolved by the rule. The contract never changes by inference, so the price year and the prices stay; the
 * order's rules are re-evaluated (rules by type: 402 terminations, V-30, site questions) INSIDE the same transaction,
 * and any move of a total rolls everything back — in --dry-run too.
 *
 * In the same transaction (review of batch 15):
 *  - H1: the consultant of the settled orders (and of the rows inserted below) from the owner's sheet (migration 034:
 *    WorkOrderRepository::readConsultantSheet + matchConsultantSheet, number + type) on the NEW type — 034 ran once, on
 *    402, which has no sheet row. Written only where consultant_name is NULL or '' (a name already there is kept),
 *    updated_at kept, one audit event data.consultant_from_sheet per order (with the sheet row).
 *  - M1: the other OLAP jobs of exactly these four numbers (801, meters) get their header-only row (operational_stage
 *    'olap_header', status 'review', no BOQ, total 0) by step 3 of the same sync, as the full sync of 010 inserts every
 *    OLAP job — so the 010 invariant («header_source=olap rows = OLAP jobs − held back») holds right after 065. A number
 *    whose order stays unresolved stays held back (no row).
 *
 * Idempotent: a second run changes nothing (the resolved orders now match their OLAP job, the rows exist, the names are
 * set). --dry-run: applied, measured (money + rules) and rolled back. Writes docs/reports/migration065_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/065_olap_header_by_scope.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';
ini_set('memory_limit', '1G');

use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\OlapReportImporter;
use MiPro\RulesEngine;
use MiPro\WorkOrderRepository;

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
if (!(bool)$pdo->query("SHOW COLUMNS FROM work_orders LIKE 'consultant_name'")->fetch()) {
    fwrite(STDERR, "work_orders.consultant_name missing — apply migration 034 first.\n");
    exit(1);
}
// H1: the owner's consultant sheet (the committed copy migration 034 read)
$csvPath = $rootDir . '/' . WorkOrderRepository::CONSULTANT_SHEET_CSV;
try {
    $sheet = WorkOrderRepository::readConsultantSheet($csvPath);
} catch (RuntimeException $e) {
    fwrite(STDERR, 'MIGRATION 065 FAILED: ' . $e->getMessage() . " — nothing written.\n");
    exit(2);
}
$csvSha = (string)hash_file('sha256', $csvPath);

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
$targetNumbers = [];
foreach (M065_TARGETS as $tid => $tno) {
    $st = $pdo->prepare('SELECT wo_number FROM work_orders WHERE id = :id AND deleted_at IS NULL');
    $st->execute([':id' => $tid]);
    if ((string)$st->fetchColumn() === $tno) {
        $targetIds[] = $tid;
        $targetNumbers[] = $tno;
    }
}
// the rows of these numbers before the run: a row that is not here afterwards was inserted by this run (M1)
$numberRows = static function () use ($pdo, $targetNumbers): array {
    if ($targetNumbers === []) {
        return [];
    }
    return array_map('intval', $pdo->query('SELECT id FROM work_orders WHERE wo_number IN (' . implode(',', array_map([$pdo, 'quote'], $targetNumbers)) . ') ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
};
$idsBefore = $numberRows();
// money gate on the whole table too (the inserted header-only rows carry no money)
$moneySum = static function () use ($pdo): array {
    $m = $pdo->query('SELECT ROUND(SUM(contractor_total), 2), ROUND(SUM(consultant_total), 2) FROM work_orders')->fetch(PDO::FETCH_NUM);
    return [(string)$m[0], (string)$m[1]];
};
$sumBefore = $moneySum();
$audit = new AuditLogger($pdo);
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
$insertedRows = [];
$consultantSet = [];
$consultantOther = [];
// inside the header-sync transaction, before its commit / dry-run rollback: rules re-evaluated, totals compared, the
// inserted header-only rows read (M1) and the consultant filled from the sheet on the new type (H1)
$check = static function (array $rep) use ($pdo, $rules, $sig, $totals, $numberRows, $idsBefore, $targetIds, $sheet, $csvSha, $audit,
    $moneySum, $sumBefore, &$before, &$after, &$rulesChanged, &$moneyMoved, &$insertedRows, &$consultantSet, &$consultantOther): void {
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

    // M1: the header-only rows step 3 inserted for the other OLAP jobs of these numbers
    $newIds = array_values(array_diff($numberRows(), $idsBefore));
    if (count($newIds) !== (int)$rep['inserted']) {
        throw new RuntimeException('the sync reports ' . (int)$rep['inserted'] . ' inserted row(s), ' . count($newIds) . ' new row(s) carry these numbers');
    }
    if ($newIds !== []) {
        $insertedRows = $pdo->query('SELECT id, wo_number, wo_type, contract_no, price_year, office_name, status, operational_stage, header_source, contractor_total, consultant_total
            FROM work_orders WHERE id IN (' . implode(',', $newIds) . ') ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($insertedRows as $ir) {
            if ($ir['operational_stage'] !== WorkOrderRepository::STAGE_OLAP_HEADER || $ir['status'] !== 'review' || $ir['header_source'] !== 'olap'
                || abs((float)$ir['contractor_total']) > 0.005 || abs((float)$ir['consultant_total']) > 0.005) {
                throw new RuntimeException('inserted row ' . $ir['id'] . ' is not a header-only row (olap_header / review / total 0)');
            }
        }
    }

    // H1: the consultant of the settled orders and of the inserted rows, from the sheet on their (new) number + type
    $fillIds = array_values(array_unique(array_merge($targetIds, $newIds)));
    if ($fillIds !== []) {
        $rows = $pdo->query('SELECT id, wo_number, wo_type, consultant_name FROM work_orders WHERE id IN (' . implode(',', $fillIds) . ') ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC);
        $match = WorkOrderRepository::matchConsultantSheet($sheet, $rows);
        $set = $pdo->prepare("UPDATE work_orders SET consultant_name = :n, updated_at = updated_at WHERE id = :id AND (consultant_name IS NULL OR consultant_name = '')");
        foreach ($rows as $o) {
            $id = (int)$o['id'];
            $m = $match[$id];
            $now = trim((string)($o['consultant_name'] ?? ''));
            $line = ['id' => $id, 'wo_number' => (string)$o['wo_number'], 'wo_type' => (string)$o['wo_type'], 'status' => $m['status'],
                'sheet_rows' => $m['rows'], 'names' => $m['names'], 'stored' => $now];
            if ($m['status'] !== 'matched' || $now !== '') {
                $consultantOther[] = $line;
                continue;
            }
            $set->execute([':n' => $m['name'], ':id' => $id]);
            if ($set->rowCount() !== 1) {
                throw new RuntimeException('consultant of order ' . $id . ' not written');
            }
            $audit->log($id, 'data.consultant_from_sheet', null, 'system',
                ['consultant_name' => $o['consultant_name'], 'wo_type' => (string)$o['wo_type']],
                ['consultant_name' => $m['name'], 'sheet_rows' => $m['rows'], 'csv' => WorkOrderRepository::CONSULTANT_SHEET_CSV, 'csv_sha256' => $csvSha],
                'migration 065 (ق-هـ، مراجعة الدفعة 15 H1): الاستشاري من «سجل الإنشاءات» (HORUS MASTER) على النوع ' . $o['wo_type']
                . ' (رقم + نوع، صف ' . implode('، ', $m['rows']) . ') — migration 034 اشتغلت مرة واحدة على النوع القديم 402 اللي ملوش صف في الشيت');
            $consultantSet[] = ['name' => $m['name']] + $line;
        }
    }
    if ($moneySum() !== $sumBefore) {
        throw new RuntimeException('the totals of work_orders moved ' . json_encode($sumBefore) . ' → ' . json_encode($moneySum()) . ' — 065 moves no money');
    }
};
try {
    $r = $olap->syncWorkOrderHeaders($dryRun, true, $targetIds, $check, $targetNumbers);
} catch (Throwable $e) {
    fwrite(STDERR, 'MIGRATION 065 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);

$n2 = static fn($v): string => number_format((float)$v, 2);
$L = [];
$L[] = '# Migration 065 — رأس الأمر الغامض من أولاب بالشغل اللي عليه (ق-هـ (2)، قاعدة V-30)';
$L[] = '';
$L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس — فلوس وقواعد — واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
$L[] = '- المصدر: `docs/owner_questions_from_refs_2026-12-09.md` صف ق-هـ وتفاصيله («الأوامر الغامضة»): رأس الأمر من صف موجود في أولاب (MP:51-54)، و402 مش في أولاب لأي أمر منهم، وأمر العدادات (401 / 801) ما فيهوش تمديد شبكة (V-30، RS:79).';
$L[] = '- القاعدة في المحرك: `OlapReportImporter::pickJobByScope()` عن طريق `syncWorkOrderHeaders(resolveByScope: true)` على الأوامر الأربعة بس (#49 / #51 / #58 / #61) — ولا أمر موجود تاني، وصفوف الرأس الجديدة لشغلات أولاب التانية لنفس الأرقام الأربعة بس (زي المزامنة الكاملة 010). الأمر المعتمد / المقفول ما بيتحسمش بيها، والعقد ما بيتغيرش بالاستنتاج، فالأسعار هي هي. #64 و#22696 = C (برّه التشغيل ده، ما اتلمسوش).';
$L[] = '';
$L[] = '| البند | العدد |';
$L[] = '|---|---|';
$L[] = '| غامضة اتحسمت بالشغل (V-30) | ' . (int)($r['existing']['resolved_by_scope'] ?? 0) . ' |';
$L[] = '| أوامر موجودة اتحدث رأسها | ' . count($r['changed']) . ' |';
$L[] = '| استثناءات باقية (ما اتغيرتش) | ' . count($r['exceptions']) . ' |';
$L[] = '| صفوف رأس جديدة (شغلات أولاب التانية لنفس الأرقام) | ' . (int)$r['inserted'] . ' |';
$L[] = '| شغلات متعلّقة (رقم أمره لسه غامض) | ' . (int)$r['held_back_jobs'] . ' |';
$L[] = '| اتكتب الاستشاري من الشيت | ' . count($consultantSet) . ' |';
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
$L[] = '## صفوف الرأس الجديدة (شغلات أولاب التانية لنفس الأرقام — رأس بس، من غير مقايسة، إجمالي 0)';
$L[] = '';
if ($insertedRows === []) {
    $L[] = 'لا شيء.';
} else {
    $L[] = '| id | رقم الأمر | النوع | العقد | سنة الأسعار | المكتب | الحالة | المرحلة |';
    $L[] = '|---|---|---|---|---|---|---|---|';
    foreach ($insertedRows as $ir) {
        $L[] = sprintf('| %d | %s | %s | %s | %s | %s | %s | %s |', (int)$ir['id'], $ir['wo_number'], $ir['wo_type'], $ir['contract_no'],
            $ir['price_year'] ?? '—', str_replace('|', '¦', (string)($ir['office_name'] ?? '—')), $ir['status'], $ir['operational_stage']);
    }
}
$L[] = '';
$L[] = '## الاستشاري من «سجل الإنشاءات» على النوع الجديد (`' . WorkOrderRepository::CONSULTANT_SHEET_CSV . '`، sha256 `' . $csvSha . '`)';
$L[] = '';
$L[] = '- المطابقة زي migration 034: رقم الأمر + «النوع م»؛ بيتكتب بس في الخانة الفاضية، والاسم الموجود بيفضل، وupdated_at ما بيتغيرش.';
$L[] = '';
if ($consultantSet === [] && $consultantOther === []) {
    $L[] = 'لا شيء.';
} else {
    $L[] = '| id | رقم الأمر | النوع | النتيجة | صف الشيت | الاسم |';
    $L[] = '|---|---|---|---|---|---|';
    foreach ($consultantSet as $x) {
        $L[] = sprintf('| %d | %s | %s | اتكتب | %s | %s |', $x['id'], $x['wo_number'], $x['wo_type'], implode('، ', $x['sheet_rows']), str_replace('|', '¦', $x['name']));
    }
    $whyNot = ['matched' => 'فيه اسم وفضل', 'conflict' => 'تعارض — فاضي', 'empty_in_sheet' => 'الشيت من غير اسم', 'type_mismatch' => 'الرقم في الشيت بنوع تاني بس — فاضي', 'not_found' => 'الرقم مش في الشيت'];
    foreach ($consultantOther as $x) {
        $L[] = sprintf('| %d | %s | %s | %s | %s | %s |', $x['id'], $x['wo_number'], $x['wo_type'], $whyNot[$x['status']] ?? $x['status'],
            $x['sheet_rows'] === [] ? '—' : implode('، ', $x['sheet_rows']), str_replace('|', '¦', $x['stored'] !== '' ? $x['stored'] : implode(' / ', $x['names'])));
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
$state = $r['changed'] === [] && $r['inserted'] === 0 && $consultantSet === [] ? 'already' : 'before';
if ($state === 'before' || !is_file($reportFile)) {
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 065 on DB={$dbName}: changed=" . count($r['changed'])
    . ' resolved_by_scope=' . (int)($r['existing']['resolved_by_scope'] ?? 0) . ' inserted=' . $r['inserted']
    . ' held_back=' . (int)$r['held_back_jobs'] . ' consultant_set=' . count($consultantSet)
    . ' exceptions=' . count($r['exceptions']) . ' rules_changed=' . $rulesChanged . " state={$state} ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
