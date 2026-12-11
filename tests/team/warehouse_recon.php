<?php
declare(strict_types=1);

/**
 * MI PRO — board item 5 «موازنة المستودع» (2026-12-11): الصافي = المصروف (بيان المستودع) − المنفّذ (الحصر) − المرتجع
 * (بيان المستودع) ← مطلوب صرفه / مطلوب إرجاعه / متوازن / معلّق؛ D-02B معلومة من غير نقط جاهزية؛ عناوين V-21 / V-22 / S-01.
 * W-1..W-9 need no data (synthetic statement rows); W-10..W-14 read a private DB (a copy of mipro_test, migration 088 applied)
 * and evaluate one order there (RulesEngine writes its warnings / readiness on that private DB only).
 * Usage: MIPRO_DB_NAME=mipro_test_whrecon php tests/team/warehouse_recon.php
 */

$root = dirname(__DIR__, 2);
$dbEnv = (string)getenv('MIPRO_DB_NAME');
if (preg_match('/^mipro_(test|wt)_[a-z0-9_]+$/', $dbEnv) !== 1) {
    fwrite(STDERR, "ABORT: set MIPRO_DB_NAME to a mipro_test_* / mipro_wt_* database (got '" . ($dbEnv !== '' ? $dbEnv : '?') . "').\n");
    exit(2);
}

require_once $root . '/src/bootstrap.php';

use MiPro\Database;
use MiPro\RuleRegistry;
use MiPro\RulesEngine;
use MiPro\WarehouseReconciliation as W;

$config = require $root . '/config/config.php';
if ((string)$config['db']['name'] !== $dbEnv) {
    fwrite(STDERR, "ABORT: config DB '{$config['db']['name']}' is not MIPRO_DB_NAME '{$dbEnv}'.\n");
    exit(2);
}

function check(bool $cond, string $msg): void
{
    if (!$cond) {
        echo "FAIL: {$msg}\n";
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

/** A warehouse statement as the OCR stores it: «WAREHOUSE: code|used|issued|returned|balance». */
$stmt = static fn(int $doc, array $lines): array => ['document_id' => $doc, 'extracted_text' => '',
    'extracted_items_json' => json_encode(array_map(static fn(string $l): array => ['context' => 'WAREHOUSE: ' . $l], $lines))];
$mat = static fn(string $code, ?float $exec): array => ['material_code' => $code, 'description' => 'T ' . $code, 'unit' => 'M', 'exec_qty' => $exec];
$by = static function (array $rows): array {
    $o = [];
    foreach ($rows as $r) {
        $o[ltrim($r['code'], '0')] = $r;
    }
    return $o;
};

// issued − used − returned = balance on every statement row (the reader's own consistency check)
$ocr = [$stmt(11, ['8111006|80|100|5|15', '8111007|60|50|0|', '8321012|25|30|5|0', '8569114|4|9|1|4'])];
$r = $by(W::forOrder([$mat('08111006', 80.0), $mat('08111007', 60.0), $mat('08321012', 25.0), $mat('08999001', 3.0)], $ocr));

check($r['8111006']['status'] === 'return' && abs($r['8111006']['net'] - 15.0) < 1e-6 && abs($r['8111006']['quantity'] - 15.0) < 1e-6,
    'W-1 موجب: 100 − 80 − 5 = 15 ← مطلوب إرجاعه 15');
check($r['8111007']['status'] === 'issue' && abs($r['8111007']['net'] + 10.0) < 1e-6 && abs($r['8111007']['quantity'] - 10.0) < 1e-6,
    'W-2 سالب: 50 − 60 − 0 = −10 ← مطلوب صرفه 10');
check($r['8321012']['status'] === 'balanced' && abs((float)$r['8321012']['net']) < 1e-6, 'W-3 صفر: 30 − 25 − 5 = 0 ← متوازن');
check($r['8999001']['status'] === 'pending' && $r['8999001']['issued'] === null && in_array(W::NOT_IN_STATEMENT, $r['8999001']['reasons'], true),
    'W-4 مادة مش في البيان ← معلّق بسببه، والمصروف فاضي مش 0');
check($r['8569114']['status'] === 'pending' && in_array(W::NOT_IN_MATERIALS, $r['8569114']['reasons'], true) && $r['8569114']['issued'] === 9.0,
    'W-5 كود في البيان ومش في مواد الأمر ← صف معلّق بسببه (قيمه المقروءة ظاهرة)');

$none = W::forOrder([$mat('08111006', 80.0)], []);
check($none[0]['status'] === 'pending' && $none[0]['issued'] === null && $none[0]['returned'] === null && $none[0]['reasons'] === [W::NO_STATEMENT],
    'W-6 مفيش بيان مستودع ← «معلّق: مفيش بيان مستودع» والخانات فاضية (مش صفر)');

$noExec = W::forOrder([$mat('08111006', null)], $ocr);
check($noExec[0]['status'] === 'pending' && $noExec[0]['net'] === null && str_contains(implode(' ', $noExec[0]['reasons']), 'الحصر'),
    'W-7 المنفّذ (الحصر) مش متاح ← معلّق، ومفيش صافي');

$two = W::forOrder([$mat('08111006', 80.0)], [$stmt(11, ['8111006|80|100|5|15']), $stmt(12, ['8111006|80|110|5|25'])]);
check($two[0]['status'] === 'pending' && $two[0]['issued'] === null && str_contains(implode(' ', $two[0]['reasons']), 'قراءتين مختلفتين'),
    'W-8 بيانين مختلفين في المصروف ← معلّق، ومفيش اختيار واحد من الاتنين');

$fault = W::forOrder([$mat('08111006', 80.0)], [$stmt(11, ['8111006|80|100|5|99'])]);
check($fault[0]['status'] === 'pending' && $fault[0]['issued'] === null && str_contains(implode(' ', $fault[0]['reasons']), 'مش متسق'),
    'W-9 صف بيان مش متسق (100 − 80 − 5 ≠ 99) ← معلّق، ومش مقروء');

$usedDiff = W::forOrder([$mat('08111006', 80.0)], [$stmt(11, ['8111006|80|100|5|15']), $stmt(12, ['8111006|70|100|5|25'])]);
check($usedDiff[0]['status'] === 'return' && abs($usedDiff[0]['net'] - 15.0) < 1e-6 && $usedDiff[0]['used_site'] === null && $usedDiff[0]['notes'] !== [],
    'W-9b «المستخدم بالموقع» مختلف بين بيانين (80 / 70) ← ملاحظة بس، والصافي 15 محسوب (عمود مقارنة)');

// S-12 merged into the section (coordinator 2026-12-11): a statement on the order ⇒ no estimate; none ⇒ the estimate stays
$s12 = [['material_code' => '08111006', 'disbursed_qty' => 100, 'executed_qty' => 80, 'suggested_return_qty' => 20, 'reason' => 'x', 'source_id' => 'S-12']];
check(W::returnEstimates($s12, $ocr) === [] && W::returnEstimates($s12, []) === $s12,
    'W-9c S-12 «مرتجع مقترح»: بيختفي لو فيه بيان مستودع (الموازنة هي المصدر الوحيد)، ويفضل «تقدير مبدئي» لو مفيش بيان');
$renderRecon = static function (array $materials, array $ocrResults, array $returnMatSuggestions) use ($root): string {
    ob_start();
    include $root . '/templates/orders/partials/warehouse_recon.php';
    return (string)ob_get_clean();
};
$hNo = $renderRecon([$mat('08111006', 80.0)], [], $s12);
$hYes = $renderRecon([$mat('08111006', 80.0)], $ocr, $s12);
$tab = (string)file_get_contents($root . '/templates/orders/tabs/materials.php');
check(str_contains($hNo, 'تقدير مبدئي (مفيش بيان مستودع)') && !str_contains($hYes, 'تقدير مبدئي') && str_contains($hYes, 'مطلوب إرجاعه 15.00')
    && !str_contains($tab, 'مرتجعات مستودع مقترحة (<?=') && !str_contains($tab, '+ count($returnMatSuggestions)'),
    'W-9d القسم: التقدير جوه «موازنة المستودع» بس من غير بيان، ومفيش قسم S-12 منفصل في تبويب المواد');

// ---- private DB
$pdo = Database::connect($config['db']);
$all = W::portfolio($pdo);
$orders = array_values(array_unique(array_column($all, 'order_id')));
$c = W::counts($all);
check($orders !== [] && array_sum($c) === count($all), 'W-10 /warehouse: ' . count($orders) . ' أمر و' . count($all) . ' صف، والعدّ حسب الإجراء = عدد الصفوف ' . json_encode($c, JSON_UNESCAPED_UNICODE));
check(array_filter($all, static fn(array $x): bool => $x['status'] !== 'pending' && ($x['issued'] === null || $x['exec'] === null || $x['returned'] === null)) === [],
    'W-11 مفيش صافي من غير المصروف والمنفّذ والمرتجع الثلاثة');

$titles = $pdo->query("SELECT rule_id, title FROM rules WHERE rule_id IN ('V-21','V-22','S-01')")->fetchAll(PDO::FETCH_KEY_PAIR);
$ok = true;
foreach (['V-21', 'V-22', 'S-01'] as $rid) {
    $ok = $ok && isset($titles[$rid]) && $titles[$rid] === RuleRegistry::canonicalDefinition($rid)['title'] && !str_contains($titles[$rid], 'SAP');
}
check($ok, 'W-12 عناوين V-21 / V-22 / S-01 من غير «SAP» وزي السجل (migration 088)');

$oid = (int)$pdo->query("SELECT o.id FROM work_orders o WHERE o.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM wo_documents d WHERE d.work_order_id = o.id AND d.doc_type = 'sap_excel' AND d.deleted_at IS NULL) AND NOT EXISTS (SELECT 1 FROM wo_materials m WHERE m.work_order_id = o.id) AND EXISTS (SELECT 1 FROM wo_boq_items b WHERE b.work_order_id = o.id) ORDER BY o.id LIMIT 1")->fetchColumn();
$money = static fn(): string => (string)$pdo->query('SELECT CONCAT(contractor_total, "/", consultant_total) FROM work_orders WHERE id = ' . $oid)->fetchColumn();
$m0 = $money();
$ev = (new RulesEngine($pdo))->evaluate($oid);
$d02b = array_values(array_filter($ev['items'], static fn(array $i): bool => $i['rule_code'] === 'D-02B'));
check($oid > 0 && count($d02b) === 1 && $d02b[0]['severity'] === 'info', "W-13 أمر #{$oid} من غير صرفية SAP: D-02B = معلومة (مش تحذير)");
check($money() === $m0, 'W-14 تقييم الأمر ما غيّرش الفلوس (' . $m0 . ')');

echo "ALL PASS\n";
