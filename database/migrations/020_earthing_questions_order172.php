<?php
declare(strict_types=1);

/**
 * MI PRO Migration 020 — earthing (B-005, owner decision 2026-12-07).
 *
 *  1. Site questions = the code's definitions (SiteQuestionService::DEFAULT_QUESTIONS): Q-12 = ground equipment
 *     (stations / RMU, 309020001 / 2021 310020001), new Q-12B = distribution panel (309010001 / 2021 310010001).
 *  2. Order 262089911 (id 172): the owner's answers of 2026-12-07 — Q-12 = 9 (station + its RMU in one enclosure),
 *     Q-12B = 32 (one earthing per distribution cabinet, SAP 8312027 = 32) — saved through
 *     the site-question path (SiteQuestionService::saveAnswer): the 309020001 row (31) is copied to the archive, becomes
 *     the Q-12 row with 9; 309010001 ×32 is added. Stops with nothing written unless the order stands exactly as read
 *     (one 309020001 row of 31, no 309010001, not approved). The order's totals must move by −746.00 / −45.60.
 *     Applied once: the audit event data.migration_020 marks it, so a re-run writes nothing (later edits are the user's).
 *
 * --dry-run applies, measures and rolls back. Writes docs/reports/migration020_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/020_earthing_questions_order172.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\RulesEngine;
use MiPro\SiteQuestionService;
use MiPro\TrenchCalcEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M020_ORDER = ['id' => 172, 'wo_number' => '262089911'];
const M020_DELTA = ['contractor' => -746.00, 'consultant' => -45.60];
const M020_SOURCE = 'قرار المالك 2026-12-07: 309020001 = 9 (محطة وخليتها في حيز واحد) و309010001 = 32 (تأريض لكل كبينة، SAP 8312027 = 32) — وصف البندين في العقد الموحد';
/** q_id => [2026 code, quantity before (null = no row), answer, 2026 price, 2021 code, 2021 price] */
const M020_ANSWERS = [
    'Q-12'  => ['code' => '309020001', 'before' => 31, 'after' => 9, 'price' => 319.00, 'code2021' => '310020001', 'price2021' => 287.00],
    'Q-12B' => ['code' => '309010001', 'before' => null, 'after' => 32, 'price' => 196.00, 'code2021' => '310010001', 'price2021' => 138.00],
];

foreach (['site_questions', 'wo_site_answers', 'wo_boq_items', 'wo_boq_items_archive', 'contract_items', 'work_orders', 'wo_versions', 'wo_financial_lifecycle', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema / migration 011 first.\n");
        exit(1);
    }
}
$catStmt = $pdo->prepare('SELECT * FROM contract_items WHERE item_code = :c LIMIT 1');
foreach (M020_ANSWERS as $a) {
    $catStmt->execute([':c' => $a['code']]);
    $ci = $catStmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($ci) || (int)$ci['is_active'] !== 1 || trim((string)$ci['code_2021']) !== $a['code2021']
        || abs((float)$ci['contractor_price'] - $a['price']) > 0.001 || abs((float)$ci['price_2021'] - $a['price2021']) > 0.001) {
        fwrite(STDERR, "contract_items {$a['code']} = " . json_encode($ci, JSON_UNESCAPED_UNICODE) . " does not match the contract (price {$a['price']}, 2021 {$a['code2021']} @ {$a['price2021']}).\n");
        exit(1);
    }
}
$fields = ['question_text', 'item_code_2021', 'item_code_2026', 'unit', 'wo_types', 'source_hint', 'default_source', 'allows_no', 'sort_order'];
$defs = [];
foreach (SiteQuestionService::DEFAULT_QUESTIONS as $d) {
    if (isset(M020_ANSWERS[$d[0]])) {
        $defs[$d[0]] = array_combine(array_merge(['q_id'], $fields), $d);
        // the order types 020 wrote (2026-12-07): migration 056 (batch 11) widens Q-12 / Q-12B to 802 / 804 itself
        $defs[$d[0]]['wo_types'] = '430,441,450,460';
    }
}
if (count($defs) !== count(M020_ANSWERS)) {
    fwrite(STDERR, "SiteQuestionService::DEFAULT_QUESTIONS has no Q-12 / Q-12B.\n");
    exit(1);
}

$audit = new AuditLogger($pdo);
$catalogRepo = new CatalogRepository($pdo);
$boqRepo = new BoqRepository($pdo);
$sq = new SiteQuestionService($pdo, $catalogRepo, $boqRepo, $audit);
$t0 = microtime(true);
$r = ['updated' => [], 'added' => [], 'state' => '', 'rows' => [], 'totals_before' => null, 'totals_after' => null, 'new_blocking' => []];

$totals = static function () use ($pdo): array {
    $o = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $o->execute([':id' => M020_ORDER['id']]);
    $row = $o->fetch(PDO::FETCH_ASSOC);
    $b = $pdo->prepare('SELECT quantity, contractor_unit_price, consultant_unit_price, verification_state FROM wo_boq_items WHERE work_order_id = :id');
    $b->execute([':id' => M020_ORDER['id']]);
    $s = CalculationEngine::summarizeBoq($b->fetchAll(PDO::FETCH_ASSOC));
    return ['contractor' => round((float)$row['contractor_total'], 2), 'consultant' => round((float)$row['consultant_total'], 2),
        'sum_contractor' => round((float)$s['contractor_subtotal'], 2), 'sum_consultant' => round((float)$s['consultant_subtotal'], 2)];
};
$near = static fn(float $a, float $b): bool => abs($a - $b) <= 0.01;

$pdo->beginTransaction();
try {
    // ---- 1. the question catalog
    $get = $pdo->prepare('SELECT * FROM site_questions WHERE q_id = :q LIMIT 1 FOR UPDATE');
    $ins = $pdo->prepare('INSERT INTO site_questions (q_id, question_text, item_code_2021, item_code_2026, unit, wo_types, source_hint, default_source, allows_no, sort_order, is_active)
        VALUES (:q_id, :question_text, :item_code_2021, :item_code_2026, :unit, :wo_types, :source_hint, :default_source, :allows_no, :sort_order, 1)');
    $upd = $pdo->prepare('UPDATE site_questions SET question_text = :question_text, item_code_2021 = :item_code_2021, item_code_2026 = :item_code_2026, unit = :unit,
        wo_types = :wo_types, source_hint = :source_hint, default_source = :default_source, allows_no = :allows_no, sort_order = :sort_order, is_active = 1 WHERE q_id = :q_id');
    foreach ($defs as $qid => $def) {
        $get->execute([':q' => $qid]);
        $cur = $get->fetch(PDO::FETCH_ASSOC);
        $params = [];
        foreach (array_keys($def) as $f) {
            $params[':' . $f] = $def[$f];
        }
        if (!is_array($cur)) {
            $ins->execute($params);
            $r['added'][] = $qid;
            continue;
        }
        // an existing row keeps its order types: a later migration owns widening them (056 adds 802 / 804 to Q-12 /
        // Q-12B only while the row still has the old value), so a re-run of 020 before 056 changes nothing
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
            $r['updated'][$qid] = $diff;
        }
    }

    // the old question definitions stay readable in the audit (their texts are overwritten above)
    if ($r['added'] !== [] || $r['updated'] !== []) {
        $audit->log(null, 'data.site_questions_updated', null, 'system', ['questions' => $r['updated']], ['added' => $r['added']], 'migration 020: Q-12 / Q-12B');
    }

    // ---- 2. order 172
    $applied = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_020' AND work_order_id = " . M020_ORDER['id'])->fetchColumn() > 0;
    $r['totals_before'] = $totals();
    if ($applied) {
        $r['state'] = 'already';
    } else {
        $o = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id FOR UPDATE');
        $o->execute([':id' => M020_ORDER['id']]);
        $order = $o->fetch(PDO::FETCH_ASSOC);
        if (!is_array($order) || (string)$order['wo_number'] !== M020_ORDER['wo_number'] || $order['deleted_at'] !== null) {
            throw new RuntimeException('order #' . M020_ORDER['id'] . ' is not ' . M020_ORDER['wo_number'] . ' (or deleted) — nothing written.');
        }
        $locked = (int)$pdo->query('SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = ' . M020_ORDER['id'] . ")
            + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = " . M020_ORDER['id'] . " AND collection_status <> 'pending')")->fetchColumn();
        if ((string)$order['status'] === 'approved' || $locked > 0 || CatalogRepository::detectPriceYear($order) !== 2026) {
            throw new RuntimeException('order ' . M020_ORDER['wo_number'] . ' is approved / certified or not a 2026 order — nothing written.');
        }
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        $rows = $pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :wo AND item_code = :c ORDER BY id FOR UPDATE');
        $why = [];
        foreach (M020_ANSWERS as $qid => $a) {
            $rows->execute([':wo' => M020_ORDER['id'], ':c' => $a['code']]);
            $found = $rows->fetchAll(PDO::FETCH_ASSOC);
            $ok = $a['before'] === null ? $found === [] : count($found) === 1 && abs((float)$found[0]['quantity'] - $a['before']) < 0.0005;
            if (!$ok) {
                $why[] = "{$a['code']}: المتوقع " . ($a['before'] === null ? 'مفيش صف' : "صف واحد بكمية {$a['before']}") . ' — الموجود ' . json_encode(array_column($found, 'quantity'));
            }
        }
        if ($why !== []) {
            throw new RuntimeException('order ' . M020_ORDER['wo_number'] . ' is not in the expected state — nothing written: ' . implode(' | ', $why));
        }
        $oldAnswers = $pdo->query("SELECT question_key, item_code, answer, quantity, answered_by, updated_at FROM wo_site_answers
            WHERE work_order_id = " . M020_ORDER['id'] . " AND question_key IN ('Q-12', 'Q-12B')")->fetchAll(PDO::FETCH_ASSOC);

        foreach (M020_ANSWERS as $qid => $a) {
            $res = $sq->saveAnswer(M020_ORDER['id'], $qid, $a['code'], 'yes', (float)$a['after'], $ownerId, 'admin');
            $wantAction = $a['before'] === null ? 'added' : 'adopted';
            if ($res['action'] !== $wantAction || $res['kept_id'] === null) {
                throw new RuntimeException("{$qid}: action {$res['action']} (expected {$wantAction}) — {$res['message']}");
            }
            $marker = " [قرار المالك 2026-12-07 تأريض ({$qid}): " . ($a['before'] ?? 'جديد') . " ← {$a['after']}]";
            $pdo->prepare("UPDATE wo_boq_items SET notes = CONCAT(LEFT(COALESCE(notes, ''), :room), :marker) WHERE id = :id AND work_order_id = :wo")
                ->execute([':room' => 500 - mb_strlen($marker, 'UTF-8'), ':marker' => $marker, ':id' => $res['kept_id'], ':wo' => M020_ORDER['id']]);
            $r['rows'][$qid] = ['id' => (int)$res['kept_id'], 'code' => $a['code'], 'before' => $a['before'], 'after' => $a['after'], 'price' => $a['price']];
        }
        $r['state'] = 'before';
    }

    $r['totals_after'] = $totals();
    $tb = $r['totals_before'];
    $ta = $r['totals_after'];
    if ($r['state'] === 'before') {
        foreach (['contractor', 'consultant'] as $k) {
            if (!$near($ta[$k] - $tb[$k], M020_DELTA[$k]) || !$near($ta[$k], $ta['sum_' . $k])) {
                throw new RuntimeException("order totals ({$k}): before {$tb[$k]}, after {$ta[$k]}, rows {$ta['sum_' . $k]} — expected a change of " . M020_DELTA[$k] . ' — rolled back.');
            }
        }
        (new RulesEngine($pdo))->evaluate(M020_ORDER['id']);
        $audit->log(M020_ORDER['id'], 'data.migration_020', $ownerId, 'admin', ['totals' => $tb, 'answers' => $oldAnswers],
            ['totals' => $ta, 'rows' => $r['rows']], M020_SOURCE);
    }

    // orders that now carry a blocking, unanswered Q-12B (SAP shows a distribution cabinet)
    $open = $pdo->query("SELECT id, wo_number FROM work_orders WHERE deleted_at IS NULL AND COALESCE(operational_stage, '') <> 'olap_header' AND status <> 'approved' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($open as $w) {
        foreach ($sq->listForOrderId((int)$w['id']) as $q) {
            if ($q['q_id'] === 'Q-12B' && $q['blocking'] && !$q['answered']) {
                $r['new_blocking'][] = ['id' => (int)$w['id'], 'wo_number' => (string)$w['wo_number'], 'evidence' => (string)$q['evidence']];
            }
        }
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
    fwrite(STDERR, 'MIGRATION 020 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);
$changed = count($r['rows']) + count($r['added']) + count($r['updated']);

$n2 = static fn($v): string => number_format((float)$v, 2);
$L = ['# Migration 020 — أسئلة تأريض Q-12 / Q-12B + إجابات المالك على أمر 262089911', '',
    '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.",
    '- المصدر: ' . M020_SOURCE . '.',
    '- الأسئلة: اتضاف ' . ($r['added'] === [] ? '—' : implode('، ', $r['added'])) . '، واتعدّل ' . ($r['updated'] === [] ? '—' : implode('، ', array_keys($r['updated']))) . '.',
    '- حالة الأمر: **' . ($r['state'] === 'before' ? 'اتطبقت الإجابتين' : 'متطبقة من قبل (ولا تغيير)') . '**.', '',
    '| السؤال | البند | الصف | الكمية | سعر المقاول |', '|---|---|---|---|---|'];
foreach ($r['rows'] as $qid => $x) {
    $L[] = "| {$qid} | {$x['code']} | {$x['id']} | " . ($x['before'] ?? '—') . " ← **{$x['after']}** | {$n2($x['price'])} |";
}
$tb = $r['totals_before'];
$ta = $r['totals_after'];
array_push($L, '', '| الإجمالي | قبل | بعد | الفرق |', '|---|---|---|---|',
    '| المقاول | ' . $n2($tb['contractor']) . ' | ' . $n2($ta['contractor']) . ' | ' . $n2($ta['contractor'] - $tb['contractor']) . ' |',
    '| الاستشاري | ' . $n2($tb['consultant']) . ' | ' . $n2($ta['consultant']) . ' | ' . $n2($ta['consultant'] - $tb['consultant']) . ' |',
    '', '## أوامر مفتوحة بقى عليها Q-12B مانع للاعتماد (صرفيتها فيها لوحة توزيع)', '');
foreach ($r['new_blocking'] as $b) {
    $L[] = "- {$b['wo_number']} (#{$b['id']}): {$b['evidence']}";
}
if ($r['new_blocking'] === []) {
    $L[] = 'لا شيء.';
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($rootDir . '/docs/reports', 'migration020', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) { // a re-run with nothing to do never overwrites the first-apply report
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 020 on DB={$dbName}: changed={$changed} questions_added=" . count($r['added']) . ' questions_updated=' . count($r['updated'])
    . ' state=' . $r['state'] . ' order172_contractor=' . $n2($ta['contractor']) . ' order172_consultant=' . $n2($ta['consultant']) . ' new_blocking_orders=' . count($r['new_blocking']) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
