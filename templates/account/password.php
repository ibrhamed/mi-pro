<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/** @var array{id:int,name:string,username:string,role:string,must_change_password?:bool} $currentUser */
/** @var bool $forced */
/** @var ?string $error */
?>
<?php if (!$forced) { $settingsTab = 'account'; require __DIR__ . '/../partials/settings_tabs.php'; } // «الإعدادات» tabs (not on the forced first-login change) ?>
<div class="card" style="max-width:520px;margin:2rem auto;">
  <div class="card-header">
    <div>
      <h1 class="card-title">تغيير كلمة المرور</h1>
      <p class="card-subtitle">
        <?= $forced ? 'يلزم تغيير كلمة المرور الافتراضية قبل متابعة استخدام النظام.' : 'حدّث كلمة مرور حسابك بكلمة مرور قوية (8 أحرف على الأقل).' ?>
      </p>
    </div>
  </div>
  <div class="card-body">
    <?php if (!empty($error)): ?>
      <div class="alert alert-danger" style="margin-bottom:1rem;"><?= Security::e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= Security::e(Helpers::url('/account/password')) ?>">
      <?= Security::csrfField() ?>
      <div class="form-group">
        <label class="form-label" for="new_password">كلمة المرور الجديدة</label>
        <input type="password" id="new_password" name="new_password" class="form-control" required minlength="8" autocomplete="new-password">
      </div>
      <div class="form-group">
        <label class="form-label" for="confirm_password">تأكيد كلمة المرور الجديدة</label>
        <input type="password" id="confirm_password" name="confirm_password" class="form-control" required minlength="8" autocomplete="new-password">
      </div>
      <div style="display:flex;gap:.5rem;margin-top:1rem;">
        <button type="submit" class="btn btn-primary">حفظ كلمة المرور الجديدة</button>
        <?php if (!$forced): ?>
          <a href="<?= Security::e(Helpers::url('/orders')) ?>" class="btn btn-secondary">رجوع</a>
        <?php endif; ?>
      </div>
    </form>
  </div>
</div>
