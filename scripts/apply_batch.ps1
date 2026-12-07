# MI PRO - apply one batch of data steps (RN-048 / RN-050). Generalised from scripts\apply_phase1.ps1; the shared
# helpers (log, dump check, clone load, BackupService backup) live in scripts\lib\apply_common.ps1 (one definition).
#
# Batch 1, in order:
#   1. backup + restore test of the target DB (BackupService createBackup + verifyRestore, scripts\phase_compare.php backup)
#   2. snapshot BEFORE (scripts\phase_snapshot.php)
#   3. migration 015 (trench-row source columns + archive ext_key)
#   4. migration 016 (RN-037 link external rows, 2021 price 901210000, rules V-44 / V-45)
#   5. scripts\import_horus_review.php for order 262089911 from the reader's review file (read only, never moved;
#      its SHA-256 must be the reviewed one)
#   6. scripts\recalc_all.php --apply (its gates decide: approved orders unchanged, every change above +-30 % has a
#      reason from -Reasons; a failed gate rolls the recalculation back and the batch exits with its code 3 / 4)
#   7. snapshot AFTER
#   8. report docs\reports\batch1_<db>_<mode>.md (before / after, orders 172 and 74, each step, recalc gates, the stored
#      findings of 172 and 74 after the run)
#
#   dryrun : the target is mipro_preapply = a FRESH copy of mi_pro: byte-exact mysqldump of mi_pro (read only) restored
#            into the check schema and compared table by table, then mipro_preapply loaded from that same verified file.
#            Every step runs on mipro_preapply (never on mi_pro). Backups of the copy go to storage\backups\batch_dryrun
#            (MIPRO_BACKUP_DIR), apart from the live backups. mipro_preapply is kept for inspection.
#   apply  : LIVE mi_pro. Needs -Confirm "APPLY-MI_PRO" (exact). (1) BackupService backup + restore test, then the dump
#            check - any failure aborts before a change; then the steps; on a failure the restore commands are printed.
#            Do not run it while the test suite runs (both use the mi_pro_restore_verify / check schemas).
#
# Usage: powershell -ExecutionPolicy Bypass -File scripts\apply_batch.ps1 -Batch 1 -Mode dryrun [-Reasons <json file>]
#        powershell -ExecutionPolicy Bypass -File scripts\apply_batch.ps1 -Batch 1 -Mode apply -Confirm "APPLY-MI_PRO"
# Output also goes to storage\logs\batch<N>_<mode>.log (UTF-8). Exit 0 = every step and gate passed; 3 / 4 = a recalc
# gate failed (see the report); 1 = failure.
param(
    [ValidateSet('1')]
    [string]$Batch,
    [ValidateSet('dryrun', 'apply')]
    [string]$Mode,
    [string]$Confirm = '',
    [string]$Reasons = '',
    [string]$HorusFile = 'C:\Users\ibrha\Downloads\HORUS-262089911-review (1).json'
)

$ErrorActionPreference = 'Stop'
$root     = Split-Path -Parent $PSScriptRoot
$php      = 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe'
$mysqlBin = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin'
$liveDb   = 'mi_pro'
$copyDb   = 'mipro_preapply'
$checkDb  = 'mipro_restore_check'
$dbUser   = if ($env:MIPRO_DB_USER) { $env:MIPRO_DB_USER } else { 'root' }
$auth     = @('-u', $dbUser)
if ($env:MIPRO_DB_PASS) { $auth += "-p$($env:MIPRO_DB_PASS)" }
$authStr  = $auth -join ' '
$confirmText = 'APPLY-MI_PRO'
# batch 1: the reviewed reader file (tests\fixtures\horus\262089911_rev2455.json has the same SHA-256)
$horusWo  = '262089911'
$horusSha = '7c68cf1e3825bdc19c25312b22ddf2841bc33e9e3cef7d7895f2f63118318f2d'

if (-not $Batch) { throw 'Choose -Batch 1.' }
if (-not $Mode) { throw 'Choose -Mode dryrun or -Mode apply.' }
if ($Mode -eq 'apply' -and $Confirm -cne $confirmText) {
    throw "Refused: apply mode changes the LIVE database $liveDb. Re-run with -Confirm `"$confirmText`" (exact text)."
}
$targetDb = if ($Mode -eq 'apply') { $liveDb } else { $copyDb }
if ($Mode -eq 'dryrun' -and $targetDb -eq $liveDb) { throw 'The dry-run target must not be the live DB.' }
if ($checkDb -eq $liveDb -or $checkDb -eq $targetDb) { throw 'The restore-check schema must be its own schema.' }
if ($Reasons -ne '' -and -not (Test-Path $Reasons)) { throw "Reasons file not found: $Reasons" }

$logFile = Join-Path $root "storage\logs\batch${Batch}_$Mode.log"
New-Item -ItemType Directory -Force (Split-Path $logFile) | Out-Null
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
$utf8 = New-Object System.Text.UTF8Encoding($false)
$logStream = New-Object System.IO.FileStream($logFile, [System.IO.FileMode]::Create, [System.IO.FileAccess]::Write, [System.IO.FileShare]::ReadWrite)
$logWriter = New-Object System.IO.StreamWriter($logStream, $utf8)
$logWriter.AutoFlush = $true
. (Join-Path $PSScriptRoot 'lib\apply_common.ps1')

$reportsDir = Join-Path $root 'docs\reports'
New-Item -ItemType Directory -Force $reportsDir | Out-Null
$dbTag = $targetDb.ToLower()
$state = [ordered]@{
    mode = $Mode; db = $targetDb; source_db = $liveDb; cloned_at = $null
    title = $(if ($Mode -eq 'apply') { "Batch $Batch - apply on the live DB" } else { "Batch $Batch - dry run on a fresh copy of the live DB ($copyDb)" })
    steps_source = "Batch $Batch steps (scripts\apply_batch.ps1): migration 015, migration 016, import_horus_review $horusWo, recalc_all."
    focus_orders = @(172, 74)
    started_at = (Get-Now); finished_at = $null; result = 'RUNNING'
    log = $logFile; backup = $null; dump = $null; steps = @(); notes = @()
}
Write-Log "MI PRO batch $Batch - mode=$Mode target=$targetDb $($state.started_at)"

$savedDbName = $env:MIPRO_DB_NAME
$savedBackupDir = $env:MIPRO_BACKUP_DIR
$exitCode = 1
$backupFile = $null
$dumpFile = $null
$stepsStarted = $false
try {
    # --- the reader's review file: read only, its content must be the reviewed one
    if (-not (Test-Path -LiteralPath $HorusFile)) { throw "Review file not found: $HorusFile" }
    $fileSha = (Get-FileHash -Algorithm SHA256 -LiteralPath $HorusFile).Hash.ToLower()
    if ($fileSha -ne $horusSha) { throw "Review file SHA-256 $fileSha is not the reviewed $horusSha - nothing was run." }
    Write-Log "Review file OK (read only): $HorusFile sha256=$fileSha"

    if ($Mode -eq 'apply') {
        Remove-Item Env:MIPRO_BACKUP_DIR -ErrorAction SilentlyContinue   # live backups go to storage\backups
    } else {
        $dryBackupDir = Join-Path $root 'storage\backups\batch_dryrun'
        New-Item -ItemType Directory -Force $dryBackupDir | Out-Null
        $env:MIPRO_BACKUP_DIR = $dryBackupDir
        # --- a fresh copy of mi_pro: verified dump (mi_pro only read), then mipro_preapply loaded from that same file
        $dump = Invoke-DumpCheck $liveDb "batch${Batch}_dryrun"
        $state.dump = [ordered]@{ ok = $dump.ok; file = $dump.file; sha256 = $dump.sha256; check_db = $dump.check_db; detail = $dump.detail }
        if (-not $dump.ok) { throw "Dump check failed: $($dump.detail)" }
        Import-DumpInto $targetDb $dump
        $state.cloned_at = Get-Now
    }
    $env:MIPRO_DB_NAME = $targetDb

    # --- (1) backup + restore test of the target
    Write-Log "=== (1) backup of $targetDb (BackupService createBackup + verifyRestore) ==="
    $bk = Invoke-PhaseBackup "batch $Batch ($Mode)"
    $backupFile = $bk.file
    $state.backup = [ordered]@{ file = $backupFile; sha256 = $bk.sha256; verify_report = $bk.verify_report }
    if (-not $bk.ok -or $bk.db -ne $targetDb) {
        $state.result = 'ABORTED: backup or restore test failed - nothing was applied'
        throw "Backup/restore verification failed (exit $($bk.code)). Nothing was applied."
    }
    Write-Log "BackupService backup OK: $backupFile"
    if ($Mode -eq 'apply') {
        $dump = Invoke-DumpCheck $liveDb "batch${Batch}_apply"
        $state.dump = [ordered]@{ ok = $dump.ok; file = $dump.file; sha256 = $dump.sha256; check_db = $dump.check_db; detail = $dump.detail }
        if (-not $dump.ok) {
            $state.result = 'ABORTED: mysqldump restore check failed - nothing was applied'
            throw "Dump check failed: $($dump.detail). Nothing was applied."
        }
        $dumpFile = $dump.file
    }

    # --- (2) snapshot BEFORE
    $snapBefore = Join-Path $reportsDir "batch${Batch}_${dbTag}_${Mode}_before_snapshot.md"
    $snapAfter  = Join-Path $reportsDir "batch${Batch}_${dbTag}_${Mode}_after_snapshot.md"
    Write-Log "=== (2) snapshot BEFORE on $targetDb ==="
    $r = Invoke-Logged $php @((Join-Path $root 'scripts\phase_snapshot.php'), "batch $Batch $Mode before", $snapBefore)
    if ($r.Code -ne 0) { $state.result = 'ABORTED: snapshot BEFORE failed - nothing was applied'; throw 'Snapshot BEFORE failed. Nothing was applied.' }

    # --- (3..6) the steps, in order; stop on the first failure
    $recalcLabel = "batch${Batch}_${dbTag}_${Mode}"
    $recalcArgs = @('--apply', "--db=$targetDb", "--confirm=$confirmText", "--backup-verified=$backupFile", "--label=$recalcLabel")
    if ($Reasons -ne '') { $recalcArgs += "--reasons=$Reasons" }
    $steps = @(
        @{ name = 'migration 015'; file = 'database\migrations\015_trench_row_source.php'; args = @() },
        @{ name = 'migration 016'; file = 'database\migrations\016_rn037_link_external_rows.php'; args = @() },
        @{ name = "import_horus_review $horusWo"; file = 'scripts\import_horus_review.php'; args = @("--file=$HorusFile", "--wo=$horusWo", "--db=$targetDb", '--apply', "--confirm=$confirmText", "--backup-verified=$backupFile", "--report-dir=$reportsDir") },
        @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
    )
    Write-Log "=== (3..6) steps on $targetDb ==="
    $failedStep = $null
    $gateCode = 0
    $stepsStarted = $true
    $n = 0
    foreach ($step in $steps) {
        $n++
        Write-Log "--- step $n/$($steps.Count): $($step.name) ---"
        $sw = [System.Diagnostics.Stopwatch]::StartNew()
        $r = Invoke-Logged $php (@((Join-Path $root $step.file)) + $step.args)
        $sw.Stop()
        $summary = ($r.Lines | Where-Object { $_ -match '^(APPLIED|IMPORTED|DRY-RUN|RECALC|REFUSED|FAIL)' } | Select-Object -Last 1)
        $report = ''
        $rl = $r.Lines | Where-Object { $_ -match '^report: (.+)$' } | Select-Object -Last 1
        if ($rl -and $rl -match '^report: (.+)$') {
            $report = $Matches[1].Trim()
            if (Test-Path $report) { $report = (Resolve-Path $report).Path } else { Write-Log "WARNING: step report not found: $report" }
        }
        $state.steps += [ordered]@{ step = $step.name; exit = $r.Code; seconds = [math]::Round($sw.Elapsed.TotalSeconds, 1); summary = "$summary"; report = $report }
        Write-Log "--- step $n EXIT $($r.Code) ($([math]::Round($sw.Elapsed.TotalSeconds, 1))s)$(if ($report) { " report: $report" }) ---"
        if ($step.name -eq 'recalc_all') {
            $state.notes += "- recalc_all: ``$summary``"
            if ($r.Code -eq 3 -or $r.Code -eq 4) {
                $gateCode = $r.Code
                $state.notes += "- **recalc gate failed (exit $($r.Code))** - the recalculation was rolled back; the report lists the orders: ``$report``"
                continue
            }
        }
        if ($r.Code -ne 0) { $failedStep = $step.name; break }
    }
    foreach ($s in ($steps | Select-Object -Skip $state.steps.Count)) { $state.steps += [ordered]@{ step = $s.name; exit = 'not run'; seconds = ''; summary = ''; report = '' } }

    # --- (7) snapshot AFTER
    Write-Log "=== (7) snapshot AFTER on $targetDb ==="
    $r = Invoke-Logged $php @((Join-Path $root 'scripts\phase_snapshot.php'), "batch $Batch $Mode after", $snapAfter)
    $snapOk = ($r.Code -eq 0)

    # the stored findings of the focus orders after the run (code | severity | title | message)
    foreach ($fid in $state.focus_orders) {
        $w = Invoke-Logged $php @((Join-Path $root 'scripts\phase_compare.php'), 'warnings', "$fid")
        $state.notes += ''
        $state.notes += "### Findings of order #$fid after the run"
        $state.notes += ''
        $rows = @($w.Lines | Where-Object { $_ -like 'WARNING_ROW=*' } | ForEach-Object { $_.Substring(12) })
        if ($rows.Count -eq 0) { $state.notes += '- none' } else { foreach ($wr in $rows) { $state.notes += "- $wr" } }
    }

    if ($failedStep) {
        $state.result = "FAILED at $failedStep - the steps before it were applied"
        $exitCode = 1
    } elseif (-not $snapOk) {
        $state.result = 'steps OK, snapshot AFTER failed'
        $exitCode = 1
    } elseif ($gateCode -ne 0) {
        $state.result = "steps OK, recalc gate failed (exit $gateCode) - recalculation rolled back"
        $exitCode = $gateCode
    } else {
        $state.result = 'OK - every step exited 0 and the recalc gates passed'
        $exitCode = 0
    }
    $state.finished_at = Get-Now

    # --- (8) before/after report
    if ($snapOk) {
        $stepsJson = Join-Path $root "storage\logs\batch${Batch}_${Mode}_steps.json"
        [System.IO.File]::WriteAllText($stepsJson, ($state | ConvertTo-Json -Depth 5), $utf8)
        $out = Join-Path $reportsDir "batch${Batch}_${dbTag}_$Mode.md"
        Write-Log "=== (8) report ==="
        $r = Invoke-Logged $php @((Join-Path $root 'scripts\phase_compare.php'), 'compare', $snapBefore, $snapAfter, $stepsJson, $out)
        if ($r.Code -ne 0) { Write-Log 'WARNING: writing the before/after report failed.'; $exitCode = 1 }
    }
    Write-Log "RESULT: $($state.result)"
} catch {
    Write-Log "ERROR: $($_.Exception.Message)"
    $exitCode = 1
} finally {
    if ($Mode -eq 'apply' -and $exitCode -eq 1 -and $stepsStarted) {
        Write-Log ''
        Write-Log "LIVE DB $liveDb may be partially changed. Backups taken before any step:"
        Write-Log "  mysqldump (byte-exact, restore-checked): $dumpFile"
        Write-Log "  BackupService: $backupFile"
        Write-Log 'Restore (cmd.exe; recreates the DB):'
        Write-Log "  `"$mysqlBin\mysql.exe`" $authStr -e `"DROP DATABASE ``$liveDb``; CREATE DATABASE ``$liveDb`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`""
        Write-Log "  `"$mysqlBin\mysql.exe`" $authStr --default-character-set=utf8mb4 $liveDb < `"$dumpFile`""
    }
    if ($Mode -eq 'dryrun') { Write-Log "Dry-run DB $copyDb kept for inspection." }
    if ($null -ne $savedDbName) { $env:MIPRO_DB_NAME = $savedDbName } else { Remove-Item Env:MIPRO_DB_NAME -ErrorAction SilentlyContinue }
    if ($null -ne $savedBackupDir) { $env:MIPRO_BACKUP_DIR = $savedBackupDir } else { Remove-Item Env:MIPRO_BACKUP_DIR -ErrorAction SilentlyContinue }
    Write-Log "=== EXIT $exitCode ==="
    $logWriter.Dispose()
}
exit $exitCode
