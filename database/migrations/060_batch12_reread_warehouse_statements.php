<?php
declare(strict_types=1);

/**
 * MI PRO Migration 060 (batch 12) — read the stored warehouse statements («تقرير موازنة مواد امر عمل / بيان المستودع»)
 * again, cell by cell, and fill «كمية المستودع / ISSUED» from them (owner 2026-12-09, order 262089911: «رجع النموذج زي
 * الاول وفيه الكميات فقط وكل كمية من مصدرها»).
 * Why: the whole-page OCR of a low-resolution statement screenshot read 3 of the 31 rows of 262089911 المستودع.jpeg
 * (document 64), so the materials tab said «لا يوجد بيان مستودع مرفق» while the statement is attached. The statement is now
 * read cell by cell (scripts/extract_pdf.py «WAREHOUSE GRID», OcrService::warehouseGridText) and parsed by
 * OcrService::parseWarehouseReportScreen with the same identity check (المتبقي = المصروف − المستخدم − الرجيع): a row that
 * does not add up, or a cell that was not read, gives no value — never a guess.
 *   1. Every document not deleted whose stored OCR text is a warehouse statement (parseWarehouseReportScreen finds a row,
 *      or the text names the statement) and has no grid block yet: the grid block is read from its file and APPENDED to the
 *      stored text (the old text is kept as it was; the audit row holds the before / after length and rows read); its
 *      items (detectEntities) are read again.
 *   2. The orders of those documents: the same plan as auto-prepare and migration 035 (MaterialScreenFill::plan on the
 *      existing rows — PLANNED only where empty, ISSUED = the statement's «المستخدم بالموقع» only, a person's / SAP value
 *      is never moved; a UDS value in ISSUED is archived first, wo_materials_archive, migration '060'). A code the
 *      statement has and the order does not is listed, not added.
 * Approved / locked orders are refused (listed, unchanged). When the change moves what the rules count, the order's totals
 * are recalculated and its rules evaluated. The contractor / consultant total of EVERY order must stay the same: if one
 * would change, nothing is written (rolled back). One transaction. Applied once (audit data.migration_060): a re-run writes
 * nothing; a document that already has a grid block is not read again. --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration060_<db>_<dryrun|apply>.md (rows read per document before / after, every changed cell).
 * Needs Python + PyMuPDF + Pillow + numpy + Tesseract (eng) on the machine that runs it (the same as document OCR).
 * Usage: php database/migrations/060_batch12_reread_warehouse_statements.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\MaterialScreenFill;
use MiPro\OcrService;
use MiPro\RulesEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M060_REASON = 'بيان المستودع اتقرا تاني خلية خلية (الدفعة 12، المالك 2026-12-09): كمية المستودع ← عمود المستخدم بالموقع في بيان المستودع، وكل كمية من مصدرها';
const M060_WATCH = [4, 16, 74, 172, 173];

$totals = static function (int $id) use ($pdo): array {
    $o = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $o->execute([':id' => $id]);
    $row = $o->fetch(PDO::FETCH_ASSOC) ?: ['contractor_total' => null, 'consultant_total' => null];
    return ['contractor' => round((float)$row['contractor_total'], 2), 'consultant' => round((float)$row['consultant_total'], 2)];
};
$allTotals = static fn(): array => array_map(static fn(array $t): array => [round((float)$t['contractor_total'], 2), round((float)$t['consultant_total'], 2)],
    array_column($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), null, 'id'));
$whLike = static fn(string $t): bool => OcrService::parseWarehouseReportScreen($t) !== []
    || preg_match('/(?:موازن[ةه]\s*مواد|TOTAL\s+[89]\d{6})/u', $t) === 1;

$r = ['state' => '', 'docs' => [], 'orders' => [], 'refused' => [], 'refused_docs' => [], 'watch' => [], 'totals_changed' => []];
$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);
$docRepo = new DocumentRepository($pdo, $rootDir);
$ocr = new OcrService($pdo);

$pdo->beginTransaction();
try {
    $done = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_060'")->fetchColumn();
    $r['state'] = $done > 0 ? 'already' : 'before';
    foreach (M060_WATCH as $w) {
        $r['watch'][$w] = ['before' => $totals($w), 'after' => null];
    }
    $allBefore = $allTotals();
    if ($r['state'] === 'before') {
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        // ---- 1. the stored statements, read again cell by cell
        $rows = $pdo->query("SELECT o.id AS ocr_id, o.work_order_id, o.document_id, o.extracted_text, d.*
            FROM wo_ocr_results o INNER JOIN wo_documents d ON d.id = o.document_id AND d.deleted_at IS NULL
            ORDER BY o.work_order_id, o.document_id")->fetchAll(PDO::FETCH_ASSOC);
        $upd = $pdo->prepare('UPDATE wo_ocr_results SET extracted_text = :t, extracted_items_json = :j WHERE id = :id');
        $orders = [];
        foreach ($rows as $o) {
            $text = (string)$o['extracted_text'];
            if (!$whLike($text) || str_contains($text, OcrService::WAREHOUSE_GRID_HEADER)) {
                continue;
            }
            $ext = strtolower(pathinfo((string)$o['stored_name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'pdf'], true)) {
                continue;
            }
            $lockQ = $pdo->prepare("SELECT (w.status = 'approved') + (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = w.id)
                + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = w.id AND collection_status <> 'pending') FROM work_orders w WHERE w.id = :id");
            $lockQ->execute([':id' => (int)$o['work_order_id']]);
            if ((int)$lockQ->fetchColumn() > 0) { // reviewer batch 12 M3: approved / locked = listed, nothing written
                $r['refused_docs'][] = ['doc' => (int)$o['document_id'], 'wo' => (int)$o['work_order_id'], 'name' => (string)$o['original_name']];
                continue;
            }
            $path = $docRepo->getFilePath($o);
            $before = OcrService::parseWarehouseReportScreen($text);
            $entry = ['doc' => (int)$o['document_id'], 'wo' => (int)$o['work_order_id'], 'name' => (string)$o['original_name'],
                'file' => is_file($path), 'rows_before' => $before, 'rows_after' => $before, 'grid_lines' => 0, 'written' => false];
            $grid = is_file($path) ? $ocr->warehouseGridText($path) : '';
            if ($grid !== '') {
                $newText = $text . "\n" . $grid;
                $entry['grid_lines'] = substr_count($grid, 'WHGRID|');
                $entry['rows_after'] = OcrService::parseWarehouseReportScreen($newText);
                $items = $ocr->detectEntities($newText)['items'];
                $upd->execute([':t' => $newText, ':j' => json_encode($items, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), ':id' => (int)$o['ocr_id']]);
                $entry['written'] = true;
                $orders[(int)$o['work_order_id']] = true;
                $ok = static fn(array $rs): int => count(array_filter($rs, static fn(array $x): bool => $x['check'] === 'ok'));
                $audit->log((int)$o['work_order_id'], 'data.migration_060', $ownerId, 'admin',
                    ['document_id' => (int)$o['document_id'], 'text_length' => strlen($text), 'rows' => count($before), 'rows_ok' => $ok($before)],
                    ['document_id' => (int)$o['document_id'], 'text_length' => strlen($newText), 'grid_lines' => $entry['grid_lines'],
                     'rows' => count($entry['rows_after']), 'rows_ok' => $ok($entry['rows_after'])], M060_REASON);
            }
            $r['docs'][] = $entry;
        }

        // reviewer batch 12 M1: a statement to read whose file is not there (uploads folder missing in this checkout), or whose
        // file gave no grid (Python / PyMuPDF / Tesseract missing or failed) = the reader did not run on it. Any such statement
        // fails the whole run with nothing written: the migration is applied once (audit data.migration_060), so a statement
        // skipped now would never be read again. Fix the machine / the path and run again.
        $readOk = array_filter($r['docs'], static fn(array $d): bool => $d['written']);
        $notRead = array_filter($r['docs'], static fn(array $d): bool => !$d['written']);
        if ($notRead !== []) {
            throw new RuntimeException(count($notRead) . ' warehouse statement(s) not read cell by cell (' . implode(', ', array_map(
                static fn(array $d): string => '#' . $d['doc'] . ($d['file'] ? ' (file there, no grid read — is Python + PyMuPDF + Tesseract installed?)' : ' (file not found — uploads folder?)'),
                $notRead)) . '). Nothing written.');
        }

        // ---- 2. the materials of those orders (the plan of auto-prepare / migration 035)
        $ocrSt = $pdo->prepare('SELECT o.* FROM wo_ocr_results o INNER JOIN wo_documents d ON d.id = o.document_id AND d.deleted_at IS NULL
            WHERE o.work_order_id = :wo ORDER BY o.created_at DESC, o.id DESC');
        $matSt = $pdo->prepare('SELECT * FROM wo_materials WHERE work_order_id = :wo ORDER BY id');
        $ordSt = $pdo->prepare('SELECT id, wo_number, status FROM work_orders WHERE id = :id FOR UPDATE');
        $lkSt = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
            + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");
        foreach (array_keys($orders) as $wo) {
            $ocrSt->execute([':wo' => $wo]);
            $values = MaterialScreenFill::valuesByCode(MaterialScreenFill::screensFromOcr($ocrSt->fetchAll(PDO::FETCH_ASSOC)));
            $udsDocs = MaterialScreenFill::udsActualDocs($pdo, $docRepo, $wo);
            $matSt->execute([':wo' => $wo]);
            $plan = MaterialScreenFill::plan($matSt->fetchAll(PDO::FETCH_ASSOC), $values, $udsDocs);
            $ordSt->execute([':id' => $wo]);
            $order = $ordSt->fetch(PDO::FETCH_ASSOC);
            $entry = ['id' => $wo, 'wo_number' => (string)$order['wo_number'], 'plan' => $plan, 'applied' => 0, 'rules' => false,
                'totals_before' => $totals($wo), 'totals_after' => null];
            if ($plan['updates'] !== []) {
                $lkSt->execute([':a' => $wo, ':b' => $wo]);
                if ((string)$order['status'] === 'approved' || (int)$lkSt->fetchColumn() > 0) {
                    $r['refused'][] = $entry;
                    continue;
                }
                $entry['applied'] = MaterialScreenFill::applyUpdates($pdo, $wo, $plan['updates'], $ownerId, '060');
                if ($entry['applied'] !== count($plan['updates'])) {
                    throw new RuntimeException("order {$order['wo_number']}: " . count($plan['updates']) . " rows planned, {$entry['applied']} written — rolled back.");
                }
                $entry['rules'] = array_filter(array_column($plan['updates'], 'rules')) !== [];
                if ($entry['rules']) {
                    $boqRepo->recalculateTotals($wo);
                    (new RulesEngine($pdo))->evaluate($wo);
                }
                $audit->log($wo, 'data.migration_060', $ownerId, 'admin',
                    ['cells' => array_map(static fn(array $u): array => ['id' => $u['id'], 'code' => $u['code']] + array_diff_key($u['before'], ['notes' => 1]), $plan['updates'])],
                    ['cells' => array_map(static fn(array $u): array => ['id' => $u['id'], 'code' => $u['code']] + array_diff_key($u['after'], ['notes' => 1]), $plan['updates']),
                     'rules_recalculated' => $entry['rules']], M060_REASON);
            }
            $entry['totals_after'] = $totals($wo);
            $r['orders'][] = $entry;
        }
        if ($readOk !== []) $audit->log(null, 'data.migration_060', $ownerId, 'admin', null,
            ['documents' => count(array_filter($r['docs'], static fn(array $d): bool => $d['written'])),
             'cells' => array_sum(array_map(static fn(array $e): int => $e['applied'], $r['orders'])),
             'refused' => array_column($r['refused'], 'wo_number')], M060_REASON);
    }
    foreach (M060_WATCH as $w) {
        $r['watch'][$w]['after'] = $totals($w);
    }
    foreach ($allTotals() as $id => $t) {
        if (($allBefore[$id] ?? null) !== $t) {
            $r['totals_changed'][$id] = ['before' => $allBefore[$id] ?? null, 'after' => $t];
        }
    }
    if (!$dryRun && $r['totals_changed'] !== []) {
        $pdo->rollBack();
        fwrite(STDERR, 'MIGRATION 060 REFUSED, rolled back: order totals would change: ' . json_encode($r['totals_changed']) . "\n");
        exit(2);
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 060 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$q = static fn($v): string => $v === null ? '—' : rtrim(rtrim(number_format((float)$v, 3, '.', ''), '0'), '.');
$n2 = static fn($v): string => number_format((float)$v, 2);
$cellTxt = static fn(string $s): string => str_replace(['|', "\n"], ['¦', ' '], $s);
$okCount = static fn(array $rs): int => count(array_filter($rs, static fn(array $x): bool => $x['check'] === 'ok'));
$changed = array_sum(array_map(static fn(array $e): int => $e['applied'], $r['orders']));
$docsWritten = count(array_filter($r['docs'], static fn(array $d): bool => $d['written']));

$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration060', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($docsWritten > 0 || !is_file($reportFile)) {
    $L = ['# Migration 060 (الدفعة 12) — قراية بيان المستودع خلية خلية وتعبئة «كمية المستودع»', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- السبب: «' . M060_REASON . '».',
        '- الحالة قبل التشغيل: ' . ($r['state'] === 'before' ? 'أول تشغيل' : 'متطبق من قبل (ولا تغيير)'), '',
        '## المستندات (صفوف بيان المستودع المقروءة: قبل ← بعد)', '',
        '| الأمر | المستند | الاسم | الملف موجود | سطور الجدول | صفوف قبل (متسقة) | صفوف بعد (متسقة) |', '|---|---:|---|---|---:|---:|---:|'];
    foreach ($r['docs'] as $d) {
        $L[] = "| #{$d['wo']} | {$d['doc']} | {$cellTxt($d['name'])} | " . ($d['file'] ? 'نعم' : 'لا') . " | {$d['grid_lines']} | "
            . count($d['rows_before']) . ' (' . $okCount($d['rows_before']) . ') | ' . count($d['rows_after']) . ' (' . $okCount($d['rows_after']) . ') |';
    }
    foreach ($r['docs'] as $d) {
        if (!$d['written']) {
            continue;
        }
        $L[] = '';
        $L[] = "### مستند #{$d['doc']} — الصفوف بعد القراية";
        $L[] = '';
        $L[] = '| الكود | المصروف | المستخدم بالموقع | الرجيع | المتبقي | الفحص |';
        $L[] = '|---|---:|---:|---:|---:|---|';
        foreach ($d['rows_after'] as $w) {
            $L[] = "| {$w['material_code']} | {$q($w['issued_qty'])} | {$q($w['used_qty'])} | {$q($w['returned_qty'])} | {$q($w['balance_qty'])} | {$w['check']} |";
        }
    }
    $L[] = '';
    $L[] = '## الخلايا اللي اتغيرت (قبل ← بعد)';
    $L[] = '';
    $L[] = '| الأمر | الصف | الكود | العمود | قبل | بعد | يأثر على القواعد | اتأرشف |';
    $L[] = '|---|---:|---|---|---:|---:|---|---|';
    foreach ($r['orders'] as $e) {
        foreach ($e['plan']['updates'] as $u) {
            foreach (['planned_qty', 'disbursed_qty', 'net_qty'] as $col) {
                if (array_key_exists($col, $u['after'])) {
                    $L[] = "| {$e['wo_number']} | {$u['id']} | {$u['code']} | {$col} | {$q($u['before'][$col] ?? null)} | {$q($u['after'][$col])} | "
                        . ($u['rules'] ? 'نعم' : 'لا') . ' | ' . (empty($u['archive']) ? '' : 'نعم') . ' |';
                }
            }
        }
    }
    $L[] = '';
    $L[] = '## اللي ما اتغيرش';
    $L[] = '';
    foreach ($r['orders'] as $e) {
        foreach ($e['plan']['kept'] as $k) {
            $L[] = "- {$e['wo_number']} صف {$k['id']} ({$k['code']}): " . $cellTxt($k['why']);
        }
        foreach ($e['plan']['missing'] as $n => $v) {
            $L[] = "- {$e['wo_number']}: الكود {$v['code']} في البيان ومش على الأمر — اتسجل هنا بس (ما اتضافش)";
        }
    }
    foreach ($r['refused'] as $e) {
        $L[] = "- {$e['wo_number']}: أمر معتمد / مقفول — ما اتلمسش (" . count($e['plan']['updates']) . ' خلية كانت هتتغير)';
    }
    $L[] = '';
    $L[] = '## إجماليات الأوامر (لازم تفضل زي ما هي)';
    $L[] = '';
    $L[] = '| الأمر | المقاول قبل | المقاول بعد | الاستشاري قبل | الاستشاري بعد |';
    $L[] = '|---|---:|---:|---:|---:|';
    foreach ($r['watch'] as $w => $t) {
        $L[] = "| #{$w} | {$n2($t['before']['contractor'])} | {$n2($t['after']['contractor'])} | {$n2($t['before']['consultant'])} | {$n2($t['after']['consultant'])} |";
    }
    $L[] = '';
    $L[] = $r['totals_changed'] === [] ? '- إجمالي المقاول والاستشاري لكل الأوامر (' . count($allBefore) . ') زي ما هو.'
        : '- **إجمالي اتغير — التطبيق مرفوض:** ' . json_encode($r['totals_changed']);
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}
echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 060 on DB={$dbName}: state={$r['state']} changed={$changed} documents_reread={$docsWritten} refused=" . count($r['refused'])
    . ' refused_docs=' . count($r['refused_docs']) . ' totals_changed=' . count($r['totals_changed']) . "
report: {$reportFile}
"; // the one summary line format of every step (run_tests idempotency check)
