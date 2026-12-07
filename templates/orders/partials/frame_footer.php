<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\Helpers;
use MiPro\Security;

/** @var int $orderId */
/** @var array<string, mixed> $order */
/** @var bool $isLocked */
/** @var int $approveBlockers */
/** @var array<string, mixed> $rn061Markers */
/** @var bool $rn061PrintMode */

$rn061PrintMode = $rn061PrintMode ?? false;
$brandDir = dirname(__DIR__, 3) . '/public/assets/brand';
$stampUrl = is_file($brandDir . '/alsahly-stamp.png') ? Helpers::asset('brand/alsahly-stamp.png')
    : (is_file($brandDir . '/alsahly-stamp.svg') ? Helpers::asset('brand/alsahly-stamp.svg') : '');
$consultantName = trim((string)($order['consultant_name'] ?? '')) ?: '—';
$canApproveNow = !$isLocked && $approveBlockers === 0 && empty($rn061Markers['has_red']) && empty($rn061Markers['has_amber']);
?>
    <!-- Official Footer (Alsahly Stamp + Consultant Name/Signature + Consultant Stamp + SEC Representative M7) -->
    <table class="rn061-footer-grid">
        <thead>
            <tr>
                <th style="width:28%;">ختم المقاول (مؤسسة السهلي للمقاولات)</th>
                <th style="width:24%;">اسم الاستشاري وتوقيعه</th>
                <th style="width:24%;">ختم الاستشاري</th>
                <th style="width:24%;">اعتماد الشركة السعودية للكهرباء (SEC)</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td class="rn061-stamp-cell">
                    <?php if ($stampUrl !== ''): ?>
                        <img src="<?= Security::e($stampUrl) ?>" alt="ختم مؤسسة السهلي للمقاولات" style="max-height:72px;">
                    <?php else: ?>
                        <div class="rn061-stamp-placeholder">ختم<br>مؤسسة السهلي للمقاولات</div>
                    <?php endif; ?>
                </td>
                <td class="rn061-stamp-cell"><strong><?= Security::e($consultantName) ?></strong></td>
                <td class="rn061-stamp-cell"><span class="form-hint">—</span></td>
                <td class="rn061-stamp-cell"><span class="form-hint">—</span></td>
            </tr>
        </tbody>
    </table>
</div>

<?php if (!$rn061PrintMode): ?>
<!-- RN-061 §6 Approval & Official Output Bar (H2: routes to /orders/{id}/status with to_status=approved) -->
<div class="rn061-action-bar no-print">
    <div style="display:flex; gap:0.5rem; flex-wrap:wrap; align-items:center;">
        <?php if ($isLocked): ?>
            <span class="badge badge-approved">معتمد ومقفل (v<?= Security::e((string)($order['version_no'] ?? 1)) ?>) — النسخة المجمدة هي المخرج الرسمي</span>
        <?php elseif (Auth::can('orders.approve')): ?>
            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/status')) ?>" style="margin:0;">
                <?= Security::csrfField() ?>
                <input type="hidden" name="to_status" value="approved">
                <button type="submit" class="btn btn-primary" <?= $canApproveNow ? '' : 'disabled' ?>
                        title="<?= $canApproveNow ? 'اعتماد وتجميد نسخة الفريمات الخمسة' : 'مقفل لوجود موانع أو قرارات مفتوحة (RN-061 §6)' ?>">
                    ✓ اعتمد
                </button>
            </form>
            <?php if (!$canApproveNow): ?>
                <span class="form-hint">
                    زر «اعتمد» مقفل: موانع/بنود غير مؤكدة (<?= Security::e((string)$approveBlockers) ?>)
                    <?= !empty($rn061Markers['has_red']) ? ' · علامة حمراء مانعة' : '' ?>
                    <?= !empty($rn061Markers['has_amber']) ? ' · قرار عنبري مفتوح' : '' ?>
                </span>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <div style="display:flex; gap:0.45rem; flex-wrap:wrap;">
        <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/print')) ?>" target="_blank">تصدير PDF (نفس الفريم)</a>
        <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/xlsx')) ?>">تصدير XLSX</a>
    </div>
</div>
<?php endif; ?>
