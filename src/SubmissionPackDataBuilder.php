<?php
declare(strict_types=1);

namespace MiPro;

/**
 * Single Source of Truth for Official SEC Submission Packs (Stage 2):
 * Consumed by ExportService (12-Sheet Excel), export_form155.php, and export_full_pack.php.
 * Eliminates all duplicated Form 155, Pre-155 (23-item), SEC-26 (13-item), and SEC-08 (7-item) arrays.
 */
final class SubmissionPackDataBuilder
{
    /**
     * Official Form 155 field-verification steps.
     *
     * @return array<int, array{code:string,label:string,note:string}>
     */
    public static function form155Steps(float $totalTrenchLen = 0.0): array
    {
        return [
            ['code' => '205', 'label' => 'الانتهاء من تركيب المحطة / المحول / الكابلات', 'note' => ''],
            ['code' => '211', 'label' => 'فحص المعدات واختبارات العزل والضغط العالي بالموقع', 'note' => ''],
            ['code' => '213', 'label' => 'ربط كابلات المشترك / التغذية', 'note' => ''],
            ['code' => '203', 'label' => 'تمتير الحفرية ومطابقتها مع الكروكي (As-Built)', 'note' => $totalTrenchLen > 0 ? ("إجمالي الحفر: {$totalTrenchLen} م") : ''],
            ['code' => '190', 'label' => 'انتهاء التركيبات وإيصال الخدمة الكهربائية', 'note' => ''],
            ['code' => '200', 'label' => 'إدخال بيانات العدادات وتحديث نظم المعلومات الجغرافية (GIS)', 'note' => ''],
            ['code' => '206', 'label' => 'الانتهاء من تشغيل المعدات', 'note' => ''],
            ['code' => '—',   'label' => 'إطلاق التيار', 'note' => ''],
        ];
    }

    /**
     * Official SEC-26 Site Infraction Form (13 standardized items, Arabic + English).
     *
     * @return array<int, array{num:int,ar:string,en:string}>
     */
    public static function sec26Items(): array
    {
        $rows = [
            ['تمت الحفريات وفق المواصفات الفنية.', 'EXCAVATION DONE AS PER SPECIFICATIONS'],
            ['تم تسوير الموقع بحواجز الحماية حسب مواصفات الشركة.', 'WORKSITE SECURED PROPERLY'],
            ['توجد لوحة معدنية عليها شعار الشركة واسم المقاول.', 'CONTRACTOR SIGNBOARD WITH SEC LOGO'],
            ['توجد مواد الدفان المطلوبة في الموقع.', 'BACKFILL MATERIAL AVAILABLE AT SITE'],
            ['تم إزالة مخلفات الحفر من الموقع.', 'HAUL AND DISPOSE EXCAVATED MATERIAL'],
            ['جاهزية حفرية الوصلات مع وجود الخيمة.', 'JOINTBAY READY WITH TENT PROVIDED'],
            ['التزام عمالة المقاول بأدوات السلامة الشخصية.', 'LABORS EQUIPPED WITH SAFETY TOOLS'],
            ['التزام عمال المقاول بارتداء الزي الموحد.', 'CONTRACTORS STAFF WITH SIMILAR UNIFORM'],
            ['إحاطة الحفريات الطويلة بالإنارة المطلوبة.', 'LONG EXCAVATIONS PROPERLY ILLUMINATED'],
            ['وجود لوحات التحذير في المكان المطلوب.', 'DANGER SIGNS POSTED AT REQUIRED PLACES'],
            ['إغلاق باب المحطة وقفله بعد الانتهاء.', 'SUBSTATION DOOR AT WORKSITE LOCKED'],
            ['الالتزام بمواعيد برنامج العمل.', 'WORK SCHEDULE FOLLOWED'],
            ['بطاقات التعميد (اللحام) سارية المفعول.', 'JOINTER CERTIFICATES VALID'],
        ];
        $out = [];
        foreach ($rows as $idx => [$ar, $en]) {
            $out[] = ['num' => $idx + 1, 'ar' => $ar, 'en' => $en];
        }
        return $out;
    }

    /**
     * Official SEC-08 Substation Earthing Form (7 standardized items, Arabic + English).
     *
     * @return array<int, array{num:int,ar:string,en:string}>
     */
    public static function sec08Items(): array
    {
        $rows = [
            ['هل رأس قضيب التأريض على عمق 50 سم من سطح الأرض؟', 'Is Earthing Rod depth 50 cm from ground level?'],
            ['هل تم غرس قضيب التأريض بشكل جيد؟', 'Is Earth Rod properly driven?'],
            ['هل تم توصيل قضبان التأريض بسلك التأريض الرئيسي؟', 'Is Earth Rods interconnected properly?'],
            ['هل تم غرس العدد الكافي من قضبان التأريض والدك حولها؟', 'Is Compaction around earth plate done properly?'],
            ['هل قياس مقاومة الأرضي أقل من (5) أوم بدون غمر بالماء؟', 'Is Earthing value less than 5 OHM (no water)?'],
            ['هل سلك التأريض الرئيسي سليم بدون جروح أو وصلات؟', 'Is Main Earthing Cable free of damage/joints?'],
            ['هل تم توصيل جميع المعدات والأبواب بالتوازي مع التأريض؟', 'Are all equipment and doors interconnected?'],
        ];
        $out = [];
        foreach ($rows as $idx => [$ar, $en]) {
            $out[] = ['num' => $idx + 1, 'ar' => $ar, 'en' => $en];
        }
        return $out;
    }

    /**
     * Builds the unified data bundle used across Excel, Printable Form 155, and 7-Form Full Pack.
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array<string, mixed>> $documents
     * @param array<int, array<string, mixed>> $trenchRows
     * @return array<string, mixed>
     */
    public static function build(
        array $order,
        array $boqItems,
        array $materials,
        array $documents,
        array $trenchRows
    ): array {
        $totalTrenchLen = 0.0;
        foreach ($trenchRows as $tr) {
            $totalTrenchLen = round($totalTrenchLen + (float)($tr['length_m'] ?? 0), 2);
        }
        $woType = (string)($order['wo_type'] ?? '');
        $isMeter = in_array($woType, ['402', '404', '804'], true);

        return [
            'financials'       => CalculationEngine::summarizeBoq(
                $boqItems,
                (float)($order['vat_rate'] ?? CalculationEngine::DEFAULT_VAT_RATE),
                (float)($order['deduction_amount'] ?? 0.0)
            ),
            'total_trench_len' => $totalTrenchLen,
            'is_meter_order'   => $isMeter,
            'steps_155'        => self::form155Steps($totalTrenchLen),
            'pre155_audit'     => RulesEngine::buildPre155Checklist($order, $documents, $boqItems, $trenchRows, $materials),
            'sec26_items'      => self::sec26Items(),
            'sec08_items'      => self::sec08Items(),
        ];
    }
}
