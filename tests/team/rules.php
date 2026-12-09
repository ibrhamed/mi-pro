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

echo $fails === 0 ? "ALL PASS (rules)\n" : "FAILED: {$fails}\n";
exit($fails === 0 ? 0 : 1);
