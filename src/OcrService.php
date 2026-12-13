<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * Task 8: OCR & Sketch PDF/Image Reader.
 * - Uses Tesseract OCR (ara+eng) if installed on the host for scanned images.
 * - Uses pdftotext if installed, plus a built-in pure-PHP PDF stream text extractor (FlateDecode) for digital PDFs.
 * - Detects WO number, WO type (402/430/450...), contract item codes (D-01...), and lengths/quantities.
 * - Supports manual review/correction of extracted OCR text.
 */
final class OcrService
{
    /**
     * @param (\Closure(): ?string)|null $pythonResolver the Python with PyMuPDF; default DrawingReader::pythonPath() (the one
     *        resolver of the readers, batch 24). Injected by the tests only (a fixed candidate list / a fake probe).
     */
    public function __construct(private readonly PDO $pdo, private readonly ?\Closure $pythonResolver = null)
    {
    }

    /** The Python that runs scripts/extract_pdf.py; null = none has PyMuPDF (the reading then carries PYMUPDF_MISSING). */
    private function pythonPath(): ?string
    {
        // isset(): a reader built without its constructor (tests/team/warehouse_172.php, ReflectionClass::newInstanceWithoutConstructor)
        // has the promoted readonly property UNINITIALIZED — reading it would be a fatal error; the DI hook stays as it is
        $py = isset($this->pythonResolver) ? ($this->pythonResolver)() : DrawingReader::pythonPath();
        if ($py === null) {
            $this->pyMuPdfMissing = true;
        }
        return $py;
    }

    /**
     * The OCR results of the order's ACTIVE documents (decision D5, owner 2026-12-10: a soft-deleted attachment was deleted on
     * purpose — prepare / auto-prepare / the suggestions read only what is attached now), newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listByOrder(int $workOrderId): array
    {
        // batch 30: a bundle that was split ('split') is read through its sections only, and a section is read only when
        // its kind is a reader kind (DocumentRepository::READER_KINDS) — so no page is read twice and an undecided or
        // non-reader section is never read. A document that is not a section (parent_doc_id NULL) is read as before.
        $sections = DocumentRepository::splitReady($this->pdo)
            ? " AND d.parse_status <> 'split' AND (d.parent_doc_id IS NULL OR d.doc_type IN ('" . implode("','", DocumentRepository::READER_KINDS) . "'))"
            : '';
        $stmt = $this->pdo->prepare("
            SELECT o.*, d.original_name, d.doc_type
            FROM wo_ocr_results o
            INNER JOIN wo_documents d ON d.id = o.document_id AND d.deleted_at IS NULL{$sections}
            WHERE o.work_order_id = :wo_id
            ORDER BY o.created_at DESC, o.id DESC
        ");
        $stmt->execute([':wo_id' => $workOrderId]);
        return $stmt->fetchAll();
    }

    /**
     * Batch 30: the newest reading of one document (engine, text, confidence), or null — the stored text a bundle is
     * split from (IntakeService::splitBundle never reads the file again).
     *
     * @return array<string, mixed>|null
     */
    public function latestForDocument(int $workOrderId, int $docId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM wo_ocr_results WHERE work_order_id = :wo AND document_id = :d ORDER BY id DESC LIMIT 1');
        $st->execute([':wo' => $workOrderId, ':d' => $docId]);
        $row = $st->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * Batch 30: the reading of one section of a split bundle — the pages' text already read for the bundle, saved as the
     * section document's own reading through the normal save (detectEntities runs on that slice only).
     *
     * @return array<string, mixed>
     */
    public function saveSectionText(int $workOrderId, int $docId, string $engine, string $text, int $confidence): array
    {
        return $this->saveResult($workOrderId, $docId, $engine, $text, $confidence);
    }

    /** Batch 32 (G1): the note a sketch section's parse_summary gets once it was read again from its own cut file. */
    public const SECTION_REREAD_NOTE = 'اتقرا تاني من ملف القسم';

    /** Batch 32 (G1): the audit event of that re-read (before = the old reading's engine, after = the new one). */
    public const SECTION_REREAD_EVENT = 'ocr.section_reread';

    /**
     * Batch 32 (G1, exit test round 2 on 262003121): a sketch SECTION whose reading is a slice of a bundle read before
     * batch 31 — a scanned page («(OCR:» in its header) with neither the table block of scripts/asbuilt_table.py
     * (SCANNED_TABLE_HEADER, reader D) nor the line between the two OCR engines (OCR_ENGINE_SEPARATOR): its labels read by
     * both engines are summed twice (111.4 m asphalt for 60.2) and its printed table never counts. Never stale: a document
     * that is not a sketch section, a reading the employee verified by hand (manual-verified), a section already read
     * again from its file (SECTION_REREAD_NOTE — no loop when the machine cannot give the block), a vector page.
     *
     * @param array<string, mixed> $doc wo_documents row
     * @param array<string, mixed>|null $reading its newest reading (latestForDocument)
     */
    public static function sketchReadingStale(array $doc, ?array $reading): bool
    {
        if (($doc['parent_doc_id'] ?? null) === null || (string)($doc['doc_type'] ?? '') !== 'sketch' || !empty($doc['deleted_at'])
            || str_contains((string)($doc['parse_summary'] ?? ''), self::SECTION_REREAD_NOTE) || $reading === null
            || str_starts_with((string)($reading['engine'] ?? ''), 'manual-verified')) {
            return false;
        }
        $text = (string)($reading['extracted_text'] ?? '');
        if (str_contains($text, self::SCANNED_TABLE_HEADER) || str_contains($text, self::OCR_ENGINE_SEPARATOR)) {
            return false;
        }
        return preg_match('/^--- PAGE \d+ \(OCR:/m', $text) === 1;
    }

    /**
     * Batch 32 (G1): reads again, from its own cut PDF, every sketch section of the order whose reading is stale
     * (sketchReadingStale) — readDocument (scripts/extract_pdf.py: OCR of each engine apart + the D table block), saved the
     * normal way (the old reading archived first, saveResult), the section's parse_summary noted (SECTION_REREAD_NOTE) and
     * one audit event. Only a reading with text replaces the old one (no Python / no text: the old reading stays and the
     * next run tries again). Called after «أعد التقسيم», after «حدّد النوع» → كروكي and by every preparation
     * (BoqPreparationService::parsePendingDocuments). Never a bundle, never a reading verified by hand.
     *
     * @param list<int>|null $onlyDocIds the sections to look at (null = every sketch section of the order)
     * @param (\Closure(array<string, mixed>, string): array{engine:string, text:string, confidence:int, warning?:string})|null $reader
     *        the reader (tests only); default readDocument
     * @return list<int> the sections read again
     */
    public function rereadStaleSketchSections(int $workOrderId, DocumentRepository $docRepo, ?array $onlyDocIds = null, ?int $userId = null,
        string $actorRole = 'system', ?\Closure $reader = null): array
    {
        // review LOW-4: never on a locked order (approved, a version in wo_versions, a certificate / invoice / collection —
        // WorkOrderRepository::lockedOrder, the one test): its readings stay as they were delivered
        if (!DocumentRepository::splitReady($this->pdo) || WorkOrderRepository::lockedOrder($this->pdo, $workOrderId)) {
            return [];
        }
        $st = $this->pdo->prepare("SELECT * FROM wo_documents WHERE work_order_id = :wo AND deleted_at IS NULL AND parent_doc_id IS NOT NULL AND doc_type = 'sketch' ORDER BY id");
        $st->execute([':wo' => $workOrderId]);
        $done = [];
        foreach ($st->fetchAll() as $doc) {
            $docId = (int)$doc['id'];
            if ($onlyDocIds !== null && !in_array($docId, $onlyDocIds, true)) {
                continue;
            }
            $old = $this->latestForDocument($workOrderId, $docId);
            $path = $docRepo->getFilePath($doc);
            if (!self::sketchReadingStale($doc, $old) || !is_file($path)) {
                continue;
            }
            $read = $reader !== null ? $reader($doc, $path) : $this->readDocument($doc, $path);
            // review M-1: only a reading of the batch-31 reader is taken — an OCR page («(OCR:») with the second engine on its
            // own line or the table printed under the sketch; anything else (a pdftotext-only text, an empty or failed
            // read) keeps the old reading and writes no SECTION_REREAD_NOTE (the next prepare may try again)
            if (!self::sectionRereadUsable((string)($read['text'] ?? ''))) {
                continue;
            }
            $this->saveResult($workOrderId, $docId, (string)$read['engine'], (string)$read['text'], (int)$read['confidence']);
            $summary = trim((string)($doc['parse_summary'] ?? ''));
            $this->pdo->prepare('UPDATE wo_documents SET parse_summary = :ps WHERE id = :id AND work_order_id = :wo')
                ->execute([':ps' => ($summary !== '' ? $summary . ' — ' : '') . self::SECTION_REREAD_NOTE, ':id' => $docId, ':wo' => $workOrderId]);
            $text = (string)$read['text'];
            (new AuditLogger($this->pdo))->log($workOrderId, self::SECTION_REREAD_EVENT, $userId, $actorRole,
                ['document_id' => $docId, 'engine' => (string)($old['engine'] ?? '')],
                ['document_id' => $docId, 'engine' => (string)$read['engine'], 'table_block' => str_contains($text, self::SCANNED_TABLE_HEADER),
                    'engine_separator' => str_contains($text, self::OCR_ENGINE_SEPARATOR)],
                'قسم الكروكي «' . (string)$doc['original_name'] . '» اتقرا تاني من ملفه (قارئ الدفعة 31: الجدول + كل محرك لوحده)');
            $done[] = $docId;
        }
        return $done;
    }

    /** Review M-1: a re-read of a sketch section is kept only when it carries the batch-31 reader's marks. */
    public static function sectionRereadUsable(string $text): bool
    {
        return str_contains($text, '(OCR:') && (str_contains($text, self::OCR_ENGINE_SEPARATOR) || str_contains($text, self::SCANNED_TABLE_HEADER));
    }

    /**
     * Quick read-only PDF entity peek before creating a work order (used by /orders/intake).
     *
     * @return array{wo_number:?string,wo_type:?string,items:array<int,array<string,string>>}
     */
    public function peekPdfEntities(string $filePath): array
    {
        $pyRes = $this->extractWithPyMuPdf($filePath);
        $text = is_array($pyRes) ? trim((string)($pyRes['text'] ?? '')) : '';
        if ($text === '') {
            $text = $this->extractTextFromPdfNative($filePath);
        }
        return $this->detectEntities($text);
    }

    /**
     * Runs OCR / text extraction on a stored document and saves the result.
     *
     * @param array<string, mixed> $doc
     * @return array<string, mixed>
     */
    public function processDocument(int $workOrderId, array $doc, string $filePath): array
    {
        $read = $this->readDocument($doc, $filePath);
        return $this->saveResult($workOrderId, (int)$doc['id'], $read['engine'], $read['text'], $read['confidence'])
            + ['warning' => $read['warning']];
    }

    /**
     * The warning a reading carries (in its engine, shown as «المحرك» on the documents tab and in the parse summary) when no
     * Python with PyMuPDF is on the machine (DrawingReader::pythonPath): the PDF / image was read without the page reader
     * and OCR (pdftotext / the PHP extractor / Tesseract only) — batch 24, never a silent downgrade.
     */
    public const PYMUPDF_MISSING = 'القارئ ناقص PyMuPDF';

    /**
     * Reads a stored document (text extraction / OCR) WITHOUT saving it: what processDocument saves. Also used by
     * migration 079 (batch 24) to read one document again into its own OCR row.
     *
     * @param array<string, mixed> $doc
     * @return array{engine:string, text:string, confidence:int, warning:string}
     */
    public function readDocument(array $doc, string $filePath): array
    {
        $this->pyMuPdfMissing = false;
        $ext = strtolower(pathinfo((string)$doc['original_name'], PATHINFO_EXTENSION));
        $engine = 'native';
        $text = '';
        $confidence = 0;

        if ($ext === 'pdf') {
            // 1. Best engine: PyMuPDF (Vector AutoCAD ToUnicode CMaps + automatic Scanned PDF page OCR via Tesseract/WinRT)
            $pyRes = $this->extractWithPyMuPdf($filePath);
            if ($pyRes !== null && trim((string)($pyRes['text'] ?? '')) !== '') {
                $vPages = (int)($pyRes['vector_pages'] ?? 0);
                $sPages = (int)($pyRes['scanned_pages'] ?? 0);
                $oPages = (int)($pyRes['ocr_pages'] ?? 0);
                $ocrEng = trim((string)($pyRes['ocr_engine'] ?? ''));

                if ($vPages > 0 && $oPages > 0) {
                    $engine = 'pymupdf+' . ($ocrEng !== '' ? $ocrEng : 'ocr');
                    $confidence = 88;
                } elseif ($vPages > 0) {
                    $engine = 'pymupdf';
                    $confidence = $sPages === 0 ? 95 : 82;
                } elseif ($oPages > 0) {
                    $engine = 'scanned-' . ($ocrEng !== '' ? $ocrEng : 'ocr');
                    $confidence = 84;
                } else {
                    $engine = 'pymupdf';
                    $confidence = 30;
                }
                $text = trim((string)$pyRes['text']);
            }

            if ($text === '') {
                $pdfToText = $this->findBinary(['pdftotext', 'pdftotext.exe']);
                if ($pdfToText !== null) {
                    $out = $this->runCli([$pdfToText, '-enc', 'UTF-8', $filePath, '-']);
                    if (trim($out) !== '') {
                        $engine = 'pdftotext';
                        $text = trim($out);
                        $confidence = 90;
                    }
                }
            }

            if ($text === '') {
                $nativeText = $this->extractTextFromPdfNative($filePath);
                $engine = 'native-pdf';
                $text = $nativeText;
                $confidence = $nativeText !== '' ? 72 : 15;
            }
        } elseif (in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true)) {
            // Unified image OCR: Tesseract (ara+eng) + Windows WinRT Arabic (ar-SA) fallback
            $pyRes = $this->extractWithPyMuPdf($filePath);
            if ($pyRes !== null && trim((string)($pyRes['text'] ?? '')) !== '') {
                $ocrEng = trim((string)($pyRes['ocr_engine'] ?? 'ocr'));
                $engine = 'image-' . $ocrEng;
                $text = trim((string)$pyRes['text']);
                $confidence = 85;
            } else {
                $tesseract = $this->findBinary([
                    'tesseract',
                    'tesseract.exe',
                    'C:\\Program Files\\Tesseract-OCR\\tesseract.exe',
                ]);

                if ($tesseract !== null) {
                    $out = $this->runCli([$tesseract, $filePath, 'stdout', '-l', 'ara+eng']);
                    if (trim($out) === '') {
                        $out = $this->runCli([$tesseract, $filePath, 'stdout', '-l', 'eng']);
                    }
                    $engine = 'tesseract-ocr';
                    $text = trim($out);
                    $confidence = $text !== '' ? 82 : 20;
                } else {
                    $engine = 'manual-review-needed';
                    $text = '';
                    $confidence = 0;
                }
            }
        }

        $text = $this->appendLabGrid($doc, $filePath, $text); // only a «شهادة مختبر» document of a 2021 order

        $warning = $this->pyMuPdfMissing ? self::PYMUPDF_MISSING : '';
        if ($warning !== '') {
            $engine .= ' · ' . $warning;
        }
        return ['engine' => $engine, 'text' => $text, 'confidence' => $confidence, 'warning' => $warning];
    }

    /** Set by extractWithPyMuPdf / warehouseGridText when no Python with PyMuPDF was found (reset per readDocument). */
    private bool $pyMuPdfMissing = false;

    /**
     * The stored columns of one reading — the same for every writer of wo_ocr_results (saveResult, migration 079):
     * the engine, the text, the detected WO number / type, the items (JSON) and the confidence.
     *
     * @return array{engine:string, extracted_text:string, detected_wo_number:?string, detected_wo_type:?string, extracted_items_json:string|false, confidence:int, items:array<int, array<string, string>>}
     */
    public function resultColumns(string $engine, string $text, int $confidence): array
    {
        $entities = $this->detectEntities($text);
        return [
            'engine'               => $engine,
            'extracted_text'       => $text,
            'detected_wo_number'   => $entities['wo_number'],
            'detected_wo_type'     => $entities['wo_type'],
            // one bad byte in one item must never drop every item of the document (json_encode → false → '')
            'extracted_items_json' => json_encode($entities['items'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'confidence'           => $confidence,
            'items'                => $entities['items'],
        ];
    }

    /**
     * Saves manually edited/verified OCR text and re-runs entity detection.
     *
     * @return array<string, mixed>
     */
    public function saveManualText(int $workOrderId, int $docId, string $text): array
    {
        return $this->saveResult($workOrderId, $docId, 'manual-verified', trim($text), 100);
    }

    /**
     * @return array<string, mixed>
     */
    private function saveResult(int $workOrderId, int $docId, string $engine, string $text, int $confidence): array
    {
        $cols = $this->resultColumns($engine, $text, $confidence);

        // batch 25 M1 (review of batch 24): the old reading of this document is archived in full first (RowArchive,
        // wo_ocr_results_archive — migration 079), then replaced; a reading is never deleted unarchived. One transaction
        // (or the caller's): a failed archive removes nothing.
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            $old = $this->pdo->prepare('SELECT id FROM wo_ocr_results WHERE work_order_id = :wo_id AND document_id = :doc_id ORDER BY id');
            $old->execute([':wo_id' => $workOrderId, ':doc_id' => $docId]);
            $oldIds = $old->fetchAll(PDO::FETCH_COLUMN);
            $archiver = new RowArchive($this->pdo);
            if ($oldIds !== []) {
                $archiver->requireReady('wo_ocr_results'); // no archive table (before 079) = nothing removed, clear message
            }
            $reason = $engine === 'manual-verified'
                ? 'نص OCR مراجع يدوياً للمستند #' . $docId . ' بدل القراءة دي'
                : 'إعادة قراءة المستند #' . $docId . ' (' . $engine . ') بدل القراءة دي';
            $del = $this->pdo->prepare('DELETE FROM wo_ocr_results WHERE id = :id AND work_order_id = :wo_id');
            foreach ($oldIds as $oldId) {
                if ($archiver->archive('wo_ocr_results', (int)$oldId, $workOrderId, $reason) !== null) {
                    $del->execute([':id' => (int)$oldId, ':wo_id' => $workOrderId]);
                }
            }

            $ins = $this->pdo->prepare("
                INSERT INTO wo_ocr_results (
                    work_order_id, document_id, engine, extracted_text,
                    detected_wo_number, detected_wo_type, extracted_items_json, confidence
                ) VALUES (
                    :wo_id, :doc_id, :engine, :text,
                    :wo_num, :wo_type, :items_json, :confidence
                )
            ");
            $ins->execute([
                ':wo_id'      => $workOrderId,
                ':doc_id'     => $docId,
                ':engine'     => $cols['engine'],
                ':text'       => $cols['extracted_text'],
                ':wo_num'     => $cols['detected_wo_number'],
                ':wo_type'    => $cols['detected_wo_type'],
                ':items_json' => $cols['extracted_items_json'],
                ':confidence' => $cols['confidence'],
            ]);
            if ($own) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'engine'             => $engine,
            'extracted_text'     => $text,
            'detected_wo_number' => $cols['detected_wo_number'],
            'detected_wo_type'   => $cols['detected_wo_type'],
            'items'              => $cols['items'],
            'confidence'         => $confidence,
        ];
    }

    /**
     * Detects SEC WO number, WO type, contract item codes (D-01..), and measurements.
     *
     * @return array{wo_number:?string,wo_type:?string,items:array<int, array{code:string,qty:string,context:string}>}
     */
    public function detectEntities(string $text): array
    {
        // Normalize Arabic-Indic digits for reliable regex matching
        $norm = strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        $woNumber = null;
        if (preg_match('/(?:أمر\s*العمل|رقم\s*الأمر|WO\s*(?:NO|#|NUMBER)?)\s*[:#\-]?\s*([0-9]{6,14})/iu', $norm, $m)) {
            $woNumber = $m[1];
        } elseif (preg_match('/(?<!\d)(2[0-9]{7,11})(?!\d)/', $norm, $m)) {
            $woNumber = $m[1];
        }

        $woType = null;
        if (preg_match('/(?:نوع\s*الأمر|WO\s*TYPE|TYPE)\s*[:#\-]?\s*(402|407|410|420|430|434|440|441|450|460|490|804)\b/iu', $norm, $m)) {
            $woType = $m[1];
        } elseif (preg_match('/(?<!\d)(402|407|410|420|430|434|440|441|450|460|490|804)(?!\d)/', $norm, $m)) {
            $woType = $m[1];
        }

        $items = [];

        // the sketch readers (surface segments, SP, crossing pipes, street widths): one static reader, also used to read a
        // stored sketch text again with the current rules (trenchRowsFromOcr, migration 072)
        $items = array_merge($items, self::sketchItems($norm));

        // Balady Excavation Permit Auto-Parser (تصريح أعمال حفر بلدي):
        // Extracts unique permit numbers, detects duplicates, sums permitted lengths, detects milling width & bound contract no.
        $balady = self::parseBaladyPermits($norm);
        if ($balady['contract_no'] !== null) {
            $items[] = [
                'code'    => 'رقم العقد بالمرفق / التصريح',
                'qty'     => $balady['contract_no'] . (in_array($balady['contract_no'], ['4400014765', '4400008652'], true) ? ' (العقد الموحد 2021)' : ' (العقد الموحد 2026)'),
                'context' => 'CONTRACT: ' . $balady['contract_no'],
            ];
        }
        if ($balady['unique_count'] > 0) {
            $dupSuffix = $balady['duplicates'] !== []
                ? (' · مكرر: ' . implode('، ', $balady['duplicates']))
                : '';
            $millText = $balady['max_milling_m'] !== null ? (' · كشط التصريح=' . $balady['max_milling_m'] . 'م') : '';
            $items[] = [
                'code'    => 'تصاريح بلدي للحفر',
                'qty'     => "{$balady['unique_count']} تصريح · {$balady['total_length_m']} م{$millText}{$dupSuffix}",
                'context' => sprintf(
                    'PERMITS: unique=%d, total_m=%.2f, max_mill=%s, dups=%s',
                    $balady['unique_count'],
                    $balady['total_length_m'],
                    $balady['max_milling_m'] !== null ? (string)$balady['max_milling_m'] : 'none',
                    implode('|', $balady['duplicates'])
                ),
            ];
        }

        // Scanned SEC Lab Certificate Auto-Parser (شهادة إنجاز اختبارات المختبر):
        $labCert = self::parseLabCertificatePdf($norm);
        $labReview = !empty($labCert['review']);
        if ($labReview) {
            // the certificate read from the page image did not prove itself (LABGRID unconfirmed): every lab test is
            // «راجع», with no number — the context is not «LAB_CERT:», so no engine takes anything from it
            foreach (PricingService::LAB_CERTIFICATE_CODES as $lcCode) {
                $items[] = ['code' => 'مختبر (شهادة PDF) ' . $lcCode, 'qty' => 'راجع', 'context' => "LAB_REVIEW: {$lcCode}"];
            }
        }
        if ($labCert['items'] !== []) {
            // a count read from the page image (LABGRID) is marked: an unattended run never writes it by itself
            $gridMark = !empty($labCert['grid']) ? ' GRID' : '';
            foreach ($labCert['items'] as $lcCode => $lcQty) {
                $items[] = [
                    'code'    => 'مختبر (شهادة PDF) ' . $lcCode,
                    'qty'     => (string)$lcQty,
                    'context' => "LAB_CERT: {$lcCode}={$lcQty}{$gridMark}",
                ];
            }
        }

        // The lab's visual inspection form (الفحص البصري, e.g. AAM) with the result «ناجح» = the site test of an earth
        // trench 307020003 = 1 (الاختبار النظري للمواقع الترابية) — the certificate wins over the S-05 estimate. A blank
        // quality form (no test row filled, no PASS / FAIL ticked) gives nothing: blank = 0.
        $visual = self::parseLabVisualInspection($norm);
        if ($visual !== null && !$labReview && !isset($labCert['items']['307020003'])) {
            $items[] = [
                'code'    => 'مختبر (الفحص البصري — ص ' . $visual['page'] . ') 307020003',
                'qty'     => '1',
                'context' => 'LAB_CERT: 307020003=1 VISUAL',
            ];
        }

        // Scanned YSMS0H9 Material Balance Screenshot Auto-Parser:
        $ysms = self::parseYsms0h9Screen($norm);
        if ($ysms !== []) {
            foreach ($ysms as $ym) {
                if (($ym['check'] ?? '') === 'fault') {
                    // the row does not add up (ysmsIdentity): not a reading — its cells are left empty (= not read, review)
                    $ym['qty'] = null;
                    $ym['actual'] = null;
                }
                // AG-5: an unread quantity stays on its row, empty in the context and marked for review (never 0)
                // UDS materials (2026-12-09): the context gains a 4th field, the «الكمية الفعلية» cell (empty = not read);
                // a stored context with 3 fields still parses (ysmsContext). Owner 2026-12-09: the 3rd field (the UDS
                // «المصروفة») is NOT a warehouse quantity — nothing takes it as ISSUED (MaterialScreenFill: PLANNED ← the 4th
                // field, ISSUED ← a warehouse statement only); it is kept for the OCR check and labelled as UDS here
                $items[] = [
                    'code'    => 'YSMS0H9 مادة ' . $ym['material_code'],
                    'qty'     => 'الفعلية (المخططة) ' . ($ym['actual'] === null ? 'ما اتقراتش — راجع' : (string)$ym['actual'])
                        . ' · المصروفة UDS ' . ($ym['qty'] === null ? 'ما اتقراتش' : (string)$ym['qty'])
                        . ($ym['mat_group'] !== '' ? (' · مجموعة ' . $ym['mat_group']) : ''),
                    'context' => "YSMS0H9: {$ym['material_code']}|{$ym['mat_group']}|" . ($ym['qty'] === null ? '' : (string)$ym['qty'])
                        . '|' . ($ym['actual'] === null ? '' : (string)$ym['actual']),
                ];
            }
        }

        // Approved-package «بيان بالأعمال المنفذة» (priced BOQ table, SEC «WS.xlsx» print): every line read is evidence for
        // COMPARISON only (context PKG_BOQ) — no engine writes a BOQ line from it
        foreach (self::parsePackageBoqTable($norm) as $pk) {
            $items[] = [
                'code'    => 'بيان الأعمال بالمعاملة ' . $pk['code'],
                'qty'     => $pk['qty'] . ' ' . $pk['unit'] . ' × ' . $pk['contractor_price'] . ' = ' . $pk['contractor_total'] . ' (ص' . $pk['page'] . ')',
                'context' => 'PKG_BOQ: ' . implode('|', [$pk['code'], $pk['unit'], $pk['qty'], $pk['contractor_price'], $pk['contractor_total'],
                    $pk['consultant_price'], $pk['consultant_total'], $pk['page'], $pk['sn']]),
            ];
        }

        // Contractor Warehouse Material Balance Report Screenshot Auto-Parser (تقرير موازنة مواد أمر عمل):
        $whRows = self::parseWarehouseReportScreen($norm);
        if ($whRows !== []) {
            foreach ($whRows as $wh) {
                // a statement row that does not add up (warehouseIdentity = fault) is not a reading: no WAREHOUSE context
                // (MaterialScreenFill keeps it unread, the reason in the internal log)
                if ($wh['check'] === 'fault') {
                    continue;
                }
                $c = static fn(?float $v): string => $v === null ? '' : (string)$v; // a cell not read stays empty (null), never 0
                $items[] = [
                    'code'    => 'تقرير المستودع ' . $wh['material_code'],
                    'qty'     => 'مستخدم=' . ($wh['used_qty'] ?? '—') . ' · مصروف=' . ($wh['issued_qty'] ?? '—'),
                    'context' => "WAREHOUSE: {$wh['material_code']}|{$c($wh['used_qty'])}|{$c($wh['issued_qty'])}|{$c($wh['returned_qty'])}|{$c($wh['balance_qty'])}",
                ];
            }
        }

        if (preg_match_all('/\b((?:D-\d{2})|(?:(?:10|20|30|40|50|60|70)\d{7}))\b[^\n\r]{0,60}/i', $norm, $matches, PREG_SET_ORDER)) {
            $seenCodes = [];
            foreach (array_slice($matches, 0, 20) as $match) {
                $code = strtoupper($match[1]);
                if ($code === $woNumber || isset($seenCodes[$code])) {
                    continue;
                }
                $seenCodes[$code] = true;
                // the 60-byte window can end inside an Arabic letter: an invalid UTF-8 snippet made json_encode of ALL the
                // document's items fail in saveResult (stored empty — 242139214: 109,271 chars read, 0 items kept)
                $snippet = mb_scrub(trim($match[0]), 'UTF-8');
                $qty = '';
                if (preg_match('/(\d+(?:\.\d+)?)\s*(?:م\.ط|متر|م2|عدد|m\b|pcs\b)?/u', substr($snippet, strlen($code)), $qm)) {
                    $qty = $qm[1];
                }
                $items[] = [
                    'code'    => $code,
                    'qty'     => $qty,
                    'context' => $snippet,
                ];
            }
        }

        // Also detect cable/trench lengths if no explicit D-xx codes found
        if ($items === [] && preg_match_all('/(\d+(?:\.\d+)?)\s*(م\.ط|متر|م2|m\b)/iu', $norm, $lm, PREG_SET_ORDER)) {
            foreach (array_slice($lm, 0, 8) as $m) {
                $items[] = [
                    'code'    => 'قياس كروكي',
                    'qty'     => $m[1] . ' ' . $m[2],
                    'context' => trim($m[0]),
                ];
            }
        }

        return [
            'wo_number' => $woNumber,
            'wo_type'   => $woType,
            'items'     => $items,
        ];
    }

    /**
     * The priced «بيان بالأعمال المنفذة» table of an approved package (SEC «… WS.xlsx» printed to PDF; vector text read by
     * scripts/extract_pdf.py one cell per line). Each line comes as 8 cells, right to left:
     *   consultant total · contractor total · consultant unit price · contractor unit price · UNIT · QUANTITY · ITEM NO. (9 digits) · S/N
     * (e.g. 242139214 p.4: «177.1 / 1476 / 8.64 / 72 / M / 20.5 / 301010107 / 1»). A run is a line only when its own
     * arithmetic holds — qty × contractor price = contractor total (±0.5 %, min 0.05) and qty × consultant price =
     * consultant total (±1 %, min 0.1, the print rounds it to one decimal) — so nothing is guessed: a cell read wrong
     * drops the line. The description column is printed apart from the cells (not aligned), so it is not read. A copy of
     * the same line (same S/N, code, quantity, price) on a later page is kept once. Read-only comparison evidence.
     *
     * @return list<array{code:string, unit:string, qty:float, contractor_price:float, contractor_total:float, consultant_price:float, consultant_total:float, sn:int, page:int}>
     */
    public static function parsePackageBoqTable(string $text): array
    {
        $cells = [];
        $page = 0;
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $t = trim($line);
            if (preg_match('/^--- PAGE (\d+)/', $t, $pm) === 1) {
                $page = (int)$pm[1];
                continue;
            }
            if ($t !== '') {
                $cells[] = [$t, $page];
            }
        }
        $num = static function (string $s): ?float {
            return preg_match('/^(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?$/', $s) === 1 ? (float)str_replace(',', '', $s) : null;
        };
        $out = [];
        $seen = [];
        $n = count($cells);
        for ($i = 0; $i + 7 < $n; $i++) {
            $code = $cells[$i + 6][0];
            $sn = $cells[$i + 7][0];
            if (preg_match('/^[1-9]\d{8}$/', $code) !== 1 || preg_match('/^[1-9]\d{0,2}$/', $sn) !== 1) {
                continue;
            }
            $unit = $cells[$i + 4][0];
            if (preg_match('/^(?:%|٪|[A-Za-z][A-Za-z0-9]{0,4}|\p{Arabic}[\p{Arabic}.]{0,8})$/u', $unit) !== 1) {
                continue;
            }
            [$sTot, $cTot, $sPr, $cPr, $qty] = [$num($cells[$i][0]), $num($cells[$i + 1][0]), $num($cells[$i + 2][0]), $num($cells[$i + 3][0]), $num($cells[$i + 5][0])];
            if ($sTot === null || $cTot === null || $sPr === null || $cPr === null || $qty === null || $qty <= 0 || $cPr <= 0) {
                continue;
            }
            if (abs($qty * $cPr - $cTot) > max(0.05, 0.005 * $cTot) || abs($qty * $sPr - $sTot) > max(0.1, 0.01 * $sTot)) {
                continue;
            }
            $key = $sn . '|' . $code . '|' . $qty . '|' . $cPr;
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = ['code' => $code, 'unit' => $unit, 'qty' => $qty, 'contractor_price' => $cPr, 'contractor_total' => $cTot,
                    'consultant_price' => $sPr, 'consultant_total' => $sTot, 'sn' => (int)$sn, 'page' => (int)$cells[$i + 6][1]];
            }
            $i += 7;
        }
        return $out;
    }

    /**
     * The text the sketch readers of detectEntities read. A text without page breaks, or with one page (a sketch image,
     * a single-page PDF, text typed by hand) is the sketch itself and is read whole. A document of several pages
     * («--- PAGE n ---», scripts/extract_pdf.py) is read ONLY on its sketch / legend page(s), a page that carries either
     * - the legend of the SEC sketch template: «SQMM» as a word (the cable-size boxes «SQMM 185 / SQMM 70 …»; a material
     *   list prints «70SQMM» glued to the size, which is not a legend) or «70LT / 185LT / 300LT», or
     * - at least two as-built segment labels written the sketch's way: a decimal length glued to an upper-case surface
     *   code («18.5AS», «7.0NG», «6.5T», «2,5NG» — a 110 kV template without the legend boxes, 252107706 p.3).
     * Other pages (material lists, permits, lab sheets, photos, the priced BOQ table) never feed a sketch quantity, and
     * a document of several pages with no such page gives no sketch quantity at all (never a sum over every page).
     */
    public static function sketchPagesText(string $text): string
    {
        return implode("\n", array_column(self::sketchPages($text), 'text'));
    }

    /**
     * The sketch / legend pages of a text (the page rule of sketchPagesText), one by one — a check compares a drawing's
     * labels with the table on the SAME page (owner projects, WH asbuilt_rules.py table_check). page = the «--- PAGE n»
     * number (0 = a text without page breaks, read whole); scanned = the page was read by OCR («(OCR:…)» in its header),
     * null when the text says nothing about it.
     *
     * @return list<array{page:int, scanned:?bool, text:string}>
     */
    public static function sketchPages(string $text): array
    {
        $blocks = self::pageBlocks($text);
        if (count($blocks) < 2) { // 0 or 1 page break: the whole text is the sketch
            $one = preg_match('/^--- PAGE (\d+)([^\n]*)---/m', $text, $h) === 1;
            return [['page' => $one ? (int)$h[1] : 0, 'scanned' => $one ? str_contains($h[2], 'OCR') : null, 'text' => self::mergeEngineReadings($text)]];
        }
        $pages = [];
        foreach ($blocks as $b) {
            $page = self::mergeEngineReadings($b['text']);
            if (preg_match('/(?<![A-Za-z0-9])SQMM(?![A-Za-z])|(?<![A-Za-z0-9])(?:70|185|300)LT(?![A-Za-z])/', $page) === 1
                // one line: «1238.0⏎I» of a lab sheet is no label; the OCR spellings A5 / N6 / NQ (SKETCH_SURFACE_ALIASES) count
                || preg_match_all('/' . self::SKETCH_LABEL_RE . '/', $page) >= 2) {
                $pages[] = ['page' => $b['page'], 'scanned' => str_contains($b['header'], 'OCR'), 'text' => $page];
            }
        }
        return $pages;
    }

    /**
     * A sketch segment label as written on a page: a decimal length glued to a surface code («25.5AS», «3.0NG», «2,5NG»,
     * the OCR spellings A5 / N6 / NQ). The page rule of sketchPages; batch 30: scripts/page_kinds.py gets this same text
     * (--label-re) for its «sketch labels» signal.
     */
    public const SKETCH_LABEL_RE = '(?<![\d.,])\d{1,4}[.,]\d{1,2} ?(?:CONC|AS|NG|CP|T|I|A5|N6|NQ)(?![A-Za-z])';

    /**
     * Batch 31 (review L6): THE segment label of a sketch (sketchLabels, segmentCables): group 1 = the length, group 2 = the
     * surface; «3+1AS» = 3 m (the «+1» splice allowance is not trench). \s also spans a line break, so a label the OCR split
     * over two lines («25.5» / «AS») is one label. On normalized text (normalizeSketchLabels: aliases, decimal comma).
     */
    public const SEGMENT_LABEL_RE = '/(?<!\d)(\d+(?:\.\d+)?)(?:\s*\+\s*\d+(?:\.\d+)?)?\s*(CONC|AS|NG|CP|T|I)\b/i';

    /**
     * Batch 31 (D, exit test 262003121 p.6): the line scripts/extract_pdf.py writes between the two OCR readings of ONE scanned
     * page («--- PAGE n (OCR:winrt-ar+tesseract) ---» = the WinRT text, this line, the Tesseract text of the same image).
     * Before it the two readings were glued, and every label read by both engines was summed twice: 21772's labels 25.5AS
     * and 25.7AS (read by both) + 2.5AS / 4.5AS / 2.0AS (read by one) = 111.4 m asphalt instead of 60.2 — the same printed
     * label counted twice, not the milling (the 51.2 = 25.5 + 25.7 read again). Same cause as RN-045 (D-13) for permits.
     */
    public const OCR_ENGINE_SEPARATOR = '--- OCR ENGINE 2 ---';

    /**
     * Batch 31 (D): the sketch tokens of a page read by two OCR engines, each printed mark once: the second reading keeps
     * only the marks the first did not give (per mark: max of the two counts, never their sum) — segment labels, SP marks,
     * crossing labels, and (batch 34, review MEDIUM 3) the slab / ceramic lengths marked in words («صبه 1.6» read by both
     * engines = one 1.6, not 3.2 — wordMarks). A page without OCR_ENGINE_SEPARATOR is returned as it is (a stored reading made before batch 31 still
     * sums both readings: the drawing's own table, when read, is the base and «راجع» shows the gap — scannedLengthTable).
     */
    public static function mergeEngineReadings(string $page): string
    {
        $at = strpos($page, self::OCR_ENGINE_SEPARATOR);
        if ($at === false) {
            return $page;
        }
        $first = substr($page, 0, $at);
        $second = substr($page, $at + strlen(self::OCR_ENGINE_SEPARATOR));
        $labelRe = '/(?<![\d.,])\d+(?:[.,]\d+)*(?:\s*\+\s*\d+(?:\.\d+)?)?\s*(?:CONC|AS|NG|CP|T|I|A5|N6|NQ)\b/i';
        $patterns = [
            $labelRe, // segment labels (sketchLabels), in every spelling the OCR gives — keyed normalized (labelKey)
            '/(?<![A-Za-z0-9.])(?:\d{1,2}(?:[ \t]*-[ \t]*|[ \t]?))?SP(?:-\d{1,2}|\d{1,2})?(?![A-Za-z0-9.])/i', // SP marks (sketchJoints)
            '/(?<![\d.])\d+(?:\.\d+)?\s*[xX×]\s*\d{1,2}\s*P(?![A-Za-z0-9])/u', // crossing pipes (crossingPipeLabels)
        ];
        $words = implode('|', self::WORD_MARKS);
        $wordRe = '/(?<![\d.])\d+\.\d+[ \t]*(?:' . $words . ')(?!\p{L})|(?<!\p{L})(?:' . $words . ')[ \t]*\d+\.\d+(?![\d.])/u';
        $patterns[] = $wordRe; // batch 34: slab / ceramic lengths marked in words (wordMarks)
        $wordKey = static function (string $t): string {
            foreach (self::WORD_MARKS as $surf => $word) {
                if (preg_match('/' . $word . '/u', $t) === 1 && preg_match('/\d+\.\d+/', $t, $n) === 1) {
                    return $surf . sprintf('%.2f', (float)$n[0]);
                }
            }
            return $t;
        };
        foreach ($patterns as $re) {
            $key = $re === $labelRe ? [self::class, 'labelKey'] : ($re === $wordRe ? $wordKey
                : static fn(string $t): string => strtoupper((string)preg_replace('/\s+/u', '', $t)));
            $have = [];
            if (preg_match_all($re, $first, $m)) {
                foreach ($m[0] as $t) {
                    $have[$key($t)] = ($have[$key($t)] ?? 0) + 1;
                }
            }
            $second = (string)preg_replace_callback($re, static function (array $mm) use (&$have, $key): string {
                $k = $key($mm[0]);
                if (($have[$k] ?? 0) > 0) {
                    $have[$k]--;
                    return str_repeat(' ', strlen($mm[0])); // read by both engines: one mark
                }
                return $mm[0];
            }, $second);
        }
        return $first . "\n" . $second;
    }

    /**
     * Batch 31 (review M5): the key of a segment label for mergeEngineReadings — the label as normalizeSketchLabels reads it
     * (A5 → AS, N6 / NQ → NG, a decimal comma → a point, «127.5.0» → 127.5) with its length as a rounded float: «25.5A5» and
     * «25.5AS», «2,5NG» and «2.5NG», «25.50AS» and «25.5 AS» from two engines are one printed mark.
     */
    public static function labelKey(string $token): string
    {
        $t = trim((string)preg_replace('/\s+/u', ' ', $token));
        $n = self::normalizeSketchLabels($t)['text'];
        if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(\+\s*\d+(?:\.\d+)?)?\s*([A-Z0-9]+)$/i', $n, $m) === 1) {
            $code = strtoupper($m[3]);
            return sprintf('%.2f', (float)str_replace(',', '.', $m[1])) . str_replace(' ', '', (string)$m[2]) . (self::SKETCH_SURFACE_ALIASES[$code] ?? $code);
        }
        return strtoupper((string)preg_replace('/\s+/u', '', $t));
    }

    /** Batch 31 (D): the cell block scripts/asbuilt_table.py writes for the table printed under a scanned sketch. */
    public const SCANNED_TABLE_HEADER = '--- ASBUILT TABLE (cells) ---';

    /** Batch 31 (D): the table columns of the scanned reader → the drawing reader's surface codes (mq-whsource SURFACES). */
    public const SCANNED_TABLE_SURFACES = ['asphalt' => 'AS', 'earth' => 'NG', 'tiles' => 'T', 'reinstall' => 'T', 'ceramic' => 'CER', 'slab' => 'CONC', 'pull' => 'CP'];

    /**
     * Batch 31 (D, owner's guide v2 p1 «جدول الحفرية والتمديد المطبوع أسفل المخطط هو الأساس»): the tables printed under a
     * SCANNED sketch, as scripts/asbuilt_table.py read them (ported from the owner's mq-whsource ingest_asbuilt.read_table:
     * two readers per excavation cell, extra + trench = total per cable size), in the drawing reader's length_table shape
     * (excavation [{surface, label, value, status ok / blank / unclear, page}], cables {size: {value, status, extra, trench}},
     * excavation_dug_m) + source «scan» and the employee's plain-Arabic warnings. A column whose header was not read is
     * «UNKNOWN» with the surfaces it may be. null = no sketch page of the text carries the block (a vector drawing never
     * does: its table is the drawing reader's).
     * Review M1 (batch 31): a sketch of several panels — every sketch page's OWN table is read (`tables`, one per page) and
     * the dug marks of every sketch page are kept (`page_marks`, page => Σ marks per surface), so the comparison is page by
     * page, as SketchChecks compares a table with the labels of the SAME page (scannedTableBase). The combined excavation /
     * cables are the sum of the pages' cells (a size or surface not sure on one page = not sure).
     *
     * @return array<string, mixed>|null
     */
    public static function scannedLengthTable(string $text, array $choices = []): ?array
    {
        $tables = [];
        $pageMarks = [];
        $complete = [];
        foreach (self::sketchPages($text) as $pg) {
            $marks = self::dugMarks($pg['text']);
            foreach (self::SURFACE_CHOICE_SURFACES as $cs) { // batch 36: every segment of the surface has its written length
                $complete[(int)$pg['page']][$cs] = self::marksComplete((string)$pg['text'], $cs);
            }
            if (array_sum($marks) > 0) {
                $pageMarks[$pg['page']] = $marks;
            }
            $t = self::scannedPageTable($pg, $marks);
            if ($t !== null) {
                $tables[] = $t;
            }
        }
        if ($tables === []) {
            return null;
        }
        // batch 34 (G6, coordinator 7-أ-2): a page that is a second copy of another page's drawing is not a panel — its
        // cells are not summed; where the copies differ, the copy that agrees with its marks is taken, else a question
        [$tables, $copies] = self::resolveTableCopies($tables, $pageMarks);
        // batch 36 (coordinator 2026-12-11, option b): a «راجع» cell the EMPLOYEE resolved — the marks' sum (complete marks
        // only) or the table — never on its own (the guide v2 p3: the table governs, above 2 % «راجع»)
        if ($choices !== []) {
            foreach ($tables as $i => $t) {
                if (!isset($copies[(int)$t['page']])) {
                    $tables[$i] = self::applySurfaceChoices($t, (array)($pageMarks[(int)$t['page']] ?? []), (array)($complete[(int)$t['page']] ?? []), $choices);
                }
            }
        }
        $many = count($tables) - count($copies) > 1;
        $exc = [];
        $warnings = [];
        $cables = [];
        $dug = 0.0;
        $dugKnown = true;
        foreach ($tables as $t) {
            if (isset($copies[(int)$t['page']])) {
                continue;
            }
            foreach ($t['excavation'] as $e) {
                $exc[] = $e + ['page' => $t['page']];
            }
            foreach ($t['warnings'] as $w) {
                $warnings[] = ($many ? 'لوحة ص' . $t['page'] . ': ' : '') . $w;
            }
            if ($t['excavation_dug_m'] === null) {
                $dugKnown = false;
            } else {
                $dug += (float)$t['excavation_dug_m'];
            }
            foreach ($t['cables'] as $size => $c) {
                $prev = $cables[$size] ?? null;
                $ok = $c['status'] === 'ok' && ($prev === null || $prev['status'] === 'ok');
                $sum = static fn(?float $a, ?float $b): ?float => $a === null || $b === null ? null : $a + $b;
                $cables[$size] = $prev === null ? $c : ['value' => $ok ? $sum($prev['value'], $c['value']) : null, 'status' => $ok ? 'ok' : 'unclear',
                    'extra' => $sum($prev['extra'], $c['extra']), 'trench' => $sum($prev['trench'], $c['trench']), 'total' => $sum($prev['total'], $c['total']),
                    'computed' => $ok ? ($prev['computed'] ?? $c['computed'] ?? null) : null];
            }
        }
        return ['source' => 'scan', 'page' => $tables[0]['page'], 'excavation' => $exc, 'cables' => $cables,
            'excavation_dug_m' => $dugKnown ? round($dug, 3) : null, 'warnings' => $warnings, 'tables' => $tables, 'page_marks' => $pageMarks,
            'copies' => $copies, 'complete' => $complete];
    }

    /** Batch 36: the surfaces whose marks are drawing codes («70.0AS»), so whether every segment has its length can be seen. */
    public const SURFACE_CHOICE_SURFACES = ['AS', 'NG', 'T'];
    /** Batch 36: the employee's two answers to a «راجع» surface — the marks' sum / the table. */
    public const SURFACE_CHOICE_MARKS = 'M';
    public const SURFACE_CHOICE_TABLE = 'T';
    /** Batch 36: the status of a surface whose «راجع» the employee resolved (tableBaseCompare; not a «راجع»). */
    public const TABLE_STATUS_CHOSEN = 'اختيار الموظف';

    /** Batch 36: the plain note of the employee's choice on a «راجع» surface (the real numbers; marks not complete = said so). */
    public static function surfaceChoiceNote(string $choice, float $marks, float $table, bool $complete = true): string
    {
        if ($choice === self::SURFACE_CHOICE_MARKS) {
            return 'الموظف اختار مجموع علامات الرسم (' . self::fmtLen($marks) . ') بدل الجدول (' . self::fmtLen($table) . ')';
        }
        return 'الموظف اختار الجدول (' . self::fmtLen($table) . ') ' . ($marks <= 0
            ? '— مفيش علامات بأطوال للسطح ده على الرسم'
            : ($complete ? 'بدل مجموع علامات الرسم (' . self::fmtLen($marks) . ')' : '— فيه مقطع على الرسم من غير طول مكتوب'));
    }

    /**
     * Batch 36 (coordinator 2026-12-11, option b): the employee's choices on one page's «راجع» cells (asphalt / earth /
     * tiles: SURFACE_CHOICE_SURFACES), `$choices` = «page:SURF» => M (the marks' sum) / T (the table). Applied only while
     * the cell is still «راجع» against the page's marks (marksTableStatus) — M only when every segment of that surface has
     * its written length (marksComplete); the cell carries `chosen` and its plain note (choice_note). A cell resolved
     * between copies (copy_note) or given its surface by the marks (assigned) is left as it is.
     *
     * @param array<string, float> $marks the page's dugMarks
     * @param array<string, bool> $complete marksComplete per surface of the page
     * @param array<string, string> $choices
     */
    private static function applySurfaceChoices(array $t, array $marks, array $complete, array $choices): array
    {
        $changed = false;
        foreach ((array)$t['excavation'] as $k => $e) {
            $s = (string)($e['surface'] ?? '');
            [$choice, $boundM, $boundT] = explode('@', (string)($choices[(int)$t['page'] . ':' . $s] ?? '')) + [1 => null, 2 => null];
            $choice = $choice === '' ? null : $choice;
            if ($choice === null || !in_array($s, self::SURFACE_CHOICE_SURFACES, true) || ($e['status'] ?? '') !== 'ok' || !is_numeric($e['value'] ?? null)
                || isset($e['copy_note']) || isset($e['assigned'])) {
                continue;
            }
            $m = round(self::surfaceMarks($marks, $s), 3);
            $v = (float)$e['value'];
            if (self::marksTableStatus($m, $v)['status'] !== 'راجع') {
                continue;
            }
            // review M4: the numbers read now are not the ones the employee clicked on: «راجع» again, nothing taken
            if ($boundM !== null && $boundT !== null && (abs((float)$boundM - $m) > 0.001 || abs((float)$boundT - $v) > 0.001)) {
                continue;
            }
            if ($choice === self::SURFACE_CHOICE_MARKS && !empty($complete[$s]) && $m > 0) {
                $t['excavation'][$k] = ['value' => $m, 'chosen' => $choice, 'choice_note' => self::surfaceChoiceNote($choice, $m, $v)] + $e;
                $changed = true;
            } elseif ($choice === self::SURFACE_CHOICE_TABLE) {
                $t['excavation'][$k] = ['chosen' => $choice, 'choice_note' => self::surfaceChoiceNote($choice, $m, $v, !empty($complete[$s]))] + $e;
            }
        }
        if ($changed) {
            $t['excavation_dug_m'] = self::pageDug($t['excavation']);
        }
        return $t;
    }

    /**
     * Batch 36 (applySurfaceChoices): the marks of one surface on a sketch page are complete — the page's drawing (above its
     * table block) has no code of that surface standing without its length (a bare «AS» / «NG» / «T»; «AS BUILT» is a
     * title). A noisy reading with a stray code = not complete: no «خد مجموع علامات الرسم» (the safe side).
     */
    public static function marksComplete(string $pageText, string $surface): bool
    {
        $at = strpos($pageText, self::SCANNED_TABLE_HEADER);
        $drawing = self::latinDigits($at === false ? $pageText : substr($pageText, 0, $at));
        $drawing = (string)preg_replace(self::SEGMENT_LABEL_RE, ' ', $drawing);
        $drawing = (string)preg_replace('/\bAS[\h\-_]*BUILT\b/i', ' ', $drawing);
        $codes = $surface === 'T' ? 'T|I' : preg_quote($surface, '/');
        return preg_match('/(?<![A-Za-z0-9.\-\/])(?:' . $codes . ')(?![A-Za-z0-9.\-\/])/', $drawing) !== 1;
    }

    /**
     * Batch 36 (coordinator 2026-12-11, option b): the «راجع» surfaces of an order's scanned sketches still waiting for the
     * employee (no choice yet), page by page — asphalt / earth / tiles, each with its two numbers and whether every segment
     * of it has its written length (`complete`: only then «خد مجموع علامات الرسم (X)» is offered; else the table only).
     * `$choicesByDoc` = document id => «page:SURF» => M / T (TrenchCalcEngine::surfaceChoices).
     *
     * @param array<int, array<string, mixed>> $ocrResults wo_ocr_results rows (+ original_name)
     * @param array<int, array<string, string>> $choicesByDoc
     * @return list<array{doc_id:int, doc_name:string, page:int, surface:string, label:string, marks:float, table:float, diff:float, complete:bool}>
     */
    public static function surfaceChoiceList(array $ocrResults, array $choicesByDoc = [], ?array $readerResult = null): array
    {
        $latest = [];
        foreach ($ocrResults as $o) {
            $d = (int)($o['document_id'] ?? 0);
            if (!isset($latest[$d]) || (int)($o['id'] ?? 0) > (int)($latest[$d]['id'] ?? 0)) {
                $latest[$d] = $o;
            }
        }
        $names = ['AS' => 'أسفلت', 'NG' => 'ترابي', 'T' => 'بلاط'];
        $out = [];
        foreach ($latest as $d => $o) {
            if (self::readerLengthTable($readerResult, (int)$d) !== null) {
                continue; // the drawing reader's table is this document's base (trenchRowsFromOcr): the scan's is not used
            }
            $text = (string)($o['extracted_text'] ?? '');
            $table = trim($text) !== '' ? self::scannedLengthTable($text, (array)($choicesByDoc[$d] ?? [])) : null;
            if ($table === null) {
                continue;
            }
            if (self::scannedTableBase(self::dugMarks($text), $table)['why'] !== '') {
                continue; // a sheet without its table: the marks stay the base — no number of one page to choose
            }
            $copies = array_map('intval', array_keys((array)($table['copies'] ?? [])));
            // T and I marks on one drawing: the table's tile cell governs neither (tileMarkOf), the rows stay on the marks
            $noTile = self::tileMarkOf(self::dugMarks($text)) === null;
            foreach ((array)$table['tables'] as $t) {
                $p = (int)$t['page'];
                if (in_array($p, $copies, true)) {
                    continue;
                }
                $direct = array_column(array_filter((array)$t['excavation'], static fn(array $e): bool => ($e['status'] ?? '') === 'ok'), 'surface');
                $pc = self::tableBaseCompare((array)($table['page_marks'][$p] ?? []), $t);
                foreach ($pc['surfaces'] as $ts => $sc) {
                    if ($sc['status'] !== 'راجع' || !in_array($ts, self::SURFACE_CHOICE_SURFACES, true) || (array_count_values($direct)[$ts] ?? 0) !== 1
                        || ($ts === 'T' && ($noTile || in_array('CER', $direct, true)))) { // a tile group with the ceramic cell in it: not one cell
                        continue;
                    }
                    $out[] = ['doc_id' => $d, 'doc_name' => (string)($o['original_name'] ?? ''), 'page' => $p, 'surface' => $ts, 'label' => $names[$ts],
                        'marks' => (float)$sc['marks'], 'table' => (float)$sc['table'], 'diff' => (float)$sc['diff'],
                        'complete' => !empty($table['complete'][$p][$ts]) && (float)$sc['marks'] > 0];
                }
            }
        }
        return $out;
    }

    /** Batch 34 (G6, coordinator 7-أ-2, 2026-12-11): the note of a table cell taken from the one copy of the drawing that
     *  agrees with its marks — «اتاخد رقم علامات الرسم (1.6) بدل الجدول (1.3)» (copyAgreesNote: the numbers of the cell). */
    public const COPY_AGREES_NOTE = 'اتاخد رقم علامات الرسم';
    /** Batch 34 (G6): a cell / a copy agrees with the marks within this (m) — the design's ±0.05 (§5-ب, 7-أ-2). */
    public const MARKS_AGREE_M = 0.05;

    /**
     * Batch 34 (G6, design §5-أ.4 + coordinator 7-أ-2): the tables of a document's sketch pages, a page that is a second copy
     * of an earlier page's drawing found and resolved. B is a copy of A when they state the same cable sizes with the same
     * totals (±0.05, at least one size), the same columns not blank, and more of those cells equal than different (two
     * panels of one sketch state different cells: they stay panels, B31 M1). Per column where the copies differ: exactly
     * one copy agrees with its own page's marks (±0.05) → that number, with COPY_AGREES_NOTE — only when every copy page marks
     * that surface and their marks agree (no mark / marks incomplete = no automatic pick, coordinator 2026-12-11); both or
     * neither → the cell
     * is left empty with one question to the employee (a warning: «أنهي رقم الصح؟»), never a guess. The copy pages stay
     * in the list (page-by-page reading); `copies` = copy page => the page kept.
     *
     * @param list<array<string, mixed>> $tables scannedPageTable, page order
     * @param array<int, array<string, float>> $pageMarks
     * @return array{0: list<array<string, mixed>>, 1: array<int, int>}
     */
    private static function resolveTableCopies(array $tables, array $pageMarks): array
    {
        $copies = [];
        $n = count($tables);
        for ($i = 0; $i < $n; $i++) {
            if (isset($copies[(int)$tables[$i]['page']])) {
                continue;
            }
            $group = [];
            for ($j = $i + 1; $j < $n; $j++) {
                if (!isset($copies[(int)$tables[$j]['page']]) && self::isTableCopy($tables[$i], $tables[$j])) {
                    $copies[(int)$tables[$j]['page']] = (int)$tables[$i]['page'];
                    $group[] = $tables[$j];
                }
            }
            if ($group !== []) {
                $tables[$i] = self::mergeTableCopies($tables[$i], $group, $pageMarks);
            }
        }
        return [$tables, $copies];
    }

    /** Batch 34 (G6): the cells of a page table not blank, column => value (null = not read). */
    private static function tableCellValues(array $t): array
    {
        $out = [];
        foreach ((array)$t['excavation'] as $e) {
            if (($e['status'] ?? '') !== 'blank') {
                $out[(string)($e['col'] ?? $e['label'])] = isset($e['value']) && is_numeric($e['value']) ? (float)$e['value'] : null;
            }
        }
        return $out;
    }

    /** Batch 34 (G6): B is a second copy of A's drawing (resolveTableCopies). */
    private static function isTableCopy(array $a, array $b): bool
    {
        $ca = (array)$a['cables'];
        $cb = (array)$b['cables'];
        $ka = array_map('strval', array_keys($ca));
        $kb = array_map('strval', array_keys($cb));
        sort($ka);
        sort($kb);
        if ($ca === [] || $ka !== $kb) {
            return false;
        }
        foreach ($ca as $size => $c) {
            $x = $c['total'] ?? null;
            $y = $cb[$size]['total'] ?? null;
            if (!is_numeric($x) || !is_numeric($y) || abs((float)$x - (float)$y) > self::MARKS_AGREE_M) {
                return false;
            }
        }
        $va = self::tableCellValues($a);
        $vb = self::tableCellValues($b);
        $sa = array_keys($va);
        $sb = array_keys($vb);
        sort($sa);
        sort($sb);
        if ($sa !== $sb) {
            return false;
        }
        $eq = 0;
        $ne = 0;
        foreach ($va as $k => $v) {
            if ($v !== null && $vb[$k] !== null) {
                abs($v - $vb[$k]) <= self::MARKS_AGREE_M ? $eq++ : $ne++;
            }
        }
        return $eq > $ne;
    }

    /** Batch 34 (G6): Σ marks of one table surface on one page (the «بلاط» cell stands for T and I). */
    private static function surfaceMarks(array $marks, string $ts): float
    {
        return $ts === 'T' ? (float)($marks['T'] ?? 0.0) + (float)($marks['I'] ?? 0.0) : (float)($marks[$ts] ?? 0.0);
    }

    /**
     * Batch 34 (G6, 7-أ-2): the kept page's table with its copies' differing cells resolved (resolveTableCopies).
     *
     * @param list<array<string, mixed>> $copies
     * @param array<int, array<string, float>> $pageMarks
     */
    private static function mergeTableCopies(array $kept, array $copies, array $pageMarks): array
    {
        $all = array_merge([$kept], $copies);
        foreach ($kept['excavation'] as $k => $e) {
            if (($e['status'] ?? '') === 'blank') {
                continue;
            }
            $col = (string)($e['col'] ?? $e['label']);
            $vals = [];
            foreach ($all as $t) {
                $v = self::tableCellValues($t)[$col] ?? null;
                if ($v !== null) {
                    $vals[(int)$t['page']] = $v;
                }
            }
            if (count($vals) < 2 || max($vals) - min($vals) <= self::MARKS_AGREE_M) {
                continue;
            }
            $where = implode('، ', array_map(static fn(int $p, float $v): string => 'ص' . $p . ': ' . self::fmtLen($v) . ' م', array_keys($vals), $vals));
            $agree = [];
            $sm = array_map(static fn(int $p): float => self::surfaceMarks((array)($pageMarks[$p] ?? []), (string)$e['surface']), array_keys($vals));
            if ($e['surface'] !== 'UNKNOWN' && min($sm) > 0 && max($sm) - min($sm) <= self::MARKS_AGREE_M) {
                foreach ($vals as $p => $v) {
                    if (abs(self::surfaceMarks((array)($pageMarks[$p] ?? []), (string)$e['surface']) - $v) <= self::MARKS_AGREE_M) {
                        $agree[$p] = $v;
                    }
                }
            }
            if (count($agree) === 1) {
                $took = (float)reset($agree);
                $other = array_values(array_unique(array_map(static fn(float $v): string => self::fmtLen($v), array_filter($vals, static fn(float $v): bool => abs($v - $took) > self::MARKS_AGREE_M))));
                $kept['excavation'][$k] = ['value' => $took, 'status' => 'ok',
                    'copy_note' => self::COPY_AGREES_NOTE . ' (' . self::fmtLen($took) . ') بدل الجدول (' . implode(' / ', $other) . ')'] + $e;
            } else {
                $kept['excavation'][$k] = ['value' => null, 'status' => 'unclear'] + $e;
                $kept['warnings'][] = 'نسختين من الرسم مختلفين في خانة «' . $e['label'] . '» (' . $where . '): أنهي رقم الصح؟ أدخله في جدول الحفر';
            }
        }
        $kept['excavation_dug_m'] = self::pageDug($kept['excavation']);
        $kept['copies'] = array_map(static fn(array $t): int => (int)$t['page'], $copies);
        return $kept;
    }

    /** Batch 31 (D): Σ the dug cells of one page table — null when a dug cell is not read or a column header is not read. */
    private static function pageDug(array $exc): ?float
    {
        $dug = [];
        foreach ($exc as $e) {
            if ($e['surface'] === 'UNKNOWN' || ($e['status'] === 'unclear' && in_array($e['surface'], self::TABLE_DUG_SURFACES, true))) {
                return null;
            }
            if ($e['status'] === 'ok' && in_array($e['surface'], self::TABLE_DUG_SURFACES, true)) {
                $dug[] = (float)$e['value'];
            }
        }
        return $dug !== [] ? round(array_sum($dug), 3) : null;
    }

    /**
     * Batch 31 (review M1): the dug marks of a text — one sketch page's text, or a whole reading (sketchItems), Σ per surface.
     *
     * @return array<string, float>
     */
    private static function dugMarks(string $pageText): array
    {
        $out = [];
        foreach (self::sketchItems(self::latinDigits($pageText)) as $it) {
            if (preg_match('/^(AS|NG|T|I|CONC):\s*(\d+(?:\.\d+)?)m$/', (string)($it['context'] ?? ''), $m) === 1) {
                $out[$m[1]] = (float)$m[2];
            }
        }
        // batch 34 (G6): a slab / ceramic segment marked in words next to its length («1.6 صبه», «1.2 سيراميك» — 262008879 p9;
        // the OCR reads «صبه 1.6», «سيرامل 1.2»): for the comparison with the table only, never a trench row of its own
        $words = self::wordMarks(self::latinDigits($pageText));
        foreach ($words as $surf => $len) {
            if ($surf === 'CER' || !isset($out[$surf])) {
                $out[$surf] = $len;
            }
        }
        return $out;
    }

    /** Batch 34 (G6): the words of a surface marked in Arabic on a scanned sketch (OCR spellings included). */
    private const WORD_MARKS = ['CONC' => 'صب[هة]', 'CER' => 'س[يى]?را?م[يى]?[كل]'];

    /**
     * Batch 34 (G6): Σ the lengths marked in words on one sketch page («1.6 صبه» / «صبه 1.6»): a decimal length right next
     * to the word, either side (a table header «صبه سرامل» has none; the cell block is Latin), per surface.
     *
     * @return array<string, float>
     */
    private static function wordMarks(string $pageText): array
    {
        $at = strpos($pageText, self::SCANNED_TABLE_HEADER);
        $text = $at === false ? $pageText : substr($pageText, 0, $at);
        $out = [];
        foreach (self::WORD_MARKS as $surf => $word) {
            $n = preg_match_all('/(?<![\d.])(\d+\.\d+)[ \t]*(?:' . $word . ')(?!\p{L})|(?<!\p{L})(?:' . $word . ')[ \t]*(\d+\.\d+)(?![\d.])/u', $text, $m, PREG_SET_ORDER);
            foreach ($n ? $m : [] as $hit) {
                $out[$surf] = round(($out[$surf] ?? 0.0) + (float)(($hit[1] ?? '') !== '' ? $hit[1] : $hit[2]), 3);
            }
        }
        return $out;
    }

    /** Arabic-Indic digits → Latin (the readers' texts; one map for the sketch readers). */
    private static function latinDigits(string $text): string
    {
        return strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
    }

    /**
     * Batch 31 (D): the table block of ONE sketch page (scannedLengthTable), or null when the page carries none.
     *
     * Batch 34 (G6, design §5-ب): `$marks` = the page's dug marks (dugMarks): the ONE column whose header was not read is
     * given its surface from them — the ONE surface it may be whose marks fall within TABLE_MARKS_TOLERANCE_M (0.5 m) of
     * its value while every other candidate's fall outside (#21772: 4.2 vs ترابي 4.0) — never a surface the table already
     * states, never when two fall inside or none does (the column stays «حدّد السطح», a question: no fallback to «ترابي»
     * for any NG mark — review HIGH 2, design §5-ب). A header that was read always governs (asbuilt_table.py STEMS).
     *
     * @param array{page:int, scanned:?bool, text:string} $pg
     * @param array<string, float> $marks
     * @return array<string, mixed>|null
     */
    private static function scannedPageTable(array $pg, array $marks = []): ?array
    {
        $labels = ['AS' => 'أسفلت', 'NG' => 'ترابي', 'T' => 'بلاط', 'CER' => 'سيراميك', 'CONC' => 'صبة', 'CP' => 'سحب'];
        $at = strpos($pg['text'], self::SCANNED_TABLE_HEADER);
        if ($at === false) {
            return null;
        }
        $exc = [];
        $cables = [];
        $warnings = [];
        foreach (preg_split('/\R/u', substr($pg['text'], $at)) ?: [] as $line) {
            $c = explode('|', trim($line));
            if ($c[0] === 'ABEXC' && count($c) === 4) {
                [, $col, $value, $state] = $c;
                $v = is_numeric($value) ? (float)$value : null;
                if (preg_match('/^col(\d)$/', $col, $cm) === 1) {
                    $may = $cm[1] === '2' ? ['NG', 'T'] : ['T'];
                    $exc[] = ['surface' => 'UNKNOWN', 'label' => 'عمود ' . $cm[1] . ' من اليمين', 'value' => $v, 'status' => $state === 'blank' ? 'blank' : 'unclear', 'may_be' => $may,
                        'col' => $col, 'read' => $state === 'unassigned', 'warn' => $state !== 'blank' ? count($warnings) : null];
                    if ($state !== 'blank') {
                        $warnings[] = 'جدول الحفر تحت الكروكي: عنوان العمود ' . $cm[1] . ' من اليمين' . ($v !== null ? ' (' . Helpers::formatMeters($v) . ' م)' : '') . ' ما اتقراش — حدّد السطح وأدخله';
                    }
                    continue;
                }
                $surf = self::SCANNED_TABLE_SURFACES[$col] ?? null;
                if ($surf === null) {
                    continue;
                }
                $status = $state === 'ok' && $v !== null ? 'ok' : ($state === 'blank' ? 'blank' : 'unclear');
                $exc[] = ['surface' => $surf, 'label' => $labels[$surf], 'value' => $status === 'ok' ? $v : null, 'status' => $status, 'col' => $col];
                if ($status === 'unclear') {
                    $warnings[] = 'جدول الحفر تحت الكروكي: خانة «' . $labels[$surf] . '» مش واضحة — سايبينها فاضية، أدخلها';
                }
            } elseif ($c[0] === 'ABEXT' && count($c) === 6) {
                [, $size, $extra, $trench, $total, $state] = $c;
                // batch 34 (G5 §6.1): «calc-<cell>» = the reader computed that one cell from the other two (extra + trench =
                // total) and a reading of the cell itself gave the same number — the size is adopted, the cell is «محسوبة»
                $computed = preg_match('/^calc-(extra|trench|total)$/', $state, $cm) === 1 ? $cm[1] : null;
                $ok = ($state === 'ok' && is_numeric($total)) || ($computed !== null && is_numeric($extra) && is_numeric($trench) && is_numeric($total)
                    && abs((float)$extra + (float)$trench - (float)$total) < 0.05);
                $cables[$size] = ['value' => $ok ? (float)$total : null, 'status' => $ok ? 'ok' : 'unclear',
                    'extra' => is_numeric($extra) ? (float)$extra : null, 'trench' => is_numeric($trench) ? (float)$trench : null,
                    'total' => is_numeric($total) ? (float)$total : null, 'computed' => $ok ? $computed : null];
                if (!$ok) {
                    $warnings[] = 'جدول التمديد تحت الكروكي: مقاس ' . $size . ' (الإضافي + داخل الحفر ≠ الإجمالي أو خانة مش واضحة) — سايبينه فاضي، أدخله';
                }
            }
        }
        // batch 34 (G6 §5-ب): the one column whose header was not read, given its surface by the page's marks
        $unknown = array_keys(array_filter($exc, static fn(array $e): bool => $e['surface'] === 'UNKNOWN' && $e['status'] !== 'blank'));
        if (count($unknown) === 1 && $exc[$unknown[0]]['read'] && $exc[$unknown[0]]['value'] !== null && $marks !== []) {
            $k = $unknown[0];
            $v = (float)$exc[$k]['value'];
            $own = array_column(array_filter($exc, static fn(array $e): bool => $e['surface'] !== 'UNKNOWN' && $e['status'] === 'ok' && (float)$e['value'] > 0), 'surface');
            $cands = array_values(array_diff($exc[$k]['may_be'], $own));
            $match = array_values(array_filter($cands, static fn(string $s): bool => self::surfaceMarks($marks, $s) > 0
                && abs(self::surfaceMarks($marks, $s) - $v) <= self::TABLE_MARKS_TOLERANCE_M + 0.0005));
            $to = count($match) === 1 ? $match[0] : null;
            if ($to !== null) {
                unset($warnings[$exc[$k]['warn']]);
                $warnings = array_values($warnings);
                // review LOW 3: the note says the assignment is within the tolerance, with the real gap
                $exc[$k] = ['surface' => $to, 'label' => $labels[$to], 'value' => $v, 'status' => 'ok', 'col' => $exc[$k]['col'],
                    'assigned' => $exc[$k]['label'] . ' = ' . $labels[$to] . ' من العلامات (فرق ' . self::fmtLen(round(abs(self::surfaceMarks($marks, $to) - $v), 2)) . ' م)'];
            }
        }
        foreach ($exc as $k => $e) {
            unset($exc[$k]['warn'], $exc[$k]['read']);
        }
        return ['source' => 'scan', 'page' => $pg['page'], 'excavation' => $exc, 'cables' => $cables,
            'excavation_dug_m' => self::pageDug($exc), 'warnings' => $warnings];
    }

    /** Batch 31 (D, guide v2 p2 §3 as the coordinator's design note reads it): above this share the table is not adopted. */
    public const TABLE_BASE_TOLERANCE = 0.02;
    /** Batch 31 (D): the note of a trench row whose length the scanned table gave (guide v2 p1). */
    public const TABLE_BASE_MARK = 'من جدول الحفر تحت الكروكي (دليل v2 ص1: الجدول هو الأساس)';
    /** Batch 31 (D): the review mark of a trench row when the table and the marks differ above the tolerance. */
    public const TABLE_REVIEW_MARK = 'راجع: علامات الرسم والجدول مختلفين أكتر من 2%';

    /**
     * Batch 31 (D): a scanned table against the drawing's marks, per the guide v2 tolerance (coordinator's design note):
     * compared over the dug surfaces the table states (a cell read or blank; a cell not read and a column whose header was
     * not read are left out — their marks stay as they are). Batch 34 (G6, design §5-أ): EACH SURFACE on its own — its
     * marks vs its cell: ≤ 0.5 m «متطابق», ≤ 2 % «ضمن السماح، المعتمد: الجدول», above «راجع» (review = true, a blocker in
     * RulesEngine V-62); the worst surface is the status (Σ vs Σ hid 262008879's slab 1.3 vs 1.6 in a 0.3 m total).
     * `surfaces` = per surface marks / table / diff / status; `marks` / `table` / `diff` = the totals, as before.
     * `known` = the surfaces the table states.
     *
     * @param array<string, float> $marksBySurf Σ marks per surface (AS / NG / T / I / CONC)
     * @param array<string, mixed> $table scannedLengthTable
     * @return array{known: array<string, float>, open: list<string>, marks: float, table: float, diff: float, status: string, review: bool}
     */
    public static function tableBaseCompare(array $marksBySurf, array $table): array
    {
        $known = [];
        $open = [];
        $chosen = [];
        foreach ((array)($table['excavation'] ?? []) as $e) {
            if (isset($e['chosen'])) { // batch 36: the employee resolved this surface's «راجع»
                $chosen[(string)$e['surface']] = true;
            }
            if ($e['surface'] === 'UNKNOWN') {
                foreach ((array)($e['may_be'] ?? []) as $s) {
                    $open[] = $s;
                }
            } elseif (in_array($e['surface'], self::TABLE_DUG_SURFACES, true)) {
                if ($e['status'] === 'unclear') {
                    $open[] = $e['surface'];
                } else {
                    $known[$e['surface']] = ($known[$e['surface']] ?? 0.0) + ($e['status'] === 'ok' ? (float)$e['value'] : 0.0);
                }
            }
        }
        // a column whose header was not read may be a surface the table states in another column: that one stays known
        $open = array_values(array_unique(array_diff($open, array_keys(array_filter($known, static fn(float $v): bool => $v > 0)))));
        foreach ($open as $s) {
            unset($known[$s]);
        }
        $marks = 0.0;
        $surfaces = [];
        $status = 'متطابق';
        // a «سيراميك» cell whose page has no ceramic mark but tile marks: the drawing marked the ceramic as a tile (T) —
        // the tile cells and their marks are one comparison (بلاط + سيراميك), as R-09 sums them (design §4)
        $groups = $known;
        if (isset($groups['CER']) && self::surfaceMarks($marksBySurf, 'CER') <= 0 && self::surfaceMarks($marksBySurf, 'T') > 0) {
            $groups['T'] = ($groups['T'] ?? 0.0) + $groups['CER'];
            unset($groups['CER']);
        }
        foreach ($groups as $ts => $tv) {
            $m = self::surfaceMarks($marksBySurf, $ts);
            $marks += $m;
            $cmp = self::marksTableStatus($m, $tv);
            if ($cmp['status'] === 'راجع' && isset($chosen[$ts])) { // batch 36: resolved by the employee's choice
                $cmp['status'] = self::TABLE_STATUS_CHOSEN;
            }
            $surfaces[$ts] = ['marks' => round($m, 3), 'table' => round($tv, 3), 'diff' => $cmp['diff'], 'status' => $cmp['status']];
            if (self::TABLE_STATUS_RANK[$cmp['status']] > self::TABLE_STATUS_RANK[$status]) {
                $status = $cmp['status'];
            }
        }
        $tableSum = array_sum($known);
        return ['known' => $known, 'open' => $open, 'marks' => round($marks, 3), 'table' => round($tableSum, 3), 'diff' => round(abs($marks - $tableSum), 3),
            'status' => $status, 'review' => $status === 'راجع', 'surfaces' => $surfaces];
    }

    /**
     * Batch 31 (review M4): THE comparison of a drawing's marks with its table (one function for the three mechanisms —
     * the vector table's surface split tableSplit, the «حفرية» asphalt cell of sketchTable, the scanned table's base
     * tableBaseCompare): diff_raw = |marks − table|, diff = it rounded to the millimetre; status by the guide v2 p2 §3 /
     * p3 lines 93–95 tolerance: ≤ TABLE_MARKS_TOLERANCE_M «متطابق», ≤ TABLE_BASE_TOLERANCE of the table «ضمن السماح،
     * المعتمد: الجدول», above «راجع». The vector path reads only diff_raw / «متطابق» as before (batch 27 split ±0.5 m; the
     * «حفرية» cell governs when it differs by 5 mm or more).
     *
     * @return array{diff_raw: float, diff: float, status: string}
     */
    public static function marksTableStatus(float $marks, float $table): array
    {
        $raw = abs($marks - $table);
        $diff = round($raw, 3);
        if ($diff <= self::TABLE_MARKS_TOLERANCE_M + 0.0005) {
            $status = 'متطابق';
        } elseif ($table > 0 && $diff / $table <= self::TABLE_BASE_TOLERANCE + 0.00005) {
            $status = 'ضمن السماح، المعتمد: الجدول';
        } else {
            $status = 'راجع';
        }
        return ['diff_raw' => $raw, 'diff' => $diff, 'status' => $status];
    }

    /**
     * Batch 31 (review M4 / L5): the drawing's marks Σ per surface ([surface, length, note] rows of suggestTrenchRows).
     *
     * @param list<array{0:string, 1:float, 2:string}> $marks
     * @return array<string, float>
     */
    private static function marksBySurface(array $marks): array
    {
        $bySurf = [];
        foreach ($marks as [$s, $l]) {
            $bySurf[$s] = ($bySurf[$s] ?? 0.0) + $l;
        }
        return $bySurf;
    }

    /**
     * Batch 31 (review L5): the one tile rule of a drawing table — its «بلاط» cell stands for the T or the I marks; with
     * both on one drawing which tile is not known (null: the table's tile cell governs nothing), else the mark it stands for.
     *
     * @param array<string, float> $bySurf
     */
    private static function tileMarkOf(array $bySurf): ?string
    {
        if (isset($bySurf['T'], $bySurf['I'])) {
            return null;
        }
        return isset($bySurf['I']) ? 'I' : 'T';
    }

    /** Review M1 / M6 (batch 31): the order of the comparison statuses, the worst one wins over the pages. */
    private const TABLE_STATUS_RANK = ['متطابق' => 0, 'ضمن السماح، المعتمد: الجدول' => 1, self::TABLE_STATUS_CHOSEN => 1, 'راجع' => 2];

    /**
     * Batch 31 (D + review M1 / M6): whether the scanned tables are the base of the trench rows, compared PAGE BY PAGE (each
     * sketch page's table against the marks of that same page — SketchChecks' same-page rule; the worst page's status
     * wins). The tables are the base only when every sketch page that has dug marks has its own table (M1: a panel without
     * a table cannot be governed by another panel's table) and no table states 0 m of excavation on a page whose marks
     * have lengths (M6: an all-blank table read where the drawing has lengths is not «0 m dug»). Otherwise the marks stay
     * the base and the status is «راجع» with the reason (`why`, plain Arabic). `known` / `open` = the combined surfaces
     * (tableBaseCompare over the whole document; a surface not sure on one page is open).
     *
     * @param array<string, float> $marksBySurf Σ marks per surface of the whole document
     * @param array<string, mixed> $table scannedLengthTable (or one page's table, compared with the document marks)
     * @return array<string, mixed> tableBaseCompare + base (bool), why (string), pages (list)
     */
    public static function scannedTableBase(array $marksBySurf, array $table): array
    {
        $cmp = self::tableBaseCompare($marksBySurf, $table);
        $pageTables = isset($table['tables']) && is_array($table['tables']) ? $table['tables'] : [$table];
        $pageMarks = isset($table['page_marks']) && is_array($table['page_marks']) ? $table['page_marks'] : [(int)($table['page'] ?? 0) => $marksBySurf];
        $pages = [];
        $status = 'متطابق';
        $blank = [];
        $copies = array_map('intval', array_keys((array)($table['copies'] ?? [])));
        foreach ($pageTables as $t) {
            if (in_array((int)$t['page'], $copies, true)) { // batch 34 (G6): a second copy — its cells were resolved into the kept page
                continue;
            }
            $pm = $pageMarks[(int)$t['page']] ?? [];
            $pc = self::tableBaseCompare($pm, $t);
            $pages[] = ['page' => (int)$t['page'], 'status' => $pc['status'], 'marks' => $pc['marks'], 'table' => $pc['table'], 'diff' => $pc['diff'], 'surfaces' => $pc['surfaces']];
            if ($pc['known'] !== [] && $pc['table'] <= 0 && array_sum($pm) > 0) {
                $blank[] = (int)$t['page'];
            }
            if ($pc['known'] !== [] && self::TABLE_STATUS_RANK[$pc['status']] > self::TABLE_STATUS_RANK[$status]) {
                $status = $pc['status'];
            }
        }
        $missing = array_values(array_diff(array_map('intval', array_keys($pageMarks)), array_column($pages, 'page'), $copies));
        $why = '';
        if ($missing !== []) {
            $why = 'جدول الحفر مش موجود على كل لوحات الكروكي (' . implode('، ', array_map(static fn(int $p): string => 'ص' . $p, $missing))
                . ' من غير جدول): الأطوال من علامات الرسم';
        } elseif ($blank !== []) {
            $why = 'جدول الحفر تحت الكروكي فاضي (' . implode('، ', array_map(static fn(int $p): string => 'ص' . $p, $blank))
                . ') وعلامات الرسم فيها أطوال: الأطوال من علامات الرسم';
        }
        $base = $why === '' && array_filter($cmp['known'], static fn(float $v): bool => $v > 0) !== [];
        if ($why !== '') {
            $status = 'راجع';
        }
        return ['status' => $status, 'review' => $status === 'راجع', 'base' => $base, 'why' => $why, 'pages' => $pages] + $cmp;
    }

    /**
     * Batch 31 (D): the scanned tables of an order's readings (the newest reading of each document) against their own
     * marks (tableBaseCompare): `review` = one line per document above the tolerance («راجع», RulesEngine V-62 blocks; warnings = V-63),
     * `warnings` = the table cells left empty (not sure), `tables` = the tables read (for V-23, cable 3 %).
     *
     * @param array<int, array<string, mixed>> $ocrResults wo_ocr_results rows (+ original_name)
     * @return array{review: list<string>, warnings: list<string>, tables: list<array<string, mixed>>}
     */
    public static function scannedTableReview(array $ocrResults, array $choicesByDoc = []): array
    {
        $latest = [];
        foreach ($ocrResults as $o) {
            $d = (int)($o['document_id'] ?? 0);
            if (!isset($latest[$d]) || (int)($o['id'] ?? 0) > (int)($latest[$d]['id'] ?? 0)) {
                $latest[$d] = $o;
            }
        }
        $out = ['review' => [], 'warnings' => [], 'tables' => []];
        foreach ($latest as $o) {
            $text = (string)($o['extracted_text'] ?? '');
            // batch 36: the employee's choices on this document's «راجع» surfaces (TrenchCalcEngine::surfaceChoices)
            $table = trim($text) !== '' ? self::scannedLengthTable($text, (array)($choicesByDoc[(int)($o['document_id'] ?? 0)] ?? [])) : null;
            if ($table === null) {
                continue;
            }
            $where = trim((string)($o['original_name'] ?? '')) !== '' ? '«' . trim((string)$o['original_name']) . '»' : 'الكروكي';
            $out['tables'][] = $table + ['document_id' => (int)($o['document_id'] ?? 0)];
            foreach ($table['warnings'] as $w) {
                $out['warnings'][] = $where . ': ' . $w;
            }
            $cmp = self::scannedTableBase(self::dugMarks((string)($o['extracted_text'] ?? '')), $table);
            if ($cmp['why'] !== '') {
                $out['review'][] = $where . ': ' . $cmp['why'];
            } elseif ($cmp['review'] && $cmp['known'] !== []) {
                // batch 34 (G6): per surface — the surfaces above the tolerance, each with its two numbers
                $names = ['AS' => 'أسفلت', 'NG' => 'ترابي', 'T' => 'بلاط', 'CER' => 'سيراميك', 'CONC' => 'صبة'];
                $lines = [];
                foreach ($cmp['pages'] as $pgc) {
                    foreach ((array)($pgc['surfaces'] ?? []) as $ts => $sc) {
                        if ($sc['status'] === 'راجع') {
                            $lines[] = (count($cmp['pages']) > 1 ? 'ص' . $pgc['page'] . ' ' : '') . ($names[$ts] ?? $ts) . ': علامات الرسم ' . self::fmtLen($sc['marks'])
                                . ' م والجدول تحت الكروكي ' . self::fmtLen($sc['table']) . ' م (فرق ' . self::fmtLen($sc['diff']) . ' م)';
                        }
                    }
                }
                $out['review'][] = $where . ': ' . implode('، ', $lines) . ' — أكتر من 2%';
            }
        }
        return $out;
    }

    /**
     * Batch 31 (D): the milling mark written on a sketch («كشط اشتراط فئة أ بعرض 4 متر»; the scanned page reads it right to
     * left too: «متر 4 بعرص أ فئة اشتراط كشط»): its class and width, or null. Milling is NEVER a length of the asphalt
     * excavation: this is read as its own item (MILLING), never summed with the AS labels (guide v2 p2: the milling is
     * «طول × عرض» of its own mark; its source is that mark or the milling approval page).
     *
     * @return array{class:?string, width:?float, text:string}|null
     */
    public static function sketchMilling(string $sketch): ?array
    {
        $plain = self::plainArabic($sketch);
        foreach (preg_split('/\R/u', $plain) ?: [] as $line) {
            if (!str_contains($line, 'كشط')) {
                continue;
            }
            $width = null;
            if (preg_match('/بعر[ضص]\s*(\d+(?:[.,]\d+)?)\s*(?:م|متر)/u', $line, $wm) === 1
                || preg_match('/(?:م|متر)\s*(\d+(?:[.,]\d+)?)\s*بعر[ضص]/u', $line, $wm) === 1) {
                $width = (float)str_replace(',', '.', $wm[1]);
            }
            $class = null;
            if (preg_match('/فئ[ةه]\s*([أابج])(?!\p{Arabic})/u', $line, $cm) === 1 || preg_match('/(?<!\p{Arabic})([أابج])\s*فئ[ةه]/u', $line, $cm) === 1) {
                $class = $cm[1] === 'ا' ? 'أ' : $cm[1];
            }
            if ($width !== null || $class !== null) {
                return ['class' => $class, 'width' => $width, 'text' => trim($line)];
            }
        }
        return null;
    }

    /**
     * The «--- PAGE n …---» blocks of a stored reading (scripts/extract_pdf.py), in order: page number, the rest of the
     * header line («(OCR:winrt-ar+tesseract) ») and the page's text. A text without a page header gives [].
     *
     * @return list<array{page:int, header:string, text:string}>
     */
    public static function pageBlocks(string $text): array
    {
        $parts = preg_split('/^--- PAGE (\d+)([^\n]*)---[ \t]*\R/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = [];
        if (!is_array($parts)) {
            return $out;
        }
        for ($i = 1, $n = count($parts); $i + 2 < $n; $i += 3) {
            $out[] = ['page' => (int)$parts[$i], 'header' => (string)$parts[$i + 1], 'text' => (string)$parts[$i + 2]];
        }
        return $out;
    }

    /** The surface codes of a sketch segment label (the official as-built legend; CP = pulled in an existing duct, not dug). */
    public const SKETCH_SURFACES = ['CONC', 'AS', 'NG', 'CP', 'T', 'I'];

    /**
     * OCR spellings of a surface code that can be read only one way (owner projects: L asbuilt_reading.py `_SYMBOLS`).
     * A trailing «7» is never read as T, a «1» never as I: only these.
     */
    public const SKETCH_SURFACE_ALIASES = ['A5' => 'AS', 'N6' => 'NG', 'NQ' => 'NG'];

    /**
     * Repairs the sketch labels the OCR bent in a way that has only one reading (owner projects: L asbuilt_reading.py
     * `_normalize_token` / asbuilt_owner_rules.py `source_correction`), each one listed:
     *  - alias   «45.0A5» → «45.0AS», «7.0N6» / «7.0NQ» → «7.0NG» (SKETCH_SURFACE_ALIASES);
     *  - comma   «2,5NG» → «2.5NG» (a decimal comma: read before as «5NG» = 5 m);
     *  - double  «127.5.0AS» → «127.5AS» (the template's «.0» glued after a decimal length: read before as «5.0AS»).
     * Only a whole token (between spaces / line ends) is touched; the length itself is never invented.
     *
     * @return array{text:string, fixes:list<array{raw:string, fixed:string, rule:string, surface:string, length:float}>}
     */
    public static function normalizeSketchLabels(string $text): array
    {
        $fixes = [];
        $codes = implode('|', array_merge(self::SKETCH_SURFACES, array_keys(self::SKETCH_SURFACE_ALIASES)));
        $out = preg_replace_callback(
            '/(?<![^\s])(\d{1,4})(?:(\.\d{1,2})\.0|,(\d{1,2})|(\.\d{1,2})?)[ ]?(' . $codes . ')(?![^\s])/i',
            static function (array $m) use (&$fixes): string {
                $double = ($m[2] ?? '') !== '';
                $comma = ($m[3] ?? '') !== '';
                $code = strtoupper($m[5]);
                $surface = self::SKETCH_SURFACE_ALIASES[$code] ?? $code;
                $number = $m[1] . ($double ? $m[2] : ($comma ? '.' . $m[3] : ($m[4] ?? '')));
                $rule = $double ? 'double' : ($comma ? 'comma' : ($surface !== $code ? 'alias' : ''));
                if ($rule === '') {
                    return $m[0];
                }
                $fixed = $number . $surface;
                $fixes[] = ['raw' => $m[0], 'fixed' => $fixed, 'rule' => $rule, 'surface' => $surface, 'length' => (float)$number];
                return $fixed;
            },
            $text
        );
        return ['text' => is_string($out) ? $out : $text, 'fixes' => $fixes];
    }

    /**
     * The segment labels of a sketch text (the regex detectEntities has always summed): «45.0AS», «3+1AS» (= 3 m — the
     * «+1» splice allowance is not trench), «12CP», «18.0NG», «5.0T», «1.5I», «CONC». A length of 0 or ≥ 5000 is no label.
     * decimal = the length was written with a decimal point (a sketch writes «127.0AS»; «1275AS» on a scanned page can be
     * a lost decimal point — SketchChecks V-53).
     *
     * @return list<array{raw:string, length:float, surface:string, decimal:bool}>
     */
    public static function sketchLabels(string $sketch): array
    {
        $out = [];
        if (preg_match_all(self::SEGMENT_LABEL_RE, $sketch, $sm, PREG_SET_ORDER)) {
            foreach ($sm as $seg) {
                $len = (float)$seg[1];
                if ($len > 0 && $len < 5000) {
                    $out[] = ['raw' => trim($seg[0]), 'length' => $len, 'surface' => strtoupper($seg[2]), 'decimal' => str_contains($seg[1], '.')];
                }
            }
        }
        return $out;
    }

    /**
     * The splice points (SP) of a sketch text (owner projects: WH data/drawing_key.json «SP» = 1, «SP-2» / «2-sp» / «SP2»
     * = 2; WH asbuilt_rules.py sp_count / sp_check):
     *  - drawn  = the SP marks on the drawing: «SP» = 1, «SP-n» / «SPn» / «n-SP» / «nSP» / «n SP» = n (n ≤ 20, else 1);
     *  - table  = the SP cell of the drawing's summary table, NOT a joint (owner FIX_262089911_OPTION1: the table's «SP»
     *             read as a joint) — an «SP» followed by count-size pairs («SP 19-500», «SP 4-500 2-300» = Σ counts), or an
     *             «n SP» that follows the table's «لحامات» header or precedes its «Terminations» cell (252107706: «27 SP»).
     *             null = no table cell read;
     *  - excluded = the SP marks taken as the table cell (not counted in drawn).
     *
     * @return array{drawn:int, table:?int, table_text:?string, marks:int, excluded:list<string>}
     */
    public static function sketchJoints(string $sketch): array
    {
        $plain = self::plainArabic($sketch);
        $drawn = 0;
        $marks = 0;
        $table = null;
        $tableText = null;
        $excluded = [];
        if (preg_match_all('/(?<![A-Za-z0-9.])(?:(\d{1,2})(?:[ \t]*-[ \t]*|[ \t]?))?SP(?:-(\d{1,2})|(\d{1,2}))?(?![A-Za-z0-9.])/i', $plain, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($m as $mk) {
                [$tok, $at] = $mk[0];
                $lead = isset($mk[1]) && $mk[1][1] >= 0 ? (int)$mk[1][0] : 0;
                $trail = isset($mk[2]) && $mk[2][1] >= 0 ? (int)$mk[2][0] : (isset($mk[3]) && $mk[3][1] >= 0 ? (int)$mk[3][0] : 0);
                $after = substr($plain, $at + strlen($tok), 60);
                $before = substr($plain, max(0, $at - 160), min(160, $at));
                // the table cell: «SP» + count-size pairs
                if ($lead === 0 && $trail === 0 && preg_match('/^\s*((?:\d{1,3}\s*[-–]\s*\d{2,3}(?!\d)[ \t]*)+)/u', $after, $pm) === 1) {
                    $table = 0;
                    preg_match_all('/(\d{1,3})\s*[-–]\s*\d{2,3}/u', $pm[1], $pairs);
                    foreach ($pairs[1] as $c) {
                        $table += (int)$c;
                    }
                    $tableText = trim($tok . ' ' . trim($pm[1]));
                    $excluded[] = $tableText;
                    continue;
                }
                // the table cell: «n SP» right after the «لحامات» header / before the «Terminations» cell
                if ($lead > 0 && $trail === 0 && preg_match('/^\d+[ \t]+SP$/i', $tok) === 1
                    && (str_contains($before, 'لحامات') || preg_match('/^\s*\d{1,3}\s*Termination/i', $after) === 1)) {
                    $table = $lead;
                    $tableText = trim($tok);
                    $excluded[] = $tableText;
                    continue;
                }
                $n = $lead > 0 ? $lead : $trail;
                $drawn += $n > 0 && $n <= 20 ? $n : 1;
                $marks++;
            }
        }
        return ['drawn' => $drawn, 'table' => $table, 'table_text' => $tableText, 'marks' => $marks, 'excluded' => $excluded];
    }

    /**
     * The drawing's summary table as the text gives it: the «حفرية» (excavation dug) cell, in metres — «حفرية2638.5م»
     * (252107706), «ةѧѧحفري7904م» (262089911, stretched letters). null = not read. The per-surface cells are not aligned
     * in the OCR text, so only the total is read here (the drawing reader's length_table gives the cells).
     *
     * @return array{dug:?float, dug_text:?string}
     */
    public static function sketchTable(string $sketch): array
    {
        $plain = self::plainArabic($sketch);
        if (preg_match('/حفري[ةه]?[ \t]*(\d{1,5}(?:[.,]\d{1,2})?)[ \t]*م(?!\d)/u', $plain, $m) === 1
            || preg_match('/(\d{1,5}(?:[.,]\d{1,2})?)[ \t]*م[ \t]*[ةه]?حفري/u', $plain, $m) === 1) {
            return ['dug' => (float)str_replace(',', '.', $m[1]), 'dug_text' => trim($m[0])];
        }
        return ['dug' => null, 'dug_text' => null];
    }

    /** Batch 27: the note of a trench row whose surface / length the drawing's own table split (owner's guide v2 p3, check 1). */
    public const TABLE_SPLIT_MARK = 'تقسيم سطح من جدول المخطط (دليل v2 ص3 ضابط 1)';
    /** Batch 27: the guide v2 p2 §3 tolerance between the drawing's marks and its table (m). */
    public const TABLE_MARKS_TOLERANCE_M = 0.5;
    /** The dug surfaces of the drawing table (drawing reader DUG_SURFACES); CP (pulled in a duct) and curbs are not dug. */
    public const TABLE_DUG_SURFACES = ['AS', 'NG', 'T', 'CER', 'CONC'];

    /**
     * Batch 27 (owner's guide v2 p1 «القاعدة الذهبية» + p3 «ضوابط تدقيق ميدانية» 1): the per-surface cells of the drawing's
     * own table «حفرية» as the drawing reader read them (tools/drawing_reader/read_drawing.py parse_length_table →
     * network_summary.length_table.excavation: AS أسفلت / NG ترابي / T بلاط / CER سيراميك / CONC صبة, CP سحب = not dug).
     * A blank cell = 0 of that surface. null = no table, or a dug cell the reader could not read («unclear» / an unknown
     * column): never guessed — the caller keeps its current reading.
     *
     * @param array<string, mixed>|null $lengthTable network_summary.length_table of one drawing
     * @return array{cells: array<string, float>, dug: float, cp: float}|null
     */
    public static function tableSurfaceCells(?array $lengthTable): ?array
    {
        if (!is_array($lengthTable) || !is_array($lengthTable['excavation'] ?? null)) {
            return null;
        }
        $cells = [];
        $cp = 0.0;
        foreach ($lengthTable['excavation'] as $c) {
            $surf = (string)($c['surface'] ?? '');
            $status = (string)($c['status'] ?? '');
            if ($surf === 'UNKNOWN' || (in_array($surf, self::TABLE_DUG_SURFACES, true) && $status !== 'ok' && $status !== 'blank')) {
                return null;
            }
            $v = $status === 'ok' && is_numeric($c['value'] ?? null) ? (float)$c['value'] : 0.0;
            if ($surf === 'CP') {
                $cp += $v;
            } elseif (in_array($surf, self::TABLE_DUG_SURFACES, true) && $v > 0) {
                $cells[$surf] = ($cells[$surf] ?? 0.0) + $v;
            }
        }
        $dug = array_sum($cells);
        if ($dug <= 0 || !is_numeric($lengthTable['excavation_dug_m'] ?? null) || abs((float)$lengthTable['excavation_dug_m'] - $dug) > 0.005) {
            return null;
        }
        return ['cells' => $cells, 'dug' => round($dug, 3), 'cp' => round($cp, 3)];
    }

    /**
     * Batch 27: the length table of a saved drawing-reader result (DrawingReader::latest) — only when that result was read
     * from this very document (mipro.document_id), else null (another drawing's table never governs this one).
     *
     * @param array<string, mixed>|null $readerResult
     * @return array<string, mixed>|null
     */
    public static function readerLengthTable(?array $readerResult, int $documentId): ?array
    {
        if (!is_array($readerResult) || $documentId <= 0 || (int)($readerResult['mipro']['document_id'] ?? 0) !== $documentId) {
            return null;
        }
        $t = $readerResult['network_summary']['length_table'] ?? null;
        return is_array($t) ? $t : null;
    }

    /**
     * Arabic as plain letters: presentation forms («ﺣﻔﺮﻳﺔ») → letters (NFKC when intl is there), tatweel and the stretch
     * glyph «ѧ» of the SEC template font and control characters removed («ةѧѧѧحفري» → «ةحفري»; the PDF text of
     * 252107706 carries «\x03» between the letters of «حفرية»).
     */
    private static function plainArabic(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($text, \Normalizer::FORM_KC);
            if (is_string($n)) {
                $text = $n;
            }
        }
        $text = str_replace(["\u{0640}", "\u{0467}"], '', $text);
        return (string)(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) ?? $text);
    }

    /**
     * The package BOQ lines (parsePackageBoqTable, context «PKG_BOQ: …») stored on an order's OCR results — read only,
     * for comparison with the order's BOQ.
     *
     * @param array<int, array<string, mixed>> $ocrResults wo_ocr_results rows
     * @return list<array{document_id:int, code:string, unit:string, qty:float, contractor_price:float, contractor_total:float, consultant_price:float, consultant_total:float, page:int, sn:int}>
     */
    public static function packageBoqLines(array $ocrResults): array
    {
        $out = [];
        foreach ($ocrResults as $o) {
            foreach (json_decode((string)($o['extracted_items_json'] ?? '[]'), true) ?: [] as $it) {
                if (preg_match('/^PKG_BOQ: (\d{9})\|([^|]*)\|([\d.]+)\|([\d.]+)\|([\d.]+)\|([\d.]+)\|([\d.]+)\|(\d+)\|(\d+)$/u', (string)($it['context'] ?? ''), $m) === 1) {
                    $out[] = ['document_id' => (int)($o['document_id'] ?? 0), 'code' => $m[1], 'unit' => $m[2], 'qty' => (float)$m[3],
                        'contractor_price' => (float)$m[4], 'contractor_total' => (float)$m[5], 'consultant_price' => (float)$m[6],
                        'consultant_total' => (float)$m[7], 'page' => (int)$m[8], 'sn' => (int)$m[9]];
                }
            }
        }
        return $out;
    }

    /**
     * Parses Balady Excavation Permits (تصاريح أعمال الحفر) from extracted text:
     * - Unique permit numbers & duplicate permit detection
     * - Bound SEC contract number (e.g. 4400014765 -> 2021 vs 4400023690 -> 2026)
     * - Total permitted trench length (deduplicating repeated permit pages!)
     * - Authorized asphalt milling width (e.g. كشط الأسفلت = 1.0م vs 2.0م / 4.0م)
     *
     * @return array{
     *   permits:array<int,string>,
     *   unique_count:int,
     *   duplicates:array<int,string>,
     *   total_length_m:float,
     *   max_milling_m:?float,
     *   contract_no:?string
     * }
     */
    public static function parseBaladyPermits(string $text): array
    {
        $norm = strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        // Contract number (SEC Unified Contracts start with 4400 + 6 digits)
        $contractNo = null;
        if (preg_match('/\b(4400\d{6})\b/', $norm, $cm)) {
            $contractNo = $cm[1];
        }

        // Split by permit occurrence or page breaks if multiple permits exist in one PDF
        $permitOrder = [];
        $permitCounts = [];
        $permitLength = [];
        $maxMill = null;

        // RN-045 (D-13): a scanned page read by TWO OCR engines (scripts/extract_pdf.py: «--- PAGE n (OCR:winrt-ar+tesseract) ---»
        // = the WinRT text followed by the Tesseract text of the SAME page image) holds every printed number twice. Inside
        // such a page a permit counts once; a permit on two pages (or twice in plain text) is still a duplicate.
        $multiEnginePages = []; // [start offset, end offset, page key]
        if (preg_match_all('/--- PAGE (\d+)[^\n]*---/u', $norm, $pgm, PREG_OFFSET_CAPTURE)) {
            foreach ($pgm[0] as $pi => $pg) {
                if (preg_match('/\(OCR:[^)]*\+[^)]*\)/u', (string)$pg[0]) === 1) {
                    $end = isset($pgm[0][$pi + 1]) ? (int)$pgm[0][$pi + 1][1] : strlen($norm);
                    $multiEnginePages[] = [(int)$pg[1], $end, 'p' . $pi];
                }
            }
        }
        $seenOnPage = [];

        // Match permit numbers (Balady permits are typically 12 digits starting with 47/48/49 or explicitly labeled)
        if (preg_match_all('/(?:رقم\s*التصريح\s*[:#\-]?\s*(\d{10,14})|(?<!\d)((?:47|48|49)\d{10})(?!\d))/iu', $norm, $pm, PREG_OFFSET_CAPTURE)) {
            $matchCount = count($pm[0]);
            foreach ($pm[0] as $idx => $fullMatch) {
                $pNo = $pm[1][$idx][0] !== '' ? $pm[1][$idx][0] : $pm[2][$idx][0];
                $offset = (int)$fullMatch[1];
                if ($pNo === '') {
                    continue;
                }
                if (!isset($permitCounts[$pNo])) {
                    $permitOrder[] = $pNo;
                    $permitCounts[$pNo] = 0;
                }
                $pageKey = null;
                foreach ($multiEnginePages as [$pgStart, $pgEnd, $pgKey]) {
                    if ($offset >= $pgStart && $offset < $pgEnd) {
                        $pageKey = $pgKey;
                        break;
                    }
                }
                if ($pageKey === null || !isset($seenOnPage[$pNo][$pageKey])) {
                    $permitCounts[$pNo]++;
                }
                if ($pageKey !== null) {
                    $seenOnPage[$pNo][$pageKey] = true;
                }

                // Slice strictly from THIS permit up to the next permit occurrence (prevents bleeding across permits!)
                $nextOffset = ($idx + 1 < $matchCount) ? (int)$pm[0][$idx + 1][1] : strlen($norm);
                $forwardLen = max(0, min(2200, $nextOffset - $offset));
                $window = substr($norm, $offset, $forwardLen);
                if (!isset($permitLength[$pNo])) {
                    if (preg_match('/(?:إجمالي\s*الطول|اجمالي\s*الطول|الطول\s*الإجمالي|الطول\s*الاجمالي|طول\s*الحفر)\s*[:\-]?\s*(\d+(?:\.\d+)?)/iu', $window, $lm)) {
                        $lenVal = (float)$lm[1];
                        if ($lenVal > 0 && $lenVal < 50000) {
                            $permitLength[$pNo] = $lenVal;
                        }
                    } elseif ($idx === 0 || ($offset - (int)$pm[0][$idx - 1][1]) > 200) {
                        // Fallback: check immediately preceding text (only since previous permit) for header-below-length layouts
                        $prevEnd = $idx > 0 ? (int)$pm[0][$idx - 1][1] + strlen($pm[0][$idx - 1][0]) : 0;
                        $backStart = max($prevEnd, $offset - 600);
                        $backWin = substr($norm, $backStart, max(0, $offset - $backStart));
                        if (preg_match('/(?:إجمالي\s*الطول|اجمالي\s*الطول|الطول\s*الإجمالي|الطول\s*الاجمالي|طول\s*الحفر)\s*[:\-]?\s*(\d+(?:\.\d+)?)/iu', $backWin, $lm)) {
                            $lenVal = (float)$lm[1];
                            if ($lenVal > 0 && $lenVal < 50000) {
                                $permitLength[$pNo] = $lenVal;
                            }
                        }
                    }
                }
                if (preg_match('/(?:كشط\s*الأسفلت|كشط\s*الاسفلت|عرض\s*الكشط)\s*[:\-]?\s*(\d+(?:\.\d+)?)/iu', $window, $mm)) {
                    $millVal = (float)$mm[1];
                    if ($millVal > 0 && $millVal <= 20) {
                        $maxMill = $maxMill === null ? $millVal : max($maxMill, $millVal);
                    }
                }
            }
        }

        // Fallback milling check anywhere in permit text
        if ($maxMill === null && preg_match('/(?:كشط\s*الأسفلت|كشط\s*الاسفلت)\s*[:\-]?\s*(\d+(?:\.\d+)?)/iu', $norm, $mm)) {
            $millVal = (float)$mm[1];
            if ($millVal > 0 && $millVal <= 20) {
                $maxMill = $millVal;
            }
        }

        $duplicates = [];
        foreach ($permitCounts as $pNo => $cnt) {
            if ($cnt > 1) {
                $duplicates[] = (string)$pNo . " (×{$cnt})";
            }
        }

        $totalLength = 0.0;
        foreach ($permitLength as $len) {
            $totalLength = round($totalLength + $len, 2);
        }

        return [
            'permits'        => $permitOrder,
            'unique_count'   => count($permitOrder),
            'duplicates'     => $duplicates,
            'total_length_m' => $totalLength,
            'max_milling_m'  => $maxMill,
            'contract_no'    => $contractNo,
        ];
    }

    /**
     * The lab's visual inspection form (الفحص البصري — e.g. AAM, 262089911 doc 65 page 11): the page with that title and
     * «نتيجة الاختبار … ناجح» (no «راسب») is the site test of an earth trench, 307020003 = 1 («الاختبار النظري للمواقع
     * الترابية»). A blank quality form (no row filled, no PASS / FAIL ticked) is never read as a test: blank = 0.
     *
     * @return ?array{page:int, code:string, qty:int} the first passed visual inspection page, or null
     */
    public static function parseLabVisualInspection(string $text): ?array
    {
        $pages = preg_split('/^(?=--- PAGE \d+)/mu', $text) ?: [$text];
        foreach ($pages as $pg) {
            // the title in either word order (the Arabic OCR may reverse a line) and ي / ى
            if (preg_match('/الفحص\s+البصر[يى]|البصر[يى]\s+الفحص/u', $pg) !== 1) {
                continue;
            }
            // review M1: a lab's page (مختبر / Laboratory on the same page), the result «ناجح» as a word of its own — never
            // «غير ناجح» / «ناجحة» — and no «راسب»
            if (preg_match('/مختبر|laboratory/iu', $pg) !== 1 || preg_match('/نتيجة\s+الاختبار|الاختبار\s+نتيجة/u', $pg) !== 1
                || preg_match('/(?<![\p{L}])ناجح(?![\p{L}])/u', $pg) !== 1 || preg_match('/غير\s+ناجح|ناجح\s+غير/u', $pg) === 1
                || str_contains($pg, 'راسب')) {
                continue;
            }
            return ['page' => preg_match('/^--- PAGE (\d+)/u', $pg, $m) === 1 ? (int)$m[1] : 1, 'code' => '307020003', 'qty' => 1];
        }
        return null;
    }

    /**
     * Decodes a scanned SEC Soil/Asphalt/Concrete Lab Certificate PDF (شهادة إنجاز اختبارات المختبر)
     * with mathematical precision using the 17 official fixed SEC lab unit prices and extracted line totals!
     * Verified on real scanned PDF "نتائج المختبر 252065378" (6324/102=62, 756/54=14, 1666/119=14, 2043/227=9, 2826/314=9, 380/95=4 = 13,995.00 SAR).
     *
     * A text carrying the LABGRID block of scripts/lab_cert.py (a lab certificate read from its page image, appendLabGrid)
     * is read from that block only (parseLabGrid); without the block the text heuristic below is used as before.
     *
     * @param ?array<string,float> $unitPrices Optional catalog-loaded lab unit prices from PricingService::labUnitPricesForOrder()
     * @return array{items:array<string,int>,total_sar:float,review?:bool,grid?:bool}
     */
    public static function parseLabCertificatePdf(string $text, ?array $unitPrices = null): array
    {
        $norm = strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        if (str_contains($norm, self::LAB_GRID_HEADER)) {
            return self::parseLabGrid($norm);
        }

        // Must look like a SEC Lab Certificate (contains at least 3 of the 3070xxxxx lab codes)
        if (!preg_match_all('/\b3070[1-5]\d{4}\b/', $norm, $labHits) || count(array_unique($labHits[0])) < 3) {
            return ['items' => [], 'total_sar' => 0.0];
        }

        // Official SEC Lab Certificate fixed unit prices (ordered per PricingService::LAB_CERTIFICATE_CODES)
        $officialLab = ($unitPrices !== null && $unitPrices !== []) ? $unitPrices : [
            '307010005' => 102.0,
            '307010001' => 168.0,
            '307010002' => 207.0,
            '307010003' => 401.0,
            '307010004' => 165.0,
            '307020001' => 54.0,
            '307020002' => 52.0,
            '307020003' => 58.0,
            '307020004' => 69.0,
            '307040001' => 119.0,
            '307040002' => 227.0,
            '307040003' => 314.0,
            '307050001' => 327.0,
            '307050002' => 235.0,
            '307050003' => 329.0,
            '307030001' => 95.0,
            '307030002' => 177.0,
        ];
        $unitPriceSet = array_flip(array_map(static fn(float $p): string => number_format($p, 2, '.', ''), $officialLab));

        // Extract standalone decimal currency totals (e.g. 6324.00, 756.00, 1666.00, 2043.00, 2826.00, 380.00, 13995.00)
        $lineTotals = [];
        $standaloneInts = [];
        foreach (preg_split('/\r?\n/', $norm) ?: [] as $rawLine) {
            $ln = trim($rawLine);
            if (preg_match('/^(\d{2,7}\.\d{2})$/', $ln, $dm)) {
                $val = (float)$dm[1];
                $key = number_format($val, 2, '.', '');
                if ($val >= 50.0 && !isset($unitPriceSet[$key])) {
                    $lineTotals[] = $val;
                }
            } elseif (preg_match('/^(\d{1,3})$/', $ln, $im)) {
                $iv = (int)$im[1];
                if ($iv >= 1 && $iv <= 500) {
                    $standaloneInts[$iv] = true;
                }
            }
        }
        if ($lineTotals === []) {
            return ['items' => [], 'total_sar' => 0.0];
        }

        // If the last (largest) value equals the sum of the preceding values, separate it as the grand total!
        $grandTotal = 0.0;
        if (count($lineTotals) >= 2) {
            $last = end($lineTotals);
            $precedingSum = round(array_sum(array_slice($lineTotals, 0, -1)), 2);
            if (abs($last - $precedingSum) < 0.05) {
                $grandTotal = $last;
                array_pop($lineTotals);
            }
        }

        // Match each extracted line total in order to its exact lab code (using table order + standalone sample counts!)
        $matched = [];
        $codeOrder = array_keys($officialLab);
        $cursor = 0;
        $computedSum = 0.0;

        foreach ($lineTotals as $lt) {
            $bestCode = null;
            $bestQty = 0;
            $bestScore = -1;
            $bestPos = $cursor;

            for ($i = $cursor; $i < count($codeOrder); $i++) {
                $code = $codeOrder[$i];
                $up = $officialLab[$code];
                $ratio = $lt / $up;
                $qInt = (int)round($ratio);
                if ($qInt >= 1 && $qInt <= 500 && abs($lt - ($qInt * $up)) < 0.05) {
                    $score = 10;
                    if (isset($standaloneInts[$qInt])) {
                        $score += 20; // Matches an explicit OCR-read sample count!
                    }
                    // Prefer earlier table position matching natural top-to-bottom scan order
                    $score -= ($i - $cursor) * 0.2;
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $bestCode = $code;
                        $bestQty = $qInt;
                        $bestPos = $i;
                    }
                }
            }
            if ($bestCode !== null) {
                $matched[$bestCode] = $bestQty;
                $computedSum = round($computedSum + $lt, 2);
                $cursor = $bestPos + 1;
            }
        }

        return [
            'items'     => $matched,
            'total_sar' => $grandTotal > 0 ? $grandTotal : $computedSum,
        ];
    }

    /** The first line of the block scripts/lab_cert.py gives (its GRID_HEADER). */
    public const LAB_GRID_HEADER = '--- LAB CERTIFICATE GRID ---';
    /** scripts/lab_cert.py on a file that is not the certificate (test sheets, visual inspection): no block is added. */
    public const LAB_GRID_NONE = 'NOT_A_CERTIFICATE';
    /** The total time of scripts/lab_cert.py on one document (the live server is one php -S process); above its own 60 s. */
    private const LAB_GRID_TIMEOUT_SECONDS = 75.0;
    /** The time the lab sections of one request may take together: past it the rest stay «راجع». */
    private const LAB_SECTIONS_BUDGET_SECONDS = 150.0;

    /**
     * The LABGRID block: «confirmed» (the printed total = the sum of the self-proven rows) gives those rows their count and
     * every other lab test 0; anything else — «unconfirmed», a row that does not multiply out, a sum that is not the
     * total, two blocks — gives no number at all (review).
     *
     * @return array{items:array<string,int>,total_sar:float,review:bool}
     */
    private static function parseLabGrid(string $text): array
    {
        $review = ['items' => [], 'total_sar' => 0.0, 'review' => true];
        if (substr_count($text, self::LAB_GRID_HEADER) !== 1
            || preg_match('/^LABGRID\|confirmed\|(\d+(?:\.\d+)?)\s*$/m', $text, $head) !== 1) {
            return $review;
        }
        $items = array_fill_keys(PricingService::LAB_CERTIFICATE_CODES, 0);
        $sum = 0.0;
        preg_match_all('/^LABGRID\|(3070\d{5})\|(\d+)\|(\d+(?:\.\d+)?)\|(\d+(?:\.\d+)?)\|\d+\s*$/m', $text, $rows, PREG_SET_ORDER);
        foreach ($rows as [, $code, $qty, $price, $total]) {
            if (!isset($items[$code]) || $items[$code] !== 0 || (int)$qty < 1 || abs((int)$qty * (float)$price - (float)$total) > 0.05) {
                return $review;
            }
            $items[$code] = (int)$qty;
            $sum += (float)$total;
        }
        if ($rows === [] || abs($sum - (float)$head[1]) > 0.05) {
            return $review;
        }
        return ['items' => $items, 'total_sar' => (float)$head[1], 'review' => false, 'grid' => true];
    }

    /**
     * The 2021 contract unit price of each lab test, from contract_items only (no built-in figure): what
     * scripts/lab_cert.py proves a row against.
     *
     * @return array<string, float>
     */
    public function labContractPrices(): array
    {
        $codes = PricingService::LAB_CERTIFICATE_CODES;
        $st = $this->pdo->prepare('SELECT code_2021, price_2021 FROM contract_items WHERE price_2021 > 0 AND code_2021 IN ('
            . implode(',', array_fill(0, count($codes), '?')) . ')');
        $st->execute($codes);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string)$r['code_2021']] = (float)$r['price_2021'];
        }
        return $out;
    }

    /**
     * The order's lab certificate as read from the page images, from the newest reading of each document (one document
     * gives one certificate):
     *   «confirmed» = no certificate is «راجع» and the proven ones agree on every code; items = its counts (0 = blank),
     *   «review»    = any certificate is «راجع» (it may hold other tests, so no blank can be read as 0), or two proven
     *                 ones differ: no lab quantity at all,
     *   «none»      = no certificate was read from a page image (the older sources apply as before).
     *
     * @param array<int, array<string, mixed>> $ocrResults wo_ocr_results rows
     * @return array{state:string, items:array<int|string, int>}
     */
    public static function labCertificateState(array $ocrResults): array
    {
        $newest = [];
        foreach ($ocrResults as $o) {
            $doc = (int)($o['document_id'] ?? 0);
            if (!isset($newest[$doc]) || (int)($o['id'] ?? 0) > (int)($newest[$doc]['id'] ?? 0)) {
                $newest[$doc] = $o;
            }
        }
        $proven = [];
        $review = false;
        foreach ($newest as $o) {
            $counts = [];
            foreach (json_decode((string)($o['extracted_items_json'] ?? '[]'), true) ?: [] as $it) {
                $ctx = (string)($it['context'] ?? '');
                if (str_starts_with($ctx, 'LAB_REVIEW:')) {
                    $review = true;
                } elseif (preg_match('/^LAB_CERT:\s*(3070\d{5})=(\d+) GRID$/', $ctx, $m) === 1) {
                    $counts[$m[1]] = (int)$m[2];
                }
            }
            if ($counts !== []) {
                ksort($counts);
                $proven[serialize($counts)] = $counts;
            }
        }
        if (!$review && count($proven) === 1) {
            return ['state' => 'confirmed', 'items' => reset($proven)];
        }
        return ['state' => $review || $proven !== [] ? 'review' : 'none', 'items' => []];
    }

    /**
     * Whether the order has a lab certificate attached (a document typed «شهادة مختبر») that the current page-image reader
     * has not read: no reading at all, a reading without its LABGRID block, or the block it starts with («not_read»). A
     * reading verified by hand counts as read; so does a proven or «راجع» one (labCertificateState governs those).
     * Limit: a file the reader finds to hold no certificate keeps no block and stays «not read».
     *
     * @param array<int, array<string, mixed>> $ocrResults wo_ocr_results rows
     */
    public function labCertificateUnread(int $workOrderId, array $ocrResults): bool
    {
        $unsplit = DocumentRepository::splitReady($this->pdo) ? " AND parse_status <> 'split'" : '';
        $st = $this->pdo->prepare("SELECT id FROM wo_documents WHERE work_order_id = :wo AND doc_type = 'lab_cert' AND deleted_at IS NULL{$unsplit}");
        $st->execute([':wo' => $workOrderId]);
        $docIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if ($docIds === []) {
            return false;
        }
        $newest = [];
        foreach ($ocrResults as $o) {
            $doc = (int)($o['document_id'] ?? 0);
            if (!isset($newest[$doc]) || (int)($o['id'] ?? 0) > (int)($newest[$doc]['id'] ?? 0)) {
                $newest[$doc] = $o;
            }
        }
        foreach ($docIds as $docId) {
            $o = $newest[$docId] ?? null;
            if ($o !== null && str_starts_with((string)($o['engine'] ?? ''), 'manual-verified')) {
                continue;
            }
            $text = (string)($o['extracted_text'] ?? '');
            if (!str_contains($text, self::LAB_GRID_HEADER) || str_contains($text, self::LAB_GRID_UNREAD)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the page-image lab reader applies to a document: typed «شهادة مختبر», on a 2021 order (the 2026 contract
     * has no 3070 tests).
     *
     * @param array<string, mixed> $doc wo_documents row
     */
    private function labGridApplies(array $doc): bool
    {
        if ((string)($doc['doc_type'] ?? '') !== 'lab_cert' || !empty($doc['deleted_at'])) {
            return false;
        }
        $st = $this->pdo->prepare('SELECT price_year FROM work_orders WHERE id = :id');
        $st->execute([':id' => (int)($doc['work_order_id'] ?? 0)]);
        return (int)$st->fetchColumn() === 2021;
    }

    /** The text with its LABGRID block (if any) replaced by $block ('' = removed). */
    private static function withLabBlock(string $text, string $block): string
    {
        $at = strpos($text, self::LAB_GRID_HEADER);
        if ($at === false && $block === '') {
            return $text;
        }
        $text = rtrim($at === false ? $text : substr($text, 0, $at));
        return $block === '' ? $text : ($text === '' ? '' : $text . "\n") . $block;
    }

    private const LAB_GRID_UNREAD = self::LAB_GRID_HEADER . "\nLABGRID|unconfirmed|not_read";

    /**
     * A document typed «شهادة مختبر» on a 2021 order: its certificate is read from the page image (scripts/lab_cert.py)
     * and the LABGRID block is appended to the text (an older block is replaced). Every other document — and a 2026 order
     * — keeps the text as it is, and so does a file that holds no certificate page (LAB_GRID_NONE). A reader that fails or
     * runs out of time gives the «unconfirmed» block: nothing is guessed from the text instead.
     *
     * @param array<string, mixed> $doc wo_documents row
     * @param (\Closure(string, array<string, float>): string)|null $reader the block reader (tests only); default lab_cert.py
     */
    public function appendLabGrid(array $doc, string $filePath, string $text, ?\Closure $reader = null): string
    {
        if (!$this->labGridApplies($doc)) {
            return $text;
        }
        $block = '';
        try {
            $prices = $this->labContractPrices();
            if ($prices !== []) {
                $block = trim($reader !== null ? $reader($filePath, $prices) : $this->runLabReader($filePath, $prices));
            }
        } catch (\Throwable $e) {
            error_log('[MI PRO] lab certificate reader, document #' . (int)($doc['id'] ?? 0) . ': ' . $e->getMessage());
        }
        if ($block === self::LAB_GRID_NONE) {
            return self::withLabBlock($text, '');
        }
        return self::withLabBlock($text, str_starts_with($block, self::LAB_GRID_HEADER) ? $block : self::LAB_GRID_UNREAD);
    }

    /** @param array<string, float> $prices */
    private function runLabReader(string $filePath, array $prices): string
    {
        $script = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'lab_cert.py';
        $py = is_file($script) && is_file($filePath) ? $this->pythonPath() : null;
        if ($py === null) {
            return '';
        }
        $arg = implode(',', array_map(static fn(int|string $c, float $p): string => $c . '=' . number_format($p, 2, '.', ''),
            array_keys($prices), $prices));
        if ((int)ini_get('max_execution_time') !== 0) { // only raise a web request's limit, never put one on the CLI
            @set_time_limit((int)self::LAB_GRID_TIMEOUT_SECONDS + 60);
        }
        // the page images go to a folder of this run: removed here even when the reader is killed
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mipro_lab_' . bin2hex(random_bytes(6));
        if (!@mkdir($tmp, 0700, true)) {
            return '';
        }
        try {
            $raw = $this->runCli([$py, '-I', '-B', $script, $filePath, '--prices', $arg, '--tmp', $tmp], self::LAB_GRID_TIMEOUT_SECONDS);
        } finally {
            foreach (glob($tmp . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmp);
        }
        $decoded = json_decode(trim($raw), true);
        return is_array($decoded) && !empty($decoded['ok']) ? (string)($decoded['text'] ?? '') : '';
    }

    /**
     * The certificate block of one document's reading removed (saved the normal way, the old reading archived), for a
     * document that is no longer «شهادة مختبر»: its page-image counts no longer count. A reading verified by hand is the
     * person's own and is never cut. What the text reading still infers is held by the needs_confirm of lab cards
     * (DocumentRepository::hasCertificateLikeDocument).
     */
    public function dropLabGrid(int $workOrderId, int $docId): bool
    {
        $old = $this->latestForDocument($workOrderId, $docId);
        $text = (string)($old['extracted_text'] ?? '');
        $clean = self::withLabBlock($text, '');
        if ($old === null || $clean === $text || str_starts_with((string)($old['engine'] ?? ''), 'manual-verified')) {
            return false;
        }
        $this->saveResult($workOrderId, $docId, (string)$old['engine'], $clean, (int)$old['confidence']);
        return true;
    }

    /**
     * The lab certificate sections of a split bundle get their reading from the bundle's text (never OCR'd again): after
     * «أعد التقسيم», an upload that was split and «حدّد النوع» → شهادة مختبر, each is read from its own cut file for the
     * LABGRID block (appendLabGrid) and saved the normal way (the old reading archived first). Each is first saved as
     * «راجع», so a missing file, a failure or the time budget never leaves the bundle text's guessed numbers standing.
     * The same for a whole document that became «شهادة مختبر» (IntakeService::checkLabCertificate / changeSectionKind).
     * Never a locked order, never a reading verified by hand.
     *
     * @param list<int> $docIds the documents to look at
     * @param (\Closure(string, array<string, float>): string)|null $reader tests only
     * @return list<int> the sections read from their file
     */
    public function readLabSections(int $workOrderId, DocumentRepository $docRepo, array $docIds, ?\Closure $reader = null): array
    {
        if (!DocumentRepository::splitReady($this->pdo) || WorkOrderRepository::lockedOrder($this->pdo, $workOrderId)) {
            return [];
        }
        $sections = [];
        foreach ($docIds as $docId) {
            $doc = $docRepo->findById($workOrderId, (int)$docId);
            if ($doc === null || (string)($doc['parse_status'] ?? '') === 'split' || !$this->labGridApplies($doc)) {
                continue;
            }
            $old = $this->latestForDocument($workOrderId, (int)$docId);
            $engine = (string)($old['engine'] ?? 'lab-reader');
            if (str_starts_with($engine, 'manual-verified')) {
                continue;
            }
            $text = (string)($old['extracted_text'] ?? '');
            $confidence = (int)($old['confidence'] ?? 0);
            if (!str_contains($text, self::LAB_GRID_HEADER)) {
                $text = self::withLabBlock($text, self::LAB_GRID_UNREAD);
                $this->saveResult($workOrderId, (int)$docId, $engine, $text, $confidence);
            }
            $sections[] = [$doc, $engine, $text, $confidence];
        }
        $done = [];
        $until = microtime(true) + self::LAB_SECTIONS_BUDGET_SECONDS;
        foreach ($sections as [$doc, $engine, $was, $confidence]) {
            $path = $docRepo->getFilePath($doc);
            if (!is_file($path) || microtime(true) >= $until) {
                continue;
            }
            $text = $this->appendLabGrid($doc, $path, $was, $reader);
            if ($text !== $was) {
                $this->saveResult($workOrderId, (int)$doc['id'], $engine, $text, $confidence);
            }
            $done[] = (int)$doc['id'];
        }
        return $done;
    }

    /**
     * Decodes a scanned SEC YSMS0H9 Material Balance screenshot (عرض موازنة المواد YSMS0H9):
     * extracts ordered 8-digit material codes (08xxxxxx), 10-digit MAT GROUP codes (10xxxxxxxx),
     * and disbursed/planned quantities (handling comma decimals like 11932,0 or ,11).
     *
     * @return array<int, array{material_code:string,mat_group:string,qty:float}>
     */
    public static function parseYsms0h9Screen(string $text): array
    {
        $norm = strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        if (!preg_match('/(?:YSMS[0O]H9|موازنة\s*المواد|Update\s*Group)/iu', $norm)) {
            return [];
        }

        // the whole text (both OCR passes) — its table lines «… MAT_GROUP 08xxxxxx» check the column alignment (ysmsColumns)
        $fullText = $norm;
        // a PDF page after the screen (e.g. the warehouse statement of order 173) is not part of the screen's table
        if (preg_match('/YSMS[0O]H9/i', $fullText, $fh, PREG_OFFSET_CAPTURE)
            && ($nextPage = strpos($fullText, '--- PAGE', (int)$fh[0][1])) !== false) {
            $fullText = substr($fullText, 0, $nextPage);
        }
        // If hybrid OCR (WinRT-AR + Tesseract) concatenated two passes of the same YSMS0H9 screen,
        // keep only the clean primary pass before the second YSMS0H9 header!
        if (preg_match_all('/YSMS[0O]H9/i', $norm, $hdrPos, PREG_OFFSET_CAPTURE) && count($hdrPos[0]) >= 2) {
            $secondOffset = (int)$hdrPos[0][1][1];
            if ($secondOffset > 80) {
                $norm = substr($norm, 0, $secondOffset);
            }
        }

        // Extract unique 8-digit SEC material codes (08xxxxxx) in visual order
        $matCodes = [];
        if (preg_match_all('/(?<!\d)(08\d{6})(?!\d)/', $norm, $mcMatches)) {
            foreach ($mcMatches[1] as $mc) {
                if (!in_array($mc, $matCodes, true)) {
                    $matCodes[] = $mc;
                }
            }
        }
        if ($matCodes === []) {
            return [];
        }

        // Extract unique 10-digit MAT GROUP codes (10xxxxxxxx) in visual order
        $matGroups = [];
        if (preg_match_all('/(?<!\d)(10\d{8})(?!\d)/', $norm, $mgMatches)) {
            foreach ($mgMatches[1] as $mg) {
                if (!in_array($mg, $matGroups, true)) {
                    $matGroups[] = $mg;
                }
            }
        }

        // Extract quantities from the first clean numeric column after الكمية المصروفة / التقديرية (e.g., 11932,0 / 53,0 / ,11).
        // AG-5 (order 173): every cell of the column keeps its row — an OCR-garbled cell («I,OO» for 1,00) is read through
        // the OCR digit confusions (ysmsQtyCell); a cell that still cannot be read stays in its row as null, so the
        // quantities below it never shift up onto the wrong material.
        $qtys = [];
        if (preg_match('/(?:المصروفة\s*الكمية|التقديرية\s*الكمية|الكمية\s*المصروفة|الكمية\s*التقديرية)(.*?)(?:الفعطية|الفعلية|Update|MAT\s*GROUP|الالشاعات)/su', $norm, $qBlock)) {
            foreach (preg_split('/\r?\n/', trim($qBlock[1])) ?: [] as $ql) {
                $ql = trim($ql);
                // a cell of the column: digits, separators and the letters OCR confuses with digits — any other line is not a cell
                if ($ql === '' || preg_match('/^[\d\s,.\x{066B}\x{066C}IlOo|!]+$/u', $ql) !== 1) {
                    continue;
                }
                // reviewer M-2 (2026-12-09): a line of table borders only («|», «! |») is not a cell — no extra row
                if (preg_match('/^[|!\s]+$/u', $ql) === 1) {
                    continue;
                }
                $qtys[] = self::ysmsQtyCell($ql);
            }
        }

        // UDS materials (2026-12-09): every one of the 5 columns read as its own block, same null / review rule per cell
        $cols = self::ysmsColumns($norm, $fullText, $matCodes);
        $found = $cols['_found'];

        $out = [];
        foreach ($matCodes as $idx => $mc) {
            $q = $qtys[$idx] ?? null;
            $row = [
                'material_code' => $mc,
                'mat_group'     => $matGroups[$idx] ?? '',
                // not read (garbled cell, or the column is shorter than the codes) = null + needs_review, never 0 or a neighbour's value
                'qty'           => $q === null ? null : round($q, 3),
                'needs_review'  => $q === null,
            ];
            $review = [];
            foreach (array_keys(self::YSMS_COLUMNS) as $ck) {
                $v = $cols[$ck][$idx] ?? null;
                $row[$ck] = $v === null ? null : round($v, 3);
                if ($v === null) {
                    $review[] = $ck;
                }
            }
            // the columns whose cell of this row was not read (null) — each one is reviewed, never filled by a guess
            $row['columns_review'] = $review;
            // the columns whose header is on the screen (found + null cell = not read; not found = the column is absent)
            $row['columns_found'] = $found;
            // the screen's own balance (HORUS WH engine/ingest.py:54-73, ADR-056): «الفعلية» − «المصروفة» + «المعادة» =
            // «المتبقية» within ±0.011. A row that does not add up has a misread cell: it is not a reading (check = fault,
            // MaterialScreenFill keeps it unread with the reason). A column ratio is never checked.
            [$row['check'], $row['fault']] = self::ysmsIdentity($row);
            $out[] = $row;
        }
        return $out;
    }

    /**
     * YSMS0H9 row identity: «الفعلية» − «المصروفة» + «المعادة» = «المتبقية» within ±0.011 (HORUS WH engine/ingest.py:65).
     * Returns [check, fault]: 'ok' / 'fault' (with why) when the four cells were read, 'unchecked' when one of them is null
     * (not read, or its column is not on the screen) — nothing to check against, the read cells stay as they are.
     *
     * @param array<string, mixed> $row a parseYsms0h9Screen row (actual / disbursed / returned / remaining)
     * @return array{0:string,1:string}
     */
    public static function ysmsIdentity(array $row): array
    {
        $a = $row['actual'] ?? null;
        $d = $row['disbursed'] ?? null;
        $r = $row['returned'] ?? null;
        $m = $row['remaining'] ?? null;
        if ($a === null || $d === null || $r === null || $m === null) {
            return ['unchecked', ''];
        }
        // «المتبقية» is read as its size (SAP prints an over-issue with a trailing minus, «20,00-», and the OCR loses that
        // sign as often as it keeps it): compared without sign, like the warehouse statement's «المتبقي» (warehouseIdentity)
        if (abs(abs((float)$a - (float)$d + (float)$r) - abs((float)$m)) < 0.011) {
            return ['ok', ''];
        }
        $f = static fn($v): string => rtrim(rtrim(number_format((float)$v, 3, '.', ''), '0'), '.');
        return ['fault', 'صف YSMS0H9 مش متسق مع صفّه: الفعلية ' . $f($a) . ' − المصروفة ' . $f($d) . ' + المعادة ' . $f($r)
            . ' ≠ المتبقية ' . $f($m) . ' — خلية مقروءة غلط (OCR)'];
    }

    /**
     * The five quantity columns of the UDS «عرض موازنة المواد YSMS0H9» screen. The OCR lists each column as its header
     * («الكمية X», Arabic words often reversed: «X الكمية») followed by its cells, one per material row.
     *
     * @var array<string, string> key => header word (regex alternatives)
     */
    public const YSMS_COLUMNS = [
        'remaining' => 'المتبقية',
        'returned'  => 'المعادة',
        'disbursed' => 'المصروفة',
        'actual'    => 'الفعلية|الفعطية',
        'estimated' => 'التقديرية',
    ];

    /**
     * Reads every YSMS0H9 quantity column as its own block (UDS materials 2026-12-09). A block runs from its header to the
     * next header / MAT GROUP / Update / a code; its cells go through ysmsQtyCell (an unreadable cell = null on its row).
     * A short garbled line (≤ 10 characters with a digit) is a cell read as null; any other text ends the block.
     * When a block has as many cells as there are codes, cell i is row i. When it has fewer (the OCR dropped a cell), the
     * cells are placed only through the table lines of the screen («… 1010101007 08111007»: each line lists that row's
     * numbers): the one and only order-keeping placement where every cell is on a line that has its value is used; none or
     * more than one = the whole column is null (review). A cell never moves onto a neighbour's row by guess.
     *
     * @param list<string> $matCodes
     * @return array<string, list<?float>|list<string>> column key => one value (or null) per code; '_found' => the keys whose header was found
     */
    private static function ysmsColumns(string $primary, string $full, array $matCodes): array
    {
        $n = count($matCodes);
        $hdr = [];
        foreach (self::YSMS_COLUMNS as $key => $word) {
            if (preg_match('/(?:الكمية\h*(?:' . $word . ')|(?:' . $word . ')\h*الكمية)/u', $primary, $hm, PREG_OFFSET_CAPTURE)) {
                $hdr[$key] = [(int)$hm[0][1], (int)$hm[0][1] + strlen($hm[0][0])];
            }
        }
        $stops = array_column($hdr, 0);
        if (preg_match_all('/MAT\s*GROUP|Update|الاتشاءات|الانشاءات|الاشاعات|الالشاعات|(?<!\d)08\d{6}(?!\d)|(?<!\d)10\d{8}(?!\d)/u', $primary, $sm, PREG_OFFSET_CAPTURE)) {
            foreach ($sm[0] as $s) {
                $stops[] = (int)$s[1];
            }
        }
        $rowNums = null; // the table lines, read once when a block needs them

        $out = ['_found' => array_keys($hdr)];
        foreach (array_keys(self::YSMS_COLUMNS) as $key) {
            $out[$key] = array_fill(0, $n, null);
            if (!isset($hdr[$key])) {
                continue;
            }
            $start = $hdr[$key][1];
            $end = strlen($primary);
            foreach ($stops as $s) {
                if ($s >= $start && $s < $end) {
                    $end = $s;
                }
            }
            $cells = [];
            foreach (preg_split('/\r?\n/', substr($primary, $start, $end - $start)) ?: [] as $ln) {
                $ln = trim($ln);
                if ($ln === '' || preg_match('/^[|!\s]+$/u', $ln) === 1) {
                    continue; // empty, or a line of table borders only (reviewer M-2) — not a cell
                }
                if (count($cells) >= $n) {
                    break;
                }
                // SAP prints a negative quantity (an over-issue in «المتبقية») with a trailing minus, «20,00-»: the cell is
                // read as its size — the OCR drops that sign as often as it keeps it (ysmsIdentity compares it unsigned)
                $ln = preg_replace('/^[-\x{2212}]\s*(?=[\dIlOo,])|(?<=[\d,.])\s*[-\x{2212}]$/u', '', $ln) ?? $ln;
                if (preg_match('/^[\d\s,.\x{066B}\x{066C}IlOo|!]+$/u', $ln) === 1) {
                    $cells[] = self::ysmsQtyCell($ln);
                    continue;
                }
                if (mb_strlen($ln) <= 10 && preg_match('/[\d,.]/u', $ln) === 1 && preg_match('/\s/u', $ln) !== 1) {
                    $cells[] = null; // a garbled cell (a stray letter in it): kept on its row, not read
                    continue;
                }
                break; // other text = the column ended
            }
            $k = count($cells);
            if ($k === $n) {
                // as many cells as codes: cell i = row i, unless a table line disagrees (a code the screen shows but the
                // code list missed, e.g. 07xxxxxx, shifts every cell) — then only the line-checked placement is used
                $rowNums ??= self::ysmsRowNumbers($full, $matCodes);
                $agree = true;
                foreach ($cells as $i => $c) {
                    if ($c !== null && isset($rowNums[$i]) && array_filter($rowNums[$i], static fn(float $v): bool => abs($v - $c) < 0.0005) === []) {
                        $agree = false;
                        break;
                    }
                }
                $out[$key] = $agree ? $cells : (self::ysmsAlign($cells, $rowNums, $n) ?? $out[$key]);
            } elseif ($k > 0) {
                $rowNums ??= self::ysmsRowNumbers($full, $matCodes);
                $placed = self::ysmsAlign($cells, $rowNums, $n);
                if ($placed !== null) {
                    $out[$key] = $placed;
                }
            }
        }
        return $out;
    }

    /**
     * The numbers of each material row on the table lines of a YSMS0H9 screen (the Tesseract pass prints a row as
     * «0,00 0,00 13050,00 13050,00 13050,00 1010102003 08114004»). Row = the code on the line (a line with two codes is
     * not used); a number = a token read by ysmsQtyCell (codes and groups are longer, never a quantity).
     *
     * @param list<string> $matCodes
     * @return array<int, list<float>> row index => numbers on its line (rows without a line are absent)
     */
    private static function ysmsRowNumbers(string $full, array $matCodes): array
    {
        $idx = array_flip($matCodes);
        $out = [];
        foreach (preg_split('/\r?\n/', $full) ?: [] as $ln) {
            if (preg_match_all('/(?<!\d)0?(8\d{6})(?!\d)/', $ln, $cm) !== 1) {
                continue;
            }
            $code = '0' . $cm[1][0];
            if (!isset($idx[$code]) || isset($out[$idx[$code]])) {
                continue;
            }
            $nums = [];
            if (preg_match_all('/\d[\d,.]*/', $ln, $tm)) {
                foreach ($tm[0] as $tok) {
                    $v = self::ysmsQtyCell(rtrim($tok, ',.'));
                    if ($v !== null) {
                        $nums[] = $v;
                    }
                }
            }
            if ($nums !== []) {
                $out[$idx[$code]] = $nums; // a bare code line (the WinRT pass lists the codes alone) is not a table line
            }
        }
        return $out;
    }

    /**
     * Places k < n cells of one column on their rows: the unique order-keeping placement where every read cell is on a
     * row whose table line has that value (an unread cell fits any row that has a line). Null = none or ambiguous.
     *
     * @param list<?float> $cells
     * @param array<int, list<float>> $rowNums
     * @return list<?float>|null
     */
    private static function ysmsAlign(array $cells, array $rowNums, int $n): ?array
    {
        $k = count($cells);
        $fits = static function (int $i, int $j) use ($cells, $rowNums): bool {
            if (!isset($rowNums[$i])) {
                return false;
            }
            if ($cells[$j] === null) {
                return true;
            }
            foreach ($rowNums[$i] as $v) {
                if (abs($v - $cells[$j]) < 0.0005) {
                    return true;
                }
            }
            return false;
        };
        // ways[i][j] = number of placements of cells j.. on rows i.. (capped at 2: one or «more than one»)
        $ways = [];
        for ($i = $n; $i >= 0; $i--) {
            for ($j = $k; $j >= 0; $j--) {
                if ($j === $k) {
                    $ways[$i][$j] = 1;
                } elseif ($i === $n) {
                    $ways[$i][$j] = 0;
                } else {
                    $ways[$i][$j] = min(2, $ways[$i + 1][$j] + ($fits($i, $j) ? $ways[$i + 1][$j + 1] : 0));
                }
            }
        }
        if ($ways[0][0] !== 1) {
            return null;
        }
        $out = array_fill(0, $n, null);
        for ($i = 0, $j = 0; $j < $k && $i < $n; $i++) {
            if ($fits($i, $j) && $ways[$i + 1][$j + 1] === 1) {
                $out[$i] = $cells[$j];
                $j++;
            }
        }
        return $out;
    }

    /**
     * Reads a stored YSMS0H9 OCR item context: «YSMS0H9: code|group|qty» (before 2026-12-09) or
     * «YSMS0H9: code|group|qty|actual». An empty qty / actual = that cell was not read (null).
     *
     * @return array{material_code:string,mat_group:string,qty:?float,actual:?float}|null
     */
    public static function ysmsContext(string $context): ?array
    {
        if (preg_match('/^YSMS0H9:\s*([0-9]+)\|([0-9]*)\|([\d.]*)(?:\|([\d.]*))?$/', $context, $ym) !== 1) {
            return null;
        }
        return [
            'material_code' => $ym[1],
            'mat_group'     => $ym[2],
            'qty'           => $ym[3] === '' ? null : (float)$ym[3],
            'actual'        => ($ym[4] ?? '') === '' ? null : (float)$ym[4],
        ];
    }

    /**
     * One quantity cell of the YSMS0H9 «الكمية المصروفة» column, read through the usual OCR digit confusions:
     * I / l / | / ! → 1, O / o → 0, Arabic separators → , / . ; SAP prints «13050,00» (comma decimal) or «,11».
     * Returns null when the cell is still not a number — the caller keeps the row and flags it, nothing is guessed.
     */
    public static function ysmsQtyCell(string $cell): ?float
    {
        // reviewer M-2 (2026-12-09): «|» / «!» at the edges of a cell (or a confusion letter set apart by a space) is the
        // table border, not a 1 — «| 11932,0 |» = 11932, «53,0 l» = 53; a «|» / «!» left inside the number = not read (null)
        $cell = preg_replace(['/^[|!\s]+/u', '/[|!\s]+$/u', '/^[Il]\s+(?=[\dIlOo,])/u', '/(?<=[\d,.])\s+[Il]$/u'], '', trim($cell)) ?? '';
        if ($cell === '' || preg_match('/[|!]/', $cell) === 1) {
            return null;
        }
        $c = strtr(trim($cell), ['I' => '1', 'l' => '1', '|' => '1', '!' => '1', 'O' => '0', 'o' => '0',
            "\u{066B}" => ',', "\u{066C}" => ',', ' ' => '']);
        if (preg_match('/^,(\d{1,6})$/', $c, $qm)) {
            return (float)$qm[1];
        }
        // SAP prints two decimals: «1,00» / «20.00»; «1,250» (thousands or 3 decimals?) is ambiguous → null, never guessed
        if (preg_match('/^(\d{1,6})[,.](\d{1,2})$/', $c, $qm)) {
            return (float)($qm[1] . '.' . $qm[2]);
        }
        if (preg_match('/^\d{1,6}$/', $c)) {
            return (float)$c;
        }
        // thousands separator + two decimals, e.g. 13.050,00 or 13,050.00
        if (preg_match('/^(\d{1,3})([.,])(\d{3})(?!\2)[,.](\d{1,2})$/', $c, $qm)) {
            return (float)($qm[1] . $qm[3] . '.' . $qm[4]);
        }
        return null;
    }

    /**
     * Decodes a scanned Contractor Warehouse Material Balance Report screenshot
     * ("تقرير موازنة مواد أمر عمل - جدة", e.g. 252065378.jpeg / 262089911 المستودع.jpeg).
     * Captures exact material codes (fixing common OCR 912xxxx -> 812xxxx slips) and the statement's own cells:
     * «المصروف من الكهرباء» (issued_qty), «المستخدم بالموقع» (used_qty), «رجيع» (returned_qty), «متبقي موازنة» (balance_qty).
     *
     * Statement identity (ADR-174 / HORUS engine/ingest_warehouse.py:113-121, UDS materials 2026-12-09):
     * «المتبقي» = «المصروف» − «المستخدم» − «الرجيع» (OCR often drops the minus sign: compared without sign). The OCR line lists
     * the cells right to left from the description: [المتبقي] [الرجيع] [المستخدم] [المصروف] DESC; a blank cell is simply not
     * printed, so a line with fewer numbers is read every way its cells can sit and only the readings that add up are kept
     * (warehouseIdentity). `check`:
     *  - 'ok'        — the row adds up (one reading, or every reading that adds up gives the same «المستخدم»);
     *  - 'unchecked' — a cell of the identity was not read (a garbled cell stays null, never 0): nothing to check against;
     *  - 'zero'      — every cell read is 0: not checked (and nothing used);
     *  - 'fault'     — no reading adds up: a misread / merged cell. The row is returned for review (fault = why) but is NOT a
     *                  reading: the OCR context and MaterialScreenFill never take its «المستخدم بالموقع».
     * A ratio between the columns is never a reason (owner 2026-12-09: «المستخدم في الموقع طبيعي يكون اكتر او اقل»). Only the
     * statement gives «المصروف» / «الرجيع» (never a UDS number). A cell the reading could not place stays null.
     *
     * @return array<int, array{material_code:string,used_qty:?float,issued_qty:?float,returned_qty:?float,balance_qty:?float,check:string,fault:string,total_row:bool,desc_hint:string}>
     */
    public static function parseWarehouseReportScreen(string $text): array
    {
        $norm = strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        // NOT a YSMS0H9 screen. UDS materials (2026-12-09): a PDF that holds both (order 173: page 1 = YSMS0H9, page 2 =
        // the warehouse statement) is read page by page — only the pages without a YSMS0H9 header are the statement.
        if (preg_match('/YSMS[0O]H9/i', $norm)) {
            $pages = preg_split('/^(?=--- PAGE \d+)/m', $norm) ?: [];
            $norm = implode("\n", array_filter($pages, static fn(string $p): bool => str_starts_with($p, '--- PAGE') && preg_match('/YSMS[0O]H9/i', $p) !== 1));
            if (trim($norm) === '') {
                return [];
            }
        }
        // Must look like a Contractor Warehouse Balance Report
        if (!preg_match('/(?:موازن[ةه]|المصروف|المسنحدم|المستخدم|TOTAL\s+[89]\d{6}|^WHGRID\|)/imu', $norm)) {
            return [];
        }

        // the statement read cell by cell (scripts/extract_pdf.py «WAREHOUSE GRID»): its rows come first; the whole-page
        // OCR lines below only add a code the grid did not read
        // (a grid row that does not add up does not hide an OCR line of the same code that does — it is kept only when no
        // line reads the code)
        $byCode = self::warehouseGridRows($norm);
        // reviewer batch 12 M2: a grid row that was not checked ('unchecked' — a cell not read — or 'fault') is set aside like
        // a fault, so a whole-page OCR line of the same code that adds up wins over it, TOTAL row or not; it comes back only
        // when no line reads the code
        $gridFaults = array_filter($byCode, static fn(array $g): bool => $g['check'] !== 'ok');
        $byCode = array_diff_key($byCode, $gridFaults);
        $fromGrid = array_fill_keys(array_keys($byCode), true);
        foreach (preg_split('/\r?\n/', $norm) ?: [] as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || str_starts_with($line, 'WHGRID|')) {
                continue;
            }
            if (!preg_match('/(TOTAL|\b2\d{8}\b)\s+([89]\d{6})\b/i', $line, $cm)) {
                continue;
            }
            $code = $cm[2];
            // Correct common Tesseract 8->9 slip on SEC 81xxxx cable/joint/term codes
            if (str_starts_with($code, '911') || str_starts_with($code, '912')) {
                $code = '8' . substr($code, 1);
            }
            if (isset($fromGrid[$code])) {
                continue;
            }
            $isTotal = strtoupper($cm[1]) === 'TOTAL';
            // a material shows its TOTAL row (and, when expanded, per-issue detail rows above it): the TOTAL row wins
            if (isset($byCode[$code]) && ($byCode[$code]['total_row'] || !$isTotal)) {
                continue;
            }
            $prefix = preg_replace('/(?:TOTAL|\b2\d{8}\b)\s+[89]\d{6}.*$/i', '', $line) ?? $line;
            $row = self::warehouseRowCells($prefix);
            if ($row === null) {
                continue;
            }
            // a row is kept when something used is read, or when it was checked (a fault is kept for review); an unchecked
            // row with no «المستخدم» read («a 671677 CABLE…») says nothing
            if ((float)$row['used_qty'] > 0 || $row['check'] === 'fault' || ($row['check'] === 'ok' && (float)$row['issued_qty'] > 0)) {
                $byCode[$code] = ['material_code' => $code] + $row + ['total_row' => $isTotal];
            }
        }
        $byCode += $gridFaults;

        $out = [];
        foreach ($byCode as $r) {
            $out[] = [
                'material_code' => $r['material_code'],
                'used_qty'      => $r['used_qty'],
                'issued_qty'    => $r['issued_qty'],
                'returned_qty'  => $r['returned_qty'],
                'balance_qty'   => $r['balance_qty'], // «متبقي موازنة» as read (its sign is often lost: unsigned)
                'check'         => $r['check'],
                'fault'         => $r['fault'],
                'total_row'     => $r['total_row'],
                'desc_hint'     => $r['desc_hint'],
            ];
        }
        return $out;
    }

    /**
     * The statement identity (ADR-174): «المتبقي» = «المصروف» − «المستخدم» − «الرجيع», «المتبقي» compared without its sign
     * (the OCR often drops the minus). 'zero' = every cell 0 (not checked), 'unchecked' = a cell is null (not read), else
     * 'ok' / 'fault'.
     */
    public static function warehouseIdentity(?float $issued, ?float $used, ?float $returned, ?float $remaining): string
    {
        $vals = [$issued, $used, $returned, $remaining];
        if (in_array(null, $vals, true)) {
            return 'unchecked';
        }
        if (array_filter($vals, static fn(float $v): bool => abs($v) >= 0.0005) === []) {
            return 'zero';
        }
        return abs(abs((float)$remaining) - abs((float)$issued - (float)$used - (float)$returned)) < 0.0005 ? 'ok' : 'fault';
    }

    /**
     * The statement rows read cell by cell by scripts/extract_pdf.py («--- WAREHOUSE GRID (cells) ---» block, one line per
     * table row: «WHGRID|code|TOTAL / WO / |المصروف|المستخدم|الرجيع|المتبقي|description»). Each cell sits in its own column,
     * so nothing is placed by guessing: «» = a blank cell (nothing printed = 0), «?» or anything that is not a number = a
     * cell that was not read (null, the row stays unchecked), «المتبقي» unsigned. The same identity (warehouseIdentity) and
     * the same keep rule as the OCR lines; a material's TOTAL row wins over its detail rows. A code is a 7-digit SEC code
     * (8xxxxxx — the Tesseract 911 / 912 slip read back to 811 / 812, as for the OCR lines) or an 8 / 9-digit one; anything
     * else is not a code (the row is skipped).
     *
     * @return array<string, array<string, mixed>> material code => row (the shape parseWarehouseReportScreen collects)
     */
    private static function warehouseGridRows(string $text): array
    {
        $byCode = [];
        $fmt = static fn(?float $v): string => $v === null ? '—' : rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
        foreach (preg_split('/\r?\n/', $text) ?: [] as $rawLine) {
            $g = explode('|', trim($rawLine));
            if (count($g) < 7 || $g[0] !== 'WHGRID') {
                continue;
            }
            $code = trim($g[1]);
            if (strlen($code) === 7 && (str_starts_with($code, '911') || str_starts_with($code, '912'))) {
                $code = '8' . substr($code, 1);
            }
            if (preg_match('/^(?:[89]\d{6}|\d{8,9})$/', $code) !== 1) {
                continue;
            }
            $isTotal = strtoupper(trim($g[2])) === 'TOTAL';
            if (isset($byCode[$code]) && ($byCode[$code]['total_row'] || !$isTotal)) {
                continue;
            }
            $cell = static function (string $c, bool $signed): ?float {
                $c = trim($c);
                if ($c === '') {
                    return 0.0; // a blank cell: nothing printed
                }
                if (preg_match($signed ? '/^-?\d+(?:\.\d+)?$/' : '/^\d+(?:\.\d+)?$/', $c) !== 1) {
                    return null; // «?» / a garbled cell: not read
                }
                return abs((float)$c);
            };
            $iss = $cell($g[3], false);
            $used = $cell($g[4], false);
            $ret = $cell($g[5], false);
            $bal = $cell($g[6], true);
            $check = self::warehouseIdentity($iss, $used, $ret, $bal);
            $fault = $check === 'fault'
                ? 'صف بيان المستودع مش متسق مع صفّه: المصروف ' . $fmt($iss) . ' − المستخدم ' . $fmt($used) . ' − الرجيع ' . $fmt($ret)
                    . ' ≠ المتبقي ' . $fmt($bal) . ' — خلية مقروءة غلط (OCR)'
                : '';
            if ((float)$used > 0 || $check === 'fault' || ($check === 'ok' && (float)$iss > 0)) {
                $byCode[$code] = ['material_code' => $code, 'used_qty' => $used, 'issued_qty' => $iss, 'returned_qty' => $ret,
                    'balance_qty' => $bal, 'check' => $check, 'fault' => $fault, 'desc_hint' => Helpers::strSub(trim((string)($g[7] ?? '')), 0, 120),
                    'total_row' => $isTotal];
            }
        }
        return $byCode;
    }

    /**
     * The statement grid block of a stored warehouse statement (image, or the scanned pages of a PDF), read again from the
     * file by scripts/extract_pdf.py --warehouse-grid — without OCR-ing the whole page again. '' when the file is not that
     * table or the reader is not installed. Used by the batch-12 re-read of the stored statements (migration 060).
     */
    public function warehouseGridText(string $filePath): string
    {
        $script = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'extract_pdf.py';
        if (!is_file($script) || !is_file($filePath)) {
            return '';
        }
        $py = $this->pythonPath();
        if ($py === null) {
            return '';
        }
        // review L1 (batch 31): -I / -B and a total timeout, as DrawingReader::runReader
        $decoded = json_decode(trim($this->runCli([$py, '-I', '-B', $script, '--warehouse-grid', $filePath], self::WAREHOUSE_GRID_TIMEOUT_SECONDS)), true);
        return is_array($decoded) && !empty($decoded['ok']) ? trim((string)($decoded['text'] ?? '')) : '';
    }

    /** The marker line of the grid block (scripts/extract_pdf.py WH_GRID_HEADER). */
    public const WAREHOUSE_GRID_HEADER = '--- WAREHOUSE GRID (cells) ---';

    /**
     * The cells of one statement line (the text before «TOTAL code» / «WO code»): the numbers before the description, read
     * right to left as [المتبقي] [الرجيع] [المستخدم] [المصروف]. A blank cell is not printed, so a line with 2 or 3 numbers is
     * read every way its cells can sit (blank = 0) and checked (warehouseIdentity); a garbled cell («2B», «Fry», «©») is a
     * cell that was not read (null) and leaves the row unchecked. Null = no cell before the description and none inside it.
     *
     * @return array{used_qty:?float,issued_qty:?float,returned_qty:?float,balance_qty:?float,check:string,fault:string,desc_hint:string}|null
     */
    private static function warehouseRowCells(string $prefix): ?array
    {
        $prefix = trim($prefix);
        // the description starts at its first word of 4+ letters (CABLE / JOINT / TERM / CONN …); a shorter letter token
        // before it is a garbled cell, unless two of them stand together (then they are the description's first words)
        $toks = preg_split('/\s+/u', $prefix) ?: [];
        $descAt = count($toks);
        foreach ($toks as $i => $t) {
            if (preg_match('/[A-Za-z]{4,}/', $t) === 1) {
                $descAt = $i;
                break;
            }
        }
        $cellToks = array_slice($toks, 0, $descAt);
        $letters = static fn(string $t): bool => preg_match('/^[^\d]*[A-Za-z][^\d]*$/u', $t) === 1;
        $tail = 0;
        for ($i = count($cellToks) - 1; $i >= 0 && $letters($cellToks[$i]); $i--) {
            $tail++;
        }
        if ($tail >= 2) {
            $cellToks = array_slice($cellToks, 0, count($cellToks) - $tail);
            $descAt -= $tail;
        }
        $desc = trim(implode(' ', array_slice($toks, $descAt)));
        // the leading noise before the first number («cH LiST/» …) is not a cell
        while ($cellToks !== [] && preg_match('/\d/', $cellToks[0]) !== 1 && mb_strlen($cellToks[0]) > 2) {
            array_shift($cellToks);
        }
        $cells = [];
        foreach ($cellToks as $t) {
            $c = preg_replace('/^[\-“"”\'‘’=—_]+|[.,;:)\]]+$/u', '', $t) ?? $t;
            if ($c === '') {
                continue; // a minus sign / dash read apart from its number
            }
            $cells[] = preg_match('/^\d+(?:\.\d+)?$/', $c) === 1 ? (float)$c : null;
        }
        if ($cells === []) {
            // «CABLE slo ZH 1 joint kt 185/500 …»: the OCR put the only number inside the description — «المستخدم بالموقع»
            if (preg_match('/\b(\d{1,5})\s+(joint|cable|term|conn|pillar|duct|rmu)/iu', $prefix, $nm)) {
                return ['used_qty' => (float)$nm[1], 'issued_qty' => null, 'returned_qty' => null, 'balance_qty' => null,
                    'check' => 'unchecked', 'fault' => '', 'desc_hint' => Helpers::strSub(trim(substr($prefix, (int)strpos($prefix, $nm[2]))), 0, 120)];
            }
            return null;
        }
        $cells = array_slice($cells, -4);
        $n = count($cells);
        // the ways the cells can sit, right to left from the description; blank (not printed) = 0
        $ways = match ($n) {
            4 => [['rem' => $cells[0], 'ret' => $cells[1], 'used' => $cells[2], 'iss' => $cells[3]]],
            3 => [['rem' => $cells[0], 'ret' => 0.0, 'used' => $cells[1], 'iss' => $cells[2]],
                  ['rem' => 0.0, 'ret' => $cells[0], 'used' => $cells[1], 'iss' => $cells[2]]],
            2 => [['rem' => $cells[0], 'ret' => 0.0, 'used' => $cells[1], 'iss' => 0.0],
                  ['rem' => 0.0, 'ret' => 0.0, 'used' => $cells[0], 'iss' => $cells[1]]],
            default => [['rem' => 0.0, 'ret' => 0.0, 'used' => $cells[0], 'iss' => 0.0],
                        ['rem' => 0.0, 'ret' => 0.0, 'used' => 0.0, 'iss' => $cells[0]]],
        };
        $res = static fn(array $w, string $check, string $fault): array => ['used_qty' => $w['used'], 'issued_qty' => $w['iss'],
            'returned_qty' => $w['ret'], 'balance_qty' => $w['rem'], 'check' => $check, 'fault' => $fault, 'desc_hint' => Helpers::strSub($desc, 0, 120)];
        if (in_array(null, $cells, true)) {
            // a cell was not read: the cells are taken where a full row puts them (the returned one blank), unchecked
            $w = $ways[0];
            if ($n === 2 && $cells[0] === null) {
                $w = ['rem' => null, 'ret' => null, 'used' => null, 'iss' => $cells[1]]; // «? N»: nothing used is read
            } elseif ($n === 1) {
                $w = ['rem' => null, 'ret' => null, 'used' => null, 'iss' => null];
            } else {
                $w['ret'] = null; // not printed or not read: not known
            }
            return $res($w, 'unchecked', '');
        }
        $ok = [];
        foreach ($ways as $w) {
            $st = self::warehouseIdentity($w['iss'], $w['used'], $w['ret'], $w['rem']);
            if ($st === 'zero') {
                return $res($w, 'zero', '');
            }
            if ($st === 'ok') {
                $ok[] = $w;
            }
        }
        $fmt = static fn(?float $v): string => $v === null ? '—' : rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
        if ($ok === []) {
            $w = $ways[0];
            return $res($w, 'fault', 'صف بيان المستودع مش متسق مع صفّه: الأرقام المقروءة ' . implode(' ', array_map($fmt, $cells))
                . ' — المتبقي ≠ المصروف − المستخدم − الرجيع بأي ترتيب للخانات (خلية مقروءة غلط أو خانتين اتدمجوا)');
        }
        $w = $ok[0];
        foreach (array_slice($ok, 1) as $o) {
            if (abs($o['used'] - $w['used']) >= 0.0005) {
                return $res(['used' => null, 'iss' => null, 'ret' => null, 'rem' => null], 'fault',
                    'صف بيان المستودع ينفع يتقري بأكتر من طريقة مختلفة في المستخدم (' . implode(' ', array_map($fmt, $cells)) . ') — مش معروف أنهي خانة فاضية');
            }
            // the ways agree on «المستخدم»; a cell they place differently is not known (null)
            foreach (['iss', 'ret', 'rem'] as $k) {
                if ($w[$k] !== null && abs($o[$k] - $w[$k]) >= 0.0005) {
                    $w[$k] = null;
                }
            }
        }
        return $res($w, 'ok', '');
    }

    /**
     * The AutoCAD sketch items of one document text (digits already normalized): surface lengths AS / NG / T / I / CP /
     * CONC, SP marks, crossing pipes «NXmP» and protected street widths — the part of detectEntities that reads the sketch.
     * Static and pure, so a stored text can be read again with the current rules (trenchRowsFromOcr).
     *
     * @return list<array{code:string,qty:string,context:string}>
     */
    public static function sketchItems(string $norm): array
    {
        $items = [];

        // The AutoCAD sketch readers below (surface segments, SP, crossings / cable codes, street widths) read ONLY the
        // sketch / legend page(s) of a document of several pages (sketchPagesText): an approved package of 50+ pages summed
        // «742t», «6i», «23232 T» … of every page into kilometres of tiles (242139214: T 3,801.82 m + I 8,418.7 m)
        $sketch = self::sketchPagesText($norm);

        // Owner projects (L asbuilt_reading.py / asbuilt_owner_rules.py): a label the OCR bent is read the one way it can
        // be read — «45.0A5» = AS, «7.0N6» / «7.0NQ» = NG, «2,5NG» = 2.5 NG, «127.5.0AS» = 127.5 AS — and every such
        // correction is listed (item «تصحيح قراءة الكروكي», context SKETCH_FIX; SketchChecks V-57 warns), never silent
        $sketchFix = self::normalizeSketchLabels($sketch);
        $sketch = $sketchFix['text'];

        // AutoCAD SEC Sketch surface segment aggregation (Official As-Built Legend):
        // Handles 3+1AS (= 3m trench + 1m splice allowance), 45.0AS, 18.0NG, 5.0T, 1.5I, 12CP (existing duct, NO trench!), CONC
        $surfaceTotals = ['AS' => 0.0, 'NG' => 0.0, 'T' => 0.0, 'I' => 0.0, 'CP' => 0.0, 'CONC' => 0.0];
        $surfaceCounts = ['AS' => 0, 'NG' => 0, 'T' => 0, 'I' => 0, 'CP' => 0, 'CONC' => 0];
        foreach (self::sketchLabels($sketch) as $seg) {
            $surfaceTotals[$seg['surface']] = round($surfaceTotals[$seg['surface']] + $seg['length'], 2);
            $surfaceCounts[$seg['surface']]++;
        }
        $surfLabels = [
            'AS'   => 'إسفلت كروكي (AS)',
            'NG'   => 'ترابي كروكي (NG)',
            'T'    => 'بلاط كروكي (T)',
            'I'    => 'انترلوك كروكي (I)',
            'CP'   => 'سحب بماسورة قائمة بدون حفر (CP)',
            'CONC' => 'صبة خرسانية كروكي (CONC)',
        ];
        foreach ($surfaceTotals as $k => $tot) {
            if ($tot > 0) {
                $extraNote = ($k === 'CP' && $tot >= 100.0) ? ' — راجع: سحب بماسورة قائمة أم ثقب أفقي HDD؟' : '';
                $items[] = [
                    'code'    => $surfLabels[$k],
                    'qty'     => $tot . ' م (' . $surfaceCounts[$k] . ' مقطع)' . $extraNote,
                    'context' => "{$k}: {$tot}m",
                ];
            }
        }

        // Count SP splice markers on AutoCAD sketches (SP, SP-1, SP-2, SP-3, 2-sp, SP2, 6SP — sketchJoints). The «SP» of the
        // drawing's summary table / legend («SP 19-500», «لحامات … 27 SP») is NOT a joint (owner FIX_262089911_OPTION1):
        // it is the table's own count. The item counts the SP marks on the drawing (as before, without the table's «SP»)
        // and names the table cell when it was read; SketchChecks V-54 warns when they differ
        $joints = self::sketchJoints($sketch);
        $spCount = $joints['drawn'];
        if ($spCount > 0) {
            $items[] = [
                'code'    => 'نقاط لحام SP بالكروكي' . ($joints['table'] !== null ? ' (خلية SP في جدول المخطط = ' . $joints['table'] . ')' : ''),
                'qty'     => (string)$spCount,
                'context' => "SP: count={$spCount}" . ($joints['table'] !== null ? " table={$joints['table']}" : ''),
            ];
        }
        if ($sketchFix['fixes'] !== []) {
            $items[] = [
                'code'    => 'تصحيح قراءة الكروكي',
                'qty'     => count($sketchFix['fixes']) . ' ملصق — راجعها على الرسم',
                'context' => 'SKETCH_FIX: ' . implode('|', array_map(static fn(array $f): string => $f['raw'] . '→' . $f['fixed'], array_slice($sketchFix['fixes'], 0, 20))),
            ];
        }

        // Official As-Built Crossing Pipes annotations: «NXmP» = an N m crossing with m PIPES (decision D2, 2026-12-10: the
        // drawing tables confirm they are pipes — #44 «6X2P»×2 = table «24م», #173 12X4P + 18X4P + 9X1P = table «129م»).
        // They are never cables: no cable voltage or count is taken from them any more (the old «CABLES: mv=…» item that
        // turned 9X → MV / 6X → LV / pipe count → cable count is gone). A label glued to Arabic text («ﺗﻤﺎﻡ18X4P») is read too.
        $crossingTotalPipeM = 0.0;
        $crossingCount = 0;
        foreach (self::crossingPipeLabels($sketch) as $cRow) {
            $crossingTotalPipeM = round($crossingTotalPipeM + ($cRow['length'] * $cRow['pipes']), 2);
            $crossingCount++;
        }
        if ($crossingTotalPipeM > 0) {
            $items[] = [
                'code'    => 'عبور مواسير بالكروكي (LxPP)',
                'qty'     => "{$crossingTotalPipeM} م ({$crossingCount} عبور)",
                'context' => "CROSSING: total_pipe_m={$crossingTotalPipeM}, count={$crossingCount}",
            ];
        }

        // Deep AutoCAD protected street widths: e.g. "2 M", "4 M", "1.3M", "3 M", "6 M". A road width «15.5M» is not one of
        // them (decision D1, #173: «15.5M» was read as a 5 m protected width → R-07 16,739.4 m² with no source): a width
        // preceded by a digit or a decimal point is never matched
        $widthFreq = [];
        if (preg_match_all('/(?<![\d.])(1\.3|1\.5|2|2\.5|3|4|5|6)\s*M\b/i', $sketch, $wm, PREG_SET_ORDER)) {
            foreach ($wm as $wRow) {
                $wKey = (string)((float)$wRow[1]);
                $widthFreq[$wKey] = ($widthFreq[$wKey] ?? 0) + 1;
            }
        }
        if ($widthFreq !== []) {
            arsort($widthFreq);
            $domW = (float)array_key_first($widthFreq);
            $topPairs = [];
            foreach (array_slice($widthFreq, 0, 3, true) as $wk => $wc) {
                $topPairs[] = "{$wk}م ({$wc}×)";
            }
            $items[] = [
                'code'    => 'عروض الشوارع المصانة بالكروكي',
                'qty'     => implode(' · ', $topPairs),
                'context' => "WIDTHS: dominant={$domW}",
            ];
        }
        // review M-C: an explicit street-class note on the drawing («شارع رئيسي / فرعي», «MAIN ROAD») — the only source of
        // the main / sub class besides the user's choice (no mark is NOT main / sub)
        if (preg_match(self::STREET_CLASS_NOTE_RE, $norm) === 1) {
            $items[] = ['code' => 'تصنيف الشارع على الرسم', 'qty' => 'رئيسي / فرعي', 'context' => 'STREET_CLASS: main'];
        }
        // batch 31 (D): the milling mark («كشط … فئة X بعرض N م») is read as its own item — never a length of the asphalt
        // excavation (the AS rows come from the AS labels / the drawing's table only)
        $milling = self::sketchMilling($sketch);
        if ($milling !== null) {
            $items[] = ['code' => 'علامة كشط على الرسم', 'qty' => ($milling['class'] !== null ? 'فئة ' . $milling['class'] : 'فئة غير مقروءة')
                . ($milling['width'] !== null ? ' · عرض ' . self::fmtLen($milling['width']) . ' م' : ' · عرض غير مقروء'),
                'context' => 'MILLING: class=' . ($milling['class'] ?? '?') . ' width=' . ($milling['width'] !== null ? $milling['width'] : '?')];
        }

        return $items;
    }

    /**
     * Crossing pipe labels «NXmP» of a sketch text: an N m crossing with m pipes (decision D2, 2026-12-10: pipes, never
     * cables). The label may be glued to the text before it («ﺗﻤﺎﻡ18X4P», #173) — only a digit or a decimal point right
     * before it breaks it (no «\b», which an Arabic letter defeats under /u). 0 < N ≤ 200, 1 ≤ m ≤ 16.
     *
     * @return list<array{length:float, pipes:int, label:string}>
     */
    public static function crossingPipeLabels(string $sketch): array
    {
        $out = [];
        if (preg_match_all('/(?<![\d.])(\d+(?:\.\d+)?)\s*[xX×]\s*(\d{1,2})\s*P(?![A-Za-z0-9])/u', $sketch, $cm, PREG_SET_ORDER)) {
            foreach ($cm as $cRow) {
                $crossLen = (float)$cRow[1];
                $pipes = (int)$cRow[2];
                if ($crossLen <= 0 || $crossLen > 200 || $pipes <= 0 || $pipes > 16) {
                    continue;
                }
                $out[] = ['length' => $crossLen, 'pipes' => $pipes, 'label' => trim($cRow[0])];
            }
        }
        return $out;
    }

    /**
     * The crossing pipe metres «NXmP» of a stored document text read with the current rule (crossingPipeLabels on the
     * sketch pages, after the label corrections) — the stored CROSSING item of an older read may have missed a label
     * glued to Arabic text (#173: 129 m by the table, the old read 9 m).
     *
     * @return array{total:float, count:int}
     */
    public static function crossingPipeTotal(string $text): array
    {
        $norm = strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        $sketch = self::normalizeSketchLabels(self::sketchPagesText($norm))['text'];
        $total = 0.0;
        $count = 0;
        foreach (self::crossingPipeLabels($sketch) as $c) {
            $total = round($total + $c['length'] * $c['pipes'], 2);
            $count++;
        }
        return ['total' => $total, 'count' => $count];
    }

    /** Order types whose cable work is medium voltage only: an «L.T-» drawing on them is not taken as LV (decision D2). */
    public const MV_ONLY_WO_TYPES = ['21', '23', '29', '350', '450'];

    /** Order types whose cable work is low voltage only: an «H.T-» drawing on them is not taken as MV. */
    public const LV_ONLY_WO_TYPES = ['2', '20', '22', '403', '802', '803', '806'];

    /**
     * The cable voltage a sketch states by its own file name (decision D2, 2026-12-10): the SEC drawings are named
     * «L.T-<wo>…» (low tension) / «H.T-<wo>…» (high tension = MV); the document name or the «PDF_TITLE:» file name
     * (its base name only — the folder «NEW-H.T+L.T» names both) gives it. The order type must not contradict it
     * (MV_ONLY_WO_TYPES / LV_ONLY_WO_TYPES). null = not stated or contradicted: a site question, never a default.
     *
     * @return array{voltage:?string, evidence:string}
     */
    public static function drawingVoltage(string $documentName, string $text, string $woType): array
    {
        $names = [basename(str_replace('\\', '/', $documentName))];
        if (preg_match('/PDF_TITLE:\s*([^\r\n]+)/u', $text, $tm) === 1) {
            $names[] = basename(str_replace('\\', '/', trim($tm[1])));
        }
        $found = [];
        foreach ($names as $n) {
            // review L1: «L.T-» / «H.T-» as a word anywhere in the base name («Extracted pages from H.T-252…»), not only at
            // its start; a name stating both is a conflict (null)
            if (preg_match_all('/(?<![A-Za-z0-9.])(L|H)\.T\s*[-_ ]/i', $n, $vm) > 0) {
                foreach ($vm[1] as $lh) {
                    $found[strtoupper($lh) === 'L' ? 'LV' : 'MV'] = $n;
                }
            }
        }
        if (count($found) !== 1) {
            return ['voltage' => null, 'evidence' => $found === [] ? 'اسم الرسم مفيهوش L.T / H.T' : 'اسم الرسم فيه L.T و H.T مع بعض'];
        }
        $v = (string)array_key_first($found);
        $woType = trim($woType);
        if (($v === 'LV' && in_array($woType, self::MV_ONLY_WO_TYPES, true)) || ($v === 'MV' && in_array($woType, self::LV_ONLY_WO_TYPES, true))) {
            return ['voltage' => null, 'evidence' => "اسم الرسم «{$found[$v]}» عكس نوع الأمر {$woType}"];
        }
        return ['voltage' => $v, 'evidence' => "اسم الرسم «{$found[$v]}»" . ($woType !== '' ? " + نوع الأمر {$woType}" : '')];
    }

    /**
     * The trench rows of one stored OCR result read again with the current sketch rules (decisions D1 / D2, 2026-12-10):
     * the stored text is re-read by sketchItems (street widths, crossings and surfaces as the reader reads them today; the
     * stored items JSON is used only when there is no text), the drawing's own table «حفرية X م» governs the asphalt
     * length (sketchTable), and the voltage comes from the drawing name (drawingVoltage). `$cables` = a cable count
     * given by a source (a person / the owner's BOQ), 0 = none.
     * Batch 27: `$lengthTable` = the drawing reader's table of this same document (readerLengthTable) — its per-surface
     * cells split the surfaces when its total equals the marks (suggestTrenchRows, guide v2 p3 check 1); null = as before.
     *
     * Batch 31 (C, coordinator's design note docs/design_A2_C_D_exit_test_2026-12-11.md §C): `$segmentMarks` = true on a
     * NEW reading of the sketch (an upload / a re-split building the BOQ — BoqPreparationService::buildBoq — and the
     * employee's «نقل أطوال المخطط» — route ocr-to-trench): a row's cable count comes ONLY from the cable marks of its
     * segments (segmentCables, «3-300LT»), never a default, never the extension divided by the excavation; no mark = 0
     * cables and the row names its segments («عدد الكابلات للمقطع X»). false (the default) = the rule as it was (the
     * re-derive of rows already written, migrations 072 / 082: existing trench rows are never rewritten by batch 31).
     *
     * @param array<string, mixed> $ocrRow a wo_ocr_results row (+ original_name from listByOrder)
     * @param array<string, mixed>|null $lengthTable network_summary.length_table of the drawing reader, same document
     * @return array{rows:array<int,array<string,mixed>>, sp_count:int, lv:int, mv:int, cable_note:string, voltage:?string, voltage_evidence:string, table_asphalt:?float, table_split:bool}
     */
    public static function trenchRowsFromOcr(array $ocrRow, string $woType, int $cables = 0, ?array $lengthTable = null, bool $segmentMarks = false): array
    {
        $text = (string)($ocrRow['extracted_text'] ?? '');
        $norm = strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        $items = trim($text) !== '' ? self::sketchItems($norm) : (json_decode((string)($ocrRow['extracted_items_json'] ?? '[]'), true) ?: []);
        $table = trim($text) !== '' ? self::sketchTable($text)['dug'] : null;
        $volt = self::drawingVoltage((string)($ocrRow['original_name'] ?? ''), $text, $woType);
        // batch 31 (D): no drawing-reader table (a vector drawing's) → the table printed under a SCANNED sketch, when the page
        // reading carries it (scripts/asbuilt_table.py), is the base of the rows (guide v2 p1); the vector path is unchanged
        // batch 36: the employee's choices on this document's «راجع» surfaces (TrenchCalcEngine::surfaceChoices), when given
        $scan = $lengthTable === null && trim($text) !== '' ? self::scannedLengthTable($text, (array)($ocrRow['surface_choices'] ?? [])) : null;
        $segments = $segmentMarks ? (trim($text) !== '' ? self::segmentCables($norm) : []) : null;
        $res = self::suggestTrenchRows($items, $volt['voltage'], $cables, $table, $volt['evidence'], self::tableSurfaceCells($lengthTable), $scan, $segments);
        return $res + ['voltage' => $volt['voltage'], 'voltage_evidence' => $volt['evidence'], 'table_asphalt' => $table, 'scanned_table' => $scan];
    }

    /**
     * Converts extracted AutoCAD sketch symbols (AS/NG/T/I/CONC + 2M/4M widths) into structured trench row suggestions
     * clearly marked for human review.
     *
     * Decision D2 (2026-12-10): the cable voltage / count of a row is never inferred — never a default «1 MV cable», never
     * a crossing label (those are pipes). `$voltage` = what the drawing states (drawingVoltage): LV = the LV 1–3 cable
     * family (one excavation item and one trench width 0.40 m for 1, 2 or 3 cables — TrenchCalcEngine::lvWidth), MV =
     * `$cables` MV cables when a source gives the count, else 0. No voltage / no MV count = 0 cables: the row stays in the
     * trench table, counts in nothing (TrenchCalcEngine::accumulate) and its note asks the site for the cables.
     * Decision D1: the drawing's own table «حفرية X م» (`$tableAsphalt`, OcrService::sketchTable) governs the asphalt
     * length when the labels sum to something else (#173: labels 3,639 incl. the «999.0AS» artifact, table 2,638.5).
     * Review M7 (2026-12-10): the value read after «حفرية» is the ASPHALT cell, not the total excavation — «حفرية» is the
     * group header over the cells أسفلت / سحب / ترابي / بلاط / صبة, and the text gives the first cell (أسفلت) right after
     * it. Evidence: #173 table «حفرية 2638.5 · 129 · 141.5 · 42» vs the signed «بيان الأعمال المنفذة» p5 (asphalt rows
     * 1055+417+13+240+233+672 = 2,630 + the 8.5 m joint pit, earth 132+9.5 = 141.5, tiles 23+19 = 42; total excavation
     * 2,813.5 ≠ 2,638.5); on 9 LV drawings (#44 #47 #53 #54 #57 #61 #63 …) the cell equals Σ AS labels exactly and the
     * next cells equal Σ T / Σ NG. So it governs the AS row only; the NG / T / I / CONC rows keep their own labels.
     * Batch 27 (owner's guide v2 p3 «ضوابط تدقيق ميدانية» 1, 262027502): with the table's per-surface cells (`$tableCells`,
     * tableSurfaceCells) whose dug total equals the dug marks' total within ±0.5 m (guide p2 §3), the difference between
     * a surface's marks and its cell is a SURFACE SPLIT, not a length error: the table governs every dug surface — one row
     * per non-blank cell with the cell's length, each surface by its own items (AS asphalt, NG earth, T / CER tiles, CONC
     * earth excavation + 301010308 + 306020009 — TrenchCalcEngine::accumulate); a surface with marks and a blank cell has
     * no row (#46: marks 3.5AS + 31.0AS + 0.5AS = 35 vs table أسفلت 32 + صبة 3 = 35 → AS 32 + CONC 3, never 35 asphalt).
     * Totals that differ, an unread cell, or a T cell over both T and I marks (which tile is unknown) = as before.
     *
     * Batch 31 (D, owner's guide v2 p1 «جدول الحفرية والتمديد المطبوع أسفل المخطط هو الأساس», coordinator's design note
     * docs/design_A2_C_D_exit_test_2026-12-11.md): `$baseTable` = the table printed under a SCANNED sketch
     * (scannedLengthTable). It is the base: every dug surface the table states gives its row with the cell's length (a
     * blank cell = no row), whatever the marks say; a cell not read / a column whose header was not read leaves that
     * surface on its marks (never guessed). The marks are compared (tableBaseCompare): ≤ 0.5 m متطابق, ≤ 2 % the table,
     * above = the rows still take the table and carry TABLE_REVIEW_MARK (RulesEngine V-62 blocks: «راجع»). Documented
     * conflict: HORUS (DrawingSummaryCheck) reads the table for comparison only; the guide v2 (the owner's newer document)
     * says base — the guide wins. A vector drawing's table (`$tableCells`) keeps the batch-27 split rule as it was.
     *
     * Batch 31 (C): `$segments` (segmentCables) given = the cable count of each row from its segments' marks only
     * (segmentRowCables); `$voltage` / `$cables` and the LV 1–3 band of review L2 are then not used. null = as before.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array{cells: array<string, float>, dug: float, cp: float}|null $tableCells
     * @param array<string, mixed>|null $baseTable scannedLengthTable
     * @param list<array<string, mixed>>|null $segments segmentCables
     * @return array{rows:array<int,array<string,mixed>>,sp_count:int,lv:int,mv:int,cable_note:string,table_split:bool,table_base:?array}
     */
    public static function suggestTrenchRows(array $items, ?string $voltage = null, int $cables = 0, ?float $tableAsphalt = null, string $voltageEvidence = '', ?array $tableCells = null, ?array $baseTable = null, ?array $segments = null): array
    {
        $domWidth = 0.0;
        $spCount = 0;
        $classMain = false;
        foreach ($items as $it) {
            $ctx = (string)($it['context'] ?? '');
            if ($ctx === 'STREET_CLASS: main') {
                $classMain = true;
            } elseif (preg_match('/^WIDTHS:\s*dominant=(\d+(?:\.\d+)?)/', $ctx, $wm)) {
                $domWidth = (float)$wm[1];
            } elseif (preg_match('/^SP:\s*count=(\d+)/', $ctx, $spm)) {
                $spCount = (int)$spm[1];
            }
        }
        $cables = max(0, $cables);
        $lv = 0;
        $mv = 0;
        $ev = $voltageEvidence !== '' ? ' (' . $voltageEvidence . ')' : '';
        if ($segments !== null) {
            $cableNote = ''; // batch 31 (C): per row, from its segments' marks (segmentRowCables)
        } elseif ($voltage === 'LV') {
            // review L2 (documented, not changed): an LV row with no count keeps lv_cables = 1 standing for the 1–3 band —
            // 1, 2 or 3 cables give the same excavation item and the same 0.40 m width (TrenchCalcEngine::lvWidth); with 0
            // the engine counts the row in nothing (TrenchCalcEngine::accumulate), so the LV excavation the drawing shows
            // would drop. Only «more than 3» changes the item: that is the site question in the note.
            $lv = $cables > 0 ? $cables : 1;
            $cableNote = $cables > 0 ? "منخفض {$cables} كابل{$ev}" : "منخفض 1–3 كابل{$ev} — بند الحفر وعرض الخندق واحد لـ 1–3؛ أكتر من 3 = سؤال للموقع";
        } elseif ($voltage === 'MV' && $cables > 0) {
            $mv = $cables;
            $cableNote = "متوسط {$cables} كابل{$ev}";
        } else {
            $cableNote = ($voltage === 'MV' ? "جهد متوسط{$ev} — عدد الكابلات" : 'جهد الكابل وعدده') . ' مش مقروء من الكروكي: سؤال للموقع (0 كابل = مفيش بند حفر من الصف ده لحد ما الموقع يحدد الجهد والعدد)';
        }

        $marks = [];
        foreach ($items as $it) {
            if (preg_match('/^(AS|NG|T|I|CONC):\s*(\d+(?:\.\d+)?)m$/', (string)($it['context'] ?? ''), $sm) === 1 && (float)$sm[2] > 0) {
                $marks[] = [$sm[1], (float)$sm[2], ''];
            }
        }
        $split = self::tableSplit($marks, $tableCells);
        [$base, $baseCmp] = $tableCells === null && $baseTable !== null ? self::tableBase($marks, $baseTable) : [null, null];
        $governed = $base ?? $split;

        $rows = [];
        $cableRule = null; // batch 34 (G5): cableCountRule, read once when a row has no count
        foreach ($governed ?? $marks as [$surf, $len, $splitNote]) {
            $fields = self::surfaceTrenchFields($surf, $domWidth);
            if ($len <= 0 || $fields === null) {
                continue;
            }
            $tableNote = $governed !== null ? (string)$splitNote : '';
            if ($governed === null && $surf === 'AS' && $tableAsphalt !== null && $tableAsphalt > 0 && self::marksTableStatus($len, $tableAsphalt)['diff_raw'] >= 0.005) {
                $tableNote = ' · جدول المخطط «حفرية ' . self::fmtLen($tableAsphalt) . 'م» بيحكم (ملصقات AS = ' . self::fmtLen($len) . 'م)';
                $len = round($tableAsphalt, 2);
            }
            $protWidth = $fields['protected_width'];
            $widthNote = $protWidth > 0 ? " · عرض مصان {$protWidth}م" : '';
            [$rowLv, $rowMv, $rowCableNote] = $segments !== null ? self::segmentRowCables($segments, $surf, $len) : [$lv, $mv, $cableNote];
            $parts = [[$len, $rowLv, $rowMv, $rowCableNote]];
            if ($segments !== null && $rowLv === 0 && $rowMv === 0) { // batch 34 (G5): the extension table's one cable, or the question
                [$rowLv, $rowMv, $rowCableNote] = self::unmarkedRowCables($cableRule ??= self::cableCountRule($baseTable), $segments, $rowCableNote, $voltage);
                $parts = [[$len, $rowLv, $rowMv, $rowCableNote]];
                if ($rowLv === 0 && $rowMv === 0) {
                    $parts = self::segmentQuestionRows($cableRule, $segments, $surf, $len, $voltage) ?? $parts;
                }
            }
            foreach ($parts as [$len, $rowLv, $rowMv, $rowCableNote]) {
            // review M-C: an AS segment with no width mark and no class note = class pending (no milling, blocker D-18)
            $classMark = '';
            if ($surf === 'AS' && $protWidth <= 0) {
                $classMark = $classMain ? '' : ' ' . TrenchCalcEngine::STREET_CLASS_PENDING;
                $widthNote .= $classMain ? ' · رئيسي/فرعي من ملاحظة على الرسم' : '';
            }

            $rows[] = [
                'street_layer'    => $fields['street_layer'],
                'soil_type'       => $fields['soil_type'],
                'lv_cables'       => $rowLv,
                'mv_cables'       => $rowMv,
                'length_m'        => $len,
                'protected_width' => $protWidth,
                'use_paver'       => $fields['use_paver'],
                // batch 34 (G5 golden, design §4): a NEW reading (segment marks on) gives a tile row no width of its own — 0 = the
                // trench width (TrenchCalcEngine R-11 $effTileW), as the official quantity model sets it (J9 = V9) and every
                // approved key bills it (262003121 306020003 1.2 = 3 × 0.40, 262008879 306020005 0.48 = 1.2 × 0.40 … 11 of 11);
                // the 0.6 m of surfaceTrenchFields has no source. Rows re-derived by the old rule (072 / 082) keep it.
                'tile_width'      => $segments !== null ? 0.0 : $fields['tile_width'],
                'tile_type'       => $fields['tile_type'],
                // batch 27: a table split note goes first (it must survive the 260-character cut: 072 reads its mark)
                // batch 31 (C): with segment marks the cable note goes right after the surface (the segment names must survive
                // the cut: BoqPreparationService::missingSourceReasons reads «عدد الكابلات للمقطع X» from it)
                'notes'           => Helpers::strSub($segments !== null
                    ? "مستخرج آلياً من الكروكي ({$surf}){$classMark} — {$rowCableNote}{$tableNote}{$widthNote} — يرجى المراجعة البشرية"
                    : ($governed !== null
                    ? "مستخرج آلياً من الكروكي ({$surf}){$classMark}{$tableNote} — {$cableNote}{$widthNote} — يرجى المراجعة البشرية"
                    : "مستخرج آلياً من الكروكي ({$surf}){$classMark} — {$cableNote}{$tableNote}{$widthNote} — يرجى المراجعة البشرية"), 0, 260),
            ];
            }
        }

        if ($segments !== null) { // one count for the whole drawing only when every row has the same one
            $pairs = array_unique(array_map(static fn(array $r): string => $r['lv_cables'] . '/' . $r['mv_cables'], $rows));
            [$lv, $mv] = count($pairs) === 1 ? array_map('intval', explode('/', (string)reset($pairs))) : [0, 0];
            $cableNote = implode(' · ', array_unique(array_map(static fn(array $r): string => (string)preg_replace('/^مستخرج آلياً من الكروكي \([A-Z]+\)[^—]*— ([^—]+).*$/u', '$1', (string)$r['notes']), $rows)));
            $cableNote = trim((string)preg_replace('/\s+·/u', ' ·', $cableNote));
        }
        // batch 34 (coordinator 2026-12-11): the rule silent on an LV table that states a pull («سحب») → the pull asked too, one
        // row per pull segment (out of every quantity), so V-64 counts the pulled cable from the employee's answer, never a guess
        if ($segments !== null && $cableRule !== null && !$cableRule['holds'] && $cableRule['s'] !== null && $voltage !== 'MV') {
            foreach (self::pullQuestionRows((float)$cableRule['pull'], $segments) as $pr) {
                $rows[] = $pr;
            }
        }
        return ['rows' => $rows, 'sp_count' => $spCount, 'lv' => $lv, 'mv' => $mv, 'cable_note' => $cableNote, 'table_split' => $split !== null,
            'table_base' => $baseCmp];
    }

    /**
     * Batch 34 (coordinator 2026-12-11): the pull rows of a scanned table — `$pull` = Σ its «سحب» cells (cableCountRule,
     * a copy page left out) — one row per CP segment of the drawing when they sum to it (±5 mm), else one row of its
     * length; each asks CABLE_QUESTION_PULL (a CP segment with its own cable mark keeps it). Layer PULL_LAYER,
     * calc_excluded = 1: no excavation, no BOQ item. [] when no pull is stated.
     *
     * @param list<array<string, mixed>> $segments segmentCables
     * @return list<array<string, mixed>>
     */
    private static function pullQuestionRows(float $pull, array $segments): array
    {
        if ($pull <= 0) {
            return [];
        }
        $own = array_values(array_filter($segments, static fn(array $g): bool => $g['surface'] === 'CP' && (float)$g['length'] > 0));
        $parts = $own !== [] && abs(array_sum(array_map(static fn(array $g): float => (float)$g['length'], $own)) - $pull) <= 0.005
            ? $own : [['label' => 'سحب ' . self::fmtLen($pull) . 'م', 'surface' => 'CP', 'length' => $pull, 'lv' => null, 'mv' => null, 'mark' => '', 'conflict' => false]];
        $out = [];
        foreach ($parts as $g) {
            [$lv, $mv, $note] = self::segmentRowCables([$g], 'CP', (float)$g['length']);
            if ($lv === 0 && $mv === 0) {
                $note = (string)preg_replace('/، أدخله في جدول الحفر$/u', '', $note) . ' — ' . self::CABLE_QUESTION_MARK . self::CABLE_QUESTION_PULL;
            }
            $out[] = ['street_layer' => self::PULL_LAYER, 'soil_type' => 'عاديه', 'lv_cables' => $lv, 'mv_cables' => $mv, 'length_m' => round((float)$g['length'], 3),
                'protected_width' => 0.0, 'use_paver' => 0, 'tile_width' => 0.0, 'tile_type' => '', 'calc_excluded' => 1,
                'notes' => Helpers::strSub('مستخرج آلياً من الكروكي (CP) — ' . $note . ' · أمتار تمديد من غير حفر جديد: مالهاش بند ولا بتدخل في الكميات — يرجى المراجعة البشرية', 0, 260)];
        }
        return $out;
    }

    /** Batch 31 (C): mq-whsource engine/network.py SIZE_OF — the catalogue cable sizes and their voltage (500 = MV). */
    public const SEGMENT_CABLE_SIZES = ['500' => 'MV', '300' => 'LV', '185' => 'LV', '70' => 'LV'];

    /** Batch 31 (C): the words that name a segment without a cable count (BoqPreparationService::missingSourceReasons reads them). */
    public const SEGMENT_CABLES_MISSING = 'عدد الكابلات للمقطع';

    /**
     * Batch 34 (G5, design docs/design_G5_G6_cable_count_2026-12-11_ultra-side.md §2): the note of an LV row given ONE cable by
     * the extension table (cableCountRule): Σ «inside the trench» of the LV sizes = Σ «حفرية» (excavation + pull) ±0.5 m —
     * every metre dug carries one cable, so no segment carries two. Checked on the 12 drawings of the golden packages: 9
     * orders, 28 segments, 28 right; silent on the 3 orders with segments of more than one cable.
     */
    public const CABLE_RULE_NOTE = 'من جدول التمديد: داخل الحفر = مجموع الحفر، يبقى كابل واحد';
    /** Batch 34 (G5 §2): the one question to the employee per row when the rule is silent (never a default count). */
    public const CABLE_QUESTION = 'كام كابل جهد منخفض في المقطع ده؟';
    /** Batch 34: the same question on an MV drawing (the MV table has no «داخل الحفر» cell — always asked). */
    public const CABLE_QUESTION_MV = 'كام كابل جهد متوسط في المقطع ده؟';
    /** Batch 34 (coordinator 2026-12-11, design §3): the question of a pull segment («سحب» — cable pulled in an existing duct). */
    public const CABLE_QUESTION_PULL = 'كام كابل اتسحب في المقطع ده؟';
    /** Batch 34: the layer of a pull row — no excavation, no BOQ item, out of every quantity (calc_excluded; accumulate skips it). */
    public const PULL_LAYER = 'سحب';
    /** Batch 34: how the employee counts them on the drawing (design §2). */
    public const CABLE_QUESTION_HINT = 'عدّ الخطوط الملونة اللي ماشية جنب بعض على الرسم';
    /** Batch 34 (G5 §2): the R-G5 tolerance between Σ inside the trench and Σ dug + pulled (m). */
    public const CABLE_RULE_TOLERANCE_M = 0.5;

    /**
     * Batch 34 (G5 §2, R-G5): the cable-count rule of a scanned extension table (scannedLengthTable): per table (one per
     * sketch page; a page that is a second copy of another is left out — `copies`) S = Σ «داخل الحفر» of the LV sizes
     * (SEGMENT_CABLE_SIZES), L = Σ «حفرية» cells — every dug surface, a column whose header was not read, and «سحب» (pull,
     * coordinator 7-أ-1). The rule HOLDS when every table that states an LV size has S and L read and |S − L| ≤ 0.5 m,
     * and no table has dug cells without an LV «داخل الحفر» (its extension cells unread, or MV only: its rows have no
     * evidence — review HIGH 1 of batch 34, design §6.2):
     * then every segment carries exactly one LV cable (each carries ≥ 1 and Σ length × count = Σ length). Silent (holds =
     * false) when a cell is not read, an LV size has no «داخل الحفر» (the MV table), or S ≠ L — never a default count.
     *
     * @param array<string, mixed>|null $table scannedLengthTable
     * @return array{holds: bool, s: ?float, l: ?float, pull: float, why: string}
     */
    public static function cableCountRule(?array $table): array
    {
        $out = ['holds' => false, 's' => null, 'l' => null, 'pull' => 0.0, 'why' => 'مفيش جدول تمديد تحت الكروكي'];
        if (!is_array($table)) {
            return $out;
        }
        $copies = array_map('intval', array_keys((array)($table['copies'] ?? [])));
        $pages = isset($table['tables']) && is_array($table['tables']) ? $table['tables'] : [$table];
        $s = 0.0;
        $l = 0.0;
        $pull = 0.0;
        $stated = 0;
        $why = '';
        foreach ($pages as $t) {
            if (in_array((int)($t['page'] ?? 0), $copies, true)) {
                continue;
            }
            $ts = null;
            foreach ((array)($t['cables'] ?? []) as $size => $c) {
                if ((self::SEGMENT_CABLE_SIZES[(string)$size] ?? '') !== 'LV') {
                    continue;
                }
                if (!is_numeric($c['trench'] ?? null)) {
                    return ['why' => 'خانة «داخل الحفر» لمقاس ' . $size . ' في جدول التمديد ما اتقراتش'] + $out;
                }
                $ts = ($ts ?? 0.0) + (float)$c['trench'];
            }
            if ($ts === null) {
                // a sheet with dug cells but no LV «داخل الحفر» (extension unread / MV only): its rows have no evidence → silent
                $dugCells = array_filter((array)($t['excavation'] ?? []), static fn(array $e): bool => ($e['status'] ?? '') !== 'blank');
                if ($dugCells !== []) {
                    return ['why' => 'جدول الحفر في ص' . (int)($t['page'] ?? 0) . ' فيه أطوال من غير خانة «داخل الحفر» لكابل جهد منخفض'] + $out;
                }
                continue;
            }
            $tl = 0.0;
            $tp = 0.0;
            foreach ((array)($t['excavation'] ?? []) as $e) {
                if (($e['status'] ?? '') === 'blank') {
                    continue;
                }
                if (!is_numeric($e['value'] ?? null)) {
                    return ['why' => 'خانة «' . (string)($e['label'] ?? '') . '» في جدول الحفر ما اتقراتش'] + $out;
                }
                $tl += (float)$e['value'];
                $tp += ($e['surface'] ?? '') === 'CP' ? (float)$e['value'] : 0.0;
            }
            $stated++;
            $s += $ts;
            $l += $tl;
            $pull += $tp;
            if ($why === '' && abs($ts - $tl) > self::CABLE_RULE_TOLERANCE_M + 0.0005) {
                $why = 'داخل الحفر ' . self::fmtLen($ts) . ' م ومجموع الحفر والسحب ' . self::fmtLen($tl) . ' م مش متساويين: في مقاطع فيها أكتر من كابل';
            }
        }
        if ($stated === 0) {
            return ['why' => 'جدول التمديد مالوش خانة «داخل الحفر» لكابل جهد منخفض'] + $out;
        }
        return ['holds' => $why === '', 's' => round($s, 3), 'l' => round($l, 3), 'pull' => round($pull, 3), 'why' => $why];
    }

    /**
     * Batch 34 (G5 §2): the cable note of a row whose count no mark gives (segmentRowCables 0 / 0): the rule's one cable
     * when cableCountRule holds (and no segment of the drawing is marked with more than one LV cable, and the drawing is not
     * MV), else the question CABLE_QUESTION after CABLE_QUESTION_MARK — [lv, mv, note]; `$note` = segmentRowCables' note,
     * kept first («عدد الكابلات للمقطع X:», missingSourceReasons reads it).
     *
     * @param array{holds: bool} $rule cableCountRule
     * @param list<array<string, mixed>> $segments segmentCables
     * @return array{0:int, 1:int, 2:string}
     */
    public static function unmarkedRowCables(array $rule, array $segments, string $note, ?string $voltage): array
    {
        $multi = array_filter($segments, static fn(array $g): bool => (int)($g['lv'] ?? 0) > 1);
        if ($rule['holds'] && $multi === [] && $voltage !== 'MV') {
            return [1, 0, 'منخفض 1 كابل ' . self::CABLE_RULE_NOTE];
        }
        // the question takes the place of «، أدخله في جدول الحفر» (the row's note is cut at 260 characters: the table's «راجع» must stay)
        $q = self::CABLE_QUESTION_MARK . ($voltage === 'MV' ? self::CABLE_QUESTION_MV : self::CABLE_QUESTION);
        $asked = (string)preg_replace('/، أدخله في جدول الحفر$/u', ' — ' . $q, $note, 1, $n);
        return [0, 0, $n === 1 ? $asked : $note . ' — ' . $q];
    }

    /**
     * Batch 34 (review MEDIUM 4, design §2 «على #21772 الأسئلة 6»): the rule silent, a surface row over SEVERAL segments is
     * asked segment by segment — one row per segment, its own length, its own count (the segment's own mark when it has
     * one — segmentRowCables — else the question), so a row mixing 3-cable and 2-cable segments is never one answer.
     * Only when the segments of the surface sum to the row's length (the table's cell, ±5 mm): otherwise null (the row
     * stays one row with one question — splitting would move metres between the table and the marks, never guessed).
     *
     * @param array{holds: bool} $rule cableCountRule
     * @param list<array<string, mixed>> $segments segmentCables
     * @return list<array{0: float, 1: int, 2: int, 3: string}>|null [length, lv, mv, note] per segment
     */
    private static function segmentQuestionRows(array $rule, array $segments, string $surface, float $length, ?string $voltage): ?array
    {
        $own = array_values(array_filter($segments, static fn(array $g): bool => $g['surface'] === $surface && (float)$g['length'] > 0));
        if (count($own) < 2 || abs(array_sum(array_map(static fn(array $g): float => (float)$g['length'], $own)) - $length) > 0.005) {
            return null;
        }
        $out = [];
        foreach ($own as $g) {
            [$lv, $mv, $note] = self::segmentRowCables([$g], $surface, (float)$g['length']);
            if ($lv === 0 && $mv === 0) {
                [$lv, $mv, $note] = self::unmarkedRowCables($rule, $segments, $note, $voltage);
            }
            $out[] = [round((float)$g['length'], 3), $lv, $mv, $note];
        }
        return $out;
    }

    /** Batch 34: the words before the question in a row's note (RulesEngine V-64 / TrenchCalcEngine find the open questions by them). */
    public const CABLE_QUESTION_MARK = 'سؤال: ';

    /**
     * Batch 31 (C, design note §C; the owner's mq-whsource reader contract §2: the reader never sends a cable count it
     * inferred — that is the engineer's decision): the segments of a sketch text (its length labels, sketchLabels, on the
     * sketch pages, labels the OCR bent read the one way — normalizeSketchLabels) with the cable mark written ON the
     * segment: a count and a size «3-300LT» / «2-500» / «1×185» (+ LT / HT / SQMM) right after the label on the same line,
     * or right before it when it does not follow another label. lv / mv = the counts of the marks by the size's voltage
     * (SEGMENT_CABLE_SIZES); null / null = the segment carries no mark. Never a default, never the extension ÷ the
     * excavation. Not a segment mark: the SP cell of the drawing's table «SP 19-500» (sketchJoints), a mark whose LT / HT
     * contradicts its size, two marks of one voltage on one label (conflict — the count is not known).
     *
     * @return list<array{label:string, surface:string, length:float, lv:?int, mv:?int, mark:string, conflict:bool}>
     */
    public static function segmentCables(string $norm): array
    {
        $sketch = self::normalizeSketchLabels(self::sketchPagesText($norm))['text'];
        // between a label and its mark (same line — review L6: no line break in the gap): separators, or the other marks of
        // the same segment («3.0T 2-300LT 1-500»)
        $sep = '/^(?:[\h|,;:\/()\-–]|\d{1,2}\h*[-–xX×*]\h*(?:500|300|185|70)(?:\h*(?:LT|HT|L\.T|H\.T|SQMM))?)*\z/iu'; // \z: «$» would let a gap end in a line break
        $out = [];
        // review L6: the whole text at once (SEGMENT_LABEL_RE, shared with sketchLabels), so a label split over two lines is read
        foreach ([$sketch] as $line) {
            if (preg_match_all(self::SEGMENT_LABEL_RE, $line, $lm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
                continue;
            }
            $labels = [];
            foreach ($lm as $l) {
                $len = (float)$l[1][0];
                if ($len > 0 && $len < 5000) {
                    $labels[] = ['start' => $l[0][1], 'end' => $l[0][1] + strlen($l[0][0]), 'label' => trim($l[0][0]), 'surface' => strtoupper($l[2][0]),
                        'length' => $len, 'marks' => []];
                }
            }
            if ($labels === []) {
                continue;
            }
            preg_match_all('/(?<![A-Za-z0-9.\/])(\d{1,2})\h*[-–xX×*]\h*(500|300|185|70)(?:\h*(LT|HT|L\.T|H\.T|SQMM))?(?![A-Za-z0-9.\/])/iu', $line, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($mm as $mk) {
                [$tok, $at] = $mk[0];
                $count = (int)$mk[1][0];
                $volt = self::SEGMENT_CABLE_SIZES[$mk[2][0]];
                $suffix = strtoupper(str_replace('.', '', (string)($mk[3][0] ?? '')));
                $lineStart = strrpos(substr($line, 0, $at), "\n");
                $before = substr($line, $lineStart === false ? 0 : $lineStart + 1, $at - ($lineStart === false ? 0 : $lineStart + 1));
                if ($count < 1 || preg_match('/\bSP(?:\h*\d{1,3}\h*[-–]\h*\d{2,3})*\h*$/i', $before) === 1
                    || ($suffix === 'LT' && $volt !== 'LV') || ($suffix === 'HT' && $volt !== 'MV')) {
                    continue; // the table's SP cell, or a voltage the mark contradicts: not a segment's count
                }
                $prev = null;
                $next = null;
                foreach ($labels as $i => $lb) {
                    if ($lb['end'] <= $at) {
                        $prev = $i;
                    } elseif ($next === null && $lb['start'] >= $at + strlen($tok)) {
                        $next = $i;
                    }
                }
                $own = null;
                if ($prev !== null && preg_match($sep, substr($line, $labels[$prev]['end'], $at - $labels[$prev]['end'])) === 1) {
                    $own = $prev;
                } elseif ($next !== null && preg_match($sep, substr($line, $at + strlen($tok), $labels[$next]['start'] - $at - strlen($tok))) === 1) {
                    $own = $next;
                }
                if ($own !== null) {
                    $labels[$own]['marks'][] = [$volt, $count, trim($tok)];
                }
            }
            foreach ($labels as $lb) {
                $lv = null;
                $mv = null;
                $conflict = false;
                foreach ($lb['marks'] as [$volt, $count]) {
                    if ($volt === 'LV') {
                        $conflict = $conflict || $lv !== null;
                        $lv = $count;
                    } else {
                        $conflict = $conflict || $mv !== null;
                        $mv = $count;
                    }
                }
                if ($lb['marks'] !== [] && !$conflict) {
                    $lv ??= 0;
                    $mv ??= 0;
                }
                $out[] = ['label' => $lb['label'], 'surface' => $lb['surface'], 'length' => $lb['length'], 'lv' => $conflict ? null : $lv,
                    'mv' => $conflict ? null : $mv, 'mark' => implode(' ', array_column($lb['marks'], 2)), 'conflict' => $conflict];
            }
        }
        return $out;
    }

    /**
     * Batch 31 (C): the cable count of one trench row from the marks of its surface's segments (segmentCables): every
     * segment marked with the same count = that count; otherwise 0 / 0 and the note names the segments without a count
     * («عدد الكابلات للمقطع X»; a surface with no label = its surface and length) — entered from the excavation table.
     *
     * @param list<array<string, mixed>> $segments segmentCables
     * @return array{0:int, 1:int, 2:string} [lv_cables, mv_cables, note]
     */
    public static function segmentRowCables(array $segments, string $surface, float $length): array
    {
        $own = array_values(array_filter($segments, static fn(array $g): bool => $g['surface'] === $surface));
        $pairs = [];
        $unmarked = [];
        foreach ($own as $g) {
            if ($g['lv'] === null || $g['mv'] === null || (int)$g['lv'] + (int)$g['mv'] === 0) {
                $unmarked[] = $g['label'];
            } else {
                $pairs[$g['lv'] . '/' . $g['mv']][] = $g['mark'];
            }
        }
        if ($own !== [] && $unmarked === [] && count($pairs) === 1) {
            [$lv, $mv] = array_map('intval', explode('/', (string)array_key_first($pairs)));
            $marks = array_values(array_unique(reset($pairs)));
            $what = trim(($lv > 0 ? "منخفض {$lv} كابل " : '') . ($mv > 0 ? "متوسط {$mv} كابل" : ''));
            return [$lv, $mv, $what . ' من علامة المقطع «' . implode('»، «', array_slice($marks, 0, 3)) . '»'];
        }
        // part of the segments marked (one count) = the unmarked ones named; marks that differ = every segment named
        $surfName = ['AS' => 'أسفلت', 'NG' => 'ترابي', 'T' => 'بلاط', 'I' => 'انترلوك', 'CER' => 'سيراميك', 'CONC' => 'صبة'][$surface] ?? $surface;
        $names = $own === [] ? [$surfName . ' ' . self::fmtLen($length) . 'م'] : (count($pairs) <= 1 ? $unmarked : array_column($own, 'label'));
        $names = array_values(array_unique($names));
        $list = implode('، ', array_slice($names, 0, 6)) . (count($names) > 6 ? '…' : '');
        $why = count($pairs) > 1 ? 'العلامات مش واحدة على كل مقاطع السطح' : 'مش مكتوب على الرسم';
        return [0, 0, self::SEGMENT_CABLES_MISSING . ' ' . $list . ': ' . $why . '، أدخله في جدول الحفر'];
    }

    /**
     * Batch 31 (D): the rows a scanned table gives as the base (suggestTrenchRows) — [surface, length, note] per surface the
     * table states with a length (table order AS, NG, T, CER, CONC), then the marks of the surfaces it leaves open; and the
     * comparison (scannedTableBase, page by page). [null, compare] when the table states no dug surface (the marks stay,
     * as before). Review M1 / M6: when the tables are not the base (a sketch page with marks has no table of its own, or a
     * table states 0 m where its page's marks have lengths) every row keeps its marks and carries «راجع» with the reason.
     *
     * @param list<array{0:string, 1:float, 2:string}> $marks
     * @param array<string, mixed> $baseTable scannedLengthTable
     * @return array{0: list<array{0:string, 1:float, 2:string}>|null, 1: array<string, mixed>}
     */
    private static function tableBase(array $marks, array $baseTable): array
    {
        $bySurf = self::marksBySurface($marks);
        $cmp = self::scannedTableBase($bySurf, $baseTable);
        if ($cmp['why'] !== '') { // M1 / M6: the marks stay the base, each row with «راجع» and why
            return [array_map(static fn(array $m): array => [$m[0], $m[1], ' · راجع: ' . $cmp['why']], $marks), $cmp];
        }
        if (self::tileMarkOf($bySurf) === null && array_key_exists('T', $cmp['known'])) {
            // the table's «بلاط» cell over both T and I marks: which tile is not known — that surface stays on its marks
            unset($cmp['known']['T']);
            $cmp['open'][] = 'T';
        }
        if ($cmp['known'] === []) {
            return [null, $cmp];
        }
        $labels = ['AS' => 'أسفلت', 'NG' => 'ترابي', 'T' => 'بلاط', 'CER' => 'سيراميك', 'CONC' => 'صبة'];
        $review = $cmp['review'] ? ' · ' . self::TABLE_REVIEW_MARK . ' (علامات ' . self::fmtLen($cmp['marks']) . 'م، الجدول ' . self::fmtLen($cmp['table']) . 'م)' : '';
        $tileMark = self::tileMarkOf($bySurf) ?? 'T';
        // batch 34 (G6): a cell taken from the copy that agrees with its marks / a column given its surface by the marks — said on the row
        $cellNotes = [];
        foreach ((array)($baseTable['excavation'] ?? []) as $e) {
            foreach (['assigned', 'copy_note', 'choice_note'] as $nk) {
                if (isset($e[$nk]) && $e['surface'] !== 'UNKNOWN') {
                    $cellNotes[$e['surface']] = ($cellNotes[$e['surface']] ?? '') . ' · ' . $e[$nk];
                }
            }
        }
        // batch 34 (G6): a document with a second copy of its drawing — a surface left on its marks takes the kept pages' marks
        // only (the copy repeats every mark: summed, it doubles); the marks said on a row = the kept pages' (words included)
        $copies = array_map('intval', array_keys((array)($baseTable['copies'] ?? [])));
        $keptMarks = [];
        foreach ((array)($baseTable['page_marks'] ?? []) as $p => $pm) {
            if (!in_array((int)$p, $copies, true)) {
                foreach ($pm as $s => $l) {
                    $keptMarks[$s] = ($keptMarks[$s] ?? 0.0) + $l;
                }
            }
        }
        $shown = $keptMarks !== [] ? $keptMarks : $bySurf;
        // review LOW: a page left out as a second copy of another page's drawing, said in plain words on the rows
        $copyNote = '';
        foreach ((array)($baseTable['copies'] ?? []) as $cp => $kp) {
            $copyNote .= ($copyNote === '' ? ' · ' : '، ') . 'ص' . (int)$cp . ' نسخة تانية من رسم ص' . (int)$kp;
        }
        $copyNote .= $copyNote !== '' ? ': اتحسبت مرة واحدة' : '';
        $out = [];
        foreach (self::TABLE_DUG_SURFACES as $ts) {
            if (!array_key_exists($ts, $cmp['known']) || $cmp['known'][$ts] <= 0) {
                continue;
            }
            $surf = $ts === 'T' ? $tileMark : $ts;
            // batch 34: «راجع» first, then how the cell was taken — the table mark last (the note is cut at 260 characters)
            $out[] = [$surf, round($cmp['known'][$ts], 2), $review . ($cellNotes[$ts] ?? '') . $copyNote . ' · جدول الحفر: ' . $labels[$ts] . ' ' . self::fmtLen($cmp['known'][$ts]) . 'م (علامات '
                . $surf . ' ' . self::fmtLen((float)($shown[$surf] ?? 0.0)) . 'م) — ' . self::TABLE_BASE_MARK];
        }
        foreach ($marks as [$s, $l]) {
            if (!array_key_exists($s === 'I' ? 'T' : $s, $cmp['known'])) {
                $out[] = [$s, $copies !== [] && isset($keptMarks[$s]) ? round($keptMarks[$s], 2) : $l, ' · خانة ' . ($labels[$s === 'I' ? 'T' : $s] ?? $s) . ' في جدول الحفر ما اتقراتش: الطول من علامات الرسم — راجعه'];
            }
        }
        return [$out, $cmp];
    }

    /**
     * Batch 27 (guide v2 p3 check 1): the surfaces and lengths the drawing table gives when its dug total equals the dug
     * marks' total within TABLE_MARKS_TOLERANCE_M and at least one surface differs from its marks — [surface, length,
     * note] per non-blank cell (table order AS, NG, T, CER, CONC); null = the table does not split (no cells, totals
     * differ, every surface already equals its marks, or a T cell over both T and I marks).
     *
     * @param list<array{0:string, 1:float, 2:string}> $marks [surface, Σ marks, ''] from sketchItems
     * @param array{cells: array<string, float>, dug: float, cp: float}|null $tableCells
     * @return list<array{0:string, 1:float, 2:string}>|null
     */
    private static function tableSplit(array $marks, ?array $tableCells): ?array
    {
        if ($tableCells === null || $marks === []) {
            return null;
        }
        $bySurf = self::marksBySurface($marks);
        $marksDug = array_sum($bySurf);
        if (self::marksTableStatus($marksDug, (float)$tableCells['dug'])['diff_raw'] > self::TABLE_MARKS_TOLERANCE_M + 0.0005) {
            return null;
        }
        // the table's «بلاط» cell stands for the T or the I marks — both on one drawing: which tile is not known
        $tileMark = self::tileMarkOf($bySurf);
        if ($tileMark === null && isset($tableCells['cells']['T'])) {
            return null;
        }
        $tileMark ??= 'T';
        $labels = ['AS' => 'أسفلت', 'NG' => 'ترابي', 'T' => 'بلاط', 'CER' => 'سيراميك', 'CONC' => 'صبة'];
        $out = [];
        $differs = false;
        foreach (self::TABLE_DUG_SURFACES as $ts) {
            $cell = (float)($tableCells['cells'][$ts] ?? 0.0);
            $surf = $ts === 'T' ? $tileMark : $ts;
            $m = (float)($bySurf[$surf] ?? 0.0);
            if (self::marksTableStatus($m, $cell)['diff_raw'] >= 0.005) {
                $differs = true;
            }
            if ($cell > 0) {
                $out[] = [$surf, round($cell, 2), ' · جدول المخطط: ' . $labels[$ts] . ' ' . self::fmtLen($cell) . 'م (علامات ' . $surf . ' ' . self::fmtLen($m)
                    . 'م) — ' . self::TABLE_SPLIT_MARK];
            }
        }
        // marks on a surface the table has no column for (none today) would be dropped: not a split then
        foreach (array_keys($bySurf) as $s) {
            if (!in_array($s === 'I' ? 'T' : $s, self::TABLE_DUG_SURFACES, true)) {
                return null;
            }
        }
        return $differs && $out !== [] ? $out : null;
    }

    private static function fmtLen(float $v): string
    {
        return Helpers::formatMeters($v);
    }

    /**
     * Trench-row fields of one sketch surface symbol (the one mapping, used by suggestTrenchRows and by the segment
     * importer HorusReviewImporter): layer, soil, protected width / paver (asphalt with a street width) and tile.
     * Official As-Built Rule: CP = cable pulled in EXISTING conduit (NO new trenching!). Only AS/NG/T/I/CONC create
     * trench rows — any other symbol → null.
     *
     * @param float $width street (protected / milling) width read for the asphalt, 0 = none
     * @return array{street_layer:string, soil_type:string, protected_width:float, use_paver:int, tile_width:float, tile_type:string}|null
     */
    /** Review M-C: an explicit street-class note on a drawing (main / sub street). */
    public const STREET_CLASS_NOTE_RE = '/(?:شارع|طريق)\s*(?:رئيسي|فرعي)|\b(?:MAIN|SUB|SECONDARY)\s+(?:ROAD|STREET)\b/iu';

    public static function surfaceTrenchFields(string $surface, float $width = 0.0): ?array
    {
        $layerMap = [
            'AS'   => [$width > 0 ? 'إسفلتي مصان' : 'إسفلتي رئيسي / فرعي', 'عاديه'],
            'NG'   => ['ترابي', 'باستخدام نواتج الحفريه'],
            'T'    => ['بلاط', 'باستخدام نواتج الحفريه'],
            'I'    => ['بلاط', 'باستخدام نواتج الحفريه'],
            // batch 27: the table's «سيراميك» cell (guide v2 §1 T = بلاط / إنترلوك / سيراميك) — ceramic tiles 306020005
            'CER'  => ['بلاط', 'باستخدام نواتج الحفريه'],
            'CONC' => ['صبات', 'صبة خرسانية'],
        ];
        if (!isset($layerMap[$surface])) {
            return null;
        }
        $isAsphalt = ($surface === 'AS');
        return [
            'street_layer'    => $layerMap[$surface][0],
            'soil_type'       => $layerMap[$surface][1],
            'protected_width' => ($isAsphalt && $width > 0) ? $width : 0.0,
            'use_paver'       => ($isAsphalt && $width >= 2.0) ? 1 : 0,
            'tile_width'      => in_array($surface, ['T', 'I', 'CER'], true) ? 0.6 : 0.0,
            'tile_type'       => match ($surface) { 'I' => '306020002', 'CER' => '306020005', default => '306020003' },
        ];
    }

    /**
     * Runs PyMuPDF helper script (scripts/extract_pdf.py) if Python + PyMuPDF are installed.
     *
     * @return array<string, mixed>|null
     */
    private function extractWithPyMuPdf(string $filePath): ?array
    {
        $script = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'extract_pdf.py';
        if (!is_file($script)) {
            return null;
        }
        $py = $this->pythonPath();
        if ($py === null) {
            return null;
        }
        $raw = $this->runCli([$py, '-I', '-B', $script, $filePath], self::EXTRACT_TIMEOUT_SECONDS); // review L1: as DrawingReader::runReader
        $decoded = json_decode(trim($raw), true);
        if (!is_array($decoded) || empty($decoded['ok'])) {
            return null;
        }
        return $decoded;
    }

    /**
     * Pure-PHP PDF text extractor (handles uncompressed & FlateDecode streams).
     */
    private function extractTextFromPdfNative(string $filePath): string
    {
        $raw = @file_get_contents($filePath);
        if ($raw === false || $raw === '') {
            return '';
        }

        $chunks = [];
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $raw, $streams)) {
            foreach ($streams[1] as $streamData) {
                $decoded = @gzuncompress($streamData);
                if ($decoded === false) {
                    $decoded = @gzinflate($streamData);
                }
                $content = $decoded !== false ? $decoded : $streamData;

                // Extract PDF literal text operators: (text) Tj and [(text) ...] TJ
                if (preg_match_all('/\(([^()\\\\]*(?:\\\\.[^()\\\\]*)*)\)\s*Tj/s', $content, $tjs)) {
                    foreach ($tjs[1] as $t) {
                        $chunks[] = $this->unescapePdfLiteral($t);
                    }
                }
                if (preg_match_all('/\[(.*?)\]\s*TJ/s', $content, $tja)) {
                    foreach ($tja[1] as $arrBody) {
                        if (preg_match_all('/\(([^()\\\\]*(?:\\\\.[^()\\\\]*)*)\)/s', $arrBody, $parts)) {
                            $chunks[] = implode('', array_map([$this, 'unescapePdfLiteral'], $parts[1]));
                        }
                    }
                }
            }
        }

        $joined = trim(preg_replace('/[ \t]+/', ' ', implode("\n", array_filter($chunks))) ?? '');
        return $joined;
    }

    private function unescapePdfLiteral(string $s): string
    {
        $s = str_replace(['\\n', '\\r', '\\t', '\\(', '\\)', '\\\\'], ["\n", "\r", "\t", '(', ')', '\\'], $s);
        // Strip non-printable binary noise
        $clean = preg_replace('/[^\P{C}\n\r\t]/u', '', $s);
        return $clean !== null ? trim($clean) : '';
    }

    /**
     * @param array<int, string> $candidates
     */
    private function findBinary(array $candidates): ?string
    {
        foreach ($candidates as $bin) {
            if (str_contains($bin, '\\') || str_contains($bin, '/')) {
                if (is_file($bin)) {
                    return $bin;
                }
                continue;
            }
            $cmd = PHP_OS_FAMILY === 'Windows' ? 'where ' . escapeshellarg($bin) . ' 2>NUL' : 'which ' . escapeshellarg($bin) . ' 2>/dev/null';
            $found = @shell_exec($cmd);
            if (is_string($found) && trim($found) !== '') {
                $firstLine = trim(strtok($found, "\r\n") ?: '');
                if ($firstLine !== '' && is_file($firstLine)) {
                    return $firstLine;
                }
            }
        }
        return null;
    }

    /**
     * @param array<int, string> $args
     */
    /** Review L1 (batch 31): the total time scripts/extract_pdf.py may take on one document (every page OCR'd by two engines). */
    private const EXTRACT_TIMEOUT_SECONDS = 600.0;
    /** Review L1 (batch 31): the total time of extract_pdf.py --warehouse-grid on one document. */
    private const WAREHOUSE_GRID_TIMEOUT_SECONDS = 180.0;

    /**
     * Runs a command (argument array, no shell) and returns its stdout. $timeout (seconds, review L1 of batch 31) = a total
     * limit as DrawingReader::runReader: stdout goes to a temp file (no pipe to fill), the process is polled and terminated
     * at the deadline, and a timed-out run returns '' (the caller's «nothing read» path). null = waits, as before.
     *
     * @param list<string> $args
     */
    private function runCli(array $args, ?float $timeout = null): string
    {
        if (!function_exists('proc_open')) {
            return '';
        }
        if ($timeout !== null) {
            $out = tempnam(sys_get_temp_dir(), 'mipro_ocr');
            if ($out === false) {
                return '';
            }
            try {
                $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
                $proc = @proc_open($args, [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $null, 'w']], $pipes);
                if (!is_resource($proc)) {
                    return '';
                }
                fclose($pipes[0]);
                $deadline = microtime(true) + $timeout;
                while (($status = proc_get_status($proc))['running'] && microtime(true) < $deadline) {
                    usleep(100000);
                }
                if ($status['running']) {
                    if (PHP_OS_FAMILY === 'Windows') {
                        // the whole tree: proc_terminate alone leaves the reader's powershell / tesseract children running
                        @exec('taskkill /F /T /PID ' . (int)$status['pid'] . ' 2>NUL');
                    }
                    proc_terminate($proc);
                    proc_close($proc);
                    error_log('extract_pdf timed out after ' . $timeout . ' s on ' . basename((string)end($args)));
                    return '';
                }
                proc_close($proc);
                return (string)file_get_contents($out);
            } finally {
                @unlink($out);
            }
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = @proc_open($args, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return '';
        }

        fclose($pipes[0]);
        $stdout = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        return $stdout;
    }
}
