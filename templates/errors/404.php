<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;
?>

<section class="card">
    <div class="empty-state">
        <h3>404 — الصفحة غير موجودة</h3>
        <p>الرابط المطلوب غير موجود أو تم نقل الصفحة.</p>
        <a class="btn btn-primary" href="<?= Security::e(Helpers::url('/orders')) ?>">العودة إلى سجل أوامر العمل</a>
    </div>
</section>
