<?php
declare(strict_types=1);

/**
 * Test isolation guard: the test suites write work orders, BOQ rows, audit events and backups.
 * They must never run against the live database. Use tests/run_tests.ps1, which clones the live
 * DB into `mipro_test`, serves it on a separate port and exports the variables read here.
 */

const MIPRO_TEST_DB = 'mipro_test';

/**
 * Aborts unless the configured DB is the isolated test DB; returns the base URL of the test server.
 *
 * @param array{name:string} $dbConfig
 */
function mipro_test_guard(array $dbConfig): string
{
    if (($dbConfig['name'] ?? '') !== MIPRO_TEST_DB) {
        fwrite(STDERR, "ABORT: tests must run on the isolated '" . MIPRO_TEST_DB . "' database, not '"
            . ($dbConfig['name'] ?? '?') . "'. Run: powershell -File tests/run_tests.ps1\n");
        exit(2);
    }
    $baseUrl = getenv('MIPRO_TEST_BASE_URL');
    if ($baseUrl === false || $baseUrl === '' || str_contains($baseUrl, ':8085')) {
        fwrite(STDERR, "ABORT: MIPRO_TEST_BASE_URL must point to the test server (not the live :8085 server).\n");
        exit(2);
    }
    return rtrim($baseUrl, '/');
}
