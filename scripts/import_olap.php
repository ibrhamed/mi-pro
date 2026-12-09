<?php
declare(strict_types=1);

/**
 * أولاب (OLAP) — نظام التوزيع: import the two OLAP reports into the STAGING tables only (work_orders untouched).
 * Columns are mapped by header name. Needs migration 007.
 * Usage: php scripts/import_olap.php [--dry-run] [status.xlsx] [review.xlsx]
 *        (defaults: references/olap/موقف_أوامر_عمل_مقاول.xlsx and references/olap/مراجعة_مقايسات_التوزيع.xlsx)
 */

$root = dirname(__DIR__);
require_once $root . '/src/bootstrap.php';
ini_set('memory_limit', '1G');

use MiPro\Database;
use MiPro\OlapReportImporter as Olap;

$args = array_values(array_filter(array_slice($argv ?? [], 1), static fn($a) => $a !== '--dry-run'));
$dryRun = in_array('--dry-run', $argv ?? [], true);
$statusFile = $args[0] ?? $root . '/references/olap/موقف_أوامر_عمل_مقاول.xlsx';
$reviewFile = $args[1] ?? $root . '/references/olap/مراجعة_مقايسات_التوزيع.xlsx';

$config = require $root . '/config/config.php';
$pdo = Database::connect($config['db']);

$a = Olap::readFile($statusFile);
$b = Olap::readFile($reviewFile);
foreach (['status' => $a, 'review' => $b] as $k => $r) {
    if ($r['header_row'] < 0 || $r['missing'] !== []) {
        fwrite(STDERR, "{$k} report: required headers missing " . json_encode($r['missing'], JSON_UNESCAPED_UNICODE) . " — aborting.\n");
        exit(1);
    }
    echo "{$k}: header_row={$r['header_row']} columns_mapped=" . count($r['mapping']) . ' jobs=' . count($r['records']) . " rejected={$r['rejected']} exact_duplicates=" . count($r['duplicates']) . "\n";
}
$m = Olap::merge($a['records'], $b['records']);
$types = Olap::typeDictionary($m['records']);
echo 'merged jobs=' . count($m['records']) . ' work-order numbers=' . count(Olap::groupByWoNumber($m['records'])) . ' types=' . count($types) . ' labor_cost conflicts between reports=' . count($m['conflicts']) . "\n";

$sources = basename($statusFile) . ' sha256:' . substr((string)hash_file('sha256', $statusFile), 0, 16) . ' + ' . basename($reviewFile) . ' sha256:' . substr((string)hash_file('sha256', $reviewFile), 0, 16);
$olap = new Olap($pdo);
if (!(bool)$pdo->query("SHOW TABLES LIKE 'olap_work_orders'")->fetchColumn()) {
    echo $dryRun ? "DRY-RUN: staging tables missing (migration 007 not applied) — nothing written.\n" : "FAIL: apply migration 007 first.\n";
    exit($dryRun ? 0 : 1);
}
// staging columns added after migration 007 (OlapReportImporter::LATER_COLUMNS, e.g. «تاريخ اجراء 203»): DDL cannot be
// rolled back, so a dry-run only lists it (the import then writes the columns the table already has)
foreach ($olap->stagingSchemaPlan() as $ddl) {
    if ($dryRun) {
        echo "DRY-RUN: would run {$ddl}\n";
    } else {
        $pdo->exec($ddl);
        echo "SCHEMA: {$ddl}\n";
    }
}
$n = $olap->importToStaging($m['records'], $sources, $dryRun);
$t = $olap->syncTypeCounts($types, $dryRun);
echo ($dryRun ? 'DRY-RUN (rolled back)' : 'IMPORTED') . " on DB={$config['db']['name']}: jobs upserted={$n}, types upserted={$t} | {$sources}\n";
