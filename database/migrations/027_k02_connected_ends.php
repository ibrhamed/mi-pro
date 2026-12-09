<?php
declare(strict_types=1);

/**
 * MI PRO Migration 027 — owner decision 2026-12-08 «النهاية للطرف الموصّل بس» (rule R2,
 * docs/reviewer/team/task_reader_compare_mode.md step 4): the rules registry text of K-02 and K-08 follows the code.
 *
 *   - K-02 (alias D-02): «نهايات الجهد المنخفض = 2 × عدد المغذيات» → «نهايات الجهد المنخفض = الأطراف الموصّلة بس»
 *     (305010302 = 300 feeders (or the new cabinets when no feeder count was entered) × 2 ends; 305010301 = 70 / 185
 *     cables × 1 end, the subscriber end belongs to the meters order, RN-038) — a new version (current_version + 1, one
 *     rule_versions row), never an overwrite of the history;
 *   - K-08: «نهايات LV = وصلات×2» → «نهايات LV = الأطراف الموصّلة (K-02)» — the same way when the row holds the old text;
 *     registered (v1, like migrations 014 / 016) when the DB never had the row.
 *
 *   - V-24: «نهايات LV = 2 × المغذيات» → «الأطراف الموصّلة بس (K-02)».
 *
 * The new text is RuleRegistry::canonicalDefinition (one source). Only the rules / rule_versions rows of K-02, K-08, V-24
 * (+ one audit event data.migration_027) are written: no order, no BOQ line, no money. A row that holds neither the old
 * nor the new text (edited from the registry panel) stops the run (exit 1) and NOTHING is written. Once applied, a
 * re-run changes nothing. --dry-run applies, measures and rolls back. Writes docs/reports/migration027_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/027_k02_connected_ends.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\Helpers;
use MiPro\RuleRegistry;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M027_SPEC = 'docs/reviewer/team/task_reader_compare_mode.md';
/** The registry text before the decision (seeded v1 of K-02; K-08 as written in RuleRegistry before 027). */
const M027_OLD = [
    'K-02' => [
        'title'      => 'نهايات الجهد المنخفض = 2 × عدد المغذيات',
        'formula'    => 'نهايات LV (305010301/305010302) = (عدد مغذيات المقاس) × 2 نهاية',
        'source_ref' => 'الدليل الإرشادي — جدول النهايات والوصلات §5-2',
    ],
    'K-08' => [
        'title'      => 'كشف النهايات والسماحات (حسب تعليمات المهندس — بلا رقم بند)',
        'formula'    => 'نهايات LV = وصلات×2 · سماح مغذي LV = 5م ثابت (2.5م لكل طرف) · لحام SP = 2م · لحام MV = 3م · نهاية 500 = 3م — خارج البنود المفوترة',
        'source_ref' => 'القواعد العامة للنهايات والسماحات (4–5 ديسمبر 2026) + MASTER_PROMPT 4A.5 (2.5م لكل طرف = 5م للوصلة، ثابت بقرار المالك 2026-12-07)',
    ],
    'V-24' => [
        'title'      => 'تكافؤ نهايات الجهد المنخفض والمتوسط مع المغذيات والمسارات',
        'formula'    => 'نهايات LV = 2 × المغذيات · نهايات MV متسقة مع المسارات والاختبارات (قرار المرحلة 0 رقم 1)',
        'source_ref' => 'الدليل الإرشادي — §5-2 و§5-4 (V-24)',
    ],
];
const M027_NOTE = 'قرار المالك 2026-12-08: النهاية للطرف الموصّل بس (قاعدة R2) — ' . M027_SPEC;

foreach (['rules', 'rule_versions', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

$t0 = microtime(true);
$r = ['rules' => [], 'rules_updated' => 0, 'rule_registered' => 0];
$audit = new AuditLogger($pdo);

$pdo->beginTransaction();
try {
    $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
    if ($ownerId <= 0) {
        throw new RuntimeException('no admin (owner) account.');
    }
    $rowStmt = $pdo->prepare('SELECT * FROM rules WHERE rule_id = :id FOR UPDATE');
    $plan = [];
    $why = [];
    // every row is checked before the first write
    foreach (M027_OLD as $rid => $old) {
        $def = RuleRegistry::canonicalDefinition($rid);
        if ($def === null) {
            throw new RuntimeException("{$rid} is not in RuleRegistry::canonicalDefinitions.");
        }
        $rowStmt->execute([':id' => $rid]);
        $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
        $now = is_array($row) ? ['title' => (string)$row['title'], 'formula' => (string)$row['formula'], 'source_ref' => (string)$row['source_ref']] : null;
        $new = ['title' => (string)$def['title'], 'formula' => (string)$def['formula'], 'source_ref' => trim((string)$def['source_ref'])];
        if ($now === null) {
            $plan[$rid] = ['action' => 'register', 'def' => $def, 'row' => null, 'before' => null, 'after' => $new];
        } elseif ($now === $new) {
            $plan[$rid] = ['action' => 'already', 'def' => $def, 'row' => $row, 'before' => $now, 'after' => $new];
        } elseif ($now === $old) {
            $plan[$rid] = ['action' => 'update', 'def' => $def, 'row' => $row, 'before' => $now, 'after' => $new];
        } else {
            $why[] = $rid . ' (v' . $row['current_version'] . '): «' . $now['title'] . '» / «' . $now['formula'] . '» مش النص القديم ولا الجديد';
        }
    }
    if ($why !== []) {
        throw new RuntimeException('the registry is not in the expected state — nothing written: ' . implode(' | ', $why));
    }

    $insR = $pdo->prepare("INSERT INTO rules (rule_id, aliases, kind, title, inputs_json, formula, scope_json, severity, confidence_tier, tolerance, source_ref, current_version, effective_from, fix_actions_json, is_active, updated_by)
        VALUES (:id, :al, :kind, :t, '[]', :f, :scope, :sev, :tier, NULL, :src, 1, CURDATE(), '[]', 1, :uid)");
    $updR = $pdo->prepare('UPDATE rules SET title = :t, formula = :f, source_ref = :src, current_version = :ver, updated_by = :uid
        WHERE rule_id = :id AND current_version = :was');
    $insV = $pdo->prepare('INSERT INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note, changed_by)
        VALUES (:id, :ver, :f, :tol, :sev, :src, :note, :uid)');
    foreach ($plan as $rid => $p) {
        $def = $p['def'];
        if ($p['action'] === 'register') {
            $insR->execute([':id' => $rid, ':al' => (string)($def['aliases'] ?? ''), ':kind' => $def['kind'], ':t' => $p['after']['title'],
                ':f' => $p['after']['formula'], ':scope' => json_encode(['contracts' => ['2021', '2026'], 'wo_types' => ['*']], JSON_UNESCAPED_UNICODE),
                ':sev' => $def['severity'], ':tier' => $def['tier'], ':src' => $p['after']['source_ref'], ':uid' => $ownerId]);
            $insV->execute([':id' => $rid, ':ver' => 1, ':f' => $p['after']['formula'], ':tol' => null, ':sev' => $def['severity'],
                ':src' => $p['after']['source_ref'], ':note' => Helpers::strSub(M027_NOTE, 0, 500), ':uid' => $ownerId]);
            $r['rule_registered']++;
            $p['version'] = '— ← 1';
        } elseif ($p['action'] === 'update') {
            $was = (int)$p['row']['current_version'];
            $updR->execute([':t' => $p['after']['title'], ':f' => $p['after']['formula'], ':src' => $p['after']['source_ref'], ':ver' => $was + 1,
                ':uid' => $ownerId, ':id' => $rid, ':was' => $was]);
            if ($updR->rowCount() !== 1) {
                throw new RuntimeException("{$rid}: the row moved while it was updated — nothing written.");
            }
            $insV->execute([':id' => $rid, ':ver' => $was + 1, ':f' => $p['after']['formula'], ':tol' => $p['row']['tolerance'],
                ':sev' => (string)$p['row']['severity'], ':src' => $p['after']['source_ref'], ':note' => Helpers::strSub(M027_NOTE, 0, 500), ':uid' => $ownerId]);
            $r['rules_updated']++;
            $p['version'] = $was . ' ← ' . ($was + 1);
        } else {
            $p['version'] = (string)$p['row']['current_version'];
        }
        $r['rules'][$rid] = ['action' => $p['action'], 'version' => $p['version'], 'before' => $p['before'], 'after' => $p['after']];
    }

    $changedNow = $r['rules_updated'] + $r['rule_registered'];
    if ($changedNow > 0) {
        $audit->log(null, 'data.migration_027', $ownerId, 'admin',
            ['rules' => array_map(static fn(array $x): ?array => $x['before'], $r['rules'])],
            ['rules' => array_map(static fn(array $x): array => ['action' => $x['action'], 'version' => $x['version']] + $x['after'], $r['rules'])],
            M027_NOTE);
    }

    if ($dryRun) {
        $pdo->rollBack();
    } else {
        $pdo->commit();
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 027 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);
$changed = $r['rules_updated'] + $r['rule_registered'];
$state = $changed > 0 ? 'before' : 'already';

// ---- markdown report (a re-run on the applied state keeps the report of the run that changed the data)
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration027', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $actionLabel = ['update' => 'نسخة جديدة', 'register' => 'اتسجّلت (مكانتش موجودة)', 'already' => 'متطبق من قبل (ولا تغيير)'];
    $L = [];
    $L[] = '# Migration 027 — K-02 / K-08: النهاية للطرف الموصّل بس';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- المصدر: قرار المالك 2026-12-08 (`' . M027_SPEC . '`) — النص الجديد من `RuleRegistry::canonicalDefinition`.';
    $L[] = '- اتكتب: صفوف `rules` / `rule_versions` بتاعة K-02 وK-08 بس (+ حدث تدقيق `data.migration_027`). ولا أمر، ولا بند مقايسة، ولا فلوس.';
    $L[] = '';
    $L[] = '| القاعدة | الإجراء | الإصدار | العنوان قبل ← بعد | المعادلة قبل ← بعد |';
    $L[] = '|---|---|---|---|---|';
    foreach ($r['rules'] as $rid => $x) {
        $cell = static fn(?array $b, array $a, string $k): string => str_replace('|', '\|', ($b === null ? '—' : $b[$k]) . ' ← **' . $a[$k] . '**');
        $L[] = "| {$rid} | " . ($actionLabel[$x['action']] ?? $x['action']) . " | {$x['version']} | " . $cell($x['before'], $x['after'], 'title') . ' | ' . $cell($x['before'], $x['after'], 'formula') . ' |';
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 027 on DB={$dbName}: changed={$changed} state={$state} rules_updated={$r['rules_updated']} rule_registered={$r['rule_registered']}"
    . ' K-02=' . ($r['rules']['K-02']['action'] ?? '?') . ' K-08=' . ($r['rules']['K-08']['action'] ?? '?') . ' V-24=' . ($r['rules']['V-24']['action'] ?? '?') . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
