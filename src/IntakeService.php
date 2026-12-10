<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use Throwable;

/**
 * Unified File Intake, Auto-Classification, PDF Multi-Page Splitting & Extraction Dispatcher (Stage 7).
 * Single source of truth replacing duplicated upload/classification code across:
 *  - POST /orders/intake
 *  - POST /orders/{id}/documents/upload-batch
 *  - POST /orders/{id}/documents/upload
 *  - scripts/import_wo_folder.php
 */
final class IntakeService
{
    public const SUPPORTED_EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'xlsx', 'csv'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $rootDir,
        private readonly WorkOrderRepository $woRepo,
        private readonly DocumentRepository $docRepo,
        private readonly ExcelParserService $excelParser,
        private readonly OcrService $ocrService,
        private readonly BoqPreparationService $prepService
    ) {
    }

    /**
     * Single canonical file classifier (eliminates DUP-1).
     */
    public static function classifyFile(string $filename): string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $low = mb_strtolower($filename, 'UTF-8');

        if (in_array($ext, ['xlsx', 'csv'], true)) {
            if (str_contains($low, 'sap')
                || str_contains($low, 'material')
                || str_contains($low, 'uds')
                || str_contains($low, 'صرف')
                || str_contains($low, 'مواد')
                || str_contains($low, 'موازنة')) {
                return 'sap_excel';
            }
            return 'qty_calc_excel';
        }

        if (in_array($ext, ['pdf', 'png', 'jpg', 'jpeg', 'webp'], true)) {
            return 'sketch';
        }

        return 'other';
    }

    /**
     * Detects work order number & WO type from a list of filenames/folder name.
     *
     * @param array<int, string> $names
     * @return array{wo_number:?string,wo_type:?string}
     */
    public static function detectWoIdentityFromNames(array $names): array
    {
        $woNumber = null;
        $woType = null;
        foreach ($names as $raw) {
            // batch 29: never digits from inside a hex / UUID-looking token («…-eb5540260ced.jpg» gave #22696 = 5540260)
            if ($woNumber === null && preg_match('/(?<!\d)(2[0-9]{8}|[0-9]{8,10})(?!\d)/', self::withoutHexTokens($raw), $wm)) {
                $woNumber = $wm[1];
            }
            if ($woType === null) {
                $woType = self::knownTypeInName($raw);
            }
        }
        return ['wo_number' => $woNumber, 'wo_type' => $woType];
    }

    /**
     * Batch 29: a token of a file name that looks like hex / a UUID part — hex digits only (0-9 a-f), with at least one
     * letter AND one digit («eb5540260ced», «e6cc6396»). Its digits are never a work-order number.
     */
    public static function isHexLikeToken(string $token): bool
    {
        return preg_match('/^[0-9a-f]+$/i', $token) === 1 && preg_match('/[a-f]/i', $token) === 1 && preg_match('/\d/', $token) === 1;
    }

    /** Batch 29: the name with every hex / UUID-looking token (isHexLikeToken) replaced by a space. */
    public static function withoutHexTokens(string $name): string
    {
        return (string)preg_replace_callback('/[0-9A-Za-z]+/', static fn(array $m): string => self::isHexLikeToken($m[0]) ? ' ' : $m[0], $name);
    }

    /**
     * Batch 29 (#22696): the work-order numbers a file name can give, in order — a run of 7–12 digits standing alone
     * (digit boundaries) outside any hex / UUID-looking token. `pure` = the whole token is the digits (a «252068378.pdf»
     * / «BF_2026555603_402.csv» name), not a part of letters + digits.
     *
     * @return list<array{number:string, pure:bool}>
     */
    public static function woNumberCandidatesFromName(string $name): array
    {
        $out = [];
        if (preg_match_all('/[0-9A-Za-z]+/', $name, $tm) === false) {
            return [];
        }
        foreach ($tm[0] as $tok) {
            if (self::isHexLikeToken($tok)) {
                continue;
            }
            if (preg_match_all('/(?<!\d)([0-9]{7,12})(?!\d)/', $tok, $dm) > 0) {
                foreach ($dm[1] as $d) {
                    $out[] = ['number' => $d, 'pure' => $d === $tok];
                }
            }
        }
        return $out;
    }

    /**
     * Batch 29 intake guard (POST /orders/intake; review M7 + re-review LOW 5 / LOW 6): the work-order number taken from ALL
     * the uploaded file names at once (candidates: woNumberCandidatesFromName, never inside a hex / UUID token).
     *  1. the candidates that are a live order (work_orders) or an OLAP job (olap_work_orders): exactly ONE distinct known
     *     number → it; two or more DIFFERENT known numbers → NULL (ambiguous: the person types it);
     *  2. else an unknown number only as a whole name token shaped like a work order (isWoShapedNumber: 9 digits starting
     *     with 1 or 2, not a date run) and only when the names give ONE such number;
     *  3. else NULL → the «رقم أمر العمل» field (manual entry).
     *
     * @param list<string> $names
     */
    public function woNumberFromNames(array $names): ?string
    {
        $cands = [];
        foreach ($names as $name) {
            foreach (self::woNumberCandidatesFromName((string)$name) as $c) {
                $cands[] = $c;
            }
        }
        if ($cands === []) {
            return null;
        }
        $wo = $this->pdo->prepare('SELECT 1 FROM work_orders WHERE wo_number = :n AND deleted_at IS NULL LIMIT 1');
        $hasOlap = (bool)$this->pdo->query("SHOW TABLES LIKE 'olap_work_orders'")->fetchColumn();
        $olap = $hasOlap ? $this->pdo->prepare('SELECT 1 FROM olap_work_orders WHERE wo_number = :n LIMIT 1') : null;
        $known = [];
        $shaped = [];
        foreach ($cands as $c) {
            $n = (string)$c['number'];
            $wo->execute([':n' => $n]);
            $isKnown = $wo->fetchColumn() !== false;
            if (!$isKnown && $olap !== null) {
                $olap->execute([':n' => $n]);
                $isKnown = $olap->fetchColumn() !== false;
            }
            if ($isKnown) {
                $known[$n] = true;
            } elseif ($c['pure'] && self::isWoShapedNumber($n)) {
                $shaped[$n] = true;
            }
        }
        if ($known !== []) {
            return count($known) === 1 ? (string)array_key_first($known) : null;
        }
        return count($shaped) === 1 ? (string)array_key_first($shaped) : null;
    }

    /**
     * Batch 29 review M7 + re-review LOW 5: an UNKNOWN number is taken as a work order only when shaped like one — 9 digits
     * starting with 1 or 2 (olap_work_orders: 18,295 distinct 9-digit numbers and 34 with 8 digits, none longer; work_orders
     * holds 22,301 rows) and not a date run (YYYYMMDD… with 19xx / 20xx, a valid month and day). A phone (05…), a unix
     * timestamp (10 digits), 10+ digit runs and any other length are refused. A KNOWN number (an order / OLAP job) is
     * accepted whatever its shape (woNumberFromNames) — the 163 real OLAP numbers that look like dates come in that way; a
     * new date-shaped one goes to manual entry.
     */
    public static function isWoShapedNumber(string $n): bool
    {
        return preg_match('/^[12][0-9]{8}$/', $n) === 1
            && preg_match('/^(?:19|20)[0-9]{2}(?:0[1-9]|1[0-2])(?:0[1-9]|[12][0-9]|3[01])/', $n) !== 1;
    }

    /** Why a browser upload slot failed (PHP UPLOAD_ERR_*), for the per-file failure list of the upload routes. */
    public static function uploadErrorReason(int $err): string
    {
        return match ($err) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'الملف أكبر من الحجم المسموح للرفع',
            UPLOAD_ERR_PARTIAL => 'الملف اترفع جزء منه بس (اتقطع الاتصال)',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'السيرفر ما قدرش يحفظ الملف المؤقت',
            UPLOAD_ERR_EXTENSION => 'إضافة في PHP وقفت الرفع',
            default => 'فشل الرفع (رمز ' . $err . ')',
        };
    }

    /**
     * One flash line naming every file an upload route could not take, with its reason (the routes used to drop them
     * silently). Empty list → ''.
     *
     * @param list<array{name:string, reason:string}> $failed
     */
    public static function failedFilesMessage(array $failed): string
    {
        if ($failed === []) {
            return '';
        }
        $parts = array_map(static fn(array $f): string => '«' . $f['name'] . '»: ' . Helpers::strSub($f['reason'], 0, 200), $failed);
        return 'ما اترفعش ' . count($failed) . ' ملف: ' . implode(' · ', $parts);
    }

    /**
     * Work-order types recognised in a file name when no order of the number exists yet (a new order gets this type).
     * The single list for the intake route and the folder importer (it was two lists: index.php lacked 401 / 442 / 467 /
     * 801 / 802 / 341, both lacked 360 / 444 / 803 / 806 — all real contractor types in olap_wo_types).
     */
    public const KNOWN_WO_TYPES = ['401', '402', '407', '410', '420', '430', '434', '440', '441', '442', '444', '450', '460', '467', '490',
        '801', '802', '803', '804', '806', '341', '360'];

    /** First KNOWN_WO_TYPES code standing alone (digit boundaries) in one file name, else NULL. */
    public static function knownTypeInName(string $name): ?string
    {
        return preg_match('/(?<!\d)(' . implode('|', self::KNOWN_WO_TYPES) . ')(?!\d)/', $name, $tm) === 1 ? $tm[1] : null;
    }

    /**
     * The type the file names give for a number that already has orders: a 3-digit type of one of those orders standing
     * alone in a name («802 262081967.pdf» with orders 801 + 802 → 802). `type` = the one candidate type named; `conflict`
     * = two or more candidate types named (files of different jobs — never guessed); neither = NULL / [].
     *
     * @param list<string> $names
     * @param list<string> $candidateTypes types of the live orders of the number
     * @return array{type:?string, conflict:list<string>}
     */
    public static function typeFromNames(array $names, array $candidateTypes): array
    {
        $found = [];
        foreach (array_unique(array_map('strval', $candidateTypes)) as $t) {
            if (preg_match('/^\d{3}$/', $t) !== 1) { // 1- / 2-digit OLAP types would match page numbers / suffixes («… 1.png»)
                continue;
            }
            foreach ($names as $n) {
                if (preg_match('/(?<!\d)' . $t . '(?!\d)/', (string)$n) === 1) {
                    $found[$t] = true;
                    break;
                }
            }
        }
        $found = array_keys($found);
        sort($found);
        return count($found) === 1 ? ['type' => (string)$found[0], 'conflict' => []] : ['type' => null, 'conflict' => array_map('strval', $found)];
    }

    /**
     * Type of the upload for this number: the candidate type named in the files (typeFromNames) wins; else the first
     * KNOWN_WO_TYPES code in a name (as before); a conflict between candidate types is returned, never resolved.
     *
     * @param list<string> $names
     * @return array{type:?string, conflict:list<string>}
     */
    public function detectTypeForNumber(string $woNumber, array $names): array
    {
        $stmt = $this->pdo->prepare('SELECT DISTINCT wo_type FROM work_orders WHERE wo_number = :n AND deleted_at IS NULL');
        $stmt->execute([':n' => trim($woNumber)]);
        $res = self::typeFromNames($names, array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        if ($res['type'] !== null || $res['conflict'] !== []) {
            return $res;
        }
        foreach ($names as $n) {
            $t = self::knownTypeInName((string)$n);
            if ($t !== null) {
                return ['type' => $t, 'conflict' => []];
            }
        }
        return ['type' => null, 'conflict' => []];
    }

    /** The page classifier's time limit (seconds): a hung Python never freezes the intake. */
    private const SPLIT_PDF_TIMEOUT_SECONDS = 60.0;

    /**
     * Runs PyMuPDF page-level classifier on a multi-page PDF to produce logical section ranges
     * (e.g., «ص1-2 كروكي / أزبلت · ص3-5 تصريح حفر (بلدي) · ص6 شهادة مختبر»).
     *
     * @return array{ok:bool,page_count:int,sections:array<int,array<string,mixed>>,page_range_summary:string}
     */
    public function analyzePdfSections(string $filePath): array
    {
        $empty = ['ok' => false, 'page_count' => 0, 'sections' => [], 'page_range_summary' => ''];
        if (!is_file($filePath) || strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) !== 'pdf') {
            return $empty;
        }
        $script = $this->rootDir . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'split_pdf.py';
        if (!is_file($script)) {
            return $empty;
        }

        // batch 25 (coordinator, follow-up of batch 24): the ONE resolver DrawingReader::pythonPath() (a Python with
        // fitz + PIL + numpy, probed with a time limit) — no list of its own (no bare python, no py launcher, no install paths)
        $python = DrawingReader::pythonPath();
        if ($python === null) {
            return $empty;
        }
        $out = tempnam(sys_get_temp_dir(), 'mipro_sp');
        if ($out === false) {
            return $empty;
        }
        try {
            // -I: no user site / environment hooks; -B: no __pycache__ in the code folder; no shell (argument array)
            $proc = @proc_open([$python, '-I', '-B', '-X', 'utf8', $script, $filePath], // -X utf8: the JSON is UTF-8 (ensure_ascii=False)
                [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes);
            if (!is_resource($proc)) {
                return $empty;
            }
            fclose($pipes[0]);
            $deadline = microtime(true) + self::SPLIT_PDF_TIMEOUT_SECONDS;
            while (($status = proc_get_status($proc))['running'] && microtime(true) < $deadline) {
                usleep(50000);
            }
            if ($status['running']) {
                proc_terminate($proc);
                proc_close($proc);
                error_log('split_pdf.py timed out on ' . basename($filePath));
                return $empty;
            }
            proc_close($proc);
            $rawOut = trim((string)file_get_contents($out));
            $jsonPos = strpos($rawOut, '{');
            $decoded = $status['exitcode'] === 0 && $jsonPos !== false ? json_decode(substr($rawOut, $jsonPos), true) : null;
            if (is_array($decoded) && !empty($decoded['ok'])) {
                return [
                    'ok'                 => true,
                    'page_count'         => (int)($decoded['page_count'] ?? 0),
                    'sections'           => is_array($decoded['sections'] ?? null) ? $decoded['sections'] : [],
                    'page_range_summary' => (string)($decoded['page_range_summary'] ?? ''),
                ];
            }
        } finally {
            @unlink($out);
        }
        return $empty;
    }

    /**
     * Computes the user-facing «المطلوب منك» (action_required) guidance for any document (§6).
     *
     * @param array<string, mixed> $doc
     * @param array<string, mixed>|null $ocrResult
     */
    public static function computeActionRequired(array $doc, ?array $ocrResult = null): string
    {
        $status = (string)($doc['parse_status'] ?? 'pending');
        if ($status === 'parsed') {
            return 'لا شيء — تم الاستخراج آلياً';
        }
        if ($status === 'ocr_done') {
            $conf = (int)($ocrResult['confidence'] ?? 80);
            if ($conf >= 70) {
                return 'راجع البنود المستنتجة وأكّدها (D-09)';
            }
            return 'تحقق من القراءة يدوياً (ثقة منخفضة ' . $conf . '%)';
        }
        if ($status === 'failed') {
            return 'أعد رفع نسخة أوضح أو أدخل البيانات يدوياً';
        }
        return 'شغّل التحضير التلقائي أو قراءة المستند';
    }

    /**
     * Unified single-file ingestion (deduplicates active docs, stores file, splits PDF sections,
     * runs Excel/UDS/OCR parser, and records page_range + action_required).
     *
     * @param array<string, mixed> $file $_FILES-style array (name, tmp_name, size, error, type)
     * @return array{status:string,doc:?array<string,mixed>,summary:string}
     */
    public function ingestFile(int $orderId, array $file, int $userId, ?string $forcedType = null): array
    {
        $fname = basename((string)($file['name'] ?? ''));
        if ($fname === '') {
            return ['status' => 'skipped', 'doc' => null, 'summary' => 'اسم ملف فارغ'];
        }

        // Deduplicate against ACTIVE (non-soft-deleted) documents on this order (V-34)
        $dupChk = $this->pdo->prepare('SELECT 1 FROM wo_documents WHERE work_order_id = :wo AND original_name = :n AND deleted_at IS NULL LIMIT 1');
        $dupChk->execute([':wo' => $orderId, ':n' => $fname]);
        if ($dupChk->fetchColumn() !== false) {
            return ['status' => 'duplicate', 'doc' => null, 'summary' => 'مكرر'];
        }

        $ext = strtolower(pathinfo($fname, PATHINFO_EXTENSION));
        $docType = ($forcedType !== null && array_key_exists($forcedType, DocumentRepository::DOC_TYPES))
            ? $forcedType
            : self::classifyFile($fname);

        $doc = $this->docRepo->storeUpload($orderId, $docType, $file, $userId);
        $docId = (int)$doc['id'];
        $path = $this->docRepo->getFilePath($doc);

        $pageRange = null;
        $actionRequired = 'شغّل التحضير التلقائي أو قراءة المستند';
        $parseSummary = '';

        try {
            if ($ext === 'pdf') {
                $split = $this->analyzePdfSections($path);
                if ($split['ok'] && $split['page_range_summary'] !== '') {
                    $pageRange = Helpers::strSub($split['page_range_summary'], 0, 60);
                }
            }

            if ($docType === 'sap_excel') {
                $r = $this->excelParser->parseSapFile($orderId, $docId, $path, $ext);
                $parseSummary = ExcelParserService::sapImportSummary($r);
                $this->docRepo->updateParseStatus($docId, ExcelParserService::sapImportStatus($r), $parseSummary);
                $actionRequired = empty($r['failed']) && empty($r['rejected'])
                    ? 'لا شيء — تم الاستخراج آلياً'
                    : 'راجع ملف المواد/SAP: ' . $parseSummary;
            } elseif ($docType === 'qty_calc_excel') {
                $r = $this->excelParser->parseQtyCalcFile($orderId, $docId, $path, $ext);
                $parseSummary = "تم استخراج {$r['imported']} بند كميات.";
                $this->docRepo->updateParseStatus($docId, 'parsed', $parseSummary);
                $actionRequired = 'لا شيء — راجع المطابقة في تبويب المراجعة';
            } elseif ($docType === 'sketch') {
                $ocr = $this->ocrService->processDocument($orderId, $doc, $path);
                $hasText = trim((string)($ocr['extracted_text'] ?? '')) !== '';
                $status = $hasText ? 'ocr_done' : 'pending';
                $parseSummary = $hasText
                    ? ('OCR (' . (string)$ocr['engine'] . ') · ثقة ' . (int)$ocr['confidence'] . '%')
                    : 'يحتاج مراجعة يدوية';
                $this->docRepo->updateParseStatus($docId, $status, $parseSummary);
                $actionRequired = self::computeActionRequired(['parse_status' => $status], $ocr);
            } else {
                $actionRequired = 'مستند مرجعي مرفق — للتحقق ضمن قائمة 155';
            }
        } catch (Throwable $e) {
            $parseSummary = Helpers::strSub($e->getMessage(), 0, 240);
            $this->docRepo->updateParseStatus($docId, 'failed', $parseSummary);
            $actionRequired = 'أعد رفع نسخة أوضح أو أدخل البيانات يدوياً';
        }

        $this->pdo->prepare('UPDATE wo_documents SET page_range = :pr, action_required = :ar WHERE id = :id')
            ->execute([':pr' => $pageRange, ':ar' => Helpers::strSub($actionRequired, 0, 255), ':id' => $docId]);

        return ['status' => 'uploaded', 'doc' => $this->docRepo->findById($orderId, $docId), 'summary' => $parseSummary];
    }

    /**
     * Unified local folder ingestion (used by scripts/import_wo_folder.php and AC-02 verification —
     * ZERO ad-hoc single-order scripts!).
     *
     * @return array<string, mixed>
     */
    public function ingestLocalFolder(string $folderPath, int $userId, ?string $overrideWoNumber = null): array
    {
        $folder = rtrim($folderPath, "\\/");
        if (!is_dir($folder)) {
            throw new \RuntimeException("المجلد غير موجود: {$folder}");
        }

        $entries = array_values(array_filter(scandir($folder) ?: [], static fn(string $f): bool => $f !== '.' && $f !== '..'));
        $idInfo = self::detectWoIdentityFromNames(array_merge([basename($folder)], $entries));
        $woNumber = $overrideWoNumber ?: ($idInfo['wo_number'] ?: (preg_replace('/\D+/', '', basename($folder)) ?: date('YmdHis')));
        // a type named in the files decides between the number's orders (801 / 802 …); two named = refused, never guessed
        $typeInfo = $this->detectTypeForNumber($woNumber, array_merge([basename($folder)], $entries));
        if ($typeInfo['conflict'] !== []) {
            throw new \RuntimeException("ملفات المجلد فيها أكتر من نوع لأمر العمل {$woNumber} (" . implode('، ', $typeInfo['conflict']) . ') — افصل ملفات كل أمر وارفعها من داخله.');
        }
        $woType = $typeInfo['type'] ?? 'غير محدد';

        // Phase 1 key = number + type: the type detected from the file names picks the exact job; an order with BOQ
        // work wins over its OLAP header-only twins; a number already carried by any order never gets a duplicate.
        $found = $this->woRepo->resolveByNumber($woNumber, $woType);
        if ($found['id'] === null && $found['candidates'] > 0) {
            throw new \RuntimeException("رقم أمر العمل {$woNumber} موجود في أكثر من أمر (نوع/عقد مختلف) — حدد الأمر من صفحته وارفع المرفقات داخله.");
        }
        if ($found['id'] !== null && $found['header_only']) {
            $this->woRepo->activateHeaderOnly($found['id']);
        }
        $stmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([':id' => $found['id'] ?? 0]);
        $order = $stmt->fetch();
        if (!is_array($order)) {
            $woId = $this->woRepo->create([
                'wo_number'   => $woNumber,
                'wo_type'     => $woType,
                'contract_no' => '',
                'location'    => '',
            ], $userId);
        } else {
            $woId = (int)$order['id'];
        }

        $attached = 0;
        $skipped = 0;
        foreach ($entries as $fn) {
            $srcPath = $folder . DIRECTORY_SEPARATOR . $fn;
            if (!is_file($srcPath)) {
                continue;
            }
            $ext = strtolower(pathinfo($fn, PATHINFO_EXTENSION));
            if (!in_array($ext, self::SUPPORTED_EXTENSIONS, true)) {
                continue;
            }
            $size = (int)filesize($srcPath);
            if ($size <= 0 || $size > DocumentRepository::MAX_FILE_SIZE) {
                continue;
            }

            $res = $this->ingestFile($woId, [
                'name'     => $fn,
                'tmp_name' => $srcPath,
                'size'     => $size,
                'error'    => UPLOAD_ERR_OK,
                'type'     => '',
            ], $userId);
            if ($res['status'] === 'uploaded') {
                $attached++;
            } else {
                $skipped++;
            }
        }

        $prep = $this->prepService->autoPrepare($woId, $userId, 'admin');
        return [
            'work_order_id' => $woId,
            'wo_number'     => $woNumber,
            'attached'      => $attached,
            'skipped'       => $skipped,
            'prep'          => $prep,
        ];
    }
}
