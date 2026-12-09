<?php
declare(strict_types=1);

/**
 * MI PRO Migration 036 — rule T2 (docs/supplementary_rules_derivation_2026-12-09.md §8 / §10): SAP material 8121037
 * (TERM KIT,RT,15KV,1X50/16MM2,CU — a 1-core 15 kV elbow / straight termination) suggests 305020405 («تركيب نهاية طرفية
 * مستقيمة / زاوية قائمة كابل آحادي 15ك.ف»), not 305020407, through the existing material_item_links mechanism.
 * Status «استرشادية» (n=1: 242139214 = 6 for 30 m of 1×50 cable). The code map (SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP)
 * already says 305020405; this makes the data table say the same.
 *
 *   - the two link rows 023 seeded for 8121037 (price year 2021 and 2026, relation «نهاية», item 305020405, status
 *     «conflict» = 305020405 vs 305020407) become «active»; their source gets the T2 reference. confirmed_by /
 *     confirmed_at stay empty (no owner signature is written by a migration);
 *   - nothing else: no other link row, no order, no BOQ line, no money (one audit event data.migration_036).
 *
 * Refuses (exit 1, NOTHING written) when the state is not the expected one: a target row missing (023 not applied), a
 * target row retired / unlinked, or another active link of 8121037 for the same year. Once applied, a re-run changes
 * nothing (state=already). --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration036_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/036_t2_elbow_8121037_link.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M036_SPEC = 'docs/supplementary_rules_derivation_2026-12-09.md';
const M036_MATERIAL = '8121037';
const M036_ITEM = '305020405';
const M036_RELATION = 'نهاية';
const M036_YEARS = [2021, 2026];
const M036_NOTE = 'T2 (استرشادية): 8121037 كوع/نهاية آحادي 15ك.ف ← 305020405 مش 305020407 — 242139214 = 6 لـ 30 م 1×50 — ' . M036_SPEC . ' §8';

foreach (['material_item_links', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply migrations 022 / 023 first.\n");
        exit(1);
    }
}

$t0 = microtime(true);
$r = ['rows' => [], 'activated' => 0];
$audit = new AuditLogger($pdo);

$pdo->beginTransaction();
try {
    $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
    if ($ownerId <= 0) {
        throw new RuntimeException('no admin (owner) account.');
    }
    $sel = $pdo->prepare('SELECT * FROM material_item_links WHERE material_code = :mc AND price_year = :yr ORDER BY id FOR UPDATE');
    $plan = [];
    $why = [];
    // every year is checked before the first write
    foreach (M036_YEARS as $yr) {
        $sel->execute([':mc' => M036_MATERIAL, ':yr' => $yr]);
        $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
        $target = null;
        foreach ($rows as $row) {
            $isTarget = (string)$row['relation'] === M036_RELATION && (string)$row['item_code'] === M036_ITEM;
            if ($isTarget) {
                $target = $row;
            } elseif ((string)$row['status'] === 'active') {
                $why[] = "{$yr}: link #{$row['id']} ({$row['relation']} → {$row['item_code']}) is already active";
            }
        }
        if ($target === null) {
            $why[] = "{$yr}: no link row " . M036_MATERIAL . ' → ' . M036_ITEM . ' (' . M036_RELATION . ') — apply migration 023 first';
            continue;
        }
        $st = (string)$target['status'];
        if ($st === 'active') {
            $plan[$yr] = ['action' => 'already', 'row' => $target];
        } elseif (in_array($st, ['conflict', 'proposed'], true)) {
            $plan[$yr] = ['action' => 'activate', 'row' => $target];
        } else {
            $why[] = "{$yr}: link #{$target['id']} is «{$st}» (expected conflict / proposed / active)";
        }
    }
    if ($why !== []) {
        throw new RuntimeException('material_item_links is not in the expected state — nothing written: ' . implode(' | ', $why));
    }

    $upd = $pdo->prepare("UPDATE material_item_links SET status = 'active', source = :src WHERE id = :id AND status = :was");
    foreach ($plan as $yr => $p) {
        $row = $p['row'];
        $before = ['id' => (int)$row['id'], 'status' => (string)$row['status'], 'source' => (string)$row['source']];
        $after = $before;
        if ($p['action'] === 'activate') {
            $src = trim((string)$row['source']);
            $src = mb_substr(($src !== '' ? $src . ' · ' : '') . M036_NOTE, 0, 500, 'UTF-8');
            $upd->execute([':src' => $src, ':id' => (int)$row['id'], ':was' => (string)$row['status']]);
            if ($upd->rowCount() !== 1) {
                throw new RuntimeException("link #{$row['id']} moved while it was updated — nothing written.");
            }
            $after = ['id' => (int)$row['id'], 'status' => 'active', 'source' => $src];
            $r['activated']++;
        }
        $r['rows'][$yr] = ['action' => $p['action'], 'before' => $before, 'after' => $after,
            'item_desc' => (string)$row['item_desc'], 'price' => $row['price']];
    }

    if ($r['activated'] > 0) {
        $audit->log(null, 'data.migration_036', $ownerId, 'admin',
            ['links' => array_map(static fn(array $x): array => $x['before'], $r['rows'])],
            ['links' => array_map(static fn(array $x): array => ['action' => $x['action']] + $x['after'], $r['rows'])],
            M036_NOTE);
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
    fwrite(STDERR, 'MIGRATION 036 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);
$changed = $r['activated'];
$state = $changed > 0 ? 'before' : 'already';

// ---- markdown report (a re-run on the applied state keeps the report of the run that changed the data)
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration036', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $actionLabel = ['activate' => 'اتفعّل (conflict ← active)', 'already' => 'متطبق من قبل (ولا تغيير)'];
    $L = [];
    $L[] = '# Migration 036 — T2: المادة 8121037 ← 305020405 (استرشادية)';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- المصدر: `' . M036_SPEC . '` §8 (T2) — 242139214 (قيد المراجعة، n=1).';
    $L[] = '- اتكتب: صفوف `material_item_links` بتاعة 8121037 ← 305020405 بس (+ حدث تدقيق `data.migration_036`). ولا أمر، ولا بند مقايسة، ولا فلوس.';
    $L[] = '';
    $L[] = '| السنة | الصف | الإجراء | الحالة قبل ← بعد | البند | السعر |';
    $L[] = '|---|---|---|---|---|---|';
    foreach ($r['rows'] as $yr => $x) {
        $L[] = "| {$yr} | #{$x['before']['id']} | " . ($actionLabel[$x['action']] ?? $x['action']) . " | {$x['before']['status']} ← **{$x['after']['status']}** | "
            . M036_ITEM . ' ' . str_replace('|', '\|', $x['item_desc']) . ' | ' . ($x['price'] === null ? '—' : (string)$x['price']) . ' |';
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 036 on DB={$dbName}: changed={$changed} state={$state} activated={$r['activated']}"
    . ' 2021=' . ($r['rows'][2021]['action'] ?? '?') . ' 2026=' . ($r['rows'][2026]['action'] ?? '?') . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
