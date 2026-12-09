<?php
declare(strict_types=1);

/**
 * MI PRO — team suite «كميات» (quantities engineer, team plan 2026-12-09). Standalone:
 *   MIPRO_DB_NAME=mipro_test_<x> php tests/team/qty.php
 * Refuses any database that is not a mipro_test_* clone. Prints PASS / FAIL per check, exits 1 on the first failure.
 * Writes nothing that stays: every write runs inside a transaction that is rolled back.
 *
 *  Q1  R-11 curbs flag (migration 045): curbs 306020012 only on a flagged tile row; a row without the column keeps the
 *      old behaviour; addTrenchRow / updateTrenchRow store the flag; the migration changed no order's curbs quantity.
 *  Q2  sketch-reading checks (SketchChecks V-53..V-57) and the sketch label / joint / table readers of OcrService.
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\TrenchCalcEngine;

$config = require $root . '/config/config.php';
$dbName = (string)$config['db']['name'];
if (getenv('MIPRO_DB_NAME') !== $dbName || !str_starts_with($dbName, 'mipro_test_')) {
    fwrite(STDERR, "ABORT: set MIPRO_DB_NAME to a mipro_test_* clone (got '{$dbName}').\n");
    exit(2);
}
$pdo = Database::connect($config['db']);

$GLOBALS['qtyPass'] = 0;
function qty_check(bool $cond, string $msg): void
{
    if (!$cond) {
        echo "FAIL: {$msg}\n";
        exit(1);
    }
    $GLOBALS['qtyPass']++;
    echo "PASS: {$msg}\n";
}

// ---------------------------------------------------------------------------------------------------------------
// Q1. R-11 curbs flag
// ---------------------------------------------------------------------------------------------------------------
qty_check(TrenchCalcEngine::curbsFlag(true) === 1 && TrenchCalcEngine::curbsFlag('نعم') === 1 && TrenchCalcEngine::curbsFlag('1') === 1
    && TrenchCalcEngine::curbsFlag(null) === 0 && TrenchCalcEngine::curbsFlag('لا') === 0 && TrenchCalcEngine::curbsFlag(false) === 0
    && TrenchCalcEngine::curbsFlag('') === 0, 'Q1.1 curbsFlag: true / «نعم» / 1 = 1; absent / «لا» / false / empty = 0');

$tileRow = ['id' => 1, 'street_layer' => 'بلاط', 'soil_type' => 'باستخدام نواتج الحفريه', 'lv_cables' => 1, 'mv_cables' => 0,
    'length_m' => 2.0, 'protected_width' => 0, 'use_paver' => 0, 'tile_width' => 0, 'tile_type' => '306020001', 'calc_excluded' => 0];
$accOff = TrenchCalcEngine::accumulate([$tileRow + ['curbs' => 0]], 2021);
$accOn = TrenchCalcEngine::accumulate([$tileRow + ['curbs' => 1]], 2021);
$accLegacy = TrenchCalcEngine::accumulate([$tileRow], 2021);
qty_check(!isset($accOff['306020012']) && ($accOff['306020001']['qty'] ?? 0) > 0,
    'Q1.2 tile row with curbs = 0: tile reinstatement 306020001 billed, no curbs 306020012 (' . json_encode(array_map(static fn($a) => $a['qty'], $accOff)) . ')');
qty_check(($accOn['306020012']['qty'] ?? 0) > 0 && abs($accOn['306020012']['qty'] - $accLegacy['306020012']['qty']) < 0.0005
    && $accOn['306020001']['qty'] === $accOff['306020001']['qty'],
    'Q1.3 curbs = 1 bills 306020012 = trench width (' . ($accOn['306020012']['qty'] ?? 'none') . '); a row read without the column keeps the old behaviour (same value); the tile area does not move');

$eng = new TrenchCalcEngine($pdo, new CatalogRepository($pdo), new \MiPro\BoqRepository($pdo));
qty_check($eng->hasCurbsColumn(), 'Q1.4 migration 045 applied: wo_trench_rows.curbs exists');

// the migration flagged exactly the rows R-11 billed curbs on: per order, the engine's 306020012 with the stored flags =
// the engine's 306020012 as it was before (rows without the flag) — no order's curbs quantity, so no money, moved
$orders = $pdo->query('SELECT DISTINCT w.* FROM work_orders w JOIN wo_trench_rows t ON t.work_order_id = w.id')->fetchAll(PDO::FETCH_ASSOC);
$moved = [];
$withCurbs = 0;
foreach ($orders as $o) {
    $rows = $eng->listCalcTrenchRows((int)$o['id']);
    $year = CatalogRepository::contractPriceYear($o) ?? 2026;
    $now = TrenchCalcEngine::accumulate($rows, $year)['306020012']['qty'] ?? 0.0;
    $before = TrenchCalcEngine::accumulate(array_map(static function (array $r): array {
        unset($r['curbs']);
        return $r;
    }, $rows), $year)['306020012']['qty'] ?? 0.0;
    $withCurbs += $now > 0 ? 1 : 0;
    if (abs($now - $before) > 0.0005) {
        $moved[] = $o['wo_number'] . ": {$before} → {$now}";
    }
}
qty_check($moved === [] && $withCurbs > 0, 'Q1.5 migration 045 moved no curbs quantity: ' . count($orders) . ' orders with trench rows, '
    . $withCurbs . ' with curbs, 0 changed' . ($moved === [] ? '' : ' (' . implode('; ', $moved) . ')'));

$o74 = $pdo->query("SELECT * FROM work_orders WHERE wo_number = '252065378'")->fetch(PDO::FETCH_ASSOC);
if (is_array($o74)) {
    $c74 = TrenchCalcEngine::accumulate($eng->listCalcTrenchRows((int)$o74['id']), 2021)['306020012']['qty'] ?? 0.0;
    $b74 = (float)$pdo->query("SELECT COALESCE(SUM(quantity), 0) FROM wo_boq_items WHERE work_order_id = " . (int)$o74['id'] . " AND item_code = '306020012'")->fetchColumn();
    qty_check(abs($c74 - 1.0) < 0.0005 && abs($b74 - 1.0) < 0.0005, "Q1.6 252065378 page 6 golden: curbs 306020012 = 1.00 (engine {$c74}, BOQ {$b74})");
}

// addTrenchRow / updateTrenchRow store the flag (rolled back)
$pdo->beginTransaction();
try {
    $woId = (int)$pdo->query('SELECT id FROM work_orders ORDER BY id LIMIT 1')->fetchColumn();
    $base = ['street_layer' => 'بلاط', 'soil_type' => 'باستخدام نواتج الحفريه', 'lv_cables' => 1, 'mv_cables' => 0, 'length_m' => 3,
        'protected_width' => 0, 'tile_width' => 0, 'tile_type' => '306020001'];
    $idNo = $eng->addTrenchRow($woId, $base);
    $idYes = $eng->addTrenchRow($woId, $base + ['curbs' => 'نعم']);
    $flag = static fn(int $id): int => (int)$pdo->query("SELECT curbs FROM wo_trench_rows WHERE id = {$id}")->fetchColumn();
    $a = [$flag($idNo), $flag($idYes)];
    $eng->updateTrenchRow($woId, $idYes, $base + ['length_m' => 4]);
    $b = $flag($idYes);
    $eng->updateTrenchRow($woId, $idYes, $base + ['curbs' => '0']);
    $c = $flag($idYes);
} finally {
    $pdo->rollBack();
}
qty_check($a === [0, 1] && $b === 1 && $c === 0, 'Q1.7 addTrenchRow: no flag in the data = 0, «نعم» = 1; updateTrenchRow without the flag keeps it, with it sets it (' . json_encode([$a, $b, $c]) . ')');

// ---------------------------------------------------------------------------------------------------------------
$q2 = __DIR__ . '/qty_sketch.php';
if (is_file($q2)) {
    require $q2;
}

echo "PASS [team qty]: {$GLOBALS['qtyPass']} checks on {$dbName}\n";
exit(0);
