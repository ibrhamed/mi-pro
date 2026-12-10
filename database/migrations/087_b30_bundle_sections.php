<?php
declare(strict_types=1);

/**
 * MI PRO Migration 087 — batch 30 (coordinator 2026-12-11): the sections of a bundle PDF. SCHEMA ONLY.
 *
 * A multi-page PDF uploaded to an order (a «ملف تسليم كامل» of 46 pages) is sorted page by page after its OCR
 * (scripts/page_kinds.py, a port of the owner's sorter mq-whsource engine/package.py, ADR-047) and each section becomes
 * a child document of its own kind (IntakeService::splitBundle). This migration only adds what that needs to
 * wo_documents:
 *  - doc_type ENUM: the values 'warehouse', 'lab_cert', 'permit', 'photos', 'form155', 'checklist' APPENDED (the existing
 *    values keep their order — an append is metadata only, no row is rewritten);
 *  - parse_status ENUM: 'split' APPENDED (the bundle whose sections are its children);
 *  - parent_doc_id INT UNSIGNED NULL (+ index), page_from / page_to SMALLINT UNSIGNED NULL, kind_confidence DECIMAL(3,2)
 *    NULL, kind_why VARCHAR(255) NULL — all NULL on every existing row.
 * NO data row changes: no document is split here (only a NEW upload, or the employee's «أعد التقسيم» on one document).
 * Every existing document keeps parent_doc_id NULL, so OcrService::listByOrder reads exactly what it read before
 * (changed_orders = 0). Gates (else exit 4): the wo_documents row count and the signature of its existing columns, and
 * every order's totals / status, are the same before and after; no row has a parent_doc_id.
 *
 * --dry-run (the default; it wins over --apply when both are given) ALTERs nothing: it lists what an apply would add.
 * --apply runs the ALTERs (DDL commits on its own); on a DB other than mipro_test* it needs --confirm=APPLY-MI_PRO
 * (ApplyGuard). Idempotent: a re-run finds every value / column — changed=0, nothing written, no event. One audit row
 * data.migration_087 when the schema changed (the same as migration 076's new table).
 * Writes docs/reports/migration087_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/087_b30_bundle_sections.php [--dry-run|--apply] [--confirm=APPLY-MI_PRO]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\ApplyGuard;
use MiPro\AuditLogger;
use MiPro\Database;

$argvList = $argv ?? [];
$dryRun = in_array('--dry-run', $argvList, true) || !in_array('--apply', $argvList, true);
$confirm = '';
foreach ($argvList as $a) {
    if (str_starts_with((string)$a, '--confirm=')) {
        $confirm = substr((string)$a, 10);
    }
}
$config = require $rootDir . '/config/config.php';
$dbName = (string)$config['db']['name'];
$refusal = ApplyGuard::refusal($dbName, !$dryRun, $confirm);
if ($refusal !== null) {
    fwrite(STDERR, $refusal . "\n");
    exit(1);
}
$pdo = Database::connect($config['db']);

const M087_EVENT = 'data.migration_087';
const M087_DOC_TYPES = ['warehouse', 'lab_cert', 'permit', 'photos', 'form155', 'checklist'];
const M087_STATUSES = ['split'];
/** column => its definition (added in this order, after action_required) */
const M087_COLUMNS = [
    'parent_doc_id'   => "INT UNSIGNED NULL DEFAULT NULL COMMENT 'batch 30: the bundle this section was cut from'",
    'page_from'       => "SMALLINT UNSIGNED NULL DEFAULT NULL COMMENT 'batch 30: first page of the section in the bundle'",
    'page_to'         => "SMALLINT UNSIGNED NULL DEFAULT NULL COMMENT 'batch 30: last page of the section in the bundle'",
    'kind_confidence' => "DECIMAL(3,2) NULL DEFAULT NULL COMMENT 'batch 30: page sorter confidence (1.00 = chosen by the employee)'",
    'kind_why'        => "VARCHAR(255) NULL DEFAULT NULL COMMENT 'batch 30: why the section has its kind'",
];
const M087_INDEX = 'idx_wo_docs_parent';

if (!(bool)$pdo->query("SHOW TABLES LIKE 'wo_documents'")->fetchColumn()) {
    fwrite(STDERR, "Table wo_documents missing — apply the earlier migrations first.\n");
    exit(1);
}
$t0 = microtime(true);

/** @return list<string> the values of an ENUM column, in their order */
$enumValues = static function (string $col) use ($pdo): array {
    $type = (string)($pdo->query('SHOW COLUMNS FROM wo_documents LIKE ' . $pdo->quote($col))->fetch(PDO::FETCH_ASSOC)['Type'] ?? '');
    if (preg_match('/^enum\((.*)\)$/i', $type, $m) !== 1) {
        throw new RuntimeException("wo_documents.{$col} is not an ENUM ({$type})");
    }
    preg_match_all("/'((?:[^']|'')*)'/", $m[1], $vm);
    return array_map(static fn(string $v): string => str_replace("''", "'", $v), $vm[1]);
};
$colDef = static function (string $col) use ($pdo): ?array {
    $r = $pdo->query('SHOW FULL COLUMNS FROM wo_documents LIKE ' . $pdo->quote($col))->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : null;
};
$pdo->exec('SET SESSION group_concat_max_len = 1073741824'); // the signatures below cover EVERY row (default 1024 would cut)
$docsSig = static fn(): string => (string)$pdo->query("SELECT CONCAT(COUNT(*), ':', IFNULL(MD5(GROUP_CONCAT(CONCAT_WS(':', id, work_order_id, doc_type, original_name, stored_name, parse_status, IFNULL(page_range, ''), IFNULL(action_required, ''), IFNULL(deleted_at, '')) ORDER BY id SEPARATOR '|')), '')) FROM wo_documents")->fetchColumn();
$ordersSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, contractor_total, consultant_total, status) ORDER BY id SEPARATOR '|')) FROM work_orders")->fetchColumn();

$plan = [];
$typeValues = $enumValues('doc_type');
$statusValues = $enumValues('parse_status');
$missingTypes = array_values(array_diff(M087_DOC_TYPES, $typeValues));
$missingStatus = array_values(array_diff(M087_STATUSES, $statusValues));
$typeCol = $colDef('doc_type');
$statusCol = $colDef('parse_status');
$enumSql = static fn(array $vals): string => 'ENUM(' . implode(',', array_map(static fn(string $v): string => $pdo->quote($v), $vals)) . ')';
// review L6: a MODIFY restates the column whole — its collation and comment are carried over (never reset to the defaults)
$keep = static function (?array $col) use ($pdo): string {
    $coll = (string)($col['Collation'] ?? '');
    $out = $coll !== '' ? ' CHARACTER SET ' . explode('_', $coll)[0] . ' COLLATE ' . $coll : '';
    return $out;
};
$comment = static fn(?array $col): string => (string)($col['Comment'] ?? '') !== '' ? ' COMMENT ' . $pdo->quote((string)$col['Comment']) : '';
if ($missingTypes !== []) {
    $plan[] = ['what' => 'doc_type + ' . implode(', ', $missingTypes),
        'sql' => 'ALTER TABLE wo_documents MODIFY COLUMN doc_type ' . $enumSql(array_merge($typeValues, $missingTypes)) . $keep($typeCol)
            . ' NOT NULL DEFAULT ' . $pdo->quote((string)($typeCol['Default'] ?? 'other')) . $comment($typeCol)];
}
if ($missingStatus !== []) {
    $plan[] = ['what' => 'parse_status + ' . implode(', ', $missingStatus),
        'sql' => 'ALTER TABLE wo_documents MODIFY COLUMN parse_status ' . $enumSql(array_merge($statusValues, $missingStatus)) . $keep($statusCol)
            . ' NOT NULL DEFAULT ' . $pdo->quote((string)($statusCol['Default'] ?? 'pending')) . $comment($statusCol)];
}
$after = 'action_required';
foreach (M087_COLUMNS as $col => $def) {
    if ($colDef($col) === null) {
        $plan[] = ['what' => 'column ' . $col, 'sql' => "ALTER TABLE wo_documents ADD COLUMN {$col} {$def} AFTER {$after}"];
    }
    $after = $col;
}
$hasIndex = (bool)$pdo->query("SHOW INDEX FROM wo_documents WHERE Key_name = '" . M087_INDEX . "'")->fetch();
if (!$hasIndex) {
    $plan[] = ['what' => 'index ' . M087_INDEX, 'sql' => 'CREATE INDEX ' . M087_INDEX . ' ON wo_documents (parent_doc_id)'];
}

$before = [$docsSig(), $ordersSig()];
$changed = 0;
if (!$dryRun && $plan !== []) {
    try {
        foreach ($plan as $p) {
            // DDL: implicit commit, one statement each. Review L6: ALGORITHM=INSTANT where MySQL 8.4 allows it (an ENUM
            // append, an added NULL column), else the server's own choice
            if (str_starts_with($p['sql'], 'ALTER TABLE')) {
                try {
                    $pdo->exec($p['sql'] . ', ALGORITHM=INSTANT');
                } catch (PDOException $e) {
                    $pdo->exec($p['sql']);
                }
            } else {
                $pdo->exec($p['sql']);
            }
            $changed++;
        }
        $afterSig = [$docsSig(), $ordersSig()];
        $parents = (int)$pdo->query('SELECT COUNT(*) FROM wo_documents WHERE parent_doc_id IS NOT NULL')->fetchColumn();
        if ($afterSig !== $before || $parents !== 0) {
            throw new DomainException('a data row moved (wo_documents ' . $before[0] . ' -> ' . $afterSig[0] . ', orders '
                . ($afterSig[1] === $before[1] ? 'same' : 'CHANGED') . ', parent_doc_id set on ' . $parents . ' rows)');
        }
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        (new AuditLogger($pdo))->log(null, M087_EVENT, $ownerId > 0 ? $ownerId : null, 'system', null,
            ['table' => 'wo_documents', 'added' => array_column($plan, 'what')],
            'migration 087 (الدفعة 30): أنواع أقسام الحزمة + حالة split + أعمدة القسم (parent_doc_id / page_from / page_to / kind_confidence / kind_why) — schema بس، ولا مستند اتقسم');
    } catch (DomainException $e) {
        fwrite(STDERR, 'MIGRATION 087 GATE FAILED: ' . $e->getMessage() . "\n");
        exit(4);
    } catch (Throwable $e) {
        fwrite(STDERR, 'MIGRATION 087 FAILED after ' . $changed . ' of ' . count($plan) . ' statements: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
$state = $plan === [] ? 'already' : ($dryRun ? 'planned' : 'before');
$docCount = (int)explode(':', $before[0])[0];
$seconds = round(microtime(true) - $t0, 1);

$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = ApplyGuard::migrationReportFile($reportDir, 'migration087', $dbName, $dryRun);
if ($changed > 0 || $dryRun || !is_file($reportFile)) {
    $L = ['# Migration 087 — الدفعة 30: أقسام الحزمة (schema بس)', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (ولا ALTER اتعمل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " ({$seconds} ث) — state={$state} changed={$changed}.",
        '- ' . ($plan === [] ? 'كل حاجة موجودة من قبل — ولا حاجة اتغيرت.' : ($dryRun ? 'هيتضاف' : 'اتضاف') . ': ' . implode(' · ', array_column($plan, 'what')) . '.'),
        '- المستندات: ' . $docCount . ' سطر — ولا سطر اتغير (بصمة واحدة قبل وبعد)، وكلها parent_doc_id = NULL؛ ولا مستند اتقسم.',
        '- الأوامر: الإجماليات والحالات زي ما هي (changed_orders = 0).', ''];
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}
echo ($dryRun ? 'DRY-RUN' : 'APPLIED') . " MIGRATION 087 on DB={$dbName}: state={$state} changed={$changed}"
    . ($dryRun && $plan !== [] ? ' planned=' . count($plan) : '') . " docs={$docCount} docs_changed=0 changed_orders=0 ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
