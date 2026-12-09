<?php
declare(strict_types=1);

/**
 * MI PRO Migration 017 — batch 2 (RN-061 + the owner's decisions on order 172 only, owner scope 2026-12-07).
 *
 *  1. Schema (review of track-ui M12): the archive tables of the materials and quantity-calc rows
 *     (wo_materials_archive, wo_qty_calc_rows_archive — RowArchive::schemaPlan(…, MANUAL_INPUT_TABLES)), so «حذف» of a
 *     material / quantity-calc row from the UI is an archive with a reason, never a raw DELETE. --dry-run creates them
 *     as session TEMPORARY tables (nothing persistent).
 *  2. Order 262089911 (id 172) — the owner's decisions of 2026-12-07, binding spec
 *     docs/reports/order172_owner_decisions_batch2_spec.md §1 (contracts-auditor). Every step checks the current value
 *     first: it must equal the «before» of the spec exactly (quantity, code, unit prices = the 2026 catalog prices), else
 *     the run stops (exit 1) and NOTHING is written. A step already at its «after» is «already» (idempotent re-run).
 *     A mix of «before» and «already» steps = an inconsistent state → stop, nothing written.
 *       - hand edits (BoqRepository::updateItem → audit boq.item_edited, «اليدوي يحكم» M3, verification_state
 *         user_reviewed, source_ref = owner_decision_batch2): 3250 304010202 6860→6818, 3221 305010302 64→62,
 *         3223 305010301 60→31, 1157 305020102 20→19, 3251 305020402 36→18, 3253 307020101 13→9;
 *       - archive (RowArchive + audit data.row_archived — not a delete): 3243 305020102 ×4 (the duplicate 20+4);
 *       - add: 305020401 ×18 (catalog ci 409, prices from the catalog 814 / 54.20), source manual, user_reviewed,
 *         source_ref = owner_decision_batch2;
 *       - settlements recorded in wo_decisions (MAT-8121150: 7 returned / set off; MAT-8114004: shortfall 39 m);
 *       - the duplicate permit 480225439283: no row (only inside OCR 101) — reported, nothing written.
 *     Then the order's totals (BoqRepository::recalculateTotals, the one summary) must be contractor 1,099,961.74 and
 *     consultant 74,293.66 (±0.01), else everything is rolled back (exit 1).
 *     Before (applying): the order must stand at 1,121,649.74 / 75,897.86, not approved.
 *
 * The acting user of the edits / archive / decisions = the owner's admin account (lowest admin id); the reason names
 * the owner's decision and its source. --dry-run applies, measures and rolls back. Writes
 * docs/reports/migration017_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/017_batch2_archive_tables_order172.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\RowArchive;
use MiPro\RulesEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M017_SPEC = 'docs/reports/order172_owner_decisions_batch2_spec.md §1';
const M017_SOURCE_REF = 'owner_decision_batch2';
/** review M-4: the owner's mark + the row's provenance before the decision (varchar(180)). */
function m017OwnerRef(?string $old): string
{
    $old = trim((string)$old);
    return $old === '' || $old === M017_SOURCE_REF ? M017_SOURCE_REF : mb_substr(M017_SOURCE_REF . ' | was: ' . $old, 0, 180);
}
function m017IsOwnerRef(?string $ref): bool
{
    $ref = (string)$ref;
    return $ref === M017_SOURCE_REF || str_starts_with($ref, M017_SOURCE_REF . ' | was: ');
}
const M017_ORDER = ['id' => 172, 'wo_number' => '262089911'];
const M017_TOTALS_BEFORE = ['contractor' => 1121649.74, 'consultant' => 75897.86];
const M017_TOTALS_AFTER = ['contractor' => 1099961.74, 'consultant' => 74293.66];
const M017_TOLERANCE = 0.01;
/** Hand edits: row id => code, quantity before → after, catalog id (its 2026 prices must be the row's prices), source. */
const M017_EDITS = [
    3250 => ['code' => '304010202', 'before' => 6860, 'after' => 6818, 'ci' => 358, 'item' => 'كابل 3×500 (304010202)',
        'source' => 'جدول الرسم في المستند 66 ص1 «500… 6818م» (wo_ocr_results 96) + RN-039 §2 + قرار المالك 3'],
    3221 => ['code' => '305010302', 'before' => 64, 'after' => 62, 'ci' => 391, 'item' => 'نهايات 4×300 (305010302)',
        'source' => 'قرار المالك 1 + القارئ 4x300.terminations_rn038=62 + RN-047'],
    3223 => ['code' => '305010301', 'before' => 60, 'after' => 31, 'ci' => 390, 'item' => 'نهايات 70/185 (305010301)',
        'source' => '70 = 11 (قرار المالك 3 + القارئ + RN-038) و185 = 20 (القارئ 4x185.terminations_rn038=20 + RN-047 A + RN-038)'],
    1157 => ['code' => '305020102', 'before' => 20, 'after' => 19, 'ci' => 398, 'item' => 'وصلات مستقيمة 500 (305020102)',
        'source' => '«SP 19-500» من جدول الرسم في المستند 66 + القارئ joints_500=19 + قرار المالك 2'],
    3251 => ['code' => '305020402', 'before' => 36, 'after' => 18, 'ci' => 410, 'item' => 'نهايات 3×500 ج.متوسط (305020402)',
        'source' => 'SAP 8121144 (3×500) = 18 + القارئ terminations_500=18 (الـ 18 التانيين 8121040 3×70)'],
    3253 => ['code' => '307020101', 'before' => 13, 'after' => 9, 'ci' => 445, 'item' => 'RMU (307020101)',
        'source' => 'SAP 8321012 (5) + 8321135 (4) = 9 RMU — الـ 13 كانت بتعدّ CPT ×4 غلط + RN-039 E-7'],
];
const M017_ARCHIVE = ['id' => 3243, 'code' => '305020102', 'qty' => 4,
    'reason' => 'قرار المالك 2: السطر المكرر 20+4 (OCR المستند 65 SP count=4)'];
const M017_ADD = ['code' => '305020401', 'qty' => 18, 'ci' => 409, 'contractor' => 814.0, 'consultant' => 54.20,
    'note' => 'SAP 8121040 3×70 = 18 (9 محولات × طرفين)', 'item' => 'نهايات 3×70 ج.متوسط (305020401)',
    'source' => 'SAP 8121040 «TERM KIT,RT,15KV,3X70» = 18 (9 محولات × طرفين) + قرار المالك 3'];
/** Settlements (spec §3) — wo_decisions (rule_code = MAT-<material>; never a rules-registry code). */
const M017_DECISIONS = [
    'MAT-8121150' => 'قرار المالك 2026-12-07 (الدفعة 2): تسوية مواد 8121150 طقم لحام مستقيم — ارتجاع/مقاصة 7 (26 مصروف − 19 منفذ). المصدر: docs/reports/order172_owner_decisions_batch2_spec.md §3',
    'MAT-8114004' => 'قرار المالك 2026-12-07 (الدفعة 2): تسوية مواد 8114004 كابل 3×500 — عجز 39 م (صافي SAP 6,779 مقابل المنفذ 6,818: صرف إضافي/مقاصة). المصدر: docs/reports/order172_owner_decisions_batch2_spec.md §3',
];

foreach (['wo_boq_items', 'wo_boq_items_archive', 'work_orders', 'contract_items', 'wo_decisions', 'audit_events', 'users', 'wo_materials', 'wo_qty_calc_rows'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema / migration 011 first.\n");
        exit(1);
    }
}

$t0 = microtime(true);
$r = ['tables_created' => [], 'state' => '', 'edits' => [], 'archived' => null, 'added' => null, 'decisions' => [], 'totals_before' => null, 'totals_after' => null];

// ---- 1. schema (DDL auto-commits in MySQL: TEMPORARY tables on --dry-run, so nothing persistent changes)
foreach (RowArchive::schemaPlan($pdo, $dryRun, RowArchive::MANUAL_INPUT_TABLES) as $q) {
    echo ($dryRun ? 'RUN (session TEMPORARY, dry-run): ' : 'RUN: ') . preg_replace('/\s+/', ' ', $q) . "\n";
    $pdo->exec($q);
    if (preg_match('/TABLE IF NOT EXISTS (\w+)/', $q, $mm) === 1) {
        $r['tables_created'][] = $mm[1];
    }
}

$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);
$p2 = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
$q3 = static fn($v): float => round((float)$v, 3);
$totals = static function () use ($pdo): array {
    $o = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $o->execute([':id' => M017_ORDER['id']]);
    $row = $o->fetch(PDO::FETCH_ASSOC) ?: ['contractor_total' => null, 'consultant_total' => null];
    $b = $pdo->prepare('SELECT quantity, contractor_unit_price, consultant_unit_price, verification_state FROM wo_boq_items WHERE work_order_id = :id');
    $b->execute([':id' => M017_ORDER['id']]);
    $s = CalculationEngine::summarizeBoq($b->fetchAll(PDO::FETCH_ASSOC));
    return ['contractor' => $row['contractor_total'] === null ? null : round((float)$row['contractor_total'], 2), 'consultant' => $row['consultant_total'] === null ? null : round((float)$row['consultant_total'], 2),
        'sum_contractor' => round((float)$s['contractor_subtotal'], 2), 'sum_consultant' => round((float)$s['consultant_subtotal'], 2)];
};
$near = static fn(?float $a, float $b): bool => $a !== null && abs($a - $b) <= M017_TOLERANCE;

$pdo->beginTransaction();
try {
    // ---- 0. applied before? (the audit mark of the first real apply — never on --dry-run, which rolls back)
    $am = $pdo->prepare("SELECT COUNT(*) FROM audit_events WHERE work_order_id = :id AND event_type = 'data.migration_017'");
    $am->execute([':id' => M017_ORDER['id']]);
    $appliedBefore = (int)$am->fetchColumn() > 0;

    // ---- 2. order 172: the order, the owner account, the catalog rows
    $o = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id FOR UPDATE');
    $o->execute([':id' => M017_ORDER['id']]);
    $order = $o->fetch(PDO::FETCH_ASSOC);
    if (!is_array($order) || (string)$order['wo_number'] !== M017_ORDER['wo_number'] || $order['deleted_at'] !== null) {
        throw new RuntimeException('order #' . M017_ORDER['id'] . ' is not ' . M017_ORDER['wo_number'] . ' (or deleted) — nothing written.');
    }
    // locked = the batch-1 rule (scripts/recalc_all.php, review M2): status approved, OR an approved version
    // (wo_versions), OR a certificate / invoice / collection (wo_financial_lifecycle.collection_status <> 'pending')
    $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a) AS versions,
        (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending') AS certified");
    $lk->execute([':a' => M017_ORDER['id'], ':b' => M017_ORDER['id']]);
    $lock = $lk->fetch(PDO::FETCH_ASSOC);
    if (!$appliedBefore && ((string)$order['status'] === 'approved' || (int)$lock['versions'] > 0 || (int)$lock['certified'] > 0)) {
        throw new RuntimeException('order ' . M017_ORDER['wo_number'] . ' is approved / has an approved version / is certified (locked: status '
            . $order['status'] . ', wo_versions ' . (int)$lock['versions'] . ', certified ' . (int)$lock['certified'] . ') — nothing written.');
    }
    if (!$appliedBefore && CatalogRepository::detectPriceYear($order) !== 2026) {
        throw new RuntimeException('order ' . M017_ORDER['wo_number'] . ': price year is not 2026 — the spec prices do not apply.');
    }
    $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
    if ($ownerId <= 0) {
        throw new RuntimeException('no admin (owner) account.');
    }
    $catStmt = $pdo->prepare('SELECT * FROM contract_items WHERE id = :id');
    $cat = static function (int $id) use ($catStmt): array {
        $catStmt->execute([':id' => $id]);
        $c = $catStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($c) || (int)$c['is_active'] !== 1) {
            throw new RuntimeException("contract_items #{$id} missing / inactive.");
        }
        return $c;
    };
    $rowStmt = $pdo->prepare('SELECT * FROM wo_boq_items WHERE id = :id AND work_order_id = :wo FOR UPDATE');
    $row = static function (int $id) use ($rowStmt): ?array {
        $rowStmt->execute([':id' => $id, ':wo' => M017_ORDER['id']]);
        $x = $rowStmt->fetch(PDO::FETCH_ASSOC);
        return is_array($x) ? $x : null;
    };

    // ---- classify every step: before | already | mismatch (any mismatch = stop, nothing written)
    $states = [];
    $why = [];
    if ($appliedBefore) {
        // 017 already applied here (its own audit mark data.migration_017 on the order): a re-run checks nothing of the
        // order's current lines and writes nothing. Later decisions (020, 026…), the owner's own edits or an approval
        // legitimately move them (batch 2 review: the tests re-run every migration and must not depend on the state of 172).
        $states = ['applied' => 'already'];
        $kinds = ['already'];
        foreach (array_keys(M017_DECISIONS) as $dc) {
            $states["decision:{$dc}"] = 'already';
        }
    } else {
        foreach (M017_EDITS as $id => $e) {
            $x = $row($id);
            $c = $cat($e['ci']);
            if ($x === null) {
                $why[] = "#{$id}: الصف مش موجود على الأمر";
                continue;
            }
            $samePrice = $p2($x['contractor_unit_price']) === $p2($c['contractor_price']) && $p2($x['consultant_unit_price']) === $p2($c['consultant_price'])
                && (int)($x['contract_item_id'] ?? 0) === $e['ci'];
            if (trim((string)$x['item_code']) !== $e['code'] || (string)$c['item_code'] !== $e['code'] || !$samePrice) {
                $why[] = "#{$id}: الكود/السعر/ربط الكتالوج مش زي المواصفة (" . $x['item_code'] . ' ' . $x['contractor_unit_price'] . '/' . $x['consultant_unit_price'] . ' ci ' . ($x['contract_item_id'] ?? 'NULL') . ')';
                continue;
            }
            // migration 026 (owner 2026-12-08) set a newer figure on a batch-2 row (3221: 62 → 64): a later decision on an
            // applied step, never «before» again
            if (str_starts_with((string)$x['source_ref'], 'owner_decision_drawing | was: ' . M017_SOURCE_REF)) {
                $states["edit:{$id}"] = 'already';
            } elseif (abs($q3($x['quantity']) - $e['before']) < 0.0005) {
                $states["edit:{$id}"] = 'before';
            } elseif (abs($q3($x['quantity']) - $e['after']) < 0.0005 && m017IsOwnerRef($x['source_ref'])) {
                $states["edit:{$id}"] = 'already';
            } else {
                $why[] = "#{$id} ({$e['code']}): الكمية الحالية " . $q3($x['quantity']) . " مش {$e['before']} (قبل) ولا {$e['after']} (بعد بقرار المالك)";
            }
        }
        $arch = new RowArchive($pdo);
        $ax = $row(M017_ARCHIVE['id']);
        if ($ax !== null) {
            if (trim((string)$ax['item_code']) === M017_ARCHIVE['code'] && abs($q3($ax['quantity']) - M017_ARCHIVE['qty']) < 0.0005) {
                $states['archive'] = 'before';
            } else {
                $why[] = '#' . M017_ARCHIVE['id'] . ': مش ' . M017_ARCHIVE['code'] . ' × ' . M017_ARCHIVE['qty'] . ' (' . $ax['item_code'] . ' × ' . $q3($ax['quantity']) . ')';
            }
        } elseif ($arch->isArchived('wo_boq_items', M017_ARCHIVE['id'], M017_ORDER['id'])) {
            $states['archive'] = 'already';
        } else {
            $why[] = '#' . M017_ARCHIVE['id'] . ': الصف مش موجود ومش في الأرشيف';
        }
        $addCat = $cat(M017_ADD['ci']);
        if ((string)$addCat['item_code'] !== M017_ADD['code'] || $p2($addCat['contractor_price']) !== M017_ADD['contractor'] || $p2($addCat['consultant_price']) !== M017_ADD['consultant']) {
            $why[] = 'ci ' . M017_ADD['ci'] . ': مش ' . M017_ADD['code'] . ' بسعر ' . M017_ADD['contractor'] . ' / ' . M017_ADD['consultant'] . ' (' . $addCat['item_code'] . ' ' . $addCat['contractor_price'] . '/' . $addCat['consultant_price'] . ')';
        }
        $addRows = $pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :wo AND item_code = :c ORDER BY id');
        $addRows->execute([':wo' => M017_ORDER['id'], ':c' => M017_ADD['code']]);
        $addRows = $addRows->fetchAll(PDO::FETCH_ASSOC);
        if ($addRows === []) {
            $states['add'] = 'before';
        } elseif (count($addRows) === 1 && m017IsOwnerRef($addRows[0]['source_ref']) && abs($q3($addRows[0]['quantity']) - M017_ADD['qty']) < 0.0005) {
            $states['add'] = 'already';
        } else {
            $why[] = M017_ADD['code'] . ': موجود على الأمر من قبل (' . count($addRows) . ' صف) بغير قرار المالك';
        }
        $decStmt = $pdo->prepare('SELECT rule_code FROM wo_decisions WHERE work_order_id = :wo');
        $decStmt->execute([':wo' => M017_ORDER['id']]);
        $haveDec = array_flip(array_map('strtoupper', $decStmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
        foreach (array_keys(M017_DECISIONS) as $dc) {
            $states["decision:{$dc}"] = isset($haveDec[$dc]) ? 'already' : 'before';
        }
        $dataStates = array_filter($states, static fn(string $k): bool => !str_starts_with($k, 'decision:'), ARRAY_FILTER_USE_KEY);
        $kinds = array_values(array_unique($dataStates));
        if ($why === [] && count($kinds) > 1) {
            $why[] = 'حالة مختلطة: بعض الخطوات اتطبقت وبعضها لأ (' . json_encode($dataStates, JSON_UNESCAPED_UNICODE) . ')';
        }
    }
    if ($why !== []) {
        throw new RuntimeException('order ' . M017_ORDER['wo_number'] . ' is not in the state of the spec — nothing written: ' . implode(' | ', $why));
    }
    $r['state'] = $kinds === ['before'] ? 'before' : 'already';
    $r['totals_before'] = $totals();
    if ($r['state'] === 'before' && (!$near($r['totals_before']['contractor'], M017_TOTALS_BEFORE['contractor']) || !$near($r['totals_before']['consultant'], M017_TOTALS_BEFORE['consultant']))) {
        throw new RuntimeException('order ' . M017_ORDER['wo_number'] . ': totals before ' . json_encode($r['totals_before']) . ' ≠ ' . json_encode(M017_TOTALS_BEFORE) . ' — nothing written.');
    }

    // ---- apply (only from the «before» state)
    if ($r['state'] === 'before') {
        foreach (M017_EDITS as $id => $e) {
            $x = $row($id);
            $reason = "قرار المالك 2026-12-07 (الدفعة 2): {$e['item']} {$e['before']} ← {$e['after']} — المصدر: {$e['source']} (" . M017_SPEC . ')';
            $notes = trim((string)($x['notes'] ?? ''));
            $notes = \MiPro\Helpers::strSub(($notes !== '' ? $notes . ' ' : '') . "[قرار المالك الدفعة 2: {$e['before']} ← {$e['after']}]", 0, 500);
            $boqRepo->updateItem(M017_ORDER['id'], $id, (float)$e['after'], (float)$x['contractor_unit_price'], (float)$x['consultant_unit_price'], $notes, $ownerId, true, BoqRepository::MANUAL_EDIT_EVENT, $reason);
            // review M-4: the old provenance is not lost — «owner_decision_batch2 | was: <old>» on the row (fits
            // varchar(180)), the old value also in boq.item_edited before_json (BoqRepository::updateItem) and the report
            $newRef = m017OwnerRef($x['source_ref']);
            $pdo->prepare('UPDATE wo_boq_items SET source_ref = :s WHERE id = :id AND work_order_id = :wo')->execute([':s' => $newRef, ':id' => $id, ':wo' => M017_ORDER['id']]);
            $r['edits'][] = ['id' => $id, 'code' => $e['code'], 'before' => $e['before'], 'after' => $e['after'], 'price' => $p2($x['contractor_unit_price']), 'consultant_price' => $p2($x['consultant_unit_price']),
                'source_ref_before' => (string)$x['source_ref'], 'source_ref_after' => $newRef, 'source' => $e['source']];
        }
        $archived = $boqRepo->archiveItem(M017_ORDER['id'], M017_ARCHIVE['id'], M017_ARCHIVE['reason'], $ownerId, '017');
        if ($archived === null) {
            throw new RuntimeException('#' . M017_ARCHIVE['id'] . ' was not archived.');
        }
        $audit->log(M017_ORDER['id'], 'data.row_archived', $ownerId, 'admin',
            array_intersect_key($archived, array_flip(['id', 'item_code', 'description', 'unit', 'quantity', 'contractor_unit_price', 'consultant_unit_price', 'source', 'source_ref', 'verification_state'])),
            ['table' => 'wo_boq_items', 'archived_to' => RowArchive::archiveTableOf('wo_boq_items'), 'original_id' => M017_ARCHIVE['id'], 'migration' => '017'], M017_ARCHIVE['reason']);
        $r['archived'] = ['id' => M017_ARCHIVE['id'], 'code' => (string)$archived['item_code'], 'qty' => $q3($archived['quantity']), 'value' => $p2($archived['contractor_line_total'])];
        $newId = $boqRepo->addItem(M017_ORDER['id'], ['contract_item_id' => M017_ADD['ci'], 'item_code' => M017_ADD['code'], 'description' => (string)$addCat['description'], 'unit' => (string)$addCat['unit'],
            'quantity' => M017_ADD['qty'], 'source' => 'manual', 'verification_state' => 'user_reviewed', 'confidence_tier' => 'A', 'source_ref' => M017_SOURCE_REF, 'notes' => M017_ADD['note']], $ownerId);
        $nr = $row($newId);
        if ($nr === null || (int)$nr['contract_item_id'] !== M017_ADD['ci'] || $p2($nr['contractor_unit_price']) !== M017_ADD['contractor'] || $p2($nr['consultant_unit_price']) !== M017_ADD['consultant']) {
            throw new RuntimeException('the added ' . M017_ADD['code'] . ' row is not priced from ci ' . M017_ADD['ci'] . ' (' . json_encode($nr) . ').');
        }
        $audit->log(M017_ORDER['id'], 'boq.item_added', $ownerId, 'admin', null,
            ['row_id' => $newId, 'item_code' => M017_ADD['code'], 'quantity' => (float)M017_ADD['qty'], 'contractor_unit_price' => M017_ADD['contractor'], 'consultant_unit_price' => M017_ADD['consultant'], 'contract_item_id' => M017_ADD['ci'], 'source_ref' => M017_SOURCE_REF],
            'قرار المالك 2026-12-07 (الدفعة 2): إضافة ' . M017_ADD['item'] . ' × ' . M017_ADD['qty'] . ' — المصدر: ' . M017_ADD['source'] . ' (' . M017_SPEC . ')');
        $r['added'] = ['id' => $newId, 'code' => M017_ADD['code'], 'qty' => M017_ADD['qty'], 'contractor' => M017_ADD['contractor'], 'consultant' => M017_ADD['consultant']];
    }
    // settlements (wo_decisions) — each only once
    $decIns = $pdo->prepare('INSERT INTO wo_decisions (work_order_id, rule_code, decision_note, user_id) VALUES (:wo, :c, :n, :u)');
    foreach (M017_DECISIONS as $dc => $note) {
        if ($states["decision:{$dc}"] === 'before') {
            $decIns->execute([':wo' => M017_ORDER['id'], ':c' => $dc, ':n' => $note, ':u' => $ownerId]);
            $r['decisions'][] = $dc;
        }
    }

    // ---- totals after (the one summary): must be the spec's figures
    // only when something changed: recalculateTotals stamps work_orders even when the sums are the same, so a re-run
    // on the applied state (state=already) only re-checks the stored totals and the row sums (idempotent, no write)
    if ($r['state'] === 'before') {
        $boqRepo->recalculateTotals(M017_ORDER['id']);
    }
    $r['totals_after'] = $totals();
    $ta = $r['totals_after'];
    // the spec's figures are required when 017 itself applies. On a re-run (state=already) later decisions (migration
    // 020, earthing) or the owner's own edits legitimately move the order: only stored totals = row sums is required
    $want = $r['state'] === 'before' ? M017_TOTALS_AFTER : ['contractor' => (float)$ta['sum_contractor'], 'consultant' => (float)$ta['sum_consultant']];
    if (!$near($ta['contractor'], $want['contractor']) || !$near($ta['consultant'], $want['consultant'])
        || !$near($ta['sum_contractor'], $want['contractor']) || !$near($ta['sum_consultant'], $want['consultant'])) {
        throw new RuntimeException('order ' . M017_ORDER['wo_number'] . ': totals after ' . json_encode($ta) . ' ≠ expected ' . json_encode($want)
            . ' (contractor diff ' . round((float)$ta['contractor'] - $want['contractor'], 2) . ', consultant diff ' . round((float)$ta['consultant'] - $want['consultant'], 2) . ') — rolled back.');
    }
    if ($r['state'] === 'before') {
        (new RulesEngine($pdo))->evaluate(M017_ORDER['id']);
    }
    $changed = count($r['edits']) + ($r['archived'] !== null ? 1 : 0) + ($r['added'] !== null ? 1 : 0) + count($r['decisions']);
    if ($changed > 0) {
        $audit->log(M017_ORDER['id'], 'data.migration_017', $ownerId, 'admin', ['totals' => $r['totals_before']], ['edited' => array_column($r['edits'], 'id'), 'archived' => $r['archived'], 'added' => $r['added'], 'decisions' => $r['decisions'], 'totals' => $r['totals_after']],
            'الدفعة 2: قرارات المالك على أمر 262089911 (' . M017_SPEC . ')');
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
    fwrite(STDERR, 'MIGRATION 017 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);
$changed = count($r['edits']) + ($r['archived'] !== null ? 1 : 0) + ($r['added'] !== null ? 1 : 0) + count($r['decisions']) + count($r['tables_created']);

// ---- markdown report
$n2 = static fn($v): string => $v === null ? 'NULL' : number_format((float)$v, 2);
$L = [];
$L[] = '# Migration 017 — الدفعة 2: جداول أرشيف المواد/الكميات (M12) + قرارات المالك على أمر 262089911';
$L[] = '';
$L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
$L[] = '- المواصفة الملزمة: `' . M017_SPEC . '`. كل خطوة بفحص قبلها (القيمة الحالية = القبل بالظبط، وإلا مفيش أي تغيير).';
$L[] = '- حالة الأمر قبل التشغيل: **' . ($r['state'] === 'before' ? 'قبل القرارات (اتطبقت)' : 'القرارات متطبقة من قبل (ولا تغيير)') . '**.';
$L[] = '';
$L[] = '## الجداول';
$L[] = '';
$L[] = '- جداول أرشيف اتعملت: ' . ($r['tables_created'] === [] ? 'ولا حاجة (موجودة من قبل)' : implode('، ', $r['tables_created']) . ($dryRun ? ' (TEMPORARY في الـ dry-run)' : ''));
$L[] = '';
$L[] = '## بنود 172 (قبل ← بعد)';
$L[] = '';
$L[] = '| الصف | البند | الكمية | سعر المقاول / الاستشاري | الإجراء | المصدر |';
$L[] = '|---|---|---|---|---|---|';
foreach ($r['edits'] as $x) {
    $L[] = "| {$x['id']} | {$x['code']} | {$x['before']} ← **{$x['after']}** | {$n2($x['price'])} / {$n2($x['consultant_price'])} | تعديل يدوي (boq.item_edited) — source_ref: «{$x['source_ref_before']}» ← «{$x['source_ref_after']}» | {$x['source']} |";
}
if ($r['archived'] !== null) {
    $L[] = "| {$r['archived']['id']} | {$r['archived']['code']} | {$r['archived']['qty']} ← — | {$n2($r['archived']['value'])} ← 0 | **أرشفة** (wo_boq_items_archive + data.row_archived) | " . M017_ARCHIVE['reason'] . ' |';
}
if ($r['added'] !== null) {
    $L[] = "| {$r['added']['id']} (جديد) | {$r['added']['code']} | — ← **{$r['added']['qty']}** | {$n2($r['added']['contractor'])} / {$n2($r['added']['consultant'])} (ci " . M017_ADD['ci'] . ') | **إضافة** (manual، user_reviewed) | ' . M017_ADD['source'] . ' |';
}
if ($r['state'] === 'already') {
    $L[] = '| — | — | — | — | متطبق من قبل | — |';
}
$L[] = '| — | التصريح المكرر 480225439283 | — | — | **مفيش صف** | موجود جوه OCR 101 بس (المستند 65 ص3) واتحسب مرة واحدة — مفيش بند ولا مستند مكرر يتأرشف |';
$L[] = '';
$L[] = '## التسويات (wo_decisions)';
$L[] = '';
foreach (M017_DECISIONS as $dc => $note) {
    $L[] = "- `{$dc}`: " . (in_array($dc, $r['decisions'], true) ? 'اتسجل' : 'متسجل من قبل') . " — {$note}";
}
$L[] = '';
$L[] = '## الإجماليات';
$L[] = '';
$tb = $r['totals_before'];
$ta = $r['totals_after'];
$L[] = '| | قبل | بعد | المتوقع بعد |';
$L[] = '|---|---|---|---|';
$L[] = '| المقاول (المخزن / مجموع البنود) | ' . $n2($tb['contractor']) . ' / ' . $n2($tb['sum_contractor']) . ' | ' . $n2($ta['contractor']) . ' / ' . $n2($ta['sum_contractor']) . ' | ' . $n2(M017_TOTALS_AFTER['contractor']) . ' |';
$L[] = '| الاستشاري (المخزن / مجموع البنود) | ' . $n2($tb['consultant']) . ' / ' . $n2($tb['sum_consultant']) . ' | ' . $n2($ta['consultant']) . ' / ' . $n2($ta['sum_consultant']) . ' | ' . $n2(M017_TOTALS_AFTER['consultant']) . ' |';
$L[] = '';
$reportDir = $rootDir . '/docs/reports';
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration017', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
file_put_contents($reportFile, implode("\n", $L) . "\n");

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 017 on DB={$dbName}: changed={$changed} tables_created=" . count($r['tables_created']) . ' state=' . $r['state']
    . ' rows_edited=' . count($r['edits']) . ' rows_archived=' . ($r['archived'] !== null ? 1 : 0) . ' rows_added=' . ($r['added'] !== null ? 1 : 0) . ' decisions_recorded=' . count($r['decisions'])
    . ' order172_contractor=' . $n2($ta['contractor']) . ' order172_consultant=' . $n2($ta['consultant']) . " ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
