<?php
declare(strict_types=1);

/**
 * Shared view data of step 2 «المواد والرسم» sub-tabs «قراءة المخطط وجدول الحصر» (tabs/quantities.php) and
 * «المطابقة الثلاثية» (tabs/compare.php) — moved verbatim from the top of tabs/quantities.php (order wizard 2026-12-10).
 */
/** @var array<string, mixed>|null $olapJob staged أولاب job of this order (WorkOrderRepository::findOlapJob) */
/** @var array{scenario:string, status:string, notes:string}|null $typeScenario scenario of the type in the dictionary */
$olapJob = $olapJob ?? null;
$typeScenario = $typeScenario ?? null;

// RN-056 §3: cached drawing_reader JSON (horus-asbuilt-review/1) — read by the controller (DrawingCompare::loadReaderCache),
// data-only, ZERO template math. The drawing vs BOQ comparison rows come from DrawingCompare::compare (read only).
/** @var array<string, mixed>|null $readerCacheData */
/** @var array<int, array<string, mixed>> $drawingCompareRows */
$readerCacheData = $readerCacheData ?? null;
$drawingCompareRows = $drawingCompareRows ?? [];
// RN-038 / V-43: DrawingCompare::networkEnds — the LV terminations on the drawing's network of ends (info, show only)
/** @var array<string, mixed>|null $networkEndsInfo */
$networkEndsInfo = $networkEndsInfo ?? null;
// HORUS port P1: DrawingCompare::readersSideBySide — the current reader's counts next to the HORUS reader's (show only)
/** @var array<int, array<string, mixed>> $horusReaderRows */
$horusReaderRows = $horusReaderRows ?? [];
// HORUS port P3: DrawingSummaryCheck::check — the drawing's summary table against its own readings (cross-check only)
/** @var array<int, array<string, mixed>> $summaryTableCheck */
$summaryTableCheck = $summaryTableCheck ?? [];
// HORUS port P4: the drawing page viewer (public/assets/js/drawing-scene.js) once the new reader is done
$drawingSceneReady = (bool)($drawingSceneReady ?? false);
// HORUS port P6a: feeder routes a person saved and the segments linked to them — proposals, never BOQ quantities
/** @var array<string, mixed>|null $networkFeeders */
$networkFeeders = is_array($networkFeeders ?? null) ? $networkFeeders : null;
// HORUS port P6b: the drawing's devices, ports and connections a person confirmed — review only, never BOQ quantities
// HORUS port P8 carry-over: the previous version's saved routes that can move onto this one — a plan; a button carries it
/** @var array<string, mixed>|null $feederCarry */
$feederCarry = is_array($feederCarry ?? null) ? $feederCarry : null;
/** @var array<string, mixed>|null $networkDevices */
$networkDevices = is_array($networkDevices ?? null) ? $networkDevices : null;
// HORUS port P8: what changed from the drawing read before (another document) to the one read last — show only
/** @var array<string, mixed>|null $drawingRevision */
$drawingRevision = is_array($drawingRevision ?? null) ? $drawingRevision : null;
// HORUS port P7: asphalt segments gathered into runs for one-click street classing (src/AsphaltRuns.php) — proposals only
/** @var array<string, mixed> $asphaltRuns */
$asphaltRuns = is_array($asphaltRuns ?? null) ? $asphaltRuns : ['segments' => 0, 'clicks' => 0, 'pages' => [], 'by_id' => []];
            // Extract clickable As-Built drawing symbol pills from OCR JSON results
            $drawingPills = [];
            foreach ($ocrResults as $ocrRow) {
                $extItems = json_decode((string)($ocrRow['extracted_items_json'] ?? '[]'), true) ?: [];
                foreach ($extItems as $ei) {
                    $ctx = trim((string)($ei['context'] ?? ''));
                    $eCode = strtoupper(trim((string)($ei['item_code'] ?? '')));
                    $eQty = (float)($ei['qty'] ?? 0);
                    if ($eQty <= 0) {
                        continue;
                    }
                    if ($eCode === '' && str_starts_with($ctx, 'SP:')) {
                        $eCode = '305020102';
                    } elseif ($eCode === '' && (str_contains($ctx, '9X5P') || str_contains($ctx, '9X6P'))) {
                        $eCode = '302010002';
                    }
                    if ($eCode !== '') {
                        $drawingPills[] = [
                            'code'  => $eCode,
                            'qty'   => $eQty,
                            'label' => $ctx !== '' ? $ctx : $eCode,
                            'doc'   => (string)($ocrRow['original_name'] ?? 'الكروكي'),
                        ];
                    }
                }
            }
            $drawingPills = array_slice($drawingPills, 0, 12);
            $qtyPillsShown = $previewDocUrl !== '' || $ocrResults !== [];
?>
