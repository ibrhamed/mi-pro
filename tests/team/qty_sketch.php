<?php
declare(strict_types=1);

/**
 * Q2 of tests/team/qty.php (included from there: $pdo, qty_check). Sketch-reading checks (SketchChecks V-48..V-52) and
 * the sketch readers of OcrService. Read only.
 */

use MiPro\OcrService;
use MiPro\SketchChecks;

if (!function_exists('qty_check')) {
    fwrite(STDERR, "Run tests/team/qty.php (this file is its Q2 part).\n");
    exit(2);
}

// ---- OCR label corrections (V-52)
$fx = OcrService::normalizeSketchLabels("127.5.0AS 45.0A5\n7.0N6 7.0NQ 2,5NG 18.0NG 1275AS 3+1AS 12.07 9X5P");
qty_check($fx['text'] === "127.5AS 45.0AS\n7.0NG 7.0NG 2.5NG 18.0NG 1275AS 3+1AS 12.07 9X5P"
    && array_column($fx['fixes'], 'rule') === ['double', 'alias', 'alias', 'alias', 'comma'],
    'Q2.1 OCR corrections: 127.5.0AS→127.5AS, A5→AS, N6 / NQ→NG, 2,5NG→2.5NG; a normal label, «1275AS», «3+1AS», a trailing 7 and «9X5P» untouched (' . json_encode($fx['text'], JSON_UNESCAPED_UNICODE) . ')');

$ocr = new OcrService($pdo);
$ctx = static function (string $text) use ($ocr): array {
    $o = [];
    foreach ($ocr->detectEntities($text)['items'] as $it) {
        if (preg_match('/^(AS|NG|T|I|CP|CONC|SP|SKETCH_FIX):\s*(.*)$/u', (string)$it['context'], $m) === 1) {
            $o[$m[1]] = $m[2];
        }
    }
    return $o;
};
$c1 = $ctx("127.5.0AS\n45.0A5\n2,5NG\n7.0N6\n");
qty_check(($c1['AS'] ?? '') === '172.5m' && ($c1['NG'] ?? '') === '9.5m' && str_contains($c1['SKETCH_FIX'] ?? '', '127.5.0AS→127.5AS'),
    'Q2.2 detectEntities reads the corrected labels (AS 127.5 + 45 = 172.5 — before: 5 + nothing; NG 2.5 + 7 = 9.5 — before: 5) and lists the corrections (SKETCH_FIX) (' . json_encode($c1, JSON_UNESCAPED_UNICODE) . ')');

// regressions of the existing sketch suites (L / N / BL-6) through the refactored readers
$cL = $ctx("رقم أمر العمل: 252099999\nالنوع: 460\n120.5AS\n45.0AS\n18.0NG\n6.0T\n9X6P\n9X6P\n6X2P\n4 M\n4 M\n2 M\nSP-1\n2-sp\n");
$cN = $ctx("3+1AS\n12CP\n9X5P\n");
$cB = $ctx("--- PAGE 1 ---\n13050 CABLE 70SQMM 742t 6i\n--- PAGE 2 ---\n70LT 185LT 300LT 500 SQMM 185 SQMM 70\nS/17609 1.0AS 18.5AS 1.0AS 6.5 7.0NG 1.0 4.0CP 2.0CP SP\n--- PAGE 3 ---\n5i 1t 82t 124t SP 9X5P\n");
qty_check(($cL['SP'] ?? '') === 'count=3' && ($cL['AS'] ?? '') === '165.5m' && ($cN['AS'] ?? '') === '3m' && ($cN['CP'] ?? '') === '12m'
    && ($cB['AS'] ?? '') === '20.5m' && ($cB['NG'] ?? '') === '7m' && ($cB['CP'] ?? '') === '6m' && ($cB['SP'] ?? '') === 'count=1' && !isset($cB['T']) && !isset($cB['SKETCH_FIX']),
    'Q2.3 existing sketch behaviour kept: SP-1 + 2-sp = 3, 3+1AS = 3, 12CP, sketch page only (BL-6: AS 20.5 / NG 7 / CP 6 / SP 1, no T from the material list) (' . json_encode([$cL, $cN, $cB], JSON_UNESCAPED_UNICODE) . ')');

// ---- joints (V-49 text)
$j1 = OcrService::sketchJoints("SP\nSP-2\n2-SP\n6SP\nSP\n19-500\n");
$j2 = OcrService::sketchJoints("6SP\n3SP\nلحامات\nنهايات\n235م\n9 SP\n7 Terminations 500H.T\nRMU, SPS\n");
$j3 = OcrService::sketchJoints("SP 4-500 2-300\nSP\n");
qty_check($j1['drawn'] === 11 && $j1['table'] === 19 && $j2['drawn'] === 9 && $j2['table'] === 9 && $j3['table'] === 6 && $j3['drawn'] === 1,
    'Q2.4 SP: SP = 1, SP-2 / 2-SP / 6SP = n; the table cell «SP 19-500», «لحامات … 9 SP», «SP 4-500 2-300» = 6 is the table, not a joint; «SPS» is no SP (' . json_encode([$j1, $j2, $j3], JSON_UNESCAPED_UNICODE) . ')');

// ---- table cell (shaped letters, stretch glyph, control characters)
$t1 = OcrService::sketchTable("ﺣﻔﺮﻳ\x03\x03ﺔ2638.5ﻡ");
$t2 = OcrService::sketchTable("ةѧѧѧѧحفري7904م");
$t3 = OcrService::sketchTable(": الحفرية عمق\n1.0NG");
qty_check($t1['dug'] === 2638.5 && $t2['dug'] === 7904.0 && $t3['dug'] === null,
    'Q2.5 «حفرية» cell read from presentation forms with control characters (2638.5) and from the stretched template font (7904); a form label without a number is not a table (' . json_encode([$t1['dug'], $t2['dug'], $t3['dug']]) . ')');

// ---- SketchChecks on synthetic orders
$doc = static fn(int $id, string $name = 'كروكي.pdf') => ['id' => $id, 'doc_type' => 'sketch', 'original_name' => $name, 'stored_name' => "s{$id}.pdf", 'deleted_at' => null];
$res = static fn(int $doc, string $text, string $engine = 'pymupdf') => ['id' => $doc, 'document_id' => $doc, 'engine' => $engine, 'extracted_text' => $text];
$order = ['wo_number' => 'TEST1'];

$scanned = "--- PAGE 1 (OCR:tesseract) ---\n1275AS\n10.0AS\n5.0NG\n12.0CP\nحفرية142.5م\nSP\nSP 2-500\n--- PAGE 2 ---\nnothing\n";
$e1 = SketchChecks::evaluate($order, [$doc(1)], [$res(1, $scanned)], [], [], null);
qty_check($e1['V-48']['status'] === 'warn' && str_contains(implode(' ', $e1['V-48']['lines']), '127.5')
    && $e1['V-50']['status'] === 'warn' && $e1['V-49']['status'] === 'warn' && $e1['V-52']['status'] === 'pass',
    'Q2.6 scanned page: labels 1290 vs table 142.5 → V-50; «1275AS» ÷ 10 = 127.5 closes it → V-48 names it; SP 1 on the drawing vs table «SP 2-500» = 2 → V-49 (' . json_encode(array_column($e1, 'status')) . ')');

$vector = str_replace('(OCR:tesseract) ', '', $scanned);
$e2 = SketchChecks::evaluate($order, [$doc(1)], [$res(1, $vector)], [], [], null);
qty_check($e2['V-48']['status'] === 'not_run' && $e2['V-50']['status'] === 'warn',
    'Q2.7 the same on a vector page: no lost decimal check (the text is exact), the table difference still warns');

$ok = "--- PAGE 1 ---\n100.0AS\n42.5NG\n20.0CP\nحفرية142.5م\nSP\nSP-2\nSP 3-500\n--- PAGE 2 ---\nx\n";
$trench = [['length_m' => 100, 'lv_cables' => 0, 'mv_cables' => 2], ['length_m' => 42.5, 'lv_cables' => 2, 'mv_cables' => 0]];
$boqOk = [['item_code' => '304010202', 'quantity' => 210], ['item_code' => '304010101', 'quantity' => 90], ['item_code' => '305020102', 'quantity' => 3]];
$e3 = SketchChecks::evaluate($order, [$doc(1)], [$res(1, $ok)], $boqOk, $trench, null);
$boqBad = [['item_code' => '304010202', 'quantity' => 240], ['item_code' => '304010101', 'quantity' => 76]];
$e4 = SketchChecks::evaluate($order, [$doc(1)], [$res(1, $ok)], $boqBad, $trench, null);
qty_check($e3['V-50']['status'] === 'pass' && $e3['V-49']['status'] === 'pass' && $e3['V-51']['status'] === 'pass' && SketchChecks::findings($e3) === []
    && $e4['V-51']['status'] === 'warn' && array_column(SketchChecks::findings($e4), 'rule_code') === ['V-51'],
    'Q2.8 agreeing page: labels = table, SP 3 = 3, cable 210 / 200 = 1.05 and 90 / 85 = 1.06 → no warning; 240 / 200 = 1.2 and 76 / 85 = 0.89 → V-51 only (' . json_encode([array_column($e3, 'status'), $e4['V-51']['lines']], JSON_UNESCAPED_UNICODE) . ')');

$fixText = "--- PAGE 1 (OCR:x) ---\n45.0A5\n7.0N6\n12.0AS\n--- PAGE 2 ---\nx\n";
$e5 = SketchChecks::evaluate($order, [$doc(1)], [$res(1, $fixText)], [], [], null);
qty_check($e5['V-52']['status'] === 'warn' && count($e5['V-52']['lines']) === 2 && $e5['V-50']['status'] === 'not_run',
    'Q2.9 OCR corrections on a page → V-52 lists each (45.0A5 → 45.0AS, 7.0N6 → 7.0NG); no table → V-50 not run');

$reader = ['identity' => ['work_order' => 'TEST1'], 'documents' => [['name' => 's1.pdf']], 'entities' => [], 'network_summary' => [
    'runs' => [['page' => 1, 'id' => 'r1', 'labels' => ['10.0NG'], 'from_kind' => 'substation', 'to_kind' => 'unknown', 'voltage' => 'MV', 'size' => '3x500'],
        ['page' => 1, 'id' => 'r9', 'labels' => [], 'from_kind' => 'unknown', 'to_kind' => 'unknown', 'voltage' => 'LV', 'size' => '4x300']],
    'kits' => [['page' => 1, 'joints' => [['label' => 'SP', 'run' => 'r1', 'quantity' => 1], ['label' => 'SP', 'run' => 'r1', 'quantity' => 1], ['label' => 'SP', 'run' => 'r9', 'quantity' => 1]]]],
]];
$e6 = SketchChecks::evaluate($order, [$doc(1)], [$res(1, "--- PAGE 1 ---\n10.0NG\n5.0NG\nSP\nSP\nSP 2-500\n--- PAGE 2 ---\nx\n")], [], [], $reader);
$l6 = implode(' ', $e6['V-49']['lines']);
qty_check($e6['V-49']['status'] === 'warn' && str_contains($l6, 'r9') && str_contains($l6, '⇒ الوصلات على الرسم = 2') && str_contains($l6, '(متطابق)'),
    'Q2.10 reader: the SP on a run with no label and no equipment at either end (r9) is the legend\'s, not a joint — 3 read, 2 joints = table 2; said as a warning (' . $l6 . ')');
$e7 = SketchChecks::evaluate(['wo_number' => 'OTHER'], [], [], [], [], $reader);
qty_check($e7['V-49']['status'] === 'not_run', 'Q2.11 a reader result of another order is not read');

// ---- the verification orders on this clone (read only; no money moves)
$byWo = [];
foreach (['262089911', '252065378', '252107706', '242139214'] as $wo) {
    $id = (int)$pdo->query("SELECT id FROM work_orders WHERE wo_number = '{$wo}' ORDER BY id LIMIT 1")->fetchColumn();
    if ($id > 0) {
        $sum = static fn(): string => (string)$pdo->query("SELECT CONCAT(COUNT(*), '|', COALESCE(SUM(quantity),0), '|', COALESCE(SUM(contractor_line_total),0), '|', COALESCE(SUM(consultant_line_total),0)) FROM wo_boq_items WHERE work_order_id = {$id}")->fetchColumn();
        $before = $sum();
        $ev = SketchChecks::forOrder($pdo, $id);
        $byWo[$wo] = ['st' => array_map(static fn(array $r): string => $r['status'], $ev), 'ev' => $ev, 'same' => $before === $sum()];
    }
}
if (isset($byWo['262089911'], $byWo['252107706'], $byWo['252065378'], $byWo['242139214'])) {
    $s172 = $byWo['262089911']['st'];
    $l172 = implode(' ', $byWo['262089911']['ev']['V-49']['lines']);
    qty_check($s172['V-49'] === 'warn' && str_contains($l172, '= 19 وعلامات SP على الرسم = 18') && str_contains($l172, 'r390') && $s172['V-50'] === 'warn'
        && $s172['V-51'] === 'pass' && $s172['V-52'] === 'pass', '262089911 (172): V-49 table 19 vs 18 drawn, the legend SP on r390 left out; V-50 labels 7,971 vs table 7,904; V-51 in band; no correction ('
        . json_encode($s172) . ')');
    $s173 = $byWo['252107706']['st'];
    qty_check($s173['V-49'] === 'pass' && $s173['V-50'] === 'warn' && $s173['V-51'] === 'warn',
        '252107706 (173): V-49 table 27 = 27 drawn (6SP / 4SP read); V-50 labels 3,822.5 vs table 2,638.5; V-51 13,050 ÷ 3,830.5 = 3.4 (' . json_encode($s173) . ')');
    qty_check($byWo['252065378']['st']['V-51'] === 'pass' && $byWo['252065378']['st']['V-50'] === 'not_run'
        && array_unique(array_values($byWo['242139214']['st'])) === ['not_run'],
        '252065378 (74): V-51 15,222 ÷ 15,007 in band, no sketch table; 242139214: nothing to check (no sketch, no trench rows, no cable line)');
    qty_check($byWo['262089911']['same'] && $byWo['252107706']['same'] && $byWo['252065378']['same'] && $byWo['242139214']['same'],
        'Q2.12 the checks changed no BOQ line, quantity or total on the four orders');
}

// ---- registry (migration 046)
$reg = $pdo->query("SELECT rule_id, severity, confidence_tier FROM rules WHERE rule_id IN ('V-48','V-49','V-50','V-51','V-52') ORDER BY rule_id")->fetchAll(PDO::FETCH_ASSOC);
qty_check(count($reg) === 5 && array_unique(array_column($reg, 'severity')) === ['warning'] && array_unique(array_column($reg, 'confidence_tier')) === ['B'],
    'Q2.13 migration 046: V-48..V-52 in the registry, tier B, severity warning');
