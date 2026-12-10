<?php
declare(strict_types=1);

use MiPro\Security;

/** @var array<string, mixed> $order */
/** @var array<int, array<string, mixed>> $pre155Audit */
/** @var float $contractorTotal */
/** @var float $consultantTotal */

$pre155Audit = $pre155Audit ?? [];
// batch 28b: the employee tab reads plain text; the official print (export_print.php) and the owner keep the original
$f155Raw = !empty($frameOfficialPrint) || \MiPro\Helpers::canSeeTech();
$frameTitle = 'نموذج 155 — إقرار المقاول وموازنة الاستشاري (① ② ③)';
$frameTypeLabel = 'نموذج 155';
require dirname(__DIR__) . '/partials/frame_header.php';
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
                <td class="rn061-val" style="width:30%;">مؤسسة السهلي للمقاولات</td>
                <td class="rn061-lbl" style="width:20%;">رقم أمر العمل / العقد</td>
                <td class="rn061-val num" style="width:30%;"><?= Security::e((string)($order['wo_number'] ?? '—')) ?> · <?= Security::e((string)($order['contract_no'] ?: '—')) ?></td>
            </tr>
            <tr>
                <?php // OWNER DECISION PENDING (review of batch 2): no official source was found for the wording below (not in
                      // references/, docs/ or the 155 checklist) — kept as is, never reworded here, until the owner gives the
                      // text of the official form 155 declaration (file + page). ?>
                <td colspan="4" style="padding:0.55rem 0.75rem; line-height:1.7;">
                    <span class="form-hint" style="display:block; margin-bottom:0.25rem;">⚠ صيغة الإقرار دي مؤقتة ومن غير مصدر رسمي لحد دلوقتي — مستنية نص نموذج 155 الرسمي من المالك.</span>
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

    <!-- ③ قائمة تدقيق نموذج 155 (M5 + M10: قراءة applicable و ready من المحرك مباشرة بدون أزرار راديو لا تحفظ) -->
    <table class="rn061-frame-table">
        <thead>
            <tr>
                <th style="width:48px;">م<br>S/N</th>
                <th>③ بند قائمة تدقيق نموذج 155</th>
                <th style="width:120px;">الانطباق</th>
                <th style="width:130px;">الجاهزية</th>
                <th><?= $f155Raw ? 'الملاحظة من المحرك' : 'الملاحظة' ?></th>
            </tr>
        </thead>
        <tbody>
            <?php if ($pre155Audit === []): ?>
                <tr>
                    <td colspan="5" style="text-align:center; padding:1rem; color:#64748B;"><?= $f155Raw ? '— لا توجد بيانات تدقيق 155 من المحرك —' : '— لا توجد بيانات تدقيق 155 —' ?></td>
                </tr>
            <?php else: ?>
                <?php foreach ($pre155Audit as $idx => $chk): ?>
                    <?php
                    $cLabel = (string)($chk['label'] ?? $chk['title'] ?? $chk['name'] ?? '—');
                    $isApp  = array_key_exists('applicable', $chk) ? (bool)$chk['applicable'] : null;
                    $isRdy  = array_key_exists('ready', $chk) ? (bool)$chk['ready'] : null;
                    $cNote  = trim((string)($chk['note'] ?? '')) ?: '—';
                    ?>
                    <tr>
                        <td class="num" style="text-align:center;"><?= Security::e($idx + 1) ?></td>
                        <td><?= Security::e($f155Raw ? $cLabel : \MiPro\Helpers::plain($cLabel, $cLabel)) ?></td>
                        <td style="text-align:center;">
                            <?php if ($isApp === null): ?>
                                <span class="badge badge-neutral">—</span>
                            <?php elseif ($isApp): ?>
                                <span class="badge badge-ready">ينطبق</span>
                            <?php else: ?>
                                <span class="badge badge-neutral">لا ينطبق</span>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:center;">
                            <?php if ($isApp === false): ?>
                                <span class="badge badge-neutral">—</span>
                            <?php elseif ($isRdy === true): ?>
                                <span class="badge badge-approved">جاهز ✓</span>
                            <?php elseif ($isRdy === false): ?>
                                <span class="badge badge-review">ناقص</span>
                            <?php else: ?>
                                <span class="badge badge-neutral">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="form-hint"><?= Security::e($f155Raw ? $cNote : \MiPro\Helpers::plain($cNote, $cNote)) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<?php require dirname(__DIR__) . '/partials/frame_footer.php'; ?>
