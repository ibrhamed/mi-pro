<?php
declare(strict_types=1);

/**
 * أولاب (OLAP) ↔ MI PRO work-order header diff — READ-ONLY (writes only the markdown report).
 * Usage: php scripts/olap_diff_report.php [out.md]   (default docs/reports/olap_diff.md)
 */

$root = dirname(__DIR__);
require_once $root . '/src/bootstrap.php';
ini_set('memory_limit', '1G');

use MiPro\Database;
use MiPro\OlapReportImporter as Olap;
use MiPro\WorkOrderRepository;

$out = $argv[1] ?? $root . '/docs/reports/olap_diff.md';
$config = require $root . '/config/config.php';
$pdo = Database::connect($config['db']);

$statusFile = $root . '/references/olap/موقف_أوامر_عمل_مقاول.xlsx';
$reviewFile = $root . '/references/olap/مراجعة_مقايسات_التوزيع.xlsx';
$m = Olap::merge(Olap::readFile($statusFile)['records'], Olap::readFile($reviewFile)['records']);
$byWo = Olap::groupByWoNumber($m['records']);
$types = Olap::typeDictionary($m['records']);
$mapping = [];
foreach (array_slice(array_map('str_getcsv', file($root . '/database/migrations/data/007_olap_wo_types_mapping.csv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)), 1) as [$c, $sc, $st, $n]) {
    $mapping[$c] = ['scenario' => $sc, 'status' => $st, 'notes' => $n];
}
$fmt = static fn($v) => $v === null ? '—' : (is_float($v) || is_int($v) ? number_format((float)$v, 0) : (string)$v);

// BOQ orders only: header-only OLAP rows (migration 010) ARE the OLAP header, nothing to diff
$orders = $pdo->query('SELECT id, wo_number, wo_type, contract_no, price_year, delivery_date, contractor_total FROM work_orders WHERE ' . WorkOrderRepository::boqScopeSql() . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$rows = [];
$count = ['match' => 0, 'diff' => 0, 'ambiguous' => 0, 'not_in_olap' => 0];
$fieldCount = [];
foreach ($orders as $o) {
    $d = Olap::diffOrder($o, $byWo[(string)$o['wo_number']] ?? []);
    $count[$d['status']]++;
    foreach (array_keys($d['diffs']) as $f) {
        $fieldCount[$f] = ($fieldCount[$f] ?? 0) + 1;
    }
    $rows[] = [$o, $d];
}

$L = [];
$L[] = '# أولاب (OLAP) ↔ MI PRO — فروقات رأس أمر العمل (dry-run، قراءة فقط)';
$L[] = '';
$L[] = '- التاريخ: ' . date('Y-m-d H:i') . ' — قاعدة: `' . $config['db']['name'] . '` — لم يُكتب أي شيء في قاعدة البيانات.';
$L[] = '- المصدر: `references/olap/' . basename($statusFile) . '` (sha256 ' . substr((string)hash_file('sha256', $statusFile), 0, 16) . ') + `' . basename($reviewFile) . '` (sha256 ' . substr((string)hash_file('sha256', $reviewFile), 0, 16) . ').';
$L[] = '- أولاب: ' . count($m['records']) . ' شغلانة على ' . count($byWo) . ' رقم أمر عمل، ' . count($types) . ' نوع. المفتاح الفريد = (رقم الأمر + رمز النوع + رقم العقد).';
$L[] = '';
$L[] = '## الملخص';
$L[] = '';
$L[] = '| الحالة | العدد |';
$L[] = '|---|---|';
foreach (['match' => 'مطابق', 'diff' => 'فيه فروقات', 'ambiguous' => 'غامض (أكثر من شغلانة بنفس الرقم ومفيش واحدة بنفس النوع)', 'not_in_olap' => 'مش موجود في أولاب'] as $k => $label) {
    $L[] = "| {$label} | {$count[$k]} |";
}
$L[] = '| **الإجمالي** | ' . count($orders) . ' |';
$L[] = '';
$L[] = 'الحقول المختلفة: ' . ($fieldCount === [] ? 'لا شيء' : implode('، ', array_map(static fn($f, $n) => "{$f} = {$n}", array_keys($fieldCount), $fieldCount)));
$L[] = '';
$L[] = '## التفاصيل لكل أمر';
$L[] = '';
$L[] = '| # | رقم الأمر | الحالة | النظام: نوع / عقد / سنة | أولاب: نوع / عقد / سنة | اسم النوع في أولاب | سيناريو النوع | إجمالي النظام | عمالة أولاب | النسبة | شغلانات أخرى بنفس الرقم |';
$L[] = '|---|---|---|---|---|---|---|---|---|---|---|';
foreach ($rows as [$o, $d]) {
    $h = $d['olap_header'];
    $tc = $h['wo_type'] ?? null;
    $mp = $tc !== null ? ($mapping[$tc] ?? ['scenario' => '', 'status' => 'unmapped']) : null;
    $mark = static fn($f, $v) => isset($d['diffs'][$f]) ? "**{$v}**" : $v;
    $L[] = sprintf('| %d | %s | %s | %s / %s / %s | %s | %s | %s | %s | %s | %s | %s |',
        $o['id'], $o['wo_number'], $d['status'],
        $o['wo_type'] ?? '—', $o['contract_no'] ?? '—', $o['price_year'] ?? '—',
        $h === null ? '—' : $mark('wo_type', $h['wo_type']) . ' / ' . $mark('contract_no', $h['contract_no']) . ' / ' . $mark('price_year', (string)($h['price_year'] ?? '؟')),
        $h['wo_type_name'] ?? '—',
        $mp === null ? '—' : (($mp['scenario'] ?: '—') . ' (' . $mp['status'] . ')'),
        $fmt((float)$o['contractor_total']), $fmt($h['labor_cost'] ?? null),
        $d['labor_ratio'] === null ? '—' : number_format($d['labor_ratio'], 2),
        $d['candidates'] === [] ? '—' : implode('<br>', $d['candidates']));
}
$L[] = '';
$L[] = '## قاموس الأنواع — الفجوات (الأنواع اللي عندنا أوامر عليها أو ليها سيناريو)';
$L[] = '';
$sysTypes = array_count_values(array_map(static fn($o) => (string)$o['wo_type'], $orders));
$L[] = '| النوع | الاسم في أولاب | أوامر أولاب | أوامر النظام | السيناريو | الحالة | ملاحظة |';
$L[] = '|---|---|---|---|---|---|---|';
foreach ($types as $code => $t) {
    $mp = $mapping[$code] ?? null;
    if ($mp === null && !isset($sysTypes[$code])) {
        continue;
    }
    $L[] = sprintf('| %s | %s | %d | %d | %s | %s | %s |', $code, $t['type_name'], $t['olap_count'], $sysTypes[$code] ?? 0, $mp['scenario'] ?? '—', $mp['status'] ?? 'unmapped', $mp['notes'] ?? '');
}
$unmapped = count($types) - count(array_intersect_key($mapping, $types));
$L[] = '';
$L[] = "باقي الأنواع ({$unmapped} نوع) مالهاش سيناريو مقايسة في النظام حالياً (`unmapped`). القائمة الكاملة في جدول `olap_wo_types` بعد migration 007.";
file_put_contents($out, implode("\n", $L) . "\n");
echo 'written ' . $out . ' | ' . json_encode($count) . ' fields=' . json_encode($fieldCount) . "\n";
