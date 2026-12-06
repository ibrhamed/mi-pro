<?php
declare(strict_types=1);

$rootDir = dirname(__DIR__);
require_once $rootDir . '/src/Database.php';
$config = require $rootDir . '/config/config.php';
$pdo = \MiPro\Database::connect($config['db']);

$cols = array_column($pdo->query('DESCRIBE work_orders')->fetchAll(), 'Field');
if (!in_array('is_starred', $cols, true)) {
    $pdo->exec('ALTER TABLE work_orders ADD COLUMN is_starred TINYINT(1) NOT NULL DEFAULT 0 AFTER status');
    $pdo->exec('CREATE INDEX idx_work_orders_starred ON work_orders (is_starred)');
    // Star showcase order 252065378 (id=74) & 252042997 (id=4) by default
    $pdo->exec("UPDATE work_orders SET is_starred = 1 WHERE wo_number IN ('252065378', '252042997')");
    echo "MIGRATED: added work_orders.is_starred\n";
} else {
    echo "ALREADY PRESENT: work_orders.is_starred\n";
}
