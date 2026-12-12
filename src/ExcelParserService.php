<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use Throwable;

/**
 * Task 5: Parses SAP disbursement Excel/CSV files and Quantity Calculation Excel/CSV files.
 */
final class ExcelParserService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly CatalogRepository $catalogRepo,
        private readonly BoqRepository $boqRepo
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listMaterials(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT * FROM wo_materials
            WHERE work_order_id = :work_order_id
            ORDER BY id ASC
        ");
        $stmt->execute([':work_order_id' => $workOrderId]);
        return $stmt->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listQtyCalcRows(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT * FROM wo_qty_calc_rows
            WHERE work_order_id = :work_order_id
            ORDER BY id ASC
        ");
        $stmt->execute([':work_order_id' => $workOrderId]);
        return $stmt->fetchAll();
    }

    public function addManualMaterial(
        int $workOrderId,
        string $code,
        string $description,
        string $unit,
        float $disbursed,
        float $returned,
        float $unitCost,
        string $notes = ''
    ): void {
        $stmt = $this->pdo->prepare("
            INSERT INTO wo_materials (
                work_order_id, document_id, material_code, description, unit,
                disbursed_qty, returned_qty, net_qty, unit_cost, notes
            ) VALUES (
                :wo_id, NULL, :code, :desc, :unit,
                :disbursed, :returned, :net, :cost, :notes
            )
        ");
        $stmt->execute([
            ':wo_id'     => $workOrderId,
            ':code'      => Helpers::strSub($code, 0, 60),
            ':desc'      => Helpers::strSub($description, 0, 500),
            ':unit'      => Helpers::strSub($unit ?: 'عدد', 0, 40),
            ':disbursed' => round($disbursed, 3),
            ':returned'  => round($returned, 3),
            ':net'       => round($disbursed - $returned, 3),
            ':cost'      => round($unitCost, 2),
            ':notes'     => $notes !== '' ? Helpers::strSub($notes, 0, 500) : null,
        ]);
    }

    /**
     * Review of track-ui M12 (batch 2, migration 017): removing a material row from the UI is an ARCHIVE — the full row
     * goes to wo_materials_archive (RowArchive, reason + who), then it is removed; one transaction (or the caller's).
     * No archive table → RuntimeException, nothing removed. Returns the archived row, or null when it is not on that order.
     *
     * @return array<string, mixed>|null
     */
    public function archiveMaterial(int $workOrderId, int $materialId, string $reason, ?int $userId = null): ?array
    {
        return $this->archiveRow('wo_materials', $workOrderId, $materialId, $reason, $userId);
    }

    public function addManualQtyRow(
        int $workOrderId,
        string $itemCode,
        string $description,
        string $unit,
        float $sketchQty,
        float $calcQty,
        string $notes = ''
    ): void {
        $stmt = $this->pdo->prepare("
            INSERT INTO wo_qty_calc_rows (
                work_order_id, document_id, item_code, description, unit,
                sketch_qty, calc_qty, notes
            ) VALUES (
                :wo_id, NULL, :code, :desc, :unit,
                :sketch_qty, :calc_qty, :notes
            )
        ");
        $stmt->execute([
            ':wo_id'      => $workOrderId,
            ':code'       => Helpers::strSub($itemCode, 0, 40),
            ':desc'       => Helpers::strSub($description, 0, 500),
            ':unit'       => Helpers::strSub($unit ?: 'عدد', 0, 40),
            ':sketch_qty' => round($sketchQty, 3),
            ':calc_qty'   => round($calcQty, 3),
            ':notes'      => $notes !== '' ? Helpers::strSub($notes, 0, 500) : null,
        ]);
    }

    /**
     * Review of track-ui M12 (batch 2, migration 017): removing a quantity-calc row from the UI is an ARCHIVE
     * (wo_qty_calc_rows_archive), same as archiveMaterial.
     *
     * @return array<string, mixed>|null
     */
    public function archiveQtyRow(int $workOrderId, int $rowId, string $reason, ?int $userId = null): ?array
    {
        return $this->archiveRow('wo_qty_calc_rows', $workOrderId, $rowId, $reason, $userId);
    }

    /**
     * Archive copy first (RowArchive::MANUAL_INPUT_TABLES), then the private raw removal — the only DELETE of a single
     * materials / quantity-calc row.
     *
     * @return array<string, mixed>|null
     */
    private function archiveRow(string $table, int $workOrderId, int $rowId, string $reason, ?int $userId): ?array
    {
        if (!isset(RowArchive::MANUAL_INPUT_TABLES[$table])) {
            throw new \RuntimeException("ExcelParserService: {$table} is not archivable here.");
        }
        $archiver = new RowArchive($this->pdo);
        $archiver->requireReady($table);
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $row = $archiver->archive($table, $rowId, $workOrderId, $reason, $userId);
            if ($row !== null) {
                $this->pdo->prepare("DELETE FROM {$table} WHERE id = :id AND work_order_id = :wo_id")
                    ->execute([':id' => $rowId, ':wo_id' => $workOrderId]);
            }
            if ($ownTx) {
                $this->pdo->commit();
            }
            return $row;
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * DB audit 2026-12-08 (م-4): a re-import replaces rows — each one is archived (archiveRow → RowArchive) before it is
     * removed, then one data.row_archived event lists them. Runs inside the import's transaction.
     *
     * @param array<string, mixed> $params parameters of `$where`
     */
    private function archiveReplacedRows(string $table, int $workOrderId, string $where, array $params, string $reason): void
    {
        $st = $this->pdo->prepare("SELECT id FROM {$table} WHERE work_order_id = :wo AND {$where} ORDER BY id");
        $st->execute([':wo' => $workOrderId] + $params);
        $ids = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if ($this->archiveRow($table, $workOrderId, (int)$id, $reason, null) !== null) {
                $ids[] = (int)$id;
            }
        }
        if ($ids !== []) {
            (new AuditLogger($this->pdo))->log($workOrderId, 'data.row_archived', null, 'system', null,
                ['table' => $table, 'archived_to' => RowArchive::archiveTableOf($table), 'original_ids' => $ids, 'count' => count($ids)], $reason);
        }
    }

    /**
     * What the RULES count for each material row (م-5). A UDS estimate is stored as planned_qty with disbursed / net = 0;
     * in this view only (never stored) such a row counts with its planned quantity, so suggestions, site questions and
     * material rules keep working before the real disbursement arrives (`from_estimate` marks it for the messages).
     * When the same code has a real disbursed / returned row (here or in `$also`, e.g. the central SAP movements) the
     * estimate row is left out — the two are never added together. Screens and exports read the stored rows.
     * A row with no ISSUED (disbursed 0 — no «المستخدم بالموقع» in a warehouse statement) never counts a negative net from
     * its return alone (executor decision 2026-12-09 #4): with a PLANNED it counts PLANNED, without one it counts 0 — so a
     * bare return is never D-06 «مرتجع أكبر من المصروف».
     *
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array<string, mixed>> $also
     * @return array<int, array<string, mixed>>
     */
    public static function withPlannedEstimate(array $materials, array $also = []): array
    {
        $norm = static fn(array $m): string => ltrim(strtoupper(trim((string)($m['material_code'] ?? ''))), '0');
        $moved = static fn(array $m): bool => (float)($m['disbursed_qty'] ?? 0) != 0.0;
        $real = [];
        foreach (array_merge($materials, $also) as $m) {
            if (empty($m['from_estimate']) && $moved($m)) {
                $real[$norm($m)] = true;
            }
        }
        $out = [];
        foreach ($materials as $m) {
            $planned = (float)($m['planned_qty'] ?? 0);
            if ($planned > 0 && !$moved($m)) {
                if (isset($real[$norm($m)])) {
                    continue;
                }
                $m['disbursed_qty'] = $planned;
                $m['net_qty'] = $planned;
                $m['from_estimate'] = true;
            } elseif (!$moved($m) && (float)($m['net_qty'] ?? 0) < 0) {
                $m['net_qty'] = 0.0; // no ISSUED: a return alone is not a negative net
            }
            $out[] = $m;
        }
        return $out;
    }

    /**
     * Parses a SAP Excel/CSV disbursement sheet into wo_materials (columns mapped by header name, see mapSapRows).
     *
     * @return array{imported:int,skipped:int,rejected?:list<string>,missing?:list<string>}
     */
    public function parseSapFile(int $workOrderId, int $docId, string $filePath, string $extension): array
    {
        $rows = SimpleXlsx::readFile($filePath, $extension);
        if ($rows === []) {
            return ['imported' => 0, 'skipped' => 0];
        }
        if (self::isUdsRows($rows)) {
            $uds = $this->parseUdsFile($workOrderId, $docId, $filePath, $extension);
            // AG-5: 'uds' keeps materials and works apart — the summary of order 74 said «12 مادة» for 12 work lines
            return ['imported' => $uds['materials'] + $uds['works'], 'skipped' => 0, 'uds' => $uds];
        }

        $mapped = self::mapSapRows($rows);
        $imported = 0;
        $skipped = count($mapped['rejected']);

        // Unusable file (no recognisable header, or every row rejected): keep the document's existing materials
        // untouched and report failure instead of silently replacing them with nothing.
        if ($mapped['header_row'] < 0 || ($mapped['rows'] === [] && $mapped['rejected'] !== [])) {
            return [
                'imported' => 0,
                'skipped'  => $skipped,
                'rejected' => $mapped['rejected'],
                'missing'  => $mapped['missing'],
                'failed'   => true,
            ];
        }

        $this->pdo->beginTransaction();
        try {
            $this->archiveReplacedRows('wo_materials', $workOrderId, 'document_id = :doc_id', [':doc_id' => $docId],
                'إعادة استيراد صرفية SAP لنفس المستند — الصفوف القديمة اتأرشفت');

            $ins = $this->pdo->prepare("
                INSERT INTO wo_materials (
                    work_order_id, document_id, material_code, description, unit,
                    disbursed_qty, returned_qty, net_qty, planned_qty, unit_cost, notes
                ) VALUES (
                    :wo_id, :doc_id, :code, :desc, :unit,
                    :disbursed, :returned, :net, :planned, :cost, :notes
                )
            ");

            foreach ($mapped['rows'] as $m) {
                $ins->execute([
                    ':wo_id'     => $workOrderId,
                    ':doc_id'    => $docId,
                    ':code'      => Helpers::strSub($m['code'], 0, 60),
                    ':desc'      => Helpers::strSub($m['description'], 0, 500),
                    ':unit'      => Helpers::strSub($m['unit'], 0, 40),
                    ':disbursed' => $m['disbursed'],
                    ':returned'  => $m['returned'],
                    ':net'       => $m['net'],
                    ':planned'   => $m['planned'] ?? null,
                    ':cost'      => $m['unit_cost'],
                    ':notes'     => $m['notes'] !== '' ? Helpers::strSub($m['notes'], 0, 500) : null,
                ]);
                $imported++;
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'imported' => $imported,
            'skipped'  => $skipped,
            'rejected' => $mapped['rejected'],
            'missing'  => $mapped['missing'],
            'failed'   => false,
        ];
    }

    /**
     * One-line user summary of a parseSapFile() result, including rejected rows and unmapped key columns.
     *
     * @param array{imported:int,skipped:int,rejected?:list<string>,missing?:list<string>,failed?:bool} $res
     */
    public static function sapImportSummary(array $res): string
    {
        $rejected = $res['rejected'] ?? [];
        // AG-5: a UDS estimate read through the SAP upload — its materials and its work lines are never added together
        if (isset($res['uds']) && is_array($res['uds'])) {
            $u = $res['uds'];
            $inFile = (int)($u['materials_in_file'] ?? $u['materials'] ?? 0);
            $new = (int)($u['materials'] ?? 0);
            return "مقايسة UDS: {$inFile} مادة في الملف"
                . ($new !== $inFile ? " ({$new} جديدة، " . ($inFile - $new) . ' مسجّلة قبل كده)' : '')
                . ' + ' . (int)($u['works'] ?? 0) . ' بند أعمال تقديري.';
        }
        if (!empty($res['failed'])) {
            return 'فشل استيراد صرفية SAP ولم تُستبدل المواد الحالية: ' . ($rejected[0] ?? 'لا توجد أسطر صالحة.')
                . (count($rejected) > 1 ? ' (+' . (count($rejected) - 1) . ' سطر مرفوض)' : '');
        }
        $msg = "تم استخراج {$res['imported']} مادة من صرفية SAP.";
        if ($rejected !== []) {
            $msg .= ' تم رفض ' . count($rejected) . ' سطر: ' . $rejected[0];
        }
        $missing = $res['missing'] ?? [];
        if (in_array('disbursed', $missing, true)) {
            $msg .= ' ⚠ لم يُعثر على عمود الكمية المصروفة — الكميات = 0 وتحتاج مراجعة.';
        }
        if (in_array('cost', $missing, true)) {
            $msg .= ' لا يوجد عمود تكلفة في الملف.';
        }
        return $msg;
    }

    /**
     * Document parse status for a parseSapFile() result ('failed' keeps the document flagged for review).
     *
     * @param array{failed?:bool} $res
     */
    public static function sapImportStatus(array $res): string
    {
        return !empty($res['failed']) ? 'failed' : 'parsed';
    }

    /**
     * SAP / materials-review header aliases (normalized: lower-case, spaces/underscores/hyphens collapsed to one space).
     * Matching is by header NAME only; a column's position never decides its meaning.
     */
    private const SAP_HEADER_ALIASES = [
        'code'      => ['code', 'material', 'material code', 'material no', 'material number', 'matnr', 'sap code',
                        'رقم المادة', 'كود المادة', 'كود', 'الكود', 'رقم الصنف'],
        'group'     => ['group', 'material group', 'matkl', 'مجموعة', 'المجموعة', 'مجموعة المواد'],
        'desc'      => ['description', 'desc', 'material description', 'short text', 'name',
                        'الوصف', 'وصف', 'وصف المادة', 'البيان', 'بيان'],
        'unit'      => ['unit', 'uom', 'base unit', 'unit of measure', 'الوحدة', 'وحدة', 'وحدة القياس'],
        // Warehouse (issued) quantity: «كمية المستودع» = the warehouse statement's «المستخدم بالموقع» (`site_used` in the
        // materials-review export). Owner 2026-12-09: the UDS «الكمية الفعلية» (`uds_actual`) is NOT a warehouse quantity —
        // it is the planned quantity (FIX_PLAN P0-4 had put it here; it never lands in "returned" either).
        'disbursed' => ['issued', 'issued qty', 'issue qty', 'disbursed', 'disbursed qty', 'site used', 'used on site',
                        'qty', 'quantity', 'warehouse qty', 'الكمية', 'الكمية المصروفة', 'مصروف', 'المصروف',
                        'كمية المستودع', 'الكمية المنصرفة', 'المستخدم بالموقع', 'المستخدم في الموقع'],
        // UDS «الكمية الفعلية» (YSMS0H9) → wo_materials.planned_qty («الكمية المخططة / PLANNED»)
        'planned'   => ['uds actual', 'actual', 'الكمية الفعلية', 'الفعلية', 'planned', 'planned qty', 'الكمية المخططة'],
        'returned'  => ['returned', 'returned qty', 'return qty', 'documented returned', 'return',
                        'مرتجع', 'المرتجع', 'الكمية المرتجعة', 'معاد'],
        'cost'      => ['unit cost', 'cost', 'unit price', 'price', 'تكلفة', 'التكلفة', 'تكلفة الوحدة', 'سعر الوحدة', 'السعر'],
    ];

    private const ARABIC_DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ];

    /**
     * Strict quantity/cost parser for SAP sheets: blank = 0; "1,250.5" (thousands commas) is accepted;
     * an ambiguous comma ("1,5", "1.250,5"), exponents or text return null so the row is rejected, never guessed.
     */
    public static function parseSapNumber(string $v): ?float
    {
        $v = strtr(trim($v), self::ARABIC_DIGITS + ['٫' => '.', '٬' => ',', "\u{00A0}" => '', ' ' => '']);
        if ($v === '') {
            return 0.0;
        }
        if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $v)) {
            $v = str_replace(',', '', $v);
        }
        return preg_match('/^-?\d+(\.\d+)?$/', $v) ? (float)$v : null;
    }

    /** Maps a descriptive (non-exact) header to a field, or null. Checked only after exact aliases. */
    private static function fuzzySapHeaderField(string $h): ?string
    {
        $has = static fn(string ...$needles): bool => array_filter($needles, static fn(string $n): bool => str_contains($h, $n)) !== [];
        if ($has('return', 'مرتجع', 'معاد')) {
            return 'returned';
        }
        if ($has('cost', 'price', 'تكلفة', 'سعر')) {
            return 'cost';
        }
        if ($has('desc', 'وصف', 'بيان', 'short text')) {
            return 'desc';
        }
        if ($has('group', 'مجموعة')) {
            return 'group';
        }
        if ($has('issued', 'issue qty', 'disburs', 'مصروف', 'منصرف', 'صرف', 'qty', 'quantity', 'كمية', 'الكمية')) {
            return 'disbursed';
        }
        if ($has('uom', 'unit', 'وحد')) {
            return 'unit';
        }
        if ($has('material', 'رقم المادة', 'كود', 'code')) {
            return 'code';
        }
        return null;
    }

    public static function normalizeHeader(string $cell): string
    {
        $c = mb_strtolower(trim(str_replace("\u{FEFF}", '', $cell)), 'UTF-8');
        $c = (string)preg_replace('/[\s_\-\.\/]+/u', ' ', $c);
        return trim((string)preg_replace('/\s*\(.*?\)\s*/u', ' ', $c));
    }

    /**
     * Pure mapper for SAP material-issue / materials-review sheets (P0-4).
     * - Locates the header row by recognised column NAMES (needs code + at least one quantity/description column).
     * - Maps every field by header name; a sheet without a recognisable header is rejected, never guessed by position.
     * - Validates each row: material code must be digits (7–18), quantities must be numeric (blank = 0).
     *
     * @param array<int, array<int, string>> $rows
     * @return array{
     *   header_row:int,
     *   mapping:array<string,int>,
     *   missing:list<string>,
     *   rows:list<array{code:string,group:string,description:string,unit:string,disbursed:float,returned:float,planned:?float,unit_cost:?float,notes:string}>,
     *   rejected:list<string>
     * }
     */
    public static function mapSapRows(array $rows): array
    {
        $headerIdx = -1;
        $mapping = [];
        foreach (array_slice($rows, 0, 25, true) as $rIdx => $row) {
            $candidate = [];
            $norms = [];
            foreach ($row as $cIdx => $cell) {
                $norm = self::normalizeHeader((string)$cell);
                if ($norm !== '') {
                    $norms[(int)$cIdx] = $norm;
                }
            }
            // Pass 1: exact header names.
            foreach ($norms as $cIdx => $norm) {
                foreach (self::SAP_HEADER_ALIASES as $field => $aliases) {
                    if (!isset($candidate[$field]) && in_array($norm, $aliases, true)) {
                        $candidate[$field] = $cIdx;
                        break;
                    }
                }
            }
            // Pass 2: descriptive header names (e.g. "Qty Issued", "Material Number (SAP)") for still-unmapped fields.
            $used = array_flip($candidate);
            foreach ($norms as $cIdx => $norm) {
                if (isset($used[$cIdx])) {
                    continue;
                }
                $field = self::fuzzySapHeaderField($norm);
                if ($field !== null && !isset($candidate[$field])) {
                    $candidate[$field] = $cIdx;
                    $used[$cIdx] = $field;
                }
            }
            if (isset($candidate['code']) && (isset($candidate['disbursed']) || isset($candidate['desc']))) {
                $headerIdx = (int)$rIdx;
                $mapping = $candidate;
                break;
            }
        }

        $result = ['header_row' => $headerIdx, 'mapping' => $mapping, 'missing' => [], 'rows' => [], 'rejected' => []];
        if ($headerIdx < 0) {
            $result['rejected'][] = 'لم يُعثر على صف عناوين معروف (كود/وصف/كمية) — الملف لم يُستورد بدلاً من تخمين ترتيب الأعمدة.';
            return $result;
        }
        foreach (['desc', 'unit', 'disbursed', 'returned', 'cost'] as $f) {
            if (!isset($mapping[$f])) {
                $result['missing'][] = $f;
            }
        }

        $cell = static fn(array $row, string $f): string => isset($mapping[$f]) ? trim((string)($row[$mapping[$f]] ?? '')) : '';
        $num = [self::class, 'parseSapNumber'];

        $rowCount = count($rows);
        $keys = array_keys($rows);
        for ($k = array_search($headerIdx, $keys, true) + 1; $k < $rowCount; $k++) {
            $row = $rows[$keys[$k]];
            $line = (int)$keys[$k] + 1;
            $code = strtr($cell($row, 'code'), self::ARABIC_DIGITS);
            $desc = $cell($row, 'desc');
            if ($code === '' && $desc === '' && trim(implode('', array_map('strval', $row))) === '') {
                continue; // blank line
            }
            if ($code === '') {
                $result['rejected'][] = "سطر {$line}: بدون كود مادة" . ($desc !== '' ? " («{$desc}»)" : '') . '.';
                continue;
            }
            if (preg_match('/^(\d{7,18})\.0+$/', $code, $cm)) {
                $code = $cm[1]; // numeric XLSX cell written as "8321012.0"
            }
            if (!preg_match('/^\d{7,18}$/', $code)) {
                $result['rejected'][] = "سطر {$line}: كود المادة «{$code}» ليس رقماً صالحاً (7–18 رقم).";
                continue;
            }
            $disbursed = $num($cell($row, 'disbursed'));
            $returned = $num($cell($row, 'returned'));
            // PLANNED: blank / no column = not given (NULL), never 0
            $plannedRaw = $cell($row, 'planned');
            $planned = $plannedRaw === '' ? null : $num($plannedRaw);
            $costRaw = $cell($row, 'cost');
            $cost = $costRaw === '' ? null : $num($costRaw); // no cost in source => NULL («ناقصة»), never 0.00
            if ($disbursed === null || $returned === null || ($costRaw !== '' && $cost === null) || ($plannedRaw !== '' && $planned === null)) {
                $result['rejected'][] = "سطر {$line}: كمية أو تكلفة غير رقمية للمادة {$code}.";
                continue;
            }
            if ($disbursed < 0 || $returned < 0 || ($cost !== null && $cost < 0) || ($planned !== null && $planned < 0)) {
                $result['rejected'][] = "سطر {$line}: قيمة سالبة للمادة {$code}.";
                continue;
            }
            $group = $cell($row, 'group');
            $notes = [];
            if ($group !== '') {
                $notes[] = "group: {$group}";
            }
            if ($cost === null) {
                $notes[] = 'التكلفة ناقصة في ملف المصدر';
            }
            if ($disbursed < 0.0005 && $returned >= 0.0005) {
                // a return with no «المستخدم بالموقع»: ISSUED stays empty, never a negative net (decision 2026-12-09 #4)
                $notes[] = MaterialScreenFill::NOTE_ISSUED_NONE;
            } elseif ($returned > $disbursed) {
                $notes[] = 'تنبيه: المرتجع أكبر من المصروف في ملف المصدر';
            }
            $result['rows'][] = [
                'code'        => $code,
                'group'       => $group,
                'description' => $desc !== '' ? $desc : $code,
                'unit'        => $cell($row, 'unit') ?: 'عدد',
                'disbursed'   => round($disbursed, 3),
                'returned'    => round($returned, 3),
                'net'         => $disbursed < 0.0005 ? 0.0 : round($disbursed - $returned, 3),
                'planned'     => $planned === null ? null : round($planned, 3),
                'unit_cost'   => $cost === null ? null : round($cost, 2),
                'notes'       => implode(' · ', $notes),
            ];
        }
        return $result;
    }

    /**
     * Parses a Quantity Calculation Excel/CSV sheet into wo_qty_calc_rows.
     * Supports BOTH:
     *  (A) Official SEC multi-block "حساب كميات العقد الموحد" workbooks (عقد 2021 / عقد 2026)
     *  (B) Standard tabular Qty Calc Excel/CSV templates
     *
     * @return array{imported:int,skipped:int}
     */
    public function parseQtyCalcFile(int $workOrderId, int $docId, string $filePath, string $extension): array
    {
        $rows = SimpleXlsx::readFile($filePath, $extension);
        if ($rows === []) {
            return ['imported' => 0, 'skipped' => 0];
        }

        // Detect official SEC multi-block "حساب كميات العقد الموحد" layout
        $firstRowText = implode(' ', array_slice($rows[0] ?? [], 0, 12));
        if (str_contains($firstRowText, 'حساب كميات العقد الموحد') || count($rows[0] ?? []) > 20) {
            return $this->parseSecOfficialQtyCalc($workOrderId, $docId, $rows);
        }

        $headerIdx = -1;
        $map = [
            'code'       => 0,
            'desc'       => 1,
            'unit'       => 2,
            'sketch_qty' => 3,
            'calc_qty'   => 4,
            'notes'      => 5,
        ];

        foreach ($rows as $rIdx => $row) {
            $joined = mb_strtolower(implode(' | ', $row), 'UTF-8');
            if (
                str_contains($joined, 'البند')
                || str_contains($joined, 'code')
                || str_contains($joined, 'كروكي')
                || str_contains($joined, 'كمية')
                || str_contains($joined, 'qty')
            ) {
                $headerIdx = $rIdx;
                $detected = [];
                foreach ($row as $cIdx => $cell) {
                    $c = mb_strtolower(trim($cell), 'UTF-8');
                    if (str_contains($c, 'كود') || str_contains($c, 'رقم البند') || str_contains($c, 'code') || $c === 'البند') {
                        $detected['code'] = $cIdx;
                    } elseif (str_contains($c, 'وصف') || str_contains($c, 'بيان') || str_contains($c, 'desc')) {
                        $detected['desc'] = $cIdx;
                    } elseif (str_contains($c, 'وحد') || str_contains($c, 'unit')) {
                        $detected['unit'] = $cIdx;
                    } elseif (str_contains($c, 'كروكي') || str_contains($c, 'sketch')) {
                        $detected['sketch_qty'] = $cIdx;
                    } elseif (str_contains($c, 'محسوب') || str_contains($c, 'فعل') || str_contains($c, 'calc') || str_contains($c, 'كمية') || str_contains($c, 'qty')) {
                        $detected['calc_qty'] = $cIdx;
                    } elseif (str_contains($c, 'ملاحظ') || str_contains($c, 'note')) {
                        $detected['notes'] = $cIdx;
                    }
                }
                if ($detected !== []) {
                    $map = array_merge($map, $detected);
                }
                break;
            }
        }

        $startRow = $headerIdx >= 0 ? $headerIdx + 1 : 0;
        $imported = 0;
        $skipped = 0;

        $this->pdo->beginTransaction();
        try {
            $this->archiveReplacedRows('wo_qty_calc_rows', $workOrderId, 'document_id = :doc_id', [':doc_id' => $docId],
                'إعادة استيراد نموذج حساب الكميات لنفس المستند — الصفوف القديمة اتأرشفت');

            $ins = $this->pdo->prepare("
                INSERT INTO wo_qty_calc_rows (
                    work_order_id, document_id, item_code, description, unit,
                    sketch_qty, calc_qty, notes
                ) VALUES (
                    :wo_id, :doc_id, :code, :desc, :unit,
                    :sketch_qty, :calc_qty, :notes
                )
            ");

            for ($i = $startRow; $i < count($rows); $i++) {
                $row = $rows[$i];
                $code = trim((string)($row[$map['code']] ?? ''));
                $desc = trim((string)($row[$map['desc']] ?? ''));

                if ($code === '' && $desc === '') {
                    $skipped++;
                    continue;
                }

                // If description is empty, try looking up in contract catalog
                $catalogItem = $code !== '' ? $this->catalogRepo->findByCode($code) : null;
                if ($desc === '' && $catalogItem !== null) {
                    $desc = (string)$catalogItem['description'];
                }
                if ($code === '') {
                    $code = 'ITEM-' . ($i + 1);
                }

                $unit = trim((string)($row[$map['unit']] ?? '')) ?: (string)($catalogItem['unit'] ?? 'عدد');
                $sketchQty = CatalogRepository::parseNumber((string)($row[$map['sketch_qty']] ?? '0'));
                $calcRaw = trim((string)($row[$map['calc_qty']] ?? ''));
                $calcQty = $calcRaw !== '' ? CatalogRepository::parseNumber($calcRaw) : $sketchQty;
                $notes = trim((string)($row[$map['notes']] ?? ''));

                $ins->execute([
                    ':wo_id'      => $workOrderId,
                    ':doc_id'     => $docId,
                    ':code'       => Helpers::strSub($code, 0, 40),
                    ':desc'       => Helpers::strSub($desc ?: $code, 0, 500),
                    ':unit'       => Helpers::strSub($unit, 0, 40),
                    ':sketch_qty' => round($sketchQty, 3),
                    ':calc_qty'   => round($calcQty, 3),
                    ':notes'      => $notes !== '' ? Helpers::strSub($notes, 0, 500) : null,
                ]);
                $imported++;
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return ['imported' => $imported, 'skipped' => $skipped];
    }

    /**
     * Extracts real 9-digit SEC item codes and their calculated quantities from
     * official multi-block "حساب كميات العقد الموحد" spreadsheets.
     *
     * @param array<int, array<int, string>> $rows
     * @return array{imported:int,skipped:int}
     */
    private function parseSecOfficialQtyCalc(int $workOrderId, int $docId, array $rows): array
    {
        // Only scan the official summary blocks (typically from row 38 onwards, after trench input rows, or any row containing "الحفريات والاعادة" downwards)
        $summaryStart = 0;
        foreach ($rows as $rIdx => $r) {
            $line = implode(' ', array_slice($r, 0, 10));
            if (str_contains($line, 'الحفريات والاعادة') || str_contains($line, 'حفريات اسفلتية')) {
                $summaryStart = $rIdx;
                break;
            }
        }

        /** @var array<string, float> $extracted */
        $extracted = [];
        for ($rIdx = $summaryStart; $rIdx < count($rows); $rIdx++) {
            $row = $rows[$rIdx];
            $colCount = min(count($row), 25); // Official summary blocks sit in the first ~22 columns
            for ($c = 0; $c < $colCount; $c++) {
                $cell = trim((string)($row[$c] ?? ''));
                if (!preg_match('/^([1-7][0-9]{8})$/', $cell, $m)) {
                    continue;
                }
                $code = $m[1];
                // Look at the next 1..3 cells to the right for the calculated quantity
                $qty = null;
                for ($offset = 1; $offset <= 3; $offset++) {
                    $candidate = trim((string)($row[$c + $offset] ?? ''));
                    if ($candidate === '' || preg_match('/^[1-7][0-9]{8}$/', $candidate)) {
                        continue;
                    }
                    $parsed = CalculationEngine::parseNullableNumber($candidate);
                    if ($parsed !== null) {
                        $qty = $parsed;
                        break;
                    }
                }
                if ($qty !== null && $qty > 0) {
                    $extracted[$code] = round(($extracted[$code] ?? 0.0) + $qty, 3);
                }
            }
        }

        $this->pdo->beginTransaction();
        try {
            $this->archiveReplacedRows('wo_qty_calc_rows', $workOrderId, 'document_id = :doc_id', [':doc_id' => $docId],
                'إعادة استيراد نموذج حساب الكميات الرسمي لنفس المستند — الصفوف القديمة اتأرشفت');

            $ins = $this->pdo->prepare("
                INSERT INTO wo_qty_calc_rows (
                    work_order_id, document_id, item_code, description, unit,
                    sketch_qty, calc_qty, notes
                ) VALUES (
                    :wo_id, :doc_id, :code, :desc, :unit,
                    :sketch_qty, :calc_qty, :notes
                )
            ");

            $imported = 0;
            foreach ($extracted as $code => $qty) {
                $codeStr = (string)$code;
                $ci = $this->catalogRepo->findByCode($codeStr);
                $ins->execute([
                    ':wo_id'      => $workOrderId,
                    ':doc_id'     => $docId,
                    ':code'       => $codeStr,
                    ':desc'       => $ci !== null ? (string)$ci['description'] : "بند عقد موحد {$codeStr}",
                    ':unit'       => $ci !== null ? (string)$ci['unit'] : 'EA',
                    ':sketch_qty' => $qty,
                    ':calc_qty'   => $qty,
                    ':notes'      => 'مستخرج تلقائياً من نموذج حساب كميات العقد الموحد الرسمي',
                ]);
                $imported++;
            }

            $this->pdo->commit();
            return ['imported' => $imported, 'skipped' => 0];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Pushes all wo_qty_calc_rows into wo_boq_items priced from contract_items according to order contract year (2026/2021).
     * Deduplicates previous 'calc_excel' rows so re-running never creates duplicate lines (archived, RN-043 §3).
     * `unchanged` = the unverified calc_excel rows were already exactly these (nothing archived / added).
     * `comparison_only` = the sheet's rows of the trench-rule families (301 / 306) NOT written because the order's trench
     * rows already wrote them (TrenchCalcEngine::TRENCH_RULE_FAMILIES — source precedence; RulesEngine D-05 shows both),
     * and (batch 25 review M-1) the sheet's 306010006 rows, stored out of the totals with their `reason`.
     *
     * @return array{added:int,unmatched:int,unchanged?:bool,comparison_only?:list<array{item_code:string,qty:float,reason?:string}>}
     */
    public function syncQtyCalcToBoq(int $workOrderId, int $userId): array
    {
        $orderStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
        $orderStmt->execute([':id' => $workOrderId]);
        $order = $orderStmt->fetch() ?: ['contract_no' => '', 'price_year' => 2026];

        $qtyRows = $this->listQtyCalcRows($workOrderId);
        if ($qtyRows === []) {
            return ['added' => 0, 'unmatched' => 0];
        }

        // M4 (RN-043 §3 review): archive of the old rows + the new rows = ONE transaction (or the caller's). The previous
        // unverified calc_excel items are replaced (no duplicates on re-sync): each one archived first (never a raw delete),
        // one audit event data.row_archived with the ids; the same set again = nothing archived / added (replaceRows).
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            // a lab certificate read from the page images (proven or «راجع») governs the lab tests: the sheet's lab rows
            // are a comparison only, and the lab lines already written stay as they are (never replaced or archived here)
            $labState = OcrService::labCertificateState((new OcrService($this->pdo))->listByOrder($workOrderId))['state'];
            $oldStmt = $this->pdo->prepare("SELECT id, item_code FROM wo_boq_items WHERE work_order_id = :wo AND source = 'calc_excel' AND verification_state = 'auto_extracted' ORDER BY id");
            $oldStmt->execute([':wo' => $workOrderId]);
            $oldIds = [];
            foreach ($oldStmt->fetchAll(PDO::FETCH_ASSOC) as $old) {
                if ($labState === 'none' || !in_array((string)$old['item_code'], PricingService::LAB_CERTIFICATE_CODES, true)) {
                    $oldIds[] = (int)$old['id'];
                }
            }
            $pricing = new PricingService($this->catalogRepo);
            $added = 0;
            $unmatched = 0;
            // Source precedence (TrenchCalcEngine::TRENCH_RULE_FAMILIES, owner RN-027 §1 / RN-028): the order's trench rows
            // already wrote the excavation / reinstatement lines → the sheet's lines of those families are a comparison only
            // (never a second line of the same work; D-05 shows both numbers). Listed in `comparison_only`.
            $trenchWins = TrenchCalcEngine::orderHasTrenchRuleLines($this->pdo, $workOrderId);
            $comparisonOnly = [];
            $rep = $this->boqRepo->replaceRows($workOrderId, $oldIds, function () use ($qtyRows, $pricing, $order, $workOrderId, $userId, $trenchWins, $labState, &$added, &$unmatched, &$comparisonOnly): array {
                $ids = [];
                foreach ($qtyRows as $row) {
                    // [UDS] rows represent the planned estimate baseline (used by D-16/D-16B), never duplicate executed BOQ items
                    if (str_starts_with((string)($row['notes'] ?? ''), '[UDS]')) {
                        continue;
                    }
                    $qty = (float)$row['calc_qty'];
                    if ($qty <= 0) {
                        continue;
                    }

                    $code = (string)$row['item_code'];
                    $resolved = $pricing->resolveItemForOrder($code, $order, (string)$row['description'], (string)$row['unit']);
                    if ($trenchWins && (TrenchCalcEngine::isTrenchRuleFamily($code) || TrenchCalcEngine::isTrenchRuleFamily((string)($resolved['target_code'] ?? '')))) {
                        $comparisonOnly[] = ['item_code' => (string)($resolved['target_code'] ?? $code), 'qty' => round($qty, 3)];
                        continue;
                    }
                    if ($labState !== 'none' && in_array((string)($resolved['target_code'] ?? $code), PricingService::LAB_CERTIFICATE_CODES, true)) {
                        $comparisonOnly[] = ['item_code' => (string)($resolved['target_code'] ?? $code), 'qty' => round($qty, 3),
                            'reason' => $labState === 'review' ? 'شهادة المختبر «راجع» — ما اتكتبتش كمية' : 'العدد من شهادة المختبر — ما اتكتبتش كمية من نموذج الكميات'];
                        continue;
                    }
                    // batch 25 review M-1: a 306010006 row of the sheet (the old «2026» sheet still prints it) is stored for
                    // comparison only — BoqRepository::addItem keeps it out of the totals (MILLING_COMPARISON_ONLY), never a
                    // refusal that rolls the whole import back; listed here so the import result says so
                    if (BoqRepository::isMillingOtherAgencyCode(isset($resolved['catalog_row']['item_code']) ? (string)$resolved['catalog_row']['item_code'] : null,
                        (string)($resolved['target_code'] ?? $code), (int)$resolved['price_year'])) {
                        $comparisonOnly[] = ['item_code' => (string)($resolved['target_code'] ?? $code), 'qty' => round($qty, 3), 'reason' => BoqRepository::MILLING_COMPARISON_ONLY];
                    }

                    if ($resolved['found']) {
                        $ids[] = $this->boqRepo->addItem($workOrderId, [
                            'contract_item_id'      => $resolved['catalog_id'],
                            'item_code'             => $resolved['target_code'],
                            'description'           => $resolved['description'] ?? (string)$row['description'],
                            'unit'                  => $resolved['unit'] ?? (string)$row['unit'],
                            'quantity'              => $qty,
                            'contractor_unit_price' => $resolved['contractor_price'],
                            'consultant_unit_price' => $resolved['consultant_price'],
                            'source'                => 'calc_excel',
                            'source_ref'            => 'نموذج حساب الكميات (قائمة ' . $resolved['price_year'] . ')',
                            'notes'                 => 'مرحل تلقائياً من نموذج حساب الكميات — بانتظار التأكيد البشري',
                        ], $userId);
                    } else {
                        $unmatched++;
                        $ids[] = $this->boqRepo->addItem($workOrderId, [
                            'contract_item_id'      => null,
                            'item_code'             => $code,
                            'description'           => (string)$row['description'],
                            'unit'                  => (string)$row['unit'],
                            'quantity'              => $qty,
                            'contractor_unit_price' => null,
                            'consultant_unit_price' => null,
                            'source'                => 'calc_excel',
                            'source_ref'            => 'نموذج حساب الكميات (غير موجود بالكتالوج)',
                            'notes'                 => 'بند غير موجود بكتالوج العقد — السعر ناقص (NULL) ويرجى تسعيره',
                        ], $userId);
                    }
                    $added++;
                }
                return $ids;
            }, 'نموذج حساب الكميات: إعادة ترحيل — بنود calc_excel غير المؤكدة القديمة اتأرشفت قبل الترحيل من جديد', $userId);
            if ($ownTx) {
                $this->pdo->commit();
            }
            return ['added' => $added, 'unmatched' => $unmatched, 'unchanged' => $rep['unchanged'], 'comparison_only' => $comparisonOnly];
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Detects SEC UDS Estimate Excel format (e.g. "252065378 مقايسة uds.xlsx") where rows contain
     * "<office> <ref> <woType|914> <مادة|عمل> <ver> <code7_or_9> ... <UOM> <qty1> <qty2> <p1> <p2> <t1> <t2>".
     *
     * @param array<int, array<int, string>> $rows
     */
    public static function isUdsRows(array $rows): bool
    {
        $hits = 0;
        foreach (array_slice($rows, 0, 20) as $r) {
            $line = trim(implode(' ', array_filter(array_map('trim', $r), static fn(string $v): bool => $v !== '')));
            if (preg_match('/\b\d{3}\s+(?:مادة|عمل)\s+\d+\s+\d{7,9}\b/u', $line)) {
                $hits++;
                if ($hits >= 2) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Pure parser for SEC UDS Estimate lines (extracts materials, contractor works, consultant works,
     * WO type, and detected contract price year 2021 vs 2026).
     *
     * @param array<int, array<int, string>> $rows
     * @return array{
     *   wo_type:?string,
     *   price_year:int,
     *   uds_contractor_total:float,
     *   materials:array<int,array{code:string,description:string,unit:string,qty:float,unit_cost:float}>,
     *   works:array<int,array{code:string,description:string,unit:string,qty:float,unit_price:float,line_total:float}>
     * }
     */
    public static function parseUdsRows(array $rows): array
    {
        $woType = null;
        $priceYear = 2026;
        $matMap = [];
        $works = [];
        $udsTotal = 0.0;

        foreach ($rows as $r) {
            $line = trim(preg_replace('/\s+/u', ' ', implode(' ', array_filter(array_map('trim', $r), static fn(string $v): bool => $v !== ''))) ?? '');
            if ($line === '') {
                continue;
            }
            if (!preg_match('/(\d{3})\s+(مادة|عمل)\s+\d+\s+(\d{7,9})\s+(.+?)\s+(EA|M|M2|M3|KIT|KM|LOT|SET|NO|PCS|%)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s*$/u', $line, $m)) {
                continue;
            }

            $subType = $m[1];
            $kind    = $m[2];
            $code    = $m[3];
            $rawDesc = trim(preg_replace('/\s+\d+\s+\d+\s+\d+\s+\d+\s*$/u', '', $m[4]) ?? $m[4]);
            $unit    = strtoupper(trim($m[5]));
            $qty1    = (float)$m[6];
            $qty2    = (float)$m[7];
            $price1  = (float)$m[8];
            $price2  = (float)$m[9];
            $tot1    = (float)$m[10];
            $tot2    = (float)$m[11];

            $effQty   = $qty1 > 0 ? $qty1 : $qty2;
            $effPrice = $price1 > 0 ? $price1 : $price2;
            $effTot   = $tot1 > 0 ? $tot1 : $tot2;

            if ($woType === null && $subType !== '914') {
                $woType = $subType;
            }

            if ($kind === 'مادة') {
                // Deduplicate split UDS material lines (e.g. 8122045 appearing once with qty1=0,qty2=39 and once with qty1=39,qty2=0)
                if (!isset($matMap[$code])) {
                    $matMap[$code] = [
                        'code'        => $code,
                        'description' => $rawDesc,
                        'unit'        => $unit,
                        'qty'         => $effQty,
                        'unit_cost'   => $effPrice,
                    ];
                } elseif ($effQty > $matMap[$code]['qty']) {
                    $matMap[$code]['qty'] = $effQty;
                }
            } elseif ($kind === 'عمل' && $subType !== '914') {
                // Detect 2021 contract pricing signature from UDS unit rates / 2021 item codes
                if (
                    in_array($code, ['311000016', '311000018', '309020101', '309010515'], true)
                    || ($code === '301010213' && abs($effPrice - 69.0) < 0.5)
                    || ($code === '306010001' && abs($effPrice - 114.0) < 0.5)
                ) {
                    $priceYear = 2021;
                }
                $works[] = [
                    'code'        => $code,
                    'description' => $rawDesc,
                    'unit'        => $unit,
                    'qty'         => round($effQty, 3),
                    'unit_price'  => round($effPrice, 2),
                    'line_total'  => round($effTot, 2),
                ];
                $udsTotal = round($udsTotal + $effTot, 2);
            }
        }

        return [
            'wo_type'              => $woType,
            'price_year'           => $priceYear,
            'uds_contractor_total' => $udsTotal,
            'materials'            => array_values($matMap),
            'works'                => $works,
        ];
    }

    /**
     * Imports a real SEC UDS Estimate Excel/CSV file directly into wo_materials (planned materials: planned_qty only —
     * nothing was disbursed, م-5) and wo_qty_calc_rows (planned contractor baseline works tagged [UDS]) + updates
     * contract year if blank.
     *
     * @return array{materials:int,works:int,materials_in_file:int,wo_type:?string,price_year:int,uds_contractor_total:float}
     */
    public function parseUdsFile(int $workOrderId, int $docId, string $filePath, string $extension): array
    {
        $rows = SimpleXlsx::readFile($filePath, $extension);
        $parsed = self::parseUdsRows($rows);
        if ($parsed['materials'] === [] && $parsed['works'] === []) {
            return ['materials' => 0, 'works' => 0, 'wo_type' => null, 'price_year' => 2026, 'uds_contractor_total' => 0.0, 'materials_in_file' => 0];
        }

        $this->pdo->beginTransaction();
        try {
            $matCount = 0;
            $existingMats = [];
            foreach ($this->listMaterials($workOrderId) as $em) {
                $existingMats[ltrim(strtoupper((string)$em['material_code']), '0')] = true;
            }
            $insMat = $this->pdo->prepare("
                INSERT INTO wo_materials (
                    work_order_id, document_id, material_code, description, unit,
                    disbursed_qty, returned_qty, net_qty, planned_qty, unit_cost, notes
                ) VALUES (
                    :wo_id, :doc_id, :code, :desc, :unit,
                    0, 0, 0, :planned, :cost, :notes
                )
            ");
            foreach ($parsed['materials'] as $m) {
                $norm = ltrim(strtoupper($m['code']), '0');
                if (isset($existingMats[$norm])) {
                    continue;
                }
                $insMat->execute([
                    ':wo_id'  => $workOrderId,
                    ':doc_id' => $docId > 0 ? $docId : null,
                    ':code'   => $m['code'],
                    ':desc'   => Helpers::strSub($m['description'], 0, 500),
                    ':unit'   => Helpers::strSub($m['unit'], 0, 40),
                    ':planned' => $m['qty'],
                    ':cost'   => $m['unit_cost'],
                    ':notes'  => 'مستورد تلقائياً من مقايسة UDS التقديرية',
                ]);
                $existingMats[$norm] = true;
                $matCount++;
            }

            // Replace previous [UDS] qty_calc_rows cleanly (archived first, م-4)
            $this->archiveReplacedRows('wo_qty_calc_rows', $workOrderId, "notes LIKE '[UDS]%'", [],
                'إعادة استيراد مقايسة UDS التقديرية — الصفوف القديمة اتأرشفت');
            $insQty = $this->pdo->prepare("
                INSERT INTO wo_qty_calc_rows (
                    work_order_id, document_id, item_code, description, unit,
                    sketch_qty, calc_qty, notes
                ) VALUES (
                    :wo_id, :doc_id, :code, :desc, :unit,
                    :sq, :cq, :notes
                )
            ");
            $workCount = 0;
            foreach ($parsed['works'] as $w) {
                $insQty->execute([
                    ':wo_id'  => $workOrderId,
                    ':doc_id' => $docId > 0 ? $docId : null,
                    ':code'   => $w['code'],
                    ':desc'   => Helpers::strSub($w['description'], 0, 500),
                    ':unit'   => Helpers::strSub($w['unit'], 0, 40),
                    ':sq'     => $w['qty'],
                    ':cq'     => $w['qty'],
                    ':notes'  => sprintf('[UDS] تقديري UDS · سعر=%.2f · إجمالي=%.2f', $w['unit_price'], $w['line_total']),
                ]);
                $workCount++;
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'materials'            => $matCount,
            'works'                => $workCount,
            'materials_in_file'    => count($parsed['materials']), // distinct codes in the file (AG-5: new + already on the order)
            'wo_type'              => $parsed['wo_type'],
            'price_year'           => $parsed['price_year'],
            'uds_contractor_total' => $parsed['uds_contractor_total'],
        ];
    }
}
