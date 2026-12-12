<?php
declare(strict_types=1);

namespace MiPro;

/**
 * «الاعتماد» (/orders/{id}/approve-flow): the 7 steps of one order on one screen (owner decision 2026-12-09,
 * docs/handoff/claude-report.md). No new calculation: every block is read from the SAME services the order tabs use
 * (templates/orders/show.php + tabs) and every number is formatted here, so templates/orders/approve_flow.php only prints.
 *   1 الرفع      — DocumentRepository (three slots → the existing POST /orders/{id}/documents/upload, doc_type per slot)
 *   2 القراءة    — OcrService::listByOrder + DrawingReader::latest (the reader cache)
 *   3 الحصر      — DrawingCompare (drawing vs BOQ) + BoqPreparationService::detectDiscrepancies + trench rows
 *   4 القرارات   — clear ones (one click) / ambiguous ones (two choices) through the existing decision routes
 *   5 المسودة    — BoqRepository lines, CalculationEngine::summarizeBoq, work_orders totals, catalog price of the order's
 *                  contract year (CatalogRepository::findByCodeForYear)
 *   6 قبل الاعتماد — SubmissionPackDataBuilder::prePrintChecklist (§13) + RadarService::openBlockers (the approval gates)
 *   7 المخرجات   — the existing exports, labelled «مسودة غير معتمدة»; consultant handover / UDS update = the existing
 *                  stage log (POST /orders/{id}/stage/update), manual only
 */
final class ApproveFlowService
{
    public const DRAFT_LABEL = 'مسودة غير معتمدة';
    public const PHOTO_TIP = 'الصور الباهتة ممكن تتقري غلط من غير تنبيه (مثلاً 1.2 تتقري 12). الأفضل PDF مطبوع من أوتوكاد.';
    public const NO_STAMP = 'الاعتماد ليك أنت بس. النظام مش بيختم ولا بيوقّع أي حاجة.';

    /** The three upload slots: doc_type of the existing upload route + allowed file types (no Excel). */
    public const SLOTS = [
        'materials' => ['title' => 'موازنة المواد', 'doc_type' => 'materials_list', 'accept' => '.pdf,.png,.jpg,.jpeg,.webp',
                        'hint' => 'PDF أو صور. مفيش Excel.'],
        'warehouse' => ['title' => 'بيان المستودع', 'doc_type' => 'other', 'accept' => '.pdf,.png,.jpg,.jpeg,.webp',
                        'hint' => 'PDF متعدد الصفحات أو صور. بيتسجّل نوعه «مستند آخر» (نوع المستندات الموجود).',
                        'section_type' => 'warehouse'], // batch 30: only a «بيان المستودع» section of a split bundle fills it
        'asbuilt'   => ['title' => 'As-Built (الرسم والكروكي)', 'doc_type' => 'sketch', 'accept' => '.pdf,.dxf,.png,.jpg,.jpeg,.webp',
                        'hint' => 'PDF أو DXF أو صور.'],
    ];

    /** consultant handover / UDS update: manual log through the existing operational stage (LifecycleRepository) */
    public const MANUAL_LOG_STAGES = ['consultant_review', 'uds_revision'];

    public const EXPORTS = [
        'print'       => 'المقايسة للطباعة',
        'certificate' => 'شهادة المقايسة',
        'form155'     => 'نموذج 155',
        'full-pack'   => 'الحزمة الكاملة',
        'xlsx'        => 'ملف Excel الرسمي',
    ];

    public function __construct(
        private readonly WorkOrderRepository $woRepo,
        private readonly BoqRepository $boqRepo,
        private readonly DocumentRepository $docRepo,
        private readonly ExcelParserService $excelParser,
        private readonly OcrService $ocrService,
        private readonly TrenchCalcEngine $trenchCalc,
        private readonly RulesEngine $rulesEngine,
        private readonly SiteQuestionService $siteQService,
        private readonly OrderFrameChecks $frameChecks,
        private readonly SapRepository $sapRepo,
        private readonly CatalogRepository $catalogRepo,
        private readonly RadarService $radar,
        private readonly string $rootDir
    ) {
    }

    /**
     * @return array<string, mixed>|null null = no such order
     */
    public function build(int $orderId): ?array
    {
        $order = $this->woRepo->findById($orderId);
        if ($order === null) {
            return null;
        }
        $isApproved = (string)$order['status'] === 'approved';
        $boqItems = $this->boqRepo->listByOrder($orderId);
        $docView = $this->docRepo->withoutIdenticalCopies($this->docRepo->listByOrder($orderId));
        $documents = $docView['documents'];
        $materials = $this->excelParser->listMaterials($orderId);
        $sapMatched = $this->sapRepo->listByWoNumber((string)$order['wo_number']);
        $qtyRows = $this->excelParser->listQtyCalcRows($orderId);
        $trenchRows = $this->trenchCalc->listTrenchRows($orderId);
        $calcTrenchRows = TrenchCalcEngine::calcRows($trenchRows);
        $warnings = $this->rulesEngine->listWarnings($orderId);
        $ocrResults = $this->ocrService->listByOrder($orderId);
        $drawingCounts = $this->trenchCalc->getDrawingCounts($orderId);
        $siteQs = $this->siteQService->listForOrder($order, $boqItems, array_merge($materials, $sapMatched), $calcTrenchRows, $ocrResults, $qtyRows, $drawingCounts);
        $frame = $this->frameChecks->evaluate($orderId);
        $readerCache = (new DrawingReader($this->docRepo, $this->rootDir))->latest($order);
        $compareRows = $readerCache !== null ? (new DrawingCompare())->compare($order, $boqItems, $trenchRows, $readerCache) : [];
        $discrepancies = BoqPreparationService::detectDiscrepancies($qtyRows, $boqItems);
        $fin = CalculationEngine::summarizeBoq($boqItems, (float)($order['vat_rate'] ?? CalculationEngine::DEFAULT_VAT_RATE), (float)($order['deduction_amount'] ?? 0.0));
        $prePrint = SubmissionPackDataBuilder::prePrintChecklist($order, $boqItems, array_merge($materials, $sapMatched), $calcTrenchRows, $warnings);
        $gate = $this->radar->openBlockers([$orderId], true)[$orderId];
        $decisionsLog = $this->trenchCalc->listDecisions($orderId);

        $steps = [
            1 => $this->stepUpload($orderId, $documents, $isApproved),
            2 => $this->stepRead($ocrResults, $readerCache),
            3 => $this->stepQuantities($compareRows, $discrepancies, $calcTrenchRows),
            4 => $this->stepDecisions($order, $boqItems, $siteQs, $frame, $discrepancies, $decisionsLog, $isApproved),
            5 => $this->stepDraft($order, $boqItems, $fin),
            6 => $this->stepGate($prePrint, $gate, $isApproved),
            7 => $this->stepOutputs($orderId, $order, $isApproved),
        ];
        $current = null;
        foreach ($steps as $n => $s) {
            if (!$s['done'] && $current === null) {
                $current = $n;
            }
        }
        foreach ($steps as $n => &$s) {
            $s['num'] = $n;
            $s['num_text'] = RadarService::fmtInt($n);
            $s['state'] = $s['done'] ? 'done' : ($n === $current ? 'current' : 'todo');
        }
        unset($s);

        $priceYear = CatalogRepository::contractPriceYear($order);
        return [
            'order'     => $order,
            'order_id'  => $orderId,
            'approved'  => $isApproved,
            'header'    => [
                ['label' => 'رقم الأمر', 'text' => (string)$order['wo_number'], 'num' => true],
                ['label' => 'النوع', 'text' => self::blankToNull($order['wo_type'] ?? null), 'num' => true],
                ['label' => 'العقد', 'text' => self::blankToNull($order['contract_no'] ?? null), 'num' => true],
                ['label' => 'سنة الأسعار (من العقد)', 'text' => $priceYear !== null ? (string)$priceYear : null, 'num' => true],
                ['label' => 'المحطة', 'text' => self::blankToNull($order['station_no'] ?? null), 'num' => true],
                ['label' => 'اسم المشروع (وصف رمز أمر العمل)', 'text' => self::blankToNull(WorkOrderRepository::effectiveProjectName($order)), 'num' => false],
                ['label' => 'الاستشاري', 'text' => self::blankToNull(WorkOrderRepository::consultantName($order)), 'num' => false],
                ['label' => 'الموقع', 'text' => self::blankToNull($order['location'] ?? null), 'num' => false],
                ['label' => 'تاريخ التسليم', 'text' => RadarService::fmtDate($order['delivery_date'] ?? null), 'num' => true],
                ['label' => 'الجاهزية', 'text' => isset($order['readiness_score']) ? RadarService::fmtInt((int)$order['readiness_score']) . '%' : null, 'num' => true],
                ['label' => 'الحالة', 'text' => Helpers::statusMeta((string)$order['status'])['label'], 'num' => false],
                // owner 2026-12-09: the SEC state + certificate amount from أولاب (OlapRepository, read only, via RadarService)
                ['label' => 'الموقف الرسمي (SEC / أولاب)', 'text' => $this->radar->officialState($order)['text'], 'num' => false],
            ],
            'steps'      => $steps,
            'steps_total_text' => RadarService::fmtInt(count($steps)),
            'current'    => $current,
            'current_text' => $current !== null ? RadarService::fmtInt($current) : null,
        ];
    }

    // ------------------------------------------------------------------------------------------------------------ steps

    /**
     * Batch 30 (review M4): the documents that fill one upload slot. An uploaded document (parent_doc_id NULL) by the slot's
     * doc_type, as before (or by its section kind when it was uploaded with that type); a section of a split bundle ONLY by its own kind (section_type, default the slot's doc_type) —
     * an «other» section never fills «بيان المستودع»; the split bundle itself fills nothing.
     *
     * @param array<string, mixed> $slot one of self::SLOTS
     * @param list<array<string, mixed>> $documents
     * @return list<array<string, mixed>>
     */
    public static function slotDocs(array $slot, array $documents): array
    {
        $sectionType = (string)($slot['section_type'] ?? $slot['doc_type']);
        return array_values(array_filter($documents, static fn(array $d): bool => (string)($d['parse_status'] ?? '') !== 'split'
            && (($d['parent_doc_id'] ?? null) === null ? in_array((string)$d['doc_type'], [$slot['doc_type'], $sectionType], true) : (string)$d['doc_type'] === $sectionType)));
    }

    /** @param list<array<string, mixed>> $documents */
    private function stepUpload(int $orderId, array $documents, bool $isApproved): array
    {
        $slots = [];
        $filled = 0;
        foreach (self::SLOTS as $key => $slot) {
            $docs = self::slotDocs($slot, $documents);
            if ($docs !== []) {
                $filled++;
            }
            $slots[] = [
                'key' => $key, 'title' => $slot['title'], 'hint' => $slot['hint'], 'doc_type' => $slot['doc_type'], 'accept' => $slot['accept'],
                'docs' => array_map(static fn(array $d): array => [
                    'name' => (string)$d['original_name'],
                    'url'  => Helpers::url('/orders/' . $orderId . '/documents/' . (int)$d['id'] . '/' . (DocumentRepository::previewMime((string)$d['original_name']) !== null ? 'view' : 'download')),
                    'date' => RadarService::fmtDate((string)($d['created_at'] ?? '')),
                    'status' => (string)($d['parse_status'] ?? ''),
                ], $docs),
                'tag' => $docs !== [] ? 'مرفوع (' . RadarService::fmtInt(count($docs)) . ')' : 'ناقص',
                'tone' => $docs !== [] ? 'green' : 'amber',
            ];
        }
        return [
            'title' => 'ارفع الملفات الثلاثة',
            'sub'   => 'نفس رفع المستندات بتاع الأمر: الملف بيتحفظ ويتقري، والمقايسة ما بتتبنيش من الرفع.',
            'done'  => $filled === count(self::SLOTS),
            'slots' => $slots,
            'upload_url' => Helpers::url('/orders/' . $orderId . '/documents/upload'),
            'can_upload' => Auth::role() !== 'viewer',
            'tip' => self::PHOTO_TIP,
            'locked' => $isApproved,
        ];
    }

    /**
     * @param list<array<string, mixed>> $ocrResults
     * @param array<string, mixed>|null  $readerCache
     */
    private function stepRead(array $ocrResults, ?array $readerCache): array
    {
        $rows = array_map(static fn(array $o): array => [
            'doc'     => (string)($o['original_name'] ?? ''),
            'engine'  => self::blankToNull($o['engine'] ?? null),
            'wo'      => self::blankToNull($o['detected_wo_number'] ?? null),
            'conf'    => $o['confidence'] !== null ? RadarService::fmtInt((int)$o['confidence']) . '%' : null,
            'date'    => RadarService::fmtDate((string)($o['created_at'] ?? '')),
        ], $ocrResults);
        $ns = is_array($readerCache['network_summary'] ?? null) ? $readerCache['network_summary'] : null;
        $reader = [
            'present'  => $readerCache !== null,
            'source'   => $readerCache !== null ? 'قارئ المخطط (' . (string)($readerCache['rule_version'] ?? 'drawing_reader') . ')' : null,
            'segments' => is_numeric($ns['total_segments'] ?? null) ? RadarService::fmtInt((int)$ns['total_segments']) : null,
            'doubt'    => is_numeric($ns['doubt_segments'] ?? null) ? RadarService::fmtInt((int)$ns['doubt_segments']) : null,
            'length'   => is_numeric($ns['total_length_m'] ?? null) ? RadarService::fmtQty((float)$ns['total_length_m']) : null,
        ];
        return [
            'title' => 'القراءة',
            'sub'   => 'قراءة المستندات (OCR) وقارئ المخطط — نفس اللي في تبويبي المستندات والحفريات.',
            'done'  => $rows !== [] || $reader['present'],
            'ocr'   => $rows,
            'reader' => $reader,
        ];
    }

    /**
     * @param list<array<string, mixed>> $compareRows
     * @param list<array<string, mixed>> $discrepancies
     * @param list<array<string, mixed>> $calcTrenchRows
     */
    private function stepQuantities(array $compareRows, array $discrepancies, array $calcTrenchRows): array
    {
        $rows = array_map(static fn(array $r): array => [
            'label'   => (string)$r['label'],
            'code'    => self::blankToNull($r['boq_code'] ?? null),
            'drawing' => $r['drawing'] !== null ? RadarService::fmtQty((float)$r['drawing']) : null,
            'boq'     => $r['boq'] !== null ? RadarService::fmtQty((float)$r['boq']) : null,
            'status'  => DrawingCompare::statusLabel((string)$r['status']),
            'tone'    => match ((string)$r['status']) { 'match' => 'green', 'diff' => 'red', 'no_boq' => 'amber', default => 'muted' },
            'note'    => (string)($r['note'] ?? ''),
        ], $compareRows);
        $diffs = count(array_filter($compareRows, static fn(array $r): bool => (string)$r['status'] === 'diff'));
        return [
            'title' => 'الحصر: المخطط مقابل المقايسة',
            'sub'   => 'مقارنة للعرض بس (DrawingCompare)، والمقايسة ما بتتغيرش من هنا.',
            'done'  => $compareRows !== [] && $diffs === 0 && $discrepancies === [],
            'rows'  => $rows,
            'trench_count' => RadarService::fmtInt(count($calcTrenchRows)),
            'diff_count'   => RadarService::fmtInt($diffs),
            'qty_diff_count' => RadarService::fmtInt(count($discrepancies)),
        ];
    }

    /**
     * Clear decisions (one click): D-09 lines → verify-all; the site answers the documents suggest (tier A/B) →
     * accept-suggested; a quantity-survey difference on a single BOQ row → apply-calc. Ambiguous ones (two choices):
     * a site question with no suggestion (لا / نعم + كمية), an amber frame marker without a decision (two preset
     * decisions + the reason the route requires). A survey difference on several rows needs the row → the review tab.
     *
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $boqItems
     * @param list<array<string, mixed>> $siteQs
     * @param array<string, mixed>       $frame
     * @param list<array<string, mixed>> $discrepancies
     * @param list<array<string, mixed>> $decisionsLog
     */
    private function stepDecisions(array $order, array $boqItems, array $siteQs, array $frame, array $discrepancies, array $decisionsLog, bool $isApproved): array
    {
        $orderId = (int)$order['id'];
        $base = '/orders/' . $orderId;
        $clear = [];
        $ambiguous = [];

        // decision D4 (review M4): a line out of the totals (panel 13a) is not awaiting review
        // batch 29 (+ M5): «أكّد الكل» confirms the lines with a real source only; rule lines «محسوبة من القواعد، راجعها» and lines
        // with no source «محتاج مصدر قبل التأكيد» are listed
        $bySource = BoqRepository::unverifiedBySource($boqItems);
        $unverified = count($bySource['with']);
        if ($unverified > 0) {
            $clear[] = ['kind' => 'verify_all', 'title' => 'بنود مستخرجة آلياً مستنية تأكيدك', 'detail' => RadarService::fmtInt($unverified) . ' سطر بمصدر'
                . ($bySource['rules'] !== [] ? ' — و' . RadarService::fmtInt(count($bySource['rules'])) . ' سطر ' . BoqRepository::RULES_REVIEW_NOTE : '')
                . ($bySource['infer'] !== [] ? ' — و' . RadarService::fmtInt(count($bySource['infer'])) . ' سطر ' . BoqRepository::AUTO_INFER_NOTE : '')
                . ($bySource['without'] !== [] ? ' — و' . RadarService::fmtInt(count($bySource['without'])) . ' سطر ' . BoqRepository::NEEDS_SOURCE_NOTE : ''),
                'action' => Helpers::url($base . '/boq/verify-all'), 'button' => 'أكّد ' . RadarService::fmtInt($unverified) . ' سطر بمصدر', 'fields' => [], 'perm' => 'orders.verify'];
        }
        $open = array_values(array_filter($siteQs, static fn(array $q): bool => empty($q['answered']) && ($q['blocking'] ?? true) !== false));
        $suggested = array_values(array_filter($open, static fn(array $q): bool => in_array($q['suggested_tier'] ?? '', ['A', 'B'], true) && (float)($q['suggested_qty'] ?? 0) > 0));
        if ($suggested !== []) {
            $clear[] = ['kind' => 'accept_suggested', 'title' => 'إجابات أسئلة الموقع اللي المستندات اقترحتها (A/B)',
                'detail' => implode(' · ', array_map(static fn(array $q): string => (string)$q['q_id'] . ' = ' . RadarService::fmtQty((float)$q['suggested_qty']), $suggested)),
                'action' => Helpers::url($base . '/site-questions/accept-suggested'), 'button' => 'ثبّت المقترح', 'fields' => [], 'perm' => 'orders.edit'];
        }
        foreach ($discrepancies as $dc) {
            if ($dc['boq_item_id'] === null && count($dc['boq_rows']) > 1) {
                $ambiguous[] = ['kind' => 'link', 'title' => 'فرق الحصر في بند ' . $dc['item_code'] . ' (البند في أكتر من صف)',
                    'detail' => 'الحصر ' . RadarService::fmtQty((float)$dc['calc_qty']) . ' · المقايسة ' . RadarService::fmtQty((float)$dc['boq_qty']) . ' — اختار الصف من المراجعة',
                    'link' => Helpers::url($base . '?tab=review'), 'choices' => []];
                continue;
            }
            $clear[] = ['kind' => 'apply_calc', 'title' => 'فرق الحصر في بند ' . $dc['item_code'],
                'detail' => 'الحصر ' . RadarService::fmtQty((float)$dc['calc_qty']) . ' · المقايسة ' . RadarService::fmtQty((float)$dc['boq_qty']) . ' ' . (string)$dc['unit'],
                'action' => Helpers::url($base . '/discrepancies/apply-calc'), 'button' => 'اعتمد كمية الحصر', 'perm' => 'orders.edit',
                'fields' => ['item_code' => (string)$dc['item_code'], 'target_qty' => (string)$dc['calc_qty'], 'boq_item_id' => (string)($dc['boq_item_id'] ?? '')]];
        }
        foreach ($open as $q) {
            if (in_array($q, $suggested, true)) {
                continue;
            }
            $ambiguous[] = ['kind' => 'site_question', 'title' => (string)$q['question_text'], 'detail' => (string)($q['source_hint'] ?? ''),
                'action' => Helpers::url($base . '/site-questions/answer'), 'perm' => 'orders.edit', 'qty_field' => true,
                'qty_value' => $q['suggested_qty'] !== null ? (string)$q['suggested_qty'] : '',
                'package_evidence' => $q['package_evidence'] ?? null, // shown; the quantity is then required
                'fields' => ['question_key' => (string)$q['q_id'], 'item_code' => (string)($q['item_code'] ?? '')],
                'choices' => [['name' => 'answer', 'value' => 'yes', 'label' => 'نعم (بالكمية)'], ['name' => 'answer', 'value' => 'no', 'label' => 'لا']]];
        }
        foreach ($frame['markers'] ?? [] as $mk) {
            if (($mk['tone'] ?? '') !== 'amber' || ($mk['decision'] ?? null) !== null) {
                continue;
            }
            $ambiguous[] = ['kind' => 'frame', 'title' => (string)$mk['code'] . ' — ' . (string)$mk['text'], 'detail' => 'علامة مراجعة على الفريم (RN-061): القرار بيتسجّل بالسبب.',
                'action' => Helpers::url($base . '/frame-decisions'), 'perm' => 'orders.edit', 'reason_field' => true,
                'fields' => ['code' => (string)$mk['code'], 'key' => (string)$mk['key']],
                'choices' => [['name' => 'decision', 'value' => 'القيمة صحيحة كما هي', 'label' => 'صحيحة كما هي'],
                              ['name' => 'decision', 'value' => 'تحتاج تعديل', 'label' => 'تحتاج تعديل']]];
        }
        foreach ($frame['markers'] ?? [] as $mk) {
            if (($mk['tone'] ?? '') === 'red') {
                $ambiguous[] = ['kind' => 'link', 'title' => (string)$mk['code'] . ' — ' . (string)$mk['text'], 'detail' => 'علامة حمراء: تتصلّح من المقايسة نفسها.',
                    'link' => Helpers::url($base . '?tab=review'), 'choices' => []];
            }
        }
        $log = array_map(static fn(array $d): array => [
            'code' => (string)($d['rule_code'] ?? ''),
            'note' => (string)($d['decision_note'] ?? ''),
            'by'   => self::blankToNull($d['user_name'] ?? null),
            'date' => RadarService::fmtDate((string)($d['created_at'] ?? '')),
        ], array_slice($decisionsLog, 0, 6));
        return [
            'title'     => 'القرارات',
            'sub'       => 'الواضح بيتثبّت بضغطة، والملتبس بخيارين. كل قرار بيروح لنفس مسار الأمر وبيتسجّل بمصدره وتاريخه.',
            'done'      => $clear === [] && $ambiguous === [],
            'clear'     => $clear,
            'ambiguous' => $ambiguous,
            'log'       => $log,
            'locked'    => $isApproved,
            'clear_count' => RadarService::fmtInt(count($clear)),
            'ambiguous_count' => RadarService::fmtInt(count($ambiguous)),
        ];
    }

    /**
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $boqItems
     * @param array<string, mixed>       $fin CalculationEngine::summarizeBoq
     */
    private function stepDraft(array $order, array $boqItems, array $fin): array
    {
        $year = CatalogRepository::contractPriceYear($order);
        $lines = [];
        // decision D4 (review M5): the draft lists the counted lines only (its lines add up to its totals); a line out of
        // the totals (panel 13a) is named in the sub-title as a count
        $excludedCount = count($boqItems) - count(CalculationEngine::countedItems($boqItems));
        $boqItems = CalculationEngine::countedItems($boqItems);
        foreach ($boqItems as $b) {
            $cat = $year !== null ? $this->catalogRepo->findByCodeForYear((string)$b['item_code'], $year) : null;
            $catPrice = $cat !== null ? CatalogRepository::resolvePriceForOrder($cat, $order) : null;
            $unit = $b['contractor_unit_price'] !== null ? (float)$b['contractor_unit_price'] : null;
            $lines[] = [
                'code'      => (string)$b['item_code'],
                'desc'      => (string)$b['description'],
                'unit'      => (string)$b['unit'],
                'qty'       => RadarService::fmtQty($b['quantity'] !== null ? (float)$b['quantity'] : null),
                'price'     => RadarService::fmtMoney($unit),
                'cat_price' => RadarService::fmtMoney($catPrice),
                'price_ok'  => $catPrice !== null && $unit !== null && abs($catPrice - $unit) < 0.005,
                'total'     => RadarService::fmtMoney($b['contractor_line_total'] !== null ? (float)$b['contractor_line_total'] : null),
                'state'     => (string)($b['verification_state'] ?? ''),
            ];
        }
        $woC = (float)($order['contractor_total'] ?? 0);
        $woS = (float)($order['consultant_total'] ?? 0);
        $match = abs($woC - (float)$fin['contractor_subtotal']) < 0.005 && abs($woS - (float)$fin['consultant_subtotal']) < 0.005;
        return [
            'title' => 'مسودة المقايسة',
            'sub'   => self::DRAFT_LABEL . '. الأسعار من قائمة سنة عقد الأمر بس.'
                . ($excludedCount > 0 ? ' ' . RadarService::fmtInt($excludedCount) . ' سطر برّه الإجمالي مش ظاهر هنا (لوحة «برّه الإجمالي» في تبويب البنود).' : ''),
            'done'  => $boqItems !== [] && $match,
            'contractor_total' => ['value' => $woC, 'text' => RadarService::fmtMoney($woC), 'source' => 'work_orders.contractor_total'],
            'consultant_total' => ['value' => $woS, 'text' => RadarService::fmtMoney($woS), 'source' => 'work_orders.consultant_total'],
            'lines_contractor' => ['value' => (float)$fin['contractor_subtotal'], 'text' => RadarService::fmtMoney((float)$fin['contractor_subtotal'])],
            'lines_consultant' => ['value' => (float)$fin['consultant_subtotal'], 'text' => RadarService::fmtMoney((float)$fin['consultant_subtotal'])],
            'vat_text'   => RadarService::fmtMoney((float)$fin['vat_amount']),
            'grand_text' => RadarService::fmtMoney((float)$fin['contractor_grand_total']),
            'totals_match' => $match,
            'lines_count'  => RadarService::fmtInt(count($boqItems)),
            'price_year'   => $year !== null ? (string)$year : null,
            'lines'        => $lines,
            'updated_at'   => RadarService::fmtDate((string)($order['updated_at'] ?? '')),
        ];
    }

    /**
     * @param list<array<string, mixed>>       $prePrint
     * @param array<string, int|null>          $gate RadarService::openBlockers row (with the gates)
     */
    private function stepGate(array $prePrint, array $gate, bool $isApproved): array
    {
        $checks = array_map(static fn(array $c): array => [
            'num'    => RadarService::fmtInt((int)$c['num']),
            'title'  => (string)$c['title'],
            'detail' => (string)$c['detail'],
            'ok'     => !empty($c['ok']),
        ], $prePrint);
        $parts = [
            ['label' => 'قواعد مفتوحة بخطورة «خطأ»', 'text' => RadarService::fmtInt((int)$gate['rule_errors'])],
            ['label' => 'بنود مستنية تأكيد D-09', 'text' => RadarService::fmtInt((int)$gate['unverified'])],
            ['label' => 'أسئلة موقع مفتوحة (بوابة الأسئلة)', 'text' => RadarService::fmtInt($gate['questions'])],
            ['label' => 'علامات فريم مانعة (RN-061)', 'text' => RadarService::fmtInt($gate['frame'])],
        ];
        $canApprove = !$isApproved && (int)$gate['total'] === 0 && Auth::can('orders.approve');
        return [
            'title'  => 'قبل الاعتماد',
            'sub'    => self::NO_STAMP,
            'done'   => $isApproved,
            'checks' => $checks,
            'gate'   => $parts,
            'gate_total' => RadarService::fmtInt((int)$gate['total']),
            'can_approve' => $canApprove,
            'approve_reason' => $isApproved ? 'الأمر معتمد بالفعل.' : ((int)$gate['total'] > 0 ? 'الاعتماد مقفول لحد ما الموانع تتقفل.' : (Auth::can('orders.approve') ? '' : 'صلاحيتك ما تسمحش بالاعتماد.')),
        ];
    }

    /** @param array<string, mixed> $order */
    private function stepOutputs(int $orderId, array $order, bool $isApproved): array
    {
        $exports = [];
        foreach (self::EXPORTS as $kind => $label) {
            $exports[] = ['label' => $label, 'url' => Helpers::url('/orders/' . $orderId . '/export/' . $kind), 'tag' => $isApproved ? 'معتمد' : self::DRAFT_LABEL];
        }
        $stage = (string)($order['operational_stage'] ?? '');
        $manual = [];
        foreach (self::MANUAL_LOG_STAGES as $st) {
            $manual[] = ['stage' => $st, 'label' => LifecycleRepository::operationalStageLabel($st), 'current' => $stage === $st];
        }
        return [
            'title'   => 'المخرجات',
            'sub'     => 'نفس ملفات التصدير بتاعة الأمر. التسليم للاستشاري وتعديل UDS تسجيل يدوي بس.',
            'done'    => $isApproved,
            'exports' => $exports,
            'manual'  => $manual,
            'manual_url' => Helpers::url('/orders/' . $orderId . '/stage/update'),
            // posted back unchanged: the route keeps the OLAP party when OLAP has one, else saves this field
            'stage_owner' => (string)($order['stage_owner'] ?? ''),
            'can_log' => Auth::can('lifecycle.edit'),
            'stage_label' => isset(LifecycleRepository::OPERATIONAL_STAGES[$stage]) ? LifecycleRepository::operationalStageLabel($stage) : null,
            'stage_at' => RadarService::fmtDate((string)($order['stage_updated_at'] ?? '')),
        ];
    }

    private static function blankToNull(mixed $v): ?string
    {
        $s = trim((string)($v ?? ''));
        return $s === '' ? null : $s;
    }
}
