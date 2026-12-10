<?php
declare(strict_types=1);

/**
 * MI PRO Migration 086 — batch 29 b-5: four rule decisions of the coordinator on the owner's delegation (2026-12-10,
 * docs/foundation_closeout_2026-12-10.md §3 b-5; docs/CONFLICTS_LEDGER.md). A new rule_versions row for each, the rule kept
 * and active. No order data, no money (the engine reads its severities from the code; scripts/recalc_all.php re-evaluates).
 *
 *  - K-06 (cable vs drawing table 3%): decided_by official, citing «docs/drawing_symbols_guide_v2_2026-12-10.md p.3
 *    control 1» (:55 «الكابل: لحد 3% الجدول يتعتمد، وفوقها الاعتماد يتمنع»). Severity unchanged (block_approve).
 *  - G-03 (approved-version lock + soft delete): decided_by «engineering» (MI PRO engineering — a system protection); it
 *    stays a block. rules.decided_by gets the ENUM value 'engineering' (--apply only, before the transaction; a dry-run
 *    never ALTERs and reports G-03's decided_by as planned).
 *  - V-22 (SP vs SAP kits): no official source for a block ⇒ severity block_approve → warning
 *    (RuleRegistry::canonicalDefinition), with «يرجع منع لو ظهر مصدر أو طلب المالك». decided_by stays 'ai'.
 *  - V-42 (an issued material with no execution item): the owner's B-007 approval (2026-12-08) wins (coordinator
 *    2026-12-10) — NOT downgraded: severity stays block_approve; decided_by ai → owner «B-007 2026-12-08» (L-37).
 *  - V-23 is NOT touched here (migration 084 on wip-b27 makes V-23 v2 official with the same citation).
 * Gates (else rolled back, exit 4): every order's totals unchanged; no BOQ line changes; only the four rules rows change.
 *
 * --dry-run (default; wins over --apply) applies, measures and rolls back; --apply commits. Idempotent: a rule whose
 * version note «(migration 086)» exists is skipped; a re-run changes nothing (changed=0, no event).
 * Usage: php database/migrations/086_batch29_rule_decisions.php [--dry-run|--apply] [--confirm=APPLY-MI_PRO]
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

const M086_EVENT = 'data.migration_086';
const M086_TAG = '(migration 086)';
/** rule => change note of its new version. */
const M086_RULES = [
    'K-06' => 'الدفعة 29 b-5: decided_by = official — docs/drawing_symbols_guide_v2_2026-12-10.md ص3 ضابط 1 (:55 «الكابل: لحد 3% الجدول يتعتمد، وفوقها الاعتماد يتمنع»)؛ الشدة زي ما هي',
    'G-03' => 'الدفعة 29 b-5: decided_by = engineering (MI PRO engineering — حماية النظام: قفل الإصدار المعتمد والحذف الناعم)؛ بيفضل مانع',
    'V-22' => 'الدفعة 29 b-5: مفيش مصدر رسمي للمنع ← block_approve → warning برسالة للموظف بيراجع إيه؛ يرجع منع لو ظهر مصدر أو طلب المالك',
    'V-42' => 'الدفعة 29 (المنسق 2026-12-10): موافقة المالك على B-007 (2026-12-08) هي اللي بتحكم ← decided_by = owner «B-007 2026-12-08» (docs/conversation_log_addendum_2026-12-08.md:9 + rule_versions v1)؛ الشدة زي ما وافق عليها المالك (block_approve)، والرسالة للموظف بالعربي البسيط بس',
];

foreach (['rules', 'rule_versions', 'work_orders', 'wo_boq_items', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the earlier migrations first.\n");
        exit(1);
    }
}
$decCol = $pdo->query("SHOW COLUMNS FROM rules LIKE 'decided_by'")->fetch(PDO::FETCH_ASSOC);
if (!is_array($decCol)) {
    fwrite(STDERR, "REFUSED MIGRATION 086: rules.decided_by missing — apply migration 075 (batch 20) first. Nothing written.\n");
    exit(1);
}
$hasEngineering = str_contains((string)$decCol['Type'], "'engineering'");
$schemaAdded = false;
if (!$dryRun && !$hasEngineering) {
    // DDL commits on its own: before the data transaction (the same as migration 075's columns)
    $pdo->exec("ALTER TABLE rules MODIFY COLUMN decided_by ENUM('owner','official','ai','engineering') NULL DEFAULT NULL COMMENT 'batch 20: who decided the rule; batch 29: engineering'");
    $hasEngineering = true;
    $schemaAdded = true;
}

$t0 = microtime(true);
$audit = new AuditLogger($pdo);
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
$totalsSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, contractor_total, consultant_total, status) ORDER BY id SEPARATOR '|')) FROM work_orders")->fetchColumn();
$boqSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, quantity, contractor_line_total, verification_state) ORDER BY id SEPARATOR '|')) FROM wo_boq_items")->fetchColumn();
$otherRulesSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', rule_id, severity, current_version, IFNULL(decided_by, ''), IFNULL(decided_ref, '')) ORDER BY rule_id SEPARATOR '|')) FROM rules WHERE rule_id NOT IN ('"
    . implode("','", array_keys(M086_RULES)) . "')")->fetchColumn();
$res = ['rules' => [], 'planned' => []];
$changed = 0;
$before = [$totalsSig(), $boqSig(), $otherRulesSig()];
$pdo->beginTransaction();
try {
    $hasNote = $pdo->prepare('SELECT COUNT(*) FROM rule_versions WHERE rule_id = :rid AND change_note LIKE :tag');
    foreach (M086_RULES as $rid => $note) {
        $row = $pdo->query('SELECT * FROM rules WHERE rule_id = ' . $pdo->quote($rid))->fetch(PDO::FETCH_ASSOC);
        $def = RuleRegistry::canonicalDefinition($rid);
        if ($row === false || $def === null) {
            throw new DomainException("rule {$rid} missing (registry or rules table)");
        }
        $hasNote->execute([':rid' => $rid, ':tag' => '%' . M086_TAG . '%']);
        $versioned = (int)$hasNote->fetchColumn() > 0;
        $dec = RuleRegistry::decidedBy($rid);
        $ref = trim(($dec['date'] !== '' ? $dec['date'] . ' — ' : '') . $dec['citation']);
        $ref = $ref === '' ? null : mb_substr($ref, 0, 255);
        $want = ['formula' => (string)$def['formula'], 'severity' => (string)$def['severity'], 'decided_by' => $dec['decided_by'], 'decided_ref' => $ref];
        $canDecide = $want['decided_by'] !== 'engineering' || $hasEngineering;
        if (!$canDecide) {
            $res['planned'][] = "{$rid}: decided_by → engineering (dry-run: the ENUM is widened by --apply only)";
        }
        $diff = [];
        foreach (['formula', 'severity'] as $k) {
            if ((string)$row[$k] !== $want[$k]) {
                $diff[] = $k;
            }
        }
        if ($canDecide && (($row['decided_by'] ?? null) !== $want['decided_by'] || ($row['decided_ref'] ?? null) !== $want['decided_ref'])) {
            $diff[] = 'decided_by';
        }
        if ($diff === [] && $versioned) {
            continue;
        }
        $ver = $versioned ? (int)$row['current_version'] : (int)$row['current_version'] + 1;
        $sql = 'UPDATE rules SET formula = :f, severity = :s, current_version = :v, updated_by = :u' . ($canDecide ? ', decided_by = :by, decided_ref = :ref' : '') . ' WHERE rule_id = :rid';
        $p = [':f' => $want['formula'], ':s' => $want['severity'], ':v' => $ver, ':u' => $adminId ?: null, ':rid' => $rid];
        if ($canDecide) {
            $p[':by'] = $want['decided_by'];
            $p[':ref'] = $want['decided_ref'];
        }
        $pdo->prepare($sql)->execute($p);
        if (!$versioned) {
            $pdo->prepare('INSERT INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note, changed_by)
                VALUES (:rid, :v, :f, :tol, :s, :sref, :note, :u)')
                ->execute([':rid' => $rid, ':v' => $ver, ':f' => $want['formula'], ':tol' => $row['tolerance'], ':s' => $want['severity'],
                    ':sref' => (string)$row['source_ref'], ':note' => mb_substr($note . ' ' . M086_TAG, 0, 500), ':u' => $adminId ?: null]);
        }
        $res['rules'][] = ['rule_id' => $rid, 'version' => $row['current_version'] . ' → ' . $ver, 'severity' => $row['severity'] . ' → ' . $want['severity'],
            'decided_by' => ($row['decided_by'] ?? '—') . ' → ' . ($canDecide ? $want['decided_by'] : $want['decided_by'] . ' (planned)'), 'fields' => $diff];
        $changed++;
    }

    $after = [$totalsSig(), $boqSig(), $otherRulesSig()];
    $gateFail = [];
    foreach (['order totals / status', 'BOQ lines', 'other rules'] as $i => $what) {
        if ($after[$i] !== $before[$i]) {
            $gateFail[] = "{$what} changed";
        }
    }
    if ($gateFail !== []) {
        throw new DomainException(implode(' ; ', $gateFail));
    }
    if ($changed > 0) {
        $audit->log(null, M086_EVENT, $adminId ?: null, 'admin', null, $res + ['schema_engineering_added' => $schemaAdded],
            'migration 086 (الدفعة 29 b-5): K-06 official (دليل v2 ص3 ضابط 1)، G-03 engineering (مانع)، V-22 تنبيه (مفيش مصدر رسمي للمنع — يرجع منع لو ظهر مصدر أو طلب المالك)، V-42 owner B-007 2026-12-08 (مانع زي ما هو)؛ مفيش فلوس');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 086 GATE FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(4);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 086 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$seconds = round(microtime(true) - $t0, 1);
$state = $changed === 0 ? 'already' : 'before';
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = ApplyGuard::migrationReportFile($reportDir, 'migration086', $dbName, $dryRun);
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 086 — الدفعة 29 b-5: قرارات 4 قواعد (K-06، G-03، V-22، V-42)';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتقاس واترجع، من غير ALTER)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث — state={$state} changed={$changed}.";
    $L[] = '- عمود decided_by: ' . ($schemaAdded ? "اتضافت القيمة 'engineering'" : ($hasEngineering ? "فيه 'engineering'" : "ناقص 'engineering' (بيتضاف بـ --apply بس)")) . '.';
    $L[] = '';
    $L[] = '| القاعدة | النسخة | الشدة | decided_by | الحقول |';
    $L[] = '|---|---|---|---|---|';
    foreach ($res['rules'] as $r) {
        $L[] = "| {$r['rule_id']} | {$r['version']} | {$r['severity']} | {$r['decided_by']} | " . implode('، ', $r['fields']) . ' |';
    }
    if ($res['rules'] === []) {
        $L[] = '| — | زي ما هي | | | |';
    }
    $L[] = '';
    $L[] = '- أوامر / سطور بيان / قواعد تانية: ما اتغيرتش (بصمة واحدة قبل وبعد). V-23 ما اتلمستش (migration 084 على wip-b27).';
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}
echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 086 on DB={$dbName}: state={$state} changed={$changed} changed_orders=0 rules="
    . implode(',', array_column($res['rules'], 'rule_id')) . ($res['planned'] !== [] ? ' planned=' . count($res['planned']) : '') . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
