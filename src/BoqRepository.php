<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use Throwable;

/**
 * Work Order BOQ Repository (Principles 3, 4, 5, 6):
 * - Preserves NULL prices (never coerces missing price to 0)
 * - Separates auto_extracted vs user_reviewed vs approved_locked
 * - Delegates all totals exclusively to CalculationEngine
 */
final class BoqRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listByOrder(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT b.*,
                   c.category AS catalog_category,
                   c.unit AS catalog_unit,
                   v.name AS verifier_name
            FROM wo_boq_items b
            LEFT JOIN contract_items c ON c.id = b.contract_item_id
            LEFT JOIN users v ON v.id = b.verified_by
            WHERE b.work_order_id = :work_order_id
            ORDER BY b.id ASC
        ");
        $stmt->execute([':work_order_id' => $workOrderId]);

        return $stmt->fetchAll();
    }

    /**
     * @param array{
     *   contract_item_id:?int,
     *   item_code:string,
     *   description:string,
     *   unit:string,
     *   quantity:float,
     *   contractor_unit_price:?float,
     *   consultant_unit_price:?float,
     *   source?:string,
     *   source_ref?:?string,
     *   notes?:string,
     *   verification_state?:string
     * } $data
     */
    public function addItem(int $workOrderId, array $data, int $userId): int
    {
        $qty = round((float)$data['quantity'], 3);
        $catalogCode = null; // the 2026 catalog code of the line (when it resolves in the order's catalog)
        $ordStmt = $this->pdo->prepare('SELECT contract_no, price_year FROM work_orders WHERE id = :id LIMIT 1');
        $ordStmt->execute([':id' => $workOrderId]);
        $ordRow = $ordStmt->fetch();
        $yr = is_array($ordRow) ? CatalogRepository::detectPriceYear($ordRow) : null;

        // البنود تُستمد تلقائياً من كتالوج عقد الأمر (الكود الصحيح لسنة العقد + الوصف والوحدة الرسميين)
        if (($data['price_source'] ?? '') !== 'external_supplier') {
            if (is_array($ordRow)) {
                $catRow = (new CatalogRepository($this->pdo))->findByCodeForYear(trim((string)($data['item_code'] ?? '')), $yr);
                if ($catRow !== null) {
                    $catalogCode = trim((string)$catRow['item_code']);
                    $data['contract_item_id'] = (int)$catRow['id'];
                    $official = ($yr === 2021 && trim((string)($catRow['code_2021'] ?? '')) !== '')
                        ? trim((string)$catRow['code_2021'])
                        : trim((string)$catRow['item_code']);
                    $data['item_code']   = $official;
                    $data['description'] = (string)$catRow['description'];
                    $data['unit']        = (string)$catRow['unit'];
                    $data['price_source'] = 'contract';
                    // ق-هـ: the order itself (its contract + stored year), never [contract, detectPriceYear()] — an order with no
                    // contract and no year, or a contract outside the price lists, stays unpriced (isPriced), not 2026
                    if (!isset($data['contractor_unit_price']) || $data['contractor_unit_price'] === null) {
                        $data['contractor_unit_price'] = CatalogRepository::resolvePriceForOrder($catRow, $ordRow);
                    }
                    if (!isset($data['consultant_unit_price']) || $data['consultant_unit_price'] === null) {
                        $data['consultant_unit_price'] = CatalogRepository::resolveConsultantPriceForOrder($catRow, $ordRow);
                    }
                }
            }
        }
        // batch 25 (L-01 closed): 306010006 «كشط عن طريق مقاولي الأمانة / الهيئة الملكية / الجهات الأخرى» (2021 code
        // 306010005) is never generated — a person adds it with the evidence document and the segments it covers, else refused.
        // Review M-1: that refusal is the MANUAL path's only (source «manual» — boq/add); a 006 line of an import / office
        // sheet / automatic run is stored as a comparison only (excluded_from_total, MILLING_COMPARISON_ONLY: never billed,
        // never an exception that rolls the whole import back). LOW 3: a custom-code / external-supplier line is checked by
        // its code + the order's contract year too (it skips the catalog lookup).
        $millingExcluded = null;
        if (self::isMillingOtherAgencyCode($catalogCode, (string)($data['item_code'] ?? ''), $yr)) {
            if ((string)($data['source'] ?? 'manual') === 'manual') {
                $data['source_ref'] = $this->millingEvidenceRef($workOrderId, $data['milling_evidence'] ?? null);
            } else {
                if (!$this->hasExcludedColumn()) {
                    throw new \RuntimeException('سطر 306010006 ما اتسجلش: جدول المقايسة من غير عمود «برّه الإجمالي» (migration 072).');
                }
                $millingExcluded = self::MILLING_COMPARISON_ONLY;
            }
        }
        unset($data['milling_evidence']);
        // V-35 after the catalog lookup: the line's unit is the catalog's (a «%» line carries a SAR base, not a count)
        $v35Err = CalculationEngine::validateQuantityMagnitude(
            $qty,
            (string)($data['item_code'] ?? ''),
            (string)($data['unit'] ?? '')
        );
        if ($v35Err !== null) {
            throw new \InvalidArgumentException($v35Err);
        }
        $cPrice = isset($data['contractor_unit_price']) && $data['contractor_unit_price'] !== null
            ? round((float)$data['contractor_unit_price'], 2)
            : null;
        $sPrice = isset($data['consultant_unit_price']) && $data['consultant_unit_price'] !== null
            ? round((float)$data['consultant_unit_price'], 4) // DECIMAL(14,4) since migration 038; the line total stays 2
            : null;

        $cTotal = CalculationEngine::computeLineTotal($qty, $cPrice) ?? 0.0;
        $sTotal = CalculationEngine::computeLineTotal($qty, $sPrice) ?? 0.0;

        $source = (string)($data['source'] ?? 'manual');
        $priceSource = (string)($data['price_source'] ?? (($data['contract_item_id'] === null && $cPrice !== null && $cPrice > 0) ? 'external_supplier' : 'contract'));
        if (!in_array($priceSource, ['contract', 'external_supplier'], true)) {
            $priceSource = 'contract';
        }
        $tier = (string)($data['confidence_tier'] ?? ($source === 'manual' ? 'A' : ($source === 'rules' ? 'A' : 'B')));
        if (!in_array($tier, ['A', 'B', 'C', 'D'], true)) {
            $tier = 'A';
        }
        $vState = (string)($data['verification_state'] ?? ($source === 'manual' ? 'user_reviewed' : 'auto_extracted'));
        $verifiedBy = $vState === 'user_reviewed' ? $userId : null;
        $verifiedAt = $vState === 'user_reviewed' ? date('Y-m-d H:i:s') : null;

        $ownTx = !$this->pdo->inTransaction(); // nested in a caller's transaction (migration 011, saveSiteAnswer)
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare("
                INSERT INTO wo_boq_items (
                    work_order_id, contract_item_id, item_code, description, unit,
                    quantity, contractor_unit_price, consultant_unit_price,
                    contractor_line_total, consultant_line_total,
                    source, price_source, confidence_tier, verification_state, rule_version, source_ref,
                    verified_by, verified_at, notes, created_by" . ($millingExcluded !== null ? ', ' . CalculationEngine::EXCLUDED_COLUMN : '') . "
                ) VALUES (
                    :work_order_id, :contract_item_id, :item_code, :description, :unit,
                    :quantity, :contractor_unit_price, :consultant_unit_price,
                    :contractor_line_total, :consultant_line_total,
                    :source, :price_source, :c_tier, :v_state, :r_ver, :s_ref,
                    :v_by, :v_at, :notes, :created_by" . ($millingExcluded !== null ? ', :excluded' : '') . "
                )
            ");
            $params = [
                ':work_order_id'         => $workOrderId,
                ':contract_item_id'      => $data['contract_item_id'],
                ':item_code'             => $data['item_code'],
                ':description'           => $data['description'],
                ':unit'                  => $data['unit'],
                ':quantity'              => $qty,
                ':contractor_unit_price' => $cPrice,
                ':consultant_unit_price' => $sPrice,
                ':contractor_line_total' => $cTotal,
                ':consultant_line_total' => $sTotal,
                ':source'                => $source,
                ':price_source'          => $priceSource,
                ':c_tier'                => $tier,
                ':v_state'               => $vState,
                ':r_ver'                 => CalculationEngine::ENGINE_VERSION,
                ':s_ref'                 => $data['source_ref'] ?? null,
                ':v_by'                  => $verifiedBy,
                ':v_at'                  => $verifiedAt,
                ':notes'                 => ($data['notes'] ?? '') !== '' ? $data['notes'] : null,
                ':created_by'            => $userId,
            ];
            if ($millingExcluded !== null) {
                $params[':excluded'] = $millingExcluded;
            }
            $stmt->execute($params);

            $id = (int)$this->pdo->lastInsertId();
            $this->recalculateTotalsInTx($workOrderId);
            if ($ownTx) {
                $this->pdo->commit();
            }

            return $id;
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Quantity / prices of one row (totals recalculated). `$markReviewed` = false for system corrections (migrations):
     * verification_state / verified_by / verified_at stay as they were — a migration never poses as a human review.
     * `$auditReason` = the reason written on the edit event (default: the generic «تعديل يدوي …» text) — e.g. migration
     * 017 records the owner's decision with its source on the boq.item_edited event itself.
     */
    public function updateItem(
        int $workOrderId,
        int $itemId,
        float $quantity,
        ?float $contractorUnitPrice,
        ?float $consultantUnitPrice,
        string $notes = '',
        ?int $userId = null,
        bool $markReviewed = true,
        string $editEvent = self::MANUAL_EDIT_EVENT,
        string $auditReason = ''
    ): void {
        $qty = round($quantity, 3);
        // V-35 with the line's own code and unit (the catalog's unit when the line is linked): a «%» line's quantity is a SAR base
        $uStmt = $this->pdo->prepare('SELECT b.item_code, COALESCE(NULLIF(c.unit, \'\'), b.unit) AS unit FROM wo_boq_items b LEFT JOIN contract_items c ON c.id = b.contract_item_id WHERE b.id = :id AND b.work_order_id = :wo');
        $uStmt->execute([':id' => $itemId, ':wo' => $workOrderId]);
        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC) ?: ['item_code' => '', 'unit' => ''];
        $v35Err = CalculationEngine::validateQuantityMagnitude($qty, (string)$uRow['item_code'], (string)$uRow['unit']);
        if ($v35Err !== null) {
            throw new \InvalidArgumentException($v35Err);
        }
        $cPrice = $contractorUnitPrice !== null ? round($contractorUnitPrice, 2) : null;
        $sPrice = $consultantUnitPrice !== null ? round($consultantUnitPrice, 4) : null; // DECIMAL(14,4) since migration 038
        $cTotal = CalculationEngine::computeLineTotal($qty, $cPrice) ?? 0.0;
        $sTotal = CalculationEngine::computeLineTotal($qty, $sPrice) ?? 0.0;

        $ownTx = !$this->pdo->inTransaction(); // nested in a caller's transaction (migration 011, saveSiteAnswer)
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            // review of the batch-1 gate (M3 «اليدوي يحكم»): a user's change of the quantity or a price is recorded
            // (boq.item_edited, the row id) — calculateAndSyncBoq keeps such a generated row as it is
            $beforeRow = null;
            if ($markReviewed && $userId !== null && $userId > 0) {
                $bStmt = $this->pdo->prepare('SELECT id, item_code, quantity, contractor_unit_price, consultant_unit_price, source_ref FROM wo_boq_items WHERE id = :id AND work_order_id = :wo FOR UPDATE');
                $bStmt->execute([':id' => $itemId, ':wo' => $workOrderId]);
                $beforeRow = $bStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            $stmt = $this->pdo->prepare("
                UPDATE wo_boq_items
                SET quantity = :quantity,
                    contractor_unit_price = :c_price,
                    consultant_unit_price = :s_price,
                    contractor_line_total = :c_total,
                    consultant_line_total = :s_total,
                    verification_state = IF(:mark = 1, 'user_reviewed', verification_state),
                    verified_by = IF(:mark2 = 1, COALESCE(:v_by, verified_by), verified_by),
                    verified_at = IF(:mark3 = 1, CURRENT_TIMESTAMP, verified_at),
                    notes = :notes
                WHERE id = :id AND work_order_id = :work_order_id
            ");
            $stmt->execute([
                ':quantity'      => $qty,
                ':c_price'       => $cPrice,
                ':s_price'       => $sPrice,
                ':c_total'       => $cTotal,
                ':s_total'       => $sTotal,
                ':v_by'          => $userId,
                ':mark'          => $markReviewed ? 1 : 0,
                ':mark2'         => $markReviewed ? 1 : 0,
                ':mark3'         => $markReviewed ? 1 : 0,
                ':notes'         => $notes !== '' ? $notes : null,
                ':id'            => $itemId,
                ':work_order_id' => $workOrderId,
            ]);

            $this->recalculateTotalsInTx($workOrderId);
            $p2 = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
            if (is_array($beforeRow) && (abs((float)$beforeRow['quantity'] - $qty) > 0.0005
                || $p2($beforeRow['contractor_unit_price']) !== $cPrice || $p2($beforeRow['consultant_unit_price']) !== $sPrice)) {
                $roleStmt = $this->pdo->prepare('SELECT role FROM users WHERE id = :id');
                $roleStmt->execute([':id' => $userId]);
                (new AuditLogger($this->pdo))->log($workOrderId, $editEvent, $userId, (string)($roleStmt->fetchColumn() ?: 'system'),
                    ['row_id' => $itemId, 'item_code' => (string)$beforeRow['item_code'], 'quantity' => round((float)$beforeRow['quantity'], 3),
                     'contractor_unit_price' => $p2($beforeRow['contractor_unit_price']), 'consultant_unit_price' => $p2($beforeRow['consultant_unit_price']),
                     'source_ref' => $beforeRow['source_ref'] === null ? null : (string)$beforeRow['source_ref']], // review M-4: the provenance before the edit is kept
                    ['row_id' => $itemId, 'item_code' => (string)$beforeRow['item_code'], 'quantity' => $qty, 'contractor_unit_price' => $cPrice, 'consultant_unit_price' => $sPrice],
                    $auditReason !== '' ? $auditReason : ($editEvent === self::MANUAL_EDIT_EVENT
                        ? 'تعديل يدوي على بند المقايسة (الكمية / السعر) — اليدوي يحكم في إعادة الحساب'
                        : 'اعتماد كمية الحصر على بند المقايسة — مش تعديل يدوي (إعادة الحساب بتحسبه عادي)'));
            }
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Audit event of a user's change of a BOQ row's quantity / price (updateItem) — the «manual» mark (M3). */
    public const MANUAL_EDIT_EVENT = 'boq.item_edited';

    /**
     * Audit event of «اعتماد كمية الحصر» (BoqPreparationService::applyCalcQtyToBoq — the quantity-survey figure, not a hand
     * figure): NOT a manual mark, never counted by manualEditedRowIds (review of the batch-1 gate, MEDIUM 3).
     */
    public const CALC_QTY_APPROVED_EVENT = 'boq.calc_qty_approved';

    /**
     * Ids of the order's BOQ rows the user changed by hand (quantity or a price — audit boq.item_edited, written by
     * updateItem). «اليدوي يحكم» (RN-050): TrenchCalcEngine::calculateAndSyncBoq never archives or rewrites such a
     * generated row; when the engine's value differs, rule V-47 warns.
     *
     * @return list<int>
     */
    public function manualEditedRowIds(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare("SELECT DISTINCT CAST(JSON_UNQUOTE(JSON_EXTRACT(after_json, '$.row_id')) AS UNSIGNED) FROM audit_events
            WHERE work_order_id = :wo AND event_type = :ev AND JSON_VALID(after_json)");
        $stmt->execute([':wo' => $workOrderId, ':ev' => self::MANUAL_EDIT_EVENT]);
        return array_values(array_filter(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), static fn(int $i): bool => $i > 0));
    }

    /**
     * Carries a human review over to a regenerated row (calculateAndSyncBoq): the row it replaces was reviewed and the
     * new one has the same item, quantity and prices → same verification_state / verified_by / verified_at, plus a note
     * naming the old row. Only a 'user_reviewed' old row counts; returns true when carried.
     *
     * @param array<string, mixed> $oldRow the replaced (archived) row
     */
    public function carryReview(int $workOrderId, int $newId, array $oldRow): bool
    {
        if ((string)($oldRow['verification_state'] ?? '') !== 'user_reviewed') {
            return false;
        }
        // notes is VARCHAR(500): shorten the calculation text, never the marker (it names the replaced row)
        $marker = " [المراجعة منقولة من الصف #{$oldRow['id']} — نفس البند والكمية والسعر]";
        $stmt = $this->pdo->prepare("
            UPDATE wo_boq_items
            SET verification_state = 'user_reviewed', verified_by = :vb, verified_at = :va,
                notes = CONCAT(LEFT(COALESCE(notes, ''), :room), :marker)
            WHERE id = :id AND work_order_id = :wo AND verification_state = 'auto_extracted'
        ");
        $stmt->execute([
            ':vb' => $oldRow['verified_by'] ?? null, ':va' => $oldRow['verified_at'] ?? null,
            ':room' => 500 - mb_strlen($marker, 'UTF-8'),
            ':marker' => $marker,
            ':id' => $newId, ':wo' => $workOrderId,
        ]);
        return $stmt->rowCount() > 0;
    }

    /**
     * RN-016 item 3: a regenerated row from the SAME source and rule as the reviewed row it replaces inherits that review
     * (TrenchCalcEngine::reviewInheritance decides): verification_state / verified_by / verified_at of the old row, and
     * the marker («مؤكد بالمرجع: موروث من صف #…») put FIRST in the notes so the 500-char limit never cuts it. Only a
     * 'user_reviewed' old row onto an 'auto_extracted' row; returns true when inherited.
     *
     * @param array<string, mixed> $oldRow the replaced (archived) row
     */
    public function inheritReview(int $workOrderId, int $newId, array $oldRow, string $marker): bool
    {
        if ((string)($oldRow['verification_state'] ?? '') !== 'user_reviewed' || trim($marker) === '') {
            return false;
        }
        $stmt = $this->pdo->prepare("
            UPDATE wo_boq_items
            SET verification_state = 'user_reviewed', verified_by = :vb, verified_at = :va,
                notes = LEFT(CONCAT(:marker, IF(COALESCE(notes, '') = '', '', CONCAT(' | ', notes))), 500)
            WHERE id = :id AND work_order_id = :wo AND verification_state = 'auto_extracted'
        ");
        $stmt->execute([
            ':vb' => $oldRow['verified_by'] ?? null, ':va' => $oldRow['verified_at'] ?? null,
            ':marker' => trim($marker), ':id' => $newId, ':wo' => $workOrderId,
        ]);
        return $stmt->rowCount() > 0;
    }

    /** Whether wo_boq_items has the derived_from column (migration 013); cached per repository. */
    public function hasDerivedFrom(): bool
    {
        if ($this->derivedFromReady === null) {
            $this->derivedFromReady = (bool)$this->pdo->query("SHOW COLUMNS FROM wo_boq_items LIKE 'derived_from'")->fetch();
        }
        return $this->derivedFromReady;
    }

    /**
     * Records the trench rows a generated row was computed from (JSON, TrenchCalcEngine::derivedFromJson). No-op before
     * migration 013 (column missing). updated_at is kept: this is provenance, not a change of the row.
     */
    public function setDerivedFrom(int $workOrderId, int $itemId, string $json): void
    {
        if (!$this->hasDerivedFrom()) {
            return;
        }
        $this->pdo->prepare('UPDATE wo_boq_items SET derived_from = :d, updated_at = updated_at WHERE id = :id AND work_order_id = :wo')
            ->execute([':d' => $json, ':id' => $itemId, ':wo' => $workOrderId]);
    }

    private ?bool $derivedFromReady = null;

    /** Whether wo_boq_items has the excluded_from_total column (migration 072, decision D4); cached per repository. */
    public function hasExcludedColumn(): bool
    {
        if ($this->excludedReady === null) {
            $this->excludedReady = (bool)$this->pdo->query("SHOW COLUMNS FROM wo_boq_items LIKE '" . CalculationEngine::EXCLUDED_COLUMN . "'")->fetch();
        }
        return $this->excludedReady;
    }

    private ?bool $excludedReady = null;

    /**
     * The order's lines with what CalculationEngine::summarizeBoq needs to total them — the quantity, the two prices, the
     * verification state and (decision D4, panel 13a) the excluded-from-total reason, so a line out of the totals is in
     * none of them. The one load for every stored-total check (recalculateTotals and the migrations' total checks).
     *
     * @return list<array<string, mixed>>
     */
    public function rowsForTotals(int $workOrderId): array
    {
        $st = $this->pdo->prepare('SELECT quantity, contractor_unit_price, consultant_unit_price, verification_state'
            . ($this->hasExcludedColumn() ? ', ' . CalculationEngine::EXCLUDED_COLUMN : '') . ' FROM wo_boq_items WHERE work_order_id = :wo_id');
        $st->execute([':wo_id' => $workOrderId]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Decision D4 (panel 13a): counts a line in the totals again («+») or takes it out with a reason. The line is never
     * archived or changed otherwise (updated_at kept); the order totals follow. Refused on an approved / locked line.
     */
    public function setExcludedFromTotal(int $workOrderId, int $itemId, ?string $reason, int $userId): bool
    {
        if (!$this->hasExcludedColumn()) {
            return false;
        }
        $reason = $reason !== null && trim($reason) !== '' ? Helpers::strSub(trim($reason), 0, 160) : null;
        if ($reason === null) {
            // review M-1: a 306010006 line with no evidence document (an import's comparison line) never counts by «+» —
            // it is added by hand with the document and the segments (BoqRepository::addItem)
            $mStmt = $this->pdo->prepare('SELECT b.item_code, b.source_ref, c.item_code AS catalog_code, w.contract_no, w.price_year
                FROM wo_boq_items b JOIN work_orders w ON w.id = b.work_order_id LEFT JOIN contract_items c ON c.id = b.contract_item_id
                WHERE b.id = :id AND b.work_order_id = :wo');
            $mStmt->execute([':id' => $itemId, ':wo' => $workOrderId]);
            $mRow = $mStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($mRow)
                && self::isMillingOtherAgencyCode($mRow['catalog_code'] !== null ? (string)$mRow['catalog_code'] : null, (string)$mRow['item_code'], CatalogRepository::detectPriceYear($mRow))
                && !str_starts_with((string)($mRow['source_ref'] ?? ''), TrenchCalcEngine::MILLING_OTHER_AGENCY_REF)) {
                throw new \InvalidArgumentException(self::MILLING_EVIDENCE_REFUSAL);
            }
        }
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $st = $this->pdo->prepare("UPDATE wo_boq_items SET excluded_from_total = :r, updated_at = updated_at
                WHERE id = :id AND work_order_id = :wo AND verification_state <> 'approved_locked'
                  AND NOT (NULLIF(TRIM(excluded_from_total), '') <=> :r2)"); // review L3: '' / blanks = NULL = counted (countedSql)
            $st->execute([':r' => $reason, ':r2' => $reason, ':id' => $itemId, ':wo' => $workOrderId]);
            $changed = $st->rowCount() > 0;
            if ($changed) {
                $this->recalculateTotalsInTx($workOrderId);
                $roleStmt = $this->pdo->prepare('SELECT role FROM users WHERE id = :id');
                $roleStmt->execute([':id' => $userId]);
                (new AuditLogger($this->pdo))->log($workOrderId, $reason === null ? 'boq.counted_again' : 'boq.excluded_from_total', $userId, (string)($roleStmt->fetchColumn() ?: 'system'), null,
                    ['item_id' => $itemId, 'reason' => $reason], $reason === null ? 'رجوع السطر للإجمالي (+)' : 'السطر برّه الإجمالي: ' . $reason);
            }
            if ($ownTx) {
                $this->pdo->commit();
            }
            return $changed;
        } catch (\Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Review M2 (decision D4): the lines of an order a person counted back in the totals («+», audit boq.counted_again) —
     * a re-run of a migration / engine never takes them out again. Line id => true.
     *
     * @return array<int, true>
     */
    public function countedAgainItemIds(int $workOrderId): array
    {
        $st = $this->pdo->prepare("SELECT after_json FROM audit_events WHERE work_order_id = :wo AND event_type = 'boq.counted_again'");
        $st->execute([':wo' => $workOrderId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $aj) {
            $id = (int)((json_decode((string)$aj, true) ?: [])['item_id'] ?? 0);
            if ($id > 0) {
                $out[$id] = true;
            }
        }
        return $out;
    }

    public function verifyItem(int $workOrderId, int $itemId, int $userId): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE wo_boq_items
            SET verification_state = 'user_reviewed',
                verified_by = :uid,
                verified_at = CURRENT_TIMESTAMP
            WHERE id = :id AND work_order_id = :wo_id AND verification_state = 'auto_extracted'
        ");
        $stmt->execute([':uid' => $userId, ':id' => $itemId, ':wo_id' => $workOrderId]);
    }

    /** Batch 29 (foundation closeout §4 item 1): the note on an auto line «أكّد الكل» leaves pending (no source_ref). */
    public const NEEDS_SOURCE_NOTE = 'محتاج مصدر قبل التأكيد';

    /** Batch 29 review M5: the note on an auto line computed by the engine's rules — confirmed one by one after a review. */
    public const RULES_REVIEW_NOTE = 'محسوبة من القواعد، راجعها';

    /** Batch 29 review M5: the source_ref mark of a line the engine generated («توليد آلي بقواعد …») — never a source. */
    public const RULE_DERIVED_MARK = 'توليد آلي';
    /** b29 tools check (board 2, 2026-12-11): «استنتاج تلقائي من المرفقات (…)» names no file / page — no source for «أكّد الكل». */
    public const AUTO_INFER_MARK = 'استنتاج تلقائي';

    /** b29 tools check (coordinator decision b): the note on an «استنتاج تلقائي» line — confirmed one by one. */
    public const AUTO_INFER_NOTE = 'محتاجة مراجعة: مصدرها من غير ملف أو صفحة';

    /** Batch 29: a line carries a source text when its source_ref is not blank (the same test as sourceRefSql). */
    public static function hasSourceRef(array $item): bool
    {
        return trim((string)($item['source_ref'] ?? '')) !== '';
    }

    /** Batch 29 review M5: a line the engine computed (source «rules» or «توليد آلي …» in its ref) — its ref is no source. */
    public static function isRuleDerived(array $item): bool
    {
        return (string)($item['source'] ?? '') === 'rules' || str_contains((string)($item['source_ref'] ?? ''), self::RULE_DERIVED_MARK);
    }

    /** b29 tools check: a line whose ref is «استنتاج تلقائي من المرفقات (…)» (not a rules line) — names no file / page. */
    public static function isAutoInferred(array $item): bool
    {
        return !self::isRuleDerived($item) && str_contains((string)($item['source_ref'] ?? ''), self::AUTO_INFER_MARK);
    }

    /** Batch 29: the SQL condition of a line with a source text (hasSourceRef); `$alias` = the table alias with its dot. */
    public static function sourceRefSql(string $alias = ''): string
    {
        return "({$alias}source_ref IS NOT NULL AND TRIM({$alias}source_ref) <> '')";
    }

    /** Batch 29 review M5: a REAL source — a source text that is not the engine's own rules (isRuleDerived) nor «استنتاج تلقائي» (isAutoInferred). */
    public static function realSourceSql(string $alias = ''): string
    {
        return '(' . self::sourceRefSql($alias) . " AND COALESCE({$alias}source, '') <> 'rules' AND {$alias}source_ref NOT LIKE '%" . self::RULE_DERIVED_MARK . "%' AND {$alias}source_ref NOT LIKE '%" . self::AUTO_INFER_MARK . "%')";
    }

    /**
     * Batch 29 (+ review M5): the counted «auto_extracted» lines split — `with` = a real source (what «أكّد N سطر بمصدر»
     * confirms), `rules` = computed by the engine's rules (RULES_REVIEW_NOTE, confirmed one by one), `infer` = «استنتاج
     * تلقائي» with no file / page (AUTO_INFER_NOTE, one by one), `without` = no source at all (NEEDS_SOURCE_NOTE). A line out
     * of the totals is in none (decision D4).
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @return array{with: list<array<string, mixed>>, rules: list<array<string, mixed>>, infer: list<array<string, mixed>>, without: list<array<string, mixed>>}
     */
    public static function unverifiedBySource(array $boqItems): array
    {
        $out = ['with' => [], 'rules' => [], 'infer' => [], 'without' => []];
        foreach ($boqItems as $bi) {
            if ((string)($bi['verification_state'] ?? '') !== 'auto_extracted' || CalculationEngine::isExcludedFromTotal($bi)) {
                continue;
            }
            $out[!self::hasSourceRef($bi) ? 'without' : (self::isRuleDerived($bi) ? 'rules' : (self::isAutoInferred($bi) ? 'infer' : 'with'))][] = $bi;
        }
        return $out;
    }

    /** Batch 29 b-4: the audit event of a line the engine confirmed from its official source (autoConfirmFromSource). */
    public const AUTO_SOURCE_EVENT = 'boq.auto_source_verified';

    /** Batch 29 review M3: the audit event of «رجّع غير مؤكد» (revertAutoSource). */
    public const AUTO_SOURCE_REVERT_EVENT = 'boq.auto_source_reverted';

    /** Batch 29 b-4: the mark of such a confirmation (audit reason / role) — the line has no person in verified_by. */
    public const AUTO_SOURCE_MARK = 'auto-source';

    /**
     * Batch 29 b-4 (G-01) + review M3 / re-review LOW 4: the document kind comes from the attached document's own
     * wo_documents.doc_type — never from words of the source_ref — and only an official READ document counts. Today that
     * is the drawing (sketch) only: «materials_list» (قائمة المواد) is the planned list, not the issued warehouse statement
     * (DocumentRepository::DOC_TYPES has no «بيان المستودع» type), and a lab certificate / an approved UDS are stored as
     * «other». Add a kind here only when DOC_TYPES gets its real type.
     */
    public const AUTO_SOURCE_DOC_TYPES = ['sketch' => 'drawing'];

    /**
     * Batch 29 review M3: marks of a line taken from the contractor's submitted statement (its serial «S/N», «البيان»,
     * the HORUS review import) — never confirmed by the engine, whatever document it names.
     */
    public const SUBMITTED_STATEMENT_MARKS = ['S/N', 'البيان', 'بيان الأعمال', 'horus:'];

    /**
     * Batch 29 b-4 + review M3: whether an «auto_extracted» line may be confirmed by the engine from its source (pure). ALL of:
     *  - a counted line that is neither engine-derived (isRuleDerived) nor from the contractor's submitted statement
     *    (SUBMITTED_STATEMENT_MARKS);
     *  - its source_ref names an ACTIVE document of the order (owner_doc:<original_name>) whose doc_type is an official
     *    kind (AUTO_SOURCE_DOC_TYPES);
     *  - THAT document's own reading recorded a quantity for the line's item code (`$readings[doc id][item_code]`: the
     *    quantity-sheet rows / the OCR items of the document) and it equals the line quantity (±0.0005) — a «= n» written
     *    in the ref is never read.
     * Returns ['kind', 'source_qty', 'document', 'document_id'] or null.
     *
     * @param array<string, array{id:int, doc_type:string}> $activeDocs original_name => the document
     * @param array<int, array<string, float>>               $readings  document id => item_code => recorded quantity
     * @return array{kind:string, source_qty:float, document:string, document_id:int}|null
     */
    public static function autoSourceMatch(array $item, array $activeDocs, array $readings): ?array
    {
        $ref = trim((string)($item['source_ref'] ?? ''));
        if ((string)($item['verification_state'] ?? '') !== 'auto_extracted' || CalculationEngine::isExcludedFromTotal($item)
            || $ref === '' || self::isRuleDerived($item) || self::isAutoInferred($item)) {
            return null;
        }
        foreach (self::SUBMITTED_STATEMENT_MARKS as $mk) {
            if (mb_stripos($ref, $mk) !== false) {
                return null;
            }
        }
        if (preg_match('/^owner_doc:\s*(.+?\.(?:pdf|xlsx|xls|csv|png|jpe?g))/iu', $ref, $dm) !== 1) {
            return null;
        }
        $doc = $activeDocs[trim($dm[1])] ?? null;
        if ($doc === null || !isset(self::AUTO_SOURCE_DOC_TYPES[(string)$doc['doc_type']])) {
            return null;
        }
        $code = (string)($item['item_code'] ?? '');
        $srcQty = $readings[(int)$doc['id']][$code] ?? null;
        if ($srcQty === null || abs((float)$srcQty - (float)($item['quantity'] ?? 0)) > 0.0005) {
            return null;
        }
        return ['kind' => self::AUTO_SOURCE_DOC_TYPES[(string)$doc['doc_type']], 'source_qty' => (float)$srcQty, 'document' => trim($dm[1]), 'document_id' => (int)$doc['id']];
    }

    /**
     * Batch 29 review M3: the quantities the order's active documents' own readings recorded, by document and item code:
     * the quantity-sheet rows (wo_qty_calc_rows: the sheet's own sketch_qty, else its calc_qty; a 0 is no reading) and the OCR items whose code is the item code
     * (wo_ocr_results.extracted_items_json, a plain number only). The first reading of a code in a document wins.
     *
     * @return array<int, array<string, float>>
     */
    public function documentReadings(int $workOrderId): array
    {
        $out = [];
        $st = $this->pdo->prepare('SELECT q.document_id, q.item_code, CASE WHEN q.sketch_qty > 0 THEN q.sketch_qty WHEN q.calc_qty > 0 THEN q.calc_qty END AS qty FROM wo_qty_calc_rows q
            JOIN wo_documents d ON d.id = q.document_id AND d.deleted_at IS NULL WHERE q.work_order_id = :wo ORDER BY q.id');
        $st->execute([':wo' => $workOrderId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['qty'] !== null && !isset($out[(int)$r['document_id']][(string)$r['item_code']])) {
                $out[(int)$r['document_id']][(string)$r['item_code']] = (float)$r['qty'];
            }
        }
        // batch 30: a split bundle's stored reading is its sections' text — the sections are read, never the bundle again
        $st = $this->pdo->prepare("SELECT o.document_id, o.extracted_items_json FROM wo_ocr_results o
            JOIN wo_documents d ON d.id = o.document_id AND d.deleted_at IS NULL AND d.parse_status <> 'split' WHERE o.work_order_id = :wo ORDER BY o.id");
        $st->execute([':wo' => $workOrderId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $items = json_decode((string)$r['extracted_items_json'], true);
            foreach (is_array($items) ? $items : [] as $it) {
                $code = trim((string)($it['code'] ?? ''));
                $qty = trim((string)($it['qty'] ?? ''));
                if (preg_match('/^\d{9}$/', $code) === 1 && preg_match('/^\d+(?:\.\d+)?$/', $qty) === 1 && !isset($out[(int)$r['document_id']][$code])) {
                    $out[(int)$r['document_id']][$code] = (float)$qty;
                }
            }
        }
        return $out;
    }

    /**
     * Batch 29 b-4: the engine rule — confirms every line of an open order that autoSourceMatch() accepts
     * (verification_state → user_reviewed, verified_by NULL = no person, verified_at now) and writes ONE audit event
     * AUTO_SOURCE_EVENT naming each line, its document, kind and recorded quantity (reason «auto-source»). An approved order
     * is never touched. Returns the ids of the lines confirmed (review M4: recalc_all reports them). Called by
     * RulesEngine::evaluate before the rules read the lines.
     *
     * @return list<int>
     */
    public function autoConfirmFromSource(int $workOrderId): array
    {
        $st = $this->pdo->prepare('SELECT status FROM work_orders WHERE id = :id');
        $st->execute([':id' => $workOrderId]);
        if ((string)$st->fetchColumn() === 'approved') {
            return [];
        }
        $items = $this->pdo->prepare("SELECT * FROM wo_boq_items WHERE work_order_id = :id AND verification_state = 'auto_extracted'");
        $items->execute([':id' => $workOrderId]);
        $rows = $items->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $d = $this->pdo->prepare('SELECT id, original_name, doc_type FROM wo_documents WHERE work_order_id = :id AND deleted_at IS NULL ORDER BY id');
        $d->execute([':id' => $workOrderId]);
        $docs = [];
        foreach ($d->fetchAll(PDO::FETCH_ASSOC) as $doc) {
            $docs[trim((string)$doc['original_name'])] ??= ['id' => (int)$doc['id'], 'doc_type' => (string)$doc['doc_type']];
        }
        $readings = $docs === [] ? [] : $this->documentReadings($workOrderId);
        if ($readings === []) {
            return []; // no document / no reading of one → nothing can match (autoSourceMatch needs a reading)
        }
        // re-review HIGH 1: a line a person took back («رجّع غير مؤكد») is never confirmed by the engine again — it waits
        // for a person (its latest revert is newer than its latest auto-confirm)
        $reverted = array_flip($this->autoSourceRevertedIds($workOrderId));
        $done = [];
        $upd = $this->pdo->prepare("UPDATE wo_boq_items SET verification_state = 'user_reviewed', verified_by = NULL, verified_at = CURRENT_TIMESTAMP
            WHERE id = :id AND work_order_id = :wo AND verification_state = 'auto_extracted'");
        foreach ($rows as $r) {
            if (isset($reverted[(int)$r['id']])) {
                continue;
            }
            $m = self::autoSourceMatch($r, $docs, $readings);
            if ($m === null) {
                continue;
            }
            $upd->execute([':id' => (int)$r['id'], ':wo' => $workOrderId]);
            if ($upd->rowCount() === 1) {
                $done[] = ['item_id' => (int)$r['id'], 'item_code' => (string)$r['item_code'], 'quantity' => (float)$r['quantity']] + $m;
            }
        }
        if ($done !== []) {
            (new AuditLogger($this->pdo))->log($workOrderId, self::AUTO_SOURCE_EVENT, null, self::AUTO_SOURCE_MARK, null, ['lines' => $done],
                self::AUTO_SOURCE_MARK . ': سطور اتأكدت من المخطط (الكروكي) المرفق والكمية = الكمية اللي قراءة المخطط سجّلتها (G-01، الدفعة 29 b-4)');
        }
        return array_column($done, 'item_id');
    }

    /**
     * Batch 29 re-review HIGH 1: the lines whose LATEST auto-source event is a revert («رجّع غير مؤكد»,
     * AUTO_SOURCE_REVERT_EVENT after AUTO_SOURCE_EVENT, by audit id) — autoConfirmFromSource leaves them to a person.
     *
     * @return list<int>
     */
    public function autoSourceRevertedIds(int $workOrderId): array
    {
        $ev = $this->pdo->prepare('SELECT event_type, before_json, after_json FROM audit_events WHERE work_order_id = :wo AND event_type IN (:c, :r) ORDER BY id');
        $ev->execute([':wo' => $workOrderId, ':c' => self::AUTO_SOURCE_EVENT, ':r' => self::AUTO_SOURCE_REVERT_EVENT]);
        $last = [];
        foreach ($ev->fetchAll(PDO::FETCH_ASSOC) as $e) {
            if ((string)$e['event_type'] === self::AUTO_SOURCE_EVENT) {
                foreach ((array)(json_decode((string)$e['after_json'], true)['lines'] ?? []) as $l) {
                    $last[(int)($l['item_id'] ?? 0)] = 'confirmed';
                }
            } else {
                foreach ((array)(json_decode((string)$e['before_json'], true)['item_ids'] ?? []) as $id) {
                    $last[(int)$id] = 'reverted';
                }
            }
        }
        unset($last[0]);
        return array_keys(array_filter($last, static fn(string $s): bool => $s === 'reverted'));
    }

    /**
     * Batch 29 review M3: the lines of the order the engine confirmed from their source (AUTO_SOURCE_EVENT) and that are
     * still «user_reviewed» with no person in verified_by — the ones «رجّع غير مؤكد» can take back.
     *
     * @return list<int>
     */
    public function autoSourceConfirmedIds(int $workOrderId): array
    {
        $ev = $this->pdo->prepare('SELECT after_json FROM audit_events WHERE work_order_id = :wo AND event_type = :e');
        $ev->execute([':wo' => $workOrderId, ':e' => self::AUTO_SOURCE_EVENT]);
        $ids = [];
        foreach ($ev->fetchAll(PDO::FETCH_COLUMN) as $j) {
            foreach ((array)(json_decode((string)$j, true)['lines'] ?? []) as $l) {
                $ids[(int)($l['item_id'] ?? 0)] = true;
            }
        }
        unset($ids[0]);
        if ($ids === []) {
            return [];
        }
        $st = $this->pdo->query("SELECT id FROM wo_boq_items WHERE work_order_id = " . $workOrderId . " AND verification_state = 'user_reviewed' AND verified_by IS NULL
            AND id IN (" . implode(',', array_keys($ids)) . ') ORDER BY id');
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Batch 29 review M3 «رجّع غير مؤكد»: puts the engine-confirmed lines of an open order (autoSourceConfirmedIds) back to
     * «auto_extracted», with ONE audit event AUTO_SOURCE_REVERT_EVENT naming them and the person. Refused on an approved
     * order (nothing written). Returns the ids reverted.
     *
     * @return list<int>
     */
    public function revertAutoSource(int $workOrderId, int $userId, string $role): array
    {
        $st = $this->pdo->prepare('SELECT status FROM work_orders WHERE id = :id');
        $st->execute([':id' => $workOrderId]);
        if ((string)$st->fetchColumn() === 'approved') {
            throw new \DomainException('الأمر معتمد — ما ينفعش ترجّع سطوره غير مؤكدة.');
        }
        $ids = $this->autoSourceConfirmedIds($workOrderId);
        if ($ids === []) {
            return [];
        }
        // re-review LOW 7: the state change and its audit row are one transaction (the event is also what keeps the
        // engine from confirming the lines again, autoSourceRevertedIds)
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->exec("UPDATE wo_boq_items SET verification_state = 'auto_extracted', verified_by = NULL, verified_at = NULL
                WHERE work_order_id = " . $workOrderId . " AND verification_state = 'user_reviewed' AND verified_by IS NULL AND id IN (" . implode(',', $ids) . ')');
            (new AuditLogger($this->pdo))->log($workOrderId, self::AUTO_SOURCE_REVERT_EVENT, $userId, $role, ['item_ids' => $ids, 'verification_state' => 'user_reviewed'],
                ['verification_state' => 'auto_extracted'], 'رجّع غير مؤكد: السطور اللي النظام أكّدها من مصدرها رجعت تستنى مراجعة شخص، والنظام مش هيأكدها تاني (الدفعة 29 M3)');
            if ($own) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return $ids;
    }

    /**
     * «أكّد الكل» (POST /orders/{id}/boq/verify-all): confirms the counted «auto_extracted» lines that HAVE a source_ref
     * (batch 29) — a line with no source stays pending (unverifiedBySource()['without'], «محتاج مصدر قبل التأكيد»).
     * `$realSourceOnly` (review M5, the route «أكّد N سطر بمصدر»): engine-derived lines (realSourceSql) stay pending too
     * («محسوبة من القواعد، راجعها», confirmed one by one).
     */
    public function verifyAllAutoItems(int $workOrderId, int $userId, bool $realSourceOnly = false): int
    {
        $stmt = $this->pdo->prepare("
            UPDATE wo_boq_items
            SET verification_state = 'user_reviewed',
                verified_by = :uid,
                verified_at = CURRENT_TIMESTAMP
            WHERE work_order_id = :wo_id AND verification_state = 'auto_extracted' AND " . ($realSourceOnly ? self::realSourceSql() : self::sourceRefSql()) . ($this->hasExcludedColumn() ? ' AND ' . CalculationEngine::countedSql() : '') . "
        ");
        // decision D4 (review M4): a line out of the totals (panel 13a) is never marked reviewed by «تأكيد الكل»
        $stmt->execute([':uid' => $userId, ':wo_id' => $workOrderId]);
        return $stmt->rowCount();
    }

    /**
     * Locks the order's lines on approval. Decision D4 (review H2): a line excluded from the totals (panel 13a) is not
     * part of the approved version, so it is never locked (it stays as it was, and «+» can still count it in a new version).
     */
    public function lockAllForApproval(int $workOrderId): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE wo_boq_items
            SET verification_state = 'approved_locked'
            WHERE work_order_id = :wo_id" . ($this->hasExcludedColumn() ? ' AND ' . CalculationEngine::countedSql() : '') . "
        ");
        $stmt->execute([':wo_id' => $workOrderId]);
    }

    public function unlockForNewVersion(int $workOrderId): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE wo_boq_items
            SET verification_state = 'user_reviewed'
            WHERE work_order_id = :wo_id AND verification_state = 'approved_locked'
        ");
        $stmt->execute([':wo_id' => $workOrderId]);
    }

    /**
     * Reprices all catalog-linked BOQ items on an order according to its bound contract price year (2026 vs 2021).
     * Missing prices in the target year stay NULL (Principle 4 & 7).
     * Runs in its own transaction, or inside the caller's when one is already open (e.g. migration 010) — then the
     * caller commits / rolls back.
     *
     * @param array<string, mixed> $order
     * @return array{updated:int,missing_price:int,year:int}
     */
    public function repriceForOrderContract(int $workOrderId, array $order): array
    {
        $year = CatalogRepository::detectPriceYear($order);
        $stmt = $this->pdo->prepare("
            SELECT b.id, b.item_code, b.quantity,
                   c.id AS resolved_catalog_id, c.item_code AS code_2026, c.code_2021,
                   c.contractor_price, c.consultant_price, c.price_2021, c.consultant_price_2021, c.category
            FROM wo_boq_items b
            INNER JOIN contract_items c
                ON c.id = b.contract_item_id
                OR (b.contract_item_id IS NULL AND (c.item_code = b.item_code OR c.code_2021 = b.item_code))
            WHERE b.work_order_id = :wo_id
        ");
        $stmt->execute([':wo_id' => $workOrderId]);
        $rows = $stmt->fetchAll();

        $updated = 0;
        $missing = 0;

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $upd = $this->pdo->prepare("
                UPDATE wo_boq_items
                SET contract_item_id = :ci_id,
                    item_code = :target_code,
                    contractor_unit_price = :c_p,
                    consultant_unit_price = :s_p,
                    contractor_line_total = :c_t,
                    consultant_line_total = :s_t,
                    rule_version = :rv
                WHERE id = :id AND work_order_id = :wo_id
            ");
            foreach ($rows as $r) {
                $qty = (float)$r['quantity'];
                $cPrice = CatalogRepository::resolvePriceForOrder($r, $order);
                $sPrice = CatalogRepository::resolveConsultantPriceForOrder($r, $order);
                $targetCode = (string)$r['item_code'];
                if ($year === 2021 && !empty($r['code_2021'])) {
                    $targetCode = (string)$r['code_2021'];
                } elseif ($year === 2026 && !empty($r['code_2026'])) {
                    $targetCode = (string)$r['code_2026'];
                }
                if ($cPrice === null) {
                    $missing++;
                }
                $upd->execute([
                    ':ci_id'       => (int)$r['resolved_catalog_id'],
                    ':target_code' => $targetCode,
                    ':c_p'         => $cPrice,
                    ':s_p'         => $sPrice,
                    ':c_t'         => CalculationEngine::computeLineTotal($qty, $cPrice) ?? 0.0,
                    ':s_t'         => CalculationEngine::computeLineTotal($qty, $sPrice) ?? 0.0,
                    ':rv'          => CalculationEngine::ENGINE_VERSION,
                    ':id'          => (int)$r['id'],
                    ':wo_id'       => $workOrderId,
                ]);
                $updated++;
            }
            $this->recalculateTotalsInTx($workOrderId);
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return ['updated' => $updated, 'missing_price' => $missing, 'year' => $year];
    }

    /**
     * Step 1.11 (USER_INPUT_AUDIT #12) — automatic repricing after a catalog change, made safe (review of 06bc5e0):
     *  - only the ROWS of the changed catalog item(s) (linked by contract_item_id, or unlinked rows carrying its 2026
     *    code) — never the order's other rows;
     *  - only open orders (not approved, not deleted, BOQ scope) whose price list is 2026 from their contract or their
     *    stored year: the catalog form / import edits the 2026 prices only (contractor_price / consultant_price), so a
     *    2021 order (price_2021) or an order whose year is unknown is not touched;
     *  - a row is repriced only while it still carries the OLD catalog price (it was priced from the catalog). A row
     *    whose price differs (typed by hand, V-26 / D-03B fix, another source) is kept and reported as skipped;
     *  - a NULL / 0 new catalog price never overwrites a row price (an empty price cell in an import is not a price).
     * The contractor and consultant prices are judged separately with the same rule.
     * $priceYear (default 2026 = the catalog form / import): a data migration that corrects the 2021 prices (price_2021 /
     * consultant_price_2021, migration 037) passes 2021 — then only 2021 orders are taken, with the same rules; unlinked
     * rows match the change's item_code, so a 2021 change passes the 2021 code there.
     *
     * @param array<int, array{catalog_id:int, item_code:string, before:array<string, mixed>|null, after:array<string, mixed>}> $changes
     *        CatalogRepository::upsertTracked() price changes (before = catalog row before the save, NULL if new)
     * @return array<int, array<string, mixed>> work_order_id => work_orders row of every order that may be affected
     */
    public function findOpenOrdersForCatalogChanges(array $changes, int $priceYear = 2026): array
    {
        $ids = [];
        $codes = [];
        foreach ($changes as $c) {
            $ids[] = (int)$c['catalog_id'];
            $codes[] = (string)$c['item_code'];
        }
        if ($ids === []) {
            return [];
        }
        $inId = implode(',', array_fill(0, count($ids), '?'));
        $inCode = implode(',', array_fill(0, count($codes), '?'));
        $stmt = $this->pdo->prepare("
            SELECT DISTINCT wo.*
            FROM work_orders wo
            INNER JOIN wo_boq_items b ON b.work_order_id = wo.id
            WHERE wo.deleted_at IS NULL AND wo.status <> 'approved' AND " . WorkOrderRepository::boqScopeSql('wo') . "
              AND (b.contract_item_id IN ({$inId}) OR (b.contract_item_id IS NULL AND b.item_code IN ({$inCode})))
            ORDER BY wo.id
        ");
        $stmt->execute(array_merge($ids, $codes));
        $out = [];
        foreach ($stmt->fetchAll() as $order) {
            $info = CatalogRepository::priceYearInfo($order);
            if ($info['year'] === $priceYear && $info['priced']) { // ق-هـ: «عقد خارج التسعير» is never repriced
                $out[(int)$order['id']] = $order;
            }
        }
        return $out;
    }

    /**
     * Reprices one open order for catalog price changes (rules in findOpenOrdersForCatalogChanges). One transaction,
     * the order row locked FOR UPDATE and re-checked (approved / deleted in the meantime → nothing changes). The
     * optional $beforeCommit callback receives the result inside the transaction (the audit is written atomically
     * with the prices).
     *
     * @param array<int, array{catalog_id:int, item_code:string, before:array<string, mixed>|null, after:array<string, mixed>}> $changes
     * @param callable(array<string, mixed>): void|null $beforeCommit
     * @param int $priceYear the price list the changes are for (as findOpenOrdersForCatalogChanges); another year = locked
     * @return array{updated:int, skipped_manual:int, skipped_no_price:int, year:int, locked:bool, before:array<string, mixed>, after:array<string, mixed>, skipped:array<int, array<string, mixed>>}
     */
    public function repriceOrderForCatalogChanges(int $workOrderId, array $changes, ?callable $beforeCommit = null, int $priceYear = 2026): array
    {
        $res = ['updated' => 0, 'skipped_manual' => 0, 'skipped_no_price' => 0, 'year' => $priceYear, 'locked' => false,
            'before' => ['rows' => []], 'after' => ['rows' => []], 'skipped' => []];
        $byId = [];
        $byCode = [];
        foreach ($changes as $c) {
            $byId[(int)$c['catalog_id']] = $c;
            $byCode[(string)$c['item_code']] = $c;
        }
        // a 0.00 price is no price (the column default / an empty catalog cell): equal to NULL here
        $same = static function (?float $a, ?float $b): bool {
            $a = $a !== null && abs($a) >= 0.005 ? $a : null;
            $b = $b !== null && abs($b) >= 0.005 ? $b : null;
            return ($a === null && $b === null) || ($a !== null && $b !== null && abs($a - $b) < 0.005);
        };
        // the consultant unit price has 4 decimals (DECIMAL(14,4) since migration 038: 301010310 = 0.075, 801000005 = 0.128)
        $sameS = static function (?float $a, ?float $b): bool {
            $a = $a !== null && abs($a) >= 0.00005 ? $a : null;
            $b = $b !== null && abs($b) >= 0.00005 ? $b : null;
            return ($a === null && $b === null) || ($a !== null && $b !== null && abs($a - $b) < 0.00005);
        };

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $oStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1 FOR UPDATE');
            $oStmt->execute([':id' => $workOrderId]);
            $order = $oStmt->fetch();
            $info = is_array($order) ? CatalogRepository::priceYearInfo($order) : null;
            if (!is_array($order) || $order['deleted_at'] !== null || (string)$order['status'] === 'approved'
                || $info === null || $info['year'] !== $priceYear || !$info['priced']) { // ق-هـ: «عقد خارج التسعير» = no price
                $res['locked'] = true; // approved / deleted / not an order of that price year (anymore): nothing is touched
                if ($ownTx) {
                    $this->pdo->commit();
                }
                return $res;
            }
            $res['before']['contractor_total'] = (float)$order['contractor_total'];
            $res['before']['consultant_total'] = (float)$order['consultant_total'];

            $rStmt = $this->pdo->prepare('SELECT id, contract_item_id, item_code, quantity, contractor_unit_price, consultant_unit_price, contractor_line_total, consultant_line_total, verification_state FROM wo_boq_items WHERE work_order_id = :wo ORDER BY id FOR UPDATE');
            $rStmt->execute([':wo' => $workOrderId]);
            $upd = $this->pdo->prepare("
                UPDATE wo_boq_items
                SET contractor_unit_price = :c_p, consultant_unit_price = :s_p,
                    contractor_line_total = :c_t, consultant_line_total = :s_t, rule_version = :rv
                WHERE id = :id AND work_order_id = :wo
            ");
            foreach ($rStmt->fetchAll() as $r) {
                $ciId = $r['contract_item_id'] !== null ? (int)$r['contract_item_id'] : null;
                $chg = $ciId !== null ? ($byId[$ciId] ?? null) : ($byCode[(string)$r['item_code']] ?? null);
                if ($chg === null) {
                    continue; // a row of another item: never touched
                }
                if ((string)($r['verification_state'] ?? '') === 'approved_locked') {
                    // an approved (locked) line keeps its prices: reported, never repriced
                    $res['skipped'][] = ['id' => (int)$r['id'], 'item_code' => (string)$r['item_code'], 'reasons' => ['approved_locked']];
                    continue;
                }
                $oldC = $chg['before'] !== null ? CatalogRepository::resolvePriceForOrder($chg['before'], $order) : null;
                $oldS = $chg['before'] !== null ? CatalogRepository::resolveConsultantPriceForOrder($chg['before'], $order) : null;
                $newC = CatalogRepository::resolvePriceForOrder($chg['after'], $order);
                $newS = CatalogRepository::resolveConsultantPriceForOrder($chg['after'], $order);
                // a 0 consultant price is «not priced» — unless it is the official value (owner «القايمة الرسمية = صفر»)
                $oldS = $oldS !== null && ($oldS > 0 || ($chg['before'] !== null && CatalogRepository::isConsultantZeroByRule($chg['before'], $order))) ? round($oldS, 4) : null;
                $newS = $newS !== null && ($newS > 0 || CatalogRepository::isConsultantZeroByRule($chg['after'], $order)) ? round($newS, 4) : null;
                $curC = $r['contractor_unit_price'] !== null ? round((float)$r['contractor_unit_price'], 2) : null;
                $curS = $r['consultant_unit_price'] !== null ? round((float)$r['consultant_unit_price'], 4) : null;

                $setC = $curC;
                $setS = $curS;
                $why = [];
                // a price is judged only when the CATALOG changed it (an untouched consultant price is never propagated)
                if (!$same($oldC, $newC) && !$same($curC, $newC)) {
                    if ($newC === null) {
                        $why[] = 'no_new_contractor_price';
                    } elseif (!$same($curC, $oldC)) {
                        $why[] = 'manual_contractor_price';
                    } else {
                        $setC = $newC;
                    }
                }
                if (!$sameS($oldS, $newS) && !$sameS($curS, $newS)) {
                    if ($newS === null) {
                        $why[] = 'no_new_consultant_price';
                    } elseif (!$sameS($curS, $oldS)) {
                        $why[] = 'manual_consultant_price';
                    } else {
                        $setS = $newS;
                    }
                }
                if ($why !== []) {
                    $res['skipped'][] = ['id' => (int)$r['id'], 'item_code' => (string)$r['item_code'], 'reasons' => $why,
                        'row_contractor_price' => $curC, 'old_catalog_contractor_price' => $oldC, 'new_catalog_contractor_price' => $newC,
                        'row_consultant_price' => $curS, 'old_catalog_consultant_price' => $oldS, 'new_catalog_consultant_price' => $newS];
                    foreach ($why as $w) {
                        if (str_starts_with($w, 'manual_')) {
                            $res['skipped_manual']++;
                            break;
                        }
                    }
                    if (in_array('no_new_contractor_price', $why, true) || in_array('no_new_consultant_price', $why, true)) {
                        $res['skipped_no_price']++;
                    }
                }
                if ($same($setC, $curC) && $sameS($setS, $curS)) {
                    continue;
                }
                $qty = (float)$r['quantity'];
                $cT = CalculationEngine::computeLineTotal($qty, $setC) ?? 0.0;
                $sT = CalculationEngine::computeLineTotal($qty, $setS) ?? 0.0;
                $upd->execute([':c_p' => $setC, ':s_p' => $setS, ':c_t' => $cT, ':s_t' => $sT, ':rv' => CalculationEngine::ENGINE_VERSION, ':id' => (int)$r['id'], ':wo' => $workOrderId]);
                $res['before']['rows'][] = ['id' => (int)$r['id'], 'item_code' => (string)$r['item_code'],
                    'contractor_unit_price' => $curC, 'consultant_unit_price' => $curS,
                    'contractor_line_total' => (float)$r['contractor_line_total'], 'consultant_line_total' => (float)$r['consultant_line_total']];
                $res['after']['rows'][] = ['id' => (int)$r['id'], 'item_code' => (string)$r['item_code'],
                    'contractor_unit_price' => $setC, 'consultant_unit_price' => $setS,
                    'contractor_line_total' => $cT, 'consultant_line_total' => $sT];
                $res['updated']++;
            }
            if ($res['updated'] > 0) {
                $this->recalculateTotalsInTx($workOrderId);
                $tStmt = $this->pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
                $tStmt->execute([':id' => $workOrderId]);
                $t = $tStmt->fetch();
                $res['after']['contractor_total'] = (float)($t['contractor_total'] ?? 0);
                $res['after']['consultant_total'] = (float)($t['consultant_total'] ?? 0);
                $res['after']['skipped'] = $res['skipped'];
                if ($beforeCommit !== null) {
                    $beforeCommit($res);
                }
            }
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return $res;
    }

    /**
     * مطابقة بنود أمر مع كتالوج عقده: ربط البند بالمصدر وتصحيح الوصف والوحدة والكود الرسمي لسنة العقد
     * (لا تُلمس الأسعار ولا الكميات ولا بنود «مورد خارجي» غير الموجودة بالكتالوج).
     *
     * @param array<string, mixed> $order
     * @return int عدد البنود التي صُحّحت
     */
    public function reconcileWithCatalog(int $workOrderId, array $order): int
    {
        $yr = CatalogRepository::detectPriceYear($order);
        $catRepo = new CatalogRepository($this->pdo);
        $upd = $this->pdo->prepare('
            UPDATE wo_boq_items
            SET contract_item_id = :cid, item_code = :code, description = :d, unit = :u, price_source = \'contract\'
            WHERE id = :id AND work_order_id = :wo
        ');
        $fixed = 0;
        foreach ($this->listByOrder($workOrderId) as $b) {
            $cat = $catRepo->findByCodeForYear(trim((string)$b['item_code']), $yr);
            if ($cat === null) {
                continue;
            }
            $official = ($yr === 2021 && trim((string)($cat['code_2021'] ?? '')) !== '')
                ? trim((string)$cat['code_2021'])
                : trim((string)$cat['item_code']);
            if ((int)($b['contract_item_id'] ?? 0) === (int)$cat['id']
                && (string)$b['item_code'] === $official
                && trim((string)$b['description']) === trim((string)$cat['description'])
                && trim((string)$b['unit']) === trim((string)$cat['unit'])
            ) {
                continue;
            }
            $upd->execute([
                ':cid'  => (int)$cat['id'],
                ':code' => $official,
                ':d'    => (string)$cat['description'],
                ':u'    => (string)$cat['unit'],
                ':id'   => (int)$b['id'],
                ':wo'   => $workOrderId,
            ]);
            $fixed++;
        }
        return $fixed;
    }

    /**
     * Raw removal of one BOQ row WITHOUT an archive copy — private on purpose (RN-043 §3): the only caller is
     * archiveItem, after RowArchive copied the row. Totals are recalculated.
     */
    private function removeItemUnarchived(int $workOrderId, int $itemId): void
    {
        $ownTx = !$this->pdo->inTransaction(); // nested in a caller's transaction (migration 011, saveSiteAnswer)
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare('DELETE FROM wo_boq_items WHERE id = :id AND work_order_id = :work_order_id');
            $stmt->execute([
                ':id'            => $itemId,
                ':work_order_id' => $workOrderId,
            ]);
            if ($stmt->rowCount() !== 1) {
                throw new \RuntimeException("البند #{$itemId} ما اتشالش بعد أرشفته (مش موجود على الأمر): العملية اترجعت.");
            }

            $this->recalculateTotalsInTx($workOrderId);
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** source_ref prefixes SmartSuggestionEngine::applySuggestions writes (auto-staged / confirmed by a person). */
    public const SUGGESTION_SOURCE_REF_PREFIXES = ['استنتاج تلقائي من المرفقات', 'مقترح ذكي مؤكد بشرياً'];

    /**
     * Reason prefixes of the engine's own re-syncs (trench recalculation, drawing counts, quantities-sheet re-posting,
     * site-answer sync). Such an archive replaces a row, it is not a person saying «no» to the item.
     */
    public const RESYNC_ARCHIVE_PREFIXES = ['R-04', 'D-01..D-07', 'RN-008', 'نموذج حساب الكميات: إعادة ترحيل'];

    /**
     * Third review of p1 (MEDIUM 1): reason prefixes of archives that a migration / batch wrote and that are NOT a person
     * saying «no» to the item — the Phase 1 re-derive (072 «Phase 1 (D3) …» / «Phase 1 (D-16) …»: the line was replaced
     * by its re-derived quantity) and the reverts of test adds on live (018 «إضافة اختبارية على live», 024 «تجربة المالك على
     * live (2026-12-08)»: a trial undone, not a rejection). Only rejectedSuggestionCodes(…, true) skips them (the site
     * questions); the staging / suggestions list / apply refusal keep their rule unchanged (no money moves).
     */
    public const SYSTEM_ARCHIVE_PREFIXES = ['Phase 1', 'إضافة اختبارية على live', 'تجربة المالك على live'];

    /**
     * Owner rule 2026-12-08 (order 74, migrations 021 / 028): a smart-suggestion row that was archived from an order is a
     * rejection. Returns the normalized codes (upper case, leading zeros trimmed) of every archived row of this order
     * whose source_ref says it came from a smart suggestion: «إعداد المقايسة التلقائي» never stages it again, the
     * suggestions list does not offer it, and applying it as a suggestion (one or all) is refused. A person can still
     * add the item on purpose from the catalog / manual add (the record stays: removing that row again changes nothing).
     * A row archived by an engine re-sync (RESYNC_ARCHIVE_PREFIXES) does not count, whatever its source_ref.
     * $userOnly (the site questions, third review of p1 MEDIUM 1): a rejection is only a person's removal of the item —
     * a system archive (SYSTEM_ARCHIVE_PREFIXES: the Phase 1 re-derive, the reverts of test adds) does not count either.
     *
     * @return array<string, true>
     */
    public function rejectedSuggestionCodes(int $workOrderId, bool $userOnly = false): array
    {
        $tbl = $this->pdo->query("SHOW TABLES LIKE 'wo_boq_items_archive'")->fetchColumn();
        if ($tbl === false) {
            return [];
        }
        $st = $this->pdo->prepare("SELECT item_code, reason, JSON_UNQUOTE(JSON_EXTRACT(row_json, '$.source_ref')) AS sr
            FROM wo_boq_items_archive WHERE work_order_id = :wo AND item_code IS NOT NULL");
        $st->execute([':wo' => $workOrderId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sr = (string)($r['sr'] ?? '');
            foreach ($userOnly ? array_merge(self::RESYNC_ARCHIVE_PREFIXES, self::SYSTEM_ARCHIVE_PREFIXES) : self::RESYNC_ARCHIVE_PREFIXES as $p) {
                if (str_starts_with((string)($r['reason'] ?? ''), $p)) {
                    continue 2;
                }
            }
            foreach (self::SUGGESTION_SOURCE_REF_PREFIXES as $p) {
                if (str_starts_with($sr, $p)) {
                    $out[self::normCode((string)$r['item_code'])] = true;
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Batch 25 review M-1: the excluded-from-total reason of a 306010006 line that came from an import / office sheet /
     * automatic run (no evidence document): kept on the order for comparison, never billed (CalculationEngine D4).
     */
    public const MILLING_COMPARISON_ONLY = 'للمقارنة بس: 306010006 (كشط جهة أخرى) من ملف / تجهيز من غير مستند إثبات — بيتضاف يدوي بس ومعاه المستند والمقاطع';

    /** The 2021 contract code of 306010006 (catalog code_2021): on a 2021 order «306010005» is the other agency's milling. */
    public const MILLING_OTHER_AGENCY_CODE_2021 = '306010005';

    /**
     * Batch 25 (L-01) + review LOW 3: whether a line is 306010006 «كشط عن طريق مقاولي الأمانة / الهيئة الملكية / الجهات
     * الأخرى» — by its catalog row (2026 item_code), else by the code typed: 306010006 on any order, 306010005 on a 2021
     * order (its 2021 code; on a 2026 order 306010005 is the contractor's wider milling).
     */
    public static function isMillingOtherAgencyCode(?string $catalogCode, string $code, ?int $priceYear): bool
    {
        if ($catalogCode !== null && trim($catalogCode) !== '') {
            return trim($catalogCode) === TrenchCalcEngine::MILLING_OTHER_AGENCY_CODE;
        }
        $code = strtoupper(trim($code));
        return $code === TrenchCalcEngine::MILLING_OTHER_AGENCY_CODE || ($priceYear === 2021 && $code === self::MILLING_OTHER_AGENCY_CODE_2021);
    }

    /** Batch 25: the refusal of a 306010006 line without its evidence document / segments. */
    public const MILLING_EVIDENCE_REFUSAL = 'البند 306010006 (كشط وإعادة السفلتة عن طريق مقاولي الأمانة أو الهيئة الملكية أو الجهات الأخرى) ما بيتضافش غير يدوي ومعاه مستند مرفوع على الأمر يثبت إن الجهة دي هي اللي نفّذت الكشط، والمقاطع (صفوف الحفر) اللي كشطتها — المحرك ما بيطلعهوش أبداً. ارفع المستند واختاره واكتب أرقام المقاطع.';

    /**
     * Batch 25 (L-01): checks the evidence of a manual 306010006 line — an active document of the order and at least one
     * trench row of the order — and returns its source_ref (TrenchCalcEngine::millingOtherAgencyRef). Refused otherwise.
     *
     * @param mixed $evidence ['doc_id' => int, 'row_ids' => list<int>|string]
     */
    private function millingEvidenceRef(int $workOrderId, mixed $evidence): string
    {
        $docId = is_array($evidence) ? (int)($evidence['doc_id'] ?? 0) : 0;
        $raw = is_array($evidence) ? ($evidence['row_ids'] ?? []) : [];
        $ids = array_values(array_unique(array_filter(array_map('intval', is_array($raw) ? $raw : (preg_split('/[^0-9]+/', (string)$raw) ?: [])), static fn(int $i): bool => $i > 0)));
        if ($docId <= 0 || $ids === []) {
            throw new \InvalidArgumentException(self::MILLING_EVIDENCE_REFUSAL);
        }
        $doc = $this->pdo->prepare('SELECT COUNT(*) FROM wo_documents WHERE id = :d AND work_order_id = :wo AND deleted_at IS NULL');
        $doc->execute([':d' => $docId, ':wo' => $workOrderId]);
        $in = implode(',', $ids);
        $rows = $this->pdo->prepare("SELECT COUNT(*) FROM wo_trench_rows WHERE work_order_id = :wo AND id IN ({$in})");
        $rows->execute([':wo' => $workOrderId]);
        if ((int)$doc->fetchColumn() !== 1 || (int)$rows->fetchColumn() !== count($ids)) {
            throw new \InvalidArgumentException(self::MILLING_EVIDENCE_REFUSAL . ' (المستند #' . $docId . ' أو مقطع من ' . $in . ' مش على الأمر ده)');
        }
        $ref = TrenchCalcEngine::millingOtherAgencyRef($docId, $ids);
        if (mb_strlen($ref) > 180) { // wo_boq_items.source_ref VARCHAR(180): a clear refusal, never a database error
            throw new \InvalidArgumentException('أرقام المقاطع كتير على سطر 306010006 واحد (' . count($ids) . ' مقطع) — قسّم الكشط على أكتر من سطر، كل سطر بمقاطعه.');
        }
        return $ref;
    }

    /** Upper case, leading zeros trimmed — the code form rejectedSuggestionCodes keys by. */
    public static function normCode(string $code): string
    {
        return ltrim(strtoupper(trim($code)), '0');
    }

    /**
     * RN-008 / RN-043 §3: the ONLY way to remove a BOQ row — it is first copied in full into wo_boq_items_archive
     * (RowArchive), then removed (totals recalculated). No archive table → RuntimeException, nothing removed.
     * Returns the archived row, or null when it no longer exists on that order.
     *
     * @return array<string, mixed>|null
     */
    public function archiveItem(int $workOrderId, int $itemId, string $reason, ?int $userId = null, ?string $migration = null): ?array
    {
        $archiver = new RowArchive($this->pdo);
        $archiver->requireReady('wo_boq_items');
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $row = $archiver->archive('wo_boq_items', $itemId, $workOrderId, $reason, $userId, $migration);
            if ($row !== null) {
                $this->removeItemUnarchived($workOrderId, $itemId);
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
     * RN-043 §3: bulk removal (re-sync of 'ocr' / 'calc_excel' rows, the engine rows replaced by calculateAndSyncBoq) —
     * every row goes through archiveItem (archive copy first), then ONE summary audit event `data.row_archived` with the
     * archived ids, count and reason. One transaction (or the caller's). `$userId` = the user who triggered it when known
     * (archived_by + audit actor), else null. `$migration` set = a system run: no archiver, and no event here (the
     * migration logs its own). Returns the archived rows (full rows as they were).
     *
     * @param list<int> $itemIds
     * @return list<array<string, mixed>>
     */
    public function archiveItems(int $workOrderId, array $itemIds, string $reason, ?int $userId = null, ?string $migration = null): array
    {
        if ($itemIds === []) {
            return [];
        }
        (new RowArchive($this->pdo))->requireReady('wo_boq_items');
        $userId = $migration === null && $userId !== null && $userId > 0 ? $userId : null;
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $archived = [];
            foreach ($itemIds as $itemId) {
                $row = $this->archiveItem($workOrderId, (int)$itemId, $reason, $userId, $migration);
                if ($row !== null) {
                    $archived[] = $row;
                }
            }
            if ($archived !== [] && $migration === null) {
                $role = 'system';
                if ($userId !== null) {
                    $roleStmt = $this->pdo->prepare('SELECT role FROM users WHERE id = :id');
                    $roleStmt->execute([':id' => $userId]);
                    $role = (string)($roleStmt->fetchColumn() ?: 'system');
                }
                $ids = array_map(static fn(array $r): int => (int)$r['id'], $archived);
                $rows = array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'item_code' => (string)$r['item_code'], 'quantity' => (float)$r['quantity'],
                    'source' => (string)$r['source'], 'verification_state' => (string)($r['verification_state'] ?? '')], $archived);
                (new AuditLogger($this->pdo))->log($workOrderId, 'data.row_archived', $userId, $role,
                    ['table' => 'wo_boq_items', 'rows' => $rows],
                    ['table' => 'wo_boq_items', 'archived_to' => 'wo_boq_items_archive', 'original_ids' => $ids, 'count' => count($ids)],
                    $reason);
            }
            if ($ownTx) {
                $this->pdo->commit();
            }
            return $archived;
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * RN-043 §3: replaces a set of BOQ rows (bulk re-sync of 'ocr' / 'calc_excel' rows) atomically — the old rows are
     * archived (archiveItems: archive copy + one data.row_archived event), `$addNew` adds the new rows and returns their
     * ids. One transaction (or the caller's, through a savepoint). When the new set is exactly the old one
     * (sameRowSet: code, quantity, prices, note) everything is rolled back to the savepoint: 0 rows changed, 0 events.
     *
     * @param list<int> $oldIds
     * @param callable(): list<int> $addNew
     * @return array{archived:list<array<string, mixed>>, added_ids:list<int>, unchanged:bool}
     */
    public function replaceRows(int $workOrderId, array $oldIds, callable $addNew, string $reason, ?int $userId = null): array
    {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->exec('SAVEPOINT boq_replace_rows');
            $fetch = function (array $ids) use ($workOrderId): array {
                if ($ids === []) {
                    return [];
                }
                $st = $this->pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id');
                $st->execute(array_merge([$workOrderId], array_map('intval', $ids)));
                return $st->fetchAll(PDO::FETCH_ASSOC);
            };
            $old = $fetch($oldIds);
            $archived = $this->archiveItems($workOrderId, array_map(static fn(array $r): int => (int)$r['id'], $old), $reason, $userId);
            $addedIds = array_map('intval', $addNew());
            $unchanged = $old !== [] && self::sameRowSet($old, $fetch($addedIds));
            if ($unchanged) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT boq_replace_rows');
                $archived = [];
                $addedIds = [];
            }
            $this->pdo->exec('RELEASE SAVEPOINT boq_replace_rows');
            if ($ownTx) {
                $this->pdo->commit();
            }
            return ['archived' => $archived, 'added_ids' => $addedIds, 'unchanged' => $unchanged];
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * L6 (RN-043 §3 review): true when two sets of wo_boq_items rows are the same (code, quantity, contractor /
     * consultant price and note, as a multiset) — a re-sync that would replace one by the other changes nothing.
     *
     * @param list<array<string, mixed>> $old
     * @param list<array<string, mixed>> $new
     */
    public static function sameRowSet(array $old, array $new): bool
    {
        $key = static function (array $r): string {
            $p = static fn($v): string => $v === null || $v === '' ? 'null' : number_format(round((float)$v, 2), 2, '.', '');
            return implode('|', [(string)($r['item_code'] ?? ''), number_format(round((float)($r['quantity'] ?? 0), 3), 3, '.', ''),
                $p($r['contractor_unit_price'] ?? null), $p($r['consultant_unit_price'] ?? null), trim((string)($r['notes'] ?? ''))]);
        };
        $a = array_map($key, $old);
        $b = array_map($key, $new);
        sort($a);
        sort($b);
        return $a === $b;
    }

    /**
     * Re-links a BOQ row to a resolved catalog item (code / description / unit for the order's contract year) and
     * optionally re-assigns its source_ref / source. Quantity and prices go through updateItem. Returns true when it changed.
     */
    public function relinkItem(int $workOrderId, int $itemId, ?int $catalogId, string $itemCode, string $description, string $unit, ?string $sourceRef = null, ?string $source = null): bool
    {
        $stmt = $this->pdo->prepare("
            UPDATE wo_boq_items
            SET contract_item_id = :cid, item_code = :code, description = :d, unit = :u,
                price_source = IF(:cid2 IS NULL, price_source, 'contract'),
                source_ref = COALESCE(:sref, source_ref),
                source = COALESCE(:src, source)
            WHERE id = :id AND work_order_id = :wo
        ");
        $stmt->execute([
            ':cid'  => $catalogId,
            ':cid2' => $catalogId,
            ':code' => $itemCode,
            ':d'    => $description,
            ':u'    => $unit,
            ':sref' => $sourceRef,
            ':src'  => $source,
            ':id'   => $itemId,
            ':wo'   => $workOrderId,
        ]);
        return $stmt->rowCount() > 0;
    }

    /** Appends a system marker to a row's notes once (migrations: the trace of a system change, like migration 005). */
    public function appendNote(int $workOrderId, int $itemId, string $marker): void
    {
        $this->pdo->prepare("
            UPDATE wo_boq_items SET notes = LEFT(CONCAT(COALESCE(notes, ''), :m), 500)
            WHERE id = :id AND work_order_id = :wo AND (notes IS NULL OR LOCATE(:m2, notes) = 0)
        ")->execute([':m' => $marker, ':m2' => trim($marker), ':id' => $itemId, ':wo' => $workOrderId]);
    }

    public function recalculateTotals(int $workOrderId): void
    {
        $this->recalculateTotalsInTx($workOrderId);
    }

    private function recalculateTotalsInTx(int $workOrderId): void
    {
        $oStmt = $this->pdo->prepare('SELECT contract_no FROM work_orders WHERE id = :id LIMIT 1');
        $oStmt->execute([':id' => $workOrderId]);
        $noConsultant = !CatalogRepository::hasConsultant(['contract_no' => (string)($oStmt->fetchColumn() ?: '')]);
        if ($noConsultant) {
            // no consultant before the 2021 unified contract (owner 2026-12-09): 0 on every line (an approved_locked
            // line is never written; it does not count either), so the consultant total is 0
            $this->pdo->prepare("UPDATE wo_boq_items SET consultant_unit_price = 0, consultant_line_total = 0
                WHERE work_order_id = :wo AND (verification_state IS NULL OR verification_state <> 'approved_locked') AND (consultant_unit_price <> 0 OR consultant_line_total <> 0)")
                ->execute([':wo' => $workOrderId]);
        }
        $rows = $this->rowsForTotals($workOrderId);
        if ($noConsultant) {
            foreach ($rows as &$r) {
                if (($r['verification_state'] ?? '') !== 'approved_locked') {
                    $r['consultant_unit_price'] = 0.0;
                }
            }
            unset($r);
        }
        $summary = CalculationEngine::summarizeBoq($rows);

        $upd = $this->pdo->prepare("
            UPDATE work_orders
            SET contractor_total = :contractor_total,
                consultant_total = :consultant_total,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id
        ");
        $upd->execute([
            ':contractor_total' => $summary['contractor_subtotal'],
            ':consultant_total' => $summary['consultant_subtotal'],
            ':id'               => $workOrderId,
        ]);
    }
}
