<?php
declare(strict_types=1);

/**
 * MI PRO — batch 34 item 3, G6 (design docs/design_G5_G6_cable_count_2026-12-11_ultra-side.md §5, coordinator §7-أ-2):
 * the scanned table against the drawing's marks, EACH SURFACE on its own; column 2 given its surface by the marks; a second
 * copy of the drawing with other numbers. Pure (no DB).
 *  H1 per surface: totals equal (56.2 = 56.2) but asphalt 50 vs 52.2 and earth 6.2 vs 4 → «راجع» (Σ vs Σ said «متطابق»);
 *     262008615 asphalt 72.5 vs marks 70 → «راجع», the review line names the surface with its two numbers
 *  H2 the table beats the marks within 0.5 m: #21772 earth 4.2 (table) vs 4.0 (the 0.2NG mark not read) → 4.2, «متطابق»
 *  H3 column 2: = Σ NG → ترابي; = Σ T («فك وتركيب» 6.4, 262008615) → بلاط; NG 4.0 vs 4.2 within 0.5 m → ترابي; no fallback (review HIGH 2); NG and T
 *     both equal → stays unknown; no NG mark and no match → stays unknown; a table that read «ترابي» itself → stays unknown
 *  H4 two copies (262008879 p9 صبه 1.3 / p10 1.6, marks «صبه 1.6»): p10 agrees → 1.6 + «اتاخد رقم النسخة اللي بتتفق مع
 *     علامات الرسم»; copies not summed (asphalt 52.2, cable 185 = 60); neither agrees → empty + «أنهي رقم الصح؟»; two
 *     panels stay panels (B31 M1); identical copies (262012833) → asphalt 27.8, not 55.6
 *  H5 the marks written in words («صبه 1.6», «سيرامل 1.2») count for the comparison only — never a trench row of their own
 * Usage: php tests/team/b34_g6.php
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\OcrService;

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$H = OcrService::SCANNED_TABLE_HEADER;
$page = static fn(int $n, string $marks, array $cells, string $ext = ''): string => "--- PAGE {$n} (OCR:winrt-ar+tesseract) ---\n185 SQMM 300 SQMM\n{$marks}\n{$H}\n"
    . implode('', array_map(static fn(string $k, string $v): string => "ABEXC|{$k}|" . ($v === '' ? '|blank' : (str_starts_with($k, 'col') ? $v . '|unassigned' : $v . '|ok')) . "\n", array_keys($cells), $cells)) . $ext;
$rows = static function (string $t, string $name = 'L.T-262000005.pdf'): array {
    $r = OcrService::trenchRowsFromOcr(['extracted_text' => $t, 'original_name' => $name], '802', 0, null, true);
    $by = [];
    foreach ($r['rows'] as $row) {
        preg_match('/\((AS|NG|T|I|CER|CONC)\)/u', (string)$row['notes'], $m);
        // review MEDIUM 4: a surface asked per segment gives one row per segment — its length here = their sum, the first row's note
        $s = $m[1] ?? '?';
        $by[$s] = isset($by[$s]) ? [round($by[$s][0] + (float)$row['length_m'], 3), $by[$s][1], $by[$s][2]] : [(float)$row['length_m'], (string)$row['notes'], (int)$row['lv_cables']];
    }
    return [$by, $r['table_base'], $r['scanned_table']];
};
$review = static fn(string $t): array => OcrService::scannedTableReview([['id' => 1, 'document_id' => 7, 'original_name' => 'sk.pdf', 'extracted_text' => $t]]);

// H1
$hid = $page(1, '25.0AS 25.0AS 6.2NG', ['asphalt' => '52.2', 'earth' => '4']);
[$hidR, $hidC] = $rows($hid);
$t615 = $page(9, '25.0AS 25.0AS 20.0AS 1.0T 1.3T 1.3T 1.3T 1.5T', ['pull' => '', 'slab' => '', 'ceramic' => '', 'col3' => '', 'col2' => '6.4', 'asphalt' => '72.5'],
    "ABEXT|300|4|65|69|ok\nABEXT|185|14.6|78.4|93|ok\n");
[$r615, $c615] = $rows($t615, 'L.T-262008615.pdf');
$rv615 = $review($t615);
$check($hidC['diff'] === 0.0 && $hidC['status'] === 'راجع' && $hidC['surfaces']['AS']['status'] === 'راجع' && $hidC['surfaces']['NG']['status'] === 'راجع'
    && $c615['status'] === 'راجع' && $c615['surfaces']['AS'] === ['marks' => 70.0, 'table' => 72.5, 'diff' => 2.5, 'status' => 'راجع']
    && $r615['AS'][0] === 72.5 && str_contains($r615['AS'][1], OcrService::TABLE_REVIEW_MARK)
    && count($rv615['review']) === 1 && str_contains($rv615['review'][0], 'أسفلت: علامات الرسم 70 م والجدول تحت الكروكي 72.5 م (فرق 2.5 م)'),
    'H1 per surface: Σ 56.2 = 56.2 but asphalt 50 / 52.2 and earth 6.2 / 4 → «راجع»; 262008615 asphalt 70 vs 72.5 → «راجع» (V-62), the line names أسفلت with both numbers (' . json_encode([$hidC['surfaces'], $rv615['review']], JSON_UNESCAPED_UNICODE) . ')');

// H2
$t21772 = $page(9, '25.5AS 2.5AS 25.7AS 4.5AS 2.0AS 3.0NG 1.0NG 2.0T 1.0T', ['pull' => '9.5', 'slab' => '', 'ceramic' => '', 'tiles' => '3', 'col2' => '4.2', 'asphalt' => '60.2'],
    "ABEXT|300|14|172|186|calc-total\nABEXT|185|9.8|42.2|52|calc-extra\n");
[$r21772, $c21772, $s21772] = $rows($t21772, 'L.T-262003121.pdf');
$check($r21772['NG'][0] === 4.2 && $c21772['status'] === 'متطابق' && $c21772['surfaces']['NG'] === ['marks' => 4.0, 'table' => 4.2, 'diff' => 0.2, 'status' => 'متطابق']
    && str_contains($r21772['NG'][1], 'عمود 2 من اليمين = ترابي من العلامات (فرق 0.2 م)') && $s21772['warnings'] === [] && $r21772['AS'][0] === 60.2 && $r21772['T'][0] === 3.0,
    'H2 #21772: the 0.2NG mark not read (marks 4.0) — column 2 = ترابي, the table\'s 4.2 is the row (0.2 m ≤ 0.5 = «متطابق»), no «حدّد السطح» warning (' . json_encode([$r21772['NG'], $s21772['warnings']], JSON_UNESCAPED_UNICODE) . ')');

// H3
$col = static function (string $marks, array $cells): array {
    $t = OcrService::scannedLengthTable("--- PAGE 1 (OCR:winrt-ar+tesseract) ---\n300 SQMM\n{$marks}\n" . OcrService::SCANNED_TABLE_HEADER . "\n"
        . implode('', array_map(static fn(string $k, string $v): string => "ABEXC|{$k}|{$v}|" . (str_starts_with($k, 'col') ? 'unassigned' : 'ok') . "\n", array_keys($cells), $cells)));
    $c = array_values(array_filter($t['excavation'], static fn(array $e): bool => ($e['col'] ?? '') === 'col2'))[0] ?? [];
    return [$c['surface'] ?? null, count($t['warnings'])];
};
$hNg = $col('20.0AS 3.0NG 1.2NG', ['col2' => '4.2', 'asphalt' => '20']);
$hT = $col('70.0AS 1.0T 1.3T 1.3T 1.3T 1.5T', ['col2' => '6.4', 'asphalt' => '72.5']);
$hBrief = $col('20.0AS 3.0NG 1.0NG', ['col2' => '4.2', 'asphalt' => '20']);
$hBoth = $col('20.0AS 4.2NG 4.2T', ['col2' => '4.2', 'asphalt' => '20']);
$hNone = $col('20.0AS', ['col2' => '4.2', 'asphalt' => '20']);
$hOwn = $col('20.0AS 4.0NG', ['col2' => '4.2', 'earth' => '4', 'asphalt' => '20']);
// review HIGH 2: no fallback to «ترابي» — 6.4 (فك وتركيب, its marks not read) with NG 2.0 → stays unknown; NG 4.0 / T 4.4 both within 0.5 → unknown
$h615 = $col('72.5AS 2.0NG', ['col2' => '6.4', 'asphalt' => '72.5']);
$hTwo = $col('20.0AS 4.0NG 4.4T', ['col2' => '4.2', 'asphalt' => '20']);
$check($hNg === ['NG', 0] && $hT === ['T', 0] && $hBrief === ['NG', 0] && $hBoth === ['UNKNOWN', 1] && $hNone === ['UNKNOWN', 1] && $hOwn === ['UNKNOWN', 1]
    && $h615 === ['UNKNOWN', 1] && $hTwo === ['UNKNOWN', 1],
    'H3 column 2: 4.2 = Σ NG → ترابي; 6.4 = Σ T (فك وتركيب) → بلاط; NG 4.0 vs 4.2 within 0.5 → ترابي; NG and T both 4.2 / no NG mark / «ترابي» read in its own column → stays «حدّد السطح»; review HIGH 2: 6.4 with NG 2.0 only (no fallback) / NG 4.0 and T 4.4 both within 0.5 → «حدّد السطح» (' . json_encode([$hNg, $hT, $hBrief, $hBoth, $hNone, $hOwn, $h615, $hTwo]) . ')');

// H4 — 262008879 as printed (p9 / p10, design §2) with the marks of the drawing («46.2AS 3.0AS 3.0AS», «1.6 صبه», «1.2 سيراميك»)
$c879 = static fn(string $slab): array => ['pull' => '', 'slab' => $slab, 'ceramic' => '1.2', 'col3' => '', 'col2' => '', 'asphalt' => '52.2'];
$m879 = "46.2AS 3.0AS 3.0AS\nصبه 1.6\nسيرامل 1.2";
$x879 = "ABEXT|185|5|55|60|ok\n";
[$r879, $c879r, $s879] = $rows($page(9, $m879, $c879('1.3'), $x879) . $page(10, $m879, $c879('1.6'), $x879), 'L.T-262008879.pdf');
[$rNo, , $sNo] = $rows($page(9, $m879, $c879('1.3'), $x879) . $page(10, $m879, $c879('1.0'), $x879), 'L.T-262008879.pdf');
// marks incomplete: the slab mark on p10 only → no automatic pick (coordinator 2026-12-11)
[$rHalf, , $sHalf] = $rows($page(9, "46.2AS 3.0AS 3.0AS\nسيرامل 1.2", $c879('1.3'), $x879) . $page(10, $m879, $c879('1.6'), $x879), 'L.T-262008879.pdf');
[$rPan, $cPan, $sPan] = $rows($page(1, '25.5AS 2.5AS', ['asphalt' => '28'], "ABEXT|300|5|28|33|ok\n") . $page(2, '10.0AS 4.0NG', ['asphalt' => '10', 'earth' => '4'], "ABEXT|300|5|14|19|ok\n"));
$c833 = ['pull' => '', 'slab' => '', 'ceramic' => '1', 'reinstall' => '1.5', 'earth' => '1.7', 'asphalt' => '27.8'];
[$r833, , $s833] = $rows($page(9, '27.8AS 1.7NG', $c833, "ABEXT|185|5|32|37|ok\n") . $page(10, '27.8AS 1.7NG', $c833, "ABEXT|185|5|32|37|ok\n"), 'L.T-262012833.pdf');
$check($s879['copies'] === [10 => 9] && $r879['CONC'][0] === 1.6 && str_contains($r879['CONC'][1], 'اتاخد رقم علامات الرسم (1.6) بدل الجدول (1.3)')
    && str_contains($r879['AS'][1], 'ص10 نسخة تانية من رسم ص9: اتحسبت مرة واحدة') && str_contains($r879['CONC'][1], 'ص10 نسخة تانية من رسم ص9')
    && $r879['AS'][0] === 52.2 && $r879['CER'][0] === 1.2 && $s879['cables']['185']['total'] === 60.0 && $c879r['status'] === 'متطابق' && $r879['CONC'][2] === 1
    && $sNo['copies'] === [10 => 9] && !isset($rNo['CONC']) && count($sNo['warnings']) === 1 && str_contains($sNo['warnings'][0], 'أنهي رقم الصح؟') && str_contains($sNo['warnings'][0], 'ص9: 1.3 م، ص10: 1 م')
    && !isset($rHalf['CONC']) && count(array_filter($sHalf['warnings'], static fn(string $w): bool => str_contains($w, 'أنهي رقم الصح؟'))) === 1
    && ($sPan['copies'] ?? null) === [] && $rPan['AS'][0] === 38.0 && $rPan['NG'][0] === 4.0 && $cPan['status'] === 'متطابق'
    && $s833['copies'] === [10 => 9] && $r833['AS'][0] === 27.8 && $r833['NG'][0] === 1.7 && $s833['cables']['185']['total'] === 37.0,
    'H4 copies: 262008879 p10 agrees with «صبه 1.6» → 1.6 + «اتاخد رقم علامات الرسم (1.6) بدل الجدول (1.3)» (asphalt 52.2, 185 = 60, one cable by R-G5), each row says «ص10 نسخة تانية من رسم ص9: اتحسبت مرة واحدة» (review LOW); 1.3 / 1.0 neither agrees → no number + «أنهي رقم الصح؟»; the slab marked on one copy only (marks incomplete) → no automatic pick, the question; two panels stay panels (28 + 10); 262012833 identical copies → 27.8, not 55.6 ('
    . json_encode([$r879['CONC'] ?? null, $sNo['warnings'], $sPan['copies'] ?? null, $r833['AS'] ?? null], JSON_UNESCAPED_UNICODE) . ')');

// H5
$words = OcrService::sketchItems("--- PAGE 9 (OCR:winrt-ar+tesseract) ---\n46.2AS 3.0AS 3.0AS\nصبه 1.6\nسيرامل 1.2\nصبه سرامل\n");
$ctx = array_column($words, 'context');
[$rW] = $rows("--- PAGE 9 (OCR:winrt-ar+tesseract) ---\n185 SQMM\n46.2AS 3.0AS 3.0AS\nصبه 1.6\n");
$check(!in_array('CONC: 1.6m', $ctx, true) && in_array('AS: 52.2m', $ctx, true) && array_keys($rW) === ['AS'],
    'H5 «صبه 1.6» / «سيرامل 1.2» are read for the comparison with the table only: no CONC item, no row of their own without a table (' . json_encode([$ctx, array_keys($rW)], JSON_UNESCAPED_UNICODE) . ')');

echo $fails === 0 ? "ALL B34 G6 CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
