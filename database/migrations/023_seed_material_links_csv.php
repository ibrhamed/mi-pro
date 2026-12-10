<?php
declare(strict_types=1);

/**
 * MI PRO Migration 023 — DB-1 Step 4: seed `material_item_links` from `data/023_material_links_seed.csv`.
 * Handles Arabic `relation`/`qty_basis`, empty `price_year` (-> 0), `NONE` item codes (-> ''),
 * preserves `exclude_wo_types` (`401,801` for `8111005`/`8111006`), and keeps pending owner decisions
 * (`conflict`/`proposed`/`unlinked`) non-active until confirmed. Idempotent.
 *
 * Usage: php database/migrations/023_seed_material_links_csv.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\Database;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);

// the committed copy of docs/reviewer/db/material_links_seed.csv as applied: a later edit there changes no data
$csvPath = $rootDir . '/database/migrations/data/023_material_links_seed.csv';
if (!is_file($csvPath)) {
    fwrite(STDERR, "ERROR: {$csvPath} not found.\n");
    exit(2);
}

$validStatuses = ['active', 'proposed', 'conflict', 'unlinked', 'retired'];
$rows = [];
$fh = fopen($csvPath, 'r');
if ($fh === false) {
    fwrite(STDERR, "ERROR: unable to open {$csvPath}\n");
    exit(2);
}
$header = fgetcsv($fh);
if (is_array($header) && isset($header[0])) {
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]) ?? (string)$header[0];
}
while (is_array($header) && ($cols = fgetcsv($fh)) !== false) {
    if (count($cols) < 10) {
        continue;
    }
    $r = [];
    foreach ($header as $i => $colName) {
        $r[(string)$colName] = trim((string)($cols[$i] ?? ''));
    }
    $mc = ltrim((string)($r['material_code'] ?? ''), '0');
    if ($mc === '') {
        continue;
    }
    $yrRaw = (string)($r['price_year'] ?? '');
    $yr = ctype_digit($yrRaw) ? (int)$yrRaw : 0;
    $ic = (string)($r['item_code'] ?? '');
    if (strtoupper($ic) === 'NONE') {
        $ic = '';
    }
    $st = strtolower((string)($r['status'] ?? 'proposed'));
    if (!in_array($st, $validStatuses, true)) {
        $st = 'proposed';
    }
    if ($ic === '' && $st === 'active') {
        $st = 'unlinked';
    }
    $rel = (string)($r['relation'] ?? '');
    if ($rel === '') {
        $rel = 'ملحق';
    }
    $priceRaw = (string)($r['price'] ?? '');
    $price = ($priceRaw !== '' && is_numeric($priceRaw)) ? (float)$priceRaw : null;
    $excl = in_array($mc, ['8111005', '8111006'], true) ? '401,801' : '';

    $rows[] = [
        ':mc'     => $mc,
        ':mdesc'  => mb_substr((string)($r['material_desc'] ?? ''), 0, 255, 'UTF-8'),
        ':yr'     => $yr,
        ':rel'    => mb_substr($rel, 0, 64, 'UTF-8'),
        ':ic'     => mb_substr($ic, 0, 32, 'UTF-8'),
        ':idesc'  => mb_substr((string)($r['item_desc'] ?? ''), 0, 255, 'UTF-8'),
        ':unit'   => mb_substr((string)($r['unit'] ?? ''), 0, 32, 'UTF-8'),
        ':price'  => $price,
        ':qbasis' => mb_substr((string)($r['qty_basis'] ?? ''), 0, 64, 'UTF-8'),
        ':excl'   => $excl,
        ':st'     => $st,
        ':ous'    => ctype_digit((string)($r['orders_using'] ?? '')) ? (int)$r['orders_using'] : 0,
        ':src'    => mb_substr((string)($r['source'] ?? ''), 0, 500, 'UTF-8'),
    ];
}
fclose($fh);

if ($dryRun) {
    $byStatus = [];
    foreach ($rows as $r) {
        $byStatus[$r[':st']] = ($byStatus[$r[':st']] ?? 0) + 1;
    }
    echo "[dry-run] Parsed " . count($rows) . " rows from {$csvPath}: " . json_encode($byStatus, JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    $upsert = $pdo->prepare(<<<'SQL'
INSERT INTO material_item_links
    (material_code, material_desc, price_year, relation, item_code, item_desc, unit, price, qty_basis, exclude_wo_types, status, orders_using, source)
VALUES
    (:mc, :mdesc, :yr, :rel, :ic, :idesc, :unit, :price, :qbasis, :excl, :st, :ous, :src)
ON DUPLICATE KEY UPDATE
    material_desc = VALUES(material_desc),
    item_desc     = VALUES(item_desc),
    unit          = VALUES(unit),
    price         = VALUES(price),
    qty_basis     = VALUES(qty_basis),
    exclude_wo_types = IF(VALUES(exclude_wo_types) <> '', VALUES(exclude_wo_types), exclude_wo_types),
    status        = IF(confirmed_at IS NOT NULL, status, VALUES(status)),
    orders_using  = VALUES(orders_using),
    source        = IF(LEFT(source, CHAR_LENGTH(VALUES(source))) = VALUES(source), source, VALUES(source))
SQL);
    // source: a row whose source already starts with the file's text keeps it - a later step (043, batch 15, live
    // 2026-12-10 02:53) appends the owner-formula provenance «صيغة المالك (043)» there, and re-running 023 must not cut it off.

    $seededMaterials = [];
    $changed = 0; // rows inserted or really altered (a row already as the file says counts 0)
    foreach ($rows as $r) {
        $upsert->execute($r);
        $changed += $upsert->rowCount() > 0 ? 1 : 0;
        $seededMaterials[$r[':mc']] = true;
    }

    // Retire generic 022 baseline row (price_year=0, relation='أساسي') for materials now covered by CSV rows
    if ($seededMaterials !== []) {
        $retireBase = $pdo->prepare(
            "UPDATE material_item_links SET status = 'retired' WHERE material_code = :mc AND price_year = 0 AND relation = 'أساسي' AND confirmed_at IS NULL"
        );
        foreach (array_keys($seededMaterials) as $mc) {
            $retireBase->execute([':mc' => (string)$mc]);
            $changed += $retireBase->rowCount();
        }
    }

    $pdo->commit();
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $e;
}

echo 'APPLIED MIGRATION 023 on DB=' . (string)$config['db']['name'] . ": changed={$changed} rows=" . count($rows) . ' materials=' . count($seededMaterials) . "\n";
