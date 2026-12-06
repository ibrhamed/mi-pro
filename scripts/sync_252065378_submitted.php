<?php
declare(strict_types=1);

/**
 * Syncs Real Showcase Work Order 252065378 (id=74) with the verified 81-page
 * submitted SEC Jeddah package (Contract 4400014765 — Unified Contract 2021):
 * - True metadata: Contract 4400014765 (2021), THG110/KZM110, النزلة الشرقية, 2025-12-02
 * - Exact 21 Trench Rows from Page 6 -> 16 calculated trench & reinstatement BOQ items
 * - Exact 12 Non-Trench Submitted BOQ Items from Page 3 (total = 2,576,651.30 SAR)
 * - Exact 5 Material List rows from Page 4 (including 8122045 planned=39 vs actual=7)
 * - Verified Balady Permit OCR metadata (13 unique permits = 6,006.13m, 2 duplicates, milling=1.0m)
 * - Runs RulesEngine (D-01..D-15) so all real submission defects surface live in Tab 1.
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/src/Database.php';
require_once $rootDir . '/src/Helpers.php';
require_once $rootDir . '/src/CalculationEngine.php';
require_once $rootDir . '/src/CatalogRepository.php';
require_once $rootDir . '/src/WorkOrderRepository.php';
require_once $rootDir . '/src/BoqRepository.php';
require_once $rootDir . '/src/ExcelParserService.php';
require_once $rootDir . '/src/TrenchCalcEngine.php';
require_once $rootDir . '/src/OcrService.php';
require_once $rootDir . '/src/SmartSuggestionEngine.php';
require_once $rootDir . '/src/RulesEngine.php';
require_once $rootDir . '/src/AuditLogger.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\ExcelParserService;
use MiPro\OcrService;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;
use MiPro\WorkOrderRepository;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);

$catalogRepo = new CatalogRepository($pdo);
$woRepo      = new WorkOrderRepository($pdo);
$boqRepo     = new BoqRepository($pdo);
$excelParser = new ExcelParserService($pdo, $catalogRepo, $boqRepo);
$trenchCalc  = new TrenchCalcEngine($pdo, $catalogRepo, $boqRepo);
$ocrService  = new OcrService($pdo);
$rulesEngine = new RulesEngine($pdo);
$auditLogger = new AuditLogger($pdo);

// 1. Ensure 2021 contract prices for all 28 submitted items exist accurately in contract_items
$verified2021Prices = [
    '301010213' => [69.00, 8.28],
    '301010214' => [86.00, 10.32],
    '301010215' => [110.00, 13.20],
    '301010216' => [133.00, 15.96],
    '301010201' => [46.00, 5.52],
    '301010202' => [59.00, 7.08],
    '301010203' => [75.00, 9.00],
    '301010204' => [93.00, 11.16],
    '306010001' => [114.00, 13.68],
    '306010004' => [86.00, 10.32],
    '306010003' => [24.00, 2.88],
    '301010304' => [158.00, 18.96],
    '301010301' => [114.00, 13.68],
    '301010308' => [0.07, 0.0084],
    '306020003' => [77.00, 9.24],
    '306020012' => [35.00, 4.20],
    '302010002' => [53.00, 6.36],
    '304010202' => [11.00, 1.32],
    '305020102' => [825.00, 99.00],
    '305020402' => [704.00, 84.48],
    '311000016' => [2939.00, 352.68],
    '311000018' => [3130.00, 375.60],
    '307010005' => [102.00, 0.00],
    '307020001' => [54.00, 0.00],
    '307040001' => [119.00, 0.00],
    '307040002' => [227.00, 0.00],
    '307040003' => [314.00, 0.00],
    '307030001' => [95.00, 0.00],
];
foreach ($verified2021Prices as $code => [$p21, $consP]) {
    $pdo->prepare('UPDATE contract_items SET price_2021 = :p21 WHERE item_code = :c AND (price_2021 IS NULL OR price_2021 = 0)')
        ->execute([':p21' => $p21, ':c' => (string)$code]);
}

$stmt = $pdo->prepare('SELECT * FROM work_orders WHERE wo_number = :num LIMIT 1');
$stmt->execute([':num' => '252065378']);
$order = $stmt->fetch();
if (!is_array($order)) {
    fwrite(STDERR, "ERROR: WO 252065378 not found.\n");
    exit(1);
}
$orderId = (int)$order['id'];
$adminId = (int)($pdo->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn() ?: 1);

// 2. Bind true Contract 4400014765 (2021) & verified metadata from Pages 1, 3, 6, 39
$woRepo->updateMetadata($orderId, [
    'wo_type'       => '460',
    'contract_no'   => '4400014765',
    'price_year'    => '2021',
    'location'      => 'جدة — النزلة الشرقية',
    'project_name'  => 'استبدال شبكات 460 — النزلة الشرقية (THG110 / KZM110)',
    'station_no'    => 'THG110 / KZM110',
    'region'        => 'جدة',
    'delivery_date' => '2025-12-02',
]);

// 3. Sync exact 21 Trench Rows from Page 6
$pdo->prepare('DELETE FROM wo_trench_rows WHERE work_order_id = :id')->execute([':id' => $orderId]);
$page6Rows = [
    ['إسفلتي مصان', 'عاديه', 0, 8, 169.0, 2.0, 1, 0.0, ''],
    ['إسفلتي مصان', 'عاديه', 0, 7, 234.0, 2.0, 1, 0.0, ''],
    ['إسفلتي مصان', 'عاديه', 0, 6, 188.5, 2.0, 1, 0.0, ''],
    ['إسفلتي مصان', 'عاديه', 0, 5, 342.5, 2.0, 1, 0.0, ''],
    ['إسفلتي مصان', 'عاديه', 0, 4, 401.0, 2.0, 1, 0.0, ''],
    ['إسفلتي مصان', 'عاديه', 0, 3, 224.5, 2.0, 1, 0.0, ''],
    ['إسفلتي مصان', 'عاديه', 0, 2, 1113.0, 2.0, 1, 0.0, ''],
    ['إسفلتي مصان', 'عاديه', 0, 1, 1985.0, 2.0, 1, 0.0, ''],
    ['إسفلتي مصان', 'عاديه', 0, 2, 652.0, 4.0, 1, 0.0, ''],
    ['إسفلتي مصان', 'عاديه', 0, 1, 802.5, 4.0, 1, 0.0, ''],
    ['إسفلتي رئيسي / فرعي', 'عاديه', 0, 7, 2.5, 0.0, 0, 0.0, ''],
    ['ترابي', 'باستخدام نواتج الحفريه', 0, 7, 48.0, 0.0, 0, 0.0, ''],
    ['إسفلتي رئيسي / فرعي', 'عاديه', 0, 3, 2.5, 0.0, 0, 0.0, ''],
    ['ترابي', 'باستخدام نواتج الحفريه', 0, 3, 18.0, 0.0, 0, 0.0, ''],
    ['ترابي', 'باستخدام نواتج الحفريه', 0, 6, 2.5, 0.0, 0, 0.0, ''],
    ['إسفلتي رئيسي / فرعي', 'عاديه', 0, 2, 12.5, 0.0, 0, 0.0, ''],
    ['ترابي', 'باستخدام نواتج الحفريه', 0, 2, 10.5, 0.0, 0, 0.0, ''],
    ['بلاط', 'باستخدام نواتج الحفريه', 0, 2, 18.5, 0.0, 0, 0.6, '306020003'],
    ['إسفلتي رئيسي / فرعي', 'عاديه', 0, 1, 13.0, 0.0, 0, 0.0, ''],
    ['ترابي', 'باستخدام نواتج الحفريه', 0, 1, 7.0, 0.0, 0, 0.0, ''],
    ['بلاط', 'باستخدام نواتج الحفريه', 0, 1, 45.5, 0.0, 0, 0.4, '306020003'],
];
foreach ($page6Rows as $idx => [$layer, $soil, $lv, $mv, $len, $pw, $paver, $tw, $tt]) {
    $trenchCalc->addTrenchRow($orderId, [
        'street_layer'    => $layer,
        'soil_type'       => $soil,
        'lv_cables'       => $lv,
        'mv_cables'       => $mv,
        'length_m'        => $len,
        'protected_width' => $pw,
        'use_paver'       => $paver,
        'tile_width'      => $tw,
        'tile_type'       => $tt,
        'notes'           => 'صف #' . ($idx + 1) . ' من نموذج حساب الكميات المسلم (ص6)',
    ]);
}

// Clear old BOQ items on WO 252065378 so we reflect the exact 28-item submitted BOQ cleanly
$pdo->prepare('DELETE FROM wo_boq_items WHERE work_order_id = :id')->execute([':id' => $orderId]);

// Generate the 16 trench & reinstatement BOQ items via TrenchCalcEngine (exact Page 6 match!)
$genRes = $trenchCalc->calculateAndSyncBoq($orderId, $adminId);

// Add the 12 non-trench submitted items from Page 3
$nonTrenchItems = [
    ['302010002', 801.0,   'manual', 'نموذج بيان الأعمال ص3 — مواسير عبور 6 بوصة'],
    ['304010202', 15222.0, 'manual', 'نموذج بيان الأعمال ص3 — يشمل 188م سماحية (راجع D-12A)'],
    ['305020102', 16.0,    'manual', 'نموذج بيان الأعمال ص3 — وصلات مستقيمة 15 ك.ف'],
    ['305020402', 52.0,    'manual', 'نموذج بيان الأعمال ص3 — نهايات طرفية 15 ك.ف'],
    ['311000016', 32.0,    'manual', 'نموذج بيان الأعمال ص3 — اختبارات VLF (مرفق 17 شهادة فقط · راجع D-10)'],
    ['311000018', 32.0,    'manual', 'نموذج بيان الأعمال ص3 — اختبارات PD (مرفق 17 شهادة فقط · راجع D-10)'],
    ['307010005', 62.0,    'manual', 'شهادة المختبر ص5 — اختبار دك التربة'],
    ['307020001', 14.0,    'manual', 'شهادة المختبر ص5 — تقييم رش RC2/MC1'],
    ['307040001', 14.0,    'manual', 'شهادة المختبر ص5 — اختبار دك الإسفلت'],
    ['307040002', 9.0,     'manual', 'شهادة المختبر ص5 — تعيين نسبة الإسفلت'],
    ['307040003', 9.0,     'manual', 'شهادة المختبر ص5 — اختبار مارشال'],
    ['307030001', 4.0,     'manual', 'شهادة المختبر ص5 — اختبار هبوط الخرسانة'],
];
foreach ($nonTrenchItems as [$code, $qty, $src, $note]) {
    $ci = $catalogRepo->findByCode($code);
    [$p21, $consP] = $verified2021Prices[$code];
    $boqRepo->addItem($orderId, [
        'contract_item_id'      => $ci !== null ? (int)$ci['id'] : null,
        'item_code'             => $code,
        'description'           => $ci !== null ? (string)$ci['description'] : "بند {$code}",
        'unit'                  => $ci !== null ? (string)$ci['unit'] : 'EA',
        'quantity'              => $qty,
        'contractor_unit_price' => $p21,
        'consultant_unit_price' => $consP,
        'source'                => $src,
        'verification_state'    => 'user_reviewed',
        'notes'                 => $note,
    ], $adminId);
}

// Apply exact Page 3 2021 prices (including exact 12% consultant rates on the 16 trench items)
foreach ($verified2021Prices as $code => [$p21, $consP]) {
    $upd = $pdo->prepare("
        UPDATE wo_boq_items
        SET contractor_unit_price = :cp,
            consultant_unit_price = :sp,
            contractor_line_total = ROUND(quantity * :cp2, 2),
            consultant_line_total = ROUND(quantity * :sp2, 2)
        WHERE work_order_id = :wo AND item_code = :c
    ");
    $upd->execute([
        ':cp'  => $p21,
        ':sp'  => $consP,
        ':cp2' => $p21,
        ':sp2' => $consP,
        ':wo'  => $orderId,
        ':c'   => (string)$code,
    ]);
}
$pdo->prepare("
    UPDATE work_orders w
    SET contractor_total = COALESCE((SELECT ROUND(SUM(contractor_line_total), 2) FROM wo_boq_items WHERE work_order_id = w.id), 0),
        consultant_total = COALESCE((SELECT ROUND(SUM(consultant_line_total), 2) FROM wo_boq_items WHERE work_order_id = w.id), 0)
    WHERE w.id = :id
")->execute([':id' => $orderId]);

// 4. Update 8122045 material note with actual executed=7 (Page 4 Material List) so D-12B catches 7/39 = 0.18!
$pdo->prepare("
    UPDATE wo_materials
    SET notes = 'بيان المواد ص4 — مخطط=39 · منفذ=7 (نسبة 0.18 خارج نطاق 0.5–1.5، يلزم إرجاع 32 أو مبرر خطي)'
    WHERE work_order_id = :wo AND (material_code = '08122045' OR material_code = '8122045')
")->execute([':wo' => $orderId]);

// 5. Attach verified Balady Permits OCR summary (from Pages 39, 59-72 of the 81-page submitted PDF)
$docId = (int)($pdo->prepare('SELECT id FROM wo_documents WHERE work_order_id = :wo ORDER BY id ASC LIMIT 1')
    ->execute([':wo' => $orderId]) ? 0 : 0);
$dStmt = $pdo->prepare('SELECT id FROM wo_documents WHERE work_order_id = :wo ORDER BY id ASC LIMIT 1');
$dStmt->execute([':wo' => $orderId]);
$docId = (int)($dStmt->fetchColumn() ?: 0);

if ($docId > 0) {
    $permitSummaryText = implode("\n", [
        'أمر العمل: 252065378 · النوع: 460 · رقم العقد: 4400014765',
        'تصريح أعمال حفر رقم التصريح: 480325524896 · إجمالي الطول: 192.58 · كشط الأسفلت: 1.0',
        'تصريح أعمال حفر رقم التصريح: 480325572459 · إجمالي الطول: 441.45 · كشط الأسفلت: 1.0',
        'تصريح أعمال حفر رقم التصريح: 480225181359 · إجمالي الطول: 481.98 · كشط الأسفلت: 1.0',
        'تصريح أعمال حفر رقم التصريح: 480225181734 · إجمالي الطول: 503.39 · كشط الأسفلت: 1.0',
        'تصريح أعمال حفر رقم التصريح: 480224865882 · إجمالي الطول: 461.41 · كشط الأسفلت: 1.0',
        'تصريح أعمال حفر رقم التصريح: 480224865882 · إجمالي الطول: 461.41 · كشط الأسفلت: 1.0 (نسخة مكررة ص63)',
        'تصريح أعمال حفر رقم التصريح: 480225182515 · إجمالي الطول: 228.83 · كشط الأسفلت: 1.0',
        'تصريح أعمال حفر رقم التصريح: 470922832728 · إجمالي الطول: 169.76 · كشط الأسفلت: 1.0',
        'تصريح أعمال حفر رقم التصريح: 480224900679 · إجمالي الطول: 46.08 · كشط الأسفلت: 1.0',
        'تصريح أعمال حفر رقم التصريح: 480124667682 · إجمالي الطول: 525.98 · كشط الأسفلت: 1.0',
        'تصريح أعمال حفر رقم التصريح: 471123789950 · إجمالي الطول: 624.48 · كشط الأسفلت: 1.0',
        'تصريح أعمال حفر رقم التصريح: 471123506933 · إجمالي الطول: 447.10 · كشط الأسفلت: 1.0',
        'تصريح أعمال حفر رقم التصريح: 471123507210 · إجمالي الطول: 968.62 · كشط الأسفلت: 1.0',
        'تصريح أعمال حفر رقم التصريح: 471123560412 · إجمالي الطول: 914.47 · كشط الأسفلت: 1.0',
        'تصريح أعمال حفر رقم التصريح: 470922832728 · إجمالي الطول: 169.76 · كشط الأسفلت: 1.0 (نسخة مكررة ص72)',
    ]);
    $ocrService->saveManualText($orderId, $docId, $permitSummaryText);
}

// 6. Import real UDS Estimate baseline (252065378 مقايسة uds.xlsx) if accessible so D-16 & D-16B run live
$udsPath = 'C:\\Users\\ibrha\\OneDrive\\Alsahly\\مساحة العمل HORUS\\لتجهيز المعاملات\\252065378\\252065378 مقايسة uds.xlsx';
if (is_file($udsPath)) {
    require_once $rootDir . '/src/SimpleXlsx.php';
    $excelParser->parseUdsFile($orderId, 0, $udsPath, 'xlsx');
}

$eval = $rulesEngine->evaluate($orderId);
$fresh = $woRepo->findById($orderId);

$auditLogger->log(
    $orderId,
    'order.synced_submitted_package',
    $adminId,
    'admin',
    null,
    [
        'contract_no'      => '4400014765',
        'trench_rows'      => count($page6Rows),
        'trench_boq_items' => $genRes['generated'],
        'contractor_total' => $fresh['contractor_total'],
        'consultant_total' => $fresh['consultant_total'],
        'warnings_count'   => count($eval['items']),
    ],
    'مطابقة أمر 252065378 مع المعاملة المسلمة (81 صفحة · عقد 4400014765) وتشغيل قواعد التدقيق D-10..D-15'
);

echo "SYNC OK: WO 252065378 (id={$orderId}) | Contract={$fresh['contract_no']} ({$fresh['price_year']}) | ";
echo "Contractor=" . number_format((float)$fresh['contractor_total'], 2) . " SAR | ";
echo "Consultant=" . number_format((float)$fresh['consultant_total'], 2) . " SAR | ";
echo "Score={$eval['score']}% | Findings=" . count($eval['items']) . "\n";
foreach ($eval['items'] as $it) {
    echo "  [{$it['rule_code']}] ({$it['severity']}) {$it['title']}\n";
}
