<?php
declare(strict_types=1);

/**
 * MI PRO — One-Click Real Work Order Folder Batch Importer CLI
 * Usage: php scripts/import_wo_folder.php "<folder_path>"
 * - Auto-detects WO number & type from folder/filenames
 * - Copies supported files (.pdf, .png, .jpg, .jpeg, .webp, .xlsx, .csv) cleanly without duplicates
 * - Runs the full Lightning Auto-Prepare Pipeline (UDS, Lab PDF, YSMS0H9, Warehouse Report, AutoCAD OCR, Trenches, Smart Works, Rules D-01..D-16B)
 */

if ($argc < 2) {
    fwrite(STDERR, "Usage: php import_wo_folder.php <folder_path>\n");
    exit(1);
}

$folder = rtrim((string)$argv[1], "\\/");
if (!is_dir($folder)) {
    fwrite(STDERR, "ERROR: Directory not found: {$folder}\n");
    exit(1);
}

$rootDir = dirname(__DIR__);
foreach ([
    'Database.php', 'Helpers.php', 'CalculationEngine.php', 'SimpleXlsx.php',
    'CatalogRepository.php', 'WorkOrderRepository.php', 'BoqRepository.php',
    'DocumentRepository.php', 'ExcelParserService.php', 'OcrService.php',
    'TrenchCalcEngine.php', 'RulesEngine.php', 'AuditLogger.php',
    'SmartSuggestionEngine.php', 'BoqPreparationService.php',
] as $f) {
    require_once $rootDir . '/src/' . $f;
}

use MiPro\AuditLogger;
use MiPro\BoqPreparationService;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\ExcelParserService;
use MiPro\OcrService;
use MiPro\RulesEngine;
use MiPro\SmartSuggestionEngine;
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
$smartEngine = new SmartSuggestionEngine($pdo, $catalogRepo, $boqRepo, $auditLogger);
$prepService = new BoqPreparationService($pdo, $docRepo, $excelParser, $ocrService, $trenchCalc, $boqRepo, $rulesEngine, $auditLogger, $smartEngine);

$adminId = (int)($pdo->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn() ?: 1);

// 1. Detect WO number & WO type from folder name and filenames
$baseName = basename($folder);
$allNames = $baseName . ' ' . implode(' ', scandir($folder) ?: []);
$woNumber = preg_match('/\b(2[0-9]{8})\b/', $allNames, $wm) ? $wm[1] : (preg_replace('/\D+/', '', $baseName) ?: date('YmdHis'));
$woType   = preg_match('/(?<!\d)(401|402|430|434|441|442|450|460|467|490|801|802|804|341)(?!\d)/', $allNames, $tm) ? $tm[1] : 'غير محدد';

$existingStmt = $pdo->prepare('SELECT * FROM work_orders WHERE wo_number = :num LIMIT 1');
$existingStmt->execute([':num' => $woNumber]);
$order = $existingStmt->fetch();
if (!is_array($order)) {
    $woId = $woRepo->create([
        'wo_number'   => $woNumber,
        'wo_type'     => $woType,
        'contract_no' => '',
        'location'    => '',
    ], $adminId);
    $order = $woRepo->findById($woId);
} else {
    $woId = (int)$order['id'];
}

// 2. Attach supported files cleanly (deduplicated by original_name)
$existingDocs = [];
foreach ($docRepo->listByOrder($woId) as $ed) {
    $existingDocs[mb_strtolower((string)$ed['original_name'], 'UTF-8')] = true;
}

$destDir = $rootDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'wo_' . $woId;
if (!is_dir($destDir)) {
    mkdir($destDir, 0775, true);
}

$allowed = ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'xlsx', 'csv'];
$attached = 0;
foreach (scandir($folder) ?: [] as $fn) {
    if ($fn === '.' || $fn === '..') {
        continue;
    }
    $srcPath = $folder . DIRECTORY_SEPARATOR . $fn;
    if (!is_file($srcPath)) {
        continue;
    }
    $ext = strtolower(pathinfo($fn, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed, true)) {
        continue;
    }
    if (filesize($srcPath) > DocumentRepository::MAX_FILE_SIZE) {
        continue;
    }
    if (isset($existingDocs[mb_strtolower($fn, 'UTF-8')])) {
        continue;
    }

    $low = mb_strtolower($fn, 'UTF-8');
    if (in_array($ext, ['xlsx', 'csv'], true)) {
        $docType = (str_contains($low, 'material') || str_contains($low, 'sap') || str_contains($low, 'uds') || str_contains($low, 'مواد')) ? 'sap_excel' : 'qty_calc_excel';
    } elseif (str_contains($low, 'h.t') || str_contains($low, 'asbuilt') || str_contains($low, 'final') || str_contains($low, 'مخطط') || $ext === 'pdf') {
        $docType = 'sketch';
    } else {
        $docType = 'other';
    }

    $stored = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!@copy($srcPath, $destDir . DIRECTORY_SEPARATOR . $stored)) {
        continue;
    }
    $mime = $ext === 'pdf' ? 'application/pdf' : (in_array($ext, ['jpg', 'jpeg'], true) ? 'image/jpeg' : ($ext === 'png' ? 'image/png' : 'application/octet-stream'));
    $pdo->prepare("
        INSERT INTO wo_documents (work_order_id, doc_type, original_name, stored_name, mime_type, file_size, parse_status, uploaded_by)
        VALUES (:wo, :dt, :orig, :stored, :mime, :sz, 'pending', :uid)
    ")->execute([
        ':wo'     => $woId,
        ':dt'     => $docType,
        ':orig'   => $fn,
        ':stored' => $stored,
        ':mime'   => $mime,
        ':sz'     => (int)filesize($srcPath),
        ':uid'    => $adminId,
    ]);
    $attached++;
}

// 3. Run full Lightning Auto-Prepare Pipeline
$res = $prepService->autoPrepare($woId, $adminId, 'admin');
$fresh = $woRepo->findById($woId);
$boqCnt = count($boqRepo->listByOrder($woId));
$matCnt = count($excelParser->listMaterials($woId));

echo "FOLDER IMPORT OK: WO={$woNumber} (id={$woId}) | Type={$fresh['wo_type']} | Contract={$fresh['contract_no']} ({$fresh['price_year']}) | ";
echo "Attached={$attached} | Parsed={$res['parsed_docs']} | Mats={$matCnt} | BOQ={$boqCnt} | ";
echo "Contractor=" . number_format((float)$fresh['contractor_total'], 2) . " SAR | Score={$res['score']}%\n";
