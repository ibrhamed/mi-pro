<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/src/Database.php';
require_once $root . '/src/Security.php';
require_once $root . '/src/Helpers.php';
require_once $root . '/src/CalculationEngine.php';
require_once $root . '/src/AuditLogger.php';
require_once $root . '/src/WorkOrderRepository.php';
require_once $root . '/src/CatalogRepository.php';
require_once $root . '/src/BoqRepository.php';
require_once $root . '/src/DocumentRepository.php';
require_once $root . '/src/ExcelParserService.php';
require_once $root . '/src/OcrService.php';
require_once $root . '/src/TrenchCalcEngine.php';
require_once $root . '/src/RulesEngine.php';
require_once $root . '/src/BoqPreparationService.php';

use MiPro\AuditLogger;
use MiPro\BoqPreparationService;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\ExcelParserService;
use MiPro\OcrService;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;
use MiPro\WorkOrderRepository;

$config = require $root . '/config/config.php';
$pdo = Database::connect($config['db']);
$adminId = (int)$pdo->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn();

$woRepo   = new WorkOrderRepository($pdo);
$catRepo  = new CatalogRepository($pdo);
$boqRepo  = new BoqRepository($pdo);
$docRepo  = new DocumentRepository($pdo, $root);
$parser   = new ExcelParserService($pdo, $catRepo, $boqRepo);
$ocr      = new OcrService($pdo);
$trench   = new TrenchCalcEngine($pdo, $catRepo, $boqRepo);
$rules    = new RulesEngine($pdo);
$audit    = new AuditLogger($pdo);
$prepSvc  = new BoqPreparationService($pdo, $docRepo, $parser, $ocr, $trench, $boqRepo, $rules, $audit);

// 1. Copy the user's real uploaded PDF from WO #70 before cleaning the 4 fake timestamp rows
$srcPdf = $root . '\\storage\\uploads\\wo_70\\20261206_024442_06dcfa135828cc43.pdf';
$tmpCopy = null;
if (is_file($srcPdf)) {
    $tmpCopy = tempnam(sys_get_temp_dir(), 'wo252065378_') . '.pdf';
    copy($srcPdf, $tmpCopy);
}

// 2. Delete ONLY the 4 accidental timestamp rows created earlier at 02:39..02:44
$fakeRows = $pdo->query("SELECT id, wo_number FROM work_orders WHERE wo_number IN ('20261206023908','20261206024000','20261206024231','20261206024442')")->fetchAll();
foreach ($fakeRows as $fr) {
    $woRepo->deleteOrder((int)$fr['id'], $root);
    $audit->log(null, 'order.cleanup_duplicate', $adminId, 'admin', $fr, null, 'حذف صف مكرر ناتج عن خطأ التقاط الرقم القديم');
    echo "CLEANED fake timestamp row: {$fr['wo_number']}\n";
}

// 3. Ensure REAL WO 252065378 exists, update metadata (460 / جدة — حي النزلة), attach PDF, extract & auto-prepare!
$woStmt = $pdo->prepare("SELECT id FROM work_orders WHERE wo_number = '252065378' LIMIT 1");
$woStmt->execute();
$realWoId = $woStmt->fetchColumn();
if ($realWoId === false) {
    $realWoId = $woRepo->create([
        'wo_number'   => '252065378',
        'wo_type'     => '460',
        'contract_no' => '4400023690',
        'location'    => 'جدة — حي النزلة',
    ], $adminId);
} else {
    $realWoId = (int)$realWoId;
    $woRepo->updateMetadata($realWoId, [
        'wo_type'      => '460',
        'contract_no'  => '4400023690',
        'price_year'   => '2026',
        'location'     => 'جدة — حي النزلة',
        'project_name' => 'أمر عمل توزيع النزلة (460)',
        'station_no'   => '110KVA',
        'region'       => 'جدة',
    ]);
}

if ($tmpCopy !== null && is_file($tmpCopy)) {
    $chk = $pdo->prepare("SELECT id FROM wo_documents WHERE work_order_id = :wo AND original_name = 'A0023_recovered_252065378 NNN.pdf' LIMIT 1");
    $chk->execute([':wo' => $realWoId]);
    if ($chk->fetchColumn() === false) {
        $doc = $docRepo->storeUpload($realWoId, 'sketch', [
            'name'     => 'A0023_recovered_252065378 NNN.pdf',
            'tmp_name' => $tmpCopy,
            'size'     => filesize($tmpCopy),
            'error'    => UPLOAD_ERR_OK,
        ], $adminId);
        $ocrRes = $ocr->processDocument($realWoId, $doc, $docRepo->getFilePath($doc));
        $docRepo->updateParseStatus((int)$doc['id'], 'ocr_done', 'OCR (pymupdf) — أمر العمل ' . ($ocrRes['detected_wo_number'] ?? '252065378'));

        if ($trench->listTrenchRows($realWoId) === []) {
            $layerMap = [
                'AS' => ['إسفلتي رئيسي / فرعي', 'عاديه'],
                'NG' => ['ترابي', 'باستخدام نواتج الحفريه'],
                'T'  => ['بلاط', 'عاديه'],
                'I'  => ['بلاط', 'عاديه'],
                'CP' => ['صبات', 'عاديه'],
            ];
            foreach ($ocrRes['items'] as $it) {
                $ctx = (string)($it['context'] ?? '');
                if (preg_match('/^(AS|NG|T|I|CP):\s*(\d+(?:\.\d+)?)m$/', $ctx, $sm)) {
                    $trench->addTrenchRow($realWoId, [
                        'street_layer' => $layerMap[$sm[1]][0],
                        'soil_type'    => $layerMap[$sm[1]][1],
                        'lv_cables'    => 0,
                        'mv_cables'    => 1,
                        'length_m'     => (float)$sm[2],
                        'notes'        => 'مستخرج تلقائياً من كروكي AutoCAD (' . $sm[1] . ')',
                    ]);
                }
            }
        }
        $prep = $prepSvc->autoPrepare($realWoId, $adminId, 'admin');
        $ord252 = $woRepo->findById($realWoId);
        echo "REAL WO 252065378 (#{$realWoId}) PREPARED: trench_items={$prep['trench_items']}, contractor={$ord252['contractor_total']} SAR, consultant={$ord252['consultant_total']} SAR, readiness={$ord252['readiness_score']}%\n";
    }
    @unlink($tmpCopy);
}

// 4. Upgrade OCR with PyMuPDF across all existing PDF sketches in wo_documents
$allPdfs = $pdo->query("SELECT * FROM wo_documents WHERE LOWER(original_name) LIKE '%.pdf' ORDER BY id ASC")->fetchAll();
$upgraded = 0;
foreach ($allPdfs as $d) {
    $path = $docRepo->getFilePath($d);
    if (!is_file($path)) {
        continue;
    }
    $r = $ocr->processDocument((int)$d['work_order_id'], $d, $path);
    $hasText = trim((string)$r['extracted_text']) !== '';
    $note = $hasText
        ? ('OCR (' . $r['engine'] . ') — ' . ($r['detected_wo_number'] ? 'رقم الأمر ' . $r['detected_wo_number'] : 'تم استخراج النص'))
        : 'ملف PDF ممسوح ضوئياً (صورة) — يحتاج مراجعة يدوية';
    $docRepo->updateParseStatus((int)$d['id'], $hasText ? 'ocr_done' : 'pending', $note);
    $rules->evaluate((int)$d['work_order_id']);
    $upgraded++;
}
echo "UPGRADED PyMuPDF OCR across {$upgraded} PDF documents.\n";
