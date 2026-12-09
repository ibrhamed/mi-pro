<?php
declare(strict_types=1);

/**
 * MI PRO Migration 019 — batch 2 (owner 2026-12-07, before the site is opened on the internet):
 *  1. users.disabled_at (a disabled account cannot sign in; never a delete) and the login_throttle table
 *     (5 wrong passwords = 15 minutes locked for that username + IP; src/Auth.php).
 *  2. Disable the four trial accounts engineer1, reviewer1, approver1, finance1. Done once (audit data.migration_019):
 *     a re-run never disables an account the owner has re-enabled since. At least one active admin must remain.
 * --dry-run writes nothing (DDL cannot be rolled back, so it only reports the plan).
 * Writes docs/reports/migration019_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/019_account_lock_login_throttle.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M019_ACCOUNTS = ['engineer1', 'reviewer1', 'approver1', 'finance1'];
const M019_REASON = 'قرار المالك 2026-12-07: قفل حسابات التجربة قبل فتح الموقع على النت';

$schema = [];
$disabled = [];
try {
    if (!(bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'disabled_at'")->fetch()) {
        $schema['users.disabled_at'] = 'ALTER TABLE users ADD COLUMN disabled_at DATETIME NULL DEFAULT NULL';
    }
    if (!(bool)$pdo->query("SHOW TABLES LIKE 'login_throttle'")->fetch()) {
        $schema['login_throttle'] = 'CREATE TABLE login_throttle (
            username VARCHAR(80) NOT NULL,
            ip VARCHAR(45) NOT NULL,
            fails INT UNSIGNED NOT NULL DEFAULT 0,
            first_fail_at DATETIME NOT NULL,
            locked_until DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (username, ip)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    }
    if (!$dryRun) {
        foreach ($schema as $sql) {
            $pdo->exec($sql);
        }
    }

    $done = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_019'")->fetchColumn() > 0;
    if (!$done) {
        $hasColumn = (bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'disabled_at'")->fetch();
        $find = $pdo->prepare('SELECT * FROM users WHERE username = :u');
        foreach (M019_ACCOUNTS as $name) {
            $find->execute([':u' => $name]);
            $u = $find->fetch(PDO::FETCH_ASSOC);
            if (!is_array($u) || ($hasColumn && $u['disabled_at'] !== null)) {
                continue;
            }
            if ((string)$u['role'] === 'admin') {
                throw new RuntimeException("{$name} is an admin — not a trial account, nothing disabled.");
            }
            $disabled[] = ['id' => (int)$u['id'], 'username' => $name, 'role' => (string)$u['role']];
        }
        if (!$dryRun) {
            $audit = new AuditLogger($pdo);
            $pdo->beginTransaction();
            $upd = $pdo->prepare('UPDATE users SET disabled_at = NOW() WHERE id = :id');
            foreach ($disabled as $u) {
                $upd->execute([':id' => $u['id']]);
                $audit->log(null, 'user.disabled', null, 'system', null, $u, M019_REASON);
            }
            if ((int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND disabled_at IS NULL")->fetchColumn() < 1) {
                throw new RuntimeException('no active admin would remain.');
            }
            $audit->log(null, 'data.migration_019', null, 'system', null, ['schema' => array_keys($schema), 'disabled' => array_column($disabled, 'username')], M019_REASON);
            $pdo->commit();
        }
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 019 FAILED: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$L = ['# Migration 019 — قفل حسابات التجربة + حد محاولات الدخول', '',
    '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (ولا كتابة)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
    '- الجداول/الأعمدة: ' . ($schema === [] ? 'موجودة من قبل' : implode('، ', array_keys($schema))),
    '- الحسابات المقفولة (تعطيل مش حذف): ' . ($disabled === [] ? 'ولا تغيير' : implode('، ', array_column($disabled, 'username')))];
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration019', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
file_put_contents($reportFile, implode("\n", $L) . "\n");

echo ($dryRun ? 'DRY-RUN (nothing written)' : 'APPLIED') . " MIGRATION 019 on DB={$dbName}: changed=" . (count($schema) + count($disabled))
    . ' schema=' . count($schema) . ' accounts_disabled=' . count($disabled) . "\n";
echo 'report: ' . $reportFile . "\n";
