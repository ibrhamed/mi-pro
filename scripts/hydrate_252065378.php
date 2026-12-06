<?php
declare(strict_types=1);

/**
 * 1. Idempotently seeds the 17 official SEC Soil, Asphalt & Concrete Lab Test items
 *    (شهادة إنجاز اختبارات مواد الدفان والإسفلت وأعمال الدك) into contract_items.
 * 2. Hydrates and reprices real showcase Work Order 252065378 with verified
 *    Lab Test items (13,995.00 SAR) and YSMS0H9 SAP Materials (5 items).
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/src/Database.php';
require_once $rootDir . '/src/Helpers.php';
require_once $rootDir . '/src/CalculationEngine.php';
require_once $rootDir . '/src/CatalogRepository.php';
require_once $rootDir . '/src/BoqRepository.php';
require_once $rootDir . '/src/ExcelParserService.php';
require_once $rootDir . '/src/TrenchCalcEngine.php';
require_once $rootDir . '/src/RulesEngine.php';
require_once $rootDir . '/src/AuditLogger.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\ExcelParserService;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);

$catalogRepo = new CatalogRepository($pdo);
$boqRepo     = new BoqRepository($pdo);
$excelParser = new ExcelParserService($pdo, $catalogRepo, $boqRepo);
$trenchCalc  = new TrenchCalcEngine($pdo, $catalogRepo, $boqRepo);
$rulesEngine = new RulesEngine($pdo);
$auditLogger = new AuditLogger($pdo);

// 0. Seed the 17 official SEC Lab Test items into contract_items (non-destructive upsert)
$officialLabCatalog = [
    ['307010005', 'اختبار دك التربة للكثافة الحقلية', 'اختبار', 102.00],
    ['307010001', 'تصنيف التربة (التدرج الحبيبي - حدود أتربرج)', 'عينة', 168.00],
    ['307010002', 'الكثافة القصوى للتربة (طريقة بروكتر)', 'عينة', 207.00],
    ['307010003', 'نسبة تحمل التربة (اختبار كاليفورنيا CBR)', 'عينة', 401.00],
    ['307010004', 'المكافئ الرملي', 'عينة', 165.00],
    ['307020001', 'تقييم الرش لمادتي أر سي 2 / أم سي 1 (RC2/MC1)', 'موقع', 54.00],
    ['307020002', 'تقييم بلاط الأرصفة والبردورات', 'موقع', 52.00],
    ['307020003', 'الاختبار النظري للمواقع الترابية', 'موقع', 58.00],
    ['307020004', 'تقييم تلفيات الشوارع', 'موقع', 69.00],
    ['307040001', 'اختبار دك الإسفلت بأخذ قوالب إسفلتية أو باستخدام الجهاز النووي بالموقع', 'اختبار', 119.00],
    ['307040002', 'تعيين نسبة الإسفلت والتدرج الحبيبي', 'عينة', 227.00],
    ['307040003', 'اختبار مارشال (الثبات - الانسياب - الكثافة القصوى - الفاقد في الثبات)', 'عينة', 314.00],
    ['307050001', 'حفر وقطع وتجهيز الحفرية للاختبارات', 'موقع', 327.00],
    ['307050002', 'حفر وقطع الإسفلت لأخذ عينة إسفلتية', 'عينة', 235.00],
    ['307050003', 'اختبار المقاومة النوعية الحرارية للحفريات العريضة', 'عينة', 329.00],
    ['307030001', 'اختبار هبوط الخرسانة مع قياس درجة الحرارة', 'عينة', 95.00],
    ['307030002', 'إعداد القوالب الخرسانية وصبها مع الكسر لعمل الاختبارات', 'عينة', 177.00],
];

$seededLab = 0;
foreach ($officialLabCatalog as [$code, $desc, $unit, $price]) {
    $catalogRepo->upsert([
        'item_code'        => $code,
        'description'      => $desc,
        'unit'             => $unit,
        'category'         => 'اختبارات التربة والإسفلت (المختبر)',
        'contractor_price' => $price,
        'consultant_price' => 0.00,
        'wo_types'         => '*',
    ]);
    $pdo->prepare('UPDATE contract_items SET price_2021 = :p WHERE item_code = :c AND price_2021 IS NULL')
        ->execute([':p' => $price, ':c' => $code]);
    $seededLab++;
}

$stmt = $pdo->prepare('SELECT * FROM work_orders WHERE wo_number = :num LIMIT 1');
$stmt->execute([':num' => '252065378']);
$order = $stmt->fetch();

if (!is_array($order)) {
    fwrite(STDERR, "ERROR: Work Order 252065378 not found in mi_pro.\n");
    exit(1);
}

$orderId = (int)$order['id'];
$adminId = (int)($pdo->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn() ?: 1);

// 1. Verified Lab Test Certificate Items (idempotent check by item_code)
$existingCodes = [];
foreach ($boqRepo->listByOrder($orderId) as $bi) {
    $existingCodes[(string)$bi['item_code']] = true;
}

$labPayload = [
    '307010005' => '62',
    '307020001' => '14',
    '307040001' => '14',
    '307040002' => '9',
    '307040003' => '9',
    '307030001' => '4',
];

$postLab = [];
foreach ($labPayload as $code => $qty) {
    if (!isset($existingCodes[$code])) {
        $postLab['lab_' . $code] = $qty;
    }
}

$labAdded = 0;
if ($postLab !== []) {
    $res = $trenchCalc->addLabTestItems($orderId, $postLab, $adminId);
    $labAdded = (int)$res['added'];
}

// Reprice WO 252065378 so newly seeded lab catalog prices bind cleanly
$repriceRes = $boqRepo->repriceForOrderContract($orderId, $order);

// 2. Verified YSMS0H9 SAP Materials (idempotent check by material_code)
$existingMats = [];
foreach ($excelParser->listMaterials($orderId) as $m) {
    $existingMats[(string)$m['material_code']] = true;
}

$sapItems = [
    ['08114004', 'CABLE,PWR,15KV,AL,3X500/35MM2,XLPE/LLDPE (YSMS0H9)', 'M', 11932.0, 0.0],
    ['08121144', 'TERM KIT,PM,RT,15KV,3X500/35MM2,AL,I/D (YSMS0H9)', 'KIT', 53.0, 0.0],
    ['08121150', 'SPLICE KIT:CABLE,HEAT/COLD SHRINK,STRAIGHT (YSMS0H9)', 'KIT', 11.0, 0.0],
    ['08121152', 'TERM KIT,STR,PM,15KV,3X500/35MM2,AL,I/D (YSMS0H9)', 'KIT', 13.0, 0.0],
    ['08122045', 'CONN,ELEC,TERM,15KV,500SQMM,BI,4HPAD (YSMS0H9)', 'EA', 39.0, 0.0],
];

$matAdded = 0;
foreach ($sapItems as [$mCode, $mDesc, $mUnit, $disb, $ret]) {
    if (isset($existingMats[$mCode])) {
        continue;
    }
    $cStmt = $pdo->prepare('SELECT description, unit, unit_price FROM sec_materials_catalog WHERE material_code = :c OR material_code = :c2 LIMIT 1');
    $cStmt->execute([':c' => $mCode, ':c2' => '9' . $mCode]);
    $catMat = $cStmt->fetch();
    $desc = is_array($catMat) && !empty($catMat['description']) ? (string)$catMat['description'] : $mDesc;
    $unit = is_array($catMat) && !empty($catMat['unit']) ? (string)$catMat['unit'] : $mUnit;
    $cost = is_array($catMat) && $catMat['unit_price'] !== null ? (float)$catMat['unit_price'] : 0.0;

    $excelParser->addManualMaterial($orderId, $mCode, $desc, $unit, $disb, $ret, $cost, 'مستخرج من صفحة صرفية YSMS0H9 لأمر 252065378');
    $matAdded++;
}

$eval = $rulesEngine->evaluate($orderId);
$auditLogger->log(
    $orderId,
    'order.hydrated_real_docs',
    $adminId,
    'admin',
    null,
    ['lab_catalog_seeded' => $seededLab, 'repriced' => $repriceRes['updated'], 'lab_items_added' => $labAdded, 'sap_materials_added' => $matAdded],
    'استكمال كتالوج بنود المختبر (17 بنداً) وتسعير بنود المختبر لأمر 252065378'
);

$fresh = $pdo->query("SELECT id, wo_number, contractor_total, consultant_total, readiness_score FROM work_orders WHERE id = {$orderId}")->fetch();
$catCount = (int)$pdo->query("SELECT COUNT(*) FROM contract_items")->fetchColumn();
echo "Catalog total items: {$catCount} (17 SEC Lab Test items seeded)\n";
echo "WO 252065378 (id={$orderId}) updated:\n";
echo "  Repriced items: {$repriceRes['updated']} (missing: {$repriceRes['missing_price']})\n";
echo "  Contractor Total: " . number_format((float)$fresh['contractor_total'], 2) . " SAR\n";
echo "  Consultant Total: " . number_format((float)$fresh['consultant_total'], 2) . " SAR\n";
echo "  Readiness Score: {$eval['score']}% (Errors: {$eval['errors']}, Warnings: {$eval['warnings']})\n";
