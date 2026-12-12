<?php
declare(strict_types=1);

/**
 * MI PRO — tests\preflight.php (plan cycle-time item 5): it stops on a missing / changed required file, only warns on an
 * optional one, and says which file. No database is written; works from any checkout (--root = an empty temp folder).
 * Usage: php tests/team/q_preflight.php
 */

$repo = dirname(__DIR__, 2);
$php = 'C:\\laragon\\bin\\php\\php-8.3.37-Win32-vs16-x64\\php.exe';
$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mipro_q_preflight_' . getmypid();
mkdir($tmp . DIRECTORY_SEPARATOR . 'root', 0775, true);
$good = $tmp . DIRECTORY_SEPARATOR . 'good.txt';
file_put_contents($good, "abc\n");
$run = static function (array $extra) use ($repo, $php, $tmp): array {
    $json = $tmp . DIRECTORY_SEPARATOR . 'extra.json';
    file_put_contents($json, json_encode($extra, JSON_UNESCAPED_UNICODE));
    $out = [];
    $rc = -1;
    exec(escapeshellarg($php) . ' ' . escapeshellarg($repo . '/tests/preflight.php') . ' ' . escapeshellarg('--root=' . $tmp . DIRECTORY_SEPARATOR . 'root')
        . ' ' . escapeshellarg('--extra=' . $json) . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out)];
};

[$rc, $text] = $run([['path' => $good, 'sha' => hash('sha256', "abc\n"), 'why' => 'q-good']]);
$check($rc === 1 && str_contains($text, 'PREFLIGHT STOP'), 'P1: a checkout with no config / dumps stops the run (exit 1)');
$check(str_contains($text, 'root\\config\\config.php is not there'), 'P2: the missing config is named');
$check(!str_contains($text, 'q-good'), 'P3: a file that is there with its recorded SHA-256 is silent');

[$rc, $text] = $run([['path' => $good, 'sha' => str_repeat('0', 64), 'why' => 'q-changed']]);
$check(preg_match('/PREFLIGHT MISSING: .*good\.txt SHA-256 [0-9a-f]{64} is not the recorded 0{64} \(q-changed\)/', $text) === 1, 'P4: a changed pinned file is reported with both SHA-256');

[$rc, $text] = $run([['path' => $tmp . '/nope.xlsx', 'why' => 'q-optional', 'level' => 'warn'], ['path' => $tmp . '/nope2.xlsx', 'why' => 'q-required']]);
$check(str_contains($text, 'PREFLIGHT WARN: ' . $tmp . '/nope.xlsx is not there (q-optional)'), 'P5: a missing optional file only warns');
$check(str_contains($text, 'PREFLIGHT MISSING: ' . $tmp . '/nope2.xlsx is not there (q-required)'), 'P6: a missing required file stops');
$check(!str_contains($text, 'not listed in tests\\preflight.php'), 'P7: every external path / SHA-256 of the suites and pending migrations is listed');

foreach ([$good, $tmp . DIRECTORY_SEPARATOR . 'extra.json'] as $f) {
    @unlink($f);
}
@rmdir($tmp . DIRECTORY_SEPARATOR . 'root');
@rmdir($tmp);
echo $fails === 0 ? "ALL q_preflight PASS\n" : "q_preflight: {$fails} FAIL\n";
exit($fails === 0 ? 0 : 1);
