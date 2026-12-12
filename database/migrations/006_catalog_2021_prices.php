<?php
declare(strict_types=1);

/**
 * MI PRO Migration 006 — 2021 contractor prices from the official 2021 contract price list
 * (approved option B, 2026-12-06). Catalog only; no work order is touched.
 *
 *  - Fills price_2021 where it is NULL (153 rows).
 *  - Corrects price_2021 where the catalog holds the price of the ADJACENT row of the official list (35 rows).
 *    Root cause (fixed in scripts/import_2021_prices.php + CatalogRepository::apply2021PriceList): the old
 *    importer matched the 2021 code against the 2026 item_code, so renumbered items received another item's price.
 *  - The other 67 mismatches (same root cause, but the wrong price comes from a non-adjacent row) are NOT changed
 *    here: they are listed for the owner in docs/audits/2021_price_review_67.csv.
 *
 * Every written price is audited with its source file, SHA-256, sheet cell and the previous value.
 * Rows whose current value is no longer the expected «old» value are skipped (never overwrite unknown edits).
 * Usage:  php database/migrations/006_catalog_2021_prices.php --dry-run   (applies in a transaction, reports, rolls back)
 *         php database/migrations/006_catalog_2021_prices.php             (applies and commits)
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;

const M006_SOURCE_FILE = 'D:\\HORUS ACOS\\HORUS_ASSETS_VAULT\\02_CONTRACT_PRICES_BOQ\\contract-sources\\2021_عقد الكهرباء.xlsx';
const M006_SOURCE_SHA256 = '7017f65bd0cad641488de60793b6fdeba09d5ff0709205436e1775a458d50df8';

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$audit = new AuditLogger($pdo);

$rows = array_map('str_getcsv', file(__DIR__ . '/data/006_price_2021_corrections.csv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
$head = array_shift($rows);
if ($head !== ['catalog_id', 'item_code', 'code_2021', 'old_price_2021', 'new_price_2021', 'source_row', 'reason']) {
    fwrite(STDERR, "Unexpected data file header — aborting.\n");
    exit(1);
}

$stats = ['filled' => 0, 'corrected' => 0, 'already' => 0, 'skipped' => []];
$cur = $pdo->prepare('SELECT id, item_code, code_2021, price_2021 FROM contract_items WHERE id = :id');
$upd = $pdo->prepare('UPDATE contract_items SET price_2021 = :p WHERE id = :id');

$pdo->beginTransaction();
try {
    foreach ($rows as [$id, $itemCode, $code21, $old, $new, $srcRow, $reason]) {
        $cur->execute([':id' => (int)$id]);
        $row = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$row || (string)$row['item_code'] !== $itemCode || (string)$row['code_2021'] !== $code21) {
            $stats['skipped'][] = "{$id} {$itemCode}: catalog row changed";
            continue;
        }
        $now = $row['price_2021'];
        if ($now !== null && abs((float)$now - (float)$new) < 0.005) {
            $stats['already']++;
            continue;
        }
        $expectedOld = $old === '' ? null : (float)$old;
        if (($expectedOld === null && $now !== null) || ($expectedOld !== null && ($now === null || abs((float)$now - $expectedOld) >= 0.005))) {
            $stats['skipped'][] = "{$id} {$itemCode}: current " . var_export($now, true) . " ≠ expected " . var_export($expectedOld, true);
            continue;
        }
        $upd->execute([':p' => $new, ':id' => (int)$id]);
        $audit->log(null, $expectedOld === null ? 'data.catalog_price_2021_filled' : 'data.catalog_price_2021_corrected', null, 'system',
            ['catalog_id' => (int)$id, 'item_code' => $itemCode, 'code_2021' => $code21, 'price_2021' => $expectedOld],
            ['price_2021' => (float)$new, 'source' => M006_SOURCE_FILE, 'source_sha256' => M006_SOURCE_SHA256, 'source_cell' => "Sheet1!K{$srcRow}", 'source_row' => (int)$srcRow, 'source_code' => "21/{$code21}", 'reason' => $reason],
            'P0-2/B: سعر مقاول 2021 من قائمة أسعار العقد الموحد 2021 (' . "Sheet1!K{$srcRow}" . ')' . ($expectedOld === null ? '' : ' — تصحيح زحزحة صف'));
        $expectedOld === null ? $stats['filled']++ : $stats['corrected']++;
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 006 FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(1);
}

$missingAfter = (int)$pdo->query("SELECT COUNT(*) FROM contract_items WHERE code_2021 <> '' AND price_2021 IS NULL")->fetchColumn();
echo ($dryRun ? 'DRY-RUN (rolled back) ' : 'APPLIED ') . "MIGRATION 006 on DB={$config['db']['name']}: filled={$stats['filled']} corrected={$stats['corrected']} already={$stats['already']} skipped=" . count($stats['skipped']) . " | price_2021 still NULL now={$missingAfter}\n";
foreach ($stats['skipped'] as $s) {
    echo "  SKIP {$s}\n";
}
