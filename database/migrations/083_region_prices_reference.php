<?php
declare(strict_types=1);

/**
 * MI PRO Migration 083 — the 20-region prices of the owner's catalog v3, as a READ-ONLY reference (coordinator 2026-12-10,
 * docs/catalog_v3_and_trench_calc_check_2026-12-10.md «أسعار المناطق: عرض ومقارنة بس»).
 *
 * Source: the owner's page «mi_pro_2021_2026_3.html» (const DATA.schedule[].r26 / .rc21, DATA.regions), extracted to
 * database/migrations/data/083_region_prices_v3.csv (one row per price kind and code, 20 region columns; the file hash is
 * checked below). Two kinds:
 *  - contractor_2026: `code` = the 2026 item code (contract_items.item_code), r26 = the 2026 contractor price per region;
 *  - consultant_2021: `code` = the 2021 CODE (contract_items.code_2021 — the owner's rc21 sits on the number of the 2021
 *    list; joined by item_code it is wrong on renumbered codes, docs/prices2021_shift_audit_2026-12-10.md), rc21 = the 2021
 *    consultant price per region.
 * Region 1 = جدة = the price MI PRO prices with: the run checks it against contract_items (920/920 and 788/788 on mi_pro
 * 2026-12-10) and lists any difference in the report — it never changes contract_items.
 *
 * One new table ref_region_prices (CREATE TABLE IF NOT EXISTS) + its rows, each with source «ملف المالك v3 …». Nothing
 * reads it for pricing: no order, no BOQ line, no catalog price, no money (only ContractsHubRepository displays it).
 * --dry-run (the default; it wins over --apply when both are given) creates and writes nothing (it counts what an apply
 * would add / change). Idempotent: a re-run finds every row
 * with the same price → changed=0, no event; one audit data.migration_083 when rows were written.
 * Writes docs/reports/migration083_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/083_region_prices_reference.php [--dry-run|--apply]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;

const M083_TABLE = 'ref_region_prices';
const M083_SOURCE = 'ملف المالك v3 mi_pro_2021_2026_3.html';
const M083_SOURCE_SHA256 = '437620c202523d65b0d9d8ea444f54e17f679f25e56101d8da6114323edcfdd6';
const M083_DATA = '/database/migrations/data/083_region_prices_v3.csv';
const M083_DATA_SHA256 = 'f4e3c6ff28da21cb6896263f21f46f035eb4ead096b99c59296409487b92ea4b'; // the extracted CSV (refused when it differs)
const M083_KINDS = ['contractor_2026', 'consultant_2021'];

$argvList = $argv ?? [];
// --dry-run (default) wins over --apply when both are given (tests\run_tests.ps1 first-apply appends --dry-run to the step)
$dryRun = in_array('--dry-run', $argvList, true) || !in_array('--apply', $argvList, true);
$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dbName = (string)$config['db']['name'];

// ---- the data file ----
$dataPath = $rootDir . M083_DATA;
$fh = is_file($dataPath) ? fopen($dataPath, 'r') : false;
if ($fh === false) {
    fwrite(STDERR, 'REFUSED: data file missing: ' . M083_DATA . ". Nothing written.\n");
    exit(1);
}
if (hash('sha256', str_replace("\r\n", "\n", (string)file_get_contents($dataPath))) !== M083_DATA_SHA256) { // LF-normalised (a CRLF checkout = same file)
    fwrite(STDERR, 'REFUSED: ' . M083_DATA . ' hash differs from the extracted file (' . M083_DATA_SHA256 . "). Nothing written.\n");
    exit(1);
}
$header = fgetcsv($fh);
$regions = is_array($header) ? array_slice($header, 2) : [];
if (!is_array($header) || ($header[0] ?? '') !== 'price_kind' || ($header[1] ?? '') !== 'code' || count($regions) !== 20 || $regions[0] !== 'جدة') {
    fwrite(STDERR, "REFUSED: unexpected header in the data file (price_kind, code, 20 regions starting with جدة). Nothing written.\n");
    exit(1);
}
$rows = [];
$seen = [];
while (($cols = fgetcsv($fh)) !== false) {
    if ($cols === [null] || $cols === []) {
        continue;
    }
    $kind = (string)($cols[0] ?? '');
    $code = trim((string)($cols[1] ?? ''));
    if (!in_array($kind, M083_KINDS, true) || $code === '' || count($cols) !== 22) {
        fwrite(STDERR, 'REFUSED: bad data row ' . json_encode($cols, JSON_UNESCAPED_UNICODE) . ". Nothing written.\n");
        exit(1);
    }
    if (isset($seen[$kind . '|' . $code])) {
        fwrite(STDERR, "REFUSED: duplicate {$kind} {$code} in the data file. Nothing written.\n");
        exit(1);
    }
    $seen[$kind . '|' . $code] = true;
    foreach ($regions as $i => $region) {
        $v = trim((string)$cols[$i + 2]);
        if (!is_numeric($v)) {
            fwrite(STDERR, "REFUSED: non-numeric price {$kind} {$code} {$region}. Nothing written.\n");
            exit(1);
        }
        $rows[] = [$kind, $code, $i + 1, $region, round((float)$v, 4)];
    }
}
fclose($fh);

$tableExists = (bool)$pdo->query("SHOW TABLES LIKE '" . M083_TABLE . "'")->fetchColumn();
$ddl = 'CREATE TABLE IF NOT EXISTS ' . M083_TABLE . " (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    price_kind VARCHAR(20) NOT NULL COMMENT 'contractor_2026 = code is the 2026 item_code; consultant_2021 = code is the 2021 code (contract_items.code_2021)',
    code VARCHAR(40) NOT NULL,
    region_no TINYINT UNSIGNED NOT NULL COMMENT '1 = جدة (the region MI PRO prices with)',
    region VARCHAR(60) NOT NULL,
    price DECIMAL(14,4) NOT NULL,
    source VARCHAR(255) NOT NULL,
    source_sha256 CHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_region_price (price_kind, code, region_no),
    KEY idx_region_price_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='READ-ONLY reference (display / comparison only, never used for pricing) - migration 083'";

// ---- plan: what an apply adds / changes ----
$existing = [];
if ($tableExists) {
    foreach ($pdo->query('SELECT price_kind, code, region_no, price FROM ' . M083_TABLE)->fetchAll(PDO::FETCH_NUM) as $e) {
        $existing[$e[0] . '|' . $e[1] . '|' . $e[2]] = round((float)$e[3], 4);
    }
}
$toInsert = [];
$toUpdate = [];
foreach ($rows as $r) {
    $key = $r[0] . '|' . $r[1] . '|' . $r[2];
    if (!array_key_exists($key, $existing)) {
        $toInsert[] = $r;
    } elseif (abs($existing[$key] - $r[4]) > 0.00001) {
        $toUpdate[] = $r;
    }
}

// ---- check: region 1 (جدة) = the catalog price MI PRO uses (report only; contract_items is never changed) ----
$cat2026 = [];
$cat2021 = [];
foreach ($pdo->query('SELECT item_code, code_2021, contractor_price, consultant_price_2021 FROM contract_items WHERE is_active = 1')->fetchAll() as $c) {
    $cat2026[(string)$c['item_code']] = (float)$c['contractor_price'];
    if (trim((string)($c['code_2021'] ?? '')) !== '' && $c['consultant_price_2021'] !== null) {
        $cat2021[trim((string)$c['code_2021'])][] = (float)$c['consultant_price_2021'];
    }
}
$jed = ['contractor_2026' => ['ok' => 0, 'diff' => []], 'consultant_2021' => ['ok' => 0, 'diff' => []]];
foreach ($rows as $r) {
    if ($r[2] !== 1) {
        continue;
    }
    if ($r[0] === 'contractor_2026') {
        $ok = isset($cat2026[$r[1]]) && abs($cat2026[$r[1]] - $r[4]) < 0.005;
        $ok ? $jed['contractor_2026']['ok']++ : $jed['contractor_2026']['diff'][] = $r[1] . ': ملف ' . $r[4] . ' / كتالوج ' . ($cat2026[$r[1]] ?? 'مش موجود');
    } else {
        $ok = false;
        foreach ($cat2021[$r[1]] ?? [] as $p) {
            $ok = $ok || abs($p - $r[4]) < 0.005;
        }
        $ok ? $jed['consultant_2021']['ok']++ : $jed['consultant_2021']['diff'][] = $r[1] . ': ملف ' . $r[4] . ' / كتالوج ' . json_encode($cat2021[$r[1]] ?? null);
    }
}

$changed = 0;
try {
    if (!$dryRun) {
        if (!$tableExists) {
            $pdo->exec($ddl); // DDL: implicit commit — one CREATE TABLE IF NOT EXISTS
        }
        if ($toInsert !== [] || $toUpdate !== []) {
            $pdo->beginTransaction();
            $ins = $pdo->prepare('INSERT INTO ' . M083_TABLE . ' (price_kind, code, region_no, region, price, source, source_sha256)
                VALUES (:k, :c, :n, :r, :p, :s, :h)');
            foreach ($toInsert as $r) {
                $ins->execute([':k' => $r[0], ':c' => $r[1], ':n' => $r[2], ':r' => $r[3], ':p' => $r[4], ':s' => M083_SOURCE, ':h' => M083_SOURCE_SHA256]);
                $changed++;
            }
            $upd = $pdo->prepare('UPDATE ' . M083_TABLE . ' SET price = :p, region = :r, source = :s, source_sha256 = :h
                WHERE price_kind = :k AND code = :c AND region_no = :n');
            foreach ($toUpdate as $r) {
                $upd->execute([':k' => $r[0], ':c' => $r[1], ':n' => $r[2], ':r' => $r[3], ':p' => $r[4], ':s' => M083_SOURCE, ':h' => M083_SOURCE_SHA256]);
                $changed++;
            }
            $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
            (new AuditLogger($pdo))->log(null, 'data.migration_083', $ownerId > 0 ? $ownerId : null, 'system', null,
                ['table' => M083_TABLE, 'inserted' => count($toInsert), 'updated' => count($toUpdate), 'source' => M083_SOURCE, 'source_sha256' => M083_SOURCE_SHA256],
                'migration 083: أسعار الـ 20 منطقة من ملف المالك v3 كمرجع عرض ومقارنة بس (ref_region_prices) — التسعير فاضل على جدة');
            $pdo->commit();
        }
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 083 FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}

$state = !$tableExists ? 'new' : (($toInsert === [] && $toUpdate === []) ? 'already' : 'update');
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration083', $dbName, $dryRun);
if ($changed > 0 || $dryRun || !is_file($reportFile)) {
    $kindsCount = array_count_values(array_map(static fn(array $r): string => $r[0], array_filter($rows, static fn(array $r): bool => $r[2] === 1)));
    $L = ['# Migration 083 — أسعار الـ 20 منطقة (مرجع عرض ومقارنة بس)', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (ولا حاجة اتعملت)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- المصدر: ' . M083_SOURCE . ' (SHA-256 `' . M083_SOURCE_SHA256 . '`)، ومستخرج في `' . ltrim(M083_DATA, '/') . '`.',
        '- جدول `' . M083_TABLE . '`: ' . ($tableExists ? 'موجود من قبل' : ($dryRun ? 'هيتعمل في التطبيق' : 'اتعمل')) . '. سطور الملف: '
            . count($rows) . ' (' . ($kindsCount['contractor_2026'] ?? 0) . ' بند مقاول 2026 × 20، و' . ($kindsCount['consultant_2021'] ?? 0) . ' كود استشاري 2021 × 20).',
        '- ' . ($dryRun ? 'هيتضاف' : 'اتضاف') . ': ' . count($toInsert) . ' · ' . ($dryRun ? 'هيتعدّل' : 'اتعدّل') . ': ' . count($toUpdate) . ' · الحالة: ' . $state . '.',
        '- جدة (المنطقة 1) = سعر الكتالوج: مقاول 2026 ' . $jed['contractor_2026']['ok'] . ' / ' . ($kindsCount['contractor_2026'] ?? 0)
            . '، واستشاري 2021 بكود 2021 ' . $jed['consultant_2021']['ok'] . ' / ' . ($kindsCount['consultant_2021'] ?? 0) . '.',
        '- ولا أمر، ولا بند، ولا سعر في الكتالوج، ولا فلوس: الجدول للعرض بس، والتسعير فاضل على جدة.', ''];
    foreach ($jed as $k => $j) {
        if ($j['diff'] !== []) {
            $L[] = '## جدة ≠ الكتالوج (' . $k . '): ' . count($j['diff']);
            foreach (array_slice($j['diff'], 0, 50) as $d) {
                $L[] = '- ' . $d;
            }
            $L[] = '';
        }
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}
echo ($dryRun ? 'DRY-RUN' : 'APPLIED') . ' migration 083 DB=' . $dbName . ': state=' . $state . ' insert=' . count($toInsert) . ' update=' . count($toUpdate)
    . ' changed=' . $changed . ' jeddah_2026=' . $jed['contractor_2026']['ok'] . ' jeddah_c2021=' . $jed['consultant_2021']['ok'] . " changed_orders=0\n";
echo 'report: ' . $reportFile . "\n";
exit(0);
