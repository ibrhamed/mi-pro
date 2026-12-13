<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * MI PRO — Proactive Intelligence & Smart Auto-Completion Engine
 * Automatically infers missing works, quantities, and order metadata
 * from SAP materials, AutoCAD sketch symbols (AS/NG/T/I/CP + 9X/6X + 2M/4M + SP),
 * trench lengths, and SEC engineering standards — while strictly honoring Principles 3, 4 & 5:
 *  - Every suggestion carries an explicit engineering formula & source provenance.
 *  - Never silently fabricates 0s or overwrites human-entered fields.
 *  - One-click acceptance logs to audit_events and respects D-09 verification governance.
 */
final class SmartSuggestionEngine
{
    /**
     * Quick-generator scenarios (one list for the form and the route). Step 1.11: the order's scenario is preselected
     * from the type dictionary (olap_wo_types.boq_scenario) — never a hard-coded default.
     */
    public const SCENARIO_PRESETS = [
        'mv_network_460'  => 'استبدال / تمديد شبكة جهد متوسط (460 / 441)',
        'lv_service_402'  => 'إيصال خدمة / عدادات جهد منخفض (402 / 804)',
        'lv_feeder_430'   => 'تعزيز مغذي جهد منخفض 300مم² (430)',
        'substation_450'  => 'ربط محطة / محول + مواسير عبور (450)',
        'fault_repair_mv' => 'طوارئ / إصلاح عطل كابل ج.متوسط (490 / 434)',
        'fault_repair_lv' => 'طوارئ / إصلاح عطل كابل ج.منخفض (490)',
    ];

    /**
     * Step 1.11 (USER_INPUT_AUDIT #17): LV feeder allowance per joint = 2.5 m per end × 2 ends — the owner's rule
     * (docs/MASTER_PROMPT.md, phase 4-أ step 5; docs/SMART_LINKS_REQUEST.md). Applied, not typed per order.
     */
    public const LV_ALLOWANCE_PER_JOINT_M = 5.0;

    /** Mandatory short rejection reasons (§4.2 & §7 Learning Engine) */
    public const REJECTION_REASONS = [
        'غير منفَّذ',
        'مكرر',
        'خارج نطاق الأمر',
        'الكمية خطأ',
    ];

    /** Confidence tier numeric weights (§4.1 & §4.4 sorting) */
    public const TIER_SCORES = [
        'A' => 0.95,
        'B' => 0.80,
        'C' => 0.55,
        'D' => 0.30,
    ];

    /**
     * Official SEC Handbook §6 (Page 4) Exact Material Code <-> Work Item Mapping.
     * Supports both 7-digit (8114004) and leading-zero 8-digit (08114004) SAP codes.
     *
     * @var array<string, array{boq_code:string,label:string,exclude_wo_types?:array<int,string>}>
     */
    public const MATERIAL_TO_BOQ_MAP = [
        '8114004' => ['boq_code' => '304010202', 'label' => 'تمديد كابل ج.متوسط 3×500 (الكمية = المنفذ بلا سماحية)'],
        '8113005' => ['boq_code' => '304010203', 'label' => 'تمديد كابل ج.متوسط مفرد'],
        '8111005' => ['boq_code' => '304010101', 'label' => 'تمديد كابل ج.منخفض 70/185', 'exclude_wo_types' => ['401', '801']],
        '8111006' => ['boq_code' => '304010101', 'label' => 'تمديد كابل ج.منخفض 70/185', 'exclude_wo_types' => ['401', '801']],
        '8111007' => ['boq_code' => '304010102', 'label' => 'تمديد كابل ج.منخفض 300'],
        '8121150' => ['boq_code' => '305020102', 'label' => 'وصلة مستقيمة 15 ك.ف'],
        '8121156' => ['boq_code' => '305020201', 'label' => 'وصلة انتقالية 15 ك.ف'],
        '8121037' => ['boq_code' => '305020405', 'label' => 'نهاية Elbow'],
        '8121144' => ['boq_code' => '305020402', 'label' => 'نهاية طرفية 15 ك.ف أكبر من 185'],
        '8121151' => ['boq_code' => '305020402', 'label' => 'نهاية طرفية 15 ك.ف أكبر من 185'],
        '8121152' => ['boq_code' => '305020402', 'label' => 'نهاية طرفية 15 ك.ف أكبر من 185'],
        '8121008' => ['boq_code' => '305010301', 'label' => 'نهاية ج.منخفض حتى 185'],
        '8121009' => ['boq_code' => '305010301', 'label' => 'نهاية ج.منخفض حتى 185'],
        '8121010' => ['boq_code' => '305010302', 'label' => 'نهاية ج.منخفض أكبر من 185'],
        '8121002' => ['boq_code' => '305010101', 'label' => 'وصلة ج.منخفض حتى 185'],
        '8121003' => ['boq_code' => '305010102', 'label' => 'وصلة ج.منخفض أكبر من 185'],
    ];

    /**
     * B2 item 7 rule B (owner 2026-12-08 «اعتمد السبعة»): alternatives for the SAME kit — one is installed instead of the
     * other, never both. 305020405 = single-core 15 kV straight / right-angle termination, 305020407 = elbow termination
     * per phase. Listed by code on purpose: a prefix family («3050204*») would also block 305020401 / 305020402, which sit
     * on order 172 (18 + 18) for two different materials.
     */
    public const REPLACEMENT_SETS = [
        ['305020405', '305020407'],
    ];

    /**
     * ROADMAP ب2 (reviewer of batch 8, M2): the single-core MV termination family — one kit is billed as ONE of these
     * (straight / right-angle 15 kV 305020405, 36 kV 305020406, elbow per phase 305020407; catalog descriptions). Order 172
     * (owner 2026-12-08 «Apply all three»): 8121037 × 12 billed 305020407 × 12, not 305020405. Three-core terminations are
     * not a family (305020401 / 305020402 are two sizes, both on 172 for two materials).
     */
    public const END_FAMILY_MV_1C = ['305020405', '305020406', '305020407'];

    /** A single-core MV termination kit by its SAP description (TERM + 15 / 36 kV + «1X…»). */
    public static function isMv1cTermMaterial(string $descUpper): bool
    {
        $d = strtoupper($descUpper);
        return str_contains($d, 'TERM')
            && (str_contains($d, '15KV') || str_contains($d, '13.8') || str_contains($d, '36KV') || str_contains($d, '35KV') || str_contains($d, '33KV'))
            && preg_match('/(?<![\dX])1\s*X\s*\d/', $d) === 1;
    }

    /**
     * ROADMAP ب2: a termination proposed by a FALLBACK / unconfirmed link (the code map of an unsettled or undecided
     * material — 8121037 → 305020405, material_item_links #48/#49 «conflict» —, a «proposed» row, the MAT GROUP map, the
     * description) is not proposed when the order already holds a code of its end family (END_FAMILY_MV_1C): the item is in
     * the family, or the material is a single-core MV termination kit whatever item the fallback gives it (e.g. a 1×50
     * elbow the MAT GROUP map sends to 305020402). Returns the family codes on the order, code => quantity ([] = proposed).
     * A confirmed link keeps rule B only (REPLACEMENT_SETS).
     *
     * @param array<string, mixed> $existingCodes item code (upper case) => quantity on the order
     * @return array<string, float>
     */
    public static function fallbackEndFamilyOnOrder(string $itemCode, string $descUpper, array $existingCodes): array
    {
        $item = strtoupper(trim($itemCode));
        if (!str_starts_with($item, '3050204') || (!in_array($item, self::END_FAMILY_MV_1C, true) && !self::isMv1cTermMaterial($descUpper))) {
            return [];
        }
        $out = [];
        foreach (self::END_FAMILY_MV_1C as $c) {
            if ($c !== $item && isset($existingCodes[$c])) {
                $out[$c] = (float)$existingCodes[$c];
            }
        }
        return $out;
    }

    /**
     * Rule B: the alternatives of $code (REPLACEMENT_SETS) already on the order, code => quantity ([] = none).
     *
     * @param array<string, mixed> $existingCodes item code (upper case) => quantity on the order
     * @return array<string, float>
     */
    public static function replacementOnOrder(string $code, array $existingCodes): array
    {
        $code = strtoupper(trim($code));
        $out = [];
        foreach (self::REPLACEMENT_SETS as $set) {
            if (!in_array($code, $set, true)) {
                continue;
            }
            foreach ($set as $alt) {
                if ($alt !== $code && isset($existingCodes[$alt])) {
                    $out[$alt] = (float)$existingCodes[$alt];
                }
            }
        }
        return $out;
    }

    /**
     * B2 item 7 rule B — the lines of RulesEngine D-12D: an issued material whose item has an alternative of the same kit
     * on the order (and not the item itself) with a different quantity → the alternative stays (rule B: never suggested on
     * top of it), the difference is shown. The material's item = its active links when the links switch is on, else its
     * proposed links when it has no active row, else the code map (MATERIAL_TO_BOQ_MAP) — the same order as
     * buildSuggestions. Materials are summed by code without leading zeros. (No «link not settled» line: owner 2026-12-09
     * «كل مادة ليها بند تنفيذ» — a material is never reported as having no item.)
     *
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array<string, mixed>> $boqItems
     * @return list<string>
     */
    public static function materialLinkAlerts(MaterialLinkRepository $links, array $materials, array $boqItems, int $priceYear, string $woType): array
    {
        $onOrder = [];
        foreach ($boqItems as $b) {
            $bc = strtoupper(trim((string)($b['item_code'] ?? '')));
            $onOrder[$bc] = round(($onOrder[$bc] ?? 0.0) + (float)($b['quantity'] ?? 0), 3);
        }
        $netByCode = [];
        foreach ($materials as $m) {
            $norm = ltrim(strtoupper(trim((string)($m['material_code'] ?? ''))), '0');
            if ($norm !== '') {
                $netByCode[$norm] = ($netByCode[$norm] ?? 0.0)
                    + (float)($m['net_qty'] ?? ((float)($m['disbursed_qty'] ?? 0) - (float)($m['returned_qty'] ?? 0)));
            }
        }
        $n = static fn(float $v): string => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
        $out = [];
        foreach ($netByCode as $norm => $net) {
            $norm = (string)$norm;
            if ($net <= 0) {
                continue;
            }
            $state = $links->linkState($norm, $priceYear, $woType);
            $targets = []; // item code => quantity
            if ($state['active'] !== [] && self::$useMaterialLinks) {
                $use = $state['active'];
            } elseif ($state['active'] === [] && $state['proposed'] !== []) {
                $use = $state['proposed'];
            } else {
                $use = [];
                if (($state['active'] !== [] || !$state['decided'] || $state['conflict'] !== []) && isset(self::MATERIAL_TO_BOQ_MAP[$norm])
                    && !in_array($woType, self::MATERIAL_TO_BOQ_MAP[$norm]['exclude_wo_types'] ?? [], true)) {
                    $targets[self::MATERIAL_TO_BOQ_MAP[$norm]['boq_code']] = round($net, 3);
                }
            }
            foreach ($use as $r) {
                $ic = strtoupper(trim((string)$r['item_code']));
                $mult = (float)($r['qty_multiplier'] ?? 1.0);
                if ($ic !== '' && $ic !== 'NONE') {
                    $targets[$ic] = round($net * ($mult > 0 ? $mult : 1.0), 3);
                }
            }
            foreach ($targets as $ic => $q) {
                if (isset($onOrder[(string)$ic])) {
                    continue;
                }
                $alts = self::replacementOnOrder((string)$ic, $onOrder);
                $altQty = array_sum($alts);
                if ($alts !== [] && abs($altQty - $q) > 0.0005) {
                    $out[] = "مادة {$norm} × {$n($net)} ← {$ic}، والأمر فيه "
                        . implode(' + ', array_map(static fn(int|string $a, float $v): string => "{$a} × {$n($v)}", array_keys($alts), $alts))
                        . ' (بديل لنفس الطقم): الفرق ' . $n($q - $altQty);
                }
            }
        }
        return $out;
    }

    /**
     * B2 item 4 (owner 2026-12-08 decision 5, rule R2 MASTER_PROMPT §146 / RN-038): LV terminations 305010301 of a METERS
     * order (template lv_service_402: types 401 / 402 / 801) = the ends connected IN the order, per cable: the cabinet end
     * (the cable is laid here: 402) — from the one formula TrenchCalcEngine::lvTerminationsExpected — + the meter end
     * (always connected in a meters order). 402 (laid from the cabinet) = 2 per cable · 401 / 801 (cable not laid here) = 1.
     */
    public static function meterOrderLvTerminations(int $cables, bool $laidHere): int
    {
        $cables = max(0, $cables);
        return TrenchCalcEngine::lvTerminationsExpected($laidHere ? $cables : 0, 0, 0, 0)['305010301'] + $cables;
    }

    /**
     * SEC YSMS0H9 MAT GROUP (كود المجموعة) -> Default Execution BOQ Code Fallback Map.
     * Enables mapping even previously unseen SAP material codes via their SEC MAT GROUP prefix!
     *
     * @var array<string, array{boq_code:string,label:string}>
     */
    public const MAT_GROUP_TO_BOQ_MAP = [
        '1010102' => ['boq_code' => '304010202', 'label' => 'كابل جهد متوسط (مجموعة 1010102)'],
        '1010202' => ['boq_code' => '305020102', 'label' => 'وصلة جهد متوسط (مجموعة 1010202)'],
        '1010302' => ['boq_code' => '305020402', 'label' => 'نهاية طرفية جهد متوسط (مجموعة 1010302)'],
        '1010101' => ['boq_code' => '304010101', 'label' => 'كابل جهد منخفض (مجموعة 1010101)'],
        '1010201' => ['boq_code' => '305010101', 'label' => 'وصلة جهد منخفض (مجموعة 1010201)'],
        '1010301' => ['boq_code' => '305010301', 'label' => 'نهاية جهد منخفض (مجموعة 1010301)'],
    ];

    /** The derivation of the supplementary-item rules (L1 / L2 / L3 / P1 / P2 / M2 / D1 / T2) from the approved certificates. */
    public const SUPPLEMENTARY_RULES_SPEC = 'docs/supplementary_rules_derivation_2026-12-09.md';

    /**
     * Source of each derived supplementary rule (spec §2): what it was fitted on, n and fit. «مقترحة» = n ≥ 5 supporting
     * orders, else «استرشادية». Every one is a suggestion only (suggest_only): never staged into the BOQ by itself.
     *
     * @var array<string, string>
     */
    public const SUPPLEMENTARY_RULE_SOURCES = [
        'L1'   => '19 شهادة معتمدة (n=19، ملاءمة 18/19) — §3',
        'L2'   => '19 شهادة معتمدة (البندين ظاهرين في 4/8 أوامر إسفلت صغيرة، ومساويين لـ 307040001 لما يظهروا) — §3',
        'L3'   => '19 شهادة معتمدة + 252065378 (n=10، ملاءمة 9/10) — §3 · شهادة 252042997 ص28 (8,360 م = 70) مخالفة: استرشادية، والشهادة بتحسم (الدفعة 25)',
        'L5'   => 'شهادة 252042997 ص28 (3 مع بلاط خرساني + بردورات) و252112714 (1 مع بلاط خرساني) قصاد 252087748 / 262003121 / 262005318 (0) — مفيش عدد ثابت، العدد من الشهادة (قرار المنسّق 2026-12-10، الدفعة 25) — §3',
        'S-05' => 'نسبة S-05 القديمة (بلا مرجع: L4 مفيش قاعدة، 3 نقاط متعارضة) — §3',
        'P1'   => '19 شهادة معتمدة (n=19، ملاءمة 17/19، و18/19 بفرع 402) — §4',
        // P2 (the count of Balady permits read from the documents) is out of every calculation since batch 20 (owner
        // 2026-12-10, memory «permits-out-of-scope»; docs/CONFLICTS_LEDGER.md L-09) — kept as a source label only
        'P2'   => 'تصاريح المرفقات المقروءة (PERMITS: unique=) — مطابقة 14/16 أمر تدريب — §4 — اتشالت من الحساب (الدفعة 20)',
        'M2'   => '19 شهادة معتمدة + 252065378 / 262089911 / 252107706 / 252113059 (موجب 4/4، سالب n=1) — §5',
        'D1'   => '19 شهادة معتمدة (7 أوامر عدادات: 5/7 بالظبط، و7/7 جوه سماحية المالك RN-019) — §6',
        'T2'   => '242139214 (قيد المراجعة، n=1): 305020405 = 6 لـ 30 م كابل 1×50 — §8',
    ];

    /** Rule M2: the site question raised when the order has a 3-core MV cable and no tested-path count. */
    public const MV_PATHS_QUESTION = 'عدد مسارات الكابل المتوسط المختبرة؟';

    /**
     * Batch 29 b-3 (CONFLICTS_LEDGER L-09, coordinator on the owner's delegation 2026-12-10; RN-033 §3 + RN-030 02:08): the
     * LV work permit 308010515 / 309010515 = 1 per transaction at least; more only with isolation evidence. Shown on the P1
     * card (a suggestion, never staged); #172's manual 11 is not touched.
     */
    public const PERMIT_MIN_NOTE = 'الحد الأدنى تصريح واحد لكل معاملة؛ أكتر من 1 بدليل عمليات عزل بس (RN-033 / RN-030)';

    /** Batch 29 b-6 (L-07): the 2021 earthing 507000001 of a meter order = ceil(boxes ÷ 4) (the 2021 annex: one per 1–4). */
    public static function earthingQty2021(float $boxes): float
    {
        return $boxes > 0 ? (float)ceil(round($boxes, 6) / 4) : 0.0;
    }

    /**
     * Meter orders (docs/design_meter_orders_2026-12-13.md, 2026 only): the «new installation» box items of the contract by
     * box type (2026 quantities file rows 655-659). 501010004 = a four-meter box holding three meters.
     */
    public const METER_BOX_ITEMS = ['one' => '501010001', 'ct' => '501010002', 'two' => '501010003', 'four3' => '501010004', 'four' => '501010005'];

    /** The category of the box cards read from the materials: their BOQ lines carry it in source_ref. */
    public const METER_BOX_CATEGORY = 'صناديق العدادات من المواد (عقد 2026)';

    /** A meter box card is read from the materials, never written by itself. */
    public const SO_METER_BOX = 'نوع الصندوق من وصف المادة وعدد العدادات من مواد العدادات — أكّد من الموقع (سؤال للموقع)';

    private const METER_BOX_NAMES = ['one' => 'صندوق عداد واحد', 'ct' => 'صندوق CT', 'two' => 'صندوق عدادين', 'four' => 'صندوق أربع عدادات', 'unknown' => 'صندوق نوعه مش واضح'];

    /**
     * A meter box material by its description («BOX,M,n CUST» is the SEC price-list spelling of the same box). The
     * description begins with the box wording: an accessory («LOCK,METERBOX», «COVER,METER BOX») is not a box.
     */
    public static function isMeterBoxText(string $description): bool
    {
        $d = ltrim(strtoupper($description));
        foreach (['METERBOX', 'BOX METER', 'METER BOX', 'BOX,M,', 'صندوق عداد'] as $k) {
            if (str_starts_with($d, $k)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The box type from its official descriptions, the governing one first: «ct» (checked first, in any of them) / «one» /
     * «two» / «four», or null = the descriptions do not say (never guessed).
     *
     * @param list<string> $descriptions
     */
    public static function meterBoxType(array $descriptions): ?string
    {
        $all = array_map('strtoupper', $descriptions);
        foreach ($all as $d) {
            if (preg_match('/(?<![A-Z])CT(?![A-Z])/', $d) === 1) {
                return 'ct';
            }
        }
        foreach ($all as $d) {
            if (str_contains($d, 'SINGLE')) {
                return 'one';
            }
            if (str_contains($d, 'DOUBLE')) {
                return 'two';
            }
            if (preg_match('/(?:BOX\s*METER\s*,|BOX\s*,\s*M\s*,)\s*(\d+)/', $d, $m) === 1 || preg_match('/(?<![\d\/])(\d+)\s*CUST(?!OMER)/', $d, $m) === 1) {
                return [1 => 'one', 2 => 'two', 4 => 'four'][(int)$m[1]] ?? null;
            }
        }
        return null;
    }

    /**
     * The box items of one order from its box counts by type and its executed meters (null = not known). CT boxes are
     * billed by count and take one meter each. The other boxes: meters = their total capacity → per box type; one
     * four-meter box only with 3 meters → 501010004; anything else → nothing billed, `ask` = the items the person has to
     * count. One meter in each box while the boxes can hold more is asked too, as a one-meter box or by type (two office
     * statements disagree: a double box with one meter billed once as 501010001, once as 501010003); `open` = how many
     * boxes that is — they are counted whatever their item.
     *
     * @param array<string, int> $boxes keys one / ct / two / four / unknown
     * @return array{items:array<string, int>, ask:list<string>, open:int}
     */
    public static function meterBoxPlan(array $boxes, ?float $meters): array
    {
        [$one, $ct, $two, $four, $unknown] = [$boxes['one'] ?? 0, $boxes['ct'] ?? 0, $boxes['two'] ?? 0, $boxes['four'] ?? 0, $boxes['unknown'] ?? 0];
        $code = self::METER_BOX_ITEMS;
        $items = $ct > 0 ? [$code['ct'] => $ct] : [];
        $n = $one + $two + $four + $unknown;
        if ($n === 0) {
            return ['items' => $items, 'ask' => [], 'open' => 0];
        }
        $m = $meters === null ? null : round($meters - $ct, 3);
        $open = 0;
        if ($m !== null && $unknown === 0) {
            if ($m === (float)($one + 2 * $two + 4 * $four)) {
                foreach (['one' => $one, 'two' => $two, 'four' => $four] as $type => $qty) {
                    if ($qty > 0) {
                        $items[$code[$type]] = $qty;
                    }
                }
                return ['items' => $items, 'ask' => [], 'open' => 0];
            }
            if ($n === 1 && $four === 1 && $ct === 0 && $m === 3.0) {
                $items[$code['four3']] = 1;
                return ['items' => $items, 'ask' => [], 'open' => 0];
            }
            $open = $m === (float)$n ? $n : 0;
        }
        $ask = [];
        foreach (['one' => $one + $unknown + $open, 'two' => $two, 'four' => $four] as $type => $qty) {
            if ($qty > 0) {
                $ask[] = $code[$type];
            }
        }
        return ['items' => $items, 'ask' => $ask, 'open' => $open];
    }

    /**
     * The meter boxes and meters of a 2026 order from its material rows (one per material code, with a quantity) and the
     * package list rows that could not be read. `unreadTypes` = the box types of rows whose quantity is not known (not
     * read / in conflict); `planned` = a box row is planned only; `meters` = null when a meter row (or a box row) is not
     * known or planned only; `partial` = a list page not read whole (or not read at all). `boxIssued` / `meterIssued` = a
     * figure comes from SAP / the warehouse («المصروف»), not from the package list's «المنفذ» (`meterListed`).
     *
     * @param array<string, array{description:string, group:string, qty:float, executed:bool, asbuilt:bool}> $mats
     * @param array<string, mixed> $list PackageMaterialList::fromOcrResults
     * @return array{boxes:array<string, int>, unreadTypes:list<string>, total:int, meters:?float, found:bool, partial:bool, planned:bool, asbuilt:bool, boxIssued:bool, meterIssued:bool, meterListed:bool, lines:list<string>}
     */
    private function meterOrderFigures(array $mats, array $list): array
    {
        $boxes = [];
        $unreadTypes = [];
        $total = 0;
        $meters = 0.0;
        $found = false;
        $meterUnsure = false;
        $asbuilt = false;
        $planned = false;
        $boxIssued = false;
        $meterIssued = false;
        $meterListed = false;
        $lines = [];
        $unsettled = $list['found'] ? $list['unread'] + $list['conflicts'] : [];
        foreach (array_keys($mats + $unsettled) as $key) {
            $norm = (string)$key;
            $row = $mats[$norm] ?? null;
            $listed = $list['rows'][$norm] ?? $list['unread'][$norm] ?? [];
            // the official description first (the materials catalog, else the package list's printed one)
            $texts = array_values(array_filter([$this->catalogDescription($norm), (string)($listed['desc'] ?? ''), (string)($row['description'] ?? '')],
                static fn(string $t): bool => trim($t) !== ''));
            $group = (string)($listed['group'] ?? '') !== '' ? (string)$listed['group'] : (string)($row['group'] ?? '');
            $isBox = array_filter($texts, self::isMeterBoxText(...)) !== [];
            $isMeter = !$isBox && (str_starts_with($group, '1030201')
                || array_filter($texts, static fn(string $t): bool => str_starts_with(strtoupper(ltrim($t)), 'METER,')) !== []);
            if (!$isBox && !$isMeter) {
                continue;
            }
            $known = $row !== null && !isset($unsettled[$norm]) && abs($row['qty'] - round($row['qty'])) < 0.0005;
            if ($isMeter) {
                $meterUnsure = $meterUnsure || !$known || !$row['executed'];
                $meters += $known ? $row['qty'] : 0.0;
                $meterListed = $meterListed || ($known && $row['asbuilt']);
                $meterIssued = $meterIssued || ($known && $row['executed'] && !$row['asbuilt']);
                continue;
            }
            $found = true;
            $type = self::meterBoxType($texts) ?? 'unknown';
            if (!$known) {
                $unreadTypes[] = $type;
                $lines[] = "مادة {$norm} (" . self::METER_BOX_NAMES[$type] . '): ' . (isset($unsettled[$norm]) ? 'الكمية المنفذة غير مقروءة' : 'الكمية مش مقروءة كعدد');
                continue;
            }
            $qty = (int)round($row['qty']);
            $boxes[$type] = ($boxes[$type] ?? 0) + $qty;
            $total += $qty;
            $planned = $planned || !$row['executed']; // a planned-only box row does not say what was installed
            $meterUnsure = $meterUnsure || !$row['executed'];
            $asbuilt = $asbuilt || $row['asbuilt'];
            $boxIssued = $boxIssued || ($row['executed'] && !$row['asbuilt']);
            $lines[] = "مادة {$norm} × {$qty} (" . self::METER_BOX_NAMES[$type] . (!$row['executed'] ? '، مخطط بس' : ($row['asbuilt'] ? '' : '، مصروف')) . ')';
        }
        return ['boxes' => $boxes, 'unreadTypes' => $unreadTypes, 'total' => $total, 'meters' => $meterUnsure || $meters <= 0 ? null : $meters,
            'found' => $found, 'partial' => $list['partial'] !== [] || $list['unreadable'] !== [], 'planned' => $planned, 'asbuilt' => $asbuilt,
            'boxIssued' => $boxIssued, 'meterIssued' => $meterIssued, 'meterListed' => $meterListed, 'lines' => $lines];
    }

    /** LV work-order types P1 applies to; MV-only types get no LV work permit (P1 = 0). 430 and others stay on Q-01. */
    public const P1_LV_TYPES = ['401', '402', '801', '802', '804', '806'];
    public const P1_MV_ONLY_TYPES = ['341', '444', '450', '460'];

    /**
     * Rule meta of a derived supplementary suggestion: id, status «مقترحة» / «استرشادية», formula and source.
     *
     * @return array{id:string, status:string, formula:string, source:string, stageable:bool}
     */
    public static function supplementaryRule(string $ruleId, string $status, string $formula, bool $stageable = false): array
    {
        return [
            'id'        => $ruleId,
            'status'    => $status,
            'formula'   => $formula,
            'source'    => (self::SUPPLEMENTARY_RULE_SOURCES[$ruleId] ?? '') . ' — ' . self::SUPPLEMENTARY_RULES_SPEC,
            'stageable' => $stageable,
        ];
    }

    /** The suggestion reason line of a rule meta: «[L1 · مقترحة] formula · المصدر: …». */
    public static function supplementaryRuleNote(array $rule): string
    {
        return '[' . $rule['id'] . ' · ' . $rule['status'] . '] ' . $rule['formula'] . ' · المصدر: ' . $rule['source'];
    }

    /**
     * The card fields of a rule meta: rule id / status / formula / source, and suggest_only — a derived supplementary
     * rule is a suggestion only (auto-prepare never stages it, BoqPreparationService::stageable) unless the rule keeps
     * the behaviour it had before the derivation (P2 on 402 / 430 / 441 / 460).
     *
     * @param array<string, mixed> $rule supplementaryRule() or []
     * @return array{rule_id:?string, rule_status:?string, rule_formula:?string, rule_source:?string, suggest_only:bool}
     */
    public static function ruleFields(array $rule): array
    {
        return [
            'rule_id'      => $rule['id'] ?? null,
            'rule_status'  => $rule['status'] ?? null,
            'rule_formula' => $rule['formula'] ?? null,
            'rule_source'  => $rule['source'] ?? null,
            'suggest_only' => $rule !== [] && empty($rule['stageable']),
        ];
    }

    /**
     * Rule T2 (spec §8): material 8121037 (1-core 15 kV elbow / straight termination 1×50) → 305020405, «استرشادية».
     * The link itself comes from MATERIAL_TO_BOQ_MAP or material_item_links (migration 036); this only tags the card.
     *
     * @return array<string, mixed> rule meta, or [] for any other material / item
     */
    public static function elbowRule(string $normMaterialCode, string $itemCode, float $qty): array
    {
        if ($normMaterialCode !== '8121037' || $itemCode !== '305020405') {
            return [];
        }
        return self::supplementaryRule('T2', 'استرشادية', "مادة 8121037 (كوع/نهاية آحادي 15 ك.ف) × {$qty} ← 305020405 = {$qty} (مش 305020407)");
    }

    /**
     * Rule P1 (spec §4): the LV work permits 309010515 (2026: 308010515) from the order type and its trench surface.
     * MV-only types 0; LV types: no trench 1, earth / tiles 2, asphalt 4 (type 402 with asphalt 5, «استرشادية»).
     * NULL = P1 does not apply (430 / other types stay on Q-01; trench lines in the BOQ but no trench rows = surface
     * unknown). A guidance suggestion the user overrides: the quantity = the isolation / energising operations (owner
     * RN-030 correction 02:08, 2026-12-07 — the certificates' 1–5). Batch 20: P2 (the count of Balady permits read from
     * the documents) is removed — the Balady permits count in no calculation (owner 2026-12-10, L-09).
     *
     * @param array<int, array<string, mixed>> $calcRows
     * @param array<string, float|int> $boqCodes
     * @return array{qty:float, status:string, formula:string, branch:string}|null
     */
    public static function permitsExpected(string $woType, array $calcRows, array $boqCodes): ?array
    {
        if (in_array($woType, self::P1_MV_ONLY_TYPES, true)) {
            return ['qty' => 0.0, 'status' => 'مقترحة', 'formula' => "نوع {$woType} جهد متوسط بس ← مفيش تصريح عمل جهد منخفض (0)", 'branch' => 'mv_only'];
        }
        if (!in_array($woType, self::P1_LV_TYPES, true)) {
            return null;
        }
        $asphaltM = 0.0;
        $allM = 0.0;
        foreach ($calcRows as $r) {
            $len = max(0.0, (float)($r['length_m'] ?? 0));
            $allM += $len;
            if (str_contains((string)($r['street_layer'] ?? ''), 'إسفلت')) {
                $asphaltM += $len;
            }
        }
        if ($allM <= 0.0) {
            foreach (array_keys($boqCodes) as $c) {
                if (str_starts_with((string)$c, '301')) {
                    return null; // excavation lines without trench rows: the surface is unknown
                }
            }
            return ['qty' => 1.0, 'status' => 'مقترحة', 'formula' => "نوع {$woType} من غير حفر ← 1 تصريح", 'branch' => 'no_trench'];
        }
        if ($asphaltM <= 0.0) {
            return ['qty' => 2.0, 'status' => 'مقترحة', 'formula' => 'حفر ترابي/بلاط من غير إسفلت (' . round($allM, 2) . ' م) ← 2 تصريح (حفر ومد + ردم)', 'branch' => 'earth'];
        }
        if ($woType === '402') {
            return ['qty' => 5.0, 'status' => 'استرشادية', 'formula' => 'نوع 402 فيه حفر إسفلت (' . round($asphaltM, 2) . ' م) ← 5 تصاريح (الأساس 4 + فرع 402، n=1)', 'branch' => 'asphalt_402'];
        }
        return ['qty' => 4.0, 'status' => 'مقترحة', 'formula' => 'حفر فيه إسفلت (' . round($asphaltM, 2) . ' م) ← 4 تصاريح (حفر ومد، ردم، كشط، سفلتة)', 'branch' => 'asphalt'];
    }

    /**
     * Rule D1 / RN-019 (spec §6): the wall PVC duct 505020002 (m) = new meter boxes (501010001..501010005) + relocated
     * boxes (503010001 / 503010003) + cable loops. The loops are in no parsed field today (0 here; the engineer adds them
     * in Q-06). The relocation branch is «استرشادية» (n=1). NULL = no box on the order.
     *
     * @param array<string, float|int> $boqCodes
     * @return array{qty:float, new_boxes:float, relocated:float, loops:float, status:string, formula:string}|null
     */
    public static function wallDuctExpected(array $boqCodes, float $relocatedFromAnswers = 0.0): ?array
    {
        $new = 0.0;
        foreach (['501010001', '501010002', '501010003', '501010004', '501010005'] as $c) {
            $new += max(0.0, (float)($boqCodes[$c] ?? 0));
        }
        $reloc = max(0.0, (float)($boqCodes['503010001'] ?? 0)) + max(0.0, (float)($boqCodes['503010003'] ?? 0));
        if ($reloc <= 0.0) {
            $reloc = max(0.0, $relocatedFromAnswers);
        }
        if ($new + $reloc <= 0.0) {
            return null;
        }
        $qty = round($new + $reloc, 3);
        return [
            'qty'       => $qty,
            'new_boxes' => $new,
            'relocated' => $reloc,
            'loops'     => 0.0,
            'status'    => $reloc > 0 ? 'استرشادية' : 'مقترحة',
            'formula'   => "صناديق جديدة (501010001..005) {$new} + إزاحة (503010001/503010003) {$reloc} + لوبات 0 (مش في البيانات — زوّدها في Q-06 لو فيه) = {$qty} م",
        ];
    }

    /**
     * Batch 33 review LOW: THE test of a distribution-cabinet (mini-pillar) material — «PILLAR» / «كابين» in the description
     * (upper-case) — used by S-01 (the pillar branch), S-04 (pillarKinds) and the site questions Q-08 / Q-08B. With a
     * material code, a FIBER_PILLAR_CODES code counts too (S-04 passes it: a listed 8312001 row with no description; S-01 /
     * Q-08 do not, as before). V-42 (RulesEngine) keeps its own «^PILLAR,» prefix — not the same set (see the batch 33 report).
     */
    public static function isPillarMaterial(string $descUpper, string $materialCode = ''): bool
    {
        return str_contains($descUpper, 'PILLAR') || str_contains($descUpper, 'كابين')
            || ($materialCode !== '' && in_array(ltrim(trim($materialCode), '0'), self::FIBER_PILLAR_CODES, true));
    }

    /**
     * A distribution cabinet (mini-pillar) material description (upper-case) of the fiberglass type — base item
     * 307010102 (2021: 308010102) instead of the steel 307010101 (2021: 308010101). Shared by the suggestion engine and
     * the site questions Q-08 / Q-08B (RN-015).
     */
    public static function isFiberPillar(string $descUpper, string $materialCode = ''): bool
    {
        return str_contains($descUpper, 'GLASS') || str_contains($descUpper, 'FIBER') || str_contains($descUpper, 'FIBRE') || str_contains($descUpper, 'GRP')
            || in_array(ltrim(trim($materialCode), '0'), self::FIBER_PILLAR_CODES, true);
    }

    /**
     * Fibreglass (GRP) distribution pillars known by their code whose SEC description does not say so: 8312001
     * «PILLAR,DIST,LV,400A,800X310X830MM» (its base is a separate material, 8312002 «BASE,PILLAR DIST LV,GLASS REINF»;
     * approved 802 252087748: 8312001 × 1 = 309010102 GRP pillar installation + 310010001 earthing, no base) — codes
     * without leading zeros, in the «908…» catalog form too.
     */
    public const FIBER_PILLAR_CODES = ['8312001', '908312001'];

    /**
     * Batch 33 (S-04, coordinator 2026-12-11): the cabinet items of each contract year, steel => fibreglass — the
     * installation (2021 309010101 / 309010102, 2026 308010101 / 308010102: RulesEngine::V42_EQUIPMENT) and the base
     * (2021 308010101 / 308010102, 2026 307010101 / 307010102: the S-01 pillar branch). Approved 802 packages
     * (SiteQuestionService::DEFAULT_QUESTIONS Q-08): steel 8312027 = 309010101 + 308010101, GRP 8312001 = 309010102.
     */
    public const PILLAR_ITEM_PAIRS = [
        2021 => ['309010101' => '309010102', '308010101' => '308010102'],
        2026 => ['308010101' => '308010102', '307010101' => '307010102'],
    ];

    /** The fibreglass cabinet base item of each year (S-01: 2021 308010102, 2026 307010102) — SO_FIBER_BASE when S-04 names it. */
    public const PILLAR_FIBER_BASE = [2021 => '308010102', 2026 => '307010102'];

    /**
     * The distribution-cabinet kinds an order's materials name (material code => description), by the one classifier
     * isFiberPillar (a cabinet = «PILLAR» / «كابين» in the description, as in the S-01 pillar branch). The caller passes
     * only rows with a quantity (a read 0 = not issued / not executed names no cabinet — batch 33 review LOW) plus, whatever
     * their quantity, the listed rows whose «المنفذ» was not read (they still tell their kind).
     *
     * @param array<string, string> $descByCode
     * @return array{steel: list<string>, fiber: list<string>} material codes (no leading zeros) of each kind
     */
    public static function pillarKinds(array $descByCode): array
    {
        $out = ['steel' => [], 'fiber' => []];
        foreach ($descByCode as $code => $desc) {
            $desc = strtoupper((string)$desc);
            $norm = ltrim(trim((string)$code), '0');
            if (!self::isPillarMaterial($desc, $norm)) {
                continue;
            }
            $out[self::isFiberPillar($desc, $norm) ? 'fiber' : 'steel'][] = $norm;
        }
        return $out;
    }

    /**
     * S-04 (historical co-occurrence) names a cabinet item of the type's history (on 802: 309010102, fibreglass, 100% of 11);
     * when the order's own cabinets are all of the other kind the counterpart of the same year is proposed instead
     * (#21772: 8312027 «PILLAR,STL…» → 309010101). No cabinet, or both kinds, on the order = the item as it is.
     *
     * @param array{steel: list<string>, fiber: list<string>} $kinds pillarKinds()
     */
    public static function historicalPillarCode(string $code, int $priceYear, array $kinds): string
    {
        $pairs = self::PILLAR_ITEM_PAIRS[$priceYear] ?? [];
        $steelOnly = $kinds['steel'] !== [] && $kinds['fiber'] === [];
        $fiberOnly = $kinds['fiber'] !== [] && $kinds['steel'] === [];
        if ($steelOnly && ($steel = array_search($code, $pairs, true)) !== false) {
            return (string)$steel;
        }
        if ($fiberOnly && isset($pairs[$code])) {
            return $pairs[$code];
        }
        return $code;
    }

    /**
     * An SAP material description (upper-case) that is a ring main unit. A «CPT SET FOR SRMU» (control power transformer
     * set, material 7110090) is an accessory of the unit, not a unit. Shared by the suggestion engine and Q-09 / Q-12.
     */
    public static function isRmuMaterial(string $descUpper): bool
    {
        return (str_contains($descUpper, 'RMU') || str_contains($descUpper, 'RING MAIN')) && !str_contains($descUpper, 'CPT SET');
    }

    /**
     * An SAP material description (upper-case) that is a ground transformer station. In the SEC materials catalog a unit
     * substation is «TFMR,U/S,…» / «TFMR,UNIT SUB,…»; the other «TFMR» lines are current transformers, pole transformers
     * (PF / PL) and a mounting channel, none of which is a station. Shared by the suggestion engine and Q-09 / Q-12.
     */
    public static function isStationMaterial(string $descUpper): bool
    {
        // B2 item 5 (owner decision 7): the ONE classifier SiteQuestionService::stationKind — only a unit substation (≤1000
        // or >1000 kVA) is a station with an item; «TRANSFORMER» / «محول» / «PACKAGE SUB» that is not «TFMR,U/S» gets no
        // item (the engineer answers Q-10C)
        return in_array(SiteQuestionService::stationKind($descUpper), [SiteQuestionService::STATION_UNIT_SMALL, SiteQuestionService::STATION_UNIT_LARGE], true);
    }

    /** A station above 1000 kVA (1250 / 1500 kVA, also written 1.25MVA / 1.5MVA) — it has its own installation item. */
    public static function isLargeStation(string $descUpper): bool
    {
        return preg_match('#\b(1250|1500)(\s*KVA)?\b|(?<![\d.])1\.(25|5)\s*MVA#', $descUpper) === 1;
    }

    /**
     * An SAP material line that is low-voltage cable: LV cable material codes (8111005 / 8111006 / 8111007, as in
     * RulesEngine V-20/V-21), or a CABLE description with an LV marker (1KV / 600V / 4X / 4C, as in the description
     * fallback below) and no MV marker. Evidence for the LV insulation-test question Q-03B (RN-015).
     *
     * @param string $materialCode without leading zeros
     */
    public static function isLvCableMaterial(string $materialCode, string $descUpper): bool
    {
        if (in_array($materialCode, ['8111005', '8111006', '8111007'], true)) {
            return true;
        }
        return !self::isMvDescription($descUpper) && str_contains($descUpper, 'CABLE')
            && (str_contains($descUpper, '1KV') || str_contains($descUpper, '600V') || str_contains($descUpper, '4X') || str_contains($descUpper, '4C'));
    }

    /** A material description (upper-case) that states a medium-voltage rating. */
    public static function isMvDescription(string $descUpper): bool
    {
        return str_contains($descUpper, '15KV') || str_contains($descUpper, '13.8') || str_contains($descUpper, '33KV');
    }

    /**
     * Medium-voltage work already on the order: a trench row with MV cables, or an MV line in the BOQ — cable laying
     * (3040102*), joint / termination (30502*) or an MV cable test (the items RulesEngine reads as MV).
     *
     * @param array<int, array<string, mixed>> $trenchRows
     * @param array<int|string, float> $boqCodes item code => quantity
     */
    public static function hasMvWork(array $trenchRows, array $boqCodes): bool
    {
        foreach ($trenchRows as $r) {
            if ((int)($r['mv_cables'] ?? 0) > 0) {
                return true;
            }
        }
        foreach (array_keys($boqCodes) as $c) {
            $c = (string)$c;
            if (str_starts_with($c, '3040102') || str_starts_with($c, '30502')
                || in_array($c, ['311000016', '311000018', '310000020', '310000023'], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Official SEC Handbook §13 (Page 9, Procedure 3-2-2) Approval Authority Matrix.
     *
     * @return array{level:string,tier:int,tech_report_required:bool,note:string}
     */
    public static function approvalAuthority(float $originalAmount, ?float $variancePct = null): array
    {
        $tier = 1;
        if ($originalAmount > 50_000_000.0) {
            $tier = 4;
        } elseif ($originalAmount > 10_000_000.0) {
            $tier = 3;
        } elseif ($originalAmount > 1_000_000.0) {
            $tier = 2;
        }
        $needsTechReport = ($variancePct !== null && abs($variancePct) > 30.0);
        if ($needsTechReport && $tier < 4) {
            $tier++;
        }
        $labels = [
            1 => 'مدير إدارة كهرباء رئيسية (حتى 1 مليون ر.س)',
            2 => 'رئيس القطاع — نائب الرئيس للتوزيع وخدمات المشتركين (حتى 10 مليون ر.س)',
            3 => 'نائب الرئيس التنفيذي للتوزيع (حتى 50 مليون ر.س)',
            4 => 'الرئيس التنفيذي (أكثر من 50 مليون ر.س)',
        ];
        return [
            'level'                => $labels[$tier],
            'tier'                 => $tier,
            'tech_report_required' => $needsTechReport,
            'note'                 => $needsTechReport
                ? 'التعديل يتجاوز 30%: يلزم إعداد «تقرير فني» وترتفع صلاحية الاعتماد درجة.'
                : 'صلاحية الاعتماد وفق إجراء (3-2-2) لقيمة المقايسة.',
        ];
    }

    /**
     * Engineer-instruction Cable Allowances Calculator (K-08 — كشف النهايات والسماحات v4).
     * Clearly separated from billed cable pulling ("حسب تعليمات المهندس — بلا رقم بند").
     *
     * Rules (4–5 Dec 2026):
     *  - Weld point (SP): 2.0m/point (1m per side)
     *  - MV splice: 3.0m
     *  - LV feeder splice: fixed owner rule 5.0m per joint = 2.5m per end (RN-020, K-08 — no per-order rate;
     *    $lvAllowanceM is kept for the signature and ignored: the rate is always LV_ALLOWANCE_PER_JOINT_M)
     *  - LV ends count = LV joints × 2 (across 70 / 185 / 300 mm²)
     *  - MV 500 feeder end: 3.0m
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $ocrResults
     * @param array{lv_70?:float,lv_185?:float,lv_300?:float,sp_count?:int,mv_500_ends?:float,mv_splices?:float} $overrides
     * @return array<string, mixed>
     */
    public static function computeCableAllowances(
        array $boqItems,
        array $ocrResults,
        float $lvAllowanceM = 5.0,
        array $overrides = []
    ): array {
        $lvRate = self::LV_ALLOWANCE_PER_JOINT_M; // fixed 5 m rule (RN-020); every caller passes this constant
        $lvJoints = 0.0;
        $mv500Ends = 0.0;
        $spFromBoq = 0.0;
        foreach ($boqItems as $bi) {
            $c = strtoupper(trim((string)$bi['item_code']));
            $q = (float)$bi['quantity'];
            if ($c === '305010101' || $c === '305010102') {
                $lvJoints += $q;
            } elseif ($c === '305020402') {
                $mv500Ends += $q;
            } elseif ($c === '305020102') {
                $spFromBoq += $q;
            }
        }
        $spFromOcr = 0;
        foreach ($ocrResults as $o) {
            $items = json_decode((string)($o['extracted_items_json'] ?? '[]'), true) ?: [];
            foreach ($items as $it) {
                if (preg_match('/^SP:\s*count=(\d+)/', (string)($it['context'] ?? ''), $m)) {
                    $spFromOcr = max($spFromOcr, (int)$m[1]);
                }
            }
        }

        $lv70  = isset($overrides['lv_70']) ? max(0.0, (float)$overrides['lv_70']) : 0.0;
        $lv185 = isset($overrides['lv_185']) ? max(0.0, (float)$overrides['lv_185']) : 0.0;
        $lv300 = isset($overrides['lv_300']) ? max(0.0, (float)$overrides['lv_300']) : 0.0;
        if (($lv70 + $lv185 + $lv300) > 0) {
            $lvJoints = round($lv70 + $lv185 + $lv300, 2);
        }
        if (isset($overrides['mv_500_ends'])) {
            $mv500Ends = max(0.0, (float)$overrides['mv_500_ends']);
        }
        $spCount = isset($overrides['sp_count'])
            ? max(0, (int)$overrides['sp_count'])
            : max((int)round($spFromBoq), $spFromOcr);
        $mvSplices = isset($overrides['mv_splices']) ? max(0.0, (float)$overrides['mv_splices']) : 0.0;

        $lvEndsCount = (int)round($lvJoints * 2.0);
        $lvEndsM = round($lvJoints * $lvRate, 2);   // fixed 5m per LV feeder joint (2.5m per end, RN-020)
        $mvEndsM = round($mv500Ends * 3.0, 2);      // 3m per MV 500 termination
        $mvSplM  = round($mvSplices * 3.0, 2);      // 3m per MV splice
        $spM     = round($spCount * 2.0, 2);        // 1m per side = 2m per SP weld point
        $totalM  = round($lvEndsM + $mvEndsM + $mvSplM + $spM, 2);

        return [
            'lv_ends_m'         => $lvEndsM,
            'mv_ends_m'         => $mvEndsM,
            'mv_splice_m'       => $mvSplM,
            'sp_m'              => $spM,
            'total_allowance_m' => $totalM,
            'sp_count'          => $spCount,
            'mv_500_ends'       => $mv500Ends,
            'mv_splices'        => $mvSplices,
            'lv_joints'         => $lvJoints,
            'lv_ends_count'     => $lvEndsCount,
            'lv_breakdown'      => ['70' => $lv70, '185' => $lv185, '300' => $lv300],
            'rates'             => [
                'lv_feeder_m' => $lvRate,
                'mv_splice_m' => 3.0,
                'mv_500_end_m' => 3.0,
                'weld_sp_m'   => 2.0,
            ],
            'billing_note'      => 'حسب تعليمات المهندس — بلا رقم بند (خارج البنود المفوترة)',
        ];
    }

    /**
     * Loads empirically mined WO Type -> BOQ / Material frequency rules from real historical SEC certificates.
     *
     * @return array<string, mixed>|null
     */
    public static function historicalRulesForType(string $woType): ?array
    {
        static $cache = null;
        if ($cache === null) {
            $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'historical_wo_rules.json';
            $cache = is_file($path) ? (json_decode((string)file_get_contents($path), true) ?: []) : [];
        }
        $key = trim($woType);
        return ($key !== '' && isset($cache[$key]) && is_array($cache[$key])) ? $cache[$key] : null;
    }

    /**
     * Reverse Suggestion Engine (العكس: اقتراح مواد SAP المتوقعة من بنود بيان الأعمال) — ROADMAP 3.0B / RN-011, three
     * levels. The candidates of an item on the order: the materials tied to it in material_item_links
     * (MaterialLinkRepository::reverseLinks — the material's own work only, active / proposed / conflict) + the code map
     * (MATERIAL_TO_BOQ_MAP, its excluded WO types respected) for a material the table has not decided for that item.
     * No candidate, or one of them already in the order's materials = no line (the item is covered or has no material).
     *   - «ready»    (جاهز): one candidate, its link active in the table, ×1 (the quantity is the item's), and the material
     *                         has no other unsettled item (MaterialLinkRepository::otherItemsOf);
     *   - «click»    (بضغطة): one candidate otherwise (proposed / conflict / code map only / ×≠1 / another item) — the
     *                         person confirms it by the add button;
     *   - «question» (سؤال):  more than one candidate (e.g. 304010101 ← 8111005 70 mm² or 8111006 185 mm²): never a guess —
     *                         material_code '' and the candidates listed, no add button.
     * Every line carries its source (the link's source / «خريطة الأكواد») and the reason of its level. Without a links
     * repository the code map alone is read (one material = «click», several = «question»). A review aid only: nothing is
     * written by it.
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $materials
     * @return array<int, array{material_code:string,boq_code:string,expected_qty:float,label:string,level:string,level_label:string,reason:string,source:string,candidates:list<string>}>
     */
    public static function buildReverseMaterialSuggestions(array $boqItems, array $materials, ?MaterialLinkRepository $links = null,
        int $priceYear = 2026, string $woType = ''): array
    {
        $presentMats = [];
        foreach ($materials as $m) {
            $norm = ltrim(strtoupper(trim((string)($m['material_code'] ?? ''))), '0');
            if ($norm !== '') {
                $presentMats[$norm] = true;
            }
        }
        $mapByItem = []; // item => material => label
        foreach (self::MATERIAL_TO_BOQ_MAP as $matCode => $info) {
            if ($woType !== '' && in_array($woType, $info['exclude_wo_types'] ?? [], true)) {
                continue;
            }
            $mapByItem[(string)$info['boq_code']][ltrim((string)$matCode, '0')] = (string)$info['label'];
        }
        $qtyByItem = [];
        foreach ($boqItems as $bi) {
            $bc = strtoupper(trim((string)($bi['item_code'] ?? '')));
            if ($bc !== '') {
                $qtyByItem[$bc] = round(($qtyByItem[$bc] ?? 0.0) + (float)($bi['quantity'] ?? 0), 3);
            }
        }
        $levelLabels = ['ready' => 'جاهز', 'click' => 'بضغطة', 'question' => 'سؤال'];
        $n = static fn(float $v): string => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
        $out = [];
        foreach ($qtyByItem as $bc => $qty) {
            $bc = (string)$bc;
            if ($qty <= 0) {
                continue;
            }
            $cands = []; // material => [status, mult, source, label, relation]
            foreach ($links?->reverseLinks($bc, $priceYear, $woType) ?? [] as $r) {
                $mc = ltrim((string)$r['material_code'], '0');
                $st = (string)$r['status'];
                // one material, several rows (e.g. «تمديد» + «تنفيذ»): an unsettled row keeps it unsettled
                if (!isset($cands[$mc]) || ($cands[$mc]['status'] === 'active' && $st !== 'active')) {
                    $cands[$mc] = ['status' => $st, 'mult' => (float)$r['qty_multiplier'], 'relation' => (string)$r['relation'],
                        'source' => trim((string)$r['source']), 'label' => trim((string)$r['material_desc']) !== '' ? (string)$r['material_desc'] : (string)$r['item_desc']];
                }
            }
            foreach ($mapByItem[$bc] ?? [] as $mc => $label) {
                if (isset($cands[$mc])) {
                    continue;
                }
                // the table governs a material it has settled (an active / proposed row for any item): the map is its fallback only
                $state = $links?->linkState((string)$mc, $priceYear, $woType);
                if ($state === null || ($state['active'] === [] && $state['proposed'] === [])) {
                    $cands[$mc] = ['status' => 'map', 'mult' => 1.0, 'relation' => 'خريطة الأكواد', 'source' => 'خريطة الأكواد (SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP)', 'label' => $label];
                }
            }
            if ($cands === []) {
                continue;
            }
            $covered = array_values(array_filter(array_keys($cands), static fn($mc): bool => isset($presentMats[(string)$mc])));
            if ($covered !== []) {
                continue;
            }
            ksort($cands, SORT_STRING);
            $codes = array_map('strval', array_keys($cands));
            if (count($cands) > 1) {
                $out[] = ['material_code' => '', 'boq_code' => $bc, 'expected_qty' => $qty,
                    'label' => 'أكتر من مادة مربوطة بالبند: ' . implode(' / ', $codes),
                    'level' => 'question', 'level_label' => $levelLabels['question'],
                    'reason' => 'البند ' . $bc . ' مربوط بـ ' . count($cands) . ' مواد (' . implode('، ', $codes) . ') — اسأل المهندس أي مادة اتصرفت، من غير تخمين',
                    'source' => implode(' · ', array_map(static fn(string $mc, array $c): string => $mc . ': ' . mb_substr($c['source'], 0, 80, 'UTF-8'), $codes, $cands)),
                    'candidates' => $codes];
                continue;
            }
            $mc = $codes[0];
            $c = $cands[$mc];
            $mult = $c['mult'] > 0 ? $c['mult'] : 1.0;
            $expected = round($qty / $mult, 3);
            $other = ($links !== null && $c['status'] !== 'map') ? $links->otherItemsOf($mc, $bc, $priceYear) : [];
            $ready = $c['status'] === 'active' && abs($mult - 1.0) < 0.00005 && $other === [];
            $why = $ready
                ? 'ربط مؤكد في جدول ربط المواد (' . $c['relation'] . ') والكمية = كمية البند'
                : match (true) {
                    $c['status'] === 'map' => 'من خريطة الأكواد بس (مش في جدول ربط المواد) — أكّده',
                    $c['status'] !== 'active' => 'الربط في الجدول «' . $c['status'] . '» لسه ما اتأكدش — أكّده',
                    $other !== [] => 'المادة مربوطة كمان ببند تاني (' . implode('، ', array_unique(array_map(static fn(array $o): string => (string)$o['item_code'], $other))) . ') — أكّد',
                    default => 'المعامل ×' . $n($mult) . ' (الكمية = كمية البند ÷ المعامل) — أكّد',
                };
            $out[] = ['material_code' => $mc, 'boq_code' => $bc, 'expected_qty' => $expected, 'label' => $c['label'],
                'level' => $ready ? 'ready' : 'click', 'level_label' => $levelLabels[$ready ? 'ready' : 'click'],
                'reason' => $why, 'source' => mb_substr($c['source'], 0, 240, 'UTF-8'), 'candidates' => [$mc]];
        }
        return $out;
    }

    /**
     * S-12: Warehouse Return Suggestions (المخطط/المصروف − المنفذ > 0 ← سطر مرتجع مقترح لتبويب المواد).
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $materials
     * @return array<int, array{material_code:string,description:string,boq_code:string,disbursed_qty:float,executed_qty:float,suggested_return_qty:float,confidence_tier:string,source_id:string,reason:string}>
     */
    public static function buildReturnMaterialSuggestions(array $boqItems, array $materials): array
    {
        $boqByCode = [];
        foreach ($boqItems as $b) {
            $c = strtoupper(trim((string)$b['item_code']));
            $boqByCode[$c] = round(($boqByCode[$c] ?? 0.0) + (float)$b['quantity'], 3);
        }
        $out = [];
        foreach (ExcelParserService::withPlannedEstimate($materials) as $m) {
            $mc = ltrim(strtoupper(trim((string)($m['material_code'] ?? ''))), '0');
            $disb = (float)($m['disbursed_qty'] ?? 0);
            $ret = (float)($m['returned_qty'] ?? 0);
            if ($mc === '' || $disb <= 0 || $ret > 0 || !isset(self::MATERIAL_TO_BOQ_MAP[$mc])) {
                continue;
            }
            $boqCode = self::MATERIAL_TO_BOQ_MAP[$mc]['boq_code'];
            $exec = $boqByCode[$boqCode] ?? 0.0;
            if ($exec <= 0) {
                continue;
            }
            $diff = round($disb - $exec, 3);
            $isCable = str_starts_with($boqCode, '3040');
            if ($diff > ($isCable ? 10.0 : 0.5)) {
                $out[] = [
                    'material_code'        => (string)$m['material_code'],
                    'description'          => (string)($m['description'] ?? ''),
                    'boq_code'             => $boqCode,
                    'disbursed_qty'        => $disb,
                    'executed_qty'         => $exec,
                    'suggested_return_qty' => $diff,
                    'confidence_tier'      => 'B',
                    'source_id'            => 'S-12',
                    'reason'               => (empty($m['from_estimate']) ? 'المصروف' : 'المخطط') . " ({$disb}) − المنفذ بالبند {$boqCode} ({$exec}) = مرتجع مقترح ({$diff})",
                ];
            }
        }
        return $out;
    }

    /** The «الفارق / VAR.» column-header tooltip of the materials tab, print and Excel (owner 2026-12-09). */
    public const VAR_TOOLTIP = 'المنفذة − الفعلية (UDS)';

    /**
     * «الكمية المنفذة / EXEC.» of every material row (owner 2026-12-09): the order's surveyed BOQ quantity (الحصر =
     * wo_boq_items) of the item the material is keyed to, read back to the material. The keys are the material ↔ item
     * links the engine already uses: `material_item_links` (DB-1, when it is on and the order's links are given) else
     * MATERIAL_TO_BOQ_MAP (the same map as the reverse / return suggestions, its excluded WO types respected).
     * Never guessed: no key, more than one key, an item shared by two materials of the order (its quantity cannot be
     * split) or an item not in the survey = exec_qty null + exec_hint saying why. The one source of exec_qty: the screen,
     * the print and the Excel all read the rows this returns.
     * Owner 2026-12-09 («كل مادة ليها بند تنفيذ في العقد الموحد»): no key / more than one key is OUR key-table gap, not a
     * fact about the order — exec_hint stays empty (the cell shows «—» only) and the code goes to the developer list
     * (logUnmappedMaterial: error_log «مادة بدون ربط في جدول المفاتيح: <code>»); never a note on the order.
     *
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array<string, mixed>> $boqItems
     * @return array<int, array<string, mixed>> the same rows + exec_qty (?float), exec_boq_code (?string), exec_hint (string)
     */
    public static function withMaterialExec(array $materials, array $boqItems, string $woType, ?MaterialLinkRepository $links = null, int $priceYear = 2026): array
    {
        $boqQty = [];
        foreach ($boqItems as $b) {
            $c = strtoupper(trim((string)($b['item_code'] ?? '')));
            $boqQty[$c] = round(($boqQty[$c] ?? 0.0) + (float)($b['quantity'] ?? 0), 3);
        }
        $keysOf = static function (string $norm) use ($links, $woType, $priceYear): array {
            // the official execution item (migration 050, relation «تنفيذ») is the EXEC key whatever the links switch says
            $exec = $links?->execLink($norm, $priceYear, $woType);
            if ($exec !== null) {
                return [['item' => $exec['item_code'], 'mult' => (float)$exec['qty_multiplier']]];
            }
            if ($links !== null && self::$useMaterialLinks) {
                $db = [];
                foreach ($links->findActiveLinks($norm, $priceYear, $woType) as $dl) {
                    $mult = (float)($dl['qty_multiplier'] ?? 1.0);
                    $db[] = ['item' => strtoupper(trim((string)$dl['item_code'])), 'mult' => $mult > 0 ? $mult : 1.0];
                }
                if ($db !== []) {
                    return $db;
                }
            }
            $map = self::MATERIAL_TO_BOQ_MAP[$norm] ?? null;
            if ($map === null || in_array($woType, $map['exclude_wo_types'] ?? [], true)) {
                return [];
            }
            return [['item' => $map['boq_code'], 'mult' => 1.0]];
        };
        $keys = [];
        $itemOwners = [];
        foreach ($materials as $i => $m) {
            $norm = ltrim(strtoupper(trim((string)($m['material_code'] ?? ''))), '0');
            $keys[$i] = $norm === '' ? [] : $keysOf($norm);
            foreach ($keys[$i] as $k) {
                $itemOwners[$k['item']][$norm] = true;
            }
        }
        foreach ($materials as $i => $m) {
            $m['exec_qty'] = null;
            $m['exec_boq_code'] = null;
            $k = $keys[$i];
            if ($k === []) {
                $m['exec_hint'] = '';
                self::logUnmappedMaterial((string)($m['material_code'] ?? ''), 'مادة بدون ربط في جدول المفاتيح');
            } elseif (count($k) > 1) {
                $m['exec_hint'] = '';
                self::logUnmappedMaterial((string)($m['material_code'] ?? ''), 'مادة مربوطة بأكتر من بند في جدول المفاتيح ('
                    . implode('، ', array_column($k, 'item')) . ')');
            } elseif (count($itemOwners[$k[0]['item']]) > 1) {
                $m['exec_boq_code'] = $k[0]['item'];
                $m['exec_hint'] = 'البند ' . $k[0]['item'] . ' مربوط بأكتر من مادة على الأمر (' . implode('، ', array_keys($itemOwners[$k[0]['item']])) . ') — كميته المحصورة ما بتتقسمش';
            } elseif (!isset($boqQty[$k[0]['item']])) {
                $m['exec_boq_code'] = $k[0]['item'];
                $m['exec_hint'] = 'البند ' . $k[0]['item'] . ' مش موجود في الحصر';
            } else {
                $m['exec_boq_code'] = $k[0]['item'];
                $m['exec_qty'] = round($boqQty[$k[0]['item']] / $k[0]['mult'], 3);
                $m['exec_hint'] = 'من الحصر: البند ' . $k[0]['item'] . ($k[0]['mult'] != 1.0 ? ' ÷ ' . $k[0]['mult'] : '');
            }
            $materials[$i] = $m;
        }
        return $materials;
    }

    /** Codes already logged by logUnmappedMaterial in this request (one line per code). */
    private static array $unmappedLogged = [];

    /**
     * The developer list of material codes the key table cannot place (owner 2026-12-09: a mapping gap is ours, never a
     * warning on the order): one error_log line per code and request, «<why>: <code>».
     */
    public static function logUnmappedMaterial(string $code, string $why): void
    {
        $code = trim($code);
        if ($code === '' || isset(self::$unmappedLogged[$code])) {
            return;
        }
        self::$unmappedLogged[$code] = true;
        error_log('MI PRO ' . $why . ': ' . $code);
    }

    /**
     * «الفارق / VAR.» of a material row (owner 2026-12-09: «يكفي، في مقارنة أعمدة المواد في نموذج موازنة المواد بـ + أو -»):
     * EXEC − PLANNED (the UDS «الكمية الفعلية») as a signed number only — «+12», «−5», «0»; no wording. The unit's
     * decimals: a count unit (CalculationEngine::COUNT_UNITS) whole, anything else 2. Null when either side is not known.
     *
     * @return array{value:float,text:string,sign:int}|null
     */
    public static function materialVariance(?float $exec, ?float $planned, string $unit = ''): ?array
    {
        if ($exec === null || $planned === null) {
            return null;
        }
        $v = round($exec - $planned, 3);
        if (abs($v) < 0.0005) {
            return ['value' => 0.0, 'text' => '0', 'sign' => 0];
        }
        $whole = in_array(mb_strtoupper(trim($unit)), CalculationEngine::COUNT_UNITS, true) && abs($v - round($v)) < 0.0005;
        $num = number_format(abs($v), $whole ? 0 : 2, '.', ',');
        return $v > 0 ? ['value' => $v, 'text' => '+' . $num, 'sign' => 1] : ['value' => $v, 'text' => '−' . $num, 'sign' => -1];
    }

    /**
     * The quantity cells of one row of the materials frame (screen tabs/materials.php and the printout — review of
     * batch 2: no calculation in the templates): PLANNED = the UDS «الكمية الفعلية» (planned_qty); ISSUED = the
     * warehouse «المستخدم بالموقع» only (MaterialScreenFill::issuedEmpty → null, never the UDS «المصروفة»); RETURNED;
     * EXEC = the surveyed BOQ quantity through the material keys (exec_qty of withMaterialExec); VAR = EXEC − PLANNED
     * (materialVariance). A blank / missing value is null («—»), never 0.
     *
     * @param array<string, mixed> $mat
     * @return array{planned:?float, issued:?float, returned:?float, exec:?float, var:?array{value:float, text:string, sign:int}}
     */
    public static function materialFrameValues(array $mat, string $unit = ''): array
    {
        $num = static fn(string $k): ?float => isset($mat[$k]) && $mat[$k] !== null && $mat[$k] !== '' ? (float)$mat[$k] : null;
        $planned = $num('planned_qty');
        $exec = $num('exec_qty');
        $issued = MaterialScreenFill::issuedEmpty($mat) ? null : $num('disbursed_qty');
        return [
            'planned'  => $planned,
            'issued'   => $issued,
            'returned' => $num('returned_qty'),
            'exec'     => $exec,
            // RN-061 :60 (coordinator 2026-12-10): VAR = EXEC − (ISSUED when the warehouse statement has it, else PLANNED)
            'var'      => self::materialVariance($exec, $issued ?? $planned, $unit),
        ];
    }

    /** The CSS tone of a VAR cell by its sign (materialFrameValues()['var']; null = no figure). */
    public static function varianceTone(?array $var): string
    {
        $sign = $var === null ? 0 : (int)$var['sign'];
        return $sign > 0 ? 'rn061-var-pos' : ($sign < 0 ? 'rn061-var-neg' : 'rn061-var-zero');
    }

    /** The item families whose quantity is the material's as-built (ADR-154): cable laying 304*, joints / terminations 305*. */
    public const ASBUILT_ITEM_PREFIXES = ['304', '305'];

    /**
     * GIS survey items that are a suggestion only on a 2021 order (golden exam 2026-12-09: none of the 23 approved 2021
     * certificates bills them — 102000003 meter survey S-06 on 8 meter orders, 102000002 equipment survey S-03 / S-06 on
     * 5 orders). 2026 orders unchanged (no evidence).
     */
    public const GIS_SURVEY_2021_SUGGEST_ONLY = ['102000002', '102000003'];

    /**
     * Phase 1 (audit §3a, 2026-12-10): the inference paths with no direct proof of the quantity — a suggestion only (tier C,
     * applied by a click, never staged by auto-prepare), with the site question that would prove it (the S-11 pattern).
     */
    public const SO_MAT_GROUP = 'الكمية من كود مجموعة المادة مش من رقم المادة نفسه — أكّد البند والكمية من الموقع';
    public const SO_DESCRIPTION = 'الكمية مستنتجة من وصف المادة مش من ربط مؤكد — أكّد البند والكمية من الموقع';
    public const SO_BASE = 'القاعدة مستنتجة من صرف المعدة — اتعملت قاعدة جديدة ولا اتركبت على قاعدة موجودة؟ (سؤال للموقع)';
    /** A fibreglass cabinet's base (S-01 pillar branch, S-04 swap — batch 33 review LOW): billed only when one was built. */
    public const SO_FIBER_BASE = 'قاعدة الكبينة الألياف بتتحسب بس لو اتعملت (تركيبها شامل الجزء السفلي — الملحق R505 / R525)';
    public const SO_GIS = 'الرفع المساحي مستنتج من المعدة — اتعمل رفع GIS فعلاً؟ (سؤال للموقع)';
    public const SO_GIS_TYPE = 'الرفع المساحي مستنتج من نوع الأمر بس — كام عداد اترفع فعلاً؟ (سؤال للموقع)';
    public const SO_EARTHING = 'التأريض مستنتج من عدد المعدات — اتعمل تأريض جديد ولا موجود؟ (سؤال للموقع)';
    public const SO_SP = 'نقط SP على الكروكي مش عدد وصلات مؤكد — كام وصلة اتعملت؟ (سؤال للموقع)';
    public const SO_PILLAR_INSTALL = 'تركيب اللوحة من ربط المادة — أكّد إن اللوحة اتركبت وعددها (سؤال للموقع)';
    public const PILLAR_INSTALL_CATEGORY = 'تركيب اللوحة (ربط المادة)';
    /** The lab card of an order whose attached certificate is not read by the current reader: no number at all. */
    public const LAB_REREAD_REASON = 'أعد قراءة الشهادة: شهادة المختبر مرفقة على الأمر وما اتقرتش (تبويب المستندات ← «أعد القراءة») — كمية المختبر من الشهادة بس';
    public const SO_CROSSING = 'مواسير العبور من ملصقات NXmP على الكروكي — أكّد عدد المواسير وطولها من الموقع';
    public const SO_PERMITS = 'تصاريح بلدي المقروءة مش بالضرورة تصاريح عمل SEC اتقفلت — أكّد (Q-01)';
    public const SO_SLD = 'بند الصندوق من خانات صندوق الـ S.L.D على الرسم — أكّد نوع الصندوق وعدد العدادات من الموقع';

    /**
     * Batch 27 (owner's guide v2 p2 §2 «أكواد صناديق S.L.D»): the meter-box item of ONE box drawn on the S.L.D — four
     * cells → 501010005; four cells holding three meters → 501010004; a CT meter → 501010002; the mark × = a new box (the
     * item), the arrow = an existing box (no supply item). Any other box (1 / 2 cells — the guide gives no code) → null,
     * never guessed. Pure; the input is one «SLD_BOX:» item (sldBoxFromContext).
     *
     * @param array{cells:int, meters:?int, ct:bool, mark:string} $box mark = 'new' (×) / 'existing' (arrow) / '' (not read)
     * @return array{code:string, why:string}|null
     */
    public static function sldBoxItem(array $box): ?array
    {
        if (($box['mark'] ?? '') !== 'new') {
            return null; // an existing box (arrow) or a mark not read: no supply item
        }
        if (!empty($box['ct'])) {
            return ['code' => '501010002', 'why' => 'عداد CT'];
        }
        if ((int)($box['cells'] ?? 0) === 4) {
            return ($box['meters'] ?? null) === 3 ? ['code' => '501010004', 'why' => 'أربع خانات فيها 3 عدادات'] : ['code' => '501010005', 'why' => 'أربع خانات'];
        }
        return null;
    }

    /**
     * Batch 27: one S.L.D box as an OCR / reader item gives it — context «SLD_BOX: cells=4 meters=3 ct=0 mark=new
     * ref=<the drawing cell>» (meters / ct / ref optional). null = not such an item.
     *
     * @return array{cells:int, meters:?int, ct:bool, mark:string, ref:string}|null
     */
    public static function sldBoxFromContext(string $ctx): ?array
    {
        if (preg_match('/^SLD_BOX:\s*(.*)$/u', $ctx, $m) !== 1) {
            return null;
        }
        $kv = [];
        foreach (preg_split('/\s+(?=[a-z]+=)/u', trim($m[1])) ?: [] as $pair) {
            if (preg_match('/^([a-z]+)=(.*)$/u', $pair, $pm) === 1) {
                $kv[$pm[1]] = trim($pm[2]);
            }
        }
        if (!isset($kv['cells']) || !ctype_digit($kv['cells'])) {
            return null;
        }
        return ['cells' => (int)$kv['cells'], 'meters' => isset($kv['meters']) && ctype_digit($kv['meters']) ? (int)$kv['meters'] : null,
            'ct' => ($kv['ct'] ?? '0') === '1', 'mark' => in_array($kv['mark'] ?? '', ['new', 'existing'], true) ? $kv['mark'] : '', 'ref' => (string)($kv['ref'] ?? '')];
    }

    /** The suggestion category of a line billed from the package material list (kept short: source_ref is VARCHAR(180)). */
    public const ASBUILT_CATEGORY = 'المنفذ من قائمة مواد الحزمة (ADR-154)';

    public static function isAsbuiltItem(string $itemCode): bool
    {
        foreach (self::ASBUILT_ITEM_PREFIXES as $p) {
            if (str_starts_with(trim($itemCode), $p)) {
                return true;
            }
        }
        return false;
    }

    /**
     * ADR-020 (owner reference engine, engine/rules.py:244-249, amended 2026-11-25): a cable whose planned quantity is 0 is
     * not billed in its laying item (304*) even when it was laid (252062016); unplanned joints / terminations (305*) ARE
     * billed (252017451 8121150 planned 0 / actual 7 → 305020102 = 7). An unknown planned (null) is not 0.
     */
    public static function isUnplannedCable(string $itemCode, ?float $planned): bool
    {
        return str_starts_with(trim($itemCode), '304') && $planned !== null && $planned <= 0.0005;
    }

    /**
     * The quantity a material bills in $itemCode (task «−65%», ADR-154): a 304* / 305* item takes the «الكمية المنفذة /
     * Actual Quantity» of the package material list (PackageMaterialList) × the link multiplier — no allowance; a material
     * the list does not carry (or carries twice with different figures) is not billed (status missing / conflict, rule
     * V-48). With no readable list on the order the quantity stays $fallbackQty (the SAP net / UDS planned, as before) and
     * the status is no_list (rule V-48 says the as-built source is missing). ADR-020 applies to both (status unplanned,
     * rule V-49). Any other item: $fallbackQty, status other.
     *
     * @param array{found:bool, rows:array<string, array<string, mixed>>, conflicts:array<string, string>} $list PackageMaterialList::fromOcrResults
     * @return array{qty:?float, status:string, note:string}
     */
    public static function asbuiltQuantity(string $itemCode, string $normMaterial, float $fallbackQty, float $mult, ?float $plannedStored, array $list): array
    {
        if (!self::isAsbuiltItem($itemCode)) {
            return ['qty' => $fallbackQty, 'status' => 'other', 'note' => ''];
        }
        $mult = $mult > 0 ? $mult : 1.0;
        if (!empty($list['found'])) {
            if (isset($list['conflicts'][$normMaterial])) {
                return ['qty' => null, 'status' => 'conflict', 'note' => 'قائمة مواد الحزمة فيها رقمين مختلفين للمادة'];
            }
            $row = $list['rows'][$normMaterial] ?? null;
            // batch 31 (A2): a listed material whose «المنفذ» was not read (or whose row did not check) is entered by the
            // employee — never guessed, never 0; on a list with a row whose material was not read, a material not found may
            // be that row: entered too, not «not on the list»
            if ($row === null && isset($list['unread'][$normMaterial])) {
                return ['qty' => null, 'status' => 'unread', 'note' => 'غير مقروء في قائمة مواد الحزمة (' . $list['unread'][$normMaterial]['where'] . '): أدخل المنفذ'];
            }
            if ($row === null && !empty($list['partial'])) {
                return ['qty' => null, 'status' => 'unread', 'note' => 'قائمة مواد الحزمة فيها صف ما اتقراش (' . implode('، ', $list['partial']) . '): أدخل منفذ المادة لو كانت عليها'];
            }
            if ($row === null) {
                return ['qty' => null, 'status' => 'missing', 'note' => 'المادة مش في قائمة مواد الحزمة (المنفذ غير مدخل)'];
            }
            if ((float)$row['actual'] > 0 && self::isUnplannedCable($itemCode, (float)$row['planned'])) {
                return ['qty' => null, 'status' => 'unplanned', 'note' => 'كابل غير مخطط (ADR-020)'];
            }
            return ['qty' => round((float)$row['actual'] * $mult, 3), 'status' => 'asbuilt', 'note' => PackageMaterialList::provenance($row)];
        }
        if ($fallbackQty > 0 && self::isUnplannedCable($itemCode, $plannedStored)) {
            return ['qty' => null, 'status' => 'unplanned', 'note' => 'كابل غير مخطط (ADR-020)'];
        }
        return ['qty' => $fallbackQty, 'status' => 'no_list',
            'note' => 'مفيش «قائمة مواد الحزمة» (عمود المنفذ) في مستندات الأمر — الكمية مؤقتاً من صافي المواد، راجعها على المنفذ'];
    }

    /**
     * The order's material rows as the as-built sees them (ADR-154), for the rules that read quantities (V-42): a material
     * the package material list carries counts its «الكمية المنفذة» (net = disbursed = actual; 0 = not executed), a
     * listed material the order has no row for is added (description '' — the caller fills it from the catalog); rows
     * stay as they are when there is no readable list.
     *
     * @param array<int, array<string, mixed>> $materials
     * @param array{found:bool, rows:array<string, array<string, mixed>>} $list
     * @return array<int, array<string, mixed>>
     */
    public static function withAsbuilt(array $materials, array $list): array
    {
        if (empty($list['found'])) {
            return $materials;
        }
        $seen = [];
        foreach ($materials as $i => $m) {
            $norm = ltrim(strtoupper(trim((string)($m['material_code'] ?? ''))), '0');
            $r = $list['rows'][$norm] ?? null;
            if ($r === null) {
                continue;
            }
            // one as-built per code: the first row carries it, the other rows of the code count 0
            $a = isset($seen[$norm]) ? 0.0 : (float)$r['actual'];
            $seen[$norm] = true;
            $materials[$i]['net_qty'] = $a;
            $materials[$i]['disbursed_qty'] = $a;
            $materials[$i]['returned_qty'] = 0.0;
        }
        foreach ($list['rows'] as $norm => $r) {
            if (!isset($seen[(string)$norm])) {
                $materials[] = ['material_code' => (string)$r['code'], 'description' => '', 'unit' => (string)$r['unit'],
                    'planned_qty' => (float)$r['planned'], 'disbursed_qty' => (float)$r['actual'], 'returned_qty' => 0.0,
                    'net_qty' => (float)$r['actual'], 'from_package_list' => true];
            }
        }
        return $materials;
    }

    /**
     * Rules V-48 / V-49 (pure): the order's materials whose 304* / 305* item cannot take the as-built — V-48 «missing»
     * (no readable package material list on the order while a material bills a 304* / 305* item from its net, or the list
     * does not carry the material / carries it twice) and V-49 «unplanned» (ADR-020: an unplanned cable, its laying item
     * not billed). `notBilled` = the material codes (no leading zeros) whose 304* / 305* item the engine does not bill
     * (V-42 does not ask for their laying item). The keys: active material_item_links (when on) else MATERIAL_TO_BOQ_MAP —
     * the same as withMaterialExec. Batch 31 (A2): `unread` = a listed material whose «المنفذ» was not read (status unread:
     * not billed, the employee enters it — «غير مقروء: أدخله»).
     *
     * @param array<int, array<string, mixed>> $materials wo_materials rows through ExcelParserService::withPlannedEstimate
     * @param array{found:bool, rows:array<string, array<string, mixed>>, conflicts:array<string, string>} $list
     * @return array{missing:list<string>, unread:list<string>, unplanned:list<string>, notBilled:list<string>, found:bool}
     */
    public static function asbuiltIssues(array $materials, array $list, string $woType, ?MaterialLinkRepository $links = null, int $priceYear = 2026): array
    {
        $keysOf = static function (string $norm) use ($links, $woType, $priceYear): array {
            // the official execution item (migration 050, relation «تنفيذ») is the EXEC key whatever the links switch says
            $exec = $links?->execLink($norm, $priceYear, $woType);
            if ($exec !== null) {
                return [['item' => $exec['item_code'], 'mult' => (float)$exec['qty_multiplier']]];
            }
            if ($links !== null && self::$useMaterialLinks) {
                $db = [];
                foreach ($links->findActiveLinks($norm, $priceYear, $woType) as $dl) {
                    $mult = (float)($dl['qty_multiplier'] ?? 1.0);
                    $db[] = ['item' => strtoupper(trim((string)$dl['item_code'])), 'mult' => $mult > 0 ? $mult : 1.0];
                }
                if ($db !== []) {
                    return $db;
                }
            }
            $map = self::MATERIAL_TO_BOQ_MAP[$norm] ?? null;
            if ($map === null || in_array($woType, $map['exclude_wo_types'] ?? [], true)) {
                return [];
            }
            return [['item' => $map['boq_code'], 'mult' => 1.0]];
        };
        $mats = []; // norm => [net, planned]
        foreach ($materials as $m) {
            $norm = ltrim(strtoupper(trim((string)($m['material_code'] ?? ''))), '0');
            if ($norm === '') {
                continue;
            }
            $net = (float)($m['net_qty'] ?? ((float)($m['disbursed_qty'] ?? 0) - (float)($m['returned_qty'] ?? 0)));
            $pl = $m['planned_qty'] ?? null;
            $mats[$norm] = ['net' => ($mats[$norm]['net'] ?? 0.0) + $net,
                'planned' => ($pl === null || $pl === '') ? ($mats[$norm]['planned'] ?? null) : (float)$pl + (float)($mats[$norm]['planned'] ?? 0.0)];
        }
        if (!empty($list['found'])) {
            foreach ($list['rows'] as $norm => $r) {
                $mats[(string)$norm] ??= ['net' => 0.0, 'planned' => (float)$r['planned']];
            }
            foreach (array_keys($list['conflicts']) as $norm) {
                $mats[(string)$norm] ??= ['net' => 0.0, 'planned' => null];
            }
            foreach ((array)($list['unread'] ?? []) as $norm => $u) {
                $mats[(string)$norm] ??= ['net' => 0.0, 'planned' => null];
            }
        }
        $n = static fn(float $v): string => PackageMaterialList::fmt($v);
        $missing = [];
        $unread = [];
        $unplanned = [];
        $notBilled = [];
        foreach ($mats as $norm => $mv) {
            $norm = (string)$norm;
            foreach ($keysOf($norm) as $k) {
                if (!self::isAsbuiltItem($k['item'])) {
                    continue;
                }
                $listed = !empty($list['found']) && (isset($list['rows'][$norm]) || isset($list['conflicts'][$norm]) || isset($list['unread'][$norm]));
                if (!$listed && $mv['net'] <= 0.0005) {
                    continue; // nothing on the order bills it
                }
                $b = self::asbuiltQuantity($k['item'], $norm, max(0.0, $mv['net']), $k['mult'], $mv['planned'], $list);
                if ($b['status'] === 'missing' || $b['status'] === 'conflict') {
                    $missing[] = "{$norm} (البند {$k['item']}): " . ($b['status'] === 'conflict' ? $list['conflicts'][$norm] : $b['note'] . ' · صافي المواد ' . $n($mv['net']));
                    $notBilled[] = $norm;
                } elseif ($b['status'] === 'unread') {
                    $unread[] = "{$norm} (البند {$k['item']}): " . $b['note'];
                    $notBilled[] = $norm;
                } elseif ($b['status'] === 'no_list') {
                    $missing[] = "{$norm} (البند {$k['item']}): الكمية مؤقتاً {$n($mv['net'])} من صافي المواد";
                } elseif ($b['status'] === 'unplanned') {
                    $actual = !empty($list['found']) ? (float)($list['rows'][$norm]['actual'] ?? 0) : $mv['net'];
                    $unplanned[] = "{$norm} (البند {$k['item']}): المخطط 0 والمنفذ {$n($actual)}";
                    $notBilled[] = $norm;
                } elseif ($b['status'] === 'asbuilt' && (float)$b['qty'] <= 0.0005) {
                    $notBilled[] = $norm; // as-built 0: not executed, no laying item asked for
                }
            }
        }
        return ['missing' => array_values(array_unique($missing)), 'unread' => array_values(array_unique($unread)), 'unplanned' => array_values(array_unique($unplanned)),
            'notBilled' => array_values(array_unique($notBilled)), 'found' => !empty($list['found'])];
    }

    /**
     * Records engineer feedback (applied / edited / rejected with mandatory short reason)
     * into wo_suggestion_feedback + audit_events, and notifies LearningService if available.
     */
    public function recordFeedback(
        int $workOrderId,
        string $woType,
        string $itemCode,
        string $sourceId,
        string $confidenceTier,
        string $action,
        ?string $rejectionReason,
        float $suggestedQty,
        ?float $finalQty,
        string $sourceHash,
        int $actorId,
        string $actorRole
    ): void {
        if (!in_array($action, ['applied', 'edited', 'rejected'], true)) {
            return;
        }
        if (!in_array($confidenceTier, ['A', 'B', 'C', 'D'], true)) {
            $confidenceTier = 'B';
        }
        $cleanReason = $rejectionReason !== null ? trim($rejectionReason) : null;
        if ($action === 'rejected' && ($cleanReason === null || $cleanReason === '')) {
            throw new \InvalidArgumentException('يجب اختيار سبب الرفض من القائمة (غير منفَّذ، مكرر، خارج نطاق الأمر، الكمية خطأ).');
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO wo_suggestion_feedback (
                work_order_id, wo_type, item_code, source_id, confidence_tier,
                action, rejection_reason, suggested_qty, final_qty, source_hash, actor_id
            ) VALUES (
                :wo, :wt, :code, :sid, :tier,
                :act, :reason, :sqty, :fqty, :shash, :uid
            )
        ");
        $stmt->execute([
            ':wo'     => $workOrderId,
            ':wt'     => Helpers::strSub($woType, 0, 20),
            ':code'   => Helpers::strSub(strtoupper(trim($itemCode)), 0, 40),
            ':sid'    => Helpers::strSub($sourceId, 0, 30),
            ':tier'   => $confidenceTier,
            ':act'    => $action,
            ':reason' => $cleanReason !== null ? Helpers::strSub($cleanReason, 0, 120) : null,
            ':sqty'   => round($suggestedQty, 3),
            ':fqty'   => $finalQty !== null ? round($finalQty, 3) : null,
            ':shash'  => Helpers::strSub($sourceHash, 0, 64),
            ':uid'    => $actorId,
        ]);

        $this->auditLogger->log(
            $workOrderId,
            'suggestion.' . $action,
            $actorId,
            $actorRole,
            ['item_code' => $itemCode, 'source_id' => $sourceId, 'tier' => $confidenceTier, 'suggested_qty' => $suggestedQty],
            ['final_qty' => $finalQty, 'rejection_reason' => $cleanReason],
            $action === 'rejected'
                ? "رفض المقترح {$itemCode} ({$sourceId}) — السبب: {$cleanReason}"
                : "تطبيق/تعديل المقترح {$itemCode} ({$sourceId})"
        );

        // Hook into Continuous Learning Engine (Stage 8) whenever present
        if (class_exists(LearningService::class)) {
            $learner = new LearningService($this->pdo, $this->auditLogger);
            if ($action === 'rejected' && $cleanReason !== null) {
                $learner->onSuggestionRejected($woType, strtoupper(trim($itemCode)), $cleanReason, $actorId, $actorRole);
            } elseif ($action === 'edited' && $finalQty !== null) {
                $learner->onSuggestionEdited($woType, strtoupper(trim($itemCode)), $suggestedQty, $finalQty, $actorId, $actorRole);
            }
        }
    }

    /**
     * DB-1: read material_item_links before the code map. Off until the owner has reviewed the table (2026-12-08) and the
     * engine merges both sources: today one active link hides every other rule of that material.
     */
    public static bool $useMaterialLinks = false;

    /** The switch of S-04 «items by work type»: is_active of its rules row (versioned). No row = on. */
    private function historySuggestionsOn(): bool
    {
        $on = $this->pdo->query("SELECT is_active FROM rules WHERE rule_id = 'S-04'")->fetchColumn();
        return $on === false || (int)$on === 1;
    }

    public function __construct(
        private readonly PDO $pdo,
        private readonly CatalogRepository $catalogRepo,
        private readonly BoqRepository $boqRepo,
        private readonly AuditLogger $auditLogger
    ) {
    }

    /**
     * The SEC description of a material code (no leading zeros) for a row the order has only on the package material
     * list (whose description column is not read): sec_materials_catalog (the code, or its «90…» catalog form), else the
     * description kept in material_item_links. '' when neither has it (the code map still places the material).
     */
    private function catalogDescription(string $norm): string
    {
        try {
            $st = $this->pdo->prepare('SELECT description FROM sec_materials_catalog WHERE material_code IN (?, ?) ORDER BY LENGTH(material_code) LIMIT 1');
            $st->execute([$norm, '90' . $norm]);
            $d = $st->fetchColumn();
            if ($d === false || trim((string)$d) === '') {
                $st = $this->pdo->prepare("SELECT material_desc FROM material_item_links WHERE material_code = ? AND material_desc <> '' LIMIT 1");
                $st->execute([$norm]);
                $d = $st->fetchColumn();
            }
            return $d === false ? '' : trim((string)$d);
        } catch (\Throwable) {
            return ''; // an older schema without one of the tables
        }
    }

    /**
     * Auto-fills ONLY empty metadata fields on a work order using OCR text, SAP materials, and BOQ items.
     * Never overwrites existing non-empty user values (Principle 4 & 5). The contract number / price year come from
     * أولاب (OLAP) only (batch 25 M3); none = `contract_unknown` + an alert «عقد غير معروف».
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $ocrResults
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array<string, mixed>> $trenchRows
     * @return array{updated_fields:array<string,string>, provenance:array<string,string>, alerts:list<string>, contract_unknown:bool}
     */
    public function autoFillOrderMetadata(
        array $order,
        array $ocrResults,
        array $materials,
        array $trenchRows
    ): array {
        $orderId = (int)$order['id'];
        $updates = [];
        $provenance = [];

        $combinedText = '';
        $detectedType = null;
        $typeSourceDoc = 'ترويسة المستندات';
        foreach ($ocrResults as $o) {
            $combinedText .= "\n" . (string)($o['extracted_text'] ?? '');
            if ($detectedType === null && !empty($o['detected_wo_type'])) {
                $detectedType = (string)$o['detected_wo_type'];
                $typeSourceDoc = (string)($o['original_name'] ?? 'OCR');
            }
        }

        // 1. WO Type (if missing or 'غير محدد')
        $curType = trim((string)($order['wo_type'] ?? ''));
        if (($curType === '' || $curType === 'غير محدد') && $detectedType !== null) {
            $updates['wo_type'] = $detectedType;
            $provenance['wo_type'] = "مستخرج من {$typeSourceDoc}";
        }

        // 2. Contract No + Price Year — batch 25 M3 (coordinator 2026-12-10): ONLY from أولاب (OLAP) or the order header;
        //    never from the permits / attachment text, never the 4400023690 default; an existing value (OLAP or manual) is
        //    never overwritten. No contract anywhere = «عقد غير معروف» + an alert; the order stays unpriced (no contract and
        //    no stored year → CatalogRepository::isPriced() false, every price NULL) until OLAP or a person gives it.
        $alerts = [];
        $contractUnknown = false;
        $curContract = trim((string)($order['contract_no'] ?? ''));
        if ($curContract === '') {
            $olapContract = WorkOrderRepository::olapContractFor($this->pdo, (string)($order['wo_number'] ?? ''), (string)($order['wo_type'] ?? ''));
            if ($olapContract !== null) {
                $updates['contract_no'] = $olapContract;
                $provenance['contract_no'] = 'تقرير أولاب (OLAP) — أمر ' . (string)($order['wo_number'] ?? '');
                $olapYear = CatalogRepository::contractPriceYear(['contract_no' => $olapContract]);
                if ($olapYear !== null && trim((string)($order['price_year'] ?? '')) === '') {
                    $updates['price_year'] = (string)$olapYear;
                    $updates['price_list_ref'] = CatalogRepository::priceListRef($olapYear);
                    $provenance['price_year'] = 'مربوط بعقد أولاب ' . $olapContract;
                }
            } else {
                $contractUnknown = true;
                $alerts[] = CatalogRepository::UNKNOWN_CONTRACT_LABEL . ': رقم العقد مش على رأس الأمر ولا في تقرير أولاب (OLAP) — التسعير واقف للأمر ده لحد ما العقد يتحدد'
                    . ' (ما بيتاخدش من التصاريح ولا نص المرفقات، ومفيش عقد افتراضي).';
            }
        }

        // 3. Station No (detect S-7489, S/13635, محطة 45133, etc.)
        $curStation = trim((string)($order['station_no'] ?? ''));
        if ($curStation === '' && $combinedText !== '') {
            if (preg_match('/\bS[-\/](\d{3,6})\b/i', $combinedText, $sm)) {
                $updates['station_no'] = 'S-' . $sm[1];
                $provenance['station_no'] = 'ترويسة الكروكي / الأزبلت';
            } elseif (preg_match('/محط[ةه]\s*[:#\-]?\s*([A-Z0-9\-\/]{3,16})/iu', $combinedText, $sm)) {
                $cand = trim($sm[1]);
                if ($cand !== '0000' && $cand !== '0') {
                    $updates['station_no'] = $cand;
                    $provenance['station_no'] = 'ترويسة الكروكي / التصاريح';
                }
            }
        }

        // 4. Location / District (detect common Jeddah/KSA neighborhoods if blank)
        $curLoc = trim((string)($order['location'] ?? ''));
        if ($curLoc === '' && $combinedText !== '') {
            $districts = ['النزلة', 'الحمدانية', 'أبحر', 'الصفا', 'المروة', 'الروضة', 'السلامة', 'النعيم', 'الفيصلية', 'العزيزية', 'الجامعة', 'النسيم', 'السامر', 'الأجاويد', 'السنابل', 'بريمان', 'ذهبان', 'رابغ', 'مكة', 'الطائف', 'الرياض'];
            foreach ($districts as $d) {
                if (mb_stripos($combinedText, $d, 0, 'UTF-8') !== false) {
                    $updates['location'] = 'جدة — حي ' . $d;
                    $provenance['location'] = 'تصاريح الحفر / نص الكروكي';
                    break;
                }
            }
        }

        // 5. Project name = the description of the type code (owner 2026-12-09 «دا بيبقي وصف رمز امر العمل»), from the
        //    OLAP type dictionary — no more «حفريات بطول …» wording (that is a quantity, not a name)
        $curProj = trim((string)($order['project_name'] ?? ''));
        if ($curProj === '' || preg_match(WorkOrderRepository::AUTO_PROJECT_NAME_RE, $curProj) === 1) {
            $typeCode = trim((string)($updates['wo_type'] ?? $order['wo_type'] ?? ''));
            if ($typeCode !== '') {
                $tn = $this->pdo->prepare('SELECT type_name FROM olap_wo_types WHERE type_code = :t LIMIT 1');
                $tn->execute([':t' => $typeCode]);
                $typeName = trim((string)($tn->fetchColumn() ?: ''));
                if ($typeName !== '' && $typeName !== $curProj) {
                    $updates['project_name'] = Helpers::strSub($typeName, 0, 200);
                    $provenance['project_name'] = 'وصف رمز أمر العمل ' . $typeCode . ' (تقرير أولاب)';
                }
            }
        }

        if ($updates !== []) {
            $sets = [];
            $params = [':id' => $orderId];
            foreach ($updates as $col => $val) {
                $sets[] = "{$col} = :{$col}";
                $params[":{$col}"] = $val;
            }
            $sql = 'UPDATE work_orders SET ' . implode(', ', $sets) . ' WHERE id = :id';
            $this->pdo->prepare($sql)->execute($params);
        }

        return ['updated_fields' => $updates, 'provenance' => $provenance, 'alerts' => $alerts, 'contract_unknown' => $contractUnknown];
    }

    /**
     * Generates concrete, priced, provenance-backed BOQ suggestions from ALL order data:
     *  - SAP / Order Materials -> Cable pulling, straight joints, terminations, ducts, pillars, transformers
     *  - AutoCAD Sketch OCR -> SP joints, CP crossing PVC ducts
     *  - MV Terminations / Cables -> SEC Mandatory MV Wave & Partial Discharge Tests (311000016, 311000018)
     *  - Asphalt Trench Length -> SEC Soil/Asphalt Lab Tests (307010005, 307040001, 307040003)
     * Excludes any item code already present in the order's BOQ so suggestions stay clean & actionable.
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array<string, mixed>> $sapMatched
     * @param array<int, array<string, mixed>> $trenchRows
     * @param array<int, array<string, mixed>> $ocrResults
     * @return array<int, array{
     *   key:string,
     *   category:string,
     *   item_code:string,
     *   description:string,
     *   unit:string,
     *   quantity:float,
     *   contractor_unit_price:?float,
     *   consultant_unit_price:?float,
     *   estimated_total:float,
     *   reason:string,
     *   source_tag:string
     * }>
     */
    public function buildSuggestions(
        array $order,
        array $boqItems,
        array $materials,
        array $sapMatched,
        array $trenchRows,
        array $ocrResults
    ): array {
        $existingCodes = [];
        $boqQtyByCode = []; // summed per code (the derived rules L1 / P1 / M2 / D1 read quantities)
        foreach ($boqItems as $b) {
            $bCode = strtoupper(trim((string)$b['item_code']));
            $existingCodes[$bCode] = (float)$b['quantity'];
            $boqQtyByCode[$bCode] = ($boqQtyByCode[$bCode] ?? 0.0) + (float)$b['quantity'];
        }

        $orderId = (int)($order['id'] ?? 0);
        $woType = trim((string)($order['wo_type'] ?? ''));
        $priceYear = PricingService::detectPriceYear($order);
        $pricing = new PricingService($this->catalogRepo);

        // Load previously rejected suggestions for this order (suppressed unless source_hash changed)
        $rejectedHashes = [];
        if ($orderId > 0) {
            $rejStmt = $this->pdo->prepare("
                SELECT item_code, source_hash FROM wo_suggestion_feedback
                WHERE work_order_id = :wo AND action = 'rejected'
            ");
            $rejStmt->execute([':wo' => $orderId]);
            foreach ($rejStmt->fetchAll() as $rj) {
                $rejectedHashes[strtoupper((string)$rj['item_code']) . '|' . (string)$rj['source_hash']] = true;
            }
        }

        // Load continuous-learning stats (type_stats) ordered by frequency DESC for B->C downgrades & top-N historical suggestions
        $typeStatsByCode = [];
        if ($woType !== '') {
            $tsStmt = $this->pdo->prepare('SELECT * FROM type_stats WHERE wo_type = :wt ORDER BY frequency_pct DESC, occurrences DESC, id ASC');
            $tsStmt->execute([':wt' => $woType]);
            foreach ($tsStmt->fetchAll() as $tsr) {
                $typeStatsByCode[strtoupper((string)$tsr['item_code'])] = $tsr;
            }
        }

        $candidates = []; // keyed by resolved target item_code to merge duplicates cleanly
        $addCandidate = static function (
            string $code,
            float $qty,
            string $category,
            string $reason,
            string $sourceTag,
            string $sourceId = 'S-01',
            string $tier = 'B',
            string $sourceRefLink = '',
            array $rule = [],
            bool $unconfirmed = false,
            string $suggestOnlyWhy = ''
        ) use (&$candidates, $existingCodes, $typeStatsByCode, $priceYear): void {
            $code = strtoupper(trim($code));
            if ($qty <= 0 || isset($existingCodes[$code])) {
                return;
            }
            // decision ق1: a 2021 item cancelled from the 2026 contract (the lab items 307…, 301010225-272, 707…) is never
            // proposed on a 2026 order — whichever source (S-05 trench formula, a lab certificate read, history)
            if (CatalogRepository::isCancelledCodeForYear($code, $priceYear)) {
                return;
            }
            // B2 item 7 rule B: an alternative of the same kit already on the order — the other one is not suggested
            // (the difference is a warning, RulesEngine D-12D)
            if (self::replacementOnOrder($code, $existingCodes) !== []) {
                return;
            }
            if ($rule !== []) {
                // a derived supplementary rule (spec 2026-12-09): its id, status, formula and source travel with the card
                $reason .= ' · ' . self::supplementaryRuleNote($rule);
            }
            // Apply Learning Engine B->C auto-downgrade if flagged in type_stats (§7 #2)
            $effectiveTier = $tier;
            if ($effectiveTier === 'B' && !empty($typeStatsByCode[$code]['downgraded_to_c'])) {
                $effectiveTier = 'C';
                $reason .= ' · [تم خفض الفئة B←C تلقائياً بعد 3 رفضات متتالية]';
            }

            // Phase 1 (audit §3a, 2026-12-10): a card that was a suggestion only gives way to a source with its own proof —
            // the suggestion-only reading stays named beside it for comparison
            $replacedSoReason = '';
            if (isset($candidates[$code]) && $suggestOnlyWhy === '' && !empty($candidates[$code]['suggest_only_why'])) {
                $replacedSoReason = ' · [للمقارنة بس: ' . $candidates[$code]['reason'] . ']';
                unset($candidates[$code]);
            }
            if (!isset($candidates[$code])) {
                $candidates[$code] = [
                    'code'            => $code,
                    'qty'             => round($qty, 3),
                    'category'        => $category,
                    'reason'          => $reason . $replacedSoReason,
                    'source_tag'      => $sourceTag,
                    'source_id'       => $sourceId,
                    'merged_sources'  => [$sourceId],
                    'confidence_tier' => $effectiveTier,
                    'source_ref_link' => $sourceRefLink !== '' ? $sourceRefLink : ('?tab=' . ($sourceTag === 'sap' ? 'materials' : ($sourceTag === 'ocr' ? 'documents' : 'quantities'))),
                    'rule'            => $rule,
                ];
            } elseif ($suggestOnlyWhy !== '' && empty($candidates[$code]['suggest_only_why'])) {
                // Phase 1 (audit §3a, 2026-12-10): a suggestion-only source never changes a card that has its own proof —
                // not its quantity, not its tier, not its staging; it is named beside it for comparison only
                $candidates[$code]['reason'] .= ' · [للمقارنة بس: ' . $reason . ' — ' . $suggestOnlyWhy . ']';
                return;
            } else {
                if ($candidates[$code]['rule'] === [] && $rule !== []) {
                    $candidates[$code]['rule'] = $rule;
                }
                if (!in_array($sourceId, $candidates[$code]['merged_sources'], true)) {
                    // Merge from two distinct sources into 1 card (§4.4). Phase 1 (audit §3a #14, 2026-12-10): the card keeps
                    // the STRONGER of the two tiers and is never upgraded — two weak (tier C) inferences stay tier C (they
                    // used to become a stageable B card with no direct proof)
                    $candidates[$code]['merged_sources'][] = $sourceId;
                    $candidates[$code]['reason'] .= ' + ' . $reason;
                    $curT = $candidates[$code]['confidence_tier'];
                    $candidates[$code]['confidence_tier'] = min($curT, $effectiveTier); // 'A' < 'B' < 'C'
                    if ($qty > $candidates[$code]['qty']) {
                        $candidates[$code]['qty'] = round($qty, 3);
                    }
                } elseif ($candidates[$code]['source_tag'] === $sourceTag) {
                    $candidates[$code]['qty'] = round($candidates[$code]['qty'] + $qty, 3);
                    $candidates[$code]['reason'] .= ' + ' . $reason;
                }
            }
            // B2 item 7 rule A: a quantity from an unconfirmed material link (status «proposed» / «conflict» in
            // material_item_links) keeps the whole card at tier C, applied by a click only — never staged automatically
            // (BoqPreparationService::autoPrepare)
            if ($unconfirmed || !empty($candidates[$code]['link_unconfirmed'])) {
                $candidates[$code]['link_unconfirmed'] = true;
                $candidates[$code]['confidence_tier'] = 'C';
            }
            // a card kept as a suggestion only (a person applies it by a click; auto-prepare never stages it): the reason
            // is appended once
            if ($suggestOnlyWhy !== '' && empty($candidates[$code]['suggest_only_why'])) {
                $candidates[$code]['suggest_only_why'] = $suggestOnlyWhy;
                $candidates[$code]['reason'] .= ' · [اقتراح بس: ' . $suggestOnlyWhy . ']';
            }
        };

        // Merge order materials + central SAP matched movements (avoid duplicate material codes)
        $allMats = [];
        foreach (ExcelParserService::withPlannedEstimate($materials, $sapMatched) as $m) {
            $mc = strtoupper(trim((string)($m['material_code'] ?? '')));
            if ($mc !== '') {
                $allMats[$mc] = $m;
            }
        }
        foreach ($sapMatched as $sm) {
            $mc = strtoupper(trim((string)($sm['material_code'] ?? '')));
            if ($mc !== '' && !isset($allMats[$mc])) {
                $allMats[$mc] = $sm;
            }
        }

        // ADR-154 (task «−65%»): the package material list («قائمة المواد», column «الكمية المنفذة / Actual Quantity») read
        // from the order's stored OCR text is the as-built of every material it lists: a listed material bills its items
        // from its as-built (an RMU / cable planned but not executed = no item); its 304* / 305* items need it
        // (asbuiltQuantity). A listed material the order has no row for is added from the list (its SEC description from
        // the materials catalog). No readable list = the quantities stay as before (SAP net / UDS planned), rule V-48.
        $asbuiltList = PackageMaterialList::fromOcrResults($ocrResults);
        if ($asbuiltList['found']) {
            $haveNorm = [];
            foreach (array_keys($allMats) as $mc) {
                $haveNorm[ltrim((string)$mc, '0')] = true;
            }
            foreach ($asbuiltList['rows'] as $lNorm => $lr) {
                if (!isset($haveNorm[(string)$lNorm])) {
                    $allMats[(string)$lr['code']] = ['material_code' => (string)$lr['code'], 'description' => $this->catalogDescription((string)$lNorm),
                        'unit' => (string)$lr['unit'], 'planned_qty' => (float)$lr['planned'], 'disbursed_qty' => 0.0, 'returned_qty' => 0.0,
                        'net_qty' => 0.0, 'notes' => 'MAT_GROUP=' . (string)$lr['group'], 'from_package_list' => true];
                }
            }
        }

        // -----------------------------------------------------------------
        // 1. S-01 / S-11: SAP Materials -> Direct SEC Execution Works (§6 Exact Table + MAT GROUP + Semantic)
        // -----------------------------------------------------------------
        $mvTermCountFromSap = 0.0;
        $hasMvCable = false;
        $hasMv3Core = false; // M2: VLF / PD are billed only with a 3-core MV cable (304010201 / 304010202)
        $detectedMvSizes = [];
        $matLinkRepo = new MaterialLinkRepository($this->pdo);
        $rmuNet = 0.0; // ground-equipment earthing: one quantity for the whole order, added after the loop
        $txNet = 0.0;
        $pillarDescs = []; // batch 33 (S-04): material => description of every row with a quantity (net / as-built > 0)
        $mvEvidence = false; // K-03 (RuleRegistry «على المسار المتوسط»): SP points are MV joints only with MV evidence
        $meterMats = []; // meter orders (2026): material code => its row with a quantity (boxes and meters are read after the loop)

        foreach ($allMats as $mc => $m) {
            $mcStr = (string)$mc;
            $desc = strtoupper((string)($m['description'] ?? ''));
            $normCode = ltrim($mcStr, '0');
            $net = (float)($m['net_qty'] ?? ((float)($m['disbursed_qty'] ?? 0) - (float)($m['returned_qty'] ?? 0)));
            $listRow = $asbuiltList['found'] ? ($asbuiltList['rows'][$normCode] ?? null) : null;
            if ($listRow !== null) {
                $net = (float)$listRow['actual']; // the as-built governs every item of a listed material (0 = not executed)
            }
            $plannedStored = ($m['planned_qty'] ?? null) === null || ($m['planned_qty'] ?? '') === '' ? null : (float)$m['planned_qty'];
            // the quantity of one target item: 304* / 305* from the as-built (null = not billed: V-48 / V-49), else $base
            $bill = static fn(string $item, float $base, float $mult = 1.0): array
                => self::asbuiltQuantity($item, $normCode, $base, $mult, $plannedStored, $asbuiltList);
            $billNote = static fn(array $b): string => $b['status'] === 'asbuilt' ? ' — ' . $b['note'] : '';
            $billCat = static fn(array $b, string $cat): string => $b['status'] === 'asbuilt' ? self::ASBUILT_CATEGORY : $cat;
            if ($net <= 0) {
                continue;
            }
            if ($priceYear === 2026 && !isset($meterMats[$normCode])) {
                $groupIn = preg_match('/MAT_GROUP=(\d{10})/', (string)($m['notes'] ?? ''), $gm) === 1 ? $gm[1] : '';
                $meterMats[$normCode] = ['description' => (string)($m['description'] ?? ''), 'group' => $groupIn, 'qty' => $net,
                    'executed' => $listRow !== null || empty($m['from_estimate']), 'asbuilt' => $listRow !== null];
            }
            // batch 33 review LOW: a row whose read quantity is 0 (not issued / not executed) names no cabinet for S-04
            $pillarDescs[$normCode] = $desc !== '' ? $desc : strtoupper($this->catalogDescription($normCode));
            // K-03: MV evidence from the materials — a medium-voltage rating, or the two MV cable codes of the code map
            if (self::isMvDescription($pillarDescs[$normCode]) || $normCode === '8114004' || $normCode === '8113005') {
                $mvEvidence = true;
            }
            if (str_contains($desc, '15KV') || str_contains($desc, '13.8') || $normCode === '8114004' || $normCode === '8113005') {
                if (str_contains($desc, '500') || $normCode === '8114004') {
                    $detectedMvSizes['500'] = true;
                }
                if (str_contains($desc, '300')) {
                    $detectedMvSizes['300'] = true;
                }
                if (str_contains($desc, '185')) { // 8113005 = CABLE 15KV CU 1C 50/16MM2: a single-core 50 mm² cable, never size 185 (audit §3a #15)
                    $detectedMvSizes['185'] = true;
                }
            }

            // B2 item 7 rule A (owner 2026-12-08): the links table decides before any fallback. A material with no active row:
            // «proposed» → its proposed item at tier C, by a click only, never «ready»; «conflict» → the code map below, also
            // at tier C by a click only (owner 2026-12-09 «كل مادة ليها بند تنفيذ»: the material keeps an item — no «no item»
            // warning); any other non-retired row («unlinked») → the code map is not used. The code map is the fallback for
            // a material with no non-retired row.
            $linkState = $matLinkRepo->linkState($normCode, $priceYear, $woType);
            $linkUnsettled = $linkState['active'] === [] && $linkState['conflict'] !== [];
            if ($linkState['active'] === [] && $linkState['proposed'] !== []) {
                foreach ($linkState['proposed'] as $pl) {
                    $boqCode = trim((string)$pl['item_code']);
                    if ($boqCode === '' || strtoupper($boqCode) === 'NONE') {
                        continue;
                    }
                    $mult = (float)($pl['qty_multiplier'] ?? 1.0);
                    $b = $bill($boqCode, round($net * ($mult > 0 ? $mult : 1.0), 3), $mult);
                    if ($b['qty'] === null) {
                        continue;
                    }
                    $qtyVal = $b['qty'];
                    if (in_array($boqCode, ['305020402', '305020405', '305020407'], true)) {
                        $mvTermCountFromSap += $qtyVal;
                    }
                    if (self::fallbackEndFamilyOnOrder($boqCode, $desc, $existingCodes) !== []) {
                        continue; // ROADMAP ب2: an unconfirmed termination is not proposed over its end family on the order
                    }
                    $addCandidate($boqCode, $qtyVal, 'ربط مادة مقترح مش مؤكد (درجة C — بضغطة بس)', "مادة {$mcStr} × {$qtyVal} ← {$boqCode} (ربط مقترح لسه ما اتأكدش في جدول ربط المواد)" . $billNote($b), 'sap', 'S-01', 'C', '?tab=materials', [], true);
                }
                continue;
            }

            // 1A-0. Data-driven DB table `material_item_links` (DB-1) — falls back cleanly to MATERIAL_TO_BOQ_MAP
            $dbLinks = self::$useMaterialLinks ? $matLinkRepo->findActiveLinks($normCode, $priceYear, $woType) : [];
            if ($dbLinks !== []) {
                foreach ($dbLinks as $dl) {
                    $boqCode = (string)$dl['item_code'];
                    $mult    = (float)($dl['qty_multiplier'] ?? 1.0);
                    $b       = $bill($boqCode, round($net * ($mult > 0 ? $mult : 1.0), 3), $mult);
                    if ($b['qty'] === null || $b['qty'] <= 0) {
                        continue;
                    }
                    $qtyVal  = $b['qty'];
                    $srcId   = ($normCode === '8121156') ? 'S-11' : 'S-01';
                    if ($boqCode === '304010202' || $boqCode === '304010203') {
                        $hasMvCable = true;
                    }
                    if ($boqCode === '304010201' || $boqCode === '304010202') {
                        $hasMv3Core = true;
                    }
                    if ($boqCode === '305020402' || $boqCode === '305020405' || $boqCode === '305020407') {
                        $mvTermCountFromSap += $qtyVal;
                    }
                    $lbl = trim((string)($dl['item_desc'] ?? '')) !== '' ? (string)$dl['item_desc'] : $boqCode;
                    $addCandidate($boqCode, $qtyVal, $billCat($b, 'ربط رسمي من قاعدة المواد (DB-1)'), "مادة {$mcStr} × {$qtyVal} ← {$lbl} ({$boqCode})" . $billNote($b), $b['status'] === 'asbuilt' ? 'ocr' : 'sap', $srcId, 'B', '?tab=materials', self::elbowRule($normCode, $boqCode, $qtyVal));
                }
                continue;
            }

            // 1A. Official SEC Handbook §6 Exact Material-Code Mapping (S-01 / S-11) — fallback when DB table absent
            // (an active row with the links switch off keeps the map: the table drives the codes only once it is on)
            if (isset(self::MATERIAL_TO_BOQ_MAP[$normCode]) && ($linkState['active'] !== [] || !$linkState['decided'] || $linkUnsettled)) {
                $mapEntry = self::MATERIAL_TO_BOQ_MAP[$normCode];
                $excludedTypes = $mapEntry['exclude_wo_types'] ?? [];
                if (in_array($woType, $excludedTypes, true)) {
                    continue;
                }
                $boqCode = $mapEntry['boq_code'];
                $b = $bill($boqCode, $net);
                if ($b['qty'] === null || $b['qty'] <= 0) {
                    continue;
                }
                $mapQty = $b['qty'];
                $srcId = ($normCode === '8121156') ? 'S-11' : 'S-01';
                if ($boqCode === '304010202' || $boqCode === '304010203') {
                    $hasMvCable = true;
                }
                if ($boqCode === '304010201' || $boqCode === '304010202') {
                    $hasMv3Core = true;
                }
                if ($boqCode === '305020402' || $boqCode === '305020405' || $boqCode === '305020407') {
                    $mvTermCountFromSap += $mapQty;
                }
                // ROADMAP ب2: the code map of an unsettled / undecided material is a fallback — not over its end family
                if (($linkUnsettled || !$linkState['decided']) && self::fallbackEndFamilyOnOrder($boqCode, $desc, $existingCodes) !== []) {
                    continue;
                }
                $addCandidate($boqCode, $mapQty, $linkUnsettled ? 'ربط مادة مش محسوم (درجة C — بضغطة بس)' : $billCat($b, 'ربط رسمي من كشف المواد (SAP)'),
                    "مادة {$mcStr} × {$mapQty} ← {$mapEntry['label']} ({$boqCode})" . ($linkUnsettled ? ' (ربط المادة في جدول ربط المواد لسه مش محسوم)' : '') . $billNote($b),
                    $b['status'] === 'asbuilt' ? 'ocr' : 'sap', $srcId, $linkUnsettled ? 'C' : 'B', '?tab=materials', self::elbowRule($normCode, $boqCode, $mapQty), $linkUnsettled);
                continue;
            }

            // 1A-2. SEC YSMS0H9 MAT GROUP Fallback (S-01)
            $matNoteStr = (string)($m['notes'] ?? '') . ' ' . $desc;
            if (preg_match('/(1010[1-3]0[12])\d{3}/', $matNoteStr, $mgm) && isset(self::MAT_GROUP_TO_BOQ_MAP[$mgm[1]])) {
                $mgEntry = self::MAT_GROUP_TO_BOQ_MAP[$mgm[1]];
                $b = $bill($mgEntry['boq_code'], $net);
                if (!(in_array($woType, ['401', '801'], true) && $mgEntry['boq_code'] === '304010101') && $b['qty'] !== null
                    && self::fallbackEndFamilyOnOrder($mgEntry['boq_code'], $desc, $existingCodes) === []) { // ROADMAP ب2
                    $addCandidate($mgEntry['boq_code'], $b['qty'], $billCat($b, 'ربط تلقائي عبر كود المجموعة (MAT GROUP)'), "مادة {$mcStr} · مجموعة {$mgm[0]} ← {$mgEntry['label']} (" . ($b['status'] === 'asbuilt' ? 'المنفذ' : 'صافي') . " {$b['qty']})" . $billNote($b), $b['status'] === 'asbuilt' ? 'ocr' : 'sap', 'S-01', 'C', '?tab=materials',
                        [], false, self::SO_MAT_GROUP);
                }
                continue;
            }

            // 1B. Semantic Description Fallback (S-01 + S-03 equipment bundles)
            if (str_contains($desc, 'CABLE') && (str_contains($desc, '15KV') || str_contains($desc, '13.8') || str_contains($desc, '33KV'))) {
                $hasMvCable = true;
                $cCode = (str_contains($desc, '500') || str_contains($desc, '300')) ? '304010202' : '304010201';
                if (preg_match('/(?<![\dX])1\s*X\s*\d/', $desc) !== 1) {
                    $hasMv3Core = true; // a «1X…» description is a single-core cable (M2: no VLF / PD)
                }
                $b = $bill($cCode, $net);
                if ($b['qty'] !== null) {
                    $addCandidate($cCode, $b['qty'], $billCat($b, 'مقترح بالوصف من المواد (SAP)'), "مادة SAP ({$mcStr}): كابل ج.متوسط بصافي {$b['qty']}م" . $billNote($b), $b['status'] === 'asbuilt' ? 'ocr' : 'sap', 'S-01', 'C', '?tab=materials',
                        [], false, self::SO_DESCRIPTION);
                }
            } elseif (str_contains($desc, 'CABLE') && (str_contains($desc, '1KV') || str_contains($desc, '600V') || str_contains($desc, '4X') || str_contains($desc, '4C'))) {
                if (!in_array($woType, ['401', '801'], true)) {
                    $cCode = str_contains($desc, '300') ? '304010102' : '304010101';
                    $b = $bill($cCode, $net);
                    if ($b['qty'] !== null) {
                        $addCandidate($cCode, $b['qty'], $billCat($b, 'مقترح بالوصف من المواد (SAP)'), "مادة SAP ({$mcStr}): كابل ج.منخفض بصافي {$b['qty']}م" . $billNote($b), $b['status'] === 'asbuilt' ? 'ocr' : 'sap', 'S-01', 'C', '?tab=materials',
                            [], false, self::SO_DESCRIPTION);
                    }
                }
            } elseif ((str_contains($desc, 'JOINT') || str_contains($desc, 'SPLICE')) && (str_contains($desc, '15KV') || str_contains($desc, '500') || str_contains($desc, '300'))) {
                $isTrans = str_contains($desc, 'TRANS') || str_contains($desc, 'انتقال');
                $b = $bill($isTrans ? '305020201' : '305020102', $net);
                if ($b['qty'] !== null) {
                    $addCandidate($isTrans ? '305020201' : '305020102', $b['qty'], $billCat($b, 'مقترح بالوصف من المواد (SAP)'), "مادة SAP ({$mcStr}): وصلة ج.متوسط بصافي {$b['qty']}" . $billNote($b), $b['status'] === 'asbuilt' ? 'ocr' : 'sap', $isTrans ? 'S-11' : 'S-01', 'C', '?tab=materials',
                        [], false, self::SO_DESCRIPTION);
                }
            } elseif (str_contains($desc, 'TERM KIT') || (str_contains($desc, 'TERMINATION') && str_contains($desc, '15KV'))) {
                $b = $bill('305020402', $net);
                if ($b['qty'] !== null) {
                    $mvTermCountFromSap += $b['qty'];
                }
                if ($b['qty'] !== null && self::fallbackEndFamilyOnOrder('305020402', $desc, $existingCodes) === []) { // ROADMAP ب2
                    $addCandidate('305020402', $b['qty'], $billCat($b, 'مقترح بالوصف من المواد (SAP)'), "مادة SAP ({$mcStr}): نهاية ج.متوسط بصافي {$b['qty']}" . $billNote($b), $b['status'] === 'asbuilt' ? 'ocr' : 'sap', 'S-01', 'C', '?tab=materials',
                        [], false, self::SO_DESCRIPTION);
                }
            } elseif ((str_contains($desc, 'DUCT') || str_contains($desc, 'PVC') || str_contains($desc, 'CONDUIT')) && str_contains($desc, '6')) {
                $addCandidate('302010002', $net, 'بنود من المواد (SAP)', "مادة SAP ({$mcStr}): مواسير 6 بوصة بصافي {$net}", 'sap', 'S-01', 'C', '?tab=materials',
                    [], false, self::SO_DESCRIPTION);
            } elseif (self::isPillarMaterial($desc)) {
                // قاعدة خرسانية للوحة توزيع فرعية: حديدية 307010101 (2021: 308010101) / ألياف زجاجية 307010102 (2021: 308010102)
                $isFiber = self::isFiberPillar($desc, $normCode);
                $pillarCode = $priceYear === 2021
                    ? ($isFiber ? '308010102' : '308010101')
                    : ($isFiber ? '307010102' : '307010101');
                // a fibreglass pillar's base is billed only when one was built (its installation item already includes the
                // lower part and the fixing concrete — appendix R505 / R525, RulesEngine::V42_EQUIPMENT pillar_fiber base
                // null; approved 252087748: no base): a suggestion by a click, never staged
                $addCandidate($pillarCode, $net, "بنود من المواد (SAP — {$priceYear})", "مادة SAP ({$mcStr}): قاعدة خرسانية لـ {$net} لوحة/كبينة توزيع فرعية", 'sap', 'S-01', 'B', '?tab=materials',
                    [], false, $isFiber ? self::SO_FIBER_BASE : self::SO_BASE);
                $addCandidate('102000002', $net, 'حزمة بنود متلازمة (S-03 / GIS)', "رفع مساحي GIS لـ {$net} كابينة توزيع أرضية", 'rules', 'S-03', 'C', '?tab=materials',
                    [], false, self::SO_GIS);
            } elseif (self::isStationMaterial($desc)) {
                // تركيب محطة وحدة: ≤1000 ك.ف.أ = 308020203 (2021: 309020203) · >1000≤1500 = 308020204 (2021: 309020204)
                $isLargeTx = self::isLargeStation($desc);
                $txCode  = $priceYear === 2021
                    ? ($isLargeTx ? '309020204' : '309020203')
                    : ($isLargeTx ? '308020204' : '308020203');
                $txNet += $net;
                $addCandidate($txCode, $net, "بنود من المواد (SAP — {$priceYear})", "مادة SAP ({$mcStr}): تركيب محول/محطة ({$net})", 'sap', 'S-01', 'B', '?tab=materials');
                // its concrete base, like the RMU below (V-42 asks for it: RulesEngine::V42_EQUIPMENT station / station_large;
                // 242139214 package statement: 308020105 × 1 next to 309020203 × 1): ≤1000 = 307020105 (2021: 308020105),
                // >1000≤1500 = 307020106 (2021: 308020106)
                $txBase = $priceYear === 2021
                    ? ($isLargeTx ? '308020106' : '308020105')
                    : ($isLargeTx ? '307020106' : '307020105');
                $addCandidate($txBase, $net, "حزمة بنود متلازمة (S-03 — {$priceYear})", "قاعدة خرسانية لـ {$net} محطة وحدة (قائمة {$priceYear})", 'rules', 'S-03', 'C', '?tab=materials',
                    [], false, self::SO_BASE);
                $addCandidate('102000002', $net, 'حزمة بنود متلازمة (S-03 / GIS)', "رفع مساحي GIS لـ {$net} محطة/محول أرضي", 'rules', 'S-06', 'C', '?tab=materials',
                    [], false, self::SO_GIS);
            } elseif (self::isRmuMaterial($desc)) {
                $rmuCode = $priceYear === 2021 ? '309020101' : '308020101';
                $baseCode = $priceYear === 2021 ? '308020101' : '307020101';
                $rmuNet += $net;
                $addCandidate($rmuCode, $net, 'بنود من المواد (SAP)', "مادة SAP ({$mcStr}): تركيب RMU ({$net}) — قائمة {$priceYear}", 'sap', 'S-01', 'B', '?tab=materials');
                $addCandidate($baseCode, $net, 'حزمة بنود متلازمة (S-03)', "قاعدة خرسانية لـ {$net} وحدة RMU (قائمة {$priceYear})", 'rules', 'S-03', 'C', '?tab=materials',
                    [], false, self::SO_BASE);
                $addCandidate('102000002', $net, 'حزمة بنود متلازمة (S-06 / GIS)', "رفع مساحي GIS لـ {$net} وحدة RMU", 'rules', 'S-06', 'C', '?tab=materials',
                    [], false, self::SO_GIS);
            } elseif (str_contains($desc, 'METER BOX') || str_contains($desc, 'صندوق عداد')) {
                // batch 29 b-6 (CONFLICTS_LEDGER L-07, coordinator on the owner's delegation 2026-12-10): 2026 = one earthing per
                // box (MASTER_PROMPT.md:148 + the circulars 2026-02-15 / 2026-07-21) — the SUM of the order's boxes, after this
                // loop (meter orders); 2021 = one per 1–4 meters = ceil(boxes ÷ 4) (the 2021 annex). A suggestion only
                // (SO_EARTHING), never staged
                if ($priceYear === 2021) {
                    $earth21 = self::earthingQty2021($net);
                    $addCandidate('507000001', $earth21, 'قاعدة العدادات (ملحق 2021)', "تأريض العدادات 2021 = ⌈{$net} صندوق ÷ 4⌉ = {$earth21} (شبكة لكل 1–4 عدادات)", 'rules', 'S-03', 'C', '?tab=materials',
                        [], false, self::SO_EARTHING);
                }
                if ($woType !== '801') { // no GIS survey on an 801 order (meter orders design 2026-12-13)
                    $addCandidate('102000003', $net, 'حزمة بنود متلازمة (S-06 / GIS)', "رفع مساحي GIS لـ {$net} عداد", 'rules', 'S-06', 'C', '?tab=materials',
                        [], false, self::SO_GIS);
                }
            }
        }

        // meter orders (2026 only, docs/design_meter_orders_2026-12-13.md): earthing = the sum of the boxes; the box items
        // from the box type and the executed meters. Every card is a suggestion only; a figure that cannot be derived is a
        // card without a quantity that asks the person.
        $meterAsk = []; // item code => blank card
        // the BOQ already holds a meter box from another source: a box of the materials may be that same physical box. A
        // line a material box card wrote itself is one of these boxes already, so the other box cards keep their quantities
        $boqHasBox = false;
        $boqCardBoxes = 0.0; // boxes on the BOQ written by the material box cards
        $boqAnswered = 0.0;  // … of them, the ones that are not CT boxes
        foreach ($priceYear === 2026 ? $boqItems : [] as $b) {
            if (!in_array(strtoupper(trim((string)$b['item_code'])), self::METER_BOX_ITEMS, true)) {
                continue;
            }
            if (str_contains((string)($b['source_ref'] ?? ''), '(' . self::METER_BOX_CATEGORY)) {
                $boqCardBoxes += (float)$b['quantity'];
                $boqAnswered += strtoupper(trim((string)$b['item_code'])) === self::METER_BOX_ITEMS['ct'] ? 0.0 : (float)$b['quantity'];
            } else {
                $boqHasBox = true;
            }
        }
        $meterFig = $priceYear === 2026 ? $this->meterOrderFigures($meterMats, $asbuiltList) : null;
        $openBoxes = 0;   // boxes of the materials whose item is open (one meter in each): counted all the same
        $openCodes = [];  // the items their question offers
        if ($meterFig !== null && $meterFig['found']) {
            $metersTxt = ($meterFig['meterIssued'] ? 'العدادات المصروفة ' : ($meterFig['meterListed'] ? 'العدادات المنفذة ' : 'العدادات '))
                . ($meterFig['meters'] === null ? 'غير محددة' : (string)$meterFig['meters']);
            $boxTxt = implode('، ', $meterFig['lines']) . ($meterFig['partial'] ? ' · صفحة من قائمة المواد ما اتقرتش كاملة' : '');
            $askCard = static fn(string $category, string $reason): array => ['category' => $category, 'reason' => $reason, 'source_tag' => 'sap',
                'source_id' => 'S-01', 'link' => '?tab=materials', 'rule' => [], 'reread' => false];
            // the box figures are not complete (a row not read / planned only, a list not read whole): asked, never counted
            $boxUnsure = $meterFig['unreadTypes'] !== [] || $meterFig['partial'] || $meterFig['planned'];
            if (!$boxUnsure && $meterFig['total'] > 0) {
                $addCandidate('507000001', (float)$meterFig['total'], 'قاعدة العدادات (4400023690)', "تأريض صناديق العدادات = عدد الصناديق ({$meterFig['total']})" . ($meterFig['boxIssued'] ? ' من المصروف' : ''), 'rules', 'S-03', 'C', '?tab=materials',
                    [], false, self::SO_EARTHING);
            } elseif (!isset($existingCodes['507000001'])) {
                $meterAsk['507000001'] = $askCard('قاعدة العدادات (4400023690)', "تأريض صناديق العدادات: كام صندوق اتركب؟ الكمية فاضية — {$boxTxt}");
            }
            $plan = self::meterBoxPlan($meterFig['boxes'], $boxUnsure ? null : $meterFig['meters']);
            if ($boxUnsure || $boqHasBox) { // every box card (the CT one too) is a question without a quantity
                $unreadCodes = array_map(static fn(string $type): string => self::METER_BOX_ITEMS[$type] ?? self::METER_BOX_ITEMS['one'], $meterFig['unreadTypes']);
                $plan = ['items' => [], 'ask' => array_values(array_unique(array_map('strval', array_merge($plan['ask'], array_keys($plan['items']), $unreadCodes)))), 'open' => 0];
                if ($boqHasBox) {
                    $boxTxt .= ' · البيان فيه صندوق عداد من قبل: اكتب اللي لسه مش في البيان بس';
                }
            }
            if ($plan['open'] > 0) {
                [$openBoxes, $openCodes] = [$plan['open'], $plan['ask']];
                if ($boqAnswered >= $openBoxes) {
                    $plan['ask'] = []; // every one of them is on the BOQ already (answered): nothing left to ask
                }
                $boxTxt .= ' · عداد واحد في كل صندوق والصندوق يسع أكتر: اكتب العدد قدام بند واحد بس (صندوق عداد واحد أو حسب نوع الصندوق)';
            }
            foreach ($plan['items'] as $boxCode => $boxQty) {
                $addCandidate((string)$boxCode, (float)$boxQty, self::METER_BOX_CATEGORY, "{$boxTxt} · {$metersTxt} ← {$boxCode} × {$boxQty}",
                    $meterFig['asbuilt'] ? 'ocr' : 'sap', 'S-01', 'C', '?tab=materials', [], false, self::SO_METER_BOX);
            }
            foreach ($plan['ask'] as $boxCode) {
                if (!isset($existingCodes[$boxCode])) {
                    $meterAsk[$boxCode] = $askCard(self::METER_BOX_CATEGORY, "كام صندوق من البند {$boxCode}؟ الكمية فاضية، التوزيع مش محدد من المواد — {$boxTxt} · {$metersTxt}"
                        . ' (501010001 خانة · 501010003 خانتين · 501010004 أربع خانات بثلاثة عدادات · 501010005 أربع خانات)');
                }
            }
        }

        // S-11: Transitional Joint (305020201) when two distinct MV cable sizes exist on the same order. The official quantity
        // is the count of transition joint kits (owner formula «وصلات انتقالية»: material 8121015 JOINT KIT,TRANS —
        // docs/audits/owner_material_links.csv, mapped by S-01 from the materials); two cable sizes alone prove no joint
        // (#172 2026-12-10: 185 + 500 mm², no 8121015 kit, auto-prepare wrote 305020201 ×1 = +884.00 with no source). So this
        // card is a site question only: tier C, suggest_only, never staged by auto-prepare.
        if (count($detectedMvSizes) >= 2 && !isset($candidates['305020201']) && !isset($existingCodes['305020201'])) {
            $sizesList = implode(' و ', array_keys($detectedMvSizes));
            $addCandidate('305020201', 1.0, 'وصلة انتقالية (S-11)', "وجود مقاسي كابل جهد متوسط ({$sizesList} مم²) على نفس الأمر ← مراجعة الوصلة الانتقالية 305020201", 'sap', 'S-11', 'C', '?tab=materials',
                [], false, 'مفيش كيت وصلة انتقالية (8121015) في المواد — مقاسين كابل لوحدهم مش دليل؛ اتأكد من الموقع');
        }

        // S-03: Paired Equipment Bundles inferred directly from existing BOQ equipment (V-29 -> S-03)
        $boqRmu = 0.0;
        $boqStation = 0.0;
        $boqOtherEquip = 0.0;
        // installation codes of the order's price year only: in 2021, 308020101 is the RMU concrete base, not the unit
        $rmuInstall = $priceYear === 2021 ? '309020101' : '308020101';
        $stationInstall = $priceYear === 2021 ? ['309020203', '309020204'] : ['308020203', '308020204'];
        foreach ($existingCodes as $eCode => $eQty) {
            $ec = (string)$eCode;
            if ($ec === $rmuInstall || in_array($ec, $stationInstall, true) || str_starts_with($ec, '30303') || str_starts_with($ec, '30304')) {
                if ($ec === $rmuInstall) {
                    $boqRmu += (float)$eQty;
                } elseif (str_starts_with($ec, '30303') || str_starts_with($ec, '30304')) {
                    $boqOtherEquip += (float)$eQty;
                } else {
                    $boqStation += (float)$eQty;
                }
                $addCandidate('102000002', $eQty, 'حزمة متلازمة لمعدة في المقايسة (S-06)', "البند {$ec} × {$eQty} يستلزم رفع مساحي GIS", 'rules', 'S-06', 'C', '?tab=boq',
                    [], false, self::SO_GIS);
            }
        }

        // one ground-equipment earthing per place: an RMU and its transformer share it (309020001: «equipment or equipments
        // inside inset/room»), so the quantity is the larger count (materials or BOQ), never their sum
        $earthQty = max($rmuNet, $txNet, $boqRmu, $boqStation) + $boqOtherEquip;
        if ($earthQty > 0) {
            $grdCode = $priceYear === 2021 ? '310020001' : '309020001';
            $addCandidate($grdCode, $earthQty, 'حزمة بنود متلازمة (S-03 / تأريض SEC-08)', "تأريض {$earthQty} موقع معدة أرضية (محطة / RMU في نفس الحيز = تأريض واحد)", 'rules', 'S-03', 'C', '?tab=materials',
                [], false, self::SO_EARTHING);
        }

        // Meter WO Type GIS auto-suggestion (S-06); not 801 (meter orders design 2026-12-13)
        if (in_array($woType, ['401', '402', '804'], true) && !isset($candidates['102000003'])) {
            $addCandidate('102000003', 1.0, 'بند فني إضافي ملازم (S-06)', "رفع مساحي GIS للعداد لأمر النوع {$woType} (أكّد عدد العدادات)", 'rules', 'S-06', 'C', '?tab=boq',
                [], false, self::SO_GIS_TYPE);
        }

        // -----------------------------------------------------------------
        // 2. AutoCAD Sketch OCR -> SP Joints, 9X5P Crossing Ducts (S-10: Class A), Balady Permits (S-07: Class A) & Lab Cert PDF (Class B)
        // -----------------------------------------------------------------
        $spFromOcr = 0;
        $crossingPipeM = 0.0;
        $sldBoxes = [];
        $sldPerDoc = [];
        $sldDocRow = [];
        $labCertItems = [];
        $labCertVisual = [];
        $labCertGrid = [];
        foreach ($ocrResults as $o) {
            $items = json_decode((string)($o['extracted_items_json'] ?? '[]'), true) ?: [];
            // S-14 (batch 27b, review L-4): the newest reading of each document governs — taken before its items are looked
            // at, so a newer reading without boxes is never passed over for an older one with boxes
            $sldDocRow[(int)($o['document_id'] ?? 0)] ??= (int)($o['id'] ?? 0);
            // Phase 1 (decision D2, 2026-12-10): the crossing pipes of a document with its text are read again with the current
            // rule (a label glued to Arabic text counts — #173 = 129 m); the stored CROSSING item is used only without a text
            $oText = (string)($o['extracted_text'] ?? '');
            if (trim($oText) !== '') {
                $crossingPipeM += OcrService::crossingPipeTotal($oText)['total'];
            }
            foreach ($items as $it) {
                $ctx = (string)($it['context'] ?? '');
                if (preg_match('/^SP:\s*count=(\d+)/', $ctx, $m)) {
                    $spFromOcr = max($spFromOcr, (int)$m[1]);
                    // SP points on an H.T drawing are on the MV path (drawingVoltage, decision D2)
                    if ((int)$m[1] > 0 && OcrService::drawingVoltage((string)($o['original_name'] ?? ''), $oText, $woType)['voltage'] === 'MV') {
                        $mvEvidence = true;
                    }
                } elseif (preg_match('/^CROSSING:\s*total_pipe_m=(\d+(?:\.\d+)?)/', $ctx, $m)) {
                    if (trim($oText) === '') {
                        $crossingPipeM += (float)$m[1];
                    }
                } elseif (preg_match('/^LAB_CERT:\s*(3070\d{5})=(\d+)/', $ctx, $m)) {
                    $labCertItems[$m[1]] = (float)$m[2];
                    $labCertGrid[$m[1]] = str_ends_with($ctx, ' GRID');
                    if (str_ends_with($ctx, ' VISUAL')) {
                        $labCertVisual[$m[1]] = true;
                    }
                }
                // «PERMITS: unique=» (the Balady excavation permits read from the documents): read, never counted — batch 20,
                // owner 2026-12-10 «permits-out-of-scope» (P2 removed from the calculation, docs/CONFLICTS_LEDGER.md L-09)
                // batch 27 (guide v2 p2 §2): an S.L.D box item — its code by sldBoxItem, its source = the drawing cell
                // (the newest reading of each document only; ocrResults come newest first)
                $sldBox = self::sldBoxFromContext($ctx);
                $sldItem = $sldBox !== null ? self::sldBoxItem($sldBox) : null;
                $sldDoc = (int)($o['document_id'] ?? 0);
                if ($sldItem !== null && $sldDocRow[$sldDoc] === (int)($o['id'] ?? 0)) {
                    $sldPerDoc[$sldDoc][$sldItem['code']]['n'] = ($sldPerDoc[$sldDoc][$sldItem['code']]['n'] ?? 0) + 1;
                    $sldPerDoc[$sldDoc][$sldItem['code']]['src'][] = 'المستند ' . $sldDoc . ($sldBox['ref'] !== '' ? ' ' . $sldBox['ref'] : '') . ': ' . $sldItem['why'] . ' + علامة × (جديد)';
                }
            }
        }
        // the certificate read from the page images governs every lab number: proven = its counts only (0 = blank),
        // «راجع» = none from any source (an older text reading, the visual inspection — the cards are dropped below too)
        $labState = OcrService::labCertificateState($ocrResults);
        if ($labState['state'] !== 'none') {
            $labCertItems = array_map('floatval', $labState['items']);
            $labCertVisual = [];
            $labCertGrid = array_fill_keys(array_keys($labState['items']), true);
        }
        // two documents of the order (two versions of one S.L.D) are never added up: per code, the document with the most boxes
        foreach ($sldPerDoc as $perCode) {
            foreach ($perCode as $sldCode => $sb) {
                if ($sb['n'] > ($sldBoxes[$sldCode]['n'] ?? 0)) {
                    $sldBoxes[$sldCode] = $sb;
                }
            }
        }
        // batch 27 (S-14, guide v2 p2 §2): the S.L.D meter boxes — a suggestion only (tier C, a person applies it by a
        // click, auto-prepare never stages it), quantity = the boxes drawn, source = each box's cell on the drawing
        foreach ($sldBoxes as $sldCode => $sb) {
            $sldCode = (string)$sldCode;
            // meter orders (2026): the materials give the boxes — a drawn box is the same physical box seen again, so it is
            // only a note beside the material cards / questions: never a second box card, never a larger quantity
            if ($meterFig['found'] ?? false) {
                $note = " · [للمقارنة بس: الـ S.L.D فيه {$sb['n']} صندوق بند {$sldCode} — " . implode(' · ', $sb['src']) . ']';
                $boxCards = isset($candidates[$sldCode]) || isset($meterAsk[$sldCode]) ? [$sldCode] : array_values(self::METER_BOX_ITEMS);
                $noted = false;
                foreach ([$boxCards, ['507000001']] as $codes) { // no box card at all: beside the earthing
                    foreach ($noted ? [] : $codes as $code) {
                        if (isset($candidates[$code])) {
                            $candidates[$code]['reason'] .= $note;
                            $noted = true;
                        } elseif (isset($meterAsk[$code])) {
                            $meterAsk[$code]['reason'] .= $note;
                            $noted = true;
                        }
                    }
                }
                continue;
            }
            $addCandidate($sldCode, (float)$sb['n'], 'صناديق العدادات من S.L.D (S-14 · دليل v2 ص2 §2)', 'صندوق جديد على الـ S.L.D — ' . implode(' · ', $sb['src']), 'ocr', 'S-14', 'C', '?tab=documents',
                [], false, self::SO_SLD);
        }
        // S-13 / D1 (RN-019, spec §6): wall PVC duct 505020002 = new meter boxes + relocated boxes + loops — next to the
        // meter bundle (after the S-14 boxes, so every box card is counted). Q-06 is the same item: answered «نعم» = the line is in the BOQ (excluded above); «لا» = no card.
        $siteAnswers = [];
        if ($orderId > 0) {
            $saStmt = $this->pdo->prepare("SELECT question_key, answer, quantity FROM wo_site_answers WHERE work_order_id = :wo AND question_key IN ('Q-06', 'Q-14')");
            $saStmt->execute([':wo' => $orderId]);
            foreach ($saStmt->fetchAll() as $sa) {
                $siteAnswers[(string)$sa['question_key']] = $sa;
            }
        }
        $q14Reloc = ($siteAnswers['Q-14']['answer'] ?? '') === 'yes' ? (float)$siteAnswers['Q-14']['quantity'] : 0.0;
        // 2026 (meter orders design 2026-12-13): the box cards count too, so the duct card appears together with them. One
        // physical box never counts twice: with a box of another source on the BOQ the cards add nothing; a rejected card
        // (its hash, or its line removed from the order) does not count; the BOQ lines of the material cards plus the cards
        // never count more boxes than the materials give (without materials: than the drawing with the most boxes, and
        // nothing beside a line a material card wrote)
        $ductCodes = $boqQtyByCode;
        $ductFromCards = 0.0;
        if ($priceYear === 2026 && !$boqHasBox) {
            $removedCodes = $orderId > 0 ? $this->boqRepo->rejectedSuggestionCodes($orderId) : [];
            foreach (self::METER_BOX_ITEMS as $boxCode) {
                if (!isset($candidates[$boxCode])) {
                    continue;
                }
                $target = $pricing->resolveItemForOrder($boxCode, $order, "بند مقترح {$boxCode}", 'EA')['target_code'] ?: $boxCode;
                $hash = sha1((string)$candidates[$boxCode]['source_id'] . '|' . $target . '|' . number_format((float)$candidates[$boxCode]['qty'], 2, '.', ''));
                if (isset($rejectedHashes[$target . '|' . $hash]) || isset($removedCodes[BoqRepository::normCode($target)])) {
                    continue;
                }
                $ductFromCards += (float)$candidates[$boxCode]['qty'];
            }
            // the boxes whose item is asked are boxes all the same (less the ones an answer wrote already): they drop only
            // when their question was turned down for every item it offers
            foreach ($openCodes as $boxCode) {
                $target = $pricing->resolveItemForOrder($boxCode, $order, "بند مقترح {$boxCode}", 'EA')['target_code'] ?: $boxCode;
                if (!isset($rejectedHashes[$target . '|' . sha1('S-01|' . $target . '|blank')]) && !isset($removedCodes[BoqRepository::normCode($target)])) {
                    $ductFromCards += max(0.0, $openBoxes - $boqAnswered);
                    break;
                }
            }
            $boxCap = ($meterFig['found'] ?? false) ? max(0.0, (float)$meterFig['total'] - $boqCardBoxes)
                : ($boqCardBoxes > 0 ? 0.0 : (float)max([0, ...array_values(array_map(static fn(array $perCode): int => array_sum(array_column($perCode, 'n')), $sldPerDoc))]));
            $ductFromCards = min($ductFromCards, $boxCap);
            if ($ductFromCards > 0) {
                $ductCodes[self::METER_BOX_ITEMS['one']] = ($ductCodes[self::METER_BOX_ITEMS['one']] ?? 0.0) + $ductFromCards;
            }
        }
        $duct = self::wallDuctExpected($ductCodes, $q14Reloc);
        if ($duct !== null && ($siteAnswers['Q-06']['answer'] ?? '') !== 'no') {
            // the reason is saved in the BOQ line notes: «من المواد» only when the materials gave the box figures
            $ductNote = $ductFromCards <= 0 ? '' : " · منها {$ductFromCards} صندوق من "
                . (($meterFig['found'] ?? false) ? 'المواد لسه مش في البيان' : 'المقترحات');
            $addCandidate('505020002', $duct['qty'], 'ماسورة حماية الكابل على الجدار (S-13 · D1 / RN-019)', 'ماسورة PVC ≤3 بوصة على الجدار لكل صندوق عداد (سؤال الموقع Q-06)' . $ductNote, 'rules', 'S-13',
                $duct['status'] === 'مقترحة' ? 'B' : 'C', '?tab=boq', self::supplementaryRule('D1', $duct['status'], $duct['formula']));
        }

        $mvEvidence = $mvEvidence || $hasMvCable || $hasMv3Core || $mvTermCountFromSap > 0 || self::hasMvWork($trenchRows, $boqQtyByCode);
        if ($spFromOcr > 0 && $mvEvidence) {
            if (!$asbuiltList['found']) {
                $addCandidate('305020102', (float)$spFromOcr, 'مشتق من الكروكي (K-03)', "رُصدت {$spFromOcr} نقطة لحام (SP) على الكروكي المتجه", 'ocr', 'S-01', 'C', '?tab=documents',
                    [], false, self::SO_SP);
            } elseif (!isset($candidates['305020102'])) {
                // ADR-154: with the package material list on the order the joints are its as-built joint kits (none listed =
                // none billed); the SP count of the drawing stays a comparison card
                $addCandidate('305020102', (float)$spFromOcr, 'مشتق من الكروكي (K-03) — للمقارنة', "رُصدت {$spFromOcr} نقطة لحام (SP) على الكروكي المتجه", 'rules', 'K-03', 'C', '?tab=documents',
                    [], false, 'قائمة مواد الحزمة على الأمر ومفيهاش طقم وصلة منفذ (ADR-154) — الـ SP للمقارنة');
            }
        }
        if ($crossingPipeM > 0) {
            $addCandidate('302010002', round($crossingPipeM, 2), 'مواسير عبور من الكروكي (S-10)', "مجموع أطوال مواسير العبور (NXmP) بالكروكي المتجه = {$crossingPipeM}م", 'ocr', 'S-10', 'C', '?tab=documents',
                [], false, self::SO_CROSSING);
        }
        // S-07: البند التعاقدي «إصدار وإغلاق تصريح عمل جهد منخفض» = 308010515 (2021: 309010515). P1 from the type and the
        // trench surface (spec §4) = a guidance suggestion the user overrides (quantity = isolation / energising operations,
        // RN-030 02:08). Batch 20: the Balady permits read from the documents (P2) count in no calculation (owner 2026-12-10,
        // L-09); a manual line / a Q-01 answer is never touched.
        $permitCode = $priceYear === 2021 ? '309010515' : '308010515';
        if ($woType !== '' && $this->catalogRepo->findByCodeForYear($permitCode, $priceYear) !== null) {
            $p1 = self::permitsExpected($woType, $trenchRows, $boqQtyByCode);
            if ($p1 !== null && $p1['qty'] > 0) {
                $addCandidate($permitCode, $p1['qty'], 'تصاريح العمل حسب النوع وسطح الحفر (S-07 · P1)', 'تصاريح عمل جهد منخفض متوقعة من نوع الأمر وسطح الحفر — اقتراح استرشادي، الكمية = عمليات العزل وإطلاق التيار (أكّد — Q-01). ' . self::PERMIT_MIN_NOTE, 'rules', 'S-07',
                    $p1['status'] === 'مقترحة' ? 'B' : 'C', '?tab=quantities', self::supplementaryRule('P1', $p1['status'], $p1['formula']));
            }
        }
        // Scanned Lab Certificate PDF direct extraction = Class B (verified document read)
        // review M1: the visual inspection stands for 307020003 (الاختبار النظري للمواقع الترابية) only on a trench with no
        // asphalt (rule L1) — on an asphalt trench it is not a card
        $lab = TrenchCalcEngine::labTestsExpected($trenchRows, $boqQtyByCode);
        if (isset($labCertVisual['307020003']) && $lab['asphalt_m'] > 0) {
            unset($labCertItems['307020003']);
        }
        // batch 25 B1 (docs/order4_exam_vs_submitted_p3_2026-12-10.md:82, قرار المنسّق 2026-12-10): a lab certificate on the
        // order — read from the documents (LAB_CERT:, not the visual-inspection page alone) or its lines on the BOQ (the
        // certificate form / the owner's document) — gives EVERY lab number; the guidance rules (S-05 below) give none, and
        // a code the certificate leaves blank is 0. The rule's figure is shown on the certificate card only.
        $labCertOnOrder = array_diff_key($labCertItems, $labCertVisual) !== [] || TrenchCalcEngine::labCertificateLines($boqItems) !== [];
        foreach ($labCertItems as $lcCode => $lcQty) {
            $ruleLi = $lab['items'][(string)$lcCode] ?? null;
            $ruleNote = $ruleLi !== null && (float)$ruleLi['qty'] !== (float)$lcQty
                ? " · القاعدة الاسترشادية ({$ruleLi['rule']}) كانت هتقترح " . (float)$ruleLi['qty'] . ' — الشهادة بتحسم'
                : '';
            $addCandidate((string)$lcCode, $lcQty, 'شهادة المختبر المرفقة PDF (B)', "قراءة مباشرة من شهادة المختبر المرفقة: {$lcQty} عينة/اختبار{$ruleNote}", 'ocr', 'S-05', 'B', '?tab=documents');
        }

        // -----------------------------------------------------------------
        // 3. Contract-Year Specific MV Cable Tests (K-07 / S-03: 2026=310000020/23 vs 2021=311000016/18)
        // -----------------------------------------------------------------
        // M2 (spec §5): billed only with a 3-core MV cable (304010201 / 304010202) — never for the short 1-core cable with
        // elbows — and PD = VLF. The count = the tested MV cable paths (K-07: wo_drawing_counts.mv_tests_count from the
        // drawing), else the VLF / PD already on the order; never ceil(length / 500) (M1, 0/4) nor floor(terminations / 2)
        // (0/4). No path count = a card with a blank quantity and the site question «عدد مسارات الكابل المتوسط المختبرة؟».
        $vlfCode = PricingService::resolveMvTestCodeForOrder($order, false);
        $pdCode  = PricingService::resolveMvTestCodeForOrder($order, true);
        $has3Core = $hasMv3Core || (($boqQtyByCode['304010201'] ?? 0.0) + ($boqQtyByCode['304010202'] ?? 0.0)) > 0;
        $mvQuestionCards = [];
        if ($has3Core) {
            $mvPaths = $orderId > 0 ? (int)((new TrenchCalcEngine($this->pdo, $this->catalogRepo, $this->boqRepo))->getDrawingCounts($orderId)['mv_tests_count'] ?? 0) : 0;
            $vlfInBoq = ($boqQtyByCode['311000016'] ?? 0.0) + ($boqQtyByCode['310000020'] ?? 0.0);
            $pdInBoq = ($boqQtyByCode['311000018'] ?? 0.0) + ($boqQtyByCode['310000023'] ?? 0.0);
            $mvTerms = ($boqQtyByCode['305020401'] ?? 0.0) + ($boqQtyByCode['305020402'] ?? 0.0) + ($boqQtyByCode['305020405'] ?? 0.0);
            $mvTermsAny = $mvTerms > 0 ? $mvTerms : $mvTermCountFromSap;
            $termsNote = $mvTermsAny > 0 ? " — النهايات ({$mvTermsAny}) مش أساس للعدد" : '';
            $mvCount = null;
            $mvFormula = '';
            if ($mvPaths > 0) {
                $mvCount = (float)$mvPaths;
                $mvFormula = "كابل متوسط ثلاثي القلب ← VLF = PD = عدد المسارات المختبرة من الكروكي (K-07) = {$mvPaths}{$termsNote}";
            } elseif ($vlfInBoq > 0 || $pdInBoq > 0) {
                $mvCount = max($vlfInBoq, $pdInBoq);
                $mvFormula = "PD = VLF: الموجود في المقايسة (VLF {$vlfInBoq} / PD {$pdInBoq}) ← {$mvCount}";
            }
            if ($mvCount !== null) {
                $mvRule = self::supplementaryRule('M2', 'استرشادية', $mvFormula);
                $addCandidate($vlfCode, $mvCount, "اختبارات تشغيلية (S-03 · M2 · عقد {$priceYear})", "اختبار كابل ضغط متوسط VLF/موجات: {$mvCount} مسار (تأكد من محاضر الاختبار)", 'rules', 'S-03', 'C', '?tab=quantities', $mvRule);
                $addCandidate($pdCode, $mvCount, "اختبارات تشغيلية (S-03 · M2 · عقد {$priceYear})", "اختبار التفريغ الجزئي PD لكابل الجهد المتوسط: {$mvCount} مسار (تأكد من التقرير)", 'rules', 'S-03', 'C', '?tab=quantities', $mvRule);
            } else {
                foreach ([[$vlfCode, 'Q-02', 'اختبار كابل ضغط متوسط VLF/موجات'], [$pdCode, 'Q-04', 'اختبار التفريغ الجزئي PD']] as [$mqCode, $mqQ, $mqLbl]) {
                    if (!isset($existingCodes[$mqCode])) {
                        $mvQuestionCards[$mqCode] = [$mqQ, $mqLbl, self::supplementaryRule('M2', 'استرشادية',
                            'كابل متوسط ثلاثي القلب ← VLF = PD = عدد المسارات المختبرة، ومفيش عدد من الكروكي (K-07) — الكمية فاضية لحد إجابة السؤال' . $termsNote)];
                    }
                }
            }
        }

        // -----------------------------------------------------------------
        // 4. S-05: lab tests from the trench surface — rules L1 / L2 / L3 (TrenchCalcEngine::labTestsExpected, the one
        //    formula; spec §3). A lab certificate read from the documents (LAB_CERT:, class B above) wins over it.
        // -----------------------------------------------------------------
        // batch 25 B1: guidance only — nothing at all when the certificate is on the order ($labCertOnOrder above)
        // a certificate attached but not read by the current reader: these cards carry no number, only «أعد قراءة
        // الشهادة» (owner rule: lab quantities from the certificate only; 2021 = the only contract with the lab items)
        $certUnread = !$labCertOnOrder && $priceYear === 2021 && $orderId > 0
            && (new OcrService($this->pdo))->labCertificateUnread($orderId, $ocrResults);
        $trenchLabCodes = [];
        // code => category, reason, source, hash key, rule fields, link — a card without a quantity (first the meter-order
        // questions whose item has no card with a quantity)
        $blankCards = array_diff_key($meterAsk, $candidates);
        if (!$labCertOnOrder) {
            foreach ($lab['items'] as $labCode => $li) {
                if (isset($labCertItems[(string)$labCode])) {
                    continue;
                }
                $trenchLabCodes[(string)$labCode] = true;
                $addCandidate((string)$labCode, (float)$li['qty'], "اختبارات المختبر من سطح الحفر (S-05 · {$li['rule']})", 'اختبار مختبر متوقع من أطوال الحفر (طابق مع شهادة المختبر)', 'rules', 'S-05',
                    $li['status'] === 'مقترحة' ? 'B' : 'C', '?tab=quantities', self::supplementaryRule((string)$li['rule'], (string)$li['status'], (string)$li['formula']));
            }
            // batch 25 B2 (L5): 307020002 with tile / curb work and no proven count — a card without a quantity (the
            // certificate's count), never on a 2026 order (decision ق1) nor when the code is already on the order
            foreach ($lab['blank'] as $lbCode => $lb) {
                $lbCode = (string)$lbCode;
                if (!isset($labCertItems[$lbCode]) && !isset($existingCodes[$lbCode]) && !CatalogRepository::isCancelledCodeForYear($lbCode, $priceYear)) {
                    $blankCards[$lbCode] = [
                        'category'  => "اختبارات المختبر (S-05 · {$lb['rule']})",
                        'reason'    => $certUnread ? self::LAB_REREAD_REASON : 'تقييم بلاط الأرصفة والبردورات: الكمية فاضية — العدد من شهادة المختبر · '
                            . self::supplementaryRuleNote(self::supplementaryRule((string)$lb['rule'], (string)$lb['status'], (string)$lb['formula'])),
                        'source_tag' => 'rules',
                        'source_id' => 'S-05',
                        'link'      => '?tab=documents',
                        'rule'      => $certUnread ? [] : self::supplementaryRule((string)$lb['rule'], (string)$lb['status'], (string)$lb['formula']),
                        'reread'    => $certUnread,
                    ];
                }
            }
        }

        // -----------------------------------------------------------------
        // 4B. S-04: Empirical Historical Co-Occurrence Rules (type_stats DB + 60-certificate JSON, Class C)
        // -----------------------------------------------------------------
        // S-04 is switched by its row of the rules table (/admin/rules «مفعّلة», migration 092 switches it off): off = no
        // history card at all. type_stats and historical_wo_rules.json stay (V-32, the B→C downgrades)
        $historyOn = $this->historySuggestionsOn();
        $histItems = [];
        $sampleCnt = 0;
        if ($historyOn && $typeStatsByCode !== []) {
            foreach ($typeStatsByCode as $tsCode => $tsRow) {
                $sampleCnt = max($sampleCnt, (int)$tsRow['sample_orders']);
                if ((float)$tsRow['frequency_pct'] >= 70.0) {
                    $histItems[] = [
                        'item_code'     => (string)$tsCode,
                        'frequency_pct' => (float)$tsRow['frequency_pct'],
                        'avg_qty'       => max(1.0, round((float)$tsRow['avg_qty'], 2)),
                        'samples'       => (int)$tsRow['sample_orders'],
                    ];
                }
            }
        }
        if ($historyOn && $histItems === []) {
            $histRule = self::historicalRulesForType($woType);
            if ($histRule !== null) {
                $sampleCnt = (int)($histRule['sample_orders'] ?? 0);
                foreach ((array)($histRule['recommended_items'] ?? []) as $hi) {
                    $histItems[] = [
                        'item_code'     => (string)($hi['item_code'] ?? ''),
                        'frequency_pct' => (float)($hi['frequency_pct'] ?? 0),
                        'avg_qty'       => 1.0,
                        'samples'       => $sampleCnt,
                    ];
                }
            }
        }
        // batch 33 (S-04 steel / fibreglass, coordinator 2026-12-11 from the sources): the cabinet kinds the order's own
        // materials name (its rows and the package list rows with a quantity — collected in the S-01 loop above, a read 0
        // does not count — and, whatever their quantity, a listed row whose «المنفذ» was not read or is in conflict) by the
        // one classifier isFiberPillar — a historical cabinet item of the other kind is swapped for its counterpart
        // (historicalPillarCode)
        if ($asbuiltList['found']) {
            foreach (array_merge(array_keys($asbuiltList['unread']), array_keys($asbuiltList['conflicts'])) as $pNorm) {
                $pNorm = ltrim((string)$pNorm, '0');
                if (!isset($pillarDescs[$pNorm])) {
                    $pillarDescs[$pNorm] = strtoupper($this->catalogDescription($pNorm));
                }
            }
        }
        $pillarKinds = self::pillarKinds($pillarDescs);

        // «تركيب اللوحة»: the install item of a cabinet material by its active «تركيب» row of material_item_links (the
        // owner's link 8312027 → 309010101 / 2026 308010101). Quantity = the as-built «المنفذ» only — not read for any of
        // the item's materials = a blank card. A suggestion only (never staged). With the links switch on, S-01 already
        // gave the card above.
        $installLinks = []; // item => ['qty' => ?float, 'materials' => list<string>]
        foreach ($pillarDescs as $pNorm => $pDesc) {
            $pNorm = (string)$pNorm;
            if (!self::isPillarMaterial($pDesc, $pNorm)) {
                continue;
            }
            foreach ($matLinkRepo->linkState($pNorm, $priceYear, $woType)['active'] as $pl) {
                $item = strtoupper(trim((string)$pl['item_code']));
                if (($pl['relation'] ?? '') !== 'تركيب' || $item === '' || $item === 'NONE' || isset($existingCodes[$item]) || isset($candidates[$item])) {
                    continue;
                }
                $mult = (float)($pl['qty_multiplier'] ?? 1.0);
                $actual = isset($asbuiltList['rows'][$pNorm]) ? (float)$asbuiltList['rows'][$pNorm]['actual'] * ($mult > 0 ? $mult : 1.0) : null;
                $sum = array_key_exists($item, $installLinks) ? $installLinks[$item]['qty'] : 0.0;
                $installLinks[$item]['qty'] = $actual === null || $sum === null ? null : $sum + $actual;
                $installLinks[$item]['materials'][] = $pNorm;
            }
        }
        foreach ($installLinks as $item => $il) {
            $item = (string)$item;
            $mats = implode('، ', $il['materials']);
            if ($il['qty'] !== null) {
                $addCandidate($item, (float)$il['qty'], self::PILLAR_INSTALL_CATEGORY, "مادة {$mats} (المنفذ {$il['qty']}) ← تركيب اللوحة {$item} بربط المادة", 'ocr', 'S-01', 'C', '?tab=materials',
                    [], false, self::SO_PILLAR_INSTALL);
            } else {
                $blankCards[$item] = [
                    'category'  => self::PILLAR_INSTALL_CATEGORY,
                    'reason'    => "مادة {$mats} ← تركيب اللوحة {$item} بربط المادة: الكمية فاضية — «المنفذ» ما اتقراش · " . self::SO_PILLAR_INSTALL,
                    'source_tag' => 'sap',
                    'source_id' => 'S-01',
                    'link'      => '?tab=materials',
                    'rule'      => [],
                    'reread'    => false,
                ];
            }
        }

        $histAdded = 0;
        foreach ($histItems as $hi) {
            $hCode = (string)$hi['item_code'];
            $hPct  = (float)$hi['frequency_pct'];
            $hSamp = (int)$hi['samples'];
            if ($hCode === '' || $hPct < 70.0 || $hSamp < 5) {
                continue;
            }
            $hPillarNote = '';
            $hSoWhy = '';
            $hPillar = self::historicalPillarCode($hCode, $priceYear, $pillarKinds);
            if ($hPillar !== $hCode) {
                // batch 33 review LOW: a steel base swapped into the fibreglass base keeps S-01's caveat (R505 / R525: billed
                // only when one was built) — a suggestion only, like the S-01 card of the same base
                if ($hPillar === (self::PILLAR_FIBER_BASE[$priceYear] ?? '')) {
                    $hSoWhy = self::SO_FIBER_BASE;
                }
                $hKindTxt = $pillarKinds['steel'] !== [] ? 'حديد (' . implode('، ', $pillarKinds['steel']) . ')' : 'ألياف زجاجية (' . implode('، ', $pillarKinds['fiber']) . ')';
                $hPillarNote = " · نوع الكبينة في مواد الأمر {$hKindTxt}: {$hPillar} بدل {$hCode} المتكرر";
                $hCode = $hPillar;
            }
            if (in_array($woType, ['401', '801'], true) && $hCode === '304010101') {
                continue;
            }
            if ($woType === '801' && $hCode === '102000003') {
                continue; // no GIS survey on an 801 order, from history either
            }
            // the install card of the material link covers this item, and the meter boxes of the materials cover the box
            // items and their earthing: history gives nothing for them
            $hCovered = isset($installLinks[$hCode])
                || (($meterFig['found'] ?? false) && ($hCode === '507000001' || in_array($hCode, self::METER_BOX_ITEMS, true)));
            if (isset($existingCodes[$hCode]) || (!$hCovered && isset($candidates[$hCode]))) {
                continue;
            }
            $smallSampleTxt = $hSamp < 5 ? ' · [عينة صغيرة]' : '';
            // owner rule: lab-test quantities come from the certificate only — history never proposes a lab item. A lab
            // (or covered) item still takes its place among the four: the next items of the type's list never move up
            if (!$hCovered && !in_array($hCode, PricingService::LAB_CERTIFICATE_CODES, true)) {
                $addCandidate(
                    $hCode,
                    (float)$hi['avg_qty'],
                    "تعلم تاريخي (S-04 · {$hSamp} معاملة نوع {$woType})" . $smallSampleTxt,
                    "بند متكرر بنسبة {$hPct}% في {$hSamp} معاملة مكتملة سابقة للنوع {$woType}{$smallSampleTxt}{$hPillarNote}",
                    'rules',
                    'S-04',
                    'C',
                    '?tab=review',
                    [],
                    false,
                    $hSoWhy
                );
            }
            $histAdded++;
            if ($histAdded >= 4) {
                break;
            }
        }

        // -----------------------------------------------------------------
        // 5. Enrich via unified PricingService + Rejection Suppression + §4.4 Priority Sorting
        // -----------------------------------------------------------------
        $results = [];
        foreach ($candidates as $code => $cand) {
            $codeStr = (string)$code;
            $resolved = $pricing->resolveItemForOrder($codeStr, $order, "بند مقترح {$codeStr}", 'EA');
            $targetCode = $resolved['target_code'] !== '' ? $resolved['target_code'] : $codeStr;
            if (isset($existingCodes[$targetCode])) {
                continue;
            }
            $sourceHash = sha1((string)$cand['source_id'] . '|' . $targetCode . '|' . number_format((float)$cand['qty'], 2, '.', ''));
            if (isset($rejectedHashes[$targetCode . '|' . $sourceHash]) || isset($rejectedHashes[$codeStr . '|' . $sourceHash])) {
                continue;
            }

            $cPrice = $resolved['contractor_price'];
            $sPrice = $resolved['consultant_price'];
            $estTot = $cPrice !== null ? round((float)$cand['qty'] * $cPrice, 2) : 0.0;
            $tier = (string)$cand['confidence_tier'];
            $score = self::TIER_SCORES[$tier] ?? 0.55;
            // §4.4 Sorting formula: financial_impact * (1 - confidence)
            $priorityScore = round($estTot * (1.0 - $score), 2);

            $results[] = [
                'key'                   => $targetCode,
                'category'              => $cand['category'],
                'item_code'             => $targetCode,
                'description'           => $resolved['description'] ?? "بند مقترح {$targetCode}",
                'unit'                  => $resolved['unit'] ?? 'EA',
                'quantity'              => $cand['qty'],
                'contractor_unit_price' => $cPrice,
                'consultant_unit_price' => $sPrice,
                'estimated_total'       => $estTot,
                'reason'                => $cand['reason'],
                'source_tag'            => $cand['source_tag'],
                'source_id'             => $cand['source_id'],
                'merged_sources'        => $cand['merged_sources'],
                'confidence_tier'       => $tier,
                'confidence_score'      => $score,
                'priority_score'        => $priorityScore,
                'source_ref_link'       => $cand['source_ref_link'],
                'source_hash'           => $sourceHash,
                'small_sample_badge'    => str_contains((string)$cand['category'], 'عينة صغيرة'),
                'link_unconfirmed'      => !empty($cand['link_unconfirmed']),
            ] + self::ruleFields($cand['rule'] ?? []);
            $last = array_key_last($results);
            if ($certUnread && isset($trenchLabCodes[$codeStr])) {
                // the trench figure and its formula are not shown: the number is the certificate's (the hash stays, so a
                // rejected card stays rejected)
                foreach (array_keys(self::ruleFields($cand['rule'] ?? [])) as $ruleKey) {
                    unset($results[$last][$ruleKey]);
                }
                $results[$last] = ['quantity' => 0.0, 'estimated_total' => 0.0, 'priority_score' => 0.0, 'quantity_blank' => true,
                    'reason' => self::LAB_REREAD_REASON, 'source_ref_link' => '?tab=documents', 'reread_certificate' => true,
                    'suggest_only' => true, 'suggest_only_why' => self::LAB_REREAD_REASON] + $results[$last];
                continue;
            }
            $soWhy = (string)($cand['suggest_only_why'] ?? '');
            // golden exam 2026-12-09 (23 approved 2021 certificates): the GIS survey items 102000003 (S-06, 8 meter orders)
            // and 102000002 (S-03 / S-06, 5 equipment orders) are on none of them — on a 2021 order they stay suggestions
            // (no evidence for 2026: unchanged there)
            if ($soWhy === '' && $priceYear === 2021 && in_array($targetCode, self::GIS_SURVEY_2021_SUGGEST_ONLY, true)) {
                $soWhy = 'الرفع المساحي مش موجود في أي شهادة معتمدة 2021 (امتحان الـ 23 شهادة)';
                $results[$last]['reason'] .= ' · [اقتراح بس: ' . $soWhy . ']';
            }
            if ($soWhy !== '') {
                $results[$last]['suggest_only'] = true;
                $results[$last]['suggest_only_why'] = $soWhy;
            }
        }

        // M2: a 3-core MV cable without a tested-path count — the card carries a blank quantity and the site question;
        // it is never applied with a quantity of 0 (applySuggestions skips it until the engineer types the count)
        foreach ($mvQuestionCards as $mqCode => [$mqQ, $mqLbl, $mqRule]) {
            $mqCodeStr = (string)$mqCode;
            $resolved = $pricing->resolveItemForOrder($mqCodeStr, $order, "بند مقترح {$mqCodeStr}", 'EA');
            $targetCode = $resolved['target_code'] !== '' ? $resolved['target_code'] : $mqCodeStr;
            if (isset($existingCodes[$targetCode]) || isset($rejectedHashes[$targetCode . '|' . sha1('S-03|' . $targetCode . '|blank')])) {
                continue;
            }
            $results[] = [
                'key'                   => $targetCode,
                'category'              => "اختبارات تشغيلية (S-03 · M2 · عقد {$priceYear})",
                'item_code'             => $targetCode,
                'description'           => $resolved['description'] ?? "بند مقترح {$targetCode}",
                'unit'                  => $resolved['unit'] ?? 'EA',
                'quantity'              => 0.0,
                'contractor_unit_price' => $resolved['contractor_price'],
                'consultant_unit_price' => $resolved['consultant_price'],
                'estimated_total'       => 0.0,
                'reason'                => "{$mqLbl}: الكمية فاضية — سؤال الموقع {$mqQ}: " . self::MV_PATHS_QUESTION . ' · ' . self::supplementaryRuleNote($mqRule),
                'source_tag'            => 'rules',
                'source_id'             => 'S-03',
                'merged_sources'        => ['S-03'],
                'confidence_tier'       => 'C',
                'confidence_score'      => self::TIER_SCORES['C'],
                'priority_score'        => 0.0,
                'source_ref_link'       => '?tab=review',
                'source_hash'           => sha1('S-03|' . $targetCode . '|blank'),
                'small_sample_badge'    => false,
                'quantity_blank'        => true,
                'site_question'         => ['q_id' => $mqQ, 'text' => self::MV_PATHS_QUESTION],
            ] + self::ruleFields($mqRule);
        }

        // batch 25 B2 (L5): the lab card without a quantity — like the M2 cards: blank, never applied with 0 (applySuggestions
        // skips it until the engineer types the certificate's count), never staged (suggest_only). The cabinet install card
        // without a read «المنفذ» is the same kind of card
        foreach ($blankCards as $bCode => $bc) {
            $bCode = (string)$bCode; // a numeric array key comes back as an int
            $resolved = $pricing->resolveItemForOrder($bCode, $order, "بند مقترح {$bCode}", 'EA');
            $targetCode = $resolved['target_code'] !== '' ? $resolved['target_code'] : $bCode;
            $blankHash = sha1($bc['source_id'] . '|' . $targetCode . '|blank');
            if (isset($existingCodes[$targetCode]) || isset($rejectedHashes[$targetCode . '|' . $blankHash])) {
                continue;
            }
            $results[] = [
                'key'                   => $targetCode,
                'category'              => $bc['category'],
                'item_code'             => $targetCode,
                'description'           => $resolved['description'] ?? "بند مقترح {$targetCode}",
                'unit'                  => $resolved['unit'] ?? 'EA',
                'quantity'              => 0.0,
                'contractor_unit_price' => $resolved['contractor_price'],
                'consultant_unit_price' => $resolved['consultant_price'],
                'estimated_total'       => 0.0,
                'reason'                => $bc['reason'],
                'source_tag'            => $bc['source_tag'],
                'source_id'             => $bc['source_id'],
                'merged_sources'        => [$bc['source_id']],
                'confidence_tier'       => 'C',
                'confidence_score'      => self::TIER_SCORES['C'],
                'priority_score'        => 0.0,
                'source_ref_link'       => $bc['link'],
                'source_hash'           => $blankHash,
                'small_sample_badge'    => false,
                'quantity_blank'        => true,
                'reread_certificate'    => $bc['reread'],
            ] + self::ruleFields($bc['rule']);
        }

        // a page-image certificate on the order: no lab card from a guidance rule or history (S-05, S-04) for a test it
        // does not prove — «راجع» drops every lab card (the «أعد قراءة الشهادة» cards of an unread one carry no number)
        if ($labState['state'] !== 'none') {
            $results = array_values(array_filter($results, static fn(array $c): bool => !empty($c['reread_certificate'])
                || !in_array((string)$c['item_code'], PricingService::LAB_CERTIFICATE_CODES, true)
                || ($labState['items'][(string)$c['item_code']] ?? 0) > 0));
        }

        usort($results, static function (array $a, array $b): int {
            $cmp = ($b['priority_score'] <=> $a['priority_score']);
            return $cmp !== 0 ? $cmp : ($b['estimated_total'] <=> $a['estimated_total']);
        });

        // coordinator 2026-12-12: a count the page-image lab reader produced is written only after a person sees it
        // (the preview of the web run, or one click on the card) - never by an unattended run (autoPrepare). The same for
        // every lab code while a lone certificate-like document is on the order (converted, questioned or re-typed: a text
        // reading of it counts too)
        $certLike = DocumentRepository::hasCertificateLikeDocument($this->pdo, $orderId);
        foreach ($results as &$card) {
            if (!empty($labCertGrid[(string)($card['item_code'] ?? '')])
                || ($certLike && in_array((string)($card['item_code'] ?? ''), PricingService::LAB_CERTIFICATE_CODES, true))) {
                $card['needs_confirm'] = true;
            }
        }
        unset($card);

        return $results;
    }

    /**
     * Applies one or all smart suggestions to wo_boq_items (marked user_reviewed because the engineer clicked Apply).
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $suggestions
     * «طبّق الكل» ($onlyCode null) never applies a card of an unconfirmed material link (`link_unconfirmed`: «proposed» /
     * «conflict»): counted in `skipped_unconfirmed` (cards with a quantity), each applied by its own button.
     *
     * @return array{applied:int,total_value:float,skipped_unconfirmed:int}
     */
    public function applySuggestions(
        array $order,
        array $suggestions,
        ?string $onlyCode,
        int $userId,
        string $actorRole,
        ?float $customQty = null,
        string $verificationState = 'user_reviewed'
    ): array {
        $orderId = (int)$order['id'];
        $applied = 0;
        $totalVal = 0.0;
        $skippedUnconfirmed = 0;

        $pricing = new PricingService($this->catalogRepo);
        foreach ($suggestions as $s) {
            if ($onlyCode !== null && strtoupper($onlyCode) !== strtoupper((string)$s['item_code'])) {
                continue;
            }
            $code = (string)$s['item_code'];
            $suggestedQty = (float)$s['quantity'];
            $isEdited = ($onlyCode !== null && $customQty !== null && $customQty > 0 && abs($customQty - $suggestedQty) > 0.001);
            $qty = ($onlyCode !== null && $customQty !== null && $customQty > 0) ? round($customQty, 3) : $suggestedQty;
            if ($qty <= 0) {
                continue; // a card with a blank quantity (M2 site question) is applied only with a typed quantity
            }
            if ($onlyCode === null && !empty($s['link_unconfirmed'])) {
                $skippedUnconfirmed++; // a person applies it from its card only
                continue;
            }
            $resolved = $pricing->resolveItemForOrder($code, $order, (string)$s['description'], (string)$s['unit']);
            $cPrice = $resolved['contractor_price'];
            $sPrice = $resolved['consultant_price'];
            $tier = (string)($s['confidence_tier'] ?? 'B');

            $this->boqRepo->addItem($orderId, [
                'contract_item_id'      => $resolved['catalog_id'],
                'item_code'             => $resolved['target_code'] !== '' ? $resolved['target_code'] : $code,
                'description'           => $resolved['description'] ?? (string)$s['description'],
                'unit'                  => $resolved['unit'] ?? (string)$s['unit'],
                'quantity'              => $qty,
                'contractor_unit_price' => $cPrice,
                'consultant_unit_price' => $sPrice,
                'source'                => in_array((string)$s['source_tag'], ['sap', 'ocr', 'rules'], true) ? (string)$s['source_tag'] : 'rules',
                'confidence_tier'       => $tier,
                'verification_state'    => $verificationState === 'auto_extracted' ? 'auto_extracted' : 'user_reviewed',
                'source_ref'            => $verificationState === 'auto_extracted'
                    ? 'استنتاج تلقائي من المرفقات (' . (string)$s['category'] . ')'
                    : 'مقترح ذكي مؤكد بشرياً (' . (string)$s['category'] . ')',
                'notes'                 => (string)$s['reason'],
            ], $userId);

            if ($verificationState !== 'auto_extracted') {
                $this->recordFeedback(
                    $orderId,
                    (string)($order['wo_type'] ?? ''),
                    $resolved['target_code'] !== '' ? $resolved['target_code'] : $code,
                    (string)($s['source_id'] ?? 'S-01'),
                    $tier,
                    $isEdited ? 'edited' : 'applied',
                    null,
                    $suggestedQty,
                    $qty,
                    (string)($s['source_hash'] ?? ''),
                    $userId,
                    $actorRole
                );
            }

            $applied++;
            $totalVal = round($totalVal + ($cPrice !== null ? $qty * $cPrice : 0.0), 2);
        }

        if ($applied > 0) {
            $this->auditLogger->log(
                $orderId,
                'boq.smart_suggestions_applied',
                $userId,
                $actorRole,
                null,
                ['applied' => $applied, 'only_code' => $onlyCode, 'estimated_value' => $totalVal],
                $onlyCode !== null ? "تطبيق المقترح الذكي للبند {$onlyCode}" : "تطبيق {$applied} مقترحاً ذكياً على المقايسة"
            );
        }

        return ['applied' => $applied, 'total_value' => $totalVal, 'skipped_unconfirmed' => $skippedUnconfirmed];
    }

    /**
     * Creative One-Click SEC Scenario Builder:
     * Generates trench row + full excavation/reinstatement BOQ + cable pulling + joints + terminations
     * + exact contract-year VLF/PD tests + GIS + scaled lab tests in ONE click!
     * Strictly honors D-09: generated items enter as 'auto_extracted' for fast guided human confirmation.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $input
     * @return array{scenario:string,trench_items:int,work_items:int,total_added:int}
     */
    public function applyScenarioPreset(
        array $order,
        string $scenario,
        array $input,
        TrenchCalcEngine $trenchCalc,
        int $userId,
        string $actorRole
    ): array {
        $orderId = (int)$order['id'];
        $priceYear = CatalogRepository::detectPriceYear($order);
        $woType = trim((string)($order['wo_type'] ?? ''));

        // Typed values go through the one server-side number check (Helpers::parseUserNumber): «12abc» / «1,2,3» /
        // a negative value is refused with a clear message instead of being cast to a wrong number.
        $lengthM = max(1.0, round(Helpers::parseUserNumber($input['length_m'] ?? null, 'طول المسار (م)') ?? 50.0, 2));
        $cables  = max(1, min(16, (int)(Helpers::parseUserNumber($input['cables'] ?? null, 'عدد الكابلات', false, true) ?? 1)));
        $layer   = trim((string)($input['street_layer'] ?? 'إسفلتي رئيسي / فرعي'));
        if (!in_array($layer, TrenchCalcEngine::STREET_LAYERS, true)) {
            $layer = 'إسفلتي رئيسي / فرعي';
        }
        $soil    = ($layer === 'ترابي' || $layer === 'بلاط') ? 'باستخدام نواتج الحفريه' : 'عاديه';
        $pWidth  = ($layer === 'إسفلتي مصان') ? max(2.0, round(Helpers::parseUserNumber($input['protected_width'] ?? null, 'عرض الشارع المصان (م)') ?? 2.0, 2)) : 0.0;
        $paver   = ($layer === 'إسفلتي مصان' && $pWidth >= 2.0) ? 1 : 0;

        $isMvScenario = in_array($scenario, ['mv_network_460', 'substation_450', 'fault_repair_mv'], true);
        $lvCount = $scenario === 'substation_450' ? 1 : ($isMvScenario ? 0 : $cables);
        $mvCount = $isMvScenario ? $cables : 0;

        // 1. Add Trench Row & compute all excavation/reinstatement/milling/paver items via TrenchCalcEngine
        $trenchCalc->addTrenchRow($orderId, [
            'street_layer'    => $layer,
            'soil_type'       => $soil,
            'lv_cables'       => $lvCount,
            'mv_cables'       => $mvCount,
            'length_m'        => $lengthM,
            'protected_width' => $pWidth,
            'use_paver'       => $paver,
            'tile_width'      => $layer === 'بلاط' ? 0.6 : 0.0,
            'tile_type'       => $layer === 'بلاط' ? '306020003' : '',
            'notes'           => "قالب سيناريو ذكي ({$scenario}) — {$lengthM} م",
        ]);
        $trenchRes = $trenchCalc->calculateAndSyncBoq($orderId, $userId);

        // 2. Build scenario-specific electrical, test, GIS & lab items (contract-year aware!)
        $vlfCode = $priceYear === 2021 ? '311000016' : '310000020';
        $pdCode  = $priceYear === 2021 ? '311000018' : '310000023';
        // lab tests: the one formula L1 / L2 / L3 (TrenchCalcEngine::labTestsExpected) on the scenario's trench row
        $scenarioLab = TrenchCalcEngine::labTestsExpected([['street_layer' => $layer, 'length_m' => $lengthM, 'tile_type' => $layer === 'بلاط' ? '306020003' : '']], []);

        /** @var array<int, array{0:string,1:float,2:string}> $itemsToAdd */
        $itemsToAdd = [];

        if ($scenario === 'mv_network_460') {
            $cableLen = round($lengthM * $mvCount, 2);
            $terms = (float)(2 * $mvCount);
            $joints = $lengthM >= 250.0 ? (float)(floor($lengthM / 250.0) * $mvCount) : 0.0;
            $itemsToAdd[] = ['304010202', $cableLen, "تمديد كابل ج.متوسط 3×500 ({$mvCount} كابل × {$lengthM}م — بلا سماحية)"];
            $itemsToAdd[] = ['305020402', $terms, "نهايات طرفية ج.متوسط ({$mvCount} مسار × 2 طرف)"];
            if ($joints > 0) {
                $itemsToAdd[] = ['305020102', $joints, "وصلات مستقيمة ج.متوسط (وصلة لكل 250م)"];
            }
            $itemsToAdd[] = [$vlfCode, (float)$mvCount, "اختبار موجة VLF مطابق لعدد المسارات ({$mvCount} — عقد {$priceYear})"];
            $itemsToAdd[] = [$pdCode, (float)$mvCount, "اختبار تفريغ جزئي PD مطابق لعدد المسارات ({$mvCount} — عقد {$priceYear})"];
        } elseif ($scenario === 'lv_service_402') {
            $laidHere = !in_array($woType, ['401', '801'], true);
            if ($laidHere) {
                $itemsToAdd[] = ['304010101', round($lengthM * $lvCount, 2), "تمديد كابل ج.منخفض ({$lvCount} × {$lengthM}م)"];
            }
            // B2 item 4 (owner decision 5): 402 = 2 ends per cable, 401 / 801 = 1 (the meter end — the cable is not laid here)
            $lvEnds = self::meterOrderLvTerminations($lvCount, $laidHere);
            $itemsToAdd[] = ['305010301', (float)$lvEnds, 'نهايات كابل ج.منخفض (' . ($laidHere ? "{$lvCount} كابل × طرفين: الكبينة + العداد" : "{$lvCount} كابل × طرف العداد بس — الكابل مش ممدود في الأمر") . ')'];
            $itemsToAdd[] = ['102000003', 1.0, 'الرفع المساحي (GIS) للعداد'];
        } elseif ($scenario === 'lv_feeder_430') {
            $itemsToAdd[] = ['304010102', round($lengthM * $lvCount, 2), "تمديد كابل ج.منخفض 300مم² ({$lvCount} × {$lengthM}م)"];
            // R2 / K-02: the one formula — a 300 feeder substation ↔ cabinet is connected at both ends
            $itemsToAdd[] = ['305010302', (float)TrenchCalcEngine::lvTerminationsExpected(0, 0, $lvCount, 0)['305010302'], 'نهايات كابل ج.منخفض أكبر من 185'];
            if ($lengthM >= 150.0) {
                $itemsToAdd[] = ['305010102', (float)$lvCount, 'وصلة كابل ج.منخفض أكبر من 185'];
            }
        } elseif ($scenario === 'substation_450') {
            $itemsToAdd[] = ['304010202', round($lengthM * $mvCount, 2), 'تمديد كابل ج.متوسط لتغذية المحطة'];
            $itemsToAdd[] = ['305020402', (float)(2 * $mvCount), 'نهايات ج.متوسط للمحطة'];
            $itemsToAdd[] = ['302010002', (float)(9 * $mvCount), 'مواسير عبور 6 بوصة (9م × عدد المسارات)'];
            $itemsToAdd[] = ['102000002', 1.0, 'الرفع المساحي (GIS) للمعدات الأرضية'];
            $itemsToAdd[] = [$vlfCode, (float)$mvCount, "اختبار VLF لكوابل المحطة (عقد {$priceYear})"];
            $itemsToAdd[] = [$pdCode, (float)$mvCount, "اختبار PD لكوابل المحطة (عقد {$priceYear})"];
        } elseif ($scenario === 'fault_repair_mv') {
            $itemsToAdd[] = ['305020102', (float)$mvCount, 'وصلة مستقيمة لإصلاح عطل كابل ج.متوسط'];
            $itemsToAdd[] = [$vlfCode, (float)$mvCount, "اختبار VLF بعد إصلاح العطل (عقد {$priceYear})"];
        } else {
            $itemsToAdd[] = ['305010101', (float)$lvCount, 'وصلة مستقيمة لإصلاح عطل ج.منخفض'];
        }

        // Lab tests from the trench surface (rules L1 / L2 / L3, with their status «مقترحة» / «استرشادية») — on a 2021 order
        // only: the lab items are cancelled from the 2026 contract (decision ق1, CatalogRepository::isCancelledCodeForYear)
        // batch 25 B1: never when the order already carries its lab certificate (its lines from the certificate form / the
        // owner's document): the certificate gives every lab number, a code it leaves blank is 0
        // nor when a certificate was read from the page images, proven or «راجع»
        $scenarioBoq = $this->boqRepo->listByOrder($orderId);
        // nor when an attached certificate is not read yet: lab quantities come from the certificate only
        $scenarioOcr = new OcrService($this->pdo);
        $scenarioReadings = $scenarioOcr->listByOrder($orderId);
        $labRead = OcrService::labCertificateState($scenarioReadings)['state'] !== 'none'
            || ($priceYear === 2021 && $scenarioOcr->labCertificateUnread($orderId, $scenarioReadings));
        foreach ($labRead || TrenchCalcEngine::labCertificateLines($scenarioBoq) !== [] ? [] : $scenarioLab['items'] as $labCode => $li) {
            if (CatalogRepository::isCancelledCodeForYear((string)$labCode, $priceYear)) {
                continue;
            }
            $itemsToAdd[] = [(string)$labCode, (float)$li['qty'], self::supplementaryRuleNote(self::supplementaryRule((string)$li['rule'], (string)$li['status'], (string)$li['formula']))];
        }

        $existingCodes = [];
        foreach ($scenarioBoq as $bi) {
            $existingCodes[strtoupper((string)$bi['item_code'])] = true;
        }

        $workAdded = 0;
        foreach ($itemsToAdd as [$code, $qty, $reason]) {
            if ($qty <= 0 || isset($existingCodes[strtoupper($code)])) {
                continue;
            }
            $ci = $this->catalogRepo->findByCodeAnyYear($code);
            $cPrice = $ci !== null ? CatalogRepository::resolvePriceForOrder($ci, $order) : null;
            $sPrice = $ci !== null ? CatalogRepository::resolveConsultantPriceForOrder($ci, $order) : null;

            $this->boqRepo->addItem($orderId, [
                'contract_item_id'      => $ci !== null ? (int)$ci['id'] : null,
                'item_code'             => $code,
                'description'           => $ci !== null ? (string)$ci['description'] : "بند عقد موحد {$code}",
                'unit'                  => $ci !== null ? (string)$ci['unit'] : 'EA',
                'quantity'              => $qty,
                'contractor_unit_price' => $cPrice,
                'consultant_unit_price' => $sPrice,
                'source'                => 'rules',
                'verification_state'    => 'auto_extracted',
                'source_ref'            => 'توليد ذكي بضغطة واحدة — قالب سيناريو ' . $scenario,
                'notes'                 => $reason,
            ], $userId);
            $existingCodes[strtoupper($code)] = true;
            $workAdded++;
        }

        $this->auditLogger->log(
            $orderId,
            'boq.scenario_preset_applied',
            $userId,
            $actorRole,
            null,
            ['scenario' => $scenario, 'length_m' => $lengthM, 'cables' => $cables, 'layer' => $layer, 'trench_items' => $trenchRes['generated'], 'work_items' => $workAdded],
            "توليد مقايسة فوري بقالب السيناريو ({$scenario}) بطول {$lengthM}م"
        );

        return [
            'scenario'     => $scenario,
            'trench_items' => (int)$trenchRes['generated'],
            'work_items'   => $workAdded,
            'total_added'  => (int)$trenchRes['generated'] + $workAdded,
        ];
    }
}
