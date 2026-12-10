<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/**
 * Phase 1: Feature Flag Hook (?ui=os / ?ui=classic)
 * Place before </head> in templates/layout.php
 * ?ui=os shows the OS look for that page only. The cookie mipro_ui=os (read by os_flag.php, which keeps it on for
 * every page) is set ONLY by the OS top bar's own toggle button on click (mi-pro-os.js), never by a link or by
 * ?ui=os itself (coordinator's condition). Default (no ?ui, no cookie): this file emits nothing at all.
 */
// no variable is left in layout.php's scope: the flag's result is used directly
?>
<?php if (require __DIR__ . '/os_flag.php'): ?>
    <script>
        document.documentElement.setAttribute('data-ui', 'os');
        document.documentElement.setAttribute('data-os-base', <?= json_encode(Helpers::url('/'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
    </script>
    <link rel="stylesheet" href="<?= Security::e(Helpers::asset('css/mi-pro-os.css')) ?>">
    <script defer src="<?= Security::e(Helpers::asset('js/mi-pro-os.js')) ?>"></script>
<?php elseif (($_GET['ui'] ?? null) === 'classic'): ?>
    <script>
        document.cookie = 'mipro_ui=; path=' + <?= json_encode(Helpers::url('/'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> + '; max-age=0; SameSite=Lax';
    </script>
<?php endif; ?>
