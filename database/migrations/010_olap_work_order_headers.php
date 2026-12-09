<?php
declare(strict_types=1);

/**
 * MI PRO Migration 010 — Phase 1 step 2 (master plan v3): the header of EVERY contractor work order comes from
 * أولاب (OLAP) — نظام التوزيع (staged olap_work_orders, migration 007 + scripts/import_olap.php), key
 * (number + type + contract) as in migration 009. The logic lives in OlapReportImporter::syncWorkOrderHeaders()
 * so later OLAP refreshes reuse it; this file is a thin runner.
 *
 *  1. Schema (DDL auto-commits in MySQL → run first; --dry-run only reports it): work_orders.header_source
 *     ENUM('manual','olap'), office_name, olap_synced_at; price_year NULL-able (NULL = contract with unknown year).
 *  2. Data, ONE transaction: existing orders corrected from OLAP (audited, BOQ repriced when the year changes),
 *     header-only rows for every other OLAP job (operational_stage 'olap_header'), one summary audit event.
 *
 * Idempotent and re-runnable (a second run changes 0 rows). --dry-run applies the data, reports, rolls back.
 * Writes docs/reports/migration010_<db>_<dryrun|apply>.md.
 * Run order (step 9, RN-001): 007 → scripts/import_olap.php → 009 → 010 → 005 → 008.
 * Usage: php database/migrations/010_olap_work_order_headers.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';
ini_set('memory_limit', '1G');

use MiPro\Database;
use MiPro\OlapReportImporter;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

foreach (['olap_work_orders' => 'migration 007', 'work_orders' => 'the base schema'] as $t => $by) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply {$by} first.\n");
        exit(1);
    }
}
if ((int)$pdo->query('SELECT COUNT(*) FROM olap_work_orders')->fetchColumn() === 0) {
    fwrite(STDERR, "olap_work_orders is empty — run scripts/import_olap.php first.\n");
    exit(1);
}
$idx = array_column($pdo->query('SHOW INDEX FROM work_orders')->fetchAll(PDO::FETCH_ASSOC), 'Key_name');
if (!in_array('uq_work_orders_key', $idx, true)) {
    fwrite(STDERR, "work_orders key (number, type, contract) missing — apply migration 009 first.\n");
    exit(1);
}

$olap = new OlapReportImporter($pdo);
$ddl = $olap->workOrderHeaderSchemaPlan();
foreach ($ddl as $q) {
    echo ($dryRun ? 'WOULD RUN: ' : 'RUN: ') . $q . "\n";
    if (!$dryRun) {
        $pdo->exec($q);
    }
}

try {
    $r = $olap->syncWorkOrderHeaders($dryRun);
} catch (Throwable $e) {
    fwrite(STDERR, 'MIGRATION 010 FAILED, data rolled back: ' . $e->getMessage() . "\n");
    exit(1);
}

// ---- markdown report
$n2 = static fn($v) => $v === null ? '—' : number_format((float)$v, 2);
$yr = static fn($y) => $y === null ? 'غير معروفة' : (string)$y;
$L = [];
$L[] = '# Migration 010 — رؤوس أوامر العمل من أولاب (OLAP) — نظام التوزيع';
$L[] = '';
$L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i');
$L[] = '- المخطط: ' . ($ddl === [] ? 'جاهز (مفيش DDL مطلوب)' : ($dryRun ? 'مش مطبّق — DDL اتعرض بس: `' . implode('; ', $ddl) . '`' : 'اتطبق: `' . implode('; ', $ddl) . '`'));
if (!$r['schema_ready']) {
    $L[] = '- **تنبيه:** المخطط مش مطبّق، فالتشغيل ده تخطيط بس للأعمدة الجديدة: الإدراج اتعد وما اتنفذش، وتحديث السنة غير المعروفة اتعرض كاستثناء.';
}
$L[] = '- أولاب: ' . $r['olap_jobs'] . ' شغلانة على ' . $r['olap_numbers'] . ' رقم أمر. الوقت: ' . $r['seconds'] . ' ث.';
$L[] = '';
$L[] = '## الملخص';
$L[] = '';
$L[] = '| البند | العدد |';
$L[] = '|---|---|';
$L[] = '| أوامر موجودة: مطابقة / فيها فروقات / غامضة / مش في أولاب | ' . $r['existing']['match'] . ' / ' . $r['existing']['diff'] . ' / ' . $r['existing']['ambiguous'] . ' / ' . $r['existing']['not_in_olap'] . ' |';
$L[] = '| غامضة اتحسمت بمستند الأمر | ' . $r['existing']['resolved_by_document'] . ' |';
$L[] = '| أوامر موجودة اتحدث رأسها | ' . count($r['changed']) . ' (منها ' . count(array_filter($r['changed'], static fn($c) => $c['key_changed'])) . ' اتغير مفتاحها) |';
$L[] = '| أوامر موجودة متزامنة من قبل (من غير تغيير) | ' . $r['unchanged_synced'] . ' |';
$L[] = '| استثناءات | ' . count($r['exceptions']) . ' |';
$L[] = '| صفوف رأس فقط اتضافت | ' . $r['inserted'] . ($r['schema_ready'] ? '' : ' (عدّ بس)') . ' |';
$L[] = '| شغلانات اتأجلت (رقمها عليه أمر غير محسوم) | ' . $r['held_back_jobs'] . ' |';
$L[] = '| صفوف رأس فقط اتحدثت من أولاب | ' . $r['header_only_refreshed'] . ' |';
$L[] = '| صفوف رأس فقط مش موجودة في أولاب الحالي | ' . $r['header_only_orphans'] . ' |';
$L[] = '';
$L[] = '## الأوامر الموجودة اللي اتغيرت (قبل ← بعد)';
$L[] = '';
if ($r['changed'] === []) {
    $L[] = 'لا شيء.';
} else {
    $L[] = '| id | رقم الأمر | أولاب | النوع | العقد | السنة | المكتب | إجمالي المقاول | إجمالي الاستشاري | التسعير |';
    $L[] = '|---|---|---|---|---|---|---|---|---|---|';
    foreach ($r['changed'] as $c) {
        $o = $c['old'];
        $w = $c['new'];
        $arrow = static fn($a, $b) => (string)$a === (string)$b ? (string)$a : "{$a} ← **{$b}**";
        $L[] = sprintf('| %d | %s | %s | %s | %s | %s | %s | %s | %s | %s |',
            $c['id'], $c['wo_number'], $c['olap_status'] . ($c['evidence'] !== '' ? ' (' . $c['evidence'] . ')' : ''),
            $arrow($o['wo_type'], $w['wo_type']), $arrow($o['contract_no'], $w['contract_no']), $arrow($yr($o['price_year']), $yr($w['price_year'])),
            (string)($w['office_name'] ?? '—'),
            $arrow($n2($c['totals_before'][0]), $n2($c['totals_after'][0])), $arrow($n2($c['totals_before'][1]), $n2($c['totals_after'][1])),
            $c['reprice'] !== '' ? $c['reprice'] : '—');
    }
}
$L[] = '';
$L[] = '## الاستثناءات (ما اتغيرتش)';
$L[] = '';
if ($r['exceptions'] === []) {
    $L[] = 'لا شيء.';
} else {
    $kinds = ['ambiguous' => 'غامض', 'not_in_olap' => 'مش في أولاب', 'collision' => 'تصادم مفتاح', 'plan_only' => 'تخطيط بس'];
    $L[] = '| id | رقم الأمر | النوع | رأس MI PRO (نوع / عقد) | التفاصيل |';
    $L[] = '|---|---|---|---|---|';
    foreach ($r['exceptions'] as $x) {
        $L[] = sprintf('| %d | %s | %s | %s | %s |', $x['id'], $x['wo_number'], $kinds[$x['kind']] ?? $x['kind'], $x['header'], $x['detail']);
    }
}
$L[] = '';
$L[] = '## صفوف رأس فقط حسب العقد';
$L[] = '';
$L[] = '| العقد | سنة الأسعار | الشغلانات |';
$L[] = '|---|---|---|';
foreach ($r['inserted_by_contract'] as $c => $info) {
    $L[] = "| {$c} | " . $yr($info['year']) . " | {$info['jobs']} |";
}
$L[] = '| **الإجمالي** | | **' . $r['inserted'] . '** |';
$L[] = '';
if ($r['unknown_year_contracts'] !== []) {
    $L[] = '**عقود سنتها غير معروفة** (مش في `CatalogRepository::CONTRACT_PRICE_YEARS`؛ price_year = NULL و price_list_ref فاضي، من غير تخمين): '
        . implode('، ', array_map(static fn($c, $n) => "{$c} ({$n})", array_keys($r['unknown_year_contracts']), $r['unknown_year_contracts'])) . '.';
    $L[] = '';
}
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration010', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
file_put_contents($reportFile, implode("\n", $L) . "\n");

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 010 on DB={$dbName}: existing changed=" . count($r['changed'])
    . ' unchanged=' . $r['unchanged_synced'] . ' exceptions=' . count($r['exceptions']) . ' inserted=' . $r['inserted']
    . ' held_back=' . $r['held_back_jobs'] . ' refreshed=' . $r['header_only_refreshed'] . " ({$r['seconds']}s)\n";
echo 'report: ' . $reportFile . "\n";
