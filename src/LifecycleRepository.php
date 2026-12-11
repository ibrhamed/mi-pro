<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * End-to-End Financial Lifecycle Repository:
 * Certificate (الشهادة) -> Extract (المستخلص) -> Collection (التحصيل)
 * Keeps every event date independent and never fabricates zeros for blank inputs.
 */
final class LifecycleRepository
{
    public const STATUSES = [
        'pending'             => 'بانتظار الشهادة',
        'certified'           => 'تم إصدار الشهادة',
        'invoiced'            => 'تم رفع المستخلص',
        'partially_collected' => 'تحصيل جزئي',
        'collected'           => 'محصّل بالكامل',
    ];

    /**
     * 12 Operational Lifecycle Stages (MI PRO tracks & records only — SEC Planning approves).
     */
    public const OPERATIONAL_STAGES = [
        'assigned'          => ['num' => 1,  'label' => 'الإسناد',                   'group' => 'field'],
        'executing'         => ['num' => 2,  'label' => 'التنفيذ بالموقع',           'group' => 'field'],
        'commissioning'     => ['num' => 3,  'label' => 'التشغيل وإطلاق التيار',     'group' => 'field'],
        'prep_boq'          => ['num' => 4,  'label' => 'إعداد المقايسة والحصر',     'group' => 'boq'],
        'approved_draft'    => ['num' => 5,  'label' => 'مسودة معتمدة للاستشاري',    'group' => 'boq'],
        'consultant_review' => ['num' => 6,  'label' => 'قيد مراجعة الاستشاري',      'group' => 'sec'],
        'uds_revision'      => ['num' => 7,  'label' => 'تعديل ومطابقة UDS',         'group' => 'sec'],
        'planning_approval' => ['num' => 8,  'label' => 'اعتماد التخطيط (SEC)',      'group' => 'sec'],
        'tech_forms'        => ['num' => 9,  'label' => 'النماذج الفنية (222/155)',  'group' => 'sec'],
        'cert_300'          => ['num' => 10, 'label' => 'الشهادة وإغلاق المواد 300', 'group' => 'finance'],
        'extract_invoiced'  => ['num' => 11, 'label' => 'المستخلص والفوترة',         'group' => 'finance'],
        'collected'         => ['num' => 12, 'label' => 'التحصيل والإغلاق (بسند SEC)', 'group' => 'finance'],
    ];

    /**
     * Step 1.11 (USER_INPUT_AUDIT #21): certificate / extract fields taken from أولاب (OLAP «موقف أوامر عمل مقاول»)
     * instead of typed — lifecycle field => olap_work_orders column. Not here (no OLAP column): certificate number,
     * extract amount, deduction, collection — those stay typed, marked «لا يوجد في أولاب».
     */
    public const OLAP_FIELDS = [
        'certificate_date'   => 'cert_date',
        'certificate_amount' => 'certificate_amount',
        'extract_no'         => 'extract_no',
        'extract_date'       => 'extract_date',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * The OLAP values of OLAP_FIELDS for this job (only the ones OLAP actually has).
     *
     * @param array<string, mixed>|null $olapJob olap_work_orders row (WorkOrderRepository::findOlapJob)
     * @return array<string, string>
     */
    public static function olapValues(?array $olapJob): array
    {
        $out = [];
        foreach (self::OLAP_FIELDS as $field => $col) {
            $v = $olapJob[$col] ?? null;
            if ($v !== null && trim((string)$v) !== '') {
                $out[$field] = trim((string)$v);
            }
        }
        return $out;
    }

    /**
     * The values saved for the lifecycle form: what the user typed, overridden by every value OLAP has (an OLAP field
     * is shown read-only and never posted). The VAT rate stays the user's optional input (owner 2026-12-07): empty =
     * CalculationEngine::DEFAULT_VAT_RATE in save(), an explicit 0 is kept.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed>|null $olapJob
     * @return array<string, mixed>
     */
    public static function withSources(array $post, ?array $olapJob): array
    {
        return array_replace($post, self::olapValues($olapJob));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByOrder(int $workOrderId): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT l.*, u.name AS updater_name
            FROM wo_financial_lifecycle l
            LEFT JOIN users u ON u.id = l.updated_by
            WHERE l.work_order_id = :wo_id
            LIMIT 1
        ");
        $stmt->execute([':wo_id' => $workOrderId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * RN-020 #3: with an AuditLogger, a saved VAT rate that differs from the previous one (the stored lifecycle rate,
     * else the order's rate, else DEFAULT_VAT_RATE on a first save) is logged as «lifecycle.vat_rate_changed».
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function save(
        int $workOrderId,
        array $post,
        int $userId,
        bool $requirePaymentEvidence = false,
        ?AuditLogger $audit = null,
        string $actorRole = ''
    ): array {
        // Typed dates / amounts: the one server-side check (Helpers::parseUserDate / parseUserNumber) — a bad value is
        // refused with a clear message (InvalidArgumentException, nothing saved), never stored as NULL / a wrong number.
        $cleanDate = static fn(string $key, string $label): ?string => Helpers::parseUserDate($post[$key] ?? null, $label);
        $num = static fn(string $key, string $label): ?float => Helpers::parseUserNumber($post[$key] ?? null, $label);

        $certNo   = trim((string)($post['certificate_no'] ?? '')) ?: null;
        $certDate = $cleanDate('certificate_date', 'تاريخ الشهادة');
        $certAmt  = $num('certificate_amount', 'مبلغ الشهادة');

        $extNo    = trim((string)($post['extract_no'] ?? '')) ?: null;
        $extDate  = $cleanDate('extract_date', 'تاريخ المستخلص');
        $extAmt   = $num('extract_amount', 'مبلغ المستخلص');

        // Previous VAT rate (stored lifecycle rate, else the order's, else the rule) and the order status, read before the
        // write — for the RN-020 audit event and the approved-order lock below
        $prevVatStmt = $this->pdo->prepare('
            SELECT l.vat_rate AS lc_rate, w.vat_rate AS wo_rate, w.status AS wo_status
            FROM work_orders w
            LEFT JOIN wo_financial_lifecycle l ON l.work_order_id = w.id
            WHERE w.id = :id
            LIMIT 1
        ');
        $prevVatStmt->execute([':id' => $workOrderId]);
        $prevVatRow = $prevVatStmt->fetch() ?: [];
        $prevVat = round((float)($prevVatRow['lc_rate'] ?? ($prevVatRow['wo_rate'] ?? CalculationEngine::DEFAULT_VAT_RATE)), 2);
        $orderApproved = (string)($prevVatRow['wo_status'] ?? '') === 'approved';

        // VAT %: optional — empty = the rule (DEFAULT_VAT_RATE), an explicit 0 is saved as 0, outside 0–100 refused; a
        // trailing «%» / «٪» is accepted («15%», «١٥٪»); rounded to 2 decimals so the stored rate is the one used.
        // Approved order (review of 13e6c32 M1): the rate is locked — the posted value is ignored and the previous kept,
        // so the printed approved totals never change.
        if ($orderApproved) {
            $vatRate = $prevVat;
        } else {
            $vatRaw = $post['vat_rate'] ?? null;
            if (is_string($vatRaw)) {
                $vatRaw = preg_replace('/\s*[%٪]\s*$/u', '', trim($vatRaw));
            }
            $vatRate = Helpers::parseUserNumber($vatRaw, 'نسبة الضريبة') ?? CalculationEngine::DEFAULT_VAT_RATE;
            if ($vatRate > 100.0) {
                throw new \InvalidArgumentException('قيمة «نسبة الضريبة» لازم تكون من 0 لـ 100 («' . $vatRate . '»).');
            }
            $vatRate = round(max(0.0, min(100.0, $vatRate)), 2);
        }
        $deduction = $num('deduction_amount', 'الخصومات') ?? 0.0;

        $baseForCalc = $extAmt ?? $certAmt;
        $calc = CalculationEngine::computeExtractTotals($baseForCalc, $vatRate, $deduction);

        $colAmt  = $num('collected_amount', 'المبلغ المحصّل');
        $colDate = $cleanDate('collection_date', 'تاريخ التحصيل');
        $payRef  = trim((string)($post['payment_evidence_ref'] ?? '')) ?: null;
        $notes   = trim((string)($post['notes'] ?? '')) ?: null;

        // Derive collection status strictly from real recorded facts
        $status = 'pending';
        if ($colAmt !== null && $colAmt > 0) {
            if ($requirePaymentEvidence && $payRef === null) {
                throw new \InvalidArgumentException('قاعدة الحوكمة: لا يُسجَّل أي أمر كـ «محصّل» دون إدخال مرجع سند الدفع أو التحويل الرسمي من الشركة السعودية للكهرباء (SEC).');
            }
            if ($calc['net_payable'] !== null && $colAmt + 0.01 >= $calc['net_payable']) {
                $status = 'collected';
            } else {
                $status = 'partially_collected';
            }
        } elseif ($extNo !== null || $extAmt !== null) {
            $status = 'invoiced';
        } elseif ($certNo !== null || $certAmt !== null) {
            $status = 'certified';
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO wo_financial_lifecycle (
                work_order_id, certificate_no, certificate_date, certificate_amount,
                extract_no, extract_date, extract_amount,
                vat_rate, deduction_amount, vat_amount, net_payable,
                collected_amount, collection_date, payment_evidence_ref, collection_status, notes, updated_by
            ) VALUES (
                :wo_id, :cno, :cdate, :camt,
                :eno, :edate, :eamt,
                :vat_r, :ded, :vat_a, :net,
                :col_a, :col_d, :pay_ref, :cst, :notes, :uid
            )
            ON DUPLICATE KEY UPDATE
                certificate_no = VALUES(certificate_no),
                certificate_date = VALUES(certificate_date),
                certificate_amount = VALUES(certificate_amount),
                extract_no = VALUES(extract_no),
                extract_date = VALUES(extract_date),
                extract_amount = VALUES(extract_amount),
                vat_rate = VALUES(vat_rate),
                deduction_amount = VALUES(deduction_amount),
                vat_amount = VALUES(vat_amount),
                net_payable = VALUES(net_payable),
                collected_amount = VALUES(collected_amount),
                collection_date = VALUES(collection_date),
                payment_evidence_ref = VALUES(payment_evidence_ref),
                collection_status = VALUES(collection_status),
                notes = VALUES(notes),
                updated_by = VALUES(updated_by)
        ");
        $stmt->execute([
            ':wo_id'   => $workOrderId,
            ':cno'     => $certNo !== null ? Helpers::strSub($certNo, 0, 80) : null,
            ':cdate'   => $certDate,
            ':camt'    => $certAmt !== null ? round($certAmt, 2) : null,
            ':eno'     => $extNo !== null ? Helpers::strSub($extNo, 0, 80) : null,
            ':edate'   => $extDate,
            ':eamt'    => $extAmt !== null ? round($extAmt, 2) : null,
            ':vat_r'   => $vatRate,
            ':ded'     => round(max(0.0, $deduction), 2),
            ':vat_a'   => $calc['vat_amount'],
            ':net'     => $calc['net_payable'],
            ':col_a'   => $colAmt !== null ? round($colAmt, 2) : null,
            ':col_d'   => $colDate,
            ':pay_ref' => $payRef !== null ? Helpers::strSub($payRef, 0, 255) : null,
            ':cst'     => $status,
            ':notes'   => $notes !== null ? Helpers::strSub($notes, 0, 1000) : null,
            ':uid'     => $userId,
        ]);

        // Also sync VAT rate & deduction on work_orders so web/Excel/PDF stay in sync — except the VAT rate of an approved
        // order (review of 13e6c32 M1: its printed approved totals use work_orders.vat_rate and must not change)
        if ($orderApproved) {
            $this->pdo->prepare('UPDATE work_orders SET deduction_amount = :da WHERE id = :id')
                ->execute([':da' => round(max(0.0, $deduction), 2), ':id' => $workOrderId]);
        } else {
            $this->pdo->prepare('UPDATE work_orders SET vat_rate = :vr, deduction_amount = :da WHERE id = :id')
                ->execute([
                    ':vr' => $vatRate,
                    ':da' => round(max(0.0, $deduction), 2),
                    ':id' => $workOrderId,
                ]);
        }

        // RN-020 #3: the VAT rate is the user's optional input — every change of it is in the audit trail
        $newVat = $vatRate;
        if ($audit !== null && abs($newVat - $prevVat) >= 0.005) {
            $audit->log(
                $workOrderId,
                'lifecycle.vat_rate_changed',
                $userId,
                $actorRole,
                ['vat_rate' => $prevVat],
                ['vat_rate' => $newVat],
                "تعديل نسبة الضريبة من {$prevVat}% إلى {$newVat}%"
            );
        }

        return $this->findByOrder($workOrderId) ?? [];
    }

    /**
     * Updates the 12-stage operational tracker on a work order (tracks & records only — SEC Planning approves).
     * Strictly forbids marking 'collected' without an official SEC payment evidence reference.
     */
    public function updateOperationalStage(
        int $workOrderId,
        string $stage,
        string $owner,
        ?string $paymentEvidenceRef,
        int $userId,
        AuditLogger $audit,
        string $actorRole
    ): void {
        if (!isset(self::OPERATIONAL_STAGES[$stage])) {
            throw new \InvalidArgumentException('مرحلة المتابعة المختارة غير صالحة.');
        }

        $existingLc = $this->findByOrder($workOrderId);
        $cleanRef = $paymentEvidenceRef !== null ? trim($paymentEvidenceRef) : '';
        $effectiveRef = $cleanRef !== '' ? $cleanRef : trim((string)($existingLc['payment_evidence_ref'] ?? ''));

        if ($stage === 'collected' && $effectiveRef === '') {
            throw new \InvalidArgumentException('لا يمكن تحويل المرحلة إلى «التحصيل والإغلاق» بدون إدخال مرجع سند الدفع أو التحويل الرسمي من الشركة السعودية للكهرباء (SEC).');
        }

        $prevStmt = $this->pdo->prepare('SELECT operational_stage, stage_owner FROM work_orders WHERE id = :id LIMIT 1');
        $prevStmt->execute([':id' => $workOrderId]);
        $prev = $prevStmt->fetch() ?: [];

        $cleanOwner = Helpers::strSub(trim($owner), 0, 120);
        $stmt = $this->pdo->prepare('UPDATE work_orders SET operational_stage = :st, stage_updated_at = CURRENT_TIMESTAMP, stage_owner = :own WHERE id = :id');
        $stmt->execute([
            ':st'  => $stage,
            ':own' => $cleanOwner !== '' ? $cleanOwner : null,
            ':id'  => $workOrderId,
        ]);

        if ($cleanRef !== '') {
            $this->pdo->prepare("
                INSERT INTO wo_financial_lifecycle (work_order_id, payment_evidence_ref, updated_by)
                VALUES (:wo, :ref, :uid)
                ON DUPLICATE KEY UPDATE payment_evidence_ref = VALUES(payment_evidence_ref), updated_by = VALUES(updated_by)
            ")->execute([
                ':wo'  => $workOrderId,
                ':ref' => Helpers::strSub($cleanRef, 0, 255),
                ':uid' => $userId,
            ]);
        }

        $stageLbl = self::OPERATIONAL_STAGES[$stage]['label'];
        $audit->log(
            $workOrderId,
            'order.operational_stage_updated',
            $userId,
            $actorRole,
            ['operational_stage' => $prev['operational_stage'] ?? null, 'stage_owner' => $prev['stage_owner'] ?? null],
            ['operational_stage' => $stage, 'stage_owner' => $cleanOwner, 'payment_evidence_ref' => $effectiveRef ?: null],
            "تحديث مرحلة المتابعة إلى: {$stageLbl}" . ($cleanOwner !== '' ? " (المسؤول: {$cleanOwner})" : '')
        );
    }

    /**
     * Imports a SEC Excel/CSV collections sheet by wo_number, flagging any conflicting amounts
     * before overwriting and requiring an evidence reference for collected rows.
     *
     * @return array{updated:int,skipped:int,conflicts:array<int,string>}
     */
    public function importCollectionsFile(
        string $filePath,
        string $extension,
        int $userId,
        AuditLogger $audit,
        string $actorRole
    ): array {
        $rows = SimpleXlsx::readFile($filePath, $extension);
        if ($rows === []) {
            return ['updated' => 0, 'skipped' => 0, 'conflicts' => []];
        }

        $colWo = $colCert = $colExt = $colColAmt = $colColDate = $colRef = null;
        $headerIdx = -1;
        foreach ($rows as $idx => $r) {
            $joined = mb_strtolower(implode(' ', array_map('strval', $r)), 'UTF-8');
            if (str_contains($joined, 'أمر') || str_contains($joined, 'work order') || str_contains($joined, 'wo_number') || str_contains($joined, 'رقم الأمر')) {
                $headerIdx = $idx;
                foreach ($r as $ci => $cell) {
                    $h = mb_strtolower(trim((string)$cell), 'UTF-8');
                    if ($colWo === null && (str_contains($h, 'أمر') || str_contains($h, 'wo') || str_contains($h, 'order'))) {
                        $colWo = $ci;
                    } elseif ($colCert === null && (str_contains($h, 'شهاد') || str_contains($h, 'cert'))) {
                        $colCert = $ci;
                    } elseif ($colExt === null && (str_contains($h, 'مستخلص') || str_contains($h, 'extract') || str_contains($h, 'invoice'))) {
                        $colExt = $ci;
                    } elseif ($colColAmt === null && (str_contains($h, 'محص') || str_contains($h, 'مدفوع') || str_contains($h, 'paid') || str_contains($h, 'collect'))) {
                        $colColAmt = $ci;
                    } elseif ($colColDate === null && (str_contains($h, 'تاريخ') || str_contains($h, 'date'))) {
                        $colColDate = $ci;
                    } elseif ($colRef === null && (str_contains($h, 'سند') || str_contains($h, 'حوال') || str_contains($h, 'مرجع') || str_contains($h, 'ref') || str_contains($h, 'evidence'))) {
                        $colRef = $ci;
                    }
                }
                break;
            }
        }
        if ($colWo === null) {
            $colWo = 0;
            $colColAmt = $colColAmt ?? 1;
            $colRef = $colRef ?? 2;
        }

        $updated = 0;
        $skipped = 0;
        $conflicts = [];
        // Phase 1 key = number + type + contract: this sheet has the number only. The order with BOQ / operational data
        // wins over its OLAP header-only twins (WorkOrderRepository::pickByNumber); two real orders on one number are
        // reported as a conflict instead of updating whichever comes first.
        $findWo = $this->pdo->prepare('SELECT id, wo_number, vat_rate, deduction_amount, operational_stage FROM work_orders WHERE wo_number = :num AND deleted_at IS NULL ORDER BY id');

        foreach ($rows as $idx => $r) {
            if ($idx <= $headerIdx) {
                continue;
            }
            $rawWo = preg_replace('/[^0-9]/', '', (string)($r[$colWo] ?? '')) ?? '';
            if (strlen($rawWo) < 7) {
                continue;
            }
            $findWo->execute([':num' => $rawWo]);
            $woRows = $findWo->fetchAll();
            $wo = WorkOrderRepository::pickByNumber($woRows);
            if ($wo === null && count($woRows) > 1) {
                $conflicts[] = "{$rawWo}: أكثر من أمر عمل بنفس الرقم (نوع/عقد مختلف) — يلزم التحديد";
                $skipped++;
                continue;
            }
            if (!is_array($wo)) {
                $skipped++;
                continue;
            }
            $woId = (int)$wo['id'];
            $existing = $this->findByOrder($woId);

            $certNo = $colCert !== null ? trim((string)($r[$colCert] ?? '')) : '';
            $extNo  = $colExt !== null ? trim((string)($r[$colExt] ?? '')) : '';
            $colAmt = $colColAmt !== null ? CalculationEngine::parseNullableNumber((string)($r[$colColAmt] ?? '')) : null;
            $colDt  = $colColDate !== null ? trim((string)($r[$colColDate] ?? '')) : '';
            $refStr = $colRef !== null ? trim((string)($r[$colRef] ?? '')) : '';

            // Detect conflicting collected amount before overwriting
            if ($existing !== null && $colAmt !== null && $existing['collected_amount'] !== null) {
                $prevAmt = (float)$existing['collected_amount'];
                if ($prevAmt > 0 && abs($prevAmt - $colAmt) > 1.0) {
                    $conflicts[] = "أمر {$rawWo}: مسجّل مسبقاً ({$prevAmt}) مقابل الملف ({$colAmt}) — لم يُستبدل تلقائياً";
                    continue;
                }
            }

            if ($colAmt !== null && $colAmt > 0 && $refStr === '') {
                $conflicts[] = "أمر {$rawWo}: مبلغ تحصيل ({$colAmt}) بلا مرجع سند SEC — تم التخطي التزاماً بضوابط التحصيل";
                continue;
            }

            $payload = [
                'certificate_no'       => $certNo !== '' ? $certNo : (string)($existing['certificate_no'] ?? ''),
                'certificate_date'     => (string)($existing['certificate_date'] ?? ''),
                'certificate_amount'   => $existing['certificate_amount'] ?? '',
                'extract_no'           => $extNo !== '' ? $extNo : (string)($existing['extract_no'] ?? ''),
                'extract_date'         => (string)($existing['extract_date'] ?? ''),
                'extract_amount'       => $existing['extract_amount'] ?? '',
                'vat_rate'             => (string)($existing['vat_rate'] ?? ($wo['vat_rate'] ?? 15)),
                'deduction_amount'     => (string)($existing['deduction_amount'] ?? ($wo['deduction_amount'] ?? 0)),
                'collected_amount'     => $colAmt !== null ? (string)$colAmt : (string)($existing['collected_amount'] ?? ''),
                'collection_date'      => preg_match('/^\d{4}-\d{2}-\d{2}$/', $colDt) ? $colDt : (string)($existing['collection_date'] ?? ''),
                'payment_evidence_ref' => $refStr !== '' ? $refStr : (string)($existing['payment_evidence_ref'] ?? ''),
                'notes'                => (string)($existing['notes'] ?? ''),
            ];
            $this->save($woId, $payload, $userId, true);
            $audit->log($woId, 'lifecycle.collections_imported', $userId, $actorRole, null, ['collected_amount' => $colAmt, 'payment_evidence_ref' => $refStr], "استيراد ملف التحصيل للأمر {$rawWo}");
            $updated++;
        }

        return ['updated' => $updated, 'skipped' => $skipped, 'conflicts' => $conflicts];
    }

    public static function operationalStageLabel(string $stage): string
    {
        return self::OPERATIONAL_STAGES[$stage]['label'] ?? 'إعداد المقايسة والحصر';
    }

    public static function statusLabel(string $status): string
    {
        return self::STATUSES[$status] ?? 'غير محدد';
    }

    // ---- batch 35: the closure engine's 4 alerts (owner's spec CLAUDE_INTEGRATION_PROMPT.md §4), read only ----

    /** spec §4 values of the HORUS register (status / engine / certificate) */
    public const CLOSURE_STATUS_ATTACHED = 'مرفق';
    public const CLOSURE_ENGINE_DONE = '✅ مستوفٍ لشروط الإغلاق';
    public const CLOSURE_ENGINE_NEEDS_300 = 'مطلوب استكمال إجراء 300';
    public const CLOSURE_CERTIFICATE_DONE = 'DONE';
    public const CLOSURE_LATE_DAYS = 60;

    /** key => [label, the record fields it reads] (spec §4, in its order) */
    public const CLOSURE_ALERTS = [
        'lower_value'       => ['⚠️ قيمة أقل', ['status', 'certificate_amount', 'estimated_amount']],
        'late'              => ['🔴 متأخر', ['engine', 'complete_155', 'assigned_date']],
        'certificate_short' => ['⚠️ شهادة ناقصة', ['status', 'complete_155', 'certificate_ok']],
        'action_300'        => ['⚠️ إجراء 300', ['status', 'engine', 'certificate', 'complete_300']],
    ];

    /** the record fields that only the HORUS register holds (no MI PRO column has them — docs/design_b35_integration_spec_2026-12-11.md §3) */
    public const CLOSURE_HORUS_FIELDS = ['status', 'engine', 'complete_155', 'complete_300', 'certificate_ok', 'certificate'];

    /** the yes / no fields of the record (normalised by closureBool) */
    public const CLOSURE_BOOL_FIELDS = ['complete_155', 'complete_300', 'certificate_ok'];

    /** batch 35 review: estimated_amount = contractor_total is a provisional mapping («مؤقت — محتاج تأكيد», design note §3) */
    public const CLOSURE_ESTIMATED_PROVISIONAL = 'مؤقت — محتاج تأكيد';

    /**
     * A yes / no value of the register: true / 1 / «1» / «نعم» / «yes» / «true» → true; false / 0 / «0» / «لا» / «no» /
     * «false» → false; null, '' (an empty cell — batch 35 review: «مش معروف») or anything else → null (unknown, never guessed).
     */
    public static function closureBool(mixed $v): ?bool
    {
        if ($v === null || is_bool($v)) {
            return $v;
        }
        $s = mb_strtolower(trim((string)$v));
        return match (true) {
            in_array($s, ['1', 'نعم', 'yes', 'true'], true) => true,
            in_array($s, ['0', 'لا', 'no', 'false'], true) => false,
            default => null,
        };
    }

    /** A Y-m-d date (the first 10 chars), or null when it is not a real calendar date — never an exception. */
    public static function closureDate(mixed $v): ?\DateTimeImmutable
    {
        $s = substr(trim((string)$v), 0, 10);
        try {
            $d = new \DateTimeImmutable($s);
        } catch (\Exception) {
            return null;
        }
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) === 1 && $d->format('Y-m-d') === $s ? $d : null;
    }

    /**
     * The normalised closure record of one order: ONLY the fields MI PRO has with a cited source (design note §3);
     * every HORUS-register field is null (unknown), never guessed.
     *  certificate_amount = olap_work_orders.certificate_amount (OLAP_FIELDS), estimated_amount = work_orders.contractor_total
     *  (CLOSURE_ESTIMATED_PROVISIONAL: «مؤقت — محتاج تأكيد»), assigned_date = olap_work_orders.delivered_to_contractor_at
     *  («تاريخ الإسناد (أولاب)», tabs/certificate.php) — an invalid date = null (closureDate).
     * $horus = the register values when a sourced one exists (none today): its yes / no fields go through closureBool.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed>|null $olapJob
     * @param array<string, mixed> $horus
     * @return array<string, mixed>
     */
    public static function closureRecord(array $order, ?array $olapJob, array $horus = []): array
    {
        $num = static fn($v): ?float => $v === null || trim((string)$v) === '' ? null : (float)$v;
        $date = self::closureDate($olapJob['delivered_to_contractor_at'] ?? '');
        $rec = array_fill_keys(self::CLOSURE_HORUS_FIELDS, null);
        foreach (self::CLOSURE_HORUS_FIELDS as $f) {
            if (array_key_exists($f, $horus)) {
                $rec[$f] = in_array($f, self::CLOSURE_BOOL_FIELDS, true) ? self::closureBool($horus[$f]) : $horus[$f];
            }
        }
        return $rec + [
            'certificate_amount' => $num($olapJob['certificate_amount'] ?? null),
            'estimated_amount'   => $num($order['contractor_total'] ?? null),
            'assigned_date'      => $date?->format('Y-m-d'),
        ];
    }

    /**
     * The 4 alerts of spec §4 on a normalised record, exactly as the spec says. A field the alert reads that is null =
     * the alert is not computed (state «unknown», with the missing fields) — nothing guessed; so is a yes / no field that is
     * not a yes / no (closureBool = null) and an invalid date (closureDate = null, never an exception). Pure: no DB, no write; it
     * never changes a status, readiness or blocker.
     *  lower_value       status = «مرفق» AND certificate_amount < estimated_amount (equal = no alert)
     *  late              engine ≠ «✅ مستوفٍ لشروط الإغلاق» AND NOT complete_155 AND (today − assigned_date) > 60 days (60 = no alert)
     *  certificate_short status = «مرفق» AND complete_155 AND NOT certificate_ok
     *  action_300        status = «مرفق» AND engine = «مطلوب استكمال إجراء 300» AND certificate = «DONE» AND NOT complete_300
     *
     * @param array<string, mixed> $rec
     * @return array<string, array{label:string, state:string, missing:list<string>}> state = on | off | unknown
     */
    public static function closureAlerts(array $rec, string $today): array
    {
        $out = [];
        foreach (self::CLOSURE_ALERTS as $key => [$label, $fields]) {
            $val = [];
            $missing = [];
            foreach ($fields as $f) {
                $v = $rec[$f] ?? null;
                $v = match (true) {
                    in_array($f, self::CLOSURE_BOOL_FIELDS, true) => self::closureBool($v),
                    $f === 'assigned_date' => self::closureDate($v ?? ''),
                    default => $v === '' ? null : $v,
                };
                if ($v === null) {
                    $missing[] = $f;
                }
                $val[$f] = $v;
            }
            $now = self::closureDate($today);
            if ($key === 'late' && $now === null && !in_array('assigned_date', $missing, true)) {
                $missing[] = 'today';
            }
            if ($missing !== []) {
                $out[$key] = ['label' => $label, 'state' => 'unknown', 'missing' => $missing];
                continue;
            }
            $attached = (string)($val['status'] ?? '') === self::CLOSURE_STATUS_ATTACHED;
            $on = match ($key) {
                'lower_value'       => $attached && (float)$val['certificate_amount'] < (float)$val['estimated_amount'],
                'late'              => (string)$val['engine'] !== self::CLOSURE_ENGINE_DONE && !$val['complete_155']
                    && (int)$val['assigned_date']->diff($now)->format('%r%a') > self::CLOSURE_LATE_DAYS,
                'certificate_short' => $attached && $val['complete_155'] && !$val['certificate_ok'],
                'action_300'        => $attached && (string)$val['engine'] === self::CLOSURE_ENGINE_NEEDS_300
                    && (string)$val['certificate'] === self::CLOSURE_CERTIFICATE_DONE && !$val['complete_300'],
            };
            $out[$key] = ['label' => $label, 'state' => $on ? 'on' : 'off', 'missing' => []];
        }
        return $out;
    }
}
