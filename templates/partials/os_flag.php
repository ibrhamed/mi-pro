<?php
declare(strict_types=1);

/**
 * The one test of the optional OS look (?ui=os), used by os_hook.php and the order partials:
 * `$osOn = require __DIR__ . '/os_flag.php';` (path relative to the caller). It sets no variable in the caller's scope.
 * On: ?ui=os, or the cookie mipro_ui=os (set only by the OS top bar's toggle button, mi-pro-os.js) unless ?ui=classic.
 * Both values are compared exactly and never printed. Off = the server emits nothing of the OS look
 * (the classic page stays byte-identical to the page without this feature).
 */
if (($_GET['ui'] ?? null) === 'os') {
    return true;
}
if (($_GET['ui'] ?? null) === 'classic') {
    return false;
}
return ($_COOKIE['mipro_ui'] ?? null) === 'os';
