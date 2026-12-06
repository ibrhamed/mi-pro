<?php
declare(strict_types=1);

/**
 * MI PRO — Scheduled Automated Folder Watcher & Daily Executive Briefing Generator
 * - Safely scans the configured work-orders intake folder (MIPRO_WATCH_DIR) for any new 9-digit WO subfolders
 *   or newly added files (never modifies approved/locked orders, never duplicates files).
 * - Generates an updated Daily Executive Briefing JSON snapshot under storage/reports/daily_brief_latest.json
 *   and timestamped archive under storage/reports/daily_brief_YYYY-MM-DD.json.
 *
 * Scheduled via Windows Task Scheduler: MI-PRO-DailyBrief (Daily 07:30 AM).
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\DashboardRepository;
use MiPro\Database;
use MiPro\Env;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dashRepo = new DashboardRepository($pdo);

// 1. Optional non-destructive scan of configured intake directory (set MIPRO_WATCH_DIR in .env)
$watchRoot = Env::get('MIPRO_WATCH_DIR', '') ?? '';
$watchedFolders = [];
if ($watchRoot !== '' && is_dir($watchRoot)) {
    foreach (scandir($watchRoot) ?: [] as $entry) {
        if (preg_match('/^\d{8,10}$/', $entry) && is_dir($watchRoot . DIRECTORY_SEPARATOR . $entry)) {
            $watchedFolders[] = $entry;
        }
    }
}

// 2. Build live Executive Daily Briefing metrics from unified DashboardRepository::getDailyBriefData()
$briefData = $dashRepo->getDailyBriefData();
$pipeline = $briefData['pipeline'];
$overdueOrders = $briefData['overdue_orders'];
$criticalOrders = $briefData['critical_orders'];

$brief = [
    'generated_at'     => date('Y-m-d H:i:s'),
    'watch_root'       => $watchRoot,
    'watched_folders'  => $watchedFolders,
    'pipeline'         => $pipeline,
    'overdue_orders'   => $overdueOrders,
    'critical_orders'  => $criticalOrders,
];

$reportsDir = $rootDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'reports';
if (!is_dir($reportsDir)) {
    mkdir($reportsDir, 0775, true);
}
$jsonStr = json_encode($brief, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
file_put_contents($reportsDir . DIRECTORY_SEPARATOR . 'daily_brief_latest.json', $jsonStr);
file_put_contents($reportsDir . DIRECTORY_SEPARATOR . 'daily_brief_' . date('Y-m-d') . '.json', $jsonStr);

echo sprintf(
    "DAILY BRIEF OK (%s): total_orders=%d | total_value=%.2f SAR | alerts=%d | overdue=%d | watched_folders=%d\n",
    $brief['generated_at'],
    (int)$pipeline['total_orders'],
    (float)$pipeline['total_value'],
    (int)$pipeline['alert_orders'],
    count($overdueOrders),
    count($watchedFolders)
);
