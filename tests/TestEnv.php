<?php
declare(strict_types=1);

/**
 * Test isolation guard: the test suites write work orders, BOQ rows, audit events and backups.
 * They must never run against the live database. Use tests/run_tests.ps1, which clones the live
 * DB into `mipro_test`, serves it on a separate port and exports the variables read here.
 */

const MIPRO_TEST_DB = 'mipro_test';
// Throw-away DB restored by tests/run_tests.ps1 from the byte-exact pre-apply dump of Phase 1 step 9, so the
// pre-apply dry-run checks (011 / 012) still run on the state they were written for. Dropped after those checks.
const MIPRO_PREAPPLY_DB = 'mipro_preapply';
// Throw-away DB restored by tests/run_tests.ps1 step 2e from the fixed live-state dump (its own schema, never
// apply_batch's mipro_preapply — batch 9 review LOW-8). Dropped after those checks.
const MIPRO_LIVESTATE_DB = 'mipro_livestate';

/**
 * Aborts unless the configured DB is the isolated test DB (or, when $allowPreapply, the pre-apply DB);
 * returns the base URL of the test server.
 *
 * @param array{name:string} $dbConfig
 */
function mipro_test_guard(array $dbConfig, bool $allowPreapply = false): string
{
    $name = (string)($dbConfig['name'] ?? '');
    if ($name !== MIPRO_TEST_DB && !($allowPreapply && $name === MIPRO_PREAPPLY_DB)) {
        fwrite(STDERR, "ABORT: tests must run on the isolated '" . MIPRO_TEST_DB . "' database"
            . ($allowPreapply ? " (or '" . MIPRO_PREAPPLY_DB . "')" : '') . ", not '"
            . ($name !== '' ? $name : '?') . "'. Run: powershell -File tests/run_tests.ps1\n");
        exit(2);
    }
    $baseUrl = getenv('MIPRO_TEST_BASE_URL');
    if ($baseUrl === false || $baseUrl === '' || str_contains($baseUrl, ':8085')) {
        fwrite(STDERR, "ABORT: MIPRO_TEST_BASE_URL must point to the test server (not the live :8085 server).\n");
        exit(2);
    }
    mipro_test_uploads_dir();
    return rtrim($baseUrl, '/');
}

/**
 * Aborts unless MIPRO_UPLOADS_DIR is set and lies outside the real attachments folder (storage/uploads), so a suite
 * can never write its files among the user's documents; returns it.
 */
function mipro_test_uploads_dir(): string
{
    $dir = rtrim(trim((string)getenv('MIPRO_UPLOADS_DIR')), '\\/');
    $norm = static fn(string $p): string => strtolower(rtrim(str_replace('\\', '/', realpath($p) ?: $p), '/')) . '/';
    if ($dir === '' || str_starts_with($norm($dir), $norm(dirname(__DIR__) . '/storage/uploads'))) {
        fwrite(STDERR, "ABORT: MIPRO_UPLOADS_DIR must point to a test folder outside storage/uploads. Run: powershell -File tests/run_tests.ps1\n");
        exit(2);
    }
    return $dir;
}
