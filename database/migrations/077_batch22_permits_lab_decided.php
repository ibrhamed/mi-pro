<?php
declare(strict_types=1);

/**
 * MI PRO Migration 077 — batch 22: the data side of three owner / coordinator decisions of 2026-12-10
 * (docs/reports/batch22_permits_lab_decided.md, docs/CONFLICTS_LEDGER.md). No money moves.
 *
 *  A. L-10 (owner 2026-12-10 «ممنوع تصاريح بلدي في أي حساب أو مقارنة أو تنبيه»): the rest of the Balady-permit checks are
 *     silenced in the code (RulesEngine::PERMIT_CHECKS_SILENCED, like V-11 in batch 20 / migration 075): V-33's «تصاريح
 *     الحفر (بلدي)» missing document (the as-built / SAP issue parts stay), D-13's duplicate permits (duplicate files stay)
 *     and D-08B (the contract number the permit parser reads vs the order's contract — it never decides the contract or the
 *     price year: those come from work_orders.contract_no through CatalogRepository::CONTRACT_PRICE_YEARS). The rules rows
 *     V-33 / V-13 / V-08B take the registry text (RuleRegistry::canonicalDefinition; V-08B severity warning → info) and S-07
 *     its new source_ref (P1 by surface only, no Balady permit reader) — a new version each (rule_versions), the rule kept
 *     and active. No recalculation proposal (no quantity / price derivation changes; recalc_all is the money gate).
 *  B. The 17 lab items 307010001–307050003 are not in the 2026 list of Contracts.xlsx (docs/contracts_xlsx_check_2026-12-10.md):
 *     they are already contract_items.cancelled_in_2026 = 1 (migration 061, rows 1856–1872); the second official
 *     confirmation is appended to cancelled_2026_ref in 061's convention («… · تأكيد: <file> <where>»), read here from the
 *     file itself (Sheet1: the code on a «العقد الموحد لعام 2021» row with the stored price_2021, on no «… 2026» row; else
 *     nothing written). The engine already never proposes / prices them on a 2026 order (CatalogRepository::
 *     isCancelledCodeForYear / isCancelledIn2026, decision ق1). No price cell changes.
 *  C. decided_by (coordinator 2026-12-10, L-37): V-12D / V-38 / T-04 / V-47 / S-07 → 'ai' with «محتاج تأكيد المالك»; the
 *     ledger citations of K-02 / S-13 → the current line. Written by RuleRegistry::syncDecidedBy (the batch-20 columns;
 *     skipped and reported when migration 075 has not added them — 075 then writes the same map).
 * Gates (else everything rolled back, exit 4): every order's totals unchanged (#172 = 1,151,528.74 / 77,084.86 exactly;
 * #4 / #16 / #74 / #173 named in the report); no contract_items price changes; cancelled_in_2026 of every row unchanged
 * except the 17 lab rows (which must end at 1).
 *
 * --dry-run (default; it wins over --apply when both are given) applies, measures and rolls back; --apply commits. Idempotent: a re-run changes nothing (changed=0,
 * no event). One audit event data.migration_077 when something is written.
 * Batch 22 review M1: refuses (exit 1, nothing written) unless batch 20 is on the DB — rules.decided_by AND an audit event
 * data.migration_075* (RuleRegistry::batch20Refusal): before 075 it would write S-07's full definition first and swallow
 * batch 20's own rule_versions line. --check-prereq runs only that check (read-only; scripts/apply_batch.ps1 -Batch 22
 * calls it before the backup): exit 0 «PREREQ OK», exit 1 the refusal.
 * Usage: php database/migrations/077_batch22_permits_lab_decided.php [--dry-run|--apply|--check-prereq]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\RuleRegistry;

$argvList = $argv ?? [];
// --dry-run wins over --apply: tests/run_tests.ps1 runs the first-apply dry run as «<step entry> --dry-run», and the
// step entry is «077_….php --apply»
$dryRun = in_array('--dry-run', $argvList, true) || !in_array('--apply', $argvList, true);
$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dbName = (string)$config['db']['name'];

const M077_EVENT = 'data.migration_077';
/** Orders whose totals are named in the report (every order is checked: unchanged). */
const M077_WATCH = [4 => '252042997', 16 => '252113059', 74 => '252065378', 172 => '262089911', 173 => '252107706'];
const M077_172 = [1151528.74, 77084.86];
/** The rules rows that take the registry text (A) and the change note of their new version. */
const M077_RULES = [
    'V-33' => 'الدفعة 22: جزء «تصاريح الحفر (بلدي)» في المستندات الناقصة صامت (RulesEngine::PERMIT_CHECKS_SILENCED) — قرار المالك 2026-12-10، CONFLICTS_LEDGER L-10؛ الأزبلت وصرفية SAP زي ما هم، والكود محفوظ للمرحلة 3',
    'V-13' => 'الدفعة 22: جزء تصاريح بلدي المكررة في D-13 صامت (RulesEngine::PERMIT_CHECKS_SILENCED) — قرار المالك 2026-12-10، L-10؛ الملفات المكررة زي ما هي، والكود محفوظ للمرحلة 3',
    'V-08B' => 'الدفعة 22: D-08B (رقم العقد من التصاريح مقابل عقد الأمر) صامت (RulesEngine::PERMIT_CHECKS_SILENCED) — قرار المالك 2026-12-10، L-10؛ D-08B نفسه ما بيحددش العقد ولا سنة التسعير، والكود محفوظ للمرحلة 3',
    'S-07' => 'الدفعة 22: source_ref = P1 حسب نوع الأمر وسطح الحفر بس، من غير قارئ تصاريح بلدي (P2 اتشال في الدفعة 20، L-09 / L-10)',
];
/** Contracts.xlsx (owner's file, docs/contracts_xlsx_check_2026-12-10.md): the copies with the same SHA-256; the first found is read. */
const M077_SRC = ['D:/HORUS ACOS/Contracts.xlsx', 'D:/مجلد التنزيلات/38833FF26BA1D.UnigramPreview_g9c9v27vpyspw!App/Contracts.xlsx'];
const M077_SRC_SHA = '3a56b3b5221184dc23b65ecb771432a6d77b3157446a02b1aee6d379ea675868';
const M077_Y21 = 'العقد الموحد لعام 2021';
const M077_Y26 = 'العقد الموحد لعام 2026';

foreach (['work_orders', 'contract_items', 'rules', 'rule_versions', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the earlier migrations first.\n");
        exit(1);
    }
}
// M1 (batch 22 review): batch 20 (075) must be on the DB first
$b20Refusal = (new RuleRegistry($pdo))->batch20Refusal();
if ($b20Refusal !== null) {
    fwrite(STDERR, "REFUSED MIGRATION 077 on DB={$dbName}: {$b20Refusal}. Nothing written.\n");
    exit(1);
}
if (in_array('--check-prereq', $argvList, true)) {
    echo "PREREQ OK MIGRATION 077 on DB={$dbName}: batch 20 (075) applied (rules.decided_by + data.migration_075*). Nothing written.\n";
    exit(0);
}
if (!(bool)$pdo->query("SHOW COLUMNS FROM contract_items LIKE 'cancelled_2026_ref'")->fetchColumn()) {
    fwrite(STDERR, "REFUSED MIGRATION 077: contract_items.cancelled_in_2026 / cancelled_2026_ref missing — apply migration 061 first. Nothing written.\n");
    exit(1);
}
$srcPath = null;
foreach (M077_SRC as $p) {
    if (is_file($p) && hash_file('sha256', $p) === M077_SRC_SHA) {
        $srcPath = $p;
        break;
    }
}
if ($srcPath === null) {
    fwrite(STDERR, 'REFUSED MIGRATION 077: Contracts.xlsx (SHA-256 ' . M077_SRC_SHA . ') not found at ' . implode(' / ', M077_SRC) . " — nothing written.\n");
    exit(1);
}

/** Sheet1 of Contracts.xlsx: code => list of [row, contract (col G), unit price (col E)]. */
function m077ContractsRows(string $path): array
{
    $z = new ZipArchive();
    if ($z->open($path) !== true) {
        return [];
    }
    $shared = [];
    if (($ss = $z->getFromName('xl/sharedStrings.xml')) !== false) {
        foreach (simplexml_load_string($ss)->si as $si) {
            $t = isset($si->t) ? (string)$si->t : '';
            if (!isset($si->t)) {
                foreach ($si->r as $r) {
                    $t .= (string)$r->t;
                }
            }
            $shared[] = $t;
        }
    }
    $xml = $z->getFromName('xl/worksheets/sheet1.xml');
    $z->close();
    if ($xml === false) {
        return [];
    }
    $out = [];
    foreach (simplexml_load_string($xml)->sheetData->row as $row) {
        $c = [];
        foreach ($row->c as $cell) {
            preg_match('/^([A-Z]+)/', (string)$cell['r'], $m);
            $t = (string)$cell['t'];
            $c[$m[1]] = trim($t === 's' ? ($shared[(int)$cell->v] ?? '') : ($t === 'inlineStr' ? (string)($cell->is->t ?? '') : (string)($cell->v ?? '')));
        }
        $code = (string)($c['A'] ?? '');
        if (preg_match('/^\d{9}$/', $code) === 1) {
            $out[$code][] = [(int)$row['r'], (string)($c['G'] ?? ''), (string)($c['E'] ?? '')];
        }
    }
    return $out;
}

$contracts = m077ContractsRows($srcPath);
if (count($contracts) < 1000) {
    fwrite(STDERR, "REFUSED MIGRATION 077: Sheet1 of {$srcPath} not read — nothing written.\n");
    exit(1);
}

// ---- B: the wanted ref of the 17 lab rows (the 2021 identity of the cancelled list, lab category)
$labCodes = array_values(array_filter(CatalogRepository::CANCELLED_2021_CODES, static fn(string $c): bool => preg_match('/^3070[1-5]000[1-5]$/', $c) === 1));
$labRows = $pdo->query("SELECT id, item_code, code_2021, price_2021, cancelled_in_2026, cancelled_2026_ref FROM contract_items WHERE item_code IN ('"
    . implode("','", $labCodes) . "') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$labPlan = [];
$labErr = [];
foreach ($labRows as $r) {
    $code = (string)$r['item_code'];
    $rows = $contracts[$code] ?? [];
    $r21 = array_values(array_filter($rows, static fn(array $x): bool => $x[1] === M077_Y21));
    $r26 = array_values(array_filter($rows, static fn(array $x): bool => $x[1] === M077_Y26));
    if (count($r21) !== 1 || $r26 !== [] || $r['price_2021'] === null || abs((float)$r21[0][2] - (float)$r['price_2021']) > 0.005) {
        $labErr[] = $code . ' ' . json_encode([$r21, $r26, $r['price_2021']], JSON_UNESCAPED_UNICODE);
        continue;
    }
    $suffix = ' · تأكيد: Contracts.xlsx صف ' . $r21[0][0] . ' = «' . M077_Y21 . '» بس، مش في «' . M077_Y26 . '»';
    $old = (string)($r['cancelled_2026_ref'] ?? '');
    $new = str_contains($old, 'Contracts.xlsx') ? $old : (trim($old) === '' ? ltrim($suffix, ' ·') : $old . $suffix);
    if (mb_strlen($new) > 255) {
        $labErr[] = $code . ': cancelled_2026_ref would exceed 255 characters';
        continue;
    }
    $labPlan[(int)$r['id']] = ['code' => $code, 'row' => $r21[0][0], 'was' => (int)$r['cancelled_in_2026'], 'old' => $old, 'new' => $new];
}
if (count($labCodes) !== 17 || count($labRows) !== 17 || $labErr !== []) {
    fwrite(STDERR, 'REFUSED MIGRATION 077: the 17 lab rows do not match Contracts.xlsx (codes ' . count($labCodes) . ', rows ' . count($labRows) . '): '
        . implode(' | ', $labErr) . " — nothing written.\n");
    exit(1);
}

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
$cancelSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, cancelled_in_2026) ORDER BY id SEPARATOR '|')) FROM contract_items WHERE id NOT IN ("
    . implode(',', array_keys($labPlan)) . ')')->fetchColumn();
$hasDecided = (bool)$pdo->query("SHOW COLUMNS FROM rules LIKE 'decided_by'")->fetchColumn();
$res = ['rules' => [], 'lab' => 0, 'lab_flag' => 0, 'decided' => 0];
$changed = 0;
$before = $totalsAll();
$priceBefore = $priceSig();
$cancelBefore = $cancelSig();
$pdo->beginTransaction();
try {
    // ---- A: the rules rows V-33 / V-13 / V-08B (text, V-08B severity) and S-07 (source_ref) — a new version each
    foreach (M077_RULES as $rid => $note) {
        $def = RuleRegistry::canonicalDefinition($rid);
        $row = $pdo->query('SELECT * FROM rules WHERE rule_id = ' . $pdo->quote($rid))->fetch(PDO::FETCH_ASSOC);
        if ($def === null || $row === false) {
            throw new DomainException("rule {$rid} missing (registry or rules table)");
        }
        $want = ['title' => (string)$def['title'], 'formula' => (string)$def['formula'], 'severity' => (string)$def['severity'], 'source_ref' => (string)$def['source_ref']];
        $diff = array_keys(array_filter($want, static fn(string $v, string $k): bool => (string)$row[$k] !== $v, ARRAY_FILTER_USE_BOTH));
        if ($diff === []) {
            continue;
        }
        $ver = (int)$row['current_version'] + 1;
        $pdo->prepare('UPDATE rules SET title = :t, formula = :f, severity = :s, source_ref = :sr, current_version = :v, updated_by = :u WHERE rule_id = :rid')
            ->execute([':t' => $want['title'], ':f' => $want['formula'], ':s' => $want['severity'], ':sr' => $want['source_ref'], ':v' => $ver, ':u' => $adminId ?: null, ':rid' => $rid]);
        $pdo->prepare('INSERT INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note, changed_by)
            VALUES (:rid, :v, :f, :tol, :s, :sref, :note, :u)')
            ->execute([':rid' => $rid, ':v' => $ver, ':f' => $want['formula'], ':tol' => $row['tolerance'], ':s' => $want['severity'], ':sref' => $want['source_ref'],
                ':note' => $note . ' (migration 077)', ':u' => $adminId ?: null]);
        $res['rules'][] = ['rule_id' => $rid, 'version' => $row['current_version'] . ' → ' . $ver, 'severity' => $row['severity'] . ' → ' . $want['severity'], 'fields' => $diff];
        $changed++;
    }

    // ---- B: the 17 lab rows — cancelled_in_2026 = 1 (already, 061) + the Contracts.xlsx confirmation on the ref
    $upd = $pdo->prepare('UPDATE contract_items SET cancelled_in_2026 = 1, cancelled_2026_ref = :r WHERE id = :id');
    foreach ($labPlan as $id => $p) {
        if ($p['was'] === 1 && $p['new'] === $p['old']) {
            continue;
        }
        $upd->execute([':r' => $p['new'], ':id' => $id]);
        $res['lab']++;
        $res['lab_flag'] += $p['was'] === 1 ? 0 : 1;
    }
    $changed += $res['lab'];

    // ---- C: decided_by on every rule (RuleRegistry::DECIDED_BY of batch 22)
    if ($hasDecided) {
        $res['decided'] = (new RuleRegistry($pdo))->syncDecidedBy();
        $changed += $res['decided'];
    }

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
    if (($after[172] ?? null) !== M077_172) {
        $gateFail[] = '#172 = ' . json_encode($after[172] ?? null) . ' ≠ 1,151,528.74 / 77,084.86';
    }
    if ($priceSig() !== $priceBefore) {
        $gateFail[] = 'a contract_items price changed';
    }
    if ($cancelSig() !== $cancelBefore) {
        $gateFail[] = 'cancelled_in_2026 changed on a row other than the 17 lab rows';
    }
    if ((int)$pdo->query('SELECT COUNT(*) FROM contract_items WHERE cancelled_in_2026 = 1 AND id IN (' . implode(',', array_keys($labPlan)) . ')')->fetchColumn() !== 17) {
        $gateFail[] = 'a lab row is not cancelled_in_2026 = 1';
    }
    if ($gateFail !== []) {
        throw new DomainException(implode(' ; ', $gateFail));
    }
    if ($changed > 0) {
        $audit->log(null, M077_EVENT, $adminId ?: null, 'admin', null,
            ['rules' => $res['rules'], 'lab_refs' => $res['lab'], 'lab_flag_set' => $res['lab_flag'], 'decided' => $res['decided'], 'source' => basename($srcPath) . ' ' . M077_SRC_SHA],
            'migration 077 (الدفعة 22): V-33 / D-13 / D-08B صامتين على تصاريح بلدي (L-10)، S-07 source_ref، بنود المختبر الـ 17 مش في قائمة 2026 (Contracts.xlsx)، decided_by (L-37)؛ مفيش فلوس اتحركت');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 077 GATE FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(4);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 077 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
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
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration077', $dbName, $dryRun);
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 077 — الدفعة 22: تصاريح بلدي صامتة (V-33 / D-13 / D-08B)، بنود المختبر الـ 17، وdecided_by';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتقاس واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث — state={$state} changed={$changed}.";
    $L[] = '- مصدر بنود المختبر: `' . $srcPath . '` (SHA-256 ' . M077_SRC_SHA . ')، Sheet1: العمود A = الكود، G = القائمة، E = السعر.';
    $L[] = '';
    $L[] = '| البند | القيمة |';
    $L[] = '|---|---|';
    $L[] = '| A. القواعد (نسخة جديدة لكل واحدة) | ' . ($res['rules'] === [] ? 'زي ما هي' : implode('؛ ', array_map(static fn(array $r): string => $r['rule_id'] . ' v' . $r['version'] . ' (' . $r['severity'] . '؛ ' . implode('، ', $r['fields']) . ')', $res['rules']))) . ' |';
    $L[] = '| B. صفوف المختبر الـ 17 (cancelled_in_2026 = 1) | ' . $res['lab'] . ' صف اتضاف لمرجعه تأكيد Contracts.xlsx؛ اتعلّم من جديد ' . $res['lab_flag'] . ' (الباقي كان 1 من migration 061) |';
    foreach ($labPlan as $id => $p) {
        $L[] = "| B. #{$id} {$p['code']} | Contracts.xlsx صف {$p['row']} = «" . M077_Y21 . '» بس |';
    }
    $L[] = '| C. decided_by | ' . ($hasDecided ? $res['decided'] . ' صف اتكتب' : 'العمود مش موجود (migration 075 ما اتطبقتش) — اتساب، و075 بتكتب نفس الخريطة') . '؛ الخريطة: owner ' . ($byDecided['owner'] ?? 0) . '، official ' . ($byDecided['official'] ?? 0) . '، ai ' . ($byDecided['ai'] ?? 0) . ' |';
    foreach (M077_WATCH as $wid => $wn) {
        $L[] = "| #{$wid} ({$wn}) | " . (isset($after[$wid]) ? $n2($after[$wid][0]) . ' / ' . $n2($after[$wid][1]) . ' (ما اتغيرش)' : 'مش موجود') . ' |';
    }
    $L[] = '| أوامر اتغير إجماليها | 0 (كل الأوامر ' . count($after) . ' زي ما هي) |';
    $L[] = '| أسعار contract_items | ما اتغيرتش (بصمة واحدة قبل وبعد) |';
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 077 on DB={$dbName}: state={$state} changed={$changed} changed_orders=0"
    . ' rules=' . count($res['rules']) . ' lab_refs=' . $res['lab'] . ' decided=' . ($hasDecided ? (string)$res['decided'] : 'skipped(no-075)')
    . " #172={$n2($after[172][0])}/{$n2($after[172][1])} ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
