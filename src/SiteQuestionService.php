<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * DB-Backed Site Questions Catalog & Mandatory Pre-Approval Gate (Stage 6 — Spec §5 & AC-09).
 * Principle: "لا يمر بند بالسكوت" — every recurring item not proven by a document becomes
 * an explicit site question (Q-01..Q-15) answered with a quantity or «لا» + actor + timestamp.
 * Approval is strictly blocked whenever any applicable site question remains unanswered.
 */
final class SiteQuestionService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly CatalogRepository $catalogRepo,
        private readonly BoqRepository $boqRepo,
        private readonly AuditLogger $auditLogger
    ) {
    }

    public function ensureSeeded(): void
    {
        $cnt = (int)$this->pdo->query('SELECT COUNT(*) FROM site_questions')->fetchColumn();
        if ($cnt > 0) {
            return;
        }
        $this->seedDefaultQuestions();
    }

    /**
     * Default site questions: [q_id, question_text, item_code_2021, item_code_2026, unit, wo_types, source_hint,
     * default_source, allows_no, sort_order]. An empty code for a year = no contract item in that year's list (the answer
     * is recorded without a BOQ row). Seeded on an empty table; later changes reach existing DBs through migrations (012).
     */
    public const DEFAULT_QUESTIONS = [
        ['Q-01', 'كم تصريح عمل جهد منخفض صدر وأُغلق؟', '309010515', '308010515', 'EA', '401,402,430,441,442,460,467', 'تُعرف من تصاريح العمل المغلقة وعدد عمليات العزل وإطلاق التيار (RN-030)', 'permits', 1, 10],
        ['Q-02', 'كم اختبار «موجات» (VLF) لكابل الجهد المتوسط؟', '311000016', '310000020', 'EA', '430,441,442,450,460,467', 'تُعرف من محاضر الاختبار لا من الكروكي وحده (حسب تعريف المسارات المعتمد)', 'mv_paths', 1, 20],
        ['Q-03', 'كم اختبار العازلية لكابل الجهد المتوسط (Insulation / Megger)؟', '311000017', '310000021', 'EA', '430,441,450,460', 'قد لا يُسجَّل في معاملات المؤسسة إلا بوجود محضر اختبار عازلية معتمد — اختبار كابل الجهد المنخفض له السؤال Q-03B', 'mv_paths', 1, 30],
        // RN-015: LV insulation test — new item in the 2026 contract (sheet «المقارنة» r714 = new; «العقد الموحد» r587 = 120);
        // no 2021 item (2021_عقد الكهرباء.xlsx has MV only, r580) → 2021 code '' = answer recorded without a BOQ row.
        // Shown on every order type (no official type list); blocks approval only when SAP issues LV cable (lv_cable).
        ['Q-03B', 'كم اختبار العازلية لكابل الجهد المنخفض (Insulation / Megger)؟', '', '310000022', 'EA', '*', 'تُعرف من محضر اختبار عازلية كابل الجهد المنخفض — بند جديد في عقد 2026 (310000022)، وما لوش بند في عقد 2021. اختياري، وبيبقى إلزامي لو صرفية SAP فيها كابل جهد منخفض', 'lv_cable', 1, 31],
        ['Q-04', 'كم اختبار «تفريغ جزئي» (Partial Discharge — PD)؟', '311000018', '310000023', 'EA', '430,441,442,450,460,467', 'تُعرف من تقارير PD المطبوعة ويجب مطابقتها مع عدد مسارات الجهد المتوسط', 'mv_paths', 1, 40],
        ['Q-05', 'هل يوجد حفر إسفلتي في شارع مصان (2م / 4م)؟', '306010004', '306010005', 'M2', '402,430,441,442,450,460,467', 'تُعرف من رموز 2M/4M في الكروكي وإثبات طلب الجهة الخدمية (بندا 22 و23)', 'protected_asphalt', 1, 50],
        ['Q-06', 'هل نُفِّذت ماسورة PVC ≤3 بوصة لحماية كابل على جدار؟', '505020002', '505020002', 'M', '401,402,430,441,460,801,802', 'تُعرف من صور الموقع وتقرير التنفيذ اليومي', 'manual', 1, 60],
        ['Q-07', 'هل نُفِّذت نهايات لكابل ثلاثي 15ك.ف ≤185 مم²؟', '305020401', '305020401', 'EA', '430,441,450,460', 'تُعرف من كشف المواد المصروفة وصور النهايات بالتاج', 'mv_le185_terms', 1, 70],
        // RN-015: one question, two options — steel (Q-08) / fiberglass (Q-08B) mini-pillar bases, shown together.
        // Team rules 2026-12-09: the cabinet / RMU / station / earthing questions (Q-08 … Q-12B, not Q-11) apply to the
        // network-extension orders 802 / 804 too — approved 802 packages (mq-cert-verify tests/golden): steel cabinet 8312027
        // = 309010101 + 308010101 + 310010001, GRP cabinet 8312001 = 309010102 + 310010001; 804 242139214: unit substation
        // 309020203 + base 308020105 + earthing 310020001. Existing DBs: migration 056.
        ['Q-08', 'هل نُفِّذت قواعد خرسانية للوحات توزيع فرعية «حديدية»؟', '308010101', '307010101', 'EA', '430,441,450,460,802,804', 'تُعرف من عدد الكبائن الحديدية في الموازنة/صرفية SAP وصور الصبة الخرسانية — كبائن الألياف الزجاجية لها السؤال Q-08B', 'pillars', 1, 80],
        ['Q-08B', 'هل نُفِّذت قواعد خرسانية للوحات توزيع فرعية من «الألياف الزجاجية» (فايبر)؟', '308010102', '307010102', 'EA', '430,441,450,460,802,804', 'تُعرف من نوع الكبينة في صرفية SAP (GLASS / FIBER / GRP) وصور الموقع — الكبائن الحديدية لها السؤال Q-08. اختياري، وبيبقى إلزامي لو صرفية SAP فيها كبينة فايبر', 'pillars_fiber', 1, 81],
        ['Q-09', 'هل تم تركيب RMU / وحدة قياس / مفاتيح تحويل؟', '309020101', '308020101', 'EA', '430,441,450,460,802,804', 'تُعرف من صرفية المواد SAP ومحضر تركيب المحطة', 'rmu', 1, 90],
        ['Q-10', 'هل تم تركيب محطة وحدة ≤1000 ك.ف.أ؟', '309020203', '308020203', 'EA', '430,441,450,460,802,804', 'تُعرف من صرفية المواد SAP ومحضر تسليم المحطة', 'station', 1, 100],
        // B2 item 5 (owner 2026-12-08 «اعتمد السبعة», decision 7): one station classifier (stationKind) — a unit substation
        // above 1000 kVA (1250 / 1500 kVA, 1.25 / 1.5 MVA) has its own item (contract list: 308020204 «تركيب محطة وحدة
        // >1000<=1500ك.ف.أ», 2021 309020204); a «TRANSFORMER / محول / PACKAGE SUB» issue that is not a TFMR,U/S unit
        // substation has NO item until a source names it — the engineer answers what was installed (Q-10C, answer only).
        ['Q-10B', 'هل تم تركيب محطة وحدة أكبر من 1000 حتى 1500 ك.ف.أ؟', '309020204', '308020204', 'EA', '430,441,450,460,802,804', 'تُعرف من صرفية المواد SAP (TFMR,U/S أو UNIT SUB بقدرة 1250/1500 ك.ف.أ = 1.25/1.5MVA) ومحضر تسليم المحطة — المحطات ≤1000 ك.ف.أ لها السؤال Q-10. اختياري، وبيبقى إلزامي لو الصرفية فيها محطة كبيرة', 'station_large', 1, 101],
        ['Q-10C', 'صرفية SAP فيها محول / محطة نوعها مش واضح (TRANSFORMER / محول / PACKAGE SUB): اتركّب في الموقع؟', '', '', 'EA', '*', 'مش محطة وحدة TFMR,U/S ولا محول أرضي معروف المادة — ما لوش بند تعاقدي لحد ما يجي مصدر (قرار المالك 2026-12-08 رقم 7). الإجابة بتتسجل بس، والبند (محطة وحدة / محول أرضي 308020201/202) يتضاف يدوي بعد التأكد. بيبقى إلزامي لو الصرفية فيها المادة دي', 'station_unknown', 1, 102],
        ['Q-11', 'هل تم تمديد كابل مفرد أحادي جهد متوسط ≤185 مم²؟', '304010203', '304010203', 'M', '430,441,450,460', 'تُعرف من الكروكي وصرفية المادة 8113005', 'mv_single', 1, 110],
        // Q-12 / Q-12B (owner 2026-12-07): two contract items — ground equipment (stations / RMU) and distribution panels.
        ['Q-12', 'هل نُفِّذ تأريض لمعدة أرضية (محطة / RMU) وفق SEC-08؟', '310020001', '309020001', 'EA', '430,441,450,460,802,804', 'تُعرف من عدد المحطات ووحدات RMU ونموذج قياس المقاومة SEC-08 (<5 أوم) — تأريض لوحات التوزيع له السؤال Q-12B', 'equipment_total', 1, 120],
        ['Q-12B', 'هل نُفِّذ تأريض للوحة توزيع رئيسية/فرعية؟', '310010001', '309010001', 'EA', '430,441,450,460,802,804', 'تأريض لكل لوحة/كبينة توزيع (وصف العقد: قضيبين لكل لوحة) — العدد من كبائن صرفية SAP أو الكروكي. المحطات ووحدات RMU لها السؤال Q-12. اختياري، وبيبقى إلزامي لو الأمر فيه كبينة', 'panel_earthing', 1, 121],
        ['Q-14', 'هل تم تنفيذ إزاحة/تعديل صندوق عداد أو كبينة؟', '503010001', '503010001', 'EA', '401,402,430,441,460,801,802', 'تُعرف من صور الموقع وتقرير الاستشاري', 'manual', 1, 140],
    ];

    /**
     * default_source values of optional questions (RN-013 «يقلل إدخال» / RN-015): shown on every applicable order but
     * blocking approval only when the order's own evidence points to the item — Q-08B when SAP issues a fiberglass
     * cabinet, Q-03B when SAP issues LV cable, Q-12B when SAP or the sketch shows a distribution cabinet. Without evidence they stay
     * optional (non-blocking).
     */
    public const EVIDENCE_GATED_SOURCES = ['pillars_fiber', 'lv_cable', 'panel_earthing', 'station_large', 'station_unknown'];

    /**
     * default_source values of questions WITHOUT a contract item that still block approval when the order's own evidence
     * points to them (B2 item 5, owner decision 7): an unclassified transformer / package substation in the SAP issue must
     * be answered by the engineer — the answer is recorded only (TrenchCalcEngine::saveSiteAnswer, P0-2 «بدون بند تعاقدي»).
     */
    public const NO_ITEM_EVIDENCE_BLOCKING_SOURCES = ['station_unknown'];

    /**
     * Team rules 2026-12-09 (task 2, migration 056): on the network-extension orders 802 / 804 the equipment questions
     * (cabinet bases, RMU, unit substations, earthing — Q-08 … Q-12B) are shown on every order but block approval only
     * when the order's own evidence points to the equipment (SAP / UDS materials, the sketch counts, or the item already
     * in the BOQ): most 802 / 804 orders (4,081 + 341 in review on the test clone) have no equipment at all, and an
     * always-blocking question on them would stop every approval. On 430 / 441 / 450 / 460 they keep blocking as before.
     */
    public const EQUIPMENT_EVIDENCE_WO_TYPES = ['802', '804'];
    public const EQUIPMENT_SOURCES = ['pillars', 'pillars_fiber', 'rmu', 'station', 'station_large', 'panel_earthing', 'equipment_total'];

    /** stationKind() results */
    public const STATION_UNIT_SMALL = 'unit_small';
    public const STATION_UNIT_LARGE = 'unit_large';
    public const STATION_UNKNOWN = 'unknown';

    /**
     * B2 item 5 — the ONE classifier of a station material (SAP description, upper-case), for the site questions
     * (Q-10 / Q-10B / Q-10C / Q-12), the suggestions (SmartSuggestionEngine::isStationMaterial) and RulesEngine V-42:
     *  - unit_small: a unit substation «TFMR,U/S,…» / «TFMR,UNIT SUB,…» up to 1000 kVA → 308020203 (2021 309020203);
     *  - unit_large: the same above 1000 kVA (SmartSuggestionEngine::isLargeStation: 1250 / 1500 kVA, 1.25 / 1.5 MVA)
     *    → 308020204 (2021 309020204);
     *  - unknown: «TRANSFORMER» / «محول» / «PACKAGE SUB» that is not a unit substation → no item (owner decision 7:
     *    a question to the engineer until a source names the item; the SEC materials catalog has no ground-transformer
     *    form for 308020201/202);
     *  - null: not a station — the other «TFMR» lines of the SEC materials catalog (current transformers CT / CUR, pole
     *    transformers PF / PL, the mounting channel «TFMR MTG») and everything else.
     */
    public static function stationKind(string $descUpper): ?string
    {
        if (preg_match('#\bTFMR,\s*(U/S|UNIT SUB)#', $descUpper) === 1) {
            return SmartSuggestionEngine::isLargeStation($descUpper) ? self::STATION_UNIT_LARGE : self::STATION_UNIT_SMALL;
        }
        if (str_contains($descUpper, 'TRANSFORMER') || str_contains($descUpper, 'PACKAGE SUB') || str_contains($descUpper, 'محول')) {
            return self::STATION_UNKNOWN;
        }
        return null;
    }

    public function seedDefaultQuestions(): int
    {
        $defs = self::DEFAULT_QUESTIONS;

        $ins = $this->pdo->prepare("
            INSERT IGNORE INTO site_questions (
                q_id, question_text, item_code_2021, item_code_2026, unit,
                wo_types, source_hint, default_source, allows_no, sort_order, is_active
            ) VALUES (
                :qid, :txt, :c21, :c26, :unit, :wt, :hint, :dsrc, :ano, :ord, 1
            )
        ");
        $count = 0;
        foreach ($defs as [$qid, $txt, $c21, $c26, $unit, $wt, $hint, $dsrc, $ano, $ord]) {
            $ins->execute([
                ':qid'  => $qid,
                ':txt'  => $txt,
                ':c21'  => $c21,
                ':c26'  => $c26,
                ':unit' => $unit,
                ':wt'   => $wt,
                ':hint' => $hint,
                ':dsrc' => $dsrc,
                ':ano'  => $ano,
                ':ord'  => $ord,
            ]);
            if ($ins->rowCount() > 0) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * The site_questions row of a question id, or NULL (dynamic Q-15 UDS questions are not in the table).
     *
     * @return array<string, mixed>|null
     */
    public function findQuestion(string $qId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM site_questions WHERE q_id = :q LIMIT 1');
        $stmt->execute([':q' => trim($qId)]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * The contract item code of a site_questions row for a price-list year (2021 → item_code_2021, else item_code_2026).
     * No fallback to the other year (RN-015): an empty code = no contract item in that year's list («بدون بند تعاقدي»,
     * P0-2) — e.g. Q-03B (LV insulation test) exists only in the 2026 contract. A 2026 code is never used on a 2021 order.
     *
     * @param array<string, mixed> $question site_questions row
     */
    public static function codeForYear(array $question, int $priceYear): string
    {
        return trim((string)($question[$priceYear === 2021 ? 'item_code_2021' : 'item_code_2026'] ?? ''));
    }

    /**
     * Builds the full list of applicable Site Questions (Q-01..Q-14 + dynamic Q-15 from unexecuted UDS items)
     * enriched with suggested quantities from order documents, materials, trenches & drawing counts,
     * plus saved engineer answers.
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array<string, mixed>> $trenchRows
     * @param array<int, array<string, mixed>> $ocrResults
     * @param array<int, array<string, mixed>> $qtyRows
     * @param array<string, int> $drawingCounts
     * @return list<array{
     *   q_id:string, question_text:string, item_code:string, unit:string, source_hint:string, allows_no:bool,
     *   suggested_qty:?float, suggested_tier:?string, suggested_basis:?string, already_in_boq:bool,
     *   answered:bool, answer:?string, quantity:?float, answered_by:?string, answered_at:?string, is_uds_dynamic:bool,
     *   has_contract_item:bool, blocking:bool, year_unknown:bool, evidence:?string, pending_year:bool,
     *   package_evidence:?string
     * }> Canonical site-question shape consumed by templates (keys are q_id / suggested_basis / source_hint).
     * The item code comes from the contract's year only (CatalogRepository::contractPriceYear): unknown contract →
     * item_code '' and `year_unknown` (never a 2026 guess); a question with an item in either year then stays blocking,
     * and a «yes» answer to it keeps blocking approval (`pending_year`) until the contract year is known.
     */
    public function listForOrder(
        array $order,
        array $boqItems,
        array $materials,
        array $trenchRows,
        array $ocrResults,
        array $qtyRows,
        array $drawingCounts
    ): array {
        $this->ensureSeeded();
        $boqItems = CalculationEngine::countedItems($boqItems); // review M-B: a line out of the totals answers no question
        $orderId = (int)$order['id'];
        $woType = trim((string)($order['wo_type'] ?? ''));
        $priceYear = CatalogRepository::contractPriceYear($order); // NULL = unknown contract → no guessed codes

        // Load saved answers for this order
        $ansStmt = $this->pdo->prepare("
            SELECT a.*, u.name AS user_name
            FROM wo_site_answers a
            LEFT JOIN users u ON u.id = a.answered_by
            WHERE a.work_order_id = :wo
        ");
        $ansStmt->execute([':wo' => $orderId]);
        $savedAnswers = [];
        foreach ($ansStmt->fetchAll() as $row) {
            $savedAnswers[(string)$row['question_key']] = $row;
        }

        // Precompute evidence signals from order documents / SAP / trenches / drawing counts
        $boqCodes = [];
        foreach ($boqItems as $b) {
            $bc = strtoupper(trim((string)$b['item_code']));
            $boqCodes[$bc] = ($boqCodes[$bc] ?? 0.0) + (float)$b['quantity'];
        }

        // Q-01 (308010515 / 309010515): the Balady excavation permits read from the documents («PERMITS: unique=») are
        // counted in no suggestion since batch 20 (owner 2026-12-10, memory «permits-out-of-scope»; docs/CONFLICTS_LEDGER.md
        // L-09) — the quantity = the isolation / energising operations (RN-030 02:08)

        $pillarsMat = 0.0;
        $pillarsFiberMat = 0.0;
        $rmuMat = 0.0;
        $stationMat = 0.0;      // unit substations ≤1000 kVA (Q-10)
        $stationLargeMat = 0.0; // unit substations >1000 ≤1500 kVA (Q-10B)
        $stationUnknown = [];   // material code => net qty of unclassified transformers / package substations (Q-10C)
        $mvSingleM = 0.0;
        $lvCableM = 0.0;
        foreach (ExcelParserService::withPlannedEstimate($materials) as $m) { // م-5
            $mc = ltrim(strtoupper(trim((string)($m['material_code'] ?? ''))), '0');
            $desc = strtoupper((string)($m['description'] ?? ''));
            $net = (float)($m['net_qty'] ?? 0);
            if ($net <= 0) {
                continue;
            }
            if (SmartSuggestionEngine::isPillarMaterial($desc)) { // batch 33: the one cabinet test (S-01 / S-04 / Q-08)
                $pillarsMat += $net;
                if (SmartSuggestionEngine::isFiberPillar($desc, $mc)) {
                    $pillarsFiberMat += $net;
                }
            }
            if (SmartSuggestionEngine::isRmuMaterial($desc)) {
                $rmuMat += $net;
            }
            switch (self::stationKind($desc)) { // B2 item 5: the one station classifier
                case self::STATION_UNIT_SMALL:
                    $stationMat += $net;
                    break;
                case self::STATION_UNIT_LARGE:
                    $stationLargeMat += $net;
                    break;
                case self::STATION_UNKNOWN:
                    $stationUnknown[$mc] = ($stationUnknown[$mc] ?? 0.0) + $net;
                    break;
            }
            if ($mc === '8113005') {
                $mvSingleM += $net;
            }
            if (SmartSuggestionEngine::isLvCableMaterial($mc, $desc)) {
                $lvCableM += $net;
            }
        }

        // the package «قائمة المواد» ($ocrResults) as additional evidence for the equipment questions — never the BOQ; the
        // SAP / UDS rows win per equipment kind; an approved order is left as it is
        $packageEquipment = (string)($order['status'] ?? '') === 'approved' ? [] : $this->packageListEquipment($ocrResults, $order, $materials);

        $protAsphaltArea = 0.0;
        foreach ($trenchRows as $tr) {
            if ((string)($tr['street_layer'] ?? '') === 'إسفلتي مصان' && (float)($tr['protected_width'] ?? 0) > 1.0) {
                $protAsphaltArea += ((float)$tr['protected_width'] - 0.6) * (float)($tr['length_m'] ?? 0);
            }
        }

        // M2 (docs/supplementary_rules_derivation_2026-12-09.md §5): the tested MV paths come from the drawing (K-07) only —
        // floor(terminations / 2) fitted 0 of 4 approved / signed orders, so it no longer suggests a count
        $mvPaths = (int)($drawingCounts['mv_tests_count'] ?? 0);
        $mv3Core = (($boqCodes['304010201'] ?? 0.0) + ($boqCodes['304010202'] ?? 0.0)) > 0;
        // D1 / RN-019: Q-06 (wall PVC duct 505020002) = new boxes + relocated boxes + loops (SmartSuggestionEngine::wallDuctExpected)
        $wallDuct = SmartSuggestionEngine::wallDuctExpected($boqCodes);
        $pillarsTotal = max((float)($drawingCounts['pillars_count'] ?? 0), $pillarsMat);
        // RN-015 (Q-08 steel / Q-08B fiberglass): the sketch count does not tell the cabinet type → it goes to steel
        // (the owner's default) only while SAP shows no fiberglass cabinet; SAP fiberglass cabinets go to Q-08B.
        $pillarsSteel = $pillarsFiberMat > 0 ? $pillarsMat - $pillarsFiberMat : $pillarsTotal;
        // one ground-equipment earthing covers the equipment standing in one place (309020001: «equipment or equipments inside
        // inset/room»; owner 2026-12-07: 9 for 9 RMUs + 9 transformers) = the larger count, never the sum.
        // Distribution cabinets are earthed under their own item (Q-12B)
        // (stations = unit substations of both sizes; an unclassified transformer is not counted until the engineer answers Q-10C)
        $equipTotal = max($rmuMat, $stationMat + $stationLargeMat);
        $stationUnknownQty = array_sum($stationUnknown);

        $allQs = $this->pdo->query('SELECT * FROM site_questions WHERE is_active = 1 ORDER BY sort_order ASC, id ASC')->fetchAll();
        $result = [];
        // a line removed from this order does not come back (owner 2026-12-08, the rule of suggestions/apply): an unanswered
        // question whose item a person removed from the order is not asked again — the catalog add stays open.
        // Before decision D5 this held on 74 only because the deleted sketch's permit count answered Q-01 (309010515).
        // Third review of p1 (MEDIUM 1): only a person's removal counts (the owner's 021 / 028 removals on 74 included);
        // a system archive (072 Phase 1 re-derive, 018 / 024 reverts of test adds) does not hide a question — e.g. #4 Q-02.
        // A returned question is a question only: nothing is added to the BOQ until a person answers it.
        $removedCodes = $orderId > 0 ? $this->boqRepo->rejectedSuggestionCodes($orderId, true) : [];

        foreach ($allQs as $q) {
            $wtSpec = trim((string)$q['wo_types']);
            if ($wtSpec !== '*' && $woType !== '' && $woType !== 'غير محدد') {
                $allowed = array_map('trim', explode(',', $wtSpec));
                if (!in_array($woType, $allowed, true)) {
                    continue;
                }
            }

            $qid = (string)$q['q_id'];
            $itemCode = $priceYear !== null ? self::codeForYear($q, $priceYear) : '';
            if ($itemCode !== '' && !isset($savedAnswers[$qid]) && isset($removedCodes[BoqRepository::normCode($itemCode)])) {
                continue;
            }
            // has an item: in the contract's year; year unknown → in either year (stays blocking, never guessed)
            $hasItem = $priceYear !== null ? $itemCode !== ''
                : (trim((string)$q['item_code_2021']) !== '' || trim((string)$q['item_code_2026']) !== '');
            $evidence = null;

            $suggestedQty = null;
            $suggestedTier = null;
            $suggestedBasis = '';

            switch ((string)$q['default_source']) {
                case 'permits':
                    // batch 20: never the count of Balady permits (owner 2026-12-10, L-09). No suggested number here: the
                    // quantity = the isolation / energising operations (RN-030 02:08); the engine's S-07 / P1 card is a guidance
                    $suggestedBasis = 'الكمية = عدد عمليات العزل وإطلاق التيار (RN-030) — مش من عدد تصاريح بلدي';
                    break;
                case 'mv_paths':
                    if ($mvPaths > 0) {
                        $suggestedQty = (float)$mvPaths;
                        $suggestedTier = 'B';
                        $suggestedBasis = "محسوب من مسارات الجهد المتوسط ({$mvPaths} مسار)";
                    } elseif ($mv3Core) {
                        $suggestedBasis = SmartSuggestionEngine::MV_PATHS_QUESTION . ' — الأمر فيه كابل متوسط ثلاثي القلب ومفيش عدد مسارات من الكروكي (M2: مش من الطول ولا من النهايات)';
                    }
                    break;
                case 'protected_asphalt':
                    if ($protAsphaltArea > 0) {
                        $suggestedQty = round($protAsphaltArea, 2);
                        $suggestedTier = 'A';
                        $suggestedBasis = 'مشتق من صفوف الشوارع المصانة بالحفريات';
                    }
                    break;
                case 'pillars':
                    if ($pillarsSteel > 0) {
                        $suggestedQty = $pillarsSteel;
                        $suggestedTier = 'B';
                        $suggestedBasis = $pillarsFiberMat > 0
                            ? "من الكبائن غير الفايبر في صرفية SAP ({$pillarsSteel})"
                            : "من عدد الكبائن بالكروكي/الموازنة ({$pillarsSteel})";
                    }
                    break;
                case 'pillars_fiber':
                    // tier C (never bulk-accepted): a fibreglass cabinet's installation item includes its lower part
                    // (appendix R505 / R525) — a separate base is billed only when one was built (approved 802 252087748:
                    // GRP cabinet 8312001 without a base); the question stays evidence-gated, the engineer answers it
                    if ($pillarsFiberMat > 0) {
                        $suggestedQty = $pillarsFiberMat;
                        $suggestedTier = 'C';
                        $suggestedBasis = "من كبائن الألياف الزجاجية في صرفية SAP ({$pillarsFiberMat}) — القاعدة بتتحسب بس لو اتعملت (تركيب الكبينة شامل الجزء السفلي)";
                    }
                    break;
                case 'rmu':
                    if ($rmuMat > 0) {
                        $suggestedQty = $rmuMat;
                        $suggestedTier = 'B';
                        $suggestedBasis = "من صرفية المواد SAP ({$rmuMat} وحدة RMU)";
                    }
                    break;
                case 'station':
                    if ($stationMat > 0) {
                        $suggestedQty = $stationMat;
                        $suggestedTier = 'B';
                        $suggestedBasis = "من صرفية المواد SAP ({$stationMat} محطة وحدة ≤1000 ك.ف.أ)";
                    }
                    break;
                case 'station_large':
                    if ($stationLargeMat > 0) {
                        $suggestedQty = $stationLargeMat;
                        $suggestedTier = 'B';
                        $suggestedBasis = "من صرفية المواد SAP ({$stationLargeMat} محطة وحدة >1000 ك.ف.أ)";
                        $evidence = "صرفية SAP فيها {$stationLargeMat} محطة وحدة أكبر من 1000 ك.ف.أ";
                    }
                    break;
                case 'station_unknown':
                    // tier C: the quantity is the issue, not what was installed — never auto-accepted
                    if ($stationUnknownQty > 0) {
                        $suggestedQty = $stationUnknownQty;
                        $suggestedTier = 'C';
                        $mats = [];
                        foreach ($stationUnknown as $uMc => $uNet) {
                            $mats[] = $uMc . ' ×' . $uNet;
                        }
                        $suggestedBasis = 'مادة محول/محطة مش متصنفة في صرفية SAP (' . implode('، ', $mats) . ') — من غير بند لحد ما يجي مصدر';
                        $evidence = 'صرفية SAP فيها محول/محطة نوعها مش واضح: ' . implode('، ', $mats);
                    }
                    break;
                case 'mv_single':
                    if ($mvSingleM > 0) {
                        $suggestedQty = $mvSingleM;
                        $suggestedTier = 'B';
                        $suggestedBasis = "من صرفية المادة 8113005 ({$mvSingleM}م)";
                    }
                    break;
                case 'panel_earthing': // one earthing per cabinet (owner 2026-12-07; the item is priced per panel)
                    if ($pillarsTotal > 0) {
                        $suggestedQty = $pillarsTotal;
                        $suggestedTier = 'B';
                        $suggestedBasis = "تأريض لكل لوحة/كبينة توزيع ({$pillarsTotal})";
                    }
                    break;
                case 'equipment_total':
                    if ($equipTotal > 0) {
                        $suggestedQty = $equipTotal;
                        $suggestedTier = 'B';
                        $suggestedBasis = "المحطات ووحدات RMU في صرفية SAP ({$equipTotal})";
                    }
                    break;
                case 'lv_cable':
                    // evidence only (no test count can be derived from the cable length)
                    if ($lvCableM > 0) {
                        $evidence = "صرفية SAP فيها كابل جهد منخفض ({$lvCableM}م)";
                    }
                    break;
            }
            if ($qid === 'Q-06' && $suggestedQty === null && $wallDuct !== null) {
                $suggestedQty = $wallDuct['qty'];
                $suggestedTier = $wallDuct['status'] === 'مقترحة' ? 'B' : 'C';
                $suggestedBasis = '[D1 · ' . $wallDuct['status'] . '] ' . $wallDuct['formula'];
            }
            if ((string)$q['default_source'] === 'pillars_fiber' && $pillarsFiberMat > 0) {
                $evidence = "صرفية SAP فيها {$pillarsFiberMat} كبينة ألياف زجاجية";
            }
            if ((string)$q['default_source'] === 'panel_earthing' && $pillarsTotal > 0) {
                $evidence = "الأمر فيه {$pillarsTotal} لوحة/كبينة توزيع (صرفية SAP / الكروكي)";
            }
            // package list: only where the question has nothing from SAP, the sketch or the BOQ. Evidence text only, never a
            // suggested quantity (the listed «المنفذ» can differ from what the approved statement bills): the engineer types it
            $packageEvidence = null;
            $fromList = $packageEquipment[(string)$q['default_source']] ?? null;
            if ($fromList !== null && $evidence === null && $suggestedQty === null && ($boqCodes[$itemCode] ?? 0) <= 0) {
                $packageEvidence = $evidence = $suggestedBasis = $fromList;
            }
            $gated = in_array((string)$q['default_source'], self::EVIDENCE_GATED_SOURCES, true);
            if (in_array($woType, self::EQUIPMENT_EVIDENCE_WO_TYPES, true) && in_array((string)$q['default_source'], self::EQUIPMENT_SOURCES, true)) {
                $gated = true;
                if ($evidence === null && $suggestedQty !== null && (float)$suggestedQty > 0) {
                    $evidence = $suggestedBasis;
                } elseif ($evidence === null && ($boqCodes[$itemCode] ?? 0) > 0) {
                    $evidence = "البند {$itemCode} موجود في بيان الأعمال ({$boqCodes[$itemCode]})";
                }
            }

            $saved = $savedAnswers[$qid] ?? null;
            $blocking = ($hasItem && (!$gated || $evidence !== null))
                || (in_array((string)$q['default_source'], self::NO_ITEM_EVIDENCE_BLOCKING_SOURCES, true) && $evidence !== null);
            // If item is already present in BOQ and not yet answered, treat as suggested from BOQ
            $alreadyInBoq = isset($boqCodes[$itemCode]) && $boqCodes[$itemCode] > 0;
            if ($alreadyInBoq && $suggestedQty === null) {
                $suggestedQty = $boqCodes[$itemCode];
                $suggestedTier = 'A';
                $suggestedBasis = "مدرج بالفعل في بيان الأعمال ({$boqCodes[$itemCode]})";
            }

            $result[] = [
                'q_id'            => $qid,
                'question_text'   => (string)$q['question_text'],
                'item_code'       => $itemCode,
                'unit'            => (string)$q['unit'],
                'source_hint'     => (string)$q['source_hint'],
                'allows_no'       => (bool)$q['allows_no'],
                'suggested_qty'   => $suggestedQty,
                'suggested_tier'  => $suggestedTier,
                'suggested_basis' => $suggestedBasis,
                'already_in_boq'  => $alreadyInBoq,
                'answered'        => $saved !== null,
                'answer'          => $saved !== null ? (string)$saved['answer'] : null,
                'quantity'        => $saved !== null ? (float)$saved['quantity'] : null,
                'answered_by'     => $saved !== null ? (string)($saved['user_name'] ?? 'مستخدم') : null,
                'answered_at'     => $saved !== null ? (string)($saved['answered_at'] ?? $saved['created_at'] ?? '') : null,
                'is_uds_dynamic'  => false,
                // P0-2: a question with no contract item («بدون بند تعاقدي») is informational and never blocks approval;
                // evidence-gated questions (Q-03B / Q-08B) block only with evidence from the order's SAP issue
                'has_contract_item' => $hasItem,
                'blocking'        => $blocking,
                'year_unknown'    => $priceYear === null,
                'evidence'        => $evidence,
                'package_evidence' => $packageEvidence, // the screen shows it (the engineer checks the printed row)
                // «yes» on a question with an item while the contract year is unknown: no BOQ row yet → still blocking
                'pending_year'    => $priceYear === null && $hasItem && $saved !== null && (string)$saved['answer'] === 'yes' && (float)$saved['quantity'] > 0,
            ];
        }

        // Dynamic Q-15 (S-08 / D-16): every unexecuted UDS item becomes an explicit «هل نُفِّذ؟» site question!
        foreach ($qtyRows as $qr) {
            if (!str_starts_with((string)($qr['notes'] ?? ''), '[UDS]')) {
                continue;
            }
            $uCode = strtoupper(trim((string)$qr['item_code']));
            if ($uCode === '' || isset($boqCodes[$uCode])) {
                continue;
            }
            $qid = 'Q-15-' . $uCode;
            $saved = $savedAnswers[$qid] ?? null;
            $uDesc = Helpers::strSub((string)($qr['description'] ?? $uCode), 0, 120);
            $uQty = round((float)($qr['calc_qty'] ?? 0), 3);

            $result[] = [
                'q_id'            => $qid,
                'question_text'   => "هل نُفِّذ بند مقايسة UDS التقديرية ({$uCode} — {$uDesc})؟",
                'item_code'       => $uCode,
                'unit'            => (string)($qr['unit'] ?? 'EA'),
                'source_hint'     => 'بند وارد في مقايسة UDS التقديرية (D-16 / S-08) وغير مدرج حالياً في بيان الأعمال',
                'allows_no'       => true,
                'suggested_qty'   => $uQty > 0 ? $uQty : null,
                'suggested_tier'  => 'C',
                'suggested_basis' => "الكمية التقديرية في مقايسة UDS = {$uQty}",
                'already_in_boq'  => false,
                'answered'        => $saved !== null,
                'answer'          => $saved !== null ? (string)$saved['answer'] : null,
                'quantity'        => $saved !== null ? (float)$saved['quantity'] : null,
                'answered_by'     => $saved !== null ? (string)($saved['user_name'] ?? 'مستخدم') : null,
                'answered_at'     => $saved !== null ? (string)($saved['answered_at'] ?? $saved['created_at'] ?? '') : null,
                'is_uds_dynamic'  => true,
                'has_contract_item' => true,
                'blocking'        => true,
                'year_unknown'    => $priceYear === null,
                'evidence'        => null,
                'package_evidence' => null,
                'pending_year'    => false,
            ];
        }

        return $result;
    }

    /**
     * The equipment the package «قائمة المواد» shows, by question default_source (PackageMaterialList, the descriptions of
     * the materials catalog) — the evidence TEXT only, never a quantity. A material counts when its «المنفذ» is > 0 (the
     * text says the figure), or could not be confirmed (not read / two different figures: the text says so). «المنفذ» = 0
     * (in every copy) gives nothing; «المخطط» is not used. A cabinet is a «PILLAR,…» material (the V-42 prefix) or a known fiberglass code:
     * the pillar base / lock materials that also say «PILLAR» are not cabinets.
     *
     * @param array<int, array<string, mixed>> $ocrResults
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $materials the caller's material rows (screen or gate)
     * @return array<string, string> default_source => evidence text; empty without a readable list
     */
    private function packageListEquipment(array $ocrResults, array $order, array $materials): array
    {
        $list = PackageMaterialList::fromOcrResults($ocrResults);
        if (!$list['found']) {
            return [];
        }
        $inSap = $this->equipmentKindsInSap($order, $materials);
        $found = []; // material => what the list says about its «المنفذ» and where
        foreach ($list['rows'] as $mc => $r) {
            if ((float)$r['actual'] > 0) {
                $found[$mc] = 'المنفذ ' . PackageMaterialList::fmt((float)$r['actual']) . ' — ' . $r['where'];
            }
        }
        foreach ($list['unread'] as $mc => $u) {
            $found[$mc] = '«المنفذ» ما اتقراش — ' . $u['where'];
        }
        foreach ($list['conflict_copies'] as $mc => $copies) {
            if (array_filter($copies, static fn(array $c): bool => $c['actual'] === null || $c['actual'] > 0) === []) {
                continue; // every «المنفذ» is 0 (only «المخطط» differs): not executed
            }
            $found[$mc] = 'المادة برقمين مختلفين: ' . implode(' ≠ ', array_map(static fn(array $c): string => ($c['actual'] === null
                ? '«المنفذ» ما اتقراش' : 'المنفذ ' . PackageMaterialList::fmt($c['actual'])) . ' — ' . $c['where'], $copies));
        }

        $cabinets = [];
        $kinds = ['rmu' => [], 'station' => [], 'station_large' => []];
        foreach (array_keys($found) as $mc) {
            $mc = (string)$mc;
            $desc = strtoupper(MaterialCatalog::catalogDescription($mc));
            if (str_starts_with($desc, 'PILLAR,') || in_array($mc, SmartSuggestionEngine::FIBER_PILLAR_CODES, true)) {
                $cabinets[$mc] = $desc;
            }
            if (SmartSuggestionEngine::isRmuMaterial($desc)) {
                $kinds['rmu'][] = $mc;
            }
            $station = self::stationKind($desc);
            if ($station === self::STATION_UNIT_SMALL) {
                $kinds['station'][] = $mc;
            } elseif ($station === self::STATION_UNIT_LARGE) {
                $kinds['station_large'][] = $mc;
            }
        }
        $kinds += SmartSuggestionEngine::pillarKinds($cabinets); // steel / fiber

        $labels = ['steel' => 'كبينة توزيع حديد', 'fiber' => 'كبينة توزيع ألياف زجاجية', 'rmu' => 'وحدة RMU',
            'station' => 'محطة وحدة حتى 1000 ك.ف.أ', 'station_large' => 'محطة وحدة أكبر من 1000 ك.ف.أ'];
        $partial = $list['partial'] !== [] ? ' — وفي القائمة صف مادته ما اتقرتش' : '';
        $sources = []; // default_source => the kinds it takes
        if (!$inSap['cabinet']) {
            $sources += ['pillars' => ['steel'], 'pillars_fiber' => ['fiber'], 'panel_earthing' => ['steel', 'fiber']];
        }
        if (!$inSap['rmu']) {
            $sources['rmu'] = ['rmu'];
        }
        if (!$inSap['station']) {
            $sources += ['station' => ['station'], 'station_large' => ['station_large']];
        }
        if (!$inSap['rmu'] && !$inSap['station']) {
            $sources['equipment_total'] = ['rmu', 'station', 'station_large']; // Q-12: the equipment standing on the order
        }

        $out = [];
        foreach ($sources as $source => $takes) {
            $parts = [];
            foreach ($takes as $kind) {
                foreach ($kinds[$kind] as $mc) {
                    $parts[] = $labels[$kind] . ' (مادة ' . $mc . '): ' . $found[$mc];
                }
            }
            if ($parts !== []) {
                $out[$source] = 'قائمة مواد الحزمة: ' . implode(' · ', $parts) . $partial;
            }
        }
        return $out;
    }

    /**
     * The equipment kinds the order's SAP / UDS rows show, for the package list only (they win over it). ONE answer for
     * the screens and the gate: the screens pass wo_materials + the SAP movements of the order, listForOrderId passes
     * wo_materials alone, so both sets are read here whatever the caller passed. A row shows its kind with a net
     * quantity (a planned-only row by the planned estimate, a fully returned row not — as the suggestions count).
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $materials
     * @return array{cabinet:bool, rmu:bool, station:bool}
     */
    private function equipmentKindsInSap(array $order, array $materials): array
    {
        $st = $this->pdo->prepare('SELECT * FROM wo_materials WHERE work_order_id = :id');
        $st->execute([':id' => (int)($order['id'] ?? 0)]);
        $rows = array_merge($materials, $st->fetchAll(), (new SapRepository($this->pdo))->listByWoNumber((string)($order['wo_number'] ?? '')));
        $in = ['cabinet' => false, 'rmu' => false, 'station' => false];
        foreach (ExcelParserService::withPlannedEstimate($rows) as $m) { // the suggestions' rule: a fully returned row is nothing
            if ((float)($m['net_qty'] ?? 0) <= 0) {
                continue;
            }
            $desc = strtoupper((string)($m['description'] ?? ''));
            $in['cabinet'] = $in['cabinet'] || SmartSuggestionEngine::isPillarMaterial($desc);
            $in['rmu'] = $in['rmu'] || SmartSuggestionEngine::isRmuMaterial($desc);
            $in['station'] = $in['station'] || self::stationKind($desc) !== null;
        }
        return $in;
    }

    /**
     * Convenience loader for a workOrderId directly. $withBoq false = as if no line were in the BOQ (saveAnswer: what the
     * documents ask, whether or not the item is billed by now).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForOrderId(int $workOrderId, bool $withBoq = true): array
    {
        $woStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
        $woStmt->execute([':id' => $workOrderId]);
        $order = $woStmt->fetch();
        if (!is_array($order)) {
            return [];
        }
        $boqItems = $withBoq ? $this->boqRepo->listByOrder($workOrderId) : [];
        $matStmt = $this->pdo->prepare('SELECT * FROM wo_materials WHERE work_order_id = :id');
        $matStmt->execute([':id' => $workOrderId]);
        $trenchStmt = $this->pdo->prepare('SELECT * FROM wo_trench_rows WHERE work_order_id = :id');
        $trenchStmt->execute([':id' => $workOrderId]);
        // decision D5 (review M6): the OCR of the order's active documents only
        $ocrRows = (new OcrService($this->pdo))->listByOrder($workOrderId); // review L4: the one shared query
        $qtyStmt = $this->pdo->prepare('SELECT * FROM wo_qty_calc_rows WHERE work_order_id = :id');
        $qtyStmt->execute([':id' => $workOrderId]);
        $trenchCalc = new TrenchCalcEngine($this->pdo, $this->catalogRepo, $this->boqRepo);

        return $this->listForOrder(
            $order,
            $boqItems,
            $matStmt->fetchAll(),
            TrenchCalcEngine::calcRows($trenchStmt->fetchAll()), // migration 015: excluded rows count in nothing
            $ocrRows,
            $qtyStmt->fetchAll(),
            $trenchCalc->getDrawingCounts($workOrderId)
        );
    }

    /**
     * The questions that block the approval — ONE definition for the gate below and every screen count
     * (RulesEngine::approvalBlockers, AG-5): unanswered blocking questions + «yes» answers waiting for the contract year
     * (no BOQ row could be made).
     *
     * @param array<int, array<string, mixed>> $questions listForOrder() rows
     * @return list<array<string, mixed>>
     */
    public static function gateOpenQuestions(array $questions): array
    {
        return array_values(array_filter($questions, static fn(array $q): bool => (empty($q['answered']) && (bool)($q['blocking'] ?? true)) || !empty($q['pending_year'])));
    }

    /**
     * Pre-Approval Gate (Spec §5 & AC-09):
     * No order may be approved while any applicable site question remains unanswered.
     * Returns exact unanswered question titles in the blocking message.
     *
     * @return array{blocked:bool,unanswered_count:int,unanswered_questions:array<int,array<string,mixed>>,message:string}
     */
    public function checkApprovalGate(int $workOrderId): array
    {
        $unanswered = self::gateOpenQuestions($this->listForOrderId($workOrderId));
        if ($unanswered === []) {
            return [
                'blocked'              => false,
                'unanswered_count'     => 0,
                'unanswered_questions' => [],
                'message'              => '',
            ];
        }
        $names = array_map(
            static fn(array $q): string => "[{$q['q_id']}] {$q['question_text']}" . (!empty($q['pending_year']) ? ' (اتجاوب «نعم» لكن سنة عقد الأمر غير معروفة — حدّد العقد)' : ''),
            array_slice($unanswered, 0, 3)
        );
        $cnt = count($unanswered);
        $extra = $cnt > 3 ? (' وغيرها (' . ($cnt - 3) . ' أسئلة إضافية)') : '';
        return [
            'blocked'              => true,
            'unanswered_count'     => $cnt,
            'unanswered_questions' => $unanswered,
            'message'              => "مُنع الاعتماد (بوابة أسئلة الموقع): يوجد {$cnt} سؤال موقع بلا إجابة — يجب حسمها أولاً: " . implode(' · ', $names) . $extra . '.',
        ];
    }

    /**
     * Records or updates an answer to a site question (logging every change in audit_events, with the BOQ row before /
     * after). Throws RuntimeException on an approved order (nothing saved). Returns TrenchCalcEngine::saveSiteAnswer's
     * result (action + user message). A «yes» without a quantity above 0 on a question the package material list points to
     * throws too (nothing saved, the question stays open): the list gives no number, so the engineer must type one.
     *
     * @return array<string, mixed>
     */
    public function saveAnswer(
        int $workOrderId,
        string $qId,
        string $itemCode,
        string $answer,
        float $quantity,
        int $userId,
        string $actorRole
    ): array {
        if ($answer === 'yes' && round($quantity, 3) <= 0 && $this->askedFromPackageList($workOrderId, $qId)) {
            throw new \RuntimeException(self::PACKAGE_LIST_NEEDS_QUANTITY);
        }
        $trenchCalc = new TrenchCalcEngine($this->pdo, $this->catalogRepo, $this->boqRepo);
        $res = $trenchCalc->saveSiteAnswer($workOrderId, $qId, $itemCode, $answer, $quantity, $userId);
        $this->auditLogger->log(
            $workOrderId,
            'site_question.answered',
            $userId,
            $actorRole,
            ['q_id' => $qId, 'item_code' => $itemCode, 'boq_row' => $res['before']],
            ['answer' => $answer, 'quantity' => $answer === 'yes' ? $quantity : 0.0, 'item_code' => $res['item_code'],
                'boq_action' => $res['action'], 'boq_row_id' => $res['kept_id'], 'boq_row' => $res['after'], 'archived_row_ids' => array_column($res['archived'], 'id')],
            "إجابة سؤال الموقع {$qId}: " . ($answer === 'yes' ? "نعم ({$quantity})" : 'لا')
                . ($res['code_mismatch'] ? " — الكود المرسل {$itemCode} اتجاهل، كود السؤال لسنة العقد {$res['item_code']}" : '')
                . (in_array($res['action'], ['unknown_year', 'unresolved', 'no_item'], true) ? ' — ' . $res['message'] : '')
        );
        return $res;
    }

    /** The message of a «yes» without a quantity on a package-list question (saveAnswer). */
    public const PACKAGE_LIST_NEEDS_QUANTITY = 'السؤال ده من قائمة مواد الحزمة: «نعم» لازم معاها كمية أكبر من صفر. اكتب العدد المنفذ أو اختار «لا» — ما اتحفظش أي حاجة.';

    private function askedFromPackageList(int $workOrderId, string $qId): bool
    {
        $question = $this->findQuestion($qId); // the id as the database matches it (the answer is stored the same way)
        if ($question === null) {
            return false;
        }
        foreach ($this->listForOrderId($workOrderId, false) as $q) {
            if ($q['q_id'] === (string)$question['q_id']) {
                return !empty($q['package_evidence']);
            }
        }
        return false;
    }

    /**
     * Bulk action 1 (§5): «اقبل كل الإجابات المقترحة» for questions with Class A or B document suggestion.
     */
    public function acceptAllSuggested(int $workOrderId, int $userId, string $actorRole): int
    {
        $questions = $this->listForOrderId($workOrderId);
        $count = 0;
        foreach ($questions as $q) {
            if ($q['answered']) {
                continue;
            }
            if (in_array($q['suggested_tier'], ['A', 'B'], true) && $q['suggested_qty'] !== null && (float)$q['suggested_qty'] > 0) {
                // If already in BOQ, record answer without duplicating BOQ row
                if (!empty($q['already_in_boq'])) {
                    $stmt = $this->pdo->prepare("
                        INSERT INTO wo_site_answers (work_order_id, question_key, item_code, answer, quantity, answered_by)
                        VALUES (:wo, :qk, :ic, 'yes', :qty, :uid)
                        ON DUPLICATE KEY UPDATE item_code = VALUES(item_code), answer = 'yes', quantity = VALUES(quantity), answered_by = VALUES(answered_by)
                    ");
                    $stmt->execute([
                        ':wo'  => $workOrderId,
                        ':qk'  => (string)$q['q_id'],
                        ':ic'  => (string)$q['item_code'],
                        ':qty' => round((float)$q['suggested_qty'], 3),
                        ':uid' => $userId,
                    ]);
                    // review of batch 2 (H-2): the bulk acceptance keeps its behaviour (the answer only, the BOQ is NOT
                    // touched — routing it through saveAnswer would move money on live orders); it is audited now
                    $this->auditLogger->log(
                        $workOrderId,
                        'site_answer.accepted_bulk',
                        $userId,
                        $actorRole,
                        null,
                        ['q_id' => (string)$q['q_id'], 'item_code' => (string)$q['item_code'], 'answer' => 'yes',
                            'quantity' => round((float)$q['suggested_qty'], 3), 'boq_touched' => false],
                        "قبول جماعي لإجابة {$q['q_id']} المقترحة (البند موجود في المقايسة) — اتسجلت الإجابة بس، والمقايسة ما اتلمستش"
                    );
                } else {
                    $this->saveAnswer($workOrderId, (string)$q['q_id'], (string)$q['item_code'], 'yes', (float)$q['suggested_qty'], $userId, $actorRole);
                }
                $count++;
            }
        }
        return $count;
    }

    /**
     * Bulk action 2 (§5): «كل ما ليس له كمية مقترحة: لا» (or all remaining unanswered questions).
     */
    public function bulkAnswerNo(int $workOrderId, int $userId, string $actorRole, bool $onlyWithoutSuggestion = true, bool $gateOnly = false): int
    {
        // board 1c: the review-tab button passes $gateOnly = true — it closes exactly the questions it shows and counts
        // (gateOpenQuestions), never a hidden non-blocking one (#50: 2 shown, 12 closed before)
        $questions = $this->listForOrderId($workOrderId);
        $count = 0;
        foreach (self::bulkNoTargets($gateOnly ? self::gateOpenQuestions($questions) : $questions, $onlyWithoutSuggestion) as $q) {
            $this->saveAnswer($workOrderId, (string)$q['q_id'], (string)$q['item_code'], 'no', 0.0, $userId, $actorRole);
            $count++;
        }
        return $count;
    }

    /** Board 1c: «الباقي: لا» shows from this many questions it would close (the 802 orders carry 2: Q-06 + Q-14). */
    public const BULK_NO_MIN = 2;

    /**
     * The questions «الباقي: لا» closes — ONE definition for the button (review tab) and bulkAnswerNo: unanswered, allowing
     * «لا», and (by default) without a source-suggested quantity (tier A/B with qty > 0 stays for «اقبل»). A question the
     * package material list points to is answered one by one — never closed «لا» in bulk (all remaining included).
     *
     * @param array<int,array<string,mixed>> $questions
     * @return array<int,array<string,mixed>>
     */
    public static function bulkNoTargets(array $questions, bool $onlyWithoutSuggestion = true): array
    {
        return array_values(array_filter($questions, static function (array $q) use ($onlyWithoutSuggestion): bool {
            if (!empty($q['answered']) || !(bool)($q['allows_no'] ?? true) || !empty($q['package_evidence'])) {
                return false;
            }
            $hasStrongSuggestion = in_array($q['suggested_tier'] ?? '', ['A', 'B'], true) && (float)($q['suggested_qty'] ?? 0) > 0;
            return !($onlyWithoutSuggestion && $hasStrongSuggestion);
        }));
    }
}
