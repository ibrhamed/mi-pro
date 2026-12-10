<?php
declare(strict_types=1);

/**
 * MI PRO Migration 082 — batch 27, the owner's guide v2 (docs/drawing_symbols_guide_v2_2026-12-10.md, «دليل رموز المخطط
 * والسماحات والفنيات — v2», sent by the owner 2026-12-10).
 *
 *  A. Order #46 (262027502, type 402) re-derived by the engine with the guide's p3 «ضوابط تدقيق ميدانية» check 1 (surface
 *     split, :77): the drawing's own table (doc #6 «L.T-262027502 Layout1 (1)», p1, row «حفرية») gives أسفلت 32 + صبة 3 =
 *     35 m (and سحب 1 m = the 1.0CP mark), the marks give 3.5AS + 31.0AS + 0.5AS = 35 m: the totals agree, so the 3 m is a
 *     surface split, not a length error — the 32 m stays asphalt, the 3 m is CONC (earth excavation + 301010308 +
 *     306020009, no milling, no asphalt reinstatement). The cells are read by the drawing reader
 *     (tools/drawing_reader/read_drawing.py, DrawingReader::readDocument — read only, nothing saved) and the rows come
 *     from OcrService::trenchRowsFromOcr(…, length table) — the same engine rule a new drawing gets (fix the engine, never
 *     the order). The asphalt row is updated in place (created_at stays; the old values in the audit event, 072 / 073
 *     pattern), the CONC row is added, then TrenchCalcEngine::calculateAndSyncBoq(…, '082') — changed BOQ lines are
 *     archived by the engine (wo_boq_items_archive), never deleted.
 *  B. The rules of the guide registered (rules + rule_versions v1 + decided_by, the 062 pattern, collision = refused):
 *     V-60 (CP ≥ 100 m review warning, :29), V-61 (more than 3 joint boxes, :74), S-14 (S.L.D box item, suggestion only, :50).
 *
 * Refused (nothing written, exit 1) when: #46 is not exactly one order 262027502, or is approved / versioned / certified;
 * the drawing PDF is missing or its SHA-256 differs; no Python for the reader; the reader's table is not أسفلت 32 / صبة 3 /
 * سحب 1 (dug 35) on a drawing printed 262027502; a trench row of #46 is not a sketch row of doc #6 (a person's row, a
 * detailed segment, a user edit); a rule ID exists with another title.
 * Gates (else everything is rolled back, exit 4): #46 = M082_TARGET exactly, its line sum = its header, every other order's
 * totals unchanged.
 * Idempotent: a second run finds the rows and rules as they should be: changed=0, nothing written (no audit event).
 * --dry-run (default; it wins over --apply when both are given) applies, measures and rolls back; --apply commits.
 * Writes docs/reports/migration082_<db>_<dryrun|apply>.md (line by line before / after).
 * Usage: php database/migrations/082_batch27_guide_v2.php [--dry-run|--apply]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\DrawingReader;
use MiPro\Helpers;
use MiPro\OcrService;
use MiPro\RuleRegistry;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;

$argvList = $argv ?? [];
$dryRun = in_array('--dry-run', $argvList, true) || !in_array('--apply', $argvList, true);
$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dbName = (string)$config['db']['name'];

const M082 = '082';
const M082_EVENT = 'data.migration_082';
const M082_WO = '262027502';
const M082_ORDER_ID = 46;
const M082_DOC_ID = 6;
/** SHA-256 of doc #6 (storage/uploads and storage/test_uploads wo_46/20261205_231144_517d17c83daa7426.pdf, same bytes). */
const M082_PDF_SHA256 = '4ed2118bbf3c640459a7523ba38e8fd6d9bc7b62994d57e1674058f27122e8b5';
/** The drawing table of doc #6 p1 (row «حفرية»): أسفلت 32, صبة 3 (dug 35); سحب 1 (= the 1.0CP mark, not dug). */
const M082_TABLE = ['cells' => ['AS' => 32.0, 'CONC' => 3.0], 'dug' => 35.0, 'cp' => 1.0];
/** #46 before (mi_pro 2026-12-10, after batch 20) and after 082 (measured by the engine on a clone of mi_pro, --dry-run). */
const M082_BEFORE = [5292.80, 338.56];
const M082_TARGET = [5603.45, 371.29];
const M082_REASON = 'دليل المالك v2 ص3 ضابط 1 (262027502): جدول المخطط أسفلت 32 + صبة 3 = 35 = مجموع العلامات ⇒ تقسيم سطح، مش غلط طول — الـ 3 م صبة (حفر ترابي + 301010308 + 306020009)، مش أسفلت';
const M082_RULES = [
    'V-60' => 'الدفعة 27: دليل المالك v2 ص1 §1 — CP ≥ 100 م تنبيه مراجعة',
    'V-61' => 'الدفعة 27: دليل المالك v2 ص3 §4 — مربعات اللحام حد أقصى 3',
    'S-14' => 'الدفعة 27: دليل المالك v2 ص2 §2 — أكواد صناديق S.L.D (اقتراح بس)',
];

foreach (['work_orders', 'wo_boq_items', 'wo_boq_items_archive', 'wo_trench_rows', 'wo_documents', 'wo_ocr_results', 'audit_events', 'wo_versions', 'wo_financial_lifecycle', 'users', 'rules', 'rule_versions'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the earlier migrations first.\n");
        exit(1);
    }
}
$refuse = static function (string $why): never {
    fwrite(STDERR, "REFUSED MIGRATION 082: {$why} — nothing written.\n");
    exit(1);
};

$t0 = microtime(true);
$boqRepo = new BoqRepository($pdo);
$catalog = new CatalogRepository($pdo);
$engine = new TrenchCalcEngine($pdo, $catalog, $boqRepo);
$audit = new AuditLogger($pdo);
$docRepo = new DocumentRepository($pdo, $rootDir);
$adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
if ($adminId <= 0) {
    $refuse('no admin (owner) account');
}

// ---------------------------------------------------------------------------------------------------- A. the order + source
$ordStmt = $pdo->prepare("SELECT wo.*, (wo.status = 'approved' OR EXISTS (SELECT 1 FROM wo_versions v WHERE v.work_order_id = wo.id)
    OR EXISTS (SELECT 1 FROM wo_financial_lifecycle f WHERE f.work_order_id = wo.id AND f.collection_status <> 'pending')) AS locked
    FROM work_orders wo WHERE wo.wo_number = :n AND wo.deleted_at IS NULL AND wo.operational_stage <> 'olap_header' ORDER BY wo.id");
$ordStmt->execute([':n' => M082_WO]);
$orders = $ordStmt->fetchAll(PDO::FETCH_ASSOC);
if (count($orders) !== 1 || (int)$orders[0]['id'] !== M082_ORDER_ID) {
    $refuse('order ' . M082_WO . ' is not exactly one order with id ' . M082_ORDER_ID);
}
$order = $orders[0];
$woId = M082_ORDER_ID;
if ((int)$order['locked'] === 1) {
    $refuse("order #{$woId} is approved / versioned / certified");
}
$doc = $docRepo->findById($woId, M082_DOC_ID);
if ($doc === null || (string)($doc['doc_type'] ?? '') !== 'sketch' || !empty($doc['deleted_at'])) {
    $refuse('document #' . M082_DOC_ID . ' is not an active sketch of #' . $woId);
}
$pdfPath = $docRepo->getFilePath($doc);
if (!is_file($pdfPath)) {
    $refuse("the drawing PDF {$pdfPath} is missing");
}
$sha = hash_file('sha256', $pdfPath);
if ($sha !== M082_PDF_SHA256) {
    $refuse("the drawing PDF {$pdfPath} SHA-256 {$sha} ≠ " . M082_PDF_SHA256);
}
if (DrawingReader::pythonPath() === null) {
    $refuse('no Python with PyMuPDF for the drawing reader (DrawingReader::pythonPath)');
}
$reader = (new DrawingReader($docRepo, $rootDir))->readDocument($pdfPath);
if ($reader === null) {
    $refuse('the drawing reader gave no result for document #' . M082_DOC_ID);
}
$printed = (string)($reader['identity']['work_order'] ?? '');
if ($printed !== M082_WO) {
    $refuse("the drawing is printed with order «{$printed}», not " . M082_WO);
}
$lengthTable = is_array($reader['network_summary']['length_table'] ?? null) ? $reader['network_summary']['length_table'] : null;
$cells = OcrService::tableSurfaceCells($lengthTable);
if ($cells === null || $cells['cells'] != M082_TABLE['cells'] || abs($cells['dug'] - M082_TABLE['dug']) > 0.0005 || abs($cells['cp'] - M082_TABLE['cp']) > 0.0005) {
    $refuse('the drawing table is not أسفلت 32 / صبة 3 / سحب 1: ' . json_encode($cells, JSON_UNESCAPED_UNICODE));
}
$ocrRow = null;
foreach ((new OcrService($pdo))->listByOrder($woId) as $o) { // newest first, active documents only
    if ((int)$o['document_id'] === M082_DOC_ID) {
        $ocrRow = $o;
        break;
    }
}
if ($ocrRow === null) {
    $refuse('document #' . M082_DOC_ID . ' has no OCR reading');
}
$read = OcrService::trenchRowsFromOcr($ocrRow, (string)$order['wo_type'], 0, $lengthTable);
$surfaceOf = static fn(array $row): string => preg_match('/\((AS|NG|T|I|CER|CONC|CP)\)/', (string)($row['notes'] ?? ''), $m) === 1 ? $m[1] : '';
$readBySurf = [];
foreach ($read['rows'] as $i => $rr) {
    $readBySurf[$surfaceOf($rr)] = $rr + ['_tag' => TrenchCalcEngine::sourceTag(M082_DOC_ID, $i + 1, $surfaceOf($rr))];
}
if (empty($read['table_split']) || array_keys($readBySurf) !== ['AS', 'CONC'] || abs((float)$readBySurf['AS']['length_m'] - 32.0) > 0.0005
    || abs((float)$readBySurf['CONC']['length_m'] - 3.0) > 0.0005) {
    $refuse('the engine did not split doc #' . M082_DOC_ID . ' into AS 32 + CONC 3: ' . json_encode(array_map(static fn(array $r): array => [$r['street_layer'], $r['length_m']], $read['rows']), JSON_UNESCAPED_UNICODE));
}

$totalsAll = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $out[(int)$o['id']] = [round((float)$o['contractor_total'], 2), round((float)$o['consultant_total'], 2)];
    }
    return $out;
};
$linesOf = static function () use ($pdo, $woId): array {
    $st = $pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :wo ORDER BY item_code, id');
    $st->execute([':wo' => $woId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$fields = ['street_layer', 'soil_type', 'lv_cables', 'mv_cables', 'length_m', 'protected_width', 'use_paver', 'tile_width', 'tile_type', 'notes'];
$sameRow = static function (array $t, array $n): bool {
    return (string)$t['street_layer'] === (string)$n['street_layer'] && (string)$t['soil_type'] === (string)$n['soil_type']
        && (int)$t['lv_cables'] === (int)$n['lv_cables'] && (int)$t['mv_cables'] === (int)$n['mv_cables']
        && abs((float)$t['length_m'] - (float)$n['length_m']) < 0.005 && abs((float)$t['protected_width'] - (float)$n['protected_width']) < 0.005
        && (int)$t['use_paver'] === (int)$n['use_paver'] && abs((float)$t['tile_width'] - (float)$n['tile_width']) < 0.005
        && (string)$t['tile_type'] === (string)$n['tile_type'] && trim((string)$t['notes']) === trim((string)$n['notes']);
};

$res = ['updated' => [], 'added' => [], 'engine' => null, 'rules' => [], 'rules_present' => []];
$changed = 0;
$before = [];
$after = [];
$linesBefore = [];
$linesAfter = [];
$rowsBefore = [];
$rowsAfter = [];
$state = 'already';
$pdo->beginTransaction();
try {
    $before = $totalsAll();
    // pre-gate (batch 27b, review L-3): #46 is the state 082 was written for (5,292.80 / 338.56) or already its target
    if (($before[$woId] ?? null) !== M082_BEFORE && ($before[$woId] ?? null) !== M082_TARGET) {
        throw new RuntimeException("#{$woId} = " . json_encode($before[$woId] ?? null) . ' is neither ' . json_encode(M082_BEFORE) . ' (before 082) nor '
            . json_encode(M082_TARGET) . ' (after it): its rows / lines changed since — 082 refuses. Nothing written.');
    }
    $linesBefore = $linesOf();
    $rowsBefore = $engine->listTrenchRows($woId);

    // ---- 0. refusals on the trench rows (inside the transaction: the rows are read once)
    $edited = $engine->userEditedFields($woId);
    if ($engine->detailedSegmentCount($woId) > 0) {
        throw new RuntimeException("#{$woId} has detailed drawing segments / owner rows — not a sketch-row order. Nothing written.");
    }
    $bySurf = [];
    foreach ($rowsBefore as $t) {
        $tid = (int)$t['id'];
        $s = $surfaceOf($t);
        $tag = preg_match('/\[sketch:doc(\d+)#\d+:[A-Z]+\]/', (string)$t['notes'], $tm) === 1 ? (int)$tm[1] : 0;
        if (!TrenchCalcEngine::isAutoExtracted($t) || isset($edited[$tid]) || !isset($readBySurf[$s]) || isset($bySurf[$s]) || ($tag !== 0 && $tag !== M082_DOC_ID)
            || !empty($t['calc_excluded'])) {
            throw new RuntimeException("#{$woId} trench row {$tid} ({$s}) is not a sketch row of doc #" . M082_DOC_ID . ' the engine may rewrite (a person\'s row / edit, a second row of a surface, another document, excluded). Nothing written.');
        }
        $bySurf[$s] = $t;
    }
    if (!isset($bySurf['AS'])) {
        throw new RuntimeException("#{$woId} has no asphalt sketch row to split. Nothing written.");
    }

    // ---- 1. the rows as the engine reads them with the drawing table (updated in place / added)
    foreach ($readBySurf as $s => $rr) {
        $new = array_intersect_key($rr, array_flip($fields));
        $new['notes'] = Helpers::strSub(trim((string)$rr['notes']) . ' ' . $rr['_tag'], 0, 300);
        if (isset($bySurf[$s])) {
            $t = $bySurf[$s];
            if ($sameRow($t, $new)) {
                continue;
            }
            $engine->updateTrenchRow($woId, (int)$t['id'], $new);
            $audit->log($woId, 'data.trench_row_reread', $adminId, 'admin', array_intersect_key($t, array_flip(array_merge(['id'], $fields))),
                ['row_id' => (int)$t['id'], 'migration' => M082] + array_diff_key($new, ['notes' => true]), M082_REASON);
            $res['updated'][] = ['id' => (int)$t['id'], 'surf' => $s, 'from' => (float)$t['length_m'], 'to' => (float)$new['length_m']];
        } else {
            $id = $engine->addTrenchRow($woId, $new);
            $audit->log($woId, 'data.trench_row_added', $adminId, 'admin', null, ['row_id' => $id, 'migration' => M082] + array_diff_key($new, ['notes' => true]), M082_REASON);
            $res['added'][] = ['id' => $id, 'surf' => $s, 'len' => (float)$new['length_m']];
        }
        $changed++;
    }

    // ---- 2. the engine from the rows (only when a row changed): changed lines archived by the engine, never deleted
    if ($changed > 0) {
        $sync = $engine->calculateAndSyncBoq($woId, $adminId, M082);
        $res['engine'] = ['generated' => (int)($sync['generated'] ?? 0), 'archived' => count((array)($sync['archived'] ?? []))];
        $boqRepo->recalculateTotals($woId);
        (new RulesEngine($pdo))->evaluate($woId);
    }

    // ---- B. the rules of the guide (062 pattern: a rule ID with another title = refused)
    $hasDecided = (bool)$pdo->query("SHOW COLUMNS FROM rules LIKE 'decided_by'")->fetchColumn()
        && (bool)$pdo->query("SHOW COLUMNS FROM rules LIKE 'decided_ref'")->fetchColumn();
    $cur = $pdo->prepare('SELECT title FROM rules WHERE rule_id = :id FOR UPDATE');
    $insR = $pdo->prepare("INSERT INTO rules (rule_id, aliases, kind, title, inputs_json, formula, scope_json, severity, confidence_tier, tolerance, source_ref, current_version, effective_from, fix_actions_json, is_active)
        VALUES (:id, :al, :kind, :t, '[]', :f, :scope, :sev, :tier, NULL, :src, 1, CURDATE(), '[]', 1)");
    $insV = $pdo->prepare('INSERT IGNORE INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note) VALUES (:id, 1, :f, NULL, :sev, :src, :note)');
    $setBy = $hasDecided ? $pdo->prepare('UPDATE rules SET decided_by = :by, decided_ref = :ref WHERE rule_id = :id') : null;
    foreach (M082_RULES as $rid => $note) {
        $d = RuleRegistry::canonicalDefinition($rid);
        if ($d === null) {
            throw new RuntimeException("RuleRegistry has no {$rid} — the engine code of this branch is not deployed. Nothing written.");
        }
        $cur->execute([':id' => $rid]);
        $title = $cur->fetchColumn();
        if ($title !== false) {
            if (trim((string)$title) !== trim((string)$d['title'])) {
                throw new RuntimeException("rule ID collision — {$rid} exists with another title «{$title}». Nothing written.");
            }
            $res['rules_present'][] = $rid;
            continue;
        }
        $src = Helpers::strSub((string)$d['source_ref'], 0, 255);
        $insR->execute([':id' => $rid, ':al' => $d['aliases'], ':kind' => $d['kind'], ':t' => $d['title'], ':f' => $d['formula'],
            ':scope' => json_encode(['contracts' => ['2021', '2026'], 'wo_types' => ['*']], JSON_UNESCAPED_UNICODE),
            ':sev' => $d['severity'], ':tier' => $d['tier'], ':src' => $src]);
        $insV->execute([':id' => $rid, ':f' => $d['formula'], ':sev' => $d['severity'], ':src' => $src, ':note' => $note]);
        if ($setBy !== null) {
            $by = RuleRegistry::decidedBy($rid);
            $setBy->execute([':by' => $by['decided_by'], ':ref' => Helpers::strSub(trim(($by['date'] !== '' ? $by['date'] . ' — ' : '') . $by['citation']), 0, 255) ?: null, ':id' => $rid]);
        }
        $res['rules'][] = $rid;
        $changed++;
    }

    // ---- gates
    $after = $totalsAll();
    $linesAfter = $linesOf();
    $rowsAfter = $engine->listTrenchRows($woId);
    $lineSum = [0.0, 0.0];
    foreach ($linesAfter as $b) {
        if (!CalculationEngine::isExcludedFromTotal($b)) {
            $lineSum[0] += (float)$b['contractor_line_total'];
            $lineSum[1] += (float)$b['consultant_line_total'];
        }
    }
    $lineSum = [round($lineSum[0], 2), round($lineSum[1], 2)];
    $gateFail = [];
    if ($after[$woId] !== M082_TARGET) {
        $gateFail[] = "#{$woId} = " . json_encode($after[$woId]) . ' ≠ ' . json_encode(M082_TARGET);
    }
    if ($lineSum !== $after[$woId]) {
        $gateFail[] = "#{$woId} line sum " . json_encode($lineSum) . ' ≠ header ' . json_encode($after[$woId]);
    }
    foreach ($after as $id => $tt) {
        if ($id !== $woId && ($before[$id] ?? null) !== $tt) {
            $gateFail[] = "#{$id} moved: " . json_encode($before[$id] ?? null) . ' → ' . json_encode($tt);
        }
    }
    if ($gateFail !== []) {
        throw new DomainException(implode(' ; ', $gateFail));
    }
    if ($changed > 0) {
        $state = 'before';
        $audit->log($woId, M082_EVENT, $adminId, 'admin', ['totals' => $before[$woId]],
            ['totals' => $after[$woId], 'trench_updated' => $res['updated'], 'trench_added' => $res['added'], 'engine' => $res['engine'],
             'rules_registered' => $res['rules'], 'table' => $cells, 'pdf_sha256' => $sha],
            'migration 082 (الدفعة 27): ' . M082_REASON . ' + تسجيل V-60 / V-61 / S-14 (دليل المالك v2)');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 082 GATE FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(4);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 082 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);

// ---------------------------------------------------------------------------------------------------------------- report
$n2 = static fn(float $v): string => number_format($v, 2, '.', ',');
$nq = static fn(float $v): string => rtrim(rtrim(number_format($v, 3, '.', ','), '0'), '.');
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration082', $dbName, $dryRun);
if ($state === 'before' || !is_file($reportFile)) {
    $sumBy = static function (array $lines): array {
        $o = [];
        foreach ($lines as $b) {
            if (CalculationEngine::isExcludedFromTotal($b)) {
                continue;
            }
            $c = (string)$b['item_code'];
            $o[$c] ??= ['q' => 0.0, 'c' => 0.0, 's' => 0.0, 'd' => (string)$b['description']];
            $o[$c]['q'] += (float)$b['quantity'];
            $o[$c]['c'] += (float)$b['contractor_line_total'];
            $o[$c]['s'] += (float)$b['consultant_line_total'];
        }
        ksort($o);
        return $o;
    };
    $lb = $sumBy($linesBefore);
    $la = $sumBy($linesAfter);
    $L = ['# Migration 082 — الدفعة 27: دليل المالك v2 (أمر #46 تقسيم السطح + تسجيل V-60 / V-61 / S-14)', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " ({$seconds}s)",
        '- المصدر: المستند #' . M082_DOC_ID . ' «' . (string)$doc['original_name'] . '» ص' . (int)($lengthTable['page'] ?? 1) . ' (SHA-256 `' . $sha . '`)، صف «حفرية» في جدول المخطط: '
            . 'أسفلت ' . $nq(M082_TABLE['cells']['AS']) . ' + صبة ' . $nq(M082_TABLE['cells']['CONC']) . ' = ' . $nq(M082_TABLE['dug']) . ' م، وسحب ' . $nq(M082_TABLE['cp']) . ' م (CP، مش حفر).',
        '- القاعدة: دليل المالك v2 ص3 «ضوابط تدقيق ميدانية» 1 (docs/drawing_symbols_guide_v2_2026-12-10.md:77) — مجموع الجدول = مجموع العلامات (3.5AS + 31.0AS + 0.5AS = 35) ⇒ تقسيم سطح.',
        '- الحالة: ' . ($state === 'before' ? 'اتغيّر ' . $changed : 'متطبقة من قبل (مفيش تغيير)'), '',
        '## صفوف الحفر', '', '| الصف | السطح | قبل | بعد |', '|---|---|---|---|'];
    foreach ($res['updated'] as $u) {
        $L[] = "| #{$u['id']} | {$u['surf']} | " . $nq($u['from']) . ' م (الملاحظة القديمة) | ' . $nq($u['to']) . ' م + ملاحظة التقسيم |';
    }
    foreach ($res['added'] as $a) {
        $L[] = "| #{$a['id']} (جديد) | {$a['surf']} | — | " . $nq($a['len']) . ' م |';
    }
    $L[] = '';
    $L[] = '## سطور المقايسة (قبل ← بعد)';
    $L[] = '';
    $L[] = '| البند | الوصف | الكمية قبل | الكمية بعد | المقاول قبل | المقاول بعد | الاستشاري قبل | الاستشاري بعد |';
    $L[] = '|---|---|---|---|---|---|---|---|';
    foreach (array_unique(array_merge(array_keys($lb), array_keys($la))) as $c) {
        $x = $lb[$c] ?? null;
        $y = $la[$c] ?? null;
        $L[] = "| {$c} | " . Helpers::strSub((string)(($y ?? $x)['d']), 0, 60) . ' | ' . ($x ? $nq($x['q']) : '—') . ' | ' . ($y ? $nq($y['q']) : '—') . ' | '
            . ($x ? $n2($x['c']) : '—') . ' | ' . ($y ? $n2($y['c']) : '—') . ' | ' . ($x ? $n2($x['s']) : '—') . ' | ' . ($y ? $n2($y['s']) : '—') . ' |';
    }
    $L[] = '| **الإجمالي** | | | | **' . $n2($before[$woId][0] ?? 0) . '** | **' . $n2($after[$woId][0] ?? 0) . '** | **' . $n2($before[$woId][1] ?? 0) . '** | **' . $n2($after[$woId][1] ?? 0) . '** |';
    $L[] = '';
    $L[] = '- الفرق: المقاول ' . $n2(($after[$woId][0] ?? 0) - ($before[$woId][0] ?? 0)) . ' / الاستشاري ' . $n2(($after[$woId][1] ?? 0) - ($before[$woId][1] ?? 0)) . '. باقي الأوامر: إجمالياتها زي ما هي (بوابة).';
    $L[] = '- المحرك: ' . ($res['engine'] === null ? 'ما اشتغلش (الصفوف زي ما هي)' : 'اتولّد ' . $res['engine']['generated'] . '، واتأرشف ' . $res['engine']['archived'] . ' سطر (wo_boq_items_archive، مش اتمسح)');
    $L[] = '';
    $L[] = '## القواعد';
    $L[] = '';
    foreach (array_keys(M082_RULES) as $rid) {
        $L[] = "- {$rid}: " . (in_array($rid, $res['rules'], true) ? 'اتسجلت v1' : 'موجودة من قبل بنفس العنوان') . ' — ' . (RuleRegistry::canonicalDefinition($rid)['title'] ?? '');
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 082 on DB={$dbName}: state={$state} changed={$changed} changed_orders=" . (count($res['updated']) + count($res['added']) > 0 ? 1 : 0)
    . ' trench_updated=' . count($res['updated']) . ' trench_added=' . count($res['added']) . ' engine=' . ($res['engine'] === null ? 'no' : 'yes')
    . ' rule_registered=' . count($res['rules']) . ' (' . implode(', ', $res['rules']) . ') present=' . ($res['rules_present'] === [] ? 'none' : implode(',', $res['rules_present']))
    . ' total_before=' . number_format($before[$woId][0] ?? 0, 2, '.', '') . ' total_after=' . number_format($after[$woId][0] ?? 0, 2, '.', '')
    . ' consultant_before=' . number_format($before[$woId][1] ?? 0, 2, '.', '') . ' consultant_after=' . number_format($after[$woId][1] ?? 0, 2, '.', '') . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
