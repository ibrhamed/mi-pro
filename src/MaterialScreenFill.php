<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * UDS materials (owner 2026-12-09): fills the materials tab from the two official screenshots of a work order.
 *  - «الكمية المخططة / PLANNED» (wo_materials.planned_qty) ← the «الكمية الفعلية» column of the UDS screen
 *    «عرض موازنة المواد YSMS0H9»;
 *  - «كمية المستودع / ISSUED» (wo_materials.disbursed_qty) ← the «المستخدم بالموقع» column of the warehouse statement
 *    («تقرير موازنة مواد أمر عمل / بيان المستودع»); a code without a warehouse statement keeps the YSMS0H9 «الكمية
 *    المصروفة» (the behaviour before), so no order loses a quantity.
 * One plan for both callers: BoqPreparationService::buildBoq (auto-prepare, new codes + existing rows) and migration 035
 * (existing rows of every order, from the OCR already stored). A value a person entered is never overwritten: only rows
 * the system itself made from a screen (notes mark them) get a new ISSUED; PLANNED is only filled when it is empty.
 */
final class MaterialScreenFill
{
    /** Notes markers of the rows the system made itself (BoqPreparationService / ExcelParserService::parseUdsFile). */
    public const MARK_YSMS = 'مستخرج آلياً من لقطة شاشة YSMS0H9';
    public const MARK_WAREHOUSE = 'مستخرج آلياً من تقرير المستودع';
    public const MARK_UDS = 'مستورد تلقائياً من مقايسة UDS التقديرية';
    /** Source notes written with each filled cell (%d = the document id). */
    public const NOTE_PLANNED = 'الكمية المخططة من عمود الكمية الفعلية — موازنة مواد UDS، مستند #%d';
    public const NOTE_ISSUED_WAREHOUSE = 'كمية المستودع من عمود المستخدم بالموقع — بيان المستودع، مستند #%d';
    public const NOTE_ISSUED_YSMS = 'كمية المستودع من عمود الكمية المصروفة — موازنة مواد UDS، مستند #%d';

    public static function norm(string $code): string
    {
        return ltrim(strtoupper(trim($code)), '0');
    }

    /**
     * The screens of an order, read from its OCR rows: the stored text is read again with the current parsers (so every
     * column is there); a row without text falls back to its stored item contexts (older contexts have no «الفعلية»).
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
                    // ISSUED from the screen = its «المصروفة» column (each cell checked on its own row: a column that
                    // could not be placed is null = not read); no «المصروفة» header on the screen = the old one-block read (qty)
                    $ysms[] = ['code' => (string)$y['material_code'], 'group' => (string)$y['mat_group'],
                        'disbursed' => in_array('disbursed', $y['columns_found'] ?? [], true) ? $y['disbursed'] : $y['qty'],
                        'actual' => $y['actual'] ?? null, 'doc' => $doc];
                }
                foreach (OcrService::parseWarehouseReportScreen($text) as $w) {
                    $wh[] = ['code' => (string)$w['material_code'], 'used' => (float)$w['used_qty'], 'issued' => (float)$w['issued_qty'], 'doc' => $doc];
                }
                continue;
            }
            foreach (json_decode((string)($o['extracted_items_json'] ?? '[]'), true) ?: [] as $oi) {
                $ctx = (string)($oi['context'] ?? '');
                if (($y = OcrService::ysmsContext($ctx)) !== null) {
                    $ysms[] = ['code' => $y['material_code'], 'group' => $y['mat_group'], 'disbursed' => $y['qty'], 'actual' => $y['actual'], 'doc' => $doc];
                } elseif (preg_match('/^WAREHOUSE:\s*([0-9]+)\|([\d.]+)\|([\d.]+)$/', $ctx, $wm) === 1) {
                    $wh[] = ['code' => $wm[1], 'used' => (float)$wm[2], 'issued' => (float)$wm[3], 'doc' => $doc];
                }
            }
        }
        return ['ysms' => $ysms, 'warehouse' => $wh];
    }

    /**
     * One set of values per material code (codes in the order the screens list them). Two screens that disagree on a
     * value give no value for it (listed in `conflicts`), never one of the two. A warehouse «المستخدم بالموقع» larger than
     * every issued quantity known for that code (the statement's own «المصروف», the UDS «المصروفة» / «الفعلية») is an OCR
     * misread: not used, listed in `conflicts`.
     *
     * @param array{ysms:list<array<string,mixed>>,warehouse:list<array<string,mixed>>} $screens
     * @return array<string, array{code:string,group:string,in_ysms:bool,unread:bool,planned:?float,planned_doc:?int,ysms_disbursed:?float,ysms_doc:?int,wh_used:?float,wh_issued:?float,wh_doc:?int,issued:?float,issued_src:?string,issued_doc:?int,conflicts:list<string>}>
     */
    public static function valuesByCode(array $screens): array
    {
        $out = [];
        $blank = static fn(string $code): array => ['code' => $code, 'group' => '', 'in_ysms' => false, 'unread' => false, 'planned' => null, 'planned_doc' => null,
            'ysms_disbursed' => null, 'ysms_doc' => null, 'wh_used' => null, 'wh_issued' => null, 'wh_doc' => null,
            'issued' => null, 'issued_src' => null, 'issued_doc' => null, 'conflicts' => []];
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

        $ys = [];
        foreach ($screens['ysms'] as $y) {
            $n = self::norm((string)$y['code']);
            $out[$n] ??= $blank((string)$y['code']);
            $out[$n]['in_ysms'] = true;
            if ($out[$n]['group'] === '' && (string)$y['group'] !== '') {
                $out[$n]['group'] = (string)$y['group'];
            }
            $ys[$n]['actual'][] = [$y['actual'], (int)$y['doc']];
            $ys[$n]['disbursed'][] = [$y['disbursed'], (int)$y['doc']];
        }
        $wh = [];
        foreach ($screens['warehouse'] as $w) {
            $n = self::norm((string)$w['code']);
            $out[$n] ??= $blank((string)$w['code']);
            $wh[$n]['used'][] = [(float)$w['used'] > 0 ? (float)$w['used'] : null, (int)$w['doc']];
            $wh[$n]['issued'][] = [(float)$w['issued'] > 0 ? (float)$w['issued'] : null, (int)$w['doc']];
        }

        foreach ($out as $n => &$v) {
            if (isset($ys[$n])) {
                [$v['planned'], $v['planned_doc']] = $agree($ys[$n]['actual'], 'الكمية الفعلية (UDS)', $v['conflicts']);
                [$v['ysms_disbursed'], $v['ysms_doc']] = $agree($ys[$n]['disbursed'], 'الكمية المصروفة (UDS)', $v['conflicts']);
                $v['unread'] = $v['ysms_disbursed'] === null;
            }
            if (isset($wh[$n])) {
                [$v['wh_used'], $v['wh_doc']] = $agree($wh[$n]['used'], 'المستخدم بالموقع (المستودع)', $v['conflicts']);
                [$v['wh_issued']] = $agree($wh[$n]['issued'], 'المصروف من الكهرباء (المستودع)', $v['conflicts']);
                $ceiling = max((float)($v['wh_issued'] ?? 0), (float)($v['ysms_disbursed'] ?? 0), (float)($v['planned'] ?? 0));
                if ($v['wh_used'] !== null && $ceiling > 0 && $v['wh_used'] > $ceiling + 0.0005) {
                    $v['conflicts'][] = "المستخدم بالموقع {$v['wh_used']} (مستند #{$v['wh_doc']}) أكبر من كل كمية مصروفة معروفة ({$ceiling}) — قراءة OCR غلط، ما اتاخدتش";
                    $v['wh_used'] = null;
                }
            }
            if ($v['wh_used'] !== null) {
                [$v['issued'], $v['issued_src'], $v['issued_doc']] = [$v['wh_used'], 'warehouse', $v['wh_doc']];
            } elseif ($v['ysms_disbursed'] !== null) {
                [$v['issued'], $v['issued_src'], $v['issued_doc']] = [$v['ysms_disbursed'], 'ysms', $v['ysms_doc']];
            }
        }
        unset($v);
        return $out;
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

    /**
     * What the screens change on the order's existing material rows.
     *  - PLANNED: filled when it is empty (any row — no form ever types it), from the UDS «الفعلية».
     *  - ISSUED: a row the system made from a screen ('ysms' / 'warehouse') takes the warehouse «المستخدم بالموقع», else
     *    the UDS «المصروفة»; a UDS-estimate row only while nothing was disbursed / returned on it; a 'user' row never
     *    (a different screen value is listed in `kept`). net_qty = disbursed − returned, as everywhere.
     *  - `rules`: the change moves what the rules count (ExcelParserService::withPlannedEstimate): a new net, or a planned
     *    quantity on a row with nothing disbursed / returned (an estimate row counts its planned quantity).
     *
     * @param array<int, array<string, mixed>> $materials wo_materials rows of one order
     * @param array<string, array<string, mixed>> $values valuesByCode()
     * @return array{updates:list<array{id:int,code:string,origin:string,before:array<string,mixed>,after:array<string,mixed>,notes:string,rules:bool}>,kept:list<array{id:int,code:string,why:string}>,missing:array<string,array<string,mixed>>,conflicts:array<string,list<string>>}
     */
    public static function plan(array $materials, array $values): array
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
                continue;
            }
            if (count($byNorm[$n]) > 1) {
                foreach ($byNorm[$n] as $m) {
                    $res['kept'][] = ['id' => (int)$m['id'], 'code' => (string)$m['material_code'], 'why' => 'الكود متكرر على الأمر (' . count($byNorm[$n]) . ' صفوف) — مش معروف أنهي صف'];
                }
                continue;
            }
            $m = $byNorm[$n][0];
            $origin = self::origin($m);
            $disb = (float)$m['disbursed_qty'];
            $ret = (float)$m['returned_qty'];
            $before = [];
            $after = [];
            $notes = [];
            if (($m['planned_qty'] ?? null) === null && $v['planned'] !== null) {
                $before['planned_qty'] = null;
                $after['planned_qty'] = $v['planned'];
                $notes[] = sprintf(self::NOTE_PLANNED, (int)$v['planned_doc']);
            }
            if ($v['issued'] !== null && abs($v['issued'] - $disb) >= 0.0005) {
                $may = in_array($origin, ['ysms', 'warehouse'], true) || ($origin === 'uds' && $disb == 0.0 && $ret == 0.0);
                if ($may) {
                    $before['disbursed_qty'] = $disb;
                    $before['net_qty'] = (float)$m['net_qty'];
                    $after['disbursed_qty'] = $v['issued'];
                    $after['net_qty'] = round($v['issued'] - $ret, 3);
                    $notes[] = sprintf($v['issued_src'] === 'warehouse' ? self::NOTE_ISSUED_WAREHOUSE : self::NOTE_ISSUED_YSMS, (int)$v['issued_doc']);
                } else {
                    $res['kept'][] = ['id' => (int)$m['id'], 'code' => (string)$m['material_code'],
                        'why' => 'كمية المستودع ' . $disb . ' مدخلة من مصدر تاني (مستخدم / SAP / ترحيل) — الشاشة بتقول ' . $v['issued']
                            . ($v['issued_src'] === 'warehouse' ? ' (المستخدم بالموقع)' : ' (المصروفة UDS)') . '؛ ما اتغيرتش'];
                }
            }
            if ($after === []) {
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
            $before['notes'] = $m['notes'];
            $after['notes'] = Helpers::strSub($oldNotes, 0, 500);
            $res['updates'][] = ['id' => (int)$m['id'], 'code' => (string)$m['material_code'], 'origin' => $origin,
                'before' => $before, 'after' => $after, 'notes' => implode(' · ', $notes), 'rules' => $rules];
        }
        return $res;
    }

    /**
     * Writes plan() updates (the caller holds the transaction). Returns the number of rows changed.
     *
     * @param list<array<string, mixed>> $updates
     */
    public static function applyUpdates(PDO $pdo, int $workOrderId, array $updates): int
    {
        $n = 0;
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
            $st = $pdo->prepare('UPDATE wo_materials SET ' . implode(', ', $set) . ' WHERE id = :id AND work_order_id = :wo');
            $st->execute($params);
            $n += $st->rowCount() > 0 ? 1 : 0;
        }
        return $n;
    }
}
