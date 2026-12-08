<?php
declare(strict_types=1);

/**
 * MI PRO — read-only data signature of one test database, used by tests/run_tests.ps1 to prove that every Phase 1
 * migration re-run on the applied state (the clone of live in `mipro_test`) changes no data.
 *
 * Prints ONE JSON object sorted by table name: { "<table>": "<rows>:<CHECKSUM TABLE … EXTENDED>" } for every base
 * table. Any data difference changes the checksum. Read-only (SELECT COUNT / CHECKSUM TABLE only).
 * Only the isolated test DBs are accepted (TestEnv: mipro_test, mipro_preapply) — never the live DB.
 *
 * Usage: php tests/TableChecksums.php <db>     Exit 0 = printed, 1 = error.
 */

$root = dirname(__DIR__);
require_once __DIR__ . '/TestEnv.php';

$db = (string)($argv[1] ?? '');
if (!preg_match('/^[A-Za-z0-9_]+$/', $db)) {
    fwrite(STDERR, "Usage: php tests/TableChecksums.php <db>\n");
    exit(1);
}
if (!in_array($db, [MIPRO_TEST_DB, MIPRO_PREAPPLY_DB, MIPRO_LIVESTATE_DB], true)) {
    fwrite(STDERR, "ABORT: checksums only for '" . MIPRO_TEST_DB . "' / '" . MIPRO_PREAPPLY_DB . "' / '" . MIPRO_LIVESTATE_DB . "', not '{$db}'.\n");
    exit(1);
}
$config = require $root . '/config/config.php';
$c = $config['db'];
try {
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'], $c['port'], $db, $c['charset']), $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
    $sig = [];
    foreach ($tables as $t) {
        $q = '`' . str_replace('`', '``', (string)$t) . '`';
        $n = (int)$pdo->query('SELECT COUNT(*) FROM ' . $q)->fetchColumn();
        $sig[(string)$t] = $n . ':' . (string)$pdo->query('CHECKSUM TABLE ' . $q . ' EXTENDED')->fetch(PDO::FETCH_NUM)[1];
    }
    ksort($sig, SORT_STRING);
    echo json_encode((object)$sig, JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'CHECKSUMS ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
