<?php
declare(strict_types=1);

/**
 * Ground truth for the BOQ engine (owner 2026-12-09): every MI PRO work order that has BOQ lines AND an official SEC
 * certificate amount in أولاب (olap_work_orders.certificate_amount > 0, matched by number + type through OlapRepository)
 * — MI PRO contractor total vs the certificate amount, with the error distribution.
 *
 * READ ONLY: the session is set READ ONLY (SELECT only), nothing is written to the DB. The DB is the configured one
 * (MIPRO_DB_NAME, default mi_pro).
 * When few or no orders qualify, a second, clearly separate table compares the BOQ orders with the OLAP labour cost
 * (تكلفة العمالة) — the SEC value the certificate repeats once issued (20,892 / 20,897 jobs within 1 SAR, see
 * docs/olap_certificates_profile_2026-12-09.md); it is an estimate, NOT a certificate.
 *
 * Usage: php scripts/certified_vs_engine.php [--out=docs/certified_vs_engine_2026-12-09.md]
 */

$root = dirname(__DIR__);
require_once $root . '/src/bootstrap.php';

use MiPro\Database;
use MiPro\OlapRepository;

$out = $root . '/docs/certified_vs_engine_2026-12-09.md';
foreach (array_slice($argv ?? [], 1) as $a) {
    if (str_starts_with($a, '--out=')) {
        $out = $root . '/' . ltrim(substr($a, 6), '/\\');
    }
}

$config = require (is_file($root . '/config/config.php') ? $root . '/config/config.php' : $root . '/config/config.example.php');
$pdo = Database::connect($config['db']);
$pdo->exec('SET SESSION TRANSACTION READ ONLY');
$db = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$olap = new OlapRepository($pdo);

$orders = $pdo->query("
    SELECT w.id, w.wo_number, w.wo_type, w.contract_no, w.status, w.header_source, w.contractor_total,
           (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = w.id) AS boq_lines
    FROM work_orders w
    WHERE w.deleted_at IS NULL AND EXISTS (SELECT 1 FROM wo_boq_items b WHERE b.work_order_id = w.id)
    ORDER BY w.id
")->fetchAll(PDO::FETCH_ASSOC);

$certified = [];
$labour = [];
$notInOlap = [];
foreach ($orders as $o) {
    $s = $olap->forOrder($o);
    if (!$s['found']) {
        $notInOlap[] = [$o, $s];
        continue;
    }
    $row = ['o' => $o, 's' => $s];
    if (($s['certificate_amount'] ?? 0) > 0) {
        $certified[] = $row + ['cmp' => OlapRepository::compareWithEngine($s['certificate_amount'], $o['contractor_total'])];
    } else {
        $labour[] = $row + ['cmp' => OlapRepository::compareWithEngine($s['labor_cost'], $o['contractor_total'])];
    }
}

$money = static fn(?float $v): string => $v === null ? '—' : number_format($v, 2);
$pct = static fn(?float $v): string => $v === null ? '—' : number_format($v, 2) . '%';

/** @param list<array<string, mixed>> $rows */
$distribution = static function (array $rows) use ($money, $pct): string {
    $p = array_values(array_filter(array_map(static fn(array $r): ?float => $r['cmp']['pct'] ?? null, $rows), static fn($v) => $v !== null));
    if ($p === []) {
        return "_No comparable order (both amounts > 0)._\n";
    }
    $abs = array_map('abs', $p);
    sort($abs);
    $n = count($abs);
    $median = $n % 2 ? $abs[intdiv($n, 2)] : ($abs[$n / 2 - 1] + $abs[$n / 2]) / 2;
    $buckets = ['≤ 1%' => 1, '≤ 5%' => 5, '≤ 10%' => 10, '≤ 25%' => 25, '≤ 50%' => 50, '≤ 100%' => 100, '> 100%' => INF];
    $md = "| abs(error) | Orders |\n|---|---|\n";
    $prev = -1.0;
    foreach ($buckets as $label => $lim) {
        $c = count(array_filter($abs, static fn(float $v): bool => $v > $prev && $v <= $lim));
        $md .= "| {$label} | {$c} |\n";
        $prev = $lim;
    }
    $over = count(array_filter($p, static fn(float $v): bool => $v > 0));
    $sumEng = array_sum(array_map(static fn(array $r): float => $r['cmp']['engine'] ?? 0.0, $rows));
    $sumRef = array_sum(array_map(static fn(array $r): float => $r['cmp']['certificate'] ?? 0.0, $rows));
    return $md . "\n- Orders compared: {$n}; MI PRO above the reference: {$over}, below: " . ($n - $over) . ".\n"
        . '- Mean |error| = ' . $pct(array_sum($abs) / $n) . ', median |error| = ' . $pct($median) . ', max |error| = ' . $pct(max($abs)) . ".\n"
        . '- Sum MI PRO = ' . $money($sumEng) . ', sum reference = ' . $money($sumRef) . ', difference = ' . $money($sumEng - $sumRef)
        . ($sumRef > 0 ? ' (' . $pct(($sumEng - $sumRef) / $sumRef * 100) . ')' : '') . ".\n";
};

/** @param list<array<string, mixed>> $rows */
$table = static function (array $rows, string $refLabel, string $refKey) use ($money, $pct): string {
    $md = "| id | wo_number | type | MI PRO status | OLAP status | {$refLabel} | cert date | MI PRO contractor total | diff (MI PRO − ref) | % |\n|---|---|---|---|---|---|---|---|---|---|\n";
    foreach ($rows as $r) {
        $o = $r['o'];
        $s = $r['s'];
        $md .= '| ' . $o['id'] . ' | ' . $o['wo_number'] . ' | ' . $o['wo_type'] . ' | ' . $o['status'] . ' | ' . ($s['status'] ?? '—') . ' | '
            . $money($s[$refKey]) . ' | ' . ($s['cert_date'] ?? '—') . ' | ' . $money((float)$o['contractor_total']) . ' | '
            . $money($r['cmp']['diff'] ?? null) . ' | ' . $pct($r['cmp']['pct'] ?? null) . " |\n";
    }
    return $md;
};

$md = "# Certified orders vs the MI PRO engine (" . date('Y-m-d H:i') . ")\n\n"
    . "Script: `scripts/certified_vs_engine.php` (read only: SELECT in a READ ONLY session). DB: `{$db}`.\n"
    . "Reference: أولاب (OLAP) `olap_work_orders.certificate_amount` (SEC «مبلغ شهادة الإنجاز»), matched to the work order by number + type "
    . "(contract breaks a tie) through `OlapRepository` — never another type's job. MI PRO = `work_orders.contractor_total` (before VAT, = the BOQ line sum).\n\n"
    . "| | Count |\n|---|---|\n"
    . '| MI PRO orders with BOQ lines | ' . count($orders) . " |\n"
    . '| … with an OLAP job of the same number + type | ' . (count($certified) + count($labour)) . " |\n"
    . '| … **with a certificate amount > 0 (qualify)** | **' . count($certified) . "** |\n"
    . '| … not in OLAP under their type | ' . count($notInOlap) . " |\n\n"
    . "## 1. Certified orders (ground truth)\n\n";
if ($certified === []) {
    $md .= "**No MI PRO order with BOQ lines has an OLAP certificate amount yet** — every BOQ order is still «تم تسليم المقاول ولم يتم الاستلام» "
        . "or «تم الاستلام … ولم تصدر شهادة الانجاز» without an amount. There is no ground truth to score the engine against today; "
        . "re-run this script after BOQs are prepared for certified orders (or after the next OLAP import).\n\n";
} else {
    $md .= $table($certified, 'certificate amount', 'certificate_amount') . "\n### Error distribution\n\n" . $distribution($certified) . "\n";
}
$md .= "## 2. Secondary (NOT ground truth): the same BOQ orders vs the OLAP labour cost\n\n"
    . "OLAP «تكلفة العمالة» is the SEC labour value of the job; on certified jobs the certificate amount equals it (20,071 exactly + 821 within 1 SAR "
    . "of 20,897). Before a certificate it is SEC's estimate, so this table only shows how far the BOQ drafts are from it.\n\n"
    . $table($labour, 'OLAP labour cost', 'labor_cost') . "\n### Distribution (vs labour cost)\n\n" . $distribution($labour) . "\n";
if ($notInOlap !== []) {
    $md .= "## 3. BOQ orders whose type is not in OLAP under their number\n\n| id | wo_number | MI PRO type | OLAP types of the number |\n|---|---|---|---|\n";
    foreach ($notInOlap as [$o, $s]) {
        $md .= '| ' . $o['id'] . ' | ' . $o['wo_number'] . ' | ' . $o['wo_type'] . ' | '
            . (implode('، ', array_map(static fn(array $j): string => $j['wo_type'] . ' (' . ($j['status'] ?? '—') . ')', $s['other_jobs'])) ?: '—') . " |\n";
    }
}

file_put_contents($out, $md);
echo "certified_vs_engine on DB={$db}: BOQ orders=" . count($orders) . ', qualify (certificate > 0)=' . count($certified)
    . ', labour-only=' . count($labour) . ', not in OLAP by type=' . count($notInOlap) . "\nwritten: {$out}\n";
