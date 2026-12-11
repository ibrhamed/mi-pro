<?php
declare(strict_types=1);

namespace MiPro;

/**
 * MI PRO Unified Versioned Engineering & Financial Calculation Engine (Principle 6, 4, 12, 13).
 * Single authoritative source for:
 *  - Nullable numeric parsing (blank stays NULL, never coerced to 0)
 *  - Line-item & order totals (Contractor, Consultant, Deductions, VAT 15%, Net Payable)
 *  - Proactive Smart Next-Step guidance (الخطوة التالية المقترحة)
 */
final class CalculationEngine
{
    public const ENGINE_VERSION = 'MI-PRO-ENG-2026.1';
    public const DEFAULT_VAT_RATE = 15.0;

    /**
     * Parses a user/spreadsheet numeric string WITHOUT coercing blanks into 0.
     * Returns NULL when input is empty or non-numeric.
     */
    public static function parseNullableNumber(?string $raw): ?float
    {
        if ($raw === null) {
            return null;
        }
        $clean = str_replace([',', '٬', ' ', 'ر.س', 'SAR'], '', trim($raw));
        if ($clean === '') {
            return null;
        }
        $clean = strtr($clean, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٫' => '.',
        ]);
        return is_numeric($clean) ? round((float)$clean, 3) : null;
    }

    /**
     * Computes exact line total. Returns NULL if quantity or unit price is missing.
     */
    public static function computeLineTotal(?float $quantity, ?float $unitPrice): ?float
    {
        if ($quantity === null || $unitPrice === null) {
            return null;
        }
        return round($quantity * $unitPrice, 2);
    }

    /**
     * V-35 Quantity Magnitude Guard (AC-12):
     * Prevents item/material codes (e.g. 305010953 or 8121008) or physically impossible
     * numbers from ever entering BOQ quantities or materials.
     *
     * Returns NULL when valid, or an Arabic blocking explanation when invalid.
     */
    public static function validateQuantityMagnitude(float $qty, string $code = '', string $unit = ''): ?string
    {
        if (!is_finite($qty) || $qty <= 0.0) {
            return 'قاعدة V-35: يجب أن تكون الكمية رقماً موجباً أكبر من صفر.';
        }

        // A «%» line (301010307 / 301010308 / 801000001 … «النسبة الإضافية …») carries the SAR base amount as its quantity
        // (TrenchCalcEngine R-09: quantity = base in riyals, price = the rate) — a money base, not a count or a length: none
        // of the 100,000 / count-unit / code-pattern limits apply, only a positive finite amount up to PERCENT_BASE_MAX_SAR.
        if (self::isPercentUnit($unit)) {
            if ($qty > self::PERCENT_BASE_MAX_SAR) {
                $ctx = $code !== '' ? " للبند {$code}" : '';
                return "قاعدة V-35: أساس النسبة ({$qty} ر.س){$ctx} يتجاوز الحد المعقول (100,000,000 ر.س) — يُرجى التحقق من الرقم.";
            }
            return null;
        }

        $intVal = (int)round($qty);
        $isNearInt = abs($qty - (float)$intVal) < 0.0001;
        $strInt = (string)$intVal;

        // Pattern check: 7-digit SEC material code (8xxxxxx) or 9-digit SEC item/WO code
        if ($qty >= 1000000.0 || ($isNearInt && preg_match('/^(?:8\d{6}|[1-7]\d{8}|9\d{8})$/', $strInt) === 1)) {
            $ctx = $code !== '' ? " للبند/المادة {$code}" : '';
            return "قاعدة V-35 (حماية الشذوذ): الكمية المدخلة ({$qty}){$ctx} تبدو كرقم كود مادة أو بند وليست كمية حقيقية — تم رفض الإدخال تلقائياً.";
        }

        $u = strtoupper(trim($unit));
        if ($u !== '' && in_array($u, self::COUNT_UNITS, true) && $qty > 10000.0) {
            $ctx = $code !== '' ? " للبند {$code}" : '';
            return "قاعدة V-35: الكمية ({$qty} {$unit}){$ctx} تتجاوز الحد الأقصى المعقول للوحدات العددية (10,000) — راجع القراءة.";
        }

        if ($qty > 100000.0) {
            $ctx = $code !== '' ? " للبند {$code}" : '';
            return "قاعدة V-35: الكمية ({$qty}){$ctx} تتجاوز الحد الهندسي المعقول (100,000) — يُرجى التحقق من الرقم.";
        }

        return null;
    }

    /** V-35: cap of the SAR base amount a «%» line carries as its quantity (100,000,000 SAR). */
    public const PERCENT_BASE_MAX_SAR = 100000000.0;

    /** A percentage line: catalog unit «%» (contract_items.unit; Arabic «٪» accepted). */
    public static function isPercentUnit(string $unit): bool
    {
        return in_array(trim($unit), ['%', '٪'], true);
    }

    /** Units counted in whole pieces (V-35; the materials-tab VAR shows them with no decimals). Upper-cased. */
    public const COUNT_UNITS = ['EA', 'KIT', 'NO', 'SET', 'LOT', 'عدد', 'قطعة', 'طقم'];

    /**
     * Decision D4 (owner 2026-12-10, panel 13a): a BOQ line kept on the order but not counted in its totals — its reason
     * in wo_boq_items.excluded_from_total (migration 072; NULL / '' = counted). A lab / VLF line added earlier with no
     * certificate is «مضافة سابقاً بدون شهادة»; «+» on the panel counts it again (the column back to NULL).
     */
    public const EXCLUDED_COLUMN = 'excluded_from_total';
    public const EXCLUDED_NO_CERTIFICATE = 'مضافة سابقاً بدون شهادة';

    public static function isExcludedFromTotal(array $item): bool
    {
        return trim((string)($item[self::EXCLUDED_COLUMN] ?? '')) !== '';
    }

    /**
     * The SQL condition of a counted line, the same test as isExcludedFromTotal (review L6: '' / blanks = NULL = counted):
     * `$alias` = the table alias with its dot («b.»), '' = none. Only on a database that has the column (migration 072).
     */
    public static function countedSql(string $alias = ''): string
    {
        $c = $alias . self::EXCLUDED_COLUMN;
        return "({$c} IS NULL OR TRIM({$c}) = '')";
    }

    /**
     * The lines that count in the totals (every export / print lists these only, so its lines add up to its totals).
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @return array<int, array<string, mixed>>
     */
    public static function countedItems(array $boqItems): array
    {
        return array_values(array_filter($boqItems, static fn(array $i): bool => !self::isExcludedFromTotal($i)));
    }

    /**
     * Single unified financial aggregation used identically by Web UI, Excel, and PDF.
     * A line excluded from the totals (isExcludedFromTotal, decision D4) is in none of the sums or counts — only in
     * excluded_count / excluded_contractor / excluded_consultant. unverified_contractor / unverified_consultant = the value
     * of the counted lines nobody reviewed yet (auto_extracted), shown in the order header.
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @return array{
     *   engine_version:string,
     *   items_count:int,
     *   contractor_subtotal:float,
     *   consultant_subtotal:float,
     *   deduction_amount:float,
     *   taxable_base:float,
     *   vat_rate:float,
     *   vat_amount:float,
     *   contractor_grand_total:float,
     *   unpriced_count:int,
     *   unverified_count:int,
     *   verified_count:int,
     *   unverified_contractor:float,
     *   unverified_consultant:float,
     *   excluded_count:int,
     *   excluded_contractor:float,
     *   excluded_consultant:float
     * }
     */
    public static function summarizeBoq(
        array $boqItems,
        float $vatRate = self::DEFAULT_VAT_RATE,
        float $deductionAmount = 0.0
    ): array {
        $contractorSubtotal = 0.0;
        $consultantSubtotal = 0.0;
        $unpricedCount = 0;
        $unverifiedCount = 0;
        $verifiedCount = 0;
        $unverifiedC = 0.0;
        $unverifiedS = 0.0;
        $excludedCount = 0;
        $excludedC = 0.0;
        $excludedS = 0.0;
        $countedItems = 0;

        foreach ($boqItems as $item) {
            $qty = isset($item['quantity']) && $item['quantity'] !== null ? (float)$item['quantity'] : null;
            $cPrice = array_key_exists('contractor_unit_price', $item) && $item['contractor_unit_price'] !== null
                ? (float)$item['contractor_unit_price']
                : null;
            $sPrice = array_key_exists('consultant_unit_price', $item) && $item['consultant_unit_price'] !== null
                ? (float)$item['consultant_unit_price']
                : null;

            $cLine = self::computeLineTotal($qty, $cPrice);
            $sLine = self::computeLineTotal($qty, $sPrice);

            if (self::isExcludedFromTotal($item)) {
                $excludedCount++;
                $excludedC = round($excludedC + (float)($cLine ?? 0.0), 2);
                $excludedS = round($excludedS + (float)($sLine ?? 0.0), 2);
                continue;
            }
            $countedItems++;

            if ($cPrice === null || $cPrice <= 0) {
                $unpricedCount++;
            }
            if ($cLine !== null) {
                $contractorSubtotal = round($contractorSubtotal + $cLine, 2);
            }
            if ($sLine !== null) {
                $consultantSubtotal = round($consultantSubtotal + $sLine, 2);
            }

            $vState = (string)($item['verification_state'] ?? 'user_reviewed');
            if ($vState === 'auto_extracted') {
                $unverifiedCount++;
                $unverifiedC = round($unverifiedC + (float)($cLine ?? 0.0), 2);
                $unverifiedS = round($unverifiedS + (float)($sLine ?? 0.0), 2);
            } else {
                $verifiedCount++;
            }
        }

        $deduction = round(max(0.0, $deductionAmount), 2);
        $taxableBase = round(max(0.0, $contractorSubtotal - $deduction), 2);
        $vat = round($taxableBase * ($vatRate / 100.0), 2);
        $grandTotal = round($taxableBase + $vat, 2);

        return [
            'engine_version'         => self::ENGINE_VERSION,
            'items_count'            => $countedItems,
            'contractor_subtotal'    => $contractorSubtotal,
            'consultant_subtotal'    => $consultantSubtotal,
            'deduction_amount'       => $deduction,
            'taxable_base'           => $taxableBase,
            'vat_rate'               => round($vatRate, 2),
            'vat_amount'             => $vat,
            'contractor_grand_total' => $grandTotal,
            'unpriced_count'         => $unpricedCount,
            'unverified_count'       => $unverifiedCount,
            'verified_count'         => $verifiedCount,
            'unverified_contractor'  => $unverifiedC,
            'unverified_consultant'  => $unverifiedS,
            'excluded_count'         => $excludedCount,
            'excluded_contractor'    => $excludedC,
            'excluded_consultant'    => $excludedS,
        ];
    }

    /**
     * Computes certificate/extract financial figures from an explicit base amount.
     *
     * @return array{vat_amount:?float,net_payable:?float}
     */
    public static function computeExtractTotals(?float $baseAmount, float $vatRate, float $deductionAmount): array
    {
        if ($baseAmount === null) {
            return ['vat_amount' => null, 'net_payable' => null];
        }
        $taxable = round(max(0.0, $baseAmount - max(0.0, $deductionAmount)), 2);
        $vat = round($taxable * ($vatRate / 100.0), 2);
        return [
            'vat_amount'  => $vat,
            'net_payable' => round($taxable + $vat, 2),
        ];
    }

    /**
     * The figures of the certificate print (/export/certificate): summarizeBoq() with the lifecycle's VAT rate and
     * deduction (else the order's), the collected amount (null = 0) and what remains (never below 0). Moved out of
     * templates/orders/export_certificate.php (review of batch 2: no calculation in a template) — same formulas.
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<string, mixed> $order
     * @param array<string, mixed>|null $lifecycle
     * @return array{fin:array<string, mixed>, collected:float, remaining:float}
     */
    public static function certificateSummary(array $boqItems, array $order, ?array $lifecycle): array
    {
        $vatRate = (float)($lifecycle['vat_rate'] ?? ($order['vat_rate'] ?? self::DEFAULT_VAT_RATE));
        $deduction = (float)($lifecycle['deduction_amount'] ?? ($order['deduction_amount'] ?? 0.0));
        $fin = self::summarizeBoq($boqItems, $vatRate, $deduction);
        $collected = isset($lifecycle['collected_amount']) && $lifecycle['collected_amount'] !== null ? (float)$lifecycle['collected_amount'] : 0.0;
        return ['fin' => $fin, 'collected' => $collected, 'remaining' => round(max(0.0, $fin['contractor_grand_total'] - $collected), 2)];
    }

    /**
     * Proactive Smart Next-Step Advisor (Principles 1 & 13).
     * Inspects live order state and returns the exact next action for the engineer.
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $documents
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $warnings
     * @param array<string, mixed>|null $lifecycle
     * @return array{stage:string,title:string,description:string,action_label:string,action_url:string,tone:string}
     */
    public static function recommendNextStep(
        array $order,
        array $documents,
        array $boqItems,
        array $warnings,
        ?array $lifecycle,
        int $answeredSiteCount,
        int $totalSiteCount
    ): array {
        $id = (int)$order['id'];
        $status = (string)$order['status'];

        $errors = 0;
        foreach ($warnings as $w) {
            if (($w['severity'] ?? '') === 'error') {
                $errors++;
            }
        }

        $unverified = 0;
        foreach (self::countedItems($boqItems) as $bi) { // review M-A: a line out of the totals is not «unreviewed»
            if (($bi['verification_state'] ?? '') === 'auto_extracted') {
                $unverified++;
            }
        }

        if ($status === 'approved') {
            $colStatus = (string)($lifecycle['collection_status'] ?? 'pending');
            if ($colStatus === 'pending') {
                return [
                    'stage'        => 'الشهادة والمستخلص',
                    'title'        => 'الأمر معتمد — سجّل بيانات الشهادة (Certificate)',
                    'description'  => 'تم اعتماد المقايسة وقفل النسخة. انتقل لتوثيق رقم وتاريخ الشهادة ثم المستخلص والتحصيل.',
                    'action_label' => 'فتح التسليم والمستخلص',
                    'action_url'   => Helpers::url('/orders/' . $id . '?tab=log'),
                    'tone'         => 'info',
                ];
            }
            if ($colStatus === 'certified') {
                return [
                    'stage'        => 'المستخلص والفوترة',
                    'title'        => 'تم إصدار الشهادة — أدخل بيانات المستخلص والضريبة',
                    'description'  => 'الشهادة مسجّلة؛ أكمل رقم المستخلص وتاريخه ليحسب النظام الضريبة والصافي المستحق.',
                    'action_label' => 'تسجيل المستخلص',
                    'action_url'   => Helpers::url('/orders/' . $id . '?tab=log'),
                    'tone'         => 'info',
                ];
            }
            if ($colStatus === 'invoiced' || $colStatus === 'partially_collected') {
                return [
                    'stage'        => 'التحصيل',
                    'title'        => 'المستخلص قيد التحصيل — وثّق الدفعة المستلمة',
                    'description'  => 'سجّل المبلغ المحصّل وتاريخ التحصيل لإغلاق دورة أمر العمل مالياً بالكامل.',
                    'action_label' => 'تحديث التحصيل',
                    'action_url'   => Helpers::url('/orders/' . $id . '?tab=log'),
                    'tone'         => 'warning',
                ];
            }
            return [
                'stage'        => 'مكتمل ومحصّل',
                'title'        => 'اكتملت دورة أمر العمل حتى التحصيل الكامل',
                'description'  => 'المقايسة معتمدة ومقفلة والشهادة والمستخلص والتحصيل موثّقة بالكامل.',
                'action_label' => 'تصدير النموذج الرسمي',
                'action_url'   => Helpers::url('/orders/' . $id . '/export/xlsx'),
                'tone'         => 'success',
            ];
        }

        if ($documents === []) {
            return [
                'stage'        => '١. الاستلام والمرفقات',
                // RN-027 بند 1: نموذج حساب الكميات مخرج النظام — ما بيتطلبش من المستخدم
                // batch 32 (G2): SAP is optional (board item 5) — the sources asked for are the sketch, the UDS balance and the warehouse statement
                'title'        => 'ارفع مستندات أمر العمل (الكروكي / موازنة المواد / بيان المستودع)',
                'description'  => 'لم تُرفق مستندات بعد؛ رفع الكروكي وموازنة مواد UDS وبيان المستودع يتيح الاستخراج الآلي ورفع نسبة الجاهزية. صرفية SAP اختيارية لما تيجي.',
                'action_label' => 'رفع المستندات',
                'action_url'   => Helpers::url('/orders/' . $id . '?tab=documents'),
                'tone'         => 'warning',
            ];
        }

        if ($boqItems === []) {
            return [
                'stage'        => '٢. حساب الكميات والمقايسة',
                'title'        => 'جهّز بيان الأعمال عبر جدول الحفريات أو الكتالوج',
                'description'  => 'بيان الأعمال فارغ حالياً؛ أدخل مقاطع الحفر لتوليد البنود تلقائياً بقواعد العقد (R-04..R-11) أو أضفها من الكتالوج.',
                'action_label' => 'فتح حساب الكميات',
                'action_url'   => Helpers::url('/orders/' . $id . '?tab=quantities'),
                'tone'         => 'warning',
            ];
        }

        if ($unverified > 0) {
            return [
                'stage'        => '٣. التحقق البشري من القراءة الآلية',
                'title'        => "يوجد {$unverified} بند مستخرج آلياً بانتظار تأكيدك البشري",
                'description'  => 'عملاً بمبدأ الحوكمة (قاعدة D-09): لا تتحول القراءة الآلية إلى كمية معتمدة قبل مراجعتها وتأكيدها.',
                'action_label' => 'مراجعة وتأكيد البنود',
                'action_url'   => Helpers::url('/orders/' . $id . '?tab=boq'),
                'tone'         => 'warning',
            ];
        }

        if ($errors > 0) {
            return [
                'stage'        => '٤. معالجة الأخطاء الحرجة',
                'title'        => "عالج {$errors} خطأ حرج يمنع الاعتماد النهائي",
                'description'  => 'محرّك القواعد يمنع الاعتماد عند وجود تعارضات حرجة أو بنود غير مسعّرة.',
                'action_label' => 'فتح المراجعة والتنبيهات',
                'action_url'   => Helpers::url('/orders/' . $id . '?tab=review'),
                'tone'         => 'error',
            ];
        }

        if ($answeredSiteCount < $totalSiteCount) {
            return [
                'stage'        => '٤. استكمال أسئلة الموقع',
                'title'        => 'أكمل أسئلة الموقع المتبقية (' . $answeredSiteCount . '/' . $totalSiteCount . ')',
                'description'  => 'حسم أسئلة الموقع يضمن عدم نسيان بنود ميدانية مثل الرفع المساحي ومواسير التقاطعات.',
                'action_label' => 'الإجابة على أسئلة الموقع',
                'action_url'   => Helpers::url('/orders/' . $id . '?tab=review'),
                'tone'         => 'info',
            ];
        }

        if ($status === 'review') {
            return [
                'stage'        => '٥. الرفع للاعتماد',
                'title'        => 'لا توجد أخطاء مانعة — ارفع الأمر إلى «جاهزة للاعتماد»',
                'description'  => 'جميع البنود مؤكدة ولا توجد أخطاء حرجة. يمكنك تحويل الحالة إلى جاهزة للاعتماد.',
                'action_label' => 'الانتقال للتسليم والاعتماد',
                'action_url'   => Helpers::url('/orders/' . $id . '?tab=log'),
                'tone'         => 'success',
            ];
        }

        return [
            'stage'        => '٥. الاعتماد النهائي',
            'title'        => 'أمر العمل جاهز للاعتماد وإصدار النسخة المقفلة',
            'description'  => 'بإمكان صاحب صلاحية الاعتماد قفل النسخة الآن والانتقال مباشرة إلى الشهادة والمستخلص.',
            'action_label' => 'فتح بوابة الاعتماد',
            'action_url'   => Helpers::url('/orders/' . $id . '?tab=log'),
            'tone'         => 'success',
        ];
    }
}
