<?php
declare(strict_types=1);

/**
 * MI PRO Migration 008 — Phase 1 step 1/4: the 2021 catalog rebuilt COMPLETE from the official 2021 contract file
 * (D:\Deskt\HORUS_LARAVEL_DATA\contract-sources\2021_عقد الكهرباء.xlsx, Sheet1, «سعر الشراء» column K).
 * Data: data/008_catalog_2021_completion.csv (built read-only from the file; one row per change, with source row).
 *
 *  - fix_price_2021       price_2021 that carries the price of the 2021 code equal to the 2026 item_code (root cause of
 *                         the old importer), and whose description + 12 % consultant rate confirm the code_2021 row.
 *  - fix_consultant_2021  consultant_price_2021 = consultant_2021[code_2021] of storage/contract_crosswalk.json
 *                         (all 788 values = exactly 12 % of the official contract price), replacing item_code-shifted values.
 *  - link_code_2021       lab-test rows whose code is identical in both contracts (same price): code_2021 filled.
 *  - add_2021_only        2021 contract codes absent from the catalog: inserted as item_code «21/<code>» (the file's own
 *                         notation), code_2021 = <code>, 2026 prices 0 (= not in the 2026 contract → never priced for 2026).
 *  Everything unclear is NOT here: docs/audits/2021_catalog_exceptions.csv.
 *
 * One transaction; --dry-run rolls back; idempotent; a row whose current value is not the expected old value is skipped.
 * Every change is audited with the source file, SHA-256 and Sheet1!K{row}.
 * Usage: php database/migrations/008_catalog_2021_completion.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;

const M008_SOURCE_FILE = 'D:\\HORUS ACOS\\HORUS_ASSETS_VAULT\\02_CONTRACT_PRICES_BOQ\\contract-sources\\2021_عقد الكهرباء.xlsx';
const M008_SOURCE_SHA256 = '7017f65bd0cad641488de60793b6fdeba09d5ff0709205436e1775a458d50df8';

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$audit = new AuditLogger($pdo);

$rows = array_map('str_getcsv', file(__DIR__ . '/data/008_catalog_2021_completion.csv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
if (array_shift($rows) !== ['action', 'catalog_id', 'item_code', 'code_2021', 'field', 'old_value', 'new_value', 'source_row', 'unit', 'description', 'reason']) {
    fwrite(STDERR, "Unexpected data file header — aborting.\n");
    exit(1);
}

$same = static function ($a, $b): bool {
    if ($a === null || $a === '' || $b === null || $b === '') {
        return ($a === null || $a === '') && ($b === null || $b === '');
    }
    return is_numeric($a) && is_numeric($b) ? abs((float)$a - (float)$b) < 0.00005 : (string)$a === (string)$b;
};
$stats = [];
$skipped = [];
$find = $pdo->prepare('SELECT * FROM contract_items WHERE item_code = :c LIMIT 1');
$ins = $pdo->prepare("INSERT INTO contract_items (item_code, code_2021, description, unit, category, contractor_price, consultant_price, price_2021, consultant_price_2021, wo_types, is_active)
    VALUES (:ic, :c21, :d, :u, 'عقد 2021 فقط', 0, 0, :p, NULL, '*', 1)");

$pdo->beginTransaction();
try {
    foreach ($rows as [$action, $catId, $itemCode, $code21, $field, $old, $new, $srcRow, $unit, $desc, $reason]) {
        $find->execute([':c' => $itemCode]);
        $cur = $find->fetch(PDO::FETCH_ASSOC) ?: null;
        $src = ['source' => M008_SOURCE_FILE, 'source_sha256' => M008_SOURCE_SHA256, 'source_cell' => "Sheet1!K{$srcRow}", 'source_code' => "21/{$code21}", 'reason' => $reason];
        if ($action === 'add_2021_only') {
            if ($cur !== null) {
                if ((string)$cur['code_2021'] === $code21) {
                    $stats['already'] = ($stats['already'] ?? 0) + 1;
                } else {
                    $skipped[] = "{$itemCode}: exists with another code_2021";
                }
                continue;
            }
            $ins->execute([':ic' => $itemCode, ':c21' => $code21, ':d' => $desc, ':u' => $unit, ':p' => $new === '' ? null : $new]);
            $audit->log(null, 'data.catalog_2021_item_added', null, 'system', null, ['item_code' => $itemCode, 'code_2021' => $code21, 'unit' => $unit, 'price_2021' => $new === '' ? null : (float)$new] + $src, "Phase 1: بند عقد 2021 ناقص من الكتالوج — مضاف من ملف العقد (Sheet1!K{$srcRow})");
            $stats[$action] = ($stats[$action] ?? 0) + 1;
            continue;
        }
        if ($cur === null || ($catId !== '' && (int)$cur['id'] !== (int)$catId) || ($action !== 'link_code_2021' && (string)$cur['code_2021'] !== $code21)) {
            $skipped[] = "{$action} {$itemCode}: catalog row not as expected";
            continue;
        }
        $now = $cur[$field];
        if ($same($now, $new)) {
            $stats['already'] = ($stats['already'] ?? 0) + 1;
            continue;
        }
        if (!$same($now, $old)) {
            $skipped[] = "{$action} {$itemCode}: current " . var_export($now, true) . " ≠ expected '{$old}'";
            continue;
        }
        $pdo->prepare("UPDATE contract_items SET {$field} = :v WHERE id = :id")->execute([':v' => $new, ':id' => (int)$cur['id']]);
        $audit->log(null, 'data.catalog_2021_' . $action, null, 'system', ['catalog_id' => (int)$cur['id'], 'item_code' => $itemCode, $field => $now], [$field => $new] + $src, "Phase 1: {$field} من ملف عقد 2021 (Sheet1!K{$srcRow}) — {$reason}");
        $stats[$action] = ($stats[$action] ?? 0) + 1;
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 008 FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(1);
}
ksort($stats);
echo ($dryRun ? 'DRY-RUN (rolled back) ' : 'APPLIED ') . "MIGRATION 008 on DB={$config['db']['name']}: " . json_encode($stats) . ' skipped=' . count($skipped) . "\n";
foreach ($skipped as $s) {
    echo "  SKIP {$s}\n";
}
