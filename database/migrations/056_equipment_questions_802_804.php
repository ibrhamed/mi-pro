<?php
declare(strict_types=1);

/**
 * MI PRO Migration 056 — team «قواعد المحرك», task 2: the cabinet / RMU / station / earthing site questions
 * (Q-08, Q-08B, Q-09, Q-10, Q-10B, Q-12, Q-12B) apply to the network-extension order types 802 / 804 too.
 *
 * Evidence: approved 802 packages (D:\Deskt\mq-cert-verify\tests\golden\*.json — 262003121 / 262005849 / 262006330 /
 * 262008615: steel cabinet 8312027 = 309010101 + 308010101 + 310010001; 252087748: GRP cabinet 8312001 = 309010102 +
 * 310010001) and the 804 package 242139214 (unit substation 309020203 + base 308020105 + earthing 310020001).
 *
 * site_questions.wo_types of those questions ← SiteQuestionService::DEFAULT_QUESTIONS, written ONLY while the row still
 * holds the old list '430,441,450,460' (a list changed by someone is left as it is and reported). SiteQuestionService::
 * ensureSeeded seeds an EMPTY table only, so an existing DB gets the change here. No order, no BOQ line, no money (one
 * audit event data.migration_056). Once applied a re-run changes nothing (state=already). --dry-run applies, measures and
 * rolls back. Writes docs/reports/migration056_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/056_equipment_questions_802_804.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\SiteQuestionService;

// config.php where it exists (the dev tree / live), else the example that reads MIPRO_DB_* (a worktree)
$config = require (is_file($rootDir . '/config/config.php') ? $rootDir . '/config/config.php' : $rootDir . '/config/config.example.php');
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M056_QUESTIONS = ['Q-08', 'Q-08B', 'Q-09', 'Q-10', 'Q-10B', 'Q-12', 'Q-12B'];
const M056_OLD_TYPES = '430,441,450,460';

foreach (['site_questions', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

$want = [];
foreach (SiteQuestionService::DEFAULT_QUESTIONS as $q) {
    if (in_array($q[0], M056_QUESTIONS, true)) {
        $want[$q[0]] = (string)$q[5];
    }
}

$t0 = microtime(true);
$r = []; // q_id => [from, to, result]
$audit = new AuditLogger($pdo);
$pdo->beginTransaction();
try {
    if (count($want) !== count(M056_QUESTIONS)) {
        throw new RuntimeException('SiteQuestionService::DEFAULT_QUESTIONS misses some of ' . implode(', ', M056_QUESTIONS) . ' — wrong code version.');
    }
    $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
    $sel = $pdo->prepare('SELECT wo_types FROM site_questions WHERE q_id = :q FOR UPDATE');
    $upd = $pdo->prepare('UPDATE site_questions SET wo_types = :new WHERE q_id = :q AND wo_types = :old');
    foreach (M056_QUESTIONS as $qid) {
        $sel->execute([':q' => $qid]);
        $cur = $sel->fetchColumn();
        if ($cur === false) {
            $r[$qid] = ['from' => null, 'to' => $want[$qid], 'result' => 'missing'];
            continue;
        }
        $cur = (string)$cur;
        if ($cur === $want[$qid]) {
            $r[$qid] = ['from' => $cur, 'to' => $want[$qid], 'result' => 'already'];
        } elseif ($cur === M056_OLD_TYPES) {
            $upd->execute([':new' => $want[$qid], ':q' => $qid, ':old' => M056_OLD_TYPES]);
            $r[$qid] = ['from' => $cur, 'to' => $want[$qid], 'result' => $upd->rowCount() === 1 ? 'changed' : 'already'];
        } else {
            $r[$qid] = ['from' => $cur, 'to' => $want[$qid], 'result' => 'kept'];
        }
    }
    $changedIds = array_keys(array_filter($r, static fn(array $x): bool => $x['result'] === 'changed'));
    if ($changedIds !== []) {
        $audit->log(null, 'data.migration_056', $ownerId > 0 ? $ownerId : null, 'system', null,
            ['questions' => $changedIds, 'from' => M056_OLD_TYPES, 'to' => $want[$changedIds[0]]],
            'migration 056: أسئلة الكبائن / RMU / المحطات / التأريض بقت بتظهر على أوامر 802 / 804 كمان (الحزم المعتمدة)');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 056 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);
$changed = count(array_filter($r, static fn(array $x): bool => $x['result'] === 'changed'));
$state = $changed > 0 ? 'before' : 'already';

$labels = ['changed' => 'اتعدلت', 'already' => 'متطبقة من قبل', 'kept' => 'متغيرة يدوي — ما اتلمستش', 'missing' => 'السؤال مش موجود'];
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration056', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 056 — أسئلة الكبائن / RMU / المحطات / التأريض على 802 / 804';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- المصدر: الحزم المعتمدة 802 (mq-cert-verify tests/golden) + 804 242139214.';
    $L[] = '- اتكتب: `site_questions.wo_types` بس (+ حدث تدقيق `data.migration_056`). ولا أمر، ولا بند مقايسة، ولا فلوس.';
    $L[] = '';
    $L[] = '| السؤال | قبل | بعد | النتيجة |';
    $L[] = '|---|---|---|---|';
    foreach ($r as $qid => $x) {
        $L[] = "| {$qid} | " . ($x['from'] ?? '—') . " | {$x['to']} | " . $labels[$x['result']] . ' |';
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

$kept = array_keys(array_filter($r, static fn(array $x): bool => $x['result'] === 'kept' || $x['result'] === 'missing'));
echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 056 on DB={$dbName}: changed={$changed} state={$state}"
    . ($kept === [] ? '' : ' kept=' . implode(',', $kept)) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
