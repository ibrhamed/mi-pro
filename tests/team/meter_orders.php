<?php
declare(strict_types=1);

/**
 * MI PRO — team suite «أوامر العدادات» (docs/design_meter_orders_2026-12-13.md, batch 38):
 *   the office material list of a digital PDF is read by word positions (both unit shapes; a wrong difference is «غير مقروء»;
 *   S/N gaps accepted; the SEC form as before); the 2026 meter box cards by box type and executed meters (a question when
 *   they do not decide it); earthing = the sum of the boxes; the wall duct comes with the box cards; no GIS card on 801;
 *   2021 as before; nothing is staged by itself.
 * Synthetic PDFs only (made here in temp; no reference folder, no package file). Needs a Python with PyMuPDF.
 * Standalone: php tests/team/meter_orders.php with MIPRO_DB_NAME=mipro_test_<x> (any other DB is refused). Every write is
 * rolled back; its own temp files are removed. PASS / FAIL lines; exit 1 on any failure.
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
use MiPro\IntakeService;
use MiPro\OcrService;
use MiPro\PackageMaterialList;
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
$j = static fn(mixed $v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE);

$python = DrawingReader::pythonPath();
$check($python !== null, 'MO-0 a Python with PyMuPDF');
if ($python === null) {
    exit(1);
}

// ----------------------------------------------------------------------------------------------- synthetic PDFs
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mipro_mo_' . bin2hex(random_bytes(4));
mkdir($tmp . DIRECTORY_SEPARATOR . 'up', 0700, true);
file_put_contents($tmp . DIRECTORY_SEPARATOR . 'gen.py', implode("\n", [
    'import json, sys, pymupdf as fitz',
    'font = fitz.Font(fontfile=r"C:/Windows/Fonts/arial.ttf")',
    'doc = fitz.open()',
    'page = doc.new_page(width=792, height=612)',
    'for x, y, t in json.load(open(sys.argv[1], encoding="utf-8")):',
    '    tw = fitz.TextWriter(page.rect)',
    '    tw.append((x, y), t, font=font, fontsize=6, right_to_left=any("\u0600" <= c <= "\u06ff" for c in t))',
    '    tw.write_text(page)',
    'if len(sys.argv) > 3: doc.new_page(width=792, height=612)  # a second page with no text',
    'doc.save(sys.argv[2])',
]));
$made = 0;
$pdfOf = static function (array $words, bool $blankPage = false) use ($tmp, $python, &$made): string {
    $made++;
    $json = $tmp . DIRECTORY_SEPARATOR . "p{$made}.json";
    $out = $tmp . DIRECTORY_SEPARATOR . "p{$made}.pdf";
    file_put_contents($json, json_encode($words, JSON_UNESCAPED_UNICODE));
    shell_exec(escapeshellarg((string)$python) . ' -I -B ' . escapeshellarg($tmp . DIRECTORY_SEPARATOR . 'gen.py') . ' '
        . escapeshellarg($json) . ' ' . escapeshellarg($out) . ($blankPage ? ' blank' : ''));
    return $out;
};
// the office form: rows of [sn, code, group, planned, actual, difference, description]; $arabic = the «(EA) قطعة» unit cell
$officeWords = static function (array $rows, bool $arabic): array {
    $w = [[360, 178, '(Material'], [392, 178, 'List)']];
    foreach ([[40, 'الفارق'], [90, 'المنفذة'], [120, 'الكمية'], [150, 'المخططة'], [180, 'الكمية'], [222, 'الوحدة'], [668, 'المادة'], [690, 'كود'], [743, 'م']] as [$x, $t]) {
        $w[] = [$x, 195, $t];
    }
    $w[] = [576, 203, 'المجموعة'];
    $w[] = [612, 203, 'كود'];
    foreach ([[218, 'UNIT'], [370, 'DESCRIPTION'], [662, 'ITEM'], [688, 'NO.'], [737, 'S/N']] as [$x, $t]) {
        $w[] = [$x, 209, $t];
    }
    foreach ($rows as $i => [$sn, $code, $group, $planned, $actual, $diff, $desc]) {
        $y = 228 + 16 * $i;
        array_push($w, [46, $y, $diff], [104, $y, $actual], [166, $y, $planned], [292, $y, $desc], [563, $y, $group], [659, $y, $code], [741, $y, $sn]);
        if ($arabic) {
            array_push($w, [206, $y, '(EA)'], [232, $y, 'قطعة']);
        } else {
            $w[] = [217, $y, 'EA'];
        }
    }
    return $w;
};
$readPdf = static function (string $pdf) use ($root, $python): string {
    $out = (string)shell_exec(escapeshellarg((string)$python) . ' -I -B ' . escapeshellarg($root . '/scripts/extract_pdf.py') . ' ' . escapeshellarg($pdf));
    return (string)(json_decode($out, true)['text'] ?? '');
};
$ocrOf = static fn(string $text): array => [['id' => 1, 'document_id' => 1, 'original_name' => 'list.pdf', 'extracted_text' => $text]];

$single = ['8421025', '1030101001', 'METERBOX,SINGLE,CUSTOMER,STL,BEIGE'];
$double = ['8421031', '1030101002', 'METERBOX,DOUBLE,CUSTOMER,STL,BEIGE'];
$meter = ['8402208', '1030201001', 'METER,DIG,WC,133/230/400V,10(100)A'];
$row = static fn(int $sn, array $m, int $planned, int $actual, ?string $diff = null): array
    => [(string)$sn, $m[0], $m[1], (string)$planned, (string)$actual, $diff ?? ($actual > $planned ? '+' : '') . ($actual - $planned), $m[2]];

// ----------------------------------------------------------------------------------------------- the reader
$sheet = [$row(1, $single, 1, 1), $row(2, $double, 1, 1), $row(5, $meter, 4, 3),
    $row(6, ['8111101', '1040101001', 'COND,BR,CU,35SQMM,7STR,SOFT DRWN'], 2, 4, '+9')];
foreach (['EA' => false, '(EA) قطعة' => true] as $label => $arabic) {
    $text = $readPdf($pdfOf($officeWords($sheet, $arabic)));
    $list = PackageMaterialList::fromOcrResults($ocrOf($text));
    $got = array_map(static fn(array $r): array => [$r['actual'], $r['planned'], $r['unit'], $r['group']], $list['rows']);
    $check($list['found'] && $got === [8421025 => [1.0, 1.0, 'EA', '1030101001'], 8421031 => [1.0, 1.0, 'EA', '1030101002'], 8402208 => [3.0, 4.0, 'EA', '1030201001']]
        && $list['rows'][8421025]['desc'] === $single[2] && $list['partial'] === [],
        "MO-1 the office list with the unit «{$label}» is read; the S/N gap 2 → 5 is accepted (" . $j($got) . ')');
    $check(!isset($list['rows'][8111101]) && array_keys($list['unread']) === [8111101] && $list['unread'][8111101]['why'] === 'check',
        "MO-2 «{$label}»: a row whose actual − planned is not the difference is «غير مقروء», never a figure");
}
$holes = PackageMaterialList::parse("--- PAGE 1 ---\n(Material List)\n" . PackageMaterialList::ROWS_HEADER . "\n"
    . "MLROW|1|8421025|1030101001|(EA) ﻗﻄﻌﺔ|1|?|0|METERBOX\nMLROW|2|?|1030101002|EA|1|1|0|METERBOX\nMLROW|?|8421031|1030101002|ﻗﻄﻌﺔ|1|1|0|METERBOX");
$check($holes['rows'] === [] && array_column($holes['unread'], 'why') === ['actual', 'check'] && $holes['partial'] === [1] && $holes['unread'][1]['unit'] === 'EA',
    'MO-3 a cell not read = the row is «غير مقروء»; a code not read = the page is partial; Arabic presentation forms are read (' . $j($holes['unread']) . ')');
$secWords = array_merge($officeWords([$row(1, $single, 1, 1)], false), [[300, 160, 'Material List'], [90, 185, 'Actual Quantity'], [150, 185, 'Planned Quantity']]);
$check(!str_contains($readPdf($pdfOf($secWords)), PackageMaterialList::ROWS_HEADER), 'MO-4 a page with «Actual Quantity» (the SEC form) gets no positional block');
$sec = PackageMaterialList::parse("--- PAGE 5 ---\nMaterial List\nActual Quantity\nPlanned Quantity\n90\n95\nM\n1010101007\n8111007\n1\n");
$check(count($sec['rows']) === 1 && $sec['rows'][0]['actual'] === 90.0 && $sec['rows'][0]['planned'] === 95.0 && $sec['unread'] === [],
    'MO-4b the SEC form is read as before');

// ----------------------------------------------------------------------------------------------- box type and box plan
$types = array_map(static fn(array $d): ?string => SmartSuggestionEngine::meterBoxType($d), [
    ['METERBOX,SINGLE,CUSTOMER,STL,BEIGE'], ['BOX,M,1 CUST UP TO 150A,380V,OTDR'], ['BOX METER,1 ,DIR,UPTO 160A,O/D'],
    ['METERBOX,DOUBLE,CUSTOMER,STL,BEIGE'], ['BOX METER,2 CUST,DIR,UPTO 160A,O/D'], ['BOX,M,4 CUST UP TO 160A EACH,380V,OTDR'],
    ['BOX,M,1 CUST,OTDR,CT,380V VOLT,200A A'], ['BOX,M,1 CUST,OD,RMT,380V VOLT', 'BOX METER,1 CUST,CT,REMOT ,O/D'], ['METER BOX']]);
$check($types === ['one', 'one', 'one', 'two', 'two', 'four', 'ct', 'ct', null], 'MO-5 the box type from the official description, CT first (' . $j($types) . ')');
$plans = [
    [['one' => 1, 'two' => 1], 3.0, ['501010001' => 1, '501010003' => 1], []],
    [['one' => 2], 2.0, ['501010001' => 2], []],
    [['one' => 1, 'two' => 5], 11.0, ['501010001' => 1, '501010003' => 5], []],
    [['two' => 2], 2.0, [], ['501010001', '501010003']],
    [['one' => 1, 'two' => 1], 2.0, [], ['501010001', '501010003']],
    [['four' => 1], 1.0, [], ['501010001', '501010005']],
    [['ct' => 1, 'two' => 1], 2.0, ['501010002' => 1], ['501010001', '501010003']],
    [['four' => 1], 4.0, ['501010005' => 1], []],
    [['four' => 1], 3.0, ['501010004' => 1], []],
    [['four' => 1], 2.0, [], ['501010005']],
    [['four' => 2], 3.0, [], ['501010005']],
    [['two' => 2], 3.0, [], ['501010003']],
    [['two' => 1], null, [], ['501010003']],
    [['unknown' => 1], 1.0, [], ['501010001']],
    [['ct' => 2], null, ['501010002' => 2], []],
    [['ct' => 1, 'one' => 1], 2.0, ['501010002' => 1, '501010001' => 1], []],
    [['ct' => 1, 'two' => 1], null, ['501010002' => 1], ['501010003']],
];
$bad = [];
foreach ($plans as $i => [$boxes, $meters, $items, $ask]) {
    $p = SmartSuggestionEngine::meterBoxPlan($boxes, $meters);
    if ($p['items'] != $items || $p['ask'] !== $ask) {
        $bad[$i] = $p;
    }
}
$check($bad === [], 'MO-6 the box items by boxes and meters, a question when they do not decide it (' . $j($bad) . ')');

// ----------------------------------------------------------------------------------------------- services and orders
putenv('MIPRO_UPLOADS_DIR=' . $tmp . DIRECTORY_SEPARATOR . 'up');
$docs = new DocumentRepository($pdo, $root);
$cat = new CatalogRepository($pdo);
$boq = new BoqRepository($pdo);
$audit = new AuditLogger($pdo);
$xl = new ExcelParserService($pdo, $cat, $boq);
$ocr = new OcrService($pdo);
$engine = new SmartSuggestionEngine($pdo, $cat, $boq, $audit);
$prep = new BoqPreparationService($pdo, $docs, $xl, $ocr, new TrenchCalcEngine($pdo, $cat, $boq), $boq, new RulesEngine($pdo), $audit, $engine);
$woRepo = new WorkOrderRepository($pdo);
$intake = new IntakeService($pdo, $root, $woRepo, $docs, $xl, $ocr, $prep);
$admin = (int)$pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
$emptyOrder = static function (int $year) use ($pdo): int {
    $st = $pdo->prepare("SELECT w.id FROM work_orders w WHERE w.price_year = ? AND w.status <> 'approved' AND w.deleted_at IS NULL
        AND NOT EXISTS (SELECT 1 FROM wo_boq_items b WHERE b.work_order_id = w.id) AND NOT EXISTS (SELECT 1 FROM wo_ocr_results r WHERE r.work_order_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM wo_materials m WHERE m.work_order_id = w.id) AND NOT EXISTS (SELECT 1 FROM wo_documents d WHERE d.work_order_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM wo_trench_rows t WHERE t.work_order_id = w.id) AND NOT EXISTS (SELECT 1 FROM wo_site_answers a WHERE a.work_order_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM wo_suggestion_feedback s WHERE s.work_order_id = w.id) ORDER BY w.id LIMIT 1");
    $st->execute([$year]);
    $id = (int)$st->fetchColumn();
    if ($id === 0) {
        throw new RuntimeException("no empty open order of {$year}");
    }
    return $id;
};
$boqCount = static fn(): string => (string)$pdo->query('SELECT COUNT(*) FROM wo_boq_items')->fetchColumn();
$count0 = $boqCount();

$pdo->beginTransaction();
try {
    $wo26 = $emptyOrder(2026);
    $wo21 = $emptyOrder(2021);
    $order = static fn(int $id, string $type): array => ['wo_type' => $type] + (array)$woRepo->findById($id);
    $cardsOf = static function (array $o, array $materials = [], string $text = '', array $boqItems = [], array $moreOcr = []) use ($engine, $ocrOf): array {
        $out = [];
        foreach ($engine->buildSuggestions($o, $boqItems, $materials, [], [], array_merge($moreOcr, $text === '' ? [] : $ocrOf($text))) as $c) {
            $out[(string)$c['item_code']] = $c;
        }
        return $out;
    };
    // code => quantity of the meter-order cards («?» = a card without a quantity)
    $meterCards = static function (array $cards): array {
        $out = [];
        foreach (['501010001', '501010002', '501010003', '501010004', '501010005', '507000001', '505020002', '102000003'] as $code) {
            if (isset($cards[$code])) {
                $out[$code] = empty($cards[$code]['quantity_blank']) ? (float)$cards[$code]['quantity'] : '?';
            }
        }
        return $out;
    };
    $listText = static function (array $rows): string {
        $lines = ['PDF_PAGES: 1', '--- PAGE 1 ---', '(Material List)', PackageMaterialList::ROWS_HEADER];
        foreach ($rows as [$sn, $code, $group, $planned, $actual, $diff, $desc]) {
            $lines[] = "MLROW|{$sn}|{$code}|{$group}|EA|{$planned}|{$actual}|{$diff}|{$desc}";
        }
        return implode("\n", $lines);
    };
    $four = ['8421003', '1030101003', 'BOX METER,4 CUST,DIR,UPTO 160A,O/D'];
    $ssSingle = ['8421027', '1030101001', 'METERBOX,SINGLE,CUSTOMER,SSTL,BEIGE'];
    $ct = ['8421005', '1030101004', 'BOX METER,1 CUST,CT,200/250A,O/D'];
    $o801 = $order($wo26, '801');

    $cases = [
        'MO-7 one single + one double box, 3 meters' => [[$row(1, $single, 1, 1), $row(2, $double, 1, 1), $row(3, $meter, 3, 3)],
            ['501010001' => 1.0, '501010003' => 1.0, '507000001' => 2.0, '505020002' => 2.0]],
        'MO-8 two double boxes with 2 meters: the item is asked, the earthing and the pipe count both boxes' => [[$row(1, $double, 2, 2), $row(2, $meter, 2, 2)],
            ['501010001' => '?', '501010003' => '?', '507000001' => 2.0, '505020002' => 2.0]],
        'MO-9 one four-meter box, 4 meters' => [[$row(1, $four, 1, 1), $row(2, $meter, 4, 4)], ['501010005' => 1.0, '507000001' => 1.0, '505020002' => 1.0]],
        'MO-10 one four-meter box holding 3 meters' => [[$row(1, $four, 1, 1), $row(2, $meter, 3, 3)], ['501010004' => 1.0, '507000001' => 1.0, '505020002' => 1.0]],
        'MO-11 two materials of one item are summed' => [[$row(1, $single, 1, 1), $row(2, $ssSingle, 1, 1), $row(3, $meter, 2, 2)],
            ['501010001' => 2.0, '507000001' => 2.0, '505020002' => 2.0]],
        'MO-12 a CT box by count' => [[$row(1, $ct, 1, 1), $row(2, $single, 1, 1), $row(3, $meter, 2, 2)],
            ['501010001' => 1.0, '501010002' => 1.0, '507000001' => 2.0, '505020002' => 2.0]],
        'MO-13 two doubles with 3 meters: no box quantity, a question' => [[$row(1, $double, 2, 2), $row(2, $meter, 3, 3)],
            ['501010003' => '?', '507000001' => 2.0]],
        'MO-14 a box row not read: boxes and earthing are asked, nothing partial' => [[$row(1, $single, 1, 1), $row(2, $double, 1, 1, '+5'), $row(3, $meter, 3, 3)],
            ['501010001' => '?', '501010003' => '?', '507000001' => '?']],
        'MO-15 only an unread CT box: asked' => [[$row(1, $ct, 1, 1, '+5')], ['501010002' => '?', '507000001' => '?']],
        'MO-16 meters not read: the boxes are asked, the earthing stays' => [[$row(1, $single, 1, 1), $row(2, $meter, 1, 1, '+5')],
            ['501010001' => '?', '507000001' => 1.0]],
    ];
    foreach ($cases as $label => [$rows, $expect]) {
        $cards = $cardsOf($o801, [], $listText($rows));
        $got = $meterCards($cards);
        ksort($got);
        ksort($expect);
        $staged = array_intersect(array_column(BoqPreparationService::stageable(array_values($cards), true), 'item_code'), array_keys($expect));
        $check($got === $expect && $staged === [], "{$label} (" . $j($got) . ($staged !== [] ? ' staged ' . $j($staged) : '') . ')');
    }
    $mats = static fn(string $desc, float $net, string $code = '9999999'): array => [['material_code' => $code, 'description' => $desc, 'net_qty' => $net, 'disbursed_qty' => $net]];
    $planned = $meterCards($cardsOf($o801, [['material_code' => '8421025', 'description' => $single[2], 'planned_qty' => 1, 'disbursed_qty' => 0, 'net_qty' => 0],
        ['material_code' => '8402208', 'description' => $meter[2], 'planned_qty' => 1, 'disbursed_qty' => 0, 'net_qty' => 0]]));
    $check($planned === ['501010001' => '?', '507000001' => '?'], 'MO-17 planned-only rows (not executed): the box item and the earthing are asked (' . $j($planned) . ')');
    $ctPlanned = $meterCards($cardsOf($o801, [['material_code' => '8421005', 'description' => $ct[2], 'planned_qty' => 1, 'disbursed_qty' => 0, 'net_qty' => 1, 'from_estimate' => 1]]));
    $check($ctPlanned === ['501010002' => '?', '507000001' => '?'], 'MO-17b a planned-only CT box: the CT card is a question too (' . $j($ctPlanned) . ')');
    $sapDup = $meterCards($cardsOf($o801, array_merge($mats($single[2], 2.0, '8421025'), $mats($single[2], 2.0, '08421025'), $mats($meter[2], 2.0, '8402208'))));
    $check(($sapDup['501010001'] ?? null) === 2.0 && ($sapDup['507000001'] ?? null) === 2.0, 'MO-18 one material written with and without the leading zero counts once (' . $j($sapDup) . ')');

    // the pipe with the box cards: the site answer «لا» still hides it; a box already on the BOQ is not proposed again
    $textA = $listText($cases['MO-7 one single + one double box, 3 meters'][0]);
    $onBoq = $meterCards($cardsOf($o801, [], $textA, [['item_code' => '501010001', 'quantity' => 1]]));
    ksort($onBoq);
    $check($onBoq === ['501010003' => '?', '505020002' => 1.0, '507000001' => 2.0],
        'MO-19 a box already on the BOQ: the material box card is a question, the pipe counts the BOQ box only (' . $j($onBoq) . ')');
    $pdo->prepare("INSERT INTO wo_site_answers (work_order_id, question_key, item_code, answer, quantity, answered_by) VALUES (?, 'Q-06', '505020002', 'no', 0, ?)")
        ->execute([$wo26, $admin]);
    $check(!isset($cardsOf($o801, [], $textA)['505020002']), 'MO-20 Q-06 «لا»: no pipe card');
    $pdo->prepare("DELETE FROM wo_site_answers WHERE work_order_id = ? AND question_key = 'Q-06'")->execute([$wo26]);

    // ------------------------------------------------------------- the S.L.D boxes beside the material boxes (never twice)
    $sld = static fn(array $contexts): array => [['id' => 9, 'document_id' => 9, 'original_name' => 'sld.pdf', 'extracted_text' => '',
        'extracted_items_json' => json_encode(array_map(static fn(string $c): array => ['context' => $c], $contexts), JSON_UNESCAPED_UNICODE)]];
    $sldFour = $sld(['SLD_BOX: cells=4 meters=4 ct=0 mark=new ref=A1', 'SLD_BOX: cells=4 meters=4 ct=0 mark=new ref=A2']);
    $alone = $meterCards($cardsOf($o801, [], '', [], $sldFour));
    $check($alone === ['501010005' => 2.0, '505020002' => 2.0], 'MO-27 without material boxes the S.L.D card and its pipe are as before (' . $j($alone) . ')');
    $why = [(string)$cardsOf($o801, [], '', [], $sldFour)['505020002']['reason'], (string)$cardsOf($o801, [], $textA)['505020002']['reason']];
    $check(str_contains($why[0], 'صندوق من المقترحات') && !str_contains($why[0], 'من المواد') && str_contains($why[1], 'صندوق من المواد'),
        'MO-50 the pipe reason says «من المواد» only when the materials gave the boxes (' . $j($why) . ')');
    $both = $cardsOf($o801, [], $textA, [], $sldFour);
    $got = $meterCards($both);
    ksort($got);
    $check($got === ['501010001' => 1.0, '501010003' => 1.0, '505020002' => 2.0, '507000001' => 2.0] && str_contains($both['501010001']['reason'], 'S.L.D فيه 2 صندوق بند 501010005')
        && str_contains($both['501010003']['reason'], 'S.L.D فيه 2'), 'MO-28 with material boxes the S.L.D box of another item is only a note; the pipe counts each box once (' . $j($got) . ')');
    $asked = $cardsOf($o801, [], $listText($cases['MO-13 two doubles with 3 meters: no box quantity, a question'][0]), [], $sldFour);
    $check($meterCards($asked)['501010003'] === '?' && !isset($asked['501010005']) && str_contains($asked['501010003']['reason'], 'S.L.D فيه 2'),
        'MO-29 beside a box question the S.L.D card is a note too (' . $j($meterCards($asked)) . ')');
    $sldCt = $sld(array_fill(0, 3, 'SLD_BOX: cells=1 ct=1 mark=new'));
    $merged = $meterCards($cardsOf($o801, [], $listText($cases['MO-12 a CT box by count'][0]), [], $sldCt));
    $ctCards = $cardsOf($o801, [], $listText($cases['MO-12 a CT box by count'][0]), [], $sldCt);
    $check(($merged['501010002'] ?? null) === 1.0 && ($merged['501010001'] ?? null) === 1.0 && ($merged['505020002'] ?? null) === 2.0
        && str_contains($ctCards['501010002']['reason'], 'S.L.D فيه 3 صندوق بند 501010002'),
        'MO-30 an S.L.D figure of the same item is a note too: the material quantity is never raised (' . $j($merged) . ')');
    $sldOnBoq = $meterCards($cardsOf($o801, [], $textA, [['item_code' => '501010005', 'quantity' => 2]], $sldFour));
    $check(!isset($sldOnBoq['501010005']) && ($sldOnBoq['501010001'] ?? null) === '?' && ($sldOnBoq['501010003'] ?? null) === '?' && ($sldOnBoq['505020002'] ?? null) === 2.0,
        'MO-31 S.L.D + materials + a box on the BOQ: questions only, the pipe = the BOQ boxes (' . $j($sldOnBoq) . ')');

    // ------------------------------------------------------------- a partial / unread list; «المصروف» for issued figures
    $sapMats = array_merge($mats($single[2], 1.0, '8421025'), $mats($ct[2], 1.0, '8421005'), $mats($meter[2], 2.0, '8402208'));
    $sap = $cardsOf($o801, $sapMats);
    $got = $meterCards($sap);
    ksort($got);
    $reasons = implode(' | ', array_map(static fn(string $c): string => (string)$sap[$c]['reason'], ['501010001', '501010002', '507000001']));
    $check($got === ['501010001' => 1.0, '501010002' => 1.0, '505020002' => 2.0, '507000001' => 2.0] && str_contains($reasons, 'المصروف') && !str_contains($reasons, 'المنفذ'),
        'MO-32 SAP / warehouse figures are named «المصروف», never «المنفذ» (' . $j($got) . ' · ' . $reasons . ')');
    $partial = "--- PAGE 1 ---\n(Material List)\n" . PackageMaterialList::ROWS_HEADER . "\nMLROW|1|?|1030101001|EA|1|1|0|METERBOX";
    $none = "--- PAGE 1 ---\n(Material List)\n" . PackageMaterialList::ROWS_HEADER;
    foreach (['a row whose code is not read' => $partial, 'a list page not read' => $none] as $label => $listPage) {
        $got = $meterCards($cardsOf($o801, $sapMats, $listPage));
        ksort($got);
        $check($got === ['501010001' => '?', '501010002' => '?', '507000001' => '?'], "MO-33 {$label}: earthing and the CT card are questions like the box cards (" . $j($got) . ')');
    }

    // ------------------------------------------------------------- accessories are not boxes
    $accessories = ['LOCK,METERBOX,CUSTOMER', 'COVER,METER BOX,DOUBLE', 'KEY,BOX METER,1'];
    $check(array_filter($accessories, SmartSuggestionEngine::isMeterBoxText(...)) === [] && SmartSuggestionEngine::isMeterBoxText($single[2])
        && SmartSuggestionEngine::isMeterBoxText(' BOX,M,4 CUST UP TO 160A') && SmartSuggestionEngine::isMeterBoxText('BOX METER,2 CUST,DIR'),
        'MO-34 an accessory description is not a box; a box description begins with the box wording');
    $acc = $meterCards($cardsOf($o801, array_merge($mats($accessories[0], 2.0, '9999991'), $mats($accessories[1], 3.0, '9999992'))));
    $check($acc === [], 'MO-35 accessories give no box, earthing or pipe card (' . $j($acc) . ')');

    // ------------------------------------------------------------- «apply all», and a rejected / removed box then the pipe
    $onOrder = static function () use ($boq, $wo26): array {
        $out = [];
        foreach ($boq->listByOrder($wo26) as $line) {
            $out[(string)$line['item_code']] = (float)$line['quantity'];
        }
        ksort($out);
        return $out;
    };
    $pdo->exec('SAVEPOINT mo_apply');
    $res = $engine->applySuggestions($o801, array_values($cardsOf($o801, [], $listText($cases['MO-13 two doubles with 3 meters: no box quantity, a question'][0]), [], $sldFour)), null, $admin, 'admin');
    $written = array_intersect_key($onOrder(), array_flip(['501010001', '501010003', '501010005', '507000001', '505020002']));
    $check($written === ['507000001' => 2.0] && $res['applied'] >= 1, 'MO-36 «apply all» writes no question card and no S.L.D box beside it (' . $j($written) . ')');
    $pdo->exec('ROLLBACK TO SAVEPOINT mo_apply');
    $engine->applySuggestions($o801, array_values($cardsOf($o801, [], $textA, [], $sldFour)), null, $admin, 'admin');
    $written = array_intersect_key($onOrder(), array_flip(['501010001', '501010003', '501010005', '507000001', '505020002']));
    $check($written === ['501010001' => 1.0, '501010003' => 1.0, '505020002' => 2.0, '507000001' => 2.0], 'MO-37 «apply all» with S.L.D + materials writes each box once (' . $j($written) . ')');
    $pdo->exec('ROLLBACK TO SAVEPOINT mo_apply');

    $card = $cardsOf($o801, [], $textA)['501010003'];
    $engine->recordFeedback($wo26, '801', '501010003', (string)$card['source_id'], 'C', 'rejected', 'test', 1.0, null, (string)$card['source_hash'], $admin, 'admin');
    $rej = $meterCards($cardsOf($o801, [], $textA));
    $check(!isset($rej['501010003']) && ($rej['501010001'] ?? null) === 1.0 && ($rej['505020002'] ?? null) === 1.0, 'MO-38 a rejected box card does not count in the pipe (' . $j($rej) . ')');
    $pdo->exec('ROLLBACK TO SAVEPOINT mo_apply');
    $engine->applySuggestions($o801, array_values($cardsOf($o801, [], $textA)), '501010003', $admin, 'admin');
    $line = array_values(array_filter($boq->listByOrder($wo26), static fn(array $l): bool => (string)$l['item_code'] === '501010003'))[0] ?? null;
    if ($line !== null) {
        $boq->archiveItem($wo26, (int)$line['id'], 'شيلته من البيان', $admin);
    }
    $gone = $meterCards($cardsOf($o801, [], $textA));
    $check($line !== null && isset($boq->rejectedSuggestionCodes($wo26)['501010003']) && ($gone['505020002'] ?? null) === 1.0,
        'MO-39 a box line removed from the order does not count in the pipe (' . $j($gone) . ')');
    $pdo->exec('ROLLBACK TO SAVEPOINT mo_apply');

    // ------------------------------------------------------------- one box card applied: the others keep their quantities
    foreach ([['501010001', '501010003'], ['501010003', '501010001']] as [$first, $second]) {
        $engine->applySuggestions($o801, array_values($cardsOf($o801, [], $textA)), $first, $admin, 'admin');
        $after = $cardsOf($o801, [], $textA, $boq->listByOrder($wo26));
        $left = $meterCards($after);
        $check(!isset($left[$first]) && ($left[$second] ?? null) === 1.0 && ($left['505020002'] ?? null) === 2.0,
            "MO-40 {$first} applied by one click: {$second} is still applicable, the pipe is 2 (" . $j($left) . ')');
        $engine->applySuggestions($o801, array_values($after), $second, $admin, 'admin');
        $left = $meterCards($cardsOf($o801, [], $textA, $boq->listByOrder($wo26)));
        $written = array_intersect_key($onOrder(), array_flip(['501010001', '501010003']));
        $check($written === ['501010001' => 1.0, '501010003' => 1.0] && ($left['505020002'] ?? null) === 2.0 && !isset($left[$first]) && !isset($left[$second]),
            "MO-41 then {$second}: each box once, the pipe stays 2 (" . $j([$written, $left]) . ')');
        $pdo->exec('ROLLBACK TO SAVEPOINT mo_apply');
    }

    // ------------------------------------------------------------- one meter in each of a larger box: asked, still counted
    $openRows = [$row(1, $double, 2, 2), $row(2, $meter, 2, 2)];
    $open = $listText($openRows);
    $show = static function (array $extraBoq = []) use (&$cardsOf, &$meterCards, $o801, &$open, $boq, $wo26): array {
        $got = $meterCards($cardsOf($o801, [], $open, array_merge($boq->listByOrder($wo26), $extraBoq)));
        ksort($got);
        return $got;
    };
    $answer = static function (string $code, float $qty) use ($engine, $cardsOf, $o801, &$open, $boq, $wo26, $admin): void {
        $engine->applySuggestions($o801, array_values($cardsOf($o801, [], $open, $boq->listByOrder($wo26))), $code, $admin, 'admin', $qty);
    };
    $turnDown = static function (string $code) use ($engine, $cardsOf, $o801, &$open, $wo26, $admin): void {
        $card = $cardsOf($o801, [], $open)[$code];
        $engine->recordFeedback($wo26, '801', $code, (string)$card['source_id'], 'C', 'rejected', 'test', 0.0, null, (string)$card['source_hash'], $admin, 'admin');
    };
    $reason = (string)$cardsOf($o801, [], $open)['501010003']['reason'];
    $check(str_contains($reason, 'عداد واحد في كل صندوق والصندوق يسع أكتر'), 'MO-42 the question says why the item is open');
    $answer('501010001', 2.0);
    $got = $show();
    $check($got === ['505020002' => 2.0, '507000001' => 2.0] && $onOrder()['501010001'] === 2.0,
        'MO-43 answered as 2 one-meter boxes: nothing left to ask, the pipe is 2 (' . $j($got) . ')');
    $pdo->exec('ROLLBACK TO SAVEPOINT mo_apply');
    $answer('501010001', 1.0);
    $half = $show();
    $answer('501010003', 1.0);
    $full = $show();
    $check($half === ['501010003' => '?', '505020002' => 2.0, '507000001' => 2.0] && $full === ['505020002' => 2.0, '507000001' => 2.0],
        'MO-44 answered one by one: the other stays asked, each box counts once (' . $j([$half, $full]) . ')');
    $pdo->exec('ROLLBACK TO SAVEPOINT mo_apply');
    $turnDown('501010001');
    $one = $show();
    $turnDown('501010003');
    $both = $show();
    $check($one === ['501010003' => '?', '505020002' => 2.0, '507000001' => 2.0] && $both === ['507000001' => 2.0],
        'MO-45 one question turned down: the boxes still count; both turned down: no pipe from them (' . $j([$one, $both]) . ')');
    $pdo->exec('ROLLBACK TO SAVEPOINT mo_apply');
    $foreign = $show([['item_code' => '501010003', 'quantity' => 1]]);
    $check($foreign === ['501010001' => '?', '505020002' => 1.0, '507000001' => 2.0], 'MO-46 a box of another source on the BOQ: the pipe counts the BOQ box only (' . $j($foreign) . ')');
    $open = $listText([$row(1, $ct, 1, 1), $row(2, $double, 1, 1), $row(3, $meter, 2, 2)]);
    $first = $show();
    $engine->applySuggestions($o801, array_values($cardsOf($o801, [], $open)), '501010002', $admin, 'admin');
    $afterCt = $show();
    $answer('501010003', 1.0);
    $done = $show();
    $check($first === ['501010001' => '?', '501010002' => 1.0, '501010003' => '?', '505020002' => 2.0, '507000001' => 2.0]
        && $afterCt === ['501010001' => '?', '501010003' => '?', '505020002' => 2.0, '507000001' => 2.0] && $done === ['505020002' => 2.0, '507000001' => 2.0],
        'MO-47 a CT box beside an open one: the pipe stays 2 while both are applied (' . $j([$first, $afterCt, $done]) . ')');
    $pdo->exec('ROLLBACK TO SAVEPOINT mo_apply');

    // GIS: none on 801 (type rule and meter-box branch), other types as before
    $gis = static fn(array $o, array $m): ?float => isset($cardsOf($o, $m)['102000003']) ? (float)$cardsOf($o, $m)['102000003']['quantity'] : null;
    $boxMats = $mats('METER BOX', 5.0);
    $got = [$gis($o801, []), $gis($o801, $boxMats), $gis($order($wo21, '801'), []), $gis($order($wo21, '801'), $boxMats),
        $gis($order($wo26, '401'), []), $gis($order($wo26, '402'), $boxMats), $gis($order($wo21, '804'), $boxMats)];
    $check($got === [null, null, null, null, 1.0, 5.0, 5.0], 'MO-21 no GIS card on 801, any price year; 401 / 402 / 804 as before (' . $j($got) . ')');

    // 2021 as before: ceil(boxes ÷ 4) per material row from «METER BOX» only; no box card; 2026 sums every box material
    $two = array_merge($mats('METER BOX', 2.0, '9999991'), $mats('METER BOX', 3.0, '9999992'));
    $new = array_merge($mats($single[2], 2.0, '8421025'), $mats($double[2], 3.0, '8421031'), $mats($meter[2], 8.0, '8402208'));
    $old = $meterCards($cardsOf($order($wo21, '401'), $two));
    $oldNew = $meterCards($cardsOf($order($wo21, '401'), $new));
    $now = $meterCards($cardsOf($order($wo26, '401'), $two));
    // as before: the earthing adds ⌈2÷4⌉ + ⌈3÷4⌉ = 2 and the GIS card is the boxes; «METERBOX» leaves the 401 type card only
    $check($old === ['507000001' => 2.0, '102000003' => 5.0] && $oldNew === ['102000003' => 1.0] && ($now['507000001'] ?? null) === 5.0,
        'MO-22 2021 unchanged (ceil per material row, «METERBOX» not matched, no box card); 2026 earthing = the sum (' . $j([$old, $oldNew, $now]) . ')');

    // ------------------------------------------------------------------------- upload + prepare: nothing staged by itself
    $pdo->prepare("UPDATE work_orders SET wo_type = '801' WHERE id = ?")->execute([$wo26]);
    $pdf = $pdfOf($officeWords([$row(1, $single, 1, 1), $row(2, $double, 1, 1), $row(3, $meter, 3, 3)], true));
    $intake->ingestFile($wo26, ['name' => 'list.pdf', 'tmp_name' => $pdf, 'size' => filesize($pdf), 'error' => UPLOAD_ERR_OK, 'type' => 'application/pdf'], $admin);
    $prep->buildBoq($wo26, $admin, 'admin', 0, true);
    $lines = array_column($boq->listByOrder($wo26), 'item_code');
    $cards = $meterCards($cardsOf((array)$woRepo->findById($wo26), [], (string)($ocr->listByOrder($wo26)[0]['extracted_text'] ?? '')));
    $check(array_intersect($lines, ['501010001', '501010003', '507000001', '505020002', '102000003']) === []
        && ($cards['501010001'] ?? null) === 1.0 && ($cards['501010003'] ?? null) === 1.0,
        'MO-23 an uploaded list: the cards are there, auto-prepare writes none of them (BOQ ' . $j($lines) . ' · cards ' . $j($cards) . ')');
    $one = $engine->applySuggestions((array)$woRepo->findById($wo26), array_values($cardsOf((array)$woRepo->findById($wo26), [], $textA)), '501010003', $admin, 'admin');
    $check($one['applied'] === 1 && in_array('501010003', array_column($boq->listByOrder($wo26), 'item_code'), true), 'MO-24 a click applies a box card');

    // ------------------------------------------------------------- the documents tab names the list; doc_type stays
    $listReading = (string)($ocr->listByOrder($wo26)[0]['extracted_text'] ?? '');
    $sketchPage = "--- PAGE 2 ---\n12.5AS\n3.0NG\n";
    $got = [PackageMaterialList::isOfficeListOnly($listReading), PackageMaterialList::isOfficeListOnly($textA),
        PackageMaterialList::isOfficeListOnly($listReading . "\n" . $sketchPage), PackageMaterialList::isOfficeListOnly($listReading . "\n--- PAGE 2 ---\n"),
        PackageMaterialList::isOfficeListOnly($listReading . "\n12.5AS"), PackageMaterialList::isOfficeListOnly($sketchPage),
        PackageMaterialList::isOfficeListOnly("--- PAGE 1 ---\nشهادة اختبارات المختبر"), PackageMaterialList::isOfficeListOnly(''),
        PackageMaterialList::isOfficeListOnly(str_replace('PDF_PAGES: 1', 'PDF_PAGES: 2', $listReading)),
        PackageMaterialList::isOfficeListOnly(str_replace('PDF_PAGES: 1', '', $listReading))];
    $check($got === [true, true, false, false, false, false, false, false, false, false],
        'MO-48 only a reading that is the office list and nothing else (another page, a sketch label, a certificate, a page with no block, no page count = no) (' . $j($got) . ')');
    $tab = static function (array $documents, array $ocrResults) use ($root): array {
        $orderId = 1;
        $isLocked = true;
        ob_start();
        include $root . '/templates/orders/tabs/documents.php';
        $html = (string)ob_get_clean();
        $html = explode('</tbody>', (string)(explode('<th>إجراءات</th>', $html)[1] ?? ''))[0];
        preg_match_all('/<tr[^>]*>(.*?)<\/tr>/s', $html, $rows);
        return array_map(static function (string $row): string {
            preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $row, $cells);
            return trim((string)preg_replace('/\s+/u', ' ', strip_tags((string)($cells[1][1] ?? ''))));
        }, array_values(array_filter($rows[1], static fn(string $r): bool => str_contains($r, '<td'))));
    };
    $listDoc = $docs->listByOrder($wo26)[0];
    $id = (int)$listDoc['id'];
    unset($listDoc['office_list_only']); // the variants below are marked from their own readings
    $reading = static fn(int $doc, string $text): array => ['id' => $doc, 'document_id' => $doc, 'original_name' => 'list.pdf', 'extracted_text' => $text,
        'extracted_items_json' => '[]', 'engine' => 'pymupdf', 'confidence' => 90, 'detected_wo_number' => null, 'created_at' => '2026-12-13 10:00:00', 'doc_type' => 'sketch', 'manual_verified' => 0];
    $variants = [$listDoc, ['id' => $id + 1] + $listDoc, ['id' => $id + 2, 'parse_status' => 'split'] + $listDoc,
        ['id' => $id + 3, 'kind_why' => DocumentRepository::KIND_BY_EMPLOYEE] + $listDoc, ['id' => $id + 4, 'doc_type' => 'other'] + $listDoc];
    $readings = [$reading($id, $listReading), $reading($id + 1, $sketchPage), $reading($id + 2, $listReading), $reading($id + 3, $listReading), $reading($id + 4, $listReading)];
    $labels = $tab(PackageMaterialList::markOfficeListOnly($variants, $readings), $readings);
    $sketchLabel = DocumentRepository::DOC_TYPES['sketch'];
    $check((string)$listDoc['doc_type'] === 'sketch' && $labels === [DocumentRepository::DOC_TYPES['materials_list'], $sketchLabel, $sketchLabel, $sketchLabel, DocumentRepository::DOC_TYPES['other']],
        'MO-49 the documents tab shows «قائمة المواد» for the lone list only; doc_type stays «sketch» (' . $j($labels) . ')');

    // ------------------------------------------------- design materials_list_doc (a): uploaded as «قائمة المواد», read by prepare
    $wo3 = $emptyOrder(2026);
    $pdo->prepare("UPDATE work_orders SET wo_type = '801' WHERE id = ?")->execute([$wo3]);
    $pdf = $pdfOf($officeWords([$row(1, $single, 1, 1), $row(2, $double, 1, 1), $row(3, $meter, 3, 3)], true));
    $docs->storeUpload($wo3, 'materials_list', ['name' => 'mlist.pdf', 'tmp_name' => $pdf, 'size' => filesize($pdf), 'error' => UPLOAD_ERR_OK, 'type' => 'application/pdf'], $admin);
    $res = $prep->autoPrepare($wo3, $admin, 'admin');
    $doc = $docs->listByOrder($wo3)[0];
    $text = (string)($ocr->listByOrder($wo3)[0]['extracted_text'] ?? '');
    $cards = $meterCards($cardsOf((array)$woRepo->findById($wo3), [], $text));
    $lines = array_column($boq->listByOrder($wo3), 'item_code');
    $rows = (int)$pdo->query('SELECT COUNT(*) FROM wo_trench_rows WHERE work_order_id = ' . $wo3)->fetchColumn();
    $check($res['parsed_docs'] === 1 && $doc['parse_status'] === 'ocr_done' && $doc['doc_type'] === 'materials_list' && $lines === [] && $rows === 0
        && ($cards['501010001'] ?? null) === 1.0 && ($cards['501010003'] ?? null) === 1.0,
        'MO-51 a «قائمة المواد» upload is read by prepare: cards only, no line and no trench row (' . $j([$res['parsed_docs'], $doc['parse_status'], $lines, $rows, $cards]) . ')');

    // ------------------------------------------------- (b): a list alone stored as «الكروكي» is not a sketch
    $state = static function (int $id) use ($pdo, $docs, $woRepo, $boq): array {
        $o = (array)$woRepo->findById($id);
        $list = $docs->listByOrder($id);
        $gate = array_column(RulesEngine::buildReadinessGate($o, $list, $boq->listByOrder($id), [], []), 'status', 'name');
        $rows155 = array_column(RulesEngine::buildPre155Checklist($o, $list, $boq->listByOrder($id), [], []), null, 'num');
        $codes = array_column((new RulesEngine($pdo))->evaluate($id)['items'], 'rule_code');
        return [PackageMaterialList::hasSketch($list), $gate['الأزبلت / الكروكي (Sketch)'] ?? null, $rows155[6]['ready'], in_array('D-02A', $codes, true)];
    };
    $alone = $state($wo26);
    $sketch = $docs->storeUpload($wo26, 'sketch', ['name' => 'draw.pdf', 'tmp_name' => $pdf, 'size' => filesize($pdf) , 'error' => UPLOAD_ERR_OK, 'type' => 'application/pdf'], $admin);
    $unread = $state($wo26);
    $ocr->saveManualText($wo26, (int)$sketch['id'], "--- PAGE 1 ---\n12.5AS\n3.0NG\n");
    $drawn = $state($wo26);
    $check($alone === [false, 'ناقص', false, true] && $unread === [true, 'مكتملة', true, false] && $drawn === $unread,
        'MO-52 a list alone is no sketch (D-02A, readiness, 155/6); a sketch with no reading or with labels is (' . $j([$alone, $unread, $drawn]) . ')');
    $section = ['parent_doc_id' => 1] + array_column($docs->listByOrder($wo26), null, 'id')[$id];
    unset($section['office_list_only']);
    $check(PackageMaterialList::hasSketch(PackageMaterialList::markOfficeListOnly([$section], [$reading($id, $listReading)])),
        'MO-53 a section of a split bundle counts as before');
    $picked = ['kind_why' => DocumentRepository::KIND_BY_EMPLOYEE, 'parent_doc_id' => null] + $section;
    $check(PackageMaterialList::hasSketch(PackageMaterialList::markOfficeListOnly([$picked], [$reading($id, $listReading)])),
        'MO-54 a file the employee picked by hand as «الكروكي» counts as a sketch');
    $blank = $readPdf($pdfOf($officeWords([$row(1, $single, 1, 1)], true), true));
    $check(str_contains($blank, 'PDF_PAGES: 2') && count(OcrService::pageBlocks($blank)) === 1 && !PackageMaterialList::isOfficeListOnly($blank),
        'MO-55 a list and a page with no text is not list-only (' . $j(OcrService::pageBlocks($blank) === [] ? $blank : count(OcrService::pageBlocks($blank))) . ')');

    // ------------------------------------------------- a «قائمة المواد» file: nothing is written from it by prepare
    $fresh = static function () use ($emptyOrder, $pdo): int {
        $wo = $emptyOrder(2026);
        $pdo->prepare("UPDATE work_orders SET wo_type = '401' WHERE id = ?")->execute([$wo]);
        return $wo;
    };
    $put = static function (int $wo, string $type, string $pdf, string $name, ?string $text = null) use ($docs, $ocr, $admin): int {
        $d = $docs->storeUpload($wo, $type, ['name' => $name, 'tmp_name' => $pdf, 'size' => filesize($pdf), 'error' => UPLOAD_ERR_OK, 'type' => 'application/pdf'], $admin);
        if ($text !== null) {
            $ocr->saveManualText($wo, (int)$d['id'], $text);
            $docs->updateParseStatus((int)$d['id'], 'ocr_done', 'test');
        }
        return (int)$d['id'];
    };
    $written = static function (int $wo) use ($pdo, $boq): array {
        $count = static fn(string $table): int => (int)$pdo->query("SELECT COUNT(*) FROM {$table} WHERE work_order_id = {$wo}")->fetchColumn();
        return [array_column($boq->listByOrder($wo), 'item_code'), $count('wo_materials'), $count('wo_trench_rows')];
    };
    $mv = ['8114004', '1010100114', 'CABLE,PWR,15KV,AL,3X500/35MM2,XLPE/LLDPE'];
    $mvPdf = $pdfOf($officeWords([$row(1, $mv, 3000, 2900)], true));
    $wo4 = $fresh();
    $put($wo4, 'materials_list', $mvPdf, 'mv.pdf');
    $prep->autoPrepare($wo4, $admin, 'admin');
    $text = (string)($ocr->listByOrder($wo4)[0]['extracted_text'] ?? '');
    $card = $cardsOf((array)$woRepo->findById($wo4), [], $text)['304010202']['quantity'] ?? null;
    $check($written($wo4) === [[], 0, 0] && (float)$card === 2900.0,
        'MO-56 a list with a cable: no line, material or trench row by prepare; the card shows (' . $j([$written($wo4), $card]) . ')');

    $screen = "--- PAGE 1 ---\nYSMS0H9\nالكمية المصروفة\n| 13050,00 |\n|\n| 1,00 |\n20,00\nالفعلية الكمية\nMAT GROUP\n08114004\n08121144\n08121150\n"
        . "--- PAGE 2 ---\n31 0 1 32 TOTAL 8312027\n--- PAGE 3 ---\n12.5AS\n3.0NG\n";
    $got = [];
    foreach (['materials_list', 'other', 'section'] as $kind) {
        $wo = $fresh();
        $doc = $put($wo, $kind === 'other' ? 'other' : 'materials_list', $mvPdf, 'screen.pdf', $screen);
        if ($kind === 'section') {
            $bundle = $put($wo, 'other', $pdf, 'bundle.pdf');
            $docs->updateParseStatus($bundle, 'split', 'test');
            $pdo->prepare('UPDATE wo_documents SET parent_doc_id = ? WHERE id = ?')->execute([$bundle, $doc]);
        }
        $prep->autoPrepare($wo, $admin, 'admin');
        $w = $written($wo);
        $got[$kind] = [count($w[0]), $w[1], $w[2]];
    }
    $check($got['materials_list'] === [0, 0, 0] && $got['other'][1] > 0 && $got['other'][2] > 0 && $got['section'] === $got['other'],
        'MO-57 a list file with a UDS / warehouse screen and sketch labels writes nothing; «مستند آخر» and a split section as before (' . $j($got) . ')');

    // the empty header fields: the readings of prepare and of the web build's second fill (public/index.php $autoPrepareRun)
    $wo5 = $fresh();
    $pdo->prepare("UPDATE work_orders SET station_no = '' WHERE id = ?")->execute([$wo5]);
    $put($wo5, 'materials_list', $mvPdf, 'station.pdf', "--- PAGE 1 ---\nS-4821\n");
    $prep->autoPrepare($wo5, $admin, 'admin');
    $station = static fn(): string => (string)($woRepo->findById($wo5)['station_no'] ?? '');
    $fill = static fn(array $readings): array => $engine->autoFillOrderMetadata((array)$woRepo->findById($wo5), $readings, [], []);
    $fill($prep->automaticReadings($wo5, $ocr->listByOrder($wo5)));
    $kept = $station();
    $fill($ocr->listByOrder($wo5));
    $check($kept === '' && $station() === 'S-4821', 'MO-58 a list file fills no header field, at prepare or after it (' . $j([$kept, $station()]) . ')');
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    foreach (glob($tmp . DIRECTORY_SEPARATOR . 'up' . DIRECTORY_SEPARATOR . 'wo_*' . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        @unlink($file);
    }
    foreach (glob($tmp . DIRECTORY_SEPARATOR . 'up' . DIRECTORY_SEPARATOR . 'wo_*') ?: [] as $dir) {
        @rmdir($dir);
    }
    foreach (glob($tmp . DIRECTORY_SEPARATOR . '*.*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($tmp . DIRECTORY_SEPARATOR . 'up');
    @rmdir($tmp);
}
$check($boqCount() === $count0, 'MO-25 everything rolled back');

// ----------------------------------------------------------------------------------------------- catalog
$codes = (int)$pdo->query("SELECT COUNT(*) FROM sec_materials_catalog WHERE material_code IN ('908421001', '908421002', '908421003')")->fetchColumn();
$check($codes === 3, 'MO-26 the three meter box materials are in the catalog');

echo $fails === 0 ? "=== meter_orders: all PASS ===\n" : "=== meter_orders: {$fails} FAIL ===\n";
exit($fails === 0 ? 0 : 1);
