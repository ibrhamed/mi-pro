<?php
declare(strict_types=1);

namespace MiPro;

/**
 * Task 7 (Official 7-Sheet "حساب كميات 2026" Excel Workbook per Executive Spec §11)
 * + Sample templates for Catalog, SAP, and Qty Calc.
 */
final class ExportService
{
    /**
     * Official "حساب كميات 2026" 7-sheet RTL Excel workbook:
     *  1. ملخص المقايسة
     *  2. المقايسة التفصيلية
     *  3. حصر الكميات
     *  4. تحليل البنود والأسعار
     *  5. الاختلافات والمراجعة
     *  6. المستندات والمراجع
     *  7. سجل المراجعة والاعتماد
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array<string, mixed>> $warnings
     * @param array<int, array<string, mixed>> $logs
     * @param array<int, array<string, mixed>> $qtyRows
     * @param array<int, array<string, mixed>> $documents
     * @param list<array{name:string, count:int}> $hiddenDocCopies identical copies hidden (DocumentRepository::withoutIdenticalCopies)
     */
    public static function buildOfficial2026Xlsx(
        array $order,
        array $boqItems,
        array $materials,
        array $warnings,
        array $logs,
        array $qtyRows = [],
        array $documents = [],
        ?array $lifecycle = null,
        array $trenchRows = [],
        array $hiddenDocCopies = [],
        ?int $statusBlockers = null,
        bool $withIssued = false
    ): string {
        $statusMeta = Helpers::statusMeta((string)$order['status'], $statusBlockers); // AG-5: same blocker count as «اعتمد»
        $vatRate = (float)($order['vat_rate'] ?? CalculationEngine::DEFAULT_VAT_RATE);
        $deduction = (float)($order['deduction_amount'] ?? 0.0);
        $fin = CalculationEngine::summarizeBoq($boqItems, $vatRate, $deduction);
        $cTotal = $fin['contractor_subtotal'];
        $sTotal = $fin['consultant_subtotal'];
        $diff = round($cTotal - $sTotal, 2);
        $versionNo = (int)($order['version_no'] ?? 1);
        $isDraft = ((string)$order['status'] !== 'approved');
        $totalTrenchLen = 0.0;
        foreach ($trenchRows as $tr) {
            $totalTrenchLen = round($totalTrenchLen + (float)($tr['length_m'] ?? 0), 2);
        }

        // 1. ملخص المقايسة
        $s1 = [
            [['v' => 'نظام MI PRO — نموذج حساب كميات 2026' . ($isDraft ? ' (مسودة — غير معتمدة)' : ' (نسخة معتمدة)'), 's' => 2]],
            ['الحقل', 'القيمة', 'الحقل', 'القيمة'],
            ['رقم أمر العمل', (string)$order['wo_number'], 'نوع أمر العمل', (string)$order['wo_type']],
            ['رقم العقد', (string)($order['contract_no'] ?: '—'), 'الإدارة / المنطقة', (string)($order['region'] ?: '—')],
            ['الموقع', (string)($order['location'] ?: '—'), 'سنة قائمة الأسعار', $order['price_year'] !== null ? (string)$order['price_year'] : 'غير محددة'],
            ['الاستشاري', WorkOrderRepository::consultantName($order) ?: '—', 'المقاول', Helpers::contractorName()],
            ['الحالة', $statusMeta['label'], 'رقم الإصدار', 'v' . $versionNo],
            ['نسبة الجاهزية', (int)($order['readiness_score'] ?? 0) . '%', 'إصدار محرك الحساب', CalculationEngine::ENGINE_VERSION],
            ['إجمالي المقاول قبل الضريبة (ر.س)', $cTotal, 'إجمالي إشراف الاستشاري (ر.س)', $sTotal],
            ['الخصم / الغرامة (ر.س)', $fin['deduction_amount'], 'ضريبة القيمة المضافة (' . $fin['vat_rate'] . '%)', $fin['vat_amount']],
            ['الإجمالي النهائي شامل الضريبة (ر.س)', ['v' => $fin['contractor_grand_total'], 's' => 4], 'حالة التحصيل', LifecycleRepository::statusLabel((string)($lifecycle['collection_status'] ?? 'pending'))],
            ['رقم الشهادة', (string)($lifecycle['certificate_no'] ?? '—'), 'رقم المستخلص', (string)($lifecycle['extract_no'] ?? '—')],
            ['تاريخ التصدير', date('Y-m-d H:i'), 'أُنشئ بواسطة', (string)($order['creator_name'] ?? '—')],
            [],
            ['اعتماد المقاول', '....................', 'اعتماد الاستشاري', '....................'],
            ['ممثل الشركة السعودية للكهرباء', '....................', 'التاريخ', date('Y-m-d')],
        ];

        // 2. المقايسة التفصيلية
        $s2 = [
            ['#', 'كود العقد', 'وصف البند', 'الوحدة', 'الكمية', 'سعر المقاول', 'إجمالي المقاول', 'سعر الاستشاري', 'إجمالي الاستشاري', 'حالة المطابقة', 'ملاحظات'],
        ];
        $idx = 1;
        foreach ($boqItems as $item) {
            $match = Helpers::boqMatchMeta($item);
            $s2[] = [
                $idx++,
                (string)$item['item_code'],
                (string)$item['description'],
                (string)$item['unit'],
                (float)$item['quantity'],
                (float)$item['contractor_unit_price'],
                (float)$item['contractor_line_total'],
                (float)$item['consultant_unit_price'],
                (float)$item['consultant_line_total'],
                $match['label'],
                (string)($item['notes'] ?? ''),
            ];
        }
        $s2[] = [
            ['v' => '', 's' => 2],
            ['v' => 'الإجمالي الكلي', 's' => 2],
            ['v' => 'إجمالي قيمة المقايسة (ريال سعودي)', 's' => 2],
            ['v' => '', 's' => 2],
            ['v' => '', 's' => 2],
            ['v' => '', 's' => 2],
            ['v' => $cTotal, 's' => 4],
            ['v' => '', 's' => 2],
            ['v' => $sTotal, 's' => 4],
            ['v' => 'الفرق: ' . number_format($diff, 2), 's' => 2],
            ['v' => '', 's' => 2],
        ];

        // 3. حصر الكميات (صفوف الحفريات + جدول مطابقة الكميات)
        $s3 = [
            ['رقم البند / طبقة الشارع', 'الوصف / نوع التربة', 'الوحدة / LV', 'كمية الكروكي / MV', 'الكمية المحسوبة / الطول (م)', 'الفرق / العرض المصان', 'ملاحظات'],
        ];
        foreach ($trenchRows as $tr) {
            $s3[] = [
                \MiPro\TrenchCalcEngine::streetLayerLabel($tr), // M-C: «معلّق» on a pending segment
                (string)($tr['soil_type'] ?? ''),
                'LV:' . (int)($tr['lv_cables'] ?? 0),
                'MV:' . (int)($tr['mv_cables'] ?? 0),
                (float)($tr['length_m'] ?? 0),
                (float)($tr['protected_width'] ?? 0),
                ((int)($tr['use_paver'] ?? 0) === 1 ? 'فرادة · ' : '') . (string)($tr['notes'] ?? ''),
            ];
        }
        foreach ($qtyRows as $qr) {
            $s3[] = [
                (string)$qr['item_code'],
                (string)$qr['description'],
                (string)$qr['unit'],
                (float)$qr['sketch_qty'],
                (float)$qr['calc_qty'],
                round((float)$qr['calc_qty'] - (float)$qr['sketch_qty'], 3),
                (string)($qr['notes'] ?? ''),
            ];
        }

        // 4. تحليل البنود والأسعار + صرفية SAP
        // owner 2026-12-09: the final copy has exactly two quantity columns — «الكمية الفعلية (UDS)» (planned_qty) and
        // «الكمية المنفذة» (exec_qty, from the survey: SmartSuggestionEngine::withMaterialExec) — plus «الفارق»
        // (EXEC − PLANNED); the warehouse columns (المصروف / المرتجع / الصافي) only when $withIssued (the tab's toggle)
        $s4 = [
            array_merge(['رقم المادة (SAP)', 'وصف المادة', 'الوحدة', 'الكمية الفعلية (UDS)', 'الكمية المنفذة', 'الفارق'],
                $withIssued ? ['كمية المستودع', 'المرتجع', 'الصافي'] : [], ['تكلفة الوحدة', 'ملاحظات']),
        ];
        foreach ($materials as $m) {
            $planned = isset($m['planned_qty']) && $m['planned_qty'] !== null && $m['planned_qty'] !== '' ? (float)$m['planned_qty'] : null;
            $exec = isset($m['exec_qty']) && $m['exec_qty'] !== null && $m['exec_qty'] !== '' ? (float)$m['exec_qty'] : null;
            $var = SmartSuggestionEngine::materialVariance($exec, $planned, MaterialCatalog::unitOf($m));
            $s4[] = array_merge([
                (string)$m['material_code'],
                MaterialCatalog::descriptionOf($m), // owner 2026-12-09: the catalog description, never a system-written text
                MaterialCatalog::unitOf($m), // AG-5: the one unit resolver (SAP document, else catalog)
                $planned ?? '—',
                $exec ?? '—',
                $var === null ? '—' : $var['text'], // signed only («+12» / «−5» / «0»), header note: VAR_TOOLTIP
            ], $withIssued ? (MaterialScreenFill::issuedEmpty($m) // ISSUED = the warehouse «المستخدم بالموقع» only
                ? ['—', (float)$m['returned_qty'], '—'] // a number or «—» only (owner 2026-12-09); the reason is in «ملاحظات»
                : [(float)$m['disbursed_qty'], (float)$m['returned_qty'], (float)$m['net_qty']]) : [], [
                $m['unit_cost'] === null ? 'ناقصة' : (float)$m['unit_cost'],
                (string)($m['notes'] ?? '') . ($exec === null && (string)($m['exec_hint'] ?? '') !== '' ? ' · المنفذة: ' . $m['exec_hint'] : '')
                    . ($withIssued && MaterialScreenFill::issuedEmpty($m) ? ' · كمية المستودع: مفيش «المستخدم بالموقع» من بيان المستودع' : ''),
            ]);
        }

        // 5. الاختلافات والمراجعة
        $s5 = [
            ['رمز القاعدة', 'المستوى', 'العنوان', 'التفاصيل'],
        ];
        if ($warnings === []) {
            $s5[] = ['OK', 'مكتمل', 'لا توجد تنبيهات', 'جميع قواعد العقد الموحد اجتازت بنجاح.'];
        } else {
            foreach ($warnings as $w) {
                $s5[] = [
                    (string)$w['rule_code'],
                    (string)$w['severity'],
                    (string)$w['title'],
                    (string)$w['message'],
                ];
            }
        }

        // 6. المستندات والمراجع
        $s6 = [
            ['اسم الملف', 'نوع المستند', 'الحجم (بايت)', 'حالة القراءة', 'ملخص القراءة', 'تاريخ الرفع'],
        ];
        foreach ($documents as $d) {
            $s6[] = [
                (string)$d['original_name'],
                DocumentRepository::docTypeLabel((string)$d['doc_type']),
                (int)$d['file_size'],
                (string)$d['parse_status'],
                (string)($d['parse_summary'] ?? ''),
                Helpers::formatDateTime((string)$d['created_at']),
            ];
        }
        foreach (DocumentRepository::hiddenCopyLines($hiddenDocCopies) as $hiddenLine) {
            $s6[] = [$hiddenLine, '', '', '', '', ''];
        }

        // 7. سجل المراجعة والاعتماد
        $s7 = [
            ['من حالة', 'إلى حالة', 'المستخدم', 'التاريخ', 'الملاحظة'],
        ];
        foreach ($logs as $l) {
            $fromLabel = $l['from_status'] !== null ? Helpers::statusMeta((string)$l['from_status'])['label'] : 'إنشاء الأمر';
            $toLabel = Helpers::statusMeta((string)$l['to_status'])['label'];
            $s7[] = [
                $fromLabel,
                $toLabel,
                (string)($l['user_name'] ?? '—'),
                Helpers::formatDateTime((string)$l['created_at']),
                (string)($l['note'] ?? ''),
            ];
        }

        // 8. نموذج 155 + 9. قائمة 23 بنداً + 12. SEC 26 & SEC-08 — من مصدر بيانات موحد (SubmissionPackDataBuilder)
        $pack = SubmissionPackDataBuilder::build($order, $boqItems, $materials, $documents, $trenchRows);
        $woTypeStr = (string)$order['wo_type'];
        $s8 = [
            [['v' => 'نموذج انتهاء المقاول (إجراء 155) — الشركة السعودية للكهرباء / إدارة كهرباء جدة', 's' => 2]],
            ['الحقل', 'البيان', 'الحقل', 'البيان'],
            ['القطاع', 'الغربي', 'رقم أمر العمل', (string)$order['wo_number']],
            ['الإدارة', (string)($order['region'] ?: 'جدة'), 'نوع أمر العمل', $woTypeStr],
            ['رقم المحطة', (string)($order['station_no'] ?: '—'), 'تاريخ إسناد أمر العمل', (string)($order['delivery_date'] ?: '—')],
            ['الموقع / الحي', (string)($order['location'] ?: '—'), 'المقاول', Helpers::contractorName()],
            ['رقم العقد', (string)($order['contract_no'] ?: '—'), '190 / 200', $pack['is_meter_order'] ? 'ينطبق (إيصال/عدادات)' : 'لا ينطبق'],
            [],
            ['رقم الإجراء', 'الإجراء', 'نعم', 'لا', 'ملاحظة'],
        ];
        foreach ($pack['steps_155'] as $step) {
            $s8[] = [$step['code'], $step['label'], '', '', $step['note']];
        }
        $s8[] = [];
        $s8[] = ['اسم الاستشاري', WorkOrderRepository::consultantName($order) ?: '....................', 'التوقيع والختم', '....................'];

        // 9. قائمة تدقيق ما قبل إجراء 155 (23 مستنداً — محسوبة تلقائياً)
        $s9 = [
            ['م', 'المستند / النموذج المطلوب قبل 155', 'ينطبق', 'لا ينطبق', 'الحالة التلقائية', 'ملاحظات وتوجيه التدقيق'],
        ];
        foreach ($pack['pre155_audit'] as $p) {
            $s9[] = [
                $p['num'],
                $p['label'],
                $p['applicable'] ? 'نعم' : '',
                !$p['applicable'] ? 'لا ينطبق' : '',
                $p['status'],
                $p['note'],
            ];
        }

        // 10. بطاقة تسليم الموقع للمقاول (SITE INSPECTION CARD)
        $s10 = [
            [['v' => 'بطاقة تسليم الموقع للمقاول (SITE INSPECTION CARD) — إدارة كهرباء جدة', 's' => 2]],
            ['البيان', 'القيمة', 'Field', 'Value'],
            ['المقاول', Helpers::contractorName(), 'Contractor', Helpers::contractorNameEn()],
            ['رقم أمر العمل', (string)$order['wo_number'], 'Work Order No.', (string)$order['wo_number']],
            ['الموقع / الحي', (string)($order['location'] ?: '—'), 'Location', (string)($order['location'] ?: '—')],
            ['رقم المغذي / المحطة', (string)($order['station_no'] ?: '—'), 'Feeder / S/S No.', (string)($order['station_no'] ?: '—')],
            ['تاريخ البدء / الإسناد', (string)($order['delivery_date'] ?: '—'), 'Starting Date', (string)($order['delivery_date'] ?: '—')],
            ['التاريخ المتوقع للانتهاء', '....................', 'Target Completion Date', '....................'],
            ['تاريخ الانتهاء الفعلي', '....................', 'Actual Completion Date', '....................'],
            [],
            ['التاريخ (Date)', 'الوقت (Time)', 'الملاحظات (Remarks)', 'الاستشاري / مفتش المواقع'],
            ['', '', '', ''],
            ['توقيع ممثل المقاول', '....................', 'توقيع وختم الاستشاري', '....................'],
        ];

        // 11. برنامج العمل اليومي وفريق العمل للمقاول
        $s11 = [
            [['v' => 'برنامج العمل اليومي للمقاول (DAILY REPORT) + نموذج فريق العمل', 's' => 2]],
            ['الرقم', 'رقم أمر العمل', 'الموقع', 'رقم المحطة', 'طول الحفر (م)', 'رمز العمل', 'وصف العمل'],
            [1, (string)$order['wo_number'], (string)($order['location'] ?: '—'), (string)($order['station_no'] ?: '—'), $totalTrenchLen, $woTypeStr, (WorkOrderRepository::effectiveProjectName($order) ?: '—')],
            [],
            ['دليل رموز الأعمال اليومية', '1: تمديد كابلات | 2: توصيلات ولحامات | 3: أعمال داخل المحطة | 4: صب خرسانة | 5: تركيب معدات | 6: زيارة موقع | 7: حفريات'],
            [],
            ['م', 'الاسم (فريق العمل المنفذ)', 'رقم الإقامة', 'فئة التأهيل', 'نوع التأهيل', 'انتهاء بطاقة التأهيل', 'ضمن الفريق (نعم/لا)'],
            [1, '', '', 'المستلم / رئيس الفريق', 'مراقب', '', ''],
            [2, '', '', 'عامل مشارك', 'فني / عامل', '', ''],
            [3, '', '', 'عامل مشارك', 'فني / عامل', '', ''],
            [4, '', '', 'عامل مشارك', 'فني / عامل', '', ''],
        ];

        // 12. SEC 26 (مخالفات الموقع) + SEC-08 (تأريض المحطات) — من SubmissionPackDataBuilder
        $s12 = [
            [['v' => 'نموذج متابعة مخالفات الموقع (SEC 26 — Site Infraction Form)', 's' => 2]],
            ['م', 'الوصف (عربي)', 'Description (English)', 'نعم / Yes', 'لا / No'],
        ];
        foreach ($pack['sec26_items'] as $it26) {
            $s12[] = [$it26['num'], $it26['ar'], $it26['en'], '', ''];
        }
        $s12[] = [];
        $s12[] = [['v' => 'نموذج تأريض المحطات (SEC-08 — Substation Earthing)', 's' => 2]];
        $s12[] = ['م', 'البيان (عربي)', 'Description (English)', 'نعم / Yes', 'لا / No'];
        foreach ($pack['sec08_items'] as $it08) {
            $s12[] = [$it08['num'], $it08['ar'], $it08['en'], '', ''];
        }

        return SimpleXlsx::buildWorkbook([
            ['name' => 'ملخص المقايسة',           'rows' => $s1,  'header_rows' => [2], 'widths' => [26, 28, 26, 28]],
            ['name' => 'المقايسة التفصيلية',      'rows' => $s2,  'header_rows' => [1], 'widths' => [6, 15, 42, 10, 12, 14, 16, 14, 16, 16, 26]],
            ['name' => 'حصر الكميات',             'rows' => $s3,  'header_rows' => [1], 'widths' => [22, 36, 12, 14, 16, 14, 30]],
            ['name' => 'تحليل البنود والأسعار',   'rows' => $s4,  'header_rows' => [1], 'widths' => $withIssued ? [18, 42, 10, 16, 14, 26, 14, 12, 12, 14, 24] : [18, 42, 10, 16, 14, 26, 14, 24]],
            ['name' => 'الاختلافات والمراجعة',    'rows' => $s5,  'header_rows' => [1], 'widths' => [14, 14, 30, 56]],
            ['name' => 'المستندات والمراجع',      'rows' => $s6,  'header_rows' => [1], 'widths' => [32, 24, 14, 14, 36, 18]],
            ['name' => 'سجل المراجعة والاعتماد',  'rows' => $s7,  'header_rows' => [1], 'widths' => [18, 18, 22, 18, 44]],
            ['name' => 'نموذج 155',               'rows' => $s8,  'header_rows' => [2, 9], 'widths' => [22, 34, 18, 24, 26]],
            ['name' => 'قائمة تدقيق 23 بنداً',    'rows' => $s9,  'header_rows' => [1], 'widths' => [6, 38, 10, 12, 20, 42]],
            ['name' => 'بطاقة تسليم الموقع',      'rows' => $s10, 'header_rows' => [2, 11], 'widths' => [24, 28, 24, 28]],
            ['name' => 'برنامج العمل وفريق العمل', 'rows' => $s11, 'header_rows' => [2, 7], 'widths' => [8, 24, 20, 18, 16, 16, 26]],
            ['name' => 'SEC 26 و SEC-08',         'rows' => $s12, 'header_rows' => [2, 18], 'widths' => [6, 44, 42, 12, 12]],
        ]);
    }

    public static function buildCatalogTemplateXlsx(): string
    {
        $rows = [
            ['رقم البند', 'الوصف', 'الوحدة', 'التصنيف', 'سعر المقاول', 'سعر الاستشاري', 'أنواع الأوامر'],
            ['301010101', 'كيبل ج منخفض بنفس نواتج الحفر لعدد من (1) إلى (3) كابل', 'M', 'حفريات ترابية', 45.00, 12.00, '402,430,441'],
            ['301010213', 'كابل ج متوسط باستخدام مواد دفان جديدة لعدد (1)', 'M', 'حفريات اسفلتية', 69.00, 15.00, '430,441,460'],
            ['306010001', 'إعادة اسفلت الشوارع الرئيسية / الفرعية', 'M2', 'بنود الإعادة', 165.00, 18.00, '*'],
        ];

        return SimpleXlsx::buildWorkbook([[
            'name'        => 'كتالوج العقد الموحد',
            'rows'        => $rows,
            'header_rows' => [1],
            'widths'      => [14, 48, 10, 18, 15, 15, 18],
        ]]);
    }

    public static function buildSapTemplateXlsx(): string
    {
        $rows = [
            ['رقم المادة', 'وصف المادة', 'الوحدة', 'الكمية المصروفة', 'الكمية المرتجعة', 'تكلفة الوحدة'],
            ['908121003', 'JOINT KIT,STR,1KV,4X300MM2,AL,UAR', 'EA', 2, 0, 84.22],
            ['908351002', 'ARRESTER,SURGE,17.5KV,552MM CRP,10KA', 'EA', 3, 0, 137.56],
            ['908312002', 'BASE,PILLAR DIST LV,GLASS REINF', 'EA', 1, 0, 274.68],
        ];

        return SimpleXlsx::buildWorkbook([[
            'name'        => 'صرفية SAP',
            'rows'        => $rows,
            'header_rows' => [1],
            'widths'      => [16, 44, 10, 16, 16, 15],
        ]]);
    }

    public static function buildQtyCalcTemplateXlsx(): string
    {
        $rows = [
            ['رقم البند', 'الوصف', 'الوحدة', 'كمية الكروكي', 'الكمية المحسوبة', 'ملاحظات'],
            ['301010213', 'حفرية اسفلتية لعدد (1) كابل ج متوسط', 'M', 120, 120, 'حسب الكروكي المعتمد'],
            ['304010202', 'تمديد كابل جهد متوسط 500 مم2', 'M', 125, 125, 'صافي الصرفية بعد المرتجع'],
            ['305020102', 'لحامات الجهد المتوسط 13.8 ك.ف', 'EA', 2, 2, ''],
        ];

        return SimpleXlsx::buildWorkbook([[
            'name'        => 'حساب الكميات',
            'rows'        => $rows,
            'header_rows' => [1],
            'widths'      => [15, 44, 10, 16, 16, 28],
        ]]);
    }
}
