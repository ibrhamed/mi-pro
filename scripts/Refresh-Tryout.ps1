# MI PRO - the owner's TRYOUT copy (docs/PLAN_FINISH_2026-12-08.md, principle B-1): a fresh copy of mi_pro served on
# http://127.0.0.1:8087, so every "let me try this" click happens there and never on live (127.0.0.1:8085).
# Ports: 8085 live, 8086 tests (tests\run_tests.ps1), 8087 tryout (this script), 8089 post-deploy check.
#
# mi_pro is only READ. Steps:
#   0. Refuses any target database but mipro_tryout (exit 2) before anything else runs.
#   1. mysqldump mi_pro --single-transaction (read only) -> storage\tryout_backups\mi_pro_for_tryout.sql. The row counts of
#      mi_pro before and after the dump must be equal (live may be in use: up to 3 tries).
#   2. mipro_tryout recreated from that file: DROP + CREATE + import (Import-DumpInto of scripts\lib\apply_common.ps1),
#      then its row counts must equal mi_pro's at dump time.
#   3. Attachments COPIED: <CodeRoot>\storage\uploads -> storage\tryout_uploads (robocopy /E: new and changed files, never
#      purges). The tryout server reads and writes only that copy (MIPRO_UPLOADS_DIR, also where the drawing reader
#      saves its results) and backs up into storage\tryout_backups (MIPRO_BACKUP_DIR) - never the real folders.
#   4. Stops the php.exe listening on 8087 (refuses if another program holds it) and starts
#      php -S 127.0.0.1:8087 -t <CodeRoot>\public detached (WMI, like scripts\Start-Live.ps1). Its parent is a hidden
#      powershell whose command line sets $env:MIPRO_DB_NAME='mipro_tryout' (+ uploads / backups / banner variables):
#      scripts\apply_batch.ps1 reads exactly that command line to know the :8087 server is not on mi_pro.
#   5. Verifies /login 200, the listener, the parent's MIPRO_DB_NAME, and reports whether the orange banner
#      (MIPRO_ENV_LABEL, templates\layout.php + login.php) shows - the code root must contain Helpers::envBanner
#      (the live copy gets it with the next deploy).
#
# Log: storage\logs\tryout_refresh.log (this script), storage\logs\server_8087*.log (the server).
# Usage: powershell -ExecutionPolicy Bypass -File scripts\Refresh-Tryout.ps1 [-CodeRoot D:\mi-pro\_workspace\live] [-OpenBrowser]
#   -OpenBrowser : open http://127.0.0.1:8087/ when ready (the desktop shortcut "MI PRO tryout" uses it).
param(
    [string]$TargetDb = 'mipro_tryout',
    [string]$CodeRoot = 'D:\mi-pro\_workspace\live',
    [switch]$OpenBrowser
)
$ErrorActionPreference = 'Stop'

# 0) The only database this script may create, drop or load. Checked before anything else (no DB, no files touched).
$tryoutDb = 'mipro_tryout'
if ($TargetDb -cne $tryoutDb) {
    Write-Host "REFRESH-TRYOUT REFUSED: target database '$TargetDb' - only '$tryoutDb' is allowed (mi_pro is never written)."
    exit 2
}

$Port     = 8087   # fixed on purpose: never 8085 (live), 8086 (tests) or 8089 (post-deploy check)
$sourceDb = 'mi_pro'
$root     = Split-Path -Parent $PSScriptRoot
$php      = 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe'
$mysqlBin = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin'
$checkDb  = $tryoutDb   # apply_common.ps1 expects it; Invoke-DumpCheck (which uses it) is not called here
$dbUser   = if ($env:MIPRO_DB_USER) { $env:MIPRO_DB_USER } else { 'root' }
$auth     = @('-u', $dbUser)
if ($env:MIPRO_DB_PASS) { $auth += "-p$($env:MIPRO_DB_PASS)" }
$authStr  = $auth -join ' '

$dataRoot      = 'D:\mi-pro\storage'
$tryoutUploads = Join-Path $dataRoot 'tryout_uploads'
$tryoutBackups = Join-Path $dataRoot 'tryout_backups'
$logDir        = Join-Path $dataRoot 'logs'
$dumpFile      = Join-Path $tryoutBackups 'mi_pro_for_tryout.sql'
foreach ($d in @($tryoutUploads, $tryoutBackups, $logDir)) { New-Item -ItemType Directory -Force $d | Out-Null }

$logWriter = New-Object System.IO.StreamWriter((Join-Path $logDir 'tryout_refresh.log'), $true, (New-Object System.Text.UTF8Encoding($false)))
$logWriter.AutoFlush = $true
. (Join-Path $PSScriptRoot 'lib\apply_common.ps1')

function Fail([string]$msg) { Write-Log "REFRESH-TRYOUT FAILED: $msg"; $logWriter.Close(); exit 1 }

try {
    Write-Log "=== Refresh-Tryout $(Get-Now): $sourceDb (read only) -> $tryoutDb, code $CodeRoot, port $Port ==="
    $CodeRoot  = (Resolve-Path -LiteralPath $CodeRoot).Path.TrimEnd('\')
    $publicDir = Join-Path $CodeRoot 'public'
    $router    = Join-Path $publicDir 'index.php'
    $srcUploads = Join-Path $CodeRoot 'storage\uploads'
    foreach ($p in @($router, (Join-Path $CodeRoot 'config\config.php'), $srcUploads, $php, "$mysqlBin\mysqldump.exe")) {
        if (-not (Test-Path -LiteralPath $p)) { Fail "missing $p" }
    }
    # the copy must be a different folder than the real attachments (resolved through the live copy's junction)
    $srcReal = (Get-Item -LiteralPath $srcUploads).Target
    $srcReal = if ($srcReal) { "$(@($srcReal)[0])" } else { (Resolve-Path -LiteralPath $srcUploads).Path }
    $norm = { param($p) ($p -replace '/', '\').TrimEnd('\').ToLower() + '\' }
    $a = & $norm $srcReal; $b = & $norm $tryoutUploads
    if ($a.StartsWith($b) -or $b.StartsWith($a)) { Fail "tryout uploads $tryoutUploads overlaps the real attachments $srcReal" }

    # 1) read-only dump of mi_pro (consistent snapshot), row counts unchanged around it
    $counts = $null
    for ($try = 1; $try -le 3 -and $null -eq $counts; $try++) {
        $before = Get-RowCounts $sourceDb
        $refreshedAt = Get-Date -Format 'yyyy-MM-dd HH:mm'
        $r = Invoke-Logged "$mysqlBin\mysqldump.exe" ($auth + @('--single-transaction', '--routines', '--triggers', '--no-tablespaces', '--default-character-set=utf8mb4', "--result-file=$dumpFile", $sourceDb))
        if ($r.Code -ne 0 -or -not (Test-Path -LiteralPath $dumpFile)) { Fail "mysqldump $sourceDb failed (exit $($r.Code))" }
        $drift = Compare-RowCounts $before (Get-RowCounts $sourceDb)
        if ($drift.Count -eq 0) { $counts = $before } else { Write-Log "try ${try}: $sourceDb changed during the dump ($($drift -join '; ')) - again" }
    }
    if ($null -eq $counts) { Fail "$sourceDb kept changing during the dump (3 tries) - try again in a minute" }
    Write-Log ("Dump of {0} at {1}: {2:N0} bytes, {3} tables, {4} rows -> {5}" -f $sourceDb, $refreshedAt, (Get-Item $dumpFile).Length, $counts.Count, (Get-RowTotal $counts), $dumpFile)

    # 2) mipro_tryout from scratch (DROP + CREATE + import), row counts checked
    if ($tryoutDb -cne 'mipro_tryout') { Fail 'internal: target is not mipro_tryout' }
    Import-DumpInto $tryoutDb @{ file = $dumpFile; counts = $counts }

    # 3) attachments: a copy (robocopy exit < 8 = success)
    Write-Log "=== copy attachments $srcUploads -> $tryoutUploads ==="
    $ErrorActionPreference = 'Continue'
    & robocopy $srcUploads $tryoutUploads /E /XJ /COPY:DAT /DCOPY:T /R:1 /W:1 /NFL /NDL /NP /NJH | ForEach-Object { if ("$_".Trim() -ne '') { Write-Log "$_" } }
    $rc = $LASTEXITCODE
    $ErrorActionPreference = 'Stop'
    if ($rc -ge 8) { Fail "copying the attachments failed (robocopy exit $rc)" }

    # 4) stop the old :8087 server (php.exe only), start the new one
    foreach ($procId in @(Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue | Select-Object -ExpandProperty OwningProcess -Unique)) {
        $proc = Get-CimInstance Win32_Process -Filter "ProcessId=$procId"
        if ($null -eq $proc) { continue }
        if ($proc.Name -ne 'php.exe') { Fail "port $Port is held by $($proc.Name) (pid $procId), not php.exe - not touching it" }
        Write-Log "Stopping pid $procId : $($proc.CommandLine)"
        Stop-Process -Id $procId -Force
    }
    $deadline = (Get-Date).AddSeconds(15)
    while (@(Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue).Count -gt 0) {
        if ((Get-Date) -gt $deadline) { Fail "port $Port still in use after stopping the old server" }
        Start-Sleep -Milliseconds 300
    }
    $outLog = Join-Path $logDir "server_$Port.out.log"
    $errLog = Join-Path $logDir "server_$Port.log"
    # the parent's command line carries the environment (WMI starts it with a clean one): readable by apply_batch.ps1
    $envSet = "`$env:MIPRO_DB_NAME='$tryoutDb'; `$env:MIPRO_UPLOADS_DIR='$tryoutUploads'; `$env:MIPRO_BACKUP_DIR='$tryoutBackups'; " +
              "`$env:MIPRO_ENV_LABEL='tryout'; `$env:MIPRO_ENV_REFRESHED_AT='$refreshedAt'; "
    $serve  = "Start-Process -FilePath '$php' -ArgumentList '-S','127.0.0.1:$Port','-t','$publicDir','$router' " +
              "-WorkingDirectory '$CodeRoot' -NoNewWindow -Wait -RedirectStandardOutput '$outLog' -RedirectStandardError '$errLog'"
    $cmdLine = 'powershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -Command "' + $envSet + $serve + '"'
    $res = Invoke-CimMethod -ClassName Win32_Process -MethodName Create -Arguments @{ CommandLine = $cmdLine; CurrentDirectory = $CodeRoot }
    if ($res.ReturnValue -ne 0) { Fail "Win32_Process.Create returned $($res.ReturnValue)" }

    # 5) verify
    $status = 0; $body = ''
    $deadline = (Get-Date).AddSeconds(30)
    while ((Get-Date) -lt $deadline) {
        try {
            $resp = Invoke-WebRequest -Uri "http://127.0.0.1:$Port/login" -UseBasicParsing -TimeoutSec 5
            $status = [int]$resp.StatusCode; $body = "$($resp.Content)"
            if ($status -eq 200) { break }
        } catch { Start-Sleep -Milliseconds 500 }
    }
    if ($status -ne 200) { Fail "/login on $Port did not return 200 (last status $status) - see $errLog" }
    $owner = @(Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue | Select-Object -ExpandProperty OwningProcess -Unique)
    if ($owner.Count -ne 1) { Fail "expected one listener on $Port, found $($owner.Count)" }
    $proc = Get-CimInstance Win32_Process -Filter "ProcessId=$($owner[0])"
    if ($proc.Name -ne 'php.exe' -or $proc.CommandLine -notlike "*$router*") { Fail "listener pid $($owner[0]) is not php serving $router : $($proc.CommandLine)" }
    $parent = Get-CimInstance Win32_Process -Filter "ProcessId=$($proc.ParentProcessId)"
    if (-not $parent -or "$($parent.CommandLine)" -notmatch "\`$env:MIPRO_DB_NAME\s*=\s*'$tryoutDb'") {
        Stop-Process -Id $proc.ProcessId -Force
        Fail "the :$Port server's parent does not set MIPRO_DB_NAME=$tryoutDb - stopped it"
    }
    $banner = $body.Contains('id="mipro-env-banner"')
    $commit = (& git -C $CodeRoot rev-parse --short HEAD 2>$null)
    Write-Log "TRYOUT OK: http://127.0.0.1:$Port/login 200 | pid $($proc.ProcessId) | DB $tryoutDb (copy of $sourceDb at $refreshedAt) | uploads $tryoutUploads | code $CodeRoot ($commit)"
    if ($banner) { Write-Log 'Banner: shown' } else { Write-Log "WARNING: no tryout banner - the code at $CodeRoot has no Helpers::envBanner yet (it comes with the next deploy). Still a separate copy: $tryoutDb + $tryoutUploads." }
    $logWriter.Close()
    if ($OpenBrowser) { Start-Process "http://127.0.0.1:$Port/" }
    exit 0
} catch {
    Fail $_.Exception.Message
}
