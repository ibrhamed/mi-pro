<?php
declare(strict_types=1);

/**
 * MI PRO — batch 34 item 1 (design docs/design_G5_G6_cable_count_2026-12-11_ultra-side.md §6.1): the scanned reader's
 * «تمديد» line ABEXT carries all three cells (extra | inside the trench | total). A cell the first reading (200 dpi) left
 * empty is read again at 300 dpi; one cell still empty is computed from the other two (total = extra + trench) only when a
 * reading of that very cell gave the same number — written «calc-<cell>», shown «محسوبة». The check «extra + trench ≠
 * total» stays: three cells read that do not add up are not adopted.
 *  R1 complete_extension (pure, scripts/asbuilt_table.py): 172 + 14 = 186 confirmed by the cell's own reading «186»;
 *     52 − 42.2 = 9.8 confirmed by «9.8»; a contradicting reading (5 + 21 vs «39») or a negative cell = not computed
 *  R1b read_table_2pass (review LOW): the second pass only fills a cell the first left empty — a size the first pass read
 *     whole is kept as it is even when the second reads it otherwise, a cell it read is never emptied
 *  R2 the real package page #21772 = 262003121 p9 (OneDrive «pdf المعاملات المعتمدة»): 300 = 14 | 172 | 186 calc-total and
 *     185 = 9.8 | 42.2 | 52 calc-extra (SKIP naming the file when it is not on this machine — never a faked pass)
 *  R3 OcrService::scannedLengthTable: «calc-total» = adopted (value 186, computed total); an old «?» block = not adopted (PHP
 *     never computes); a «calc-» line that does not add up = not adopted; the warning only on the size not adopted
 *  R4 V-23's line names a computed cell in plain Arabic (no code, no «calc-»)
 * Static (no DB). Usage: php tests/team/b34_reader.php   [MIPRO_GOLDEN_PDF_DIR = the approved packages folder]
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\DrawingReader;
use MiPro\OcrService;
use MiPro\RulesEngine;

$fails = 0;
$skips = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$py = DrawingReader::pythonPath();
$check($py !== null, 'R0 a Python with PyMuPDF (DrawingReader::pythonPath) runs the table reader');
$run = static function (array $args) use ($py): array {
    $out = [];
    exec(implode(' ', array_map('escapeshellarg', array_merge([(string)$py, '-I', '-B', '-X', 'utf8'], $args))) . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
};

// R1: the completion rule itself
$snippet = 'import sys, json; sys.path.insert(0, sys.argv[1]); from asbuilt_table import complete_extension as c' . "\n"
    . 'e = {"300LT": {"extra": 14.0, "trench": 172.0, "total": None, "verified": False}, "185LT": {"extra": None, "trench": 42.2, "total": 52.0, "verified": False},'
    . ' "70LT": {"extra": 5.0, "trench": 21.0, "total": None, "verified": False}, "500": {"extra": None, "trench": 65.0, "total": 59.0, "verified": False},'
    . ' "X": {"extra": 14.0, "trench": 172.0, "total": None, "verified": False}}' . "\n"
    . 'r = [{"300LT/total": "186", "185LT/extra": "08", "70LT/total": "39", "500/extra": "6", "X/total": ""}, {"185LT/extra": "9.8"}]' . "\n"
    . 'print(json.dumps(c(e, r)))';
$tmp = tempnam(sys_get_temp_dir(), 'b34r');
file_put_contents($tmp, $snippet);
[$code, $out] = $run([$tmp, $root . DIRECTORY_SEPARATOR . 'scripts']);
@unlink($tmp);
$r1 = json_decode(trim($out), true);
$check(is_array($r1) && $r1['300LT']['total'] == 186 && $r1['300LT']['computed'] === 'total' && $r1['300LT']['verified'] === true
    && $r1['185LT']['extra'] == 9.8 && $r1['185LT']['computed'] === 'extra'
    && $r1['70LT']['total'] === null && !isset($r1['70LT']['computed']) && $r1['500']['extra'] === null && $r1['X']['total'] === null,
    'R1 complete_extension: 14 + 172 = 186 (the cell read «186»), 52 − 42.2 = 9.8 (the second pass read «9.8»); 5 + 21 vs the cell\'s «39» = not computed; 59 − 65 < 0 = not computed; no reading of the cell = not computed (' . $out . ')');

// R1b: the second pass fills only the empty cells (read_table stubbed: two passes that disagree)
$snippet2 = 'import sys, json; sys.path.insert(0, sys.argv[1]); import asbuilt_table as a' . "\n"
    . 't1 = {"raw": {}, "extension_found": True, "excavation_found": True, "extension": {"300LT": {"extra": 14.0, "trench": 172.0, "total": 186.0, "verified": True}, "185LT": {"extra": None, "trench": 42.2, "total": 52.0, "verified": False}}}' . "\n"
    . 't2 = {"raw": {}, "extension_found": True, "excavation_found": True, "extension": {"300LT": {"extra": 15.0, "trench": 170.0, "total": 185.0, "verified": True}, "185LT": {"extra": 9.8, "trench": 41.0, "total": 52.0, "verified": False}}}' . "\n"
    . 'seq = [t1, t2]; a.read_table = lambda p: seq.pop(0); a.complete_extension = lambda e, r: e' . "\n"
    . 'print(json.dumps(a.read_table_2pass(None, lambda: None)["extension"]))';
$tmp = tempnam(sys_get_temp_dir(), 'b34r');
file_put_contents($tmp, $snippet2);
[$code, $out2] = $run([$tmp, $root . DIRECTORY_SEPARATOR . 'scripts']);
@unlink($tmp);
$r1b = json_decode(trim($out2), true);
$check(is_array($r1b) && $r1b['300LT'] == ['extra' => 14.0, 'trench' => 172.0, 'total' => 186.0, 'verified' => true]
    && $r1b['185LT']['extra'] == 9.8 && $r1b['185LT']['trench'] == 42.2 && $r1b['185LT']['total'] == 52.0 && $r1b['185LT']['verified'] === true,
    'R1b the second pass only fills the empty cells: 300 read whole (14 | 172 | 186) kept though the second pass read 15 | 170 | 185; 185\'s empty «الإضافي» = 9.8 from the second pass, its 42.2 kept (not 41, not emptied) (' . $out2 . ')');

// R2: the real page of #21772
$pkgDir = (string)(getenv('MIPRO_GOLDEN_PDF_DIR') ?: 'C:/Users/ibrha/OneDrive/Alsahly/مساحة العمل HORUS/pdf المعاملات المعتمدة');
$pdf = $pkgDir . '/التصميم الفني/معتمد حديث/802    262003121.pdf';
if (!is_file($pdf)) {
    $skips++;
    echo "SKIP: R2 the package file is not on this machine: {$pdf}\n";
} else {
    [$code, $out] = $run([$root . '/scripts/asbuilt_table.py', $pdf, '--page', '9']);
    $j = json_decode(substr($out, (int)strpos($out, '{')), true);
    $blk = is_array($j) ? (string)($j['block'] ?? '') : '';
    $check(str_contains($blk, 'ABEXT|300|14|172|186|calc-total') && str_contains($blk, 'ABEXT|185|9.8|42.2|52|calc-extra')
        && str_contains($blk, 'ABEXC|asphalt|60.2|ok') && (int)($j['second_pass_dpi'] ?? 0) === 300,
        'R2 262003121 p9 (the drawing prints 300LT 14 | 172 | 186 and 185LT 9.8 | 42.2 | 52): both sizes complete, one cell each «محسوبة» (' . str_replace("\n", ' / ', $blk) . ')');
}

// R3: the PHP side reads the block
$page = static fn(string $ext): string => "--- PAGE 9 (OCR:winrt-ar+tesseract) ---\n60.2AS\n" . OcrService::SCANNED_TABLE_HEADER . "\nABEXC|asphalt|60.2|ok\n" . $ext;
$t = OcrService::scannedLengthTable($page("ABEXT|300|14|172|186|calc-total\nABEXT|185|9.8|42.2|52|calc-extra\n"));
$old = OcrService::scannedLengthTable($page("ABEXT|300|?|172|?|unsure\nABEXT|185|?|42.2|52|unsure\n"));
$bad = OcrService::scannedLengthTable($page("ABEXT|300|14|172|190|calc-total\n"));
$check(is_array($t) && $t['cables']['300']['value'] === 186.0 && $t['cables']['300']['status'] === 'ok' && $t['cables']['300']['computed'] === 'total'
    && $t['cables']['185']['value'] === 52.0 && $t['cables']['185']['extra'] === 9.8 && $t['cables']['185']['computed'] === 'extra' && $t['warnings'] === []
    && is_array($old) && $old['cables']['300']['value'] === null && $old['cables']['185']['value'] === null && $old['cables']['185']['extra'] === null && count($old['warnings']) === 2
    && is_array($bad) && $bad['cables']['300']['value'] === null && $bad['cables']['300']['computed'] === null && count($bad['warnings']) === 1,
    'R3 «calc-total» / «calc-extra» adopted with the computed cell named; an old «?» block stays not adopted (the PHP side never computes); a «calc-» line whose cells do not add up = not adopted + warning');

// R4: V-23 names the computed cell in plain words
$v23 = RulesEngine::drawingTableCableTolerance($t, ['304010102' => 190.0, '304010101' => 52.0], 0.03, true);
$lines = implode(' | ', array_merge($v23['within'], $v23['outside']));
$rows = array_column($v23['rows'], 'status', 'code');
$check(count($v23['rows']) === 2 && !str_contains($lines, 'calc') && count($v23['within']) === 1 && str_contains($v23['within'][0], '304010102') && str_contains($v23['within'][0], 'محسوبة'),
    'R4 V-23 compares the completed sizes (186 vs 190 billed, within 3 %; 52 = 52) and its line says «محسوبة» in plain words, never «calc-» (' . json_encode([$rows, $lines], JSON_UNESCAPED_UNICODE) . ')');

echo $fails === 0 ? ('ALL B34 READER CHECKS PASSED' . ($skips > 0 ? " ({$skips} SKIP)" : '') . "\n") : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
