<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * Executive Operations & Financial Command Dashboard Repository (/dashboard).
 * Single source of truth for portfolio KPIs, blocking exceptions, and receivables.
 */
final class DashboardRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function getPortfolioSummary(): array
    {
        $wo = $this->pdo->query("
            SELECT
                COUNT(*) AS total_orders,
                COALESCE(SUM(status = 'review'), 0) AS review_count,
                COALESCE(SUM(status = 'ready'), 0) AS ready_count,
                COALESCE(SUM(status = 'approved'), 0) AS approved_count,
                COALESCE(SUM(contractor_total), 0) AS contractor_subtotal,
                COALESCE(SUM(consultant_total), 0) AS consultant_subtotal,
                COALESCE(SUM(deduction_amount), 0) AS deduction_total,
                COALESCE(ROUND(AVG(readiness_score), 1), 0) AS avg_readiness
            FROM work_orders
            WHERE deleted_at IS NULL
        ")->fetch();

        $fin = $this->pdo->query("
            SELECT
                COUNT(*) AS tracked_orders,
                COALESCE(SUM(certificate_amount), 0) AS certified_total,
                COALESCE(SUM(extract_amount), 0) AS invoiced_total,
                COALESCE(SUM(net_payable), 0) AS net_payable_total,
                COALESCE(SUM(collected_amount), 0) AS collected_total,
                COALESCE(SUM(collection_status = 'collected'), 0) AS fully_collected_count
            FROM wo_financial_lifecycle
        ")->fetch();

        $cSub = (float)($wo['contractor_subtotal'] ?? 0);
        $ded  = (float)($wo['deduction_total'] ?? 0);
        $vat  = round(max(0.0, $cSub - $ded) * (CalculationEngine::DEFAULT_VAT_RATE / 100.0), 2);
        $grand = round(max(0.0, $cSub - $ded) + $vat, 2);

        $netPayable = (float)($fin['net_payable_total'] ?? 0);
        $collected  = (float)($fin['collected_total'] ?? 0);
        $outstanding = round(max(0.0, $netPayable - $collected), 2);

        $unverifiedItems = (int)$this->pdo->query("SELECT COUNT(*) FROM wo_boq_items WHERE verification_state = 'auto_extracted'")->fetchColumn();
        $blockingErrors  = (int)$this->pdo->query("SELECT COUNT(*) FROM wo_warnings WHERE severity = 'error'")->fetchColumn();
        $totalDocs       = (int)$this->pdo->query('SELECT COUNT(*) FROM wo_documents WHERE deleted_at IS NULL')->fetchColumn();

        return [
            'total_orders'          => (int)($wo['total_orders'] ?? 0),
            'review_count'          => (int)($wo['review_count'] ?? 0),
            'ready_count'           => (int)($wo['ready_count'] ?? 0),
            'approved_count'        => (int)($wo['approved_count'] ?? 0),
            'contractor_subtotal'   => round($cSub, 2),
            'contractor_grand_vat'  => $grand,
            'consultant_subtotal'   => round((float)($wo['consultant_subtotal'] ?? 0), 2),
            'avg_readiness'         => (float)($wo['avg_readiness'] ?? 0),
            'certified_total'       => round((float)($fin['certified_total'] ?? 0), 2),
            'invoiced_total'        => round((float)($fin['invoiced_total'] ?? 0), 2),
            'net_payable_total'     => round($netPayable, 2),
            'collected_total'       => round($collected, 2),
            'outstanding_total'     => $outstanding,
            'fully_collected_count' => (int)($fin['fully_collected_count'] ?? 0),
            'unverified_items'      => $unverifiedItems,
            'blocking_errors'       => $blockingErrors,
            'total_docs'            => $totalDocs,
        ];
    }

    /**
     * Top orders with open blocking errors or unverified auto-extracted BOQ items.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getExceptionQueue(int $limit = 15): array
    {
        $limit = max(5, min(50, $limit));
        $stmt = $this->pdo->query("
            SELECT
                wo.id, wo.wo_number, wo.wo_type, wo.location, wo.status,
                wo.readiness_score, wo.contractor_total,
                (SELECT COUNT(*) FROM wo_warnings w WHERE w.work_order_id = wo.id AND w.severity = 'error') AS err_count,
                (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id AND b.verification_state = 'auto_extracted') AS unverified_count,
                (SELECT w2.title FROM wo_warnings w2 WHERE w2.work_order_id = wo.id ORDER BY FIELD(w2.severity,'error','warning','info'), w2.id ASC LIMIT 1) AS top_warning
            FROM work_orders wo
            WHERE wo.status <> 'approved' AND wo.deleted_at IS NULL
            HAVING err_count > 0 OR unverified_count > 0
            ORDER BY err_count DESC, unverified_count DESC, wo.contractor_total DESC
            LIMIT {$limit}
        ");
        return $stmt->fetchAll();
    }

    /**
     * Financial lifecycle pipeline rows (orders with BOQ totals or active certificate/extract/collection).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getFinancialPipeline(int $limit = 25): array
    {
        $limit = max(5, min(100, $limit));
        $stmt = $this->pdo->query("
            SELECT
                wo.id, wo.wo_number, wo.wo_type, wo.contract_no, wo.price_year,
                wo.status, wo.contractor_total, wo.consultant_total,
                l.certificate_no, l.certificate_date, l.certificate_amount,
                l.extract_no, l.extract_date, l.extract_amount,
                l.vat_amount, l.net_payable, l.collected_amount,
                l.collection_date, COALESCE(l.collection_status, 'pending') AS collection_status
            FROM work_orders wo
            LEFT JOIN wo_financial_lifecycle l ON l.work_order_id = wo.id
            WHERE wo.contractor_total > 0 OR l.id IS NOT NULL
            ORDER BY wo.contractor_total DESC, wo.updated_at DESC
            LIMIT {$limit}
        ");
        return $stmt->fetchAll();
    }

    /**
     * Builds a 2-sheet RTL Excel portfolio report for management & finance.
     */
    public function buildPortfolioExcel(): string
    {
        $s = $this->getPortfolioSummary();
        $pipeline = $this->getFinancialPipeline(100);
        $exceptions = $this->getExceptionQueue(50);

        $s1 = [
            [['v' => 'نظام MI PRO — التقرير التنفيذي والمالي لمحفظة أوامر العمل (' . date('Y-m-d') . ')', 's' => 2]],
            ['المؤشر', 'القيمة', 'المؤشر', 'القيمة'],
            ['إجمالي أوامر العمل', $s['total_orders'], 'متوسط نسبة الجاهزية', $s['avg_readiness'] . '%'],
            ['تحتاج مراجعة', $s['review_count'], 'جاهزة للاعتماد', $s['ready_count']],
            ['معتمدة', $s['approved_count'], 'الأخطاء الحرجة المفتوحة', $s['blocking_errors']],
            ['إجمالي المقايسات — مقاول (قبل الضريبة)', $s['contractor_subtotal'], 'إجمالي المقايسات شامل 15%', $s['contractor_grand_vat']],
            ['إجمالي إشراف الاستشاري', $s['consultant_subtotal'], 'إجمالي الشهادات', $s['certified_total']],
            ['صافي المستخلصات المستحقة', $s['net_payable_total'], 'إجمالي المحصّل فعلياً', $s['collected_total']],
            ['المتبقي قيد التحصيل', $s['outstanding_total'], 'إصدار محرك الحساب', CalculationEngine::ENGINE_VERSION],
            [],
            ['رقم الأمر', 'النوع', 'العقد', 'السنة', 'حالة الأمر', 'إجمالي المقاول', 'رقم الشهادة', 'رقم المستخلص', 'الصافي شامل الضريبة', 'المحصّل', 'حالة التحصيل'],
        ];

        foreach ($pipeline as $p) {
            $s1[] = [
                (string)$p['wo_number'],
                (string)$p['wo_type'],
                (string)($p['contract_no'] ?: '—'),
                (int)($p['price_year'] ?? 2026),
                Helpers::statusMeta((string)$p['status'])['label'],
                (float)$p['contractor_total'],
                (string)($p['certificate_no'] ?? '—'),
                (string)($p['extract_no'] ?? '—'),
                $p['net_payable'] !== null ? (float)$p['net_payable'] : 0.0,
                $p['collected_amount'] !== null ? (float)$p['collected_amount'] : 0.0,
                LifecycleRepository::statusLabel((string)$p['collection_status']),
            ];
        }

        $s2 = [
            ['رقم الأمر', 'النوع', 'الموقع', 'الجاهزية %', 'أخطاء حرجة', 'بنود غير مؤكدة', 'أول تنبيه'],
        ];
        foreach ($exceptions as $ex) {
            $s2[] = [
                (string)$ex['wo_number'],
                (string)$ex['wo_type'],
                (string)($ex['location'] ?: '—'),
                (int)$ex['readiness_score'],
                (int)$ex['err_count'],
                (int)$ex['unverified_count'],
                (string)($ex['top_warning'] ?? '—'),
            ];
        }

        return SimpleXlsx::buildWorkbook([
            ['name' => 'ملخص المحفظة والتحصيل', 'rows' => $s1, 'header_rows' => [2, 11], 'widths' => [18, 12, 16, 10, 16, 18, 16, 16, 18, 16, 18]],
            ['name' => 'الاستثناءات المفتوحة',  'rows' => $s2, 'header_rows' => [1],     'widths' => [16, 10, 26, 12, 12, 14, 46]],
        ]);
    }

    /**
     * Single source of truth for the Executive Daily Briefing (used by both /reports/daily-brief and scripts/watch_and_brief.php).
     *
     * @return array{pipeline:array<string,mixed>,overdue_orders:array<int,array<string,mixed>>,critical_orders:array<int,array<string,mixed>>}
     */
    public function getDailyBriefData(): array
    {
        $woRepo = new WorkOrderRepository($this->pdo);
        $pipeline = $woRepo->getExecutivePipelineSummary();

        $overdue = $this->pdo->query("
            SELECT id, wo_number, wo_type, contract_no, location, status, contractor_total, delivery_date,
                   DATEDIFF(CURDATE(), delivery_date) AS days_elapsed
            FROM work_orders
            WHERE delivery_date IS NOT NULL
              AND status <> 'approved'
              AND deleted_at IS NULL
              AND DATEDIFF(CURDATE(), delivery_date) > 60
            ORDER BY days_elapsed DESC, contractor_total DESC
            LIMIT 20
        ")->fetchAll();

        $critical = $this->pdo->query("
            SELECT wo.id, wo.wo_number, wo.wo_type, wo.location, wo.contractor_total, wo.readiness_score,
                   COUNT(CASE WHEN w.severity = 'error' THEN 1 END) AS err_cnt,
                   COUNT(CASE WHEN w.severity = 'warning' THEN 1 END) AS warn_cnt,
                   GROUP_CONCAT(DISTINCT w.rule_code ORDER BY w.rule_code SEPARATOR ', ') AS rules_list
            FROM work_orders wo
            INNER JOIN wo_warnings w ON w.work_order_id = wo.id
            WHERE wo.status <> 'approved' AND wo.deleted_at IS NULL AND wo.contractor_total > 0
            GROUP BY wo.id
            ORDER BY err_cnt DESC, wo.contractor_total DESC
            LIMIT 15
        ")->fetchAll();

        return [
            'pipeline'        => $pipeline,
            'overdue_orders'  => $overdue,
            'critical_orders' => $critical,
        ];
    }
}
