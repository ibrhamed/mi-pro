<?php
declare(strict_types=1);

// Test fixture: the clone's documents are read from the test attachments folder (MIPRO_UPLOADS_DIR), so copy the files
// its wo_documents rows point to out of storage/uploads. Copies only - the real folder is read, never written.
// Usage: php tests/PrepareTestUploads.php   (environment set by tests/run_tests.ps1)
require __DIR__ . '/TestEnv.php';

$root = dirname(__DIR__);
require_once $root . '/src/bootstrap.php';
$config = require $root . '/config/config.php';
mipro_test_guard($config['db']); // mipro_test only, and a target outside storage/uploads
$target = mipro_test_uploads_dir();
$source = $root . '/storage/uploads';
$pdo = \MiPro\Database::connect($config['db']);

$copied = $present = $missing = 0;
foreach ($pdo->query('SELECT work_order_id, stored_name FROM wo_documents') as $doc) {
    $rel = 'wo_' . (int)$doc['work_order_id'] . '/' . basename((string)$doc['stored_name']);
    $from = $source . '/' . $rel;
    $to = $target . '/' . $rel;
    if (!is_file($from)) {
        $missing++;
        continue;
    }
    if (is_file($to) && filesize($to) === filesize($from)) {
        $present++;
        continue;
    }
    if ((!is_dir(dirname($to)) && !mkdir(dirname($to), 0775, true)) || !copy($from, $to)) {
        fwrite(STDERR, "Could not copy {$rel} to the test attachments folder.\n");
        exit(1);
    }
    $copied++;
}
echo "Test attachments in {$target}: copied={$copied} present={$present} missing_in_source={$missing}\n";
