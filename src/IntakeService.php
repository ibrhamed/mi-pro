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
        $decoded = $this->runPythonJson('split_pdf.py', [$filePath], self::SPLIT_PDF_TIMEOUT_SECONDS);
        if (is_array($decoded) && !empty($decoded['ok'])) {
            return [
                'ok'                 => true,
                'page_count'         => (int)($decoded['page_count'] ?? 0),
                'sections'           => is_array($decoded['sections'] ?? null) ? $decoded['sections'] : [],
                'page_range_summary' => (string)($decoded['page_range_summary'] ?? ''),
            ];
        }
        return $empty;
    }

    /**
     * Runs one of the scripts/*.py helpers and decodes its UTF-8 JSON (stdout), or NULL (no script / no Python / time
     * out / not JSON). batch 25 (coordinator, follow-up of batch 24): the ONE resolver DrawingReader::pythonPath() (a Python
     * with fitz + PIL + numpy, probed with a time limit) — no list of its own (no bare python, no py launcher, no install
     * paths). Batch 30: shared by the page-range label (split_pdf.py) and the bundle sorter (page_kinds.py).
     *
     * @param list<string> $args
     * @return array<string, mixed>|null
     */
    private function runPythonJson(string $scriptName, array $args, float $timeoutSeconds): ?array
    {
        $script = $this->rootDir . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . $scriptName;
        if (!is_file($script)) {
            return null;
        }
        $python = DrawingReader::pythonPath();
        if ($python === null) {
            return null;
        }
        $out = tempnam(sys_get_temp_dir(), 'mipro_sp');
        if ($out === false) {
            return null;
        }
        try {
            // -I: no user site / environment hooks; -B: no __pycache__ in the code folder; no shell (argument array)
            $proc = @proc_open(array_merge([$python, '-I', '-B', '-X', 'utf8', $script], $args), // -X utf8: the JSON is UTF-8 (ensure_ascii=False)
                [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes);
            if (!is_resource($proc)) {
                return null;
            }
            fclose($pipes[0]);
            $deadline = microtime(true) + $timeoutSeconds;
            while (($status = proc_get_status($proc))['running'] && microtime(true) < $deadline) {
                usleep(50000);
            }
            if ($status['running']) {
                proc_terminate($proc);
                proc_close($proc);
                error_log($scriptName . ' timed out on ' . basename((string)($args[0] ?? '')));
                return null;
            }
            proc_close($proc);
            $rawOut = trim((string)file_get_contents($out));
            $jsonPos = strpos($rawOut, '{');
            $decoded = $status['exitcode'] === 0 && $jsonPos !== false ? json_decode(substr($rawOut, $jsonPos), true) : null;
            return is_array($decoded) ? $decoded : null;
        } finally {
            @unlink($out);
        }
    }

    /** The bundle's «المطلوب منك» once split: every section has its kind / at least one is still undecided (review M2). */
    public const SPLIT_ACTION_DONE = 'لا شيء — راجع أقسام الحزمة (النوع لكل قسم)';
    public const SPLIT_ACTION_REVIEW = 'راجع أنواع الأقسام: فيه قسم غير محدد';

    /** The bundle sorter's time limit (seconds): it renders each page once at 60 dpi and cuts the sections. */
    private const PAGE_KINDS_TIMEOUT_SECONDS = 180.0;

    /**
     * Batch 30 (coordinator 2026-12-11): splits a bundle PDF of the order into typed sections, from the text ALREADY read
     * for it (its «--- PAGE n» blocks — never a second OCR). scripts/page_kinds.py (the owner's page sorter, ADR-047)
     * gives each page a kind; contiguous pages of one kind are a section; a page below DocumentRepository::KIND_ACCEPT is
     * «غير محدد» (doc_type other, the sorter's kind kept as a suggestion — never sent to a reader by a guess).
     *  - one section: no child; the page range label only;
     *  - two or more: one child document per section (its own cut PDF, stored like an upload; parent_doc_id / page_from /
     *    page_to / kind_confidence / kind_why) with one reading holding only its pages' text (OcrService::saveSectionText,
     *    so detectEntities runs on that slice); the bundle becomes parse_status 'split', doc_type 'other' and keeps its
     *    file and its reading as the text store (OcrService::listByOrder reads the sections, never the bundle).
     * One transaction for the rows (a failure leaves the bundle as it was); audit document.split.
     *
     * @param array<string, mixed> $doc the bundle (wo_documents row)
     * @param array<string, mixed>|null $reading its reading (engine, extracted_text, confidence); null = the stored one
     * @return array{ok:bool, sections:int, children:list<int>, summary:string, undecided:int, message:string, tech:string,
     *               sorted?:list<array<string, mixed>>} sorted = the sorter's sections when the file was not split (one section)
     */
    public function splitBundle(int $orderId, array $doc, int $userId, string $actorRole, ?array $reading = null): array
    {
        // review L3: the message is for the employee (plain); the technical detail goes to 'tech' (and the error log) only
        $fail = static fn(string $m, string $tech = ''): array => ['ok' => false, 'sections' => 0, 'children' => [], 'summary' => '',
            'undecided' => 0, 'message' => $m, 'tech' => $tech];
        if (!DocumentRepository::splitReady($this->pdo)) {
            return $fail('تقسيم الملف لأقسام مش متاح دلوقتي.', 'wo_documents has no section columns (migration 087 not applied)');
        }
        $docId = (int)$doc['id'];
        $path = $this->docRepo->getFilePath($doc);
        if (strtolower(pathinfo((string)$doc['original_name'], PATHINFO_EXTENSION)) !== 'pdf' || !is_file($path)) {
            return $fail('المستند مش ملف PDF موجود.');
        }
        $reading ??= $this->ocrService->latestForDocument($orderId, $docId);
        $blocks = OcrService::pageBlocks((string)($reading['extracted_text'] ?? ''));
        if (count($blocks) < 2) {
            return $fail('المستند مالوش قراءة بأكتر من صفحة.');
        }
        $byPage = [];
        foreach ($blocks as $b) {
            $byPage[$b['page']] = $b;
        }
        if ((int)ini_get('max_execution_time') !== 0) { // re-review: only raise a web request's limit, never put one on the CLI (0 = none)
            @set_time_limit((int)self::PAGE_KINDS_TIMEOUT_SECONDS + 120); // review L1: the sorter's own limit + the copies / rows
        }
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mipro_split_' . bin2hex(random_bytes(6));
        $textsFile = $tmpDir . DIRECTORY_SEPARATOR . 'pages.json';
        $cutDir = $tmpDir . DIRECTORY_SEPARATOR . 'cut';
        if (!@mkdir($tmpDir, 0700, true)) {
            return $fail('تعذر إنشاء مجلد مؤقت للتقسيم.');
        }
        $made = [];
        try {
            file_put_contents($textsFile, json_encode(array_map(static fn(array $b): string => $b['text'], $byPage), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_FORCE_OBJECT));
            $res = $this->runPythonJson('page_kinds.py', [$path, '--texts', $textsFile, '--cut', $cutDir,
                '--accept', (string)DocumentRepository::KIND_ACCEPT, '--label-re', OcrService::SKETCH_LABEL_RE], self::PAGE_KINDS_TIMEOUT_SECONDS);
            if (!is_array($res) || empty($res['ok']) || !is_array($res['sections'] ?? null) || $res['sections'] === []) {
                $tech = 'page_kinds.py: ' . (is_array($res) ? Helpers::strSub((string)($res['error'] ?? 'no sections'), 0, 200) : 'no JSON / no Python / time out');
                error_log('[MI PRO] splitBundle doc #' . $docId . ': ' . $tech);
                return $fail('ما قدرناش نرتّب صفحات الملف دلوقتي. الملف محفوظ زي ما هو.', $tech);
            }
            $sections = $res['sections'];
            $summary = Helpers::strSub((string)($res['page_range_summary'] ?? ''), 0, 60);
            if (count($sections) < 2) {
                $this->pdo->prepare('UPDATE wo_documents SET page_range = :pr WHERE id = :id')->execute([':pr' => $summary !== '' ? $summary : null, ':id' => $docId]);
                return ['ok' => true, 'sections' => 1, 'children' => [], 'summary' => $summary, 'undecided' => 0, 'message' => 'المستند كله قسم واحد — ما اتقسمش.', 'tech' => '', 'sorted' => $sections];
            }
            $engine = (string)($reading['engine'] ?? 'ocr');
            $confidence = (int)($reading['confidence'] ?? 0);
            $baseName = pathinfo((string)$doc['original_name'], PATHINFO_FILENAME);
            $undecided = count(array_filter($sections, static fn(array $sec): bool => (float)($sec['confidence'] ?? 0) < DocumentRepository::KIND_ACCEPT));
            $own = !$this->pdo->inTransaction(); // inside a caller's transaction its commit / rollback decides
            if ($own) {
                $this->pdo->beginTransaction();
            }
            try {
                foreach ($sections as $sec) {
                    $from = (int)$sec['from_page'];
                    $to = (int)$sec['to_page'];
                    $type = array_key_exists((string)($sec['doc_type'] ?? ''), DocumentRepository::DOC_TYPES) ? (string)$sec['doc_type'] : 'other';
                    $conf = round(max(0.0, min(1.0, (float)($sec['confidence'] ?? 0))), 2);
                    $why = (string)($sec['why'] ?? '');
                    $sugg = (string)($sec['suggested_doc_type'] ?? '');
                    if ($conf < DocumentRepository::KIND_ACCEPT && $sugg !== '' && $sugg !== 'other') {
                        $why .= ' · اقتراح: ' . $sugg;
                    }
                    $range = 'ص' . $from . ($to > $from ? '-' . $to : '');
                    // the section's reading = its pages' blocks, numbered as the pages of its own file (1..n)
                    $slice = [];
                    for ($p = $from, $k = 1; $p <= $to; $p++, $k++) {
                        if (isset($byPage[$p])) {
                            $slice[] = '--- PAGE ' . $k . $byPage[$p]['header'] . "---\n" . rtrim($byPage[$p]['text']);
                        }
                    }
                    $unset = $conf < DocumentRepository::KIND_ACCEPT;
                    $child = $this->docRepo->storeDerivedFile($orderId, $type, (string)($sec['file'] ?? ''), $baseName . ' ' . $range . '.pdf', $userId, [
                        // its reading is the bundle's (never OCR'd again): a page the bundle's OCR found no text on stays empty
                        'parse_status'    => 'ocr_done',
                        'parse_summary'   => 'قسم من الحزمة (' . $range . ')' . ($slice === [] ? ' — بلا نص مقروء' : ''),
                        'page_range'      => Helpers::strSub($range . ' ' . ($unset ? 'غير محدد' : DocumentRepository::sectionKindLabel(['doc_type' => $type, 'parent_doc_id' => $docId, 'kind_confidence' => $conf])), 0, 60),
                        'action_required' => $unset ? 'حدّد نوع القسم ده من تبويب المستندات'
                            : (in_array($type, DocumentRepository::READER_KINDS, true) ? 'راجع القراءة من تبويب المستندات' : 'مستند مرجعي مرفق — للتحقق ضمن قائمة 155'),
                        'parent_doc_id'   => $docId,
                        'page_from'       => $from,
                        'page_to'         => $to,
                        'kind_confidence' => $conf,
                        'kind_why'        => Helpers::strSub($why, 0, 255),
                    ]);
                    $made[] = $this->docRepo->getFilePath($child);
                    $this->ocrService->saveSectionText($orderId, (int)$child['id'], $engine, implode("\n\n", $slice), $slice !== [] ? $confidence : 0);
                }
                $n = count($sections);
                $this->pdo->prepare("UPDATE wo_documents SET doc_type = 'other', parse_status = 'split', parse_summary = :ps, page_range = :pr, action_required = :ar WHERE id = :id")
                    ->execute([':ps' => 'حزمة اتقسمت لـ ' . $n . ' أقسام', ':pr' => $summary !== '' ? $summary : null,
                        ':ar' => $undecided > 0 ? self::SPLIT_ACTION_REVIEW : self::SPLIT_ACTION_DONE, ':id' => $docId]);
                $children = array_map('intval', $this->pdo->query('SELECT id FROM wo_documents WHERE parent_doc_id = ' . $docId . ' AND deleted_at IS NULL ORDER BY page_from, id')->fetchAll(PDO::FETCH_COLUMN));
                (new AuditLogger($this->pdo))->log($orderId, 'document.split', $userId, $actorRole,
                    ['document_id' => $docId, 'doc_type' => (string)$doc['doc_type'], 'parse_status' => (string)$doc['parse_status']],
                    ['document_id' => $docId, 'doc_type' => 'other', 'parse_status' => 'split', 'sections' => array_map(static fn(array $sec): array => [
                        'pages' => (string)($sec['pages'] ?? ''), 'kind' => (string)($sec['kind'] ?? ''), 'doc_type' => (string)($sec['doc_type'] ?? ''),
                        'confidence' => (float)($sec['confidence'] ?? 0)], $sections), 'children' => $children, 'sorter' => 'scripts/page_kinds.py'],
                    'تقسيم الملف «' . (string)$doc['original_name'] . '» لـ ' . $n . ' أقسام من قراءته');
                if ($own) {
                    $this->pdo->commit();
                }
            } catch (Throwable $e) {
                if ($own && $this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                foreach ($made as $f) { // the copies of a rolled-back split: never left as orphan files
                    @unlink($f);
                }
                throw $e;
            }
            return ['ok' => true, 'sections' => $n, 'children' => $children, 'summary' => $summary, 'undecided' => $undecided,
                'message' => 'اتقسم الملف لـ ' . $n . ' أقسام' . ($undecided > 0 ? '، منهم ' . $undecided . ' محتاج تحدّد نوعه.' : '.'), 'tech' => ''];
        } finally {
            foreach (glob($cutDir . DIRECTORY_SEPARATOR . '*.pdf') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($cutDir);
            @unlink($textsFile);
            @rmdir($tmpDir);
        }
    }

    /**
     * Batch 30: «أعد التقسيم» is offered for a document that is not a section itself, is a PDF, has no active section and
     * has a stored reading of two or more «--- PAGE» blocks. The ids of the order's such documents.
     *
     * @return list<int>
     */
    public function resplitCandidates(int $orderId): array
    {
        if (!DocumentRepository::splitReady($this->pdo)) {
            return [];
        }
        $st = $this->pdo->prepare("
            SELECT d.id, (SELECT o.extracted_text FROM wo_ocr_results o WHERE o.document_id = d.id AND o.work_order_id = d.work_order_id ORDER BY o.id DESC LIMIT 1) AS txt
            FROM wo_documents d
            WHERE d.work_order_id = :wo AND d.deleted_at IS NULL AND d.parent_doc_id IS NULL AND LOWER(d.original_name) LIKE '%.pdf'
              AND NOT EXISTS (SELECT 1 FROM wo_documents c WHERE c.parent_doc_id = d.id AND c.deleted_at IS NULL)
        ");
        $st->execute([':wo' => $orderId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (preg_match_all('/^--- PAGE \d+/m', (string)($r['txt'] ?? '')) >= 2) {
                $out[] = (int)$r['id'];
            }
        }
        return $out;
    }

    /**
     * Batch 30: «أعد التقسيم» by hand (POST /orders/{id}/documents/{docId}/resplit) — splitBundle on the EXISTING reading
     * (no new OCR), only for a resplitCandidates() document; audit document.resplit. The route refuses an approved order.
     *
     * @return array{ok:bool, sections:int, children:list<int>, summary:string, undecided:int, message:string, tech:string}
     */
    public function resplit(int $orderId, int $docId, int $userId, string $actorRole): array
    {
        $refused = ['ok' => false, 'sections' => 0, 'children' => [], 'summary' => '', 'undecided' => 0, 'tech' => '',
            'message' => 'إعادة التقسيم بس لملف PDF مش مقسوم، مقروء بأكتر من صفحة، ومالوش أقسام.'];
        if (!in_array($docId, $this->resplitCandidates($orderId), true)) {
            return $refused;
        }
        // review L2: two clicks never split twice — the bundle row is locked and checked again inside the transaction
        // (no active section; a bundle whose sections were all deleted by the employee may be split again)
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            $lock = $this->pdo->prepare('SELECT * FROM wo_documents WHERE id = :id AND work_order_id = :wo AND deleted_at IS NULL AND parent_doc_id IS NULL FOR UPDATE');
            $lock->execute([':id' => $docId, ':wo' => $orderId]);
            $doc = $lock->fetch(PDO::FETCH_ASSOC);
            $kids = $this->pdo->prepare('SELECT COUNT(*) FROM wo_documents WHERE parent_doc_id = :id AND deleted_at IS NULL');
            $kids->execute([':id' => $docId]);
            if (!is_array($doc) || (int)$kids->fetchColumn() > 0) {
                if ($own) {
                    $this->pdo->rollBack();
                }
                return $refused;
            }
            $res = $this->splitBundle($orderId, $doc, $userId, $actorRole);
            if ($res['ok']) {
                (new AuditLogger($this->pdo))->log($orderId, 'document.resplit', $userId, $actorRole, ['document_id' => $docId],
                    ['document_id' => $docId, 'sections' => $res['sections'], 'children' => $res['children']], 'أعد التقسيم بإيد الموظف من القراءة الموجودة');
            }
            if ($own) {
                $this->pdo->commit();
            }
            // batch 32 (G1): the new sketch section's reading is a slice of the bundle's stored text — read before batch 31
            // it has no table block and the two OCR engines glued; it is read again from its own cut file
            if ($res['ok'] && $res['children'] !== [] && $this->rereadSketchSections($orderId, $res['children'], $userId, $actorRole)) {
                $res['message'] .= ' وقسم الكروكي اتقرا تاني من ملفه (الجدول المطبوع وكل قراءة لوحدها).';
            }
            if ($res['ok']) {
                $this->readLabSections($orderId, $res['children']);
            }
            return $res;
        } catch (Throwable $e) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Batch 32 (G1) + review LOW-3: the stale sketch sections read again from their own files AFTER the split / the kind
     * change is committed — a failing re-read (Python, OCR, the disk) never reports the split / the kind as failed: the
     * old reading stays, the error is logged (as BoqPreparationService::parsePendingDocuments), the next prepare tries again.
     *
     * @param list<int> $docIds
     */
    private function rereadSketchSections(int $orderId, array $docIds, ?int $userId, string $actorRole): bool
    {
        try {
            return $this->ocrService->rereadStaleSketchSections($orderId, $this->docRepo, $docIds, $userId, $actorRole) !== [];
        } catch (Throwable $e) {
            error_log('[MI PRO] sketch section re-read after split / kind #' . $orderId . ': ' . $e->getMessage());
            return false;
        }
    }

    /**
     * A lone PDF must not stay «الكروكي» when it is a lab certificate. Only a whole (unsplit) PDF document typed sketch,
     * and only when EVERY section of scripts/page_kinds.py is (or suggests) a lab certificate:
     *  - typed by the system, every section «lab_cert» at KIND_ACCEPT or more and fewer than 3 sketch segment labels in the
     *    text: the type becomes «شهادة مختبر» (kind_why KIND_AUTO_LAB, audit document.kind_changed by «system») and the
     *    certificate is read from the page image (OcrService::readLabSections: 2021 orders, never a locked order or a
     *    reading verified by hand);
     *  - otherwise, or a «الكروكي» the person picked: the type is never changed, only the warning (KIND_LOOKS_LAB).
     * A failure here never fails the upload: logged, the document stays as it was.
     *
     * @param array<string, mixed> $doc wo_documents row
     * @param string $text the reading just made of it
     * @param list<array<string, mixed>>|null $sections the sorter's sections when splitBundle already ran it; null = run it here
     * @return array{converted:bool, note:string, action:string}|null null = not a lab certificate, nothing changed
     */
    public function checkLabCertificate(int $orderId, array $doc, string $text, bool $chosenByPerson, int $userId, ?array $sections = null): ?array
    {
        try {
            if (!DocumentRepository::splitReady($this->pdo) || (string)($doc['doc_type'] ?? '') !== 'sketch' || ($doc['parent_doc_id'] ?? null) !== null
                || strtolower(pathinfo((string)$doc['original_name'], PATHINFO_EXTENSION)) !== 'pdf' || trim($text) === '') {
                return null;
            }
            $docId = (int)$doc['id'];
            $sections ??= $this->sortedSections($this->docRepo->getFilePath($doc), $text);
            if ($sections === []) {
                return null;
            }
            $confidence = 1.0;
            $sure = true;
            foreach ($sections as $sec) {
                $isLab = (string)($sec['doc_type'] ?? '') === 'lab_cert';
                if (!$isLab && (string)($sec['suggested_doc_type'] ?? '') !== 'lab_cert') {
                    return null;
                }
                $confidence = min($confidence, (float)($sec['confidence'] ?? 0));
                $sure = $sure && $isLab && (float)($sec['confidence'] ?? 0) >= DocumentRepository::KIND_ACCEPT;
            }
            // a locked order (approved / a version / a collection) keeps its types: warned only, as a chosen type
            $locked = WorkOrderRepository::lockedOrder($this->pdo, $orderId);
            if ($locked || $chosenByPerson || !$sure || preg_match_all('/' . OcrService::SKETCH_LABEL_RE . '/', $text) >= 3) {
                $action = $locked
                    ? 'الملف شكله شهادة مختبر مش كروكي — أمر العمل مقفول (فيه إصدار أو تحصيل)، فنوعه ما اتغيرش'
                    : 'الملف شكله شهادة مختبر مش كروكي — راجعه، ولو صح غيّر نوعه لشهادة مختبر من تبويب المستندات';
                $this->pdo->prepare('UPDATE wo_documents SET kind_why = :w, action_required = :ar WHERE id = :id AND work_order_id = :wo')
                    ->execute([':w' => DocumentRepository::KIND_LOOKS_LAB, ':ar' => $action, ':id' => $docId, ':wo' => $orderId]);
                return ['converted' => false, 'note' => DocumentRepository::KIND_LOOKS_LAB, 'action' => $action];
            }
            $action = 'اتحوّل تلقائياً من الكروكي لشهادة مختبر — راجع القراءة، ولو غلط غيّر النوع من تبويب المستندات';
            $confidence = round($confidence, 2);
            $own = !$this->pdo->inTransaction(); // the change and its audit row together, or neither
            if ($own) {
                $this->pdo->beginTransaction();
            }
            try {
                $this->pdo->prepare("UPDATE wo_documents SET doc_type = 'lab_cert', kind_confidence = :c, kind_why = :w, action_required = :ar WHERE id = :id AND work_order_id = :wo")
                    ->execute([':c' => $confidence, ':w' => DocumentRepository::KIND_AUTO_LAB, ':ar' => $action, ':id' => $docId, ':wo' => $orderId]);
                (new AuditLogger($this->pdo))->log($orderId, 'document.kind_changed', $userId, 'system',
                    ['document_id' => $docId, 'doc_type' => (string)$doc['doc_type'], 'kind_confidence' => $doc['kind_confidence'] ?? null, 'kind_why' => $doc['kind_why'] ?? null],
                    ['document_id' => $docId, 'doc_type' => 'lab_cert', 'kind_confidence' => $confidence, 'kind_why' => DocumentRepository::KIND_AUTO_LAB],
                    'نوع المستند «' . (string)$doc['original_name'] . '»: الكروكي ← شهادة مختبر (تلقائي)');
                if ($own) {
                    $this->pdo->commit();
                }
            } catch (Throwable $e) {
                if ($own && $this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
            $this->readLabSections($orderId, [$docId]);
            return ['converted' => true, 'note' => 'اتحوّل من الكروكي لشهادة مختبر', 'action' => $action];
        } catch (Throwable $e) {
            error_log('[MI PRO] lab certificate check, document #' . (int)($doc['id'] ?? 0) . ': ' . get_class($e) . ': ' . $e->getMessage());
            return null;
        }
    }

    /**
     * The page sorter's sections of a PDF without cutting it (scripts/page_kinds.py on the reading's pages; a text with no
     * «--- PAGE n» block is page 1). [] = no answer (no Python / failed / time out).
     *
     * @return list<array<string, mixed>>
     */
    private function sortedSections(string $path, string $text): array
    {
        $byPage = [];
        foreach (OcrService::pageBlocks($text) as $b) {
            $byPage[$b['page']] = $b['text'];
        }
        $textsFile = is_file($path) ? tempnam(sys_get_temp_dir(), 'mipro_pk') : false;
        if ($textsFile === false) {
            return [];
        }
        try {
            file_put_contents($textsFile, json_encode($byPage !== [] ? $byPage : [1 => $text], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_FORCE_OBJECT));
            if ((int)ini_get('max_execution_time') !== 0) { // only raise a web request's limit, never put one on the CLI
                @set_time_limit((int)self::PAGE_KINDS_TIMEOUT_SECONDS + 120);
            }
            $res = $this->runPythonJson('page_kinds.py', [$path, '--texts', $textsFile,
                '--accept', (string)DocumentRepository::KIND_ACCEPT, '--label-re', OcrService::SKETCH_LABEL_RE], self::PAGE_KINDS_TIMEOUT_SECONDS);
        } finally {
            @unlink($textsFile);
        }
        return is_array($res) && !empty($res['ok']) && is_array($res['sections'] ?? null) ? $res['sections'] : [];
    }

    /**
     * The lab certificate sections read from their own files (OcrService::readLabSections) after the split / the kind
     * change is committed — a failure never reports the split / the kind as failed: the old reading stays, logged.
     *
     * @param list<int> $docIds
     */
    private function readLabSections(int $orderId, array $docIds): void
    {
        try {
            if ($docIds !== []) {
                $this->ocrService->readLabSections($orderId, $this->docRepo, $docIds);
            }
        } catch (Throwable $e) {
            error_log('[MI PRO] lab section reading #' . $orderId . ': ' . $e->getMessage());
        }
    }

    /**
     * Batch 30: the employee picks the kind of one section (POST /orders/{id}/documents/{docId}/kind): doc_type, confidence
     * 1.00, «اختيار الموظف»; audit document.kind_changed (who, when, from → to). OcrService::listByOrder then reads the
     * section or not by its new kind. A section (parent_doc_id set), or a whole document the system typed / questioned
     * (kind_why set, checkLabCertificate) — a whole one leaving «شهادة مختبر» loses the certificate block of a machine reading,
     * and is refused on a locked order. The route refuses an approved order.
     *
     * @return array{ok:bool, message:string}
     */
    public function changeSectionKind(int $orderId, int $docId, string $newType, int $userId, string $actorRole): array
    {
        $doc = $this->docRepo->findById($orderId, $docId);
        $isSection = $doc !== null && ($doc['parent_doc_id'] ?? null) !== null;
        $isWhole = $doc !== null && !$isSection && ($doc['kind_why'] ?? null) !== null && (string)$doc['parse_status'] !== 'split';
        if (!DocumentRepository::splitReady($this->pdo) || (!$isSection && !$isWhole)) {
            return ['ok' => false, 'message' => 'تغيير النوع بس لقسم من حزمة اتقسمت، أو لملف النظام حدّد نوعه أو شكّ فيه.'];
        }
        if (!in_array($newType, DocumentRepository::SECTION_KINDS, true)) {
            return ['ok' => false, 'message' => 'نوع مش معروف.'];
        }
        if ($isWhole && WorkOrderRepository::lockedOrder($this->pdo, $orderId)) {
            return ['ok' => false, 'message' => 'أمر العمل مقفول (فيه إصدار أو تحصيل)، فنوع المستند ما بيتغيرش.'];
        }
        $from = (string)$doc['doc_type'];
        $parentId = (int)($doc['parent_doc_id'] ?? 0);
        $own = !$this->pdo->inTransaction(); // review L5: the change and its audit row together, or neither
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->prepare('UPDATE wo_documents SET doc_type = :t, kind_confidence = 1.00, kind_why = :w, action_required = :ar WHERE id = :id AND work_order_id = :wo')
                ->execute([':t' => $newType, ':w' => DocumentRepository::KIND_BY_EMPLOYEE,
                    ':ar' => in_array($newType, DocumentRepository::READER_KINDS, true) ? 'راجع القراءة من تبويب المستندات' : 'مستند مرجعي مرفق — للتحقق ضمن قائمة 155',
                    ':id' => $docId, ':wo' => $orderId]);
            if ($isSection) {
                // the bundle's «المطلوب منك»: «راجع أنواع الأقسام» while one of its sections is still undecided
                $left = $this->pdo->prepare('SELECT COUNT(*) FROM wo_documents WHERE parent_doc_id = :p AND deleted_at IS NULL AND kind_confidence < :a');
                $left->execute([':p' => $parentId, ':a' => DocumentRepository::KIND_ACCEPT]);
                $this->pdo->prepare("UPDATE wo_documents SET action_required = :ar WHERE id = :p AND parse_status = 'split'")
                    ->execute([':ar' => (int)$left->fetchColumn() > 0 ? self::SPLIT_ACTION_REVIEW : self::SPLIT_ACTION_DONE, ':p' => $parentId]);
            } elseif ($from === 'lab_cert' && $newType !== 'lab_cert') {
                $this->ocrService->dropLabGrid($orderId, $docId); // the machine-read certificate block no longer counts
            }
            (new AuditLogger($this->pdo))->log($orderId, 'document.kind_changed', $userId, $actorRole,
                ['document_id' => $docId, 'doc_type' => $from, 'kind_confidence' => $doc['kind_confidence'], 'kind_why' => $doc['kind_why']],
                ['document_id' => $docId, 'doc_type' => $newType, 'kind_confidence' => 1.0, 'kind_why' => DocumentRepository::KIND_BY_EMPLOYEE],
                ($isSection ? 'نوع القسم' : 'نوع المستند') . ' «' . (string)$doc['original_name'] . '»: ' . DocumentRepository::sectionKindLabel($doc) . ' ← ' . (DocumentRepository::SECTION_KIND_LABELS[$newType] ?? $newType));
            if ($own) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $msg = 'اتغير نوع ' . ($isSection ? 'القسم' : 'المستند') . ' لـ «' . (DocumentRepository::SECTION_KIND_LABELS[$newType] ?? $newType) . '».';
        if ($newType === 'lab_cert') {
            $this->readLabSections($orderId, [$docId]);
        }
        // batch 32 (G1): a section made «كروكي» whose reading is a stale bundle slice is read again from its own file
        if ($newType === 'sketch' && $this->rereadSketchSections($orderId, [$docId], $userId, $actorRole)) {
            $msg .= ' واتقرا تاني من ملفه (الجدول المطبوع وكل قراءة لوحدها).';
        }
        return ['ok' => true, 'message' => $msg];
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
        if ($status === 'split') { // batch 30: the bundle's sections are read, not the bundle
            return self::SPLIT_ACTION_DONE;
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
                // batch 30: a NEW multi-page PDF the system classified (not a type the person chose) is sorted page by
                // page from the reading just made; two or more sections become child documents of their own kind.
                // «Not forced» (review M1) = $forcedType null = EVERY PDF that comes in through POST /orders/intake, the
                // upload-batch of the documents tab and the folder import (ingestLocalFolder / scripts/import_wo_folder.php);
                // only the single upload with a type the person picked (POST …/documents/upload) is never split here.
                $sorted = null;      // the sorter's sections of an unsplit file ([] = it gave no answer)
                $isSplit = false;
                if ($forcedType === null && $ext === 'pdf' && $hasText && count(OcrService::pageBlocks((string)$ocr['extracted_text'])) >= 2) {
                    $sorted = [];
                    try {
                        $split = $this->splitBundle($orderId, $doc, $userId, 'system', $ocr);
                        $sorted = $split['sorted'] ?? [];
                        $isSplit = $split['children'] !== [];
                        if ($split['ok'] && $split['summary'] !== '') {
                            $pageRange = $split['summary'];
                        }
                        if ($split['ok']) {
                            $this->readLabSections($orderId, $split['children']);
                        }
                        if ($split['ok'] && $split['children'] !== []) {
                            $parseSummary = 'حزمة اتقسمت لـ ' . $split['sections'] . ' أقسام';
                            $actionRequired = $split['undecided'] > 0 ? self::SPLIT_ACTION_REVIEW : self::SPLIT_ACTION_DONE;
                        }
                    } catch (Throwable $e) { // the bundle stays one readable document (as before the split existed)
                        error_log('[MI PRO] splitBundle doc #' . $docId . ': ' . get_class($e) . ': ' . $e->getMessage());
                    }
                }
                // a lone lab certificate never stays «الكروكي» (a type the person picked is only warned about)
                if ($ext === 'pdf' && $hasText && !$isSplit) {
                    $lab = $this->checkLabCertificate($orderId, $doc, (string)$ocr['extracted_text'], $forcedType !== null, $userId, $sorted);
                    if ($lab !== null) {
                        $parseSummary .= ' — ' . $lab['note'];
                        $this->docRepo->updateParseStatus($docId, $status, $parseSummary);
                        $actionRequired = $lab['action'];
                    }
                }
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
