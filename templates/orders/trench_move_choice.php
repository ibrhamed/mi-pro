<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;
use MiPro\TrenchCalcEngine;

/**
 * Moving a drawing's lengths onto an order that already has trench rows (coordinator 2026-12-10, batch 27b — the user
 * decides, nothing is guessed from file names): «استبدال» (the default) archives every current trench row and puts the
 * drawing's rows instead; «إضافة مسار جديد» adds them as another route and needs the route's name. Nothing has been
 * written when this page shows. Plain Arabic for the employee: no codes, no document numbers.
 *
 * @var array<string, mixed>|null $order
 * @var int $orderId
 * @var string $route the move route (POST)
 * @var string $back
 * @var string $docName
 * @var array{existing_rows: int, existing_m: float, new_m: float} $summary
 */
$fmtM = static fn(float $v): string => Helpers::formatMeters($v, 2, ',');
$woNumber = is_array($order) ? (string)($order['wo_number'] ?? $orderId) : (string)$orderId;
?>
<div class="page-header">
    <div>
        <h1 class="page-title">نقل أطوال المخطط لجدول الحفر</h1>
        <p class="page-desc">أمر العمل <span class="num"><?= Security::e($woNumber) ?></span> — الجدول فيه أطوال قبل كده. اختار تعمل إيه بالمخطط «<?= Security::e($docName) ?>». <strong>لسه ما اتحفظش أي حاجة.</strong></p>
    </div>
    <a class="btn btn-secondary" href="<?= Security::e(Helpers::url($back)) ?>">إلغاء والرجوع</a>
</div>

<section class="card" id="trench-move-choice">
    <div class="card-body">
        <p class="num" style="font-size:1.1rem;" id="trench-move-lengths">الموجود: <strong><?= Security::e($fmtM((float)$summary['existing_m'])) ?> م</strong> · المخطط الجديد: <strong><?= Security::e($fmtM((float)$summary['new_m'])) ?> م</strong></p>

        <form method="post" action="<?= Security::e(Helpers::url($route)) ?>" style="margin-bottom:1rem;">
            <?= Security::csrfField() ?>
            <input type="hidden" name="trench_choice" value="<?= Security::e(TrenchCalcEngine::MOVE_REPLACE) ?>">
            <button type="submit" class="btn btn-primary" autofocus>استبدال</button>
            <span class="form-hint">الأطوال الموجودة تتأرشف (ما بتتمسحش) وأطوال المخطط ده تبقى مكانها. استخدمه لو ده تعديل لنفس المخطط أو نفس الملف اترفع تاني.</span>
        </form>

        <form method="post" action="<?= Security::e(Helpers::url($route)) ?>">
            <?= Security::csrfField() ?>
            <input type="hidden" name="trench_choice" value="<?= Security::e(TrenchCalcEngine::MOVE_ADD_ROUTE) ?>">
            <label for="route_note" style="display:block; margin-bottom:0.25rem;">اسم المسار الجديد (لازم)</label>
            <input type="text" class="input" id="route_note" name="route_note" required maxlength="120" placeholder="مثلاً: من المحطة لغرفة التفتيش" style="max-width:28rem;">
            <button type="submit" class="btn btn-secondary">إضافة مسار جديد</button>
            <span class="form-hint">الأطوال الموجودة تفضل زي ما هي وأطوال المخطط ده تتضاف عليها. استخدمه بس لو ده مخطط لمسار تاني فعلاً.</span>
        </form>
    </div>
</section>
