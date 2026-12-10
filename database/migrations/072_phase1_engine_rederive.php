<?php
declare(strict_types=1);

/**
 * MI PRO Migration 072 — Phase 1 (engine): the orders whose lines came from the readers / inferences fixed in this batch
 * are derived again by the fixed engine (fix the engine, never the order). Owner decisions 2026-12-10:
 *
 *  D1  the drawing's own table «حفرية X م» is the ASPHALT cell (review M7: the group header «حفرية» over أسفلت / سحب /
 *      ترابي / بلاط / صبة — #173 2,638.5 vs the signed statement p5 asphalt 2,630 + 8.5 m pit; 9 LV drawings = Σ AS
 *      labels exactly): it governs the AS row only. «15.5M» is the road width, never a 5 m protected width.
 *  D2  an «L.T-» drawing on an order with the OLAP job = LV (the LV 1–3 family, one item and one 0.40 m width for 1–3);
 *      #16 = 2 MV cables (owner BOQ: 301010214 ×1518); never a default «1 MV cable»; the crossing labels «NXmP» are
 *      pipes, never cables. No source for the cables = 0 cables: the row stays, counts in nothing and asks the site.
 *  D3  S-01 material lines: the quantity is the engine's material card (UDS planned / warehouse issued) — never on #173
 *      (D-173: its material lines wait for the signed statement pp 5–6, next batch with the excavation).
 *  D4  a lab / VLF line (CatalogRepository::isLabItem, 311000016 / 311000018) added earlier with no lab certificate on the
 *      active attachments stays on the order but out of the totals: wo_boq_items.excluded_from_total = «مضافة سابقاً
 *      بدون شهادة» (column added here). A line a person counted back («+», audit boq.counted_again) or that carries any
 *      exclusion reason already is never touched again (review M2).
 *  D5  the active attachments only (OcrService::listByOrder).
 *  §3a the inference paths with no direct proof are suggestions only (SmartSuggestionEngine SO_*): a line auto-prepare
 *      staged from one of them, with no stageable card left, is archived (no source).
 *  D-173 — NOT IN THIS RUN: #173 is in M072_SKIP_ORDERS (coordinator 2026-12-10, batch 17b moves it in one step from
 *      2,146,587.40 to the signed statement); the branch below is kept for 17b and is not reached. The original text:
 *  D-173 (#173 = 252107706, coordinator 2026-12-10): the signed «بيان الأعمال المنفذة» pp 5–6 is the source of the
 *      cable count; the per-segment re-derive of #173 is a later batch. Here, on #173 ONLY: the R-07 line 306010004
 *      ×16,739.4 is archived as an owner decision (TrenchCalcEngine::ownerRemovedItems keeps the engine from writing it
 *      again while its trench rows are unchanged) and the lab / VLF lines are flagged (D4). No S-01 on #173: the signed
 *      statement (13,262 m laid) governs its executed quantities, the warehouse «issued» figure never replaces a laid
 *      quantity. Its trench rows, other excavation lines and material lines stay exactly as they are, their notes
 *      marked «يُعاد اشتقاقه من البيان الموقّع ص5–6» (next batch, with the excavation).
 *  D-16 (#16 = 252113059): R-07 306010004 = the owner's BOQ value 4,984.2 (docs/reports/order_252113059_diagnosis.md:
 *      (4 − 0.6) × 1,459 + (1 − 0.6) × 59, «إشتراط فئة أ بعرض 4 متر»), written as an owner-decided engine line
 *      (TrenchCalcEngine::OWNER_DECISION_MARK) the engine keeps; the rest of #16 is derived again.
 *
 * Steps per order (every non-deleted order with sketch-extracted trench rows or auto-prepare lines; never #74 (not
 * decided — the report shows what the engine would give) nor #172 (detailed drawing segments, gated money)):
 *  1. each sketch trench row is read again from its sketch (OcrService::trenchRowsFromOcr, newest active sketch with
 *     rows, the tagged one when tagged) and UPDATED in place (review H1 / M3: created_at, curbs, the source columns and
 *     the flags stay; V-46 is not cleared): cables / length / protected width / layer follow the fixed reader, the stored
 *     soil stays (066). A row the current reading gives no excavation for (CP = cable pulled in an existing duct, or a
 *     surface the reading no longer has) is never rewritten as excavation: it is taken out of the calculation
 *     (calc_excluded = 1, row kept, note added). A row a person edited (TrenchCalcEngine::userEditedFields) is left.
 *  2. TrenchCalcEngine::calculateAndSyncBoq(…, '072'): the trench-generated lines follow (archived, never deleted;
 *     reviewed / manual / owner-decided lines kept by the engine and listed).
 *  3. the auto-prepare lines («استنتاج تلقائي من المرفقات»): lab / VLF → D4; S-01 material lines → the material card's
 *     quantity (D3); others → kept when a stageable card gives the same quantity, else archived.
 *  4. totals recalculated, rules evaluated.
 * Refused (nothing written) when such an order is approved / has a version / a certificate or collection, or a touched
 * line is approved_locked. Gates: #172 = 1,151,528.74 / 77,084.86 and #4 = 4,573,114.02 unchanged, every order outside
 * the set unchanged — else everything is rolled back. The report compares each order with its OLAP labour estimate
 * (olap_work_orders.labor_cost) and names every order more than 30 % above it.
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
use MiPro\Helpers;
use MiPro\OcrService;
use MiPro\PricingService;
use MiPro\RowArchive;
use MiPro\RulesEngine;
use MiPro\SapRepository;
use MiPro\SmartSuggestionEngine;
use MiPro\TrenchCalcEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

// coordinator 2026-12-10: #173 is entirely out of 072 / batch 17 — no archive, no lab flag; it moves in ONE step in batch 17b
// from 2,146,587.40 to the value derived from the signed statement (a partial step would land further from the signed
// 3,347,334.05). The D-173 branch below ($frozen) is kept for 17b and is not reached while #173 is in this set.
const M072_SKIP_ORDERS = [74 => 'مش متقرر (قرار المالك) — التقرير بيوري المحرك هيدي إيه بس', 172 => 'مقاطع رسم مفصّلة + فلوس مقفولة (البوابة)',
    173 => '173 → الدفعة 17b (البيان الموقّع ص5–6)'];
/** Decision D2: the cable count a source gives (order id => [voltage, cables, source]). */
const M072_CABLES = [16 => ['MV', 2, 'قرار D2 (2026-12-10): مقايسة المالك لأمر 16 = 301010214 كابلين متوسط ×1518']];
const M072_GATES = [172 => [1151528.74, 77084.86], 4 => [4573114.02, null], 173 => [2146587.40, 256498.37]];
const M072_SMART_PREFIX = 'استنتاج تلقائي من المرفقات';
const M072_S01_REF = 'ربط رسمي من كشف المواد';
const M072_VLF_CODES = ['311000016', '311000018'];
/** Decision D-173: the order (by wo_number) whose trench rows wait for the signed statement — the engine line removed. */
const M072_D173 = ['252107706' => ['item' => '306010004', 'qty' => 16739.4]];
const M072_D173_MARK = 'يُعاد اشتقاقه من البيان الموقّع ص5–6';
const M072_D173_REASON = 'owner_decision D-173 (2026-12-10): R-07 306010004 ×16,739.4 مالوش مصدر («15.5M» عرض الشارع اتقرا 5م مصان) — يُعاد اشتقاقه من البيان الموقّع ص5–6؛ اتأرشف، مش اتمسح';
/** Decision D-16: the owner's BOQ value of an engine item (by wo_number). */
const M072_D16 = ['252113059' => ['item' => '306010004', 'qty' => 4984.2, 'rule' => 'R-07',
    'formula' => 'مقايسة المالك R2 (D-16): (4 − 0.6) × 1,459 + (1 − 0.6) × 59 = 4,984.2 م2 — «إشتراط فئة أ بعرض 4 متر» (docs/reports/order_252113059_diagnosis.md)']];
const M072_REASON_D16 = 'Phase 1 (D-16): 306010004 = قيمة مقايسة المالك 4,984.2 (قرار المالك) — السطر القديم اتأرشف، مش اتمسح';
const M072_REASON_S01 = 'Phase 1 (D3): كمية S-01 من كارت المواد (UDS الفعلية / بيان المستودع) — السطر القديم اتأرشف';
const M072_REASON_NOSRC = 'Phase 1 (§3a): السطر اتجهّز من استنتاج مالوش إثبات مباشر وبقى اقتراح بس — مالوش مصدر؛ اتأرشف، مش اتمسح';
const M072_REASON_QTY = 'Phase 1: الكارت بيدي كمية تانية — السطر القديم اتأرشف';
const M072_OLAP_FLAG_PCT = 30.0;
const M072_LV_REASON = 'R-07 حسب الدليل §9-3، فئة A';
// coordinator 2026-12-10: the reason of #16 beside the OLAP column
const M072_D16_OLAP_NOTE = 'مقايسة المالك 2021 F49 = 4,984.2 = (4−0.6)×1,459 + (1−0.6)×59؛ قريبة من حزمة المالك 719,661.40';
// coordinator 2026-12-10: #16 306010001 = the owner's 0.6 × 1,518 = 910.8 (docs/reports/order_252113059_diagnosis.md:52,85),
// checked against what the engine gives — reported, never hand-set
const M072_D16_R06 = ['252113059' => ['item' => '306010001', 'qty' => 910.8]];
const M072_BLOCK_NOSRC = 'مانع: عرض/طول الأسفلت بدون مصدر';
// review M-C: #16's street class is the owner's decision D-16 («إشتراط فئة أ»): its AS segment is not «pending»
const M072_CLASS_OWNER = ['252113059' => ' [نوع الشارع: قرار المالك D-16]'];

foreach (['work_orders', 'wo_boq_items', 'wo_boq_items_archive', 'wo_trench_rows', 'wo_trench_rows_archive', 'wo_ocr_results', 'wo_documents', 'audit_events', 'wo_versions', 'wo_financial_lifecycle', 'users', 'olap_work_orders'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

// --- DDL (D4): the exclusion column. Outside the transaction (MySQL commits DDL); a dry-run only lists it (045 pattern)
// Review L3: by design — the column is nullable with no default value, so if the data part below aborts and rolls back,
// the column stays empty on every line and changes no total, no rule and no screen (NULL = counted in the totals)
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
$catalog = new CatalogRepository($pdo);
// review M1: a lab line by its catalog category (LAB_CATEGORY), never by the «307» prefix (307 also holds equipment bases)
$labCache = [];
$isLabVlf = static function (array $b) use ($catalog, &$labCache): bool {
    if (in_array((string)$b['item_code'], M072_VLF_CODES, true)) {
        return true;
    }
    $cid = (int)($b['contract_item_id'] ?? 0);
    if ($cid <= 0) {
        return false;
    }
    if (!array_key_exists($cid, $labCache)) {
        $ci = $catalog->findById($cid);
        $labCache[$cid] = $ci !== null && CatalogRepository::isLabItem($ci);
    }
    return $labCache[$cid];
};
$surfaceOf = static fn(array $row): string => preg_match('/\((AS|NG|T|I|CONC|CP)\)/', (string)($row['notes'] ?? ''), $m) === 1 ? $m[1] : '';
$tagOf = static fn(array $row): string => preg_match('/\[sketch:doc\d+#\d+:[A-Z]+\]/', (string)($row['notes'] ?? ''), $m) === 1 ? $m[0] : '';
$docOfTag = static fn(string $tag): int => preg_match('/doc(\d+)#/', $tag, $m) === 1 ? (int)$m[1] : 0;
$fmtRow = static fn(array $t): string => sprintf('%s · LV %d / MV %d · %s م · مصان %s', $t['street_layer'], $t['lv_cables'], $t['mv_cables'],
    rtrim(rtrim(number_format((float)$t['length_m'], 2, '.', ''), '0'), '.'), (float)$t['protected_width']);
// coordinator 2026-12-10 (source trace, no default width): every value a re-read sketch row gives the engine — the length,
// the protected width, the trench width — traced to its source (document, page, the table cell or the labels, the guide
// rule). A value with no source = blocker: the order is left exactly as it is.
$traceRead = static function (array $oRow, array $read, string $cableSrc) use ($surfaceOf): array {
    $text = strtr((string)$oRow['extracted_text'], ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
    $doc = (int)$oRow['document_id'];
    $sum = [];
    $widthLabel = null;
    foreach (OcrService::sketchItems($text) as $it) {
        $ctx = (string)($it['context'] ?? '');
        if (preg_match('/^(AS|NG|T|I|CONC):\s*([\d.]+)m/', $ctx, $m) === 1) {
            $sum[$m[1]] = (float)$m[2];
        } elseif (preg_match('/^WIDTHS:\s*dominant=([\d.]+)/', $ctx, $m) === 1) {
            $widthLabel = (float)$m[1];
        }
    }
    $labels = [];
    $tablePage = null;
    $widthPage = null;
    foreach (preg_split('/^(?=--- PAGE \d+)/mu', $text) ?: [$text] as $pg) {
        $pno = preg_match('/^--- PAGE (\d+)/u', $pg, $pm) === 1 ? (int)$pm[1] : 1;
        if (preg_match_all('/(?<![\d.])(\d+(?:\.\d+)?)\s*(AS|NG|T|I|CONC)\b/u', $pg, $mm, PREG_SET_ORDER) > 0) {
            foreach ($mm as $x) {
                $labels[$x[2]][] = ['t' => $x[1] . $x[2], 'p' => $pno];
            }
        }
        if ($tablePage === null && OcrService::sketchTable($pg)['dug'] !== null) {
            $tablePage = $pno;
        }
        if ($widthPage === null && preg_match('/(?<![\d.])\d+(?:\.\d+)?\s*M\b/u', $pg) === 1) {
            $widthPage = $pno;
        }
    }
    $table = OcrService::sketchTable($text);
    $rows = [];
    $block = [];
    foreach ($read['rows'] as $rr) {
        $s = $surfaceOf($rr);
        $len = (float)$rr['length_m'];
        $lab = $labels[$s] ?? [];
        $labTxt = $lab === [] ? '' : implode(' + ', array_column($lab, 't')) . ' (ص' . implode('/', array_unique(array_column($lab, 'p'))) . ')';
        if ($s === 'AS' && $table['dug'] !== null && abs($len - (float)$table['dug']) < 0.005) {
            $lenSrc = "المستند {$doc} ص" . ($tablePage ?? 1) . " — خلية الجدول «{$table['dug_text']}» (خلية الأسفلت، M7)" . ($labTxt !== '' ? '؛ العلامات ' . $labTxt . ' = ' . ($sum[$s] ?? 0) : '');
        } elseif (isset($sum[$s]) && abs($len - $sum[$s]) < 0.005) {
            $lenSrc = "المستند {$doc} — العلامات {$labTxt} = {$sum[$s]}";
        } else {
            $lenSrc = '';
            $block[] = "طول {$s} = {$len} م مش من خلية الجدول ولا من مجموع العلامات";
        }
        $pw = (float)$rr['protected_width'];
        $asphalt = str_contains((string)$rr['street_layer'], 'إسفلت');
        if ($pw > 0) {
            if ($widthLabel !== null && abs($widthLabel - $pw) < 0.005) {
                $pwSrc = "المستند {$doc} ص" . ($widthPage ?? 1) . " — علامة العرض «{$pw} M» على الرسم";
            } else {
                $pwSrc = '';
                $block[] = "عرض مصان {$pw} م من غير علامة عرض على الرسم";
            }
        } elseif (TrenchCalcEngine::streetClassPending($rr)) {
            $pwSrc = 'مفيش علامة عرض «N M» ولا ملاحظة تصنيف على الرسم ← نوع الشارع **معلّق** (M-C): مفيش كشط R-07 لحد اختيار المستخدم، ومانع D-18';
        } else {
            $pwSrc = $asphalt ? 'ملاحظة تصنيف رئيسي/فرعي على الرسم ← كشط (1 − عرض الخندق) — الدليل §9-3' : '—';
        }
        $lv = (int)$read['lv'];
        $mv = (int)$read['mv'];
        $tw = round(TrenchCalcEngine::lvWidth($lv) + TrenchCalcEngine::mvWidth($mv), 2);
        if ($lv + $mv === 0) {
            $twSrc = '0 كابل: جهد/عدد الكابل مش مقروء — سؤال للموقع، ومفيش بند حفر من الصف لحد ما يتحدد (الصف مش مستبعد calc_excluded)';
        } elseif (trim($cableSrc) === '') {
            $twSrc = '';
            $block[] = 'جهد/عدد الكابل من غير مصدر';
        } else {
            $twSrc = 'الدليل §9-1: ' . ($lv > 0 ? "منخفض {$lv}" . ($lv <= 3 ? ' (فئة 1–3)' : '') . ' = ' . TrenchCalcEngine::lvWidth($lv) : '')
                . ($mv > 0 ? ($lv > 0 ? ' + ' : '') . "متوسط {$mv} = " . TrenchCalcEngine::mvWidth($mv) : '') . " — الجهد/العدد: {$cableSrc}";
        }
        $rows[] = ['surf' => $s, 'len' => $len, 'len_src' => $lenSrc, 'pw' => $pw, 'pw_src' => $pwSrc, 'tw' => $tw, 'tw_src' => $twSrc,
            'mill' => TrenchCalcEngine::streetClassPending($rr) ? 'معلّق' : ($asphalt && $pw <= 0 ? '1.0 (الدليل §9-3، رئيسي/فرعي)' : ($pw > 0 ? (string)$pw : '—'))];
    }
    return ['doc' => $doc, 'ocr' => (int)$oRow['id'], 'table' => $table['dug_text'], 'rows' => $rows, 'block' => $block];
};
// a note appended to a stored note (VARCHAR(300) on trench rows / 500 on BOQ lines): only when it fits whole
$appendNote = static function (string $note, string $add, int $max): ?string {
    if (str_contains($note, $add)) {
        return null;
    }
    $new = trim($note) === '' ? $add : rtrim($note) . ' · ' . $add;
    return mb_strlen($new) <= $max ? $new : null;
};

$r = ['orders' => [], 'rows' => [], 'rows_out' => [], 'rows_left' => [], 'lines' => [], 'flags' => [], 'kept_human' => [], 'refused' => [], 'deleted_src' => [],
    'missing' => [], 'skip' => [], 'p74' => null, 'trench' => [], 'd173' => [], 'd16' => [], 'marks' => [], 'm2' => [], 'owner_kept' => [],
    'trace' => [], 'blocked' => [], 'd16_r06' => []];
$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);
$trench = new TrenchCalcEngine($pdo, $catalog, $boqRepo);
$ocr = new OcrService($pdo);
$excel = new ExcelParserService($pdo, $catalog, $boqRepo);
$sap = new SapRepository($pdo);
$engine = new SmartSuggestionEngine($pdo, $catalog, $boqRepo, $audit);
$pricing = new PricingService($catalog);
// review M-C: what the owner's class choice would add on the «pending» asphalt segments — main / sub (1 − w) × L on
// 306010004, or مصان with the owner's 2 m milling width (HORUS DEFAULT_WIDTH, OR-32) (2 − w) × L on 306010004 (2021) /
// 306010005 (2026). Report only — nothing is written.
$pendingR07 = static function (array $order, array $rows) use ($pricing): array {
    $year = CatalogRepository::detectPriceYear($order);
    $out = ['n' => 0, 'm' => 0.0, 'main_q' => 0.0, 'main_c' => 0.0, 'prot_q' => 0.0, 'prot_c' => 0.0];
    $price = [];
    foreach (TrenchCalcEngine::calcRows($rows) as $t) {
        if (!TrenchCalcEngine::streetClassPending($t) || (float)$t['length_m'] <= 0) {
            continue;
        }
        $w = round(TrenchCalcEngine::lvWidth((int)$t['lv_cables']) + TrenchCalcEngine::mvWidth((int)$t['mv_cables']), 2);
        $len = (float)$t['length_m'];
        $out['n']++;
        $out['m'] = round($out['m'] + $len, 2);
        foreach (['main' => ['306010004', 1.0], 'prot' => [$year === 2021 ? '306010004' : '306010005', TrenchCalcEngine::OWNER_DEFAULT_PROTECTED_WIDTH]] as $k => [$code, $width]) {
            if ($w <= 0 || $width <= $w) {
                continue;
            }
            $q = round(($width - $w) * $len, 2);
            $price[$code] ??= (float)($pricing->resolveItemForOrder($code, $order, "بند عقد موحد {$code}", 'M2')['contractor_price'] ?? 0);
            $out[$k . '_q'] = round($out[$k . '_q'] + $q, 2);
            $out[$k . '_c'] = round($out[$k . '_c'] + $q * $price[$code], 2);
        }
    }
    return $out;
};
$changedOrders = [];
$flagSums = []; // dry-run without the column: the D4 sums measured, not written
$olap = [];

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
    $olapStmt = $pdo->prepare('SELECT labor_cost FROM olap_work_orders WHERE wo_number = :n ORDER BY imported_at DESC LIMIT 1');

    $rules = new RulesEngine($pdo);
    foreach ($orders as $woId => $order) {
        $woType = (string)($order['wo_type'] ?? '');
        $woNumber = trim((string)$order['wo_number']);
        $frozen = isset(M072_D173[$woNumber]); // D-173: rows / excavation lines wait for the signed statement
        $before = $linesOf($woId);
        $touched = false;
        $ocrRows = $ocr->listByOrder($woId); // D5: active attachments only
        $olapStmt->execute([':n' => $woNumber]);
        $lab = $olapStmt->fetchColumn();
        $olap[$woId] = $lab === false || $lab === null ? null : round((float)$lab, 2);

        if ($frozen) {
            // ---- D-173: the R-07 line archived as an owner decision; rows and other excavation lines only marked
            $d = M072_D173[$woNumber];
            foreach ($before as $b) {
                if ((string)$b['item_code'] === $d['item'] && str_starts_with((string)$b['source_ref'], TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF)
                    && abs((float)$b['quantity'] - $d['qty']) < 0.0005 && !TrenchCalcEngine::isHumanDecidedBoqRow($b)) {
                    $row = $boqRepo->archiveItem($woId, (int)$b['id'], M072_D173_REASON, $ownerId, '072');
                    if ($row === null) {
                        throw new RuntimeException("order {$woId} line #{$b['id']} was not archived.");
                    }
                    $audit->log($woId, 'data.row_archived', $ownerId, 'admin',
                        array_intersect_key($row, array_flip(['id', 'item_code', 'description', 'unit', 'quantity', 'contractor_unit_price', 'consultant_unit_price', 'contractor_line_total', 'consultant_line_total', 'source', 'source_ref'])),
                        ['table' => 'wo_boq_items', 'archived_to' => RowArchive::archiveTableOf('wo_boq_items'), 'original_id' => (int)$b['id'], 'migration' => '072'], M072_D173_REASON);
                    $r['d173'][] = ['order' => $woId, 'id' => (int)$b['id'], 'code' => $d['item'], 'qty' => (float)$b['quantity'], 'c' => (float)$row['contractor_line_total'], 's' => (float)$row['consultant_line_total']];
                    $touched = true;
                }
            }
            foreach ($trench->listTrenchRows($woId) as $t) {
                $nn = TrenchCalcEngine::isAutoExtracted($t) ? $appendNote((string)$t['notes'], M072_D173_MARK, 300) : null;
                if ($nn !== null) {
                    $pdo->prepare('UPDATE wo_trench_rows SET notes = :n WHERE id = :id AND work_order_id = :wo')->execute([':n' => $nn, ':id' => (int)$t['id'], ':wo' => $woId]);
                    $r['marks'][] = "#{$woId} صف حفر {$t['id']} ({$surfaceOf($t)}): " . M072_D173_MARK;
                    $touched = true;
                }
            }
            foreach ($linesOf($woId) as $b) {
                $nn = str_starts_with((string)$b['source_ref'], TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF) ? $appendNote((string)$b['notes'], M072_D173_MARK, 500) : null;
                if ($nn !== null) {
                    $pdo->prepare('UPDATE wo_boq_items SET notes = :n, updated_at = updated_at WHERE id = :id AND work_order_id = :wo')->execute([':n' => $nn, ':id' => (int)$b['id'], ':wo' => $woId]);
                    $r['marks'][] = "#{$woId} سطر {$b['id']} ({$b['item_code']} ×{$b['quantity']}): " . M072_D173_MARK;
                    $touched = true;
                }
            }
        }

        // ---- 1. the sketch trench rows read again (updated in place)
        $edited = $trench->userEditedFields($woId);
        $autoRows = $frozen ? [] : array_values(array_filter($trench->listTrenchRows($woId), static fn(array $t): bool => TrenchCalcEngine::isAutoExtracted($t) && empty($t['calc_excluded'])));
        if ($autoRows !== []) {
            [$cVolt, $cCount, $cSrc] = M072_CABLES[$woId] ?? [null, 0, ''];
            $read = null;
            $readDoc = 0;
            $readOcr = null;
            $taggedDoc = $docOfTag($tagOf($autoRows[0]));
            // Review L5: rows tagged with their document are read from that document only; untagged rows (written before
            // the tag existed) are read from the newest active OCR row that yields trench rows ($ocrRows is newest first,
            // active documents only). Risk: if those rows came from another (older) sketch of the order, they are re-read
            // from the newest one. The report names the document each order was read from (section «قراءة الكروكي») to check
            foreach ($ocrRows as $oRow) {
                if ($taggedDoc > 0 && (int)$oRow['document_id'] !== $taggedDoc) {
                    continue;
                }
                $res = OcrService::trenchRowsFromOcr($oRow, $woType, $cVolt === null ? 0 : $cCount);
                if ($cVolt !== null && $res['voltage'] === null) { // a source gave the voltage the drawing name does not state
                    $tbl = OcrService::sketchTable((string)$oRow['extracted_text'])['dug'];
                    $res = OcrService::suggestTrenchRows(OcrService::sketchItems(strtr((string)$oRow['extracted_text'], ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'])), $cVolt, $cCount, $tbl, $cSrc)
                        + ['voltage' => $cVolt, 'voltage_evidence' => $cSrc, 'table_asphalt' => $tbl];
                }
                if ($res['rows'] !== []) {
                    $read = $res;
                    $readDoc = (int)$oRow['document_id'];
                    $readOcr = $oRow;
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
                $tr = $traceRead($readOcr, $read, $cVolt !== null ? $cSrc : (string)$read['voltage_evidence']);
                if ($tr['block'] !== []) {
                    // coordinator 2026-12-10: a length / width with no source — the order is left exactly as it is
                    $r['blocked'][] = ['order' => $woId, 'wo_number' => (string)$order['wo_number'], 'why' => $tr['block'], 'trace' => $tr];
                    continue;
                }
                $r['trace'][$woId] = $tr + ['lines' => []];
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
                    // batch 27 (migration 082): a row the drawing's own table split by surface (guide v2 p3 check 1) is read
                    // from the table cells, which the stored text does not carry — never re-read here
                    if (str_contains((string)$t['notes'], OcrService::TABLE_SPLIT_MARK)) {
                        $r['rows_left'][] = "#{$woId} صف {$tid}: اتقسم بجدول المخطط (082، دليل v2 ص3 ضابط 1) — زي ما هو";
                        continue;
                    }
                    $surf = $surfaceOf($t);
                    $src = ($surf !== '' && $surf !== 'CP' && !isset($usedSurf[$surf])) ? ($readBySurf[$surf] ?? null) : null;
                    if ($surf !== '') {
                        $usedSurf[$surf] = true;
                    }
                    if ($src === null) {
                        // H1: no excavation in the current reading (CP = pulled in an existing duct, or a surface the reading
                        // no longer has) — never rewritten as excavation: the row stays (created_at, notes, flags), out of
                        // the calculation
                        $why = $surf === 'CP' ? 'CP = سحب الكابل في ماسورة قائمة، مفيش حفر' : 'السطح ' . ($surf !== '' ? $surf : '؟') . ' مش في قراءة الكروكي الحالية';
                        $trench->setCalcExcluded($woId, $tid, true);
                        $nn = $appendNote((string)$t['notes'], 'Phase 1 (H1): ' . $why . ' — برّه الحساب', 300);
                        if ($nn !== null) {
                            $pdo->prepare('UPDATE wo_trench_rows SET notes = :n WHERE id = :id AND work_order_id = :wo')->execute([':n' => $nn, ':id' => $tid, ':wo' => $woId]);
                        }
                        $audit->log($woId, 'data.trench_row_excluded', $ownerId, 'admin', ['row_id' => $tid, 'calc_excluded' => 0],
                            ['row_id' => $tid, 'calc_excluded' => 1, 'length_m' => (float)$t['length_m'], 'migration' => '072'], 'Phase 1 (H1): ' . $why);
                        $r['rows_out'][] = ['order' => $woId, 'id' => $tid, 'surf' => $surf, 'b' => $fmtRow($t), 'why' => $why];
                        $touched = true;
                        continue;
                    }
                    $new = [
                        'street_layer'    => (string)$src['street_layer'],
                        'soil_type'       => (string)$t['soil_type'], // the stored soil stays (066)
                        'lv_cables'       => (int)$read['lv'],
                        'mv_cables'       => (int)$read['mv'],
                        'length_m'        => (float)$src['length_m'],
                        'protected_width' => (float)$src['protected_width'],
                        'use_paver'       => (int)$src['use_paver'],
                        'tile_width'      => (float)$src['tile_width'],
                        'tile_type'       => (string)$src['tile_type'],
                        // review M-C: the owner's class decision (D-16) replaces the «pending» mark on that order only
                        'notes'           => trim((isset(M072_CLASS_OWNER[$woNumber]) && TrenchCalcEngine::streetClassPending($src)
                            ? trim(str_replace(TrenchCalcEngine::STREET_CLASS_PENDING, '', (string)$src['notes'])) . M072_CLASS_OWNER[$woNumber]
                            : (string)$src['notes']) . ' ' . $tagOf($t)),
                    ];
                    $same = (string)$t['street_layer'] === $new['street_layer'] && (int)$t['lv_cables'] === $new['lv_cables'] && (int)$t['mv_cables'] === $new['mv_cables']
                        && abs((float)$t['length_m'] - $new['length_m']) < 0.005 && abs((float)$t['protected_width'] - $new['protected_width']) < 0.005
                        && (int)$t['use_paver'] === $new['use_paver'] && abs((float)$t['tile_width'] - $new['tile_width']) < 0.005
                        && (string)$t['tile_type'] === $new['tile_type'] && trim((string)$t['notes']) === $new['notes'];
                    if ($same) {
                        continue;
                    }
                    // review H1 / M3: updated in place — created_at (V-46), curbs, source columns and flags stay
                    $trench->updateTrenchRow($woId, $tid, $new);
                    $audit->log($woId, 'data.trench_row_reread', $ownerId, 'admin',
                        array_intersect_key($t, array_flip(['id', 'street_layer', 'soil_type', 'lv_cables', 'mv_cables', 'length_m', 'protected_width', 'use_paver', 'tile_width', 'tile_type', 'notes'])),
                        ['row_id' => $tid, 'migration' => '072'] + array_diff_key($new, ['notes' => true]), 'Phase 1 (D1/D2): صف الكروكي اتقرا تاني بالقارئ المصلّح (تحديث في مكانه)');
                    $r['rows'][] = ['order' => $woId, 'id' => $tid, 'surf' => $surf, 'b' => $fmtRow($t), 'a' => $fmtRow($new),
                        'src' => "المستند {$readDoc} — " . ($read['voltage_evidence'] !== '' ? $read['voltage_evidence'] : 'الجهد مش مقروء') . ($read['table_asphalt'] !== null && $surf === 'AS' ? " — جدول «حفرية {$read['table_asphalt']}م» (خلية الأسفلت)" : '')];
                    $touched = true;
                }
            }
        }

        // ---- D-16: the owner's BOQ value of an engine item, written as an owner-decided engine line (kept by the sync)
        if (!$frozen && isset(M072_D16[$woNumber]) && $trench->listTrenchRows($woId) !== []) {
            $d = M072_D16[$woNumber];
            $cur = array_values(array_filter($linesOf($woId), static fn(array $b): bool => (string)$b['item_code'] === $d['item']
                && str_starts_with((string)$b['source_ref'], TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF)));
            $done = array_filter($cur, static fn(array $b): bool => TrenchCalcEngine::isHumanDecidedBoqRow($b));
            if ($done === []) {
                $was = [];
                foreach ($cur as $b) {
                    $row = $boqRepo->archiveItem($woId, (int)$b['id'], M072_REASON_D16, $ownerId, '072');
                    if ($row === null) {
                        throw new RuntimeException("order {$woId} line #{$b['id']} was not archived.");
                    }
                    $audit->log($woId, 'data.row_archived', $ownerId, 'admin',
                        array_intersect_key($row, array_flip(['id', 'item_code', 'description', 'unit', 'quantity', 'contractor_unit_price', 'consultant_unit_price', 'contractor_line_total', 'consultant_line_total', 'source', 'source_ref'])),
                        ['table' => 'wo_boq_items', 'archived_to' => RowArchive::archiveTableOf('wo_boq_items'), 'original_id' => (int)$b['id'], 'migration' => '072'], M072_REASON_D16);
                    $was[] = (int)$b['id'] . ' ×' . (float)$b['quantity'];
                }
                $res = $pricing->resolveItemForOrder($d['item'], $order, "بند عقد موحد {$d['item']}", 'M');
                $newId = $boqRepo->addItem($woId, [
                    'contract_item_id'      => $res['catalog_id'],
                    'item_code'             => $res['target_code'],
                    'description'           => $res['description'] ?? "بند عقد موحد {$d['item']}",
                    'unit'                  => $res['unit'] ?? 'M2',
                    'quantity'              => $d['qty'],
                    'contractor_unit_price' => $res['contractor_price'],
                    'consultant_unit_price' => $res['consultant_price'],
                    'source'                => 'rules',
                    'source_ref'            => TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF . ' ' . $d['rule'] . ' ' . TrenchCalcEngine::OWNER_DECISION_MARK . ' D-16]',
                    'notes'                 => "[{$d['rule']}] " . $d['formula'],
                ], $ownerId);
                $r['d16'][] = ['order' => $woId, 'old' => $was === [] ? '—' : implode('، ', $was), 'new' => $newId, 'code' => (string)$res['target_code'], 'qty' => $d['qty'], 'price' => $res['contractor_price']];
                $touched = true;
            }
        }

        // ---- 2. the trench-generated lines follow the rows (reviewed / manual / owner-decided lines kept by the engine)
        if (!$frozen && $trench->listTrenchRows($woId) !== [] && ($touched || $autoRows !== []) && $trench->boqSyncPlan($woId)['differs']) {
            $sync = $trench->calculateAndSyncBoq($woId, $ownerId, '072');
            $touched = true;
            foreach ($sync['manual_kept'] ?? [] as $mk) {
                if (!empty($mk['differs'])) {
                    $r['owner_kept'][] = "#{$woId} سطر {$mk['row_id']} ({$mk['item_code']}): المحفوظ " . $mk['quantity'] . ' — المحرك ' . $mk['engine_quantity'] . ' (V-47)';
                }
            }
        }

        // ---- 3. the auto-prepare lines
        $now = $linesOf($woId);
        $smart = array_values(array_filter($now, static fn(array $b): bool => str_starts_with((string)$b['source_ref'], M072_SMART_PREFIX) && (string)$b['verification_state'] === 'auto_extracted'));
        if ($smart !== []) {
            // review M2: a line a person counted back («+», audit boq.counted_again) is never excluded again
            $countedAgain = $boqRepo->countedAgainItemIds($woId);
            $smartIds = array_flip(array_map('intval', array_column($smart, 'id')));
            $others = array_values(array_filter($boqRepo->listByOrder($woId), static fn(array $b): bool => !isset($smartIds[(int)$b['id']])));
            $cards = $engine->buildSuggestions($order, $others, $excel->listMaterials($woId), $sap->listByWoNumber($woNumber),
                TrenchCalcEngine::calcRows($trench->listTrenchRows($woId)), $ocrRows);
            $cardBy = [];
            foreach ($cards as $c) {
                $cardBy[(string)$c['item_code']] ??= $c;
            }
            $stageable = array_column(\MiPro\BoqPreparationService::stageable($cards), null, 'item_code');
            $labCert = [];
            foreach ($ocrRows as $oRow) {
                foreach ((json_decode((string)($oRow['extracted_items_json'] ?? '[]'), true) ?: []) as $it) {
                    // review L5 — known limit: the engine reads lab certificates only (OcrService LAB_CERT:, the 3070xxxxx
                    // codes; SmartSuggestionEngine reads the same context). There is no VLF / PD test-certificate reader
                    // in the engine, so a VLF / PD line (311000016 / 311000018 / 310000020 / 310000023) is never «with a
                    // certificate» here: it goes out of the totals with «مضافة سابقاً بدون شهادة» and a person counts it
                    // back with «+» once the certificate is attached (the report names this limit)
                    if (preg_match('/^LAB_CERT:\s*(3070\d{5})=(\d+)/', (string)($it['context'] ?? ''), $lm) === 1) {
                        $labCert[$lm[1]] = (float)$lm[2];
                    }
                }
            }
            foreach ($smart as $b) {
                $code = (string)$b['item_code'];
                $bid = (int)$b['id'];
                if ($isLabVlf($b)) {
                    if (isset($labCert[$code])) {
                        $r['lines'][] = ['order' => $woId, 'id' => $bid, 'code' => $code, 'b' => (float)$b['quantity'], 'a' => (float)$b['quantity'], 'c' => 0.0, 'why' => 'شهادة مختبر على الأمر: ' . $labCert[$code] . ' — زي ما هو (D4)', 'src' => 'LAB_CERT'];
                        continue;
                    }
                    if (trim((string)($b[$col] ?? '')) !== '') {
                        continue; // already out of the totals (any reason) — never touched again (M2)
                    }
                    if (isset($countedAgain[$bid])) {
                        $r['m2'][] = "#{$woId} سطر {$bid} ({$code} ×{$b['quantity']}): شخص رجّعه للإجمالي بـ «+» — زي ما هو";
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
                if ($frozen) {
                    // D-173 (coordinator 2026-12-10): no S-01 on #173 — the signed statement (13,262 m laid) governs its
                    // executed quantities and the warehouse «issued» figure never replaces a laid quantity; its material
                    // lines stay exactly as they are, marked, and go in the next batch with the excavation
                    $nn = $appendNote((string)$b['notes'], M072_D173_MARK, 500);
                    if ($nn !== null) {
                        $pdo->prepare('UPDATE wo_boq_items SET notes = :n, updated_at = updated_at WHERE id = :id AND work_order_id = :wo')->execute([':n' => $nn, ':id' => $bid, ':wo' => $woId]);
                        $r['marks'][] = "#{$woId} سطر {$bid} ({$code} ×{$b['quantity']}): " . M072_D173_MARK;
                        $touched = true;
                    }
                    $r['rows_left'][] = "#{$woId} سطر {$bid} ({$code} ×{$b['quantity']}): D-173 — زي ما هو (" . M072_D173_MARK . ')';
                    continue;
                }
                $useCard = $isS01 ? ($cardIsS01 ? $card : null) : ($stageable[$code] ?? null);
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
        // idempotency (run_tests checksum gate): recalculateTotals writes work_orders.updated_at every time — only after a
        // write of this run on the order; a re-run with nothing to do writes nothing
        if ($touched) {
            $boqRepo->recalculateTotals($woId);
        }
        $after = $linesOf($woId);
        if (isset($r['trace'][$woId])) {
            // the excavation / asphalt lines the trench rows give (new in this run or kept), each with the engine's formula
            $beforeIds = array_flip(array_map('intval', array_column($before, 'id')));
            $acc = TrenchCalcEngine::accumulate(TrenchCalcEngine::dedupeAutoRows($trench->listTrenchRows($woId))['rows'], CatalogRepository::detectPriceYear($order));
            foreach ($after as $l) {
                $code = (string)$l['item_code'];
                if (!str_starts_with((string)$l['source_ref'], TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF) || !preg_match('/^30(1|6)/', $code)) {
                    continue;
                }
                $r['trace'][$woId]['lines'][] = ['id' => (int)$l['id'], 'code' => $code, 'qty' => (float)$l['quantity'], 'new' => !isset($beforeIds[(int)$l['id']]),
                    'formula' => TrenchCalcEngine::isHumanDecidedBoqRow($l) ? 'قرار مالك: ' . mb_substr((string)$l['source_ref'], mb_strlen(TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF)) : implode(' + ', $acc[$code]['formulas'] ?? ['—'])];
            }
        }
        if (isset(M072_D16_R06[$woNumber])) {
            $want = M072_D16_R06[$woNumber];
            $got = round(array_sum(array_map(static fn(array $l): float => (float)$l['quantity'], array_filter($after, static fn(array $l): bool => (string)$l['item_code'] === $want['item']))), 3);
            $was = round(array_sum(array_map(static fn(array $l): float => (float)$l['quantity'], array_filter($before, static fn(array $l): bool => (string)$l['item_code'] === $want['item']))), 3);
            $r['d16_r06'][] = ['order' => $woId, 'code' => $want['item'], 'was' => $was, 'got' => $got, 'owner' => $want['qty'], 'ok' => abs($got - $want['qty']) < 0.0005];
        }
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
        $missing = \MiPro\BoqPreparationService::missingSources($ocrRows, $excel->listMaterials($woId), $trench->listTrenchRows($woId), count($sap->listByWoNumber($woNumber)));
        if ($frozen) {
            $missing[] = 'عدد الكابلات وأطوال المقاطع: ' . M072_D173_MARK . ' (دفعة لاحقة)';
        }
        if ($missing !== []) {
            $r['missing'][] = "#{$woId}: " . implode('، ', $missing);
        }
        foreach ($after as $l) {
            if (in_array((string)$l['verification_state'], ['user_reviewed'], true) || in_array((string)$l['source'], ['manual'], true) || str_contains((string)$l['source_ref'], 'owner_decision')) {
                $r['kept_human'][] = "#{$woId} سطر {$l['id']} ({$l['item_code']} ×{$l['quantity']}, {$l['verification_state']}, " . mb_substr((string)$l['source_ref'], 0, 50) . ') — زي ما هو';
            }
        }
        $r['orders'][] = ['id' => $woId, 'wo_number' => (string)$order['wo_number'], 'type' => $woType, 'before' => $totalsBefore[$woId], 'after' => $tNow, 'diff' => $diff, 'touched' => $touched,
            'olap' => $olap[$woId] ?? null, 'voltage' => $r['trench'][$woId]['voltage'] ?? null, 'frozen' => $frozen,
            'pending' => $pendingR07($order, $trench->listTrenchRows($woId))];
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
        // a gated order this run did not move passes: 072 is live (batch 17) and a later batch moved #173 on purpose
        // (batch 19 / 074: 3,347,334.05 / 401,680.08 from the signed statement), so a re-run on a newer golden only
        // has to leave it as it is; the target values still bind any run that changes the order.
        if (($totalsBefore[$gid] ?? null) === $totalsAfter[$gid]) {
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
             'trench_rows' => array_map(static fn(array $x): array => ['order' => $x['order'], 'id' => $x['id']], $r['rows']),
             'trench_rows_excluded' => array_map(static fn(array $x): array => ['order' => $x['order'], 'id' => $x['id'], 'surface' => $x['surf']], $r['rows_out']),
             'd173_archived' => array_map(static fn(array $x): array => ['order' => $x['order'], 'id' => $x['id'], 'item_code' => $x['code']], $r['d173']),
             'd16' => $r['d16'],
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

$changed = count($r['rows']) + count($r['rows_out']) + count(array_filter($r['lines'], static fn(array $l): bool => $l['src'] !== 'LAB_CERT')) + count($r['flags'])
    + count($r['d173']) + count($r['d16']) + count($r['marks']) + count($dryRun ? $ddl : []);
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
        '## الأوامر (قبل ← بعد) ومقارنتها بتقدير العمالة في أولاب (`olap_work_orders.labor_cost`)', '',
        '«المقاول بعد» من غير كشط R-07 على المقاطع اللي نوع شارعها معلّق (M-C). «R-07 معلّق» = اللي هيضيفه اختيار المالك: رئيسي/فرعي (1 − عرض الخندق) × الطول، أو مصان بعرض الكشط 2م (افتراض المالك لو اختار مصان، HORUS DEFAULT_WIDTH / OR-32).', '',
        '| الأمر | الرقم | النوع | المقاول قبل | المقاول بعد | الاستشاري قبل | الاستشاري بعد | التغيير | R-07 معلّق | أولاب العمالة | الفرق عن أولاب قبل | الفرق عن أولاب بعد | ملاحظة |',
        '|---:|---|---|---:|---:|---:|---:|---:|---|---:|---:|---:|---|'];
    $overOlap = [];
    $gapTxt = static function (float $v, ?float $olapV) use ($n): string {
        if ($olapV === null || $olapV <= 0) {
            return '—';
        }
        return $n($v - $olapV) . ' (' . ($v - $olapV >= 0 ? '+' : '') . round(($v - $olapV) / $olapV * 100, 1) . '%)';
    };
    foreach ($r['orders'] as $o) {
        $pct = $o['before'][0] > 0 ? round(($o['after'][0] - $o['before'][0]) / $o['before'][0] * 100, 1) . '%' : '—';
        $ol = $o['olap'];
        $note = [];
        if ($ol !== null && $ol > 0 && $o['after'][0] > $ol * (1 + M072_OLAP_FLAG_PCT / 100)) {
            $note[] = '**فوق أولاب بأكتر من ' . (int)M072_OLAP_FLAG_PCT . '%**';
            $overOlap[] = "#{$o['id']} ({$o['wo_number']}): " . $n($o['after'][0]) . ' مقابل ' . $n($ol) . ' (+' . round(($o['after'][0] - $ol) / $ol * 100, 1) . '%)';
        }
        $pd = $o['pending'];
        if ($pd['n'] > 0) {
            $note[] = 'مانع D-18: نوع الشارع (مصان/رئيسي) بدون مصدر — اختار لكل مقطع';
        } elseif (($o['voltage'] ?? null) === 'LV' && $o['after'][0] > $o['before'][0] + 0.005) {
            $note[] = 'الزيادة: ' . M072_LV_REASON . ' (مقبولة)';
        }
        $pdTxt = $pd['n'] === 0 ? '—' : "{$pd['n']} مقطع {$pd['m']} م: رئيسي/فرعي {$pd['main_q']} م2 = +" . $n($pd['main_c']) . " · مصان (افتراض المالك لو اختار مصان، 2م) {$pd['prot_q']} م2 = +" . $n($pd['prot_c']);
        if ($o['frozen']) {
            $note[] = 'D-173: ' . M072_D173_MARK;
        }
        if (array_filter($r['d16'], static fn(array $x): bool => $x['order'] === $o['id']) !== [] || isset(M072_D16[$o['wo_number']])) {
            $note[] = 'D-16: ' . M072_D16_OLAP_NOTE;
        }
        $L[] = "| {$o['id']} | {$o['wo_number']} | {$o['type']} | {$n($o['before'][0])} | {$n($o['after'][0])} | {$n($o['before'][1])} | {$n($o['after'][1])} | {$pct} | {$pdTxt} | "
            . ($ol === null ? '—' : $n($ol)) . ' | ' . $gapTxt($o['before'][0], $ol) . ' | ' . $gapTxt($o['after'][0], $ol) . ' | ' . implode(' · ', $note) . ' |';
    }
    $L[] = '';
    $L[] = '**فوق تقدير أولاب بأكتر من ' . (int)M072_OLAP_FLAG_PCT . '% بعد الاشتقاق:** ' . ($overOlap === [] ? 'مفيش.' : implode(' · ', $overOlap));
    $L[] = '';
    $L[] = '## D-173 (#173) و D-16 (#16)';
    $L[] = '';
    foreach ($r['d173'] as $x) {
        $L[] = "- #{$x['order']} سطر {$x['id']} ({$x['code']} ×{$x['qty']} = {$n($x['c'])} / {$n($x['s'])}) اتأرشف كقرار مالك — المحرك ما يكتبوش تاني طول ما صفوف الحفر زي ما هي (TrenchCalcEngine::ownerRemovedItems).";
    }
    foreach ($r['d16'] as $x) {
        $L[] = "- #{$x['order']} {$x['code']}: القديم ({$x['old']}) اتأرشف، والجديد سطر {$x['new']} = {$x['qty']} × {$n($x['price'])} — قرار مالك (D-16) المحرك بيسيبه (V-47 بيوري قيمة المحرك).";
    }
    foreach (array_merge($r['marks'], $r['owner_kept']) as $x) {
        $L[] = '- ' . $x;
    }
    if ($r['d173'] === [] && $r['d16'] === [] && $r['marks'] === [] && $r['owner_kept'] === []) {
        $L[] = '- مفيش (اتعمل في تشغيل قبل كده).';
    }
    foreach ($r['d16_r06'] as $x) {
        $L[] = "- #{$x['order']} {$x['code']}: كان {$x['was']} — المحرك بيدي دلوقتي **{$x['got']}** — المالك 0.6 × 1,518 = {$x['owner']} (docs/reports/order_252113059_diagnosis.md:52,85): "
            . ($x['ok'] ? 'مطابق.' : '**مش مطابق — محتاج مراجعة (ما اتحطش بالإيد)**');
    }
    $L[] = '';
    // review M-C: live orders OUTSIDE this batch that already carry an engine 306010004 line (rules, auto_extracted) from
    // asphalt segments with no «N M» width mark — report only, nothing written
    $L[] = '## أوامر برّه الدفعة عليها كشط R-07 (306010004) من مقاطع من غير علامة عرض (تقرير بس — مفيش تغيير)';
    $L[] = '';
    $L[] = '| الأمر | الرقم | سطر 306010004 | المقاطع الرئيسي/الفرعي من غير علامة عرض | مصدر الصفوف |';
    $L[] = '|---:|---|---:|---|---|';
    $outside = $pdo->query("SELECT b.work_order_id, w.wo_number, ROUND(SUM(b.quantity), 3) q FROM wo_boq_items b JOIN work_orders w ON w.id = b.work_order_id AND w.deleted_at IS NULL
        WHERE b.item_code = '306010004' AND b.source = 'rules' AND b.verification_state = 'auto_extracted' AND b.source_ref LIKE " . $pdo->quote(TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF . '%') . "
        GROUP BY b.work_order_id, w.wo_number ORDER BY b.work_order_id")->fetchAll(PDO::FETCH_ASSOC);
    $nOut = 0;
    foreach ($outside as $ob) {
        $oid = (int)$ob['work_order_id'];
        if (isset($set[$oid])) {
            continue;
        }
        $segs = array_values(array_filter(TrenchCalcEngine::calcRows($trench->listTrenchRows($oid)), static fn(array $t): bool => (string)$t['street_layer'] === 'إسفلتي رئيسي / فرعي'
            && (float)$t['protected_width'] <= 0));
        if ($segs === []) {
            continue;
        }
        $nOut++;
        $auto = count(array_filter($segs, static fn(array $t): bool => TrenchCalcEngine::isAutoExtracted($t)));
        $L[] = "| {$oid} | {$ob['wo_number']} | {$ob['q']} | " . count($segs) . ' مقطع = ' . array_sum(array_map(static fn(array $t): float => (float)$t['length_m'], $segs)) . ' م | '
            . ($auto === count($segs) ? 'قارئ الكروكي' : ($auto === 0 ? 'إدخال / استيراد (مش القارئ)' : "{$auto} من القارئ والباقي إدخال")) . ' |';
    }
    if ($nOut === 0) {
        $L[] = '| — | — | — | مفيش | — |';
    }
    $L[] = '';
    $L[] = '**حد معروف (L5):** المحرك بيقرا شهادات المختبر بس (`LAB_CERT:` لأكواد 3070xxxxx). مفيش قارئ لشهادات اختبارات VLF / PD، فسطر VLF / PD عمره ما بيتعرف إن ليه شهادة هنا: بيطلع برّه الإجمالي «مضافة سابقاً بدون شهادة»، وبيرجع بـ «+» لما الشهادة تترفق.';
    $L[] = '';
    // third review of p1 (MEDIUM 3): stated here, not changed in batch 17
    $L[] = '**مؤجّل للدفعة 17b (#173):** عرض الشارع المصان 5 م على #173 جاي من «15.5M»، وده متصنّف عرض شارع (drawing_width) مش علامة عرض مصان. ما اتغيّرش في الدفعة 17 (#173 برّه 072)، والدفعة 17b لازم تراجعه على المستخلص الموقّع (ص 5-6).';
    $L[] = '';
    $L[] = '## تتبّع المصدر: الطول والعرض لكل صف كروكي اتقرا (من غير عرض افتراضي)';
    $L[] = '';
    $L[] = '**أوامر مستبعدة بمانع (زي ما هي، مفيش تغيير):** ' . ($r['blocked'] === [] ? 'مفيش.' : implode(' · ', array_map(static fn(array $b): string => "#{$b['order']} ({$b['wo_number']}): " . M072_BLOCK_NOSRC . ' — ' . implode('؛ ', $b['why']), $r['blocked'])));
    $L[] = '';
    foreach ($r['trace'] as $wid => $t) {
        $L[] = "### #{$wid} — المستند {$t['doc']} (OCR {$t['ocr']}) — خلية الجدول: " . ($t['table'] !== null ? "«{$t['table']}»" : 'مفيش');
        $L[] = '';
        $L[] = '| السطح | الطول المستخدم | مصدر الطول | العرض المصان | مصدره | عرض الخندق | مصدره | عرض الكشط |';
        $L[] = '|---|---:|---|---:|---|---:|---|---|';
        foreach ($t['rows'] as $x) {
            $L[] = "| {$x['surf']} | {$x['len']} | {$x['len_src']} | {$x['pw']} | {$x['pw_src']} | {$x['tw']} | {$x['tw_src']} | {$x['mill']} |";
        }
        $L[] = '';
        foreach ($t['lines'] as $x) {
            $L[] = "- سطر {$x['id']} {$x['code']} = {$x['qty']}" . ($x['new'] ? ' (جديد في التشغيل ده)' : '') . ": {$x['formula']}";
        }
        $L[] = '';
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
    $L[] = '## صفوف الحفر اللي اتقرت تاني — اتحدّثت في مكانها (' . count($r['rows']) . ')';
    $L[] = '';
    $L[] = '| الأمر | الصف | السطح | قبل | بعد | المصدر |';
    $L[] = '|---:|---:|---|---|---|---|';
    foreach ($r['rows'] as $x) {
        $L[] = "| {$x['order']} | {$x['id']} | {$x['surf']} | {$x['b']} | {$x['a']} | {$x['src']} |";
    }
    $L[] = '';
    $L[] = '## صفوف من غير حفر في القراءة الحالية — برّه الحساب، الصف زي ما هو (H1) (' . count($r['rows_out']) . ')';
    $L[] = '';
    foreach ($r['rows_out'] as $x) {
        $L[] = "- #{$x['order']} صف {$x['id']} ({$x['surf']}): {$x['b']} — {$x['why']}";
    }
    if ($r['rows_out'] === []) {
        $L[] = '- مفيش.';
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
    foreach (array_merge($r['rows_left'], $r['m2'], array_values(array_unique($r['kept_human']))) as $x) {
        $L[] = '- ' . $x;
    }
    if ($r['rows_left'] === [] && $r['m2'] === [] && $r['kept_human'] === []) {
        $L[] = '- مفيش.';
    }
    $L[] = '';
    $L[] = '## قراءة الكروكي لكل أمر';
    $L[] = '';
    foreach ($r['trench'] as $wid => $t) {
        $L[] = "- #{$wid}: المستند {$t['doc']} — الجهد " . ($t['voltage'] ?? 'مش مقروء (سؤال للموقع)') . ($t['evidence'] !== '' ? " ({$t['evidence']})" : '') . ($t['table'] !== null ? " — جدول «حفرية {$t['table']}م» (خلية الأسفلت، M7)" : '');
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
