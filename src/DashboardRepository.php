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

    private ?string $countedSql = null;

    /**
     * Decision D4 (review M4): « AND CalculationEngine::countedSql(<alias>)» (NULL or blank = counted) once the column exists (migration 072) — a line out
     * of the totals (panel 13a) is not awaiting review, so it is in no «unverified» count (cards, lists, radar).
     */
    private function countedOnly(string $alias = ''): string
    {
        if ($this->countedSql === null) {
            $this->countedSql = (new BoqRepository($this->pdo))->hasExcludedColumn() ? ' AND ' . CalculationEngine::countedSql('{A}') : '';
        }
        return str_replace('{A}', $alias, $this->countedSql);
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

        $unverifiedItems = (int)$this->pdo->query("SELECT COUNT(*) FROM wo_boq_items WHERE verification_state = 'auto_extracted'{$this->countedOnly()}")->fetchColumn();
        $blockingErrors  = (int)$this->pdo->query("SELECT COUNT(*) FROM wo_warnings w JOIN work_orders wo ON wo.id = w.work_order_id WHERE wo.deleted_at IS NULL AND " . WorkOrderRepository::boqScopeSql('wo') . ' AND ' . self::blockingErrorSql('w', 'wo'))->fetchColumn();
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
                (SELECT COUNT(*) FROM wo_warnings w WHERE w.work_order_id = wo.id AND " . self::blockingErrorSql('w', 'wo') . ") AS err_count,
                (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id AND b.verification_state = 'auto_extracted'{$this->countedOnly('b.')}) AS unverified_count,
                (SELECT w2.title FROM wo_warnings w2 WHERE w2.work_order_id = wo.id ORDER BY FIELD(w2.severity,'error','warning','info'), (1 = 1" . self::linesRulesSql('w2', true) . "), w2.id ASC LIMIT 1) AS top_warning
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
                   COUNT(CASE WHEN " . self::blockingErrorSql('w', 'wo') . " THEN 1 END) AS err_cnt,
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

    /**
     * One card tone of getTodayDecisionSummary() as a WHERE condition on work_orders (`$alias`), on top of
     * needDecisionWhereSql(): red = a blocking error, amber = auto-extracted rows awaiting confirmation, blue = no BOQ
     * yet, teal = ready for approval. The /orders list filters by it (review of batch 2: the «عملي اليوم» count cards
     * link to the same orders they count).
     */
    public static function toneWhereSql(string $tone, string $alias = 'wo', bool $excludedColumn = false): string
    {
        $p = $alias !== '' ? $alias . '.' : '';
        // batch 29 review M6: a D-03 «مستني المستندات» (no document on the order) is not a blocking error (awaitingDocsSql)
        $err = "EXISTS (SELECT 1 FROM wo_warnings w WHERE w.work_order_id = {$p}id AND " . self::blockingErrorSql('w', $alias !== '' ? $alias : 'work_orders') . ')';
        // decision D4 (review M4): `$excludedColumn` (BoqRepository::hasExcludedColumn) — a line out of the totals is not «amber»
        $counted = $excludedColumn ? ' AND ' . CalculationEngine::countedSql('b.') : '';
        $unv = "EXISTS (SELECT 1 FROM wo_boq_items b WHERE b.work_order_id = {$p}id AND b.verification_state = 'auto_extracted'{$counted})";
        $boq = "EXISTS (SELECT 1 FROM wo_boq_items b WHERE b.work_order_id = {$p}id)";
        return match ($tone) {
            'red'   => $err,
            'amber' => "NOT {$err} AND {$unv}",
            'blue'  => "NOT {$err} AND NOT {$unv} AND NOT {$boq}",
            'teal'  => "NOT {$err} AND NOT {$unv} AND {$boq}",
            default => throw new \InvalidArgumentException("unknown decision tone {$tone}"),
        };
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
                SELECT (SELECT COUNT(*) FROM wo_warnings w WHERE w.work_order_id = wo.id AND " . self::blockingErrorSql('w', 'wo') . ") AS err_cnt,
                       (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id AND b.verification_state = 'auto_extracted'{$this->countedOnly('b.')}) AS unverified_cnt,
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
     * /today «محتاج قرارك» grouped by finding code (order page redesign 2026-12-10, coordinator): READ-ONLY aggregate over the
     * same order set as needDecisionWhereSql() (the title's count). One group per (severity, rule_code) of wo_warnings with
     * severity error (the title's «فيها مانع حرج» = getTodayDecisionSummary()['red'] uses the same filter, so the distinct
     * orders across the error groups reconcile with it) or warning (shown apart as «تنبيهات (مش مانعة)»). Each group: the
     * number of distinct orders, the title of its largest-money order, and every order (largest money first) for the
     * expand table. An order appears under each of its codes. Nothing is written; no money / calc code is involved.
     *
     * Batch 29 b-1 + review M6: a D-03 on an order with NO active document (awaitingDocsSql) goes to `awaiting`
     * («مستني المستندات»), not to `error`.
     *
     * @return array{error: list<array<string, mixed>>, warning: list<array<string, mixed>>, awaiting: list<array<string, mixed>>}
     */
    public function getDecisionGroupsByCode(): array
    {
        $rows = $this->pdo->query("
            SELECT w.severity, COALESCE(NULLIF(w.rule_code, ''), '') AS rule_code, wo.id, wo.wo_number, wo.wo_type, wo.location,
                   wo.contractor_total, wo.readiness_score, MIN(w.id) AS first_warning_id, MAX(" . self::awaitingDocsSql('w', 'wo') . ") AS awaiting
            FROM wo_warnings w
            JOIN work_orders wo ON wo.id = w.work_order_id
            WHERE w.severity IN ('error', 'warning') AND NOT (w.severity = 'error'" . self::linesRulesSql('w', true) . ") AND " . self::needDecisionWhereSql('wo') . "
            GROUP BY w.severity, COALESCE(NULLIF(w.rule_code, ''), ''), wo.id, wo.wo_number, wo.wo_type, wo.location, wo.contractor_total, wo.readiness_score
            ORDER BY wo.contractor_total DESC, wo.id ASC
        ")->fetchAll();
        $ids = array_values(array_unique(array_map(static fn(array $r): int => (int)$r['first_warning_id'], $rows)));
        $texts = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_map('intval', $chunk));
            foreach ($this->pdo->query("SELECT id, title, message FROM wo_warnings WHERE id IN ({$in})")->fetchAll() as $t) {
                $texts[(int)$t['id']] = $t;
            }
        }
        $groups = ['error' => [], 'warning' => [], 'awaiting' => []];
        foreach ($rows as $r) {
            // batch 29 b-1 + review M6/L12: a D-03 on an order with no document = «مستني المستندات», its own queue, out
            // of «فيها مانع حرج» (getTodayDecisionSummary()['red'] uses the same awaitingDocsSql)
            $sev = (int)$r['awaiting'] === 1 ? 'awaiting' : (string)$r['severity'];
            $code = (string)$r['rule_code'];
            $t = $texts[(int)$r['first_warning_id']] ?? ['title' => '', 'message' => ''];
            if (!isset($groups[$sev][$code])) {
                // rows come largest money first, so the first order of a group is its largest-money order
                $groups[$sev][$code] = ['severity' => $sev, 'code' => $code, 'title' => (string)$t['title'], 'orders' => []];
            }
            $groups[$sev][$code]['orders'][] = [
                'id' => (int)$r['id'], 'wo_number' => (string)$r['wo_number'], 'wo_type' => (string)$r['wo_type'],
                'location' => (string)($r['location'] ?? ''), 'contractor_total' => (float)$r['contractor_total'],
                'readiness_score' => (int)$r['readiness_score'], 'message' => (string)$t['message'],
            ];
        }
        foreach ($groups as $sev => $list) {
            $list = array_values($list);
            usort($list, static fn(array $a, array $b): int => [count($b['orders']), $a['code']] <=> [count($a['orders']), $b['code']]);
            $groups[$sev] = $list;
        }
        return $groups;
    }

    /**
     * b29 tools check (coordinator 2026-12-11): THE definition of a blocking («مانع حرج») error, used by the /today cards and
     * every list / counter (one number everywhere): severity error, not a rule counted as its lines (D-09, linesRulesSql),
     * not a D-03 «مستني المستندات» on an order with no document (awaitingDocsSql).
     */
    public static function blockingErrorSql(string $warningAlias, string $orderAlias): string
    {
        return "({$warningAlias}.severity = 'error'" . self::linesRulesSql($warningAlias) . ' AND NOT ' . self::awaitingDocsSql($warningAlias, $orderAlias) . ')';
    }

    /**
     * Batch 29 b-1 + review M6 / L12: the SQL test of a finding that is «مستني المستندات» — an error D-03 (empty statement,
     * RulesEngine::AWAITING_DOCS_RULE) on an order with NO active document. /today («فيها مانع حرج», the groups) and the
     * radar blocker counts leave it out of the blockers; an order WITH documents keeps its D-03 («ارفع/جهّز المقايسة»).
     */
    public static function awaitingDocsSql(string $warningAlias, string $orderAlias): string
    {
        return "({$warningAlias}.severity = 'error' AND {$warningAlias}.rule_code = '" . RulesEngine::AWAITING_DOCS_RULE . "'"
            . " AND NOT EXISTS (SELECT 1 FROM wo_documents dd WHERE dd.work_order_id = {$orderAlias}.id AND dd.deleted_at IS NULL))";
    }

    /** The SELECT of the decision orders (needDecisionWhereSql) with their counts, priority order — getTodayDecisionCards and getDecisionGroupsByTone. */
    private function decisionOrdersSql(string $extraWhere = ''): string
    {
        return "
            SELECT wo.id, wo.wo_number, wo.wo_type, wo.contract_no, wo.location,
                   wo.status, wo.operational_stage, wo.readiness_score,
                   wo.contractor_total, wo.updated_at,
                   (SELECT COUNT(*) FROM wo_warnings w WHERE w.work_order_id = wo.id AND " . self::blockingErrorSql('w', 'wo') . ") AS err_cnt,
                   (SELECT COUNT(*) FROM wo_warnings w WHERE w.work_order_id = wo.id AND w.severity = 'warning') AS warn_cnt,
                   (SELECT w.rule_code FROM wo_warnings w WHERE w.work_order_id = wo.id ORDER BY FIELD(w.severity,'error','warning','info'), (1 = 1" . self::linesRulesSql('w', true) . "), w.id ASC LIMIT 1) AS top_rule,
                   (SELECT w.title FROM wo_warnings w WHERE w.work_order_id = wo.id ORDER BY FIELD(w.severity,'error','warning','info'), (1 = 1" . self::linesRulesSql('w', true) . "), w.id ASC LIMIT 1) AS top_title,
                   (SELECT w.message FROM wo_warnings w WHERE w.work_order_id = wo.id ORDER BY FIELD(w.severity,'error','warning','info'), (1 = 1" . self::linesRulesSql('w', true) . "), w.id ASC LIMIT 1) AS top_details,
                   (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id AND b.verification_state = 'auto_extracted'{$this->countedOnly('b.')}) AS unverified_cnt,
                   (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id) AS boq_cnt,
                   (SELECT COUNT(*) FROM wo_documents d WHERE d.work_order_id = wo.id AND d.deleted_at IS NULL) AS doc_cnt
            FROM work_orders wo
            WHERE " . self::needDecisionWhereSql('wo') . $extraWhere . "
            ORDER BY err_cnt DESC, unverified_cnt DESC, wo.contractor_total DESC, wo.updated_at DESC";
    }

    /**
     * /today review M4 (2026-12-10): the orders the title counts that have NO blocking error, grouped by the reason that waits
     * on the user — the same tones as getTodayDecisionSummary() / cardTone(): amber = unconfirmed D-09 lines, blue = no BOQ yet,
     * teal = no blocker (ready for approval). Each order carries its card's target tab. Read only. Together with the error
     * groups of getDecisionGroupsByCode() every order of countNeedDecision() is listed once at least.
     *
     * @return list<array{tone:string, code:string, title:string, orders:list<array<string, mixed>>}>
     */
    public function getDecisionGroupsByTone(): array
    {
        $meta = [
            'amber' => ['D-09', 'سطور مستخرجة آلياً مستنية تأكيدك'],
            'blue'  => ['مقايسة', 'لسه من غير مقايسة'],
            'teal'  => ['✓', 'بلا موانع — جاهزة للمراجعة النهائية والاعتماد'],
        ];
        $groups = [];
        // batch 29 review M6: a D-03 «مستني المستندات» (no document) is not a blocking error here either (awaitingDocsSql)
        foreach ($this->pdo->query($this->decisionOrdersSql(" AND NOT EXISTS (SELECT 1 FROM wo_warnings w0 WHERE w0.work_order_id = wo.id AND "
            . self::blockingErrorSql('w0', 'wo') . ")"))->fetchAll() as $r) {
            $c = self::cardTone($r);
            $t = (string)$c['tone'];
            if (!isset($meta[$t])) {
                continue;
            }
            $groups[$t] ??= ['tone' => $t, 'code' => $meta[$t][0], 'title' => $meta[$t][1], 'orders' => []];
            $groups[$t]['orders'][] = [
                'id' => (int)$c['id'], 'wo_number' => (string)$c['wo_number'], 'wo_type' => (string)$c['wo_type'],
                'location' => (string)($c['location'] ?? ''), 'contractor_total' => (float)$c['contractor_total'],
                'readiness_score' => (int)$c['readiness_score'], 'message' => (string)$c['headline'],
                'target_tab' => (string)$c['target_tab'], 'cta' => (string)$c['cta_label'],
            ];
        }
        return array_values(array_filter([$groups['amber'] ?? null, $groups['blue'] ?? null, $groups['teal'] ?? null]));
    }

    /**
     * Builds prioritized semantic decision cards for the /today ("عملي اليوم") mobile-first hub:
     * the top $limit orders of needDecisionWhereSql() by priority.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getTodayDecisionCards(int $limit = 18): array
    {
        $stmt = $this->pdo->prepare($this->decisionOrdersSql() . "
            LIMIT :lim
        ");
        $stmt->bindValue(':lim', max(1, min(50, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        $cards = [];
        foreach ($stmt->fetchAll() as $r) {
            $cards[] = self::cardTone($r);
        }
        return $cards;
    }

    /**
     * The tone, the labels and the target tab of one decision order (the row of getTodayDecisionCards' SELECT: err_cnt,
     * unverified_cnt, boq_cnt, doc_cnt, top_title, top_details) — one place for the cards, the radar and the /today groups.
     *
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function cardTone(array $r): array
    {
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
        return $r;
    }

    // -------------------------------------------------------------------------
    // «الرادار» (/radar): the rows RadarService turns into dots and stats. SQL only here — the urgency, the colours and
    // the positions are computed in RadarService (one place), never in a template.
    // -------------------------------------------------------------------------

    /**
     * Every OLAP job that is not finished (wo_status <> RadarService::OLAP_FINISHED_STATUS), with its OLAP group
     * (RadarService::olapGroupCaseSql), the work order it belongs to (joined on wo_number; the row whose type + contract
     * match the job first) and whether ANY work order of that number has BOQ lines. Days late: OLAP delay_days when
     * present, else DATEDIFF(CURDATE(), the OLAP stage date) ($stageDateSql / $stageFieldSql = OlapRepository::stageDateSql
     * / stageFieldSql over alias o), else DATEDIFF(CURDATE(), work_orders.delivery_date) (all from MySQL, one clock).
     * $networkDoneSql = OlapRepository::networkDoneSql (the 203 date, the «executed» reason of group B).
     *
     * @return list<array<string, mixed>>
     */
    public function getRadarOlapRows(string $groupCaseSql, string $finishedStatus, string $stageDateSql = 'NULL', string $stageFieldSql = 'NULL', string $networkDoneSql = 'NULL'): array
    {
        $stmt = $this->pdo->prepare("
            SELECT t.*, w.wo_type AS wo_wo_type, w.status, w.operational_stage, w.readiness_score, w.delivery_date,
                   w.contractor_total, w.consultant_name, DATEDIFF(CURDATE(), w.delivery_date) AS delivery_days
            FROM (
                SELECT o.wo_number, o.wo_type_code, o.contract_no, o.wo_status, o.last_action, o.delay_days,
                       {$groupCaseSql} AS olap_group,
                       {$stageDateSql} AS stage_date, {$stageFieldSql} AS stage_field, {$networkDoneSql} AS network_done_at,
                       DATEDIFF(CURDATE(), {$stageDateSql}) AS stage_days,
                       (SELECT w1.id FROM work_orders w1 WHERE w1.wo_number = o.wo_number AND w1.deleted_at IS NULL
                         ORDER BY (w1.wo_type = o.wo_type_code AND w1.contract_no = o.contract_no) DESC, w1.id ASC LIMIT 1) AS wo_id,
                       EXISTS (SELECT 1 FROM wo_boq_items b INNER JOIN work_orders w2 ON w2.id = b.work_order_id
                               WHERE w2.wo_number = o.wo_number AND w2.deleted_at IS NULL) AS has_boq
                FROM olap_work_orders o
                WHERE o.wo_status <> :fin
            ) t
            LEFT JOIN work_orders w ON w.id = t.wo_id
            ORDER BY t.wo_number, t.wo_type_code, t.contract_no
        ");
        $stmt->execute([':fin' => $finishedStatus]);
        return $stmt->fetchAll();
    }

    /**
     * The live BOQ work orders that need a decision (needDecisionWhereSql — the /today definition), with the fields the
     * radar needs.
     *
     * @return list<array<string, mixed>>
     */
    public function getRadarDecisionOrders(): array
    {
        return $this->pdo->query("
            SELECT wo.id AS wo_id, wo.wo_number, wo.wo_type AS wo_wo_type, wo.contract_no, wo.status, wo.operational_stage,
                   wo.readiness_score, wo.delivery_date, wo.contractor_total, wo.consultant_name,
                   DATEDIFF(CURDATE(), wo.delivery_date) AS delivery_days
            FROM work_orders wo
            WHERE " . self::needDecisionWhereSql('wo') . "
            ORDER BY wo.id
        ")->fetchAll();
    }

    /**
     * The blocker counters that exist today (the /today card tones): stored rule findings of severity «error» and BOQ
     * lines still «auto_extracted» (D-09), per work order. Read through RadarService::openBlockers only.
     *
     * @param list<int> $orderIds
     * @return array<int, array{rule_errors:int, unverified:int}>
     */
    public function blockerSourceCounts(array $orderIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $orderIds), static fn(int $i): bool => $i > 0)));
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['rule_errors' => 0, 'unverified' => 0];
        }
        if ($ids === []) {
            return $out;
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', $chunk);
            // batch 29: D-09 is counted once, as its lines (RulesEngine::COUNTED_AS_LINES_RULES, the same as approvalBlockers)
            // review M6: a D-03 «مستني المستندات» (no document on the order) is not a blocker either (awaitingDocsSql)
            foreach ($this->pdo->query("SELECT w.work_order_id, COUNT(*) AS c FROM wo_warnings w JOIN work_orders wo ON wo.id = w.work_order_id
                WHERE " . self::blockingErrorSql('w', 'wo') . " AND w.work_order_id IN ({$in}) GROUP BY w.work_order_id") as $r) {
                $out[(int)$r['work_order_id']]['rule_errors'] = (int)$r['c'];
            }
            // decision D4 (review M4): a line out of the totals (panel 13a) is not awaiting review
            foreach ($this->pdo->query("SELECT work_order_id, COUNT(*) AS c FROM wo_boq_items WHERE verification_state = 'auto_extracted'{$this->countedOnly()} AND work_order_id IN ({$in}) GROUP BY work_order_id") as $r) {
                $out[(int)$r['work_order_id']]['unverified'] = (int)$r['c'];
            }
        }
        return $out;
    }

    /**
     * Counts of the stat cards that come from work_orders: all live orders + the newest OLAP sync, and the orders whose
     * operational stage is the technical-forms stage (222 / 155) + the newest stage update.
     *
     * @return array{total:int, olap_synced_at:?string, stage155:int, stage155_at:?string, today:string}
     */
    public function getRadarWorkOrderCounts(string $stage155): array
    {
        $r = $this->pdo->query('SELECT COUNT(*) AS total, MAX(olap_synced_at) AS synced, CURDATE() AS today FROM work_orders WHERE deleted_at IS NULL')->fetch();
        $s = $this->pdo->prepare('SELECT COUNT(*) AS c, MAX(stage_updated_at) AS at FROM work_orders WHERE deleted_at IS NULL AND operational_stage = :st');
        $s->execute([':st' => $stage155]);
        $st = $s->fetch();
        return [
            'total'          => (int)($r['total'] ?? 0),
            'olap_synced_at' => $r['synced'] !== null ? (string)$r['synced'] : null,
            'stage155'       => (int)($st['c'] ?? 0),
            'stage155_at'    => ($st['at'] ?? null) !== null ? (string)$st['at'] : null,
            'today'          => (string)($r['today'] ?? date('Y-m-d')),
        ];
    }

    /**
     * Job counts of the OLAP groups (A / B without any BOQ line, C, D) over olap_work_orders + MAX(imported_at).
     *
     * @return array{A_no_boq:int, B_no_boq:int, C:int, D:int, imported_at:?string}
     */
    public function getRadarOlapGroupCounts(string $groupCaseSql, string $finishedStatus): array
    {
        $stmt = $this->pdo->prepare("
            SELECT COALESCE(SUM(t.g = 'A' AND t.has_boq = 0), 0) AS a_nb,
                   COALESCE(SUM(t.g = 'B' AND t.has_boq = 0), 0) AS b_nb,
                   COALESCE(SUM(t.g = 'C'), 0) AS c,
                   COALESCE(SUM(t.g = 'D'), 0) AS d
            FROM (
                SELECT {$groupCaseSql} AS g,
                       EXISTS (SELECT 1 FROM wo_boq_items b INNER JOIN work_orders w2 ON w2.id = b.work_order_id
                               WHERE w2.wo_number = o.wo_number AND w2.deleted_at IS NULL) AS has_boq
                FROM olap_work_orders o
                WHERE o.wo_status <> :fin
            ) t
        ");
        $stmt->execute([':fin' => $finishedStatus]);
        $r = $stmt->fetch();
        $at = $this->pdo->query('SELECT MAX(imported_at) FROM olap_work_orders')->fetchColumn();
        return [
            'A_no_boq'    => (int)($r['a_nb'] ?? 0),
            'B_no_boq'    => (int)($r['b_nb'] ?? 0),
            'C'           => (int)($r['c'] ?? 0),
            'D'           => (int)($r['d'] ?? 0),
            'imported_at' => $at !== false && $at !== null ? (string)$at : null,
        ];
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
        // review of batch 2: no developer text on «عملي اليوم» — the backup tool's technical reason (labels, file
        // names, minutes) and a bare event code are shown as one plain sentence; the full reason stays in audit_events
        return array_map(static function (array $ev): array {
            $type = (string)$ev['event_type'];
            if (str_starts_with($type, 'backup.')) {
                $ev['note'] = 'نسخة احتياطية متحقق منها قبل تحديث بيانات النظام';
            } elseif (trim((string)($ev['note'] ?? '')) === '') {
                $ev['note'] = 'تحديث تلقائي من النظام';
            }
            return $ev;
        }, $stmt->fetchAll());
    }

    /**
     * b29 tools check (board 2, 2026-12-11): D-09 is counted as its lines (RulesEngine::COUNTED_AS_LINES_RULES, the same as
     * approvalBlockers / blockerSourceCounts), so it is no «مانع حرج» on /today: an order whose only error is D-09 is «amber»
     * (بانتظار تأكيد D-09), not «red». `$in` = true gives the positive condition (rule IN the list) for an exclusion.
     */
    public static function linesRulesSql(string $alias, bool $in = false): string
    {
        $codes = implode(',', array_map(static fn(string $c): string => "'" . str_replace("'", "''", $c) . "'", RulesEngine::COUNTED_AS_LINES_RULES));
        return " AND {$alias}.rule_code " . ($in ? 'IN' : 'NOT IN') . " ({$codes})";
    }
}
