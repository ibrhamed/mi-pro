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
     * Copies one row (full row as JSON + key columns) into its archive table. Does NOT remove the source row: the
     * caller removes it through its own repository (e.g. BoqRepository::archiveItem → deleteItem) in the same transaction.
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
        $stmt = $this->pdo->prepare("SELECT * FROM {$sourceTable} WHERE id = :id AND work_order_id = :wo LIMIT 1");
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
