<?php
declare(strict_types=1);

/**
 * MI PRO Migration 039 — plan B2 (owner decision 2026-12-08 «اعتمد السبعة», docs/B2_ENGINE_FIXES_SPEC_2026-12-08.md),
 * the registry part of the port of wip-codex-b10 (the price part of b10's 035 is covered by 037 — not repeated here):
 *
 *   1. site questions Q-10B (unit substation >1000 ≤1500 kVA: 309020204 / 308020204) and Q-10C (an unclassified
 *      TRANSFORMER / PACKAGE SUB / محول: answer only, no contract item — owner decision 7) from
 *      SiteQuestionService::DEFAULT_QUESTIONS (SiteQuestionService::ensureSeeded seeds an EMPTY table only, so an existing
 *      DB gets them here). INSERT IGNORE — an existing row is never changed;
 *   2. rule V-12D (alias D-12D, item 7 rule B: an alternative of the same kit on the order, warning) — rules + rule_versions
 *      v1 from RuleRegistry::canonicalDefinition (the same columns as migration 016);
 *   3. rule V-47 version 2: R-04 (owner decision 1 — a reviewed / approved / owner-decision trench line is kept like a hand
 *      edit) and ق-و (a contract-year change re-codes / re-prices a kept line, its quantity stays) — the title / formula /
 *      source of RuleRegistry::canonicalDefinition('V-47'), written only while the row still holds the v1 formula.
 *
 * No order, no BOQ line, no money (one audit event data.migration_039). Refuses (exit 1, nothing written) when V-47 holds
 * a formula that is neither v1 nor v2 (changed by someone — not overwritten). Once applied a re-run changes nothing
 * (state=already). --dry-run applies, measures and rolls back. Writes docs/reports/migration039_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/039_b2_station_questions_rules.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\RuleRegistry;
use MiPro\SiteQuestionService;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M039_SPEC = 'docs/B2_ENGINE_FIXES_SPEC_2026-12-08.md';
const M039_QUESTIONS = ['Q-10B', 'Q-10C'];
const M039_V47_V1_FORMULA = 'صف مقايسة مولّد من صفوف الحفر عدّل المستخدم كميته أو سعره (audit boq.item_edited) ⇒ إعادة الحساب ما بتغيروش؛ ولو قيمة المحرك (الكمية 3 منازل / السعر 2) مختلفة ⇒ تنبيه، مش منع';

foreach (['site_questions', 'rules', 'rule_versions', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

$t0 = microtime(true);
$r = ['questions_added' => [], 'rule_registered' => 0, 'v47' => 'already'];
$audit = new AuditLogger($pdo);
$v12d = RuleRegistry::canonicalDefinition('V-12D');
$v47 = RuleRegistry::canonicalDefinition('V-47');

$pdo->beginTransaction();
try {
    if ($v12d === null || $v47 === null) {
        throw new RuntimeException('RuleRegistry has no V-12D / V-47 definition — wrong code version.');
    }
    $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();

    // ---- 3 (checked first: a refusal writes nothing). V-47 v1 → v2
    $v47Row = $pdo->query("SELECT rule_id, title, formula, source_ref, current_version FROM rules WHERE rule_id = 'V-47' FOR UPDATE")->fetch(PDO::FETCH_ASSOC);
    if (!is_array($v47Row)) {
        throw new RuntimeException('rule V-47 is not in the registry — apply migration 016 first.');
    }
    $v47Formula = (string)$v47Row['formula'];
    if ($v47Formula === M039_V47_V1_FORMULA) {
        $toVer = (int)$v47Row['current_version'] + 1;
        $pdo->prepare("UPDATE rules SET title = :t, formula = :f, source_ref = :src, current_version = :ver WHERE rule_id = 'V-47' AND formula = :old")
            ->execute([':t' => $v47['title'], ':f' => $v47['formula'], ':src' => $v47['source_ref'], ':ver' => $toVer, ':old' => M039_V47_V1_FORMULA]);
        $pdo->prepare("INSERT IGNORE INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note) VALUES ('V-47', :ver, :f, NULL, :sev, :src, :note)")
            ->execute([':ver' => $toVer, ':f' => $v47['formula'], ':sev' => $v47['severity'], ':src' => $v47['source_ref'],
                ':note' => 'migration 039: R-04 (قرار المالك 1 على خطة ب2) — البند المتراجع بيتساب زي اليدوي · ق-و — سنة العقد بتحدد الكود والسعر والكمية بتفضل']);
        $r['v47'] = ['from' => (int)$v47Row['current_version'], 'to' => $toVer];
    } elseif ($v47Formula !== $v47['formula']) {
        throw new RuntimeException('rule V-47 holds a formula that is neither v1 nor the B2 v2 — changed by someone, not overwritten: ' . mb_substr($v47Formula, 0, 120, 'UTF-8'));
    }

    // ---- 1. site questions Q-10B / Q-10C (same columns as SiteQuestionService::seedDefaultQuestions)
    $insQ = $pdo->prepare('INSERT IGNORE INTO site_questions (q_id, question_text, item_code_2021, item_code_2026, unit, wo_types, source_hint, default_source, allows_no, sort_order, is_active)
        VALUES (:qid, :txt, :c21, :c26, :unit, :wt, :hint, :dsrc, :ano, :ord, 1)');
    foreach (SiteQuestionService::DEFAULT_QUESTIONS as [$qid, $txt, $c21, $c26, $unit, $wt, $hint, $dsrc, $ano, $ord]) {
        if (!in_array($qid, M039_QUESTIONS, true)) {
            continue;
        }
        $insQ->execute([':qid' => $qid, ':txt' => $txt, ':c21' => $c21, ':c26' => $c26, ':unit' => $unit, ':wt' => $wt, ':hint' => $hint, ':dsrc' => $dsrc, ':ano' => $ano, ':ord' => $ord]);
        if ($insQ->rowCount() === 1) {
            $r['questions_added'][] = $qid;
        }
    }

    // ---- 2. rule V-12D (alias D-12D) — same columns as migration 016
    $insR = $pdo->prepare("INSERT IGNORE INTO rules (rule_id, aliases, kind, title, inputs_json, formula, scope_json, severity, confidence_tier, tolerance, source_ref, current_version, effective_from, fix_actions_json, is_active)
        VALUES ('V-12D', :al, :kind, :t, '[]', :f, :scope, :sev, :tier, NULL, :src, 1, CURDATE(), '[]', 1)");
    $insR->execute([':al' => $v12d['aliases'], ':kind' => $v12d['kind'], ':t' => $v12d['title'], ':f' => $v12d['formula'],
        ':scope' => json_encode(['contracts' => ['2021', '2026'], 'wo_types' => ['*']], JSON_UNESCAPED_UNICODE), ':sev' => $v12d['severity'], ':tier' => $v12d['tier'], ':src' => $v12d['source_ref']]);
    $r['rule_registered'] = $insR->rowCount();
    $pdo->prepare("INSERT IGNORE INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note) VALUES ('V-12D', 1, :f, NULL, :sev, :src, 'B2 البند 7 القاعدة B: بديل لنفس الطقم')")
        ->execute([':f' => $v12d['formula'], ':sev' => $v12d['severity'], ':src' => $v12d['source_ref']]);

    $changed = count($r['questions_added']) + $r['rule_registered'] + (is_array($r['v47']) ? 1 : 0);
    if ($changed > 0) {
        $audit->log(null, 'data.migration_039', $ownerId > 0 ? $ownerId : null, 'system', null,
            ['questions_added' => $r['questions_added'], 'rule_registered' => $r['rule_registered'] === 1 ? 'V-12D' : null, 'v47' => $r['v47']],
            'migration 039 (B2): أسئلة Q-10B / Q-10C + القاعدة V-12D (D-12D) + V-47 v2 (R-04 / ق-و) — ' . M039_SPEC);
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 039 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);
$changed = count($r['questions_added']) + $r['rule_registered'] + (is_array($r['v47']) ? 1 : 0);
$state = $changed > 0 ? 'before' : 'already';

// ---- markdown report (a re-run on the applied state keeps the report of the run that changed the data)
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration039', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $L = [];
    $L[] = '# Migration 039 — ب2: أسئلة Q-10B / Q-10C + القاعدة V-12D (D-12D) + V-47 v2';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- المصدر: قرار المالك 2026-12-08 «اعتمد السبعة» — `' . M039_SPEC . '` (القرار 1 R-04، القرار 7 المحطات، البند 7 القاعدة B) + ق-و (P14).';
    $L[] = '- اتكتب: `site_questions` و`rules` و`rule_versions` بس (+ حدث تدقيق `data.migration_039`). ولا أمر، ولا بند مقايسة، ولا فلوس.';
    $L[] = '';
    $L[] = '| البند | النتيجة |';
    $L[] = '|---|---|';
    $L[] = '| أسئلة اتضافت | ' . ($r['questions_added'] === [] ? 'ولا حاجة (موجودة من قبل)' : implode(' / ', $r['questions_added'])) . ' |';
    $L[] = '| القاعدة V-12D (D-12D) | ' . ($r['rule_registered'] === 1 ? 'اتسجلت v1' : 'موجودة من قبل') . ' |';
    $L[] = '| V-47 | ' . (is_array($r['v47']) ? "v{$r['v47']['from']} ← **v{$r['v47']['to']}** (R-04 + ق-و)" : 'متطبقة من قبل') . ' |';
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 039 on DB={$dbName}: changed={$changed} state={$state} questions_added="
    . count($r['questions_added']) . ' rule_registered=' . $r['rule_registered'] . ' v47=' . (is_array($r['v47']) ? "v{$r['v47']['from']}->v{$r['v47']['to']}" : 'already') . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
