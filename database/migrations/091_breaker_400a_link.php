<?php
declare(strict_types=1);

/**
 * MI PRO Migration 091 — coordinator 2026-12-12 (docs/reports/exit_test_gaps_analysis_2026-12-12.md, decision 3): SAP
 * material 8372001 («MCCB750VAC,400A,220/127&380/220V,W/O KEY») → 2021 item 309010503 (install an LV sub circuit breaker),
 * one row of material_item_links, status «proposed», price year 2021 only.
 *
 * Source: SEC assembly 33501 (UDSMtrlMnl2021A.xlsx rows 2837-2838: 8372001 + 309010503; replacing the breaker is assembly
 * 33502 → 309010505), and one approved statement: the approved package of order 252062016, «402    252062016.pdf»
 * (sha256 eb77d734c9748993066b50fa15607bfccc3d6c6fb4796c947357fc19b8bd13e3) — statement «بيان بالأعمال المنفذة» p4 row 9:
 * 309010503 × 1 = 129.00; material list p5 row 14: 8372001 planned 0 / actual 1.
 *
 * «proposed» = the existing rule of SmartSuggestionEngine: a tier-C card applied by a click only, never staged by
 * auto-prepare (link_unconfirmed). 2026 (308010503) has no evidence: no row. Nothing else is written (no order, no BOQ
 * line, no money; one audit event data.migration_091).
 *
 * Refuses (nothing written) when the 2021 catalog row 309010503 is missing, or 8372001 already has another non-retired
 * link of 2021 / all years.
 * Gates (else rolled back, exit 4): every order's totals unchanged; no BOQ line changes; only the one link row added.
 *
 * --dry-run (default; wins over --apply) applies, measures and rolls back; --apply commits. Idempotent.
 * Usage: php database/migrations/091_breaker_400a_link.php [--dry-run|--apply] [--confirm=APPLY-MI_PRO]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\ApplyGuard;
use MiPro\AuditLogger;
use MiPro\Database;

$argvList = $argv ?? [];
$dryRun = in_array('--dry-run', $argvList, true) || !in_array('--apply', $argvList, true);
$confirm = '';
foreach ($argvList as $a) {
    if (str_starts_with((string)$a, '--confirm=')) {
        $confirm = substr((string)$a, 10);
    }
}
$config = require $rootDir . '/config/config.php';
$dbName = (string)$config['db']['name'];
$refusal = ApplyGuard::refusal($dbName, !$dryRun, $confirm);
if ($refusal !== null) {
    fwrite(STDERR, $refusal . "\n");
    exit(1);
}
$pdo = Database::connect($config['db']);
$pdo->exec('SET SESSION group_concat_max_len = 1073741824');

const M091_EVENT = 'data.migration_091';
const M091_MATERIAL = '8372001';
const M091_DESC = 'MCCB750VAC,400A,220/127&380/220V,W/O KEY';
const M091_ITEM = '309010503';
const M091_YEAR = 2021;
const M091_RELATION = 'تركيب';
const M091_SOURCE = 'UDSMtrlMnl2021A.xlsx «تفاصيل البنود التجميعية» صف 2837–2838: تجميعة 33501 «اضافة قاطع 400أمبير» = 8372001 + 309010503 (الاستبدال: تجميعة 33502 = 309010505) · بيان معتمد 252062016 «402    252062016.pdf» ص4 صف 9: 309010503 × 1 = 129.00 · قائمة المواد ص5 صف 14: 8372001 المنفذ 1 (المخطط 0) · sha256 eb77d734c9748993066b50fa15607bfccc3d6c6fb4796c947357fc19b8bd13e3 · أمر معتمد واحد';

foreach (['material_item_links', 'contract_items', 'work_orders', 'wo_boq_items', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the earlier migrations first.\n");
        exit(1);
    }
}

$t0 = microtime(true);
$audit = new AuditLogger($pdo);
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
$totalsSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, contractor_total, consultant_total, status) ORDER BY id SEPARATOR '|')) FROM work_orders")->fetchColumn();
$boqSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, quantity, contractor_line_total, verification_state) ORDER BY id SEPARATOR '|')) FROM wo_boq_items")->fetchColumn();
$linksSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, material_code, price_year, relation, item_code, status, source) ORDER BY id SEPARATOR '|')) FROM material_item_links WHERE NOT (material_code = '" . M091_MATERIAL . "')")->fetchColumn();
$changed = 0;
$row = null;
$before = [$totalsSig(), $boqSig(), $linksSig()];
$pdo->beginTransaction();
try {
    $cat = $pdo->query("SELECT description, unit, price_2021 FROM contract_items WHERE code_2021 = '" . M091_ITEM . "' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($cat === false) {
        throw new RuntimeException('no catalog row with 2021 code ' . M091_ITEM . ' — nothing written.');
    }
    $sel = $pdo->prepare("SELECT * FROM material_item_links WHERE material_code = :mc AND price_year IN (0, :yr) AND status <> 'retired' ORDER BY id FOR UPDATE");
    $sel->execute([':mc' => M091_MATERIAL, ':yr' => M091_YEAR]);
    $have = $sel->fetchAll(PDO::FETCH_ASSOC);
    foreach ($have as $h) {
        if ((string)$h['item_code'] !== M091_ITEM || (string)$h['relation'] !== M091_RELATION || (int)$h['price_year'] !== M091_YEAR) {
            throw new RuntimeException("link #{$h['id']} of " . M091_MATERIAL . " ({$h['relation']} → {$h['item_code']}, {$h['status']}) is already there — nothing written.");
        }
        $row = $h;
    }
    if ($row === null) {
        $pdo->prepare("INSERT INTO material_item_links (material_code, material_desc, price_year, relation, item_code, item_desc, unit, price, qty_basis, qty_multiplier, status, source)
            VALUES (:mc, :md, :yr, :rel, :ic, :idesc, :unit, :price, 'بالعدد', 1, 'proposed', :src)")
            ->execute([':mc' => M091_MATERIAL, ':md' => M091_DESC, ':yr' => M091_YEAR, ':rel' => M091_RELATION, ':ic' => M091_ITEM,
                ':idesc' => (string)$cat['description'], ':unit' => (string)$cat['unit'], ':price' => $cat['price_2021'], ':src' => M091_SOURCE]);
        $changed = 1;
        $row = ['id' => (int)$pdo->lastInsertId(), 'status' => 'proposed', 'price' => $cat['price_2021'], 'item_desc' => (string)$cat['description']];
    }

    $after = [$totalsSig(), $boqSig(), $linksSig()];
    $gateFail = [];
    foreach (['order totals / status', 'BOQ lines', 'links of other materials'] as $i => $what) {
        if ($after[$i] !== $before[$i]) {
            $gateFail[] = "{$what} changed";
        }
    }
    if ($gateFail !== []) {
        throw new DomainException(implode(' ; ', $gateFail));
    }
    if ($changed > 0) {
        $audit->log(null, M091_EVENT, $adminId ?: null, 'admin', null,
            ['link_id' => (int)$row['id'], 'material' => M091_MATERIAL, 'item' => M091_ITEM, 'year' => M091_YEAR, 'status' => 'proposed', 'source' => M091_SOURCE],
            'migration 091: ربط مقترح 8372001 ← 309010503 (2021) من البيان المعتمد 252062016 — من غير فلوس');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 091 GATE FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(4);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 091 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$seconds = round(microtime(true) - $t0, 1);
$state = $changed === 0 ? 'already' : 'before';
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = ApplyGuard::migrationReportFile($reportDir, 'migration091', $dbName, $dryRun);
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 091 — ربط مقترح: المادة 8372001 ← البند 309010503 (2021)';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتقاس واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث — state={$state}";
    $L[] = '- المصدر: ' . M091_SOURCE;
    $L[] = '';
    $L[] = '| الصف | المادة | السنة | البند | الحالة | السعر |';
    $L[] = '|---|---|---|---|---|---|';
    $L[] = '| #' . (int)$row['id'] . ' | ' . M091_MATERIAL . ' | ' . M091_YEAR . ' | ' . M091_ITEM . ' ' . str_replace('|', '\|', (string)($row['item_desc'] ?? '')) . ' | ' . $row['status'] . ' | ' . (string)($row['price'] ?? '—') . ' |';
    $L[] = '';
    $L[] = '- أوامر / سطور بيان / ربط باقي المواد: ما اتغيرتش (بصمة واحدة قبل وبعد). الفلوس 0.';
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}
echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 091 on DB={$dbName}: state={$state} changed={$changed} changed_orders=0 ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
