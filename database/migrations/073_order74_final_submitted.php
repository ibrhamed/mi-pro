<?php
declare(strict_types=1);

/**
 * MI PRO Migration 073 — order #74 (252065378) = the owner's final submitted file (batch 18).
 *
 * Source (owner 2026-12-10: «دي اخر تعديل وهي اللي اتقدمت»): OneDrive\Alsahly\مساحة العمل HORUS\لتجهيز المعاملات\252065378\
 * «تم تعديل الملاحظات مشروع النزله 252065378 (1) نموذج حساب كميات والمقايسة فقط.pdf» (4 pages): p1 the segments table (an
 * explicit street class per segment, its paved width, length, cables, paver, tile width / type, curbs), p2 the rest of
 * the calculations, p3 the BOQ (28 lines, 2,515,365.26 / 300,164.43), p4 the materials balance. The values, read from
 * every page, are in database/migrations/data/073_order74_final_submitted.json (p1 rows, p3 lines); the analysis is
 * docs/order74_final_submitted_check_2026-12-10.md.
 *
 * Every line of #74 = p3 EXCEPT one owner decision: 302010002 ducts = 801 (owner 2026-12-10 «شوف الصح وطبعا المخطط»: the
 * drawing «252065378    460 (2).pdf» pp 8–11, the «LxNP» crossing labels 474 + 90 + 135 + 102 = 801, its summary
 * «مواسير 801م 6بوصة»; p3's 993 has no source, −192 × 53 = −10,176). Target: 2,505,189.26 / 298,943.31 (the lab lines
 * 307… carry no consultant price on p3 nor in the system, so the consultant is Σ p3 consultant − 192 × 6.36, not 12 % of
 * the contractor total).
 *
 * Steps, on #74 ONLY (nothing else is read for writing):
 *  0. Refused (nothing written) when #74 is approved / has a version / a certificate or collection, has a line out of the
 *     totals, a p3 line with a quantity is missing, a line is not in p3 (other than 306020012), its 21 trench rows do not line up with p1 (count,
 *     layer, cables), or ANY line other than the four expected (306010004, 311000016, 311000018, 306020012) differs from
 *     p3 in quantity / contractor rate / consultant amount — the run stops and lists it (no adjustment).
 *  1. The 21 trench rows take p1's values in place (TrenchCalcEngine::updateTrenchRow): street class, soil, cables,
 *     length, paved width, paver, tile width / type, curbs (p1's curbs column is empty → 0), notes, and source_ref
 *     «owner_doc:<file> p1 row N» — the engine reads the class as known (streetClassSource = owner_doc). Lengths that move:
 *     row 8 1,985 → 1,875.5, row 10 802.5 → 915, row 19 13 → 10 (the old package p6; same 1-cable totals 2,800.5).
 *  2. 306020012 (not on p3; p2: 306020012 = 0.00) archived with reason «الملف النهائي المقدَّم ص3 = 0» (wo_boq_items_archive, never deleted).
 *  3. The engine (calculateAndSyncBoq, migration '073') when its plan differs from the stored lines (boqSyncPlan): R-07
 *     306010004 = 10,857.75 from the p1 classes (مصان max(0, pw − w) × L, main / sub (1 − w) × L) — never hand-set; the
 *     reviewed engine lines are kept by the engine.
 *  4. 311000016 / 311000018 32 → 17 (p3 = the owner's submitted decision): the old line archived, a new line with the same
 *     prices, its review inherited from the old one with a marker naming it.
 *  5. A source_ref on every non-engine line (owner_doc:<file> p3 S/N k; 302010002: owner_decision + the drawing pages);
 *     an engine line keeps the engine's source_ref (its identity: boqSyncPlan / ruleTagsOf / RulesEngine read it) and
 *     carries the citation in its notes («[المرجع: … ص3 S/N k؛ ص1 صفوف …]», formula text shortened, never the marker);
 *     its trench rows carry owner_doc: in their source_ref (derived_from links them).
 *  6. Only when something was written: totals recalculated, rules evaluated, one audit data.migration_073.
 * Gates (else everything is rolled back, exit 4): #74 = 2,505,189.26 / 298,943.31 and every line = p3 (302010002 = 801);
 * every other order's totals unchanged (#4 4,573,114.02, #172 1,151,528.74, #173 2,146,587.40, #16 700,208.40 listed).
 *
 * Idempotent: a second run finds every row / line as p1 / p3 give it: changed=0, nothing written, no event.
 * --dry-run applies, measures and rolls back; --apply commits. Writes docs/reports/migration073_<db>_<dryrun|apply>.md and,
 * on an apply that changed something, docs/reports/order74_vs_final_submitted_p3.md (line by line vs p3).
 * Usage: php database/migrations/073_order74_final_submitted.php --dry-run|--apply
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;

$argvList = $argv ?? [];
$dryRun = in_array('--dry-run', $argvList, true);
if ($dryRun === in_array('--apply', $argvList, true)) {
    fwrite(STDERR, "Usage: php database/migrations/073_order74_final_submitted.php --dry-run|--apply\n");
    exit(1);
}
$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dbName = (string)$config['db']['name'];

const M073 = '073';
const M073_EVENT = 'data.migration_073';
const M073_WO = '252065378';
/** Target of #74 after 073: p3 2,515,365.26 / 300,164.43 − 192 × 53 / − 192 × 6.36 (302010002 = 801, owner decision). */
const M073_TARGET = [2505189.26, 298943.31];
/** The lines allowed to differ from p3 before the run (the analysis); any other difference stops the run. */
const M073_EXPECTED_CHANGES = ['306010004', '311000016', '311000018', '306020012'];
/** Orders whose totals are named in the report (all other orders are checked too: unchanged). */
const M073_WATCH = [4 => '252042997', 172 => '262089911', 173 => '252107706', 16 => '252113059'];
const M073_REASON_ZERO = 'الملف النهائي المقدَّم ص3 = 0 (مش في ص3، وص2: 306020012 = 0.00) (migration 073، قرار المالك 2026-12-10 «دي اخر تعديل وهي اللي اتقدمت») — اتأرشف، مش اتمسح';
const M073_REASON_QTY = 'الملف النهائي المقدَّم ص3: الكمية %s بدل %s (migration 073، قرار المالك 2026-12-10) — السطر القديم اتأرشف';
const M073_SHORT = 'الملف النهائي المقدَّم 252065378';

$dataFile = __DIR__ . '/data/073_order74_final_submitted.json';
$data = json_decode((string)file_get_contents($dataFile), true);
if (!is_array($data) || count($data['p1_rows'] ?? []) !== 21 || count($data['p3_lines'] ?? []) !== 28) {
    fwrite(STDERR, "Data file {$dataFile} missing or not 21 p1 rows / 28 p3 lines.\n");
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
$overrides = $data['owner_overrides'] ?? [];
/** What a line must be after 073: p3, or the owner's override (302010002 = 801). */
$want = static function (string $code) use ($p3, $overrides): array {
    $l = $p3[$code];
    $q = isset($overrides[$code]) ? (float)$overrides[$code]['quantity'] : (float)$l['quantity'];
    return ['qty' => $q, 'rate' => (float)$l['contractor_rate'], 'amount' => round($q * (float)$l['contractor_rate'], 2),
        'cons' => isset($overrides[$code]) ? round($q * (float)$l['consultant_rate'], 2) : (float)$l['consultant_amount']];
};
$sourceRefFor = static function (string $code) use ($p3, $overrides, $doc): string {
    return isset($overrides[$code]) ? (string)$overrides[$code]['source_ref'] : 'owner_doc:' . $doc . ' p3 S/N ' . $p3[$code]['sn'];
};
$isEngineLine = static fn(array $b): bool => (string)$b['source'] === 'rules' && str_starts_with((string)($b['source_ref'] ?? ''), TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF);

$t0 = microtime(true);
$boqRepo = new BoqRepository($pdo);
$engine = new TrenchCalcEngine($pdo, new CatalogRepository($pdo), $boqRepo);
$audit = new AuditLogger($pdo);
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);

$ordStmt = $pdo->prepare("SELECT wo.*, (wo.status = 'approved' OR EXISTS (SELECT 1 FROM wo_versions v WHERE v.work_order_id = wo.id)
    OR EXISTS (SELECT 1 FROM wo_financial_lifecycle f WHERE f.work_order_id = wo.id AND f.collection_status <> 'pending')) AS locked
    FROM work_orders wo WHERE wo.wo_number = :n AND wo.deleted_at IS NULL AND wo.operational_stage <> 'olap_header' ORDER BY wo.id");
$ordStmt->execute([':n' => M073_WO]);
$orders = $ordStmt->fetchAll(PDO::FETCH_ASSOC);
if (count($orders) !== 1 || (int)$orders[0]['id'] !== (int)$data['order_id']) {
    fwrite(STDERR, 'REFUSED MIGRATION 073: order ' . M073_WO . ' is not exactly one order with id ' . $data['order_id'] . " — nothing written.\n");
    exit(1);
}
$woId = (int)$orders[0]['id'];
if ((int)$orders[0]['locked'] === 1) {
    fwrite(STDERR, "REFUSED MIGRATION 073: order #{$woId} is approved / versioned / certified — nothing written.\n");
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
/** Lines of #74 compared with p3: the codes that differ (quantity, contractor rate, line amounts) and the codes out of p3. */
$compare = static function (array $lines) use ($p3, $want): array {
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
            $notInP3[] = $code;
            continue;
        }
        $by[$code][] = $b;
    }
    $diff = [];
    foreach ($p3 as $code => $l) {
        $w = $want((string)$code);
        $rows = $by[$code] ?? [];
        $q = array_sum(array_map(static fn(array $b): float => (float)$b['quantity'], $rows));
        $c = round(array_sum(array_map(static fn(array $b): float => (float)$b['contractor_line_total'], $rows)), 2);
        $s = round(array_sum(array_map(static fn(array $b): float => (float)$b['consultant_line_total'], $rows)), 2);
        $rateOk = $rows === [] ? $w['qty'] == 0.0 : array_reduce($rows, static fn(bool $ok, array $b): bool => $ok && abs((float)$b['contractor_unit_price'] - $w['rate']) < 0.005, true);
        if (count($rows) > 1 || abs($q - $w['qty']) > 0.0005 || abs($c - $w['amount']) > 0.005 || abs($s - $w['cons']) > 0.005 || !$rateOk) {
            $diff[(string)$code] = ['qty' => $q, 'amount' => $c, 'cons' => $s, 'want' => $w, 'lines' => count($rows)];
        }
    }
    return ['diff' => $diff, 'not_in_p3' => $notInP3, 'excluded' => $excluded];
};

$res = ['trench' => [], 'archived' => [], 'engine' => null, 'replaced' => [], 'refs' => [], 'notes' => []];
$changed = 0;
$before = $totalsAll();
$pdo->beginTransaction();
try {
    $pdo->prepare('SELECT id FROM work_orders WHERE id = :id FOR UPDATE')->execute([':id' => $woId]);
    $lines0 = $linesOf();
    $cmp0 = $compare($lines0);
    // ---- 0. preconditions: only the four expected lines may differ from p3; nothing outside p3; no excluded line
    $unexpected = array_diff(array_keys($cmp0['diff']), M073_EXPECTED_CHANGES);
    $unexpectedOut = array_values(array_diff($cmp0['not_in_p3'], M073_EXPECTED_CHANGES));
    if ($unexpected !== [] || $unexpectedOut !== [] || $cmp0['excluded'] !== []) {
        $pdo->rollBack();
        fwrite(STDERR, 'REFUSED MIGRATION 073 (STOP — nothing written): #74 differs from p3 outside the four expected lines: '
            . json_encode(['differs' => array_intersect_key($cmp0['diff'], array_flip($unexpected)), 'not_in_p3' => $unexpectedOut, 'excluded' => $cmp0['excluded']], JSON_UNESCAPED_UNICODE) . "\n");
        exit(1);
    }
    $trench = $engine->listTrenchRows($woId);
    if (count($trench) !== 21) {
        throw new RuntimeException('#74 has ' . count($trench) . ' trench rows, p1 has 21 — STOP');
    }
    foreach ($data['p1_rows'] as $i => $p) {
        $t = $trench[$i];
        if ((string)$t['street_layer'] !== (string)$p['street_layer'] || (int)$t['mv_cables'] !== (int)$p['mv_cables'] || (int)$t['lv_cables'] !== (int)$p['lv_cables']) {
            throw new RuntimeException("trench row {$t['id']} (position " . ($i + 1) . ") does not line up with p1 row {$p['row']} — STOP");
        }
    }

    // ---- 1. the 21 trench rows = p1 (in place), source_ref owner_doc:<file> p1 row N
    foreach ($data['p1_rows'] as $i => $p) {
        $t = $trench[$i];
        $tid = (int)$t['id'];
        $new = ['street_layer' => (string)$p['street_layer'], 'soil_type' => (string)$p['soil_type'], 'lv_cables' => (int)$p['lv_cables'],
            'mv_cables' => (int)$p['mv_cables'], 'length_m' => (float)$p['length_m'], 'protected_width' => (float)$p['protected_width'],
            'use_paver' => (int)$p['use_paver'], 'tile_width' => (float)$p['tile_width'], 'tile_type' => (string)$p['tile_type'],
            'curbs' => (int)$p['curbs'], 'notes' => "صف #{$p['row']} من جدول المقاطع ص1 — " . M073_SHORT . ' (المالك 2026-12-10)'];
        $ref = 'owner_doc:' . $doc . ' p1 row ' . $p['row'];
        $same = (string)$t['street_layer'] === $new['street_layer'] && (string)$t['soil_type'] === $new['soil_type']
            && (int)$t['lv_cables'] === $new['lv_cables'] && (int)$t['mv_cables'] === $new['mv_cables']
            && abs((float)$t['length_m'] - $new['length_m']) < 0.005 && abs((float)$t['protected_width'] - $new['protected_width']) < 0.005
            && (int)$t['use_paver'] === $new['use_paver'] && abs((float)$t['tile_width'] - $new['tile_width']) < 0.005
            && (string)$t['tile_type'] === $new['tile_type'] && (int)($t['curbs'] ?? 0) === $new['curbs']
            && trim((string)$t['notes']) === $new['notes'] && (string)($t['source_ref'] ?? '') === $ref;
        if ($same) {
            continue;
        }
        $engine->updateTrenchRow($woId, $tid, $new, ['source_ref' => $ref]);
        $keys = ['street_layer', 'soil_type', 'lv_cables', 'mv_cables', 'length_m', 'protected_width', 'use_paver', 'tile_width', 'tile_type', 'curbs', 'source_ref'];
        $audit->log($woId, 'data.trench_row_reread', $adminId, 'admin', array_intersect_key($t, array_flip(array_merge(['id'], $keys))),
            ['row_id' => $tid, 'migration' => M073] + array_diff_key($new, ['notes' => true]) + ['source_ref' => $ref],
            'migration 073: صف الحفر = ' . M073_SHORT . ' ص1 صف ' . $p['row'] . ' (نوع الشارع والعرض والطول من ملف المالك — owner_doc)');
        $res['trench'][] = ['id' => $tid, 'row' => (int)$p['row'], 'before' => $t, 'after' => $new];
        $changed++;
    }

    // ---- 2. the lines the final file gives 0 (306020012: not on p3, p2 = 0.00) archived with the owner's reason (before
    // the engine, which no longer gives it with p1's curbs)
    foreach ($linesOf() as $b) {
        $code = (string)$b['item_code'];
        if ((!isset($p3[$code]) && in_array($code, M073_EXPECTED_CHANGES, true)) || (isset($p3[$code]) && (float)$p3[$code]['quantity'] == 0.0 && !isset($overrides[$code]))) {
            $boqRepo->archiveItems($woId, [(int)$b['id']], M073_REASON_ZERO, null, M073);
            $res['archived'][] = ['id' => (int)$b['id'], 'code' => $code, 'qty' => (float)$b['quantity'], 'amount' => (float)$b['contractor_line_total'], 'reason' => 'ص3 = 0'];
            $changed++;
        }
    }

    // ---- 3. the engine, when its plan differs from the stored lines (R-07 306010004 from the owner_doc classes)
    if ($engine->boqSyncPlan($woId)['differs']) {
        $sync = $engine->calculateAndSyncBoq($woId, $adminId, M073);
        $res['engine'] = ['generated' => (int)$sync['generated'], 'archived' => count($sync['archived'] ?? []), 'kept' => array_map(static fn(array $k): string => (string)($k['item_code'] ?? ''), $sync['manual_kept'] ?? [])];
        $changed++;
    }

    // ---- 4. non-engine lines whose quantity differs from p3 (311000016 / 311000018 32 → 17): archive + new line
    foreach ($linesOf() as $b) {
        $code = (string)$b['item_code'];
        if ($isEngineLine($b) || !isset($p3[$code]) || isset($overrides[$code])) {
            continue;
        }
        $wq = (float)$p3[$code]['quantity'];
        if (abs((float)$b['quantity'] - $wq) < 0.0005 || $wq == 0.0) {
            continue;
        }
        $old = $b;
        $boqRepo->archiveItems($woId, [(int)$b['id']], sprintf(M073_REASON_QTY, rtrim(rtrim(number_format($wq, 3, '.', ''), '0'), '.'), rtrim(rtrim(number_format((float)$b['quantity'], 3, '.', ''), '0'), '.')), null, M073);
        $newId = $boqRepo->addItem($woId, [
            'contract_item_id' => $b['contract_item_id'] === null ? null : (int)$b['contract_item_id'], 'item_code' => $code,
            'description' => (string)$b['description'], 'unit' => (string)$b['unit'], 'quantity' => $wq,
            'contractor_unit_price' => $b['contractor_unit_price'], 'consultant_unit_price' => $b['consultant_unit_price'],
            'source' => (string)$b['source'], 'confidence_tier' => (string)$b['confidence_tier'], 'verification_state' => 'auto_extracted',
            'source_ref' => $sourceRefFor($code), 'notes' => (string)($b['notes'] ?? ''),
        ], $adminId);
        $boqRepo->inheritReview($woId, $newId, $old, "[الكمية من الملف النهائي المقدَّم ص3 S/N {$p3[$code]['sn']} = {$wq} بدل " . (float)$old['quantity'] . " — المراجعة موروثة من الصف #{$old['id']} (migration 073)]");
        $res['replaced'][] = ['old' => (int)$old['id'], 'new' => $newId, 'code' => $code, 'from' => (float)$old['quantity'], 'to' => $wq];
        $changed++;
    }

    // ---- 5. source_ref on every non-engine line; the citation in the notes of every engine line
    $rowsOfCode = [];
    foreach ($data['p1_rows'] as $i => $p) {
        $rowsOfCode[(int)$trench[$i]['id']] = (int)$p['row'];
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
        foreach (array_keys(is_array($from['rows'] ?? null) ? $from['rows'] : []) as $tid) {
            if (isset($rowsOfCode[(int)$tid])) {
                $pRows[] = $rowsOfCode[(int)$tid];
            }
        }
        sort($pRows);
        $marker = ' [المرجع: ' . M073_SHORT . ' ص3 S/N ' . $p3[$code]['sn'] . ($pRows !== [] ? '؛ ص1 صفوف ' . implode(',', $pRows) : '') . ']';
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
    if ($after[$woId] !== M073_TARGET) {
        $gateFail[] = '#74 = ' . json_encode($after[$woId]) . ' ≠ ' . json_encode(M073_TARGET);
    }
    if ($cmp1['diff'] !== [] || $cmp1['not_in_p3'] !== [] || $cmp1['excluded'] !== []) {
        $gateFail[] = '#74 lines ≠ p3: ' . json_encode($cmp1, JSON_UNESCAPED_UNICODE);
    }
    if ($moved !== []) {
        $gateFail[] = 'other orders moved: ' . implode(' | ', $moved);
    }
    if ($gateFail !== []) {
        throw new DomainException(implode(' ; ', $gateFail));
    }
    if ($changed > 0) {
        $audit->log($woId, M073_EVENT, $adminId, 'admin', ['totals' => $before[$woId]],
            ['totals' => $after[$woId], 'trench_rows' => array_column($res['trench'], 'id'), 'archived' => $res['archived'], 'engine' => $res['engine'],
             'replaced' => $res['replaced'], 'source_refs' => count($res['refs']), 'engine_notes' => count($res['notes'])],
            'migration 073: أمر 74 = ' . M073_SHORT . ' (ص1 المقاطع، ص3 المقايسة) — 302010002 = 801 من المخطط ص8–11 (قرار المالك 2026-12-10)');
    }
    $finalLines = $linesOf();
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 073 GATE FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(4);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 073 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

// ---------------------------------------------------------------------------------------------------------------- report
$seconds = round(microtime(true) - $t0, 1);
$state = $changed === 0 ? 'already' : 'before';
$n2 = static fn(float $v): string => number_format($v, 2);
$nq = static fn(float $v): string => rtrim(rtrim(number_format($v, 3, '.', ','), '0'), '.');
/** The line-by-line table vs p3 (28 lines + consultant + totals), from the lines as they stand after the run. */
$p3Table = static function (array $lines) use ($p3, $overrides, $n2, $nq, $doc, $sourceRefFor, $isEngineLine): array {
    $by = [];
    foreach ($lines as $b) {
        $by[(string)$b['item_code']][] = $b;
    }
    $L = [];
    $L[] = '| S/N | البند | ص3 كمية | ص3 سعر | ص3 قيمة | النظام كمية | النظام سعر | النظام قيمة | الفرق | source_ref |';
    $L[] = '|---|---|---|---|---|---|---|---|---|---|';
    $sum = [0.0, 0.0, 0.0, 0.0];
    foreach ($p3 as $code => $l) {
        $rows = $by[$code] ?? [];
        $q = array_sum(array_map(static fn(array $b): float => (float)$b['quantity'], $rows));
        $c = round(array_sum(array_map(static fn(array $b): float => (float)$b['contractor_line_total'], $rows)), 2);
        $s = round(array_sum(array_map(static fn(array $b): float => (float)$b['consultant_line_total'], $rows)), 2);
        $rate = $rows === [] ? '—' : $n2((float)$rows[0]['contractor_unit_price']);
        $ref = $rows === [] ? 'مفيش سطر (ص3 = 0 × ' . $n2((float)$l['contractor_rate']) . ' = 0)'
            : ($isEngineLine($rows[0]) ? (string)$rows[0]['source_ref'] . ' ← صفوف الحفر owner_doc ص1' . (preg_match('/؛ ص1 صفوف ([\d,]+)\]/u', (string)$rows[0]['notes'], $m) === 1 ? ' ' . $m[1] : '') . ' + ' . 'ص3 S/N ' . $l['sn']
            : (string)$rows[0]['source_ref']);
        $d = round($c - (float)$l['contractor_amount'], 2);
        $sum[0] += (float)$l['contractor_amount'];
        $sum[1] += $c;
        $sum[2] += (float)$l['consultant_amount'];
        $sum[3] += $s;
        $L[] = "| {$l['sn']} | {$code} | " . $nq((float)$l['quantity']) . ' | ' . $n2((float)$l['contractor_rate']) . ' | ' . $n2((float)$l['contractor_amount'])
            . ' | ' . ($rows === [] ? '—' : $nq($q)) . " | {$rate} | " . $n2($c) . ' | ' . ($d == 0.0 ? '0.00' : $n2($d) . (isset($overrides[$code]) ? ' (قرار المالك: ' . $overrides[$code]['reason'] . ')' : ''))
            . ' | ' . str_replace('|', '/', $ref) . ' |';
    }
    $L[] = '| | **إجمالي المقاول** | | | **' . $n2($sum[0]) . '** | | | **' . $n2($sum[1]) . '** | **' . $n2(round($sum[1] - $sum[0], 2)) . '** | |';
    $L[] = '| | **إجمالي الاستشاري** | | | **' . $n2($sum[2]) . '** | | | **' . $n2($sum[3]) . '** | **' . $n2(round($sum[3] - $sum[2], 2)) . '** | |';
    $extra = array_diff(array_keys($by), array_keys($p3));
    return [$L, $extra, $sum];
};
[$tbl, $extra, $sums] = $p3Table($finalLines);

$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration073', $dbName, $dryRun);
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 073 — أمر 74 (252065378) = الملف النهائي المقدَّم (الدفعة 18)';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث — state={$state} changed={$changed}.";
    $L[] = '- المصدر: `' . $data['document_path'] . '` (ص1 المقاطع، ص3 المقايسة)؛ ' . $data['owner'] . '. التحليل: `docs/order74_final_submitted_check_2026-12-10.md`. القيم: `database/migrations/data/073_order74_final_submitted.json`.';
    $L[] = '- قرار المالك الوحيد بره ص3: 302010002 = 801 (المخطط «' . $data['drawing'] . '» ص8–11: 474 + 90 + 135 + 102 = 801)، ص3 = 993 مالوش مصدر.';
    $L[] = '';
    $L[] = '| البند | القيمة |';
    $L[] = '|---|---|';
    $L[] = '| #74 المقاول قبل ← بعد | ' . $n2($before[$woId][0]) . ' ← ' . $n2($after[$woId][0]) . ' (' . $n2(round($after[$woId][0] - $before[$woId][0], 2)) . ') |';
    $L[] = '| #74 الاستشاري قبل ← بعد | ' . $n2($before[$woId][1]) . ' ← ' . $n2($after[$woId][1]) . ' (' . $n2(round($after[$woId][1] - $before[$woId][1], 2)) . ') |';
    $L[] = '| بوابة #74 | ' . $n2(M073_TARGET[0]) . ' / ' . $n2(M073_TARGET[1]) . ' — نجحت |';
    foreach (M073_WATCH as $wid => $wn) {
        $L[] = "| #{$wid} ({$wn}) | " . (isset($after[$wid]) ? $n2($after[$wid][0]) . ' / ' . $n2($after[$wid][1]) . ' (ما اتغيرش)' : 'مش موجود') . ' |';
    }
    $L[] = '| أوامر اتغيرت | ' . ($changed > 0 ? '1 (#74)' : '0') . '؛ باقي الأوامر (' . (count($after) - 1) . ') ما اتغيرتش |';
    $L[] = '| صفوف حفر اتحدّثت من ص1 | ' . count($res['trench']) . ' |';
    $L[] = '| سطور اتأرشفت (ص3 = 0) | ' . count($res['archived']) . ' |';
    $L[] = '| المحرك (calculateAndSyncBoq) | ' . ($res['engine'] === null ? 'ما اشتغلش (الخطة = المخزّن)' : 'اتولّد ' . $res['engine']['generated'] . '، اتأرشف ' . $res['engine']['archived'] . '، محفوظ (مراجَع) ' . implode('، ', $res['engine']['kept'])) . ' |';
    $L[] = '| سطور اتبدلت (ص3) | ' . count($res['replaced']) . ' |';
    $L[] = '| source_ref اتكتب | ' . count($res['refs']) . ' |';
    $L[] = '| مرجع في ملاحظات سطور المحرك | ' . count($res['notes']) . ' |';
    if ($res['trench'] !== []) {
        $L[] = '';
        $L[] = '## صفوف الحفر (قبل ← بعد، ص1)';
        $L[] = '';
        $L[] = '| id | ص1 صف | الطبقة | MV | الطول قبل ← بعد | المصان قبل ← بعد | بردورات قبل ← بعد |';
        $L[] = '|---|---|---|---|---|---|---|';
        foreach ($res['trench'] as $x) {
            $L[] = "| {$x['id']} | {$x['row']} | {$x['after']['street_layer']} | {$x['after']['mv_cables']} | " . $nq((float)$x['before']['length_m']) . ' ← ' . $nq($x['after']['length_m'])
                . ' | ' . $nq((float)$x['before']['protected_width']) . ' ← ' . $nq($x['after']['protected_width']) . ' | ' . (int)($x['before']['curbs'] ?? 0) . ' ← ' . $x['after']['curbs'] . ' |';
        }
    }
    foreach ([['archived', 'سطور اتأرشفت (ص3 = 0)'], ['replaced', 'سطور اتبدلت (أرشفة + سطر جديد)']] as [$k, $title]) {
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
    $L[] = '## أمر 74 بعد 073 مقابل ص3 (سطر بسطر)';
    $L[] = '';
    array_push($L, ...$tbl);
    $L[] = '';
    $L[] = '- سطور في النظام مش في ص3: ' . ($extra === [] ? 'مفيش' : implode('، ', $extra)) . '.';
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}
if (!$dryRun && ($state === 'before' || !is_file($reportDir . '/order74_vs_final_submitted_p3.md'))) {
    $R = [];
    $R[] = '# أمر 74 (252065378) مقابل الملف النهائي المقدَّم ص3 — سطر بسطر (بعد migration 073)';
    $R[] = '';
    $R[] = '- الملف: `' . $data['document_path'] . '` — ص3 المقايسة (28 سطر، S/N بينط من 25 لـ 28 في الأصل)، ص1 جدول المقاطع.';
    $R[] = '- ' . $data['owner'] . '. القاعدة: `' . $dbName . '`، ' . date('Y-m-d H:i') . '.';
    $R[] = '- كل فرق = 0.00 ما عدا 302010002: ص3 = 993، والنظام = 801 من المخطط «' . $data['drawing'] . '» ص8–11 (علامات LxNP: 474 + 90 + 135 + 102 = 801، ملخص «مواسير 801م 6بوصة») — قرار المالك 2026-12-10 «شوف الصح وطبعا المخطط»: −192 × 53 = −10,176.00.';
    $R[] = '- سطور المحرك (301… / 306…): الـ source_ref بتاعها هو علامة المحرك (هويته في المزامنة)، والمرجع في صفوف الحفر (`owner_doc:… p1 row N`) اللي الكمية اتحسبت منها، ومكتوب كمان في ملاحظات السطر.';
    $R[] = '';
    array_push($R, ...$tbl);
    $R[] = '';
    $R[] = '- الاستشاري: سطور المعمل 307… مالهاش سعر استشاري في ص3 ولا في النظام، فالاستشاري = Σ استشاري ص3 − 192 × 6.36 = ' . $n2(round($sums[2] - 192 * 6.36, 2)) . ' (مش 12% من إجمالي المقاول = ' . $n2(round(M073_TARGET[0] * 0.12, 2)) . ').';
    $R[] = '- النظام بعد 073: ' . $n2($sums[1]) . ' / ' . $n2($sums[3]) . ' — البوابة ' . $n2(M073_TARGET[0]) . ' / ' . $n2(M073_TARGET[1]) . '.';
    $R[] = '- سطور في النظام مش في ص3: ' . ($extra === [] ? 'مفيش' : implode('، ', $extra)) . '.';
    $R[] = '- ص3 S/N 25 (307020002 × 0): مفيش سطر في النظام (قيمته 0؛ اتأرشف قبل كده بـ migration 030).';
    file_put_contents($reportDir . '/order74_vs_final_submitted_p3.md', implode("\n", $R) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 073 on DB={$dbName}: state={$state} changed={$changed} changed_orders=" . ($changed > 0 ? 1 : 0)
    . ' trench_rows=' . count($res['trench']) . ' archived=' . count($res['archived']) . ' replaced=' . count($res['replaced'])
    . ' engine=' . ($res['engine'] === null ? 'no' : 'yes') . ' source_refs=' . count($res['refs']) . ' engine_notes=' . count($res['notes'])
    . ' total_before=' . number_format($before[$woId][0], 2, '.', '') . ' total_after=' . number_format($after[$woId][0], 2, '.', '')
    . ' consultant_before=' . number_format($before[$woId][1], 2, '.', '') . ' consultant_after=' . number_format($after[$woId][1], 2, '.', '') . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
