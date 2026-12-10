<?php
declare(strict_types=1);

/**
 * MI PRO — team suite «قواعد المحرك» (rules engine): stageable tier C, the as-built source of 304 / 305 (ADR-154 / ADR-020,
 * rules V-48 / V-49), the equipment questions on 802 / 804.
 * Standalone: php tests/team/rules.php with MIPRO_DB_NAME=mipro_test_<x> (any other DB is refused). Writes nothing it
 * does not roll back. Prints PASS / FAIL lines; exit 1 on any failure.
 */

$root = dirname(__DIR__, 2);
$dbName = (string)getenv('MIPRO_DB_NAME');
if (!str_starts_with($dbName, 'mipro_test_')) {
    fwrite(STDERR, "ABORT: MIPRO_DB_NAME must be a mipro_test_* database, not '" . ($dbName !== '' ? $dbName : '?') . "'.\n");
    exit(2);
}
require_once $root . '/src/bootstrap.php';

use MiPro\BoqPreparationService;
use MiPro\Database;
use MiPro\SiteQuestionService;
use MiPro\RuleRegistry;
use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\PackageMaterialList;
use MiPro\RulesEngine;
use MiPro\SmartSuggestionEngine;

$config = require (is_file($root . '/config/config.php') ? $root . '/config/config.php' : $root . '/config/config.example.php');
$pdo = Database::connect($config['db']);
if ((string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName) {
    fwrite(STDERR, "ABORT: connected to another database.\n");
    exit(2);
}

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};

// ---------------------------------------------------------------------------------------------------------------------
// R-1 stageable(): a tier-C card is never auto-staged (golden exam: S-04 historical cards on 21 of 23 orders), except a
//     rule that keeps its staging on purpose (P2 on 402 / 430 / 441 / 460: rule_id set, not suggest_only)
// ---------------------------------------------------------------------------------------------------------------------
$card = static fn(string $code, string $tier, array $extra = []): array => $extra + ['item_code' => $code, 'quantity' => 1.0, 'confidence_tier' => $tier,
    'suggest_only' => false, 'link_unconfirmed' => false, 'rule_id' => null];
$stage = array_column(BoqPreparationService::stageable([
    $card('307030001', 'C'),                                            // S-04 historical learning
    $card('501010005', 'C'),
    $card('309010515', 'C', ['rule_id' => 'P2']),                       // P2 permits read from the documents (stageable rule)
    $card('307010005', 'C', ['rule_id' => 'L1', 'suggest_only' => true]), // derived rule: suggestion only
    $card('304010102', 'B'),
    $card('301010107', 'A'),
    $card('305020405', 'B', ['quantity' => 0.0]),
]), 'item_code');
$check($stage === ['309010515', '304010102', '301010107'],
    'R-1 stageable: tier C (S-04) never staged, P2 (rule_id, not suggest_only) still staged, tiers A / B staged, blank never (' . json_encode($stage) . ')');

// ---------------------------------------------------------------------------------------------------------------------
// R-2 PackageMaterialList: the vector «Material List» page (cells ACTUAL · PLANNED · UNIT · GROUP · CODE · S/N, the order
//     scripts/extract_pdf.py prints), a broken S/N = unreadable page, a code twice with other figures = conflict
// ---------------------------------------------------------------------------------------------------------------------
$listPage = static function (array $rows, int $page = 1, bool $breakSn = false): string {
    $t = "--- PAGE {$page} ---\n(Material List)\nقائمة المواد\nActual Quantity\nPlanned Quantity\n";
    $sn = 1;
    foreach ($rows as [$code, $actual, $planned, $unit]) {
        $t .= "{$actual}\n{$planned}\n{$unit}\n1010301001\n{$code}\n" . ($breakSn && $sn === 2 ? 7 : $sn) . "\n";
        $sn++;
    }
    return $t;
};
$p = PackageMaterialList::parse($listPage([['8111007', '90', '95', 'M'], ['08113005', '30', '24', 'M'], ['8121150', '7', '0', 'EA'], ['8520101', '0', '1', 'EA']]));
$byCode = array_column($p['rows'], null, 'norm');
$check(count($p['rows']) === 4 && $p['pages'] === [1] && $p['unreadable'] === []
    && (float)$byCode['8111007']['actual'] === 90.0 && (float)$byCode['8111007']['planned'] === 95.0
    && (float)$byCode['8113005']['actual'] === 30.0 && (float)$byCode['8121150']['planned'] === 0.0 && (float)$byCode['8520101']['actual'] === 0.0,
    'R-2a parse: 4 rows, the leading 0 of a code dropped, actual / planned read per column');
$p2 = PackageMaterialList::parse($listPage([['8111007', '90', '95', 'M'], ['8113005', '30', '24', 'M'], ['8121150', '7', '0', 'EA']], 2, true));
$check($p2['rows'] === [] && $p2['unreadable'] === [2], 'R-2b parse: a page whose S/N does not run 1, 2, 3 is unreadable, nothing taken from it');
$p3 = PackageMaterialList::parse("--- PAGE 1 ---\nبيان الأعمال المنفذة\n90\n95\nM\n1010301001\n8111007\n1\n");
$check($p3['rows'] === [] && $p3['pages'] === [], 'R-2c parse: a page without the «Material List / Actual Quantity / Planned Quantity» headers is not the list');
$lc = PackageMaterialList::fromOcrResults([
    ['id' => 1, 'document_id' => 11, 'extracted_text' => $listPage([['8111007', '90', '95', 'M'], ['8113005', '30', '24', 'M']])],
    ['id' => 2, 'document_id' => 12, 'extracted_text' => $listPage([['8111007', '80', '95', 'M']])],
    ['id' => 3, 'document_id' => 13, 'extracted_text' => 'scanned page, no text'],
]);
$check($lc['found'] && isset($lc['conflicts']['8111007']) && !isset($lc['rows']['8111007']) && (float)$lc['rows']['8113005']['actual'] === 30.0,
    'R-2d fromOcrResults: the same code on two documents with other figures = conflict (not billed), the rest taken');
$none = PackageMaterialList::fromOcrResults([['id' => 3, 'document_id' => 13, 'extracted_text' => 'scanned page, no text']]);
$check(!$none['found'] && $none['rows'] === [], 'R-2e fromOcrResults: no readable list = found false');
// R-2f the cell-grid block of a scanned list (scripts/extract_pdf.py matlist_grid_rows): only its MLGRID lines are read
//      (the scanner's garbled layer above them is not), every row = Balance = Planned − Actual + S/N run; since batch 31
//      a bad row is rejected alone («أدخله», nothing filled), not the page — docs/design_A2_C_D_exit_test_2026-12-11.md §A2
//      (coordinator 2026-12-11)
$grid = static function (array $lines, int $page = 1): string {
    return "--- PAGE {$page} ---\nMaterial List garbled 8111007 999\n" . PackageMaterialList::GRID_HEADER . "\n"
        . implode("\n", array_map(static fn(array $c): string => 'MLGRID|' . implode('|', $c), $lines)) . "\n";
};
$g1 = PackageMaterialList::parse($grid([['1', '8111007', '1010301001', 'M', '95', '90', '5'], ['2', '08113005', '1010301002', 'M', '24', '30', '-6'],
    ['3', '8121150', '1010301003', 'EA', '', '7', '-7'], ['4', '8020201', '1050401003', 'EA', '1', '', '1']]));
$g1c = array_column($g1['rows'], null, 'norm');
$check(count($g1['rows']) === 4 && $g1['pages'] === [1] && $g1['unreadable'] === [] && !isset($g1c['999'])
    && (float)$g1c['8111007']['actual'] === 90.0 && (float)$g1c['8111007']['planned'] === 95.0 && (float)$g1c['8113005']['actual'] === 30.0
    && (float)$g1c['8121150']['planned'] === 0.0 && (float)$g1c['8020201']['actual'] === 0.0 && $g1c['8113005']['code'] === '08113005',
    'R-2f grid: 4 rows from the MLGRID lines only, signed balance checked, a blank cell = 0 (' . json_encode($g1['rows']) . ')');
$g2 = PackageMaterialList::parse($grid([['1', '8111007', '1010301001', 'M', '95', '90', '5'], ['2', '8113005', '1010301002', 'M', '24', '30', '6']]));
// R-2g/h/i/m/p/q: acceptance per row, not per page — docs/design_A2_C_D_exit_test_2026-12-11.md §A2 (coordinator 2026-12-11)
$g2u = array_column($g2['unread'], null, 'norm');
$check(array_column($g2['rows'], 'norm') === ['8111007'] && $g2['unreadable'] === [] && isset($g2u['8113005']) && $g2u['8113005']['why'] === 'check'
    && !isset($g2u['8113005']['actual']),
    'R-2g grid: a row whose Balance ≠ Planned − Actual (24 − 30 ≠ +6) is rejected alone («أدخله», no figure); the other row is taken');
$g3 = PackageMaterialList::parse($grid([['1', '8111007', '1010301001', 'M', '95', '?', '5'], ['2', '8113005', '1010301002', 'M', '24', '30', '-6']]));
// docs/design_A2_C_D_exit_test_2026-12-11.md §A2 (coordinator 2026-12-11): an unread «المنفذ» marks that material only, never guessed / 0 / filled from elsewhere
$g3u = array_column($g3['unread'], null, 'norm');
$check(array_column($g3['rows'], 'norm') === ['8113005'] && $g3['unreadable'] === [] && isset($g3u['8111007']) && $g3u['8111007']['why'] === 'actual'
    && !isset($g3u['8111007']['actual']),
    'R-2h grid: a «المنفذ» cell not read («?») = that material «أدخله» (no figure); the other row of the page is taken');
$g4 = PackageMaterialList::parse($grid([['1', '8111007', '1010301001', 'M', '95', '90', '5'], ['3', '8113005', '1010301002', 'M', '24', '30', '-6']]));
// docs/design_A2_C_D_exit_test_2026-12-11.md §A2 (coordinator 2026-12-11): the S/N read must rise with no duplicate; a skipped S/N = a row maybe lost → the page is partial
$check(array_column($g4['rows'], 'sn') === [1, 3] && $g4['unreadable'] === [] && $g4['unread'] === [] && $g4['partial'] === [1],
    'R-2i grid: S/N 1, 3 = both rows taken (rising), the page partial (S/N 2 not read: a material not on the list is «أدخله», not «missing»)');
$g5 = PackageMaterialList::fromOcrResults([['id' => 4, 'document_id' => 14, 'extracted_text' => $grid([['1', '8111007', '1010301001', 'M', '95', '90', '5']], 3)]]);
$check($g5['found'] && (float)$g5['rows']['8111007']['actual'] === 90.0, 'R-2j grid: fromOcrResults takes a scanned list read cell by cell');
// R-2k … R-2p (review of the grid reader: H2 / H3 / M1 / M3 / M6)
$g6 = PackageMaterialList::parse($grid([['1', '8111007', '1010301001', 'M', '95', '90', '5'], ['2', '8113005', '1010301002', 'M', '24', '30', '-6']], 1)
    . $grid([['3', '8121150', '1010301003', 'EA', '', '7', '-7']], 2));
$check(count($g6['rows']) === 3 && $g6['pages'] === [1, 2] && $g6['unreadable'] === [], 'R-2k grid: a continuation page (S/N 3) right after a page ending at 2 is taken');
$g7 = PackageMaterialList::parse($grid([['2', '8113005', '1010301002', 'M', '24', '30', '-6'], ['3', '8121150', '1010301003', 'EA', '', '7', '-7']]));
$check($g7['rows'] === [] && $g7['unreadable'] === [1], 'R-2l grid: a page starting at S/N 2 with no page before it ending at 1 = unreadable (a first row lost)');
$g8 = PackageMaterialList::parse($grid([['1', '8111007', '1010301001', 'M', '95', '90', '5']], 1) . $grid([['2', '8113005', '1010301002', 'M', '24', '?', '-6']], 2));
// docs/design_A2_C_D_exit_test_2026-12-11.md §A2 (coordinator 2026-12-11): a cell not read on one page no longer drops the list — that material only is «أدخله»
$g8u = array_column($g8['unread'], null, 'norm');
$check(array_column($g8['rows'], 'norm') === ['8111007'] && $g8['pages'] === [1, 2] && $g8['unreadable'] === []
    && isset($g8u['8113005']) && $g8u['8113005']['page'] === 2 && $g8u['8113005']['why'] === 'actual',
    'R-2m grid: an unread «المنفذ» on page 2 of a scanned list = that material «أدخله» (page 2); page 1 and the list are still used');
$g9 = PackageMaterialList::parse($listPage([['8111007', '90', '95', 'M']]) . PackageMaterialList::GRID_HEADER . "\nMLGRID|1|8111007|1010101007|M|95|?|5\n");
$check(count($g9['rows']) === 1 && $g9['unreadable'] === [] && (float)$g9['rows'][0]['actual'] === 90.0, 'R-2n grid: a page whose own vector cells read keeps them, its grid block is not used');
$g10 = PackageMaterialList::parse("--- PAGE 1 ---\n" . PackageMaterialList::GRID_HEADER . "\n");
$check($g10['rows'] === [] && $g10['unreadable'] === [1], 'R-2o grid: a grid block with no row = unreadable');
$g11 = PackageMaterialList::parse($grid([['1', '8111007', '1010301001', 'M', '95', '90', '-']]));
$g12 = PackageMaterialList::parse($grid([['1', '8111007', '1010301001', 'M', '95.5', '90.5', '5']]));
// docs/design_A2_C_D_exit_test_2026-12-11.md §A2 (coordinator 2026-12-11): the row fails its own check → rejected («أدخله»), never a figure
$check($g11['rows'] === [] && $g11['unreadable'] === [] && array_column($g11['unread'], 'why') === ['check']
    && $g12['rows'] === [] && $g12['unreadable'] === [] && array_column($g12['unread'], 'why') === ['check'],
    'R-2p grid: a Balance «-» alone, or a figure with «.», = that row rejected («أدخله», no figure taken)');
$g13 = PackageMaterialList::parse($grid([['1', '8111007', '1010301001', 'M', '95', '90', '5'], ['2', '6372001', '1019907001', 'EA', '0', '1', '-1']]));
// docs/design_A2_C_D_exit_test_2026-12-11.md §A2 (coordinator 2026-12-11): a row is accepted only when its code and group were read; a code not in the catalog is not taken, the page partial
$check(array_column($g13['rows'], 'norm') === ['8111007'] && $g13['unreadable'] === [] && $g13['unread'] === [] && $g13['partial'] === [1],
    'R-2q grid: a code not in the materials catalog (8372001 read 6372001) is not taken (no row, no «أدخله» under a wrong code), the page partial; 8111007 taken');
$g14 = PackageMaterialList::parse($grid([['1', '8111007', '1010301001', 'M', '95', '90', '5']], 1) . "--- PAGE 2 ---\nother page\n"
    . $grid([['2', '8113005', '1010301002', 'M', '24', '30', '-6']], 3));
$check($g14['rows'] === [] && $g14['pages'] === [] && $g14['unreadable'] === [1, 3],
    'R-2r grid: a page starting at S/N 2 two pages after the one ending at 1 is not its continuation: unreadable, so no page of that list is used');

// ---------------------------------------------------------------------------------------------------------------------
// R-3 asbuiltQuantity (ADR-154 / ADR-020): 304 / 305 from the actual × multiplier, no allowance; not on the list = not
//     billed; unplanned cable = 304 not billed, its kit billed; no list = the old quantity + status no_list
// ---------------------------------------------------------------------------------------------------------------------
$lst = PackageMaterialList::fromOcrResults([['id' => 1, 'document_id' => 21, 'extracted_text' => $listPage([
    ['8111007', '90', '95', 'M'], ['8113005', '30', '24', 'M'], ['8121150', '7', '0', 'EA'], ['8111006', '25', '0', 'M'], ['8121037', '6', '6', 'EA']])]]);
$q = static fn(string $item, string $mat, float $fb, ?float $pl = null, float $mult = 1.0, ?array $l = null): array
    => SmartSuggestionEngine::asbuiltQuantity($item, $mat, $fb, $mult, $pl, $l ?? $lst);
$a1 = $q('304010102', '8111007', 95.0);
$a2 = $q('304010203', '8113005', 24.0);
$a3 = $q('305020102', '8121150', 0.0);
$a4 = $q('304010101', '8111006', 25.0);
$a5 = $q('304010202', '8114004', 1500.0);
$a6 = $q('305020405', '8121037', 6.0, 6.0, 3.0);
$a7 = $q('309020101', '8520101', 1.0);
$check($a1['qty'] === 90.0 && $a1['status'] === 'asbuilt' && str_contains($a1['note'], 'المنفذ 90') && $a2['qty'] === 30.0 && $a6['qty'] === 18.0,
    'R-3a 304 / 305 = the package actual × multiplier (90 not the planned 95, 30 not the issued 24, 6 × 3 = 18), with its provenance');
$check($a3['qty'] === 7.0 && $a3['status'] === 'asbuilt', 'R-3b ADR-020: an unplanned joint (8121150 planned 0, actual 7) IS billed: 305020102 = 7');
$check($a4['qty'] === null && $a4['status'] === 'unplanned', 'R-3c ADR-020: an unplanned cable (planned 0, actual 25) is not billed in 304');
$check($a5['qty'] === null && $a5['status'] === 'missing', 'R-3d a list on the order without the material: its 304 is not billed (V-48), no guessing from the issue');
$check($a7['qty'] === 1.0 && $a7['status'] === 'other', 'R-3e a non 304 / 305 item keeps its quantity');
$nl = ['found' => false, 'rows' => [], 'conflicts' => []];
$b1 = $q('304010102', '8111007', 95.0, 95.0, 1.0, $nl);
$b2 = $q('304010101', '8111006', 25.0, 0.0, 1.0, $nl);
$check($b1['qty'] === 95.0 && $b1['status'] === 'no_list' && $b2['status'] === 'unplanned',
    'R-3f no list: the old quantity (net) stays with status no_list (V-48 warning); a stored planned 0 is still ADR-020');

// ---------------------------------------------------------------------------------------------------------------------
// R-4 asbuiltIssues / V-42: the missing (V-48), the unplanned (V-49), and V-42 does not ask a laying item for them
// ---------------------------------------------------------------------------------------------------------------------
$mats = [
    ['material_code' => '8111007', 'description' => 'CABLE,PWR,600V/1KV,4CX300MM2,AL', 'planned_qty' => 95, 'disbursed_qty' => 95, 'returned_qty' => 0, 'net_qty' => 95],
    ['material_code' => '8111006', 'description' => 'CABLE,PWR,600V/1KV,4CX185MM2,AL', 'planned_qty' => 0, 'disbursed_qty' => 25, 'returned_qty' => 0, 'net_qty' => 25],
    ['material_code' => '8114004', 'description' => 'CABLE,PWR,15KV,3CX500MM2,CU', 'planned_qty' => 1500, 'disbursed_qty' => 1500, 'returned_qty' => 0, 'net_qty' => 1500],
];
$iss = SmartSuggestionEngine::asbuiltIssues($mats, $lst, '444', null, 2021);
$check($iss['found'] && count($iss['missing']) === 1 && str_starts_with($iss['missing'][0], '8114004') && count($iss['unplanned']) === 1
    && str_starts_with($iss['unplanned'][0], '8111006') && in_array('8114004', $iss['notBilled'], true) && in_array('8111006', $iss['notBilled'], true)
    && !in_array('8111007', $iss['notBilled'], true),
    'R-4a asbuiltIssues: 8114004 not on the list = missing (V-48), 8111006 planned 0 = unplanned (V-49), both not billed, 8111007 billed');
$issNo = SmartSuggestionEngine::asbuiltIssues($mats, $nl, '444', null, 2021);
$check(!$issNo['found'] && count($issNo['missing']) >= 2 && !in_array('8111007', $issNo['notBilled'], true),
    'R-4b no list: every billed 304 / 305 material is reported «as-built source missing» (V-48) and stays billed');
$asMats = SmartSuggestionEngine::withAsbuilt($mats, $lst);
$asBy = array_column($asMats, null, 'material_code');
$check((float)$asBy['8111007']['net_qty'] === 90.0 && isset($asBy['8113005']) && !empty($asBy['8113005']['from_package_list']) && (float)$asBy['8113005']['net_qty'] === 30.0,
    'R-4c withAsbuilt: a listed material counts its actual (90), a list-only material is added (8113005 = 30)');
$v42 = array_column(RulesEngine::missingExecutionItems($mats, [], [], 2021, '444', $iss['notBilled']), 'key');
$v42All = array_column(RulesEngine::missingExecutionItems($mats, [], [], 2021, '444'), 'key');
$check(array_diff($v42, $v42All) === [] && count($v42) < count($v42All),
    'R-4d V-42 asks no laying item for the not-billed cables (' . json_encode($v42) . ' vs ' . json_encode($v42All) . ')');

// ---------------------------------------------------------------------------------------------------------------------
// R-5 buildSuggestions end to end (read only — a synthetic order, no DB row): with the package material list the 304 /
//     305 cards take the actual, an RMU the list says was not executed (actual 0) brings no RMU bundle, a unit
//     substation brings its concrete base; without a list everything stays as before. GIS survey: suggestion only on a
//     2021 order (golden exam: 0 of 23 approved 2021 certificates bill it), staged as before on 2026.
// ---------------------------------------------------------------------------------------------------------------------
$catRepo = new CatalogRepository($pdo);
$boqRepo5 = new BoqRepository($pdo);
$engine5 = new SmartSuggestionEngine($pdo, $catRepo, $boqRepo5, new AuditLogger($pdo));
$order21 = ['id' => 0, 'wo_number' => 'RULESTEST', 'wo_type' => '804', 'contract_no' => '4400014765', 'status' => 'draft'];
$order26 = ['contract_no' => '4400023690'] + $order21;
$mat5 = static fn(string $code, string $desc, float $qty): array => ['material_code' => $code, 'description' => $desc, 'unit' => 'EA',
    'planned_qty' => $qty, 'disbursed_qty' => $qty, 'returned_qty' => 0.0, 'net_qty' => $qty, 'notes' => ''];
$mats5 = [
    $mat5('8111007', 'CABLE,PWR,600V/1KV,4CX300MM2,AL', 95.0),
    $mat5('8113005', 'CABLE,PWR,15KV,1CX300MM2,CU', 24.0),
    $mat5('8520101', 'RMU,3WAY,SF6,13.8KV,NON EXT', 1.0),
    $mat5('8569114', 'TFMR,U/S,1MVA,13.8KV/400-230V', 1.0),
];
$ocr5 = [['id' => 1, 'document_id' => 31, 'extracted_text' => $listPage([
    ['8111007', '90', '95', 'M'], ['8113005', '30', '24', 'M'], ['8520101', '0', '1', 'EA'], ['8569114', '1', '1', 'EA']])]];
$cards = static function (array $list): array {
    $out = [];
    foreach ($list as $c) {
        $out[(string)$c['item_code']] = $c;
    }
    return $out;
};
$withList = $cards($engine5->buildSuggestions($order21, [], $mats5, [], [], $ocr5));
$noList = $cards($engine5->buildSuggestions($order21, [], $mats5, [], [], []));
$on26 = $cards($engine5->buildSuggestions($order26, [], $mats5, [], [], $ocr5));
$qty = static fn(array $cs, string $code): ?float => isset($cs[$code]) ? (float)$cs[$code]['quantity'] : null;
$staged = static fn(array $cs, string $code): bool => in_array($code, array_column(BoqPreparationService::stageable(array_values($cs)), 'item_code'), true);
$check($qty($withList, '304010102') === 90.0 && $qty($withList, '304010203') === 30.0 && $staged($withList, '304010102') && $staged($withList, '304010203')
    && str_contains((string)$withList['304010102']['reason'], 'قائمة مواد الحزمة'),
    'R-5a with the list: 304010102 = 90 (actual, not the planned / issued 95), 304010203 = 30 (not 24), staged, the reason names the list');
$check(!$staged($withList, '309020101') && !$staged($withList, '308020101'),
    'R-5b with the list: the RMU the list says was not executed (actual 0) brings no RMU installation / base');
$check($qty($noList, '304010102') === 95.0 && $staged($noList, '309020101'),
    'R-5c no list: the cable stays at the net (95) and the RMU bundle stays — the fallback is unchanged');
$check($qty($withList, '309020203') === 1.0 && $qty($withList, '308020105') === 1.0 && $staged($withList, '308020105')
    && $qty($on26, '307020105') === 1.0 && !isset($on26['308020105']),
    'R-5d a unit substation ≤1000 kVA brings its concrete base: 2021 308020105, 2026 307020105 (with 309020203 / 308020203)');
$check(isset($withList['102000002']) && !empty($withList['102000002']['suggest_only']) && !$staged($withList, '102000002')
    && isset($on26['102000002']) && empty($on26['102000002']['suggest_only']),
    'R-5e GIS survey 102000002: a suggestion only on 2021, unchanged (staged) on 2026');

// ---------------------------------------------------------------------------------------------------------------------
// R-6 fibreglass pillar known by its code (8312001, its SEC description does not say GRP): the base is a suggestion only
// ---------------------------------------------------------------------------------------------------------------------
$check(SmartSuggestionEngine::isFiberPillar('PILLAR,DIST,LV,400A,800X310X830MM', '8312001') && SmartSuggestionEngine::isFiberPillar('PILLAR,DIST,LV,400A,800X310X830MM', '908312001')
    && !SmartSuggestionEngine::isFiberPillar('PILLAR,STL,400A,5-WAY,W/O BASE,BEIGE', '8312027') && SmartSuggestionEngine::isFiberPillar('PILLAR,DIST,LV,GLASS REINF,400A'),
    'R-6a isFiberPillar: 8312001 by code, 8312027 steel, GLASS by description');
$grp = $cards($engine5->buildSuggestions(['wo_type' => '802'] + $order21, [], [$mat5('8312001', 'PILLAR,DIST,LV,400A,800X310X830MM', 1.0)], [], [], []));
$stl = $cards($engine5->buildSuggestions(['wo_type' => '802'] + $order21, [], [$mat5('8312027', 'PILLAR,STL,400A,5-WAY,W/O BASE,BEIGE', 1.0)], [], [], []));
$check(isset($grp['308010102']) && !$staged($grp, '308010102') && !isset($grp['308010101']) && $staged($stl, '308010101'),
    'R-6b GRP pillar base 308010102 = suggestion only (approved 252087748 bills none); a steel pillar base 308010101 still staged');

// ---------------------------------------------------------------------------------------------------------------------
// R-7 rules V-48 / V-49 registered (migration 055) with the canonical text
// ---------------------------------------------------------------------------------------------------------------------
$reg = $pdo->query("SELECT rule_id, severity, formula FROM rules WHERE rule_id IN ('V-48', 'V-49') ORDER BY rule_id")->fetchAll(PDO::FETCH_ASSOC);
$check(count($reg) === 2 && $reg[0]['severity'] === 'warning' && $reg[0]['formula'] === RuleRegistry::canonicalDefinition('V-48')['formula']
    && $reg[1]['formula'] === RuleRegistry::canonicalDefinition('V-49')['formula'],
    'R-7 rules V-48 / V-49 in the registry (warning), formula = RuleRegistry::canonicalDefinition');

// ---------------------------------------------------------------------------------------------------------------------
// R-8 task 2: the cabinet / RMU / station / earthing questions on 802 / 804 (approved 802: steel cabinet 8312027 =
//     309010101 + 308010101 + 310010001; GRP cabinet 8312001 = 309010102 + 310010001, no base), migration 056
// ---------------------------------------------------------------------------------------------------------------------
$sq = new SiteQuestionService($pdo, $catRepo, $boqRepo5, new AuditLogger($pdo));
$qs = static function (array $order, array $materials) use ($sq): array {
    $out = [];
    foreach ($sq->listForOrder($order, [], $materials, [], [], [], []) as $x) {
        $out[(string)$x['q_id']] = $x;
    }
    return $out;
};
$o802 = ['id' => 0, 'wo_number' => 'RULESTEST802', 'wo_type' => '802', 'contract_no' => '4400014765'];
$steel = $qs($o802, [$mat5('8312027', 'PILLAR,STL,400A,5-WAY,W/O BASE,BEIGE', 1.0)]);
$check(isset($steel['Q-08'], $steel['Q-08B'], $steel['Q-09'], $steel['Q-10'], $steel['Q-10B'], $steel['Q-12'], $steel['Q-12B']) && !isset($steel['Q-11'])
    && $steel['Q-08']['item_code'] === '308010101' && (float)$steel['Q-08']['suggested_qty'] === 1.0 && $steel['Q-08']['suggested_tier'] === 'B'
    && $steel['Q-12B']['item_code'] === '310010001' && (float)$steel['Q-12B']['suggested_qty'] === 1.0 && $steel['Q-12B']['blocking'],
    'R-8a 802 steel cabinet 8312027: Q-08 base 308010101 = 1 (B), Q-12B earthing 310010001 = 1 and blocking; Q-08 … Q-12B shown, Q-11 not');
$grpQ = $qs($o802, [$mat5('8312001', 'PILLAR,DIST,LV,400A,800X310X830MM', 1.0)]);
$check($grpQ['Q-08']['suggested_qty'] === null && (float)$grpQ['Q-08B']['suggested_qty'] === 1.0 && $grpQ['Q-08B']['suggested_tier'] === 'C'
    && $grpQ['Q-08B']['blocking'] && (float)$grpQ['Q-12B']['suggested_qty'] === 1.0,
    'R-8b 802 GRP cabinet 8312001: no steel base, Q-08B base = 1 tier C (answered, never bulk-accepted), earthing Q-12B = 1');
$o804 = ['wo_type' => '804', 'wo_number' => 'RULESTEST804'] + $o802;
$st804 = $qs($o804, [$mat5('8569114', 'TFMR,U/S,1MVA,13.8KV/400-230V', 1.0)]);
$check($st804['Q-10']['item_code'] === '309020203' && (float)$st804['Q-10']['suggested_qty'] === 1.0 && (float)$st804['Q-12']['suggested_qty'] === 1.0
    && $st804['Q-12']['item_code'] === '310020001',
    'R-8c 804 unit substation: Q-10 309020203 = 1, Q-12 ground earthing 310020001 = 1');
$o801 = ['wo_type' => '801', 'wo_number' => 'RULESTEST801'] + $o802;
$m801 = $qs($o801, [$mat5('8312027', 'PILLAR,STL,400A,5-WAY,W/O BASE,BEIGE', 1.0)]);
$check(!isset($m801['Q-08']) && !isset($m801['Q-12B']), 'R-8d other types unchanged: 801 (meters) shows no cabinet questions');
$wt = $pdo->query("SELECT q_id, wo_types FROM site_questions WHERE q_id IN ('Q-08', 'Q-08B', 'Q-09', 'Q-10', 'Q-10B', 'Q-12', 'Q-12B')")->fetchAll(PDO::FETCH_KEY_PAIR);
$check(count($wt) === 7 && count(array_unique($wt)) === 1 && reset($wt) === '430,441,450,460,802,804',
    'R-8e migration 056: site_questions.wo_types of the 7 questions = 430,441,450,460,802,804');

$bare = $qs($o802, [$mat5('8111006', 'CABLE,PWR,600V/1KV,4CX185MM2,AL', 40.0)]);
$blk = array_filter(['Q-08', 'Q-08B', 'Q-09', 'Q-10', 'Q-10B', 'Q-12', 'Q-12B'], static fn(string $k): bool => isset($bare[$k]) && $bare[$k]['blocking']);
$o430 = ['wo_type' => '430', 'wo_number' => 'RULESTEST430'] + $o802;
$b430 = $qs($o430, [$mat5('8111006', 'CABLE,PWR,600V/1KV,4CX185MM2,AL', 40.0)]);
$check(isset($bare['Q-08']) && $blk === [] && $b430['Q-08']['blocking'] && $b430['Q-12']['blocking'],
    'R-8f 802 without equipment: the 7 questions shown but none blocks approval (evidence-gated on 802 / 804); 430 keeps them blocking');

echo $fails === 0 ? "ALL PASS (rules)\n" : "FAILED: {$fails}\n";
exit($fails === 0 ? 0 : 1);
