<?php
declare(strict_types=1);

use MiPro\Security;

/**
 * RN-061 §5: the frame markers bar (OrderFrameChecks::templateMarkers() banners). Under every frame title, and on the
 * empty BOQ tab too (review of batch 2: RN061-4 «جاهز للاعتماد وبنود المقايسة صفر» is exactly the empty-BOQ case).
 *
 * @var array<string, mixed> $rn061Markers
 */
?>
<?php if (!empty($rn061Markers['banners'])): ?>
    <div class="rn061-markers-bar">
        <?php foreach ($rn061Markers['banners'] as $mb): ?>
            <div class="rn061-marker-pill is-<?= Security::e($mb['tone']) ?>">
                <span class="code"><?= Security::e($mb['code']) ?></span>
                <span><?= Security::e($mb['text']) ?></span>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
