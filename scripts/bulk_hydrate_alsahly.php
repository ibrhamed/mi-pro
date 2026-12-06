<?php
declare(strict_types=1);

/**
 * MI PRO — Non-Destructive Bulk Hydrator for Real Alsahly Work Orders
 * 1. Links any unlinked real AS-BUILT PDFs from C:\Users\ibrha\OneDrive\Alsahly\AS-BUILT to matching work_orders.
 * 2. Runs upgraded PyMuPDF + Scanned Tesseract/WinRT OCR + Deep AutoCAD Symbol Parser (AS/NG/T/I/CP + 9X/6X + 2M/4M + SP).
 * 3. For orders with 0 BOQ items and 0 trench rows, auto-seeds trench rows & calculates BOQ strictly as `auto_extracted` (D-09 governed).
 * 4. Also imports real BOQ workbook `252017451 المقايسة.xlsx` if WO 252017451 exists and has 0 BOQ items.
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/src/Database.php';
require_once $rootDir . '/src/Helpers.php';
require_once $rootDir . '/src/SimpleXlsx.php';
require_once $rootDir . '/src/CalculationEngine.php';
require_once $rootDir . '/src/CatalogRepository.php';
require_once $rootDir . '/src/BoqRepository.php';
require_once $rootDir . '/src/DocumentRepository.php';
require_once $rootDir . '/src/ExcelParserService.php';
require_once $rootDir . '/src/OcrService.php';
require_once $rootDir . '/src/TrenchCalcEngine.php';
require_once $rootDir . '/src/RulesEngine.php';
require_once $rootDir . '/src/AuditLogger.php';
require_once $rootDir . '/src/WorkOrderRepository.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\ExcelParserService;
use MiPro\OcrService;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;
use MiPro\WorkOrderRepository;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);

$woRepo      = new WorkOrderRepository($pdo);
$catalogRepo = new CatalogRepository($pdo);
$boqRepo     = new BoqRepository($pdo);
$docRepo     = new DocumentRepository($pdo, $rootDir);
$excelParser = new ExcelParserService($pdo, $catalogRepo, $boqRepo);
$ocrService  = new OcrService($pdo);
$trenchCalc  = new TrenchCalcEngine($pdo, $catalogRepo, $boqRepo);
$rulesEngine = new RulesEngine($pdo);
$auditLogger = new AuditLogger($pdo);

$adminId = (int)($pdo->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn() ?: 1);

// Map existing work_orders by wo_number
$woMap = [];
foreach ($pdo->query('SELECT id, wo_number, status FROM work_orders') as $r) {
    $woMap[(string)$r['wo_number']] = ['id' => (int)$r['id'], 'status' => (string)$r['status']];
}

// 1. Scan AS-BUILT folder and link any unlinked PDFs matching existing orders
$asBuiltDir = 'C:\\Users\\ibrha\\OneDrive\\Alsahly\\AS-BUILT';
$newlyLinked = 0;
if (is_dir($asBuiltDir)) {
    $pdfs = glob($asBuiltDir . DIRECTORY_SEPARATOR . '*.pdf') ?: [];
    foreach ($pdfs as $pdfPath) {
        $base = basename($pdfPath);
        if (!preg_match('/(?<!\d)([0-9]{7,12})(?!\d)/', $base, $m)) {
            continue;
        }
        $woNum = $m[1];
        if (!isset($woMap[$woNum])) {
            continue;
        }
        $woId = $woMap[$woNum]['id'];

        $dup = $pdo->prepare('SELECT 1 FROM wo_documents WHERE work_order_id = :wo AND original_name = :n LIMIT 1');
        $dup->execute([':wo' => $woId, ':n' => $base]);
        if ($dup->fetchColumn() !== false) {
            continue;
        }

        // Copy cleanly into storage/uploads/wo_{id}
        $destDir = $rootDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'wo_' . $woId;
        if (!is_dir($destDir)) {
            mkdir($destDir, 0775, true);
        }
        $stored = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.pdf';
        $destPath = $destDir . DIRECTORY_SEPARATOR . $stored;
        if (@copy($pdfPath, $destPath)) {
            $ins = $pdo->prepare("
                INSERT INTO wo_documents (work_order_id, doc_type, original_name, stored_name, mime_type, file_size, parse_status, uploaded_by)
                VALUES (:wo, 'sketch', :orig, :stored, 'application/pdf', :sz, 'pending', :uid)
            ");
            $ins->execute([
                ':wo'     => $woId,
                ':orig'   => $base,
                ':stored' => $stored,
                ':sz'     => (int)filesize($destPath),
                ':uid'    => $adminId,
            ]);
            $newlyLinked++;
        }
    }
}

// 2. Run upgraded Vector + Scanned OCR + Deep AutoCAD Symbol Parser on all linked PDFs
$ocrProcessed = 0;
$ocrScannedRecovered = 0;
$autoPreparedOrders = 0;
$touchedOrders = [];

$docsStmt = $pdo->query("
    SELECT d.*, w.status AS wo_status, w.wo_number
    FROM wo_documents d
    INNER JOIN work_orders w ON w.id = d.work_order_id
    WHERE LOWER(d.original_name) LIKE '%.pdf'
    ORDER BY d.work_order_id ASC, d.id ASC
");
$allPdfDocs = $docsStmt->fetchAll();

foreach ($allPdfDocs as $doc) {
    $woId = (int)$doc['work_order_id'];
    $docId = (int)$doc['id'];
    $path = $docRepo->getFilePath($doc);
    if (!is_file($path)) {
        continue;
    }

    // Check existing OCR: re-run if missing, empty, or not yet run with deep symbols
    $exStmt = $pdo->prepare('SELECT engine, extracted_text, extracted_items_json FROM wo_ocr_results WHERE document_id = :d ORDER BY id DESC LIMIT 1');
    $exStmt->execute([':d' => $docId]);
    $ex = $exStmt->fetch();
    $needsRun = ($ex === false)
        || (trim((string)($ex['extracted_text'] ?? '')) === '')
        || (!str_contains((string)($ex['extracted_items_json'] ?? ''), 'CABLES:') && !str_contains((string)($ex['extracted_items_json'] ?? ''), 'WIDTHS:') && (string)($ex['engine'] ?? '') === 'pymupdf');

    if (!$needsRun) {
        continue;
    }

    $ocr = $ocrService->processDocument($woId, $doc, $path);
    $hasText = trim((string)$ocr['extracted_text']) !== '';
    $note = $hasText
        ? ('OCR (' . $ocr['engine'] . ') — ' . ($ocr['detected_wo_number'] ? 'أمر ' . $ocr['detected_wo_number'] : 'تم استخراج النص') . ' · ثقة ' . $ocr['confidence'] . '%')
        : 'ملف PDF بدون نص قابل للاستخراج — مراجعة يدوية';
    $docRepo->updateParseStatus($docId, $hasText ? 'ocr_done' : 'pending', $note);
    $ocrProcessed++;
    if ($hasText && str_contains((string)$ocr['engine'], 'scanned-')) {
        $ocrScannedRecovered++;
    }
    $touchedOrders[$woId] = true;

    // Non-destructive auto-prepare ONLY if order is unlocked AND currently has 0 BOQ items & 0 trench rows
    if ((string)$doc['wo_status'] !== 'approved' && $boqRepo->listByOrder($woId) === [] && $trenchCalc->listTrenchRows($woId) === [] && !empty($ocr['items'])) {
        $suggested = OcrService::suggestTrenchRows($ocr['items']);
        if ($suggested['rows'] !== []) {
            foreach ($suggested['rows'] as $tRow) {
                $trenchCalc->addTrenchRow($woId, $tRow);
            }
            $trenchCalc->calculateAndSyncBoq($woId, $adminId);
            $autoPreparedOrders++;
        }
    }
}

// 3. Import real workbook "252017451 المقايسة.xlsx" if WO 252017451 exists and has 0 BOQ items
$xlsx252 = 'C:\\Users\\ibrha\\OneDrive\\Alsahly\\252017451 المقايسة.xlsx';
$imported252 = 0;
if (is_file($xlsx252) && isset($woMap['252017451'])) {
    $wo252 = $woMap['252017451']['id'];
    if ($woMap['252017451']['status'] !== 'approved' && $boqRepo->listByOrder($wo252) === []) {
        $destDir = $rootDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'wo_' . $wo252;
        if (!is_dir($destDir)) {
            mkdir($destDir, 0775, true);
        }
        $stored = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.xlsx';
        $destPath = $destDir . DIRECTORY_SEPARATOR . $stored;
        if (@copy($xlsx252, $destPath)) {
            $ins = $pdo->prepare("
                INSERT INTO wo_documents (work_order_id, doc_type, original_name, stored_name, mime_type, file_size, parse_status, uploaded_by)
                VALUES (:wo, 'qty_calc_excel', :orig, :stored, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', :sz, 'pending', :uid)
            ");
            $ins->execute([
                ':wo'     => $wo252,
                ':orig'   => '252017451 المقايسة.xlsx',
                ':stored' => $stored,
                ':sz'     => (int)filesize($destPath),
                ':uid'    => $adminId,
            ]);
            $docId252 = (int)$pdo->lastInsertId();
            try {
                $pRes = $excelParser->parseQtyCalcFile($wo252, $docId252, $destPath, 'xlsx');
                $docRepo->updateParseStatus($docId252, 'parsed', "تم استخراج {$pRes['imported']} بند من 252017451 المقايسة.xlsx");
                $sRes = $excelParser->syncQtyCalcToBoq($wo252, $adminId);
                $imported252 = (int)$sRes['added'];
                $touchedOrders[$wo252] = true;
            } catch (Throwable $e) {
                $docRepo->updateParseStatus($docId252, 'failed', $e->getMessage());
            }
        }
    }
}

foreach (array_keys($touchedOrders) as $tid) {
    $rulesEngine->evaluate((int)$tid);
}

$auditLogger->log(
    null,
    'bulk.alsahly_hydrated',
    $adminId,
    'admin',
    null,
    [
        'newly_linked_pdfs'     => $newlyLinked,
        'ocr_processed'         => $ocrProcessed,
        'ocr_scanned_recovered' => $ocrScannedRecovered,
        'auto_prepared_orders'  => $autoPreparedOrders,
        'wo_252017451_items'    => $imported252,
    ],
    'استكمال ربط وقراءة ملفات AS-BUILT والمقايسات لأوامر العمل الفعلية'
);

$totalDocs = (int)$pdo->query('SELECT COUNT(*) FROM wo_documents')->fetchColumn();
$ordersWithBoq = (int)$pdo->query('SELECT COUNT(DISTINCT work_order_id) FROM wo_boq_items')->fetchColumn();
$ordersWithOcr = (int)$pdo->query("SELECT COUNT(DISTINCT work_order_id) FROM wo_ocr_results WHERE TRIM(COALESCE(extracted_text,'')) <> ''")->fetchColumn();

echo "=== BULK ALSAHLY HYDRATION COMPLETE ===\n";
echo "  Newly linked AS-BUILT PDFs : {$newlyLinked}\n";
echo "  PDFs OCR processed/upgraded: {$ocrProcessed} (Scanned PDFs recovered via OCR: {$ocrScannedRecovered})\n";
echo "  Orders auto-prepared (BOQ) : {$autoPreparedOrders}\n";
echo "  WO 252017451 items synced  : {$imported252}\n";
echo "  Total wo_documents in DB   : {$totalDocs}\n";
echo "  Orders with OCR text       : {$ordersWithOcr}\n";
echo "  Orders with priced BOQ     : {$ordersWithBoq}\n";
