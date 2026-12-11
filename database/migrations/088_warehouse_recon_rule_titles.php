<?php
declare(strict_types=1);

/**
 * MI PRO Migration 088 — board item 5 (coordinator 2026-12-11, owner 2026-12-11 «ملف الساب مش بيجي باستمرار… الاعتماد
 * الأساسي على موازنة مواد UDS وبيان المستودع وكميات الحصر»): the titles of V-21 / V-22 / S-01 say «مواد الأمر» instead of
 * «SAP» — they read the order's materials (UDS + the warehouse statement), never a SAP file. Title only: formula, severity,
 * source_ref, decided_by and the logic unchanged (RuleRegistry::canonicalDefinition is the text). A new rule_versions row
 * for each, the rule kept and active. D-02B (SAP not attached → information, no readiness point) is code only (RulesEngine),
 * nothing here. No order data, no money.
 * Gates (else rolled back, exit 4): every order's totals unchanged; no BOQ line changes; only the three rules' titles change.
 *
 * --dry-run (default; wins over --apply) applies, measures and rolls back; --apply commits. Idempotent: a rule whose title
 * already equals the registry is skipped; a re-run changes nothing (changed=0, no event).
 * Usage: php database/migrations/088_warehouse_recon_rule_titles.php [--dry-run|--apply] [--confirm=APPLY-MI_PRO]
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

const M088_EVENT = 'data.migration_088';
const M088_TAG = '(migration 088)';
const M088_NOTE = 'البند 5 (المنسّق 2026-12-11): العنوان «مواد الأمر (UDS + بيان المستودع)» بدل «SAP» — القاعدة بتقرا مواد الأمر مش ملف SAP؛ المنطق والشدة زي ما هم';
const M088_RULES = ['V-21', 'V-22', 'S-01'];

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
$rulesSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', rule_id, IF(rule_id IN ('" . implode("','", M088_RULES) . "'), '', title), formula, severity, IFNULL(source_ref, '')) ORDER BY rule_id SEPARATOR '|')) FROM rules")->fetchColumn();
$res = ['rules' => []];
$changed = 0;
$before = [$totalsSig(), $boqSig(), $rulesSig()];
$pdo->beginTransaction();
try {
    foreach (M088_RULES as $rid) {
        $row = $pdo->query('SELECT * FROM rules WHERE rule_id = ' . $pdo->quote($rid))->fetch(PDO::FETCH_ASSOC);
        $def = RuleRegistry::canonicalDefinition($rid);
        if ($row === false || $def === null) {
            throw new DomainException("rule {$rid} missing (registry or rules table)");
        }
        $want = (string)$def['title'];
        if ((string)$row['title'] === $want) {
            continue;
        }
        $ver = (int)$row['current_version'] + 1;
        $pdo->prepare('UPDATE rules SET title = :t, current_version = :v, updated_by = :u WHERE rule_id = :rid')
            ->execute([':t' => $want, ':v' => $ver, ':u' => $adminId ?: null, ':rid' => $rid]);
        $pdo->prepare('INSERT INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note, changed_by)
            VALUES (:rid, :v, :f, :tol, :s, :sref, :note, :u)')
            ->execute([':rid' => $rid, ':v' => $ver, ':f' => (string)$row['formula'], ':tol' => $row['tolerance'], ':s' => (string)$row['severity'],
                ':sref' => (string)$row['source_ref'], ':note' => mb_substr(M088_NOTE . ' ' . M088_TAG, 0, 500), ':u' => $adminId ?: null]);
        $res['rules'][] = ['rule_id' => $rid, 'version' => $row['current_version'] . ' → ' . $ver, 'title' => (string)$row['title'] . ' ← ' . $want];
        $changed++;
    }

    $after = [$totalsSig(), $boqSig(), $rulesSig()];
    $gateFail = [];
    foreach (['order totals / status', 'BOQ lines', 'rules other than the three titles'] as $i => $what) {
        if ($after[$i] !== $before[$i]) {
            $gateFail[] = "{$what} changed";
        }
    }
    if ($gateFail !== []) {
        throw new DomainException(implode(' ; ', $gateFail));
    }
    if ($changed > 0) {
        $audit->log(null, M088_EVENT, $adminId ?: null, 'admin', null, $res,
            'migration 088 (البند 5): عناوين V-21 / V-22 / S-01 = «مواد الأمر» بدل «SAP» — العنوان بس، الفلوس 0');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 088 GATE FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(4);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 088 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$seconds = round(microtime(true) - $t0, 1);
$state = $changed === 0 ? 'already' : 'before';
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = ApplyGuard::migrationReportFile($reportDir, 'migration088', $dbName, $dryRun);
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 088 — البند 5: عناوين V-21 / V-22 / S-01 «مواد الأمر» بدل «SAP»';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتقاس واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث — state={$state}";
    $L[] = '';
    $L[] = '| القاعدة | النسخة | العنوان |';
    $L[] = '|---|---|---|';
    foreach ($res['rules'] as $r) {
        $L[] = "| {$r['rule_id']} | {$r['version']} | {$r['title']} |";
    }
    if ($res['rules'] === []) {
        $L[] = '| — | زي ما هي | |';
    }
    $L[] = '';
    $L[] = '- أوامر / سطور بيان / باقي القواعد: ما اتغيرتش (بصمة واحدة قبل وبعد). الفلوس 0.';
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}
echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 088 on DB={$dbName}: state={$state} changed={$changed} changed_orders=0 rules="
    . implode(',', array_column($res['rules'], 'rule_id')) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
