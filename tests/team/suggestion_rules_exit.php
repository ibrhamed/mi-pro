<?php
declare(strict_types=1);

/**
 * MI PRO — team suite «قواعد الاقتراحات من تحليل اختبار الخروج» (docs/reports/exit_test_gaps_analysis_2026-12-12.md):
 *   K-03  the SP joint card only with medium-voltage evidence;
 *   S-04  never a lab test item, and its place among the four is not given to the next item;
 *   A     «تركيب اللوحة» from the material link: a suggestion, blank when «المنفذ» is not read;
 *   B     migration 091 (8372001 → 309010503, proposed, 2021);
 *   C     an attached certificate that is not read: «أعد قراءة الشهادة» instead of trench lab quantities;
 *   D     S-04 off / on by its rules row (migration 092): no history card when off, «تركيب اللوحة» stays.
 * Synthetic readings only (no reference folder, no package file).
 * Standalone: php tests/team/suggestion_rules_exit.php with MIPRO_DB_NAME=mipro_test_<x> (any other DB is refused). Every
 * write is rolled back; the one migration run adds its link row and the suite removes it again. PASS / FAIL lines; exit 1
 * on any failure.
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
use MiPro\OcrService;
use MiPro\PackageMaterialList;
use MiPro\PricingService;
use MiPro\SmartSuggestionEngine;
use MiPro\TrenchCalcEngine;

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

$cat = new CatalogRepository($pdo);
$boq = new BoqRepository($pdo);
$engine = new SmartSuggestionEngine($pdo, $cat, $boq, new AuditLogger($pdo));
$admin = (int)$pdo->query('SELECT MIN(id) FROM users')->fetchColumn();

// the S-04 switch: both positions are set here, whatever the clone holds; put back at the end
$s04Row = $pdo->query("SELECT is_active, current_version, updated_by FROM rules WHERE rule_id = 'S-04'")->fetch();
$s04Marks = $pdo->query("SELECT * FROM rule_versions WHERE rule_id = 'S-04' AND change_note LIKE '%(migration 092)'")->fetchAll();
$switch = static function (int $on) use ($pdo): void {
    $pdo->exec("UPDATE rules SET is_active = {$on} WHERE rule_id = 'S-04'");
};
$switch(1);

/** an empty open order of a type and price year */
$emptyOrder = static function (string $type, int $year) use ($pdo): array {
    $st = $pdo->prepare("SELECT w.* FROM work_orders w WHERE w.price_year = ? AND w.wo_type = ? AND w.status <> 'approved'
        AND NOT EXISTS (SELECT 1 FROM wo_boq_items b WHERE b.work_order_id = w.id) AND NOT EXISTS (SELECT 1 FROM wo_ocr_results r WHERE r.work_order_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM wo_materials m WHERE m.work_order_id = w.id) AND NOT EXISTS (SELECT 1 FROM wo_documents d WHERE d.work_order_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM wo_suggestion_feedback f WHERE f.work_order_id = w.id) ORDER BY w.id LIMIT 1");
    $st->execute([$year, $type]);
    return (array)($st->fetch() ?: []);
};
$o802 = $emptyOrder('802', 2021);
$o402 = $emptyOrder('402', 2021);
$o430 = $emptyOrder('430', 2021); // a type without history: S-04 gives nothing here
$o802n = $emptyOrder('802', 2026);
$check($o802 !== [] && $o402 !== [] && $o430 !== [] && $o802n !== [], 'SRE-0 the test database has empty open orders (802 / 402 / 430 of 2021, 802 of 2026)');

/** cards by code: [order, materials, ocr rows, trench rows, BOQ lines] */
$cards = static function (array $order, array $materials = [], array $ocr = [], array $trench = [], array $boqItems = []) use ($engine): array {
    return array_column($engine->buildSuggestions($order, $boqItems, $materials, [], $trench, $ocr), null, 'item_code');
};
$mat = static fn(string $code, string $desc, float $net = 1.0): array => ['material_code' => $code, 'description' => $desc, 'net_qty' => $net, 'planned_qty' => null];
$sp = static fn(string $name, int $n = 3): array => [['id' => 1, 'document_id' => 1, 'original_name' => $name, 'extracted_text' => '',
    'extracted_items_json' => json_encode([['context' => "SP: count={$n}"]])]];
// a scanned material list page: [material, planned, actual] per row ('?' = the cell was not read)
$list = static function (array $rows): array {
    $lines = [];
    foreach ($rows as $i => [$code, $planned, $actual]) {
        $balance = $actual === '?' ? '?' : (string)((int)$planned - (int)$actual);
        $lines[] = 'MLGRID|' . ($i + 1) . "|{$code}|1010401001|EA|{$planned}|{$actual}|{$balance}";
    }
    return [['id' => 9, 'document_id' => 9, 'original_name' => 'pkg.pdf', 'extracted_items_json' => '[]',
        'extracted_text' => "--- PAGE 4 (OCR:winrt-ar+tesseract) ---\nscanned page\n" . PackageMaterialList::GRID_HEADER . "\n" . implode("\n", $lines) . "\n"]];
};
$lvCable = $mat('8111007', 'CABLE,PWR,600V/1KV,AL,4C,300MM2,XLPE', 50.0);
$mvCable = $mat('8114004', 'CABLE,PWR,15KV,AL,3C,500MM2,XLPE', 50.0);

// ---------------------------------------------------------------------------------------------------------------- K-03
$J = '305020102';
$check(!isset($cards($o430, [], $sp('L.T-x.pdf'))[$J]) && !isset($cards($o430, [$lvCable], $sp('x.pdf'))[$J]),
    'SRE-1 SP points and no medium-voltage evidence (nothing / an LV cable): no 305020102 card');
$k = static fn(array $c): bool => isset($c[$J]) && (float)$c[$J]['quantity'] === 3.0 && !empty($c[$J]['suggest_only']);
$check($k($cards($o430, [$mvCable], $sp('x.pdf')))
    && $k($cards($o430, [$mat('8321014', 'RMU,SF6,13.8KV,400A,CB,4WAY')], $sp('x.pdf')))
    && $k($cards($o430, [], $sp('x.pdf'), [['street_layer' => 'ترابي', 'length_m' => 10, 'mv_cables' => 1]]))
    && $k($cards($o430, [], $sp('x.pdf'), [], [['item_code' => '304010202', 'quantity' => 10]]))
    && $k($cards($o430, [], $sp('H.T-252000000.pdf'))),
    'SRE-2 MV evidence (cable material / 13.8KV equipment / trench MV cables / BOQ MV line / H.T drawing): the card, quantity = SP, a suggestion');
$kit = $cards($o430, [$mat('8121150', 'JOINT KIT,STRAIGHT,15KV,3X500MM2', 2.0)]);
$check(isset($kit[$J]) && (float)$kit[$J]['quantity'] === 2.0, 'SRE-3 the joint kit material gives 305020102 as before (no SP needed)');
$lvList = array_merge($sp('x.pdf'), $list([['8111007', '50', '50']]));
$check(!isset($cards($o430, [$lvCable], $lvList)[$J]) && isset($cards($o430, [$mvCable], array_merge($sp('x.pdf'), $list([['8114004', '50', '50']])))[$J]),
    'SRE-4 with the package material list the comparison card is gated the same way');

// ---------------------------------------------------------------------------------------------------------------- S-04
// what history gives = the first four items of the type's list, the lab items taking a place but never shown
$histExpected = static function (array $order) use ($pdo): array {
    $st = $pdo->prepare('SELECT * FROM type_stats WHERE wo_type = ? ORDER BY frequency_pct DESC, occurrences DESC, id ASC');
    $st->execute([(string)$order['wo_type']]);
    $four = [];
    foreach ($st->fetchAll() as $r) {
        $c = (string)$r['item_code'];
        // 309010515 / 308010515 is the S-07 permit card of these orders (a candidate already: it takes no history place)
        if ((float)$r['frequency_pct'] >= 70.0 && (int)$r['sample_orders'] >= 5 && !in_array($c, ['309010515', '308010515'], true)) {
            $four[] = $c;
        }
        if (count($four) === 4) {
            break;
        }
    }
    return $four;
};
$hist = static fn(array $c): array => array_values(array_map('strval', array_keys(array_filter($c, static fn(array $x): bool => $x['source_id'] === 'S-04'))));
foreach (['802' => $o802, '402' => $o402] as $type => $o) {
    $four = $histExpected($o);
    $want = array_values(array_diff($four, PricingService::LAB_CERTIFICATE_CODES));
    $got = $hist($cards($o));
    sort($want);
    sort($got);
    $check($want !== [] && count($want) < count($four) && $got === $want,
        "SRE-5 type {$type}: history's four places are " . implode(' ', $four) . '; shown ' . implode(' ', $got) . ' — no lab item, nothing moved up');
}
$certRow = [['id' => 2, 'document_id' => 2, 'extracted_text' => '', 'extracted_items_json' => json_encode([['context' => 'LAB_CERT: 307030001=4']])]];
$cc = $cards($o802, [], $certRow);
$check(isset($cc['307030001']) && $cc['307030001']['source_id'] === 'S-05' && (float)$cc['307030001']['quantity'] === 4.0,
    'SRE-6 the same lab code read from a certificate is still proposed with its count');

// ------------------------------------------------------------------------------------------------------- A: the cabinet
$I = '309010101';
$pillar = $mat('8312027', 'PILLAR,STL,400A,5WAY,W/O BASE,BEIGE');
$blank = static fn(array $c, string $code): bool => isset($c[$code]) && !empty($c[$code]['quantity_blank']) && (float)$c[$code]['quantity'] === 0.0
    && BoqPreparationService::stageable([$c[$code]]) === [];
$a = $cards($o430, [$pillar]);
$check($blank($a, $I) && str_contains((string)$a[$I]['reason'], '«المنفذ» ما اتقراش'), 'SRE-7 no list («المنفذ» not read): a blank «تركيب اللوحة» card (not the SAP net)');
$r = $cards($o430, [$pillar], $list([['8312027', '5', '2']]));
$check(isset($r[$I]) && (float)$r[$I]['quantity'] === 2.0 && !empty($r[$I]['suggest_only']) && BoqPreparationService::stageable([$r[$I]]) === [],
    'SRE-8 «المنفذ» 2 (planned 5): quantity 2, a suggestion, never staged');
$check($blank($cards($o430, [$pillar], $list([['8312027', '1', '?']])), $I) && !isset($cards($o430, [$pillar], $list([['8312027', '1', '0']]))[$I])
    && !isset($cards($o430, [$pillar], [], [], [['item_code' => $I, 'quantity' => 1]])[$I]) && !isset($cards($o430, [$lvCable])[$I]),
    'SRE-9 unread cell: blank; «المنفذ» 0, the item already in the BOQ, no cabinet material: no card');
$without = $hist($cards($o802));
$h = $cards($o802, [$pillar]);
// before the link card the history list itself gave 309010101 (the GRP item swapped to steel): same places, one card
$check($blank($h, $I) && $h[$I]['source_id'] === 'S-01' && array_values(array_diff($hist($h), $without)) === [],
    'SRE-10 802 with history: one 309010101 card from the link, no history item added in its place (' . implode(' ', $hist($h)) . ')');
$check($blank($cards($o802n, [$pillar]), '308010101'), 'SRE-11 a 2026 order: the 2026 install item 308010101');

// --------------------------------------------------------------------------------------------- B: migration 091
$links = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM material_item_links WHERE material_code = '8372001'")->fetchColumn();
$run = static function (string $mode) use ($root): array {
    $out = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/database/migrations/091_breaker_400a_link.php') . ' ' . $mode, $out, $code);
    return [$code, implode("\n", $out)];
};
$had = $links();
[$dc, $dt] = $run('--dry-run');
$check($dc === 0 && $links() === $had, 'SRE-12 migration 091 dry run: exit 0, nothing stays');
[$ac, $at] = $run('--apply');
$row = $pdo->query("SELECT * FROM material_item_links WHERE material_code = '8372001'")->fetch();
[$rc, $rt] = $run('--apply');
$check($ac === 0 && $links() === 1 && $row['status'] === 'proposed' && (int)$row['price_year'] === 2021 && $row['item_code'] === '309010503'
    && str_contains((string)$row['source'], '252062016') && $rc === 0 && str_contains($rt, 'changed=0'),
    'SRE-13 apply: one proposed 2021 row with its source; a re-run changes nothing');
$breaker = $mat('8372001', 'MCCB750VAC,400A,220/127&380/220V,W/O KEY');
$b = $cards($o402, [$breaker]);
$check(isset($b['309010503']) && (float)$b['309010503']['quantity'] === 1.0 && $b['309010503']['confidence_tier'] === 'C'
    && !empty($b['309010503']['link_unconfirmed']) && BoqPreparationService::stageable([$b['309010503']]) === []
    && !isset($cards($o802n, [$breaker])['308010503']) && !isset($cards($o402, [$lvCable])['309010503']),
    'SRE-14 the breaker: a tier-C card by a click only on a 2021 order; nothing on a 2026 order');
if ($had === 0) {
    $pdo->exec("DELETE FROM material_item_links WHERE material_code = '8372001'");
}

// ----------------------------------------------------------------------------- C: the attached, unread certificate
$trench = [['street_layer' => 'إسفلتي رئيسي / فرعي', 'soil_type' => 'عاديه', 'length_m' => 240, 'lv_cables' => 1],
    ['street_layer' => 'بلاط', 'soil_type' => 'باستخدام نواتج الحفريه', 'length_m' => 5, 'lv_cables' => 1]];
$labOf = static fn(array $c): array => array_filter($c, static fn(string|int $k): bool => in_array((string)$k, PricingService::LAB_CERTIFICATE_CODES, true), ARRAY_FILTER_USE_KEY);
$plain = $cards($o430, [], [], $trench);
$lab = $labOf($plain);
$check(count(array_filter($lab, static fn(array $c): bool => (float)$c['quantity'] > 0)) >= 2,
    'SRE-15 no certificate on the order: lab quantities from the trench as before (' . implode(' ', array_keys($lab)) . ')');
$ocrSvc = new OcrService($pdo);
$withDoc = static function (string $type, ?string $text, callable $fn, string $engineName = 'scanned-winrt-ar+tesseract') use ($pdo, $ocrSvc, $admin, $o430): void {
    $oid = (int)$o430['id'];
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO wo_documents (work_order_id, doc_type, mime_type, original_name, stored_name, uploaded_by, parse_status)
            VALUES (?, ?, 'application/pdf', 'cert.pdf', 'sre-rolled-back', ?, 'ocr_done')")->execute([$oid, $type, $admin]);
        $docId = (int)$pdo->lastInsertId();
        if ($text !== null) {
            $pdo->prepare('INSERT INTO wo_ocr_results (work_order_id, document_id, engine, extracted_text, confidence) VALUES (?, ?, ?, ?, 90)')
                ->execute([$oid, $docId, $engineName, $text]);
        }
        $rows = $ocrSvc->listByOrder($oid);
        // the same items the reader stores for a «راجع» certificate
        if ($text !== null && str_contains($text, 'LABGRID|unconfirmed')) {
            $rows[0]['extracted_items_json'] = json_encode([['context' => 'LAB_REVIEW: 307010005']]);
        }
        $fn($rows);
    } finally {
        $pdo->rollBack();
    }
};
$reread = static function (array $c) use ($labOf, $lab): bool {
    $now = $labOf($c);
    $bad = array_filter($now, static fn(array $x): bool => empty($x['quantity_blank']) || (float)$x['quantity'] !== 0.0 || (float)$x['estimated_total'] !== 0.0
        || !str_starts_with((string)$x['reason'], 'أعد قراءة الشهادة') || isset($x['rule_formula']) || BoqPreparationService::stageable([$x]) !== []);
    $a = array_keys($now);
    $b = array_keys($lab);
    sort($a);
    sort($b);
    return $bad === [] && $a === $b;
};
$others = static fn(array $c): array => array_diff_key($c, array_flip(PricingService::LAB_CERTIFICATE_CODES));
foreach (['never read' => null, 'old reading without the grid' => "--- PAGE 1 ---\nschedule",
    'bundle section not read' => OcrService::LAB_GRID_HEADER . "\nLABGRID|unconfirmed|not_read"] as $label => $text) {
    $withDoc('lab_cert', $text, static function (array $ocr) use ($check, $cards, $o430, $trench, $reread, $others, $plain, $label): void {
        $c = $cards($o430, [], $ocr, $trench);
        $check($reread($c) && array_keys($others($c)) == array_keys($others($plain)),
            "SRE-16 certificate attached, {$label}: the same lab codes blank with «أعد قراءة الشهادة», other cards unchanged");
    });
}
$withDoc('lab_cert', OcrService::LAB_GRID_HEADER . "\nLABGRID|unconfirmed|total", static function (array $ocr) use ($check, $cards, $o430, $trench, $labOf): void {
    $check($labOf($cards($o430, [], $ocr, $trench)) === [], 'SRE-17 read but «راجع»: no lab card at all, as before');
});
$withDoc('lab_cert', 'typed by hand', static function (array $ocr) use ($check, $cards, $o430, $trench, $labOf, $lab): void {
    $check($labOf($cards($o430, [], $ocr, $trench)) == $lab, 'SRE-18 a reading verified by hand counts as read: as before');
}, 'manual-verified');
$withDoc('other', null, static function (array $ocr) use ($check, $cards, $o430, $trench, $labOf, $lab): void {
    $check($labOf($cards($o430, [], $ocr, $trench)) == $lab, 'SRE-19 a document that is not a lab certificate changes nothing');
});
// the one-click scenario writes no trench lab line either while the certificate is unread
$scenarioLabLines = static function () use ($pdo, $engine, $cat, $boq, $o430, $admin): array {
    $engine->applyScenarioPreset($o430, 'lv_feeder_430', ['length_m' => '240', 'cables' => '1'], new TrenchCalcEngine($pdo, $cat, $boq), $admin, 'admin');
    return array_values(array_intersect(array_column($boq->listByOrder((int)$o430['id']), 'item_code'), PricingService::LAB_CERTIFICATE_CODES));
};
$pdo->beginTransaction();
try {
    $lines = $scenarioLabLines();
} finally {
    $pdo->rollBack();
}
$withDoc('lab_cert', null, static function () use ($check, $scenarioLabLines, $lines): void {
    $check($lines !== [] && $scenarioLabLines() === [], 'SRE-20 the scenario bundle: lab lines without a certificate, none with an unread one');
});

// ----------------------------------------------------------------------------------------------- D: S-04 off and on
$o801 = $emptyOrder('801', 2021);
$check($o801 !== [], 'SRE-21 an empty open 801 order of 2021');
$sketch = $sp('L.T-x.pdf');
$on = [];
foreach (['801' => $o801, '802' => $o802, '402' => $o402] as $type => $o) {
    $on[$type] = $cards($o, [], $sketch, $trench);
}
$switch(0);
foreach (['801' => $o801, '802' => $o802, '402' => $o402] as $type => $o) {
    $off = $cards($o, [], $sketch, $trench);
    $histOn = $hist($on[$type]);
    $check($histOn !== [] && $hist($off) === [] && array_diff(array_keys($off), array_keys($on[$type])) === []
        && array_diff_key($on[$type], array_flip($histOn)) == $off,
        "SRE-22 type {$type}: S-04 on gives " . implode(' ', $histOn) . '; off gives none of them and every other card is the same');
}
$offCab = $cards($o802, [$pillar]);
$check($blank($offCab, $I) && $offCab[$I]['source_id'] === 'S-01' && $hist($offCab) === [],
    'SRE-23 S-04 off: «تركيب اللوحة» 309010101 still comes from the material link');
$switch(1);
$check($hist($cards($o801)) !== [], 'SRE-24 switched on again: the history cards are back');

// migration 092 on its own, then a person switches S-04 on again: a re-run leaves it on
$pdo->exec("DELETE FROM rule_versions WHERE rule_id = 'S-04' AND change_note LIKE '%(migration 092)'");
$active = static fn(): int => (int)$pdo->query("SELECT is_active FROM rules WHERE rule_id = 'S-04'")->fetchColumn();
$versions = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM rule_versions WHERE rule_id = 'S-04'")->fetchColumn();
$stats = static fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM type_stats')->fetchColumn();
$v0 = $versions();
$n0 = $stats();
$run092 = static function (string $mode) use ($root): array {
    $out = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/database/migrations/092_s04_off.php') . ' ' . $mode, $out, $code);
    return [$code, implode("\n", $out)];
};
[$dc] = $run092('--dry-run');
$check($dc === 0 && $active() === 1 && $versions() === $v0, 'SRE-25 migration 092 dry run: exit 0, nothing stays');
[$ac] = $run092('--apply');
$check($ac === 0 && $active() === 0 && $versions() === $v0 + 1 && $stats() === $n0 && $hist($cards($o801)) === [],
    'SRE-26 apply: the S-04 rule row is off with a new version, type_stats untouched, no history card');
$switch(1);
[$rc, $rt] = $run092('--apply');
$check($rc === 0 && str_contains($rt, 'changed=0') && $active() === 1 && $versions() === $v0 + 1, 'SRE-27 switched on by a person: a re-run of 092 leaves it on');

// the rule row as it was
$pdo->exec("DELETE FROM rule_versions WHERE rule_id = 'S-04' AND change_note LIKE '%(migration 092)'");
foreach ($s04Marks as $m) {
    $pdo->prepare('INSERT INTO rule_versions (' . implode(', ', array_keys($m)) . ') VALUES (' . implode(', ', array_fill(0, count($m), '?')) . ')')->execute(array_values($m));
}
$pdo->prepare("UPDATE rules SET is_active = ?, current_version = ?, updated_by = ? WHERE rule_id = 'S-04'")
    ->execute([$s04Row['is_active'], $s04Row['current_version'], $s04Row['updated_by']]);

// «طبّق الكل» never writes a card of an unconfirmed («proposed») material link; its own button does
$linkCard = ['item_code' => '309010503', 'quantity' => 1.0, 'description' => 'breaker', 'unit' => 'EA', 'source_tag' => 'sap',
    'category' => 't', 'reason' => 't', 'confidence_tier' => 'C', 'link_unconfirmed' => true];
$lines = $pdo->prepare('SELECT COUNT(*) FROM wo_boq_items WHERE work_order_id = ?');
$count = static function () use ($lines, $o802): int {
    $lines->execute([(int)$o802['id']]);
    return (int)$lines->fetchColumn();
};
$pdo->beginTransaction();
try {
    $bulk = $engine->applySuggestions($o802, [$linkCard], null, $admin, 'admin');
    $afterBulk = $count();
    $one = $engine->applySuggestions($o802, [$linkCard], '309010503', $admin, 'admin');
    $check($bulk['applied'] === 0 && $afterBulk === 0 && $one['applied'] === 1 && $count() === 1,
        'SRE-28 «طبّق الكل» skips an unconfirmed link card; the card button applies it');
} finally {
    $pdo->rollBack();
}

echo $fails === 0 ? "=== suggestion_rules_exit: all PASS ===\n" : "=== suggestion_rules_exit: {$fails} FAIL ===\n";
exit($fails === 0 ? 0 : 1);
