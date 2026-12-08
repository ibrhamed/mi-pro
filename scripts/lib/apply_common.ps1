# MI PRO - shared helpers of the data-apply runners (scripts\apply_phase1.ps1, scripts\apply_batch.ps1).
# Dot-source it AFTER the caller has set: $root, $php, $mysqlBin, $auth, $authStr, $checkDb and opened $logWriter
# (UTF-8 StreamWriter). The functions read those variables from the caller's scope (one definition, no copies).
#
#   Write-Log <line>                 console + log
#   Invoke-Logged <exe> <args[]>     native command, stdout+stderr echoed to console + log -> @{ Code; Lines }
#   Get-Now                          'yyyy-MM-dd HH:mm:ss'
#   Get-RowCounts <db>               exact COUNT(*) per base table (scripts\phase_compare.php rowcounts) -> ordered map
#   Compare-RowCounts <a> <b>        "table: x -> y" differences (empty = identical)
#   Get-RowTotal <counts>            sum of the counts
#   Invoke-DumpCheck <db> [<tag>] [<dir>]  byte-exact mysqldump of <db> + real restore into $checkDb + per-table row
#                                    counts (read-only for <db>); file <dir>\<db>_<tag>_<timestamp>.sql (default
#                                    <dir> = storage\backups)
#   Import-DumpInto <db> <dump>      (re)creates <db> from a verified dump (cmd redirection = byte-exact) and checks
#                                    its row counts against the dump check's counts
#   Invoke-PhaseBackup [<label>]     BackupService backup + restore test of the DB in MIPRO_DB_NAME
#                                    (scripts\phase_compare.php backup) -> @{ ok; file; sha256; verify_report; db; code }

function Write-Log([string]$line) { Write-Host $line; $logWriter.WriteLine($line) }

# Runs a native command, echoing stdout+stderr to the console and the log; returns exit code + captured lines.
function Invoke-Logged([string]$exe, [string[]]$argList) {
    $ErrorActionPreference = 'Continue'   # PS 5.1 wraps native stderr lines as errors; here they are log lines
    $lines = New-Object System.Collections.Generic.List[string]
    & $exe @argList 2>&1 | ForEach-Object { $s = "$_"; Write-Log $s; $lines.Add($s) }
    return @{ Code = $LASTEXITCODE; Lines = $lines }
}

function Get-Now { Get-Date -Format 'yyyy-MM-dd HH:mm:ss' }

# Exact COUNT(*) per base table (scripts\phase_compare.php rowcounts) -> ordered table => rows.
function Get-RowCounts([string]$db) {
    $ErrorActionPreference = 'Continue'
    $out = @(& $php (Join-Path $root 'scripts\phase_compare.php') rowcounts $db 2>&1 | ForEach-Object { "$_" })
    if ($LASTEXITCODE -ne 0) { throw "Row count of $db failed: $($out -join ' ')" }
    $json = $out | Where-Object { $_ -like '{*' } | Select-Object -Last 1
    if (-not $json) { throw "Row count of $db returned nothing." }
    $h = [ordered]@{}
    foreach ($p in (ConvertFrom-Json $json).PSObject.Properties) { $h[$p.Name] = [long]$p.Value }
    return $h
}

# Differences between two row-count maps ("table: a -> b"); empty = identical (same tables, same counts).
function Compare-RowCounts($a, $b) {
    $diff = New-Object System.Collections.Generic.List[string]
    foreach ($t in (@($a.Keys) + @($b.Keys) | Sort-Object -Unique)) {
        $x = if ($a.Contains($t)) { "$($a[$t])" } else { 'missing' }
        $y = if ($b.Contains($t)) { "$($b[$t])" } else { 'missing' }
        if ($x -ne $y) { $diff.Add("${t}: $x -> $y") }
    }
    return , $diff
}

function Get-RowTotal($counts) { $s = [long]0; foreach ($v in $counts.Values) { $s += $v }; return $s }

# Byte-exact mysqldump of $sourceDb + real restore into $checkDb + per-table row-count comparison (read-only for $sourceDb).
# $dir = folder of the dump file (default storage\backups; scripts\golden_snapshot.ps1 keeps its dumps in storage\backups\golden).
function Invoke-DumpCheck([string]$sourceDb, [string]$tag = 'phase1_step9', [string]$dir = '') {
    $res = [ordered]@{ ok = $false; file = $null; sha256 = $null; check_db = $checkDb; tables = 0; rows = 0; detail = ''; counts = $null }
    if ($dir -eq '') { $dir = Join-Path $root 'storage\backups' }
    New-Item -ItemType Directory -Force $dir | Out-Null
    $file = Join-Path $dir ('{0}_{1}_{2}.sql' -f $sourceDb, $tag, (Get-Date -Format 'yyyyMMdd_HHmmss'))
    $res.file = $file
    Write-Log "=== dump check: mysqldump $sourceDb -> $file, restore into $checkDb, compare row counts ==="
    $before = Get-RowCounts $sourceDb
    $r = Invoke-Logged "$mysqlBin\mysqldump.exe" ($auth + @('--single-transaction', '--routines', '--triggers', '--no-tablespaces', '--default-character-set=utf8mb4', "--result-file=$file", $sourceDb))
    if ($r.Code -ne 0 -or -not (Test-Path $file)) { $res.detail = "mysqldump failed (exit $($r.Code))"; return $res }
    $after = Get-RowCounts $sourceDb
    $drift = Compare-RowCounts $before $after
    if ($drift.Count -gt 0) { $res.detail = "$sourceDb changed while it was dumped: $($drift -join '; ')"; return $res }
    $res.sha256 = (Get-FileHash -Algorithm SHA256 $file).Hash.ToLower()
    $res.tables = $before.Count
    $res.rows = Get-RowTotal $before
    $res.counts = $before
    Write-Log ("Dump: {0:N0} bytes, SHA-256 {1}, {2} tables, {3} rows" -f (Get-Item $file).Length, $res.sha256, $res.tables, $res.rows)
    try {
        $r = Invoke-Logged "$mysqlBin\mysql.exe" ($auth + @('-e', "DROP DATABASE IF EXISTS ``$checkDb``; CREATE DATABASE ``$checkDb`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"))
        if ($r.Code -ne 0) { $res.detail = "could not create $checkDb"; return $res }
        $ErrorActionPreference = 'Continue'
        # cmd redirection feeds the file byte-exact (PowerShell pipes would re-encode it)
        cmd /c "`"$mysqlBin\mysql.exe`" $authStr --default-character-set=utf8mb4 $checkDb < `"$file`"" 2>&1 | ForEach-Object { Write-Log "$_" }
        if ($LASTEXITCODE -ne 0) { $res.detail = "restore into $checkDb failed (exit $LASTEXITCODE)"; return $res }
        $restored = Get-RowCounts $checkDb
        $diff = Compare-RowCounts $before $restored
        $shaAfter = (Get-FileHash -Algorithm SHA256 $file).Hash.ToLower()
        if ($shaAfter -ne $res.sha256) { $res.detail = 'dump file changed during the check (SHA-256 differs)'; return $res }
        if ($diff.Count -gt 0) { $res.detail = "restored row counts differ: $($diff -join '; ')"; return $res }
        $res.ok = $true
        $res.detail = "$($res.tables) tables / $($res.rows) rows restored into $checkDb, every table's row count equal to $sourceDb at dump time"
        return $res
    } finally {
        $r = Invoke-Logged "$mysqlBin\mysql.exe" ($auth + @('-e', "DROP DATABASE IF EXISTS ``$checkDb``;"))
        Write-Log "dump check: $(if ($res.ok) { 'OK' } else { 'FAILED' }) - $($res.detail)"
    }
}

# (Re)creates $db from a verified dump file and checks its row counts equal the dump check's counts.
function Import-DumpInto([string]$db, $dump) {
    Write-Log "=== load $db from $($dump.file) ==="
    $r = Invoke-Logged "$mysqlBin\mysql.exe" ($auth + @('-e', "DROP DATABASE IF EXISTS ``$db``; CREATE DATABASE ``$db`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"))
    if ($r.Code -ne 0) { throw "Could not create the database $db." }
    $ErrorActionPreference = 'Continue'
    cmd /c "`"$mysqlBin\mysql.exe`" $authStr --default-character-set=utf8mb4 $db < `"$($dump.file)`"" 2>&1 | ForEach-Object { Write-Log "$_" }
    $loadCode = $LASTEXITCODE
    $ErrorActionPreference = 'Stop'
    if ($loadCode -ne 0) { throw "Loading $db from the dump failed." }
    $cloneDiff = Compare-RowCounts $dump.counts (Get-RowCounts $db)
    if ($cloneDiff.Count -gt 0) { throw "$db row counts differ from the dump: $($cloneDiff -join '; ')" }
    Write-Log "Loaded $db from the verified dump (row counts equal)"
}

# BackupService backup + its restore test of the DB in MIPRO_DB_NAME (scripts\phase_compare.php backup [label]).
function Invoke-PhaseBackup([string]$label = '') {
    $argList = @((Join-Path $root 'scripts\phase_compare.php'), 'backup')
    if ($label -ne '') { $argList += $label }
    $r = Invoke-Logged $php $argList
    $kv = @{}
    foreach ($l in $r.Lines) { if ($l -match '^(BACKUP_FILE|BACKUP_SHA256|VERIFY_OK|VERIFY_REPORT|BACKUP_DB)=(.*)$') { $kv[$Matches[1]] = $Matches[2] } }
    $file = $kv['BACKUP_FILE']
    return @{
        ok = ($r.Code -eq 0 -and $kv['VERIFY_OK'] -eq '1' -and $file -and (Test-Path $file))
        file = $file; sha256 = $kv['BACKUP_SHA256']; verify_report = $kv['VERIFY_REPORT']; db = $kv['BACKUP_DB']; code = $r.Code
    }
}
