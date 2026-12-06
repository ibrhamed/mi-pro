<?php
declare(strict_types=1);

/**
 * MI PRO — Scheduled Automated Folder Watcher & Daily Executive Briefing Generator
 * - Safely scans the local Alsahly/HORUS work-orders folder for any new 9-digit WO subfolders
 *   or newly added files (never modifies approved/locked orders, never duplicates files).
 * - Generates an updated Daily Executive Briefing JSON snapshot under storage/reports/daily_brief_latest.json
 *   and timestamped archive under storage/reports/daily_brief_YYYY-MM-DD.json.
 *
 * Scheduled via Windows Task Scheduler: MI-PRO-DailyBrief (Daily 07:30 AM).
 */

$rootDir = dirname(__DIR__);
foreach ([
    'Database.php', 'Helpers.php', 'CalculationEngine.php',
    'WorkOrderRepository.php', 'AuditLogger.php',
] as $f) {
    require_once $rootDir . '/src/' . $f;
}

use MiPro\Database;
use MiPro\WorkOrderRepository;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$woRepo = new WorkOrderRepository($pdo);

// 1. Optional non-destructive scan of local HORUS intake directory for newly added WO folders
$watchRoot = 'C:\\Users\\ibrha\\OneDrive\\Alsahly\\مساحة العمل HORUS\\لتجهيز المعاملات';
$watchedFolders = [];
if (is_dir($watchRoot)) {
    foreach (scandir($watchRoot) ?: [] as $entry) {
        if (preg_match('/^\d{8,10}$/', $entry) && is_dir($watchRoot . DIRECTORY_SEPARATOR . $entry)) {
            $watchedFolders[] = $entry;
        }
    }
}

// 2. Build live Executive Daily Briefing metrics from MySQL
$pipeline = $woRepo->getExecutivePipelineSummary();

$overdueStmt = $pdo->query("
    SELECT id, wo_number, wo_type, contract_no, location, status, contractor_total, delivery_date,
           DATEDIFF(CURDATE(), delivery_date) AS days_elapsed
    FROM work_orders
    WHERE delivery_date IS NOT NULL
      AND status <> 'approved'
      AND DATEDIFF(CURDATE(), delivery_date) > 60
    ORDER BY days_elapsed DESC, contractor_total DESC
    LIMIT 20
");
$overdueOrders = $overdueStmt->fetchAll();

$criticalStmt = $pdo->query("
    SELECT wo.id, wo.wo_number, wo.wo_type, wo.location, wo.contractor_total, wo.readiness_score,
           COUNT(CASE WHEN w.severity = 'error' THEN 1 END) AS err_cnt,
           COUNT(CASE WHEN w.severity = 'warning' THEN 1 END) AS warn_cnt,
           GROUP_CONCAT(DISTINCT w.rule_code ORDER BY w.rule_code SEPARATOR ', ') AS rules_list
    FROM work_orders wo
    INNER JOIN wo_warnings w ON w.work_order_id = wo.id
    WHERE wo.status <> 'approved' AND wo.contractor_total > 0
    GROUP BY wo.id
    ORDER BY err_cnt DESC, wo.contractor_total DESC
    LIMIT 15
");
$criticalOrders = $criticalStmt->fetchAll();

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
