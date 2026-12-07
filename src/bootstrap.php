<?php
declare(strict_types=1);

/**
 * MI PRO Unified Class Autoloader & Env Loader (PSR-4 style for MiPro\* under src/).
 */
$miProRoot = dirname(__DIR__);
require_once __DIR__ . '/Env.php';
\MiPro\Env::load($miProRoot);

// One clock for the web AND the command line (migrations, tests, scripts): the configured app timezone, else
// Asia/Riyadh — never php.ini's default (UTC), or day-based rules (D-14 days since delivery) differ between CLI and web.
$miProConfigFile = is_file($miProRoot . '/config/config.php') ? $miProRoot . '/config/config.php' : $miProRoot . '/config/config.example.php';
$miProConfig = is_file($miProConfigFile) ? require $miProConfigFile : [];
date_default_timezone_set((string)($miProConfig['app']['timezone'] ?? 'Asia/Riyadh'));
unset($miProConfigFile, $miProConfig);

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
