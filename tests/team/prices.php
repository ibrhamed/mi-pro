<?php
declare(strict_types=1);

/**
 * MI PRO — team «prices & contracts» suite (standalone, 2026-12-09).
 * Bootstraps like tests/EngineeringTestSuite.php; runs ONLY on a mipro_test_* database (MIPRO_DB_NAME) brought to the
 * post-batch-10 state (034, import_olap, 035, 037, 038, 039) plus this team's migrations (061 …). Read-only (T5 changes one rule title and restores it): no row is
 * written (migration runs are --dry-run on an already-applied DB). Prints PASS / FAIL; exits non-zero on the first failure.
 * Usage: MIPRO_DB_NAME=mipro_test_prices php tests/team/prices.php
 */

$root = dirname(__DIR__, 2);
$phpBin = 'C:\\laragon\\bin\\php\\php-8.3.37-Win32-vs16-x64\\php.exe';

$dbEnv = (string)getenv('MIPRO_DB_NAME');
if (preg_match('/^mipro_(test|wt)_[a-z0-9_]+$/', $dbEnv) !== 1) {
    fwrite(STDERR, "ABORT: set MIPRO_DB_NAME to a mipro_test_* / mipro_wt_* database (got '" . ($dbEnv !== '' ? $dbEnv : '?') . "').\n");
    exit(2);
}

require_once $root . '/src/bootstrap.php';

use MiPro\CatalogRepository;
use MiPro\Database;

$config = require $root . '/config/config.php';
if ((string)$config['db']['name'] !== $dbEnv) {
    fwrite(STDERR, "ABORT: config DB '{$config['db']['name']}' is not MIPRO_DB_NAME '{$dbEnv}'.\n");
    exit(2);
}
$pdo = Database::connect($config['db']);

$fails = 0;
function check(bool $cond, string $msg): void
{
    if (!$cond) {
        echo "FAIL: {$msg}\n";
        exit(1);
    }
}
function pass(string $suite, string $msg): void
{
    echo "PASS [{$suite}]: {$msg}\n";
}

$o2026 = ['contract_no' => '4400023690', 'price_year' => 2026];
$o2021 = ['contract_no' => '4400014765', 'price_year' => 2021];
$row = static function (int $id) use ($pdo): array {
    $s = $pdo->prepare('SELECT * FROM contract_items WHERE id = :id');
    $s->execute([':id' => $id]);
    $r = $s->fetch(PDO::FETCH_ASSOC);
    check(is_array($r), "catalog row {$id} exists");
    return $r;
};
$runMigration = static function (string $file, bool $dry) use ($root, $phpBin): array {
    $out = [];
    $code = 0;
    exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($root . '/database/migrations/' . $file) . ($dry ? ' --dry-run' : '') . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
};
$totals = static function (int $id) use ($pdo): array {
    $s = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $s->execute([':id' => $id]);
    $t = $s->fetch(PDO::FETCH_ASSOC);
    return [round((float)$t['contractor_total'], 2), round((float)$t['consultant_total'], 2)];
};

// ---------------------------------------------------------------------------------------------------------------
// T1 — the 2021 items cancelled from the 2026 contract (migration 061)
// ---------------------------------------------------------------------------------------------------------------
$can = CatalogRepository::CANCELLED_2021_CODES;
$reu = CatalogRepository::REUSED_2021_CODES;
check(count($can) === 77 && count(array_unique($can)) === 77, 'T1: 77 distinct cancelled 2021 codes');
check(count($reu) === 5 && array_intersect($can, $reu) === [], 'T1: 5 reused codes, disjoint from the 77');
$json = 'D:\\Deskt\\mq-whsource\\data\\uds_cancelled_items.json';
if (is_file($json)) {
    $j = json_decode((string)file_get_contents($json), true);
    $k = static function (array $a): array {
        $a = array_map('strval', $a);
        sort($a);
        return $a;
    };
    check($k(array_keys($j['cancelled'])) === $k($can) && $k(array_keys($j['reused'])) === $k($reu), 'T1: the constants equal HORUS uds_cancelled_items.json (ADR-125)');
}
pass('T1', 'cancelled / reused 2021 code lists (77 + 5) match the official list');

// pure identity rule
check(CatalogRepository::isCancelledIn2026(['item_code' => '307010001', 'code_2021' => '307010001']), 'T1: lab row 307010001 is cancelled in 2026');
check(CatalogRepository::isCancelledIn2026(['item_code' => '21/301010225', 'code_2021' => '301010225']), 'T1: 2021-only row 21/301010225 is cancelled');
check(CatalogRepository::isCancelledIn2026(['item_code' => '21/201040003', 'code_2021' => '201040003']), 'T1: reused 2021 item 201040003 (its 21/ row) is cancelled');
check(!CatalogRepository::isCancelledIn2026(['item_code' => '201040003', 'code_2021' => '201040004']), 'T1: the 2026 item 201040003 (← 2021 201040004) is NOT cancelled');
check(!CatalogRepository::isCancelledIn2026(['item_code' => '707000001', 'code_2021' => '708000001']), 'T1: the 2026 item 707000001 (← 2021 708000001) is NOT cancelled');
check(CatalogRepository::isCancelledIn2026(['item_code' => '307010005', 'code_2026' => '307010005', 'code_2021' => '307010005']), 'T1: a partial row (code_2026 alias) is recognised');
check(!CatalogRepository::isCancelledIn2026(['item_code' => '307010005', 'code_2026' => '310000001', 'code_2021' => '307010005']), 'T1: code_2026 wins over the BOQ line code');
check(CatalogRepository::isCancelledIn2026(['item_code' => 'X', 'code_2021' => 'Y', 'cancelled_in_2026' => 1]), 'T1: the stored mark counts');
pass('T1', 'isCancelledIn2026: 2021 identity, reused numbers stay valid 2026 items, stored mark');

// the catalog mark
$hasCol = is_array($pdo->query("SHOW COLUMNS FROM contract_items LIKE 'cancelled_in_2026'")->fetch());
check($hasCol, 'T1: contract_items.cancelled_in_2026 exists (migration 061 applied)');
$marked = array_map('intval', $pdo->query('SELECT id FROM contract_items WHERE cancelled_in_2026 = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
check($marked === range(1856, 1922), 'T1: exactly rows 1856-1922 are marked (17 lab + 50 2021-only), got ' . count($marked));
check((int)$pdo->query("SELECT COUNT(*) FROM contract_items WHERE cancelled_in_2026 = 1 AND (cancelled_2026_ref IS NULL OR cancelled_2026_ref NOT LIKE '«المقارنة» العمود A: % مش موجود %· تأكيد: %')")->fetchColumn() === 0,
    'T1: every marked row cites its official source («المقارنة» column A + the confirmation)');
check((int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.catalog_cancelled_2026_set'")->fetchColumn() === 67
    && (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_061'")->fetchColumn() === 1, 'T1: 67 cell audit events + 1 migration event');
foreach ($pdo->query('SELECT * FROM contract_items WHERE cancelled_in_2026 = 1')->fetchAll(PDO::FETCH_ASSOC) as $c) {
    check(CatalogRepository::isCancelledIn2026(array_diff_key($c, ['cancelled_in_2026' => 1])), "T1: marked row {$c['id']} is also cancelled by identity (code and column agree)");
}
pass('T1', '67 catalog rows marked with source + audit; the code rule and the column agree');

// pricing: 2026 never, 2021 as before
$lab = $row(1857); // 307010001
check(CatalogRepository::resolvePriceForOrder($lab, $o2026) === null && CatalogRepository::resolveConsultantPriceForOrder($lab, $o2026) === null, 'T1: 2026 order: cancelled lab item 307010001 is unpriced');
check(CatalogRepository::resolvePriceForOrder($lab, $o2021) === 168.0 && CatalogRepository::resolveConsultantPriceForOrder($lab, $o2021) === 0.0, 'T1: 2021 order: 307010001 = 168 / consultant 0 (lab)');
$trench = $row(1875); // 21/301010225
check(CatalogRepository::resolvePriceForOrder($trench, $o2026) === null, 'T1: 2026 order: 21/301010225 unpriced');
check(CatalogRepository::resolvePriceForOrder($trench, $o2021) === 46.0 && CatalogRepository::resolveConsultantPriceForOrder($trench, $o2021) === 5.52, 'T1: 2021 order: 301010225 = 46 / 5.52');
$pole26 = $row(84); // 2026 201040003 ← 2021 201040004
check(CatalogRepository::resolvePriceForOrder($pole26, $o2026) === 645.0, 'T1: 2026 order: the reused number 201040003 keeps its 2026 price 645');
$cat = new CatalogRepository($pdo);
$f = $cat->findByCodeForYear('307010005', 2026);
check(is_array($f) && (int)$f['id'] === 1856 && CatalogRepository::resolvePriceForOrder($f, $o2026) === null, 'T1: 2026 lookup of 307010005 finds the row but no price');
$f = $cat->findByCodeForYear('301010225', 2021);
check(is_array($f) && (int)$f['id'] === 1875 && CatalogRepository::resolvePriceForOrder($f, $o2021) === 46.0, 'T1: 2021 lookup of 301010225 still prices it');
$f = $cat->findByCodeForYear('201040003', 2021);
check(is_array($f) && (int)$f['id'] === 1873 && CatalogRepository::resolvePriceForOrder($f, $o2021) === 358.0, 'T1: 2021 lookup of reused 201040003 = 2021 steel pole 358');
pass('T1', 'a 2026 order never prices a cancelled 2021 code; a 2021 order still does');

// the engine warning input (V-58)
$lines172 = $pdo->query('SELECT * FROM wo_boq_items WHERE work_order_id = 172 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$hits = $cat->cancelledIn2026Items($lines172);
sort($hits);
$m063 = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_063'")->fetchColumn() > 0;
check($hits === ($m063 ? [] : ['307010001', '307010005', '307030001']), 'T1: order 172 — the 3 cancelled lab lines are named (none once 063 archived them), got ' . json_encode($hits));
check($cat->cancelledIn2026Items([['item_code' => '707000011', 'contract_item_id' => null]]) === ['707000011'], 'T1: an unlinked cancelled code absent from the catalog is named');
check($cat->cancelledIn2026Items([['item_code' => '201040003', 'contract_item_id' => null]]) === [], 'T1: an unlinked reused number (valid 2026 item) is not named');
check($cat->cancelledIn2026Items([['item_code' => '307010001', 'contract_item_id' => null, 'price_source' => 'external_supplier']]) === [], 'T1: an external-supplier line is not named');
pass('T1', 'cancelledIn2026Items (V-58 input): 172 = 3 lab lines; absent / reused / external handled');

// money: 061 keeps the lines (totals unchanged); 063 archives the 3 lab lines of 172 (decision ق1: −8,423.00, consultant 0)
$expect = [172 => $m063 ? [1151528.74, 77084.86] : [1159951.74, 77084.86], 74 => [2576651.26, 307518.75], 173 => [2146587.40, 256498.37], 4 => [4573114.02, 548773.69]];
foreach ($expect as $id => $t) {
    check($totals($id) === $t, "T1: order {$id} totals " . json_encode($totals($id)) . ' = ' . json_encode($t));
}
[$code, $out] = $runMigration('061_catalog_cancelled_2026.php', true);
check($code === 0 && str_contains($out, 'changed=0 state=already'), 'T1: 061 re-run changes nothing: ' . $out);
pass('T1', 'orders 172 / 74 / 173 / 4 as expected; 061 re-run = already');

// ---------------------------------------------------------------------------------------------------------------
// T2 — the 20 annex «do not use with» pairs, resolved per edition (CatalogRepository::ANNEX_EXCLUSION_PAIRS)
// ---------------------------------------------------------------------------------------------------------------
$pairs = CatalogRepository::ANNEX_EXCLUSION_PAIRS;
$ev = json_decode((string)file_get_contents($root . '/database/data/annex_exclusion_pairs_2026-12-09.json'), true);
check(count($pairs) === 20 && is_array($ev) && count($ev['pairs']) === 20, 'T2: 20 pairs in the constant and in the evidence file');
foreach ($pairs as $i => $p) {
    $e = $ev['pairs'][$i];
    check($p['item'] === $e['item'] && $p['status'] === $e['status'] && $p['annex_row'] === $e['annex_row']
        && $p['with']['2021'] === $e['with_codes']['2021'] && $p['with']['2026'] === $e['with_codes']['2026'],
        "T2: pair {$p['item']} = its evidence (status, annex row, partner codes per edition)");
    check(($p['with']['2026'] !== []) === in_array('2026', $e['editions'], true), "T2: pair {$p['item']} 2026 partners iff the 2026 edition applies");
    check($e['status'] !== 'review' || (str_contains((string)$e['owner_question'], 'O53') && str_contains((string)($e['decision'] ?? ''), '262012833')), "T2: review pair {$p['item']} states both sources and the L-21 decision");
}
$owners = array_values(array_map(static fn(array $p): string => $p['item'], array_filter($pairs, static fn(array $p): bool => $p['status'] === 'review')));
check($owners === ['306020001', '306020002'], 'T2: exactly 306020001 / 306020002 (× 301010308) are an info check (L-21)');
check(!in_array('owner', array_column($pairs, 'status'), true), 'T2: no annex pair waits for the owner (L-21 settled 2026-12-11)');
$annexFile = 'D:\\HORUS ACOS\\HORUS_ASSETS_VAULT\\02_CONTRACT_PRICES_BOQ\\contract-sources\\2021_الملحق التفصيلي لشرح بنود العقد الموحد.xlsx';
if (is_file($annexFile)) {
    check(hash_file('sha256', $annexFile) === $ev['_meta']['sources']['annex_2021']['sha256'], 'T2: the official annex file is the one the evidence was built from');
    $rows = \MiPro\SimpleXlsx::readFile($annexFile, 'xlsx');
    $nrm = static fn(string $s): string => (string)preg_replace('/\s+/u', '', $s);
    $byCode = [];
    foreach ($rows as $r) { // SimpleXlsx skips empty sheet rows, so the real row numbers (annex_row) come from the evidence builder
        $byCode[trim((string)($r[0] ?? ''))] = $r;
    }
    foreach ($ev['pairs'] as $e) {
        $r = $byCode[$e['item']] ?? [];
        check(str_contains($nrm((string)($r[7] ?? '')), $nrm($e['annex_text'])), "T2: annex item {$e['item']} — its column H holds the pair sentence");
    }
    pass('T2', 'every pair sentence read back from the official annex (column H)');
}
$cf = static fn(array $codes, int $y): array => CatalogRepository::annexExclusionConflicts($codes, $y);
check($cf(['306020004', '301010308'], 2026) === [['item' => '306020004', 'with' => ['301010308'], 'status' => 'applies', 'annex_row' => 468]], 'T2: 306020004 × 301010308 applies (2026)');
check(($cf(['0306020002', '301010308'], 2021)[0]['status'] ?? '') === 'review', 'T2: 306020002 × 301010308 = review (leading zero dropped)');
check(count($cf(['401000008', '501010001'], 2021)) === 1 && $cf(['401000008', '501010001'], 2026) === [], 'T2: 401000008 × 501 = 2021 only (2026 401000008 is a generator)');
check($cf(['305010401', '501010009', '501010013'], 2026) === [] && count($cf(['305010401', '501010009', '501010001'], 2026)) === 1, 'T2: 2026 501 replacement items are not «new installation»');
check($cf(['401000004', '401000002'], 2021) !== [] && $cf(['401000004', '401000002'], 2026) === [], 'T2: 401000004 × 401000001/2 = 2021 only');
check($cf(['601000009', '601000002'], 2026)[0]['with'] === ['601000002'] && $cf(['601000003', '601000002'], 2026) === [], 'T2: 601 pairs by their exact partners');
check($cf(['504020001', '504010003'], 2026) !== [] && $cf(['504020001', '504020002'], 2026) === [], 'T2: 504020001 × 50401 box removal only');
pass('T2', 'annexExclusionConflicts by edition, partners and status');
$seen = [];
foreach ($pdo->query('SELECT DISTINCT wo.* FROM work_orders wo JOIN wo_boq_items b ON b.work_order_id = wo.id WHERE wo.deleted_at IS NULL')->fetchAll(PDO::FETCH_ASSOC) as $o) {
    $codes = $pdo->query('SELECT item_code FROM wo_boq_items WHERE work_order_id = ' . (int)$o['id'])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($cf($codes, CatalogRepository::detectPriceYear($o)) as $c) {
        $seen[] = $o['id'] . ':' . $c['item'] . ':' . $c['status'];
    }
}
sort($seen);
check($seen === ['173:306020002:owner', '22696:306020002:owner'], 'T2: on the clone only 173 / 22696 carry a pair (306020002 × 301010308, owner), got ' . json_encode($seen));
pass('T2', 'orders with a pair on the clone: 173 and 22696 (both the owner pair)');

// ---------------------------------------------------------------------------------------------------------------
// T3 — never a 2021 price on a row whose unit differs (row 610: 2026 310000032 «M» ← 2021 311000030 «EA»)
// ---------------------------------------------------------------------------------------------------------------
check(CatalogRepository::sameUnit('EA', 'العدد') && CatalogRepository::sameUnit(' ea ', 'EA') && CatalogRepository::sameUnit('م', 'M'), 'T3: unit aliases (العدد = EA, م = M)');
check(!CatalogRepository::sameUnit('M', 'EA') && !CatalogRepository::sameUnit('ST', 'EA') && !CatalogRepository::sameUnit('M2', 'M') && !CatalogRepository::sameUnit('', ''), 'T3: different units are different');
$r610 = $row(610);
check((string)$r610['item_code'] === '310000032' && (string)$r610['code_2021'] === '311000030' && (string)$r610['unit'] === 'M' && $r610['price_2021'] === null, 'T3: row 610 = 310000032 ← 311000030, unit M, price_2021 NULL');
$auditBefore = (int)$pdo->query('SELECT COUNT(*) FROM audit_events')->fetchColumn();
$pdo->beginTransaction();
try {
    $res = $cat->apply2021PriceList(['311000030' => 650.0], true, ['311000030' => 'EA']);
    check($res['updated'] === 0 && count($res['refused_unit']) === 1 && $res['refused_unit'][0]['catalog_id'] === 610
        && $res['refused_unit'][0]['unit'] === 'M' && $res['refused_unit'][0]['unit_2021'] === 'EA', 'T3: fill-only refuses row 610 explicitly (M ≠ EA)');
    check($row(610)['price_2021'] === null, 'T3: row 610 price_2021 stays NULL');
    $res = $cat->apply2021PriceList(['311000030' => 650.0], false, ['311000030' => 'EA']);
    check($res['updated'] === 0 && count($res['refused_unit']) === 1 && $row(610)['price_2021'] === null, 'T3: --overwrite refuses it too');
    $res = $cat->apply2021PriceList(['311000030' => 650.0], true, []);
    check($res['updated'] === 0 && ($res['refused_unit'][0]['unit_2021'] ?? 'x') === '', 'T3: a code without a 2021 unit is refused, never written blind');
    $p141 = $row(141)['price_2021']; // 334.00 before 064, NULL after it (decision ق4)
    // after 064 the 2021 code 204010201 also has its own EA row «21/204010201» (EA = EA): that one is written, 141 never
    $m064 = (int)$pdo->query("SELECT COUNT(*) FROM contract_items WHERE item_code = '21/204010201' AND unit = 'EA'")->fetchColumn() === 1;
    $res = $cat->apply2021PriceList(['204010201' => 999.0], false, ['204010201' => 'EA']);
    check($res['updated'] === ($m064 ? 1 : 0) && array_column($res['refused_unit'], 'catalog_id') === [141] && $row(141)['price_2021'] === $p141, 'T3: a price on a differing unit (141: M vs EA) is never written' . ($m064 ? ' (the EA row «21/204010201» is)' : ''));
    $res = $cat->apply2021PriceList(['311000031' => 450.0], false, ['311000031' => 'EA']);
    check($res['updated'] === 0 && $res['refused_unit'] === [], 'T3: 611 (EA = EA, already 450) — nothing to write, nothing refused');
    $pdo->exec("INSERT INTO contract_items (item_code, code_2021, description, unit, category, contractor_price, consultant_price, is_active) VALUES ('T-PR-U1', 'T-PR-U1', 'اختبار وحدة', 'M', 'اختبار', 0, 0, 1)");
    $res = $cat->apply2021PriceList(['T-PR-U1' => 12.5], true, ['T-PR-U1' => 'م']);
    check($res['updated'] === 1 && $res['refused_unit'] === [], 'T3: same unit (M = م) is written');
    $res = $cat->apply2021PriceList(['T-PR-U1' => 13.0], true, ['T-PR-U1' => 'م']);
    check($res['updated'] === 0, 'T3: fill-only keeps an existing price');
    $res = $cat->apply2021PriceList(['T-PR-U1' => 13.0]);
    check($res['updated'] === 0 && $res['refused_unit'] === [], 'T3: the legacy call (no units) keeps its old behaviour');
} finally {
    $pdo->rollBack();
}
check($row(610)['price_2021'] === null && (int)$pdo->query("SELECT COUNT(*) FROM contract_items WHERE item_code = 'T-PR-U1'")->fetchColumn() === 0
    && (int)$pdo->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() === $auditBefore, 'T3: rolled back, nothing left');
$imp = (string)file_get_contents($root . '/scripts/import_2021_prices.php');
check(str_contains($imp, "\$units2021[\$code] = \$cells['E']") && str_contains($imp, 'apply2021PriceList($prices2021, !in_array(\'--overwrite\', $argv ?? [], true), $units2021)')
    && str_contains($imp, 'REFUSED (unit)'), 'T3: scripts/import_2021_prices.php passes the PriceList212 units and prints every refusal');
pass('T3', 'apply2021PriceList / import_2021_prices.php: a differing unit is refused explicitly (row 610), never filled or overwritten');

// ---------------------------------------------------------------------------------------------------------------
// T4 — 505020002 stays as the owner left it (decision pending): reported, never changed by this team
// ---------------------------------------------------------------------------------------------------------------
$r505 = $pdo->query("SELECT * FROM contract_items WHERE code_2021 = '505020002' OR item_code = '505020002' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
check(count($r505) >= 1, 'T4: 505020002 is in the catalog');
foreach ($r505 as $c) {
    check((int)$pdo->query('SELECT COUNT(*) FROM audit_events WHERE event_type IN (\'data.catalog_cancelled_2026_set\') AND JSON_EXTRACT(before_json, \'$.catalog_id\') = ' . (int)$c['id'])->fetchColumn() === 0
        && (int)($c['cancelled_in_2026'] ?? 0) === 0, "T4: 505020002 (row {$c['id']}) untouched by 061");
}
pass('T4', '505020002 untouched (owner deciding)');

// ---------------------------------------------------------------------------------------------------------------
// T5 — 062 registers V-58 / V-59 (renumbered from V-48 / V-49) and REFUSES an ID that exists with another title
// ---------------------------------------------------------------------------------------------------------------
check(\MiPro\RuleRegistry::canonicalDefinition('V-58') !== null && \MiPro\RuleRegistry::canonicalDefinition('V-59') !== null, 'T5: RuleRegistry carries V-58 / V-59');
check(\MiPro\RuleRegistry::canonicalDefinition('V-48')['title'] !== \MiPro\RuleRegistry::canonicalDefinition('V-58')['title'], 'T5: V-48 stays the as-built rule of 055');
$rulesBefore = (int)$pdo->query("SELECT COUNT(*) FROM rules WHERE rule_id IN ('V-58', 'V-59')")->fetchColumn();
[$code, $out] = $runMigration('062_register_price_rules.php', true);
check($code === 0 && (str_contains($out, 'registered=2') || str_contains($out, 'state=already')), 'T5: 062 dry-run: ' . $out);
check((int)$pdo->query("SELECT COUNT(*) FROM rules WHERE rule_id IN ('V-58', 'V-59')")->fetchColumn() === $rulesBefore, 'T5: 062 dry-run leaves no rule row');
if ($rulesBefore === 2) {
    // a collision: the same ID with another title must be refused (simulated in a committed-then-restored title change)
    $t58 = (string)$pdo->query("SELECT title FROM rules WHERE rule_id = 'V-58'")->fetchColumn();
    $pdo->exec("UPDATE rules SET title = 'T5 another rule' WHERE rule_id = 'V-58'");
    try {
        [$code, $out] = $runMigration('062_register_price_rules.php', true);
    } finally {
        $pdo->prepare("UPDATE rules SET title = :t WHERE rule_id = 'V-58'")->execute([':t' => $t58]);
    }
    check($code === 1 && str_contains($out, 'rule ID collision'), 'T5: 062 refuses V-58 with another title: ' . $out);
}
pass('T5', '062 (rule registration): V-58 / V-59, a title collision is refused; dry-run leaves no trace');

// ---------------------------------------------------------------------------------------------------------------
// T6 — 063 archived 172's three 2021 lab lines (with audit), 064 moved the 2021 EA price of 204010201 / 311000030 to
//      their own «21/…» rows; a 2021 order resolves the code to the priced row, a 2026 order never to a «21/…» row
// ---------------------------------------------------------------------------------------------------------------
if ($m063) {
    $a063 = $pdo->query("SELECT original_id FROM wo_boq_items_archive WHERE work_order_id = 172 AND migration = '063' ORDER BY original_id")->fetchAll(PDO::FETCH_COLUMN);
    $e063 = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE work_order_id = 172 AND event_type = 'data.row_archived' AND JSON_UNQUOTE(JSON_EXTRACT(after_json, '$.migration')) = '063'")->fetchColumn();
    check(array_map('intval', $a063) === [2374, 3244, 3252] && $e063 === 3
        && (int)$pdo->query('SELECT COUNT(*) FROM wo_boq_items WHERE id IN (2374, 3244, 3252)')->fetchColumn() === 0, 'T6: 063 archived 2374 / 3244 / 3252 of 172 with one audit event each (' . json_encode([$a063, $e063]) . ')');
    [$code, $out] = $runMigration('063_archive_cancelled_2021_lines_2026.php', true);
    check($code === 0 && str_contains($out, 'changed=0') && str_contains($out, 'state=already'), 'T6: 063 re-run = already: ' . $out);
}
$m064 = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_064'")->fetchColumn() > 0;
if ($m064) {
    $r141 = $row(141);
    $n21 = $pdo->query("SELECT item_code, code_2021, unit, price_2021, consultant_price_2021, contractor_price, consultant_price FROM contract_items WHERE item_code IN ('21/204010201', '21/311000030') ORDER BY item_code")->fetchAll(PDO::FETCH_ASSOC);
    $old141 = $pdo->query("SELECT before_json FROM audit_events WHERE event_type = 'data.catalog_price_2021_corrected' AND JSON_EXTRACT(before_json, '$.catalog_id') = 141 ORDER BY id DESC LIMIT 1")->fetchColumn();
    check($r141['price_2021'] === null && $r141['consultant_price_2021'] === null && is_string($old141)
        && abs((float)(json_decode($old141, true)['price_2021'] ?? 0) - 334.0) < 0.005, 'T6: row 141 price_2021 / consultant NULL, the old 334.00 kept in the audit event');
    check(array_map(static fn(array $c): string => implode('|', [$c['item_code'], $c['code_2021'], $c['unit'], $c['price_2021'], $c['consultant_price_2021'], $c['contractor_price'], $c['consultant_price']]), $n21)
        === ['21/204010201|204010201|EA|334.00|40.0800|0.00|0.0000', '21/311000030|311000030|EA|650.00|78.0000|0.00|0.0000'], 'T6: «21/204010201» EA 334 / 40.08 and «21/311000030» EA 650 / 78 (' . json_encode($n21) . ')');
    foreach (['204010201' => '21/204010201', '311000030' => '21/311000030'] as $c21 => $ic) {
        $c21 = (string)$c21;
        $f21 = $cat->findByCodeForYear($c21, 2021);
        $f26 = $cat->findByCodeForYear($c21, 2026);
        check(($f21['item_code'] ?? '') === $ic && !str_starts_with((string)($f26['item_code'] ?? ''), '21/') && $cat->ambiguousRowsForCode($c21, 2021) === [],
            "T6: 2021 {$c21} → {$ic}; 2026 never a «21/» row; not ambiguous");
    }
    [$code, $out] = $runMigration('064_catalog_2021_unit_rows.php', true);
    check($code === 0 && str_contains($out, 'changed=0') && str_contains($out, 'state=already'), 'T6: 064 re-run = already: ' . $out);
}
pass('T6', '063 / 064: ' . ($m063 ? '172 lab lines archived' : '063 not applied') . '; ' . ($m064 ? 'the 2021 EA rows priced, 141 cleared' : '064 not applied'));
echo "ALL PASS (team prices)\n";
