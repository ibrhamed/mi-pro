<?php
declare(strict_types=1);

/**
 * MI PRO Migration 050 — material → execution item links from the official SEC assembly tables (team materials,
 * 2026-12-09). Owner 2026-12-09: «كل مادة ليها بند تنفيذ في العقد الموحد» — a material the key table cannot place is OUR
 * mapping gap. This seeds, in `material_item_links`, one row per (material, price year) with relation «تنفيذ»
 * (MaterialLinkRepository::RELATION_EXEC): the contract item that installs / lays the material itself — the key of the
 * materials tab's EXEC column (MaterialLinkRepository::execLink). An «تنفيذ» row is never a suggestion: findActiveLinks /
 * linkState leave it out, so the suggestions, D-12D and the rules are unchanged.
 *
 * Data: database/data/050_material_exec_links.csv (built from UDSMtrlMnl2026D.xlsx «ASSEMBDET  2026 التفصيلي» +
 * «Group Code  02.06.2026» and UDSMtrlMnl2021A.xlsx «تفاصيل البنود التجميعية عقد 202», sha256 in each row's source).
 * Rule (HORUS ADR-062, strict): a link is written only when the material and the item have EQUAL quantities in every SEC
 * assembly of that edition that holds both, and the item's official description is the installation of that material;
 * a material with no such item (a consumable shared by several composite items — earthing, meter box, pole —, a
 * material-only assembly, or no assembly at all) stays unmapped. The source of every row names the workbook, its sha256,
 * the sheet, the assemblies and their row numbers.
 *
 *   - writes: the «تنفيذ» rows of the file (status active, confirmed_by / confirmed_at empty — no owner signature is
 *     written by a migration) + one audit event data.migration_050. No order, no BOQ line, no money, no other link row.
 *   - refuses (exit 1, NOTHING written) when a row of the file already exists with another status / item, or another
 *     active «تنفيذ» row of the same material and year points to a different item.
 *   - a re-run changes nothing (state=already). --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration050_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/050_material_exec_links.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\MaterialLinkRepository;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M050_FILE = 'database/data/050_material_exec_links.csv';

foreach (['material_item_links', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply migrations 022 / 023 first.\n");
        exit(1);
    }
}

// ---- the file
$csvPath = $rootDir . '/' . M050_FILE;
$fh = is_file($csvPath) ? fopen($csvPath, 'r') : false;
if ($fh === false) {
    fwrite(STDERR, "ERROR: {$csvPath} not found.\n");
    exit(2);
}
$header = fgetcsv($fh, null, ',', '"', '');
$want = ['material_code', 'material_desc', 'price_year', 'relation', 'item_code', 'item_desc', 'unit', 'qty_multiplier', 'status', 'source'];
if ($header !== $want) {
    fwrite(STDERR, 'ERROR: unexpected header in ' . M050_FILE . ': ' . json_encode($header, JSON_UNESCAPED_UNICODE) . "\n");
    exit(2);
}
$rows = [];
while (($cols = fgetcsv($fh, null, ',', '"', '')) !== false) {
    if ($cols === [null] || count($cols) !== count($want)) {
        continue;
    }
    $r = array_combine($want, array_map('trim', $cols));
    $bad = [];
    if (preg_match('/^[1-9]\d{6}$/', $r['material_code']) !== 1) {
        $bad[] = 'material_code';
    }
    if (!in_array($r['price_year'], ['2021', '2026'], true)) {
        $bad[] = 'price_year';
    }
    if ($r['relation'] !== MaterialLinkRepository::RELATION_EXEC || $r['status'] !== 'active') {
        $bad[] = 'relation/status';
    }
    if (preg_match('/^\d{9}$/', $r['item_code']) !== 1 || !is_numeric($r['qty_multiplier']) || (float)$r['qty_multiplier'] <= 0) {
        $bad[] = 'item/multiplier';
    }
    if (mb_strlen($r['source'], 'UTF-8') < 40 || mb_strlen($r['source'], 'UTF-8') > 500) {
        $bad[] = 'source';
    }
    if ($bad !== []) {
        fwrite(STDERR, 'ERROR: bad row ' . json_encode($r, JSON_UNESCAPED_UNICODE) . ' (' . implode(', ', $bad) . ")\n");
        exit(2);
    }
    $rows[] = $r;
}
fclose($fh);

$t0 = microtime(true);
$res = ['rows' => [], 'inserted' => 0, 'already' => 0];
$pdo->beginTransaction();
try {
    $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
    if ($ownerId <= 0) {
        throw new RuntimeException('no admin (owner) account.');
    }
    $sel = $pdo->prepare('SELECT * FROM material_item_links WHERE material_code = :mc AND price_year = :yr AND relation = :rel ORDER BY id FOR UPDATE');
    $plan = [];
    $why = [];
    // every row is checked before the first write
    foreach ($rows as $r) {
        $sel->execute([':mc' => $r['material_code'], ':yr' => (int)$r['price_year'], ':rel' => $r['relation']]);
        $same = null;
        foreach ($sel->fetchAll(PDO::FETCH_ASSOC) as $ex) {
            if ((string)$ex['item_code'] === $r['item_code']) {
                $same = $ex;
            } elseif ((string)$ex['status'] === 'active') {
                $why[] = "{$r['material_code']} {$r['price_year']}: another active «تنفيذ» link #{$ex['id']} → {$ex['item_code']}";
            }
        }
        if ($same === null) {
            $plan[] = ['action' => 'insert', 'row' => $r];
        } elseif ((string)$same['status'] === 'active' && abs((float)$same['qty_multiplier'] - (float)$r['qty_multiplier']) < 0.00005) {
            $plan[] = ['action' => 'already', 'row' => $r, 'id' => (int)$same['id']];
        } else {
            $why[] = "{$r['material_code']} {$r['price_year']} → {$r['item_code']}: link #{$same['id']} is «{$same['status']}» ×{$same['qty_multiplier']} (expected active ×{$r['qty_multiplier']} or none)";
        }
    }
    if ($why !== []) {
        throw new RuntimeException('material_item_links is not in the expected state — nothing written: ' . implode(' | ', $why));
    }

    $ins = $pdo->prepare(<<<'SQL'
INSERT INTO material_item_links
    (material_code, material_desc, price_year, relation, item_code, item_desc, unit, price, qty_basis, qty_multiplier, exclude_wo_types, status, orders_using, source)
VALUES
    (:mc, :mdesc, :yr, :rel, :ic, :idesc, :unit, NULL, :qb, :mult, '', 'active', 0, :src)
SQL);
    foreach ($plan as $p) {
        $r = $p['row'];
        if ($p['action'] === 'insert') {
            $ins->execute([':mc' => $r['material_code'], ':mdesc' => mb_substr($r['material_desc'], 0, 255, 'UTF-8'), ':yr' => (int)$r['price_year'],
                ':rel' => $r['relation'], ':ic' => $r['item_code'], ':idesc' => mb_substr($r['item_desc'], 0, 255, 'UTF-8'),
                ':unit' => mb_substr($r['unit'], 0, 32, 'UTF-8'), ':qb' => 'تجميعات SEC (1:1)', ':mult' => (float)$r['qty_multiplier'], ':src' => $r['source']]);
            $p['id'] = (int)$pdo->lastInsertId();
            $res['inserted']++;
        } else {
            $res['already']++;
        }
        $res['rows'][] = $p;
    }

    if ($res['inserted'] > 0) {
        (new AuditLogger($pdo))->log(null, 'data.migration_050', $ownerId, 'admin', ['links' => []],
            ['links' => array_map(static fn(array $p): array => ['id' => $p['id'], 'action' => $p['action'], 'material' => $p['row']['material_code'],
                'year' => (int)$p['row']['price_year'], 'item' => $p['row']['item_code']], $res['rows'])],
            'migration 050: material → execution item links («تنفيذ») from the SEC assembly tables — ' . M050_FILE);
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
    fwrite(STDERR, 'MIGRATION 050 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);
$changed = $res['inserted'];
$state = $changed > 0 ? 'before' : 'already';

// ---- markdown report (a re-run on the applied state keeps the report of the run that changed the data)
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration050', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 050 — ربط المادة ببند التنفيذ من جداول تجميعات SEC (relation «تنفيذ»)';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- الملف: `' . M050_FILE . '` — اتكتب: صفوف «تنفيذ» في `material_item_links` بس (+ حدث تدقيق `data.migration_050`). ولا أمر، ولا بند مقايسة، ولا فلوس، ولا اقتراح.';
    $L[] = '';
    $L[] = '| المادة | السنة | البند | الإجراء | الصف | المصدر |';
    $L[] = '|---|---|---|---|---|---|';
    foreach ($res['rows'] as $p) {
        $r = $p['row'];
        $L[] = "| {$r['material_code']} | {$r['price_year']} | {$r['item_code']} " . str_replace('|', '\|', $r['item_desc']) . ' | '
            . ($p['action'] === 'insert' ? 'اتضاف' : 'موجود من قبل') . ' | #' . $p['id'] . ' | ' . str_replace('|', '\|', $r['source']) . ' |';
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 050 on DB={$dbName}: changed={$changed} state={$state} inserted={$res['inserted']} already={$res['already']} rows=" . count($rows) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
