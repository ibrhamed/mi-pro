# MI PRO - the verdict of one test suite run (batch 33 d, full runs m54 / m57: with MIPRO_TEST_CONTINUE=1 a suite printed
#   «FAIL:» lines and still ended «ALL ... PASSED» / exit 0, so tests\run_tests.ps1 said «RUN EXIT 0»).
#   A suite failed when it printed ANY «FAIL:» / «FAIL [id]:» line (at the start of a line), whatever its exit code, or when
#   it exited with anything but 0 / 3 (3 = known failures pending a decision, only when no FAIL line was printed).
#   «KNOWN-FAIL (pending decision): ...» lines are not FAIL lines.
#   Case-sensitive (-cmatch, batch 33 review LOW): a lowercase «fail:» in a message is not a FAIL line.
# Dot-sourced by tests\run_tests.ps1 (Get-SuiteVerdict) - so NO param block here: a dot-sourced param block would overwrite
#   the runner's own $Suite / $php. Run on its own it runs ONE suite file the way the runner does and exits with the
#   runner's count (tests\team\suite_verdict.php checks it on fake suites, without the DB / the whole runner):
#   powershell -NoProfile -ExecutionPolicy Bypass -File tests\suite_verdict.ps1 <suite.php> [<php.exe>]

function Get-SuiteVerdict([int]$ExitCode, [string[]]$Lines) {
    $failLines = @($Lines | Where-Object { "$_" -cmatch '^\s*FAIL( \[[^\]]*\])?:' }).Count
    $failed = ($failLines -gt 0) -or ($ExitCode -ne 0 -and $ExitCode -ne 3)
    return [pscustomobject]@{ FailLines = $failLines; Failed = $failed; KnownOnly = ((-not $failed) -and $ExitCode -eq 3) }
}

if ($MyInvocation.InvocationName -ne '.' -and $args.Count -ge 1) {
    $svSuite = [string]$args[0]
    $svPhp = $(if ($args.Count -ge 2) { [string]$args[1] } else { 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe' })
    $ErrorActionPreference = 'Continue'
    $svLines = New-Object System.Collections.Generic.List[string]
    & $svPhp $svSuite 2>&1 | ForEach-Object { $l = "$_"; [Console]::Out.WriteLine($l); $svLines.Add($l) }
    $svCode = $LASTEXITCODE
    $svV = Get-SuiteVerdict $svCode $svLines.ToArray()
    $svFailed = $(if ($svV.Failed) { 1 } else { 0 })
    [Console]::Out.WriteLine("=== $(Split-Path -Leaf $svSuite) EXIT $svCode (FAIL lines: $($svV.FailLines)) ===")
    [Console]::Out.WriteLine("=== RUN EXIT $svFailed (FAIL lines: $($svV.FailLines)) ===")
    exit $svFailed
}
