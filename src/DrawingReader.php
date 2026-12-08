<?php
declare(strict_types=1);

namespace MiPro;

/**
 * Runs the as-built drawing reader (tools/drawing_reader/read_drawing.py) on an order's uploaded drawing and keeps the
 * result next to the order's files (<uploads>/wo_<id>/drawing_reader/<time>.json). Compare mode only (owner
 * 2026-12-08): nothing is written to the BOQ, the drawing counts or any other table — DrawingCompare only displays it.
 * Earlier results are never overwritten. Whatever cannot be read gives a plain message, never an exception.
 */
final class DrawingReader
{
    public const RESULT_DIR = 'drawing_reader';

    // the local server answers one request at a time: the whole read has one time budget
    private const FILE_TIMEOUT_SECONDS = 60;
    private const TOTAL_TIMEOUT_SECONDS = 100;

    public function __construct(private readonly DocumentRepository $docs, private readonly string $rootDir)
    {
    }

    /** The Python that has pymupdf: MIPRO_READER_PYTHON, else the reader's own venv (tools/drawing_reader/SOURCE.md). */
    public static function pythonPath(): ?string
    {
        $candidates = [trim((string)getenv('MIPRO_READER_PYTHON'))];
        $home = trim((string)getenv('USERPROFILE'));
        if ($home !== '') {
            $candidates[] = $home . '/.venvs/maqawelona/Scripts/python.exe';
        }
        foreach ($candidates as $path) {
            if ($path !== '' && is_file($path)) {
                return $path;
            }
        }
        return null;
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
        $drawings = [];
        foreach ($this->docs->withoutIdenticalCopies($this->docs->listByOrder($orderId))['documents'] as $doc) {
            if (($doc['doc_type'] ?? '') === 'sketch'
                && strtolower(pathinfo((string)$doc['stored_name'], PATHINFO_EXTENSION)) === 'pdf'
                && is_file($this->docs->getFilePath($doc))) {
                $drawings[] = $doc;
            }
        }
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
        return ['ok' => true, 'message' => 'اتقرا المخطط «' . $bestDoc['original_name'] . '». المقارنة للعرض بس، والمقايسة ما اتغيرتش.'];
    }

    /**
     * The newest saved result of the order, else the older shared cache (storage/reader_cache/<wo_number>.json).
     *
     * @param array<string, mixed> $order
     * @return array<string, mixed>|null
     */
    public function latest(array $order): ?array
    {
        $files = glob($this->docs->orderDir((int)$order['id']) . DIRECTORY_SEPARATOR . self::RESULT_DIR . DIRECTORY_SEPARATOR . '*.json') ?: [];
        rsort($files);
        // a result read from a drawing that was since deleted is not shown
        $present = $files === [] ? [] : array_map('intval', array_column($this->docs->listByOrder((int)$order['id']), 'id'));
        foreach ($files as $file) {
            $data = json_decode((string)file_get_contents($file), true);
            if (is_array($data) && ($data['schema'] ?? '') === DrawingCompare::SCHEMA
                && in_array((int)($data['mipro']['document_id'] ?? 0), $present, true)) {
                return $data;
            }
        }
        return DrawingCompare::loadReaderCache((string)$order['wo_number']);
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
