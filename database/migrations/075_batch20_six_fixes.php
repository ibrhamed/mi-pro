<?php
declare(strict_types=1);

/**
 * MI PRO Migration 075 — batch 20: the data side of the six confirmed fixes (docs/reports/batch20_six_fixes.md).
 *
 * Each step rests on a dated owner decision (docs/CONFLICTS_LEDGER.md, docs/xpro_sec_adoption_2026-12-10.md):
 *  1. Item 1 (L-24, owner 2026-12-03, confirmed 2026-12-10 xpro-sec QA 004): contract 0020841012 = PriceList212 (the code:
 *     CatalogRepository::CONTRACT_PRICE_YEARS). Its one order, WO 92030727, gets the order header the OLAP importer gives a
 *     2021 contract (price_year 2021, price_list_ref «العقد الموحد 2021»). It has no BOQ line: totals 0.00 / 0.00 before
 *     and after; consultant 0 (CatalogRepository::hasConsultant, L-23).
 *  2. Item 2a (L-10, owner 2026-12-10 «permits out of scope»): the rules row V-11 (D-11 / D-11B) stops being block_155 —
 *     severity info, title / formula saying the permit comparison is silenced (RulesEngine::PERMIT_CHECKS_SILENCED; code
 *     kept for Phase 3). Item 2b (L-09, owner 09-29 RN-033 §3): the rules row S-07 says «1 per transaction», P2 removed.
 *     Each one = a new rule version (rule_versions) — no recalculation proposals: no quantity / price derivation changes
 *     for any stored line (recalc_all is the money gate). The manual 308010515 line of #172 (11 × 50, Q-01) is untouched.
 *  3. Item 4 (owner 2026-12-06, ledger row 9 / K 1.11): contract_items gets the source of each price — nullable
 *     columns source_2026 / consultant_source_2026 / source_2021 / consultant_source_2021 = «file › sheet › row N». Filled
 *     ONLY where the stored price equals the value on that row of the official file (2026_حساب كميات عقد 2026 النهائي.xlsx,
 *     SHA-256 = SHA256SUMS.txt: «العقد الموحد» col D, «عقد الأستشاري» col C, PriceList212 col F by code_2021, Cnslt21 col F
 *     by code_2021; else Cnslt26.csv record N for the 2026 consultant). No match = NULL (never guessed). No price changes.
 *  4. Item 5 (xpro-sec adoption P2): rules gets decided_by ENUM('owner','official','ai') + decided_ref (date — citation),
 *     filled from RuleRegistry::DECIDED_BY (RuleRegistry::syncDecidedBy).
 * Gates (else everything rolled back, exit 4): every order's totals unchanged (92030727 = 0.00 / 0.00; #4 4,573,114.02,
 * #16 700,208.40, #74 2,505,189.26 / 298,943.31, #172 1,151,528.74 / 77,084.86, #173 3,347,334.05 / 401,680.08 named);
 * no contract_items price changes; #172's 308010515 line unchanged.
 *
 * Schema: --apply adds the columns (ALTER, before the transaction; only the missing ones); --dry-run never alters — it
 * measures what would be written. Idempotent: a second run changes nothing (changed=0, no event).
 * Usage: php database/migrations/075_batch20_six_fixes.php --dry-run|--apply
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\RuleRegistry;

$argvList = $argv ?? [];
$dryRun = in_array('--dry-run', $argvList, true);
if ($dryRun === in_array('--apply', $argvList, true)) {
    fwrite(STDERR, "Usage: php database/migrations/075_batch20_six_fixes.php --dry-run|--apply\n");
    exit(1);
}
$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dbName = (string)$config['db']['name'];

const M075_EVENT = 'data.migration_075';
const M075_WO = '92030727';
const M075_CONTRACT = '0020841012';
const M075_SRC_DIR = 'D:/Deskt/HORUS_LARAVEL_DATA/contract-sources/';
const M075_SRC_FILE = '2026_حساب كميات عقد 2026 النهائي.xlsx';
const M075_SRC_SHA = 'ea083baae6dd279860fed8b9a952d65647f1b7b6a0d884aa9789eaf05db02d73'; // SHA256SUMS.txt
const M075_CNSLT26 = 'C:/Users/ibrha/OneDrive/horus-maqawelona-fresh/csv_export/Cnslt26.csv';
/** Orders whose totals are named in the report (every order is checked: unchanged). */
const M075_WATCH = [4 => '252042997', 16 => '252113059', 74 => '252065378', 172 => '262089911', 173 => '252107706'];
const M075_SOURCE_COLS = ['source_2026', 'consultant_source_2026', 'source_2021', 'consultant_source_2021'];
const M075_RULE_TEXT = [
    'V-11' => ['severity' => 'info', 'note' => 'الدفعة 20: المقارنة بتصاريح بلدي (D-11 بالتصريح، D-11B) صامتة — قرار المالك 2026-12-10 (تصاريح بلدي برّه أي حساب أو مقارنة أو تنبيه؛ CONFLICTS_LEDGER L-10). القاعدة ما اتمسحتش، والكود محفوظ للمرحلة 3'],
    'S-07' => ['severity' => null, 'note' => 'الدفعة 20: تصريح العمل 308010515 = 1 لكل معاملة (قرار المالك 09-29، RN-033 §3)، ومفيش مضاعف حسب السطح، وعدد تصاريح بلدي (P2) اتشال من الحساب (المالك 2026-12-10، L-09)'],
];

foreach (['work_orders', 'wo_boq_items', 'contract_items', 'rules', 'rule_versions', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the earlier migrations first.\n");
        exit(1);
    }
}
$srcPath = M075_SRC_DIR . M075_SRC_FILE;
if (!is_file($srcPath) || hash_file('sha256', $srcPath) !== M075_SRC_SHA) {
    fwrite(STDERR, "REFUSED MIGRATION 075: {$srcPath} missing or its SHA-256 differs from SHA256SUMS.txt — nothing written.\n");
    exit(1);
}

/** Rows of a named sheet keyed by the real row number: [row => [col letter => value]]. */
function m075SheetRows(string $path, string $name): array
{
    $z = new ZipArchive();
    if ($z->open($path) !== true) {
        return [];
    }
    $shared = [];
    if (($ss = $z->getFromName('xl/sharedStrings.xml')) !== false) {
        foreach (simplexml_load_string($ss)->si as $si) {
            if (isset($si->t)) {
                $shared[] = (string)$si->t;
            } else {
                $t = '';
                foreach ($si->r as $r) {
                    $t .= (string)$r->t;
                }
                $shared[] = $t;
            }
        }
    }
    $wb = simplexml_load_string((string)$z->getFromName('xl/workbook.xml'));
    $rels = simplexml_load_string((string)$z->getFromName('xl/_rels/workbook.xml.rels'));
    $relMap = [];
    foreach ($rels->Relationship as $rel) {
        $relMap[(string)$rel['Id']] = (string)$rel['Target'];
    }
    $target = null;
    foreach ($wb->sheets->sheet as $sh) {
        if (trim((string)$sh['name']) === $name) {
            $a = $sh->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            $target = 'xl/' . ltrim($relMap[(string)$a['id']] ?? '', '/');
        }
    }
    $xml = $target !== null ? $z->getFromName($target) : false;
    $z->close();
    if ($xml === false) {
        return [];
    }
    $out = [];
    foreach (simplexml_load_string($xml)->sheetData->row as $row) {
        $cells = [];
        foreach ($row->c as $c) {
            preg_match('/^([A-Z]+)/', (string)$c['r'], $m);
            $t = (string)$c['t'];
            $v = $t === 's' ? ($shared[(int)$c->v] ?? '') : ($t === 'inlineStr' ? (string)($c->is->t ?? '') : (isset($c->v) ? (string)$c->v : ''));
            $cells[$m[1]] = trim($v);
        }
        $out[(int)$row['r']] = $cells;
    }
    return $out;
}

/** code => list of [row, value] from a sheet (9-digit codes with a numeric value only). */
function m075Index(array $rows, string $codeCol, string $valCol): array
{
    $o = [];
    foreach ($rows as $n => $c) {
        $code = (string)($c[$codeCol] ?? '');
        $v = (string)($c[$valCol] ?? '');
        if (preg_match('/^\d{9}$/', $code) === 1 && is_numeric($v)) {
            $o[$code][] = [$n, (float)$v];
        }
    }
    return $o;
}

$sheets = [
    'u26' => ['sheet' => 'العقد الموحد', 'col' => 'D'],
    'c26' => ['sheet' => 'عقد الأستشاري', 'col' => 'C'],
    'p21' => ['sheet' => 'PriceList212', 'col' => 'F'],
    'c21' => ['sheet' => 'Cnslt21', 'col' => 'F'],
];
$ix = [];
foreach ($sheets as $k => $s) {
    $ix[$k] = m075Index(m075SheetRows($srcPath, $s['sheet']), 'A', $s['col']);
    if ($ix[$k] === []) {
        fwrite(STDERR, "REFUSED MIGRATION 075: sheet «{$s['sheet']}» not read from {$srcPath} — nothing written.\n");
        exit(1);
    }
}
$cnslt26 = [];
$cnslt26Sha = is_file(M075_CNSLT26) ? hash_file('sha256', M075_CNSLT26) : '';
if ($cnslt26Sha !== '' && ($fh = fopen(M075_CNSLT26, 'rb')) !== false) {
    $rec = 0;
    while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        $rec++;
        $code = trim((string)preg_replace('/^\xEF\xBB\xBF/', '', (string)($r[0] ?? '')));
        $v = str_replace(',', '', trim((string)end($r)));
        if (preg_match('/^\d{9}$/', $code) === 1 && is_numeric($v)) {
            $cnslt26[$code][] = [$rec, (float)$v];
        }
    }
    fclose($fh);
}
/** «file › sheet › row N» of the first row of $code whose value equals $value (eps), or null. */
$sourceOf = static function (string $k, ?string $code, mixed $value, float $eps) use ($ix, $sheets): ?string {
    if ($code === null || $code === '' || $value === null || !isset($ix[$k][$code])) {
        return null;
    }
    foreach ($ix[$k][$code] as [$row, $v]) {
        if (abs($v - (float)$value) < $eps) {
            return M075_SRC_FILE . ' › ' . $sheets[$k]['sheet'] . ' › صف ' . $row;
        }
    }
    return null;
};

// ---- the wanted state of every contract_items row (item 4)
$wantSources = [];
$coverage = array_fill_keys(M075_SOURCE_COLS, 0);
$catalogRows = $pdo->query('SELECT * FROM contract_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
foreach ($catalogRows as $ci) {
    $code = (string)$ci['item_code'];
    $c21 = $ci['code_2021'] !== null && trim((string)$ci['code_2021']) !== '' ? trim((string)$ci['code_2021']) : null;
    $cons26 = $sourceOf('c26', $code, $ci['consultant_price'], 0.0001);
    if ($cons26 === null && isset($cnslt26[$code])) {
        foreach ($cnslt26[$code] as [$rec, $v]) {
            if (abs($v - (float)$ci['consultant_price']) < 0.0001) {
                $cons26 = 'Cnslt26.csv (horus-maqawelona csv_export) › سجل ' . $rec;
                break;
            }
        }
    }
    $w = [
        'source_2026' => $sourceOf('u26', $code, (float)$ci['contractor_price'] > 0 ? $ci['contractor_price'] : null, 0.005),
        'consultant_source_2026' => $cons26,
        'source_2021' => $sourceOf('p21', $c21, $ci['price_2021'], 0.005),
        'consultant_source_2021' => $sourceOf('c21', $c21, $ci['consultant_price_2021'], 0.0001),
    ];
    foreach ($w as $col => $v) {
        if ($v !== null) {
            $coverage[$col]++;
        }
    }
    $wantSources[(int)$ci['id']] = $w;
}

// ---- schema (apply only; DDL before the transaction)
$missingCols = [];
foreach (M075_SOURCE_COLS as $col) {
    if (!(bool)$pdo->query("SHOW COLUMNS FROM contract_items LIKE '{$col}'")->fetchColumn()) {
        $missingCols['contract_items'][] = $col;
    }
}
foreach (['decided_by', 'decided_ref'] as $col) {
    if (!(bool)$pdo->query("SHOW COLUMNS FROM rules LIKE '{$col}'")->fetchColumn()) {
        $missingCols['rules'][] = $col;
    }
}
$schemaAdded = [];
if (!$dryRun) {
    foreach ($missingCols['contract_items'] ?? [] as $col) {
        $pdo->exec("ALTER TABLE contract_items ADD COLUMN {$col} VARCHAR(255) NULL DEFAULT NULL COMMENT 'batch 20: source of the price (file › sheet › row)'");
        $schemaAdded[] = "contract_items.{$col}";
    }
    if (in_array('decided_by', $missingCols['rules'] ?? [], true)) {
        $pdo->exec("ALTER TABLE rules ADD COLUMN decided_by ENUM('owner','official','ai') NULL DEFAULT NULL COMMENT 'batch 20: who decided the rule'");
        $schemaAdded[] = 'rules.decided_by';
    }
    if (in_array('decided_ref', $missingCols['rules'] ?? [], true)) {
        $pdo->exec("ALTER TABLE rules ADD COLUMN decided_ref VARCHAR(255) NULL DEFAULT NULL COMMENT 'batch 20: date — citation of decided_by'");
        $schemaAdded[] = 'rules.decided_ref';
    }
}
$hasSourceCols = !$dryRun || !isset($missingCols['contract_items']);
$hasDecidedCols = !$dryRun || !isset($missingCols['rules']);

$t0 = microtime(true);
$audit = new AuditLogger($pdo);
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
$totalsAll = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $out[(int)$o['id']] = [round((float)$o['contractor_total'], 2), round((float)$o['consultant_total'], 2)];
    }
    return $out;
};
$priceSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, contractor_price, consultant_price,
    IFNULL(price_2021, 'n'), IFNULL(consultant_price_2021, 'n')) ORDER BY id SEPARATOR '|')) FROM contract_items")->fetchColumn();
$permit172 = static fn(): string => json_encode($pdo->query("SELECT id, quantity, contractor_unit_price, consultant_unit_price, contractor_line_total,
    consultant_line_total, source, source_ref, verification_state FROM wo_boq_items WHERE work_order_id = 172 AND item_code IN ('308010515', '309010515')
    ORDER BY id")->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);

$woStmt = $pdo->prepare('SELECT * FROM work_orders WHERE wo_number = :n AND contract_no = :c AND deleted_at IS NULL ORDER BY id');
$woStmt->execute([':n' => M075_WO, ':c' => M075_CONTRACT]);
$woRows = $woStmt->fetchAll(PDO::FETCH_ASSOC);
if (count($woRows) !== 1) {
    fwrite(STDERR, 'REFUSED MIGRATION 075: WO ' . M075_WO . ' on ' . M075_CONTRACT . ' is not exactly one order (' . count($woRows) . ") — nothing written.\n");
    exit(1);
}
$wo = $woRows[0];
$woId = (int)$wo['id'];
$woLines = (int)$pdo->query("SELECT COUNT(*) FROM wo_boq_items WHERE work_order_id = {$woId}")->fetchColumn();
$res = ['order' => null, 'rules' => [], 'sources' => 0, 'decided' => 0];
$changed = 0;
$before = $totalsAll();
$priceBefore = $priceSig();
$permitBefore = $permit172();
$pdo->beginTransaction();
try {
    // ---- item 1: the order header of 92030727 (price year of its contract, as the OLAP importer writes a 2021 contract)
    $year = CatalogRepository::contractPriceYear($wo);
    $ref = CatalogRepository::priceListRef($year);
    if ($year !== 2021) {
        throw new DomainException('contract ' . M075_CONTRACT . ' is not 2021 in CONTRACT_PRICE_YEARS (the code change of item 1 is missing)');
    }
    if ((int)($wo['price_year'] ?? 0) !== $year || (string)$wo['price_list_ref'] !== $ref) {
        $pdo->prepare('UPDATE work_orders SET price_year = :y, price_list_ref = :r WHERE id = :id')->execute([':y' => $year, ':r' => $ref, ':id' => $woId]);
        $res['order'] = ['id' => $woId, 'from' => [$wo['price_year'], $wo['price_list_ref']], 'to' => [$year, $ref], 'lines' => $woLines];
        $changed++;
    }

    // ---- item 2: the rules rows V-11 / S-07 (text + V-11 severity), a new version each; no proposals (no money)
    foreach (M075_RULE_TEXT as $rid => $spec) {
        $def = RuleRegistry::canonicalDefinition($rid);
        $row = $pdo->query('SELECT * FROM rules WHERE rule_id = ' . $pdo->quote($rid))->fetch(PDO::FETCH_ASSOC);
        if ($def === null || $row === false) {
            throw new DomainException("rule {$rid} missing (registry or rules table)");
        }
        $sev = $spec['severity'] ?? (string)$row['severity'];
        if ((string)$row['title'] === (string)$def['title'] && (string)$row['formula'] === (string)$def['formula'] && (string)$row['severity'] === $sev) {
            continue;
        }
        $ver = (int)$row['current_version'] + 1;
        $pdo->prepare('UPDATE rules SET title = :t, formula = :f, severity = :s, current_version = :v, updated_by = :u WHERE rule_id = :rid')
            ->execute([':t' => $def['title'], ':f' => $def['formula'], ':s' => $sev, ':v' => $ver, ':u' => $adminId ?: null, ':rid' => $rid]);
        $pdo->prepare('INSERT INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note, changed_by)
            VALUES (:rid, :v, :f, :tol, :s, :sref, :note, :u)')
            ->execute([':rid' => $rid, ':v' => $ver, ':f' => $def['formula'], ':tol' => $row['tolerance'], ':s' => $sev, ':sref' => $row['source_ref'],
                ':note' => $spec['note'] . ' (migration 075)', ':u' => $adminId ?: null]);
        $res['rules'][] = ['rule_id' => $rid, 'version' => ((int)$row['current_version']) . ' → ' . $ver, 'severity' => $row['severity'] . ' → ' . $sev];
        $changed++;
    }

    // ---- item 4: the source of each price (only where the stored value equals the official row)
    if ($hasSourceCols) {
        $cur = [];
        foreach ($pdo->query('SELECT id, ' . implode(', ', M075_SOURCE_COLS) . ' FROM contract_items')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cur[(int)$r['id']] = $r;
        }
        $upd = $pdo->prepare('UPDATE contract_items SET source_2026 = :a, consultant_source_2026 = :b, source_2021 = :c, consultant_source_2021 = :d WHERE id = :id');
        foreach ($wantSources as $id => $w) {
            $now = $cur[$id] ?? [];
            $same = true;
            foreach (M075_SOURCE_COLS as $col) {
                if (($now[$col] ?? null) !== $w[$col]) {
                    $same = false;
                }
            }
            if ($same) {
                continue;
            }
            $upd->execute([':a' => $w['source_2026'], ':b' => $w['consultant_source_2026'], ':c' => $w['source_2021'], ':d' => $w['consultant_source_2021'], ':id' => $id]);
            $res['sources']++;
        }
    } else {
        $res['sources'] = count(array_filter($wantSources, static fn(array $w): bool => array_filter($w) !== []));
    }
    $changed += $res['sources'];

    // ---- item 5: decided_by on every rule
    if ($hasDecidedCols) {
        $res['decided'] = (new RuleRegistry($pdo))->syncDecidedBy();
    } else {
        $res['decided'] = (int)$pdo->query('SELECT COUNT(*) FROM rules')->fetchColumn();
    }
    $changed += $res['decided'];

    // ---- gates
    $after = $totalsAll();
    $moved = [];
    foreach ($after as $id => $tt) {
        if (($before[$id] ?? null) !== $tt) {
            $moved[] = $id . ': ' . json_encode($before[$id] ?? null) . ' → ' . json_encode($tt);
        }
    }
    $gateFail = [];
    if ($moved !== []) {
        $gateFail[] = 'order totals moved: ' . implode(' | ', $moved);
    }
    if ($after[$woId] !== [0.0, 0.0]) {
        $gateFail[] = 'WO ' . M075_WO . ' = ' . json_encode($after[$woId]) . ' ≠ 0.00 / 0.00';
    }
    if (($after[172] ?? null) !== [1151528.74, 77084.86]) {
        $gateFail[] = '#172 = ' . json_encode($after[172] ?? null) . ' ≠ 1,151,528.74 / 77,084.86';
    }
    if ($priceSig() !== $priceBefore) {
        $gateFail[] = 'a contract_items price changed';
    }
    if ($permit172() !== $permitBefore) {
        $gateFail[] = "#172's 308010515 line changed";
    }
    if ($gateFail !== []) {
        throw new DomainException(implode(' ; ', $gateFail));
    }
    if ($changed > 0) {
        $audit->log($woId, M075_EVENT, $adminId ?: null, 'admin', ['order' => [$wo['price_year'], $wo['price_list_ref']]],
            ['order' => $res['order'], 'rules' => $res['rules'], 'sources' => $res['sources'], 'decided' => $res['decided'], 'schema' => $schemaAdded],
            'migration 075 (الدفعة 20): 0020841012 = PriceList212 (L-24)، V-11 / S-07 (L-10 / L-09)، مصدر كل سعر في contract_items، decided_by لكل قاعدة');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 075 GATE FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(4);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 075 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

// ---------------------------------------------------------------------------------------------------------------- report
$seconds = round(microtime(true) - $t0, 1);
$state = $changed === 0 ? 'already' : 'before';
$n2 = static fn(float $v): string => number_format($v, 2);
$byDecided = [];
foreach (RuleRegistry::DECIDED_BY as $d) {
    $byDecided[$d[0]] = ($byDecided[$d[0]] ?? 0) + 1;
}
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration075', $dbName, $dryRun);
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 075 — الدفعة 20: الستة تصليحات (الجزء الخاص بالبيانات)';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتقاس واترجع، من غير ALTER)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث — state={$state} changed={$changed}.";
    $L[] = '- المصدر الرسمي: `' . $srcPath . '` (SHA-256 ' . M075_SRC_SHA . ' = SHA256SUMS.txt)، و`' . M075_CNSLT26 . '` (SHA-256 ' . ($cnslt26Sha !== '' ? $cnslt26Sha : 'مش موجود') . ').';
    $L[] = '- الأعمدة: ' . ($schemaAdded !== [] ? 'اتضافت ' . implode('، ', $schemaAdded) : ($missingCols === [] ? 'موجودة' : 'ناقصة (dry-run ما بيعملش ALTER): ' . json_encode($missingCols, JSON_UNESCAPED_UNICODE))) . '.';
    $L[] = '';
    $L[] = '| البند | القيمة |';
    $L[] = '|---|---|';
    $L[] = '| 1. أمر ' . M075_WO . ' (#' . $woId . '، عقد ' . M075_CONTRACT . ') | ' . ($res['order'] !== null ? 'price_year ' . json_encode($res['order']['from'], JSON_UNESCAPED_UNICODE) . ' ← ' . json_encode($res['order']['to'], JSON_UNESCAPED_UNICODE) : 'زي ما هو') . '؛ سطور المقايسة ' . $woLines . '؛ الإجمالي ' . $n2($before[$woId][0]) . ' / ' . $n2($before[$woId][1]) . ' ← ' . $n2($after[$woId][0]) . ' / ' . $n2($after[$woId][1]) . ' |';
    $L[] = '| 2. القواعد V-11 / S-07 | ' . ($res['rules'] === [] ? 'زي ما هي' : implode('؛ ', array_map(static fn(array $r): string => $r['rule_id'] . ' v' . $r['version'] . ' (' . $r['severity'] . ')', $res['rules']))) . ' |';
    $L[] = '| 2. سطر 308010515 في #172 | ما اتلمسش (يدوي، Q-01، 11 × 50) |';
    $L[] = '| 4. صفوف contract_items اتكتب مصدرها | ' . $res['sources'] . ' من ' . count($catalogRows) . ' |';
    foreach (M075_SOURCE_COLS as $col) {
        $L[] = "| 4. {$col} (مطابق للملف) | {$coverage[$col]} من " . count($catalogRows) . '؛ الباقي NULL |';
    }
    $L[] = '| 5. decided_by | ' . $res['decided'] . ' صف اتكتب؛ الخريطة: owner ' . ($byDecided['owner'] ?? 0) . '، official ' . ($byDecided['official'] ?? 0) . '، ai ' . ($byDecided['ai'] ?? 0) . ' |';
    foreach (M075_WATCH as $wid => $wn) {
        $L[] = "| #{$wid} ({$wn}) | " . (isset($after[$wid]) ? $n2($after[$wid][0]) . ' / ' . $n2($after[$wid][1]) . ' (ما اتغيرش)' : 'مش موجود') . ' |';
    }
    $L[] = '| أوامر اتغير إجماليها | 0 (كل الأوامر ' . count($after) . ' زي ما هي) |';
    $L[] = '| أسعار contract_items | ما اتغيرتش (بصمة واحدة قبل وبعد) |';
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 075 on DB={$dbName}: state={$state} changed={$changed} changed_orders=0"
    . ' order=' . ($res['order'] !== null ? 'set' : 'same') . ' rules=' . count($res['rules']) . ' sources=' . $res['sources'] . ' decided=' . $res['decided']
    . ' schema=' . ($schemaAdded !== [] ? implode(',', $schemaAdded) : ($missingCols === [] ? 'present' : 'missing(dry-run)'))
    . ' coverage=' . json_encode($coverage) . " wo92030727={$n2($after[$woId][0])}/{$n2($after[$woId][1])} ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
