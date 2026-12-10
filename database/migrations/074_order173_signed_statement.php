<?php
declare(strict_types=1);

/**
 * MI PRO Migration 074 — order #173 (252107706) = the signed «بيان الأعمال المنفذة» (batch 19).
 *
 * Source (owner / coordinator 2026-12-10: the signed statement governs 173): OneDrive\Alsahly\مساحة العمل HORUS\لتجهيز
 * المعاملات\«252107706    450 (1).pdf» (59 pages): p3 the signed statement (18 lines, 3,347,334.05 / 401,680.08, signed and
 * stamped by the contractor and the consultant), p5–6 «حساب كميات العقد الموحد 2021» (the segments table, the joint box
 * «مربع اللحام», every derived quantity), p4 the materials list, p7–8 the as-built drawing. The values, read from the pages,
 * are in database/migrations/data/074_order173_signed_statement.json; the coordinator's table:
 * docs/order173_signed_target_2026-12-10.md (verified against the pages, every line reconciles).
 *
 * Steps, on #173 ONLY:
 *  0. Schema: table wo_trench_boxes (joint boxes, the official 2021 model Sheet1 rows 33–37) — --apply creates it (CREATE
 *     TABLE IF NOT EXISTS, before the transaction); --dry-run, when it is missing, a TEMPORARY table of the same name (no
 *     implicit commit, gone with the session), so the dry-run measures everything and writes nothing.
 *     Refused (nothing written) when #173 is approved / versioned / certified, has a line out of the totals, a line that is
 *     neither a statement code nor one of the lines this migration archives, a statement line with a different contractor
 *     rate, or its trench rows are neither the 4 sketch rows 233–236 (before) nor the 10 p5 rows (after).
 *  1. The 4 sketch trench rows (233–236: one 1-cable row of 3,639 m with a 5 m «مصان» width read from «15.5M») archived
 *     (wo_trench_rows archive), the 10 segments of p5 added with source_ref «owner_doc:<file> p5 row N» (street class known
 *     = owner_doc), and p5's joint box (إسفلتي مصان / عاديه / HT 0.8 × 1.5 × 8.5, paved 4 × 8.5) with «owner_doc:<file> p5
 *     box 1».
 *  2. Archived with their reason (wo_boq_items_archive, never deleted): line 3400 (306010004 × 16,739.4, the unsourced 5 m
 *     width — «3400 archive»), 3404 / 3405 (306020012 / 306020002: p6 = 0.00) and the 7 lab lines 307… (M-1: no lab
 *     certificate in the package; owner rule: lab quantity from the certificate only).
 *  3. The engine (calculateAndSyncBoq, migration '074') from the p5 rows + box: 301010213 912, 301010216 1,718, 301010201 19,
 *     301010204 164.5, 301010301 63.36 (6 cables: 0.24 × 2 × 132), 301010304 10.2 (box), 306010001 2,439.15, 306010004
 *     21,773.35, 306010003 343.6, 301010308 3,013, 306020003 35.2 — never hand-set.
 *  4. Non-engine lines = p3 (p6 for the derivation): 302010002 57 → 129, 304010202 13,050 → 13,262, 305020102 4 → 27,
 *     305020402 32 → 7, 311000016 / 311000018 16 → 6 (old line archived, a new line with the same prices, review
 *     inherited); 302020003 235 added (catalog 2021 = p3 rate 2,778 / 333.36).
 *  5. A source_ref on every non-engine line (owner_doc:<file> p3 S/N k + p6); an engine line keeps the engine's source_ref
 *     (its identity) and carries the citation in its notes («[المرجع: … ص3 S/N k؛ ص5 صفوف …]»).
 *  6. Only when something was written: totals, rules, one audit data.migration_074.
 * Gates (else everything is rolled back, exit 4): #173 = 3,347,334.05 / 401,680.08 and every line = p3; every other
 * order's totals unchanged (#4 4,573,114.02, #16 700,208.40, #74 2,505,189.26 / 298,943.31, #172 1,151,528.74 listed).
 *
 * Idempotent: a second run finds every row / box / line as p5 / p3 give it: changed=0, nothing written, no event.
 * Writes docs/reports/migration074_<db>_<dryrun|apply>.md and, on an apply that changed something,
 * docs/reports/order173_vs_signed_statement.md (line by line vs p3).
 * Usage: php database/migrations/074_order173_signed_statement.php --dry-run|--apply
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\PricingService;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;

$argvList = $argv ?? [];
$dryRun = in_array('--dry-run', $argvList, true);
if ($dryRun === in_array('--apply', $argvList, true)) {
    fwrite(STDERR, "Usage: php database/migrations/074_order173_signed_statement.php --dry-run|--apply\n");
    exit(1);
}
$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dbName = (string)$config['db']['name'];

const M074 = '074';
const M074_EVENT = 'data.migration_074';
const M074_WO = '252107706';
/** Target of #173 after 074: the signed statement p3 (Σ qty × rate per line = the printed totals). */
const M074_TARGET = [3347334.05, 401680.08];
/** Orders whose totals are named in the report (all other orders are checked too: unchanged). */
const M074_WATCH = [4 => '252042997', 16 => '252113059', 74 => '252065378', 172 => '262089911'];
const M074_SHORT = 'البيان الموقّع 252107706';
const M074_REASON_ROW = 'صف كروكي مستخرج آلياً (طول 3,639 م كابل واحد وعرض مصان 5 م من «15.5M») — اتبدل بجدول المقاطع ص5 من حساب الكميات الموقّع (migration 074، البيان الموقّع يحكم أمر 173) — اتأرشف، مش اتمسح';
const M074_REASON_QTY = 'البيان الموقّع ص3: الكمية %s بدل %s (migration 074) — السطر القديم اتأرشف';
/** wo_trench_boxes body (schema.sql 14b); the TEMPORARY copy of the dry-run has no foreign key (InnoDB temporary tables). */
const M074_BOX_COLUMNS = "id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, work_order_id INT UNSIGNED NOT NULL, street_layer VARCHAR(80) NOT NULL,
    soil_type VARCHAR(80) NOT NULL DEFAULT 'عاديه', box_type VARCHAR(4) NOT NULL DEFAULT 'HT' COMMENT 'HT = depth 0.80, LT = depth 0.65',
    width_m DECIMAL(8,2) NOT NULL DEFAULT 0.00, length_m DECIMAL(8,2) NOT NULL DEFAULT 0.00, paved_width DECIMAL(8,2) NOT NULL DEFAULT 0.00,
    paved_length DECIMAL(8,2) NOT NULL DEFAULT 0.00, source_ref VARCHAR(500) NULL DEFAULT NULL, notes VARCHAR(300) NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_wo_trench_boxes_order (work_order_id)";

$dataFile = __DIR__ . '/data/074_order173_signed_statement.json';
$data = json_decode((string)file_get_contents($dataFile), true);
if (!is_array($data) || count($data['p5_rows'] ?? []) !== 10 || count($data['p3_lines'] ?? []) !== 18 || count($data['p5_boxes'] ?? []) !== 1) {
    fwrite(STDERR, "Data file {$dataFile} missing or not 10 p5 rows / 1 box / 18 p3 lines.\n");
    exit(1);
}
foreach (['work_orders', 'wo_boq_items', 'wo_boq_items_archive', 'wo_trench_rows', 'audit_events', 'wo_versions', 'wo_financial_lifecycle', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the earlier migrations first.\n");
        exit(1);
    }
}

$doc = (string)$data['document'];
$p3 = [];
foreach ($data['p3_lines'] as $l) {
    $p3[(string)$l['item_code']] = $l;
}
$archiveLines = [];
foreach ($data['archive_lines'] as $id => $a) {
    $archiveLines[(int)$id] = $a + ['reason_text' => (string)$a['reason'] === 'M-1' ? (string)$data['lab_reason'] : (string)$a['reason']];
}
$sourceRefFor = static fn(string $code): string => 'owner_doc:' . $doc . ' p3 S/N ' . $p3[$code]['sn'] . ' (' . $p3[$code]['p56'] . ')';
$rowRef = static fn(array $p): string => 'owner_doc:' . $doc . ' p5 row ' . $p['row'];
$boxRef = static fn(array $b): string => 'owner_doc:' . $doc . ' p5 box ' . $b['row'];
$isEngineLine = static fn(array $b): bool => (string)$b['source'] === 'rules' && str_starts_with((string)($b['source_ref'] ?? ''), TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF);

// ---- 0a. the joint-box table (DDL: before any transaction; dry-run = TEMPORARY when missing)
$boxTable = (bool)$pdo->query("SHOW TABLES LIKE 'wo_trench_boxes'")->fetchColumn();
$schemaCreated = false;
if (!$boxTable) {
    if ($dryRun) {
        $pdo->exec('CREATE TEMPORARY TABLE wo_trench_boxes (' . M074_BOX_COLUMNS . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } else {
        $pdo->exec('CREATE TABLE IF NOT EXISTS wo_trench_boxes (' . M074_BOX_COLUMNS . ', CONSTRAINT fk_wo_trench_boxes_order FOREIGN KEY (work_order_id)
            REFERENCES work_orders(id) ON UPDATE CASCADE ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }
    $schemaCreated = true;
}

$t0 = microtime(true);
$boqRepo = new BoqRepository($pdo);
$catalog = new CatalogRepository($pdo);
$engine = new TrenchCalcEngine($pdo, $catalog, $boqRepo);
$audit = new AuditLogger($pdo);
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);

$ordStmt = $pdo->prepare("SELECT wo.*, (wo.status = 'approved' OR EXISTS (SELECT 1 FROM wo_versions v WHERE v.work_order_id = wo.id)
    OR EXISTS (SELECT 1 FROM wo_financial_lifecycle f WHERE f.work_order_id = wo.id AND f.collection_status <> 'pending')) AS locked
    FROM work_orders wo WHERE wo.wo_number = :n AND wo.deleted_at IS NULL AND wo.operational_stage <> 'olap_header' ORDER BY wo.id");
$ordStmt->execute([':n' => M074_WO]);
$orders = $ordStmt->fetchAll(PDO::FETCH_ASSOC);
if (count($orders) !== 1 || (int)$orders[0]['id'] !== (int)$data['order_id']) {
    fwrite(STDERR, 'REFUSED MIGRATION 074: order ' . M074_WO . ' is not exactly one order with id ' . $data['order_id'] . " — nothing written.\n");
    exit(1);
}
$woId = (int)$orders[0]['id'];
$order = $orders[0];
if ((int)$order['locked'] === 1) {
    fwrite(STDERR, "REFUSED MIGRATION 074: order #{$woId} is approved / versioned / certified — nothing written.\n");
    exit(1);
}
if (CatalogRepository::detectPriceYear($order) !== 2021) {
    fwrite(STDERR, "REFUSED MIGRATION 074: order #{$woId} is not on the 2021 contract (p5 «حساب كميات العقد الموحد 2021») — nothing written.\n");
    exit(1);
}

$totalsAll = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $out[(int)$o['id']] = [round((float)$o['contractor_total'], 2), round((float)$o['consultant_total'], 2)];
    }
    return $out;
};
$linesOf = static function () use ($pdo, $woId): array {
    $st = $pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :wo ORDER BY item_code, id');
    $st->execute([':wo' => $woId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$boxesOf = static fn(): array => $engine->listTrenchBoxes($woId);
/** Lines of #173 compared with p3: the codes that differ, the lines out of p3, the excluded lines. */
$compare = static function (array $lines) use ($p3): array {
    $by = [];
    $notInP3 = [];
    $excluded = [];
    foreach ($lines as $b) {
        $code = (string)$b['item_code'];
        if (CalculationEngine::isExcludedFromTotal($b)) {
            $excluded[] = $code;
            continue;
        }
        if (!isset($p3[$code])) {
            $notInP3[] = (int)$b['id'];
            continue;
        }
        $by[$code][] = $b;
    }
    $diff = [];
    $rateDiff = [];
    foreach ($p3 as $code => $l) {
        $rows = $by[$code] ?? [];
        $q = array_sum(array_map(static fn(array $b): float => (float)$b['quantity'], $rows));
        $c = round(array_sum(array_map(static fn(array $b): float => (float)$b['contractor_line_total'], $rows)), 2);
        $s = round(array_sum(array_map(static fn(array $b): float => (float)$b['consultant_line_total'], $rows)), 2);
        foreach ($rows as $b) {
            if (abs((float)$b['contractor_unit_price'] - (float)$l['contractor_rate']) >= 0.005 || abs((float)$b['consultant_unit_price'] - (float)$l['consultant_rate']) >= 0.00005) {
                $rateDiff[(string)$code] = [(float)$b['contractor_unit_price'], (float)$b['consultant_unit_price']];
            }
        }
        if (count($rows) !== 1 || abs($q - (float)$l['quantity']) > 0.0005 || abs($c - (float)$l['contractor_amount']) > 0.005 || abs($s - (float)$l['consultant_amount']) > 0.005) {
            $diff[(string)$code] = ['qty' => $q, 'amount' => $c, 'cons' => $s, 'lines' => count($rows)];
        }
    }
    return ['diff' => $diff, 'rate' => $rateDiff, 'not_in_p3' => $notInP3, 'excluded' => $excluded];
};

$res = ['schema' => $schemaCreated, 'trench_archived' => [], 'trench_added' => [], 'trench_updated' => [], 'boxes' => [], 'archived' => [], 'engine' => null, 'replaced' => [], 'added' => [], 'refs' => [], 'notes' => []];
$changed = 0;
$before = $totalsAll();
$pdo->beginTransaction();
try {
    $pdo->prepare('SELECT id FROM work_orders WHERE id = :id FOR UPDATE')->execute([':id' => $woId]);
    // ---- 0b. preconditions
    $cmp0 = $compare($linesOf());
    $unexpectedOut = array_values(array_diff($cmp0['not_in_p3'], array_keys($archiveLines)));
    if ($unexpectedOut !== [] || $cmp0['excluded'] !== [] || $cmp0['rate'] !== []) {
        $pdo->rollBack();
        fwrite(STDERR, 'REFUSED MIGRATION 074 (STOP — nothing written): #173 has lines out of the signed statement that are not the expected ones, an excluded line, or a rate ≠ p3: '
            . json_encode(['not_in_p3' => $unexpectedOut, 'excluded' => $cmp0['excluded'], 'rate' => $cmp0['rate']], JSON_UNESCAPED_UNICODE) . "\n");
        exit(1);
    }
    foreach ($linesOf() as $b) {
        $a = $archiveLines[(int)$b['id']] ?? null;
        if ($a !== null && ((string)$b['item_code'] !== (string)$a['item_code'] || abs((float)$b['quantity'] - (float)$a['quantity']) > 0.0005)) {
            throw new RuntimeException("line {$b['id']} is {$b['item_code']} × {$b['quantity']}, the data file expects {$a['item_code']} × {$a['quantity']} — STOP");
        }
    }
    $trench = $engine->listTrenchRows($woId);
    $oldIds = array_map('intval', $data['old_trench_rows']);
    $ownerRefs = array_map($rowRef, $data['p5_rows']);
    foreach ($trench as $t) {
        if (!in_array((int)$t['id'], $oldIds, true) && !in_array((string)($t['source_ref'] ?? ''), $ownerRefs, true)) {
            throw new RuntimeException("trench row {$t['id']} is neither a sketch row 233–236 nor a p5 row — STOP");
        }
    }
    foreach ($boxesOf() as $bx) {
        if (!in_array((string)($bx['source_ref'] ?? ''), array_map($boxRef, $data['p5_boxes']), true)) {
            throw new RuntimeException("joint box {$bx['id']} is not p5's box — STOP");
        }
    }

    // ---- 1. trench rows: the 4 sketch rows archived, the 10 p5 rows (owner_doc), p5's joint box
    foreach ($trench as $t) {
        if (in_array((int)$t['id'], $oldIds, true)) {
            $engine->archiveTrenchRow($woId, (int)$t['id'], M074_REASON_ROW, null, M074);
            $res['trench_archived'][] = ['id' => (int)$t['id'], 'layer' => (string)$t['street_layer'], 'length' => (float)$t['length_m'], 'pw' => (float)$t['protected_width'], 'mv' => (int)$t['mv_cables']];
            $changed++;
        }
    }
    $byRef = [];
    foreach ($engine->listTrenchRows($woId) as $t) {
        $byRef[(string)$t['source_ref']] = $t;
    }
    foreach ($data['p5_rows'] as $p) {
        $new = ['street_layer' => (string)$p['street_layer'], 'soil_type' => (string)$p['soil_type'], 'lv_cables' => (int)$p['lv_cables'],
            'mv_cables' => (int)$p['mv_cables'], 'length_m' => (float)$p['length_m'], 'protected_width' => (float)$p['protected_width'],
            'use_paver' => (int)$p['use_paver'], 'tile_width' => (float)$p['tile_width'], 'tile_type' => (string)$p['tile_type'],
            'curbs' => (int)$p['curbs'], 'notes' => "صف #{$p['row']} من جدول المقاطع ص5 — " . M074_SHORT . ' (حساب الكميات الموقّع)'];
        $ref = $rowRef($p);
        $t = $byRef[$ref] ?? null;
        if ($t === null) {
            $id = $engine->addTrenchRow($woId, $new, ['source_ref' => $ref]);
            $res['trench_added'][] = ['id' => $id, 'row' => (int)$p['row']] + $new;
            $changed++;
            continue;
        }
        $same = (string)$t['street_layer'] === $new['street_layer'] && (string)$t['soil_type'] === $new['soil_type']
            && (int)$t['lv_cables'] === $new['lv_cables'] && (int)$t['mv_cables'] === $new['mv_cables']
            && abs((float)$t['length_m'] - $new['length_m']) < 0.005 && abs((float)$t['protected_width'] - $new['protected_width']) < 0.005
            && (int)$t['use_paver'] === $new['use_paver'] && abs((float)$t['tile_width'] - $new['tile_width']) < 0.005
            && (string)$t['tile_type'] === $new['tile_type'] && (int)($t['curbs'] ?? 0) === $new['curbs'] && trim((string)$t['notes']) === $new['notes']
            && (int)($t['calc_excluded'] ?? 0) === 0;
        if (!$same) {
            $engine->updateTrenchRow($woId, (int)$t['id'], $new, ['source_ref' => $ref, 'calc_excluded' => 0]);
            $res['trench_updated'][] = ['id' => (int)$t['id'], 'row' => (int)$p['row']];
            $changed++;
        }
    }
    foreach ($data['p5_boxes'] as $bxData) {
        $ref = $boxRef($bxData);
        $vals = [':layer' => (string)$bxData['street_layer'], ':soil' => (string)$bxData['soil_type'], ':type' => (string)$bxData['box_type'],
            ':w' => (float)$bxData['width_m'], ':l' => (float)$bxData['length_m'], ':pw' => (float)$bxData['paved_width'], ':pl' => (float)$bxData['paved_length'],
            ':notes' => 'مربع اللحام ص5 — ' . M074_SHORT . " (العمق {$bxData['depth_m']}، الإجمالي للشارع المصان {$bxData['paved_total']})"];
        if (abs(TrenchCalcEngine::boxDepth((string)$bxData['box_type']) - (float)$bxData['depth_m']) > 0.0001) {
            throw new RuntimeException("box {$bxData['row']}: type {$bxData['box_type']} depth ≠ p5 depth {$bxData['depth_m']} — STOP");
        }
        $cur = null;
        foreach ($boxesOf() as $bx) {
            if ((string)$bx['source_ref'] === $ref) {
                $cur = $bx;
            }
        }
        if ($cur === null) {
            $pdo->prepare('INSERT INTO wo_trench_boxes (work_order_id, street_layer, soil_type, box_type, width_m, length_m, paved_width, paved_length, source_ref, notes)
                VALUES (:wo, :layer, :soil, :type, :w, :l, :pw, :pl, :ref, :notes)')->execute([':wo' => $woId, ':ref' => $ref] + $vals);
            $res['boxes'][] = ['id' => (int)$pdo->lastInsertId(), 'row' => (int)$bxData['row'], 'op' => 'added'];
            $changed++;
        } elseif ((string)$cur['street_layer'] !== $vals[':layer'] || (string)$cur['soil_type'] !== $vals[':soil'] || (string)$cur['box_type'] !== $vals[':type']
            || abs((float)$cur['width_m'] - $vals[':w']) > 0.005 || abs((float)$cur['length_m'] - $vals[':l']) > 0.005
            || abs((float)$cur['paved_width'] - $vals[':pw']) > 0.005 || abs((float)$cur['paved_length'] - $vals[':pl']) > 0.005 || (string)$cur['notes'] !== $vals[':notes']) {
            $pdo->prepare('UPDATE wo_trench_boxes SET street_layer = :layer, soil_type = :soil, box_type = :type, width_m = :w, length_m = :l, paved_width = :pw,
                paved_length = :pl, notes = :notes WHERE id = :id AND work_order_id = :wo')->execute([':id' => (int)$cur['id'], ':wo' => $woId] + $vals);
            $res['boxes'][] = ['id' => (int)$cur['id'], 'row' => (int)$bxData['row'], 'op' => 'updated'];
            $changed++;
        }
    }

    // ---- 2. the lines the statement does not support: 3400 (unsourced milling), 3404 / 3405 (p6 = 0), the 7 lab lines (M-1)
    foreach ($linesOf() as $b) {
        $a = $archiveLines[(int)$b['id']] ?? null;
        if ($a === null) {
            continue;
        }
        $reason = $a['reason_text'] . ' (migration 074) — اتأرشف، مش اتمسح';
        $boqRepo->archiveItems($woId, [(int)$b['id']], $reason, null, M074);
        $res['archived'][] = ['id' => (int)$b['id'], 'code' => (string)$b['item_code'], 'qty' => (float)$b['quantity'], 'amount' => (float)$b['contractor_line_total'], 'reason' => $a['reason'] === 'M-1' ? 'M-1 مختبر بدون شهادة' : mb_substr($a['reason_text'], 0, 40)];
        $changed++;
    }

    // ---- 3. the engine, when its plan differs from the stored lines (p5 rows + box)
    if ($engine->boqSyncPlan($woId)['differs']) {
        $sync = $engine->calculateAndSyncBoq($woId, $adminId, M074);
        $res['engine'] = ['generated' => (int)$sync['generated'], 'archived' => count($sync['archived'] ?? []), 'kept' => array_map(static fn(array $k): string => (string)($k['item_code'] ?? ''), $sync['manual_kept'] ?? [])];
        $changed++;
    }

    // ---- 4. non-engine lines = p3: archive + new line when the quantity differs; 302020003 added
    $pricing = new PricingService($catalog);
    foreach ($p3 as $code => $l) {
        if ($l['engine']) {
            continue;
        }
        $code = (string)$code;
        $wq = (float)$l['quantity'];
        $cur = array_values(array_filter($linesOf(), static fn(array $b): bool => (string)$b['item_code'] === $code && !$isEngineLine($b)));
        if (count($cur) > 1) {
            throw new RuntimeException("{$code}: " . count($cur) . ' lines — STOP');
        }
        if ($cur === []) {
            $r = $pricing->resolveItemForOrder($code, $order);
            if ($r['catalog_id'] === null || abs((float)$r['contractor_price'] - (float)$l['contractor_rate']) >= 0.005 || abs((float)$r['consultant_price'] - (float)$l['consultant_rate']) >= 0.00005) {
                throw new RuntimeException("{$code}: the 2021 catalog price ≠ p3 rate " . $l['contractor_rate'] . ' / ' . $l['consultant_rate'] . ' — STOP');
            }
            $newId = $boqRepo->addItem($woId, [
                'contract_item_id' => (int)$r['catalog_id'], 'item_code' => $code, 'description' => (string)$r['description'], 'unit' => (string)$r['unit'],
                'quantity' => $wq, 'contractor_unit_price' => (float)$l['contractor_rate'], 'consultant_unit_price' => (float)$l['consultant_rate'],
                'source' => 'manual', 'confidence_tier' => 'A', 'verification_state' => 'auto_extracted', 'source_ref' => $sourceRefFor($code),
                'notes' => "[البيان الموقّع ص3 S/N {$l['sn']} = {$wq}؛ {$l['p56']} — migration 074]",
            ], $adminId);
            $res['added'][] = ['new' => $newId, 'code' => $code, 'qty' => $wq];
            $changed++;
            continue;
        }
        $b = $cur[0];
        if (abs((float)$b['quantity'] - $wq) < 0.0005) {
            continue;
        }
        $nq0 = static fn(float $v): string => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
        $boqRepo->archiveItems($woId, [(int)$b['id']], sprintf(M074_REASON_QTY, $nq0($wq), $nq0((float)$b['quantity'])), null, M074);
        $newId = $boqRepo->addItem($woId, [
            'contract_item_id' => $b['contract_item_id'] === null ? null : (int)$b['contract_item_id'], 'item_code' => $code,
            'description' => (string)$b['description'], 'unit' => (string)$b['unit'], 'quantity' => $wq,
            'contractor_unit_price' => $b['contractor_unit_price'], 'consultant_unit_price' => $b['consultant_unit_price'],
            'source' => (string)$b['source'], 'confidence_tier' => (string)$b['confidence_tier'], 'verification_state' => 'auto_extracted',
            // the old line's note described the old quantity (e.g. «صافي 13050», «= 57م»): never copied — it stays in the
            // archive row (row_json) of the old line; the new line's note is the statement's
            'source_ref' => $sourceRefFor($code), 'notes' => "[البيان الموقّع ص3 S/N {$l['sn']} = {$wq}؛ {$l['p56']} — migration 074]",
        ], $adminId);
        $boqRepo->inheritReview($woId, $newId, $b, "[الكمية من البيان الموقّع ص3 S/N {$l['sn']} = {$wq} بدل " . (float)$b['quantity'] . " — المراجعة موروثة من الصف #{$b['id']} (migration 074)]");
        $res['replaced'][] = ['old' => (int)$b['id'], 'new' => $newId, 'code' => $code, 'from' => (float)$b['quantity'], 'to' => $wq, 'old_notes' => (string)($b['notes'] ?? '')];
        $changed++;
    }

    // ---- 5. source_ref on every non-engine line; the citation in the notes of every engine line
    $rowsOfId = [];
    foreach ($engine->listTrenchRows($woId) as $t) {
        if (preg_match('/ p5 row (\d+)$/u', (string)$t['source_ref'], $m) === 1) {
            $rowsOfId[(int)$t['id']] = (int)$m[1];
        }
    }
    foreach ($linesOf() as $b) {
        $code = (string)$b['item_code'];
        if (!isset($p3[$code])) {
            continue;
        }
        if (!$isEngineLine($b)) {
            $ref = $sourceRefFor($code);
            if ((string)($b['source_ref'] ?? '') !== $ref) {
                $pdo->prepare('UPDATE wo_boq_items SET source_ref = :r WHERE id = :id AND work_order_id = :wo')->execute([':r' => $ref, ':id' => (int)$b['id'], ':wo' => $woId]);
                $res['refs'][] = ['id' => (int)$b['id'], 'code' => $code, 'from' => $b['source_ref'], 'to' => $ref];
                $changed++;
            }
            continue;
        }
        $from = json_decode((string)($b['derived_from'] ?? ''), true);
        $pRows = [];
        $box = false;
        foreach (array_keys(is_array($from['rows'] ?? null) ? $from['rows'] : []) as $tid) {
            if ((int)$tid < 0) {
                $box = true;
            } elseif (isset($rowsOfId[(int)$tid])) {
                $pRows[] = $rowsOfId[(int)$tid];
            }
        }
        sort($pRows);
        $marker = ' [المرجع: ' . M074_SHORT . ' ص3 S/N ' . $p3[$code]['sn'] . ($pRows !== [] ? '؛ ص5 صفوف ' . implode(',', $pRows) : '') . ($box ? '؛ ص5 مربع اللحام' : '') . ']';
        $notes = (string)($b['notes'] ?? '');
        if (!str_contains($notes, $marker)) {
            $room = max(0, 500 - mb_strlen($marker));
            $pdo->prepare('UPDATE wo_boq_items SET notes = :n WHERE id = :id AND work_order_id = :wo')
                ->execute([':n' => mb_substr($notes, 0, $room) . $marker, ':id' => (int)$b['id'], ':wo' => $woId]);
            $res['notes'][] = ['id' => (int)$b['id'], 'code' => $code, 'marker' => trim($marker)];
            $changed++;
        }
    }

    // ---- 6. totals / rules / audit only when something was written; then the gates
    if ($changed > 0) {
        $boqRepo->recalculateTotals($woId);
        (new RulesEngine($pdo))->evaluate($woId);
    }
    $after = $totalsAll();
    $cmp1 = $compare($linesOf());
    $moved = [];
    foreach ($after as $id => $tt) {
        if ($id !== $woId && ($before[$id] ?? null) !== $tt) {
            $moved[] = $id . ': ' . json_encode($before[$id] ?? null) . ' → ' . json_encode($tt);
        }
    }
    $gateFail = [];
    if ($after[$woId] !== M074_TARGET) {
        $gateFail[] = '#173 = ' . json_encode($after[$woId]) . ' ≠ ' . json_encode(M074_TARGET);
    }
    if ($cmp1['diff'] !== [] || $cmp1['not_in_p3'] !== [] || $cmp1['excluded'] !== [] || $cmp1['rate'] !== []) {
        $gateFail[] = '#173 lines ≠ p3: ' . json_encode($cmp1, JSON_UNESCAPED_UNICODE);
    }
    if ($moved !== []) {
        $gateFail[] = 'other orders moved: ' . implode(' | ', $moved);
    }
    if ($gateFail !== []) {
        throw new DomainException(implode(' ; ', $gateFail));
    }
    if ($changed > 0) {
        $audit->log($woId, M074_EVENT, $adminId, 'admin', ['totals' => $before[$woId]],
            ['totals' => $after[$woId], 'trench_archived' => array_column($res['trench_archived'], 'id'), 'trench_added' => array_column($res['trench_added'], 'id'),
             'boxes' => $res['boxes'], 'archived' => $res['archived'], 'engine' => $res['engine'], 'replaced' => $res['replaced'], 'added' => $res['added'],
             'source_refs' => count($res['refs']), 'engine_notes' => count($res['notes'])],
            'migration 074: أمر 173 = ' . M074_SHORT . ' (ص3 البيان، ص5–6 حساب الكميات) — المختبر بدون شهادة اتأرشف (M-1)، الاختبارات 6 / 6 (M-3)، الكابل 13,262 / 27 / 7 من البيان (M-2)');
    }
    $finalLines = $linesOf();
    $finalTrench = $engine->listTrenchRows($woId);
    $finalBoxes = $boxesOf();
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 074 GATE FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(4);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 074 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

// ---------------------------------------------------------------------------------------------------------------- report
$seconds = round(microtime(true) - $t0, 1);
$state = $changed === 0 ? 'already' : 'before';
$n2 = static fn(float $v): string => number_format($v, 2);
$nq = static fn(float $v): string => rtrim(rtrim(number_format($v, 3, '.', ','), '0'), '.');
$p3Table = static function (array $lines) use ($p3, $n2, $nq, $isEngineLine): array {
    $by = [];
    foreach ($lines as $b) {
        $by[(string)$b['item_code']][] = $b;
    }
    $L = [];
    $L[] = '| S/N | البند | ص3 كمية | ص3 سعر | ص3 قيمة | ص3 استشاري | النظام كمية | النظام سعر | النظام قيمة | النظام استشاري | الفرق | source_ref |';
    $L[] = '|---|---|---|---|---|---|---|---|---|---|---|---|';
    $sum = [0.0, 0.0, 0.0, 0.0];
    foreach ($p3 as $code => $l) {
        $rows = $by[$code] ?? [];
        $q = array_sum(array_map(static fn(array $b): float => (float)$b['quantity'], $rows));
        $c = round(array_sum(array_map(static fn(array $b): float => (float)$b['contractor_line_total'], $rows)), 2);
        $s = round(array_sum(array_map(static fn(array $b): float => (float)$b['consultant_line_total'], $rows)), 2);
        $rate = $rows === [] ? '—' : $n2((float)$rows[0]['contractor_unit_price']);
        $ref = $rows === [] ? 'مفيش سطر'
            : ($isEngineLine($rows[0]) ? (string)$rows[0]['source_ref'] . ' ← صفوف الحفر owner_doc ص5' . (preg_match('/؛ ص5 صفوف ([\d,]+)/u', (string)$rows[0]['notes'], $m) === 1 ? ' ' . $m[1] : '')
                . (str_contains((string)$rows[0]['notes'], '؛ ص5 مربع اللحام') ? ' + مربع اللحام' : '') . ' + ص3 S/N ' . $l['sn']
            : (string)$rows[0]['source_ref']);
        $d = round($c - (float)$l['contractor_amount'], 2);
        $ds = round($s - (float)$l['consultant_amount'], 2);
        $sum[0] += (float)$l['contractor_amount'];
        $sum[1] += $c;
        $sum[2] += (float)$l['consultant_amount'];
        $sum[3] += $s;
        $L[] = "| {$l['sn']} | {$code} | " . $nq((float)$l['quantity']) . ' | ' . $n2((float)$l['contractor_rate']) . ' | ' . $n2((float)$l['contractor_amount']) . ' | ' . $n2((float)$l['consultant_amount'])
            . ' | ' . ($rows === [] ? '—' : $nq($q)) . " | {$rate} | " . $n2($c) . ' | ' . $n2($s) . ' | ' . $n2($d) . ($ds != 0.0 ? ' / استشاري ' . $n2($ds) : '')
            . ' | ' . str_replace('|', '/', $ref) . ' |';
    }
    $L[] = '| | **الإجمالي** | | | **' . $n2($sum[0]) . '** | **' . $n2($sum[2]) . '** | | | **' . $n2($sum[1]) . '** | **' . $n2($sum[3]) . '** | **' . $n2(round($sum[1] - $sum[0], 2)) . ' / ' . $n2(round($sum[3] - $sum[2], 2)) . '** | |';
    $extra = array_values(array_diff(array_keys($by), array_keys($p3)));
    return [$L, $extra, $sum];
};
[$tbl, $extra, $sums] = $p3Table($finalLines);

$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration074', $dbName, $dryRun);
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 074 — أمر 173 (252107706) = بيان الأعمال المنفذة الموقّع (الدفعة 19)';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث — state={$state} changed={$changed}.";
    $L[] = '- المصدر: `' . $data['document_path'] . '` (ص3 البيان الموقّع، ص5–6 حساب الكميات)؛ ' . $data['owner'] . '. القيم: `database/migrations/data/074_order173_signed_statement.json`. جدول المنسّق: `docs/order173_signed_target_2026-12-10.md`.';
    $L[] = '- جدول wo_trench_boxes (مربع اللحام): ' . ($schemaCreated ? ($dryRun ? 'مش موجود — اتعمل TEMPORARY للـ dry-run بس' : 'اتعمل') : 'موجود') . '.';
    $L[] = '';
    $L[] = '| البند | القيمة |';
    $L[] = '|---|---|';
    $L[] = '| #173 المقاول قبل ← بعد | ' . $n2($before[$woId][0]) . ' ← ' . $n2($after[$woId][0]) . ' (' . $n2(round($after[$woId][0] - $before[$woId][0], 2)) . ') |';
    $L[] = '| #173 الاستشاري قبل ← بعد | ' . $n2($before[$woId][1]) . ' ← ' . $n2($after[$woId][1]) . ' (' . $n2(round($after[$woId][1] - $before[$woId][1], 2)) . ') |';
    $L[] = '| بوابة #173 | ' . $n2(M074_TARGET[0]) . ' / ' . $n2(M074_TARGET[1]) . ' — نجحت |';
    foreach (M074_WATCH as $wid => $wn) {
        $L[] = "| #{$wid} ({$wn}) | " . (isset($after[$wid]) ? $n2($after[$wid][0]) . ' / ' . $n2($after[$wid][1]) . ' (ما اتغيرش)' : 'مش موجود') . ' |';
    }
    $L[] = '| أوامر اتغيرت | ' . ($changed > 0 ? '1 (#173)' : '0') . '؛ باقي الأوامر (' . (count($after) - 1) . ') ما اتغيرتش |';
    $L[] = '| صفوف كروكي اتأرشفت | ' . count($res['trench_archived']) . ' |';
    $L[] = '| صفوف ص5 اتضافت / اتحدّثت | ' . count($res['trench_added']) . ' / ' . count($res['trench_updated']) . ' |';
    $L[] = '| مربع اللحام | ' . count($res['boxes']) . ' |';
    $L[] = '| سطور اتأرشفت (3400 + ص6 = 0 + المختبر M-1) | ' . count($res['archived']) . ' |';
    $L[] = '| المحرك (calculateAndSyncBoq) | ' . ($res['engine'] === null ? 'ما اشتغلش (الخطة = المخزّن)' : 'اتولّد ' . $res['engine']['generated'] . '، اتأرشف ' . $res['engine']['archived'] . ($res['engine']['kept'] !== [] ? '، محفوظ ' . implode('، ', $res['engine']['kept']) : '')) . ' |';
    $L[] = '| سطور اتبدلت (ص3) / اتضافت | ' . count($res['replaced']) . ' / ' . count($res['added']) . ' |';
    $L[] = '| source_ref اتكتب | ' . count($res['refs']) . ' |';
    $L[] = '| مرجع في ملاحظات سطور المحرك | ' . count($res['notes']) . ' |';
    foreach ([['trench_archived', 'صفوف الكروكي اللي اتأرشفت'], ['trench_added', 'صفوف ص5 اللي اتضافت'], ['boxes', 'مربع اللحام'], ['archived', 'سطور اتأرشفت'], ['replaced', 'سطور اتبدلت (أرشفة + سطر جديد)'], ['added', 'سطور اتضافت']] as [$k, $title]) {
        if ($res[$k] !== []) {
            $L[] = '';
            $L[] = "## {$title}";
            $L[] = '';
            foreach ($res[$k] as $x) {
                $L[] = '- ' . json_encode($x, JSON_UNESCAPED_UNICODE);
            }
        }
    }
    $L[] = '';
    $L[] = '## أمر 173 بعد 074 مقابل ص3 (سطر بسطر)';
    $L[] = '';
    array_push($L, ...$tbl);
    $L[] = '';
    $L[] = '- سطور في النظام مش في ص3: ' . ($extra === [] ? 'مفيش' : implode('، ', $extra)) . '.';
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}
if (!$dryRun && ($state === 'before' || !is_file($reportDir . '/order173_vs_signed_statement.md'))) {
    $R = [];
    $R[] = '# أمر 173 (252107706) مقابل بيان الأعمال المنفذة الموقّع — سطر بسطر (بعد migration 074)';
    $R[] = '';
    $R[] = '- الملف: `' . $data['document_path'] . '` — ص3 البيان الموقّع (18 سطر، موقّع ومختوم من المقاول والاستشاري)، ص5–6 حساب الكميات (جدول المقاطع، مربع اللحام، الاشتقاق).';
    $R[] = '- ' . $data['owner'] . '. القاعدة: `' . $dbName . '`، ' . date('Y-m-d H:i') . '.';
    $R[] = '- سطور المحرك (301… / 306…): الـ source_ref بتاعها هو علامة المحرك (هويته في المزامنة)، والمرجع في صفوف الحفر (`owner_doc:… p5 row N`) ومربع اللحام (`owner_doc:… p5 box 1`، جدول wo_trench_boxes) اللي الكمية اتحسبت منهم، ومكتوب كمان في ملاحظات السطر.';
    $R[] = '- الاستشاري: البيان فيه عمود استشاري (12% من سعر المقاول = أسعار استشاري 2021 في الكتالوج) — Σ = ' . $n2($sums[2]) . '.';
    $R[] = '';
    array_push($R, ...$tbl);
    $R[] = '';
    $R[] = '- النظام بعد 074: ' . $n2($sums[1]) . ' / ' . $n2($sums[3]) . ' — البوابة ' . $n2(M074_TARGET[0]) . ' / ' . $n2(M074_TARGET[1]) . '.';
    $R[] = '- سطور في النظام مش في البيان: ' . ($extra === [] ? 'مفيش' : implode('، ', $extra)) . '.';
    $R[] = '';
    $R[] = '## صفوف الحفر (ص5) ومربع اللحام بعد 074';
    $R[] = '';
    $R[] = '| id | الطبقة | التربة | MV | الطول | المصان | فرّادة | بلاط | source_ref |';
    $R[] = '|---|---|---|---|---|---|---|---|---|';
    foreach ($finalTrench as $t) {
        $R[] = "| {$t['id']} | {$t['street_layer']} | {$t['soil_type']} | {$t['mv_cables']} | " . $nq((float)$t['length_m']) . ' | ' . $nq((float)$t['protected_width']) . ' | ' . ((int)$t['use_paver'] === 1 ? 'نعم' : '') . ' | '
            . ((float)$t['tile_width'] > 0 ? $nq((float)$t['tile_width']) . ' ' . $t['tile_type'] : '') . ' | ' . $t['source_ref'] . ' |';
    }
    foreach ($finalBoxes as $bx) {
        $R[] = "| box {$bx['id']} | {$bx['street_layer']} | {$bx['soil_type']} | {$bx['box_type']} (عمق " . TrenchCalcEngine::boxDepth((string)$bx['box_type']) . ') | ' . $nq((float)$bx['width_m']) . ' × ' . $nq((float)$bx['length_m'])
            . ' | ' . $nq((float)$bx['paved_width']) . ' × ' . $nq((float)$bx['paved_length']) . ' | | | ' . $bx['source_ref'] . ' |';
    }
    $R[] = '';
    $R[] = '## السطور اللي اتأرشفت (مش اتمسحت)';
    $R[] = '';
    foreach ($res['archived'] as $x) {
        $R[] = "- #{$x['id']} {$x['code']} × " . $nq($x['qty']) . ' = ' . $n2($x['amount']) . " — {$x['reason']}";
    }
    foreach ($res['replaced'] as $x) {
        $R[] = "- #{$x['old']} {$x['code']} × " . $nq($x['from']) . " ← سطر جديد #{$x['new']} × " . $nq($x['to']) . ' (ص3)';
    }
    $R[] = '- صفوف الكروكي ' . implode('، ', array_map(static fn(array $x): string => '#' . $x['id'], $res['trench_archived'])) . ' اتأرشفت (wo_trench_rows archive) وسطور المحرك القديمة اتأرشفت بالمحرك نفسه.';
    $R[] = '';
    $R[] = '## قرارات المنسّق المطبّقة';
    $R[] = '';
    $R[] = '- M-1: سطور المختبر السبعة (9,101.00 / 0) اتأرشفت — «' . $data['lab_reason'] . '».';
    $R[] = '- M-2: الكابل / الوصلات / النهايات = 13,262 / 27 / 7 من البيان (ص3) والمخطط وقائمة المواد (ص4)؛ صرف المستودع (13,050 / 20 / 5) بيفضل في أعمدة المواد بس.';
    $R[] = '- M-3: الاختبارات 6 / 6 من ص3 (زي أمر 74).';
    file_put_contents($reportDir . '/order173_vs_signed_statement.md', implode("\n", $R) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 074 on DB={$dbName}: state={$state} changed={$changed} changed_orders=" . ($changed > 0 ? 1 : 0)
    . ' schema=' . ($schemaCreated ? ($dryRun ? 'temporary' : 'created') : 'present')
    . ' trench_archived=' . count($res['trench_archived']) . ' trench_added=' . count($res['trench_added']) . ' trench_updated=' . count($res['trench_updated'])
    . ' boxes=' . count($res['boxes']) . ' archived=' . count($res['archived']) . ' replaced=' . count($res['replaced']) . ' added=' . count($res['added'])
    . ' engine=' . ($res['engine'] === null ? 'no' : 'yes') . ' source_refs=' . count($res['refs']) . ' engine_notes=' . count($res['notes'])
    . ' total_before=' . number_format($before[$woId][0], 2, '.', '') . ' total_after=' . number_format($after[$woId][0], 2, '.', '')
    . ' consultant_before=' . number_format($before[$woId][1], 2, '.', '') . ' consultant_after=' . number_format($after[$woId][1], 2, '.', '') . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
