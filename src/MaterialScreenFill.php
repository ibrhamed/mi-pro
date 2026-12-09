<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use Throwable;

/**
 * UDS materials (owner 2026-12-09): fills the materials tab from the official documents of a work order.
 *  - «الكمية المخططة / PLANNED» (wo_materials.planned_qty) ← the «الكمية الفعلية» column of the UDS screen
 *    «عرض موازنة المواد YSMS0H9» (or the `uds_actual` column of the materials-review export);
 *  - «كمية المستودع / ISSUED» (wo_materials.disbursed_qty) ← ONLY the «المستخدم بالموقع» column of a warehouse statement
 *    («تقرير موازنة مواد أمر عمل / بيان المستودع»). Owner, 2026-12-09: «لا ماياخدش المصروفه من uds لان العمود خاص بكمية
 *    المستودع» — the UDS «المصروفة» / «الفعلية» is never a warehouse quantity. No statement = ISSUED stays empty (stored 0,
 *    shown «—» «لا يوجد بيان مستودع مرفق»); the rules then count the row's PLANNED (ExcelParserService::withPlannedEstimate).
 * One plan for both callers: BoqPreparationService::buildBoq (auto-prepare, new codes + existing rows) and migration 035
 * (existing rows of every order). A value a person entered (or a SAP / warehouse source) is never overwritten: only a
 * value whose provenance is a UDS document (issuedSource) is moved out of ISSUED — archived first (wo_materials_archive,
 * RowArchive), never deleted. PLANNED is only filled when it is empty.
 */
final class MaterialScreenFill
{
    /** Notes markers of the rows the system made itself (BoqPreparationService / ExcelParserService::parseUdsFile). */
    public const MARK_YSMS = 'مستخرج آلياً من لقطة شاشة YSMS0H9';
    public const MARK_WAREHOUSE = 'مستخرج آلياً من تقرير المستودع';
    public const MARK_UDS = 'مستورد تلقائياً من مقايسة UDS التقديرية';
    /** Rows of order 74 hydrated from its YSMS0H9 disbursement page (audit order.hydrated_real_docs, 2026-12-06). */
    public const MARK_YSMS_HYDRATED = 'صفحة صرفية YSMS0H9';
    /** Source notes written with each filled cell (%d = the document id). */
    public const NOTE_PLANNED = 'الكمية المخططة من عمود الكمية الفعلية — موازنة مواد UDS، مستند #%d';
    public const NOTE_PLANNED_REVIEW = 'الكمية المخططة من عمود uds_actual (الكمية الفعلية) — ملف مراجعة المواد، مستند #%d';
    public const NOTE_ISSUED_WAREHOUSE = 'كمية المستودع من عمود المستخدم بالموقع — بيان المستودع، مستند #%d';
    /** A materials statement page that gives «مخطط=N · منفذ=M» (order 74's «بيان المواد ص4»): planned, not a warehouse value. */
    public const STATEMENT_PLANNED_RE = '/بيان المواد[^·]*?—\s*مخطط=([\d.]+)/u';
    public const NOTE_PLANNED_STATEMENT = 'الكمية المخططة من «بيان المواد» (مخطط=%s)';
    /** The materials-tab / readiness message when an order has no source for its material quantities (a missing input). */
    public const MISSING_DOC_TITLE = 'مستند ناقص: موازنة مواد UDS / بيان مستودع';
    /** Never written any more (the UDS «المصروفة» is not a warehouse quantity); recognised as a UDS provenance. */
    public const NOTE_ISSUED_YSMS = 'كمية المستودع من عمود الكمية المصروفة — موازنة مواد UDS، مستند #%d';
    /** Why ISSUED is empty (the cell shows «—» with this). */
    public const ISSUED_EMPTY_REASON = 'لا يوجد بيان مستودع مرفق';
    /** Why ISSUED is empty when the order HAS a warehouse statement (the cell's tooltip; issuedEmptyReason). */
    public const ISSUED_BLANK_IN_STATEMENT = 'بيان المستودع مرفق — خانة «المستخدم بالموقع» للمادة دي فاضية فيه';
    public const ISSUED_NOT_IN_STATEMENT = 'بيان المستودع مرفق — مفيش «المستخدم بالموقع» مقروء للمادة دي فيه';
    /** Note on a row whose UDS value was moved out of ISSUED (%s = old value, %s = its column). */
    public const NOTE_ISSUED_MOVED = 'كمية المستودع فاضية: لا يوجد بيان مستودع مرفق — القيمة القديمة %s (%s) في أرشيف المواد';
    /** Note on a UDS-sourced row whose ISSUED was already 0 (nothing to move): marks it empty. */
    public const NOTE_ISSUED_NONE = 'كمية المستودع فاضية: لا يوجد بيان مستودع مرفق';
    private const MOVED_PREFIX = 'كمية المستودع فاضية:';

    public static function norm(string $code): string
    {
        return ltrim(strtoupper(trim($code)), '0');
    }

    /**
     * The screens of an order, read from its OCR rows: the stored text is read again with the current parsers (so every
     * column is there); a row without text falls back to its stored item contexts (older contexts have no «الفعلية»).
     * The YSMS0H9 «المصروفة» is kept as `disbursed` (reported only), never as ISSUED.
     *
     * @param array<int, array<string, mixed>> $ocrRows wo_ocr_results rows (document_id, extracted_text, extracted_items_json)
     * @return array{ysms:list<array{code:string,group:string,disbursed:?float,actual:?float,doc:int}>,warehouse:list<array{code:string,used:float,issued:float,doc:int}>}
     */
    public static function screensFromOcr(array $ocrRows): array
    {
        $ysms = [];
        $wh = [];
        foreach ($ocrRows as $o) {
            $doc = (int)($o['document_id'] ?? 0);
            $text = (string)($o['extracted_text'] ?? '');
            if (trim($text) !== '') {
                foreach (OcrService::parseYsms0h9Screen($text) as $y) {
                    $ysms[] = ['code' => (string)$y['material_code'], 'group' => (string)$y['mat_group'],
                        'disbursed' => in_array('disbursed', $y['columns_found'] ?? [], true) ? $y['disbursed'] : $y['qty'],
                        'actual' => $y['actual'] ?? null, 'doc' => $doc,
                        'check' => (string)($y['check'] ?? 'unchecked'), 'fault' => (string)($y['fault'] ?? '')];
                }
                foreach (OcrService::parseWarehouseReportScreen($text) as $w) {
                    $wh[] = ['code' => (string)$w['material_code'], 'used' => $w['used_qty'], 'issued' => $w['issued_qty'],
                        'returned' => $w['returned_qty'] ?? null, 'balance' => $w['balance_qty'] ?? null, 'doc' => $doc,
                        'check' => (string)($w['check'] ?? ''), 'fault' => (string)($w['fault'] ?? '')];
                }
                continue;
            }
            foreach (json_decode((string)($o['extracted_items_json'] ?? '[]'), true) ?: [] as $oi) {
                $ctx = (string)($oi['context'] ?? '');
                if (($y = OcrService::ysmsContext($ctx)) !== null) {
                    $ysms[] = ['code' => $y['material_code'], 'group' => $y['mat_group'], 'disbursed' => $y['qty'], 'actual' => $y['actual'], 'doc' => $doc];
                } elseif (preg_match('/^WAREHOUSE:\s*([0-9]+)\|([\d.]*)\|([\d.]*)(?:\|([\d.]*)\|([\d.]*))?$/', $ctx, $wm) === 1) {
                    // «code|used|issued» (before 2026-12-09) or «code|used|issued|returned|balance»; an empty cell = not read
                    $cell = static fn(?string $s): ?float => $s === null || $s === '' ? null : (float)$s;
                    $wh[] = ['code' => $wm[1], 'used' => $cell($wm[2]), 'issued' => $cell($wm[3]),
                        'returned' => $cell($wm[4] ?? null), 'balance' => $cell($wm[5] ?? null), 'doc' => $doc];
                }
            }
        }
        return ['ysms' => $ysms, 'warehouse' => $wh];
    }

    /**
     * What the order's warehouse statements say per material code, for the reason of an empty ISSUED cell (the materials
     * tab's tooltip, owner 2026-12-09: numbers only in the cells): null = no warehouse statement read on the order; else
     * norm(code) => 'used' («المستخدم بالموقع» read), 'blank' (the row is read, its «المستخدم بالموقع» cell is blank) or
     * 'unread' (the row does not add up). Only the statement parser runs (OcrService::parseWarehouseReportScreen).
     *
     * @param array<int, array<string, mixed>> $ocrRows wo_ocr_results rows (extracted_text)
     * @return array<string, string>|null
     */
    public static function statementCodes(array $ocrRows): ?array
    {
        $out = null;
        foreach ($ocrRows as $o) {
            foreach (OcrService::parseWarehouseReportScreen((string)($o['extracted_text'] ?? '')) as $w) {
                $out ??= [];
                $n = self::norm((string)$w['material_code']);
                $st = ($w['check'] ?? '') === 'fault' ? 'unread' : ((float)($w['used_qty'] ?? 0) > 0 ? 'used' : 'blank');
                if (($out[$n] ?? '') !== 'used') {
                    $out[$n] = $st;
                }
            }
        }
        return $out;
    }

    /** The tooltip of an empty ISSUED cell: no statement on the order / the statement's cell is blank / not read in it. */
    public static function issuedEmptyReason(string $code, ?array $statementCodes): string
    {
        if ($statementCodes === null) {
            return self::ISSUED_EMPTY_REASON;
        }
        return ($statementCodes[self::norm($code)] ?? '') === 'blank' ? self::ISSUED_BLANK_IN_STATEMENT : self::ISSUED_NOT_IN_STATEMENT;
    }

    /**
     * One set of values per material code (codes in the order the screens list them). Two screens that disagree on a
     * value give no value for it (listed in `conflicts`), never one of the two. A ratio between columns is never a reason
     * to drop a reading (owner 2026-12-09: «المستخدم في الموقع طبيعي يكون اكتر او اقل من المخطط») — only a structural OCR
     * fault does: a garbled cell (the parsers leave it null) or a row that does not add up on its own screen:
     *  - warehouse statement (ADR-174, HORUS ingest_warehouse.py:113-121): «المتبقي» = «المصروف» − «المستخدم» − «الرجيع»
     *    (OcrService::warehouseIdentity) — «المصروف» / «الرجيع» from the statement only, never a UDS number; a row of zeros
     *    is not checked; a cell that was not read stays null and leaves the row unchecked;
     *  - YSMS0H9 (WH engine/ingest.py:54-73): «الفعلية» − «المصروفة» + «المعادة» = «المتبقية» ±0.011 (OcrService::ysmsIdentity).
     * A row that fails is not a reading: its cells are not taken, the code stays unread (`unread_reasons`, also listed in
     * `conflicts` for the reports) and the reason goes to the internal log (logUnread) — never a note on the order.
     * `issued` = the warehouse «المستخدم بالموقع» only (null = no statement for the code); `unread` = the UDS «الفعلية» of a
     * YSMS0H9 code was not read (or its row failed).
     *
     * @param array{ysms:list<array<string,mixed>>,warehouse:list<array<string,mixed>>} $screens
     * @return array<string, array{code:string,group:string,in_ysms:bool,unread:bool,planned:?float,planned_doc:?int,ysms_disbursed:?float,ysms_doc:?int,wh_used:?float,wh_issued:?float,wh_returned:?float,wh_doc:?int,issued:?float,issued_src:?string,issued_doc:?int,conflicts:list<string>,unread_reasons:list<string>}>
     */
    public static function valuesByCode(array $screens): array
    {
        $out = [];
        $blank = static fn(string $code): array => ['code' => $code, 'group' => '', 'in_ysms' => false, 'unread' => false, 'planned' => null, 'planned_doc' => null,
            'ysms_disbursed' => null, 'ysms_doc' => null, 'wh_used' => null, 'wh_issued' => null, 'wh_returned' => null, 'wh_doc' => null,
            'issued' => null, 'issued_src' => null, 'issued_doc' => null, 'conflicts' => [], 'unread_reasons' => []];
        $agree = static function (array $vals, string $what, array &$conflicts): array {
            // [value, doc] of the first non-null value when every screen agrees, else [null, null] + a conflict line
            $first = null;
            foreach ($vals as [$v, $doc]) {
                if ($v === null) {
                    continue;
                }
                if ($first === null) {
                    $first = [(float)$v, $doc];
                } elseif (abs($first[0] - (float)$v) >= 0.0005) {
                    $conflicts[] = "{$what}: " . implode(' / ', array_map(static fn(array $x): string => ($x[0] === null ? '—' : (string)$x[0]) . ' (مستند #' . $x[1] . ')', $vals));
                    return [null, null];
                }
            }
            return $first ?? [null, null];
        };
        $num = static fn($v): ?float => $v === null || $v === '' ? null : (float)$v;
        $reject = static function (array &$v, string $why): void {
            $v['unread_reasons'][] = $why;
            $v['conflicts'][] = $why;
            self::logUnread((string)$v['code'], $why);
        };

        $ys = [];
        foreach ($screens['ysms'] as $y) {
            $n = self::norm((string)$y['code']);
            $out[$n] ??= $blank((string)$y['code']);
            $out[$n]['in_ysms'] = true;
            if ($out[$n]['group'] === '' && (string)$y['group'] !== '') {
                $out[$n]['group'] = (string)$y['group'];
            }
            if (($y['check'] ?? '') === 'fault') {
                // the screen's row does not add up: not a reading (the code stays unread unless another screen reads it)
                $reject($out[$n], (string)($y['fault'] ?? '') . ' (مستند #' . (int)$y['doc'] . ')');
                continue;
            }
            $ys[$n]['actual'][] = [$y['actual'], (int)$y['doc']];
            $ys[$n]['disbursed'][] = [$y['disbursed'], (int)$y['doc']];
        }
        $wh = [];
        foreach ($screens['warehouse'] as $w) {
            $n = self::norm((string)$w['code']);
            $out[$n] ??= $blank((string)$w['code']);
            $used = $num($w['used'] ?? null);
            $issued = $num($w['issued'] ?? null);
            $bal = $num($w['balance'] ?? null);
            // «الرجيع»: the statement's cell; a row given without the column (older callers) has none printed (0)
            $ret = array_key_exists('returned', $w) ? $num($w['returned']) : 0.0;
            $check = (string)($w['check'] ?? '');
            $fault = (string)($w['fault'] ?? '');
            if ($check === '') {
                $check = OcrService::warehouseIdentity($issued, $used, $ret, $bal);
                if ($check === 'fault') {
                    $fmt = static fn(?float $x): string => $x === null ? '—' : rtrim(rtrim(number_format($x, 3, '.', ''), '0'), '.');
                    $fault = "المستخدم بالموقع {$fmt($used)} مش متسق مع صفّه: المصروف {$fmt($issued)} − المستخدم − الرجيع {$fmt($ret)} ≠ المتبقي {$fmt($bal)} — خلية مقروءة غلط (OCR)، ما اتاخدتش";
                }
            }
            if ($check === 'fault') {
                $reject($out[$n], $fault . ' (مستند #' . (int)$w['doc'] . ')');
                continue;
            }
            $wh[$n]['used'][] = [$used !== null && $used > 0 ? $used : null, (int)$w['doc']];
            $wh[$n]['issued'][] = [$issued !== null && $issued > 0 ? $issued : null, (int)$w['doc']];
            $wh[$n]['returned'][] = [$ret !== null && $ret > 0 ? $ret : null, (int)$w['doc']];
        }

        foreach ($out as $n => &$v) {
            if (isset($ys[$n])) {
                [$v['planned'], $v['planned_doc']] = $agree($ys[$n]['actual'], 'الكمية الفعلية (UDS)', $v['conflicts']);
                [$v['ysms_disbursed'], $v['ysms_doc']] = $agree($ys[$n]['disbursed'], 'الكمية المصروفة (UDS)', $v['conflicts']);
            }
            if ($v['in_ysms']) {
                $v['unread'] = $v['planned'] === null;
            }
            if (isset($wh[$n])) {
                [$v['wh_used'], $v['wh_doc']] = $agree($wh[$n]['used'], 'المستخدم بالموقع (المستودع)', $v['conflicts']);
                [$v['wh_issued']] = $agree($wh[$n]['issued'], 'المصروف من الكهرباء (المستودع)', $v['conflicts']);
                [$v['wh_returned']] = $agree($wh[$n]['returned'], 'الرجيع (المستودع)', $v['conflicts']);
            }
            if ($v['wh_used'] !== null) {
                [$v['issued'], $v['issued_src'], $v['issued_doc']] = [$v['wh_used'], 'warehouse', $v['wh_doc']];
            }
        }
        unset($v);
        return $out;
    }

    /** Codes already logged by logUnread in this request (one line per code and reason). */
    private static array $unreadLogged = [];

    /**
     * The internal (developer) log of a screen row that was not taken as a reading — a structural OCR fault (owner
     * 2026-12-09: never a note on the order): one error_log line per code and reason and request.
     */
    public static function logUnread(string $code, string $why): void
    {
        $key = $code . '|' . $why;
        if ($code === '' || isset(self::$unreadLogged[$key])) {
            return;
        }
        self::$unreadLogged[$key] = true;
        error_log('MI PRO قراءة مواد مرفوضة (صف مش متسق): ' . $code . ' — ' . $why);
    }

    /**
     * Who made a material row: 'ysms' / 'warehouse' (auto-prepare from a screenshot), 'uds' (the UDS estimate import) or
     * 'user' (typed in the form, a reverse suggestion the owner clicked, a SAP sheet, an older migration — anything else).
     */
    public static function origin(array $m): string
    {
        $notes = (string)($m['notes'] ?? '');
        if (str_contains($notes, self::MARK_YSMS)) {
            return 'ysms';
        }
        if (str_contains($notes, self::MARK_WAREHOUSE)) {
            return 'warehouse';
        }
        if (str_contains($notes, self::MARK_UDS)) {
            return 'uds';
        }
        return 'user';
    }

    /** The row's ISSUED came from a warehouse statement «المستخدم بالموقع» (its note says so). */
    private static function hasWarehouseIssued(array $m): bool
    {
        return str_contains((string)($m['notes'] ?? ''), explode('%d', self::NOTE_ISSUED_WAREHOUSE)[0]);
    }

    /**
     * Provenance of the quantity stored in a row's ISSUED (disbursed_qty), when it is a UDS value and not a warehouse one:
     *  - 'ysms': the YSMS0H9 «المصروفة» (a row auto-prepare made from the screen, order 74's hydrated disbursement page,
     *    or a cell this class once filled with NOTE_ISSUED_YSMS);
     *  - 'uds_actual': the UDS «الكمية الفعلية» imported through the SAP upload from a materials-review export
     *    (`uds_actual` column; see udsActualDocs);
     *  - 'statement_planned': a materials statement page whose note gives «مخطط=N» (STATEMENT_PLANNED_RE) — the stored
     *    value is its planned quantity, not a warehouse «المستخدم بالموقع»;
     *  - null: a warehouse statement, a SAP / manual entry, a reverse suggestion — kept as it is.
     *
     * @param array<int, string> $udsActualDocs document id => how it was decided (udsActualDocs)
     */
    public static function issuedSource(array $m, array $udsActualDocs = []): ?string
    {
        if (self::hasWarehouseIssued($m)) {
            return null;
        }
        $notes = (string)($m['notes'] ?? '');
        if (str_contains($notes, self::MARK_YSMS) || str_contains($notes, self::MARK_YSMS_HYDRATED)
            || str_contains($notes, explode('%d', self::NOTE_ISSUED_YSMS)[0])) {
            return 'ysms';
        }
        $doc = (int)($m['document_id'] ?? 0);
        if ($doc > 0 && isset($udsActualDocs[$doc])) {
            return 'uds_actual';
        }
        if (preg_match(self::STATEMENT_PLANNED_RE, $notes) === 1) {
            return 'statement_planned';
        }
        return null;
    }

    /**
     * The order's material codes that have no source for their quantity (executor decision 2026-12-09 #1): ISSUED empty
     * (issuedEmpty — no warehouse «المستخدم بالموقع») and no PLANNED (no UDS «الكمية الفعلية» read from a YSMS0H9 screen /
     * materials statement). Not a number — a missing input: MISSING_DOC_TITLE on the materials tab, the D-02D blocker and
     * the readiness gate. [] = nothing missing.
     *
     * @param array<int, array<string, mixed>> $materials stored wo_materials rows (not withPlannedEstimate)
     * @return list<string>
     */
    public static function missingSource(array $materials): array
    {
        $codes = [];
        foreach ($materials as $m) {
            $planned = $m["planned_qty"] ?? null;
            if (($planned === null || $planned === "") && self::issuedEmpty($m)) {
                $codes[] = (string)$m["material_code"];
            }
        }
        return $codes;
    }

    /**
     * The order's SAP-upload documents whose ISSUED column was really the UDS «الكمية الفعلية»: before 2026-12-09 the
     * importer took a `uds_actual` / `actual` header as the issued quantity (FIX_PLAN P0-4). Decided by the stored file's
     * header (the first quantity header the old mapping picked); a file that is not on disk is decided by its document type
     * and name (a «materials-review» export = the UDS review sheet). Returns document id => 'header' | 'name'.
     *
     * @return array<int, string>
     */
    public static function udsActualDocs(PDO $pdo, DocumentRepository $docs, int $workOrderId): array
    {
        $oldIssued = ['issued', 'issued qty', 'issue qty', 'disbursed', 'disbursed qty', 'uds actual', 'actual', 'qty', 'quantity',
            'warehouse qty', 'الكمية', 'الكمية المصروفة', 'مصروف', 'المصروف', 'كمية المستودع', 'الكمية المنصرفة'];
        $st = $pdo->prepare("SELECT * FROM wo_documents WHERE work_order_id = :wo AND doc_type = 'sap_excel' AND deleted_at IS NULL");
        $st->execute([':wo' => $workOrderId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $path = $docs->getFilePath($d);
            $ext = strtolower(pathinfo((string)$d['stored_name'], PATHINFO_EXTENSION));
            $rows = [];
            if (is_file($path) && in_array($ext, ['csv', 'xlsx', 'xls'], true)) {
                try {
                    $rows = SimpleXlsx::readFile($path, $ext);
                } catch (Throwable) {
                    $rows = [];
                }
            }
            if ($rows === []) {
                if (preg_match('/materials[\s_-]*review/i', (string)$d['original_name']) === 1) {
                    $out[(int)$d['id']] = 'name';
                }
                continue;
            }
            foreach (array_slice($rows, 0, 25) as $row) {
                $first = null;
                foreach ($row as $cell) {
                    $h = ExcelParserService::normalizeHeader((string)$cell);
                    if (in_array($h, $oldIssued, true)) {
                        $first = $h;
                        break;
                    }
                }
                if ($first !== null) {
                    if (in_array($first, ['uds actual', 'actual'], true)) {
                        $out[(int)$d['id']] = 'header';
                    }
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * ISSUED is empty on this row: nothing stored (0 issued, 0 returned) and no warehouse statement behind it — a row the
     * system made from a UDS document, or one whose UDS value was moved out. The cell shows «—» + ISSUED_EMPTY_REASON.
     * A row a person typed (or a SAP sheet) with 0 keeps its 0.
     */
    public static function issuedEmpty(array $m): bool
    {
        if (abs((float)($m['disbursed_qty'] ?? 0)) >= 0.0005) {
            return false;
        }
        if (self::hasWarehouseIssued($m) || self::origin($m) === 'warehouse') {
            return false;
        }
        if (str_contains((string)($m['notes'] ?? ''), self::MOVED_PREFIX)) {
            return true; // marked empty (a return on the row does not make it a warehouse quantity)
        }
        if (abs((float)($m['returned_qty'] ?? 0)) >= 0.0005) {
            return false;
        }
        return in_array(self::origin($m), ['ysms', 'uds'], true);
    }

    /**
     * What the documents change on the order's existing material rows.
     *  - PLANNED: filled when it is empty, from the UDS «الفعلية» on the screens; a row whose ISSUED held the UDS
     *    «الفعلية» (materials-review `uds_actual`) gets that value as its PLANNED.
     *  - ISSUED: the warehouse «المستخدم بالموقع» only. A row the system made from a screen, or whose ISSUED is a UDS
     *    value (issuedSource), takes it; a UDS-estimate row only while nothing was disbursed / returned on it; any other
     *    row never (a different statement value is listed in `kept`). A UDS value in ISSUED with no statement for the code
     *    is moved out (ISSUED empty), the old row archived first (`archive` = the reason). net_qty = disbursed − returned.
     *  - `rules`: the change moves what the rules count (ExcelParserService::withPlannedEstimate): a new net, or a planned
     *    quantity on a row with nothing disbursed / returned (an estimate row counts its planned quantity).
     *
     * @param array<int, array<string, mixed>> $materials wo_materials rows of one order
     * @param array<string, array<string, mixed>> $values valuesByCode()
     * @param array<int, string> $udsActualDocs udsActualDocs()
     * @return array{updates:list<array{id:int,code:string,origin:string,source:?string,before:array<string,mixed>,after:array<string,mixed>,notes:string,rules:bool,archive:?string}>,kept:list<array{id:int,code:string,why:string}>,missing:array<string,array<string,mixed>>,conflicts:array<string,list<string>>}
     */
    public static function plan(array $materials, array $values, array $udsActualDocs = []): array
    {
        $byNorm = [];
        foreach ($materials as $m) {
            $byNorm[self::norm((string)$m['material_code'])][] = $m;
        }
        $res = ['updates' => [], 'kept' => [], 'missing' => [], 'conflicts' => []];
        foreach ($values as $n => $v) {
            if ($v['conflicts'] !== []) {
                $res['conflicts'][$v['code']] = $v['conflicts'];
            }
            if (!isset($byNorm[$n])) {
                $res['missing'][$n] = $v;
            }
        }
        $srcLabel = ['ysms' => 'الكمية المصروفة UDS', 'uds_actual' => 'الكمية الفعلية UDS — ملف مراجعة المواد', 'statement_planned' => 'المخطط في بيان المواد'];
        foreach ($byNorm as $n => $rows) {
            $v = $values[$n] ?? null;
            $dup = count($rows) > 1;
            if ($dup && $v !== null) {
                foreach ($rows as $m) {
                    $res['kept'][] = ['id' => (int)$m['id'], 'code' => (string)$m['material_code'], 'why' => 'الكود متكرر على الأمر (' . count($rows) . ' صفوف) — مش معروف أنهي صف ياخد قيم الشاشة'];
                }
            }
            foreach ($rows as $m) {
                $origin = self::origin($m);
                $source = self::issuedSource($m, $udsActualDocs);
                $disb = (float)$m['disbursed_qty'];
                $ret = (float)$m['returned_qty'];
                $before = [];
                $after = [];
                $notes = [];
                $archive = null;
                $sv = $dup ? null : $v;
                // PLANNED (empty only)
                if (($m['planned_qty'] ?? null) === null) {
                    if ($sv !== null && $sv['planned'] !== null) {
                        $before['planned_qty'] = null;
                        $after['planned_qty'] = $sv['planned'];
                        $notes[] = sprintf(self::NOTE_PLANNED, (int)$sv['planned_doc']);
                    } elseif ($source === 'uds_actual' && $disb > 0) {
                        $before['planned_qty'] = null;
                        $after['planned_qty'] = $disb;
                        $notes[] = sprintf(self::NOTE_PLANNED_REVIEW, (int)$m['document_id']);
                    } elseif ($source === 'statement_planned' && preg_match(self::STATEMENT_PLANNED_RE, (string)$m['notes'], $pm) === 1) {
                        $before['planned_qty'] = null;
                        $after['planned_qty'] = (float)$pm[1];
                        $notes[] = sprintf(self::NOTE_PLANNED_STATEMENT, $pm[1]);
                    }
                }
                // ISSUED (the warehouse «المستخدم بالموقع» only)
                $wh = $sv['issued'] ?? null;
                if ($wh !== null) {
                    if (abs($wh - $disb) >= 0.0005) {
                        $may = in_array($origin, ['ysms', 'warehouse'], true) || $source !== null || ($origin === 'uds' && $disb == 0.0 && $ret == 0.0);
                        if ($may) {
                            $before['disbursed_qty'] = $disb;
                            $before['net_qty'] = (float)$m['net_qty'];
                            $after['disbursed_qty'] = $wh;
                            $after['net_qty'] = round($wh - $ret, 3);
                            $notes[] = sprintf(self::NOTE_ISSUED_WAREHOUSE, (int)$sv['issued_doc']);
                            if ($source !== null) {
                                $archive = "كمية المستودع {$disb} كانت من {$srcLabel[$source]} — اتبدلت بالمستخدم بالموقع {$wh} من بيان المستودع (مستند #{$sv['issued_doc']}); الصف لسه موجود";
                            }
                        } else {
                            $res['kept'][] = ['id' => (int)$m['id'], 'code' => (string)$m['material_code'],
                                'why' => 'كمية المستودع ' . $disb . ' مدخلة من مصدر تاني (مستخدم / SAP / ترحيل) — بيان المستودع بيقول ' . $wh . ' (المستخدم بالموقع)؛ ما اتغيرتش'];
                        }
                    } elseif ($source !== null && !self::hasWarehouseIssued($m)) {
                        // same number, but its provenance becomes the statement
                        $notes[] = sprintf(self::NOTE_ISSUED_WAREHOUSE, (int)$sv['issued_doc']);
                    }
                } elseif ($source !== null && abs($disb) >= 0.0005) {
                    // a UDS value in ISSUED and no warehouse statement for the code: ISSUED becomes empty, the value archived
                    $before['disbursed_qty'] = $disb;
                    $before['net_qty'] = (float)$m['net_qty'];
                    $after['disbursed_qty'] = 0.0;
                    $after['net_qty'] = 0.0; // never negative: ISSUED empty, the rules count PLANNED (withPlannedEstimate)
                    $notes[] = sprintf(self::NOTE_ISSUED_MOVED, rtrim(rtrim(number_format($disb, 3, '.', ''), '0'), '.'), $srcLabel[$source]);
                    $archive = "كمية المستودع {$disb} كانت من {$srcLabel[$source]} (مش من بيان المستودع) — اتشالت من ISSUED؛ الصف لسه موجود";
                } elseif ($source !== null && !str_contains((string)($m['notes'] ?? ''), self::MOVED_PREFIX)) {
                    // a UDS row with nothing in ISSUED: marked empty (shown «—»), nothing to archive
                    $notes[] = self::NOTE_ISSUED_NONE;
                    if ((float)$m["net_qty"] < 0) {
                        $before["net_qty"] = (float)$m["net_qty"];
                        $after["net_qty"] = 0.0; // a return alone is never a negative net
                    }
                }
                if ($after === [] && $notes === []) {
                    continue;
                }
                $newDisb = (float)($after['disbursed_qty'] ?? $disb);
                $rules = isset($after['disbursed_qty']) || (isset($after['planned_qty']) && $after['planned_qty'] > 0 && $newDisb == 0.0 && $ret == 0.0);
                $oldNotes = (string)($m['notes'] ?? '');
                foreach ($notes as $nt) {
                    if (!str_contains($oldNotes, $nt)) {
                        $oldNotes = trim($oldNotes . ' · ' . $nt, ' ·');
                    }
                }
                if ($oldNotes === (string)($m['notes'] ?? '') && $after === []) {
                    continue;
                }
                $before['notes'] = $m['notes'];
                $after['notes'] = Helpers::strSub($oldNotes, 0, 500);
                $res['updates'][] = ['id' => (int)$m['id'], 'code' => (string)$m['material_code'], 'origin' => $origin, 'source' => $source,
                    'before' => $before, 'after' => $after, 'notes' => implode(' · ', $notes), 'rules' => $rules, 'archive' => $archive,
                    'planned_now' => $m['planned_qty'] ?? null];
            }
        }
        return $res;
    }

    /**
     * Writes plan() updates (the caller holds the transaction): a row with `archive` is first copied in full into
     * wo_materials_archive (RowArchive: reason, migration, who) — the old value is kept, never deleted. Returns the number
     * of rows changed.
     *
     * @param list<array<string, mixed>> $updates
     */
    public static function applyUpdates(PDO $pdo, int $workOrderId, array $updates, ?int $userId = null, ?string $migration = null): int
    {
        $n = 0;
        $archiver = new RowArchive($pdo);
        foreach ($updates as $u) {
            $set = [];
            $params = [':id' => (int)$u['id'], ':wo' => $workOrderId];
            foreach ($u['after'] as $col => $val) {
                if (!in_array($col, ['planned_qty', 'disbursed_qty', 'net_qty', 'notes'], true)) {
                    continue;
                }
                $set[] = "{$col} = :{$col}";
                $params[':' . $col] = is_float($val) ? round($val, 3) : $val;
            }
            if ($set === []) {
                continue;
            }
            if (!empty($u['archive'])) {
                $archiver->archive('wo_materials', (int)$u['id'], $workOrderId, (string)$u['archive'], $userId, $migration);
            }
            $st = $pdo->prepare('UPDATE wo_materials SET ' . implode(', ', $set) . ' WHERE id = :id AND work_order_id = :wo');
            $st->execute($params);
            $n += $st->rowCount() > 0 ? 1 : 0;
        }
        return $n;
    }
}
