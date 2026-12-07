<?php
declare(strict_types=1);

/**
 * MI PRO — aligns the day-dependent rule findings of the test clone with TODAY before the idempotency re-runs of
 * tests/run_tests.ps1 (step 2d). Some findings carry a day count (D-14 «مرّ N يوماً منذ تاريخ التسليم»), so warnings
 * stored on live on an earlier calendar day differ from a re-evaluation today — a migration re-run that re-evaluates the
 * rules (011, 013) would then report «rules_changed» for calendar drift, not for a change it made.
 * Re-evaluates the rules of every BOQ order (same scope as migrations 011 / 013); an order whose findings come out the
 * same keeps its stored rows (savepoint, as in 011). Test DBs only (TestEnv: mipro_test), never the live DB.
 *
 * Usage: php tests/RefreshClockRules.php      Exit 0 = done, 1 = error / refused.
 */

$root = dirname(__DIR__);
require_once __DIR__ . '/TestEnv.php';
require_once $root . '/src/bootstrap.php';

use MiPro\Database;
use MiPro\RulesEngine;

$config = require $root . '/config/config.php';
if ((string)$config['db']['name'] !== MIPRO_TEST_DB) {
    fwrite(STDERR, "ABORT: only the isolated '" . MIPRO_TEST_DB . "' database, not '" . $config['db']['name'] . "'.\n");
    exit(1);
}
try {
    $pdo = Database::connect($config['db']);
    $rules = new RulesEngine($pdo);
    $sig = static function (int $id) use ($pdo): string {
        $w = $pdo->prepare('SELECT rule_code, severity, title, message FROM wo_warnings WHERE work_order_id = :id ORDER BY rule_code, severity, title, message');
        $w->execute([':id' => $id]);
        $s = $pdo->prepare('SELECT readiness_score FROM work_orders WHERE id = :id');
        $s->execute([':id' => $id]);
        return md5(json_encode([$w->fetchAll(PDO::FETCH_NUM), (string)$s->fetchColumn()], JSON_UNESCAPED_UNICODE));
    };
    $scope = array_map('intval', $pdo->query("SELECT id FROM work_orders WHERE deleted_at IS NULL AND operational_stage <> 'olap_header' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    $changed = 0;
    $pdo->beginTransaction();
    foreach ($scope as $id) {
        $w0 = $sig($id);
        $pdo->exec('SAVEPOINT clock_rules');
        $rules->evaluate($id);
        if ($sig($id) === $w0) {
            $pdo->exec('ROLLBACK TO SAVEPOINT clock_rules');
        } else {
            $pdo->exec('RELEASE SAVEPOINT clock_rules');
            $changed++;
        }
    }
    $pdo->commit();
    echo 'CLOCK RULES on DB=' . MIPRO_TEST_DB . ' (' . date('Y-m-d H:i T') . '): orders=' . count($scope) . " refreshed={$changed}\n";
    exit(0);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'CLOCK RULES ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
