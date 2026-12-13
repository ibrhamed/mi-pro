<?php
declare(strict_types=1);

/**
 * MI PRO — team suite «شهادة المختبر لوحدها ما تفضلش كروكي» + «طبّق الكل» leaves the unconfirmed material links:
 *   a lone lab-certificate PDF typed «الكروكي» by the system becomes «شهادة مختبر» and its certificate is read; a drawing
 *   with segment labels, a low-confidence reading and a type the person picked are only warned about; the employee can
 *   change the type back (the certificate block goes); lab cards of such an order need a person; the bulk apply skips
 *   «proposed» / «conflict» material links.
 * Synthetic PDFs only (made here in temp; no reference folder, no package file). Needs a Python with PyMuPDF.
 * Standalone: php tests/team/lab_pdf_kind.php with MIPRO_DB_NAME=mipro_test_<x> (any other DB is refused). Every write is
 * rolled back; its own temp files are removed. PASS / FAIL lines; exit 1 on any failure.
 */

$root = dirname(__DIR__, 2);
$dbName = (string)getenv('MIPRO_DB_NAME');
if (!str_starts_with($dbName, 'mipro_test_')) {
    fwrite(STDERR, "ABORT: MIPRO_DB_NAME must be a mipro_test_* database, not '" . ($dbName !== '' ? $dbName : '?') . "'.\n");
    exit(2);
}
require_once $root . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqPreparationService;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\DrawingReader;
use MiPro\ExcelParserService;
use MiPro\IntakeService;
use MiPro\OcrService;
use MiPro\PricingService;
use MiPro\RulesEngine;
use MiPro\SmartSuggestionEngine;
use MiPro\TrenchCalcEngine;
use MiPro\WorkOrderRepository;

$config = require (is_file($root . '/config/config.php') ? $root . '/config/config.php' : $root . '/config/config.example.php');
$pdo = Database::connect($config['db']);
if ((string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName) {
    fwrite(STDERR, "ABORT: connected to another database.\n");
    exit(2);
}

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};

$python = DrawingReader::pythonPath();
$check($python !== null && DocumentRepository::splitReady($pdo), 'LPK-0 a Python with PyMuPDF and the section columns of migration 087');
if ($python === null) {
    exit(1);
}

// ----------------------------------------------------------------------------------------------- synthetic PDFs
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mipro_lpk_' . bin2hex(random_bytes(4));
mkdir($tmp . DIRECTORY_SEPARATOR . 'up', 0700, true);
file_put_contents($tmp . DIRECTORY_SEPARATOR . 'gen.py', implode("\n", [
    'import json, sys, pymupdf as fitz',
    'doc = fitz.open()',
    'for words in json.load(open(sys.argv[1])):',
    '    page = doc.new_page()',
    '    for x, y, t in words:',
    '        page.insert_text((x, y), t, fontsize=9)',
    'doc.save(sys.argv[2])',
]));
$pdf = static function (string $name, array $pages) use ($tmp, $python): string {
    $json = $tmp . DIRECTORY_SEPARATOR . $name . '.json';
    $out = $tmp . DIRECTORY_SEPARATOR . $name . '.pdf';
    file_put_contents($json, json_encode($pages));
    shell_exec(escapeshellarg((string)$python) . ' -I -B ' . escapeshellarg($tmp . DIRECTORY_SEPARATOR . 'gen.py') . ' '
        . escapeshellarg($json) . ' ' . escapeshellarg($out));
    return $out;
};
// a certificate form: code · unit price · count · total per row (a blank row = the price only), the total below
$certPage = [[60, 50, 'Laboratory Of Building Materials']];
$y = 110;
foreach ([['307010005', '102.00', '2', '204.00'], ['307010001', '168.00'], ['307010002', '207.00'], ['307010003', '401.00'],
    ['307020001', '54.00', '1', '54.00'], ['307020003', '58.00'], ['307040001', '119.00', '1', '119.00'],
    ['307040002', '227.00', '1', '227.00'], ['307040003', '314.00', '1', '314.00']] as $r) {
    $certPage[] = [500, $y, $r[0]];
    $certPage[] = [200, $y, $r[1]];
    if (isset($r[2])) {
        $certPage[] = [160, $y, $r[2]];
        $certPage[] = [100, $y, $r[3]];
    }
    $y += 25;
}
$certPage[] = [100, $y + 25, '918.00'];
$labels = [[60, 200, '25.5AS 3.0NG 2.0CP 1.0T 25.7AS']];
$certPdf = $pdf('cert', [$certPage]);
$cert2Pdf = $pdf('cert2', [$certPage, [[60, 50, 'Laboratory Of Building Materials'], [60, 90, 'Proctor results of the site']]]);
$labSketchPdf = $pdf('labsketch', [array_merge([[60, 50, 'Laboratory Of Building Materials']], $labels)]);
$sketchPdf = $pdf('sketch', [$labels]);
$check(is_file($certPdf) && is_file($cert2Pdf) && is_file($labSketchPdf) && is_file($sketchPdf), 'LPK-0 the synthetic PDFs are made');

// ----------------------------------------------------------------------------------------------- services
putenv('MIPRO_UPLOADS_DIR=' . $tmp . DIRECTORY_SEPARATOR . 'up');
$docs = new DocumentRepository($pdo, $root);
$cat = new CatalogRepository($pdo);
$boq = new BoqRepository($pdo);
$audit = new AuditLogger($pdo);
$xl = new ExcelParserService($pdo, $cat, $boq);
$ocr = new OcrService($pdo);
$engine = new SmartSuggestionEngine($pdo, $cat, $boq, $audit);
$prep = new BoqPreparationService($pdo, $docs, $xl, $ocr, new TrenchCalcEngine($pdo, $cat, $boq), $boq, new RulesEngine($pdo), $audit, $engine);
$woRepo = new WorkOrderRepository($pdo);
$intake = new IntakeService($pdo, $root, $woRepo, $docs, $xl, $ocr, $prep);
$admin = (int)$pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
$docCount = static fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM wo_documents')->fetchColumn();
$count0 = $docCount();

$up = static fn(string $path, string $name): array => ['name' => $name, 'tmp_name' => $path, 'size' => filesize($path), 'error' => UPLOAD_ERR_OK, 'type' => 'application/pdf'];
// an empty open order of a price year, a new one each call (everything written on it is rolled back)
$used = [0];
$newOrder = static function (int $year) use ($pdo, &$used): int {
    $st = $pdo->prepare("SELECT w.id FROM work_orders w WHERE w.price_year = ? AND w.status <> 'approved' AND w.id NOT IN (" . implode(',', $used) . ")
        AND NOT EXISTS (SELECT 1 FROM wo_boq_items b WHERE b.work_order_id = w.id) AND NOT EXISTS (SELECT 1 FROM wo_ocr_results r WHERE r.work_order_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM wo_materials m WHERE m.work_order_id = w.id) AND NOT EXISTS (SELECT 1 FROM wo_documents d WHERE d.work_order_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM wo_trench_rows t WHERE t.work_order_id = w.id) AND NOT EXISTS (SELECT 1 FROM wo_versions v WHERE v.work_order_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM wo_financial_lifecycle f WHERE f.work_order_id = w.id AND f.collection_status <> 'pending')
        AND NOT EXISTS (SELECT 1 FROM wo_suggestion_feedback s WHERE s.work_order_id = w.id) ORDER BY w.id LIMIT 1");
    $st->execute([$year]);
    $id = (int)$st->fetchColumn();
    if ($id === 0) {
        throw new RuntimeException("no empty open order of {$year}");
    }
    $used[] = $id;
    return $id;
};
$events = static function (int $wo) use ($pdo): array {
    $st = $pdo->prepare("SELECT actor_role, before_json, after_json FROM audit_events WHERE work_order_id = ? AND event_type = 'document.kind_changed' ORDER BY id");
    $st->execute([$wo]);
    return $st->fetchAll();
};
$textOf = static fn(int $wo, int $doc): string => (string)($ocr->latestForDocument($wo, $doc)['extracted_text'] ?? '');
$ingest = static function (int $wo, string $path, string $name, ?string $type = null) use ($intake, $up, $admin): array {
    return (array)($intake->ingestFile($wo, $up($path, $name), $admin, $type)['doc'] ?? []);
};

$pdo->beginTransaction();
try {
    // ------------------------------------------------------------------------------------- converted, read, audited
    $a = $newOrder(2021);
    $d = $ingest($a, $certPdf, 'cert.pdf');
    $id = (int)($d['id'] ?? 0);
    $text = $textOf($a, $id);
    $ev = $events($a);
    $before = json_decode((string)($ev[0]['before_json'] ?? ''), true);
    $check(($d['doc_type'] ?? '') === 'lab_cert' && $d['kind_why'] === DocumentRepository::KIND_AUTO_LAB && (float)$d['kind_confidence'] >= DocumentRepository::KIND_ACCEPT
        && str_contains((string)$d['action_required'], 'اتحوّل') && str_contains((string)$d['parse_summary'], 'اتحوّل من الكروكي')
        && !DocumentRepository::kindUnset($d) && $intake->resplitCandidates($a) === [],
        'LPK-1 a lone certificate PDF uploaded without a type becomes «شهادة مختبر» (' . json_encode([$d['doc_type'] ?? null, $d['kind_why'] ?? null, $d['kind_confidence'] ?? null], JSON_UNESCAPED_UNICODE) . ')');
    $check(str_contains($text, 'LABGRID|confirmed|918.00') && OcrService::labCertificateState($ocr->listByOrder($a))['state'] === 'confirmed',
        'LPK-2 its certificate is read from the page image (' . json_encode(substr($text, -200)) . ')');
    $check(count($ev) === 1 && $ev[0]['actor_role'] === 'system' && ($before['doc_type'] ?? '') === 'sketch',
        'LPK-3 one audit document.kind_changed by the system with the old type «الكروكي» before');

    $b = $newOrder(2021);
    $d2 = $ingest($b, $cert2Pdf, 'cert2.pdf');
    $check(($d2['doc_type'] ?? '') === 'lab_cert' && $d2['kind_why'] === DocumentRepository::KIND_AUTO_LAB
        && (int)$pdo->query('SELECT COUNT(*) FROM wo_documents WHERE parent_doc_id = ' . (int)$d2['id'])->fetchColumn() === 0,
        'LPK-4 two pages that form ONE lab section: converted the same way (' . json_encode([$d2['doc_type'] ?? null, $d2['page_range'] ?? null], JSON_UNESCAPED_UNICODE) . ')');

    $c = $newOrder(2026);
    $d3 = $ingest($c, $certPdf, 'cert26.pdf');
    $check(($d3['doc_type'] ?? '') === 'lab_cert' && !str_contains($textOf($c, (int)$d3['id']), OcrService::LAB_GRID_HEADER),
        'LPK-5 a 2026 order: typed «شهادة مختبر», the page-image reader never runs (2021 only)');

    // ------------------------------------------------------------------------------------- not converted
    $e = $newOrder(2021);
    $s1 = $ingest($e, $labSketchPdf, 'labsketch.pdf');
    $s2 = $ingest($e, $sketchPdf, 'sketch.pdf');
    $check(($s1['doc_type'] ?? '') === 'sketch' && $s1['kind_why'] === DocumentRepository::KIND_LOOKS_LAB && $s1['kind_confidence'] === null
        && str_contains((string)$s1['action_required'], 'شهادة مختبر') && ($s2['doc_type'] ?? '') === 'sketch' && $s2['kind_why'] === null && $events($e) === [],
        'LPK-6 three or more segment labels: stays «الكروكي» (a warning when the sorter reads a lab page, nothing for a plain drawing) ('
        . json_encode([$s1['doc_type'] ?? null, $s1['kind_why'] ?? null, $s2['doc_type'] ?? null, $s2['kind_why'] ?? null], JSON_UNESCAPED_UNICODE) . ')');
    $res = $intake->checkLabCertificate($e, $s2, $textOf($e, (int)$s2['id']), false, $admin,
        [['doc_type' => 'other', 'suggested_doc_type' => 'lab_cert', 'confidence' => 0.6]]);
    $s2b = $docs->findById($e, (int)$s2['id']);
    $check(($res['converted'] ?? null) === false && $s2b['doc_type'] === 'sketch' && $s2b['kind_why'] === DocumentRepository::KIND_LOOKS_LAB && $events($e) === [],
        'LPK-7 a low-confidence lab reading: the type is not changed, warning only');
    $mixed = $intake->checkLabCertificate($e, array_merge($s2, ['kind_why' => null]), 'x', false, $admin,
        [['doc_type' => 'lab_cert', 'confidence' => 0.9], ['doc_type' => 'sketch', 'confidence' => 0.9]]);
    $check($mixed === null, 'LPK-8 not every section is a lab certificate: nothing at all');

    $f = $newOrder(2021);
    $p = $ingest($f, $certPdf, 'picked.pdf', 'sketch');
    $check(($p['doc_type'] ?? '') === 'sketch' && $p['kind_why'] === DocumentRepository::KIND_LOOKS_LAB && str_contains((string)$p['action_required'], 'شهادة مختبر')
        && !str_contains($textOf($f, (int)$p['id']), OcrService::LAB_GRID_HEADER) && $events($f) === [],
        'LPK-9 «الكروكي» picked by the person: the type stays, warning only');
    $idx = (string)file_get_contents($root . '/public/index.php');
    $route = substr($idx, (int)strpos($idx, "'#^/orders/([0-9]+)/documents/upload\$#'"), 3200);
    $check(str_contains($route, '$intakeSvc->checkLabCertificate($orderId, $doc,') && str_contains($route, "Security::flash('warning', \$labWarning)"),
        'LPK-10 the single upload route (the person picks the type) warns through the same check');
    $acc = $intake->changeSectionKind($f, (int)$p['id'], 'lab_cert', $admin, 'admin');
    $pa = $docs->findById($f, (int)$p['id']);
    $check($acc['ok'] && $pa['doc_type'] === 'lab_cert' && $pa['kind_why'] === DocumentRepository::KIND_BY_EMPLOYEE
        && str_contains($textOf($f, (int)$p['id']), 'LABGRID|confirmed|918.00'),
        'LPK-11 the employee accepts the suggestion: «شهادة مختبر», the certificate read (' . json_encode($acc, JSON_UNESCAPED_UNICODE) . ')');

    // ------------------------------------------------------------------------------------- needs_confirm, then back
    // a text-only reading (the old heuristic gives counts, no grid): the converted type alone holds the cards back
    $ocr->saveSectionText($a, $id, 'test', "--- PAGE 1 ---\n307010005\n307020001\n307040001\n10\n1020.00", 90);
    $labCard = static function (int $wo) use ($engine, $woRepo, $ocr): ?array {
        $cards = $engine->buildSuggestions((array)$woRepo->findById($wo), [], [], [], [], $ocr->listByOrder($wo));
        return array_column($cards, null, 'item_code')['307010005'] ?? null;
    };
    $auto = $labCard($a);
    $pdo->prepare('UPDATE wo_documents SET kind_why = ? WHERE id = ?')->execute([DocumentRepository::KIND_BY_EMPLOYEE, $id]);
    $byPerson = $labCard($a);
    $pdo->prepare('UPDATE wo_documents SET kind_why = ? WHERE id = ?')->execute([DocumentRepository::KIND_AUTO_LAB, $id]);
    $check($auto !== null && (float)$auto['quantity'] === 10.0 && !empty($auto['needs_confirm']) && BoqPreparationService::stageable([$auto], true) === []
        && $byPerson !== null && !empty($byPerson['needs_confirm']),
        'LPK-12 an order with a converted or re-typed lone certificate: its lab card needs a person (' . json_encode([$auto['quantity'] ?? null, $auto['needs_confirm'] ?? null]) . ')');

    $ocr->saveSectionText($a, $id, 'test', $text, 90); // the reading with its certificate block again
    $back = $intake->changeSectionKind($a, $id, 'sketch', $admin, 'admin');
    $da = $docs->findById($a, $id);
    $ev = $events($a);
    $before = json_decode((string)($ev[1]['before_json'] ?? ''), true);
    $check($back['ok'] && $da['doc_type'] === 'sketch' && $da['kind_why'] === DocumentRepository::KIND_BY_EMPLOYEE && count($ev) === 2
        && ($before['doc_type'] ?? '') === 'lab_cert' && !str_contains($textOf($a, $id), OcrService::LAB_GRID_HEADER)
        && OcrService::labCertificateState($ocr->listByOrder($a))['state'] === 'none',
        'LPK-13 the employee changes it back: «الكروكي», the certificate block gone, the old type audited (' . json_encode($back, JSON_UNESCAPED_UNICODE) . ')');
    $refused = $intake->changeSectionKind($e, (int)$s2['id'], 'nope', $admin, 'admin');
    $plain = $ingest($e, $sketchPdf, 'plain2.pdf');
    $check(!$refused['ok'] && !$intake->changeSectionKind($e, (int)$plain['id'], 'lab_cert', $admin, 'admin')['ok'],
        'LPK-14 an unknown type, or a whole document the system never questioned: refused');
    $pdo->prepare("UPDATE work_orders SET status = 'approved' WHERE id = ?")->execute([$b]);
    $locked = $intake->changeSectionKind($b, (int)$d2['id'], 'sketch', $admin, 'admin');
    $check(!$locked['ok'] && $docs->findById($b, (int)$d2['id'])['doc_type'] === 'lab_cert', 'LPK-15 a locked order: the type of a whole document does not change');

    // a reading verified by hand is the person's own: a change of type never cuts it
    $ocr->saveSectionText($a, $id, 'manual-verified', $text . "\nhand checked", 100);
    $intake->changeSectionKind($a, $id, 'lab_cert', $admin, 'admin');
    $intake->changeSectionKind($a, $id, 'sketch', $admin, 'admin');
    $check(str_contains($textOf($a, $id), OcrService::LAB_GRID_HEADER) && str_contains($textOf($a, $id), 'hand checked'),
        'LPK-19 a reading verified by hand stays whole through a type change and back');
    // a locked order: a certificate uploaded on it is warned about, never converted (it could not be changed back)
    $g = $newOrder(2021);
    $pdo->prepare("UPDATE work_orders SET status = 'approved' WHERE id = ?")->execute([$g]);
    $dg = $ingest($g, $certPdf, 'cert-locked.pdf');
    $dg = $docs->findById($g, (int)($dg['id'] ?? 0));
    $check($dg !== null && $dg['doc_type'] === 'sketch' && $dg['kind_why'] === DocumentRepository::KIND_LOOKS_LAB && $events($g) === [],
        'LPK-20 a locked order: warned only, the type stays (' . json_encode([$dg['doc_type'] ?? null, $dg['kind_why'] ?? null], JSON_UNESCAPED_UNICODE) . ')');

    // ------------------------------------------------------------------------------------- «طبّق الكل» and the links
    $mats = [['material_code' => '08121144', 'description' => 'TERM KIT, 15KV, 3X500MM2', 'net_qty' => 6.0],
        ['material_code' => '08121150', 'description' => 'SPLICE KIT, 15KV, 500MM2', 'net_qty' => 4.0]];
    foreach (['proposed', 'conflict'] as $status) {
        $pdo->prepare("UPDATE material_item_links SET status = ? WHERE material_code = '8121144' AND price_year = 2021")->execute([$status]);
        $pdo->prepare("UPDATE material_item_links SET status = 'active' WHERE material_code = '8121150' AND price_year = 2021")->execute([]);
        $wo = $newOrder(2021);
        $order = (array)$woRepo->findById($wo);
        $eng = new SmartSuggestionEngine($pdo, new CatalogRepository($pdo), $boq, $audit);
        $cards = $eng->buildSuggestions($order, [], $mats, [], [], []);
        $held = array_values(array_filter($cards, static fn(array $x): bool => !empty($x['link_unconfirmed']) && (float)$x['quantity'] > 0));
        $sure = array_values(array_filter($cards, static fn(array $x): bool => empty($x['link_unconfirmed']) && (float)$x['quantity'] > 0));
        $all = $eng->applySuggestions($order, $cards, null, $admin, 'admin');
        $codes = array_column($boq->listByOrder($wo), 'item_code');
        $check(count($held) === 1 && $held[0]['item_code'] === '305020402' && in_array('305020102', array_column($sure, 'item_code'), true)
            && $all['applied'] === count($sure) && $all['skipped_unconfirmed'] === 1 && !in_array('305020402', $codes, true) && in_array('305020102', $codes, true),
            "LPK-16 «{$status}» link: «طبّق الكل» applies the confirmed cards only and counts the one left (" . json_encode([$all, $codes]) . ')');
        $one = $eng->applySuggestions($order, $cards, '305020402', $admin, 'admin');
        $check($one['applied'] === 1 && $one['skipped_unconfirmed'] === 0 && in_array('305020402', array_column($boq->listByOrder($wo), 'item_code'), true),
            "LPK-17 «{$status}» link: its own card button applies it");
    }
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    foreach (glob($tmp . DIRECTORY_SEPARATOR . 'up' . DIRECTORY_SEPARATOR . 'wo_*' . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        @unlink($file);
    }
    foreach (glob($tmp . DIRECTORY_SEPARATOR . 'up' . DIRECTORY_SEPARATOR . 'wo_*') ?: [] as $dir) {
        @rmdir($dir);
    }
    foreach (glob($tmp . DIRECTORY_SEPARATOR . '*.*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($tmp . DIRECTORY_SEPARATOR . 'up');
    @rmdir($tmp);
}
$check($docCount() === $count0, 'LPK-18 everything rolled back');

echo $fails === 0 ? "=== lab_pdf_kind: all PASS ===\n" : "=== lab_pdf_kind: {$fails} FAIL ===\n";
exit($fails === 0 ? 0 : 1);
