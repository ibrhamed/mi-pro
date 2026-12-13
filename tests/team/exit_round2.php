<?php
declare(strict_types=1);

/**
 * MI PRO — batch 32: the gaps of exit test round 2 on 21772 (262003121), docs/design_b32_exit_round2_gaps_2026-12-11.md.
 * G1: a sketch SECTION whose stored reading is the old glued two-engine text (no table block) is read again from its own
 * file (the reader is injected here: the batch-31 text = engine separator + table block) → AS counted once, the table is
 * the base, the old auto rows archived and replaced, an edited row kept and listed «اتعدّل يدوي، ما اتغيرش», no loop.
 * Everything runs inside ONE transaction that is rolled back at the end: the DB is left as it was.
 * Usage: MIPRO_DB_NAME=mipro_test_<x> php tests/team/exit_round2.php   (a copy of mipro_golden with the pending steps)
 */

$root = dirname(__DIR__, 2);
$dbEnv = (string)getenv('MIPRO_DB_NAME');
if (preg_match('/^mipro_(test|wt)_[a-z0-9_]+$/', $dbEnv) !== 1) {
    fwrite(STDERR, "ABORT: set MIPRO_DB_NAME to a mipro_test_* / mipro_wt_* database (got '" . ($dbEnv !== '' ? $dbEnv : '?') . "').\n");
    exit(2);
}
// the section's file lives in a private folder (never storage/uploads)
$upDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mipro_exit_round2_' . getmypid();
putenv('MIPRO_UPLOADS_DIR=' . $upDir);

require_once $root . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqPreparationService;
use MiPro\BoqRepository;
use MiPro\WorkOrderRepository;
use MiPro\IntakeService;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\ExcelParserService;
use MiPro\OcrService;
use MiPro\RulesEngine;
use MiPro\SmartSuggestionEngine;
use MiPro\TrenchCalcEngine;

$config = require $root . '/config/config.php';
if ((string)$config['db']['name'] !== $dbEnv) {
    fwrite(STDERR, "ABORT: config DB '{$config['db']['name']}' is not MIPRO_DB_NAME '{$dbEnv}'.\n");
    exit(2);
}
$pdo = Database::connect($config['db']);
$passed = 0;
function check(bool $cond, string $msg): void
{
    global $pdo, $passed;
    if (!$cond) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo "FAIL: {$msg}\n";
        exit(1);
    }
    $passed++;
    echo "PASS: {$msg}\n";
}

$cat = new CatalogRepository($pdo);
$boq = new BoqRepository($pdo);
$docRepo = new DocumentRepository($pdo, $root);
$ocr = new OcrService($pdo);
$trench = new TrenchCalcEngine($pdo, $cat, $boq);
$audit = new AuditLogger($pdo);
$prep = new BoqPreparationService($pdo, $docRepo, new ExcelParserService($pdo, $cat, $boq), $ocr, $trench, $boq, new RulesEngine($pdo), $audit,
    new SmartSuggestionEngine($pdo, $cat, $boq, $audit));
check(DocumentRepository::splitReady($pdo), 'G1-0 wo_documents has the section columns (migration 087)');

// an order with no document and no trench row (21772 on the golden snapshot)
$wo = (int)$pdo->query("SELECT o.id FROM work_orders o WHERE o.deleted_at IS NULL AND o.wo_number = '262003121'
    AND NOT EXISTS (SELECT 1 FROM wo_documents d WHERE d.work_order_id = o.id) AND NOT EXISTS (SELECT 1 FROM wo_trench_rows t WHERE t.work_order_id = o.id)")->fetchColumn();
if ($wo === 0) {
    $wo = (int)$pdo->query("SELECT o.id FROM work_orders o WHERE o.deleted_at IS NULL AND o.status <> 'approved'
        AND NOT EXISTS (SELECT 1 FROM wo_documents d WHERE d.work_order_id = o.id) AND NOT EXISTS (SELECT 1 FROM wo_trench_rows t WHERE t.work_order_id = o.id)
        AND NOT EXISTS (SELECT 1 FROM wo_versions v WHERE v.work_order_id = o.id) ORDER BY o.id DESC LIMIT 1")->fetchColumn();
}
check($wo > 0, "G1-0 a test order with no document / trench row (#{$wo})");
$uid = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
@mkdir($upDir . DIRECTORY_SEPARATOR . 'wo_' . $wo, 0700, true);
file_put_contents($upDir . DIRECTORY_SEPARATOR . 'wo_' . $wo . DIRECTORY_SEPARATOR . 'r2_sketch.pdf', "%PDF-1.4\n% section cut (the reader is injected)\n");

// round 1: the 46-page bundle read before batch 31 — the scanned sketch page's two OCR readings GLUED (no separator,
// no table block): 25.5AS / 25.7AS read by both engines = 111.4 m of asphalt (the printed table says 60.2)
$oldText = "--- PAGE 1 (OCR:winrt-ar+tesseract) ---\nأرضاه\n25.5AS\n2.5AS\n25.7AS\n4.5AS\n2.0AS\n3.0NG\n1.0NG\n25.5AS 25.7AS\n";
// batch 31 reader on the section's own file: the second engine after its line, the table printed under the sketch
$newText = "--- PAGE 1 (OCR:winrt-ar+tesseract) ---\nأرضاه\n25.5AS\n2.5AS\n25.7AS\n4.5AS\n2.0AS\n3.0NG\n1.0NG\n"
    . OcrService::OCR_ENGINE_SEPARATOR . "\n25.5AS 25.7AS\n" . OcrService::SCANNED_TABLE_HEADER
    . "\nABEXC|pull|9.5|ok\nABEXC|tiles|3|ok\nABEXC|earth|4|ok\nABEXC|asphalt|60.2|ok\n";
$asOf = static function (string $text): float {
    $s = 0.0;
    foreach (OcrService::sketchItems(OcrService::sketchPagesText($text)) as $it) {
        if (preg_match('/^AS:\s*(\d+(?:\.\d+)?)m$/', (string)($it['context'] ?? ''), $m) === 1) {
            $s += (float)$m[1];
        }
    }
    return round($s, 2);
};
check(abs($asOf($oldText) - 111.4) < 0.01, 'G1-1 the old glued reading counts AS twice (111.4)');
check(abs($asOf($newText) - 60.2) < 0.01, 'G1-2 the batch-31 reading counts each AS mark once (60.2)');
// L-15 (owner decision D-016 item 4, docs/CONFLICTS_LEDGER.md L-15): step 211 carries the official form 155 text (K:67)
$l15 = array_column(\MiPro\SubmissionPackDataBuilder::form155Steps(), 'label', 'code');
check(($l15['211'] ?? '') === 'فحص المعدات بالموقع', 'L15-1 form 155 step 211 = «فحص المعدات بالموقع» (D-016 item 4)');
// review M-3: 088 / 089 lift group_concat_max_len right after connect (as 087) — their MD5(GROUP_CONCAT(…)) gates cover every row
foreach (['088_warehouse_recon_rule_titles.php', '089_rule_rows_v59_v33.php'] as $m3File) {
    $m3 = str_replace("\r\n", "\n", (string)file_get_contents($root . '/database/migrations/' . $m3File));
    $m3Set = strpos($m3, "\$pdo->exec('SET SESSION group_concat_max_len = 1073741824');");
    check($m3Set !== false && $m3Set > (int)strpos($m3, 'Database::connect(') && $m3Set < (int)strpos($m3, 'GROUP_CONCAT('),
        "M3-1 {$m3File}: SET SESSION group_concat_max_len after connect, before its first GROUP_CONCAT signature");
}
// review LOW-1: 089 writes its rule version with a plain INSERT, as 088 (a version already there is an error, never skipped)
$l1 = str_replace("\r\n", "\n", (string)file_get_contents($root . '/database/migrations/089_rule_rows_v59_v33.php'));
check(!str_contains($l1, 'INSERT IGNORE') && str_contains($l1, "INSERT INTO rule_versions"), 'LOW1-1 089: plain INSERT INTO rule_versions (no INSERT IGNORE), as 088');
// review LOW-2: no employee text asks to upload SAP any more (board item 5: SAP optional — UDS + the warehouse statement)
$l2 = [];
foreach (['templates/orders/export_full_pack.php', 'templates/orders/tabs/documents.php'] as $l2File) {
    $l2[$l2File] = (string)file_get_contents($root . '/' . $l2File);
}
check(!str_contains($l2['templates/orders/export_full_pack.php'], 'أضف صرفية SAP') && !str_contains($l2['templates/orders/tabs/documents.php'], 'ارفع الكروكي وصرفية SAP')
    && !str_contains($l2['templates/orders/tabs/documents.php'], 'أو ملف صرفية SAP') && substr_count($l2['templates/orders/tabs/documents.php'], 'صرفية SAP اختيارية') === 2
    && str_contains($l2['templates/orders/tabs/documents.php'], 'صرفية SAP اختيارية)')
    && str_contains(\MiPro\SubmissionPackDataBuilder::packageOrderForType('401')[1], 'SAP اختياري'),
    'LOW2-1 the documents tab / the full pack / the meter pack order ask for UDS + the warehouse statement, SAP optional');
// review LOW-6: an inconsistent warehouse row names the statement's file, not «مستند #id»
$l6 = \MiPro\WarehouseReconciliation::forOrder([['material_code' => '08111006', 'description' => 'T', 'unit' => 'M', 'exec_qty' => 80.0]],
    [['document_id' => 11, 'original_name' => 'بيان مستودع 262003121.pdf', 'extracted_text' => '',
        'extracted_items_json' => json_encode([['context' => 'WAREHOUSE: 8111006|80|100|5|99']])]]);
$l6r = implode(' ', $l6[0]['reasons'] ?? []);
check(str_contains($l6r, '«بيان مستودع 262003121.pdf»') && !str_contains($l6r, 'مستند #'), 'LOW6-1 the fault reason names «بيان مستودع 262003121.pdf», not «مستند #11»');
// review LOW-7 (design §5): /warehouse/export — a cell read from a document that starts = + - @ never runs as a formula
$l7 = \MiPro\WarehouseReconciliation::exportCsvRows([['wo_number' => '262003121', 'wo_type' => '802', 'contract_no' => '4400014765', 'code' => '+SUM(1,1)',
    'group' => '@1010101006', 'description' => '=HYPERLINK("http://x","y")', 'unit' => '-M', 'issued' => -3.0, 'exec' => 52.0, 'returned' => null,
    'net' => -55.0, 'status' => 'issue', 'quantity' => 55.0, 'used_site' => null, 'reasons' => ["\tcmd|' /C calc'!A0"], 'notes' => []]]);
$l7r = $l7[1] ?? [];
$l7fh = fopen('php://memory', 'w+');
fputcsv($l7fh, $l7r);
rewind($l7fh);
$l7Back = fgetcsv($l7fh);
fclose($l7fh);
check(count($l7) === 2 && $l7r[3] === "'+SUM(1,1)" && $l7r[4] === "'@1010101006" && $l7r[5] === "'=HYPERLINK(\"http://x\",\"y\")" && $l7r[6] === "'-M"
    && str_starts_with($l7r[14], "'") && $l7r[7] === '-3.00' && $l7r[9] === '' && $l7Back === $l7r,
    'LOW7-1 the warehouse CSV: = + - @ / tab cells get a leading «\'», a negative number stays -3.00, a missing value stays blank');

$pdo->beginTransaction();
try {
    $ins = $pdo->prepare('INSERT INTO wo_documents (work_order_id, doc_type, original_name, stored_name, mime_type, file_size, parse_status, parse_summary,
        page_range, parent_doc_id, page_from, page_to, kind_confidence, kind_why, uploaded_by) VALUES (:wo, :t, :n, :s, :m, 10, :ps, :sum, :pr, :par, :pf, :pt, :kc, :kw, :u)');
    $ins->execute([':wo' => $wo, ':t' => 'other', ':n' => '262003121.pdf', ':s' => 'r2_bundle.pdf', ':m' => 'application/pdf', ':ps' => 'split',
        ':sum' => 'حزمة اتقسمت لـ 25 أقسام', ':pr' => null, ':par' => null, ':pf' => null, ':pt' => null, ':kc' => null, ':kw' => null, ':u' => $uid]);
    $bundle = (int)$pdo->lastInsertId();
    $ins->execute([':wo' => $wo, ':t' => 'sketch', ':n' => '262003121 ص6.pdf', ':s' => 'r2_sketch.pdf', ':m' => 'application/pdf', ':ps' => 'ocr_done',
        ':sum' => 'قسم من الحزمة (ص6)', ':pr' => 'ص6 الكروكي', ':par' => $bundle, ':pf' => 6, ':pt' => 6, ':kc' => 0.9, ':kw' => 'رموز كروكي', ':u' => $uid]);
    $sec = (int)$pdo->lastInsertId();
    $ocr->saveSectionText($wo, $sec, 'scanned-winrt-ar+tesseract', $oldText, 84);
    $secRow = $docRepo->findById($wo, $sec);
    check(OcrService::sketchReadingStale($secRow, $ocr->latestForDocument($wo, $sec)), 'G1-3 the section\'s bundle slice (scanned, no table, glued) is stale');
    check(!OcrService::sketchReadingStale($secRow, ['engine' => 'manual-verified', 'extracted_text' => $oldText]), 'G1-3b a reading verified by hand is never stale');
    check(!OcrService::sketchReadingStale(['parent_doc_id' => null, 'doc_type' => 'sketch'] + $secRow, $ocr->latestForDocument($wo, $sec)), 'G1-3c an uploaded sketch (not a section) is not re-read');
    // review M-1: a re-read that is not the batch-31 reader's (pdftotext only: no «(OCR:», no engine line / table) is dropped
    $oldId = (int)$ocr->latestForDocument($wo, $sec)['id'];
    $weak = static fn(array $doc, string $path): array => ['engine' => 'pdftotext', 'text' => "--- PAGE 1 ---\n25.5AS\n", 'confidence' => 90, 'warning' => ''];
    check($ocr->rereadStaleSketchSections($wo, $docRepo, null, $uid, 'admin', $weak) === [] && (int)$ocr->latestForDocument($wo, $sec)['id'] === $oldId
        && !str_contains((string)$docRepo->findById($wo, $sec)['parse_summary'], OcrService::SECTION_REREAD_NOTE),
        'M1-1 a pdftotext-only re-read keeps the old reading and writes no «اتقرا تاني من ملف القسم» marker');
    check(!OcrService::sectionRereadUsable("--- PAGE 1 (OCR:tesseract) ---\n25.5AS\n") && OcrService::sectionRereadUsable($newText),
        'M1-2 an OCR page alone is not enough; the engine line or the table block is required');
    // review LOW-3: a re-read that throws after «حدّد النوع» (or «أعد التقسيم») never reports the change as failed
    $boomOcr = new OcrService($pdo, static function (): ?string { throw new RuntimeException('python gone (test)'); });
    $boomThrows = false;
    try {
        $boomOcr->rereadStaleSketchSections($wo, $docRepo, [$sec], $uid, 'admin');
    } catch (Throwable $e) {
        $boomThrows = true;
    }
    $boomIntake = new IntakeService($pdo, $root, new WorkOrderRepository($pdo), $docRepo, new ExcelParserService($pdo, $cat, $boq), $boomOcr, $prep);
    $pdo->exec('SAVEPOINT l3');
    $kr = $boomIntake->changeSectionKind($wo, $sec, 'sketch', $uid, 'admin');
    check($boomThrows && $kr['ok'] === true && !str_contains((string)$kr['message'], 'اتقرا تاني') && (int)$ocr->latestForDocument($wo, $sec)['id'] === $oldId,
        'LOW3-1 the re-read throws (precondition) yet «حدّد النوع» → كروكي reports ok, the old reading stays');
    $pdo->exec('ROLLBACK TO SAVEPOINT l3');
    // review LOW-4: no re-read on a locked order (approved / a version / a certificate)
    $pdo->exec('SAVEPOINT l4');
    $pdo->exec("UPDATE work_orders SET status = 'approved' WHERE id = {$wo}");
    $lockedCalls = 0;
    $countReader = static function (array $doc, string $path) use (&$lockedCalls, $newText): array {
        $lockedCalls++;
        return ['engine' => 'scanned-winrt-ar+tesseract', 'text' => $newText, 'confidence' => 84, 'warning' => ''];
    };
    check($ocr->rereadStaleSketchSections($wo, $docRepo, null, $uid, 'admin', $countReader) === [] && $lockedCalls === 0,
        'LOW4-1 a locked (approved) order: its sketch section is not read again');
    $pdo->exec('ROLLBACK TO SAVEPOINT l4');

    // round 1 rows: the old reading's auto rows, tagged with the bundle (now split) — AS 111.4, NG 4 — and one auto T row
    // the employee edited on the frame (kept)
    $row = $pdo->prepare("INSERT INTO wo_trench_rows (work_order_id, street_layer, soil_type, lv_cables, mv_cables, length_m, protected_width, use_paver, tile_width, tile_type, notes, created_at)
        VALUES (:wo, :l, :s, 0, 0, :len, 0, 0, 0, '', :n, '2026-12-10 23:45:00')");
    $row->execute([':wo' => $wo, ':l' => 'إسفلتي رئيسي / فرعي', ':s' => 'عاديه', ':len' => 111.4, ':n' => TrenchCalcEngine::AUTO_NOTE_PREFIX . ' (AS) — قديم ' . TrenchCalcEngine::sourceTag($bundle, 1, 'AS')]);
    $oldAs = (int)$pdo->lastInsertId();
    $row->execute([':wo' => $wo, ':l' => 'ترابي', ':s' => 'باستخدام نواتج الحفريه', ':len' => 4.0, ':n' => TrenchCalcEngine::AUTO_NOTE_PREFIX . ' (NG) — قديم ' . TrenchCalcEngine::sourceTag($bundle, 2, 'NG')]);
    $oldNg = (int)$pdo->lastInsertId();
    $row->execute([':wo' => $wo, ':l' => 'بلاط', ':s' => 'باستخدام نواتج الحفريه', ':len' => 5.0, ':n' => TrenchCalcEngine::AUTO_NOTE_PREFIX . ' (T) — قديم ' . TrenchCalcEngine::sourceTag($bundle, 3, 'T')]);
    $editedT = (int)$pdo->lastInsertId();
    $audit->log($wo, TrenchCalcEngine::EDIT_AUDIT_EVENT, $uid, 'admin', null, ['rows' => [(string)$editedT => ['length_m' => 5.0]]], 'تعديل الموظف (اختبار)');

    // the re-read (injected reader = the batch-31 extract_pdf.py output of the section's file)
    $calls = 0;
    $reader = static function (array $doc, string $path) use (&$calls, $newText): array {
        $calls++;
        return ['engine' => 'scanned-winrt-ar+tesseract', 'text' => $newText, 'confidence' => 84, 'warning' => ''];
    };
    $archBefore = (int)$pdo->query("SELECT COUNT(*) FROM wo_ocr_results_archive WHERE work_order_id = {$wo}")->fetchColumn();
    $done = $ocr->rereadStaleSketchSections($wo, $docRepo, null, $uid, 'admin', $reader);
    check($done === [$sec] && $calls === 1, 'G1-4 the stale sketch section (only it) is read again from its own file');
    $fresh = $ocr->latestForDocument($wo, $sec);
    check(str_contains((string)$fresh['extracted_text'], OcrService::SCANNED_TABLE_HEADER) && str_contains((string)$fresh['extracted_text'], OcrService::OCR_ENGINE_SEPARATOR),
        'G1-5 the new reading carries the table block and the engine line');
    check((int)$pdo->query("SELECT COUNT(*) FROM wo_ocr_results_archive WHERE work_order_id = {$wo}")->fetchColumn() === $archBefore + 1,
        'G1-6 the old reading is archived (wo_ocr_results_archive), never deleted');
    check(str_contains((string)$docRepo->findById($wo, $sec)['parse_summary'], OcrService::SECTION_REREAD_NOTE)
        && (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE work_order_id = {$wo} AND event_type = '" . OcrService::SECTION_REREAD_EVENT . "'")->fetchColumn() === 1,
        'G1-7 the section is noted «اتقرا تاني من ملف القسم» + one audit event');
    check($ocr->rereadStaleSketchSections($wo, $docRepo, null, $uid, 'admin', $reader) === [] && $calls === 1, 'G1-8 a second run reads nothing again (no loop)');
    $table = OcrService::scannedLengthTable((string)$fresh['extracted_text']);
    check($table !== null && abs($asOf((string)$fresh['extracted_text']) - 60.2) < 0.01, 'G1-9 the new reading: AS once (60.2) and its table is read');

    $plan = $trench->autoRowsToReplace($wo, $sec, (string)$fresh['created_at']);
    sort($plan['replace']);
    check($plan['replace'] === [$oldAs, $oldNg] && $plan['blocked'] === null && $plan['kept_surfaces'] === ['T'],
        'G1-10 the plan: the two untouched auto rows are replaced, the edited T row is kept');

    // the build (as «جهّز المقايسة» inside its preview): the auto rows replaced from the new reading
    $res = $prep->buildBoq($wo, $uid, 'admin', 0);
    $rows = [];
    foreach ($trench->listTrenchRows($wo) as $r) {
        $rows[(int)$r['id']] = $r;
    }
    $bySurf = [];
    foreach ($rows as $r) {
        if (preg_match('/\((AS|NG|T)\)/', (string)$r['notes'], $m) === 1) {
            $bySurf[$m[1]][] = round((float)$r['length_m'], 2);
        }
    }
    check(!isset($rows[$oldAs]) && !isset($rows[$oldNg]) && (int)$res['trench_replaced'] === 2, 'G1-11 the old AS 111.4 / NG 4 auto rows left the table (2 replaced)');
    check((int)$pdo->query("SELECT COUNT(*) FROM wo_trench_rows_archive WHERE work_order_id = {$wo} AND original_id IN ({$oldAs}, {$oldNg}) AND reason LIKE '%الدفعة 32%'")->fetchColumn() === 2,
        'G1-12 both are archived (wo_trench_rows_archive, reason «الدفعة 32»), never a hard delete');
    check(round(array_sum($bySurf['AS'] ?? []), 2) === 60.2, 'G1-13 asphalt = 60.2 once (the table base), not 111.4; one row per segment since batch 34');
    check(round(array_sum($bySurf['NG'] ?? []), 2) === 4.0, 'G1-14 earth = 4 from the new reading');
    check(isset($rows[$editedT]) && (float)$rows[$editedT]['length_m'] === 5.0 && ($bySurf['T'] ?? []) === [5.0],
        'G1-15 the edited T row stays as it is and no new T row is added (never the same length twice)');
    $newAs = array_values(array_filter($rows, static fn(array $r): bool => str_contains((string)$r['notes'], '(AS)')));
    $untagged = array_filter($newAs, static fn(array $r): bool => !str_contains((string)$r['notes'], TrenchCalcEngine::sourceTag($sec, 1, 'AS'))
        && !str_contains((string)$r['notes'], '[sketch:doc' . $sec . '#'));
    check($newAs !== [] && $untagged === [], 'G1-16 the new rows are tagged with the sketch section');
    $notes = (array)$res['preview_notes'];
    check(count($notes) === 1 && str_contains($notes[0], TrenchCalcEngine::KEPT_EDITED_LABEL) && str_contains($notes[0], 'T'),
        'G1-17 the preview lists the kept row «اتعدّل يدوي، ما اتغيرش»');
    $res2 = $prep->buildBoq($wo, $uid, 'admin', 0);
    check((int)$res2['trench_replaced'] === 0 && count($trench->listTrenchRows($wo)) === count($rows), 'G1-18 a second build changes no trench row');

    // a row typed by hand: the system never replaces anything on its own (the choice screen of «انقل للحفر» decides)
    $pdo->prepare("INSERT INTO wo_trench_rows (work_order_id, street_layer, soil_type, lv_cables, mv_cables, length_m, protected_width, use_paver, tile_width, tile_type, notes, created_at)
        VALUES (:wo, 'ترابي', 'عاديه', 1, 0, 7, 0, 0, 0, '', 'إدخال يدوي', '2026-12-10 23:00:00')")->execute([':wo' => $wo]);
    check($trench->autoRowsToReplace($wo, $sec, '2026-12-31 00:00:00')['blocked'] === 'manual_row', 'G1-19 a row typed by hand blocks the automatic replacement');

    // review HIGH-1 (coordinator decision 2026-12-10, docs/reports/batch27_guide_v2.md:151): the system replaces only THIS
    // drawing's own old reading (tag = the section's parent bundle, or the section itself before its new reading); any
    // other row → blocked, nothing replaced, the employee chooses on the existing screen. Each case on a savepoint.
    $freshAt = (string)$fresh['created_at'];
    $clearRows = static function () use ($pdo, $wo): void {
        $pdo->exec("DELETE FROM wo_trench_rows WHERE work_order_id = {$wo}");   // test fixture only (rolled back)
    };
    $autoRow = static function (string $layer, float $len, string $note) use ($row, $wo): int {
        global $pdo;
        $row->execute([':wo' => $wo, ':l' => $layer, ':s' => 'عاديه', ':len' => $len, ':n' => $note]);
        return (int)$pdo->lastInsertId();
    };
    $ins->execute([':wo' => $wo, ':t' => 'other', ':n' => 'حزمة تانية.pdf', ':s' => 'r2_bundle2.pdf', ':m' => 'application/pdf', ':ps' => 'split',
        ':sum' => 'حزمة اتقسمت', ':pr' => null, ':par' => null, ':pf' => null, ':pt' => null, ':kc' => null, ':kw' => null, ':u' => $uid]);
    $bundle2 = (int)$pdo->lastInsertId();
    $ins->execute([':wo' => $wo, ':t' => 'sketch', ':n' => 'حزمة تانية ص2.pdf', ':s' => 'r2_sketch2.pdf', ':m' => 'application/pdf', ':ps' => 'ocr_done',
        ':sum' => 'قسم من الحزمة (ص2)', ':pr' => 'ص2', ':par' => $bundle2, ':pf' => 2, ':pt' => 2, ':kc' => 0.9, ':kw' => 'رموز كروكي', ':u' => $uid]);
    $ins->execute([':wo' => $wo, ':t' => 'sketch', ':n' => 'كروكي اتشال.pdf', ':s' => 'r2_gone.pdf', ':m' => 'application/pdf', ':ps' => 'ocr_done',
        ':sum' => 'OCR', ':pr' => null, ':par' => null, ':pf' => null, ':pt' => null, ':kc' => null, ':kw' => null, ':u' => $uid]);
    $goneDoc = (int)$pdo->lastInsertId();
    $pdo->exec("UPDATE wo_documents SET deleted_at = NOW() WHERE id = {$goneDoc}");

    $pdo->exec('SAVEPOINT h1');
    $clearRows();
    $b1 = $autoRow('إسفلتي رئيسي / فرعي', 111.4, TrenchCalcEngine::AUTO_NOTE_PREFIX . ' (AS) ' . TrenchCalcEngine::sourceTag($bundle, 1, 'AS'));
    $b2 = $autoRow('ترابي', 7.0, TrenchCalcEngine::AUTO_NOTE_PREFIX . ' (NG) ' . TrenchCalcEngine::sourceTag($bundle2, 1, 'NG'));
    $p = $trench->autoRowsToReplace($wo, $sec, $freshAt);
    check($p['blocked'] === 'other_drawing', 'H1-1 two packages B1 / B2: re-reading B1\'s section is blocked by B2\'s row (' . (string)$p['blocked'] . ')');
    $rb = $prep->buildBoq($wo, $uid, 'admin', 0);
    $ids = array_map('intval', array_column($trench->listTrenchRows($wo), 'id'));
    check((int)$rb['trench_replaced'] === 0 && in_array($b1, $ids, true) && in_array($b2, $ids, true)
        && (string)$rb['trench_needs_choice'] === BoqPreparationService::REREAD_CHOICE_NOTE && !in_array(BoqPreparationService::REREAD_CHOICE_NOTE, (array)$rb['preview_notes'], true),
        'H1-2 the build replaces nothing (B1 and B2 rows untouched) and the preview sends the employee to «استبدال» / «إضافة مسار جديد» (its own line, not a kept row — re-review LOW-1)');
    // re-review LOW-1: the choice line has its own heading in the preview, never under «صفوف ما اتغيرتش:»
    $tpl = str_replace("\r\n", "\n", (string)file_get_contents(dirname(__DIR__, 2) . '/templates/orders/change_preview.php'));
    $idx = str_replace("\r\n", "\n", (string)file_get_contents(dirname(__DIR__, 2) . '/public/index.php'));
    $cPos = strpos($tpl, '<p data-preview-choice>');
    $kPos = strpos($tpl, '<p data-preview-kept>');
    check($cPos !== false && $kPos !== false && $cPos < $kPos && str_contains($tpl, 'محتاج اختيارك:') && str_contains($tpl, "|| \$previewChoice !== ''")
        && str_contains($idx, "'previewChoice' => \$choice") && str_contains($idx, "['trench_needs_choice']"),
        'RL1-1 the preview shows the choice under its own «محتاج اختيارك:» line (index.php passes trench_needs_choice), apart from the kept rows');
    $pdo->exec('ROLLBACK TO SAVEPOINT h1');

    $pdo->exec('SAVEPOINT h1');
    $clearRows();
    $autoRow('إسفلتي رئيسي / فرعي', 111.4, TrenchCalcEngine::AUTO_NOTE_PREFIX . ' (AS)');
    check($trench->autoRowsToReplace($wo, $sec, $freshAt)['blocked'] === 'untagged', 'H1-3 an auto row with no source tag blocks (untagged)');
    $pdo->exec('ROLLBACK TO SAVEPOINT h1');

    $pdo->exec('SAVEPOINT h1');
    $clearRows();
    $autoRow('إسفلتي رئيسي / فرعي', 20.0, TrenchCalcEngine::routeNoted('(AS) ' . TrenchCalcEngine::sourceTag($bundle, 1, 'AS'), 'شارع الملك'));
    check($trench->autoRowsToReplace($wo, $sec, $freshAt)['blocked'] === 'route_row', 'H1-4 a «— مسار:» row (even of this package) blocks (route_row)');
    $pdo->exec('ROLLBACK TO SAVEPOINT h1');

    $pdo->exec('SAVEPOINT h1');
    $clearRows();
    $autoRow('ترابي', 4.0, TrenchCalcEngine::AUTO_NOTE_PREFIX . ' (NG) ' . TrenchCalcEngine::sourceTag($goneDoc, 1, 'NG'));
    check($trench->autoRowsToReplace($wo, $sec, $freshAt)['blocked'] === 'other_drawing', 'H1-5 a row of a deleted document blocks (other_drawing)');
    $pdo->exec('ROLLBACK TO SAVEPOINT h1');

    // live #21772 (exit test round 3): the old rows carry no tag, the note is exactly «مستخرج آلياً من الكروكي» → blocked;
    // the existing flow («نقل أطوال الكروكي إلى جدول الحفريات») offers «استبدال», archives them, brings the new reading
    $pdo->exec('SAVEPOINT h1');
    $clearRows();
    $u1 = $autoRow('إسفلتي رئيسي / فرعي', 111.4, TrenchCalcEngine::AUTO_NOTE_PREFIX);
    $u2 = $autoRow('ترابي', 4.0, TrenchCalcEngine::AUTO_NOTE_PREFIX);
    $rb = $prep->buildBoq($wo, $uid, 'admin', 0);
    check((int)$rb['trench_replaced'] === 0 && (string)$rb['trench_needs_choice'] === BoqPreparationService::REREAD_CHOICE_NOTE,
        'H1-6 #21772 case: untagged «مستخرج آلياً من الكروكي» rows are not replaced on their own (the employee chooses)');
    $moveRows = OcrService::trenchRowsFromOcr($ocr->latestForDocument($wo, $sec), '802', 0, null, true)['rows'];
    $c0 = $trench->addExtractedRows($wo, $moveRows, $sec, null, '', $uid, '262003121 ص6.pdf', 'اختبار');
    check($c0['needs_choice'] !== null && (int)$c0['added'] === 0 && (int)$c0['archived'] === 0, 'H1-7 the existing move offers the choice screen («استبدال» / «إضافة مسار جديد»), nothing written');
    $c1 = $trench->addExtractedRows($wo, $moveRows, $sec, TrenchCalcEngine::MOVE_REPLACE, '', $uid, '262003121 ص6.pdf', 'اختبار');
    $left = $trench->listTrenchRows($wo);
    $leftIds = array_map('intval', array_column($left, 'id'));
    check($c1['refused'] === null && (int)$c1['archived'] === 2 && !in_array($u1, $leftIds, true) && !in_array($u2, $leftIds, true)
        && (int)$pdo->query("SELECT COUNT(*) FROM wo_trench_rows_archive WHERE work_order_id = {$wo} AND original_id IN ({$u1}, {$u2}) AND reason LIKE 'استُبدل بمخطط%'")->fetchColumn() === 2,
        'H1-8 «استبدال» archives both old rows (archiveTrenchRow, reason «استُبدل بمخطط …»), never a hard delete');
    $got = [];
    foreach ($left as $r) {
        if (preg_match('/\((AS|NG|T)\)/', (string)$r['notes'], $m) === 1) {
            $got[$m[1]][] = round((float)$r['length_m'], 2);
        }
    }
    ksort($got);
    $got = array_map(static fn(array $v): array => [round(array_sum($v), 2)], $got); // one row per segment since batch 34
    check($got === ['AS' => [60.2], 'NG' => [4.0], 'T' => [3.0]], 'H1-9 … and brings the new reading: AS 60.2 / T 3 / NG 4 (' . json_encode($got) . ')');
    // re-review M-1: once the employee chose, the «choose» line never comes back
    check((string)$prep->buildBoq($wo, $uid, 'admin', 0)['trench_needs_choice'] === '', 'RM1-1 after «استبدال» a later «جهّز» asks nothing (trench_needs_choice empty)');
    $pdo->exec('ROLLBACK TO SAVEPOINT h1');
    // re-review M-1: «إضافة مسار جديد» keeps the old untagged rows (and a row typed by hand) — the reading WAS moved, so a
    // later «جهّز» must not say «أطواله ما اتنقلتش» again
    $pdo->exec('SAVEPOINT h1');
    $clearRows();
    $autoRow('إسفلتي رئيسي / فرعي', 111.4, TrenchCalcEngine::AUTO_NOTE_PREFIX);
    $autoRow('ترابي', 4.0, TrenchCalcEngine::AUTO_NOTE_PREFIX);
    $pdo->prepare("INSERT INTO wo_trench_rows (work_order_id, street_layer, soil_type, lv_cables, mv_cables, length_m, protected_width, use_paver, tile_width, tile_type, notes, created_at)
        VALUES (:wo, 'ترابي', 'عاديه', 1, 0, 7, 0, 0, 0, '', 'إدخال يدوي', '2026-12-10 23:00:00')")->execute([':wo' => $wo]);
    check((string)$prep->buildBoq($wo, $uid, 'admin', 0)['trench_needs_choice'] === BoqPreparationService::REREAD_CHOICE_NOTE, 'RM1-2 before the choice: the line is there');
    $cr = $trench->addExtractedRows($wo, $moveRows, $sec, TrenchCalcEngine::MOVE_ADD_ROUTE, 'مسار الكروكي ص6', $uid, '262003121 ص6.pdf', 'اختبار');
    $rb = $prep->buildBoq($wo, $uid, 'admin', 0);
    check($cr['refused'] === null && (int)$cr['added'] === count($moveRows) && (string)$rb['trench_needs_choice'] === '' && (int)$rb['trench_replaced'] === 0
        && !in_array(BoqPreparationService::REREAD_CHOICE_NOTE, (array)$rb['preview_notes'], true),
        'RM1-3 after «إضافة مسار جديد» (old untagged + a hand row stay) a later «جهّز» asks nothing and replaces nothing');
    $pdo->exec('ROLLBACK TO SAVEPOINT h1');

    // review LOW-9: a CP row moved to the frame is tagged «:CP», as autoRowsToReplace / keptRowLine read it (never «:X»)
    $pdo->exec('SAVEPOINT h1');
    $clearRows();
    $cpRow = $moveRows[0];
    $cpRow['notes'] = preg_replace('/\((AS|NG|T)\)/', '(CP)', (string)$cpRow['notes'], 1);
    $cpRes = $trench->addExtractedRows($wo, [$cpRow], $sec, null, '', $uid, 'cp.pdf', 'اختبار');
    $cpNotes = implode(' ', array_column($trench->listTrenchRows($wo), 'notes'));
    check((int)$cpRes['added'] === 1 && str_contains($cpNotes, TrenchCalcEngine::sourceTag($sec, 1, 'CP')) && !str_contains($cpNotes, ':X]'),
        'LOW9-1 a CP row gets the tag ' . TrenchCalcEngine::sourceTag($sec, 1, 'CP'));
    $pdo->exec('ROLLBACK TO SAVEPOINT h1');

    // review M-2: (a) a row of this drawing the employee left out of the calculation stays («مستبعد من الحساب») but does
    // not hold its surface back — the new reading adds that surface; (b) a surface whose auto row the employee archived by
    // hand never comes back (as HorusReviewImporter::userArchivedSegments)
    $surfLens = static function () use ($trench, $wo): array {
        $g = [];
        $sum = []; // counted rows per surface (one row per segment since batch 34); excluded rows stay listed one by one
        foreach ($trench->listTrenchRows($wo) as $r) {
            if (preg_match('/\((AS|NG|T)\)/', (string)$r['notes'], $m) === 1) {
                if ((int)($r['calc_excluded'] ?? 0) === 1) {
                    $g[$m[1]][] = round((float)$r['length_m'], 2) . 'x';
                } else {
                    $sum[$m[1]] = round(($sum[$m[1]] ?? 0) + (float)$r['length_m'], 2);
                }
            }
        }
        foreach ($sum as $surf => $len) {
            $g[$surf][] = (string)$len;
        }
        ksort($g);
        return $g;
    };
    $pdo->exec('SAVEPOINT h1');
    $clearRows();
    $xAs = $autoRow('إسفلتي رئيسي / فرعي', 111.4, TrenchCalcEngine::AUTO_NOTE_PREFIX . ' (AS) ' . TrenchCalcEngine::sourceTag($bundle, 1, 'AS'));
    $xNg = $autoRow('ترابي', 9.0, TrenchCalcEngine::AUTO_NOTE_PREFIX . ' (NG) ' . TrenchCalcEngine::sourceTag($bundle, 2, 'NG'));
    $pdo->exec("UPDATE wo_trench_rows SET calc_excluded = 1 WHERE id = {$xNg}");
    $p = $trench->autoRowsToReplace($wo, $sec, $freshAt);
    check($p['blocked'] === null && $p['replace'] === [$xAs] && !in_array('NG', $p['kept_surfaces'], true) && count($p['kept']) === 1
        && str_contains(TrenchCalcEngine::keptRowLine($p['kept'][0]), TrenchCalcEngine::KEPT_EXCLUDED_LABEL),
        'M2-1 an excluded row is kept, titled «مستبعد من الحساب», and does not hold its surface (NG) back');
    $rb = $prep->buildBoq($wo, $uid, 'admin', 0);
    $g = $surfLens();
    check((int)$rb['trench_replaced'] === 1 && ($g['NG'] ?? []) === ['9x', '4'] && ($g['AS'] ?? []) === ['60.2']
        && in_array(TrenchCalcEngine::keptRowLine($p['kept'][0]), (array)$rb['preview_notes'], true),
        'M2-2 the build adds the new NG 4 beside the excluded NG 9 (listed in the preview), AS 111.4 → 60.2 (' . json_encode($g) . ')');
    $pdo->exec('ROLLBACK TO SAVEPOINT h1');

    $pdo->exec('SAVEPOINT h1');
    $clearRows();
    $aAs = $autoRow('إسفلتي رئيسي / فرعي', 111.4, TrenchCalcEngine::AUTO_NOTE_PREFIX . ' (AS) ' . TrenchCalcEngine::sourceTag($bundle, 1, 'AS'));
    $aNg = $autoRow('ترابي', 9.0, TrenchCalcEngine::AUTO_NOTE_PREFIX . ' (NG) ' . TrenchCalcEngine::sourceTag($bundle, 2, 'NG'));
    // the employee's «أرشف» on the AS row (public/index.php: archiveTrenchRow + audit data.row_archived)
    $trench->archiveTrenchRow($wo, $aAs, 'الموظف: مش حفر أسفلت', $uid);
    $audit->log($wo, 'data.row_archived', $uid, 'admin', null, ['table' => 'wo_trench_rows', 'archived_to' => 'wo_trench_rows_archive', 'original_id' => $aAs], 'الموظف: مش حفر أسفلت');
    $p = $trench->autoRowsToReplace($wo, $sec, $freshAt);
    check($p['blocked'] === null && $p['replace'] === [$aNg] && $p['archived_surfaces'] === ['AS'] && in_array('AS', $p['kept_surfaces'], true),
        'M2-3 a surface whose auto row the employee archived is held back (archived_surfaces AS)');
    $rb = $prep->buildBoq($wo, $uid, 'admin', 0);
    $g = $surfLens();
    check(!isset($g['AS']) && ($g['NG'] ?? []) === ['4'] && ($g['T'] ?? []) === ['3'], 'M2-4 the build never brings the archived AS back; NG 9 → 4, T 3 added (' . json_encode($g) . ')');
    // re-review LOW-2: the held-back surface is named in the preview, not silently missing
    check((int)$rb['trench_replaced'] > 0 && in_array('AS: اتشال بإيدك قبل كده، ما رجعش', (array)$rb['preview_notes'], true)
        && TrenchCalcEngine::archivedSurfaceLine('AS') === 'AS: ' . TrenchCalcEngine::ARCHIVED_SURFACE_LABEL,
        'RL2-1 the preview says «AS: اتشال بإيدك قبل كده، ما رجعش» (' . json_encode($rb['preview_notes'], JSON_UNESCAPED_UNICODE) . ')');
    $pdo->exec('ROLLBACK TO SAVEPOINT h1');

    // G2: the order has a sketch, no SAP file and no material row — SAP is never «missing before 155», only information
    $ev = (new RulesEngine($pdo))->evaluate($wo);
    $codes = array_column($ev['items'], 'rule_code');
    $byCode = array_column($ev['items'], null, 'rule_code');
    check((int)$pdo->query("SELECT COUNT(*) FROM wo_documents WHERE work_order_id = {$wo} AND doc_type = 'sap_excel' AND deleted_at IS NULL")->fetchColumn() === 0
        && (int)$pdo->query("SELECT COUNT(*) FROM wo_materials WHERE work_order_id = {$wo}")->fetchColumn() === 0, 'G2-0 the order has no SAP file and no material row');
    $v33 = $byCode['V-33'] ?? null;
    check($v33 === null || !str_contains((string)$v33['message'], 'SAP'), 'G2-1 no «مستندات أساسية ناقصة قبل 155: صرفية SAP» (V-33 never names SAP)');
    check(isset($byCode['D-02B']) && $byCode['D-02B']['severity'] === 'info' && str_contains((string)$byCode['D-02B']['title'], 'اختياري'),
        'G2-2 a plain information line instead (D-02B info, «اختياري»)');
    foreach ($ev['items'] as $f) {
        if (str_contains((string)$f['title'] . (string)$f['message'], 'SAP') && $f['rule_code'] !== 'D-02B') {
            check($f['severity'] === 'info', "G2-3 every other SAP line is information ({$f['rule_code']})");
        }
    }
    $row4 = array_values(array_filter(RulesEngine::buildPre155Checklist(['wo_type' => '802', 'status' => 'draft'], [], [], [], []), static fn(array $r): bool => $r['num'] === 4));
    check($row4 !== [] && !str_contains((string)$row4[0]['note'], 'SAP'), 'G2-4 the pre-155 checklist item 4 asks for the UDS balance + warehouse statement, not SAP');
    $penalty = (new RulesEngine($pdo))->evaluate($wo)['score'];
    $pdo->prepare("INSERT INTO wo_documents (work_order_id, doc_type, original_name, stored_name, mime_type, file_size, parse_status, uploaded_by)
        VALUES (:wo, 'sap_excel', 'sap.xlsx', 'r2_sap.xlsx', 'application/octet-stream', 10, 'parsed', :u)")->execute([':wo' => $wo, ':u' => $uid]);
    check((new RulesEngine($pdo))->evaluate($wo)['score'] === $penalty, 'G2-5 attaching a SAP file moves no readiness point (D-02B penalty 0)');

    // G3: an order whose only drawing is a sketch SECTION (kind sketch, 0.9) with an LV termination line and no drawing counts
    $pdo->exec("DELETE FROM wo_drawing_counts WHERE work_order_id = {$wo}");
    $pdo->prepare("INSERT INTO wo_boq_items (work_order_id, item_code, description, unit, quantity, contractor_unit_price, consultant_unit_price, contractor_line_total,
        consultant_line_total, source, verification_state, created_by) VALUES (:wo, '305010302', 'نهايات 300', 'EA', 2, 248, 29.76, 496, 59.52, 'manual', 'user_reviewed', :u)")
        ->execute([':wo' => $wo, ':u' => $uid]);
    $s1 = array_column((new RulesEngine($pdo))->evaluate($wo)['items'], null, 'rule_code')['S1-DRAWING'] ?? null;
    check($s1 !== null && $s1['severity'] === 'info', 'G3-1 the check still runs (S1-DRAWING info: the drawing counts are missing)');
    $shown = \MiPro\Helpers::ruleTitle('S1-DRAWING', (string)$s1['title']) . ' ' . \MiPro\Helpers::ruleMessage('S1-DRAWING', (string)$s1['message'], (string)$s1['title']);
    check(!str_contains($shown, 'ارفع المخطط') && str_contains($shown, 'الكروكي'), 'G3-2 with a sketch section the employee reads «أدخلها من الكروكي», never «ارفع المخطط»: ' . $shown);
    check(str_contains((string)$s1['message'], 'اختياري'), 'G3-3 the message says a vector drawing (PDF / DWG) is optional when a sketch exists');
    $pdo->exec("UPDATE wo_documents SET deleted_at = NOW() WHERE work_order_id = {$wo} AND doc_type = 'sketch'");
    $s1n = array_column((new RulesEngine($pdo))->evaluate($wo)['items'], null, 'rule_code')['S1-DRAWING'] ?? null;
    check($s1n !== null && \MiPro\Helpers::ruleTitle('S1-DRAWING', (string)$s1n['title']) === 'ناقص: ارفع المخطط', 'G3-4 with no sketch at all it still says «ناقص: ارفع المخطط»');
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack(); // the test leaves the database as it was
    }
    @unlink($upDir . DIRECTORY_SEPARATOR . 'wo_' . $wo . DIRECTORY_SEPARATOR . 'r2_sketch.pdf');
    @rmdir($upDir . DIRECTORY_SEPARATOR . 'wo_' . $wo);
    @rmdir($upDir);
}

echo "exit_round2: {$passed} PASS\n";
