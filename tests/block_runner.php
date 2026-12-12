<?php
declare(strict_types=1);

/**
 * MI PRO — runs marked blocks of tests\EngineeringTestSuite.php («// @@SUITE-<name>-BEGIN … END») on their own, for the fast
 * layer (tests\run_fast.ps1). NOT the full run and never a deploy gate: a block that needs variables of an earlier suite
 * fails here (its «Undefined variable» warning fails the run) and is only proven by tests\run_tests.ps1.
 *
 * Usage: php tests/block_runner.php <name>[,<name>...]   |   --list
 * Environment (set by run_fast.ps1): MIPRO_DB_NAME = mipro_test_fast*, MIPRO_TEST_BASE_URL (its own test server),
 * MIPRO_UPLOADS_DIR, MIPRO_BACKUP_DIR, MIPRO_RUN_TMP (the generated script goes there).
 */

$suite = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/EngineeringTestSuite.php'));
preg_match_all('/^\s*\/\/ @@SUITE-([A-Z0-9-]+)-BEGIN\n(.*?)^\s*\/\/ @@SUITE-\1-END/ms', $suite, $m, PREG_SET_ORDER);
$blocks = [];
foreach ($m as $b) {
    $blocks[$b[1]] = $b[2];
}
if (($argv[1] ?? '') === '--list') {
    echo implode(' ', array_keys($blocks)), "\n";
    exit(0);
}
$names = array_values(array_filter(array_map('trim', explode(',', (string)($argv[1] ?? '')))));
// «B31» = B31 and B31-A2, B31-D … in suite order
$picked = [];
foreach ($names as $n) {
    $hit = array_filter(array_keys($blocks), static fn(string $k): bool => strcasecmp($k, $n) === 0 || stripos($k, $n . '-') === 0);
    if ($hit === []) {
        echo "FAIL: no marked block «{$n}» in EngineeringTestSuite.php (marked: " . implode(' ', array_keys($blocks)) . ")\n";
        exit(1);
    }
    $picked = array_values(array_unique(array_merge($picked, array_values($hit))));
}
if ($picked === []) {
    echo "Usage: php tests/block_runner.php <name>[,<name>...] | --list\n";
    exit(2);
}
$db = (string)getenv('MIPRO_DB_NAME');
if (preg_match('/\Amipro_test_fast[a-z0-9_]*\z/', $db) !== 1) {
    echo "FAIL: blocks run only on a mipro_test_fast* database (got «{$db}») — use tests\\run_fast.ps1\n";
    exit(2);
}
$body = '';
foreach ($picked as $n) {
    // a block that names the full run's database would touch it (and someone else's run): not here
    if (preg_match('/MIPRO_TEST_DB|[\'"=]mipro_test[\'"\s]/', $blocks[$n]) === 1) {
        echo "FAIL: block {$n} names the mipro_test database itself - run it with tests\\run_tests.ps1\n";
        exit(1);
    }
    $body .= "\necho \"--- block {$n}\\n\";\n" . $blocks[$n];
}

// the prelude is cut from the suite itself: its top-level functions, its class loading and «use» lines
preg_match_all('/^function \w+\(.*?^\}\n/ms', $suite, $fns);
$from = strpos($suite, '// Load MI PRO core classes');
$to = strpos($suite, '$config = require', (int)$from);
if ($from === false || $to === false || $fns[0] === []) {
    echo "FAIL: cannot cut the prelude out of EngineeringTestSuite.php\n";
    exit(1);
}
$q = static fn(string $s): string => var_export($s, true);
$code = "<?php\ndeclare(strict_types=1);\n"
    . '$root = ' . $q(dirname(__DIR__)) . ";\n\$phpBin = " . $q(PHP_BINARY) . ";\n"
    . 'require_once ' . $q(__DIR__ . '/TestEnv.php') . ";\n"
    . implode("\n", $fns[0])
    . substr($suite, $from, $to - $from)
    . <<<'PHP'
$config = require $root . '/config/config.php';
if (preg_match('/\Amipro_test_fast[a-z0-9_]*\z/', (string)$config['db']['name']) !== 1) { echo "FAIL: config is not on mipro_test_fast\n"; exit(2); }
$baseUrl = rtrim((string)getenv('MIPRO_TEST_BASE_URL'), '/');
if ($baseUrl === '' || str_contains($baseUrl, ':8085')) { echo "FAIL: MIPRO_TEST_BASE_URL must be the fast test server\n"; exit(2); }
mipro_test_uploads_dir();
$pdo = \MiPro\Database::connect($config['db']);
$adminId = (int)$pdo->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn();
$woRepo = new \MiPro\WorkOrderRepository($pdo);
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    if ((error_reporting() & $no) !== 0) { // not an @-silenced call
        echo "FAIL: block does not run alone or has an error — {$msg} (line {$line})\n";
        $GLOBALS['miproContinueFails'] = ($GLOBALS['miproContinueFails'] ?? 0) + 1;
    }
    return false;
});
PHP
    . str_replace('__DIR__', $q(__DIR__), $body)
    . "\nexit((int)(\$GLOBALS['miproContinueFails'] ?? 0) > 0 ? 1 : 0);\n";

$dir = (string)getenv('MIPRO_RUN_TMP') ?: sys_get_temp_dir();
$script = $dir . DIRECTORY_SEPARATOR . 'mipro_blocks_' . getmypid() . '.php';
file_put_contents($script, $code);
$rc = 1;
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $rc);
if ($rc !== 0) {
    echo "(generated script: {$script})\n";
}
exit($rc);
