<?php
declare(strict_types=1);

/**
 * MI PRO — batch 33 (d): the test runner no longer hides a FAIL (full runs m54 / m57: with MIPRO_TEST_CONTINUE=1 a suite
 * printed «FAIL:» and still ended «ALL … PASSED» / exit 0 → «RUN EXIT 0»). No DB, no server, not the whole runner: fake
 * suites are run through tests\suite_verdict.ps1 (the same Get-SuiteVerdict tests\run_tests.ps1 dot-sources).
 *  V1 a clean suite → exit 0, «RUN EXIT 0 (FAIL lines: 0)»
 *  V2 one «FAIL:» line, then «ALL … PASSED» and exit 0 (the CONTINUE case) → exit ≠ 0, the last line shows FAIL lines: 1
 *  V3 «FAIL [AC-1]:» (acceptance style) → failed; V4 KNOWN-FAIL only + exit 3 → 0; V5 KNOWN-FAIL + FAIL + exit 3 → failed;
 *  V6 exit 2 with no FAIL line → failed (the non-CONTINUE behaviour is unchanged)
 *  V6b (review LOW) the match is case-sensitive: «fail:» / «Fail [x]:» lines are not FAIL lines
 *  V7 dot-sourcing the verdict file leaves the runner's $Suite / $php alone; run_tests.ps1 uses it and prints the count
 *  V8 EngineeringTestSuite: the CONTINUE / KNOWN-FAIL verdict is after the last suite, right before the «ALL … PASSED» banner
 * Usage: php tests/team/suite_verdict.php
 */

$root = dirname(__DIR__, 2);
$phpBin = PHP_BINARY;
$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$verdictPs = $root . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'suite_verdict.ps1';
$run = static function (string $body) use ($phpBin, $verdictPs): array {
    $f = tempnam(sys_get_temp_dir(), 'mipro_fake_suite_') . '.php';
    file_put_contents($f, "<?php\n" . $body);
    $out = [];
    $code = 0;
    exec('powershell -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($verdictPs) . ' ' . escapeshellarg($f) . ' ' . escapeshellarg($phpBin) . ' 2>&1', $out, $code);
    @unlink($f);
    return ['code' => $code, 'last' => (string)end($out)];
};

// the fake suites print with the "\x46AIL" escape so this file's own source holds no line that starts with the FAIL token
$r1 = $run('echo "PASS: one\nPASS: two\n=== ALL 2 PASSED ===\n"; exit(0);');
$check($r1['code'] === 0 && $r1['last'] === '=== RUN EXIT 0 (FAIL lines: 0) ===', 'V1 a clean suite: exit 0, «RUN EXIT 0 (FAIL lines: 0)» (' . json_encode($r1) . ')');
$r2 = $run('echo "PASS: one\n\x46AIL: B31-R-M3 hidden\nPASS: two\n=== ALL 54 ZERO-COMPROMISE TEST SUITES PASSED 100% ===\n"; exit(0);');
$check($r2['code'] !== 0 && $r2['last'] === '=== RUN EXIT 1 (FAIL lines: 1) ===', 'V2 one FAIL line then «ALL … PASSED» and exit 0 (MIPRO_TEST_CONTINUE): exit ≠ 0, the last line shows FAIL lines: 1 (' . json_encode($r2) . ')');
$r3 = $run('echo "PASS [AC-0]: a\n\x46AIL [AC-1]: b\n"; exit(0);');
$check($r3['code'] === 1 && str_contains($r3['last'], 'FAIL lines: 1'), 'V3 an acceptance-style «FAIL [AC-1]:» line fails the suite (' . json_encode($r3) . ')');
$r4 = $run('echo "KNOWN-\x46AIL (pending decision): x\n"; exit(3);');
$check($r4['code'] === 0 && $r4['last'] === '=== RUN EXIT 0 (FAIL lines: 0) ===', 'V4 KNOWN-FAIL only (exit 3): not a failure, not a FAIL line (' . json_encode($r4) . ')');
$r5 = $run('echo "KNOWN-\x46AIL (pending decision): x\n\x46AIL: y\n"; exit(3);');
$check($r5['code'] === 1 && str_contains($r5['last'], 'FAIL lines: 1'), 'V5 KNOWN-FAIL + a FAIL line with exit 3: a failure (' . json_encode($r5) . ')');
$r6 = $run('fwrite(STDERR, "boom\n"); exit(2);');
$check($r6['code'] === 1 && $r6['last'] === '=== RUN EXIT 1 (FAIL lines: 0) ===', 'V6 exit 2 without a FAIL line: still a failure (non-CONTINUE behaviour unchanged) (' . json_encode($r6) . ')');

$r6b = $run('echo "PASS: one\nfail: a lowercase word in a message\nFail [x]: mixed case\n"; exit(0);');
$check($r6b['code'] === 0 && $r6b['last'] === '=== RUN EXIT 0 (FAIL lines: 0) ===', 'V6b (review LOW) case-sensitive: «fail:» / «Fail [x]:» are not FAIL lines (' . json_encode($r6b) . ')');
$dot = [];
exec('powershell -NoProfile -ExecutionPolicy Bypass -Command ' . escapeshellarg('$Suite = \'all\'; $php = \'P\'; . \'' . $verdictPs . '\'; Write-Output ($Suite + \'|\' + $php + \'|\' + (Get-SuiteVerdict 0 @(\'x\', \'FAIL: y\')).FailLines)') . ' 2>&1', $dot);
$rt = str_replace("\r\n", "\n", (string)file_get_contents($root . '/tests/run_tests.ps1'));
$check(trim(implode('', $dot)) === 'all|P|1' && str_contains($rt, ". (Join-Path \$PSScriptRoot 'suite_verdict.ps1')")
    && str_contains($rt, '$verdict = Get-SuiteVerdict $code $suiteLines.ToArray()') && str_contains($rt, 'Write-Log "=== RUN EXIT $failed (FAIL lines: $failLinesTotal) ==="'),
    'V7 dot-sourced: the runner\'s $Suite / $php untouched (' . json_encode($dot) . '); run_tests.ps1 counts the FAIL lines of each suite and prints the count last');

$eng = str_replace("\r\n", "\n", (string)file_get_contents($root . '/tests/EngineeringTestSuite.php'));
$pCont = strpos($eng, "if ((int)(\$GLOBALS['miproContinueFails'] ?? 0) > 0) {");
$pLastSuite = strrpos($eng, '// @@SUITE-');
$pBanner = strpos($eng, 'echo "=== ALL 54 ZERO-COMPROMISE TEST SUITES PASSED 100% ===\n";');
$tail = $pCont !== false && $pBanner !== false ? substr($eng, $pCont, $pBanner - $pCont) : '';
$check($pCont !== false && $pBanner !== false && $pLastSuite !== false && $pCont > $pLastSuite && $pBanner > $pCont
    && substr_count($eng, "\$GLOBALS['miproContinueFails'] ?? 0) > 0") === 1 && !str_contains($tail, 'assertTrue('),
    'V8 EngineeringTestSuite: one CONTINUE / KNOWN-FAIL verdict, after the last suite and right before the banner (no assertion between them)');

echo $fails === 0 ? "ALL B33 SUITE-VERDICT CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
