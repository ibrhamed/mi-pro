<?php
declare(strict_types=1);

/**
 * MI PRO Migration 085 — batch 29 (foundation closeout, docs/foundation_closeout_2026-12-10.md, kind (a)): two data fixes
 * that the engine fixes of the batch cannot make by themselves. No money moves.
 *
 *  A. #22696 (wo_number 5540260) is archived (soft delete: work_orders.deleted_at / deleted_by / delete_reason, the same
 *     path as WorkOrderRepository::deleteOrder — never a row removed) with one audit event. Its number is the digits from
 *     inside the UUID-like file name «e6cc6396-c676-4225-878f-eb5540260ced.jpg» (the intake regex took 7 digits; the guard
 *     is IntakeService::woNumberFromNames now); the sketch says 252068378, which is in neither work_orders nor
 *     olap_work_orders (closeout §2, kind a). Refused (exit 1, nothing written) when the order is approved, has an approved
 *     version (wo_versions), is past «pending» in wo_financial_lifecycle, or its number is not 5540260.
 *  B. RN061-4 (closeout §5): an order stored «ready» (جاهزة للاعتماد) with 0 counted BOQ lines goes back to «review»
 *     (WorkOrderRepository::countedBoqLines = 0; the status write refuses «ready» on an empty statement from batch 29 on,
 *     WorkOrderRepository::changeStatus). One wo_status_log row + one audit event per order, before / after in the report.
 *     Scope = the four orders the batch 29 decision names, #6, #8, #9, #17 (M085_READY_IDS) — a one-shot data fix, never
 *     any later order (from batch 29 on, WorkOrderRepository::changeStatus refuses «ready» on an empty statement); each is
 *     moved only while it is still «ready» with 0 counted lines. Approved orders are never touched («ready» ≠ «approved»).
 * The A checks run inside the transaction under a row lock (FOR UPDATE); the actor is the first admin user (none = refused,
 * exit 1); the archive audit keeps the real deleted_at read back after the archive.
 * Gates (else everything rolled back, exit 4): every order's totals unchanged (#4 / #16 / #46 / #74 / #172 / #173 named),
 * no BOQ line, trench row or catalog price changes, no order status other than the B set changes.
 *
 * --dry-run (default; it wins over --apply when both are given) applies, measures and rolls back; --apply commits. --apply
 * on a DB other than mipro_test* needs --confirm=APPLY-MI_PRO (ApplyGuard; scripts/apply_batch.ps1 -Batch 29 runs it after
 * its verified backup). Idempotent: a re-run changes nothing (changed=0, no event).
 * Usage: php database/migrations/085_batch29_closeout.php [--dry-run|--apply] [--confirm=APPLY-MI_PRO]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\ApplyGuard;
use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\WorkOrderRepository;

$argvList = $argv ?? [];
$dryRun = in_array('--dry-run', $argvList, true) || !in_array('--apply', $argvList, true);
$confirm = '';
foreach ($argvList as $a) {
    if (str_starts_with((string)$a, '--confirm=')) {
        $confirm = substr((string)$a, 10);
    }
}
$config = require $rootDir . '/config/config.php';
$dbName = (string)$config['db']['name'];
$refusal = ApplyGuard::refusal($dbName, !$dryRun, $confirm);
if ($refusal !== null) {
    fwrite(STDERR, $refusal . "\n");
    exit(1);
}
$pdo = Database::connect($config['db']);

const M085_EVENT = 'data.migration_085';
const M085_ARCHIVE_ID = 22696;
const M085_ARCHIVE_WO = '5540260';
const M085_ARCHIVE_REASON = 'الدفعة 29 (migration 085): رقم الأمر 5540260 اتاخد غلط من أرقام جوه اسم ملف شكله UUID «e6cc6396-c676-4225-878f-eb5540260ced.jpg»؛ الكروكي بيقول 252068378 ومش موجود في work_orders ولا olap_work_orders — أرشفة مش مسح (foundation_closeout §2)';
/** The orders the batch 29 decision names for B (foundation_closeout §5, RN061-4) — the only ones 085 moves. */
const M085_READY_IDS = [6, 8, 9, 17];
const M085_READY_NOTE = 'الدفعة 29 (migration 085، RN061-4): الأمر كان «جاهز للاعتماد» وبيان الأعمال فاضي (0 سطر محسوب) — رجع «تحتاج مراجعة» (foundation_closeout §5)';
/** Orders whose totals are named in the report (every order is checked: unchanged). */
const M085_WATCH = [4 => '252042997', 16 => '252113059', 46 => '262027502', 74 => '252065378', 172 => '262089911', 173 => '252107706'];

foreach (['work_orders', 'wo_boq_items', 'wo_status_log', 'wo_versions', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the earlier migrations first.\n");
        exit(1);
    }
}

// review LOW: the actor is a real admin — no admin user = refused (never user 0)
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
if ($adminId <= 0) {
    fwrite(STDERR, "REFUSED MIGRATION 085: no admin user to record as the actor — nothing written.\n");
    exit(1);
}

$t0 = microtime(true);
$audit = new AuditLogger($pdo);
$woRepo = new WorkOrderRepository($pdo);
$totalsAll = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $out[(int)$o['id']] = [round((float)$o['contractor_total'], 2), round((float)$o['consultant_total'], 2)];
    }
    return $out;
};
$statusAll = static fn(): array => array_column($pdo->query('SELECT id, status FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'status', 'id');
$sig = static fn(string $sql): string => (string)$pdo->query($sql)->fetchColumn();
$sigSql = [
    'boq' => "SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, work_order_id, item_code, quantity, contractor_line_total, consultant_line_total, verification_state) ORDER BY id SEPARATOR '|')) FROM wo_boq_items",
    'trench' => "SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, work_order_id, length_m) ORDER BY id SEPARATOR '|')) FROM wo_trench_rows",
    'prices' => "SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, contractor_price, consultant_price, IFNULL(price_2021, 'n'), IFNULL(consultant_price_2021, 'n')) ORDER BY id SEPARATOR '|')) FROM contract_items",
];
$sigBefore = array_map($sig, $sigSql);
$before = $totalsAll();
$statusBefore = $statusAll();
$res = ['archived' => [], 'ready_to_review' => []];
$changed = 0;
$archiveState = 'absent';
$arc = null;
$pdo->beginTransaction();
try {
    // ---- A: the order to archive must be the bogus one, still open — checked under a row lock (review LOW: inside the
    // transaction, SELECT … FOR UPDATE), so nothing can approve it between the check and the archive
    $a = $pdo->prepare('SELECT id, wo_number, status, deleted_at, delete_reason, contractor_total, consultant_total FROM work_orders WHERE id = :id FOR UPDATE');
    $a->execute([':id' => M085_ARCHIVE_ID]);
    $arc = $a->fetch(PDO::FETCH_ASSOC);
    if (is_array($arc)) {
        if ((string)$arc['wo_number'] !== M085_ARCHIVE_WO) {
            throw new UnexpectedValueException('order #' . M085_ARCHIVE_ID . ' has number ' . $arc['wo_number'] . ', not ' . M085_ARCHIVE_WO);
        }
        $ver = (int)$pdo->query('SELECT COUNT(*) FROM wo_versions WHERE work_order_id = ' . M085_ARCHIVE_ID . ' FOR UPDATE')->fetchColumn();
        $life = (bool)$pdo->query("SHOW TABLES LIKE 'wo_financial_lifecycle'")->fetchColumn()
            ? (int)$pdo->query("SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = " . M085_ARCHIVE_ID . " AND collection_status <> 'pending' FOR UPDATE")->fetchColumn() : 0;
        if ((string)$arc['status'] === 'approved' || $ver > 0 || $life > 0) {
            throw new UnexpectedValueException('order #' . M085_ARCHIVE_ID . " is approved / locked (status {$arc['status']}, versions {$ver}, certified {$life})");
        }
        $archiveState = $arc['deleted_at'] !== null ? 'already' : 'to_archive';
    }
    if ($archiveState === 'to_archive') {
        $woRepo->deleteOrder(M085_ARCHIVE_ID, $rootDir, $adminId, M085_ARCHIVE_REASON);
        // review LOW: the audit keeps the real archive time (read back), not the text 'NOW()'
        $archivedAt = (string)$pdo->query('SELECT deleted_at FROM work_orders WHERE id = ' . M085_ARCHIVE_ID)->fetchColumn();
        $audit->log(M085_ARCHIVE_ID, 'order.archived', $adminId, 'admin', ['wo_number' => M085_ARCHIVE_WO, 'deleted_at' => null],
            ['deleted_at' => $archivedAt, 'deleted_by' => $adminId, 'delete_reason' => M085_ARCHIVE_REASON], M085_ARCHIVE_REASON);
        $res['archived'][] = ['id' => M085_ARCHIVE_ID, 'wo' => M085_ARCHIVE_WO, 'totals' => [(float)$arc['contractor_total'], (float)$arc['consultant_total']]];
        $changed++;
    }

    // ---- B: «ready» with 0 counted BOQ lines → «review» (status log + audit each)
    $ready = $pdo->query("SELECT id, wo_number FROM work_orders WHERE status = 'ready' AND deleted_at IS NULL AND id IN (" . implode(',', M085_READY_IDS) . ') ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $upd = $pdo->prepare("UPDATE work_orders SET status = 'review', updated_at = CURRENT_TIMESTAMP WHERE id = :id AND status = 'ready'");
    $log = $pdo->prepare("INSERT INTO wo_status_log (work_order_id, from_status, to_status, user_id, note) VALUES (:id, 'ready', 'review', :u, :n)");
    foreach ($ready as $r) {
        $id = (int)$r['id'];
        if ($woRepo->countedBoqLines($id) !== 0) {
            continue;
        }
        $upd->execute([':id' => $id]);
        if ($upd->rowCount() !== 1) {
            continue;
        }
        $log->execute([':id' => $id, ':u' => $adminId, ':n' => M085_READY_NOTE]);
        $audit->log($id, 'status.changed', $adminId, 'admin', ['status' => 'ready', 'counted_boq_lines' => 0], ['status' => 'review'], M085_READY_NOTE);
        $res['ready_to_review'][] = ['id' => $id, 'wo' => (string)$r['wo_number']];
        $changed++;
    }

    // ---- gates
    $after = $totalsAll();
    $statusAfter = $statusAll();
    $gateFail = [];
    $moved = [];
    foreach ($after as $id => $tt) {
        if (($before[$id] ?? null) !== $tt) {
            $moved[] = $id . ': ' . json_encode($before[$id] ?? null) . ' → ' . json_encode($tt);
        }
    }
    if ($moved !== []) {
        $gateFail[] = 'order totals moved: ' . implode(' | ', $moved);
    }
    $bIds = array_column($res['ready_to_review'], 'id');
    foreach ($statusAfter as $id => $st) {
        if (($statusBefore[$id] ?? null) !== $st && !in_array((int)$id, $bIds, true)) {
            $gateFail[] = "status of #{$id} changed outside the B set ({$statusBefore[$id]} → {$st})";
        }
    }
    foreach ($sigSql as $k => $q) {
        if ($sig($q) !== $sigBefore[$k]) {
            $gateFail[] = "{$k} changed";
        }
    }
    if ($gateFail !== []) {
        throw new DomainException(implode(' ; ', $gateFail));
    }
    if ($changed > 0) {
        $audit->log(null, M085_EVENT, $adminId, 'admin', null, $res,
            'migration 085 (الدفعة 29): أرشفة #22696 (5540260 من اسم ملف UUID) + أوامر «جاهز» وبيانها فاضي رجعت «مراجعة» (RN061-4)؛ مفيش فلوس اتحركت');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (UnexpectedValueException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'REFUSED MIGRATION 085: ' . $e->getMessage() . " — nothing written.\n");
    exit(1);
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 085 GATE FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(4);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 085 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

// ---------------------------------------------------------------------------------------------------------------- report
$seconds = round(microtime(true) - $t0, 1);
$state = $changed === 0 ? 'already' : 'before';
$n2 = static fn(float $v): string => number_format($v, 2);
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = ApplyGuard::migrationReportFile($reportDir, 'migration085', $dbName, $dryRun);
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 085 — الدفعة 29: أرشفة #22696 وأوامر «جاهز» ببيان فاضي';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتقاس واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث — state={$state} changed={$changed}.";
    $L[] = '';
    $L[] = '| البند | قبل | بعد |';
    $L[] = '|---|---|---|';
    $L[] = '| A. #' . M085_ARCHIVE_ID . ' (' . M085_ARCHIVE_WO . ') | ' . ($archiveState === 'to_archive' ? 'مفتوح (deleted_at = NULL)' : ($archiveState === 'already' ? 'متأرشف قبل كده' : 'مش موجود'))
        . ' | ' . ($res['archived'] !== [] ? 'متأرشف (deleted_at + السبب + audit order.archived)، والإجمالي زي ما هو ' . $n2((float)$arc['contractor_total']) . ' / ' . $n2((float)$arc['consultant_total']) : 'ما اتغيرش') . ' |';
    foreach ($res['ready_to_review'] as $r) {
        $L[] = "| B. #{$r['id']} ({$r['wo']}) | ready، 0 سطر محسوب | review (wo_status_log + audit status.changed) |";
    }
    if ($res['ready_to_review'] === []) {
        $L[] = '| B. أوامر «جاهز» ببيان فاضي | — | مفيش (ولا أمر) |';
    }
    foreach (M085_WATCH as $wid => $wn) {
        $L[] = "| #{$wid} ({$wn}) | " . (isset($before[$wid]) ? $n2($before[$wid][0]) . ' / ' . $n2($before[$wid][1]) : 'مش موجود') . ' | ما اتغيرش |';
    }
    $L[] = '| أوامر اتغير إجماليها | — | 0 (كل الأوامر ' . count($before) . ' زي ما هي) |';
    $L[] = '| سطور البيان / صفوف الحفر / أسعار الكتالوج | — | ما اتغيرتش (بصمة واحدة قبل وبعد) |';
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 085 on DB={$dbName}: state={$state} changed={$changed} changed_orders=0"
    . ' archived=' . implode(',', array_column($res['archived'], 'id')) . ' ready_to_review=' . implode(',', array_column($res['ready_to_review'], 'id'))
    . ' #172=' . (isset($before[172]) ? $n2($before[172][0]) . '/' . $n2($before[172][1]) : '-') . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
