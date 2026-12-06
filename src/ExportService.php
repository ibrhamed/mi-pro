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
        array $trenchRows = []
    ): string {
        $statusMeta = Helpers::statusMeta((string)$order['status']);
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
            ['الموقع', (string)($order['location'] ?: '—'), 'سنة قائمة الأسعار', (string)($order['price_year'] ?? 2026)],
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
                (string)($tr['street_layer'] ?? ''),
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
        $s4 = [
            ['رقم المادة (SAP)', 'وصف المادة', 'الوحدة', 'المصروف', 'المرتجع', 'الصافي', 'تكلفة الوحدة', 'ملاحظات'],
        ];
        foreach ($materials as $m) {
            $s4[] = [
                (string)$m['material_code'],
                (string)$m['description'],
                (string)$m['unit'],
                (float)$m['disbursed_qty'],
                (float)$m['returned_qty'],
                (float)$m['net_qty'],
                (float)$m['unit_cost'],
                (string)($m['notes'] ?? ''),
            ];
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

        // 8. نموذج 155 (إجراء 155 — قالب HORUS / السهلي الرسمي)
        $woTypeStr = (string)$order['wo_type'];
        $s8 = [
            [['v' => 'نموذج انتهاء المقاول (إجراء 155) — الشركة السعودية للكهرباء / إدارة كهرباء جدة', 's' => 2]],
            ['الحقل', 'البيان', 'الحقل', 'البيان'],
            ['القطاع', 'الغربي', 'رقم أمر العمل', (string)$order['wo_number']],
            ['الإدارة', (string)($order['region'] ?: 'جدة'), 'نوع أمر العمل', $woTypeStr],
            ['رقم المحطة', (string)($order['station_no'] ?: '—'), 'تاريخ إسناد أمر العمل', (string)($order['delivery_date'] ?: '—')],
            ['الموقع / الحي', (string)($order['location'] ?: '—'), 'المقاول', 'مؤسسة السهلي للمقاولات'],
            ['رقم العقد', (string)($order['contract_no'] ?: '—'), '190 / 200', in_array($woTypeStr, ['402', '404', '804'], true) ? 'ينطبق (إيصال/عدادات)' : 'لا ينطبق'],
            [],
            ['رقم الإجراء', 'الإجراء', 'نعم', 'لا', 'ملاحظة'],
            ['205', 'الانتهاء من تركيب المحطة / المحول', '', '', ''],
            ['211', 'فحص المعدات بالموقع', '', '', ''],
            ['213', 'ربط كابلات المشترك', '', '', ''],
            ['203', 'تمتير حفرية', '', '', $totalTrenchLen > 0 ? ("إجمالي الحفر: {$totalTrenchLen} م") : ''],
            ['200', 'إدخال بيانات العدادات', '', '', ''],
            ['206', 'الانتهاء من تشغيل المعدات', '', '', ''],
            ['—', 'إطلاق التيار', '', '', ''],
            [],
            ['اسم الاستشاري', '....................', 'التوقيع والختم', '....................'],
        ];

        // 9. قائمة تدقيق ما قبل إجراء 155 (23 مستنداً — محسوبة تلقائياً)
        $pre155 = RulesEngine::buildPre155Checklist($order, $documents, $boqItems, $trenchRows, $materials);
        $s9 = [
            ['م', 'المستند / النموذج المطلوب قبل 155', 'ينطبق', 'لا ينطبق', 'الحالة التلقائية', 'ملاحظات وتوجيه التدقيق'],
        ];
        foreach ($pre155 as $p) {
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
            ['المقاول', 'مؤسسة السهلي للمقاولات', 'Contractor', 'Alsahly Contracting Est.'],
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
            [1, (string)$order['wo_number'], (string)($order['location'] ?: '—'), (string)($order['station_no'] ?: '—'), $totalTrenchLen, $woTypeStr, (string)($order['project_name'] ?: 'حفر وتمديد كابلات')],
            [],
            ['دليل رموز الأعمال اليومية', '1: تمديد كابلات | 2: توصيلات ولحامات | 3: أعمال داخل المحطة | 4: صب خرسانة | 5: تركيب معدات | 6: زيارة موقع | 7: حفريات'],
            [],
            ['م', 'الاسم (فريق العمل المنفذ)', 'رقم الإقامة', 'فئة التأهيل', 'نوع التأهيل', 'انتهاء بطاقة التأهيل', 'ضمن الفريق (نعم/لا)'],
            [1, '', '', 'المستلم / رئيس الفريق', 'مراقب', '', ''],
            [2, '', '', 'عامل مشارك', 'فني / عامل', '', ''],
            [3, '', '', 'عامل مشارك', 'فني / عامل', '', ''],
            [4, '', '', 'عامل مشارك', 'فني / عامل', '', ''],
        ];

        // 12. SEC 26 (مخالفات الموقع) + SEC-08 (تأريض المحطات)
        $s12 = [
            [['v' => 'نموذج متابعة مخالفات الموقع (SEC 26 — Site Infraction Form)', 's' => 2]],
            ['م', 'الوصف (عربي)', 'Description (English)', 'نعم / Yes', 'لا / No'],
            [1, 'تمت الحفريات وفق المواصفات الفنية.', 'EXCAVATION DONE AS PER SPECIFICATIONS', '', ''],
            [2, 'تم تسوير الموقع بحواجز الحماية حسب مواصفات الشركة.', 'WORKSITE SECURED PROPERLY', '', ''],
            [3, 'توجد لوحة معدنية بشعار الشركة واسم المقاول.', 'CONTRACTOR SIGNBOARD WITH SEC LOGO', '', ''],
            [4, 'توجد مواد الدفان المطلوبة في الموقع.', 'BACKFILL MATERIAL AVAILABLE AT SITE', '', ''],
            [5, 'تم إزالة مخلفات الحفر من الموقع.', 'HAUL AND DISPOSE EXCAVATED MATERIAL', '', ''],
            [6, 'جاهزية حفرية الوصلات مع وجود الخيمة.', 'JOINTBAY READY WITH TENT PROVIDED', '', ''],
            [7, 'التزام عمالة المقاول بأدوات السلامة الشخصية.', 'LABORS EQUIPPED WITH SAFETY TOOLS', '', ''],
            [8, 'التزام عمال المقاول بارتداء الزي الموحد.', 'CONTRACTORS STAFF WITH SIMILAR UNIFORM', '', ''],
            [9, 'إحاطة الحفريات الطويلة بالإنارة المطلوبة.', 'LONG EXCAVATIONS PROPERLY ILLUMINATED', '', ''],
            [10, 'وجود لوحات التحذير في المكان المطلوب.', 'DANGER SIGNS POSTED AT REQUIRED PLACES', '', ''],
            [11, 'إغلاق باب المحطة وقفله بعد الانتهاء.', 'SUBSTATION DOOR AT WORKSITE LOCKED', '', ''],
            [12, 'الالتزام بمواعيد برنامج العمل.', 'WORK SCHEDULE FOLLOWED', '', ''],
            [13, 'بطاقات التعميد (اللحام) سارية المفعول.', 'JOINTER CERTIFICATES VALID', '', ''],
            [],
            [['v' => 'نموذج تأريض المحطات (SEC-08 — Substation Earthing)', 's' => 2]],
            ['م', 'البيان (عربي)', 'Description (English)', 'نعم / Yes', 'لا / No'],
            [1, 'هل رأس قضيب التأريض على عمق 50 سم من سطح الأرض؟', 'Is Earthing Rod depth 50 cm from ground level?', '', ''],
            [2, 'هل تم غرس قضيب التأريض بشكل جيد؟', 'Is Earth Rod properly driven?', '', ''],
            [3, 'هل تم توصيل قضبان التأريض بسلك التأريض الرئيسي؟', 'Is Earth Rods interconnected properly?', '', ''],
            [4, 'هل تم غرس العدد الكافي من قضبان التأريض والدك حولها؟', 'Is Compaction around earth plate done properly?', '', ''],
            [5, 'هل قياس مقاومة الأرضي أقل من (5) أوم بدون غمر بالماء؟', 'Is Earthing value less than 5 OHM (no water)?', '', ''],
            [6, 'هل سلك التأريض الرئيسي سليم بدون جروح أو وصلات؟', 'Is Main Earthing Cable free of damage/joints?', '', ''],
            [7, 'هل تم توصيل جميع المعدات والأبواب بالتوازي مع التأريض؟', 'Are all equipment and doors interconnected?', '', ''],
        ];

        return SimpleXlsx::buildWorkbook([
            ['name' => 'ملخص المقايسة',           'rows' => $s1,  'header_rows' => [2], 'widths' => [26, 28, 26, 28]],
            ['name' => 'المقايسة التفصيلية',      'rows' => $s2,  'header_rows' => [1], 'widths' => [6, 15, 42, 10, 12, 14, 16, 14, 16, 16, 26]],
            ['name' => 'حصر الكميات',             'rows' => $s3,  'header_rows' => [1], 'widths' => [22, 36, 12, 14, 16, 14, 30]],
            ['name' => 'تحليل البنود والأسعار',   'rows' => $s4,  'header_rows' => [1], 'widths' => [18, 42, 10, 14, 14, 14, 14, 24]],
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
