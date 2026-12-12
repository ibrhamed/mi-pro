# MI PRO - the money / state gates from a BEFORE snapshot (plan docs\PLAN_cycle_time_2026-12-12_pro.md item 2), dot-sourced
# by scripts\apply_batch.ps1. No figure is written here or in the batch script: "before" is read from the target database
# at apply time (after live is stopped), so the owner's edits on live before that moment break nothing.
#
#   RULE: any order that moves (contractor_total, consultant_total, status, readiness_score, price_year, vat_rate,
#   deduction_amount, lv_allowance_m, deleted, a new or a vanished row) FAILS the batch, unless the measurement file
#   names it, and then it must move by exactly what the file says.
#   The file = docs\reports\batch<N>_expected_moves.json (measured on a copy, reviewed, committed). No file = no move.
#   {
#     "batch": "36", "measured_on": "<db / dump>",
#     "moves": [ { "id": 16, "wo": "252113059", "contractor_delta": "-12.50", "consultant_delta": "-1.00",
#                  "status": ["ready", "review"], "readiness": [64, 54], "reason": "why" },
#                { "wo": "262069331", "added": true, "contractor_delta": "0.00", "consultant_delta": "0.00",
#                  "status": "review", "readiness": 0, "reason": "why" } ]
#   }
#   A money move is a DELTA (after - before), so it survives an owner edit of the same order. The other fields (status,
#   readiness, price_year, vat_rate, deduction_amount, lv_allowance_m) are exact [from, to]; a new order states status and
#   readiness as single values. "deleted": true = soft-deleted by the batch. Every dry run writes what it saw, in the same
#   format, to storage\logs\batch<N>_observed_moves.json - the measurement to review (never copied by a script); a run
#   that stopped before the end leaves "complete": false, which is refused as a measurement.
#
# Caller's scope: $mysqlBin, $auth, Write-Log. Read only (SELECT on work_orders).
# ASCII only: Windows PowerShell 5.1 reads this BOM-less file as ANSI.

# the exact fields: name in the file and in a row, in the order of the SELECT
$script:gateExact = @('status', 'readiness', 'price_year', 'vat_rate', 'deduction_amount', 'lv_allowance_m')

function Get-GateSnapshot([string]$db) {
    $ErrorActionPreference = 'Continue'
    $q = "SELECT id, IFNULL(wo_number, ''), IFNULL(contractor_total, 0), IFNULL(consultant_total, 0), deleted_at IS NOT NULL, IFNULL(status, ''), IFNULL(readiness_score, -1), IFNULL(price_year, ''), IFNULL(vat_rate, ''), IFNULL(deduction_amount, ''), IFNULL(lv_allowance_m, '') FROM work_orders ORDER BY id"
    $out = @(& "$mysqlBin\mysql.exe" @auth -N -B -e $q $db 2>&1)
    $code = $LASTEXITCODE
    # stderr (e.g. the "password on the command line" warning) is not a row
    $v = @($out | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] } | ForEach-Object { "$_" })
    if ($code -ne 0 -or $v.Count -eq 0) { throw "Snapshot gate: cannot read work_orders of ${db}: $(@($out | Select-Object -First 3) -join ' | ')" }
    $m = @{}
    foreach ($line in $v) {
        $tab = $line.IndexOf("`t")
        if ($tab -lt 1) { throw "Snapshot gate: unexpected line from ${db}: $line" }
        $m[[long]$line.Substring(0, $tab)] = $line
    }
    return $m
}

function ConvertFrom-GateLine([string]$line) {
    $c = $line -split "`t"
    $inv = [Globalization.CultureInfo]::InvariantCulture
    $row = @{ id = [long]$c[0]; wo = $c[1]; contractor = [decimal]::Parse($c[2], $inv); consultant = [decimal]::Parse($c[3], $inv); deleted = ($c[4] -eq '1') }
    for ($i = 0; $i -lt $script:gateExact.Count; $i++) { $row[$script:gateExact[$i]] = "$($c[5 + $i])" }
    return $row
}

# The measurement file -> @{ byId; added (by wo); count }. A file that cannot be read exactly is refused (nothing applied).
function Read-GateMoves([string]$path, [string]$batch, [bool]$mustBeCommitted) {
    $res = @{ byId = @{}; added = @{}; count = 0 }
    if (-not (Test-Path -LiteralPath $path)) { return $res }
    if ($mustBeCommitted) {
        $ErrorActionPreference = 'Continue'
        $dir = Split-Path -Parent $path
        $tracked = @(& git -C $dir ls-files --error-unmatch -- $path 2>$null)
        if ($LASTEXITCODE -ne 0) { throw "Snapshot gate: $path is not committed - an apply takes only the reviewed file." }
        $dirty = @(& git -C $dir status --porcelain -- $path 2>&1)
        if ($LASTEXITCODE -ne 0 -or $dirty.Count -gt 0) { throw "Snapshot gate: $path has uncommitted changes - an apply takes only the reviewed file." }
        $ErrorActionPreference = 'Stop'
    }
    $j = Get-Content -LiteralPath $path -Raw -Encoding UTF8 | ConvertFrom-Json
    if ("$($j.batch)" -cne $batch) { throw "Snapshot gate: $path is of batch '$($j.batch)', not '$batch'." }
    if ($null -ne $j.complete -and "$($j.complete)" -ne 'True') { throw "Snapshot gate: $path is from a run that did not finish (complete = false) - not a measurement." }
    $allowed = @('id', 'wo', 'added', 'deleted', 'contractor_delta', 'consultant_delta', 'reason') + $script:gateExact
    $inv = [Globalization.CultureInfo]::InvariantCulture
    foreach ($mv in @($j.moves)) {
        if ($null -eq $mv) { continue }
        $keys = @($mv.PSObject.Properties | ForEach-Object { $_.Name })
        $unknown = @($keys | Where-Object { $allowed -cnotcontains $_ })
        if ($unknown.Count -gt 0) { throw "Snapshot gate: unknown key(s) $($unknown -join ', ') in $path." }
        if ("$($mv.wo)" -eq '' -or "$($mv.reason)".Trim() -eq '') { throw "Snapshot gate: every move needs wo and reason ($path)." }
        foreach ($k in 'added', 'deleted') {
            if ($keys -ccontains $k -and $mv.$k -isnot [bool]) { throw "Snapshot gate: '$k' of order $($mv.wo) must be true or false (no quotes)." }
        }
        $e = @{ wo = "$($mv.wo)"; contractor = [decimal]0; consultant = [decimal]0; exact = @{}; deleted = [bool]$mv.deleted; added = [bool]$mv.added }
        foreach ($k in 'contractor', 'consultant') {
            $v = $mv."${k}_delta"
            if ($null -eq $v) { continue }
            # "-12,50" would parse as -1250: plain digits and a dot only
            if ("$v" -notmatch '^-?\d+(\.\d{1,2})?$') { throw "Snapshot gate: ${k}_delta '$v' of order $($mv.wo) is not a number like -12.50." }
            $e[$k] = [decimal]::Parse("$v", $inv)
        }
        foreach ($k in $script:gateExact) {
            if ($null -eq $mv.$k) { continue }
            $want = if ($e.added) { 1 } else { 2 }
            if (@($mv.$k).Count -ne $want) { throw "Snapshot gate: '$k' of order $($mv.wo) must be $(if ($e.added) { 'one value (new order)' } else { '[from, to]' })." }
            $e.exact[$k] = @(@($mv.$k) | ForEach-Object { "$_" })
        }
        if ($e.added -and -not ($e.exact.ContainsKey('status') -and $e.exact.ContainsKey('readiness'))) { throw "Snapshot gate: new order $($mv.wo) must state its status and readiness." }
        if (-not $e.added -and -not $e.deleted -and $e.contractor -eq 0 -and $e.consultant -eq 0 -and $e.exact.Count -eq 0) { throw "Snapshot gate: the move of order $($mv.wo) moves nothing." }
        if ($e.added) {
            if ($res.added.ContainsKey($e.wo)) { throw "Snapshot gate: order $($mv.wo) is added twice in $path." }
            $res.added[$e.wo] = $e
        } else {
            if ("$($mv.id)" -notmatch '^\d+$') { throw "Snapshot gate: the move of order $($mv.wo) needs its id." }
            if ($res.byId.ContainsKey([long]$mv.id)) { throw "Snapshot gate: order #$($mv.id) is named twice in $path." }
            $res.byId[[long]$mv.id] = $e
        }
        $res.count++
    }
    return $res
}

# What differs between two rows of one order -> list of text (empty = same).
function Compare-GateRow($b, $a) {
    $d = New-Object System.Collections.Generic.List[string]
    foreach ($k in @('wo', 'contractor', 'consultant', 'deleted') + $script:gateExact) {
        if ("$($b[$k])" -cne "$($a[$k])") { $d.Add("$k $($b[$k]) -> $($a[$k])") }
    }
    return , $d
}

function Write-GateObserved([string]$path, [string]$batch, [string]$db, [bool]$complete, $moves) {
    New-Item -ItemType Directory -Force (Split-Path -Parent $path) | Out-Null
    $json = [ordered]@{ batch = $batch; measured_on = "$db $(Get-Date -Format 's')"; complete = $complete; moves = @($moves) } | ConvertTo-Json -Depth 4
    [System.IO.File]::WriteAllText($path, $json + "`n", (New-Object System.Text.UTF8Encoding($false)))
}

function Start-LiveGates([string]$db, [string]$batch, [string]$movesFile, [bool]$mustBeCommitted, [string]$observedOut = '') {
    if ($observedOut -ne '') { Write-GateObserved $observedOut $batch $db $false @() }   # an older run's file never stays
    $moves = Read-GateMoves $movesFile $batch $mustBeCommitted
    $before = Get-GateSnapshot $db
    foreach ($id in $moves.byId.Keys) {
        $e = $moves.byId[$id]
        if (-not $before.ContainsKey($id)) { throw "Snapshot gate: the measurement names order #$id, which is not in $db." }
        $b = ConvertFrom-GateLine $before[$id]
        if ($b.wo -cne $e.wo) { throw "Snapshot gate: order #$id is $($b.wo), the measurement says $($e.wo)." }
        foreach ($k in $e.exact.Keys) {
            if ($b[$k] -cne $e.exact[$k][0]) { throw "Snapshot gate: order #$id $k is '$($b[$k])' before the steps, the measurement starts at '$($e.exact[$k][0])'." }
        }
        if ($e.deleted -and $b.deleted) { throw "Snapshot gate: order #$id is already deleted before the steps - the measurement says the batch deletes it." }
    }
    $file = if ($moves.count -gt 0) { "$($moves.count) move(s) named by $movesFile" } else { 'no move named (no measurement file or empty)' }
    Write-Log "GATE snapshot: $($before.Count) orders recorded before the steps of ${db}; $file"
    return @{ batch = $batch; before = $before; moves = $moves; problems = (New-Object System.Collections.Generic.List[string]) }
}

# Changed rows against the snapshot: @{ id; before; after } (a new row has no before, a vanished one no after).
function Get-GateChanges($g, $after) {
    $list = New-Object System.Collections.Generic.List[object]
    foreach ($id in $after.Keys) {
        if (-not $g.before.ContainsKey($id)) { $list.Add(@{ id = $id; before = $null; after = (ConvertFrom-GateLine $after[$id]) }) }
        elseif ($g.before[$id] -cne $after[$id]) { $list.Add(@{ id = $id; before = (ConvertFrom-GateLine $g.before[$id]); after = (ConvertFrom-GateLine $after[$id]) }) }
    }
    foreach ($id in $g.before.Keys) {
        if (-not $after.ContainsKey($id)) { $list.Add(@{ id = $id; before = (ConvertFrom-GateLine $g.before[$id]); after = $null }) }
    }
    return , $list
}

# After a step: every row that moved must be a named one (a named one may still be on its way) -> problems of this step.
function Test-LiveGates($g, [string]$db, [string]$step) {
    $bad = New-Object System.Collections.Generic.List[string]
    foreach ($c in (Get-GateChanges $g (Get-GateSnapshot $db))) {
        if ($null -eq $c.after) { $bad.Add("#$($c.id) $($c.before.wo) row removed"); continue }
        if ($null -eq $c.before) {
            if (-not $g.moves.added.ContainsKey($c.after.wo)) { $bad.Add("#$($c.id) $($c.after.wo) new order, not named") }
            continue
        }
        $e = $g.moves.byId[[long]$c.id]
        if ($null -eq $e) { $bad.Add("#$($c.id) $($c.before.wo) moved, not named: $((Compare-GateRow $c.before $c.after) -join ', ')"); continue }
        # fields the file does not move must not move at any point
        if ($e.contractor -eq 0 -and $c.after.contractor -ne $c.before.contractor) { $bad.Add("#$($c.id) contractor moved, not named: $($c.before.contractor) -> $($c.after.contractor)") }
        if ($e.consultant -eq 0 -and $c.after.consultant -ne $c.before.consultant) { $bad.Add("#$($c.id) consultant moved, not named: $($c.before.consultant) -> $($c.after.consultant)") }
        foreach ($k in $script:gateExact) {
            if (-not $e.exact.ContainsKey($k) -and $c.after[$k] -cne $c.before[$k]) { $bad.Add("#$($c.id) $k moved, not named: $($c.before[$k]) -> $($c.after[$k])") }
        }
        if (-not $e.deleted -and $c.after.deleted -ne $c.before.deleted) { $bad.Add("#$($c.id) deleted flag moved, not named") }
        if ($c.after.wo -cne $c.before.wo) { $bad.Add("#$($c.id) wo_number moved: $($c.before.wo) -> $($c.after.wo)") }
    }
    if ($bad.Count -gt 0) {
        foreach ($p in @($bad | Select-Object -First 10)) { Write-Log "GATE snapshot FAILED after ${step}: $p" }
        $g.problems.Add("after ${step}: $($bad.Count) unnamed move(s): $((@($bad | Select-Object -First 5)) -join '; ')")
    } else {
        Write-Log "GATE snapshot after ${step}: no unnamed move"
    }
    return , $bad
}

# The end of the batch: every named move happened exactly; writes what was seen; says whether the two gate sets agree.
# -> @{ failure = $null or text; notes = lines for the batch report }
function Complete-LiveGates($g, [string]$db, [bool]$oldFailed, [string]$observedOut, [bool]$stepsStopped = $false) {
    $after = Get-GateSnapshot $db
    $bad = New-Object System.Collections.Generic.List[string]
    $seen = @()
    $addedSeen = @{}
    foreach ($c in (Get-GateChanges $g $after)) {
        if ($null -eq $c.after) { $bad.Add("#$($c.id) row removed"); continue }
        if ($null -eq $c.before) {
            $e = $g.moves.added[$c.after.wo]
            $o = [ordered]@{ wo = $c.after.wo; added = $true; contractor_delta = "$($c.after.contractor)"; consultant_delta = "$($c.after.consultant)"; status = $c.after.status; readiness = [int]$c.after.readiness }
            if ($c.after.deleted) { $o.deleted = $true }
            $o.reason = ''
            $seen += $o
            if ($null -eq $e -or $addedSeen.ContainsKey($c.after.wo)) { $bad.Add("#$($c.id) $($c.after.wo) new order, not named") }
            elseif ($c.after.contractor -ne $e.contractor -or $c.after.consultant -ne $e.consultant -or $c.after.deleted -ne $e.deleted -or @($e.exact.Keys | Where-Object { $c.after[$_] -cne $e.exact[$_][0] }).Count -gt 0) {
                $bad.Add("#$($c.id) $($c.after.wo) new order not as named ($($c.after.contractor) / $($c.after.consultant), $($c.after.status), readiness $($c.after.readiness), deleted $($c.after.deleted))")
            }
            $addedSeen[$c.after.wo] = $true
            continue
        }
        $o = [ordered]@{ id = $c.id; wo = $c.before.wo }
        if ($c.after.contractor -ne $c.before.contractor) { $o.contractor_delta = "$($c.after.contractor - $c.before.contractor)" }
        if ($c.after.consultant -ne $c.before.consultant) { $o.consultant_delta = "$($c.after.consultant - $c.before.consultant)" }
        foreach ($k in $script:gateExact) {
            if ($c.after[$k] -ceq $c.before[$k]) { continue }
            $o[$k] = if ($k -eq 'readiness') { @([int]$c.before[$k], [int]$c.after[$k]) } else { @($c.before[$k], $c.after[$k]) }
        }
        if ($c.after.deleted -ne $c.before.deleted) { $o.deleted = $c.after.deleted }
        $o.reason = ''
        $seen += $o
        if (-not $g.moves.byId.ContainsKey([long]$c.id)) { $bad.Add("#$($c.id) $($c.before.wo) moved, not named: $((Compare-GateRow $c.before $c.after) -join ', ')") }
    }
    foreach ($id in $g.moves.byId.Keys) {
        $e = $g.moves.byId[$id]
        $b = ConvertFrom-GateLine $g.before[$id]
        if (-not $after.ContainsKey($id)) { continue }   # reported above as removed
        $a = ConvertFrom-GateLine $after[$id]
        if ($a.contractor - $b.contractor -ne $e.contractor) { $bad.Add("#$id $($e.wo) contractor moved $($a.contractor - $b.contractor), named $($e.contractor)") }
        if ($a.consultant - $b.consultant -ne $e.consultant) { $bad.Add("#$id $($e.wo) consultant moved $($a.consultant - $b.consultant), named $($e.consultant)") }
        foreach ($k in $script:gateExact) {
            $want = if ($e.exact.ContainsKey($k)) { $e.exact[$k][1] } else { $b[$k] }
            if ($a[$k] -cne $want) { $bad.Add("#$id $($e.wo) $k $($a[$k]), expected $want") }
        }
        if ($a.deleted -ne ($b.deleted -or $e.deleted)) { $bad.Add("#$id $($e.wo) deleted = $($a.deleted), not as named") }
    }
    foreach ($wo in $g.moves.added.Keys) { if (-not $addedSeen.ContainsKey($wo)) { $bad.Add("new order $wo named but not inserted") } }

    if ($observedOut -ne '') {
        Write-GateObserved $observedOut $g.batch $db (-not $stepsStopped) $seen
        Write-Log "GATE snapshot: $(@($seen).Count) moved order(s) written to $observedOut (review before it becomes the measurement file$(if ($stepsStopped) { '; the steps STOPPED before the end - not a whole measurement' }))"
    }
    foreach ($p in @($bad | Select-Object -First 10)) { Write-Log "GATE snapshot FAILED at the end: $p" }
    $newFailed = ($bad.Count -gt 0 -or $g.problems.Count -gt 0)
    $agree = ($newFailed -eq $oldFailed)
    $line = "GATE agreement: old gates $(if ($oldFailed) { 'FAILED' } else { 'passed' }), snapshot gate $(if ($newFailed) { 'FAILED' } else { 'passed' }) - $(if ($agree) { 'they agree' } else { 'THEY DISAGREE (read both before going on)' })"
    Write-Log $line
    $failure = $null
    if ($bad.Count -gt 0) { $failure = "snapshot gate: $($bad.Count) problem(s): $((@($bad | Select-Object -First 5)) -join '; ')" }
    elseif ($g.problems.Count -gt 0) { $failure = "snapshot gate: $($g.problems[0])" }
    return @{ failure = $failure; notes = @("- $line", "- gate snapshot: $($g.moves.count) named move(s), $(@($seen).Count) order(s) moved, $($bad.Count) problem(s)") }
}
