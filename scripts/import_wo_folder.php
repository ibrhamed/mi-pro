<?php
declare(strict_types=1);

/**
 * MI PRO — Unified Local Work Order Folder Importer CLI (delegates 100% to IntakeService).
 * Usage: php scripts/import_wo_folder.php "<folder_path>"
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
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqPreparationService;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\ExcelParserService;
use MiPro\IntakeService;
use MiPro\OcrService;
use MiPro\RulesEngine;
use MiPro\SmartSuggestionEngine;
use MiPro\TrenchCalcEngine;
use MiPro\WorkOrderRepository;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);

$catalogRepo = new CatalogRepository($pdo);
$woRepo      = new WorkOrderRepository($pdo);
$boqRepo     = new BoqRepository($pdo);
$docRepo     = new DocumentRepository($pdo, $rootDir);
$excelParser = new ExcelParserService($pdo, $catalogRepo, $boqRepo);
$ocrService  = new OcrService($pdo);
$trenchCalc  = new TrenchCalcEngine($pdo, $catalogRepo, $boqRepo);
$rulesEngine = new RulesEngine($pdo);
$auditLogger = new AuditLogger($pdo);
$smartEngine = new SmartSuggestionEngine($pdo, $catalogRepo, $boqRepo, $auditLogger);
$prepService = new BoqPreparationService($pdo, $docRepo, $excelParser, $ocrService, $trenchCalc, $boqRepo, $rulesEngine, $auditLogger, $smartEngine);
$intakeSvc   = new IntakeService($pdo, $rootDir, $woRepo, $docRepo, $excelParser, $ocrService, $prepService);

$adminId = (int)($pdo->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn() ?: 1);

$out = $intakeSvc->ingestLocalFolder($folder, $adminId);
$woId = (int)$out['work_order_id'];
$fresh = $woRepo->findById($woId);
$boqCnt = count($boqRepo->listByOrder($woId));
$matCnt = count($excelParser->listMaterials($woId));
$res = $out['prep'];

echo "FOLDER IMPORT OK: WO={$out['wo_number']} (id={$woId}) | Type={$fresh['wo_type']} | Contract={$fresh['contract_no']} ({$fresh['price_year']}) | ";
echo "Attached={$out['attached']} | Parsed={$res['parsed_docs']} | Mats={$matCnt} | BOQ={$boqCnt} | ";
echo "Contractor=" . number_format((float)$fresh['contractor_total'], 2) . " SAR | Score={$res['score']}%\n";
