<?php
declare(strict_types=1);

namespace MiPro;

/**
 * Runs the as-built drawing reader (tools/drawing_reader/read_drawing.py) on an order's uploaded drawing and keeps the
 * result next to the order's files (<uploads>/wo_<id>/drawing_reader/<time>.json). Compare mode only (owner
 * 2026-12-08): nothing is written to the BOQ, the drawing counts or any other table — DrawingCompare only displays it.
 * Earlier results are never overwritten. Whatever cannot be read gives a plain message, never an exception.
 *
 * HORUS port P1 (docs/horus_asbuilt_port_spec_2026-12-09.md §4): the same drawing is also read by the HORUS pymupdf reader
 * (tools/drawing_reader/horus_extract.py over the copied xc package), saved beside the result as <time>.horus.json.
 * Show only, like HORUS itself (authority 'proposal_only'): its counts are displayed next to the current reader and are
 * never written anywhere else. It runs detached (about a minute and a half on a 7-page drawing with scanned pages): the
 * request does not wait for it, and the file says 'running' until the reader replaces it with 'done' or 'failed'.
 */
final class DrawingReader
{
    public const RESULT_DIR = 'drawing_reader';

    // the local server answers one request at a time: the whole read has one time budget
    private const FILE_TIMEOUT_SECONDS = 60;
    private const TOTAL_TIMEOUT_SECONDS = 100;

    /** Suffix of the HORUS reader file beside a result (<time>.json → <time>.horus.json). */
    public const HORUS_SUFFIX = '.horus.json';
    public const HORUS_SCHEMA = 'horus-xc-extract/1';
    // a HORUS read still 'running' after this many seconds is shown as not finished (its process ended without a file)
    private const HORUS_STALE_SECONDS = 900;

    public function __construct(private readonly DocumentRepository $docs, private readonly string $rootDir)
    {
    }

    /** @var array<string, bool> interpreter => the probe imports work (one probe per interpreter per request under php -S — no static survives
     *  between its requests — and per run in the CLI) */
    private static array $pyMuPdfProbe = [];

    /** @var list<string>|null the candidate list of pythonCandidates(), built once per request under php -S (per run in the CLI; batch 25 L1) */
    private static ?array $candidateCache = null;

    /**
     * Batch 25 L3: what a Python must import to read a PDF here — PyMuPDF (fitz) and, for scripts/extract_pdf.py (the
     * scanned-page OCR and the warehouse grid), Pillow (PIL) and numpy.
     */
    public const PROBE_IMPORTS = 'import fitz, PIL, numpy';

    /**
     * Batch 25 L2: the probe's time limit (seconds). The live server is one php -S process: a Python that hangs on import
     * would freeze every request, so a probe past this is killed and counts as «no PyMuPDF».
     */
    public const PROBE_TIMEOUT_SECONDS = 8.0;

    /**
     * The Python that has PyMuPDF — the ONE resolver of every reader that runs Python on a PDF (this class, OcrService):
     * MIPRO_READER_PYTHON, else the reader's own venv (tools/drawing_reader/SOURCE.md), else the pythons on PATH (in PATH
     * order) and the known install folders (%LOCALAPPDATA%\Programs\Python\Python3*). A candidate counts only when
     * PROBE_IMPORTS work in it (fitz + PIL + numpy, probed once per request under php -S / per CLI run, with a time limit — batch 25 L2 / L3): a Python without them is skipped (batch 24: since 2026-12-09
     * 18:15 the first python on PATH is 3.15 without PyMuPDF, and OCR silently fell back to pdftotext). Null = no Python
     * with PyMuPDF on this machine.
     * `$candidates` / `$probe` are for the tests only (a fixed list, a fake probe), so nothing depends on this machine's
     * PATH order.
     *
     * @param list<string>|null $candidates
     * @param (callable(string): bool)|null $probe
     */
    public static function pythonPath(?array $candidates = null, ?callable $probe = null): ?string
    {
        $probe ??= self::hasPyMuPdf(...);
        foreach ($candidates ?? self::pythonCandidates() as $path) {
            $path = trim((string)$path);
            if ($path !== '' && is_file($path) && $probe($path)) {
                return $path;
            }
        }
        return null;
    }

    /**
     * The interpreters pythonPath() tries, in order (duplicates and the Windows Store alias stub removed).
     *
     * @return list<string>
     */
    public static function pythonCandidates(): array
    {
        return self::$candidateCache ??= self::buildPythonCandidates();
    }

    /** @return list<string> pythonCandidates() without the per-process cache (`where python` + the install folders) */
    private static function buildPythonCandidates(): array
    {
        $list = [trim((string)getenv('MIPRO_READER_PYTHON'))];
        $home = trim((string)getenv('USERPROFILE'));
        if ($home !== '') {
            $list[] = $home . '/.venvs/maqawelona/Scripts/python.exe';
        }
        $found = @shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where python 2>NUL' : 'command -v python3 python 2>/dev/null');
        foreach (preg_split('/\R/', (string)$found) ?: [] as $line) {
            $list[] = trim($line);
        }
        $local = trim((string)getenv('LOCALAPPDATA'));
        if ($local === '' && $home !== '') {
            $local = $home . '/AppData/Local';
        }
        if ($local !== '') {
            $installed = glob($local . '/Programs/Python/Python3*/python.exe') ?: [];
            rsort($installed, SORT_NATURAL);
            array_push($list, ...$installed);
        }
        $out = [];
        foreach ($list as $path) {
            $key = strtolower(str_replace('\\', '/', $path));
            if ($path === '' || isset($out[$key]) || str_contains($key, '/windowsapps/')) {
                continue;
            }
            $out[$key] = $path;
        }
        return array_values($out);
    }

    /**
     * Whether PROBE_IMPORTS (fitz + PIL + numpy) work in this interpreter (isolated mode, no shell, at most
     * PROBE_TIMEOUT_SECONDS); cached per request under php -S (per run in the CLI).
     */
    public static function hasPyMuPdf(string $python): bool
    {
        $key = strtolower(str_replace('\\', '/', $python));
        return self::$pyMuPdfProbe[$key] ??= self::probe($python);
    }

    /**
     * Runs `python -I -B -c $code` and tells whether it exited 0 within `$timeout` seconds (batch 25 L2). The output goes
     * to the null device (nothing to read, so no pipe can fill and block); the process is polled and killed past the
     * limit — a timeout = false, like a failed import.
     */
    public static function probe(string $python, string $code = self::PROBE_IMPORTS, float $timeout = self::PROBE_TIMEOUT_SECONDS): bool
    {
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $proc = @proc_open([$python, '-I', '-B', '-c', $code], [0 => ['pipe', 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
        if (!is_resource($proc)) {
            return false;
        }
        fclose($pipes[0]);
        $deadline = microtime(true) + max(0.1, $timeout);
        while (($status = proc_get_status($proc))['running'] && microtime(true) < $deadline) {
            usleep(20000);
        }
        if ($status['running']) {
            proc_terminate($proc);
            proc_close($proc);
            error_log('python probe timed out after ' . $timeout . ' s: ' . $python);
            return false;
        }
        proc_close($proc);
        return $status['exitcode'] === 0;
    }

    /**
     * Reads every uploaded drawing PDF of the order and saves one result: the newest drawing that has the summary table,
     * else the one with the most segments.
     *
     * @param array<string, mixed> $order
     * @return array{ok:bool, message:string}
     */
    public function read(array $order): array
    {
        $orderId = (int)$order['id'];
        $drawings = $this->readableDrawings($orderId);
        if ($drawings === []) {
            return ['ok' => false, 'message' => 'ما اتقراش: ارفع المخطط (كروكي PDF) في المستندات الأول.'];
        }
        $python = self::pythonPath();
        if ($python === null) {
            return ['ok' => false, 'message' => 'ما اتقراش: برنامج قراءة المخطط مش متاح على الجهاز ده.'];
        }

        $best = null;
        $bestScore = 0;
        $bestDoc = null;
        $failed = false;
        $otherOrder = '';
        $deadline = microtime(true) + self::TOTAL_TIMEOUT_SECONDS;
        foreach ($drawings as $doc) {
            $seconds = min(self::FILE_TIMEOUT_SECONDS, $deadline - microtime(true));
            if ($seconds < 1) {
                $failed = true;
                break;
            }
            $data = $this->runReader($python, $this->docs->getFilePath($doc), $seconds);
            if ($data === false) {
                $failed = true;
                continue;
            }
            if ($data === null) {
                continue;
            }
            // the order number printed on the drawing; 000000000 = none found
            $printed = (string)($data['identity']['work_order'] ?? '');
            if ($printed !== '' && $printed !== '000000000' && $printed !== (string)$order['wo_number']) {
                $otherOrder = $printed;
                continue;
            }
            $data['identity']['work_order'] = (string)$order['wo_number'];
            $summary = $data['network_summary'] ?? [];
            // drawings come newest first: among those with the summary table the newest version wins
            $score = is_array($summary['length_table'] ?? null) ? 1000000 : (int)($summary['total_segments'] ?? 0);
            if ($score > $bestScore) {
                [$best, $bestScore, $bestDoc] = [$data, $score, $doc];
            }
        }
        if ($best === null) {
            return ['ok' => false, 'message' => match (true) {
                $otherOrder !== '' => 'ما اتقراش: المخطط المرفوع مكتوب عليه أمر تاني (' . $otherOrder . ').',
                $failed            => 'ما اتقراش: القراءة فشلت أو أخدت وقت أطول من اللازم. جرّب تاني.',
                default            => 'ما اتقراش: المخطط المرفوع مش رسم متجه (PDF مصوّر أو كروكي يدوي)، أو مفيهوش مقاسات.',
            }];
        }

        $best['mipro'] = [
            'document_id'   => (int)$bestDoc['id'],
            'original_name' => (string)$bestDoc['original_name'],
            'read_at'       => date('Y-m-d H:i'),
        ];
        $dir = $this->docs->orderDir($orderId) . DIRECTORY_SEPARATOR . self::RESULT_DIR;
        $json = json_encode($best, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $name = date('Ymd_His') . '_' . bin2hex(random_bytes(2)) . '.json';
        if ($json === false || (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir))
            || file_put_contents($dir . DIRECTORY_SEPARATOR . $name, $json) === false) {
            return ['ok' => false, 'message' => 'اتقرا المخطط بس النتيجة ما اتحفظتش.'];
        }
        $horus = $this->startHorus($python, $this->docs->getFilePath($bestDoc), $dir . DIRECTORY_SEPARATOR . substr($name, 0, -5) . self::HORUS_SUFFIX)
            ? ' والقارئ الجديد شغال عليه في الخلفية (حوالي دقيقة ونص)، وأرقامه بتظهر جنب القارئ الحالي لما يخلص.'
            : '';
        return ['ok' => true, 'message' => 'اتقرا المخطط «' . $bestDoc['original_name'] . '». المقارنة للعرض بس، والمقايسة ما اتغيرتش.' . $horus];
    }

    /**
     * Starts the HORUS reader on the chosen drawing, detached (the request returns at once). A placeholder marks it
     * 'running'; horus_extract.py replaces the file in one rename with its result or its failure. Nothing else is written.
     */
    private function startHorus(string $python, string $pdfPath, string $target): bool
    {
        $script = $this->rootDir . '/tools/drawing_reader/horus_extract.py';
        $placeholder = json_encode(['schema' => self::HORUS_SCHEMA, 'status' => 'running', 'started_at' => date('Y-m-d H:i:s')]);
        if (!is_file($script) || $placeholder === false || file_put_contents($target, $placeholder) === false) {
            return false;
        }
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        // -I / -B and no shell, as runReader. The handle is left open on purpose: without proc_close PHP does not wait for it.
        $process = @proc_open(
            [$python, '-I', '-B', $script, $pdfPath, '--out', $target],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true, 'create_process_group' => true]
        );
        if (!is_resource($process)) {
            file_put_contents($target, json_encode(['schema' => self::HORUS_SCHEMA, 'status' => 'failed', 'error' => 'ما اشتغلش']));
            return false;
        }
        return true;
    }

    /**
     * The HORUS reader file beside the result latest() shows (same <time> name), or null when there is none (an older
     * result, or the shared reader_cache). status: done (data = the reader's output) / running / failed / stale.
     *
     * @param array<string, mixed> $order
     * @return array{status:string, started_at:string, error:string, data:array<string, mixed>|null}|null
     */
    public function latestHorus(array $order): ?array
    {
        $file = $this->latestFile($order)[0];
        if ($file === null) {
            return null;
        }
        $path = substr($file, 0, -5) . self::HORUS_SUFFIX;
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string)file_get_contents($path), true);
        if (!is_array($data) || ($data['schema'] ?? '') !== self::HORUS_SCHEMA) {
            return null;
        }
        $status = (string)($data['status'] ?? '');
        $started = (string)($data['started_at'] ?? '');
        if ($status === 'running' && ($started === '' || time() - (int)strtotime($started) > self::HORUS_STALE_SECONDS)) {
            $status = 'stale';
        }
        $done = $status === 'done' && is_array($data['extraction']['observations'] ?? null);
        return [
            'status'     => $done ? 'done' : ($status === 'done' ? 'failed' : $status),
            'started_at' => $started,
            'error'      => (string)($data['error'] ?? ''),
            'data'       => $done ? $data : null,
        ];
    }

    /**
     * HORUS port P8 (spec §2.10): the newest finished new-reader result of ANOTHER drawing document of the order than the one
     * the latest result read (a drawing still attached), for DrawingRevisions::compare(); null when the order has none.
     *
     * @param array<string, mixed> $order
     * Only a result of the same wrapper version (extract_version) counts, so a change of the reader never shows as a change
     * of the drawing.
     *
     * @return array{document_id:int, data:array<string, mixed>, name:string, uploaded_at:string, read_at:string}|null
     */
    public function previousHorus(array $order): ?array
    {
        [$latest, $latestData] = $this->latestFile($order);
        if ($latest === null) {
            return null;
        }
        $current = (int)($latestData['mipro']['document_id'] ?? 0);
        $currentHorus = json_decode((string)@file_get_contents(substr($latest, 0, -5) . self::HORUS_SUFFIX), true);
        $version = is_array($currentHorus) ? (string)($currentHorus['extract_version'] ?? '') : '';
        if ($version === '') {
            return null;   // a result from before the wrapper carried its version: nothing to compare like with like
        }
        $docs = array_column($this->docs->listByOrder((int)$order['id']), null, 'id');
        $present = array_map('intval', array_keys($docs));
        $files = glob(dirname($latest) . DIRECTORY_SEPARATOR . '*' . self::HORUS_SUFFIX) ?: [];
        rsort($files);
        foreach ($files as $path) {
            $result = substr($path, 0, -strlen(self::HORUS_SUFFIX)) . '.json';
            if ($result === $latest || !is_file($result)) {
                continue;
            }
            $meta = json_decode((string)file_get_contents($result), true);
            $doc = (int)($meta['mipro']['document_id'] ?? 0);
            if (!is_array($meta) || ($meta['schema'] ?? '') !== DrawingCompare::SCHEMA || $doc === $current || !in_array($doc, $present, true)) {
                continue;
            }
            $data = json_decode((string)file_get_contents($path), true);
            if (is_array($data) && ($data['schema'] ?? '') === self::HORUS_SCHEMA && ($data['status'] ?? '') === 'done'
                && is_array($data['extraction']['observations'] ?? null) && (string)($data['extract_version'] ?? '') === $version) {
                return ['document_id' => $doc, 'data' => $data, 'name' => (string)($docs[$doc]['original_name'] ?? ''),
                    'uploaded_at' => (string)($docs[$doc]['created_at'] ?? ''), 'read_at' => (string)($meta['mipro']['read_at'] ?? '')];
            }
        }
        return null;
    }

    /**
     * The newest saved result of the order, else the older shared cache (storage/reader_cache/<wo_number>.json).
     *
     * @param array<string, mixed> $order
     * @return array<string, mixed>|null
     */
    public function latest(array $order): ?array
    {
        return $this->latestFile($order)[1] ?? DrawingCompare::loadReaderCache((string)$order['wo_number']);
    }

    /**
     * The drawings the reader can read: active documents of type sketch, a PDF whose file exists, identical copies once.
     *
     * @return list<array<string, mixed>>
     */
    public function readableDrawings(int $orderId): array
    {
        $drawings = [];
        foreach ($this->docs->withoutIdenticalCopies($this->docs->listByOrder($orderId))['documents'] as $doc) {
            if (($doc['doc_type'] ?? '') === 'sketch'
                && strtolower(pathinfo((string)$doc['stored_name'], PATHINFO_EXTENSION)) === 'pdf'
                && is_file($this->docs->getFilePath($doc))) {
                $drawings[] = $doc;
            }
        }
        return $drawings;
    }

    /**
     * Batch 27b (review M-2): the drawing table «تمديد» V-23 compares, and whether it may BLOCK approval: `sole` only when the
     * table comes from the saved reader result of the order's ONE active drawing document and that result read exactly that
     * document. Counted like read() picks its drawings (review L-1 of 01c16c1c): doc_type sketch, a PDF whose file exists,
     * identical copies once (readableDrawings) — a JPG sketch or a missing file is not a second drawing. The reader cache (not tied to a document) or a result next
     * to a second drawing gives the table with `sole` = false (a warning only).
     *
     * @param array<string, mixed> $order
     * Batch 31 (review M2): `drawing_ids` = the ids of those drawings, for the «تمديد» table read under a scanned sketch
     * (RulesEngine::scannedCableTableSole — the same count).
     *
     * @return array{length_table: array<string, mixed>|null, document_id: int, drawings: int, drawing_ids: list<int>, sole: bool, source: string}
     */
    public function tableAuthority(array $order): array
    {
        [$file, $data] = $this->latestFile($order);
        $source = $file !== null ? 'result' : '';
        if ($data === null) {
            $data = DrawingCompare::loadReaderCache((string)($order['wo_number'] ?? ''));
            $source = $data !== null ? 'cache' : '';
        }
        $drawings = $this->readableDrawings((int)$order['id']);
        $docId = $source === 'result' ? (int)($data['mipro']['document_id'] ?? 0) : 0;
        $table = $data['network_summary']['length_table'] ?? null;
        return [
            'length_table' => is_array($table) ? $table : null,
            'document_id'  => $docId,
            'drawings'     => count($drawings),
            'drawing_ids'  => array_map(static fn(array $d): int => (int)$d['id'], $drawings),
            'sole'         => $source === 'result' && count($drawings) === 1 && $docId > 0 && (int)$drawings[0]['id'] === $docId,
            'source'       => $source,
        ];
    }

    /**
     * The newest saved result file of the order and its data, or [null, null].
     *
     * @param array<string, mixed> $order
     * @return array{0: string|null, 1: array<string, mixed>|null}
     */
    private function latestFile(array $order): array
    {
        $files = glob($this->docs->orderDir((int)$order['id']) . DIRECTORY_SEPARATOR . self::RESULT_DIR . DIRECTORY_SEPARATOR . '*.json') ?: [];
        rsort($files);
        // a result read from a drawing that was since deleted is not shown
        // batch 30 (review L4): a result read from a bundle that was later split is not the drawing's (its sections are)
        $present = $files === [] ? [] : array_map('intval', array_column(array_filter($this->docs->listByOrder((int)$order['id']),
            static fn(array $d): bool => (string)($d['parse_status'] ?? '') !== 'split'), 'id'));
        foreach ($files as $file) {
            // the reader's other files beside a result: <time>.horus.json, the viewer's <time>.page<N>.json (P4)
            if (str_ends_with($file, self::HORUS_SUFFIX) || preg_match('/\.page\d+\.json$/', $file) === 1) {
                continue;
            }
            $data = json_decode((string)file_get_contents($file), true);
            if (is_array($data) && ($data['schema'] ?? '') === DrawingCompare::SCHEMA
                && in_array((int)($data['mipro']['document_id'] ?? 0), $present, true)) {
                return [$file, $data];
            }
        }
        return [null, null];
    }

    /**
     * HORUS port P4 (spec §2.9): one page of the drawing the latest result read, for the order page's viewer — the page as a
     * PNG and its colored cable paths in the reader's display coordinates (tools/drawing_reader/render_page.py). Rendered once
     * and kept beside the result (<time>.page<N>.png / <time>.page<N>.json); nothing else is written. Show only.
     *
     * @param array<string, mixed> $order
     * @return array{ok:bool, message:string, png:string, meta:array<string, mixed>|null}
     */
    public function pageView(array $order, int $page): array
    {
        $fail = static fn(string $m): array => ['ok' => false, 'message' => $m, 'png' => '', 'meta' => null];
        [$file, $data] = $this->latestFile($order);
        if ($file === null || $page < 1 || $page > 40) {
            return $fail('مفيش قراءة للمخطط، أو الصفحة مش موجودة.');
        }
        $base = substr($file, 0, -5) . '.page' . $page;
        [$png, $json] = [$base . '.png', $base . '.json'];
        if (!is_file($png) || !is_file($json)) {
            $doc = $this->docs->findById((int)$order['id'], (int)($data['mipro']['document_id'] ?? 0));
            $python = self::pythonPath();
            $script = $this->rootDir . '/tools/drawing_reader/render_page.py';
            if ($doc === null || !is_file($this->docs->getFilePath($doc)) || $python === null || !is_file($script)) {
                return $fail('ملف المخطط أو برنامج العرض مش متاح.');
            }
            $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $process = proc_open(
                [$python, '-I', '-B', $script, $this->docs->getFilePath($doc), '--page', (string)$page, '--png', $png, '--json', $json],
                [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
                $pipes
            );
            if (!is_resource($process)) {
                return $fail('ما اترسمتش الصفحة.');
            }
            $deadline = microtime(true) + 40;
            while (($status = proc_get_status($process))['running'] && microtime(true) < $deadline) {
                usleep(100000);
            }
            if ($status['running']) {
                proc_terminate($process);
            }
            proc_close($process);
            if (!is_file($png) || !is_file($json)) {
                return $fail('ما اترسمتش الصفحة (الصفحة مش موجودة في المخطط أو القراءة أخدت وقت طويل).');
            }
        }
        $meta = json_decode((string)file_get_contents($json), true);
        if (!is_array($meta) || ($meta['schema'] ?? '') !== 'mipro-drawing-page/1') {
            return $fail('ملف الصفحة مش سليم.');
        }
        return ['ok' => true, 'message' => '', 'png' => $png, 'meta' => $meta];
    }

    /**
     * Batch 27 (migration 082): the reader's result of ONE drawing PDF, read now and saved nowhere (read only). null = no
     * Python with PyMuPDF, the reader failed / timed out, or it found nothing.
     *
     * @return array<string, mixed>|null
     */
    public function readDocument(string $pdfPath, float $seconds = self::FILE_TIMEOUT_SECONDS): ?array
    {
        $python = self::pythonPath();
        if ($python === null || !is_file($pdfPath)) {
            return null;
        }
        $data = $this->runReader($python, $pdfPath, $seconds);
        return is_array($data) ? $data : null;
    }

    /** @return array<string, mixed>|false|null the reader's JSON; null when it found nothing; false when it failed */
    private function runReader(string $python, string $pdfPath, float $seconds): array|false|null
    {
        $out = tempnam(sys_get_temp_dir(), 'mipro_dr');
        $err = tempnam(sys_get_temp_dir(), 'mipro_dr');
        if ($out === false || $err === false) {
            return false;
        }
        try {
            // -I: no user site / environment hooks; -B: no __pycache__ in the code folder; no shell (argument array)
            $process = proc_open(
                [$python, '-I', '-B', $this->rootDir . '/tools/drawing_reader/read_drawing.py', $pdfPath],
                [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
                $pipes
            );
            if (!is_resource($process)) {
                return false;
            }
            fclose($pipes[0]);
            $deadline = microtime(true) + $seconds;
            while (($status = proc_get_status($process))['running'] && microtime(true) < $deadline) {
                usleep(100000);
            }
            if ($status['running']) {
                proc_terminate($process);
                proc_close($process);
                error_log('drawing reader timed out on ' . basename($pdfPath));
                return false;
            }
            proc_close($process);
            if ($status['exitcode'] !== 0) {
                error_log('drawing reader failed on ' . basename($pdfPath) . ': ' . substr((string)file_get_contents($err), -500));
                return false;
            }
            $data = json_decode((string)file_get_contents($out), true);
            if (!is_array($data) || ($data['schema'] ?? '') !== DrawingCompare::SCHEMA) {
                return null;
            }
            $summary = $data['network_summary'] ?? [];
            return (int)($summary['total_segments'] ?? 0) > 0 || is_array($summary['length_table'] ?? null) ? $data : null;
        } finally {
            @unlink($out);
            @unlink($err);
        }
    }
}
