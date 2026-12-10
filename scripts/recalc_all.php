<?php
declare(strict_types=1);

/**
 * RN-050: system-wide recalculation after an engine / rule change — every BOQ order not approved / not delivered is
 * recalculated (TrenchCalcEngine::calculateAndSyncBoq, only for orders with trench rows and only when the generated rows
 * would change) and its rules re-evaluated (kept only when the findings changed — same SAVEPOINT pattern as migration 011).
 *
 * Usage: php scripts/recalc_all.php --dry-run|--apply [--label=<batch>] [--db=<name>] [--confirm=APPLY-MI_PRO]
 *            [--reasons=<json file | inline json>] [--backup-verified=<backup .sql>] [--report-dir=<dir>]
 *   scope      work_orders: deleted_at IS NULL, BOQ scope (WorkOrderRepository::boqScopeSql), and NOT approved /
 *              delivered (review of the batch-1 gate, M2): status = 'approved', OR a row in wo_versions (an approved
 *              version), OR wo_financial_lifecycle.collection_status <> 'pending' (certified / invoiced / collected) —
 *              those orders are never recalculated nor re-evaluated (only checksummed, gate 1).
 *   excluded   RN-059 §1: an order with a trench row created before TrenchCalcEngine::PRE_GIT_TRENCH_ROWS_BEFORE (code
 *              older than git) is NOT recalculated — no sync, no archive; its numbers stay as they are. Its rules are
 *              re-evaluated (V-46 «يحتاج إعادة استخراج من المخطط»). Listed in the report «مستثناة (RN-059 §1)».
 *              Carve-out (RN-059 §1 «172، و74، و173 … تكمل الدفعة 1»): TrenchCalcEngine::PRE_GIT_CUTOFF_CARVE_OUT
 *              (252065378 = #74, 252107706 = #173) is never excluded — recalculated, every gate applies, no V-46.
 *   --dry-run  everything reported and rolled back (nothing changes).
 *   --apply    two separate commits (M4): (A) the BOQ recalculation — only when every money gate passes; (B) the rules
 *              re-evaluation of every order in scope (excluded ones included) — committed on its own, whatever gate A
 *              said. --apply runs freely on a mipro_test* DB only; any other DB (the live mi_pro included, any letter
 *              case) needs --confirm=APPLY-MI_PRO and first takes a verified backup (ApplyGuard, like
 *              scripts/import_horus_review.php; a --backup-verified file must be at most 30 minutes old).
 *   --reasons  {"<wo_number or order id>": {"reason": "<text>", "expected_before": <contractor total>,
 *              "expected_after": <contractor total>}, …} — the reason of an order a money gate stopped. It counts only
 *              when the order's actual contractor total before / after equals expected_before / expected_after within
 *              RECALC_REASON_TOLERANCE_SAR (review of the batch-1 gate, MEDIUM 1); a plain string, a missing expected
 *              value or a different figure = no reason (exit 4, the report shows the expected vs the actual figures).
 *   --label    report name: docs/reports/recalc_<label>.md (default <db>_<dryrun|apply>).
 * Gates of A (a failed gate rolls A back):
 *   (1) approved / delivered orders unchanged — checksum of their BOQ items (and totals) before / after (also after B);
 *   (2) a contractor OR consultant total moved more than ±30 %            → the order needs a reason;
 *   (3) a contractor total moved more than RECALC_GATE_ABS_SAR (absolute) → the order needs a reason (HIGH 1);
 *   (4) an item of a changed order is priced from a code that resolves to more than one catalog row with different
 *       prices for the order's year (CatalogRepository::ambiguousRowsForCode, e.g. 2021 306010004 → rows 422 / 423)
 *       → listed, the order needs a reason (HIGH 1);
 *   (5) one item (item code) moved more than RECALC_GATE_ABS_SAR (absolute — an item added or removed counts with its
 *       whole value) → the order needs a reason, even when the order's net change is small (MEDIUM 2).
 * G-1 (REPORT ONLY, not a gate — owner 2026-12-10: «لو أصلحنا خطأ فطبيعي المبلغ يزيد أو ينقص، المهم الإصلاح يغير النتايج
 *   إلى الصح»): for every changed order the report lists each changed item code (qty before → after, contractor line
 *   total before → after) and the lines behind it — added / removed / changed, each with its source_ref (after; a removed
 *   line: before). A line with no source (NULL / empty, or the engine mark «توليد آلي بقواعد الحفريات» with no rule tag)
 *   is counted and marked «مفيش مصدر»: no exit code, no reason needed, the gates above unchanged. Summary tokens
 *   g1_lines=<n> g1_no_source=<n>.
 * Exit: 0 = gates pass (dry-run done / applied); 3 = an approved / delivered order changed (A rolled back);
 *       4 = an order a money gate stopped has no reason (A rolled back); 1 = refused / failed (nothing changed).
 */

$root = dirname(__DIR__);
require_once $root . '/src/bootstrap.php';

use MiPro\ApplyGuard;
use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;
use MiPro\WorkOrderRepository;

const RECALC_MIGRATION = 'recalc_all';
/** RN-050 guard: a total moving more than ±30 % needs a reason (contractor and consultant). */
const RECALC_GATE_PCT = 30.0;
/** Review of the batch-1 gate (HIGH 1): a contractor total moving more than this (SAR, absolute) needs a reason. */
const RECALC_GATE_ABS_SAR = 50000.0;
/** MEDIUM 1: a reason's expected_before / expected_after must equal the actual contractor totals within this (SAR). */
const RECALC_REASON_TOLERANCE_SAR = 0.01;

$opts = [];
foreach (array_slice($argv ?? [], 1) as $a) {
    if (preg_match('/^--([a-z\-]+)(?:=(.*))?$/s', (string)$a, $m) !== 1) {
        fwrite(STDERR, "REFUSED: unknown argument «{$a}».\n");
        exit(1);
    }
    $opts[$m[1]] = $m[2] ?? true;
}
foreach (array_keys($opts) as $k) {
    if (!in_array($k, ['dry-run', 'apply', 'label', 'db', 'confirm', 'reasons', 'backup-verified', 'report-dir'], true)) {
        fwrite(STDERR, "REFUSED: unknown option --{$k}.\n");
        exit(1);
    }
}
$apply = isset($opts['apply']);
if ($apply === isset($opts['dry-run'])) {
    fwrite(STDERR, "Usage: php scripts/recalc_all.php --dry-run|--apply [--label=<batch>] [--db=<name>] [--confirm=APPLY-MI_PRO] [--reasons=<json>] [--backup-verified=<file>] [--report-dir=<dir>]\n");
    exit(1);
}
$config = require $root . '/config/config.php';
$db = isset($opts['db']) && is_string($opts['db']) ? trim($opts['db']) : (string)$config['db']['name'];
if (preg_match('/^[A-Za-z0-9_]+$/', $db) !== 1) {
    fwrite(STDERR, "REFUSED: bad database name «{$db}».\n");
    exit(1);
}
$refusal = ApplyGuard::refusal($db, $apply, is_string($opts['confirm'] ?? null) ? $opts['confirm'] : '');
if ($refusal !== null) {
    fwrite(STDERR, $refusal . "\n");
    exit(1);
}
$label = isset($opts['label']) && is_string($opts['label']) ? trim($opts['label']) : ApplyGuard::fileTag($db) . '_' . ($apply ? 'apply' : 'dryrun');
if (preg_match('/^[A-Za-z0-9_\-]+$/', $label) !== 1) {
    fwrite(STDERR, "REFUSED: bad label «{$label}» (letters, digits, _ and - only).\n");
    exit(1);
}
$reasons = [];
if (isset($opts['reasons']) && is_string($opts['reasons']) && trim($opts['reasons']) !== '') {
    $raw = is_file($opts['reasons']) ? (string)file_get_contents($opts['reasons']) : $opts['reasons'];
    $dec = json_decode($raw, true);
    if (!is_array($dec)) {
        fwrite(STDERR, "REFUSED: --reasons is not a JSON object.\n");
        exit(1);
    }
    foreach ($dec as $k => $v) {
        // MEDIUM 1: {"reason", "expected_before", "expected_after"}; a plain string is kept only to be reported as
        // «no expected figures» (it never passes a gate)
        if (is_array($v) && is_string($v['reason'] ?? null) && trim($v['reason']) !== '') {
            $num = static fn($x): ?float => is_int($x) || is_float($x) || (is_string($x) && is_numeric($x)) ? round((float)$x, 2) : null;
            $reasons[(string)$k] = ['reason' => trim($v['reason']), 'before' => $num($v['expected_before'] ?? null), 'after' => $num($v['expected_after'] ?? null)];
        } elseif (is_string($v) && trim($v) !== '') {
            $reasons[(string)$k] = ['reason' => trim($v), 'before' => null, 'after' => null];
        }
    }
}
$reportDir = isset($opts['report-dir']) && is_string($opts['report-dir']) ? rtrim($opts['report-dir'], '\\/') : $root . '/docs/reports';

$config['db']['name'] = $db;
try {
    $pdo = Database::connect($config['db']);
    $backup = null;
    if (ApplyGuard::needsBackup($db, $apply)) {
        $backup = ApplyGuard::backupBeforeApply($pdo, $config['db'], $root, 'recalc_all label=' . $label,
            is_string($opts['backup-verified'] ?? null) ? $opts['backup-verified'] : null);
        echo 'BACKUP ' . ($backup['reused'] ? 'reused (verified by the batch runner)' : 'taken + restore-tested') . ": {$backup['file']} sha256={$backup['sha256']}\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'REFUSED (nothing changed): ' . $e->getMessage() . "\n");
    exit(1);
}

$scopeSql = WorkOrderRepository::boqScopeSql('wo');
// M2: approved / delivered = status approved, or an approved version (wo_versions), or a certificate / invoice /
// collection on its financial lifecycle — never recalculated, never re-evaluated here
$lockedSql = "(wo.status = 'approved' OR EXISTS (SELECT 1 FROM wo_versions v WHERE v.work_order_id = wo.id)"
    . " OR EXISTS (SELECT 1 FROM wo_financial_lifecycle f WHERE f.work_order_id = wo.id AND f.collection_status <> 'pending'))";
/** Checksum of the approved / delivered orders: their BOQ items and stored totals (gate 1). */
$approvedChecksum = static function () use ($pdo, $scopeSql, $lockedSql): array {
    $ids = $pdo->query("SELECT wo.id FROM work_orders wo WHERE wo.deleted_at IS NULL AND {$scopeSql} AND {$lockedSql} ORDER BY wo.id")->fetchAll(PDO::FETCH_COLUMN);
    $items = $pdo->prepare('SELECT id, item_code, quantity, contractor_unit_price, consultant_unit_price, contractor_line_total, consultant_line_total, verification_state, contract_item_id, source_ref FROM wo_boq_items WHERE work_order_id = :id ORDER BY id');
    $tot = $pdo->prepare('SELECT contractor_total, consultant_total, readiness_score FROM work_orders WHERE id = :id');
    $out = [];
    foreach ($ids as $id) {
        $items->execute([':id' => $id]);
        $tot->execute([':id' => $id]);
        $out[(int)$id] = hash('sha256', json_encode([$items->fetchAll(PDO::FETCH_NUM), $tot->fetch(PDO::FETCH_NUM)], JSON_UNESCAPED_UNICODE));
    }
    return $out;
};
$changedIds = static function (array $before, array $after): array {
    $out = [];
    foreach ($before + $after as $aid => $_) {
        if (($before[$aid] ?? null) !== ($after[$aid] ?? null)) {
            $out[] = (int)$aid;
        }
    }
    return $out;
};
$warnSig = static function (int $id) use ($pdo): string {
    $w = $pdo->prepare('SELECT rule_code, severity, title, message FROM wo_warnings WHERE work_order_id = :id ORDER BY rule_code, severity, title, message');
    $w->execute([':id' => $id]);
    $s = $pdo->prepare('SELECT readiness_score FROM work_orders WHERE id = :id');
    $s->execute([':id' => $id]);
    return md5(json_encode([$w->fetchAll(PDO::FETCH_NUM), (string)$s->fetchColumn()], JSON_UNESCAPED_UNICODE));
};
$snapshot = static function (int $id) use ($pdo): array {
    $o = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $o->execute([':id' => $id]);
    $t = $o->fetch(PDO::FETCH_ASSOC) ?: [];
    // decision D4 (panel 13a): the per-item figures are the counted lines' (a line out of the totals is not billed)
    static $counted = null;
    $counted ??= (new \MiPro\BoqRepository($pdo))->hasExcludedColumn() ? ' AND ' . \MiPro\CalculationEngine::countedSql() : '';
    $q = $pdo->prepare("SELECT id, item_code, quantity, contractor_line_total, source_ref FROM wo_boq_items WHERE work_order_id = :id{$counted} ORDER BY id");
    $q->execute([':id' => $id]);
    $codes = [];
    $rows = []; // G-1: the counted lines one by one (id => code / qty / amount / source_ref), to name the lines that changed
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $c = (string)$r['item_code'];
        $codes[$c] ??= ['qty' => 0.0, 'amt' => 0.0];
        $codes[$c]['qty'] += (float)$r['quantity'];
        $codes[$c]['amt'] += (float)$r['contractor_line_total'];
        $rows[(int)$r['id']] = ['code' => $c, 'qty' => round((float)$r['quantity'], 3), 'amt' => round((float)$r['contractor_line_total'], 2),
            'ref' => $r['source_ref'] === null ? null : trim((string)$r['source_ref'])];
    }
    foreach ($codes as $c => $v) {
        $codes[$c] = ['qty' => round($v['qty'], 3), 'amt' => round($v['amt'], 2)];
    }
    return ['total' => round((float)($t['contractor_total'] ?? 0), 2), 'consultant' => round((float)($t['consultant_total'] ?? 0), 2), 'codes' => $codes, 'rows' => $rows];
};
/**
 * G-1 (report only — owner 2026-12-10: «لو أصلحنا خطأ فطبيعي المبلغ يزيد أو ينقص، المهم الإصلاح يغير النتايج إلى الصح»):
 * the source of a changed line. Empty / NULL = no source; the engine's own mark with no rule tag after it
 * («توليد آلي بقواعد الحفريات» alone) = no source either (the rule tag R-xx IS the engine line's source).
 */
$hasSource = static fn(?string $ref): bool => $ref !== null && trim($ref) !== '' && trim($ref) !== TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF;
/**
 * G-1: the lines behind one changed item code — added (a row id only after), removed (only before) or changed (same id,
 * other quantity / amount); each with the source_ref after (a removed line: before). Rows of the code that did not move
 * are not listed (an untouched hand line without a source is not this batch's change).
 */
$changedLines = static function (array $before, array $after, string $code) use ($hasSource): array {
    $out = [];
    foreach ($before['rows'] + $after['rows'] as $rid => $_) {
        $b = $before['rows'][$rid] ?? null;
        $a = $after['rows'][$rid] ?? null;
        if (($b['code'] ?? $a['code']) !== $code && ($a['code'] ?? $b['code']) !== $code) {
            continue;
        }
        if ($b !== null && $a !== null && abs($a['qty'] - $b['qty']) < 0.0005 && abs($a['amt'] - $b['amt']) < 0.005 && $a['code'] === $b['code']) {
            continue;
        }
        $kind = $b === null ? 'added' : ($a === null ? 'removed' : 'changed');
        $ref = $kind === 'removed' ? $b['ref'] : $a['ref'];
        $out[] = ['row' => (int)$rid, 'kind' => $kind, 'ref' => $ref, 'sourced' => $hasSource($ref)];
    }
    return $out;
};
$pctOf = static fn(float $before, float $after): float => $before > 0 ? round(($after - $before) / $before * 100, 2) : ($after > 0 ? INF : 0.0);

$scope = $pdo->query("SELECT wo.id, wo.wo_number, wo.status, wo.created_by, wo.contractor_total FROM work_orders wo WHERE wo.deleted_at IS NULL AND {$scopeSql} AND NOT {$lockedSql} ORDER BY wo.id")->fetchAll(PDO::FETCH_ASSOC);
// RN-059 §1: orders with a trench row older than git — kept as they are (no sync, no archive)
$preGit = [];
$pg = $pdo->prepare('SELECT t.work_order_id, w.wo_number, COUNT(*) AS n, MIN(t.created_at) AS first_at FROM wo_trench_rows t JOIN work_orders w ON w.id = t.work_order_id WHERE t.created_at < :cut GROUP BY t.work_order_id, w.wo_number');
$pg->execute([':cut' => TrenchCalcEngine::PRE_GIT_TRENCH_ROWS_BEFORE]);
foreach ($pg->fetchAll(PDO::FETCH_ASSOC) as $r) {
    if (TrenchCalcEngine::isPreGitCarveOut((string)$r['wo_number'])) {
        continue; // RN-059 §1 carve-out (74, 173): «تكمل الدفعة 1» — recalculated, gates apply
    }
    $preGit[(int)$r['work_order_id']] = ['rows' => (int)$r['n'], 'first_at' => (string)$r['first_at']];
}
$catalog = new CatalogRepository($pdo);
$engine = new TrenchCalcEngine($pdo, $catalog, new BoqRepository($pdo));
$rules = new RulesEngine($pdo);
$audit = new AuditLogger($pdo);
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 0);
$lockedCount = (int)$pdo->query("SELECT COUNT(*) FROM work_orders wo WHERE wo.deleted_at IS NULL AND {$scopeSql} AND {$lockedSql}")->fetchColumn();

$res = ['scope' => count($scope), 'excluded' => [], 'synced' => [], 'rules_changed' => [], 'orders' => [], 'manual_kept' => [], 'catalog' => []];
$orderRow = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id');
$itemCodes = $pdo->prepare('SELECT DISTINCT item_code, contract_item_id FROM wo_boq_items WHERE work_order_id = :id ORDER BY item_code');
$approvedBefore = $approvedChecksum();

// ---- (A) the BOQ recalculation — one transaction, committed only when every money gate passes
$pdo->beginTransaction();
try {
    foreach ($scope as $o) {
        $id = (int)$o['id'];
        if (isset($preGit[$id])) {
            $res['excluded'][$id] = $preGit[$id] + ['wo_number' => (string)$o['wo_number'], 'total' => round((float)$o['contractor_total'], 2)];
            continue;
        }
        $plan = $engine->boqSyncPlan($id);
        if (!$plan['differs']) {
            continue;
        }
        $before = $snapshot($id);
        $sync = $engine->calculateAndSyncBoq($id, (int)($o['created_by'] ?? 0) ?: $adminId, RECALC_MIGRATION);
        $res['synced'][] = $id;
        foreach ((array)($sync['manual_kept'] ?? []) as $mk) {
            $res['manual_kept'][] = $mk + ['order_id' => $id, 'wo_number' => (string)$o['wo_number']];
        }
        $after = $snapshot($id);
        $changes = [];
        foreach (array_unique(array_merge(array_keys($before['codes']), array_keys($after['codes']))) as $code) {
            $b = $before['codes'][$code] ?? ['qty' => 0.0, 'amt' => 0.0];
            $a = $after['codes'][$code] ?? ['qty' => 0.0, 'amt' => 0.0];
            if (abs($a['qty'] - $b['qty']) > 0.0005 || abs($a['amt'] - $b['amt']) > 0.005) {
                $changes[] = ['code' => (string)$code, 'qty_before' => $b['qty'], 'qty_after' => $a['qty'], 'amt_delta' => round($a['amt'] - $b['amt'], 2),
                    'amt_before' => $b['amt'], 'amt_after' => $a['amt'], 'lines' => $changedLines($before, $after, (string)$code)];
            }
        }
        usort($changes, static fn(array $x, array $y): int => abs($y['amt_delta']) <=> abs($x['amt_delta']));
        $totalsChanged = abs($after['total'] - $before['total']) > 0.005 || abs($after['consultant'] - $before['consultant']) > 0.005 || $changes !== [];
        $res['orders'][$id] = [
            'wo_number' => (string)$o['wo_number'], 'synced' => true, 'rules_changed' => false,
            'before' => $before['total'], 'after' => $after['total'], 'pct' => $pctOf($before['total'], $after['total']),
            'cons_before' => $before['consultant'], 'cons_after' => $after['consultant'], 'cons_pct' => $pctOf($before['consultant'], $after['consultant']),
            'delta' => round($after['total'] - $before['total'], 2), 'top' => array_slice($changes, 0, 3), 'totals_changed' => $totalsChanged,
            'changes' => $changes, // G-1: every changed item code with its lines (report only)
            // gate 5: every item code whose value moved more than the absolute limit (added / removed = its whole value)
            'big_items' => array_values(array_filter($changes, static fn(array $c): bool => abs($c['amt_delta']) > RECALC_GATE_ABS_SAR)),
        ];
        // gate 4: the order's items priced from a code with more than one catalog row (different prices) for its year
        if ($totalsChanged) {
            $orderRow->execute([':id' => $id]);
            $year = CatalogRepository::detectPriceYear($orderRow->fetch(PDO::FETCH_ASSOC) ?: []);
            $itemCodes->execute([':id' => $id]);
            foreach ($itemCodes->fetchAll(PDO::FETCH_ASSOC) as $ic) {
                $amb = $catalog->ambiguousRowsForCode((string)$ic['item_code'], $year);
                if ($amb !== []) {
                    $res['catalog'][$id][] = ['code' => (string)$ic['item_code'], 'year' => $year, 'linked' => $ic['contract_item_id'] === null ? null : (int)$ic['contract_item_id'], 'rows' => $amb];
                }
            }
        }
        $audit->log($id, 'data.recalc_all', null, 'system',
            ['contractor_total' => $before['total'], 'consultant_total' => $before['consultant']],
            ['contractor_total' => $after['total'], 'consultant_total' => $after['consultant'], 'label' => $label,
                'top_changes' => array_map(static fn(array $c): array => array_intersect_key($c, ['code' => 1, 'qty_before' => 1, 'qty_after' => 1, 'amt_delta' => 1]), array_slice($changes, 0, 3))],
            "RN-050 — إعادة حساب شاملة ({$label}): المقايسة اتحسبت من صفوف الحفر بالمحرك الحالي");
    }

    // money gates
    $approvedChanged = $changedIds($approvedBefore, $approvedChecksum());
    $need = []; // order id => list of gate names that stopped it
    foreach ($res['orders'] as $id => $r) {
        if (is_infinite($r['pct']) || abs($r['pct']) > RECALC_GATE_PCT || is_infinite($r['cons_pct']) || abs($r['cons_pct']) > RECALC_GATE_PCT) {
            $need[$id][] = '±' . (int)RECALC_GATE_PCT . '%';
        }
        if (abs($r['delta']) > RECALC_GATE_ABS_SAR) {
            $need[$id][] = '> ' . number_format(RECALC_GATE_ABS_SAR, 0) . ' ر.س';
        }
        if (isset($res['catalog'][$id])) {
            $need[$id][] = 'تعارض الكتالوج';
        }
        if (($r['big_items'] ?? []) !== []) {
            $need[$id][] = 'بند > ' . number_format(RECALC_GATE_ABS_SAR, 0) . ' ر.س';
        }
    }
    // MEDIUM 1: a reason counts only when its expected figures are the actual ones (± RECALC_REASON_TOLERANCE_SAR)
    $reasonEntry = static fn(int $id): ?array => $reasons[$res['orders'][$id]['wo_number']] ?? $reasons[(string)$id] ?? null;
    $reasonMismatch = static function (int $id) use ($reasonEntry, &$res): ?string {
        $e = $reasonEntry($id);
        if ($e === null) {
            return null;
        }
        $r = $res['orders'][$id];
        if ($e['before'] === null || $e['after'] === null) {
            return 'السبب مالوش expected_before / expected_after';
        }
        if (abs($e['before'] - $r['before']) > RECALC_REASON_TOLERANCE_SAR + 1e-6 || abs($e['after'] - $r['after']) > RECALC_REASON_TOLERANCE_SAR + 1e-6) {
            return 'الأرقام مش مطابقة: المتوقع ' . number_format($e['before'], 2) . ' ← ' . number_format($e['after'], 2)
                . '، والفعلي ' . number_format($r['before'], 2) . ' ← ' . number_format($r['after'], 2);
        }
        return null;
    };
    $reasonOf = static function (int $id) use ($reasonEntry, $reasonMismatch): ?string {
        $e = $reasonEntry($id);
        return $e === null || $reasonMismatch($id) !== null ? null : $e['reason'];
    };
    $noReason = array_values(array_filter(array_keys($need), static fn(int $id): bool => $reasonOf($id) === null));
    $gateFlag = static fn(string $g): array => array_keys(array_filter($need, static fn(array $gs): bool => in_array($g, $gs, true)));
    $exit = $approvedChanged !== [] ? 3 : ($noReason !== [] ? 4 : 0);
    $moneyCommitted = $apply && $exit === 0;
    if ($moneyCommitted) {
        $pdo->commit();
    } else {
        $pdo->rollBack();
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'FAILED (rolled back, nothing changed): ' . $e->getMessage() . "\n");
    exit(1);
}

// ---- (B) the rules re-evaluation of every order in scope (RN-059 §1 excluded ones included) — its own commit (M4)
$rulesCommitted = false;
$approvedChangedB = [];
$pdo->beginTransaction();
try {
    foreach ($scope as $o) {
        $id = (int)$o['id'];
        $w0 = $warnSig($id);
        $pdo->exec('SAVEPOINT recalc_rules');
        $rules->evaluate($id);
        if ($warnSig($id) !== $w0) {
            $pdo->exec('RELEASE SAVEPOINT recalc_rules');
            $res['rules_changed'][] = $id;
            if (!isset($res['orders'][$id])) {
                $t = round((float)$o['contractor_total'], 2);
                $res['orders'][$id] = ['wo_number' => (string)$o['wo_number'], 'synced' => false, 'rules_changed' => true, 'before' => $t, 'after' => $t,
                    'pct' => 0.0, 'cons_pct' => 0.0, 'delta' => 0.0, 'top' => [], 'totals_changed' => false];
            } else {
                $res['orders'][$id]['rules_changed'] = true;
            }
        } else {
            $pdo->exec('ROLLBACK TO SAVEPOINT recalc_rules'); // same findings → stored rows untouched (idempotent)
        }
    }
    $approvedChangedB = $changedIds($approvedBefore, $approvedChecksum());
    if ($apply && $approvedChangedB === []) {
        $pdo->commit();
        $rulesCommitted = true;
    } else {
        $pdo->rollBack();
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'FAILED in the rules re-evaluation (rules rolled back; the BOQ recalculation ' . ($moneyCommitted ? 'WAS committed' : 'was rolled back') . '): ' . $e->getMessage() . "\n");
    exit(1);
}
if ($approvedChangedB !== [] && $exit === 0) {
    $exit = 3;
}
ksort($res['orders']);

$changedOrders = array_filter($res['orders'], static fn(array $r): bool => $r['totals_changed']);
$sumBefore = round(array_sum(array_column($changedOrders, 'before')), 2);
$sumAfter = round(array_sum(array_column($changedOrders, 'after')), 2);
$excludedTotal = round(array_sum(array_column($res['excluded'], 'total')), 2);
// G-1 (report only): every line of a changed order that was added / removed / changed, and those without a source
$g1Lines = 0;
$g1NoSource = 0;
foreach ($changedOrders as $r) {
    foreach ($r['changes'] ?? [] as $c) {
        foreach ($c['lines'] as $ln) {
            $g1Lines++;
            $g1NoSource += $ln['sourced'] ? 0 : 1;
        }
    }
}
$fmt = static fn(float $v): string => number_format($v, 2);
$fmtPct = static fn(float $p): string => is_infinite($p) ? '∞' : (($p > 0 ? '+' : '') . number_format($p, 2) . '%');
$gateTxt = static function (array $ids) use ($reasonOf): string {
    if ($ids === []) {
        return 'OK';
    }
    $miss = count(array_filter($ids, static fn(int $id): bool => $reasonOf($id) === null));
    return $miss === 0 ? 'OK(' . count($ids) . ' with reason)' : 'FAIL(' . $miss . ' without reason)';
};
$g30 = $gateFlag('±' . (int)RECALC_GATE_PCT . '%');
$g50 = $gateFlag('> ' . number_format(RECALC_GATE_ABS_SAR, 0) . ' ر.س');
$gCat = $gateFlag('تعارض الكتالوج');
$gItem = $gateFlag('بند > ' . number_format(RECALC_GATE_ABS_SAR, 0) . ' ر.س');
$allApprovedChanged = array_values(array_unique(array_merge($approvedChanged, $approvedChangedB)));
$mode = $apply ? ($exit === 0 ? 'APPLIED' : 'REFUSED (gate failed, recalculation rolled back' . ($rulesCommitted ? '; rules committed' : '') . ')') : 'DRY-RUN (rolled back)';
$summary = "RECALC {$mode} on DB={$db} label={$label}: scope={$res['scope']} excluded=" . count($res['excluded']) . ' synced=' . count($res['synced'])
    . ' changed_orders=' . count($changedOrders) . ' rules_changed=' . count($res['rules_changed'])
    . " total_before={$sumBefore} total_after={$sumAfter} gate_approved=" . ($allApprovedChanged === [] ? 'OK' : 'FAIL(' . implode(',', $allApprovedChanged) . ')')
    . ' gate_30pct=' . $gateTxt($g30) . ' gate_50k=' . $gateTxt($g50) . ' gate_catalog=' . $gateTxt($gCat) . ' gate_item50k=' . $gateTxt($gItem)
    . " g1_lines={$g1Lines} g1_no_source={$g1NoSource}"
    . ' money=' . ($moneyCommitted ? 'committed' : 'rolled_back') . ' rules=' . ($rulesCommitted ? 'committed' : 'rolled_back');
$gateRow = static function (array $ids, string $none) use ($reasonOf): string {
    if ($ids === []) {
        return 'نجحت (' . $none . ')';
    }
    $miss = count(array_filter($ids, static fn(int $id): bool => $reasonOf($id) === null));
    return $miss === 0 ? 'نجحت (' . count($ids) . ' بسبب مكتوب)' : 'فشلت: ' . $miss . ' من غير سبب';
};

$L = [
    '# إعادة الحساب الشاملة (RN-050) — ' . $label,
    '',
    '- القاعدة: `' . $db . '` — ' . date('Y-m-d H:i') . ' — الوضع: ' . ($apply ? 'تطبيق' : 'dry-run (اترجع، ولا حاجة اتغيرت)'),
    '- النطاق: أوامر المقايسة غير المعتمدة / غير المتسلّمة وغير المحذوفة: ' . $res['scope'] . ' أمر (معتمد / متسلّم برّه النطاق: ' . $lockedCount
        . ') — مستثناة (RN-059 §1): ' . count($res['excluded']) . ' — اتعاد حساب مقايستها من صفوف الحفر: ' . count($res['synced'])
        . ' — اتغيرت ملاحظاتها: ' . count($res['rules_changed']),
    '- النسخة الاحتياطية قبل التطبيق: ' . ($backup === null ? ($apply ? 'مش مطلوبة (قاعدة اختبار mipro_test*)' : 'مش مطلوبة (dry-run)')
        : '`' . $backup['file'] . '` (SHA-256 `' . $backup['sha256'] . '`) — ' . $backup['report']),
    '- الحفظ: إعادة الحساب (A) ' . ($moneyCommitted ? 'اتحفظت' : 'اترجعت') . ' — تقييم القواعد (B، commit لوحده) ' . ($rulesCommitted ? 'اتحفظ' : 'اترجع'),
    '- سطر النتيجة: `' . $summary . '`',
    '',
    '## الملخص',
    '',
    '| البند | القيمة |',
    '|---|---|',
    '| أوامر اتغيرت مقايستها | ' . count($changedOrders) . ' |',
    '| مجموع إجماليها قبل | ' . $fmt($sumBefore) . ' |',
    '| مجموع إجماليها بعد | ' . $fmt($sumAfter) . ' |',
    '| أوامر مستثناة (RN-059 §1) — أرقامها ما اتلمستش | ' . count($res['excluded']) . ' (مجموع إجماليها ' . $fmt($excludedTotal) . ') |',
    '| بوابة 1: الأوامر المعتمدة ما اتغيرتش (checksum) | ' . ($allApprovedChanged === [] ? 'نجحت (' . count($approvedBefore) . ' أمر معتمد)' : 'فشلت: ' . implode('، ', $allApprovedChanged)) . ' |',
    '| بوابة 2: تغيّر أكتر من ±' . (int)RECALC_GATE_PCT . '% (المقاول أو الاستشاري) له سبب | ' . $gateRow($g30, 'مفيش') . ' |',
    '| بوابة 3: تغيّر أكتر من ' . number_format(RECALC_GATE_ABS_SAR, 0) . ' ر.س (مطلق) له سبب | ' . $gateRow($g50, 'مفيش') . ' |',
    '| بوابة 4: بند متسعّر من كود ليه أكتر من صف كتالوج بأسعار مختلفة له سبب | ' . $gateRow($gCat, 'مفيش') . ' |',
    '| بوابة 5: بند واحد اتغير أكتر من ' . number_format(RECALC_GATE_ABS_SAR, 0) . ' ر.س (أو اتضاف / اتشال بالقيمة دي) له سبب | ' . $gateRow($gItem, 'مفيش') . ' |',
    '| مطابقة أرقام الأسباب (expected_before / expected_after ± ' . RECALC_REASON_TOLERANCE_SAR . ') | ' . ($need === [] ? 'مفيش أسباب مطلوبة'
        : count(array_filter(array_keys($need), static fn(int $id): bool => $reasonEntry($id) !== null && $reasonMismatch($id) === null)) . ' مطابق من ' . count($need)) . ' |',
    '| G-1 (تقرير بس، مش بوابة): سطور اتضافت / اتشالت / اتغيرت في الأوامر اللي اتغيرت — منها من غير مصدر | ' . $g1Lines . ' — من غير مصدر: ' . $g1NoSource . ' |',
    '| كود الخروج | ' . $exit . ' |',
    '',
    '## الأوامر',
    '',
    '| الأمر | قبل | بعد | التغير | أكبر 3 تغييرات (البند: كمية قبل ← بعد) |',
    '|---|---:|---:|---:|---|',
];
foreach ($res['orders'] as $id => $r) {
    $top = implode('<br>', array_map(static fn(array $c): string => '`' . $c['code'] . '`: ' . $c['qty_before'] . ' ← ' . $c['qty_after'], $r['top']));
    $L[] = '| ' . $r['wo_number'] . ' (#' . $id . ')' . ($r['synced'] ? '' : ' — ملاحظات بس') . ' | ' . $fmt($r['before']) . ' | ' . $fmt($r['after']) . ' | ' . $fmtPct($r['pct']) . ' | ' . ($top !== '' ? $top : '—') . ' |';
}
if ($res['orders'] === []) {
    $L[] = '| — | — | — | — | ولا أمر اتغير |';
}
$L[] = '';
$L[] = '## السطور اللي اتغيرت ومصدرها (G-1 — تقرير بس)';
$L[] = '';
$L[] = 'لكل أمر اتغيرت مقايسته: كل بند اتغير، الكمية والإجمالي (المقاول) قبل ← بعد، والسطور ورا التغيير ومصدرها (source_ref بعد التغيير؛ السطر اللي اتشال: قبله). '
    . 'السطر من غير مصدر ملاحظة بس: مش بوابة، ومالوش كود خروج ولا محتاج سبب (المالك 2026-12-10: «لو أصلحنا خطأ فطبيعي المبلغ يزيد أو ينقص، المهم الإصلاح يغير النتايج إلى الصح»). '
    . 'مصدر سطر المحرك = علامة الحفريات ومعاها القاعدة (R-xx)؛ العلامة لوحدها من غير قاعدة = من غير مصدر. السطور: **' . $g1Lines . '** — من غير مصدر: **' . $g1NoSource . '**.';
$L[] = '';
if ($changedOrders === []) {
    $L[] = 'مفيش أمر اتغيرت مقايسته.';
} else {
    $L[] = '| الأمر | البند | الكمية قبل ← بعد | إجمالي المقاول قبل ← بعد | السطور (صف: نوع — المصدر) |';
    $L[] = '|---|---|---|---|---|';
    $kindAr = ['added' => 'اتضاف', 'removed' => 'اتشال', 'changed' => 'اتغير'];
    foreach ($changedOrders as $id => $r) {
        foreach ($r['changes'] ?? [] as $c) {
            $lines = implode('<br>', array_map(static fn(array $ln): string => '#' . $ln['row'] . ': ' . $kindAr[$ln['kind']] . ' — '
                . ($ln['sourced'] ? '`' . str_replace('|', '/', (string)$ln['ref']) . '`' : '**مفيش مصدر**' . ($ln['ref'] !== null && $ln['ref'] !== '' ? ' (`' . str_replace('|', '/', $ln['ref']) . '`)' : '')), $c['lines']));
            $L[] = '| ' . $r['wo_number'] . ' (#' . $id . ') | `' . $c['code'] . '` | ' . $c['qty_before'] . ' ← ' . $c['qty_after'] . ' | '
                . $fmt($c['amt_before']) . ' ← ' . $fmt($c['amt_after']) . ' | ' . ($lines !== '' ? $lines : '—') . ' |';
        }
    }
}
$L[] = '';
$L[] = '## مستثناة (RN-059 §1)';
$L[] = '';
$L[] = 'أوامر فيها صفوف حفر اتعملت قبل `' . TrenchCalcEngine::PRE_GIT_TRENCH_ROWS_BEFORE . '` (أول commit `4eb3f22` — كود أقدم من git): ما اتعملهاش إعادة حساب ولا أرشفة، وأرقامها زي ما هي، وعليها V-46 «يحتاج إعادة استخراج من المخطط». مش داخل فيها الأوامر المستثناة من الاستثناء بنص RN-059 §1 (' . implode('، ', TrenchCalcEngine::PRE_GIT_CUTOFF_CARVE_OUT) . ') — دول اتعاد حسابهم بالبوابات. العدد: **' . count($res['excluded']) . '**.';
$L[] = '';
if ($res['excluded'] === []) {
    $L[] = 'مفيش.';
} else {
    $L[] = '| الأمر | صفوف حفر قديمة | أقدم صف | الإجمالي (ثابت) |';
    $L[] = '|---|---:|---|---:|';
    foreach ($res['excluded'] as $id => $x) {
        $L[] = '| ' . $x['wo_number'] . ' (#' . $id . ') | ' . $x['rows'] . ' | ' . $x['first_at'] . ' | ' . $fmt($x['total']) . ' |';
    }
}
$L[] = '';
$L[] = '## أوامر تغيّرت أكتر من ±' . (int)RECALC_GATE_PCT . '% أو أكتر من ' . number_format(RECALC_GATE_ABS_SAR, 0) . ' ر.س أو فيها تعارض كتالوج أو بند اتغير أكتر من ' . number_format(RECALC_GATE_ABS_SAR, 0) . ' ر.س';
$L[] = '';
if ($need === []) {
    $L[] = 'مفيش.';
} else {
    $L[] = '| الأمر | قبل | بعد | التغير | البوابة | السبب |';
    $L[] = '|---|---:|---:|---:|---|---|';
    foreach ($need as $id => $gs) {
        $r = $res['orders'][$id];
        $reason = $reasonOf($id);
        $mis = $reasonMismatch($id);
        $big = implode('، ', array_map(static fn(array $c): string => '`' . $c['code'] . '` ' . ($c['amt_delta'] > 0 ? '+' : '') . number_format($c['amt_delta'], 2), $r['big_items'] ?? []));
        $L[] = '| ' . $r['wo_number'] . ' (#' . $id . ') | ' . $fmt($r['before']) . ' | ' . $fmt($r['after']) . ' | ' . $fmtPct($r['pct'])
            . ' (استشاري ' . $fmtPct($r['cons_pct']) . ') | ' . implode('، ', $gs) . ($big !== '' ? ' (' . $big . ')' : '') . ' | '
            . ($reason ?? ($mis !== null ? '**مفيش سبب صالح — البوابة فشلت: ' . $mis . '**' : '**مفيش سبب — البوابة فشلت**')) . ' |';
    }
}
$L[] = '';
$L[] = '## تعارض الكتالوج (بوابة 4)';
$L[] = '';
if ($res['catalog'] === []) {
    $L[] = 'مفيش.';
} else {
    $L[] = '| الأمر | البند (سنة الأسعار) | الصف المربوط | صفوف الكتالوج بنفس الكود (id: الكود — المقاول / الاستشاري) |';
    $L[] = '|---|---|---:|---|';
    foreach ($res['catalog'] as $id => $list) {
        foreach ($list as $c) {
            $L[] = '| ' . $res['orders'][$id]['wo_number'] . ' (#' . $id . ') | `' . $c['code'] . '` (' . $c['year'] . ') | ' . ($c['linked'] ?? '—') . ' | '
                . implode('<br>', array_map(static fn(array $r): string => $r['id'] . ': ' . $r['item_code'] . ' — ' . ($r['contractor'] ?? '—') . ' / ' . ($r['consultant'] ?? '—'), $c['rows'])) . ' |';
        }
    }
}
if ($res['manual_kept'] !== []) {
    $L[] = '';
    $L[] = '## بنود معدّلة يدوياً أو متراجعة اتسابت زي ما هي (اليدوي يحكم — M3، والمتراجع — R-04 قرار المالك 1 على ب2؛ سنة العقد بتحدد الكود والسعر — ق-و)';
    $L[] = '';
    $L[] = '| الأمر | البند (صف) | المحفوظ (يدوي / متراجع): كمية / سعر | المحرك: كمية / سعر | مختلف؟ |';
    $L[] = '|---|---|---|---|---|';
    foreach ($res['manual_kept'] as $mk) {
        $L[] = '| ' . $mk['wo_number'] . ' (#' . $mk['order_id'] . ') | `' . $mk['item_code'] . '` (#' . $mk['row_id'] . ')'
            . (is_array($mk['year_realigned'] ?? null) ? ' — سنة العقد: كان `' . $mk['year_realigned']['from_code'] . '` بسعر ' . ($mk['year_realigned']['from_contractor'] ?? '—') : '')
            . ' | ' . (($mk['kept_by'] ?? 'manual') === 'reviewed' ? 'متراجع ' : 'يدوي ') . $mk['quantity'] . ' / ' . ($mk['contractor'] ?? '—')
            . ' | ' . $mk['engine_quantity'] . ' / ' . ($mk['engine_contractor'] ?? '—') . ' | ' . ($mk['differs'] ? 'أيوه (V-47)' : 'لأ') . ' |';
    }
}
// R-07 clamp (coordinator 2026-12-10): «مصان» milling = max(0, pw − w) × L. Every in-scope segment with pw < w, with what
// the line was without the clamp ((pw − w) × L, a negative quantity) and with it (0 = no line). The engine never wrote a
// line for pw ≤ w (its condition was pw > w), so the clamp moves no money and no line — this section proves it per order.
$L[] = '';
$L[] = '## أوامر بيغيّرها الـ clamp (كشط مصان = max(0, العرض المصان − عرض الخندق) × الطول)';
$L[] = '';
$L[] = '| الأمر | الحالة | السطر | قبل الـ clamp ← بعده | المقطع (العرض المصان < عرض الخندق) |';
$L[] = '|---|---|---|---|---|';
$clampN = 0;
foreach ($pdo->query("SELECT id, wo_number, status FROM work_orders WHERE deleted_at IS NULL ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $co) {
    foreach (TrenchCalcEngine::calcRows($engine->listTrenchRows((int)$co['id'])) as $ct) {
        $cw = round(TrenchCalcEngine::lvWidth((int)$ct['lv_cables']) + TrenchCalcEngine::mvWidth((int)$ct['mv_cables']), 2);
        $cpw = (float)$ct['protected_width'];
        if ((string)$ct['street_layer'] !== 'إسفلتي مصان' || $cpw <= 1.0 || $cw <= 0 || $cpw >= $cw || (float)$ct['length_m'] <= 0) {
            continue;
        }
        $clampN++;
        $L[] = '| ' . $co['wo_number'] . ' (#' . $co['id'] . ') | ' . $co['status'] . (isset($preGit[(int)$co['id']]) || !in_array((int)$co['id'], array_map('intval', array_column($scope, 'id')), true) ? ' — برّه النطاق' : '')
            . ' | R-07 كشط مصان | ' . round(($cpw - $cw) * (float)$ct['length_m'], 2) . ' (من غير clamp؛ المحرك ما كانش بيكتبه) ← 0 (مفيش سطر) — مفيش تغيير فلوس'
            . ' | صف ' . $ct['id'] . ': ' . $cpw . ' م < ' . $cw . ' م × ' . (float)$ct['length_m'] . ' م |';
    }
}
if ($clampN === 0) {
    $L[] = '| — | — | — | مفيش مقطع العرض المصان فيه أقل من عرض الخندق — الـ clamp ما بيغيّرش أي أمر | — |';
}
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$out = $reportDir . '/recalc_' . $label . '.md';
file_put_contents($out, implode("\n", $L) . "\n");

echo $summary . "\n";
echo 'report: ' . $out . "\n";
exit($exit);
