<?php
declare(strict_types=1);

/**
 * RN-050: system-wide recalculation after an engine / rule change — every BOQ order not approved is recalculated
 * (TrenchCalcEngine::calculateAndSyncBoq, only for orders with trench rows and only when the generated rows would change)
 * and its rules re-evaluated (kept only when the findings changed — same SAVEPOINT pattern as migration 011).
 *
 * Usage: php scripts/recalc_all.php --dry-run|--apply [--label=<batch>] [--db=<name>] [--confirm=APPLY-MI_PRO]
 *            [--reasons=<json file | inline json>] [--backup-verified=<backup .sql>] [--report-dir=<dir>]
 *   scope      work_orders: status <> 'approved', deleted_at IS NULL, BOQ scope (WorkOrderRepository::boqScopeSql).
 *   --dry-run  everything in ONE transaction, reported, rolled back (nothing changes).
 *   --apply    commit — only when both gates pass. --apply runs freely on a mipro_test* DB only; any other DB (the live
 *              mi_pro included, any letter case) needs --confirm=APPLY-MI_PRO and first takes a verified backup
 *              (ApplyGuard, like scripts/import_horus_review.php).
 *   --reasons  {"<wo_number or order id>": "<reason>", …} — the reason of an order whose total moved more than ±30 %.
 *   --label    report name: docs/reports/recalc_<label>.md (default <db>_<dryrun|apply>).
 * Gates: (1) approved orders unchanged — checksum of their BOQ items (and totals) before / after;
 *        (2) every order whose total moved more than ±30 % is listed by name with «السبب» — a reason is required.
 * Exit: 0 = gates pass (dry-run done / applied); 3 = an approved order changed (rolled back); 4 = a change above ±30 %
 *       without a reason (rolled back); 1 = refused / failed (nothing changed).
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
const RECALC_GATE_PCT = 30.0;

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
        if (is_string($v) && trim($v) !== '') {
            $reasons[(string)$k] = trim($v);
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

$scopeSql = WorkOrderRepository::boqScopeSql();
/** Checksum of the approved orders: their BOQ items and stored totals (gate 1). */
$approvedChecksum = static function () use ($pdo, $scopeSql): array {
    $ids = $pdo->query("SELECT id FROM work_orders WHERE status = 'approved' AND deleted_at IS NULL AND {$scopeSql} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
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
    $q = $pdo->prepare('SELECT item_code, SUM(quantity) AS qty, SUM(contractor_line_total) AS amt FROM wo_boq_items WHERE work_order_id = :id GROUP BY item_code');
    $q->execute([':id' => $id]);
    $codes = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $codes[(string)$r['item_code']] = ['qty' => round((float)$r['qty'], 3), 'amt' => round((float)$r['amt'], 2)];
    }
    return ['total' => round((float)($t['contractor_total'] ?? 0), 2), 'consultant' => round((float)($t['consultant_total'] ?? 0), 2), 'codes' => $codes];
};

$scope = $pdo->query("SELECT id, wo_number, status, created_by FROM work_orders WHERE status <> 'approved' AND deleted_at IS NULL AND {$scopeSql} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$engine = new TrenchCalcEngine($pdo, new CatalogRepository($pdo), new BoqRepository($pdo));
$rules = new RulesEngine($pdo);
$audit = new AuditLogger($pdo);
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 0);

$res = ['scope' => count($scope), 'synced' => [], 'rules_changed' => [], 'orders' => []];
$approvedBefore = $approvedChecksum();
$pdo->beginTransaction();
try {
    foreach ($scope as $o) {
        $id = (int)$o['id'];
        $before = $snapshot($id);
        $plan = $engine->boqSyncPlan($id);
        $synced = false;
        if ($plan['differs']) {
            $engine->calculateAndSyncBoq($id, (int)($o['created_by'] ?? 0) ?: $adminId, RECALC_MIGRATION);
            $synced = true;
            $res['synced'][] = $id;
        }
        $w0 = $warnSig($id);
        $pdo->exec('SAVEPOINT recalc_rules');
        $rules->evaluate($id);
        $rulesChanged = $warnSig($id) !== $w0;
        if ($rulesChanged) {
            $pdo->exec('RELEASE SAVEPOINT recalc_rules');
            $res['rules_changed'][] = $id;
        } else {
            $pdo->exec('ROLLBACK TO SAVEPOINT recalc_rules'); // same findings → stored rows untouched (idempotent)
        }
        $after = $snapshot($id);
        if (!$synced && !$rulesChanged) {
            continue;
        }
        $changes = [];
        foreach (array_unique(array_merge(array_keys($before['codes']), array_keys($after['codes']))) as $code) {
            $b = $before['codes'][$code] ?? ['qty' => 0.0, 'amt' => 0.0];
            $a = $after['codes'][$code] ?? ['qty' => 0.0, 'amt' => 0.0];
            if (abs($a['qty'] - $b['qty']) > 0.0005 || abs($a['amt'] - $b['amt']) > 0.005) {
                $changes[] = ['code' => (string)$code, 'qty_before' => $b['qty'], 'qty_after' => $a['qty'], 'amt_delta' => round($a['amt'] - $b['amt'], 2)];
            }
        }
        usort($changes, static fn(array $x, array $y): int => abs($y['amt_delta']) <=> abs($x['amt_delta']));
        $pct = $before['total'] > 0 ? round(($after['total'] - $before['total']) / $before['total'] * 100, 2) : ($after['total'] > 0 ? INF : 0.0);
        $res['orders'][$id] = [
            'wo_number' => (string)$o['wo_number'], 'synced' => $synced, 'rules_changed' => $rulesChanged,
            'before' => $before['total'], 'after' => $after['total'], 'pct' => $pct, 'top' => array_slice($changes, 0, 3),
            'totals_changed' => abs($after['total'] - $before['total']) > 0.005 || abs($after['consultant'] - $before['consultant']) > 0.005 || $changes !== [],
        ];
        if ($synced) {
            $audit->log($id, 'data.recalc_all', null, 'system',
                ['contractor_total' => $before['total'], 'consultant_total' => $before['consultant']],
                ['contractor_total' => $after['total'], 'consultant_total' => $after['consultant'], 'label' => $label, 'top_changes' => array_slice($changes, 0, 3)],
                "RN-050 — إعادة حساب شاملة ({$label}): المقايسة اتحسبت من صفوف الحفر بالمحرك الحالي");
        }
    }

    // gates
    $approvedAfter = $approvedChecksum();
    $approvedChanged = [];
    foreach ($approvedBefore + $approvedAfter as $aid => $_) {
        if (($approvedBefore[$aid] ?? null) !== ($approvedAfter[$aid] ?? null)) {
            $approvedChanged[] = (int)$aid;
        }
    }
    $big = [];
    foreach ($res['orders'] as $id => $r) {
        if (is_infinite($r['pct']) || abs($r['pct']) > RECALC_GATE_PCT) {
            $big[$id] = $reasons[$r['wo_number']] ?? $reasons[(string)$id] ?? null;
        }
    }
    $bigNoReason = array_keys(array_filter($big, static fn($v): bool => $v === null));
    $exit = $approvedChanged !== [] ? 3 : ($bigNoReason !== [] ? 4 : 0);
    if ($apply && $exit === 0) {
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

$changedOrders = array_filter($res['orders'], static fn(array $r): bool => $r['totals_changed']);
$sumBefore = round(array_sum(array_column($changedOrders, 'before')), 2);
$sumAfter = round(array_sum(array_column($changedOrders, 'after')), 2);
$fmt = static fn(float $v): string => number_format($v, 2);
$fmtPct = static fn(float $p): string => is_infinite($p) ? '∞' : (($p > 0 ? '+' : '') . number_format($p, 2) . '%');
$mode = $apply ? ($exit === 0 ? 'APPLIED' : 'REFUSED (gate failed, rolled back)') : 'DRY-RUN (rolled back)';
$summary = "RECALC {$mode} on DB={$db} label={$label}: scope={$res['scope']} synced=" . count($res['synced'])
    . ' changed_orders=' . count($changedOrders) . ' rules_changed=' . count($res['rules_changed'])
    . " total_before={$sumBefore} total_after={$sumAfter} gate_approved=" . ($approvedChanged === [] ? 'OK' : 'FAIL(' . implode(',', $approvedChanged) . ')')
    . ' gate_30pct=' . ($big === [] ? 'OK' : ($bigNoReason === [] ? 'OK(' . count($big) . ' with reason)' : 'FAIL(' . count($bigNoReason) . ' without reason)'));

$L = [
    '# إعادة الحساب الشاملة (RN-050) — ' . $label,
    '',
    '- القاعدة: `' . $db . '` — ' . date('Y-m-d H:i') . ' — الوضع: ' . ($apply ? 'تطبيق' : 'dry-run (اترجع، ولا حاجة اتغيرت)'),
    '- النطاق: أوامر المقايسة غير المعتمدة وغير المحذوفة: ' . $res['scope'] . ' أمر — اتعاد حساب مقايستها من صفوف الحفر: ' . count($res['synced'])
        . ' — اتغيرت ملاحظاتها: ' . count($res['rules_changed']),
    '- النسخة الاحتياطية قبل التطبيق: ' . ($backup === null ? ($apply ? 'مش مطلوبة (قاعدة اختبار mipro_test*)' : 'مش مطلوبة (dry-run)')
        : '`' . $backup['file'] . '` (SHA-256 `' . $backup['sha256'] . '`) — ' . $backup['report']),
    '- سطر النتيجة: `' . $summary . '`',
    '',
    '## الملخص',
    '',
    '| البند | القيمة |',
    '|---|---|',
    '| أوامر اتغيرت مقايستها | ' . count($changedOrders) . ' |',
    '| مجموع إجماليها قبل | ' . $fmt($sumBefore) . ' |',
    '| مجموع إجماليها بعد | ' . $fmt($sumAfter) . ' |',
    '| بوابة 1: الأوامر المعتمدة ما اتغيرتش (checksum) | ' . ($approvedChanged === [] ? 'نجحت (' . count($approvedBefore) . ' أمر معتمد)' : 'فشلت: ' . implode('، ', $approvedChanged)) . ' |',
    '| بوابة 2: تغيّر أكتر من ±30% له سبب | ' . ($big === [] ? 'نجحت (مفيش)' : ($bigNoReason === [] ? 'نجحت (' . count($big) . ' بسبب مكتوب)' : 'فشلت: ' . count($bigNoReason) . ' من غير سبب')) . ' |',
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
$L[] = '## أوامر تغيّرت أكتر من ±30%';
$L[] = '';
if ($big === []) {
    $L[] = 'مفيش.';
} else {
    $L[] = '| الأمر | قبل | بعد | التغير | السبب |';
    $L[] = '|---|---:|---:|---:|---|';
    foreach ($big as $id => $reason) {
        $r = $res['orders'][$id];
        $L[] = '| ' . $r['wo_number'] . ' (#' . $id . ') | ' . $fmt($r['before']) . ' | ' . $fmt($r['after']) . ' | ' . $fmtPct($r['pct']) . ' | ' . ($reason ?? '**مفيش سبب — البوابة فشلت**') . ' |';
    }
}
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$out = $reportDir . '/recalc_' . $label . '.md';
file_put_contents($out, implode("\n", $L) . "\n");

echo $summary . "\n";
echo 'report: ' . $out . "\n";
exit($exit);
