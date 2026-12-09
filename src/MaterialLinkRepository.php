<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * Repository for `material_item_links` (DB-1: data-driven SAP material -> BOQ item mapping).
 * Gracefully detects whether the table exists so older databases never break.
 */
final class MaterialLinkRepository
{
    /**
     * Relation of an «execution» link (migration 050): the contract item that installs / lays the material itself, taken
     * from the official SEC assembly tables — the key of the materials tab's EXEC column (execLink). It is never a
     * suggestion: findActiveLinks / linkState leave it out, so the suggestions, D-12D and the rules read the table as before.
     */
    public const RELATION_EXEC = 'تنفيذ';

    /**
     * Relations whose item is the material's own work (laying, joint, termination, installation, the code-map baseline,
     * execution) — the ones a reverse line item → material reads (reverseLinks). Accessory items shared by several
     * materials (قاعدة, تأريض, رفع مساحي, ملحق) are left out: their quantity is not the material's.
     */
    public const REVERSE_RELATIONS = ['أساسي', 'تمديد', 'وصلة', 'نهاية', 'تركيب', self::RELATION_EXEC];

    private ?bool $hasTable = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function tableExists(): bool
    {
        if ($this->hasTable !== null) {
            return $this->hasTable;
        }
        try {
            $stmt = $this->pdo->query("SHOW TABLES LIKE 'material_item_links'");
            $this->hasTable = $stmt !== false && $stmt->fetchColumn() !== false;
        } catch (\Throwable) {
            $this->hasTable = false;
        }
        return $this->hasTable;
    }

    /**
     * Find active DB links for a normalized SAP material code (leading zeros stripped)
     * matching the order's price year (exact year preferred, else 0 = all years) and WO type.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findActiveLinks(string $normMaterialCode, int $priceYear, string $woType): array
    {
        if (!$this->tableExists()) {
            return [];
        }
        $norm = ltrim(trim($normMaterialCode), '0');
        if ($norm === '') {
            return [];
        }

        $stmt = $this->pdo->prepare(<<<'SQL'
SELECT id, material_code, material_desc, price_year, relation, item_code, item_desc,
       unit, price, qty_basis, qty_multiplier, exclude_wo_types, status, source
FROM material_item_links
WHERE material_code = :mc
  AND status = 'active'
  AND item_code <> ''
  AND UPPER(item_code) <> 'NONE'
  AND relation <> :exec
  AND (price_year = :yr OR price_year = 0)
ORDER BY (price_year = :yr2) DESC, id ASC
SQL);
        $stmt->execute([':mc' => $norm, ':yr' => $priceYear, ':yr2' => $priceYear, ':exec' => self::RELATION_EXEC]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // If exact price_year rows exist, prefer them over generic price_year=0 rows for the same item_code
        $hasExactYear = false;
        foreach ($rows as $r) {
            if ((int)$r['price_year'] === $priceYear) {
                $hasExactYear = true;
                break;
            }
        }

        $out = [];
        $seenBoq = [];
        foreach ($rows as $r) {
            if ($hasExactYear && (int)$r['price_year'] === 0) {
                continue;
            }
            $exclRaw = trim((string)($r['exclude_wo_types'] ?? ''));
            if ($exclRaw !== '') {
                $exclList = array_map('trim', explode(',', $exclRaw));
                if (in_array($woType, $exclList, true)) {
                    continue;
                }
            }
            $ic = trim((string)$r['item_code']);
            if (isset($seenBoq[$ic])) {
                continue;
            }
            $seenBoq[$ic] = true;
            $out[] = $r;
        }
        return $out;
    }

    /**
     * B2 item 7 rule A (owner 2026-12-08): the table's decision for one material on an order — its non-retired rows of
     * the order's price year (or all years, 0, when the year has none) and WO type, grouped by status. `decided` = the
     * material has at least one non-retired row (the code map of SmartSuggestionEngine is a fallback only when it has
     * none). Read whatever the links switch (SmartSuggestionEngine::$useMaterialLinks) says: the switch decides whether
     * active rows drive the item codes, not whether a «conflict» / «proposed» material may be suggested as if it were
     * settled. A row whose exclude_wo_types holds the order's type does not apply at all — it is dropped BEFORE the
     * exact-year preference, so an excluded exact-year row never hides a valid all-years row (Codex review K2).
     *
     * @return array{decided:bool, active:list<array<string,mixed>>, proposed:list<array<string,mixed>>, conflict:list<array<string,mixed>>, unlinked:list<array<string,mixed>>}
     */
    public function linkState(string $normMaterialCode, int $priceYear, string $woType): array
    {
        $out = ['decided' => false, 'active' => [], 'proposed' => [], 'conflict' => [], 'unlinked' => []];
        $norm = ltrim(trim($normMaterialCode), '0');
        if ($norm === '' || !$this->tableExists()) {
            return $out;
        }
        $stmt = $this->pdo->prepare(<<<'SQL'
SELECT id, material_code, price_year, relation, item_code, item_desc, qty_multiplier, exclude_wo_types, status
FROM material_item_links
WHERE material_code = :mc AND status <> 'retired' AND relation <> :exec AND (price_year = :yr OR price_year = 0)
ORDER BY id ASC
SQL);
        $stmt->execute([':mc' => $norm, ':yr' => $priceYear, ':exec' => self::RELATION_EXEC]);
        $rows = array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], static function (array $r) use ($woType): bool {
            $excl = trim((string)($r['exclude_wo_types'] ?? ''));
            return $excl === '' || !in_array($woType, array_map('trim', explode(',', $excl)), true);
        }));
        $hasExactYear = array_filter($rows, static fn(array $r): bool => (int)$r['price_year'] === $priceYear) !== [];
        foreach ($rows as $r) {
            if ($hasExactYear && (int)$r['price_year'] === 0) {
                continue;
            }
            $st = (string)$r['status'];
            if (isset($out[$st]) && $st !== 'decided') {
                $out[$st][] = $r;
                $out['decided'] = true;
            }
        }
        return $out;
    }

    /**
     * The material's execution item (RELATION_EXEC, migration 050) for the order's price year (an exact-year row is
     * preferred over an all-years one, 0) and WO type (exclude_wo_types respected): the one active row, or null when there
     * is none or more than one (never a pick between two). Read whatever the links switch says: it is the EXEC key of the
     * materials tab (owner 2026-12-09: «كل مادة ليها بند تنفيذ في العقد الموحد»), not a suggestion.
     *
     * @return array{id:int,material_code:string,price_year:int,item_code:string,item_desc:string,qty_multiplier:float,source:string}|null
     */
    public function execLink(string $normMaterialCode, int $priceYear, string $woType): ?array
    {
        $norm = ltrim(trim($normMaterialCode), '0');
        if ($norm === '' || !$this->tableExists()) {
            return null;
        }
        $stmt = $this->pdo->prepare(<<<'SQL'
SELECT id, material_code, price_year, item_code, item_desc, qty_multiplier, exclude_wo_types, source
FROM material_item_links
WHERE material_code = :mc AND relation = :exec AND status = 'active'
  AND item_code <> '' AND UPPER(item_code) <> 'NONE'
  AND (price_year = :yr OR price_year = 0)
ORDER BY id ASC
SQL);
        $stmt->execute([':mc' => $norm, ':exec' => self::RELATION_EXEC, ':yr' => $priceYear]);
        $rows = array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], static function (array $r) use ($woType): bool {
            $excl = trim((string)($r['exclude_wo_types'] ?? ''));
            return $excl === '' || !in_array($woType, array_map('trim', explode(',', $excl)), true);
        }));
        $exact = array_values(array_filter($rows, static fn(array $r): bool => (int)$r['price_year'] === $priceYear));
        $use = $exact !== [] ? $exact : $rows;
        $items = array_unique(array_map(static fn(array $r): string => strtoupper(trim((string)$r['item_code'])), $use));
        if (count($items) !== 1) {
            return null;
        }
        $r = $use[0];
        $mult = (float)$r['qty_multiplier'];
        return ['id' => (int)$r['id'], 'material_code' => (string)$r['material_code'], 'price_year' => (int)$r['price_year'],
            'item_code' => strtoupper(trim((string)$r['item_code'])), 'item_desc' => (string)$r['item_desc'],
            'qty_multiplier' => $mult > 0 ? $mult : 1.0, 'source' => (string)$r['source']];
    }

    /**
     * ROADMAP 3.0B / RN-011 (reverse link item → material): the non-retired rows that tie a material to $itemCode as the
     * item that lays / joins / terminates / installs / executes the material itself (REVERSE_RELATIONS — not an accessory
     * item shared by several materials: base, earthing, GIS survey), for the order's price year (an exact-year row of a
     * material is preferred over its all-years row, 0) and WO type (exclude_wo_types respected). Read whatever the links
     * switch says: a reverse line is a review aid, never an item.
     *
     * @return list<array<string, mixed>> rows with material_code, relation, item_code, qty_multiplier, status, source
     */
    public function reverseLinks(string $itemCode, int $priceYear, string $woType): array
    {
        $item = strtoupper(trim($itemCode));
        if ($item === '' || !$this->tableExists()) {
            return [];
        }
        $in = implode(',', array_fill(0, count(self::REVERSE_RELATIONS), '?'));
        $stmt = $this->pdo->prepare(<<<SQL
SELECT id, material_code, material_desc, price_year, relation, item_code, item_desc, qty_multiplier, exclude_wo_types, status, source
FROM material_item_links
WHERE UPPER(item_code) = ? AND status IN ('active', 'proposed', 'conflict') AND relation IN ({$in})
  AND (price_year = ? OR price_year = 0)
ORDER BY material_code ASC, id ASC
SQL);
        $stmt->execute(array_merge([$item], self::REVERSE_RELATIONS, [$priceYear]));
        $rows = array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], static function (array $r) use ($woType): bool {
            $excl = trim((string)($r['exclude_wo_types'] ?? ''));
            return $excl === '' || !in_array($woType, array_map('trim', explode(',', $excl)), true);
        }));
        $exactMats = [];
        foreach ($rows as $r) {
            if ((int)$r['price_year'] === $priceYear) {
                $exactMats[(string)$r['material_code']] = true;
            }
        }
        return array_values(array_filter($rows, static fn(array $r): bool
            => (int)$r['price_year'] === $priceYear || !isset($exactMats[(string)$r['material_code']])));
    }

    /**
     * The material's non-retired rows of the reverse relations that point to ANOTHER item than $itemCode (same year rule):
     * a material whose link is not settled on one item is never «ready» (RN-011 «ولا تعارض»).
     *
     * @return list<array<string, mixed>>
     */
    public function otherItemsOf(string $normMaterialCode, string $itemCode, int $priceYear): array
    {
        $norm = ltrim(trim($normMaterialCode), '0');
        if ($norm === '' || !$this->tableExists()) {
            return [];
        }
        $in = implode(',', array_fill(0, count(self::REVERSE_RELATIONS), '?'));
        $stmt = $this->pdo->prepare(<<<SQL
SELECT id, item_code, status, relation FROM material_item_links
WHERE material_code = ? AND status IN ('active', 'proposed', 'conflict') AND relation IN ({$in})
  AND item_code <> '' AND UPPER(item_code) <> ? AND (price_year = ? OR price_year = 0)
ORDER BY id ASC
SQL);
        $stmt->execute(array_merge([$norm], self::REVERSE_RELATIONS, [strtoupper(trim($itemCode)), $priceYear]));
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * List all rows from `material_item_links` for the `/material-links` UI screen.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAllRows(): array
    {
        if (!$this->tableExists()) {
            return [];
        }
        $stmt = $this->pdo->query(<<<'SQL'
SELECT id, material_code, material_desc, price_year, relation, item_code, item_desc,
       unit, price, qty_basis, qty_multiplier, exclude_wo_types, status,
       orders_using, source, confirmed_by, confirmed_at
FROM material_item_links
ORDER BY material_code ASC, price_year DESC, id ASC
SQL);
        return $stmt !== false ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    }

    /**
     * Confirm a link row: sets its status to `active`, retires any other `active` link for the same
     * (material_code, price_year, relation), and records confirmed_by / confirmed_at.
     *
     * @return array<string, mixed>|null The confirmed row, or null if not found.
     */
    public function confirmLink(int $linkId, int $userId): ?array
    {
        if (!$this->tableExists()) {
            return null;
        }

        $this->pdo->beginTransaction();
        try {
            $sel = $this->pdo->prepare('SELECT * FROM material_item_links WHERE id = :id FOR UPDATE');
            $sel->execute([':id' => $linkId]);
            $row = $sel->fetch(PDO::FETCH_ASSOC);
            // a link without a contract item has nothing to confirm, and a retired one does not come back from this screen
            if (!is_array($row) || $row['status'] === 'retired' || in_array(strtoupper(trim((string)$row['item_code'])), ['', 'NONE'], true)) {
                $this->pdo->rollBack();
                return null;
            }

            // Guard: prevent two active links for the same (material_code, price_year, relation)
            $same = $this->pdo->prepare("SELECT id FROM material_item_links
                WHERE material_code = :mc AND price_year = :yr AND relation = :rel AND status = 'active' AND id <> :id FOR UPDATE");
            $same->execute([
                ':mc'  => (string)$row['material_code'],
                ':yr'  => (int)$row['price_year'],
                ':rel' => (string)$row['relation'],
                ':id'  => $linkId,
            ]);
            $retiredIds = array_map('intval', $same->fetchAll(PDO::FETCH_COLUMN));
            $retire = $this->pdo->prepare("UPDATE material_item_links SET status = 'retired' WHERE id = :id");
            foreach ($retiredIds as $rid) {
                $retire->execute([':id' => $rid]);
            }

            $upd = $this->pdo->prepare(<<<'SQL'
UPDATE material_item_links
SET status = 'active',
    confirmed_by = :uid,
    confirmed_at = NOW()
WHERE id = :id
SQL);
            $upd->execute([':uid' => $userId, ':id' => $linkId]);
            $this->pdo->commit();

            $row['status'] = 'active';
            $row['confirmed_by'] = $userId;
            $row['retired_ids'] = $retiredIds;
            return $row;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
