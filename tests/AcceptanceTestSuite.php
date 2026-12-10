<?php
declare(strict_types=1);

/**
 * MI PRO — Independent Real-Data Acceptance Criteria Suite (AC-01 .. AC-10 + Spec §9 Benchmark)
 * Honest, zero-shortcut verification of every acceptance criterion in docs/MI-PRO-Rules-Spec.md §10.
 */

$root = dirname(__DIR__);
require_once __DIR__ . '/TestEnv.php';
require_once $root . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Auth;
use MiPro\BoqPreparationService;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\ExcelParserService;
use MiPro\IntakeService;
use MiPro\LearningService;
use MiPro\OcrService;
use MiPro\PricingService;
use MiPro\RuleRegistry;
use MiPro\RulesEngine;
use MiPro\SiteQuestionService;
use MiPro\SmartSuggestionEngine;
use MiPro\TrenchCalcEngine;
use MiPro\WorkOrderRepository;

$config = require $root . '/config/config.php';
$baseUrl = mipro_test_guard($config['db']); // never touch the live DB
$pdo = Database::connect($config['db']);

$woRepo      = new WorkOrderRepository($pdo);
$catRepo     = new CatalogRepository($pdo);
$boqRepo     = new BoqRepository($pdo);
$docRepo     = new DocumentRepository($pdo, $root);
$excelParser = new ExcelParserService($pdo, $catRepo, $boqRepo);
$ocrService  = new OcrService($pdo);
$trenchCalc  = new TrenchCalcEngine($pdo, $catRepo, $boqRepo);
$rulesEngine = new RulesEngine($pdo);
$auditLogger = new AuditLogger($pdo);
$ruleReg     = new RuleRegistry($pdo);
$smartEngine = new SmartSuggestionEngine($pdo, $catRepo, $boqRepo, $auditLogger);
$siteQSvc    = new SiteQuestionService($pdo, $catRepo, $boqRepo, $auditLogger);
$learningSvc = new LearningService($pdo, $auditLogger);
$prepService = new BoqPreparationService($pdo, $docRepo, $excelParser, $ocrService, $trenchCalc, $boqRepo, $rulesEngine, $auditLogger, $smartEngine);
$intakeSvc   = new IntakeService($pdo, $root, $woRepo, $docRepo, $excelParser, $ocrService, $prepService);

$ruleReg->ensureSeeded();
$siteQSvc->ensureSeeded();
$learningSvc->ensureSeeded();

$adminId = (int)($pdo->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn() ?: 1);

$passed = 0;
$failed = 0;
function reportAc(string $id, bool $ok, string $detail): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "PASS [{$id}]: {$detail}\n";
    } else {
        $failed++;
        echo "FAIL [{$id}]: {$detail}\n";
    }
}

function httpCall(string $url, string $cookie, ?array $post = null): array
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return ['code' => $code, 'headers' => substr($raw, 0, $hs), 'body' => substr($raw, $hs)];
}

// Spec «preview before dangerous buttons»: a BOQ-changing button first answers with the preview page; this confirms it
// with its one-time token (banners acknowledged). Any other answer (a redirect) is returned as it is.
function httpCallConfirm(string $url, string $cookie, array $post): array
{
    $r = httpCall($url, $cookie, $post);
    if ($r['code'] === 200 && preg_match('/name="_confirm_token" value="([0-9a-f]+)"/', $r['body'], $t) === 1) {
        $c = preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $r['body'], $cm) === 1 ? $cm[1] : (string)($post['_csrf_token'] ?? '');
        return httpCall($url, $cookie, ['_csrf_token' => $c, '_confirm_token' => $t[1], '_ack_big' => '1', '_ack_human' => '1']);
    }
    return $r;
}

// =========================================================================
// AC-01: SEC Handbook Page 8 Golden Example (3 rows -> 6 items · 74,302.00 / 5,131.20 SAR)
// =========================================================================
$pdo->prepare("DELETE FROM work_orders WHERE wo_number = '990000001'")->execute();
$ac1Id = $woRepo->create(['wo_number' => '990000001', 'wo_type' => '441', 'contract_no' => '4400023690', 'location' => 'جدة — AC-01'], $adminId);
$trenchCalc->addTrenchRow($ac1Id, [
    'street_layer' => 'إسفلتي رئيسي / فرعي', 'soil_type' => 'عاديه',
    'lv_cables' => 2, 'mv_cables' => 0, 'length_m' => 100.0,
]);
$trenchCalc->addTrenchRow($ac1Id, [
    'street_layer' => 'ترابي', 'soil_type' => 'باستخدام نواتج الحفريه',
    'lv_cables' => 1, 'mv_cables' => 0, 'length_m' => 50.0,
]);
$trenchCalc->addTrenchRow($ac1Id, [
    'street_layer' => 'إسفلتي مصان', 'soil_type' => 'عاديه',
    'lv_cables' => 0, 'mv_cables' => 3, 'length_m' => 80.0,
    'protected_width' => 4.0, 'use_paver' => 1,
]);
$trenchCalc->calculateAndSyncBoq($ac1Id, $adminId);
$ac1Ord = $woRepo->findById($ac1Id);
$ac1Boq = $boqRepo->listByOrder($ac1Id);
$ac1Ok = count($ac1Boq) === 6
    && abs((float)$ac1Ord['contractor_total'] - 74302.00) < 0.02
    && abs((float)$ac1Ord['consultant_total'] - 5131.20) < 0.02;
reportAc('AC-01', $ac1Ok, sprintf('items=%d | contractor=%.2f (exp 74302.00) | consultant=%.2f (exp 5131.20)', count($ac1Boq), (float)$ac1Ord['contractor_total'], (float)$ac1Ord['consultant_total']));
$pdo->prepare('DELETE FROM work_orders WHERE id = :id')->execute([':id' => $ac1Id]);

// =========================================================================
// AC-02: Raw WO 252065378 via General IntakeService (ZERO hydrate/sync scripts!)
// =========================================================================
$rawFolder = 'C:\\Users\\ibrha\\OneDrive\\Alsahly\\مساحة العمل HORUS\\لتجهيز المعاملات\\252065378';
$pdo->prepare("DELETE FROM work_orders WHERE wo_number = '99252065378'")->execute();
if (is_dir($rawFolder)) {
    $ac2Out = $intakeSvc->ingestLocalFolder($rawFolder, $adminId, '99252065378');
    $ac2Id  = (int)$ac2Out['work_order_id'];
    $ac2Docs = $docRepo->listByOrder($ac2Id);
    $ac2Mats = $excelParser->listMaterials($ac2Id);
    $ac2Boq  = $boqRepo->listByOrder($ac2Id);
    $ac2Ocr  = $ocrService->listByOrder($ac2Id);
    $ac2Qty  = $excelParser->listQtyCalcRows($ac2Id);
    $ac2Ord  = $woRepo->findById($ac2Id);
    $ac2Warns = array_column($rulesEngine->listWarnings($ac2Id), 'rule_code');
    $ac2Sugg = $smartEngine->buildSuggestions($ac2Ord, [], $ac2Mats, [], $trenchCalc->listTrenchRows($ac2Id), $ac2Ocr);
    $ac2SuggCodes = array_column($ac2Sugg, 'item_code');
    $ac2Qs = $siteQSvc->listForOrder($ac2Ord, $ac2Boq, $ac2Mats, $trenchCalc->listTrenchRows($ac2Id), $ac2Ocr, $ac2Qty, $trenchCalc->getDrawingCounts($ac2Id));
    $hasQ15_304040106 = false;
    foreach ($ac2Qs as $q) {
        if ($q['q_id'] === 'Q-15-304040106') {
            $hasQ15_304040106 = true;
        }
    }
    $hasPageRange = false;
    foreach ($ac2Docs as $d) {
        if (!empty($d['page_range'])) {
            $hasPageRange = true;
        }
    }
    $hasS11 = in_array('305020201', $ac2SuggCodes, true) || in_array('305020201', array_column($ac2Boq, 'item_code'), true);
    $hasD16 = in_array('D-16', $ac2Warns, true) || in_array('D-16B', $ac2Warns, true);
    $ac2Ok = $ac2Out['attached'] >= 4 && count($ac2Mats) >= 5 && $hasS11 && $hasQ15_304040106 && $hasPageRange && $hasD16;
    reportAc('AC-02', $ac2Ok, sprintf('General IntakeService on raw 252065378: attached=%d, mats=%d, S-11(305020201)=%s, Q-15(304040106)=%s, PDF_split=%s, D-16=%s', $ac2Out['attached'], count($ac2Mats), $hasS11 ? 'YES' : 'NO', $hasQ15_304040106 ? 'YES' : 'NO', $hasPageRange ? 'YES' : 'NO', $hasD16 ? 'YES' : 'NO'));
    $pdo->prepare('DELETE FROM work_orders WHERE id = :id')->execute([':id' => $ac2Id]);
} else {
    reportAc('AC-02', false, 'Raw folder 252065378 not found on disk');
}

// =========================================================================
// AC-03 & AC-04: Maayar WO 262089911 (11/20/32/19 SP/18 terms/15 paths) + V-21, V-22, K-06, Conflict 1
// =========================================================================
$pdo->prepare("DELETE FROM work_orders WHERE wo_number = '99262089911'")->execute();
$ac3Id = $woRepo->create(['wo_number' => '99262089911', 'wo_type' => '460', 'contract_no' => '4400023690', 'location' => 'جدة — AC-03/04'], $adminId);
$trenchCalc->saveAndApplyDrawingCounts($ac3Id, [
    'lv_70_feeders'  => 11,
    'lv_185_feeders' => 20,
    'lv_300_feeders' => 32,
    'pillars_count'  => 0,
    'mv_500_joints'  => 19,
    'mv_500_terms'   => 18,
    'mv_tests_count' => 15,
], $adminId);
// Add SAP materials: 500mm² MV cable (no MV <=185!) + 26 MV joint kits (vs 19 SP -> V-22!)
$excelParser->addManualMaterial($ac3Id, '08114004', 'CABLE,PWR,15KV,AL,3X500MM2', 'M', 6818.0, 0.0, 120.0, 'SAP');
$excelParser->addManualMaterial($ac3Id, '08121150', 'JOINT KIT,15KV,3X500MM2', 'EA', 26.0, 0.0, 400.0, 'SAP');
// Add cable pulling 304010201 (MV <=185 with NO SAP MV<=185 cable -> V-21!)
$pricing = new PricingService($catRepo);
$ord3 = $woRepo->findById($ac3Id);
$r201 = $pricing->resolveItemForOrder('304010201', $ord3);
$boqRepo->addItem($ac3Id, [
    'contract_item_id' => $r201['catalog_id'], 'item_code' => '304010201',
    'description' => $r201['description'] ?? 'تمديد كابل متوسط <=185', 'unit' => 'M',
    'quantity' => 100.0, 'contractor_unit_price' => $r201['contractor_price'], 'consultant_unit_price' => $r201['consultant_price'],
    'source' => 'manual', 'verification_state' => 'user_reviewed',
], $adminId);
$boqRepo->verifyAllAutoItems($ac3Id, $adminId);
$eval3 = $rulesEngine->evaluate($ac3Id);
$codes3 = array_column($eval3['items'], 'rule_code');
$boq3ByCode = [];
foreach ($boqRepo->listByOrder($ac3Id) as $b) {
    $boq3ByCode[(string)$b['item_code']] = (float)$b['quantity'];
}
$k06Check = RulesEngine::evaluateCableLengthTolerance(762.0, 760.0, 0.03);
// Rule R2 / K-02 (owner decision 2026-12-08, docs/reviewer/team/task_reader_compare_mode.md — «النهاية للطرف الموصّل بس»,
// replaces «× 2»): 31 small LV cables (11 × 70 + 20 × 185) × 1 connected end = 31 (the subscriber end is on the meters
// order, RN-038); 32 LV 300 feeders substation↔cabinet × 2 ends = 64. The old «× 2» gave 62 for 305010301.
$ac3Ok = abs(($boq3ByCode['305010301'] ?? 0) - 31.0) < 0.01
    && abs(($boq3ByCode['305010302'] ?? 0) - 64.0) < 0.01
    && abs(($boq3ByCode['305020102'] ?? 0) - 19.0) < 0.01
    && !in_array('V-24', $codes3, true)
    && !in_array('S1-DRAWING', $codes3, true)
    && in_array('V-22', $codes3, true)
    && in_array('V-21', $codes3, true)
    && $k06Check['status'] === 'ضمن السماح، المعتمد: الجدول';
// V-24 on the same order: a BOQ that still carries the old «× 2» figure (62) is flagged against the new expected 31
$pdo->prepare("UPDATE wo_boq_items SET quantity = 62 WHERE work_order_id = :id AND item_code = '305010301'")->execute([':id' => $ac3Id]);
$ac3V24 = array_column($rulesEngine->evaluate($ac3Id)['items'], 'message', 'rule_code')['V-24'] ?? '';
$ac3Ok = $ac3Ok && str_contains($ac3V24, '305010301 = 62') && str_contains($ac3V24, '= 31') && !str_contains($ac3V24, '305010302');
// Second order (build system rules, not order fixes — every correction on 2+ orders): no 300 feeder count entered, 5 new
// cabinets → the cabinets stand in for the feeders (5 × 2 = 10, never feeders + cabinets); 3 × 70 → 3 × 1 = 3
$pdo->prepare("DELETE FROM work_orders WHERE wo_number = '99262089912'")->execute();
$ac3bId = $woRepo->create(['wo_number' => '99262089912', 'wo_type' => '460', 'contract_no' => '4400023690', 'location' => 'جدة — AC-03 (R2)'], $adminId);
$trenchCalc->saveAndApplyDrawingCounts($ac3bId, [
    'lv_70_feeders'  => 3,
    'lv_185_feeders' => 0,
    'lv_300_feeders' => 0,
    'pillars_count'  => 5,
    'mv_500_joints'  => 0,
    'mv_500_terms'   => 0,
    'mv_tests_count' => 0,
], $adminId);
$boq3b = [];
$boq3bNotes = [];
foreach ($boqRepo->listByOrder($ac3bId) as $b) {
    $boq3b[(string)$b['item_code']] = (float)$b['quantity'];
    $boq3bNotes[(string)$b['item_code']] = (string)$b['notes'];
}
$codes3b = array_column($rulesEngine->evaluate($ac3bId)['items'], 'rule_code');
$ac3bOk = abs(($boq3b['305010302'] ?? 0) - 10.0) < 0.01 && abs(($boq3b['305010301'] ?? 0) - 3.0) < 0.01
    && str_contains($boq3bNotes['305010301'] ?? '', 'طرف واحد موصّل') && str_contains($boq3bNotes['305010302'] ?? '', 'محطة↔كبينة × طرفين')
    && !in_array('V-24', $codes3b, true);
$pdo->prepare('DELETE FROM work_orders WHERE id = :id')->execute([':id' => $ac3bId]);
reportAc('AC-03', $ac3Ok && $ac3bOk, sprintf('R2 connected ends: 172-like LV_terms=(%s,%s) exp (31,64) · cabinets-only order (%s,%s) exp (3,10) · old 62 → V-24 «%s» · SP=19 V-22=%s V-21=%s K-06(762/760)=«%s»',
    (string)($boq3ByCode['305010301'] ?? '-'), (string)($boq3ByCode['305010302'] ?? '-'), (string)($boq3b['305010301'] ?? '-'), (string)($boq3b['305010302'] ?? '-'),
    $ac3V24, in_array('V-22', $codes3, true) ? 'YES' : 'NO', in_array('V-21', $codes3, true) ? 'YES' : 'NO', $k06Check['status']));

$ac4Ok = abs(($boq3ByCode['310000020'] ?? 0) - 15.0) < 0.01 && !in_array('D-10', $codes3, true);
reportAc('AC-04', $ac4Ok, sprintf('K-07 MV test code 310000020=%.0f (exp 15) | V-10/D-10 false conflict=%s', (float)($boq3ByCode['310000020'] ?? 0), in_array('D-10', $codes3, true) ? 'YES' : 'NONE'));
$pdo->prepare('DELETE FROM work_orders WHERE id = :id')->execute([':id' => $ac3Id]);

// =========================================================================
// AC-05: Meter Order 801 Strictly Excludes LV Pulling 304010101
// =========================================================================
$pdo->prepare("DELETE FROM work_orders WHERE wo_number = '990000801'")->execute();
$ac5Id = $woRepo->create(['wo_number' => '990000801', 'wo_type' => '801', 'contract_no' => '4400023690', 'location' => 'جدة — AC-05'], $adminId);
$excelParser->addManualMaterial($ac5Id, '08111005', 'CABLE,LV,4X70MM2', 'M', 40.0, 0.0, 35.0, 'SAP');
$sugg5 = $smartEngine->buildSuggestions($woRepo->findById($ac5Id), [], $excelParser->listMaterials($ac5Id), [], [], []);
$sugg5Codes = array_column($sugg5, 'item_code');
// Also verify V-30 blocks if 304010101 is forcibly added to 801
$r101 = $pricing->resolveItemForOrder('304010101', $woRepo->findById($ac5Id));
$boqRepo->addItem($ac5Id, [
    'contract_item_id' => $r101['catalog_id'], 'item_code' => '304010101',
    'description' => $r101['description'] ?? 'تمديد LV', 'unit' => 'M',
    'quantity' => 40.0, 'contractor_unit_price' => $r101['contractor_price'], 'consultant_unit_price' => $r101['consultant_price'],
    'source' => 'manual', 'verification_state' => 'user_reviewed',
], $adminId);
$eval5 = $rulesEngine->evaluate($ac5Id);
$ac5Ok = !in_array('304010101', $sugg5Codes, true) && in_array('V-30', array_column($eval5['items'], 'rule_code'), true);
reportAc('AC-05', $ac5Ok, 'WO 801: 304010101 excluded from suggestions AND V-30 blocks manual insertion');
$pdo->prepare('DELETE FROM work_orders WHERE id = :id')->execute([':id' => $ac5Id]);

// =========================================================================
// AC-06: Switch Contract 2026 -> 2021 (Codes + Contractor & Consultant Prices + Unmapped Flagged)
// =========================================================================
$pdo->prepare("DELETE FROM work_orders WHERE wo_number = '990000006'")->execute();
$ac6Id = $woRepo->create(['wo_number' => '990000006', 'wo_type' => '460', 'contract_no' => '4400023690', 'location' => 'جدة — AC-06'], $adminId);
$ord6Init = $woRepo->findById($ac6Id);
$rTrench26 = $pricing->resolveItemForOrder('301010213', $ord6Init);
$boqRepo->addItem($ac6Id, [
    'contract_item_id' => $rTrench26['catalog_id'], 'item_code' => '301010213',
    'description' => $rTrench26['description'] ?? 'حفر متوسط إسفلتي', 'unit' => 'M',
    'quantity' => 100.0, 'contractor_unit_price' => $rTrench26['contractor_price'], 'consultant_unit_price' => $rTrench26['consultant_price'],
    'source' => 'manual', 'verification_state' => 'user_reviewed',
], $adminId);
$rMv26 = $pricing->resolveItemForOrder('310000020', $ord6Init);
$boqRepo->addItem($ac6Id, [
    'contract_item_id' => $rMv26['catalog_id'], 'item_code' => '310000020',
    'description' => $rMv26['description'] ?? 'اختبار موجات', 'unit' => 'EA',
    'quantity' => 2.0, 'contractor_unit_price' => $rMv26['contractor_price'], 'consultant_unit_price' => $rMv26['consultant_price'],
    'source' => 'manual', 'verification_state' => 'user_reviewed',
], $adminId);
// 206000030 -> 707000003 has no price in the 2021 list: must be flagged, never invented (310000033 -> 311000031 has one
// since migration 037: PriceList212.csv record 595 = 450 EA)
$rNo26 = $pricing->resolveItemForOrder('206000030', $ord6Init);
$boqRepo->addItem($ac6Id, [
    'contract_item_id' => $rNo26['catalog_id'], 'item_code' => '206000030',
    'description' => $rNo26['description'] ?? 'تعريف كابل قائم', 'unit' => 'EA',
    'quantity' => 1.0, 'contractor_unit_price' => $rNo26['contractor_price'], 'consultant_unit_price' => $rNo26['consultant_price'],
    'source' => 'manual', 'verification_state' => 'user_reviewed',
], $adminId);
$woRepo->updateMetadata($ac6Id, ['wo_type' => '460', 'contract_no' => '4400014765', 'price_year' => '2021', 'location' => 'جدة — AC-06', 'project_name' => '', 'station_no' => '', 'region' => 'جدة', 'delivery_date' => '']);
$re6 = $boqRepo->repriceForOrderContract($ac6Id, $woRepo->findById($ac6Id));
$eval6 = $rulesEngine->evaluate($ac6Id);
$b6ByCode = [];
foreach ($boqRepo->listByOrder($ac6Id) as $row6) {
    $b6ByCode[(string)$row6['item_code']] = $row6;
}
$trenchConverted = isset($b6ByCode['301010213'])
    && abs((float)$b6ByCode['301010213']['contractor_unit_price'] - 69.00) < 0.01
    && abs((float)$b6ByCode['301010213']['consultant_unit_price'] - 8.28) < 0.01;
// 311000016: 2021 contractor price 2,939.00 = official 2021 list Sheet1!K579 (filled by migration 006); consultant 352.68 = 12%
$mvCodeConvertedAndFlagged = isset($b6ByCode['311000016'])
    && abs((float)$b6ByCode['311000016']['contractor_unit_price'] - 2939.00) < 0.01
    && abs((float)$b6ByCode['311000016']['consultant_unit_price'] - 352.68) < 0.01
    && isset($b6ByCode['707000003'])
    && $b6ByCode['707000003']['contractor_unit_price'] === null
    && (int)$re6['missing_price'] === 1
    && in_array('D-03B', array_column($eval6['items'], 'rule_code'), true);
$ac6Ok = $re6['year'] === 2021 && $trenchConverted && $mvCodeConvertedAndFlagged;
reportAc('AC-06', $ac6Ok, sprintf('2026->2021: 301010213(99->69 / 6.20->8.28), 310000020->311000016(2939.00 / 352.68), 206000030->707000003 unpriced (missing_price=%d flagged by D-03B)', (int)$re6['missing_price']));
$pdo->prepare('DELETE FROM work_orders WHERE id = :id')->execute([':id' => $ac6Id]);

// =========================================================================
// AC-07: 3 Consecutive Rejections Same Reason -> B to C Auto-Downgrade + rule_owner Alert
// =========================================================================
$pdo->prepare("DELETE FROM type_stats WHERE wo_type = '460' AND item_code = '305020201'")->execute();
$pdo->prepare("DELETE FROM work_orders WHERE wo_number IN ('990000701','990000702','990000703','990000704')")->execute();
$ac7Ids = [];
for ($k = 1; $k <= 3; $k++) {
    $wid = $woRepo->create(['wo_number' => '99000070' . $k, 'wo_type' => '460', 'contract_no' => '4400023690', 'location' => 'AC-07'], $adminId);
    $ac7Ids[] = $wid;
    $smartEngine->recordFeedback($wid, '460', '305020201', 'S-11', 'B', 'rejected', 'غير منفَّذ', 1.0, null, 'h' . $k, $adminId, 'engineer');
}
// Check on 4th order of type 460 that 305020201 (normally Tier B via 8121156) is now downgraded to Tier C!
$wid4 = $woRepo->create(['wo_number' => '990000704', 'wo_type' => '460', 'contract_no' => '4400023690', 'location' => 'AC-07'], $adminId);
$ac7Ids[] = $wid4;
$excelParser->addManualMaterial($wid4, '08121156', 'TRANSITION JOINT 15KV', 'EA', 1.0, 0.0, 500.0, 'SAP');
$sugg7 = $smartEngine->buildSuggestions($woRepo->findById($wid4), [], $excelParser->listMaterials($wid4), [], [], []);
$tier305020201 = null;
foreach ($sugg7 as $s) {
    if ($s['item_code'] === '305020201') {
        $tier305020201 = $s['confidence_tier'];
    }
}
$ownerAlertCnt = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'learning.rule_owner_downgrade_b_to_c' AND after_json LIKE '%305020201%'")->fetchColumn();
$ac7Ok = $tier305020201 === 'C' && $ownerAlertCnt >= 1;
reportAc('AC-07', $ac7Ok, "3 consecutive rejections ('غير منفَّذ') -> 305020201 downgraded B->'{$tier305020201}', rule_owner audit alerts={$ownerAlertCnt}");
foreach ($ac7Ids as $id) {
    $pdo->prepare('DELETE FROM work_orders WHERE id = :id')->execute([':id' => $id]);
}
$pdo->prepare("DELETE FROM type_stats WHERE wo_type = '460' AND item_code = '305020201'")->execute();
$pdo->prepare("DELETE FROM audit_events WHERE event_type = 'learning.rule_owner_downgrade_b_to_c' AND after_json LIKE '%305020201%'")->execute();

// =========================================================================
// AC-08: Rule Version Update -> Open Order Gets Recalc Diff Proposal; Approved Order Untouched!
// =========================================================================
$pdo->prepare("DELETE FROM work_orders WHERE wo_number IN ('990000808','990000809')")->execute();
$openId = $woRepo->create(['wo_number' => '990000808', 'wo_type' => '460', 'contract_no' => '4400023690', 'location' => 'AC-08 Open'], $adminId);
$apprId = $woRepo->create(['wo_number' => '990000809', 'wo_type' => '460', 'contract_no' => '4400023690', 'location' => 'AC-08 Approved'], $adminId);
$woRepo->changeStatus($apprId, 'review', 'approved', $adminId, 'AC-08 approved baseline');
$k06Before = $ruleReg->findByIdOrAlias('K-06');
$pubRes = $ruleReg->publishNewVersion('K-06', [
    'tolerance'   => 0.0350,
    'change_note' => 'اختبار AC-08 مؤقت',
], $adminId, 'rule_owner', $auditLogger);
$openProps = $ruleReg->listPendingProposalsForOrder($openId);
$apprProps = $ruleReg->listPendingProposalsForOrder($apprId);
$ac8Ok = count($openProps) >= 1 && count($apprProps) === 0 && (int)$pubRes['to_version'] === ((int)$k06Before['current_version'] + 1);
reportAc('AC-08', $ac8Ok, sprintf('Published K-06 v%d: open_order_proposals=%d, approved_order_proposals=%d (untouched)', (int)$pubRes['to_version'], count($openProps), count($apprProps)));
// Cleanly restore K-06 v1 and clean test proposals/orders
$pdo->prepare('DELETE FROM wo_rule_recalc_proposals WHERE rule_id = :r AND to_version = :tv')->execute([':r' => 'K-06', ':tv' => (int)$pubRes['to_version']]);
$pdo->prepare('DELETE FROM rule_versions WHERE rule_id = :r AND version_no = :tv')->execute([':r' => 'K-06', ':tv' => (int)$pubRes['to_version']]);
$pdo->prepare('UPDATE rules SET current_version = :cv, tolerance = :tol WHERE rule_id = :r')->execute([':cv' => (int)$k06Before['current_version'], ':tol' => $k06Before['tolerance'], ':r' => 'K-06']);
$pdo->prepare('DELETE FROM work_orders WHERE id IN (:a, :b)')->execute([':a' => $openId, ':b' => $apprId]);

// =========================================================================
// AC-09: Unanswered Site Question Blocks Approval Naming the Question
// =========================================================================
$pdo->prepare("DELETE FROM work_orders WHERE wo_number = '990000909'")->execute();
$ac9Id = $woRepo->create(['wo_number' => '990000909', 'wo_type' => '460', 'contract_no' => '4400023690', 'location' => 'جدة — AC-09'], $adminId);
$gateBefore = $siteQSvc->checkApprovalGate($ac9Id);
$siteQSvc->bulkAnswerNo($ac9Id, $adminId, 'engineer', false);
$gateAfter = $siteQSvc->checkApprovalGate($ac9Id);
$ac9Ok = $gateBefore['blocked'] === true
    && str_contains($gateBefore['message'], 'Q-01')
    && $gateAfter['blocked'] === false;
reportAc('AC-09', $ac9Ok, 'Unanswered site question blocked approval naming [Q-01]; cleared cleanly after answering');
$pdo->prepare('DELETE FROM work_orders WHERE id = :id')->execute([':id' => $ac9Id]);

// =========================================================================
// AC-10: RBAC — Engineer Gets HTTP 403 on /admin/rules & Approve; rule_owner Gets HTTP 200 on /admin/rules
// =========================================================================
$pdo->prepare("DELETE FROM users WHERE username IN ('ac10_eng','ac10_owner')")->execute();
Auth::createUser($pdo, 'مهندس قبول', 'ac10_eng', 'Ac10Pass#1', 'engineer');
Auth::createUser($pdo, 'مالك قواعد قبول', 'ac10_owner', 'Ac10Pass#2', 'rule_owner');

$ckEng = tempnam(sys_get_temp_dir(), 'ac10e_');
$g = httpCall($baseUrl . '/login', $ckEng);
preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $g['body'], $cm);
httpCall($baseUrl . '/login', $ckEng, ['_csrf_token' => $cm[1] ?? '', 'username' => 'ac10_eng', 'password' => 'Ac10Pass#1']);
$engRulesGet = httpCall($baseUrl . '/admin/rules', $ckEng);
$engOrderPage = httpCall($baseUrl . '/orders/74', $ckEng);
preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $engOrderPage['body'], $cmPost);
$engApprovePost = httpCall($baseUrl . '/orders/74/status', $ckEng, ['_csrf_token' => $cmPost[1] ?? '', 'to_status' => 'approved']);

$ckOwn = tempnam(sys_get_temp_dir(), 'ac10o_');
$g2 = httpCall($baseUrl . '/login', $ckOwn);
preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $g2['body'], $cm2);
httpCall($baseUrl . '/login', $ckOwn, ['_csrf_token' => $cm2[1] ?? '', 'username' => 'ac10_owner', 'password' => 'Ac10Pass#2']);
$ownRulesGet = httpCall($baseUrl . '/admin/rules', $ckOwn);

@unlink($ckEng);
@unlink($ckOwn);
$pdo->prepare("DELETE FROM users WHERE username IN ('ac10_eng','ac10_owner')")->execute();

$ac10Ok = $engRulesGet['code'] === 403 && $engApprovePost['code'] === 403 && $ownRulesGet['code'] === 200;
reportAc('AC-10', $ac10Ok, sprintf('Engineer /admin/rules=%d (exp 403), approve=%d (exp 403) | rule_owner /admin/rules=%d (exp 200)', $engRulesGet['code'], $engApprovePost['code'], $ownRulesGet['code']));

// =========================================================================
// SPEC §9 BENCHMARK: Real 460 Order to Ready-for-Approval in < 40 Interactions & < 10 min
// =========================================================================
$tStart = microtime(true);
$pdo->prepare("DELETE FROM work_orders WHERE wo_number = '990000999'")->execute();
$bId = $woRepo->create(['wo_number' => '990000999', 'wo_type' => '460', 'contract_no' => '4400023690', 'location' => 'جدة — معيار السرعة §9'], $adminId);
$trenchCalc->addTrenchRow($bId, ['street_layer' => 'إسفلتي رئيسي / فرعي', 'soil_type' => 'عاديه', 'lv_cables' => 0, 'mv_cables' => 1, 'length_m' => 120.0, 'protected_width' => 0.0, 'use_paver' => 0, 'tile_width' => 0.0, 'tile_type' => '']);
$excelParser->addManualMaterial($bId, '08114004', 'CABLE,PWR,15KV,AL,3X500MM2', 'M', 120.0, 0.0, 120.0, 'SAP');
$excelParser->addManualMaterial($bId, '08121144', 'TERM KIT,15KV,3X500MM2', 'EA', 2.0, 0.0, 400.0, 'SAP');
$prepService->autoPrepare($bId, $adminId, 'engineer');
$siteQSvc->acceptAllSuggested($bId, $adminId, 'engineer');
$siteQSvc->bulkAnswerNo($bId, $adminId, 'engineer', false);
$boqRepo->verifyAllAutoItems($bId, $adminId);
$bEval = $rulesEngine->evaluate($bId);
$bGate = $siteQSvc->checkApprovalGate($bId);
$woRepo->changeStatus($bId, 'review', 'ready', $adminId, 'جاهز للاعتماد');
$auditLogger->log($bId, 'status.changed', $adminId, 'engineer', ['status' => 'review'], ['status' => 'ready'], 'جاهز للاعتماد');
$elapsedSec = round(microtime(true) - $tStart, 2);
$interactions = count($auditLogger->listByOrder($bId));
$s9Ok = $bEval['errors'] === 0 && !$bGate['blocked'] && $interactions < 40 && $elapsedSec < 600.0;
reportAc('SPEC-§9', $s9Ok, sprintf('WO 460 reached READY-FOR-APPROVAL: errors=%d, site_q_blocked=%s, interactions=%d (<40), elapsed=%.2fs (<600s)', $bEval['errors'], $bGate['blocked'] ? 'YES' : 'NO', $interactions, $elapsedSec));
$pdo->prepare('DELETE FROM work_orders WHERE id = :id')->execute([':id' => $bId]);

// =========================================================================
// AC-04-ALLOW (K-08 v4 Allowances): 70:11, 185:20, 300:32, SP:19, 500_ends:18 -> 126 LV ends, 407m at the fixed 5m rule.
// RN-020: the allowance is a fixed owner rule (5 m) — POST /orders/{id}/allowances/rate (6 m) changes nothing, only
// redirects to the review tab with the rule flash.
// =========================================================================
$allow5 = SmartSuggestionEngine::computeCableAllowances([], [], SmartSuggestionEngine::LV_ALLOWANCE_PER_JOINT_M, ['lv_70' => 11, 'lv_185' => 20, 'lv_300' => 32, 'sp_count' => 19, 'mv_500_ends' => 18]);
$pdo->prepare("DELETE FROM work_orders WHERE wo_number = '990000408'")->execute();
$k08Id = $woRepo->create(['wo_number' => '990000408', 'wo_type' => '460', 'contract_no' => '4400023690', 'location' => 'جدة — AC-04-ALLOW'], $adminId);
$k08Ck = tempnam(sys_get_temp_dir(), 'ac04_');
$k08Lg = httpCall($baseUrl . '/login', $k08Ck);
preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $k08Lg['body'], $k08Lm);
httpCall($baseUrl . '/login', $k08Ck, ['_csrf_token' => $k08Lm[1] ?? '', 'username' => 'admin', 'password' => 'admin123']);
$k08Rv = httpCall($baseUrl . '/orders/' . $k08Id . '?tab=review', $k08Ck);
preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $k08Rv['body'], $k08Cm);
$k08Post = httpCall($baseUrl . '/orders/' . $k08Id . '/allowances/rate', $k08Ck, ['_csrf_token' => $k08Cm[1] ?? '', 'lv_allowance_m' => '6']);
$k08After = httpCall($baseUrl . '/orders/' . $k08Id . '?tab=review', $k08Ck);
$k08Rate = (float)$pdo->query('SELECT lv_allowance_m FROM work_orders WHERE id = ' . $k08Id)->fetchColumn();
$k08Audit = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE work_order_id = {$k08Id} AND event_type = 'order.lv_allowance_updated'")->fetchColumn();
@unlink($k08Ck);
$k08Ok = (int)$allow5['lv_ends_count'] === 126
    && abs((float)$allow5['total_allowance_m'] - 407.0) < 0.01
    && str_contains((string)$allow5['billing_note'], 'بلا رقم بند')
    && $k08Post['code'] === 302 && str_contains($k08Post['headers'], '/orders/' . $k08Id . '?tab=review')
    && abs($k08Rate - 5.0) < 0.001 && $k08Audit === 0
    && str_contains($k08After['body'], 'السماح بقى قاعدة ثابتة 5 م (2.5 م لكل طرف) — K-08');
reportAc('AC-04-K08', $k08Ok, sprintf('Allowances v4: LV_ends=%d (exp 126) | 5m=%.1fm (exp 407.0) | outside billed BOQ | POST rate 6m -> HTTP %d, lv_allowance_m=%.2f (exp 5.00), audit=%d (exp 0), rule flash=%s',
    $allow5['lv_ends_count'], $allow5['total_allowance_m'], $k08Post['code'], $k08Rate, $k08Audit,
    str_contains($k08After['body'], 'السماح بقى قاعدة ثابتة 5 م') ? 'YES' : 'NO'));
$pdo->prepare('DELETE FROM work_orders WHERE id = :id')->execute([':id' => $k08Id]);

// =========================================================================
// AC-11 (G-154 External Supplier Tagging & SEC Payment Evidence Gate)
// =========================================================================
$pdo->prepare("DELETE FROM work_orders WHERE wo_number = '990000911'")->execute();
$ac11Id = $woRepo->create(['wo_number' => '990000911', 'wo_type' => '460', 'contract_no' => '4400023690', 'location' => 'جدة — AC-11'], $adminId);
$boqRepo->addItem($ac11Id, [
    'contract_item_id' => null, 'item_code' => 'EXT-9001', 'description' => 'توريد خاص خارج العقد', 'unit' => 'EA',
    'quantity' => 2.0, 'contractor_unit_price' => 450.0, 'consultant_unit_price' => 0.0, 'source' => 'manual',
], $adminId);
$ac11Items = $boqRepo->listByOrder($ac11Id);
$isExtTagged = count($ac11Items) === 1 && ($ac11Items[0]['price_source'] ?? '') === 'external_supplier';
$lcSvc = new \MiPro\LifecycleRepository($pdo);
$blockedNoEvidence = false;
try {
    $lcSvc->updateOperationalStage($ac11Id, 'collected', 'المحاسبة', null, $adminId, $auditLogger, 'admin');
} catch (\InvalidArgumentException $e) {
    $blockedNoEvidence = str_contains($e->getMessage(), 'SEC');
}
$lcSvc->updateOperationalStage($ac11Id, 'collected', 'المحاسبة', 'SEC-TRF-2026-9911', $adminId, $auditLogger, 'admin');
$ac11Row = $woRepo->findById($ac11Id);
$ac11Ok = $isExtTagged && $blockedNoEvidence && ($ac11Row['operational_stage'] ?? '') === 'collected';
reportAc('AC-11', $ac11Ok, sprintf('external_supplier=%s | collected_without_SEC_evidence_blocked=%s | stage_with_evidence=%s', $isExtTagged ? 'YES' : 'NO', $blockedNoEvidence ? 'YES' : 'NO', (string)($ac11Row['operational_stage'] ?? '')));
$pdo->prepare('DELETE FROM work_orders WHERE id = :id')->execute([':id' => $ac11Id]);

// =========================================================================
// AC-12 (V-35 Quantity Magnitude Guard): Rejects 305010953 on material/item 8121008
// =========================================================================
$v35Msg = \MiPro\CalculationEngine::validateQuantityMagnitude(305010953.0, '8121008', 'EA');
$v35Threw = false;
$pdo->prepare("DELETE FROM work_orders WHERE wo_number = '990000912'")->execute();
$ac12Id = $woRepo->create(['wo_number' => '990000912', 'wo_type' => '460', 'contract_no' => '4400023690', 'location' => 'جدة — AC-12'], $adminId);
try {
    $boqRepo->addItem($ac12Id, [
        'contract_item_id' => null, 'item_code' => '8121008', 'description' => 'اختبار شذوذ الكمية', 'unit' => 'EA',
        'quantity' => 305010953.0, 'contractor_unit_price' => 100.0, 'consultant_unit_price' => 10.0, 'source' => 'manual',
    ], $adminId);
} catch (\InvalidArgumentException $e) {
    $v35Threw = str_contains($e->getMessage(), 'V-35');
}
$ac12Ok = $v35Msg !== null && $v35Threw;
reportAc('AC-12', $ac12Ok, 'V-35 strictly blocked code-as-quantity 305010953 on 8121008 in both CalculationEngine & BoqRepository');
$pdo->prepare('DELETE FROM work_orders WHERE id = :id')->execute([':id' => $ac12Id]);

// =========================================================================
// AC-13 (5 Real Work Orders Live E2E Verification + Brand v2 + Zero Foreign Names)
// =========================================================================
$realWoNumbers = ['252065378', '252107706', '252113059', '262089911', '252042997'];
$ckAdm = tempnam(sys_get_temp_dir(), 'ac13_');
$lgAdm = httpCall($baseUrl . '/login', $ckAdm);
preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $lgAdm['body'], $lmAdm);
httpCall($baseUrl . '/login', $ckAdm, ['_csrf_token' => $lmAdm[1] ?? '', 'username' => 'admin', 'password' => 'admin123']);

$todayResp = httpCall($baseUrl . '/today', $ckAdm);
$todayOk = $todayResp['code'] === 200
    && str_contains($todayResp['body'], 'logo-mark.svg')
    && str_contains($todayResp['body'], 'تحتاج قرارك')
    && preg_match('/HORUS|حورس|Maayar|معيار|dawenli/iu', $todayResp['body']) === 0;

$realPassed = 0;
$realSummary = [];
foreach ($realWoNumbers as $rNum) {
    $rRow = $pdo->prepare('SELECT id, wo_number, contractor_total FROM work_orders WHERE wo_number = :n AND deleted_at IS NULL LIMIT 1');
    $rRow->execute([':n' => $rNum]);
    $wo = $rRow->fetch();
    if (!is_array($wo)) {
        $realSummary[] = "{$rNum}:MISSING";
        continue;
    }
    $wid = (int)$wo['id'];
    $pResp = httpCall($baseUrl . '/orders/' . $wid, $ckAdm);
    $xResp = httpCall($baseUrl . '/orders/' . $wid . '/export/xlsx', $ckAdm);
    $hasForeign = preg_match('/HORUS|حورس|Maayar|معيار|dawenli/iu', $pResp['body']) === 1;
    $xlsxMagic = str_contains($xResp['body'], "PK\x03\x04");
    $okOne = $pResp['code'] === 200 && $xResp['code'] === 200 && !$hasForeign && $xlsxMagic;
    if ($okOne) {
        $realPassed++;
    }
    $realSummary[] = sprintf('%s(id=%d):%s', $rNum, $wid, $okOne ? 'OK' : 'FAIL');
}
@unlink($ckAdm);

$ac13Ok = $todayOk && $realPassed === 5;
reportAc('AC-13', $ac13Ok, sprintf('/today=%s | 5 Real Orders (%d/5): %s', $todayOk ? '200+BrandV2+Clean' : 'FAIL', $realPassed, implode(', ', $realSummary)));

// =========================================================================
// AC-14 (FIX_PLAN P1-7): review tab renders with zero PHP warnings/notices on the orders where they appeared.
// The test server runs with MIPRO_ENV=development, so any PHP diagnostic would be printed into the page.
// =========================================================================
$ckRv = tempnam(sys_get_temp_dir(), 'ac14_');
$lgRv = httpCall($baseUrl . '/login', $ckRv);
preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $lgRv['body'], $lmRv);
httpCall($baseUrl . '/login', $ckRv, ['_csrf_token' => $lmRv[1] ?? '', 'username' => 'admin', 'password' => 'admin123']);
$rvChecked = [];
$rvDirty = [];
foreach ([4, 16, 55, 56, 57, 172] as $rvId) {
    if ((int)$pdo->query('SELECT COUNT(*) FROM work_orders WHERE id = ' . $rvId . ' AND deleted_at IS NULL')->fetchColumn() === 0) {
        continue;
    }
    $rv = httpCall($baseUrl . '/orders/' . $rvId . '?tab=review', $ckRv);
    $rvChecked[] = $rvId;
    if ($rv['code'] !== 200 || preg_match('/(Warning|Notice|Deprecated|Fatal error)<\/b>:|\b(Warning|Notice|Deprecated): .* on line \d+/u', $rv['body']) === 1) {
        $rvDirty[] = $rvId . '(HTTP ' . $rv['code'] . ')';
    }
}
@unlink($ckRv);
$prevEnv = getenv('MIPRO_ENV');
putenv('MIPRO_ENV=production');
$prodHidden = !\MiPro\ErrorHandling::isDevelopment();
putenv('MIPRO_ENV=development');
$devShown = \MiPro\ErrorHandling::isDevelopment();
putenv($prevEnv === false ? 'MIPRO_ENV' : 'MIPRO_ENV=' . $prevEnv);
reportAc(
    'AC-14',
    $rvChecked !== [] && $rvDirty === [] && $prodHidden && $devShown,
    sprintf('review tab clean on %d orders [%s]%s | display_errors prod=off dev=on: %s',
        count($rvChecked), implode(',', $rvChecked), $rvDirty !== [] ? ' DIRTY: ' . implode(',', $rvDirty) : '', $prodHidden && $devShown ? 'YES' : 'NO')
);

// =========================================================================
// AC-15 (RN-043 §3): removing a trench row / BOQ item from the UI = ARCHIVE — the row leaves its table, sits in
// *_archive with archived_by = the user and the reason («سبب الحذف», empty = «حذف من الواجهة»), one data.row_archived
// audit event; on an approved (locked) order the removal is refused and the row stays.
// =========================================================================
$pdo->prepare("DELETE FROM work_orders WHERE wo_number = '990000015'")->execute();
$ac15Id = $woRepo->create(['wo_number' => '990000015', 'wo_type' => '430', 'contract_no' => '4400023690', 'location' => 'جدة — AC-15'], $adminId);
$ac15Tr = $trenchCalc->addTrenchRow($ac15Id, ['street_layer' => 'ترابي', 'soil_type' => 'عاديه', 'lv_cables' => 1, 'mv_cables' => 0, 'length_m' => 40.0]);
$ac15Tr2 = $trenchCalc->addTrenchRow($ac15Id, ['street_layer' => 'ترابي', 'soil_type' => 'عاديه', 'lv_cables' => 2, 'mv_cables' => 0, 'length_m' => 25.0]);
$ac15Item = ['contract_item_id' => null, 'item_code' => '304010101', 'description' => 'تمديد كابل جهد منخفض (AC-15)', 'unit' => 'M', 'quantity' => 10.0,
    'contractor_unit_price' => 5.0, 'consultant_unit_price' => 1.0, 'source' => 'manual', 'source_ref' => 'AC-15'];
$ac15Bi = $boqRepo->addItem($ac15Id, $ac15Item, $adminId);
$ac15Bi2 = $boqRepo->addItem($ac15Id, ['quantity' => 3.0] + $ac15Item, $adminId);
$ac15Ck = tempnam(sys_get_temp_dir(), 'ac15_');
$ac15Lg = httpCall($baseUrl . '/login', $ac15Ck);
preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $ac15Lg['body'], $ac15Lm);
httpCall($baseUrl . '/login', $ac15Ck, ['_csrf_token' => $ac15Lm[1] ?? '', 'username' => 'admin', 'password' => 'admin123']);
$ac15Csrf = static function (string $tab) use ($baseUrl, $ac15Ck, $ac15Id): array {
    $page = httpCall($baseUrl . '/orders/' . $ac15Id . '?tab=' . $tab, $ac15Ck);
    preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $page['body'], $cm);
    return [$cm[1] ?? '', $page['body']];
};
$ac15Count = static fn(string $sql): int => (int)$pdo->query($sql)->fetchColumn();
$ac15Arch = static function (string $table, int $id) use ($pdo, $ac15Id): array {
    return $pdo->query("SELECT archived_by, reason, migration FROM {$table}_archive WHERE work_order_id = {$ac15Id} AND original_id = {$id}")->fetchAll();
};
$ac15Aud = static function (int $id, string $table) use ($pdo, $ac15Id): array {
    $rows = $pdo->query("SELECT actor_id, before_json, after_json, reason FROM audit_events WHERE work_order_id = {$ac15Id} AND event_type = 'data.row_archived' ORDER BY id")->fetchAll();
    return array_values(array_filter($rows, static function (array $r) use ($id, $table): bool {
        $a = json_decode((string)$r['after_json'], true);
        return ($a['table'] ?? '') === $table && (int)($a['original_id'] ?? 0) === $id;
    }));
};
// (a) trench row, with a typed reason. Since the HORUS ACOS order-page redesign (owner design, merge 23944ff8) the
// quantities tab shows the read-only excavation table; the editable grid (delete form included) is «✎ تعديل الجدول»
// = ?tab=quantities&edit=1 (public/index.php trenchEditMode).
[$ac15Tok, $ac15QBody] = $ac15Csrf('quantities&edit=1');
$ac15Reason = 'AC-15: صف مكرر من الكروكي';
$ac15P1 = httpCall($baseUrl . '/orders/' . $ac15Id . '/trench/' . $ac15Tr . '/delete', $ac15Ck, ['_csrf_token' => $ac15Tok, 'reason' => $ac15Reason]);
$ac15Flash = httpCall($baseUrl . '/orders/' . $ac15Id . '?tab=quantities', $ac15Ck)['body'];
$ac15TA = $ac15Arch('wo_trench_rows', $ac15Tr);
$ac15TE = $ac15Aud($ac15Tr, 'wo_trench_rows');
$ac15TBefore = json_decode((string)($ac15TE[0]['before_json'] ?? ''), true);
$ac15aOk = $ac15P1['code'] === 302 && str_contains($ac15QBody, 'name="reason"') && str_contains($ac15Flash, 'اتأرشف الصف (مش اتمسح نهائياً)')
    && $ac15Count("SELECT COUNT(*) FROM wo_trench_rows WHERE id = {$ac15Tr}") === 0
    && count($ac15TA) === 1 && (int)$ac15TA[0]['archived_by'] === $adminId && $ac15TA[0]['reason'] === $ac15Reason && $ac15TA[0]['migration'] === null
    && count($ac15TE) === 1 && (int)$ac15TE[0]['actor_id'] === $adminId && $ac15TE[0]['reason'] === $ac15Reason
    && (int)($ac15TBefore['id'] ?? 0) === $ac15Tr && abs((float)($ac15TBefore['length_m'] ?? 0) - 40.0) < 0.001
    && str_contains((string)$ac15TE[0]['after_json'], 'wo_trench_rows_archive');
// (b) BOQ item, reason left empty → «حذف من الواجهة»; totals recalculated
[$ac15Tok] = $ac15Csrf('boq');
$ac15P2 = httpCallConfirm($baseUrl . '/orders/' . $ac15Id . '/boq/' . $ac15Bi . '/delete', $ac15Ck, ['_csrf_token' => $ac15Tok, 'reason' => '']);
$ac15BA = $ac15Arch('wo_boq_items', $ac15Bi);
$ac15BE = $ac15Aud($ac15Bi, 'wo_boq_items');
$ac15Total = (float)$pdo->query("SELECT contractor_total FROM work_orders WHERE id = {$ac15Id}")->fetchColumn();
$ac15bOk = $ac15P2['code'] === 302 && $ac15Count("SELECT COUNT(*) FROM wo_boq_items WHERE id = {$ac15Bi}") === 0
    && count($ac15BA) === 1 && (int)$ac15BA[0]['archived_by'] === $adminId && $ac15BA[0]['reason'] === 'حذف من الواجهة'
    && count($ac15BE) === 1 && (int)$ac15BE[0]['actor_id'] === $adminId && $ac15BE[0]['reason'] === 'حذف من الواجهة'
    && str_contains((string)$ac15BE[0]['after_json'], 'wo_boq_items_archive') && abs($ac15Total - 15.0) < 0.01;
// (d) review L5 / L4: no CSRF token → refused; a role without orders.edit (finance) sees no delete button and gets 403
$ac15NoCsrf = httpCall($baseUrl . '/orders/' . $ac15Id . '/trench/' . $ac15Tr2 . '/delete', $ac15Ck, ['reason' => 'AC-15 من غير CSRF']);
$pdo->prepare("DELETE FROM users WHERE username = 'ac15_fin'")->execute();
Auth::createUser($pdo, 'مالية قبول AC-15', 'ac15_fin', 'Ac15Pass#1', 'finance');
$ac15FinCk = tempnam(sys_get_temp_dir(), 'ac15f_');
$ac15FinLg = httpCall($baseUrl . '/login', $ac15FinCk);
preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $ac15FinLg['body'], $ac15FinLm);
httpCall($baseUrl . '/login', $ac15FinCk, ['_csrf_token' => $ac15FinLm[1] ?? '', 'username' => 'ac15_fin', 'password' => 'Ac15Pass#1']);
$ac15FinQ = httpCall($baseUrl . '/orders/' . $ac15Id . '?tab=quantities&edit=1', $ac15FinCk);
$ac15FinB = httpCall($baseUrl . '/orders/' . $ac15Id . '?tab=boq', $ac15FinCk);
preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $ac15FinQ['body'], $ac15FinCm);
$ac15FinP1 = httpCall($baseUrl . '/orders/' . $ac15Id . '/trench/' . $ac15Tr2 . '/delete', $ac15FinCk, ['_csrf_token' => $ac15FinCm[1] ?? '', 'reason' => 'AC-15 مالية']);
$ac15FinP2 = httpCall($baseUrl . '/orders/' . $ac15Id . '/boq/' . $ac15Bi2 . '/delete', $ac15FinCk, ['_csrf_token' => $ac15FinCm[1] ?? '', 'reason' => 'AC-15 مالية']);
@unlink($ac15FinCk);
$pdo->prepare("DELETE FROM users WHERE username = 'ac15_fin'")->execute();
$ac15dOk = $ac15NoCsrf['code'] === 302 && $ac15FinQ['code'] === 200 && $ac15FinB['code'] === 200
    && !str_contains($ac15FinQ['body'], '/trench/' . $ac15Tr2 . '/delete') && !str_contains($ac15FinB['body'], '/boq/' . $ac15Bi2 . '/delete')
    && ($ac15FinCm[1] ?? '') !== '' && $ac15FinP1['code'] === 403 && $ac15FinP2['code'] === 403
    && $ac15Count("SELECT COUNT(*) FROM wo_trench_rows WHERE id = {$ac15Tr2}") === 1 && $ac15Count("SELECT COUNT(*) FROM wo_boq_items WHERE id = {$ac15Bi2}") === 1
    && $ac15Arch('wo_trench_rows', $ac15Tr2) === [] && $ac15Arch('wo_boq_items', $ac15Bi2) === [];
// (c) approved (locked) order → both removals refused, rows stay, nothing archived
$pdo->prepare("UPDATE work_orders SET status = 'approved' WHERE id = :id")->execute([':id' => $ac15Id]);
[$ac15Tok] = $ac15Csrf('quantities');
$ac15P3 = httpCall($baseUrl . '/orders/' . $ac15Id . '/trench/' . $ac15Tr2 . '/delete', $ac15Ck, ['_csrf_token' => $ac15Tok, 'reason' => 'AC-15 مقفل']);
$ac15LockMsg = str_contains(httpCall($baseUrl . '/orders/' . $ac15Id . '?tab=quantities', $ac15Ck)['body'], TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
[$ac15Tok] = $ac15Csrf('boq');
$ac15P4 = httpCall($baseUrl . '/orders/' . $ac15Id . '/boq/' . $ac15Bi2 . '/delete', $ac15Ck, ['_csrf_token' => $ac15Tok, 'reason' => 'AC-15 مقفل']);
$ac15cOk = $ac15P3['code'] === 302 && $ac15P4['code'] === 302 && $ac15LockMsg
    && $ac15Count("SELECT COUNT(*) FROM wo_trench_rows WHERE id = {$ac15Tr2}") === 1 && $ac15Count("SELECT COUNT(*) FROM wo_boq_items WHERE id = {$ac15Bi2}") === 1
    && $ac15Arch('wo_trench_rows', $ac15Tr2) === [] && $ac15Arch('wo_boq_items', $ac15Bi2) === [];
@unlink($ac15Ck);
reportAc('AC-15', $ac15aOk && $ac15bOk && $ac15cOk && $ac15dOk, sprintf('RN-043 §3 UI delete = archive: trench row %s, BOQ item %s, approved order refused %s, no CSRF / finance (no orders.edit) %s',
    $ac15aOk ? 'archived (archived_by + reason + data.row_archived)' : 'FAIL ' . json_encode([$ac15P1['code'], $ac15TA, $ac15TE], JSON_UNESCAPED_UNICODE),
    $ac15bOk ? 'archived («حذف من الواجهة», totals 15.00)' : 'FAIL ' . json_encode([$ac15P2['code'], $ac15BA, $ac15BE, $ac15Total], JSON_UNESCAPED_UNICODE),
    $ac15cOk ? 'rows kept' : 'FAIL ' . json_encode([$ac15P3['code'], $ac15P4['code']]),
    $ac15dOk ? 'refused (302 / no button / 403), rows kept' : 'FAIL ' . json_encode([$ac15NoCsrf['code'], $ac15FinQ['code'], $ac15FinB['code'], $ac15FinP1['code'], $ac15FinP2['code']])));
$pdo->prepare('DELETE FROM wo_trench_rows_archive WHERE work_order_id = :id')->execute([':id' => $ac15Id]);
$pdo->prepare('DELETE FROM wo_boq_items_archive WHERE work_order_id = :id')->execute([':id' => $ac15Id]);
$pdo->prepare('DELETE FROM work_orders WHERE id = :id')->execute([':id' => $ac15Id]);

echo "\n=== ACCEPTANCE SUITE SUMMARY: {$passed} PASSED / {$failed} FAILED ===\n";
exit($failed === 0 ? 0 : 1);
