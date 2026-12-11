<?php
declare(strict_types=1);

/**
 * MI PRO — batch 34 item 4, the golden test of G5 / G6 (design docs/design_G5_G6_cable_count_2026-12-11_ultra-side.md §6.4,
 * coordinator §7-أ) on the 12 approved packages of the design's evidence line. Pure (no DB).
 *
 * Sources (read-only, never copied into the repo):
 *  - the package PDFs: «…/pdf المعاملات المعتمدة/التصميم الفني/معتمد حديث/<type>    <wo>.pdf» and 252017451 under
 *    «…/عصف/معتمد/252017451/252017451    444.pdf» (MIPRO_GOLDEN_PDF_DIR overrides the folder);
 *  - the approved keys: «G:/My Drive/HORUS ACOS  MAQAWELONA/tests/golden/<wo>.json» (MIPRO_GOLDEN_KEY_DIR overrides).
 * A missing file is a SKIP line that names it — never a figure in its place.
 *
 * The table cells below are the cells PRINTED under each sketch, page by page, as read off the package pages for the design
 * (§2, rendered at 200 dpi and checked cell by cell again for this batch); the live scanned reader is not exact on these
 * scans (two readers disagree on many cells: they stay empty), so the test feeds the printed cells in the reader's block
 * format, exactly as asbuilt_table.py writes a page it reads right. The marks of each page are the approved key's segment
 * lengths (every cell = Σ its marks = the key on 10 of the 12 drawings, §5-أ), written as the drawing writes them
 * («46.2AS», «1.6 صبه»); on 262008615 the marks are 70 m of asphalt (the key) against the table's 72.5.
 *
 *  K1 the files: 12 PDFs with the sketch page(s), 12 keys
 *  K2 R-G5 on the 9 orders whose segments carry one LV cable each (the key): every row 1 LV + the rule's note, width 0.40
 *  K3 #21772, 262008615 (LV, segments of 2 and 3 cables in the key) and 252017451 (MV) → a question per row, no number;
 *     review MEDIUM 4: one question per DRAWN segment (+ the pull's own question) — on the key's six segments as marks
 *     (51.2 / 4.5 / 4.5 asphalt, 4.2 earth, 2 / 1 tiles) that is 6
 *  K3b (review LOW 1) #21772 on the drawing's REAL marks (page 9: 25.5 / 2.5 / 25.7 / 4.5 / 2.0 AS, 3.0 / 0.2 / 1.0 NG,
 *     2.0 / 1.0 T): 10 questions; with the small «0.2NG» not read (3.0 / 1.0 NG = 4.0 ≠ the table's 4.2, so earth stays
 *     one row) 8 — each + the pull's question
 *  K4 262008879 slab: p9 1.3 / p10 1.6 — the copy that agrees with the marks (p10, 1.6 = the key) is taken with its note
 *     (coordinator 7-أ-2; the design's §6.4 «راجع» was before that decision), never p9's 1.3
 *  K4b the same drawing with no slab mark («1.6 صبه» left out) → no automatic pick: no slab number, the one question
 *     (coordinator 2026-12-11: no marks / marks incomplete = no auto pick)
 *  K4c the same drawing read by both OCR engines (the marks, «صبه 1.6» included, twice — review MEDIUM 3): the word mark
 *     counts once (1.6, not 3.2), so the slab is still 1.6 with its note and no false «راجع»
 *  K5 #21772 after the answers: the READER's 6 segment rows answered as the package (counts 3 / 3 / 3 / 2 / 2 / 1, and on the
 *     asphalt rows the street class / width the employee gives for D-18 — the key's) → 306010001 = 24.08, 306010004 =
 *     189.72, 306020003 = 1.2, 301010308 = 135, no 306010003 (use_paver as the reader wrote it); the key's segments → the same
 * Usage: php tests/team/b34_golden.php
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\OcrService;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;

$fails = 0;
$skips = [];
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$pdfDir = rtrim((string)(getenv('MIPRO_GOLDEN_PDF_DIR') ?: 'C:/Users/ibrha/OneDrive/Alsahly/مساحة العمل HORUS/pdf المعاملات المعتمدة'), '/\\');
$keyDir = rtrim((string)(getenv('MIPRO_GOLDEN_KEY_DIR') ?: 'G:/My Drive/HORUS ACOS  MAQAWELONA/tests/golden'), '/\\');

// wo => [type, pdf (under $pdfDir), pages => [page => [cells (reader column => printed value, '' = blank), extension lines]], expected]
// extension line = size|extra|trench|total as printed; the MV table prints the total only
$G = [
    '262003121' => ['802', 'التصميم الفني/معتمد حديث/802    262003121.pdf', [9 => [['pull' => '9.5', 'slab' => '', 'ceramic' => '', 'tiles' => '3', 'col2' => '4.2', 'asphalt' => '60.2'], ['300|14|172|186', '185|9.8|42.2|52']]], 'question'],
    '262008879' => ['802', 'التصميم الفني/معتمد حديث/802    262008879.pdf', [
        9 => [['pull' => '', 'slab' => '1.3', 'ceramic' => '1.2', 'col3' => '', 'col2' => '', 'asphalt' => '52.2'], ['185|5|55|60']],
        10 => [['pull' => '', 'slab' => '1.6', 'ceramic' => '1.2', 'col3' => '', 'col2' => '', 'asphalt' => '52.2'], ['185|5|55|60']]], 'rule'],
    '262008615' => ['802', 'التصميم الفني/معتمد حديث/802    262008615.pdf', [9 => [['pull' => '', 'slab' => '', 'ceramic' => '', 'col3' => '', 'col2' => '6.4', 'asphalt' => '72.5'], ['300|4|65|69', '185|14.6|78.4|93']]], 'question'],
    '252062016' => ['402', 'التصميم الفني/معتمد حديث/402    252062016.pdf', [9 => [['pull' => '', 'slab' => '', 'reinstall' => '2', 'tiles' => '', 'earth' => '2.5', 'asphalt' => '101.5'], ['300|4|106|110']]], 'rule'],
    '252109093' => ['402', 'التصميم الفني/معتمد حديث/402    252109093.pdf', [8 => [['pull' => '', 'slab' => '', 'ceramic' => '', 'tiles' => '', 'earth' => '11', 'asphalt' => ''], ['70|5|11|16']]], 'rule'],
    '252109136' => ['402', 'التصميم الفني/معتمد حديث/402    252109136.pdf', [9 => [['pull' => '2.5', 'slab' => '', 'ceramic' => '0.8', 'tiles' => '', 'earth' => '1.4', 'asphalt' => '29.3'], ['185|5|34|39']]], 'rule'],
    '252109352' => ['806', 'التصميم الفني/معتمد حديث/806    252109352.pdf', [8 => [['pull' => '', 'slab' => '', 'ceramic' => '1', 'tiles' => '', 'earth' => '34', 'asphalt' => ''], ['70|5|35|40']]], 'rule'],
    '252112714' => ['402', 'التصميم الفني/معتمد حديث/402    252112714.pdf', [8 => [['pull' => '', 'slab' => '', 'ceramic' => '', 'tiles' => '1', 'earth' => '2', 'asphalt' => ''], ['70|4|3|7']]], 'rule'],
    '262004489' => ['802', 'التصميم الفني/معتمد حديث/802    262004489.pdf', [8 => [['pull' => '', 'slab' => '', 'ceramic' => '', 'tiles' => '', 'earth' => '7', 'asphalt' => ''], ['70|5|7|12']]], 'rule'],
    '262005827' => ['802', 'التصميم الفني/معتمد حديث/802    262005827.pdf', [9 => [['pull' => '', 'slab' => '', 'ceramic' => '2', 'reinstall' => '2.5', 'earth' => '1.7', 'asphalt' => '35.8'], ['185|5|42|47']]], 'rule'],
    '262012833' => ['802', 'التصميم الفني/معتمد حديث/802    262012833.pdf', [
        9 => [['pull' => '', 'slab' => '', 'ceramic' => '1', 'reinstall' => '1.5', 'earth' => '1.7', 'asphalt' => '27.8'], ['185|5|32|37']],
        10 => [['pull' => '', 'slab' => '', 'ceramic' => '1', 'reinstall' => '1.5', 'earth' => '1.7', 'asphalt' => '27.8'], ['185|5|32|37']]], 'rule'],
    '252017451' => ['444', 'عصف/معتمد/252017451/252017451    444.pdf', [10 => [['earth' => '629.5', 'asphalt' => '6236.5'], ['500|?|?|7877']]], 'question_mv'],
];

// K1 the files (the page count by PyMuPDF, the Python of the drawing reader)
$py = \MiPro\DrawingReader::pythonPath();
$keys = [];
$present = [];
foreach ($G as $wo => [$type, $pdf, $pages]) {
    $wo = (string)$wo;
    $pdfPath = $pdfDir . '/' . $pdf;
    $keyPath = $keyDir . '/' . $wo . '.json';
    if (!is_file($pdfPath)) {
        $skips[] = "الملف مش موجود: {$pdfPath}";
        continue;
    }
    if (!is_file($keyPath)) {
        $skips[] = "مفتاح الحزمة مش موجود: {$keyPath}";
        continue;
    }
    $key = json_decode((string)file_get_contents($keyPath), true);
    $pdfHead = (string)file_get_contents($pdfPath, false, null, 0, 5);
    $pagesInFile = $py === null ? 0 : (int)trim((string)shell_exec(escapeshellarg($py) . ' -I -c ' . escapeshellarg('import sys, fitz; print(fitz.open(sys.argv[1]).page_count)') . ' ' . escapeshellarg($pdfPath) . ' 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null')));
    if (!is_array($key) || $pdfHead !== '%PDF-' || $pagesInFile < max(array_keys($pages))) {
        $skips[] = "الملف مش مقروء أو ناقص صفحة الكروكي: {$pdfPath}";
        continue;
    }
    $keys[$wo] = $key;
    $present[] = $wo;
}
foreach ($skips as $s) {
    echo "SKIP: {$s}\n";
}
$check(count($present) === count($G), 'K1 the 12 package PDFs (with their sketch pages) and the 12 approved keys are there (' . count($present) . ' of ' . count($G) . ')');

// the reading of a package's sketch page(s) as MI PRO stores it: the marks, then the printed table block
$marksOf = static function (array $key): string {
    $m = [];
    foreach ((array)($key['order']['segments'] ?? []) as $s) {
        $len = number_format((float)$s['length'], 1, '.', '');
        $layer = (string)$s['layer'];
        $tile = (string)($s['tile_type'] ?? '');
        $m[] = match (true) {
            str_starts_with($layer, 'إسفلتي') => $len . 'AS',
            $layer === 'ترابي' => $len . 'NG',
            $layer === 'صبات' => $len . ' صبه',
            $layer === 'بلاط' && str_contains($tile, 'سيراميك') => $len . ' سيراميك',
            default => $len . 'T',
        };
    }
    return implode("\n", $m);
};
$reading = static function (string $wo, array $pages, string $marks): string {
    $t = '';
    foreach ($pages as $p => [$cells, $ext]) {
        $t .= "--- PAGE {$p} (OCR:winrt-ar+tesseract) ---\n" . ($wo === '252017451' ? "500 SQMM H.T\n" : "300 SQMM 185 SQMM 70 SQMM\n") . $marks . "\n" . OcrService::SCANNED_TABLE_HEADER . "\n";
        foreach ($cells as $col => $v) {
            $t .= "ABEXC|{$col}|{$v}|" . ($v === '' ? 'blank' : (str_starts_with($col, 'col') ? 'unassigned' : 'ok')) . "\n";
        }
        foreach ($ext as $e) {
            $t .= 'ABEXT|' . $e . '|' . (str_contains($e, '?') ? 'unsure' : 'ok') . "\n";
        }
    }
    return $t;
};
$out = [];
foreach ($present as $wo) {
    [$type, , $pages, $expect] = $G[$wo];
    $marks = $marksOf($keys[$wo]);
    $prefix = $wo === '252017451' ? 'H.T-' : 'L.T-';
    $r = OcrService::trenchRowsFromOcr(['extracted_text' => $reading($wo, $pages, $marks), 'original_name' => $prefix . $wo . '.pdf'], $type, 0, null, true);
    $out[$wo] = ['expect' => $expect, 'rows' => $r['rows'], 'table' => $r['scanned_table'], 'rule' => OcrService::cableCountRule($r['scanned_table'])];
}

// K2
$k2 = [];
foreach ($out as $wo => $o) {
    $wo = (string)$wo;
    if ($o['expect'] !== 'rule') {
        continue;
    }
    $ok = $o['rule']['holds'] && $o['rows'] !== [];
    foreach ($o['rows'] as $row) {
        $ok = $ok && (int)$row['lv_cables'] === 1 && (int)$row['mv_cables'] === 0 && str_contains((string)$row['notes'], OcrService::CABLE_RULE_NOTE)
            && TrenchCalcEngine::lvWidth((int)$row['lv_cables']) === 0.40;
    }
    // the approved key: every segment of these orders carries one LV cable
    $ok = $ok && array_filter((array)$keys[$wo]['order']['segments'], static fn(array $s): bool => (int)($s['lv_cables'] ?? 0) !== 1) === [];
    $k2[$wo] = $ok ? 'S ' . $o['rule']['s'] . ' = L ' . $o['rule']['l'] . ' → ' . count($o['rows']) . ' صف × 1' : 'FAIL ' . json_encode([$o['rule'], array_map(static fn(array $r): array => [$r['length_m'], $r['lv_cables']], $o['rows'])], JSON_UNESCAPED_UNICODE);
}
$check(count($k2) === 9 && array_filter($k2, static fn(string $v): bool => str_starts_with($v, 'FAIL')) === [],
    'K2 R-G5 on the 9 one-cable orders: every row 1 LV + «من جدول التمديد…», width 0.40 (' . json_encode($k2, JSON_UNESCAPED_UNICODE) . ')');

// K3
$k3 = [];
foreach ($out as $wo => $o) {
    if (!str_starts_with($o['expect'], 'question')) {
        continue;
    }
    $q = $o['expect'] === 'question_mv' ? OcrService::CABLE_QUESTION_MV : OcrService::CABLE_QUESTION;
    $ok = !$o['rule']['holds'] && $o['rows'] !== [];
    $pulls = 0;
    foreach ($o['rows'] as $row) {
        $pull = TrenchCalcEngine::isPullRow($row); // the pull's own question (tests/team/b34_pull.php)
        $pulls += $pull ? 1 : 0;
        $ok = $ok && (int)$row['lv_cables'] + (int)$row['mv_cables'] === 0 && str_contains((string)$row['notes'], OcrService::CABLE_QUESTION_MARK . ($pull ? OcrService::CABLE_QUESTION_PULL : $q))
            && TrenchCalcEngine::cableCountSource($row) === 'question';
    }
    $k3[$wo] = ($ok ? '' : 'FAIL ') . (count($o['rows']) - $pulls) . ' سؤال' . ($pulls > 0 ? ' + ' . $pulls . ' سحب' : '') . ' — ' . $o['rule']['why'];
}
$check(count($k3) === 3 && array_filter($k3, static fn(string $v): bool => str_starts_with($v, 'FAIL')) === [] && str_starts_with($k3['262003121'] ?? '', '6 سؤال + 1 سحب'),
    'K3 #21772 (214.2 ≠ 76.9) → one question per drawn segment (6 on the key\'s segments as marks) + the pull\'s question (9.5 m); 262008615 (143.4 ≠ 78.9), 252017451 (MV, no «داخل الحفر») → a question per row, no number (' . json_encode($k3, JSON_UNESCAPED_UNICODE) . ')');

// K3b (review LOW 1) the same page with the drawing's real marks
$k3b = [];
if (isset($G['262003121'][2], $keys['262003121'])) {
    foreach (['with 0.2NG' => '25.5AS 2.5AS 25.7AS 4.5AS 2.0AS 3.0NG 0.2NG 1.0NG 2.0T 1.0T', 'no 0.2NG' => '25.5AS 2.5AS 25.7AS 4.5AS 2.0AS 3.0NG 1.0NG 2.0T 1.0T'] as $case => $real) {
        $rr = OcrService::trenchRowsFromOcr(['extracted_text' => $reading('262003121', $G['262003121'][2], $real), 'original_name' => 'L.T-262003121.pdf'], '802', 0, null, true)['rows'];
        $k3b[$case] = [count(array_filter($rr, static fn(array $r): bool => !TrenchCalcEngine::isPullRow($r) && TrenchCalcEngine::cableQuestionOpen($r))),
            count(array_filter($rr, static fn(array $r): bool => TrenchCalcEngine::isPullRow($r) && TrenchCalcEngine::cableQuestionOpen($r)))];
    }
}
$check($k3b === ['with 0.2NG' => [10, 1], 'no 0.2NG' => [8, 1]],
    'K3b #21772 on the drawing\'s real marks: 10 questions (5 asphalt, 3 earth, 2 tiles) + the pull; the «0.2NG» mark not read → 8 (earth 4.0 ≠ 4.2 stays one row) + the pull (' . json_encode($k3b, JSON_UNESCAPED_UNICODE) . ')');

// K4
$k4 = null;
if (isset($out['262008879'])) {
    foreach ($out['262008879']['rows'] as $row) {
        if (str_contains((string)$row['notes'], '(CONC)')) {
            $k4 = [(float)$row['length_m'], str_contains((string)$row['notes'], 'اتاخد رقم علامات الرسم (1.6) بدل الجدول (1.3)')];
        }
    }
}
$keySlab = array_values(array_filter((array)($keys['262008879']['order']['segments'] ?? []), static fn(array $s): bool => $s['layer'] === 'صبات'))[0]['length'] ?? null;
$check($k4 === [1.6, true] && (float)$keySlab === 1.6 && ($out['262008879']['table']['copies'] ?? null) === [10 => 9],
    'K4 262008879 slab: p9 1.3 / p10 1.6 → 1.6 (the copy that agrees with the marks, = the key), with «اتاخد رقم علامات الرسم (1.6) بدل الجدول (1.3)»; never 1.3 (' . json_encode($k4) . ')');

// K4c — both engines read the page (marks twice, as a stored two-engine reading carries them)
$k4c = null;
if (isset($out['262008879'])) {
    $m2 = $marksOf($keys['262008879']);
    $rc = OcrService::trenchRowsFromOcr(['extracted_text' => $reading('262008879', $G['262008879'][2], $m2 . "\n" . OcrService::OCR_ENGINE_SEPARATOR . "\n" . $m2),
        'original_name' => 'L.T-262008879.pdf'], '802', 0, null, true);
    $slab = array_values(array_filter($rc['rows'], static fn(array $r): bool => str_contains((string)$r['notes'], '(CONC)')))[0] ?? [];
    $k4c = [(float)($slab['length_m'] ?? 0), str_contains((string)($slab['notes'] ?? ''), 'اتاخد رقم علامات الرسم (1.6) بدل الجدول (1.3)'),
        array_map(static fn(array $pm): float => (float)($pm['CONC'] ?? 0), (array)($rc['scanned_table']['page_marks'] ?? [])),
        str_contains(json_encode($rc['rows'], JSON_UNESCAPED_UNICODE), OcrService::TABLE_REVIEW_MARK)];
}
$check($k4c === [1.6, true, [9 => 1.6, 10 => 1.6], false],
    'K4c 262008879 read by both engines: «صبه 1.6» counts once per page (1.6, not 3.2) → slab 1.6 + its note, no «راجع» (' . json_encode($k4c, JSON_UNESCAPED_UNICODE) . ')');

// K4b — the same reading, the slab mark left out (marks of the other surfaces kept)
$k4b = null;
if (isset($out['262008879'])) {
    $noSlab = implode("\n", array_filter(explode("\n", $marksOf($keys['262008879'])), static fn(string $l): bool => !str_contains($l, 'صبه')));
    $rb = OcrService::trenchRowsFromOcr(['extracted_text' => $reading('262008879', $G['262008879'][2], $noSlab), 'original_name' => 'L.T-262008879.pdf'], '802', 0, null, true);
    $slabRows = array_filter($rb['rows'], static fn(array $r): bool => str_contains((string)$r['notes'], '(CONC)'));
    $q = array_values(array_filter((array)($rb['scanned_table']['warnings'] ?? []), static fn(string $w): bool => str_contains($w, 'أنهي رقم الصح؟')));
    $k4b = [count($slabRows), count($q), $q[0] ?? null, str_contains(json_encode($rb['rows'], JSON_UNESCAPED_UNICODE), OcrService::COPY_AGREES_NOTE)];
}
$check(is_array($k4b) && $k4b[0] === 0 && $k4b[1] === 1 && str_contains((string)$k4b[2], '1.3') && str_contains((string)$k4b[2], '1.6') && $k4b[3] === false,
    'K4b 262008879 with no slab mark → no automatic pick: no slab number, one question «أنهي رقم الصح؟» (' . json_encode($k4b, JSON_UNESCAPED_UNICODE) . ')');

// K5 #21772 after the answers (tile texts → codes as scripts/exam_golden.php tileCode())
$tileCode = ['توريد وتركيب بلاط أرصفة خرساني' => '306020003', 'خلع وإعادة تركيب بلاط أرصفة من نوع الانترلوك' => '306020001', 'توريد وتركيب بلاط أرصفة سيراميك أوميزايكو' => '306020005'];
$exp = $keys['262003121']['expected_sheet'] ?? [];
$k5Read = [];
$k5Key = [];
if (isset($out['262003121'])) {
    // (a) the reader's segment rows, each answered as the package: its count (the question) and, on an asphalt row, the
    // street class / width (D-18, the employee's) — matched to the key's segment by surface and length
    $surfOf = static fn(string $layer): string => str_starts_with($layer, 'إسفلتي') ? 'AS' : ($layer === 'ترابي' ? 'NG' : 'T');
    $left = (array)$keys['262003121']['order']['segments'];
    $answered = [];
    $pullRows = [];
    foreach (array_values($out['262003121']['rows']) as $i => $row) {
        if (TrenchCalcEngine::isPullRow($row)) { // the pull: no BOQ item (answered in K5b)
            $pullRows[] = ['id' => $i + 1, 'notes' => (string)$row['notes'] . ' ' . TrenchCalcEngine::sourceTag(1, $i + 1, 'CP')] + $row;
            continue;
        }
        preg_match('/\((AS|NG|T)\)/u', (string)$row['notes'], $m);
        $row = ['id' => $i + 1, 'notes' => TrenchCalcEngine::cableAnsweredNote((string)$row['notes']) . ' ' . TrenchCalcEngine::sourceTag(1, $i + 1, (string)$row['street_layer'])] + $row;
        foreach ($left as $j => $s) {
            if ($surfOf((string)$s['layer']) === ($m[1] ?? '') && abs((float)$s['length'] - (float)$row['length_m']) < 0.005) {
                $row['lv_cables'] = (int)$s['lv_cables'];
                if (($m[1] ?? '') === 'AS') {
                    $row['street_layer'] = (string)$s['layer'];
                    $row['protected_width'] = isset($s['street_width']) ? (float)$s['street_width'] : 0.0;
                    $row['notes'] = str_replace(TrenchCalcEngine::STREET_CLASS_PENDING, '', (string)$row['notes']);
                }
                unset($left[$j]);
                break;
            }
        }
        $answered[$i] = $row;
    }
    $acc = TrenchCalcEngine::accumulate($answered, 2021);
    $paverRead = isset($acc['306010003']);
    $k5Read['_unmatched'] = count($left);
    $k5Read['_rows'] = count($answered);
    foreach (['306010001', '306010004', '306020003', '301010308'] as $c) {
        $k5Read[$c] = (float)($acc[$c]['qty'] ?? 0.0);
    }
    $src = array_unique(array_map([TrenchCalcEngine::class, 'cableCountSource'], $answered));
    // K5b V-64 after every answer, the pull's included: the key states no pull count (its segments carry none — the pull has
    // no BOQ item), and 20.5 m (214.2 − 193.7) is no whole multiple of 9.5 m (design §3), so no answer closes it: the true
    // difference is shown — answered 2: |214.2 − 193.7 − 19| = 1.5 m
    $k5bOpen = RulesEngine::cableCountCheck([$out['262003121']['table']], array_merge($answered, $pullRows));
    $k5bDone = RulesEngine::cableCountCheck([$out['262003121']['table']], array_merge($answered, array_map(static fn(array $r): array
        => ['lv_cables' => 2, 'notes' => TrenchCalcEngine::cableAnsweredNote((string)$r['notes'])] + $r, $pullRows)));
    $k5b = [count($pullRows), $k5bOpen['pull_open'], $k5bOpen['diff'], $k5bDone['sum'], $k5bDone['s'], $k5bDone['pull_m'], $k5bDone['diff'], (array)$keys['262003121']['order']['segments']];
    $k5b[7] = array_filter($k5b[7], static fn(array $s): bool => str_contains((string)$s['layer'], 'سحب')) === [];
    // (b) the key's segments (its answers and street widths), the rows exam_golden.php writes
    $rows = [];
    foreach ((array)$keys['262003121']['order']['segments'] as $i => $s) {
        $rows[$i] = ['id' => $i + 1, 'street_layer' => (string)$s['layer'], 'soil_type' => (string)($s['soil'] ?? 'عاديه'), 'lv_cables' => (int)($s['lv_cables'] ?? 0),
            'mv_cables' => (int)($s['mv_cables'] ?? 0), 'length_m' => (float)$s['length'], 'protected_width' => isset($s['street_width']) ? (float)$s['street_width'] : null,
            'use_paver' => !empty($s['faradah']) ? 1 : 0, 'tile_type' => $tileCode[(string)($s['tile_type'] ?? '')] ?? '', 'tile_width' => 0.0, 'calc_excluded' => 0, 'notes' => ''];
    }
    $accK = TrenchCalcEngine::accumulate($rows, 2021);
    $paverKey = isset($accK['306010003']);
    foreach (['306010001', '306010004', '306020003', '301010308'] as $c) {
        $k5Key[$c] = (float)($accK[$c]['qty'] ?? 0.0);
    }
}
$check($k5Read === ['_unmatched' => 0, '_rows' => 6, '306010001' => 24.08, '306010004' => 189.72, '306020003' => 1.2, '301010308' => 135.0] && ($src ?? null) === ['user']
    && $k5Key === ['306010001' => 24.08, '306010004' => 189.72, '306020003' => 1.2, '301010308' => 135.0]
    && ($paverRead ?? true) === false && ($paverKey ?? true) === false && !isset($exp['306010003'])
    && (float)($exp['306010001'] ?? 0) === 24.08 && (float)($exp['306010004'] ?? 0) === 189.72 && (float)($exp['306020003'] ?? 0) === 1.2 && (float)($exp['301010308'] ?? 0) === 135.0,
    'K5 #21772 after the per-segment answers: the reader\'s 6 rows answered as the package → 306010001 24.08, 306010004 189.72, 306020003 1.2, 301010308 135 (source user) = the key\'s segments = the approved sheet; no paver 306010003 on either (the key has none: coordinator 2026-12-11) (' . json_encode([$k5Read, $k5Key], JSON_UNESCAPED_UNICODE) . ')');

$check(($k5b ?? null) === [1, 'سحب 9.5 م لسه عدد كابلاته مش متحدد', null, 193.7, 214.2, 19.0, 1.5, true],
    'K5b #21772 V-64 after the answers: the pull open → «سحب 9.5 م لسه عدد كابلاته مش متحدد», no difference; the pull answered 2 → 193.7 + 19 vs 214.2 = 1.5 m shown (the key has no pull count / no pull segment; 20.5 is no multiple of 9.5) (' . json_encode($k5b ?? null, JSON_UNESCAPED_UNICODE) . ')');

// K6 the tile area of every approved key = the tile length × the TRENCH width (the official model J9 = V9) — the reader's rows
// carry no tile width of their own (OcrService::surfaceTrenchFields tile_width 0 → TrenchCalcEngine R-11 the trench width)
$k6 = [];
foreach ($keys as $wo => $key) {
    $by = [];
    foreach ((array)($key['order']['segments'] ?? []) as $s) {
        $code = $tileCode[(string)($s['tile_type'] ?? '')] ?? null;
        if ($code !== null && ($s['soil'] ?? '') === 'باستخدام نواتج الحفريه') {
            $by[$code] = round(($by[$code] ?? 0.0) + (float)$s['length'] * TrenchCalcEngine::lvWidth((int)($s['lv_cables'] ?? 0)), 3);
        }
    }
    foreach ($by as $code => $q) {
        $k6[(string)$wo . ' ' . $code] = [$q, (float)($key['expected_sheet'][$code] ?? -1)];
    }
}
// a NEW reading (segment marks on) → tile width 0; the old rule (072 / 082 re-derive, segment marks off) keeps its 0.6
$tileNew = array_values(array_filter($out['262003121']['rows'] ?? [], static fn(array $r): bool => str_contains((string)$r['notes'], '(T)')))[0]['tile_width'] ?? null;
$tileOld = array_values(array_filter(OcrService::trenchRowsFromOcr(['extracted_text' => "--- PAGE 1 ---\n25.5AS 2.0T\n", 'original_name' => 'L.T-1.pdf'], '802')['rows'],
    static fn(array $r): bool => str_contains((string)$r['notes'], '(T)')))[0]['tile_width'] ?? null;
$check(count($k6) >= 8 && array_filter($k6, static fn(array $p): bool => abs($p[0] - $p[1]) > 0.005) === [] && $tileNew === 0.0 && $tileOld === 0.6,
    'K6 every approved tile item = tile length × trench width (' . count($k6) . ' items); a new reading\'s tile row carries no width of its own, the old rule (072 / 082) keeps 0.6 (' . json_encode([$k6, $tileNew, $tileOld]) . ')');

echo $fails === 0 ? 'ALL B34 GOLDEN CHECKS PASSED' . ($skips !== [] ? ' (' . count($skips) . ' SKIP)' : '') . "\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
