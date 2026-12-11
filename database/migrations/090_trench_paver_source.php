<?php
declare(strict_types=1);

/**
 * MI PRO Migration 090 — batch 35: where a trench row's «فرادة» (use_paver) came from (coordinator 2026-12-11, after L-41).
 *
 * L-41 says WHICH streets allow paver 306010003 (main / secondary and protected); it adds none by itself. On a
 * «رئيسي / فرعي» row the engine bills it only when use_paver has a source (TrenchCalcEngine::paverSourced): a «فرادة = نعم»
 * cell of a drawing / the official quantity model, or the employee's choice — never the sketch readers' automatic mark
 * (OcrService::surfaceTrenchFields: asphalt width ≥ 2). «مصان» rows keep their behaviour (they do not read the column).
 *
 *  1. Schema (DDL auto-commits: --dry-run only lists it): wo_trench_rows.paver_source ENUM('reader','drawing','template',
 *     'user') NULL, paver_confirmed_by INT NULL, paver_confirmed_at DATETIME NULL (after use_paver). The archive keeps whole
 *     rows as row_json (RowArchive), so it needs no column.
 *  2. Backfill (once, audit event data.migration_090; only rows whose paver_source is NULL; the notes are NEVER changed):
 *     - notes carrying «[الفرادة: اختيار المستخدم]» (the wip build c6c5e05e) → 'user' (who / when not known: NULL);
 *     - the readers' rows — notes starting «مستخرج آلياً من الكروكي» (OcrService, TrenchCalcEngine::isAutoExtracted) or
 *       source_ref «horus:» (HorusReviewImporter) → 'reader';
 *     - owner_doc rows with use_paver = 1 → 'template': migrations 073 (#74), 074 (#173) and 081 (#4) read them from the
 *       segments table of the official quantity model «حساب كميات العقد الموحد 2021» (its «فرادة» column);
 *     - anything else → NULL (not known; never guessed).
 *     No BOQ line and no total changes here (gates, else rolled back, exit 4); the engine's billing is recalc_all's.
 *
 * --dry-run (default; wins over --apply): on a database with the columns the backfill is applied, measured and rolled
 * back; without them the counts are reported only. --apply commits. Idempotent: a re-run adds no column, backfills nothing
 * (state=already) and logs no event. Writes docs/reports/migration090_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/090_trench_paver_source.php [--dry-run|--apply] [--confirm=APPLY-MI_PRO]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\ApplyGuard;
use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\TrenchCalcEngine;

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
$pdo->exec('SET SESSION group_concat_max_len = 1073741824');

const M090_EVENT = 'data.migration_090';

foreach (['wo_trench_rows', 'work_orders', 'wo_boq_items', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the earlier migrations first.\n");
        exit(1);
    }
}
if (!(bool)$pdo->query("SHOW COLUMNS FROM wo_trench_rows LIKE 'source_ref'")->fetch()) {
    fwrite(STDERR, "Column wo_trench_rows.source_ref missing — apply migration 015 first.\n");
    exit(1);
}

$mark = $pdo->quote('%' . TrenchCalcEngine::LEGACY_PAVER_NOTE_MARK . '%');
$auto = $pdo->quote(TrenchCalcEngine::AUTO_NOTE_PREFIX . '%');
// the order matters: the employee's mark first, then the readers, then the quantity model (each only on rows still NULL)
$classes = [
    'user'     => "notes LIKE {$mark}",
    'reader'   => "(TRIM(COALESCE(notes, '')) LIKE {$auto} OR source_ref LIKE 'horus:%')",
    'template' => "source_ref LIKE 'owner_doc:%' AND use_paver = 1",
];

$t0 = microtime(true);
$cols = array_column($pdo->query("SHOW COLUMNS FROM wo_trench_rows")->fetchAll(PDO::FETCH_ASSOC), 'Field');
$ddl = [];
if (!in_array('paver_source', $cols, true)) {
    $ddl[] = "ALTER TABLE wo_trench_rows ADD COLUMN paver_source ENUM('reader','drawing','template','user') NULL DEFAULT NULL COMMENT 'where use_paver came from (migration 090, TrenchCalcEngine::paverSourced)' AFTER use_paver";
}
if (!in_array('paver_confirmed_by', $cols, true)) {
    $ddl[] = "ALTER TABLE wo_trench_rows ADD COLUMN paver_confirmed_by INT NULL DEFAULT NULL COMMENT 'the user who chose the paver (paver_source = user, migration 090)' AFTER paver_source";
}
if (!in_array('paver_confirmed_at', $cols, true)) {
    $ddl[] = "ALTER TABLE wo_trench_rows ADD COLUMN paver_confirmed_at DATETIME NULL DEFAULT NULL COMMENT 'when the paver was chosen (migration 090)' AFTER paver_confirmed_by";
}
$hasColumns = $ddl === [];
$done = (int)$pdo->query('SELECT COUNT(*) FROM audit_events WHERE event_type = ' . $pdo->quote(M090_EVENT))->fetchColumn() > 0;

// what the backfill would set, measured before (each class on the rows the earlier classes leave)
$planned = [];
$taken = [];
foreach ($classes as $src => $where) {
    $not = $taken === [] ? '' : ' AND NOT (' . implode(') AND NOT (', $taken) . ')';
    $nullOnly = $hasColumns ? ' AND paver_source IS NULL' : '';
    $planned[$src] = [
        'rows'   => (int)$pdo->query("SELECT COUNT(*) FROM wo_trench_rows WHERE ({$where}){$not}{$nullOnly}")->fetchColumn(),
        'paver'  => (int)$pdo->query("SELECT COUNT(*) FROM wo_trench_rows WHERE ({$where}){$not}{$nullOnly} AND use_paver = 1")->fetchColumn(),
        'orders' => array_map('intval', $pdo->query("SELECT DISTINCT work_order_id FROM wo_trench_rows WHERE ({$where}){$not}{$nullOnly} ORDER BY work_order_id")->fetchAll(PDO::FETCH_COLUMN)),
    ];
    $taken[] = $where;
}
$allRows = (int)$pdo->query('SELECT COUNT(*) FROM wo_trench_rows')->fetchColumn();
$mainPaverOrders = $pdo->query("SELECT work_order_id, COUNT(*) FROM wo_trench_rows WHERE street_layer = 'إسفلتي رئيسي / فرعي' AND use_paver = 1 GROUP BY work_order_id ORDER BY work_order_id")->fetchAll(PDO::FETCH_KEY_PAIR);

$totalsSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, contractor_total, consultant_total, status, readiness_score) ORDER BY id SEPARATOR '|')) FROM work_orders")->fetchColumn();
$boqSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, item_code, quantity, contractor_line_total) ORDER BY id SEPARATOR '|')) FROM wo_boq_items")->fetchColumn();
$notesSig = static fn(): string => (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, IFNULL(notes, ''), use_paver) ORDER BY id SEPARATOR '|')) FROM wo_trench_rows")->fetchColumn();
$set = array_fill_keys(array_keys($classes), 0);

try {
    foreach ($ddl as $q) {
        if ($dryRun) {
            echo 'PLANNED (dry-run: not run — DDL auto-commits): ' . $q . "\n";
        } else {
            echo 'RUN: ' . $q . "\n";
            $pdo->exec($q);
        }
    }
    if (!$dryRun) {
        $hasColumns = true;
    }
    if ($hasColumns && !$done) {
        $before = [$totalsSig(), $boqSig(), $notesSig()];
        $pdo->beginTransaction();
        foreach ($classes as $src => $where) {
            $set[$src] = (int)$pdo->exec("UPDATE wo_trench_rows SET paver_source = " . $pdo->quote($src) . " WHERE paver_source IS NULL AND ({$where})");
        }
        $after = [$totalsSig(), $boqSig(), $notesSig()];
        if ($after !== $before) {
            $pdo->rollBack();
            fwrite(STDERR, "MIGRATION 090 GATE FAILED (totals / BOQ / notes moved) — rolled back, nothing written.\n");
            exit(4);
        }
        if (array_sum($set) > 0 || !$dryRun) {
            $adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
            (new AuditLogger($pdo))->log(null, M090_EVENT, $adminId > 0 ? $adminId : null, 'system', null,
                ['columns' => ['paver_source', 'paver_confirmed_by', 'paver_confirmed_at'], 'backfill' => $set,
                    'orders' => array_map(static fn(array $p): array => $p['orders'], $planned)],
                'migration 090: مصدر «الفرادة» لكل صف حفر (قارئ / رسم / نموذج / الموظف) — على «رئيسي / فرعي» الفرادة بتتحسب بس لو ليها مصدر؛ الملاحظات ما اتغيرتش، ومفيش فلوس اتغيرت');
        }
        $dryRun ? $pdo->rollBack() : $pdo->commit();
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 090 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$seconds = round(microtime(true) - $t0, 1);
$state = ($ddl !== [] || ($hasColumns && !$done)) ? 'before' : 'already';
$reportDir = $rootDir . '/docs/reports';
$reportFile = ApplyGuard::migrationReportFile($reportDir, 'migration090', $dbName, $dryRun);
if ($state === 'before' || !is_file($reportFile)) {
    $label = ['user' => 'الموظف (علامة الملاحظات القديمة، الملاحظات زي ما هي)', 'reader' => 'القارئ (OcrService / مراجعة المقاطع)', 'template' => 'نموذج حساب الكميات (owner_doc، فرادة = 1)'];
    $L = [];
    $L[] = '# Migration 090 — مصدر «الفرادة» لكل صف حفر';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (الملء اتطبق واتقاس واترجع لو الأعمدة موجودة؛ الـ DDL ما اتنفذش)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- القاعدة (المنسّق بعد L-41): على «رئيسي / فرعي» الفرادة 306010003 بتتحسب بس لو مصدرها رسم / نموذج / الموظف؛ علامة القارئ لوحدها لأ. «مصان» زي ما هو.';
    $L[] = '- الملاحظات ما اتغيرتش ولا حرف، ومفيش بند مقايسة ولا إجمالي اتغير (بوابات).';
    $L[] = '';
    $L[] = '| البند | النتيجة |';
    $L[] = '|---|---|';
    $L[] = '| الأعمدة `paver_source` / `paver_confirmed_by` / `paver_confirmed_at` | ' . ($ddl === [] ? 'موجودة من قبل' : ($dryRun ? 'مخططة (ما اتنفذتش)' : 'اتضافت')) . ' |';
    $L[] = '| صفوف الحفر كلها | ' . $allRows . ' |';
    foreach ($classes as $src => $_) {
        $L[] = '| ← `' . $src . '`: ' . $label[$src] . ' | ' . ($done ? 'متطبق من قبل' : ($set[$src] > 0 ? $set[$src] : $planned[$src]['rows'])) . ' صف (منهم فرادة = 1: ' . $planned[$src]['paver'] . ')، أوامر: ' . (implode('، ', $planned[$src]['orders']) ?: '—') . ' |';
    }
    $L[] = '| ← NULL (مش معروف) | الباقي |';
    $L[] = '';
    $L[] = '| صفوف «رئيسي / فرعي» عليها فرادة = 1 (الأمر: العدد) | ' . ($mainPaverOrders === [] ? 'مفيش' : implode('، ', array_map(static fn($k, $v): string => "#{$k}: {$v}", array_keys($mainPaverOrders), $mainPaverOrders))) . ' |';
    $L[] = '|---|---|';
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN' : 'APPLIED') . " MIGRATION 090 on DB={$dbName}: state={$state} columns=" . ($ddl === [] ? 'present' : ($dryRun ? 'planned' : 'added'))
    . ' user=' . ($done ? 'already' : ($set['user'] ?: $planned['user']['rows'])) . ' reader=' . ($done ? 'already' : ($set['reader'] ?: $planned['reader']['rows']))
    . ' template=' . ($done ? 'already' : ($set['template'] ?: $planned['template']['rows'])) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
