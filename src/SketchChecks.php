<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * Sketch-reading checks, ported from the owner's projects (docs/knowledge_harvest_other_projects_2026-12-09.md #14,
 * docs/knowledge_harvest_horus_maqawelona_2026-12-09.md §5.2). Every failing check is a tier-B WARNING on the order
 * (rules V-53..V-57, registered by migration 046). A check only reads: it never writes, never changes a quantity, never
 * picks a number for the user — it says what differs and where to look («لا تخمين»).
 *
 *  V-53 lost decimal point (B-004, WH app/asbuilt_rules.py:220-257 lost_decimal): on a SCANNED page whose labels and
 *       table disagree, a whole number (a table cell, or a label written without a decimal point) that ÷10 or ÷100 makes
 *       them agree within 0.05 m («1275» read for «127.5»).
 *  V-54 SP cell vs joints (WH asbuilt_rules.py:264-282 sp_count / sp_check; HORUS_LARAVEL_DATA inventory
 *       FIX_262089911_OPTION1.md): the table's SP cell («SP 19-500», «27 SP») against the SP marks on the drawing; the SP
 *       of the legend / table is NOT a joint — a reader joint on a run with no segment label and no equipment at either
 *       end (a stroke of the legend / table, not of the network — 262089911: r390), is the legend's and is left out.
 *  V-55 labels vs table (ADR-017 / ADR-025, WH asbuilt_rules.py:287-318): Σ segment labels against the drawing's own
 *       summary table on the same page — more than 0.5 m apart warns (the table is the drawing's statement).
 *  V-56 executed cable ÷ drawn length (CV app/asbuilt_rules.py:1036): the BOQ cable laying lines (304 01 01 * LV,
 *       304 01 02 * MV — the cable the order bills as executed) ÷ Σ(trench row length × cables) of the rows that count,
 *       per voltage, outside [0.9, 1.15] warns.
 *  V-57 OCR corrections (L asbuilt_reading.py:126, asbuilt_owner_rules.py:35-40): the labels the sketch reader repaired
 *       (A5→AS, N6 / NQ→NG, «2,5NG»→2.5, «127.5.0AS»→127.5AS — OcrService::normalizeSketchLabels), listed so the
 *       repair is never silent.
 *
 * Inputs are the rows the rules engine already loads (documents, OCR results, BOQ lines, trench rows) and, optionally, the
 * drawing reader's result (DrawingReader::latest, schema horus-asbuilt-review/1).
 */
final class SketchChecks
{
    public const RULE_LOST_DECIMAL = 'V-53';
    public const RULE_JOINTS = 'V-54';
    public const RULE_TABLE = 'V-55';
    public const RULE_CABLE = 'V-56';
    public const RULE_OCR_FIX = 'V-57';

    /** V-55: labels vs table, per surface / total (ADR-025, WH TABLE_DIFF_LIMIT_M). */
    public const TABLE_DIFF_LIMIT_M = 0.5;
    /** V-53: how close ÷10 / ÷100 must bring the two sides (WH lost_decimal). */
    public const LOST_DECIMAL_TOLERANCE_M = 0.05;
    /** V-56: executed ÷ drawn within this band is the same route (CV: «as-built adds the ends and loops: within 10 %»). */
    public const CABLE_RATIO_MIN = 0.9;
    public const CABLE_RATIO_MAX = 1.15;
    /** V-56: cable laying item prefixes per voltage (contract items 304010101-104 LV, 304010201-204 MV, unit M). */
    public const CABLE_PREFIXES = ['LV' => '3040101', 'MV' => '3040102'];
    /** The MV joint kit item (K-03 / V-22), shown next to V-54 for reference. */
    public const JOINT_ITEM = '305020102';

    public const STATUS_PASS = 'pass';
    public const STATUS_WARN = 'warn';
    public const STATUS_NOT_RUN = 'not_run';

    /**
     * The five rules as the registry stores them (migration 046 writes them; RuleRegistry::canonicalDefinitions can merge
     * the same list).
     *
     * @return list<array{rule_id:string, aliases:string, kind:string, title:string, formula:string, severity:string, tier:string, tolerance:?float, source_ref:string}>
     */
    public static function ruleDefinitions(): array
    {
        $src = 'مشاريع المالك — docs/knowledge_harvest_other_projects_2026-12-09.md #14 + docs/knowledge_harvest_horus_maqawelona_2026-12-09.md §5.2';
        return [
            ['rule_id' => self::RULE_LOST_DECIMAL, 'aliases' => '', 'kind' => 'validation', 'title' => 'قراءة الكروكي: فاصلة عشرية ساقطة محتملة',
                'formula' => 'صفحة كروكي مصوّرة، والملصقات ≠ جدول المخطط: رقم صحيح (خلية جدول أو ملصق من غير علامة عشرية) لو اتقسم على 10 أو 100 يخلّي الطرفين متفقين في حدود 0.05 م ⇒ تنبيه (1275 بدل 127.5) — ما بيتصلحش لوحده',
                'severity' => 'warning', 'tier' => 'B', 'tolerance' => self::LOST_DECIMAL_TOLERANCE_M,
                'source_ref' => $src . ' — WH app/asbuilt_rules.py:220-257 (lost_decimal، B-004)'],
            ['rule_id' => self::RULE_JOINTS, 'aliases' => '', 'kind' => 'validation', 'title' => 'قراءة الكروكي: خلية SP في الجدول ≠ وصلات الرسم (SP المفتاح مش وصلة)',
                'formula' => 'خلية SP في جدول المخطط («SP 19-500» = 19، «27 SP») ≠ مجموع علامات SP على الرسم (SP = 1، SP-n / n-SP = n) ⇒ تنبيه · SP المفتاح / الجدول مش وصلة: وصلة القارئ على خط من غير ملصق ومن غير معدة على طرفيه ⇒ بتتشال من العدّ وبيتقال',
                'severity' => 'warning', 'tier' => 'B', 'tolerance' => null,
                'source_ref' => $src . ' — WH app/asbuilt_rules.py:264-282 (sp_count / sp_check) + HORUS_LARAVEL_DATA\\inventory\\FIX_262089911_OPTION1.md'],
            ['rule_id' => self::RULE_TABLE, 'aliases' => '', 'kind' => 'validation', 'title' => 'قراءة الكروكي: مجموع الملصقات ≠ جدول المخطط (أكتر من 0.5 م)',
                'formula' => 'لكل صفحة فيها جدول مقروء: |Σ أطوال ملصقات الحفر (AS / NG / T / I / CONC، من غير CP) − خلية «حفرية» في الجدول| > 0.5 م، أو لكل سطح من جدول القارئ ⇒ تنبيه (المعتمد الجدول، ADR-017)',
                'severity' => 'warning', 'tier' => 'B', 'tolerance' => self::TABLE_DIFF_LIMIT_M,
                'source_ref' => $src . ' — WH app/asbuilt_rules.py:287-318 (table_check / table_gate، ADR-017 / ADR-025)'],
            ['rule_id' => self::RULE_CABLE, 'aliases' => '', 'kind' => 'validation', 'title' => 'الكابل المنفّذ ÷ طول الرسم برّه 0.9–1.15',
                'formula' => 'لكل جهد: Σ بنود تمديد الكابل في المقايسة (304 01 01* منخفض / 304 01 02* متوسط) ÷ Σ(طول صف الحفر الداخل في الحساب × عدد الكابلات) برّه [0.9، 1.15] ⇒ تنبيه',
                'severity' => 'warning', 'tier' => 'B', 'tolerance' => null,
                'source_ref' => $src . ' — CV app/asbuilt_rules.py:1036 (ratio 0.9 ≤ asbuilt ÷ drawn ≤ 1.15)'],
            ['rule_id' => self::RULE_OCR_FIX, 'aliases' => '', 'kind' => 'validation', 'title' => 'قراءة الكروكي: ملصقات اتصححت من الـ OCR',
                'formula' => 'ملصق اتقرا بشكل ليه قراءة واحدة بس واتصلح: A5→AS، N6 / NQ→NG، «2,5NG»→2.5NG، «127.5.0AS»→127.5AS ⇒ تنبيه بالقائمة (طابقها مع الرسم)',
                'severity' => 'warning', 'tier' => 'B', 'tolerance' => null,
                'source_ref' => $src . ' — L asbuilt_reading.py:126 (_SYMBOLS / _normalize_token) + L asbuilt_owner_rules.py:35-40'],
        ];
    }

    /**
     * Loads what an order's checks read and evaluates them (read only). The reader result defaults to DrawingReader::latest.
     *
     * @return array<string, array{status:string, title:string, lines:list<string>}>
     */
    public static function forOrder(PDO $pdo, int $woId, ?array $reader = null, ?string $rootDir = null): array
    {
        $o = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id');
        $o->execute([':id' => $woId]);
        $order = $o->fetch(PDO::FETCH_ASSOC);
        if (!is_array($order)) {
            return [];
        }
        $q = static function (string $sql) use ($pdo, $woId): array {
            $s = $pdo->prepare($sql);
            $s->execute([':id' => $woId]);
            return $s->fetchAll(PDO::FETCH_ASSOC);
        };
        $docs = $q('SELECT * FROM wo_documents WHERE work_order_id = :id AND deleted_at IS NULL');
        // decision D5 (review M6): the OCR of the order's active documents only
        $ocr = (new OcrService($pdo))->listByOrder($woId); // review L4: the one shared query
        $boq = $q('SELECT * FROM wo_boq_items WHERE work_order_id = :id');
        $trench = TrenchCalcEngine::calcRows($q('SELECT * FROM wo_trench_rows WHERE work_order_id = :id ORDER BY id ASC'));
        if ($reader === null) {
            $root = $rootDir ?? dirname(__DIR__);
            $reader = (new DrawingReader(new DocumentRepository($pdo, $root), $root))->latest($order);
        }
        return self::evaluate($order, $docs, $ocr, $boq, $trench, $reader);
    }

    /**
     * @param array<string, mixed>             $order
     * @param array<int, array<string, mixed>> $docs       wo_documents rows
     * @param array<int, array<string, mixed>> $ocrResults wo_ocr_results rows (the newest per document is read)
     * @param array<int, array<string, mixed>> $boqItems   wo_boq_items rows
     * @param array<int, array<string, mixed>> $trenchRows the trench rows that count (TrenchCalcEngine::calcRows)
     * @param array<string, mixed>|null        $reader     the drawing reader's result of THIS order, or null
     * @return array<string, array{status:string, title:string, lines:list<string>}> keyed by rule id
     */
    public static function evaluate(array $order, array $docs, array $ocrResults, array $boqItems, array $trenchRows, ?array $reader): array
    {
        $boqItems = CalculationEngine::countedItems($boqItems); // review M-B: the billed lines only
        $titles = array_column(self::ruleDefinitions(), 'title', 'rule_id');
        $out = [];
        foreach ($titles as $id => $t) {
            $out[$id] = ['status' => self::STATUS_NOT_RUN, 'title' => $t, 'lines' => []];
        }
        if (is_array($reader) && trim((string)($reader['identity']['work_order'] ?? '')) !== ''
            && trim((string)($reader['identity']['work_order'] ?? '')) !== trim((string)($order['wo_number'] ?? ''))) {
            $reader = null; // a result of another order is not this order's drawing
        }

        $pages = self::sketchPages($docs, $ocrResults);
        $tableSp = []; // stored_name => table SP of the text (for the reader's joints)

        // ---- V-57 OCR corrections / V-55 labels vs table (text) / V-53 lost decimal (text) / V-54 joints (text)
        $anyLabels = false;
        foreach ($pages as $p) {
            $where = $p['doc'] . ($p['page'] > 0 ? ' ص' . $p['page'] : '');
            $anyLabels = $anyLabels || $p['labels'] !== [] || $p['fixes'] !== [];
            foreach ($p['fixes'] as $f) {
                $out[self::RULE_OCR_FIX]['lines'][] = "{$where}: «{$f['raw']}» اتقرا «{$f['fixed']}» ({$f['length']} م {$f['surface']})";
            }

            $dug = array_values(array_filter($p['labels'], static fn(array $l): bool => $l['surface'] !== 'CP'));
            $labelsSum = round(array_sum(array_column($dug, 'length')), 3);
            if ($p['table']['dug'] !== null) {
                $t = (float)$p['table']['dug'];
                if ($dug === []) {
                    $out[self::RULE_TABLE]['lines'][] = "{$where}: الجدول «{$p['table']['dug_text']}» اتقرا، ومفيش ملصقات حفر على الصفحة — ما اتقارنش";
                } else {
                    $d = round($labelsSum - $t, 3);
                    $bad = abs($d) > self::TABLE_DIFF_LIMIT_M;
                    self::mark($out[self::RULE_TABLE], $bad);
                    $out[self::RULE_TABLE]['lines'][] = "{$where}: ملصقات الحفر " . self::fmt($labelsSum) . ' م (' . count($dug) . ' ملصق) والجدول «حفرية» ' . self::fmt($t)
                        . ' م — فرق ' . self::signed($d) . ' م' . ($bad ? ' (أكتر من ' . self::fmt(self::TABLE_DIFF_LIMIT_M) . ' م؛ المعتمد الجدول — راجع الملصقات)' : ' (متطابق)');
                    self::lostDecimal($out[self::RULE_LOST_DECIMAL], $where, $p['scanned'], $t, $labelsSum, [['table', $t, 'خلية «حفرية»']],
                        array_map(static fn(array $l): array => ['label', $l['length'], '«' . $l['raw'] . '»'], array_filter($dug, static fn(array $l): bool => !$l['decimal'])));
                }
            }

            $j = $p['joints'];
            if ($j['table'] !== null) {
                $tableSp[$p['stored_name']] = $j['table'];
                $d = $j['drawn'] - $j['table'];
                self::mark($out[self::RULE_JOINTS], $d !== 0);
                $out[self::RULE_JOINTS]['lines'][] = "{$where}: خلية SP في الجدول «{$j['table_text']}» = {$j['table']} وعلامات SP على الرسم = {$j['drawn']} ({$j['marks']} علامة)"
                    . ($d === 0 ? ' (متطابق)' : ' — فرق ' . self::signed((float)$d) . '؛ راجع وصلات اللحام على الرسم (خلية الجدول مش وصلة)');
            }
        }
        if ($anyLabels) {
            $out[self::RULE_OCR_FIX]['status'] = $out[self::RULE_OCR_FIX]['lines'] === [] ? self::STATUS_PASS : self::STATUS_WARN;
        }

        // ---- the drawing reader: its joints (V-54, legend SP) and its table cells per surface (V-55 / V-53)
        if (is_array($reader)) {
            self::readerJoints($out[self::RULE_JOINTS], $reader, $tableSp);
            self::readerTable($out, $reader);
        }
        $jointBoq = self::sumCodes($boqItems, static fn(string $c): bool => $c === self::JOINT_ITEM);
        if ($out[self::RULE_JOINTS]['lines'] !== [] && $jointBoq !== null) {
            $out[self::RULE_JOINTS]['lines'][] = 'للمقارنة: بند ' . self::JOINT_ITEM . ' في المقايسة = ' . self::fmt($jointBoq) . ' (ما اتغيرش)';
        }
        foreach ([self::RULE_TABLE, self::RULE_LOST_DECIMAL] as $id) {
            if ($out[$id]['status'] === self::STATUS_NOT_RUN && $out[$id]['lines'] === []) {
                $out[$id]['lines'][] = $pages === [] ? 'مفيش صفحة كروكي مقروءة على الأمر' : 'جدول المخطط ما اتقراش (خلية «حفرية»)';
            }
        }
        if ($out[self::RULE_JOINTS]['lines'] === []) {
            $out[self::RULE_JOINTS]['lines'][] = $pages === [] && !is_array($reader) ? 'مفيش صفحة كروكي مقروءة على الأمر' : 'خلية SP في جدول المخطط ما اتقراتش';
        }
        if ($out[self::RULE_OCR_FIX]['status'] === self::STATUS_NOT_RUN) {
            $out[self::RULE_OCR_FIX]['lines'][] = 'مفيش ملصقات كروكي مقروءة على الأمر';
        }

        // ---- V-56 executed cable ÷ drawn length, per voltage
        self::cableRatio($out[self::RULE_CABLE], $boqItems, $trenchRows);
        return $out;
    }

    /**
     * The warnings of an evaluation, in the rules engine's finding shape (severity «warning», never a block).
     *
     * @param array<string, array{status:string, title:string, lines:list<string>}> $evaluation
     * @return list<array{rule_code:string, severity:string, title:string, message:string}>
     */
    public static function findings(array $evaluation): array
    {
        $out = [];
        foreach ($evaluation as $id => $r) {
            if ($r['status'] === self::STATUS_WARN) {
                $out[] = ['rule_code' => $id, 'severity' => 'warning', 'title' => $r['title'],
                    'message' => implode(' · ', array_slice($r['lines'], 0, 8)) . (count($r['lines']) > 8 ? '…' : '') . '. الفحص ما غيّرش أي كمية.'];
            }
        }
        return $out;
    }

    /**
     * The sketch pages of the order's sketch documents (newest OCR result per document), each read once.
     *
     * @return list<array{doc:string, stored_name:string, page:int, scanned:?bool, labels:list<array<string, mixed>>, fixes:list<array<string, mixed>>, joints:array<string, mixed>, table:array{dug:?float, dug_text:?string}}>
     */
    private static function sketchPages(array $docs, array $ocrResults): array
    {
        $latest = [];
        foreach ($ocrResults as $r) {
            $d = (int)($r['document_id'] ?? 0);
            if (!isset($latest[$d]) || (int)$r['id'] > (int)$latest[$d]['id']) {
                $latest[$d] = $r;
            }
        }
        $digits = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];
        $out = [];
        foreach ($docs as $doc) {
            if (($doc['doc_type'] ?? '') !== 'sketch' || !empty($doc['deleted_at']) || !isset($latest[(int)$doc['id']])) {
                continue;
            }
            $res = $latest[(int)$doc['id']];
            $engine = strtolower((string)($res['engine'] ?? ''));
            $text = strtr((string)($res['extracted_text'] ?? ''), $digits);
            foreach (OcrService::sketchPages($text) as $pg) {
                $fix = OcrService::normalizeSketchLabels($pg['text']);
                $scanned = $pg['scanned'] ?? (str_contains($engine, 'scanned') || str_contains($engine, 'image') ? true : (str_contains($engine, 'manual') ? false : null));
                $out[] = [
                    'doc'         => '«' . (string)($doc['original_name'] ?? ('مستند ' . $doc['id'])) . '»',
                    'stored_name' => (string)($doc['stored_name'] ?? ''),
                    'page'        => $pg['page'],
                    'scanned'     => $scanned,
                    'labels'      => OcrService::sketchLabels($fix['text']),
                    'fixes'       => $fix['fixes'],
                    'joints'      => OcrService::sketchJoints($fix['text']),
                    'table'       => OcrService::sketchTable($fix['text']),
                ];
            }
        }
        return $out;
    }

    /**
     * V-53 on one comparison: only a scanned page (a vector page's text is exact — WH: «on a page that is not printed»).
     *
     * @param array{status:string, title:string, lines:list<string>} $res
     * @param list<array{0:string, 1:float, 2:string}> $tableCells candidates on the table side
     * @param iterable<array{0:string, 1:float, 2:string}> $labels candidates on the labels side (labels without a decimal point)
     */
    private static function lostDecimal(array &$res, string $where, ?bool $scanned, float $table, float $labels, array $tableCells, iterable $labels2): void
    {
        if ($scanned !== true) {
            $res['lines'][] = "{$where}: صفحة متجهة (النص مش OCR) — مفيش فاصلة تضيع";
            return;
        }
        if (abs($labels - $table) <= self::LOST_DECIMAL_TOLERANCE_M) {
            self::mark($res, false);
            $res['lines'][] = "{$where}: الملصقات = الجدول — مفيش فاصلة ساقطة";
            return;
        }
        $found = false;
        foreach ([[$tableCells, $table, $labels], [$labels2, $labels, $table]] as [$cands, $side, $other]) {
            foreach ($cands as [$kind, $v, $name]) {
                if ($v <= 0 || floor($v) !== $v) {
                    continue;
                }
                foreach ([10, 100] as $k) {
                    if (abs($side - $v + $v / $k - $other) <= self::LOST_DECIMAL_TOLERANCE_M) {
                        $found = true;
                        $res['lines'][] = "{$where}: " . ($kind === 'table' ? 'خلية الجدول ' : 'الملصق ') . "{$name} = " . self::fmt($v) . ' م قد يكون ' . self::fmt($v / $k)
                            . ' م (فاصلة عشرية ساقطة في الصفحة المصوّرة) — طابقه مع الرسم قبل الاعتماد';
                        break;
                    }
                }
            }
        }
        self::mark($res, $found);
        if (!$found) {
            $res['lines'][] = "{$where}: الفرق ما بيتفسرش بفاصلة ساقطة";
        }
    }

    /**
     * V-54 from the reader: its joints per page, the legend / table SP left out (owner FIX_262089911_OPTION1), against the
     * table's SP cell read from the text of the same drawing.
     *
     * @param array{status:string, title:string, lines:list<string>} $res
     * @param array<string, int> $tableSp stored_name => the table's SP cell
     */
    private static function readerJoints(array &$res, array $reader, array $tableSp): void
    {
        $summary = is_array($reader['network_summary'] ?? null) ? $reader['network_summary'] : [];
        $runs = [];
        foreach ((array)($summary['runs'] ?? []) as $r) {
            if (is_array($r)) {
                $runs[(int)($r['page'] ?? 0) . '|' . (string)($r['id'] ?? '')] = $r;
            }
        }
        $docName = (string)($reader['documents'][0]['name'] ?? '');
        $table = $tableSp[$docName] ?? (count($tableSp) === 1 ? reset($tableSp) : null);
        foreach ((array)($summary['kits'] ?? []) as $kit) {
            $joints = is_array($kit['joints'] ?? null) ? $kit['joints'] : [];
            if ($joints === []) {
                continue;
            }
            $page = (int)($kit['page'] ?? 0);
            $count = 0;
            $legend = [];
            foreach ($joints as $j) {
                $run = $runs[$page . '|' . (string)($j['run'] ?? '')] ?? null;
                $noLabels = is_array($run) && (array)($run['labels'] ?? []) === [];
                $noEnds = is_array($run) && in_array((string)($run['from_kind'] ?? ''), ['', 'unknown'], true) && in_array((string)($run['to_kind'] ?? ''), ['', 'unknown'], true);
                if ($noLabels && $noEnds) {
                    $legend[] = '«' . (string)($j['label'] ?? 'SP') . '» على ' . (string)($j['run'] ?? '?') . ' (خط ' . (string)($run['size'] ?? '') . ' من غير ملصق ولا معدة على طرفيه)';
                    continue;
                }
                $count += max(1, (int)($j['quantity'] ?? 1));
            }
            $readerTotal = $count + count($legend);
            $line = "قارئ المخطط ص{$page}: " . $readerTotal . ' SP' . ($legend !== [] ? '، منهم ' . count($legend) . ' من المفتاح / الجدول مش وصلة: ' . implode('، ', $legend) . ' ⇒ الوصلات على الرسم = ' . $count : ' كلها وصلات');
            $bad = $legend !== [];
            if ($table !== null) {
                $d = $count - (int)$table;
                $line .= ' · خلية SP في الجدول = ' . $table . ($d === 0 ? ' (متطابق)' : ' — فرق ' . self::signed((float)$d));
                $bad = $bad || $d !== 0;
            }
            self::mark($res, $bad);
            $res['lines'][] = $line;
        }
    }

    /**
     * V-55 / V-53 from the reader's own table (length_table, newer reader results): per surface cell vs the reader's
     * segments (not rejected) on the table page.
     *
     * @param array<string, array{status:string, title:string, lines:list<string>}> $out
     */
    private static function readerTable(array &$out, array $reader): void
    {
        $summary = is_array($reader['network_summary'] ?? null) ? $reader['network_summary'] : [];
        $table = $summary['length_table'] ?? null;
        if (!is_array($table) || !is_array($table['excavation'] ?? null)) {
            return;
        }
        $page = (int)($table['page'] ?? 0);
        $printed = null;
        foreach ((array)($summary['pages'] ?? []) as $pg) {
            if ((int)($pg['page'] ?? -1) === $page) {
                $printed = (bool)($pg['printed'] ?? false);
            }
        }
        $cells = [];
        foreach ($table['excavation'] as $cell) {
            if (is_array($cell) && is_numeric($cell['value'] ?? null) && ($cell['surface'] ?? '') !== '') {
                $cells[(string)$cell['surface']][] = (float)$cell['value'];
            }
        }
        foreach ($cells as $surface => $vals) {
            $t = round(array_sum($vals), 3);
            $s = 0.0;
            $whole = [];
            foreach ((array)($reader['entities'] ?? []) as $e) {
                if (($e['kind'] ?? '') === 'segment' && ($e['status'] ?? '') !== 'Rejected' && (int)($e['page'] ?? 0) === $page
                    && (string)($e['payload']['surface'] ?? '') === $surface) {
                    $len = (float)($e['payload']['length'] ?? 0);
                    $s += $len;
                    if (!str_contains((string)($e['payload']['label'] ?? '.'), '.')) {
                        $whole[] = ['label', $len, '«' . (string)$e['payload']['label'] . '»'];
                    }
                }
            }
            $s = round($s, 3);
            $d = round($s - $t, 3);
            $bad = abs($d) > self::TABLE_DIFF_LIMIT_M;
            self::mark($out[self::RULE_TABLE], $bad);
            $where = "قارئ المخطط ص{$page} ({$surface})";
            $out[self::RULE_TABLE]['lines'][] = "{$where}: المقاطع " . self::fmt($s) . ' م والجدول ' . self::fmt($t) . ' م — فرق ' . self::signed($d) . ' م' . ($bad ? ' (المعتمد الجدول)' : ' (متطابق)');
            self::lostDecimal($out[self::RULE_LOST_DECIMAL], $where, $printed === null ? null : !$printed, $t, $s,
                array_map(static fn(float $v): array => ['table', $v, 'الخلية'], $vals), $whole);
        }
    }

    /**
     * V-56 per voltage: BOQ cable laying ÷ Σ(row length × cables).
     *
     * @param array{status:string, title:string, lines:list<string>} $res
     */
    private static function cableRatio(array &$res, array $boqItems, array $trenchRows): void
    {
        $drawn = ['LV' => 0.0, 'MV' => 0.0];
        foreach ($trenchRows as $r) {
            $len = (float)($r['length_m'] ?? 0);
            $drawn['LV'] += $len * max(0, (int)($r['lv_cables'] ?? 0));
            $drawn['MV'] += $len * max(0, (int)($r['mv_cables'] ?? 0));
        }
        $names = ['LV' => 'المنخفض', 'MV' => 'المتوسط'];
        foreach (self::CABLE_PREFIXES as $v => $prefix) {
            $exec = self::sumCodes($boqItems, static fn(string $c): bool => str_starts_with($c, $prefix));
            $dr = round($drawn[$v], 3);
            if ($exec === null || $exec <= 0) {
                if ($dr > 0) {
                    $res['lines'][] = "{$names[$v]}: مفيش بند تمديد كابل ({$prefix}*) في المقايسة والرسم " . self::fmt($dr) . ' م — ما اتقارنش';
                }
                continue;
            }
            if ($dr <= 0) {
                $res['lines'][] = "{$names[$v]}: تمديد الكابل في المقايسة " . self::fmt($exec) . ' م ومفيش صفوف حفر بكابلات ' . $names[$v] . ' — ما اتقارنش';
                continue;
            }
            $ratio = round($exec / $dr, 3);
            $bad = $ratio < self::CABLE_RATIO_MIN || $ratio > self::CABLE_RATIO_MAX;
            self::mark($res, $bad);
            $res['lines'][] = "{$names[$v]}: تمديد الكابل في المقايسة ({$prefix}*) " . self::fmt($exec) . ' م ÷ طول الرسم Σ(الطول × الكابلات) ' . self::fmt($dr) . ' م = ' . number_format($ratio, 3)
                . ($bad ? ' — برّه ' . self::CABLE_RATIO_MIN . '–' . self::CABLE_RATIO_MAX . ': راجع عدد الكابلات في صفوف الحفر أو كمية الكابل' : ' (في الحدود)');
        }
        if ($res['lines'] === []) {
            $res['lines'][] = 'مفيش بند تمديد كابل ولا صفوف حفر بكابلات';
        }
    }

    /** @param callable(string): bool $pick */
    private static function sumCodes(array $boqItems, callable $pick): ?float
    {
        $sum = null;
        foreach ($boqItems as $b) {
            $c = trim((string)($b['item_code'] ?? ''));
            if ($c !== '' && $pick($c)) {
                $sum = round(($sum ?? 0.0) + (float)($b['quantity'] ?? 0), 3);
            }
        }
        return $sum;
    }

    /** A comparison ran: warn wins over pass, pass over not run. */
    private static function mark(array &$res, bool $bad): void
    {
        if ($bad) {
            $res['status'] = self::STATUS_WARN;
        } elseif ($res['status'] === self::STATUS_NOT_RUN) {
            $res['status'] = self::STATUS_PASS;
        }
    }

    private static function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, '.', ','), '0'), '.');
    }

    private static function signed(float $v): string
    {
        return ($v > 0 ? '+' : '') . self::fmt($v);
    }
}
