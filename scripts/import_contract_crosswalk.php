<?php
declare(strict_types=1);

/**
 * Idempotently adds code_2021 and consultant_price_2021 to contract_items
 * and imports the official 1,010-row 2021<->2026 crosswalk + 788 exact 2021
 * consultant rates + 895 exact 2026 consultant rates from official contract tables.
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/src/Database.php';
require_once $rootDir . '/src/CatalogRepository.php';

use MiPro\CatalogRepository;
use MiPro\Database;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);

$jsonPath = $rootDir . '/storage/contract_crosswalk.json';
if (!is_file($jsonPath)) {
    fwrite(STDERR, "ERROR: Missing {$jsonPath}\n");
    exit(1);
}
$data = json_decode((string)file_get_contents($jsonPath), true);
if (!is_array($data)) {
    fwrite(STDERR, "ERROR: Invalid JSON\n");
    exit(1);
}

// 1. Additive schema columns on contract_items
$cols = array_column($pdo->query('DESCRIBE contract_items')->fetchAll(), 'Field');
if (!in_array('code_2021', $cols, true)) {
    $pdo->exec('ALTER TABLE contract_items ADD COLUMN code_2021 VARCHAR(40) NULL DEFAULT NULL AFTER item_code');
    $pdo->exec('CREATE INDEX idx_contract_items_code2021 ON contract_items (code_2021)');
}
if (!in_array('consultant_price_2021', $cols, true)) {
    $pdo->exec('ALTER TABLE contract_items ADD COLUMN consultant_price_2021 DECIMAL(14,4) NULL DEFAULT NULL AFTER consultant_price');
}

// 2. Apply crosswalk (code_2026 -> code_2021)
$cw = $data['crosswalk_26_to_21'] ?? [];
$updCw = $pdo->prepare('UPDATE contract_items SET code_2021 = :c21 WHERE item_code = :c26');
$cwUpdated = 0;
foreach ($cw as $c26 => $c21) {
    $updCw->execute([':c21' => (string)$c21, ':c26' => (string)$c26]);
    $cwUpdated += $updCw->rowCount();
}

// 3. Apply exact 2021 consultant rates (match on item_code OR code_2021)
$c21Map = $data['consultant_2021'] ?? [];
// P0-2/B root-cause fix: a 2021 rate is keyed by code_2021 only (matching item_code hit a different, renumbered item).
$updC21 = $pdo->prepare('UPDATE contract_items SET consultant_price_2021 = :p WHERE code_2021 = :c2');
$c21Updated = 0;
foreach ($c21Map as $code => $price) {
    $sCode = (string)$code;
    $updC21->execute([':p' => round((float)$price, 4), ':c2' => $sCode]);
    $c21Updated += $updC21->rowCount();
}

// 3b. A 2021 item without a Cnslt21 rate: the 2021 rate × its 2021 contractor price (owner 2026-12-09 — the consultant
//     price is a percentage of the contractor price; Cnslt21 = 12 % on all 788 listed items), 0 for the no-consultant groups
//     (CatalogRepository::isNoConsultantGroup: lab, survey 101 / 102, services 401, 801000001-4, 900000001 — owner
//     «القايمة الرسمية = صفر»). Only where it is NULL and the 2021 contractor price is known; never another year's price.
$c21Derived = $pdo->prepare('UPDATE contract_items SET consultant_price_2021 = :p WHERE id = :id AND consultant_price_2021 IS NULL');
$c21DerivedCount = 0;
foreach ($pdo->query("SELECT id, item_code, code_2021, price_2021, category FROM contract_items
    WHERE consultant_price_2021 IS NULL AND price_2021 IS NOT NULL AND code_2021 IS NOT NULL AND code_2021 <> ''")->fetchAll() as $c21Row) {
    $c21Derived->execute([':id' => (int)$c21Row['id'], ':p' => CatalogRepository::isNoConsultantGroup((string)$c21Row['code_2021'], 2021, $c21Row)
        ? 0.0 : round((float)$c21Row['price_2021'] * CatalogRepository::CONSULTANT_RATE_2021, 4)]);
    $c21DerivedCount += $c21Derived->rowCount();
}

// 4. Fill any missing 2026 consultant rates from عقد الأستشاري (non-destructive: only where NULL or 0)
$c26Map = $data['consultant_2026'] ?? [];
$updC26 = $pdo->prepare('UPDATE contract_items SET consultant_price = :p WHERE item_code = :c AND (consultant_price IS NULL OR consultant_price = 0)');
$c26Updated = 0;
foreach ($c26Map as $code => $price) {
    if (in_array((string)$code, CatalogRepository::CONSULTANT_2026_OFFICIAL_ZERO, true)) {
        continue; // an explicit 0 of the official list stays 0 (306010006: «عقد الأستشاري» 10.3, Cnslt26 0 — «القايمة الرسمية = صفر»)
    }
    $updC26->execute([':p' => round((float)$price, 4), ':c' => (string)$code]);
    $c26Updated += $updC26->rowCount();
}

$stats = $pdo->query("
    SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN code_2021 IS NOT NULL AND code_2021 <> '' THEN 1 ELSE 0 END) AS with_code_2021,
        SUM(CASE WHEN consultant_price_2021 IS NOT NULL AND consultant_price_2021 > 0 THEN 1 ELSE 0 END) AS with_c21_price
    FROM contract_items
")->fetch();

echo "CONTRACT CROSSWALK IMPORT OK: total={$stats['total']}, with_code_2021={$stats['with_code_2021']}, with_c21_price={$stats['with_c21_price']}, c26_backfilled={$c26Updated}, c21_derived_12pct={$c21DerivedCount}\n";
