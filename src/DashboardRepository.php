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
                COALESCE(SUM(GREATEST(contractor_total - deduction_amount, 0)), 0) AS net_before_vat_total,
                COALESCE(SUM(ROUND(GREATEST(contractor_total - deduction_amount, 0) * vat_rate / 100, 2)), 0) AS vat_total,
                COALESCE(ROUND(AVG(readiness_score), 1), 0) AS avg_readiness
            FROM work_orders
            WHERE deleted_at IS NULL AND " . WorkOrderRepository::boqScopeSql() . "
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
        // Review of 13e6c32 M2: each order's own VAT rate (work_orders.vat_rate, 0 allowed), not DEFAULT_VAT_RATE on the sum
        $vat  = round((float)($wo['vat_total'] ?? 0), 2);
        $grand = round((float)($wo['net_before_vat_total'] ?? 0) + $vat, 2);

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
            WHERE wo.status <> 'approved' AND wo.deleted_at IS NULL AND " . WorkOrderRepository::boqScopeSql('wo') . "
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
            ['إجمالي المقايسات — مقاول (قبل الضريبة)', $s['contractor_subtotal'], 'إجمالي المقايسات شامل الضريبة (بنسبة كل أمر)', $s['contractor_grand_vat']],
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
                $p['price_year'] !== null ? (int)$p['price_year'] : 'غير محددة',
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
              AND " . WorkOrderRepository::boqScopeSql() . "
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
            WHERE wo.status <> 'approved' AND wo.deleted_at IS NULL AND wo.contractor_total > 0 AND " . WorkOrderRepository::boqScopeSql('wo') . "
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

    /**
     * B6 (UI_UX_AUDIT): the ONE definition of «تحتاج قرارك» — every live BOQ work order that is not approved yet.
     * Each such order waits on exactly one user action (resolve a blocker, confirm D-09 rows, upload / prepare, or
     * approve: the four card tones below), and an approved order waits on none. Used by the sidebar badge, the /today
     * headline and the /today cards, so the three can never disagree.
     */
    public static function needDecisionWhereSql(string $alias = ''): string
    {
        $p = $alias !== '' ? $alias . '.' : '';
        return "{$p}deleted_at IS NULL AND {$p}status <> 'approved' AND " . WorkOrderRepository::boqScopeSql($alias);
    }

    /** Number of orders that need the user's decision (needDecisionWhereSql) — sidebar badge and /today headline. */
    public function countNeedDecision(): int
    {
        return (int)$this->pdo->query('SELECT COUNT(*) FROM work_orders WHERE ' . self::needDecisionWhereSql())->fetchColumn();
    }

    /**
     * Counts of ALL orders needing a decision by card tone (same rules as getTodayDecisionCards, not only the cards
     * shown): red = blocking errors, amber = auto-extracted rows awaiting D-09 confirmation, blue = no BOQ yet,
     * teal = ready for approval. total = countNeedDecision().
     *
     * @return array{total:int, red:int, amber:int, blue:int, teal:int}
     */
    public function getTodayDecisionSummary(): array
    {
        $r = $this->pdo->query("
            SELECT COUNT(*) AS total,
                   COALESCE(SUM(t.err_cnt > 0), 0) AS red,
                   COALESCE(SUM(t.err_cnt = 0 AND t.unverified_cnt > 0), 0) AS amber,
                   COALESCE(SUM(t.err_cnt = 0 AND t.unverified_cnt = 0 AND t.boq_cnt = 0), 0) AS blue,
                   COALESCE(SUM(t.err_cnt = 0 AND t.unverified_cnt = 0 AND t.boq_cnt > 0), 0) AS teal
            FROM (
                SELECT (SELECT COUNT(*) FROM wo_warnings w WHERE w.work_order_id = wo.id AND w.severity = 'error') AS err_cnt,
                       (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id AND b.verification_state = 'auto_extracted') AS unverified_cnt,
                       (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id) AS boq_cnt
                FROM work_orders wo
                WHERE " . self::needDecisionWhereSql('wo') . "
            ) t
        ")->fetch();
        return [
            'total' => (int)($r['total'] ?? 0),
            'red'   => (int)($r['red'] ?? 0),
            'amber' => (int)($r['amber'] ?? 0),
            'blue'  => (int)($r['blue'] ?? 0),
            'teal'  => (int)($r['teal'] ?? 0),
        ];
    }

    /**
     * Builds prioritized semantic decision cards for the /today ("عملي اليوم") mobile-first hub:
     * the top $limit orders of needDecisionWhereSql() by priority.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getTodayDecisionCards(int $limit = 18): array
    {
        $stmt = $this->pdo->prepare("
            SELECT wo.id, wo.wo_number, wo.wo_type, wo.contract_no, wo.location,
                   wo.status, wo.operational_stage, wo.readiness_score,
                   wo.contractor_total, wo.updated_at,
                   (SELECT COUNT(*) FROM wo_warnings w WHERE w.work_order_id = wo.id AND w.severity = 'error') AS err_cnt,
                   (SELECT COUNT(*) FROM wo_warnings w WHERE w.work_order_id = wo.id AND w.severity = 'warning') AS warn_cnt,
                   (SELECT w.rule_code FROM wo_warnings w WHERE w.work_order_id = wo.id ORDER BY FIELD(w.severity,'error','warning','info'), w.id ASC LIMIT 1) AS top_rule,
                   (SELECT w.title FROM wo_warnings w WHERE w.work_order_id = wo.id ORDER BY FIELD(w.severity,'error','warning','info'), w.id ASC LIMIT 1) AS top_title,
                   (SELECT w.message FROM wo_warnings w WHERE w.work_order_id = wo.id ORDER BY FIELD(w.severity,'error','warning','info'), w.id ASC LIMIT 1) AS top_details,
                   (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id AND b.verification_state = 'auto_extracted') AS unverified_cnt,
                   (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id) AS boq_cnt,
                   (SELECT COUNT(*) FROM wo_documents d WHERE d.work_order_id = wo.id AND d.deleted_at IS NULL) AS doc_cnt
            FROM work_orders wo
            WHERE " . self::needDecisionWhereSql('wo') . "
            ORDER BY err_cnt DESC, unverified_cnt DESC, wo.contractor_total DESC, wo.updated_at DESC
            LIMIT :lim
        ");
        $stmt->bindValue(':lim', max(1, min(50, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        $cards = [];
        foreach ($stmt->fetchAll() as $r) {
            $errs = (int)$r['err_cnt'];
            $unv  = (int)$r['unverified_cnt'];
            $boq  = (int)$r['boq_cnt'];
            $docs = (int)$r['doc_cnt'];

            if ($errs > 0) {
                $tone = 'red';
                $toneLabel = "مانع اعتماد ({$errs})";
                $headline = (string)($r['top_title'] ?: 'توجد أخطاء حرجة تمنع الاعتماد');
                $why = (string)($r['top_details'] ?: 'راجع تنبيهات القواعد وأغلق الموانع قبل الاعتماد.');
                $cta = 'حل المانع الآن';
                $targetTab = 'review';
            } elseif ($unv > 0) {
                $tone = 'amber';
                $toneLabel = "بانتظار تأكيد D-09 ({$unv})";
                $headline = "{$unv} بند مستخرج آلياً بانتظار تأكيدك البشري";
                $why = 'قاعدة D-09: لا يُعتمد أي بند مستخرج تلقائياً دون مراجعتك وتأكيدك المباشر.';
                $cta = 'راجع وأكّد';
                $targetTab = 'review';
            } elseif ($boq === 0) {
                $tone = 'blue';
                $toneLabel = $docs > 0 ? 'مرفقات جاهزة للحصر' : 'بانتظار الملفات';
                $headline = $docs > 0 ? "تم رفع {$docs} مستند — جاهز لحساب الكميات تلقائياً" : 'ارفع ملفات الأمر (الكروكي / SAP / UDS) للبدء';
                $why = $docs > 0 ? 'يمكنك تشغيل «التجهيز التلقائي» لتوليد الحفريات والمقترحات فوراً.' : 'ارفع ملفات الأمر، والنظام يقرا البيانات ويجهّز مسودة المقايسة.';
                $cta = $docs > 0 ? 'جهّز المقايسة' : 'ارفع الملفات';
                $targetTab = $docs > 0 ? 'quantities' : 'documents';
            } else {
                $tone = 'teal';
                $toneLabel = 'جاهز للاعتماد';
                $headline = 'لا توجد موانع حرجة — المقايسة جاهزة للمراجعة النهائية والاعتماد';
                $why = 'كل البنود مؤكدة ومسعّرة؛ تحقق من أسئلة الموقع ثم اعتمد الحزمة.';
                $cta = 'اعتمد وجهّز الحزمة';
                $targetTab = 'review';
            }

            $r['tone']       = $tone;
            $r['tone_label'] = $toneLabel;
            $r['headline']   = $headline;
            $r['why_text']   = $why;
            $r['cta_label']  = $cta;
            $r['target_tab'] = $targetTab;
            $cards[] = $r;
        }
        return $cards;
    }

    /**
     * Returns recent automated actions for the "اتعمل تلقائي" feed on /today.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRecentAutoActivity(int $limit = 10): array
    {
        $stmt = $this->pdo->prepare("
            SELECT a.id, a.work_order_id, a.event_type, a.reason AS note, a.created_at,
                   wo.wo_number
            FROM audit_events a
            LEFT JOIN work_orders wo ON wo.id = a.work_order_id
            ORDER BY a.id DESC
            LIMIT :lim
        ");
        $stmt->bindValue(':lim', max(1, min(30, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }
}
