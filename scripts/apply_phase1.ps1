# MI PRO - Phase 1, step 9: the ONE-TIME runner that applies the pending Phase 1 steps to the live data.
# Order = $pendingSteps in tests\run_tests.ps1 (read at runtime, the one shared definition), minus test-only steps
# (tests\...) and the --dry-run duplicates.
# Later steps (013, RN-016 item 3 / OR-32) are appended to that list: re-running this script applies them; the steps
# already on mi_pro re-run as no-ops (tests\run_tests.ps1 proves each changes no data on the applied state; after the
# apply remove the step from $notYetLive there).
#
# Dump check (both modes, G1 item 3): byte-exact `mysqldump --single-transaction --routines --triggers` of mi_pro to
# storage\backups\mi_pro_phase1_step9_<timestamp>.sql (SHA-256 recorded), restored into the dedicated schema
# mipro_restore_check, and the exact row count of EVERY table compared with mi_pro at dump time (counted before and
# after the dump; they must be equal too, i.e. nothing wrote to mi_pro meanwhile). Any difference aborts. The check
# schema is dropped afterwards. mi_pro is only read by the check.
#
#   rehearsal : dump check, then mipro_rehearsal is loaded from that same verified dump file, snapshot BEFORE, every
#               step on the clone, snapshot AFTER, docs\reports\phase1_step9_rehearsal.md. The clone is kept.
#               -DumpCheckOnly: run the dump check alone and stop (log storage\logs\phase1_step9_dumpcheck.log).
#   apply     : LIVE. Needs -Confirm "APPLY-MI_PRO". (1) BackupService backup + its restore test, then the dump check
#               (abort before any change if either fails), (2) snapshot BEFORE, (3) steps in order on mi_pro (stop on
#               the first failure, print the backups and restore instructions), (4) snapshot AFTER,
#               (5) docs\reports\phase1_step9_apply.md.
#               Do not run it while the test suite runs (BackupService::verifyRestore uses the mi_pro_restore_verify
#               schema the suites also use).
#
# Usage: powershell -ExecutionPolicy Bypass -File scripts\apply_phase1.ps1 -Mode rehearsal [-DumpCheckOnly]
#        powershell -ExecutionPolicy Bypass -File scripts\apply_phase1.ps1 -Mode apply -Confirm "APPLY-MI_PRO"
# Output also goes to storage\logs\phase1_step9_<mode>.log (UTF-8). Exit 0 = everything passed.
param(
    [ValidateSet('rehearsal', 'apply')]
    [string]$Mode,
    [string]$Confirm = '',
    [switch]$DumpCheckOnly
)

$ErrorActionPreference = 'Stop'
$root     = Split-Path -Parent $PSScriptRoot
$php      = 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe'
$mysqlBin = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin'
$liveDb   = 'mi_pro'
$rehearsalDb = 'mipro_rehearsal'
$checkDb  = 'mipro_restore_check'
$dbUser   = if ($env:MIPRO_DB_USER) { $env:MIPRO_DB_USER } else { 'root' }
$auth     = @('-u', $dbUser)
if ($env:MIPRO_DB_PASS) { $auth += "-p$($env:MIPRO_DB_PASS)" }
$authStr  = $auth -join ' '

if (-not $Mode) { throw 'Choose -Mode rehearsal or -Mode apply.' }
if ($Mode -eq 'apply' -and $Confirm -cne 'APPLY-MI_PRO') {
    throw 'Refused: apply mode changes the LIVE database mi_pro. Re-run with -Confirm "APPLY-MI_PRO" (exact text).'
}
if ($DumpCheckOnly -and $Mode -ne 'rehearsal') { throw '-DumpCheckOnly goes with -Mode rehearsal.' }
$targetDb = if ($Mode -eq 'apply') { $liveDb } else { $rehearsalDb }
if ($Mode -eq 'rehearsal' -and $targetDb -eq $liveDb) { throw 'Rehearsal target must not be the live DB.' }
if ($checkDb -eq $liveDb -or $checkDb -eq $targetDb) { throw 'The restore-check schema must be its own schema.' }

# --- log (same writer as tests\run_tests.ps1: UTF-8 without BOM, shared read)
$logName = if ($DumpCheckOnly) { 'dumpcheck' } else { $Mode }
$logFile = Join-Path $root "storage\logs\phase1_step9_$logName.log"
New-Item -ItemType Directory -Force (Split-Path $logFile) | Out-Null
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
$utf8 = New-Object System.Text.UTF8Encoding($false)
$logStream = New-Object System.IO.FileStream($logFile, [System.IO.FileMode]::Create, [System.IO.FileAccess]::Write, [System.IO.FileShare]::ReadWrite)
$logWriter = New-Object System.IO.StreamWriter($logStream, $utf8)
$logWriter.AutoFlush = $true
# Write-Log, Invoke-Logged, Get-Now, Get-RowCounts, Compare-RowCounts, Get-RowTotal, Invoke-DumpCheck, Import-DumpInto,
# Invoke-PhaseBackup: one definition shared with scripts\apply_batch.ps1
. (Join-Path $PSScriptRoot 'lib\apply_common.ps1')

$reportsDir = Join-Path $root 'docs\reports'
New-Item -ItemType Directory -Force $reportsDir | Out-Null
$state = [ordered]@{
    mode = $Mode; db = $targetDb; source_db = $liveDb; cloned_at = $null
    started_at = (Get-Now); finished_at = $null; result = 'RUNNING'
    log = $logFile; backup = $null; dump = $null; steps = @()
}
Write-Log "MI PRO phase 1 step 9 - mode=$Mode$(if ($DumpCheckOnly) { ' (dump check only)' }) target=$targetDb $($state.started_at)"

$savedDbName = $env:MIPRO_DB_NAME
$savedBackupDir = $env:MIPRO_BACKUP_DIR
$exitCode = 1
$backupFile = $null
$dumpFile = $null
$stepsStarted = $false
try {
    if ($DumpCheckOnly) {
        $dump = Invoke-DumpCheck $liveDb
        $exitCode = if ($dump.ok) { 0 } else { 1 }
        Write-Log "RESULT: dump check $(if ($dump.ok) { 'OK' } else { 'FAILED' }) - file $($dump.file) sha256 $($dump.sha256)"
    } else {
        # --- step list: the authoritative $pendingSteps array of tests\run_tests.ps1, parsed (not executed)
        $runTests = Join-Path $root 'tests\run_tests.ps1'
        $tokens = $null; $parseErrors = $null
        $ast = [System.Management.Automation.Language.Parser]::ParseFile($runTests, [ref]$tokens, [ref]$parseErrors)
        if ($parseErrors.Count -gt 0) { throw "Cannot parse $runTests" }
        $assign = $ast.Find({ param($n) $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq '$pendingSteps' }, $true)
        if (-not $assign) { throw "`$pendingSteps not found in $runTests" }
        $allSteps = @($assign.Right.FindAll({ param($n) $n -is [System.Management.Automation.Language.StringConstantExpressionAst] }, $true) | ForEach-Object { $_.Value })
        $steps = @($allSteps | Where-Object { $_ -notmatch '^tests[\\/]' -and $_ -notmatch '--dry-run' })
        if ($steps.Count -eq 0) { throw 'No steps left after filtering $pendingSteps.' }
        foreach ($s in $steps) {
            $f = Join-Path $root (($s -split ' ')[0])
            if (-not (Test-Path $f)) { throw "Step file missing: $f" }
        }
        Write-Log ("Steps ({0}, from tests\run_tests.ps1; skipped: {1}):" -f $steps.Count, ((@($allSteps | Where-Object { $steps -notcontains $_ }) -join ', ')))
        $i = 0; foreach ($s in $steps) { $i++; Write-Log "  $i. $s" }

        $env:MIPRO_DB_NAME = $targetDb
        if ($Mode -eq 'apply') {
            # live backups go to storage\backups (never a test override)
            Remove-Item Env:MIPRO_BACKUP_DIR -ErrorAction SilentlyContinue

            # --- (1a) BackupService backup + its restore test
            Write-Log "=== (1) backup of $targetDb (BackupService createBackup + verifyRestore) ==="
            $bk = Invoke-PhaseBackup
            $backupFile = $bk.file
            $state.backup = [ordered]@{ file = $backupFile; sha256 = $bk.sha256; verify_report = $bk.verify_report }
            if (-not $bk.ok -or $bk.db -ne $targetDb) {
                $state.result = 'ABORTED: backup or restore test failed - nothing was applied'
                throw "Backup/restore verification failed (exit $($bk.code)). Nothing was applied."
            }
            Write-Log "BackupService backup OK: $backupFile"
            # --- (1b) byte-exact dump + restore + row counts (taken after the BackupService rows are written)
            $dump = Invoke-DumpCheck $liveDb
            $state.dump = [ordered]@{ ok = $dump.ok; file = $dump.file; sha256 = $dump.sha256; check_db = $dump.check_db; detail = $dump.detail }
            if (-not $dump.ok) {
                $state.result = 'ABORTED: mysqldump restore check failed - nothing was applied'
                throw "Dump check failed: $($dump.detail). Nothing was applied."
            }
            $dumpFile = $dump.file
        } else {
            # --- dump check, then the rehearsal clone is loaded from that same verified file
            $dump = Invoke-DumpCheck $liveDb
            $state.dump = [ordered]@{ ok = $dump.ok; file = $dump.file; sha256 = $dump.sha256; check_db = $dump.check_db; detail = $dump.detail }
            if (-not $dump.ok) { throw "Dump check failed: $($dump.detail)" }
            Import-DumpInto $targetDb $dump
            $state.cloned_at = Get-Now
            Write-Log "Loaded $targetDb from the verified dump at $($state.cloned_at) (row counts equal)"
        }

        # --- (2) snapshot BEFORE
        $snapBefore = Join-Path $reportsDir "phase1_step9_${Mode}_before_snapshot.md"
        $snapAfter  = Join-Path $reportsDir "phase1_step9_${Mode}_after_snapshot.md"
        Write-Log "=== (2) snapshot BEFORE on $targetDb ==="
        $r = Invoke-Logged $php @((Join-Path $root 'scripts\phase_snapshot.php'), "step9 $Mode before", $snapBefore)
        if ($r.Code -ne 0) { $state.result = 'ABORTED: snapshot BEFORE failed - nothing was applied'; throw 'Snapshot BEFORE failed. Nothing was applied.' }

        # --- (3) the steps, in order; stop on the first failure
        Write-Log "=== (3) steps on $targetDb ==="
        $failedStep = $null
        $stepsStarted = $true
        $n = 0
        foreach ($step in $steps) {
            $n++
            $parts = $step -split ' '
            Write-Log "--- step $n/$($steps.Count): $step ---"
            $sw = [System.Diagnostics.Stopwatch]::StartNew()
            $r = Invoke-Logged $php (@((Join-Path $root $parts[0])) + @($parts | Select-Object -Skip 1))
            $sw.Stop()
            $summary = ($r.Lines | Where-Object { $_ -match '^(APPLIED|IMPORTED|DRY-RUN|FAIL)' } | Select-Object -Last 1)
            $report = ''
            $rl = $r.Lines | Where-Object { $_ -match '^report: (.+)$' } | Select-Object -Last 1
            if ($rl -and $rl -match '^report: (.+)$') {
                $report = $Matches[1].Trim()
                # the step reports belong in docs\reports
                if ((Test-Path $report) -and ((Split-Path -Parent (Resolve-Path $report).Path) -ne (Resolve-Path $reportsDir).Path)) {
                    Copy-Item $report $reportsDir -Force
                    $report = Join-Path $reportsDir (Split-Path -Leaf $report)
                }
                if (Test-Path $report) { $report = (Resolve-Path $report).Path } else { Write-Log "WARNING: step report not found: $report" }
            }
            $state.steps += [ordered]@{ step = $step; exit = $r.Code; seconds = [math]::Round($sw.Elapsed.TotalSeconds, 1); summary = "$summary"; report = $report }
            Write-Log "--- step $n EXIT $($r.Code) ($([math]::Round($sw.Elapsed.TotalSeconds, 1))s)$(if ($report) { " report: $report" }) ---"
            if ($r.Code -ne 0) { $failedStep = $step; break }
        }
        foreach ($s in ($steps | Select-Object -Skip $state.steps.Count)) { $state.steps += [ordered]@{ step = $s; exit = 'not run'; seconds = ''; summary = ''; report = '' } }

        # --- (4) snapshot AFTER (also after a failure: shows what the steps that ran changed)
        Write-Log "=== (4) snapshot AFTER on $targetDb ==="
        $r = Invoke-Logged $php @((Join-Path $root 'scripts\phase_snapshot.php'), "step9 $Mode after", $snapAfter)
        $snapOk = ($r.Code -eq 0)

        if ($failedStep) {
            $state.result = "FAILED at $failedStep - the steps before it were applied"
            $exitCode = 1
        } elseif (-not $snapOk) {
            $state.result = 'steps OK, snapshot AFTER failed'
            $exitCode = 1
        } else {
            $state.result = 'OK - every step exited 0'
            $exitCode = 0
        }
        $state.finished_at = Get-Now

        # --- (5) before/after report
        if ($snapOk) {
            $stepsJson = Join-Path $root "storage\logs\phase1_step9_${Mode}_steps.json"
            [System.IO.File]::WriteAllText($stepsJson, ($state | ConvertTo-Json -Depth 5), $utf8)
            $out = Join-Path $reportsDir "phase1_step9_$Mode.md"
            Write-Log "=== (5) report ==="
            $r = Invoke-Logged $php @((Join-Path $root 'scripts\phase_compare.php'), 'compare', $snapBefore, $snapAfter, $stepsJson, $out)
            if ($r.Code -ne 0) { Write-Log 'WARNING: writing the before/after report failed.'; $exitCode = 1 }
        }
        Write-Log "RESULT: $($state.result)"
    }
} catch {
    Write-Log "ERROR: $($_.Exception.Message)"
    $exitCode = 1
} finally {
    if ($Mode -eq 'apply' -and $exitCode -ne 0 -and $stepsStarted) {
        Write-Log ''
        Write-Log "LIVE DB $liveDb may be partially changed. Backups taken before any step:"
        Write-Log "  mysqldump (byte-exact, restore-checked): $dumpFile"
        Write-Log "  BackupService: $backupFile"
        Write-Log 'Restore (cmd.exe; recreates the DB so tables created by the steps, e.g. olap_*, are removed too):'
        Write-Log "  `"$mysqlBin\mysql.exe`" $authStr -e `"DROP DATABASE ``$liveDb``; CREATE DATABASE ``$liveDb`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`""
        Write-Log "  `"$mysqlBin\mysql.exe`" $authStr --default-character-set=utf8mb4 $liveDb < `"$dumpFile`""
        Write-Log "Then: php scripts\phase_snapshot.php restored  (compare with docs\reports\phase1_step9_apply_before_snapshot.md)"
    }
    if ($Mode -eq 'rehearsal' -and -not $DumpCheckOnly) { Write-Log "Rehearsal DB $rehearsalDb kept for inspection." }
    if ($null -ne $savedDbName) { $env:MIPRO_DB_NAME = $savedDbName } else { Remove-Item Env:MIPRO_DB_NAME -ErrorAction SilentlyContinue }
    if ($null -ne $savedBackupDir) { $env:MIPRO_BACKUP_DIR = $savedBackupDir }
    Write-Log "=== EXIT $exitCode ==="
    $logWriter.Dispose()
}
exit $exitCode
