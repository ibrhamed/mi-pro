<?php
declare(strict_types=1);

/**
 * MI PRO — board item 2 (c) (coordinator 2026-12-11): the three tools of batch 29 (a) the 23/24 orders are confirmed with.
 *  T1 «أكّد الكل» confirms only a line whose source names a document (file + page / row): not a rule line, not a line
 *     with no source, not «استنتاج تلقائي من المرفقات (…)» (names no file), not a line out of the totals, not another order.
 *  T2 «الباقي: لا» closes only the remaining blocking questions with no source-suggested quantity, on its own order only.
 *  T3 D-09 is counted once: as its lines in approvalBlockers / blockerSourceCounts, one penalty in readiness, and on /today
 *     an order whose only error is D-09 is «amber» (بانتظار تأكيد D-09), not «red», and no «D-09» error group.
 * Money 0 and no status change on every order it touches. Needs a private copy of mipro_test (it writes fixture states).
 * Usage: MIPRO_DB_NAME=mipro_test_b29tools php tests/team/b29_tools.php
 */

$root = dirname(__DIR__, 2);
$dbEnv = (string)getenv('MIPRO_DB_NAME');
if (preg_match('/^mipro_test_[a-z0-9_]+$/', $dbEnv) !== 1) {
    fwrite(STDERR, "ABORT: set MIPRO_DB_NAME to a private mipro_test_* copy (got '" . ($dbEnv !== '' ? $dbEnv : '?') . "').\n");
    exit(2);
}
require_once $root . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\DashboardRepository;
use MiPro\Database;
use MiPro\RulesEngine;
use MiPro\SiteQuestionService;

$config = require $root . '/config/config.php';
if ((string)$config['db']['name'] !== $dbEnv) {
    fwrite(STDERR, "ABORT: config DB is not MIPRO_DB_NAME.\n");
    exit(2);
}

function check(bool $cond, string $msg): void
{
    if (!$cond) {
        echo "FAIL: {$msg}\n";
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

$pdo = Database::connect($config['db']);
$boq = new BoqRepository($pdo);
$sq = new SiteQuestionService($pdo, new CatalogRepository($pdo), $boq, new AuditLogger($pdo));
$eng = new RulesEngine($pdo);
$dash = new DashboardRepository($pdo);
$uid = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
$money = static fn(int $id): string => (string)$pdo->query("SELECT CONCAT(contractor_total, '/', consultant_total, '/', status) FROM work_orders WHERE id = {$id}")->fetchColumn();
$state = static fn(int $id): string => (string)$pdo->query("SELECT verification_state FROM wo_boq_items WHERE id = {$id}")->fetchColumn();
$hasExcl = (bool)$pdo->query("SHOW COLUMNS FROM wo_boq_items LIKE 'excluded_from_total'")->fetch();

// ---- T1 «أكّد الكل»
$inferRow = ['source' => 'sap', 'source_ref' => 'استنتاج تلقائي من المرفقات (ربط رسمي من كشف المواد (SAP))', 'verification_state' => 'auto_extracted'];
$t0 = BoqRepository::unverifiedBySource([$inferRow, ['source' => 'rules', 'source_ref' => 'توليد آلي بقواعد R-04', 'verification_state' => 'auto_extracted'],
    ['source' => 'manual', 'source_ref' => 'owner_doc:x.pdf p3 S/N 1', 'verification_state' => 'auto_extracted']]);
check(BoqRepository::isAutoInferred($inferRow) && !BoqRepository::isRuleDerived($inferRow)
    && BoqRepository::isRuleDerived(['source' => 'rules', 'source_ref' => 'استنتاج تلقائي (x)']) && !BoqRepository::isAutoInferred(['source' => 'rules', 'source_ref' => 'استنتاج تلقائي (x)'])
    && count($t0['infer']) === 1 && count($t0['rules']) === 1 && count($t0['with']) === 1 && $t0['without'] === []
    && BoqRepository::autoSourceMatch($inferRow, [], []) === null,
    'T1-0 «استنتاج تلقائي من المرفقات (…)» = خانة لوحدها (infer: «' . BoqRepository::AUTO_INFER_NOTE . '»)، مش قواعد ومش مصدر بملف');

[$A, $B] = array_map('intval', $pdo->query("SELECT o.id FROM work_orders o WHERE o.deleted_at IS NULL AND o.status <> 'approved'
    AND (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = o.id AND b.verification_state <> 'approved_locked') >= 6 ORDER BY o.id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN));
$rows = array_map('intval', $pdo->query("SELECT id FROM wo_boq_items WHERE work_order_id = {$A} AND verification_state <> 'approved_locked' ORDER BY id LIMIT 6")->fetchAll(PDO::FETCH_COLUMN));
$bRow = (int)$pdo->query("SELECT id FROM wo_boq_items WHERE work_order_id = {$B} AND verification_state <> 'approved_locked' ORDER BY id LIMIT 1")->fetchColumn();
// everything else on A confirmed first, so only the six fixture lines wait
$pdo->exec("UPDATE wo_boq_items SET verification_state = 'user_reviewed' WHERE work_order_id = {$A} AND verification_state = 'auto_extracted'");
$spec = [
    'ملف + صفحة'                     => ['manual', 'owner_doc:test.pdf p3 S/N 1', null, 'user_reviewed'],
    'قواعد «توليد آلي»'              => ['rules', 'توليد آلي بقواعد الحفريات R-04', null, 'auto_extracted'],
    'من غير مصدر'                    => ['manual', '', null, 'auto_extracted'],
    '«استنتاج تلقائي» من غير ملف'    => ['sap', 'استنتاج تلقائي من المرفقات (ربط رسمي من كشف المواد (SAP))', null, 'auto_extracted'],
    'برّه الإجمالي'                  => ['manual', 'owner_doc:test.pdf p4', 'lab', 'auto_extracted'],
    'source=rules بملف'              => ['rules', 'owner_doc:test.pdf p3 S/N 17', null, 'auto_extracted'],
];
$i = 0;
$ids = [];
foreach ($spec as $lbl => [$src, $ref, $ex]) {
    $ids[$lbl] = $rows[$i++];
    $pdo->prepare("UPDATE wo_boq_items SET verification_state = 'auto_extracted', source = :s, source_ref = :r" . ($hasExcl ? ', excluded_from_total = :e' : '') . ' WHERE id = :id')
        ->execute(array_merge([':s' => $src, ':r' => $ref, ':id' => $ids[$lbl]], $hasExcl ? [':e' => $ex] : []));
}
$pdo->prepare("UPDATE wo_boq_items SET verification_state = 'auto_extracted', source = 'manual', source_ref = 'owner_doc:b.pdf p1' WHERE id = :id")->execute([':id' => $bRow]);
$eng->evaluate($A);
$eng->evaluate($B);
$mA = $money($A);
$mB = $money($B);
$split = BoqRepository::unverifiedBySource($boq->listByOrder($A));
$cnt = $boq->verifyAllAutoItems($A, $uid, true); // the route's call (public/index.php POST /orders/{id}/boq/verify-all)
$eng->evaluate($A);
$bad = [];
foreach ($spec as $lbl => $s) {
    if ($state($ids[$lbl]) !== $s[3]) {
        $bad[] = $lbl . ' = ' . $state($ids[$lbl]);
    }
}
check($cnt === 1 && count($split['with']) === 1 && count($split['infer']) === 1 && count($split['rules']) === 2 && count($split['without']) === 1 && $bad === [], "T1-1 «أكّد الكل» على #{$A}: اتأكد سطر واحد (الملف + الصفحة)، والخمسة التانيين فضلوا مستنيين " . json_encode($bad, JSON_UNESCAPED_UNICODE));
check($state($bRow) === 'auto_extracted', "T1-2 سطر الأمر التاني #{$B} ما اتلمسش");
check($money($A) === $mA && $money($B) === $mB, "T1-3 الفلوس والحالة زي ما هم ({$mA} · {$mB})");

// ---- T3 D-09 counted once (A still has 5 waiting lines, 4 of them counted)
$w = $eng->listWarnings($A);
$d09 = array_values(array_filter($w, static fn(array $x): bool => $x['rule_code'] === 'D-09'));
$lines = count(array_filter($boq->listByOrder($A), static fn(array $b): bool => $b['verification_state'] === 'auto_extracted' && !CalculationEngine::isExcludedFromTotal($b)));
$bl = RulesEngine::approvalBlockers($w, $boq->listByOrder($A), $sq->listForOrderId($A), null);
$errNoD09 = count(array_filter($w, static fn(array $x): bool => $x['severity'] === 'error' && $x['rule_code'] !== 'D-09'));
check(count($d09) === 1 && $lines === 4 && $bl['unverified'] === 4 && $bl['rule_errors'] === $errNoD09
    && $bl['total'] === $bl['rule_errors'] + $bl['questions'] + $bl['unverified'] + $bl['frame'],
    'T3-1 approvalBlockers: D-09 = سطوره (4) مرة واحدة، مش + خطأ ' . json_encode($bl));
$src = $dash->blockerSourceCounts([$A])[$A];
check($src['unverified'] === 4 && $src['rule_errors'] === $bl['rule_errors'], 'T3-2 blockerSourceCounts (الرادار): نفس العدّ ' . json_encode($src));
$s1 = $eng->evaluate($A)['score'];
$extra = (int)$pdo->query("SELECT id FROM wo_boq_items WHERE work_order_id = {$A} AND verification_state = 'user_reviewed' AND id <> {$ids['ملف + صفحة']} ORDER BY id LIMIT 1")->fetchColumn();
$pdo->exec("UPDATE wo_boq_items SET verification_state = 'auto_extracted' WHERE id = {$extra}");
$s2 = $eng->evaluate($A)['score'];
check($extra > 0 && $s1 === $s2, "T3-3 الجاهزية: سطر زيادة مستني ما نزّلش النقط تاني ({$s1} = {$s2}، D-09 عقوبة واحدة)");

// /today: an order whose ONLY error is D-09 is amber, never red, and there is no «D-09» error group
$onlyD09 = array_map('intval', $pdo->query("SELECT wo.id FROM work_orders wo WHERE " . DashboardRepository::needDecisionWhereSql('wo') . "
    AND EXISTS (SELECT 1 FROM wo_warnings w WHERE w.work_order_id = wo.id AND w.severity = 'error' AND w.rule_code = 'D-09')
    AND NOT EXISTS (SELECT 1 FROM wo_warnings w WHERE w.work_order_id = wo.id AND w.severity = 'error' AND w.rule_code <> 'D-09')")->fetchAll(PDO::FETCH_COLUMN));
$inTone = static fn(string $t): array => array_map('intval', $pdo->query('SELECT wo.id FROM work_orders wo WHERE ' . DashboardRepository::needDecisionWhereSql('wo')
    . ' AND ' . DashboardRepository::toneWhereSql($t, 'wo', $hasExcl))->fetchAll(PDO::FETCH_COLUMN));
$amber = $inTone('amber');
$red = $inTone('red');
$sum = $dash->getTodayDecisionSummary();
$groups = $dash->getDecisionGroupsByCode();
$toneGroups = $dash->getDecisionGroupsByTone();
$amberGroup = array_map(static fn(array $o): int => (int)$o['id'], array_values(array_filter($toneGroups, static fn(array $g): bool => $g['tone'] === 'amber'))[0]['orders'] ?? []);
check($onlyD09 !== [] && array_diff($onlyD09, $amber) === [] && array_intersect($onlyD09, $red) === []
    && $sum['amber'] === count($amber) && $sum['red'] === count($red) && array_diff($onlyD09, $amberGroup) === []
    && !in_array('D-09', array_column($groups['error'], 'code'), true) && !in_array('D-09', array_column($groups['warning'], 'code'), true),
    'T3-4 /today: ' . count($onlyD09) . ' أمر خطأهم الوحيد D-09 = «بانتظار تأكيد D-09» (amber ' . $sum['amber'] . ') مش «مانع حرج» (red ' . $sum['red'] . ')، ومفيش مجموعة خطأ D-09');

// ---- T2 «الباقي: لا»
$pick = [];
foreach (array_map('intval', $pdo->query("SELECT id FROM work_orders WHERE deleted_at IS NULL AND status <> 'approved' AND EXISTS (SELECT 1 FROM wo_boq_items b WHERE b.work_order_id = work_orders.id) ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)) as $o) {
    if (count(SiteQuestionService::bulkNoTargets(SiteQuestionService::gateOpenQuestions($sq->listForOrderId($o)))) >= SiteQuestionService::BULK_NO_MIN) {
        $pick[] = $o;
    }
    if (count($pick) === 2) {
        break;
    }
}
check(count($pick) === 2, 'T2-0 فيه أمرين عليهم «الباقي: لا» (#' . implode(' و#', $pick) . ')');
[$P, $Q] = $pick;
$snap = static function (int $o) use ($sq): array {
    $all = $sq->listForOrderId($o);
    $gate = SiteQuestionService::gateOpenQuestions($all);
    return ['targets' => array_map(static fn(array $q): string => (string)$q['q_id'] . '|' . $q['item_code'], SiteQuestionService::bulkNoTargets($gate)),
        'strong' => array_map(static fn(array $q): string => (string)$q['q_id'], array_values(array_filter($gate, static fn(array $q): bool => in_array($q['suggested_tier'] ?? '', ['A', 'B'], true) && (float)($q['suggested_qty'] ?? 0) > 0))),
        'nonblocking' => array_map(static fn(array $q): string => (string)$q['q_id'], array_values(array_filter($all, static fn(array $q): bool => empty($q['answered']) && ($q['blocking'] ?? true) === false))),
        'gate' => count($gate)];
};
$bP = $snap($P);
$bQ = $snap($Q);
$mP = $money($P);
$mQ = $money($Q);
$n = $sq->bulkAnswerNo($P, $uid, 'admin', true, true); // the route's call (public/index.php POST /orders/{id}/site-questions/bulk-no)
$aP = $snap($P);
check($n === count($bP['targets']) && $aP['targets'] === [] && $aP['strong'] === $bP['strong'] && $aP['nonblocking'] === $bP['nonblocking']
    && $aP['gate'] === count($bP['strong']),
    "T2-1 #{$P}: اتقفل {$n} سؤال (الباقي بس)، والمقترحة من مصدر (" . count($bP['strong']) . ') وغير المانعة (' . count($bP['nonblocking']) . ') زي ما هم');
check($snap($Q) === $bQ, "T2-2 #{$Q} (أمر تاني) ما اتلمسش");
check($money($P) === $mP && $money($Q) === $mQ, "T2-3 الفلوس والحالة زي ما هم ({$mP} · {$mQ})");

$cards = $dash->getTodayDecisionCards(200);
$redWithD09 = array_values(array_filter($cards, static fn(array $c): bool => $c['tone'] === 'red'
    && (int)$pdo->query('SELECT COUNT(*) FROM wo_warnings WHERE work_order_id = ' . (int)$c['id'] . " AND rule_code = 'D-09'")->fetchColumn() > 0));
check(array_filter($redWithD09, static fn(array $c): bool => str_contains((string)$c['headline'], 'لم تُراجع وتُؤكّد بشرياً')) === [],
    'T3-5 كارت أحمر لأمر عليه D-09 + خطأ تاني: العنوان من الخطأ التاني مش من D-09 (' . count($redWithD09) . ' كارت)');

// ---- T4 the coordinator's decision (c): D-09 is a waiting-for-confirmation item in the other lists too
$only = $onlyD09[0];
$exq = array_column($dash->getExceptionQueue(50), null, 'id');
$crit = array_column($dash->getDailyBriefData()['critical_orders'], null, 'id');
$woRepo = new \MiPro\WorkOrderRepository($pdo);
$errDirect = static fn(int $id): int => (int)$pdo->query("SELECT COUNT(*) FROM wo_warnings w JOIN work_orders wo ON wo.id = w.work_order_id WHERE w.work_order_id = {$id} AND " . DashboardRepository::blockingErrorSql('w', 'wo'))->fetchColumn();
$alertIds = [];
for ($pg = 1; $pg < 200; $pg++) {
    $alerts = $woRepo->listPaginated('', '', $pg, 200, '', 'alerts');
    foreach ($alerts['items'] as $r) {
        $alertIds[] = (int)$r['id'];
    }
    if (count($alertIds) >= (int)$alerts['total'] || $alerts['items'] === []) {
        break;
    }
}
$overdue = static fn(int $id): bool => (bool)$pdo->query("SELECT delivery_date IS NOT NULL AND status <> 'approved' AND DATEDIFF(CURDATE(), delivery_date) > 60 FROM work_orders WHERE id = {$id}")->fetchColumn();
check((!isset($exq[$only]) || (int)$exq[$only]['err_count'] === 0) && array_filter($exq, static fn(array $r): bool => (int)$r['err_count'] !== $errDirect((int)$r['id'])) === []
    && array_filter($crit, static fn(array $r): bool => (int)$r['err_cnt'] !== $errDirect((int)$r['id'])) === [],
    'T4-1 قايمة الاستثناءات (' . count($exq) . ') والحرجة (' . count($crit) . '): عدد الأخطاء من غير D-09');
check(in_array($only, $alertIds, true) === $overdue($only)
    && array_filter($alertIds, static fn(int $id): bool => $errDirect($id) === 0 && !$overdue($id)) === [],
    'T4-2 فلتر «التنبيهات» في قايمة الأوامر (' . count($alertIds) . '): أمر خطأه الوحيد D-09 (#' . $only . ') بيظهر بس لو متأخر');

// ---- T5 the coordinator's rule (2026-12-11): ONE definition of a blocking error — the /today cards and every list /
// counter give the same number (no D-09: it is its lines; no D-03 «مستني المستندات» on an order with no document)
$hasDocs = static fn(int $id): bool => (bool)$pdo->query("SELECT 1 FROM wo_documents WHERE work_order_id = {$id} AND deleted_at IS NULL LIMIT 1")->fetchColumn();
$cardErr = []; // the card definition, computed here in PHP from the rows
foreach ($pdo->query("SELECT w.work_order_id, w.rule_code FROM wo_warnings w JOIN work_orders wo ON wo.id = w.work_order_id WHERE w.severity = 'error' AND wo.deleted_at IS NULL AND " . \MiPro\WorkOrderRepository::boqScopeSql('wo')) as $r) {
    $id = (int)$r['work_order_id'];
    if (in_array((string)$r['rule_code'], RulesEngine::COUNTED_AS_LINES_RULES, true) || ((string)$r['rule_code'] === RulesEngine::AWAITING_DOCS_RULE && !$hasDocs($id))) {
        continue;
    }
    $cardErr[$id] = ($cardErr[$id] ?? 0) + 1;
}
$d03Only = array_map('intval', $pdo->query("SELECT DISTINCT w.work_order_id FROM wo_warnings w WHERE w.severity = 'error' AND w.rule_code = '" . RulesEngine::AWAITING_DOCS_RULE . "'
    AND NOT EXISTS (SELECT 1 FROM wo_documents d WHERE d.work_order_id = w.work_order_id AND d.deleted_at IS NULL)
    AND NOT EXISTS (SELECT 1 FROM wo_warnings x WHERE x.work_order_id = w.work_order_id AND x.severity = 'error' AND x.rule_code NOT IN ('D-03', 'D-09'))")->fetchAll(PDO::FETCH_COLUMN));
check($dash->getPortfolioSummary()['blocking_errors'] === array_sum($cardErr),
    'T5-1 «الأخطاء الحرجة المفتوحة» = ' . array_sum($cardErr) . ' (من غير D-09 ومن غير «مستني المستندات»؛ فيه ' . count($d03Only) . ' أمر خطأهم الوحيد D-03 من غير مستند)');
$exq = $dash->getExceptionQueue(50);
$crit = $dash->getDailyBriefData()['critical_orders'];
$radar = $dash->blockerSourceCounts(array_map(static fn(array $r): int => (int)$r['id'], array_merge($exq, $crit)));
$off = array_merge(
    array_filter($exq, static fn(array $r): bool => (int)$r['err_count'] !== ($cardErr[(int)$r['id']] ?? 0) || (int)$r['err_count'] !== (int)$radar[(int)$r['id']]['rule_errors']),
    array_filter($crit, static fn(array $r): bool => (int)$r['err_cnt'] !== ($cardErr[(int)$r['id']] ?? 0) || (int)$r['err_cnt'] !== (int)$radar[(int)$r['id']]['rule_errors']));
check($off === [], 'T5-2 الاستثناءات (' . count($exq) . ') والحرجة (' . count($crit) . '): عدد أخطاء كل أمر = عدّ الكروت والرادار ' . json_encode(array_column($off, 'id')));
$redIds = $inTone('red');
$redExpected = array_values(array_intersect(array_map('intval', $pdo->query('SELECT wo.id FROM work_orders wo WHERE ' . DashboardRepository::needDecisionWhereSql('wo'))->fetchAll(PDO::FETCH_COLUMN)), array_keys($cardErr)));
sort($redIds);
sort($redExpected);
$alertExpected = [];
foreach ($pdo->query("SELECT wo.id FROM work_orders wo WHERE wo.deleted_at IS NULL AND " . \MiPro\WorkOrderRepository::boqScopeSql('wo')) as $r) {
    if (isset($cardErr[(int)$r['id']]) || $overdue((int)$r['id'])) {
        $alertExpected[] = (int)$r['id'];
    }
}
$alertIds = [];
for ($pg = 1; $pg < 200; $pg++) {
    $alerts = $woRepo->listPaginated('', '', $pg, 200, '', 'alerts');
    foreach ($alerts['items'] as $r) {
        $alertIds[] = (int)$r['id'];
    }
    if (count($alertIds) >= (int)$alerts['total'] || $alerts['items'] === []) {
        break;
    }
}
sort($alertIds);
sort($alertExpected);
check($redIds === $redExpected && $alertIds === $alertExpected && array_intersect($d03Only, $redIds) === [],
    'T5-3 كارت «مانع حرج» (' . count($redIds) . ') وفلتر «التنبيهات» (' . count($alertIds) . ') = نفس التعريف، والأوامر اللي خطأها الوحيد «مستني المستندات» مش حمرا');

echo "ALL PASS\n";
