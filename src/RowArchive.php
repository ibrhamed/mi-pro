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
 * Schema: migration 011 (`schemaPlan()`); the archive tables are not in database/schema.sql (migrations own them).
 */
final class RowArchive
{
    /** Source table => archive table (whitelist: only these tables can be archived). */
    public const TABLES = [
        'wo_boq_items'   => 'wo_boq_items_archive',
        'wo_trench_rows' => 'wo_trench_rows_archive',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * DDL creating the archive tables that do not exist yet. `$temporary` = session-only tables (CREATE TEMPORARY TABLE
     * does not auto-commit in MySQL), so a --dry-run can archive inside its rolled-back transaction and leave no table.
     *
     * @return list<string>
     */
    public static function schemaPlan(PDO $pdo, bool $temporary = false): array
    {
        $common = 'original_id INT UNSIGNED NOT NULL,
            work_order_id INT UNSIGNED NOT NULL,%s
            row_json LONGTEXT NOT NULL,
            reason VARCHAR(500) NOT NULL,
            migration VARCHAR(20) NULL,
            archived_by INT UNSIGNED NULL,
            archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP';
        $extra = [
            'wo_boq_items_archive'   => "\n            item_code VARCHAR(40) NULL,\n            quantity DECIMAL(14,3) NULL,",
            'wo_trench_rows_archive' => "\n            length_m DECIMAL(12,2) NULL,",
        ];
        $ddl = [];
        foreach (self::TABLES as $archive) {
            if (self::tableReady($pdo, $archive)) {
                continue;
            }
            $ddl[] = 'CREATE ' . ($temporary ? 'TEMPORARY ' : '') . "TABLE IF NOT EXISTS {$archive} (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            " . sprintf($common, $extra[$archive]) . ",
            KEY idx_{$archive}_order (work_order_id),
            KEY idx_{$archive}_original (original_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        }
        return $ddl;
    }

    /** True when the archive table of `$sourceTable` can be written (real or session-temporary table). */
    public function isReady(string $sourceTable): bool
    {
        return isset(self::TABLES[$sourceTable]) && self::tableReady($this->pdo, self::TABLES[$sourceTable]);
    }

    /**
     * RN-043 §3: a row is never removed without its archive copy. Throws (Arabic message, nothing removed) when the
     * archive table of `$sourceTable` is not there yet (before migration 011) — there is no raw-delete fallback.
     */
    public function requireReady(string $sourceTable): void
    {
        if (!$this->isReady($sourceTable)) {
            $archive = self::TABLES[$sourceTable] ?? $sourceTable . '_archive';
            throw new RuntimeException("جدول الأرشيف {$archive} مش موجود (طبّق migration 011 الأول): الصف ما اتمسحش، لأن المسح من غير أرشفة ممنوع.");
        }
    }

    /**
     * Copies one row (full row as JSON + key columns) into its archive table. Does NOT remove the source row: the
     * caller removes it through its own repository (BoqRepository::archiveItem / TrenchCalcEngine::archiveTrenchRow,
     * the only callers of the private raw removal) in the same transaction.
     * Returns the archived source row, or null when the row does not exist on that order (already removed).
     *
     * @return array<string, mixed>|null
     */
    public function archive(string $sourceTable, int $rowId, int $workOrderId, string $reason, ?int $userId = null, ?string $migration = null): ?array
    {
        $archive = self::TABLES[$sourceTable] ?? null;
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
        if ($sourceTable === 'wo_boq_items') {
            $cols['item_code'] = $row['item_code'];
            $cols['quantity'] = $row['quantity'];
        } else {
            $cols['length_m'] = $row['length_m'];
            // migration 015: the imported segment's stable key is a column of the archive too (queryable, indexed), so
            // an importer can tell a segment the USER archived from one it archived itself (review 6530b48 MEDIUM 1)
            if (array_key_exists('ext_key', $row) && $this->archiveHasColumn($archive, 'ext_key')) {
                $cols['ext_key'] = $row['ext_key'];
            }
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
        $archive = self::TABLES[$sourceTable] ?? null;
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
        $archive = self::TABLES[$sourceTable] ?? null;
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
            if (!in_array($archiveTable, self::TABLES, true) || preg_match('/^[a-z_]+$/', $column) !== 1) {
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
