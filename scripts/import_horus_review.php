<?php
declare(strict_types=1);

/**
 * RN-023 / RN-031: import a sketch-segment review file (schema «horus-asbuilt-review/1») into the order's trench table
 * (wo_trench_rows, one row per segment) — HorusReviewImporter. Default = dry-run: everything is applied inside a
 * transaction, the before → after table is printed and the transaction is rolled back (nothing changes).
 *
 * Usage: php scripts/import_horus_review.php --file=<review.json> --wo=<wo_number> [--db=mipro_test] [--apply]
 *            [--confirm=APPLY-MI_PRO] [--archive-manual]
 *   --db               database (default: the configured one). --apply runs freely only on a mipro_test* DB; any other
 *                      DB (the live mi_pro included, any letter case) needs --confirm=APPLY-MI_PRO.
 *   --apply            commit (default dry-run).
 *   --archive-manual   also archive rows entered by hand (otherwise the import is refused when the order has any).
 * Needs migrations 011 (archive tables) and 015 (trench-row source columns).
 * Exit 0 = done (dry-run or applied), 1 = refused / failed (nothing changed).
 */

$root = dirname(__DIR__);
require_once $root . '/src/bootstrap.php';

use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\HorusReviewImporter;
use MiPro\TrenchCalcEngine;

const LIVE_DB = 'mi_pro';
const LIVE_CONFIRM = 'APPLY-MI_PRO';

$opts = [];
foreach (array_slice($argv ?? [], 1) as $a) {
    if (preg_match('/^--([a-z\-]+)(?:=(.*))?$/s', (string)$a, $m) !== 1) {
        fwrite(STDERR, "REFUSED: unknown argument «{$a}».\n");
        exit(1);
    }
    $opts[$m[1]] = $m[2] ?? true;
}
foreach (array_keys($opts) as $k) {
    if (!in_array($k, ['file', 'wo', 'db', 'apply', 'confirm', 'archive-manual'], true)) {
        fwrite(STDERR, "REFUSED: unknown option --{$k}.\n");
        exit(1);
    }
}
$config = require $root . '/config/config.php';
$db = isset($opts['db']) && is_string($opts['db']) ? trim($opts['db']) : (string)$config['db']['name'];
$apply = isset($opts['apply']);
if (preg_match('/^[A-Za-z0-9_]+$/', $db) !== 1) {
    fwrite(STDERR, "REFUSED: bad database name «{$db}».\n");
    exit(1);
}
// the live guard comes before anything else (no file read, no connection): --apply runs freely only on a test DB
// (mipro_test*, compared lower-cased — MySQL on Windows takes MI_PRO as mi_pro); any other DB needs the exact confirmation
$dbLc = strtolower($db);
if ($apply && !str_starts_with($dbLc, 'mipro_test') && ($opts['confirm'] ?? '') !== LIVE_CONFIRM) {
    fwrite(STDERR, 'REFUSED: --apply on ' . ($dbLc === LIVE_DB ? 'the live DB ' . LIVE_DB : "DB {$db} (not a mipro_test* DB)") . ' needs --confirm=' . LIVE_CONFIRM . " (exact text). Nothing changed.\n");
    exit(1);
}
$file = isset($opts['file']) && is_string($opts['file']) ? $opts['file'] : '';
$wo = isset($opts['wo']) && is_string($opts['wo']) ? trim($opts['wo']) : '';
if ($file === '' || $wo === '') {
    fwrite(STDERR, "Usage: php scripts/import_horus_review.php --file=<review.json> --wo=<wo_number> [--db=mipro_test] [--apply] [--confirm=APPLY-MI_PRO] [--archive-manual]\n");
    exit(1);
}
if (!is_file($file)) {
    fwrite(STDERR, "REFUSED: file not found: {$file}\n");
    exit(1);
}

try {
    $review = HorusReviewImporter::decode((string)file_get_contents($file));
    $config['db']['name'] = $db;
    $pdo = Database::connect($config['db']);
    $catalog = new CatalogRepository($pdo);
    $importer = new HorusReviewImporter($pdo, new TrenchCalcEngine($pdo, $catalog, new BoqRepository($pdo)), $root);
    $report = $importer->run($review, $wo, $apply, isset($opts['archive-manual']), null, (string)hash_file('sha256', $file));
} catch (Throwable $e) {
    fwrite(STDERR, 'REFUSED (nothing changed): ' . $e->getMessage() . "\n");
    exit(1);
}

echo HorusReviewImporter::formatReport($report) . "\n\n";
$r = $report['result'];
echo ($apply ? 'APPLIED' : 'DRY-RUN (rolled back)') . " segment review import on DB={$db} wo={$wo} order={$report['order_id']} rev={$report['revision']}:"
    . ' archived=' . count($r['archived']) . " inserted_a={$r['inserted_a']} inserted_b={$r['inserted_b']} updated={$r['updated']} unchanged={$r['unchanged']}"
    . ' recalculated=' . ($r['recalculated'] ? 1 : 0) . " changes={$report['changes']}"
    . ' documents_unmatched=' . count($report['documents']['unmatched']) . "\n";
exit(0);
