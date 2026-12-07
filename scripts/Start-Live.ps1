# MI PRO - (Re)start the live server on 127.0.0.1:8085 from the runtime copy D:\mi-pro\_workspace\live (RN-016 item 2).
#
# The live copy is a git worktree of D:\mi-pro checked out (detached) at a tested commit. Its runtime folders
# storage\uploads, backups, logs, reports, test_backups are NTFS junctions to D:\mi-pro\storage\..., so uploads,
# backups and logs stay in ONE place. Development and tests stay on D:\mi-pro (tests: port 8086, DB mipro_test).
#
# What it does:
#   1. Checks the live copy looks runnable (public\index.php, config\config.php, storage\logs).
#   2. Stops whatever php.exe listens on the port (refuses if the listener is not php.exe).
#   3. Starts php -S 127.0.0.1:<Port> -t <Live>\public <Live>\public\index.php, detached (via WMI, so it survives
#      the shell that started it, and gets a clean environment: no MIPRO_DB_NAME etc. leaking from a test shell).
#      stderr (access log) -> storage\logs\server_8085.log, stdout -> storage\logs\server_8085.out.log (appended).
#   4. Verifies /login returns 200 and the listener is a php.exe whose command line points at the live copy.
#
#   -StopOnly: step 1 only (the php.exe listener stopped, nothing started) - scripts\apply_batch.ps1 -Mode apply stops
#   live this way before its backup and starts it again with this script (without -StopOnly) after the apply.
#
# Usage: powershell -ExecutionPolicy Bypass -File scripts\Start-Live.ps1 [-LiveRoot D:\mi-pro\_workspace\live] [-Port 8085] [-StopOnly]
param(
    [string]$LiveRoot = 'D:\mi-pro\_workspace\live',
    [int]$Port = 8085,
    [string]$Php = 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe',
    [switch]$StopOnly
)
$ErrorActionPreference = 'Stop'

function Fail([string]$msg) { Write-Host "START-LIVE FAILED: $msg"; exit 1 }

$LiveRoot = (Resolve-Path -LiteralPath $LiveRoot).Path.TrimEnd('\')
$publicDir = Join-Path $LiveRoot 'public'
$router    = Join-Path $publicDir 'index.php'
$logDir    = Join-Path $LiveRoot 'storage\logs'
foreach ($p in @($router, (Join-Path $LiveRoot 'config\config.php'), $logDir, $Php)) {
    if (-not (Test-Path -LiteralPath $p)) { Fail "missing $p" }
}

# 1) Stop the current listener (php.exe only).
$listeners = @(Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue |
    Select-Object -ExpandProperty OwningProcess -Unique)
foreach ($procId in $listeners) {
    $proc = Get-CimInstance Win32_Process -Filter "ProcessId=$procId"
    if ($null -eq $proc) { continue }
    if ($proc.Name -ne 'php.exe') { Fail "port $Port is held by $($proc.Name) (pid $procId), not php.exe - not touching it" }
    Write-Host "Stopping pid $procId : $($proc.CommandLine)"
    Stop-Process -Id $procId -Force
}
$deadline = (Get-Date).AddSeconds(15)
while (@(Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue).Count -gt 0) {
    if ((Get-Date) -gt $deadline) { Fail "port $Port still in use after stopping the old server" }
    Start-Sleep -Milliseconds 300
}
if ($StopOnly) {
    Write-Host "LIVE STOPPED: nothing listens on 127.0.0.1:$Port (stopped $($listeners.Count) php.exe)"
    exit 0
}

# 2) Start detached from the live copy (absolute paths, so the command line itself shows which copy is served).
$outLog = Join-Path $logDir "server_$Port.out.log"
$errLog = Join-Path $logDir "server_$Port.log"
$cmdLine = 'cmd.exe /c ""' + $Php + '" -S 127.0.0.1:' + $Port + ' -t "' + $publicDir + '" "' + $router + '" >> "' + $outLog + '" 2>> "' + $errLog + '""'
$res = Invoke-CimMethod -ClassName Win32_Process -MethodName Create -Arguments @{ CommandLine = $cmdLine; CurrentDirectory = $LiveRoot }
if ($res.ReturnValue -ne 0) { Fail "Win32_Process.Create returned $($res.ReturnValue)" }

# 3) Verify.
$status = 0
$deadline = (Get-Date).AddSeconds(20)
while ((Get-Date) -lt $deadline) {
    try {
        $r = Invoke-WebRequest -Uri "http://127.0.0.1:$Port/login" -UseBasicParsing -TimeoutSec 5
        $status = [int]$r.StatusCode
        if ($status -eq 200) { break }
    } catch { Start-Sleep -Milliseconds 500 }
}
if ($status -ne 200) { Fail "/login did not return 200 (last status $status)" }

$owner = @(Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue | Select-Object -ExpandProperty OwningProcess -Unique)
if ($owner.Count -ne 1) { Fail "expected one listener on $Port, found $($owner.Count)" }
$proc = Get-CimInstance Win32_Process -Filter "ProcessId=$($owner[0])"
if ($proc.Name -ne 'php.exe' -or $proc.CommandLine -notlike "*$router*") {
    Fail "listener pid $($owner[0]) is not php serving $router : $($proc.CommandLine)"
}
$liveCommit = (& git -C $LiveRoot rev-parse HEAD).Trim()
Write-Host "LIVE OK: http://127.0.0.1:$Port/login 200 | pid $($proc.ProcessId) | root $LiveRoot | commit $liveCommit"
exit 0
