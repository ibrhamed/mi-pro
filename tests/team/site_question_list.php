<?php
declare(strict_types=1);

/**
 * MI PRO — team suite «أسئلة الموقع من قائمة مواد الحزمة»: the package «قائمة المواد» is EVIDENCE for the equipment site
 * questions (SiteQuestionService::listForOrder) — never a BOQ row, never a suggested quantity (the read «المنفذ» is in the
 * evidence text only), SAP rows win.
 * Synthetic list pages only (no reference folder, no package file).
 * Standalone: php tests/team/site_question_list.php with MIPRO_DB_NAME=mipro_test_<x> (any other DB is refused). Every
 * database write is rolled back. Prints PASS / FAIL lines; exit 1 on any failure.
 */

$root = dirname(__DIR__, 2);
$dbName = (string)getenv('MIPRO_DB_NAME');
if (!str_starts_with($dbName, 'mipro_test_')) {
    fwrite(STDERR, "ABORT: MIPRO_DB_NAME must be a mipro_test_* database, not '" . ($dbName !== '' ? $dbName : '?') . "'.\n");
    exit(2);
}
require_once $root . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\OcrService;
use MiPro\PackageMaterialList;
use MiPro\SapRepository;
use MiPro\SiteQuestionService;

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

$cat = new CatalogRepository($pdo);
$boq = new BoqRepository($pdo);
$svc = new SiteQuestionService($pdo, $cat, $boq, new AuditLogger($pdo));

$oid = (int)$pdo->query("SELECT w.id FROM work_orders w WHERE w.price_year = 2021 AND w.wo_type = '802' AND w.status <> 'approved'
    AND NOT EXISTS (SELECT 1 FROM wo_boq_items b WHERE b.work_order_id = w.id) AND NOT EXISTS (SELECT 1 FROM wo_ocr_results r WHERE r.work_order_id = w.id)
    AND NOT EXISTS (SELECT 1 FROM wo_materials m WHERE m.work_order_id = w.id) AND NOT EXISTS (SELECT 1 FROM wo_site_answers a WHERE a.work_order_id = w.id)
    AND NOT EXISTS (SELECT 1 FROM wo_qty_calc_rows q WHERE q.work_order_id = w.id) ORDER BY w.id LIMIT 1")->fetchColumn();
$check($oid > 0, "SQL-0 the test database has an empty, open 802 order of 2021 (#{$oid})");
$st = $pdo->prepare('SELECT * FROM work_orders WHERE id = :i');
$st->execute([':i' => $oid]);
$order = (array)$st->fetch();

// ---------------------------------------------------------------------------------------------------------------------
// A scanned list page: [material, planned, actual] per row ('?' = the cell was not read); S/N 1, 2, 3 …, Balance right
// ---------------------------------------------------------------------------------------------------------------------
$pageText = static function (array $rows): string {
    $lines = [];
    foreach ($rows as $i => [$code, $planned, $actual]) {
        $balance = $actual === '?' ? '?' : (string)((int)$planned - (int)$actual);
        $lines[] = 'MLGRID|' . ($i + 1) . "|{$code}|1010401001|EA|{$planned}|{$actual}|{$balance}";
    }
    return "--- PAGE 4 (OCR:winrt-ar+tesseract) ---\nscanned page\n" . PackageMaterialList::GRID_HEADER . "\n" . implode("\n", $lines) . "\n";
};
$ocr = static fn(array $rows, int $doc = 1): array => [['id' => $doc, 'document_id' => $doc, 'original_name' => 'pkg.pdf', 'extracted_text' => $pageText($rows)]];
// all questions by id: [materials, ocr rows, sketch cabinet count, BOQ lines, order override]
$ask = static function (array $ocrRows, array $materials = [], int $sketch = 0, array $boqItems = [], array $over = []) use ($svc, $order): array {
    return array_column($svc->listForOrder($over + $order, $boqItems, $materials, [], $ocrRows, [], ['pillars_count' => $sketch]), null, 'q_id');
};
$pick = static fn(array $qs, string $q): array => [$qs[$q]['blocking'], $qs[$q]['suggested_qty'], $qs[$q]['suggested_tier'], $qs[$q]['package_evidence'] !== null];
$equipment = ['Q-08', 'Q-08B', 'Q-09', 'Q-10', 'Q-10B', 'Q-10C', 'Q-12', 'Q-12B'];
$none = $ask([]);
$silent = static fn(array $qs): bool => array_filter(array_column($qs, 'package_evidence')) === [];

$check($silent($none) && $pick($none, 'Q-08') === [false, null, null, false] && $pick($none, 'Q-12B') === [false, null, null, false],
    'SQL-1 no list on the order: the 802 cabinet questions are optional, no number, no evidence');

// 1. the cabinet is on the list, «المنفذ» not read (planned 1 is never the quantity)
$asks = [true, null, null, true]; // blocking, no suggested quantity, no tier, list evidence
$u = $ask($ocr([['8020201', '1', '1'], ['8312027', '1', '?']]));
$check($pick($u, 'Q-08') === $asks && $pick($u, 'Q-12B') === $asks
    && str_contains((string)$u['Q-08']['evidence'], 'قائمة مواد الحزمة') && str_contains((string)$u['Q-08']['evidence'], '«pkg.pdf» ص4 مسلسل 2')
    && str_contains((string)$u['Q-08']['evidence'], '«المنفذ» ما اتقراش')
    && str_contains((string)$u['Q-08']['evidence'], '8312027') && !str_contains((string)$u['Q-08']['evidence'], '8020201')
    && $pick($u, 'Q-08B') === $pick($none, 'Q-08B') && $pick($u, 'Q-09') === $pick($none, 'Q-09'),
    'SQL-2 unread «المنفذ»: Q-08 / Q-12B block with the source (file, page, serial) and no number; other kinds untouched');

// 2. a read figure is in the evidence text only (never the planned one, never a suggested quantity)
$r = $ask($ocr([['8312027', '5', '2']]));
$check($pick($r, 'Q-08') === $asks && $pick($r, 'Q-12B') === $asks && !$r['Q-08']['answered'] && !$r['Q-08']['already_in_boq']
    && str_contains((string)$r['Q-08']['evidence'], 'المنفذ 2 — «pkg.pdf» ص4 مسلسل 1') && !str_contains((string)$r['Q-08']['evidence'], 'المنفذ 5'),
    'SQL-3 read «المنفذ» 2 (planned 5): «المنفذ 2» in the text, no suggested quantity, the engineer types it');
$no = array_column(SiteQuestionService::bulkNoTargets(array_values($r)), 'q_id');
$check(!in_array('Q-08', $no, true) && !in_array('Q-12B', $no, true) && in_array('Q-14', $no, true)
    && !in_array('Q-08', array_column(SiteQuestionService::bulkNoTargets(array_values($u)), 'q_id'), true),
    'SQL-4 «الباقي: لا» never closes a question the list points to');

// 3. «المنفذ» 0 = not executed: exactly as without a list
$z = $ask($ocr([['8312027', '1', '0'], ['8321014', '3', '0']]));
$check($z == $none, 'SQL-5 «المنفذ» 0: every question exactly as today');

// 4. base / lock materials that say «PILLAR» are not cabinets
$a = $ask($ocr([['8312002', '1', '1'], ['8020210', '1', '1']]));
$check($a == $none, 'SQL-6 a fiberglass pillar base (8312002) and a mini-pillar lock (8020210) are not cabinets');

// 5. fiberglass cabinet → Q-08B, not Q-08
$f = $ask($ocr([['8312001', '1', '1'], ['8312002', '1', '1']]));
$check($pick($f, 'Q-08B') === $asks && $pick($f, 'Q-08') === $pick($none, 'Q-08') && $pick($f, 'Q-12B') === $asks
    && !str_contains((string)$f['Q-08B']['evidence'], '8312002'),
    'SQL-7 fiberglass cabinet: Q-08B (its base is not a second cabinet), Q-08 untouched, one earthing');

// 6. two cabinet materials, one unread: both said, no number
$two = $ask($ocr([['8312027', '1', '1'], ['8312028', '1', '?']]));
$check($pick($two, 'Q-08') === $asks && str_contains((string)$two['Q-08']['evidence'], '(مادة 8312027): المنفذ 1')
    && str_contains((string)$two['Q-08']['evidence'], '(مادة 8312028): «المنفذ» ما اتقراش'),
    'SQL-8 two cabinet rows, one unread: each said as the list has it, no number');

// 7. RMU and stations
$e = $ask($ocr([['8321014', '1', '1'], ['8561001', '2', '2'], ['8561007', '1', '1']]));
$check($pick($e, 'Q-09') === $asks && $pick($e, 'Q-10') === $asks && $pick($e, 'Q-10B') === $asks && $pick($e, 'Q-12') === $asks
    && str_contains((string)$e['Q-12']['evidence'], '8321014') && str_contains((string)$e['Q-12']['evidence'], '8561001')
    && str_contains((string)$e['Q-12']['evidence'], '8561007') && $pick($e, 'Q-08') === $pick($none, 'Q-08'),
    'SQL-9 RMU + stations: Q-09 / Q-10 / Q-10B / Q-12 block with the evidence, no number');

// 8. SAP rows win, per kind of equipment: same result and same text as without the list
$sap = [['material_code' => '8312027', 'description' => 'PILLAR,STL,400A,5WAY,W/O BASE,BEIGE', 'net_qty' => 1.0],
    ['material_code' => '8321014', 'description' => 'RMU,SF6,13.8KV,400A,CB,4WAY,3L+1C,N-E,OT', 'net_qty' => 1.0]];
$list = $ocr([['8312027', '3', '3'], ['8312001', '1', '1'], ['8321014', '2', '2'], ['8561001', '1', '1']]);
$with = $ask($list, $sap);
$without = $ask([], $sap);
$same = array_filter($equipment, static fn(string $q): bool => $q !== 'Q-10' && ($with[$q] ?? null) != ($without[$q] ?? null));
$check($same === [] && $pick($with, 'Q-10') === $asks,
    'SQL-10 SAP shows cabinet + RMU: their questions exactly as today; the station SAP does not show comes from the list'
    . ($same !== [] ? ' (changed: ' . implode(', ', $same) . ')' : ''));

// 9. the sketch already counts cabinets: Q-08 / Q-12B as today; a listed fiberglass one is asked without a number
$sk = $ask($ocr([['8312001', '1', '1']]), [], 1);
$skNone = $ask([], [], 1);
$check($sk['Q-08'] == $skNone['Q-08'] && $sk['Q-12B'] == $skNone['Q-12B'] && $pick($sk, 'Q-08B') === $asks,
    'SQL-11 sketch count kept; Q-08B gets the list evidence with no number');

// 10. approved order / unreadable list / item already in the BOQ: exactly as today
$check($silent($ask($ocr([['8312027', '1', '1']]), [], 0, [], ['status' => 'approved'])), 'SQL-12 an approved order takes nothing from the list');
$bad = [['id' => 1, 'document_id' => 1, 'extracted_text' => "--- PAGE 4 ---\nMaterial List 8312027 PILLAR 1 1\n"]];
$check($ask($bad) == $none, 'SQL-13 a scanned list that was not read cell by cell: exactly as today');
$line = [['item_code' => '308010101', 'quantity' => 1.0]];
$check($ask($ocr([['8312027', '4', '4']]), [], 0, $line)['Q-08'] == $ask([], [], 0, $line)['Q-08'],
    'SQL-14 the item is already in the BOQ: the question is as today');

// 11. two documents with different figures for the cabinet: said, no number
$c = $ask(array_merge($ocr([['8312027', '1', '1']], 1), $ocr([['8312027', '2', '2']], 2)));
$check($pick($c, 'Q-08') === $asks && str_contains((string)$c['Q-08']['evidence'], 'برقمين مختلفين'),
    'SQL-15 two different figures for the same cabinet: evidence, no number');

// 12. end to end through the gate (listForOrderId): blocked, nothing written to the BOQ, the answer is the engineer's
$pdo->beginTransaction();
try {
    $pdo->prepare("INSERT INTO wo_documents (work_order_id, mime_type, original_name, stored_name, uploaded_by, parse_status)
        VALUES (:w, 'application/pdf', 'pkg.pdf', 'sql-rolled-back', (SELECT MIN(id) FROM users), 'ocr_done')")->execute([':w' => $oid]);
    $docId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO wo_ocr_results (work_order_id, document_id, engine, extracted_text, confidence) VALUES (:w, :d, 'native-pdf', :t, 90)")
        ->execute([':w' => $oid, ':d' => $docId, ':t' => $pageText([['8312027', '1', '1']])]);
    $gate = $svc->checkApprovalGate($oid);
    $blocked = array_column($gate['unanswered_questions'], 'q_id');
    $accepted = $svc->acceptAllSuggested($oid, (int)$pdo->query('SELECT MIN(id) FROM users')->fetchColumn(), 'admin');
    $count = static function () use ($pdo, $oid): int {
        $st = $pdo->prepare("SELECT COUNT(*) FROM wo_boq_items WHERE work_order_id = :w AND item_code IN ('308010101', '310010001')");
        $st->execute([':w' => $oid]);
        return (int)$st->fetchColumn();
    };
    $still = array_column(SiteQuestionService::gateOpenQuestions($svc->listForOrderId($oid)), 'q_id');
    $check($gate['blocked'] && in_array('Q-08', $blocked, true) && in_array('Q-12B', $blocked, true) && $count() === 0
        && in_array('Q-08', $still, true) && in_array('Q-12B', $still, true),
        "SQL-16 the gate asks Q-08 / Q-12B; listing and «اقبل» ({$accepted}) write nothing for them");
} finally {
    $pdo->rollBack();
}

// 13. «yes» with no quantity on a list question is refused: nothing saved, still blocking; other questions as before
$admin = (int)$pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
$withList = static function (array $lines, callable $fn) use ($pdo, $oid, $pageText, $admin) {
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO wo_documents (work_order_id, mime_type, original_name, stored_name, uploaded_by, parse_status)
            VALUES (:w, 'application/pdf', 'pkg.pdf', 'sql-rolled-back', :u, 'ocr_done')")->execute([':w' => $oid, ':u' => $admin]);
        $docId = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO wo_ocr_results (work_order_id, document_id, engine, extracted_text, confidence) VALUES (:w, :d, 'native-pdf', :t, 90)")
            ->execute([':w' => $oid, ':d' => $docId, ':t' => $pageText($lines)]);
        return $fn();
    } finally {
        $pdo->rollBack();
    }
};
$rows = static function (string $table) use ($pdo, $oid): int {
    $st = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE work_order_id = :w");
    $st->execute([':w' => $oid]);
    return (int)$st->fetchColumn();
};
$refused = static function (string $qid, float $qty) use ($svc, $oid, $admin): bool {
    try {
        $svc->saveAnswer($oid, $qid, '', 'yes', $qty, $admin, 'admin');
    } catch (\RuntimeException $e) {
        return $e->getMessage() === SiteQuestionService::PACKAGE_LIST_NEEDS_QUANTITY;
    }
    return false;
};
$open = static fn(): array => array_column(SiteQuestionService::gateOpenQuestions($svc->listForOrderId($oid)), 'q_id');
$withList([['8312027', '1', '1']], static function () use ($check, $refused, $rows, $open, $svc, $oid, $admin): void {
    $none = $refused('Q-08', 0.0) && $refused('q-08', 0.0) && $refused('Q-08', -1.0) && $refused('Q-12B', 0.0004);
    $check($none && $rows('wo_site_answers') === 0 && $rows('wo_boq_items') === 0 && in_array('Q-08', $open(), true)
        && in_array('Q-12B', $open(), true), 'SQL-18 «yes» with 0 / negative / blank quantity is refused: nothing saved, still blocking');
    $svc->saveAnswer($oid, 'Q-08', '', 'yes', 1.0, $admin, 'admin');
    $billed = $rows('wo_boq_items') === 1;
    $check($billed && $refused('Q-08', 0.0) && $rows('wo_boq_items') === 1,
        'SQL-19 a quantity saves and bills; editing it to «yes» 0 afterwards is refused too');
    $svc->saveAnswer($oid, 'Q-12B', '', 'no', 0.0, $admin, 'admin');
    $svc->saveAnswer($oid, 'Q-14', '', 'yes', 0.0, $admin, 'admin');
    $check($rows('wo_site_answers') === 3 && !in_array('Q-12B', $open(), true),
        'SQL-20 «لا» on a list question and «yes» 0 on a question without the list are saved as before');
});

// 14. «all remaining: لا» skips the list questions too
$withList([['8312027', '1', '?']], static function () use ($check, $svc, $oid, $admin, $open): void {
    $n = $svc->bulkAnswerNo($oid, $admin, 'admin', false, true);
    $left = $open();
    $check($n > 0 && in_array('Q-08', $left, true) && in_array('Q-12B', $left, true),
        "SQL-21 all_remaining answers {$n} other question(s) «لا», never the list ones");
});

// 15. the gate (wo_materials only) and the screens (wo_materials + SAP movements) agree on the list questions
$withList([['8312001', '1', '1']], static function () use ($check, $pdo, $svc, $order, $oid, $pageText): void {
    $pdo->prepare("INSERT INTO sap_movements (wo_number, material_code, description, disbursed_qty, net_qty)
        VALUES (:w, '8312027', 'PILLAR,STL,400A,5WAY,W/O BASE,BEIGE', 1, 1)")->execute([':w' => $order['wo_number']]);
    $sap = (new SapRepository($pdo))->listByWoNumber((string)$order['wo_number']);
    $ocr = (new OcrService($pdo))->listByOrder($oid);
    $screen = array_column($svc->listForOrder($order, [], $sap, [], $ocr, [], []), null, 'q_id');
    $gate = array_column($svc->listForOrderId($oid), null, 'q_id');
    $check($screen['Q-08B']['package_evidence'] === null && $gate['Q-08B']['package_evidence'] === null
        && !$gate['Q-08B']['blocking'] && $screen['Q-08B']['blocking'] === $gate['Q-08B']['blocking'],
        'SQL-22 SAP movements hold a cabinet, the list a fiberglass one: neither the screen nor the gate asks from the list');
});

// 15b. a fully returned cabinet row (disbursed 1, returned 1) is not «in SAP»: the list still asks
$withList([['8312027', '1', '1']], static function () use ($check, $pdo, $svc, $order, $oid): void {
    $pdo->prepare("INSERT INTO sap_movements (wo_number, material_code, description, disbursed_qty, returned_qty, net_qty)
        VALUES (:w, '8312027', 'PILLAR,STL,400A,5WAY,W/O BASE,BEIGE', 1, 1, 0)")->execute([':w' => $order['wo_number']]);
    $gate = array_column($svc->listForOrderId($oid), null, 'q_id');
    $check(($gate['Q-08']['package_evidence'] ?? null) !== null && $gate['Q-08']['blocking'],
        'SQL-26 a fully returned SAP cabinet row does not hide the list evidence');
});

// 16. a conflict with every «المنفذ» 0 gives nothing; a real one names the files
$two = static fn(string $a1, string $a2): array => [
    ['id' => 1, 'document_id' => 1, 'original_name' => 'a.pdf', 'extracted_text' => $pageText([['8312027', '1', $a1]])],
    ['id' => 2, 'document_id' => 2, 'original_name' => 'b.pdf', 'extracted_text' => $pageText([['8312027', '2', $a2]])]];
$check($ask($two('0', '0')) == $none, 'SQL-23 two copies, «المنفذ» 0 in both (only «المخطط» differs): exactly as today');
$txt = (string)$ask($two('0', '2'))['Q-08']['evidence'];
$check(str_contains($txt, '«a.pdf» ص4') && str_contains($txt, '«b.pdf» ص4'), 'SQL-24 a real conflict names both files');

// 17. the quick-approve screen: evidence on the card, a required box, «لا» without it
$flow = (string)file_get_contents($root . '/templates/orders/approve_flow.php');
$check(str_contains((string)file_get_contents($root . '/src/ApproveFlowService.php'), "'package_evidence' => \$q['package_evidence']")
    && str_contains($flow, 'data-package-evidence') && str_contains($flow, "' required'") && str_contains($flow, "' formnovalidate'"),
    'SQL-25 the quick-approve screen shows the list evidence, requires the quantity, «لا» skips the check');

$tpl = (string)file_get_contents($root . '/templates/orders/tabs/review.php');
$check(substr_count($tpl, 'data-package-evidence') === 2 && substr_count($tpl, 'formnovalidate') === 2,
    'SQL-17 the review tab shows the list evidence in both question lists (no default 1 on a list question)');

echo $fails === 0 ? "=== site_question_list: all PASS ===\n" : "=== site_question_list: {$fails} FAIL ===\n";
exit($fails === 0 ? 0 : 1);
