<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\Helpers;
use MiPro\Security;

/**
 * «الإعدادات» (owner §6.2, 2026-12-10): /account/password, /admin/users and /admin/backup as tabs of one section. Each page keeps
 * its URL; the admin tabs show only with admin.users (same check as the routes). Reads $settingsTab (account|users|backup).
 */
$settingsTab = $settingsTab ?? 'account';
$settingsTabs = ['account' => ['/account/password', 'حسابي وكلمة المرور']];
if (Auth::can('admin.users')) {
    $settingsTabs['users'] = ['/admin/users', 'المستخدمون والصلاحيات'];
    $settingsTabs['backup'] = ['/admin/backup', 'النسخ والاستعادة'];
}
?>
<nav class="tabs-nav section-tabs" aria-label="الإعدادات">
    <?php foreach ($settingsTabs as $stKey => [$stHref, $stLabel]): ?>
        <a class="tab-link<?= $settingsTab === $stKey ? ' is-active' : '' ?>" href="<?= Security::e(Helpers::url($stHref)) ?>"<?= $settingsTab === $stKey ? ' aria-current="page"' : '' ?>><?= Security::e($stLabel) ?></a>
    <?php endforeach; ?>
</nav>
