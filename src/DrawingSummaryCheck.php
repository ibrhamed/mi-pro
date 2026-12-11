<?php
declare(strict_types=1);

namespace MiPro;

/**
 * HORUS port P3 (docs/horus_asbuilt_port_spec_2026-12-09.md §2.8, §4 P3): the AS-BUILT summary table read as a cross-check
 * on this screen (batch 31: the guide v2 makes the table the base of the quantities — see NOTE). Translated from HORUS app/Services/DrawingSummaryTableCheck.php (table() unchanged in logic; check()
 * over the new reader's saved result instead of HORUS's tables). Inside the sheet frame (the reader's
 * 'drawing_frame_anchor_cluster' zones, tools/drawing_reader/horus_extract.py «frames»): each cable size row
 * (500 / 300LT / 185LT / 70LT -> metres), the earth-trench row («حفرية ترابي» -> metres) and the joints row («SP 19-500»
 * -> count per size), against the same page's readings outside the frame: NG segment lengths, the «SP» joints (one per
 * location, as HORUS inserts them) and cable metres per size. MI PRO keeps no confirmed cable mix per segment, so a cable
 * size is shown with its coverage, never as a difference (HORUS: a size whose segments are not all given a mix is coverage,
 * not a difference). Two values equally near a label are unreadable (null), never guessed. Nothing here is written.
 */
final class DrawingSummaryCheck
{
    /**
     * Batch 31 (D, coordinator's design note docs/design_A2_C_D_exit_test_2026-12-11.md): the owner's guide v2 p1 («جدول
     * الحفرية والتمديد المطبوع أسفل المخطط هو الأساس لو موجود، والرموز والأطوال للمقارنة والتحقق») and its tolerance
     * (±0.5 m between the drawing and its table; the table adopted up to 2 %, the cable 3 %; above = «راجع»). Documented
     * conflict: HORUS (DrawingSummaryTableCheck, which this class ports) reads the table as a cross-check only; the guide v2
     * is the owner's newer document — it governs. This screen (a vector drawing's summary table) still only shows the
     * comparison and writes nothing; the table as the base of the trench rows is OcrService::suggestTrenchRows (scanned
     * sketch) and the batch-27 split (vector drawing). Review L3: the NOTE says the three grades are those of the SCANNED
     * sketch's table (RulesEngine V-62); a vector drawing's table splits its surfaces only when it matches the marks within
     * 0.5 m (the batch-27 rule, unchanged).
     */
    public const NOTE = 'جدول الحفرية والتمديد تحت المخطط هو الأساس لو موجود (دليل المالك v2)، وعلامات الرسم للمقارنة. في الكروكي الممسوح: فرق لحد 0.5 م مطابق، ولحد 2% (الكابل 3%) المعتمد الجدول، وأكتر من كده «راجع» ومحتاج قرار. في المخطط الرقمي الجدول بيقسّم الأطوال لما يطابق العلامات في حدود 0.5 م.';

    /** HORUS SourceDrawingLayout::inside (tolerance 0.12 pt). */
    public static function inside(array $point, array $box, float $tolerance = .12): bool
    {
        return $box[0] - $tolerance <= $point[0] && $point[0] <= $box[2] + $tolerance
            && $box[1] - $tolerance <= $point[1] && $point[1] <= $box[3] + $tolerance;
    }

    /** HORUS SourceDrawingLayout::containsBox, zones as plain boxes. */
    public static function containsBox(array $box, array $zones): bool
    {
        foreach ($zones as $z) {
            if (self::inside([(float)$box[0], (float)$box[1]], $z) && self::inside([(float)$box[2], (float)$box[3]], $z)) {
                return true;
            }
        }
        return false;
    }

    /** @param callable(mixed): bool $fn */
    private static function any(array $list, callable $fn): bool
    {
        foreach ($list as $v) {
            if ($fn($v)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The summary table's rows from the words inside the frame: a size label (500, 300LT …), «ترابي» or «SP» with the value
     * printed beside it (same line on either axis, nearest). Rotated sheets read the same way.
     *
     * @param list<array{0: float, 1: float, 2: float, 3: float, 4: string}> $words
     * @param list<array<int, float>> $frames frame boxes [x0, y0, x1, y1]
     * @return list<array{kind: string, label: string, size: string, unit: string, table_value: ?float, tables: int}>
     */
    public static function table(array $words, array $frames): array
    {
        $words = array_map(static fn(array $w): array => [(float)$w[0], (float)$w[1], (float)$w[2], (float)$w[3], (string)$w[4]], $words);
        $inFrame = array_values(array_filter($words, static fn(array $w): bool => self::any($frames,
            static fn(array $f): bool => self::inside([($w[0] + $w[2]) / 2, ($w[1] + $w[3]) / 2], $f))));
        $text = static fn(array $w): string => mb_strtoupper((string)preg_replace('/\s+/u', '', $w[4]));
        // A word beside the label on either axis (the legend's «SQMM»), or with $after only the value printed after it in
        // reading order: below a horizontal label, left of a label turned upright. Two different values equally near: false.
        $beside = static function (array $label, string $pattern, bool $after = false) use ($inFrame, $text): array|false|null {
            $found = [];
            $vertical = $label[3] - $label[1] > $label[2] - $label[0];
            foreach ($inFrame as $w) {
                if ($w === $label || !preg_match($pattern, $text($w))) {
                    continue;
                }
                $overlapY = min($label[3], $w[3]) - max($label[1], $w[1]);
                $overlapX = min($label[2], $w[2]) - max($label[0], $w[0]);
                $gapX = max($w[0] - $label[2], $label[0] - $w[2], 0);
                $gapY = max($w[1] - $label[3], $label[1] - $w[3], 0);
                $sideways = $overlapY >= .5 * min($label[3] - $label[1], $w[3] - $w[1]) && $gapX <= 14 && (!$after || ($vertical && $w[2] <= $label[0] + 1));
                $below = $overlapX >= .5 * min($label[2] - $label[0], $w[2] - $w[0]) && $gapY <= 14 && (!$after || (!$vertical && $w[1] >= $label[3] - 1));
                if ($sideways || $below) {
                    $found[] = [$sideways ? $gapX : $gapY, $w];
                }
            }
            if ($found === []) {
                return null;
            }
            usort($found, static fn($a, $b) => $a[0] <=> $b[0]);
            $near = array_filter($found, static fn($f) => $f[0] - $found[0][0] <= 2);
            return count(array_unique(array_map(static fn($f) => $text($f[1]), $near))) > 1 ? false : $found[0][1];
        };
        // A size row's label is a size (LT for low voltage) that is not a legend entry (legend sizes sit beside «SQMM»).
        $legend = static fn(array $w): bool => is_array($beside($w, '/^SQMM$/u'));
        $number = static fn(?array $value): ?float => $value === null ? null : (float)$text($value);
        $vertical = static fn(array $w): bool => $w[3] - $w[1] > $w[2] - $w[0];
        // A label split by drawn stretch strokes («تـــرابي» read as «ت», «ـــ», «رابي») is one box: its fragments on the
        // same line, touching.
        $joined = static function (array $w) use ($inFrame, $vertical): array {
            $box = $w;
            for ($pass = 0; $pass < 4; $pass++) {
                foreach ($inFrame as $o) {
                    $line = $vertical($w) ? min($box[2], $o[2]) - max($box[0], $o[0]) >= .5 * ($o[2] - $o[0]) : min($box[3], $o[3]) - max($box[1], $o[1]) >= .5 * ($o[3] - $o[1]);
                    $gap = max($o[0] - $box[2], $box[0] - $o[2], $o[1] - $box[3], $box[1] - $o[3]);
                    if ($line && $gap <= 2 && !preg_match('/\d/u', $o[4])) {
                        $box = [min($box[0], $o[0]), min($box[1], $o[1]), max($box[2], $o[2]), max($box[3], $o[3]), $box[4]];
                    }
                }
            }
            return $box;
        };
        // Cable rows: each number of the value row belongs to the nearest size label of that row; a label holding two
        // different numbers (sub-columns the table does not name) is unreadable, never guessed.
        $sizes = array_values(array_filter($inFrame, static fn(array $w): bool => preg_match('/^(500|300|240|185|150|120|95|70|50|35)(LT)?$/u', $text($w)) === 1 && !$legend($w)));
        // A number printed against a word other than the unit «م» or a size label is part of a label («4 بوصة»), not a value.
        $glued = static fn(array $n): bool => self::any($inFrame, static fn(array $o): bool => $o !== $n && !in_array($o, $sizes, true)
            && !preg_match('/^(?:م|\.+|\d+(?:\.\d+)?)$/u', $text($o))
            && max($o[0] - $n[2], $n[0] - $o[2], $o[1] - $n[3], $n[1] - $o[3]) <= 2);
        $numbers = array_values(array_filter($inFrame, static fn(array $w): bool => preg_match('/^\d+(?:\.\d+)?$/u', $text($w)) === 1 && !in_array($w, $sizes, true) && !$glued($w)));
        $centre = static fn(array $w, bool $alongY): float => $alongY ? ($w[1] + $w[3]) / 2 : ($w[0] + $w[2]) / 2;
        $values = [];
        foreach ($numbers as $n) {
            $owner = null;
            foreach ($sizes as $i => $s) {
                $after = $vertical($s) ? $n[2] <= $s[0] + 1 && $s[0] - $n[2] <= 14 : $n[1] >= $s[3] - 1 && $n[1] - $s[3] <= 14;
                $distance = abs($centre($n, $vertical($s)) - $centre($s, $vertical($s)));
                if ($after && ($owner === null || $distance < $owner[0])) {
                    $owner = [$distance, $i];
                }
            }
            if ($owner !== null && $owner[0] <= 40) {
                $values[$owner[1]][] = $text($n);
            }
        }
        // A page holding several sheets has one table per sheet: the rows add up; one unreadable value makes the total unreadable.
        $out = [];
        $add = static function (string $key, array $row, ?float $value) use (&$out): void {
            $total = isset($out[$key]) ? ($out[$key]['table_value'] === null || $value === null ? null : $out[$key]['table_value'] + $value) : $value;
            $out[$key] = $row + ['table_value' => $total];
        };
        $tables = [];
        $count = static function (string $key) use (&$tables): void {
            $tables[$key] = ($tables[$key] ?? 0) + 1;
        };
        foreach ($sizes as $i => $w) {
            if (!isset($values[$i])) {
                continue;
            }
            preg_match('/^(\d+)/u', $text($w), $m);
            $distinct = array_values(array_unique($values[$i]));
            $add('cable:' . $m[1], ['kind' => 'cable', 'label' => $w[4], 'size' => $m[1], 'unit' => 'م'], count($distinct) === 1 ? (float)$distinct[0] : null);
            $count('cable:' . $m[1]);
        }
        foreach ($inFrame as $w) {
            $t = $text($w);
            // The earth-trench column head «ترابي» (the row head «حفرية» names the row, not a value).
            if (str_contains($t, 'رابي')) {
                if (($value = $beside($joined($w), '/^\d+(?:\.\d+)?$/u', true)) !== null) {
                    $add('trench', ['kind' => 'trench', 'label' => 'حفرية ترابي', 'size' => '', 'unit' => 'م'], $value === false ? null : $number($value));
                    $count('trench');
                }
            } elseif ($t === 'SP' && is_array($value = $beside($w, '/^\d+-\d+$/u', true))) {
                [$n, $size] = explode('-', $text($value));
                $add('joints:' . $size, ['kind' => 'joints', 'label' => 'SP ' . $size, 'size' => $size, 'unit' => 'عدد'], (float)$n);
                $count('joints:' . $size);
            }
        }
        foreach ($out as $key => $row) {
            $out[$key]['tables'] = $tables[$key] ?? 1;
        }
        return array_values($out);
    }

    /**
     * Every read page with a summary table, against the readings outside its frame.
     *
     * @param array<string, mixed>|null $horus DrawingReader::latestHorus()['data'] (status done)
     * @return list<array{page: int, compared: list<array<string, mixed>>, differences: int}>
     */
    public static function check(?array $horus): array
    {
        if (!is_array($horus)) {
            return [];
        }
        $obs = (array)($horus['extraction']['observations'] ?? []);
        $insert = array_flip(array_map('intval', (array)($horus['accessory_insert'] ?? [])));
        $out = [];
        foreach ((array)($horus['frames'] ?? []) as $frame) {
            $page = (int)($frame['page'] ?? 0);
            $zones = array_values(array_filter((array)($frame['zones'] ?? []), 'is_array'));
            $table = self::table(array_values(array_filter((array)($frame['words'] ?? []), 'is_array')), $zones);
            if ($table === []) {
                continue;
            }
            $outside = static fn(array $r): bool => (int)($r['page'] ?? 0) === $page && is_array($r['bbox'] ?? null)
                && !self::containsBox($r['bbox'], $zones);
            $segments = [];
            $joints = 0;
            foreach ($obs as $i => $r) {
                if (!is_array($r) || !$outside($r)) {
                    continue;
                }
                if (($r['kind'] ?? '') === 'segment' && is_numeric($r['length'] ?? null)) {
                    $segments[] = $r;
                } elseif (($r['kind'] ?? '') === 'joint' && isset($insert[$i])) {
                    $joints++;   // one per location, as HORUS inserts the accessory rows (asbuilt_extract.run)
                }
            }
            $trench = 0.0;
            foreach ($segments as $r) {
                if (($r['surface'] ?? '') === 'NG') {
                    $trench += (float)$r['length'];
                }
            }
            $compared = [];
            $differences = 0;
            foreach ($table as $entry) {
                $tv = $entry['table_value'];
                if ($entry['kind'] === 'cable') {
                    $drawing = null;
                    $coverage = '0 من ' . count($segments) . ' مقطع عليها مزيج كابلات متأكد — مفيش مقارنة لحد ما المراجع يأكد عدد الكابلات';
                } else {
                    $drawing = round($entry['kind'] === 'trench' ? $trench : (float)$joints, 2);
                    $coverage = null;
                }
                if ($tv === null) {
                    $coverage = 'غير مقروء: أكتر من قيمة تحت المقاس في الجدول';
                }
                $difference = ($tv !== null && $drawing !== null) ? round($drawing - $tv, 2) : null;
                if ($difference !== null && abs($difference) > 0.005) {
                    $differences++;
                }
                $compared[] = $entry + ['drawing_value' => $drawing, 'difference' => $difference, 'coverage' => $coverage];
            }
            $out[] = ['page' => $page, 'compared' => $compared, 'differences' => $differences];
        }
        return $out;
    }
}
