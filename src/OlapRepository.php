<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use PDOException;

/**
 * The official SEC (أولاب / OLAP) state of a work order — READ ONLY, the one reader used by the order page, the approve
 * flow, the radar and scripts/certified_vs_engine.php (owner 2026-12-09: «واوامر العمل اللي اتقبلت شهادة انجاز لها هتلاقي
 * عمود مبلغ شهادة الانجاز في تقارير الاولاب / sec وتواريخ الاجراءات»). Nothing is copied into work_orders or
 * wo_financial_lifecycle: the values stay in olap_work_orders (OlapReportImporter) and are read here by the key
 * wo_number + wo_type_code (contract_no breaks a tie).
 *
 * The dated procedure steps, in SEC order (profile: docs/olap_certificates_profile_2026-12-09.md):
 *   delivery → network done (action 203) → receipt → certificate → certificate approval → contractor confirmation →
 *   extract → finance approval.
 * A step is shown only when OLAP has its date; the days between two steps are counted from the previous dated step
 * (negative = the SEC dates are out of order, e.g. the extract dated before the contractor's confirmation).
 *
 * «Certified» (leaves the BOQ-prep queue): OLAP status «منتهي», or a certificate amount > 0.
 */
final class OlapRepository
{
    /** the two OLAP reports (references/olap/*.xlsx, imported by scripts/import_olap.php) */
    public const STATUS_REPORT = 'موقف_أوامر_عمل_مقاول.xlsx';
    public const REVIEW_REPORT = 'مراجعة_مقايسات_التوزيع.xlsx';

    public const FINISHED_STATUS = 'منتهي';

    /**
     * Procedure steps: olap_work_orders column => label, the SEC header, the reports that carry the column (the status
     * report first: OlapReportImporter::merge keeps its value and fills a blank from the review report).
     */
    public const STEPS = [
        'delivered_to_contractor_at'  => ['label' => 'التسليم للمقاول',          'header' => 'تاريخ التسليم للمقاول',              'reports' => [self::STATUS_REPORT, self::REVIEW_REPORT]],
        'network_done_at'             => ['label' => 'انتهاء تنفيذ الشبكة (203)', 'header' => 'تاريخ اجراء 203',                    'reports' => [self::REVIEW_REPORT]],
        'received_from_contractor_at' => ['label' => 'الاستلام من المقاول',      'header' => 'تاريخ الاستلام من المقاول',          'reports' => [self::STATUS_REPORT, self::REVIEW_REPORT]],
        'cert_date'                   => ['label' => 'شهادة الإنجاز',            'header' => 'تاريخ شهادة الانجاز',                'reports' => [self::STATUS_REPORT, self::REVIEW_REPORT]],
        'cert_approved_at'            => ['label' => 'اعتماد الشهادة',           'header' => 'تاريخ اعتماد شهادة الانجاز',         'reports' => [self::STATUS_REPORT, self::REVIEW_REPORT]],
        'contractor_cert_approved_at' => ['label' => 'تأكيد المقاول للشهادة',    'header' => 'تاريخ اعتماد المقاول لشهادة الانجاز', 'reports' => [self::STATUS_REPORT, self::REVIEW_REPORT]],
        'extract_date'                => ['label' => 'المستخلص',                 'header' => 'تاريخ المستخلص',                     'reports' => [self::STATUS_REPORT, self::REVIEW_REPORT]],
        'finance_approved_at'         => ['label' => 'اعتماد المالية',           'header' => 'تاريخ اعتماد المالية',               'reports' => [self::REVIEW_REPORT]],
    ];

    /** the stage the job is in, and the column whose date the stage started on (the latest of these OLAP has) */
    public const STAGE_DATE_FIELDS = ['cert_date', 'received_from_contractor_at', 'delivered_to_contractor_at'];

    /** @var array<string, list<array<string, mixed>>> */
    private array $jobsCache = [];

    /** @var array<int, bool> per PDO connection: does olap_work_orders carry network_done_at yet */
    private static array $networkColumn = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    // ------------------------------------------------------------------------------------------------ rules (static)

    /** «Certified»: OLAP status «منتهي» or a certificate amount > 0. */
    public static function isCertified(?string $woStatus, mixed $certificateAmount): bool
    {
        return trim((string)$woStatus) === self::FINISHED_STATUS || ($certificateAmount !== null && (float)$certificateAmount > 0);
    }

    /** The same rule as an SQL predicate over olap_work_orders ($alias = table alias, '' for none). */
    public static function certifiedSql(PDO $pdo, string $alias = 'o'): string
    {
        $p = $alias !== '' ? $alias . '.' : '';
        return "({$p}wo_status = " . $pdo->quote(self::FINISHED_STATUS) . " OR {$p}certificate_amount > 0)";
    }

    /**
     * SQL for olap_work_orders.network_done_at («تاريخ اجراء 203»), or NULL while the column is not there yet (a DB the
     * next scripts/import_olap.php has not reached): the radar keeps working, the 203 rule simply has no date.
     */
    public static function networkDoneSql(PDO $pdo, string $alias = 'o'): string
    {
        $k = spl_object_id($pdo);
        if (!isset(self::$networkColumn[$k])) {
            try {
                self::$networkColumn[$k] = $pdo->query("SHOW COLUMNS FROM olap_work_orders LIKE 'network_done_at'")->fetch() !== false;
            } catch (PDOException) {
                self::$networkColumn[$k] = false;
            }
        }
        return self::$networkColumn[$k] ? ($alias !== '' ? $alias . '.' : '') . 'network_done_at' : 'NULL';
    }

    /** SQL: the stage date of a job = the first of STAGE_DATE_FIELDS that OLAP has. */
    public static function stageDateSql(string $alias = 'o'): string
    {
        $p = $alias !== '' ? $alias . '.' : '';
        return 'COALESCE(' . implode(', ', array_map(static fn(string $f): string => $p . $f, self::STAGE_DATE_FIELDS)) . ')';
    }

    /** SQL: the column the stage date came from (same order as stageDateSql), NULL when none. */
    public static function stageFieldSql(string $alias = 'o'): string
    {
        $p = $alias !== '' ? $alias . '.' : '';
        $sql = 'CASE';
        foreach (self::STAGE_DATE_FIELDS as $f) {
            $sql .= " WHEN {$p}{$f} IS NOT NULL THEN '{$f}'";
        }
        return $sql . ' ELSE NULL END';
    }

    /**
     * The stage date of one job (PHP twin of stageDateSql / stageFieldSql).
     *
     * @param array<string, mixed> $job
     * @return array{field:?string, date:?string, label:?string}
     */
    public static function stageDate(array $job): array
    {
        foreach (self::STAGE_DATE_FIELDS as $f) {
            $d = self::dateOrNull($job[$f] ?? null);
            if ($d !== null) {
                return ['field' => $f, 'date' => $d, 'label' => self::STEPS[$f]['label']];
            }
        }
        return ['field' => null, 'date' => null, 'label' => null];
    }

    /**
     * The dated steps of a job in SEC order, each with the days since the previous dated step and its source report.
     *
     * @param array<string, mixed> $job olap_work_orders row
     * @return list<array{key:string, label:string, header:string, date:string, days_from_prev:?int, in_order:bool, source:string}>
     */
    public static function steps(array $job): array
    {
        $out = [];
        $prev = null;
        foreach (self::STEPS as $field => $meta) {
            $date = self::dateOrNull($job[$field] ?? null);
            if ($date === null) {
                continue;
            }
            $days = $prev !== null ? (int)(new \DateTimeImmutable($prev))->diff(new \DateTimeImmutable($date))->format('%r%a') : null;
            $out[] = [
                'key' => $field, 'label' => $meta['label'], 'header' => $meta['header'], 'date' => $date,
                'days_from_prev' => $days, 'in_order' => $days === null || $days >= 0,
                'source' => self::sourceOf((string)($job['source_files'] ?? ''), $meta['reports']),
            ];
            $prev = $date;
        }
        return $out;
    }

    /**
     * The report a value came from: the first report (of $reports) named in source_files, with its sha256 prefix;
     * a column that both reports carry adds «(أو … لو فاضي فيه)» — OlapReportImporter::merge fills a blank from it.
     *
     * @param list<string> $reports
     */
    public static function sourceOf(string $sourceFiles, array $reports): string
    {
        $parts = array_values(array_filter(array_map('trim', explode(' + ', $sourceFiles))));
        $find = static function (string $report) use ($parts): string {
            foreach ($parts as $p) {
                if (str_starts_with($p, $report)) {
                    return $p;
                }
            }
            return $report;
        };
        $src = $find($reports[0]);
        if (count($reports) > 1) {
            $src .= ' (أو ' . $reports[1] . ' لو فاضي فيه)';
        }
        return $src;
    }

    /**
     * MI PRO contractor total vs the certificate amount: diff = contractor_total − certificate, pct = diff ÷ certificate
     * × 100. NULL unless both exist (certificate > 0 and contractor_total > 0).
     *
     * @return array{certificate:float, engine:float, diff:float, pct:float}|null
     */
    public static function compareWithEngine(mixed $certificateAmount, mixed $contractorTotal): ?array
    {
        $cert = $certificateAmount !== null ? (float)$certificateAmount : 0.0;
        $eng = $contractorTotal !== null ? (float)$contractorTotal : 0.0;
        if ($cert <= 0 || $eng <= 0) {
            return null;
        }
        $diff = round($eng - $cert, 2);
        return ['certificate' => round($cert, 2), 'engine' => round($eng, 2), 'diff' => $diff, 'pct' => round($diff / $cert * 100, 2)];
    }

    /**
     * With NO certificate: the MI PRO contractor total against OLAP's labour ESTIMATE (labor_cost — an estimate, not a
     * certificate): diff = contractor_total − labor_cost, pct = diff ÷ labor_cost × 100. NULL when a certificate exists (the
     * difference is then compareWithEngine) or either amount is missing / ≤ 0. Display only (batch 28b, owner 2026-12-10:
     * «أجور أولاب … · الفرق …%» on one line); RN-040 v2 — the template computes nothing.
     *
     * @return array{estimate:float, engine:float, diff:float, pct:float}|null
     */
    public static function compareWithEstimate(mixed $certificateAmount, mixed $laborCost, mixed $contractorTotal): ?array
    {
        if ($certificateAmount !== null && (float)$certificateAmount > 0) {
            return null;
        }
        $est = $laborCost !== null ? (float)$laborCost : 0.0;
        $eng = $contractorTotal !== null ? (float)$contractorTotal : 0.0;
        if ($est <= 0 || $eng <= 0) {
            return null;
        }
        $diff = round($eng - $est, 2);
        return ['estimate' => round($est, 2), 'engine' => round($eng, 2), 'diff' => $diff, 'pct' => round($diff / $est * 100, 2)];
    }

    // ------------------------------------------------------------------------------------------------ reads

    /**
     * Every OLAP job carrying this work-order number (empty when none or when olap_work_orders does not exist).
     *
     * @return list<array<string, mixed>>
     */
    public function jobsForNumber(string $woNumber): array
    {
        $woNumber = trim($woNumber);
        if (isset($this->jobsCache[$woNumber])) {
            return $this->jobsCache[$woNumber];
        }
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM olap_work_orders WHERE wo_number = :w ORDER BY wo_type_code, contract_no');
            $stmt->execute([':w' => $woNumber]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            $rows = []; // staging table not created (migration 007 not applied)
        }
        return $this->jobsCache[$woNumber] = $rows;
    }

    /**
     * The OLAP job of number + type (exact type; several contracts → the given contract, else none). NULL = not found
     * or ambiguous — never another type's job.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $woNumber, string $woType, ?string $contractNo = null): ?array
    {
        $byType = array_values(array_filter($this->jobsForNumber($woNumber), static fn(array $j): bool => (string)$j['wo_type_code'] === trim($woType)));
        if (count($byType) > 1 && $contractNo !== null) {
            $byType = array_values(array_filter($byType, static fn(array $j): bool => (string)$j['contract_no'] === trim($contractNo)));
        }
        return count($byType) === 1 ? $byType[0] : null;
    }

    /**
     * The official SEC state of number + type: found=false (with the other OLAP types of the number) when OLAP has no
     * job of that type.
     *
     * @return array<string, mixed>
     */
    public function officialState(string $woNumber, string $woType, ?string $contractNo = null): array
    {
        $job = $this->find($woNumber, $woType, $contractNo);
        $others = [];
        foreach ($this->jobsForNumber($woNumber) as $j) {
            if ($job === null || (string)$j['wo_type_code'] !== (string)$job['wo_type_code'] || (string)$j['contract_no'] !== (string)$job['contract_no']) {
                $others[] = ['wo_type' => (string)$j['wo_type_code'], 'contract_no' => (string)$j['contract_no'], 'status' => self::textOrNull($j['wo_status'] ?? null)];
            }
        }
        $base = ['found' => $job !== null, 'wo_number' => trim($woNumber), 'wo_type' => trim($woType), 'other_jobs' => $others];
        if ($job === null) {
            return $base;
        }
        $num = static fn(string $k): ?float => isset($job[$k]) && $job[$k] !== null && $job[$k] !== '' ? (float)$job[$k] : null;
        return $base + [
            'contract_no'          => (string)$job['contract_no'],
            'status'               => self::textOrNull($job['wo_status'] ?? null),
            'state'                => self::textOrNull($job['wo_state'] ?? null),
            'disbursement_status'  => self::textOrNull($job['disbursement_status'] ?? null),
            'certified'            => self::isCertified($job['wo_status'] ?? null, $job['certificate_amount'] ?? null),
            'certificate_amount'   => $num('certificate_amount'),
            'labor_cost'           => $num('labor_cost'),
            'cert_date'            => self::dateOrNull($job['cert_date'] ?? null),
            'extract_no'           => self::textOrNull($job['extract_no'] ?? null),
            'extract_date'         => self::dateOrNull($job['extract_date'] ?? null),
            'penalty_amount'       => $num('penalty_amount'),
            'penalty_pct'          => $num('penalty_pct'),
            'delay_days'           => isset($job['delay_days']) && $job['delay_days'] !== null ? (int)$job['delay_days'] : null,
            'last_action'          => self::textOrNull($job['last_action'] ?? null),
            'last_action_at'       => self::dateOrNull($job['last_action_at'] ?? null),
            'current_party'        => self::textOrNull($job['current_party'] ?? null),
            'stage'                => self::stageDate($job),
            'steps'                => self::steps($job),
            'source_files'         => (string)($job['source_files'] ?? ''),
            'imported_at'          => self::dateOrNull($job['imported_at'] ?? null),
            'amount_source'        => self::sourceOf((string)($job['source_files'] ?? ''), [self::STATUS_REPORT, self::REVIEW_REPORT]),
            'review_source'        => self::sourceOf((string)($job['source_files'] ?? ''), [self::REVIEW_REPORT]),
        ];
    }

    /**
     * officialState() of a work_orders row + the MI PRO contractor total next to the certificate amount.
     *
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    public function forOrder(array $order): array
    {
        $s = $this->officialState((string)($order['wo_number'] ?? ''), (string)($order['wo_type'] ?? ''), isset($order['contract_no']) ? (string)$order['contract_no'] : null);
        // 0 = no BOQ priced yet (header-only order): shown as missing, never as a 0 next to the certificate
        $s['engine_total'] = isset($order['contractor_total']) && (float)$order['contractor_total'] > 0 ? (float)$order['contractor_total'] : null;
        $s['engine_compare'] = $s['found'] ? self::compareWithEngine($s['certificate_amount'], $s['engine_total']) : null;
        $s['estimate_compare'] = $s['found'] ? self::compareWithEstimate($s['certificate_amount'], $s['labor_cost'], $s['engine_total']) : null;
        return $s;
    }

    /**
     * One line for the approve flow / the radar panel: «status · أجور الشهادة <amount> ر.س بتاريخ <date>» (the certificate
     * amount = the labour cost, profile §2), else
     * «status · <stage> <date>». NULL when OLAP has no job of that type.
     *
     * @param array<string, mixed> $s officialState()
     */
    public static function summaryText(array $s): ?string
    {
        if (empty($s['found'])) {
            return null;
        }
        $parts = [$s['status'] ?? 'بدون موقف'];
        if (($s['certificate_amount'] ?? null) !== null && $s['certificate_amount'] > 0) {
            $parts[] = 'أجور الشهادة ' . number_format((float)$s['certificate_amount'], 2, '.', ',') . ' ر.س' . ($s['cert_date'] !== null ? ' بتاريخ ' . $s['cert_date'] : '');
        } elseif (($s['stage']['date'] ?? null) !== null) {
            $parts[] = $s['stage']['label'] . ' ' . $s['stage']['date'];
        }
        return implode(' · ', $parts);
    }

    private static function dateOrNull(mixed $v): ?string
    {
        $t = trim((string)$v);
        return $t === '' ? null : substr($t, 0, 10);
    }

    private static function textOrNull(mixed $v): ?string
    {
        $t = trim((string)$v);
        return $t === '' ? null : $t;
    }
}
