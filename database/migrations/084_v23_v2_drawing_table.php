<?php
declare(strict_types=1);

/**
 * MI PRO Migration 084 — batch 27b (review M-3 of 22795da4): rule V-23 version 2.
 *
 * Batch 27 gave V-23 (K-06 cable tolerance) a second source: the drawing's own table «تمديد» (300 → 304010102,
 * 185 + 70 → 304010101, 500 → 304010202) against the billed cable line, ≤ 3 % = the table (warning), > 3 % = blocks approval
 * (the owner's guide v2, docs/drawing_symbols_guide_v2_2026-12-10.md:55 «الكابل: لحد 3% الجدول يتعتمد، وفوقها الاعتماد
 * يتمنع»). That behaviour is now a version of its own: rules.V-23 takes the canonical formula / source_ref of
 * RuleRegistry (source_ref starting «drawing_symbols_guide_v2:55» = RulesEngine::V23_TABLE_SOURCE), current_version + 1,
 * decided_by «official» with the guide's citation, and rule_versions gets that version (no recalculation proposals: no
 * quantity or price changes — the 075 / 077 pattern). RulesEngine counts a V-23 decision against the table source only
 * when it was recorded on / after this version (a decision taken on v1 still covers the calculation rows only); the table
 * blocks only when it is the reading of the order's ONE active drawing (batch 27b M-2), otherwise a warning.
 *
 * No money: every order's totals unchanged (gate, exit 4). Refused (exit 1) when V-23 is missing or has another title.
 * Idempotent: a second run finds V-23 at v2 — changed=0, nothing written. --dry-run (default; it wins over --apply)
 * applies, measures and rolls back; --apply commits. Writes docs/reports/migration084_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/084_v23_v2_drawing_table.php [--dry-run|--apply]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\Helpers;
use MiPro\RuleRegistry;
use MiPro\RulesEngine;

$argvList = $argv ?? [];
$dryRun = in_array('--dry-run', $argvList, true) || !in_array('--apply', $argvList, true);
$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dbName = (string)$config['db']['name'];

const M084_EVENT = 'data.migration_084';
const M084_RULE = 'V-23';
// the citations 084 itself wrote before (a194b802 .. 01c16c1c, then 3e0e7635 .. 1cc9ebe1) — the only human texts it may
// replace (re-review L-1 of 1cc9ebe1)
const M084_OLD_CITATIONS = [
    'docs/drawing_symbols_guide_v2_2026-12-10.md:55 «الكابل: لحد 3% الجدول يتعتمد، وفوقها الاعتماد يتمنع» (V-23 v2، الدفعة 27b)',
    'مصدر الجدول (v2، الدفعة 27b): docs/drawing_symbols_guide_v2_2026-12-10.md:55 «الكابل: لحد 3% الجدول يتعتمد، وفوقها الاعتماد يتمنع»؛ سطور الحساب (v1): مواصفات MI PRO §3.1 وقرار المرحلة 0 رقم 6',
];
const M084_NOTE = 'الدفعة 27b (مراجعة M-3): V-23 v2 — مصدر تاني = جدول «تمديد» تحت الرسم قدام سطر الكابل المفوتر (دليل المالك v2 :55)، بيمنع بس من المخطط الوحيد النشط للأمر، وقرار V-23 قبل v2 ما بيسكّتش مصدر الجدول (migration 084)';

foreach (['work_orders', 'rules', 'rule_versions', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the earlier migrations first.\n");
        exit(1);
    }
}
$t0 = microtime(true);
$audit = new AuditLogger($pdo);
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
$def = RuleRegistry::canonicalDefinition(M084_RULE);
if ($def === null || !str_starts_with((string)$def['source_ref'], RulesEngine::V23_TABLE_SOURCE)) {
    fwrite(STDERR, 'REFUSED MIGRATION 084: RuleRegistry V-23 is not v2 (source_ref ' . RulesEngine::V23_TABLE_SOURCE . '…) — the engine code of this branch is not deployed. Nothing written.' . "\n");
    exit(1);
}
$totalsAll = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $out[(int)$o['id']] = [round((float)$o['contractor_total'], 2), round((float)$o['consultant_total'], 2)];
    }
    return $out;
};
$hasDecided = (bool)$pdo->query("SHOW COLUMNS FROM rules LIKE 'decided_by'")->fetchColumn();

$state = 'already';
$changed = 0;
$from = null;
$to = null;
$row = [];
$citationOnly = null;   // [old decided_ref, new decided_ref] when only the citation text changes (review L-5)
$decidedKept = null;   // the human decided_by kept on the v1 -> v2 path (re-review L4 of 5458ceec)
$pdo->beginTransaction();
try {
    $before = $totalsAll();
    $row = $pdo->query('SELECT * FROM rules WHERE rule_id = ' . $pdo->quote(M084_RULE))->fetch(PDO::FETCH_ASSOC) ?: [];
    if ($row === []) {
        throw new RuntimeException('rule V-23 missing in the rules table. Nothing written.');
    }
    if (trim((string)$row['title']) !== trim((string)$def['title'])) {
        throw new RuntimeException('rule V-23 has another title «' . $row['title'] . '». Nothing written.');
    }
    $hasV2 = (int)$pdo->query("SELECT COUNT(*) FROM rule_versions WHERE rule_id = 'V-23' AND source_ref LIKE " . $pdo->quote(RulesEngine::V23_TABLE_SOURCE . '%'))->fetchColumn() > 0;
    if (!$hasV2) {
        $from = (int)$row['current_version'];
        $to = $from + 1;
        $src = Helpers::strSub((string)$def['source_ref'], 0, 255);
        $pdo->prepare('UPDATE rules SET formula = :f, severity = :s, source_ref = :sr, current_version = :v, updated_by = :u WHERE rule_id = :rid')
            ->execute([':f' => $def['formula'], ':s' => $def['severity'], ':sr' => $src, ':v' => $to, ':u' => $adminId ?: null, ':rid' => M084_RULE]);
        $pdo->prepare('INSERT INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note, changed_by)
            VALUES (:rid, :v, :f, :tol, :s, :sref, :note, :u)')
            ->execute([':rid' => M084_RULE, ':v' => $to, ':f' => $def['formula'], ':tol' => $row['tolerance'], ':s' => $def['severity'], ':sref' => $src,
                ':note' => Helpers::strSub(M084_NOTE, 0, 500), ':u' => $adminId ?: null]);
        if ($hasDecided) {
            $by = RuleRegistry::decidedBy(M084_RULE);
            $newRef = Helpers::strSub(trim(($by['date'] !== '' ? $by['date'] . ' — ' : '') . $by['citation']), 0, 255) ?: null;
            $oldRefs = array_map(static fn(string $c): string => Helpers::strSub(trim(($by['date'] !== '' ? $by['date'] . ' — ' : '') . $c), 0, 255), M084_OLD_CITATIONS);
            $curBy = (string)($row['decided_by'] ?? '');
            $curRef = (string)($row['decided_ref'] ?? '');
            // re-review L4 of 5458ceec: another human decision on V-23 (not «ai», not a citation 084 wrote) is kept
            if ($curBy !== '' && $curBy !== 'ai' && $curRef !== (string)$newRef && !in_array($curRef, $oldRefs, true)) {
                $decidedKept = $curBy;
            } else {
                $pdo->prepare('UPDATE rules SET decided_by = :by, decided_ref = :ref WHERE rule_id = :rid')
                    ->execute([':by' => $by['decided_by'], ':ref' => $newRef, ':rid' => M084_RULE]);
            }
        }
        $changed = 1;
    } elseif ($hasDecided) {
        // review L-5 of 01c16c1c: the citation names both parts (v1 calculation rows / v2 table); a DB that got 084 before
        // that wording takes it now (decided_ref only — no new version, no behaviour change). Re-review L-1 of 1cc9ebe1:
        // only over an «ai» citation or the exact text 084 wrote before — never over another human decision (kept, listed)
        $by = RuleRegistry::decidedBy(M084_RULE);
        $ref = Helpers::strSub(trim(($by['date'] !== '' ? $by['date'] . ' — ' : '') . $by['citation']), 0, 255) ?: null;
        $oldRefs = array_map(static fn(string $c): string => Helpers::strSub(trim(($by['date'] !== '' ? $by['date'] . ' — ' : '') . $c), 0, 255), M084_OLD_CITATIONS);
        $curRef = (string)($row['decided_ref'] ?? '');
        $replaceable = (string)$row['decided_by'] === 'ai' || ((string)$row['decided_by'] === $by['decided_by'] && in_array($curRef, $oldRefs, true));
        if (((string)$row['decided_by'] !== $by['decided_by'] || $curRef !== (string)$ref) && !$replaceable) {
            $state = 'kept';
            $citationOnly = [$curRef, (string)$row['decided_by']];
        } elseif ((string)$row['decided_by'] !== $by['decided_by'] || $curRef !== (string)$ref) {
            $pdo->prepare('UPDATE rules SET decided_by = :by, decided_ref = :ref WHERE rule_id = :rid')->execute([':by' => $by['decided_by'], ':ref' => $ref, ':rid' => M084_RULE]);
            $from = $to = (int)$row['current_version'];
            $citationOnly = [(string)($row['decided_ref'] ?? ''), (string)$ref];
            $changed = 1;
        }
    }
    $after = $totalsAll();
    if ($after !== $before) {
        throw new DomainException('order totals moved — 084 changes no money');
    }
    if ($state === 'kept') {
        // another human decision on V-23: left as it is (nothing written)
    } elseif ($changed > 0 && $citationOnly !== null) {
        $state = 'citation';
        $audit->log(null, M084_EVENT, $adminId, 'admin', ['rule_id' => M084_RULE, 'decided_ref' => $citationOnly[0]],
            ['rule_id' => M084_RULE, 'decided_ref' => $citationOnly[1]], 'migration 084: V-23 citation (calculation rows v1 / drawing table v2) — no new version, no money');
    } elseif ($changed > 0) {
        $state = 'before';
        $audit->log(null, M084_EVENT, $adminId, 'admin', ['rule_id' => M084_RULE, 'version' => $from, 'source_ref' => (string)$row['source_ref']],
            ['rule_id' => M084_RULE, 'version' => $to, 'source_ref' => (string)$def['source_ref']]
                + ($decidedKept !== null ? ['decided' => 'kept', 'decided_by' => $decidedKept, 'decided_ref' => (string)($row['decided_ref'] ?? '')] : []),
            'migration 084: ' . M084_NOTE . ($decidedKept !== null ? ' — decided=kept(' . $decidedKept . ')' : ''));   // review L6 of 0f3f2b89
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 084 GATE FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(4);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 084 FAILED, rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);

$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration084', $dbName, $dryRun);
if ($state === 'citation' || $state === 'kept') {
    // re-review L-2 of 1cc9ebe1: a citation update (or a human citation kept) is recorded too
    file_put_contents($reportFile, implode("\n", [
        '# Migration 084 — الدفعة 27b: استشهاد V-23', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " ({$seconds}s)",
        $state === 'citation'
            ? '- الحالة: decided_ref اتحدّث بس (من غير نسخة جديدة ومن غير فلوس، وفيه حدث audit ' . M084_EVENT . ').'
            : '- الحالة: decided_by «' . $citationOnly[1] . '» قرار بشري تاني — اتساب زي ما هو، وما اتكتبش أي حاجة.',
        '- قبل: ' . ($citationOnly[0] !== '' ? $citationOnly[0] : '(فاضي)'),
        '- بعد: ' . ($state === 'citation' ? $citationOnly[1] : $citationOnly[0]),
        '- الفلوس: إجماليات كل الأوامر زي ما هي (بوابة).', '',
    ]) . "\n");
} elseif ($state === 'before' || !is_file($reportFile)) {
    file_put_contents($reportFile, implode("\n", [
        '# Migration 084 — الدفعة 27b: V-23 v2 (جدول «تمديد» تحت الرسم)', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " ({$seconds}s)",
        '- الحالة: ' . ($state === 'before' ? "V-23 v{$from} ← v{$to}" : 'متطبقة من قبل (V-23 v2 موجودة)'),
        '- القرار: ' . ($decidedKept !== null
            ? 'decided=kept — قرار بشري («' . $decidedKept . '»: ' . (string)($row['decided_ref'] ?? '') . ') اتساب زي ما هو، والنسخة اتنقلت لـ v2 بس'
            : 'decided_by / decided_ref من RuleRegistry'),
        '- المصدر: ' . (string)$def['source_ref'],
        '- السلوك: ' . (string)$def['formula'],
        '- الفلوس: إجماليات كل الأوامر زي ما هي (بوابة).', '',
    ]) . "\n");
}
echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 084 on DB={$dbName}: state={$state} changed={$changed} version=" . ($to === null ? 'v2-present' : "{$from}->{$to}") . ($decidedKept !== null ? " decided=kept({$decidedKept})" : '') . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
