<?php
declare(strict_types=1);

/**
 * SUPERSEDED 2026-12-10, user-decides rule (coordinator, batch 27b review of 5458ceec): guessing «same drawing?» from
 * file names / document ids always left a hole, so a drawing moved onto an order with trench rows now asks the user
 * («استبدال» / «إضافة مسار جديد», TrenchCalcEngine::addExtractedRows). This migration was never applied anywhere live,
 * is not a step of any batch / run_tests, and refuses to run; kept for the record only (no file is deleted).
 *
 * MI PRO Migration 087 — batch 27b (re-review H-1 of 1cc9ebe1, coordinator's refinement): the drawing of the legacy
 * sketch rows.
 *
 * Trench rows extracted from a drawing before the source tags («[sketch:doc<id>#<n>:<surface>]») carry no document; their
 * note names the drawing they were read from («اسم الرسم «H.T-252113059 Layout1 (1)»»). The transfer check
 * (TrenchCalcEngine::splitTransferClash) takes such a row as the transferred drawing's when its drawing is unclear, and
 * refuses the transfer («في سطور حفر قديمة لنفس المسار، راجعها قبل النقل») — never a doubled length. This migration writes,
 * once, the drawing each legacy row names when the name points to ONE drawing of the order — a base number (6+ digits)
 * shared by two drawings (#16: «H.T-252113059.pdf» / «H.T-252113059N (1).pdf») is unclear and left (TrenchCalcEngine::
 * legacyDrawingOwner over the drawings the reader can read, DrawingReader::readableDrawings): the marker
 * « [legacy-drawing:doc<id>]» is appended to the row's note (the note keeps its text = the cited source). A row whose
 * drawing is ambiguous (two candidates) or unnamed stays as it is.
 *
 * Why the note and not wo_trench_rows.source_ref: a non-empty source_ref makes the row a «detailed segment»
 * (TrenchCalcEngine::detailedSegmentCount), which refuses every later transfer and changes how the frame treats the order.
 * The marker is not a «[sketch:…]» tag either, so the row keeps its geometric key (autoRowKey / rowFingerprint): the
 * de-duplication of a later transfer is unchanged.
 *
 * No money, no delete: only notes of legacy rows change; gates (exit 4): every order's totals, the trench row count and
 * every row's length unchanged. Idempotent: a marked row is skipped — a second run changed=0. --dry-run (default; it wins
 * over --apply) applies, measures and rolls back; --apply commits. Audit event data.migration_087 (every row: id, order,
 * document, the note's drawing name). Writes docs/reports/migration087_<db>_<dryrun|apply>.md (the rows tagged and the
 * rows left).
 * Usage: php database/migrations/087_legacy_sketch_rows_drawing.php [--dry-run|--apply]
 */

fwrite(STDERR, "REFUSED: migration 087 is superseded (2026-12-10, user-decides rule) - nothing to run.\n");
exit(1);

$rootDir = dirname(__DIR__, 3);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\TrenchCalcEngine;

$argvList = $argv ?? [];
$dryRun = in_array('--dry-run', $argvList, true) || !in_array('--apply', $argvList, true);
$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dbName = (string)$config['db']['name'];

const M087_EVENT = 'data.migration_087';
const M087_NOTE_MAX = 300;

foreach (['work_orders', 'wo_trench_rows', 'wo_documents', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the earlier migrations first.\n");
        exit(1);
    }
}
$t0 = microtime(true);
$audit = new AuditLogger($pdo);
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
$engine = new TrenchCalcEngine($pdo, new CatalogRepository($pdo), new BoqRepository($pdo));
$totalsAll = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $out[(int)$o['id']] = [round((float)$o['contractor_total'], 2), round((float)$o['consultant_total'], 2)];
    }
    return $out;
};
$lengthsAll = static fn(): array => $pdo->query('SELECT id, length_m FROM wo_trench_rows ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
$prefix = $pdo->quote(TrenchCalcEngine::AUTO_NOTE_PREFIX . '%');
$legacySql = "SELECT id, work_order_id, length_m, notes FROM wo_trench_rows WHERE notes LIKE {$prefix} AND notes NOT LIKE '%[sketch:%' ORDER BY work_order_id, id";

$tagged = [];
$left = [];
$already = 0;
$pdo->beginTransaction();
try {
    $before = $totalsAll();
    $lenBefore = $lengthsAll();
    $upd = $pdo->prepare('UPDATE wo_trench_rows SET notes = :n WHERE id = :id AND work_order_id = :wo');
    $drawingsOf = [];
    foreach ($pdo->query($legacySql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $notes = (string)$r['notes'];
        if (str_contains($notes, TrenchCalcEngine::LEGACY_DRAWING_MARK)) {
            $already++;
            continue;
        }
        $wo = (int)$r['work_order_id'];
        $drawingsOf[$wo] ??= $engine->drawingNames($wo, null);
        $name = preg_match('/اسم الرسم «([^»]+)»/u', $notes, $m) === 1 ? $m[1] : '';
        $owner = TrenchCalcEngine::legacyDrawingOwner($notes, $drawingsOf[$wo]);
        $item = ['id' => (int)$r['id'], 'wo' => $wo, 'length' => (float)$r['length_m'], 'name' => $name,
            'drawings' => implode(' / ', array_map(static fn(int $id, string $n): string => "#{$id} {$n}", array_keys($drawingsOf[$wo]), $drawingsOf[$wo]))];
        $newNotes = $notes . ' ' . TrenchCalcEngine::LEGACY_DRAWING_MARK . $owner . ']';
        if ($owner === null || mb_strlen($newNotes) > M087_NOTE_MAX) {
            $left[] = $item + ['why' => $owner === null ? ($name === '' ? 'الملاحظة ما فيهاش اسم رسم' : 'الاسم مش بيشاور على مخطط واحد (أو رقمه الأساسي على أكتر من مخطط)') : 'الملاحظة طويلة'];
            continue;
        }
        $upd->execute([':n' => $newNotes, ':id' => (int)$r['id'], ':wo' => $wo]);
        $tagged[] = $item + ['doc' => $owner, 'doc_name' => (string)($drawingsOf[$wo][$owner] ?? '')];
    }
    if ($totalsAll() !== $before) {
        throw new DomainException('order totals moved — 087 changes no money');
    }
    if ($lengthsAll() !== $lenBefore) {
        throw new DomainException('a trench row was added / removed / changed length — 087 only marks notes');
    }
    if ($tagged !== []) {
        $audit->log(null, M087_EVENT, $adminId, 'admin', ['rows' => array_map(static fn(array $t): array => ['id' => $t['id'], 'wo' => $t['wo']], $tagged)],
            ['rows' => array_map(static fn(array $t): array => ['id' => $t['id'], 'wo' => $t['wo'], 'document_id' => $t['doc'], 'note_drawing' => $t['name']], $tagged)],
            'migration 087: legacy sketch rows → the drawing their note names (« [legacy-drawing:doc<id>]»), no money');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 087 GATE FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(4);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 087 FAILED, rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);
$state = $tagged !== [] ? 'before' : 'already';
$orders = array_values(array_unique(array_column($tagged, 'wo')));

$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration087', $dbName, $dryRun);
if ($state === 'before' || !is_file($reportFile)) {
    $L = ['# Migration 087 — الدفعة 27b: مخطط صفوف الكروكي القديمة (مراجعة H-1)', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " ({$seconds}s)",
        '- اتعلّم: ' . count($tagged) . ' صف على ' . count($orders) . ' أمر. فضل من غير علامة: ' . count($left) . '. متعلّم من قبل: ' . $already . '.',
        '- الفلوس: إجماليات كل الأوامر وأطوال كل الصفوف زي ما هي (بوابة). مفيش حذف.', '',
        '| الصف | الأمر | الطول | اسم الرسم في الملاحظة | المخطط | مخططات الأمر |', '|---|---|---|---|---|---|'];
    foreach ($tagged as $t) {
        $L[] = "| #{$t['id']} | #{$t['wo']} | {$t['length']} | {$t['name']} | #{$t['doc']} {$t['doc_name']} | {$t['drawings']} |";
    }
    if ($left !== []) {
        $L[] = '';
        $L[] = '**فضلت من غير علامة** (التحويل عليها بيترفض لحد ما تتراجع):';
        $L[] = '';
        $L[] = '| الصف | الأمر | الطول | اسم الرسم | السبب | مخططات الأمر |';
        $L[] = '|---|---|---|---|---|---|';
        foreach ($left as $t) {
            $L[] = "| #{$t['id']} | #{$t['wo']} | {$t['length']} | {$t['name']} | {$t['why']} | {$t['drawings']} |";
        }
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}
echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 087 on DB={$dbName}: state={$state} changed=" . count($tagged) . ' orders=' . count($orders)
    . ' left=' . count($left) . " already={$already} changed_orders=0 ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
