<?php
declare(strict_types=1);

/**
 * MI PRO Migration 005 — FIX_PLAN P0-2 (approved option A, 2026-12-06).
 *
 *  1. Site-question item codes per price-list year (Q-01, Q-06, Q-08, Q-10, Q-14), as audited in
 *     docs/audits/P0-2_site_question_codes.md.
 *  2. Q-13 «فصل تيار»: no outage/shutdown item exists in the 2021 or 2026 contract → codes cleared and the
 *     question marked «بدون بند تعاقدي» (code makes it informational / non-blocking). Not deleted, not deactivated.
 *  3. Demo catalog rows D-01..D-15 (non-contract codes, invented prices): is_active = 0 and category flagged
 *     «[DEMO]». Not deleted. Inactive rows are excluded from every catalog lookup and search in code.
 *  4. Missing 2021 contractor prices (price_2021 IS NULL) filled ONLY from the official 2021 contract price
 *     list (SEC export «2021_عقد الكهرباء.xlsx», column K «سعر الشراء»); one row per item with its source row,
 *     recorded in audit_events. Data file: database/migrations/data/005_price_2021_from_contract_2021.csv
 *  5. BOQ rows still carrying the old wrong question codes are re-coded and re-priced for their order's year.
 *
 * Everything runs in ONE transaction. Idempotent: values already equal to the target are skipped.
 * Usage:  php database/migrations/005_p02_question_codes_and_catalog.php --dry-run   (applies, reports, rolls back)
 *         php database/migrations/005_p02_question_codes_and_catalog.php             (applies and commits)
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\PricingService;
use MiPro\SiteQuestionService;

const P02_SOURCE_FILE = 'D:\\Deskt\\HORUS_LARAVEL_DATA\\contract-sources\\2021_عقد الكهرباء.xlsx';
const P02_SOURCE_SHA256 = '7017f65bd0cad641488de60793b6fdeba09d5ff0709205436e1775a458d50df8';

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$audit = new AuditLogger($pdo);
$catalog = new CatalogRepository($pdo);
$boqRepo = new BoqRepository($pdo);
$pricing = new PricingService($catalog);

// q_id => [new code 2021, new code 2026, old code 2021, old code 2026]
$questionFixes = [
    'Q-01' => ['309010515', '308010515', '311000001', '310000001'],
    'Q-06' => ['505020002', '505020002', '302010001', '302010001'],
    'Q-08' => ['308010101', '307010101', '309010515', '308010515'],
    'Q-10' => ['309020203', '308020203', '308020101', '307020101'],
    'Q-14' => ['503010001', '503010001', '308010520', '308010520'],
];
// Codes that never existed in either catalog: BOQ rows carrying them came from the wrong question mapping.
$deadBoqCodes = ['311000001' => 'Q-01', '310000001' => 'Q-01', '308010520' => 'Q-14'];

$snapshot172 = static function () use ($pdo): array {
    $wo = $pdo->query('SELECT contractor_total, consultant_total FROM work_orders WHERE id = 172')->fetch(PDO::FETCH_ASSOC) ?: [];
    $svc = new SiteQuestionService($pdo, new CatalogRepository($pdo), new BoqRepository($pdo), new AuditLogger($pdo));
    $qs = $svc->listForOrderId(172);
    $gate = $svc->checkApprovalGate(172);
    $errors = (int)$pdo->query("SELECT COUNT(*) FROM wo_warnings WHERE work_order_id = 172 AND severity = 'error'")->fetchColumn();
    $unverified = (int)$pdo->query("SELECT COUNT(*) FROM wo_boq_items WHERE work_order_id = 172 AND verification_state = 'auto_extracted'")->fetchColumn();
    return [
        'contractor_total' => $wo['contractor_total'] ?? null,
        'consultant_total' => $wo['consultant_total'] ?? null,
        'questions' => count($qs),
        'blocking_unanswered_questions' => $gate['unanswered_count'],
        'rule_errors' => $errors,
        'unverified_boq' => $unverified,
        'blockers_total' => $errors + $unverified + $gate['unanswered_count'],
    ];
};

$before172 = $snapshot172();
$report = ['questions' => 0, 'q13' => 0, 'demo' => 0, 'prices' => 0, 'prices_skipped' => 0, 'boq' => [], 'answers' => 0];

$pdo->beginTransaction();
try {
    // 1. Question codes
    $sel = $pdo->prepare('SELECT * FROM site_questions WHERE q_id = :q LIMIT 1');
    $upd = $pdo->prepare('UPDATE site_questions SET item_code_2021 = :c21, item_code_2026 = :c26 WHERE id = :id');
    foreach ($questionFixes as $qid => [$new21, $new26]) {
        $sel->execute([':q' => $qid]);
        $q = $sel->fetch(PDO::FETCH_ASSOC);
        if (!$q || ((string)$q['item_code_2021'] === $new21 && (string)$q['item_code_2026'] === $new26)) {
            continue;
        }
        $upd->execute([':c21' => $new21, ':c26' => $new26, ':id' => $q['id']]);
        $audit->log(null, 'data.site_question_code_corrected', null, 'system',
            ['q_id' => $qid, 'item_code_2021' => $q['item_code_2021'], 'item_code_2026' => $q['item_code_2026']],
            ['q_id' => $qid, 'item_code_2021' => $new21, 'item_code_2026' => $new26],
            'P0-2 (موافقة المستخدم — الخيار A): تصحيح كود بند سؤال الموقع حسب سنة قائمة الأسعار — docs/audits/P0-2_site_question_codes.md');
        $report['questions']++;
    }

    // 2. Q-13 → «بدون بند تعاقدي» (informational, non-blocking in code)
    $sel->execute([':q' => 'Q-13']);
    $q13 = $sel->fetch(PDO::FETCH_ASSOC);
    if ($q13 && ((string)$q13['item_code_2021'] !== '' || (string)$q13['item_code_2026'] !== '')) {
        $hint = 'بدون بند تعاقدي — لا يوجد بند فصل/إعادة تيار (Outage) في عقدي 2021 و2026؛ السؤال للتوثيق فقط ولا يمنع الاعتماد. ' . (string)$q13['source_hint'];
        $pdo->prepare("UPDATE site_questions SET item_code_2021 = '', item_code_2026 = '', source_hint = :h WHERE id = :id")
            ->execute([':h' => $hint, ':id' => $q13['id']]);
        $audit->log(null, 'data.site_question_no_contract_item', null, 'system',
            ['q_id' => 'Q-13', 'item_code_2021' => $q13['item_code_2021'], 'item_code_2026' => $q13['item_code_2026'], 'source_hint' => $q13['source_hint']],
            ['q_id' => 'Q-13', 'item_code_2021' => '', 'item_code_2026' => '', 'blocking' => false],
            'P0-2: Q-13 كان مربوطاً بـ 310000005 (صيانة محول)، ولا يوجد بند فصل تيار في كتالوج 2021 أو 2026 → «بدون بند تعاقدي»');
        $report['q13'] = 1;
    }

    // 3. Demo catalog rows
    $demo = $pdo->query("SELECT id, item_code, category, is_active, contractor_price FROM contract_items WHERE item_code REGEXP '^D-[0-9]{2}$'")->fetchAll(PDO::FETCH_ASSOC);
    $demoUpd = $pdo->prepare("UPDATE contract_items SET is_active = 0, category = :cat WHERE id = :id");
    foreach ($demo as $d) {
        $cat = str_starts_with((string)$d['category'], '[DEMO]') ? (string)$d['category'] : '[DEMO] ' . $d['category'];
        if ((int)$d['is_active'] === 0 && $cat === (string)$d['category']) {
            continue;
        }
        $demoUpd->execute([':cat' => $cat, ':id' => $d['id']]);
        $audit->log(null, 'data.catalog_demo_deactivated', null, 'system', $d, ['is_active' => 0, 'category' => $cat],
            'P0-2: بند تجريبي (demo) بكود غير تعاقدي وسعر غير موثق — أُوقف ولم يُحذف، ومستبعد من التسعير والبحث');
        $report['demo']++;
    }

    // 4. Missing 2021 contractor prices from the official 2021 contract price list
    $csv = array_map('str_getcsv', file(__DIR__ . '/data/005_price_2021_from_contract_2021.csv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    array_shift($csv);
    $cur = $pdo->prepare('SELECT id, item_code, code_2021, price_2021 FROM contract_items WHERE id = :id');
    $priceUpd = $pdo->prepare('UPDATE contract_items SET price_2021 = :p WHERE id = :id AND price_2021 IS NULL');
    foreach ($csv as [$id, $itemCode, $code21, $price, $srcRow, $corr]) {
        $cur->execute([':id' => (int)$id]);
        $row = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$row || (string)$row['code_2021'] !== $code21 || (string)$row['item_code'] !== $itemCode || $row['price_2021'] !== null) {
            $report['prices_skipped']++;
            continue;
        }
        $priceUpd->execute([':p' => $price, ':id' => (int)$id]);
        $audit->log(null, 'data.catalog_price_2021_filled', null, 'system',
            ['catalog_id' => (int)$id, 'item_code' => $itemCode, 'code_2021' => $code21, 'price_2021' => null],
            ['price_2021' => (float)$price, 'source' => P02_SOURCE_FILE, 'source_sha256' => P02_SOURCE_SHA256, 'source_cell' => "Sheet1!K{$srcRow}", 'source_code' => "21/{$code21}", 'corroboration' => $corr],
            "P0-2: سعر مقاول 2021 من قائمة أسعار العقد الموحد 2021 (Sheet1!K{$srcRow})");
        $report['prices']++;
    }

    // 5. BOQ rows still carrying codes that exist in no catalog (old question mapping)
    $in = implode(',', array_map(static fn($c) => $pdo->quote((string)$c), array_keys($deadBoqCodes)));
    $rows = $pdo->query("SELECT b.*, w.contract_no, w.price_year, w.status FROM wo_boq_items b JOIN work_orders w ON w.id = b.work_order_id WHERE w.deleted_at IS NULL AND b.item_code IN ({$in})")->fetchAll(PDO::FETCH_ASSOC);
    $boqUpd = $pdo->prepare('UPDATE wo_boq_items SET contract_item_id = :cid, item_code = :code, description = :d, unit = :u, contractor_unit_price = :cp, consultant_unit_price = :sp, contractor_line_total = :ct, consultant_line_total = :st, notes = CONCAT(COALESCE(notes, \'\'), :note) WHERE id = :id');
    foreach ($rows as $b) {
        if ((string)$b['status'] === 'approved') {
            $report['boq'][] = "SKIP approved order {$b['work_order_id']} row {$b['id']}";
            continue;
        }
        $qid = $deadBoqCodes[(int)$b['item_code']] ?? $deadBoqCodes[(string)$b['item_code']];
        $year = CatalogRepository::detectPriceYear($b);
        $newCode = $year === 2021 ? $questionFixes[$qid][0] : $questionFixes[$qid][1];
        $r = $pricing->resolveItemForOrder($newCode, $b);
        if (!$r['found']) {
            $report['boq'][] = "SKIP row {$b['id']}: {$newCode} not found for {$year}";
            continue;
        }
        $qty = (float)$b['quantity'];
        $ct = $r['contractor_price'] === null ? 0.0 : round($qty * (float)$r['contractor_price'], 2);
        $st = $r['consultant_price'] === null ? 0.0 : round($qty * (float)$r['consultant_price'], 2);
        $boqUpd->execute([
            ':cid' => $r['catalog_id'], ':code' => $r['target_code'], ':d' => $r['description'], ':u' => $r['unit'],
            ':cp' => $r['contractor_price'], ':sp' => $r['consultant_price'], ':ct' => $ct, ':st' => $st,
            ':note' => " [P0-2: الكود {$b['item_code']} غير موجود بالكتالوج → {$r['target_code']} حسب أسعار {$year}]", ':id' => $b['id'],
        ]);
        $boqRepo->recalculateTotals((int)$b['work_order_id']);
        $audit->log((int)$b['work_order_id'], 'data.boq_code_corrected', null, 'system',
            ['row_id' => (int)$b['id'], 'item_code' => $b['item_code'], 'description' => $b['description'], 'contractor_unit_price' => $b['contractor_unit_price'], 'contractor_line_total' => $b['contractor_line_total']],
            ['item_code' => $r['target_code'], 'description' => $r['description'], 'contractor_unit_price' => $r['contractor_price'], 'contractor_line_total' => $ct, 'price_year' => $year],
            "P0-2: تصحيح بند {$qid} في بيان الأعمال حسب سنة أسعار عقد الأمر");
        $report['boq'][] = "order {$b['work_order_id']} row {$b['id']}: {$b['item_code']} → {$r['target_code']} ({$year}) × {$qty} @ " . ($r['contractor_price'] ?? 'NULL') . " = {$ct}";
    }

    // 6. Saved site answers pointing at the old codes
    $ansUpd = $pdo->prepare('UPDATE wo_site_answers a JOIN work_orders w ON w.id = a.work_order_id SET a.item_code = :new WHERE a.question_key = :q AND a.item_code = :old AND w.price_year = :y');
    foreach ($questionFixes as $qid => [$new21, $new26, $old21, $old26]) {
        $ansUpd->execute([':new' => $new21, ':q' => $qid, ':old' => $old21, ':y' => 2021]);
        $report['answers'] += $ansUpd->rowCount();
        $ansUpd->execute([':new' => $new26, ':q' => $qid, ':old' => $old26, ':y' => 2026]);
        $report['answers'] += $ansUpd->rowCount();
    }

    $after172 = $snapshot172();
    if ($dryRun) {
        $pdo->rollBack();
    } else {
        $pdo->commit();
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 005 FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(1);
}

echo ($dryRun ? "DRY-RUN (rolled back) " : "APPLIED ") . "MIGRATION 005 on DB={$config['db']['name']}\n";
echo "question codes corrected={$report['questions']} | Q-13 no-contract-item={$report['q13']} | demo deactivated={$report['demo']} | price_2021 filled={$report['prices']} (skipped {$report['prices_skipped']}) | answers re-coded={$report['answers']}\n";
echo "BOQ:\n  " . implode("\n  ", $report['boq'] ?: ['(none)']) . "\n";
echo 'ORDER 172 BEFORE: ' . json_encode($before172) . "\n";
echo 'ORDER 172 AFTER (rule_errors re-evaluated only after apply): ' . json_encode($after172) . "\n";
