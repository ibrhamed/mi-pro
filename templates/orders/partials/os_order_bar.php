<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\Helpers;
use MiPro\Security;

/**
 * Phase 2: Smart Guard Bar & 4-Tab Consolidation Wrapper
 * Place right above <section class="card"> in templates/orders/show.php
 * Shows the same contractor / consultant totals as the order's stat cards (contractor − consultant is not a
 * discrepancy: the consultant price is a contract percentage of the contractor's).
 */
if (!(require __DIR__ . '/../../partials/os_flag.php')) {
    return; // classic look: nothing from this file
}
$osContractor = (float)($contractorTotal ?? 0);
$osConsultant = (float)($consultantTotal ?? 0);
$osScore = (int)($readinessScore ?? 0);
$osBlockers = (int)($approveBlockers ?? 0);
$osOrderId = (int)($orderId ?? ($order['id'] ?? 0));
// the guided-review dialog exists only on the same condition as in show.php
$osCanReview = empty($isLocked) && !empty($unverifiedBoqItems) && Auth::can('orders.verify');
?>
<div class="mipro-os-guard-bar" style="display:none;">
    <div style="display:flex; flex-wrap:wrap; align-items:center; gap:12px; font-size:0.86rem;">
        <span>الجاهزية: <strong class="num" style="color:var(--os-accent);"><?= Security::e($osScore) ?>%</strong></span>
        <span>المقاول: <strong class="num" style="color:var(--os-amber);"><?= Security::e(number_format($osContractor, 2)) ?> ر.س</strong></span>
        <span>الاستشاري: <strong class="num" style="color:var(--os-amber);"><?= Security::e(number_format($osConsultant, 2)) ?> ر.س</strong></span>
        <span>معوقات الاعتماد: <strong class="num" style="color:var(--os-rose);"><?= Security::e($osBlockers) ?></strong></span>
    </div>
    <div style="display:flex; flex-wrap:wrap; gap:8px;">
        <?php if ($osCanReview && ($activeTab ?? '') === 'review'): ?>
            <button type="button" class="mipro-os-btn mipro-os-btn--accent" onclick="var b=document.getElementById('open-guided-review'); if(b) b.click();">
                ⚡ مراجعة سريعة (<?= Security::e(count($unverifiedBoqItems)) ?>)
            </button>
        <?php elseif ($osCanReview): ?>
            <a class="mipro-os-btn mipro-os-btn--accent" href="<?= Security::e(Helpers::url('/orders/' . $osOrderId) . '?tab=review') ?>">
                ⚡ مراجعة سريعة (<?= Security::e(count($unverifiedBoqItems)) ?>)
            </a>
        <?php endif; ?>
        <button type="button" id="mipro-os-toggle-studio" class="mipro-os-btn mipro-os-btn--amber">
            استوديو 75/25 &amp; Form 155
        </button>
    </div>
</div>

<div class="mipro-os-4tabs" style="display:none;">
    <button type="button" class="mipro-os-4tab" data-group="exceptions">
        <div style="font-weight:800; font-size:0.88rem;">1. الاستثناءات</div>
        <div style="font-size:0.75rem; color:var(--os-muted);">المراجعة والفروقات</div>
    </button>
    <button type="button" class="mipro-os-4tab" data-group="transaction">
        <div style="font-weight:800; font-size:0.88rem;">2. المعاملة</div>
        <div style="font-size:0.75rem; color:var(--os-muted);">المقايسة، الحفريات، المواد</div>
    </button>
    <button type="button" class="mipro-os-4tab" data-group="sources">
        <div style="font-weight:800; font-size:0.88rem;">3. المصادر</div>
        <div style="font-size:0.75rem; color:var(--os-muted);">المستندات والكروكيات</div>
    </button>
    <button type="button" class="mipro-os-4tab" data-group="bundle">
        <div style="font-weight:800; font-size:0.88rem;">4. الحزمة</div>
        <div style="font-size:0.75rem; color:var(--os-muted);">الشهادة، Form 155، السجل</div>
    </button>
</div>
