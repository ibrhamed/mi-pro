<?php
declare(strict_types=1);

namespace MiPro;

/**
 * The «قائمة المواد (Material List)» page of an approved / submitted work-order package — the official as-built source
 * of the cable laying (304*) and kit (305*) items (owner reference engine, ADR-154: «المنفذ من كشف مواد الحزمة فقط»;
 * D:\Deskt\mq-whsource docs/DECISION_LOG.md:1150-1153, app/asbuilt_rules.py:372-379). In the 23 approved golden packages
 * every billed 304* quantity equals the «الكمية المنفذة / Actual Quantity» of its material, with no allowance
 * (docs/references/material-item-evidence.md «No allowance»); the warehouse «المستخدم بالموقع» and the UDS figures are
 * not the as-built.
 *
 * Read from the OCR text MI PRO already stores for the package (wo_ocr_results.extracted_text, scripts/extract_pdf.py:
 * one vector cell per line, «--- PAGE n ---» per page). A page is a material list only when it carries the printed
 * headers «Material List», «Actual Quantity» and «Planned Quantity». Each row of the SEC form is printed as six cells:
 *   ACTUAL · PLANNED · UNIT · MAT GROUP (10 digits) · MATERIAL CODE (7 digits, or 8 with a leading 0) · S/N
 * (242139214 p.5: «90 / 95 / M / 1010101007 / 8111007 / 2»; 252017451 p.5: «7877 / 15952 / M / 1010102003 / 8114004 / 1»).
 * The description and «الفارق / Balance» columns are printed apart from the cells and are not read. Nothing is guessed:
 *  - a page whose rows do not run S/N 1, 2, 3 … (or k, k+1 … on a continuation page) is «unreadable» — none of its rows
 *    is used (a cell read wrong breaks the run);
 *  - the same material with two different figures (two copies / two documents) is a conflict — not used;
 *  - a scanned (OCR-only) list is never parsed (its cell order is not known), so it counts as no list.
 * Read-only: nothing is stored; the engine (SmartSuggestionEngine) and the rules (RulesEngine V-48 / V-49) read it.
 */
final class PackageMaterialList
{
    /** Printed headers every material-list page carries (English: the Arabic headers come in presentation forms). */
    private const MARKERS = ['material list', 'actual quantity', 'planned quantity'];

    /** A unit cell of the SEC form (M, EA, KIT, SET, PCS, M2 …). */
    private const UNIT_RE = '/^(?:[A-Z][A-Z0-9]{0,4}|م|عدد|طقم)$/u';

    /**
     * The material-list rows of one OCR text.
     *
     * @return array{rows:list<array{code:string,norm:string,group:string,unit:string,actual:float,planned:float,sn:int,page:int}>, pages:list<int>, unreadable:list<int>}
     */
    public static function parse(string $text): array
    {
        $rows = [];
        $pages = [];
        $unreadable = [];
        foreach (self::pagesOf($text) as $pageNo => $pageText) {
            $low = strtolower($pageText);
            $isList = true;
            foreach (self::MARKERS as $mk) {
                if (!str_contains($low, $mk)) {
                    $isList = false;
                    break;
                }
            }
            if (!$isList) {
                continue;
            }
            $cells = [];
            foreach (preg_split('/\R/u', $pageText) ?: [] as $line) {
                $t = trim($line);
                if ($t !== '') {
                    $cells[] = $t;
                }
            }
            $pageRows = [];
            $n = count($cells);
            for ($i = 0; $i + 5 < $n; $i++) {
                $row = self::rowAt($cells, $i);
                if ($row === null) {
                    continue;
                }
                $row['page'] = $pageNo;
                $pageRows[] = $row;
                $i += 5;
            }
            if ($pageRows === []) {
                $unreadable[] = $pageNo;
                continue;
            }
            // the S/N run must hold (1, 2, 3 … or k, k+1 … on a continuation page)
            $first = $pageRows[0]['sn'];
            $ok = true;
            foreach ($pageRows as $k => $r) {
                if ($r['sn'] !== $first + $k) {
                    $ok = false;
                    break;
                }
            }
            if (!$ok) {
                $unreadable[] = $pageNo;
                continue;
            }
            $pages[] = $pageNo;
            array_push($rows, ...$pageRows);
        }
        return ['rows' => $rows, 'pages' => $pages, 'unreadable' => $unreadable];
    }

    /**
     * The as-built of an order from its OCR rows (wo_ocr_results; the newest row of each document only).
     * `found` = at least one readable material-list page; `rows` by material code without leading zeros; a material with
     * two different figures is in `conflicts` (and not in `rows`).
     *
     * @param array<int, array<string, mixed>> $ocrRows
     * @return array{found:bool, rows:array<string, array{code:string,group:string,unit:string,actual:float,planned:float,page:int,doc:int}>, conflicts:array<string, string>, sources:list<string>, unreadable:list<string>}
     */
    public static function fromOcrResults(array $ocrRows): array
    {
        $latest = [];
        foreach ($ocrRows as $o) {
            $doc = (int)($o['document_id'] ?? 0);
            $id = (int)($o['id'] ?? 0);
            $key = $doc > 0 ? 'd' . $doc : 'o' . $id;
            if (!isset($latest[$key]) || $id > (int)($latest[$key]['id'] ?? 0)) {
                $latest[$key] = $o;
            }
        }
        $rows = [];
        $conflicts = [];
        $sources = [];
        $unreadable = [];
        foreach ($latest as $o) {
            $doc = (int)($o['document_id'] ?? 0);
            $parsed = self::parse((string)($o['extracted_text'] ?? ''));
            foreach ($parsed['pages'] as $p) {
                $sources[] = ($doc > 0 ? 'مستند #' . $doc . ' ' : '') . 'ص' . $p;
            }
            foreach ($parsed['unreadable'] as $p) {
                $unreadable[] = ($doc > 0 ? 'مستند #' . $doc . ' ' : '') . 'ص' . $p;
            }
            foreach ($parsed['rows'] as $r) {
                $norm = $r['norm'];
                if (isset($conflicts[$norm])) {
                    continue;
                }
                if (isset($rows[$norm])) {
                    $prev = $rows[$norm];
                    if (abs($prev['actual'] - $r['actual']) > 0.0005 || abs($prev['planned'] - $r['planned']) > 0.0005) {
                        $conflicts[$norm] = sprintf('%s: ص%d المنفذ %s والمخطط %s ≠ ص%d المنفذ %s والمخطط %s', $norm,
                            $prev['page'], self::fmt($prev['actual']), self::fmt($prev['planned']), $r['page'], self::fmt($r['actual']), self::fmt($r['planned']));
                        unset($rows[$norm]);
                    }
                    continue;
                }
                $rows[$norm] = ['code' => $r['code'], 'group' => $r['group'], 'unit' => $r['unit'], 'actual' => $r['actual'],
                    'planned' => $r['planned'], 'page' => $r['page'], 'doc' => $doc];
            }
        }
        return ['found' => $sources !== [], 'rows' => $rows, 'conflicts' => $conflicts, 'sources' => $sources, 'unreadable' => $unreadable];
    }

    /** «8111007 (ص5: المنفذ 90)» — the provenance text of one as-built row. */
    public static function provenance(array $row): string
    {
        return 'قائمة مواد الحزمة' . ((int)($row['doc'] ?? 0) > 0 ? ' مستند #' . (int)$row['doc'] : '') . ' ص' . (int)$row['page']
            . ': المنفذ ' . self::fmt((float)$row['actual']) . ' · المخطط ' . self::fmt((float)$row['planned']);
    }

    public static function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
    }

    /** @return array<int, string> page number => its text (a text without page marks = page 1) */
    private static function pagesOf(string $text): array
    {
        $out = [];
        $page = 1;
        $buf = '';
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (preg_match('/^\s*--- PAGE (\d+)/', $line, $m) === 1) {
                if (trim($buf) !== '') {
                    $out[$page] = ($out[$page] ?? '') . $buf;
                }
                $page = (int)$m[1];
                $buf = '';
                continue;
            }
            $buf .= $line . "\n";
        }
        if (trim($buf) !== '') {
            $out[$page] = ($out[$page] ?? '') . $buf;
        }
        return $out;
    }

    /**
     * Six cells from $i as one row (ACTUAL · PLANNED · UNIT · GROUP · CODE · S/N), or null.
     *
     * @param list<string> $cells
     * @return array{code:string,norm:string,group:string,unit:string,actual:float,planned:float,sn:int}|null
     */
    private static function rowAt(array $cells, int $i): ?array
    {
        $actual = self::num($cells[$i]);
        $planned = self::num($cells[$i + 1]);
        $unit = strtoupper($cells[$i + 2]);
        $group = $cells[$i + 3];
        $code = $cells[$i + 4];
        $sn = $cells[$i + 5];
        if ($actual === null || $planned === null || preg_match(self::UNIT_RE, $unit) !== 1 || preg_match('/^[1-9]\d{9}$/', $group) !== 1
            || preg_match('/^0?[1-9]\d{6}$/', $code) !== 1 || preg_match('/^[1-9]\d{0,3}$/', $sn) !== 1) {
            return null;
        }
        return ['code' => $code, 'norm' => ltrim($code, '0'), 'group' => $group, 'unit' => $unit, 'actual' => $actual,
            'planned' => $planned, 'sn' => (int)$sn];
    }

    /** A non-negative quantity cell («90», «7,877», «12.5»), or null. */
    private static function num(string $cell): ?float
    {
        $c = str_replace(',', '', trim($cell));
        if (preg_match('/^\d+(?:\.\d+)?$/', $c) !== 1) {
            return null;
        }
        return (float)$c;
    }
}
