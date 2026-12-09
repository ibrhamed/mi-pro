<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;
use MiPro\SmartSuggestionEngine;
use MiPro\TrenchCalcEngine;

/**
 * ق-ز (owner register 2026-12-09, ROADMAP أ2, MASTER_PROMPT «قاعدة البساطة»): the ONE build button «جهّز المقايسة»
 * (was «جهّز المقايسة» = auto-prepare from the attachments + «⚡ ابنِ المقايسة فوراً» = scenario). It always posts
 * /orders/{id}/auto-prepare: with attachments the BOQ is built from them; an order with no attachment carries the
 * scenario fields here and the route falls back to the scenario build (1.11 #8: scenario preselected from the type
 * dictionary, no guessed length / cables). The caller decides where it is shown, so only one copy is on the order.
 */

/** @var int $orderId */
/** @var array<string, mixed> $order */
/** @var array<int, array<string, mixed>> $documents */
/** @var array{scenario:string,status:string}|null $typeScenario */
/** @var bool $buildBoqWide  true = a full-width card (fields side by side), false = the review sidebar */

$buildBoqWide = $buildBoqWide ?? false;
// review M1: the scenario fields only when the route will take the scenario path (no attachment AND nothing entered)
$buildScenarioMode = $buildScenarioMode ?? ($documents === []);
?>
<form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/auto-prepare')) ?>" style="margin:0;" id="build-boq">
    <?= Security::csrfField() ?>
    <?php if ($buildScenarioMode): ?>
        <?php $scPick = (string)($typeScenario['scenario'] ?? ''); ?>
        <p class="form-hint" style="margin:0 0 0.45rem;">الأمر مالوش مرفقات: المقايسة هتتبني بالسيناريو — الحفريات والإعادات وتمديد الكابلات والوصلات والنهايات واختبارات VLF/PD والمختبر بسعر العقد المربوط.</p>
        <div class="<?= $buildBoqWide ? 'form-grid-4' : '' ?>">
            <div class="form-group">
                <label class="form-label">سيناريو أمر العمل<?= $scPick !== '' ? ' (من قاموس الأنواع)' : '' ?></label>
                <select class="select" name="scenario" required>
                    <option value="">— اختر السيناريو —</option>
                    <?php foreach (SmartSuggestionEngine::SCENARIO_PRESETS as $scKey => $scLabel): ?>
                        <option value="<?= Security::e($scKey) ?>" <?= $scPick === $scKey ? 'selected' : '' ?>><?= Security::e($scLabel) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="form-hint"><?= $scPick !== ''
                    ? 'المصدر: قاموس أنواع أوامر أولاب للنوع ' . Security::e((string)$order['wo_type']) . ' (' . Security::e(($typeScenario['status'] ?? '') === 'confirmed' ? 'معتمد' : 'مقترح — راجعه') . ')'
                    : 'لا يوجد سيناريو للنوع ' . Security::e((string)$order['wo_type']) . ' في القاموس — اختيار يدوي' ?></span>
            </div>
            <div class="form-group">
                <label class="form-label">طبقة الشارع</label>
                <select class="select" name="street_layer">
                    <?php foreach (TrenchCalcEngine::STREET_LAYERS as $sl): ?>
                        <option value="<?= Security::e($sl) ?>"><?= Security::e($sl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label">طول المسار (م) / عدد الكابلات</label>
                <div style="display:flex; gap:0.4rem;">
                    <input class="input" type="text" inputmode="decimal" name="length_m" value="" placeholder="الطول (م)" dir="ltr" required>
                    <input class="input" type="text" inputmode="decimal" name="cables" value="" placeholder="الكابلات" dir="ltr" style="max-width:85px;" required>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label">عرض الشارع المصان (إن وُجد)</label>
                <input class="input" type="text" inputmode="decimal" name="protected_width" value="" placeholder="2م" dir="ltr">
            </div>
        </div>
    <?php elseif ($documents === []): ?>
        <p class="form-hint" style="margin:0 0 0.45rem;">الأمر مالوش مرفقات: المقايسة هتتبني من اللي اتدخّل (صفوف الحفريات والمواد وأعداد المخطط).</p>
    <?php endif; ?>
    <button type="submit" class="btn btn-primary btn-block">جهّز المقايسة</button>
</form>
