<?php
declare(strict_types=1);

/**
 * MI PRO — Automated Daily Backup, Live Restore Verification & Retention Runner
 * Executed by Windows Task Scheduler ("MI-PRO-DailyBackup") or manually via CLI.
 */

$rootDir = dirname(__DIR__);
// the app's autoloader: a hand-kept require list missed ApplyGuard and the 2026-12-08 02:00 backup failed
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BackupService;
use MiPro\Database;

$config = require $rootDir . '/config/config.php';
date_default_timezone_set((string)($config['app']['timezone'] ?? 'Asia/Riyadh'));

// same folder as BackupService (MIPRO_BACKUP_DIR for an isolated test): log and retention never leave it
$override = trim((string)getenv('MIPRO_BACKUP_DIR'));
$backupDir = $override !== '' ? rtrim($override, '\\/') : $rootDir . '/storage/backups';
$logFile = $backupDir . '/scheduler.log';
$log = static function (string $msg) use ($logFile): void {
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    @file_put_contents($logFile, $line, FILE_APPEND);
    echo $line;
};

try {
    $pdo = Database::connect($config['db']);
    $adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);
    $backupSvc = new BackupService($pdo, $config['db'], $rootDir);
    $auditLogger = new AuditLogger($pdo);

    $run = $backupSvc->createBackup($adminId);
    $verify = $backupSvc->verifyRestore((int)$run['id']);

    $auditLogger->log(
        null,
        'backup.scheduled_run',
        $adminId,
        'admin',
        null,
        [
            'backup_id'  => $run['id'],
            'filename'   => $run['filename'],
            'sha256'     => $run['sha256'],
            'restore_ok' => $verify['ok'],
        ],
        'نسخ احتياطي مجدول يومي: ' . $verify['report']
    );

    // Retention policy: keep latest 30 SQL dumps on disk
    $keepMax = 30;
    $sqlFiles = glob($backupDir . '/*.sql') ?: [];
    usort($sqlFiles, static fn(string $a, string $b): int => (int)filemtime($b) <=> (int)filemtime($a));
    $pruned = 0;
    foreach (array_slice($sqlFiles, $keepMax) as $oldFile) {
        if (@unlink($oldFile)) {
            $pruned++;
        }
    }

    $log("SUCCESS: {$run['filename']} | SHA256=" . substr((string)$run['sha256'], 0, 12) . "... | RestoreOK=" . ($verify['ok'] ? 'YES' : 'NO') . " | Pruned={$pruned} | {$verify['report']}");
    exit($verify['ok'] ? 0 : 2);
} catch (Throwable $e) {
    $log('ERROR: ' . $e->getMessage());
    exit(1);
}
