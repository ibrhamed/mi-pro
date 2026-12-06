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

    public function deleteMaterial(int $workOrderId, int $materialId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM wo_materials WHERE id = :id AND work_order_id = :wo_id');
        $stmt->execute([':id' => $materialId, ':wo_id' => $workOrderId]);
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

    public function deleteQtyRow(int $workOrderId, int $rowId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM wo_qty_calc_rows WHERE id = :id AND work_order_id = :wo_id');
        $stmt->execute([':id' => $rowId, ':wo_id' => $workOrderId]);
    }

    /**
     * Parses a SAP Excel/CSV disbursement sheet into wo_materials.
     *
     * @return array{imported:int,skipped:int}
     */
    public function parseSapFile(int $workOrderId, int $docId, string $filePath, string $extension): array
    {
        $rows = SimpleXlsx::readFile($filePath, $extension);
        if ($rows === []) {
            return ['imported' => 0, 'skipped' => 0];
        }
        if (self::isUdsRows($rows)) {
            $uds = $this->parseUdsFile($workOrderId, $docId, $filePath, $extension);
            return ['imported' => $uds['materials'] + $uds['works'], 'skipped' => 0];
        }

        $headerIdx = -1;
        $map = [
            'code'      => 0,
            'desc'      => 1,
            'unit'      => 2,
            'disbursed' => 3,
            'returned'  => 4,
            'cost'      => 5,
        ];

        foreach ($rows as $rIdx => $row) {
            $joined = mb_strtolower(implode(' | ', $row), 'UTF-8');
            if (
                str_contains($joined, 'material')
                || str_contains($joined, 'مادة')
                || str_contains($joined, 'المادة')
                || str_contains($joined, 'مصروف')
                || str_contains($joined, 'qty')
                || str_contains($joined, 'كمية')
            ) {
                $headerIdx = $rIdx;
                $detected = [];
                foreach ($row as $cIdx => $cell) {
                    $c = mb_strtolower(trim($cell), 'UTF-8');
                    if (str_contains($c, 'رقم المادة') || str_contains($c, 'كود') || str_contains($c, 'material') || str_contains($c, 'code')) {
                        $detected['code'] = $cIdx;
                    } elseif (str_contains($c, 'وصف') || str_contains($c, 'بيان') || str_contains($c, 'desc') || str_contains($c, 'name')) {
                        $detected['desc'] = $cIdx;
                    } elseif (str_contains($c, 'وحد') || str_contains($c, 'unit') || $c === 'uom') {
                        $detected['unit'] = $cIdx;
                    } elseif (str_contains($c, 'مصروف') || str_contains($c, 'issued') || str_contains($c, 'disburs') || str_contains($c, 'الكمية') || str_contains($c, 'qty')) {
                        if (!isset($detected['disbursed'])) {
                            $detected['disbursed'] = $cIdx;
                        }
                    } elseif (str_contains($c, 'مرتجع') || str_contains($c, 'معاد') || str_contains($c, 'return')) {
                        $detected['returned'] = $cIdx;
                    } elseif (str_contains($c, 'تكلفة') || str_contains($c, 'سعر') || str_contains($c, 'cost') || str_contains($c, 'price')) {
                        $detected['cost'] = $cIdx;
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
            $del = $this->pdo->prepare('DELETE FROM wo_materials WHERE work_order_id = :wo_id AND document_id = :doc_id');
            $del->execute([':wo_id' => $workOrderId, ':doc_id' => $docId]);

            $ins = $this->pdo->prepare("
                INSERT INTO wo_materials (
                    work_order_id, document_id, material_code, description, unit,
                    disbursed_qty, returned_qty, net_qty, unit_cost
                ) VALUES (
                    :wo_id, :doc_id, :code, :desc, :unit,
                    :disbursed, :returned, :net, :cost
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
                if ($code === '') {
                    $code = 'MAT-' . ($i + 1);
                }
                if ($desc === '') {
                    $desc = $code;
                }

                $unit = trim((string)($row[$map['unit']] ?? '')) ?: 'عدد';
                $disbursed = CatalogRepository::parseNumber((string)($row[$map['disbursed']] ?? '0'));
                $returned = CatalogRepository::parseNumber((string)($row[$map['returned']] ?? '0'));
                $cost = CatalogRepository::parseNumber((string)($row[$map['cost']] ?? '0'));
                $net = round($disbursed - $returned, 3);

                $ins->execute([
                    ':wo_id'     => $workOrderId,
                    ':doc_id'    => $docId,
                    ':code'      => Helpers::strSub($code, 0, 60),
                    ':desc'      => Helpers::strSub($desc, 0, 500),
                    ':unit'      => Helpers::strSub($unit, 0, 40),
                    ':disbursed' => round($disbursed, 3),
                    ':returned'  => round($returned, 3),
                    ':net'       => $net,
                    ':cost'      => round($cost, 2),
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
     * Parses a Quantity Calculation Excel/CSV sheet into wo_qty_calc_rows.
     * Supports BOTH:
     *  (A) Official SEC multi-block "حساب كميات العقد الموحد" workbooks (e.g. horus_master.csv / عقد 2026)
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
            $del = $this->pdo->prepare('DELETE FROM wo_qty_calc_rows WHERE work_order_id = :wo_id AND document_id = :doc_id');
            $del->execute([':wo_id' => $workOrderId, ':doc_id' => $docId]);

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
     * official multi-block "حساب كميات العقد الموحد" spreadsheets (like horus_master.csv).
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
            $del = $this->pdo->prepare('DELETE FROM wo_qty_calc_rows WHERE work_order_id = :wo_id AND document_id = :doc_id');
            $del->execute([':wo_id' => $workOrderId, ':doc_id' => $docId]);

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
     * Deduplicates previous 'calc_excel' rows so re-running never creates duplicate lines.
     *
     * @return array{added:int,unmatched:int}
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

        // Remove previous unverified calc_excel items to avoid duplicates on re-sync
        $this->pdo->prepare("DELETE FROM wo_boq_items WHERE work_order_id = :wo AND source = 'calc_excel' AND verification_state = 'auto_extracted'")
            ->execute([':wo' => $workOrderId]);

        $added = 0;
        $unmatched = 0;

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
            $catalogItem = $this->catalogRepo->findByCode($code);

            if ($catalogItem !== null) {
                $cPrice = CatalogRepository::resolvePriceForOrder($catalogItem, $order);
                $sPrice = $catalogItem['consultant_price'] !== null ? (float)$catalogItem['consultant_price'] : null;
                $this->boqRepo->addItem($workOrderId, [
                    'contract_item_id'      => (int)$catalogItem['id'],
                    'item_code'             => (string)$catalogItem['item_code'],
                    'description'           => (string)$catalogItem['description'],
                    'unit'                  => (string)$catalogItem['unit'],
                    'quantity'              => $qty,
                    'contractor_unit_price' => $cPrice,
                    'consultant_unit_price' => $sPrice,
                    'source'                => 'calc_excel',
                    'source_ref'            => 'نموذج حساب الكميات (قائمة ' . CatalogRepository::detectPriceYear($order) . ')',
                    'notes'                 => 'مرحل تلقائياً من نموذج حساب الكميات — بانتظار التأكيد البشري',
                ], $userId);
            } else {
                $unmatched++;
                $this->boqRepo->addItem($workOrderId, [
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

        return ['added' => $added, 'unmatched' => $unmatched];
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
     * Imports a real SEC UDS Estimate Excel/CSV file directly into wo_materials (planned materials)
     * and wo_qty_calc_rows (planned contractor baseline works tagged [UDS]) + updates contract year if blank.
     *
     * @return array{materials:int,works:int,wo_type:?string,price_year:int,uds_contractor_total:float}
     */
    public function parseUdsFile(int $workOrderId, int $docId, string $filePath, string $extension): array
    {
        $rows = SimpleXlsx::readFile($filePath, $extension);
        $parsed = self::parseUdsRows($rows);
        if ($parsed['materials'] === [] && $parsed['works'] === []) {
            return ['materials' => 0, 'works' => 0, 'wo_type' => null, 'price_year' => 2026, 'uds_contractor_total' => 0.0];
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
                    disbursed_qty, returned_qty, net_qty, unit_cost, notes
                ) VALUES (
                    :wo_id, :doc_id, :code, :desc, :unit,
                    :disb, 0, :net, :cost, :notes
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
                    ':disb'   => $m['qty'],
                    ':net'    => $m['qty'],
                    ':cost'   => $m['unit_cost'],
                    ':notes'  => 'مستورد تلقائياً من مقايسة UDS التقديرية',
                ]);
                $existingMats[$norm] = true;
                $matCount++;
            }

            // Replace previous [UDS] qty_calc_rows cleanly
            $this->pdo->prepare("DELETE FROM wo_qty_calc_rows WHERE work_order_id = :wo AND notes LIKE '[UDS]%'")
                ->execute([':wo' => $workOrderId]);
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
            'wo_type'              => $parsed['wo_type'],
            'price_year'           => $parsed['price_year'],
            'uds_contractor_total' => $parsed['uds_contractor_total'],
        ];
    }
}
