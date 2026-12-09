<?php
declare(strict_types=1);

use MiPro\CalculationEngine;
use MiPro\Helpers;
use MiPro\MaterialCatalog;
use MiPro\Security;

/** @var string $pageTitle */
/** @var array<string, mixed> $order */
/** @var array<int, array<string, mixed>> $boqItems */
/** @var array<int, array<string, mixed>> $materials */
/** @var array<int, array<string, mixed>> $sapMatched */
/** @var array<int, array<string, mixed>> $warnings */
/** @var array<int, array<string, mixed>> $logs */
/** @var array<string, mixed>|null $lifecycle */
/** @var array<string, mixed> $finSummary CalculationEngine::summarizeBoq() of the order (OrderExportController) */
/** @var array<string, mixed>|null $olapJob */
/** @var array<int, array<string, mixed>> $pre155Audit */

$lifecycle     = $lifecycle ?? null;
$sapMatched    = $sapMatched ?? [];
$trenchRows    = $trenchRows ?? [];
$orderId       = (int)$order['id'];
$vatRate       = (float)($order['vat_rate'] ?? CalculationEngine::DEFAULT_VAT_RATE);
$deduction     = (float)($order['deduction_amount'] ?? 0.0);
$fin           = CalculationEngine::summarizeBoq($boqItems, $vatRate, $deduction);
$cTotal        = $fin['contractor_subtotal'];
$sTotal        = $fin['consultant_subtotal'];
$rn061Markers  = $rn061Markers ?? ['banners' => [], 'boq_cells' => [], 'mat_cells' => [], 'has_red' => false, 'has_amber' => false];
$isLocked      = ((string)($order['status'] ?? '') === 'approved');
$rn061PrintMode = true; // H2: print view never renders approval form or fake $approveBlockers = 0
$approveBlockers = 0;

// M8: identical material source to screen (materials.php)
$frameMatRows = $materials !== [] ? $materials : $sapMatched;
// owner 2026-12-09: the final copy has two quantity columns («الفعلية (UDS)» + «المنفذة») + الفارق; «كمية المستودع» only on request
$showIssued = (bool)($showIssued ?? false);
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= Security::e($pageTitle) ?> — <?= Security::e(Helpers::appName()) ?></title>
    <link rel="stylesheet" href="<?= Security::e(Helpers::asset('css/app.css')) ?>">
    <style>
        body { background: #F1F5F9; padding: 1rem; margin: 0; }
        .print-wrap { max-width: 1280px; margin: 0 auto; }
        .print-toolbar { display: flex; justify-content: flex-end; gap: 0.5rem; margin-bottom: 0.85rem; }
        .draft-watermark {
            position: fixed; top: 45%; left: 50%;
            transform: translate(-50%, -50%) rotate(-26deg);
            font-size: 4.2rem; font-weight: 800; color: rgba(229, 72, 77, 0.11);
            pointer-events: none; white-space: nowrap; z-index: 20;
        }
        .page-break { page-break-before: always; break-before: page; margin-top: 1.5rem; }
        @media print {
            @page { size: A4 landscape; margin: 8mm; }
            body { background: #FFFFFF; padding: 0; }
            .print-wrap { max-width: 100%; }
            .print-toolbar, .rn061-action-bar { display: none !important; }
            .rn061-sheet { page-break-inside: avoid; box-shadow: none; }
        }
    </style>
</head>
<body>
    <?php if (!$isLocked): ?>
        <div class="draft-watermark">نسخة مسودة — غير معتمدة</div>
    <?php endif; ?>

    <div class="print-wrap">
        <div class="print-toolbar no-print">
            <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=boq')) ?>">← العودة لأمر العمل</a>
            <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/xlsx')) ?>">تنزيل Excel</a>
            <button type="button" class="btn btn-primary btn-sm" onclick="window.print()">طباعة / حفظ PDF (A4 أفقي)</button>
        </div>

        <!-- FRAME 1: المقايسة الفعلية — موازنة الاعمال (M7 + M8: cell-for-cell match with boq.php) -->
        <?php
        $frameTitle = 'المقايسة الفعلية — موازنة الاعمال';
        $frameTypeLabel = 'موازنة الأعمال';
        require __DIR__ . '/partials/frame_header.php';
        ?>
        <table class="rn061-frame-table">
            <thead>
                <tr>
                    <th style="width:42px;">م<br>S/N</th>
                    <th style="width:96px;">البند</th>
                    <th>الوصف<br>DESCRIPTION</th>
                    <th style="width:102px;">الكمية المنفذة<br>QUANTITY</th>
                    <th style="width:56px;">الوحدة<br>UNIT</th>
                    <th style="width:86px;">سعر الوحدة<br>UNIT COST</th>
                    <th style="width:92px;">سعر الوحدة<br>للاستشاري</th>
                    <th style="width:114px;">سعر مقاول العقد<br>الموحد</th>
                    <th style="width:104px;">سعر الاستشاري</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($boqItems === []): ?>
                    <tr><td colspan="9" style="text-align:center; padding:1rem;">لا توجد بنود مسجلة في بيان الأعمال.</td></tr>
                <?php else: ?>
                    <?php foreach ($boqItems as $i => $item): ?>
                        <tr>
                            <td class="num" style="text-align:center;"><?= Security::e($i + 1) ?></td>
                            <td class="num" style="text-align:center; font-weight:700;"><?= Security::e((string)$item['item_code']) ?></td>
                            <td><?= Security::e((string)$item['description']) ?></td>
                            <td class="num" style="text-align:center;"><strong><?= Security::e(number_format((float)$item['quantity'], 2)) ?></strong></td>
                            <td style="text-align:center;"><?= Security::e((string)$item['unit']) ?></td>
                            <td class="num" style="text-align:center;"><?= $item['contractor_unit_price'] !== null ? Security::e(number_format((float)$item['contractor_unit_price'], 2)) : '—' ?></td>
                            <td class="num" style="text-align:center;"><?= $item['consultant_unit_price'] !== null ? Security::e(number_format((float)$item['consultant_unit_price'], 2)) : '—' ?></td>
                            <td class="num" style="text-align:center;"><strong><?= Security::e(number_format((float)$item['contractor_line_total'], 2)) ?></strong></td>
                            <td class="num" style="text-align:center;"><strong><?= Security::e(number_format((float)$item['consultant_line_total'], 2)) ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="7" style="text-align:center;">الاجمالي (قبل الضريبة)</td>
                    <td class="num" style="text-align:center;"><strong><?= Security::e(number_format($cTotal, 2)) ?></strong></td>
                    <td class="num" style="text-align:center;"><strong><?= Security::e(number_format($sTotal, 2)) ?></strong></td>
                </tr>
                <tr>
                    <td colspan="7" style="text-align:center; font-size:0.8rem; font-weight:600;">
                        الخصم: <?= Security::e(Helpers::formatMoney($fin['deduction_amount'] ?? 0)) ?>
                        · ضريبة القيمة المضافة (<?= Security::e((string)($fin['vat_rate'] ?? 15)) ?>%): <?= Security::e(Helpers::formatMoney($fin['vat_amount'] ?? 0)) ?>
                    </td>
                    <td colspan="2" class="num" style="text-align:center;">
                        <strong>الإجمالي الشامل: <?= Security::e(number_format((float)($fin['contractor_grand_total'] ?? 0), 2)) ?> ر.س</strong>
                    </td>
                </tr>
            </tfoot>
        </table>
        <?php require __DIR__ . '/partials/frame_footer.php'; ?>

        <!-- FRAME 2: قائمة المواد (Material List) - موازنة المواد (H3 + M7 + M8) -->
        <div class="page-break">
            <?php
            $frameTitle = 'قائمة المواد (Material List) - موازنة المواد';
            $frameTypeLabel = 'موازنة المواد';
            require __DIR__ . '/partials/frame_header.php';
            ?>
            <table class="rn061-frame-table" id="rn061-print-materials">
                <thead>
                    <tr>
                        <th style="width:42px;">م<br>S/N</th>
                        <th style="width:96px;">كود المادة<br>ITEM NO.</th>
                        <th style="width:104px;">كود المجموعة<br>GROUP CODE</th>
                        <th>الوصف<br>DESCRIPTION</th>
                        <th style="width:68px;">الوحدة<br>UNIT</th>
                        <th style="width:92px;" class="rn061-q-planned">الكمية الفعلية (UDS)<br>PLANNED</th>
                        <?php if ($showIssued): ?><th style="width:92px;" class="rn061-q-issued">كمية المستودع<br>ISSUED</th><?php endif; ?>
                        <th style="width:96px;" class="rn061-q-exec">الكمية المنفذة<br>EXEC.</th>
                        <th style="width:110px;" title="<?= Security::e(\MiPro\SmartSuggestionEngine::VAR_TOOLTIP) ?>">الفارق<br>VAR.</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($frameMatRows === []): ?>
                        <tr><td colspan="<?= $showIssued ? 9 : 8 ?>" style="text-align:center; padding:1rem;">لا توجد مواد مسجّلة لهذا الأمر.</td></tr>
                    <?php else: ?>
                        <?php foreach ($frameMatRows as $mIdx => $mat): ?>
                            <?php
                            // owner 2026-12-09: EXEC = the surveyed BOQ quantity through the material keys (exec_qty from
                            // SmartSuggestionEngine::withMaterialExec, same as the screen) — never SAP net_qty; VAR = EXEC − PLANNED
                            $mCode   = trim((string)($mat['material_code'] ?? ''));
                            // group code + unit come from the owner's materials catalog by material code (same helper as the screen)
                            $cat      = MaterialCatalog::lookup($mCode);
                            $dispUnit = MaterialCatalog::unitOf($mat); // AG-5: the one unit resolver (SAP document, else catalog)
                            $grpCode  = $cat['group_code'] ?? '—';
                            $planned = isset($mat['planned_qty']) && $mat['planned_qty'] !== null && $mat['planned_qty'] !== '' ? (float)$mat['planned_qty'] : null;
                            $issued  = !\MiPro\MaterialScreenFill::issuedEmpty($mat) && isset($mat['disbursed_qty']) && $mat['disbursed_qty'] !== null && $mat['disbursed_qty'] !== '' ? (float)$mat['disbursed_qty'] : null;
                            $retQty  = isset($mat['returned_qty']) && $mat['returned_qty'] !== null && $mat['returned_qty'] !== '' ? (float)$mat['returned_qty'] : null;
                            $execVal = isset($mat['exec_qty']) && $mat['exec_qty'] !== null && $mat['exec_qty'] !== '' ? (float)$mat['exec_qty'] : null;
                            $varRes  = \MiPro\SmartSuggestionEngine::materialVariance($execVal, $planned, $dispUnit);
                            $varVal  = $varRes['value'] ?? null;
                            $varCls  = $varVal === null ? 'rn061-var-zero' : ($varVal > 0 ? 'rn061-var-pos' : ($varVal < 0 ? 'rn061-var-neg' : 'rn061-var-zero'));
                            ?>
                            <tr>
                                <td class="num" style="text-align:center;"><?= Security::e($mIdx + 1) ?></td>
                                <td class="num" style="text-align:center; font-weight:700;"><?= Security::e(Helpers::formatMaterialCode($mCode)) ?></td>
                                <td class="num<?= $cat === null ? ' rn061-cell-blue' : '' ?>" style="text-align:center;"<?= $cat === null ? ' title="' . Security::e(MaterialCatalog::NOT_FOUND_NOTE) . '"' : '' ?>><?= Security::e($grpCode) ?></td>
                                <td style="text-align:left; direction:ltr;"><?= Security::e(MaterialCatalog::descriptionOf($mat)) ?></td>
                                <td class="<?= $cat === null ? 'rn061-cell-blue' : '' ?>" style="text-align:center;"><?= Security::e($dispUnit) ?></td>
                                <td class="num" style="text-align:center;"><?= $planned !== null ? Security::e(number_format($planned, 2)) : '—' ?></td>
                                <?php if ($showIssued): ?>
                                <td class="num" style="text-align:center;">
                                    <?= $issued !== null ? Security::e(number_format($issued, 2)) : '—' ?>
                                    <?php if ($retQty !== null && $retQty > 0): ?>
                                        <span class="form-hint" style="display:block; font-size:0.68rem;">مرتجع: <?= Security::e(number_format($retQty, 2)) ?><?= isset($mat['net_qty']) && $mat['net_qty'] !== '' ? ' · صافي: ' . Security::e(number_format((float)$mat['net_qty'], 2)) : '' ?></span>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                                <td class="num" style="text-align:center;" title="<?= Security::e((string)($mat['exec_hint'] ?? '')) ?>"><?= $execVal !== null ? Security::e(number_format($execVal, 2)) : '—' ?></td>
                                <td class="num <?= Security::e($varCls) ?>"><?= $varRes !== null ? Security::e($varRes['text']) : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php require __DIR__ . '/partials/frame_footer.php'; ?>
        </div>

        <!-- FRAME 3: نموذج أعمال الحفريات — حساب الكميات (Excel-matched, clean print without merge controls) -->
        <div class="page-break" id="rn061-print-excavation">
            <?php
            $frameTitle = 'نموذج أعمال الحفريات — حساب الكميات';
            $frameTypeLabel = 'نموذج أعمال الحفريات';
            $rn061PrintMode = true;
            require __DIR__ . '/partials/frame_header.php';
            require __DIR__ . '/partials/frame_excavation_table.php';
            require __DIR__ . '/partials/frame_footer.php';
            ?>
        </div>

        <!-- FRAMES 4 / 5 (review of batch 2): the PDF holds the five frames of the order screen — شهادة المقايسة and
             نموذج 155 are the same frame templates as the screen; their data comes from OrderExportController -->
        <?php
        $contractorTotal = (float)($order['contractor_total'] ?? 0); // the stored order totals, as the order screen (show.php)
        $consultantTotal = (float)($order['consultant_total'] ?? 0);
        ?>
        <div class="page-break" id="rn061-print-certificate">
            <?php require __DIR__ . '/tabs/certificate.php'; ?>
        </div>
        <div class="page-break" id="rn061-print-form155">
            <?php require __DIR__ . '/tabs/form155.php'; ?>
        </div>
    </div>
</body>
</html>
