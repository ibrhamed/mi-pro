<?php
declare(strict_types=1);

/**
 * MI PRO Migration 072 — Phase 1 (engine): the orders whose lines came from the readers / inferences fixed in this batch
 * are derived again by the fixed engine (fix the engine, never the order). Owner decisions 2026-12-10:
 *
 *  D1  #173: the drawing's own table «حفرية X م» governs the asphalt length (2,638.5 — the labels summed 3,639 with the
 *      «999.0AS» artifact); «15.5M» is the road width, never a 5 m protected width (OcrService width regex) — so R-07
 *      16,739.4 m² had no source.
 *  D2  an «L.T-» drawing on an order with the OLAP job = LV (the LV 1–3 family, one item and one 0.40 m width for 1–3);
 *      #16 = 2 MV cables (owner BOQ: 301010214 ×1518); never a default «1 MV cable»; the crossing labels «NXmP» are
 *      pipes, never cables (OcrService::suggestTrenchRows / sketchItems). No source for the cables = 0 cables: the row
 *      stays, counts in nothing and asks the site (#173, #22696).
 *  D3  S-01 on #16 / #173: the quantity is the engine's material card (UDS planned / warehouse issued) — #173
 *      terminations 32 → 5.
 *  D4  a lab / VLF line added earlier with no lab certificate on the active attachments stays on the order but out of
 *      the totals: wo_boq_items.excluded_from_total = «مضافة سابقاً بدون شهادة» (column added here; «+» on panel 13a
 *      counts it again). A line with a certificate keeps the certificate quantity (none on the orders of this run).
 *  D5  the active attachments only (OcrService::listByOrder): a line whose source document was deleted is listed
 *      «مصدرها محذوف» in the report only.
 *  §3a the inference paths with no direct proof are suggestions only (SmartSuggestionEngine SO_*): a line auto-prepare
 *      staged from one of them, with no stageable card left, is archived (no source).
 *
 * Steps per order (every non-deleted order with sketch-extracted trench rows or auto-prepare lines; never #74 (not
 * decided — the report shows what the engine would give) nor #172 (detailed drawing segments, gated money)):
 *  1. each sketch trench row is read again from its sketch (OcrService::trenchRowsFromOcr, newest active sketch with
 *     rows, the tagged one when tagged): cables / length / protected width / layer follow the fixed reader, the stored
 *     soil stays (066). A changed row is archived (RowArchive, migration '072') and written again; a row a person
 *     edited (TrenchCalcEngine::userEditedFields) is left and listed.
 *  2. TrenchCalcEngine::calculateAndSyncBoq(…, '072'): the trench-generated lines follow (archived, never deleted;
 *     reviewed / manual lines kept by the engine and listed).
 *  3. the auto-prepare lines («استنتاج تلقائي من المرفقات»): lab / VLF → step D4; S-01 material lines → the material
 *     card's quantity (D3); others → kept when a stageable card gives the same quantity, else archived.
 *  4. totals recalculated, rules evaluated.
 * Refused (nothing written) when such an order is approved / has a version / a certificate or collection, or a touched
 * line is approved_locked. Gates: #172 = 1,151,528.74 / 77,084.86 and #4 = 4,573,114.02 unchanged, every order outside
 * the set unchanged — else everything is rolled back.
 *
 * Idempotent (a second run finds every row / line as the engine gives it: changed=0; audit data.migration_072 once per
 * apply that changed something). --dry-run applies, measures and rolls back (the DDL is only listed: without the column
 * the D4 exclusion is measured, not written). Writes docs/reports/migration072_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/072_phase1_engine_rederive.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\ExcelParserService;
use MiPro\OcrService;
use MiPro\RowArchive;
use MiPro\RulesEngine;
use MiPro\SapRepository;
use MiPro\SmartSuggestionEngine;
use MiPro\TrenchCalcEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M072_SKIP_ORDERS = [74 => 'مش متقرر (قرار المالك) — التقرير بيوري المحرك هيدي إيه بس', 172 => 'مقاطع رسم مفصّلة + فلوس مقفولة (البوابة)'];
/** Decision D2: the cable count a source gives (order id => [voltage, cables, source]). */
const M072_CABLES = [16 => ['MV', 2, 'قرار D2 (2026-12-10): مقايسة المالك لأمر 16 = 301010214 كابلين متوسط ×1518']];
const M072_GATES = [172 => [1151528.74, 77084.86], 4 => [4573114.02, null]];
const M072_SMART_PREFIX = 'استنتاج تلقائي من المرفقات';
const M072_S01_REF = 'ربط رسمي من كشف المواد';
const M072_LAB_PREFIXES = ['307'];
const M072_VLF_CODES = ['311000016', '311000018'];
const M072_REASON_ROW = 'Phase 1 (D1/D2): صف الكروكي اتقرا تاني بالقارئ المصلّح — الصف القديم اتأرشف، مش اتمسح';
const M072_REASON_S01 = 'Phase 1 (D3): كمية S-01 من كارت المواد (UDS الفعلية / بيان المستودع) — السطر القديم اتأرشف';
const M072_REASON_NOSRC = 'Phase 1 (§3a): السطر اتجهّز من استنتاج مالوش إثبات مباشر وبقى اقتراح بس — مالوش مصدر؛ اتأرشف، مش اتمسح';
const M072_REASON_QTY = 'Phase 1: الكارت بيدي كمية تانية — السطر القديم اتأرشف';

foreach (['work_orders', 'wo_boq_items', 'wo_boq_items_archive', 'wo_trench_rows', 'wo_trench_rows_archive', 'wo_ocr_results', 'wo_documents', 'audit_events', 'wo_versions', 'wo_financial_lifecycle', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

// --- DDL (D4): the exclusion column. Outside the transaction (MySQL commits DDL); a dry-run only lists it (045 pattern)
$col = CalculationEngine::EXCLUDED_COLUMN;
$hasCol = (bool)$pdo->query("SHOW COLUMNS FROM wo_boq_items LIKE '{$col}'")->fetch();
$ddl = [];
if (!$hasCol) {
    $ddl[] = "ALTER TABLE wo_boq_items ADD COLUMN {$col} VARCHAR(160) NULL DEFAULT NULL AFTER notes";
    if (!$dryRun) {
        $pdo->exec($ddl[0]);
        $hasCol = true;
    }
}

$totalsAll = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $out[(int)$o['id']] = [round((float)$o['contractor_total'], 2), round((float)$o['consultant_total'], 2)];
    }
    return $out;
};
$linesOf = static function (int $woId) use ($pdo): array {
    $st = $pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :wo ORDER BY id');
    $st->execute([':wo' => $woId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$isLabVlf = static fn(string $code): bool => in_array($code, M072_VLF_CODES, true) || array_filter(M072_LAB_PREFIXES, static fn(string $p): bool => str_starts_with($code, $p)) !== [];
$surfaceOf = static fn(array $row): string => preg_match('/\((AS|NG|T|I|CONC)\)/', (string)($row['notes'] ?? ''), $m) === 1 ? $m[1] : '';
$tagOf = static fn(array $row): string => preg_match('/\[sketch:doc\d+#\d+:[A-Z]+\]/', (string)($row['notes'] ?? ''), $m) === 1 ? $m[0] : '';
$docOfTag = static fn(string $tag): int => preg_match('/doc(\d+)#/', $tag, $m) === 1 ? (int)$m[1] : 0;

$r = ['orders' => [], 'rows' => [], 'rows_left' => [], 'lines' => [], 'flags' => [], 'kept_human' => [], 'refused' => [], 'deleted_src' => [], 'missing' => [], 'skip' => [], 'p74' => null, 'trench' => []];
$audit = new AuditLogger($pdo);
$catalog = new CatalogRepository($pdo);
$boqRepo = new BoqRepository($pdo);
$trench = new TrenchCalcEngine($pdo, $catalog, $boqRepo);
$ocr = new OcrService($pdo);
$excel = new ExcelParserService($pdo, $catalog, $boqRepo);
$sap = new SapRepository($pdo);
$engine = new SmartSuggestionEngine($pdo, $catalog, $boqRepo, $audit);
$changedOrders = [];
$flagSums = []; // dry-run without the column: the D4 sums measured, not written

$pdo->beginTransaction();
try {
    (new RowArchive($pdo))->requireReady('wo_boq_items');
    (new RowArchive($pdo))->requireReady('wo_trench_rows');
    $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
    if ($ownerId <= 0) {
        throw new RuntimeException('no admin (owner) account.');
    }
    $totalsBefore = $totalsAll();

    // --- the set: orders with sketch-extracted trench rows or auto-prepare lines
    $set = [];
    $st = $pdo->prepare("SELECT DISTINCT t.work_order_id FROM wo_trench_rows t JOIN work_orders w ON w.id = t.work_order_id AND w.deleted_at IS NULL
        WHERE t.notes LIKE :p");
    $st->execute([':p' => TrenchCalcEngine::AUTO_NOTE_PREFIX . '%']);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $set[(int)$id] = true;
    }
    $st = $pdo->prepare("SELECT DISTINCT b.work_order_id FROM wo_boq_items b JOIN work_orders w ON w.id = b.work_order_id AND w.deleted_at IS NULL
        WHERE b.source_ref LIKE :p");
    $st->execute([':p' => M072_SMART_PREFIX . '%']);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $set[(int)$id] = true;
    }
    ksort($set);
    foreach (M072_SKIP_ORDERS as $sid => $why) {
        if (isset($set[$sid])) {
            unset($set[$sid]);
            $r['skip'][] = "#{$sid}: {$why}";
        }
    }

    // --- refusal (locked orders / approved_locked lines)
    $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
        + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");
    $orders = [];
    foreach (array_keys($set) as $woId) {
        $o = $pdo->query('SELECT * FROM work_orders WHERE id = ' . (int)$woId)->fetch(PDO::FETCH_ASSOC);
        $orders[$woId] = $o;
        $lk->execute([':a' => $woId, ':b' => $woId]);
        if ((string)$o['status'] === 'approved' || (int)$lk->fetchColumn() > 0) {
            $r['refused'][] = "الأمر {$woId} ({$o['wo_number']}) معتمد / بنسخة / بشهادة (مقفول)";
        }
        foreach ($linesOf($woId) as $b) {
            if ((string)$b['verification_state'] === 'approved_locked') {
                $r['refused'][] = "الأمر {$woId} سطر #{$b['id']} ({$b['item_code']}) approved_locked";
            }
        }
    }
    if ($r['refused'] !== []) {
        throw new RuntimeException('refused, nothing written: ' . implode(' | ', $r['refused']));
    }

    $rules = new RulesEngine($pdo);
    foreach ($orders as $woId => $order) {
        $woType = (string)($order['wo_type'] ?? '');
        $before = $linesOf($woId);
        $byIdBefore = array_column($before, null, 'id');
        $touched = false;
        $ocrRows = $ocr->listByOrder($woId); // D5: active attachments only

        // ---- 1. the sketch trench rows read again
        $edited = $trench->userEditedFields($woId);
        $autoRows = array_values(array_filter($trench->listTrenchRows($woId), static fn(array $t): bool => TrenchCalcEngine::isAutoExtracted($t) && empty($t['calc_excluded'])));
        if ($autoRows !== []) {
            [$cVolt, $cCount, $cSrc] = M072_CABLES[$woId] ?? [null, 0, ''];
            $read = null;
            $readDoc = 0;
            $taggedDoc = $docOfTag($tagOf($autoRows[0]));
            foreach ($ocrRows as $oRow) {
                if ($taggedDoc > 0 && (int)$oRow['document_id'] !== $taggedDoc) {
                    continue;
                }
                $res = OcrService::trenchRowsFromOcr($oRow, $woType, $cVolt === null ? 0 : $cCount);
                if ($cVolt !== null && $res['voltage'] === null) { // a source gave the voltage the drawing name does not state
                    $res = OcrService::suggestTrenchRows(OcrService::sketchItems(strtr((string)$oRow['extracted_text'], ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'])), $cVolt, $cCount, OcrService::sketchTable((string)$oRow['extracted_text'])['dug'], $cSrc)
                        + ['voltage' => $cVolt, 'voltage_evidence' => $cSrc, 'table_asphalt' => OcrService::sketchTable((string)$oRow['extracted_text'])['dug']];
                }
                if ($res['rows'] !== []) {
                    $read = $res;
                    $readDoc = (int)$oRow['document_id'];
                    break;
                }
            }
            if ($taggedDoc > 0 && $read === null) {
                $r['deleted_src'][] = "#{$woId}: صفوف الكروكي من المستند {$taggedDoc} — مصدرها محذوف (تقرير بس، الصفوف زي ما هي)";
            }
            if ($read !== null) {
                if ($cVolt !== null) { // the source's count governs (D2: #16 = 2 MV cables by the owner BOQ)
                    $read['lv'] = $cVolt === 'LV' ? $cCount : 0;
                    $read['mv'] = $cVolt === 'MV' ? $cCount : 0;
                }
                $readBySurf = [];
                foreach ($read['rows'] as $rr) {
                    $readBySurf[$surfaceOf($rr)] ??= $rr;
                }
                $r['trench'][$woId] = ['doc' => $readDoc, 'voltage' => $read['voltage'], 'evidence' => $read['voltage_evidence'], 'table' => $read['table_asphalt']];
                $usedSurf = [];
                foreach ($autoRows as $t) {
                    $tid = (int)$t['id'];
                    if (isset($edited[$tid])) {
                        $r['rows_left'][] = "#{$woId} صف {$tid}: اتعدّل بشرياً (" . implode('، ', array_keys($edited[$tid])) . ') — زي ما هو';
                        continue;
                    }
                    $surf = $surfaceOf($t);
                    $src = ($surf !== '' && !isset($usedSurf[$surf])) ? ($readBySurf[$surf] ?? null) : null;
                    $usedSurf[$surf] = true;
                    $new = [
                        'street_layer'    => $src['street_layer'] ?? (string)$t['street_layer'],
                        'soil_type'       => (string)$t['soil_type'], // the stored soil stays (066)
                        'lv_cables'       => (int)$read['lv'],
                        'mv_cables'       => (int)$read['mv'],
                        'length_m'        => $src !== null ? (float)$src['length_m'] : (float)$t['length_m'],
                        'protected_width' => $src !== null ? (float)$src['protected_width'] : (float)$t['protected_width'],
                        'use_paver'       => $src !== null ? (int)$src['use_paver'] : (int)$t['use_paver'],
                        'tile_width'      => $src !== null ? (float)$src['tile_width'] : (float)$t['tile_width'],
                        'tile_type'       => $src !== null ? (string)$src['tile_type'] : (string)$t['tile_type'],
                        'notes'           => trim(($src !== null ? (string)$src['notes']
                            : TrenchCalcEngine::AUTO_NOTE_PREFIX . " ({$surf}) — " . $read['cable_note'] . ' — يرجى المراجعة البشرية (السطح مش في القراءة الحالية: الطول المخزّن)')
                            . ' ' . $tagOf($t)),
                    ];
                    $same = (string)$t['street_layer'] === $new['street_layer'] && (int)$t['lv_cables'] === $new['lv_cables'] && (int)$t['mv_cables'] === $new['mv_cables']
                        && abs((float)$t['length_m'] - $new['length_m']) < 0.005 && abs((float)$t['protected_width'] - $new['protected_width']) < 0.005
                        && (int)$t['use_paver'] === $new['use_paver'] && trim((string)$t['notes']) === $new['notes'];
                    if ($same) {
                        continue;
                    }
                    $arch = $trench->archiveTrenchRow($woId, $tid, M072_REASON_ROW, null, '072');
                    if ($arch === null) {
                        throw new RuntimeException("order {$woId} trench row {$tid} was not archived.");
                    }
                    $newId = $trench->addTrenchRow($woId, $new);
                    $audit->log($woId, 'data.row_archived', $ownerId, 'admin',
                        array_intersect_key($t, array_flip(['id', 'street_layer', 'soil_type', 'lv_cables', 'mv_cables', 'length_m', 'protected_width', 'use_paver'])),
                        ['table' => 'wo_trench_rows', 'archived_to' => RowArchive::archiveTableOf('wo_trench_rows'), 'original_id' => $tid, 'migration' => '072', 'new_row' => $newId], M072_REASON_ROW);
                    $r['rows'][] = ['order' => $woId, 'old' => $tid, 'new' => $newId, 'surf' => $surf,
                        'b' => sprintf('%s · LV %d / MV %d · %s م · مصان %s', $t['street_layer'], $t['lv_cables'], $t['mv_cables'], rtrim(rtrim((string)$t['length_m'], '0'), '.'), (float)$t['protected_width']),
                        'a' => sprintf('%s · LV %d / MV %d · %s م · مصان %s', $new['street_layer'], $new['lv_cables'], $new['mv_cables'], rtrim(rtrim(number_format($new['length_m'], 2, '.', ''), '0'), '.'), $new['protected_width']),
                        'src' => "المستند {$readDoc} — " . ($read['voltage_evidence'] !== '' ? $read['voltage_evidence'] : 'الجهد مش مقروء') . ($read['table_asphalt'] !== null && $surf === 'AS' ? " — جدول «حفرية {$read['table_asphalt']}م»" : '')];
                    $touched = true;
                }
            }
            // ---- 2. the trench-generated lines follow the rows (reviewed / manual lines kept by the engine)
            // (the kept lines are listed from the order's lines below)
            $trench->calculateAndSyncBoq($woId, $ownerId, '072');
        }

        // ---- 3. the auto-prepare lines
        $now = $linesOf($woId);
        $smart = array_values(array_filter($now, static fn(array $b): bool => str_starts_with((string)$b['source_ref'], M072_SMART_PREFIX) && (string)$b['verification_state'] === 'auto_extracted'));
        if ($smart !== []) {
            $smartIds = array_flip(array_map('intval', array_column($smart, 'id')));
            $others = array_values(array_filter($boqRepo->listByOrder($woId), static fn(array $b): bool => !isset($smartIds[(int)$b['id']])));
            $cards = $engine->buildSuggestions($order, $others, $excel->listMaterials($woId), $sap->listByWoNumber((string)$order['wo_number']),
                TrenchCalcEngine::calcRows($trench->listTrenchRows($woId)), $ocrRows);
            $cardBy = [];
            foreach ($cards as $c) {
                $cardBy[(string)$c['item_code']] ??= $c;
            }
            $stageable = array_column(\MiPro\BoqPreparationService::stageable($cards), null, 'item_code');
            $labCert = [];
            foreach ($ocrRows as $oRow) {
                foreach ((json_decode((string)($oRow['extracted_items_json'] ?? '[]'), true) ?: []) as $it) {
                    if (preg_match('/^LAB_CERT:\s*(3070\d{5})=(\d+)/', (string)($it['context'] ?? ''), $lm) === 1) {
                        $labCert[$lm[1]] = (float)$lm[2];
                    }
                }
            }
            foreach ($smart as $b) {
                $code = (string)$b['item_code'];
                $bid = (int)$b['id'];
                if ($isLabVlf($code)) {
                    if (isset($labCert[$code])) {
                        $r['lines'][] = ['order' => $woId, 'id' => $bid, 'code' => $code, 'b' => (float)$b['quantity'], 'a' => (float)$b['quantity'], 'c' => 0.0, 'why' => 'شهادة مختبر على الأمر: ' . $labCert[$code] . ' — زي ما هو (D4)', 'src' => 'LAB_CERT'];
                        continue;
                    }
                    if (trim((string)($b[$col] ?? '')) === CalculationEngine::EXCLUDED_NO_CERTIFICATE) {
                        continue;
                    }
                    if ($hasCol) {
                        $pdo->prepare("UPDATE wo_boq_items SET {$col} = :r, updated_at = updated_at WHERE id = :id")->execute([':r' => CalculationEngine::EXCLUDED_NO_CERTIFICATE, ':id' => $bid]);
                    } else {
                        $flagSums[$woId][0] = round(($flagSums[$woId][0] ?? 0.0) + (float)$b['contractor_line_total'], 2);
                        $flagSums[$woId][1] = round(($flagSums[$woId][1] ?? 0.0) + (float)$b['consultant_line_total'], 2);
                    }
                    $r['flags'][] = ['order' => $woId, 'id' => $bid, 'code' => $code, 'qty' => (float)$b['quantity'], 'c' => (float)$b['contractor_line_total'], 's' => (float)$b['consultant_line_total']];
                    $touched = true;
                    continue;
                }
                $card = $cardBy[$code] ?? null;
                $cardIsS01 = $card !== null && (string)($card['source_id'] ?? '') === 'S-01' && (float)$card['quantity'] > 0;
                // D3: an S-01 material line — by its reference, or the line this migration wrote from the card (its category
                // can be another one, e.g. an unconfirmed material link): the card's quantity governs, any tier
                $isS01 = str_contains((string)$b['source_ref'], M072_S01_REF)
                    || ($cardIsS01 && str_contains((string)$b['source_ref'], (string)$card['category']));
                $useCard = $isS01
                    ? ($card !== null && (string)($card['source_id'] ?? '') === 'S-01' && (float)$card['quantity'] > 0 ? $card : null)
                    : ($stageable[$code] ?? null);
                if ($useCard !== null && abs((float)$useCard['quantity'] - (float)$b['quantity']) < 0.0005) {
                    continue; // the engine gives the same line
                }
                $why = $useCard === null ? M072_REASON_NOSRC : ($isS01 ? M072_REASON_S01 : M072_REASON_QTY);
                $row = $boqRepo->archiveItem($woId, $bid, $why, $ownerId, '072');
                if ($row === null) {
                    throw new RuntimeException("order {$woId} line #{$bid} was not archived.");
                }
                $audit->log($woId, 'data.row_archived', $ownerId, 'admin',
                    array_intersect_key($row, array_flip(['id', 'item_code', 'description', 'unit', 'quantity', 'contractor_unit_price', 'consultant_unit_price', 'contractor_line_total', 'consultant_line_total', 'source', 'source_ref'])),
                    ['table' => 'wo_boq_items', 'archived_to' => RowArchive::archiveTableOf('wo_boq_items'), 'original_id' => $bid, 'migration' => '072'], $why);
                $newQty = 0.0;
                if ($useCard !== null) {
                    $engine->applySuggestions($order, [$useCard], null, $ownerId, 'admin', null, 'auto_extracted');
                    $newQty = (float)$useCard['quantity'];
                }
                $r['lines'][] = ['order' => $woId, 'id' => $bid, 'code' => $code, 'b' => (float)$b['quantity'], 'a' => $newQty, 'c' => (float)$row['contractor_line_total'], 'why' => $why,
                    'src' => $useCard !== null ? mb_substr((string)$useCard['reason'], 0, 140) : (isset($cardBy[$code]) ? 'كارت اقتراح بس: ' . mb_substr((string)($cardBy[$code]['suggest_only_why'] ?? $cardBy[$code]['reason']), 0, 120) : 'مفيش كارت')];
                $touched = true;
            }
        }

        // ---- 4. totals + rules
        $boqRepo->recalculateTotals($woId);
        $after = $linesOf($woId);
        $diff = [];
        $agg = static function (array $lines) use ($col): array {
            $o = [];
            foreach ($lines as $l) {
                $k = (string)$l['item_code'];
                $o[$k] ??= ['q' => 0.0, 'c' => 0.0, 's' => 0.0, 'x' => false];
                $o[$k]['q'] = round($o[$k]['q'] + (float)$l['quantity'], 3);
                $o[$k]['c'] = round($o[$k]['c'] + (float)$l['contractor_line_total'], 2);
                $o[$k]['s'] = round($o[$k]['s'] + (float)$l['consultant_line_total'], 2);
                $o[$k]['x'] = $o[$k]['x'] || trim((string)($l[$col] ?? '')) !== '';
            }
            return $o;
        };
        $aB = $agg($before);
        $aA = $agg($after);
        foreach (array_unique(array_merge(array_keys($aB), array_keys($aA))) as $k) {
            $x = $aB[$k] ?? ['q' => 0.0, 'c' => 0.0, 's' => 0.0, 'x' => false];
            $y = $aA[$k] ?? ['q' => 0.0, 'c' => 0.0, 's' => 0.0, 'x' => false];
            if (abs($x['q'] - $y['q']) > 0.0005 || abs($x['c'] - $y['c']) > 0.005 || $x['x'] !== $y['x']) {
                $diff[$k] = [$x, $y];
                $touched = true;
            }
        }
        if ($touched) {
            $rules->evaluate($woId);
            $changedOrders[$woId] = true;
        }
        $tNow = $totalsAll()[$woId];
        if (isset($flagSums[$woId])) {
            $tNow = [round($tNow[0] - $flagSums[$woId][0], 2), round($tNow[1] - $flagSums[$woId][1], 2)];
        }
        $missing = \MiPro\BoqPreparationService::missingSources($ocrRows, $excel->listMaterials($woId), $trench->listTrenchRows($woId));
        if ($missing !== []) {
            $r['missing'][] = "#{$woId}: " . implode('، ', $missing);
        }
        foreach ($after as $l) {
            if (in_array((string)$l['verification_state'], ['user_reviewed'], true) || in_array((string)$l['source'], ['manual'], true) || str_contains((string)$l['source_ref'], 'owner_decision')) {
                $r['kept_human'][] = "#{$woId} سطر {$l['id']} ({$l['item_code']} ×{$l['quantity']}, {$l['verification_state']}, " . mb_substr((string)$l['source_ref'], 0, 50) . ') — زي ما هو';
            }
        }
        $r['orders'][] = ['id' => $woId, 'wo_number' => (string)$order['wo_number'], 'type' => $woType, 'before' => $totalsBefore[$woId], 'after' => $tNow, 'diff' => $diff, 'touched' => $touched];
    }

    // --- #74: what the engine would give (nothing written)
    foreach ($ocr->listByOrder(74) as $oRow) {
        $w74 = (string)$pdo->query('SELECT wo_type FROM work_orders WHERE id = 74')->fetchColumn();
        $p = OcrService::trenchRowsFromOcr($oRow, $w74);
        if ($p['rows'] !== []) {
            $r['p74'] = ['doc' => (int)$oRow['document_id'], 'voltage' => $p['voltage'], 'evidence' => $p['voltage_evidence'], 'table' => $p['table_asphalt'],
                'rows' => array_map(static fn(array $x): string => sprintf('%s · LV %d / MV %d · %s م', $x['street_layer'], $x['lv_cables'], $x['mv_cables'], $x['length_m']), $p['rows'])];
            break;
        }
    }

    // --- gates
    $totalsAfter = $totalsAll();
    foreach (M072_GATES as $gid => [$gc, $gs]) {
        if (!isset($totalsAfter[$gid])) {
            continue;
        }
        if (abs($totalsAfter[$gid][0] - $gc) > 0.005 || ($gs !== null && abs($totalsAfter[$gid][1] - $gs) > 0.005)) {
            throw new RuntimeException("gate: order {$gid} totals " . json_encode($totalsAfter[$gid]) . ' ≠ ' . json_encode([$gc, $gs]) . ' — rolled back.');
        }
    }
    $moved = [];
    foreach ($totalsAfter as $id => $tt) {
        if (!isset($set[$id]) && ($totalsBefore[$id] ?? null) !== $tt) {
            $moved[] = $id . ': ' . json_encode($totalsBefore[$id] ?? null) . ' → ' . json_encode($tt);
        }
    }
    if ($moved !== []) {
        throw new RuntimeException('totals of orders outside the set moved — rolled back: ' . implode(' | ', $moved));
    }
    if ($changedOrders !== []) {
        $audit->log(null, 'data.migration_072', $ownerId, 'admin',
            ['orders' => array_map(static fn(array $o): array => ['id' => $o['id'], 'totals' => $o['before']], array_values(array_filter($r['orders'], static fn(array $o): bool => $o['touched'])))],
            ['orders' => array_map(static fn(array $o): array => ['id' => $o['id'], 'totals' => $o['after']], array_values(array_filter($r['orders'], static fn(array $o): bool => $o['touched']))),
             'trench_rows' => array_map(static fn(array $x): array => ['order' => $x['order'], 'old' => $x['old'], 'new' => $x['new']], $r['rows']),
             'archived_lines' => array_map(static fn(array $x): array => ['order' => $x['order'], 'id' => $x['id'], 'item_code' => $x['code']], $r['lines']),
             'excluded_lines' => array_map(static fn(array $x): array => ['order' => $x['order'], 'id' => $x['id'], 'item_code' => $x['code']], $r['flags']),
             'ddl' => $ddl], 'Phase 1: إعادة اشتقاق بالمحرك المصلّح (D1–D5، §3a)');
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 072 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$changed = count($r['rows']) + count(array_filter($r['lines'], static fn(array $l): bool => $l['src'] !== 'LAB_CERT')) + count($r['flags']) + count($dryRun ? $ddl : []);
$trenchLineChanges = 0;
foreach ($r['orders'] as $o) {
    $trenchLineChanges += count($o['diff']);
}
if ($changed === 0 && $trenchLineChanges > 0) {
    $changed = $trenchLineChanges; // a line moved by the trench sync alone
}
$n = static fn($v): string => number_format((float)$v, 2);
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration072', $dbName, $dryRun);
if ($changed > 0 || !is_file($reportFile)) {
    $L = ['# Migration 072 — Phase 1: إعادة اشتقاق الأوامر بالمحرك المصلّح (D1–D5، §3a)', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- DDL: ' . ($ddl === [] ? 'العمود `' . $col . '` موجود' : '`' . $ddl[0] . '`' . ($dryRun ? ' (dry-run: اتسجّل بس؛ الاستبعاد اتقاس من غير ما يتكتب)' : ' (اتطبق)')),
        '- برّه المجموعة: ' . ($r['skip'] === [] ? 'مفيش' : implode(' · ', $r['skip'])), '',
        '## الأوامر (قبل ← بعد)', '',
        '| الأمر | الرقم | النوع | المقاول قبل | المقاول بعد | الاستشاري قبل | الاستشاري بعد | التغيير |', '|---:|---|---|---:|---:|---:|---:|---:|'];
    foreach ($r['orders'] as $o) {
        $pct = $o['before'][0] > 0 ? round(($o['after'][0] - $o['before'][0]) / $o['before'][0] * 100, 1) . '%' : '—';
        $L[] = "| {$o['id']} | {$o['wo_number']} | {$o['type']} | {$n($o['before'][0])} | {$n($o['after'][0])} | {$n($o['before'][1])} | {$n($o['after'][1])} | {$pct} |";
    }
    $L[] = '';
    $L[] = '## البنود اللي اتغيرت (لكل أمر، بالبند)';
    $L[] = '';
    $L[] = '| الأمر | البند | الكمية قبل | الكمية بعد | المقاول قبل | المقاول بعد | برّه الإجمالي |';
    $L[] = '|---:|---|---:|---:|---:|---:|---|';
    foreach ($r['orders'] as $o) {
        foreach ($o['diff'] as $k => [$x, $y]) {
            $L[] = "| {$o['id']} | {$k} | {$x['q']} | {$y['q']} | {$n($x['c'])} | {$n($y['c'])} | " . ($y['x'] ? 'أيوه (D4)' : '') . ' |';
        }
    }
    $L[] = '';
    $L[] = '## صفوف الحفر اللي اتقرت تاني (' . count($r['rows']) . ')';
    $L[] = '';
    $L[] = '| الأمر | الصف القديم ← الجديد | السطح | قبل | بعد | المصدر |';
    $L[] = '|---:|---|---|---|---|---|';
    foreach ($r['rows'] as $x) {
        $L[] = "| {$x['order']} | {$x['old']} ← {$x['new']} | {$x['surf']} | {$x['b']} | {$x['a']} | {$x['src']} |";
    }
    $L[] = '';
    $L[] = '## سطور التجهيز التلقائي (' . count($r['lines']) . ')';
    $L[] = '';
    $L[] = '| الأمر | السطر | البند | الكمية قبل | الكمية بعد | قيمة المقاول (القديم) | السبب | المصدر |';
    $L[] = '|---:|---:|---|---:|---:|---:|---|---|';
    foreach ($r['lines'] as $x) {
        $L[] = "| {$x['order']} | {$x['id']} | {$x['code']} | {$x['b']} | {$x['a']} | {$n($x['c'])} | {$x['why']} | " . str_replace('|', '/', $x['src']) . ' |';
    }
    $L[] = '';
    $L[] = '## برّه الإجمالي «' . CalculationEngine::EXCLUDED_NO_CERTIFICATE . '» (D4) — ' . count($r['flags']);
    $L[] = '';
    $L[] = '| الأمر | السطر | البند | الكمية | المقاول | الاستشاري |';
    $L[] = '|---:|---:|---|---:|---:|---:|';
    foreach ($r['flags'] as $x) {
        $L[] = "| {$x['order']} | {$x['id']} | {$x['code']} | {$x['qty']} | {$n($x['c'])} | {$n($x['s'])} |";
    }
    $L[] = '';
    $L[] = '## اتسابت زي ما هي (مراجَعة / يدوي / قرار المالك / صف اتعدّل بشرياً)';
    $L[] = '';
    foreach (array_merge($r['rows_left'], array_values(array_unique($r['kept_human']))) as $x) {
        $L[] = '- ' . $x;
    }
    if ($r['rows_left'] === [] && $r['kept_human'] === []) {
        $L[] = '- مفيش.';
    }
    $L[] = '';
    $L[] = '## قراءة الكروكي لكل أمر';
    $L[] = '';
    foreach ($r['trench'] as $wid => $t) {
        $L[] = "- #{$wid}: المستند {$t['doc']} — الجهد " . ($t['voltage'] ?? 'مش مقروء (سؤال للموقع)') . ($t['evidence'] !== '' ? " ({$t['evidence']})" : '') . ($t['table'] !== null ? " — جدول «حفرية {$t['table']}م»" : '');
    }
    $L[] = '';
    $L[] = '## #74 (مش متقرر — مفيش حاجة اتكتبت): المحرك هيدي';
    $L[] = '';
    if ($r['p74'] === null) {
        $L[] = '- مفيش كروكي نشط بصفوف حفر.';
    } else {
        $L[] = "- المستند {$r['p74']['doc']} — الجهد " . ($r['p74']['voltage'] ?? 'مش مقروء') . " ({$r['p74']['evidence']})" . ($r['p74']['table'] !== null ? " — جدول «حفرية {$r['p74']['table']}م»" : '');
        foreach ($r['p74']['rows'] as $x) {
            $L[] = '  - ' . $x;
        }
    }
    $L[] = '';
    $L[] = '## مصادر ناقصة (D5 — تقرير بس) / مصدرها محذوف';
    $L[] = '';
    foreach (array_merge($r['missing'], $r['deleted_src']) as $x) {
        $L[] = '- ' . $x;
    }
    if ($r['missing'] === [] && $r['deleted_src'] === []) {
        $L[] = '- مفيش.';
    }
    $L[] = '';
    $L[] = '- البوابات: #172 = 1,151,528.74 / 77,084.86 و#4 = 4,573,114.02 زي ما هم، وكل أمر برّه المجموعة زي ما هو (اتقاس قبل وبعد).';
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back) ' : 'APPLIED ') . "MIGRATION 072 on DB={$dbName}: changed={$changed} orders="
    . (count(array_filter($r['orders'], static fn(array $o): bool => $o['touched'])) === 0 ? 'none'
        : implode(',', array_map(static fn(array $o): string => $o['id'] . ':' . number_format($o['before'][0], 2, '.', '') . '->' . number_format($o['after'][0], 2, '.', ''), array_values(array_filter($r['orders'], static fn(array $o): bool => $o['touched'])))))
    . "\n";
echo 'report: ' . $reportFile . "\n";
