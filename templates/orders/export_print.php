<?php
declare(strict_types=1);

use MiPro\CalculationEngine;
use MiPro\Helpers;
use MiPro\LifecycleRepository;
use MiPro\Security;

/** @var string $pageTitle */
/** @var array<string, mixed> $order */
/** @var array<int, array<string, mixed>> $boqItems */
/** @var array<int, array<string, mixed>> $materials */
/** @var array<int, array<string, mixed>> $warnings */
/** @var array<int, array<string, mixed>> $logs */
/** @var array<string, mixed>|null $lifecycle */

$lifecycle = $lifecycle ?? null;
$statusMeta = Helpers::statusMeta((string)$order['status']);
$vatRate = (float)($order['vat_rate'] ?? CalculationEngine::DEFAULT_VAT_RATE);
$deduction = (float)($order['deduction_amount'] ?? 0.0);
$fin = CalculationEngine::summarizeBoq($boqItems, $vatRate, $deduction);
$cTotal = $fin['contractor_subtotal'];
$sTotal = $fin['consultant_subtotal'];
$diff = round($cTotal - $sTotal, 2);
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= Security::e($pageTitle) ?> — <?= Security::e(Helpers::appName()) ?></title>
    <style>
        body { font-family: "Cairo", "Segoe UI", Tahoma, Arial, sans-serif; color: #0f172a; margin: 0; padding: 1.5rem; background: #f8fafc; }
        .sheet { max-width: 1000px; margin: 0 auto; background: #fff; border: 1px solid #cbd5e1; border-radius: 10px; padding: 1.75rem; position: relative; overflow: hidden; }
        .draft-watermark { position: fixed; top: 45%; left: 50%; transform: translate(-50%, -50%) rotate(-30deg); font-size: 4rem; font-weight: 800; color: rgba(179, 38, 30, 0.11); pointer-events: none; white-space: nowrap; z-index: 10; }
        .no-print { max-width: 1000px; margin: 0 auto 1rem; display: flex; gap: 0.5rem; justify-content: flex-end; }
        .btn { padding: 0.5rem 1rem; border-radius: 6px; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; font-family: inherit; font-weight: 700; cursor: pointer; text-decoration: none; font-size: 0.9rem; }
        .btn-primary { background: #0f4c81; color: #fff; border-color: #0f4c81; }
        .doc-head { display: flex; justify-content: space-between; align-items: center; border-bottom: 3px solid #0f4c81; padding-bottom: 1rem; margin-bottom: 1.25rem; }
        .doc-head h1 { margin: 0; font-size: 1.35rem; color: #0f4c81; }
        .doc-head p { margin: 0.2rem 0 0; font-size: 0.88rem; color: #475569; }
        .meta-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 0.65rem; margin-bottom: 1.25rem; }
        .meta-cell { border: 1px solid #e2e8f0; padding: 0.55rem 0.75rem; border-radius: 6px; font-size: 0.88rem; }
        .meta-cell span { display: block; color: #64748b; font-size: 0.76rem; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 1.25rem; font-size: 0.86rem; }
        th, td { border: 1px solid #cbd5e1; padding: 0.5rem 0.6rem; text-align: right; }
        th { background: #0f4c81; color: #fff; font-weight: 700; }
        tfoot td { background: #e6f0fa; font-weight: 800; }
        .num { font-variant-numeric: tabular-nums; white-space: nowrap; }
        .section-title { margin: 1.25rem 0 0.5rem; font-size: 1rem; color: #0f4c81; border-right: 4px solid #0f4c81; padding-right: 0.5rem; }
        .signatures { display: grid; grid-template-columns: repeat(3, 1fr); gap: 1rem; margin-top: 2rem; text-align: center; }
        .sig-box { border: 1px dashed #94a3b8; border-radius: 8px; padding: 1rem; min-height: 95px; font-size: 0.88rem; }
        @media print {
            body { background: #fff; padding: 0; }
            .sheet { border: none; padding: 0; max-width: 100%; }
            .no-print { display: none; }
        }
    </style>
</head>
<body>
    <div class="no-print">
        <a class="btn" href="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'])) ?>">← العودة لأمر العمل</a>
        <a class="btn" href="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'] . '/export/xlsx')) ?>">تنزيل Excel</a>
        <button class="btn btn-primary" onclick="window.print()">طباعة / حفظ PDF</button>
    </div>

    <div class="sheet">
        <?php if ((string)$order['status'] !== 'approved'): ?>
            <div class="draft-watermark">نسخة مسودة — غير معتمدة</div>
        <?php endif; ?>
        <div class="doc-head">
            <div>
                <h1>نموذج حساب كميات 2026 — <?= Security::e(Helpers::appName()) ?></h1>
                <p>مقايسة أمر عمل توزيع تحت العقد الموحد للشركة السعودية للكهرباء</p>
            </div>
            <div style="text-align:left; font-size:0.85rem;">
                <div><strong>الحالة:</strong> <?= Security::e($statusMeta['label']) ?></div>
                <div><strong>الجاهزية:</strong> <?= Security::e((int)($order['readiness_score'] ?? 0)) ?>%</div>
                <div><strong>التاريخ:</strong> <?= Security::e(date('Y-m-d H:i')) ?></div>
            </div>
        </div>

        <div class="meta-grid">
            <div class="meta-cell"><span>رقم أمر العمل</span><strong dir="ltr"><?= Security::e((string)$order['wo_number']) ?></strong></div>
            <div class="meta-cell"><span>نوع أمر العمل</span><strong><?= Security::e((string)$order['wo_type']) ?></strong></div>
            <div class="meta-cell"><span>رقم العقد</span><strong dir="ltr"><?= Security::e((string)($order['contract_no'] ?: '—')) ?></strong></div>
            <div class="meta-cell"><span>الموقع</span><strong><?= Security::e((string)($order['location'] ?: '—')) ?></strong></div>
            <div class="meta-cell"><span>إجمالي المقاول</span><strong class="num"><?= Security::e(Helpers::formatMoney($cTotal)) ?></strong></div>
            <div class="meta-cell"><span>إجمالي الاستشاري</span><strong class="num"><?= Security::e(Helpers::formatMoney($sTotal)) ?></strong></div>
        </div>

        <h2 class="section-title">أولاً: بيان الأعمال والكميات المسعّرة</h2>
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>رقم البند</th>
                    <th>وصف البند</th>
                    <th>الوحدة</th>
                    <th>الكمية</th>
                    <th>سعر المقاول</th>
                    <th>إجمالي المقاول</th>
                    <th>سعر الاستشاري</th>
                    <th>إجمالي الاستشاري</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($boqItems === []): ?>
                    <tr><td colspan="9" style="text-align:center;">لا توجد بنود مسجلة في بيان الأعمال.</td></tr>
                <?php else: ?>
                    <?php foreach ($boqItems as $i => $item): ?>
                        <tr>
                            <td class="num"><?= Security::e($i + 1) ?></td>
                            <td class="num" dir="ltr"><?= Security::e((string)$item['item_code']) ?></td>
                            <td><?= Security::e((string)$item['description']) ?></td>
                            <td><?= Security::e((string)$item['unit']) ?></td>
                            <td class="num"><?= Security::e((string)$item['quantity']) ?></td>
                            <td class="num"><?= Security::e(number_format((float)$item['contractor_unit_price'], 2)) ?></td>
                            <td class="num"><?= Security::e(number_format((float)$item['contractor_line_total'], 2)) ?></td>
                            <td class="num"><?= Security::e(number_format((float)$item['consultant_unit_price'], 2)) ?></td>
                            <td class="num"><?= Security::e(number_format((float)$item['consultant_line_total'], 2)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="6">إجمالي المقاول قبل الضريبة (الخصم: <?= Security::e(Helpers::formatMoney($fin['deduction_amount'])) ?> | ضريبة <?= Security::e($fin['vat_rate']) ?>%: <?= Security::e(Helpers::formatMoney($fin['vat_amount'])) ?>)</td>
                    <td class="num"><?= Security::e(Helpers::formatMoney($cTotal)) ?></td>
                    <td></td>
                    <td class="num"><?= Security::e(Helpers::formatMoney($sTotal)) ?></td>
                </tr>
                <tr>
                    <td colspan="6">الإجمالي النهائي شامل ضريبة القيمة المضافة (محرك <?= Security::e($fin['engine_version']) ?>)</td>
                    <td class="num" colspan="3"><?= Security::e(Helpers::formatMoney($fin['contractor_grand_total'])) ?></td>
                </tr>
            </tfoot>
        </table>

        <?php if ($materials !== []): ?>
            <h2 class="section-title">ثانياً: ملخص صرفية المواد (SAP)</h2>
            <table>
                <thead>
                    <tr>
                        <th>رقم المادة</th>
                        <th>الوصف</th>
                        <th>الوحدة</th>
                        <th>المصروف</th>
                        <th>المرتجع</th>
                        <th>الصافي</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($materials as $mat): ?>
                        <tr>
                            <td class="num" dir="ltr"><?= Security::e((string)$mat['material_code']) ?></td>
                            <td><?= Security::e((string)$mat['description']) ?></td>
                            <td><?= Security::e((string)$mat['unit']) ?></td>
                            <td class="num"><?= Security::e((string)$mat['disbursed_qty']) ?></td>
                            <td class="num"><?= Security::e((string)$mat['returned_qty']) ?></td>
                            <td class="num"><strong><?= Security::e((string)$mat['net_qty']) ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <div class="signatures">
            <div class="sig-box">
                <strong>مهندس المقاول</strong>
                <div style="margin-top:2.2rem; color:#64748b;">الاسم والتوقيع</div>
            </div>
            <div class="sig-box">
                <strong>مهندس الاستشاري</strong>
                <div style="margin-top:2.2rem; color:#64748b;">الاسم والتوقيع</div>
            </div>
            <div class="sig-box">
                <strong>ممثل الشركة السعودية للكهرباء</strong>
                <div style="margin-top:2.2rem; color:#64748b;">الاسم والاعتماد</div>
            </div>
        </div>
    </div>
</body>
</html>
