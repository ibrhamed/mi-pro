<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use PDOException;

/**
 * «الرادار» (/radar) — the one calculator of the radar screen (owner decision 2026-12-09, docs/handoff/claude-report.md).
 * Every number the screen shows (stat cards, urgency, dot colour, dot position, labels) is computed HERE and carries its
 * source and as-of date; templates/radar/index.php only prints the strings this service returns.
 *
 * Urgency of an order (0 = calm, 1 = most urgent):
 *   urgency = W_LATE × min(days_late, LATE_CAP) / LATE_CAP + W_READY × (1 − readiness_score / 100) + W_BLOCK × (open blocker ? 1 : 0)
 *   days_late       = OLAP delay_days when present, else days since the job's OLAP stage date (OlapRepository::stageDateSql:
 *                     cert_date, else received_from_contractor_at, else delivered_to_contractor_at), else days since
 *                     work_orders.delivery_date (never negative; missing = 0, shown «غير موجود»)
 *   readiness_score = work_orders.readiness_score
 *   open blocker    = a stored rule finding of severity «error» (openBlockers — the adapter over today's blocker counter)
 * Dot radius from the centre = 1 − urgency. Colour (orders that need attention only): red = open blocker or more than
 * RED_LATE_DAYS days late; amber = an open owner decision (BOQ lines waiting for the D-09 confirmation); turquoise =
 * follow-up. Every other order is a faint dot without a label.
 *
 * The BOQ-prep queue comes from olap_work_orders (coordinator 2026-12-09): finished jobs (OLAP_FINISHED_STATUS) are left
 * out; the groups are OLAP_GROUPS (one list, reused by the stats, the radar and the test suite). A job that is certified
 * (OlapRepository::isCertified: «منتهي» or a certificate amount > 0) is never in the prep queue (A / B) nor in execution
 * (C): a not-finished certified job is D «في المستخلص/الشهادة» (owner 2026-12-09). Execution (B / C) = «تم تسليم المقاول
 * ولم يتم الاستلام» with no received_from_contractor_at; handed with a receipt date counts as received (A). Executed (B)
 * = executedSql / isExecuted (ONE rule): a date of OLAP action 203 «الانتهاء من تنفيذ الشبكة» (network_done_at — SEC's own
 * action, stronger than the status text) or one of OLAP_EXECUTED_ACTIONS as the last action; the reason is executedReason.
 */
final class RadarService
{
    public const W_LATE = 0.5;
    public const W_READY = 0.3;
    public const W_BLOCK = 0.2;
    public const LATE_CAP_DAYS = 60;
    public const RED_LATE_DAYS = 30;
    /** how many of the most urgent attention dots carry a visible label (the others: name on hover / in the panel) */
    public const LABELS_SHOWN = 6;
    /** plot radius of the outer ring, in % of the radar box (the SVG viewBox is 0..100) */
    public const PLOT_RADIUS = 46.0;
    /** operational stage «النماذج الفنية (222/155)» (LifecycleRepository::OPERATIONAL_STAGES) */
    public const STAGE_155 = 'tech_forms';

    public const OLAP_FINISHED_STATUS = OlapRepository::FINISHED_STATUS;
    public const OLAP_STATUS_RECEIVED = 'تم الاستلام من المقاول ولم تصدر شهادة الانجاز';
    public const OLAP_STATUS_HANDED = 'تم تسليم المقاول ولم يتم الاستلام';
    /** the OLAP last actions that mean «executed» for a job handed to the contractor and not received yet (group B) */
    public const OLAP_EXECUTED_ACTIONS = [
        'الا نتهاء من تنفيذالشبكة الكهربائية',
        'ادخال بيانات العدادات',
        'انتهاءتركيبات وايصال كهرباء لقاطع عداد',
        'عزل الا سقف',
        'الانتهاء من تركيب المحطة/ المحول',
        'اعتماد مخططات ال SIG',
        'فحصالمعدات بالموقع',
        'طلب فحصمعدات',
    ];
    /** reason shown for a job executed by its 203 date (executedReason) */
    public const REASON_203 = 'تم إجراء 203 في ';
    /** OLAP groups of a not-finished job (the ONE list: stats, radar and tests read it) */
    public const OLAP_GROUPS = [
        'A' => 'منفذ ومستلم بدون شهادة',
        'B' => 'منفذ ولم يستلم',
        'C' => 'تحت التنفيذ',
        'D' => 'في المستخلص/الشهادة',
    ];

    public const MISSING_TEXT = 'غير موجود';
    public const UNAVAILABLE_TEXT = 'غير متاح';

    /** @var array<string, mixed>|null */
    private ?array $radarCache = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly DashboardRepository $dashRepo,
        private readonly ?SiteQuestionService $siteQuestions = null,
        private readonly ?OrderFrameChecks $frameChecks = null
    ) {
    }

    /**
     * SQL CASE giving the OLAP group (A / B / C / D) of a not-finished olap_work_orders row; '' for a finished one.
     * Built from OLAP_GROUPS' status / action lists only.
     */
    public static function olapGroupCaseSql(PDO $pdo, string $alias = 'o'): string
    {
        $p = $alias !== '' ? $alias . '.' : '';
        $handed = "{$p}wo_status = " . $pdo->quote(self::OLAP_STATUS_HANDED);
        return "(CASE WHEN {$p}wo_status = " . $pdo->quote(self::OLAP_FINISHED_STATUS) . " THEN ''"
            . ' WHEN ' . OlapRepository::certifiedSql($pdo, $alias) . " THEN 'D'"
            . " WHEN {$p}wo_status = " . $pdo->quote(self::OLAP_STATUS_RECEIVED) . " THEN 'A'"
            . " WHEN {$handed} AND {$p}received_from_contractor_at IS NOT NULL THEN 'A'"
            . " WHEN {$handed} AND " . self::executedSql($pdo, $alias) . " THEN 'B'"
            . " WHEN {$handed} THEN 'C'"
            . " ELSE 'D' END)";
    }

    /**
     * «Executed» (group B for a job handed and not received) — the ONE rule, as SQL: an OLAP 203 date
     * (OlapRepository::networkDoneSql; NULL until the column exists) or an executed last action.
     */
    public static function executedSql(PDO $pdo, string $alias = 'o'): string
    {
        $p = $alias !== '' ? $alias . '.' : '';
        $actions = implode(', ', array_map([$pdo, 'quote'], self::OLAP_EXECUTED_ACTIONS));
        return '(' . OlapRepository::networkDoneSql($pdo, $alias) . " IS NOT NULL OR {$p}last_action IN ({$actions}))";
    }

    /** The same rule in PHP. */
    public static function isExecuted(?string $lastAction, ?string $networkDoneAt): bool
    {
        return ($networkDoneAt !== null && trim($networkDoneAt) !== '') || in_array((string)$lastAction, self::OLAP_EXECUTED_ACTIONS, true);
    }

    /** Why a job counts as executed: «تم إجراء 203 في <date>» first (SEC's own action), else «آخر إجراء: <action>»; NULL = not executed. */
    public static function executedReason(?string $lastAction, ?string $networkDoneAt): ?string
    {
        if ($networkDoneAt !== null && trim($networkDoneAt) !== '') {
            return self::REASON_203 . substr(trim($networkDoneAt), 0, 10);
        }
        return in_array((string)$lastAction, self::OLAP_EXECUTED_ACTIONS, true) ? 'آخر إجراء: ' . $lastAction : null;
    }

    /**
     * The same grouping for one row in PHP (used by the tests to recompute independently of SQL).
     * $certificateAmount / $receivedAt / $networkDoneAt: olap_work_orders.certificate_amount / received_from_contractor_at /
     * network_done_at.
     */
    public static function olapGroupOf(string $woStatus, ?string $lastAction, mixed $certificateAmount = null, ?string $receivedAt = null, ?string $networkDoneAt = null): string
    {
        if ($woStatus === self::OLAP_FINISHED_STATUS) {
            return '';
        }
        if (OlapRepository::isCertified($woStatus, $certificateAmount)) {
            return 'D';
        }
        if ($woStatus === self::OLAP_STATUS_RECEIVED) {
            return 'A';
        }
        if ($woStatus === self::OLAP_STATUS_HANDED) {
            if ($receivedAt !== null && trim($receivedAt) !== '') {
                return 'A';
            }
            return self::isExecuted($lastAction, $networkDoneAt) ? 'B' : 'C';
        }
        return 'D';
    }

    /**
     * The urgency formula (see the class comment). Rounded to 4 decimals.
     */
    public static function urgency(int $daysLate, int $readinessScore, bool $openBlocker): float
    {
        $late = min(max($daysLate, 0), self::LATE_CAP_DAYS) / self::LATE_CAP_DAYS;
        $ready = 1 - min(max($readinessScore, 0), 100) / 100;
        return round(self::W_LATE * $late + self::W_READY * $ready + self::W_BLOCK * ($openBlocker ? 1 : 0), 4);
    }

    /** Colour of an attention dot: red / amber / teal. */
    public static function tone(int $daysLate, bool $openBlocker, bool $openDecision): string
    {
        if ($openBlocker || $daysLate > self::RED_LATE_DAYS) {
            return 'red';
        }
        return $openDecision ? 'amber' : 'teal';
    }

    /**
     * ONE adapter over the blocker counter that exists today (wip-ag5-fixes is unifying it into one RulesEngine function;
     * switch the body here when it lands). Base counts (every caller): rule_errors = stored rule findings of severity
     * «error», unverified = BOQ lines «auto_extracted» (DashboardRepository::blockerSourceCounts, the /today tones).
     * $withGate (one order screen, needs the services): questions = the site-question approval gate
     * (SiteQuestionService::checkApprovalGate), frame = RN-061 frame markers that block (OrderFrameChecks::evaluate) — the
     * same three gates POST /orders/{id}/status applies. total = the sum that must be 0 before «اعتمد».
     *
     * @param list<int> $orderIds
     * @return array<int, array{rule_errors:int, unverified:int, questions:?int, frame:?int, total:int}>
     */
    public function openBlockers(array $orderIds, bool $withGate = false): array
    {
        $out = [];
        foreach ($this->dashRepo->blockerSourceCounts($orderIds) as $id => $c) {
            $row = ['rule_errors' => $c['rule_errors'], 'unverified' => $c['unverified'], 'questions' => null, 'frame' => null];
            if ($withGate && $this->siteQuestions !== null && $this->frameChecks !== null) {
                $row['questions'] = (int)$this->siteQuestions->checkApprovalGate($id)['unanswered_count'];
                $row['frame'] = (int)($this->frameChecks->evaluate($id)['blockers'] ?? 0);
            }
            $row['total'] = $row['rule_errors'] + $row['unverified'] + (int)$row['questions'] + (int)$row['frame'];
            $out[$id] = $row;
        }
        return $out;
    }

    /**
     * Every dot of the radar (one per work order; an OLAP job with no work order keeps its own dot), sorted by urgency.
     *
     * @return array{dots: list<array<string, mixed>>, olap_available: bool, today: string}
     */
    public function radar(): array
    {
        if ($this->radarCache !== null) {
            return $this->radarCache;
        }
        $olapAvailable = true;
        try {
            $olapRows = $this->dashRepo->getRadarOlapRows(self::olapGroupCaseSql($this->pdo), self::OLAP_FINISHED_STATUS,
                OlapRepository::stageDateSql('o'), OlapRepository::stageFieldSql('o'), OlapRepository::networkDoneSql($this->pdo, 'o'));
        } catch (PDOException $e) {
            error_log('MI PRO radar: olap_work_orders not readable: ' . $e->getMessage());
            $olapRows = [];
            $olapAvailable = false;
        }
        $dots = [];
        foreach ($olapRows as $r) {
            $woId = (int)($r['wo_id'] ?? 0);
            $key = $woId > 0 ? 'w' . $woId : 'j' . $r['wo_number'] . '|' . $r['wo_type_code'] . '|' . $r['contract_no'];
            $exact = $woId > 0 && (string)($r['wo_wo_type'] ?? '') === (string)$r['wo_type_code'];
            if (isset($dots[$key]) && (!$exact || $dots[$key]['exact'])) {
                continue; // one dot per work order: the job whose type matches the order wins
            }
            $dots[$key] = [
                'wo_id'            => $woId > 0 ? $woId : null,
                'wo_number'        => (string)$r['wo_number'],
                'wo_type'          => (string)$r['wo_type_code'],
                'group'            => (string)$r['olap_group'],
                'olap_status'      => (string)$r['wo_status'],
                'last_action'      => $r['last_action'] !== null ? (string)$r['last_action'] : null,
                'network_done_at'  => $r['network_done_at'] !== null ? (string)$r['network_done_at'] : null,
                'has_boq'          => (int)$r['has_boq'] === 1,
                'delay_days'       => $r['delay_days'] !== null ? (int)$r['delay_days'] : null,
                'stage_days'       => $r['stage_days'] !== null ? (int)$r['stage_days'] : null,
                'stage_field'      => $r['stage_field'] !== null ? (string)$r['stage_field'] : null,
                'stage_date'       => $r['stage_date'] !== null ? (string)$r['stage_date'] : null,
                'delivery_days'    => $r['delivery_days'] !== null ? (int)$r['delivery_days'] : null,
                'delivery_date'    => $r['delivery_date'] !== null ? (string)$r['delivery_date'] : null,
                'readiness'        => $r['readiness_score'] !== null ? (int)$r['readiness_score'] : null,
                'status'           => $r['status'] !== null ? (string)$r['status'] : null,
                'contractor_total' => $r['contractor_total'] !== null ? (float)$r['contractor_total'] : null,
                'consultant'       => WorkOrderRepository::consultantName($r),
                'need_decision'    => false,
                'exact'            => $exact,
            ];
        }
        foreach ($this->dashRepo->getRadarDecisionOrders() as $r) {
            $key = 'w' . (int)$r['wo_id'];
            if (!isset($dots[$key])) {
                $dots[$key] = [
                    'wo_id' => (int)$r['wo_id'], 'wo_number' => (string)$r['wo_number'], 'wo_type' => (string)$r['wo_wo_type'],
                    'group' => '', 'olap_status' => null, 'last_action' => null, 'network_done_at' => null, 'has_boq' => false, 'delay_days' => null,
                    'stage_days' => null, 'stage_field' => null, 'stage_date' => null,
                    'delivery_days' => $r['delivery_days'] !== null ? (int)$r['delivery_days'] : null,
                    'delivery_date' => $r['delivery_date'] !== null ? (string)$r['delivery_date'] : null,
                    'readiness' => $r['readiness_score'] !== null ? (int)$r['readiness_score'] : null,
                    'status' => (string)$r['status'],
                    'contractor_total' => $r['contractor_total'] !== null ? (float)$r['contractor_total'] : null,
                    'consultant' => WorkOrderRepository::consultantName($r),
                    'need_decision' => true, 'exact' => true,
                ];
            }
            $dots[$key]['need_decision'] = true;
        }

        $blockers = $this->openBlockers(array_values(array_filter(array_map(static fn(array $d): int => (int)$d['wo_id'], $dots))));
        foreach ($dots as $k => $d) {
            $b = $d['wo_id'] !== null ? ($blockers[$d['wo_id']] ?? null) : null;
            if ($d['delay_days'] !== null) {
                $days = max(0, $d['delay_days']);
                $daysSource = 'olap_work_orders.delay_days';
            } elseif ($d['stage_days'] !== null) {
                $days = max(0, $d['stage_days']);
                $daysSource = 'olap_work_orders.' . $d['stage_field'];
            } elseif ($d['delivery_days'] !== null) {
                $days = max(0, $d['delivery_days']);
                $daysSource = 'work_orders.delivery_date';
            } else {
                $days = 0;
                $daysSource = null;
            }
            $readiness = $d['readiness'] ?? 0;
            $ruleErrors = (int)($b['rule_errors'] ?? 0);
            $unverified = (int)($b['unverified'] ?? 0);
            $blocker = $ruleErrors > 0;
            $decision = $unverified > 0;
            $urgency = self::urgency($days, $readiness, $blocker);
            $attention = $d['need_decision'] || (in_array($d['group'], ['A', 'B'], true) && !$d['has_boq']);
            $angle = deg2rad((float)(crc32($d['wo_number'] . '|' . $d['wo_type']) % 360));
            $radius = round(1 - $urgency, 4);
            $dots[$k] += [
                'days_late'        => $days,
                'days_source'      => $daysSource,
                'rule_errors'      => $ruleErrors,
                'unverified'       => $unverified,
                'open_blocker'     => $blocker,
                'open_decision'    => $decision,
                'urgency'          => $urgency,
                'radius'           => $radius,
                'attention'        => $attention,
                'tone'             => $attention ? self::tone($days, $blocker, $decision) : 'faint',
                'x'                => round(50 + $radius * self::PLOT_RADIUS * cos($angle), 2),
                'y'                => round(50 + $radius * self::PLOT_RADIUS * sin($angle), 2),
            ];
        }
        $dots = array_values($dots);
        usort($dots, static fn(array $a, array $b): int => [$b['attention'], $b['urgency'], $b['contractor_total'] ?? 0.0, $a['wo_number']]
            <=> [$a['attention'], $a['urgency'], $a['contractor_total'] ?? 0.0, $b['wo_number']]);
        $shown = 0;
        foreach ($dots as &$d) {
            $d['show_label'] = $d['attention'] && $shown < self::LABELS_SHOWN;
            if ($d['show_label']) {
                $shown++;
            }
            $d['text'] = $this->dotTexts($d);
        }
        unset($d);
        $today = (string)$this->pdo->query('SELECT CURDATE()')->fetchColumn();
        return $this->radarCache = ['dots' => $dots, 'olap_available' => $olapAvailable, 'today' => $today];
    }

    /**
     * The stat cards: each {key, label, value (int|null), text, tone, source, as_of, note}. value null = the source is
     * missing → text «غير متاح».
     *
     * @return list<array<string, mixed>>
     */
    public function stats(): array
    {
        $wo = $this->dashRepo->getRadarWorkOrderCounts(self::STAGE_155);
        $radar = $this->radar();
        try {
            $grp = $this->dashRepo->getRadarOlapGroupCounts(self::olapGroupCaseSql($this->pdo), self::OLAP_FINISHED_STATUS);
        } catch (PDOException $e) {
            error_log('MI PRO radar: olap_work_orders not readable: ' . $e->getMessage());
            $grp = null;
        }
        $olapSrc = 'olap_work_orders';
        $olapAt = $grp !== null ? self::fmtDate($grp['imported_at']) : null;
        $late = count(array_filter($radar['dots'], static fn(array $d): bool => $d['days_late'] > 0));
        $card = static fn(string $key, string $label, ?int $value, string $tone, string $source, ?string $asOf, string $note = ''): array => [
            'key' => $key, 'label' => $label, 'value' => $value,
            'text' => $value !== null ? self::fmtInt($value) : null,
            'tone' => $tone, 'source' => $source, 'as_of' => $asOf, 'note' => $note,
        ];
        return [
            $card('total', 'إجمالي الأوامر', $wo['total'], 'text', 'work_orders', self::fmtDate($wo['olap_synced_at']), 'التاريخ = آخر مزامنة أولاب (olap_synced_at)'),
            $card('exec_need_boq', 'منفّذ ومحتاج مقايسة', $grp !== null ? $grp['A_no_boq'] + $grp['B_no_boq'] : null, 'red', $olapSrc, $olapAt,
                $grp !== null ? self::OLAP_GROUPS['A'] . ' ' . self::fmtInt($grp['A_no_boq']) . ' · ' . self::OLAP_GROUPS['B'] . ' ' . self::fmtInt($grp['B_no_boq']) . ' (من غير أي سطر مقايسة)' : ''),
            $card('group_c', self::OLAP_GROUPS['C'], $grp['C'] ?? null, 'teal', $olapSrc, $olapAt),
            $card('group_d', self::OLAP_GROUPS['D'], $grp['D'] ?? null, 'amber', $olapSrc, $olapAt),
            $card('late', 'متأخر', $radar['olap_available'] ? $late : null, 'red', 'olap_work_orders.delay_days، وإلا تاريخ مرحلة أولاب، وإلا work_orders.delivery_date', self::fmtDate($radar['today']),
                'من نقاط الرادار (الأوامر غير المنتهية + اللي مستنية قرار)'),
            $card('stage155', 'واقف في 155', $wo['stage155'], 'amber', 'work_orders.operational_stage = ' . self::STAGE_155,
                self::fmtDate($wo['stage155_at'] ?? $wo['today']), 'المرحلة «النماذج الفنية (222/155)»'),
        ];
    }

    /**
     * «القرارات»: the /today decision cards (DashboardRepository::getTodayDecisionCards, same tones) ordered by the radar
     * urgency of the order, then the contractor total.
     *
     * @return list<array<string, mixed>>
     */
    public function decisions(int $limit = 30): array
    {
        $byId = [];
        foreach ($this->radar()['dots'] as $d) {
            if ($d['wo_id'] !== null) {
                $byId[$d['wo_id']] = $d;
            }
        }
        $cards = [];
        foreach ($this->dashRepo->getTodayDecisionCards(50) as $c) {
            $dot = $byId[(int)$c['id']] ?? null;
            $cards[] = [
                'wo_id'       => (int)$c['id'],
                'wo_number'   => (string)$c['wo_number'],
                'wo_type'     => (string)$c['wo_type'],
                'tone'        => (string)$c['tone'],
                'tone_label'  => (string)$c['tone_label'],
                'headline'    => (string)$c['headline'],
                'why'         => (string)$c['why_text'],
                'urgency'     => $dot['urgency'] ?? 0.0,
                'urgency_text'=> $dot !== null ? self::fmtUrgency($dot['urgency']) : null,
                'total'       => (float)$c['contractor_total'],
                'total_text'  => self::fmtMoney((float)$c['contractor_total']),
            ];
        }
        usort($cards, static fn(array $a, array $b): int => [$b['urgency'], $b['total']] <=> [$a['urgency'], $a['total']]);
        $cards = array_slice($cards, 0, $limit);
        foreach ($cards as $i => &$c) {
            $c['rank_text'] = self::fmtInt($i + 1);
        }
        unset($c);
        return $cards;
    }

    /**
     * The dot of a work order (side panel), null when the order is not on the radar. Adds the official SEC line
     * (text.official: OlapRepository::summaryText of the dot's number + type).
     */
    public function pick(int $woId): ?array
    {
        foreach ($this->radar()['dots'] as $d) {
            if ($d['wo_id'] === $woId) {
                $d['text']['official'] = OlapRepository::summaryText((new OlapRepository($this->pdo))->officialState($d['wo_number'], $d['wo_type']));
                return $d;
            }
        }
        return null;
    }

    /**
     * The official SEC state of a work order (OlapRepository::forOrder) and its one-line summary — the approve flow reads
     * it here (no second reader).
     *
     * @param array<string, mixed> $order work_orders row
     * @return array{state: array<string, mixed>, text: ?string}
     */
    public function officialState(array $order): array
    {
        $state = (new OlapRepository($this->pdo))->forOrder($order);
        return ['state' => $state, 'text' => OlapRepository::summaryText($state)];
    }

    /** The «كيف يُحسب» lines (built from the constants, so the screen and the formula never disagree). */
    public static function formulaLines(): array
    {
        return [
            'الاستعجال = ' . self::W_LATE . ' × min(أيام التأخير، ' . self::LATE_CAP_DAYS . ') ÷ ' . self::LATE_CAP_DAYS
                . ' + ' . self::W_READY . ' × (1 − الجاهزية ÷ 100) + ' . self::W_BLOCK . ' × (فيه مانع مفتوح؟ 1 : 0)',
            'أيام التأخير: delay_days من أولاب لو موجودة، وإلا من تاريخ مرحلة أولاب (تاريخ الشهادة، وإلا الاستلام من المقاول، وإلا التسليم للمقاول)، وإلا من تاريخ التسليم (work_orders.delivery_date). الجاهزية: work_orders.readiness_score.',
            'المانع المفتوح: قاعدة مفتوحة بخطورة «خطأ». القرار المفتوح: بنود مستنية تأكيد D-09.',
            'المسافة من المركز = 1 − الاستعجال (الأقرب للمركز = الأكثر استعجالاً).',
            'الأحمر: مانع مفتوح أو تأخير أكتر من ' . self::RED_LATE_DAYS . ' يوم. العنبري: قرار مفتوح. التركواز: متابعة.',
            'محتاج انتباه: أمر مقايسة مستني قرار، أو أمر منفّذ (المجموعة A أو B في أولاب) من غير مقايسة. الباقي نقط باهتة من غير أسماء.',
            'منفّذ ولم يستلم (B): أمر مسلّم للمقاول من غير تاريخ استلام، وليه تاريخ إجراء 203 «الانتهاء من تنفيذ الشبكة» في أولاب، أو آخر إجراء من إجراءات التنفيذ.',
            'المعتمد (موقف أولاب «منتهي» أو ليه مبلغ شهادة إنجاز) خارج طابور المقايسات: المنتهي مش على الرادار، والباقي في D «في المستخلص/الشهادة».',
        ];
    }

    // ---------------------------------------------------------------- display strings (formatting only, no arithmetic)

    public static function fmtInt(?int $v): ?string
    {
        return $v === null ? null : number_format($v, 0, '.', ',');
    }

    public static function fmtMoney(?float $v): ?string
    {
        return $v === null ? null : number_format($v, 2, '.', ',');
    }

    public static function fmtQty(?float $v): ?string
    {
        return $v === null ? null : rtrim(rtrim(number_format($v, 3, '.', ','), '0'), '.');
    }

    public static function fmtUrgency(float $v): string
    {
        return number_format($v, 2, '.', '');
    }

    public static function fmtDate(?string $v): ?string
    {
        if ($v === null || trim($v) === '') {
            return null;
        }
        return substr(trim($v), 0, 10);
    }

    /**
     * A value box: the text (numbers in <span dir="ltr">), or — when the value is missing — the empty box with the yellow
     * dotted border and «غير موجود» (owner decision: no invented values).
     */
    public static function valueHtml(?string $text, bool $isNumber = true, string $missing = self::MISSING_TEXT): string
    {
        if ($text === null || trim($text) === '') {
            return '<span class="mp-missing">' . Security::e($missing) . '</span>';
        }
        return $isNumber ? '<span dir="ltr" class="mp-n">' . Security::e($text) . '</span>' : Security::e($text);
    }

    /**
     * Display strings of one dot (panel + title).
     *
     * @param array<string, mixed> $d
     * @return array<string, ?string>
     */
    private function dotTexts(array $d): array
    {
        $toneLabel = ['red' => 'حرج', 'amber' => 'محتاج قرار', 'teal' => 'متابعة', 'faint' => 'مفيش انتباه مطلوب'][$d['tone']];
        return [
            'tone_label'  => $toneLabel,
            'group_label' => $d['group'] !== '' ? $d['group'] . ' — ' . self::OLAP_GROUPS[$d['group']] : null,
            // why the job is «executed» (group B): the 203 date first (owner 2026-12-09), else the executed last action
            'group_reason'=> $d['group'] === 'B' ? self::executedReason($d['last_action'], $d['network_done_at']) : null,
            'days'        => $d['days_source'] !== null ? self::fmtInt($d['days_late']) : null,
            'days_source' => $d['days_source'],
            'readiness'   => self::fmtInt($d['readiness']),
            'rule_errors' => self::fmtInt($d['rule_errors']),
            'unverified'  => self::fmtInt($d['unverified']),
            'urgency'     => self::fmtUrgency($d['urgency']),
            'total'       => self::fmtMoney($d['contractor_total']),
            'delivery'    => self::fmtDate($d['delivery_date']),
            'consultant'  => $d['consultant'] !== '' ? $d['consultant'] : null, // «غير موجود» through valueHtml
            'title'       => 'أمر ' . $d['wo_number'] . ($d['wo_type'] !== '' ? ' · نوع ' . $d['wo_type'] : '') . ' · ' . $toneLabel,
        ];
    }
}
