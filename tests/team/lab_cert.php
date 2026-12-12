<?php
declare(strict_types=1);

/**
 * MI PRO — team suite «شهادة المختبر من صورة الصفحة» (scripts/lab_cert.py → LABGRID → OcrService::parseLabCertificatePdf).
 * docs/design_reading_batch_lab_matlist_2026-12-12.md §3-أ. Saved word lists (no OCR) but for LAB-17, which reads generated PDFs; no reference folder.
 * Standalone: php tests/team/lab_cert.php with MIPRO_DB_NAME=mipro_test_<x> (any other DB is refused). Writes nothing it
 * does not roll back. Prints PASS / FAIL lines; exit 1 on any failure.
 */

$root = dirname(__DIR__, 2);
$dbName = (string)getenv('MIPRO_DB_NAME');
if (!str_starts_with($dbName, 'mipro_test_')) {
    fwrite(STDERR, "ABORT: MIPRO_DB_NAME must be a mipro_test_* database, not '" . ($dbName !== '' ? $dbName : '?') . "'.\n");
    exit(2);
}
require_once $root . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqPreparationService;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\DrawingReader;
use MiPro\ExcelParserService;
use MiPro\OcrService;
use MiPro\PricingService;
use MiPro\RulesEngine;
use MiPro\SmartSuggestionEngine;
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

$ocr = new OcrService($pdo);
$prices = $ocr->labContractPrices();
$check(($prices['307010005'] ?? 0.0) === 102.0 && ($prices['307020001'] ?? 0.0) === 54.0 && ($prices['307040003'] ?? 0.0) === 314.0
    && count($prices) >= 16, 'LAB-1 labContractPrices: the 2021 unit prices of the 3070 tests from contract_items (' . count($prices) . ')');

// ---------------------------------------------------------------------------------------------------------------------
// The saved word lists: one certificate form (code · unit price · count · total per row, a blank row = the price only)
// ---------------------------------------------------------------------------------------------------------------------
$page = static function (array $rows, ?string $total, array $extra = []): array {
    $words = [];
    $y = 100.0;
    $put = static function (float $x, float $y, string $t) use (&$words): void {
        $words[] = [$x, $y, $x + 6.0 * strlen($t), $y + 9.0, $t];
    };
    foreach ($rows as $r) {
        [$code, $price] = $r;
        $put(500, $y, $code);
        $put(200, $y, $price);
        if (isset($r[2])) {
            $put(160, $y, $r[2]);
            $put(100, $y, $r[3]);
        }
        $y += 25;
    }
    if ($total !== null) {
        $put(100, $y + 25, $total);
    }
    return array_merge($words, $extra);
};
$form = [['307010005', '102.00', '2', '204.00'], ['307010001', '168.00'], ['307010002', '207.00'], ['307010003', '401.00'],
    ['307020001', '54.00', '1', '54.00'], ['307020003', '58.00'], ['307040001', '119.00', '1', '119.00'],
    ['307040002', '227.00', '1', '227.00'], ['307040003', '314.00', '1', '314.00']];

$python = DrawingReader::pythonPath();
$run = static function (array $pages) use ($root, $python, $prices): string {
    $file = (string)tempnam(sys_get_temp_dir(), 'mipro_labw');
    file_put_contents($file, json_encode(['pages' => array_map(static fn(array $p): array => [$p], $pages)]));
    $arg = implode(',', array_map(static fn($c, float $p): string => $c . '=' . $p, array_keys($prices), $prices));
    $cmd = escapeshellarg((string)$python) . ' -I -B ' . escapeshellarg($root . '/scripts/lab_cert.py') . ' --words '
        . escapeshellarg($file) . ' --prices ' . escapeshellarg($arg);
    $out = json_decode((string)shell_exec($cmd), true);
    @unlink($file);
    return is_array($out) && !empty($out['ok']) ? (string)$out['text'] : '';
};
$items = static fn(string $text): array => array_column($ocr->detectEntities($text)['items'], null, 'code');
$labContexts = static fn(array $list): array => array_values(array_filter(array_column($list, 'context'),
    static fn($c): bool => str_starts_with((string)$c, 'LAB_CERT:')));
$pageText = "--- PAGE 1 (OCR:winrt-ar+tesseract) ---\n307010005\n307010001\n307010002\n307020001\n204.00\n54.00\n918.00";
$reviewed = static function (string $block) use ($ocr, $pageText, $items, $labContexts): bool {
    $text = $pageText . "\n" . $block;
    $p = OcrService::parseLabCertificatePdf($text);
    $all = $items($text);
    $qtys = [];
    foreach (PricingService::LAB_CERTIFICATE_CODES as $c) {
        $qtys[] = $all['مختبر (شهادة PDF) ' . $c]['qty'] ?? null;
    }
    return $p['items'] === [] && !empty($p['review']) && array_unique($qtys) === ['راجع'] && $labContexts($all) === [];
};

// LAB-2 confirmed certificate
$block = $run([$page($form, '918.00')]);
$parsed = OcrService::parseLabCertificatePdf($pageText . "\n" . $block);
$got = array_filter($parsed['items']);
ksort($got);
$check(str_contains($block, 'LABGRID|confirmed|918.00') && $got === [307010005 => 2, 307020001 => 1, 307040001 => 1, 307040002 => 1, 307040003 => 1]
    && count($parsed['items']) === count(PricingService::LAB_CERTIFICATE_CODES) && $parsed['items']['307020003'] === 0
    && abs($parsed['total_sar'] - 918.0) < 0.001 && $parsed['review'] === false,
    'LAB-2 confirmed: printed total 918.00 = the sum of the proven rows → 2/1/1/1/1, every other test 0 (' . json_encode([$block, $got]) . ')');
$all = $items($pageText . "\n" . $block);
$check(($all['مختبر (شهادة PDF) 307010005']['context'] ?? '') === 'LAB_CERT: 307010005=2 GRID'
    && ($all['مختبر (شهادة PDF) 307010001']['qty'] ?? null) === '0' && count($labContexts($all)) === count(PricingService::LAB_CERTIFICATE_CODES),
    'LAB-2b detectEntities: the LAB_CERT items of a confirmed certificate (a blank test = 0)');

// LAB-3 total mismatch (a row lost: the printed total is larger than what was proven)
$lost = $form;
$lost[8] = ['307040003', '314.00'];
$block = $run([$page($lost, '918.00')]);
$check(str_contains($block, 'LABGRID|unconfirmed') && preg_match('/^LABGRID\|3070/m', $block) === 0 && $reviewed($block),
    'LAB-3 total mismatch: no row in the block, every lab test «راجع», no number (' . json_encode($block) . ')');

// LAB-4 missing total; a single proven row whose own total is the only «total» printed
$block = $run([$page($form, null)]);
$one = $run([$page([['307010005', '102.00', '2', '204.00'], ['307010001', '168.00'], ['307010002', '207.00']], null)]);
$oneOk = $run([$page([['307010005', '102.00', '2', '204.00'], ['307010001', '168.00'], ['307010002', '207.00']], '204.00')]);
$check(str_contains($block, 'LABGRID|unconfirmed') && $reviewed($block) && str_contains($one, 'LABGRID|unconfirmed') && $reviewed($one),
    'LAB-4 total missing: «راجع» (also with one proven row) (' . json_encode([$block, $one]) . ')');
$check(str_contains($oneOk, 'LABGRID|confirmed|204.00'), 'LAB-4b one proven row with the certificate total printed apart = confirmed');

// LAB-5 the approved statement carries the same codes: never read
$works = [[300, 500, 360, 509, '301010101'], [300, 525, 360, 534, '302010002'], [300, 550, 360, 559, '305020402']];
$block = $run([$page($form, '918.00', $works)]);
$check(str_contains($block, 'LABGRID|unconfirmed') && preg_match('/^LABGRID\|3070/m', $block) === 0,
    'LAB-5 a statement page (other contract work codes on it) gives no row (' . json_encode($block) . ')');
$both = $run([$page($form, '918.00'), $page($form, '918.00', $works)]);
$check(str_contains($both, 'LABGRID|confirmed|918.00'), 'LAB-5b a statement page beside the certificate is left out, the certificate is read');

// LAB-6 a block that does not add up is never taken, whatever it says
$bad = OcrService::LAB_GRID_HEADER . "\nLABGRID|confirmed|900.00\nLABGRID|307010005|2|102.00|204.00|5";
$check($reviewed($bad), 'LAB-6 rows that do not sum to the header total = «راجع»');

// LAB-7 who is read: a lab certificate document of a 2021 order only
$order = static fn(int $year): int => (int)$pdo->query('SELECT id FROM work_orders WHERE price_year = ' . $year . ' ORDER BY id LIMIT 1')->fetchColumn();
$o21 = $order(2021);
$o26 = $order(2026);
$calls = 0;
$reader = static function (string $file, array $p) use (&$calls): string {
    $calls++;
    return '';
};
$doc = static fn(int $wo, string $type): array => ['id' => 0, 'work_order_id' => $wo, 'doc_type' => $type, 'original_name' => 'x.pdf'];
$check($o21 > 0 && $o26 > 0, "LAB-7 the test database has a 2021 and a 2026 order (#{$o21}, #{$o26})");
$check($ocr->appendLabGrid($doc($o26, 'lab_cert'), 'x.pdf', $pageText, $reader) === $pageText && $calls === 0,
    'LAB-7a 2026 order: the reader never runs, the text is unchanged');
$check($ocr->appendLabGrid($doc($o21, 'sketch'), 'x.pdf', $pageText, $reader) === $pageText
    && $ocr->appendLabGrid($doc($o21, 'other'), 'x.pdf', $pageText, $reader) === $pageText && $calls === 0,
    'LAB-7b a document not typed «شهادة مختبر»: the reader never runs');
$failed = $ocr->appendLabGrid($doc($o21, 'lab_cert'), 'x.pdf', $pageText, $reader);
$check($calls === 1 && str_contains($failed, 'LABGRID|unconfirmed|not_read') && OcrService::parseLabCertificatePdf($failed)['items'] === [],
    'LAB-7c the reader fails / times out: «unconfirmed», nothing guessed from the text');
$again = $ocr->appendLabGrid($doc($o21, 'lab_cert'), 'x.pdf', $failed, static fn(): string => $run([$page($form, '918.00')]));
$check(substr_count($again, OcrService::LAB_GRID_HEADER) === 1 && str_contains($again, 'LABGRID|confirmed|918.00') && str_starts_with($again, $pageText),
    'LAB-7d a second reading replaces the old block');

// LAB-8 (coordinator 2026-12-12) a page-image count is never written by an unattended run (scripts/import_wo_folder.php)
$engine = new SmartSuggestionEngine($pdo, new CatalogRepository($pdo), new BoqRepository($pdo), new AuditLogger($pdo));
$orderRow = (array)(new WorkOrderRepository($pdo))->findById($o21);
$cardOf = static function (string $text) use ($engine, $orderRow, $ocr): ?array {
    $row = ['id' => 1, 'document_id' => 0, 'extracted_text' => $text,
        'extracted_items_json' => json_encode($ocr->detectEntities($text)['items'], JSON_UNESCAPED_UNICODE)];
    $cards = $engine->buildSuggestions($orderRow, [], [], [], [], [$row]);
    return array_column($cards, null, 'item_code')['307010005'] ?? null;
};
$gridCard = $cardOf($pageText . "\n" . $run([$page($form, '918.00')]));
$check($gridCard !== null && (float)$gridCard['quantity'] === 2.0 && !empty($gridCard['needs_confirm'])
    && BoqPreparationService::stageable([$gridCard], true) === [] && count(BoqPreparationService::stageable([$gridCard])) === 1,
    'LAB-8a a page-image count: kept as a suggestion in an unattended run, staged in the previewed run (' . json_encode($gridCard['quantity'] ?? null) . ')');
$textCard = $gridCard === null ? null : array_diff_key($gridCard, ['needs_confirm' => 1]);
$check($textCard !== null && count(BoqPreparationService::stageable([$textCard], true)) === 1,
    'LAB-8b a card from any other source is staged as before, attended or not');

// ---------------------------------------------------------------------------------------------------------------------
// LAB-9 the old text parser beside the block (coordinator): the block alone decides; without a block nothing changed
// ---------------------------------------------------------------------------------------------------------------------
$oldText = "--- PAGE 1 ---\n307010005\n307020001\n307040001\n10\n1020.00";
$head = OcrService::LAB_GRID_HEADER;
$gridOf = static function (array $counts) use ($head, $prices): string {
    $lines = [];
    $total = 0.0;
    foreach ($counts as $c => $q) {
        $lines[] = sprintf('LABGRID|%s|%d|%.2f|%.2f|5', $c, $q, $prices[$c], $q * $prices[$c]);
        $total += $q * $prices[$c];
    }
    return $head . "\n" . sprintf('LABGRID|confirmed|%.2f', $total) . "\n" . implode("\n", $lines);
};
$unread = $head . "\nLABGRID|unconfirmed|total_not_proven";
$old = OcrService::parseLabCertificatePdf($oldText);
$check(($old['items']['307010005'] ?? null) === 10 && !isset($old['review'])
    && ($items($oldText)['مختبر (شهادة PDF) 307010005']['context'] ?? '') === 'LAB_CERT: 307010005=10',
    'LAB-9a no block: the old text parser takes its count as before (10)');
$with = OcrService::parseLabCertificatePdf($oldText . "\n" . $gridOf(['307010005' => 2]));
$ctx = $labContexts($items($oldText . "\n" . $gridOf(['307010005' => 2])));
$check($with['items']['307010005'] === 2 && $with['items']['307020001'] === 0 && abs($with['total_sar'] - 204.0) < 0.001
    && in_array('LAB_CERT: 307010005=2 GRID', $ctx, true) && preg_grep('/=10\b/', $ctx) === [],
    'LAB-9b a confirmed block: only its count (2), the old parser\'s 10 is not used');
$check($reviewed($unread) && OcrService::parseLabCertificatePdf($oldText . "\n" . $unread)['items'] === []
    && $labContexts($items($oldText . "\n" . $unread)) === [],
    'LAB-9c an unconfirmed block: «راجع», the old count is not used');

// ---------------------------------------------------------------------------------------------------------------------
// LAB-10 M1: a larger total is seen whatever the OCR glued to it; a date is not an amount
// ---------------------------------------------------------------------------------------------------------------------
$extra = static fn(array $texts): array => array_map(static fn(string $t, int $i): array => [300 + 80 * $i, 600, 360 + 80 * $i, 609, $t], $texts, array_keys($texts));
$missed = [];
foreach ([['2,526.00SR'], ['SR2,526.00'], ['|2.526,00_'], ['2,526.00ريال'], ['2526.00S.R'], ['2,', '526.00SR'], ['2,526SR']] as $dress) {
    $b = $run([$page($form, '918.00', $extra($dress))]);
    if (!str_contains($b, 'LABGRID|unconfirmed')) {
        $missed[] = implode(' + ', $dress);
    }
}
$check($missed === [], 'LAB-10a M1: a larger amount with a suffix / dressing / cut in two = «راجع» (missed: ' . json_encode($missed, JSON_UNESCAPED_UNICODE) . ')');
$check(str_contains($run([$page($form, '918.00', $extra(['12.12.2026', '2026.12.05', '918.00SR', '0.65)']))]), 'LABGRID|confirmed|918.00'),
    'LAB-10b a date, the same total with a suffix, a width: still confirmed');
$check(str_contains($run([$page($form, '918.00', $extra(['l,ili-l', 'll,lll']))]), 'LABGRID|confirmed|918.00'),
    'LAB-10c a word of letters only (a hidden text layer) is not read as a larger amount');

// ---------------------------------------------------------------------------------------------------------------------
// LAB-11 H3: a second certificate page that does not prove itself makes the whole file «راجع»
// ---------------------------------------------------------------------------------------------------------------------
$first = $page([['307010005', '102.00', '2', '204.00'], ['307020001', '54.00', '1', '54.00'], ['307010001', '168.00']], '258.00');
$second = $page([['307040001', '119.00'], ['307040002', '227.00'], ['307040003', '314.00']], '3,300.00');
$check(str_contains($run([$first]), 'LABGRID|confirmed|258.00') && str_contains($run([$first, $second]), 'LABGRID|unconfirmed'),
    'LAB-11a H3: page 1 proven (258.00) + page 2 with asphalt codes, 3,300.00 and no count = unconfirmed');
$check(str_contains($run([$first, $page([['307040001', '119.00']], '3,300.00')]), 'LABGRID|unconfirmed')
    && str_contains($run([$first, [[500, 100, 560, 109, '307040001'], [100, 200, 160, 209, '3,300.00']]]), 'LABGRID|unconfirmed'),
    'LAB-11b H3: one lab code with an amount is enough to hold the file');

// ---------------------------------------------------------------------------------------------------------------------
// LAB-12 M2: a file with no certificate page gives no block — behaviour as before
// ---------------------------------------------------------------------------------------------------------------------
$sheet = [[100, 100, 160, 109, '5.62'], [200, 100, 260, 109, '98.50'], [300, 100, 340, 109, '2.315'], [100, 130, 170, 139, 'Density']];
$check($run([$sheet, $sheet]) === OcrService::LAB_GRID_NONE && str_contains($run([$page($form, '918.00'), $sheet]), 'LABGRID|confirmed|918.00'),
    'LAB-12a M2: test sheets = no block; beside a certificate they are left out');
$check(str_contains($run([[]]), 'LABGRID|unconfirmed|page_not_read'), 'LAB-12b a page no reader gave a word of = «راجع», never «not a certificate»');
$visualText = "--- PAGE 1 (OCR:winrt-ar+tesseract) ---\nمختبر\nالفحص البصري\nنتيجة الاختبار\nناجح";
$none = static fn(): string => OcrService::LAB_GRID_NONE;
$kept = $ocr->appendLabGrid($doc($o21, 'lab_cert'), 'x.pdf', $visualText, $none);
$check($kept === $visualText && ($items($kept)['مختبر (الفحص البصري — ص 1) 307020003']['context'] ?? '') === 'LAB_CERT: 307020003=1 VISUAL'
    && $ocr->appendLabGrid($doc($o21, 'lab_cert'), 'x.pdf', $visualText . "\n" . $unread, $none) === $visualText,
    'LAB-12c M2: the visual inspection keeps its 307020003 = 1; an earlier block is removed');
$check(str_contains($ocr->appendLabGrid($doc($o21, 'lab_cert'), 'x.pdf', $visualText, static function (): string {
    throw new RuntimeException('reader died (test)');
}), 'LABGRID|unconfirmed|not_read'), 'LAB-12d a reader that throws = «unconfirmed»');

// ---------------------------------------------------------------------------------------------------------------------
// LAB-13 H2: the newest reading of each document; agreeing certificates once; differing = «راجع»
// ---------------------------------------------------------------------------------------------------------------------
$row = static fn(int $id, int $docId, string $text): array => ['id' => $id, 'document_id' => $docId, 'extracted_text' => $text,
    'extracted_items_json' => json_encode($ocr->detectEntities($text)['items'], JSON_UNESCAPED_UNICODE)];
$two = $gridOf(['307010005' => 2, '307020001' => 1]);
$three = $gridOf(['307010005' => 3]);
$agree = OcrService::labCertificateState([$row(1, 5, $two), $row(2, 6, $two)]);
$differ = OcrService::labCertificateState([$row(1, 5, $two), $row(2, 6, $three)]);
$newest = OcrService::labCertificateState([$row(3, 5, $two), $row(1, 5, $three), $row(2, 6, $two)]);
$check($agree['state'] === 'confirmed' && array_filter($agree['items']) === [307010005 => 2, 307020001 => 1]
    && $differ['state'] === 'review' && $differ['items'] === [] && $newest['state'] === 'confirmed' && $newest['items']['307010005'] === 2,
    'LAB-13a H2: agree = taken once, differ on a code = «راجع», an older reading of a document is not counted');
$mixed = OcrService::labCertificateState([$row(1, 5, $unread), $row(2, 6, $two)]);
$check($mixed['state'] === 'review' && $mixed['items'] === []
    && OcrService::labCertificateState([$row(1, 5, $two), $row(2, 6, $unread)])['state'] === 'review'
    && OcrService::labCertificateState([$row(1, 5, $unread), $row(2, 6, $oldText)])['state'] === 'review'
    && OcrService::labCertificateState([$row(1, 5, $oldText), $row(2, 6, $visualText)])['state'] === 'none',
    'LAB-13b one «راجع» certificate holds the order, a proven one beside it too; text readings alone = none');

// ---------------------------------------------------------------------------------------------------------------------
// LAB-14 H1: «راجع» = no 3070 quantity from any source (S-05, S-04, the old text parser, the visual inspection)
// ---------------------------------------------------------------------------------------------------------------------
$oid = (int)$pdo->query("SELECT w.id FROM work_orders w WHERE w.price_year = 2021 AND w.wo_type <> '' AND w.status <> 'approved'
    AND NOT EXISTS (SELECT 1 FROM wo_boq_items b WHERE b.work_order_id = w.id) AND NOT EXISTS (SELECT 1 FROM wo_ocr_results r WHERE r.work_order_id = w.id)
    AND NOT EXISTS (SELECT 1 FROM wo_versions v WHERE v.work_order_id = w.id) AND NOT EXISTS (SELECT 1 FROM wo_qty_calc_rows q WHERE q.work_order_id = w.id)
    ORDER BY w.id LIMIT 1")->fetchColumn();
$check($oid > 0 && !WorkOrderRepository::lockedOrder($pdo, $oid), "LAB-14 the test database has an empty, open 2021 order (#{$oid})");
$o = (array)(new WorkOrderRepository($pdo))->findById($oid);
$rolledBack = static function (callable $fn) use ($pdo) {
    $pdo->beginTransaction();
    try {
        return $fn();
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
};
$labCards = static fn(array $cards): array => array_values(array_filter($cards,
    static fn(array $c): bool => in_array((string)$c['item_code'], PricingService::LAB_CERTIFICATE_CODES, true)));
$trench = [['street_layer' => 'إسفلتي رئيسي / فرعي', 'length_m' => 80.0]];
[$plain, $held, $differing, $proven] = $rolledBack(static function () use ($pdo, $engine, $o, $trench, $row, $oldText, $visualText, $unread, $two, $three): array {
    // S-04: a lab test as the first historical item of the order's type — switched on for this block (migration 092 leaves
    // it off), with a non-lab item beside it so that history is seen to run
    $pdo->exec("UPDATE rules SET is_active = 1 WHERE rule_id = 'S-04'");
    $pdo->prepare("INSERT INTO type_stats (wo_type, item_code, sample_orders, occurrences, frequency_pct, avg_qty) VALUES (:t, '304010102', 50, 999998, 100, 3)
        ON DUPLICATE KEY UPDATE sample_orders = 50, occurrences = 999998, frequency_pct = 100, avg_qty = 3")->execute([':t' => $o['wo_type']]);
    $pdo->prepare("INSERT INTO type_stats (wo_type, item_code, sample_orders, occurrences, frequency_pct, avg_qty) VALUES (:t, '307030001', 50, 999999, 100, 3)
        ON DUPLICATE KEY UPDATE sample_orders = 50, occurrences = 999999, frequency_pct = 100, avg_qty = 3")->execute([':t' => $o['wo_type']]);
    $others = [$row(1, 7, $oldText), $row(2, 8, $visualText)];
    $build = static fn(array $rows): array => $engine->buildSuggestions($o, [], [], [], $trench, $rows);
    return [$build($others), $build([$row(3, 9, $unread), ...$others]), $build([$row(3, 9, $two), $row(4, 10, $three), ...$others]),
        $build([$row(3, 9, $two), ...$others])];
});
$codesOf = static fn(array $cards): array => array_column($cards, 'item_code');
$histCodes = array_column(array_filter($plain, static fn(array $c): bool => $c['source_id'] === 'S-04'), 'item_code');
$check(in_array('307010005', $codesOf($plain), true) && in_array('304010102', $histCodes, true) && !in_array('307030001', $codesOf($plain), true),
    'LAB-14a control: with no certificate block the lab card of the trench is suggested as before; history runs and never proposes its lab item 307030001 (' . json_encode([$codesOf($labCards($plain)), array_values($histCodes)]) . ')');
$check($labCards($held) === [] && $labCards(BoqPreparationService::stageable($held)) === [],
    'LAB-14b H1: a «راجع» certificate = no lab card from any source, nothing lab stageable (' . json_encode($codesOf($labCards($held))) . ')');
$check($labCards($differing) === [], 'LAB-14c H2: two proven certificates that differ = no lab card');
$provenQty = array_column($labCards($proven), 'quantity', 'item_code');
ksort($provenQty);
$check(array_map('floatval', $provenQty) === [307010005 => 2.0, 307020001 => 1.0],
    'LAB-14d a proven certificate: only its counts, its blank = 0 for S-04 and the older readings too (' . json_encode($provenQty) . ')');

// LAB-15 H1: the scenario build and the quantity sheet write no lab line either
$boq = new BoqRepository($pdo);
$uid = (int)$pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
$addDoc = static function (string $type, ?int $parent, string $stored) use ($pdo, $oid, $uid): int {
    $pdo->prepare("INSERT INTO wo_documents (work_order_id, doc_type, original_name, stored_name, mime_type, parse_status, parent_doc_id, uploaded_by)
        VALUES (:w, :t, :n, :s, 'application/pdf', 'ocr_done', :p, :u)")->execute([':w' => $oid, ':t' => $type, ':n' => $stored, ':s' => $stored, ':p' => $parent, ':u' => $uid]);
    return (int)$pdo->lastInsertId();
};
$addReading = static function (int $docId, string $text) use ($pdo, $ocr, $oid): void {
    $ocr->saveSectionText($oid, $docId, 'test', $text, 80);
};
$labLines = static fn(): array => array_values(array_intersect(array_column($boq->listByOrder($oid), 'item_code'), PricingService::LAB_CERTIFICATE_CODES));
$catalog = new CatalogRepository($pdo);
$scenario = static fn(bool $review) => $rolledBack(static function () use ($review, $engine, $catalog, $boq, $pdo, $o, $uid, $addDoc, $addReading, $unread, $labLines): array {
    if ($review) {
        $addReading($addDoc('lab_cert', null, 'lab-test.pdf'), $unread);
    }
    $engine->applyScenarioPreset($o, 'lv_service_402', ['length_m' => '80', 'cables' => '1'], new TrenchCalcEngine($pdo, $catalog, $boq), $uid, 'admin');
    return $labLines();
});
$check($scenario(false) !== [] && $scenario(true) === [], 'LAB-15a the scenario build: lab lines without a certificate block, none with a «راجع» one');
$sheetSync = static fn(bool $review) => $rolledBack(static function () use ($review, $pdo, $catalog, $boq, $oid, $uid, $addDoc, $addReading, $unread, $labLines): array {
    if ($review) {
        $addReading($addDoc('lab_cert', null, 'lab-test.pdf'), $unread);
    }
    $d = $addDoc('qty_calc_excel', null, 'sheet-test.xlsx');
    $pdo->prepare("INSERT INTO wo_qty_calc_rows (work_order_id, document_id, item_code, description, calc_qty) VALUES (:w, :d, '307010005', 'lab', 4)")
        ->execute([':w' => $oid, ':d' => $d]);
    $res = (new ExcelParserService($pdo, $catalog, $boq))->syncQtyCalcToBoq($oid, $uid);
    return [$labLines(), array_column($res['comparison_only'] ?? [], 'item_code')];
});
$check($sheetSync(false) === [['307010005'], []] && $sheetSync(true) === [[], ['307010005']],
    'LAB-15b the quantity sheet: written without a certificate block; with a «راجع» one kept as a comparison only');

// LAB-16 L1: a certificate section is «راجع» before its file is read, so a missing file / a failure leaves no guess
$tmpUploads = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mipro_labup_' . bin2hex(random_bytes(4));
mkdir($tmpUploads . DIRECTORY_SEPARATOR . 'wo_' . $oid, 0700, true);
file_put_contents($tmpUploads . DIRECTORY_SEPARATOR . 'wo_' . $oid . DIRECTORY_SEPARATOR . 'here.pdf', 'x');
$wasDir = getenv('MIPRO_UPLOADS_DIR');
putenv('MIPRO_UPLOADS_DIR=' . $tmpUploads);
$repo = new DocumentRepository($pdo, $root);
putenv($wasDir === false ? 'MIPRO_UPLOADS_DIR' : 'MIPRO_UPLOADS_DIR=' . $wasDir);
$section = static fn(string $stored, ?Closure $reader) => $rolledBack(static function () use ($stored, $reader, $ocr, $oid, $repo, $addDoc, $addReading, $oldText): array {
    $child = $addDoc('lab_cert', $addDoc('other', null, 'bundle.pdf'), $stored);
    $addReading($child, $oldText);
    $done = $ocr->readLabSections($oid, $repo, [$child], $reader);
    return [$done === [$child], (string)$ocr->latestForDocument($oid, $child)['extracted_text']];
});
[$read, $text] = $section('gone.pdf', null);
$check(!$read && str_contains($text, 'LABGRID|unconfirmed|not_read') && OcrService::parseLabCertificatePdf($text)['items'] === [],
    'LAB-16a L1: the section file is missing = «راجع», the bundle text\'s 10 does not survive');
[$read, $text] = $section('here.pdf', static function (): string {
    throw new RuntimeException('reader died (test)');
});
$check($read && str_contains($text, 'LABGRID|unconfirmed|not_read'), 'LAB-16b L1: the reader fails = «راجع»');
[$read, $text] = $section('here.pdf', static fn(): string => $gridOf(['307010005' => 2]));
$check($read && OcrService::parseLabCertificatePdf($text)['items']['307010005'] === 2, 'LAB-16c a proven section is read');
[$read, $text] = $section('here.pdf', $none);
$check($read && $text === $oldText, 'LAB-16d a section that is no certificate keeps its text as it was (M2)');
@unlink($tmpUploads . DIRECTORY_SEPARATOR . 'wo_' . $oid . DIRECTORY_SEPARATOR . 'here.pdf');
@rmdir($tmpUploads . DIRECTORY_SEPARATOR . 'wo_' . $oid);
@rmdir($tmpUploads);

// ---------------------------------------------------------------------------------------------------------------------
// LAB-17 a blank page (the back of a two-sided scan) is not «unread»; an inked page no reader gets a word of is
// ---------------------------------------------------------------------------------------------------------------------
$pdfRun = static function (array $pages) use ($root, $python, $prices): string {
    $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mipro_labpdf_' . bin2hex(random_bytes(4));
    file_put_contents($base . '.json', json_encode($pages));
    file_put_contents($base . '.py', implode("\n", [
        'import json, sys, pymupdf as fitz',
        'doc = fitz.open()',
        'for words in json.load(open(sys.argv[1])):',
        '    page = doc.new_page()',
        "    if words == 'ink':",
        '        page.draw_rect(fitz.Rect(100, 100, 400, 300), color=(0, 0, 0), fill=(0, 0, 0))',
        '        continue',
        '    for x0, y0, x1, y1, t in words:',
        '        page.insert_text((x0, y1), t, fontsize=9)',
        'doc.save(sys.argv[2])',
    ]));
    shell_exec(escapeshellarg((string)$python) . ' -I -B ' . escapeshellarg($base . '.py') . ' ' . escapeshellarg($base . '.json')
        . ' ' . escapeshellarg($base . '.pdf'));
    $arg = implode(',', array_map(static fn($c, float $p): string => $c . '=' . $p, array_keys($prices), $prices));
    $out = json_decode((string)shell_exec(escapeshellarg((string)$python) . ' -I -B ' . escapeshellarg($root . '/scripts/lab_cert.py')
        . ' ' . escapeshellarg($base . '.pdf') . ' --prices ' . escapeshellarg($arg)), true);
    foreach (['.json', '.py', '.pdf'] as $ext) {
        @unlink($base . $ext);
    }
    return is_array($out) && !empty($out['ok']) ? (string)$out['text'] : '';
};
$two918 = $pdfRun([$page($form, '918.00'), []]);
$check(str_contains($two918, 'LABGRID|confirmed|918.00'), 'LAB-17a a certificate and a blank back page: still confirmed (' . json_encode($two918) . ')');
$check($pdfRun([[]]) === OcrService::LAB_GRID_NONE, 'LAB-17b a blank page alone = no block (the visual inspection keeps its behaviour)');
$inked = $pdfRun([$page($form, '918.00'), 'ink']);
$check(str_contains($inked, 'LABGRID|unconfirmed|page_not_read'), 'LAB-17c a page with ink that no reader got a word of = «راجع» (' . json_encode($inked) . ')');

// ---------------------------------------------------------------------------------------------------------------------
// LAB-18 a page not recognised as the form, with a row «count x lab unit price», holds the file
// ---------------------------------------------------------------------------------------------------------------------
$oneRow = [[100, 100, 140, 109, '204.00'], [160, 100, 166, 109, '2'], [200, 100, 240, 109, '102.00']];
$check(str_contains($run([$oneRow]), 'LABGRID|unconfirmed') && str_contains($run([$page($form, '918.00'), $oneRow]), 'LABGRID|unconfirmed'),
    'LAB-18a such a page alone or beside a proven certificate = «راجع»');
$check($run([array_merge($oneRow, $works)]) === OcrService::LAB_GRID_NONE && $run([$sheet]) === OcrService::LAB_GRID_NONE,
    'LAB-18b a statement page with such a row, and a test sheet, give no block');

// ---------------------------------------------------------------------------------------------------------------------
// LAB-19 the visual inspection: the certificate wins over it only when the certificate was read from the page image
// ---------------------------------------------------------------------------------------------------------------------
$ctxRow = static fn(int $id, string $context): array => ['id' => $id, 'document_id' => $id, 'extracted_text' => '',
    'extracted_items_json' => json_encode([['code' => 't', 'qty' => '0', 'context' => $context]], JSON_UNESCAPED_UNICODE)];
$soil = [['street_layer' => 'ترابي', 'length_m' => 80.0]];
$visualRow = $ctxRow(2, 'LAB_CERT: 307020003=1 VISUAL');
$cards = static fn(array $rows): array => array_column($engine->buildSuggestions($o, [], [], [], $soil, $rows), 'quantity', 'item_code');
[$textCards, $gridCards] = $rolledBack(static fn(): array => [$cards([$ctxRow(1, 'LAB_CERT: 307020003=0'), $visualRow]),
    $cards([$row(1, 5, $two), $visualRow])]);
$check((float)($textCards['307020003'] ?? 0) === 1.0, 'LAB-19a no page-image reading: the visual inspection as before (' . json_encode($textCards['307020003'] ?? null) . ')');
$check(!isset($gridCards['307020003']), 'LAB-19b a page-image certificate with the row blank: no 307020003 card');

// ---------------------------------------------------------------------------------------------------------------------
// LAB-20 the quantity sheet: no lab row under a certificate (proven or «راجع»), the lines already there stay
// ---------------------------------------------------------------------------------------------------------------------
$labRows = static fn(): array => array_values(array_map(static fn(array $b): array => [(int)$b['id'], (float)$b['quantity']],
    array_filter($boq->listByOrder($oid), static fn(array $b): bool => in_array($b['item_code'], PricingService::LAB_CERTIFICATE_CODES, true))));
$resync = static fn(?string $reading) => $rolledBack(static function () use ($reading, $pdo, $catalog, $boq, $oid, $uid, $addDoc, $addReading, $labRows): array {
    $d = $addDoc('qty_calc_excel', null, 'sheet-test.xlsx');
    $pdo->prepare("INSERT INTO wo_qty_calc_rows (work_order_id, document_id, item_code, description, calc_qty) VALUES (:w, :d, '307010005', 'lab', 4)")
        ->execute([':w' => $oid, ':d' => $d]);
    $xl = new ExcelParserService($pdo, $catalog, $boq);
    $xl->syncQtyCalcToBoq($oid, $uid);
    $before = $labRows();
    if ($reading !== null) {
        $addReading($addDoc('lab_cert', null, 'lab-test.pdf'), $reading);
    }
    $pdo->prepare('UPDATE wo_qty_calc_rows SET calc_qty = 7 WHERE work_order_id = :w')->execute([':w' => $oid]);
    $res = $xl->syncQtyCalcToBoq($oid, $uid);
    return [$before, $labRows(), array_column($res['comparison_only'] ?? [], 'item_code')];
});
[$before, $after] = $resync(null);
$check(count($before) === 1 && $before[0][1] === 4.0 && count($after) === 1 && $after[0][1] === 7.0, 'LAB-20a control: without a certificate the sheet replaces its line');
foreach (['«راجع»' => $unread, 'proven' => $gridOf(['307010005' => 2])] as $label => $reading) {
    [$before, $after, $cmp] = $resync($reading);
    $check(count($before) === 1 && $after === $before && $cmp === ['307010005'],
        "LAB-20b {$label} certificate: the existing lab line is kept as it was, the sheet's is a comparison only (" . json_encode([$before, $after, $cmp]) . ')');
}

// ---------------------------------------------------------------------------------------------------------------------
// LAB-21 the warnings: «راجع», and a lab line that differs from the proven count; nothing changed by them
// ---------------------------------------------------------------------------------------------------------------------
$line = static fn(string $code, float $q): array => ['item_code' => $code, 'quantity' => $q, 'description' => 'اختبار تجريبي'];
$warn = static fn(array $rows, array $lines): array => RulesEngine::labCertificateFindings($rows, $lines);
$check($warn([$row(1, 5, $oldText)], [$line('307010005', 4)]) === [] && $warn([$row(1, 5, $two)], [$line('307010005', 2), $line('307020001', 1)]) === [],
    'LAB-21a no page-image certificate, or lines equal to it: no warning');
$r0 = $warn([$row(1, 5, $unread)], []);
$r1 = $warn([$row(1, 5, $unread)], [$line('307010005', 4)]);
$check(array_column($r0, 'rule_code') === ['D-19A'] && !str_contains($r0[0]['message'], 'ما اتغيرتش') && str_contains($r1[0]['message'], 'ما اتغيرتش'),
    'LAB-21b «راجع»: the lab tests were not written; lines already there are said to be unchanged');
$diff = $warn([$row(1, 5, $two)], [$line('307010005', 4), $line('307040001', 1)]);
$msg = (string)($diff[0]['message'] ?? '');
$check(array_column($diff, 'rule_code') === ['D-19B'] && str_contains($msg, '(307010005): في بيان الأعمال 4، وفي شهادة المختبر 2')
    && str_contains($msg, '(307040001): في بيان الأعمال 1، وفي شهادة المختبر 0') && preg_match('/\b[A-Z]-\d/', $msg . $r1[0]['message']) === 0,
    'LAB-21c proven and different: item, BOQ quantity, certificate quantity, no rule code (' . $msg . ')');
$prep = new BoqPreparationService($pdo, new DocumentRepository($pdo, $root), new ExcelParserService($pdo, $catalog, $boq), $ocr,
    new TrenchCalcEngine($pdo, $catalog, $boq), $boq, new RulesEngine($pdo), new AuditLogger($pdo), $engine);
[$alerts, $stored] = $rolledBack(static function () use ($prep, $pdo, $oid, $uid, $addDoc, $addReading, $unread): array {
    $addReading($addDoc('lab_cert', null, 'lab-test.pdf'), $unread);
    $res = $prep->buildBoq($oid, $uid, 'admin', 0);
    $st = $pdo->prepare("SELECT severity FROM wo_warnings WHERE work_order_id = :w AND rule_code = 'D-19A'");
    $st->execute([':w' => $oid]);
    return [$res['lab_alerts'], $st->fetchAll(PDO::FETCH_COLUMN)];
});
$check(count($alerts) === 1 && str_contains($alerts[0], 'راجع') && $stored === ['warning'],
    'LAB-21d the preparation summary carries it and the review tab has it as a warning, not a blocker');

echo $fails === 0 ? "=== lab_cert: all PASS ===\n" : "=== lab_cert: {$fails} FAIL ===\n";
exit($fails === 0 ? 0 : 1);
