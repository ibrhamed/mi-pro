<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use RuntimeException;

/**
 * Archive-before-remove for work-order rows (CLAUDE.md: «البيانات القديمة الغلط تتأرشف وما تتمسحش»; RN-007 / RN-008).
 * Every removed BOQ or trench row is first copied in full (row_json) into its archive table with the reason,
 * the migration that removed it (NULL when removed by the app) and who / when. The archive never has a foreign key
 * to work_orders, so it outlives the order.
 *
 * Schema: migration 011 (`schemaPlan()`: BOQ + trench rows) and migration 017 (`schemaPlan(…, MANUAL_INPUT_TABLES)`:
 * the materials + quantity-calc rows — review of track-ui M12, batch 2); the archive tables are not in
 * database/schema.sql (migrations own them).
 */
final class RowArchive
{
    /** Source table => archive table (whitelist: only these tables can be archived) — migration 011. */
    public const TABLES = [
        'wo_boq_items'   => 'wo_boq_items_archive',
        'wo_trench_rows' => 'wo_trench_rows_archive',
    ];

    /**
     * Migration 017 (review of track-ui M12, batch 2): the materials table (SAP disbursement / hand-entered) and the
     * quantity-calc rows are archived before a row is removed from the UI too (no raw DELETE from a route). Kept apart
     * from TABLES so migrations 011 / 013 (which create / require the first two) are unchanged.
     */
    public const MANUAL_INPUT_TABLES = [
        'wo_materials'     => 'wo_materials_archive',
        'wo_qty_calc_rows' => 'wo_qty_calc_rows_archive',
    ];

    /** Migration 024: a site-question answer taken back is archived like any other work-order row. */
    public const ANSWER_TABLES = [
        'wo_site_answers' => 'wo_site_answers_archive',
    ];

    /** b21 (migration 076): a joint box «مربع اللحام» (wo_trench_boxes, migration 074) removed from the frame is archived. */
    public const BOX_TABLES = [
        'wo_trench_boxes' => 'wo_trench_boxes_archive',
    ];

    /**
     * Batch 24 (migration 079): an OCR reading replaced by a new reading of the same document (OcrService) is archived
     * first — the old row (engine, text, items) is never lost. Used by 079 for wo_ocr_results #179 (read by pdftotext only).
     */
    public const OCR_TABLES = [
        'wo_ocr_results' => 'wo_ocr_results_archive',
    ];

    /** Key columns copied out of the row into each archive table (queryable): archive table => column => DDL type. */
    private const KEY_COLUMNS = [
        'wo_trench_boxes_archive'  => ['box_type' => 'VARCHAR(4) NULL', 'source_ref' => 'VARCHAR(500) NULL'],
        'wo_boq_items_archive'     => ['item_code' => 'VARCHAR(40) NULL', 'quantity' => 'DECIMAL(14,3) NULL'],
        'wo_trench_rows_archive'   => ['length_m' => 'DECIMAL(12,2) NULL'],
        'wo_materials_archive'     => ['material_code' => 'VARCHAR(60) NULL', 'net_qty' => 'DECIMAL(14,3) NULL'],
        'wo_qty_calc_rows_archive' => ['item_code' => 'VARCHAR(40) NULL', 'calc_qty' => 'DECIMAL(14,3) NULL'],
        'wo_site_answers_archive'  => ['question_key' => 'VARCHAR(60) NULL', 'quantity' => 'DECIMAL(14,3) NULL'],
        'wo_ocr_results_archive'   => ['document_id' => 'INT UNSIGNED NULL', 'engine' => 'VARCHAR(60) NULL'],
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Archive table of `$sourceTable` (TABLES or MANUAL_INPUT_TABLES), or null when it has none (whitelist). */
    public static function archiveTableOf(string $sourceTable): ?string
    {
        return self::TABLES[$sourceTable] ?? self::MANUAL_INPUT_TABLES[$sourceTable] ?? self::ANSWER_TABLES[$sourceTable] ?? self::BOX_TABLES[$sourceTable] ?? self::OCR_TABLES[$sourceTable] ?? null;
    }

    /**
     * DDL creating the archive tables that do not exist yet. `$temporary` = session-only tables (CREATE TEMPORARY TABLE
     * does not auto-commit in MySQL), so a --dry-run can archive inside its rolled-back transaction and leave no table.
     * `$tables` = the source => archive map to plan (default TABLES = migration 011; migration 017 passes
     * MANUAL_INPUT_TABLES).
     *
     * @param array<string, string>|null $tables
     * @return list<string>
     */
    public static function schemaPlan(PDO $pdo, bool $temporary = false, ?array $tables = null): array
    {
        $common = 'original_id INT UNSIGNED NOT NULL,
            work_order_id INT UNSIGNED NOT NULL,%s
            row_json LONGTEXT NOT NULL,
            reason VARCHAR(500) NOT NULL,
            migration VARCHAR(20) NULL,
            archived_by INT UNSIGNED NULL,
            archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP';
        $ddl = [];
        foreach ($tables ?? self::TABLES as $source => $archive) {
            if (self::archiveTableOf((string)$source) !== $archive || !isset(self::KEY_COLUMNS[$archive])) {
                throw new RuntimeException("RowArchive: {$source} => {$archive} is not a known archive table.");
            }
            if (self::tableReady($pdo, $archive)) {
                continue;
            }
            $extra = '';
            foreach (self::KEY_COLUMNS[$archive] as $col => $type) {
                $extra .= "\n            {$col} {$type},";
            }
            $ddl[] = 'CREATE ' . ($temporary ? 'TEMPORARY ' : '') . "TABLE IF NOT EXISTS {$archive} (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            " . sprintf($common, $extra) . ",
            KEY idx_{$archive}_order (work_order_id),
            KEY idx_{$archive}_original (original_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        }
        return $ddl;
    }

    /** True when the archive table of `$sourceTable` can be written (real or session-temporary table). */
    public function isReady(string $sourceTable): bool
    {
        $archive = self::archiveTableOf($sourceTable);
        return $archive !== null && self::tableReady($this->pdo, $archive);
    }

    /**
     * RN-043 §3: a row is never removed without its archive copy. Throws (Arabic message, nothing removed) when the
     * archive table of `$sourceTable` is not there yet (before migration 011 / 017) — there is no raw-delete fallback.
     */
    public function requireReady(string $sourceTable): void
    {
        if (!$this->isReady($sourceTable)) {
            $archive = self::archiveTableOf($sourceTable) ?? $sourceTable . '_archive';
            $migration = isset(self::MANUAL_INPUT_TABLES[$sourceTable]) ? '017' : (isset(self::BOX_TABLES[$sourceTable]) ? '076' : (isset(self::OCR_TABLES[$sourceTable]) ? '079' : '011'));
            throw new RuntimeException("جدول الأرشيف {$archive} مش موجود (طبّق migration {$migration} الأول): الصف ما اتمسحش، لأن المسح من غير أرشفة ممنوع.");
        }
    }

    /**
     * Copies one row (full row as JSON + key columns) into its archive table. Does NOT remove the source row: the
     * caller removes it through its own repository (BoqRepository::archiveItem / TrenchCalcEngine::archiveTrenchRow /
     * ExcelParserService::archiveMaterial / archiveQtyRow, the only callers of the private raw removals) in the same
     * transaction. Returns the archived source row, or null when the row does not exist on that order (already removed).
     *
     * @return array<string, mixed>|null
     */
    public function archive(string $sourceTable, int $rowId, int $workOrderId, string $reason, ?int $userId = null, ?string $migration = null): ?array
    {
        $archive = self::archiveTableOf($sourceTable);
        if ($archive === null) {
            throw new RuntimeException("RowArchive: table {$sourceTable} has no archive table.");
        }
        // inside a transaction the source row is locked (FOR UPDATE): two concurrent removals of the same row cannot both
        // archive it — the second one waits, then finds no row (null) and removes nothing
        $lock = $this->pdo->inTransaction() ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare("SELECT * FROM {$sourceTable} WHERE id = :id AND work_order_id = :wo LIMIT 1{$lock}");
        $stmt->execute([':id' => $rowId, ':wo' => $workOrderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false) {
            throw new RuntimeException("RowArchive: row {$sourceTable}#{$rowId} could not be encoded.");
        }
        $cols = ['original_id' => $rowId, 'work_order_id' => $workOrderId];
        foreach (array_keys(self::KEY_COLUMNS[$archive]) as $keyCol) {
            $cols[$keyCol] = $row[$keyCol] ?? null;
        }
        if ($sourceTable === 'wo_trench_rows') {
            // migration 015: the imported segment's stable key is a column of the archive too (queryable, indexed), so
            // an importer can tell a segment the USER archived from one it archived itself (review 6530b48 MEDIUM 1)
            if (array_key_exists('ext_key', $row) && $this->archiveHasColumn($archive, 'ext_key')) {
                $cols['ext_key'] = $row['ext_key'];
            }
        }
        // migration 029: the UDS planned quantity of an archived material is queryable too
        if ($sourceTable === 'wo_materials' && array_key_exists('planned_qty', $row) && $this->archiveHasColumn($archive, 'planned_qty')) {
            $cols['planned_qty'] = $row['planned_qty'];
        }
        $cols += [
            'row_json'    => $json,
            'reason'      => Helpers::strSub(trim($reason), 0, 500),
            'migration'   => $migration,
            'archived_by' => $userId,
        ];
        $ins = $this->pdo->prepare("INSERT INTO {$archive} (" . implode(', ', array_keys($cols)) . ') VALUES (:' . implode(', :', array_keys($cols)) . ')');
        $ins->execute(array_combine(array_map(static fn($k) => ':' . $k, array_keys($cols)), array_values($cols)));
        return $row;
    }

    /** Whether `$originalId` of `$sourceTable` already sits in its archive (used for idempotent re-runs). */
    public function isArchived(string $sourceTable, int $originalId, int $workOrderId): bool
    {
        $archive = self::archiveTableOf($sourceTable);
        if ($archive === null || !self::tableReady($this->pdo, $archive)) {
            return false;
        }
        $stmt = $this->pdo->prepare("SELECT 1 FROM {$archive} WHERE original_id = :id AND work_order_id = :wo LIMIT 1");
        $stmt->execute([':id' => $originalId, ':wo' => $workOrderId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Who / what archived `$originalId` last (archived_by, migration, reason), or null when it is not in the archive.
     * archived_by set + migration NULL = removed by a user (UI); migration set = a system run (migration / import).
     *
     * @return array{archived_by:?int, migration:?string, reason:string}|null
     */
    public function lastArchive(string $sourceTable, int $originalId, int $workOrderId): ?array
    {
        $archive = self::archiveTableOf($sourceTable);
        if ($archive === null || !self::tableReady($this->pdo, $archive)) {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT archived_by, migration, reason FROM {$archive} WHERE original_id = :id AND work_order_id = :wo ORDER BY id DESC LIMIT 1");
        $stmt->execute([':id' => $originalId, ':wo' => $workOrderId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($r)) {
            return null;
        }
        return [
            'archived_by' => $r['archived_by'] !== null ? (int)$r['archived_by'] : null,
            'migration'   => $r['migration'] !== null ? (string)$r['migration'] : null,
            'reason'      => (string)$r['reason'],
        ];
    }

    /** @var array<string, bool> archive table + column => present (per instance) */
    private array $columnCache = [];

    /** Whether the archive table has the column (e.g. wo_trench_rows_archive.ext_key, migration 015). */
    public function archiveHasColumn(string $archiveTable, string $column): bool
    {
        $key = $archiveTable . '.' . $column;
        if (!isset($this->columnCache[$key])) {
            if (!isset(self::KEY_COLUMNS[$archiveTable]) || preg_match('/^[a-z_]+$/', $column) !== 1) {
                return false;
            }
            try {
                $this->pdo->query("SELECT {$column} FROM {$archiveTable} LIMIT 0");
                $this->columnCache[$key] = true;
            } catch (\PDOException) {
                $this->columnCache[$key] = false;
            }
        }
        return $this->columnCache[$key];
    }

    private static function tableReady(PDO $pdo, string $table): bool
    {
        try {
            $pdo->query("SELECT 1 FROM {$table} LIMIT 0");
            return true;
        } catch (\PDOException) {
            return false;
        }
    }
}
