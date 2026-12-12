<?php
declare(strict_types=1);

/**
 * MI PRO Migration 037 — consultant price = a percentage of the contractor price, per contract year, and the shifted
 * 2021 contractor prices (docs/audit_102000003_prices_2026-12-09.md + the owner's decisions of 2026-12-09:
 * «سعر الاستشاري اصلا فهو نسبة بتتحسب علي سعر المقاول»; 2026 rows without a consultant line = 8 %).
 *
 *   1. price_2021 of 17 catalog rows that carried the price of ANOTHER 2021 code (the item_code shift of the old importer;
 *      price_2021_unclear in docs/audits/2021_catalog_exceptions.csv — that file is not edited, the resolution is in the
 *      report). Before writing, every value is checked against BOTH PriceList212.csv (SHA-256; column «إدارة كهرباء جدة»)
 *      and the 2021 contract file (SHA-256; Sheet1 «سعر الشراء», the recorded row): the 2021 code, the unit, a fragment
 *      of the description and the price. Any difference = nothing is written (exit 1). A catalog row must carry its old
 *      value (or already the new one).
 *   2. consultant_price_2021 of those 17 rows = 12 % × the corrected price (= the Cnslt21 value where the code is listed);
 *      written only when it is NULL or still 12 % of the OLD (shifted) price, else refused.
 *   3. consultant_price_2021 of every other active 2021 row without one (no Cnslt21 line) = ROUND(12 % × price_2021, 4):
 *      «derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows)». 4 decimals like Cnslt21 itself
 *      (301010307 = 0.0240): the percentage items 801000001 / 801000003 would lose their value at 2 decimals.
 *      A lab item (CatalogRepository::isLabItem — the catalog's lab category) = 0: «owner rule 2026-12-09: no supervision
 *      % on lab items; official form #N/A = 0» (its 2026 consultant price is already 0 in «عقد الأستشاري»).
 *   4. consultant_price (2026) of the 22 rows without a line in «عقد الأستشاري» 2026 that carry the contractor price
 *      (the copy of the old importer) = ROUND(rate × contractor_price, 2), rate = 8 % (owner decision 2026-12-09) or
 *      --rate-2026=<x>. Written only while it equals the contractor price (or already the rate), else refused.
 *      928-930 (801000001-3, percentage items) stay consultant = contractor, as the list does for its percentage items.
 *   5. Orders: the lines of these rows on open orders are repriced through the catalog-change repricer
 *      (BoqRepository::repriceOrderForCatalogChanges, with the order's price year): only the rows of the changed items,
 *      only while they still carry the price they were given before (a hand-set price is kept and reported; an
 *      approved_locked line is never touched), then BoqRepository::recalculateTotals and the rules. Approved /
 *      versioned / certified orders are never touched. Every other order's totals must be unchanged, else everything is
 *      rolled back. «Before» of a 2021 row without consultant_price_2021 has two readings, both tried in turn: what this
 *      code gives (12 % × the old price_2021, lab 0) and what the old code gave (the 2026 consultant price — the fallback
 *      this batch removes), so the lines priced either way move to the 2021 rate.
 *
 * Applied once (audit data.migration_037): a re-run writes and checks nothing. --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration037_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/037_consultant_price_no_supervision.php [--dry-run] [--rate-2026=<0..1>]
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
$rate2026 = CatalogRepository::CONSULTANT_RATE_2026_NO_LINE;
foreach ($argv ?? [] as $arg) {
    if (str_starts_with((string)$arg, '--rate-2026=')) {
        $v = substr((string)$arg, 12);
        if (!is_numeric($v) || (float)$v <= 0 || (float)$v > 1) {
            fwrite(STDERR, "--rate-2026 must be a number in (0, 1].\n");
            exit(1);
        }
        $rate2026 = (float)$v;
    }
}
$rate2021 = CatalogRepository::CONSULTANT_RATE_2021;

const M037_SPEC = 'docs/audit_102000003_prices_2026-12-09.md';
const M037_REASON = 'سعر الاستشاري نسبة من سعر المقاول حسب عقد الأمر (قرار المالك 2026-12-09) + أسعار مقاول 2021 المزاحة من المصادر المتفقة';
const M037_PRICELIST = 'C:\\Users\\ibrha\\OneDrive\\horus-maqawelona-fresh\\csv_export\\PriceList212.csv';
const M037_PRICELIST_SHA256 = '3866beea46b65d43f4c5154abd307ec01fa608d89a799b298f507a31fcc8485a';
const M037_CONTRACT = 'D:\\HORUS ACOS\\HORUS_ASSETS_VAULT\\02_CONTRACT_PRICES_BOQ\\contract-sources\\2021_عقد الكهرباء.xlsx';
const M037_CONTRACT_SHA256 = '7017f65bd0cad641488de60793b6fdeba09d5ff0709205436e1775a458d50df8';
const M037_SRC_2021 = 'derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows)';
const M037_SRC_LAB = 'owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0';
/**
 * The price_2021 corrections. frag = a fragment of the official description (PriceList212 / contract file), cat = of
 * the catalog description — both compared with every space, bidi mark and tatweel removed. sheet1 = the row of the
 * 2021 contract file. cnslt21 = [row, value] of the code in Cnslt21 (null = not listed → 12 % derived).
 */
const M037_PRICE_FIXES = [
    ['id' => 795, 'item_code' => '603000024', 'code_2021' => '603000021', 'unit' => 'M2', 'old' => 122.00, 'new' => 1069.00, 'sheet1' => 743, 'frag' => 'للجدرانوالاسطحوالاسقفداخلغرفالتفتيش', 'cat' => 'للجدرانوالاسطحوالاسقفداخلغرفالتفتيش', 'cnslt21' => [830, 128.28]],
    ['id' => 640, 'item_code' => '401000020', 'code_2021' => '401000017', 'unit' => 'EA', 'old' => 467.00, 'new' => 968.00, 'sheet1' => 611, 'frag' => 'عدد(2)فنيكهرباءمعسيارة', 'cat' => 'عدد(2)فنيكهرباءمعسيارة', 'cnslt21' => null],
    ['id' => 641, 'item_code' => '401000021', 'code_2021' => '401000018', 'unit' => 'EA', 'old' => 479.00, 'new' => 1757.00, 'sheet1' => 612, 'frag' => 'عدد(2)فنيكهرباءوعدد(1)مشغل', 'cat' => 'عدد(2)فنيكهرباءوعدد(1)مشغل', 'cnslt21' => null],
    ['id' => 642, 'item_code' => '401000022', 'code_2021' => '401000019', 'unit' => 'EA', 'old' => 120.00, 'new' => 731.00, 'sheet1' => 613, 'frag' => 'عدد(1)مهندسكهرباء', 'cat' => 'مهندسكهرباء', 'cnslt21' => null],
    ['id' => 643, 'item_code' => '401000023', 'code_2021' => '401000020', 'unit' => 'EA', 'old' => 474.00, 'new' => 467.00, 'sheet1' => 614, 'frag' => 'توجيهاعطالبإمكانياتتشملعدد(1)فنيكهرباء', 'cat' => 'فنيكهرباءعدد(1)', 'cnslt21' => null],
    ['id' => 644, 'item_code' => '401000024', 'code_2021' => '401000021', 'unit' => 'EA', 'old' => 1021.00, 'new' => 479.00, 'sheet1' => 615, 'frag' => 'فنيتشغيلمولدات', 'cat' => 'فنيتشغيلمولدات', 'cnslt21' => null],
    ['id' => 423, 'item_code' => '306010005', 'code_2021' => '306010004', 'unit' => 'M2', 'old' => 112.00, 'new' => 86.00, 'sheet1' => 412, 'frag' => 'كشطوإعادةالسفلتةباستخدامالفرادة', 'cat' => 'كشطوإعادةالسفلتةباستخدامالفرادة', 'cnslt21' => [494, 10.32]],
    ['id' => 628, 'item_code' => '401000008', 'code_2021' => '401000023', 'unit' => 'H', 'old' => 66.00, 'new' => 474.00, 'sheet1' => 617, 'frag' => 'توفيرمولدكهربائي>300ك.و<=500ك.و', 'cat' => 'توفيرمولدكهربائي>300ك.و<=500ك.و', 'cnslt21' => null],
    ['id' => 629, 'item_code' => '401000009', 'code_2021' => '401000024', 'unit' => 'H', 'old' => 42.00, 'new' => 1021.00, 'sheet1' => 618, 'frag' => 'توفيرمولدكهربائي>500ك.و<=1000ك.و', 'cat' => 'توفيرمولدكهربائي>500ك.و<=1000ك.و', 'cnslt21' => null],
    ['id' => 630, 'item_code' => '401000010', 'code_2021' => '401000007', 'unit' => 'EA', 'old' => 40.00, 'new' => 162.00, 'sheet1' => 601, 'frag' => 'مدوتوصيلوصلةعبورمؤقتةداخلمعداتج.منخفض', 'cat' => 'مدوتوصيلوصلةعبورمؤقتةداخلمعداتج.منخفض', 'cnslt21' => null],
    ['id' => 634, 'item_code' => '401000014', 'code_2021' => '401000011', 'unit' => 'M', 'old' => 627.00, 'new' => 24.00, 'sheet1' => 605, 'frag' => 'المؤمنمنقبلالشركة', 'cat' => 'المؤمنمنقبلالشركة', 'cnslt21' => null],
    ['id' => 635, 'item_code' => '401000015', 'code_2021' => '401000012', 'unit' => 'M', 'old' => 297.00, 'new' => 44.00, 'sheet1' => 606, 'frag' => 'المؤمنمنقبلالمقاول', 'cat' => 'المؤمنمنقبلالمقاول', 'cnslt21' => null],
    ['id' => 639, 'item_code' => '401000019', 'code_2021' => '401000016', 'unit' => 'M3', 'old' => 731.00, 'new' => 59.00, 'sheet1' => 610, 'frag' => 'إزالةوترحيلالمخلفات/الكثبانمنالمواقعالقائمة', 'cat' => 'إزالةوترحيلالمخلفات/الكثبانمنالمواقعالقائمة', 'cnslt21' => [690, 7.08]],
    ['id' => 779, 'item_code' => '603000008', 'code_2021' => '603000005', 'unit' => 'EA', 'old' => 114.00, 'new' => 334.00, 'sheet1' => 727, 'frag' => 'فصلأوتوصيلوصلاتفرعيةج.متوسطفيغرفةالتفتيش', 'cat' => 'فصلأوتوصيلوصلاتفرعيةج.متوسطفيغرفةالتفتيش', 'cnslt21' => null],
    ['id' => 784, 'item_code' => '603000013', 'code_2021' => '603000010', 'unit' => 'EA', 'old' => 203.00, 'new' => 1214.00, 'sheet1' => 732, 'frag' => 'تعديلمستوىفتحةغطاءغرفةالتفتيشالقائمة', 'cat' => 'تعديلمستوىفتحةغطاءغرفةالتفتيشالقائمة', 'cnslt21' => [819, 145.68]],
    ['id' => 801, 'item_code' => '603000030', 'code_2021' => '603000027', 'unit' => 'M3', 'old' => 237.00, 'new' => 31.00, 'sheet1' => 749, 'frag' => 'شفطمياهداخلغرفةالتفتيشوضخهامباشرة', 'cat' => 'شفطمياهداخلغرفةالتفتيشوضخهامباشرة', 'cnslt21' => [836, 3.72]],
    ['id' => 802, 'item_code' => '603000031', 'code_2021' => '603000028', 'unit' => 'M3', 'old' => 58.00, 'new' => 45.00, 'sheet1' => 750, 'frag' => 'شفطمياهداخلغرفةتفتيشونقلهابصهاريج', 'cat' => 'شفطمياهداخلغرفةتفتيشونقلهابصهاريج', 'cnslt21' => [837, 5.40]],
];
/** 2026 rows without a line in «عقد الأستشاري» 2026 that carry the contractor price (the audit's list minus 928-930). */
const M037_ROWS_2026 = [16, 17, 18, 19, 20, 21, 22, 23, 622, 623, 624, 625, 640, 641, 642, 643, 644, 645, 665, 666, 667, 935];

foreach (['contract_items', 'work_orders', 'wo_boq_items', 'audit_events', 'wo_versions', 'wo_financial_lifecycle'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

$norm = static fn(string $s): string => (string)preg_replace('/[\s\x{200E}\x{200F}\x{202A}-\x{202E}\x{0640}]+/u', '', $s);
$p2 = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
$eq = static fn($a, $b, float $tol = 0.00005): bool => $a !== null && $b !== null && abs((float)$a - (float)$b) < $tol;
$totalsAll = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $out[(int)$o['id']] = [round((float)$o['contractor_total'], 2), round((float)$o['consultant_total'], 2)];
    }
    return $out;
};

/** @return array<string, array{record:int, unit:string, desc:string, price:?float}> PriceList212.csv by 2021 code */
$readPriceList = static function () use ($norm): array {
    if (!is_file(M037_PRICELIST) || hash_file('sha256', M037_PRICELIST) !== M037_PRICELIST_SHA256) {
        throw new RuntimeException('PriceList212.csv missing or its SHA-256 differs (' . M037_PRICELIST . ') — nothing written.');
    }
    $fh = fopen(M037_PRICELIST, 'rb');
    $header = fgetcsv($fh, 0, ',', '"', '');
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);
    $jeddah = array_keys(array_filter($header, static fn($h): bool => $norm((string)$h) === $norm('إدارة كهرباء جدة')));
    if (count($jeddah) !== 1 || trim((string)$header[0]) !== 'رقم البند') {
        throw new RuntimeException('PriceList212.csv header not as expected (رقم البند / إدارة كهرباء جدة) — nothing written.');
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
/** @return array<string, array{row:int, unit:string, desc:string, price:?float}> the 2021 contract file (Sheet1) by code */
$readContract = static function () use ($norm): array {
    if (!is_file(M037_CONTRACT) || hash_file('sha256', M037_CONTRACT) !== M037_CONTRACT_SHA256) {
        throw new RuntimeException('2021 contract file missing or its SHA-256 differs (' . M037_CONTRACT . ') — nothing written.');
    }
    $out = [];
    foreach (SimpleXlsx::readFile(M037_CONTRACT, 'xlsx') as $i => $r) {
        $code = trim((string)($r[0] ?? ''));
        if (str_starts_with($code, '21/')) {
            $v = preg_replace('/[^0-9.]/', '', (string)($r[10] ?? ''));
            $out[substr($code, 3)] = ['row' => $i + 1, 'unit' => trim((string)($r[3] ?? '')), 'desc' => $norm((string)($r[1] ?? '') . '|' . (string)($r[2] ?? '')),
                'price' => is_numeric($v) ? (float)$v : null];
        }
    }
    return $out;
};

$r = ['state' => '', 'cells' => [], 'already' => [], 'orders' => [], 'locked' => [], 'skipped' => []];
$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);

$pdo->beginTransaction();
try {
    $done = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_037'")->fetchColumn();
    $r['state'] = $done > 0 ? 'already' : 'before';

    if ($r['state'] === 'before') {
        $src = $readPriceList();
        $con = $readContract();
        $row = $pdo->prepare('SELECT * FROM contract_items WHERE id = :id FOR UPDATE');
        $why = [];
        $plan = [];   // id => [field => [old, new, source]]
        $snap = [];   // id => catalog row before any write
        $fixIds = [];
        // ---- 1 / 2. checks of the shifted 2021 prices and their consultant price
        foreach (M037_PRICE_FIXES as $f) {
            $fixIds[$f['id']] = true;
            $row->execute([':id' => $f['id']]);
            $c = $row->fetch(PDO::FETCH_ASSOC);
            $s = $src[$f['code_2021']] ?? null;
            $k = $con[$f['code_2021']] ?? null;
            if (!is_array($c) || (string)$c['item_code'] !== $f['item_code'] || (string)$c['code_2021'] !== $f['code_2021'] || (int)$c['is_active'] !== 1
                || (string)$c['unit'] !== $f['unit'] || !str_contains($norm((string)$c['description']), $f['cat'])) {
                $why[] = "صف الكتالوج {$f['id']} مش هو {$f['item_code']} / 2021 {$f['code_2021']} / {$f['unit']} («" . (is_array($c) ? mb_substr((string)$c['description'], 0, 40) : '—') . '»)';
                continue;
            }
            if ($s === null || $s['unit'] !== $f['unit'] || !str_contains($s['desc'], $f['frag']) || !$eq($s['price'], $f['new'], 0.005)) {
                $why[] = "PriceList212.csv للكود {$f['code_2021']} مش مطابق (" . json_encode($s === null ? null : ['record' => $s['record'], 'unit' => $s['unit'], 'price' => $s['price']], JSON_UNESCAPED_UNICODE) . " ≠ {$f['new']} / {$f['unit']})";
                continue;
            }
            if ($k === null || $k['row'] !== $f['sheet1'] || $k['unit'] !== $f['unit'] || !str_contains($k['desc'], $f['frag']) || !$eq($k['price'], $f['new'], 0.005)) {
                $why[] = "ملف عقد 2021 للكود 21/{$f['code_2021']} مش مطابق (" . json_encode($k === null ? null : ['row' => $k['row'], 'unit' => $k['unit'], 'price' => $k['price']], JSON_UNESCAPED_UNICODE) . " ≠ Sheet1!K{$f['sheet1']} = {$f['new']} / {$f['unit']})";
                continue;
            }
            $consNew = round($rate2021 * $f['new'], 4);
            if ($f['cnslt21'] !== null && !$eq($f['cnslt21'][1], $consNew)) {
                $why[] = "Cnslt21 صف {$f['cnslt21'][0]} ({$f['cnslt21'][1]}) مش 12 % من {$f['new']} — الكود {$f['code_2021']}";
                continue;
            }
            $snap[$f['id']] = $c;
            $srcRef = 'PriceList212.csv record ' . $s['record'] . ' (fgetcsv count, header = 1), «إدارة كهرباء جدة» = ' . $f['new'] . ' · 2021_عقد الكهرباء.xlsx Sheet1!K' . $k['row'] . ' = ' . $f['new'];
            $cur = $p2($c['price_2021']);
            if ($eq($cur, $f['new'], 0.005)) {
                $r['already'][] = "{$f['id']} price_2021";
            } elseif ($eq($cur, $f['old'], 0.005)) {
                $plan[$f['id']]['price_2021'] = [$f['old'], $f['new'], $srcRef];
            } else {
                $why[] = "صف {$f['id']} ({$f['code_2021']}): price_2021 الحالي " . var_export($cur, true) . " مش {$f['old']} ولا {$f['new']}";
                continue;
            }
            $cc = $c['consultant_price_2021'];
            $consSrc = $f['cnslt21'] !== null ? "Cnslt21 صف {$f['cnslt21'][0]} = {$f['cnslt21'][1]} (= 12 % × {$f['new']})" : M037_SRC_2021 . " × {$f['new']}";
            if ($eq($cc, $consNew)) {
                $r['already'][] = "{$f['id']} consultant_price_2021";
            } elseif ($cc === null || $eq($cc, round($rate2021 * $f['old'], 4))) {
                $plan[$f['id']]['consultant_price_2021'] = [$cc === null ? null : (float)$cc, $consNew, $consSrc . ($cc === null ? '' : ' — القديم كان 12 % من السعر المزاح ' . $f['old'])];
            } else {
                $why[] = "صف {$f['id']}: consultant_price_2021 الحالي {$cc} مش 12 % من {$f['old']} ولا من {$f['new']}";
            }
        }
        // ---- 3. every other 2021 row without a consultant price: 12 % × price_2021
        foreach ($pdo->query("SELECT * FROM contract_items WHERE is_active = 1 AND code_2021 IS NOT NULL AND code_2021 <> '' AND price_2021 IS NOT NULL
            AND consultant_price_2021 IS NULL ORDER BY id FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (isset($fixIds[(int)$c['id']])) {
                continue;
            }
            $snap[(int)$c['id']] = $c;
            $plan[(int)$c['id']]['consultant_price_2021'] = CatalogRepository::isLabItem($c)
                ? [null, 0.0, M037_SRC_LAB]
                : [null, round($rate2021 * (float)$c['price_2021'], 4), M037_SRC_2021 . ' × ' . $p2($c['price_2021'])];
        }
        // ---- 4. 2026: the rows without a consultant line that carry the contractor price
        $src26 = 'derived: ' . rtrim(rtrim(number_format($rate2026 * 100, 2, '.', ''), '0'), '.') . '% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list)';
        foreach (M037_ROWS_2026 as $id) {
            $row->execute([':id' => $id]);
            $c = $row->fetch(PDO::FETCH_ASSOC);
            if (!is_array($c) || (int)$c['is_active'] !== 1 || trim((string)$c['unit']) === '%' || CatalogRepository::isLabItem($c)) {
                $why[] = "صف 2026 {$id} مش نشط أو بند نسبة أو بند مختبر";
                continue;
            }
            $new = round($rate2026 * (float)$c['contractor_price'], 2);
            if ($eq($c['consultant_price'], $new, 0.005)) {
                $r['already'][] = "{$id} consultant_price";
            } elseif ($eq($c['consultant_price'], $c['contractor_price'], 0.005)) {
                $snap[$id] ??= $c;
                $plan[$id]['consultant_price'] = [(float)$c['consultant_price'], $new, $src26 . ' × ' . $p2($c['contractor_price'])];
            } else {
                $why[] = "صف 2026 {$id} ({$c['item_code']}): consultant_price الحالي {$c['consultant_price']} مش سعر المقاول ({$c['contractor_price']}) ولا {$new}";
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

        // ---- writes (one audit event per cell)
        $events = ['price_2021' => 'data.catalog_price_2021_corrected', 'consultant_price_2021' => 'data.catalog_consultant_2021_set', 'consultant_price' => 'data.catalog_consultant_2026_set'];
        foreach ($plan as $id => $fields) {
            foreach ($fields as $field => [$old, $new, $srcRef]) {
                $pdo->prepare("UPDATE contract_items SET {$field} = :v WHERE id = :id")->execute([':v' => $new, ':id' => $id]);
                $r['cells'][] = ['id' => $id, 'item_code' => (string)$snap[$id]['item_code'], 'code_2021' => (string)($snap[$id]['code_2021'] ?? ''), 'field' => $field, 'old' => $old, 'new' => $new, 'source' => $srcRef];
                $audit->log(null, $events[$field], $ownerId, 'admin', ['catalog_id' => $id, 'item_code' => (string)$snap[$id]['item_code'], 'code_2021' => $snap[$id]['code_2021'], $field => $old],
                    [$field => $new, 'source' => $srcRef, 'migration' => '037'], M037_REASON . ' (' . M037_SPEC . ')');
            }
        }

        // ---- 5. orders
        if ($plan !== []) {
            $ids = array_keys($plan);
            $find = $pdo->prepare('SELECT * FROM contract_items WHERE id = :id');
            // 2021 «before» has two readings for a row without consultant_price_2021: what this code gives (12 % × the old
            // price_2021, lab 0) and what the old code gave (the 2026 consultant price — the fallback removed here). A 2021
            // order is repriced with the first, then with the second: a line is moved only while it carries one of them.
            $set21 = [];
            $set21old = [];
            $set26 = [];
            foreach ($ids as $id) {
                $find->execute([':id' => $id]);
                $after = $find->fetch(PDO::FETCH_ASSOC);
                if (isset($plan[$id]['price_2021']) || isset($plan[$id]['consultant_price_2021'])) {
                    $set21[] = ['catalog_id' => $id, 'item_code' => (string)$snap[$id]['code_2021'], 'before' => $snap[$id], 'after' => $after];
                    if ($snap[$id]['consultant_price_2021'] === null) {
                        $set21old[] = ['catalog_id' => $id, 'item_code' => (string)$snap[$id]['code_2021'],
                            'before' => ['consultant_price_2021' => $snap[$id]['consultant_price']] + $snap[$id], 'after' => $after];
                    }
                }
                if (isset($plan[$id]['consultant_price'])) {
                    $set26[] = ['catalog_id' => $id, 'item_code' => (string)$snap[$id]['item_code'], 'before' => $snap[$id], 'after' => $after];
                }
            }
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
                $passes = $info['source'] === 'unknown' ? [] : array_values(array_filter($info['year'] === 2021 ? [$set21, $set21old] : [$set26]));
                $set = $passes[0] ?? [];
                if ((string)$o['status'] === 'approved' || (int)$lk->fetchColumn() > 0 || $set === []) {
                    $r['locked'][] = $woId . ' (' . $o['wo_number'] . ', ' . ((string)$o['status'] === 'approved' ? 'معتمد' : ($set === [] ? 'سنة ' . $info['year'] . ' / ' . $info['source'] : 'نسخة / شهادة')) . ')';
                    continue;
                }
                $rowsB = [];
                $rowsA = [];
                $skipped = [];
                foreach ($passes as $set) {
                    $res = $boqRepo->repriceOrderForCatalogChanges($woId, $set, static function (array $x) use ($audit, $woId, $ownerId): void {
                        $audit->log($woId, 'boq.repriced', $ownerId, 'admin', $x['before'], $x['after'],
                            "إعادة تسعير بعد تصحيح أسعار الكتالوج (migration 037، قائمة {$x['year']}): {$x['updated']} صف للبنود المصححة بس");
                    }, $info['year']);
                    foreach ($res['before']['rows'] ?? [] as $i => $x) {
                        $rowsB[$x['id']] ??= $x;
                        $rowsA[$x['id']] = $res['after']['rows'][$i];
                    }
                    $skipped = $res['skipped']; // the last pass sees every line as it ends
                }
                $boqRepo->recalculateTotals($woId);
                if ($rowsA !== []) {
                    $rules->evaluate($woId);
                }
                foreach ($skipped as $sk) {
                    $r['skipped'][] = ['order' => $woId] + $sk;
                }
                $tq->execute([':id' => $woId]);
                $now = $tq->fetch(PDO::FETCH_ASSOC);
                $repriced[$woId] = true;
                $r['orders'][] = ['id' => $woId, 'wo_number' => (string)$o['wo_number'], 'year' => $info['year'], 'status' => (string)$o['status'], 'updated' => count($rowsA),
                    'rows' => array_values($rowsA), 'rows_before' => array_values($rowsB),
                    'before' => $totalsBefore[$woId], 'after' => [round((float)$now['contractor_total'], 2), round((float)$now['consultant_total'], 2)]];
            }
            // money gate: every other order is unchanged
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
        $audit->log(null, 'data.migration_037', $ownerId, 'admin', ['cells' => count($r['cells'])],
            ['cells' => count($r['cells']), 'rate_2021' => $rate2021, 'rate_2026' => $rate2026,
             'orders' => array_map(static fn(array $o): array => array_intersect_key($o, array_flip(['id', 'wo_number', 'updated', 'before', 'after'])), $r['orders']),
             'untouched' => $r['locked']], M037_REASON . ' (' . M037_SPEC . ')');
    }

    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 037 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$changed = count($r['cells']);
$recalc = count(array_filter($r['orders'], static fn(array $o): bool => $o['updated'] > 0));
$n = static fn($v, int $d = 2): string => $v === null ? 'NULL' : number_format((float)$v, $d);

// ---- markdown report (a re-run on the applied state keeps the report of the run that changed the data)
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration037', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $L = ['# Migration 037 — سعر الاستشاري نسبة من سعر المقاول (2021 = 12 %، 2026 بدون سطر = ' . ($rate2026 * 100) . ' %) + أسعار 2021 المزاحة', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- المرجع: `' . M037_SPEC . '` + قرارات المالك 2026-12-09 («سعر الاستشاري نسبة بتتحسب على سعر المقاول»؛ 2026 بدون سطر = 8 %).',
        '- القاعدة لكل سنة: 2021 = Cnslt21 = 12 % بالظبط من PriceList212 على الـ 788 بند (عمود H = F/G في الشيت)، والبند اللي مش فيها = 12 % × سعر المقاول 2021.'
        . ' 2026 = «عقد الأستشاري» قائمة لكل بند (0.4-8 %، من غير نسبة منصوص عليها)، والبند اللي ملوش سطر = ' . ($rate2026 * 100) . ' % × سعر المقاول 2026 (قرار المالك)، وبنود النسبة (%) استشاريها = سعر المقاول زي القائمة.',
        '- حالة القاعدة قبل التشغيل: ' . ($r['state'] === 'before' ? 'قبل 037' : 'متطبق من قبل (ولا تغيير)'), ''];
    $L[] = '## أوامر العمل (قبل ← بعد)';
    $L[] = '';
    if ($r['orders'] === []) {
        $L[] = '- مفيش أمر مفتوح عليه سطر من البنود دي.';
    } else {
        $L[] = '| الأمر | الرقم | السنة | الحالة | سطور اتسعّرت | المقاول قبل | المقاول بعد | الاستشاري قبل | الاستشاري بعد | الفرق |';
        $L[] = '|---:|---|---|---|---:|---:|---:|---:|---:|---:|';
        foreach ($r['orders'] as $o) {
            $L[] = "| {$o['id']} | {$o['wo_number']} | {$o['year']} | {$o['status']} | {$o['updated']} | {$n($o['before'][0])} | {$n($o['after'][0])} | {$n($o['before'][1])} | {$n($o['after'][1])} | "
                . sprintf('%+.2f / %+.2f', $o['after'][0] - $o['before'][0], $o['after'][1] - $o['before'][1]) . ' |';
        }
        $L[] = '';
        $L[] = '| الأمر | السطر | البند | المقاول قبل ← بعد | الاستشاري قبل ← بعد |';
        $L[] = '|---:|---:|---|---|---|';
        foreach ($r['orders'] as $o) {
            foreach ($o['rows'] as $i => $x) {
                $b = $o['rows_before'][$i] ?? [];
                $L[] = "| {$o['id']} | {$x['id']} | {$x['item_code']} | {$n($b['contractor_unit_price'] ?? null)} ← {$n($x['contractor_unit_price'])} | {$n($b['consultant_unit_price'] ?? null)} ← {$n($x['consultant_unit_price'])} |";
            }
        }
    }
    $L[] = '';
    $L[] = '- أوامر ما اتلمستش (معتمدة / بنسخة / بشهادة / سنة مش معروفة): ' . ($r['locked'] === [] ? 'مفيش' : implode('، ', $r['locked'])) . '.';
    foreach ($r['skipped'] as $s) {
        $L[] = "- سطر #{$s['id']} على الأمر {$s['order']} ({$s['item_code']}) اتساب: " . implode('، ', $s['reasons']) . '.';
    }
    $L[] = '- كل الأوامر التانية: الإجماليات زي ما هي (اتقاست قبل وبعد).';
    $L[] = '';
    $L[] = '## الخانات اللي اتغيرت (' . $changed . ')';
    $L[] = '';
    $L[] = '| صف | كود 2026 | كود 2021 | الحقل | قبل | بعد | المصدر |';
    $L[] = '|---:|---|---|---|---:|---:|---|';
    foreach ($r['cells'] as $x) {
        $d = $x['field'] === 'consultant_price_2021' ? 4 : 2;
        $L[] = "| {$x['id']} | {$x['item_code']} | {$x['code_2021']} | {$x['field']} | {$n($x['old'], $d)} | {$n($x['new'], $d)} | " . str_replace('|', '¦', $x['source']) . ' |';
    }
    if ($r['already'] !== []) {
        $L[] = '';
        $L[] = '- متصحح من قبل: ' . implode('، ', $r['already']) . '.';
    }
    $L[] = '';
    $L[] = '- `docs/audits/2021_catalog_exceptions.csv` (ما اتعدلش): صفوف `price_2021_unclear` للكتالوج ' . implode('، ', array_map(static fn(array $f): string => (string)$f['id'], M037_PRICE_FIXES))
        . ' اتحسمت هنا (PriceList212.csv + ملف عقد 2021، الاتنين متطابقين مع القيمة). صف 423 (306010005 «بعرض أكبر من 1 متر») = كود 2021 306010004 زي صف 422 — نفس سعر 2021 (86) للصفين.';
    $labs = $pdo->query('SELECT item_code, consultant_price FROM contract_items WHERE category = ' . $pdo->quote(CatalogRepository::LAB_CATEGORY) . ' ORDER BY item_code')->fetchAll(PDO::FETCH_ASSOC);
    $L[] = '- بنود المختبر (التعريف: تصنيف الكتالوج «' . CatalogRepository::LAB_CATEGORY . '»، مش بادئة 307 — 307 في 2026 فيها قواعد أكشاك/RMU): استشاري 2021 = 0 واستشاري 2026 = 0 (قرار المالك: مفيش نسبة إشراف على المختبر). '
        . count($labs) . ' بند: ' . implode('، ', array_map(static fn(array $x): string => $x['item_code'] . ' (2026 = ' . number_format((float)$x['consultant_price'], 2) . ')', $labs)) . '.';
    $preLines = (int)$pdo->query('SELECT COUNT(DISTINCT b.work_order_id) FROM wo_boq_items b JOIN work_orders w ON w.id = b.work_order_id
        WHERE w.contract_no REGEXP \'^[0-9]{10}$\' AND w.contract_no < ' . $pdo->quote(CatalogRepository::FIRST_CONSULTANT_CONTRACT))->fetchColumn();
    $L[] = '- عقود قبل العقد الموحد 2021 (رقم العقد أقل من ' . CatalogRepository::FIRST_CONSULTANT_CONTRACT . '، منها 4400008652 / 4400001618 / 0020841015): مفيش استشاري خالص'
        . ' (قرار المالك «مكنش في استشاري قبل 2021») = 0 على كل سطر وقت التسعير وفي إعادة الحساب، ومن غير D-04. أوامرها اللي عليها سطور BOQ دلوقتي: ' . $preLines . '.';
    $L[] = '- 928-930 (801000001-3، بنود نسبة): استشاري 2026 = سعر المقاول زي بنود النسبة في القائمة الرسمية (802000001 / 301010307 / 301010308) — ما اتغيرتش.';
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 037 on DB={$dbName}: changed={$changed} recalculated={$recalc} state={$r['state']}"
    . ' orders_seen=' . count($r['orders']) . ' untouched_orders=' . count($r['locked']) . ' rate_2026=' . $rate2026 . "\n";
echo 'report: ' . $reportFile . "\n";
