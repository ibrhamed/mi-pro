<?php
declare(strict_types=1);

/**
 * MI PRO Migration 045 — the curbs flag of a trench row (golden exam 2026-12-09, R-11).
 *
 * The 23 approved 2021 certificates bill curbs 306020012 only on a tile row whose curbs flag is set (mq-cert-verify
 * engine/rules.py:188-190 — `curbs in (True, "نعم")`); R-11 billed them on every tile row (9 orders, +210 SAR extra in
 * the exam). TrenchCalcEngine now bills them only when the row's flag is set (TrenchCalcEngine::curbsBilled).
 *
 *  1. Schema: wo_trench_rows.curbs TINYINT(1) NOT NULL DEFAULT 0 (a new row without the flag = no curbs). DDL
 *     auto-commits: --dry-run only lists it.
 *  2. Data (once, audit event data.migration_045): every EXISTING row R-11 bills curbs on today (tile type set and
 *     tile width > 0 or layer «بلاط») gets curbs = 1 — the open orders keep their curbs until a person or a source says
 *     otherwise. No BOQ line and no money changes (the engine computes the same 306020012 on every order).
 *
 * Re-run: state=already (nothing written). --dry-run: the data step is applied, measured and rolled back (needs the
 * column: on a database without it the count is reported only). Writes docs/reports/migration045_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/045_trench_curbs_flag.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M045_EVENT = 'data.migration_045';
const M045_BILLED_TODAY = "tile_type <> '' AND (tile_width > 0 OR street_layer = 'بلاط')";

foreach (['wo_trench_rows', 'audit_events'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

$t0 = microtime(true);
$hasColumn = (bool)$pdo->query("SHOW COLUMNS FROM wo_trench_rows LIKE 'curbs'")->fetch();
$ddl = $hasColumn ? null : "ALTER TABLE wo_trench_rows ADD COLUMN curbs TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'R-11 bills curbs 306020012 on this tile row (migration 045)' AFTER tile_type";
$done = (int)$pdo->query('SELECT COUNT(*) FROM audit_events WHERE event_type = ' . $pdo->quote(M045_EVENT))->fetchColumn() > 0;
$toFlag = (int)$pdo->query('SELECT COUNT(*) FROM wo_trench_rows WHERE ' . M045_BILLED_TODAY)->fetchColumn();
$byOrder = $pdo->query('SELECT work_order_id, COUNT(*) n FROM wo_trench_rows WHERE ' . M045_BILLED_TODAY . ' GROUP BY work_order_id ORDER BY work_order_id')->fetchAll(PDO::FETCH_KEY_PAIR);
$flagged = 0;

try {
    if ($ddl !== null) {
        if ($dryRun) {
            echo 'PLANNED (dry-run: not run — DDL auto-commits): ' . $ddl . "\n";
        } else {
            echo 'RUN: ' . $ddl . "\n";
            $pdo->exec($ddl);
            $hasColumn = true;
        }
    }
    if ($hasColumn && !$done) {
        $pdo->beginTransaction();
        $flagged = $pdo->exec('UPDATE wo_trench_rows SET curbs = 1 WHERE ' . M045_BILLED_TODAY);
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        (new AuditLogger($pdo))->log(null, M045_EVENT, $ownerId > 0 ? $ownerId : null, 'system', null,
            ['column' => 'wo_trench_rows.curbs', 'rows_flagged' => $flagged, 'orders' => array_map('intval', array_keys($byOrder))],
            'migration 045: علامة البردورات لكل صف حفر — R-11 بيحسب 306020012 على الصف المعلَّم بس (الشهادات المعتمدة)؛ الصفوف الموجودة اللي كانت بتتحسب اتعلّمت، ومفيش فلوس اتغيرت');
        $dryRun ? $pdo->rollBack() : $pdo->commit();
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 045 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$seconds = round(microtime(true) - $t0, 1);
$state = ($ddl !== null || ($hasColumn && !$done)) ? 'before' : 'already';
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration045', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 045 — علامة البردورات لكل صف حفر (R-11)';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (البيانات اتطبقت واتقاست واترجعت؛ الـ DDL ما اتنفذش)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- المصدر: امتحان الحزم الذهبية (23 شهادة معتمدة 2021): البردورات 306020012 بتتحسب على صف البلاط المعلَّم بس (mq-cert-verify engine/rules.py:188-190).';
    $L[] = '- مفيش بند مقايسة ولا فلوس اتغيرت: الصفوف اللي R-11 كان بيحسب عليها البردورات اتعلّمت، فالمحرك بيطلّع نفس الكمية.';
    $L[] = '';
    $L[] = '| البند | النتيجة |';
    $L[] = '|---|---|';
    $L[] = '| العمود `wo_trench_rows.curbs` | ' . ($ddl === null ? 'موجود من قبل' : ($dryRun ? 'مخطط (ما اتنفذش)' : 'اتضاف')) . ' |';
    $L[] = '| صفوف بلاط عليها بردورات النهارده | ' . $toFlag . ' |';
    $L[] = '| صفوف اتعلّمت curbs = 1 | ' . ($done ? 'متطبقة من قبل' : $flagged) . ' |';
    $L[] = '';
    $L[] = '| الأمر (id) | صفوف اتعلّمت |';
    $L[] = '|---|---|';
    foreach ($byOrder as $wo => $n) {
        $L[] = "| {$wo} | {$n} |";
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN' : 'APPLIED') . " MIGRATION 045 on DB={$dbName}: state={$state} column=" . ($ddl === null ? 'present' : ($dryRun ? 'planned' : 'added'))
    . " tile_rows_billed_today={$toFlag} flagged=" . ($done ? 'already' : $flagged) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
