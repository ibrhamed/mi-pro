<?php
declare(strict_types=1);

namespace MiPro;

/**
 * Drawing vs BOQ comparison — READ ONLY (owner 2026-12-08, docs/reviewer/team/task_reader_compare_mode.md step 2).
 *
 * Compares what the drawing reader (tools/drawing_reader/read_drawing.py, schema horus-asbuilt-review/1; saved by
 * DrawingReader, or the older storage/reader_cache/<wo_number>.json) read from the as-built drawing with the order's BOQ lines and counted trench
 * rows. It never writes anything (no wo_boq_items, no wo_drawing_counts, no audit): it only receives data already read
 * and returns rows for display. Whatever the reader did not read is «ما اتقراش» (status not_read) — never 0, never an
 * error (CLAUDE.md «لا تخمين»).
 *
 * LV terminations follow rule R2 / K-02 through the ONE formula TrenchCalcEngine::lvTerminationsExpected (the same one
 * D-02 and V-24 use): 300 feeders (= new cabinets) × 2 connected ends, 70 / 185 cables × 1 connected end (RN-038).
 */
final class DrawingCompare
{
    public const SCHEMA = 'horus-asbuilt-review/1';
    /**
     * Rule R1 (the as-built table «تمديد»): [key, label, the table's cable sizes, the BOQ code] — 300 → 304010102,
     * 185 + 70 → 304010101, 3×500 → 304010202. One map for the order frame (tableRows) and V-23 (batch 27b, review L-1).
     */
    public const CABLE_TABLE_MAP = [
        ['cable_300', 'تمديد 300', ['300'], '304010102'],
        ['cable_185_70', 'تمديد 185 + 70', ['185', '70'], '304010101'],
        ['cable_500', 'تمديد 500', ['500'], '304010202'],
    ];

    public const NOT_READ_NOTE = 'ما اتقراش';

    /**
     * Reads the reader cache of an order (storage/reader_cache/<wo_number>.json, a UTF-8 BOM allowed). Missing file,
     * unreadable JSON or another schema → null (the screen then shows nothing from the reader).
     *
     * @return array<string, mixed>|null
     */
    public static function loadReaderCache(string $woNumber, ?string $cacheDir = null): ?array
    {
        $wo = preg_replace('/[^0-9A-Za-z_-]/', '', $woNumber) ?? '';
        if ($wo === '') {
            return null;
        }
        $path = rtrim($cacheDir ?? dirname(__DIR__) . '/storage/reader_cache', '/\\') . '/' . $wo . '.json';
        if (!is_file($path)) {
            return null;
        }
        $raw = (string)file_get_contents($path);
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $data = json_decode($raw, true);
        return is_array($data) && ($data['schema'] ?? '') === self::SCHEMA ? $data : null;
    }

    /**
     * @param array<string, mixed>             $order       the work order (its wo_number guards against a cache of another order)
     * @param array<int, array<string, mixed>> $boqLines    the order's BOQ lines (wo_boq_items rows)
     * @param array<int, array<string, mixed>> $trenchRows  the order's trench rows (calc_excluded rows are left out here)
     * @param array<string, mixed>|null        $readerCache the decoded reader cache, or null when there is none
     * @return array<int, array{key:string, label:string, drawing:float|null, drawing_evidence:string, boq:float|null, boq_code:string, status:string, note:string}>
     */
    public function compare(array $order, array $boqLines, array $trenchRows, ?array $readerCache): array
    {
        $boqByCode = [];
        foreach ($boqLines as $b) {
            $code = trim((string)($b['item_code'] ?? ''));
            if ($code !== '') {
                $boqByCode[$code] = round(($boqByCode[$code] ?? 0.0) + (float)($b['quantity'] ?? 0), 3);
            }
        }

        [$summary, $cacheNote] = self::summaryOf($order, $readerCache);
        $nodes = is_array($summary['nodes'] ?? null) ? $summary['nodes'] : [];
        $num = self::num(...);
        $count = self::count(...);

        $rows = [];

        // 1-2. MV 500 joints (SP) and terminations: the kits table of the drawing
        $joints = $summary === null ? null : $count($nodes['joints_500'] ?? null);
        $rows[] = $this->countRow('joints_500', 'وصلات 500 (SP)', $joints,
            $joints === null ? '' : 'أطقم وصلات 500 في جدول المخطط = ' . self::fmt($joints), '305020102', $boqByCode, $cacheNote);
        $terms = $summary === null ? null : $count($nodes['terminations_500'] ?? null);
        $rows[] = $this->countRow('terminations_500', 'نهايات 500', $terms,
            $terms === null ? '' : 'أطقم نهايات 500 في جدول المخطط = ' . self::fmt($terms), '305020402', $boqByCode, $cacheNote);

        // 3. LV 300 terminations: the new cabinets are the far ends of the 300 feeders (one feeder each) → × 2 (R2)
        $cab = $summary === null ? null : $count($nodes['cabinets_count'] ?? null);
        $lv300Drawing = null;
        $lv300Evidence = '';
        if ($cab !== null) {
            $lv300Drawing = (float)TrenchCalcEngine::lvTerminationsExpected(0, 0, 0, (int)round($cab))['305010302'];
            $vec = $num($nodes['cabinets_vector_count'] ?? null);
            $lv300Evidence = 'كبائن متجهة ' . self::fmt($vec ?? $cab) . ($vec !== null && abs($vec - $cab) > 0.0001 ? ' (الإجمالي ' . self::fmt($cab) . ')' : '')
                . ' = مغذيات 300 محطة↔كبينة × طرفين = ' . self::fmt($lv300Drawing);
            $open = $num($summary['lv_ends_by_size']['4x300']['unconnected_customer_ends'] ?? null);
            if ($open !== null && $open > 0) {
                $lv300Evidence .= ' · ' . self::fmt($open) . ' طرف 300 مش واضح على الرسم (محتاج مراجعة)';
            }
        }
        $rows[] = $this->countRow('lv_terminations_300', 'نهايات 300 (مغذيات × طرفين)', $lv300Drawing, $lv300Evidence, '305010302', $boqByCode, $cacheNote);

        // 4. LV 70 / 185 terminations: the connected ends the reader counted per size (RN-038 — the subscriber end is not
        //    one); absent sizes → not read
        $lvEnds = is_array($summary['lv_ends_by_size'] ?? null) ? $summary['lv_ends_by_size'] : [];
        $t70 = is_array($lvEnds['4x70'] ?? null) ? $num($lvEnds['4x70']['terminations_rn038'] ?? null) : null;
        $t185 = is_array($lvEnds['4x185'] ?? null) ? $num($lvEnds['4x185']['terminations_rn038'] ?? null) : null;
        $lvSmall = null;
        $lvSmallEvidence = '';
        if ($summary !== null && ($t70 ?? 0) + ($t185 ?? 0) > 0) {
            $lvSmall = (float)TrenchCalcEngine::lvTerminationsExpected((int)round($t70 ?? 0), (int)round($t185 ?? 0), 0, 0)['305010301'];
            $parts = [];
            foreach (['4x70' => $t70, '4x185' => $t185] as $size => $t) {
                $runs = $num($lvEnds[$size]['runs'] ?? null);
                $parts[] = $t === null ? $size . ': ' . self::NOT_READ_NOTE
                    : $size . ': ' . self::fmt($t) . ' طرف موصّل' . ($runs !== null ? ' من ' . self::fmt($runs) . ' كابل' : '');
            }
            $lvSmallEvidence = implode(' · ', $parts) . ' (طرف المشترك على أمر العدادات، RN-038) = ' . self::fmt($lvSmall);
        }
        $rows[] = $this->countRow('lv_terminations_70_185', 'نهايات 70/185 (طرف واحد)', $lvSmall, $lvSmallEvidence, '305010301', $boqByCode, $cacheNote);

        // 5. excavation length: the reader's total vs the trench rows that count (calc_excluded = 0)
        $len = $summary === null ? null : $count($summary['total_length_m'] ?? null);
        $counted = TrenchCalcEngine::calcRows($trenchRows);
        $trenchSum = null;
        if ($counted !== []) {
            $trenchSum = 0.0;
            foreach ($counted as $r) {
                $trenchSum += (float)($r['length_m'] ?? 0);
            }
            $trenchSum = round($trenchSum, 3);
        }
        $trenchCode = 'صفوف الحفر الداخلة في الحساب (' . count($counted) . ' صف)';
        $rows[] = $this->excavationRow('excavation_length', 'طول الحفر (مجموع المقاطع)', $len,
            $len === null ? '' : 'إجمالي أطوال مقاطع المخطط = ' . self::fmt($len) . ' م', $trenchSum, $trenchCode, $cacheNote);

        // 6-9. the drawing's own summary table («تمديد» / «حفرية») — only for results read since the table is parsed
        if ($summary !== null && array_key_exists('length_table', $summary)) {
            array_push($rows, ...$this->tableRows($summary['length_table'], $boqByCode, $trenchSum, $trenchCode));
        }

        return $rows;
    }

    /**
     * The reader's network summary of THIS order, or null with the «not read» note (no cache, or a cache of another order).
     *
     * @param array<string, mixed>      $order
     * @param array<string, mixed>|null $readerCache
     * @return array{0: array<string, mixed>|null, 1: string}
     */
    private static function summaryOf(array $order, ?array $readerCache): array
    {
        if (is_array($readerCache) && is_array($readerCache['network_summary'] ?? null)) {
            $cacheWo = trim((string)($readerCache['identity']['work_order'] ?? ''));
            $orderWo = trim((string)($order['wo_number'] ?? ''));
            if ($cacheWo !== '' && $orderWo !== '' && $cacheWo !== $orderWo) {
                return [null, self::NOT_READ_NOTE . ' (ملف القارئ لأمر تاني: ' . $cacheWo . ')'];
            }
            return [$readerCache['network_summary'], self::NOT_READ_NOTE];
        }
        return [null, self::NOT_READ_NOTE];
    }

    private static function num(mixed $v): ?float
    {
        return is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)) ? (float)$v : null;
    }

    /** A reader count of 0 means «found none», which can also be a missed symbol: not read, never 0. */
    private static function count(mixed $v): ?float
    {
        $n = self::num($v);
        return $n !== null && $n > 0 ? $n : null;
    }

    /** V-43 (RN-038 §التطبيق 2, registered by migration 042 — RuleRegistry is the one definition). */
    public const RULE_NETWORK_ENDS = 'V-43';
    /** RN-038 §التطبيق 2: the owner's wording of the excluded subscriber end. */
    public const SUBSCRIBER_END_NOTE = 'نهاية طرف المشترك مستبعدة — تُصرف على أمر تركيب العدادات';

    /**
     * V-43 (info, never blocks, writes nothing): the LV terminations on the drawing's network of ends — the connected ends
     * only (D-02 on the network, TrenchCalcEngine::lvTerminationsFromNetwork) — beside the BOQ lines 305010301 / 305010302:
     *   - the 70 / 185 subscriber ends: excluded, listed with the owner's note (RN-038 — the meters order bills them);
     *   - the 300 ends on no equipment: class B, neither counted nor dropped; the BOQ is «في المدى» between the connected
     *     ends and connected + unresolved, so a person confirms those ends on the drawing.
     * Per code: match (= connected, nothing unresolved) / range (inside connected .. connected + unresolved) / diff / no_boq /
     * not_read. Null when the order has no reader result, or the reader read no LV size.
     *
     * @param array<string, mixed>             $order
     * @param array<string, mixed>|null        $readerCache DrawingReader::latest
     * @param array<int, array<string, mixed>> $boqLines    the order's wo_boq_items rows
     * @return array{rule_id:string, severity:string, lines:list<string>, codes:array<string, array{min:?int, max:?int, boq:?float, status:string}>}|null
     */
    public static function networkEnds(array $order, ?array $readerCache, array $boqLines): ?array
    {
        [$summary] = self::summaryOf($order, $readerCache);
        $net = is_array($summary['lv_ends_by_size'] ?? null) ? TrenchCalcEngine::lvTerminationsFromNetwork($summary['lv_ends_by_size']) : null;
        if ($net === null) {
            return null;
        }
        $boq = [];
        foreach ($boqLines as $b) {
            $code = trim((string)($b['item_code'] ?? ''));
            if ($code === '305010301' || $code === '305010302') {
                $boq[$code] = round(($boq[$code] ?? 0.0) + (float)($b['quantity'] ?? 0), 3);
            }
        }
        $statusOf = static function (?int $min, int $unresolved, ?float $q): array {
            $max = $min === null ? null : $min + $unresolved;
            $status = match (true) {
                $min === null => 'not_read',
                $q === null => 'no_boq',
                abs($q - $min) < 0.0005 && $unresolved === 0 => 'match',
                $q >= $min - 0.0005 && $q <= $max + 0.0005 => 'range',
                default => 'diff',
            };
            return ['min' => $min, 'max' => $max, 'boq' => $q, 'status' => $status];
        };
        $codes = [
            '305010301' => $statusOf($net['305010301'], 0, $boq['305010301'] ?? null),
            '305010302' => $statusOf($net['305010302'], $net['unresolved_300'], $boq['305010302'] ?? null),
        ];
        $verdict = static fn(array $c): string => match ($c['status']) {
            'match' => 'مطابق',
            'range' => 'في المدى — راجع الأطراف اللي من غير معدة على الرسم',
            'diff' => 'مختلف عن الأطراف الموصّلة',
            'no_boq' => 'مفيش بند في المقايسة',
            default => self::NOT_READ_NOTE,
        };
        $boqText = static fn(array $c): string => $c['boq'] === null ? '—' : self::fmt($c['boq']);
        $lines = [];
        $service = array_intersect_key($net['sizes'], array_flip(TrenchCalcEngine::NETWORK_SERVICE_SIZES));
        if ($net['subscriber_ends'] > 0) {
            $parts = [];
            foreach ($service as $size => $s) {
                if ($s['open'] > 0) {
                    $parts[] = $size . ' = ' . $s['open'];
                }
            }
            $lines[] = self::SUBSCRIBER_END_NOTE . ': ' . implode(' · ', $parts) . ' (' . $net['subscriber_ends'] . ' طرف، RN-038)';
        }
        if ($service !== []) {
            $parts = [];
            foreach ($service as $size => $s) {
                $parts[] = $size . ' ' . $s['connected'] . ($s['runs'] !== null ? ' من ' . $s['runs'] . ' كابل' : '');
            }
            $c = $codes['305010301'];
            $lines[] = '305010301: الأطراف الموصّلة على الشبكة = ' . $c['min'] . ' (' . implode(' · ', $parts) . ') · المقايسة = ' . $boqText($c) . ' — ' . $verdict($c);
        }
        $feeder = $net['sizes'][TrenchCalcEngine::NETWORK_FEEDER_SIZE] ?? null;
        if ($feeder !== null) {
            $c = $codes['305010302'];
            $kinds = array_filter(['محطة' => $feeder['substation'], 'كبينة' => $feeder['cabinet']], static fn(?int $v): bool => $v !== null);
            $line = '305010302: الأطراف الموصّلة = ' . $feeder['connected']
                . ($kinds === [] ? '' : ' (' . implode(' · ', array_map(static fn(string $k, int $v): string => $k . ' ' . $v, array_keys($kinds), $kinds)) . ')')
                . ($feeder['runs'] !== null ? ' من ' . $feeder['runs'] . ' مغذي 300' : '');
            if ($net['unresolved_300'] > 0) {
                $line .= '، و' . $net['unresolved_300'] . ' طرف من غير معدة على الرسم (B، محتاج تأكيد: ما اتحسبش وما اتشالش) ⇒ المتوقع '
                    . $c['min'] . '–' . $c['max'];
            }
            $lines[] = $line . ' · المقايسة = ' . $boqText($c) . ' — ' . $verdict($c);
        }
        return ['rule_id' => self::RULE_NETWORK_ENDS, 'severity' => 'info', 'lines' => $lines, 'codes' => $codes];
    }

    /**
     * AG-5: the drawing state for the review tab's «أعداد من المخطط» — the SAME reader result the excavation tab shows
     * (DrawingReader::latest), so the review tab never says «not imported» while the drawing was read. Display only:
     * nothing is written to wo_drawing_counts or the BOQ (compare mode, owner 2026-12-08).
     * Keys follow wo_drawing_counts; a count the reader did not read is null (never 0):
     *   mv_500_joints  = joints_500, mv_500_terms = terminations_500,
     *   pillars_count  = cabinets_count, lv_300_feeders = cabinets_count (one 300 feeder per new cabinet — rule R2, as in compare()),
     *   lv_70_feeders / lv_185_feeders = the cable runs the reader counted per size (lv_ends_by_size 4x70 / 4x185 «runs» —
     *   the same reading compare() takes the 70 / 185 terminations from; ق-س, docs/owner_questions_from_refs_2026-12-09.md:
     *   172 = 11 / 20, AC-03). mv_tests_count (the tested MV paths, K-07) is not read: null.
     *
     * @param array<string, mixed>      $order
     * @param array<string, mixed>|null $readerCache
     * @return array{points:int, read_at:string, document:string, counts:array<string, float|null>}|null null = no read of this order
     */
    public static function readerCounts(array $order, ?array $readerCache): ?array
    {
        [$summary] = self::summaryOf($order, $readerCache);
        if ($summary === null) {
            return null;
        }
        $nodes = is_array($summary['nodes'] ?? null) ? $summary['nodes'] : [];
        $cab = self::count($nodes['cabinets_count'] ?? null);
        $lvEnds = is_array($summary['lv_ends_by_size'] ?? null) ? $summary['lv_ends_by_size'] : [];
        $runs = static fn(string $size): ?float => is_array($lvEnds[$size] ?? null) ? self::count($lvEnds[$size]['runs'] ?? null) : null;
        return [
            'points'   => (int)($summary['total_segments'] ?? 0),
            'read_at'  => (string)($readerCache['mipro']['read_at'] ?? ''),
            'document' => (string)($readerCache['mipro']['original_name'] ?? ''),
            'counts'   => [
                'lv_70_feeders'  => $runs('4x70'),
                'lv_185_feeders' => $runs('4x185'),
                'lv_300_feeders' => $cab,
                'pillars_count'  => $cab,
                'mv_500_joints'  => self::count($nodes['joints_500'] ?? null),
                'mv_500_terms'   => self::count($nodes['terminations_500'] ?? null),
                'mv_tests_count' => null,
            ],
        ];
    }

    /**
     * HORUS port P1: the current reader's counts next to the HORUS reader's (DrawingReader::latestHorus) — show only,
     * nothing is written or compared with the BOQ. A count a reader does not read is null («ما اتقراش» / «ما بيقراش»),
     * never 0. HORUS readings are proposals (authority 'proposal_only'); an end with no equipment symbol stays unknown.
     *
     * @param array<string, mixed>      $order
     * @param array<string, mixed>|null $readerCache the current reader's result (DrawingReader::latest)
     * @param array<string, mixed>|null $horus       DrawingReader::latestHorus
     * @return array<int, array{key:string, label:string, current:float|null, current_note:string, horus:float|null, horus_note:string}>
     */
    public static function readersSideBySide(array $order, ?array $readerCache, ?array $horus): array
    {
        [$summary] = self::summaryOf($order, $readerCache);
        $nodes = is_array($summary['nodes'] ?? null) ? $summary['nodes'] : [];
        $runs = is_array($summary['runs'] ?? null) ? $summary['runs'] : null;
        $h = is_array($horus['data'] ?? null) && ($horus['status'] ?? '') === 'done' ? $horus['data'] : null;
        $obs = $h === null ? [] : (array)($h['extraction']['observations'] ?? []);
        $of = static fn(string $kind): array => array_values(array_filter($obs, static fn($r): bool => is_array($r) && ($r['kind'] ?? '') === $kind));
        $hNote = match ((string)($horus['status'] ?? '')) {
            'done'    => '',
            'running' => 'لسه بيقرا (من ' . (string)($horus['started_at'] ?? '') . ')',
            'stale'   => 'القراءة ما خلصتش، اقرا المخطط تاني',
            'failed'  => 'ما اتقراش: ' . (string)($horus['error'] ?? ''),
            default   => 'مفيش قراءة من القارئ الجديد لآخر نتيجة، اقرا المخطط تاني',
        };
        $rows = [];
        // a HORUS count of 0 can be a missed label or symbol: «ما لقاش», never 0 (as count()); not for the unknown ends
        $add = static function (string $key, string $label, ?float $cur, string $curNote, ?float $hv, string $hvNote, bool $zeroIsNone = true) use (&$rows, $summary, $h, $hNote): void {
            if ($zeroIsNone && $hv !== null && $hv <= 0) {
                [$hv, $hvNote] = [null, 'ما لقاش' . ($hvNote !== '' ? ' — ' . $hvNote : '')];
            }
            $rows[] = ['key' => $key, 'label' => $label,
                'current' => $summary === null ? null : $cur, 'current_note' => $summary === null ? self::NOT_READ_NOTE : $curNote,
                'horus' => $h === null ? null : $hv, 'horus_note' => $h === null ? $hNote : $hvNote];
        };

        // segments and their total length
        $segs = $of('segment');
        $withLength = array_values(array_filter($segs, static fn(array $r): bool => is_numeric($r['length'] ?? null)));
        $hLen = 0.0;
        $bySurface = [];
        foreach ($withLength as $r) {
            $hLen += (float)$r['length'];
            $s = (string)($r['surface'] ?? '');
            $bySurface[$s] = ($bySurface[$s] ?? 0.0) + (float)$r['length'];
        }
        $surfaceNote = implode(' · ', array_map(static fn(string $s, float $v): string => $s . ' ' . self::fmt(round($v, 3)), array_keys($bySurface), $bySurface));
        $add('segments', 'مقاطع (وسوم أطوال)', self::count($summary['total_segments'] ?? null), '',
            (float)count($segs), count($segs) - count($withLength) > 0 ? (count($segs) - count($withLength)) . ' وسم من غير طول ثابت (مركّب أو مش واضح)' : '');
        $add('total_length', 'إجمالي الأطوال (م)', self::count($summary['total_length_m'] ?? null), '',
            round($hLen, 3), $surfaceNote);

        // pipes (the current reader does not read pipe labels)
        $pipes = $of('pipe');
        $pipeTotal = 0.0;
        foreach ($pipes as $r) {
            $pipeTotal += (float)($r['proposal']['pipe_total'] ?? 0);
        }
        // P2: «HDD» from the owner's key marks the nearest run boring (a proposal), or stays unplaced for review
        $boring = count(array_filter($obs, static fn($r): bool => is_array($r) && ($r['proposal']['construction'] ?? null) === 'boring'));
        $add('pipes', 'مواسير (وسوم)', null, 'ما بيقراش المواسير',
            (float)count($pipes), implode(' · ', array_filter([
                $pipes === [] ? '' : 'إجمالي ' . self::fmt(round($pipeTotal, 3)) . ' م (الطول × العدد)',
                $boring > 0 ? $boring . ' حفر أفقي HDD (مقترح)' : '',
            ], static fn(string $v): bool => $v !== '')));

        // joints: the current reader's summary-table kits vs HORUS SP labels near a cable
        $joints = $of('joint');
        $near = array_filter($joints, static fn(array $r): bool => is_numeric($r['proposal']['proposed_quantity'] ?? null));
        $proposed = array_sum(array_map(static fn(array $r): int => (int)$r['proposal']['proposed_quantity'], $near));
        $add('joints', 'وصلات (SP)', self::count($nodes['joints_500'] ?? null), 'أطقم وصلات 500 في جدول المخطط',
            (float)count($joints), count($joints) === 0 ? '' : self::fmt((float)$proposed) . ' مقترحة جنب كابل'
                . (count($joints) - count($near) > 0 ? ' · ' . (count($joints) - count($near)) . ' محتاج تتبّع' : ''));

        // equipment: cabinets and stations from the HORUS symbol inventory (type unconfirmed without a name)
        $inv = $h === null ? [] : (array)($h['equipment_inventory'] ?? []);
        $types = [];
        foreach ($inv as $row) {
            $t = (string)($row['type'] ?? '');
            $types[$t] = ($types[$t] ?? 0) + 1;
        }
        $hCab = ($types['cabinet'] ?? 0) + ($types['service_panel'] ?? 0) + ($types['cabinet_or_service_panel'] ?? 0);
        $add('cabinets', 'كبائن', self::count($nodes['cabinets_count'] ?? null), '',
            (float)$hCab, ($types['cabinet_or_service_panel'] ?? 0) > 0 ? ($types['cabinet_or_service_panel'] ?? 0) . ' منها «كابينة / لوحة خدمة» نوعها محتاج دليل' : '');
        $add('stations', 'محطات', self::count($nodes['substations_count'] ?? null), '', (float)($types['station'] ?? 0), '');

        // cable ends with no equipment: the current reader's run ends of kind unknown vs HORUS ends touching no symbol
        $curUnknown = null;
        $curNote = '';
        if ($runs !== null) {
            $curUnknown = 0.0;
            foreach ($runs as $run) {
                $curUnknown += (($run['from_kind'] ?? '') === 'unknown' ? 1 : 0) + (($run['to_kind'] ?? '') === 'unknown' ? 1 : 0);
            }
            $curNote = 'من ' . (2 * count($runs)) . ' طرف';
        }
        $ends = $h === null ? [] : (array)($h['cable_ends'] ?? []);
        $hTotal = array_sum(array_map(static fn($p): int => (int)($p['total'] ?? 0), $ends));
        $hUnknown = array_sum(array_map(static fn($p): int => (int)($p['by_symbol']['no_symbol'] ?? 0), $ends));
        $add('unknown_ends', 'أطراف كابل من غير معدة (غير معروفة)', $curUnknown, $curNote,
            $ends === [] ? null : (float)$hUnknown, $ends === [] ? self::NOT_READ_NOTE : 'من ' . $hTotal . ' طرف', false);
        return $rows;
    }

    /** Excavation: a drawing length against the counted trench rows, within the frame tolerance. */
    private function excavationRow(string $key, string $label, ?float $len, string $evidence, ?float $trenchSum, string $trenchCode, string $notReadNote): array
    {
        $row = ['key' => $key, 'label' => $label, 'drawing' => $len, 'drawing_evidence' => $evidence,
            'boq' => $trenchSum, 'boq_code' => $trenchCode, 'status' => 'match', 'note' => ''];
        if ($len === null) {
            $row['status'] = 'not_read';
            $row['note'] = $notReadNote;
        } elseif ($trenchSum === null) {
            $row['status'] = 'no_boq';
            $row['note'] = 'مفيش صفوف حفر داخلة في الحساب';
        } else {
            $base = $trenchSum > 0 ? $trenchSum : $len;
            $pct = $base > 0 ? abs($len - $trenchSum) / $base * 100 : 0.0;
            $row['status'] = $pct <= OrderFrameChecks::EXCAVATION_TOLERANCE_PCT ? 'match' : 'diff';
            $row['note'] = 'فرق ' . self::fmt(round($len - $trenchSum, 3)) . ' م (' . number_format($pct, 1) . '%) — السماح '
                . self::fmt(OrderFrameChecks::EXCAVATION_TOLERANCE_PCT) . '%';
        }
        return $row;
    }

    /**
     * Rule R1: cable lengths come from the as-built's table. 300 → 304010102, 185 + 70 → 304010101, 3×500 → 304010202.
     *
     * @param array<string, mixed>|null $table
     * @param array<string, float>      $boqByCode
     * @return array<int, array<string, mixed>>
     */
    private function tableRows(?array $table, array $boqByCode, ?float $trenchSum, string $trenchCode): array
    {
        $noTable = 'مفيش جدول «تمديد» مقروء في المخطط';
        $rows = [];
        foreach (self::CABLE_TABLE_MAP as [$key, $label, $sizes, $code]) {
            $sum = null;
            $unclear = false;
            $parts = [];
            foreach ($sizes as $size) {
                $cell = $table['cables'][$size] ?? null;
                if (!is_array($cell) || ($cell['status'] ?? '') === 'blank') {
                    $parts[] = $size . ': فاضي';
                } elseif (($cell['status'] ?? '') !== 'ok' || !is_numeric($cell['value'] ?? null)) {
                    $unclear = true;
                    $parts[] = $size . ': أرقام مش واضحة (' . implode(' / ', array_map(static fn($v) => self::fmt((float)$v), (array)($cell['figures'] ?? []))) . ')';
                } else {
                    $sum = ($sum ?? 0.0) + (float)$cell['value'];
                    $parts[] = $size . ': ' . self::fmt((float)$cell['value']) . ' م';
                }
            }
            $evidence = $table === null ? '' : 'جدول المخطط ص' . (int)($table['page'] ?? 0) . ' — ' . implode(' · ', $parts);
            $note = $table === null ? $noTable : ($unclear ? 'أرقام الخانة مش واضحة' : 'الخانة فاضية في جدول المخطط');
            $row = $this->countRow($key, $label, $unclear ? null : $sum, $evidence, $code, $boqByCode, $note);
            $rows[] = $row;
        }

        $dug = is_numeric($table['excavation_dug_m'] ?? null) ? (float)$table['excavation_dug_m'] : null;
        $names = ['AS' => 'أسفلت', 'NG' => 'ترابي', 'T' => 'بلاط', 'CER' => 'سراميك', 'CONC' => 'صبة', 'CP' => 'سحب (مش حفر)', 'CURB' => 'فك وتركيب (مش حفر)'];
        $parts = [];
        foreach ((array)($table['excavation'] ?? []) as $cell) {
            if (is_numeric($cell['value'] ?? null)) {
                $parts[] = ($names[$cell['surface'] ?? ''] ?? (string)($cell['label'] ?? '')) . ' ' . self::fmt((float)$cell['value']);
            }
        }
        $rows[] = $this->excavationRow('excavation_table', 'الحفر (جدول المخطط)', $dug,
            $parts === [] ? '' : 'خانات «حفرية»: ' . implode(' · ', $parts), $trenchSum, $trenchCode, $table === null ? $noTable : 'خانات الحفر فاضية أو مش واضحة');
        return $rows;
    }

    /**
     * A count row: match iff the drawing count equals the BOQ quantity; not read → not_read; no BOQ line → no_boq.
     *
     * @param array<string, float> $boqByCode
     * @return array{key:string, label:string, drawing:float|null, drawing_evidence:string, boq:float|null, boq_code:string, status:string, note:string}
     */
    private function countRow(string $key, string $label, ?float $drawing, string $evidence, string $code, array $boqByCode, string $notReadNote): array
    {
        $boq = $boqByCode[$code] ?? null;
        $row = ['key' => $key, 'label' => $label, 'drawing' => $drawing, 'drawing_evidence' => $evidence, 'boq' => $boq,
            'boq_code' => $code, 'status' => 'match', 'note' => ''];
        if ($drawing === null) {
            $row['status'] = 'not_read';
            $row['note'] = $notReadNote;
        } elseif ($boq === null) {
            $row['status'] = 'no_boq';
            $row['note'] = 'مفيش بند ' . $code . ' في المقايسة';
        } elseif (abs($boq - $drawing) >= 0.0005) {
            $row['status'] = 'diff';
            $row['note'] = 'فرق ' . self::fmt(round($drawing - $boq, 3)) . ' (المخطط − المقايسة)';
        }
        return $row;
    }

    /** Status label for the screen. */
    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'match'    => 'مطابق',
            'diff'     => 'فرق',
            'no_boq'   => 'مفيش بند',
            default    => self::NOT_READ_NOTE,
        };
    }

    /** Badge class for the screen (existing badge styles). */
    public static function statusBadge(string $status): string
    {
        return match ($status) {
            'match'  => 'badge-approved',
            'diff'   => 'badge-error',
            'no_boq' => 'badge-review',
            default  => 'badge-neutral',
        };
    }

    private static function fmt(float $v): string
    {
        return Helpers::formatMeters($v, 3, ',');
    }
}
