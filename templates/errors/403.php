<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/** @var string $permission */
/** @var string $roleLabel */
?>

<section class="card">
    <div class="empty-state">
        <h3>403 — صلاحية غير كافية</h3>
        <p>
            دورك الحالي (<strong><?= Security::e($roleLabel) ?></strong>) لا يملك صلاحية تنفيذ هذا الإجراء
            (<span class="code"><?= Security::e($permission) ?></span>).
        </p>
        <a class="btn btn-primary" href="<?= Security::e(Helpers::url('/orders')) ?>">العودة إلى أوامر العمل</a>
    </div>
</section>
