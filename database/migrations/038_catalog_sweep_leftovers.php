<?php
declare(strict_types=1);

/**
 * MI PRO Migration 038 — the catalog sweep leftovers after 037 (coordinator round 4, 2026-12-09; the sweep devs.json).
 * Runs AFTER 037 (refused without data.migration_037).
 *
 *   ب5 schema: contract_items.consultant_price, wo_boq_items.consultant_unit_price and wo_version_items.consultant_unit_price
 *      DECIMAL(14,2) → DECIMAL(14,4) (nullability / default kept). Widening only: no stored value changes. The line totals
 *      stay DECIMAL(14,2) (CalculationEngine::computeLineTotal rounds quantity × unit price to 2 decimals).
 *   ب2 7 items that are NEW in 2026 (sheet «المقارنة» column A = «new», rows 91 / 270 / 402 / 737 / 808 / 919 / 1031):
 *      price_2021 and consultant_price_2021 → NULL (no 2021 counterpart; the old importer's shifted values). The old values
 *      stay in the audit events.
 *   ب3 611 (310000033 ← 2021 311000031, «المقارنة» row 725): price_2021 NULL → 450 (PriceList212.csv + 2021 contract
 *      Sheet1!K594, unit EA = EA), consultant_price_2021 → 54.0000 (12 %). 610 (310000032 ← 311000030): unit M (2026) ≠
 *      EA (2021) → left NULL until a unit_2021 column exists (reported).
 *   404000001-3 (665-667, the 2026 test items): consultant_price (8 % from 037) → 0 and consultant_price_2021 → 0
 *      (owner's lab rule — CatalogRepository::isNoSupervisionItem).
 *   ب5 data: 301010310 (319) consultant_price 0.08 → 0.075 and 801000005 (932) 0.13 → 0.128 («عقد الأستشاري» rows 297 / 894).
 *   ب10 the unit text of the 17 lab rows → EA (PriceList212.csv, every lab code = EA). Display only: no price, no order line.
 *   «القايمة الرسمية = صفر» (owner decision 2026-12-09) — a sweep of the whole catalog against the official lists:
 *      2026 consultant_price = Cnslt26.csv (an explicit 0 stays 0: the 22 items of CatalogRepository::CONSULTANT_2026_OFFICIAL_ZERO,
 *      checked against the file), else «عقد الأستشاري», else 0 for the no-consultant groups (CatalogRepository::isNoConsultantGroup:
 *      102000004 / 102000005 / 401000020 / 404000003), else 8 % (listed; none). 306010006: «عقد الأستشاري» row 402 = 10.3
 *      but Cnslt26 = 0 and the 2027 workbook's «عقد الأستشاري» row 1257 has no price → 0 (the disagreement is in the source
 *      text of the cell). 2021 consultant_price_2021 = Cnslt21 (sheet of the 2026 workbook, column F), else 0 for the groups
 *      (lab, 101 / 102, 401, 801000001-4, 900000001), else 12 % × price_2021. A cell is written only while it holds what
 *      037 left (8 % / the contractor price / the «عقد الأستشاري» value in 2026, 12 % × price_2021 in 2021), and the set of
 *      changed rows must be exactly M038_ZERO_2026_IDS / M038_ZERO_2021_IDS — anything else = nothing written.
 *   Not touched (owner decision pending): the lab contractor_price of rows 1856-1872 and the lab lines of order 172.
 *
 * Orders: the lines of the re-priced rows (not the unit-only rows) on open orders go through the catalog-change repricer
 * with the order's price year (only while a line still carries the old catalog price; hand-set and approved_locked lines
 * are kept and reported; a line whose new price is NULL keeps its price and is reported — V-45 flags it on a 2021 order),
 * then recalculateTotals and the rules. Approved / versioned / certified orders are never touched. Every other order's
 * totals must be unchanged, else everything is rolled back.
 *
 * Applied once (audit data.migration_038). --dry-run widens the columns, applies, measures, rolls the data back and narrows
 * the columns back (DDL cannot be rolled back; the narrowing is lossless because the data written was rolled back).
 * Writes docs/reports/migration038_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/038_catalog_sweep_leftovers.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\RulesEngine;
use MiPro\SimpleXlsx;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M038_REASON = 'بقايا مسح الكتالوج بعد 037 (الجولة 4، 2026-12-09): بنود جديدة 2026 بلا سعر 2021، 611، بنود الاختبار 404 = صفر، دقة 4 أرقام للاستشاري، وحدة المختبر، «القايمة الرسمية = صفر»';
const M038_CNSLT26 = 'C:\\Users\\ibrha\\OneDrive\\horus-maqawelona-fresh\\csv_export\\Cnslt26.csv';
const M038_CNSLT26_SHA256 = '3aeaf9b71c2144c94368ccb3ebbbf5102bf92c716442da84e5564658f055e0c1';
const M038_BOOK27 = 'D:\\HORUS ACOS\\HORUS_ASSETS_VAULT\\02_CONTRACT_PRICES_BOQ\\contract-sources\\حساب كميات 2027.xlsx';
const M038_BOOK27_SHA256 = '41e5003dd0a7aeb97474e25134f76d332860a29b89b59fa8fe67bca03d680dba';
/** «القايمة الرسمية = صفر»: the rows whose consultant price the sweep sets to 0 (2026 / 2021) — exactly, else refused */
const M038_ZERO_2026_IDS = [16, 17, 18, 19, 20, 21, 22, 23, 424, 622, 623, 624, 625, 640, 641, 642, 643, 644, 645, 928, 929, 930, 935];
const M038_ZERO_2021_IDS = [16, 17, 18, 19, 20, 21, 22, 23, 622, 623, 624, 625, 626, 627, 628, 629, 630, 634, 635, 640, 641, 642, 643, 644, 928, 929, 930, 931, 935];
const M038_PRICELIST = 'C:\\Users\\ibrha\\OneDrive\\horus-maqawelona-fresh\\csv_export\\PriceList212.csv';
const M038_PRICELIST_SHA256 = '3866beea46b65d43f4c5154abd307ec01fa608d89a799b298f507a31fcc8485a';
const M038_CONTRACT = 'D:\\HORUS ACOS\\HORUS_ASSETS_VAULT\\02_CONTRACT_PRICES_BOQ\\contract-sources\\2021_عقد الكهرباء.xlsx';
const M038_CONTRACT_SHA256 = '7017f65bd0cad641488de60793b6fdeba09d5ff0709205436e1775a458d50df8';
const M038_BOOK26 = 'D:\\HORUS ACOS\\HORUS_ASSETS_VAULT\\02_CONTRACT_PRICES_BOQ\\contract-sources\\2026_حساب كميات عقد 2026 النهائي.xlsx';
const M038_BOOK26_SHA256 = 'ea083baae6dd279860fed8b9a952d65647f1b7b6a0d884aa9789eaf05db02d73';
/** ب2: id => [item_code, «المقارنة» row, old price_2021, old consultant_price_2021] */
const M038_NEW_2026 = [
    87 => ['201040006', 91, 334.00, 40.08], 223 => ['206000009', 270, 44.00, 5.28], 342 => ['302030001', 402, 564.00, 67.68],
    621 => ['401000001', 737, 367.00, null], 685 => ['501020003', 808, 122.00, 14.64], 777 => ['603000006', 919, 311.00, 37.32],
    883 => ['702000011', 1031, 58.00, 6.96],
];
/** ب3 */
const M038_FILL_2021 = [
    611 => ['item_code' => '310000033', 'code_2021' => '311000031', 'cmp_row' => 725, 'sheet1' => 594, 'price' => 450.00],
    610 => ['item_code' => '310000032', 'code_2021' => '311000030', 'cmp_row' => 724, 'sheet1' => 593, 'price' => 650.00],
];
const M038_TEST_ROWS = [665 => '404000001', 666 => '404000002', 667 => '404000003'];
/** ب5: id => [item_code, «عقد الأستشاري» row] */
const M038_PRECISION = [319 => ['301010310', 297], 932 => ['801000005', 894]];

foreach (['contract_items', 'work_orders', 'wo_boq_items', 'audit_events', 'wo_versions', 'wo_financial_lifecycle'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

$norm = static fn(string $s): string => (string)preg_replace('/[\s\x{200E}\x{200F}\x{202A}-\x{202E}\x{0640}]+/u', '', $s);
$eq = static fn($a, $b, float $tol = 0.00005): bool => $a !== null && $b !== null && abs((float)$a - (float)$b) < $tol;
$totalsAll = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $out[(int)$o['id']] = [round((float)$o['contractor_total'], 2), round((float)$o['consultant_total'], 2)];
    }
    return $out;
};
$sha = static function (string $file, string $sum): void {
    if (!is_file($file) || hash_file('sha256', $file) !== $sum) {
        throw new RuntimeException('source missing or its SHA-256 differs (' . $file . ') — nothing written.');
    }
};
/** @return array<string, array{record:int, unit:string, desc:string, price:?float}> PriceList212.csv by 2021 code */
$readPriceList = static function () use ($norm, $sha): array {
    $sha(M038_PRICELIST, M038_PRICELIST_SHA256);
    $fh = fopen(M038_PRICELIST, 'rb');
    $header = fgetcsv($fh, 0, ',', '"', '');
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);
    $jeddah = array_keys(array_filter($header, static fn($h): bool => $norm((string)$h) === $norm('إدارة كهرباء جدة')));
    if (count($jeddah) !== 1 || trim((string)$header[0]) !== 'رقم البند') {
        throw new RuntimeException('PriceList212.csv header not as expected — nothing written.');
    }
    $out = [];
    $rec = 1;
    while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        $rec++;
        $code = trim((string)($r[0] ?? ''));
        if ($code !== '') {
            $v = str_replace(',', '', trim((string)($r[$jeddah[0]] ?? '')));
            $out[$code] = ['record' => $rec, 'unit' => trim((string)($r[4] ?? '')), 'desc' => $norm((string)($r[2] ?? '')), 'price' => is_numeric($v) ? (float)$v : null];
        }
    }
    fclose($fh);
    return $out;
};
/** @return array<int, array<string, string>> the wanted rows (real row numbers; null = every row) of a named sheet: row => [column letter => value] */
$readSheetRows = static function (string $file, string $sheet, ?array $rows): array {
    $zip = new ZipArchive();
    if ($zip->open($file) !== true) {
        throw new RuntimeException("cannot open {$file} — nothing written.");
    }
    $shared = [];
    $ss = $zip->getFromName('xl/sharedStrings.xml');
    if ($ss !== false) {
        $x = new XMLReader();
        $x->XML($ss);
        while ($x->read() && !($x->nodeType === XMLReader::ELEMENT && $x->localName === 'si')) {
        }
        while ($x->nodeType === XMLReader::ELEMENT && $x->localName === 'si') { // every <si>, in order (the index is the string id)
            $shared[] = html_entity_decode(strip_tags((string)preg_replace('/<rPh\b.*?<\/rPh>/s', '', $x->readOuterXml())), ENT_QUOTES | ENT_XML1, 'UTF-8');
            if (!$x->next('si')) {
                break;
            }
        }
    }
    $wb = simplexml_load_string((string)$zip->getFromName('xl/workbook.xml'));
    $rels = simplexml_load_string((string)$zip->getFromName('xl/_rels/workbook.xml.rels'));
    $target = null;
    foreach ($wb->sheets->sheet as $sh) {
        if ((string)$sh['name'] === $sheet) {
            $rid = (string)$sh->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            foreach ($rels->Relationship as $rel) {
                if ((string)$rel['Id'] === $rid) {
                    $target = 'xl/' . preg_replace('#^/?xl/#', '', ltrim((string)$rel['Target'], '/'));
                }
            }
        }
    }
    if ($target === null) {
        throw new RuntimeException("sheet «{$sheet}» not found in {$file} — nothing written.");
    }
    $xml = (string)$zip->getFromName($target);
    $zip->close();
    $want = $rows === null ? null : array_flip($rows);
    $out = [];
    $x = new XMLReader();
    $x->XML($xml);
    while ($x->read() && !($x->nodeType === XMLReader::ELEMENT && $x->localName === 'row')) {
    }
    while ($x->nodeType === XMLReader::ELEMENT && $x->localName === 'row') { // every <row> of sheetData, by its real number r
        $rn = (int)$x->getAttribute('r');
        if ($want === null || isset($want[$rn])) {
            $row = simplexml_load_string($x->readOuterXml());
            $cells = [];
            foreach ($row->c as $c) {
                $col = (string)preg_replace('/\d+/', '', (string)$c['r']);
                $v = isset($c->v) ? (string)$c->v : (isset($c->is) ? strip_tags($c->is->asXML()) : '');
                $cells[$col] = (string)$c['t'] === 's' ? ($shared[(int)$v] ?? '') : $v;
            }
            $out[$rn] = $cells;
        }
        if (!$x->next('row')) {
            break;
        }
    }
    return $out;
};

$r = ['state' => '', 'schema' => [], 'cells' => [], 'already' => [], 'orders' => [], 'locked' => [], 'skipped' => [], 'notes' => []];

// ---- ب5 schema (DDL: before the data transaction)
$colPlan = [];
$widened = [];
try {
    if ((int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_037'")->fetchColumn() === 0) {
        throw new RuntimeException('migration 037 is not applied — run 037 first. Nothing written.');
    }
    foreach ([['contract_items', 'consultant_price'], ['wo_boq_items', 'consultant_unit_price'], ['wo_version_items', 'consultant_unit_price']] as [$t, $c]) {
        if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
            continue;
        }
        $col = $pdo->query("SHOW COLUMNS FROM {$t} LIKE " . $pdo->quote($c))->fetch(PDO::FETCH_ASSOC);
        if (!is_array($col)) {
            throw new RuntimeException("{$t}.{$c} missing — nothing written.");
        }
        $type = strtolower((string)$col['Type']);
        if ($type === 'decimal(14,4)') {
            continue;
        }
        if ($type !== 'decimal(14,2)') {
            throw new RuntimeException("{$t}.{$c} is {$type}, not decimal(14,2) — nothing written.");
        }
        $null = $col['Null'] === 'YES' ? 'NULL' : 'NOT NULL';
        $def = $col['Default'] === null ? ($col['Null'] === 'YES' ? ' DEFAULT NULL' : '') : ' DEFAULT ' . $pdo->quote((string)$col['Default']);
        $colPlan[] = ['t' => $t, 'c' => $c, 'wide' => "ALTER TABLE {$t} MODIFY COLUMN {$c} DECIMAL(14,4) {$null}{$def}",
            'narrow' => "ALTER TABLE {$t} MODIFY COLUMN {$c} DECIMAL(14,2) {$null}{$def}", 'from' => $type];
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_038'")->fetchColumn() === 0) {
        foreach ($colPlan as $cp) {
            $pdo->exec($cp['wide']);
            $widened[] = $cp;
            $r['schema'][] = "{$cp['t']}.{$cp['c']}: {$cp['from']} → decimal(14,4)";
        }
    }
} catch (Throwable $e) {
    foreach (array_reverse($widened) as $cp) {
        $pdo->exec($cp['narrow']);
    }
    fwrite(STDERR, 'MIGRATION 038 FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}

$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);
$pdo->beginTransaction();
try {
    $done = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_038'")->fetchColumn();
    $r['state'] = $done > 0 ? 'already' : 'before';

    if ($r['state'] === 'before') {
        $src = $readPriceList();
        $sha(M038_CONTRACT, M038_CONTRACT_SHA256);
        $con = [];
        foreach (SimpleXlsx::readFile(M038_CONTRACT, 'xlsx') as $i => $row) {
            if (str_starts_with(trim((string)($row[0] ?? '')), '21/')) {
                $con[substr(trim((string)$row[0]), 3)] = ['row' => $i + 1, 'unit' => trim((string)($row[3] ?? '')), 'price' => (float)preg_replace('/[^0-9.]/', '', (string)($row[10] ?? ''))];
            }
        }
        $sha(M038_BOOK26, M038_BOOK26_SHA256);
        $cmpRows = array_merge(array_column(M038_NEW_2026, 1), array_column(M038_FILL_2021, 'cmp_row'));
        $cmp = $readSheetRows(M038_BOOK26, 'المقارنة', $cmpRows);
        $cons = $readSheetRows(M038_BOOK26, 'عقد الأستشاري', array_column(M038_PRECISION, 1));

        $get = $pdo->prepare('SELECT * FROM contract_items WHERE id = :id FOR UPDATE');
        $row = static function (int $id) use ($get): ?array {
            $get->execute([':id' => $id]);
            $c = $get->fetch(PDO::FETCH_ASSOC);
            return is_array($c) ? $c : null;
        };
        $why = [];
        $plan = [];  // id => [field => [old, new, source]]
        $snap = [];
        $want = static function (int $id, string $field, $cur, $old, $new, string $source) use (&$plan, &$r, &$why, $eq): void {
            $isNull = static fn($v): bool => $v === null;
            if (($isNull($new) && $isNull($cur)) || (!$isNull($new) && $eq($cur, $new))) {
                $r['already'][] = "{$id} {$field}";
            } elseif (($isNull($old) && $isNull($cur)) || (!$isNull($old) && $eq($cur, $old, 0.005))) {
                $plan[$id][$field] = [$cur === null ? null : (float)$cur, $new, $source];
            } else {
                $why[] = "صف {$id}: {$field} الحالي " . var_export($cur, true) . ' مش ' . var_export($old, true) . ' ولا ' . var_export($new, true);
            }
        };

        // ب2 new in 2026
        foreach (M038_NEW_2026 as $id => [$code, $cmpRow, $oldP, $oldS]) {
            $c = $row($id);
            $s = $cmp[$cmpRow] ?? [];
            if ($c === null || (string)$c['item_code'] !== $code || trim((string)($c['code_2021'] ?? '')) !== '' || (int)$c['is_active'] !== 1) {
                $why[] = "صف {$id} مش {$code} بلا كود 2021";
                continue;
            }
            if (strtolower(trim((string)($s['A'] ?? ''))) !== 'new' || trim((string)($s['B'] ?? '')) !== $code) {
                $why[] = "«المقارنة» صف {$cmpRow} مش new / {$code} (" . json_encode($s, JSON_UNESCAPED_UNICODE) . ')';
                continue;
            }
            $snap[$id] = $c;
            $srcRef = "2026_حساب كميات عقد 2026 النهائي.xlsx «المقارنة» صف {$cmpRow}: A = new، B = {$code} (بند جديد 2026، ملوش مقابل 2021)";
            $want($id, 'price_2021', $c['price_2021'], $oldP, null, $srcRef);
            $want($id, 'consultant_price_2021', $c['consultant_price_2021'], $oldS, null, $srcRef);
        }
        // ب3 611 filled, 610 reported
        foreach (M038_FILL_2021 as $id => $f) {
            $c = $row($id);
            $s = $src[$f['code_2021']] ?? null;
            $k = $con[$f['code_2021']] ?? null;
            $m = $cmp[$f['cmp_row']] ?? [];
            if ($c === null || (string)$c['item_code'] !== $f['item_code'] || (string)$c['code_2021'] !== $f['code_2021']
                || trim((string)($m['A'] ?? '')) !== $f['code_2021'] || trim((string)($m['B'] ?? '')) !== $f['item_code']) {
                $why[] = "صف {$id} / «المقارنة» صف {$f['cmp_row']} مش {$f['item_code']} ← {$f['code_2021']}";
                continue;
            }
            if ($s === null || !$eq($s['price'], $f['price'], 0.005) || $k === null || $k['row'] !== $f['sheet1'] || !$eq($k['price'], $f['price'], 0.005) || $s['unit'] !== $k['unit']) {
                $why[] = "مصادر 2021 للكود {$f['code_2021']} مش متطابقة (" . json_encode([$s['record'] ?? null, $s['price'] ?? null, $s['unit'] ?? null, $k]) . ')';
                continue;
            }
            if ((string)$c['unit'] !== $s['unit']) {
                $r['notes'][] = "صف {$id} ({$f['item_code']} ← 2021 {$f['code_2021']}): الوحدة 2026 = {$c['unit']} و2021 = {$s['unit']} — سعر 2021 ({$f['price']}) ما اتكتبش، مستني عمود unit_2021.";
                continue;
            }
            $snap[$id] = $c;
            $srcRef = "PriceList212.csv record {$s['record']} «إدارة كهرباء جدة» = {$f['price']} {$s['unit']} · 2021_عقد الكهرباء.xlsx Sheet1!K{$k['row']} = {$f['price']} · «المقارنة» صف {$f['cmp_row']}: {$f['code_2021']} → {$f['item_code']}";
            $want($id, 'price_2021', $c['price_2021'], null, $f['price'], $srcRef);
            $want($id, 'consultant_price_2021', $c['consultant_price_2021'], null, round(CatalogRepository::CONSULTANT_RATE_2021 * $f['price'], 4),
                'derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × ' . $f['price']);
        }
        // 404000001-3: tests → no supervision %
        foreach (M038_TEST_ROWS as $id => $code) {
            $c = $row($id);
            if ($c === null || (string)$c['item_code'] !== $code || !CatalogRepository::isNoSupervisionItem($c)) {
                $why[] = "صف {$id} مش {$code} في تصنيف الاختبارات";
                continue;
            }
            $snap[$id] = $c;
            $srcRef = 'owner lab rule 2026-12-09 («بنود المختبر الاستشاري مش بياخد عليها نسبه»): 404000001-3 اختبارات (بور هول / مقاومة أرضية / مقاومة نوعية) = 0'
                . ' · «القايمة الرسمية = صفر»: Cnslt26.csv 404000001-2 = 0 صريح، 404000003 مش في القائمة (مجموعة الاختبارات 404)';
            $want($id, 'consultant_price', $c['consultant_price'], round(CatalogRepository::CONSULTANT_RATE_2026_NO_LINE * (float)$c['contractor_price'], 2), 0.0, $srcRef);
            $want($id, 'consultant_price_2021', $c['consultant_price_2021'], null, 0.0, $srcRef);
        }
        // ب5 4-decimal consultant prices from «عقد الأستشاري»
        foreach (M038_PRECISION as $id => [$code, $srcRow]) {
            $c = $row($id);
            $s = $cons[$srcRow] ?? [];
            $v = (float)($s['C'] ?? 0);
            if ($c === null || (string)$c['item_code'] !== $code || trim((string)($s['A'] ?? '')) !== $code || $v <= 0) {
                $why[] = "«عقد الأستشاري» صف {$srcRow} / صف {$id} مش {$code} (" . json_encode($s, JSON_UNESCAPED_UNICODE) . ')';
                continue;
            }
            $snap[$id] = $c;
            $want($id, 'consultant_price', $c['consultant_price'], round($v, 2), round($v, 4), "2026_حساب كميات عقد 2026 النهائي.xlsx «عقد الأستشاري» صف {$srcRow} عمود C = " . round($v, 4));
        }
        // «القايمة الرسمية = صفر» (owner decision 2026-12-09): the whole catalog against the official consultant lists
        $sha(M038_CNSLT26, M038_CNSLT26_SHA256);
        $c26 = [];
        $fh = fopen(M038_CNSLT26, 'rb');
        $rec = 0;
        while (($cr = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            $rec++;
            $code = trim((string)preg_replace('/^\xEF\xBB\xBF/', '', (string)($cr[0] ?? '')));
            $v = str_replace(',', '', trim((string)end($cr)));
            if (preg_match('/^\d{9}$/', $code) === 1 && is_numeric($v)) {
                $c26[$code] = ['record' => $rec, 'value' => (float)$v];
            }
        }
        fclose($fh);
        if (count($c26) < 1000) {
            throw new RuntimeException('Cnslt26.csv not as expected — nothing written.');
        }
        $s26 = [];
        foreach ($readSheetRows(M038_BOOK26, 'عقد الأستشاري', null) as $rn => $x) {
            $code = trim((string)($x['A'] ?? ''));
            if (preg_match('/^\d{9}$/', $code) === 1 && is_numeric(trim((string)($x['C'] ?? '')))) {
                $s26[$code] = ['row' => $rn, 'value' => round((float)$x['C'], 4)];
            }
        }
        $c21 = [];
        foreach ($readSheetRows(M038_BOOK26, 'Cnslt21', null) as $rn => $x) {
            $code = trim((string)($x['A'] ?? ''));
            if (preg_match('/^\d{9}$/', $code) === 1 && trim((string)($x['B'] ?? '')) !== 'Description' && is_numeric(trim((string)($x['F'] ?? '')))) {
                $c21[$code] = ['row' => $rn, 'value' => round((float)$x['F'], 4)];
            }
        }
        $sha(M038_BOOK27, M038_BOOK27_SHA256);
        $b27 = $readSheetRows(M038_BOOK27, 'عقد الأستشاري', [1257])[1257] ?? [];
        if (trim((string)($b27['A'] ?? '')) !== '306010006' || trim((string)($b27['C'] ?? '')) !== '' || count($s26) < 800 || count($c21) < 700) {
            throw new RuntimeException('«عقد الأستشاري» / Cnslt21 / 2027 row 1257 not as expected — nothing written.');
        }
        $all = $pdo->query('SELECT * FROM contract_items WHERE is_active = 1 ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC);
        $zeroCat = [];
        foreach ($all as $c) {
            if (isset($c26[(string)$c['item_code']]) && $c26[(string)$c['item_code']]['value'] == 0.0) {
                $zeroCat[] = (string)$c['item_code'];
            }
        }
        sort($zeroCat);
        $zeroConst = CatalogRepository::CONSULTANT_2026_OFFICIAL_ZERO;
        sort($zeroConst);
        if ($zeroCat !== $zeroConst) {
            $why[] = 'الأصفار الصريحة في Cnslt26.csv مش هي CONSULTANT_2026_OFFICIAL_ZERO (' . implode(',', array_diff($zeroCat, $zeroConst)) . ' / ' . implode(',', array_diff($zeroConst, $zeroCat)) . ')';
        }
        $sweep26 = [];
        $sweep21 = [];
        foreach ($all as $c) {
            $id = (int)$c['id'];
            $code = (string)$c['item_code'];
            // 2026 (a 2021-only lab row is not a 2026 item)
            $is26 = !CatalogRepository::isLabItem($c) && (isset($c26[$code]) || isset($s26[$code]) || (float)$c['contractor_price'] > 0);
            if ($is26 && !isset($plan[$id]['consultant_price'])) {
                $l = $s26[$code] ?? null;
                $lTxt = $l === null ? 'لا سطر في «عقد الأستشاري»' : "«عقد الأستشاري» صف {$l['row']} = " . $l['value'];
                if (isset($c26[$code])) {
                    $new = round($c26[$code]['value'], 4);
                    if ($l !== null && !$eq($l['value'], $new) && $new != 0.0) {
                        $why[] = "{$code}: Cnslt26 = {$new} و«عقد الأستشاري» = {$l['value']} (تعارض بقيمة مش صفر)";
                        continue;
                    }
                    $srcRef = "Cnslt26.csv record {$c26[$code]['record']} = {$new} · {$lTxt}"
                        . ($l !== null && !$eq($l['value'], $new) ? ' (Cnslt26 = 0 يحكم، و«حساب كميات 2027.xlsx» «عقد الأستشاري» صف 1257 بلا سعر)' : '')
                        . ($new == 0.0 ? ' — «القايمة الرسمية = صفر» (المالك 2026-12-09)' : '');
                } elseif ($l !== null) {
                    $new = $l['value'];
                    $srcRef = $lTxt . ' (مش في Cnslt26.csv)';
                } elseif (CatalogRepository::isNoConsultantGroup($code, 2026, $c)) {
                    $new = 0.0;
                    $srcRef = 'مش في Cnslt26.csv ولا «عقد الأستشاري»، ومن مجموعات بلا استشاري (101/102 مسح، 401 خدمات، 404 اختبارات، 801 مسافة، 900000001) = 0 — «القايمة الرسمية = صفر» (المالك 2026-12-09)';
                } else {
                    $new = round(CatalogRepository::CONSULTANT_RATE_2026_NO_LINE * (float)$c['contractor_price'], 2);
                    $srcRef = 'مش في Cnslt26.csv ولا «عقد الأستشاري»: 8% × سعر المقاول 2026';
                    $r['notes'][] = "بند 2026 مش في القايمة الرسمية وخارج مجموعات الصفر: صف {$id} ({$code}) = 8% × {$c['contractor_price']} = {$new}.";
                }
                if (!$eq($c['consultant_price'], $new)) {
                    $old037 = array_filter([$l['value'] ?? null, round(CatalogRepository::CONSULTANT_RATE_2026_NO_LINE * (float)$c['contractor_price'], 2), (float)$c['contractor_price']],
                        static fn($v): bool => $v !== null && $eq($c['consultant_price'], $v, 0.005));
                    if ($old037 === []) {
                        $why[] = "صف {$id} ({$code}): consultant_price الحالي {$c['consultant_price']} مش قيمة 037 ولا {$new}";
                        continue;
                    }
                    $snap[$id] ??= $c;
                    $plan[$id]['consultant_price'] = [(float)$c['consultant_price'], $new, $srcRef];
                    $sweep26[] = $id;
                }
            }
            // 2021: the effective price_2021 (after this migration's own changes above)
            $p21 = isset($plan[$id]) && array_key_exists('price_2021', $plan[$id]) ? $plan[$id]['price_2021'][1] : $c['price_2021'];
            if ($p21 !== null && !isset($plan[$id]['consultant_price_2021'])) {
                $k = trim((string)($c['code_2021'] ?? '')) !== '' ? (string)$c['code_2021'] : $code;
                if (isset($c21[$k])) {
                    $new = $c21[$k]['value'];
                    $srcRef = "2026_حساب كميات عقد 2026 النهائي.xlsx Cnslt21 صف {$c21[$k]['row']} عمود F = {$new}";
                } elseif (CatalogRepository::isNoConsultantGroup($k, 2021, $c)) {
                    $new = 0.0;
                    $srcRef = "كود 2021 {$k} مش في Cnslt21، ومن مجموعات بلا استشاري (المختبر، 101/102 مسح، 401 خدمات، 801000001-4، 900000001) = 0 — «القايمة الرسمية = صفر» (المالك 2026-12-09)";
                } else {
                    $new = round(CatalogRepository::CONSULTANT_RATE_2021 * (float)$p21, 4);
                    $srcRef = 'derived: 12% × contractor 2021';
                }
                $cur = $c['consultant_price_2021'];
                if ($cur === null || !$eq($cur, $new)) {
                    if ($cur !== null && !$eq($cur, round(CatalogRepository::CONSULTANT_RATE_2021 * (float)$p21, 4), 0.005)) {
                        $why[] = "صف {$id} ({$code} ← 2021 {$k}): consultant_price_2021 الحالي {$cur} مش قيمة 037 (12%) ولا {$new}";
                        continue;
                    }
                    $snap[$id] ??= $c;
                    $plan[$id]['consultant_price_2021'] = [$cur === null ? null : (float)$cur, $new, $srcRef];
                    $sweep21[] = $id;
                }
            }
        }
        foreach ($all as $c) {
            if ((string)$c['code_2021'] === '505020002') { // reported only — owner deciding (coordinator 2026-12-09)
                $r['notes'][] = "505020002 (صف {$c['id']}) مش في Cnslt21 ومش من مجموعات الصفر، فاستشاري 2021 فضل 12% = {$c['consultant_price_2021']} زي ما هو؛"
                    . ' بس الشهادة المعتمدة 252031455 (CV\\tests\\golden\\252031455.json) استشاريها 91.9، وده ما يطلعش غير لو 505020002 = 0 (لو 12% كانت 102.0). مستني قرار المالك، و038 ما غيرتهوش.';
            }
        }
        sort($sweep26);
        sort($sweep21);
        if ($why === [] && ($sweep26 !== M038_ZERO_2026_IDS || $sweep21 !== M038_ZERO_2021_IDS)) {
            $why[] = 'صفوف «القايمة الرسمية = صفر» مش المتوقعة: 2026 [' . implode(',', $sweep26) . '] و2021 [' . implode(',', $sweep21) . ']';
        }
        // ب10 lab unit text = PriceList212 (display only)
        foreach ($pdo->query('SELECT * FROM contract_items WHERE category = ' . $pdo->quote(CatalogRepository::LAB_CATEGORY) . ' ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $s = $src[(string)$c['code_2021']] ?? null;
            if ($s === null || $s['unit'] === '') {
                $why[] = "كود المختبر {$c['code_2021']} مش في PriceList212.csv";
                continue;
            }
            $snap[(int)$c['id']] ??= $c;
            if ((string)$c['unit'] === $s['unit']) {
                $r['already'][] = "{$c['id']} unit";
            } else {
                $plan[(int)$c['id']]['unit'] = [(string)$c['unit'], $s['unit'], "PriceList212.csv record {$s['record']}: الوحدة = {$s['unit']} (عرض بس)"];
            }
        }
        if ($why !== []) {
            throw new RuntimeException('nothing written: ' . implode(' | ', $why));
        }

        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        $totalsBefore = $totalsAll();
        $events = ['price_2021' => 'data.catalog_price_2021_corrected', 'consultant_price_2021' => 'data.catalog_consultant_2021_set',
            'consultant_price' => 'data.catalog_consultant_2026_set', 'unit' => 'data.catalog_unit_corrected'];
        foreach ($plan as $id => $fields) {
            foreach ($fields as $field => [$old, $new, $srcRef]) {
                $pdo->prepare("UPDATE contract_items SET {$field} = :v WHERE id = :id")->execute([':v' => $new, ':id' => $id]);
                $r['cells'][] = ['id' => $id, 'item_code' => (string)$snap[$id]['item_code'], 'code_2021' => (string)($snap[$id]['code_2021'] ?? ''), 'field' => $field, 'old' => $old, 'new' => $new, 'source' => $srcRef];
                $audit->log(null, $events[$field], $ownerId, 'admin', ['catalog_id' => $id, 'item_code' => (string)$snap[$id]['item_code'], 'code_2021' => $snap[$id]['code_2021'], $field => $old],
                    [$field => $new, 'source' => $srcRef, 'migration' => '038'], M038_REASON);
            }
        }

        // ---- orders: the re-priced rows only (a unit-only row has no price change)
        $set21 = [];
        $set26 = [];
        $find = $pdo->prepare('SELECT * FROM contract_items WHERE id = :id');
        foreach ($plan as $id => $fields) {
            $find->execute([':id' => $id]);
            $after = $find->fetch(PDO::FETCH_ASSOC);
            $code21 = trim((string)($snap[$id]['code_2021'] ?? '')) !== '' ? (string)$snap[$id]['code_2021'] : (string)$snap[$id]['item_code'];
            if (isset($fields['price_2021']) || isset($fields['consultant_price_2021'])) {
                $set21[] = ['catalog_id' => $id, 'item_code' => $code21, 'before' => $snap[$id], 'after' => $after];
            }
            if (isset($fields['consultant_price'])) {
                $set26[] = ['catalog_id' => $id, 'item_code' => (string)$snap[$id]['item_code'], 'before' => $snap[$id], 'after' => $after];
            }
        }
        if ($set21 !== [] || $set26 !== []) {
            $ids = array_values(array_unique(array_merge(array_column($set21, 'catalog_id'), array_column($set26, 'catalog_id'))));
            $codes = array_values(array_unique(array_merge(array_column($set21, 'item_code'), array_column($set26, 'item_code'))));
            $in = static fn(array $a): string => implode(',', array_fill(0, count($a), '?'));
            $os = $pdo->prepare('SELECT DISTINCT wo.* FROM work_orders wo INNER JOIN wo_boq_items b ON b.work_order_id = wo.id
                WHERE wo.deleted_at IS NULL AND (b.contract_item_id IN (' . $in($ids) . ') OR (b.contract_item_id IS NULL AND b.item_code IN (' . $in($codes) . '))) ORDER BY wo.id');
            $os->execute(array_merge($ids, $codes));
            $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
                + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");
            $rules = new RulesEngine($pdo);
            $tq = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
            $repriced = [];
            foreach ($os->fetchAll(PDO::FETCH_ASSOC) as $o) {
                $woId = (int)$o['id'];
                $lk->execute([':a' => $woId, ':b' => $woId]);
                $info = CatalogRepository::priceYearInfo($o);
                $set = $info['source'] === 'unknown' ? [] : ($info['year'] === 2021 ? $set21 : $set26);
                if ((string)$o['status'] === 'approved' || (int)$lk->fetchColumn() > 0 || $set === []) {
                    $r['locked'][] = $woId . ' (' . $o['wo_number'] . ', ' . ((string)$o['status'] === 'approved' ? 'معتمد' : ($set === [] ? 'سنة ' . $info['year'] . ' / ' . $info['source'] : 'نسخة / شهادة')) . ')';
                    continue;
                }
                $res = $boqRepo->repriceOrderForCatalogChanges($woId, $set, static function (array $x) use ($audit, $woId, $ownerId): void {
                    $audit->log($woId, 'boq.repriced', $ownerId, 'admin', $x['before'], $x['after'],
                        "إعادة تسعير بعد تصحيح أسعار الكتالوج (migration 038، قائمة {$x['year']}): {$x['updated']} صف للبنود المصححة بس");
                }, $info['year']);
                $boqRepo->recalculateTotals($woId);
                if ($res['updated'] > 0) {
                    $rules->evaluate($woId);
                }
                foreach ($res['skipped'] as $sk) {
                    $r['skipped'][] = ['order' => $woId] + $sk;
                }
                $tq->execute([':id' => $woId]);
                $now = $tq->fetch(PDO::FETCH_ASSOC);
                $repriced[$woId] = true;
                $r['orders'][] = ['id' => $woId, 'wo_number' => (string)$o['wo_number'], 'year' => $info['year'], 'status' => (string)$o['status'], 'updated' => $res['updated'],
                    'rows' => $res['after']['rows'] ?? [], 'rows_before' => $res['before']['rows'] ?? [],
                    'before' => $totalsBefore[$woId], 'after' => [round((float)$now['contractor_total'], 2), round((float)$now['consultant_total'], 2)]];
            }
            $moved = [];
            foreach ($totalsAll() as $id => $tt) {
                if (!isset($repriced[$id]) && ($totalsBefore[$id] ?? null) !== $tt) {
                    $moved[] = $id . ': ' . json_encode($totalsBefore[$id] ?? null) . ' → ' . json_encode($tt);
                }
            }
            if ($moved !== []) {
                throw new RuntimeException('totals of orders outside the repriced set moved — rolled back: ' . implode(' | ', $moved));
            }
        }
        $audit->log(null, 'data.migration_038', $ownerId, 'admin', ['cells' => count($r['cells'])],
            ['cells' => count($r['cells']), 'schema' => $r['schema'],
             'orders' => array_map(static fn(array $o): array => array_intersect_key($o, array_flip(['id', 'wo_number', 'updated', 'before', 'after'])), $r['orders']),
             'untouched' => $r['locked']], M038_REASON);
    }

    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    foreach (array_reverse($widened) as $cp) {
        $pdo->exec($cp['narrow']); // lossless: the data written with 4 decimals was rolled back
    }
    fwrite(STDERR, 'MIGRATION 038 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
if ($dryRun) {
    foreach (array_reverse($widened) as $cp) {
        $pdo->exec($cp['narrow']);
    }
}
$changed = count($r['cells']);
$recalc = count(array_filter($r['orders'], static fn(array $o): bool => $o['updated'] > 0));
$n = static fn($v, int $d = 2): string => $v === null ? 'NULL' : (is_numeric($v) ? number_format((float)$v, $d) : (string)$v);

$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration038', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $L = ['# Migration 038 — بقايا مسح الكتالوج بعد 037 + «القايمة الرسمية = صفر»', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (الأعمدة اتوسعت، البيانات اتطبقت واتقاست واترجعت، والأعمدة رجعت زي ما كانت)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- حالة القاعدة قبل التشغيل: ' . ($r['state'] === 'before' ? 'قبل 038' : 'متطبق من قبل (ولا تغيير)'),
        '- الأعمدة: ' . ($r['schema'] === [] ? 'مفيش تغيير (decimal(14,4) من قبل)' : implode('، ', $r['schema'])) . '. إجمالي السطر فضل decimal(14,2) (الكمية × السعر متقرب لرقمين).', ''];
    $L[] = '## أوامر العمل (قبل ← بعد)';
    $L[] = '';
    if ($r['orders'] === []) {
        $L[] = '- مفيش أمر مفتوح عليه سطر من البنود اللي سعرها اتغير.';
    } else {
        $L[] = '| الأمر | الرقم | السنة | الحالة | سطور اتسعّرت | المقاول قبل | المقاول بعد | الاستشاري قبل | الاستشاري بعد | الفرق |';
        $L[] = '|---:|---|---|---|---:|---:|---:|---:|---:|---:|';
        foreach ($r['orders'] as $o) {
            $L[] = "| {$o['id']} | {$o['wo_number']} | {$o['year']} | {$o['status']} | {$o['updated']} | {$n($o['before'][0])} | {$n($o['after'][0])} | {$n($o['before'][1])} | {$n($o['after'][1])} | "
                . sprintf('%+.2f / %+.2f', $o['after'][0] - $o['before'][0], $o['after'][1] - $o['before'][1]) . ' |';
        }
        foreach ($r['orders'] as $o) {
            foreach ($o['rows'] as $i => $x) {
                $b = $o['rows_before'][$i] ?? [];
                $L[] = "- الأمر {$o['id']} سطر {$x['id']} ({$x['item_code']}): المقاول {$n($b['contractor_unit_price'] ?? null)} ← {$n($x['contractor_unit_price'])}، الاستشاري {$n($b['consultant_unit_price'] ?? null, 4)} ← {$n($x['consultant_unit_price'], 4)}";
            }
        }
    }
    $L[] = '- أوامر ما اتلمستش (معتمدة / بنسخة / بشهادة / سنة مش معروفة): ' . ($r['locked'] === [] ? 'مفيش' : implode('، ', $r['locked'])) . '.';
    foreach ($r['skipped'] as $s) {
        $L[] = "- سطر #{$s['id']} على الأمر {$s['order']} ({$s['item_code']}) اتساب: " . implode('، ', $s['reasons']) . '.';
    }
    $L[] = '- كل الأوامر التانية: الإجماليات زي ما هي (اتقاست قبل وبعد). سطور المختبر على أمر 172 وسعر مقاول المختبر (1856-1872) ما اتلمسوش (قرار المالك معلّق).';
    $L[] = '';
    $L[] = '## الخانات اللي اتغيرت (' . $changed . ')';
    $L[] = '';
    $L[] = '| صف | كود 2026 | كود 2021 | الحقل | قبل | بعد | المصدر |';
    $L[] = '|---:|---|---|---|---:|---:|---|';
    foreach ($r['cells'] as $x) {
        $d = in_array($x['field'], ['consultant_price_2021', 'consultant_price'], true) ? 4 : 2;
        $L[] = "| {$x['id']} | {$x['item_code']} | {$x['code_2021']} | {$x['field']} | {$n($x['old'], $d)} | {$n($x['new'], $d)} | " . str_replace('|', '¦', $x['source']) . ' |';
    }
    if ($r['already'] !== []) {
        $L[] = '';
        $L[] = '- متصحح من قبل: ' . implode('، ', $r['already']) . '.';
    }
    foreach ($r['notes'] as $x) {
        $L[] = '- ' . $x;
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back) ' : 'APPLIED ') . "MIGRATION 038 on DB={$dbName}: changed={$changed} recalculated={$recalc} state={$r['state']}"
    . ' schema=' . count($r['schema']) . ' orders_seen=' . count($r['orders']) . ' untouched_orders=' . count($r['locked']) . "\n";
echo 'report: ' . $reportFile . "\n";
