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

                <?php
                // the app shell (owner design 2026-12-10): 8 items, every page that existed keeps a link — the older pages sit
                // under the nearest item as a sub-link (spec §5); nothing is hidden. The «معالج إعداد المقايسة» item opens the
                // order on screen, else the orders list.
                $navOrderId = isset($shellOrderId) ? (int)$shellOrderId : 0; // set by orders/show.php only (the /orders list loops over $order)
                $navSub = static fn(string $key, string $href, string $label, string $active): string =>
                    '<a class="side-sub' . ($active === $key ? ' is-active' : '') . '" href="' . Security::e(Helpers::url($href)) . '">' . Security::e($label) . '</a>';
                $navOnOrder = $navOrderId > 0 && $activeNav === 'orders';
                ?>
                <nav class="side-nav" aria-label="التنقل الرئيسي">
                    <a class="side-link <?= $activeNav === 'today' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/today')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('dash') ?><span>عملي اليوم</span></span>
                        <?php if ($reviewBadgeCount > 0): ?>
                            <span class="side-badge num" title="تحتاج قرارك"><?= Security::e($reviewBadgeCount) ?></span>
                        <?php endif; ?>
                    </a>
                    <?= $navSub('radar', '/radar', 'الرادار', $activeNav) ?>

                    <a class="side-link <?= $activeNav === 'orders' && !$navOnOrder ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/orders')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('boq') ?><span>سجل الأوامر</span></span>
                    </a>
                    <?= $navSub('intake', '/orders?intake=1', 'استقبال الملفات', $activeNav) ?>

                    <a class="side-link <?= $navOnOrder ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url($navOrderId > 0 ? '/orders/' . $navOrderId : '/orders')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('approve') ?><span>معالج إعداد المقايسة</span></span>
                    </a>

                    <a class="side-link <?= $activeNav === 'dashboard' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/dashboard')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('gauge') ?><span>ما بعد «مرفق» والتحصيل</span></span>
                    </a>
                    <?= $navSub('daily_brief', '/reports/daily-brief', 'الموجز اليومي', $activeNav) ?>

                    <a class="side-link <?= $activeNav === 'catalog' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/catalog')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('compare') ?><span>العقود والأسعار والتحويل</span></span>
                    </a>
                    <?= $navSub('contracts', '/contracts', 'الكتالوج الهندسي الشامل', $activeNav) ?>
                    <?= $navSub('material_links', '/material-links', 'ربط المواد بالبنود', $activeNav) ?>
                    <?= $navSub('warehouse', '/warehouse', 'موازنة المستودع', $activeNav) ?>
                    <?= $navSub('sap', '/sap', 'صرفيات SAP', $activeNav) ?>

                    <?php if (\MiPro\Auth::can('rules.manage')): ?>
                        <a class="side-link <?= $activeNav === 'rules' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/admin/rules')) ?>" title="سجل القواعد الموحد">
                            <span class="side-link-label"><?= Helpers::icon('rules') ?><span>الذكاء الاصطناعي والتدقيق</span></span>
                        </a>
                        <?php /* review LOW 13: no child «سجل القواعد الموحد» — it was the same /admin/rules as its section */ ?>
                    <?php endif; ?>

                    <a class="side-link <?= $activeNav === 'help' ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/help')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('audit') ?><span>مكتبة الأدلة</span></span>
                    </a>

                    <a class="side-link <?= in_array($activeNav, ['account', 'users', 'backup'], true) ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url('/account/password')) ?>">
                        <span class="side-link-label"><?= Helpers::icon('scan') ?><span>الإعدادات</span></span>
                    </a>
                    <?php if (\MiPro\Auth::can('admin.users')): ?>
                        <?= $navSub('users', '/admin/users', 'المستخدمون والصلاحيات', $activeNav) ?>
                        <?= $navSub('backup', '/admin/backup', 'النسخ والاستعادة', $activeNav) ?>
                    <?php endif; ?>
                </nav>

                <div class="side-footer">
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
            <?php if ($currentUser !== null): ?>
                <?php
                // sticky top bar: where am I + the quick order switcher (the existing /orders?q= search) + light / dark
                $shellCrumbs = isset($shellCrumbs) && is_array($shellCrumbs) ? $shellCrumbs : [];
                ?>
                <header class="topbar no-print">
                    <button type="button" class="topbar-menu" aria-controls="mipro-sidebar" aria-label="القائمة" onclick="document.getElementById('mipro-sidebar').classList.toggle('is-open')">☰</button>
                    <nav class="topbar-crumbs" aria-label="مسار التنقل">
                        <?php foreach ($shellCrumbs as $ci => $crumb): ?>
                            <?php if ($ci > 0): ?><span class="crumb-sep" aria-hidden="true">/</span><?php endif; ?>
                            <?php if (!empty($crumb[1])): ?><a href="<?= Security::e(Helpers::url((string)$crumb[1])) ?>"><?= Security::e((string)$crumb[0]) ?></a><?php else: ?><span><?= Security::e((string)$crumb[0]) ?></span><?php endif; ?>
                        <?php endforeach; ?>
                        <?php if ($shellCrumbs === []): ?><span class="topbar-title"><?= Security::e($pageTitle) ?></span><?php endif; ?>
                    </nav>
                    <form class="topbar-search" method="get" action="<?= Security::e(Helpers::url('/orders')) ?>" role="search">
                        <input class="input" type="search" name="q" placeholder="انتقل لأمر… (رقم الأمر أو الحي)" aria-label="انتقل لأمر عمل" dir="auto">
                    </form>
                    <button type="button" class="theme-btn" id="theme-toggle-btn" title="الوضع الفاتح / الداكن">
                        <span aria-hidden="true">◐</span>
                        <span id="theme-toggle-label">فاتح</span>
                    </button>
                </header>
            <?php endif; ?>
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
                        <?= Security::e(Helpers::userText($flash['message'])) ?><?php // batch 28b: codes for the owner only ?>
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
