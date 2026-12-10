<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/**
 * Phase 3: As-Built 75/25 Studio + Quick Form 155 / Certificate Export Strip
 * Place right below </section> of tabs in templates/orders/show.php
 * Emitted only in the OS look (os_flag.php): the classic page gets nothing from this file.
 */
if (!(require __DIR__ . '/../../partials/os_flag.php')) {
    return;
}
$osOrderId = (int)($orderId ?? ($order['id'] ?? 0));
$osPreviewUrl = (string)($previewDocUrl ?? '');
$osPreviewName = (string)($previewDocName ?? '');
?>
<div id="mipro-os-studio-panel" class="mipro-os-studio" style="display:none;">
    <div class="mipro-os-studio-pane">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
            <strong style="font-size:0.9rem; color:var(--os-accent);">معاينة المخطط / الكروكي المرجعي (75%)</strong>
            <?php if ($osPreviewUrl !== ''): ?>
                <a class="mipro-os-btn" href="<?= Security::e($osPreviewUrl) ?>" target="_blank" rel="noopener">فتح مستقل ↗</a>
            <?php endif; ?>
        </div>
        <?php if ($osPreviewUrl !== ''): ?>
            <iframe data-src="<?= Security::e($osPreviewUrl) ?>" title="<?= Security::e($osPreviewName) ?>" style="width:100%; height:420px; border:none; border-radius:10px; background:#fff;"></iframe>
        <?php else: ?>
            <div style="padding:36px; text-align:center; color:var(--os-muted); font-size:0.85rem;">
                لا يوجد ملف كروكي مرفق حالياً — ارفع الكروكي من تبويب «المصادر».
            </div>
        <?php endif; ?>
    </div>

    <div class="mipro-os-studio-pane" style="display:flex; flex-direction:column; justify-content:space-between; gap:12px;">
        <div>
            <strong style="font-size:0.9rem; color:var(--os-amber);">ملخص الحصر والمخرجات (25%)</strong>
            <div style="margin-top:10px; font-size:0.82rem; display:grid; gap:6px;">
                <div>بنود المقايسة: <strong class="num"><?= Security::e(count($boqItems ?? [])) ?></strong></div>
                <div>صفوف الحفر (RN-061): <strong class="num"><?= Security::e(count($trenchRows ?? [])) ?></strong></div>
                <div>مواد المخطط (UDS): <strong class="num"><?= Security::e(count($materials ?? [])) ?></strong></div>
            </div>
        </div>

        <div style="display:grid; gap:8px;">
            <a class="mipro-os-btn mipro-os-btn--accent" href="<?= Security::e(Helpers::url('/orders/' . $osOrderId . '/export/form155')) ?>">تصدير Form 155</a>
            <a class="mipro-os-btn" href="<?= Security::e(Helpers::url('/orders/' . $osOrderId . '/export/certificate')) ?>">تصدير شهادة المقايسة</a>
            <a class="mipro-os-btn mipro-os-btn--amber" data-issued-aware href="<?= Security::e(Helpers::url('/orders/' . $osOrderId . '/export/print')) ?>" target="_blank" rel="noopener">معاينة الطباعة الشاملة</a>
        </div>
    </div>
</div>
