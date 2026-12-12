<?php
declare(strict_types=1);

/**
 * MI PRO — batch 34, the pull's cable count (coordinator 2026-12-11, design docs/design_G5_G6_cable_count_2026-12-11_ultra-side.md §3):
 * a scanned table that states a pull («سحب» — cable pulled in an existing duct, no excavation) while the rule R-G5 is
 * silent gives one row per pull segment (layer «سحب», out of every quantity: calc_excluded = 1, no BOQ item), each asking
 * «كام كابل اتسحب في المقطع ده؟»; the answer = source user (the same per-row question mechanism). V-64 counts the pull's
 * cable metres from the answers only; until then the pull is no difference and no warning — one plain information line
 * «سحب 9.5 م لسه عدد كابلاته مش متحدد». Never a default count.
 *  P1 the rows: #21772 (pull 9.5; its CP marks 6.0 + 0.1 + 2.0 + 0.5 = 8.6 ≠ 9.5) → one pull row of 9.5 m asking; CP marks
 *     that sum to the cell → one row per segment; the rule holding (252109136) → no pull row (the rule gives it 1); an MV
 *     drawing → none; a pull row never computes a quantity (accumulate), even included and answered
 *  P2 V-64 (pure): the trench rows answered, the pull open → no difference, no warning, the information line with the
 *     real metres; the rows alone above S → still the warning (a pull only adds); the pull answered k → |S − Σ − 9.5k|
 *  P3 (DB) addExtractedRows writes the pull row out of the calculation; the employee's answer → source user; V-64 on the
 *     order = «info» while the pull asks, a warning with the true difference once answered; V-44 does not count it; the
 *     excavation table names it plainly
 * Usage: MIPRO_DB_NAME=mipro_test_b34 php tests/team/b34_pull.php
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
use MiPro\HorusReviewImporter;
use MiPro\OcrService;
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
// #21772 page 9 as the drawing prints it (marks + table: tests/team/b34_golden.php reads the package file)
$marks = '25.5AS 2.5AS 25.7AS 4.5AS 2.0AS 3.0NG 0.2NG 1.0NG 2.0T 1.0T';
$cells = "{$H}\nABEXC|pull|9.5|ok\nABEXC|slab||blank\nABEXC|ceramic||blank\nABEXC|tiles|3|ok\nABEXC|col2|4.2|unassigned\nABEXC|asphalt|60.2|ok\nABEXT|300|14|172|186|calc-total\nABEXT|185|9.8|42.2|52|calc-extra\n";
$page = static fn(string $m): string => "--- PAGE 9 (OCR:winrt-ar+tesseract) ---\n300 SQMM\n{$m}\n{$cells}";
$t21772 = $page($marks . ' 6.0CP 0.1CP 2.0CP 0.5CP');
$read = static fn(string $t, string $type = '802', string $name = 'L.T-262003121.pdf'): array
    => OcrService::trenchRowsFromOcr(['extracted_text' => $t, 'original_name' => $name], $type, 0, null, true)['rows'];
$pullOf = static fn(array $rows): array => array_values(array_filter($rows, [TrenchCalcEngine::class, 'isPullRow']));

// P1
$rows = $read($t21772);
$p = $pullOf($rows);
$split = $pullOf($read($page($marks . ' 7.0CP 2.5CP')));
$t136 = "--- PAGE 9 (OCR:winrt-ar+tesseract) ---\n185 SQMM\n29.3AS 1.4NG 2.5CP\n{$H}\nABEXC|pull|2.5|ok\nABEXC|ceramic|0.8|ok\nABEXC|earth|1.4|ok\nABEXC|asphalt|29.3|ok\nABEXT|185|5|34|39|ok\n";
$p136 = $pullOf($read($t136, '402', 'L.T-252109136.pdf'));
$pMv = $pullOf($read("--- PAGE 10 (OCR:winrt-ar+tesseract) ---\n500 SQMM H.T\n285.0AS 420.0NG 3.0CP\n", '444', 'H.T-252017451.pdf'));
$answeredPull = ['id' => 99, 'lv_cables' => 2, 'calc_excluded' => 0] + ($p[0] ?? []);
$acc = TrenchCalcEngine::accumulate([$answeredPull], 2021);
$check(count($p) === 1 && (float)$p[0]['length_m'] === 9.5 && $p[0]['street_layer'] === OcrService::PULL_LAYER && (int)$p[0]['calc_excluded'] === 1
    && (int)$p[0]['lv_cables'] + (int)$p[0]['mv_cables'] === 0 && TrenchCalcEngine::cableQuestionOpen($p[0]) && TrenchCalcEngine::cableCountSource($p[0]) === 'question'
    && str_contains((string)$p[0]['notes'], OcrService::CABLE_QUESTION_MARK . OcrService::CABLE_QUESTION_PULL) && str_contains((string)$p[0]['notes'], '(CP)')
    && count(array_filter($rows, static fn(array $r): bool => !TrenchCalcEngine::isPullRow($r))) === 10
    && array_map(static fn(array $r): float => (float)$r['length_m'], $split) === [7.0, 2.5] && str_contains((string)$split[0]['notes'], '7.0CP')
    && $p136 === [] && $pMv === [] && $acc === [],
    'P1 #21772 → one pull row 9.5 m (CP marks 8.6 ≠ 9.5), «سحب», out of the calculation, asking «كام كابل اتسحب في المقطع ده؟»; CP marks 7 + 2.5 = 9.5 → two rows; the rule holding (252109136) / an MV drawing → none; an answered, included pull row computes nothing ('
    . json_encode([array_map(static fn(array $r): array => [$r['street_layer'], $r['length_m'], $r['calc_excluded'] ?? null], $p), array_column($split, 'length_m'), count($p136), count($pMv), array_keys($acc)], JSON_UNESCAPED_UNICODE) . ')');

// P2 (pure): the six segments of the approved key (51.2 / 4.5 / 4.5 AS, 4.2 NG, 2 / 1 T: 3 3 2 3 2 1 = 193.7) answered
$table = [OcrService::scannedLengthTable($t21772)];
$tag = 0;
$row = static function (string $layer, float $len, int $lv) use (&$tag): array {
    $tag++;
    return ['id' => $tag, 'street_layer' => $layer, 'length_m' => $len, 'lv_cables' => $lv, 'mv_cables' => 0, 'calc_excluded' => 0,
        'notes' => 'مستخرج آلياً من الكروكي — منخفض ' . $lv . ' كابل ' . TrenchCalcEngine::CABLE_ANSWER_MARK . ' ' . TrenchCalcEngine::sourceTag(1, $tag, 'X')];
};
$trenchRows = [$row('إسفلتي مصان', 51.2, 3), $row('إسفلتي رئيسي / فرعي', 4.5, 3), $row('ترابي', 4.2, 3), $row('إسفلتي رئيسي / فرعي', 4.5, 2), $row('بلاط', 2.0, 2), $row('بلاط', 1.0, 1)];
$pullRow = static fn(int $k): array => ['id' => 50, 'lv_cables' => $k, 'mv_cables' => 0,
    'notes' => ($k > 0 ? TrenchCalcEngine::cableAnsweredNote((string)$p[0]['notes']) : (string)$p[0]['notes']) . ' ' . TrenchCalcEngine::sourceTag(1, 50, 'CP')] + $p[0];
$open = RulesEngine::cableCountCheck($table, array_merge($trenchRows, [$pullRow(0)]));
$over = RulesEngine::cableCountCheck($table, array_merge(array_map(static fn(array $r): array => ['lv_cables' => 4] + $r, $trenchRows), [$pullRow(0)]));
$byK = [];
foreach ([1, 2, 3] as $k) {
    $c = RulesEngine::cableCountCheck($table, array_merge($trenchRows, [$pullRow($k)]));
    $byK[$k] = [$c['diff'], $c['pull_m'], $c['pull_cables'], $c['pull_open'], $c['mismatch']];
}
$check($open['questions'] === [] && $open['mismatch'] === null && $open['diff'] === null && $open['sum'] === 193.7 && $open['s'] === 214.2
    && $open['pull_open'] === 'سحب 9.5 م لسه عدد كابلاته مش متحدد'
    && is_string($over['mismatch']) && str_contains($over['mismatch'], 'أكتر بـ') && $over['pull_open'] !== null
    && $byK[1][0] === 11.0 && $byK[2][0] === 1.5 && $byK[3][0] === 8.0 && $byK[2][1] === 19.0 && $byK[2][2] === 2 && $byK[2][3] === null
    && is_string($byK[2][4]) && str_contains($byK[2][4], 'الفرق المتبقي 1.5 م') && str_contains($byK[2][4], '+ أمتار تمديد من غير حفر جديد (سحب 9.5 م × 2 كابل) 19 م = 212.7 م')
    && !str_contains($byK[2][4], 'ماسورة قايمة'),
    'P2 V-64 #21772 (key 193.7, S 214.2): the pull open → no difference / no warning, the line «سحب 9.5 م لسه عدد كابلاته مش متحدد»; rows alone above S → the warning; pull answered 1 / 2 / 3 → 11 / 1.5 / 8 m — the key states no pull count, so the true difference is shown (' . json_encode([$open, $byK], JSON_UNESCAPED_UNICODE) . ')');

// P3 (DB)
$woc = new WorkOrderRepository($pdo);
$trench = new TrenchCalcEngine($pdo, new CatalogRepository($pdo), new BoqRepository($pdo));
$admin = (int)$pdo->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn();
$clean = static function () use ($pdo): void {
    $ids = array_map('intval', $pdo->query("SELECT id FROM work_orders WHERE wo_number = '2026555741'")->fetchAll(PDO::FETCH_COLUMN));
    if ($ids !== []) {
        $in = implode(',', $ids);
        foreach (['wo_boq_items', 'wo_boq_items_archive', 'wo_trench_rows', 'wo_trench_rows_archive', 'wo_ocr_results', 'wo_documents', 'wo_warnings', 'wo_decisions', 'wo_versions', 'wo_financial_lifecycle'] as $t) {
            $pdo->exec("DELETE FROM {$t} WHERE work_order_id IN ({$in})");
        }
        $pdo->exec("DELETE FROM work_orders WHERE id IN ({$in})");
    }
};
$clean();
$res = [];
try {
    $wo = $woc->create(['wo_number' => '2026555741', 'wo_type' => '802', 'contract_no' => '4400023690', 'location' => 'اختبار B34 سحب'], $admin);
    $pdo->prepare("INSERT INTO wo_documents (work_order_id, doc_type, original_name, stored_name, mime_type, file_size, parse_status, uploaded_by) VALUES (:wo, 'sketch', 'sk.pdf', 'b34_pull.pdf', 'application/pdf', 1, 'ocr_done', :u)")
        ->execute([':wo' => $wo, ':u' => $admin]);
    $doc = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO wo_ocr_results (work_order_id, document_id, engine, extracted_text, extracted_items_json, confidence) VALUES (:wo, :d, 'test', :t, '[]', 80)")
        ->execute([':wo' => $wo, ':d' => $doc, ':t' => $t21772]);
    $trench->addExtractedRows($wo, $rows, $doc);
    $stored = $trench->listTrenchRows($wo);
    $sp = $pullOf($stored)[0] ?? null;
    $res['stored'] = [count($stored), $sp['calc_excluded'] ?? null, $sp['street_layer'] ?? null];
    // every trench row answered 3 (the test's answers: Σ = 3 × 67.4 = 202.2 ≤ S 214.2 — the pull can close the rest)
    $ids = array_map(static fn(array $r): int => (int)$r['id'], array_filter($stored, static fn(array $r): bool => !TrenchCalcEngine::isPullRow($r)));
    $trench->editTrenchRows($wo, $ids, ['lv_cables' => '3']);
    $v64 = static fn(): array => array_values(array_filter((array)((new RulesEngine($pdo))->evaluate($wo)['items'] ?? []), static fn($x): bool => is_array($x) && ($x['rule_code'] ?? '') === 'V-64'));
    $res['open'] = $v64();
    $res['v44'] = RulesEngine::importedTrenchReviewIssues($trench->listTrenchRows($wo));
    $res['why'] = HorusReviewImporter::excludedReason($sp ?? []);
    $trench->editTrenchRows($wo, [(int)($sp['id'] ?? 0)], ['lv_cables' => '1']);
    $after = $pullOf($trench->listTrenchRows($wo))[0] ?? [];
    $res['src'] = [TrenchCalcEngine::cableCountSource($after), (int)($after['calc_excluded'] ?? -1), (int)($after['lv_cables'] ?? -1)];
    $res['done'] = $v64();
} catch (Throwable $e) {
    $res['error'] = $e->getMessage();
}
$clean();
$o = $res['open'][0] ?? [];
$d = $res['done'][0] ?? [];
$check(!isset($res['error']) && ($res['stored'] ?? null) === [11, 1, OcrService::PULL_LAYER]
    && count($res['open'] ?? []) === 1 && ($o['severity'] ?? '') === 'info' && str_contains((string)($o['message'] ?? ''), 'سحب 9.5 م لسه عدد كابلاته مش متحدد')
    && !str_contains((string)($o['message'] ?? ''), 'الفرق') && ($res['v44'] ?? null) === [] && str_contains((string)($res['why'] ?? ''), 'سحب')
    && ($res['src'] ?? null) === ['user', 1, 1]
    && count($res['done'] ?? []) === 1 && ($d['severity'] ?? '') === 'warning' && str_contains((string)($d['message'] ?? ''), 'الفرق المتبقي 2.5 م'),
    'P3 (DB) the pull row stored out of the calculation; all trench rows answered, the pull open → V-64 «info» «سحب 9.5 م لسه عدد كابلاته مش متحدد», no difference; V-44 silent; the table says why; the pull answered 1 → source user, still out; V-64 warning with the true difference (214.2 − 202.2 − 9.5 = 2.5 m) (' . json_encode($res, JSON_UNESCAPED_UNICODE) . ')');

echo $fails === 0 ? "ALL B34 PULL CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
