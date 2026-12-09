<?php
declare(strict_types=1);

/**
 * MI PRO Migration 063 — archive (never delete) the BOQ lines of 2021 items cancelled from the 2026 contract on open
 * 2026-contract orders (decision ق1, docs/team_prices_2021_decision_2026-12-09.md §1 / §4.4). Runs AFTER 061 (refused
 * without data.migration_061).
 *
 * By rule, not by order: every order whose contract year is 2026 (CatalogRepository::priceYearInfo: from the contract
 * number or the order's own price_year — an order of unknown year is reported, never touched) and that has a line whose
 * item is a cancelled 2021 item (CatalogRepository::cancelledIn2026Items: the linked catalog row is cancelled_in_2026, or
 * the code is one of CANCELLED_2021_CODES; an external-supplier line is not one). On the snapshot that is order #172
 * (262089911, review): lines 2374 (307030001 1 × 95.00), 3244 (307010001 1 × 168.00) and 3252 (307010005 80 × 102.00) —
 * contractor 1,159,951.74 → 1,151,528.74 (−8,423.00), consultant 77,084.86 unchanged (lab lines carry consultant 0).
 * Source: «العقد الموحد» 2026 (920 items: the codes are absent) and «المقارنة» column A (none of the 82 codes), the
 * workbook «2026_حساب كميات عقد 2026 النهائي.xlsx»; UDSMtrlMnl2026D «بنود عمل ملغية من العقد» rows 51 / 55 / 60.
 *
 * Refused (nothing written) when ANY order in the set is approved / has an approved version / a certificate or
 * collection (locked), or when a line is approved_locked. Each line goes to wo_boq_items_archive (RowArchive, migration
 * '063') with one data.row_archived audit event; each order's totals must drop by exactly the archived line totals and
 * #172 must land on M063_EXPECT_172; every other order's totals must be unchanged — else everything is rolled back.
 * The rules are evaluated again on each touched order. A 2021 order keeps these items (they are priced as before).
 *
 * Applied once (audit data.migration_063; a re-run changes nothing: state=already). --dry-run applies, measures and rolls
 * back. Writes docs/reports/migration063_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/063_archive_cancelled_2021_lines_2026.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\RowArchive;
use MiPro\RulesEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M063_REASON = 'بند عقد 2021 ملغي من عقد 2026 (القرار ق1): أمر عقد 2026 ما بيسعّروش — السطر اتأرشف، مش اتمسح';
const M063_SOURCE = '«العقد الموحد» 2026 (920 بند: الكود مش موجود) + «المقارنة» العمود A (ولا كود من الـ 82) في 2026_حساب كميات عقد 2026 النهائي.xlsx؛ تأكيد UDSMtrlMnl2026D «بنود عمل ملغية من العقد»';
/** decision ق1: order 172 (262089911) before → after, the lines it names */
const M063_EXPECT_172 = ['wo_number' => '262089911', 'before' => [1159951.74, 77084.86], 'after' => [1151528.74, 77084.86], 'lines' => [2374, 3244, 3252]];

foreach (['work_orders', 'wo_boq_items', 'wo_boq_items_archive', 'audit_events', 'wo_versions', 'wo_financial_lifecycle', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

$totalsAll = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $out[(int)$o['id']] = [round((float)$o['contractor_total'], 2), round((float)$o['consultant_total'], 2)];
    }
    return $out;
};

$r = ['state' => '', 'orders' => [], 'lines' => [], 'unknown' => []];
$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);
$catRepo = new CatalogRepository($pdo);
$pdo->beginTransaction();
try {
    if ((int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_061'")->fetchColumn() === 0) {
        throw new RuntimeException('migration 061 is not applied — run 061 first. Nothing written.');
    }
    (new RowArchive($pdo))->requireReady('wo_boq_items');
    $r['state'] = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_063'")->fetchColumn() > 0 ? 'already' : 'before';

    if ($r['state'] === 'before') {
        // ---- the set, by rule: every not-deleted order with a line on a cancelled 2021 item
        $codes = array_merge(CatalogRepository::CANCELLED_2021_CODES, array_map(static fn(string $c): string => '21/' . $c, CatalogRepository::CANCELLED_2021_CODES));
        $inC = implode(',', array_fill(0, count($codes), '?'));
        $q = $pdo->prepare("SELECT DISTINCT wo.* FROM work_orders wo INNER JOIN wo_boq_items b ON b.work_order_id = wo.id
            LEFT JOIN contract_items ci ON ci.id = b.contract_item_id
            WHERE wo.deleted_at IS NULL AND (b.item_code IN ({$inC}) OR ci.cancelled_in_2026 = 1) ORDER BY wo.id FOR UPDATE");
        $q->execute($codes);
        $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
            + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");
        $bq = $pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :wo ORDER BY id FOR UPDATE');
        $plan = []; // order id => [order, lines]
        $why = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $woId = (int)$o['id'];
            $info = CatalogRepository::priceYearInfo($o);
            if ($info['year'] !== 2026) {
                continue; // a 2021 order prices these items as before
            }
            $bq->execute([':wo' => $woId]);
            $lines = array_values(array_filter($bq->fetchAll(PDO::FETCH_ASSOC), static fn(array $b): bool => $catRepo->cancelledIn2026Items([$b]) !== []));
            if ($lines === []) {
                continue;
            }
            if ($info['source'] === 'unknown') {
                $r['unknown'][] = $woId . ' (' . $o['wo_number'] . '): ' . implode('، ', array_map(static fn(array $b): string => '#' . $b['id'] . ' ' . $b['item_code'], $lines));
                continue; // the contract year is not known: reported, never touched
            }
            $lk->execute([':a' => $woId, ':b' => $woId]);
            if ((string)$o['status'] === 'approved' || (int)$lk->fetchColumn() > 0) {
                $why[] = "الأمر {$woId} ({$o['wo_number']}) معتمد / بنسخة / بشهادة (مقفول)";
            }
            foreach ($lines as $b) {
                if ((string)$b['verification_state'] === 'approved_locked') {
                    $why[] = "الأمر {$woId} سطر #{$b['id']} ({$b['item_code']}) approved_locked";
                }
            }
            $plan[$woId] = ['order' => $o, 'lines' => $lines];
        }
        if (isset($plan[172])) {
            $ids172 = array_map(static fn(array $b): int => (int)$b['id'], $plan[172]['lines']);
            if ((string)$plan[172]['order']['wo_number'] !== M063_EXPECT_172['wo_number'] || $ids172 !== M063_EXPECT_172['lines']) {
                $why[] = 'الأمر 172: السطور [' . implode(',', $ids172) . '] مش [' . implode(',', M063_EXPECT_172['lines']) . '] (القرار ق1)';
            }
        }
        if ($why !== []) {
            throw new RuntimeException('refused, nothing written: ' . implode(' | ', $why));
        }

        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        $totalsBefore = $totalsAll();
        if (isset($plan[172]) && $totalsBefore[172] !== M063_EXPECT_172['before']) {
            throw new RuntimeException('order 172 totals before ' . json_encode($totalsBefore[172]) . ' ≠ ' . json_encode(M063_EXPECT_172['before']) . ' — nothing written.');
        }
        $rules = new RulesEngine($pdo);
        foreach ($plan as $woId => $p) {
            $dc = 0.0;
            $ds = 0.0;
            foreach ($p['lines'] as $b) {
                $row = $boqRepo->archiveItem($woId, (int)$b['id'], M063_REASON, $ownerId, '063');
                if ($row === null) {
                    throw new RuntimeException("order {$woId} line #{$b['id']} was not archived.");
                }
                $audit->log($woId, 'data.row_archived', $ownerId, 'admin',
                    array_intersect_key($row, array_flip(['id', 'item_code', 'description', 'unit', 'quantity', 'contractor_unit_price', 'consultant_unit_price', 'contractor_line_total', 'consultant_line_total', 'source', 'source_ref', 'verification_state'])),
                    ['table' => 'wo_boq_items', 'archived_to' => RowArchive::archiveTableOf('wo_boq_items'), 'original_id' => (int)$b['id'], 'migration' => '063', 'source' => M063_SOURCE], M063_REASON);
                $dc += (float)$row['contractor_line_total'];
                $ds += (float)$row['consultant_line_total'];
                $r['lines'][] = ['order' => $woId, 'id' => (int)$b['id'], 'item_code' => (string)$b['item_code'], 'qty' => (float)$b['quantity'],
                    'price' => $b['contractor_unit_price'], 'c' => (float)$row['contractor_line_total'], 's' => (float)$row['consultant_line_total'], 'state' => (string)$b['verification_state']];
            }
            $boqRepo->recalculateTotals($woId);
            $now = $totalsAll()[$woId];
            $want = [round($totalsBefore[$woId][0] - $dc, 2), round($totalsBefore[$woId][1] - $ds, 2)];
            if (abs($now[0] - $want[0]) > 0.005 || abs($now[1] - $want[1]) > 0.005) {
                throw new RuntimeException("order {$woId} totals " . json_encode($now) . ' ≠ before − archived lines ' . json_encode($want) . ' — rolled back.');
            }
            if ($woId === 172 && $now !== M063_EXPECT_172['after']) {
                throw new RuntimeException('order 172 totals after ' . json_encode($now) . ' ≠ ' . json_encode(M063_EXPECT_172['after']) . ' — rolled back.');
            }
            $rules->evaluate($woId);
            $r['orders'][] = ['id' => $woId, 'wo_number' => (string)$p['order']['wo_number'], 'status' => (string)$p['order']['status'],
                'lines' => count($p['lines']), 'before' => $totalsBefore[$woId], 'after' => $now];
        }
        $moved = [];
        foreach ($totalsAll() as $id => $tt) {
            if (!isset($plan[$id]) && ($totalsBefore[$id] ?? null) !== $tt) {
                $moved[] = $id . ': ' . json_encode($totalsBefore[$id] ?? null) . ' → ' . json_encode($tt);
            }
        }
        if ($moved !== []) {
            throw new RuntimeException('totals of orders outside the set moved — rolled back: ' . implode(' | ', $moved));
        }
        $audit->log(null, 'data.migration_063', $ownerId, 'admin', ['orders' => array_map(static fn(array $o): array => ['id' => $o['id'], 'totals' => $o['before']], $r['orders'])],
            ['orders' => array_map(static fn(array $o): array => ['id' => $o['id'], 'totals' => $o['after']], $r['orders']),
             'archived_lines' => array_map(static fn(array $l): array => ['order' => $l['order'], 'id' => $l['id'], 'item_code' => $l['item_code']], $r['lines']),
             'unknown_year' => $r['unknown'], 'source' => M063_SOURCE], M063_REASON);
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 063 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$changed = count($r['lines']);
$n = static fn($v): string => $v === null ? 'NULL' : number_format((float)$v, 2);
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration063', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $L = ['# Migration 063 — أرشفة سطور بنود 2021 الملغية على أوامر عقد 2026 (القرار ق1)', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- حالة القاعدة قبل التشغيل: ' . ($r['state'] === 'before' ? 'قبل 063' : 'متطبق من قبل (ولا تغيير)'),
        '- القاعدة: كل أمر سنة عقده 2026 وعليه سطر بند 2021 ملغي (CatalogRepository::cancelledIn2026Items) — السطر بيتأرشف في `wo_boq_items_archive` (migration 063) مع حدث تدقيق، مش بيتمسح. أمر معتمد / مقفول = رفض كامل.',
        '- المصدر: ' . M063_SOURCE . '.', '',
        '## الأوامر (قبل ← بعد)', ''];
    if ($r['orders'] === []) {
        $L[] = '- مفيش أمر عقد 2026 عليه سطر من البنود دي.';
    } else {
        $L[] = '| الأمر | الرقم | الحالة | سطور اتأرشفت | المقاول قبل | المقاول بعد | الاستشاري قبل | الاستشاري بعد |';
        $L[] = '|---:|---|---|---:|---:|---:|---:|---:|';
        foreach ($r['orders'] as $o) {
            $L[] = "| {$o['id']} | {$o['wo_number']} | {$o['status']} | {$o['lines']} | {$n($o['before'][0])} | {$n($o['after'][0])} | {$n($o['before'][1])} | {$n($o['after'][1])} |";
        }
    }
    $L[] = '';
    $L[] = '## السطور اللي اتأرشفت (' . $changed . ')';
    $L[] = '';
    $L[] = '| الأمر | السطر | البند | الكمية | سعر الوحدة | قيمة المقاول | قيمة الاستشاري | الحالة |';
    $L[] = '|---:|---:|---|---:|---:|---:|---:|---|';
    foreach ($r['lines'] as $l) {
        $L[] = "| {$l['order']} | {$l['id']} | {$l['item_code']} | {$l['qty']} | {$n($l['price'])} | {$n($l['c'])} | {$n($l['s'])} | {$l['state']} |";
    }
    $L[] = '';
    $L[] = '- أوامر سنة عقدها مش معروفة وعليها البنود دي (ما اتلمستش): ' . ($r['unknown'] === [] ? 'مفيش' : implode('؛ ', $r['unknown'])) . '.';
    $L[] = '- كل الأوامر التانية (ومنها أوامر 2021): الإجماليات زي ما هي (اتقاست قبل وبعد).';
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back) ' : 'APPLIED ') . "MIGRATION 063 on DB={$dbName}: changed={$changed} state={$r['state']} orders="
    . (count($r['orders']) === 0 ? 'none' : implode(',', array_map(static fn(array $o): string => $o['id'] . ':' . number_format($o['before'][0], 2, '.', '') . '->' . number_format($o['after'][0], 2, '.', ''), $r['orders'])))
    . ' unknown_year=' . count($r['unknown']) . "\n";
echo 'report: ' . $reportFile . "\n";
