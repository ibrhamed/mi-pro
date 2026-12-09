<?php
declare(strict_types=1);

/**
 * MI PRO Migration 034 — batch 10: «الاستشاري» of every work order (owner 2026-12-09: «ليه مش بتكتب اسم الاستشاري في كل
 * البيانات»). Source (official, the owner's): Google Sheet «HORUS MASTER - أوامر السهلي», tab «سجل الإنشاءات», columns
 * «أمر العمل» / «النوع م» / «اسم الاستشاري» — committed as database/data/consultants_horus_sheet_2026-12-09.csv (the
 * three columns + sheet_row, from _workspace/horus_sheet/construction_log.csv), so the run is reproducible.
 *
 *   1. work_orders.consultant_name VARCHAR(120) NULL is added when missing (DDL: cannot be rolled back, so --dry-run
 *      never adds it — it measures the plan only);
 *   2. each order gets its consultant from the sheet (WorkOrderRepository::matchConsultantSheet): wo_number + type when
 *      both carry a type, wo_number alone when one of them has none; two different names on the key = conflict, left
 *      empty. Written ONLY where consultant_name is NULL or '' (a name already there is kept, even when the sheet differs);
 *      updated_at is kept (a header fill, not a user edit);
 *   3. money gate: the sum of every contractor_total / consultant_total (and a per-order checksum of totals + status)
 *      must be the same before and after, else everything is rolled back;
 *   4. one audit event data.migration_034 with the counts (matched, set, conflicts, not found, …), the conflict list
 *      and the ids that were set.
 *
 * Applied once (audit data.migration_034): a re-run writes and checks nothing. --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration034_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/034_work_order_consultant.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\WorkOrderRepository;

// config.php where it exists (the dev tree / live), else the example that reads MIPRO_DB_* (a worktree)
$config = require (is_file($rootDir . '/config/config.php') ? $rootDir . '/config/config.php' : $rootDir . '/config/config.example.php');
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M034_CSV = 'database/data/consultants_horus_sheet_2026-12-09.csv';
const M034_SOURCE = 'Google Sheet «HORUS MASTER - أوامر السهلي» › تبويب «سجل الإنشاءات» (مستخرج _workspace/horus_sheet/construction_log.csv، 2,763 صف)';
const M034_REASON = 'المالك 2026-12-09: «ليه مش بتكتب اسم الاستشاري في كل البيانات» — الاستشاري لكل أمر من «سجل الإنشاءات»';
const M034_COLS = ['sheet_row' => 'sheet_row', 'wo_number' => 'أمر العمل', 'wo_type' => 'النوع م', 'consultant' => 'اسم الاستشاري'];

// ---- the sheet (committed copy)
$csvPath = $rootDir . '/' . M034_CSV;
$fh = is_file($csvPath) ? fopen($csvPath, 'r') : false;
if ($fh === false) {
    fwrite(STDERR, 'MIGRATION 034 FAILED: ' . M034_CSV . " not found — nothing written.\n");
    exit(2);
}
$head = fgetcsv($fh, null, ',', '"', '') ?: [];
$head[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)($head[0] ?? '')) ?? '';
$ix = array_flip(array_map('trim', $head));
foreach (M034_COLS as $col) {
    if (!isset($ix[$col])) {
        fwrite(STDERR, 'MIGRATION 034 FAILED: column «' . $col . '» missing in ' . M034_CSV . " — nothing written.\n");
        exit(2);
    }
}
$sheet = [];
while (($c = fgetcsv($fh, null, ',', '"', '')) !== false) {
    if ($c === [null]) {
        continue;
    }
    $row = [];
    foreach (M034_COLS as $k => $col) {
        $row[$k] = trim((string)($c[$ix[$col]] ?? ''));
    }
    $sheet[] = $row;
}
fclose($fh);
$csvSha = (string)hash_file('sha256', $csvPath);

$hasColumn = static fn(): bool => (bool)$pdo->query("SHOW COLUMNS FROM work_orders LIKE 'consultant_name'")->fetch();
// the money gate: sums + a per-order checksum of totals and status (no order's money may move)
$money = static function () use ($pdo): array {
    $m = $pdo->query("SELECT COUNT(*) AS n, ROUND(SUM(contractor_total), 2) AS contractor, ROUND(SUM(consultant_total), 2) AS consultant,
        BIT_XOR(CRC32(CONCAT_WS(':', id, contractor_total, consultant_total, status))) AS crc FROM work_orders")->fetch(PDO::FETCH_ASSOC);
    return ['orders' => (int)$m['n'], 'contractor' => (string)$m['contractor'], 'consultant' => (string)$m['consultant'], 'crc' => (string)$m['crc']];
};

$r = ['state' => '', 'column_added' => false, 'column_planned' => false, 'counts' => [], 'conflicts' => [], 'type_mismatch' => [], 'kept' => [],
    'set_ids' => [], 'by_name' => [], 'unused_rows' => 0, 'order172' => null, 'money_before' => null, 'money_after' => null, 'stored' => null];
$audit = new AuditLogger($pdo);

try {
    $done = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_034'")->fetchColumn();
    $r['state'] = $done > 0 ? 'already' : 'before';
    if ($r['state'] === 'already' && !$hasColumn()) {
        throw new RuntimeException('data.migration_034 is recorded but work_orders.consultant_name is missing — nothing written.');
    }
    // 1. the column (DDL commits on its own: before the data transaction, never in a dry-run)
    if ($r['state'] === 'before' && !$hasColumn()) {
        if ($dryRun) {
            $r['column_planned'] = true;
        } else {
            $pdo->exec("ALTER TABLE work_orders ADD COLUMN consultant_name VARCHAR(" . WorkOrderRepository::CONSULTANT_NAME_MAX . ") NULL DEFAULT NULL
                COMMENT 'الاستشاري (migration 034: سجل الإنشاءات، HORUS MASTER)' AFTER project_name");
            $r['column_added'] = true;
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'MIGRATION 034 FAILED, nothing written: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$pdo->beginTransaction();
try {
    $r['money_before'] = $money();
    if ($r['state'] === 'before') {
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        $colSql = $r['column_planned'] ? 'NULL' : 'consultant_name';
        $orders = $pdo->query("SELECT id, wo_number, wo_type, {$colSql} AS consultant_name FROM work_orders ORDER BY id FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC);
        $current = array_column($orders, 'consultant_name', 'id');
        $match = WorkOrderRepository::matchConsultantSheet($sheet, $orders);
        $counts = ['sheet_rows' => count($sheet), 'orders' => count($orders), 'matched' => 0, 'set' => 0, 'kept_existing' => 0,
            'conflicts' => 0, 'empty_in_sheet' => 0, 'type_mismatch' => 0, 'not_found' => 0];
        $toSet = [];
        foreach ($orders as $o) {
            $id = (int)$o['id'];
            $m = $match[$id];
            $line = ['id' => $id, 'wo_number' => (string)$o['wo_number'], 'wo_type' => (string)$o['wo_type'], 'sheet_rows' => $m['rows'], 'names' => $m['names']];
            if ($m['status'] === 'matched') {
                $counts['matched']++;
                $now = trim((string)($current[$id] ?? ''));
                if ($now === '') {
                    $toSet[$m['name']][] = $id;
                } else {
                    $counts['kept_existing']++;
                    if ($now !== $m['name']) {
                        $r['kept'][] = $line + ['stored' => $now];
                    }
                }
            } elseif ($m['status'] === 'conflict') {
                $counts['conflicts']++;
                $r['conflicts'][] = $line;
            } elseif ($m['status'] === 'type_mismatch') {
                $counts['type_mismatch']++;
                $r['type_mismatch'][] = $line;
            } else {
                $counts[$m['status']]++;
            }
        }
        $numbers = array_flip(array_map('strval', array_column($orders, 'wo_number')));
        $r['unused_rows'] = count(array_filter($sheet, static fn(array $s): bool => !isset($numbers[$s['wo_number']])));

        // 2. the names, only on empty cells; updated_at kept
        foreach ($toSet as $name => $ids) {
            $r['by_name'][$name] = count($ids);
            foreach (array_chunk($ids, 500) as $chunk) {
                if ($r['column_planned']) {
                    $counts['set'] += count($chunk); // dry-run before the column exists: the plan only
                    continue;
                }
                $in = implode(',', array_map('intval', $chunk));
                $st = $pdo->prepare("UPDATE work_orders SET consultant_name = :n, updated_at = updated_at
                    WHERE id IN ({$in}) AND (consultant_name IS NULL OR consultant_name = '')");
                $st->execute([':n' => $name]);
                $counts['set'] += $st->rowCount();
            }
            array_push($r['set_ids'], ...$ids);
        }
        sort($r['set_ids']);
        arsort($r['by_name']);
        $r['counts'] = $counts;
        if (!$r['column_planned']) {
            $had = count(array_filter($current, static fn($v): bool => trim((string)$v) !== ''));
            $set = (int)$pdo->query("SELECT COUNT(*) FROM work_orders WHERE consultant_name IS NOT NULL AND consultant_name <> ''")->fetchColumn();
            if ($counts['set'] !== count($r['set_ids']) || $set !== $had + $counts['set']) {
                throw new RuntimeException("orders with a consultant after the fill ({$set}) ≠ {$had} already there + {$counts['set']} set (planned "
                    . count($r['set_ids']) . ') — rolled back.');
            }
            $o172 = $pdo->query("SELECT id, wo_number, wo_type, consultant_name FROM work_orders WHERE id = 172")->fetch(PDO::FETCH_ASSOC);
            $r['order172'] = is_array($o172) ? $o172 : null;
        }

        // 3. the money gate
        $r['money_after'] = $money();
        if ($r['money_after'] !== $r['money_before']) {
            throw new RuntimeException('totals moved ' . json_encode($r['money_before']) . ' → ' . json_encode($r['money_after']) . ' — rolled back.');
        }
        // 4. one audit event
        $audit->log(null, 'data.migration_034', $ownerId, 'admin',
            ['money' => $r['money_before'], 'column_added' => $r['column_added'], 'source' => M034_SOURCE, 'csv' => M034_CSV, 'csv_sha256' => $csvSha],
            ['counts' => $counts, 'sheet_rows_not_in_db' => $r['unused_rows'], 'by_consultant' => $r['by_name'], 'conflicts' => $r['conflicts'],
             'type_mismatch' => $r['type_mismatch'], 'kept_different' => $r['kept'], 'set_ids' => $r['set_ids'], 'max_order_id' => (int)max(array_keys($current) ?: [0]),
             'money' => $r['money_after']],
            M034_REASON);
    } else {
        $ev = $pdo->query("SELECT after_json FROM audit_events WHERE event_type = 'data.migration_034' ORDER BY id LIMIT 1")->fetchColumn();
        $r['stored'] = json_decode((string)$ev, true)['counts'] ?? null;
        $r['money_after'] = $r['money_before'];
    }

    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 034 FAILED, data rolled back' . ($r['column_added'] ? ' (the empty column consultant_name stays — a re-run fills it)' : '')
        . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$changed = ($r['counts']['set'] ?? 0) + ($r['column_added'] ? 1 : 0);
$c = $r['counts'] !== [] ? $r['counts'] : ($r['stored'] ?? []);
$n0 = static fn($v): string => number_format((int)$v);

// ---- markdown report (a re-run on the applied state keeps the report of the run that changed the data)
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration034', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || ($r['state'] === 'before' && $dryRun) || !is_file($reportFile)) {
    $L = ['# Migration 034 — «الاستشاري» لكل أمر عمل من «سجل الإنشاءات»', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل' . ($r['column_planned'] ? '؛ العمود ما اتضافش — الخطة بس' : '') . ')' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- السبب: «' . M034_REASON . '».',
        '- المصدر: ' . M034_SOURCE . ' — النسخة المحفوظة `' . M034_CSV . '` (sha256 `' . $csvSha . '`، ' . $n0(count($sheet)) . ' صف).',
        '- المطابقة: رقم الأمر + «النوع م» لما الاتنين فيهم نوع، ورقم الأمر لوحده لو واحد منهم من غير نوع. اسمين مختلفين على نفس المفتاح = تعارض، ما بيتكتبش.',
        '- بيتكتب بس في الخانة الفاضية (NULL أو \'\')، والاسم الموجود بيفضل زي ما هو. updated_at ما اتغيرش. أوامر معتمدة كمان (بيانات رأس، مش فلوس).',
        '- حالة القاعدة قبل التشغيل: ' . ($r['state'] === 'before' ? 'مش متطبق' : 'متطبق من قبل (ولا تغيير)')
            . ' — العمود consultant_name: ' . ($r['column_added'] ? 'اتضاف' : ($r['column_planned'] ? 'هيتضاف في التطبيق' : 'موجود')), ''];
    $L[] = '| العدد | القيمة |';
    $L[] = '|---|---:|';
    foreach (['sheet_rows' => 'صفوف الشيت', 'orders' => 'أوامر work_orders', 'matched' => 'أوامر ليها اسم واحد في الشيت (matched)',
        'set' => 'اتكتب (set)' . ($r['column_planned'] ? ' — مخطط' : ''), 'kept_existing' => 'كان فيها اسم وفضل', 'conflicts' => 'تعارض (اسمين) — فاضي',
        'empty_in_sheet' => 'الشيت من غير اسم', 'type_mismatch' => 'الرقم في الشيت بنوع تاني بس — فاضي', 'not_found' => 'الرقم مش في الشيت (not found)'] as $k => $lbl) {
        $L[] = '| ' . $lbl . ' | ' . $n0($c[$k] ?? 0) . ' |';
    }
    $L[] = '| صفوف الشيت اللي رقمها مش في work_orders | ' . $n0($r['unused_rows']) . ' |';
    $L[] = '';
    if ($r['by_name'] !== []) {
        $L[] = '## اتكتب لكل استشاري';
        $L[] = '';
        $L[] = '| الاستشاري | أوامر |';
        $L[] = '|---|---:|';
        foreach ($r['by_name'] as $name => $n) {
            $L[] = '| ' . str_replace('|', '¦', (string)$name) . ' | ' . $n0($n) . ' |';
        }
        $L[] = '';
    }
    $list = static function (string $title, array $rows) use (&$L): void {
        $L[] = '## ' . $title . ' (' . count($rows) . ')';
        $L[] = '';
        if ($rows === []) {
            $L[] = '- مفيش.';
        } else {
            $L[] = '| # | أمر العمل | النوع | صفوف الشيت | الأسماء في الشيت | المخزّن |';
            $L[] = '|---|---|---|---|---|---|';
            foreach ($rows as $x) {
                $L[] = '| ' . $x['id'] . ' | ' . $x['wo_number'] . ' | ' . $x['wo_type'] . ' | ' . implode('، ', $x['sheet_rows']) . ' | '
                    . str_replace('|', '¦', implode(' / ', $x['names'])) . ' | ' . str_replace('|', '¦', (string)($x['stored'] ?? '')) . ' |';
            }
        }
        $L[] = '';
    };
    $list('تعارض — اتساب فاضي', $r['conflicts']);
    $list('الرقم في الشيت بنوع مختلف — اتساب فاضي', $r['type_mismatch']);
    $list('كان فيها اسم مختلف عن الشيت — اتساب', $r['kept']);
    if ($r['order172'] !== null) {
        $L[] = '- أمر 262089911 (#172): الاستشاري = **' . (string)($r['order172']['consultant_name'] ?? '—') . '**.';
        $L[] = '';
    }
    $mb = $r['money_before'];
    $ma = $r['money_after'];
    $L[] = '| بوابة الفلوس (كل work_orders) | قبل | بعد |';
    $L[] = '|---|---:|---:|';
    $L[] = '| مجموع المقاول | ' . number_format((float)$mb['contractor'], 2) . ' | ' . number_format((float)$ma['contractor'], 2) . ' |';
    $L[] = '| مجموع الاستشاري | ' . number_format((float)$mb['consultant'], 2) . ' | ' . number_format((float)$ma['consultant'], 2) . ' |';
    $L[] = '| checksum الإجماليات + الحالة | ' . $mb['crc'] . ' | ' . $ma['crc'] . ' |';
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 034 on DB={$dbName}: changed={$changed} state={$r['state']}"
    . ' column_added=' . ($r['column_added'] ? 1 : 0) . ' matched=' . (int)($c['matched'] ?? 0) . ' set=' . (int)($c['set'] ?? 0)
    . ' conflicts=' . (int)($c['conflicts'] ?? 0) . ' not_found=' . (int)($c['not_found'] ?? 0) . ' type_mismatch=' . (int)($c['type_mismatch'] ?? 0)
    . ' contractor_sum=' . number_format((float)$r['money_after']['contractor'], 2) . ' consultant_sum=' . number_format((float)$r['money_after']['consultant'], 2) . "\n";
echo 'report: ' . $reportFile . "\n";
