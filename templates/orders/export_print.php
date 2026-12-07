<?php
declare(strict_types=1);

use MiPro\CalculationEngine;
use MiPro\Helpers;
use MiPro\Security;

/** @var string $pageTitle */
/** @var array<string, mixed> $order */
/** @var array<int, array<string, mixed>> $boqItems */
/** @var array<int, array<string, mixed>> $materials */
/** @var array<int, array<string, mixed>> $warnings */
/** @var array<int, array<string, mixed>> $logs */
/** @var array<string, mixed>|null $lifecycle */

$lifecycle  = $lifecycle ?? null;
$orderId    = (int)$order['id'];
$vatRate    = (float)($order['vat_rate'] ?? CalculationEngine::DEFAULT_VAT_RATE);
$deduction  = (float)($order['deduction_amount'] ?? 0.0);
$fin        = CalculationEngine::summarizeBoq($boqItems, $vatRate, $deduction);
$cTotal     = $fin['contractor_subtotal'];
$sTotal     = $fin['consultant_subtotal'];
$rn061Markers = ['banners' => [], 'boq_cells' => [], 'mat_cells' => [], 'has_red' => false, 'has_amber' => false];
$isLocked   = ((string)($order['status'] ?? '') === 'approved');
$approveBlockers = 0;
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

        <!-- FRAME 1: المقايسة الفعلية — موازنة الاعمال (cell-for-cell match with review screen) -->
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
                    <td colspan="7" style="text-align:center;">الاجمالي</td>
                    <td class="num" style="text-align:center;"><strong><?= Security::e(number_format($cTotal, 2)) ?></strong></td>
                    <td class="num" style="text-align:center;"><strong><?= Security::e(number_format($sTotal, 2)) ?></strong></td>
                </tr>
            </tfoot>
        </table>
        <?php require __DIR__ . '/partials/frame_footer.php'; ?>

        <!-- FRAME 2: قائمة المواد (Material List) - موازنة المواد -->
        <div class="page-break">
            <?php
            $frameTitle = 'قائمة المواد (Material List) - موازنة المواد';
            $frameTypeLabel = 'موازنة المواد';
            require __DIR__ . '/partials/frame_header.php';
            ?>
            <table class="rn061-frame-table">
                <thead>
                    <tr>
                        <th style="width:42px;">م<br>S/N</th>
                        <th style="width:96px;">كود المادة<br>ITEM NO.</th>
                        <th style="width:104px;">كود المجموعة<br>GROUP CODE</th>
                        <th>الوصف<br>DESCRIPTION</th>
                        <th style="width:68px;">الوحدة<br>UNIT</th>
                        <th style="width:92px;">الكمية المخططة<br>PLANNED</th>
                        <th style="width:92px;">كمية المستودع<br>ISSUED</th>
                        <th style="width:96px;">الكمية المنفذة<br>EXEC.</th>
                        <th style="width:82px;">الفارق<br>VAR.</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($materials === []): ?>
                        <tr><td colspan="9" style="text-align:center; padding:1rem;">لا توجد مواد مسجّلة لهذا الأمر.</td></tr>
                    <?php else: ?>
                        <?php foreach ($materials as $mIdx => $mat): ?>
                            <?php
                            $planned = isset($mat['planned_qty']) && $mat['planned_qty'] !== null && $mat['planned_qty'] !== '' ? (float)$mat['planned_qty'] : null;
                            $issued  = isset($mat['disbursed_qty']) && $mat['disbursed_qty'] !== null && $mat['disbursed_qty'] !== '' ? (float)$mat['disbursed_qty'] : null;
                            $execVal = isset($mat['actual_qty']) && $mat['actual_qty'] !== null && $mat['actual_qty'] !== ''
                                ? (float)$mat['actual_qty']
                                : (isset($mat['net_qty']) && $mat['net_qty'] !== null && $mat['net_qty'] !== '' ? (float)$mat['net_qty'] : null);
                            $baseRef = ($issued !== null && $issued > 0.0) ? $issued : $planned;
                            $varVal  = ($execVal !== null && $baseRef !== null) ? round($execVal - $baseRef, 2) : null;
                            $varCls  = $varVal === null ? 'rn061-var-zero' : ($varVal > 0 ? 'rn061-var-pos' : ($varVal < 0 ? 'rn061-var-neg' : 'rn061-var-zero'));
                            ?>
                            <tr>
                                <td class="num" style="text-align:center;"><?= Security::e($mIdx + 1) ?></td>
                                <td class="num" style="text-align:center; font-weight:700;"><?= Security::e((string)($mat['material_code'] ?? '—')) ?></td>
                                <td class="num" style="text-align:center;"><?= Security::e((string)($mat['group_code'] ?? '—')) ?></td>
                                <td style="text-align:left; direction:ltr;"><?= Security::e((string)($mat['description'] ?? '—')) ?></td>
                                <td style="text-align:center;"><?= Security::e((string)($mat['unit'] ?? '—')) ?></td>
                                <td class="num" style="text-align:center;"><?= $planned !== null ? Security::e(number_format($planned, 2)) : '—' ?></td>
                                <td class="num" style="text-align:center;"><?= $issued !== null ? Security::e(number_format($issued, 2)) : '—' ?></td>
                                <td class="num" style="text-align:center;"><?= $execVal !== null ? Security::e(number_format($execVal, 2)) : 'لم يُقرأ' ?></td>
                                <td class="num <?= Security::e($varCls) ?>"><?= $varVal !== null ? (($varVal > 0 ? '+' : '') . Security::e(number_format($varVal, 2))) : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php require __DIR__ . '/partials/frame_footer.php'; ?>
        </div>
    </div>
</body>
</html>
