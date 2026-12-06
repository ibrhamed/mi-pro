<?php
declare(strict_types=1);

namespace MiPro;

/**
 * Web error-display policy (FIX_PLAN P1-7).
 * Production (default): errors are never printed into pages; everything is logged to storage/logs/php_errors.log.
 * Development (MIPRO_ENV=development|local|dev|test in the environment or .env): errors are shown and logged.
 */
final class ErrorHandling
{
    public static function isDevelopment(): bool
    {
        $env = strtolower(trim((string)(getenv('MIPRO_ENV') ?: 'production')));
        return in_array($env, ['development', 'dev', 'local', 'test', 'testing'], true);
    }

    public static function configure(string $rootDir): void
    {
        $logDir = rtrim($rootDir, '\\/') . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        error_reporting(E_ALL);
        ini_set('log_errors', '1');
        ini_set('error_log', $logDir . DIRECTORY_SEPARATOR . 'php_errors.log');
        $dev = self::isDevelopment();
        ini_set('display_errors', $dev ? '1' : '0');
        ini_set('display_startup_errors', $dev ? '1' : '0');
    }
}
