<?php
declare(strict_types=1);

use MiPro\CalculationEngine;
use MiPro\Helpers;
use MiPro\Security;

/** @var array<string, mixed> $order */
/** @var array<string, mixed> $finSummary */
/** @var array<string, mixed>|null $olapJob */
/** @var float $contractorTotal */
/** @var float $consultantTotal */
/** @var array<int, array<string, mixed>> $boqItems */

$olapJob = $olapJob ?? null;
$frameTitle = 'شهادة المقايسة — شهادة إنجاز الأعمال';
$frameTypeLabel = 'شهادة المقايسة';
require dirname(__DIR__) . '/partials/frame_header.php';

$deductionAmt = (float)($finSummary['deduction_amount'] ?? 0);
$vatRate      = (float)($finSummary['vat_rate'] ?? 15);
$vatAmt       = (float)($finSummary['vat_amount'] ?? 0);
$grandTotal   = (float)($finSummary['contractor_grand_total'] ?? 0); // review of batch 2: from the one summary, no fallback sum here
$olapLabor    = is_array($olapJob) && isset($olapJob['labor_cost']) && $olapJob['labor_cost'] !== null
    ? number_format((float)$olapJob['labor_cost'], 2) . ' ر.س'
    : '—';
$olapStatus   = is_array($olapJob) && !empty($olapJob['wo_status']) ? (string)$olapJob['wo_status'] : '—';
$olapAssignDt = is_array($olapJob) && !empty($olapJob['delivered_to_contractor_at']) ? substr((string)$olapJob['delivered_to_contractor_at'], 0, 10) : '—';
?>

<div class="table-wrap">
    <table class="rn061-frame-table">
        <thead>
            <tr>
                <th colspan="4">بيانات شهادة المقايسة (من ملف الموقف وبيانات الأمر — الحقل الناقص يظهر «—» دون تخمين)</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td class="rn061-lbl" style="width:22%;">رقم أمر العمل / النوع</td>
                <td class="rn061-val num" style="width:28%;"><strong><?= Security::e((string)($order['wo_type'] ?? '—')) ?> - <?= Security::e((string)($order['wo_number'] ?? '—')) ?></strong></td>
                <td class="rn061-lbl" style="width:22%;">رقم العقد وسنة الأسعار</td>
                <td class="rn061-val num" style="width:28%;"><?= Security::e((string)($order['contract_no'] ?: '—')) ?> (<?= Security::e((string)($order['price_year'] ?: '—')) ?>)</td>
            </tr>
            <tr>
                <td class="rn061-lbl">حالة الأمر في الموقف (أولاب)</td>
                <td class="rn061-val"><?= Security::e($olapStatus) ?></td>
                <td class="rn061-lbl">تاريخ الإسناد (أولاب)</td>
                <td class="rn061-val num"><?= Security::e($olapAssignDt) ?></td>
            </tr>
            <tr>
                <td class="rn061-lbl">تقدير العمالة (أولاب)</td>
                <td class="rn061-val num"><?= Security::e($olapLabor) ?></td>
                <td class="rn061-lbl">عدد بنود المقايسة المعتمدة</td>
                <td class="rn061-val num"><strong><?= Security::e((string)count(CalculationEngine::countedItems($boqItems))) /* decision D4 (review M5): counted lines only */ ?></strong></td>
            </tr>
            <tr>
                <td class="rn061-lbl">إجمالي سعر المقاول (قبل الضريبة)</td>
                <td class="rn061-val num"><strong><?= Security::e(number_format($contractorTotal, 2)) ?> ر.س</strong></td>
                <td class="rn061-lbl">إجمالي سعر الاستشاري</td>
                <td class="rn061-val num"><strong><?= Security::e(number_format($consultantTotal, 2)) ?> ر.س</strong></td>
            </tr>
            <tr>
                <td class="rn061-lbl">الحسم / الخصومات</td>
                <td class="rn061-val num"><?= Security::e(number_format($deductionAmt, 2)) ?> ر.س</td>
                <td class="rn061-lbl">ضريبة القيمة المضافة (<?= Security::e((string)$vatRate) ?>%)</td>
                <td class="rn061-val num"><?= Security::e(number_format($vatAmt, 2)) ?> ر.س</td>
            </tr>
        </tbody>
        <tfoot>
            <tr>
                <td colspan="2" style="text-align:center;">الإجمالي المستحق شامل الضريبة (المقاول)</td>
                <td colspan="2" class="num" style="text-align:center; font-size:1.05rem;"><strong><?= Security::e(number_format($grandTotal, 2)) ?> ر.س</strong></td>
            </tr>
        </tfoot>
    </table>
</div>

<?php require dirname(__DIR__) . '/partials/frame_footer.php'; ?>
