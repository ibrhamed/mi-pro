<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use RuntimeException;

/**
 * One guard for the command-line tools that write data outside a migration (scripts/import_horus_review.php,
 * scripts/recalc_all.php — RN-041 §6, RN-050, review of 6530b48 MEDIUM 5):
 *  - --apply runs freely only on a test DB (mipro_test*, compared after strtolower + trim: MySQL on Windows takes MI_PRO
 *    as mi_pro); any other DB — the live mi_pro included — needs --confirm=APPLY-MI_PRO (exact text). An environment
 *    variable never lifts this.
 *  - before --apply on such a DB: BackupService createBackup + verifyRestore (a real restore into the verify schema);
 *    a failed backup or restore test refuses the run before anything is written. A batch runner that has just taken and
 *    verified the backup of the same DB may pass that file (its backup_runs row must say restore_verified = 1 with the
 *    same SHA-256, and be at most REUSE_MAX_AGE_MINUTES old — review of the batch-1 gate M5; the reuse is audited
 *    «backup.reused_before_apply») instead of a second dump.
 */
final class ApplyGuard
{
    public const LIVE_DB = 'mi_pro';

    public const CONFIRM = 'APPLY-MI_PRO';

    /** Review of the batch-1 gate (M5): a backup passed with --backup-verified is reused only when at most this old. */
    public const REUSE_MAX_AGE_MINUTES = 30;

    /** A test database (mipro_test*) — the only kind --apply may write without the confirmation. */
    public static function isTestDb(string $db): bool
    {
        return str_starts_with(strtolower(trim($db)), 'mipro_test');
    }

    /** Refusal message (English, as the tools print it) or null when the run may go on. Nothing is read or connected. */
    public static function refusal(string $db, bool $apply, string $confirm): ?string
    {
        if (!$apply || self::isTestDb($db) || $confirm === self::CONFIRM) {
            return null;
        }
        $lc = strtolower(trim($db));
        return 'REFUSED: --apply on ' . ($lc === self::LIVE_DB ? 'the live DB ' . self::LIVE_DB : "DB {$db} (not a mipro_test* DB)")
            . ' needs --confirm=' . self::CONFIRM . ' (exact text). Nothing changed.';
    }

    /** Whether --apply on this DB must be preceded by a verified backup. */
    public static function needsBackup(string $db, bool $apply): bool
    {
        return $apply && !self::isTestDb($db);
    }

    /**
     * Verified backup of the connected DB before an apply: BackupService createBackup + verifyRestore, logged in
     * audit_events («backup.before_apply»). `$reuseFile` = a backup file of the SAME DB the caller has just verified
     * (backup_runs row: same file name and SHA-256, restore_verified = 1) — then no second dump is taken.
     * Throws RuntimeException (Arabic) when the backup or its restore test fails, or the file to reuse is not verified.
     *
     * @param array{host:string,port:int,name:string,user:string,pass:string,charset:string} $dbConfig
     * @return array{file:string, sha256:string, reused:bool, report:string}
     */
    public static function backupBeforeApply(PDO $pdo, array $dbConfig, string $rootDir, string $purpose, ?string $reuseFile = null): array
    {
        $adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 0) ?: null;
        if ($reuseFile !== null && trim($reuseFile) !== '') {
            if (!is_file($reuseFile)) {
                throw new RuntimeException("النسخة الاحتياطية المطلوب إعادة استخدامها مش موجودة: {$reuseFile}");
            }
            $sha = (string)hash_file('sha256', $reuseFile);
            $stmt = $pdo->prepare('SELECT id, restore_report, created_at, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_s FROM backup_runs WHERE filename = :fn AND sha256 = :sha AND restore_verified = 1 ORDER BY id DESC LIMIT 1');
            $stmt->execute([':fn' => basename($reuseFile), ':sha' => $sha]);
            $run = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($run)) {
                throw new RuntimeException('النسخة ' . basename($reuseFile) . ' مش متسجلة في backup_runs للقاعدة `' . $dbConfig['name'] . '` باختبار استرجاع ناجح وبنفس SHA-256 — ما اتعملش أي تغيير.');
            }
            // M5: only a fresh backup is reused (≤ REUSE_MAX_AGE_MINUTES); an older one = refused, take a new backup
            $ageMin = round((int)$run['age_s'] / 60, 1);
            if ((int)$run['age_s'] > self::REUSE_MAX_AGE_MINUTES * 60) {
                throw new RuntimeException('النسخة ' . basename($reuseFile) . ' عمرها ' . $ageMin . ' دقيقة (اتعملت ' . $run['created_at'] . ') — أكبر من '
                    . self::REUSE_MAX_AGE_MINUTES . ' دقيقة، ما ينفعش يُعاد استخدامها. خد نسخة جديدة — ما اتعملش أي تغيير.');
            }
            (new AuditLogger($pdo))->log(null, 'backup.reused_before_apply', $adminId, 'system', null,
                ['backup_id' => (int)$run['id'], 'filename' => basename($reuseFile), 'sha256' => $sha, 'age_minutes' => $ageMin, 'db' => $dbConfig['name']],
                "إعادة استخدام نسخة احتياطية متحقق منها قبل التطبيق ({$purpose}): عمرها {$ageMin} دقيقة (الحد " . self::REUSE_MAX_AGE_MINUTES . ' دقيقة)');
            return ['file' => $reuseFile, 'sha256' => $sha, 'reused' => true, 'report' => (string)$run['restore_report'] . " (عمرها {$ageMin} دقيقة)"];
        }
        $svc = new BackupService($pdo, $dbConfig, $rootDir);
        $run = $svc->createBackup($adminId);
        $path = $svc->getBackupPath((string)$run['filename']);
        $verify = $svc->verifyRestore((int)$run['id']);
        (new AuditLogger($pdo))->log(null, 'backup.before_apply', $adminId, 'system', null,
            ['backup_id' => $run['id'], 'filename' => $run['filename'], 'sha256' => $run['sha256'], 'restore_ok' => $verify['ok'], 'db' => $dbConfig['name']],
            "نسخة احتياطية قبل التطبيق ({$purpose}): " . $verify['report']);
        if (!$verify['ok']) {
            throw new RuntimeException('اختبار استرجاع النسخة الاحتياطية فشل (' . $verify['report'] . ') — ما اتعملش أي تغيير.');
        }
        return ['file' => $path, 'sha256' => (string)$run['sha256'], 'reused' => false, 'report' => (string)$verify['report']];
    }

    /**
     * The report file of a migration run: `<dir>/<prefix>_<db>_<dryrun|apply>.md`. On the live DB (mi_pro) the first
     * apply report is a record (the tests and HANDOFF cite it): a later apply run there never overwrites it and writes
     * `<prefix>_<db>_apply_rerun_<YYYYmmdd_His>.md` instead (review of batch 2). Other DBs (test clones, pre-apply
     * copies) keep one file per mode, overwritten by each run, as before.
     */
    public static function migrationReportFile(string $dir, string $prefix, string $db, bool $dryRun): string
    {
        $base = rtrim($dir, '/\\') . '/' . $prefix . '_' . preg_replace('/[^A-Za-z0-9_]+/', '_', $db) . '_' . ($dryRun ? 'dryrun' : 'apply');
        if ($dryRun || strtolower(trim($db)) !== self::LIVE_DB || !is_file($base . '.md')) {
            return $base . '.md';
        }
        $stamp = $base . '_rerun_' . date('Ymd_His');
        $file = $stamp . '.md';
        for ($n = 2; is_file($file); $n++) {
            $file = $stamp . '_' . $n . '.md';
        }
        return $file;
    }

    /** Safe file-name part of a DB name (lower-cased). */
    public static function fileTag(string $db): string
    {
        return (string)preg_replace('/[^a-z0-9_]+/', '_', strtolower(trim($db)));
    }
}
