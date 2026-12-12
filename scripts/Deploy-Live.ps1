# MI PRO - Deploy a tested commit to the live runtime copy D:\mi-pro\_workspace\live (RN-016 item 2).
#
# Gate (all must hold, otherwise it refuses and changes nothing):
#   G1  D:\mi-pro\storage\logs\tests_latest.log (written by tests\run_tests.ps1) starts with
#       "MI PRO tests <time> suite=all" and its last line is "=== RUN EXIT 0 ===".
#   G2  That run was made on <Commit>: run_tests.ps1 does not write the commit into the log, so this is proven from git:
#       - D:\mi-pro HEAD is <Commit> now, and its last HEAD move (reflog) happened BEFORE the test run started;
#       - no modified/untracked files under src public templates tests database scripts config in D:\mi-pro
#         (ignored files such as config\config.php excluded);
#       - no file under those folders was written after the test run started (catches edit-and-revert).
#   G3  <Commit> tracks nothing under the junctioned runtime folders (storage\uploads|backups|logs|reports|test_backups),
#       so a checkout in the live copy can never write through a junction into the real storage.
#   G4  The live copy has no local modifications to tracked files.
# Then: git -C D:\mi-pro\_workspace\live checkout --detach <Commit>, restart 8085 with Start-Live.ps1 (verifies /login 200),
# and append one line per attempt (refused / deployed / failed) to storage\logs\deploy.log.
#
# Usage:
#   powershell -ExecutionPolicy Bypass -File tests\run_tests.ps1                 # on D:\mi-pro at the commit
#   powershell -ExecutionPolicy Bypass -File scripts\Deploy-Live.ps1 -Commit <sha> [-CheckOnly]
# Rollback (emergency, bypasses the gate on purpose - only to a commit that was live before, see deploy.log):
#   git -C D:\mi-pro\_workspace\live checkout --detach <previous sha>; powershell -File scripts\Start-Live.ps1
param(
    [Parameter(Mandatory = $true)][string]$Commit,
    [string]$DevRoot = 'D:\mi-pro',
    [string]$LiveRoot = 'D:\mi-pro\_workspace\live',
    [switch]$CheckOnly
)
$ErrorActionPreference = 'Stop'

$DevRoot  = (Resolve-Path -LiteralPath $DevRoot).Path.TrimEnd('\')
$LiveRoot = (Resolve-Path -LiteralPath $LiveRoot).Path.TrimEnd('\')
$deployLog = Join-Path $DevRoot 'storage\logs\deploy.log'
$testLog   = Join-Path $DevRoot 'storage\logs\tests_latest.log'
# _workspace\ (git-ignored: live copy, worktrees, backups, inbox, bridge) is outside these folders on purpose.
$codeDirs  = @('src', 'public', 'templates', 'tests', 'database', 'scripts', 'config')
$junctionDirs = @('storage/uploads', 'storage/backups', 'storage/logs', 'storage/reports', 'storage/test_backups')
# The deploy scripts themselves are not part of the served app; they may change without invalidating a test run.
$selfScripts = @('scripts/Deploy-Live.ps1', 'scripts/Start-Live.ps1')

function Write-DeployLog([string]$line) {
    $stamp = Get-Date -Format s
    Add-Content -LiteralPath $deployLog -Value "$stamp user=$env:USERNAME $line" -Encoding UTF8
}
function Refuse([string]$why) {
    Write-Host "DEPLOY REFUSED: $why"
    if (-not $CheckOnly) { Write-DeployLog "REFUSED commit=$Commit reason=$why" }
    exit 1
}
function Git-Dev { & git -C $DevRoot @args }
function Git-Live { & git -C $LiveRoot @args }

# Resolve the commit.
$sha = (Git-Dev rev-parse --verify --quiet "$Commit^{commit}")
if (-not $sha) { Refuse "unknown commit '$Commit'" }
$sha = $sha.Trim()

# The live copy must be the ROOT of its own worktree: it sits inside D:\mi-pro, so with a lost or broken live\.git
# every "git -C <live>" would silently climb up to the dev repository (and the checkout below would hit it).
$liveTop = "$(Git-Live rev-parse --show-toplevel)".Trim() -replace '/', '\'
if ($liveTop.TrimEnd('\') -ne $LiveRoot) { Refuse "$LiveRoot is not the root of its own worktree (git sees '$liveTop')" }

# The live copy must be a worktree of the same repository.
$devCommon  = (Resolve-Path -LiteralPath (Join-Path $DevRoot (Git-Dev rev-parse --git-common-dir).Trim())).Path
$liveCommonRaw = (Git-Live rev-parse --git-common-dir).Trim()
$liveCommon = if ([IO.Path]::IsPathRooted($liveCommonRaw)) { (Resolve-Path -LiteralPath $liveCommonRaw).Path } else { (Resolve-Path -LiteralPath (Join-Path $LiveRoot $liveCommonRaw)).Path }
if ($devCommon.TrimEnd('\') -ne $liveCommon.TrimEnd('\')) { Refuse "$LiveRoot is not a worktree of $DevRoot ($liveCommon)" }

# G1: test log passed.
if (-not (Test-Path -LiteralPath $testLog)) { Refuse "no $testLog" }
$lines = @(Get-Content -LiteralPath $testLog -Encoding UTF8 | Where-Object { $_.Trim() -ne '' })
if ($lines.Count -lt 2) { Refuse 'test log is empty' }
# batch 33 (d): the runner's last line became '=== RUN EXIT 0 (FAIL lines: 0) ==='; accept it, or the old form, but nothing with FAIL lines > 0
$lastLine = $lines[$lines.Count - 1].Trim()
if ($lastLine -cne '=== RUN EXIT 0 ===' -and $lastLine -cne '=== RUN EXIT 0 (FAIL lines: 0) ===') { Refuse "test log does not end with '=== RUN EXIT 0 (FAIL lines: 0) ===' (last: $lastLine)" }
if ($lines[0] -notmatch '^MI PRO tests (\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d) suite=(\S+)') { Refuse "unrecognised test log header: $($lines[0])" }
$testStart = [datetime]::ParseExact($Matches[1], 's', [Globalization.CultureInfo]::InvariantCulture)
if ($Matches[2] -ne 'all') { Refuse "test run was suite=$($Matches[2]), need suite=all" }

# G2: the run was made on this commit.
$devHead = (Git-Dev rev-parse HEAD).Trim()
if ($devHead -ne $sha) { Refuse "$DevRoot HEAD is $devHead, not $sha - check out the commit, run the tests, then deploy" }
$lastMove = (Git-Dev log -g -1 --format=%gd --date=unix HEAD).Trim()
if ($lastMove -notmatch '\{(\d+)\}') { Refuse "cannot read HEAD reflog ($lastMove)" }
$lastMoveAt = [DateTimeOffset]::FromUnixTimeSeconds([long]$Matches[1]).LocalDateTime
if ($lastMoveAt -gt $testStart) { Refuse "HEAD moved at $($lastMoveAt.ToString('s')), after the test run started ($($testStart.ToString('s'))) - rerun the tests" }
$dirty = @(Git-Dev status --porcelain -- @codeDirs | Where-Object { $selfScripts -notcontains $_.Substring(3).Trim('"') })
if ($dirty.Count -gt 0) { Refuse "uncommitted changes in $DevRoot code folders: $($dirty -join '; ')" }
$touched = @(foreach ($d in $codeDirs) {
    $p = Join-Path $DevRoot $d
    if (Test-Path -LiteralPath $p) {
        Get-ChildItem -LiteralPath $p -Recurse -File -Force | Where-Object { $_.LastWriteTime -gt $testStart -and $_.FullName -ne (Join-Path $DevRoot 'config\config.php') -and ($selfScripts | ForEach-Object { Join-Path $DevRoot ($_ -replace '/', '\') }) -notcontains $_.FullName }
    }
})
if ($touched.Count -gt 0) { Refuse "files changed after the test run started: $(($touched | Select-Object -First 5 | ForEach-Object { $_.FullName }) -join '; ')" }

# G3: nothing tracked under the junctioned runtime folders.
$tracked = @(Git-Dev ls-tree -r --name-only $sha -- @junctionDirs)
if ($tracked.Count -gt 0) { Refuse "commit tracks files inside junctioned storage folders: $($tracked -join '; ')" }

# G4: live copy clean.
$liveDirty = @(Git-Live status --porcelain --untracked-files=no)
if ($liveDirty.Count -gt 0) { Refuse "live copy has local changes: $($liveDirty -join '; ')" }

$prev = (Git-Live rev-parse HEAD).Trim()
Write-Host "GATE OK: tests $($testStart.ToString('s')) RUN EXIT 0 on $sha | live now $prev"
if ($CheckOnly) { exit 0 }

Git-Live checkout --quiet --detach $sha
if ($LASTEXITCODE -ne 0) { Write-DeployLog "FAILED commit=$sha from=$prev step=checkout"; Write-Host 'DEPLOY FAILED at checkout'; exit 1 }
$now = (Git-Live rev-parse HEAD).Trim()
if ($now -ne $sha) { Write-DeployLog "FAILED commit=$sha from=$prev step=verify head=$now"; Write-Host "DEPLOY FAILED: live HEAD is $now"; exit 1 }

& powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot 'Start-Live.ps1') -LiveRoot $LiveRoot
if ($LASTEXITCODE -ne 0) {
    Write-DeployLog "FAILED commit=$sha from=$prev step=start-live (code is checked out; rollback: git -C $LiveRoot checkout --detach $prev + Start-Live.ps1)"
    Write-Host "DEPLOY FAILED at restart. Rollback: git -C $LiveRoot checkout --detach $prev; scripts\Start-Live.ps1"
    exit 1
}
Write-DeployLog "DEPLOYED commit=$sha from=$prev tests=$($testStart.ToString('s'))"
Write-Host "DEPLOYED. Live commit: $sha (was $prev)"
exit 0
