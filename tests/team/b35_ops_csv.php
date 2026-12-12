<?php
declare(strict_types=1);

/**
 * MI PRO — batch 35 item 5: spec §5.1 / §5.3 against what exists (docs/design_b35_integration_spec_2026-12-11.md):
 *  R1 the 20 regions of the pack = the v3 registers, region 1 = جدة (the catalog price; /catalog compares the other 19)
 *  R2 ops + stations: search and CSV export exist (hub export tabs)
 *  R3 the real gap: the ops CSV now carries the screen's filters (source / voltage / archive) — the file = what is shown
 * Reads the v3 file only, no DB.
 * Usage: php tests/team/b35_ops_csv.php
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\ContractsHubRepository as Hub;

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$hub = (new ReflectionClass(Hub::class))->newInstanceWithoutConstructor(); // ops / stations / export read the v3 file only
$pack = json_decode((string)file_get_contents($root . '/docs/data/owner_integration_pack_2026-12-11.json'), true);
$cat = (string)file_get_contents($root . '/templates/catalog/index.php');
$check(count($pack['regions']) === 20 && $pack['regions'] === Hub::ownerRegisters()['regions'] && $pack['regions'][0] === 'جدة'
    && str_contains($cat, 'if ($rgNo === 1) { continue; }'), 'R1 20 regions, region 1 = جدة (the catalog price), the other 19 = «قارن بـ …»');
$tabs = (string)file_get_contents($root . '/templates/partials/contracts_tabs.php');
$check(preg_match("/\\\$hubExportable = \[[^\]]*'ops'[^\]]*'stations'/", $tabs) === 1 && count($hub->stations('40777')) >= 1
    && count((array)$hub->export('stations', '40777')['rows']) === count($hub->stations('40777')) + 1, 'R2 ops / stations: search + CSV export');
$all = $hub->export('ops');
$est = $hub->export('ops', '', '', ['src' => 'EST']);
$estLt = $hub->export('ops', '', '', ['src' => 'EST', 'volt' => 'LT']);
$nEst = count($hub->ops('', 'EST'));
$nEstLt = count($hub->ops('', 'EST', 'LT'));
$check(count($all['rows']) === 3032 && count($est['rows']) === $nEst + 1 && $nEst < 3031 && count($estLt['rows']) === $nEstLt + 1 && $nEstLt <= $nEst
    && array_unique(array_column(array_slice($est['rows'], 1), 1)) === ['EST'],
    "R3 the ops CSV follows the filters: all 3,031 · EST {$nEst} · EST + LT {$nEstLt}");
$check(str_contains($tabs, '+ $hubExportFilters)') && str_contains((string)file_get_contents($root . '/public/index.php'), "'src' => trim((string)(\$_GET['src'] ?? ''))"),
    'R3b the export link and the /contracts/export route pass src / volt / arch');

echo $fails === 0 ? "ALL B35 OPS CSV CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
