<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use Throwable;

/**
 * Task 6: Unified Contract Rules Engine (D-01 .. D-08), Warnings & Readiness Score.
 */
final class RulesEngine
{
    /**
     * Batch 32 (G3): the plain title of S1-DRAWING when the order HAS a sketch (uploaded or a section of a bundle): the
     * drawing counts are missing, not the drawing — Helpers::ruleTitle keeps it as it is (a «ناقص:» line).
     */
    public const S1_DRAWING_SKETCH_TITLE = 'ناقص: أعداد المخطط (مغذيات / كبائن / نهايات) — أدخلها من الكروكي';

    /** Batch 25 (L-01): the information note of an office file / draft with 306010006 next to the engine's 306010004. */
    public const MILLING_OFFICE_006_NOTE = 'ملف المكتب فيه 306010006 (كشط مقاول الأمانة)، والمحرك طلّع 306010004 بالفرادة. لو مقاول الأمانة هو اللي نفّذ فعلاً ارفع المستند';

    /** Batch 25 review M-3: a manual 306010006 line whose segments (trench row ids) were archived — pick them again. */
    public const MILLING_STALE_SEGMENTS_NOTE = 'سطر 306010006 بيشاور على مقاطع حفر اتأرشفت؛ حدّد المقاطع تاني';

    /**
     * Batch 29 (foundation closeout §4 item 4): rule findings whose lines are already counted one by one in the blocker
     * count (D-09 = «unverified» lines) — counted ONCE, as the lines (approvalBlockers, DashboardRepository::
     * blockerSourceCounts, scripts/phase_snapshot.php). The finding stays stored and shown; only the count skips it.
     */
    public const COUNTED_AS_LINES_RULES = ['D-09'];

    /**
     * Batch 29 b-1 (coordinator on the owner's delegation, 2026-12-10; docs/foundation_closeout_2026-12-10.md §3 b-1): an
     * order whose statement is empty (D-03 error) has the COMPUTED status «مستني المستندات» — nothing stored changes. Its
     * site questions are not counted while D-03 is active (approvalBlockers), and the overall blocker count
     * (scripts/phase_snapshot.php) lists these orders apart; D-03 itself stays a finding and keeps «اعتمد» locked.
     */
    public const AWAITING_DOCS_RULE = 'D-03';

    /** Batch 29 b-5: the note on a rule turned from a block into a warning for lack of an official source (V-22). */
    public const BLOCK_RETURNS_NOTE = '(تنبيه مش منع — يرجع منع لو ظهر مصدر أو طلب المالك)';

    /** Batch 29 b-2: the layer of the frame that needs its protected width with it (wo_trench_rows.protected_width). */
    public const D18_WIDTH_LAYER = 'إسفلتي مصان';

    /**
     * Batch 29 b-2 (L-04, no default): the choices of a D-18 segment request = ONLY the frame's layers
     * (TrenchCalcEngine::STREET_LAYERS), the protected width named next to «إسفلتي مصان»; an unpaved segment = «ترابي».
     */
    public static function d18Choices(): string
    {
        return implode('، ', array_map(static fn(string $l): string => $l === self::D18_WIDTH_LAYER ? $l . ' (+ عرض الشارع المصان)' : $l,
            TrenchCalcEngine::STREET_LAYERS));
    }
    public const AWAITING_DOCS_LABEL = 'مستني المستندات';

    /**
     * Batch 29 b-1 + review M6: «مستني المستندات» = a D-03 error (empty statement) on an order with NO active document
     * (no drawing, sketch, statement or certificate). An order that has documents and an empty statement stays in the
     * normal count («ارفع/جهّز المقايسة»). `$activeDocuments` < 0 = unknown → never awaiting.
     */
    public static function isAwaitingDocs(array $warnings, int $activeDocuments): bool
    {
        if ($activeDocuments !== 0) {
            return false;
        }
        foreach ($warnings as $w) {
            if ((string)($w['severity'] ?? '') === 'error' && strtoupper((string)($w['rule_code'] ?? '')) === self::AWAITING_DOCS_RULE) {
                return true;
            }
        }
        return false;
    }

    /**
     * «Now» for the date-based findings (D-14). A test run fixes it once for every process (MIPRO_FIXED_NOW, set by
     * tests/run_tests.ps1), so a run that crosses midnight reads the same day count in its pre-steps and its suites.
     */
    public static function now(): int
    {
        $fixed = getenv('MIPRO_FIXED_NOW');
        return ($fixed !== false && ctype_digit((string)$fixed)) ? (int)$fixed : time();
    }

    /** Batch 29 review M4: the BOQ line ids the last evaluate() confirmed from their source (b-4), for recalc_all's report. */
    private array $lastAutoConfirmed = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Batch 29 review L11 + re-review M2: how D-18 names a segment to the employee — «مقطع رقم N في جدول الحفريات» with
     * the frame's own numbering (TrenchCalcEngine::segmentPositions over ALL the order's rows), never the row id.
     *
     * @param list<array<string, mixed>> $allRows every excavation row of the order (excluded ones too)
     */
    public static function d18SegmentText(array $allRows, int $rowId): string
    {
        $pos = TrenchCalcEngine::segmentPositions($allRows)[$rowId] ?? null;
        return 'مقطع رقم ' . ($pos === null ? '؟' : (string)$pos) . ' في جدول الحفريات';
    }

    /** Batch 29 review M8: the decision code that turns a V-25 block into a warning, its permission and its audit event. */
    public const V25_DECISION_CODE = 'V-25';
    public const V25_DECISION_PERMISSION = 'orders.approve';
    public const V25_DECISION_EVENT = 'decision.v25_recorded';

    /**
     * Batch 29 review M8: the lengths V-25 compares, as they are now (read-only) — the stored V-25 finding (its text names
     * Σ trench × cables against the pulled cable per voltage) and the trench rows' totals. Kept in the decision's audit.
     *
     * @return array{v25_finding: ?array{severity:string, title:string, message:string}, trench_rows:int, trench_m:float, trench_mv_cable_m:float, trench_lv_cable_m:float}
     */
    public function v25Snapshot(int $workOrderId): array
    {
        $f = $this->pdo->prepare("SELECT severity, title, message FROM wo_warnings WHERE work_order_id = :id AND rule_code = 'V-25' ORDER BY id LIMIT 1");
        $f->execute([':id' => $workOrderId]);
        $finding = $f->fetch(PDO::FETCH_ASSOC);
        $t = $this->pdo->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(length_m), 0) AS m, COALESCE(SUM(length_m * mv_cables), 0) AS mv, COALESCE(SUM(length_m * lv_cables), 0) AS lv
            FROM wo_trench_rows WHERE work_order_id = :id');
        $t->execute([':id' => $workOrderId]);
        $tr = $t->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['v25_finding' => is_array($finding) ? $finding : null, 'trench_rows' => (int)($tr['n'] ?? 0), 'trench_m' => round((float)($tr['m'] ?? 0), 2),
            'trench_mv_cable_m' => round((float)($tr['mv'] ?? 0), 2), 'trench_lv_cable_m' => round((float)($tr['lv'] ?? 0), 2)];
    }

    /** Batch 29 review M4: the line ids the last evaluate() confirmed from their source (BoqRepository::autoConfirmFromSource). */
    public function lastAutoConfirmedIds(): array
    {
        return $this->lastAutoConfirmed;
    }

    /**
     * Evaluates all rules for a work order, saves warnings to wo_warnings,
     * updates work_orders.readiness_score, and returns the evaluation report.
     *
     * @return array{
     *   score:int,
     *   errors:int,
     *   warnings:int,
     *   infos:int,
     *   items:array<int, array{rule_code:string,severity:string,title:string,message:string}>
     * }
     */
    /** Review M-B: the codes of the order's lines out of the totals (set by evaluate) — named, never counted as billed. */
    private array $excludedCodes = [];

    public function evaluate(int $workOrderId): array
    {
        $woStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
        $woStmt->execute([':id' => $workOrderId]);
        $order = $woStmt->fetch();
        if (!is_array($order)) {
            return ['score' => 0, 'errors' => 0, 'warnings' => 0, 'infos' => 0, 'items' => []];
        }

        // batch 29 b-4 (G-01): a line whose attached official source states the same quantity is confirmed by the engine
        // first (BoqRepository::autoConfirmFromSource, audited «auto-source»); every other auto line still waits for a person
        $this->lastAutoConfirmed = (new BoqRepository($this->pdo))->autoConfirmFromSource($workOrderId);

        $boqStmt = $this->pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :id');
        $boqStmt->execute([':id' => $workOrderId]);
        $allBoqItems = $boqStmt->fetchAll();
        // review M-B: every rule reads the billed lines only — a line out of the totals (decision D4, panel 13a) is not
        // billed; a rule that has to see one names it explicitly («موجود بس برّه الإجمالي»)
        $boqItems = CalculationEngine::countedItems($allBoqItems);
        $this->excludedCodes = [];
        foreach ($allBoqItems as $xb) {
            if (CalculationEngine::isExcludedFromTotal($xb)) {
                $this->excludedCodes[strtoupper(trim((string)$xb['item_code']))] = true;
            }
        }

        $docStmt = $this->pdo->prepare('SELECT * FROM wo_documents WHERE work_order_id = :id AND deleted_at IS NULL');
        $docStmt->execute([':id' => $workOrderId]);
        $docs = $docStmt->fetchAll();

        $matStmt = $this->pdo->prepare('SELECT * FROM wo_materials WHERE work_order_id = :id');
        $matStmt->execute([':id' => $workOrderId]);
        $storedMaterials = $matStmt->fetchAll();
        $materials = ExcelParserService::withPlannedEstimate($storedMaterials); // م-5: an estimate row counts planned

        $qtyStmt = $this->pdo->prepare('SELECT * FROM wo_qty_calc_rows WHERE work_order_id = :id');
        $qtyStmt->execute([':id' => $workOrderId]);
        $qtyRows = $qtyStmt->fetchAll();

        // decision D5 (review M6): the OCR of the order's active documents only (a deleted document's reading counts in no rule)
        $ocrResults = (new OcrService($this->pdo))->listByOrder($workOrderId); // review L4: the one shared query
        $docs = PackageMaterialList::markOfficeListOnly($docs, $ocrResults);

        $trenchStmt = $this->pdo->prepare('SELECT * FROM wo_trench_rows WHERE work_order_id = :id ORDER BY id ASC');
        $trenchStmt->execute([':id' => $workOrderId]);
        // migration 015: rows excluded from the calculation (an imported duplicate not included yet) count in no check
        // (V-44 alone reads them all: it reports the excluded / not-ready ones)
        $allTrenchRows = $trenchStmt->fetchAll();
        $trenchRows = TrenchCalcEngine::calcRows($allTrenchRows);

        $dcStmt = $this->pdo->prepare('SELECT * FROM wo_drawing_counts WHERE work_order_id = :id LIMIT 1');
        $dcStmt->execute([':id' => $workOrderId]);
        $drawingCounts = $dcStmt->fetch() ?: [];

        $decStmt = $this->pdo->prepare('SELECT rule_code FROM wo_decisions WHERE work_order_id = :id');
        $decStmt->execute([':id' => $workOrderId]);
        $decidedRules = array_flip(array_map('strtoupper', $decStmt->fetchAll(PDO::FETCH_COLUMN) ?: []));

        $registry = new RuleRegistry($this->pdo);
        $k06Tolerance = $registry->getTolerance('K-06', 0.03);

        $findings = [];
        $score = 100;

        $addFinding = static function (string $code, string $severity, string $title, string $message, int $penalty) use (&$findings, &$score): void {
            $findings[] = [
                'rule_code' => $code,
                'severity'  => $severity,
                'title'     => $title,
                'message'   => $message,
            ];
            $score -= $penalty;
        };

        // -----------------------------------------------------------------
        // D-01: اكتمال البيانات الأساسية لأمر العمل
        // -----------------------------------------------------------------
        $missingMeta = [];
        // ق-هـ (docs/owner_questions_from_refs_2026-12-09.md، دليل الموظف :14): عقد مش من العقود المسعّرة = «عقد خارج التسعير»
        // ← البنود من غير سعر (CatalogRepository::isPriced)، مش 2026 افتراضي
        if (trim((string)$order['contract_no']) === '') {
            $missingMeta[] = 'رقم العقد (سنة الأسعار غير معروفة — ' . (CatalogRepository::isPriced($order) ? 'الأسعار على سنة الأمر المسجلة' : 'البنود من غير سعر') . ')';
        } elseif (CatalogRepository::contractPriceYear($order) === null) {
            $missingMeta[] = 'سنة أسعار العقد ' . trim((string)$order['contract_no']) . ' (' . CatalogRepository::OUT_OF_PRICING_LABEL . ' — البنود من غير سعر، وإجابات أسئلة الموقع ما بتضيفش بنود)';
        }
        if (trim((string)$order['location']) === '') {
            $missingMeta[] = 'الموقع';
        }
        if ($missingMeta !== []) {
            $addFinding(
                'D-01',
                'warning',
                'بيانات أمر العمل غير مكتملة',
                'الحقول التالية غير مدخلة: ' . implode('، ', $missingMeta) . '.',
                8
            );
        }

        // -----------------------------------------------------------------
        // D-02: اكتمال مستندات المعاملة الأساسية
        // -----------------------------------------------------------------
        $docTypes = array_column($docs, 'doc_type');
        $hasSketch = PackageMaterialList::hasSketch($docs);
        $hasSap = in_array('sap_excel', $docTypes, true);

        if (!$hasSketch) {
            $addFinding('D-02A', 'warning', 'الكروكي غير مرفق', 'لم يتم رفع ملف الكروكي (PDF أو صورة) ضمن مستندات أمر العمل.', 12);
        }
        if (!$hasSap) {
            $addFinding('D-02B', 'info', 'صرفية SAP مش مرفقة (اختياري)', 'ملف صرفية SAP بيترفق لما ييجي وبيحدّث أرصدة المستودع. المواد بتتحسب من موازنة مواد UDS وبيان المستودع والحصر.', 0); // board item 5 (owner 2026-12-11 «ملف الساب مش بيجي باستمرار»): information, no readiness point
        }
        // D-02D (قرار المنفّذ 2026-12-09 بند 1): مادة على الأمر من غير أي مصدر لكميتها — لا «الكمية الفعلية» من موازنة مواد
        // UDS (YSMS0H9) ولا «المستخدم بالموقع» من بيان المستودع. مدخل ناقص (مستند)، مش رقم: مانع لحد ما المستند يترفق.
        $missingMatSrc = MaterialScreenFill::missingSource($storedMaterials);
        if ($missingMatSrc !== []) {
            $addFinding('D-02D', 'error', MaterialScreenFill::MISSING_DOC_TITLE,
                'المواد ' . implode('، ', $missingMatSrc) . ' من غير «الكمية الفعلية» (موازنة مواد UDS — YSMS0H9) ولا «المستخدم بالموقع» (بيان المستودع). ارفق المستند الناقص.', 10);
        }
        // D-02C («نموذج حساب الكميات غير مرفق») ملغاة بقرار RN-027 بند 1 / RN-028: نموذج حساب الكميات مخرج النظام
        // (من جدول مقاطع الحفر)، مش مدخل — ما بيتقيّمش خالص. النموذج المرفوع (لو فيه) مصدر مقارنة بس (D-05 / الاختلافات).

        // -----------------------------------------------------------------
        // D-03: وجود بنود في بيان الأعمال (BOQ) وصلاحية الكميات
        // -----------------------------------------------------------------
        if ($boqItems === []) {
            // batch 29 review M6: with no active document = «مستني المستندات»; with documents = prepare the statement
            $addFinding(
                'D-03',
                'error',
                $docs === [] ? self::AWAITING_DOCS_LABEL . ': مفيش مستندات على الأمر' : 'ارفع/جهّز المقايسة: بيان الأعمال فاضي',
                $docs === []
                    ? 'الأمر ما عليهوش ولا مستند (كروكي، رسم، بيان، شهادة). ارفع مستندات الأمر الأول، وبعدها جهّز المقايسة.'
                    : 'الأمر عليه مستندات بس بيان الأعمال فاضي. جهّز المقايسة من المستندات المرفوعة (أو ارفع الناقص)، أو أضف البنود من تبويب «بيان الأعمال».',
                35
            );
        } else {
            $zeroQtyCount = 0;
            $missingPriceCount = 0;
            $unlinkedCount = 0;
            $unverifiedAutoCount = 0;
            foreach ($boqItems as $item) {
                if (CalculationEngine::isExcludedFromTotal($item)) {
                    continue; // decision D4 (review M4): a line out of the totals (panel 13a) is in none of D-03A/B/C / D-09
                }
                if ((float)$item['quantity'] <= 0) {
                    $zeroQtyCount++;
                }
                if ($item['contractor_unit_price'] === null || (float)$item['contractor_unit_price'] <= 0) {
                    $missingPriceCount++;
                }
                if ($item['contract_item_id'] === null) {
                    $unlinkedCount++;
                }
                if (($item['verification_state'] ?? '') === 'auto_extracted') {
                    $unverifiedAutoCount++;
                }
            }

            if ($zeroQtyCount > 0) {
                $addFinding('D-03A', 'error', 'بنود بكميات صفرية', "يوجد {$zeroQtyCount} بند في بيان الأعمال بكمية صفرية أو غير صالحة.", 12);
            }
            if ($missingPriceCount > 0) {
                $addFinding('D-03B', 'error', 'بنود ناقصة السعر التعاقدي', "يوجد {$missingPriceCount} بند بدون سعر تعاقدي (ناقص/غير مسعّر). يمنع النظام تحويل السعر الناقص إلى صفر افتراضي.", 15);
            }
            if ($unverifiedAutoCount > 0) {
                $addFinding('D-09', 'error', 'بنود مستخرجة آلياً لم تُراجع وتُؤكّد بشرياً', "يوجد {$unverifiedAutoCount} بند مستخرج آلياً (قواعد/Excel/OCR) بانتظار تأكيد المهندس في تبويب «بيان الأعمال». لا تتحول قراءة آلية غير مؤكدة إلى كمية معتمدة.", 15);
            }
            if ($unlinkedCount > 0) {
                $addFinding('D-03C', 'info', 'بنود خارج كتالوج العقد الموحد', "يوجد {$unlinkedCount} بند مخصص غير مرتبط مباشرة ببند مسجل في كتالوج العقد الموحد.", 3);
            }
        }

        // -----------------------------------------------------------------
        // D-04: مقارنة إجمالي المقاول مع إجمالي إشراف الاستشاري (العقد الموحد)
        // -----------------------------------------------------------------
        $cTotal = (float)$order['contractor_total'];
        $sTotal = (float)$order['consultant_total'];
        if (!CatalogRepository::hasConsultant($order)) {
            // no consultant before the 2021 unified contract (owner 2026-12-09): a consultant total of 0 is correct, no D-04
        } elseif ($cTotal > 0 && $sTotal > 0) {
            if ($sTotal > $cTotal) {
                $addFinding(
                    'D-04',
                    'error',
                    'إجمالي الاستشاري أكبر من إجمالي المقاول',
                    'قيمة إشراف الاستشاري تتجاوز إجمالي قيمة المقاول. يرجى مراجعة أسعار البنود في بيان الأعمال.',
                    15
                );
            } else {
                $ratio = ($sTotal / max($cTotal, 0.01)) * 100;
                if ($ratio > 25.0 && $ratio < 95.0) {
                    $addFinding(
                        'D-04',
                        'warning',
                        'نسبة الاستشاري إلى المقاول مرتفعة',
                        sprintf('نسبة إجمالي الاستشاري إلى إجمالي المقاول هي %.1f%%. تحقق من تسعير بنود الإشراف.', $ratio),
                        6
                    );
                }
            }
        } elseif ($cTotal > 0 && $sTotal <= 0) {
            $addFinding('D-04', 'warning', 'إجمالي الاستشاري غير مسعّر', 'تم تسعير إجمالي المقاول بينما إجمالي الاستشاري لا يزال صفراً.', 6);
        }

        // -----------------------------------------------------------------
        // D-05: مطابقة كميات «حساب الكميات» مع «بيان الأعمال»
        // -----------------------------------------------------------------
        if ($qtyRows !== [] && $boqItems !== []) {
            $boqByCode = [];
            foreach ($boqItems as $b) {
                $code = strtoupper(trim((string)$b['item_code']));
                $boqByCode[$code] = ($boqByCode[$code] ?? 0.0) + (float)$b['quantity'];
            }

            // Source precedence (TrenchCalcEngine::TRENCH_RULE_FAMILIES, RN-027 §1): with trench-rule lines on the order, the
            // sheet's excavation / reinstatement rows (301 / 306) are a comparison only — both numbers are shown here
            $trenchWins = false;
            foreach ($boqItems as $b) {
                if ((string)($b['source'] ?? '') === 'rules' && str_starts_with((string)($b['source_ref'] ?? ''), TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF)) {
                    $trenchWins = true;
                    break;
                }
            }
            $mismatchCodes = [];
            $comparisonList = []; // the sheet's rows left as a comparison (ExcelParserService::syncQtyCalcToBoq), all shown
            foreach ($qtyRows as $q) {
                $code = strtoupper(trim((string)$q['item_code']));
                $calcQty = (float)$q['calc_qty'];
                $boqQty = $boqByCode[$code] ?? 0.0;
                if (abs($calcQty - $boqQty) > 0.01) {
                    if ($trenchWins && TrenchCalcEngine::isTrenchRuleFamily($code) && !str_starts_with((string)($q['notes'] ?? ''), '[UDS]')) {
                        $comparisonList[] = $code . " (الحصر المرفوع: {$calcQty} / بيان الأعمال من صفوف الحفر: {$boqQty})";
                    } else {
                        $mismatchCodes[] = $code . " (محسوب: {$calcQty} / بيان الأعمال: {$boqQty})";
                    }
                }
            }

            if ($comparisonList !== []) {
                $all = array_merge($comparisonList, $mismatchCodes);
                $shown = max(8, count($comparisonList));
                $addFinding(
                    'D-05',
                    'warning',
                    'فروقات بين حساب الكميات وبيان الأعمال',
                    'توجد فروقات كميات في البنود: ' . implode('، ', array_slice($all, 0, $shown)) . (count($all) > $shown ? '… (' . count($all) . ' بند)' : '.')
                        . ' بنود الحفر والسفلتة (301 / 306) اتكتبت من صفوف الحفر (R-04..R-11)، والحصر المرفوع مصدر مقارنة بس (RN-027): راجع الرقمين قبل التأكيد.',
                    10
                );
            } elseif ($mismatchCodes !== []) {
                $addFinding(
                    'D-05',
                    'warning',
                    'فروقات بين حساب الكميات وبيان الأعمال',
                    'توجد فروقات كميات في البنود: ' . implode('، ', array_slice($mismatchCodes, 0, 5)) . (count($mismatchCodes) > 5 ? '...' : '.'),
                    10
                );
            }
        }

        // -----------------------------------------------------------------
        // D-06: قواعد صرفية المواد (SAP)
        // -----------------------------------------------------------------
        if ($materials !== []) {
            $negativeNet = 0;
            foreach ($materials as $m) {
                if ((float)$m['net_qty'] < 0) {
                    $negativeNet++;
                }
            }
            if ($negativeNet > 0) {
                $addFinding(
                    'D-06',
                    'error',
                    'مرتجع SAP أكبر من المصروف',
                    "يوجد {$negativeNet} مادة في صرفية SAP كميتها المرتجعة أكبر من الكمية المصروفة (صافي سالب).",
                    12
                );
            }
            // D-06A («مواد SAP مسجلة بدون بنود أعمال») اتشالت بقرار المالك 2026-12-09: «ازاي مادة مالهاش بند في المقايسة؟
            // كل مادة ليها بند تنفيذ في العقد الموحد» — مادة من غير ربط = فجوة في جدول المفاتيح عندنا (سجل المطوّر:
            // SmartSuggestionEngine::logUnmappedMaterial)، مش ملاحظة على الأمر.
        }

        $woType = trim((string)$order['wo_type']);
        $priceYear = PricingService::detectPriceYear($order);

        // -----------------------------------------------------------------
        // D-08: مطابقة رقم أمر العمل المستخرج بالـ OCR من الكروكي
        // -----------------------------------------------------------------
        if ($ocrResults !== []) {
            $latestOcr = $ocrResults[0];
            $detectedWo = trim((string)($latestOcr['detected_wo_number'] ?? ''));
            if ($detectedWo !== '' && $detectedWo !== (string)$order['wo_number']) {
                $addFinding(
                    'D-08',
                    'error',
                    'تعارض رقم أمر العمل في الكروكي (OCR)',
                    "رقم أمر العمل المستخرج من الكروكي ({$detectedWo}) لا يطابق رقم أمر العمل المسجل ({$order['wo_number']}). يرجى التحقق من المرفق.",
                    15
                );
            }
        } elseif ($hasSketch) {
            $addFinding(
                'D-08',
                'info',
                'الكروكي لم يُقرأ بعد بالـ OCR',
                'تم رفع ملف الكروكي. يمكنك تشغيل «استخراج النص / OCR» من تبويب المستندات لمطابقة رقم أمر العمل تلقائياً.',
                3
            );
        }

        // Index BOQ quantities by code once for D-10 .. D-14 real-world submission audits
        $boqQtyByCode = [];
        foreach ($boqItems as $b) {
            $bc = strtoupper(trim((string)$b['item_code']));
            $boqQtyByCode[$bc] = round(($boqQtyByCode[$bc] ?? 0.0) + (float)$b['quantity'], 3);
        }

        // -----------------------------------------------------------------
        // D-17: the approved package's own priced BOQ («بيان بالأعمال المنفذة», OcrService::packageBoqLines) next to
        // the draft — per code and in total. A reference only: a warning that never blocks, costs no readiness point and
        // writes no line (the package is read as evidence, never as a source of BOQ lines)
        // -----------------------------------------------------------------
        $pkgByCode = [];
        $pkgTotal = 0.0;
        $pkgSeen = [];
        foreach (OcrService::packageBoqLines($ocrResults) as $pl) {
            $pKey = $pl['sn'] . '|' . $pl['code'] . '|' . $pl['qty'] . '|' . $pl['contractor_price']; // the same package read twice counts once
            if (isset($pkgSeen[$pKey])) {
                continue;
            }
            $pkgSeen[$pKey] = true;
            $pkgByCode[$pl['code']] = round(($pkgByCode[$pl['code']] ?? 0.0) + $pl['qty'], 3);
            $pkgTotal = round($pkgTotal + $pl['contractor_total'], 3);
        }
        if ($pkgByCode !== []) {
            $pkgDiffs = [];
            foreach (array_unique(array_merge(array_map('strval', array_keys($pkgByCode)), array_map('strval', array_keys($boqQtyByCode)))) as $pc) {
                $pq = $pkgByCode[$pc] ?? 0.0;
                $dq = $boqQtyByCode[$pc] ?? 0.0;
                if (abs($pq - $dq) > 0.01) {
                    $pkgDiffs[] = "{$pc} (جدول الباكدج المعتمد: {$pq} / المسودة: {$dq})";
                }
            }
            $totalDiff = round($cTotal - $pkgTotal, 2);
            if ($pkgDiffs !== [] || abs($totalDiff) > 0.01) {
                $addFinding(
                    'D-17',
                    'warning',
                    'فروقات بين جدول الباكدج المعتمد والمسودة',
                    ($pkgDiffs !== [] ? 'توجد فروقات كميات في البنود: ' . implode('، ', array_slice($pkgDiffs, 0, 8)) . (count($pkgDiffs) > 8 ? '… (' . count($pkgDiffs) . ' بند)' : '') . '. ' : '')
                        . sprintf('إجمالي المقاول: جدول الباكدج المعتمد %s ر.س / المسودة %s ر.س (الفرق %s%s ر.س%s).', number_format($pkgTotal, 2), number_format($cTotal, 2),
                            $totalDiff >= 0 ? '+' : '-', number_format(abs($totalDiff), 2), $pkgTotal > 0 ? sprintf('، %+.1f%%', $totalDiff / $pkgTotal * 100.0) : '')
                        . ' جدول الباكدج مرجع مقارنة بس، ومنه ما بيتكتبش أي سطر.',
                    0
                );
            }
        }

        // Batch 25 (L-01 closed, قرار المنسّق 2026-12-10): an office file / imported draft / approved package with
        // 306010006 (كشط مقاولي الأمانة — the old hidden «2026» sheet renamed 004 → 006 by itself) next to the engine's
        // 306010004 bills the same milling under the other agency's code. Information only: no blocker, no penalty, no line
        $officeMill6 = isset($pkgByCode[TrenchCalcEngine::MILLING_OTHER_AGENCY_CODE]);
        // review M-1: every line, the excluded ones too — an imported 306010006 is kept out of the totals (comparison only,
        // BoqRepository::MILLING_COMPARISON_ONLY); on a 2021 order its code is 306010005 (code_2021)
        foreach ($allBoqItems as $b) {
            if (BoqRepository::isMillingOtherAgencyCode(null, (string)$b['item_code'], $priceYear)
                && !str_starts_with((string)($b['source_ref'] ?? ''), TrenchCalcEngine::MILLING_OTHER_AGENCY_REF)) {
                $officeMill6 = true; // an imported / office line, not a manual entry with its evidence document
            }
        }
        if ($officeMill6 && ($boqQtyByCode['306010004'] ?? 0.0) > 0) {
            $addFinding('D-17M', 'info', 'كشط 306010006 في ملف المكتب', self::MILLING_OFFICE_006_NOTE, 0);
        }
        // review M-3: a manual 306010006 line naming segments that are no live trench row any more (re-imported /
        // re-extracted under new ids) no longer covers them — 306010004 / 306010005 come back next to it. A warning (not a
        // blocker); the person picks the segments again, nothing is remapped by guess
        $staleMill = TrenchCalcEngine::millingByOtherStaleRowIds($allBoqItems, $allTrenchRows);
        if ($staleMill !== []) {
            $addFinding('D-17M', 'warning', 'سطر 306010006 على مقاطع مؤرشفة',
                self::MILLING_STALE_SEGMENTS_NOTE . ' (المقاطع: ' . implode('، ', $staleMill) . ') — لحد ما تتحدد، المقاطع الحالية بيتحسبلها 306010004 / 306010005 جنب 306010006.', 0);
        }

        // RN-044 / RN-045 (D-13): copies of the SAME file (same SHA-256) are one document — the extra copies are hidden on
        // display (DocumentRepository::withoutIdenticalCopies) and count in no check (their OCR result included)
        $docCopies = (new DocumentRepository($this->pdo, dirname(__DIR__)))->withoutIdenticalCopies($docs);
        $hiddenDocIds = [];
        foreach ($docCopies['hidden'] as $hc) {
            foreach ($hc['hidden_ids'] as $hid) {
                $hiddenDocIds[(int)$hid] = true;
            }
        }

        // Aggregate Balady permit & contract metadata across all OCR results
        $permitUnique = 0;
        $permitTotalM = 0.0;
        $permitMaxMill = null;
        $permitDups = [];
        $detectedContracts = [];
        foreach ($ocrResults as $o) {
            if (isset($hiddenDocIds[(int)($o['document_id'] ?? 0)])) {
                continue;
            }
            $oItems = json_decode((string)($o['extracted_items_json'] ?? '[]'), true);
            if (!is_array($oItems)) {
                continue;
            }
            foreach ($oItems as $oi) {
                $ctx = (string)($oi['context'] ?? '');
                if (preg_match('/^PERMITS:\s*unique=(\d+),\s*total_m=([\d.]+),\s*max_mill=([^,]+),\s*dups=(.*)$/', $ctx, $pm)) {
                    $permitUnique += (int)$pm[1];
                    $permitTotalM = round($permitTotalM + (float)$pm[2], 2);
                    if ($pm[3] !== 'none' && is_numeric($pm[3])) {
                        $mv = (float)$pm[3];
                        $permitMaxMill = $permitMaxMill === null ? $mv : max($permitMaxMill, $mv);
                    }
                    // duplicates re-read from the stored OCR text with the current parser (a page read by two OCR
                    // engines — «OCR:winrt-ar+tesseract» — holds the same printed permit twice: one permit, not two)
                    $oText = (string)($o['extracted_text'] ?? '');
                    $oDups = trim($oText) !== '' ? OcrService::parseBaladyPermits($oText)['duplicates'] : explode('|', trim($pm[4]));
                    foreach ($oDups as $dp) {
                        if (trim((string)$dp) !== '') {
                            $permitDups[] = trim((string)$dp);
                        }
                    }
                } elseif (preg_match('/^CONTRACT:\s*(4400\d{6})$/', $ctx, $cm)) {
                    $detectedContracts[$cm[1]] = true;
                }
            }
        }

        // Contract mismatch check against attached Balady permits / documents
        // batch 22 (owner 2026-12-10, L-10): D-08B compares the order with the contract number the Balady permit parser
        // (OcrService::parseBaladyPermits) reads from the attachments — silenced (PERMIT_CHECKS_SILENCED), code kept for
        // Phase 3. It never decides the contract or the price year: those come from work_orders.contract_no (the OLAP / order
        // header) through CatalogRepository::CONTRACT_PRICE_YEARS.
        $boundContract = trim((string)($order['contract_no'] ?? ''));
        if (!self::PERMIT_CHECKS_SILENCED && $boundContract !== '' && $detectedContracts !== [] && !isset($detectedContracts[$boundContract])) {
            $foundList = implode('، ', array_keys($detectedContracts));
            if ((string)($order['header_source'] ?? '') === 'olap') {
                // RN-045 (D-08B): the order header comes from أولاب (migration 010) — the contract that governs pricing is
                // the OLAP one (A); a permit issued on an earlier contract is information, not a review warning
                $addFinding(
                    'D-08B',
                    'info',
                    'التصريح صادر على عقد سابق',
                    "التصريح صادر على عقد سابق ({$foundList})، والعقد الحاكم للتسعير من أولاب ({$boundContract})",
                    0
                );
            } else {
                $addFinding(
                    'D-08B',
                    'warning',
                    'تعارض رقم العقد المسجل مع التصاريح المرفقة',
                    "رقم العقد المسجل بأمر العمل ({$boundContract}) يختلف عن رقم العقد الوارد في التصاريح/المرفقات ({$foundList}). تحقق من سنة التسعير (2021 مقابل 2026) قبل التسليم.",
                    10
                );
            }
        }

        // -----------------------------------------------------------------
        // D-10 / V-10: تدقيق عدد اختبارات الجهد المتوسط (VLF / PD) مقابل المسارات والنهايات (قرار المرحلة 0 رقم 1)
        // -----------------------------------------------------------------
        $mvTermsQty = ($boqQtyByCode['305020401'] ?? 0.0)
            + ($boqQtyByCode['305020402'] ?? 0.0)
            + ($boqQtyByCode['305020405'] ?? 0.0);
        $vlfQty = ($boqQtyByCode['311000016'] ?? 0.0) + ($boqQtyByCode['310000020'] ?? 0.0);
        $pdQty  = ($boqQtyByCode['311000018'] ?? 0.0) + ($boqQtyByCode['310000023'] ?? 0.0);
        $maxMvTests = max($vlfQty, $pdQty);
        $drawingMvTests = (int)($drawingCounts['mv_tests_count'] ?? 0);

        if (($mvTermsQty > 0 || $drawingMvTests > 0) && $maxMvTests > 0) {
            // M2 (docs/supplementary_rules_derivation_2026-12-09.md §5): the cap is the tested paths from the drawing
            // (K-07) only. floor(terminations / 2) fitted 0 of 4 approved / signed orders (252065378: 32 approved vs 26),
            // so without a drawing count the billed tests are not flagged — an info line says they were not checked.
            $termsCap = (int)floor($mvTermsQty / 2);
            if ($drawingMvTests > 0 && $maxMvTests > $drawingMvTests) {
                $excess = (int)round($maxMvTests - $drawingMvTests);
                $addFinding(
                    'D-10',
                    'warning',
                    'عدد اختبارات كوابل الجهد المتوسط يتجاوز عدد المسارات الفيزيائية',
                    "تمت فوترة {$maxMvTests} اختبار VLF/PD بينما عدد المسارات المختبرة من الكروكي (K-07) هو {$drawingMvTests} مسار (زيادة +{$excess} اختبار). يلزم إرفاق كامل شهادات VLF وتقارير PD وتوثيق أي اختبارات مرحلية.",
                    8
                );
            } elseif ($drawingMvTests <= 0 && $termsCap > 0 && $maxMvTests > $termsCap) {
                $addFinding(
                    'D-10',
                    'info',
                    'ما اتفحصش: عدد مسارات الجهد المتوسط مش مدخل من الكروكي',
                    "اتفوتر {$maxMvTests} اختبار VLF/PD، وعدد المسارات المختبرة مش مدخل (K-07). نص النهايات ({$termsCap} من {$mvTermsQty}) مش مرجع للعدد (M2: 0/4 على المقايسات المعتمدة)، فالعدد ما اتعلّمش كزيادة. طابقه مع محاضر الاختبار (Q-02 / Q-04).",
                    0
                );
            }
            if ($vlfQty > 0 && $pdQty > 0 && abs($vlfQty - $pdQty) > 0.01) {
                $addFinding(
                    'D-10B',
                    'warning',
                    'تفاوت عدد اختبارات VLF مقابل التفريغ الجزئي PD',
                    "عدد اختبارات الموجة VLF ({$vlfQty}) لا يطابق عدد اختبارات التفريغ الجزئي PD ({$pdQty}). راجع تقارير اختبارات كوابل H.T.",
                    5
                );
            }
        }

        // -----------------------------------------------------------------
        // D-11: بوابة إثبات كشط الشوارع المصانة وتطابق أطوال تصاريح بلدي
        // -----------------------------------------------------------------
        $maxProtWidth = 0.0;
        $asphaltTrenchM = 0.0;
        foreach ($trenchRows as $tr) {
            $layer = (string)($tr['street_layer'] ?? '');
            $pw = (float)($tr['protected_width'] ?? 0);
            $ln = (float)($tr['length_m'] ?? 0);
            if ($layer === 'إسفلتي مصان' && $pw > $maxProtWidth) {
                $maxProtWidth = $pw;
            }
            if (in_array($layer, ['إسفلتي مصان', 'إسفلتي رئيسي / فرعي'], true)) {
                $asphaltTrenchM = round($asphaltTrenchM + $ln, 2);
            }
        }
        $millQty = ($boqQtyByCode['306010004'] ?? 0.0) + ($boqQtyByCode['306010005'] ?? 0.0);

        $hasMillingApprovalDoc = false;
        foreach ($docs as $d) {
            $dn = mb_strtolower((string)($d['original_name'] ?? ''), 'UTF-8');
            if (str_contains($dn, 'كشط') || str_contains($dn, 'milling') || str_contains($dn, 'أمانة') || str_contains($dn, 'بلدية')) {
                $hasMillingApprovalDoc = true;
                break;
            }
        }

        if ($maxProtWidth > 1.0 && $millQty > 0) {
            // batch 20: the milling width vs the Balady permits is silenced (PERMIT_CHECKS_SILENCED) — code kept for Phase 3
            if (!self::PERMIT_CHECKS_SILENCED && $permitMaxMill !== null && $permitMaxMill < $maxProtWidth) {
                $addFinding(
                    'D-11',
                    'warning',
                    'تعارض عرض كشط الشوارع المصانة مع تصاريح بلدي (بند التدقيق 22 و23)',
                    sprintf(
                        'تمت فوترة كشط شوارع مصانة بعرض حتى %.1fم (إجمالي %.2f م²)، بينما تصاريح الحفر المرفقة تنص على كشط %.1fم فقط. يلزم إرفاق «نموذج وإثبات طلب الجهة الخدمية للكشط والزفلتة» قبل التسليم لإجراء 155.',
                        $maxProtWidth,
                        $millQty,
                        $permitMaxMill
                    ),
                    10
                );
            } elseif (!$hasMillingApprovalDoc) {
                $addFinding(
                    'D-11',
                    'warning',
                    'كشط شوارع مصانة بدون مرفق طلب الجهة الخدمية (بندا 22 و23)',
                    sprintf(
                        'يوجد كشط شوارع مصانة بعرض حتى %.1fم (%.2f م²) ولم يُرصد مرفق «نموذج وإثبات طلب الجهة الخدمية للكشط والزفلتة» ضمن المستندات.',
                        $maxProtWidth,
                        $millQty
                    ),
                    8
                );
            }
        }

        // batch 20: the asphalt length vs the Balady permits (D-11B) is silenced (PERMIT_CHECKS_SILENCED) — code kept for Phase 3
        if (!self::PERMIT_CHECKS_SILENCED && $permitTotalM > 0 && $asphaltTrenchM > ($permitTotalM + 10.0)) {
            $shortfall = round($asphaltTrenchM - $permitTotalM, 2);
            $addFinding(
                'D-11B',
                'warning',
                'طول الحفر الإسفلتي يتجاوز مجموع أطوال تصاريح بلدي',
                sprintf(
                    'إجمالي الحفر الإسفلتي (%.2f م) يتجاوز مجموع أطوال التصاريح الفريدة المرفقة (%.2f م) بفارق %.2f م غير مغطى بتصريح حفر.',
                    $asphaltTrenchM,
                    $permitTotalM,
                    $shortfall
                ),
                6
            );
        }

        // -----------------------------------------------------------------
        // D-12A / D-12B (المنفذ مقابل المصروف/المخطط، ونسبة 0.5–1.5): اتشالت بقرار المالك 2026-12-09 («يكفي، في مقارنة
        // أعمدة المواد في نموذج موازنة المواد بـ + أو -»؛ «المستخدم في الموقع طبيعي يكون اكتر او اقل من المخطط»). فرق
        // أعمدة المواد مش ملاحظة — بيظهر بس كإشارة + / − في عمود الفارق (VAR) في تبويب المواد والطباعة والـ Excel.
        // -----------------------------------------------------------------
        // -----------------------------------------------------------------
        // D-13: كشف المرفقات المكررة وتصاريح الحفر المكررة داخل الحزمة
        // -----------------------------------------------------------------
        // RN-044 / RN-045: identical copies (same SHA-256) are already hidden ($docCopies) — no warning for them. Two files
        // with the same name but different content stay a warning; the size signature is only a fallback for a file
        // whose content could not be read (no hash to compare)
        // batch 22 (owner 2026-12-10, L-10): the duplicate Balady permits (D-13's permit part) are silenced
        // (PERMIT_CHECKS_SILENCED) — the parser's result is kept, never compared nor flagged; duplicate files stay a warning
        if (self::PERMIT_CHECKS_SILENCED) {
            $permitDups = [];
        }
        $dupFiles = [];
        $seenNames = [];
        $seenSig = [];
        foreach ($docCopies['documents'] as $d) {
            $nameLow = mb_strtolower(trim((string)($d['original_name'] ?? '')), 'UTF-8');
            $sz = (int)($d['file_size'] ?? 0);
            $dt = (string)($d['doc_type'] ?? '');
            if ($nameLow !== '' && isset($seenNames[$nameLow])) {
                $dupFiles[] = (string)$d['original_name'] . ' (نفس الاسم بمحتوى مختلف)';
            } else {
                $seenNames[$nameLow] = true;
            }
            if ($sz > 1024 && ($d['content_sha256'] ?? null) === null) {
                $sig = $dt . ':' . $sz;
                if (isset($seenSig[$sig]) && !in_array((string)$d['original_name'], $dupFiles, true)) {
                    $dupFiles[] = (string)$d['original_name'] . ' (مطابق بالحجم لـ ' . $seenSig[$sig] . ')';
                } else {
                    $seenSig[$sig] = (string)$d['original_name'];
                }
            }
        }
        if ($dupFiles !== [] || $permitDups !== []) {
            $parts = [];
            if ($dupFiles !== []) {
                $parts[] = 'ملفات مكررة: ' . implode('، ', array_unique($dupFiles));
            }
            if ($permitDups !== []) {
                $parts[] = 'تصاريح بلدي مكررة داخل الحزمة: ' . implode('، ', array_unique($permitDups));
            }
            $addFinding(
                'D-13',
                'warning',
                self::PERMIT_CHECKS_SILENCED ? 'تم رصد مرفقات مكررة داخل الحزمة' : 'تم رصد مرفقات أو تصاريح مكررة داخل الحزمة',
                implode(' · ', $parts) . '. يُنصح بحذف النسخ المكررة قبل رفع المعاملة للشركة.',
                5
            );
        }

        // -----------------------------------------------------------------
        // D-14: تنبيه مهلة التنفيذ وغرامة التأخير (> 60 يوماً دون اعتماد/155)
        // -----------------------------------------------------------------
        $delivDate = trim((string)($order['delivery_date'] ?? ''));
        if ($delivDate !== '' && (string)($order['status'] ?? '') !== 'approved') {
            $ts = strtotime($delivDate);
            if ($ts !== false) {
                $daysElapsed = (int)floor((self::now() - $ts) / 86400);
                if ($daysElapsed > 60) {
                    $addFinding(
                        'D-14',
                        'warning',
                        'تنبيه مهلة التنفيذ (تجاوز 60 يوماً — احتمالية غرامة تأخير)',
                        "مرّ {$daysElapsed} يوماً منذ تاريخ التسليم/الإسناد المسجل ({$delivDate}) دون اعتماد نهائي ونموذج 155. راجع أسباب التوقف وتوثيق التمديد تجنباً لغرامة التأخير (الدليل الإرشادي §17).",
                        4
                    );
                }
            }
        }

        // -----------------------------------------------------------------
        // D-16: مقارنة المنفذ مقابل مقايسة UDS التقديرية (بنود منسية + تجاوز 30% إجراء 3-2-2)
        // -----------------------------------------------------------------
        $udsMissing = [];
        $udsTotalEst = 0.0;
        $hasUdsBaseline = false;
        foreach ($qtyRows as $qr) {
            $qNote = (string)($qr['notes'] ?? '');
            if (!str_starts_with($qNote, '[UDS]')) {
                continue;
            }
            $hasUdsBaseline = true;
            $qCode = strtoupper(trim((string)$qr['item_code']));
            if (preg_match('/إجمالي=([\d.]+)/u', $qNote, $tm)) {
                $udsTotalEst = round($udsTotalEst + (float)$tm[1], 2);
            }
            if (!isset($boqQtyByCode[$qCode]) || $boqQtyByCode[$qCode] <= 0) {
                $udsMissing[] = $qCode . ' (' . Helpers::strSub((string)$qr['description'], 0, 36) . ' · ' . (float)$qr['calc_qty'] . ' ' . (string)$qr['unit'] . ')';
            }
        }
        if ($hasUdsBaseline) {
            if ($udsMissing !== []) {
                $addFinding(
                    'D-16',
                    'warning',
                    'بنود موجودة في مقايسة UDS التقديرية وغير مدرجة في بيان الأعمال',
                    'تحقق مما إذا كانت هذه البنود التقديرية قد نُفذت فعلياً (حتى لا تضيع قيمتها): ' . implode('، ', array_slice($udsMissing, 0, 4)) . '.',
                    5
                );
            }
            if ($udsTotalEst > 0 && $cTotal > 0) {
                $varPct = (($cTotal - $udsTotalEst) / $udsTotalEst) * 100.0;
                if (abs($varPct) > 30.0) {
                    $authInfo = SmartSuggestionEngine::approvalAuthority($udsTotalEst, $varPct);
                    $addFinding(
                        'D-16B',
                        'warning',
                        sprintf('تعديل المقايسة يتجاوز 30%% عن UDS (%+.1f%%) — يلزم تقرير فني', $varPct),
                        sprintf(
                            'قيمة المنفذ (%.2f ر.س) تختلف بنسبة %+.1f%% عن تقديري UDS (%.2f ر.س). وفق إجراء (3-2-2): يلزم إعداد «تقرير فني» وصلاحية الاعتماد: %s.',
                            $cTotal,
                            $varPct,
                            $udsTotalEst,
                            $authInfo['level']
                        ),
                        6
                    );
                }
            }
        }

        // -----------------------------------------------------------------
        // V-20 .. V-34: Unified Spec §3.1 Validation Rules
        // -----------------------------------------------------------------
        $this->evaluateV20ToV34(
            $order,
            $boqItems,
            $boqQtyByCode,
            $materials,
            $qtyRows,
            $trenchRows,
            $docs,
            $drawingCounts,
            $decidedRules,
            $k06Tolerance,
            $woType,
            $priceYear,
            $hasSketch,
            $asphaltTrenchM,
            $permitUnique,
            $addFinding,
            $allTrenchRows,
            // batch 36: the employee's choices on the «راجع» surfaces (TrenchCalcEngine::surfaceChoices) resolve them
            ($scanTables = OcrService::scannedTableReview($ocrResults, $this->surfaceChoicesOf($workOrderId)))['tables']
        );

        // V-62 (batch 31 D + review M4, owner's guide v2 p1 «جدول الحفرية والتمديد المطبوع أسفل المخطط هو الأساس» + p3
        // lines 93–95 tolerance as the coordinator's design note 2026-12-11 reads it): the table printed under a SCANNED
        // sketch is the base of the trench rows; its marks differ from it above 2 % (page by page), or it cannot be the base
        // (a panel without its table, an all-blank table) ⇒ «راجع» blocks (a recorded V-62 decision releases it). V-63: cells
        // the reader was not sure of stay empty ⇒ a warning to enter them (its own code: a decision on one never clears the
        // other). Not V-55: that is SketchChecks' labels-vs-table warning above 0.5 m (migration 046), unchanged.
        // HORUS (DrawingSummaryCheck) compares only — the guide v2 governs.
        if ($scanTables['review'] !== [] && !isset($decidedRules[self::SCANNED_TABLE_RULE])) {
            $addFinding(self::SCANNED_TABLE_RULE, 'error', 'جدول الحفر تحت الكروكي وعلامات الرسم مختلفين أكتر من 2%: راجع',
                implode(' · ', $scanTables['review']) . '. الجدول هو الأساس (دليل المالك v2)، والفرق ده أكبر من السماح: راجع الأطوال على الكروكي وسجّل قرار قبل الاعتماد.', 8);
        }
        if ($scanTables['warnings'] !== [] && !isset($decidedRules[self::SCANNED_TABLE_CELLS_RULE])) {
            $addFinding(self::SCANNED_TABLE_CELLS_RULE, 'warning', 'خانات في جدول الحفر / التمديد تحت الكروكي ما اتقراتش: أدخلها',
                implode(' · ', array_slice($scanTables['warnings'], 0, 6)) . (count($scanTables['warnings']) > 6 ? '…' : '') . '.', 1);
        }

        // V-64 (batch 34 G5, design docs/design_G5_G6_cable_count_2026-12-11_ultra-side.md §2 + coordinator 7-أ-1): a trench row
        // of a new sketch reading that the extension table could not give a count asks «كام كابل …؟» (one line per row); once
        // answered (or given by the table's rule), Σ(length × count) + the pull = «داخل الحفر» of the table ±0.5 m, else a
        // WARNING with the difference in metres — never a blocker, the answers stay, no BOQ item for the pull.
        $v64 = self::cableCountCheck($scanTables['tables'], $allTrenchRows); // every row: the pull rows are out of the calculation
        if (($v64['questions'] !== [] || $v64['mismatch'] !== null) && !isset($decidedRules[self::CABLE_COUNT_RULE])) {
            $addFinding(self::CABLE_COUNT_RULE, 'warning', $v64['questions'] !== [] ? 'سؤال لكل صف حفر: كام كابل في المقطع ده؟' : 'عدد الكابلات × أطوال الحفر مش مطابق لجدول التمديد',
                $v64['questions'] !== [] ? implode(' · ', array_slice($v64['questions'], 0, 8)) . (count($v64['questions']) > 8 ? '…' : '')
                    . '. ' . OcrService::CABLE_QUESTION_HINT . '، واكتب العدد في جدول الحفر.' : (string)$v64['mismatch'], 1);
        } elseif ($v64['pull_open'] !== null && !isset($decidedRules[self::CABLE_COUNT_RULE])) {
            // batch 34: the pull's count not given yet — one plain information line, no difference, no warning
            $addFinding(self::CABLE_COUNT_RULE, 'info', 'عدد كابلات السحب لسه مش متحدد', $v64['pull_open'] . '. اكتب العدد في صف السحب في جدول الحفر.', 0);
        }

        // V-60 (batch 27, owner's guide v2 p1 §1 CP «أمتار تمديد من غير حفر جديد؛ يطلع تنبيه مراجعة لما يوصل ≥ 100 m»): the
        // CP labels of the order's drawings (newest reading of each active document; the largest one — two versions of a
        // drawing are not added) at or above CP_REVIEW_M ⇒ a review warning, never a blocker, no money
        $v60 = self::cpPulledTotal($ocrResults);
        if ($v60['total'] >= self::CP_REVIEW_M) {
            $addFinding(
                'V-60',
                'warning',
                'سحب CP ≥ 100 م: راجع (سحب بماسورة قائمة ولا ثقب أفقي؟)',
                'مجموع علامات CP (سحب كابل في ماسورة قائمة، من غير حفر) على المخطط = ' . Helpers::formatMeters($v60['total']) . ' م (' . $v60['source']
                    . ') ≥ ' . Helpers::formatMeters(self::CP_REVIEW_M) . ' م — دليل المالك v2 ص1 §1: تنبيه مراجعة. CP مش حفر وما بيتحسبش حفر.',
                2
            );
        }

        // V-61 (batch 27, owner's guide v2 p3 §4 «مربعات اللحام (حد أقصى 3)»): more than 3 joint boxes on the order ⇒ a
        // warning, never a blocker, no money (TrenchCalcEngine::listTrenchBoxes, table wo_trench_boxes of migration 074)
        $v61Boxes = (new TrenchCalcEngine($this->pdo, new CatalogRepository($this->pdo), new BoqRepository($this->pdo)))->listTrenchBoxes($workOrderId);
        if (count($v61Boxes) > self::JOINT_BOXES_MAX) {
            $addFinding(
                'V-61',
                'warning',
                'مربعات لحام أكتر من 3 على الأمر',
                'الأمر عليه ' . count($v61Boxes) . ' مربع لحام (' . implode('، ', array_map(static fn(array $b): string => '#' . (int)$b['id'] . ' ' . (string)$b['box_type'], $v61Boxes))
                    . ') — دليل المالك v2 ص3 §4: الحد الأقصى ' . self::JOINT_BOXES_MAX . '. راجع: مربع مكرر ولا وصلات فعلاً؟',
                2
            );
        }

        // V-44 (review of 6530b48, MEDIUM 2 — warning, never blocks): trench rows imported from a segment-review file that
        // was not ready for the engineering review (source_ref «…#not-ready»), and tier-B segments left out of the
        // calculation (calc_excluded = 1) — count and length each, so the user sees what the quantities rest on / leave out
        $v44 = self::importedTrenchReviewIssues($allTrenchRows);
        if ($v44 !== [] && !isset($decidedRules['V-44'])) {
            $addFinding(
                'V-44',
                'warning',
                'صفوف حفر من ملف مراجعة مش معتمد للمراجعة الهندسية أو مقاطع B برّه الحساب',
                implode(' · ', $v44) . '. راجع المقاطع في تبويب «الكميات» (دخّل مقطع B بضغطة لو هو صح).',
                2
            );
        }

        // V-45 (RN-041 §3 — blocks): on a 2021 order an item whose catalog row has no 2021 price (price_2021 IS NULL) is
        // not in the 2021 list — never a 2026 price on a 2021 order; the user picks the matching 2021 item by hand
        $v45 = $priceYear === 2021 ? $this->missing2021PriceItems($boqItems) : [];
        if ($v45 !== []) {
            $addFinding(
                'V-45',
                'error',
                'البند مش في قائمة 2021 — اختار بند 2021 المقابل يدوياً',
                'بنود على أمر عقد 2021 من غير سعر 2021 في الكتالوج: ' . implode('، ', array_slice($v45, 0, 8)) . (count($v45) > 8 ? '…' : '') . '. البند مش في قائمة 2021 — اختار بند 2021 المقابل يدوياً (ممنوع سعر 2026 على أمر 2021).',
                15
            );
        }

        // V-46 (RN-059 §1 — warning, never blocks): trench rows written by code older than git (created before
        // TrenchCalcEngine::PRE_GIT_TRENCH_ROWS_BEFORE) — the order is not recalculated (scripts/recalc_all.php keeps its
        // numbers) until its rows are re-extracted from the drawing (the newest version of the drawing)
        // (orders carved out by RN-059 §1 — TrenchCalcEngine::PRE_GIT_CUTOFF_CARVE_OUT — are recalculated: no V-46)
        $v46 = TrenchCalcEngine::isPreGitCarveOut((string)($order['wo_number'] ?? '')) ? null : self::preGitTrenchIssue($allTrenchRows);
        if ($v46 !== null && !isset($decidedRules['V-46'])) {
            $addFinding('V-46', 'warning', 'يحتاج إعادة استخراج من المخطط', $v46, 2);
        }

        // V-47 (M3 «اليدوي يحكم», RN-050 — warning): a generated BOQ row the user changed by hand is kept as it is by the
        // recalculation; the engine's value differs → shown here (the user decides)
        // R-04 (owner decision 1, plan B2): the same for a generated row a person reviewed / approved
        // (TrenchCalcEngine::isHumanDecidedBoqRow) — «متراجع»; ق-و: a kept row a contract-year change re-coded / re-priced
        // (the year governs code and price, the person the quantity) is listed too
        $v47 = self::manualOverrideIssues($this->manualOverrides($workOrderId));
        if ($v47 !== [] && !isset($decidedRules['V-47'])) {
            $addFinding('V-47', 'warning', 'بند معدّل يدوياً والمحرك بيحسبه بقيمة تانية (اليدوي يحكم)',
                implode(' · ', array_slice($v47, 0, 6)) . (count($v47) > 6 ? '…' : '') . '. اتساب زي ما المستخدم عدّله أو راجعه؛ راجعه في «بيان الأعمال».', 2);
        }

        // V-58 (team prices task 1, migration 061 — warning, tier B, never blocks): on a 2026 order a line whose item is a
        // 2021 work item SEC cancelled from the 2026 contract («المقارنة» column A; UDSMtrlMnl2026D.xlsx «بنود عمل ملغية من
        // العقد»). Such a line has no 2026 price (CatalogRepository::isCancelledIn2026); an existing priced line is named here
        $v58 = $priceYear === 2026 ? (new CatalogRepository($this->pdo))->cancelledIn2026Items($boqItems) : [];
        if ($v58 !== [] && !isset($decidedRules['V-58'])) {
            $addFinding(
                'V-58',
                'warning',
                'بند من عقد 2021 ملغي في عقد 2026',
                'بنود على أمر عقد 2026 ملغية من العقد (قائمة SEC «بنود عمل ملغية من العقد»): ' . implode('، ', array_slice($v58, 0, 8)) . (count($v58) > 8 ? '…' : '') . '. البند ملهوش سعر في 2026 — شيله أو اختار بند 2026 المقابل، أو وثّق قرار المالك.',
                3
            );
        }

        // V-59 (team prices task 2 — review warning «خطر خصم», never blocks, never changes a figure): two items the official
        // 2021 annex says are not used together, per edition (CatalogRepository::ANNEX_EXCLUSION_PAIRS, ADR-223). A pair whose
        // status is «review» (L-21: the quantity model and approved statements combine it) is only named as a check (info)
        $v59 = CatalogRepository::annexExclusionConflicts(array_map(static fn(array $b): string => (string)($b['item_code'] ?? ''), $boqItems), $priceYear);
        if ($v59 !== [] && !isset($decidedRules['V-59'])) {
            $fmt = static fn(array $c): string => $c['item'] . ' مع ' . implode(' / ', $c['with']) . ' (الملحق صف ' . $c['annex_row'] . ')';
            $applies = array_map($fmt, array_values(array_filter($v59, static fn(array $c): bool => $c['status'] === 'applies')));
            $owner = array_map($fmt, array_values(array_filter($v59, static fn(array $c): bool => $c['status'] !== 'applies')));
            $addFinding(
                'V-59',
                $applies !== [] ? 'warning' : 'info',
                'بنود الملحق التفصيلي بيقول ما تتستخدمش مع بعض',
                ($applies !== [] ? 'خطر خصم — راجع: ' . implode('، ', $applies) . '. ' : '')
                    . ($owner !== [] ? 'الجمع مسموح (نموذج حساب الكميات O53 وبيانات معتمدة)؛ اتأكد إن مساحة البلاط دي مش داخلة كمان في أساس نسبة 301010308: ' . implode('، ', $owner) . '.' : ''),
                $applies !== [] ? 3 : 0
            );
        }

        // D-12D (B2 item 7 rule B, owner 2026-12-08): an item whose alternative of the same kit is on the order is not
        // suggested (SmartSuggestionEngine::REPLACEMENT_SETS) — the quantity difference is shown here
        $d12d = SmartSuggestionEngine::materialLinkAlerts(new MaterialLinkRepository($this->pdo), $materials, $boqItems, $priceYear, $woType);
        if ($d12d !== [] && !isset($decidedRules['D-12D'])) {
            $addFinding('D-12D', 'warning', 'بند بديل لنفس الطقم على الأمر بكمية تانية',
                implode(' · ', array_slice($d12d, 0, 6)) . (count($d12d) > 6 ? '…' : '') . '. راجع بيان الأعمال.', 2);
        }

        // V-48 / V-49 (task «−65%», ADR-154 / ADR-020 of the owner's reference engine — warnings): the as-built of the
        // 304* cable laying / 305* kit items is the «الكمية المنفذة» of the package material list (PackageMaterialList, read
        // from the stored OCR text). V-48: no readable list on the order (the engine bills them from the SAP net / UDS
        // planned for now), or the list does not carry a billed material / carries it twice; V-49: an unplanned cable
        // (planned 0) whose laying item is not billed (its kits are).
        $asbList = PackageMaterialList::fromOcrResults($ocrResults);
        $asb = SmartSuggestionEngine::asbuiltIssues($materials, $asbList, $woType, new MaterialLinkRepository($this->pdo), $priceYear);
        // batch 31 (A2): a row of the list whose «المنفذ» was not read — that material only, entered by the employee (never
        // guessed); the other rows of the page are taken. Same rule V-48 (the as-built source of the item is not there), one
        // finding: its message names the unread materials after the missing ones
        $asbUnread = $asb['unread'] ?? [];
        $unreadText = $asbUnread === [] ? '' : 'خانة «المنفذ» ما اتقراتش في قائمة مواد الحزمة، فبند المادة ما اتحسبش لحد ما تدخل المنفذ (غير مقروء: أدخله): '
            . implode(' · ', array_slice($asbUnread, 0, 6)) . (count($asbUnread) > 6 ? '…' : '') . '.';
        // review L4 (batch 31): the source (ADR-154) and the documents' ids go to «تفاصيل فنية» — a trailing bracket
        // Helpers::plain strips for the employee (the finding's technical details keep the original message)
        $asbDocs = array_values(array_unique(array_filter(array_map(static fn(array $u): int => (int)($u['doc'] ?? 0), $asbList['unread'] ?? []))));
        $asbTech = ' [ADR-154' . ($asbDocs !== [] ? ' · مستند #' . implode('، #', $asbDocs) : '') . ']';
        if ($asb['missing'] !== [] && !isset($decidedRules['V-48'])) {
            $addFinding('V-48', 'warning', $asb['found'] ? 'مادة بتتحاسب في بند كابل / طقم ومنفذها مش في قائمة مواد الحزمة' : 'مصدر المنفذ (قائمة مواد الحزمة) مش موجود',
                ($asb['found'] ? 'المنفذ من «قائمة المواد» في الحزمة بس، والمادة دي مش فيها، فبندها ما اتحسبش: '
                    : 'مفيش «قائمة المواد» (عمود الكمية المنفذة) في مستندات الأمر، فبنود تمديد الكابل والأطقم محسوبة مؤقتاً من صافي المواد (المصروف / المخطط) مش من المنفذ: ')
                . implode(' · ', array_slice($asb['missing'], 0, 6)) . (count($asb['missing']) > 6 ? '…' : '')
                . '. ارفع صفحة «قائمة المواد» من الحزمة المعتمدة أو راجع الكميات على المنفذ.' . ($unreadText !== '' ? ' ' . $unreadText : '') . ($asb['found'] ? $asbTech : ''), 2);
        } elseif ($asbUnread !== [] && !isset($decidedRules['V-48'])) {
            $addFinding('V-48', 'warning', 'منفذ مادة في قائمة مواد الحزمة غير مقروء: أدخله', 'المنفذ من «قائمة المواد» في الحزمة بس. ' . $unreadText . $asbTech, 2);
        }
        if ($asb['unplanned'] !== [] && !isset($decidedRules['V-49'])) {
            $addFinding('V-49', 'warning', 'كابل غير مخطط: بند تمديده ما بيتحسبش (ADR-020)',
                implode(' · ', array_slice($asb['unplanned'], 0, 6)) . (count($asb['unplanned']) > 6 ? '…' : '')
                . '. الكابل اللي كميته المخططة 0 ما بيتحاسبش في 304، والوصلات والنهايات بتتحاسب.', 1);
        }

        // V-42 (RN-039 F-10, owner B-007 — blocks): issued equipment without its execution items, or issued cable without
        // its laying item. One finding per missing item; a recorded decision «V-42:<item>:<qty>» closes that item at that
        // missing quantity only — a bigger (or different) shortfall opens again. wo_decisions.rule_code is VARCHAR(20).
        // With the package material list the as-built counts (SmartSuggestionEngine::withAsbuilt: an RMU planned but not
        // executed asks for nothing); a cable the engine does not bill (V-48 / V-49) is not asked for here either.
        foreach (self::missingExecutionItems($this->v42Materials(SmartSuggestionEngine::withAsbuilt($materials, $asbList)), $boqItems, $this->v42Catalog(), $priceYear, $woType, $asb['notBilled']) as $v42) {
            $v42Code = 'V-42:' . $v42['key'] . ':' . min(99999, (int)ceil($v42['qty'] - 0.0005));
            if (!isset($decidedRules[$v42Code])) {
                // B-007 (owner 2026-12-08): a block until the item is added or a decision is recorded per item; batch 29: the
                // employee message says in plain Arabic what to check
                $addFinding($v42Code, 'error', 'مادة مصروفة من غير بند تنفيذها', $v42['message']
                    . ' راجع: البند اتنفذ ونسيته في البيان؟ ولا المادة رجعت المستودع أو اتركّبت على أمر تاني؟', 5);
            }
        }

        // the lab certificate read from the page images: «راجع» is said, and a lab line that differs from a proven count is
        // named — the system changes no line because of it
        foreach (self::labCertificateFindings($ocrResults, $boqItems) as $lf) {
            $addFinding($lf['rule_code'], 'warning', $lf['title'], $lf['message'], 0);
        }

        $score = max(0, min(100, $score));

        // Persist warnings and score (inside the caller's transaction when one is open, e.g. migration 011)
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $del = $this->pdo->prepare('DELETE FROM wo_warnings WHERE work_order_id = :id');
            $del->execute([':id' => $workOrderId]);

            if ($findings !== []) {
                $ins = $this->pdo->prepare("
                    INSERT INTO wo_warnings (work_order_id, rule_code, severity, title, message)
                    VALUES (:wo_id, :code, :severity, :title, :message)
                ");
                foreach ($findings as $f) {
                    $ins->execute([
                        ':wo_id'    => $workOrderId,
                        ':code'     => $f['rule_code'],
                        ':severity' => $f['severity'],
                        ':title'    => $f['title'],
                        ':message'  => $f['message'],
                    ]);
                }
            }

            $upd = $this->pdo->prepare('UPDATE work_orders SET readiness_score = :score WHERE id = :id');
            $upd->execute([
                ':score' => $score,
                ':id'    => $workOrderId,
            ]);

            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $errors = 0;
        $warnings = 0;
        $infos = 0;
        foreach ($findings as $f) {
            if ($f['severity'] === 'error') {
                $errors++;
            } elseif ($f['severity'] === 'warning') {
                $warnings++;
            } else {
                $infos++;
            }
        }

        return [
            'score'    => $score,
            'errors'   => $errors,
            'warnings' => $warnings,
            'infos'    => $infos,
            'items'    => $findings,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listWarnings(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT * FROM wo_warnings
            WHERE work_order_id = :id
            ORDER BY FIELD(severity, 'error', 'warning', 'info'), id ASC
        ");
        $stmt->execute([':id' => $workOrderId]);
        return $stmt->fetchAll();
    }

    /**
     * AG-5: the ONE count of what still stops «اعتمد» — every screen reads it from here (the review tab badge, the
     * alerts card, the readiness box, the frame footer lock message, the order status label and the printouts showed
     * 10 / 2 / 30 / 34 for the same order). It follows the server approval gate (POST /orders/{id}/status):
     *   rule_errors = stored rule findings with severity error (RulesEngine::evaluate errors), D-09 left out (COUNTED_AS_LINES_RULES);
     *   questions   = site questions the gate counts (SiteQuestionService::gateOpenQuestions);
     *   unverified  = BOQ lines still «auto_extracted» (D-09, one per line);
     *   frame       = RN-061 frame markers that block (OrderFrameChecks::evaluate blockers: red + amber without a decision);
     *   total       = the four together; advisories (warnings) never block and are reported apart.
     * Batch 29 b-1 + review M6: with a D-03 error on an order with no active document (isAwaitingDocs, «مستني المستندات»;
     * `$activeDocuments`, -1 = unknown) the questions count 0.
     *
     * @param array<int, array<string, mixed>> $warnings      stored findings (listWarnings)
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $siteQuestions SiteQuestionService::listForOrder rows
     * @param array<string, mixed>|null        $frameChecks   OrderFrameChecks::evaluate() of the order, null = not run
     * @return array{rule_errors:int, advisories:int, questions:int, unverified:int, frame:int, total:int}
     */
    public static function approvalBlockers(array $warnings, array $boqItems, array $siteQuestions, ?array $frameChecks, int $activeDocuments = -1): array
    {
        $errors = 0;
        $advisories = 0;
        foreach ($warnings as $w) {
            $sev = (string)($w['severity'] ?? '');
            if ($sev === 'error') {
                if (in_array(strtoupper((string)($w['rule_code'] ?? '')), self::COUNTED_AS_LINES_RULES, true)) {
                    continue; // batch 29: D-09 = its lines, counted in «unverified» below
                }
                $errors++;
            } elseif ($sev === 'warning') {
                $advisories++;
            }
        }
        // decision D4 (review M4): a line out of the totals (panel 13a) is not awaiting review
        $unverified = count(array_filter($boqItems, static fn(array $bi): bool => (string)($bi['verification_state'] ?? '') === 'auto_extracted'
            && !CalculationEngine::isExcludedFromTotal($bi)));
        // batch 29 b-1: no site question counts while D-03 (empty statement) is active — the order is «مستني المستندات»
        $awaitingDocs = self::isAwaitingDocs($warnings, $activeDocuments);
        $questions = $awaitingDocs ? 0 : count(SiteQuestionService::gateOpenQuestions($siteQuestions));
        $frame = (int)($frameChecks['blockers'] ?? 0);
        return ['rule_errors' => $errors, 'advisories' => $advisories, 'questions' => $questions, 'unverified' => $unverified,
            'frame' => $frame, 'total' => $errors + $questions + $unverified + $frame];
    }

    /**
     * approvalBlockers() of a stored order (the exports, which have no order-screen data at hand).
     *
     * @return array{rule_errors:int, advisories:int, questions:int, unverified:int, frame:int, total:int}
     */
    public function approvalBlockersForOrder(int $workOrderId, SiteQuestionService $siteQuestions, ?OrderFrameChecks $frameChecks): array
    {
        $boq = $this->pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :id');
        $boq->execute([':id' => $workOrderId]);
        $docs = $this->pdo->prepare('SELECT COUNT(*) FROM wo_documents WHERE work_order_id = :id AND deleted_at IS NULL');
        $docs->execute([':id' => $workOrderId]);
        return self::approvalBlockers($this->listWarnings($workOrderId), CalculationEngine::countedItems($boq->fetchAll()), $siteQuestions->listForOrderId($workOrderId),
            $frameChecks?->evaluate($workOrderId), (int)$docs->fetchColumn());
    }

    /**
     * Builds the Readiness Gate checklist (Executive Spec §3: بوابة جاهزية المقايسة).
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $docs
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $qtyRows
     * @param array<int, array<string, mixed>> $materials
     * @return array<int, array{name:string,requirement:string,status:string,class:string}>
     */
    public static function buildReadinessGate(
        array $order,
        array $docs,
        array $boqItems,
        array $qtyRows,
        array $materials
    ): array {
        $docTypes = array_column($docs, 'doc_type');
        $hasContract = trim((string)($order['contract_no'] ?? '')) !== '';
        $hasLocation = trim((string)($order['location'] ?? '')) !== '';
        $hasSketch   = PackageMaterialList::hasSketch($docs);
        $hasSap      = in_array('sap_excel', $docTypes, true) || $materials !== [];
        $missingMat  = MaterialScreenFill::missingSource($materials); // D-02D: a material with no quantity source
        $hasQty      = in_array('qty_calc_excel', $docTypes, true) || $qtyRows !== [];
        $hasBoq      = $boqItems !== [];
        // RN-027 بند 1 / RN-028: the quantities sheet is a system output (from the trench table); for an order with no
        // trench / cable work it does not exist at all — no row, no message
        $hasTrenchWork = $hasQty || self::orderHasTrenchWork($boqItems);

        return array_values(array_filter([
            [
                'name'        => 'المستندات التعاقدية وبيانات أمر العمل',
                'requirement' => 'إلزامي',
                'status'      => ($hasContract && $hasLocation) ? 'مكتملة' : 'تحتاج مراجعة',
                'class'       => ($hasContract && $hasLocation) ? 'badge-approved' : 'badge-review',
            ],
            [
                'name'        => 'الأزبلت / الكروكي (Sketch)',
                'requirement' => 'مشروط',
                'status'      => $hasSketch ? 'مكتملة' : 'ناقص',
                'class'       => $hasSketch ? 'badge-approved' : 'badge-error',
            ],
            [
                'name'        => 'المواد (موازنة UDS + بيان المستودع)',
                'requirement' => 'مشروط',
                'status'      => $missingMat !== [] ? MaterialScreenFill::MISSING_DOC_TITLE : ($hasSap ? 'مكتملة' : 'بانتظار الإرفاق'),
                'class'       => $missingMat !== [] ? 'badge-error' : ($hasSap ? 'badge-approved' : 'badge-review'),
            ],
            $hasTrenchWork ? [
                'name'        => 'جداول حصر الكميات',
                'requirement' => 'مخرج النظام',
                'status'      => $hasQty ? 'مكتملة' : 'بيطلّعها النظام من جدول الحفريات',
                'class'       => $hasQty ? 'badge-approved' : 'badge-neutral',
            ] : null,
            [
                'name'        => 'بيان الأعمال المسعّر (BOQ)',
                'requirement' => 'إلزامي',
                'status'      => $hasBoq ? 'مكتملة (' . count($boqItems) . ' بند)' : 'ناقص',
                'class'       => $hasBoq ? 'badge-approved' : 'badge-error',
            ],
        ]));
    }

    /**
     * RN-028 scope (pure): the order has trench / cable work — a BOQ item of excavation, cable laying or reinstatement
     * (301 / 302 / 304 / 306) or a trench row. Without it the quantities sheet does not exist for the order.
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $trenchRows
     */
    public static function orderHasTrenchWork(array $boqItems, array $trenchRows = []): bool
    {
        if ($trenchRows !== []) {
            return true;
        }
        foreach ($boqItems as $b) {
            if (preg_match('/^(?:301|302|304|306)/', trim((string)($b['item_code'] ?? ''))) === 1) {
                return true;
            }
        }
        return false;
    }

    /** audit_events.event_type of «ترويسة قالب 2026 اتراجعت» (new-employee guide, pre-export checks — coordinator 2026-12-10) */
    public const HEADER_REVIEW_EVENT = 'frame_header.reviewed';

    /** users.username of a service / system account (not a person) — the only accounts whose status note can mark a bulk carry-over */
    private const SYSTEM_USERNAME = '/^(system|service|svc|cli|script|bot|import|migration)([_.-].*)?$/i';

    /** wo_status_log.note words of an import / script (counted only when the transition has no human user) */
    private const NON_PERSON_STATUS_NOTE = '/مستورد|استيراد|ترحيل|تلقائي|migration|script|import|seed/ui';

    /**
     * Pre-export checks of the new-employee guide (docs/new_employee_guide_outline_2026-12-10.md, «التنبيهات الوقائية»), as
     * decided by the coordinator 2026-12-10. READ ONLY, display only: every item is a WARNING (never a blocker), no money.
     *  - reject_reasons: every rejected suggestion (wo_suggestion_feedback, action rejected) carries one of the 4 fixed
     *    SmartSuggestionEngine::REJECTION_REASONS (the closed REJECT decision; no free text).
     *  - ready_date: the actual date of «تم إعداد المقايسة» = the latest transition to 'ready' in wo_status_log (created_at +
     *    the user who made it). A bulk / script carry-over (the same created_at second shared by ≥ 2 orders, no user, or a
     *    note that is not a person's action) is labelled «تاريخ غير فعلي — ترحيل جماعي». Nothing is invented or backfilled.
     *  - header_review (2026 contract orders only): «اتراجع» recorded in audit_events (HEADER_REVIEW_EVENT) with name + time.
     *
     * @param array<string, mixed> $order
     * @return array<int, array{key:string,label:string,status:string,note:string,lines:list<string>,meta:array<string,mixed>}>
     */
    public static function buildPreExportChecks(PDO $pdo, array $order): array
    {
        $orderId = (int)($order['id'] ?? 0);
        $out = [];

        // 1) REJECT = a closed decision with one of the 4 reasons
        $st = $pdo->prepare("SELECT item_code, source_id, rejection_reason FROM wo_suggestion_feedback
            WHERE work_order_id = :wo AND action = 'rejected' ORDER BY id");
        $st->execute([':wo' => $orderId]);
        $rej = $st->fetchAll(PDO::FETCH_ASSOC);
        $bad = [];
        foreach ($rej as $r) {
            $reason = trim((string)($r['rejection_reason'] ?? ''));
            if (!in_array($reason, SmartSuggestionEngine::REJECTION_REASONS, true)) {
                $bad[] = trim((string)$r['item_code']) . ' (' . trim((string)$r['source_id']) . ') — ' . ($reason === '' ? 'من غير سبب' : 'سبب برّه القائمة: «' . $reason . '»');
            }
        }
        $out[] = [
            'key' => 'reject_reasons', 'label' => 'صيغة الرفض (REJECT): سبب من الأسباب الأربعة',
            'status' => $rej === [] ? 'na' : ($bad === [] ? 'ok' : 'warning'),
            'note' => $rej === [] ? 'مفيش مقترحات مرفوضة على الأمر' : ($bad === [] ? count($rej) . ' رفض، وكلهم بسبب من القائمة'
                : count($bad) . ' من ' . count($rej) . ' رفض من غير سبب من القائمة (' . implode(' / ', SmartSuggestionEngine::REJECTION_REASONS) . ')'),
            'lines' => $bad, 'meta' => [],
        ];

        // 2) the actual date of «تم إعداد المقايسة» (review → ready)
        $st = $pdo->prepare("SELECT l.created_at, l.user_id, l.note, u.name AS user_name, u.username,
                   (SELECT COUNT(DISTINCT l2.work_order_id) FROM wo_status_log l2 WHERE l2.to_status = 'ready' AND l2.created_at = l.created_at) AS same_second
            FROM wo_status_log l LEFT JOIN users u ON u.id = l.user_id
            WHERE l.work_order_id = :wo AND l.to_status = 'ready' ORDER BY l.created_at DESC, l.id DESC LIMIT 1");
        $st->execute([':wo' => $orderId]);
        $rd = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        $status = (string)($order['status'] ?? '');
        if ($rd === null) {
            $ready = ['at' => null, 'by' => null, 'actual' => false, 'bulk' => false];
            $out[] = [
                'key' => 'ready_date', 'label' => 'تاريخ «تم إعداد المقايسة» الفعلي',
                'status' => in_array($status, ['ready', 'approved'], true) ? 'warning' : 'na',
                'note' => in_array($status, ['ready', 'approved'], true) ? 'الأمر جاهز لكن مفيش انتقال لـ «جاهز» مسجّل في سجل الحالة — مش متسجّل'
                    : 'لسه ما اتنقلش لـ «جاهزة للاعتماد»',
                'lines' => [], 'meta' => ['ready' => $ready],
            ];
        } else {
            $noUser = (int)($rd['user_id'] ?? 0) <= 0 || ($rd['user_name'] ?? null) === null;
            // coordinator 2026-12-10: the note counts ONLY for a transition with no human user (none, or a system / service
            // account); a real person's move is never labelled bulk because of its note. The same-second rule stays.
            $systemUser = $noUser || preg_match(self::SYSTEM_USERNAME, (string)($rd['username'] ?? '')) === 1;
            $scriptNote = $systemUser && preg_match(self::NON_PERSON_STATUS_NOTE, (string)($rd['note'] ?? '')) === 1;
            $bulk = (int)$rd['same_second'] >= 2 || $noUser || $scriptNote;
            $why = [];
            if ((int)$rd['same_second'] >= 2) { $why[] = 'نفس الثانية لـ ' . (int)$rd['same_second'] . ' أمر'; }
            if ($noUser) { $why[] = 'من غير مستخدم'; }
            if ($scriptNote) { $why[] = 'ملاحظة استيراد: «' . trim((string)$rd['note']) . '»'; }
            $ready = ['at' => (string)$rd['created_at'], 'by' => $noUser ? null : (string)$rd['user_name'], 'actual' => !$bulk, 'bulk' => $bulk];
            $out[] = [
                'key' => 'ready_date', 'label' => 'تاريخ «تم إعداد المقايسة» الفعلي',
                'status' => $bulk ? 'warning' : 'ok',
                'note' => $bulk ? 'تاريخ غير فعلي — ترحيل جماعي (' . (string)$rd['created_at'] . '؛ ' . implode('، ', $why) . ')، لحد ما حد ينقل الأمر بنفسه'
                    : (string)$rd['created_at'] . ' — ' . (string)$rd['user_name'],
                'lines' => [], 'meta' => ['ready' => $ready],
            ];
        }

        // 3) visual review of the 2026 template header (2026 contract orders only)
        if (PricingService::detectPriceYear($order) === 2026) {
            $st = $pdo->prepare('SELECT e.created_at, e.after_json, u.name AS user_name FROM audit_events e LEFT JOIN users u ON u.id = e.actor_id
                WHERE e.work_order_id = :wo AND e.event_type = :ev ORDER BY e.id DESC LIMIT 1');
            $st->execute([':wo' => $orderId, ':ev' => self::HEADER_REVIEW_EVENT]);
            $hr = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            // review of 2dec90f2 (LOW 5): the ✓ holds only while the frame totals are the ones the reviewer saw (stored in the
            // event); totals changed after the review (or a review recorded without totals) = review again
            $stale = $hr !== null && !self::headerReviewCurrent($pdo, $orderId, (string)($hr['after_json'] ?? ''));
            $reviewedBy = $hr === null ? '' : (string)($hr['user_name'] ?? '—') . ' · ' . (string)$hr['created_at'];
            $out[] = [
                'key' => 'header_review', 'label' => 'المراجعة البصرية لترويسة قالب 2026 قبل التوقيع',
                'status' => $hr === null || $stale ? 'warning' : 'ok',
                'note' => $hr === null ? 'لسه ما اتسجّلتش'
                    : ($stale ? 'إجماليات الإطار اتغيّرت بعد المراجعة (' . $reviewedBy . ') — راجعها تاني' : 'اتراجعت: ' . $reviewedBy),
                'lines' => [], 'meta' => ['reviewed' => $stale ? null : $hr, 'stale' => $stale],
            ];
        }
        return $out;
    }

    /**
     * The frame totals a header review is tied to: work_orders.contractor_total / consultant_total as stored (2 decimals).
     *
     * @return array{contractor_total:string, consultant_total:string}
     */
    public static function headerReviewTotals(PDO $pdo, int $orderId): array
    {
        $st = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
        $st->execute([':id' => $orderId]);
        $t = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'contractor_total' => number_format((float)($t['contractor_total'] ?? 0), 2, '.', ''),
            'consultant_total' => number_format((float)($t['consultant_total'] ?? 0), 2, '.', ''),
        ];
    }

    /** true when a header-review event's stored totals equal the order's current frame totals */
    public static function headerReviewCurrent(PDO $pdo, int $orderId, string $afterJson): bool
    {
        $seen = json_decode($afterJson, true);
        if (!is_array($seen) || !isset($seen['contractor_total'], $seen['consultant_total'])) {
            return false;
        }
        $now = self::headerReviewTotals($pdo, $orderId);
        return number_format((float)$seen['contractor_total'], 2, '.', '') === $now['contractor_total']
            && number_format((float)$seen['consultant_total'], 2, '.', '') === $now['consultant_total'];
    }

    /**
     * D-15: Auto-evaluates all 23 Official SEC Pre-155 Submission Package Checklist Items
     * directly from live work order data, BOQ items, trench rows, materials, and attached docs.
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $docs
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $trenchRows
     * @param array<int, array<string, mixed>> $materials
     * @return array<int, array{num:int,label:string,applicable:bool,ready:bool,status:string,note:string}>
     */
    public static function buildPre155Checklist(
        array $order,
        array $docs,
        array $boqItems,
        array $trenchRows,
        array $materials
    ): array {
        $woType = trim((string)($order['wo_type'] ?? ''));
        $docTypes = array_column($docs, 'doc_type');
        $allDocNames = mb_strtolower(implode(' | ', array_column($docs, 'original_name')), 'UTF-8');
        // batch 30 (review M3): a document of a section kind ticks ITS checklist item only (self::PRE155_KIND_ITEMS), never
        // a file-name keyword of another item; the existing types change nothing
        $kindItems = [];
        foreach ($docs as $d) {
            foreach (self::PRE155_KIND_ITEMS[(string)($d['doc_type'] ?? '')] ?? [] as $item) {
                $kindItems[$item] = true;
            }
        }

        $codes = [];
        $hasMvCable = false;
        $hasMvTests = false;
        $hasJointsOrTerms = false;
        $hasLabTests = false;
        $hasProtectedMill = false;
        $hasPillar = false;
        $hasStation = false;
        $hasMeter = in_array($woType, ['401', '402', '801', '804'], true);

        foreach ($boqItems as $bi) {
            $c = strtoupper(trim((string)$bi['item_code']));
            $codes[$c] = true;
            if (str_starts_with($c, '3040102')) {
                $hasMvCable = true;
            }
            if (in_array($c, ['311000016', '311000018', '310000020', '310000023'], true)) {
                $hasMvTests = true;
            }
            if (str_starts_with($c, '30501') || str_starts_with($c, '30502')) {
                $hasJointsOrTerms = true;
            }
            if (str_starts_with($c, '3070')) {
                $hasLabTests = true;
            }
            if ($c === '306010004' || $c === '306010005') {
                $hasProtectedMill = true;
            }
            if (str_starts_with($c, '30301') || str_starts_with($c, '30302')) {
                $hasPillar = true;
            }
            if (str_starts_with($c, '30303') || str_starts_with($c, '30304')) {
                $hasStation = true;
            }
        }
        foreach ($trenchRows as $tr) {
            if ((string)($tr['street_layer'] ?? '') === 'إسفلتي مصان' && (float)($tr['protected_width'] ?? 0) > 1.0) {
                $hasProtectedMill = true;
            }
        }

        $hasSketch  = PackageMaterialList::hasSketch($docs);
        $hasQty     = $trenchRows !== [] || in_array('qty_calc_excel', $docTypes, true);
        $hasMats    = $materials !== [] || in_array('sap_excel', $docTypes, true);
        $hasBoq     = $boqItems !== [];
        $hasTrench  = $trenchRows !== [];
        $isApproved = ((string)($order['status'] ?? '') === 'approved');
        $hasDocKw   = static fn(array $kws): bool => (bool)array_filter($kws, static fn(string $k): bool => str_contains($allDocNames, $k));

        $rows = [
            [1,  'نموذج 155 (نموذج انتهاء المقاول)', true, $isApproved, $isApproved ? 'جاهز للطباعة والاعتماد' : 'جاهز من تبويب التسليم بعد معالجة الملاحظات'],
            [2,  'نموذج استلام موقع العمل', true, $hasDocKw(['استلام', 'موقع', 'handover', 'site']), 'تأكد من تعبئة تاريخ البدء والانتهاء الفعلي وختم الاستشاري'],
            // RN-028: no trench / cable work → the quantities sheet does not apply («لا ينطبق: من غير حفريات»)
            [3,  'حساب الكميات (نموذج العقد الموحد)', $hasQty || self::orderHasTrenchWork($boqItems), $hasQty, $hasQty ? count($trenchRows) . ' صف حفريات محفوظ بالنظام' : (self::orderHasTrenchWork($boqItems) ? 'أدخل صفوف الحفريات في تبويب حساب الكميات' : 'لا ينطبق: من غير حفريات')],
            [4,  'بيان المواد (قائمة المواد وموازنتها)', true, $hasMats, $hasMats ? count($materials) . ' مادة مسجلة — أرفق بيان المستودع وشاشة UDS' : 'ارفع موازنة مواد UDS وبيان المستودع أو أدخل المواد'],
            [5,  'بيان الأعمال المنفذة (المقايسة المسعّرة)', true, $hasBoq, $hasBoq ? count($boqItems) . ' بند مسعّر' : 'بيان الأعمال فارغ'],
            [6,  'الرسم المنفذ (الأزبلت As-Built)', true, $hasSketch, $hasSketch ? 'مرفق ومربوط بالكروكي' : 'ارفع ملف الأزبلت PDF'],
            [7,  'رسم العدادات', $hasMeter, !$hasMeter || $hasDocKw(['عداد', 'meter']), $hasMeter ? 'إلزامي لأوامر العدادات والإيصال' : 'لا ينطبق على نوع الأمر'],
            [8,  'نموذج التخريد', str_contains($woType, '460') || str_contains($woType, '450'), $hasDocKw(['تخريد', 'scrap']), 'ينطبق عند وجود إزالة/تخريد معدات أو كابلات'],
            [9,  'نموذج تركيب العدادات', $hasMeter, !$hasMeter || $hasDocKw(['عداد', 'meter']), $hasMeter ? 'إلزامي لإيصال الخدمة' : 'لا ينطبق'],
            [10, 'نموذج 190 و200', $hasMeter, !$hasMeter || $hasDocKw(['190', '200']), $hasMeter ? 'مطلوب لأوامر العدادات' : 'لا ينطبق'],
            [11, 'نموذج الحفر وتمديد الكيبل', $hasTrench || $hasMvCable, $hasDocKw(['حفر', 'تمديد', 'cable', 'daily']), 'تأكد من تغطية كامل طول المسار وتوقيع الاستشاري'],
            [12, 'نموذج تركيب الكباين', $hasPillar, !$hasPillar || $hasDocKw(['كبين', 'pillar']), $hasPillar ? 'إلزامي لوجود بند كباين' : 'لا ينطبق'],
            [13, 'نموذج تركيب المحطات', $hasStation, !$hasStation || $hasDocKw(['محط', 'station', 'rmu']), $hasStation ? 'إلزامي لوجود بند محطات' : 'لا ينطبق'],
            [14, 'نموذج تركيب النهايات واللحامات', $hasJointsOrTerms, !$hasJointsOrTerms || $hasDocKw(['نهايات', 'لحام', 'joint', 'term']), $hasJointsOrTerms ? 'إلزامي مع صور التاج لكل لحام ونهاية' : 'لا ينطبق'],
            [15, 'نموذج الأصول (SAP Assets)', true, $hasDocKw(['أصول', 'اصول', 'asset']), 'إجراء إلزامي قبل 155 (زرع الأصول + 222 GIS)'],
            [16, 'نموذج التفتيش والسلامة (SEC-FORM-21)', true, $hasDocKw(['سلام', 'safety', 'تفتيش', 'inspection']), 'تأكد من عدم وجود بنود «لا» مفتوحة وإكمال التواريخ والأختام'],
            [17, 'برنامج العمل اليومي للاستشاري', true, $hasDocKw(['يومي', 'daily', 'استشاري']), 'مطلوب طوال مدة المشروع وليس يوماً واحداً فقط'],
            [18, 'برنامج العمل اليومي للمقاول', true, $hasDocKw(['يومي', 'daily', 'مقاول']), 'تأكد من تطابق التواريخ والأطوال مع الإنجاز الفعلي'],
            [19, 'صور كل المراحل والبنود، واللحامات مع التاج', true, $hasDocKw(['صور', 'photo', 'img']) || isset($kindItems[19]), 'أرفق صور الحفر، الدك، اللحامات بالتاج، وإعادة السفلتة'],
            [20, 'تقارير اختبارات كوابل H.T (VLF + PD)', $hasMvCable || $hasMvTests, !($hasMvCable || $hasMvTests) || $hasDocKw(['اختبار', 'vlf', 'pd', 'ht', 'test']), ($hasMvCable || $hasMvTests) ? 'يجب تطابق عدد الشهادات وتقارير PD المطبوعة مع العدد المفوتر' : 'لا ينطبق'],
            [21, 'شهادة الإنجاز للجودة والمختبر', $hasTrench || $hasLabTests, !($hasTrench || $hasLabTests) || ($hasLabTests && ($hasDocKw(['مختبر', 'جود', 'lab', 'quality']) || isset($kindItems[21]))), 'طابق الطول والعمق (0.80م للمتوسط) مع الأزبلت وتوقيع مراقب الجودة'],
            [22, 'نموذج الكشط والزفلتة حسب طلب الجهة الخدمية', $hasProtectedMill, !$hasProtectedMill || $hasDocKw(['كشط', 'milling']), $hasProtectedMill ? 'إلزامي لتبرير كشط الشوارع المصانة (2م/4م)!' : 'لا ينطبق'],
            [23, 'إثبات طلب الجهة الخدمية للكشط والزفلتة', $hasProtectedMill, !$hasProtectedMill || $hasDocKw(['أمانة', 'بلدية', 'كشط', 'milling']), $hasProtectedMill ? 'إلزامي لإثبات كشط الشوارع المصانة (2م/4م) بطلب الجهة الخدمية!' : 'لا ينطبق'], // batch 20: no Balady permit wording (L-10)
        ];

        $out = [];
        foreach ($rows as [$num, $label, $app, $ready, $note]) {
            $status = !$app ? 'لا ينطبق' : ($ready ? 'مكتمل' : 'مطلوب مراجعة/إرفاق');
            $out[] = [
                'num'        => $num,
                'label'      => $label,
                'applicable' => $app,
                'ready'      => $ready,
                'status'     => $status,
                'note'       => $note,
            ];
        }
        return $out;
    }

    /**
     * Batch 30 (review M3): the pre-155 checklist item a section kind satisfies — photos → 19 (صور كل المراحل), lab_cert → 21
     * (شهادة الإنجاز للجودة والمختبر). The other section kinds have no matching item: permit (no permit item; Balady
     * wording is out of scope), form155 (item 1 follows the approval, not a file), checklist (a pre-commissioning check
     * list is not SEC-FORM-21 of item 16), warehouse (item 4 counts registered materials, not an attachment).
     */
    public const PRE155_KIND_ITEMS = ['photos' => [19], 'lab_cert' => [21]];

    /** Batch 31 (review M4): the scanned sketch's table vs its marks above the guide v2 tolerance — blocks (RuleRegistry). */
    public const SCANNED_TABLE_RULE = 'V-62';
    /** Batch 31 (review M4): cells of the scanned sketch's table the reader was not sure of — a warning, its own decision. */
    public const SCANNED_TABLE_CELLS_RULE = 'V-63';
    /** Batch 34 (G5): the cable count of the trench rows against the scanned extension table — questions / a warning. */
    public const CABLE_COUNT_RULE = 'V-64';

    /**
     * Batch 34 (G5 §2 + coordinator 7-أ-1): the cable-count check of an order's trench rows against its scanned extension
     * tables (OcrService::scannedTableReview()['tables']). `questions` = one plain line per row still asking its count
     * (TrenchCalcEngine::cableQuestionOpen). `mismatch` (only when no row asks, and a row's count came from this batch —
     * the employee's answer or the table's rule): S = «داخل الحفر» (OcrService::cableCountRule) against Σ(length × LV count)
     * + the pull; the pull's own count is never inferred (review MEDIUM 5): it is known only from the table's rule
     * (cableCountRule holds on every table = every metre, the pull included, carries one — review LOW 2: read from the
     * table, not from each row's source) or the pull rows' answers. A difference above 0.5 m is the warning, in metres. Documents whose S differ = no
     * mismatch (which drawing is not known). Rows out of the calculation are not counted.
     * Batch 34 (coordinator 2026-12-11): the pull rows (TrenchCalcEngine::isPullRow, asked «كام كابل اتسحب في المقطع ده؟»)
     * give the pull's cable metres once answered (Σ length × count, source = user). Until then the pull is neither a
     * difference nor a warning: `pull_open` = one plain information line «سحب X م لسه عدد كابلاته مش متحدد», no mismatch.
     *
     * @param list<array<string, mixed>> $tables
     * @param list<array<string, mixed>> $trenchRows
     * @return array{questions: list<string>, mismatch: ?string, pull_open: ?string, s: ?float, sum: float, pull: float, pull_cables: ?int, pull_m: ?float, diff: ?float}
     */
    /**
     * Batch 36: the employee's choices on the order's «راجع» surfaces (wo_decisions «V62:…», TrenchCalcEngine::surfaceChoices)
     * — document id => «page:SURF» => M / T.
     *
     * @return array<int, array<string, string>>
     */
    private function surfaceChoicesOf(int $workOrderId): array
    {
        $st = $this->pdo->prepare('SELECT rule_code, decision_note FROM wo_decisions WHERE work_order_id = :wo AND rule_code LIKE :p ORDER BY id ASC');
        $st->execute([':wo' => $workOrderId, ':p' => TrenchCalcEngine::SURFACE_CHOICE_PREFIX . '%']);
        return TrenchCalcEngine::surfaceChoicesFromRows($st->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function cableCountCheck(array $tables, array $trenchRows): array
    {
        $out = ['questions' => [], 'mismatch' => null, 'pull_open' => null, 's' => null, 'sum' => 0.0, 'pull' => 0.0, 'pull_cables' => null, 'pull_m' => null, 'diff' => null];
        $rows = array_values(array_filter(TrenchCalcEngine::dedupeAutoRows($trenchRows)['rows'],
            static fn(array $r): bool => !TrenchCalcEngine::isCalcExcluded($r) && !TrenchCalcEngine::isPullRow($r)));
        $pullRows = [];
        foreach ($trenchRows as $r) { // the pull rows are out of the calculation (calc_excluded) — read here on their own, once per source tag
            if (TrenchCalcEngine::isPullRow($r)) {
                $pullRows[preg_match('/\[sketch:[^\]]+\]/u', (string)($r['notes'] ?? ''), $pm) === 1 ? $pm[0] : 'row' . count($pullRows)] = $r;
            }
        }
        $fromBatch = false;
        foreach ($rows as $r) {
            if (TrenchCalcEngine::cableQuestionOpen($r)) {
                $out['questions'][] = (string)$r['street_layer'] . ' ' . Helpers::formatMeters((float)$r['length_m']) . ' م: '
                    . (str_contains((string)$r['notes'], OcrService::CABLE_QUESTION_MV) ? OcrService::CABLE_QUESTION_MV : OcrService::CABLE_QUESTION);
            }
            $fromBatch = $fromBatch || in_array(TrenchCalcEngine::cableCountSource($r), ['user', 'rule'], true);
        }
        $rules = [];
        foreach ($tables as $t) {
            $rule = OcrService::cableCountRule($t);
            if ($rule['s'] !== null) {
                $rules[] = $rule;
            }
        }
        if ($out['questions'] !== [] || !$fromBatch || $rules === []) {
            return $out;
        }
        foreach ($rules as $rule) {
            if (abs($rule['s'] - $rules[0]['s']) > OcrService::CABLE_RULE_TOLERANCE_M) {
                return $out;
            }
        }
        $s = (float)$rules[0]['s'];
        $pull = (float)$rules[0]['pull'];
        // review LOW 2: the table's own rule (S = Σ dug + pull ±0.5) says one cable on every metre, the pull's included — read
        // from the table, not from each row's source (a row whose count came from its own mark does not undo it)
        $holds = array_filter($rules, static fn(array $r): bool => !$r['holds']) === [];
        $sum = 0.0;
        foreach ($rows as $r) {
            $sum += (float)$r['length_m'] * (int)($r['lv_cables'] ?? 0);
        }
        $f = static fn(float $v): string => Helpers::formatMeters($v);
        // the pull's cable metres only from a source: the employee's answers on the pull rows, or the table's rule (one cable
        // on every metre); never a count fitted to the gap
        $pullM = null;
        $k = null;
        $pullOpen = array_filter($pullRows, [TrenchCalcEngine::class, 'cableQuestionOpen']);
        if ($pull > 0 && $pullRows !== [] && $pullOpen === []) {
            $pullM = 0.0;
            $counts = [];
            foreach ($pullRows as $r) {
                $pullM += (float)$r['length_m'] * (int)($r['lv_cables'] ?? 0);
                $counts[(int)($r['lv_cables'] ?? 0)] = true;
            }
            $k = count($counts) === 1 ? (int)array_key_first($counts) : null;
        } elseif ($pull > 0 && $holds) {
            $pullM = $pull;
            $k = 1;
        }
        $out = ['s' => $s, 'sum' => round($sum, 3), 'pull' => $pull, 'pull_cables' => $k, 'pull_m' => $pullM !== null ? round($pullM, 3) : null] + $out;
        if ($pull > 0 && $pullM === null) { // the pull's count not given yet: an information line, never a difference / warning —
            $out['pull_open'] = 'سحب ' . $f($pull) . ' م لسه عدد كابلاته مش متحدد';
            if ($sum - $s <= OcrService::CABLE_RULE_TOLERANCE_M + 0.0005) { // … unless the rows alone pass S (a pull only adds)
                return $out;
            }
            $out['diff'] = round($sum - $s, 3);
            $out['mismatch'] = 'مجموع (الطول × عدد الكابلات) لصفوف الحفر ' . $f($sum) . ' م، وجدول التمديد تحت الكروكي بيقول داخل الحفر '
                . $f($s) . ' م: الصفوف لوحدها أكتر بـ ' . $f((float)$out['diff']) . ' م. الإجابات زي ما هي؛ راجع عدد الكابلات على الرسم.';
            return $out;
        }
        $diff = round(abs($s - $sum - (float)$pullM), 3);
        $out['diff'] = $diff;
        if ($diff > OcrService::CABLE_RULE_TOLERANCE_M + 0.0005) {
            // review LOW 5: the pull in plain words, and — once it carries a cable — the gap named as what is left after it
            $withPull = $pull > 0 && (float)$pullM > 0;
            $out['mismatch'] = 'مجموع (الطول × عدد الكابلات) لصفوف الحفر ' . $f($sum) . ' م'
                . ($withPull ? ' + أمتار تمديد من غير حفر جديد (سحب ' . $f($pull) . ' م' . ($k !== null ? ' × ' . $k . ' كابل' : '') . ') ' . $f((float)$pullM) . ' م = '
                    . $f($sum + (float)$pullM) . ' م' : '')
                . '، وجدول التمديد تحت الكروكي بيقول داخل الحفر ' . $f($s) . ' م: ' . ($withPull ? 'الفرق المتبقي ' : 'الفرق ') . $f($diff) . ' م'
                . '. الإجابات زي ما هي؛ راجع عدد الكابلات على الرسم.';
        }
        return $out;
    }

    /**
     * Batch 31 (review M2): the «تمديد» table read under a scanned sketch may BLOCK V-23 only when the order has ONE active
     * drawing document (DrawingReader::tableAuthority's count: readableDrawings) and the one table read is that document's.
     * Two drawings with one table read = a warning only (the other drawing's cables are not in that table).
     *
     * @param list<int> $drawingIds DrawingReader::tableAuthority drawing_ids
     * @param list<array<string, mixed>> $scannedTables OcrService::scannedTableReview tables (with document_id)
     */
    public static function scannedCableTableSole(array $drawingIds, array $scannedTables): bool
    {
        return count($drawingIds) === 1 && count($scannedTables) === 1 && (int)($scannedTables[0]['document_id'] ?? 0) === (int)$drawingIds[0];
    }

    /** V-60 (batch 27, owner's guide v2 p1 §1): CP (pulled in an existing duct) at or above this length = a review warning. */
    public const CP_REVIEW_M = 100.0;
    /** V-61 (batch 27, owner's guide v2 p3 §4): the most joint boxes («مربعات اللحام») an order should have. */
    public const JOINT_BOXES_MAX = 3;

    /**
     * V-60: the CP length of the order's drawings — the CP labels (OcrService::sketchItems «CP: Xm») of the newest reading
     * of each active document (the stored items when it has no text); the order's figure = the largest document (two
     * versions of the same drawing are never added up).
     *
     * @param array<int, array<string, mixed>> $ocrResults OcrService::listByOrder (newest first, active documents only)
     * @return array{total:float, source:string}
     */
    public static function cpPulledTotal(array $ocrResults): array
    {
        $seen = [];
        $best = ['total' => 0.0, 'source' => ''];
        foreach ($ocrResults as $o) {
            $doc = (int)($o['document_id'] ?? 0);
            if (isset($seen[$doc])) {
                continue;
            }
            $seen[$doc] = true;
            $text = (string)($o['extracted_text'] ?? '');
            $items = trim($text) !== '' ? OcrService::sketchItems(strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']))
                : (json_decode((string)($o['extracted_items_json'] ?? '[]'), true) ?: []);
            foreach ($items as $it) {
                if (preg_match('/^CP:\s*(\d+(?:\.\d+)?)m$/', (string)($it['context'] ?? ''), $m) === 1 && (float)$m[1] > $best['total']) {
                    $best = ['total' => round((float)$m[1], 2), 'source' => 'المستند ' . $doc . (trim((string)($o['original_name'] ?? '')) !== '' ? ' «' . trim((string)$o['original_name']) . '»' : '')];
                }
            }
        }
        return $best;
    }

    /**
     * V-23 second source (batch 27, owner's guide v2 p2 §3): the drawing's own table «تمديد» (rule R1: 300 → 304010102,
     * 185 + 70 → 304010101, 500 → 304010202 — DrawingCompare::tableRows) against the billed cable line of the same code,
     * by evaluateCableLengthTolerance: ≤ 0.5 m match; ≤ tolerance «ضمن السماح، المعتمد: الجدول» (warning); above it
     * «خارج السماح، يحتاج قرارًا» (error = blocks approval until a recorded V-23 decision). A blank / unclear cell, or a
     * code not on the BOQ, is not compared (other rules name a missing line).
     *
     * @param array<string, mixed>|null $lengthTable network_summary.length_table of the order's drawing reader result
     * @param array<string, float>      $boqQtyByCode the billed quantity per item code
     * @return array{within:list<string>, outside:list<string>, rows:list<array{code:string, table:float, boq:float, status:string, severity:string, diff_pct:float}>}
     */
    public static function drawingTableCableTolerance(?array $lengthTable, array $boqQtyByCode, float $tolerance = 0.03, bool $blocking = true): array
    {
        $out = ['within' => [], 'outside' => [], 'downgraded' => [], 'rows' => []];
        if (!is_array($lengthTable) || !is_array($lengthTable['cables'] ?? null)) {
            return $out;
        }
        foreach (DrawingCompare::CABLE_TABLE_MAP as [, , $sizes, $code]) {
            $sum = null;
            $computed = false;
            foreach ($sizes as $size) {
                $cell = $lengthTable['cables'][$size] ?? null;
                $computed = $computed || (is_array($cell) && !empty($cell['computed'])); // batch 34: a cell the scanned reader computed
                if (!is_array($cell) || ($cell['status'] ?? '') === 'blank') {
                    continue;
                }
                if (($cell['status'] ?? '') !== 'ok' || !is_numeric($cell['value'] ?? null)) {
                    $sum = null; // an unclear cell: the group is not compared (never guessed)
                    continue 2;
                }
                $sum = ($sum ?? 0.0) + (float)$cell['value'];
            }
            $boq = (float)($boqQtyByCode[$code] ?? 0.0);
            if ($sum === null || $sum <= 0 || $boq <= 0) {
                continue;
            }
            $ev = self::evaluateCableLengthTolerance($boq, $sum, $tolerance);
            // batch 27b (review M-2): a table that is not the order's one drawing never blocks — its «outside» is a warning
            $severity = $ev['severity'] === 'error' && !$blocking ? 'warning' : $ev['severity'];
            $out['rows'][] = ['code' => $code, 'table' => $sum, 'boq' => $boq, 'status' => $ev['status'], 'severity' => $severity, 'diff_pct' => $ev['diff_pct'],
                'downgraded' => $severity !== $ev['severity']];
            $line = "{$code} (" . Helpers::formatMeters($boq) . 'م في المقايسة مقابل جدول المخطط «تمديد ' . implode(' + ', $sizes) . '» ' . Helpers::formatMeters($sum)
                . 'م' . ($computed ? ' (فيه خانة محسوبة من الخانتين التانيين)' : '') . ' — فرق ' . number_format($ev['diff_pct'] * 100, 2) . "% — {$ev['status']})";
            // review M-B of 01c16c1c: over the tolerance but not from the order's one drawing = its own warning (outside, to be
            // reviewed), never under «ضمن السماح، المعتمد: الجدول» (guide :55: above 3 % the table is not adopted)
            if ($severity !== $ev['severity']) {
                $out['downgraded'][] = $line;
            } elseif ($severity === 'warning') {
                $out['within'][] = $line;
            } elseif ($severity === 'error') {
                $out['outside'][] = $line;
            }
        }
        return $out;
    }

    /** V-23 (review M-B of 01c16c1c): the title of a table difference over the tolerance that may not block (not the sole drawing). */
    public const V23_DOWNGRADED_TITLE = 'خارج السماح — الجدول مش من المخطط الوحيد، راجع';

    /** V-23 v2 (batch 27b, review M-3): the source_ref prefix of the rule version that added the drawing table source. */
    public const V23_TABLE_SOURCE = 'drawing_symbols_guide_v2:55';

    /**
     * Batch 27b (review M-3): is there a V-23 decision on the order recorded on / after V-23 v2 (rule_versions, source_ref
     * starting V23_TABLE_SOURCE)? Before v2 is registered (migration 084 not applied) any V-23 decision counts, as before.
     */
    private function v23TableDecided(int $workOrderId): bool
    {
        $st = $this->pdo->prepare("SELECT MAX(created_at) FROM wo_decisions WHERE work_order_id = :wo AND UPPER(rule_code) = 'V-23'");
        $st->execute([':wo' => $workOrderId]);
        $decided = $st->fetchColumn();
        if ($decided === null || $decided === false) {
            return false;
        }
        $vs = $this->pdo->prepare("SELECT MIN(created_at) FROM rule_versions WHERE rule_id = 'V-23' AND source_ref LIKE :src");
        $vs->execute([':src' => self::V23_TABLE_SOURCE . '%']);
        $v2 = $vs->fetchColumn();
        return $v2 === null || $v2 === false || (string)$decided >= (string)$v2;
    }

    /**
     * K-06 / V-23: Evaluates cable length variance against drawing table length
     * using tolerance from RuleRegistry (default 3%).
     * Returns strictly one of 3 Arabic states per Spec §2 #6:
     *  - «متطابق» (diff <= 0.5m)
     *  - «ضمن السماح، المعتمد: الجدول» (pct <= tolerance)
     *  - «خارج السماح، يحتاج قرارًا» (pct > tolerance)
     *
     * @return array{status:string,severity:string,approved_qty:?float,diff_m:float,diff_pct:float,tolerance:float}
     */
    public static function evaluateCableLengthTolerance(float $formulaM, float $tableM, float $tolerance = 0.03): array
    {
        $diffM = round(abs($formulaM - $tableM), 3);
        $base = max($tableM, 0.01);
        $diffPct = round($diffM / $base, 4);

        if ($diffM <= 0.5) {
            return [
                'status'       => 'متطابق',
                'severity'     => 'ok',
                'approved_qty' => round($tableM, 3),
                'diff_m'       => $diffM,
                'diff_pct'     => $diffPct,
                'tolerance'    => $tolerance,
            ];
        }
        if ($diffPct <= $tolerance) {
            return [
                'status'       => 'ضمن السماح، المعتمد: الجدول',
                'severity'     => 'warning',
                'approved_qty' => round($tableM, 3),
                'diff_m'       => $diffM,
                'diff_pct'     => $diffPct,
                'tolerance'    => $tolerance,
            ];
        }
        return [
            'status'       => 'خارج السماح، يحتاج قرارًا',
            'severity'     => 'error',
            'approved_qty' => null,
            'diff_m'       => $diffM,
            'diff_pct'     => $diffPct,
            'tolerance'    => $tolerance,
        ];
    }

    /**
     * Evaluates Spec §3.1 Validation Rules V-20 .. V-34.
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<string, float> $boqQtyByCode
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array<string, mixed>> $qtyRows
     * @param array<int, array<string, mixed>> $trenchRows
     * @param array<int, array<string, mixed>> $docs
     * @param array<string, mixed> $drawingCounts
     * @param array<string, int> $decidedRules
     */
    private function evaluateV20ToV34(
        array $order,
        array $boqItems,
        array $boqQtyByCode,
        array $materials,
        array $qtyRows,
        array $trenchRows,
        array $docs,
        array $drawingCounts,
        array $decidedRules,
        float $k06Tolerance,
        string $woType,
        int $priceYear,
        bool $hasSketch,
        float $asphaltTrenchM, // batch 32 review LOW-2: the dead bool $hasSap left (V-33 no longer names SAP; D-02B reads it itself)
        int $permitUnique,
        callable $addFinding,
        array $allTrenchRows = [], // re-review M2: every row (excluded ones too) for the frame's segment numbering
        array $scannedTables = [] // batch 31 D: the tables read under scanned sketches (OcrService::scannedTableReview)
    ): void {
        // Pre-classify SAP cables by voltage & size bracket (<=185 vs >185) + SAP MV joint kits
        $sapCables = ['lv_le185' => false, 'lv_gt185' => false, 'mv_le185' => false, 'mv_gt185' => false];
        $hasAnySapCable = false;
        $sapMvJointKits = 0.0;
        $sapMatNetByNorm = [];
        $sapMatUnreturned = [];
        $sapMatReturnQty = []; // V-31 (RN-027): material code => expected return quantity

        foreach ($materials as $m) {
            $mc = ltrim(strtoupper(trim((string)($m['material_code'] ?? ''))), '0');
            $desc = strtoupper((string)($m['description'] ?? ''));
            $net = (float)($m['net_qty'] ?? 0);
            $disb = (float)($m['disbursed_qty'] ?? 0);
            $ret = (float)($m['returned_qty'] ?? 0);
            if ($mc !== '') {
                $sapMatNetByNorm[$mc] = ($sapMatNetByNorm[$mc] ?? 0.0) + $net;
            }

            // Detect cable voltage + size bracket
            if (in_array($mc, ['8111005', '8111006'], true)) {
                $sapCables['lv_le185'] = true;
                $hasAnySapCable = true;
            } elseif ($mc === '8111007') {
                $sapCables['lv_gt185'] = true;
                $hasAnySapCable = true;
            } elseif ($mc === '8114004') {
                $sapCables['mv_gt185'] = true;
                $hasAnySapCable = true;
            } elseif ($mc === '8113005') {
                $sapCables['mv_le185'] = true;
                $hasAnySapCable = true;
            } elseif (str_contains($desc, 'CABLE') || str_contains($desc, 'كابل') || str_contains($desc, 'كيبل')) {
                $hasAnySapCable = true;
                $isMv = str_contains($desc, '15KV') || str_contains($desc, '13.8') || str_contains($desc, '33KV') || str_contains($desc, 'MV');
                $isGt185 = str_contains($desc, '500') || str_contains($desc, '300') || str_contains($desc, '240') || str_contains($desc, '400');
                $isLe185 = str_contains($desc, '185') || str_contains($desc, '70') || str_contains($desc, '95') || str_contains($desc, '120') || str_contains($desc, '50');
                if ($isMv) {
                    if ($isGt185) {
                        $sapCables['mv_gt185'] = true;
                    }
                    if ($isLe185) {
                        $sapCables['mv_le185'] = true;
                    }
                } else {
                    if ($isGt185) {
                        $sapCables['lv_gt185'] = true;
                    }
                    if ($isLe185) {
                        $sapCables['lv_le185'] = true;
                    }
                }
            }

            // SAP MV Joint kits (for V-22)
            if (in_array($mc, ['8121150', '8121156'], true)
                || ((str_contains($desc, 'JOINT') || str_contains($desc, 'SPLICE')) && (str_contains($desc, '15KV') || str_contains($desc, '13.8') || str_contains($desc, '33KV') || str_contains($desc, '500')))) {
                $sapMvJointKits += max(0.0, $net);
            }

            // V-31: check expected return if planned/disbursed exceeds executed BOQ with zero returned
            if ($mc !== '' && $disb > 0 && $ret <= 0 && isset(SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP[$mc])) {
                $mappedBoq = SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP[$mc]['boq_code'];
                if (isset($boqQtyByCode[$mappedBoq]) && $boqQtyByCode[$mappedBoq] > 0) {
                    $excessMat = round($disb - $boqQtyByCode[$mappedBoq], 2);
                    // For cables allow up to 10% pulling allowance before flagging unreturned excess
                    $isCableCode = str_starts_with($mappedBoq, '3040');
                    $threshold = $isCableCode ? max(15.0, $boqQtyByCode[$mappedBoq] * 0.12) : 0.5;
                    if ($excessMat > $threshold) {
                        $sapMatUnreturned[] = "{$mc} (" . (empty($m['from_estimate']) ? 'مصروف' : 'مخطط') . " {$disb} / منفذ {$boqQtyByCode[$mappedBoq]}، مرتجع متوقع {$excessMat})";
                        $sapMatReturnQty[$mc] = $excessMat;
                    }
                }
            }
        }

        // V-20: تصنيف مقاس 185 مم² (≤185 لا >185)
        foreach ($boqItems as $bi) {
            $code = strtoupper(trim((string)$bi['item_code']));
            $noteTxt = (string)($bi['notes'] ?? '') . ' ' . (string)($bi['source_ref'] ?? '');
            if (in_array($code, ['304010102', '304010202'], true)
                && preg_match('/\b185\b/', $noteTxt)
                && !preg_match('/\b(?:300|500|400|240)\b/', $noteTxt)) {
                $rightCode = $code === '304010102' ? '304010101' : '304010201';
                $addFinding(
                    'V-20',
                    'error',
                    'خطأ تصنيف مقاس كابل 185 مم² (≤185 لا >185)',
                    "البند {$code} مخصص للمقاسات «أكبر من 185 مم²»، بينما الملاحظة تشير لمقاس 185 مم². يُسجَّل كابل 185 دائماً على البند {$rightCode} («حتى ويشمل 185 مم²»).",
                    10
                );
                break;
            }
        }

        // V-21: تطابق مقاس وجهد بند التمديد 3040xxxxx مع مادة الكابل في SAP
        if ($hasAnySapCable) {
            $pullingRequirements = [
                '304010101' => ['key' => 'lv_le185', 'label' => 'جهد منخفض ≤185 مم²'],
                '304010102' => ['key' => 'lv_gt185', 'label' => 'جهد منخفض >185 مم² (300 مم²)'],
                '304010201' => ['key' => 'mv_le185', 'label' => 'جهد متوسط ≤185 مم²'],
                '304010202' => ['key' => 'mv_gt185', 'label' => 'جهد متوسط >185 مم² (300/500 مم²)'],
                '304010203' => ['key' => 'mv_le185', 'label' => 'جهد متوسط مفرد ≤185 مم²'],
            ];
            $v21Mismatches = [];
            foreach ($pullingRequirements as $pCode => $req) {
                if (($boqQtyByCode[$pCode] ?? 0.0) > 0 && !$sapCables[$req['key']]) {
                    $v21Mismatches[] = "{$pCode} ({$req['label']})";
                }
            }
            if ($v21Mismatches !== []) {
                $addFinding(
                    'V-21',
                    'error',
                    'بند تمديد كابل لا يطابق مقاس/جهد كابلات مواد الأمر (UDS + بيان المستودع)',
                    'البنود التالية مدرجة في بيان الأعمال دون وجود مادة كابل مطابقة في مواد الأمر (UDS + بيان المستودع) بنفس الجهد والمقاس: ' . implode('، ', $v21Mismatches) . '.',
                    12
                );
            }
        }

        // V-22: لحامات الجهد المتوسط SP بالرسم مقابل أطقم اللحام في SAP. Batch 29 b-5 (coordinator on the owner's delegation
        // 2026-12-10): no official source for a block ⇒ a warning that says what to check; a recorded decision still closes it
        $drawingSp = (int)($drawingCounts['mv_500_joints'] ?? 0);
        if ($drawingSp > 0 && $sapMvJointKits > 0 && abs($drawingSp - $sapMvJointKits) > 0.01 && !isset($decidedRules['V-22'])) {
            $addFinding(
                'V-22',
                'warning',
                'عدد نقاط اللحام SP في الكروكي مختلف عن أطقم اللحام في مواد الأمر',
                "الكروكي فيه {$drawingSp} نقطة لحام SP، ومواد الأمر فيها {$sapMvJointKits} طقم لحام متوسط. راجع: هل فيه نقطة لحام عليها أكتر من كابل؟ ولا أطقم رجعت المستودع؟ واعتمد الرقم اللي عليه دليل، وسجّل قرارك على التنبيه ده. "
                    . self::BLOCK_RETURNS_NOTE,
                4
            );
        }

        // V-23: K-06 فحص هامش السماح لأطوال الكابلات (3% من RuleRegistry)
        $v23Within = [];
        $v23Outside = [];
        foreach ($qtyRows as $qr) {
            if (str_starts_with((string)($qr['notes'] ?? ''), '[UDS]')) {
                continue;
            }
            $qc = strtoupper(trim((string)$qr['item_code']));
            if (!str_starts_with($qc, '3040')) {
                continue;
            }
            $skQty = (float)($qr['sketch_qty'] ?? 0);
            $caQty = (float)($qr['calc_qty'] ?? 0);
            if ($skQty <= 0 || $caQty <= 0) {
                continue;
            }
            $evalTol = self::evaluateCableLengthTolerance($caQty, $skQty, $k06Tolerance);
            if ($evalTol['severity'] === 'warning') {
                $v23Within[] = "{$qc} ({$caQty}م مقابل جدول {$skQty}م — {$evalTol['status']})";
            } elseif ($evalTol['severity'] === 'error') {
                $v23Outside[] = "{$qc} ({$caQty}م مقابل جدول {$skQty}م — {$evalTol['status']})";
            }
        }
        // batch 27 (owner's guide v2 p2 §3 «الكابل: لحد 3% الجدول يتعتمد، وفوقها الاعتماد يتمنع»): the same K-06 tolerance
        // between the drawing's own table «تمديد» (drawing reader length_table, rule R1 300 → 304010102, 185 + 70 →
        // 304010101, 500 → 304010202) and the billed cable line — a second source of V-23 next to wo_qty_calc_rows
        // batch 27b (review M-2): the table blocks only when it is the order's one drawing — the saved reader result of the
        // order's ONLY active drawing document (DrawingReader::tableAuthority); another document's result, a result beside a
        // second drawing, or the reader cache = a warning only
        $v23Auth = (new DrawingReader(new DocumentRepository($this->pdo, dirname(__DIR__)), dirname(__DIR__)))->tableAuthority($order);
        // batch 31 (D): no drawing-reader table → the «تمديد» table read under a SCANNED sketch (only sizes whose extra +
        // trench = total; a size left empty is not compared); review M2: it blocks only when it is read from the order's ONE
        // active drawing document, counted like tableAuthority (scannedCableTableSole) — not from the number of tables read
        $v23Table = $v23Auth['length_table'];
        $v23Sole = $v23Auth['sole'];
        if ($v23Table === null && $scannedTables !== []) {
            $v23Table = $scannedTables[0];
            $v23Sole = self::scannedCableTableSole($v23Auth['drawing_ids'] ?? [], $scannedTables);
        }
        $v23Drawing = self::drawingTableCableTolerance($v23Table, $boqQtyByCode, $k06Tolerance, $v23Sole);
        array_push($v23Within, ...$v23Drawing['within']);
        if ($v23Drawing['downgraded'] !== []) {
            $addFinding(
                'V-23',
                'warning',
                self::V23_DOWNGRADED_TITLE,
                'فرق أكتر من هامش السماح (' . ($k06Tolerance * 100) . '%) بين الكابل المفوتر وجدول «تمديد»، والجدول ده مش قراءة المخطط الوحيد النشط للأمر (أكتر من مخطط، أو القراءة مش من المستند نفسه، أو من الذاكرة المؤقتة للقارئ)، فما بيمنعش الاعتماد: '
                    . implode(' · ', $v23Drawing['downgraded']) . '. راجع المخطط الصح وقارن يدوياً.',
                3
            );
        }
        if ($v23Within !== []) {
            $addFinding(
                'V-23',
                'warning',
                'أطوال كابلات ضمن السماح، المعتمد: الجدول (K-06)',
                implode(' · ', $v23Within),
                3
            );
        }
        // batch 27b (review M-3): a V-23 decision silences the table source only when it was recorded on / after V-23 v2
        // (rule_versions, source V23_TABLE_SOURCE — the rule that added the table); an older decision still silences the
        // calculation rows it was taken on
        $v23Err = isset($decidedRules['V-23']) ? [] : $v23Outside;
        if ($v23Drawing['outside'] !== [] && !$this->v23TableDecided((int)$order['id'])) {
            array_push($v23Err, ...$v23Drawing['outside']);
        }
        if ($v23Err !== []) {
            $addFinding(
                'V-23',
                'error',
                'فارق أطوال كابلات خارج السماح، يحتاج قرارًا (K-06)',
                'تجاوز الفارق هامش السماح (' . ($k06Tolerance * 100) . '%): ' . implode(' · ', $v23Err) . '. سجّل قراراً هندسياً للقاعدة V-23.',
                12
            );
        }

        // V-24: نهايات LV = الأطراف الموصّلة بس (K-02 / قاعدة R2، قرار المالك 2026-12-08): مغذي 300 محطة↔كبينة × طرفين،
        // وكابل 70/185 لمشترك × طرف واحد (طرف المشترك على أمر العدادات، RN-038) — نفس معادلة D-02
        // (TrenchCalcEngine::lvTerminationsExpected)
        $lv70  = (int)($drawingCounts['lv_70_feeders'] ?? 0);
        $lv185 = (int)($drawingCounts['lv_185_feeders'] ?? 0);
        $lv300 = (int)($drawingCounts['lv_300_feeders'] ?? 0);
        $pil   = (int)($drawingCounts['pillars_count'] ?? 0);
        $lvTermsExp = TrenchCalcEngine::lvTerminationsExpected($lv70, $lv185, $lv300, $pil);
        $v24Issues = [];
        if ($lvTermsExp['305010301'] > 0 && isset($boqQtyByCode['305010301'])) {
            $exp185 = $lvTermsExp['305010301'];
            if (abs($boqQtyByCode['305010301'] - $exp185) > 0.01) {
                $v24Issues[] = "نهايات 305010301 = {$boqQtyByCode['305010301']} بينما المتوقع (كابلات 70/185 × طرف واحد موصّل، RN-038) = {$exp185}";
            }
        }
        if ($lvTermsExp['305010302'] > 0 && isset($boqQtyByCode['305010302'])) {
            $exp300 = $lvTermsExp['305010302'];
            if (abs($boqQtyByCode['305010302'] - $exp300) > 0.01) {
                $v24Issues[] = "نهايات 305010302 = {$boqQtyByCode['305010302']} بينما المتوقع (مغذيات 300 محطة↔كبينة × طرفين) = {$exp300}";
            }
        }
        if ($v24Issues !== []) {
            $addFinding('V-24', 'error', 'عدم تكافؤ نهايات الجهد المنخفض مع الأطراف الموصّلة (K-02)', implode(' · ', $v24Issues), 10);
        }

        // S1 (قرار المالك 2026-12-08، system_rules_from_owner_2026-12-08.md): قاعدة من غير مدخلات تقول «ما اتفحصتش» بدل ما
        // تعدّي ساكتة. V-22 / V-24 محتاجين أعداد المخطط (wo_drawing_counts)؛ لو مفيش صف أو كله أصفار، والأمر فيه بند
        // نهايات / وصلات LV أو MV ⇒ معلومة بس (info، penalty 0): ما بتتعدّش استثناء ولا بتمنع الاعتماد (RN-045) — المنع
        // قرار مالك لاحق بعد القياس. V-23 ما بيعتمدش على أعداد المخطط (أطوال جدول الكميات) فمش جوه الفحص ده.
        $s1Counts = 0;
        foreach (['lv_70_feeders', 'lv_185_feeders', 'lv_300_feeders', 'pillars_count', 'mv_500_joints', 'mv_500_terms', 'mv_tests_count'] as $s1Field) {
            $s1Counts += (int)($drawingCounts[$s1Field] ?? 0);
        }
        $s1HasTermLines = false;
        foreach (['305010301', '305010302', '305020102', '305020402'] as $s1Code) {
            if (isset($boqQtyByCode[$s1Code])) {
                $s1HasTermLines = true;
                break;
            }
        }
        if ($s1Counts === 0 && $s1HasTermLines) {
            // batch 32 (G3): the counts are typed from the sketch (review tab); the vector drawing reader (DrawingReader) only
            // compares — so with a sketch on the order (an upload or a section of a bundle) the missing input is the COUNTS,
            // never «ارفع المخطط»: a vector drawing (PDF / DWG) is optional then
            if ($hasSketch) {
                $addFinding('S1-DRAWING', 'info', self::S1_DRAWING_SKETCH_TITLE,
                    'أعداد المخطط (مغذيات LV / كبائن / لحامات ونهايات MV) مش متدخلة، فـ V-22 / V-24 ما اتفحصوش. أدخلها من الكروكي في تبويب المراجعة. المخطط المتجهي (PDF / DWG) اختياري مع وجود الكروكي.', 0);
            } else {
                $addFinding('S1-DRAWING', 'info', 'ما اتفحصتش: مفيش أعداد من المخطط', 'ما اتفحصتش: مفيش أعداد من المخطط (V-22 / V-24) — القاعدة محتاجة مدخلات', 0);
            }
        }

        // V-25: اتساق الخندق × عدد الكابلات مع إجمالي التمديد
        // P0-1: repeated copies of the same sketch extraction are ignored (same as the BOQ calculation),
        // and a gap above 20% is a blocking error instead of a warning.
        if ($trenchRows !== [] && $boqItems !== []) {
            $trenchLvCableM = 0.0;
            $trenchMvCableM = 0.0;
            foreach (TrenchCalcEngine::dedupeAutoRows($trenchRows)['rows'] as $tr) {
                $ln = (float)($tr['length_m'] ?? 0);
                $trenchLvCableM += $ln * (int)($tr['lv_cables'] ?? 0);
                $trenchMvCableM += $ln * (int)($tr['mv_cables'] ?? 0);
            }
            $boqLvPull = ($boqQtyByCode['304010101'] ?? 0.0) + ($boqQtyByCode['304010102'] ?? 0.0);
            $boqMvPull = ($boqQtyByCode['304010201'] ?? 0.0) + ($boqQtyByCode['304010202'] ?? 0.0) + ($boqQtyByCode['304010203'] ?? 0.0);
            $v25WarnTol = (new RuleRegistry($this->pdo))->getTolerance('V-25', 0.15);
            $v25BlockTol = 0.20;
            $v25Block = [];
            $v25Warn = [];
            foreach ([['متوسط', $trenchMvCableM, $boqMvPull], ['منخفض', $trenchLvCableM, $boqLvPull]] as [$v25Lbl, $v25Trench, $v25Pull]) {
                if ($v25Trench <= 20 || $v25Pull <= 0 || abs($v25Pull - $v25Trench) <= 15) {
                    continue;
                }
                $v25Gap = abs($v25Pull - $v25Trench) / $v25Trench;
                $v25Note = sprintf('%s: خنادق×كابلات=%.1fم مقابل تمديد=%.1fم (فرق %.0f%%)', $v25Lbl, $v25Trench, $v25Pull, $v25Gap * 100);
                if ($v25Gap > $v25BlockTol) {
                    $v25Block[] = $v25Note;
                } elseif ($v25Gap > $v25WarnTol) {
                    $v25Warn[] = $v25Note;
                }
            }
            // batch 29 (foundation closeout §2, #173): a recorded decision on V-25 (wo_decisions, «سجّل قرارًا» in the review
            // tab — the same mechanism as V-22 / V-23) turns the >20% block into a warning that stays visible (never hidden)
            if ($v25Block !== [] && isset($decidedRules['V-25'])) {
                $addFinding('V-25', 'warning', 'فرق الخنادق × الكابلات عن التمديد أكبر من 20% — عليه قرار مسجّل', implode(' · ', $v25Block) . '. القرار المسجّل في سجل الأمر هو اللي سمح بالاعتماد؛ راجعه لو اتغيرت الأطوال.', 4);
            } elseif ($v25Block !== []) {
                $addFinding('V-25', 'error', 'أطوال الخنادق لا تتسق مع إجمالي التمديد (فرق أكبر من 20%) — يمنع الاعتماد', implode(' · ', $v25Block) . '. راجع أطوال الحفر من الكروكي/المستند الأصلي واعتمد الرقم الصحيح.', 10);
            } elseif ($v25Warn !== []) {
                $addFinding('V-25', 'warning', 'فارق بين Σ(طول الخندق × عدد الكابلات) وإجمالي التمديد', implode(' · ', $v25Warn) . '. تحقق من مسارات التمديد والسماحات.', 4);
            }
        }

        // V-26, V-27, V-28: فحص مصدر السعر/السنة + التكرار/الازدواج + الوحدات
        $codeOccurrences = [];
        $catalogIdCodes = [];
        $v26Issues = [];
        $v28Issues = [];
        $integerUnits = ['EA', 'KIT', 'NO', 'SET', 'UNIT', 'عدد', 'طقم', 'وحدة'];
        $catIds = array_values(array_unique(array_filter(array_map(static fn(array $b): int => (int)($b['contract_item_id'] ?? 0), $boqItems))));
        $catRowsById = [];
        if ($catIds !== []) {
            $in = implode(',', array_map('intval', $catIds));
            foreach ($this->pdo->query("SELECT id, item_code, code_2021, contractor_price, price_2021 FROM contract_items WHERE id IN ({$in})")->fetchAll() as $cr) {
                $catRowsById[(int)$cr['id']] = $cr;
            }
        }

        foreach ($boqItems as $bi) {
            $c = strtoupper(trim((string)$bi['item_code']));
            $u = strtoupper(trim((string)($bi['unit'] ?? '')));
            $q = (float)($bi['quantity'] ?? 0);
            $cid = (int)($bi['contract_item_id'] ?? 0);

            $codeOccurrences[$c] = ($codeOccurrences[$c] ?? 0) + 1;
            if ($cid > 0) {
                $catalogIdCodes[$cid][$c] = true;
                if (isset($catRowsById[$cid])) {
                    $cr = $catRowsById[$cid];
                    $expectedPrice = CatalogRepository::resolvePriceForOrder($cr, $order);
                    $actualPrice = $bi['contractor_unit_price'] !== null ? round((float)$bi['contractor_unit_price'], 2) : null;
                    if ($expectedPrice !== null && $actualPrice !== null && abs($actualPrice - $expectedPrice) > 0.05) {
                        $v26Issues[] = "{$c} (السعر المسجل {$actualPrice} ≠ سعر العقد {$priceYear}: {$expectedPrice})";
                    }
                }
            }

            if (in_array($u, $integerUnits, true) && $q > 0 && abs($q - round($q)) > 0.001) {
                $v28Issues[] = "{$c} (كمية كسرية {$q} لوحدة {$u})";
            }
        }

        if ($v26Issues !== [] && !isset($decidedRules['V-26'])) {
            $addFinding(
                'V-26',
                'warning',
                'تفاوت سعر بند عن قائمة أسعار عقد الأمر (' . $priceYear . ')',
                'بنود بسعر مختلف عن قائمة سنة العقد: ' . implode('، ', array_slice($v26Issues, 0, 5)) . '. راجع التسعير أو وثّق القرار للقاعدة V-26.',
                6
            );
        }

        // Review of 13e6c32 (H1): exactly one site-answer row + one trench-generated row on the same code is V-39's case
        // (warning, owner decision RN-020) — not a V-27 duplicate. Any other duplicate (two answer rows, two trench rows,
        // a third row of another source) still fires V-27.
        $v39PairCodes = self::siteAnswerTrenchPairCodes($boqItems);
        $dupList = [];
        foreach ($codeOccurrences as $c => $cnt) {
            $cStr = (string)$c;
            if ($cnt > 1 && !isset($v39PairCodes[$cStr])) {
                $dupList[] = "{$cStr} (مكرر {$cnt} مرات)";
            }
        }
        foreach ($catalogIdCodes as $cid => $codesSet) {
            if (count($codesSet) > 1) {
                $dupList[] = 'ازدواج 2021+2026: ' . implode(' + ', array_keys($codesSet));
            }
        }
        if ($dupList !== []) {
            $addFinding('V-27', 'error', 'تكرار بنود أو ازدواج كود 2021 مع 2026 في المقايسة', implode(' · ', $dupList), 12);
        }

        if ($v28Issues !== []) {
            $addFinding('V-28', 'error', 'كميات غير صحيحة لوحدات عددية (EA/KIT)', implode(' · ', $v28Issues), 10);
        }

        // V-29: حزم البنود المتلازمة (معدة ← قاعدة + تأريض · نهاية MV ← اختبارات · حفر إسفلتي ← سفلتة + تصريح)
        $v29Missing = [];
        $hasStationOrRmu = false;
        $hasBase = false;
        $hasEarthing = false;
        foreach (array_keys($boqQtyByCode) as $bcKey) {
            $bc = (string)$bcKey;
            // معدات أرضية حسب سنة العقد: وحدة حلقات RMU أو محطة وحدة (المصدر: كتالوج العقد)
            $equipCodes = $priceYear === 2021
                ? ['309020101', '309020203', '309020204']
                : ['308020101', '308020203', '308020204'];
            $baseCodes = $priceYear === 2021
                ? ['308020101', '308020105', '308020106']
                : ['307020101', '307020105', '307020106'];
            if (in_array($bc, $equipCodes, true)) {
                $hasStationOrRmu = true;
            }
            if (in_array($bc, $baseCodes, true)) {
                $hasBase = true;
            }
            if (in_array($bc, ['309020001', '310020001', '507000001'], true)) {
                $hasEarthing = true;
            }
        }
        if ($hasStationOrRmu && !$hasEarthing) {
            $v29Missing[] = 'محطة/RMU بدون بند تأريض (309020001 / 310020001)';
        }
        // 3-core MV terminations only: the short 1-core cable with elbows / straight terminations (305020405) carries no
        // VLF / PD (M2, docs/supplementary_rules_derivation_2026-12-09.md §5 — 242139214)
        $mvTermsPresent = (($boqQtyByCode['305020401'] ?? 0) + ($boqQtyByCode['305020402'] ?? 0)) > 0;
        $mvTestsPresent = (($boqQtyByCode['311000016'] ?? 0) + ($boqQtyByCode['310000020'] ?? 0) + ($boqQtyByCode['311000018'] ?? 0) + ($boqQtyByCode['310000023'] ?? 0)) > 0;
        if ($mvTermsPresent && !$mvTestsPresent) {
            $xTests = array_values(array_intersect(['311000016', '310000020', '311000018', '310000023'], array_keys($this->excludedCodes)));
            $v29Missing[] = 'نهايات جهد متوسط بدون اختبارات VLF/PD محسوبة'
                . ($xTests !== [] ? ' (اختبار موجود بس برّه الإجمالي: ' . implode(' / ', $xTests) . ' — مضاف من غير شهادة)' : '');
        }
        if ($asphaltTrenchM > 0 && ($boqQtyByCode['306010001'] ?? 0.0) <= 0) {
            $v29Missing[] = 'حفر إسفلتي بدون بند إعادة سفلتة (306010001)';
        }
        if ($v29Missing !== []) {
            $addFinding('V-29', 'warning', 'بنود متلازمة ناقصة (حزم S-03)', implode(' · ', $v29Missing), 5);
        }

        // D-18 (review M-C, HORUS asbuilt_calc.py / segments_table.py): an asphalt segment whose street class has no source
        // (no «N M» width mark, no class note on the drawing, no user choice) — its milling (R-07) is not computed; a blocker
        $d18 = [];
        // review L11: the employee text names the segment by its place in the excavation table and its length — no row id,
        // document number or rule code (those stay in the trench row itself)
        foreach ($trenchRows as $tr) {
            if (TrenchCalcEngine::streetClassPending($tr)) {
                $tbl = preg_match('/حفرية ([\d.]+)م/u', (string)($tr['notes'] ?? ''), $tb) === 1 ? " — في جدول الكروكي «حفرية {$tb[1]}م»" : '';
                $d18[] = 'حدد نوع الشارع لل' . self::d18SegmentText($allTrenchRows, (int)($tr['id'] ?? 0)) . ' (' . rtrim(rtrim(number_format((float)$tr['length_m'], 2, '.', ''), '0'), '.') . " م أسفلت{$tbl}) — "
                    . self::d18Choices();
            }
        }
        if ($d18 !== []) {
            // batch 29 b-2 (coordinator on the owner's delegation 2026-12-10, CONFLICTS_LEDGER L-04): NO default class — one
            // request per segment, kind (c): a human input whose source is the order's own sketch / drawing
            $addFinding('D-18', 'error', 'مطلوب منك: نوع الشارع لكل مقطع أسفلت (المصدر: كروكي/رسم الأمر)',
                implode(' · ', $d18) . '. المصدر: كروكي/رسم الأمر نفسه — مفيش «N M» ولا ملاحظة تصنيف عليه، فالنظام ما بيخمّنش نوع. '
                . 'الكشط مش محسوب لحد ما تختار من إطار الحفريات؛ الحفر وإعادة السفلتة محسوبين.', 10);
        }

        // T-06 (R-11) ملاحظة ظاهرة — ق-ط (docs/owner_questions_from_refs_2026-12-09.md): نموذج حساب الكميات الرسمي للعقدين
        // (T21 / T26: J9 وBO9 وBQ9) بيحسب إعادة البلاط والبردورات على صف البلاط اللي تربته «باستخدام نواتج الحفريه» بس.
        // الصف اللي تربته غير كده ما بيتحسبش عليه بلاط ولا بردورات — وده بيظهر هنا عشان «لا يتغير رقم بصمت» (HORUS ADR-059 §4).
        $t06Rows = [];
        foreach ($trenchRows as $tr) {
            if (TrenchCalcEngine::tileSkippedBySoil($tr)) {
                $t06Rows[] = 'صف الحفر ' . (int)($tr['id'] ?? 0) . ' (' . (string)$tr['street_layer'] . ' / ' . (string)$tr['soil_type'] . '، ' . round((float)$tr['length_m'], 2) . ' م، بلاط ' . (string)$tr['tile_type'] . ')';
            }
        }
        if ($t06Rows !== []) {
            $addFinding('T-06', 'info', 'بلاط على تربة مش «باستخدام نواتج الحفريه» — إعادة البلاط والبردورات ما اتحسبتش',
                implode(' · ', $t06Rows) . ' — نموذج حساب الكميات الرسمي (2021 و2026، الخلايا J9 / BO9 / BQ9) بيحسب إعادة البلاط والبردورات 306020012 على صف البلاط اللي تربته «باستخدام نواتج الحفريه» بس (البردورات = عرض الخندق). لو التربة غلط صحّحها في جدول الحفر.', 0);
        }

        // V-30: بنود متنافية حسب سنة العقد ونوع الأمر (يمنع الاعتماد)
        $v30Errors = [];
        if ($priceYear === 2021 && ($boqQtyByCode['306010005'] ?? 0.0) > 0) {
            $v30Errors[] = 'البند 306010005 (كشط مصان 2026) محظور على عقد 2021 — استبدله بالبند 306010004';
        }
        if ($priceYear === 2026 && ($boqQtyByCode['306020008'] ?? 0.0) > 0) {
            $v30Errors[] = 'البند 306020008 (إعادة ممرات 2021 فقط) غير سارٍ على عقد 2026';
        }
        if (in_array($woType, ['401', '801'], true) && ($boqQtyByCode['304010101'] ?? 0.0) > 0) {
            $v30Errors[] = "البند 304010101 (تمديد جهد منخفض) لا يُفوتر في أوامر العدادات ({$woType}) حسب الدليل الإرشادي §6";
        }
        if ($v30Errors !== []) {
            $addFinding('V-30', 'error', 'بنود متنافية مع عقد الأمر أو نوعه', implode(' · ', $v30Errors), 15);
        }

        // V-31 (المرتجع المتوقع = المصروف/المخطط − المنفذ): اتشالت بقرار المالك 2026-12-09 — فرق أعمدة المواد بيظهر بس
        // كإشارة + / − في عمود الفارق (VAR)، مش ملاحظة ولا مانع. $sapMatUnreturned لسه بيتحسب (مش بيطلع ملاحظة).
        // V-32: نسبة الاستشاري إلى المقاول مقابل المتوسط التاريخي لنوع الأمر (type_stats)
        $cTot = (float)($order['contractor_total'] ?? 0);
        $sTot = (float)($order['consultant_total'] ?? 0);
        if ($woType !== '' && $cTot > 0 && $sTot > 0) {
            $tsStmt = $this->pdo->prepare("
                SELECT AVG(consultant_ratio_avg) AS avg_ratio, MAX(sample_orders) AS samples
                FROM type_stats
                WHERE wo_type = :wt AND consultant_ratio_avg IS NOT NULL AND sample_orders >= 5
            ");
            $tsStmt->execute([':wt' => $woType]);
            $tsRow = $tsStmt->fetch();
            if (is_array($tsRow) && $tsRow['avg_ratio'] !== null && (int)$tsRow['samples'] >= 5) {
                $histRatio = (float)$tsRow['avg_ratio'];
                $curRatio = $sTot / $cTot;
                if ($histRatio > 0 && abs($curRatio - $histRatio) / $histRatio > 0.50) {
                    $addFinding(
                        'V-32',
                        'warning',
                        'نسبة الاستشاري خارج النطاق التاريخي لنوع الأمر',
                        sprintf('نسبة الاستشاري الحالية %.1f%% مقابل المتوسط التاريخي للنوع %s (%.1f%% من %d أمراً).', $curRatio * 100, $woType, $histRatio * 100, (int)$tsRow['samples']),
                        3
                    );
                }
            }
        }

        // V-36 / V-37 (master plan Phase 1/2): BOQ contractor total vs the أولاب (OLAP) labor cost of the SAME job
        // (key number + type + contract). For an open order the OLAP figure is an estimate → info-level warning only
        // when far off; thresholds are configurable in the rule registry (defaults 0.5× / 3×, tuned by the Phase-2 exam).
        // Silent until the OLAP staging tables exist (migration 007).
        $olapJob = OlapReportImporter::pickJob($order, (new OlapReportImporter($this->pdo))->findStaged((string)($order['wo_number'] ?? '')));
        $olapLabor = $olapJob !== null && $olapJob['labor_cost'] !== null ? (float)$olapJob['labor_cost'] : 0.0;
        $boqTotal = (float)($order['contractor_total'] ?? 0);
        if ($olapLabor > 0 && $boqTotal > 0) {
            $registry = new RuleRegistry($this->pdo);
            $lowX = $registry->getTolerance('V-36', 0.5);
            $highX = $registry->getTolerance('V-37', 3.0);
            $ratio = $boqTotal / $olapLabor;
            $finished = str_contains((string)($olapJob['wo_status'] ?? ''), 'منته');
            $basis = $finished ? 'مبلغ شهادة الإنجاز المعتمد في أولاب' : 'تكلفة العمالة التقديرية في أولاب';
            if ($ratio < $lowX) {
                $addFinding('V-36', 'warning', 'إجمالي المقايسة أقل بكثير من تكلفة العمالة في أولاب',
                    sprintf('إجمالي المقايسة %s = %.2f× من %s (%s) — الحد الأدنى %.2f×. راجع البنود الناقصة.', number_format($boqTotal, 2), $ratio, $basis, number_format($olapLabor, 2), $lowX), 3);
            } elseif ($ratio > $highX) {
                $addFinding('V-37', 'warning', 'إجمالي المقايسة أكبر بكثير من تكلفة العمالة في أولاب',
                    sprintf('إجمالي المقايسة %s = %.2f× من %s (%s) — الحد الأعلى %.2f×. راجع الكميات المكررة أو الشاذة.', number_format($boqTotal, 2), $ratio, $basis, number_format($olapLabor, 2), $highX), 3);
            }
        }

        // V-33: مستند أساسي مفقود (يمنع التسليم 155 ويُغذّي D-15)
        $v33Missing = [];
        if (!$hasSketch) {
            $v33Missing[] = 'الأزبلت/الكروكي';
        }
        // batch 32 (G2): a SAP disbursement is never a «missing before 155» document — it comes when it comes (board item 5,
        // owner 2026-12-11 «ملف الساب مش بيجي باستمرار»); a missing SAP file is the D-02B information line only (penalty 0).
        // The order's materials come from the UDS balance + the warehouse statement + the take-off (D-02D / row 4 below).
        // batch 22 (owner 2026-12-10, L-10): the Balady excavation permits are not a missing document any more
        // (PERMIT_CHECKS_SILENCED) — code kept for Phase 3; the as-built stays (SAP left V-33 in batch 32 G2)
        if (!self::PERMIT_CHECKS_SILENCED && $asphaltTrenchM > 0 && $permitUnique === 0) {
            $hasPermitDoc = false;
            foreach ($docs as $d) {
                $dn = mb_strtolower((string)($d['original_name'] ?? ''), 'UTF-8');
                if (str_contains($dn, 'تصريح') || str_contains($dn, 'بلدي') || str_contains($dn, 'permit')) {
                    $hasPermitDoc = true;
                    break;
                }
            }
            if (!$hasPermitDoc) {
                $v33Missing[] = 'تصاريح الحفر (بلدي) مع وجود حفر إسفلتي';
            }
        }
        if ($v33Missing !== []) {
            $addFinding(
                'V-33',
                'warning',
                'مستندات أساسية ناقصة قبل التسليم 155',
                'المستندات التالية مطلوبة قبل تسليم نموذج 155: ' . implode('، ', $v33Missing) . '.',
                4
            );
        }

        // V-35: حماية شذوذ الكميات (منع كود مادة/بند داخل حقل الكمية — AC-12) — على بنود المقايسة بس (AG-5): صرفية SAP
        // مش بند مقايسة، وكابل بالمتر (08114004 = 11,932 م) ما يطلعش مانع سقف عددي أبداً
        $v35Issues = [];
        foreach ($boqItems as $bi) {
            $err = CalculationEngine::validateQuantityMagnitude(
                (float)($bi['quantity'] ?? 0),
                (string)($bi['item_code'] ?? ''),
                (string)($bi['unit'] ?? '')
            );
            if ($err !== null) {
                $v35Issues[] = $err;
            }
        }
        if ($v35Issues !== []) {
            $addFinding(
                'V-35',
                'error',
                'شذوذ كميات حرج — كود مادة/بند متسرّب في حقل الكمية (يمنع الاعتماد)',
                implode(' · ', array_slice($v35Issues, 0, 4)),
                25
            );
        }

        // V-38 (RN-015 point 2 — the system catches user mistakes): a site answer or its BOQ row on an item other than
        // the question's code for the order's contract year (e.g. a Q-08 answer stored on the permit code). Source =
        // site_questions × contract year (CatalogRepository::contractPriceYear; unknown year → not checked).
        $v38Issues = $this->siteAnswerCodeIssues($order, $boqItems);
        if ($v38Issues !== []) {
            $addFinding(
                'V-38',
                'warning',
                'إجابة سؤال موقع مسجلة على بند غير بند السؤال لسنة العقد',
                implode(' · ', array_slice($v38Issues, 0, 5)) . '. التصحيح: أعد حفظ الإجابة من «أسئلة الموقع» — الصف بيتنقل لبند السؤال الصحيح تلقائياً (المصدر: جدول أسئلة الموقع + سنة عقد الأمر).',
                3
            );
        }

        // V-39 (review 2026-12-07, warning only): a site answer's BOQ row and a trench-generated row on the same item of
        // the same order — syncSiteAnswerBoqRow never adopts / archives the trench row, so the two quantities are added.
        $v39Issues = self::siteAnswerTrenchOverlapIssues($boqItems);
        if ($v39Issues !== [] && !isset($decidedRules['V-39'])) {
            $addFinding(
                'V-39',
                'warning',
                'إجابة سؤال موقع وصف حفر آلي على نفس البند — الكميتين بيتجمعوا',
                implode(' · ', array_slice($v39Issues, 0, 5)) . '. الكميتين بيتجمعوا في المقايسة (احتمال فوترة مزدوجة). راجع إن الإجابة مش بتعد نفس الكمية اللي في صفوف الحفر.',
                3
            );
        }
    }

    /**
     * First operational stage of the materials settlement (RN-027 بند 2): after SEC planning approves the BOQ modification
     * on UDS (stage 8 «اعتماد التخطيط»), the materials are re-sequenced and the settlement runs with the technical forms
     * (222/155) — LifecycleRepository::OPERATIONAL_STAGES['tech_forms'] (stage 9).
     */
    public const MATERIALS_SETTLEMENT_STAGE = 'tech_forms';

    /**
     * Batch 20: V-11 / D-11 / D-11B compare the order with the Balady permits read from the documents (milling width, asphalt
     * length). Silenced — no finding, nothing blocks 155 — by the owner's standing rule 2026-12-10 «permits out of every
     * calculation, comparison or flag» (memory «permits-out-of-scope»; docs/CONFLICTS_LEDGER.md L-10). The code stays, to be
     * revisited in Phase 3; the D-11 branch that does not read a permit (milling with no utility-request attachment, checklist
     * items 22 / 23) is unchanged.
     * Batch 22 (same decision, L-10): the rest of the permit checks — V-33's «تصاريح الحفر (بلدي)» missing document (the
     * as-built / SAP issue parts stay), D-13's duplicate permits (duplicate files stay) and D-08B (the contract number the
     * permit parser reads from the attachments vs the order's contract; never a source of the contract / price year).
     */
    public const PERMIT_CHECKS_SILENCED = true;

    /** The warnings of the lab certificate read from the page images (the review tab and the preparation summary). */
    public const LAB_CERT_FINDING_CODES = ['D-19A', 'D-19B'];

    /**
     * «راجع» certificate → the lab tests were not written; proven certificate → every lab line of the statement whose
     * quantity differs from the certificate's count (a blank row = 0). No certificate read from a page image = nothing.
     *
     * @param array<int, array<string, mixed>> $ocrResults wo_ocr_results rows of the order
     * @param array<int, array<string, mixed>> $boqItems   the billed lines
     * @return list<array{rule_code:string, title:string, message:string}>
     */
    public static function labCertificateFindings(array $ocrResults, array $boqItems): array
    {
        $lab = OcrService::labCertificateState($ocrResults);
        if ($lab['state'] === 'none') {
            return [];
        }
        $qty = [];
        $name = [];
        foreach ($boqItems as $b) {
            $code = (string)($b['item_code'] ?? '');
            if (in_array($code, PricingService::LAB_CERTIFICATE_CODES, true)) {
                $qty[$code] = ($qty[$code] ?? 0.0) + (float)($b['quantity'] ?? 0);
                $name[$code] = mb_strimwidth(trim((string)($b['description'] ?? '')), 0, 60, '…');
            }
        }
        if ($lab['state'] === 'review') {
            return [['rule_code' => 'D-19A', 'title' => 'شهادة المختبر «راجع»: بنود اختبارات المختبر ما اتكتبتش',
                'message' => 'عدد الاختبارات في شهادة المختبر ما اتأكدش، فما اتكتبتش أي كمية لبنود اختبارات المختبر. «راجع» شهادة المختبر واكتب العدد منها.'
                    . ($qty !== [] ? ' بنود المختبر الموجودة في بيان الأعمال ما اتغيرتش — طابقها على الشهادة.' : '')]];
        }
        $fmt = static fn(float $v): string => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
        $differs = [];
        foreach ($qty as $code => $q) {
            $cert = (float)($lab['items'][$code] ?? 0);
            if (abs($q - $cert) > 0.001) {
                $differs[] = '«' . $name[$code] . '» (' . $code . '): في بيان الأعمال ' . $fmt($q) . '، وفي شهادة المختبر '
                    . ($cert > 0 ? $fmt($cert) : '0 (خانة العدد فاضية)');
            }
        }
        return $differs === [] ? [] : [['rule_code' => 'D-19B', 'title' => 'بنود مختبر مختلفة عن شهادة المختبر',
            'message' => implode(' · ', $differs) . '. البنود ما اتغيرتش — راجعها على الشهادة.']];
    }

    /** The material-balance rules that are information under «المواد» before the settlement stage (RN-027 بند 2). */
    public const MATERIAL_INFO_CODES = ['D-12A', 'D-12B', 'V-31'];

    /**
     * Whether the order is in the materials-settlement stage or later (pure): its operational_stage number (Lifecycle
     * stages 1..12) >= the number of MATERIALS_SETTLEMENT_STAGE. Before that (prep_boq, consultant review, UDS revision,
     * planning approval — or an OLAP header-only / unknown stage) V-31 / D-12A / D-12B are information only.
     *
     * @param array<string, mixed> $order
     */
    public static function materialsSettlementOpen(array $order): bool
    {
        $stages = LifecycleRepository::OPERATIONAL_STAGES;
        $num = $stages[(string)($order['operational_stage'] ?? '')]['num'] ?? null;
        return $num !== null && $num >= $stages[self::MATERIALS_SETTLEMENT_STAGE]['num'];
    }

    /**
     * V-44 lines (pure): the order's trench rows imported from a segment-review file not ready for the engineering review
     * (source_ref ends with HorusReviewImporter::NOT_READY_MARK) and the rows excluded from the calculation
     * (calc_excluded = 1, tier B until the user includes it) — each with its count and total length. [] = nothing to say.
     *
     * @param array<int, array<string, mixed>> $trenchRows ALL the order's trench rows (excluded ones included)
     * @return list<string>
     */
    public static function importedTrenchReviewIssues(array $trenchRows): array
    {
        $notReady = [0, 0.0];
        $excluded = [0, 0.0];
        foreach ($trenchRows as $r) {
            if (HorusReviewImporter::isNotReady(isset($r['source_ref']) ? (string)$r['source_ref'] : null)) {
                $notReady[0]++;
                $notReady[1] += (float)($r['length_m'] ?? 0);
            }
            if (TrenchCalcEngine::isCalcExcluded($r) && !TrenchCalcEngine::isPullRow($r)) { // batch 34: a pull row is out by design
                $excluded[0]++;
                $excluded[1] += (float)($r['length_m'] ?? 0);
            }
        }
        $out = [];
        $m = static fn(float $v): string => rtrim(rtrim(number_format($v, 2, '.', ','), '0'), '.');
        if ($notReady[0] > 0) {
            $out[] = "{$notReady[0]} صف حفر ({$m($notReady[1])} م) من ملف مراجعة مقاطع مش معتمد للمراجعة الهندسية (ready_for_engineering_review=false)";
        }
        if ($excluded[0] > 0) {
            $out[] = "{$excluded[0]} مقطع B ({$m($excluded[1])} م) مش داخل في الحساب (مكرر / مش Confirmed / القارئ شاكك فيه)";
        }
        return $out;
    }

    /**
     * V-46 message (pure, RN-059 §1): how many of the order's trench rows were created before the first git commit
     * (TrenchCalcEngine::preGitRows) — null when none.
     *
     * @param array<int, array<string, mixed>> $trenchRows ALL the order's trench rows
     */
    public static function preGitTrenchIssue(array $trenchRows): ?string
    {
        $old = TrenchCalcEngine::preGitRows($trenchRows);
        if ($old === []) {
            return null;
        }
        $len = rtrim(rtrim(number_format(array_sum(array_map(static fn(array $r): float => (float)($r['length_m'] ?? 0), $old)), 2, '.', ','), '0'), '.');
        return count($old) . ' صف حفر (' . $len . ' م) اتعمل قبل ' . TrenchCalcEngine::PRE_GIT_TRENCH_ROWS_BEFORE
            . ' بكود أقدم من git (خريطة OCR قديمة) — أرقام المقايسة متسابة زي ما هي ومش بيتعاد حسابها. يحتاج إعادة استخراج من المخطط (النسخة الأحدث). المرجع: RN-059 §1';
    }

    /**
     * Hand-edited generated rows of the order against the engine (TrenchCalcEngine::boqSyncPlan `manual`), only when the
     * order has a hand edit (BoqRepository::manualEditedRowIds) — read only.
     *
     * @return list<array<string, mixed>>
     */
    private function manualOverrides(int $workOrderId): array
    {
        $boq = new BoqRepository($this->pdo);
        if ($boq->manualEditedRowIds($workOrderId) === []) {
            // R-04 (owner decision 1, plan B2): a generated trench row a person decided is kept the same way
            $gen = $this->pdo->prepare("SELECT verification_state, source_ref FROM wo_boq_items WHERE work_order_id = :wo AND source = 'rules' AND source_ref LIKE :pfx");
            $gen->execute([':wo' => $workOrderId, ':pfx' => TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF . '%']);
            if (array_filter($gen->fetchAll(PDO::FETCH_ASSOC), [TrenchCalcEngine::class, 'isHumanDecidedBoqRow']) === []) {
                return [];
            }
        }
        return (new TrenchCalcEngine($this->pdo, new CatalogRepository($this->pdo), $boq))->boqSyncPlan($workOrderId)['manual'];
    }

    /**
     * V-47 lines (pure): «code: يدوي Q (سعر P) ← المحرك Q' (سعر P')» for each kept hand-edited row whose engine value differs
     * («متراجع» for a row kept because a person decided it — R-04, owner decision 1 on plan B2). ق-و: a kept row a
     * contract-year change re-coded / re-priced — «code: سنة العقد غيّرت الكود والسعر (old سعر P ← code سعر P')، الكمية …
     * Q اتسابت» — is listed even when its engine value is now the same.
     *
     * @param list<array<string, mixed>> $manual
     * @return list<string>
     */
    public static function manualOverrideIssues(array $manual): array
    {
        $n = static fn($v): string => $v === null ? '—' : rtrim(rtrim(number_format((float)$v, 3, '.', ','), '0'), '.');
        $out = [];
        foreach ($manual as $m) {
            $who = ($m['kept_by'] ?? 'manual') === 'reviewed' ? 'متراجع' : 'يدوي';
            $ry = $m['year_realigned'] ?? null;
            if (is_array($ry)) {
                $out[] = $m['item_code'] . ': سنة العقد غيّرت الكود والسعر (' . $ry['from_code'] . ' سعر ' . $n($ry['from_contractor']) . ' ← '
                    . $m['item_code'] . ' سعر ' . $n($m['contractor']) . ')، الكمية (' . $who . ') ' . $n($m['quantity']) . ' اتسابت'
                    . (!empty($m['differs']) ? ' ← المحرك ' . $n($m['engine_quantity']) . ' (سعر ' . $n($m['engine_contractor']) . ')' : '');
                continue;
            }
            if (empty($m['differs'])) {
                continue;
            }
            $out[] = $m['item_code'] . ': ' . $who . ' ' . $n($m['quantity']) . ' (سعر ' . $n($m['contractor']) . ') ← المحرك ' . $n($m['engine_quantity'])
                . ' (سعر ' . $n($m['engine_contractor']) . ')';
        }
        return $out;
    }

    /**
     * V-42: SAP cable material => laying item (2026 list code). 8113004 is 15KV 3C 70 (UDS materials manual).
     * These maps stay in code while the `material_item_links` table is off (DB-1, SmartSuggestionEngine): a blocking
     * rule does not read a table the owner has not reviewed yet.
     */
    private const V42_CABLE_ITEMS = [
        '8111005' => '304010101', '8111006' => '304010101', '8111007' => '304010102',
        '8113004' => '304010201', '8113005' => '304010203', '8113010' => '304010202', '8114004' => '304010202',
    ];

    /** V-42: laying on supports / bridges, any voltage and size (appendix R388) — covers any underground cable. */
    private const V42_SUPPORT_LAYING = ['304040101', '304040102'];

    /** V-42: LV cable replaced from the transformer to the box / panel (appendix R155) — covers an issued LV cable. */
    private const V42_LV_FEEDER_REPLACE = '204010201';

    /**
     * V-42: cables outside V42_CABLE_ITEMS, read by their SEC description; any one item of the family covers them and
     * the first is the one asked for. Quadruplex is overhead (stringing, UDS; the service cable to a meter box is
     * 505010001 / 505010002, appendix R766-R767), single-core LV has its own two items.
     */
    private const V42_CABLE_FAMILIES = [
        'mv'       => ['label' => 'ج.متوسط', 'items' => ['304010201', '304010202', '304010203', '304010204', '304040101', '304040102']],
        'lv'       => ['label' => 'ج.منخفض', 'items' => ['304010101', '304010102', '304040101', '304040102', '204010201']],
        'lv1'      => ['label' => 'ج.منخفض أحادي', 'items' => ['304010103', '304010104', '304040101', '304040102', '204010201']],
        'overhead' => ['label' => 'مجدول هوائي', 'items' => ['204010101', '204010102', '204010201', '204010202', '505010001', '505010002']],
    ];

    /**
     * V-42: ground equipment => base and installation items (2026 list codes); `replace` = replacement items, each of
     * which covers one issued unit (no new base / installation for it). A fibre pillar's base is billed only when
     * needed (appendix R505 / R525: its installation item already includes the lower part and the fixing concrete).
     */
    private const V42_EQUIPMENT = [
        'pillar_steel'  => ['label' => 'لوحة توزيع فرعية حديد', 'base' => '307010101', 'install' => '308010101', 'earth' => 'pillar', 'replace' => ['308010201']],
        'pillar_fiber'  => ['label' => 'لوحة توزيع فرعية ألياف', 'base' => null,        'install' => '308010102', 'earth' => 'pillar', 'replace' => ['308010201', '308010202', '308010205']],
        'rmu'           => ['label' => 'وحدة حلقية RMU', 'base' => '307020101', 'install' => '308020101', 'earth' => 'ground', 'replace' => ['308020301']],
        'station'       => ['label' => 'محطة وحدة حتى 1000', 'base' => '307020105', 'install' => '308020203', 'earth' => 'ground', 'replace' => ['308020403', '308020404', '308020406']],
        'station_large' => ['label' => 'محطة وحدة أكبر من 1000', 'base' => '307020106', 'install' => '308020204', 'earth' => 'ground', 'replace' => ['308020403', '308020405', '308020406']],
    ];

    /** V-42: any one of the earthing items of the group satisfies it (per site: presence, not quantity). */
    private const V42_EARTHING = [
        'pillar' => ['309010001', '309010002'],
        'ground' => ['309020001', '309020002', '309020004', '309020005'],
    ];

    private const V42_SURVEY = '102000002';

    /** @return array<string, array{ids:list<int>, code_2021:string}> every catalog item V-42 may ask for, by 2026 code */
    private function v42Catalog(): array
    {
        $codes = array_values(self::V42_CABLE_ITEMS);
        foreach (self::V42_EQUIPMENT as $e) {
            array_push($codes, $e['base'], $e['install'], ...$e['replace']);
        }
        foreach (self::V42_CABLE_FAMILIES as $f) {
            array_push($codes, ...$f['items']);
        }
        array_push($codes, self::V42_SURVEY, ...self::V42_EARTHING['pillar'], ...self::V42_EARTHING['ground']);
        $codes = array_values(array_unique(array_filter($codes)));
        $st = $this->pdo->prepare('SELECT id, item_code, code_2021 FROM contract_items WHERE item_code IN (' . implode(',', array_fill(0, count($codes), '?')) . ')');
        $st->execute($codes);
        $out = [];
        foreach ($st->fetchAll() as $c) {
            $k = (string)$c['item_code'];
            $out[$k]['ids'][] = (int)$c['id'];
            $out[$k]['code_2021'] = trim((string)($c['code_2021'] ?? ''));
        }
        return $out;
    }

    /**
     * V-42: a material row read from a screen or typed by hand can carry an Arabic description; the SEC description of
     * its code is used for it (the catalog, stored with the «90» prefix, else the description kept in the links table —
     * the text only, never the link), so equipment is not missed.
     *
     * @param array<int, array<string, mixed>> $materials
     * @return array<int, array<string, mixed>>
     */
    private function v42Materials(array $materials): array
    {
        $st = null;
        $args = 2;
        foreach ($materials as $i => $m) {
            $mc = ltrim(trim((string)($m['material_code'] ?? '')), '0');
            if ($mc === '' || preg_match('#^\s*[A-Za-z]#', (string)($m['description'] ?? '')) === 1) {
                continue;
            }
            if ($st === null) {
                $sql = 'SELECT description FROM sec_materials_catalog WHERE material_code IN (?, ?)';
                // a database before the links table (older migration states) has only the catalog
                if ($this->pdo->query("SHOW TABLES LIKE 'material_item_links'")->fetchColumn() !== false) {
                    $sql .= " UNION ALL SELECT material_desc FROM material_item_links WHERE material_code = ? AND material_desc <> ''";
                    $args = 3;
                }
                $st = $this->pdo->prepare($sql . ' LIMIT 1');
            }
            $st->execute(array_slice([$mc, '90' . $mc, $mc], 0, $args));
            $d = $st->fetchColumn();
            if ($d !== false) {
                $materials[$i]['description'] = (string)$d;
            }
        }
        return $materials;
    }

    /**
     * V-42 (pure). Net quantity is summed per material code over all its rows (issue and return rows), and only a
     * positive total counts. Equipment is read from the SEC catalog description forms («PILLAR,» / «RMU,» / «SRMU,» /
     * «SWGR,… RMU» / «TFMR,U/S»), so a base, a fuse or a CPT set is never counted as a unit. Base and installation are
     * compared by quantity; earthing, survey and cable laying by presence. `key` is the item code of the order's price
     * year, `qty` the missing quantity (units or metres).
     *
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<string, array{ids:list<int>, code_2021:string}> $catalog
     * @param list<string> $notBilledCable material codes (no leading zeros) whose cable laying item the engine does not bill
     *                                     (V-48 as-built missing / V-49 unplanned cable): no laying item is asked for them
     * @return list<array{key:string, qty:float, message:string}>
     */
    public static function missingExecutionItems(array $materials, array $boqItems, array $catalog, int $priceYear, string $woType, array $notBilledCable = []): array
    {
        $yearCode = static fn(string $c): string => $priceYear === 2021 && ($catalog[$c]['code_2021'] ?? '') !== '' ? $catalog[$c]['code_2021'] : $c;
        // a BOQ row is the item when it is linked to its catalog row, or (unlinked) carries its code of the order's year
        $has = static function (string $c) use ($boqItems, $catalog, $yearCode): float {
            $sum = 0.0;
            foreach ($boqItems as $b) {
                $cid = (int)($b['contract_item_id'] ?? 0);
                $same = $cid > 0 ? in_array($cid, $catalog[$c]['ids'] ?? [], true) : trim((string)($b['item_code'] ?? '')) === $yearCode($c);
                $sum += $same ? (float)($b['quantity'] ?? 0) : 0.0;
            }
            return round($sum, 3);
        };
        $n = static fn(float $v): string => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');

        $units = [];   // equipment kind => issued quantity
        $unitMats = []; // equipment kind => material codes
        $cables = [];  // laying item => [material code => quantity]
        $others = [];  // cable family => [material code => quantity]
        $total = [];   // material code => net quantity over all its rows
        $descs = [];   // material code => description (the SEC form when one row has it)
        foreach ($materials as $m) {
            $mc = ltrim(trim((string)($m['material_code'] ?? '')), '0');
            $d = strtoupper(trim((string)($m['description'] ?? '')));
            $total[$mc] = ($total[$mc] ?? 0.0) + (float)($m['net_qty'] ?? 0);
            if (!isset($descs[$mc]) || preg_match('#^[A-Z]#', $descs[$mc]) !== 1) {
                $descs[$mc] = $d;
            }
        }
        foreach ($total as $code => $net) {
            if ($net <= 0.0005) {
                continue;
            }
            $mc = (string)$code;
            $desc = $descs[$code];
            if (in_array($mc, $notBilledCable, true) && (isset(self::V42_CABLE_ITEMS[$mc]) || preg_match('#^CABLE,#', $desc) === 1)) {
                continue;
            }
            if (isset(self::V42_CABLE_ITEMS[$mc])) {
                $item = self::V42_CABLE_ITEMS[$mc];
                $cables[$item][$mc] = $net;
                continue;
            }
            $family = null;
            if (preg_match('#^CABLE,.*QUADRUPLEX#', $desc) === 1) {
                $family = 'overhead';
            } elseif (preg_match('#^CABLE,PWR,15KV#', $desc) === 1) {
                $family = 'mv';
            } elseif (preg_match('#^CABLE,PWR,600V/1KV#', $desc) === 1) {
                $family = preg_match('#,\s*(1C|1CORE)\s*,#', $desc) === 1 ? 'lv1' : 'lv';
            }
            if ($family !== null) {
                $others[$family][$mc] = $net;
                continue;
            }
            $kind = null;
            if (preg_match('#^PILLAR,#', $desc) === 1) {
                $kind = SmartSuggestionEngine::isFiberPillar($desc, $mc) ? 'pillar_fiber' : 'pillar_steel';
            } elseif (preg_match('#^(RMU,|[A-Z]{1,4}RMU,|SWGR,[^,]*RMU\b)#', $desc) === 1) {
                $kind = 'rmu';
            } else {
                // B2 item 5: the one station classifier (an unclassified TRANSFORMER / PACKAGE SUB has no item → no V-42;
                // the engineer answers Q-10C)
                $kind = match (SiteQuestionService::stationKind($desc)) {
                    SiteQuestionService::STATION_UNIT_SMALL => 'station',
                    SiteQuestionService::STATION_UNIT_LARGE => 'station_large',
                    default => null,
                };
            }
            if ($kind !== null) {
                $units[$kind] = ($units[$kind] ?? 0.0) + $net;
                $unitMats[$kind][$mc] = true;
            }
        }

        $out = [];
        $replaceUsed = []; // a replacement item covers one unit only, once across the kinds that share it
        $needEarth = [];
        $surveyFor = 0.0;
        foreach (self::V42_EQUIPMENT as $kind => $e) {
            $issued = $units[$kind] ?? 0.0;
            if ($issued <= 0) {
                continue;
            }
            $new = $issued;
            foreach ($e['replace'] as $r) {
                $take = min($new, max(0.0, $has($r) - ($replaceUsed[$r] ?? 0.0)));
                $replaceUsed[$r] = ($replaceUsed[$r] ?? 0.0) + $take;
                $new -= $take;
            }
            if ($new <= 0.0005) {
                continue;
            }
            $mats = implode('، ', array_map('strval', array_keys($unitMats[$kind])));
            foreach (['base' => 'القاعدة', 'install' => 'التركيب'] as $part => $partLabel) {
                if ($e[$part] === null) {
                    continue;
                }
                $q = $has($e[$part]);
                if ($q + 0.0005 < $new) {
                    $out[] = ['key' => $yearCode($e[$part]), 'qty' => $new - $q, 'message' => "{$e['label']} ({$mats}): المطلوب {$n($new)} وبند {$partLabel} " . $yearCode($e[$part]) . ' فيه ' . $n($q) . '. ضيف البند أو سجّل قرارًا بالسبب.'];
                }
            }
            $needEarth[$e['earth']][$e['label'] . ' ×' . $n($new)] = $new;
            $surveyFor += $new;
        }
        foreach ($needEarth as $group => $labels) {
            $codes = self::V42_EARTHING[$group];
            if (array_sum(array_map($has, $codes)) <= 0) {
                $out[] = ['key' => $yearCode($codes[0]), 'qty' => array_sum($labels), 'message' => implode('، ', array_keys($labels)) . ': مفيش بند تأريض (' . implode(' / ', array_map($yearCode, $codes)) . '). ضيف البند أو سجّل قرارًا بالسبب.'];
            }
        }
        if ($surveyFor > 0 && $has(self::V42_SURVEY) <= 0) {
            $out[] = ['key' => $yearCode(self::V42_SURVEY), 'qty' => $surveyFor, 'message' => 'معدات أرضية متصرفة (' . $n($surveyFor) . ') ومفيش بند الرفع المساحي ' . $yearCode(self::V42_SURVEY) . '. ضيف البند أو سجّل قرارًا بالسبب.'];
        }

        foreach (self::V42_CABLE_ITEMS as $item) {
            if (!isset($cables[$item])) {
                continue;
            }
            $alts = self::V42_SUPPORT_LAYING;
            if (str_starts_with($item, '3040101')) {
                $alts[] = self::V42_LV_FEEDER_REPLACE;
            }
            // meter orders (401 / 801) never bill the LV laying item 304010101 (V-30)
            if (!($item === '304010101' && in_array($woType, ['401', '801'], true)) && array_sum(array_map($has, [$item, ...$alts])) <= 0) {
                $parts = [];
                foreach ($cables[$item] as $mc => $q) {
                    $parts[] = $mc . ' (' . $n((float)$q) . ' م)';
                }
                $out[] = ['key' => $yearCode($item), 'qty' => array_sum($cables[$item]), 'message' => 'كابل مصروف ' . implode('، ', $parts) . ' ومفيش بند تمديده ' . $yearCode($item) . '. ضيف البند أو سجّل قرارًا بالسبب.'];
            }
            unset($cables[$item]); // each laying item once, even when two materials map to it
        }
        foreach (self::V42_CABLE_FAMILIES as $family => $f) {
            $skip = $family === 'lv' && in_array($woType, ['401', '801'], true);
            if (isset($others[$family]) && !$skip && array_sum(array_map($has, $f['items'])) <= 0) {
                $out[] = ['key' => $yearCode($f['items'][0]), 'qty' => array_sum($others[$family]), 'message' => "كابل {$f['label']} مصروف (" . implode('، ', array_map('strval', array_keys($others[$family]))) . ') ومفيش أي بند تمديد له. ضيف البند أو سجّل قرارًا بالسبب.'];
            }
        }
        // one finding per item (a decision is recorded per item)
        $byKey = [];
        foreach ($out as $o) {
            $k = $o['key'];
            $byKey[$k] = isset($byKey[$k]) ? ['key' => $k, 'qty' => $byKey[$k]['qty'] + $o['qty'], 'message' => $byKey[$k]['message'] . ' · ' . $o['message']] : $o;
        }
        return array_values($byKey);
    }

    /**
     * V-45 items: BOQ rows of a 2021 order whose catalog row has no 2021 price — the linked row (contract_item_id), or
     * for an unlinked row (not an external-supplier price) the row its code resolves to for 2021
     * (CatalogRepository::findByCodeForYear) — «code (catalog item_code)». [] = none.
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @return list<string>
     */
    private function missing2021PriceItems(array $boqItems): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn(array $b): int => (int)($b['contract_item_id'] ?? 0), $boqItems))));
        $byId = [];
        if ($ids !== []) {
            foreach ($this->pdo->query('SELECT id, item_code, price_2021 FROM contract_items WHERE id IN (' . implode(',', $ids) . ')')->fetchAll() as $c) {
                $byId[(int)$c['id']] = $c;
            }
        }
        $catalog = new CatalogRepository($this->pdo);
        $out = [];
        foreach ($boqItems as $b) {
            $cid = (int)($b['contract_item_id'] ?? 0);
            $cat = $cid > 0 ? ($byId[$cid] ?? null)
                : ((string)($b['price_source'] ?? '') === 'external_supplier' ? null : $catalog->findByCodeForYear((string)($b['item_code'] ?? ''), 2021));
            if (is_array($cat) && $cat['price_2021'] === null) {
                $code = trim((string)($b['item_code'] ?? ''));
                $out[$code] = $code . ((string)$cat['item_code'] !== $code ? ' (' . $cat['item_code'] . ')' : '');
            }
        }
        return array_values($out);
    }

    /**
     * Codes (upper-cased like V-27's count) whose rows are exactly one site-answer row (source_ref «أسئلة الموقع (Q-xx)»)
     * and one trench-generated row (source_ref starting with TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF) — V-39's case,
     * left out of V-27.
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @return array<string, true>
     */
    public static function siteAnswerTrenchPairCodes(array $boqItems): array
    {
        $byCode = [];
        foreach ($boqItems as $b) {
            $code = strtoupper(trim((string)($b['item_code'] ?? '')));
            $ref = (string)($b['source_ref'] ?? '');
            $kind = preg_match('/^أسئلة الموقع \(([^)]+)\)$/u', $ref) === 1 ? 'answer'
                : (str_starts_with($ref, TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF) ? 'trench' : 'other');
            $byCode[$code][] = $kind;
        }
        $out = [];
        foreach ($byCode as $code => $kinds) {
            sort($kinds);
            if ($kinds === ['answer', 'trench']) {
                $out[(string)$code] = true;
            }
        }
        return $out;
    }

    /**
     * V-39 issues: per item code, the BOQ rows owned by a site answer (source_ref «أسئلة الموقع (Q-xx)») next to rows the
     * trench rules generated (source_ref starting with TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF) — both are billed.
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @return list<string>
     */
    public static function siteAnswerTrenchOverlapIssues(array $boqItems): array
    {
        $answers = [];
        $trench = [];
        foreach ($boqItems as $b) {
            $code = trim((string)($b['item_code'] ?? ''));
            $ref = (string)($b['source_ref'] ?? '');
            if ($code === '') {
                continue;
            }
            if (preg_match('/^أسئلة الموقع \(([^)]+)\)$/u', $ref, $m)) {
                $answers[$code][] = [$m[1], $b];
            } elseif (str_starts_with($ref, TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF)) {
                $trench[$code][] = $b;
            }
        }
        $qty = static fn(mixed $v): string => rtrim(rtrim(number_format((float)$v, 3, '.', ''), '0'), '.');
        $issues = [];
        ksort($answers, SORT_STRING);
        foreach ($answers as $code => $ansRows) {
            if (!isset($trench[$code])) {
                continue;
            }
            $parts = [];
            foreach ($ansRows as [$qk, $a]) {
                $parts[] = "صف إجابة {$qk} #{$a['id']} = " . $qty($a['quantity'] ?? 0);
            }
            foreach ($trench[$code] as $t) {
                $parts[] = "صف الحفر الآلي #{$t['id']} = " . $qty($t['quantity'] ?? 0);
            }
            $issues[] = "البند {$code}: " . implode(' + ', $parts);
        }
        return $issues;
    }

    /**
     * V-38 issues: «yes» answers whose stored item_code differs from the question's code for the order's contract year,
     * and BOQ rows owned by a question (source_ref «أسئلة الموقع (Q-xx)») on another item. Questions not in
     * site_questions (dynamic Q-15) and orders with an unknown contract year are skipped.
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $boqItems
     * @return list<string>
     */
    public function siteAnswerCodeIssues(array $order, array $boqItems): array
    {
        $year = CatalogRepository::contractPriceYear($order);
        if ($year === null) {
            return [];
        }
        $expected = [];
        foreach ($this->pdo->query('SELECT * FROM site_questions')->fetchAll() as $q) {
            $expected[(string)$q['q_id']] = SiteQuestionService::codeForYear($q, $year);
        }
        $issues = [];
        $ansStmt = $this->pdo->prepare("SELECT question_key, item_code FROM wo_site_answers WHERE work_order_id = :wo AND answer = 'yes' AND quantity > 0 ORDER BY question_key");
        $ansStmt->execute([':wo' => (int)$order['id']]);
        foreach ($ansStmt->fetchAll() as $a) {
            $qk = (string)$a['question_key'];
            $want = $expected[$qk] ?? null;
            $got = trim((string)$a['item_code']);
            if ($want !== null && $want !== '' && $got !== $want) {
                $issues[] = "[{$qk}] الإجابة على {$got} — بند السؤال لعقد {$year} = {$want}";
            }
        }
        foreach ($boqItems as $b) {
            if (!preg_match('/^أسئلة الموقع \(([^)]+)\)$/u', (string)($b['source_ref'] ?? ''), $m)) {
                continue;
            }
            $want = $expected[$m[1]] ?? null;
            $got = trim((string)$b['item_code']);
            if ($want !== null && $got !== $want) {
                $issues[] = "[{$m[1]}] صف المقايسة #{$b['id']} على {$got} — " . ($want === '' ? "السؤال ما لوش بند في عقد {$year}" : "بند السؤال لعقد {$year} = {$want}");
            }
        }
        return $issues;
    }
}
