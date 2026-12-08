<?php
declare(strict_types=1);

namespace MiPro;

/**
 * Drawing vs BOQ comparison — READ ONLY (owner 2026-12-08, docs/reviewer/team/task_reader_compare_mode.md step 2).
 *
 * Compares what the drawing reader (tools/drawing_reader/read_drawing.py, schema horus-asbuilt-review/1, cached in
 * storage/reader_cache/<wo_number>.json) read from the as-built drawing with the order's BOQ lines and counted trench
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

        $summary = null;
        $cacheNote = self::NOT_READ_NOTE;
        if (is_array($readerCache) && is_array($readerCache['network_summary'] ?? null)) {
            $cacheWo = trim((string)($readerCache['identity']['work_order'] ?? ''));
            $orderWo = trim((string)($order['wo_number'] ?? ''));
            if ($cacheWo !== '' && $orderWo !== '' && $cacheWo !== $orderWo) {
                $cacheNote = self::NOT_READ_NOTE . ' (ملف القارئ لأمر تاني: ' . $cacheWo . ')';
            } else {
                $summary = $readerCache['network_summary'];
            }
        }
        $nodes = is_array($summary['nodes'] ?? null) ? $summary['nodes'] : [];
        $num = static fn(mixed $v): ?float => is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)) ? (float)$v : null;

        $rows = [];

        // 1-2. MV 500 joints (SP) and terminations: the kits table of the drawing
        $joints = $summary === null ? null : $num($nodes['joints_500'] ?? null);
        $rows[] = $this->countRow('joints_500', 'وصلات 500 (SP)', $joints,
            $joints === null ? '' : 'أطقم وصلات 500 في جدول المخطط = ' . self::fmt($joints), '305020102', $boqByCode, $cacheNote);
        $terms = $summary === null ? null : $num($nodes['terminations_500'] ?? null);
        $rows[] = $this->countRow('terminations_500', 'نهايات 500', $terms,
            $terms === null ? '' : 'أطقم نهايات 500 في جدول المخطط = ' . self::fmt($terms), '305020402', $boqByCode, $cacheNote);

        // 3. LV 300 terminations: the new cabinets are the far ends of the 300 feeders (one feeder each) → × 2 (R2)
        $cab = $summary === null ? null : $num($nodes['cabinets_count'] ?? null);
        $lv300Drawing = null;
        $lv300Evidence = '';
        if ($cab !== null) {
            $lv300Drawing = (float)TrenchCalcEngine::lvTerminationsExpected(0, 0, 0, (int)round($cab))['305010302'];
            $vec = $num($nodes['cabinets_vector_count'] ?? null);
            $lv300Evidence = 'كبائن متجهة ' . self::fmt($vec ?? $cab) . ($vec !== null && abs($vec - $cab) > 0.0001 ? ' (الإجمالي ' . self::fmt($cab) . ')' : '')
                . ' = مغذيات 300 محطة↔كبينة × طرفين = ' . self::fmt($lv300Drawing);
        }
        $rows[] = $this->countRow('lv_terminations_300', 'نهايات 300 (مغذيات × طرفين)', $lv300Drawing, $lv300Evidence, '305010302', $boqByCode, $cacheNote);

        // 4. LV 70 / 185 terminations: the connected ends the reader counted per size (RN-038 — the subscriber end is not
        //    one); absent sizes → not read
        $lvEnds = is_array($summary['lv_ends_by_size'] ?? null) ? $summary['lv_ends_by_size'] : [];
        $t70 = is_array($lvEnds['4x70'] ?? null) ? $num($lvEnds['4x70']['terminations_rn038'] ?? null) : null;
        $t185 = is_array($lvEnds['4x185'] ?? null) ? $num($lvEnds['4x185']['terminations_rn038'] ?? null) : null;
        $lvSmall = null;
        $lvSmallEvidence = '';
        if ($summary !== null && ($t70 !== null || $t185 !== null)) {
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
        $len = $summary === null ? null : $num($summary['total_length_m'] ?? null);
        $counted = TrenchCalcEngine::calcRows($trenchRows);
        $trenchSum = null;
        if ($counted !== []) {
            $trenchSum = 0.0;
            foreach ($counted as $r) {
                $trenchSum += (float)($r['length_m'] ?? 0);
            }
            $trenchSum = round($trenchSum, 3);
        }
        $excRow = [
            'key' => 'excavation_length', 'label' => 'طول الحفر', 'drawing' => $len,
            'drawing_evidence' => $len === null ? '' : 'إجمالي أطوال مقاطع المخطط = ' . self::fmt($len) . ' م',
            'boq' => $trenchSum, 'boq_code' => 'صفوف الحفر الداخلة في الحساب (' . count($counted) . ' صف)',
            'status' => 'match', 'note' => '',
        ];
        if ($len === null) {
            $excRow['status'] = 'not_read';
            $excRow['note'] = $cacheNote;
        } elseif ($trenchSum === null) {
            $excRow['status'] = 'no_boq';
            $excRow['note'] = 'مفيش صفوف حفر داخلة في الحساب';
        } else {
            $base = $trenchSum > 0 ? $trenchSum : $len;
            $pct = $base > 0 ? abs($len - $trenchSum) / $base * 100 : 0.0;
            $within = $pct <= OrderFrameChecks::EXCAVATION_TOLERANCE_PCT;
            $excRow['status'] = $within ? 'match' : 'diff';
            $excRow['note'] = 'فرق ' . self::fmt(round($len - $trenchSum, 3)) . ' م (' . number_format($pct, 1) . '%) — السماح '
                . self::fmt(OrderFrameChecks::EXCAVATION_TOLERANCE_PCT) . '%';
        }
        $rows[] = $excRow;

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
        return rtrim(rtrim(number_format($v, 3, '.', ','), '0'), '.');
    }
}
