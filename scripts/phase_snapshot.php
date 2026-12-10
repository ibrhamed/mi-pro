<?php
declare(strict_types=1);

/**
 * Phase snapshot of the LIVE data, READ-ONLY (writes only the markdown file):
 * per order — header vs أولاب (OLAP), totals, rule errors, unverified BOQ lines, blocking unanswered questions,
 * blockers (same formula as the order page), and whether D-12B / V-31 fire.
 * Usage: php scripts/phase_snapshot.php <label> [out.md]
 */

$root = dirname(__DIR__);
require_once $root . '/src/bootstrap.php';
ini_set('memory_limit', '1G');

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\OlapReportImporter as Olap;
use MiPro\SiteQuestionService;
use MiPro\WorkOrderRepository;

$label = $argv[1] ?? 'snapshot';
$out = $argv[2] ?? $root . '/docs/reports/phase1_' . preg_replace('/\W+/', '_', $label) . '_snapshot.md';
$config = require $root . '/config/config.php';
date_default_timezone_set((string)($config['app']['timezone'] ?? 'Asia/Riyadh'));
$pdo = Database::connect($config['db']);

$m = Olap::merge(Olap::readFile($root . '/references/olap/موقف_أوامر_عمل_مقاول.xlsx')['records'], Olap::readFile($root . '/references/olap/مراجعة_مقايسات_التوزيع.xlsx')['records']);
$byWo = Olap::groupByWoNumber($m['records']);
$svc = new SiteQuestionService($pdo, new CatalogRepository($pdo), new BoqRepository($pdo), new AuditLogger($pdo));
// batch 29: D-09 is counted once, as its unreviewed lines (RulesEngine::COUNTED_AS_LINES_RULES — the order page formula)
$err = $pdo->prepare("SELECT rule_code FROM wo_warnings WHERE work_order_id = :id AND severity = 'error' AND rule_code NOT IN ("
    . implode(',', array_map(static fn(string $c): string => (string)$pdo->quote($c), \MiPro\RulesEngine::COUNTED_AS_LINES_RULES)) . ')');
// review M-A: a line out of the totals (decision D4) is not «unreviewed» — the same count as the order page
$unv = $pdo->prepare("SELECT COUNT(*) FROM wo_boq_items WHERE work_order_id = :id AND verification_state = 'auto_extracted'"
    . ((new BoqRepository($pdo))->hasExcludedColumn() ? ' AND ' . \MiPro\CalculationEngine::countedSql() : ''));
$rc = $pdo->prepare("SELECT rule_code, severity FROM wo_warnings WHERE work_order_id = :id AND rule_code IN ('D-12B','V-31')");
$docCnt = $pdo->prepare('SELECT COUNT(*) FROM wo_documents WHERE work_order_id = :id AND deleted_at IS NULL'); // batch 29 review M6

$L = ['# لقطة الموقع الحي — ' . $label, '', '- الوقت: ' . date('Y-m-d H:i') . ' — قاعدة `' . $config['db']['name'] . '` — قراءة فقط.', '- الموانع = أخطاء القواعد + بنود غير مراجعة + أسئلة مانعة بلا إجابة (نفس معادلة صفحة الأمر).', ''];
$L[] = '| # | رقم الأمر | النظام: نوع / عقد / سنة | أولاب | إجمالي المقاول | أخطاء قواعد | غير مراجع | أسئلة مانعة | **الموانع** | D-12B / V-31 |';
$L[] = '|---|---|---|---|---|---|---|---|---|---|';
$sum = ['orders' => 0, 'blockers' => 0, 'awaiting_docs' => 0, 'd12b' => 0, 'v31' => 0, 'olap_mismatch' => 0];
// BOQ orders only: header-only OLAP rows (migration 010, operational_stage 'olap_header') have no BOQ to snapshot
foreach ($pdo->query('SELECT id, wo_number, wo_type, contract_no, price_year, delivery_date, contractor_total FROM work_orders WHERE ' . WorkOrderRepository::boqScopeSql() . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $o) {
    $id = (int)$o['id'];
    $err->execute([':id' => $id]);
    $errors = $err->fetchAll(PDO::FETCH_COLUMN);
    $unv->execute([':id' => $id]);
    $u = (int)$unv->fetchColumn();
    // batch 29 b-1 + review M6: an empty statement (D-03) on an order with NO active document = «مستني المستندات» — that
    // D-03 and its questions are not counted (listed apart); every other blocker of the order still counts. An order
    // with documents keeps its D-03 in the count («ارفع/جهّز المقايسة»)
    $docCnt->execute([':id' => $id]);
    $awaiting = in_array(\MiPro\RulesEngine::AWAITING_DOCS_RULE, $errors, true) && (int)$docCnt->fetchColumn() === 0;
    $q = $awaiting ? 0 : (int)$svc->checkApprovalGate($id)['unanswered_count'];
    $rc->execute([':id' => $id]);
    $rules = array_map(static fn($r) => $r['rule_code'] . ':' . $r['severity'], $rc->fetchAll(PDO::FETCH_ASSOC));
    $d = Olap::diffOrder($o, $byWo[(string)$o['wo_number']] ?? []);
    $h = $d['olap_header'];
    $olapTxt = $d['status'] === 'ambiguous' ? 'غامض: ' . implode('، ', array_map(static fn($c) => strtok($c, ' '), $d['candidates'])) : ($h === null ? 'غير موجود' : ($h['wo_type'] . ' / ' . $h['contract_no'] . ' / ' . ($h['price_year'] ?? '؟') . ($d['status'] === 'match' ? ' ✓' : ' ✗')));
    $blk = count($errors) - ($awaiting ? 1 : 0) + $u + $q;
    $sum['orders']++;
    $sum['awaiting_docs'] += (int)$awaiting;
    $sum['blockers'] += $blk;
    $sum['d12b'] += (int)in_array('D-12B', array_map(static fn($r) => strtok($r, ':'), $rules), true);
    $sum['v31'] += (int)in_array('V-31', array_map(static fn($r) => strtok($r, ':'), $rules), true);
    $sum['olap_mismatch'] += (int)($d['status'] !== 'match');
    $L[] = sprintf('| %d | %s | %s / %s / %s | %s | %s | %d | %d | %d | **%s** | %s |', $id, $o['wo_number'], $o['wo_type'], $o['contract_no'], $o['price_year'] ?? '—', $olapTxt, number_format((float)$o['contractor_total'], 2), count($errors), $u, $q, $awaiting ? $blk . ' + «' . \MiPro\RulesEngine::AWAITING_DOCS_LABEL . '»' : (string)$blk, $rules === [] ? '—' : implode(' ', $rules));
}
array_splice($L, 4, 0, ['**الملخص:** ' . $sum['orders'] . ' أمر — إجمالي الموانع ' . $sum['blockers'] . ' — «' . \MiPro\RulesEngine::AWAITING_DOCS_LABEL . '» ' . $sum['awaiting_docs'] . ' أمر (D-03 بتاعهم برّه العدّ) — أوامر مختلفة عن أولاب ' . $sum['olap_mismatch'] . ' — D-12B على ' . $sum['d12b'] . ' أمر — V-31 على ' . $sum['v31'] . ' أمر.', '']);
file_put_contents($out, implode("\n", $L) . "\n");
echo 'written ' . $out . ' ' . json_encode($sum) . "\n";
