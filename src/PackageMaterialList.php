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
 *  - a scanned list is never parsed from its OCR text (the whole-page OCR reads the table column by column and drops its
 *    blank cells, so the cell order is not known); it is read only from the cell-grid block extract_pdf.py adds for it
 *    («--- MATERIAL LIST GRID (cells) ---», gridRows: every row checked by Balance = Planned − Actual and the S/N run;
 *    docs/matlist_reader_cause_2026-12-10.md).
 * Read-only: nothing is stored; the engine (SmartSuggestionEngine) and the rules (RulesEngine V-48 / V-49) read it.
 */
final class PackageMaterialList
{
    /** Printed headers every material-list page carries (English: the Arabic headers come in presentation forms). */
    private const MARKERS = ['material list', 'actual quantity', 'planned quantity'];

    /** The cell-grid block of a scanned material list (scripts/extract_pdf.py ML_GRID_HEADER). */
    public const GRID_HEADER = '--- MATERIAL LIST GRID (cells) ---';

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
        $gridPages = [];
        $gridUnreadable = false;
        $prevGridLastSn = null;
        $prevGridPage = null;
        foreach (self::pagesOf($text) as $pageNo => $pageText) {
            if ($prevGridPage !== null && $pageNo !== $prevGridPage + 1) {
                $prevGridLastSn = null; // a continuation page must come right after the page it continues
            }
            $grid = null;
            $gridAt = strpos($pageText, self::GRID_HEADER);
            if ($gridAt !== false) {
                // a scanned list read cell by cell (scripts/extract_pdf.py matlist_grid_rows): the page's own text is read
                // first (a digital page behind a full-page image keeps its vector cells); the grid only when that text gives
                // no list
                $grid = substr($pageText, $gridAt);
                $pageText = substr($pageText, 0, $gridAt);
            }
            $low = strtolower($pageText);
            $isList = true;
            foreach (self::MARKERS as $mk) {
                if (!str_contains($low, $mk)) {
                    $isList = false;
                    break;
                }
            }
            if (!$isList) {
                if ($grid !== null) {
                    self::takeGrid($grid, $pageNo, $prevGridLastSn, $rows, $pages, $unreadable, $gridPages, $gridUnreadable);
                    $prevGridPage = $pageNo;
                }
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
                if ($grid !== null) {
                    self::takeGrid($grid, $pageNo, $prevGridLastSn, $rows, $pages, $unreadable, $gridPages, $gridUnreadable);
                    $prevGridPage = $pageNo;
                    continue;
                }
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
                if ($grid !== null) {
                    self::takeGrid($grid, $pageNo, $prevGridLastSn, $rows, $pages, $unreadable, $gridPages, $gridUnreadable);
                    $prevGridPage = $pageNo;
                    continue;
                }
                $unreadable[] = $pageNo;
                continue;
            }
            $pages[] = $pageNo;
            array_push($rows, ...$pageRows);
        }
        if ($gridUnreadable && $gridPages !== []) {
            // one page of a scanned list not read: no page of it is used — its other pages alone would leave every material
            // of the unread page «not on the list» (not billed) instead of «no list» (the old quantity + V-48). Limit: a
            // continuation page the reader did not recognise as the form at all (no grid block) is not seen here; its
            // first page is then taken alone — a page starting past S/N 1 is still refused (takeGrid)
            $rows = array_values(array_filter($rows, static fn(array $r): bool => !in_array($r['page'], $gridPages, true)));
            $pages = array_values(array_diff($pages, $gridPages));
            $unreadable = array_values(array_unique(array_merge($unreadable, $gridPages)));
            sort($unreadable);
        }
        return ['rows' => $rows, 'pages' => $pages, 'unreadable' => $unreadable];
    }

    /**
     * One page's cell-grid block into the page's rows (or the page unreadable). A page that starts past S/N 1 is taken
     * only right after a grid page of the same document that ends at the S/N before it (a first row lost at the top of a
     * page would otherwise go unnoticed).
     *
     * @param list<array<string, mixed>> $rows
     * @param list<int> $pages
     * @param list<int> $unreadable
     * @param list<int> $gridPages
     */
    private static function takeGrid(string $grid, int $pageNo, ?int &$prevGridLastSn, array &$rows, array &$pages, array &$unreadable,
        array &$gridPages, bool &$gridUnreadable): void
    {
        $pageRows = self::gridRows($grid);
        if ($pageRows !== null && $pageRows[0]['sn'] !== 1 && ($prevGridLastSn === null || $pageRows[0]['sn'] !== $prevGridLastSn + 1)) {
            $pageRows = null;
        }
        if ($pageRows === null) {
            $unreadable[] = $pageNo;
            $gridUnreadable = true;
            $prevGridLastSn = null;
            return;
        }
        foreach ($pageRows as $k => $r) {
            $pageRows[$k]['page'] = $pageNo;
        }
        $pages[] = $pageNo;
        $gridPages[] = $pageNo;
        $prevGridLastSn = $pageRows[count($pageRows) - 1]['sn'];
        array_push($rows, ...$pageRows);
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

    /**
     * The rows of one cell-grid block («MLGRID|sn|code|group|unit|planned|actual|balance», «?» = a cell not read), or null
     * when the page is unreadable: every row must be read whole, must hold «الفارق Balance = المخطط − المنفذ» (the form's
     * own arithmetic: a third cell read on its own) and the rows must run S/N 1, 2, 3 … (or k, k+1 … on a continuation
     * page). One row that fails makes the whole page unreadable — no row of it is used, nothing is filled. Limit: with a
     * Balance of 0 the check only says Planned = Actual, so the same digit misread alike in both cells would pass; the
     * reader's per-glyph width check (extract_pdf.py _ml_shape_ok) is what guards that case.
     *
     * @return list<array{code:string,norm:string,group:string,unit:string,actual:float,planned:float,sn:int}>|null
     */
    private static function gridRows(string $pageText): ?array
    {
        $rows = [];
        foreach (preg_split('/\R/u', $pageText) ?: [] as $line) {
            $line = trim($line);
            if (!str_starts_with($line, 'MLGRID|')) {
                continue;
            }
            $c = explode('|', $line);
            if (count($c) !== 8) {
                return null;
            }
            [, $sn, $code, $group, $unit, $plannedCell, $actualCell, $balanceCell] = $c;
            // whole numbers only (none of the 242 figures of the 23 approved golden packages has a fraction; a «.» read is a
            // fraction or a thousands separator read wrong — not read)
            if (preg_match('/^\d*$/', $plannedCell) !== 1 || preg_match('/^\d*$/', $actualCell) !== 1 || preg_match('/^-?\d+$|^$/', $balanceCell) !== 1) {
                return null;
            }
            $planned = self::num($plannedCell === '' ? '0' : $plannedCell);
            $actual = self::num($actualCell === '' ? '0' : $actualCell);
            $neg = str_starts_with($balanceCell, '-');
            $balanceAbs = self::num($balanceCell === '' ? '0' : ($neg ? substr($balanceCell, 1) : $balanceCell));
            if ($planned === null || $actual === null || $balanceAbs === null || preg_match(self::UNIT_RE, $unit) !== 1
                || preg_match('/^[1-9]\d{9}$/', $group) !== 1 || preg_match('/^0?[1-9]\d{6}$/', $code) !== 1
                || preg_match('/^[1-9]\d{0,3}$/', $sn) !== 1) {
                return null;
            }
            if (abs(($planned - $actual) - ($neg ? -$balanceAbs : $balanceAbs)) > 0.0005) {
                return null;
            }
            // the code must be a known material (references/materials_catalog.csv): neither the Balance nor the S/N run
            // checks the code, and a digit read wrong alike in every variant (252062016 row 14: 8372001 read 6372001)
            // would bill a material that is not on the list and leave the real one «not on the list». The group is not
            // checked against the catalog: the SEC form and the catalog differ on it (8421001: 1030101001 on 3 packages,
            // 1030101011 in the catalog)
            if (MaterialCatalog::lookup($code) === null) {
                return null;
            }
            $rows[] = ['code' => $code, 'norm' => ltrim($code, '0'), 'group' => $group, 'unit' => $unit, 'actual' => $actual,
                'planned' => $planned, 'sn' => (int)$sn];
        }
        if ($rows === []) {
            return null;
        }
        foreach ($rows as $k => $r) {
            if ($r['sn'] !== $rows[0]['sn'] + $k) {
                return null;
            }
        }
        return $rows;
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
