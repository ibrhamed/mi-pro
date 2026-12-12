<?php
declare(strict_types=1);

/**
 * MI PRO — batch 33 (a): S-04 (historical co-occurrence) follows the order's own cabinet kind (coordinator 2026-12-11,
 * docs/design_b33_2026-12-11.md). On 802 the history names 309010102 (fibreglass installation, 100% of 11); #21772's package
 * material list (document 177, MLGRID row 10) lists 8312027 «PILLAR,STL,400A,5WAY,W/O BASE» — a steel cabinet — so S-04
 * proposes 309010101 (the approved 802 packages, SiteQuestionService Q-08: 8312027 = 309010101 + 308010101 + 310010001;
 * fibreglass only for 8312001 / GRP / GLASS / FIBER — isFiberPillar / FIBER_PILLAR_CODES).
 *  S1 pure: pillarKinds / historicalPillarCode (2021 + 2026 pairs, both kinds / none = unchanged); S1d (review LOW) the one
 *     cabinet test isPillarMaterial = the old inline «PILLAR / كابين» test, used by S-01, S-04 and Q-08
 *  S2 the #21772 exit-test page (its «المنفذ» of 8312027 unread) → 309010101 from the owner's material link (blank), never
 *     309010102, tier C, not staged; S2b the S-04 mechanism itself (no link row): S-04 card 309010101
 *  S3-S6 are about the S-04 mechanism: S-04 is switched on for them (migration 092 leaves it off), rolled back
 *  S3 the same page with the fibreglass 8312001 instead → S-04 card 309010102
 *  S5 (review LOW) a cabinet row whose «المنفذ» is read as 0 names no cabinet → S-04 keeps the historical 309010102
 *  S6 (review LOW) a historical steel base 308010101 on a fibreglass-only order → 308010102 with S-01's caveat (SO_FIBER_BASE,
 *     suggestion only); on a steel order it stays 308010101 without it (a type_stats row added in a rolled-back transaction)
 * Read only (buildSuggestions on the order row of #21772; S6's type_stats row is rolled back). Needs a mipro_test_* copy of mipro_golden.
 * Usage: MIPRO_DB_NAME=mipro_test_b33 php tests/team/b33_s04.php
 */

$root = dirname(__DIR__, 2);
$dbName = (string)getenv('MIPRO_DB_NAME');
if (!str_starts_with($dbName, 'mipro_test_')) {
    fwrite(STDERR, "ABORT: MIPRO_DB_NAME must be a mipro_test_* database, not '" . ($dbName !== '' ? $dbName : '?') . "'.\n");
    exit(2);
}
require_once $root . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqPreparationService;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\PackageMaterialList;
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

// ---- S1 the pure helpers
$steelK = SmartSuggestionEngine::pillarKinds(['8312027' => 'PILLAR,STL,400A,5WAY,W/O BASE,BEIGE', '8111007' => 'CABLE,PWR,600V/1KV,4X300']);
$fiberK = SmartSuggestionEngine::pillarKinds(['908312001' => 'PILLAR,DIST,LV,400A,800X310X830MM']);
$grpK = SmartSuggestionEngine::pillarKinds(['8312003' => 'PILLAR,DIST,LV,GLASS REINF,400A,W/O BASE']);
$bothK = SmartSuggestionEngine::pillarKinds(['8312027' => 'PILLAR,STL,400A', '8312001' => '']);
$noneK = SmartSuggestionEngine::pillarKinds(['8111007' => 'CABLE,PWR,600V/1KV,4X300']);
$h = static fn(string $c, int $y, array $k): string => SmartSuggestionEngine::historicalPillarCode($c, $y, $k);
$check($steelK === ['steel' => ['8312027'], 'fiber' => []] && $fiberK === ['steel' => [], 'fiber' => ['908312001']] && $grpK['fiber'] === ['8312003']
    && $bothK === ['steel' => ['8312027'], 'fiber' => ['8312001']] && $noneK === ['steel' => [], 'fiber' => []],
    'S1a pillarKinds: 8312027 STL = steel; 8312001 (code, no GLASS in its text) and GLASS REINF = fibreglass; a cable is no cabinet (' . json_encode([$steelK, $fiberK, $bothK]) . ')');
$check($h('309010102', 2021, $steelK) === '309010101' && $h('308010102', 2021, $steelK) === '308010101'
    && $h('309010101', 2021, $fiberK) === '309010102' && $h('308010101', 2021, $fiberK) === '308010102'
    && $h('308010102', 2026, $steelK) === '308010101' && $h('307010102', 2026, $steelK) === '307010101'
    && $h('308010101', 2026, $fiberK) === '308010102' && $h('307010101', 2026, $fiberK) === '307010102',
    'S1b historicalPillarCode: the other kind is swapped for its counterpart of the same year (2021 install 309… / base 308…, 2026 install 308… / base 307…)');
$check($h('309010102', 2021, $bothK) === '309010102' && $h('309010102', 2021, $noneK) === '309010102' && $h('309010101', 2021, $steelK) === '309010101'
    && $h('307030001', 2021, $steelK) === '307030001' && $h('308010101', 2021, $fiberK) === '308010102' && $h('309010102', 2030, $steelK) === '309010102',
    'S1c unchanged: both kinds / no cabinet on the order, the same kind already, a non-cabinet item, an unknown year');

$old = static fn(string $d): bool => str_contains($d, 'PILLAR') || str_contains($d, 'كابين');
$same = true;
foreach (['PILLAR,STL,400A,5WAY,W/O BASE,BEIGE', 'BASE,PILLAR DIST LV,GLASS REINF', 'كابينة توزيع', 'CABLE,PWR,600V/1KV,4X300', '', 'RMU,3WAY'] as $d) {
    $same = $same && SmartSuggestionEngine::isPillarMaterial($d) === $old($d);
}
$eng0 = (string)file_get_contents($root . '/src/SmartSuggestionEngine.php');
$sqs0 = (string)file_get_contents($root . '/src/SiteQuestionService.php');
$check($same && SmartSuggestionEngine::isPillarMaterial('', '908312001') && !SmartSuggestionEngine::isPillarMaterial('', '8312027')
    && substr_count($eng0, "str_contains(\$descUpper, 'PILLAR') || str_contains(\$descUpper, 'كابين')") === 1
    && !str_contains($eng0, "str_contains(\$desc, 'PILLAR')") && !str_contains($sqs0, "str_contains(\$desc, 'PILLAR')")
    && str_contains($eng0, '} elseif (self::isPillarMaterial($desc)) {') && str_contains($eng0, 'if (!self::isPillarMaterial($desc, $norm)) {')
    && str_contains($sqs0, 'if (SmartSuggestionEngine::isPillarMaterial($desc)) {'),
    'S1d (review LOW) isPillarMaterial = the old «PILLAR / كابين» test on descriptions (a FIBER_PILLAR_CODES code counts only when passed — S-04); the one definition, used by S-01, S-04 (pillarKinds) and Q-08');

// ---- S2 / S3 buildSuggestions on #21772 with its exit-test material list page (batch 31 Suite B31-A2 fixture, 262003121 p.4)
$order = $pdo->query("SELECT * FROM work_orders WHERE id = 21772 AND wo_number = '262003121'")->fetch();
$typeHist = (float)$pdo->query("SELECT frequency_pct FROM type_stats WHERE wo_type = '802' AND item_code = '309010102'")->fetchColumn();
if (!$order || $typeHist < 70.0) {
    $check(false, 'S2 setup: #21772 262003121 and type_stats 802 309010102 ≥70% are in the copy (' . json_encode([$order !== false, $typeHist]) . ')');
    exit(1);
}
$grid = static function (array $lines): string {
    return "--- PAGE 4 (OCR:winrt-ar+tesseract) ---\nMaterial List garbled\n" . PackageMaterialList::GRID_HEADER . "\n"
        . implode("\n", array_map(static fn(array $c): string => 'MLGRID|' . implode('|', $c), $lines)) . "\n";
};
$page = static fn(string $pillar, string $actual = '?'): array => [['?', '8020201', '1050401003', 'EA', '1', '?', '0'], ['2', '8111006', '1010101006', 'M', '30', '52', '-22'],
    ['3', '8111007', '1010101007', 'M', '182', '186', '-4'], ['4', '8111101', '1040101001', 'M', '10', '5', '5'],
    ['5', '8121010', '1010301003', 'KIT', '2', '2', '0'], ['6', '8122012', '1050301012', 'EA', '0', '3', '-3'],
    ['7', '8202030', '1050301003', 'EA', '2', '2', '0'], ['8', '8202054', '1040202002', 'EA', '2', '2', '0'],
    ['9', '8202098', '1049901001', 'EA', '2', '2', '0'], ['10', $pillar, '1010401001', 'EA', '1', $actual, $actual === '?' ? '0' : (string)(1 - (int)$actual)],
    ['?', '8372001', '1019907001', 'EA', '3', '1', '2']];
$eng = new SmartSuggestionEngine($pdo, new CatalogRepository($pdo), new BoqRepository($pdo), new AuditLogger($pdo));
$s04 = static function (string $pillar, string $actual = '?') use ($eng, $order, $grid, $page): array {
    $ocr = [['id' => 1, 'document_id' => 177, 'extracted_text' => $grid($page($pillar, $actual))]];
    $cards = $eng->buildSuggestions($order, [], [], [], [], $ocr);
    $out = [];
    foreach ($cards as $c) {
        if (in_array((string)$c['item_code'], ['309010101', '309010102', '308010101', '308010102'], true)) {
            $out[(string)$c['item_code']] = ['src' => $c['source_id'], 'tier' => $c['confidence_tier'], 'reason' => $c['reason'], 'so' => !empty($c['suggest_only'])];
        }
    }
    return [$out, array_column(BoqPreparationService::stageable($cards), 'item_code')];
};
$sum0 = (string)$pdo->query('SELECT CONCAT(contractor_total, "/", consultant_total, "/", status) FROM work_orders WHERE id = 21772')->fetchColumn();
// S-04 on for the mechanism checks (a transaction rolled back after S6)
$pdo->beginTransaction();
$pdo->exec("UPDATE rules SET is_active = 1 WHERE rule_id = 'S-04'");
[$lk, $lkStaged] = $s04('8312027');
$check(isset($lk['309010101']) && !isset($lk['309010102']) && $lk['309010101']['src'] === 'S-01' && $lk['309010101']['tier'] === 'C'
    && str_contains($lk['309010101']['reason'], '8312027') && !in_array('309010101', $lkStaged, true),
    'S2 #21772 (8312027 STL, «المنفذ» unread): 309010101 from the material link, never 309010102; tier C, the reason names the material, never staged (' . json_encode($lk, JSON_UNESCAPED_UNICODE) . ')');
$pdo->exec("UPDATE material_item_links SET status = 'retired' WHERE material_code = '8312027' AND relation = 'تركيب'");
[$st, $stStaged] = $s04('8312027');
$check(isset($st['309010101']) && !isset($st['309010102']) && $st['309010101']['src'] === 'S-04' && $st['309010101']['tier'] === 'C'
    && str_contains($st['309010101']['reason'], 'حديد (8312027)') && str_contains($st['309010101']['reason'], '309010101 بدل 309010102')
    && !in_array('309010101', $stStaged, true),
    'S2b without a link row: S-04 proposes 309010101, never 309010102; tier C, the reason names the cabinet, never staged (' . json_encode($st, JSON_UNESCAPED_UNICODE) . ')');
[$fi, $fiStaged] = $s04('8312001');
$check(isset($fi['309010102']) && !isset($fi['309010101']) && $fi['309010102']['src'] === 'S-04' && !in_array('309010102', $fiStaged, true),
    'S3 the same page with the fibreglass 8312001: S-04 keeps 309010102 (' . json_encode($fi, JSON_UNESCAPED_UNICODE) . ')');
[$z] = $s04('8312027', '0');
$check(isset($z['309010102']) && !isset($z['309010101']) && !str_contains($z['309010102']['reason'], 'نوع الكبينة'),
    'S5 (review LOW) 8312027 read with «المنفذ» 0 (planned 1, balance 1): no cabinet on the order → S-04 keeps the historical 309010102 unswapped (' . json_encode($z, JSON_UNESCAPED_UNICODE) . ')');
$pdo->exec("INSERT INTO type_stats (wo_type, item_code, sample_orders, occurrences, frequency_pct, avg_qty) VALUES ('802', '308010101', 11, 999, 100.00, 1.000)");
[$fb] = $s04('8312001');
[$sb] = $s04('8312027');
$pdo->rollBack();
$check(isset($fb['308010102']) && !isset($fb['308010101']) && $fb['308010102']['src'] === 'S-04' && $fb['308010102']['so']
    && str_contains($fb['308010102']['reason'], SmartSuggestionEngine::SO_FIBER_BASE)
    && isset($sb['308010101']) && !isset($sb['308010102']) && !str_contains($sb['308010101']['reason'], SmartSuggestionEngine::SO_FIBER_BASE),
    'S6 (review LOW) the historical steel base 308010101: fibreglass-only order → 308010102 with S-01\'s caveat (suggestion only, R505 / R525); steel order → 308010101 as it is (' . json_encode([$fb, $sb], JSON_UNESCAPED_UNICODE) . ')');
$sum1 = (string)$pdo->query('SELECT CONCAT(contractor_total, "/", consultant_total, "/", status) FROM work_orders WHERE id = 21772')->fetchColumn();
$check($sum0 === $sum1, "S4 nothing written: #21772 {$sum0} = {$sum1}");

echo $fails === 0 ? "ALL B33 S-04 CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
