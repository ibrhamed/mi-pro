<?php
declare(strict_types=1);

/**
 * MI PRO Migration 055 — team «قواعد المحرك», task «−65%» (242139214: engine 4,798 vs the package's own table 13,863):
 * the registry part of «304 / 305 from the package material list» (ADR-154 / ADR-020 of the owner's reference engine).
 *
 *   1. rule V-48 (alias asbuilt_source — the as-built source of the 304* / 305* items is missing / not on the list) and
 *   2. rule V-49 (alias ADR-020 — an unplanned cable is not billed in 304*, its kits are)
 *      — rules + rule_versions v1 from RuleRegistry::canonicalDefinition (the same columns as migrations 016 / 039;
 *      RuleRegistry::ensureSeeded seeds an EMPTY table only, so an existing DB gets them here). INSERT IGNORE — an existing
 *      row is never changed.
 *
 * The engine change itself (SmartSuggestionEngine / RulesEngine / PackageMaterialList) needs no data: it reads the OCR
 * text MI PRO already stores. No order, no BOQ line, no money (one audit event data.migration_055). Once applied a
 * re-run changes nothing (state=already). --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration055_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/055_asbuilt_source_rules.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\RuleRegistry;

// config.php where it exists (the dev tree / live), else the example that reads MIPRO_DB_* (a worktree)
$config = require (is_file($rootDir . '/config/config.php') ? $rootDir . '/config/config.php' : $rootDir . '/config/config.example.php');
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M055_RULES = ['V-48', 'V-49'];

foreach (['rules', 'rule_versions', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

$t0 = microtime(true);
$registered = [];
$audit = new AuditLogger($pdo);
$pdo->beginTransaction();
try {
    $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
    $insR = $pdo->prepare("INSERT IGNORE INTO rules (rule_id, aliases, kind, title, inputs_json, formula, scope_json, severity, confidence_tier, tolerance, source_ref, current_version, effective_from, fix_actions_json, is_active)
        VALUES (:id, :al, :kind, :t, '[]', :f, :scope, :sev, :tier, NULL, :src, 1, CURDATE(), '[]', 1)");
    $insV = $pdo->prepare("INSERT IGNORE INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note) VALUES (:id, 1, :f, NULL, :sev, :src, :note)");
    foreach (M055_RULES as $ruleId) {
        $d = RuleRegistry::canonicalDefinition($ruleId);
        if ($d === null) {
            throw new RuntimeException("RuleRegistry has no {$ruleId} definition — wrong code version.");
        }
        $insR->execute([':id' => $ruleId, ':al' => $d['aliases'] ?? '', ':kind' => $d['kind'], ':t' => $d['title'], ':f' => $d['formula'],
            ':scope' => json_encode(['contracts' => ['2021', '2026'], 'wo_types' => ['*']], JSON_UNESCAPED_UNICODE), ':sev' => $d['severity'],
            ':tier' => $d['tier'], ':src' => $d['source_ref']]);
        if ($insR->rowCount() === 1) {
            $registered[] = $ruleId;
        }
        $insV->execute([':id' => $ruleId, ':f' => $d['formula'], ':sev' => $d['severity'], ':src' => $d['source_ref'],
            ':note' => 'migration 055: المنفذ من قائمة مواد الحزمة (ADR-154 / ADR-020)']);
    }
    if ($registered !== []) {
        $audit->log(null, 'data.migration_055', $ownerId > 0 ? $ownerId : null, 'system', null, ['rules_registered' => $registered],
            'migration 055: القاعدتين V-48 (مصدر المنفذ) و V-49 (كابل غير مخطط) — بنود 304 / 305 من قائمة مواد الحزمة');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 055 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);
$changed = count($registered);
$state = $changed > 0 ? 'before' : 'already';

$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration055', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 055 — القاعدتين V-48 (مصدر المنفذ) و V-49 (كابل غير مخطط)';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- المصدر: محرك المالك المرجعي ADR-154 / ADR-020 — `docs/knowledge_harvest_other_projects_2026-12-09.md` #1 و#12.';
    $L[] = '- اتكتب: `rules` و`rule_versions` بس (+ حدث تدقيق `data.migration_055`). ولا أمر، ولا بند مقايسة، ولا فلوس.';
    $L[] = '';
    $L[] = '| القاعدة | النتيجة |';
    $L[] = '|---|---|';
    foreach (M055_RULES as $ruleId) {
        $L[] = "| {$ruleId} | " . (in_array($ruleId, $registered, true) ? 'اتسجلت v1' : 'موجودة من قبل') . ' |';
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 055 on DB={$dbName}: changed={$changed} state={$state} rules_registered="
    . ($registered === [] ? '0' : implode(',', $registered)) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
