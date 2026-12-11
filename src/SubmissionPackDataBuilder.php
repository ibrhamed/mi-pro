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
     * Batch 35 (owner's spec CLAUDE_INTEGRATION_PROMPT.md §3 + his xcutor app/official_excel.py:103): the official form
     * «بيان بالأعمال المنفذة» (/export/full-pack, page 1) holds 46 item lines; more needs continuation pages first.
     */
    public const CERTIFICATE_LINE_CAPACITY = 46;
    public const CERTIFICATE_OVER_CAPACITY = 'شهادة الأعمال تتسع 46 بندًا؛ يجب تجهيز صفحات تابع قبل هذا التصدير.';

    /**
     * The lines of the official certificate form: what the form prints = max(the counted lines — export_full_pack.php prints
     * one row per CalculationEngine::countedItems line —, their distinct item codes) (batch 35 review: two lines of one code
     * are two printed rows). over = more than CERTIFICATE_LINE_CAPACITY: that one export stops with CERTIFICATE_OVER_CAPACITY;
     * BOQ editing and every other export are unchanged.
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @return array{lines:int, printed:int, codes:int, capacity:int, over:bool, message:string}
     */
    public static function certificateCapacity(array $boqItems): array
    {
        $codes = [];
        $counted = CalculationEngine::countedItems($boqItems);
        foreach ($counted as $i) {
            $c = trim((string)($i['item_code'] ?? ''));
            if ($c !== '') {
                $codes[$c] = true;
            }
        }
        $printed = count($counted);
        $lines = max($printed, count($codes));
        $over = $lines > self::CERTIFICATE_LINE_CAPACITY;
        return ['lines' => $lines, 'printed' => $printed, 'codes' => count($codes), 'capacity' => self::CERTIFICATE_LINE_CAPACITY, 'over' => $over, 'message' => $over ? self::CERTIFICATE_OVER_CAPACITY : ''];
    }

    /**
     * Official Form 155 field-verification steps.
     *
     * @return array<int, array{code:string,label:string,note:string}>
     */
    public static function form155Steps(float $totalTrenchLen = 0.0): array
    {
        return [
            ['code' => '205', 'label' => 'الانتهاء من تركيب المحطة / المحول / الكابلات', 'note' => ''],
            // L-15 (batch 32): the official form 155 text (K:67), owner decision D-016 item 4 (2026-10-06, INB:377) — one SEC
            // step (assets / equipment check under the same code); «واختبارات العزل والضغط العالي» had no source
            ['code' => '211', 'label' => 'فحص المعدات بالموقع', 'note' => ''],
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
     * 6-Item Pre-Print Verification Checklist (طريقة إعداد المقايسة وحصر الكميات §13).
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array<string, mixed>> $trenchRows
     * @param array<int, array<string, mixed>> $warnings
     * @param array<string, mixed>|null $frameChecks OrderFrameChecks::evaluate() of the order — the same state as the
     *                                               readiness box / «اعتمد» (AG-5); null = not given (the frame part is skipped)
     * @return array<int, array{num:int,title:string,ok:bool,detail:string}>
     *
     * AG-5 (order 252042997 showed 6/6 ✓ with 6,118.50 m asphalt excavation, 44,155.80 m² milling and no excavation rows):
     * a check passes only on the data it checks. `$trenchRows` are the rows that count (the excavation tab), the BOQ lines
     * are the order's lines: no excavation rows while the BOQ bills cable / excavation = not verified; asphalt comes from the
     * rows OR the BOQ's asphalt excavation / milling lines (OrderFrameChecks::CODE_GROUPS); an open frame marker fails it.
     */
    public static function prePrintChecklist(
        array $order,
        array $boqItems,
        array $materials,
        array $trenchRows,
        array $warnings,
        ?array $frameChecks = null
    ): array {
        $warnByCode = [];
        foreach ($warnings as $w) {
            $warnByCode[(string)($w['rule_code'] ?? '')] = (string)($w['severity'] ?? '');
        }
        // review M-B: the checklist reads the billed lines only — a line out of the totals (decision D4) is not billed
        $boqItems = CalculationEngine::countedItems($boqItems);
        $fin = CalculationEngine::summarizeBoq($boqItems);
        $priceYear = CatalogRepository::detectPriceYear($order);
        $hasAsphalt = false;
        foreach ($trenchRows as $tr) {
            if (str_contains((string)($tr['street_layer'] ?? ''), 'إسفلتي')) {
                $hasAsphalt = true;
                break;
            }
        }
        // the BOQ side of the same checks (one code list: OrderFrameChecks::CODE_GROUPS)
        $boqQty = static function (array $codes) use ($boqItems): float {
            $sum = 0.0;
            foreach ($boqItems as $bi) {
                if (in_array(trim((string)($bi['item_code'] ?? '')), $codes, true)) {
                    $sum += (float)($bi['quantity'] ?? 0);
                }
            }
            return round($sum, 3);
        };
        $boqAsphaltM = $boqQty(OrderFrameChecks::CODE_GROUPS['excavation_asphalt']);
        $boqMillingM2 = $boqQty(OrderFrameChecks::CODE_GROUPS['milling']);
        $boqLinearM = $boqQty(OrderFrameChecks::linearExcavationCodes());
        $boqCable = false;
        foreach ($boqItems as $bi) {
            if (str_starts_with(trim((string)($bi['item_code'] ?? '')), '3040') && (float)($bi['quantity'] ?? 0) > 0) {
                $boqCable = true;
                break;
            }
        }
        $noRows = $trenchRows === [];
        $boqAsphalt = $boqAsphaltM > 0 || $boqMillingM2 > 0;
        $unverifiedLengths = $noRows && ($boqCable || $boqLinearM > 0);
        // open frame markers (red, or amber without a holding decision) — the ones that lock «اعتمد»
        $openMarkers = [];
        foreach ($frameChecks['markers'] ?? [] as $mk) {
            if (($mk['tone'] ?? '') === 'red' || (($mk['tone'] ?? '') === 'amber' && ($mk['decision'] ?? null) === null)) {
                $openMarkers[] = (string)$mk['code'];
            }
        }
        $openMarkers = array_values(array_unique($openMarkers));
        $openMilling = array_values(array_intersect($openMarkers, [OrderFrameChecks::CODE_MILLING_BASIS, OrderFrameChecks::CODE_MILLING_WIDTH]));
        $asphaltUnverified = $boqAsphalt && ($noRows || $openMilling !== []);
        $fmt = static fn(float $v): string => number_format($v, 2);
        $extSupplierCount = 0;
        foreach ($boqItems as $bi) {
            if (($bi['price_source'] ?? 'contract') === 'external_supplier') {
                $extSupplierCount++;
            }
        }

        return [
            [
                'num'    => 1,
                'title'  => 'أطوال الكابلات تطابق جدول الكروكي (K-06)',
                'ok'     => !isset($warnByCode['V-23']) && !isset($warnByCode['K-06']) && !$unverifiedLengths,
                'detail' => isset($warnByCode['V-23']) ? 'يوجد فارق خارج السماح (3%) يحتاج قرار مهندس.'
                    : ($unverifiedLengths
                        ? 'ما اتراجعش: مفيش صفوف حفر / كروكي في الأمر، والمقايسة فيها تمديد أو حفر (' . $fmt($boqLinearM) . ' م حفر طولي).'
                        : ($noRows ? 'لا توجد أطوال كابلات أو حفر في هذا الأمر.' : 'أطوال التمديد متسقة مع جدول الرسم.')),
            ],
            [
                'num'    => 2,
                'title'  => 'الوصلات والنهايات تطابق صرفية المستودع (V-22 / V-24)',
                'ok'     => !isset($warnByCode['V-22']) && !isset($warnByCode['V-24']) && ($materials !== [] || $boqItems !== []),
                'detail' => isset($warnByCode['V-22']) ? 'فارق بين SP بالرسم وأطقم اللحام بالمستودع.' : 'موازنة الوصلات والنهايات سليمة.',
            ],
            // batch 20 (owner 2026-12-10 «permits-out-of-scope»; docs/CONFLICTS_LEDGER.md:39 L-10 «وبند الحزمة يتشال منه شرط
            // التصريح»): no Balady permit in the title or the ok / fail — V-11 / D-11B (the permit comparisons) are silenced;
            // the item rests on the trench rows and D-11's non-permit branch (protected milling with no utility request)
            [
                'num'    => 3,
                'title'  => 'نوع الشارع الإسفلتي وعرض الكشط مثبتين بصفوف الحفر وطلب الجهة الخدمية (D-11)',
                'ok'     => !isset($warnByCode['D-11']) && !$asphaltUnverified,
                'detail' => $asphaltUnverified
                    ? 'ما اتراجعش: المقايسة فيها حفر إسفلت ' . $fmt($boqAsphaltM) . ' م وكشط / سفلتة ' . $fmt($boqMillingM2) . ' م²'
                        . ($noRows ? ' ومفيش صفوف حفر تثبتها' : '') . ($openMilling !== [] ? ' — علامات مفتوحة: ' . implode('، ', $openMilling) : '') . '.'
                    : (isset($warnByCode['D-11'])
                        ? 'كشط شوارع مصانة من غير مرفق طلب الجهة الخدمية للكشط والزفلتة (D-11).'
                        : (($hasAsphalt || $boqAsphalt) ? 'طبقة الشارع وعرض الكشط مثبتين بصفوف الحفر (ومرفق طلب الجهة الخدمية لو فيه كشط مصان).' : 'لا توجد حفريات إسفلتية في هذا الأمر.')),
            ],
            [
                'num'    => 4,
                'title'  => "أكواد البنود والأسعار تطابق سنة العقد ({$priceYear}) (V-26 / V-30)",
                'ok'     => !isset($warnByCode['V-26']) && !isset($warnByCode['V-27']) && !isset($warnByCode['V-30']),
                'detail' => $extSupplierCount > 0
                    ? "يوجد {$extSupplierCount} بند مسعّر كـ «مورد خارجي» — تأكد من وضوح التسمية."
                    : "جميع البنود مربوطة بقائمة أسعار عقد {$priceYear}.",
            ],
            [
                'num'    => 5,
                'title'  => 'رقم أمر العمل والعقد موحّد عبر كل الأوراق والمستندات (V-08B)',
                'ok'     => trim((string)($order['wo_number'] ?? '')) !== '' && trim((string)($order['contract_no'] ?? '')) !== '' && (!isset($warnByCode['D-08B']) || $warnByCode['D-08B'] === 'info'),
                // RN-045: D-08B as info = permit on an earlier contract while the OLAP header governs pricing (not a mismatch)
                'detail' => 'أمر العمل ' . (string)($order['wo_number'] ?? '—') . ' · العقد ' . (string)(($order['contract_no'] ?? '') ?: 'غير محدد'),
            ],
            [
                'num'    => 6,
                'title'  => 'لكل رقم مصدر ومؤكد بشرياً ولا أسعار مفقودة أو كميات شاذة (D-09 / V-35)',
                'ok'     => $fin['unpriced_count'] === 0 && $fin['unverified_count'] === 0 && !isset($warnByCode['V-35']) && $openMarkers === [],
                'detail' => ($fin['unpriced_count'] > 0 ? "غير مسعّر: {$fin['unpriced_count']} · " : '')
                    . ($fin['unverified_count'] > 0 ? "غير مؤكد: {$fin['unverified_count']}"
                        : ($openMarkers !== [] ? 'علامات مراجعة مفتوحة على الفريمات: ' . implode('، ', $openMarkers) . '.' : 'كل البنود مؤكدة ومسعّرة وسليمة.')),
            ],
        ];
    }

    /**
     * Package ordering sequence by WO Type (طريقة إعداد المقايسة §11).
     *
     * @return array<int, string>
     */
    public static function packageOrderForType(string $woType): array
    {
        if (in_array(trim($woType), ['401', '801'], true)) {
            return [
                '1. بيان الأعمال المنفذة (مقايسة العدادات)',
                '2. قائمة المواد وموازنة المستودع (UDS + بيان المستودع؛ SAP اختياري)', // batch 32 review LOW-2: SAP optional (board item 5)
                '3. نموذج 190 / 200 (تركيب وإدخال بيانات العدادات)',
                '4. الكروكي / الرفع المساحي GIS (إجراء 222)',
                '5. نموذج انتهاء المقاول (إجراء 155)',
            ];
        }
        return [
            // owner 2026-12-05 «الكميات أولاً» (docs/CONFLICTS_LEDGER.md L-19 — batch 20): the quantity calculation sheet
            // comes before the statement of executed works. Batch 29 b-9 (L-19 closed, coordinator on the owner's delegation
            // 2026-12-10; RN-034 §1 «قبل الشهادتين», owner CONVERSATION_MASTER 09-29): 155 + its checklist come BEFORE the
            // certificates (the printed full pack already has 155 on page 3, before SEC-08)
            '1. جدول حساب الكميات والحفريات (As-Built Take-Off)',
            '2. بيان الأعمال المنفذة (عقد المقاول والاستشاري)',
            '3. قائمة المواد وموازنة المستودع + كشف النهايات والسماحات',
            '4. الكروكي المنفذ (As-Built) وتصاريح الحفر (بلدي)',
            '5. نموذج انتهاء المقاول (إجراء 155) وقائمة الـ 23 مستنداً',
            '6. شهادات الاختبارات (VLF / PD / المختبر / SEC-08)',
            '7. بطاقة تسليم الموقع + برنامج العمل + SEC-26',
        ];
    }

    /**
     * Builds the unified data bundle used across Excel, Printable Form 155, and 7-Form Full Pack.
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array<string, mixed>> $documents
     * @param array<int, array<string, mixed>> $trenchRows
     * @param array<int, array<string, mixed>> $warnings
     * @return array<string, mixed>
     */
    public static function build(
        array $order,
        array $boqItems,
        array $materials,
        array $documents,
        array $trenchRows,
        array $warnings = []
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
            'pre_print_checks' => self::prePrintChecklist($order, $boqItems, $materials, $trenchRows, $warnings),
            'package_order'    => self::packageOrderForType($woType),
            'sec26_items'      => self::sec26Items(),
            'sec08_items'      => self::sec08Items(),
        ];
    }
}
