<?php
declare(strict_types=1);

/**
 * MI PRO Migration 012 — RN-015 (owner decision; Phase 1 step 9, applied right after 011): unambiguous site questions.
 *
 *  - Q-03  → MV insulation test only: text «… لكابل الجهد المتوسط», codes unchanged (2026 310000021 / 2021 311000017).
 *  - Q-03B → NEW, LV insulation test 310000022, on every order type, OPTIONAL: blocks approval only when the order's SAP
 *            issue has LV cable (default_source 'lv_cable', SiteQuestionService::EVIDENCE_GATED_SOURCES — RN-013). New in the 2026 contract (2026 file sheet «المقارنة» r714 = «new»,
 *            «العقد الموحد» r587 = 120); the 2021 contract has no such item (2021_عقد الكهرباء.xlsx: MV only, r580)
 *            → 2021 code '' = the answer is recorded without a BOQ row (like the other no-item questions).
 *  - Q-08  → steel mini-pillar base (2026 307010101 / 2021 308010101); text says «حديدية».
 *  - Q-08B → NEW, fiberglass mini-pillar base (2026 307010102 = 344, «العقد الموحد» r427 / 2021 308010102 = 290,
 *            2021_عقد الكهرباء.xlsx r446), shown right after Q-08 (sort 81) — «نفس السؤال بخيارين», no new screen.
 *            OPTIONAL: blocks approval only when SAP issues a fiberglass cabinet (default_source 'pillars_fiber').
 *    Existing answers are not touched (order 172's Q-08 = 32 stays on steel until SAP / attachments show fiberglass).
 *  - Rule V-38 registered (RN-015 point 2: a «yes» answer or its BOQ row on an item other than the question's code for
 *    the order's contract year → warning with the right code). Orders it flags now are re-evaluated (expected 0 after 011;
 *    approved orders are never re-evaluated). The report counts the orders that get a NEW blocking question (Q-03B /
 *    Q-08B with evidence, unanswered).
 *
 * Checked first (abort otherwise): 005 applied (Q-03 / Q-08 codes) and the catalog rows / prices match the contract files.
 * Definitions come from SiteQuestionService::DEFAULT_QUESTIONS and RuleRegistry::canonicalDefinition('V-38') (one source).
 * One transaction. Idempotent (a second run changes 0 rows). --dry-run applies, reports, rolls back.
 * Writes docs/reports/migration012_<db>_<dryrun|apply>.md.
 * Run order (step 9): 007 → scripts/import_olap.php → 009 → 010 → 005 → 008 → 011 → 012.
 * Usage: php database/migrations/012_site_question_split.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\RuleRegistry;
use MiPro\RulesEngine;
use MiPro\SiteQuestionService;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

foreach (['site_questions', 'wo_site_answers', 'wo_boq_items', 'contract_items', 'rules', 'rule_versions', 'work_orders'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

// 005 must be applied: Q-03 / Q-08 keep their codes here, only the text changes — on the old codes the split is wrong.
$m005 = ['Q-03' => ['311000017', '310000021'], 'Q-08' => ['308010101', '307010101']];
$sq = $pdo->query("SELECT q_id, item_code_2021, item_code_2026 FROM site_questions WHERE q_id IN ('Q-03', 'Q-08')")->fetchAll(PDO::FETCH_ASSOC);
$sqMap = [];
foreach ($sq as $row) {
    $sqMap[(string)$row['q_id']] = [(string)$row['item_code_2021'], (string)$row['item_code_2026']];
}
foreach ($m005 as $qid => $codes) {
    if (($sqMap[$qid] ?? null) !== $codes) {
        fwrite(STDERR, "site_questions {$qid} = " . json_encode($sqMap[$qid] ?? null) . ', expected ' . json_encode($codes) . " — apply migration 005 first.\n");
        exit(1);
    }
}

// Catalog rows and prices from the contract files (read-only references, docs/REFERENCE_MAP.md):
// [2026 code, 2021 code (null = none), 2026 price, 2021 price (null = none), source]
$catalogExpect = [
    ['307010101', '308010101', 477.00, 387.00, '2026 «العقد الموحد» r426 / 2021_عقد الكهرباء.xlsx r445'],
    ['307010102', '308010102', 344.00, 290.00, '2026 «العقد الموحد» r427 / 2021_عقد الكهرباء.xlsx r446'],
    ['310000021', '311000017', 200.00, 1363.00, '2026 «العقد الموحد» r586 / 2021_عقد الكهرباء.xlsx r580'],
    ['310000022', null, 120.00, null, '2026 «العقد الموحد» r587 / «المقارنة» r714 = new (لا بند 2021)'],
];
$catStmt = $pdo->prepare('SELECT item_code, code_2021, contractor_price, price_2021, is_active FROM contract_items WHERE item_code = :c LIMIT 1');
$catalogRows = [];
foreach ($catalogExpect as [$c26, $c21, $p26, $p21, $src]) {
    $catStmt->execute([':c' => $c26]);
    $ci = $catStmt->fetch(PDO::FETCH_ASSOC);
    $got21 = is_array($ci) && trim((string)($ci['code_2021'] ?? '')) !== '' ? trim((string)$ci['code_2021']) : null;
    $gotP21 = is_array($ci) && $ci['price_2021'] !== null ? (float)$ci['price_2021'] : null;
    $ok = is_array($ci) && (int)$ci['is_active'] === 1 && $got21 === $c21 && abs((float)$ci['contractor_price'] - $p26) < 0.001
        && ($p21 === null ? $gotP21 === null : $gotP21 !== null && abs($gotP21 - $p21) < 0.001);
    $catalogRows[] = [$c26, $c21, $p26, $p21, $src, is_array($ci) ? [$got21, (float)$ci['contractor_price'], $gotP21] : null, $ok];
    if (!$ok) {
        fwrite(STDERR, "contract_items {$c26} = " . json_encode($ci, JSON_UNESCAPED_UNICODE) . " does not match the contract files ({$src}: 2021 code " . ($c21 ?? 'none')
            . ", price {$p26}" . ($p21 !== null ? " / 2021 {$p21}" : '') . ") — fix the catalog (006 / 008) first.\n");
        exit(1);
    }
}

$defs = [];
foreach (SiteQuestionService::DEFAULT_QUESTIONS as $d) {
    if (in_array($d[0], ['Q-03', 'Q-03B', 'Q-08', 'Q-08B'], true)) {
        $defs[$d[0]] = array_combine(['q_id', 'question_text', 'item_code_2021', 'item_code_2026', 'unit', 'wo_types', 'source_hint', 'default_source', 'allows_no', 'sort_order'], $d);
    }
}
// the order types 012 wrote (2026-12-06): migration 056 (batch 11) widens Q-08 / Q-08B to 802 / 804 itself, so 012 keeps
// writing its own values (its dry-run on the pre-012 state still equals the live apply report)
foreach (['Q-08', 'Q-08B'] as $m012Q) {
    if (isset($defs[$m012Q])) {
        $defs[$m012Q]['wo_types'] = '430,441,450,460';
    }
}
$ruleDef = RuleRegistry::canonicalDefinition('V-38');
if (count($defs) !== 4 || $ruleDef === null) {
    fwrite(STDERR, "SiteQuestionService::DEFAULT_QUESTIONS (Q-03/Q-03B/Q-08/Q-08B) or RuleRegistry V-38 missing in the code.\n");
    exit(1);
}

$audit = new AuditLogger($pdo);
$rules = new RulesEngine($pdo);
$t0 = microtime(true);
$r = ['updated' => [], 'added' => [], 'rule_registered' => 0, 'flagged' => [], 'reevaluated' => [], 'q08_answers' => [], 'new_blocking' => [], 'orders_checked' => 0];
$catalogRepo = new CatalogRepository($pdo);
$sqService = new SiteQuestionService($pdo, $catalogRepo, new BoqRepository($pdo), $audit);
$fields = ['question_text', 'item_code_2021', 'item_code_2026', 'unit', 'wo_types', 'source_hint', 'default_source', 'allows_no', 'sort_order'];

$pdo->beginTransaction();
try {
    // ---- 1. site questions (Q-03 / Q-03B / Q-08 / Q-08B) = the code's definitions
    $get = $pdo->prepare('SELECT * FROM site_questions WHERE q_id = :q LIMIT 1 FOR UPDATE');
    $ins = $pdo->prepare('INSERT INTO site_questions (q_id, question_text, item_code_2021, item_code_2026, unit, wo_types, source_hint, default_source, allows_no, sort_order, is_active)
        VALUES (:q_id, :question_text, :item_code_2021, :item_code_2026, :unit, :wo_types, :source_hint, :default_source, :allows_no, :sort_order, 1)');
    $upd = $pdo->prepare('UPDATE site_questions SET question_text = :question_text, item_code_2021 = :item_code_2021, item_code_2026 = :item_code_2026, unit = :unit,
        wo_types = :wo_types, source_hint = :source_hint, default_source = :default_source, allows_no = :allows_no, sort_order = :sort_order, is_active = 1 WHERE q_id = :q_id');
    foreach ($defs as $qid => $def) {
        $get->execute([':q' => $qid]);
        $cur = $get->fetch(PDO::FETCH_ASSOC);
        $params = [];
        foreach (array_merge(['q_id'], $fields) as $f) {
            $params[':' . $f] = $def[$f];
        }
        if (!is_array($cur)) {
            $ins->execute($params);
            $r['added'][] = ['q_id' => $qid, 'after' => $def];
            continue;
        }
        // an existing row keeps its order types: a later migration owns widening them (056 adds 802 / 804 to Q-08 /
        // Q-08B only while the row still has the old value), so a re-run of 012 before 056 changes nothing
        $def['wo_types'] = (string)$cur['wo_types'];
        $params[':wo_types'] = $def['wo_types'];
        $diff = [];
        foreach ($fields as $f) {
            if ((string)$cur[$f] !== (string)$def[$f]) {
                $diff[$f] = [(string)$cur[$f], (string)$def[$f]];
            }
        }
        if ((int)$cur['is_active'] !== 1) {
            $diff['is_active'] = [(string)$cur['is_active'], '1'];
        }
        if ($diff !== []) {
            $upd->execute($params);
            $r['updated'][] = ['q_id' => $qid, 'diff' => $diff];
        }
    }

    // ---- 2. rule V-38 in the registry (same columns as RuleRegistry::seedDefaultRules)
    $insR = $pdo->prepare("INSERT IGNORE INTO rules (rule_id, aliases, kind, title, inputs_json, formula, scope_json, severity, confidence_tier, tolerance, source_ref, current_version, effective_from, fix_actions_json, is_active)
        VALUES (:id, '', :kind, :t, '[]', :f, :scope, :sev, :tier, NULL, :src, 1, CURDATE(), '[]', 1)");
    $insR->execute([':id' => 'V-38', ':kind' => $ruleDef['kind'], ':t' => $ruleDef['title'], ':f' => $ruleDef['formula'],
        ':scope' => json_encode(['contracts' => ['2021', '2026'], 'wo_types' => ['*']], JSON_UNESCAPED_UNICODE), ':sev' => $ruleDef['severity'], ':tier' => $ruleDef['tier'], ':src' => $ruleDef['source_ref']]);
    $r['rule_registered'] = $insR->rowCount();
    $insV = $pdo->prepare("INSERT IGNORE INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note) VALUES ('V-38', 1, :f, NULL, :sev, :src, 'قرار المالك RN-015 — المرحلة 1')");
    $insV->execute([':f' => $ruleDef['formula'], ':sev' => $ruleDef['severity'], ':src' => $ruleDef['source_ref']]);

    // ---- 3. V-38 scan over every order with a «yes» answer or a question-owned BOQ row (not the OLAP header stubs);
    //         flagged orders are re-evaluated so the warning shows. Q-08 answers listed (all stay on steel).
    $ids = $pdo->query("SELECT DISTINCT w.id FROM work_orders w
        WHERE w.deleted_at IS NULL AND COALESCE(w.operational_stage, '') <> 'olap_header'
          AND (EXISTS (SELECT 1 FROM wo_site_answers a WHERE a.work_order_id = w.id AND a.answer = 'yes' AND a.quantity > 0)
            OR EXISTS (SELECT 1 FROM wo_boq_items b WHERE b.work_order_id = w.id AND b.source_ref LIKE 'أسئلة الموقع (%'))
        ORDER BY w.id")->fetchAll(PDO::FETCH_COLUMN);
    $woStmt = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id');
    $boqStmt = $pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :id');
    foreach ($ids as $id) {
        $woStmt->execute([':id' => (int)$id]);
        $order = $woStmt->fetch(PDO::FETCH_ASSOC);
        $boqStmt->execute([':id' => (int)$id]);
        $issues = $rules->siteAnswerCodeIssues($order, $boqStmt->fetchAll(PDO::FETCH_ASSOC));
        if ($issues !== []) {
            $r['flagged'][] = ['id' => (int)$id, 'wo_number' => (string)$order['wo_number'], 'issues' => $issues];
            $hasV38 = (int)$pdo->query("SELECT COUNT(*) FROM wo_warnings WHERE work_order_id = " . (int)$id . " AND rule_code = 'V-38'")->fetchColumn();
            if ($hasV38 === 0 && (string)$order['status'] !== 'approved') { // an approved (locked) order is never re-evaluated
                $rules->evaluate((int)$id);
                $r['reevaluated'][] = (int)$id;
            }
        }
    }
    // RN-013: orders that get a NEW blocking question (Q-03B / Q-08B blocking on evidence, unanswered)
    $boqOrders = $pdo->query("SELECT id, wo_number, status FROM work_orders WHERE deleted_at IS NULL AND COALESCE(operational_stage, '') <> 'olap_header' AND status <> 'approved' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($boqOrders as $o) {
        $r['orders_checked']++;
        foreach ($sqService->listForOrderId((int)$o['id']) as $q) {
            if (in_array($q['q_id'], ['Q-03B', 'Q-08B'], true) && $q['blocking'] && !$q['answered']) {
                $r['new_blocking'][] = ['id' => (int)$o['id'], 'wo_number' => (string)$o['wo_number'], 'q' => $q['q_id'], 'evidence' => (string)$q['evidence']];
            }
        }
    }
    $r['q08_answers'] = $pdo->query("SELECT a.work_order_id, w.wo_number, w.contract_no, a.item_code, a.answer, a.quantity FROM wo_site_answers a JOIN work_orders w ON w.id = a.work_order_id
        WHERE a.question_key = 'Q-08' ORDER BY a.work_order_id")->fetchAll(PDO::FETCH_ASSOC);

    $changes = count($r['updated']) + count($r['added']) + $r['rule_registered'] + count($r['reevaluated']);
    if ($changes > 0) {
        $audit->log(null, 'data.migration_012', null, 'system',
            ['questions' => array_column($r['updated'], 'diff', 'q_id')],
            ['questions_added' => array_column($r['added'], 'q_id'), 'questions_updated' => array_column($r['updated'], 'q_id'), 'rule_registered' => $r['rule_registered'],
                'v38_flagged' => count($r['flagged']), 'orders_reevaluated' => $r['reevaluated']],
            'RN-015: Q-03 = عازلية الجهد المتوسط + Q-03B عازلية الجهد المنخفض (310000022)؛ Q-08 = قواعد لوحات حديد + Q-08B قواعد لوحات فايبر (307010102)؛ قاعدة V-38');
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
    fwrite(STDERR, 'MIGRATION 012 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);

// ---- markdown report
$c = static fn(?string $v): string => $v === null || $v === '' ? '—' : $v;
$L = [];
$L[] = '# Migration 012 — أسئلة الموقع Q-03 / Q-08 بخيارين واضحين (قرار المالك RN-015) + القاعدة V-38';
$L[] = '';
$L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
$L[] = '- مفيش شاشة جديدة: Q-03B بيظهر جنب Q-03، وQ-08B جنب Q-08 في نفس صندوق «أسئلة الموقع». الإجابات الموجودة ما اتلمستش.';
$L[] = '';
$L[] = '## الملخص';
$L[] = '';
$L[] = '| البند | العدد |';
$L[] = '|---|---|';
$L[] = '| أسئلة اتعدلت | ' . count($r['updated']) . ' |';
$L[] = '| أسئلة اتضافت | ' . count($r['added']) . ' |';
$L[] = '| قاعدة V-38 اتسجلت | ' . $r['rule_registered'] . ' |';
$L[] = '| أوامر عليها V-38 (إجابة / صف على بند غلط) | ' . count($r['flagged']) . ' |';
$L[] = '| أوامر اتعاد تقييم قواعدها | ' . count($r['reevaluated']) . ' |';
$L[] = '| أوامر عليها سؤال جديد مانع (Q-03B / Q-08B بدليل من SAP) | ' . count(array_unique(array_column($r['new_blocking'], 'id'))) . ' من ' . $r['orders_checked'] . ' |';
$L[] = '';
$L[] = '## الأسئلة بعد التطبيق';
$L[] = '';
$L[] = '| السؤال | النص | كود 2021 | كود 2026 | أنواع الأوامر | مصدر الاقتراح | الترتيب |';
$L[] = '|---|---|---|---|---|---|---|';
foreach ($defs as $qid => $d) {
    $L[] = "| {$qid} | {$d['question_text']} | " . $c($d['item_code_2021']) . ' | ' . $c($d['item_code_2026']) . " | {$d['wo_types']} | {$d['default_source']} | {$d['sort_order']} |";
}
$L[] = '';
$L[] = '## التغييرات (قبل ← بعد)';
$L[] = '';
if ($r['updated'] === [] && $r['added'] === []) {
    $L[] = 'لا شيء (متطبق من قبل).';
} else {
    foreach ($r['added'] as $a) {
        $L[] = "- **{$a['q_id']}** اتضاف.";
    }
    foreach ($r['updated'] as $u) {
        foreach ($u['diff'] as $f => [$b, $a]) {
            $L[] = "- **{$u['q_id']}** `{$f}`: «{$b}» ← «{$a}»";
        }
    }
}
$L[] = '';
$L[] = '## مطابقة الكتالوج مع ملفات العقود';
$L[] = '';
$L[] = '| بند 2026 | كود 2021 | سعر 2026 | سعر 2021 | المصدر | النتيجة |';
$L[] = '|---|---|---|---|---|---|';
foreach ($catalogRows as [$c26, $c21, $p26, $p21, $src, $got, $ok]) {
    $L[] = "| {$c26} | " . ($c21 ?? 'لا يوجد') . ' | ' . number_format($p26, 2) . ' | ' . ($p21 === null ? 'لا يوجد' : number_format($p21, 2)) . " | {$src} | " . ($ok ? 'مطابق' : 'مختلف') . ' |';
}
$L[] = '';
$L[] = '## فحص V-38 (إجابة أو صف مقايسة على بند غير بند السؤال لسنة العقد)';
$L[] = '';
if ($r['flagged'] === []) {
    $L[] = 'لا شيء — كل الإجابات وصفوفها على كود السؤال لسنة العقد.';
} else {
    $L[] = '| الأمر | رقم الأمر | التفاصيل |';
    $L[] = '|---|---|---|';
    foreach ($r['flagged'] as $f) {
        $L[] = "| {$f['id']} | {$f['wo_number']} | " . implode(' · ', $f['issues']) . ' |';
    }
}
$L[] = '';
$L[] = '## الأسئلة الجديدة المانعة (Q-03B / Q-08B بدليل) — الباقي اختياري';
$L[] = '';
if ($r['new_blocking'] === []) {
    $L[] = 'لا شيء — مفيش أمر صرفيته فيها كابل جهد منخفض أو كبينة فايبر من غير إجابة؛ السؤالين اختياريين في كل الأوامر.';
} else {
    $L[] = '| الأمر | رقم الأمر | السؤال | الدليل |';
    $L[] = '|---|---|---|---|';
    foreach ($r['new_blocking'] as $b) {
        $L[] = "| {$b['id']} | {$b['wo_number']} | {$b['q']} | {$b['evidence']} |";
    }
}
$L[] = '';
$L[] = '## إجابات Q-08 الموجودة (فضلت على الحديد)';
$L[] = '';
if ($r['q08_answers'] === []) {
    $L[] = 'لا شيء.';
} else {
    $L[] = '| الأمر | رقم الأمر | العقد | الإجابة | الكمية | الكود |';
    $L[] = '|---|---|---|---|---|---|';
    foreach ($r['q08_answers'] as $a) {
        $L[] = "| {$a['work_order_id']} | {$a['wo_number']} | {$a['contract_no']} | {$a['answer']} | " . rtrim(rtrim(number_format((float)$a['quantity'], 3, '.', ''), '0'), '.') . " | {$a['item_code']} |";
    }
}
$L[] = '';
$L[] = '- ملاحظة: Q-03B وQ-08B اختياريين (بيظهروا من غير ما يمنعوا الاعتماد)، وبيبقوا إلزاميين بس لو صرفية SAP للأمر فيها كابل جهد منخفض (Q-03B) أو كبينة ألياف زجاجية (Q-08B). Q-03B في أوامر عقد 2021 ما لوش بند خالص.';
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration012', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
file_put_contents($reportFile, implode("\n", $L) . "\n");

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 012 on DB={$dbName}: questions_updated=" . count($r['updated'])
    . ' questions_added=' . count($r['added']) . ' rule_registered=' . $r['rule_registered'] . ' v38_flagged=' . count($r['flagged'])
    . ' orders_reevaluated=' . count($r['reevaluated']) . ' new_blocking_orders=' . count(array_unique(array_column($r['new_blocking'], 'id'))) . '/' . $r['orders_checked'] . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
