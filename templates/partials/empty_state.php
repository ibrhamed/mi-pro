<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/** @var string $emptyTitle */
/** @var string $emptyDesc */
/** @var string|null $emptyCtaLabel */
/** @var string|null $emptyCtaUrl */
/** @var string|null $emptyIcon */

$emptyIcon = $emptyIcon ?? 'boq';
?>
<div class="empty-state" style="text-align:center; padding:2rem 1.25rem;">
    <div style="margin-bottom:0.55rem;"><?= Helpers::icon($emptyIcon) ?></div>
    <h3 style="margin:0 0 0.35rem;"><?= Security::e($emptyTitle) ?></h3>
    <?php if (!empty($emptyDesc)): ?>
        <p class="form-hint" style="margin:0 0 0.9rem;"><?= Security::e($emptyDesc) ?></p>
    <?php endif; ?>
    <?php if (!empty($emptyCtaLabel) && !empty($emptyCtaUrl)): ?>
        <a class="btn btn-primary btn-sm" href="<?= Security::e($emptyCtaUrl) ?>"><?= Security::e($emptyCtaLabel) ?></a>
    <?php endif; ?>
</div>
