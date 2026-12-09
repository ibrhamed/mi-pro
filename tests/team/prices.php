<?php
declare(strict_types=1);

/**
 * MI PRO — team «prices & contracts» suite (standalone, 2026-12-09).
 * Bootstraps like tests/EngineeringTestSuite.php; runs ONLY on a mipro_test_* database (MIPRO_DB_NAME) brought to the
 * post-batch-10 state (034, import_olap, 035, 037, 038, 039) plus this team's migrations (061 …). Read-only: no row is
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

echo "ALL PASS (team prices)\n";
