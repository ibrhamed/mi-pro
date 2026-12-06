<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/** @var string $pageTitle */
/** @var string $content */
/** @var array<int, array{type:string,message:string}> $flashes */
/** @var array{id:int,name:string,username:string}|null $currentUser */
/** @var string $activeNav */
/** @var int $reviewBadgeCount */

$activeNav = $activeNav ?? 'orders';
$reviewBadgeCount = $reviewBadgeCount ?? 0;
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= Security::e($pageTitle) ?> — <?= Security::e(Helpers::appName()) ?></title>
    <script>
        (function () {
            var saved = localStorage.getItem('mipro_theme');
            if (saved === 'dark') document.documentElement.setAttribute('data-theme', 'dark');
        })();
    </script>
    <link rel="stylesheet" href="<?= Security::e(Helpers::asset('css/app.css')) ?>">
</head>
<body>
    <div class="shell">
        <?php if ($currentUser !== null): ?>
            <header class="mobile-topbar">
                <a class="side-brand" href="<?= Security::e(Helpers::url('/orders')) ?>" style="padding:0; border:none; margin:0;">
                    <span class="brand-mark">MI</span>
                    <span class="brand-title"><?= Security::e(Helpers::appName()) ?></span>
                </a>
                <button type="button" class="btn btn-secondary btn-sm" onclick="document.getElementById('mipro-sidebar').classList.toggle('is-open')">القائمة</button>
            </header>

            <aside id="mipro-sidebar" class="sidebar" aria-label="القائمة الجانبية">
                <a class="side-brand" href="<?= Security::e(Helpers::url('/orders')) ?>">
                    <span class="brand-mark">MI</span>
                    <span>
                        <span class="brand-title"><?= Security::e(Helpers::appName()) ?></span>
                        <span class="brand-subtitle">مقايسات العقد الموحد</span>
                    </span>
                </a>

                <nav class="side-nav" aria-label="التنقل الرئيسي">
                    <a class="side-link <?= $activeNav === 'dashboard' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/dashboard')) ?>">
                        <span>لوحة التحكم والمدفوعات</span>
                    </a>

                    <a class="side-link <?= $activeNav === 'orders' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/orders')) ?>">
                        <span>أوامر العمل</span>
                        <?php if ($reviewBadgeCount > 0): ?>
                            <span class="side-badge num" title="تحتاج مراجعة"><?= Security::e($reviewBadgeCount) ?></span>
                        <?php endif; ?>
                    </a>

                    <a class="side-link <?= $activeNav === 'sap' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/sap')) ?>">
                        <span>صرفيات SAP</span>
                    </a>

                    <a class="side-link <?= $activeNav === 'catalog' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/catalog')) ?>">
                        <span>كتالوج العقد</span>
                    </a>

                    <a class="side-link <?= $activeNav === 'help' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/help')) ?>">
                        <span>طريقة العمل</span>
                    </a>

                    <?php if (\MiPro\Auth::can('rules.manage') || \MiPro\Auth::can('admin.users')): ?>
                        <div style="margin:0.65rem 0.5rem 0.25rem; font-size:0.75rem; color:var(--faint); font-weight:700;">الحوكمة والإدارة</div>
                        <?php if (\MiPro\Auth::can('rules.manage')): ?>
                            <a class="side-link <?= $activeNav === 'rules' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/admin/rules')) ?>">
                                <span>سجل القواعد الموحد</span>
                            </a>
                        <?php endif; ?>
                        <?php if (\MiPro\Auth::can('admin.users')): ?>
                            <a class="side-link <?= $activeNav === 'users' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/admin/users')) ?>">
                                <span>الصلاحيات والمستخدمون</span>
                            </a>
                            <a class="side-link <?= $activeNav === 'backup' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/admin/backup')) ?>">
                                <span>النسخ والاستعادة</span>
                            </a>
                        <?php endif; ?>
                    <?php endif; ?>
                </nav>

                <div class="side-footer">
                    <button type="button" class="theme-btn" id="theme-toggle-btn">
                        <span>الوضع الليلي</span>
                        <span id="theme-toggle-label">فاتح</span>
                    </button>

                    <div class="user-chip">
                        <span class="user-avatar">MI</span>
                        <div class="user-meta">
                            <div class="user-name"><?= Security::e($currentUser['name']) ?></div>
                            <div class="user-handle"><?= Security::e(\MiPro\Auth::roleLabel((string)($currentUser['role'] ?? 'admin'))) ?></div>
                        </div>
                    </div>

                    <form class="logout-form" method="post" action="<?= Security::e(Helpers::url('/logout')) ?>">
                        <?= Security::csrfField() ?>
                        <button type="submit" class="btn-logout">خروج</button>
                    </form>
                </div>
            </aside>
        <?php endif; ?>

        <div class="main-area">
            <main class="container">
                <?php foreach ($flashes as $flash): ?>
                    <?php
                    $alertClass = match ($flash['type']) {
                        'success' => 'alert-success',
                        'error'   => 'alert-error',
                        default   => 'alert-info',
                    };
                    ?>
                    <div class="alert <?= $alertClass ?>" role="alert">
                        <?= Security::e($flash['message']) ?>
                    </div>
                <?php endforeach; ?>

                <?= $content ?>
            </main>
        </div>
    </div>

    <script>
        (function () {
            var btn = document.getElementById('theme-toggle-btn');
            var lbl = document.getElementById('theme-toggle-label');
            if (!btn || !lbl) return;
            function sync() {
                var dark = document.documentElement.getAttribute('data-theme') === 'dark';
                lbl.textContent = dark ? 'داكن' : 'فاتح';
            }
            sync();
            btn.addEventListener('click', function () {
                var dark = document.documentElement.getAttribute('data-theme') === 'dark';
                if (dark) {
                    document.documentElement.removeAttribute('data-theme');
                    localStorage.setItem('mipro_theme', 'light');
                } else {
                    document.documentElement.setAttribute('data-theme', 'dark');
                    localStorage.setItem('mipro_theme', 'dark');
                }
                sync();
            });
        })();
    </script>
</body>
</html>
