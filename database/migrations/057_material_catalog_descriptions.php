<?php
declare(strict_types=1);

/**
 * MI PRO Migration 057 — material descriptions from the catalog (owner 2026-12-09: «وصف المادة او كود المجموعة بيجي من
 * الكتالوج مش بيتكتب فيه بمزاجك»).
 *
 * The screenshot importers (YSMS0H9 / warehouse report) stored a text the system wrote itself as the description of the
 * rows they added («مادة مستخرجة من شاشة YSMS0H9 (مجموعة …)», «مادة مستخرجة من تقرير موازنة المستودع»). Each such row
 * gets the description of its code in the owner's materials catalog (references/materials_catalog.csv «المواد المجمعة»,
 * MaterialCatalog::catalogDescription), or '' when the code is not in it (never a guess). The old row is archived first in
 * full (wo_materials_archive, migration '057'). No quantity, no unit, no BOQ line, no money.
 *
 * Re-run: state=already (no placeholder left). --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration057_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/057_material_catalog_descriptions.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\MaterialCatalog;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

foreach (['wo_materials', 'wo_materials_archive', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema / migration 017 first.\n");
        exit(1);
    }
}
if (!is_file(MaterialCatalog::file())) {
    fwrite(STDERR, 'Materials catalog missing: ' . MaterialCatalog::file() . "\n");
    exit(1);
}

$t0 = microtime(true);
$changed = [];
$pdo->beginTransaction();
try {
    $rows = $pdo->query("SELECT * FROM wo_materials WHERE description LIKE 'مادة مستخرجة من%' ORDER BY id FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC);
    $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
    $arch = $pdo->prepare('INSERT INTO wo_materials_archive (original_id, work_order_id, material_code, net_qty, planned_qty, row_json, reason, migration, archived_by)
        VALUES (:oid, :wo, :code, :net, :planned, :json, :reason, :mig, :by)');
    $upd = $pdo->prepare('UPDATE wo_materials SET description = :d WHERE id = :id AND description = :old');
    foreach ($rows as $r) {
        if (!MaterialCatalog::isPlaceholderDescription((string)$r['description'])) {
            continue;
        }
        $new = MaterialCatalog::catalogDescription((string)$r['material_code']);
        $arch->execute([':oid' => (int)$r['id'], ':wo' => (int)$r['work_order_id'], ':code' => (string)$r['material_code'],
            ':net' => $r['net_qty'], ':planned' => $r['planned_qty'] ?? null, ':json' => json_encode($r, JSON_UNESCAPED_UNICODE),
            ':reason' => 'migration 057: وصف كتبه النظام بدل وصف الكتالوج — اتبدل بوصف الكتالوج (المالك 2026-12-09)', ':mig' => '057',
            ':by' => $ownerId > 0 ? $ownerId : null]);
        $upd->execute([':d' => $new, ':id' => (int)$r['id'], ':old' => (string)$r['description']]);
        $changed[] = ['id' => (int)$r['id'], 'wo' => (int)$r['work_order_id'], 'code' => (string)$r['material_code'],
            'before' => (string)$r['description'], 'after' => $new];
    }
    if ($changed !== []) {
        (new AuditLogger($pdo))->log(null, 'data.migration_057', $ownerId > 0 ? $ownerId : null, 'system', null,
            ['rows' => array_map(static fn(array $c): array => ['id' => $c['id'], 'material_code' => $c['code'], 'description' => $c['after']], $changed)],
            'migration 057: وصف المادة من كتالوج المواد (references/materials_catalog.csv) بدل نص كتبه النظام');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 057 FAILED, nothing written: ' . $e->getMessage() . "\n");
    exit(1);
}

$seconds = round(microtime(true) - $t0, 1);
$state = $changed !== [] ? 'before' : 'already';
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration057', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed !== [] || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 057 — وصف المادة من كتالوج المواد';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- المصدر: `references/materials_catalog.csv` («المواد المجمعة»). الصف القديم اتأرشف كامل (`wo_materials_archive`، migration 057). ولا كمية، ولا وحدة، ولا فلوس.';
    $L[] = '';
    $L[] = '| الصف | الأمر | كود المادة | قبل | بعد |';
    $L[] = '|---|---|---|---|---|';
    foreach ($changed as $c) {
        $L[] = "| {$c['id']} | {$c['wo']} | {$c['code']} | {$c['before']} | " . ($c['after'] !== '' ? $c['after'] : '— (كود مش في الكتالوج)') . ' |';
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 057 on DB={$dbName}: state={$state} changed=" . count($changed)
    . ' not_in_catalog=' . count(array_filter($changed, static fn(array $c): bool => $c['after'] === '')) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
