<?php
declare(strict_types=1);

/**
 * MI PRO Migration 062 — registers the team-prices engine rules in an existing DB (rules + rule_versions v1, the same columns
 * as migrations 016 / 039 / 046):
 *   V-58 (warning, tier B) — a 2021 item cancelled from the 2026 contract on a 2026 order (migration 061);
 *   V-59 (warning, tier A) — a «do not use with» pair of the official 2021 annex (CatalogRepository::ANNEX_EXCLUSION_PAIRS).
 * Renumbered from the team branch (041 registered V-48 / V-49; on live V-48 / V-49 are the as-built rules of 055 and
 * V-53..V-57 the sketch checks of 046 — decision file docs/team_prices_2021_decision_2026-12-09.md §3.1-§3.2).
 * The definitions come from RuleRegistry::canonicalDefinition (missing = refused, nothing written). Runs after 061
 * (refused without data.migration_061).
 *
 * A rule ID that already exists in `rules` with ANOTHER title is a collision: the whole run is REFUSED (nothing written) —
 * never skipped silently. The same ID with the same title = already registered (a re-run changes nothing: state=already).
 * No catalog cell, no order, no BOQ line, no money (one audit event data.migration_062). --dry-run applies, measures and
 * rolls back. Writes docs/reports/migration062_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/062_register_price_rules.php [--dry-run]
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

$notes = [
    'V-58' => 'أسعار 1 (061): بند 2021 ملغي من عقد 2026 على أمر 2026',
    'V-59' => 'أسعار 2: أزواج الملحق التفصيلي 2021 حسب سنة العقد',
];
$registered = [];
$present = [];
$defs = [];
$pdo->beginTransaction();
try {
    if ((int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_061'")->fetchColumn() === 0) {
        throw new RuntimeException('migration 061 is not applied — run 061 first. Nothing written.');
    }
    foreach (array_keys($notes) as $id) {
        $d = RuleRegistry::canonicalDefinition($id);
        if ($d === null) {
            throw new RuntimeException("RuleRegistry has no {$id} — the engine code of this branch is not deployed. Nothing written.");
        }
        $defs[$id] = $d;
    }
    // collision guard: an existing ID must carry this rule's title, else refuse (never INSERT IGNORE over another rule)
    $cur = $pdo->prepare('SELECT title FROM rules WHERE rule_id = :id FOR UPDATE');
    $clash = [];
    foreach ($defs as $id => $d) {
        $cur->execute([':id' => $id]);
        $title = $cur->fetchColumn();
        if ($title === false) {
            continue;
        }
        if (trim((string)$title) !== trim((string)$d['title'])) {
            $clash[] = "{$id} موجودة بعنوان تاني: «{$title}» (المتوقع «{$d['title']}»)";
        } else {
            $present[] = $id;
        }
    }
    if ($clash !== []) {
        throw new RuntimeException('rule ID collision — refused, nothing written: ' . implode(' | ', $clash));
    }
    $insR = $pdo->prepare("INSERT INTO rules (rule_id, aliases, kind, title, inputs_json, formula, scope_json, severity, confidence_tier, tolerance, source_ref, current_version, effective_from, fix_actions_json, is_active)
        VALUES (:id, :al, :kind, :t, '[]', :f, :scope, :sev, :tier, NULL, :src, 1, CURDATE(), '[]', 1)");
    $insV = $pdo->prepare('INSERT IGNORE INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note) VALUES (:id, 1, :f, NULL, :sev, :src, :note)');
    foreach ($defs as $id => $d) {
        if (in_array($id, $present, true)) {
            continue;
        }
        $insR->execute([':id' => $id, ':al' => $d['aliases'], ':kind' => $d['kind'], ':t' => $d['title'], ':f' => $d['formula'],
            ':scope' => json_encode(['contracts' => $id === 'V-58' ? ['2026'] : ['2021', '2026'], 'wo_types' => ['*']], JSON_UNESCAPED_UNICODE),
            ':sev' => $d['severity'], ':tier' => $d['tier'], ':src' => mb_substr((string)$d['source_ref'], 0, 255, 'UTF-8')]);
        $registered[] = $id;
        $insV->execute([':id' => $id, ':f' => $d['formula'], ':sev' => $d['severity'], ':src' => mb_substr((string)$d['source_ref'], 0, 255, 'UTF-8'), ':note' => $notes[$id]]);
    }
    if ($registered !== []) {
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        (new AuditLogger($pdo))->log(null, 'data.migration_062', $ownerId > 0 ? $ownerId : null, 'system', null, ['rules_registered' => $registered],
            'migration 062: تسجيل القاعدتين V-58 (بنود 2021 الملغية من 2026) وV-59 (أزواج الملحق التفصيلي)');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 062 FAILED, nothing written: ' . $e->getMessage() . "\n");
    exit(1);
}

$state = $registered !== [] ? 'before' : 'already';
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration062', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($registered !== [] || !is_file($reportFile)) {
    $L = ['# Migration 062 — تسجيل قاعدتي الأسعار V-58 / V-59', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- اتكتب: `rules` و`rule_versions` بس (+ حدث تدقيق `data.migration_062`). ولا أمر، ولا بند مقايسة، ولا فلوس.',
        '- حارس التصادم: رقم موجود بعنوان تاني = رفض كامل (ولا حاجة اتكتبت)، مش تعدية.', '',
        '| القاعدة | العنوان | النتيجة |', '|---|---|---|'];
    foreach ($defs as $id => $d) {
        $L[] = "| {$id} | {$d['title']} | " . (in_array($id, $registered, true) ? 'اتسجلت v1' : 'موجودة من قبل بنفس العنوان') . ' |';
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back) ' : 'APPLIED ') . "MIGRATION 062 on DB={$dbName}: changed=" . count($registered) . ' registered=' . count($registered)
    . ' (' . implode(', ', $registered) . ') present=' . ($present === [] ? 'none' : implode(',', $present)) . " state={$state}\n";
echo 'report: ' . $reportFile . "\n";
