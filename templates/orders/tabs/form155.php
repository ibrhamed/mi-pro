<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/** @var array<string, mixed> $order */
/** @var array<int, array<string, mixed>> $pre155Audit */
/** @var float $contractorTotal */
/** @var float $consultantTotal */
/** @var bool $isLocked */

$pre155Audit = $pre155Audit ?? [];
$frameTitle = 'نموذج 155 — إقرار المقاول وموازنة الاستشاري (① ② ③)';
$frameTypeLabel = 'نموذج 155';
require dirname(__DIR__) . '/partials/frame_header.php';

$defaultChecklist = [
    ['code' => '155-01', 'title' => 'مخطط الأزبلت المعتمد (As-Built)', 'status' => 'review'],
    ['code' => '155-02', 'title' => 'نموذج حساب الكميات / الحفريات', 'status' => 'review'],
    ['code' => '155-03', 'title' => 'بيان الأعمال المنفذة (المقايسة الفعلية)', 'status' => 'ok'],
    ['code' => '155-04', 'title' => 'موازنة المواد وصرفيات المستودع (SAP / UDS)', 'status' => 'review'],
    ['code' => '155-05', 'title' => 'شهادات المختبر واختبارات الكابلات (VLF / PD)', 'status' => 'review'],
    ['code' => '155-06', 'title' => 'تصاريح الحفر البلدية (الأمانة)', 'status' => 'review'],
];
$checklistRows = $pre155Audit !== [] ? $pre155Audit : $defaultChecklist;
?>

<div class="table-wrap">
    <!-- ① إقرار المقاول بإنجاز الأعمال -->
    <table class="rn061-frame-table" style="margin-bottom:0.6rem;">
        <thead>
            <tr>
                <th colspan="4">① إقرار المقاول بإنجاز الأعمال وتقديم المعاملة للاستشاري</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td class="rn061-lbl" style="width:20%;">المقاول</td>
                <td class="rn061-val" style="width:30%;">مؤسسة السهلي للتجارة والمقاولات</td>
                <td class="rn061-lbl" style="width:20%;">رقم أمر العمل / العقد</td>
                <td class="rn061-val num" style="width:30%;"><?= Security::e((string)($order['wo_number'] ?? '—')) ?> · <?= Security::e((string)($order['contract_no'] ?: '—')) ?></td>
            </tr>
            <tr>
                <td colspan="4" style="padding:0.55rem 0.75rem; line-height:1.7;">
                    نقرّ نحن مؤسسة السهلي للمقاولات بأن جميع الأعمال الواردة في بيان الأعمال والمواد والحفريات قد تم تنفيذها وفق مواصفات الشركة السعودية للكهرباء والعقد الموحّد، وأن الكميات مطابقة للواقع المنفّذ بالطبيعة.
                </td>
            </tr>
        </tbody>
    </table>

    <!-- ② موازنة الاستشاري -->
    <table class="rn061-frame-table" style="margin-bottom:0.6rem;">
        <thead>
            <tr>
                <th colspan="4">② ملخص موازنة المقاول والاستشاري</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td class="rn061-lbl" style="width:25%;">إجمالي المقاول (ر.س)</td>
                <td class="rn061-val num" style="width:25%;"><strong><?= Security::e(number_format($contractorTotal, 2)) ?></strong></td>
                <td class="rn061-lbl" style="width:25%;">إجمالي الاستشاري (ر.س)</td>
                <td class="rn061-val num" style="width:25%;"><strong><?= Security::e(number_format($consultantTotal, 2)) ?></strong></td>
            </tr>
        </tbody>
    </table>

    <!-- ③ قائمة تدقيق نموذج 155 (ينطبق / لا ينطبق فقط — RN-061 §1) -->
    <table class="rn061-frame-table">
        <thead>
            <tr>
                <th style="width:48px;">م<br>S/N</th>
                <th>③ بند قائمة تدقيق نموذج 155</th>
                <th style="width:130px;">حالة المستند</th>
                <th style="width:170px;">التقييم (ينطبق / لا ينطبق)</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($checklistRows as $idx => $chk): ?>
                <?php
                $cLabel = (string)($chk['title'] ?? $chk['label'] ?? $chk['name'] ?? 'بند');
                $cState = (string)($chk['status'] ?? $chk['state'] ?? 'review');
                $cOk    = in_array($cState, ['ok', 'pass', 'present', 'done'], true);
                ?>
                <tr>
                    <td class="num" style="text-align:center;"><?= Security::e($idx + 1) ?></td>
                    <td><?= Security::e($cLabel) ?></td>
                    <td style="text-align:center;">
                        <span class="badge <?= $cOk ? 'badge-approved' : 'badge-review' ?>"><?= $cOk ? 'موجود' : 'قيد المراجعة' ?></span>
                    </td>
                    <td style="text-align:center;">
                        <label style="margin-left:0.65rem; cursor:pointer;">
                            <input type="radio" name="rn061_155_<?= Security::e($idx) ?>" value="applies" checked <?= $isLocked ? 'disabled' : '' ?>> ينطبق
                        </label>
                        <label style="cursor:pointer;">
                            <input type="radio" name="rn061_155_<?= Security::e($idx) ?>" value="na" <?= $isLocked ? 'disabled' : '' ?>> لا ينطبق
                        </label>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php require dirname(__DIR__) . '/partials/frame_footer.php'; ?>
