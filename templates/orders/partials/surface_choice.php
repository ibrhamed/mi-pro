<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\Helpers;
use MiPro\OcrService;
use MiPro\Security;

/**
 * Batch 36 (coordinator 2026-12-11, option b): the «راجع» surfaces of the order's scanned sketches — the marks of the
 * drawing and the table under it differ above 2 % (V-62, the guide v2 p3: the table governs until the employee decides).
 * Each surface: both numbers side by side and the employee's one click — «خد مجموع علامات الرسم (X)» (only when every
 * segment of that surface has its written length; else the table only) or «خد الجدول (Y)», POST
 * /orders/{id}/trench/surface-choice (orders.edit, CSRF, the preview guard, the approved lock). Nothing is taken on its own.
 *
 * @var int $orderId
 * @var bool $isLocked
 * @var list<array<string, mixed>> $surfaceChoices OcrService::surfaceChoiceList (still open)
 */
$scList = (array)($surfaceChoices ?? []);
if ($scList === []) {
    return;
}
$scEdit = !$isLocked && Auth::can('orders.edit');
$scLen = static fn(float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
?>
<div class="alert no-print" role="alert" id="surface-choice" style="background:#fff7ed; border:1px solid #fb923c; color:#9a3412;">
    <strong>راجع: علامات الرسم والجدول تحت الكروكي مختلفين أكتر من 2%</strong>
    <div class="form-hint">الجدول هو المعتمد لحد ما تختار. اختار الرقم الصح لكل سطح:</div>
    <?php foreach ($scList as $sc): ?>
        <?php $scM = $scLen((float)$sc['marks']); $scT = $scLen((float)$sc['table']); ?>
        <div class="sc-row" style="margin-top:.5rem; display:flex; flex-wrap:wrap; gap:.5rem; align-items:center;">
            <span><?= Security::e((string)$sc['label']) ?>: علامات الرسم <?= Security::e($scM) ?> م · الجدول <?= Security::e($scT) ?> م (فرق <?= Security::e($scLen((float)$sc['diff'])) ?> م)</span>
            <?php if ($scEdit): ?>
                <?php foreach (($sc['complete'] ? [OcrService::SURFACE_CHOICE_MARKS => 'خد مجموع علامات الرسم (' . $scM . ')'] : []) + [OcrService::SURFACE_CHOICE_TABLE => 'خد الجدول (' . $scT . ')'] as $scC => $scLabel): ?>
                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . (int)$orderId . '/trench/surface-choice')) ?>" style="display:inline;">
                        <?= Security::csrfField() ?>
                        <input type="hidden" name="doc_id" value="<?= (int)$sc['doc_id'] ?>">
                        <input type="hidden" name="page" value="<?= (int)$sc['page'] ?>">
                        <input type="hidden" name="surface" value="<?= Security::e((string)$sc['surface']) ?>">
                        <input type="hidden" name="choice" value="<?= Security::e($scC) ?>">
                        <button type="submit" class="btn btn-secondary btn-sm"><?= Security::e($scLabel) ?></button>
                    </form>
                <?php endforeach; ?>
                <?php if (!$sc['complete']): ?>
                    <span class="form-hint">فيه مقطع <?= Security::e((string)$sc['label']) ?> على الرسم من غير طول مكتوب، فمجموع العلامات مش كامل.</span>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (Helpers::canSeeTech()): ?>
                <details class="form-hint"><summary>تفاصيل فنية</summary>V-62 · <?= Security::e((string)$sc['doc_name']) ?> · ص<?= (int)$sc['page'] ?> · <?= Security::e((string)$sc['surface']) ?></details>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
