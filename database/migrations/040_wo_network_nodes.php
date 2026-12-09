<?php
declare(strict_types=1);

/**
 * MI PRO Migration 040 — the drawing's network as a person confirms it (HORUS port P6, docs/horus_asbuilt_port_spec_2026-12-09.md
 * §2.4, §5.4: new tables only, nothing existing is touched; owner_requests_register R06: «wo_network_nodes» did not exist).
 *
 * Modelled on HORUS database/migrations/2026_11_21_160000_create_horus_equipment_port_tables.php (devices, ports, cable
 * connections) and on HORUS's saved cable routes / route links (xc_meta «cable-route:» / «route-links:») as tables:
 *   wo_cable_routes       a feeder route a person saved from the reader's proposed runs (from → to, size, cable count)
 *   wo_route_links        a segment of the new reader's reading (its source_id) the route runs through, with its cable count
 *   wo_network_nodes      a device (substation, RMU, transformer, feeder pillar, cabinet) a person confirmed on the drawing
 *   wo_network_ports      a device's typed ports (feeder in / out)
 *   wo_cable_connections  a saved route connected port to port (a port carries one cable)
 * Every row is a person's confirmation, keyed by the order and the drawing's sha-256 (document_sha). Nothing is deleted:
 * a withdrawn row gets archived_at / archived_by (CLAUDE.md: archive, never delete). Nothing here reaches the BOQ: the
 * readers stay proposals (compare mode).
 *
 * DDL only (CREATE TABLE IF NOT EXISTS): re-run = state=already. --dry-run lists what it would create. Writes
 * docs/reports/migration040_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/040_wo_network_nodes.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\Database;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

foreach (['work_orders', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

const M040_TAIL = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
const M040_CONFIRM = "
    confirmed_by INT UNSIGNED NULL DEFAULT NULL,
    confirmed_at DATETIME NOT NULL,
    archived_at DATETIME NULL DEFAULT NULL,
    archived_by INT UNSIGNED NULL DEFAULT NULL,
    archive_reason VARCHAR(255) NOT NULL DEFAULT '',";

$tables = [
    'wo_cable_routes' => "CREATE TABLE IF NOT EXISTS wo_cable_routes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id INT UNSIGNED NOT NULL,
    document_sha CHAR(64) NOT NULL COMMENT 'sha-256 of the drawing PDF the route was saved on',
    page SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    route_key VARCHAR(191) NOT NULL COMMENT 'page:run id:signature of the reader run it was saved from (FeederLinks::routeKey)',
    from_equipment VARCHAR(191) NOT NULL DEFAULT '',
    to_equipment VARCHAR(191) NOT NULL DEFAULT '',
    voltage VARCHAR(8) NOT NULL DEFAULT '' COMMENT 'LV / MV',
    size VARCHAR(32) NOT NULL DEFAULT '' COMMENT 'cable size as the drawing key shows it (4x300, 500, ...)',
    cable_count SMALLINT UNSIGNED NULL DEFAULT NULL,
    proposal_json JSON NULL COMMENT 'the reader run as it was proposed (ends, length, sources)',
    version INT UNSIGNED NOT NULL DEFAULT 1," . M040_CONFIRM . "
    KEY idx_wo_sha (work_order_id, document_sha),
    UNIQUE KEY uq_wo_sha_route (work_order_id, document_sha, route_key),
    CONSTRAINT fk_cable_routes_wo FOREIGN KEY (work_order_id) REFERENCES work_orders (id)
)" . M040_TAIL,
    'wo_route_links' => "CREATE TABLE IF NOT EXISTS wo_route_links (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    route_id INT UNSIGNED NOT NULL,
    observation_id VARCHAR(64) NOT NULL COMMENT 'the segment reading''s source_id in the new reader''s result of the same drawing',
    segment_text VARCHAR(191) NOT NULL DEFAULT '' COMMENT 'the segment label when linked (12.5NG), for the audit',
    cable_count SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'cables of this route in the segment''s trench'," . M040_CONFIRM . "
    KEY idx_route (route_id),
    KEY idx_observation (observation_id),
    CONSTRAINT fk_route_links_route FOREIGN KEY (route_id) REFERENCES wo_cable_routes (id)
)" . M040_TAIL,
    'wo_network_nodes' => "CREATE TABLE IF NOT EXISTS wo_network_nodes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id INT UNSIGNED NOT NULL,
    document_sha CHAR(64) NOT NULL,
    name VARCHAR(191) NOT NULL,
    name_key VARCHAR(191) NOT NULL COMMENT 'upper-case name without spaces: one device per name and drawing',
    kind VARCHAR(20) NOT NULL COMMENT 'substation / rmu / transformer / feeder_pillar / cabinet / other',
    basis VARCHAR(20) NOT NULL COMMENT 'reading_confirmed (a route end the reading shows) / user_entered',
    version INT UNSIGNED NOT NULL DEFAULT 1," . M040_CONFIRM . "
    KEY idx_wo_sha (work_order_id, document_sha),
    KEY idx_wo_sha_name (work_order_id, document_sha, name_key),
    CONSTRAINT fk_network_nodes_wo FOREIGN KEY (work_order_id) REFERENCES work_orders (id)
)" . M040_TAIL,
    'wo_network_ports' => "CREATE TABLE IF NOT EXISTS wo_network_ports (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    node_id INT UNSIGNED NOT NULL,
    code VARCHAR(32) NOT NULL,
    type VARCHAR(8) NOT NULL COMMENT 'in / out',
    label VARCHAR(191) NOT NULL DEFAULT ''," . M040_CONFIRM . "
    KEY idx_node (node_id),
    CONSTRAINT fk_network_ports_node FOREIGN KEY (node_id) REFERENCES wo_network_nodes (id)
)" . M040_TAIL,
    'wo_cable_connections' => "CREATE TABLE IF NOT EXISTS wo_cable_connections (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    route_id INT UNSIGNED NOT NULL,
    from_port_id INT UNSIGNED NOT NULL,
    to_port_id INT UNSIGNED NOT NULL," . M040_CONFIRM . "
    KEY idx_route (route_id),
    KEY idx_from (from_port_id),
    KEY idx_to (to_port_id),
    CONSTRAINT fk_connections_route FOREIGN KEY (route_id) REFERENCES wo_cable_routes (id),
    CONSTRAINT fk_connections_from FOREIGN KEY (from_port_id) REFERENCES wo_network_ports (id),
    CONSTRAINT fk_connections_to FOREIGN KEY (to_port_id) REFERENCES wo_network_ports (id)
)" . M040_TAIL,
];

$t0 = microtime(true);
$present = [];
foreach (array_keys($tables) as $t) {
    $present[$t] = (bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn();
}
$created = [];
try {
    foreach ($tables as $t => $ddl) {
        if ($present[$t]) {
            continue;
        }
        if ($dryRun) {
            echo "PLANNED (dry-run: not run — DDL auto-commits): CREATE TABLE {$t}\n";
            continue;
        }
        $pdo->exec($ddl);
        $created[] = $t;
        echo "RUN: CREATE TABLE {$t}\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'MIGRATION 040 FAILED: ' . $e->getMessage() . ' (created so far: ' . implode(', ', $created) . ")\n");
    exit(1);
}

$seconds = round(microtime(true) - $t0, 1);
$missing = array_keys(array_filter($present, static fn(bool $p): bool => !$p));
$state = $missing === [] ? 'already' : 'before';
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration040', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 040 — شبكة المخطط بتأكيد الشخص (نقل HORUS P6)';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (الـ DDL ما اتنفذش)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- جداول جديدة بس، ومفيش جدول ولا صف موجود اتلمس، ومفيش بند مقايسة ولا فلوس اتغيرت.';
    $L[] = '';
    $L[] = '| الجدول | النتيجة |';
    $L[] = '|---|---|';
    foreach (array_keys($tables) as $t) {
        $L[] = "| `{$t}` | " . ($present[$t] ? 'موجود من قبل' : ($dryRun ? 'مخطط (ما اتعملش)' : 'اتعمل')) . ' |';
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN' : 'APPLIED') . " MIGRATION 040 on DB={$dbName}: state={$state} tables_missing_before=" . count($missing)
    . ' created=' . count($created) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
