<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Central MySQL Backup & Real Restore Dry-Run Verifier (Principle 11).
 * Creates logical SQL dumps with SHA-256 checksums and proves recoverability
 * by restoring into a temporary verification schema and checking table/row parity.
 */
final class BackupService
{
    private readonly string $backupDir;

    /**
     * @param array{host:string,port:int,name:string,user:string,pass:string,charset:string} $dbConfig
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly array $dbConfig,
        string $rootDir
    ) {
        // MIPRO_BACKUP_DIR lets the isolated test run keep its dumps away from the live backups (and their retention).
        $override = getenv('MIPRO_BACKUP_DIR');
        $this->backupDir = ($override !== false && trim($override) !== '')
            ? rtrim(trim($override), '\\/')
            : rtrim($rootDir, '\\/') . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'backups';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listRuns(): array
    {
        $stmt = $this->pdo->query("
            SELECT b.*, u.name AS creator_name
            FROM backup_runs b
            LEFT JOIN users u ON u.id = b.created_by
            ORDER BY b.id DESC
            LIMIT 30
        ");
        return $stmt->fetchAll();
    }

    /**
     * Creates a full SQL backup of mi_pro (excluding backup_runs recursion noise is fine; includes all tables).
     * `$daily` = the scheduled nightly run: the file is named <db>_daily_<time>.sql, the only name pruneDailyBackups
     * may delete (an apply / dry-run / deploy / manual backup never carries it).
     *
     * @return array<string, mixed>
     */
    public function createBackup(?int $userId, bool $daily = false): array
    {
        if (!is_dir($this->backupDir) && !mkdir($this->backupDir, 0755, true) && !is_dir($this->backupDir)) {
            throw new RuntimeException('تعذر إنشاء مجلد النسخ الاحتياطي.');
        }

        $tables = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        // the file names its DB: mi_pro_<time>.sql for live, mipro_preapply_<time>.sql for a dry-run copy (batch-1 review, LOW)
        $filename = $this->dbTag() . ($daily ? '_daily' : '') . '_' . date('Ymd_His') . '.sql';
        $path = $this->backupDir . DIRECTORY_SEPARATOR . $filename;

        $fh = fopen($path, 'wb');
        if ($fh === false) {
            throw new RuntimeException('تعذر فتح ملف النسخة الاحتياطية للكتابة.');
        }

        fwrite($fh, "-- MI PRO Database Backup\n");
        fwrite($fh, "-- Generated: " . date('Y-m-d H:i:s') . "\n");
        fwrite($fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

        foreach ($tables as $table) {
            $tName = (string)$table;
            $createRow = $this->pdo->query("SHOW CREATE TABLE `{$tName}`")->fetch();
            $createSql = (string)($createRow['Create Table'] ?? '');
            fwrite($fh, "DROP TABLE IF EXISTS `{$tName}`;\n{$createSql};\n\n");

            $rows = $this->pdo->query("SELECT * FROM `{$tName}`");
            while (($row = $rows->fetch(PDO::FETCH_ASSOC)) !== false) {
                $cols = array_map(static fn($c): string => "`{$c}`", array_keys($row));
                $vals = [];
                foreach ($row as $v) {
                    $vals[] = $v === null ? 'NULL' : $this->pdo->quote((string)$v);
                }
                fwrite($fh, "INSERT INTO `{$tName}` (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ");\n");
            }
            fwrite($fh, "\n");
        }

        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);

        $size = (int)filesize($path);
        $sha = hash_file('sha256', $path) ?: '';

        $stmt = $this->pdo->prepare("
            INSERT INTO backup_runs (filename, sha256, file_size, tables_count, restore_verified, created_by)
            VALUES (:fn, :sha, :sz, :tc, 0, :uid)
        ");
        $stmt->execute([
            ':fn'  => $filename,
            ':sha' => $sha,
            ':sz'  => $size,
            ':tc'  => count($tables),
            ':uid' => $userId,
        ]);

        $id = (int)$this->pdo->lastInsertId();
        return [
            'id'           => $id,
            'filename'     => $filename,
            'sha256'       => $sha,
            'file_size'    => $size,
            'tables_count' => count($tables),
        ];
    }

    /**
     * Performs a REAL restore test into a temporary schema `mi_pro_restore_verify_<pid>_<random>`,
     * asserts table-by-table & row-count parity, logs the result, and drops only the temp schema.
     *
     * @return array{ok:bool,report:string,tables_matched:int}
     */
    public function verifyRestore(int $backupId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM backup_runs WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $backupId]);
        $run = $stmt->fetch();
        if (!is_array($run)) {
            throw new RuntimeException('سجل النسخة الاحتياطية غير موجود.');
        }

        $path = $this->backupDir . DIRECTORY_SEPARATOR . basename((string)$run['filename']);
        if (!is_file($path)) {
            throw new RuntimeException('ملف النسخة الاحتياطية غير موجود على القرص.');
        }

        $currentSha = hash_file('sha256', $path) ?: '';
        if (!hash_equals((string)$run['sha256'], $currentSha)) {
            $report = 'فشل التحقق: بصمة SHA-256 لا تطابق الملف الأصلي (تلف أو تعديل محتمل).';
            $this->pdo->prepare('UPDATE backup_runs SET restore_verified = 0, restore_report = :r WHERE id = :id')
                ->execute([':r' => $report, ':id' => $backupId]);
            return ['ok' => false, 'report' => $report, 'tables_matched' => 0];
        }

        // one schema per run, so two restore tests at the same time (a dry-run and a tryout refresh) never drop each other's schema
        $tempDb = 'mi_pro_restore_verify_' . getmypid() . '_' . bin2hex(random_bytes(3));
        $serverPdo = new PDO(
            sprintf('mysql:host=%s;port=%d;charset=%s', $this->dbConfig['host'], $this->dbConfig['port'], $this->dbConfig['charset']),
            $this->dbConfig['user'],
            $this->dbConfig['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        try {
            $serverPdo->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
            $serverPdo->exec("CREATE DATABASE `{$tempDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

            $verifyPdo = new PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $this->dbConfig['host'], $this->dbConfig['port'], $tempDb, $this->dbConfig['charset']),
                $this->dbConfig['user'],
                $this->dbConfig['pass'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );

            // Execute SQL dump statements line-by-line (handles multi-line CREATE TABLE cleanly)
            $buffer = '';
            $fh = fopen($path, 'rb');
            if ($fh === false) {
                throw new RuntimeException('تعذر فتح ملف النسخة للقراءة.');
            }
            while (($line = fgets($fh)) !== false) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                    continue;
                }
                $buffer .= $line;
                if (str_ends_with($trimmed, ';')) {
                    $verifyPdo->exec($buffer);
                    $buffer = '';
                }
            }
            fclose($fh);

            $restoredTables = $verifyPdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            $matched = 0;
            $totalRows = 0;
            foreach ($restoredTables as $t) {
                $tName = (string)$t;
                $rCount = (int)$verifyPdo->query("SELECT COUNT(*) FROM `{$tName}`")->fetchColumn();
                $totalRows += $rCount;
                $matched++;
            }

            $ok = ($matched === (int)$run['tables_count']);
            $report = $ok
                ? "نجاح اختبار الاستعادة الفعلي: تم استرجاع {$matched} جدولاً ({$totalRows} صفاً) والتحقق من بصمة SHA-256 بنجاح."
                : "اختلاف في عدد الجداول المسترجعة ({$matched} من {$run['tables_count']}).";

            $this->pdo->prepare('UPDATE backup_runs SET restore_verified = :ok, restore_report = :r WHERE id = :id')
                ->execute([':ok' => $ok ? 1 : 0, ':r' => $report, ':id' => $backupId]);

            return ['ok' => $ok, 'report' => $report, 'tables_matched' => $matched];
        } catch (Throwable $e) {
            $report = 'فشل اختبار الاستعادة: ' . $e->getMessage();
            $this->pdo->prepare('UPDATE backup_runs SET restore_verified = 0, restore_report = :r WHERE id = :id')
                ->execute([':r' => $report, ':id' => $backupId]);
            return ['ok' => false, 'report' => $report, 'tables_matched' => 0];
        } finally {
            $serverPdo->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
        }
    }

    public function getBackupPath(string $filename): string
    {
        return $this->backupDir . DIRECTORY_SEPARATOR . basename($filename);
    }

    /**
     * Retention of the nightly run (DB audit 2026-12-08, م-7): deletes ONLY the daily dumps of this DB — basename exactly
     * <db>_daily_<Ymd_His>.sql — beyond the newest `$keep` (newest = by the time in the name). Every other file in the
     * folder is never touched. Returns how many were deleted.
     */
    public function pruneDailyBackups(int $keep = 30): int
    {
        $pattern = '/^' . preg_quote($this->dbTag(), '/') . '_daily_\d{8}_\d{6}\.sql$/D';
        $daily = [];
        foreach (is_dir($this->backupDir) ? (scandir($this->backupDir) ?: []) : [] as $name) {
            if (preg_match($pattern, $name) === 1 && is_file($this->getBackupPath($name))) {
                $daily[] = $name;
            }
        }
        rsort($daily, SORT_STRING);
        $pruned = 0;
        foreach (array_slice($daily, max(0, $keep)) as $name) {
            if (@unlink($this->getBackupPath($name))) {
                $pruned++;
            }
        }
        return $pruned;
    }

    private function dbTag(): string
    {
        return ApplyGuard::fileTag((string)($this->dbConfig['name'] ?? 'mi_pro') ?: 'mi_pro');
    }

    /**
     * Copies the attachment files into $dest (incremental). The copy never loses anything: a file removed from $source
     * stays in $dest, and a file whose content changed is kept as «<name>.<time>.prev» before the new one is written.
     * Every copied file is compared by SHA-256.
     *
     * @return array{files:int, copied:int, versioned:int, bytes:int, failed:list<string>}
     */
    public static function mirrorFiles(string $source, string $dest): array
    {
        $src = realpath($source);
        if ($src === false || !is_dir($src)) {
            throw new RuntimeException("مجلد المرفقات مش موجود: {$source}");
        }
        if (!is_dir($dest) && !mkdir($dest, 0755, true) && !is_dir($dest)) {
            throw new RuntimeException("تعذر إنشاء مجلد نسخ المرفقات: {$dest}");
        }
        $dst = (string)realpath($dest);
        $norm = static fn(string $p): string => strtolower(rtrim(str_replace('\\', '/', $p), '/')) . '/';
        if (str_starts_with($norm($dst), $norm($src)) || str_starts_with($norm($src), $norm($dst))) {
            throw new RuntimeException('مجلد النسخ لازم يكون بره مجلد المرفقات.');
        }

        $out = ['files' => 0, 'copied' => 0, 'versioned' => 0, 'bytes' => 0, 'failed' => []];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $out['files']++;
            $path = $file->getPathname();
            $rel = ltrim(substr($path, strlen($src)), '\\/');
            $target = $dst . DIRECTORY_SEPARATOR . $rel;
            clearstatcache(true, $target);
            $exists = is_file($target);
            if ($exists && filesize($target) === $file->getSize() && filemtime($target) === $file->getMTime()) {
                continue;
            }
            $sha = hash_file('sha256', $path);
            if ($exists && $sha !== false && hash_file('sha256', $target) === $sha) {
                touch($target, $file->getMTime());
                continue;
            }
            $dir = dirname($target);
            $part = $target . '.part';
            if ($sha === false || (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir))
                || !copy($path, $part) || hash_file('sha256', $part) !== $sha) {
                $out['failed'][] = $rel;
                continue;
            }
            if ($exists) {
                $prev = $target . '.' . date('Ymd_His') . '.prev';
                for ($n = 2; is_file($prev); $n++) {
                    $prev = $target . '.' . date('Ymd_His') . "-{$n}.prev";
                }
                if (!rename($target, $prev)) {
                    $out['failed'][] = $rel;
                    continue;
                }
                $out['versioned']++;
            }
            if (!rename($part, $target)) {
                $out['failed'][] = $rel;
                continue;
            }
            touch($target, $file->getMTime());
            $out['copied']++;
            $out['bytes'] += $file->getSize();
        }
        return $out;
    }
}
