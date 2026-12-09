<?php
declare(strict_types=1);

/**
 * MI PRO Migration 042 — rule V-43 in the rule registry (RN-038 §التطبيق 2; ROADMAP «RN-038 … + V-43»): the LV
 * terminations on the drawing's network of ends, the connected ends only, with the owner's note «نهاية طرف المشترك
 * مستبعدة — تُصرف على أمر تركيب العدادات». Info, tier B — shown beside the drawing comparison (DrawingCompare::networkEnds);
 * it never blocks and never changes a quantity. The definition is RuleRegistry::canonicalDefinition('V-43') (the one
 * definition). rules + rule_versions v1, the same columns as migrations 027 / 046.
 *
 * No order, no BOQ line, no money (one audit event data.migration_042). Refuses (exit 1, nothing written) when V-43 is
 * already a DIFFERENT rule (another title) — never overwritten. Re-run: state=already. --dry-run applies, measures and
 * rolls back. Writes docs/reports/migration042_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/042_v43_network_ends_rule.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\RuleRegistry;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

foreach (['rules', 'rule_versions', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

$t0 = microtime(true);
$def = RuleRegistry::canonicalDefinition('V-43');
if ($def === null) {
    fwrite(STDERR, "V-43 is not in RuleRegistry::canonicalDefinitions — nothing written.\n");
    exit(1);
}
$added = false;
$pdo->beginTransaction();
try {
    $get = $pdo->prepare('SELECT title FROM rules WHERE rule_id = :id FOR UPDATE');
    $get->execute([':id' => 'V-43']);
    $title = $get->fetchColumn();
    if ($title !== false && (string)$title !== $def['title']) {
        throw new RuntimeException("rule V-43 is already a different rule («{$title}») — not overwritten.");
    }
    if ($title === false) {
        $src = mb_substr(trim((string)$def['source_ref']), 0, 255, 'UTF-8');
        $pdo->prepare("INSERT INTO rules (rule_id, aliases, kind, title, inputs_json, formula, scope_json, severity, confidence_tier, tolerance, source_ref, current_version, effective_from, fix_actions_json, is_active)
            VALUES (:id, :al, :kind, :t, '[]', :f, :scope, :sev, :tier, NULL, :src, 1, CURDATE(), '[]', 1)")
            ->execute([':id' => 'V-43', ':al' => (string)$def['aliases'], ':kind' => $def['kind'], ':t' => $def['title'], ':f' => $def['formula'],
                ':scope' => json_encode(['contracts' => ['2021', '2026'], 'wo_types' => ['*']], JSON_UNESCAPED_UNICODE),
                ':sev' => $def['severity'], ':tier' => $def['tier'], ':src' => $src]);
        $pdo->prepare('INSERT INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note) VALUES (:id, 1, :f, NULL, :sev, :src, :note)')
            ->execute([':id' => 'V-43', ':f' => $def['formula'], ':sev' => $def['severity'], ':src' => $src,
                ':note' => 'migration 042: نهايات الجهد المنخفض من شبكة المخطط (RN-038، معلومة B، ما بتغيّرش كمية)']);
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        (new AuditLogger($pdo))->log(null, 'data.migration_042', $ownerId > 0 ? $ownerId : null, 'system', null, ['rules_added' => ['V-43']],
            'migration 042: V-43 نهايات الجهد المنخفض من شبكة المخطط (معلومة B، ما بتغيّرش كمية) — DrawingCompare::networkEnds');
        $added = true;
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 042 FAILED, nothing written: ' . $e->getMessage() . "\n");
    exit(1);
}

$seconds = round(microtime(true) - $t0, 1);
$state = $added ? 'before' : 'already';
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration042', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($added || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 042 — V-43 نهايات الجهد المنخفض من شبكة المخطط';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- اتكتب: `rules` و`rule_versions` بس (+ حدث تدقيق `data.migration_042`). ولا أمر، ولا بند مقايسة، ولا فلوس.';
    $L[] = '';
    $L[] = '| القاعدة | العنوان | النتيجة |';
    $L[] = '|---|---|---|';
    $L[] = '| V-43 | ' . $def['title'] . ' | ' . ($added ? 'اتسجلت v1 (B، معلومة)' : 'موجودة من قبل') . ' |';
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 042 on DB={$dbName}: state={$state} added=" . ($added ? 'V-43' : 'none') . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
