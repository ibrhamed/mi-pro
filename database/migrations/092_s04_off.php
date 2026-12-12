<?php
declare(strict_types=1);

/**
 * MI PRO Migration 092 — coordinator 2026-12-12: the S-04 suggestions («items by work type», historical work-order
 * statistics) are switched off. One switch: is_active of the rules row S-04, read by SmartSuggestionEngine
 * (historySuggestionsOn) — a new rule_versions row, as a publish from /admin/rules.
 * On again: /admin/rules → S-04 → tick «مفعّلة» → publish. A re-run of this migration never switches it off again (its own
 * version row is the mark).
 *
 * Nothing is deleted: type_stats (V-32 and the B→C downgrades read it) and storage/historical_wo_rules.json stay. No order,
 * no BOQ line, no money; one audit event data.migration_092.
 * Gates (else rolled back, exit 4): every order's totals unchanged; no BOQ line changes; no other rule changes; type_stats
 * unchanged.
 *
 * --dry-run (default; wins over --apply) applies, measures and rolls back; --apply commits. Idempotent.
 * Usage: php database/migrations/092_s04_off.php [--dry-run|--apply] [--confirm=APPLY-MI_PRO]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\ApplyGuard;
use MiPro\AuditLogger;
use MiPro\Database;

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
$pdo->exec('SET SESSION group_concat_max_len = 1073741824');

const M092_EVENT = 'data.migration_092';
const M092_TAG = '(migration 092)';
const M092_NOTE = 'المنسق 2026-12-12: إيقاف اقتراحات «البنود حسب نوع الأمر» (S-04) — للتشغيل تاني علّم «مفعّلة» من /admin/rules';

foreach (['rules', 'rule_versions', 'type_stats', 'work_orders', 'wo_boq_items', 'audit_events', 'users'] as $t) {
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
$rulesSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', rule_id, title, formula, severity, IFNULL(source_ref, ''), current_version, is_active) ORDER BY rule_id SEPARATOR '|')) FROM rules WHERE rule_id <> 'S-04'")->fetchColumn();
$statsSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, wo_type, item_code, occurrences, frequency_pct, avg_qty) ORDER BY id SEPARATOR '|')) FROM type_stats")->fetchColumn();
$changed = 0;
$version = '—';
$before = [$totalsSig(), $boqSig(), $rulesSig(), $statsSig()];
$pdo->beginTransaction();
try {
    $row = $pdo->query("SELECT * FROM rules WHERE rule_id = 'S-04' FOR UPDATE")->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        throw new RuntimeException('rule S-04 is not in the rules table — nothing written.');
    }
    $done = $pdo->prepare("SELECT COUNT(*) FROM rule_versions WHERE rule_id = 'S-04' AND change_note LIKE :tag");
    $done->execute([':tag' => '%' . M092_TAG]);
    if ((int)$done->fetchColumn() === 0 && (int)$row['is_active'] === 1) {
        $ver = (int)$row['current_version'] + 1;
        $pdo->prepare("UPDATE rules SET is_active = 0, current_version = :v, updated_by = :u WHERE rule_id = 'S-04'")
            ->execute([':v' => $ver, ':u' => $adminId ?: null]);
        $pdo->prepare("INSERT INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note, changed_by)
            VALUES ('S-04', :v, :f, :tol, :s, :sref, :note, :u)")
            ->execute([':v' => $ver, ':f' => $row['formula'], ':tol' => $row['tolerance'], ':s' => $row['severity'], ':sref' => $row['source_ref'],
                ':note' => M092_NOTE . ' ' . M092_TAG, ':u' => $adminId ?: null]);
        $version = $row['current_version'] . ' → ' . $ver;
        $changed = 1;
    }

    $after = [$totalsSig(), $boqSig(), $rulesSig(), $statsSig()];
    $gateFail = [];
    foreach (['order totals / status', 'BOQ lines', 'rules other than S-04', 'type_stats'] as $i => $what) {
        if ($after[$i] !== $before[$i]) {
            $gateFail[] = "{$what} changed";
        }
    }
    if ($gateFail !== []) {
        throw new DomainException(implode(' ; ', $gateFail));
    }
    if ($changed > 0) {
        $audit->log(null, M092_EVENT, $adminId ?: null, 'admin', ['rule_id' => 'S-04', 'is_active' => 1], ['rule_id' => 'S-04', 'is_active' => 0, 'version' => $version],
            'migration 092: إيقاف اقتراحات S-04 (البنود حسب نوع الأمر) — من غير حذف ومن غير فلوس');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 092 GATE FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(4);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 092 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$seconds = round(microtime(true) - $t0, 1);
$state = $changed === 0 ? 'already' : 'before';
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = ApplyGuard::migrationReportFile($reportDir, 'migration092', $dbName, $dryRun);
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 092 — إيقاف اقتراحات S-04 (البنود حسب نوع الأمر)';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتقاس واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث — state={$state}";
    $L[] = '- S-04: ' . ($changed > 0 ? "مفعّلة ← متوقفة (النسخة {$version})" : 'زي ما هي');
    $L[] = '- للتشغيل تاني: /admin/rules ← S-04 ← علّم «مفعّلة» ← نشر.';
    $L[] = '- أوامر / سطور بيان / باقي القواعد / type_stats: ما اتغيرتش (بصمة واحدة قبل وبعد). الفلوس 0.';
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}
echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 092 on DB={$dbName}: state={$state} changed={$changed} changed_orders=0 ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
