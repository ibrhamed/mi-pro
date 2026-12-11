<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/**
 * Phase 1: Feature Flag Hook (?ui=os / ?ui=classic)
 * Place before </head> in templates/layout.php
 * Owner design 2026-12-10 (one design system, spec §5 «consolidate, don't stack two systems»): the OS look's three
 * themes, top bar and palette are replaced by the app shell (layout.php + app.css + app-shell.js: official palette + dark
 * mode). ?ui=os / an old cookie now only marks <html data-ui="os"> and clears that cookie — no second stylesheet or script.
 * (was: ?ui=os shows the OS look for that page only.) The cookie mipro_ui=os (read by os_flag.php, which keeps it on for
 * every page) is set ONLY by the OS top bar's own toggle button on click (mi-pro-os.js), never by a link or by
 * ?ui=os itself (coordinator's condition). Default (no ?ui, no cookie): this file emits nothing at all.
 */
// no variable is left in layout.php's scope: the flag's result is used directly
?>
<?php if (require __DIR__ . '/os_flag.php'): ?>
    <script>
        document.documentElement.setAttribute('data-ui', 'os');
        document.documentElement.setAttribute('data-os-base', <?= json_encode(Helpers::url('/'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
        // clear on the app's base path AND on «/» (a cookie saved before a base-path change stays on «/» otherwise)
        ['/', <?= json_encode(Helpers::url('/'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>].forEach(function (p) { document.cookie = 'mipro_ui=; path=' + p + '; max-age=0; SameSite=Lax'; });
    </script>
<?php elseif (($_GET['ui'] ?? null) === 'classic'): ?>
    <script>
        // clear on the app's base path AND on «/» (a cookie saved before a base-path change stays on «/» otherwise)
        ['/', <?= json_encode(Helpers::url('/'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>].forEach(function (p) { document.cookie = 'mipro_ui=; path=' + p + '; max-age=0; SameSite=Lax'; });
    </script>
<?php endif; ?>
