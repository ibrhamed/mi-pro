<?php
declare(strict_types=1);

/**
 * ROADMAP 3.0B suite (2026-12-09) — standalone: php tests/team/material_links_30b.php with MIPRO_DB_NAME = a clone of
 * mipro_golden («mipro_test_*» or «mipro_wt_*»). Refuses any other DB. Writes only through migration 043 (idempotent).
 *
 *  L1. the formula evidence (database/data/043_owner_formula_links.csv, scripts/extract_owner_formula_links.py): every
 *      (material, year) has ONE item in every workbook, and the set equals the analysis of 2f024e1
 *      (docs/audits/owner_material_links.csv «owner_calc_row»): 39 materials × 2021 / 2026;
 *  L2. migration 043: applied, then a re-run changes nothing; every formula link carries its cell-level source; no status,
 *      item or multiplier moved; no row added beyond the file; 0 item conflict with MATERIAL_TO_BOQ_MAP;
 *  L3. reverse link item → material, three levels (RN-011): ready / click / question, the source on every line;
 *  L4. ROADMAP ب2: a fallback termination is not proposed over its single-core MV end family on the order.
 * Prints PASS / FAIL per check; exit 1 on the first failure.
 */

$root = dirname(__DIR__, 2);
$phpBin = PHP_BINARY;
$dbName = (string)getenv('MIPRO_DB_NAME');
if (preg_match('/^mipro_(test|wt)_[A-Za-z0-9_]+$/', $dbName) !== 1) {
    fwrite(STDERR, "ABORT: tests/team/material_links_30b.php runs only on a «mipro_test_*» / «mipro_wt_*» clone (MIPRO_DB_NAME), not '" . ($dbName !== '' ? $dbName : '?') . "'.\n");
    exit(2);
}

require_once $root . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\MaterialLinkRepository;
use MiPro\SmartSuggestionEngine;

$config = require $root . '/config/config.php';
if ((string)$config['db']['name'] !== $dbName) {
    fwrite(STDERR, "ABORT: config resolved DB '{$config['db']['name']}' ≠ MIPRO_DB_NAME '{$dbName}'.\n");
    exit(2);
}
$pdo = Database::connect($config['db']);
ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mipro_team_links30b_' . getmypid() . '.log');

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

foreach (['src/SmartSuggestionEngine.php', 'src/MaterialLinkRepository.php', 'database/migrations/043_owner_formula_links.php',
    'templates/orders/tabs/materials.php', 'public/index.php'] as $f) {
    $o = [];
    $c = 0;
    exec(escapeshellarg($phpBin) . ' -l ' . escapeshellarg($root . '/' . $f) . ' 2>&1', $o, $c);
    check($c === 0, "L0 lint {$f}: " . implode(' ', $o));
}

// ---- L1. the formula evidence
$readCsv = static function (string $path): array {
    $fh = fopen($path, 'r');
    $head = fgetcsv($fh, null, ',', '"', '');
    $head[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$head[0]);
    $rows = [];
    while (($c = fgetcsv($fh, null, ',', '"', '')) !== false) {
        if ($c !== [null] && count($c) === count($head)) {
            $rows[] = array_combine($head, $c);
        }
    }
    fclose($fh);
    return $rows;
};
$ev = $readCsv($root . '/database/data/043_owner_formula_links.csv');
$pairs = [];
foreach ($ev as $r) {
    if ($r['kind'] === 'item_chain') {
        $pairs[$r['material_code'] . '|' . $r['price_year']][$r['item_code']] = true;
        $files[$r['owner_file']] = true;
    }
}
$multi = array_filter($pairs, static fn(array $i): bool => count($i) !== 1);
check(count($pairs) === 78 && $multi === [] && count($files ?? []) === 8
    && array_filter($ev, static fn(array $r): bool => strlen($r['owner_sha256']) !== 64 || $r['item_cell'] === '' || $r['calc_cell'] === '') === [],
    'L1 78 (material, year) links from 8 workbooks, one item each, every evidence row with sha256 + item cell + calc cell (' . count($pairs) . ' pairs, multi=' . json_encode($multi) . ')');
$audit = [];
foreach ($readCsv($root . '/docs/audits/owner_material_links.csv') as $r) {
    if (str_starts_with($r['link_basis'], 'owner_calc_row')) {
        $audit[$r['material_code'] . '|' . $r['contract_year'] . '|' . $r['item_code']] = true;
    }
}
$mine = [];
foreach ($pairs as $k => $items) {
    $mine[$k . '|' . array_key_first($items)] = true;
}
ksort($audit);
ksort($mine);
check(array_keys($audit) === array_keys($mine), 'L1 the formula links = the 2f024e1 analysis (owner_calc_row), 78 = 78: ' . json_encode(array_values(array_diff(array_keys($audit), array_keys($mine)) + array_diff(array_keys($mine), array_keys($audit)))));
$direct = array_values(array_filter($ev, static fn(array $r): bool => $r['kind'] === 'direct'));
check(count($direct) === 1 && $direct[0]['material_code'] === '8111006' && $direct[0]['item_cell'] === 'المواد!L10' && $direct[0]['item_code'] === '304010102'
    && isset($pairs['8111006|2026']['304010101']),
    'L1 the one direct formula (تلقائي المواد!L10 → 304010102) is evidence only; the item chain keeps 8111006 → 304010101');

// ---- L2. migration 043
$snap = static fn(): array => $pdo->query('SELECT id, material_code, price_year, relation, item_code, status, qty_multiplier, exclude_wo_types FROM material_item_links ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$before = $snap();
$run = static function (string $flag = '') use ($phpBin, $root): array {
    $o = [];
    $c = 0;
    exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($root . '/database/migrations/043_owner_formula_links.php') . ($flag !== '' ? ' ' . $flag : '') . ' 2>&1', $o, $c);
    return [$c, implode("\n", $o)];
};
[$c1, $o1] = $run();
[$c2, $o2] = $run();
check($c1 === 0 && $c2 === 0 && str_contains($o2, 'changed=0 state=already') && str_contains($o2, 'links=78') && str_contains($o2, 'conflict=0'),
    "L2 043 applied, then a re-run changes nothing:\n{$o1}\n{$o2}");
check($snap() === $before, 'L2 no link row added / no status, item, multiplier or WO-type exclusion moved (source only)');
$marked = (int)$pdo->query("SELECT COUNT(*) FROM material_item_links WHERE source LIKE '%صيغة المالك (043)%' AND status <> 'retired'")->fetchColumn();
$cells = (int)$pdo->query("SELECT COUNT(*) FROM material_item_links WHERE source LIKE '%صيغة المالك (043)%' AND source REGEXP 'sha256 [0-9a-f]{12} بنود الحساب!B[0-9]+ → '")->fetchColumn();
check($marked === 78 && $cells === 78, "L2 the 78 formula links carry file + sha256 + sheet + cell ({$marked} / {$cells})");
check(str_contains($o2, 'map_match=14 map_mi_pro_only=2 map_conflict=0'), 'L2 MATERIAL_TO_BOQ_MAP: 14 match, 2 MI PRO only (8113005, 8121037), 0 item conflict');
check((int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_043'")->fetchColumn() >= 1, 'L2 the audit event keeps the old sources');

// ---- L3. reverse link, three levels
$links = new MaterialLinkRepository($pdo);
$byItem = static fn(array $rows): array => array_column($rows, null, 'boq_code');
$noLinks = $byItem(SmartSuggestionEngine::buildReverseMaterialSuggestions([['item_code' => '304010202', 'quantity' => 500.0], ['item_code' => '305020102', 'quantity' => 4.0],
    ['item_code' => '305020402', 'quantity' => 6.0]], []));
check(($noLinks['304010202']['material_code'] ?? '') === '8114004' && $noLinks['304010202']['level'] === 'click'
    && ($noLinks['305020102']['material_code'] ?? '') === '8121150'
    && ($noLinks['305020402']['level'] ?? '') === 'question' && $noLinks['305020402']['material_code'] === ''
    && $noLinks['305020402']['candidates'] === ['8121144', '8121151', '8121152'],
    'L3 code map only: one material = «بضغطة», three materials of 305020402 = «سؤال» (no guess) ' . json_encode($noLinks, JSON_UNESCAPED_UNICODE));
$boq = [['item_code' => '304010101', 'quantity' => 120.0], ['item_code' => '304010102', 'quantity' => 80.0], ['item_code' => '305020202', 'quantity' => 2.0],
    ['item_code' => '305020405', 'quantity' => 6.0], ['item_code' => '305020102', 'quantity' => 4.0], ['item_code' => '102000002', 'quantity' => 1.0]];
$rev = $byItem(SmartSuggestionEngine::buildReverseMaterialSuggestions($boq, [], $links, 2026, '430'));
check(($rev['304010101']['level'] ?? '') === 'question' && $rev['304010101']['candidates'] === ['8111005', '8111006'],
    'L3 304010101 ← 8111005 (70) or 8111006 (185): «سؤال» ' . json_encode($rev['304010101'] ?? null, JSON_UNESCAPED_UNICODE));
check(($rev['304010102']['level'] ?? '') === 'ready' && $rev['304010102']['material_code'] === '8111007' && $rev['304010102']['expected_qty'] === 80.0
    && str_contains($rev['304010102']['source'], 'صيغة المالك (043)'),
    'L3 304010102 ← 8111007 only, active ×1: «جاهز», quantity = the item\'s, with the formula source ' . json_encode($rev['304010102'] ?? null, JSON_UNESCAPED_UNICODE));
check(($rev['305020202']['level'] ?? '') === 'ready' && $rev['305020202']['material_code'] === '8121180',
    'L3 305020202 ← 8121180 (owner formula, the 36 kV transition joint): «جاهز»');
check(($rev['305020405']['level'] ?? '') === 'click' && $rev['305020405']['material_code'] === '8121037' && str_contains($rev['305020405']['reason'], 'conflict'),
    'L3 305020405 ← 8121037, link «conflict» (#48/#49): «بضغطة», never ready ' . json_encode($rev['305020405'] ?? null, JSON_UNESCAPED_UNICODE));
check(($rev['305020102']['level'] ?? '') === 'question' && count($rev['305020102']['candidates']) >= 2 && !isset($rev['102000002']),
    'L3 305020102 (several owner joint materials) = «سؤال»; an accessory item (102000002 GIS survey) is not reversed');
$revCovered = $byItem(SmartSuggestionEngine::buildReverseMaterialSuggestions($boq, [['material_code' => '08111006', 'net_qty' => 100.0]], $links, 2026, '430'));
check(!isset($revCovered['304010101']), 'L3 a candidate already in the order\'s materials covers the item: no line');
$rev401 = $byItem(SmartSuggestionEngine::buildReverseMaterialSuggestions([['item_code' => '304010101', 'quantity' => 50.0]], [], $links, 2026, '401'));
check(!isset($rev401['304010101']), 'L3 WO type 401: 8111005 / 8111006 excluded (exclude_wo_types) — no line');
foreach ($rev as $line) {
    check(in_array($line['level'], ['ready', 'click', 'question'], true) && $line['reason'] !== '' && $line['source'] !== '' && $line['level_label'] !== '',
        "L3 line {$line['boq_code']} carries level, reason and source");
}

// ---- L4. ROADMAP ب2
$elbow1x50 = 'TERM KIT,RT,15KV,1X50/16MM2,CU';
check(SmartSuggestionEngine::fallbackEndFamilyOnOrder('305020405', $elbow1x50, ['305020407' => 12.0]) === ['305020407' => 12.0]
    && SmartSuggestionEngine::fallbackEndFamilyOnOrder('305020402', $elbow1x50, ['305020407' => 12.0]) === ['305020407' => 12.0]
    && SmartSuggestionEngine::fallbackEndFamilyOnOrder('305020402', 'TERM KIT,PM,RT,15KV,3X500/35MM2,AL,I/D', ['305020401' => 18.0, '305020407' => 12.0]) === []
    && SmartSuggestionEngine::fallbackEndFamilyOnOrder('305020405', $elbow1x50, ['305020401' => 18.0]) === []
    && SmartSuggestionEngine::fallbackEndFamilyOnOrder('305010301', 'TERM KIT,STR,1KV,4X185MM2,AL', ['305020407' => 1.0]) === [],
    'L4 the single-core MV end family (405 / 406 / 407) stops a fallback 1-core termination (whatever item it maps to); 3-core and LV kits are not stopped');
$engine = new SmartSuggestionEngine($pdo, new CatalogRepository($pdo), new BoqRepository($pdo), new AuditLogger($pdo));
$order = ['id' => 0, 'wo_number' => 'L30BTEST', 'wo_type' => '430', 'contract_no' => '4400023690', 'status' => 'draft'];
$mat = static fn(string $code, string $desc, float $qty): array => ['material_code' => $code, 'description' => $desc, 'unit' => 'EA',
    'planned_qty' => $qty, 'disbursed_qty' => $qty, 'returned_qty' => 0.0, 'net_qty' => $qty, 'notes' => ''];
$mats = [$mat('8121037', $elbow1x50, 12.0), $mat('8121043', 'TERM KIT,RT,15KV,1X50/16MM2,CU,ELBOW', 6.0)];
$codesOf = static fn(array $s): array => array_values(array_unique(array_map(static fn(array $c): string => (string)$c['item_code'], $s)));
$with407 = $codesOf($engine->buildSuggestions($order, [['item_code' => '305020407', 'quantity' => 12.0]], $mats, [], [], []));
$without = $codesOf($engine->buildSuggestions($order, [], $mats, [], [], []));
check(!in_array('305020405', $with407, true) && !in_array('305020402', $with407, true),
    'L4 order with 305020407 × 12: neither the 8121037 code-map fallback (305020405) nor the 1×50 elbow description fallback (305020402) is proposed ' . json_encode($with407));
check(in_array('305020405', $without, true) && in_array('305020402', $without, true),
    'L4 control — without the family on the order both fallbacks are still proposed (tier C / B as before) ' . json_encode($without));

echo "ALL {$passes} CHECKS PASSED (tests/team/material_links_30b.php on {$dbName})\n";
