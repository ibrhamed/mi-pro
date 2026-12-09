<?php
declare(strict_types=1);

/**
 * MI PRO Migration 015 — RN-023 / RN-031: where a trench row came from (schema only, no data change).
 *
 *  wo_trench_rows gets nullable source columns so a segment imported from a sketch-segment review file
 *  (scripts/import_horus_review.php, HorusReviewImporter) is ONE row of the existing trench table — no second table:
 *   - source_ref      VARCHAR(190) NULL  e.g. «horus:rev2455:<entity id>» (+ «#not-ready» when the file was not ready
 *                                         for the engineering review)
 *   - confidence_tier CHAR(1)      NULL  A «جاهز» (counted) / B «بضغطة» (counted only after the user includes it)
 *   - ext_key         VARCHAR(64)  NULL  stable source key, UNIQUE (work_order_id, ext_key) → a new revision updates
 *                                         the same row
 *   - mv_size / lv_size VARCHAR(20) NULL cable sizes of the segment
 *   - calc_excluded   TINYINT(1) NOT NULL DEFAULT 0  1 = the row counts in no quantity (TrenchCalcEngine::accumulate,
 *                                         calculateAndSyncBoq, RulesEngine checks, derived_from)
 *   - from_ref / to_ref VARCHAR(64) NULL the segment endpoints exactly as the source file names them (RN-038:
 *                                         «S/45147», «منتهٍ بلا معدة», '' kept as '') — for the network of ends later
 *   - from_kind / to_kind VARCHAR(20) NULL type of each endpoint (RN-041 §4): cabinet | substation | rmu | joint |
 *                                         subscriber_connected | subscriber_unconnected | source | unknown (checked in
 *                                         PHP, TrenchCalcEngine::END_KINDS); NULL = nothing known
 *  Existing rows: all NULL / 0 → unchanged behaviour. The archive (wo_trench_rows_archive, migration 011) keeps the
 *  whole row as row_json, so the new columns are archived with it. Review of 6530b48 (MEDIUM 1): the archive also gets
 *  ext_key VARCHAR(64) NULL + KEY (work_order_id, ext_key) — RowArchive fills it — so the importer finds a segment the
 *  USER archived (archived_by set, migration not «import_horus») by its key and never imports it back. Only when the
 *  archive table exists (migration 011); every statement conditional (idempotent).
 *
 * DDL auto-commits in MySQL: --dry-run prints the planned statements and runs nothing (the code works without the
 * columns: TrenchCalcEngine::hasSourceColumns). Idempotent: a second run changes nothing.
 * Writes docs/reports/migration015_<db>_<dryrun|apply>.md.
 * Run order: after 014 (tests/run_tests.ps1 $pendingSteps).
 * Usage: php database/migrations/015_trench_row_source.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

if (!(bool)$pdo->query("SHOW TABLES LIKE 'wo_trench_rows'")->fetchColumn()) {
    fwrite(STDERR, "Table wo_trench_rows missing — apply the base schema first.\n");
    exit(1);
}
$t0 = microtime(true);

$cols = array_column($pdo->query('SHOW COLUMNS FROM wo_trench_rows')->fetchAll(PDO::FETCH_ASSOC), 'Field');
$plan = [
    'source_ref'      => "ADD COLUMN source_ref VARCHAR(190) NULL DEFAULT NULL COMMENT 'where the row came from, e.g. horus:rev2455:<entity id> (migration 015)' AFTER notes",
    'confidence_tier' => "ADD COLUMN confidence_tier CHAR(1) NULL DEFAULT NULL COMMENT 'A = ready (counted) / B = one click (counted after the user includes it)' AFTER source_ref",
    'ext_key'         => "ADD COLUMN ext_key VARCHAR(64) NULL DEFAULT NULL COMMENT 'stable source key of the row on the order (migration 015)' AFTER confidence_tier",
    'mv_size'         => "ADD COLUMN mv_size VARCHAR(20) NULL DEFAULT NULL COMMENT 'MV cable size of the segment' AFTER ext_key",
    'lv_size'         => "ADD COLUMN lv_size VARCHAR(20) NULL DEFAULT NULL COMMENT 'LV cable size of the segment' AFTER mv_size",
    'calc_excluded'   => "ADD COLUMN calc_excluded TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = counted in no quantity until the user includes it (migration 015)' AFTER lv_size",
    'from_ref'        => "ADD COLUMN from_ref VARCHAR(64) NULL DEFAULT NULL COMMENT 'segment start as the source file names it, verbatim (RN-038)' AFTER calc_excluded",
    'to_ref'          => "ADD COLUMN to_ref VARCHAR(64) NULL DEFAULT NULL COMMENT 'segment end as the source file names it, verbatim (RN-038)' AFTER from_ref",
    'from_kind'       => "ADD COLUMN from_kind VARCHAR(20) NULL DEFAULT NULL COMMENT 'type of the segment start (RN-038 / RN-041): cabinet, substation, rmu, joint, subscriber_connected, subscriber_unconnected, source, unknown' AFTER to_ref",
    'to_kind'         => "ADD COLUMN to_kind VARCHAR(20) NULL DEFAULT NULL COMMENT 'type of the segment end (RN-038 / RN-041), same values as from_kind' AFTER from_kind",
];
$ddl = [];
foreach ($plan as $col => $clause) {
    if (!in_array($col, $cols, true)) {
        $ddl[] = 'ALTER TABLE wo_trench_rows ' . $clause;
    }
}
$hasIndex = (bool)$pdo->query("SHOW INDEX FROM wo_trench_rows WHERE Key_name = 'uq_wo_trench_ext'")->fetch();
if (!$hasIndex) {
    $ddl[] = 'ALTER TABLE wo_trench_rows ADD UNIQUE KEY uq_wo_trench_ext (work_order_id, ext_key)';
}
// review of 6530b48 (MEDIUM 1): the archive's ext_key (queryable + indexed) — only when the archive table exists (011)
$archiveNote = 'جدول الأرشيف wo_trench_rows_archive مش موجود (migration 011 لسه): عمود ext_key بتاعه هيتضاف لما تتطبق 011 وتتعاد 015.';
if ((bool)$pdo->query("SHOW TABLES LIKE 'wo_trench_rows_archive'")->fetchColumn()) {
    $archiveNote = '';
    $archCols = array_column($pdo->query('SHOW COLUMNS FROM wo_trench_rows_archive')->fetchAll(PDO::FETCH_ASSOC), 'Field');
    if (!in_array('ext_key', $archCols, true)) {
        $ddl[] = "ALTER TABLE wo_trench_rows_archive ADD COLUMN ext_key VARCHAR(64) NULL DEFAULT NULL COMMENT 'ext_key of the archived trench row (migration 015, review 6530b48 M1)' AFTER length_m";
    }
    if (!(bool)$pdo->query("SHOW INDEX FROM wo_trench_rows_archive WHERE Key_name = 'idx_wo_trench_rows_archive_ext'")->fetch()) {
        $ddl[] = 'ALTER TABLE wo_trench_rows_archive ADD KEY idx_wo_trench_rows_archive_ext (work_order_id, ext_key)';
    }
}

$ran = 0;
try {
    foreach ($ddl as $q) {
        if ($dryRun) {
            echo 'PLANNED (dry-run: not run — DDL auto-commits): ' . $q . "\n";
        } else {
            echo 'RUN: ' . $q . "\n";
            $pdo->exec($q);
            $ran++;
        }
    }
    if ($ran > 0) {
        (new AuditLogger($pdo))->log(null, 'data.migration_015', null, 'system', null,
            ['ddl_run' => $ran, 'columns' => array_keys($plan), 'unique_key' => 'uq_wo_trench_ext (work_order_id, ext_key)', 'archive' => 'wo_trench_rows_archive.ext_key + idx_wo_trench_rows_archive_ext'],
            'RN-031: أعمدة مصدر صف الحفر (source_ref / confidence_tier / ext_key / mv_size / lv_size / calc_excluded / from_ref / to_ref / from_kind / to_kind) — مخطط بس، مفيش بيانات اتغيرت');
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'MIGRATION 015 FAILED after ' . $ran . ' statement(s): ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);
$rowCount = (int)$pdo->query('SELECT COUNT(*) FROM wo_trench_rows')->fetchColumn();

// ---- markdown report
$L = [];
$L[] = '# Migration 015 — أعمدة مصدر صف الحفر (RN-023 / RN-031)';
$L[] = '';
$L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (مخطط بس، ما اتنفذش — الـ DDL بيعمل commit لوحده)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
$L[] = '- مخطط بس: صفوف `wo_trench_rows` الموجودة (' . $rowCount . ' صف) فضلت زي ما هي (الأعمدة الجديدة NULL / 0). الأرشيف بيحفظ الصف كله في row_json، وكمان عمود ext_key + فهرس (الأمر، ext_key) عشان المستورد يعرف المقطع اللي المستخدم أرشفه.';
if ($archiveNote !== '') {
    $L[] = '- ' . $archiveNote;
}
$L[] = '';
$L[] = '| البند | العدد |';
$L[] = '|---|---|';
$L[] = '| أوامر DDL ' . ($dryRun ? 'مخططة' : 'اتنفذت') . ' | ' . ($dryRun ? count($ddl) : $ran) . ' |';
$L[] = '';
if ($ddl === []) {
    $L[] = 'لا شيء — الأعمدة والفهرس موجودين.';
} else {
    foreach ($ddl as $q) {
        $L[] = '- `' . $q . '`';
    }
}
$L[] = '';
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration015', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
file_put_contents($reportFile, implode("\n", $L) . "\n");

if ($dryRun) {
    echo 'DRY-RUN (nothing run) MIGRATION 015 on DB=' . $dbName . ': planned=' . count($ddl) . " ({$seconds}s)\n";
} else {
    echo "APPLIED MIGRATION 015 on DB={$dbName}: changed={$ran} ({$seconds}s)\n";
}
echo 'report: ' . $reportFile . "\n";
