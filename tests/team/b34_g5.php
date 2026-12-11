<?php
declare(strict_types=1);

/**
 * MI PRO — batch 34 item 2, R-G5 (design docs/design_G5_G6_cable_count_2026-12-11_ultra-side.md §2, coordinator §7-أ-1):
 * where the sketch becomes trench rows (OcrService::suggestTrenchRows, a NEW reading = segment marks on), a row with no
 * cable mark gets its count from the scanned extension table only when S = Σ «داخل الحفر» (LV) equals L = Σ «حفرية»
 * (+ «سحب») within 0.5 m — then ONE LV cable and the note «من جدول التمديد: داخل الحفر = مجموع الحفر، يبقى كابل واحد»; otherwise
 * one question per row «كام كابل جهد منخفض في المقطع ده؟», answered in the excavation table (source = user). No default.
 *  G1 cableCountRule: holds on 252109352's table (35 = 34 + 1), silent on #21772 (214.2 vs 76.9), on an unread «داخل الحفر»,
 *     on an unread dug cell, on the MV table (no «داخل الحفر»)
 *  G1b review HIGH 1: two sheets, sheet 1 S = L = 20, sheet 2 30 m of asphalt with its extension cells unread (or MV only)
 *     → silent, its rows a question (no evidence = no number)
 *  G2 the rows: rule → 1 LV + the note (width 0.40 by lvWidth(1)); silent → 0 + the question, «عدد الكابلات للمقطع X:» kept
 *     first; an MV drawing → the MV question; a row with its own mark keeps the mark; the old path (rows already written,
 *     segment marks off) unchanged
 *  G3 no default: unmarkedRowCables gives 1 only through the rule (grep: no other literal count)
 *  G4 (DB) the answer: a count typed on a row that asks = «[عدد الكابلات: إجابة الموظف]», the question gone, source user
 *  G5 V-64 (RulesEngine::cableCountCheck): open questions listed one per row; after the answers Σ(length × count) vs S, the
 *     pull's count never guessed (review MEDIUM 5: the rule — one cable per metre — or the employee's answer on the pull
 *     row, tests/team/b34_pull.php; unanswered = an information line, no difference), a gap above 0.5 m = a
 *     WARNING with the difference in metres (never a blocker); the rule's rows (with a pull: 252109136) match exactly; V-64 registered warning, decided_by official, known code (out of the employee text)
 * Usage: MIPRO_DB_NAME=mipro_test_b34 php tests/team/b34_g5.php
 */

$root = dirname(__DIR__, 2);
$dbName = (string)getenv('MIPRO_DB_NAME');
if (!str_starts_with($dbName, 'mipro_test_')) {
    fwrite(STDERR, "ABORT: MIPRO_DB_NAME must be a mipro_test_* database, not '" . ($dbName !== '' ? $dbName : '?') . "'.\n");
    exit(2);
}
require_once $root . '/src/bootstrap.php';

use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\Helpers;
use MiPro\OcrService;
use MiPro\RuleRegistry;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;
use MiPro\WorkOrderRepository;

$config = require (is_file($root . '/config/config.php') ? $root . '/config/config.php' : $root . '/config/config.example.php');
$pdo = Database::connect($config['db']);
if ((string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName) {
    fwrite(STDERR, "ABORT: connected to another database.\n");
    exit(2);
}

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$H = OcrService::SCANNED_TABLE_HEADER;
// the cells as the drawings print them (design §2; checked against the package pages in tests/team/b34_golden.php)
$t352 = "--- PAGE 8 (OCR:winrt-ar+tesseract) ---\n70 SQMM\n34.0NG 1.0T\n{$H}\nABEXC|pull||blank\nABEXC|slab||blank\nABEXC|ceramic|1|ok\nABEXC|col3||blank\nABEXC|earth|34|ok\nABEXC|asphalt||blank\nABEXT|70|5|35|40|ok\n";
$t21772 = "--- PAGE 9 (OCR:winrt-ar+tesseract) ---\n300 SQMM\n25.5AS 2.5AS 25.7AS 4.5AS 2.0AS 3.0NG 0.2NG 1.0NG 2.0T 1.0T\n{$H}\nABEXC|pull|9.5|ok\nABEXC|slab||blank\nABEXC|ceramic||blank\nABEXC|tiles|3|ok\nABEXC|col2|4.2|unassigned\nABEXC|asphalt|60.2|ok\nABEXT|300|14|172|186|calc-total\nABEXT|185|9.8|42.2|52|calc-extra\n";
$rule = static fn(string $t): array => OcrService::cableCountRule(OcrService::scannedLengthTable($t));

// G1
$r352 = $rule($t352);
$r21772 = $rule($t21772);
$rTrench = $rule(str_replace('ABEXT|70|5|35|40|ok', 'ABEXT|70|5|?|40|unsure', $t352));
$rDug = $rule(str_replace('ABEXC|earth|34|ok', 'ABEXC|earth||unsure', $t352));
$rMv = $rule("--- PAGE 10 (OCR:winrt-ar+tesseract) ---\n500 SQMM\n{$H}\nABEXC|earth|629.5|ok\nABEXC|asphalt|6236.5|ok\nABEXT|500|?|?|7877|unsure\n");
$check($r352['holds'] === true && $r352['s'] === 35.0 && $r352['l'] === 35.0
    && $r21772['holds'] === false && $r21772['s'] === 214.2 && $r21772['l'] === 76.9 && $r21772['pull'] === 9.5 && str_contains($r21772['why'], 'أكتر من كابل')
    && $rTrench['holds'] === false && $rTrench['s'] === null && $rDug['holds'] === false && $rDug['s'] === null && $rMv['holds'] === false && $rMv['s'] === null,
    'G1 R-G5: 252109352 S 35 = L 34 + 1 → holds; #21772 S 214.2 ≠ L 76.9 (with the pull 9.5) → silent; an unread «داخل الحفر», an unread dug cell, the MV table → silent (' . json_encode([$r352, $r21772['why'], $rTrench['why'], $rMv['why']], JSON_UNESCAPED_UNICODE) . ')');

// G1b — review HIGH 1 (two sheets; sheet 2 = dug cells with no LV «داخل الحفر»)
$sh1 = "--- PAGE 8 (OCR:winrt-ar+tesseract) ---\n70 SQMM\n20.0AS\n{$H}\nABEXC|earth||blank\nABEXC|asphalt|20|ok\nABEXT|70|5|20|25|ok\n";
$sh2 = "--- PAGE 9 (OCR:winrt-ar+tesseract) ---\n70 SQMM\n30.0AS\n{$H}\nABEXC|earth||blank\nABEXC|asphalt|30|ok\n";
$sh2mv = "--- PAGE 9 (OCR:winrt-ar+tesseract) ---\n500 SQMM\n30.0AS\n{$H}\nABEXC|earth||blank\nABEXC|asphalt|30|ok\nABEXT|500|5|30|35|ok\n";
$g1b = [$rule($sh1), $rule($sh1 . $sh2), $rule($sh1 . $sh2mv)];
$g1bRows = OcrService::trenchRowsFromOcr(['extracted_text' => $sh1 . $sh2, 'original_name' => 'L.T-262000004.pdf'], '802', 0, null, true)['rows'];
$g1bAsked = array_filter($g1bRows, static fn(array $r): bool => (int)$r['lv_cables'] === 0 && str_contains((string)$r['notes'], OcrService::CABLE_QUESTION));
$check($g1b[0]['holds'] === true && $g1b[1]['holds'] === false && $g1b[2]['holds'] === false && str_contains($g1b[1]['why'], 'ص9')
    && $g1bRows !== [] && count($g1bAsked) === count($g1bRows),
    'G1b review HIGH 1: sheet 1 alone (S 20 = L 20) → holds; + sheet 2 with 30 m asphalt and its extension unread / MV only → silent, every row a question, no lv = 1 (' . json_encode([$g1b[1]['why'], $g1b[2]['why'], count($g1bRows), count($g1bAsked)], JSON_UNESCAPED_UNICODE) . ')');

// G2
$rows = static function (string $t, string $type = '802', bool $marks = true, string $name = 'L.T-262000004.pdf'): array {
    $out = [];
    foreach (OcrService::trenchRowsFromOcr(['extracted_text' => $t, 'original_name' => $name], $type, 0, null, $marks)['rows'] as $row) {
        if (TrenchCalcEngine::isPullRow($row)) { // the pull's own row: tests/team/b34_pull.php
            continue;
        }
        preg_match('/\((AS|NG|T|I|CER|CONC)\)/u', (string)$row['notes'], $m);
        // review MEDIUM 4: a surface may give one row per segment — the first row of each surface is kept for the look-ups,
        // every row is checked through $GLOBALS['g2All']
        $out[$m[1] ?? '?'] ??= [(int)$row['lv_cables'], (int)$row['mv_cables'], (string)$row['notes']];
        $GLOBALS['g2All'][$name . '|' . $type . '|' . (int)$marks][] = [(int)$row['lv_cables'], (int)$row['mv_cables'], (string)$row['notes'], (float)$row['length_m'], $m[1] ?? '?'];
    }
    return $out;
};
$g352 = $rows($t352, '806');
$g21772 = $rows($t21772);
$gMark = $rows(str_replace('34.0NG 1.0T', '34.0NG 3-70LT 1.0T', $t352), '806');
$gOld = $rows($t21772, '802', false);
$gMv = $rows("--- PAGE 10 (OCR:winrt-ar+tesseract) ---\n500 SQMM H.T\n285.0AS 420.0NG\n", '444', true, 'H.T-252017451.pdf');
$allOne = $g352 !== [] && array_filter($g352, static fn(array $r): bool => $r[0] !== 1 || !str_contains($r[2], OcrService::CABLE_RULE_NOTE)) === [];
$all21772 = $GLOBALS['g2All']['L.T-262000004.pdf|802|1'] ?? [];
$allAsk = $all21772 !== [] && array_filter($all21772, static fn(array $r): bool => $r[0] !== 0 || !str_contains($r[2], OcrService::CABLE_QUESTION_MARK . OcrService::CABLE_QUESTION)
    || !str_contains($r[2], OcrService::SEGMENT_CABLES_MISSING . ' ')) === [];
$check($allOne && TrenchCalcEngine::lvWidth(1) === 0.40 && $allAsk
    && array_map(static fn(array $r): string => $r[4] . ' ' . $r[3], $all21772) === ['AS 25.5', 'AS 2.5', 'AS 25.7', 'AS 4.5', 'AS 2', 'NG 3', 'NG 0.2', 'NG 1', 'T 2', 'T 1']
    && str_contains($all21772[1][2], OcrService::SEGMENT_CABLES_MISSING . ' 2.5AS:')
    && str_contains($g21772['AS'][2], OcrService::SEGMENT_CABLES_MISSING . ' 25.5AS') && mb_strpos($g21772['AS'][2], OcrService::SEGMENT_CABLES_MISSING) < mb_strpos($g21772['AS'][2], OcrService::CABLE_QUESTION)
    && $gMark['NG'][0] === 3 && str_contains($gMark['NG'][2], 'من علامة المقطع')
    && array_filter($gOld, static fn(array $r): bool => str_contains($r[2], OcrService::CABLE_QUESTION) || str_contains($r[2], OcrService::CABLE_RULE_NOTE)) === []
    && $gMv !== [] && array_filter($gMv, static fn(array $r): bool => $r[0] + $r[1] !== 0 || !str_contains($r[2], OcrService::CABLE_QUESTION_MV)) === [],
    'G2 252109352 → every row 1 LV + «من جدول التمديد…» (width 0.40); #21772 → one row per segment (review MEDIUM 4: asphalt 25.5 / 2.5 / 25.7 / 4.5 / 2 = the table\'s 60.2, earth 3 / 0.2 / 1 = 4.2, tiles 2 / 1), each 0 + «كام كابل جهد منخفض في المقطع ده؟» after its own «عدد الكابلات للمقطع X»; a «3-70LT» mark stays 3; rows already written (marks off) unchanged; the MV drawing → «كام كابل جهد متوسط…» (' . json_encode([$g352, array_map(static fn(array $r): string => $r[4] . ' ' . $r[3] . ' ' . $r[0], $all21772), $gMv], JSON_UNESCAPED_UNICODE) . ')');

// G3
$src = str_replace("\r\n", "\n", (string)file_get_contents($root . '/src/OcrService.php'));
$fnAt = strpos($src, 'public static function unmarkedRowCables(');
$fnBody = $fnAt === false ? '' : substr($src, $fnAt, (int)strpos($src, "\n    }\n", $fnAt) - $fnAt);
$check($fnBody !== '' && substr_count($fnBody, 'return [1, 0,') === 1 && str_contains($fnBody, "\$rule['holds'] && \$multi === []") && preg_match('/\?\?\s*[1-9]|max\(\s*1\b/', $fnBody) !== 1,
    'G3 no default count: unmarkedRowCables returns 1 only behind the rule (holds, no segment marked with more), never «?? N» / max(1, …)');

// G4 (DB): the answer
$woc = new WorkOrderRepository($pdo);
$trench = new TrenchCalcEngine($pdo, new CatalogRepository($pdo), new BoqRepository($pdo));
$admin = (int)$pdo->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn();
$clean = static function () use ($pdo): void {
    $ids = array_map('intval', $pdo->query("SELECT id FROM work_orders WHERE wo_number = '2026555740'")->fetchAll(PDO::FETCH_COLUMN));
    if ($ids !== []) {
        $in = implode(',', $ids);
        foreach (['wo_boq_items', 'wo_boq_items_archive', 'wo_trench_rows', 'wo_trench_rows_archive', 'wo_ocr_results', 'wo_documents', 'wo_warnings', 'wo_decisions', 'wo_versions', 'wo_financial_lifecycle'] as $t) {
            $pdo->exec("DELETE FROM {$t} WHERE work_order_id IN ({$in})");
        }
        $pdo->exec("DELETE FROM work_orders WHERE id IN ({$in})");
    }
};
$clean();
$wo = $woc->create(['wo_number' => '2026555740', 'wo_type' => '802', 'contract_no' => '4400023690', 'location' => 'اختبار B34 عدد الكابلات'], $admin);
$new = OcrService::trenchRowsFromOcr(['extracted_text' => $t21772, 'original_name' => 'L.T-2026555740.pdf'], '802', 0, null, true);
$trench->addExtractedRows($wo, $new['rows'], null);
$stored = $trench->listTrenchRows($wo);
$ng = array_values(array_filter($stored, static fn(array $r): bool => str_contains((string)$r['notes'], '(NG)')))[0] ?? null;
$before = is_array($ng) ? [TrenchCalcEngine::cableQuestionOpen($ng), TrenchCalcEngine::cableCountSource($ng)] : null;
$edit = is_array($ng) ? $trench->editTrenchRows($wo, [(int)$ng['id']], ['lv_cables' => '3']) : null;
$after = array_values(array_filter($trench->listTrenchRows($wo), static fn(array $r): bool => is_array($ng) && (int)$r['id'] === (int)$ng['id']))[0] ?? null;
$check($before === [true, 'question'] && is_array($after) && (int)$after['lv_cables'] === 3 && TrenchCalcEngine::cableCountSource($after) === 'user'
    && str_contains((string)$after['notes'], TrenchCalcEngine::CABLE_ANSWER_MARK) && !str_contains((string)$after['notes'], OcrService::CABLE_QUESTION)
    && str_contains((string)$after['notes'], OcrService::SEGMENT_CABLES_MISSING) && isset($edit['after'][(int)$ng['id']]['notes']),
    'G4 the NG row asks → the employee types 3 in the excavation table → 3 LV, «[عدد الكابلات: إجابة الموظف]», the question gone, source = user (' . json_encode([$before, $after['notes'] ?? null], JSON_UNESCAPED_UNICODE) . ')');
// V-64 on the order itself: the other rows still ask → a warning that lists them, never an error
$v64 = static function () use ($pdo, $wo, $admin): array {
    $pdo->prepare("INSERT INTO wo_documents (work_order_id, doc_type, original_name, stored_name, mime_type, file_size, parse_status, uploaded_by) VALUES (:wo, 'sketch', 'sk.pdf', 'b34_sk.pdf', 'application/pdf', 1, 'ocr_done', :u)")
        ->execute([':wo' => $wo, ':u' => $admin]);
    $pdo->prepare("INSERT INTO wo_ocr_results (work_order_id, document_id, engine, extracted_text, extracted_items_json, confidence) VALUES (:wo, :d, 'test', :t, '[]', 80)")
        ->execute([':wo' => $wo, ':d' => (int)$pdo->lastInsertId(), ':t' => $GLOBALS['t21772']]);
    $f = (new RulesEngine($pdo))->evaluate($wo);
    $GLOBALS['g4bOpen'] = count(RulesEngine::cableCountCheck([OcrService::scannedLengthTable($GLOBALS['t21772'])], (new TrenchCalcEngine($pdo, new CatalogRepository($pdo), new BoqRepository($pdo)))->listTrenchRows($wo))['questions']);
    return array_values(array_filter((array)($f['items'] ?? []), static fn($x): bool => is_array($x) && ($x['rule_code'] ?? '') === 'V-64'));
};
$GLOBALS['t21772'] = $t21772;
$v64Found = [];
try {
    $v64Found = $v64();
} catch (Throwable $e) {
    $v64Found = [['error' => $e->getMessage()]];
}
$clean();
$check(count($v64Found) === 1 && ($v64Found[0]['severity'] ?? '') === 'warning' && str_contains((string)($v64Found[0]['title'] ?? ''), 'كام كابل')
    && ($GLOBALS['g4bOpen'] ?? 0) === 9 && substr_count((string)($v64Found[0]['message'] ?? ''), OcrService::CABLE_QUESTION) === 8 && str_contains((string)($v64Found[0]['message'] ?? ''), '…'),
    'G4b V-64 on the order: the 9 segment rows still asking (one earth segment answered), 8 listed + «…», one line each — a warning, not a blocker (' . json_encode([$GLOBALS['g4bOpen'] ?? null, $v64Found], JSON_UNESCAPED_UNICODE) . ')');

// G5 (pure): after the answers
$tables = [OcrService::scannedLengthTable($t21772)];
// #21772 drawn with the approved package's six segments (golden 262003121.json: 51.2AS 4.5AS 4.2NG 4.5AS 2T 1T): the READER's
// rows (review MEDIUM 4: one per segment), answered as the package 3 / 3 / 3 / 2 / 2 / 1 (matched by surface and length)
$t21772k = str_replace('25.5AS 2.5AS 25.7AS 4.5AS 2.0AS 3.0NG 0.2NG 1.0NG 2.0T 1.0T', '51.2AS 4.5AS 4.2NG 4.5AS 2.0T 1.0T', $t21772);
$tables = [OcrService::scannedLengthTable($t21772k)];
$readerRows = OcrService::trenchRowsFromOcr(['extracted_text' => $t21772k, 'original_name' => 'L.T-262003121.pdf'], '802', 0, null, true)['rows'];
foreach ($readerRows as $i => $r) { // the source tag addExtractedRows writes (one per row: two 4.5 m asphalt segments stay two rows)
    $readerRows[$i]['notes'] = (string)$r['notes'] . ' ' . TrenchCalcEngine::sourceTag(1, $i + 1, (string)$r['street_layer']);
}
$key = [['AS', 51.2, 3], ['AS', 4.5, 3], ['NG', 4.2, 3], ['AS', 4.5, 2], ['T', 2.0, 2], ['T', 1.0, 1]];
$answer = static function (array $rows) use ($key): array {
    $left = $key;
    foreach ($rows as $i => $r) {
        preg_match('/\((AS|NG|T)\)/u', (string)$r['notes'], $m);
        foreach ($left as $j => [$s, $len, $n]) {
            if ($s === ($m[1] ?? '') && abs($len - (float)$r['length_m']) < 0.005) {
                $rows[$i] = ['id' => $i + 1, 'lv_cables' => $n, 'notes' => TrenchCalcEngine::cableAnsweredNote((string)$r['notes'])] + $r;
                unset($left[$j]);
                break;
            }
        }
    }
    return [$rows, count($left)];
};
[$answeredRows, $unmatched] = $answer($readerRows);
$open = RulesEngine::cableCountCheck($tables, array_map(static fn(array $r, int $i): array => ['id' => $i + 1] + $r, $readerRows, array_keys($readerRows)));
$done = RulesEngine::cableCountCheck($tables, $answeredRows);
// the pull row answered 2 (the test's answer — the key states no pull count): the true difference |214.2 − 193.7 − 19| = 1.5
$done2 = RulesEngine::cableCountCheck($tables, array_map(static fn(array $r): array => TrenchCalcEngine::isPullRow($r)
    ? ['lv_cables' => 2, 'notes' => TrenchCalcEngine::cableAnsweredNote((string)$r['notes'])] + $r : $r, $answeredRows));
$one = RulesEngine::cableCountCheck([OcrService::scannedLengthTable($t352)], [['id' => 1, 'street_layer' => 'ترابي', 'length_m' => 34.0, 'lv_cables' => 1, 'mv_cables' => 0, 'calc_excluded' => 0, 'notes' => 'x — منخفض 1 كابل ' . OcrService::CABLE_RULE_NOTE],
    ['id' => 2, 'street_layer' => 'بلاط', 'length_m' => 1.0, 'lv_cables' => 1, 'mv_cables' => 0, 'calc_excluded' => 0, 'notes' => 'x — منخفض 1 كابل ' . OcrService::CABLE_RULE_NOTE]]);
// 252109136 (design §2): asphalt 29.3 + earth 1.4 + ceramic 0.8 + pull 2.5 = 34 = «داخل الحفر» — every row the rule's one cable
$t136 = "--- PAGE 9 (OCR:winrt-ar+tesseract) ---\n185 SQMM\n29.3AS 1.4NG\n{$H}\nABEXC|pull|2.5|ok\nABEXC|ceramic|0.8|ok\nABEXC|earth|1.4|ok\nABEXC|asphalt|29.3|ok\nABEXT|185|5|34|39|ok\n";
$ruleRow = static fn(int $i, string $layer, float $len): array => ['id' => $i, 'street_layer' => $layer, 'length_m' => $len, 'lv_cables' => 1, 'mv_cables' => 0, 'calc_excluded' => 0,
    'notes' => 'مستخرج آلياً من الكروكي — منخفض 1 كابل ' . OcrService::CABLE_RULE_NOTE . ' ' . TrenchCalcEngine::sourceTag(1, $i, $layer)];
$pull136 = RulesEngine::cableCountCheck([OcrService::scannedLengthTable($t136)], [$ruleRow(1, 'إسفلتي رئيسي / فرعي', 29.3), $ruleRow(2, 'ترابي', 1.4), $ruleRow(3, 'بلاط', 0.8)]);
// review LOW 2: the rule holds on 252109136's table, one row's count came from its own mark (1) — the pull is still the
// rule's one cable (from the table, not from each row's source): 0, no warning
$markRow = ['notes' => 'مستخرج آلياً من الكروكي — منخفض 1 كابل من علامة المقطع «1-185LT» ' . TrenchCalcEngine::sourceTag(1, 2, 'ترابي')] + $ruleRow(2, 'ترابي', 1.4);
$pullMark = RulesEngine::cableCountCheck([OcrService::scannedLengthTable($t136)], [$ruleRow(1, 'إسفلتي رئيسي / فرعي', 29.3), $markRow, $ruleRow(3, 'بلاط', 0.8)]);
// review LOW 4: two segment rows of the same length and surface are the same geometry — untagged they dedupe to one, so a
// split row needs its source tag (addExtractedRows writes one per row)
$twin = ['street_layer' => 'إسفلتي رئيسي / فرعي', 'soil_type' => 'عاديه', 'lv_cables' => 0, 'mv_cables' => 0, 'length_m' => 4.5, 'protected_width' => 0, 'use_paver' => 0,
    'tile_width' => 0, 'tile_type' => '', 'calc_excluded' => 0, 'notes' => 'مستخرج آلياً من الكروكي (AS) — سؤال: ' . OcrService::CABLE_QUESTION];
$twinUntagged = count(TrenchCalcEngine::dedupeAutoRows([['id' => 1] + $twin, ['id' => 2] + $twin])['rows']);
$twinTagged = count(TrenchCalcEngine::dedupeAutoRows([['id' => 1, 'notes' => $twin['notes'] . ' ' . TrenchCalcEngine::sourceTag(1, 2, 'AS')] + $twin,
    ['id' => 2, 'notes' => $twin['notes'] . ' ' . TrenchCalcEngine::sourceTag(1, 4, 'AS')] + $twin])['rows']);
$check($twinUntagged === 1 && $twinTagged === 2,
    'G4c review LOW 4: two 4.5 m asphalt segment rows — untagged = one (same geometry), tagged = two: a split row needs its tag (' . json_encode([$twinUntagged, $twinTagged]) . ')');
$def = RuleRegistry::canonicalDefinition('V-64') ?? [];
$check(count(array_filter($readerRows, static fn(array $r): bool => !TrenchCalcEngine::isPullRow($r))) === 6 && count($readerRows) === 7 && $unmatched === 0
    && count($open['questions']) === 6 && $open['mismatch'] === null
    && $done['questions'] === [] && $done['sum'] === 193.7 && $done['pull_cables'] === null && $done['diff'] === null && $done['mismatch'] === null
    && $done['pull_open'] === 'سحب 9.5 م لسه عدد كابلاته مش متحدد'
    && $done2['diff'] === 1.5 && $done2['pull_cables'] === 2 && is_string($done2['mismatch']) && str_contains($done2['mismatch'], 'الفرق المتبقي 1.5 م') && str_contains($done2['mismatch'], 'أمتار تمديد من غير حفر جديد (سحب 9.5 م × 2 كابل) 19 م')
    && !preg_match('/أقرب عدد|Σ/u', $done2['mismatch']) && !preg_match('/V-\d|R-G5|G5/u', $done2['mismatch'])
    && $one['mismatch'] === null && $one['diff'] === 0.0 && $pull136['mismatch'] === null && $pull136['diff'] === 0.0 && $pull136['pull_cables'] === 1
    && TrenchCalcEngine::cableCountSource($markRow) === 'mark' && $pullMark['mismatch'] === null && $pullMark['diff'] === 0.0 && $pullMark['pull_cables'] === 1
    && ($def['severity'] ?? '') === 'warning' && RuleRegistry::decidedBy('V-64')['decided_by'] === 'official' && in_array('V-64', Helpers::knownCodes(), true)
    && !str_contains(Helpers::plain('راجع [V-64]'), 'V-64'),
    'G5 V-64: the reader\'s 6 segment rows of #21772 ask → 6 questions (+ the pull row); answered as the package (3,3,3,2,2,1): 193.7 vs 214.2 with the pull open → no difference, «سحب 9.5 م لسه عدد كابلاته مش متحدد»; the pull answered 2 → a warning «الفرق 1.5 م» — the pull\'s count never guessed (review MEDIUM 5); the rule\'s rows (34 + 1 = 35; 252109136 33.5 + its pull 2.5 × 1 by the rule = 34) match, also with one row counted from its own mark (review LOW 2: k = 1 from the table\'s rule); V-64 warning / official / known (' . json_encode([$done, $done2, $one['diff'], $pullMark], JSON_UNESCAPED_UNICODE) . ')');

echo $fails === 0 ? "ALL B34 G5 CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
