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
    <link rel="icon" type="image/svg+xml" href="<?= Security::e(Helpers::asset('svg/app-icon.svg')) ?>">
    <script>
        (function () {
            var saved = localStorage.getItem('mipro_theme');
            if (saved === 'dark') document.documentElement.setAttribute('data-theme', 'dark');
        })();
    </script>
    <link rel="stylesheet" href="<?= Security::e(Helpers::asset('css/app.css') . '?v=' . (int)@filemtime(dirname(__DIR__) . '/public/assets/css/app.css')) ?>">
<?php require __DIR__ . '/partials/os_hook.php'; // optional OS look (?ui=os); emits nothing in the classic look ?>
</head>
<body>
    <?= Helpers::envBanner() ?>
    <div class="shell">
        <?php if ($currentUser !== null): ?>
            <header class="mobile-topbar">
                <a class="side-brand" href="<?= Security::e(Helpers::url('/')) ?>" style="padding:0; border:none; margin:0;">
                    <span class="brand-mark brand-mark--svg">
                        <img src="<?= Security::e(Helpers::asset('svg/logo-mark.svg')) ?>" alt="MI PRO" width="28" height="28">
                    </span>
                    <span class="brand-title"><?= Security::e(Helpers::appName()) ?></span>
                </a>
                <button type="button" class="btn btn-secondary btn-sm" onclick="document.getElementById('mipro-sidebar').classList.toggle('is-open')">القائمة</button>
            </header>

            <aside id="mipro-sidebar" class="sidebar" aria-label="القائمة الجانبية">
                <a class="side-brand" href="<?= Security::e(Helpers::url('/')) ?>">
                    <span class="brand-mark brand-mark--svg">
                        <img src="<?= Security::e(Helpers::asset('svg/logo-mark.svg')) ?>" alt="MI PRO" width="28" height="28">
                    </span>
                    <span>
                        <span class="brand-title"><?= Security::e(Helpers::appName()) ?></span>
                        <span class="brand-subtitle">مقايسات العقد الموحد</span>
                    </span>
                </a>

                <nav class="side-nav" aria-label="التنقل الرئيسي">
                    <a class="side-link <?= $activeNav === 'today' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/today')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('dash') ?><span>عملي اليوم</span></span>
                        <?php if ($reviewBadgeCount > 0): ?>
                            <span class="side-badge num" title="تحتاج قرارك"><?= Security::e($reviewBadgeCount) ?></span>
                        <?php endif; ?>
                    </a>

                    <a class="side-link <?= $activeNav === 'radar' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/radar')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('scan') ?><span>الرادار</span></span>
                    </a>

                    <a class="side-link <?= $activeNav === 'orders' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/orders')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('boq') ?><span>أوامر العمل</span></span>
                    </a>

                    <a class="side-link <?= $activeNav === 'intake' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/orders?intake=1')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('intake') ?><span>استقبال الملفات</span></span>
                    </a>

                    <a class="side-link <?= $activeNav === 'dashboard' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/dashboard')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('gauge') ?><span>التحصيل والمدفوعات</span></span>
                    </a>

                    <div class="side-section-label">المكتبة والقواعد</div>
                    <a class="side-link <?= $activeNav === 'catalog' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/catalog')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('compare') ?><span>كتالوج العقد</span></span>
                    </a>

                    <a class="side-link <?= $activeNav === 'material_links' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/material-links')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('rules') ?><span>ربط المواد بالبنود</span></span>
                    </a>

                    <a class="side-link <?= $activeNav === 'sap' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/sap')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('reel') ?><span>صرفيات SAP</span></span>
                    </a>

                    <?php if (\MiPro\Auth::can('rules.manage')): ?>
                        <a class="side-link <?= $activeNav === 'rules' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/admin/rules')) ?>">
                            <span class="side-link-label"><?= Helpers::icon('rules') ?><span>سجل القواعد الموحد</span></span>
                        </a>
                    <?php endif; ?>

                    <a class="side-link <?= $activeNav === 'help' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/help')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('audit') ?><span>طريقة العمل</span></span>
                    </a>

                    <?php if (\MiPro\Auth::can('admin.users')): ?>
                        <div class="side-section-label">الإدارة</div>
                        <a class="side-link <?= $activeNav === 'users' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/admin/users')) ?>">
                            <span class="side-link-label"><?= Helpers::icon('approve') ?><span>المستخدمون والصلاحيات</span></span>
                        </a>
                        <a class="side-link <?= $activeNav === 'backup' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/admin/backup')) ?>">
                            <span class="side-link-label"><?= Helpers::icon('export') ?><span>النسخ والاستعادة</span></span>
                        </a>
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
                    <?php // owner 2026-12-10 (§6 «no noise»): a success note (welcome, «اتحفظ») fades after 3 s; errors stay ?>
                    <div class="alert <?= $alertClass ?><?= $flash['type'] === 'success' ? ' alert-autohide' : '' ?>" role="alert">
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
        // B7: numeric / date fields keep Western digits (0-9) while typing on an Arabic keyboard (the server normalizes too).
        (function () {
            var map = {'٠':'0','١':'1','٢':'2','٣':'3','٤':'4','٥':'5','٦':'6','٧':'7','٨':'8','٩':'9','۰':'0','۱':'1','۲':'2','۳':'3','۴':'4','۵':'5','۶':'6','۷':'7','۸':'8','۹':'9','٫':'.','٬':','};
            document.addEventListener('input', function (ev) {
                var el = ev.target;
                if (!el || el.tagName !== 'INPUT' || ['decimal', 'numeric'].indexOf(el.getAttribute('inputmode')) < 0) return;
                var v = el.value.replace(/[٠-٩۰-۹٫٬]/g, function (c) { return map[c]; });
                if (v !== el.value) el.value = v;
            });
        })();
    </script>
    <script src="<?= Security::e(Helpers::asset('js/app-shell.js') . '?v=' . (int)@filemtime(dirname(__DIR__) . '/public/assets/js/app-shell.js')) ?>" defer></script>
</body>
</html>
