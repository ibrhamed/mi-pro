<?php
declare(strict_types=1);

use MiPro\BoqChangeGuard;
use MiPro\Helpers;
use MiPro\Security;

/**
 * Preview before a button that changes the BOQ (docs/SPEC_DANGEROUS_BUTTONS_PREVIEW_2026-12-09.md §3-5): totals before →
 * after, the lines that change (grouped by code), the other changes, the red «big» / orange «human» banners and the one
 * confirmation form (CSRF + one-time token). Nothing has been written when this page shows.
 *
 * @var array<string, mixed>|null $order
 * @var int $orderId
 * @var string $actionKey
 * @var string $actionLabel
 * @var array<string, mixed> $diff
 * @var array<string, mixed>|null $projection
 * @var string|null $token
 * @var string $route
 * @var string $back
 * @var string|null $error
 * @var list<array{text:string, link:string, link_label:string, tech:string}> $whyEmpty batch 30 «ليه مفيش بنود»
 *      (BoqPreparationService::whyEmpty, computed by the route — [] = no card)
 * @var list<string> $previewNotes batch 32 (G1): rows the run leaves as they are («اتعدّل يدوي، ما اتغيرش»), [] = none
 * @var string $previewChoice batch 32 re-review LOW-1: the sketch reading waits for the employee's choice ('' = none)
 * @var list<string> $labAlerts the lab certificate warnings of the run (RulesEngine::labCertificateFindings), [] = none
 */
$labAlerts = isset($labAlerts) && is_array($labAlerts) ? $labAlerts : [];
$previewNotes = isset($previewNotes) && is_array($previewNotes) ? $previewNotes : [];
$previewChoice = isset($previewChoice) && is_string($previewChoice) ? trim($previewChoice) : '';
$fmt = static fn(float $v): string => number_format($v, 2);
$fmtQ = static fn(float $v): string => rtrim(rtrim(number_format($v, 3, '.', ','), '0'), '.');
$sign = static fn(float $v): string => ($v > 0 ? '+' : '') . number_format($v, 2);
$kindLabel = [
    'add'     => ['يتضاف', 'badge-ready'],
    'archive' => ['يتأرشف', 'badge-error'],
    'qty'     => ['تتغير الكمية', 'badge-review'],
    'price'   => ['يتغير السعر', 'badge-review'],
    'other'   => ['تتغير بياناته', 'badge-neutral'],
];
$headerLabels = [
    'wo_type' => 'نوع الأمر', 'contract_no' => 'العقد', 'price_year' => 'سنة الأسعار', 'price_list_ref' => 'قائمة الأسعار', 'location' => 'الموقع',
    'project_name' => 'المشروع', 'consultant_name' => 'الاستشاري', 'station_no' => 'المحطة', 'region' => 'المنطقة', 'office_name' => 'المكتب', 'delivery_date' => 'تاريخ التسليم',
    'department' => 'الإدارة', 'status' => 'الحالة', 'version_no' => 'الإصدار', 'vat_rate' => 'الضريبة', 'deduction_amount' => 'الخصم',
    'lv_allowance_m' => 'السماح', 'wo_number' => 'رقم الأمر', 'deleted_at' => 'الحذف',
];
$otherLabels = ['wo_materials' => 'سطور المواد', 'wo_qty_calc_rows' => 'سطور نموذج حساب الكميات'];
$t = $diff['totals'];
$woNumber = is_array($order) ? (string)($order['wo_number'] ?? $orderId) : (string)$orderId;
$noop = $token === null;
$renderCodes = static function (array $byCode) use ($kindLabel, $fmt, $fmtQ, $sign): void {
    ?>
    <div class="table-wrap">
        <table class="rn061-frame-table" id="change-preview-lines">
            <thead>
            <tr>
                <th>الحالة</th>
                <th>الكود</th>
                <th>الوصف</th>
                <th>الكمية قبل ← بعد</th>
                <th>سعر المقاول قبل ← بعد</th>
                <th>إجمالي السطر قبل ← بعد</th>
                <th>الفرق</th>
                <th>المصدر</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($byCode as $c): ?>
                <?php [$kl, $kc] = $kindLabel[$c['kind']] ?? ['يتغير', 'badge-neutral']; ?>
                <tr<?= $c['human'] ? ' style="background:#fff7ed;"' : '' ?>>
                    <td><span class="badge <?= Security::e($kc) ?>"><?= Security::e($kl) ?></span>
                        <?php if ($c['human']): ?><span class="badge badge-review" title="سطر قرّره إنسان (user_reviewed / قرار مالك)">متراجع من إنسان</span><?php endif; ?>
                        <?php if ($c['locked']): ?><span class="badge badge-error">مقفول بالاعتماد</span><?php endif; ?>
                    </td>
                    <td class="num" dir="ltr"><?= Security::e($c['item_code']) ?></td>
                    <td><?= Security::e(Helpers::strSub((string)$c['description'], 0, 140)) ?></td>
                    <td class="num"><?= Security::e($fmtQ((float)$c['qty_before'])) ?> ← <strong><?= Security::e($fmtQ((float)$c['qty_after'])) ?></strong> <?= Security::e((string)$c['unit']) ?></td>
                    <td class="num"><?= Security::e($c['price_before'] === null ? '—' : ($c['price_before'] === 'mixed' ? 'متعدد' : $fmt((float)$c['price_before']))) ?>
                        ← <?= Security::e($c['price_after'] === null ? '—' : ($c['price_after'] === 'mixed' ? 'متعدد' : $fmt((float)$c['price_after']))) ?></td>
                    <td class="num"><?= Security::e($fmt((float)$c['total_before'])) ?> ← <strong><?= Security::e($fmt((float)$c['total_after'])) ?></strong></td>
                    <td class="num" dir="ltr"><?= Security::e($sign((float)$c['total_after'] - (float)$c['total_before'])) ?></td>
                    <td><?= Security::e((string)$c['sources']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
};
?>

<div class="page-header">
    <div>
        <h1 class="page-title">معاينة قبل التنفيذ: <?= Security::e($actionLabel) ?></h1>
        <p class="page-desc">أمر العمل <span class="num"><?= Security::e($woNumber) ?></span> — ده اللي هيحصل لو أكّدت. <strong>لسه ما اتنفذش ولا اتحفظ أي حاجة.</strong></p>
    </div>
    <a class="btn btn-secondary" href="<?= Security::e(Helpers::url($back)) ?>">إلغاء والرجوع</a>
</div>

<?php if ($error !== null && $error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= Security::e($error) ?></div>
<?php endif; ?>

<?php if (!empty($diff['big'])): ?>
    <div class="alert alert-error" role="alert" id="change-preview-big">
        <strong>تغيير كبير:</strong> إجمالي المقاول هيتغير <?= Security::e($sign((float)$t['contractor_total']['delta'])) ?> ر.س
        <?= $t['contractor_total']['pct'] !== null ? '(' . Security::e(number_format((float)$t['contractor_total']['pct'], 1)) . '%)' : '' ?>
        — الحد <?= Security::e((string)(BoqChangeGuard::BIG_PCT * 100)) ?>% أو <?= Security::e(number_format(BoqChangeGuard::BIG_ABS)) ?> ر.س. راجع الجدول كويس قبل التأكيد.
    </div>
<?php endif; ?>
<?php if (!empty($diff['human'])): ?>
    <div class="alert" role="alert" id="change-preview-human" style="background:#fff7ed; border:1px solid #fb923c; color:#9a3412;">
        <strong>تنبيه:</strong> فيه سطر قرّره إنسان (متراجع / قرار مالك) هيتأرشف أو هتتغير كميته أو سعره. السطور دي معلّمة بالبرتقالي.
    </div>
<?php endif; ?>

<section class="card">
    <div class="card-header"><h2 class="card-title">الإجمالي</h2></div>
    <div class="card-body">
        <div class="table-wrap">
            <table class="rn061-frame-table" id="change-preview-totals">
                <thead><tr><th></th><th>قبل</th><th>بعد</th><th>الفرق</th><th>النسبة</th></tr></thead>
                <tbody>
                <?php foreach (['contractor_total' => 'المقاول', 'consultant_total' => 'الاستشاري'] as $k => $lbl): ?>
                    <tr>
                        <th><?= Security::e($lbl) ?></th>
                        <td class="num"><?= Security::e($fmt((float)$t[$k]['before'])) ?></td>
                        <td class="num"><strong><?= Security::e($fmt((float)$t[$k]['after'])) ?></strong></td>
                        <td class="num" dir="ltr"><?= Security::e($sign((float)$t[$k]['delta'])) ?></td>
                        <td class="num" dir="ltr"><?= $t[$k]['pct'] !== null ? Security::e(number_format((float)$t[$k]['pct'], 2)) . '%' : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="card">
    <div class="card-header"><h2 class="card-title">البنود اللي هتتغير (<?= Security::e(count($diff['by_code'])) ?>)</h2></div>
    <div class="card-body">
        <?php if ($diff['by_code'] === []): ?>
            <p class="form-hint">مفيش أي بند في المقايسة هيتغير.</p>
        <?php else: ?>
            <?php $renderCodes($diff['by_code']); ?>
        <?php endif; ?>
        <?php if (!empty($diff['regenerated'])): ?>
            <p class="form-hint"><?= Security::e((int)$diff['regenerated']) ?> كود هيتعاد توليده بنفس الكمية والسعر (من غير أي تغيير فعلي).</p>
        <?php endif; ?>
    </div>
</section>

<?php foreach ($labAlerts as $labAlert): ?>
<div class="alert alert-info" role="status" data-preview-lab>⚠ <?= Security::e($labAlert) ?></div>
<?php endforeach; ?>

<?php
$tr = $diff['trench'];
$hasOther = $tr['changed_any'] || $diff['counts'] !== [] || $diff['answers'] !== [] || $diff['header'] !== [] || $diff['other'] !== [] || ($diff['boxes'] ?? []) !== [] || $previewNotes !== [] || $previewChoice !== '';
?>
<?php if ($hasOther): ?>
<section class="card">
    <div class="card-header"><h2 class="card-title">تغييرات تانية</h2></div>
    <div class="card-body">
        <?php if ($tr['changed_any']): ?>
            <p><strong>صفوف الحفر:</strong> <?= Security::e((int)$tr['added']) ?> هتتضاف، <?= Security::e((int)$tr['removed']) ?> هتتأرشف، <?= Security::e((int)$tr['changed']) ?> هتتعدل.</p>
            <?php if ($tr['by_layer'] !== []): ?>
                <ul>
                    <?php foreach ($tr['by_layer'] as $layer => $v): ?>
                        <li><?= Security::e($layer !== '' ? $layer : 'بدون طبقة') ?>: <?= Security::e((int)$v['before']['count']) ?> صف / <?= Security::e($fmtQ((float)$v['before']['length'])) ?> م ← <strong><?= Security::e((int)$v['after']['count']) ?> صف / <?= Security::e($fmtQ((float)$v['after']['length'])) ?> م</strong></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($previewChoice !== ''): ?>
            <p data-preview-choice><strong>محتاج اختيارك:</strong> <?= Security::e($previewChoice) ?></p>
        <?php endif; ?>
        <?php if ($previewNotes !== []): ?>
            <p data-preview-kept><strong>صفوف ما اتغيرتش:</strong></p>
            <ul data-preview-kept-list>
                <?php foreach ($previewNotes as $note): ?>
                    <li><?= Security::e($note) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($diff['counts'] !== []): ?>
            <p><strong>أعداد الكروكي:</strong>
                <?php foreach ($diff['counts'] as $f => $v): ?>
                    <span class="badge badge-neutral" dir="ltr"><?= Security::e($f) ?>: <?= Security::e((string)($v['before'] ?? '—')) ?> → <?= Security::e((string)($v['after'] ?? '—')) ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>
        <?php if ($diff['answers'] !== []): ?>
            <p><strong>إجابات أسئلة الموقع:</strong>
                <?php foreach ($diff['answers'] as $k => $v): ?>
                    <span class="badge badge-neutral"><?= Security::e($k) ?>: <?= Security::e($v['before'] === null ? '—' : $v['before']['answer'] . ' × ' . $fmtQ((float)$v['before']['quantity'])) ?> ← <?= Security::e($v['after'] === null ? '—' : $v['after']['answer'] . ' × ' . $fmtQ((float)$v['after']['quantity'])) ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>
        <?php if ($diff['header'] !== []): ?>
            <p><strong>بيانات الأمر:</strong>
                <?php foreach ($diff['header'] as $f => $v): ?>
                    <span class="badge badge-neutral"><?= Security::e($headerLabels[$f] ?? $f) ?>: <?= Security::e((string)($v['before'] ?? '—')) ?> ← <?= Security::e((string)($v['after'] ?? '—')) ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>
        <?php if (($diff['boxes'] ?? []) !== []): ?>
            <p><strong>مربعات اللحام:</strong>
                <span class="badge badge-neutral">اتغيرت — العدد <?= Security::e((int)$diff['boxes']['before']) ?> ← <?= Security::e((int)$diff['boxes']['after']) ?></span>
            </p>
        <?php endif; ?>
        <?php if ($diff['other'] !== []): ?>
            <p><strong>المدخلات:</strong>
                <?php foreach ($diff['other'] as $tb => $v): ?>
                    <span class="badge badge-neutral"><?= Security::e($otherLabels[$tb] ?? $tb) ?>: <?= Security::e((int)$v['before']) ?> ← <?= Security::e((int)$v['after']) ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if (is_array($projection)): ?>
<section class="card" id="change-preview-projection">
    <div class="card-header"><h2 class="card-title">للعلم بس: لو ضغطت «احسب المقايسة» بعد كده</h2></div>
    <div class="card-body">
        <p class="form-hint">ده مش جزء من التأكيد ده (التأكيد بيغيّر صفوف الحفر بس)، لكنه اللي هيحصل للمقايسة لو اتحسبت بعد النقل:
            المقاول <?= Security::e($fmt((float)$projection['totals']['contractor_total']['before'])) ?> ← <strong><?= Security::e($fmt((float)$projection['totals']['contractor_total']['after'])) ?></strong>
            (<span dir="ltr"><?= Security::e($sign((float)$projection['totals']['contractor_total']['delta'])) ?></span><?= $projection['totals']['contractor_total']['pct'] !== null ? '، ' . Security::e(number_format((float)$projection['totals']['contractor_total']['pct'], 1)) . '%' : '' ?>).</p>
        <?php if (!empty($projection['big'])): ?>
            <div class="alert alert-error" role="alert">تغيير كبير متوقع في المقايسة بعد الحساب.</div>
        <?php endif; ?>
        <?php if ($projection['by_code'] !== []): ?>
            <?php $renderCodes($projection['by_code']); ?>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($noop && ($whyEmpty ?? []) !== []): ?>
<section class="card" id="change-preview-why-empty" data-why-empty>
    <div class="card-header"><h2 class="card-title">ليه مفيش بنود</h2></div>
    <div class="card-body">
        <p class="form-hint">بيان الأعمال لسه فاضي، والتجهيز ما طلّعش ولا بند. ده اللي ناقص:</p>
        <ul>
            <?php foreach ($whyEmpty as $we): ?>
                <li><?= Security::e((string)$we['text']) ?>
                    — <a class="action-link" href="<?= Security::e(Helpers::url((string)$we['link'])) ?>"><?= Security::e((string)$we['link_label']) ?></a></li>
            <?php endforeach; ?>
        </ul>
        <?= Helpers::techDetails(['السبب' => array_map(static fn(array $we): string => (string)($we['tech'] ?? ''), $whyEmpty)]) ?>
    </div>
</section>
<?php endif; ?>

<section class="card">
    <div class="card-body">
        <?php if ($noop): ?>
            <div class="alert alert-info" role="status" id="change-preview-noop">مفيش أي بند هيتغير — مفيش حاجة تتنفذ.</div>
            <a class="btn btn-secondary" href="<?= Security::e(Helpers::url($back)) ?>">رجوع</a>
        <?php else: ?>
            <form method="post" action="<?= Security::e(Helpers::url($route)) ?>" id="change-preview-confirm">
                <?= Security::csrfField() ?>
                <input type="hidden" name="<?= Security::e(BoqChangeGuard::TOKEN_FIELD) ?>" value="<?= Security::e((string)$token) ?>">
                <?php if (!empty($diff['big'])): ?>
                    <label style="display:block; margin-bottom:0.5rem;"><input type="checkbox" name="<?= Security::e(BoqChangeGuard::ACK_BIG) ?>" value="1" required> راجعت الفرق الكبير في الإجمالي</label>
                <?php endif; ?>
                <?php if (!empty($diff['human'])): ?>
                    <label style="display:block; margin-bottom:0.5rem;"><input type="checkbox" name="<?= Security::e(BoqChangeGuard::ACK_HUMAN) ?>" value="1" required> راجعت السطور المتراجعة من إنسان اللي هتتغير</label>
                <?php endif; ?>
                <p class="form-hint">المعاينة صالحة <?= Security::e((int)(BoqChangeGuard::TTL / 60)) ?> دقيقة ولمرة واحدة. لو المقايسة اتغيرت قبل التأكيد، التنفيذ هيترفض ومش هيتغير حاجة.</p>
                <button type="submit" class="btn btn-primary">أكّد التنفيذ</button>
                <a class="btn btn-secondary" href="<?= Security::e(Helpers::url($back)) ?>">إلغاء</a>
            </form>
        <?php endif; ?>
    </div>
</section>
