<?php
declare(strict_types=1);

/**
 * Team MATERIALS — warehouse statement of order 262089911 (#172), read cell by cell (2026-12-09, owner: «رجع النموذج زي
 * الاول وفيه الكميات فقط وكل كمية من مصدرها»). Standalone, no database: php tests/team/warehouse_172.php
 * Needs Python + Pillow + numpy + Tesseract (eng) — the same as document OCR; a missing reader is a FAIL, not a skip.
 *
 *  W1. scripts/extract_pdf.py --warehouse-grid on «262089911 المستودع.jpeg» (document 64, tests/fixtures/warehouse): every
 *      row of the statement read with the values printed on it (read by eye from the image: المصروف / المستخدم بالموقع /
 *      الرجيع / المتبقي), every row adds up; the 9-digit code cut at the image's right edge is NOT read (no guess);
 *  W2. the stored Tesseract text of document 64 alone gives 3 rows (1 adds up); with the grid block 29 rows, all add up;
 *  W3. the WHGRID rules: blank = 0, «?» = not read (unchecked), a row that does not add up gives no «المستخدم بالموقع»,
 *      the 911 → 811 slip, not-a-code skipped, a material's TOTAL row wins, a grid fault does not hide an OCR line that adds up;
 *  W4. MaterialScreenFill: ISSUED = the statement's «المستخدم بالموقع» (no UDS fallback); the tooltip reason of an empty
 *      ISSUED cell (no statement / blank in the statement / not read in it);
 *  W5. the materials tab and the print: quantity cells hold a number or «—» only — no sentence spans in them.
 * Prints PASS / FAIL per check; exit 1 on the first failure.
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\MaterialScreenFill;
use MiPro\OcrService;

$passes = 0;
function check(bool $cond, string $msg): void
{
    global $passes;
    if (!$cond) {
        echo "FAIL: {$msg}\n";
        exit(1);
    }
    $passes++;
    echo 'PASS: ' . mb_substr(strtok($msg, "\n") ?: $msg, 0, 160) . "\n";
}

$fx = $root . '/tests/fixtures/warehouse';
$img = $fx . '/262089911_warehouse.jpeg';
$oldText = (string)file_get_contents($fx . '/262089911_warehouse_ocr_2026-12-06.txt');

// the statement as printed (document 64, read by eye): code => [المصروف, المستخدم بالموقع, الرجيع, المتبقي]; a blank cell = 0
const W172_TRUTH = [
    '8020201' => [32, 1, 0, 31], '8111005' => [160, 184, 0, 24], '8111006' => [0, 591, 0, 591], '8111007' => [7737, 7977, 0, 240],
    '8111011' => [0, 20, 0, 20], '8111101' => [0, 3, 0, 3], '8111102' => [279, 48, 0, 231], '8113004' => [60, 0, 0, 60],
    '8113005' => [0, 48, 0, 48], '8114004' => [6779, 6771, 0, 8], '8121008' => [22, 0, 0, 22], '8121009' => [38, 0, 0, 38],
    '8121010' => [64, 0, 0, 64], '8121037' => [0, 12, 0, 12], '8121040' => [18, 0, 0, 18], '8121144' => [18, 4, 0, 14],
    '8121150' => [26, 17, 0, 9], '8122008' => [0, 5, 0, 5], '8122012' => [0, 3, 0, 3], '8122034' => [36, 8, 0, 28],
    '8202030' => [0, 2, 0, 2], '8202053' => [108, 0, 0, 108], '8202054' => [0, 10, 0, 10], '8202098' => [0, 10, 0, 10],
    '8202189' => [108, 0, 0, 108], '8312027' => [32, 1, 0, 31], '8321012' => [5, 2, 0, 3], '8321135' => [4, 0, 0, 4],
    '8569114' => [9, 2, 0, 7],
];

// ---- W1. the grid reader on the image
check(is_file($img), 'W1 fixture: ' . $img);
$t0 = microtime(true);
$grid = (new ReflectionClass(OcrService::class))->newInstanceWithoutConstructor()->warehouseGridText($img); // no database needed
$secs = round(microtime(true) - $t0, 1);
check(str_starts_with($grid, OcrService::WAREHOUSE_GRID_HEADER), "W1 the reader returns a grid block ({$secs}s) — Python / Pillow / numpy / Tesseract installed: " . mb_substr($grid, 0, 80));
$lines = array_values(array_filter(explode("\n", $grid), static fn(string $l): bool => str_starts_with($l, 'WHGRID|')));
check(count($lines) === 31, 'W1 31 table rows found (29 materials + a detail row and the TOTAL row of the cut code): ' . count($lines));
$rows = array_column(OcrService::parseWarehouseReportScreen($grid), null, 'material_code');
$got = array_map(static fn(array $r): array => [$r['issued_qty'], $r['used_qty'], $r['returned_qty'], $r['balance_qty']], $rows);
$want = array_map(static fn(array $v): array => array_map('floatval', $v), W172_TRUTH);
$diff = [];
foreach ($want as $c => $v) {
    if (($got[$c] ?? null) !== $v) {
        $diff[$c] = ['want' => $v, 'got' => $got[$c] ?? null];
    }
}
check($diff === [] && count($rows) === 29, 'W1 every material of the statement read with its printed values (29 / 29): ' . json_encode($diff));
check(array_unique(array_column($rows, 'check')) === ['ok'] && array_unique(array_column($rows, 'total_row')) === [true],
    'W1 every row adds up (المتبقي = المصروف − المستخدم − الرجيع) and is a TOTAL row');
check(preg_grep('/^WHGRID\|9\d{8}\|/', $lines) === [] && !isset($rows['907110090']) && !isset($rows['907110050']),
    'W1 the 9-digit code cut at the image edge («90711009 / 0», last digit clipped) is not read — no guessed code');

// ---- W2. the stored text alone vs with the grid
$before = OcrService::parseWarehouseReportScreen($oldText);
$after = OcrService::parseWarehouseReportScreen($oldText . "\n" . $grid);
$ok = static fn(array $rs): int => count(array_filter($rs, static fn(array $r): bool => $r['check'] === 'ok'));
check(count($before) === 3 && $ok($before) === 1, 'W2 the stored Tesseract text of document 64 reads 3 rows, 1 adds up: ' . count($before) . ' / ' . $ok($before));
check(count($after) === 29 && $ok($after) === 29, 'W2 with the grid block: 29 rows, 29 add up: ' . count($after) . ' / ' . $ok($after));

// ---- W3. WHGRID rules
$g = static fn(string ...$l): array => array_column(OcrService::parseWarehouseReportScreen(implode("\n", $l)), null, 'material_code');
$r = $g('WHGRID|8111006|TOTAL||591||-591|CABLE', 'WHGRID|8121009|TOTAL|?|||38|TERM', 'WHGRID|8121010|TOTAL|64|60||64|TERM');
check($r['8111006']['issued_qty'] === 0.0 && $r['8111006']['used_qty'] === 591.0 && $r['8111006']['balance_qty'] === 591.0 && $r['8111006']['check'] === 'ok'
    && !isset($r['8121009']) && $r['8121010']['check'] === 'fault' && $r['8121010']['fault'] !== '',
    'W3 blank = 0 (checked), «?» = not read (an unchecked row with nothing used says nothing), a row that does not add up = fault');
$r = $g('WHGRID|9121150|TOTAL|26|17||9|JOINT', 'WHGRID|4121144|TOTAL|18|4||14|TERM', 'WHGRID|8122045|WO|12|5||7|CONN', 'WHGRID|8122045|TOTAL|20|8||12|CONN');
check(isset($r['8121150']) && !isset($r['4121144']) && $r['8122045']['total_row'] === true && $r['8122045']['used_qty'] === 8.0,
    'W3 the 912 → 812 slip read back, a 7-digit number not starting 8 / 9 is not a code, the TOTAL row wins over a detail row');
$r = $g('تقرير موازنة مواد', '“3575 15507 11932 CABLE,PWR,15KV,AL,3X500/35M TOTAL 8114004', 'WHGRID|8114004|TOTAL|11932|15607||3575|CABLE');
check($r['8114004']['check'] === 'ok' && $r['8114004']['used_qty'] === 15507.0,
    'W3 a grid row that does not add up does not hide the OCR line of the same code that does');
$r = $g('WHGRID|8114004|TOTAL|11932|15607||3575|CABLE');
check($r['8114004']['check'] === 'fault', 'W3 … and is kept (for review, not a reading) when no line reads the code');

// ---- W4. MaterialScreenFill: ISSUED = «المستخدم بالموقع» of the statement only
$screens = MaterialScreenFill::screensFromOcr([['document_id' => 64, 'extracted_text' => $oldText . "\n" . $grid]]);
$values = MaterialScreenFill::valuesByCode($screens);
check($values['8111007']['issued'] === 7977.0 && $values['8111007']['issued_src'] === 'warehouse' && $values['8111007']['issued_doc'] === 64
    && $values['8114004']['issued'] === 6771.0 && $values['8020201']['issued'] === 1.0 && $values['8113004']['issued'] === null,
    'W4 ISSUED = the statement\'s «المستخدم بالموقع» (8111007 = 7977, 8114004 = 6771, 8020201 = 1); a blank cell gives none (8113004)');
$sc = MaterialScreenFill::statementCodes([['extracted_text' => $oldText . "\n" . $grid]]);
check(MaterialScreenFill::issuedEmptyReason('8113004', $sc) === MaterialScreenFill::ISSUED_BLANK_IN_STATEMENT
    && MaterialScreenFill::issuedEmptyReason('7110090', $sc) === MaterialScreenFill::ISSUED_NOT_IN_STATEMENT
    && MaterialScreenFill::issuedEmptyReason('8113004', MaterialScreenFill::statementCodes([['extracted_text' => 'YSMS0H9 only']])) === MaterialScreenFill::ISSUED_EMPTY_REASON
    && ($sc['8111007'] ?? '') === 'used',
    'W4 the reason of an empty ISSUED cell: blank in the statement / not read in it / no statement on the order');

// ---- W5. numbers only in the quantity cells (the reasons are tooltips)
$tab = (string)file_get_contents($root . '/templates/orders/tabs/materials.php');
$tbl = substr($tab, (int)strpos($tab, 'id="rn061-materials-table"'), (int)strpos($tab, '</table>') - (int)strpos($tab, 'id="rn061-materials-table"'));
check($tbl !== '' && !str_contains($tbl, 'rn061-cell-note') && !str_contains($tbl, 'ISSUED_EMPTY_REASON') && str_contains($tbl, 'title="<?= Security::e($issuedTip) ?>"')
    && str_contains($tab, 'id="rn061-materials-sources"') && str_contains($tab, 'rn061-issued-toggle') && str_contains($tab, 'Helpers::formatMaterialCode'),
    'W5 the materials tab: no sentence inside a cell (tooltips + one footnote line), the ISSUED toggle and the leading-zero code kept');
$pr = (string)file_get_contents($root . '/templates/orders/export_print.php');
check(!str_contains($pr, 'ISSUED_EMPTY_REASON') && !preg_match('/exec_hint[^\n]*<span/', $pr),
    'W5 the print: no «لا يوجد بيان مستودع مرفق» / EXEC reason sentence inside its cells');

echo "\nALL {$passes} CHECKS PASSED\n";
