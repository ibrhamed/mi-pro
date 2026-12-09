<?php
declare(strict_types=1);

/**
 * MI PRO Migration 037 — the 2021 prices of the emergency-shift rows and 603000021 («كل أمر بعقده»,
 * docs/audit_102000003_prices_2026-12-09.md §ج + the coordinator's correction of 2026-12-09: «سعر الاستشاري نسبة من سعر
 * المقاول»).
 *
 *   1. price_2021 of 6 catalog rows whose 2021 price was the price of ANOTHER 2021 code (the item_code shift of the old
 *      importer; listed as price_2021_unclear in docs/audits/2021_catalog_exceptions.csv — that file is not edited, the
 *      resolution is in this migration's report). The three sources agree: the 2021 contract file (Sheet1 «سعر الشراء»),
 *      PriceList212.csv (column «إدارة كهرباء جدة») and the HORUS 2021 catalog. Before writing, every value is checked
 *      against PriceList212.csv itself (SHA-256, the 2021 code, the unit, a fragment of the description, the price): any
 *      difference = nothing is written (exit 1). A catalog row must carry its old value (or already the new one).
 *   2. consultant_price_2021 of row 642 (2021 code 401000019): 14.40 → NULL. 14.40 = 12 % × 120 = the consultant price of
 *      2021 code 401000022 (PriceList212 120, Cnslt21 row 691), the same shift as its price. 401000019 has NO line in
 *      Cnslt21, so its consultant price is pending the official reference (the coordinator's rule: never 0, never the
 *      contractor price, never guessed) — like the other 2021 rows without a Cnslt21 line, listed in the report.
 *   3. Orders: the 2021 lines of these rows on open orders are repriced through the catalog-change repricer
 *      (BoqRepository::repriceOrderForCatalogChanges with price year 2021: only the rows of the changed items, only while
 *      they still carry the OLD catalog price; a hand-set price is kept and reported), then BoqRepository::recalculateTotals
 *      and the rules. Approved / versioned / certified orders and 2026 orders are never touched. Every other order's totals
 *      must be unchanged, else everything is rolled back.
 *   NOT done here (no official rule found — the report lists them with the evidence): the 2026 consultant price of the 25
 *   rows without a line in «عقد الأستشاري» 2026 (they carry the contractor price from the old importer), and a consultant
 *   price for the 2021 rows without a Cnslt21 line.
 *
 * Applied once (audit data.migration_037): a re-run writes and checks nothing. --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration037_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/037_consultant_price_no_supervision.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\Database;
use MiPro\RulesEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M037_SPEC = 'docs/audit_102000003_prices_2026-12-09.md';
const M037_REASON = 'سعر المقاول 2021 كان سعر كود 2021 تاني (إزاحة المستورد القديم) — المصادر التلاتة متفقة (ملف عقد 2021، PriceList212، كتالوج HORUS)';
const M037_PRICELIST = 'C:\\Users\\ibrha\\OneDrive\\horus-maqawelona-fresh\\csv_export\\PriceList212.csv';
const M037_PRICELIST_SHA256 = '3866beea46b65d43f4c5154abd307ec01fa608d89a799b298f507a31fcc8485a';
const M037_CONTRACT_FILE = 'D:\\Deskt\\HORUS_LARAVEL_DATA\\contract-sources\\2021_عقد الكهرباء.xlsx (SHA-256 7017f65bd0cad641488de60793b6fdeba09d5ff0709205436e1775a458d50df8)';
/**
 * The price_2021 corrections. src / cat = a fragment of the PriceList212 description / of the catalog description,
 * compared with every space and bidi mark removed. sheet1 = the row of the 2021 contract file (Sheet1, column K).
 */
const M037_PRICE_FIXES = [
    ['id' => 795, 'item_code' => '603000024', 'code_2021' => '603000021', 'unit' => 'M2', 'old' => 122.00, 'new' => 1069.00, 'sheet1' => 743, 'src' => 'للجدرانوالاسطحوالاسقفداخلغرفالتفتيش', 'cat' => 'للجدرانوالاسطحوالاسقفداخلغرفالتفتيش'],
    ['id' => 640, 'item_code' => '401000020', 'code_2021' => '401000017', 'unit' => 'EA', 'old' => 467.00, 'new' => 968.00, 'sheet1' => 611, 'src' => 'عدد(2)فنيكهرباءمعسيارة', 'cat' => 'عدد(2)فنيكهرباءمعسيارة'],
    ['id' => 641, 'item_code' => '401000021', 'code_2021' => '401000018', 'unit' => 'EA', 'old' => 479.00, 'new' => 1757.00, 'sheet1' => 612, 'src' => 'عدد(2)فنيكهرباءوعدد(1)مشغل', 'cat' => 'عدد(2)فنيكهرباءوعدد(1)مشغل'],
    ['id' => 642, 'item_code' => '401000022', 'code_2021' => '401000019', 'unit' => 'EA', 'old' => 120.00, 'new' => 731.00, 'sheet1' => 613, 'src' => 'عدد(1)مهندسكهرباء', 'cat' => 'مهندسكهرباء'],
    ['id' => 643, 'item_code' => '401000023', 'code_2021' => '401000020', 'unit' => 'EA', 'old' => 474.00, 'new' => 467.00, 'sheet1' => 614, 'src' => 'توجيهاعطالبإمكانياتتشملعدد(1)فنيكهرباء', 'cat' => 'فنيكهرباءعدد(1)'],
    ['id' => 644, 'item_code' => '401000024', 'code_2021' => '401000021', 'unit' => 'EA', 'old' => 1021.00, 'new' => 479.00, 'sheet1' => 615, 'src' => 'فنيتشغيلمولدات', 'cat' => 'فنيتشغيلمولدات'],
];
/** consultant_price_2021 of row 642: 12 % of the shifted price = the consultant price of 2021 code 401000022 (shift_of). */
const M037_CONSULTANT_CLEAR = ['id' => 642, 'code_2021' => '401000019', 'old' => 14.40, 'shift_of' => '401000022', 'cnslt21_row_of_shift' => 691];
/**
 * The 2026 rows without a line in «عقد الأستشاري» 2026 (docs/audit_102000003_prices_2026-12-09.md): reported, NOT written.
 * The 2026 sheet has a per-item list (consultant / contractor 0.4 %–8 %, no stated percentage), so no rule can be applied.
 */
const M037_PENDING_2026 = [16, 17, 18, 19, 20, 21, 22, 23, 622, 623, 624, 625, 640, 641, 642, 643, 644, 645, 665, 666, 667, 928, 929, 930, 935];

foreach (['contract_items', 'work_orders', 'wo_boq_items', 'audit_events', 'wo_versions', 'wo_financial_lifecycle'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

$norm = static fn(string $s): string => (string)preg_replace('/[\s\x{200E}\x{200F}\x{202A}-\x{202E}\x{0640}]+/u', '', $s);
$p2 = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
$p4 = static fn($v): ?float => $v === null ? null : round((float)$v, 4);
$totalsAll = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $out[(int)$o['id']] = [round((float)$o['contractor_total'], 2), round((float)$o['consultant_total'], 2)];
    }
    return $out;
};

/**
 * PriceList212.csv: code => [record (fgetcsv count, header = 1), unit, normalized short description, Jeddah price].
 *
 * @return array<string, array{record:int, unit:string, desc:string, price:?float}>
 */
$readPriceList = static function () use ($norm): array {
    if (!is_file(M037_PRICELIST)) {
        throw new RuntimeException('PriceList212.csv missing: ' . M037_PRICELIST . ' — nothing written.');
    }
    if (hash_file('sha256', M037_PRICELIST) !== M037_PRICELIST_SHA256) {
        throw new RuntimeException('PriceList212.csv SHA-256 differs from ' . M037_PRICELIST_SHA256 . ' — nothing written.');
    }
    $fh = fopen(M037_PRICELIST, 'rb');
    $header = fgetcsv($fh, 0, ',', '"', '');
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);
    $jeddah = array_keys(array_filter($header, static fn($h): bool => $norm((string)$h) === $norm('إدارة كهرباء جدة')));
    if (count($jeddah) !== 1 || trim((string)$header[0]) !== 'رقم البند') {
        throw new RuntimeException('PriceList212.csv header not as expected (رقم البند / إدارة كهرباء جدة) — nothing written.');
    }
    $col = $jeddah[0];
    $out = [];
    $rec = 1;
    while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        $rec++;
        $code = trim((string)($r[0] ?? ''));
        if ($code === '') {
            continue;
        }
        $v = str_replace(',', '', trim((string)($r[$col] ?? '')));
        $out[$code] = ['record' => $rec, 'unit' => trim((string)($r[4] ?? '')), 'desc' => $norm((string)($r[2] ?? '')), 'price' => is_numeric($v) ? (float)$v : null];
    }
    fclose($fh);
    return $out;
};

$r = ['state' => '', 'cells' => [], 'already' => [], 'orders' => [], 'locked' => [], 'other_year' => [], 'skipped' => [], 'pending_2021' => [], 'pending_2026' => []];
$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);

$pdo->beginTransaction();
try {
    $done = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_037'")->fetchColumn();
    $r['state'] = $done > 0 ? 'already' : 'before';

    if ($r['state'] === 'before') {
        $src = $readPriceList();
        $row = $pdo->prepare('SELECT * FROM contract_items WHERE id = :id FOR UPDATE');
        $why = [];
        $todo = [];
        $before = [];
        foreach (M037_PRICE_FIXES as $f) {
            $row->execute([':id' => $f['id']]);
            $c = $row->fetch(PDO::FETCH_ASSOC);
            $s = $src[$f['code_2021']] ?? null;
            if (!is_array($c) || (string)$c['item_code'] !== $f['item_code'] || (string)$c['code_2021'] !== $f['code_2021'] || (int)$c['is_active'] !== 1
                || (string)$c['unit'] !== $f['unit'] || !str_contains($norm((string)$c['description']), $f['cat'])) {
                $why[] = "صف الكتالوج {$f['id']} مش هو {$f['item_code']} / 2021 {$f['code_2021']} / {$f['unit']} («" . (is_array($c) ? mb_substr((string)$c['description'], 0, 40) : '—') . '»)';
                continue;
            }
            if ($s === null || $s['unit'] !== $f['unit'] || !str_contains($s['desc'], $f['src']) || $s['price'] === null || abs($s['price'] - $f['new']) >= 0.005) {
                $why[] = "PriceList212.csv للكود {$f['code_2021']} مش مطابق للقيمة المكتوبة (" . json_encode($s === null ? null : ['record' => $s['record'], 'unit' => $s['unit'], 'price' => $s['price']], JSON_UNESCAPED_UNICODE) . " ≠ {$f['new']} / {$f['unit']})";
                continue;
            }
            $before[$f['id']] = $c;
            $cur = $p2($c['price_2021']);
            if ($cur !== null && abs($cur - $f['new']) < 0.005) {
                $r['already'][] = "{$f['id']} price_2021 = {$f['new']}";
            } elseif ($cur !== null && abs($cur - $f['old']) < 0.005) {
                $todo[] = ['fix' => $f, 'record' => $s['record']];
            } else {
                $why[] = "صف {$f['id']} ({$f['code_2021']}): price_2021 الحالي " . var_export($cur, true) . " مش {$f['old']} ولا {$f['new']}";
            }
        }
        // the consultant price of 642: only while it is exactly 12 % of the shifted price of 401000022 (checked in the file)
        $cc = M037_CONSULTANT_CLEAR;
        $row->execute([':id' => $cc['id']]);
        $c642 = $row->fetch(PDO::FETCH_ASSOC);
        $shift = $src[$cc['shift_of']] ?? null;
        $clear = false;
        if (!is_array($c642) || (string)$c642['code_2021'] !== $cc['code_2021']) {
            $why[] = "صف {$cc['id']} مش كود 2021 {$cc['code_2021']}";
        } elseif ($c642['consultant_price_2021'] === null) {
            $r['already'][] = "{$cc['id']} consultant_price_2021 = NULL";
        } elseif (abs((float)$c642['consultant_price_2021'] - $cc['old']) < 0.00005 && $shift !== null && $shift['price'] !== null
            && abs(round(0.12 * $shift['price'], 4) - $cc['old']) < 0.00005) {
            $clear = true;
        } else {
            $why[] = "صف {$cc['id']}: consultant_price_2021 الحالي {$c642['consultant_price_2021']} مش {$cc['old']} (12 % من سعر {$cc['shift_of']} = " . json_encode($shift['price'] ?? null) . ')';
        }
        if ($why !== []) {
            throw new RuntimeException('nothing written: ' . implode(' | ', $why));
        }

        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        $totalsBefore = $totalsAll();

        // orders with a line on these rows (linked, or unlinked carrying the 2021 code): classified before any write
        $ids = array_map(static fn(array $f): int => $f['id'], M037_PRICE_FIXES);
        $codes = array_map(static fn(array $f): string => $f['code_2021'], M037_PRICE_FIXES);
        $in = static fn(array $a): string => implode(',', array_fill(0, count($a), '?'));
        $os = $pdo->prepare('SELECT DISTINCT wo.* FROM work_orders wo INNER JOIN wo_boq_items b ON b.work_order_id = wo.id
            WHERE wo.deleted_at IS NULL AND (b.contract_item_id IN (' . $in($ids) . ') OR (b.contract_item_id IS NULL AND b.item_code IN (' . $in($codes) . '))) ORDER BY wo.id');
        $os->execute(array_merge($ids, $codes));
        $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
            + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");
        $reprice = [];
        foreach ($os->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $lk->execute([':a' => (int)$o['id'], ':b' => (int)$o['id']]);
            $info = \MiPro\CatalogRepository::priceYearInfo($o);
            if ((string)$o['status'] === 'approved' || (int)$lk->fetchColumn() > 0) {
                $r['locked'][] = (int)$o['id'] . ' (' . $o['wo_number'] . ')';
            } elseif ($info['year'] !== 2021 || $info['source'] === 'unknown') {
                $r['other_year'][] = (int)$o['id'] . ' (' . $o['wo_number'] . ', ' . $info['year'] . ')';
            } else {
                $reprice[(int)$o['id']] = $o;
            }
        }

        // 1. price_2021
        $upd = $pdo->prepare('UPDATE contract_items SET price_2021 = :p WHERE id = :id');
        foreach ($todo as $t) {
            $f = $t['fix'];
            $upd->execute([':p' => $f['new'], ':id' => $f['id']]);
            $srcRef = 'PriceList212.csv record ' . $t['record'] . ' (fgetcsv count, header = 1), column «إدارة كهرباء جدة» = ' . $f['new']
                . ' · ' . M037_CONTRACT_FILE . ' Sheet1!K' . $f['sheet1'] . ' · HORUS catalog-4400008652.json (per the audit)';
            $r['cells'][] = ['id' => $f['id'], 'item_code' => $f['item_code'], 'code_2021' => $f['code_2021'], 'field' => 'price_2021', 'old' => $f['old'], 'new' => $f['new'], 'source' => $srcRef];
            $audit->log(null, 'data.catalog_price_2021_corrected', $ownerId, 'admin',
                ['catalog_id' => $f['id'], 'item_code' => $f['item_code'], 'code_2021' => $f['code_2021'], 'price_2021' => $f['old']],
                ['price_2021' => $f['new'], 'source' => $srcRef, 'exceptions_csv' => 'docs/audits/2021_catalog_exceptions.csv price_2021_unclear (resolved here)', 'migration' => '037'],
                M037_REASON . ' (' . M037_SPEC . ')');
        }
        // 2. consultant_price_2021 of 642
        if ($clear) {
            $pdo->prepare('UPDATE contract_items SET consultant_price_2021 = NULL WHERE id = :id')->execute([':id' => $cc['id']]);
            $srcRef = '14.40 = 12 % × 120 = سعر الاستشاري لكود 2021 ' . $cc['shift_of'] . ' (PriceList212 ' . $shift['price'] . '، Cnslt21 صف ' . $cc['cnslt21_row_of_shift']
                . ')؛ كود ' . $cc['code_2021'] . ' ملوش صف في Cnslt21 (ملف 2026_حساب كميات عقد 2026 النهائي.xlsx) ← مستني المرجع الرسمي';
            $r['cells'][] = ['id' => $cc['id'], 'item_code' => (string)$c642['item_code'], 'code_2021' => $cc['code_2021'], 'field' => 'consultant_price_2021', 'old' => $cc['old'], 'new' => null, 'source' => $srcRef];
            $audit->log(null, 'data.catalog_consultant_2021_cleared', $ownerId, 'admin',
                ['catalog_id' => $cc['id'], 'code_2021' => $cc['code_2021'], 'consultant_price_2021' => $cc['old']],
                ['consultant_price_2021' => null, 'source' => $srcRef, 'migration' => '037'],
                'سعر استشاري 2021 كان سعر بند تاني (نفس الإزاحة) — البند ملوش سطر في Cnslt21، فسعره مستني المرجع (مش صفر ومش سعر المقاول)');
        }

        // 3. the 2021 lines of these rows on open orders, through the catalog-change repricer
        if ($todo !== [] || $clear) {
            $find = $pdo->prepare('SELECT * FROM contract_items WHERE id = :id');
            $changes = [];
            foreach ($ids as $id) {
                $find->execute([':id' => $id]);
                $after = $find->fetch(PDO::FETCH_ASSOC);
                $changes[] = ['catalog_id' => $id, 'item_code' => (string)$before[$id]['code_2021'], 'before' => $before[$id], 'after' => $after];
            }
            $rules = new RulesEngine($pdo);
            foreach ($reprice as $woId => $o) {
                $res = $boqRepo->repriceOrderForCatalogChanges($woId, $changes, static function (array $x) use ($audit, $woId, $ownerId): void {
                    $audit->log($woId, 'boq.repriced', $ownerId, 'admin', $x['before'], $x['after'],
                        "إعادة تسعير بعد تصحيح أسعار 2021 في الكتالوج (migration 037): {$x['updated']} صف للبنود المصححة بس");
                }, 2021);
                $boqRepo->recalculateTotals($woId);
                if ($res['updated'] > 0) {
                    $rules->evaluate($woId);
                }
                foreach ($res['skipped'] as $sk) {
                    $r['skipped'][] = ['order' => $woId] + $sk;
                }
                $t = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
                $t->execute([':id' => $woId]);
                $now = $t->fetch(PDO::FETCH_ASSOC);
                $r['orders'][] = ['id' => $woId, 'wo_number' => (string)$o['wo_number'], 'updated' => $res['updated'],
                    'before' => $totalsBefore[$woId], 'after' => [round((float)$now['contractor_total'], 2), round((float)$now['consultant_total'], 2)]];
            }
            // money gate: every other order is unchanged
            $totalsAfter = $totalsAll();
            $moved = [];
            foreach ($totalsAfter as $id => $tt) {
                if (!isset($reprice[$id]) && ($totalsBefore[$id] ?? null) !== $tt) {
                    $moved[] = $id . ': ' . json_encode($totalsBefore[$id] ?? null) . ' → ' . json_encode($tt);
                }
            }
            if ($moved !== []) {
                throw new RuntimeException('totals of orders outside the repriced set moved — rolled back: ' . implode(' | ', $moved));
            }
        }
        $audit->log(null, 'data.migration_037', $ownerId, 'admin', ['cells' => array_map(static fn(array $x): array => array_intersect_key($x, array_flip(['id', 'field', 'old'])), $r['cells'])],
            ['cells' => array_map(static fn(array $x): array => array_intersect_key($x, array_flip(['id', 'field', 'new'])), $r['cells']),
             'orders' => $r['orders'], 'locked_untouched' => $r['locked'], 'other_year_untouched' => $r['other_year']],
            M037_REASON . ' (' . M037_SPEC . ')');
    }

    // pending lists (report only, nothing written)
    foreach ($pdo->query("SELECT id, item_code, code_2021, unit, price_2021, description FROM contract_items WHERE is_active = 1 AND code_2021 IS NOT NULL AND code_2021 <> ''
        AND price_2021 IS NOT NULL AND consultant_price_2021 IS NULL ORDER BY code_2021, id")->fetchAll(PDO::FETCH_ASSOC) as $x) {
        $r['pending_2021'][] = $x;
    }
    $pq = $pdo->query('SELECT id, item_code, unit, contractor_price, consultant_price, description FROM contract_items WHERE id IN (' . implode(',', M037_PENDING_2026) . ') ORDER BY id');
    $r['pending_2026'] = $pq->fetchAll(PDO::FETCH_ASSOC);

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
$n2 = static fn($v): string => $v === null ? 'NULL' : number_format((float)$v, 2);

// ---- markdown report (a re-run on the applied state keeps the report of the run that changed the data)
$reportDir = $rootDir . '/docs/reports';
$reportFile = $reportDir . '/migration037_' . preg_replace('/[^A-Za-z0-9_]+/', '_', $dbName) . '_' . ($dryRun ? 'dryrun' : 'apply') . '.md';
if ($changed > 0 || !is_file($reportFile)) {
    $L = ['# Migration 037 — أسعار 2021 المزاحة (603000021 وورديات الطوارئ 401000017-21) وسعر استشاري 642', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- المرجع: `' . M037_SPEC . '` §ج + تصحيح المنسّق 2026-12-09 (سعر الاستشاري نسبة من سعر المقاول؛ اللي ملوش مرجع ما يتكتبش له صفر ولا سعر المقاول).',
        '- حالة القاعدة قبل التشغيل: ' . ($r['state'] === 'before' ? 'قبل 037' : 'متطبق من قبل (ولا تغيير)'), ''];
    $L[] = '## الخانات اللي اتغيرت (' . $changed . ')';
    $L[] = '';
    $L[] = '| صف الكتالوج | كود 2026 | كود 2021 | الحقل | قبل | بعد | المصدر |';
    $L[] = '|---:|---|---|---|---:|---:|---|';
    foreach ($r['cells'] as $x) {
        $L[] = "| {$x['id']} | {$x['item_code']} | {$x['code_2021']} | {$x['field']} | " . ($x['field'] === 'consultant_price_2021' ? number_format((float)$x['old'], 4) : $n2($x['old']))
            . ' | ' . $n2($x['new']) . ' | ' . str_replace('|', '¦', $x['source']) . ' |';
    }
    if ($r['already'] !== []) {
        $L[] = '';
        $L[] = '- متصحح من قبل: ' . implode('، ', $r['already']) . '.';
    }
    $L[] = '';
    $L[] = '- `docs/audits/2021_catalog_exceptions.csv` (ما اتعدلش): صفوف `price_2021_unclear` للكتالوج 640، 641، 642، 643، 644، 795 اتحسمت هنا بالمصادر التلاتة.';
    $L[] = '  صف 639 (401000019 / كود 2021 401000016، 731 مقابل 59 في الملف) مذكور في نفس الملف وخارج نطاق 037.';
    $L[] = '';
    $L[] = '## أوامر العمل';
    $L[] = '';
    if ($r['orders'] === []) {
        $L[] = '- مفيش أمر مفتوح سنة 2021 عليه سطر من البنود دي — ما اتغيرش أي إجمالي.';
    } else {
        $L[] = '| الأمر | الرقم | سطور اتسعّرت | المقاول قبل | المقاول بعد | الاستشاري قبل | الاستشاري بعد |';
        $L[] = '|---:|---|---:|---:|---:|---:|---:|';
        foreach ($r['orders'] as $o) {
            $L[] = "| {$o['id']} | {$o['wo_number']} | {$o['updated']} | {$n2($o['before'][0])} | {$n2($o['after'][0])} | {$n2($o['before'][1])} | {$n2($o['after'][1])} |";
        }
    }
    $L[] = '- أوامر معتمدة / بنسخة / بشهادة (ما اتلمستش): ' . ($r['locked'] === [] ? 'مفيش' : implode('، ', $r['locked'])) . '.';
    $L[] = '- أوامر سنة تانية (ما اتلمستش): ' . ($r['other_year'] === [] ? 'مفيش' : implode('، ', $r['other_year'])) . '.';
    foreach ($r['skipped'] as $s) {
        $L[] = "- سطر #{$s['id']} على الأمر {$s['order']} ({$s['item_code']}) اتساب: " . implode('، ', $s['reasons']) . ' (سعر السطر مش سعر الكتالوج القديم).';
    }
    $L[] = '- كل الأوامر التانية: الإجماليات زي ما هي (اتقاست قبل وبعد).';
    $L[] = '';
    $L[] = '## مستني المرجع الرسمي (ما اتكتبش فيهم حاجة)';
    $L[] = '';
    $L[] = '### 2021: بنود ليها سعر مقاول 2021 ومالهاش سطر في Cnslt21 (' . count($r['pending_2021']) . ')';
    $L[] = '';
    $L[] = '- Cnslt21 (شيت في `2026_حساب كميات عقد 2026 النهائي.xlsx`): 788 بند، كلهم بالظبط 12 % من PriceList212 (عمود H = F/G في نفس الشيت، معادلة صفيف `=F:F/ANCHORARRAY(G1)`). مفيش بند نص فيه على النسبة.';
    $L[] = '- نموذج «نموذج استشاري أعمال» في نفس الملف بيجيب سعر الاستشاري بـ XLOOKUP من Cnslt21!F، والبند اللي مش فيه (زي 307010005 و307020001 و307040001-3) بيطلع #N/A وقيمته 0.';
    $L[] = '- بعد تصليح الكود، البند ده على أمر 2021 سعر استشاريه NULL (مش مسعّر) لحد قرار المالك: 12 % × سعر المقاول، ولا مفيش إشراف.';
    $L[] = '';
    $L[] = '| صف | كود 2026 | كود 2021 | الوحدة | سعر المقاول 2021 | 12 % لو اتقرر |';
    $L[] = '|---:|---|---|---|---:|---:|';
    foreach ($r['pending_2021'] as $x) {
        $L[] = "| {$x['id']} | {$x['item_code']} | {$x['code_2021']} | {$x['unit']} | {$n2($x['price_2021'])} | " . number_format(0.12 * (float)$x['price_2021'], 4) . ' |';
    }
    $L[] = '';
    $L[] = '### 2026: بنود مالهاش سطر في «عقد الأستشاري» 2026 (' . count($r['pending_2026']) . ')';
    $L[] = '';
    $L[] = '- «عقد الأستشاري» 2026 قائمة سعر لكل بند (قيم ثابتة، مش معادلة)، ونسبتها لسعر المقاول بتتراوح من 0.4 % لـ 8 % (أغلبها 6-8 %)، ومفيش نسبة منصوص عليها. فمفيش قاعدة تتطبق.';
    $L[] = '- «بنود الأستشاري» (نفس الملف) بيجيب السعر بـ VLOOKUP من «عقد الأستشاري»، والبنود دي بتطلع #N/A. وملف `حساب كميات 2027.xlsx` «عقد الأستشاري» صفوف 1250-1290 فيه نفس الأكواد بخانة سعر فاضية.';
    $L[] = '- سعر الاستشاري الحالي = سعر المقاول (من المستورد القديم، اتصلّح في الكود). ما اتغيرش هنا.';
    $L[] = '';
    $L[] = '| صف | الكود | الوحدة | سعر المقاول 2026 | سعر الاستشاري الحالي |';
    $L[] = '|---:|---|---|---:|---:|';
    foreach ($r['pending_2026'] as $x) {
        $L[] = "| {$x['id']} | {$x['item_code']} | {$x['unit']} | {$n2($x['contractor_price'])} | {$n2($x['consultant_price'])} |";
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 037 on DB={$dbName}: changed={$changed} recalculated={$recalc} state={$r['state']}"
    . ' orders_seen=' . count($r['orders']) . ' locked_untouched=' . count($r['locked']) . ' pending_2021=' . count($r['pending_2021']) . ' pending_2026=' . count($r['pending_2026']) . "\n";
echo 'report: ' . $reportFile . "\n";
