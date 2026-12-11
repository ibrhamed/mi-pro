<?php
declare(strict_types=1);

/**
 * MI PRO — batch 34 item 5: every text batch 34 shows the employee is plain Arabic — no rule code (V-64 / R-G5 / G5 / G6),
 * no reader state (calc-…, ABEXT, asbuilt), no sha, no engine stamp; the code stays in the finding's own field (the
 * «تفاصيل فنية» box), and Helpers::plain leaves the words whole. Pure (no DB).
 *  P1 the constants (the rule's note, the questions, the hint, the answer mark, the copy note)
 *  P2 the texts built at run time: a row's question note, the rule's note, the column-2 note, the copies' question, the
 *     per-surface review line, the V-64 lines (questions / the warning), the V-23 line with a computed cell
 *  P3 Helpers::plain keeps each of them (nothing of the question / the numbers is cut); V-64 is a known code
 * Usage: php tests/team/b34_plain.php
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\Helpers;
use MiPro\OcrService;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$tech = '/\b[A-Z]{1,2}-\d+\b|R-G5|\bG[56]\b|calc-|ABEX|asbuilt|sha256|\btier\b|batch|SEGMENT_|CABLE_|\[sketch:|Σ|⇒/u';   // review LOW: no «Σ» / «⇒» either
$bad = static fn(array $texts): array => array_values(array_filter($texts, static fn(string $t): bool => preg_match($tech, $t) === 1 || preg_match('/\p{Arabic}/u', $t) !== 1));

// P1
$consts = [OcrService::CABLE_RULE_NOTE, OcrService::CABLE_QUESTION, OcrService::CABLE_QUESTION_MV, OcrService::CABLE_QUESTION_HINT,
    TrenchCalcEngine::CABLE_ANSWER_MARK, OcrService::COPY_AGREES_NOTE];
$check($bad($consts) === [], 'P1 the batch-34 constants are plain Arabic (' . json_encode($bad($consts), JSON_UNESCAPED_UNICODE) . ')');

// P2
$H = OcrService::SCANNED_TABLE_HEADER;
$t21772 = "--- PAGE 9 (OCR:winrt-ar+tesseract) ---\n300 SQMM\n25.5AS 2.5AS 25.7AS 4.5AS 2.0AS 3.0NG 1.0NG 2.0T 1.0T\n{$H}\nABEXC|pull|9.5|ok\nABEXC|tiles|3|ok\nABEXC|col2|4.2|unassigned\nABEXC|asphalt|60.2|ok\nABEXT|300|14|172|186|calc-total\nABEXT|185|9.8|42.2|52|calc-extra\n";
$t352 = "--- PAGE 8 (OCR:winrt-ar+tesseract) ---\n70 SQMM\n34.0NG 1.0T\n{$H}\nABEXC|earth|34|ok\nABEXC|tiles|1|ok\nABEXT|70|5|35|40|ok\n";
$page = static fn(int $n, string $slab): string => "--- PAGE {$n} (OCR:winrt-ar+tesseract) ---\n185 SQMM\n52.2AS 2.0NG\nصبه 1.6\n{$H}\nABEXC|slab|{$slab}|ok\nABEXC|earth|2|ok\nABEXC|asphalt|52.2|ok\nABEXT|185|5|55.8|60.8|ok\n";
$t615 = "--- PAGE 9 (OCR:winrt-ar+tesseract) ---\n300 SQMM\n70.0AS\n{$H}\nABEXC|asphalt|72.5|ok\nABEXT|300|4|65|69|ok\n";
$notes = static fn(string $t): array => array_map(static fn(array $r): string => (string)$r['notes'],
    OcrService::trenchRowsFromOcr(['extracted_text' => $t, 'original_name' => 'L.T-262000006.pdf'], '802', 0, null, true)['rows']);
$strip = static fn(string $n): string => (string)preg_replace('/\s*\[sketch:[^\]]*\]/u', '', $n); // the row key (stored, not shown: TrenchCalcEngine)
$runtime = array_merge(array_map($strip, $notes($t21772)), array_map($strip, $notes($t352)));
$copyNo = OcrService::scannedLengthTable($page(9, '1.3') . $page(10, '1.0'));
$runtime = array_merge($runtime, $copyNo['warnings'], array_map($strip, $notes($page(9, '1.3') . $page(10, '1.6'))));
$runtime = array_merge($runtime, OcrService::scannedTableReview([['id' => 1, 'document_id' => 1, 'original_name' => 'sk.pdf', 'extracted_text' => $t615]])['review']);
$tables = [OcrService::scannedLengthTable($t21772)];
$asked = static fn(int $lv, bool $a): array => ['id' => 1, 'street_layer' => 'ترابي', 'length_m' => 4.2, 'lv_cables' => $lv, 'mv_cables' => 0, 'calc_excluded' => 0,
    'notes' => 'x' . ($a ? ' ' . TrenchCalcEngine::CABLE_ANSWER_MARK : ' — ' . OcrService::CABLE_QUESTION_MARK . OcrService::CABLE_QUESTION)];
$v64q = RulesEngine::cableCountCheck($tables, [$asked(0, false)]);
$pullRow = static fn(int $lv): array => ['id' => 2, 'street_layer' => OcrService::PULL_LAYER, 'length_m' => 9.5, 'lv_cables' => $lv, 'mv_cables' => 0, 'calc_excluded' => 1,
    'notes' => 'x' . ($lv > 0 ? ' ' . TrenchCalcEngine::CABLE_ANSWER_MARK : ' — ' . OcrService::CABLE_QUESTION_MARK . OcrService::CABLE_QUESTION_PULL)];
$v64w = RulesEngine::cableCountCheck($tables, [$asked(3, true), $pullRow(1)]);
$v64p = RulesEngine::cableCountCheck($tables, [$asked(3, true), $pullRow(0)]);
$v23 = RulesEngine::drawingTableCableTolerance($tables[0], ['304010102' => 190.0], 0.03, true);
$runtime = array_merge($runtime, $v64q['questions'], [(string)$v64w['mismatch'], (string)$v64p['pull_open']], $v23['within'], $v23['outside'], $v23['downgraded'] ?? []);
$has = static fn(string $w): bool => array_filter($runtime, static fn(string $t): bool => str_contains($t, $w)) !== [];
$check(count($runtime) >= 12 && $bad($runtime) === [] && $has(OcrService::CABLE_QUESTION) && $has(OcrService::CABLE_RULE_NOTE) && $has(OcrService::COPY_AGREES_NOTE)
    && $has('أنهي رقم الصح؟') && $has('= ترابي من العلامات (فرق ') && $has('الفرق') && $has('لسه عدد كابلاته مش متحدد') && $has(OcrService::CABLE_QUESTION_PULL) && $has('محسوبة') && $has('أسفلت: علامات الرسم 70 م'),
    'P2 the run-time texts (row notes with the question / the rule / column 2 / the copy note, the copies\' question, the per-surface «راجع» line, V-64 questions and warning, V-23 «محسوبة») carry no code, state or stamp ('
    . count($runtime) . ' texts; ' . json_encode($bad($runtime), JSON_UNESCAPED_UNICODE) . ')');

// P3
$lost = [];
foreach ($runtime as $t) {
    $p = Helpers::plain($t);
    foreach ([OcrService::CABLE_QUESTION, OcrService::CABLE_RULE_NOTE, OcrService::COPY_AGREES_NOTE, 'أنهي رقم الصح؟', 'الفرق'] as $must) {
        if (str_contains($t, $must) && !str_contains($p, $must)) {
            $lost[] = $must;
        }
    }
}
$check($lost === [] && in_array('V-64', Helpers::knownCodes(), true) && Helpers::plain('سؤال لكل صف حفر (V-64)') === 'سؤال لكل صف حفر',
    'P3 Helpers::plain keeps every batch-34 text whole; V-64 is a known code, taken out of the employee\'s text (' . json_encode($lost, JSON_UNESCAPED_UNICODE) . ')');

echo $fails === 0 ? "ALL B34 PLAIN CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
