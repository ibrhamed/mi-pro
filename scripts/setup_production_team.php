<?php
declare(strict_types=1);

/**
 * MI PRO — Idempotent Production Team RBAC Seeder
 * Ensures operational role accounts exist (engineer1, reviewer1, approver1, finance1)
 * without modifying existing admin credentials.
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/src/Database.php';
require_once $rootDir . '/src/Helpers.php';
require_once $rootDir . '/src/Auth.php';
require_once $rootDir . '/src/AuditLogger.php';
require_once $rootDir . '/src/CalculationEngine.php';

use MiPro\AuditLogger;
use MiPro\Auth;
use MiPro\Database;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$audit = new AuditLogger($pdo);
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);

$team = [
    ['مهندس التنفيذ (المقايسات)', 'engineer1', 'MiProEng@2026', 'engineer'],
    ['مراجع المقايسات والجودة',    'reviewer1', 'MiProRev@2026', 'reviewer'],
    ['مدير الاعتماد الهندسي',     'approver1', 'MiProApp@2026', 'approver'],
    ['مسؤول المالية والتحصيل',    'finance1',  'MiProFin@2026', 'finance'],
];

$created = [];
$skipped = [];
foreach ($team as [$name, $username, $password, $role]) {
    $chk = $pdo->prepare('SELECT id FROM users WHERE username = :u LIMIT 1');
    $chk->execute([':u' => $username]);
    if ($chk->fetchColumn() !== false) {
        $skipped[] = $username;
        continue;
    }
    $uid = Auth::createUser($pdo, $name, $username, $password, $role);
    $audit->log(null, 'user.team_seeded', $adminId, 'admin', null, ['id' => $uid, 'username' => $username, 'role' => $role], 'تجهيز حسابات فريق التشغيل والصلاحيات');
    $created[] = "{$username} ({$role})";
}

echo "Team accounts created: " . ($created !== [] ? implode(', ', $created) : 'none (already exist)') . "\n";
echo "Already existing: " . ($skipped !== [] ? implode(', ', $skipped) : 'none') . "\n";
