# MI PRO - the fixed test snapshot `mipro_golden` (plan PLAN_FINISH_2026-12-08 principle B-2): the test suites run on a
# copy of it (tests\run_tests.ps1), never on a copy of live, so a click on live cannot fail a test with fixed figures.
# Its record is tests\golden\golden.json (machine readable: dump file + SHA-256, data signature, as-of time) and one line
# per build / refresh in tests\golden\GOLDEN.md.
#
#   -Mode build   : a verified dump (-SourceDump, its SHA-256 must be -SourceSha) restored into the temporary schema
#                   mipro_golden_build, then -Steps (migrations, run like scripts\apply_batch.ps1 runs them: no args,
#                   MIPRO_DB_NAME = the temporary schema), then -Expect (order totals) checked; the result is dumped
#                   (byte-exact, restore-checked) to storage\backups\golden\ and loaded into mipro_golden. The temporary
#                   schema is dropped. Used once for the state after batch 8 (tests\golden\GOLDEN.md).
#   -Mode refresh : mipro_golden = live mi_pro now (read only: mysqldump --single-transaction, restore-checked, the same
#                   Invoke-DumpCheck as the apply runners). Only right after an apply batch (tests\run_tests.ps1
#                   -RefreshGolden calls it) - a refresh at any other time takes live clicks into the test data.
#   -Mode verify  : mipro_golden must carry the recorded data signature (rows + CHECKSUM TABLE EXTENDED of every base
#                   table). Missing or different -> reloaded from the recorded golden dump (its SHA-256 checked), then
#                   checked again. Exit 0 = OK. tests\run_tests.ps1 calls it before every run.
#   -Mode capture : a FIXED dump of live mi_pro now (read only, restore-checked) in storage\backups\golden\ - the state
#                   that migrations written for a live change made after the snapshot (tests\run_tests.ps1 $notYetLive,
#                   e.g. 033 for the 22:04:53 save on 172) are dry-run / first-applied / re-run on in the tests. Prints
#                   CAPTURE_FILE= / CAPTURE_SHA256=; put both in tests\run_tests.ps1 ($liveStateDump / $liveStateSha256)
#                   and one line in tests\golden\GOLDEN.md. mipro_golden is not touched.
#
# Usage:
#   powershell -ExecutionPolicy Bypass -File scripts\golden_snapshot.ps1 -Mode verify
#   powershell -ExecutionPolicy Bypass -File scripts\golden_snapshot.ps1 -Mode refresh -Reason "after batch 9"
#   powershell -ExecutionPolicy Bypass -File scripts\golden_snapshot.ps1 -Mode capture
#   powershell -ExecutionPolicy Bypass -File scripts\golden_snapshot.ps1 -Mode build -SourceDump <sql> -SourceSha <sha256>
#       -Steps <migration>,<migration> -Expect "172=1157761.74/78666.86;4=4573114.02" -AsOf "2026-12-08 21:23:02" -Reason <text>
# Exit 0 = OK, 1 = failure, 2 = no golden recorded yet (verify).
param(
    [ValidateSet('build', 'refresh', 'verify', 'capture')]
    [string]$Mode = 'verify',
    [string]$SourceDump = '',
    [string]$SourceSha = '',
    [string[]]$Steps = @(),
    [string]$Expect = '',
    [string]$AsOf = '',
    [string]$Reason = ''
)

$ErrorActionPreference = 'Stop'
# powershell -File passes "a,b" as one string: split it here
$Steps = @($Steps | ForEach-Object { "$_" -split ',' } | ForEach-Object { $_.Trim() } | Where-Object { $_ -ne '' })
$root     = Split-Path -Parent $PSScriptRoot
$php      = 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe'
$mysqlBin = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin'
$liveDb   = if ($env:MIPRO_LIVE_DB_NAME) { $env:MIPRO_LIVE_DB_NAME } else { 'mi_pro' }
$goldenDb = 'mipro_golden'
$buildDb  = 'mipro_golden_build'
$checkDb  = 'mipro_golden_check'   # used by Invoke-DumpCheck (apply_common.ps1); not the apply runners' check schema
$dbUser   = if ($env:MIPRO_DB_USER) { $env:MIPRO_DB_USER } else { 'root' }
$auth     = @('-u', $dbUser)
if ($env:MIPRO_DB_PASS) { $auth += "-p$($env:MIPRO_DB_PASS)" }
$authStr  = $auth -join ' '
$goldenDir  = Join-Path $root 'storage\backups\golden'
$metaFile   = Join-Path $root 'tests\golden\golden.json'
$recordFile = Join-Path $root 'tests\golden\GOLDEN.md'
$keyOrders  = @(172, 74, 4, 16, 46, 173)

foreach ($n in @($goldenDb, $buildDb, $checkDb)) {
    if ($n -eq $liveDb -or $n -eq 'mipro_test' -or $n -eq 'mipro_preapply' -or $n -eq 'mipro_livestate') { throw "Refused: $n must be its own schema." }
}

$logFile = Join-Path $root "storage\logs\golden_snapshot_$Mode.log"
New-Item -ItemType Directory -Force (Split-Path $logFile) | Out-Null
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
$utf8 = New-Object System.Text.UTF8Encoding($false)
$logStream = New-Object System.IO.FileStream($logFile, [System.IO.FileMode]::Create, [System.IO.FileAccess]::Write, [System.IO.FileShare]::ReadWrite)
$logWriter = New-Object System.IO.StreamWriter($logStream, $utf8)
$logWriter.AutoFlush = $true
. (Join-Path $PSScriptRoot 'lib\apply_common.ps1')

function Test-DbExists([string]$db) {
    $ErrorActionPreference = 'Continue'
    $v = @(& "$mysqlBin\mysql.exe" @auth -N -B -e "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$db'" 2>&1 | ForEach-Object { "$_".Trim() })
    if ($LASTEXITCODE -ne 0) { throw "MySQL query failed: $($v -join ' ')" }
    return ($v[-1] -eq '1')
}

# One read-only SQL query on $db -> its output lines (tab separated, no header).
function Invoke-Query([string]$db, [string]$sql) {
    $ErrorActionPreference = 'Continue'
    $v = @(& "$mysqlBin\mysql.exe" @auth -N -B -e $sql $db 2>&1 | ForEach-Object { "$_" })
    if ($LASTEXITCODE -ne 0) { throw "Query on $db failed: $($v -join ' ')" }
    return $v
}

# Data signature: "<rows>:<CHECKSUM TABLE EXTENDED>" of every base table (same format as tests\TableChecksums.php),
# and the SHA-256 of its sorted "table=value" lines.
function Get-GoldenSignature([string]$db) {
    $tables = @(Invoke-Query $db "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME" | Where-Object { $_ -ne '' })
    if ($tables.Count -eq 0) { throw "$db has no tables." }
    $counts = Get-RowCounts $db
    $list = ($tables | ForEach-Object { '`' + $_ + '`' }) -join ', '
    $sums = @{}
    foreach ($l in (Invoke-Query $db "CHECKSUM TABLE $list EXTENDED")) {
        $p = $l -split "`t"
        if ($p.Count -ge 2) { $sums[($p[0] -replace "^$([regex]::Escape($db))\.", '')] = $p[1] }
    }
    $sig = [ordered]@{}
    foreach ($t in ($tables | Sort-Object -CaseSensitive)) {
        if (-not $sums.ContainsKey($t) -or -not $counts.Contains($t)) { throw "Signature of $db is missing table $t." }
        $sig[$t] = "$($counts[$t]):$($sums[$t])"
    }
    $text = (($sig.Keys | ForEach-Object { "$_=$($sig[$_])" }) -join "`n")
    $sha = [BitConverter]::ToString([Security.Cryptography.SHA256]::Create().ComputeHash($utf8.GetBytes($text))).Replace('-', '').ToLower()
    return @{ map = $sig; sha256 = $sha; tables = $sig.Count; rows = (Get-RowTotal $counts) }
}

# Contractor / consultant totals of the key orders -> "id=contractor/consultant" map.
function Get-KeyTotals([string]$db) {
    $h = [ordered]@{}
    foreach ($l in (Invoke-Query $db "SELECT id, contractor_total, consultant_total FROM work_orders WHERE id IN ($($keyOrders -join ',')) ORDER BY FIELD(id, $($keyOrders -join ','))")) {
        $p = $l -split "`t"
        if ($p.Count -ge 3) { $h["$($p[0])"] = "$($p[1])/$($p[2])" }
    }
    return $h
}

function Get-AuditMaxId([string]$db) { return [long](@(Invoke-Query $db 'SELECT COALESCE(MAX(id), 0) FROM audit_events')[-1]) }

function Write-GoldenRecord($meta, [string]$modeText) {
    New-Item -ItemType Directory -Force (Split-Path $metaFile) | Out-Null
    [System.IO.File]::WriteAllText($metaFile, ($meta | ConvertTo-Json -Depth 5) + "`n", $utf8)
    $figs = ($keyOrders | ForEach-Object { $v = $meta.key_totals["$_"]; "#$_ $v" }) -join '; '
    $line = "| $($meta.built_at) | $modeText | $($meta.as_of) | ``$([IO.Path]::GetFileName($meta.golden_dump.file))`` | ``$($meta.golden_dump.sha256)`` | ``$($meta.signature_sha256)`` | $($meta.tables) / $($meta.rows) | $($meta.audit_max_id) | $figs | $($meta.reason) |"
    if (-not (Test-Path -LiteralPath $recordFile)) { throw "Missing $recordFile (its header and record table come with the repository)." }
    [System.IO.File]::AppendAllText($recordFile, $line + "`n", $utf8)
    Write-Log "Recorded: $metaFile + one line in $recordFile"
}

# mipro_golden (re)loaded from a verified dump object (Invoke-DumpCheck) -> golden.json + GOLDEN.md line.
function Publish-Golden($dump, [string]$asOf, [string]$modeText, $source) {
    Import-DumpInto $goldenDb $dump
    $sig = Get-GoldenSignature $goldenDb
    $meta = [ordered]@{
        db = $goldenDb
        built_at = (Get-Now)
        mode = $Mode
        as_of = $asOf
        reason = $Reason
        source = $source
        golden_dump = [ordered]@{ file = $dump.file; sha256 = $dump.sha256 }
        tables = $sig.tables
        rows = $sig.rows
        audit_max_id = (Get-AuditMaxId $goldenDb)
        key_totals = (Get-KeyTotals $goldenDb)
        signature_sha256 = $sig.sha256
        signature = $sig.map
    }
    Write-GoldenRecord $meta $modeText
    Write-Log "GOLDEN $($Mode.ToUpper()) OK: $goldenDb signature $($sig.sha256) ($($sig.tables) tables / $($sig.rows) rows), as of $asOf"
}

$exit = 1
try {
    Write-Log "MI PRO golden snapshot - mode=$Mode $(Get-Now)"
    New-Item -ItemType Directory -Force $goldenDir | Out-Null
    if ($Mode -eq 'build') {
        if (-not (Test-Path -LiteralPath $SourceDump)) { throw "Source dump not found: $SourceDump" }
        $srcSha = (Get-FileHash -Algorithm SHA256 -LiteralPath $SourceDump).Hash.ToLower()
        if ($SourceSha -eq '' -or $srcSha -ne $SourceSha.ToLower()) { throw "Source dump SHA-256 $srcSha is not the given -SourceSha '$SourceSha'." }
        Write-Log "Source dump OK: $SourceDump sha256=$srcSha"
        $r = Invoke-Logged "$mysqlBin\mysql.exe" ($auth + @('-e', "DROP DATABASE IF EXISTS ``$buildDb``; CREATE DATABASE ``$buildDb`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"))
        if ($r.Code -ne 0) { throw "Could not create $buildDb." }
        $savedDb = $env:MIPRO_DB_NAME; $savedBackup = $env:MIPRO_BACKUP_DIR
        try {
            $ErrorActionPreference = 'Continue'
            # cmd redirection feeds the dump byte-exact (PowerShell pipes would re-encode it)
            cmd /c "`"$mysqlBin\mysql.exe`" $authStr --default-character-set=utf8mb4 $buildDb < `"$SourceDump`"" 2>&1 | ForEach-Object { Write-Log "$_" }
            $loadCode = $LASTEXITCODE
            $ErrorActionPreference = 'Stop'
            if ($loadCode -ne 0) { throw "Restoring $SourceDump into $buildDb failed." }
            Write-Log "Restored $SourceDump -> $buildDb (audit max id $(Get-AuditMaxId $buildDb))"
            $env:MIPRO_DB_NAME = $buildDb
            $env:MIPRO_BACKUP_DIR = Join-Path $root 'storage\test_backups'
            $done = @()
            foreach ($step in $Steps) {
                Write-Log "--- step: $step on $buildDb ---"
                $r = Invoke-Logged $php @((Join-Path $root $step))
                if ($r.Code -ne 0) { throw "Step $step failed on $buildDb (exit $($r.Code))." }
                $done += $step
            }
            $got = Get-KeyTotals $buildDb
            $bad = @()
            foreach ($e in @($Expect -split ';' | Where-Object { $_.Trim() -ne '' })) {
                $k, $v = $e.Trim() -split '=', 2
                $have = "$($got[$k.Trim()])"
                $want = $v.Trim()
                $ok = if ($want -match '/') { $have -eq $want } else { ($have -split '/')[0] -eq $want }
                Write-Log ("EXPECT #{0}: {1} (expected {2}) {3}" -f $k.Trim(), $have, $want, $(if ($ok) { 'OK' } else { 'DIFFERENT' }))
                if (-not $ok) { $bad += "#$($k.Trim()) $have <> $want" }
            }
            if ($bad.Count -gt 0) { throw "Expected totals differ on ${buildDb}: $($bad -join '; ')" }
            $dump = Invoke-DumpCheck $buildDb 'golden' $goldenDir
            if (-not $dump.ok) { throw "Dump check of $buildDb failed: $($dump.detail)" }
            Publish-Golden $dump $AsOf 'build' ([ordered]@{ dump = $SourceDump; sha256 = $srcSha; steps = $done; expect = $Expect })
        } finally {
            $env:MIPRO_DB_NAME = $savedDb; $env:MIPRO_BACKUP_DIR = $savedBackup
            if (-not $env:MIPRO_DB_NAME) { Remove-Item Env:MIPRO_DB_NAME -ErrorAction SilentlyContinue }
            if (-not $env:MIPRO_BACKUP_DIR) { Remove-Item Env:MIPRO_BACKUP_DIR -ErrorAction SilentlyContinue }
            $null = Invoke-Logged "$mysqlBin\mysql.exe" ($auth + @('-e', "DROP DATABASE IF EXISTS ``$buildDb``;"))
        }
        $exit = 0
    } elseif ($Mode -eq 'capture') {
        Write-Log "Capture: a fixed dump of $liveDb now (read only: mysqldump --single-transaction); $goldenDb untouched"
        $dump = Invoke-DumpCheck $liveDb 'livestate' $goldenDir
        if (-not $dump.ok) { throw "Dump check of $liveDb failed: $($dump.detail)" }
        Write-Log "CAPTURE_FILE=$($dump.file)"
        Write-Log "CAPTURE_SHA256=$($dump.sha256)"
        Write-Log "CAPTURE_AT=$(Get-Now) tables=$($dump.tables) rows=$($dump.rows)"
        $exit = 0
    } elseif ($Mode -eq 'refresh') {
        if ($Reason -eq '') { throw 'Refresh needs -Reason (e.g. "after batch 9 apply, docs\reports\batch9_mi_pro_apply.md").' }
        Write-Log "Refresh: $goldenDb = $liveDb now (read only: mysqldump --single-transaction)"
        $asOf = Get-Now
        $dump = Invoke-DumpCheck $liveDb 'golden' $goldenDir
        if (-not $dump.ok) { throw "Dump check of $liveDb failed: $($dump.detail)" }
        Publish-Golden $dump $asOf 'refresh (from live)' ([ordered]@{ dump = $null; sha256 = $null; steps = @(); expect = ''; live_db = $liveDb })
        $exit = 0
    } else {
        if (-not (Test-Path -LiteralPath $metaFile)) { throw [System.IO.FileNotFoundException]::new("No golden recorded ($metaFile). Build it: scripts\golden_snapshot.ps1 -Mode build ... (see tests\golden\GOLDEN.md)") }
        $meta = Get-Content -LiteralPath $metaFile -Raw -Encoding UTF8 | ConvertFrom-Json
        $want = "$($meta.signature_sha256)"
        $have = $null
        if (Test-DbExists $goldenDb) { $have = (Get-GoldenSignature $goldenDb).sha256 }
        if ($have -ne $want) {
            Write-Log "$goldenDb $(if ($null -eq $have) { 'is missing' } else { "changed (signature $have, recorded $want)" }) - reloading it from the recorded golden dump"
            $file = "$($meta.golden_dump.file)"
            if (-not (Test-Path -LiteralPath $file)) { throw "Recorded golden dump missing: $file - rebuild the golden (tests\golden\GOLDEN.md)." }
            $fsha = (Get-FileHash -Algorithm SHA256 -LiteralPath $file).Hash.ToLower()
            if ($fsha -ne "$($meta.golden_dump.sha256)") { throw "Golden dump SHA-256 $fsha is not the recorded $($meta.golden_dump.sha256): $file" }
            $r = Invoke-Logged "$mysqlBin\mysql.exe" ($auth + @('-e', "DROP DATABASE IF EXISTS ``$goldenDb``; CREATE DATABASE ``$goldenDb`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"))
            if ($r.Code -ne 0) { throw "Could not create $goldenDb." }
            $ErrorActionPreference = 'Continue'
            cmd /c "`"$mysqlBin\mysql.exe`" $authStr --default-character-set=utf8mb4 $goldenDb < `"$file`"" 2>&1 | ForEach-Object { Write-Log "$_" }
            $loadCode = $LASTEXITCODE
            $ErrorActionPreference = 'Stop'
            if ($loadCode -ne 0) { throw "Reloading $goldenDb from $file failed." }
            $have = (Get-GoldenSignature $goldenDb).sha256
            if ($have -ne $want) { throw "$goldenDb reloaded from $file but its signature $have is not the recorded $want." }
            Write-Log "Reloaded $goldenDb from $file (SHA-256 $fsha)"
        }
        Write-Log "GOLDEN VERIFY OK: $goldenDb signature $want (as of $($meta.as_of), built $($meta.built_at), $($meta.mode))"
        $exit = 0
    }
} catch {
    Write-Log "GOLDEN $($Mode.ToUpper()) FAILED: $($_.Exception.Message)"
    $exit = $(if ($_.Exception -is [System.IO.FileNotFoundException]) { 2 } else { 1 })
} finally {
    $logWriter.Dispose()
}
exit $exit
