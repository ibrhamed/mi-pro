<?php
declare(strict_types=1);

/**
 * Batch 35 (item 0, docs/design_b35_integration_spec_2026-12-11.md): READ-ONLY check of the owner's integration pack
 * (mipro_integration_pack.json, stored as docs/data/owner_integration_pack_2026-12-11.json) against what MI PRO already
 * keeps. Nothing is loaded and nothing is written to any database: SELECT only.
 *
 *  - schedule_c r26 / rc21 (20 regions)  vs  database/migrations/data/083_region_prices_v3.csv (migration 083's data file)
 *                                         and ref_region_prices on --db (the table 083 loaded);
 *  - region 1 (جدة)                       vs  contract_items (2026 contractor by item_code, 2021 consultant by code_2021 —
 *                                         the same join as migration 083);
 *  - regions / engine_stages / stations   vs  docs/data/owner_catalog_v3_registers_2026-12-10.json;
 *  - order_types (code … excavation)      vs  docs/data/owner_catalog_reference_2026-12-10.json orderTypes (count /
 *                                         secCount are new in the pack — reported, not compared);
 *  - qty_rules (1–50 cables)              vs  TrenchCalcEngine::lvWidth / mvWidth and the engine's §9-4 extra volume
 *                                         (0.065 / 0.24 × (n − 4)) and manual volume (width × 0.65 / 0.80).
 * Every row that differs is listed; none is loaded (the coordinator's rule: report, never load).
 *
 * Usage: php scripts/check_integration_pack.php [--pack=<json>] [--db=<name>] [--report=<md file>]
 * Exit: 0 = no difference, 1 = a difference was found (listed), 2 = refused (missing file / bad input).
 */

$root = dirname(__DIR__);
$opts = [];
foreach (array_slice($argv ?? [], 1) as $a) {
    if (preg_match('/^--([a-z\-]+)(?:=(.*))?$/s', (string)$a, $m) !== 1) {
        fwrite(STDERR, "REFUSED: unknown argument «{$a}».\n");
        exit(2);
    }
    $opts[$m[1]] = $m[2] ?? '';
}
if (isset($opts['db']) && $opts['db'] !== '') {
    putenv('MIPRO_DB_NAME=' . $opts['db']);
}
require_once $root . '/src/bootstrap.php';

use MiPro\Database;
use MiPro\TrenchCalcEngine;

const PACK_DEFAULT = 'docs/data/owner_integration_pack_2026-12-11.json';
const CSV_083 = 'database/migrations/data/083_region_prices_v3.csv';
const REGISTERS = 'docs/data/owner_catalog_v3_registers_2026-12-10.json';
const REFERENCE = 'docs/data/owner_catalog_reference_2026-12-10.json';

$packPath = (string)($opts['pack'] ?? '') !== '' ? (string)$opts['pack'] : $root . '/' . PACK_DEFAULT;
$readJson = static function (string $path): ?array {
    $d = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
    return is_array($d) ? $d : null;
};
$pack = $readJson($packPath);
$registers = $readJson($root . '/' . REGISTERS);
$reference = $readJson($root . '/' . REFERENCE);
if ($pack === null || $registers === null || $reference === null || !is_file($root . '/' . CSV_083)) {
    fwrite(STDERR, "REFUSED: the pack, the v3 registers / reference file or the 083 CSV is missing or not JSON.\n");
    exit(2);
}

$diffs = [];   // section => list<string>
$facts = [];   // section => string
$addDiff = static function (string $sec, string $line) use (&$diffs): void {
    $diffs[$sec][] = $line;
};
$eq = static fn($a, $b): bool => abs((float)$a - (float)$b) < 0.00005;

// ---- 083 CSV
$fh = fopen($root . '/' . CSV_083, 'r');
$csvHeader = fgetcsv($fh);
$csvRegions = array_slice($csvHeader, 2);
$csv = ['contractor_2026' => [], 'consultant_2021' => []];
while (($cols = fgetcsv($fh)) !== false) {
    if ($cols === [null]) {
        continue;
    }
    $csv[(string)$cols[0]][trim((string)$cols[1])] = array_map('floatval', array_slice($cols, 2));
}
fclose($fh);

// ---- regions
$packRegions = array_values(array_map('strval', $pack['regions'] ?? []));
$facts['regions'] = count($packRegions) . ' منطقة، الأولى «' . ($packRegions[0] ?? '') . '»';
if ($packRegions !== array_values(array_map('strval', $csvRegions))) {
    $addDiff('regions', 'ترتيب / أسماء المناطق ≠ رأس ملف 083: ' . json_encode($csvRegions, JSON_UNESCAPED_UNICODE));
}
if ($packRegions !== array_values(array_map('strval', $registers['regions'] ?? []))) {
    $addDiff('regions', 'المناطق ≠ ملف السجلات v3');
}

// ---- schedule_c vs the 083 CSV
$sched = $pack['schedule_c'] ?? [];
$facts['schedule_c'] = count($sched) . ' صف';
$packKinds = ['contractor_2026' => [], 'consultant_2021' => []];
foreach ($sched as $r) {
    $code = trim((string)($r['code'] ?? ''));
    foreach (['r26' => 'contractor_2026', 'rc21' => 'consultant_2021'] as $key => $kind) {
        if (!isset($r[$key]) || !is_array($r[$key]) || $r[$key] === []) {
            continue;
        }
        if (isset($packKinds[$kind][$code])) {
            $addDiff('schedule_c', "{$kind} {$code}: الكود متكرر في الحزمة");
        }
        $packKinds[$kind][$code] = array_map('floatval', $r[$key]);
    }
}
$facts['schedule_c'] .= ' · r26 = ' . count($packKinds['contractor_2026']) . ' · rc21 = ' . count($packKinds['consultant_2021'])
    . ' · ملف 083: ' . count($csv['contractor_2026']) . ' / ' . count($csv['consultant_2021']);
foreach ($packKinds as $kind => $rows) {
    foreach ($rows as $code => $vals) {
        if (!isset($csv[$kind][$code])) {
            $addDiff('schedule_c', "{$kind} {$code}: في الحزمة ومش في ملف 083");
            continue;
        }
        if (count($vals) !== 20) {
            $addDiff('schedule_c', "{$kind} {$code}: " . count($vals) . ' سعر بدل 20');
            continue;
        }
        foreach ($vals as $i => $v) {
            if (!$eq($v, $csv[$kind][$code][$i] ?? null)) {
                $addDiff('schedule_c', "{$kind} {$code} منطقة " . ($i + 1) . " ({$packRegions[$i]}): الحزمة {$v} ≠ ملف 083 " . ($csv[$kind][$code][$i] ?? '—'));
            }
        }
    }
    foreach (array_diff_key($csv[$kind], $rows) as $code => $_) {
        $addDiff('schedule_c', "{$kind} {$code}: في ملف 083 ومش في الحزمة");
    }
}

// ---- the database (SELECT only)
$config = require (is_file($root . '/config/config.php') ? $root . '/config/config.php' : $root . '/config/config.example.php');
$pdo = Database::connect($config['db']);
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$hasRegionTable = (bool)$pdo->query("SHOW TABLES LIKE 'ref_region_prices'")->fetchColumn();
if ($hasRegionTable) {
    $db = ['contractor_2026' => [], 'consultant_2021' => []];
    foreach ($pdo->query('SELECT price_kind, code, region_no, region, price FROM ref_region_prices')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $db[(string)$r['price_kind']][(string)$r['code']][(int)$r['region_no']] = (float)$r['price'];
        if (($packRegions[(int)$r['region_no'] - 1] ?? null) !== (string)$r['region']) {
            $addDiff('ref_region_prices', "منطقة {$r['region_no']}: «{$r['region']}» ≠ الحزمة «" . ($packRegions[(int)$r['region_no'] - 1] ?? '—') . '»');
        }
    }
    $n = 0;
    foreach ($packKinds as $kind => $rows) {
        foreach ($rows as $code => $vals) {
            foreach ($vals as $i => $v) {
                $n++;
                $dv = $db[$kind][$code][$i + 1] ?? null;
                if ($dv === null || !$eq($v, $dv)) {
                    $addDiff('ref_region_prices', "{$kind} {$code} منطقة " . ($i + 1) . ": الحزمة {$v} ≠ الجدول " . ($dv ?? 'مفيش'));
                }
            }
        }
        foreach (array_diff_key($db[$kind] ?? [], $rows) as $code => $_) {
            $addDiff('ref_region_prices', "{$kind} {$code}: في الجدول ومش في الحزمة");
        }
    }
    $facts['ref_region_prices'] = "{$dbName}: {$n} سعر اتقارن";
} else {
    $facts['ref_region_prices'] = "{$dbName}: الجدول مش موجود (migration 083 ما اتطبقتش هنا)";
}

// region 1 (جدة) = the catalog MI PRO prices with — the same join as migration 083
$cat26 = [];
$cat21 = [];
foreach ($pdo->query('SELECT item_code, code_2021, contractor_price, consultant_price_2021 FROM contract_items WHERE is_active = 1')->fetchAll(PDO::FETCH_ASSOC) as $c) {
    $cat26[(string)$c['item_code']] = (float)$c['contractor_price'];
    if (trim((string)($c['code_2021'] ?? '')) !== '' && $c['consultant_price_2021'] !== null) {
        $cat21[trim((string)$c['code_2021'])][] = (float)$c['consultant_price_2021'];
    }
}
$jed = ['contractor_2026' => 0, 'consultant_2021' => 0];
foreach ($packKinds['contractor_2026'] as $code => $vals) {
    if (isset($cat26[$code]) && abs($cat26[$code] - $vals[0]) < 0.005) {
        $jed['contractor_2026']++;
    } else {
        $addDiff('jeddah', "مقاول 2026 {$code}: جدة في الحزمة {$vals[0]} ≠ contract_items " . ($cat26[$code] ?? 'مفيش'));
    }
}
foreach ($packKinds['consultant_2021'] as $code => $vals) {
    $hit = false;
    foreach ($cat21[$code] ?? [] as $p) {
        $hit = $hit || abs($p - $vals[0]) < 0.005;
    }
    if ($hit) {
        $jed['consultant_2021']++;
    } else {
        $addDiff('jeddah', "استشاري 2021 {$code}: جدة في الحزمة {$vals[0]} ≠ contract_items " . (isset($cat21[$code]) ? implode('/', $cat21[$code]) : 'مفيش'));
    }
}
$facts['jeddah'] = "{$dbName}: مقاول 2026 {$jed['contractor_2026']}/" . count($packKinds['contractor_2026'])
    . " · استشاري 2021 {$jed['consultant_2021']}/" . count($packKinds['consultant_2021']);

// ---- registers: engine_stages / stations
foreach (['engine_stages' => 'engineStages', 'stations' => 'stations'] as $pk => $rk) {
    $same = json_encode($pack[$pk] ?? []) === json_encode($registers[$rk] ?? []);
    $facts[$pk] = count($pack[$pk] ?? []) . ' سطر، ' . ($same ? 'مطابق لملف السجلات v3' : 'مختلف');
    if (!$same) {
        $addDiff($pk, "{$pk} ≠ ملف السجلات v3 ({$rk})");
    }
}

// ---- order_types vs the reference orderTypes (without count / secCount)
$refTypes = [];
foreach ($reference['orderTypes'] ?? [] as $t) {
    $refTypes[(string)$t['code']] = $t;
}
$newFields = 0;
foreach ($pack['order_types'] ?? [] as $t) {
    $code = (string)($t['code'] ?? '');
    $core = array_diff_key($t, ['count' => 1, 'secCount' => 1]);
    $newFields += (int)(isset($t['count']) || isset($t['secCount']));
    if (!isset($refTypes[$code])) {
        $addDiff('order_types', "{$code}: مش في orderTypes بتاع ملف المرجع");
    } elseif (json_encode($core) !== json_encode($refTypes[$code])) {
        $addDiff('order_types', "{$code}: الحقول ≠ ملف المرجع");
    }
}
$facts['order_types'] = count($pack['order_types'] ?? []) . " نوع، و{$newFields} فيهم count / secCount (جديد)";

// ---- qty_rules vs the engine
foreach ($pack['qty_rules'] ?? [] as $q) {
    $n = (int)$q['cables'];
    $exp = [
        'lt_width' => TrenchCalcEngine::lvWidth($n), 'ht_width' => TrenchCalcEngine::mvWidth($n),
        'lt_extra_vol' => $n > 4 ? round(0.065 * ($n - 4), 3) : 0.0, 'ht_extra_vol' => $n > 4 ? round(0.24 * ($n - 4), 3) : 0.0,
        'man_lt_vol' => round(TrenchCalcEngine::lvWidth($n) * 0.65, 3), 'man_ht_vol' => round(TrenchCalcEngine::mvWidth($n) * 0.80, 3),
    ];
    foreach ($exp as $k => $v) {
        if (!$eq($q[$k] ?? null, $v)) {
            $addDiff('qty_rules', "{$n} كابل {$k}: الحزمة " . json_encode($q[$k] ?? null) . " ≠ المحرك {$v}");
        }
    }
}
$facts['qty_rules'] = count($pack['qty_rules'] ?? []) . ' صف';

// ---- report
$total = array_sum(array_map('count', $diffs));
$lines = ['# فحص حزمة التكامل مقابل MI PRO (الدفعة 35)', '',
    '- الحزمة: `' . (($opts['pack'] ?? '') !== '' ? str_replace('\\', '/', $packPath) : PACK_DEFAULT) . '`، sha256 `' . hash_file('sha256', $packPath) . '`',
    '- قاعدة البيانات (SELECT بس): `' . $dbName . '`', '- النتيجة: **' . ($total === 0 ? 'مفيش ولا فرق' : $total . ' فرق') . '**، ومفيش أي حاجة اتحمّلت.', '',
    '| الجزء | اللي اتقارن | الفروق |', '|---|---|---:|'];
foreach ($facts as $sec => $f) {
    $lines[] = "| {$sec} | {$f} | " . count($diffs[$sec] ?? []) . ' |';
}
foreach ($diffs as $sec => $list) {
    $lines[] = '';
    $lines[] = "## {$sec}: " . count($list) . ' فرق';
    foreach (array_slice($list, 0, 200) as $l) {
        $lines[] = "- {$l}";
    }
    if (count($list) > 200) {
        $lines[] = '- … و' . (count($list) - 200) . ' تاني';
    }
}
$md = implode("\n", $lines) . "\n";
if (($opts['report'] ?? '') !== '') {
    file_put_contents((string)$opts['report'], $md);
}
echo $md;
echo "PACK_CHECK diffs={$total}\n";
exit($total === 0 ? 0 : 1);
