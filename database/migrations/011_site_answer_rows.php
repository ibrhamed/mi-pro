<?php
declare(strict_types=1);

/**
 * MI PRO Migration 011 — RN-007 / RN-008 (Phase 1, step 9): exactly ONE BOQ row per answered site question.
 *
 * Root cause: answers saved while site_questions still had the old codes stored those codes in wo_site_answers, and
 * saveSiteAnswer always ADDED a BOQ row; 005 then re-coded rows by the 2021 code, so answers landed on wrong items and
 * duplicated existing rows (order 172: 308010515 ×3, 310000020 ×2, 310000023 ×2, Q-10 on 307020101 …).
 *
 *  1. Schema (DDL auto-commits in MySQL → runs first): wo_boq_items_archive + wo_trench_rows_archive (RowArchive).
 *     --dry-run creates them as session TEMPORARY tables (no auto-commit, nothing left behind).
 *  2. Data, ONE transaction:
 *     a. every «yes» answer (qty > 0): the question's code from site_questions for the order's price year (after the
 *        010 header correction), resolved through PricingService for the order's contract. Kept row = the answer's own
 *        row (else the oldest row of that item, else a new row) with the resolved code / description / unit / prices
 *        and quantity = the answer; every other row of that item on the order is archived then removed
 *        (TrenchCalcEngine::syncSiteAnswerBoqRow — the same code the app now runs on every answer).
 *        wo_site_answers.item_code → the resolved code (answer time kept). Unknown year, code not in the contract's
 *        catalog, question not in site_questions, two answers on one item, approved order → exception, untouched.
 *        «no» / zero answers get the question's code for the contract year too (no BOQ change).
 *     b. order 172 R-04 (docs/reports/order172_trench_review.md): trench rows 302 (= 237), 349/350/351 (= 303/304/305)
 *        and 352 (template mv_network_460, wrong for type 430) archived then removed — each guarded by id + order +
 *        content; content mismatch → exception, untouched. When trench rows were archived in this run, the BOQ rows the
 *        trench rules generated are recomputed (TrenchCalcEngine::calculateAndSyncBoq — archives what it replaces, never
 *        touches confirmed suggestions; new rows stay auto_extracted), and the mv_network_460 template BOQ rows
 *        (2368, 2369, 2372, 2373 — same wrong scenario) are archived (guarded by id + order + code + source_ref).
 *     Prerequisites checked (abort otherwise): 010 (header_source), 005 (site_questions codes), 008 (2021 catalog).
 *     The price year comes only from the contract (CatalogRepository::contractPriceYear); unknown → exception.
 *     c. every BOQ order (not the 'olap_header' stubs): stored totals recomputed when they differ from the BOQ, rules
 *        re-evaluated (RulesEngine::evaluate) — kept only when the warnings / score actually change (savepoint), so a
 *        re-run changes 0 rows.
 *
 * Idempotent (a second run changes 0 rows). --dry-run applies the data, reports, rolls back.
 * Writes docs/reports/migration011_<db>_<dryrun|apply>.md.
 * Run order (step 9): 007 → scripts/import_olap.php → 009 → 010 → 005 → 008 → 011.
 * Usage: php database/migrations/011_site_answer_rows.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\PricingService;
use MiPro\RowArchive;
use MiPro\RulesEngine;
use MiPro\SiteQuestionService;
use MiPro\TrenchCalcEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

foreach (['site_questions' => 'the base schema', 'wo_site_answers' => 'the base schema', 'wo_boq_items' => 'the base schema', 'wo_trench_rows' => 'the base schema'] as $t => $by) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply {$by} first.\n");
        exit(1);
    }
}
$woCols = array_column($pdo->query('SHOW COLUMNS FROM work_orders')->fetchAll(PDO::FETCH_ASSOC), 'Field');
if (!in_array('header_source', $woCols, true)) {
    fwrite(STDERR, "work_orders.header_source missing — apply migration 010 (OLAP headers) first: answers are re-coded for the corrected contract year.\n");
    exit(1);
}

// 005 must be applied: answers are re-coded with site_questions codes — run before 005 (live still has the old codes)
// 011 would re-create the RN-007 bug. Checked on the codes 005 corrects (Q-01, Q-08, Q-10: 2021 / 2026).
$m005 = ['Q-01' => ['309010515', '308010515'], 'Q-08' => ['308010101', '307010101'], 'Q-10' => ['309020203', '308020203']];
$sq = $pdo->query("SELECT q_id, item_code_2021, item_code_2026 FROM site_questions WHERE q_id IN ('Q-01', 'Q-08', 'Q-10')")->fetchAll(PDO::FETCH_ASSOC);
$sqMap = [];
foreach ($sq as $row) {
    $sqMap[(string)$row['q_id']] = [(string)$row['item_code_2021'], (string)$row['item_code_2026']];
}
foreach ($m005 as $qid => $want) {
    if (($sqMap[$qid] ?? null) !== $want) {
        fwrite(STDERR, "site_questions {$qid} = " . json_encode($sqMap[$qid] ?? null) . ', expected ' . json_encode($want) . " — apply migration 005 (question codes) first.\n");
        exit(1);
    }
}
// 008 must be applied: the 2021 catalog is complete (every «add_2021_only» row of its data file present).
$m008Adds = [];
foreach (array_slice(array_map('str_getcsv', file(__DIR__ . '/data/008_catalog_2021_completion.csv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)), 1) as $row) {
    if (($row[0] ?? '') === 'add_2021_only') {
        $m008Adds[] = (string)$row[2];
    }
}
$m008In = implode(',', array_map(static fn($c) => $pdo->quote($c), $m008Adds));
$m008Have = $m008Adds === [] ? 0 : (int)$pdo->query("SELECT COUNT(DISTINCT item_code) FROM contract_items WHERE item_code IN ({$m008In})")->fetchColumn();
if ($m008Adds === [] || $m008Have !== count(array_unique($m008Adds))) {
    fwrite(STDERR, "2021 catalog incomplete ({$m008Have}/" . count(array_unique($m008Adds)) . " rows of migration 008) — apply migration 008 first.\n");
    exit(1);
}

// ---- 1. schema
$ddl = RowArchive::schemaPlan($pdo, $dryRun);
foreach ($ddl as $q) {
    echo ($dryRun ? 'RUN (session TEMPORARY, dry-run): ' : 'RUN: ') . preg_replace('/\s+/', ' ', $q) . "\n";
    $pdo->exec($q);
}

$audit = new AuditLogger($pdo);
$catalog = new CatalogRepository($pdo);
$boqRepo = new BoqRepository($pdo);
$trench = new TrenchCalcEngine($pdo, $catalog, $boqRepo);
$pricing = new PricingService($catalog);
$rules = new RulesEngine($pdo);
$archiver = new RowArchive($pdo);
$t0 = microtime(true);

$scope = array_map('intval', $pdo->query("SELECT id FROM work_orders WHERE deleted_at IS NULL AND operational_stage <> 'olap_header' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));

$fmtQty = static fn($v): string => rtrim(rtrim(number_format((float)$v, 3, '.', ''), '0'), '.');
$warnSig = static function (int $id) use ($pdo): array {
    $w = $pdo->prepare('SELECT rule_code, severity, title, message FROM wo_warnings WHERE work_order_id = :id ORDER BY rule_code, severity, title, message');
    $w->execute([':id' => $id]);
    $rows = $w->fetchAll(PDO::FETCH_NUM);
    $s = $pdo->prepare('SELECT readiness_score FROM work_orders WHERE id = :id');
    $s->execute([':id' => $id]);
    return [
        'sig'      => md5(json_encode([$rows, (string)$s->fetchColumn()], JSON_UNESCAPED_UNICODE)),
        'warnings' => count($rows),
        'errors'   => count(array_filter($rows, static fn($r) => $r[1] === 'error')),
    ];
};
$snapshot = static function (int $id) use ($pdo, $warnSig, $fmtQty): array {
    $o = $pdo->prepare('SELECT wo_number, contractor_total, consultant_total, readiness_score FROM work_orders WHERE id = :id');
    $o->execute([':id' => $id]);
    $wo = $o->fetch(PDO::FETCH_ASSOC) ?: [];
    $b = $pdo->prepare('SELECT item_code, quantity FROM wo_boq_items WHERE work_order_id = :id ORDER BY item_code, id');
    $b->execute([':id' => $id]);
    $lines = array_map(static fn($r) => $r['item_code'] . '×' . $fmtQty($r['quantity']), $b->fetchAll(PDO::FETCH_ASSOC));
    $t = $pdo->prepare('SELECT COUNT(*) FROM wo_trench_rows WHERE work_order_id = :id');
    $t->execute([':id' => $id]);
    return [
        'wo_number'        => (string)($wo['wo_number'] ?? ''),
        'contractor_total' => (float)($wo['contractor_total'] ?? 0),
        'consultant_total' => (float)($wo['consultant_total'] ?? 0),
        'score'            => (int)($wo['readiness_score'] ?? 0),
        'lines'            => $lines,
        'trench_rows'      => (int)$t->fetchColumn(),
    ] + $warnSig($id);
};

$r = [
    'answers_moved' => [], 'rows_synced' => [], 'archived_boq' => [], 'archived_trench' => [], 'trench_already' => [],
    'trench_recalc' => ['archived' => [], 'generated' => [], 'review_carried' => []], 'archived_template' => [],
    'exceptions' => [], 'totals_fixed' => [], 'rules_changed' => [], 'rules_evaluated' => 0, 'changed_orders' => [], 'unreviewed_172' => 0,
];
$exception = static function (int $woId, string $woNumber, string $what, string $detail) use (&$r): void {
    $r['exceptions'][] = ['id' => $woId, 'wo_number' => $woNumber, 'what' => $what, 'detail' => $detail];
};

$pdo->beginTransaction();
try {
    $before = [];
    foreach ($scope as $id) {
        $before[$id] = $snapshot($id);
    }

    // ---- 2a. one BOQ row per «yes» answer
    $questions = [];
    foreach ($pdo->query('SELECT * FROM site_questions')->fetchAll(PDO::FETCH_ASSOC) as $q) {
        $questions[(string)$q['q_id']] = $q;
    }
    $answers = $pdo->query("SELECT a.* FROM wo_site_answers a JOIN work_orders w ON w.id = a.work_order_id
        WHERE w.deleted_at IS NULL AND a.answer = 'yes' AND a.quantity > 0 ORDER BY a.work_order_id, a.question_key")->fetchAll(PDO::FETCH_ASSOC);
    $byOrder = [];
    foreach ($answers as $a) {
        $byOrder[(int)$a['work_order_id']][] = $a;
    }
    $answerUpd = $pdo->prepare('UPDATE wo_site_answers SET item_code = :code, updated_at = updated_at WHERE id = :id');
    // applied before on this DB (it left its sync events) → this is a RE-RUN
    $isRerun = (bool)$pdo->query("SELECT 1 FROM audit_events WHERE event_type = 'data.site_answer_row_synced' LIMIT 1")->fetchColumn();
    $rowQty = $pdo->prepare('SELECT quantity FROM wo_boq_items WHERE work_order_id = :wo AND item_code = :code');
    foreach ($byOrder as $woId => $orderAnswers) {
        $os = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id');
        $os->execute([':id' => $woId]);
        $order = $os->fetch(PDO::FETCH_ASSOC);
        $woNumber = (string)$order['wo_number'];
        if ((string)$order['status'] === 'approved') {
            foreach ($orderAnswers as $a) {
                $exception($woId, $woNumber, $a['question_key'], 'الأمر معتمد — ما اتلمسش');
            }
            continue;
        }
        $year = CatalogRepository::contractPriceYear($order); // the contract decides — never the stored price_year default
        if ($year === null) {
            foreach ($orderAnswers as $a) {
                $exception($woId, $woNumber, $a['question_key'], "العقد «{$order['contract_no']}» مش في CONTRACT_PRICE_YEARS — سنة الأسعار غير معروفة، من غير تخمين");
            }
            continue;
        }
        $plan = [];
        foreach ($orderAnswers as $a) {
            $qk = (string)$a['question_key'];
            $q = $questions[$qk] ?? null;
            if ($q === null) {
                $exception($woId, $woNumber, $qk, "السؤال مش في site_questions (كود الإجابة {$a['item_code']}) — ما اتلمسش");
                continue;
            }
            $code = SiteQuestionService::codeForYear($q, $year);
            if ($code === '') {
                $exception($woId, $woNumber, $qk, 'سؤال بدون بند تعاقدي — الإجابة بتتسجل بس، من غير صف مقايسة');
                continue;
            }
            $res = $pricing->resolveItemForOrder($code, $order);
            if (!$res['found']) {
                $exception($woId, $woNumber, $qk, "الكود {$code} مش في كتالوج عقد {$order['contract_no']} ({$year}) — ما اتلمسش");
                continue;
            }
            $plan[$qk] = ['answer' => $a, 'code' => $code, 'target' => (string)$res['target_code']];
        }
        $byTarget = [];
        foreach ($plan as $qk => $p) {
            $byTarget[$p['target']][] = $qk;
        }
        foreach ($byTarget as $target => $qks) {
            if (count($qks) > 1) {
                foreach ($qks as $qk) {
                    $exception($woId, $woNumber, $qk, "سؤالين على نفس البند {$target} (" . implode('، ', $qks) . ') — ما اتلمسوش');
                    unset($plan[$qk]);
                }
            }
        }

        foreach ($plan as $qk => $p) {
            $a = $p['answer'];
            $qty = (float)$a['quantity'];
            // RE-RUN guard (batch 2, order 262089911 Q-12 2026-12-07): once 011 has been applied on a DB, an answer that
            // differs from an existing row can only come from «accept all suggested» (answer only — review H-2: it never
            // moves money). The row keeps its quantity and the difference is listed for the owner's decision.
            if ($isRerun) {
                $rowQty->execute([':wo' => $woId, ':code' => $p['target']]);
                $have = array_map('floatval', $rowQty->fetchAll(PDO::FETCH_COLUMN));
                if ($have !== [] && array_filter($have, static fn(float $h): bool => abs($h - $qty) < 0.0005) === []) {
                    $exception($woId, $woNumber, $qk, "الإجابة {$fmtQty($qty)} مختلفة عن سطر {$p['target']} (" . implode('، ', array_map($fmtQty, $have)) . ') — إعادة التشغيل ما بتغيرش الكمية: محتاج قرار المالك');
                    continue;
                }
                // RE-RUN no-op (batch 9 golden refresh 2026-12-09): a row of the target code with the answer's quantity
                // already exists (e.g. 032's manual 304010203 x 48 on 172) - the first apply did this step's work; a re-run
                // must not adopt / relink it (source_ref + archive copy + audit) and so change data.
                if ($have !== []) {
                    continue;
                }
            }
            $res = $trench->syncSiteAnswerBoqRow($woId, $qk, $p['code'], true, $qty, (int)$a['answered_by'], '011');
            if (in_array($res['action'], ['unknown_year', 'unresolved'], true)) {
                $exception($woId, $woNumber, $qk, $res['message']);
                continue;
            }
            foreach ($res['archived'] as $row) {
                $r['archived_boq'][] = ['wo_id' => $woId, 'wo_number' => $woNumber, 'q' => $qk, 'kept_id' => $res['kept_id'], 'row' => $row];
                $audit->log($woId, 'data.boq_row_archived', null, 'system',
                    ['row_id' => (int)$row['id'], 'item_code' => $row['item_code'], 'quantity' => $row['quantity'], 'source' => $row['source'], 'source_ref' => $row['source_ref'], 'contractor_line_total' => $row['contractor_line_total']],
                    ['archived_to' => 'wo_boq_items_archive', 'kept_row_id' => $res['kept_id']],
                    "RN-008 / migration 011: صف مكرر لبند إجابة {$qk} اتأرشف واتشال (صف واحد لكل بند)");
            }
            if ($res['action'] !== 'unchanged') {
                $r['rows_synced'][] = ['wo_id' => $woId, 'wo_number' => $woNumber, 'q' => $qk, 'action' => $res['action'], 'kept_id' => $res['kept_id'], 'before' => $res['before'], 'after' => $res['after']];
                $audit->log($woId, 'data.site_answer_row_synced', null, 'system', $res['before'], ($res['after'] ?? []) + ['price_year' => $year],
                    "RN-007 / migration 011: صف إجابة {$qk} = كود سنة العقد ({$year}) والكمية = إجابة المستخدم ({$fmtQty($qty)})");
            }
            if ((string)$a['item_code'] !== $res['item_code']) {
                $answerUpd->execute([':code' => $res['item_code'], ':id' => (int)$a['id']]);
                $r['answers_moved'][] = ['wo_id' => $woId, 'wo_number' => $woNumber, 'q' => $qk, 'old' => (string)$a['item_code'], 'new' => $res['item_code'], 'qty' => $qty, 'year' => $year, 'kept_id' => $res['kept_id'], 'action' => $res['action']];
                $audit->log($woId, 'data.site_answer_recoded', null, 'system',
                    ['q_id' => $qk, 'item_code' => (string)$a['item_code'], 'quantity' => $qty],
                    ['q_id' => $qk, 'item_code' => $res['item_code'], 'quantity' => $qty, 'price_year' => $year, 'boq_row_id' => $res['kept_id']],
                    "RN-007 / migration 011: إجابة {$qk} اتنقلت لكود سنة العقد {$year} (الكمية والإجابة زي ما هي)");
            }
        }
    }

    // ---- 2a'. «no» / zero answers: the stored code follows the question's code for the contract year too (e.g. 172
    //          Q-05 306010004 → 2026 306010005). No BOQ change (a «no» answer owns no row). Approved orders, unknown
    //          contract years and questions not in site_questions are left as they are.
    $noAnswers = $pdo->query("SELECT a.id, a.work_order_id, a.question_key, a.item_code, a.quantity, w.wo_number, w.contract_no, w.status
        FROM wo_site_answers a JOIN work_orders w ON w.id = a.work_order_id
        WHERE w.deleted_at IS NULL AND NOT (a.answer = 'yes' AND a.quantity > 0) ORDER BY a.work_order_id, a.question_key")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($noAnswers as $a) {
        $qk = (string)$a['question_key'];
        $q = $questions[$qk] ?? null;
        $year = CatalogRepository::contractPriceYear($a);
        if ($q === null || $year === null || (string)$a['status'] === 'approved') {
            continue;
        }
        $code = SiteQuestionService::codeForYear($q, $year);
        if ((string)$a['item_code'] === $code) {
            continue;
        }
        $woId = (int)$a['work_order_id'];
        $answerUpd->execute([':code' => $code, ':id' => (int)$a['id']]);
        $r['answers_moved'][] = ['wo_id' => $woId, 'wo_number' => (string)$a['wo_number'], 'q' => $qk, 'old' => (string)$a['item_code'], 'new' => $code, 'qty' => (float)$a['quantity'], 'year' => $year, 'kept_id' => null, 'action' => 'no'];
        $audit->log($woId, 'data.site_answer_recoded', null, 'system',
            ['q_id' => $qk, 'item_code' => (string)$a['item_code'], 'answer' => 'no'],
            ['q_id' => $qk, 'item_code' => $code, 'answer' => 'no', 'price_year' => $year],
            "RN-007 / migration 011: كود إجابة «لا» للسؤال {$qk} اتنقل لكود سنة العقد {$year} (من غير تغيير في المقايسة)");
    }

    // ---- 2b. order 172 R-04 trench rows (docs/reports/order172_trench_review.md)
    $trenchPlan = [
        302 => ['dup_of' => 237, 'reason' => 'R-04: مكرر من الصف 237 (نفس الكروكي والطول والطبقة — نقل الكروكي مرتين)'],
        349 => ['dup_of' => 303, 'reason' => 'R-04: مكرر من الصف 303 (المستند 66 اتنقل تاني 10:19)'],
        350 => ['dup_of' => 304, 'reason' => 'R-04: مكرر من الصف 304 (المستند 66 اتنقل تاني 10:19)'],
        351 => ['dup_of' => 305, 'reason' => 'R-04: مكرر من الصف 305 (المستند 66 اتنقل تاني 10:19)'],
        352 => ['template' => 'إسفلتي مصان|عاديه|0|2|120.00|2.00|1|0.00|', 'reason' => 'R-04: قالب سيناريو mv_network_460 مش مناسب لنوع الأمر 430 (مخططات منح)'],
    ];
    $tw = 172;
    $twNumber = (string)($pdo->query('SELECT wo_number FROM work_orders WHERE id = 172')->fetchColumn() ?: '');
    $trRow = $pdo->prepare('SELECT * FROM wo_trench_rows WHERE id = :id AND work_order_id = :wo');
    foreach ($trenchPlan as $rowId => $p) {
        $trRow->execute([':id' => $rowId, ':wo' => $tw]);
        $row = $trRow->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            if ($archiver->isArchived('wo_trench_rows', $rowId, $tw)) {
                $r['trench_already'][] = $rowId;
            } else {
                $exception($tw, $twNumber, "trench #{$rowId}", 'الصف مش موجود ومش في الأرشيف — ما اتلمسش');
            }
            continue;
        }
        $fp = TrenchCalcEngine::rowFingerprint($row);
        if (isset($p['dup_of'])) {
            $trRow->execute([':id' => $p['dup_of'], ':wo' => $tw]);
            $orig = $trRow->fetch(PDO::FETCH_ASSOC);
            $ok = is_array($orig) && TrenchCalcEngine::rowFingerprint($orig) === $fp && trim((string)$orig['notes']) === trim((string)$row['notes'])
                && TrenchCalcEngine::isAutoExtracted($row);
            $why = is_array($orig) ? "المحتوى مختلف عن الصف {$p['dup_of']} ({$fp} ≠ " . TrenchCalcEngine::rowFingerprint($orig) . ')' : "الصف الأصلي {$p['dup_of']} مش موجود";
        } else {
            $ok = $fp === $p['template'] && str_contains((string)$row['notes'], 'mv_network_460');
            $why = "المحتوى مش زي صف القالب المتوقع ({$fp})";
        }
        if (!$ok) {
            $exception($tw, $twNumber, "trench #{$rowId}", $why . ' — ما اتلمسش');
            continue;
        }
        // RN-043 §3: archive copy + removal through the one public path (same result as archive + raw delete before)
        $trench->archiveTrenchRow($tw, $rowId, $p['reason'] . ' (order172_trench_review.md)', null, '011');
        $r['archived_trench'][] = ['id' => $rowId, 'fp' => $fp, 'reason' => $p['reason']];
        $audit->log($tw, 'data.trench_row_archived', null, 'system',
            ['row_id' => $rowId, 'street_layer' => $row['street_layer'], 'length_m' => $row['length_m'], 'mv_cables' => $row['mv_cables'], 'notes' => $row['notes']],
            ['archived_to' => 'wo_trench_rows_archive'], 'migration 011: ' . $p['reason']);
    }

    // ---- 2b'. order 172: BOQ rows still derived from the archived trench rows / the wrong template.
    //  - rows generated by the trench rules (source_ref «توليد آلي بقواعد الحفريات …») were computed with the duplicate /
    //    template trench rows (e.g. 301010201 = 15,968 m incl. row 349) → recomputed through calculateAndSyncBoq, which
    //    archives every row it replaces; only when this run archived trench rows (idempotent).
    //  - rows of the mv_network_460 scenario template (same source as trench row 352, wrong for type 430: MV cable
    //    240 m = 120 m × 2 vs 6,779 m issued in SAP) → archived, guarded by id + order + source_ref.
    if ($r['archived_trench'] !== []) {
        $cb = $pdo->query('SELECT created_by FROM work_orders WHERE id = 172')->fetchColumn();
        $calc = $trench->calculateAndSyncBoq($tw, (int)$cb, '011');
        $newRows = $pdo->query("SELECT id, item_code, quantity, contractor_line_total, verification_state FROM wo_boq_items WHERE work_order_id = 172 AND source = 'rules' AND source_ref LIKE " . $pdo->quote(TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF . '%') . ' ORDER BY item_code')->fetchAll(PDO::FETCH_ASSOC);
        $r['trench_recalc'] = ['archived' => $calc['archived'] ?? [], 'generated' => $newRows, 'review_carried' => $calc['review_carried'] ?? []];
        foreach ($calc['archived'] ?? [] as $row) {
            $audit->log($tw, 'data.boq_row_archived', null, 'system',
                ['row_id' => (int)$row['id'], 'item_code' => $row['item_code'], 'quantity' => $row['quantity'], 'source' => $row['source'], 'source_ref' => $row['source_ref'], 'contractor_line_total' => $row['contractor_line_total']],
                ['archived_to' => 'wo_boq_items_archive', 'replaced_by' => 'calculateAndSyncBoq'], 'migration 011: صف محسوب من صفوف حفر اتأرشفت — اتعاد حسابه من صفوف الحفر الصحيحة');
        }
    }
    $templateRef = 'توليد ذكي بضغطة واحدة — قالب سيناريو mv_network_460';
    $templateIds = [2368 => '304010202', 2369 => '305020402', 2372 => '307010005', 2373 => '307040001'];
    $tplStmt = $pdo->prepare('SELECT * FROM wo_boq_items WHERE id = :id AND work_order_id = 172');
    foreach ($templateIds as $tid => $tcode) {
        $tplStmt->execute([':id' => $tid]);
        $trow = $tplStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($trow)) {
            if (!$archiver->isArchived('wo_boq_items', $tid, $tw)) {
                $exception($tw, $twNumber, "boq #{$tid}", 'صف القالب مش موجود ومش في الأرشيف — ما اتلمسش');
            }
            continue;
        }
        if ((string)$trow['source_ref'] !== $templateRef || (string)$trow['item_code'] !== $tcode) {
            $exception($tw, $twNumber, "boq #{$tid}", "المحتوى مش زي صف القالب المتوقع ({$trow['item_code']} / {$trow['source_ref']}) — ما اتلمسش");
            continue;
        }
        $row = $boqRepo->archiveItem($tw, $tid, 'R-04 / RN-008: صف قالب سيناريو mv_network_460 — القالب مش مناسب لنوع الأمر 430 (order172_trench_review.md) (migration 011)', null, '011');
        if ($row !== null) {
            $r['archived_template'][] = $row;
            $audit->log($tw, 'data.boq_row_archived', null, 'system',
                ['row_id' => $tid, 'item_code' => $row['item_code'], 'quantity' => $row['quantity'], 'source' => $row['source'], 'source_ref' => $row['source_ref'], 'contractor_line_total' => $row['contractor_line_total']],
                ['archived_to' => 'wo_boq_items_archive'], 'migration 011: صف قالب mv_network_460 غلط لنوع 430 اتأرشف');
        }
    }
    $leftTpl = (int)$pdo->query('SELECT COUNT(*) FROM wo_boq_items WHERE work_order_id = 172 AND source_ref = ' . $pdo->quote($templateRef))->fetchColumn();
    if ($leftTpl > 0) {
        $exception($tw, $twNumber, 'template rows', "{$leftTpl} صف قالب mv_network_460 تاني مش في القائمة المراجعة — ما اتلمسوش");
    }

    // ---- 2c. totals + rules on every BOQ order
    foreach ($scope as $id) {
        $rowsT = $pdo->prepare('SELECT quantity, contractor_unit_price, consultant_unit_price, verification_state FROM wo_boq_items WHERE work_order_id = :id');
        $rowsT->execute([':id' => $id]);
        $sum = CalculationEngine::summarizeBoq($rowsT->fetchAll());
        $st = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
        $st->execute([':id' => $id]);
        $stored = $st->fetch(PDO::FETCH_ASSOC);
        if (abs((float)$stored['contractor_total'] - (float)$sum['contractor_subtotal']) > 0.005 || abs((float)$stored['consultant_total'] - (float)$sum['consultant_subtotal']) > 0.005) {
            $boqRepo->recalculateTotals($id);
            $r['totals_fixed'][] = ['id' => $id, 'before' => [(float)$stored['contractor_total'], (float)$stored['consultant_total']], 'after' => [(float)$sum['contractor_subtotal'], (float)$sum['consultant_subtotal']]];
        }
        $w0 = $warnSig($id);
        $pdo->exec('SAVEPOINT m011_rules');
        $rules->evaluate($id);
        $r['rules_evaluated']++;
        $w1 = $warnSig($id);
        if ($w1['sig'] === $w0['sig']) {
            $pdo->exec('ROLLBACK TO SAVEPOINT m011_rules'); // same findings → keep the stored rows untouched (idempotent)
        } else {
            $pdo->exec('RELEASE SAVEPOINT m011_rules');
            $r['rules_changed'][] = ['id' => $id, 'before' => $w0, 'after' => $w1];
        }
    }

    foreach ($scope as $id) {
        $after = $snapshot($id);
        $b = $before[$id];
        if ($after['lines'] !== $b['lines'] || abs($after['contractor_total'] - $b['contractor_total']) > 0.005 || abs($after['consultant_total'] - $b['consultant_total']) > 0.005
            || $after['sig'] !== $b['sig'] || $after['trench_rows'] !== $b['trench_rows']) {
            $r['changed_orders'][$id] = ['before' => $b, 'after' => $after];
        }
    }

    $r['unreviewed_172'] = (int)$pdo->query("SELECT COUNT(*) FROM wo_boq_items WHERE work_order_id = 172 AND verification_state = 'auto_extracted'")->fetchColumn();
    $changes = count($r['answers_moved']) + count($r['rows_synced']) + count($r['archived_boq']) + count($r['archived_trench']) + count($r['totals_fixed']) + count($r['rules_changed'])
        + count($r['trench_recalc']['archived']) + count($r['archived_template']);
    if ($changes > 0) {
        $audit->log(null, 'data.migration_011', null, 'system', null, [
            'answers_moved' => count($r['answers_moved']), 'rows_synced' => count($r['rows_synced']), 'boq_archived' => count($r['archived_boq']),
            'trench_archived' => count($r['archived_trench']), 'trench_boq_recalc_archived' => count($r['trench_recalc']['archived']), 'template_archived' => count($r['archived_template']),
            'totals_fixed' => count($r['totals_fixed']), 'rules_changed' => count($r['rules_changed']),
            'exceptions' => count($r['exceptions']),
        ], 'RN-007 / RN-008: صف واحد لكل إجابة سؤال موقع بكود سنة العقد، المكرر اتأرشف؛ أرشفة صفوف R-04 لأمر 172؛ إعادة تقييم القواعد');
    }

    if ($dryRun) {
        $pdo->rollBack();
    } else {
        $pdo->commit();
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 011 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);

// ---- markdown report
$n2 = static fn($v) => $v === null || $v === '' ? '—' : number_format((float)$v, 2);
$cell = static fn(?array $s): string => $s === null ? '—' : "#{$s['id']} {$s['item_code']} × " . rtrim(rtrim(number_format((float)$s['quantity'], 3, '.', ''), '0'), '.') . ' @ ' . ($s['contractor_unit_price'] === null ? 'NULL' : number_format((float)$s['contractor_unit_price'], 2)) . ' (' . $s['source'] . ')';
$L = [];
$L[] = '# Migration 011 — صف واحد لكل إجابة سؤال موقع (RN-007 / RN-008) + أرشفة R-04 لأمر 172';
$L[] = '';
$L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
$L[] = '- المخطط: ' . ($ddl === [] ? 'جاهز (جداول الأرشيف موجودة)' : ($dryRun ? 'جداول أرشيف مؤقتة للجلسة بس (TEMPORARY) — ما اتعملش جدول دائم' : 'اتعمل: `wo_boq_items_archive`، `wo_trench_rows_archive`'));
$L[] = '- القاعدة المطبقة: لكل إجابة «نعم» بكمية: صف مقايسة واحد بكود السؤال لسنة عقد الأمر (بعد تصحيح 010)، والكمية = إجابة المستخدم؛ المكرر بيتأرشف (نسخة كاملة JSON) وبعدين يتشال. ما فيش إجابة اتمسحت.';
$L[] = '';
$L[] = '## الملخص';
$L[] = '';
$L[] = '| البند | العدد |';
$L[] = '|---|---|';
$L[] = '| إجابات «نعم» اتراجعت | ' . count($answers) . ' على ' . count($byOrder) . ' أمر |';
$L[] = '| إجابات اتنقل كودها (wo_site_answers) | ' . count($r['answers_moved']) . ' |';
$L[] = '| صفوف إجابات اتصححت / اتضافت | ' . count($r['rows_synced']) . ' |';
$L[] = '| صفوف مقايسة مكررة اتأرشفت واتشالت | ' . count($r['archived_boq']) . ' |';
$L[] = '| صفوف حفر (R-04) اتأرشفت واتشالت | ' . count($r['archived_trench']) . ($r['trench_already'] !== [] ? ' (متأرشفة من قبل: ' . implode('، ', $r['trench_already']) . ')' : '') . ' |';
$L[] = '| صفوف مقايسة من قواعد الحفر اتعاد حسابها (اتأرشف / اتولد) | ' . count($r['trench_recalc']['archived']) . ' / ' . count($r['trench_recalc']['generated']) . ' |';
$L[] = '| صفوف اتولدت بنفس البند والكمية والسعر واتنقلت لها المراجعة البشرية | ' . count($r['trench_recalc']['review_carried']) . ' |';
$L[] = '| صفوف أمر 172 لسه محتاجة مراجعة (auto_extracted) بعد التطبيق | ' . $r['unreviewed_172'] . ' |';
$L[] = '| صفوف قالب mv_network_460 (أمر 172) اتأرشفت | ' . count($r['archived_template']) . ' |';
$L[] = '| أوامر اتعاد تقييم قواعدها / اتغيرت تحذيراتها | ' . $r['rules_evaluated'] . ' / ' . count($r['rules_changed']) . ' |';
$L[] = '| أوامر اتصحح إجماليها المخزن | ' . count($r['totals_fixed']) . ' |';
$L[] = '| استثناءات (ما اتلمستش) | ' . count($r['exceptions']) . ' |';
$L[] = '';
$L[] = '## الإجابات اللي اتنقلت (قديم ← جديد)';
$L[] = '';
if ($r['answers_moved'] === []) {
    $L[] = 'لا شيء.';
} else {
    $L[] = '| الأمر | رقم الأمر | السؤال | الكود القديم | الكود الجديد | السنة | الكمية | صف المقايسة |';
    $L[] = '|---|---|---|---|---|---|---|---|';
    foreach ($r['answers_moved'] as $m) {
        $L[] = "| {$m['wo_id']} | {$m['wo_number']} | {$m['q']} | {$m['old']} | **{$m['new']}** | {$m['year']} | {$fmtQty($m['qty'])} | "
            . ($m['kept_id'] === null ? '— (إجابة «لا»: من غير صف)' : "#{$m['kept_id']} ({$m['action']})") . ' |';
    }
}
$L[] = '';
$L[] = '## صفوف الإجابات (قبل ← بعد)';
$L[] = '';
if ($r['rows_synced'] === []) {
    $L[] = 'لا شيء.';
} else {
    $L[] = '| الأمر | السؤال | الإجراء | قبل | بعد |';
    $L[] = '|---|---|---|---|---|';
    foreach ($r['rows_synced'] as $s) {
        $L[] = "| {$s['wo_id']} | {$s['q']} | {$s['action']} | " . $cell($s['before']) . ' | ' . $cell($s['after']) . ' |';
    }
}
$L[] = '';
$L[] = '## صفوف المقايسة المؤرشفة (`wo_boq_items_archive`)';
$L[] = '';
if ($r['archived_boq'] === []) {
    $L[] = 'لا شيء.';
} else {
    $L[] = '| الأمر | الصف | الكود | الكمية | السعر | الإجمالي | المصدر | source_ref | مكرر لإجابة | المحتفظ به |';
    $L[] = '|---|---|---|---|---|---|---|---|---|---|';
    foreach ($r['archived_boq'] as $x) {
        $row = $x['row'];
        $L[] = "| {$x['wo_id']} | {$row['id']} | {$row['item_code']} | {$fmtQty($row['quantity'])} | " . $n2($row['contractor_unit_price']) . ' | ' . $n2($row['contractor_line_total']) . " | {$row['source']} | " . str_replace('|', '/', (string)$row['source_ref']) . " | {$x['q']} | #{$x['kept_id']} |";
    }
}
$L[] = '';
$L[] = '## صفوف الحفر المؤرشفة (`wo_trench_rows_archive`) — أمر 172';
$L[] = '';
if ($r['archived_trench'] === []) {
    $L[] = 'لا شيء' . ($r['trench_already'] !== [] ? ' (كلها متأرشفة من تشغيل سابق).' : '.');
} else {
    $L[] = '| الصف | البصمة (طبقة/تربة/منخفض/متوسط/طول/عرض مصان/فرادة/عرض بلاط/بلاط) | السبب |';
    $L[] = '|---|---|---|';
    foreach ($r['archived_trench'] as $t) {
        $L[] = "| {$t['id']} | " . str_replace('|', ' / ', $t['fp']) . " | {$t['reason']} |";
    }
}
$L[] = '';
$L[] = '## أمر 172: صفوف المقايسة المحسوبة من الحفر (اتعاد حسابها بعد أرشفة صفوف الحفر)';
$L[] = '';
if ($r['trench_recalc']['archived'] === [] && $r['trench_recalc']['generated'] === []) {
    $L[] = 'لا شيء (صفوف الحفر ما اتغيرتش في التشغيل ده).';
} else {
    $L[] = '| | الصف | الكود | الكمية | الإجمالي |';
    $L[] = '|---|---|---|---|---|';
    foreach ($r['trench_recalc']['archived'] as $x) {
        $L[] = "| اتأرشف | {$x['id']} | {$x['item_code']} | {$fmtQty($x['quantity'])} | " . $n2($x['contractor_line_total']) . ' |';
    }
    foreach ($r['trench_recalc']['generated'] as $x) {
        $L[] = '| اتولد (' . ($x['verification_state'] === 'user_reviewed' ? 'المراجعة البشرية اتنقلت — نفس البند والكمية والسعر' : 'auto_extracted — محتاج مراجعة') . ") | {$x['id']} | {$x['item_code']} | {$fmtQty($x['quantity'])} | " . $n2($x['contractor_line_total']) . ' |';
    }
}
$L[] = '';
$L[] = '## أمر 172: صفوف قالب mv_network_460 المؤرشفة';
$L[] = '';
if ($r['archived_template'] === []) {
    $L[] = 'لا شيء.';
} else {
    $L[] = '| الصف | الكود | الكمية | السعر | الإجمالي |';
    $L[] = '|---|---|---|---|---|';
    foreach ($r['archived_template'] as $x) {
        $L[] = "| {$x['id']} | {$x['item_code']} | {$fmtQty($x['quantity'])} | " . $n2($x['contractor_unit_price']) . ' | ' . $n2($x['contractor_line_total']) . ' |';
    }
}
$L[] = '';
$L[] = '## الأوامر اللي اتغيرت (قبل ← بعد)';
$L[] = '';
if ($r['changed_orders'] === []) {
    $L[] = 'لا شيء.';
} else {
    $L[] = '| الأمر | رقم الأمر | صفوف المقايسة | إجمالي المقاول | إجمالي الاستشاري | التحذيرات (أخطاء) | الجاهزية | صفوف الحفر | فرق البنود |';
    $L[] = '|---|---|---|---|---|---|---|---|---|';
    foreach ($r['changed_orders'] as $id => $c) {
        $b = $c['before'];
        $a = $c['after'];
        $minus = [];
        $plus = [];
        $cb = array_count_values($b['lines']);
        $ca = array_count_values($a['lines']);
        foreach ($cb as $line => $n) {
            for ($i = 0; $i < $n - ($ca[$line] ?? 0); $i++) {
                $minus[] = '−' . $line;
            }
        }
        foreach ($ca as $line => $n) {
            for ($i = 0; $i < $n - ($cb[$line] ?? 0); $i++) {
                $plus[] = '+' . $line;
            }
        }
        $arrow = static fn($x, $y) => (string)$x === (string)$y ? (string)$x : "{$x} ← **{$y}**";
        $L[] = sprintf('| %d | %s | %s | %s | %s | %s | %s | %s | %s |', $id, $a['wo_number'],
            $arrow(count($b['lines']), count($a['lines'])), $arrow($n2($b['contractor_total']), $n2($a['contractor_total'])), $arrow($n2($b['consultant_total']), $n2($a['consultant_total'])),
            $arrow("{$b['warnings']} ({$b['errors']})", "{$a['warnings']} ({$a['errors']})"), $arrow($b['score'], $a['score']), $arrow($b['trench_rows'], $a['trench_rows']),
            ($minus === [] && $plus === []) ? '—' : implode(' ', array_merge($minus, $plus)));
    }
}
$L[] = '';
$L[] = '## الاستثناءات (ما اتلمستش)';
$L[] = '';
if ($r['exceptions'] === []) {
    $L[] = 'لا شيء.';
} else {
    $L[] = '| الأمر | رقم الأمر | السؤال / الصف | التفاصيل |';
    $L[] = '|---|---|---|---|';
    foreach ($r['exceptions'] as $x) {
        $L[] = "| {$x['id']} | {$x['wo_number']} | {$x['what']} | {$x['detail']} |";
    }
}
$L[] = '';
$L[] = '- ملاحظة: صفوف المقايسة اللي اتولدت من إعادة حساب الحفر حالتها auto_extracted (لسه محتاجة مراجعة بشرية)، ومعدّلات الـ migration ما بتعلّمش أي صف «اتراجع بشرياً».';
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration011', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
file_put_contents($reportFile, implode("\n", $L) . "\n");

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 011 on DB={$dbName}: answers_moved=" . count($r['answers_moved'])
    . ' rows_synced=' . count($r['rows_synced']) . ' boq_archived=' . count($r['archived_boq']) . ' trench_archived=' . count($r['archived_trench'])
    . ' trench_boq_recalc=' . count($r['trench_recalc']['archived']) . '/' . count($r['trench_recalc']['generated']) . ' template_archived=' . count($r['archived_template'])
    . ' totals_fixed=' . count($r['totals_fixed']) . ' rules_changed=' . count($r['rules_changed']) . '/' . $r['rules_evaluated']
    . ' exceptions=' . count($r['exceptions']) . ' review_carried=' . count($r['trench_recalc']['review_carried']) . ' unreviewed_172=' . $r['unreviewed_172'] . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
