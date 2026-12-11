<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

final class CatalogRepository
{
    /**
     * Consultant supervision = a percentage of the contractor price (owner 2026-12-09: «سعر الاستشاري اصلا فهو نسبة
     * بتتحسب علي سعر المقاول»). 2021: Cnslt21 (sheet of «2026_حساب كميات عقد 2026 النهائي.xlsx») = exactly 12 % of
     * PriceList212 on all 788 listed items (its column H = F / G), so an item without a Cnslt21 line takes 12 %.
     */
    public const CONSULTANT_RATE_2021 = 0.12;
    /**
     * 2026: «عقد الأستشاري» is a per-item list (no stated rate). An item WITHOUT a line there takes 8 % of the 2026
     * contractor price — owner decision 2026-12-09 (the dominant rate of the 2026 consultant list); a percentage item
     * (unit «%») keeps consultant = contractor, as the list does for 802000001 / 301010307 / 301010308.
     */
    public const CONSULTANT_RATE_2026_NO_LINE = 0.08;
    /**
     * Lab items get NO consultant percentage in either year (owner 2026-12-09 «بنود المختبر الاستشاري مش بياخد عليها
     * نسبه»; the official form «نموذج استشاري أعمال» gives the lab rows #N/A = 0). Identified by the catalog's lab
     * category (17 rows 307010001-307050003) — not by the code prefix 307, which is a pillar / RMU base group in 2026.
     */
    public const LAB_CATEGORY = 'اختبارات التربة والإسفلت (المختبر)';

    /**
     * The first contract number with a consultant (owner 2026-12-09 «مكنش في استشاري قبل 2021»): the consultant
     * (supervision) exists only from the 2021 unified contract on. SAP contract numbers are sequential; on mi_pro every
     * contract below this number was delivered before the 2021 unified contract started (0020841015 2009-03 → 2013-07,
     * 4400001618 2010-02 → 2017-12, 4400008652 2016-11 → 2021-05-30 — the predecessor of 4400014765, which starts
     * 2021-06-03 —, 4400008646 / 49 / 59 / 4400008716 / 18 2017-08 → 2021-01) and every contract from it on after
     * (4400014762-80, 44000155xx-156xx, 4400019433: 2021-06 → 2026; 44000236xx-237xx: the 2026 unified contracts).
     */
    public const FIRST_CONSULTANT_CONTRACT = '4400014762';

    /**
     * Whether the order's contract has a consultant at all (FIRST_CONSULTANT_CONTRACT). False = every line's consultant
     * price is 0 — at pricing time and in every recalculation — with no percentage. An order without a (numeric)
     * contract number keeps the current behaviour (its contract is unknown — never guessed to «no consultant»).
     *
     * @param array<string, mixed> $order
     */
    public static function hasConsultant(array $order): bool
    {
        $cno = trim((string)($order['contract_no'] ?? ''));
        if (preg_match('/^[0-9]{10}$/', $cno) !== 1) {
            return true;
        }
        return strcmp($cno, self::FIRST_CONSULTANT_CONTRACT) >= 0;
    }

    /**
     * The 2026 test items 404000001-3 (borehole, earth resistance, soil resistivity) are tests too: the owner's lab rule
     * applies — no supervision % (coordinator round 4, 2026-12-09; migration 038 sets their consultant prices to 0).
     */
    public const TEST_CATEGORY_2026 = 'اختبارات التربة الخاصة بإنشاء محطات التوزيع الرئيسية لمشاريع تسليم المفتاح';

    /**
     * The lab category only (migration 037 is written against exactly this set). For the consultant rule use
     * isNoSupervisionItem(), which also covers the 2026 test items.
     *
     * @param array<string, mixed> $catalogItem
     */
    public static function isLabItem(array $catalogItem): bool
    {
        return trim((string)($catalogItem['category'] ?? '')) === self::LAB_CATEGORY;
    }

    /**
     * Items with NO consultant supervision % in either year: the lab items and the 2026 test items (owner's lab rule).
     *
     * @param array<string, mixed> $catalogItem
     */
    public static function isNoSupervisionItem(array $catalogItem): bool
    {
        return self::isLabItem($catalogItem) || trim((string)($catalogItem['category'] ?? '')) === self::TEST_CATEGORY_2026;
    }

    /**
     * Owner decision 2026-12-09 «القايمة الرسمية = صفر»: the 22 items with an EXPLICIT 0 in the official 2026 consultant
     * list (Cnslt26.csv, horus-maqawelona csv_export; migration 038 refuses unless this set equals the list's zero items
     * in the catalog). «عقد الأستشاري» has no line for 21 of them and 10.3 for 306010006 — Cnslt26 (0) wins there, as the
     * 2027 workbook's «عقد الأستشاري» (row 1257, no price) does.
     */
    public const CONSULTANT_2026_OFFICIAL_ZERO = [
        '101000001', '101000002', '102000001', '102000002', '102000003', '102000006', '306010006',
        '401000002', '401000003', '401000004', '401000005', '401000021', '401000022', '401000023', '401000024', '401000025',
        '404000001', '404000002', '801000001', '801000002', '801000003', '900000001',
    ];

    /**
     * The groups with no consultant (owner decision 2026-12-09 «القايمة الرسمية = صفر») for an item that has NO value in
     * the year's official list: 2026 — survey 101 / 102, services 401, tests 404, distance 801, 900000001 (absent ones:
     * 102000004, 102000005, 401000020, 404000003); 2021 (by the 2021 code) — the 17 lab items, survey 101 / 102,
     * services 401, 801000001-4, 900000001. Any other item without a list value takes the year's rate (2021 12 %, 2026 8 %).
     *
     * @param array<string, mixed> $catalogItem
     */
    public static function isNoConsultantGroup(string $code, int $year, array $catalogItem = []): bool
    {
        $code = trim($code);
        if (self::isNoSupervisionItem($catalogItem) || $code === '900000001' || preg_match('/^(101|102|401)/', $code) === 1) {
            return true;
        }
        if ($year === 2021) {
            return in_array($code, ['801000001', '801000002', '801000003', '801000004'], true);
        }
        return preg_match('/^(404|801)/', $code) === 1;
    }

    /**
     * Whether a consultant price of 0 for this item on this order is the official value (and not «no price»): no consultant
     * on the order's contract, an explicit 2021 value (consultant_price_2021 is nullable, so 0 is deliberate) or a 2021
     * no-consultant group, a 2026 explicit 0 of the official list (CONSULTANT_2026_OFFICIAL_ZERO) or a 2026 no-consultant
     * group. Used by the catalog-change repricer, which otherwise reads a 0 consultant price as «not priced».
     *
     * @param array<string, mixed> $catalogItem
     * @param array<string, mixed> $order
     */
    public static function isConsultantZeroByRule(array $catalogItem, array $order): bool
    {
        if (!self::hasConsultant($order)) {
            return true;
        }
        $code = (string)($catalogItem['item_code'] ?? '');
        if (self::detectPriceYear($order) === 2021) {
            $code21 = trim((string)($catalogItem['code_2021'] ?? '')) !== '' ? (string)$catalogItem['code_2021'] : $code;
            return (isset($catalogItem['consultant_price_2021']) && $catalogItem['consultant_price_2021'] !== null && (float)$catalogItem['consultant_price_2021'] == 0.0)
                || self::isNoConsultantGroup($code21, 2021, $catalogItem);
        }
        return in_array($code, self::CONSULTANT_2026_OFFICIAL_ZERO, true) || self::isNoConsultantGroup($code, 2026, $catalogItem);
    }

    /**
     * The 2021 work items SEC cancelled from the 2026 contract (official list: UDSMtrlMnl2026D.xlsx sheet «بنود عمل ملغية
     * من العقد», rows 1-82, column F = «ملغي»; SHA-256 d1f95a6f…b20; HORUS ADR-125 data/uds_cancelled_items.json). 77 codes
     * have no 2026 counterpart (column G = #N/A) …
     */
    public const CANCELLED_2021_CODES = [
        '301010225', '301010226', '301010227', '301010228', '301010229', '301010230', '301010231', '301010232', '301010233',
        '301010234', '301010235', '301010236', '301010237', '301010238', '301010239', '301010240', '301010241', '301010242',
        '301010243', '301010244', '301010245', '301010246', '301010247', '301010248', '301010249', '301010250', '301010251',
        '301010252', '301010253', '301010254', '301010255', '301010256', '301010257', '301010258', '301010259', '301010260',
        '301010261', '301010262', '301010263', '301010264', '301010265', '301010266', '301010267', '301010268', '301010269',
        '301010270', '301010271', '301010272',
        '307010001', '307010002', '307010003', '307010004', '307010005', '307020001', '307020002', '307020003', '307020004',
        '307030001', '307030002', '307040001', '307040002', '307040003', '307050001', '307050002', '307050003',
        '707000011', '707000012', '707000015', '707000018', '707000024', '707000025', '707000029', '707000033', '707000034',
        '707000037', '707000040', '707000042',
    ];
    /**
     * … and 5 more whose NUMBER lives on in 2026 for another work (column G = the same code): the 2021 item is cancelled,
     * the 2026 item with that number is a different, valid 2026 item (e.g. 2021 steel pole 201040003 vs 2026 concrete pole).
     */
    public const REUSED_2021_CODES = ['201040003', '206000003', '707000001', '707000002', '707000007'];

    /**
     * Whether this catalog row IS a 2021 item cancelled from the 2026 contract (migration 061): its mark
     * (contract_items.cancelled_in_2026 = 1), or — for a caller that selected only some columns — its 2021 identity: the
     * row's 2021 code is in the official cancelled list AND the row carries that 2021 item itself (a 2021-only «21/…» row,
     * or a row whose own code is the 2021 code, like the 17 lab rows). A 2026 row that merely shares a reused number
     * (row 201040003 ← 2021 201040004) is NOT cancelled. A cancelled row is never priced on a 2026 (or unknown-year)
     * order; a 2021 order prices it as before.
     *
     * @param array<string, mixed> $catalogItem
     */
    public static function isCancelledIn2026(array $catalogItem): bool
    {
        if (isset($catalogItem['cancelled_in_2026']) && (int)$catalogItem['cancelled_in_2026'] === 1) {
            return true;
        }
        $c21 = trim((string)($catalogItem['code_2021'] ?? ''));
        if ($c21 === '' || (!in_array($c21, self::CANCELLED_2021_CODES, true) && !in_array($c21, self::REUSED_2021_CODES, true))) {
            return false;
        }
        // repriceForOrderContract selects the catalog code as code_2026 (item_code there is the BOQ line's code)
        $own = trim((string)($catalogItem['code_2026'] ?? $catalogItem['item_code'] ?? ''));
        return $own === $c21 || $own === '21/' . $c21;
    }

    /**
     * Whether the engine must NOT propose or add this BOQ code on an order of this price-list year: a code of the official
     * cancelled list (CANCELLED_2021_CODES — the lab items 307010001-307050003, 301010225-272, 707…; «21/…» too) on an
     * order that is not a 2021 order (decision ق1, docs/team_prices_2021_decision_2026-12-09.md). A reused number
     * (REUSED_2021_CODES) is a valid 2026 item and is not blocked; a 2021 order uses every code as before.
     */
    public static function isCancelledCodeForYear(string $code, int $year): bool
    {
        if ($year === 2021) {
            return false;
        }
        $c = (string)preg_replace('/^21\//', '', strtoupper(trim($code)));
        return in_array($c, self::CANCELLED_2021_CODES, true);
    }

    /** «التركيب الجديد» of the annex = the 501 meter-installation items (HORUS ADR-223): 2021 — every 501 item … */
    private const ANNEX_501_2021 = ['501010001', '501010002', '501010003', '501010004', '501010005', '501010006', '501010007',
        '501020001', '501020002', '501020003', '501020004'];
    /** … 2026 — every 501 item except the two whose official description is a replacement («استبدال»: 501010009, 501010013) */
    private const ANNEX_501_2026 = ['501010001', '501010002', '501010003', '501010004', '501010005', '501010006', '501010007',
        '501010008', '501010010', '501010011', '501010012', '501010014', '501010015', '501020001', '501020002', '501020003',
        '501020004', '501020005'];
    private const ANNEX_50401 = ['504010001', '504010002', '504010003', '504010004'];

    /**
     * The 20 «do not use with» pairs of the official 2021 annex («2021_الملحق التفصيلي لشرح بنود العقد الموحد.xlsx», sheet
     * «الملف الشامل», column H; the row is annex_row), resolved per edition by the source hierarchy (team prices task 2,
     * evidence and hierarchy: database/data/annex_exclusion_pairs_2026-12-09.json): 2021 always; 2026 only when the item and
     * every code the sentence names keep their number and description in «المقارنة» (ADR-223). status «review» (L-21,
     * settled 2026-12-11 from the sources): the quantity model (O53) combines the pair, 4 approved statements carry both
     * (252062016, 262005827, 262008615, 262012833) and the owner's engines read the annex sentence as «the tile area must
     * not also sit in the 301010308 basis» (HORUS Laravel CompanionItemNotes, HORUS ADR-223 advisory) ⇒ the pair is allowed;
     * the engine names it as a check (info), no «خطر خصم», no readiness weight. A finding is never a block and never a
     * changed figure.
     */
    public const ANNEX_EXCLUSION_PAIRS = [
        ['item' => '305010401', 'with' => ['2021' => self::ANNEX_501_2021, '2026' => self::ANNEX_501_2026], 'status' => 'applies', 'annex_row' => 424],
        ['item' => '305010402', 'with' => ['2021' => self::ANNEX_501_2021, '2026' => self::ANNEX_501_2026], 'status' => 'applies', 'annex_row' => 425],
        ['item' => '506000003', 'with' => ['2021' => self::ANNEX_501_2021, '2026' => self::ANNEX_501_2026], 'status' => 'applies', 'annex_row' => 777],
        ['item' => '506000004', 'with' => ['2021' => self::ANNEX_501_2021, '2026' => self::ANNEX_501_2026], 'status' => 'applies', 'annex_row' => 778],
        ['item' => '401000008', 'with' => ['2021' => self::ANNEX_501_2021, '2026' => []], 'status' => 'applies', 'annex_row' => 683],
        ['item' => '401000009', 'with' => ['2021' => self::ANNEX_501_2021, '2026' => []], 'status' => 'applies', 'annex_row' => 684],
        ['item' => '305010501', 'with' => ['2021' => self::ANNEX_501_2021, '2026' => self::ANNEX_501_2026], 'status' => 'applies', 'annex_row' => 427],
        ['item' => '305010502', 'with' => ['2021' => self::ANNEX_501_2021, '2026' => self::ANNEX_501_2026], 'status' => 'applies', 'annex_row' => 428],
        ['item' => '305020503', 'with' => ['2021' => self::ANNEX_501_2021, '2026' => self::ANNEX_501_2026], 'status' => 'applies', 'annex_row' => 456],
        ['item' => '504020001', 'with' => ['2021' => self::ANNEX_50401, '2026' => self::ANNEX_50401], 'status' => 'applies', 'annex_row' => 761],
        ['item' => '306020001', 'with' => ['2021' => ['301010308'], '2026' => ['301010308']], 'status' => 'review', 'annex_row' => 465],
        ['item' => '306020002', 'with' => ['2021' => ['301010308'], '2026' => ['301010308']], 'status' => 'review', 'annex_row' => 466],
        ['item' => '306020004', 'with' => ['2021' => ['301010308'], '2026' => ['301010308']], 'status' => 'applies', 'annex_row' => 468],
        ['item' => '601000003', 'with' => ['2021' => ['601000001'], '2026' => ['601000001']], 'status' => 'applies', 'annex_row' => 808],
        ['item' => '601000004', 'with' => ['2021' => ['601000001'], '2026' => ['601000001']], 'status' => 'applies', 'annex_row' => 809],
        ['item' => '601000010', 'with' => ['2021' => ['601000001'], '2026' => ['601000001']], 'status' => 'applies', 'annex_row' => 815],
        ['item' => '601000007', 'with' => ['2021' => ['601000001', '601000002'], '2026' => ['601000001', '601000002']], 'status' => 'applies', 'annex_row' => 812],
        ['item' => '601000008', 'with' => ['2021' => ['601000001', '601000002'], '2026' => ['601000001', '601000002']], 'status' => 'applies', 'annex_row' => 813],
        ['item' => '601000009', 'with' => ['2021' => ['601000001', '601000002'], '2026' => ['601000001', '601000002']], 'status' => 'applies', 'annex_row' => 814],
        ['item' => '401000004', 'with' => ['2021' => ['401000001', '401000002'], '2026' => []], 'status' => 'applies', 'annex_row' => 679],
    ];

    /**
     * The annex pairs present together among an order's BOQ codes for its price-list year (2021 = the 2021 codes, else
     * 2026): item + the partner codes found + status («applies» → the engine's review warning V-59; «review» → an info
     * check that the tile area is not also in the 301010308 basis) + the annex row. Codes are compared as 9 digits (leading zeros dropped).
     *
     * @param list<string> $codes
     * @return list<array{item:string, with:list<string>, status:string, annex_row:int}>
     */
    public static function annexExclusionConflicts(array $codes, int $year): array
    {
        $ed = $year === 2021 ? '2021' : '2026';
        $have = [];
        foreach ($codes as $c) {
            $c = ltrim(trim((string)$c), '0');
            if ($c !== '') {
                $have[str_pad($c, 9, '0', STR_PAD_LEFT)] = true;
            }
        }
        $out = [];
        foreach (self::ANNEX_EXCLUSION_PAIRS as $p) {
            if (!isset($have[$p['item']])) {
                continue;
            }
            $with = array_values(array_filter($p['with'][$ed], static fn(string $w): bool => isset($have[$w])));
            if ($with !== []) {
                $out[] = ['item' => $p['item'], 'with' => $with, 'status' => $p['status'], 'annex_row' => $p['annex_row']];
            }
        }
        return $out;
    }

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * The BOQ rows of a 2026 order that carry a 2021 item cancelled from the 2026 contract (isCancelledIn2026) — the
     * linked row (contract_item_id), or for an unlinked row (not an external-supplier price) its code: a row the code
     * resolves to for 2026 that is cancelled, or a code of the official cancelled list (CANCELLED_2021_CODES; a reused
     * number is a valid 2026 item). «code (catalog item_code)»; [] = none. For the engine's tier-B warning (V-58).
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @return list<string>
     */
    public function cancelledIn2026Items(array $boqItems): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn(array $b): int => (int)($b['contract_item_id'] ?? 0), $boqItems))));
        $byId = [];
        if ($ids !== []) {
            foreach ($this->pdo->query('SELECT * FROM contract_items WHERE id IN (' . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $byId[(int)$c['id']] = $c;
            }
        }
        $out = [];
        foreach ($boqItems as $b) {
            $code = trim((string)($b['item_code'] ?? ''));
            $cid = (int)($b['contract_item_id'] ?? 0);
            if ($cid > 0) {
                $cat = $byId[$cid] ?? null;
                $hit = is_array($cat) && self::isCancelledIn2026($cat);
            } elseif ((string)($b['price_source'] ?? '') === 'external_supplier' || $code === '') {
                $cat = null;
                $hit = false;
            } else {
                $cat = $this->findByCodeForYear($code, 2026);
                $hit = (is_array($cat) && self::isCancelledIn2026($cat)) || in_array(preg_replace('/^21\//', '', $code), self::CANCELLED_2021_CODES, true);
            }
            if ($hit) {
                $out[$code] = $code . (is_array($cat) && (string)$cat['item_code'] !== $code ? ' (' . $cat['item_code'] . ')' : '');
            }
        }
        return array_values($out);
    }

    /**
     * Decision ق1 (migration 063): what archiving the cancelled 2021 lines of 2026-contract orders would do, read from the
     * DB as it stands (no write). The orders: not deleted, contract year 2026 (priceYearInfo), with a line that
     * cancelledIn2026Items flags. Per order:
     *   - year from neither contract nor order field  → `unknown` (reported, never touched);
     *   - approved / with a version / a certificate or collection, or a flagged line approved_locked → `refused`
     *     (the caller writes nothing at all);
     *   - a flagged line the owner entered or decided (source 'manual', or source_ref starting with 'owner_decision') is
     *     `held` — reported with its reason, never archived — unless the decision names it ($named: order id => line ids,
     *     e.g. 172 => [2374, 3244, 3252]: 3244 is manual and named by ق1);
     *   - every other flagged line → `orders[id]['lines']` (to archive).
     * A 2021-contract order is never in it. $forUpdate locks the rows read (inside the caller's transaction).
     *
     * @param array<int, list<int>> $named
     * @return array{orders: array<int, array{order: array<string, mixed>, lines: list<array<string, mixed>>}>,
     *   held: list<array{order:int, wo_number:string, id:int, item_code:string, source:string, source_ref:string, reason:string}>,
     *   unknown: list<string>, refused: list<string>}
     */
    public function cancelled2021LinesPlan(array $named = [], bool $forUpdate = false): array
    {
        $lock = $forUpdate ? ' FOR UPDATE' : '';
        $codes = array_merge(self::CANCELLED_2021_CODES, array_map(static fn(string $c): string => '21/' . $c, self::CANCELLED_2021_CODES));
        $q = $this->pdo->prepare('SELECT DISTINCT wo.* FROM work_orders wo INNER JOIN wo_boq_items b ON b.work_order_id = wo.id
            LEFT JOIN contract_items ci ON ci.id = b.contract_item_id
            WHERE wo.deleted_at IS NULL AND (b.item_code IN (' . implode(',', array_fill(0, count($codes), '?')) . ') OR ci.cancelled_in_2026 = 1) ORDER BY wo.id' . $lock);
        $q->execute($codes);
        $bq = $this->pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :wo ORDER BY id' . $lock);
        $out = ['orders' => [], 'held' => [], 'unknown' => [], 'refused' => []];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $woId = (int)$o['id'];
            $info = self::priceYearInfo($o);
            if ($info['year'] !== 2026) {
                continue; // a 2021 order prices these items as before
            }
            $bq->execute([':wo' => $woId]);
            $lines = array_values(array_filter($bq->fetchAll(PDO::FETCH_ASSOC), fn(array $b): bool => $this->cancelledIn2026Items([$b]) !== []));
            if ($lines === []) {
                continue;
            }
            if ($info['source'] === 'unknown') {
                $out['unknown'][] = $woId . ' (' . $o['wo_number'] . '): ' . implode('، ', array_map(static fn(array $b): string => '#' . $b['id'] . ' ' . $b['item_code'], $lines));
                continue;
            }
            if (WorkOrderRepository::lockedOrder($this->pdo, $woId, (string)$o['status'])) {   // the one shared test (27b L4a)
                $out['refused'][] = "الأمر {$woId} ({$o['wo_number']}) معتمد / بنسخة / بشهادة (مقفول)";
            }
            $archive = [];
            foreach ($lines as $b) {
                if ((string)$b['verification_state'] === 'approved_locked') {
                    $out['refused'][] = "الأمر {$woId} سطر #{$b['id']} ({$b['item_code']}) approved_locked";
                }
                $src = (string)$b['source'];
                $ref = (string)($b['source_ref'] ?? '');
                $owner = $src === 'manual' || str_starts_with($ref, 'owner_decision');
                if ($owner && !in_array((int)$b['id'], $named[$woId] ?? [], true)) {
                    $out['held'][] = ['order' => $woId, 'wo_number' => (string)$o['wo_number'], 'id' => (int)$b['id'], 'item_code' => (string)$b['item_code'],
                        'source' => $src, 'source_ref' => $ref, 'reason' => $src === 'manual' ? 'سطر يدوي (source = manual) — قرار صاحبه، ما يتأرشفش من غير ما القرار يسمّيه'
                            : 'سطر بقرار المالك (source_ref = ' . $ref . ') — ما يتأرشفش من غير ما القرار يسمّيه'];
                    continue;
                }
                $archive[] = $b;
            }
            if ($archive !== []) {
                $out['orders'][$woId] = ['order' => $o, 'lines' => $archive];
            }
        }
        return $out;
    }

    /**
     * The catalog page's «الحالة» of an item between the two contracts, from the stored columns only (migration 061 set
     * cancelled_in_2026 from the official «بنود عمل ملغية من العقد» sheet; a «21/…» row is a 2021 code kept for 2021
     * orders; code_2021 is the official crosswalk). Display and filter only — prices read resolvePriceForOrder.
     */
    public const CATALOG_STATUSES = [
        'both'      => 'عقد 2021 + 2026',
        'new2026'   => 'جديد في 2026',
        'only2021'  => 'عقد 2021 بس',
        'cancelled' => 'ملغي في 2026',
    ];

    /** @var array<string, string> the SQL condition of each CATALOG_STATUSES key (same order of checks as catalogStatus) */
    private const CATALOG_STATUS_SQL = [
        'cancelled' => 'cancelled_in_2026 = 1',
        'only2021'  => "cancelled_in_2026 = 0 AND item_code LIKE '21/%'",
        'new2026'   => "cancelled_in_2026 = 0 AND item_code NOT LIKE '21/%' AND (code_2021 IS NULL OR code_2021 = '')",
        'both'      => "cancelled_in_2026 = 0 AND item_code NOT LIKE '21/%' AND code_2021 IS NOT NULL AND code_2021 <> ''",
    ];

    /** @param array<string, mixed> $item a contract_items row */
    public static function catalogStatus(array $item): string
    {
        if (self::isCancelledIn2026($item)) { // one judge with the pricing (cancelled_in_2026 + the official code list)
            return 'cancelled';
        }
        if (str_starts_with((string)($item['item_code'] ?? ''), '21/')) {
            return 'only2021';
        }
        return trim((string)($item['code_2021'] ?? '')) === '' ? 'new2026' : 'both';
    }

    /**
     * Active items per catalog status (for the filter's counts), with the same search / category as the list.
     *
     * @return array<string, int>
     */
    public function catalogStatusCounts(string $search = '', string $category = ''): array
    {
        [$where, $params] = $this->catalogWhere($search, $category, '');
        $out = array_fill_keys(array_keys(self::CATALOG_STATUSES), 0);
        foreach (self::CATALOG_STATUS_SQL as $key => $cond) {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM contract_items' . $where . ' AND (' . $cond . ')');
            $stmt->execute($params);
            $out[$key] = (int)$stmt->fetchColumn();
        }
        return $out;
    }

    /**
     * Every active item matching the filters, in code order (the catalog CSV export).
     *
     * @return list<array<string, mixed>>
     */
    public function listFiltered(string $search = '', string $category = '', string $status = ''): array
    {
        [$where, $params] = $this->catalogWhere($search, $category, $status);
        $stmt = $this->pdo->prepare('SELECT * FROM contract_items' . $where . ' ORDER BY item_code ASC');
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * The catalog list's WHERE (always « WHERE is_active = 1 …») and its parameters. An unknown status is ignored.
     *
     * @return array{0:string, 1:array<string, string>}
     */
    private function catalogWhere(string $search, string $category, string $status): array
    {
        $search = trim($search);
        $category = trim($category);
        $clauses = ['is_active = 1'];
        $params = [];

        if ($search !== '') {
            $like = '%' . $search . '%';
            // Phase 1: a 2021 contract code (code_2021) is searchable too — e.g. 309010515 lives on 2026 row 308010515
            $clauses[] = '(item_code LIKE :q1 OR code_2021 LIKE :q4 OR description LIKE :q2 OR category LIKE :q3)';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
        }
        if ($category !== '') {
            $clauses[] = 'category = :category';
            $params[':category'] = $category;
        }
        if (isset(self::CATALOG_STATUS_SQL[$status])) {
            $clauses[] = '(' . self::CATALOG_STATUS_SQL[$status] . ')';
        }
        return [' WHERE ' . implode(' AND ', $clauses), $params];
    }

    /**
     * Paginated catalog listing for fast rendering with 900+ SEC items.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int,page:int,pages:int,per_page:int}
     */
    public function listPaginated(string $search = '', string $category = '', int $page = 1, int $perPage = 50, string $status = ''): array
    {
        $page = max(1, $page);
        $perPage = max(10, min(200, $perPage));
        [$where, $params] = $this->catalogWhere($search, $category, $status);

        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM contract_items' . $where);
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        $pages = max(1, (int)ceil($total / $perPage));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * $perPage;

        $sql = 'SELECT * FROM contract_items' . $where . ' ORDER BY item_code ASC LIMIT ' . $perPage . ' OFFSET ' . $offset;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return [
            'items'    => $stmt->fetchAll(),
            'total'    => $total,
            'page'     => $page,
            'pages'    => $pages,
            'per_page' => $perPage,
        ];
    }

    /**
     * Resolves the authoritative contractor price for a work order based on its bound contract & price year (Principle 7).
     * Never coerces a missing 2021/2026 price into 0 — returns NULL if missing!
     *
     * @param array<string, mixed> $catalogItem
     * @param array<string, mixed> $order
     */
    public static function resolvePriceForOrder(array $catalogItem, array $order): ?float
    {
        if (!self::isPriced($order)) {
            return null; // ق-هـ: «عقد خارج التسعير» — no price, never the 2026 default
        }
        $year = self::detectPriceYear($order);
        if ($year === 2021) {
            return isset($catalogItem['price_2021']) && $catalogItem['price_2021'] !== null
                ? round((float)$catalogItem['price_2021'], 2)
                : null;
        }
        if (self::isCancelledIn2026($catalogItem)) {
            return null; // a 2021 item cancelled from the 2026 contract has no 2026 price (migration 061)
        }
        $p26 =isset($catalogItem['contractor_price']) && $catalogItem['contractor_price'] !== null
            ? (float)$catalogItem['contractor_price']
            : null;
        return ($p26 !== null && $p26 > 0) ? round($p26, 2) : null;
    }

    /**
     * Resolves the authoritative consultant supervision unit price for 2021 vs 2026
     * (backed by official contract consultant rate tables).
     * «كل أمر بعقده» (docs/audit_102000003_prices_2026-12-09.md): a 2021 order takes the 2021 columns ONLY — never the
     * 2026 consultant price. The consultant price is a percentage of the contractor price (owner 2026-12-09): a 2021
     * item without consultant_price_2021 (no line in Cnslt21) = CONSULTANT_RATE_2021 × price_2021, except the no-consultant
     * groups = 0 (isNoConsultantGroup: lab, survey 101 / 102, services 401, 801000001-4, 900000001 — owner «القايمة الرسمية
     * = صفر»); no 2021 contractor price = NULL (unpriced). Never the contractor price.
     * 4 decimals (contract_items.consultant_price is DECIMAL(14,4) since migration 038: 301010310 = 0.075).
     *
     * @param array<string, mixed> $catalogItem
     * @param array<string, mixed> $order
     */
    public static function resolveConsultantPriceForOrder(array $catalogItem, array $order): ?float
    {
        if (!self::isPriced($order)) {
            return null; // ق-هـ: «عقد خارج التسعير» — no price (before the no-consultant 0 of the old contracts)
        }
        if (!self::hasConsultant($order)) {
            return 0.0; // no consultant before the 2021 unified contract: 0 on every line, no percentage
        }
        $year = self::detectPriceYear($order);
        if ($year === 2021) {
            if (isset($catalogItem['consultant_price_2021']) && $catalogItem['consultant_price_2021'] !== null) {
                return round((float)$catalogItem['consultant_price_2021'], 4);
            }
            if (!isset($catalogItem['price_2021']) || $catalogItem['price_2021'] === null) {
                return null;
            }
            $code21 = trim((string)($catalogItem['code_2021'] ?? '')) !== '' ? (string)$catalogItem['code_2021'] : (string)($catalogItem['item_code'] ?? '');
            return self::isNoConsultantGroup($code21, 2021, $catalogItem) ? 0.0 : round(self::CONSULTANT_RATE_2021 * (float)$catalogItem['price_2021'], 4);
        }
        if (self::isCancelledIn2026($catalogItem)) {
            return null; // cancelled from the 2026 contract (migration 061): unpriced on a 2026 order, like its contractor price
        }
        if (isset($catalogItem['consultant_price']) && $catalogItem['consultant_price'] !== null) {
            return round((float)$catalogItem['consultant_price'], 4);
        }
        return null;
    }

    /**
     * Year-aware lookup: on 2021 contracts prefers matching code_2021 first (avoiding
     * 2021/2026 code collisions such as 308020101 = Transformer in 2021 vs RMU in 2026);
     * on 2026 contracts prefers matching item_code first.
     *
     * @return array<string, mixed>|null
     */
    public function findByCodeForYear(string $code, int $priceYear): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }
        // Phase 1: strict per contract. A 2021 order resolves ONLY by the 2021 contract code (code_2021); a 2026 order
        // ONLY by the 2026 code (item_code), never a «21/…» 2021-only row. The old cross-fallback priced a 2021 code
        // with the 2026 item carrying the same number (e.g. 2021 steel pole 201040003 → 2026 concrete pole 201040003).
        // The only fallback kept: a row with NO 2021 code at all whose 2026 code equals the code (lab tests before
        // migration 008 linked them) — never a row whose 2021 code is a different one.
        // Decisions ق3 / ق4 (migration 064): a 2021 code shared by a 2026 row without a 2021 price (unit M ≠ the 2021 unit EA)
        // and its «21/…» row with the 2021 price resolves to the row that HAS the 2021 price.
        if ($priceYear === 2021) {
            $stmt = $this->pdo->prepare("SELECT * FROM contract_items WHERE is_active = 1 AND (code_2021 = :c1 OR (item_code = :c2 AND (code_2021 IS NULL OR code_2021 = ''))) ORDER BY (code_2021 = :c3) DESC, (price_2021 IS NOT NULL) DESC, id LIMIT 1");
            $stmt->execute([':c1' => $code, ':c2' => $code, ':c3' => $code]);
        } else {
            $stmt = $this->pdo->prepare("SELECT * FROM contract_items WHERE is_active = 1 AND item_code = :c1 AND item_code NOT LIKE '21/%' LIMIT 1");
            $stmt->execute([':c1' => $code]);
        }
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * Review of the batch-1 gate (HIGH 1): the active catalog rows a code resolves to for a price year when there is MORE
     * THAN ONE and their prices for that year differ (contractor or consultant) — e.g. 2021 code 306010004 → rows 422
     * (86) and 423 (112). [] = the code is unambiguous. 2021: rows whose code_2021 = the code (findByCodeForYear picks
     * the first); 2026: item_code is unique, so never ambiguous. A row with no 2021 price is not a competing price
     * (findByCodeForYear prefers the priced row — decisions ق3 / ق4, e.g. 204010201 → row 141 NULL / «21/204010201» 334).
     *
     * @return list<array{id:int, item_code:string, code_2021:?string, contractor:?float, consultant:?float}>
     */
    public function ambiguousRowsForCode(string $code, int $priceYear): array
    {
        $code = trim($code);
        if ($code === '' || $priceYear !== 2021) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT id, item_code, code_2021, price_2021, consultant_price_2021 FROM contract_items WHERE is_active = 1 AND code_2021 = :c AND price_2021 IS NOT NULL ORDER BY id');
        $stmt->execute([':c' => $code]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) < 2) {
            return [];
        }
        $p = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
        $sig = array_unique(array_map(static fn(array $r): string => json_encode([$p($r['price_2021']), $p($r['consultant_price_2021'])]), $rows));
        if (count($sig) < 2) {
            return [];
        }
        return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'item_code' => (string)$r['item_code'], 'code_2021' => $r['code_2021'] === null ? null : (string)$r['code_2021'],
            'contractor' => $p($r['price_2021']), 'consultant' => $p($r['consultant_price_2021'])], $rows);
    }

    /**
     * Looks up a catalog item by either its 2026 item_code OR its official 2021 crosswalk code_2021.
     *
     * @return array<string, mixed>|null
     */
    public function findByCodeAnyYear(string $code): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM contract_items WHERE is_active = 1 AND (item_code = :c1 OR code_2021 = :c2) ORDER BY (item_code = :c3) DESC LIMIT 1');
        $stmt->execute([':c1' => $code, ':c2' => $code, ':c3' => $code]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $order
     */
    public static function detectPriceYear(array $order): int
    {
        return self::priceYearInfo($order)['year'];
    }

    /**
     * Price-list year of each known contract (P1-8). The contract decides the year — never a blanket 2026.
     * Source: sec_contracts labels («العقد الموحد 2021», «عقد العدادات (أسعار 2021)», «العقد الموحد 2026»).
     * ق-هـ (docs/owner_questions_from_refs_2026-12-09.md, type A): these three are the ONLY priced contracts — دليل الموظف
     * (docs/دليل_الموظف_إعداد_المقايسة.md:14 «أي عقد غير دول ما بيتسعّرش تلقائياً»). 4400008652 (the previous contract
     * 2016-11 → 2021-05) = PriceList212 (the 2021 list), «رسمي تشغيلي» per RN-035 §1 (docs/REVIEW_NOTES.md:769).
     * 0020841012 = PriceList212 too (batch 20): the owner's dated decision 2026-12-03, confirmed 2026-12-10 in xpro-sec
     * codex-QA 004 «PriceList212 لـ 4400008652 و20841012» (docs/CONFLICTS_LEDGER.md L-24) — a dated owner decision ranks
     * above the employee guide (a description of the screens), which ق-هـ had put first. Its consultant stays 0
     * (hasConsultant(): a contract before FIRST_CONSULTANT_CONTRACT, owner 2026-12-09 «مكنش في استشاري قبل 2021», L-23).
     * The other old contracts (0020841015, 4400001618 — RN-033 §2, docs/REVIEW_NOTES.md:728; 4400001618 = the Jeddah 2013
     * list, L-25, file missing) and every other contract are «خارج التسعير»: never priced automatically (isPriced()), no
     * 2026 default.
     */
    public const CONTRACT_PRICE_YEARS = [
        '4400014765' => 2021,
        '4400008652' => 2021,
        '0020841012' => 2021,
        '4400023690' => 2026,
    ];

    /**
     * Price-list year of the order's contract from CONTRACT_PRICE_YEARS only; NULL = contract unknown → year unknown.
     * For writes that must never guess (site-answer BOQ rows, migration 011) — detectPriceYear() keeps its 2026 fallback
     * for display / legacy callers.
     *
     * @param array<string, mixed> $order
     */
    public static function contractPriceYear(array $order): ?int
    {
        return self::CONTRACT_PRICE_YEARS[trim((string)($order['contract_no'] ?? ''))] ?? null;
    }

    /**
     * work_orders.price_list_ref label of a price-list year (same labels as WorkOrderRepository::updateMetadata);
     * '' when the year is unknown (contract not in CONTRACT_PRICE_YEARS — never guessed).
     */
    public static function priceListRef(?int $year): string
    {
        return match ($year) {
            2021 => 'العقد الموحد 2021',
            2026 => 'العقد الموحد 2026',
            default => '',
        };
    }

    /** ق-هـ: the label of an order whose contract is not priced (isPriced() false) — D-01 and the BOQ tab show it. */
    public const OUT_OF_PRICING_LABEL = 'عقد خارج التسعير';

    /**
     * Batch 25 M3 (coordinator 2026-12-10): the label of an order with NO contract number — neither on its header nor in
     * أولاب (OLAP). Nothing guesses one (no permit / attachment text, no 4400023690 default): with no contract and no
     * stored year the order is not priced (isPriced() false — every price NULL) until a person or OLAP gives it.
     */
    public const UNKNOWN_CONTRACT_LABEL = 'عقد غير معروف';

    /**
     * Whether the order's lines get a price at all (ق-هـ, docs/owner_questions_from_refs_2026-12-09.md, type A — دليل الموظف
     * :14, RN-033 §2, RN-035 §1). True for a contract of CONTRACT_PRICE_YEARS. A contract number outside it (the old
     * contracts 0020841015 / 4400001618 — 0020841012 is priced since batch 20, L-24 —, the small contracts, any typo) = «عقد خارج التسعير»: every price
     * NULL (resolvePriceForOrder / resolveConsultantPriceForOrder), whatever work_orders.price_year says — never the old
     * 2026 default. Without any contract number, a stored 2021 / 2026 year is the pricing context the code itself passes
     * (['contract_no' => '', 'price_year' => Y], e.g. TrenchCalcEngine::reviewInheritance) — priced; no year = NULL.
     *
     * @param array<string, mixed> $order
     */
    public static function isPriced(array $order): bool
    {
        return self::priceYearInfo($order)['priced'];
    }

    /**
     * Resolves the price-list year of a work order and where it came from:
     *  - 'contract'    : the order's contract is in CONTRACT_PRICE_YEARS (authoritative, overrides the order field)
     *  - 'order_field' : unknown contract — falls back to work_orders.price_year (needs confirmation)
     *  - 'unknown'     : unknown contract and no stored year (NULL): `year` = 2026 only to map item codes for display —
     *                    callers must show it as unknown (BOQ tab label, D-01) and never write a guessed year (site
     *                    answers / migrations use contractPriceYear()).
     * `priced` (ق-هـ): false for a contract outside CONTRACT_PRICE_YEARS («عقد خارج التسعير», even with a stored year) and
     * for an order with no contract and no year — its prices are NULL; `year` is then never a price year.
     * `mismatch` is true when the order's stored price_year disagrees with its contract.
     *
     * @param array<string, mixed> $order
     * @return array{year:int, source:string, mismatch:bool, priced:bool}
     */
    public static function priceYearInfo(array $order): array
    {
        $cno = trim((string)($order['contract_no'] ?? ''));
        $field = (int)($order['price_year'] ?? 0);
        if (isset(self::CONTRACT_PRICE_YEARS[$cno])) {
            $year = self::CONTRACT_PRICE_YEARS[$cno];
            return ['year' => $year, 'source' => 'contract', 'mismatch' => $field !== 0 && $field !== $year, 'priced' => true];
        }
        if ($field !== 2021 && $field !== 2026) {
            return ['year' => 2026, 'source' => 'unknown', 'mismatch' => false, 'priced' => false];
        }
        return ['year' => $field, 'source' => 'order_field', 'mismatch' => false, 'priced' => $cno === ''];
    }

    /**
     * Fast search over the 161 real SEC materials reference catalog.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchMaterialsFast(string $query, int $limit = 25): array
    {
        $query = trim($query);
        $limit = max(5, min(60, $limit));
        if ($query === '') {
            return $this->pdo->query("SELECT material_code, description, unit, unit_price FROM sec_materials_catalog ORDER BY material_code ASC LIMIT {$limit}")->fetchAll();
        }
        $like = '%' . $query . '%';
        $stmt = $this->pdo->prepare("
            SELECT material_code, description, unit, unit_price
            FROM sec_materials_catalog
            WHERE material_code LIKE :q1 OR description LIKE :q2
            ORDER BY (material_code LIKE :prefix) DESC, material_code ASC
            LIMIT {$limit}
        ");
        $stmt->execute([':q1' => $like, ':q2' => $like, ':prefix' => $query . '%']);
        return $stmt->fetchAll();
    }

    /**
     * Fast search for BOQ autocomplete (JSON API).
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchFast(string $query, int $limit = 25): array
    {
        $query = trim($query);
        $limit = max(5, min(60, $limit));
        if ($query === '') {
            $stmt = $this->pdo->query("SELECT id, item_code, code_2021, description, unit, category, contractor_price, consultant_price, price_2021 FROM contract_items WHERE is_active = 1 ORDER BY item_code ASC LIMIT {$limit}");
            return $stmt->fetchAll();
        }
        $like = '%' . $query . '%';
        $stmt = $this->pdo->prepare("
            SELECT id, item_code, code_2021, description, unit, category, contractor_price, consultant_price, price_2021
            FROM contract_items
            WHERE is_active = 1
              AND (item_code LIKE :q1 OR code_2021 LIKE :q4 OR description LIKE :q2 OR category LIKE :q3)
            ORDER BY (item_code LIKE :prefix OR code_2021 LIKE :prefix2) DESC, item_code ASC
            LIMIT {$limit}
        ");
        $stmt->execute([
            ':q1'     => $like,
            ':q2'     => $like,
            ':q3'     => $like,
            ':q4'     => $like,
            ':prefix' => $query . '%',
            ':prefix2' => $query . '%',
        ]);
        return $stmt->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(string $search = '', string $category = '', bool $onlyActive = false): array
    {
        $search = trim($search);
        $category = trim($category);

        $clauses = ['is_active = 1'];
        $params = [];

        if ($search !== '') {
            $like = '%' . $search . '%';
            // Phase 1: a 2021 contract code (code_2021) is searchable too — e.g. 309010515 lives on 2026 row 308010515
            $clauses[] = '(item_code LIKE :q1 OR code_2021 LIKE :q4 OR description LIKE :q2 OR category LIKE :q3)';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
        }

        if ($category !== '') {
            $clauses[] = 'category = :category';
            $params[':category'] = $category;
        }

        if ($onlyActive) {
            $clauses[] = 'is_active = 1';
        }

        $sql = 'SELECT * FROM contract_items';
        if ($clauses !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $clauses);
        }
        $sql .= ' ORDER BY item_code ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * @return array<int, string>
     */
    public function getCategories(): array
    {
        $stmt = $this->pdo->query("SELECT DISTINCT category FROM contract_items WHERE category <> '' ORDER BY category ASC");
        return $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM contract_items WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByCode(string $code, bool $includeInactive = false): ?array
    {
        // P0-2: inactive items (e.g. the D-01..D-15 demo rows) are never resolved for pricing or lookup
        $stmt = $this->pdo->prepare('SELECT * FROM contract_items WHERE item_code = :code' . ($includeInactive ? '' : ' AND is_active = 1') . ' LIMIT 1');
        $stmt->execute([':code' => trim($code)]);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @param array{item_code:string,description:string,unit:string,category:string,contractor_price:float,consultant_price:float,wo_types:string} $data
     */
    public function upsert(array $data): string
    {
        $existing = $this->findByCode($data['item_code'], true);

        if ($existing !== null) {
            $stmt = $this->pdo->prepare("
                UPDATE contract_items
                SET description = :description,
                    unit = :unit,
                    category = :category,
                    contractor_price = :contractor_price,
                    consultant_price = :consultant_price,
                    wo_types = :wo_types,
                    is_active = 1
                WHERE id = :id
            ");
            $stmt->execute([
                ':description'      => $data['description'],
                ':unit'             => $data['unit'],
                ':category'         => $data['category'],
                ':contractor_price' => $data['contractor_price'],
                ':consultant_price' => $data['consultant_price'],
                ':wo_types'         => $data['wo_types'],
                ':id'               => (int)$existing['id'],
            ]);
            return 'updated';
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO contract_items (
                item_code, description, unit, category,
                contractor_price, consultant_price, wo_types, is_active
            ) VALUES (
                :item_code, :description, :unit, :category,
                :contractor_price, :consultant_price, :wo_types, 1
            )
        ");
        $stmt->execute([
            ':item_code'        => $data['item_code'],
            ':description'      => $data['description'],
            ':unit'             => $data['unit'],
            ':category'         => $data['category'],
            ':contractor_price' => $data['contractor_price'],
            ':consultant_price' => $data['consultant_price'],
            ':wo_types'         => $data['wo_types'],
        ]);
        return 'inserted';
    }

    /**
     * upsert() that keeps what was not given and reports the price change it made (1.11: automatic repricing of
     * open orders). A NULL field = «not given» (an empty form field / import cell, or a column the file does not
     * have): on an UPDATE the existing value is kept — an empty cell is never an official 0 and never overwrites a
     * catalog price; on an INSERT the defaults apply (contractor 0, consultant = contractor price as the form says,
     * unit «عدد», category «عام», types «*»). change = NULL when neither price changed; before = the catalog row before
     * the save (NULL for a new item), after = the row after it.
     *
     * @param array{item_code:string,description:string,unit:?string,category:?string,contractor_price:?float,consultant_price:?float,wo_types:?string} $data
     * @return array{action:string, change:array{catalog_id:int, item_code:string, before:array<string, mixed>|null, after:array<string, mixed>}|null}
     */
    public function upsertTracked(array $data): array
    {
        $before = $this->findByCode($data['item_code'], true);
        $keep = static fn(string $k, mixed $default): mixed => $data[$k] ?? ($before !== null ? $before[$k] : $default);
        $contractor = (float)$keep('contractor_price', 0.0);
        $data = [
            'item_code'        => $data['item_code'],
            'description'      => $data['description'],
            'unit'             => (string)$keep('unit', 'عدد'),
            'category'         => (string)$keep('category', 'عام'),
            'contractor_price' => max(0.0, $contractor),
            'consultant_price' => max(0.0, (float)$keep('consultant_price', $contractor)),
            'wo_types'         => (string)$keep('wo_types', '*'),
        ];
        $action = $this->upsert($data);
        $after = $this->findByCode($data['item_code'], true);
        if ($after === null) {
            return ['action' => $action, 'change' => null];
        }
        $p = static fn(?array $r, string $k): ?float => $r !== null && $r[$k] !== null ? round((float)$r[$k], 2) : null;
        $changed = $p($before, 'contractor_price') !== $p($after, 'contractor_price') || $p($before, 'consultant_price') !== $p($after, 'consultant_price');
        return ['action' => $action, 'change' => $changed ? ['catalog_id' => (int)$after['id'], 'item_code' => (string)$after['item_code'], 'before' => $before, 'after' => $after] : null];
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM contract_items WHERE id = :id');
        $stmt->execute([':id' => $id]);
    }

    /**
     * Imports contract items from parsed spreadsheet rows (.xlsx / .csv).
     *
     * Review of 1.11 (H1 / H2 / M1):
     *  - columns are taken ONLY from a recognized header row (رقم البند / الوصف / الوحدة / التصنيف / سعر المقاول /
     *    سعر الاستشاري / أنواع الأوامر, or the English names) — never by position: a file without the price header has
     *    no price column (an unrelated column such as «402,430» is never read as a price). No header row → error;
     *  - an empty cell / a missing column keeps the existing value of an existing item (upsertTracked);
     *  - a price cell is checked with Helpers::parseUserNumber: an invalid value («12,5», «abc», a negative) rejects
     *    that whole row, reported with its row number in `rejected`;
     *  - all accepted rows are written in ONE transaction (all or none): a database error saves nothing.
     *
     * @param array<int, array<int, string>> $rows
     * @return array{inserted:int,updated:int,skipped:int,changes:array<int, array<string, mixed>>,rejected:array<int, string>}
     * @throws \InvalidArgumentException when the file has no recognizable header row
     */
    public function importRows(array $rows): array
    {
        $inserted = 0;
        $updated = 0;
        $skipped = 0;
        $changes = [];
        $rejected = [];

        if ($rows === []) {
            return ['inserted' => 0, 'updated' => 0, 'skipped' => 0, 'changes' => [], 'rejected' => []];
        }

        // Header row: the first row that names the code and the description columns (within the first 10 rows)
        $headerIdx = -1;
        $map = [];
        foreach (array_slice($rows, 0, 10, true) as $rIdx => $row) {
            $detected = [];
            foreach ($row as $cIdx => $cell) {
                $c = mb_strtolower(trim((string)$cell), 'UTF-8');
                if ($c === '') {
                    continue;
                }
                if (str_contains($c, 'كود') || str_contains($c, 'رقم البند') || str_contains($c, 'code') || $c === 'البند') {
                    $key = 'code';
                } elseif (str_contains($c, 'وصف') || str_contains($c, 'بيان') || str_contains($c, 'desc')) {
                    $key = 'description';
                } elseif (str_contains($c, 'وحد') || str_contains($c, 'unit')) {
                    $key = 'unit';
                } elseif (str_contains($c, 'تصنيف') || str_contains($c, 'فئة') || str_contains($c, 'cat')) {
                    $key = 'category';
                } elseif (str_contains($c, 'مقاول') || str_contains($c, 'contractor') || str_contains($c, 'سعر الوحدة') || $c === 'السعر' || $c === 'price') {
                    $key = 'contractor_price';
                } elseif (str_contains($c, 'استشاري') || str_contains($c, 'consultant')) {
                    $key = 'consultant_price';
                } elseif (str_contains($c, 'نوع') || str_contains($c, 'أنواع') || str_contains($c, 'انواع') || str_contains($c, 'wo_type') || str_contains($c, 'types')) {
                    $key = 'wo_types';
                } else {
                    continue;
                }
                $detected[$key] ??= (int)$cIdx;
            }
            if (isset($detected['code'], $detected['description'])) {
                $headerIdx = (int)$rIdx;
                $map = $detected;
                break;
            }
        }
        if ($headerIdx < 0) {
            throw new \InvalidArgumentException('الملف مافيهوش صف عناوين معروف (رقم البند، الوصف، …) — استخدم «تحميل قالب Excel». الأعمدة بتتقرا بأسمائها بس، مش بترتيبها.');
        }

        $cell = static function (array $row, string $key) use ($map): ?string {
            if (!isset($map[$key])) {
                return null; // column not in the file
            }
            $v = trim((string)($row[$map[$key]] ?? ''));
            return $v !== '' ? $v : null;
        };

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $count = count($rows);
            for ($i = $headerIdx + 1; $i < $count; $i++) {
                $row = $rows[$i];
                $rowNo = $i + 1; // spreadsheet row number
                $code = (string)$cell($row, 'code');
                $desc = (string)$cell($row, 'description');
                if ($code === '' || $desc === '') {
                    $skipped++;
                    continue;
                }
                try {
                    $contractorPrice = Helpers::parseUserNumber($cell($row, 'contractor_price'), 'سعر المقاول');
                    $consultantPrice = Helpers::parseUserNumber($cell($row, 'consultant_price'), 'سعر الاستشاري');
                } catch (\InvalidArgumentException $e) {
                    $rejected[] = 'صف ' . $rowNo . ' (' . Helpers::strSub($code, 0, 40) . '): ' . $e->getMessage();
                    continue;
                }
                $unit = $cell($row, 'unit');
                $category = $cell($row, 'category');
                $woTypes = $cell($row, 'wo_types');

                $tracked = $this->upsertTracked([
                    'item_code'        => Helpers::strSub($code, 0, 40),
                    'description'      => Helpers::strSub($desc, 0, 500),
                    'unit'             => $unit !== null ? Helpers::strSub($unit, 0, 40) : null,
                    'category'         => $category !== null ? Helpers::strSub($category, 0, 100) : null,
                    'contractor_price' => $contractorPrice,
                    'consultant_price' => $consultantPrice,
                    'wo_types'         => $woTypes !== null ? Helpers::strSub($woTypes, 0, 100) : null,
                ]);

                if ($tracked['action'] === 'inserted') {
                    $inserted++;
                } else {
                    $updated++;
                }
                if ($tracked['change'] !== null) {
                    $changes[] = $tracked['change'];
                }
            }
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'inserted' => $inserted,
            'updated'  => $updated,
            'skipped'  => $skipped,
            'changes'  => $changes, // price changes (1.11: rows of open orders still on the old price are repriced)
            'rejected' => $rejected,
        ];
    }

    public static function parseNumber(string $raw): float
    {
        $clean = str_replace([',', '٬', ' ', 'ر.س', 'SAR'], '', trim($raw));
        // Convert Arabic-Indic digits to ASCII
        $clean = strtr($clean, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٫' => '.',
        ]);
        return is_numeric($clean) ? round((float)$clean, 3) : 0.0;
    }

    /**
     * Writes a 2021 price list (keyed by 2021 item codes) onto the catalog.
     *
     * ROOT-CAUSE FIX (P0-2/B): the old importer matched the 2021 code against `item_code` (the 2026 code).
     * Where SEC renumbered an item between the contracts (e.g. 2021 309010101 → 2026 308010101) that wrote
     * the price of a DIFFERENT 2021 item onto the row — 102 rows looked "shifted". A 2021 price must only
     * ever be matched on `code_2021`.
     *
     * Unit guard (team prices task 3, row 610 = 2026 310000032 «M» ← 2021 311000030 «EA»): with $units2021 (2021 code =>
     * the 2021 list's unit) a price is written on a row ONLY when the 2021 unit is the row's unit (sameUnit). A row whose
     * unit differs — or a code the list gives no unit for — is never filled or overwritten: it is returned in
     * `refused_unit` (explicit, per row) and keeps its price_2021. A 2021 price per EA is not a price per M.
     * $units2021 = null keeps the legacy behaviour (no unit given at all — not used by scripts/import_2021_prices.php).
     *
     * @param array<string, float> $pricesByCode2021 2021 code => contractor price
     * @param bool $onlyMissing true = fill NULL prices only; false = also overwrite differing prices
     * @param array<string, string>|null $units2021 2021 code => 2021 unit (PriceList212 column «الوحدة»)
     * @return array{updated:int, unmatched:array<int,string>, refused_unit:list<array{code:string, catalog_id:int, item_code:string, unit:string, unit_2021:string, price_2021:?float, price:float}>}
     */
    public function apply2021PriceList(array $pricesByCode2021, bool $onlyMissing = true, ?array $units2021 = null): array
    {
        $upd = $this->pdo->prepare('UPDATE contract_items SET price_2021 = :p WHERE code_2021 = :c'
            . ($onlyMissing ? ' AND price_2021 IS NULL' : ' AND (price_2021 IS NULL OR price_2021 <> :p2)'));
        $updRow = $this->pdo->prepare('UPDATE contract_items SET price_2021 = :p WHERE id = :id'
            . ($onlyMissing ? ' AND price_2021 IS NULL' : ' AND (price_2021 IS NULL OR price_2021 <> :p2)'));
        $rowsOf = $this->pdo->prepare('SELECT id, item_code, unit, price_2021 FROM contract_items WHERE code_2021 = :c ORDER BY id');
        $exists = $this->pdo->prepare('SELECT COUNT(*) FROM contract_items WHERE code_2021 = :c');
        $updated = 0;
        $unmatched = [];
        $refused = [];
        foreach ($pricesByCode2021 as $code => $price) {
            $code = (string)$code;
            $p = round((float)$price, 2);
            if ($units2021 === null) {
                $params = [':p' => $p, ':c' => $code];
                if (!$onlyMissing) {
                    $params[':p2'] = $p;
                }
                $upd->execute($params);
                $updated += $upd->rowCount();
                $exists->execute([':c' => $code]);
                if ((int)$exists->fetchColumn() === 0) {
                    $unmatched[] = $code;
                }
                continue;
            }
            $rowsOf->execute([':c' => $code]);
            $rows = $rowsOf->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                $unmatched[] = $code;
                continue;
            }
            $u21 = trim((string)($units2021[$code] ?? ''));
            foreach ($rows as $r) {
                $wouldWrite = $r['price_2021'] === null || (!$onlyMissing && abs((float)$r['price_2021'] - $p) >= 0.005);
                if (!$wouldWrite) {
                    continue; // nothing to write on this row: neither filled nor overwritten
                }
                if ($u21 === '' || !self::sameUnit((string)$r['unit'], $u21)) {
                    $refused[] = ['code' => $code, 'catalog_id' => (int)$r['id'], 'item_code' => (string)$r['item_code'], 'unit' => (string)$r['unit'],
                        'unit_2021' => $u21, 'price_2021' => $r['price_2021'] === null ? null : (float)$r['price_2021'], 'price' => $p];
                    continue;
                }
                $params = [':p' => $p, ':id' => (int)$r['id']];
                if (!$onlyMissing) {
                    $params[':p2'] = $p;
                }
                $updRow->execute($params);
                $updated += $updRow->rowCount();
            }
        }
        return ['updated' => $updated, 'unmatched' => $unmatched, 'refused_unit' => $refused];
    }

    /**
     * Whether two unit texts of the contract lists are the same unit: case and spaces ignored, «العدد» / «عدد» = EA and
     * «م» / «متر» = M (PriceList212 writes 506000006 / 506000007 as «العدد»). Anything else must match exactly
     * (ST ≠ EA, M ≠ EA, M2 ≠ M).
     */
    public static function sameUnit(string $a, string $b): bool
    {
        $k = static function (string $u): string {
            $u = mb_strtoupper((string)preg_replace('/\s+/u', '', $u), 'UTF-8');
            return match ($u) {
                'العدد', 'عدد' => 'EA',
                'م', 'متر' => 'M',
                default => $u,
            };
        };
        return $k($a) !== '' && $k($a) === $k($b);
    }
}
