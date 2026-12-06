<?php
declare(strict_types=1);

/**
 * MI PRO — pre-apply check run by tests/run_tests.ps1 on the throw-away DB `mipro_preapply` (restored from the
 * byte-exact pre-apply dump of Phase 1 step 9, then 007 → import_olap → 009 → 010 → 005 → 008 — exactly the state
 * live mi_pro was in when 011 ran there):
 *  1. `011 --dry-run` exits 0 and changes NOTHING persistent (checksums of every table it can touch, no archive table
 *     left behind — the dry-run archives into session TEMPORARY tables);
 *  2. it plans the real changes (answers / duplicate rows / trench rows > 0) and writes the dry-run report.
 * The result is written to storage/logs/m011_dryrun_check.json (Suite AC compares its report with the recorded live
 * apply report docs/reports/migration011_mi_pro_apply.md).
 * Exit 0 = pass, 1 = fail (run_tests.ps1 stops the pipeline).
 */

$root = dirname(__DIR__);
$phpBin = PHP_BINARY;
require_once __DIR__ . '/TestEnv.php';
require_once $root . '/src/bootstrap.php';

use MiPro\Database;

$config = require $root . '/config/config.php';
mipro_test_guard($config['db'], true); // never the live DB (mipro_preapply in the pipeline)
$pdo = Database::connect($config['db']);

$tables = ['wo_boq_items', 'wo_site_answers', 'wo_trench_rows', 'wo_warnings', 'audit_events', 'work_orders', 'contract_items', 'site_questions'];
$sig = static function () use ($pdo, $tables): array {
    $out = [];
    foreach ($pdo->query('CHECKSUM TABLE ' . implode(', ', $tables) . ' EXTENDED')->fetchAll(PDO::FETCH_NUM) as $row) {
        $out[(string)$row[0]] = (string)$row[1];
    }
    $out['archive_tables'] = implode(',', $pdo->query("SHOW TABLES LIKE 'wo\\_%\\_archive'")->fetchAll(PDO::FETCH_COLUMN));
    return $out;
};

$report = $root . '/docs/reports/migration011_' . preg_replace('/[^A-Za-z0-9_]+/', '_', (string)$config['db']['name']) . '_dryrun.md';
$started = time();
$before = $sig();
$lines = [];
$code = 0;
exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($root . '/database/migrations/011_site_answer_rows.php') . ' --dry-run 2>&1', $lines, $code);
$after = $sig();
$summary = '';
foreach ($lines as $l) {
    if (str_starts_with($l, 'DRY-RUN')) {
        $summary = $l;
    }
}
preg_match_all('/([a-z_]+)=(\d+)/', $summary, $mm, PREG_SET_ORDER);
$planned = [];
foreach ($mm as $m) {
    $planned[$m[1]] = (int)$m[2];
}
$changedTables = array_keys(array_diff_assoc($after, $before));
$checks = [
    'exit_0'                  => $code === 0,
    'nothing_persistent'      => $changedTables === [],
    'no_archive_table_left'   => $before['archive_tables'] === '' ? $after['archive_tables'] === '' : true,
    'plans_answers'           => ($planned['answers_moved'] ?? 0) > 0,
    'plans_duplicate_archive' => ($planned['boq_archived'] ?? 0) > 0,
    'plans_trench_archive'    => ($planned['trench_archived'] ?? 0) > 0,
    'report_written'          => is_file($report) && filemtime($report) >= $started - 1 && str_contains((string)file_get_contents($report), 'dry-run'),
];
$pass = !in_array(false, $checks, true);
$result = ['pass' => $pass, 'checks' => $checks, 'changed_tables' => $changedTables, 'planned' => $planned, 'summary' => $summary,
    'archive_tables_before' => $before['archive_tables'], 'at' => date('c')];
@mkdir($root . '/storage/logs', 0775, true);
file_put_contents($root . '/storage/logs/m011_dryrun_check.json', json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
echo implode("\n", $lines) . "\n";
echo ($pass ? 'PASS' : 'FAIL') . ' [011 dry-run on the pre-011 state]: ' . json_encode($checks) . ($changedTables !== [] ? ' changed: ' . implode(',', $changedTables) : '') . "\n";
exit($pass ? 0 : 1);
