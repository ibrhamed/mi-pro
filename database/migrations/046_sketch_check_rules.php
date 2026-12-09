<?php
declare(strict_types=1);

/**
 * MI PRO Migration 046 — the five sketch-reading checks in the rule registry (team qty, 2026-12-09):
 * V-53 lost decimal point · V-54 SP cell vs joints (the legend SP is not a joint) · V-55 labels vs the drawing table
 * (0.5 m) · V-56 executed cable ÷ drawn length (0.9–1.15) · V-57 OCR label corrections — all tier B, severity warning
 * (src/SketchChecks.php, SketchChecks::ruleDefinitions — the one definition). rules + rule_versions v1, INSERT IGNORE
 * (the same columns as migrations 016 / 039).
 *
 * No order, no BOQ line, no money (one audit event data.migration_046). Refuses (exit 1, nothing written) when one of
 * the five ids is already taken by a DIFFERENT rule (another title) — never overwritten. Re-run: state=already.
 * --dry-run applies, measures and rolls back. Writes docs/reports/migration046_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/046_sketch_check_rules.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\SketchChecks;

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
$defs = SketchChecks::ruleDefinitions();
$added = [];
$present = [];
$pdo->beginTransaction();
try {
    $get = $pdo->prepare('SELECT title FROM rules WHERE rule_id = :id FOR UPDATE');
    foreach ($defs as $d) {
        $get->execute([':id' => $d['rule_id']]);
        $title = $get->fetchColumn();
        if ($title !== false && (string)$title !== $d['title']) {
            throw new RuntimeException("rule {$d['rule_id']} is already a different rule («{$title}») — not overwritten; pick other ids in SketchChecks.");
        }
        if ($title !== false) {
            $present[] = $d['rule_id'];
        }
    }
    $insR = $pdo->prepare("INSERT IGNORE INTO rules (rule_id, aliases, kind, title, inputs_json, formula, scope_json, severity, confidence_tier, tolerance, source_ref, current_version, effective_from, fix_actions_json, is_active)
        VALUES (:id, :al, :kind, :t, '[]', :f, :scope, :sev, :tier, :tol, :src, 1, CURDATE(), '[]', 1)");
    $insV = $pdo->prepare("INSERT IGNORE INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note) VALUES (:id, 1, :f, :tol, :sev, :src, :note)");
    foreach ($defs as $d) {
        $insR->execute([':id' => $d['rule_id'], ':al' => $d['aliases'], ':kind' => $d['kind'], ':t' => $d['title'], ':f' => $d['formula'],
            ':scope' => json_encode(['contracts' => ['2021', '2026'], 'wo_types' => ['*']], JSON_UNESCAPED_UNICODE), ':sev' => $d['severity'],
            ':tier' => $d['tier'], ':tol' => $d['tolerance'], ':src' => mb_substr($d['source_ref'], 0, 255, 'UTF-8')]);
        if ($insR->rowCount() === 1) {
            $added[] = $d['rule_id'];
        }
        $insV->execute([':id' => $d['rule_id'], ':f' => $d['formula'], ':tol' => $d['tolerance'], ':sev' => $d['severity'],
            ':src' => mb_substr($d['source_ref'], 0, 255, 'UTF-8'), ':note' => 'migration 046: فحوص قراءة الكروكي من مشاريع المالك (تحذير، المستوى B)']);
    }
    if ($added !== []) {
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        (new AuditLogger($pdo))->log(null, 'data.migration_046', $ownerId > 0 ? $ownerId : null, 'system', null, ['rules_added' => $added],
            'migration 046: فحوص قراءة الكروكي V-53..V-57 (تحذير B، ما بتغيّرش كمية) — src/SketchChecks.php');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 046 FAILED, nothing written: ' . $e->getMessage() . "\n");
    exit(1);
}

$seconds = round(microtime(true) - $t0, 1);
$state = $added !== [] ? 'before' : 'already';
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration046', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($added !== [] || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 046 — فحوص قراءة الكروكي V-53..V-57';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- اتكتب: `rules` و`rule_versions` بس (+ حدث تدقيق `data.migration_046`). ولا أمر، ولا بند مقايسة، ولا فلوس.';
    $L[] = '';
    $L[] = '| القاعدة | العنوان | النتيجة |';
    $L[] = '|---|---|---|';
    foreach ($defs as $d) {
        $L[] = "| {$d['rule_id']} | {$d['title']} | " . (in_array($d['rule_id'], $added, true) ? 'اتسجلت v1 (B، تحذير)' : 'موجودة من قبل') . ' |';
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 046 on DB={$dbName}: state={$state} added=" . ($added === [] ? 'none' : implode(',', $added))
    . ' present=' . ($present === [] ? 'none' : implode(',', $present)) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
