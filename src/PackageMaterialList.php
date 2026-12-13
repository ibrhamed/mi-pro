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
 *    docs/matlist_reader_cause_2026-12-10.md). Batch 31 (A2): a scanned list is accepted row by row, not page by page — a
 *    row that does not check, or whose «المنفذ» was not read, is «غير مقروء: أدخله» for its material only.
 *  - the office material list (digital PDF, Arabic headers «الكمية المخططة / الكمية المنفذة», no «Actual Quantity»,
 *    unit «EA» or «(EA) قطعة», S/N that may skip numbers) is read only from the positional row block extract_pdf.py adds
 *    for it («--- MATERIAL LIST ROWS (positions) ---», takeRows): a row is accepted only when every cell was read and
 *    actual − planned = difference, else it is «غير مقروء: أدخله» for its material.
 * Read-only: nothing is stored; the engine (SmartSuggestionEngine) and the rules (RulesEngine V-48 / V-49) read it.
 */
final class PackageMaterialList
{
    /** Printed headers every material-list page carries (English: the Arabic headers come in presentation forms). */
    private const MARKERS = ['material list', 'actual quantity', 'planned quantity'];

    /** The cell-grid block of a scanned material list (scripts/extract_pdf.py ML_GRID_HEADER). */
    public const GRID_HEADER = '--- MATERIAL LIST GRID (cells) ---';

    /** The positional row block of the office material list (scripts/extract_pdf.py ML_ROWS_HEADER). */
    public const ROWS_HEADER = '--- MATERIAL LIST ROWS (positions) ---';

    /** A unit cell of the SEC form (M, EA, KIT, SET, PCS, M2 …). */
    private const UNIT_RE = '/^(?:[A-Z][A-Z0-9]{0,4}|م|عدد|طقم)$/u';

    /**
     * The reading of a document is the office material list and nothing else: every page of the file («PDF_PAGES», written
     * by scripts/extract_pdf.py) carries its positional row block with a row, and no sketch segment label. A drawing, a
     * certificate, any other page or a page with no text beside the list = false; page count not in the reading = false.
     */
    public static function isOfficeListOnly(string $text): bool
    {
        $blocks = OcrService::pageBlocks($text);
        if (preg_match('/^PDF_PAGES: (\d+)\b/m', $text, $m) !== 1 || count($blocks) !== (int)$m[1]) {
            return false;
        }
        foreach (array_column($blocks, 'text') as $page) {
            $at = strpos($page, self::ROWS_HEADER);
            if ($at === false || !str_contains(substr($page, $at), 'MLROW|')) {
                return false;
            }
        }
        return preg_match('/' . OcrService::SKETCH_LABEL_RE . '/', $text) !== 1;
    }

    /**
     * Marks (`office_list_only`) each «الكروكي» document whose newest reading is the office material list only. Only a
     * whole document: a section of a split bundle, the bundle itself and a document with no stored reading stay unmarked,
     * and so does a file the employee picked by hand as «الكروكي» (kind_why). The doc_type never changes.
     *
     * @param array<int, array<string, mixed>> $docs wo_documents rows
     * @param array<int, array<string, mixed>> $ocrResults OcrService::listByOrder (newest first)
     * @return array<int, array<string, mixed>>
     */
    public static function markOfficeListOnly(array $docs, array $ocrResults): array
    {
        $newest = [];
        foreach ($ocrResults as $o) {
            $newest[(int)($o['document_id'] ?? 0)] ??= (string)($o['extracted_text'] ?? '');
        }
        foreach ($docs as $i => $d) {
            if (($d['doc_type'] ?? '') === 'sketch' && ($d['parent_doc_id'] ?? null) === null && ($d['parse_status'] ?? '') !== 'split'
                && ($d['kind_why'] ?? null) !== DocumentRepository::KIND_BY_EMPLOYEE && self::isOfficeListOnly($newest[(int)($d['id'] ?? 0)] ?? '')) {
                $docs[$i]['office_list_only'] = true;
            }
        }
        return $docs;
    }

    /**
     * «A sketch is on the order»: a «الكروكي» document that is not the office material list only (markOfficeListOnly).
     *
     * @param array<int, array<string, mixed>> $docs
     */
    public static function hasSketch(array $docs): bool
    {
        foreach ($docs as $d) {
            if (($d['doc_type'] ?? '') === 'sketch' && empty($d['office_list_only'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * The material-list rows of one OCR text.
     *
     * Batch 31 (A2): `unread` = the rows of a scanned list whose «المنفذ» (or whole row) was not confirmed, by material —
     * «غير مقروء: أدخله», never a figure; `partial` = the scanned pages where a row's material was not read or a S/N was
     * skipped (gridRows).
     *
     * A row of the positional block carries its printed description too (`desc`).
     *
     * @return array{rows:list<array{code:string,norm:string,group:string,unit:string,actual:float,planned:float,sn:int,page:int,desc?:string}>, pages:list<int>, unreadable:list<int>, unread:list<array{code:string,norm:string,group:string,unit:string,planned:?float,sn:?int,why:string,page:int}>, partial:list<int>}
     */
    public static function parse(string $text): array
    {
        $rows = [];
        $pages = [];
        $unreadable = [];
        $unread = [];
        $partial = [];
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
            $block = null;
            $blockAt = strpos($pageText, self::ROWS_HEADER);
            if ($blockAt !== false) {
                $block = substr($pageText, $blockAt);
                $pageText = substr($pageText, 0, $blockAt);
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
                if ($block !== null) {
                    self::takeRows($block, $pageNo, $rows, $pages, $unreadable, $unread, $partial);
                } elseif ($grid !== null) {
                    self::takeGrid($grid, $pageNo, $prevGridLastSn, $rows, $pages, $unreadable, $gridPages, $gridUnreadable, $unread, $partial);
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
                    self::takeGrid($grid, $pageNo, $prevGridLastSn, $rows, $pages, $unreadable, $gridPages, $gridUnreadable, $unread, $partial);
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
                    self::takeGrid($grid, $pageNo, $prevGridLastSn, $rows, $pages, $unreadable, $gridPages, $gridUnreadable, $unread, $partial);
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
            $unread = array_values(array_filter($unread, static fn(array $r): bool => !in_array($r['page'], $gridPages, true)));
            $partial = array_values(array_diff($partial, $gridPages));
            $pages = array_values(array_diff($pages, $gridPages));
            $unreadable = array_values(array_unique(array_merge($unreadable, $gridPages)));
            sort($unreadable);
        }
        return ['rows' => $rows, 'pages' => $pages, 'unreadable' => $unreadable, 'unread' => $unread, 'partial' => $partial];
    }

    /**
     * One page's cell-grid block into the page's rows (or the page unreadable). A page that starts past S/N 1 is taken
     * only right after a grid page of the same document that ends at the S/N before it (a first row lost at the top of a
     * page would otherwise go unnoticed). Batch 31 (A2): the page's first S/N is the one its run of read S/N gives
     * (gridRows `start`); a page with no S/N read at all is taken as `partial` (whether a row was lost is not known).
     *
     * @param list<array<string, mixed>> $rows
     * @param list<int> $pages
     * @param list<int> $unreadable
     * @param list<int> $gridPages
     * @param list<array<string, mixed>> $unread
     * @param list<int> $partial
     */
    private static function takeGrid(string $grid, int $pageNo, ?int &$prevGridLastSn, array &$rows, array &$pages, array &$unreadable,
        array &$gridPages, bool &$gridUnreadable, array &$unread, array &$partial): void
    {
        $g = self::gridRows($grid);
        if ($g !== null && $g['start'] > 0 && $g['start'] !== 1 && ($prevGridLastSn === null || $g['start'] !== $prevGridLastSn + 1)) {
            $g = null;
        }
        if ($g === null) {
            $unreadable[] = $pageNo;
            $gridUnreadable = true;
            $prevGridLastSn = null;
            return;
        }
        foreach ($g['rows'] as $r) {
            $rows[] = $r + ['page' => $pageNo];
        }
        foreach ($g['unread'] as $r) {
            $unread[] = $r + ['page' => $pageNo];
        }
        if ($g['partial'] || $g['start'] === 0) {
            $partial[] = $pageNo;
        }
        $pages[] = $pageNo;
        $gridPages[] = $pageNo;
        $prevGridLastSn = $g['last'] > 0 ? $g['last'] : null;
    }

    /**
     * One page's positional row block («MLROW|sn|code|group|unit|planned|actual|difference|description», «?» = a cell
     * not read) into the page's rows. Each row stands on its own: accepted when all its cells are read and actual − planned =
     * difference; a row whose code was read but not the rest is `unread` (the material is known, its figures are not); a row
     * whose code was not read makes the page `partial`. The S/N column may skip numbers: no S/N run is checked.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<int> $pages
     * @param list<int> $unreadable
     * @param list<array<string, mixed>> $unread
     * @param list<int> $partial
     */
    private static function takeRows(string $block, int $pageNo, array &$rows, array &$pages, array &$unreadable, array &$unread,
        array &$partial): void
    {
        $seen = false;
        foreach (preg_split('/\R/u', $block) ?: [] as $line) {
            $c = explode('|', self::plainArabic(trim($line)), 9);
            if ($c[0] !== 'MLROW' || count($c) !== 9) {
                continue;
            }
            $seen = true;
            [, $snCell, $code, $group, $unitCell, $plannedCell, $actualCell, $diffCell, $desc] = array_map('trim', $c);
            if (preg_match('/^0?[1-9]\d{6}$/', $code) !== 1) {
                $partial[] = $pageNo;
                continue;
            }
            $sn = preg_match('/^[1-9]\d{0,3}$/', $snCell) === 1 ? (int)$snCell : null;
            $group = preg_match('/^[1-9]\d{9}$/', $group) === 1 ? $group : '';
            $unit = self::unitOfCell($unitCell);
            $planned = self::num($plannedCell);
            $actual = self::num($actualCell);
            $diff = preg_match('/^([+-]?)(\d[\d,]*(?:\.\d+)?)$/', $diffCell, $m) === 1
                ? ($m[1] === '-' ? -1.0 : 1.0) * (float)str_replace(',', '', $m[2]) : null;
            $desc = $desc === '?' ? '' : $desc;
            $row = ['code' => $code, 'norm' => ltrim($code, '0'), 'group' => $group, 'unit' => $unit ?? '', 'desc' => $desc];
            $whole = $sn !== null && $group !== '' && $unit !== null && $planned !== null && $desc !== '';
            if ($actual === null || !$whole || $diff === null || abs(($actual - $planned) - $diff) > 0.0005) {
                $unread[] = $row + ['planned' => $planned, 'sn' => $sn, 'why' => $actual === null ? 'actual' : 'check', 'page' => $pageNo];
                continue;
            }
            $rows[] = $row + ['actual' => $actual, 'planned' => $planned, 'sn' => $sn, 'page' => $pageNo];
        }
        if ($seen) {
            $pages[] = $pageNo;
        } else {
            $unreadable[] = $pageNo;
        }
    }

    /** The unit of a positional cell: «EA», «(EA) قطعة», «قطعة» → EA, «متر» → M; null = not a unit. */
    private static function unitOfCell(string $cell): ?string
    {
        if (preg_match('/\(\s*([A-Za-z][A-Za-z0-9]{0,4})\s*\)/', $cell, $m) === 1) {
            return strtoupper($m[1]);
        }
        $cell = ['قطعة' => 'EA', 'متر' => 'M'][$cell] ?? $cell;
        return preg_match(self::UNIT_RE, strtoupper($cell)) === 1 ? strtoupper($cell) : null;
    }

    /** Arabic presentation forms (the shaped glyphs a PDF text layer may carry) back to the plain letters. */
    private static function plainArabic(string $s): string
    {
        if (!class_exists(\Normalizer::class)) {
            return $s; // extract_pdf.py normalises the block already
        }
        $n = \Normalizer::normalize($s, \Normalizer::FORM_KC);
        return is_string($n) ? $n : $s;
    }

    /**
     * The as-built of an order from its OCR rows (wo_ocr_results; the newest row of each document only).
     * `found` = at least one readable material-list page; `rows` by material code without leading zeros; a material with
     * two different figures is in `conflicts` (and not in `rows`). Batch 31 (A2): `unread` = a listed material whose row
     * was read but whose «المنفذ» was not (or whose row did not check), and that no other page / document gives — the
     * employee enters it («غير مقروء: أدخله»); `partial` = the list pages where a row's material was not read (a material
     * not in `rows` may still be on them).
     *
     * @param array<int, array<string, mixed>> $ocrRows
     * @return array{found:bool, rows:array<string, array{code:string,group:string,unit:string,actual:float,planned:float,page:int,doc:int,where:string}>, conflicts:array<string, string>, sources:list<string>, unreadable:list<string>, unread:array<string, array{code:string,page:int,doc:int,why:string,where:string}>, partial:list<string>, conflict_copies:array<string, list<array{actual:?float,where:string}>>}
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
        $unread = [];
        $partial = [];
        $copies = []; // material => every row read of it («المنفذ» + where), kept for the conflicted ones
        foreach ($latest as $o) {
            $doc = (int)($o['document_id'] ?? 0);
            $parsed = self::parse((string)($o['extracted_text'] ?? ''));
            foreach ($parsed['pages'] as $p) {
                $sources[] = ($doc > 0 ? 'مستند #' . $doc . ' ' : '') . 'ص' . $p;
            }
            foreach ($parsed['unreadable'] as $p) {
                $unreadable[] = ($doc > 0 ? 'مستند #' . $doc . ' ' : '') . 'ص' . $p;
            }
            // review L4 (batch 31): the employee's labels name the file, never «مستند #id» (the id stays in `doc`)
            $file = trim((string)($o['original_name'] ?? '')) !== '' ? '«' . trim((string)$o['original_name']) . '» ' : '';
            foreach ($parsed['partial'] as $p) {
                $partial[] = $file . 'ص' . $p;
            }
            foreach ($parsed['unread'] as $r) {
                $unread[$r['norm']] ??= ['code' => $r['code'], 'page' => $r['page'], 'doc' => $doc, 'why' => $r['why'],
                    'where' => $file . 'ص' . $r['page'] . ($r['sn'] !== null ? ' مسلسل ' . $r['sn'] : ''),
                    'group' => $r['group'], 'desc' => (string)($r['desc'] ?? '')];
            }
            foreach ($parsed['rows'] as $r) {
                $norm = $r['norm'];
                $where = $file . 'ص' . $r['page'] . ($r['sn'] > 0 ? ' مسلسل ' . $r['sn'] : '');
                $copies[$norm][] = ['actual' => $r['actual'], 'where' => $where];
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
                    'planned' => $r['planned'], 'page' => $r['page'], 'doc' => $doc, 'where' => $where, 'desc' => (string)($r['desc'] ?? '')];
            }
        }
        $conflictCopies = array_intersect_key($copies, $conflicts);
        foreach (array_intersect_key($unread, $conflicts) as $norm => $u) {
            $conflictCopies[$norm][] = ['actual' => null, 'where' => $u['where']]; // a copy whose «المنفذ» is not known
        }
        // a material another page / document gives (or holds in conflict) is not «unread»
        $unread = array_diff_key($unread, $rows, $conflicts);
        return ['found' => $sources !== [], 'rows' => $rows, 'conflicts' => $conflicts, 'sources' => $sources, 'unreadable' => $unreadable,
            'unread' => $unread, 'partial' => $partial, 'conflict_copies' => $conflictCopies];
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
     * when the page gives no row at all. Batch 31 (A2, coordinator's design note docs/design_A2_C_D_exit_test_2026-12-11.md,
     * exit test 262003121 p.4: 11 rows read, S/N «?» on the first and last, two «المنفذ» «?» — the old page-level rule
     * dropped the whole page, so every 304 / 305 line went): acceptance is per ROW, never per page.
     *  1. a row is accepted when its material code (a known material, references/materials_catalog.csv) and its group were
     *     read AND its own arithmetic holds: «الفارق Balance = المخطط − المنفذ» (a third cell read on its own);
     *  2. the S/N that were read must increase with no duplicate (the longest run that leaves room for the unread S/N
     *     between them); an unread S/N does not reject its row as long as its place keeps that order; a read S/N off that
     *     run rejects its row;
     *  3. a row whose «المنفذ» was not read («?»), its code and group read, is `unread`: «غير مقروء: أدخله» for that
     *     material only — never guessed (not even from Planned − Balance), never 0, nothing filled from elsewhere;
     *  4. a rejected row whose code was read is `unread` too (its figures not confirmed: the employee enters it); a row whose
     *     code was not read, or a run that skips a S/N, makes the page `partial` (a material of the list may be unknown).
     * The same material with two different figures stays a conflict (fromOcrResults, unchanged). Limit (as before): with a
     * Balance of 0 the check only says Planned = Actual, so the same digit misread alike in both cells would pass; the
     * reader's per-glyph width check (extract_pdf.py _ml_shape_ok) is what guards that case.
     *
     * @return array{rows:list<array{code:string,norm:string,group:string,unit:string,actual:float,planned:float,sn:int}>, unread:list<array{code:string,norm:string,group:string,unit:string,planned:?float,sn:?int,why:string}>, partial:bool, start:int, last:int}|null
     */
    private static function gridRows(string $pageText): ?array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $pageText) ?: [] as $line) {
            $line = trim($line);
            if (str_starts_with($line, 'MLGRID|')) {
                $lines[] = explode('|', $line);
            }
        }
        if ($lines === []) {
            return null;
        }
        // each printed row: its S/N (null = not read) and what its cells say
        $cand = [];
        foreach ($lines as $pos => $c) {
            $snCell = count($c) === 8 ? $c[1] : '?';
            $sn = preg_match('/^[1-9]\d{0,3}$/', $snCell) === 1 ? (int)$snCell : null;
            $cand[$pos] = ['sn' => $sn, 'row' => count($c) === 8 ? self::gridRow($c) : ['state' => 'unknown']];
        }
        // rule 2: the longest run of read S/N that increases and leaves room for every row between two of them
        // (S/N j − S/N i ≥ rows between); the first needs room for the rows above it (S/N ≥ its place + 1)
        $read = array_values(array_filter(array_keys($cand), static fn(int $p): bool => $cand[$p]['sn'] !== null));
        $best = [];
        $prev = [];
        foreach ($read as $k => $p) {
            $best[$k] = $cand[$p]['sn'] >= $p + 1 ? 1 : 0;
            $prev[$k] = null;
            for ($j = 0; $j < $k; $j++) {
                $q = $read[$j];
                if ($best[$j] > 0 && $cand[$p]['sn'] - $cand[$q]['sn'] >= $p - $q && $best[$j] + 1 > $best[$k]) {
                    $best[$k] = $best[$j] + 1;
                    $prev[$k] = $j;
                }
            }
        }
        $inRun = [];
        if ($best !== [] && max($best) > 0) {
            $k = (int)array_search(max($best), $best, true);
            for (; $k !== null; $k = $prev[$k]) {
                $inRun[$read[$k]] = true;
            }
        }
        $runPos = array_keys($inRun);
        sort($runPos);
        $partial = false;
        foreach ($runPos as $i => $p) {
            if ($i > 0 && $cand[$p]['sn'] - $cand[$runPos[$i - 1]]['sn'] !== $p - $runPos[$i - 1]) {
                $partial = true; // a S/N skipped: a printed row the reader did not give
            }
        }
        $rows = [];
        $unread = [];
        foreach ($cand as $pos => $cd) {
            $r = $cd['row'];
            if ($r['state'] === 'unknown') {
                $partial = true;
                continue;
            }
            $snOk = $cd['sn'] === null || isset($inRun[$pos]);
            if ($r['state'] === 'ok' && $snOk) {
                $rows[] = $r['row'] + ['sn' => (int)$cd['sn'], 'pos' => $pos];
                continue;
            }
            $unread[] = ['code' => $r['row']['code'], 'norm' => $r['row']['norm'], 'group' => $r['row']['group'], 'unit' => $r['row']['unit'],
                'planned' => $r['row']['planned'], 'sn' => $cd['sn'], 'why' => !$snOk ? 'sn' : $r['state']];
        }
        if ($rows === [] && $unread === []) {
            return null;
        }
        // the page's first and last S/N (by the run): a continuation page is checked against them (takeGrid)
        $start = $runPos === [] ? 0 : $cand[$runPos[0]]['sn'] - $runPos[0];
        $last = $runPos === [] ? 0 : $cand[$runPos[count($runPos) - 1]]['sn'] + (count($cand) - 1 - $runPos[count($runPos) - 1]);
        // an accepted row whose S/N was not read takes the S/N its place gives (only where the run fixes it: no skip)
        foreach ($rows as $i => $r) {
            if ($r['sn'] === 0 && $start > 0 && !$partial) {
                $rows[$i]['sn'] = $start + $r['pos'];
            }
            unset($rows[$i]['pos']);
        }
        return ['rows' => array_values($rows), 'unread' => $unread, 'partial' => $partial, 'start' => $start, 'last' => $last];
    }

    /**
     * One MLGRID line read on its own (batch 31 A2): state ok (code + group read, Balance = Planned − Actual), actual (the
     * «المنفذ» cell not read), check (a figure not read / not whole, a unit read wrong, or the Balance does not hold), or
     * unknown (the code or the group not read: which material is not known).
     *
     * @param list<string> $c the 8 cells of the line
     * @return array{state:string, row?:array{code:string,norm:string,group:string,unit:string,actual:?float,planned:?float}}
     */
    private static function gridRow(array $c): array
    {
        [, , $code, $group, $unit, $plannedCell, $actualCell, $balanceCell] = $c;
        // the code must be a known material (references/materials_catalog.csv): neither the Balance nor the S/N run checks
        // the code, and a digit read wrong alike in every variant (252062016 row 14: 8372001 read 6372001) would bill a
        // material that is not on the list. The group is not checked against the catalog: the SEC form and the catalog
        // differ on it (8421001: 1030101001 on 3 packages, 1030101011 in the catalog)
        if (preg_match('/^[1-9]\d{9}$/', $group) !== 1 || preg_match('/^0?[1-9]\d{6}$/', $code) !== 1 || MaterialCatalog::lookup($code) === null) {
            return ['state' => 'unknown'];
        }
        // whole numbers only (none of the 242 figures of the 23 approved golden packages has a fraction; a «.» read is a
        // fraction or a thousands separator read wrong — not read). A blank cell = 0 (the form leaves 0 blank)
        $whole = static fn(string $v): ?float => preg_match('/^\d*$/', $v) === 1 ? (float)($v === '' ? '0' : $v) : null;
        $planned = $whole($plannedCell);
        $actual = $actualCell === '?' ? null : $whole($actualCell);
        $unitOk = $unit === '?' || preg_match(self::UNIT_RE, $unit) === 1;
        $row = ['code' => $code, 'norm' => ltrim($code, '0'), 'group' => $group, 'unit' => $unit === '?' ? '' : $unit,
            'actual' => $actual, 'planned' => $planned];
        if ($actualCell === '?') {
            return ['state' => 'actual', 'row' => $row];
        }
        if ($planned === null || $actual === null || !$unitOk || preg_match('/^-?\d+$|^$/', $balanceCell) !== 1) {
            return ['state' => 'check', 'row' => $row];
        }
        $neg = str_starts_with($balanceCell, '-');
        $balanceAbs = (float)($balanceCell === '' ? '0' : ($neg ? substr($balanceCell, 1) : $balanceCell));
        if (abs(($planned - $actual) - ($neg ? -$balanceAbs : $balanceAbs)) > 0.0005) {
            return ['state' => 'check', 'row' => $row];
        }
        return ['state' => 'ok', 'row' => $row];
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
