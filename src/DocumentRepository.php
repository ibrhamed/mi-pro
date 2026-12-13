<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use RuntimeException;

final class DocumentRepository
{
    public const MAX_FILE_SIZE = 20 * 1024 * 1024; // 20 MB

    /** @var array<string, string> */
    public const DOC_TYPES = [
        'sketch'         => 'الكروكي (Sketch PDF / صورة)',
        'sap_excel'      => 'صرفية SAP (Excel / CSV)',
        'qty_calc_excel' => 'نموذج حساب الكميات (Excel / CSV)',
        'materials_list' => 'قائمة المواد',
        'other'          => 'مستند آخر',
        // batch 30 (migration 087): the kinds of a section of a bundle PDF (scripts/page_kinds.py, IntakeService::splitBundle)
        'warehouse'      => 'بيان المستودع',
        'lab_cert'       => 'شهادة مختبر',
        'permit'         => 'تصريح',
        'photos'         => 'صور الموقع',
        'form155'        => 'نموذج 155',
        'checklist'      => 'قائمة فحص / تدقيق',
    ];

    /** Batch 30: the kinds a section of a split bundle can have (the «حدّد النوع» select), in display order. */
    public const SECTION_KINDS = ['sketch', 'materials_list', 'warehouse', 'lab_cert', 'permit', 'photos', 'form155', 'checklist', 'other'];

    /**
     * Batch 30: the section kinds a reader reads (OcrService::listByOrder feeds them): the sketch, the material list (UDS),
     * the warehouse statement and the lab certificate. A section of any other kind is kept, never read.
     */
    public const READER_KINDS = ['sketch', 'materials_list', 'warehouse', 'lab_cert'];

    /** Batch 30: a section below this sorter confidence is «غير محدد» (doc_type other) until the employee picks its kind. */
    public const KIND_ACCEPT = 0.70;
    /** kind_why of a kind the employee picked (kind_confidence 1.00). */
    public const KIND_BY_EMPLOYEE = 'اختيار الموظف';
    /** kind_why of a lone PDF the system moved from «الكروكي» to «شهادة مختبر» (IntakeService::checkLabCertificate). */
    public const KIND_AUTO_LAB = 'تحويل تلقائي من الكروكي: الملف شهادة مختبر';
    /** kind_why of a PDF left as «الكروكي» although the page sorter reads it as a lab certificate (a warning only). */
    public const KIND_LOOKS_LAB = 'شكله شهادة مختبر';
    public const KIND_FORM_LABEL = 'نموذج / استمارة';
    public const KIND_UNSET_LABEL = 'غير محدد — حدّد النوع';

    /** Short Arabic names of the section kinds (documents tab, «حدّد النوع» select) — no codes. */
    public const SECTION_KIND_LABELS = [
        'sketch' => 'الكروكي', 'materials_list' => 'قائمة المواد', 'warehouse' => 'بيان المستودع', 'lab_cert' => 'شهادة مختبر',
        'permit' => 'تصريح', 'photos' => 'صور الموقع', 'form155' => 'نموذج 155', 'checklist' => 'قائمة فحص / تدقيق',
        'other' => 'نموذج / استمارة / مستند آخر',
    ];

    /** @var array<string, array<int, string>> */
    private const ALLOWED_EXTENSIONS = [
        'pdf'  => ['application/pdf', 'application/octet-stream'],
        'png'  => ['image/png'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'webp' => ['image/webp'],
        'xlsx' => [
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/zip',
            'application/octet-stream',
        ],
        'csv'  => ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'],
        // As-Built drawing exported from AutoCAD (owner decision 2026-12-09, «الاعتماد» upload slot): stored, never parsed
        'dxf'  => ['text/plain', 'application/dxf', 'image/vnd.dxf', 'image/x-dxf', 'application/octet-stream'],
    ];

    /**
     * Types shown inline in the same-origin preview (UI_UX_AUDIT B1). The MIME comes from the extension, so a PDF
     * stored as application/octet-stream still renders instead of downloading (X-Content-Type-Options: nosniff).
     *
     * @var array<string, string>
     */
    private const PREVIEW_MIME = [
        'pdf'  => 'application/pdf',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
    ];

    private readonly string $storageBase;

    /** MIME for an inline preview of this file name, or NULL when the type is never shown inline (download only). */
    public static function previewMime(string $fileName): ?string
    {
        return self::PREVIEW_MIME[strtolower(pathinfo($fileName, PATHINFO_EXTENSION))] ?? null;
    }

    public function __construct(private readonly PDO $pdo, string $rootDir)
    {
        // MIPRO_UPLOADS_DIR (same name scripts/scheduled_backup.php reads) moves the files elsewhere: the test runner
        // points it at its own folder so test uploads never land among the real attachments.
        $override = trim((string)getenv('MIPRO_UPLOADS_DIR'));
        $this->storageBase = $override !== ''
            ? rtrim($override, '\\/')
            : rtrim($rootDir, '\\/') . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listByOrder(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT d.*, u.name AS uploader_name
            FROM wo_documents d
            LEFT JOIN users u ON u.id = d.uploaded_by
            WHERE d.work_order_id = :work_order_id AND d.deleted_at IS NULL
            ORDER BY d.created_at DESC, d.id DESC
        ");
        $stmt->execute([':work_order_id' => $workOrderId]);
        $docs = $stmt->fetchAll();

        // the mark PackageMaterialList::hasSketch reads (a «الكروكي» that is the office material list only)
        return in_array('sketch', array_column($docs, 'doc_type'), true)
            ? PackageMaterialList::markOfficeListOnly($docs, (new OcrService($this->pdo))->listByOrder($workOrderId))
            : $docs;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $workOrderId, int $docId): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT * FROM wo_documents
            WHERE id = :id AND work_order_id = :work_order_id AND deleted_at IS NULL
            LIMIT 1
        ");
        $stmt->execute([
            ':id'            => $docId,
            ':work_order_id' => $workOrderId,
        ]);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    /** Folder of an order's files (uploads and what the system derives from them, e.g. drawing reader results). */
    public function orderDir(int $workOrderId): string
    {
        return $this->storageBase . DIRECTORY_SEPARATOR . 'wo_' . $workOrderId;
    }

    public function getFilePath(array $doc): string
    {
        return $this->storageBase
            . DIRECTORY_SEPARATOR . 'wo_' . (int)$doc['work_order_id']
            . DIRECTORY_SEPARATOR . basename((string)$doc['stored_name']);
    }

    /** @var array<string, ?string> path|size|mtime => SHA-256 (one hash per file per request) */
    private static array $hashCache = [];

    /** SHA-256 of the stored file's content, or NULL when the file is not on disk / not readable. */
    public function contentHash(array $doc): ?string
    {
        $path = $this->getFilePath($doc);
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $key = $path . '|' . (int)@filesize($path) . '|' . (int)@filemtime($path);
        if (!array_key_exists($key, self::$hashCache)) {
            $h = @hash_file('sha256', $path);
            self::$hashCache[$key] = is_string($h) ? $h : null;
        }
        return self::$hashCache[$key];
    }

    /**
     * RN-044 / RN-045 (D-13): copies of exactly the same file (same SHA-256 of the content) are one document. Display-time
     * grouping only — nothing is deleted or changed: the first copy uploaded (lowest id) stays, the other copies are hidden.
     * Each kept document gets `content_sha256` (NULL when the file could not be read — such a file is never grouped).
     *
     * @param array<int, array<string, mixed>> $docs
     * @return array{documents: list<array<string, mixed>>, hidden: list<array{name:string, sha256:string, count:int, kept_id:int, hidden_ids:list<int>}>}
     */
    public function withoutIdenticalCopies(array $docs): array
    {
        $keptByHash = [];
        foreach ($docs as $d) {
            $h = $this->contentHash($d);
            if ($h !== null && (!isset($keptByHash[$h]) || (int)$d['id'] < $keptByHash[$h])) {
                $keptByHash[$h] = (int)$d['id'];
            }
        }
        $visible = [];
        $hidden = [];
        foreach ($docs as $d) {
            $h = $this->contentHash($d);
            if ($h !== null && $keptByHash[$h] !== (int)$d['id']) {
                $hidden[$h] ??= ['name' => '', 'sha256' => $h, 'count' => 0, 'kept_id' => $keptByHash[$h], 'hidden_ids' => []];
                $hidden[$h]['count']++;
                $hidden[$h]['hidden_ids'][] = (int)$d['id'];
                continue;
            }
            $d['content_sha256'] = $h;
            $visible[] = $d;
        }
        foreach ($visible as $v) {
            if ($v['content_sha256'] !== null && isset($hidden[$v['content_sha256']])) {
                $hidden[$v['content_sha256']]['name'] = (string)$v['original_name'];
            }
        }
        return ['documents' => $visible, 'hidden' => array_values($hidden)];
    }

    /**
     * The display line for each hidden group: «أخفيت نسخة مكررة من <الاسم> (نفس الـ hash) — <عدد>».
     *
     * @param list<array{name:string, count:int}> $hidden from withoutIdenticalCopies()
     * @return list<string>
     */
    public static function hiddenCopyLines(array $hidden): array
    {
        return array_map(
            static fn(array $h): string => 'أخفيت نسخة مكررة من ' . $h['name'] . ' (نفس الـ hash) — ' . (int)$h['count'],
            $hidden
        );
    }

    /**
     * Handles an uploaded $_FILES entry safely and stores it under storage/uploads/wo_{id}/.
     *
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    public function storeUpload(int $workOrderId, string $docType, array $file, int $userId): array
    {
        if (!array_key_exists($docType, self::DOC_TYPES)) {
            $docType = 'other';
        }

        $uploadErr = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadErr !== UPLOAD_ERR_OK) {
            throw new RuntimeException('فشل رفع الملف. تأكد من اختيار ملف صالح وعدم تجاوز الحجم المسموح.');
        }

        $tmpName = (string)($file['tmp_name'] ?? '');
        $origName = basename((string)($file['name'] ?? 'document'));
        $size = (int)($file['size'] ?? 0);

        if ($size <= 0 || $size > self::MAX_FILE_SIZE) {
            throw new RuntimeException('حجم الملف غير صالح (الحد الأقصى 20 ميجابايت).');
        }

        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!isset(self::ALLOWED_EXTENSIONS[$ext])) {
            throw new RuntimeException('امتداد الملف غير مسموح. الامتدادات المسموحة: PDF, PNG, JPG, WEBP, XLSX, CSV, DXF.');
        }

        $detectedMime = 'application/octet-stream';
        if (function_exists('finfo_open') && is_file($tmpName)) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $mime = finfo_file($finfo, $tmpName);
                finfo_close($finfo);
                if (is_string($mime) && $mime !== '') {
                    $detectedMime = $mime;
                }
            }
        }

        // Verify MIME aligns with extension allowlist
        if (!in_array($detectedMime, self::ALLOWED_EXTENSIONS[$ext], true)) {
            // Allow generic zip/xml for xlsx and text/* for csv
            $okFallback = ($ext === 'csv' && str_starts_with($detectedMime, 'text/'))
                || ($ext === 'xlsx' && str_contains($detectedMime, 'zip'));
            if (!$okFallback) {
                throw new RuntimeException('محتوى الملف لا يطابق امتداده (' . $detectedMime . ').');
            }
        }

        [$storedName, $targetPath] = $this->newStoredPath($workOrderId, $ext);

        $moved = is_uploaded_file($tmpName)
            ? move_uploaded_file($tmpName, $targetPath)
            : copy($tmpName, $targetPath);

        if (!$moved) {
            throw new RuntimeException('تعذر حفظ الملف المرفوع على القرص.');
        }

        $docId = $this->insertDocument($workOrderId, [
            'doc_type'      => $docType,
            'original_name' => Helpers::strSub($origName, 0, 255),
            'stored_name'   => $storedName,
            'mime_type'     => Helpers::strSub($detectedMime, 0, 120),
            'file_size'     => $size,
            'parse_status'  => 'pending',
            'uploaded_by'   => $userId,
        ]);
        // An attachment means BOQ work has started: a header-only OLAP row (migration 010) joins the BOQ queues.
        (new WorkOrderRepository($this->pdo))->activateHeaderOnly($workOrderId);
        return $this->findById($workOrderId, $docId) ?? [];
    }

    /**
     * Batch 30: stores a file the SYSTEM made from an order's document (a section cut out of a bundle PDF by
     * scripts/page_kinds.py) as a document of the order, the same way as an upload (same folder, same stored-name scheme,
     * same row) — never through $_FILES. $cols may set parse_status, parse_summary, page_range, action_required and the
     * section columns of migration 087 (parent_doc_id, page_from, page_to, kind_confidence, kind_why).
     *
     * @param array<string, mixed> $cols
     * @return array<string, mixed> the new document row
     */
    public function storeDerivedFile(int $workOrderId, string $docType, string $sourcePath, string $originalName, int $userId, array $cols = []): array
    {
        if (!array_key_exists($docType, self::DOC_TYPES)) {
            $docType = 'other';
        }
        $size = is_file($sourcePath) ? (int)filesize($sourcePath) : 0;
        if ($size <= 0) {
            throw new RuntimeException('الملف المشتق مش موجود أو فاضي.');
        }
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!isset(self::ALLOWED_EXTENSIONS[$ext])) {
            throw new RuntimeException('امتداد الملف المشتق غير مسموح.');
        }
        [$storedName, $targetPath] = $this->newStoredPath($workOrderId, $ext);
        if (!copy($sourcePath, $targetPath)) {
            throw new RuntimeException('تعذر حفظ الملف المشتق على القرص.');
        }
        $allowed = ['parse_status', 'parse_summary', 'page_range', 'action_required', 'parent_doc_id', 'page_from', 'page_to', 'kind_confidence', 'kind_why'];
        try {
            $docId = $this->insertDocument($workOrderId, array_merge([
                'doc_type'      => $docType,
                'original_name' => Helpers::strSub(basename($originalName), 0, 255),
                'stored_name'   => $storedName,
                'mime_type'     => (string)(self::PREVIEW_MIME[$ext] ?? 'application/octet-stream'),
                'file_size'     => $size,
                'parse_status'  => 'pending',
                'uploaded_by'   => $userId,
            ], array_intersect_key($cols, array_flip($allowed)))); // $cols win (parse_status …)
        } catch (\Throwable $e) {
            @unlink($targetPath); // review L1: no row = no copy left behind
            throw $e;
        }
        return $this->findById($workOrderId, $docId) ?? [];
    }

    /** A new stored name in the order's folder (created when missing): [stored_name, full path]. */
    private function newStoredPath(int $workOrderId, string $ext): array
    {
        $orderDir = $this->orderDir($workOrderId);
        if (!is_dir($orderDir) && !mkdir($orderDir, 0755, true) && !is_dir($orderDir)) {
            throw new RuntimeException('تعذر إنشاء مجلد تخزين المستندات.');
        }
        $storedName = date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        return [$storedName, $orderDir . DIRECTORY_SEPARATOR . $storedName];
    }

    /** @param array<string, mixed> $cols column => value (names are this class's own, never user input) */
    private function insertDocument(int $workOrderId, array $cols): int
    {
        $cols = ['work_order_id' => $workOrderId] + $cols;
        $names = array_keys($cols);
        $this->pdo->prepare('INSERT INTO wo_documents (' . implode(', ', $names) . ') VALUES (:' . implode(', :', $names) . ')')
            ->execute(array_combine(array_map(static fn(string $n): string => ':' . $n, $names), array_values($cols)));
        return (int)$this->pdo->lastInsertId();
    }

    /** @var array<string, bool> connection => migration 087 columns present */
    private static array $splitReady = [];

    /**
     * Batch 30: wo_documents has the section columns of migration 087 (parent_doc_id …). Before that migration nothing is
     * split and every reader keeps today's query.
     */
    public static function splitReady(PDO $pdo): bool
    {
        $k = spl_object_hash($pdo);
        return self::$splitReady[$k] ??= (bool)$pdo->query("SHOW COLUMNS FROM wo_documents LIKE 'parent_doc_id'")->fetch();
    }

    /**
     * The order has an active whole document the lone-certificate check touched (kind_why set: converted, questioned, or
     * re-typed by a person afterwards) — its lab numbers are never written without a person.
     */
    public static function hasCertificateLikeDocument(PDO $pdo, int $workOrderId): bool
    {
        if ($workOrderId <= 0 || !self::splitReady($pdo)) {
            return false;
        }
        $st = $pdo->prepare('SELECT 1 FROM wo_documents WHERE work_order_id = :wo AND deleted_at IS NULL AND parent_doc_id IS NULL AND kind_why IS NOT NULL LIMIT 1');
        $st->execute([':wo' => $workOrderId]);
        return $st->fetchColumn() !== false;
    }

    /** Batch 30: a section of a bundle whose kind is not decided (sorter below KIND_ACCEPT, not picked by the employee). */
    public static function kindUnset(array $doc): bool
    {
        return ($doc['parent_doc_id'] ?? null) !== null && ($doc['kind_confidence'] ?? null) !== null
            && (float)$doc['kind_confidence'] < self::KIND_ACCEPT;
    }

    /** Batch 30: the doc_type the sorter suggested for an undecided section (kind_why «… · اقتراح: <doc_type>»), or null. */
    public static function suggestedKind(array $doc): ?string
    {
        return preg_match('/اقتراح: ([a-z0-9_]+)/', (string)($doc['kind_why'] ?? ''), $m) === 1 && in_array($m[1], self::SECTION_KINDS, true) ? $m[1] : null;
    }

    /** Batch 30: the Arabic kind name of a section (child) document — never a code. */
    public static function sectionKindLabel(array $doc): string
    {
        if (self::kindUnset($doc)) {
            return self::KIND_UNSET_LABEL;
        }
        $type = (string)($doc['doc_type'] ?? 'other');
        if ($type === 'other') {
            return (string)($doc['kind_why'] ?? '') === self::KIND_BY_EMPLOYEE ? self::DOC_TYPES['other'] : self::KIND_FORM_LABEL;
        }
        return self::SECTION_KIND_LABELS[$type] ?? self::docTypeLabel($type);
    }

    public function updateParseStatus(int $docId, string $status, string $summary): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE wo_documents
            SET parse_status = :status,
                parse_summary = :summary
            WHERE id = :id
        ");
        $stmt->execute([
            ':status'  => $status,
            ':summary' => $summary,
            ':id'      => $docId,
        ]);
    }

    /**
     * Soft-deletes a document (Spec §8 & V-34): keeps file & row archived while excluding it from active counts.
     */
    public function delete(int $workOrderId, int $docId, ?int $actorId = null, string $reason = '', string $actorRole = 'system'): void
    {
        $doc = $this->findById($workOrderId, $docId);
        if ($doc === null) {
            return;
        }
        // review L5: the document and the sections of a split bundle go together (one transaction, or the caller's)
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->softDelete($workOrderId, $docId, $doc, $actorId, $reason, $actorRole);
            if ($own) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $doc */
    private function softDelete(int $workOrderId, int $docId, array $doc, ?int $actorId, string $reason, string $actorRole): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE wo_documents
            SET deleted_at = NOW(),
                deleted_by = :uid,
                delete_reason = :reason
            WHERE id = :id AND work_order_id = :work_order_id AND deleted_at IS NULL
        ");
        $stmt->execute([
            ':uid'           => $actorId,
            ':reason'        => $reason !== '' ? Helpers::strSub($reason, 0, 500) : 'حذف ناعم من تبويب المستندات',
            ':id'            => $docId,
            ':work_order_id' => $workOrderId,
        ]);
        // batch 30: the sections of a split bundle go with it (soft delete too, same actor, the bundle named in the reason),
        // one audit row per section (the route writes the bundle's own document.soft_deleted)
        if (self::splitReady($this->pdo)) {
            $kids = $this->pdo->prepare('SELECT * FROM wo_documents WHERE parent_doc_id = :id AND work_order_id = :wo AND deleted_at IS NULL ORDER BY id');
            $kids->execute([':id' => $docId, ':wo' => $workOrderId]);
            $kidReason = Helpers::strSub('قسم من الملف «' . (string)$doc['original_name'] . '» اللي اتحذف: ' . ($reason !== '' ? $reason : 'حذف ناعم من تبويب المستندات'), 0, 500);
            $del = $this->pdo->prepare('UPDATE wo_documents SET deleted_at = NOW(), deleted_by = :uid, delete_reason = :reason WHERE id = :id AND deleted_at IS NULL');
            $audit = new AuditLogger($this->pdo);
            foreach ($kids->fetchAll(PDO::FETCH_ASSOC) as $kid) {
                $del->execute([':uid' => $actorId, ':reason' => $kidReason, ':id' => (int)$kid['id']]);
                $audit->log($workOrderId, 'document.soft_deleted', $actorId, $actorRole, $kid, ['deleted_at' => date('Y-m-d H:i:s'), 'with_parent' => $docId], $kidReason);
            }
        }
    }

    public static function docTypeLabel(string $type): string
    {
        return self::DOC_TYPES[$type] ?? 'مستند';
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }
}
