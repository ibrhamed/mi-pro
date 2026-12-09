<?php
declare(strict_types=1);

/**
 * MI PRO — team qty: prints the sketch-reading checks (SketchChecks V-48..V-52) of the verification orders, read only.
 *   MIPRO_DB_NAME=mipro_test_<x> php tests/team/qty_orders.php [wo_number …]
 * Default orders: 262089911 (172), 252065378 (74), 252107706 (173), 242139214. Refuses any non mipro_test_* database.
 * Also prints the contractor / consultant totals of each order before and after the checks (the checks write nothing).
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\Database;
use MiPro\SketchChecks;

$config = require $root . '/config/config.php';
$dbName = (string)$config['db']['name'];
if (getenv('MIPRO_DB_NAME') !== $dbName || !str_starts_with($dbName, 'mipro_test_')) {
    fwrite(STDERR, "ABORT: set MIPRO_DB_NAME to a mipro_test_* clone (got '{$dbName}').\n");
    exit(2);
}
$pdo = Database::connect($config['db']);
$wos = array_slice($argv, 1) ?: ['262089911', '252065378', '252107706', '242139214'];
$labels = [SketchChecks::STATUS_PASS => 'PASS', SketchChecks::STATUS_WARN => 'WARN', SketchChecks::STATUS_NOT_RUN => 'NOT RUN'];
$money = static fn(int $id): string => (string)$pdo->query("SELECT CONCAT(ROUND(COALESCE(SUM(contractor_line_total),0),2), ' / ', ROUND(COALESCE(SUM(consultant_line_total),0),2), ' / ', COUNT(*)) FROM wo_boq_items WHERE work_order_id = {$id}")->fetchColumn();
foreach ($wos as $wo) {
    $o = $pdo->prepare('SELECT id, wo_number, wo_type FROM work_orders WHERE wo_number = :w ORDER BY id LIMIT 1');
    $o->execute([':w' => $wo]);
    $order = $o->fetch(PDO::FETCH_ASSOC);
    if (!is_array($order)) {
        echo "== {$wo}: not on {$dbName}\n";
        continue;
    }
    $before = $money((int)$order['id']);
    $ev = SketchChecks::forOrder($pdo, (int)$order['id']);
    echo "== {$wo} (id {$order['id']}, type {$order['wo_type']})\n";
    foreach ($ev as $id => $r) {
        echo "  {$id} {$labels[$r['status']]} — {$r['title']}\n";
        foreach ($r['lines'] as $l) {
            echo "      {$l}\n";
        }
    }
    echo '  findings (warnings): ' . implode(', ', array_column(SketchChecks::findings($ev), 'rule_code')) . "\n";
    echo "  BOQ contractor / consultant / lines: before {$before} · after " . $money((int)$order['id']) . "\n";
}
