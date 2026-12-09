<?php
declare(strict_types=1);

use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Helpers;
use MiPro\LifecycleRepository;
use MiPro\Security;

/** @var string $pageTitle */
/** @var array<string, mixed> $order */
/** @var array<int, array<string, mixed>> $boqItems */
/** @var array<string, mixed>|null $lifecycle */

// AG-5: the label reads the same blocker count as «اعتمد» (OrderExportController → RulesEngine::approvalBlockersForOrder)
$statusMeta = Helpers::statusMeta((string)$order['status'], isset($statusBlockers) ? (int)$statusBlockers : null);
$isDraft = ((string)$order['status'] !== 'approved');
$vatRate = (float)($lifecycle['vat_rate'] ?? ($order['vat_rate'] ?? CalculationEngine::DEFAULT_VAT_RATE));
$deduction = (float)($lifecycle['deduction_amount'] ?? ($order['deduction_amount'] ?? 0.0));
$fin = CalculationEngine::summarizeBoq($boqItems, $vatRate, $deduction);
$collected = isset($lifecycle['collected_amount']) && $lifecycle['collected_amount'] !== null ? (float)$lifecycle['collected_amount'] : 0.0;
$remaining = round(max(0.0, $fin['contractor_grand_total'] - $collected), 2);
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= Security::e($pageTitle) ?> — <?= Security::e(Helpers::appName()) ?></title>
    <style>
        body { font-family: "IBM Plex Sans Arabic", "Segoe UI", Tahoma, Arial, sans-serif; color: #171716; margin: 0; padding: 1.5rem; background: #f6f6f3; }
        .no-print { max-width: 960px; margin: 0 auto 1rem; display: flex; gap: 0.5rem; justify-content: flex-end; }
        .btn { padding: 0.5rem 1rem; border-radius: 7px; border: 1px solid #d9d6cf; background: #fff; color: #171716; font-family: inherit; font-weight: 600; cursor: pointer; text-decoration: none; font-size: 0.9rem; }
        .btn-primary { background: #0c6b58; color: #fff; border-color: #0c6b58; }
        .sheet { max-width: 960px; margin: 0 auto; background: #fff; border: 1px solid #d9d6cf; border-radius: 10px; padding: 1.85rem; position: relative; }
        .draft-wm { position: fixed; top: 45%; left: 50%; transform: translate(-50%, -50%) rotate(-30deg); font-size: 3.8rem; font-weight: 800; color: rgba(179,38,30,0.1); pointer-events: none; white-space: nowrap; }
        .head { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 3px solid #0c6b58; padding-bottom: 1rem; margin-bottom: 1.25rem; }
        .head h1 { margin: 0; font-size: 1.38rem; color: #0c6b58; }
        .grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 0.65rem; margin-bottom: 1.25rem; }
        .cell { border: 1px solid #e7e5df; border-radius: 6px; padding: 0.55rem 0.75rem; font-size: 0.88rem; }
        .cell span { display: block; font-size: 0.75rem; color: #74726b; }
        table { width: 100%; border-collapse: collapse; font-size: 0.9rem; margin-bottom: 1.25rem; }
        th, td { border: 1px solid #d9d6cf; padding: 0.6rem 0.75rem; text-align: right; }
        th { background: #0c6b58; color: #fff; }
        .tot { background: #e4f2ee; font-weight: 700; }
        .num { font-variant-numeric: tabular-nums; direction: ltr; unicode-bidi: plaintext; }
        .sigs { display: grid; grid-template-columns: repeat(3, 1fr); gap: 1rem; margin-top: 2rem; text-align: center; }
        .sig { border: 1px dashed #a3a199; border-radius: 8px; padding: 1rem; min-height: 92px; font-size: 0.86rem; }
        @media print { body { background: #fff; padding: 0; } .sheet { border: none; padding: 0.5rem; max-width: 100%; } .no-print { display: none; } }
    </style>
</head>
<body>
    <?php if ($isDraft): ?>
        <div class="draft-wm">نسخة مسودة — غير معتمدة</div>
    <?php endif; ?>

    <div class="no-print">
        <a class="btn" href="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'] . '?tab=log')) ?>">← العودة لأمر العمل</a>
        <button class="btn btn-primary" onclick="window.print()">طباعة الشهادة / PDF</button>
    </div>

    <div class="sheet">
        <div class="head">
            <div>
                <h1>شهادة المقايسة والمستخلص المالي — <?= Security::e(Helpers::appName()) ?></h1>
                <p style="margin:0.25rem 0 0; color:#74726b; font-size:0.86rem;">
                    محرك الحساب الموحّد <?= Security::e($fin['engine_version']) ?> · قائمة أسعار <?= Security::e(CatalogRepository::detectPriceYear($order)) ?>
                </p>
            </div>
            <div style="text-align:left; font-size:0.85rem;">
                <div><strong>الحالة:</strong> <?= Security::e($statusMeta['label']) ?> (v<?= Security::e((int)($order['version_no'] ?? 1)) ?>)</div>
                <div><strong>التحصيل:</strong> <?= Security::e(LifecycleRepository::statusLabel((string)($lifecycle['collection_status'] ?? 'pending'))) ?></div>
                <div><strong>التاريخ:</strong> <span class="num"><?= Security::e(date('Y-m-d')) ?></span></div>
            </div>
        </div>

        <div class="grid">
            <div class="cell"><span>رقم أمر العمل</span><strong class="num"><?= Security::e((string)$order['wo_number']) ?></strong></div>
            <div class="cell"><span>نوع الأمر / الإدارة</span><strong><?= Security::e((string)$order['wo_type']) ?> · <?= Security::e((string)($order['region'] ?: 'جدة')) ?></strong></div>
            <div class="cell"><span>رقم العقد</span><strong class="num"><?= Security::e((string)($order['contract_no'] ?: '—')) ?></strong></div>
            <div class="cell"><span>رقم الشهادة وتاريخها</span><strong class="num"><?= Security::e((string)($lifecycle['certificate_no'] ?? '—')) ?> <?= !empty($lifecycle['certificate_date']) ? '(' . Security::e((string)$lifecycle['certificate_date']) . ')' : '' ?></strong></div>
            <div class="cell"><span>رقم المستخلص وتاريخه</span><strong class="num"><?= Security::e((string)($lifecycle['extract_no'] ?? '—')) ?> <?= !empty($lifecycle['extract_date']) ? '(' . Security::e((string)$lifecycle['extract_date']) . ')' : '' ?></strong></div>
            <div class="cell"><span>الموقع</span><strong><?= Security::e((string)($order['location'] ?: '—')) ?></strong></div>
            <div class="cell" style="grid-column: 1 / -1;"><span>الاستشاري</span><strong><?= Security::e(\MiPro\WorkOrderRepository::consultantName($order) ?: '—') ?></strong></div>
        </div>

        <table>
            <thead>
                <tr>
                    <th>البيان المالي</th>
                    <th style="width:220px;">القيمة (ر.س)</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>إجمالي قيمة الأعمال المنفذة — المقاول (<?= Security::e($fin['items_count']) ?> بند)</td>
                    <td class="num"><strong><?= Security::e(number_format($fin['contractor_subtotal'], 2)) ?></strong></td>
                </tr>
                <tr>
                    <td>إجمالي قيمة الإشراف — الاستشاري</td>
                    <td class="num"><?= Security::e(number_format($fin['consultant_subtotal'], 2)) ?></td>
                </tr>
                <tr>
                    <td>الخصومات / الغرامات التعاقدية</td>
                    <td class="num"><?= Security::e(number_format($fin['deduction_amount'], 2)) ?></td>
                </tr>
                <tr>
                    <td>الوعاء الخاضع لضريبة القيمة المضافة</td>
                    <td class="num"><?= Security::e(number_format($fin['taxable_base'], 2)) ?></td>
                </tr>
                <tr>
                    <td>ضريبة القيمة المضافة (<?= Security::e($fin['vat_rate']) ?>%)</td>
                    <td class="num"><?= Security::e(number_format($fin['vat_amount'], 2)) ?></td>
                </tr>
                <tr class="tot">
                    <td>الإجمالي النهائي المستحق شامل ضريبة القيمة المضافة</td>
                    <td class="num"><?= Security::e(number_format($fin['contractor_grand_total'], 2)) ?></td>
                </tr>
                <tr>
                    <td>المبلغ المحصّل فعلياً <?= !empty($lifecycle['collection_date']) ? '(بتاريخ ' . Security::e((string)$lifecycle['collection_date']) . ')' : '' ?></td>
                    <td class="num"><?= Security::e(number_format($collected, 2)) ?></td>
                </tr>
                <tr class="tot">
                    <td>الرصيد المتبقي للتحصيل</td>
                    <td class="num"><?= Security::e(number_format($remaining, 2)) ?></td>
                </tr>
            </tbody>
        </table>

        <div class="sigs">
            <div class="sig"><strong>الإدارة المالية — المقاول</strong><div style="margin-top:2.2rem; color:#74726b;">التوقيع والختم</div></div>
            <div class="sig"><strong>الاستشاري المشرف</strong><div style="margin-top:2.2rem; color:#74726b;">المراجعة والمطابقة</div></div>
            <div class="sig"><strong>اعتماد الشركة السعودية للكهرباء</strong><div style="margin-top:2.2rem; color:#74726b;">الاعتماد النهائي</div></div>
        </div>
    </div>
</body>
</html>
