<?php
declare(strict_types=1);

namespace MiPro\Http;

use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\DocumentRepository;
use MiPro\ExcelParserService;
use MiPro\ExportService;
use MiPro\Helpers;
use MiPro\LifecycleRepository;
use MiPro\MaterialLinkRepository;
use MiPro\OrderFrameChecks;
use MiPro\RulesEngine;
use MiPro\SapRepository;
use MiPro\Security;
use MiPro\SiteQuestionService;
use MiPro\SmartSuggestionEngine;
use MiPro\SubmissionPackDataBuilder;
use MiPro\TrenchCalcEngine;
use MiPro\WorkOrderRepository;

/**
 * Cohesive HTTP controller for all Order Export endpoints
 * (/xlsx, /full-pack, /print, /form155, /certificate).
 */
final class OrderExportController
{
    /**
     * @param callable(string, string): never $sendXlsxDownload
     * @param OrderFrameChecks|null $frameChecks RN-061 §5: the frame markers / approval blockers for the printout
     *                                           (the same service as the order screen and the approval gate)
     * @param SiteQuestionService|null $siteQuestions AG-5: with it the status label of every export reads the order's
     *                                           open blockers (RulesEngine::approvalBlockersForOrder); without it, the stored status
     */
    public static function handle(
        string $routePath,
        string $method,
        WorkOrderRepository $woRepo,
        BoqRepository $boqRepo,
        ExcelParserService $excelParser,
        RulesEngine $rulesEngine,
        DocumentRepository $docRepo,
        LifecycleRepository $lifecycleRp,
        TrenchCalcEngine $trenchCalc,
        callable $sendXlsxDownload,
        ?OrderFrameChecks $frameChecks = null,
        ?SapRepository $sapRepo = null,
        ?SiteQuestionService $siteQuestions = null,
        ?MaterialLinkRepository $matLinks = null
    ): bool {
        if ($method !== 'GET' || !preg_match('#^/orders/([0-9]+)/export/(xlsx|full-pack|print|form155|certificate)$#', $routePath, $m)) {
            return false;
        }

        $orderId = (int)$m[1];
        $kind = (string)$m[2];
        $order = $woRepo->findById($orderId);
        if ($order === null) {
            http_response_code(404);
            Helpers::render('errors/404', ['pageTitle' => 'أمر العمل غير موجود']);
            return true;
        }

        // AG-5: «جاهزة للاعتماد» only when nothing blocks «اعتمد» — the same count as the order screen (null = not known)
        $statusBlockers = ($siteQuestions === null || (string)$order['status'] === 'approved') ? null
            : $rulesEngine->approvalBlockersForOrder($orderId, $siteQuestions, $frameChecks)['total'];

        if ($kind === 'xlsx') {
            // RN-044 / RN-045 (D-13): identical copies (same SHA-256) hidden in the package too, with a line per group
            $xlsxDocs = $docRepo->withoutIdenticalCopies($docRepo->listByOrder($orderId));
            $binary = ExportService::buildOfficial2026Xlsx(
                $order,
                CalculationEngine::countedItems($boqRepo->listByOrder($orderId)),
                // owner 2026-12-09: the materials sheet prints PLANNED (UDS) + EXEC (from the survey, SmartSuggestionEngine::withMaterialExec)
                SmartSuggestionEngine::withMaterialExec($excelParser->listMaterials($orderId), $boqRepo->listByOrder($orderId), (string)($order['wo_type'] ?? ''), $matLinks, (int)($order['price_year'] ?? 2026)),
                $rulesEngine->listWarnings($orderId),
                $woRepo->getStatusLog($orderId),
                $excelParser->listQtyCalcRows($orderId),
                $xlsxDocs['documents'],
                $lifecycleRp->findByOrder($orderId),
                $trenchCalc->listCalcTrenchRows($orderId),
                $xlsxDocs['hidden'],
                $statusBlockers,
                ($_GET['issued'] ?? '') === '1' // «كمية المستودع» only when the materials tab toggle is on
            );
            $filename = 'حساب-كميات-وحزمة-MI-PRO-WO-' . $order['wo_number'] . '-v' . (int)($order['version_no'] ?? 1) . '.xlsx';
            $sendXlsxDownload($filename, $binary);
        }

        if ($kind === 'full-pack') {
            $boqItems   = CalculationEngine::countedItems($boqRepo->listByOrder($orderId));
            // batch 35: the official form holds 46 lines (SubmissionPackDataBuilder::certificateCapacity) — only this export stops
            $capacity = SubmissionPackDataBuilder::certificateCapacity($boqItems);
            if ($capacity['over']) {
                Security::flash('error', $capacity['message']);
                Helpers::redirect('/orders/' . $orderId . '?tab=log');
            }
            $documents  = $docRepo->withoutIdenticalCopies($docRepo->listByOrder($orderId))['documents'];
            $trenchRows = $trenchCalc->listCalcTrenchRows($orderId);
            $materials  = $excelParser->listMaterials($orderId);
            Helpers::render('orders/export_full_pack', [
                'pageTitle'   => 'حزمة التسليم الرسمية الكاملة — أمر عمل #' . $order['wo_number'],
                'order'       => $order,
                'boqItems'    => $boqItems,
                'materials'   => $materials,
                'trenchRows'  => $trenchRows,
                'pre155Audit' => RulesEngine::buildPre155Checklist($order, $documents, $boqItems, $trenchRows, $materials),
            ], false);
            return true;
        }

        if ($kind === 'print') {
            $printBoq = CalculationEngine::countedItems($boqRepo->listByOrder($orderId));
            // review of batch 2: the PDF prints the five frames of the order screen (BOQ, materials, excavation +
            // certificate + form 155) — the data of frames 4 / 5 comes from the same services as /export/certificate
            // and /export/form155, never computed in the template
            $printDocs = $docRepo->withoutIdenticalCopies($docRepo->listByOrder($orderId))['documents'];
            $printData = [
                'pageTitle' => 'حساب كميات 2026 — أمر عمل #' . $order['wo_number'],
                'order'     => $order,
                'boqItems'   => $printBoq,
                'materials'  => SmartSuggestionEngine::withMaterialExec($excelParser->listMaterials($orderId), $printBoq, (string)($order['wo_type'] ?? ''), $matLinks, (int)($order['price_year'] ?? 2026)),
                'trenchRows' => $trenchCalc->listTrenchRows($orderId),
                // b21: the joint boxes under the trench rows, and the items they add to split «rows + boxes = total» (the
                // engine's own accumulate / accumulateBoxes — 306010004 of #173 = 21,752.10 + 21.25 = 21,773.35)
                'trenchBoxes'  => $trenchCalc->listTrenchBoxes($orderId),
                'boxBreakdown' => TrenchCalcEngine::boxBreakdown($trenchCalc->listTrenchRows($orderId), $trenchCalc->listTrenchBoxes($orderId), \MiPro\CatalogRepository::detectPriceYear($order)),
                'sapMatched' => SmartSuggestionEngine::withMaterialExec($sapRepo?->listByWoNumber((string)$order['wo_number']) ?? [], $printBoq, (string)($order['wo_type'] ?? ''), $matLinks, (int)($order['price_year'] ?? 2026)),
                // owner 2026-12-09: the final print has PLANNED (UDS) + EXEC; «كمية المستودع» only when the tab's toggle is on
                'showIssued' => ($_GET['issued'] ?? '') === '1',
                'warnings'  => $rulesEngine->listWarnings($orderId),
                'logs'      => $woRepo->getStatusLog($orderId),
                'lifecycle' => $lifecycleRp->findByOrder($orderId),
                // RN-061 §5/§6 (review H2): the approval blockers come from the service, never a constant in the template
                'frameChecks' => $frameChecks?->evaluate($orderId),
                'statusBlockers' => $statusBlockers,
                // frames 4 / 5: the totals block of the BOQ (the one summary), the OLAP row, the 155 checklist
                'finSummary'  => CalculationEngine::summarizeBoq($printBoq, (float)($order['vat_rate'] ?? CalculationEngine::DEFAULT_VAT_RATE), (float)($order['deduction_amount'] ?? 0.0)),
                'olapJob'     => $woRepo->findOlapJob($order),
                'pre155Audit' => RulesEngine::buildPre155Checklist($order, $printDocs, $printBoq, $trenchCalc->listCalcTrenchRows($orderId), $excelParser->listMaterials($orderId)),
            ];
            // the same markers the order screen shows, in the shape the frame templates read
            $printData['rn061Markers'] = $printData['frameChecks'] === null ? null : OrderFrameChecks::templateMarkers($printData['frameChecks']);
            Helpers::render('orders/export_print', $printData, false);
            return true;
        }

        if ($kind === 'form155') {
            $boqItems   = CalculationEngine::countedItems($boqRepo->listByOrder($orderId));
            $docView    = $docRepo->withoutIdenticalCopies($docRepo->listByOrder($orderId));
            $documents  = $docView['documents'];
            $trenchRows = $trenchCalc->listCalcTrenchRows($orderId);
            $materials  = $excelParser->listMaterials($orderId);
            Helpers::render('orders/export_form155', [
                'pageTitle'   => 'نموذج 155 وبطاقة تسليم الموقع — أمر عمل #' . $order['wo_number'],
                'order'       => $order,
                'boqItems'    => $boqItems,
                'documents'   => $documents,
                'hiddenDocCopies' => $docView['hidden'],
                'pre155Audit' => RulesEngine::buildPre155Checklist($order, $documents, $boqItems, $trenchRows, $materials),
                'statusBlockers' => $statusBlockers,
            ], false);
            return true;
        }

        $certBoq = CalculationEngine::countedItems($boqRepo->listByOrder($orderId));
        $certLife = $lifecycleRp->findByOrder($orderId);
        Helpers::render('orders/export_certificate', [
            'pageTitle' => 'شهادة المقايسة والمستخلص — أمر عمل #' . $order['wo_number'],
            'order'     => $order,
            'boqItems'  => $certBoq,
            'lifecycle' => $certLife,
            'certificate' => CalculationEngine::certificateSummary($certBoq, $order, $certLife), // the figures: no calculation in the template
            'statusBlockers' => $statusBlockers,
        ], false);
        return true;
    }
}
