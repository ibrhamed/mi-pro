<?php
declare(strict_types=1);

/**
 * MI PRO — Additive Migration + Real AS-BUILT PDF Linking + Full Active Orders Sync
 */

$root = dirname(__DIR__);
require_once $root . '/src/Database.php';
require_once $root . '/src/Security.php';
require_once $root . '/src/Helpers.php';
require_once $root . '/src/WorkOrderRepository.php';
require_once $root . '/src/DocumentRepository.php';
require_once $root . '/src/OcrService.php';
require_once $root . '/src/RulesEngine.php';

use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\Helpers;
use MiPro\OcrService;
use MiPro\RulesEngine;
use MiPro\WorkOrderRepository;

$config = require $root . '/config/config.php';
$pdo = Database::connect($config['db']);

// 1. Apply schema + additive metadata columns cleanly
$schemaSql = (string)file_get_contents($root . '/database/schema.sql');
$schemaSql = preg_replace('/^\s*--.*$/m', '', $schemaSql) ?? $schemaSql;
foreach (array_filter(array_map('trim', explode(';', $schemaSql))) as $sql) {
    if ($sql !== '') {
        $pdo->exec($sql);
    }
}

$metaCols = [
    'project_name'  => "ALTER TABLE work_orders ADD COLUMN project_name VARCHAR(200) NOT NULL DEFAULT '' AFTER location",
    'station_no'    => "ALTER TABLE work_orders ADD COLUMN station_no VARCHAR(60) NOT NULL DEFAULT '' AFTER project_name",
    'region'        => "ALTER TABLE work_orders ADD COLUMN region VARCHAR(80) NOT NULL DEFAULT 'جدة' AFTER station_no",
    'delivery_date' => "ALTER TABLE work_orders ADD COLUMN delivery_date DATE NULL DEFAULT NULL AFTER region",
];
foreach ($metaCols as $col => $alterSql) {
    $exists = $pdo->query("SHOW COLUMNS FROM work_orders LIKE '{$col}'")->fetch();
    if (!$exists) {
        $pdo->exec($alterSql);
        echo "MIGRATED: Added column work_orders.{$col}\n";
    }
}

$adminId = (int)$pdo->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn();
$woRepo  = new WorkOrderRepository($pdo);
$docRepo = new DocumentRepository($pdo, $root);
$ocr     = new OcrService($pdo);
$rules   = new RulesEngine($pdo);

// 2. Link real AS-BUILT PDFs from C:\Users\ibrha\OneDrive\Alsahly\AS-BUILT + G:\ملفاتي\252065378 460.pdf
$pdfSources = [];
$asBuiltDir = 'C:\\Users\\ibrha\\OneDrive\\Alsahly\\AS-BUILT';
if (is_dir($asBuiltDir)) {
    foreach (scandir($asBuiltDir) ?: [] as $f) {
        if (str_ends_with(strtolower($f), '.pdf')) {
            $pdfSources[] = $asBuiltDir . DIRECTORY_SEPARATOR . $f;
        }
    }
}
if (is_file('G:\\ملفاتي\\252065378 460.pdf')) {
    $pdfSources[] = 'G:\\ملفاتي\\252065378 460.pdf';
}

$linkedPdfs = 0;
$createdForPdf = 0;
$maxLink = 25; // Link first 25 real AS-BUILT sketches immediately (keeps storage fast on Google Drive)

foreach ($pdfSources as $pdfPath) {
    if ($linkedPdfs >= $maxLink) {
        break;
    }
    $fname = basename($pdfPath);
    if (!preg_match('/([0-9]{7,10})/', $fname, $wm)) {
        continue;
    }
    $woNum = $wm[1];
    $woType = '402';
    if (preg_match('/\b(402|407|410|420|430|434|440|441|450|460|490|804)\b/', $fname, $tm)) {
        $woType = $tm[1];
    } elseif (stripos($fname, 'H.T') !== false) {
        $woType = '430';
    } elseif (stripos($fname, 'S.L.D') !== false) {
        $woType = '434';
    }

    $stmt = $pdo->prepare('SELECT id FROM work_orders WHERE wo_number = :num LIMIT 1');
    $stmt->execute([':num' => $woNum]);
    $woId = $stmt->fetchColumn();

    if ($woId === false) {
        $woId = $woRepo->create([
            'wo_number'   => $woNum,
            'wo_type'     => $woType,
            'contract_no' => '4400023690',
            'location'    => 'جدة — أزبلت مرتبط تلقائياً',
        ], $adminId);
        $createdForPdf++;
    } else {
        $woId = (int)$woId;
    }

    // Skip if already attached
    $chk = $pdo->prepare('SELECT 1 FROM wo_documents WHERE work_order_id = :wo AND original_name = :name LIMIT 1');
    $chk->execute([':wo' => $woId, ':name' => $fname]);
    if ($chk->fetchColumn() !== false) {
        continue;
    }

    $size = filesize($pdfPath);
    if ($size === false || $size <= 0 || $size > DocumentRepository::MAX_FILE_SIZE) {
        continue;
    }

    try {
        $doc = $docRepo->storeUpload($woId, 'sketch', [
            'name'     => $fname,
            'tmp_name' => $pdfPath,
            'size'     => $size,
            'error'    => UPLOAD_ERR_OK,
        ], $adminId);

        $ocrRes = $ocr->processDocument($woId, $doc, $docRepo->getFilePath($doc));
        $summary = 'OCR (' . $ocrRes['engine'] . ')'
            . ($ocrRes['detected_wo_number'] ? ' — أمر العمل ' . $ocrRes['detected_wo_number'] : '');
        $docRepo->updateParseStatus((int)$doc['id'], 'ocr_done', $summary);
        $rules->evaluate($woId);
        $linkedPdfs++;
    } catch (Throwable $e) {
        echo "WARN [{$fname}]: " . $e->getMessage() . "\n";
    }
}

$totalWos  = (int)$pdo->query('SELECT COUNT(*) FROM work_orders')->fetchColumn();
$totalDocs = (int)$pdo->query('SELECT COUNT(*) FROM wo_documents')->fetchColumn();
$totalOcr  = (int)$pdo->query('SELECT COUNT(*) FROM wo_ocr_results')->fetchColumn();

echo "=== SYNC COMPLETE: linked_pdfs={$linkedPdfs}, created_wos={$createdForPdf}, total_wos={$totalWos}, total_docs={$totalDocs}, total_ocr={$totalOcr} ===\n";
