<?php
declare(strict_types=1);

/**
 * RN-023 / RN-031: import a sketch-segment review file (schema «horus-asbuilt-review/1») into the order's trench table
 * (wo_trench_rows, one row per segment) — HorusReviewImporter. Default = dry-run: everything is applied inside a
 * transaction, the before → after table is printed and the transaction is rolled back (nothing changes).
 *
 * Usage: php scripts/import_horus_review.php --file=<review.json> --wo=<wo_number> [--db=mipro_test] [--apply]
 *            [--confirm=APPLY-MI_PRO] [--archive-manual] [--backup-verified=<backup .sql>] [--report-dir=<dir>]
 *   --db               database (default: the configured one). --apply runs freely only on a mipro_test* DB; any other
 *                      DB (the live mi_pro included, any letter case) needs --confirm=APPLY-MI_PRO (ApplyGuard).
 *   --apply            commit (default dry-run). On a DB that is not mipro_test*: FIRST a BackupService backup + its
 *                      restore test (refused when it fails — review of 6530b48, MEDIUM 5).
 *   --backup-verified  a backup of the SAME DB just taken and restore-tested by the batch runner (backup_runs:
 *                      restore_verified = 1, same SHA-256) — reused instead of a second dump.
 *   --archive-manual   also archive rows entered by hand (otherwise the import is refused when the order has any).
 *   --report-dir       where the before → after report goes (default docs/reports). The report
 *                      import_horus_<db>_<wo>_<dryrun|apply>.md is written on every DB that is not mipro_test*, and on a
 *                      test DB only when --report-dir is given.
 * Needs migrations 011 (archive tables) and 015 (trench-row source columns).
 * Exit 0 = done (dry-run or applied), 1 = refused / failed (nothing changed).
 */

$root = dirname(__DIR__);
require_once $root . '/src/bootstrap.php';

use MiPro\ApplyGuard;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\HorusReviewImporter;
use MiPro\TrenchCalcEngine;

$opts = [];
foreach (array_slice($argv ?? [], 1) as $a) {
    if (preg_match('/^--([a-z\-]+)(?:=(.*))?$/s', (string)$a, $m) !== 1) {
        fwrite(STDERR, "REFUSED: unknown argument «{$a}».\n");
        exit(1);
    }
    $opts[$m[1]] = $m[2] ?? true;
}
foreach (array_keys($opts) as $k) {
    if (!in_array($k, ['file', 'wo', 'db', 'apply', 'confirm', 'archive-manual', 'backup-verified', 'report-dir'], true)) {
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
// the live guard comes before anything else (no file read, no connection)
$refusal = ApplyGuard::refusal($db, $apply, is_string($opts['confirm'] ?? null) ? $opts['confirm'] : '');
if ($refusal !== null) {
    fwrite(STDERR, $refusal . "\n");
    exit(1);
}
$file = isset($opts['file']) && is_string($opts['file']) ? $opts['file'] : '';
$wo = isset($opts['wo']) && is_string($opts['wo']) ? trim($opts['wo']) : '';
if ($file === '' || $wo === '' || preg_match('/^[A-Za-z0-9_\-]+$/', $wo) !== 1) {
    fwrite(STDERR, "Usage: php scripts/import_horus_review.php --file=<review.json> --wo=<wo_number> [--db=mipro_test] [--apply] [--confirm=APPLY-MI_PRO] [--archive-manual] [--backup-verified=<file>] [--report-dir=<dir>]\n");
    exit(1);
}
if (!is_file($file)) {
    fwrite(STDERR, "REFUSED: file not found: {$file}\n");
    exit(1);
}
$reportDir = isset($opts['report-dir']) && is_string($opts['report-dir']) ? rtrim($opts['report-dir'], '\\/') : null;
$writeReport = $reportDir !== null || !ApplyGuard::isTestDb($db);
$reportDir ??= $root . '/docs/reports';

$backup = null;
try {
    $review = HorusReviewImporter::decode((string)file_get_contents($file));
    $fileSha = (string)hash_file('sha256', $file);
    $config['db']['name'] = $db;
    $pdo = Database::connect($config['db']);
    if (ApplyGuard::needsBackup($db, $apply)) {
        $backup = ApplyGuard::backupBeforeApply($pdo, $config['db'], $root, "import_horus_review wo={$wo}",
            is_string($opts['backup-verified'] ?? null) ? $opts['backup-verified'] : null);
        echo 'BACKUP ' . ($backup['reused'] ? 'reused (verified by the batch runner)' : 'taken + restore-tested') . ": {$backup['file']} sha256={$backup['sha256']}\n";
    }
    $catalog = new CatalogRepository($pdo);
    $importer = new HorusReviewImporter($pdo, new TrenchCalcEngine($pdo, $catalog, new BoqRepository($pdo)), $root);
    $report = $importer->run($review, $wo, $apply, isset($opts['archive-manual']), null, $fileSha);
} catch (Throwable $e) {
    fwrite(STDERR, 'REFUSED (nothing changed): ' . $e->getMessage() . "\n");
    exit(1);
}

$table = HorusReviewImporter::formatReport($report);
echo $table . "\n\n";
$r = $report['result'];
$summary = ($apply ? 'APPLIED' : 'DRY-RUN (rolled back)') . " segment review import on DB={$db} wo={$wo} order={$report['order_id']} rev={$report['revision']}:"
    . ' archived=' . count($r['archived']) . " inserted_a={$r['inserted_a']} inserted_b={$r['inserted_b']} updated={$r['updated']} unchanged={$r['unchanged']}"
    . ' recalculated=' . ($r['recalculated'] ? 1 : 0) . " changes={$report['changes']}"
    . ' documents_unmatched=' . count($report['documents']['unmatched']) . ' user_excluded=' . count($r['user_excluded']);
if ($writeReport) {
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    $out = $reportDir . '/import_horus_' . ApplyGuard::fileTag($db) . '_' . $wo . '_' . ($apply ? 'apply' : 'dryrun') . '.md';
    $L = [
        '# استيراد مراجعة مقاطع الكروكي — أمر ' . $wo . ' — ' . ($apply ? 'تطبيق' : 'dry-run'),
        '',
        '- القاعدة: `' . $db . '` — ' . date('Y-m-d H:i'),
        '- الملف: `' . basename($file) . '` (SHA-256 `' . $fileSha . '`) — schema ' . HorusReviewImporter::SCHEMA . ' rev ' . $report['revision'],
        '- النسخة الاحتياطية قبل التطبيق: ' . ($backup === null ? ($apply ? 'مش مطلوبة (قاعدة اختبار mipro_test*)' : 'مش مطلوبة (dry-run: ولا حاجة اتغيرت)')
            : '`' . $backup['file'] . '` (SHA-256 `' . $backup['sha256'] . '`) — ' . ($backup['reused'] ? 'نسخة الدفعة (متحقق منها)' : 'اتعملت دلوقتي') . ' — ' . $backup['report']),
        '- سطر النتيجة: `' . $summary . '`',
        '',
        $table,
        '',
    ];
    file_put_contents($out, implode("\n", $L) . "\n");
}
echo $summary . "\n";
if ($writeReport) {
    echo 'report: ' . $out . "\n";
}
exit(0);
