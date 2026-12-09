<?php
declare(strict_types=1);

/**
 * tests/run_tests.ps1 step wrapper for scripts/recalc_all.php (batch 10): the runner runs every pending step first with
 * --dry-run, then bare (= apply), then bare again (the re-run must change nothing). recalc_all.php needs an explicit mode,
 * so this maps "bare" to --apply and passes --dry-run through. --apply without --confirm runs on a mipro_test* DB only
 * (recalc_all.php / ApplyGuard refuse anything else), so this wrapper can never write to the live DB.
 */
$args = array_slice($argv, 1);
$mode = in_array('--dry-run', $args, true) ? [] : ['--apply'];
$cmd = array_merge([PHP_BINARY, __DIR__ . '/recalc_all.php'], $mode, $args);
$proc = proc_open($cmd, [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
if ($proc === false) {
    exit(1);
}
$out = (string)stream_get_contents($pipes[1]);
fclose($pipes[1]);
echo $out;
$code = proc_close($proc);
// the runner's idempotency check reads an «APPLIED …: changed=N state=…» summary line (synced orders = the change counter)
if ($code === 0 && $mode !== [] && preg_match('/^RECALC APPLIED on DB=(\S+) .*?synced=(\d+) changed_orders=(\d+)/m', $out, $m)) {
    echo "APPLIED RECALC on DB={$m[1]}: changed={$m[3]} state=" . ((int)$m[2] === 0 ? 'already' : 'before') . "
";
}
exit($code);
