<?php
declare(strict_types=1);

/**
 * MI PRO Migration 081 — order #4 (252042997, type 441, contract 2021) = the submitted statement (batch 26).
 *
 * Source (owner 2026-12-10 «أيوه، يمشي عليه», relayed by the coordinator): OneDrive\Alsahly\مساحة العمل HORUS\pdf المعاملات
 * للتسليم\«252042997 اخر تعديل لمخطط الرياض.pdf» (5 pages): p1 «حساب كميات العقد الموحد 2021» (the segments table — 10 rows
 * — and «ابعاد مربع اللحام», two joint boxes), p3 «بيان الأعمال المنفذة» (34 lines, 6,227,311.80 / 745,545.10), p4 the
 * materials list. The lab certificate is in the package «441 252042997 02.pdf» p28. The values, read from the pages, are in
 * database/migrations/data/081_order4_submitted_statement.json; the line-by-line exam with the source of every line and the
 * categories A / B / C / D is docs/order4_exam_vs_submitted_p3_2026-12-10.md.
 *
 * The owner's decision: #4 = p3 WITHOUT the 7 D lines (no document: 311000016 ×8, 311000018 ×8, 304040111 ×14,
 * 304040106 ×10, 304040101 ×66, 606000006 ×4, 304040107 ×4 = 53,720.00 / 6,446.40); the joints 23 straight on 305020102 +
 * 1 transition on 305020201 (p4 S/N 3 / S/N 8); the lengths of the statement (p1). Target = 6,173,404.77 / 739,076.25
 * (docs/order4_exam_vs_submitted_p3_2026-12-10.md:99).
 *
 * Steps, on #4 ONLY:
 *  0. Refused (nothing written) when #4 is approved / versioned / certified, is not on the 2021 contract, has a line out of
 *     the totals, a line that is neither one this migration archives / replaces nor a line of the target, a trench row
 *     that is not a p1 row, or a joint box that is not a p1 box.
 *  1. The 10 p1 segments added with source_ref «owner_doc:<file> p1 row N» (street class known = owner_doc) and p1's two
 *     joint boxes (earth HT 0.8 × 2 × 8, main / sub HT 0.8 × 2 × 6) with «owner_doc:<file> p1 box N» (addTrenchBox, b21).
 *  2. Archived with their reason (wo_boq_items_archive, never deleted): the calc_excel lines 5 / 8 / 9 / 11 / 12 (the engine
 *     replaces them from the p1 rows), line 10 (306010004 × 44,155.8, the Q-05 answer's row — the engine's R-07 = 57,336
 *     replaces it), 6 (301010101 × 1) and 7 (301010204 × 1) (not on p3).
 *  3. The Q-05 answer (wo_site_answers #235) 44,155.8 → 57,336, its old row archived first (wo_site_answers_archive) with
 *     the reason. No row is owned by the answer any more: 011's re-run guard finds a 306010004 row of the answer's quantity.
 *  4. The engine (calculateAndSyncBoq, migration '081') from the p1 rows + boxes: 301010201 567.7, 301010202 12, 301010203
 *     14.5, 301010213 7,670.5, 301010214 134, 301010215 2, 301010301 12.8, 301010304 9.6, 301010308 400.2, 306010001
 *     3,162.4, 306010004 57,336, 306020003 3.48, 306020012 0.4 — never hand-set.
 *  5. Non-engine lines = p3 (D left out): 304010202 6,136 → 8,919 and 305020102 8 → 23 (old line archived, a new line with
 *     the same prices, review inherited); added (catalog 2021 = the p3 rate): 302010002 90, 302020002 77, 305020201 1,
 *     305020402 14, the 6 lab lines from the certificate (70 / 10 / 10 / 10 / 10 / 3), 308020101 2, 309020101 2,
 *     310020001 2.
 *  6. A source_ref on every non-engine line (owner_doc / owner_decision); an engine line keeps the engine's source_ref (its
 *     identity) and carries the citation in its notes («[المرجع: … ص3 S/N k؛ ص1 صفوف …]»).
 *  7. Only when something was written: totals, rules, one audit data.migration_081.
 * Gates (else everything is rolled back, exit 4): #4 = 6,173,404.77 / 739,076.25 EXACTLY, the line sum = the header, every
 * line = the target table (quantity, both rates), every other order's totals unchanged (#74 2,505,189.26 / 298,943.31,
 * #173 3,347,334.05 / 401,680.08, #172 1,151,528.74 / 77,084.86, #16 700,208.40 / 84,025.00 listed).
 *
 * Idempotent: a second run finds every row / box / line / answer as the statement gives it: changed=0, nothing written.
 * --dry-run (default; it wins over --apply when both are given) applies, measures and rolls back; --apply commits.
 * Writes docs/reports/migration081_<db>_<dryrun|apply>.md and, on an apply that changed something,
 * docs/reports/order4_submitted_statement.md (line by line vs p3).
 * Usage: php database/migrations/081_order4_submitted_statement.php [--dry-run|--apply]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\PricingService;
use MiPro\RowArchive;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;

$argvList = $argv ?? [];
$dryRun = in_array('--dry-run', $argvList, true) || !in_array('--apply', $argvList, true);
$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dbName = (string)$config['db']['name'];

const M081 = '081';
const M081_EVENT = 'data.migration_081';
const M081_WO = '252042997';
/** Target of #4 after 081 (docs/order4_exam_vs_submitted_p3_2026-12-10.md:99): p3 − D − the transition joint at 638 / 76.56. */
const M081_TARGET = [6173404.77, 739076.25];
/** Orders whose totals are named in the report and must not move (all other orders are checked too: unchanged). */
const M081_WATCH = [74 => [2505189.26, 298943.31], 173 => [3347334.05, 401680.08], 172 => [1151528.74, 77084.86], 16 => [700208.40, 84025.00]];
const M081_SHORT = 'البيان المقدَّم 252042997';
const M081_REASON_QTY = 'البيان المقدَّم ص3 S/N %s: الكمية %s بدل %s (migration 081، قرار المالك 2026-12-10) — السطر القديم اتأرشف';

$dataFile = __DIR__ . '/data/081_order4_submitted_statement.json';
$data = json_decode((string)file_get_contents($dataFile), true);
if (!is_array($data) || count($data['p1_rows'] ?? []) !== 10 || count($data['p1_boxes'] ?? []) !== 2 || count($data['p3_lines'] ?? []) !== 34) {
    fwrite(STDERR, "Data file {$dataFile} missing or not 10 p1 rows / 2 boxes / 34 p3 lines.\n");
    exit(1);
}
foreach (['work_orders', 'wo_boq_items', 'wo_boq_items_archive', 'wo_trench_rows', 'wo_trench_boxes', 'wo_site_answers', 'wo_site_answers_archive', 'audit_events', 'wo_versions', 'wo_financial_lifecycle', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the earlier migrations first (074 wo_trench_boxes, 024 wo_site_answers_archive).\n");
        exit(1);
    }
}

$doc = (string)$data['document'];
$p3 = [];
foreach ($data['p3_lines'] as $l) {
    $p3[(string)$l['item_code']] = $l;
}
/**
 * The lines #4 must hold after 081 (p3 without D; S/N 13 split 23 + 1 by the owner): item code => [sn, qty, engine, ref,
 * source text, p3 rates (null = the 2021 catalog, the transition joint)].
 */
$target = [];
$dLines = [];
foreach ($data['p3_lines'] as $l) {
    if ($l['category'] === 'D') {
        $dLines[(string)$l['item_code']] = $l;
        continue;
    }
    $parts = $l['system'] ?? [['item_code' => $l['item_code'], 'quantity' => $l['quantity'], 'source' => $l['source']] + (isset($l['ref']) ? ['ref' => $l['ref']] : [])];
    foreach ($parts as $p) {
        $same = (string)$p['item_code'] === (string)$l['item_code'];
        $target[(string)$p['item_code']] = ['sn' => (int)$l['sn'], 'qty' => (float)$p['quantity'], 'engine' => (bool)$l['engine'], 'ref' => (string)($p['ref'] ?? ''),
            'source' => (string)$p['source'], 'category' => (string)$l['category'],
            'rate' => $same ? (float)$l['contractor_rate'] : null, 'crate' => $same ? (float)$l['consultant_rate'] : null];
    }
}
if (count($target) !== 28 || count($dLines) !== 7) {
    fwrite(STDERR, 'Data file: ' . count($target) . ' target lines / ' . count($dLines) . " D lines, expected 28 / 7.\n");
    exit(1);
}
$archiveLines = [];
foreach ($data['archive_lines'] as $id => $a) {
    $archiveLines[(int)$id] = $a;
}
$replaceLines = [];
foreach ($data['replace_lines'] as $id => $a) {
    $replaceLines[(int)$id] = $a;
}
$q05 = $data['q05'];
$rowRef = static fn(array $p): string => 'owner_doc:' . $doc . ' p1 row ' . $p['row'];
$boxRef = static fn(array $b): string => 'owner_doc:' . $doc . ' p1 box ' . $b['row'];
$isEngineLine = static fn(array $b): bool => (string)$b['source'] === 'rules' && str_starts_with((string)($b['source_ref'] ?? ''), TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF);

$t0 = microtime(true);
$boqRepo = new BoqRepository($pdo);
$catalog = new CatalogRepository($pdo);
$engine = new TrenchCalcEngine($pdo, $catalog, $boqRepo);
$audit = new AuditLogger($pdo);
$archiver = new RowArchive($pdo);
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);

$ordStmt = $pdo->prepare("SELECT wo.*, (wo.status = 'approved' OR EXISTS (SELECT 1 FROM wo_versions v WHERE v.work_order_id = wo.id)
    OR EXISTS (SELECT 1 FROM wo_financial_lifecycle f WHERE f.work_order_id = wo.id AND f.collection_status <> 'pending')) AS locked
    FROM work_orders wo WHERE wo.wo_number = :n AND wo.deleted_at IS NULL AND wo.operational_stage <> 'olap_header' ORDER BY wo.id");
$ordStmt->execute([':n' => M081_WO]);
$orders = $ordStmt->fetchAll(PDO::FETCH_ASSOC);
if (count($orders) !== 1 || (int)$orders[0]['id'] !== (int)$data['order_id']) {
    fwrite(STDERR, 'REFUSED MIGRATION 081: order ' . M081_WO . ' is not exactly one order with id ' . $data['order_id'] . " — nothing written.\n");
    exit(1);
}
$woId = (int)$orders[0]['id'];
$order = $orders[0];
if ((int)$order['locked'] === 1) {
    fwrite(STDERR, "REFUSED MIGRATION 081: order #{$woId} is approved / versioned / certified — nothing written.\n");
    exit(1);
}
if (CatalogRepository::detectPriceYear($order) !== 2021) {
    fwrite(STDERR, "REFUSED MIGRATION 081: order #{$woId} is not on the 2021 contract (p1 «حساب كميات العقد الموحد 2021») — nothing written.\n");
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
$answerOf = static function () use ($pdo, $woId, $q05): ?array {
    $st = $pdo->prepare('SELECT * FROM wo_site_answers WHERE id = :id AND work_order_id = :wo AND question_key = :q');
    $st->execute([':id' => (int)$q05['answer_id'], ':wo' => $woId, ':q' => (string)$q05['question_key']]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
};
/** Lines of #4 compared with the target: the codes that differ, the lines out of the target, the excluded lines. */
$compare = static function (array $lines) use ($target): array {
    $by = [];
    $notInTarget = [];
    $excluded = [];
    foreach ($lines as $b) {
        $code = (string)$b['item_code'];
        if (CalculationEngine::isExcludedFromTotal($b)) {
            $excluded[] = (int)$b['id'];
            continue;
        }
        if (!isset($target[$code])) {
            $notInTarget[] = (int)$b['id'];
            continue;
        }
        $by[$code][] = $b;
    }
    $diff = [];
    $rateDiff = [];
    foreach ($target as $code => $t) {
        $rows = $by[$code] ?? [];
        $q = array_sum(array_map(static fn(array $b): float => (float)$b['quantity'], $rows));
        foreach ($rows as $b) {
            if ($t['rate'] !== null && (abs((float)$b['contractor_unit_price'] - $t['rate']) >= 0.005 || abs((float)$b['consultant_unit_price'] - $t['crate']) >= 0.00005)) {
                $rateDiff[(string)$code] = [(float)$b['contractor_unit_price'], (float)$b['consultant_unit_price']];
            }
        }
        if (count($rows) !== 1 || abs($q - $t['qty']) > 0.0005) {
            $diff[(string)$code] = ['qty' => $q, 'want' => $t['qty'], 'lines' => count($rows)];
        }
    }
    return ['diff' => $diff, 'rate' => $rateDiff, 'not_in_target' => $notInTarget, 'excluded' => $excluded];
};
$nq0 = static fn(float $v): string => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');

$res = ['trench_added' => [], 'trench_updated' => [], 'boxes' => [], 'archived' => [], 'answer' => null, 'engine' => null, 'replaced' => [], 'added' => [], 'refs' => [], 'notes' => []];
$changed = 0;
$before = $totalsAll();
$linesBefore = $linesOf();
$answerBefore = $answerOf();
$pdo->beginTransaction();
try {
    $pdo->prepare('SELECT id FROM work_orders WHERE id = :id FOR UPDATE')->execute([':id' => $woId]);
    // ---- 0. preconditions: every line is one this migration archives / replaces or a line of the target; nothing excluded
    $cmp0 = $compare($linesOf());
    $unexpected = array_values(array_diff($cmp0['not_in_target'], array_keys($archiveLines)));
    if ($unexpected !== [] || $cmp0['excluded'] !== []) {
        $pdo->rollBack();
        fwrite(STDERR, 'REFUSED MIGRATION 081 (STOP — nothing written): #4 has lines out of the statement that are not the expected ones, or an excluded line: '
            . json_encode(['not_in_target' => $unexpected, 'excluded' => $cmp0['excluded']], JSON_UNESCAPED_UNICODE) . "\n");
        exit(1);
    }
    foreach ($linesOf() as $b) {
        $a = $archiveLines[(int)$b['id']] ?? $replaceLines[(int)$b['id']] ?? null;
        if ($a !== null && ((string)$b['item_code'] !== (string)$a['item_code'] || abs((float)$b['quantity'] - (float)$a['quantity']) > 0.0005)) {
            throw new RuntimeException("line {$b['id']} is {$b['item_code']} × {$b['quantity']}, the data file expects {$a['item_code']} × {$a['quantity']} — STOP");
        }
    }
    $ownerRefs = array_map($rowRef, $data['p1_rows']);
    foreach ($engine->listTrenchRows($woId) as $t) {
        if (!in_array((string)($t['source_ref'] ?? ''), $ownerRefs, true)) {
            throw new RuntimeException("trench row {$t['id']} is not a p1 row of the statement — STOP");
        }
    }
    foreach ($boxesOf() as $bx) {
        if (!in_array((string)($bx['source_ref'] ?? ''), array_map($boxRef, $data['p1_boxes']), true)) {
            throw new RuntimeException("joint box {$bx['id']} is not a p1 box — STOP");
        }
    }
    $ans0 = $answerOf();
    if ($ans0 === null || (string)$ans0['answer'] !== 'yes' || (string)$ans0['item_code'] !== (string)$q05['item_code']
        || (abs((float)$ans0['quantity'] - (float)$q05['from']) > 0.0005 && abs((float)$ans0['quantity'] - (float)$q05['to']) > 0.0005)) {
        throw new RuntimeException('the Q-05 answer #' . $q05['answer_id'] . ' is not «yes» ' . $q05['item_code'] . ' × ' . $q05['from'] . ' / ' . $q05['to'] . ' (' . json_encode($ans0, JSON_UNESCAPED_UNICODE) . ') — STOP');
    }

    // ---- 1. the 10 p1 segments (owner_doc) and p1's two joint boxes
    $byRef = [];
    foreach ($engine->listTrenchRows($woId) as $t) {
        $byRef[(string)$t['source_ref']] = $t;
    }
    foreach ($data['p1_rows'] as $p) {
        $new = ['street_layer' => (string)$p['street_layer'], 'soil_type' => (string)$p['soil_type'], 'lv_cables' => (int)$p['lv_cables'],
            'mv_cables' => (int)$p['mv_cables'], 'length_m' => (float)$p['length_m'], 'protected_width' => (float)$p['protected_width'],
            'use_paver' => (int)$p['use_paver'], 'tile_width' => (float)$p['tile_width'], 'tile_type' => (string)$p['tile_type'],
            'curbs' => (int)$p['curbs'], 'notes' => "صف #{$p['row']} من جدول المقاطع ص1 — " . M081_SHORT . ' (قرار المالك 2026-12-10)'];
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
    foreach ($data['p1_boxes'] as $bxData) {
        // through the engine's own box writers (b21: normalizeBox = the official street / soil lists, HT / LT, a source)
        $ref = $boxRef($bxData);
        $vals = ['street_layer' => (string)$bxData['street_layer'], 'soil_type' => (string)$bxData['soil_type'], 'box_type' => (string)$bxData['box_type'],
            'width_m' => (string)$bxData['width_m'], 'length_m' => (string)$bxData['length_m'], 'paved_width' => (string)$bxData['paved_width'],
            'paved_length' => (string)$bxData['paved_length'], 'source_ref' => $ref,
            'notes' => "مربع اللحام ص1 صف {$bxData['row']} — " . M081_SHORT . " (العمق {$bxData['depth_m']}، الإجمالي للشارع المصان {$bxData['paved_total']})"];
        if (abs(TrenchCalcEngine::boxDepth((string)$bxData['box_type']) - (float)$bxData['depth_m']) > 0.0001) {
            throw new RuntimeException("box {$bxData['row']}: type {$bxData['box_type']} depth ≠ p1 depth {$bxData['depth_m']} — STOP");
        }
        $cur = null;
        foreach ($boxesOf() as $bx) {
            if ((string)$bx['source_ref'] === $ref) {
                $cur = $bx;
            }
        }
        if ($cur === null) {
            $res['boxes'][] = ['id' => $engine->addTrenchBox($woId, $vals), 'row' => (int)$bxData['row'], 'op' => 'added'];
            $changed++;
        } elseif (($upd = $engine->updateTrenchBox($woId, (int)$cur['id'], $vals))['after'] !== []) {
            $res['boxes'][] = ['id' => (int)$cur['id'], 'row' => (int)$bxData['row'], 'op' => 'updated', 'fields' => array_keys($upd['after'])];
            $changed++;
        }
    }

    // ---- 2. the lines the statement replaces through the engine (calc_excel 5 / 8 / 9 / 11 / 12, the Q-05 row 10) or does
    //         not have (6 / 7): archived with their reason, before the engine
    foreach ($linesOf() as $b) {
        $a = $archiveLines[(int)$b['id']] ?? null;
        if ($a === null) {
            continue;
        }
        $boqRepo->archiveItems($woId, [(int)$b['id']], $a['reason'] . ' (migration 081، قرار المالك 2026-12-10) — اتأرشف، مش اتمسح', null, M081);
        $res['archived'][] = ['id' => (int)$b['id'], 'code' => (string)$b['item_code'], 'qty' => (float)$b['quantity'], 'amount' => (float)$b['contractor_line_total'],
            'cons' => (float)$b['consultant_line_total'], 'source' => (string)$b['source'], 'reason' => (string)$a['reason']];
        $changed++;
    }

    // ---- 3. the Q-05 answer = the statement's 57,336 (its old value archived first)
    $ans = $answerOf();
    if (abs((float)$ans['quantity'] - (float)$q05['to']) > 0.0005) {
        $archiver->archive('wo_site_answers', (int)$ans['id'], $woId, 'إجابة Q-05 = ' . $nq0((float)$ans['quantity']) . ' اتغيرت لـ ' . $nq0((float)$q05['to']) . ': ' . $q05['reason'], null, M081);
        $pdo->prepare('UPDATE wo_site_answers SET quantity = :q WHERE id = :id AND work_order_id = :wo')->execute([':q' => (float)$q05['to'], ':id' => (int)$ans['id'], ':wo' => $woId]);
        $res['answer'] = ['id' => (int)$ans['id'], 'q' => (string)$ans['question_key'], 'from' => (float)$ans['quantity'], 'to' => (float)$q05['to']];
        $changed++;
    }

    // ---- 4. the engine, when its plan differs from the stored lines (p1 rows + boxes)
    if ($engine->boqSyncPlan($woId)['differs']) {
        $sync = $engine->calculateAndSyncBoq($woId, $adminId, M081);
        $res['engine'] = ['generated' => (int)$sync['generated'], 'archived' => count($sync['archived'] ?? []), 'kept' => array_map(static fn(array $k): string => (string)($k['item_code'] ?? ''), $sync['manual_kept'] ?? [])];
        $changed++;
    }

    // ---- 5. non-engine lines = the target: archive + new line when the quantity differs; the missing ones added
    $pricing = new PricingService($catalog);
    foreach ($target as $code => $t) {
        if ($t['engine']) {
            continue;
        }
        $code = (string)$code;
        $wq = $t['qty'];
        $note = '[' . M081_SHORT . ' ص3 S/N ' . $t['sn'] . ' = ' . $nq0($wq) . '؛ ' . $t['source'] . ' — migration 081]';
        $cur = array_values(array_filter($linesOf(), static fn(array $b): bool => (string)$b['item_code'] === $code && !$isEngineLine($b)));
        if (count($cur) > 1) {
            throw new RuntimeException("{$code}: " . count($cur) . ' lines — STOP');
        }
        if ($cur === []) {
            $r = $pricing->resolveItemForOrder($code, $order);
            if ($r['catalog_id'] === null || ($t['rate'] !== null && (abs((float)$r['contractor_price'] - $t['rate']) >= 0.005 || abs((float)$r['consultant_price'] - $t['crate']) >= 0.00005))) {
                throw new RuntimeException("{$code}: the 2021 catalog price " . json_encode([$r['contractor_price'], $r['consultant_price']]) . ' ≠ p3 rate ' . $t['rate'] . ' / ' . $t['crate'] . ' — STOP');
            }
            $newId = $boqRepo->addItem($woId, [
                'contract_item_id' => (int)$r['catalog_id'], 'item_code' => $code, 'description' => (string)$r['description'], 'unit' => (string)$r['unit'],
                'quantity' => $wq, 'contractor_unit_price' => (float)$r['contractor_price'], 'consultant_unit_price' => (float)$r['consultant_price'],
                'source' => 'manual', 'confidence_tier' => 'A', 'verification_state' => 'auto_extracted', 'source_ref' => $t['ref'], 'notes' => $note,
            ], $adminId);
            $res['added'][] = ['new' => $newId, 'code' => $code, 'qty' => $wq];
            $changed++;
            continue;
        }
        $b = $cur[0];
        if (abs((float)$b['quantity'] - $wq) < 0.0005) {
            continue;
        }
        $boqRepo->archiveItems($woId, [(int)$b['id']], sprintf(M081_REASON_QTY, $t['sn'], $nq0($wq), $nq0((float)$b['quantity'])), null, M081);
        $newId = $boqRepo->addItem($woId, [
            'contract_item_id' => $b['contract_item_id'] === null ? null : (int)$b['contract_item_id'], 'item_code' => $code,
            'description' => (string)$b['description'], 'unit' => (string)$b['unit'], 'quantity' => $wq,
            'contractor_unit_price' => $b['contractor_unit_price'], 'consultant_unit_price' => $b['consultant_unit_price'],
            // the old line's note described the old quantity (HORUS MASTER calc_excel): never copied — it stays in the archive
            // row (row_json); the new line is the statement's
            'source' => 'manual', 'confidence_tier' => (string)$b['confidence_tier'], 'verification_state' => 'auto_extracted',
            'source_ref' => $t['ref'], 'notes' => $note,
        ], $adminId);
        $boqRepo->inheritReview($woId, $newId, $b, '[الكمية من ' . M081_SHORT . ' ص3 S/N ' . $t['sn'] . ' = ' . $nq0($wq) . ' بدل ' . $nq0((float)$b['quantity']) . " — المراجعة موروثة من الصف #{$b['id']} (migration 081)]");
        $res['replaced'][] = ['old' => (int)$b['id'], 'new' => $newId, 'code' => $code, 'from' => (float)$b['quantity'], 'to' => $wq, 'old_source' => (string)$b['source']];
        $changed++;
    }

    // ---- 6. source_ref on every non-engine line; the citation in the notes of every engine line
    $rowsOfId = [];
    foreach ($engine->listTrenchRows($woId) as $t) {
        if (preg_match('/ p1 row (\d+)$/u', (string)$t['source_ref'], $m) === 1) {
            $rowsOfId[(int)$t['id']] = (int)$m[1];
        }
    }
    foreach ($linesOf() as $b) {
        $code = (string)$b['item_code'];
        if (!isset($target[$code])) {
            continue;
        }
        if (!$isEngineLine($b)) {
            $ref = $target[$code]['ref'];
            if ((string)($b['source_ref'] ?? '') !== $ref) {
                $pdo->prepare('UPDATE wo_boq_items SET source_ref = :r WHERE id = :id AND work_order_id = :wo')->execute([':r' => $ref, ':id' => (int)$b['id'], ':wo' => $woId]);
                $res['refs'][] = ['id' => (int)$b['id'], 'code' => $code, 'from' => $b['source_ref'], 'to' => $ref];
                $changed++;
            }
            continue;
        }
        $from = json_decode((string)($b['derived_from'] ?? ''), true);
        $pRows = [];
        $boxes = 0;
        foreach (array_keys(is_array($from['rows'] ?? null) ? $from['rows'] : []) as $tid) {
            if ((int)$tid < 0) {
                $boxes++;
            } elseif (isset($rowsOfId[(int)$tid])) {
                $pRows[] = $rowsOfId[(int)$tid];
            }
        }
        sort($pRows);
        $marker = ' [المرجع: ' . M081_SHORT . ' ص3 S/N ' . $target[$code]['sn'] . ($pRows !== [] ? '؛ ص1 صفوف ' . implode(',', $pRows) : '') . ($boxes > 0 ? '؛ ص1 مربع اللحام' : '') . ']';
        $notes = (string)($b['notes'] ?? '');
        if (!str_contains($notes, $marker)) {
            $room = max(0, 500 - mb_strlen($marker));
            $pdo->prepare('UPDATE wo_boq_items SET notes = :n WHERE id = :id AND work_order_id = :wo')
                ->execute([':n' => mb_substr($notes, 0, $room) . $marker, ':id' => (int)$b['id'], ':wo' => $woId]);
            $res['notes'][] = ['id' => (int)$b['id'], 'code' => $code, 'marker' => trim($marker)];
            $changed++;
        }
    }

    // ---- 7. totals / rules / audit only when something was written; then the gates
    if ($changed > 0) {
        $boqRepo->recalculateTotals($woId);
        (new RulesEngine($pdo))->evaluate($woId);
    }
    $after = $totalsAll();
    $finalLines = $linesOf();
    $cmp1 = $compare($finalLines);
    $lineSum = [0.0, 0.0];
    foreach ($finalLines as $b) {
        if (!CalculationEngine::isExcludedFromTotal($b)) {
            $lineSum[0] += (float)$b['contractor_line_total'];
            $lineSum[1] += (float)$b['consultant_line_total'];
        }
    }
    $lineSum = [round($lineSum[0], 2), round($lineSum[1], 2)];
    $moved = [];
    foreach ($after as $id => $tt) {
        if ($id !== $woId && ($before[$id] ?? null) !== $tt) {
            $moved[] = $id . ': ' . json_encode($before[$id] ?? null) . ' → ' . json_encode($tt);
        }
    }
    $gateFail = [];
    if ($after[$woId] !== M081_TARGET) {
        $gateFail[] = '#4 = ' . json_encode($after[$woId]) . ' ≠ ' . json_encode(M081_TARGET);
    }
    if ($lineSum !== $after[$woId]) {
        $gateFail[] = '#4 line sum ' . json_encode($lineSum) . ' ≠ header ' . json_encode($after[$woId]);
    }
    if ($cmp1['diff'] !== [] || $cmp1['not_in_target'] !== [] || $cmp1['excluded'] !== [] || $cmp1['rate'] !== []) {
        $gateFail[] = '#4 lines ≠ the statement: ' . json_encode($cmp1, JSON_UNESCAPED_UNICODE);
    }
    foreach (array_keys($dLines) as $dc) {
        if (in_array((string)$dc, array_column($finalLines, 'item_code'), true)) {
            $gateFail[] = "D line {$dc} is on #4";
        }
    }
    foreach (M081_WATCH as $wid => $wt) {
        if (isset($after[$wid]) && $after[$wid] !== $wt) {
            $gateFail[] = "#{$wid} = " . json_encode($after[$wid]) . ' ≠ ' . json_encode($wt);
        }
    }
    if ($moved !== []) {
        $gateFail[] = 'other orders moved: ' . implode(' | ', $moved);
    }
    if ($gateFail !== []) {
        throw new DomainException(implode(' ; ', $gateFail));
    }
    if ($changed > 0) {
        $audit->log($woId, M081_EVENT, $adminId, 'admin', ['totals' => $before[$woId], 'q05' => $answerBefore === null ? null : (float)$answerBefore['quantity']],
            ['totals' => $after[$woId], 'trench_added' => array_column($res['trench_added'], 'id'), 'trench_updated' => array_column($res['trench_updated'], 'id'),
             'boxes' => $res['boxes'], 'archived' => $res['archived'], 'answer' => $res['answer'], 'engine' => $res['engine'], 'replaced' => $res['replaced'],
             'added' => $res['added'], 'source_refs' => count($res['refs']), 'engine_notes' => count($res['notes']), 'd_left_out' => array_keys($dLines)],
            'migration 081: أمر 4 = ' . M081_SHORT . ' (ص1 المقاطع + مربعين اللحام، ص3 البيان، ص4 قائمة المواد، الحزمة ص28 شهادة المختبر) من غير سطور D (7 سطور 53,720.00 / 6,446.40)، الوصلات 23 + 1 انتقالية — قرار المالك 2026-12-10 «أيوه، يمشي عليه»');
    }
    $finalTrench = $engine->listTrenchRows($woId);
    $finalBoxes = $boxesOf();
    $answerAfter = $answerOf();
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 081 GATE FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(4);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 081 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

// ---------------------------------------------------------------------------------------------------------------- report
$seconds = round(microtime(true) - $t0, 1);
$state = $changed === 0 ? 'already' : 'before';
$n2 = static fn(float $v): string => number_format($v, 2);
$nq = static fn(float $v): string => rtrim(rtrim(number_format($v, 3, '.', ','), '0'), '.');
/** Line by line: code / description / live before / after / p3 / source / category (the 34 p3 lines + 305020201 + the archived). */
$lineTable = static function (array $beforeLines, array $afterLines) use ($data, $n2, $nq, $isEngineLine, $catalog): array {
    $sum = static function (array $lines, string $code): ?array {
        $rows = array_values(array_filter($lines, static fn(array $b): bool => (string)$b['item_code'] === $code && !CalculationEngine::isExcludedFromTotal($b)));
        if ($rows === []) {
            return null;
        }
        return [array_sum(array_map(static fn(array $b): float => (float)$b['quantity'], $rows)), round(array_sum(array_map(static fn(array $b): float => (float)$b['contractor_line_total'], $rows)), 2),
            round(array_sum(array_map(static fn(array $b): float => (float)$b['consultant_line_total'], $rows)), 2), $rows[0]];
    };
    $desc = [];
    foreach (array_merge($beforeLines, $afterLines) as $b) {
        $desc[(string)$b['item_code']] = mb_substr((string)$b['description'], 0, 60);
    }
    foreach ($data['p3_lines'] as $l) {
        // a D line has no line on #4: its description from the 2021 catalog (report only)
        if (!isset($desc[(string)$l['item_code']]) && ($c = $catalog->findByCodeForYear((string)$l['item_code'], 2021)) !== null) {
            $desc[(string)$l['item_code']] = mb_substr((string)$c['description'], 0, 60);
        }
    }
    $cell = static fn(?array $s): string => $s === null ? '—' : $nq($s[0]) . ' / ' . $n2($s[1]);
    $L = [];
    $L[] = '| S/N | الكود | الوصف | الحي قبل (كمية / مبلغ) | بعد (كمية / مبلغ) | البيان ص3 (كمية / مبلغ) | المصدر (ملف + صفحة + صف) | الفئة |';
    $L[] = '|---|---|---|---|---|---|---|---|';
    $tot = [0.0, 0.0, 0.0, 0.0, 0.0, 0.0];
    $seen = [];
    foreach ($data['p3_lines'] as $l) {
        $codes = array_map(static fn(array $p): string => (string)$p['item_code'], $l['system'] ?? [['item_code' => $l['item_code']]]);
        foreach ($codes as $i => $code) {
            $seen[$code] = true;
            $bs = $sum($beforeLines, $code);
            $as = $sum($afterLines, $code);
            $src = $l['system'][$i]['source'] ?? $l['source'];
            if ($as !== null && $isEngineLine($as[3])) {
                $src = 'المحرك (' . trim(str_replace(\MiPro\TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF, '', (string)$as[3]['source_ref'])) . ') ← ' . $src;
            }
            $p3Cell = $i === 0 ? $nq((float)$l['quantity']) . ' / ' . $n2((float)$l['contractor_amount']) : '(ضمن S/N ' . $l['sn'] . ')';
            $L[] = '| ' . $l['sn'] . " | {$code} | " . ($desc[$code] ?? '') . ' | ' . $cell($bs) . ' | ' . $cell($as) . ' | ' . $p3Cell . ' | ' . str_replace('|', '/', $src) . ' | ' . $l['category'] . ' |';
            $tot[0] += $bs[1] ?? 0.0;
            $tot[1] += $bs[2] ?? 0.0;
            $tot[2] += $as[1] ?? 0.0;
            $tot[3] += $as[2] ?? 0.0;
        }
        $tot[4] += (float)$l['contractor_amount'];
    }
    foreach (array_unique(array_merge(array_column($beforeLines, 'item_code'), array_column($afterLines, 'item_code'))) as $code) {
        if (isset($seen[(string)$code])) {
            continue;
        }
        $bs = $sum($beforeLines, (string)$code);
        $as = $sum($afterLines, (string)$code);
        $L[] = "| — | {$code} | " . ($desc[(string)$code] ?? '') . ' | ' . $cell($bs) . ' | ' . $cell($as) . ' | — (مش في ص3) | اتأرشف | — |';
        $tot[0] += $bs[1] ?? 0.0;
        $tot[1] += $bs[2] ?? 0.0;
        $tot[2] += $as[1] ?? 0.0;
        $tot[3] += $as[2] ?? 0.0;
    }
    $L[] = '| | **الإجمالي (مقاول)** | | **' . $n2($tot[0]) . '** | **' . $n2($tot[2]) . '** | **' . $n2(round($tot[4], 2)) . '** | | |';
    $L[] = '| | **الإجمالي (استشاري)** | | **' . $n2($tot[1]) . '** | **' . $n2($tot[3]) . '** | **' . $n2((float)$data['p3_totals']['consultant']) . '** (المطبوع) | | |';
    return $L;
};
$tbl = $lineTable($linesBefore, $finalLines);

$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration081', $dbName, $dryRun);
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 081 — أمر 4 (252042997) = البيان المقدَّم ص3 من غير D (الدفعة 26)';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث — state={$state} changed={$changed}.";
    $L[] = '- المصدر: `' . $data['document_path'] . '` (ص1 المقاطع ومربعين اللحام، ص3 البيان، ص4 قائمة المواد) و`' . $data['package_path'] . '` ص28 (شهادة المختبر)؛ ' . $data['owner'] . '. القيم: `database/migrations/data/081_order4_submitted_statement.json`. الامتحان: `' . $data['analysis'] . '`.';
    $L[] = '';
    $L[] = '| البند | القيمة |';
    $L[] = '|---|---|';
    $L[] = '| #4 المقاول قبل ← بعد | ' . $n2($before[$woId][0]) . ' ← ' . $n2($after[$woId][0]) . ' (' . $n2(round($after[$woId][0] - $before[$woId][0], 2)) . ') |';
    $L[] = '| #4 الاستشاري قبل ← بعد | ' . $n2($before[$woId][1]) . ' ← ' . $n2($after[$woId][1]) . ' (' . $n2(round($after[$woId][1] - $before[$woId][1], 2)) . ') |';
    $L[] = '| بوابة #4 | ' . $n2(M081_TARGET[0]) . ' / ' . $n2(M081_TARGET[1]) . ' بالظبط، ومجموع السطور = الرأس — نجحت |';
    foreach (M081_WATCH as $wid => $wt) {
        $L[] = "| #{$wid} | " . (isset($after[$wid]) ? $n2($after[$wid][0]) . ' / ' . $n2($after[$wid][1]) . ' (ما اتغيرش)' : 'مش موجود') . ' |';
    }
    $L[] = '| أوامر اتغيرت | ' . ($changed > 0 ? '1 (#4)' : '0') . '؛ باقي الأوامر (' . (count($after) - 1) . ') ما اتغيرتش |';
    $L[] = '| صفوف ص1 اتضافت / اتحدّثت | ' . count($res['trench_added']) . ' / ' . count($res['trench_updated']) . ' |';
    $L[] = '| مربعات اللحام | ' . count($res['boxes']) . ' |';
    $L[] = '| سطور اتأرشفت (calc_excel + Q-05 + LV / 4 كابلات) | ' . count($res['archived']) . ' |';
    $L[] = '| إجابة Q-05 | ' . ($res['answer'] === null ? 'زي ما هي' : $nq($res['answer']['from']) . ' ← ' . $nq($res['answer']['to'])) . ' |';
    $L[] = '| المحرك (calculateAndSyncBoq) | ' . ($res['engine'] === null ? 'ما اشتغلش (الخطة = المخزّن)' : 'اتولّد ' . $res['engine']['generated'] . '، اتأرشف ' . $res['engine']['archived'] . ($res['engine']['kept'] !== [] ? '، محفوظ ' . implode('، ', $res['engine']['kept']) : '')) . ' |';
    $L[] = '| سطور اتبدلت / اتضافت | ' . count($res['replaced']) . ' / ' . count($res['added']) . ' |';
    $L[] = '| source_ref اتكتب | ' . count($res['refs']) . ' |';
    $L[] = '| مرجع في ملاحظات سطور المحرك | ' . count($res['notes']) . ' |';
    foreach ([['trench_added', 'صفوف ص1 اللي اتضافت'], ['boxes', 'مربعات اللحام'], ['archived', 'سطور اتأرشفت'], ['replaced', 'سطور اتبدلت (أرشفة + سطر جديد)'], ['added', 'سطور اتضافت']] as [$k, $title]) {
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
    $L[] = '## أمر 4 بعد 081 مقابل البيان ص3 (سطر بسطر)';
    $L[] = '';
    array_push($L, ...$tbl);
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}
if (!$dryRun && $state === 'before') {
    $R = [];
    $R[] = '# أمر 4 (252042997) = البيان المقدَّم ص3 من غير D — سطر بسطر (بعد migration 081)';
    $R[] = '';
    $R[] = '- **القرار:** ' . $data['owner'] . '. الهدف ' . $n2(M081_TARGET[0]) . ' / ' . $n2(M081_TARGET[1]) . ' (`' . $data['target']['ref'] . '`).';
    $R[] = '- **الملفات:** «البيان» = `' . $data['document_path'] . '` (ص1 حساب الكميات: 10 صفوف + مربعين لحام، ص3 البيان 34 سطر، ص4 قائمة المواد)؛ «الحزمة» = `' . $data['package_path'] . '` (ص6–7 الكروكي، ص26–27 محضر أمانة جدة، ص28 شهادة المختبر).';
    $R[] = '- القاعدة `' . $dbName . '`، ' . date('Y-m-d H:i') . '. سطور المحرك (301… / 306…) الـ source_ref بتاعها علامة المحرك، والمرجع في صفوف الحفر (`owner_doc:… p1 row N`) ومربعات اللحام (`… p1 box N`) ومكتوب كمان في ملاحظات السطر.';
    $R[] = '';
    $R[] = '## الإجماليات';
    $R[] = '';
    $R[] = '| | مقاول | استشاري |';
    $R[] = '|---|---|---|';
    $R[] = '| الحي قبل | ' . $n2($before[$woId][0]) . ' | ' . $n2($before[$woId][1]) . ' |';
    $R[] = '| بعد 081 | ' . $n2($after[$woId][0]) . ' | ' . $n2($after[$woId][1]) . ' |';
    $R[] = '| الهدف | ' . $n2(M081_TARGET[0]) . ' | ' . $n2(M081_TARGET[1]) . ' |';
    $R[] = '| البيان ص3 (المطبوع) | ' . $n2((float)$data['p3_totals']['contractor']) . ' | ' . $n2((float)$data['p3_totals']['consultant']) . ' |';
    $R[] = '';
    $R[] = '## السطور';
    $R[] = '';
    array_push($R, ...$tbl);
    $R[] = '';
    $R[] = '## سطور D اللي فضلت برة (' . $data['d_reason'] . ')';
    $R[] = '';
    $R[] = '| S/N | الكود | الكمية × السعر = المبلغ | استشاري |';
    $R[] = '|---|---|---|---|';
    $dSum = [0.0, 0.0];
    foreach ($dLines as $code => $l) {
        $cons = round((float)$l['quantity'] * (float)$l['consultant_rate'], 2);
        $dSum[0] += (float)$l['contractor_amount'];
        $dSum[1] += $cons;
        $R[] = "| {$l['sn']} | {$code} | " . $nq((float)$l['quantity']) . ' × ' . $n2((float)$l['contractor_rate']) . ' = ' . $n2((float)$l['contractor_amount']) . ' | ' . $n2($cons) . ' |';
    }
    $R[] = '| | **الإجمالي** | **' . $n2($dSum[0]) . '** | **' . $n2(round($dSum[1], 2)) . '** |';
    $R[] = '';
    $R[] = '## السطور اللي اتأرشفت (مش اتمسحت)';
    $R[] = '';
    foreach ($res['archived'] as $x) {
        $R[] = "- #{$x['id']} {$x['code']} × " . $nq($x['qty']) . ' = ' . $n2($x['amount']) . " ({$x['source']}) — {$x['reason']}";
    }
    foreach ($res['replaced'] as $x) {
        $R[] = "- #{$x['old']} {$x['code']} × " . $nq($x['from']) . " ({$x['old_source']}) ← سطر جديد #{$x['new']} × " . $nq($x['to']) . ' (البيان، المراجعة موروثة)';
    }
    if ($res['answer'] !== null) {
        $R[] = '- إجابة الموقع ' . $res['answer']['q'] . ' (#' . $res['answer']['id'] . '): ' . $nq($res['answer']['from']) . ' ← ' . $nq($res['answer']['to']) . ' — القيمة القديمة في wo_site_answers_archive؛ ' . $q05['reason'] . '.';
    }
    $R[] = '';
    $R[] = '## قرارات المالك المطبّقة';
    $R[] = '';
    $R[] = '- البيان المقدَّم ص3 هو اللي بيحكم أمر 4، والأطوال من ص1 (الأسفلت 7,806.5 / الترابي 585.5 / البلاط 8.7 = 8,400.7 م).';
    $R[] = '- سطور D السبعة برة لحد ما ييجي مستند (−53,720.00 / −6,446.40).';
    $R[] = '- الوصلات: 23 مستقيمة على 305020102 (ص4 S/N 3) + 1 انتقالية على 305020201 بسعر الكتالوج 638 / 76.56 (ص4 S/N 8) بدل 24 × 825 في ص3 (−187.00 / −22.44).';
    $R[] = '- المختبر من الشهادة (الحزمة ص28): 70 / 10 / 10 / 10 / 10 / 3، مش من القاعدة الاسترشادية.';
    file_put_contents($reportDir . '/order4_submitted_statement.md', implode("\n", $R) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 081 on DB={$dbName}: state={$state} changed={$changed} changed_orders=" . ($changed > 0 ? 1 : 0)
    . ' trench_added=' . count($res['trench_added']) . ' trench_updated=' . count($res['trench_updated']) . ' boxes=' . count($res['boxes'])
    . ' archived=' . count($res['archived']) . ' answer=' . ($res['answer'] === null ? 0 : 1) . ' replaced=' . count($res['replaced']) . ' added=' . count($res['added'])
    . ' engine=' . ($res['engine'] === null ? 'no' : 'yes') . ' source_refs=' . count($res['refs']) . ' engine_notes=' . count($res['notes'])
    . ' total_before=' . number_format($before[$woId][0], 2, '.', '') . ' total_after=' . number_format($after[$woId][0], 2, '.', '')
    . ' consultant_before=' . number_format($before[$woId][1], 2, '.', '') . ' consultant_after=' . number_format($after[$woId][1], 2, '.', '') . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
