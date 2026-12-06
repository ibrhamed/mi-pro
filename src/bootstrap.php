<?php
declare(strict_types=1);

/**
 * MI PRO Unified Class Autoloader & Env Loader (PSR-4 style for MiPro\* under src/).
 */
$miProRoot = dirname(__DIR__);
require_once __DIR__ . '/Env.php';
\MiPro\Env::load($miProRoot);

spl_autoload_register(static function (string $class): void {
    $prefix = 'MiPro\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $rel = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
    $file = __DIR__ . DIRECTORY_SEPARATOR . $rel . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
