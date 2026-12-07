<?php
declare(strict_types=1);

/**
 * RN-037 §6.2 — READ-ONLY report of catalog items with no 2021 price (contract_items.price_2021 IS NULL),
 * compared against the official price lists. Writes only the markdown report; changes nothing in the DB.
 *
 * Sources (read only, never modified):
 *   --pl212=<csv>    PriceList212.csv = the 2021 unified-contract list (2021 codes), column «إدارة كهرباء جدة» (A)
 *   --pl21=<csv>     PriceList21.csv  — shown for comparison only (its codes/prices match the 2026 list, see report)
 *   --pl26=<csv>     PriceList26.csv  — comparison only (to show PriceList21 = PriceList26)
 *   --catalog=<json> HORUS catalog-4400014765.json «works» — comparison only (built from the PriceList21 sheet)
 *   --db=<name>      default: config db name (mi_pro)
 *   --out=<md>       default: docs/reports/missing_price2021.md
 *
 * Usage: php scripts/report_missing_price2021.php --pl212=... [--pl21=...] [--catalog=...] [--db=mi_pro] [--out=...]
 */

$root = dirname(__DIR__);
require_once $root . '/src/bootstrap.php';

use MiPro\Database;

$opts = getopt('', ['pl212:', 'pl21::', 'pl26::', 'catalog::', 'db::', 'out::']);
$pl212Path = (string)($opts['pl212'] ?? '');
if ($pl212Path === '' || !is_file($pl212Path)) {
    fwrite(STDERR, "لازم --pl212=<PriceList212.csv> (ملف موجود)\n");
    exit(2);
}
$pl21Path = isset($opts['pl21']) && is_string($opts['pl21']) ? $opts['pl21'] : '';
$pl26Path = isset($opts['pl26']) && is_string($opts['pl26']) ? $opts['pl26'] : '';
$catalogPath = isset($opts['catalog']) && is_string($opts['catalog']) ? $opts['catalog'] : '';
$out = isset($opts['out']) && is_string($opts['out']) ? $opts['out'] : $root . '/docs/reports/missing_price2021.md';

$config = require $root . '/config/config.php';
date_default_timezone_set((string)($config['app']['timezone'] ?? 'Asia/Riyadh'));
$dbCfg = $config['db'];
if (isset($opts['db']) && is_string($opts['db'])) {
    if (!preg_match('/^[a-z0-9_]+$/', $opts['db'])) {
        fwrite(STDERR, "اسم قاعدة غير صالح\n");
        exit(2);
    }
    $dbCfg['name'] = $opts['db'];
}
$pdo = Database::connect($dbCfg);
$pdo->exec('SET SESSION TRANSACTION READ ONLY');
$pdo->beginTransaction();

/** Strips bidi/zero-width marks and collapses whitespace (the CSV export carries U+202B/U+202C/U+200F). */
$clean = static function (string $s): string {
    $s = preg_replace('/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $s) ?? $s;
    return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
};

/**
 * Reads a PriceList CSV: header row with «رقم البند» and the Jeddah column «إدارة كهرباء ... جدة».
 * @return array{rows: array<string, array{desc:string, unit:string, price:?float, line:int}>, jeddahCol:string, sha:string}
 */
$readPriceList = static function (string $path) use ($clean): array {
    $fh = fopen($path, 'rb');
    if ($fh === false) {
        throw new RuntimeException("مش قادر أفتح {$path}");
    }
    $codeIdx = $descIdx = $unitIdx = $jedIdx = null;
    $jedName = '';
    $rows = [];
    $line = 0;
    while (($r = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
        $line++;
        if ($line === 1 && isset($r[0])) {
            $r[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$r[0]) ?? (string)$r[0];
        }
        $cells = array_map(static fn($c) => $clean((string)$c), $r);
        if ($codeIdx === null) {
            $ci = array_search('رقم البند', $cells, true);
            if ($ci === false) {
                continue;
            }
            $codeIdx = (int)$ci;
            foreach ($cells as $i => $c) {
                if ($descIdx === null && str_contains($c, 'الوصف المختصر')) {
                    $descIdx = $i;
                }
                if ($descIdx === null && str_contains(str_replace('ـ', '', $c), 'الوصف المختصر')) {
                    $descIdx = $i;
                }
                if ($c === 'الوحدة') {
                    $unitIdx = $i;
                }
                if (str_contains($c, 'جدة')) {
                    $jedIdx = $i;
                    $jedName = $c;
                }
            }
            if ($jedIdx === null) {
                throw new RuntimeException("مفيش عمود «جدة» في {$path}");
            }
            continue;
        }
        $code = $cells[$codeIdx] ?? '';
        if (!preg_match('/^\d{9}$/', $code)) {
            continue;
        }
        $raw = str_replace(',', '', $cells[$jedIdx] ?? '');
        $rows[$code] = [
            'desc'  => $descIdx !== null ? ($cells[$descIdx] ?? '') : '',
            'unit'  => $unitIdx !== null ? ($cells[$unitIdx] ?? '') : '',
            'price' => is_numeric($raw) ? (float)$raw : null,
            'line'  => $line,
        ];
    }
    fclose($fh);
    return ['rows' => $rows, 'jeddahCol' => $jedName, 'sha' => hash_file('sha256', $path)];
};

$pl212 = $readPriceList($pl212Path);
$pl21 = $pl21Path !== '' && is_file($pl21Path) ? $readPriceList($pl21Path) : null;
$pl26 = $pl26Path !== '' && is_file($pl26Path) ? $readPriceList($pl26Path) : null;
$catalog = null;
if ($catalogPath !== '' && is_file($catalogPath)) {
    $cj = json_decode((string)file_get_contents($catalogPath), true);
    $catalog = ['works' => is_array($cj['works'] ?? null) ? $cj['works'] : [], 'sha' => hash_file('sha256', $catalogPath),
        'sheet' => (string)($cj['sources']['contractor_sheet'] ?? '')];
}

$items = $pdo->query('SELECT id, item_code, code_2021, description, unit, contractor_price, price_2021, is_active,
        (SELECT COUNT(*) FROM wo_boq_items b WHERE b.contract_item_id = c.id) AS boq_uses
    FROM contract_items c WHERE price_2021 IS NULL ORDER BY is_active DESC, item_code')->fetchAll(PDO::FETCH_ASSOC);
$orders2021 = (int)$pdo->query('SELECT COUNT(*) FROM work_orders WHERE price_year = 2021 AND deleted_at IS NULL')->fetchColumn();
$pdo->rollBack();

$fmt = static fn(?float $v): string => $v === null ? '—' : rtrim(rtrim(number_format($v, 2, '.', ','), '0'), '.');
$md = static fn(string $s): string => str_replace(['|', "\n"], ['\\|', ' '], $s);

$classes = ['A_import' => 0, 'B_same_code' => 0, 'C_no_2021' => 0, 'D_test' => 0];
$lines = [];
foreach ($items as $it) {
    $code = (string)$it['item_code'];
    $c21 = trim((string)($it['code_2021'] ?? ''));
    $hit = $c21 !== '' ? ($pl212['rows'][$c21] ?? null) : null;
    $sameCode = $c21 === '' ? ($pl212['rows'][$code] ?? null) : null;
    $p21 = $pl21['rows'][$code] ?? null;
    $cat = $catalog !== null ? ($catalog['works'][$c21 !== '' ? $c21 : $code] ?? $catalog['works'][$code] ?? null) : null;
    if (str_starts_with($code, 'D-')) {
        $cls = 'D_test';
        $verdict = 'بند تجريبي (D-xx) — مش من العقد';
    } elseif ($hit !== null && $hit['price'] !== null) {
        $cls = 'A_import';
        $verdict = 'سعر 2021 موجود في PriceList212 بكود 2021 — يتستورد (A)';
    } elseif ($sameCode !== null && $sameCode['price'] !== null) {
        $cls = 'B_same_code';
        $verdict = 'مفيش code_2021، ونفس الكود موجود في PriceList212 — يتأكد الوصف قبل الاستيراد (B)';
    } else {
        $cls = 'C_no_2021';
        $verdict = 'مش موجود في قائمة 2021 — بند 2026 بس (مفيش سعر 2021 صح)';
    }
    $classes[$cls]++;
    $src = $hit ?? $sameCode;
    $lines[] = sprintf('| %s | %s | %s | %s | %s | %s | %s | %s | %s | %d | %s |',
        $md($code), $md($c21 !== '' ? $c21 : '—'), $md(mb_substr((string)$it['description'], 0, 60)), $md((string)$it['unit']),
        $fmt($it['contractor_price'] !== null ? (float)$it['contractor_price'] : null),
        $src !== null ? $fmt($src['price']) . ' (س ' . $src['line'] . ')' : '—',
        $src !== null ? $md(mb_substr($src['desc'], 0, 40)) : '—',
        $p21 !== null ? $fmt($p21['price']) : '—',
        $cat !== null ? $fmt(isset($cat['rate']) && $cat['rate'] !== null ? (float)$cat['rate'] : null) : '—',
        (int)$it['boq_uses'],
        ((int)$it['is_active'] === 1 ? '' : '(غير نشط) ') . $verdict);
}

// PriceList21 vs PriceList26-style check: how many PriceList21 codes are 2021 codes (present in PriceList212)?
$pl21Note = '';
if ($pl21 !== null) {
    $inBoth = count(array_intersect_key($pl21['rows'], $pl212['rows']));
    $same26 = 0;
    if ($pl26 !== null) {
        foreach ($pl21['rows'] as $k => $r) {
            if (isset($pl26['rows'][$k]) && $pl26['rows'][$k]['price'] === $r['price']) {
                $same26++;
            }
        }
    }
    $pl21Note = ($pl26 !== null ? sprintf('- PriceList21 = PriceList26: %d من %d كود بنفس الرقم ونفس سعر جدة.' . "
", $same26, count($pl21['rows'])) : '') . sprintf('- PriceList21: %d كود، منهم %d بس موجودين بنفس الرقم في PriceList212. يعني PriceList21 **مش** قائمة 2021 (أكوادها وأسعارها بتاعة 2026، مثلاً 308010101 = «تركيب لوحة» 336)، فما بتتستخدمش مصدر لسعر 2021.', count($pl21['rows']), $inBoth);
}

$L = [
    '# بنود الكتالوج من غير سعر 2021 (RN-037 §6.2) — قراءة بس',
    '',
    '- الوقت: ' . date('Y-m-d H:i') . ' — قاعدة `' . $dbCfg['name'] . '` (جلسة READ ONLY، ومفيش أي كتابة).',
    '- صفوف `work_orders` سنة أسعارها 2021 (شاملة رؤوس أولاب): ' . $orders2021 . '.',
    '- **المصدر A:** `' . basename($pl212Path) . '` (SHA-256 `' . $pl212['sha'] . '`)، العمود «' . $pl212['jeddahCol'] . '»، ' . count($pl212['rows']) . ' كود.',
];
if ($pl21 !== null) {
    $L[] = '- للمقارنة: `' . basename($pl21Path) . '` (SHA-256 `' . $pl21['sha'] . '`).';
}
if ($catalog !== null) {
    $L[] = '- للمقارنة: `' . basename($catalogPath) . '` (SHA-256 `' . $catalog['sha'] . '`، الشيت «' . $catalog['sheet'] . '»).';
}
if ($pl21Note !== '') {
    $L[] = $pl21Note;
}
$L[] = '';
$L[] = '## الملخص';
$L[] = '| الفئة | العدد |';
$L[] = '|---|---|';
$L[] = '| إجمالي `price_2021 IS NULL` | ' . count($items) . ' |';
$L[] = '| A: كود 2021 موجود وسعره في PriceList212 ← يتستورد | ' . $classes['A_import'] . ' |';
$L[] = '| B: من غير code_2021، ونفس الكود في PriceList212 ← مراجعة الوصف | ' . $classes['B_same_code'] . ' |';
$L[] = '| C: مش في قائمة 2021 ← بند 2026 بس | ' . $classes['C_no_2021'] . ' |';
$L[] = '| D: بنود تجريبية D-xx | ' . $classes['D_test'] . ' |';
$L[] = '';
$L[] = '## التفاصيل';
$L[] = '| كود 2026 | كود 2021 | الوصف | الوحدة | سعر 2026 | سعر PriceList212 (جدة) | وصف PriceList212 | PriceList21 | كتالوج HORUS | استخدام في المقايسات | الحكم |';
$L[] = '|---|---|---|---|---|---|---|---|---|---|---|';
array_push($L, ...$lines);
$L[] = '';

if (file_put_contents($out, implode("\n", $L) . "\n") === false) {
    fwrite(STDERR, "مش قادر أكتب {$out}\n");
    exit(1);
}
echo 'NULL price_2021: ' . count($items) . ' | A=' . $classes['A_import'] . ' B=' . $classes['B_same_code'] . ' C=' . $classes['C_no_2021'] . ' D=' . $classes['D_test'] . "\n";
echo "report: {$out}\n";
