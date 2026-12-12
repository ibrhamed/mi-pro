<?php
declare(strict_types=1);

/**
 * MI PRO — batch 36 (coordinator 2026-12-11, option b): the employee confirms the drawing's marks with one click, never
 * on their own. The guide v2 p3 stays: the table under the sketch governs, above 2 % = «راجع» (V-62). A «راجع» surface
 * whose segments all carry their written length offers «خد مجموع علامات الرسم (X)» and «خد الجدول (Y)»; one segment
 * without its length = the table only. Pure (no DB), on the approved package 262008615 (the file and its key are read;
 * a missing one is a SKIP line that names it — never a figure in its place).
 *
 * Sources (read-only): «…/pdf المعاملات المعتمدة/التصميم الفني/معتمد حديث/802    262008615.pdf» (MIPRO_GOLDEN_PDF_DIR) and
 * «G:/My Drive/HORUS ACOS  MAQAWELONA/tests/golden/262008615.json» (MIPRO_GOLDEN_KEY_DIR). The printed cells of page 9
 * (asphalt 72.5, column 2 6.4, the extension lines) are the ones tests/team/b34_golden.php reads off the package page; the
 * marks are the key's segment lengths as the drawing writes them (asphalt 8 / 40 / 9.5 / 2.5 / 2.5 / 7.5 = 70).
 *
 *  C1 the package file and its key are there; the key's asphalt 301010107 = 70 = Σ its asphalt segments
 *  C2 no choice: the asphalt row stays the table's 72.5 with «راجع», V-62's line stays, the choice is offered (70 / 72.5,
 *     the marks complete); the rows ask their cable count — nothing billed on its own (no 301010107)
 *  C3 «خد مجموع علامات الرسم (70)»: the asphalt split per segment → 9 questions (6 asphalt + 3 tiles), each asphalt row
 *     «الموظف اختار مجموع علامات الرسم (70) بدل الجدول (72.5)», no V-62 line, nothing offered; answered as the package
 *     (the key's counts and street classes) → 301010107 = 70 = the key
 *  C4 «خد الجدول (72.5)»: one asphalt row 72.5 «الموظف اختار الجدول (72.5) بدل مجموع علامات الرسم (70)», no «راجع», no V-62
 *     line; answered (the test's count 2 — 301010107 is the asphalt length of 1 to 3 LV cables) → 301010107 = 72.5
 *  C5 one asphalt segment drawn without its length («AS» for «40.0AS»): the choice offered with the table only
 *     (complete = false); a marks choice recorded anyway is not applied (72.5 + «راجع» + V-62 stay); the table choice is
 *  C6 the other «راجع»-free drawings do not move: 262008879 (copies, slab 1.6 with its note) and #21772 read the same
 *     with an unrelated choice on the order as with none
 * Usage: php tests/team/b36_choice.php
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\OcrService;
use MiPro\TrenchCalcEngine;

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$pdfDir = rtrim((string)(getenv('MIPRO_GOLDEN_PDF_DIR') ?: 'C:/Users/ibrha/OneDrive/Alsahly/مساحة العمل HORUS/pdf المعاملات المعتمدة'), '/\\');
$keyDir = rtrim((string)(getenv('MIPRO_GOLDEN_KEY_DIR') ?: 'G:/My Drive/HORUS ACOS  MAQAWELONA/tests/golden'), '/\\');
$H = OcrService::SCANNED_TABLE_HEADER;

// C1
$pdf = $pdfDir . '/التصميم الفني/معتمد حديث/802    262008615.pdf';
$keyPath = $keyDir . '/262008615.json';
$key = is_file($keyPath) ? json_decode((string)file_get_contents($keyPath), true) : null;
foreach ([$pdf => 'الملف مش موجود', $keyPath => 'مفتاح الحزمة مش موجود'] as $p => $why) {
    if (!is_file($p)) {
        echo "SKIP: {$why}: {$p}\n";
    }
}
$segs = is_array($key) ? (array)($key['order']['segments'] ?? []) : [];
$keyAs = round(array_sum(array_map(static fn(array $s): float => (float)$s['length'], array_filter($segs, static fn(array $s): bool => str_starts_with((string)$s['layer'], 'إسفلتي')))), 3);
$check(is_file($pdf) && (string)file_get_contents($pdf, false, null, 0, 5) === '%PDF-' && is_array($key)
    && (float)($key['expected_sheet']['301010107'] ?? 0) === 70.0 && $keyAs === 70.0,
    'C1 the package 262008615 and its approved key are there; the key\'s 301010107 = 70 = Σ its asphalt segments (' . json_encode([is_file($pdf), $keyAs], JSON_UNESCAPED_UNICODE) . ')');
if (!is_array($key)) {
    echo "1 FAILURE(S)\n";
    exit(1);
}

$marksOf = static function (array $segments): string {
    $m = [];
    foreach ($segments as $s) {
        $len = number_format((float)$s['length'], 1, '.', '');
        $layer = (string)$s['layer'];
        $m[] = str_starts_with($layer, 'إسفلتي') ? $len . 'AS' : ($layer === 'ترابي' ? $len . 'NG' : $len . 'T');
    }
    return implode("\n", $m);
};
// page 9 as the drawing prints it (the cells: tests/team/b34_golden.php, read off the package page)
$page = static fn(string $marks): string => "--- PAGE 9 (OCR:winrt-ar+tesseract) ---\n300 SQMM 185 SQMM 70 SQMM\n{$marks}\n{$H}\n"
    . "ABEXC|pull||blank\nABEXC|slab||blank\nABEXC|ceramic||blank\nABEXC|col3||blank\nABEXC|col2|6.4|unassigned\nABEXC|asphalt|72.5|ok\n"
    . "ABEXT|300|4|65|69|ok\nABEXT|185|14.6|78.4|93|ok\n";
$full = $page($marksOf($segs));
$bare = (string)preg_replace('/^40\.0AS$/m', 'AS', $marksOf($segs));
$bareText = $page($bare);
$read = static fn(string $t, array $ch = []): array
    => OcrService::trenchRowsFromOcr(['extracted_text' => $t, 'original_name' => 'L.T-262008615.pdf', 'surface_choices' => $ch], '802', 0, null, true)['rows'];
$ocr = static fn(string $t): array => [['id' => 1, 'document_id' => 7, 'original_name' => 'sk.pdf', 'extracted_text' => $t]];
$asRows = static fn(array $rows): array => array_values(array_filter($rows, static fn(array $r): bool => str_contains((string)$r['notes'], '(AS)')));
$sumLen = static fn(array $rows): float => round(array_sum(array_map(static fn(array $r): float => (float)$r['length_m'], $rows)), 3);
$questions = static fn(array $rows): int => count(array_filter($rows, [TrenchCalcEngine::class, 'cableQuestionOpen']));
$bill = static function (array $rows): float {
    $rows = array_values($rows);
    foreach ($rows as $i => $r) {
        $rows[$i] = ['id' => $i + 1] + $r;
    }
    return (float)(TrenchCalcEngine::accumulate($rows, 2021)['301010107']['qty'] ?? 0.0);
};
// the employee's answers as the package: each segment row's count (and, on asphalt, its street class / width — D-18)
$answer = static function (array $rows) use ($segs): array {
    $left = $segs;
    $surfOf = static fn(string $layer): string => str_starts_with($layer, 'إسفلتي') ? 'AS' : ($layer === 'ترابي' ? 'NG' : 'T');
    foreach ($rows as $i => $row) {
        preg_match('/\((AS|NG|T)\)/u', (string)$row['notes'], $m);
        foreach ($left as $j => $s) {
            if ($surfOf((string)$s['layer']) === ($m[1] ?? '') && abs((float)$s['length'] - (float)$row['length_m']) < 0.005) {
                $row['lv_cables'] = (int)$s['lv_cables'];
                $row['notes'] = TrenchCalcEngine::cableAnsweredNote((string)$row['notes']);
                if (($m[1] ?? '') === 'AS') {
                    $row['street_layer'] = (string)$s['layer'];
                    $row['protected_width'] = isset($s['street_width']) ? (float)$s['street_width'] : 0.0;
                    $row['notes'] = str_replace(TrenchCalcEngine::STREET_CLASS_PENDING, '', (string)$row['notes']);
                }
                unset($left[$j]);
                break;
            }
        }
        $rows[$i] = $row;
    }
    return $rows;
};

// C2 no choice
$r0 = $read($full);
$as0 = $asRows($r0);
$list0 = OcrService::surfaceChoiceList($ocr($full));
$c2 = [count($as0), $sumLen($as0), str_contains((string)($as0[0]['notes'] ?? ''), OcrService::TABLE_REVIEW_MARK), count(OcrService::scannedTableReview($ocr($full))['review']),
    array_map(static fn(array $c): array => [$c['page'], $c['surface'], $c['marks'], $c['table'], $c['complete']], $list0), $questions($r0), $bill($r0)];
$check($c2 === [1, 72.5, true, 1, [[9, 'AS', 70.0, 72.5, true]], 4, 0.0],
    'C2 no choice: asphalt = the table\'s 72.5 with «راجع», V-62\'s line stays, the choice offered (p9 AS: marks 70 / table 72.5, complete); 4 rows ask their count — no 301010107 on its own (' . json_encode($c2, JSON_UNESCAPED_UNICODE) . ')');

// C3 the marks
$chM = ['9:AS' => OcrService::SURFACE_CHOICE_MARKS];
$rM = $read($full, $chM);
$asM = $asRows($rM);
$noteM = 'الموظف اختار مجموع علامات الرسم (70) بدل الجدول (72.5)';
$c3 = [count($asM), $sumLen($asM), $questions($rM),
    count(array_filter($asM, static fn(array $r): bool => str_contains((string)$r['notes'], $noteM) && !str_contains((string)$r['notes'], OcrService::TABLE_REVIEW_MARK))),
    count(OcrService::scannedTableReview($ocr($full), [7 => $chM])['review']), OcrService::surfaceChoiceList($ocr($full), [7 => $chM]), $bill($answer($rM))];
$check($c3 === [6, 70.0, 9, 6, 0, [], 70.0],
    'C3 «خد مجموع علامات الرسم (70)»: 6 asphalt segment rows (Σ 70) → 9 questions, each «' . $noteM . '», no V-62 line, nothing left to choose; answered as the package → 301010107 = 70 = the key (' . json_encode($c3, JSON_UNESCAPED_UNICODE) . ')');

// C4 the table
$chT = ['9:AS' => OcrService::SURFACE_CHOICE_TABLE];
$rT = $read($full, $chT);
$asT = $asRows($rT);
$noteT = 'الموظف اختار الجدول (72.5) بدل مجموع علامات الرسم (70)';
$rTa = array_map(static fn(array $r): array => ['lv_cables' => 2, 'notes' => TrenchCalcEngine::cableAnsweredNote((string)$r['notes'])] + $r, $rT);
$c4 = [count($asT), $sumLen($asT), str_contains((string)($asT[0]['notes'] ?? ''), $noteT), str_contains((string)($asT[0]['notes'] ?? ''), OcrService::TABLE_REVIEW_MARK),
    count(OcrService::scannedTableReview($ocr($full), [7 => $chT])['review']), OcrService::surfaceChoiceList($ocr($full), [7 => $chT]), $questions($rT), $bill($rTa)];
$check($c4 === [1, 72.5, true, false, 0, [], 4, 72.5],
    'C4 «خد الجدول (72.5)»: one asphalt row 72.5 «' . $noteT . '», no «راجع», no V-62 line, nothing left to choose; answered → 301010107 = 72.5 (' . json_encode($c4, JSON_UNESCAPED_UNICODE) . ')');

// C5 one segment without its length
$listB = OcrService::surfaceChoiceList($ocr($bareText));
$rB = $read($bareText, $chM);
$asB = $asRows($rB);
$rBT = $read($bareText, $chT);
$c5 = [array_map(static fn(array $c): array => [$c['surface'], $c['table'], $c['complete']], $listB), count($asB), $sumLen($asB),
    str_contains((string)($asB[0]['notes'] ?? ''), OcrService::TABLE_REVIEW_MARK), count(OcrService::scannedTableReview($ocr($bareText), [7 => $chM])['review']),
    $sumLen($asRows($rBT)), count(OcrService::scannedTableReview($ocr($bareText), [7 => $chT])['review']),
    OcrService::marksComplete($full, 'AS'), OcrService::marksComplete($bareText, 'AS')];
$check($c5 === [[['AS', 72.5, false]], 1, 72.5, true, 1, 72.5, 0, true, false],
    'C5 one asphalt segment drawn without its length: offered with the table only (complete = false); a marks choice is not applied (72.5 + «راجع» + V-62 stay); the table choice resolves it (' . json_encode($c5, JSON_UNESCAPED_UNICODE) . ')');

// C6 other drawings: an unrelated choice changes nothing
$t879 = "--- PAGE 9 (OCR:winrt-ar+tesseract) ---\n300 SQMM 185 SQMM 70 SQMM\n52.2AS\n1.6 صبه\n1.2 سيراميك\n{$H}\nABEXC|pull||blank\nABEXC|slab|1.3|ok\nABEXC|ceramic|1.2|ok\nABEXC|col3||blank\nABEXC|col2||blank\nABEXC|asphalt|52.2|ok\nABEXT|185|5|55|60|ok\n"
    . "--- PAGE 10 (OCR:winrt-ar+tesseract) ---\n300 SQMM 185 SQMM 70 SQMM\n52.2AS\n1.6 صبه\n1.2 سيراميك\n{$H}\nABEXC|pull||blank\nABEXC|slab|1.6|ok\nABEXC|ceramic|1.2|ok\nABEXC|col3||blank\nABEXC|col2||blank\nABEXC|asphalt|52.2|ok\nABEXT|185|5|55|60|ok\n";
$t21772 = "--- PAGE 9 (OCR:winrt-ar+tesseract) ---\n300 SQMM\n25.5AS 2.5AS 25.7AS 4.5AS 2.0AS 3.0NG 0.2NG 1.0NG 2.0T 1.0T 6.0CP\n{$H}\nABEXC|pull|9.5|ok\nABEXC|slab||blank\nABEXC|ceramic||blank\nABEXC|tiles|3|ok\nABEXC|col2|4.2|unassigned\nABEXC|asphalt|60.2|ok\nABEXT|300|14|172|186|ok\nABEXT|185|9.8|42.2|52|ok\n";
$c6 = [];
foreach (['262008879' => $t879, '21772' => $t21772] as $wo => $t) {
    $c6[$wo] = [$read($t) === $read($t, ['9:AS' => 'M', '10:AS' => 'T', '9:NG' => 'M']), OcrService::surfaceChoiceList($ocr($t)),
        OcrService::scannedTableReview($ocr($t))['review'] === OcrService::scannedTableReview($ocr($t), [7 => ['9:AS' => 'M']])['review']];
}
$slab = array_values(array_filter($read($t879), static fn(array $r): bool => str_contains((string)$r['notes'], 'اتاخد رقم علامات الرسم (1.6) بدل الجدول (1.3)')));
$check($c6 === ['262008879' => [true, [], true], '21772' => [true, [], true]] && count($slab) === 1 && (float)$slab[0]['length_m'] === 1.6,
    'C6 drawings with no «راجع» surface: nothing offered, an unrelated choice reads the same; 262008879 slab stays 1.6 with its note (' . json_encode([$c6, count($slab)], JSON_UNESCAPED_UNICODE) . ')');

// ---- C7 (review M4): a choice is bound to the two numbers it was clicked on
$m4 = static fn(array $ch): array => [$read($full, $ch) === $read($full), count(OcrService::surfaceChoiceList($ocr($full), [7 => $ch]))];
$c7 = [$m4(['9:AS' => 'M@68@72.5']), $m4(['9:AS' => 'M@70@72.5']), \MiPro\TrenchCalcEngine::surfaceChoicesFromRows([['rule_code' => 'V62:7:9:AS:M',
    'decision_note' => 'x' . \MiPro\TrenchCalcEngine::surfaceChoiceValues(70.0, 72.5)]])];
$check($c7 === [[true, 1], [false, 0], [7 => ['9:AS' => 'M@70@72.5']]], 'C7 other numbers than the clicked ones: not taken, «راجع» again; the same numbers: taken (' . json_encode($c7, JSON_UNESCAPED_UNICODE) . ')');

// ---- C8-C10 (second review 2026-12-12)
$list = static fn(string $t, array $ch = []): array => array_map(static fn(array $c): array => [$c['page'], $c['surface'], $c['marks'], $c['table'], $c['complete']],
    OcrService::surfaceChoiceList($ocr($t), $ch === [] ? [] : [7 => $ch]));
// C8 (#21772 on live): a tile cell of 3 m with no tile mark at all — the table only, and the click closes it
$tile = "--- PAGE 1 (OCR:winrt-ar+tesseract) ---\n300 SQMM\n25.5AS\n{$H}\nABEXC|asphalt|25.5|ok\nABEXC|tiles|3|ok\n";
$tileNote = implode(' ', array_column($read($tile, ['1:T' => 'T']), 'notes'));
$c8 = [$list($tile), $list($tile, ['1:T' => 'T']), OcrService::scannedTableReview($ocr($tile), [7 => ['1:T' => 'T']])['review'],
    str_contains($tileNote, 'مفيش علامات بأطوال للسطح ده على الرسم'), str_contains($tileNote, 'من غير طول مكتوب')];
$check($c8 === [[[1, 'T', 0.0, 3.0, false]], [], [], true, false], 'C8 a surface with no marks: the table only, and «خد الجدول» resolves it, its note says why (' . json_encode($c8, JSON_UNESCAPED_UNICODE) . ')');
// C9 two cells of the same surface in one table: not offered (no one number to take)
$two = $page($marksOf($segs) . "\n3.0T") . "ABEXC|tiles|3|ok\nABEXC|reinstall|2|ok\n";
$c9 = array_values(array_filter($list($two), static fn(array $x): bool => $x[1] === 'T'));
$check($c9 === [], 'C9 tiles + reinstall in one table: no button for tiles (' . json_encode($c9) . ')');
// C10 a second sheet drawn without its table: the marks stay the base — nothing offered
$noTable = $full . "--- PAGE 10 (OCR:winrt-ar+tesseract) ---\n300 SQMM\n30.0AS\n";
$check($list($noTable) === [], 'C10 a sheet without its table: nothing offered (' . json_encode($list($noTable)) . ')');

// C11 (third review): T and I marks on one drawing — the tile cell governs neither, no tile button
$ti = "--- PAGE 1 (OCR:winrt-ar+tesseract) ---\n300 SQMM\n25.5AS\n6.0T\n2.0I\n{$H}\nABEXC|asphalt|25.5|ok\nABEXC|tiles|10|ok\n";
$c11 = array_values(array_filter($list($ti), static fn(array $x): bool => $x[1] === 'T'));
$check($c11 === [], 'C11 T and I marks together: no button for tiles (' . json_encode($c11) . ')');

echo $fails === 0 ? "ALL B36 CHOICE CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
