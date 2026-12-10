<?php
declare(strict_types=1);

/**
 * MI PRO — Real SEC Unified Contract 2026 & Alsahly Reference Importer
 * Imports:
 *  1. Official SEC Unified Contract 2026 Contractor Items (الخدمات + العقد الموحد)
 *  2. Official SEC Consultant Supervision Prices (عقد الأستشاري) merged by item code
 *  3. Official SEC Materials Catalog (المواد)
 *  4. Official SEC Contracts List (أرقام العقود)
 *  5. Active Alsahly Work Orders from التقرير التشغيلي الموحد + Real BOQ for WO 252042997
 */

$root = dirname(__DIR__);
require_once $root . '/src/Database.php';
require_once $root . '/src/Security.php';
require_once $root . '/src/Helpers.php';
require_once $root . '/src/CatalogRepository.php';
require_once $root . '/src/BoqRepository.php';
require_once $root . '/src/WorkOrderRepository.php';
require_once $root . '/src/RulesEngine.php';

use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\Helpers;
use MiPro\RulesEngine;
use MiPro\WorkOrderRepository;

$config = require $root . '/config/config.php';
$pdo = Database::connect($config['db']);

// Apply schema & additive migrations cleanly
$schemaSql = (string)file_get_contents($root . '/database/schema.sql');
$schemaSql = preg_replace('/^\s*--.*$/m', '', $schemaSql) ?? $schemaSql;
foreach (array_filter(array_map('trim', explode(';', $schemaSql))) as $sql) {
    if ($sql !== '') {
        $pdo->exec($sql);
    }
}

$colVer = $pdo->query("SHOW COLUMNS FROM work_orders LIKE 'version_no'")->fetch();
if (!$colVer) {
    $pdo->exec("ALTER TABLE work_orders ADD COLUMN version_no INT UNSIGNED NOT NULL DEFAULT 1 AFTER status");
}
$colDept = $pdo->query("SHOW COLUMNS FROM work_orders LIKE 'department'")->fetch();
if (!$colDept) {
    $pdo->exec("ALTER TABLE work_orders ADD COLUMN department VARCHAR(80) NOT NULL DEFAULT '' AFTER location");
}
// Widen category column on contract_items if created earlier as VARCHAR(100)
$pdo->exec("ALTER TABLE contract_items MODIFY COLUMN category VARCHAR(150) NOT NULL DEFAULT 'عام'");

$adminId = (int)$pdo->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn();

function readXlsxNamedSheet(string $path, string $targetName): array
{
    if (!is_file($path)) {
        return [];
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return [];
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
                    foreach ($si->r as $r) {
                        $t .= (string)$r->t;
                    }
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
            if (trim((string)$sh['name']) === trim($targetName)) {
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
        return [];
    }

    $xml = $zip->getFromName($targetFile);
    $zip->close();
    if ($xml === false) {
        return [];
    }

    $sh = @simplexml_load_string($xml);
    if (!$sh || !isset($sh->sheetData)) {
        return [];
    }

    $rows = [];
    foreach ($sh->sheetData->row as $row) {
        $cells = [];
        $max = -1;
        foreach ($row->c as $c) {
            $ref = (string)$c['r'];
            preg_match('/^([A-Z]+)/i', $ref, $m);
            $letters = strtoupper($m[1] ?? 'A');
            $col = 0;
            for ($i = 0; $i < strlen($letters); $i++) {
                $col = $col * 26 + (ord($letters[$i]) - ord('A') + 1);
            }
            $col--;
            if ($col > $max) {
                $max = $col;
            }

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
        if ($max >= 0) {
            $arr = [];
            for ($i = 0; $i <= $max; $i++) {
                $arr[] = $cells[$i] ?? '';
            }
            $rows[] = $arr;
        }
    }

    return $rows;
}

// Locate real reference files
$boqPath = 'G:\\ملفاتي\\جدول الكميات والمواصفات لأمر العمل.xlsx';
$alsahlyDir = 'C:\\Users\\ibrha\\OneDrive\\Alsahly';
$calc2026Path = '';
$opsReportPath = '';

if (is_dir($alsahlyDir)) {
    foreach (scandir($alsahlyDir) ?: [] as $f) {
        if (str_contains($f, '2026') && str_contains($f, 'حساب') && str_ends_with($f, '.xlsx')) {
            $calc2026Path = $alsahlyDir . DIRECTORY_SEPARATOR . $f;
        }
        if (str_contains($f, 'التقرير_التشغيلي_الموحد') && str_ends_with($f, '.xlsx')) {
            $opsReportPath = $alsahlyDir . DIRECTORY_SEPARATOR . $f;
        }
    }
}

// -------------------------------------------------------------------------
// 1. Load Consultant Prices Map from عقد الأستشاري
// -------------------------------------------------------------------------
$consultantPrices = [];
$noConsultantLine = [];
$derivedConsultant = [];
// An item without a line in «عقد الأستشاري» takes the year's rate × the contractor price (owner 2026-12-09: the consultant
// price is a percentage of the contractor price; 2026 = 8 %, CatalogRepository::CONSULTANT_RATE_2026_NO_LINE); a «%»
// item keeps consultant = contractor (as the list does for 802000001 / 301010307 / 301010308). Never 0 by default, never
// the contractor price of a priced item. --rate-2026=<x> overrides the rate; --rate-2026=none = no rate: the row keeps its
// current consultant price (a new row gets the column default) and is reported as pending.
$rate2026 = CatalogRepository::CONSULTANT_RATE_2026_NO_LINE;
foreach ($argv ?? [] as $arg) {
    if (str_starts_with((string)$arg, '--rate-2026=')) {
        $v = substr((string)$arg, 12);
        if ($v !== 'none' && (!is_numeric($v) || (float)$v <= 0 || (float)$v > 1)) {
            fwrite(STDERR, "--rate-2026 must be a number in (0, 1] or none\n");
            exit(1);
        }
        $rate2026 = $v === 'none' ? null : (float)$v;
    }
}
// Owner decision 2026-12-09 «القايمة الرسمية = صفر»: the official per-item 2026 list Cnslt26.csv (horus-maqawelona
// csv_export) comes first — an explicit 0 there stays 0 (306010006: «عقد الأستشاري» says 10.3, Cnslt26 0). Without the
// file, CatalogRepository::CONSULTANT_2026_OFFICIAL_ZERO keeps those zeros. --cnslt26=<path> overrides the default path.
$cnslt26Path = 'C:\\Users\\ibrha\\OneDrive\\horus-maqawelona-fresh\\csv_export\\Cnslt26.csv';
foreach ($argv ?? [] as $arg) {
    if (str_starts_with((string)$arg, '--cnslt26=')) {
        $cnslt26Path = substr((string)$arg, 10);
    }
}
$cnslt26 = [];
if (is_file($cnslt26Path) && ($fh = fopen($cnslt26Path, 'rb')) !== false) {
    while (($cr = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        $code = trim((string)preg_replace('/^\xEF\xBB\xBF/', '', (string)($cr[0] ?? '')));
        $v = str_replace(',', '', trim((string)end($cr)));
        if (preg_match('/^\d{9}$/', $code) === 1 && is_numeric($v)) {
            $cnslt26[$code] = round((float)$v, 4);
        }
    }
    fclose($fh);
    echo 'Loaded ' . count($cnslt26) . " official 2026 consultant prices from Cnslt26.csv.\n";
}
/** @return array{0:float, 1:bool} the consultant price and whether it is written */
$consultantFor = static function (string $code, float $cPrice, string $unit, string $category = '') use (&$consultantPrices, &$noConsultantLine, &$derivedConsultant, $rate2026, &$calc2026Path, $cnslt26): array {
    if (isset($cnslt26[$code])) {
        return [$cnslt26[$code], true];
    }
    if (in_array($code, CatalogRepository::CONSULTANT_2026_OFFICIAL_ZERO, true)) {
        $derivedConsultant[$code] = 'official list: explicit 0 (Cnslt26, owner «القايمة الرسمية = صفر»)';
        return [0.0, true];
    }
    if (isset($consultantPrices[$code])) {
        return [$consultantPrices[$code], true];
    }
    if (CatalogRepository::isNoConsultantGroup($code, 2026, ['category' => $category])) {
        $derivedConsultant[$code] = 'no-consultant group (lab / tests / survey / services / distance / 900000001): 0 (owner 2026-12-09)';
        return [0.0, true];
    }
    if ($calc2026Path !== '' && trim($unit) === '%') {
        $derivedConsultant[$code] = 'consultant = contractor (% item)';
        return [$cPrice, true];
    }
    if ($calc2026Path !== '' && $rate2026 !== null) {
        $derivedConsultant[$code] = 'derived: ' . ($rate2026 * 100) . '% × contractor 2026';
        return [round($cPrice * $rate2026, 2), true];
    }
    $noConsultantLine[$code] = true;
    return [0.0, false];
};
if ($calc2026Path !== '') {
    $cRows = readXlsxNamedSheet($calc2026Path, 'عقد الأستشاري');
    for ($i = 1; $i < count($cRows); $i++) {
        $code = trim((string)($cRows[$i][0] ?? ''));
        $price = CatalogRepository::parseNumber((string)($cRows[$i][2] ?? '0'));
        if ($code !== '' && preg_match('/^[0-9]{6,12}$/', $code) && $price > 0) {
            $consultantPrices[$code] = round($price, 4); // DECIMAL(14,4) since migration 038 (301010310 = 0.075)
        }
    }
    echo "Loaded " . count($consultantPrices) . " real consultant supervision prices from عقد الأستشاري.\n";
}

// -------------------------------------------------------------------------
// 2. Import Official SEC Unified Contract 2026 Catalog (الخدمات + العقد الموحد)
// -------------------------------------------------------------------------
$catRepo = new CatalogRepository($pdo);
$catalogCount = 0;

if (is_file($boqPath)) {
    $svcRows = readXlsxNamedSheet($boqPath, 'الخدمات');
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            INSERT INTO contract_items (
                item_code, description, unit, category,
                contractor_price, consultant_price, wo_types, is_active
            ) VALUES (
                :code, :desc, :unit, :cat, :c_price, :s_price, '*', 1
            )
            ON DUPLICATE KEY UPDATE
                description = VALUES(description),
                unit = VALUES(unit),
                category = VALUES(category),
                contractor_price = VALUES(contractor_price),
                consultant_price = IF(:has_s = 1, VALUES(consultant_price), consultant_price),
                is_active = 1
        ");

        for ($i = 1; $i < count($svcRows); $i++) {
            $row = $svcRows[$i];
            $code = trim((string)($row[0] ?? ''));
            $category = trim((string)($row[1] ?? '')) ?: 'عام';
            $shortDesc = trim((string)($row[2] ?? ''));
            $uom = trim((string)($row[4] ?? ''));
            $price = CatalogRepository::parseNumber((string)($row[7] ?? '0'));

            // Skip section headers that have no UOM and zero price
            if ($code === '' || $shortDesc === '' || ($uom === '' && $price <= 0)) {
                continue;
            }
            if (!preg_match('/^[A-Z0-9\-]{2,30}$/i', $code)) {
                continue;
            }

            $cPrice = round(max(0.0, $price), 2);
            // the consultant price: «عقد الأستشاري», else the year's rate ($consultantFor) — never the contractor price of a
            // priced item (docs/audit_102000003_prices_2026-12-09.md); no rate = the row keeps its consultant price
            [$sPrice, $hasS] = $consultantFor($code, $cPrice, $uom, $category);

            $stmt->execute([
                ':code'    => Helpers::strSub($code, 0, 40),
                ':desc'    => Helpers::strSub($shortDesc, 0, 500),
                ':unit'    => Helpers::strSub($uom ?: 'EA', 0, 40),
                ':cat'     => Helpers::strSub($category, 0, 150),
                ':c_price' => $cPrice,
                ':s_price' => $sPrice,
                ':has_s'   => $hasS ? 1 : 0,
            ]);
            $catalogCount++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    echo "Imported {$catalogCount} real SEC Unified Contract items from الخدمات.\n";
}

// Supplement with any additional priced items from العقد الموحد sheet in Calc2026
if ($calc2026Path !== '') {
    $uRows = readXlsxNamedSheet($calc2026Path, 'العقد الموحد');
    $added2 = 0;
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            INSERT IGNORE INTO contract_items (
                item_code, description, unit, category,
                contractor_price, consultant_price, wo_types, is_active
            ) VALUES (
                :code, :desc, :unit, 'العقد الموحد 2026', :c_price, :s_price, '*', 1
            )
        ");
        for ($i = 1; $i < count($uRows); $i++) {
            $code = trim((string)($uRows[$i][0] ?? ''));
            $desc = trim((string)($uRows[$i][1] ?? ''));
            $unit = trim((string)($uRows[$i][2] ?? '')) ?: 'EA';
            $price = CatalogRepository::parseNumber((string)($uRows[$i][3] ?? '0'));
            if (!preg_match('/^[0-9]{6,12}$/', $code) || $desc === '' || $price <= 0) {
                continue;
            }
            [$sPrice] = $consultantFor($code, round($price, 2), $unit); // a new row only (INSERT IGNORE)
            $stmt->execute([
                ':code'    => $code,
                ':desc'    => Helpers::strSub($desc, 0, 500),
                ':unit'    => Helpers::strSub($unit, 0, 40),
                ':c_price' => round($price, 2),
                ':s_price' => $sPrice,
            ]);
            if ($stmt->rowCount() > 0) {
                $added2++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    echo "Supplemented {$added2} additional items from العقد الموحد.\n";
}
if ($derivedConsultant !== []) {
    ksort($derivedConsultant);
    echo 'Items with NO line in عقد الأستشاري, consultant price from the rate: ' . count($derivedConsultant) . ' - '
        . implode(', ', array_map(static fn(string $c, string $how): string => "{$c} ({$how})", array_keys($derivedConsultant), $derivedConsultant)) . "\n";
}
if ($noConsultantLine !== []) {
    ksort($noConsultantLine);
    echo 'Items with NO line in عقد الأستشاري and no rate (consultant price pending, row kept as it is): '
        . count($noConsultantLine) . ' - ' . implode(', ', array_keys($noConsultantLine)) . "\n";
}

// -------------------------------------------------------------------------
// 3. Import Official SEC Materials Catalog (المواد) & Contracts (أرقام العقود)
// -------------------------------------------------------------------------
if (is_file($boqPath)) {
    $matRows = readXlsxNamedSheet($boqPath, 'المواد');
    $matCount = 0;
    $mStmt = $pdo->prepare("
        INSERT INTO sec_materials_catalog (material_code, description, unit, unit_price)
        VALUES (:code, :desc, :unit, :price)
        ON DUPLICATE KEY UPDATE description = VALUES(description), unit = VALUES(unit), unit_price = VALUES(unit_price)
    ");
    for ($i = 1; $i < count($matRows); $i++) {
        $code = trim((string)($matRows[$i][0] ?? ''));
        $desc = trim((string)($matRows[$i][1] ?? ''));
        $unit = trim((string)($matRows[$i][2] ?? '')) ?: 'EA';
        $price = CatalogRepository::parseNumber((string)($matRows[$i][3] ?? '0'));
        if ($code === '' || $desc === '') {
            continue;
        }
        $mStmt->execute([
            ':code'  => Helpers::strSub($code, 0, 60),
            ':desc'  => Helpers::strSub($desc, 0, 500),
            ':unit'  => Helpers::strSub($unit, 0, 40),
            ':price' => round(max(0.0, $price), 2),
        ]);
        $matCount++;
    }
    echo "Imported {$matCount} real SEC materials into sec_materials_catalog.\n";

    $conRows = readXlsxNamedSheet($boqPath, 'أرقام العقود');
    $conCount = 0;
    $cStmt = $pdo->prepare("
        INSERT INTO sec_contracts (contractor_name, contractor_code, contract_no)
        VALUES (:name, :ccode, :cno)
        ON DUPLICATE KEY UPDATE contractor_name = VALUES(contractor_name), contractor_code = VALUES(contractor_code)
    ");
    for ($i = 1; $i < count($conRows); $i++) {
        $name = trim((string)($conRows[$i][1] ?? ''));
        $ccode = trim((string)($conRows[$i][2] ?? ''));
        $cno = trim((string)($conRows[$i][3] ?? ''));
        if ($name === '' || $cno === '') {
            continue;
        }
        $cStmt->execute([
            ':name'  => Helpers::strSub($name, 0, 200),
            ':ccode' => Helpers::strSub($ccode, 0, 40),
            ':cno'   => Helpers::strSub($cno, 0, 60),
        ]);
        $conCount++;
    }
    // Ensure Alsahly contract 4400023690 is present
    $cStmt->execute([
        ':name'  => 'مؤسسة السهلي للمقاولات',
        ':ccode' => '45911',
        ':cno'   => '4400023690',
    ]);
    echo "Imported {$conCount} real SEC contracts into sec_contracts.\n";
}

// -------------------------------------------------------------------------
// 4. Import Real Active Alsahly Work Orders from المنفذ كامل وبدون فوتره
// -------------------------------------------------------------------------
$woRepo = new WorkOrderRepository($pdo);
$boqRepo = new BoqRepository($pdo);
$rules = new RulesEngine($pdo);

$importedWos = 0;
if ($opsReportPath !== '') {
    $unbilled = readXlsxNamedSheet($opsReportPath, 'المنفذ كامل وبدون فوتره');
    for ($i = 1; $i < count($unbilled); $i++) {
        $row = $unbilled[$i];
        $branch = trim((string)($row[1] ?? 'جدة'));
        $dept   = trim((string)($row[2] ?? ''));
        $woType = trim((string)($row[3] ?? ''));
        $woNum  = preg_replace('/[^0-9]/', '', trim((string)($row[4] ?? ''))) ?? '';
        $rawSt  = trim((string)($row[7] ?? ''));

        if ($woNum === '' || $woType === '' || $woRepo->existsByWoNumber($woNum)) {
            continue;
        }

        $mappedStatus = 'review';
        if (str_contains($rawSt, 'معتمد')) {
            $mappedStatus = 'approved';
        } elseif (str_contains($rawSt, 'مرفق')) {
            $mappedStatus = 'ready';
        }

        $location = trim($branch . ($dept !== '' ? ' — ' . $dept : ''));
        $newId = $woRepo->create([
            'wo_number'   => $woNum,
            'wo_type'     => Helpers::strSub($woType, 0, 20),
            'contract_no' => '4400023690',
            'location'    => Helpers::strSub($location, 0, 255),
        ], $adminId);

        if ($dept !== '') {
            $pdo->prepare('UPDATE work_orders SET department = :d WHERE id = :id')
                ->execute([':d' => Helpers::strSub($dept, 0, 80), ':id' => $newId]);
        }

        if ($mappedStatus !== 'review') {
            try {
                $woRepo->changeStatus($newId, 'review', $mappedStatus, $adminId, 'حالة مستوردة من التقرير التشغيلي الموحد (' . $rawSt . ')');
            } catch (\DomainException $e) { // batch 29: a new order has no BOQ line yet — it stays «review», never «ready» empty
                echo "  WO {$woNum}: stays review ({$e->getMessage()})\n";
            }
        }
        $rules->evaluate($newId);
        $importedWos++;
        if ($importedWos >= 40) {
            break;
        }
    }
    echo "Imported {$importedWos} real Alsahly active work orders from التقرير التشغيلي الموحد.\n";
}

// -------------------------------------------------------------------------
// 5. Populate Real BOQ for WO 252042997 (from Official SEC Master Sheet)
// -------------------------------------------------------------------------
$wo252 = $pdo->query("SELECT id FROM work_orders WHERE wo_number = '252042997' LIMIT 1")->fetchColumn();
if ($wo252) {
    $wo252Id = (int)$wo252;
    $existingBoq = (int)$pdo->query("SELECT COUNT(*) FROM wo_boq_items WHERE work_order_id = {$wo252Id}")->fetchColumn();
    if ($existingBoq === 0) {
        $realItems = [
            ['301010213', 6118.50, 'حفرية اسفلتية كابل جهد متوسط (1)'],
            ['301010101', 1.00,    'حفرية ترابية (1-3) كابل جهد منخفض'],
            ['301010204', 1.00,    'حفرية ترابية لعدد (4) كابل جهد متوسط'],
            ['301010301', 0.48,    'حفرية ترابية إضافية بالمتر المكعب'],
            ['306010001', 2447.40, 'إعادة اسفلت الشوارع الرئيسية / الفرعية'],
            ['306010004', 44155.80,'كشط وإعادة السفلتة باستخدام الفرادة'],
            ['306020003', 2.20,    'توريد وتركيب بلاط أرصفة خرساني'],
            ['306020012', 2.20,    'توريد المواد وإعادة إصلاح بردورات الأرصفة'],
            ['304010202', 6136.00, 'تمديد كابل جهد متوسط 500 مم2'],
            ['305020102', 8.00,    'لحامات الجهد المتوسط 13.8 ك.ف (500 مم2)'],
        ];
        // the consultant price follows the order's contract (CatalogRepository::resolveConsultantPriceForOrder: a % of
        // the contractor price per year, lab 0, no consultant at all before the 2021 unified contract)
        $wo252Row = $pdo->query("SELECT contract_no, price_year FROM work_orders WHERE id = {$wo252Id}")->fetch(PDO::FETCH_ASSOC) ?: [];
        foreach ($realItems as [$code, $qty, $note]) {
            $ci = $catRepo->findByCode($code);
            if ($ci !== null) {
                $boqRepo->addItem($wo252Id, [
                    'contract_item_id'      => (int)$ci['id'],
                    'item_code'             => (string)$ci['item_code'],
                    'description'           => (string)$ci['description'],
                    'unit'                  => (string)$ci['unit'],
                    'quantity'              => $qty,
                    'contractor_unit_price' => (float)$ci['contractor_price'],
                    'consultant_unit_price' => CatalogRepository::resolveConsultantPriceForOrder($ci, $wo252Row) ?? 0.0,
                    'source'                => 'calc_excel',
                    'notes'                 => $note,
                ], $adminId);
            }
        }
        $rules->evaluate($wo252Id);
        $updated252 = $woRepo->findById($wo252Id);
        echo "Populated real BOQ for WO 252042997: items={$updated252['items_count']}, contractor={$updated252['contractor_total']} SAR, consultant={$updated252['consultant_total']} SAR.\n";
    }
}

$totalCatalog = (int)$pdo->query('SELECT COUNT(*) FROM contract_items')->fetchColumn();
$totalWos = (int)$pdo->query('SELECT COUNT(*) FROM work_orders')->fetchColumn();
echo "=== IMPORT COMPLETE: contract_items={$totalCatalog}, work_orders={$totalWos} ===\n";
