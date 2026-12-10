<?php
declare(strict_types=1);

/**
 * MI PRO Migration 079 — batch 24: read document #173 of order #172 (262089911) again into its OCR row #179, with the page
 * reader (coordinator decision 2026-12-10, batch 24; docs/reports/batch24_ocr_python.md).
 *
 * Why: OcrService took the first `python` on PATH. Since 2026-12-09 18:15 that is Python 3.15 without PyMuPDF, so
 * scripts/extract_pdf.py failed silently and the PDF fell back to pdftotext: no OCR of the scanned pages. One live row was
 * hit: wo_ocr_results #179 (order #172, document #173 «Extracted pages from H.T-262089911-FINAL (1).pdf», 2026-12-10 00:53,
 * engine 'pdftotext', pages 2–7 empty). The engine fix (same batch): OcrService uses DrawingReader::pythonPath(), the one
 * resolver of the readers, which skips a Python without PyMuPDF; with none at all the reading says «القارئ ناقص PyMuPDF».
 *
 * What (one row, no money):
 *   1. the old row #179 is copied in full into wo_ocr_results_archive (RowArchive::OCR_TABLES, created here when missing;
 *      --dry-run: a session TEMPORARY table, nothing created) — never deleted, never overwritten without that copy;
 *   2. document #173 is read again by OcrService::readDocument (the code OcrService::processDocument runs; the file from
 *      wo_documents / DocumentRepository::getFilePath, read only) and row #179 takes the new reading in place, in the
 *      columns / format OcrService stores (OcrService::resultColumns: engine, text, detected WO number / type, items JSON,
 *      confidence; created_at = the time of the new reading). Row id kept: nothing else is touched.
 *   Only document #173 is read: the deleted documents of #172 (59–67, owner 2026-12-10: deleted on purpose) never are.
 * Gates (else everything rolled back, exit 4): the new engine contains 'pymupdf' and carries no PYMUPDF_MISSING warning;
 * every order's totals unchanged and #172 = 1,151,528.74 / 77,084.86 exactly; only wo_ocr_results row #179 changes (every
 * other row identical, same row count); V-48 on #172 stays as it is after a rules re-evaluation (measured in a SAVEPOINT
 * and rolled back — the recalc_all step after this migration re-evaluates the rules for real).
 * Refused (exit 1, nothing written) when row #179 is not the pdftotext reading of document #173 on #172 (and not already
 * done by 079), when document #173 is deleted / not on #172 / its file is missing, or when no Python has PyMuPDF.
 *
 * --dry-run (default; it wins over --apply when both are given) reads, measures and rolls back; --apply commits.
 * Idempotent: a re-run finds #179 already read by 079 (archived copy with migration '079' + engine 'pymupdf…'), reads
 * nothing, changed=0, no event. One audit event data.migration_079 when written.
 * Writes docs/reports/migration079_<db>_<dryrun|apply>.md (per page of document #173: type, chars / lines before → after,
 * key values read).
 * Usage: php database/migrations/079_batch24_ocr_reread_179.php [--dry-run|--apply]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\DrawingReader;
use MiPro\OcrService;
use MiPro\PackageMaterialList;
use MiPro\RowArchive;
use MiPro\RulesEngine;

$argvList = $argv ?? [];
$dryRun = in_array('--dry-run', $argvList, true) || !in_array('--apply', $argvList, true);
$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dbName = (string)$config['db']['name'];

const M079_EVENT = 'data.migration_079';
const M079_OCR_ID = 179;
const M079_WO = 172;
const M079_DOC = 173;
const M079_172 = [1151528.74, 77084.86];
/** The deleted documents of #172 (owner 2026-12-10: never read again). */
const M079_DELETED_DOCS = [59, 60, 61, 62, 63, 64, 65, 66, 67];
const M079_REASON = 'الدفعة 24 (قرار المنسّق 2026-12-10): قراية المستند #173 اتعملت بـ pdftotext بس لأن أول python على PATH (3.15) مفيهوش PyMuPDF — الصفحات الممسوحة 2–7 ما اتقرتش. القراية القديمة اتأرشفت واتقرا المستند تاني بالقارئ (pymupdf + OCR)';

$fail = static function (string $msg, int $code = 1): never {
    fwrite(STDERR, "REFUSED MIGRATION 079: {$msg} Nothing written.\n");
    exit($code);
};
foreach (['wo_ocr_results', 'wo_documents', 'work_orders', 'audit_events', 'wo_warnings', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        $fail("table {$t} missing.");
    }
}

// ---- the state: row #179 as the bad reading (before), or already read again by 079 (already)
$archiveTable = RowArchive::archiveTableOf('wo_ocr_results');
$archiveExists = (bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($archiveTable))->fetchColumn();
$rowSt = $pdo->prepare('SELECT * FROM wo_ocr_results WHERE id = :id');
$rowSt->execute([':id' => M079_OCR_ID]);
$row = $rowSt->fetch(PDO::FETCH_ASSOC) ?: null;
$archived079 = $archiveExists && (int)$pdo->query("SELECT COUNT(*) FROM {$archiveTable} WHERE original_id = " . M079_OCR_ID . " AND migration = '079'")->fetchColumn() > 0;
$isOurRow = $row !== null && (int)$row['work_order_id'] === M079_WO && (int)$row['document_id'] === M079_DOC;
if ($isOurRow && $archived079 && str_contains((string)$row['engine'], 'pymupdf')) {
    $state = 'already';
} elseif ($isOurRow && !$archived079 && !str_contains((string)$row['engine'], 'pymupdf')) {
    $state = 'before';
} else {
    $fail('wo_ocr_results #' . M079_OCR_ID . ' is not the pdftotext reading of document #' . M079_DOC . ' on order #' . M079_WO
        . ' (' . json_encode($row === null ? null : ['wo' => (int)$row['work_order_id'], 'doc' => (int)$row['document_id'], 'engine' => (string)$row['engine']])
        . ', archived by 079: ' . ($archived079 ? 'yes' : 'no') . ').');
}

$t0 = microtime(true);
$totalsAll = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $out[(int)$o['id']] = [round((float)$o['contractor_total'], 2), round((float)$o['consultant_total'], 2)];
    }
    return $out;
};
// every OCR row except #179, column by column (the text / items by hash)
$ocrOthersSig = static fn(): string => (string)$pdo->query("SELECT CONCAT(COUNT(*), ':', IFNULL(MD5(GROUP_CONCAT(CONCAT_WS('|', id, work_order_id, document_id, engine,
    MD5(IFNULL(extracted_text, '')), IFNULL(detected_wo_number, 'n'), IFNULL(detected_wo_type, 'n'), MD5(IFNULL(extracted_items_json, '')), confidence, created_at)
    ORDER BY id SEPARATOR '#')), '-')) FROM wo_ocr_results WHERE id <> " . M079_OCR_ID)->fetchColumn();
$v48 = static function () use ($pdo): array {
    $st = $pdo->prepare("SELECT rule_code, severity, title, message FROM wo_warnings WHERE work_order_id = :id AND rule_code = 'V-48' ORDER BY severity, title, message");
    $st->execute([':id' => M079_WO]);
    return $st->fetchAll(PDO::FETCH_NUM);
};
$warnSig = static function () use ($pdo): string {
    $st = $pdo->prepare('SELECT rule_code, severity, title, message FROM wo_warnings WHERE work_order_id = :id ORDER BY rule_code, severity, title, message');
    $st->execute([':id' => M079_WO]);
    return md5(json_encode($st->fetchAll(PDO::FETCH_NUM), JSON_UNESCAPED_UNICODE));
};
$ruleCodes = static function () use ($pdo): array {
    $st = $pdo->prepare('SELECT rule_code, COUNT(*) FROM wo_warnings WHERE work_order_id = :id GROUP BY rule_code ORDER BY rule_code');
    $st->execute([':id' => M079_WO]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
};

$old = $row;
$new = null;
$read = null;
$changed = 0;
$res = ['rules_changed_172' => false, 'v48_before' => [], 'v48_after' => [], 'codes_before' => [], 'codes_after' => [], 'python' => null];
$before = $totalsAll();
$after = $before;

if ($state === 'before') {
    // ---- document #173: on #172, not deleted, its file there; never one of the deleted documents 59–67
    $docSt = $pdo->prepare('SELECT * FROM wo_documents WHERE id = :id');
    $docSt->execute([':id' => M079_DOC]);
    $doc = $docSt->fetch(PDO::FETCH_ASSOC) ?: null;
    $deletedIds = array_map('intval', $pdo->query('SELECT id FROM wo_documents WHERE work_order_id = ' . M079_WO . ' AND deleted_at IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN));
    if ($doc === null || (int)$doc['work_order_id'] !== M079_WO || $doc['deleted_at'] !== null || in_array(M079_DOC, $deletedIds, true) || in_array(M079_DOC, M079_DELETED_DOCS, true)) {
        $fail('document #' . M079_DOC . ' is not an active document of order #' . M079_WO . '.');
    }
    $docRepo = new DocumentRepository($pdo, $rootDir);
    $path = $docRepo->getFilePath($doc);
    if (!is_file($path)) {
        $fail("the file of document #" . M079_DOC . " is not at {$path} (uploads folder? MIPRO_UPLOADS_DIR).");
    }
    $res['python'] = DrawingReader::pythonPath();
    if ($res['python'] === null) {
        $fail('no Python with PyMuPDF on this machine (DrawingReader::pythonPath) — the reading would only say «' . OcrService::PYMUPDF_MISSING . '».');
    }
    // ---- the new reading (outside the transaction: about 40 s of OCR, no database)
    $ocr = new OcrService($pdo);
    $read = $ocr->readDocument($doc, $path);
    $new = $ocr->resultColumns($read['engine'], $read['text'], $read['confidence']);
    if (!str_contains($read['engine'], 'pymupdf') || $read['warning'] !== '' || trim($read['text']) === '') {
        fwrite(STDERR, 'MIGRATION 079 GATE FAILED: the new reading of document #' . M079_DOC . ' is engine «' . $read['engine'] . '», '
            . mb_strlen($read['text']) . " chars — not the page reader. Nothing written.\n");
        exit(4);
    }

    $ocrSigBefore = $ocrOthersSig();
    $res['v48_before'] = $v48();
    $res['codes_before'] = $ruleCodes();
    $warnBefore = $warnSig();
    $ownerId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
    $archiveDdl = RowArchive::schemaPlan($pdo, $dryRun, RowArchive::OCR_TABLES);
    if (!$dryRun) {
        foreach ($archiveDdl as $q) {
            $pdo->exec($q); // DDL: implicit commit — one CREATE TABLE IF NOT EXISTS, before the transaction
        }
    }
    $pdo->beginTransaction();
    try {
        if ($dryRun) {
            foreach ($archiveDdl as $q) {
                $pdo->exec($q); // CREATE TEMPORARY TABLE: no implicit commit, gone with the session
            }
        }
        // 1. the old reading into the archive (full row), then 2. the new reading in place
        $copy = (new RowArchive($pdo))->archive('wo_ocr_results', M079_OCR_ID, M079_WO, M079_REASON, $ownerId ?: null, '079');
        if ($copy === null) {
            throw new DomainException('row #' . M079_OCR_ID . ' could not be archived');
        }
        $upd = $pdo->prepare('UPDATE wo_ocr_results SET engine = :engine, extracted_text = :text, detected_wo_number = :wo_num,
            detected_wo_type = :wo_type, extracted_items_json = :items_json, confidence = :confidence, created_at = CURRENT_TIMESTAMP
            WHERE id = :id AND work_order_id = :wo AND document_id = :doc');
        $upd->execute([':engine' => $new['engine'], ':text' => $new['extracted_text'], ':wo_num' => $new['detected_wo_number'],
            ':wo_type' => $new['detected_wo_type'], ':items_json' => $new['extracted_items_json'], ':confidence' => $new['confidence'],
            ':id' => M079_OCR_ID, ':wo' => M079_WO, ':doc' => M079_DOC]);
        $changed = $upd->rowCount();

        // ---- gates
        $gateFail = [];
        if ($changed !== 1) {
            $gateFail[] = "row #179 update touched {$changed} rows";
        }
        if ($ocrOthersSig() !== $ocrSigBefore) {
            $gateFail[] = 'an OCR row other than #179 changed (or the row count)';
        }
        // V-48 on #172 after a rules re-evaluation with the new reading (SAVEPOINT, rolled back: recalc_all does it for real)
        $pdo->exec('SAVEPOINT m079_rules');
        (new RulesEngine($pdo))->evaluate(M079_WO);
        $res['v48_after'] = $v48();
        $res['codes_after'] = $ruleCodes();
        $res['rules_changed_172'] = $warnSig() !== $warnBefore;
        $pdo->exec('ROLLBACK TO SAVEPOINT m079_rules');
        if ($res['v48_after'] !== $res['v48_before']) {
            $gateFail[] = 'V-48 on #172 would change: ' . json_encode([$res['v48_before'], $res['v48_after']], JSON_UNESCAPED_UNICODE);
        }
        $after = $totalsAll();
        $moved = [];
        foreach ($after as $id => $tt) {
            if (($before[$id] ?? null) !== $tt) {
                $moved[] = $id . ': ' . json_encode($before[$id] ?? null) . ' → ' . json_encode($tt);
            }
        }
        if ($moved !== []) {
            $gateFail[] = 'order totals moved: ' . implode(' | ', $moved);
        }
        if (($after[M079_WO] ?? null) !== M079_172) {
            $gateFail[] = '#172 = ' . json_encode($after[M079_WO] ?? null) . ' ≠ 1,151,528.74 / 77,084.86';
        }
        if ($gateFail !== []) {
            throw new DomainException(implode(' ; ', $gateFail));
        }
        (new AuditLogger($pdo))->log(M079_WO, M079_EVENT, $ownerId ?: null, 'admin',
            ['ocr_id' => M079_OCR_ID, 'document_id' => M079_DOC, 'engine' => (string)$old['engine'], 'chars' => mb_strlen((string)$old['extracted_text']),
             'confidence' => (int)$old['confidence'], 'archive' => $archiveTable],
            ['ocr_id' => M079_OCR_ID, 'document_id' => M079_DOC, 'engine' => $new['engine'], 'chars' => mb_strlen($new['extracted_text']),
             'confidence' => $new['confidence'], 'python' => $res['python']], M079_REASON);
        $dryRun ? $pdo->rollBack() : $pdo->commit();
    } catch (DomainException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, 'MIGRATION 079 GATE FAILED, rolled back: ' . $e->getMessage() . "\n");
        exit(4);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, 'MIGRATION 079 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
        exit(1);
    }
} else {
    $res['v48_before'] = $res['v48_after'] = $v48();
}

// ---------------------------------------------------------------------------------------------------------------- report
/**
 * The pages of one stored reading: the page reader marks them «--- PAGE n … ---»; pdftotext separates them with a form
 * feed. @return array<int, string> page number => text
 */
function m079Pages(string $text): array
{
    if (preg_match_all('/^--- PAGE (\d+)[^\n]*---\s*$/mu', $text, $m, PREG_OFFSET_CAPTURE) > 0) {
        $pages = [];
        foreach ($m[0] as $i => $hit) {
            $start = $hit[1] + strlen($hit[0]);
            $end = $m[0][$i + 1][1] ?? strlen($text);
            $pages[(int)$m[1][$i][0]] = substr($text, $start, $end - $start);
        }
        return $pages;
    }
    $pages = [];
    foreach (explode("\f", $text) as $i => $p) {
        $pages[$i + 1] = $p;
    }
    return $pages;
}

/** The kind of a page of the package and the key values read on it (report only — nothing here is written anywhere). */
function m079PageFacts(string $page): array
{
    $page = str_replace("\r\n", "\n", $page);
    $chars = mb_strlen(trim($page));
    $lines = count(array_filter(explode("\n", $page), static fn(string $l): bool => trim($l) !== ''));
    if ($chars === 0) {
        return ['kind' => '—', 'chars' => 0, 'lines' => 0, 'key' => 'فاضية (ما اتقرتش)'];
    }
    $wo = array_values(array_unique(preg_match_all('/\b26\d{7}\b/', $page, $w) ? $w[0] : []));
    if (preg_match('/YSMS[O0]H9/u', $page) === 1) {
        $ys = OcrService::parseYsms0h9Screen($page);
        $codes = array_values(array_unique(preg_match_all('/\b0[78]\d{6}\b/', $page, $c) ? $c[0] : []));
        return ['kind' => 'YSMS0H9 (موازنة المواد)', 'chars' => $chars, 'lines' => $lines,
            'key' => count($codes) . ' كود مادة (' . implode('، ', array_slice($codes, 0, 9)) . (count($codes) > 9 ? '…' : '') . ')؛ صفوف المحلل ' . count($ys)
                . ($wo !== [] ? '؛ الأمر ' . implode('/', $wo) : '')];
    }
    if (preg_match('/YWM[lI1]?[O0]{2}4|YWMI004/u', $page) === 1) {
        $dates = array_values(array_unique(preg_match_all('#\b\d{2}/\d{2}/\d{4}\b#', $page, $d) ? $d[0] : []));
        return ['kind' => 'YWMI004 (شاشة أمر العمل)', 'chars' => $chars, 'lines' => $lines,
            'key' => 'الأمر ' . ($wo !== [] ? implode('/', $wo) : '—') . (preg_match('/\b430\b/', $page) === 1 ? '، النوع 430' : '')
                . ($dates !== [] ? '، تواريخ ' . implode(' / ', array_slice($dates, 0, 4)) : '')];
    }
    if (preg_match('/موازنة\s*تقرير|تقرير\s*موازن[ةه]|موازن[ةه]\s*مواد/u', $page) === 1) {
        $wh = OcrService::parseWarehouseReportScreen($page);
        $ok = count(array_filter($wh, static fn(array $r): bool => $r['check'] === 'ok'));
        $nums = preg_match_all('/^\s*\d{1,4}\s*$/mu', $page);
        return ['kind' => 'بيان المستودع (تقرير موازنة مواد)', 'chars' => $chars, 'lines' => $lines,
            'key' => 'صفوف بيان مقروءة ' . count($wh) . ' (متسقة ' . $ok . ')؛ ' . $nums . ' سطر رقم (كميات المستخدم بالموقع / المصروف) — الكميات من الجدول خلية خلية = migration 060 (--warehouse-grid)'];
    }
    if (preg_match('/مختبر|الجودة\s*مراقب|اختبار|بروكتر|Proctor|CBR/u', $page) === 1) {
        $prices = preg_match_all('/\b\d{2,4}\.00\b/', $page);
        $len = preg_match('/(\d{2,5})\s*\(\s*\)?\s*متر|متر\s*\)\s*(\d{2,5})\s*\(/u', $page, $lm) === 1 ? ($lm[1] !== '' ? $lm[1] : $lm[2]) : '';
        return ['kind' => 'شهادة المختبر', 'chars' => $chars, 'lines' => $lines,
            'key' => 'الأمر ' . ($wo !== [] ? implode('/', $wo) : '—') . ($len !== '' ? '، طول الحفرية ' . $len . ' م' : '') . '، ' . $prices . ' سعر اختبار (…00.)'];
    }
    $labels = OcrService::sketchLabels($page);
    return ['kind' => 'كروكي / مخطط', 'chars' => $chars, 'lines' => $lines,
        'key' => count($labels) . ' تسمية مقطع (NG / AS …)' . ($wo !== [] ? '، الأمر ' . implode('/', $wo) : '')];
}

$seconds = round(microtime(true) - $t0, 1);
$n2 = static fn(float $v): string => number_format($v, 2);
$oldText = (string)($state === 'before' ? $old['extracted_text'] : '');
$newText = $state === 'before' ? (string)$new['extracted_text'] : (string)$row['extracted_text'];
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration079', $dbName, $dryRun);
if ($state === 'before' || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 079 — الدفعة 24: قراية المستند #173 (أمر #172) تاني بالقارئ';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتقرا واتقاس واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث — state={$state} changed={$changed}.";
    $L[] = '- القرار: قرار المنسّق 2026-12-10 (الدفعة 24). السبب: «' . M079_REASON . '».';
    if ($state === 'before') {
        $L[] = '- Python المستخدم: `' . $res['python'] . '` (DrawingReader::pythonPath — أول مرشح فيه PyMuPDF).';
        $L[] = '- صف OCR #' . M079_OCR_ID . ': `' . $old['engine'] . '` (' . mb_strlen($oldText) . ' حرف، ثقة ' . (int)$old['confidence'] . '%) ← `' . $new['engine'] . '` ('
            . mb_strlen($newText) . ' حرف، ثقة ' . $new['confidence'] . '%)؛ رقم الأمر المكتشف ' . ($old['detected_wo_number'] ?? '—') . ' ← ' . ($new['detected_wo_number'] ?? '—')
            . '، النوع ' . ($old['detected_wo_type'] ?? '—') . ' ← ' . ($new['detected_wo_type'] ?? '—') . '، عناصر ' . count((array)json_decode((string)$old['extracted_items_json'], true))
            . ' ← ' . count($new['items']) . '.';
        $L[] = '- الصف القديم اتنسخ كامل في `' . $archiveTable . '` (migration 079) قبل التحديث؛ id الصف ما اتغيرش، ومفيش صف OCR تاني اتلمس.';
        $L[] = '';
        $L[] = '| الصفحة | النوع | حروف قبل | حروف بعد | سطور قبل | سطور بعد | اللي اتقرا قبل | اللي اتقرا بعد |';
        $L[] = '|---:|---|---:|---:|---:|---:|---|---|';
        $po = m079Pages($oldText);
        $pn = m079Pages($newText);
        foreach (array_keys($pn + array_filter($po, static fn(string $p): bool => trim($p) !== '')) as $pg) {
            $fo = m079PageFacts($po[$pg] ?? '');
            $fn = m079PageFacts($pn[$pg] ?? '');
            $L[] = "| {$pg} | {$fn['kind']} | {$fo['chars']} | {$fn['chars']} | {$fo['lines']} | {$fn['lines']} | " . str_replace('|', '¦', $fo['key']) . ' | ' . str_replace('|', '¦', $fn['key']) . ' |';
        }
        $asb = PackageMaterialList::parse($newText);
        $L[] = '';
        $L[] = '- «قائمة المواد» (PackageMaterialList::parse) في القراية الجديدة: ' . count($asb['rows']) . ' صف — V-48 على #172 '
            . ($res['v48_after'] === $res['v48_before'] ? 'زي ما هو (' . count($res['v48_before']) . ' تنبيه)' : 'اتغير') . ' بعد إعادة تقييم القواعد (SAVEPOINT واترجع).';
        $diffCodes = [];
        foreach (array_unique(array_merge(array_keys($res['codes_before']), array_keys($res['codes_after']))) as $rc) {
            if (($res['codes_before'][$rc] ?? 0) !== ($res['codes_after'][$rc] ?? 0)) {
                $diffCodes[] = $rc . ' ' . ($res['codes_before'][$rc] ?? 0) . ' ← ' . ($res['codes_after'][$rc] ?? 0);
            }
        }
        $L[] = '- تنبيهات #172 بعد إعادة التقييم: ' . ($res['rules_changed_172'] ? 'هتتغير في خطوة recalc_all (' . ($diffCodes === [] ? 'نص فقط' : implode('، ', $diffCodes)) . ')' : 'زي ما هي') . '.';
    } else {
        $L[] = '- متطبقة من قبل: صف #' . M079_OCR_ID . ' = `' . $row['engine'] . '` والصف القديم في `' . $archiveTable . '` — ولا حاجة اتقرت ولا اتكتبت.';
    }
    $L[] = '';
    $L[] = '| الفحص | النتيجة |';
    $L[] = '|---|---|';
    $L[] = '| #172 (262089911) | ' . $n2($after[M079_WO][0]) . ' / ' . $n2($after[M079_WO][1]) . ' (ما اتغيرش) |';
    $L[] = '| أوامر اتغير إجماليها | 0 (كل الأوامر ' . count($after) . ' زي ما هي) |';
    $L[] = '| صفوف OCR التانية | زي ما هي (بصمة واحدة قبل وبعد) |';
    $L[] = '| المستندات المحذوفة 59–67 | ما اتقرتش |';
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 079 on DB={$dbName}: state={$state} changed={$changed} changed_orders=0"
    . ' engine=' . ($state === 'before' ? $new['engine'] : (string)$row['engine']) . ' v48=' . ($res['v48_after'] === $res['v48_before'] ? 'same' : 'moved')
    . " #172={$n2($after[M079_WO][0])}/{$n2($after[M079_WO][1])} ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
