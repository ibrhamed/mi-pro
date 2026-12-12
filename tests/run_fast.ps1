# MI PRO - the FAST test layer (plan docs\PLAN_cycle_time_2026-12-12_pro.md item 1): for every intermediate commit.
#   1) php -l of the changed PHP files (against -Base, default HEAD = what is not committed yet, plus new files);
#   2) tests\team\<bNN>_*.php of the batch (-Batch 36), the team tests named with -Team, and the changed team tests;
#   3) marked blocks of EngineeringTestSuite.php (-Block B36,B35; -Batch NN adds the blocks BNN*), tests\block_runner.php.
# It is NOT the deploy gate: tests\run_tests.ps1 (unchanged meaning) still runs ONCE on the final commit before an apply,
# and scripts\Deploy-Live.ps1 reads only that run's log. This script writes storage\logs\fast_latest.log and ends with
# «=== FAST EXIT n ===» (never «RUN EXIT»).
# Database: its own -Db (default mipro_test_fast), a fresh copy of mipro_golden plus the $firstApplyOnClone steps of
# run_tests.ps1; never mipro_test, so it can run while a full run is on. -ReuseDb keeps the copy of the last run.
# Usage: powershell -ExecutionPolicy Bypass -File tests\run_fast.ps1 -Batch 36
#        powershell -ExecutionPolicy Bypass -File tests\run_fast.ps1 -Base HEAD~1 -Team b35_paver,b35_gate -Block B35
param(
    [string]$Base = 'HEAD',
    [string]$Batch = '',
    [string[]]$Team = @(),
    [string[]]$Block = @(),
    [string]$Db = 'mipro_test_fast',
    [int]$Port = 8096,
    [switch]$ReuseDb,
    [switch]$NoDb
)
$ErrorActionPreference = 'Stop'
$started  = Get-Date
$root     = Split-Path -Parent $PSScriptRoot
$php      = 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe'
$mysqlBin = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin'
$goldenDb = 'mipro_golden'
$dbUser   = if ($env:MIPRO_DB_USER) { $env:MIPRO_DB_USER } else { 'root' }
$auth     = @('-u', $dbUser)
if ($env:MIPRO_DB_PASS) { $auth += "-p$($env:MIPRO_DB_PASS)" }
$authStr  = $auth -join ' '
# powershell -File passes "a,b" as one string: split it here
$Team  = @($Team  | ForEach-Object { "$_" -split ',' } | ForEach-Object { $_.Trim() } | Where-Object { $_ -ne '' })
$Block = @($Block | ForEach-Object { "$_" -split ',' } | ForEach-Object { $_.Trim() } | Where-Object { $_ -ne '' })

if ($Db -cnotmatch '^mipro_test_fast[a-z0-9_]*$') { throw "-Db must be mipro_test_fast or mipro_test_fast_<x> (got '$Db')." }
if ($Port -eq 8085 -or $Port -eq 8086) { throw 'Ports 8085 (live) and 8086 (full run) are taken; choose another.' }
if ($Batch -ne '' -and $Batch -notmatch '^\d+$') { throw '-Batch is a number (e.g. 36).' }

$logFile = Join-Path $root 'storage\logs\fast_latest.log'
New-Item -ItemType Directory -Force (Split-Path $logFile) | Out-Null
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
$logWriter = New-Object System.IO.StreamWriter($logFile, $false, (New-Object System.Text.UTF8Encoding($false)))
$logWriter.AutoFlush = $true
function Write-Log([string]$line) { Write-Host $line; $logWriter.WriteLine($line) }
function Invoke-Logged([string]$exe, [string[]]$argList) {
    $ErrorActionPreference = 'Continue'
    $lines = New-Object System.Collections.Generic.List[string]
    & $exe @argList 2>&1 | ForEach-Object { $l = "$_"; Write-Log $l; $lines.Add($l) }
    return @{ Code = $LASTEXITCODE; Lines = $lines }
}
. (Join-Path $PSScriptRoot 'suite_verdict.ps1')   # Get-SuiteVerdict: exit code AND «FAIL:» lines
$failed = New-Object System.Collections.Generic.List[string]
$failLines = 0
function Add-Verdict([string]$name, $run) {
    $v = Get-SuiteVerdict $run.Code $run.Lines.ToArray()
    $script:failLines += $v.FailLines
    Write-Log "=== $name EXIT $($run.Code) (FAIL lines: $($v.FailLines)) ==="
    if ($v.Failed) { $script:failed.Add($name) }
}

$server = $null
$saved = @{}
foreach ($n in 'MIPRO_DB_NAME', 'MIPRO_FIXED_NOW', 'MIPRO_TEST_BASE_URL', 'MIPRO_BACKUP_DIR', 'MIPRO_UPLOADS_DIR', 'MIPRO_ENV', 'MIPRO_TEST_CONTINUE', 'MIPRO_TEST_XFAIL', 'MIPRO_RUN_TMP') {
    $saved[$n] = [Environment]::GetEnvironmentVariable($n)
}
try {
    Write-Log "MI PRO fast tests $(Get-Date -Format s) (not a deploy gate)"
    # --- 1. lint of the changed files
    $ErrorActionPreference = 'Continue'
    $changed = @(& git -C $root -c core.quotepath=off diff --name-only --diff-filter=ACMR $Base 2>$null)
    if ($LASTEXITCODE -ne 0) { throw "git diff against '$Base' failed." }
    $changed += @(& git -C $root -c core.quotepath=off ls-files --others --exclude-standard 2>$null)
    $ErrorActionPreference = 'Stop'
    $changed = @($changed | Where-Object { $_ -ne '' -and $_ -notmatch '^(_workspace|\.claude|mi-pro-backups|storage)/' } | Sort-Object -Unique)
    $phpChanged = @($changed | Where-Object { $_ -match '\.php$' -and (Test-Path -LiteralPath (Join-Path $root $_)) })
    Write-Log "=== lint: $($phpChanged.Count) changed PHP file(s) against $Base ==="
    $lintBad = 0
    foreach ($f in $phpChanged) {
        $ErrorActionPreference = 'Continue'
        $out = @(& $php -l (Join-Path $root $f) 2>&1 | ForEach-Object { "$_" })
        $code = $LASTEXITCODE
        $ErrorActionPreference = 'Stop'
        if ($code -ne 0) { $lintBad++; Write-Log "FAIL: PHP lint of ${f}: $($out -join ' ')" } else { Write-Log "PASS: lint $f" }
    }
    if ($lintBad -gt 0) { $failed.Add('lint'); $failLines += $lintBad }

    # --- 2. what to run
    $teamFiles = New-Object System.Collections.Generic.List[string]
    if ($Batch -ne '') {
        foreach ($t in @(Get-ChildItem -Path (Join-Path $PSScriptRoot 'team') -Filter "b$($Batch)_*.php")) { $teamFiles.Add($t.FullName) }
    }
    foreach ($n in $Team) {
        $p = Join-Path $PSScriptRoot "team\$($n -replace '\.php$', '').php"
        if (-not (Test-Path -LiteralPath $p)) { throw "No team test $p." }
        $teamFiles.Add($p)
    }
    foreach ($f in @($changed | Where-Object { $_ -match '^tests/team/[^/]+\.php$' })) {
        $p = Join-Path $root ($f -replace '/', '\')
        if (Test-Path -LiteralPath $p) { $teamFiles.Add($p) }
    }
    $teamFiles = @($teamFiles | Sort-Object -Unique)
    $blocks = @($Block)
    if ($Batch -ne '') {
        $marked = "$(& $php (Join-Path $PSScriptRoot 'block_runner.php') --list)" -split ' '
        if ($marked -contains "B$Batch" -or @($marked | Where-Object { $_ -like "B$Batch-*" }).Count -gt 0) { $blocks += "B$Batch" }
    }
    $blocks = @($blocks | Sort-Object -Unique)
    Write-Log "team tests: $($teamFiles.Count); suite blocks: $(if ($blocks.Count) { $blocks -join ' ' } else { 'none' })"
    if ($NoDb -and $blocks.Count -gt 0) { throw '-NoDb cannot run suite blocks.' }

    # --- 3. environment (inherited by every child)
    $runTmp = Join-Path ([System.IO.Path]::GetTempPath()) "mipro_fast_$($Db)_$PID"
    New-Item -ItemType Directory -Force $runTmp | Out-Null
    $uploads = Join-Path ([System.IO.Path]::GetTempPath()) "mipro_fast_uploads_$Db"
    $env:MIPRO_RUN_TMP = $runTmp
    $env:MIPRO_DB_NAME = $Db
    $env:MIPRO_FIXED_NOW = [string][DateTimeOffset]::UtcNow.ToUnixTimeSeconds()
    $env:MIPRO_TEST_BASE_URL = "http://127.0.0.1:$Port"
    $env:MIPRO_BACKUP_DIR = Join-Path $runTmp 'backups'
    $env:MIPRO_UPLOADS_DIR = $uploads
    $env:MIPRO_ENV = 'development'
    $env:MIPRO_TEST_CONTINUE = '1'
    $env:MIPRO_TEST_XFAIL = 'Lightning pipeline inferred crossing pipes'
    New-Item -ItemType Directory -Force $env:MIPRO_BACKUP_DIR | Out-Null

    # --- 4. the private database
    if (-not $NoDb -and ($teamFiles.Count -gt 0 -or $blocks.Count -gt 0)) {
        $exists = @(& "$mysqlBin\mysql.exe" @auth -N -B -e "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$Db'")[-1] -eq '1'
        New-Item -ItemType Directory -Force $uploads | Out-Null
        if (Test-Path -LiteralPath (Join-Path $root 'storage\uploads')) {
            # copies only (/E /XO: nothing is removed, the real folder is only read)
            $null = & robocopy (Join-Path $root 'storage\uploads') $uploads /E /XO /NFL /NDL /NJH /NJS /NP
            if ($LASTEXITCODE -ge 8) { throw "Copying storage\uploads to $uploads failed (robocopy $LASTEXITCODE)." }
            $global:LASTEXITCODE = 0
        }
        if ($ReuseDb -and $exists) {
            Write-Log "database: reusing $Db (-ReuseDb)"
        } else {
            $tokens = $null; $errs = $null
            $ast = [System.Management.Automation.Language.Parser]::ParseFile((Join-Path $PSScriptRoot 'run_tests.ps1'), [ref]$tokens, [ref]$errs)
            $arr = {
                param([string]$name)
                $pred = { param($n) $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq $name }.GetNewClosure()
                $a = $ast.Find($pred, $true)
                if (-not $a) { throw "$name not found in run_tests.ps1" }
                return , @($a.Right.FindAll({ param($n) $n -is [System.Management.Automation.Language.StringConstantExpressionAst] }, $true) | ForEach-Object { $_.Value })
            }
            $pending = & $arr '$pendingSteps'
            $firstApply = & $arr '$firstApplyOnClone'
            $steps = @($pending | Where-Object { $_ -notmatch '^tests[\\/]' -and $_ -notmatch '--dry-run' -and $firstApply -contains $_ })
            & "$mysqlBin\mysql.exe" @auth -e "DROP DATABASE IF EXISTS ``$Db``; CREATE DATABASE ``$Db`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
            if ($LASTEXITCODE -ne 0) { throw "Could not create $Db." }
            cmd /c "`"$mysqlBin\mysqldump.exe`" $authStr --single-transaction --routines --no-tablespaces $goldenDb | `"$mysqlBin\mysql.exe`" $authStr $Db"
            if ($LASTEXITCODE -ne 0) { throw "Cloning $goldenDb into $Db failed (run tests\run_tests.ps1 or scripts\golden_snapshot.ps1 -Mode verify once)." }
            Write-Log "database: $goldenDb -> $Db, then $($steps.Count) not-yet-live step(s)"
            foreach ($s in $steps) {
                $parts = $s -split ' '
                $run = Invoke-Logged $php (@((Join-Path $root $parts[0])) + @($parts | Select-Object -Skip 1))
                if ($run.Code -ne 0) { throw "Step $s failed on $Db (exit $($run.Code))." }
            }
            if ((Invoke-Logged $php @((Join-Path $PSScriptRoot 'SetTestAdminPassword.php'), $Db)).Code -ne 0) { throw "Could not set the test admin password on $Db." }
        }
    }

    # --- 5. team tests
    foreach ($t in $teamFiles) {
        Add-Verdict (Split-Path -Leaf $t) (Invoke-Logged $php @($t))
    }
    # --- 6. suite blocks, on their own test server
    if ($blocks.Count -gt 0) {
        if (@(Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue).Count -gt 0) { throw "Port $Port is already in use." }
        $server = Start-Process -FilePath $php -ArgumentList '-S', "127.0.0.1:$Port", '-t', (Join-Path $root 'public'), (Join-Path $root 'public\index.php') `
            -WorkingDirectory $root -WindowStyle Hidden -PassThru
        for ($i = 0; $i -lt 50; $i++) { try { $c = New-Object Net.Sockets.TcpClient('127.0.0.1', $Port); $c.Close(); break } catch { Start-Sleep -Milliseconds 200 } }
        Add-Verdict "blocks $($blocks -join ',')" (Invoke-Logged $php @((Join-Path $PSScriptRoot 'block_runner.php'), ($blocks -join ',')))
    }
} catch {
    Write-Log "FAIL: run_fast: $($_.Exception.Message)"
    $failed.Add('run_fast')
    $failLines++
} finally {
    if ($null -ne $server) { Stop-Process -Id $server.Id -Force -ErrorAction SilentlyContinue }
    foreach ($n in $saved.Keys) { [Environment]::SetEnvironmentVariable($n, $saved[$n]) }
}
if ($failed.Count -gt 0) { Write-Log "FAILED: $($failed -join ', ')" }
Write-Log ("=== FAST EXIT {0} (FAIL lines: {1}) in {2} s - not a deploy gate ===" -f $failed.Count, $failLines, [int]((Get-Date) - $started).TotalSeconds)
$logWriter.Dispose()
exit $failed.Count
