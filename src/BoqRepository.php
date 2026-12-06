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
        $v35Err = CalculationEngine::validateQuantityMagnitude(
            $qty,
            (string)($data['item_code'] ?? ''),
            (string)($data['unit'] ?? '')
        );
        if ($v35Err !== null) {
            throw new \InvalidArgumentException($v35Err);
        }

        // البنود تُستمد تلقائياً من كتالوج عقد الأمر (الكود الصحيح لسنة العقد + الوصف والوحدة الرسميين)
        if (($data['price_source'] ?? '') !== 'external_supplier') {
            $ordStmt = $this->pdo->prepare('SELECT contract_no, price_year FROM work_orders WHERE id = :id LIMIT 1');
            $ordStmt->execute([':id' => $workOrderId]);
            $ordRow = $ordStmt->fetch();
            if (is_array($ordRow)) {
                $yr = CatalogRepository::detectPriceYear($ordRow);
                $catRow = (new CatalogRepository($this->pdo))->findByCodeForYear(trim((string)($data['item_code'] ?? '')), $yr);
                if ($catRow !== null) {
                    $data['contract_item_id'] = (int)$catRow['id'];
                    $official = ($yr === 2021 && trim((string)($catRow['code_2021'] ?? '')) !== '')
                        ? trim((string)$catRow['code_2021'])
                        : trim((string)$catRow['item_code']);
                    $data['item_code']   = $official;
                    $data['description'] = (string)$catRow['description'];
                    $data['unit']        = (string)$catRow['unit'];
                    $data['price_source'] = 'contract';
                    if (!isset($data['contractor_unit_price']) || $data['contractor_unit_price'] === null) {
                        $data['contractor_unit_price'] = CatalogRepository::resolvePriceForOrder($catRow, ['contract_no' => $ordRow['contract_no'], 'price_year' => $yr]);
                    }
                    if (!isset($data['consultant_unit_price']) || $data['consultant_unit_price'] === null) {
                        $data['consultant_unit_price'] = CatalogRepository::resolveConsultantPriceForOrder($catRow, ['contract_no' => $ordRow['contract_no'], 'price_year' => $yr]);
                    }
                }
            }
        }
        $cPrice = isset($data['contractor_unit_price']) && $data['contractor_unit_price'] !== null
            ? round((float)$data['contractor_unit_price'], 2)
            : null;
        $sPrice = isset($data['consultant_unit_price']) && $data['consultant_unit_price'] !== null
            ? round((float)$data['consultant_unit_price'], 2)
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
                    verified_by, verified_at, notes, created_by
                ) VALUES (
                    :work_order_id, :contract_item_id, :item_code, :description, :unit,
                    :quantity, :contractor_unit_price, :consultant_unit_price,
                    :contractor_line_total, :consultant_line_total,
                    :source, :price_source, :c_tier, :v_state, :r_ver, :s_ref,
                    :v_by, :v_at, :notes, :created_by
                )
            ");
            $stmt->execute([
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
            ]);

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
     */
    public function updateItem(
        int $workOrderId,
        int $itemId,
        float $quantity,
        ?float $contractorUnitPrice,
        ?float $consultantUnitPrice,
        string $notes = '',
        ?int $userId = null,
        bool $markReviewed = true
    ): void {
        $qty = round($quantity, 3);
        $v35Err = CalculationEngine::validateQuantityMagnitude($qty);
        if ($v35Err !== null) {
            throw new \InvalidArgumentException($v35Err);
        }
        $cPrice = $contractorUnitPrice !== null ? round($contractorUnitPrice, 2) : null;
        $sPrice = $consultantUnitPrice !== null ? round($consultantUnitPrice, 2) : null;
        $cTotal = CalculationEngine::computeLineTotal($qty, $cPrice) ?? 0.0;
        $sTotal = CalculationEngine::computeLineTotal($qty, $sPrice) ?? 0.0;

        $ownTx = !$this->pdo->inTransaction(); // nested in a caller's transaction (migration 011, saveSiteAnswer)
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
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
        $stmt = $this->pdo->prepare("
            UPDATE wo_boq_items
            SET verification_state = 'user_reviewed', verified_by = :vb, verified_at = :va,
                notes = LEFT(CONCAT(COALESCE(notes, ''), :marker), 500)
            WHERE id = :id AND work_order_id = :wo AND verification_state = 'auto_extracted'
        ");
        $stmt->execute([
            ':vb' => $oldRow['verified_by'] ?? null, ':va' => $oldRow['verified_at'] ?? null,
            ':marker' => " [المراجعة منقولة من الصف #{$oldRow['id']} — نفس البند والكمية والسعر]",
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

    public function verifyAllAutoItems(int $workOrderId, int $userId): int
    {
        $stmt = $this->pdo->prepare("
            UPDATE wo_boq_items
            SET verification_state = 'user_reviewed',
                verified_by = :uid,
                verified_at = CURRENT_TIMESTAMP
            WHERE work_order_id = :wo_id AND verification_state = 'auto_extracted'
        ");
        $stmt->execute([':uid' => $userId, ':wo_id' => $workOrderId]);
        return $stmt->rowCount();
    }

    public function lockAllForApproval(int $workOrderId): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE wo_boq_items
            SET verification_state = 'approved_locked'
            WHERE work_order_id = :wo_id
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
                   c.contractor_price, c.consultant_price, c.price_2021, c.consultant_price_2021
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

    public function deleteItem(int $workOrderId, int $itemId): void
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

    /**
     * RN-008: removes a BOQ row only after copying it in full into wo_boq_items_archive (RowArchive), then deleteItem
     * (totals recalculated). Returns the archived row, or null when it no longer exists on that order.
     *
     * @return array<string, mixed>|null
     */
    public function archiveItem(int $workOrderId, int $itemId, string $reason, ?int $userId = null, ?string $migration = null): ?array
    {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $row = (new RowArchive($this->pdo))->archive('wo_boq_items', $itemId, $workOrderId, $reason, $userId, $migration);
            if ($row !== null) {
                $this->deleteItem($workOrderId, $itemId);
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
        $rowsStmt = $this->pdo->prepare('SELECT quantity, contractor_unit_price, consultant_unit_price, verification_state FROM wo_boq_items WHERE work_order_id = :wo_id');
        $rowsStmt->execute([':wo_id' => $workOrderId]);
        $summary = CalculationEngine::summarizeBoq($rowsStmt->fetchAll());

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
