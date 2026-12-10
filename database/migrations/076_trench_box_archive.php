<?php
declare(strict_types=1);

/**
 * MI PRO Migration 076 — the archive table of the joint boxes «مربع اللحام» (batch 21).
 *
 * Batch 21 lets the excavation frame add / edit / archive a joint box (wo_trench_boxes, migration 074). Removing a box is
 * an ARCHIVE (CLAUDE.md «البيانات القديمة الغلط تتأرشف وما تتمسحش», RN-043 §3): RowArchive copies the full row into
 * wo_trench_boxes_archive first (RowArchive::BOX_TABLES; same columns as every archive table + box_type / source_ref).
 * Without this table TrenchCalcEngine::archiveTrenchBox refuses and nothing is removed.
 *
 * Schema only: one new table (CREATE TABLE IF NOT EXISTS). No order, no BOQ line, no box, no money. Refused when
 * wo_trench_boxes is not there (migration 074 first). --dry-run creates nothing (it lists the DDL it would run).
 * Idempotent: a re-run finds the table, changed=0, nothing written, no event; one audit data.migration_076 when created.
 * Writes docs/reports/migration076_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/076_trench_box_archive.php --dry-run|--apply
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\RowArchive;

$argvList = $argv ?? [];
$dryRun = in_array('--dry-run', $argvList, true);
if ($dryRun === in_array('--apply', $argvList, true)) {
    fwrite(STDERR, "Usage: php database/migrations/076_trench_box_archive.php --dry-run|--apply\n");
    exit(1);
}
$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dbName = (string)$config['db']['name'];

if (!(bool)$pdo->query("SHOW TABLES LIKE 'wo_trench_boxes'")->fetchColumn()) {
    fwrite(STDERR, "REFUSED: table wo_trench_boxes missing — apply migration 074 first. Nothing written.\n");
    exit(1);
}

$ddl = RowArchive::schemaPlan($pdo, false, RowArchive::BOX_TABLES);
$changed = 0;
try {
    if (!$dryRun) {
        foreach ($ddl as $q) {
            $pdo->exec($q); // DDL: implicit commit — one CREATE TABLE IF NOT EXISTS, nothing else
            $changed++;
        }
        if ($changed > 0) {
            $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
            (new AuditLogger($pdo))->log(null, 'data.migration_076', $ownerId > 0 ? $ownerId : null, 'system', null,
                ['tables_created' => array_values(RowArchive::BOX_TABLES)],
                'migration 076: جدول أرشيف مربعات اللحام wo_trench_boxes_archive (الأرشفة من فريم الحفريات بدل المسح)');
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'MIGRATION 076 FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}

$state = $ddl === [] ? 'already' : 'before';
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration076', $dbName, $dryRun);
if ($changed > 0 || $dryRun || !is_file($reportFile)) {
    $L = ['# Migration 076 — جدول أرشيف مربعات اللحام', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (ولا حاجة اتعملت)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- جدول جديد بس (`wo_trench_boxes_archive`). ولا أمر، ولا بند، ولا مربع، ولا فلوس.',
        '- الحالة: ' . ($state === 'already' ? 'الجدول موجود من قبل — ولا حاجة اتغيرت' : ($dryRun ? 'الجدول هيتعمل في التطبيق' : 'الجدول اتعمل')) . '.', ''];
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}
echo ($dryRun ? 'DRY-RUN' : 'APPLIED') . " migration 076 DB={$dbName}: state={$state} changed={$changed} changed_orders=0\n";
echo 'report: ' . $reportFile . "\n";
exit(0);
