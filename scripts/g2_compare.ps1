# MI PRO - G-2 golden compare on its OWN fresh clone (review M-1 of d8e40733: never on mipro_test as the suites left it).
#   1) one run at a time: takes the tests\run_tests.ps1 mutex (Global\mipro_run_tests) - refused while a test run is on;
#      -InRunTests (only tests\run_tests.ps1 passes it: it holds that mutex itself) skips the mutex;
#   2) -Db (default `mipro_test_g2_<pid>`, one name per run, so parallel worktree runs never share it; only
#      mipro_test_g2 / mipro_test_g2_<suffix> is accepted) = a fresh copy of `mipro_golden` (the fixed snapshot,
#      tests\golden\GOLDEN.md) + the pending steps the same way tests\run_tests.ps1 step 2d does it: the $pendingSteps of
#      tests\run_tests.ps1 (parsed, not executed - like scripts\apply_phase1.ps1) in their order, only those in its
#      $firstApplyOnClone (the others are in the snapshot);
#   3) scripts\exam_golden.php --compare on it (each order rolled back; fails ONLY when a line that matched the
#      certificate in the baseline no longer matches - exit 5; 9 = SKIP, inputs missing; -HeldOut <path> = its --heldout);
#   4) the clone dropped (a guard refuses to drop any other name). The steps' reports (docs\reports\*mipro_test_g2*)
#      are git-ignored. The steps read attachments from -UploadsDir (default storage\test_uploads, filled by
#      tests\run_tests.ps1). Own temp folder per run (TMP / TEMP of every child): <machine temp>\mipro_g2_<db>.
# Exit = the exam's exit (0 OK, 5 regression, 9 SKIP, else failed); 1 = this script failed (clone / step / mutex).
# Used by scripts\apply_batch.ps1 before the steps of an engine batch (a batch with recalc_all). Never touches mi_pro.
# Usage: powershell -ExecutionPolicy Bypass -File scripts\g2_compare.ps1 [-Db mipro_test_g2_<x>] [-InRunTests] [-HeldOut <csv>] [-UploadsDir <dir>]
param(
    [string]$Db = "mipro_test_g2_$PID",
    [switch]$InRunTests,
    [string]$HeldOut = '',
    [string]$UploadsDir = ''
)
$ErrorActionPreference = 'Stop'
$root     = Split-Path -Parent $PSScriptRoot
$php      = 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe'
$mysqlBin = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin'
$goldenDb = 'mipro_golden'
$g2Db     = $Db
$dbUser   = if ($env:MIPRO_DB_USER) { $env:MIPRO_DB_USER } else { 'root' }
$auth     = @('-u', $dbUser)
if ($env:MIPRO_DB_PASS) { $auth += "-p$($env:MIPRO_DB_PASS)" }
$authStr  = $auth -join ' '
function Say([string]$line) { [Console]::Out.WriteLine($line) }
function Remove-G2Db([string]$name) {
    if ($name -cnotmatch '^mipro_test_g2(_[a-z0-9_]+)?$') { throw "Refused: g2_compare drops only mipro_test_g2 / mipro_test_g2_<suffix> (got '$name')." }
    & "$mysqlBin\mysql.exe" @auth -e "DROP DATABASE IF EXISTS ``$name``;"
}

if ($g2Db -cnotmatch '^mipro_test_g2(_[a-z0-9_]+)?$') { Say "G-2 REFUSED: -Db must be mipro_test_g2 or mipro_test_g2_<suffix> (got '$g2Db')."; exit 1 }
$mutex = $null
if (-not $InRunTests) {   # tests\run_tests.ps1 holds the mutex itself and calls with -InRunTests
    $mutex = New-Object System.Threading.Mutex($false, 'Global\mipro_run_tests')
    $owned = try { $mutex.WaitOne(0) } catch [System.Threading.AbandonedMutexException] { $true }
    if (-not $owned) { Say 'G-2 REFUSED: a tests\run_tests.ps1 run is on (it shares mipro_golden / the test schemas). Wait for it, then run again.'; exit 1 }
}
# own temp folder (inherited by PHP / mysql children); not removed afterwards (no deletions)
$savedTmp = $env:TMP; $savedTemp = $env:TEMP
$g2Tmp = Join-Path ([System.IO.Path]::GetTempPath()) "mipro_g2_$g2Db"
New-Item -ItemType Directory -Force $g2Tmp | Out-Null
$env:TMP = $g2Tmp; $env:TEMP = $g2Tmp
$g2Started = Get-Date
$savedDb = $env:MIPRO_DB_NAME
$savedUploads = $env:MIPRO_UPLOADS_DIR
$code = 1
try {
    # --- the step list of tests\run_tests.ps1 (one definition), parsed
    $runTests = Join-Path $root 'tests\run_tests.ps1'
    $tokens = $null; $parseErrors = $null
    $ast = [System.Management.Automation.Language.Parser]::ParseFile($runTests, [ref]$tokens, [ref]$parseErrors)
    if ($parseErrors.Count -gt 0) { throw "Cannot parse $runTests" }
    $arr = {
        param([string]$name)
        $pred = { param($n) $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq $name }.GetNewClosure()
        $a = $ast.Find($pred, $true)
        if (-not $a) { throw "$name not found in $runTests" }
        return , @($a.Right.FindAll({ param($n) $n -is [System.Management.Automation.Language.StringConstantExpressionAst] }, $true) | ForEach-Object { $_.Value })
    }
    $pending = & $arr '$pendingSteps'
    $firstApply = & $arr '$firstApplyOnClone'
    $steps = @($pending | Where-Object { $_ -notmatch '^tests[\\/]' -and $_ -notmatch '--dry-run' -and $firstApply -contains $_ })

    # --- fresh clone of the snapshot (cmd pipe keeps the dump byte-exact)
    Remove-G2Db $g2Db
    & "$mysqlBin\mysql.exe" @auth -e "CREATE DATABASE ``$g2Db`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    if ($LASTEXITCODE -ne 0) { throw "Could not create $g2Db." }
    cmd /c "`"$mysqlBin\mysqldump.exe`" $authStr --single-transaction --routines --no-tablespaces $goldenDb | `"$mysqlBin\mysql.exe`" $authStr $g2Db"
    if ($LASTEXITCODE -ne 0) { throw "Cloning $goldenDb into $g2Db failed." }
    Say "G-2: cloned $goldenDb -> $g2Db; pending steps first applied on it: $($steps.Count)"
    $env:MIPRO_DB_NAME = $g2Db
    # the clone's attachments = the test attachments folder tests\run_tests.ps1 fills from the same snapshot
    # (tests\PrepareTestUploads.php; 079 reads document #173 there); the real storage\uploads is never used
    $env:MIPRO_UPLOADS_DIR = if ($UploadsDir -ne '') { $UploadsDir } else { Join-Path $root 'storage\test_uploads' }
    foreach ($s in $steps) {
        $parts = $s -split ' '
        $ErrorActionPreference = 'Continue'
        & $php @(@((Join-Path $root $parts[0])) + @($parts | Select-Object -Skip 1)) 2>&1 | ForEach-Object { Say "  $_" }
        $sc = $LASTEXITCODE
        $ErrorActionPreference = 'Stop'
        if ($sc -ne 0) { throw "Pending step $s failed on $g2Db (exit $sc)." }
        Say "G-2: step applied on ${g2Db}: $s"
    }
    # --- the compare
    $ErrorActionPreference = 'Continue'
    $examArgs = @((Join-Path $root 'scripts\exam_golden.php'), '--compare')
    if ($HeldOut -ne '') { $examArgs += "--heldout=$HeldOut" }
    & $php @examArgs 2>&1 | ForEach-Object { Say "$_" }
    $code = $LASTEXITCODE
    $ErrorActionPreference = 'Stop'
} catch {
    Say "G-2 FAILED (script): $($_.Exception.Message)"
    $code = 1
} finally {
    if ($null -ne $savedDb) { $env:MIPRO_DB_NAME = $savedDb } else { Remove-Item Env:MIPRO_DB_NAME -ErrorAction SilentlyContinue }
    if ($null -ne $savedUploads) { $env:MIPRO_UPLOADS_DIR = $savedUploads } else { Remove-Item Env:MIPRO_UPLOADS_DIR -ErrorAction SilentlyContinue }
    try { Remove-G2Db $g2Db; Say "G-2: $g2Db dropped" } catch { Say "G-2: drop of $g2Db failed: $($_.Exception.Message)" }
    $env:TMP = $savedTmp; $env:TEMP = $savedTemp
    if ($null -ne $mutex) { $mutex.ReleaseMutex() }
    Say ("G-2: {0} s (clone + steps + exam), TMP {1}" -f [int]((Get-Date) - $g2Started).TotalSeconds, $g2Tmp)
}
exit $code
