<?php
declare(strict_types=1);

/**
 * Team MATERIALS suite (2026-12-09) — standalone: php tests/team/materials.php with MIPRO_DB_NAME=mipro_test_<name>
 * (a clone of mipro_golden brought to the post-batch-10 state: 034, scripts/import_olap.php, 035, 037, 038, 039, then 050).
 * Refuses any DB that is not «mipro_test_*». Read-only on the data except migration 050's own idempotent re-run.
 *
 *  M1. warehouse statement identity (ADR-174 / HORUS ingest_warehouse.py:113-121): المتبقي = المصروف − المستخدم − الرجيع;
 *      a row of zeros is not checked; a cell not read stays null; المصروف / الرجيع from the statement only; a failing row is
 *      not a reading (no WAREHOUSE context, not taken by MaterialScreenFill, unread + reason, internal log);
 *  M2. YSMS0H9: all five columns + «الفعلية − المصروفة + المعادة = المتبقية» ±0.011 (WH engine/ingest.py:54-73);
 *  M3. migration 050: material → execution item links («تنفيذ») from the SEC assembly tables, with their source; never a
 *      suggestion; the 15 materials without an official 1:1 item stay unmapped;
 *  M4. orders 172 / 74 / 173 / #4 / #16: the readings plan changes no stored row, money totals unchanged, and the EXEC key
 *      of the five linked materials of 172.
 * Prints PASS / FAIL per check; exit 1 on the first failure.
 */

$root = dirname(__DIR__, 2);
$phpBin = PHP_BINARY;
$dbName = (string)getenv('MIPRO_DB_NAME');
if (!str_starts_with($dbName, 'mipro_test_') || preg_match('/^mipro_test_[A-Za-z0-9_]+$/', $dbName) !== 1) {
    fwrite(STDERR, "ABORT: tests/team/materials.php runs only on a «mipro_test_*» clone (MIPRO_DB_NAME), not '" . ($dbName !== '' ? $dbName : '?') . "'.\n");
    exit(2);
}

require_once $root . '/src/bootstrap.php';

use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\MaterialLinkRepository;
use MiPro\MaterialScreenFill;
use MiPro\OcrService;
use MiPro\SmartSuggestionEngine;

$config = require $root . '/config/config.php';
if ((string)$config['db']['name'] !== $dbName) {
    fwrite(STDERR, "ABORT: config resolved DB '{$config['db']['name']}' ≠ MIPRO_DB_NAME '{$dbName}'.\n");
    exit(2);
}
$pdo = Database::connect($config['db']);
ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mipro_team_materials_' . getmypid() . '.log');

$passes = 0;
function check(bool $cond, string $msg): void
{
    global $passes;
    if (!$cond) {
        echo "FAIL: {$msg}\n";
        exit(1);
    }
    $passes++;
    echo "PASS: " . mb_substr(strtok($msg, "\n") ?: $msg, 0, 160) . "\n";
}

// ---- M0. lint of the files this team touches
foreach (['src/OcrService.php', 'src/MaterialScreenFill.php', 'src/MaterialLinkRepository.php', 'database/migrations/050_material_exec_links.php'] as $f) {
    $o = [];
    $c = 0;
    exec(escapeshellarg($phpBin) . ' -l ' . escapeshellarg($root . '/' . $f) . ' 2>&1', $o, $c);
    check($c === 0, "M0 lint {$f}: " . implode(' ', $o));
}

// ---- M1. warehouse statement identity
check(OcrService::warehouseIdentity(11932.0, 15507.0, 0.0, 3575.0) === 'ok'
    && OcrService::warehouseIdentity(53.0, 2.0, 0.0, 31.0) === 'fault'
    && OcrService::warehouseIdentity(20.0, 10.0, 10.0, 0.0) === 'ok'
    && OcrService::warehouseIdentity(20.0, 10.0, 0.0, 0.0) === 'fault'
    && OcrService::warehouseIdentity(0.0, 0.0, 0.0, 0.0) === 'zero'
    && OcrService::warehouseIdentity(null, 28.0, 0.0, 38.0) === 'unchecked',
    'M1 identity: المتبقي = المصروف − المستخدم − الرجيع (sign of المتبقي ignored), the return counts, zeros = not checked, a null cell = unchecked');

$t74 = "تقرير موازنة مواد امر عمل\nالمسنحدم الموقع\n“3575 15507 11932 CABLE,PWR,15KV,AL,3X500/35M TOTAL 8114004\n31 2 53 TERM TOTAL 9121144\n"
    . "“19 30 Fry JOINT KIT 500*500MM AL TOTAL 8121150\n3 10 2B TERM TOTAL 9121152\nCABLE slo ZH 1 joint kt 185/500 252065378 8121156\n";
$w74 = array_column(OcrService::parseWarehouseReportScreen($t74), null, 'material_code');
check(array_map(static fn(array $r): ?float => $r['used_qty'], $w74) === ['8114004' => 15507.0, '8121144' => 2.0, '8121150' => 30.0, '8121152' => 10.0, '8121156' => 1.0]
    && array_map(static fn(array $r): ?float => $r['balance_qty'], $w74) === ['8114004' => 3575.0, '8121144' => 31.0, '8121150' => 19.0, '8121152' => 3.0, '8121156' => null]
    && array_column($w74, 'check', 'material_code') === ['8114004' => 'ok', '8121144' => 'fault', '8121150' => 'unchecked', '8121152' => 'unchecked', '8121156' => 'unchecked']
    && $w74['8121150']['issued_qty'] === null && $w74['8121152']['issued_qty'] === null && $w74['8114004']['returned_qty'] === 0.0
    && str_contains($w74['8121144']['fault'], 'مش متسق مع صفّه'),
    'M1 order 74 statement: 3575/15507/11932 adds up; «31 2 53» fails every cell order (fault, kept for review); a garbled cell («Fry», «2B») is null and leaves the row unchecked — never 0 ' . json_encode($w74, JSON_UNESCAPED_UNICODE));

$tCells = "تقرير موازنة مواد امر عمل\n5 3 12 20 CABLE,PWR,15KV,AL,3X500/35M TOTAL 8114004\n0 0 0 JOINT KIT 500*500MM AL TOTAL 8121150\n"
    . "8 12 20 JOINT KIT 500*500MM AL TOTAL 8121152\n“20 20 cable,CNTRL,750V TOTAL 8111011\n2 22 TERMINATION KIT TOTAL 8121008\n"
    . "a 671677 CABLE,PWR,15KV TOTAL 8114005\n4 4 6 JOINT KIT 500*500MM AL 252113059 8121144\n4 2 6 JOINT KIT 500*500MM AL TOTAL 8121144\n";
$wc = array_column(OcrService::parseWarehouseReportScreen($tCells), null, 'material_code');
check(isset($wc['8114004']) && $wc['8114004']['check'] === 'ok' && $wc['8114004']['returned_qty'] === 3.0 && $wc['8114004']['used_qty'] === 12.0 && $wc['8114004']['issued_qty'] === 20.0
    && !isset($wc['8121150'])
    && $wc['8121152']['check'] === 'ok' && $wc['8121152']['used_qty'] === 12.0 && $wc['8121152']['issued_qty'] === 20.0 && $wc['8121152']['returned_qty'] === null && $wc['8121152']['balance_qty'] === null
    && $wc['8111011']['check'] === 'ok' && $wc['8111011']['used_qty'] === 20.0 && $wc['8111011']['issued_qty'] === null
    && $wc['8121008']['check'] === 'fault' && !isset($wc['8114005'])
    && $wc['8121144']['total_row'] === true && $wc['8121144']['used_qty'] === 2.0 && $wc['8121144']['issued_qty'] === 6.0,
    'M1 cells: 4 cells = المتبقي/الرجيع/المستخدم/المصروف; a row of zeros is not a reading; 3 cells — المتبقي or الرجيع blank (both add up: that cell stays null); «20 20» adds up both ways with the same المستخدم (المصروف unknown = null); «2 22» adds up no way = fault; nothing used read = no row; the TOTAL row wins over a detail row ' . json_encode($wc, JSON_UNESCAPED_UNICODE));

$whItems = (new OcrService($pdo))->detectEntities($t74)['items'];
$whCtx = array_values(array_filter(array_column($whItems, 'context'), static fn(string $c): bool => str_starts_with($c, 'WAREHOUSE')));
check(in_array('WAREHOUSE: 8114004|15507|11932|0|3575', $whCtx, true)
    && in_array('WAREHOUSE: 8121150|30|||19', $whCtx, true)
    && array_filter($whCtx, static fn(string $c): bool => str_contains($c, '8121144')) === [],
    'M1 OCR context «WAREHOUSE: code|used|issued|returned|balance» (an unread cell empty, never 0); the failing 8121144 row is not stored as a reading ' . json_encode($whCtx));

$fromCtx = MaterialScreenFill::screensFromOcr([['document_id' => 7, 'extracted_text' => '', 'extracted_items_json' => json_encode([
    ['context' => 'WAREHOUSE: 8114004|15507|11932|0|3575'], ['context' => 'WAREHOUSE: 8121150|30|||19'], ['context' => 'WAREHOUSE: 8121152|10|20'],
])]])['warehouse'];
check(count($fromCtx) === 3 && $fromCtx[0]['returned'] === 0.0 && $fromCtx[0]['balance'] === 3575.0 && $fromCtx[1]['issued'] === null && $fromCtx[1]['balance'] === 19.0
    && $fromCtx[2]['used'] === 10.0 && $fromCtx[2]['issued'] === 20.0 && $fromCtx[2]['returned'] === null,
    'M1 a stored context (5 fields, or the older 3) reads back with its empty cells null ' . json_encode($fromCtx));

$v74 = MaterialScreenFill::valuesByCode(['ysms' => [
        ['code' => '08114004', 'group' => '', 'disbursed' => 11932.0, 'actual' => 11932.0, 'doc' => 2],
        ['code' => '08121144', 'group' => '', 'disbursed' => 53.0, 'actual' => 53.0, 'doc' => 2],
        ['code' => '08121009', 'group' => '', 'disbursed' => 38.0, 'actual' => 38.0, 'doc' => 2],
    ], 'warehouse' => array_merge(MaterialScreenFill::screensFromOcr([['document_id' => 1, 'extracted_text' => $t74, 'extracted_items_json' => '[]']])['warehouse'],
        [['code' => '8121009', 'used' => 28.0, 'issued' => null, 'balance' => 38.0, 'doc' => 1]])]);
check($v74['8114004']['issued'] === 15507.0 && $v74['8114004']['wh_issued'] === 11932.0 && $v74['8114004']['unread_reasons'] === []
    && $v74['8121144']['issued'] === null && $v74['8121144']['wh_used'] === null && count($v74['8121144']['unread_reasons']) === 1
    && count($v74['8121144']['conflicts']) === 1 && str_contains($v74['8121144']['conflicts'][0], 'مش متسق مع صفّه')
    && $v74['8121009']['issued'] === 28.0 && $v74['8121009']['unread_reasons'] === [],
    'M1 MaterialScreenFill: a failing statement row is not taken (ISSUED empty, unread + reason); المصروف comes from the statement only — no UDS «المصروفة» stands in for it (8121009: the statement has no المصروف cell → unchecked, its المستخدم 28 is a reading) ' . json_encode($v74, JSON_UNESCAPED_UNICODE));

// ---- M2. YSMS0H9 identity
$ysScreen = "YSMS0H9\nالمتبقية الكمية\n0,00\n0,00\n5,00\nالمعادة الكمية\n0,00\n2,00\n0,00\n"
    . "المصروفة الكمية\n300,00\n6,00\n2,00\nالفعلية الكمية\n300,00\n4,00\n2,00\nالتقديرية الكمية\n300,00\n6,00\n2,00\n"
    . "MAT GROUP\n1010102003\n1010202002\n1010302004\nالانشاءات أعمال\n08114004\n08121150\n08121152\n";
$ys = array_column(OcrService::parseYsms0h9Screen($ysScreen), null, 'material_code');
check(count($ys) === 3 && $ys['08114004']['check'] === 'ok' && $ys['08121150']['check'] === 'ok' && $ys['08121152']['check'] === 'fault'
    && $ys['08121150']['returned'] === 2.0 && $ys['08121152']['remaining'] === 5.0 && $ys['08121152']['actual'] === 2.0 && $ys['08121152']['estimated'] === 2.0
    && str_contains($ys['08121152']['fault'], 'مش متسق'),
    'M2 YSMS0H9: all five columns read; الفعلية − المصروفة + المعادة = المتبقية ±0.011 (4 − 6 + 2 = 0 ok; 2 − 2 + 0 ≠ 5 fault) ' . json_encode($ys, JSON_UNESCAPED_UNICODE));
check(OcrService::ysmsIdentity(['actual' => 10.0, 'disbursed' => 9.99, 'returned' => 0.0, 'remaining' => 0.0])[0] === 'ok'
    && OcrService::ysmsIdentity(['actual' => 10.0, 'disbursed' => 9.98, 'returned' => 0.0, 'remaining' => 0.0])[0] === 'fault'
    && OcrService::ysmsIdentity(['actual' => 10.0, 'disbursed' => null, 'returned' => 0.0, 'remaining' => 0.0])[0] === 'unchecked',
    'M2 tolerance ±0.011 (0.01 off passes, 0.02 off fails); a cell not read = unchecked');
$ysNeg = array_column(OcrService::parseYsms0h9Screen(str_replace("المتبقية الكمية\n0,00\n0,00\n5,00\n", "المتبقية الكمية\n0,00\n2,00-\n5,00\n", $ysScreen)), null, 'material_code');
$ysOver = array_column(OcrService::parseYsms0h9Screen(str_replace(["المتبقية الكمية\n0,00\n0,00\n5,00\n", "المعادة الكمية\n0,00\n2,00\n0,00\n"],
    ["المتبقية الكمية\n0,00\n2,00-\n0,00\n", "المعادة الكمية\n0,00\n0,00\n0,00\n"], $ysScreen)), null, 'material_code');
check($ysNeg['08121150']['remaining'] === 2.0 && $ysNeg['08121150']['check'] === 'fault'
    && $ysOver['08121150']['remaining'] === 2.0 && $ysOver['08121150']['check'] === 'ok' && $ysOver['08121152']['check'] === 'ok',
    'M2 «المتبقية» printed with SAP\'s trailing minus («2,00-», an over-issue: 4 − 6 + 0 = −2) is read as its size and compared without sign (the OCR loses the sign as often as it keeps it); a wrong size still fails ' . json_encode([$ysNeg['08121150'], $ysOver['08121150']], JSON_UNESCAPED_UNICODE));
$ysCtx = array_values(array_filter(array_column((new OcrService($pdo))->detectEntities($ysScreen)['items'], 'context'), static fn(string $c): bool => str_starts_with($c, 'YSMS0H9:')));
$ysVals = MaterialScreenFill::valuesByCode(MaterialScreenFill::screensFromOcr([['document_id' => 5, 'extracted_text' => $ysScreen, 'extracted_items_json' => '[]']]));
check(in_array('YSMS0H9: 08121152|1010302004||', $ysCtx, true) && in_array('YSMS0H9: 08121150|1010202002|6|4', $ysCtx, true)
    && $ysVals['8121152']['planned'] === null && $ysVals['8121152']['unread'] === true && count($ysVals['8121152']['unread_reasons']) === 1
    && $ysVals['8121150']['planned'] === 4.0 && $ysVals['8114004']['planned'] === 300.0,
    'M2 a failing YSMS0H9 row is not stored as a reading (context cells empty; PLANNED not taken, unread + reason); the rows that add up are ' . json_encode([$ysCtx, $ysVals], JSON_UNESCAPED_UNICODE));
$y173 = OcrService::parseYsms0h9Screen((string)$pdo->query('SELECT extracted_text FROM wo_ocr_results WHERE document_id = 68 ORDER BY id DESC LIMIT 1')->fetchColumn());
check(count($y173) === 5 && array_unique(array_column($y173, 'check')) === ['ok'],
    'M2 the real 173 screen (document 68): its 5 rows add up ' . json_encode(array_column($y173, 'check', 'material_code')));

// ---- M3. migration 050
$o = [];
$c = 0;
exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($root . '/database/migrations/050_material_exec_links.php') . ' 2>&1', $o, $c);
check($c === 0 && str_contains(implode(' ', $o), 'changed=0 state=already') && str_contains(implode(' ', $o), 'already=8'),
    'M3 migration 050 is applied on the clone and a re-run changes nothing: ' . implode(' ', $o));
$exec = $pdo->query("SELECT material_code, price_year, item_code, status, source FROM material_item_links WHERE relation = 'تنفيذ' ORDER BY material_code, price_year")->fetchAll(PDO::FETCH_ASSOC);
$want = ['8113004|2021' => '304010201', '8113004|2026' => '304010201', '8121040|2026' => '305020401', '8312027|2026' => '308010101',
    '8321012|2021' => '309020101', '8321012|2026' => '308020101', '8569114|2021' => '309020203', '8569114|2026' => '308020203'];
$got = [];
foreach ($exec as $e) {
    $got[$e['material_code'] . '|' . $e['price_year']] = $e['item_code'];
}
ksort($got);
check($got === $want && array_unique(array_column($exec, 'status')) === ['active']
    && array_filter($exec, static fn(array $e): bool => !str_contains($e['source'], 'sha256') || !str_contains($e['source'], 'asm ') || !str_contains($e['source'], '1:1')) === [],
    'M3 the 8 «تنفيذ» links (SEC assemblies, 1:1 in every shared assembly) with their source (workbook sha256 + sheet + assemblies + rows) ' . json_encode($got));
$links = new MaterialLinkRepository($pdo);
$el = static fn(string $m, int $y, string $t): ?string => $links->execLink($m, $y, $t)['item_code'] ?? null;
check($el('8321012', 2026, '430') === '308020101' && $el('08569114', 2026, '430') === '308020203' && $el('8113004', 2026, '430') === '304010201'
    && $el('8121040', 2026, '430') === '305020401' && $el('8312027', 2026, '430') === '308010101' && $el('8321012', 2021, '450') === '309020101'
    && $el('8121040', 2021, '450') === null && $el('8312027', 2021, '450') === null,
    'M3 execLink: the exact-year execution item; none for a year without an official 1:1 item');
$unmapped = ['8321135', '8020201', '8111011', '8111101', '8111102', '8122008', '8122012', '8122034', '8202030', '8202053', '8202054', '8202098', '8202189', '7110090', '8122045'];
check(array_filter($unmapped, static fn(string $m): bool => $links->execLink($m, 2026, '430') !== null || $links->execLink($m, 2021, '460') !== null) === [],
    'M3 the 15 materials with no official 1:1 item stay unmapped (no guess)');
$sugg = array_column($links->findActiveLinks('8321012', 2026, '430'), 'relation');
$state = $links->linkState('8113004', 2026, '430');
check(!in_array('تنفيذ', $sugg, true) && count($sugg) === 4 && count($state['active']) === 1 && $state['active'][0]['item_code'] === '304010201'
    && !in_array('تنفيذ', array_column($state['active'], 'relation'), true),
    'M3 an «تنفيذ» row is never a suggestion: findActiveLinks / linkState read the table as before ' . json_encode($sugg, JSON_UNESCAPED_UNICODE));

// ---- M4. the five orders
$docs = new DocumentRepository($pdo, $root);
// 172 after migration 063 (team prices, decision ق1): the three 2021 lab lines archived, −8,423.00
$m063 = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_063'")->fetchColumn() > 0;
$money = ['172' => [$m063 ? 1151528.74 : 1159951.74, 77084.86], '74' => [2576651.26, 307518.75], '173' => [2146587.40, 256498.37], // live after batch 10 (golden 2026-12-09 14:21)
        '4' => [4573114.02, 548773.69], '16' => [302521.90, 35828.98]];
// review L9: after migration 072 (batch 17) #16 = 700,208.40 / 84,025.00 (D-16, its 7 lab / VLF lines out of the totals);
// the line sum below reads the counted lines only (CalculationEngine::countedSql), the same set as the order totals
$m072 = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_072'")->fetchColumn() > 0;
if ($m072) {
    $money['16'] = [700208.40, 84025.00];
}
$counted = (bool)$pdo->query("SHOW COLUMNS FROM wo_boq_items LIKE '" . \MiPro\CalculationEngine::EXCLUDED_COLUMN . "'")->fetch() ? ' AND ' . \MiPro\CalculationEngine::countedSql() : '';
foreach ($money as $id => [$cTot, $kTot]) {
    $id = (int)$id;
    $ocr = $pdo->query("SELECT document_id, extracted_text, extracted_items_json FROM wo_ocr_results WHERE work_order_id = {$id}")->fetchAll(PDO::FETCH_ASSOC);
    $mats = $pdo->query("SELECT * FROM wo_materials WHERE work_order_id = {$id}")->fetchAll(PDO::FETCH_ASSOC);
    $plan = MaterialScreenFill::plan($mats, MaterialScreenFill::valuesByCode(MaterialScreenFill::screensFromOcr($ocr)), MaterialScreenFill::udsActualDocs($pdo, $docs, $id));
    $tot = $pdo->query("SELECT ROUND(SUM(contractor_line_total), 2) c, ROUND(SUM(consultant_line_total), 2) k FROM wo_boq_items WHERE work_order_id = {$id}{$counted}")->fetch(PDO::FETCH_ASSOC);
    check($plan['updates'] === [] && abs((float)$tot['c'] - $cTot) < 0.005 && abs((float)$tot['k'] - $kTot) < 0.005,
        "M4 order #{$id}: the new readers change no stored material row (plan = 0 updates) and the money is unchanged ({$tot['c']} / {$tot['k']})");
}
$o172 = $pdo->query('SELECT * FROM work_orders WHERE id = 172')->fetch(PDO::FETCH_ASSOC);
$boqQty = [];
foreach ($pdo->query('SELECT item_code, quantity FROM wo_boq_items WHERE work_order_id = 172') as $b) {
    $boqQty[(string)$b['item_code']] = ($boqQty[(string)$b['item_code']] ?? 0.0) + (float)$b['quantity'];
}
$execQ = [];
foreach (['8321012', '8569114', '8113004', '8121040', '8312027'] as $m) {
    $l = $links->execLink($m, (int)$o172['price_year'], (string)$o172['wo_type']);
    $execQ[$m] = isset($boqQty[$l['item_code']]) ? round($boqQty[$l['item_code']] / $l['qty_multiplier'], 3) : null;
}
check($execQ === ['8321012' => 9.0, '8569114' => 9.0, '8113004' => 81.0, '8121040' => 18.0, '8312027' => 32.0],
    'M4 order 172: the execution items of the five linked materials are in its survey (EXEC once withMaterialExec reads execLink) ' . json_encode($execQ));
SmartSuggestionEngine::$useMaterialLinks = false;
$tab = SmartSuggestionEngine::withMaterialExec($pdo->query('SELECT * FROM wo_materials WHERE work_order_id = 172')->fetchAll(PDO::FETCH_ASSOC),
    $pdo->query('SELECT item_code, quantity FROM wo_boq_items WHERE work_order_id = 172')->fetchAll(PDO::FETCH_ASSOC), (string)$o172['wo_type'], $links, (int)$o172['price_year']);
$tabExec = array_column($tab, 'exec_qty', 'material_code');
check($tabExec['8111007'] === 8192.0 && $tabExec['8114004'] === 6818.0 && $tabExec['8121010'] === 64.0 && $tabExec['8121144'] === 18.0 && $tabExec['8121150'] === 19.0,
    'M4 order 172 materials tab today (code map): the mapped rows keep their EXEC ' . json_encode($tabExec));

echo "ALL PASS: {$passes} checks on {$dbName}\n";
exit(0);
