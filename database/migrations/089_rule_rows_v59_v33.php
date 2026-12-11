<?php
declare(strict_types=1);

/**
 * MI PRO Migration 089 — batch 32: the rules rows of V-59 and V-33 = the registry (RuleRegistry::canonicalDefinition).
 * V-59 (L-21, 030cf64b): the formula of the row still read «مستني قرار المالك» while the code (info, weight 0, annex tile)
 * and the registry carry the L-21 text. V-33 (batch 32 G2, docs/design_b32_exit_round2_gaps_2026-12-11.md): a SAP
 * disbursement is no longer a «missing before 155» document (board item 5 / D-02B information only). Title / formula /
 * severity / source_ref copied from the registry; a new rule_versions row for each (a plain INSERT as 088: a version already there fails on uq_rule_ver and rolls
 * everything back — review LOW-1), the rule
 * kept and active. No order data, no money (the readiness change is the code's, recomputed by recalc_all).
 * Gates (else rolled back, exit 4): every order's totals unchanged; no BOQ line changes; only the two rules change.
 *
 * --dry-run (default; wins over --apply) applies, measures and rolls back; --apply commits. Idempotent: a rule whose row
 * already equals the registry is skipped; a re-run changes nothing (changed=0, no event).
 * Usage: php database/migrations/089_rule_rows_v59_v33.php [--dry-run|--apply] [--confirm=APPLY-MI_PRO]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\ApplyGuard;
use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\RuleRegistry;

$argvList = $argv ?? [];
$dryRun = in_array('--dry-run', $argvList, true) || !in_array('--apply', $argvList, true);
$confirm = '';
foreach ($argvList as $a) {
    if (str_starts_with((string)$a, '--confirm=')) {
        $confirm = substr((string)$a, 10);
    }
}
$config = require $rootDir . '/config/config.php';
$dbName = (string)$config['db']['name'];
$refusal = ApplyGuard::refusal($dbName, !$dryRun, $confirm);
if ($refusal !== null) {
    fwrite(STDERR, $refusal . "\n");
    exit(1);
}
$pdo = Database::connect($config['db']);
$pdo->exec('SET SESSION group_concat_max_len = 1073741824'); // review M-3: the signatures cover EVERY row (default 1024 would cut), as 087

const M089_EVENT = 'data.migration_089';
const M089_TAG = '(migration 089)';
const M089_NOTES = [
    'V-59' => 'L-21 (030cf64b): نص القاعدة = الـ registry — معلومة بوزن 0 في خانة الملحق، مش «مستني قرار المالك»',
    'V-33' => 'الدفعة 32 G2: صرفية SAP مش مستند ناقص قبل 155 (البند 5 / D-02B معلومة بس) — الأزبلت زي ما هو',
];
const M089_FIELDS = ['title', 'formula', 'severity', 'source_ref'];

foreach (['rules', 'rule_versions', 'work_orders', 'wo_boq_items', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the earlier migrations first.\n");
        exit(1);
    }
}

$t0 = microtime(true);
$audit = new AuditLogger($pdo);
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
$totalsSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, contractor_total, consultant_total, status) ORDER BY id SEPARATOR '|')) FROM work_orders")->fetchColumn();
$boqSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, quantity, contractor_line_total, verification_state) ORDER BY id SEPARATOR '|')) FROM wo_boq_items")->fetchColumn();
$rulesSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', rule_id, title, formula, severity, IFNULL(source_ref, ''), current_version, is_active) ORDER BY rule_id SEPARATOR '|')) FROM rules WHERE rule_id NOT IN ('"
    . implode("','", array_keys(M089_NOTES)) . "')")->fetchColumn();
$res = ['rules' => []];
$changed = 0;
$before = [$totalsSig(), $boqSig(), $rulesSig()];
$pdo->beginTransaction();
try {
    foreach (M089_NOTES as $rid => $note) {
        $row = $pdo->query('SELECT * FROM rules WHERE rule_id = ' . $pdo->quote($rid))->fetch(PDO::FETCH_ASSOC);
        $def = RuleRegistry::canonicalDefinition($rid);
        if ($row === false || $def === null) {
            throw new DomainException("rule {$rid} missing (registry or rules table)");
        }
        $diff = [];
        $want = [];
        foreach (M089_FIELDS as $f) {
            $want[$f] = array_key_exists($f, $def) ? (string)$def[$f] : (string)$row[$f];
            if ($want[$f] !== (string)$row[$f]) {
                $diff[] = $f;
            }
        }
        if ($diff === []) {
            continue;
        }
        $ver = (int)$row['current_version'] + 1;
        $pdo->prepare('UPDATE rules SET title = :t, formula = :f, severity = :s, source_ref = :sref, current_version = :v, updated_by = :u WHERE rule_id = :rid')
            ->execute([':t' => $want['title'], ':f' => $want['formula'], ':s' => $want['severity'], ':sref' => $want['source_ref'], ':v' => $ver,
                ':u' => $adminId ?: null, ':rid' => $rid]);
        $pdo->prepare('INSERT INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note, changed_by)
            VALUES (:rid, :v, :f, :tol, :s, :sref, :note, :u)')
            ->execute([':rid' => $rid, ':v' => $ver, ':f' => $want['formula'], ':tol' => $row['tolerance'], ':s' => $want['severity'],
                ':sref' => $want['source_ref'], ':note' => mb_substr($note . ' ' . M089_TAG, 0, 500), ':u' => $adminId ?: null]);
        $res['rules'][] = ['rule_id' => $rid, 'version' => $row['current_version'] . ' → ' . $ver, 'fields' => implode(' / ', $diff)];
        $changed++;
    }

    $after = [$totalsSig(), $boqSig(), $rulesSig()];
    $gateFail = [];
    foreach (['order totals / status', 'BOQ lines', 'rules other than V-59 / V-33'] as $i => $what) {
        if ($after[$i] !== $before[$i]) {
            $gateFail[] = "{$what} changed";
        }
    }
    if ($gateFail !== []) {
        throw new DomainException(implode(' ; ', $gateFail));
    }
    if ($changed > 0) {
        $audit->log(null, M089_EVENT, $adminId ?: null, 'admin', null, $res,
            'migration 089 (الدفعة 32): صفوف V-59 / V-33 = الـ registry — نص القاعدة بس، الفلوس 0');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 089 GATE FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(4);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 089 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$seconds = round(microtime(true) - $t0, 1);
$state = $changed === 0 ? 'already' : 'before';
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = ApplyGuard::migrationReportFile($reportDir, 'migration089', $dbName, $dryRun);
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 089 — الدفعة 32: صفوف V-59 / V-33 = الـ registry';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتقاس واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث — state={$state}";
    $L[] = '';
    $L[] = '| القاعدة | النسخة | الخانات |';
    $L[] = '|---|---|---|';
    foreach ($res['rules'] as $r) {
        $L[] = "| {$r['rule_id']} | {$r['version']} | {$r['fields']} |";
    }
    if ($res['rules'] === []) {
        $L[] = '| — | زي ما هي | |';
    }
    $L[] = '';
    $L[] = '- أوامر / سطور بيان / باقي القواعد: ما اتغيرتش (بصمة واحدة قبل وبعد). الفلوس 0.';
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}
echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 089 on DB={$dbName}: state={$state} changed={$changed} changed_orders=0 rules="
    . implode(',', array_column($res['rules'], 'rule_id')) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
