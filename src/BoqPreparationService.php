<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use Throwable;

/**
 * End-to-End BOQ Preparation Orchestrator (مسار إعداد المقايسة المتكامل):
 *  1. Computes the 7-stage visual stepper state for any work order
 *  2. Runs one-click Auto-Prepare BOQ (parse pending docs -> trench rules R-04..R-11 -> qty calc sync -> drawing rules D-02..D-07 -> rules evaluation)
 *  3. Detects and resolves concrete discrepancies between Qty Calc (الحصر) and BOQ (بيان الأعمال)
 */
final class BoqPreparationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly DocumentRepository $docRepo,
        private readonly ExcelParserService $excelParser,
        private readonly OcrService $ocrService,
        private readonly TrenchCalcEngine $trenchCalc,
        private readonly BoqRepository $boqRepo,
        private readonly RulesEngine $rulesEngine,
        private readonly AuditLogger $auditLogger,
        private readonly ?SmartSuggestionEngine $smartEngine = null
    ) {
    }

    /**
     * Builds the 7-stage visual workflow stepper state for an order.
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $documents
     * @param array<int, array<string, mixed>> $trenchRows
     * @param array<int, array<string, mixed>> $qtyRows
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $warnings
     * @param array<string, mixed>|null $lifecycle
     * @return array<int, array{num:int,label:string,tab:string,state:string}>
     */
    public static function buildWorkflowStepper(
        array $order,
        array $documents,
        array $trenchRows,
        array $qtyRows,
        array $boqItems,
        array $warnings,
        ?array $lifecycle
    ): array {
        $hasDocs = $documents !== [];
        $hasParsed = false;
        foreach ($documents as $d) {
            if (in_array((string)$d['parse_status'], ['parsed', 'ocr_done'], true)) {
                $hasParsed = true;
                break;
            }
        }
        $hasQty = ($trenchRows !== [] || $qtyRows !== []);
        $hasBoq = $boqItems !== [];

        $errors = 0;
        foreach ($warnings as $w) {
            if (($w['severity'] ?? '') === 'error') {
                $errors++;
            }
        }
        $unverified = 0;
        foreach (CalculationEngine::countedItems($boqItems) as $b) { // review M-A: lines out of the totals are not «unreviewed»
            if (($b['verification_state'] ?? '') === 'auto_extracted') {
                $unverified++;
            }
        }
        $reviewed = ($hasBoq && $errors === 0 && $unverified === 0);
        $approved = ((string)$order['status'] === 'approved');
        $collected = in_array((string)($lifecycle['collection_status'] ?? 'pending'), ['certified', 'invoiced', 'partially_collected', 'collected'], true);

        $rawSteps = [
            [1, 'المرفقات',          'documents',  $hasDocs],
            [2, 'الاستخراج',         'documents',  $hasParsed],
            [3, 'حساب الكميات',      'quantities', $hasQty || $hasBoq],
            [4, 'بيان الأعمال',      'boq',        $hasBoq],
            [5, 'التأكيد والمراجعة', 'review',     $reviewed],
            [6, 'الاعتماد',          'log',        $approved],
            [7, 'الشهادة والتحصيل',  'log',        $collected],
        ];

        $result = [];
        $activeAssigned = false;
        foreach ($rawSteps as [$num, $label, $tab, $done]) {
            if ($done) {
                $state = 'done';
            } elseif (!$activeAssigned) {
                $state = 'active';
                $activeAssigned = true;
            } else {
                $state = 'pending';
            }
            $result[] = [
                'num'   => $num,
                'label' => $label,
                'tab'   => $tab,
                'state' => $state,
            ];
        }

        return $result;
    }

    /**
     * The suggestions auto-prepare may stage by itself: never a derived supplementary rule (suggest_only — L1 / L2 / L3 /
     * P1 / M2 / D1 / T2, docs/supplementary_rules_derivation_2026-12-09.md: «suggestions only, never auto-written»), never
     * a card without a quantity (M2 site question), and never a card from an unconfirmed material link (B2 item 7 rule A,
     * owner 2026-12-08: a «proposed» / «conflict» link = tier C, `link_unconfirmed`). A person still applies them with one click.
     * Never a tier-C card either (golden exam 2026-12-09, 23 approved 2021 certificates: the tier-C S-04 «historical
     * learning» cards — 307030001, 309010102, 501010005, 305010101, 506000007 … — were staged on 21 orders, +14,116 SAR,
     * none of them on the certificates). The one exception is a rule that keeps its staging on purpose
     * (SmartSuggestionEngine::supplementaryRule(…, stageable: true)): its card carries rule_id and is not suggest_only.
     * No rule uses it today — P2 (the Balady permits read from the documents) was its only user and is out of every
     * calculation since batch 20 (owner 2026-12-10, docs/CONFLICTS_LEDGER.md L-09 / L-10); P1 (S-07 by type / surface) is
     * a guidance suggestion (suggest_only), never staged.
     *
     * @param list<array<string, mixed>> $suggestions
     * @return list<array<string, mixed>>
     */
    public static function stageable(array $suggestions, bool $unattended = false): array
    {
        // $unattended (autoPrepare: nobody sees a preview): a card marked needs_confirm stays a suggestion
        return array_values(array_filter($suggestions, static fn(array $s): bool => empty($s['suggest_only']) && empty($s['link_unconfirmed'])
            && !($unattended && !empty($s['needs_confirm']))
            && (float)($s['quantity'] ?? 0) > 0
            && ((string)($s['confidence_tier'] ?? '') !== 'C' || (string)($s['rule_id'] ?? '') !== '')));
    }

    /**
     * Drops every suggestion whose code is in $rejected (BoqRepository::rejectedSuggestionCodes, normalized codes).
     *
     * @param list<array<string, mixed>> $suggestions
     * @param array<string, true> $rejected
     * @return array{0: list<array<string, mixed>>, 1: list<string>} [kept suggestions, skipped codes]
     */
    public static function withoutRejected(array $suggestions, array $rejected): array
    {
        if ($rejected === []) {
            return [$suggestions, []];
        }
        $kept = [];
        $skipped = [];
        foreach ($suggestions as $s) {
            $code = (string)($s['item_code'] ?? '');
            if (isset($rejected[BoqRepository::normCode($code)])) {
                $skipped[] = $code;
                continue;
            }
            $kept[] = $s;
        }
        return [$kept, $skipped];
    }

    /**
     * One-click Auto-Prepare BOQ pipeline:
     * parses pending docs, calculates trenches, syncs qty calc rows, applies drawing counts,
     * and evaluates all rules (D-01..D-09).
     *
     * Spec «preview before dangerous buttons» §3-6: the run is two steps — parsePendingDocuments() (reads the files,
     * never touches the BOQ; runs outside the preview guard) and buildBoq() (everything that changes the BOQ; the routes
     * run it inside BoqChangeGuard, one transaction). autoPrepare() keeps calling both (scripts / tests).
     *
     * @return array{parsed_docs:int,trench_items:int,qty_items:int,drawing_items:int,score:int,errors:int}
     */
    public function autoPrepare(int $workOrderId, int $userId, string $actorRole): array
    {
        return $this->buildBoq($workOrderId, $userId, $actorRole, $this->parsePendingDocuments($workOrderId), true);
    }

    /**
     * Step 1 of autoPrepare: reads the order's pending documents (SAP / quantity-calc / UDS Excel, OCR of sketches and
     * PDFs) into the input tables and marks their parse status. Never writes a BOQ line. Some parsers open their own
     * transaction, so this never runs inside the preview guard. Returns the number of documents read.
     */
    public function parsePendingDocuments(int $workOrderId): int
    {
        $parsedDocs = 0;
        $docs = $this->docRepo->listByOrder($workOrderId);
        foreach ($docs as $doc) {
            if ((string)$doc['parse_status'] !== 'pending') {
                continue;
            }
            $path = $this->docRepo->getFilePath($doc);
            if (!is_file($path)) {
                continue;
            }
            $ext = strtolower(pathinfo((string)$doc['original_name'], PATHINFO_EXTENSION));
            try {
                if ($doc['doc_type'] === 'sap_excel' && in_array($ext, ['xlsx', 'csv'], true)) {
                    $r = $this->excelParser->parseSapFile($workOrderId, (int)$doc['id'], $path, $ext);
                    $this->docRepo->updateParseStatus((int)$doc['id'], ExcelParserService::sapImportStatus($r), ExcelParserService::sapImportSummary($r));
                    $parsedDocs++;
                } elseif ($doc['doc_type'] === 'qty_calc_excel' && in_array($ext, ['xlsx', 'csv'], true)) {
                    $r = $this->excelParser->parseQtyCalcFile($workOrderId, (int)$doc['id'], $path, $ext);
                    $this->docRepo->updateParseStatus((int)$doc['id'], 'parsed', "تم استخراج {$r['imported']} بند كميات.");
                    $parsedDocs++;
                } elseif ($doc['doc_type'] === 'other' && in_array($ext, ['xlsx', 'csv'], true)) {
                    $probeRows = SimpleXlsx::readFile($path, $ext);
                    if (ExcelParserService::isUdsRows($probeRows)) {
                        $uds = $this->excelParser->parseUdsFile($workOrderId, (int)$doc['id'], $path, $ext);
                        $this->docRepo->updateParseStatus((int)$doc['id'], 'parsed', ExcelParserService::sapImportSummary(['imported' => 0, 'skipped' => 0, 'uds' => $uds]));
                        $parsedDocs++;
                    }
                } elseif (in_array($doc['doc_type'], ['sketch', 'materials_list', 'other'], true) && in_array($ext, ['pdf', 'png', 'jpg', 'jpeg', 'webp'], true)) {
                    $ocr = $this->ocrService->processDocument($workOrderId, $doc, $path);
                    $this->docRepo->updateParseStatus((int)$doc['id'], 'ocr_done', 'OCR (' . $ocr['engine'] . ')');
                    $parsedDocs++;
                }
            } catch (Throwable $e) {
                $this->docRepo->updateParseStatus((int)$doc['id'], 'failed', $e->getMessage());
            }
        }
        // batch 32 (G1): a sketch section whose reading is a stale slice of a bundle read before batch 31 (no table block,
        // the two OCR engines glued) is read again from its own cut file before the build (OcrService::sketchReadingStale)
        try {
            $parsedDocs += count($this->ocrService->rereadStaleSketchSections($workOrderId, $this->docRepo));
        } catch (Throwable $e) {
            error_log('[MI PRO] sketch section re-read #' . $workOrderId . ': ' . $e->getMessage()); // the old reading stays
        }
        return $parsedDocs;
    }

    /**
     * Step 2 of autoPrepare: everything that builds / changes the BOQ from the inputs already read (materials from OCR
     * screenshots, empty header fields, sketch trench rows, trench rules, quantity-calc sync, drawing rules, staged
     * suggestions, rules evaluation, audit). No transaction of its own: inside the preview guard it is one transaction.
     *
     * @return array{parsed_docs:int,trench_items:int,qty_items:int,drawing_items:int,score:int,errors:int}
     */
    /**
     * Decision D5: the sources the preparation did not find on the active attachments (a statement, never a refusal).
     *
     * @param array<int, array<string, mixed>> $ocrResults OcrService::listByOrder (active documents only)
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array<string, mixed>> $trenchRows
     * @param int $sapMovements the order's SAP movements (sap_movements rows) — review L4: a missing UDS / warehouse
     *        statement is named exactly, and never as «no materials» when SAP issues exist
     * @return list<string>
     */
    public static function missingSources(array $ocrResults, array $materials, array $trenchRows, int $sapMovements = 0): array
    {
        return array_column(self::missingSourceReasons($ocrResults, $materials, $trenchRows, $sapMovements), 'text');
    }

    /**
     * missingSources with the key of each reason (batch 30, «ليه مفيش بنود»): sketch (no sketch lengths and no trench
     * row), materials (neither UDS «الكمية الفعلية» nor a warehouse «المستخدم بالموقع»), uds / store (one of them missing),
     * cables (a counted trench row with no LV / MV cable — TrenchCalcEngine::accumulate makes no line of it; batch 31 C:
     * `segments` = the segments those rows name — «عدد الكابلات للمقطع X» written by OcrService::segmentRowCables, else
     * the row's own from → to — for the «ليه مفيش بنود» card).
     *
     * @return list<array{key:string, text:string, segments?:list<string>}>
     */
    public static function missingSourceReasons(array $ocrResults, array $materials, array $trenchRows, int $sapMovements = 0): array
    {
        $hasSketch = false;
        foreach ($ocrResults as $o) {
            foreach ((json_decode((string)($o['extracted_items_json'] ?? '[]'), true) ?: []) as $it) {
                if (preg_match('/^(AS|NG|T|I|CONC):\s*\d/', (string)($it['context'] ?? '')) === 1) {
                    $hasSketch = true;
                    break 2;
                }
            }
        }
        $out = [];
        if (!$hasSketch && $trenchRows === []) {
            $out[] = ['key' => 'sketch', 'text' => 'كروكي بأطوال الحفر (AS / NG / T)'];
        }
        // the material columns (owner 2026-12-09): planned_qty = UDS «الكمية الفعلية», disbursed_qty = بيان المستودع
        // «المستخدم بالموقع» only; SAP movements are the issue record, not either of them
        $hasUds = false;
        $hasStore = false;
        foreach ($materials as $m) {
            $hasUds = $hasUds || (float)($m['planned_qty'] ?? 0) > 0;
            $hasStore = $hasStore || (float)($m['disbursed_qty'] ?? 0) > 0;
        }
        if (!$hasUds && !$hasStore) {
            $out[] = ['key' => 'materials', 'text' => 'قائمة UDS (الكمية الفعلية) وبيان المستودع (المستخدم بالموقع)'
                . ($sapMovements > 0 ? ' — موجود ' . $sapMovements . ' حركة صرف SAP بس' : ' — ومفيش حركات صرف SAP')];
        } elseif (!$hasUds) {
            $out[] = ['key' => 'uds', 'text' => 'قائمة UDS (الكمية الفعلية)'];
        } elseif (!$hasStore) {
            $out[] = ['key' => 'store', 'text' => 'بيان المستودع (المستخدم بالموقع)'];
        }
        $noCable = false;
        $segments = [];
        foreach ($trenchRows as $tr) {
            if ((int)($tr['lv_cables'] ?? 0) === 0 && (int)($tr['mv_cables'] ?? 0) === 0 && empty($tr['calc_excluded'])) {
                $noCable = true;
                if (preg_match('/' . OcrService::SEGMENT_CABLES_MISSING . ' ([^:—]+):/u', (string)($tr['notes'] ?? ''), $sm) === 1) {
                    foreach (preg_split('/،\s*/u', trim($sm[1], " \t…")) ?: [] as $seg) {
                        $segments[] = trim($seg);
                    }
                } elseif (trim((string)($tr['from_ref'] ?? '')) !== '' && trim((string)($tr['to_ref'] ?? '')) !== '') {
                    $segments[] = trim((string)$tr['from_ref']) . ' – ' . trim((string)$tr['to_ref']);
                }
            }
        }
        if ($noCable) {
            $out[] = ['key' => 'cables', 'text' => 'جهد / عدد الكابلات في الحفر (سؤال للموقع)', 'segments' => array_values(array_unique(array_filter($segments, static fn(string $x): bool => $x !== '')))];
        }
        return $out;
    }

    /** Batch 30: the preview actions that build the BOQ — a no-op of one of them on an empty BOQ shows «ليه مفيش بنود». */
    public const WHY_EMPTY_ACTIONS = ['auto-prepare', 'trench.calculate'];

    /**
     * Batch 30 «ليه مفيش بنود» (coordinator 2026-12-11): why the order's BOQ has no active line, in plain Arabic, each line
     * with the tab that fixes it — from the same reasons as missingSources (missingSourceReasons). [] when the BOQ has a
     * line. tech = the reason key (shown only inside «تفاصيل فنية»). Display only: reads, never writes.
     *
     * @return list<array{text:string, link:string, link_label:string, tech:string}>
     */
    public function whyEmpty(int $orderId): array
    {
        if (CalculationEngine::countedItems($this->boqRepo->listByOrder($orderId)) !== []) { // an active (counted) line = not empty
            return [];
        }
        $sapCount = $this->pdo->prepare('SELECT COUNT(*) FROM sap_movements WHERE wo_number = (SELECT wo_number FROM work_orders WHERE id = :id)');
        $sapCount->execute([':id' => $orderId]);
        $reasons = self::missingSourceReasons($this->ocrService->listByOrder($orderId), $this->excelParser->listMaterials($orderId),
            $this->trenchCalc->listTrenchRows($orderId), (int)$sapCount->fetchColumn());
        $keys = array_column($reasons, 'text', 'key');
        $base = '/orders/' . $orderId;
        $lines = [];
        if (isset($keys['cables'])) {
            $lines[] = ['text' => 'صفوف الحفر من غير عدد كابلات: أدخل العدد في جدول الحفر أو ارفع بيان التمديد',
                'link' => $base . '?tab=quantities&edit=1#rn061-excavation-table', 'link_label' => 'افتح جدول الحفر', 'tech' => 'missingSources: cables'];
            // batch 31 (C): a line per segment with no cable mark on the drawing — never a default count; entered there
            foreach ($reasons as $rs) {
                foreach ($rs['key'] === 'cables' ? array_slice($rs['segments'] ?? [], 0, 12) : [] as $seg) {
                    $lines[] = ['text' => OcrService::SEGMENT_CABLES_MISSING . ' ' . $seg . ': أدخله في جدول الحفر',
                        'link' => $base . '?tab=quantities&edit=1#rn061-excavation-table', 'link_label' => 'افتح جدول الحفر', 'tech' => 'missingSources: cables segment'];
                }
            }
        }
        if (isset($keys['sketch'])) {
            $lines[] = ['text' => 'مفيش كروكي فيه أطوال الحفر: ارفع الكروكي', 'link' => $base . '?tab=documents', 'link_label' => 'افتح المستندات',
                'tech' => 'missingSources: sketch'];
        }
        if (isset($keys['materials'])) {
            $lines[] = ['text' => 'مفيش قائمة مواد مقروءة ولا بيان مستودع: ارفعهم', 'link' => $base . '?tab=documents', 'link_label' => 'افتح المستندات',
                'tech' => 'missingSources: materials'];
        }
        if ($lines === []) {
            $lines[] = ['text' => 'النظام ما لقاش بنود يطلّعها من المستندات الحالية: أضف البنود من بيان الأعمال', 'link' => $base . '?tab=boq',
                'link_label' => 'افتح بيان الأعمال', 'tech' => 'missingSources: none'];
        }
        return $lines;
    }

    /**
     * The readings the automatic writers may use (design materials_list_doc (a)): a whole «قائمة المواد» file gives cards
     * and checks only, so nothing that writes by itself (materials, header fields, trench rows, staged lines) reads it;
     * a section of a split package as before.
     *
     * @param array<int, array<string, mixed>> $ocrResults OcrService::listByOrder
     * @return list<array<string, mixed>>
     */
    public function automaticReadings(int $workOrderId, array $ocrResults): array
    {
        $listFiles = [];
        foreach ($this->docRepo->listByOrder($workOrderId) as $d) {
            if ((string)$d['doc_type'] === 'materials_list' && (int)($d['parent_doc_id'] ?? 0) === 0) {
                $listFiles[(int)$d['id']] = true;
            }
        }
        return array_values(array_filter($ocrResults, static fn(array $o): bool => !isset($listFiles[(int)($o['document_id'] ?? 0)])));
    }

    public function buildBoq(int $workOrderId, int $userId, string $actorRole, int $parsedDocs = 0, bool $unattended = false): array
    {
        // Lightning Step 1B: Auto-import materials from any YSMS0H9 OCR screenshots if not yet in wo_materials
        $ocrResults = $this->ocrService->listByOrder($workOrderId);
        $autoReadings = $this->automaticReadings($workOrderId, $ocrResults); // what writes by itself below reads these
        $materials  = $this->excelParser->listMaterials($workOrderId);
        $existingMatNorms = [];
        foreach ($materials as $em) {
            $existingMatNorms[ltrim(strtoupper((string)$em['material_code']), '0')] = true;
        }
        // UDS materials (owner 2026-12-09, MaterialScreenFill): PLANNED ← the UDS «الكمية الفعلية», ISSUED (disbursed) ← the
        // warehouse «المستخدم بالموقع» ONLY («لا ماياخدش المصروفه من uds لان العمود خاص بكمية المستودع»): a code without a
        // statement keeps ISSUED empty (0, shown «—»), the rules count its PLANNED. New codes are added; existing rows are
        // filled too (a value a person entered is never overwritten; a UDS value found in ISSUED is archived, then moved out)
        $screenValues = MaterialScreenFill::valuesByCode(MaterialScreenFill::screensFromOcr($autoReadings));
        $ysmsImported = 0;
        foreach ($screenValues as $normMc => $sv) {
            if (isset($existingMatNorms[$normMc])) {
                continue;
            }
            $mc = $sv['code'];
            $mg = $sv['group'];
            $issued = $sv['issued']; // the warehouse «المستخدم بالموقع», null = no statement for the code
            if ($sv['in_ysms']) {
                // AG-5: an unread «الفعلية» = the OCR cell was not read — the row is kept (flagged for review), never dropped
                $unread = $sv['unread'];
                if (!($unread || (float)$sv['planned'] > 0 || (float)$issued > 0)) {
                    continue;
                }
                $this->excelParser->addManualMaterial(
                    $workOrderId,
                    $mc,
                    MaterialCatalog::catalogDescription($mc), // the catalog's text only (owner 2026-12-09), '' when not in it
                    MaterialCatalog::unitOf(['material_code' => $mc, 'unit' => 'EA']), // the screen has no unit column
                    (float)($issued ?? 0.0),
                    0.0,
                    0.0,
                    ($unread ? 'راجع: الكمية الفعلية ما اتقراتش من لقطة YSMS0H9 (OCR) · ' : '')
                    . MaterialScreenFill::MARK_YSMS . ($mg !== '' ? " · MAT_GROUP={$mg}" : '')
                    . ($issued !== null ? ' · ' . sprintf(MaterialScreenFill::NOTE_ISSUED_WAREHOUSE, (int)$sv['issued_doc']) : '')
                );
            } else {
                if ($issued === null || $issued <= 0) {
                    continue; // nothing used on site per the statement: no row (its «المصروف» is not ISSUED)
                }
                $this->excelParser->addManualMaterial(
                    $workOrderId,
                    $mc,
                    MaterialCatalog::catalogDescription($mc), // the catalog's text only (owner 2026-12-09), '' when not in it
                    MaterialCatalog::unitOf(['material_code' => $mc, 'unit' => 'EA']), // the report has no unit column
                    (float)$issued, // «كمية المستودع» = المستخدم بالموقع (owner 2026-12-09)
                    0.0,
                    0.0,
                    MaterialScreenFill::MARK_WAREHOUSE . ' · منفذ=' . $issued . ' · مصروف=' . (float)($sv['wh_issued'] ?? 0)
                    . ' · ' . sprintf(MaterialScreenFill::NOTE_ISSUED_WAREHOUSE, (int)$sv['wh_doc'])
                );
            }
            $existingMatNorms[$normMc] = true;
            $ysmsImported++;
        }
        // every row of the order (the new ones get their PLANNED here): fill what is empty, move a UDS value out of ISSUED
        $screenPlan = MaterialScreenFill::plan($this->excelParser->listMaterials($workOrderId), $screenValues,
            MaterialScreenFill::udsActualDocs($this->pdo, $this->docRepo, $workOrderId));
        $ysmsImported += MaterialScreenFill::applyUpdates($this->pdo, $workOrderId, $screenPlan['updates'], $userId);
        if ($ysmsImported > 0) {
            $materials = $this->excelParser->listMaterials($workOrderId);
        }

        // Lightning Step 2: Auto-fill empty metadata (Contract 4400014765/2021 vs 4400023690/2026, WO type, station, location)
        $woStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
        $woStmt->execute([':id' => $workOrderId]);
        $orderRow = $woStmt->fetch() ?: [];
        $trenchRows = $this->trenchCalc->listTrenchRows($workOrderId);

        $metaAlerts = [];
        if ($this->smartEngine !== null && $orderRow !== []) {
            // batch 25 M3: the contract only from OLAP / the header; none = «عقد غير معروف» (stated in the summary)
            $metaAlerts = $this->smartEngine->autoFillOrderMetadata($orderRow, $autoReadings, $materials, TrenchCalcEngine::calcRows($trenchRows))['alerts'];
            $woStmt->execute([':id' => $workOrderId]);
            $orderRow = $woStmt->fetch() ?: $orderRow;
        }

        // Lightning Step 3: If no trench rows exist yet, auto-populate from OCR AutoCAD sketch lengths (AS/NG/T/I/CONC)
        $ocrTrenchesAdded = 0;
        $ocrTrenchesImplausible = [];
        if ($trenchRows === [] && $autoReadings !== []) {
            // batch 27 (guide v2 p3 check 1): the drawing reader's saved table of the same document splits the surfaces
            $readerResult = $orderRow !== [] ? (new DrawingReader($this->docRepo, dirname(__DIR__)))->latest($orderRow) : null;
            foreach ($autoReadings as $ocrRow) {
                // Phase 1 (decisions D1 / D2): the stored text read again with the current rules — the drawing table governs
                // the asphalt length, the voltage from the drawing name (L.T / H.T), never a default «1 MV cable»
                // batch 31 (C): a new reading — each row's cable count only from its segments' marks («3-300LT»), no default
                // batch 36: the employee's choices on this drawing's «راجع» surfaces (none = the table, as before)
                $ocrRow['surface_choices'] = $this->trenchCalc->surfaceChoices($workOrderId)[(int)($ocrRow['document_id'] ?? 0)] ?? [];
                $suggT = OcrService::trenchRowsFromOcr($ocrRow, (string)($orderRow['wo_type'] ?? ''), 0,
                    OcrService::readerLengthTable($readerResult, (int)($ocrRow['document_id'] ?? 0)), true);
                if ($suggT['rows'] !== []) {
                    // P0-1: idempotent + plausibility-checked insert (no duplicate sketch rows, no lengths longer than the cable pulled)
                    $ext = $this->trenchCalc->addExtractedRows($workOrderId, $suggT['rows'], isset($ocrRow['document_id']) ? (int)$ocrRow['document_id'] : null);
                    $ocrTrenchesAdded += $ext['added'];
                    $ocrTrenchesImplausible = $ext['implausible'];
                    break;
                }
            }
            if ($ocrTrenchesAdded > 0) {
                $trenchRows = $this->trenchCalc->listTrenchRows($workOrderId);
            }
        }
        // batch 32 (G1): a sketch section read again from its own file replaces the auto rows of its OLD reading (the
        // employee's rows stay and are listed «اتعدّل يدوي، ما اتغيرش»); inside the preview, archived never deleted
        $trenchReplaced = 0;
        $trenchKept = [];
        $trenchChoice = '';
        if ($trenchRows !== [] && $autoReadings !== []) {
            $re = $this->replaceStaleAutoRows($workOrderId, $autoReadings, $orderRow, $userId);
            $trenchReplaced = $re['archived'];
            $trenchKept = $re['kept'];
            $trenchChoice = $re['choice'];
            $ocrTrenchesAdded += $re['added'];
            if ($re['implausible'] !== []) {
                $ocrTrenchesImplausible = $re['implausible'];
            }
            if ($re['added'] > 0 || $re['archived'] > 0) {
                $trenchRows = $this->trenchCalc->listTrenchRows($workOrderId);
            }
        }

        $trenchRes = $this->trenchCalc->calculateAndSyncBoq($workOrderId, $userId);
        $qtyRes    = $this->excelParser->syncQtyCalcToBoq($workOrderId, $userId);

        $dc = $this->trenchCalc->getDrawingCounts($workOrderId);
        $dcSum = array_sum($dc);
        $drawingApplied = 0;
        if ($dcSum > 0) {
            $dRes = $this->trenchCalc->saveAndApplyDrawingCounts($workOrderId, $dc, $userId);
            $drawingApplied = $dRes['applied'];
        }

        // Lightning Step 5: Auto-stage high-confidence attachment-derived technical items (strictly auto_extracted under D-09!)
        $smartStaged = 0;
        $smartRejected = [];
        if ($this->smartEngine !== null && $orderRow !== []) {
            $suggList = $this->smartEngine->buildSuggestions(
                $orderRow,
                $this->boqRepo->listByOrder($workOrderId),
                $materials,
                [],
                TrenchCalcEngine::calcRows($trenchRows), // migration 015: excluded rows count in nothing
                $autoReadings
            );
            // Owner rule 2026-12-08 (order 74, migrations 021 / 028): a suggestion archived from this order was
            // rejected — the automatic run never stages it again (a person can still add it on purpose).
            [$suggList, $smartRejected] = self::withoutRejected($suggList, $this->boqRepo->rejectedSuggestionCodes($workOrderId));
            $suggList = self::stageable($suggList, $unattended);
            if ($suggList !== []) {
                $stRes = $this->smartEngine->applySuggestions(
                    $orderRow,
                    $suggList,
                    null,
                    $userId,
                    $actorRole,
                    null,
                    'auto_extracted'
                );
                $smartStaged = (int)$stRes['applied'];
            }
        }

        $eval = $this->rulesEngine->evaluate($workOrderId);

        // decision D5 (owner 2026-12-10): the preparation reads the active attachments only and never refuses — it states
        // which source it did not find, so the person knows what is missing
        $sapCount = $this->pdo->prepare('SELECT COUNT(*) FROM sap_movements WHERE wo_number = (SELECT wo_number FROM work_orders WHERE id = :id)');
        $sapCount->execute([':id' => $workOrderId]);
        $missingSources = self::missingSources($ocrResults, $this->excelParser->listMaterials($workOrderId), $this->trenchCalc->listTrenchRows($workOrderId), (int)$sapCount->fetchColumn());

        $summary = [
            'parsed_docs'    => $parsedDocs,
            'missing_sources' => $missingSources,
            'meta_alerts'    => $metaAlerts,
            'ocr_trenches'   => $ocrTrenchesAdded,
            'ocr_trenches_rejected' => $ocrTrenchesImplausible,
            'trench_duplicates_skipped' => count($trenchRes['duplicates_skipped'] ?? []),
            'trench_items'   => $trenchRes['generated'],
            'qty_items'      => $qtyRes['added'],
            // quantity-sheet rows of the trench-rule families left as a comparison (TrenchCalcEngine::TRENCH_RULE_FAMILIES)
            'qty_comparison_only' => $qtyRes['comparison_only'] ?? [],
            'drawing_items'  => $drawingApplied,
            'smart_staged'   => $smartStaged,
            'smart_skipped_rejected' => $smartRejected,
            'trench_replaced' => $trenchReplaced,   // batch 32 (G1): old auto rows archived for the new sketch reading
            'trench_kept_edited' => $trenchKept,    // the employee's rows left as they are («اتعدّل يدوي، ما اتغيرش») + archived surfaces held back (LOW-2)
            // review HIGH-1: rows that are not this drawing's own old reading → nothing replaced, the employee chooses
            'trench_needs_choice' => $trenchChoice,
            // re-review LOW-1: only the rows left as they are — the «choose» line is trench_needs_choice, its own line
            'preview_notes'  => $trenchReplaced > 0 ? $trenchKept : [],
            // the lab certificate warnings of this run (also on the review tab)
            'lab_alerts'     => array_values(array_column(array_filter($eval['items'],
                static fn(array $f): bool => in_array($f['rule_code'], RulesEngine::LAB_CERT_FINDING_CODES, true)), 'message')),
            'score'          => $eval['score'],
            'errors'         => $eval['errors'],
        ];

        $this->auditLogger->log(
            $workOrderId,
            'boq.auto_prepared',
            $userId,
            $actorRole,
            null,
            $summary,
            'تشغيل مسار إعداد المقايسة التلقائي (قراءة + حساب + مطابقة + قواعد)'
        );

        return $summary;
    }

    /**
     * Batch 32 (G1): the auto trench rows of an OLD sketch reading replaced from the reading of a sketch section read again
     * from its own file (OcrService::SECTION_REREAD_NOTE) — the rows TrenchCalcEngine::autoRowsToReplace names, through
     * addExtractedRows(MOVE_REPLACE_AUTO) (archived, never deleted; refused with nothing archived when a length is rejected
     * or no row is left). The rows the employee owns stay; the new reading adds no row of their surface. Nothing happens
     * when no section was re-read, when the order has a row typed by hand / of another drawing, or when the new rows are
     * already there.
     *
     * @param array<int, array<string, mixed>> $ocrResults OcrService::listByOrder
     * @param array<string, mixed> $orderRow
     * Review HIGH-1 (coordinator decision 2026-12-10, docs/reports/batch27_guide_v2.md:151): when the order has rows that
     * are not this drawing's own old reading (typed by hand, untagged, of another package / a deleted document, a route
     * row), nothing is replaced — `choice` = the line that sends the employee to the existing choice screen.
     *
     * @return array{added:int, archived:int, kept:list<string>, implausible:list<string>, choice:string}
     */
    /** Review HIGH-1: the sketch section was read again but the order's rows are not all its own old reading. */
    public const REREAD_CHOICE_NOTE = 'قسم الكروكي اتقرا تاني من ملفه، بس أطواله ما اتنقلتش لجدول الحفر لوحدها: على الأمر صفوف حفر مش من نفس المخطط (من غير مصدر، أو من مستند تاني، أو مسار، أو يدوي). من تبويب المستندات اضغط «نقل أطوال الكروكي إلى جدول الحفريات» واختار «استبدال» أو «إضافة مسار جديد».';

    private function replaceStaleAutoRows(int $workOrderId, array $ocrResults, array $orderRow, int $userId): array
    {
        $none = ['added' => 0, 'archived' => 0, 'kept' => [], 'implausible' => [], 'choice' => ''];
        if (!DocumentRepository::splitReady($this->pdo)) {
            return $none;
        }
        $st = $this->pdo->prepare("SELECT id, original_name FROM wo_documents WHERE work_order_id = :wo AND deleted_at IS NULL AND parent_doc_id IS NOT NULL
            AND doc_type = 'sketch' AND parse_summary LIKE :note ORDER BY id DESC");
        $st->execute([':wo' => $workOrderId, ':note' => '%' . OcrService::SECTION_REREAD_NOTE . '%']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $sec) {
            $secId = (int)$sec['id'];
            $ocrRow = null;
            foreach ($ocrResults as $o) {
                if ((int)($o['document_id'] ?? 0) === $secId) {
                    $ocrRow = $o;
                    break;
                }
            }
            if ($ocrRow === null) {
                continue;
            }
            $plan = $this->trenchCalc->autoRowsToReplace($workOrderId, $secId, (string)($ocrRow['created_at'] ?? ''));
            if ($plan['already_moved']) {   // re-review M-1: the employee chose already (or it was replaced) — no line again
                continue;
            }
            if ($plan['blocked'] !== null && $plan['blocked'] !== 'already_new') {
                return ['choice' => self::REREAD_CHOICE_NOTE] + $none;
            }
            if ($plan['blocked'] !== null || $plan['replace'] === []) {
                continue;
            }
            $readerResult = $orderRow !== [] ? (new DrawingReader($this->docRepo, dirname(__DIR__)))->latest($orderRow) : null;
            $ocrRow['surface_choices'] = $this->trenchCalc->surfaceChoices($workOrderId)[$secId] ?? []; // batch 36
            $sugg = OcrService::trenchRowsFromOcr($ocrRow, (string)($orderRow['wo_type'] ?? ''), 0, OcrService::readerLengthTable($readerResult, $secId), true);
            $rows = array_values(array_filter($sugg['rows'], static fn(array $r): bool
                => preg_match('/\((AS|NG|T|I|CER|CONC|CP)\)/', (string)($r['notes'] ?? ''), $m) !== 1 || !in_array($m[1], $plan['kept_surfaces'], true)));
            if ($rows === []) {
                continue;
            }
            $ext = $this->trenchCalc->addExtractedRows($workOrderId, $rows, $secId, TrenchCalcEngine::MOVE_REPLACE_AUTO, '', $userId,
                (string)$sec['original_name'], '', $plan['replace']);
            if ($ext['refused'] !== null || $ext['needs_choice'] !== null) {
                return ['implausible' => $ext['implausible']] + $none;
            }
            return ['added' => $ext['added'], 'archived' => $ext['archived'], 'implausible' => $ext['implausible'],
                // re-review LOW-2: a surface the employee archived is named too, never silently missing
                'kept' => array_merge(array_map([TrenchCalcEngine::class, 'keptRowLine'], $plan['kept']),
                    array_map([TrenchCalcEngine::class, 'archivedSurfaceLine'], $plan['archived_surfaces']))] + $none;
        }
        return $none;
    }

    /**
     * Computes exact row-level discrepancies between wo_qty_calc_rows and wo_boq_items (Executive Spec §7).
     *
     * @param array<int, array<string, mixed>> $qtyRows
     * @param array<int, array<string, mixed>> $boqItems
     * @return array<int, array{item_code:string,description:string,unit:string,calc_qty:float,boq_qty:float,diff:float,boq_item_id:?int}>
     */
    public static function detectDiscrepancies(array $qtyRows, array $boqItems): array
    {
        $boqItems = CalculationEngine::countedItems($boqItems); // review M-B: a line out of the totals is not billed
        if ($qtyRows === []) {
            return [];
        }

        $boqMap = [];
        foreach ($boqItems as $b) {
            $code = strtoupper(trim((string)$b['item_code']));
            if (!isset($boqMap[$code])) {
                $boqMap[$code] = ['qty' => 0.0, 'id' => (int)$b['id'], 'rows' => []];
            }
            $boqMap[$code]['qty'] = round($boqMap[$code]['qty'] + (float)$b['quantity'], 3);
            $boqMap[$code]['rows'][] = ['id' => (int)$b['id'], 'quantity' => (float)$b['quantity'], 'description' => (string)($b['description'] ?? '')];
        }

        $out = [];
        foreach ($qtyRows as $q) {
            $code = strtoupper(trim((string)$q['item_code']));
            $calcQty = round((float)$q['calc_qty'], 3);
            $boqQty = $boqMap[$code]['qty'] ?? 0.0;
            $diff = round($calcQty - $boqQty, 3);
            if (abs($diff) > 0.01) {
                $out[] = [
                    'item_code'   => $code,
                    'description' => (string)$q['description'],
                    'unit'        => (string)$q['unit'],
                    'calc_qty'    => $calcQty,
                    'boq_qty'     => $boqQty,
                    'diff'        => $diff,
                    // Several rows of the code: no row is pre-picked - the user chooses it (review MEDIUM 1, no silent guess).
                    'boq_item_id' => count($boqMap[$code]['rows'] ?? []) > 1 ? null : ($boqMap[$code]['id'] ?? null),
                    'boq_rows'    => $boqMap[$code]['rows'] ?? [],
                ];
            }
        }

        return $out;
    }

    /**
     * Resolves a quantity discrepancy by applying the verified Qty Calc quantity to the BOQ item.
     *
     * Review of the batch-1 gate (MEDIUM 3): the discrepancy compares the quantity survey with the SUM of the order's
     * rows of that code, so the code's total becomes $targetQty:
     *   - one row of the code → that row gets $targetQty ($rowId, when given, must be that row);
     *   - several rows → $rowId is required (the row shown in the review table) and must be one of them; it gets
     *     $targetQty − (the other rows of the code), which must stay ≥ 0 — never «any row» (no LIMIT 1 guess).
     * Recorded as boq.calc_qty_approved (BoqRepository::CALC_QTY_APPROVED_EVENT), not as a hand edit: the row is not
     * marked «manual» for the recalculation (manualEditedRowIds counts boq.item_edited only).
     *
     * @throws \InvalidArgumentException when the row cannot be chosen without guessing
     */
    public function applyCalcQtyToBoq(int $workOrderId, string $itemCode, float $targetQty, int $userId, string $actorRole, ?int $rowId = null): void
    {
        $stmt = $this->pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :wo AND item_code = :code ORDER BY id');
        $stmt->execute([':wo' => $workOrderId, ':code' => $itemCode]);
        $rows = $stmt->fetchAll();
        $existing = null;
        $others = 0.0;
        if (count($rows) === 1) {
            if ($rowId !== null && $rowId > 0 && (int)$rows[0]['id'] !== $rowId) {
                throw new \InvalidArgumentException("صف المقايسة #{$rowId} مش صف البند {$itemCode} في الأمر ده.");
            }
            $existing = $rows[0];
        } elseif (count($rows) > 1) {
            if ($rowId === null || $rowId <= 0) {
                throw new \InvalidArgumentException('البند ' . $itemCode . ' موجود في ' . count($rows) . ' صفوف في بيان الأعمال — لازم تحدد الصف (رقم الصف) اللي هتتعدّل كميته.');
            }
            foreach ($rows as $r) {
                if ((int)$r['id'] === $rowId) {
                    $existing = $r;
                } else {
                    $others += (float)$r['quantity'];
                }
            }
            if ($existing === null) {
                throw new \InvalidArgumentException("صف المقايسة #{$rowId} مش من صفوف البند {$itemCode} في الأمر ده.");
            }
        }

        if (is_array($existing)) {
            $rowQty = round($targetQty - $others, 3);
            if ($rowQty < 0) {
                throw new \InvalidArgumentException("كمية الحصر ({$targetQty}) أقل من مجموع صفوف البند {$itemCode} التانية ({$others}) — راجع الصفوف من «بيان الأعمال».");
            }
            $before = ['item_code' => $itemCode, 'row_id' => (int)$existing['id'], 'quantity' => (float)$existing['quantity']];
            $this->boqRepo->updateItem(
                $workOrderId,
                (int)$existing['id'],
                $rowQty,
                $existing['contractor_unit_price'] !== null ? (float)$existing['contractor_unit_price'] : null,
                $existing['consultant_unit_price'] !== null ? (float)$existing['consultant_unit_price'] : null,
                'تمت تسوية الفارق واعتماد كمية حصر الكميات (' . $targetQty . ')',
                $userId,
                true,
                BoqRepository::CALC_QTY_APPROVED_EVENT
            );
            $this->auditLogger->log($workOrderId, 'discrepancy.resolved', $userId, $actorRole, $before, ['item_code' => $itemCode, 'row_id' => (int)$existing['id'], 'quantity' => $rowQty, 'code_total' => $targetQty], 'اعتماد كمية الحصر وحل الفارق');
        } else {
            $orderStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
            $orderStmt->execute([':id' => $workOrderId]);
            $order = $orderStmt->fetch() ?: ['contract_no' => '', 'price_year' => 2026];

            $catStmt = $this->pdo->prepare('SELECT * FROM contract_items WHERE item_code = :code AND is_active = 1 LIMIT 1');
            $catStmt->execute([':code' => $itemCode]);
            $ci = $catStmt->fetch();

            $this->boqRepo->addItem($workOrderId, [
                'contract_item_id'      => is_array($ci) ? (int)$ci['id'] : null,
                'item_code'             => $itemCode,
                'description'           => is_array($ci) ? (string)$ci['description'] : "بند {$itemCode}",
                'unit'                  => is_array($ci) ? (string)$ci['unit'] : 'EA',
                'quantity'              => $targetQty,
                'contractor_unit_price' => is_array($ci) ? CatalogRepository::resolvePriceForOrder($ci, $order) : null,
                // the order's own contract year (a 2021 order never takes the 2026 consultant price)
                'consultant_unit_price' => is_array($ci) ? CatalogRepository::resolveConsultantPriceForOrder($ci, $order) : null,
                'source'                => 'calc_excel',
                'verification_state'    => 'user_reviewed',
                'notes'                 => 'أُضيف عبر تسوية فارق الحصر مع بيان الأعمال',
            ], $userId);
            $this->auditLogger->log($workOrderId, 'discrepancy.resolved', $userId, $actorRole, null, ['item_code' => $itemCode, 'quantity' => $targetQty], 'إضافة بند ناقص من الحصر إلى بيان الأعمال');
        }

        $this->rulesEngine->evaluate($workOrderId);
    }
}
