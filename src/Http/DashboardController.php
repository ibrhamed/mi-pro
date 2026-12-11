<?php
declare(strict_types=1);

namespace MiPro\Http;

use MiPro\CalculationEngine;
use MiPro\DashboardRepository;
use MiPro\Helpers;
use MiPro\WorkOrderRepository;
use PDO;

/**
 * Cohesive HTTP controller for /today, /dashboard, /health, and /reports/daily-brief.
 */
final class DashboardController
{
    /**
     * @param callable(string, array<string, mixed>, string): void $renderPage
     * @param callable(string, string): never $sendXlsxDownload
     */
    public static function handle(
        string $routePath,
        string $method,
        PDO $pdo,
        DashboardRepository $dashRepo,
        WorkOrderRepository $woRepo,
        string $rootDir,
        callable $renderPage,
        callable $sendXlsxDownload
    ): bool {
        if ($routePath === '/') {
            Helpers::redirect('/today');
        }

        if ($routePath === '/today' && $method === 'GET') {
            $renderPage('today/index', [
                'pageTitle'  => 'عملي اليوم',
                'decision'   => $dashRepo->getTodayDecisionSummary(), // B6: counts over ALL orders, not the 24 cards
                'decisionGroups' => $dashRepo->getDecisionGroupsByCode(), // redesign 2026-12-10: grouped by code over ALL of them (read-only)
                'toneGroups'     => $dashRepo->getDecisionGroupsByTone(), // review M4: the counted orders without a blocking error (D-09 / no BOQ / ready)
                'recentAuto' => $dashRepo->getRecentAutoActivity(12),
                'pipeline'   => $woRepo->getExecutivePipelineSummary(),
            ], 'today');
            return true;
        }

        if ($routePath === '/dashboard' && $method === 'GET') {
            $renderPage('dashboard/index', [
                'pageTitle'  => 'لوحة التحكم التنفيذية',
                'summary'    => $dashRepo->getPortfolioSummary(),
                'exceptions' => $dashRepo->getExceptionQueue(15),
                'pipeline'   => $dashRepo->getFinancialPipeline(25),
                // batch 35: the HORUS register's 23 closing stages (owner's v3 file) — a read-only reference card, no counter
                'engineStages' => (new \MiPro\ContractsHubRepository($pdo))->engineStages(),
            ], 'dashboard');
            return true;
        }

        if ($routePath === '/dashboard/export.xlsx' && $method === 'GET') {
            $sendXlsxDownload('MI-PRO-Portfolio-' . date('Ymd') . '.xlsx', $dashRepo->buildPortfolioExcel());
        }

        if ($routePath === '/health' && $method === 'GET') {
            header('Content-Type: application/json; charset=UTF-8');
            $t0 = microtime(true);
            $woCnt  = (int)$pdo->query('SELECT COUNT(*) FROM work_orders')->fetchColumn();
            $catCnt = (int)$pdo->query('SELECT COUNT(*) FROM contract_items')->fetchColumn();
            $docCnt = (int)$pdo->query('SELECT COUNT(*) FROM wo_documents')->fetchColumn();
            $dbMs   = round((microtime(true) - $t0) * 1000, 2);
            $briefFile = $rootDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'reports' . DIRECTORY_SEPARATOR . 'daily_brief_latest.json';
            echo json_encode([
                'ok'             => true,
                'app'            => Helpers::appName(),
                'php_version'    => PHP_VERSION,
                'engine_version' => CalculationEngine::ENGINE_VERSION,
                'db_latency_ms'  => $dbMs,
                'work_orders'    => $woCnt,
                'contract_items' => $catCnt,
                'documents'      => $docCnt,
                'daily_brief_at' => is_file($briefFile) ? date('Y-m-d H:i:s', (int)filemtime($briefFile)) : null,
                'timestamp'      => date('Y-m-d H:i:s'),
            ], JSON_UNESCAPED_UNICODE);
            return true;
        }

        if ($routePath === '/reports/daily-brief' && $method === 'GET') {
            $briefData = $dashRepo->getDailyBriefData();
            $briefFile = $rootDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'reports' . DIRECTORY_SEPARATOR . 'daily_brief_latest.json';
            $savedBrief = is_file($briefFile) ? (json_decode((string)file_get_contents($briefFile), true) ?: []) : [];

            $renderPage('reports/daily_brief', [
                'pageTitle' => 'التقرير اليومي التنفيذي — موجز MI PRO',
                'brief'     => [
                    'generated_at'    => date('Y-m-d H:i:s'),
                    'pipeline'        => $briefData['pipeline'],
                    'overdue_orders'  => $briefData['overdue_orders'],
                    'critical_orders' => $briefData['critical_orders'],
                    'watched_folders' => (array)($savedBrief['watched_folders'] ?? []),
                ],
            ], 'dashboard');
            return true;
        }

        return false;
    }
}
