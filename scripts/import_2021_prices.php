<?php
declare(strict_types=1);

/**
 * MI PRO — Additive 2021 SEC PriceList212 Importer (Principle 7: Contract + Year Price Binding)
 * Preserves all existing 2026 prices and adds real 2021 Jeddah prices alongside them.
 */

$root = dirname(__DIR__);
require_once $root . '/src/Database.php';
require_once $root . '/src/Security.php';
require_once $root . '/src/Helpers.php';
require_once $root . '/src/CalculationEngine.php';
require_once $root . '/src/CatalogRepository.php';

use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Database;

$config = require $root . '/config/config.php';
$pdo = Database::connect($config['db']);

// 1. Add price_2021 column on contract_items if missing
$col = $pdo->query("SHOW COLUMNS FROM contract_items LIKE 'price_2021'")->fetch();
if (!$col) {
    $pdo->exec('ALTER TABLE contract_items ADD COLUMN price_2021 DECIMAL(14,2) NULL DEFAULT NULL AFTER consultant_price');
    echo "MIGRATED: Added contract_items.price_2021\n";
}

// 2. Ensure the 3 core SEC contracts (2026, 2021, Meters) exist in sec_contracts
$cStmt = $pdo->prepare("
    INSERT INTO sec_contracts (contractor_name, contractor_code, contract_no)
    VALUES (:name, :ccode, :cno)
    ON DUPLICATE KEY UPDATE contractor_name = VALUES(contractor_name)
");
foreach ([
    ['مؤسسة السهلي — العقد الموحد 2026', '45911', '4400023690'],
    ['مؤسسة السهلي — العقد الموحد 2021', '45911', '4400014765'],
    ['مؤسسة السهلي — عقد العدادات (أسعار 2021)', '45911', '4400008652'],
] as [$n, $cc, $cno]) {
    $cStmt->execute([':name' => $n, ':ccode' => $cc, ':cno' => $cno]);
}

// 3. Locate Calc2026 workbook and read PriceList212
$alsahlyDir = 'C:\\Users\\ibrha\\OneDrive\\Alsahly';
$calc2026 = '';
if (is_dir($alsahlyDir)) {
    foreach (scandir($alsahlyDir) ?: [] as $f) {
        if (str_contains($f, '2026') && str_contains($f, 'حساب') && str_ends_with($f, '.xlsx')) {
            $calc2026 = $alsahlyDir . DIRECTORY_SEPARATOR . $f;
            break;
        }
    }
}

if ($calc2026 === '' || !is_file($calc2026)) {
    exit("WARN: Calc2026 workbook not found.\n");
}

$zip = new ZipArchive();
if ($zip->open($calc2026) !== true) {
    exit("FAIL: Cannot open {$calc2026}\n");
}

$shared = [];
$ssXml = $zip->getFromName('xl/sharedStrings.xml');
if ($ssXml !== false) {
    $ss = @simplexml_load_string($ssXml);
    if ($ss) {
        foreach ($ss->si as $si) {
            if (isset($si->t)) {
                $shared[] = (string)$si->t;
            } else {
                $t = '';
                foreach ($si->r as $r) $t .= (string)$r->t;
                $shared[] = $t;
            }
        }
    }
}

$wb = @simplexml_load_string((string)$zip->getFromName('xl/workbook.xml'));
$rels = @simplexml_load_string((string)$zip->getFromName('xl/_rels/workbook.xml.rels'));
$relMap = [];
if ($rels) {
    foreach ($rels->Relationship as $rel) {
        $relMap[(string)$rel['Id']] = (string)$rel['Target'];
    }
}

$targetFile = null;
if ($wb && isset($wb->sheets->sheet)) {
    foreach ($wb->sheets->sheet as $sh) {
        if (trim((string)$sh['name']) === 'PriceList212') {
            $attrs = $sh->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            $rid = (string)$attrs['id'];
            if (isset($relMap[$rid])) {
                $targetFile = 'xl/' . ltrim($relMap[$rid], '/');
            }
            break;
        }
    }
}

if ($targetFile === null) {
    $zip->close();
    exit("FAIL: PriceList212 sheet not found.\n");
}

$xml = $zip->getFromName($targetFile);
$zip->close();
$sh = @simplexml_load_string((string)$xml);
if (!$sh || !isset($sh->sheetData)) {
    exit("FAIL: Invalid PriceList212 XML.\n");
}

// P0-2/B root-cause fix: a 2021 price is keyed by the 2021 code (code_2021), NEVER by the 2026 item_code.
// The keying rule lives in CatalogRepository::apply2021PriceList (covered by a regression test).
$prices2021 = [];

$pdo->beginTransaction();
try {
    $rowNum = 0;
    foreach ($sh->sheetData->row as $row) {
        $rowNum++;
        if ($rowNum === 1) {
            continue;
        }
        $cells = [];
        foreach ($row->c as $c) {
            preg_match('/^([A-Z]+)/i', (string)$c['r'], $m);
            $col = strtoupper($m[1] ?? '');
            $t = (string)$c['t'];
            if ($t === 's') {
                $v = $shared[(int)$c->v] ?? '';
            } elseif ($t === 'inlineStr') {
                $v = (string)($c->is->t ?? '');
            } else {
                $v = isset($c->v) ? (string)$c->v : '';
            }
            $cells[$col] = trim($v);
        }
        $code = $cells['A'] ?? '';
        $p21 = CalculationEngine::parseNullableNumber($cells['F'] ?? null);
        if (preg_match('/^[0-9]{6,12}$/', $code) && $p21 !== null && $p21 > 0) {
            $prices2021[$code] = $p21;
        }
    }
    // Fill-only by default: never overwrite an existing 2021 price (e.g. rows awaiting owner review); --overwrite to replace.
    $updated = (new CatalogRepository($pdo))->apply2021PriceList($prices2021, !in_array('--overwrite', $argv ?? [], true))['updated'];
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $e;
}

$with2021 = (int)$pdo->query('SELECT COUNT(*) FROM contract_items WHERE price_2021 IS NOT NULL')->fetchColumn();
echo "=== IMPORTED 2021 PRICES: updated={$updated}, total_items_with_2021_price={$with2021} ===\n";
