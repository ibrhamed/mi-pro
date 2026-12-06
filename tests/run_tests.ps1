# MI PRO - isolated test runner.
# 1) Clones the live DB (read-only dump) into a fresh `mipro_test` database.
# 2) Serves the app on 127.0.0.1:8086 against `mipro_test` (the live :8085 server is never touched).
# 3) Runs EngineeringTestSuite then AcceptanceTestSuite with the test environment.
# Usage: powershell -ExecutionPolicy Bypass -File tests/run_tests.ps1 [-Suite engineering|acceptance|all]
param(
    [ValidateSet('all', 'engineering', 'acceptance')]
    [string]$Suite = 'all',
    [int]$Port = 8086
)

$ErrorActionPreference = 'Stop'
$root    = Split-Path -Parent $PSScriptRoot
$php     = 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe'
$mysqlBin = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin'
$liveDb  = if ($env:MIPRO_LIVE_DB_NAME) { $env:MIPRO_LIVE_DB_NAME } else { 'mi_pro' }
$testDb  = 'mipro_test'
$dbUser  = if ($env:MIPRO_DB_USER) { $env:MIPRO_DB_USER } else { 'root' }
$auth    = @('-u', $dbUser)
if ($env:MIPRO_DB_PASS) { $auth += "-p$($env:MIPRO_DB_PASS)" }
$authStr = $auth -join ' '

if ($Port -eq 8085) { throw 'Port 8085 is the live server; choose another port.' }

# Full output also goes to storage\logs\tests_latest.log (UTF-8), so a run can be read back after the console is gone.
$logFile = Join-Path $root 'storage\logs\tests_latest.log'
New-Item -ItemType Directory -Force (Split-Path $logFile) | Out-Null
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
# One writer for the whole run (shared read/write, UTF-8 without BOM): other processes reading the log never block it.
$logStream = New-Object System.IO.FileStream($logFile, [System.IO.FileMode]::Create, [System.IO.FileAccess]::Write, [System.IO.FileShare]::ReadWrite)
$logWriter = New-Object System.IO.StreamWriter($logStream, (New-Object System.Text.UTF8Encoding($false)))
$logWriter.AutoFlush = $true
function Write-Log([string]$line) { Write-Host $line; $logWriter.WriteLine($line) }
Write-Log "MI PRO tests $(Get-Date -Format s) suite=$Suite"
# Runs a native command, echoing stdout+stderr to the console and the log; returns its exit code.
function Invoke-Logged([string]$exe, [string[]]$argList) {
    $ErrorActionPreference = 'Continue'   # PS 5.1 wraps native stderr lines as errors; here they are log lines
    & $exe @argList 2>&1 | ForEach-Object { Write-Log ("$_") }
    return $LASTEXITCODE
}

# --- 1. fresh clone (cmd pipe keeps the dump byte-exact; PowerShell pipes would re-encode it)
& "$mysqlBin\mysql.exe" @auth -e "DROP DATABASE IF EXISTS ``$testDb``; CREATE DATABASE ``$testDb`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
if ($LASTEXITCODE -ne 0) { throw 'Could not create the test database.' }
cmd /c "`"$mysqlBin\mysqldump.exe`" $authStr --single-transaction --routines --no-tablespaces $liveDb | `"$mysqlBin\mysql.exe`" $authStr $testDb"
if ($LASTEXITCODE -ne 0) { throw 'Cloning the live DB into the test DB failed.' }
Write-Log "Cloned $liveDb -> $testDb"

# --- 2. test environment (inherited by the test server and the suites)
$env:MIPRO_DB_NAME       = $testDb
$env:MIPRO_TEST_BASE_URL = "http://127.0.0.1:$Port"
$env:MIPRO_BACKUP_DIR    = Join-Path $root 'storage\test_backups'
$env:MIPRO_ENV           = 'development'   # test server prints PHP diagnostics so tests can catch them

# --- 2b. Phase 1 (master plan): apply the steps still PENDING on live to the test clone, in the step-9 order,
#         so the suites test exactly the state the one-time live apply will produce. Live mi_pro is never touched.
#         RN-001: 010 (OLAP headers: contract, type, year) runs BEFORE 005/008, so their code and price corrections
#         are made on the order's corrected contract. 010 needs the staged OLAP data (007 + import) and the 009 key.
#         RN-007/RN-008: 011 (one BOQ row per answered site question, R-04 archive, rules re-evaluated) runs LAST —
#         first as --dry-run on the pre-011 state (tests\Migration011DryRunCheck.php: nothing persistent changes, the
#         dry-run report shows the real planned changes), then applied.
#         RN-015: 012 (Q-03 MV / Q-03B LV insulation, Q-08 steel / Q-08B fiberglass bases, rule V-38) runs after 011:
#         dry-run first (its report = the changes planned on the pre-012 state), then applied.
$pendingSteps = @(
    'database\migrations\007_olap_staging.php',
    'scripts\import_olap.php',
    'database\migrations\009_work_order_composite_key.php',
    'database\migrations\010_olap_work_order_headers.php',
    'database\migrations\005_p02_question_codes_and_catalog.php',
    'database\migrations\008_catalog_2021_completion.php',
    'tests\Migration011DryRunCheck.php',
    'database\migrations\011_site_answer_rows.php',
    'database\migrations\012_site_question_split.php --dry-run',
    'database\migrations\012_site_question_split.php'
)
foreach ($step in $pendingSteps) {
    $parts = $step -split ' '
    $code = Invoke-Logged $php (@((Join-Path $root $parts[0])) + @($parts | Select-Object -Skip 1))
    if ($code -ne 0) { Write-Log "Pending step $step failed on the test DB (exit $code)."; throw "Pending step $step failed on the test DB." }
}
New-Item -ItemType Directory -Force $env:MIPRO_BACKUP_DIR | Out-Null
# Known failures waiting on a business decision (reported as KNOWN-FAIL, exit code 3, never hidden):
#  - Lightning 2021 pillar/transformer codes: pending P0-2 contract code review (ROADMAP).
$env:MIPRO_TEST_XFAIL = 'Lightning pipeline inferred crossing pipes'

$server = Start-Process -FilePath $php -ArgumentList '-S', "127.0.0.1:$Port", '-t', (Join-Path $root 'public'), (Join-Path $root 'public\index.php') `
    -WorkingDirectory $root -WindowStyle Hidden -PassThru
for ($i = 0; $i -lt 50; $i++) { try { $c = New-Object Net.Sockets.TcpClient('127.0.0.1', $Port); $c.Close(); break } catch { Start-Sleep -Milliseconds 200 } }

$failed = 0
try {
    $suites = switch ($Suite) {
        'engineering' { @('EngineeringTestSuite.php') }
        'acceptance'  { @('AcceptanceTestSuite.php') }
        default       { @('EngineeringTestSuite.php', 'AcceptanceTestSuite.php') }
    }
    foreach ($s in $suites) {
        Write-Log "=== $s ==="
        $code = Invoke-Logged $php @((Join-Path $PSScriptRoot $s))
        Write-Log "=== $s EXIT $code ==="
        if ($code -eq 3) { Write-Log 'NOTE: known failure(s) pending a decision - see ROADMAP.md' }
        elseif ($code -ne 0) { $failed++ }
    }
} finally {
    Stop-Process -Id $server.Id -Force -ErrorAction SilentlyContinue
    Remove-Item Env:MIPRO_DB_NAME, Env:MIPRO_TEST_BASE_URL, Env:MIPRO_BACKUP_DIR, Env:MIPRO_TEST_XFAIL, Env:MIPRO_ENV -ErrorAction SilentlyContinue
}
Write-Log "=== RUN EXIT $failed ==="
$logWriter.Dispose()
exit $failed
