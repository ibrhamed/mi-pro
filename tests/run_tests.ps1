# MI PRO - isolated test runner.
# 1) Copies the FIXED test snapshot `mipro_golden` (plan principle B-2, tests\golden\GOLDEN.md) into a fresh
#    `mipro_test` database - never a copy of live, so a click on live cannot fail a test with fixed figures. Before the
#    copy, scripts\golden_snapshot.ps1 -Mode verify proves `mipro_golden` carries its recorded data signature (missing
#    or changed -> reloaded from the recorded golden dump). Live mi_pro is not read at all in a normal run.
#    -RefreshGolden (with -GoldenReason): `mipro_golden` is first made again from live mi_pro (read-only verified dump,
#    scripts\golden_snapshot.ps1 -Mode refresh) and one line is added to tests\golden\GOLDEN.md - ONLY right after an
#    apply batch (then commit GOLDEN.md / golden.json and run the tests again without the switch for the deploy gate).
#    Live changes against the snapshot: scripts\drift_report.php (a report, not a test).
# 2) Phase 1 (applied on live 2026-12-06): the 011 / 012 pre-apply dry-run checks run on `mipro_preapply` (restored
#    from the byte-exact pre-apply dump, dropped afterwards); every Phase 1 migration re-runs on `mipro_test` and must
#    change no data (idempotent on the applied state).
# 3) Serves the app on 127.0.0.1:8086 against `mipro_test` (the live :8085 server is never touched).
# 4) Runs EngineeringTestSuite then AcceptanceTestSuite with the test environment.
#    Before them, G-2 on its own private clone (scripts\g2_compare.ps1 -> scripts\exam_golden.php --compare) - fails only when
#    a baseline-matched certificate line (the 16 development orders / 61 lines of the baseline; not the held-out
#    orders) no longer matches; SKIP (with the reason) when the golden folder / held-out list is missing (a worktree:
#    docs\reviewer\team\held_out_proposed.csv is not tracked -> SKIP).
# Usage: powershell -ExecutionPolicy Bypass -File tests/run_tests.ps1 [-Suite engineering|acceptance|all]
#        powershell -ExecutionPolicy Bypass -File tests/run_tests.ps1 -RefreshGolden -GoldenReason "after batch N (...)"
#        powershell -ExecutionPolicy Bypass -File tests/run_tests.ps1 -NewStepsOnly   (opt-in, see «2d» below)
param(
    [ValidateSet('all', 'engineering', 'acceptance')]
    [string]$Suite = 'all',
    [int]$Port = 8086,
    [switch]$RefreshGolden,
    [string]$GoldenReason = '',
    [switch]$NewStepsOnly
)

$ErrorActionPreference = 'Stop'
$root    = Split-Path -Parent $PSScriptRoot
$php     = 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe'
$mysqlBin = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin'
$liveDb  = if ($env:MIPRO_LIVE_DB_NAME) { $env:MIPRO_LIVE_DB_NAME } else { 'mi_pro' }
$testDb  = 'mipro_test'
$goldenDb = 'mipro_golden'   # the fixed snapshot the clone is made from (scripts\golden_snapshot.ps1)
$dbUser  = if ($env:MIPRO_DB_USER) { $env:MIPRO_DB_USER } else { 'root' }
$auth    = @('-u', $dbUser)
if ($env:MIPRO_DB_PASS) { $auth += "-p$($env:MIPRO_DB_PASS)" }
$authStr = $auth -join ' '

if ($Port -eq 8085) { throw 'Port 8085 is the live server; choose another port.' }
if ($RefreshGolden -and $GoldenReason.Trim() -eq '') { throw '-RefreshGolden needs -GoldenReason "after batch N (docs/reports/batchN_mi_pro_apply.md)" (one line in tests\golden\GOLDEN.md).' }

# One run at a time on this machine (any checkout): every run re-clones mipro_test / mipro_preapply, so a second run
# started while the first is in its acceptance suite wipes the first one's data (2026-12-09: two failures that were only
# that). The mutex is released when this process ends, even if it is killed.
$runMutex = New-Object System.Threading.Mutex($false, 'Global\mipro_run_tests')
# One queue (2026-12-10, after three runs lost to the environment): a second full run WAITS for the first instead of
# aborting; MIPRO_RUN_WAIT_MIN (default 240) bounds the wait. Targeted suites may run in parallel, each on its own DB.
$runOwned = try { $runMutex.WaitOne(0) } catch [System.Threading.AbandonedMutexException] { $true }   # an earlier run was killed: ours now
if (-not $runOwned) {
    $waitMin = if ($env:MIPRO_RUN_WAIT_MIN) { [int]$env:MIPRO_RUN_WAIT_MIN } else { 240 }
    Write-Host "QUEUED: another run_tests is running on this machine; waiting up to $waitMin min for it to end ($(Get-Date -Format s))."
    $runOwned = try { $runMutex.WaitOne([TimeSpan]::FromMinutes($waitMin)) } catch [System.Threading.AbandonedMutexException] { $true }
    if (-not $runOwned) {
        Write-Host "ABORT: the other run_tests did not end within $waitMin min."
        exit 2
    }
    Write-Host "DEQUEUED: starting at $(Get-Date -Format s)."
}

# Own temp folder per run (2026-12-10: m45 lost 1.11 #1 to a locked shared %TEMP%\mipro_no_number.csv). TMP/TEMP are
# inherited by PHP (sys_get_temp_dir / tempnam), the test server and every child process. It sits in the machine's
# local temp, outside D:\mi-pro, so the Drive sync cannot lock it. Not removed afterwards (no deletions); one folder per run.
$runId  = (Get-Date -Format 'yyyyMMdd_HHmmss') + "_$PID"
$runTmp = Join-Path ([System.IO.Path]::GetTempPath()) "mipro_run_$runId"
New-Item -ItemType Directory -Force $runTmp | Out-Null
$env:TMP = $runTmp; $env:TEMP = $runTmp; $env:MIPRO_RUN_TMP = $runTmp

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
Write-Log "RUN TMP: $runTmp"
# Runs a native command, echoing stdout+stderr to the console and the log; returns its exit code. $capture (a
# List[string]) also keeps the lines - the suites' «FAIL:» lines are counted from it (batch 33 d).
function Invoke-Logged([string]$exe, [string[]]$argList, $capture = $null) {
    $ErrorActionPreference = 'Continue'   # PS 5.1 wraps native stderr lines as errors; here they are log lines
    & $exe @argList 2>&1 | ForEach-Object { $l = "$_"; Write-Log $l; if ($null -ne $capture) { $capture.Add($l) } }
    return $LASTEXITCODE
}
# batch 33 d (full runs m54 / m57): a suite's verdict = its exit code AND its «FAIL:» lines (Get-SuiteVerdict)
. (Join-Path $PSScriptRoot 'suite_verdict.ps1')

# --- 0. pre-flight: every file from outside the code is there with its recorded SHA-256 (seconds), else stop now
if ((Invoke-Logged $php @((Join-Path $PSScriptRoot 'preflight.php'))) -ne 0) {
    Write-Log '=== ABORT: pre-flight failed (PREFLIGHT MISSING lines above) - nothing was run ==='
    $logWriter.Dispose()
    exit 2
}

# --- 1. the fixed snapshot: refreshed from live only with -RefreshGolden, verified on every run, then copied
$goldenScript = Join-Path $root 'scripts\golden_snapshot.ps1'
if ($RefreshGolden) {
    Write-Log "=== -RefreshGolden: $goldenDb made again from $liveDb (read only) - reason: $GoldenReason ==="
    if ((Invoke-Logged 'powershell' @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $goldenScript, '-Mode', 'refresh', '-Reason', $GoldenReason)) -ne 0) { throw "Refreshing $goldenDb from $liveDb failed." }
}
if ((Invoke-Logged 'powershell' @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $goldenScript, '-Mode', 'verify')) -ne 0) { throw "$goldenDb is not the recorded snapshot (tests\golden\GOLDEN.md) - see storage\logs\golden_snapshot_verify.log." }
# fresh clone of the snapshot (cmd pipe keeps the dump byte-exact; PowerShell pipes would re-encode it)
& "$mysqlBin\mysql.exe" @auth -e "DROP DATABASE IF EXISTS ``$testDb``; CREATE DATABASE ``$testDb`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
if ($LASTEXITCODE -ne 0) { throw 'Could not create the test database.' }
cmd /c "`"$mysqlBin\mysqldump.exe`" $authStr --single-transaction --routines --no-tablespaces $goldenDb | `"$mysqlBin\mysql.exe`" $authStr $testDb"
if ($LASTEXITCODE -ne 0) { throw 'Cloning the golden snapshot into the test DB failed.' }
Write-Log "Cloned $goldenDb -> $testDb (fixed snapshot, tests\golden\GOLDEN.md; live $liveDb not read)"
# The suites sign in with the project's test password: set it on the CLONE only, so the live owner password stays
# private and can be anything (tests\SetTestAdminPassword.php refuses any DB but a mipro_test one).
if ((Invoke-Logged $php @((Join-Path $PSScriptRoot 'SetTestAdminPassword.php'), $testDb)) -ne 0) { throw 'Could not set the test admin password on the clone.' }

# --- 2. test environment (inherited by the test server and the suites)
$env:MIPRO_DB_NAME       = $testDb
$env:MIPRO_FIXED_NOW     = [string][DateTimeOffset]::UtcNow.ToUnixTimeSeconds()   # one «now» for the whole run (D-14 day count; a run across midnight stays stable)
$env:MIPRO_TEST_BASE_URL = "http://127.0.0.1:$Port"
$env:MIPRO_BACKUP_DIR    = Join-Path $root 'storage\test_backups'
$env:MIPRO_ENV           = 'development'   # test server prints PHP diagnostics so tests can catch them
# attachments of the suites and the test server go to their own folder, never among the real documents; it gets a copy
# of the files the clone's documents point to (tests\PrepareTestUploads.php reads storage\uploads, never writes it)
$env:MIPRO_UPLOADS_DIR   = Join-Path $root 'storage\test_uploads'
if ((Invoke-Logged $php @((Join-Path $PSScriptRoot 'PrepareTestUploads.php'))) -ne 0) { throw 'Could not prepare the test attachments folder.' }

# --- 2b. Phase 1 (master plan) step list, in the step-9 order. It was APPLIED to live mi_pro on 2026-12-06 18:19
#         (docs\reports\phase1_step9_apply.md), so the clone (of mipro_golden) already carries it. scripts\apply_phase1.ps1 still parses
#         this array by name ($pendingSteps; it skips the tests\ and --dry-run entries) - keep the name.
#         RN-001: 010 (OLAP headers: contract, type, year) runs BEFORE 005/008, so their code and price corrections
#         are made on the order's corrected contract. 010 needs the staged OLAP data (007 + import) and the 009 key.
#         RN-007/RN-008: 011 (one BOQ row per answered site question, R-04 archive, rules re-evaluated) runs LAST -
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
    'database\migrations\012_site_question_split.php',
    'database\migrations\013_trench_review_inheritance.php --dry-run',
    'database\migrations\013_trench_review_inheritance.php',
    'database\migrations\014_site_answer_trench_overlap_rule.php --dry-run',
    'database\migrations\014_site_answer_trench_overlap_rule.php',
    'database\migrations\015_trench_row_source.php --dry-run',
    'database\migrations\015_trench_row_source.php',
    'database\migrations\016_rn037_link_external_rows.php --dry-run',
    'database\migrations\016_rn037_link_external_rows.php',
    # batch 2 (RN-061 M12 archive tables + the owner's decisions on order 172): written for the state of live mi_pro
    # after batch 1, so it has NO --dry-run entry here (2c would run it on the 2026-12-06 pre-apply dump, where order 172
    # is not in that state and 017 refuses by design) - its --dry-run runs in 2d on the clone ($notYetLive).
    'database\migrations\017_batch2_archive_tables_order172.php',
    # batch 2 (owner 2026-12-07): archive the 4 test lines of order 252042997 - like 017, its --dry-run runs in 2d only
    'database\migrations\018_archive_test_rows_order4.php',
    # batch 2 (owner 2026-12-07): users.disabled_at + login_throttle, the 4 trial accounts disabled
    'database\migrations\019_account_lock_login_throttle.php',
    # batch 3 (owner 2026-12-07): earthing questions Q-12 / Q-12B + the owner's answers on order 172 - written for the
    # state of live mi_pro (no --dry-run entry here, like 017: its --dry-run runs in 2d on the clone, $notYetLive)
    'database\migrations\020_earthing_questions_order172.php',
    # batch 3 (owner 2026-12-07): archive the two lines «auto prepare» added to order 252065378 on live - dry-run in 2d
    'database\migrations\021_archive_unwanted_rows_order74.php',
    # DB-1 (applied to live mi_pro on 2026-12-08 00:40 from the track-ui work): the material links table
    'database\migrations\022_material_item_links.php',
    # batch 4 (owner 2026-12-08): take back the owner's trial on live, then 023 restores the link statuses from the seed
    # file - 024 must stay before 023 here (023 alone cannot restore rows the trial marked as confirmed)
    'database\migrations\024_revert_owner_test_2026_12_08.php',
    'database\migrations\023_seed_material_links_csv.php',
    # batch 5 (B-007, owner 2026-12-08): the missing items of order 172 + rule V-42 - its --dry-run runs in 2d only
    'database\migrations\025_b007_order172_missing_items.php',
    # batch 6 (owner 2026-12-08): the as-built drawing quantities of order 172 - its --dry-run runs in 2d only
    'database\migrations\026_order172_drawing_quantities.php',
    # batch 7 (owner 2026-12-08, rule R2 - a termination counts at a connected end only): the registry text of K-02 / K-08 only (no order
    # data, no money) - its --dry-run runs in 2d only
    'database\migrations\027_k02_connected_ends.php',
    # batch 7 (owner 2026-12-08 «مش أنا — أرشفهم»): archive again the two lines auto-prepare re-added to order 74 on live
    # at 16:24:52 (same as 021) - written for the state of live mi_pro, its --dry-run runs in 2d only
    'database\migrations\028_rearchive_unwanted_rows_order74.php',
    # batch 8 (owner 2026-12-08, DB audit §8 steps 1-4): schema only - approved-version lines, unique version number,
    # planned material quantity - its --dry-run runs in 2d only
    'database\migrations\029_version_items_planned_qty.php',
    # batch 8: archive line 307020002 re-added to order 74 on live at 19:07:55 by applying the suggestion again
    'database\migrations\030_archive_readded_307020002_order74.php',
    # batch 8 (owner «Not intended - archive»): the sketch push of 19:22:38 on order 172 (trench rows 649-651) archived and
    # the trench calculation run again - 172 back to 1,150,702.74 / 78,135.56
    'database\migrations\031_archive_sketch_push_order172.php',
    # batch 8 (owner «Apply all three», docs\RECON_172_2026-12-08.md): 304010201 x81, 304010203 x48, 305020407 x12 on 172
    'database\migrations\032_order172_recon_lines.php',
    # batch 9 (owner 2026-12-08 23:30 «رجّعه + صلّح القاعدة»): line 1157 (305020102 x19) back on 172 after the all-zero
    # drawing-counts save of 22:04:53 - 172 back to 1,157,761.74 / 78,666.86 - its --dry-run runs in 2e only (live-state dump)
    'database\migrations\033_restore_drawing_counts_save_order172.php',
    # batch 10 (owner 2026-12-09 «ليه مش بتكتب اسم الاستشاري في كل البيانات»): work_orders.consultant_name + the consultant
    # of every order from «سجل الإنشاءات» (database\data\consultants_horus_sheet_2026-12-09.csv), no totals change - NOT
    # on live yet and written for the snapshot state: first applied on the clone in 2d ($firstApplyOnClone)
    'database\migrations\034_work_order_consultant.php',
    # UDS materials (owner 2026-12-09 «لا ماياخدش المصروفه من uds لان العمود خاص بكمية المستودع»): PLANNED <- the UDS
    # «الكمية الفعلية», ISSUED <- the warehouse «المستخدم بالموقع» only; UDS values found in ISSUED archived
    # (wo_materials_archive) then moved out, no totals change - NOT on live yet and written for the snapshot state: first
    # applied on the clone in 2d ($firstApplyOnClone)
    'database\migrations\035_fill_planned_and_issued.php',
    # catalog fix (docs\audit_102000003_prices_2026-12-09.md, «كل أمر بعقده», owner 2026-12-09): the 17 shifted 2021
    # prices (PriceList212.csv + the 2021 contract file), consultant = a % of the contractor price (2021 12 %, a 2026 item
    # without a consultant line 8 %, lab items 0, no consultant before the 2021 contract), open orders repriced - NOT on
    # live yet and written for the snapshot state: first applied on the clone in 2d ($firstApplyOnClone)
    'database\migrations\037_consultant_price_no_supervision.php',
    # catalog sweep leftovers after 037 (round 4): consultant prices DECIMAL(14,4), 7 items new in 2026 without a 2021
    # price, 611's 2021 price, 404000001-3 consultant 0, 301010310 / 801000005 = 0.075 / 0.128, lab unit EA - after 037
    # (refused without it); NOT on live yet: first applied on the clone in 2d ($firstApplyOnClone)
    'database\migrations\038_catalog_sweep_leftovers.php',
    # plan B2 port (owner 2026-12-08 «اعتمد السبعة»): site questions Q-10B / Q-10C, rule V-12D (D-12D), V-47 v2 (R-04 / ق-و) -
    # no money; NOT on live yet and written for the snapshot state: first applied on the clone in 2d ($firstApplyOnClone)
    'database\migrations\039_b2_station_questions_rules.php',
    # batch 11 (team qty, owner 2026-12-09): wo_trench_rows.curbs - R-11 bills curbs 306020012 only on a tile row flagged
    # «بردورات» (the rows billed today are flagged, no money change); the trench frame edits it. NOT on live yet: $firstApplyOnClone
    'database\migrations\045_trench_curbs_flag.php',
    # batch 11 (team qty): sketch check rules V-53..V-57 in the rule registry (warnings only, no money)
    'database\migrations\046_sketch_check_rules.php',
    # batch 11 (team materials): material -> execution item links from the SEC assembly tables, no money
    'database\migrations\050_material_exec_links.php',
    # batch 11 (team rules): rules V-48 / V-49 (304 / 305 from the package material list), no money
    'database\migrations\055_asbuilt_source_rules.php',
    # batch 11 (team rules): equipment site questions on 802 / 804, no money
    'database\migrations\056_equipment_questions_802_804.php',
    # batch 11 (owner 2026-12-09 «وصف المادة ... بيجي من الكتالوج»): the system-written material descriptions -> the catalog's
    'database\migrations\057_material_catalog_descriptions.php',
    # batch 12 (owner 2026-12-09, 262089911 «كل كمية من مصدرها»): the stored warehouse statements read again cell by cell
    'database\migrations\060_batch12_reread_warehouse_statements.php',
    # batch 13 (HORUS port P6a, spec §2.4 / §5.4): the five network tables (routes, links, nodes, ports, connections) - new
    # tables only, no row of an existing table, no money. NOT on live yet: $firstApplyOnClone
    'database\migrations\040_wo_network_nodes.php',
    # RN-038 (wip-rn038-network): rule V-43 in the registry (info B, shown beside the drawing comparison) - rules /
    # rule_versions only, no money. NOT on live yet: $firstApplyOnClone
    'database\migrations\042_v43_network_ends_rule.php',
    # ROADMAP 3.0B (RN-011): the owner's certificate formulas as the cell-level source of the 78 material -> item links (no new
    # link, no money). NOT on live yet: $firstApplyOnClone
    'database\migrations\043_owner_formula_links.php',
    # batch 14 (team prices, docs\team_prices_2021_decision_2026-12-09.md): 061 marks the 2021 items cancelled in 2026 on the
    # catalog (no money); 062 registers V-58 / V-59 (refuses an ID taken with another title); 063 archives the 2021 lab lines
    # of 2026-contract orders (172 -8,423.00; refused if an order is approved / locked); 064 moves the 2021 EA price of
    # 204010201 / 311000030 to their own «21/...» rows (no money). NOT on live yet: $firstApplyOnClone
    'database\migrations\061_catalog_cancelled_2026.php',
    'database\migrations\062_register_price_rules.php',
    'database\migrations\063_archive_cancelled_2021_lines_2026.php',
    # ق-ط (2), owner 2026-12-10: the second line a drawing-reader proposal added for an item already on the order archived
    # (live 172: line 3426 = 305020102 x19 next to 1157). None on the snapshot (changed 0). NOT on live yet: $firstApplyOnClone
    'database\migrations\070_drawing_proposal_duplicates.php',
    'database\migrations\064_catalog_2021_unit_rows.php',
    # refs type A (docs/owner_questions_from_refs_2026-12-09.md, ق-هـ): the 4 hand-typed 402 orders (#49 / #51 / #58 / #61)
    # take their OLAP job by scope (V-30: no meter job 801 for an order with line work); header only, no money.
    # NOT on live yet: $firstApplyOnClone
    'database\migrations\065_olap_header_by_scope.php',
    # refs type A (ق-ط, RN-059): the tile / curbs R-11 lines of the 8 pre-git orders #44-#63 whose row soil is not
    # «باستخدام نواتج الحفريه» archived (T21 / T26 BQ9): -2,072.64 / -150.54. NOT on live yet: $firstApplyOnClone
    'database\migrations\066_r11_tile_curbs_soil.php',
    # Phase 1 engine (owner decisions D1-D5 2026-12-10, audit 3a): the orders built from the fixed readers / inferences derived
    # again by the fixed engine (#16, #44-#63, #173, #22696; never #74 / #172; #172 and #4 money-gated); adds the column
    # wo_boq_items.excluded_from_total (lab / VLF lines with no certificate out of the totals). NOT on live yet: $firstApplyOnClone
    'database\migrations\072_phase1_engine_rederive.php',
    # batch 22 (owner 2026-12-10 L-10 / coordinator L-37, docs\reports\batch22_permits_lab_decided.md): rules V-33 / V-13 /
    # V-08B / S-07 a new version each, the Contracts.xlsx confirmation on the 17 lab rows, decided_by of five rules; no money.
    # Written for the golden AFTER batch 20 (075 applied, so the decided_by columns exist). It runs before the suites, so
    # Suite B20-7's re-run of 075 finds decided_by already = RuleRegistry::DECIDED_BY (changed=0). --dry-run wins over
    # --apply in 077 (the first-apply dry run appends it). NOT on live yet: $firstApplyOnClone - remove after batch 22 is
    # live + -RefreshGolden
    'database\migrations\077_batch22_permits_lab_decided.php --apply',
    # batch 24 (coordinator decision 2026-12-10, docs\reports\batch24_ocr_python.md): OCR row #179 (#172, document #173,
    # read by pdftotext only - the first python on PATH had no PyMuPDF) archived, then #173 read again by the page reader into
    # #179; only that row, no money. Reads the file from MIPRO_UPLOADS_DIR (storage\test_uploads, a copy) and needs a Python
    # with PyMuPDF. --dry-run wins over --apply in 079. NOT on live yet: $firstApplyOnClone - remove after batch 24 is live
    # + -RefreshGolden
    'database\migrations\079_batch24_ocr_reread_179.php --apply',
    # batch 26 (owner 2026-12-10 «أيوه، يمشي عليه», docs\order4_exam_vs_submitted_p3_2026-12-10.md): order #4 (252042997) =
    # the submitted statement p3 without the 7 D lines: the 10 p1 segments + 2 joint boxes (owner_doc) -> engine lines, the
    # calc_excel / Q-05 / 301010101 / 301010204 lines archived, Q-05 44,155.8 -> 57,336, the non-engine lines with source_ref;
    # #4 4,573,114.02 / 548,773.69 -> 6,173,404.77 / 739,076.25 (Suite O4). --dry-run wins over --apply in 081. NOT on live
    # yet: $firstApplyOnClone - remove after batch 26 is live + -RefreshGolden
    'database\migrations\081_order4_submitted_statement.php --apply',
    # batch 27 (the owner's guide v2 p3 check 1, docs\reports\batch27_guide_v2.md): order #46 (262027502) = the drawing
    # table's surface split (asphalt 32 + CONC 3 = the marks 35) through the engine + rules V-60 / V-61 / S-14; #46
    # 5,292.80 / 338.56 -> 5,603.45 / 371.29 (Suite B27). Reads doc #6 from MIPRO_UPLOADS_DIR with the drawing reader (a
    # Python with PyMuPDF). --dry-run wins over --apply in 082. NOT on live yet: $firstApplyOnClone - remove after batch 27
    # is live + -RefreshGolden
    'database\migrations\082_batch27_guide_v2.php --apply',
    # batch 28 (coordinator 2026-12-10, docs\catalog_v3_and_trench_calc_check_2026-12-10.md): the owner's catalog v3 20-region
    # prices as a READ-ONLY reference table ref_region_prices (source «ملف المالك v3», data file hash checked; region 1 جدة =
    # the catalog price 920/920 and 788/788 by code_2021) - display / comparison only, no order / line / price / money.
    # --dry-run wins over --apply in 083. NOT on live yet: $firstApplyOnClone - remove after batch 28 is live + -RefreshGolden
    'database\migrations\083_region_prices_reference.php --apply',
    # batch 29 (foundation closeout 2026-12-10): 085 archives #22696 (wo 5540260 from a UUID file name) and moves «ready»
    # orders with 0 counted BOQ lines to «review» (audit each); 086 = four rule decisions (K-06 official, G-03 engineering,
    # V-22 warning, V-42 owner B-007). No money. --dry-run wins over --apply. NOT on live yet: $firstApplyOnClone
    'database\migrations\085_batch29_closeout.php --apply',
    'database\migrations\086_batch29_rule_decisions.php --apply',
    # batch 27b (review M-3 of 22795da4): V-23 v2 (the drawing table «تمديد» source, docs\drawing_symbols_guide_v2:55) in
    # rules / rule_versions, decided_by official; no money (Suite B27 B27-10 / B27-12). --dry-run wins over --apply in 084.
    # NOT on live yet: $firstApplyOnClone - remove after batch 27b is live + -RefreshGolden
    'database\migrations\084_v23_v2_drawing_table.php --apply',
    # batch 30 (coordinator 2026-12-11): 087 = SCHEMA ONLY for the sections of a bundle PDF (wo_documents.doc_type + 6 kinds,
    # parse_status + 'split', parent_doc_id / page_from / page_to / kind_confidence / kind_why); no document is split, no
    # data row changes (changed_orders = 0). --dry-run wins over --apply (it ALTERs nothing). NOT on live yet:
    # $firstApplyOnClone - remove after batch 30 is live + -RefreshGolden
    'database\migrations\087_b30_bundle_sections.php --apply',
    # board item 5 (coordinator 2026-12-11): 088 = the titles of V-21 / V-22 / S-01 «مواد الأمر» instead of «SAP» (title only, no
    # money). NOT on live yet: $firstApplyOnClone - remove after its batch is live + -RefreshGolden
    'database\migrations\088_warehouse_recon_rule_titles.php --apply',
    # batch 32 (coordinator 2026-12-11): 089 = the rules rows of V-59 (L-21) / V-33 (G2: SAP never a missing-before-155
    # document) = the registry, a rule version each (rules text only, no money). NOT on live yet: $firstApplyOnClone - remove
    # after batch 32 is live + -RefreshGolden
    'database\migrations\089_rule_rows_v59_v33.php --apply',
    # batch 35 (coordinator 2026-12-11, L-41): 090 = wo_trench_rows.paver_source / paver_confirmed_by / paver_confirmed_at
    # (schema + backfill; notes / BOQ / totals untouched, its own gates). NOT on live yet: $firstApplyOnClone - remove after
    # batch 35 is live + -RefreshGolden
    'database\migrations\090_trench_paver_source.php --apply',
    # batch 37 (coordinator 2026-12-12, docs\reports\exit_test_gaps_analysis_2026-12-12.md): 091 = one proposed link row
    # 8372001 -> 309010503 (2021, from the approved statement of 252062016); 092 = the S-04 suggestions (items by work type)
    # switched off by the rules row (is_active = 0, a new rule version). No order, no line, no money. --dry-run wins over
    # --apply. NOT on live yet: $firstApplyOnClone - remove after batch 37 is live + -RefreshGolden
    'database\migrations\091_breaker_400a_link.php --apply',
    'database\migrations\092_s04_off.php --apply',
    # refs type A (ق-س): database\migrations\067_drawing_counts_from_reader.php (wo_drawing_counts of 172 from the drawing
    # reader, compare mode) is held out of the run: its counts raise V-22 on 172 (19 SP vs 26 SAP kits) and the V-22
    # decision is the owner's. Add it here (and to $firstApplyOnClone) once that decision is recorded.
    # last step of batch 10 and batch 11: recalc_all after the steps above (rules re-evaluated; the money gate expects no change)
    'scripts\recalc_all_step.php'
)
# Steps written AFTER the live apply of 2026-12-06 18:19 (not on mi_pro yet): in 2d they first run for real on the clone
# (right after their --dry-run there proved that nothing persistent changes), then the normal re-run must change nothing.
# Remove a step from this list once scripts\apply_phase1.ps1 has applied it to live mi_pro.
#   013 (RN-016 item 3 / OR-32) and 014 (V-39) were applied to live mi_pro on 2026-12-07 01:22
#   (docs\reports\phase1_step13_apply.md): removed from this list - the clone carries them, so they only re-run for
#   idempotency. Their first-apply dry-run on the clone stays recorded in docs\reports\migration013_mipro_test_dryrun.md.
#   RN-023 / RN-031: 015 (wo_trench_rows source columns: source_ref, confidence_tier, ext_key UNIQUE per order, mv_size,
#   lv_size, calc_excluded - schema only; written by the segment-review importer scripts\import_horus_review.php).
#   RN-037 / RN-041: 016 (rows 862 / 863 of order 74 linked to their catalog items, 2021 price of 901210000, rules
#   V-44 / V-45) - batch 1 (scripts\apply_batch.ps1).
#   015 and 016 were applied to live mi_pro by batch 1 on 2026-12-07 11:46 (docs\reports\batch1_mi_pro_apply.md):
#   removed from this list - the clone carries them, so they only re-run for idempotency.
#   Batch 2: 017 (wo_materials_archive / wo_qty_calc_rows_archive for review M12 + the owner's decisions on order 172,
#   docs\reports\order172_owner_decisions_batch2_spec.md) - scripts\apply_batch.ps1 -Batch 2.
#   Batch 2 also RE-RUNS 011 on live (RN-007 / RN-008): order 252042997 (#4) got a Q-05 answer on live 2026-12-07 12:11
#   through «accept all suggested» (answer only, BOQ row untouched - kept as is by review H-2, now audited as
#   site_answer.accepted_bulk), so
#   until batch 2 is applied the clone has one answer 011 still syncs (money-neutral: row #10 adopted, calc_excel ->
#   manual, #4 total unchanged). Listed here = its dry-run changes nothing, its first run syncs that row, and the re-run
#   after it must change nothing (same rule as every step).
#   Batch 2 was applied to live mi_pro on 2026-12-07 15:11 (docs\reports\batch2_mi_pro_apply.md): 011 and 017-019 are
#   removed from this list - the clone carries them, so they only re-run for idempotency. Their first-apply dry-runs on
#   the clone stay recorded in docs\reports\migration01*_mipro_test_dryrun.md.
#   Batch 3 was applied to live mi_pro on 2026-12-07 23:39 (docs\reports\batch3_mi_pro_apply.md): 020 and 021 are removed.
#   Batch 4 was applied to live mi_pro on 2026-12-08 02:50 (docs\reports\batch4_mi_pro_apply.md): 024 and 023 are removed.
#   Batch 5 was applied to live mi_pro on 2026-12-08 (docs\reports\batch5_mi_pro_apply.md): 025 is removed.
#   Batch 6 was applied to live mi_pro on 2026-12-08 16:05 (docs\reports\batch6_mi_pro_apply.md): 026 is removed.
#   Batch 7 was applied to live mi_pro on 2026-12-08 17:31 (docs\reports\batch7_mi_pro_apply.md): 027 and 028 are removed.
#   Batch 8 was applied to live mi_pro on 2026-12-08 21:23 (docs\reports\batch8_mi_pro_apply.md): 029, 030, 031 and 032
#   are removed - the snapshot carries them, so they only re-run for idempotency.
#   From batch 8 on, the clone is made from the fixed snapshot `mipro_golden` (= live right after the last applied batch,
#   tests\golden\GOLDEN.md), not from live. A step listed here is written for the state of live mi_pro, which can be
#   AFTER the snapshot (a click on live - scripts\drift_report.php lists them): it is skipped on the clone and runs in 2e
#   (--dry-run, first apply, re-run) on a FIXED dump of live taken for it (scripts\golden_snapshot.ps1 -Mode capture,
#   $liveStateDump / $liveStateSha256). After a batch is applied: remove its steps here AND refresh the snapshot
#   (tests\run_tests.ps1 -RefreshGolden); then they re-run on the clone for idempotency like every step.
#   Batch 9 (033) is written for live after the 22:04:53 save on 172 (the snapshot still has line 1157 active and 172 at
#   1,157,761.74): it runs in 2e only, on mi_pro_livestate_20261208_234301.sql.
$notYetLive = @()   # 033 applied on live mi_pro in batch 9 (2026-12-09 01:57) - now part of the golden snapshot
# Steps NOT on live yet that do not depend on a live change after the snapshot (the snapshot IS the state they are
# written for): in 2d they get the full first-apply check ON THE CLONE - --dry-run (no data change), first apply, re-run
# (no data change) - so the suites run on the clone with them applied. After the batch is applied on live: remove the step
# here AND refresh the snapshot (-RefreshGolden); then it only re-runs for idempotency like every step.
#   Batch 10 (034): the consultant of every order (scripts\apply_batch.ps1 -Batch 10) - Suite BJ checks it on the clone.
#   OLAP action-203 date (2026-12-09, wip-olap-cert): scripts\import_olap.php now adds olap_work_orders.network_done_at
#   and fills it (652 jobs) - first apply on the clone (its --dry-run only lists the DDL), then the re-run must change
#   nothing; Suites BN / BH check it. Remove it here after the gated batch runs import_olap.php on live + -RefreshGolden.
#   Batch 10 was applied to live mi_pro on 2026-12-09 14:14 (docs\reports\batch10_mi_pro_apply.md): 034, import_olap.php,
#   035, 037, 038, 039 and recalc_all_step.php are removed from this list - the snapshot carries them, so they only
#   re-run for idempotency like every step.
#   Batch 11 (scripts\apply_batch.ps1 -Batch 11): 045, 046, 050, 055, 056, 057 and the recalc_all after them - first applied on the clone.
#   (batch 11 is live since 2026-12-09 18:48; the golden is refreshed after batch 12, then 045..057 leave this list)
#   Batch 12 (scripts\apply_batch.ps1 -Batch 12): 060 - first applied on the clone.
#   Batch 13 (scripts\apply_batch.ps1 -Batch 13): 040 - first applied on the clone (its --dry-run only lists the DDL).
#   Batch 14 (061, 062, 063, 070, 064 + recalc_all) is live since 2026-12-10 02:18 (docs\reports\batch14_mi_pro_apply.md); the golden
#   is refreshed after it: 061..064 / 070 only re-run for idempotency.
#   Batch 22: the batch-20 relaxation of 010 (first apply on the clone, scoped to WO 92030727) is removed - 010 is back to
#   the strict re-run check (the golden is refreshed from live after batch 20 is deployed, -RefreshGolden).
$firstApplyOnClone = @('database\migrations\042_v43_network_ends_rule.php', 'database\migrations\043_owner_formula_links.php', 'database\migrations\065_olap_header_by_scope.php', 'database\migrations\066_r11_tile_curbs_soil.php', 'database\migrations\072_phase1_engine_rederive.php', 'database\migrations\077_batch22_permits_lab_decided.php --apply', 'database\migrations\079_batch24_ocr_reread_179.php --apply', 'database\migrations\081_order4_submitted_statement.php --apply', 'database\migrations\082_batch27_guide_v2.php --apply', 'database\migrations\083_region_prices_reference.php --apply', 'database\migrations\085_batch29_closeout.php --apply', 'database\migrations\086_batch29_rule_decisions.php --apply', 'database\migrations\084_v23_v2_drawing_table.php --apply', 'database\migrations\087_b30_bundle_sections.php --apply', 'database\migrations\088_warehouse_recon_rule_titles.php --apply', 'database\migrations\089_rule_rows_v59_v33.php --apply', 'database\migrations\090_trench_paver_source.php --apply', 'database\migrations\091_breaker_400a_link.php --apply', 'database\migrations\092_s04_off.php --apply')   # 091 / 092: remove after batch 37 is live + -RefreshGolden; 088 / 089: remove after batch 32 is live + -RefreshGolden; 087: remove after batch 30 is live + -RefreshGolden; 082: remove after batch 27 is live + -RefreshGolden; 083: remove after batch 28 is live + -RefreshGolden; 085 / 086: remove after batch 29 is live + -RefreshGolden; 084: after batch 27b; 077: remove after batch 22 is live + -RefreshGolden; 079: remove after batch 24 is live + -RefreshGolden; 081: remove after batch 26 is live + -RefreshGolden; RN-038 V-43 + 3.0B formula links (not live yet); batches 11, 12 and 13 are live (2026-12-09 18:48 / 20:46 / 21:58) and the golden is refreshed after batch 13: 040..060 only re-run for idempotency
#   039: plan B2 port - Q-10B / Q-10C, V-12D (D-12D), V-47 v2 (R-04 / ق-و); no money - Suite BO checks it on the clone.
#   037: the shifted 2021 prices + the consultant % per year (docs\audit_102000003_prices_2026-12-09.md) - Suite BM checks it on the clone.
#   UDS materials (035): PLANNED / ISSUED of every order from its screens, UDS values in ISSUED archived then moved out -
#   Suite BK checks it on the clone.
#   038: the catalog sweep leftovers after 037 (its --dry-run widens the columns and narrows them back) - Suite BM too.
function Invoke-Step([string]$step, [string]$db) {
    $parts = $step -split ' '
    $ErrorActionPreference = 'Continue'
    $lines = New-Object System.Collections.Generic.List[string]
    & $php @(@((Join-Path $root $parts[0])) + @($parts | Select-Object -Skip 1)) 2>&1 | ForEach-Object { $s = "$_"; Write-Log $s; $lines.Add($s) }
    $code = $LASTEXITCODE
    if ($code -ne 0) { Write-Log "Phase 1 step $step failed on $db (exit $code)."; throw "Phase 1 step $step failed on $db." }
    return , $lines
}
# "rows:CHECKSUM TABLE EXTENDED" of every base table (tests\TableChecksums.php, read-only, test DBs only) -> hashtable.
function Get-DataSignature([string]$db) {
    $ErrorActionPreference = 'Continue'
    $out = @(& $php (Join-Path $root 'tests\TableChecksums.php') $db 2>&1 | ForEach-Object { "$_" })
    if ($LASTEXITCODE -ne 0) { throw "Checksums of $db failed: $($out -join ' ')" }
    $json = $out | Where-Object { $_ -like '{*' } | Select-Object -Last 1
    if (-not $json) { throw "Checksums of $db returned nothing." }
    $h = @{}
    foreach ($p in (ConvertFrom-Json $json).PSObject.Properties) { $h[$p.Name] = "$($p.Value)" }
    return $h
}

# --- 2c. Pre-apply checks (the --dry-runs: 011 / 012 / 013) on the state they were written for: `mipro_preapply`,
#         restored from the byte-exact mysqldump taken right before the live apply (SHA-256 recorded in
#         docs\reports\phase1_step9_apply.md), then every step up to the last --dry-run of the list. Suites AC / AD compare these dry-run reports with the recorded live
#         apply reports (docs\reports\migration011_mi_pro_apply.md, migration012_mi_pro_apply.md). Dropped afterwards.
$preApplyDb     = 'mipro_preapply'
$preApplyDump   = Join-Path $root 'storage\backups\keep\mi_pro_phase1_step9_20261206_181829.sql'
$preApplySha256 = '5fc5f7c2aad6c2742c2e63122d9a3b57c968390388c31509d8e86121c89bf4a3'
if ($preApplyDb -eq $liveDb -or $preApplyDb -eq $testDb) { throw 'The pre-apply DB must be its own schema.' }
if (-not (Test-Path $preApplyDump)) { throw "Pre-apply dump missing: $preApplyDump" }
if ((Get-FileHash -Algorithm SHA256 $preApplyDump).Hash.ToLower() -ne $preApplySha256) { throw "Pre-apply dump SHA-256 differs from the recorded one: $preApplyDump" }
$lastDryRun = -1
for ($i = 0; $i -lt $pendingSteps.Count; $i++) { if ($pendingSteps[$i] -match '--dry-run') { $lastDryRun = $i } }
try {
    & "$mysqlBin\mysql.exe" @auth -e "DROP DATABASE IF EXISTS ``$preApplyDb``; CREATE DATABASE ``$preApplyDb`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    if ($LASTEXITCODE -ne 0) { throw 'Could not create the pre-apply database.' }
    # cmd redirection feeds the dump byte-exact (PowerShell pipes would re-encode it) - same as scripts\apply_phase1.ps1
    cmd /c "`"$mysqlBin\mysql.exe`" $authStr --default-character-set=utf8mb4 $preApplyDb < `"$preApplyDump`""
    if ($LASTEXITCODE -ne 0) { throw 'Restoring the pre-apply dump failed.' }
    Write-Log "Restored $preApplyDump (SHA-256 $preApplySha256) -> $preApplyDb"
    $env:MIPRO_DB_NAME = $preApplyDb
    for ($i = 0; $i -le $lastDryRun; $i++) { $null = Invoke-Step $pendingSteps[$i] $preApplyDb }
    Write-Log "PRE-APPLY checks on ${preApplyDb}: steps 1-$($lastDryRun + 1) of `$pendingSteps passed (through the last --dry-run: $($pendingSteps[$lastDryRun]))."
} finally {
    $env:MIPRO_DB_NAME = $testDb
    & "$mysqlBin\mysql.exe" @auth -e "DROP DATABASE IF EXISTS ``$preApplyDb``;"
}

# --- 2c'. The clone's stored rule findings are aligned with TODAY first (tests\RefreshClockRules.php): D-14 carries a
#          day count, so warnings stored on live on an earlier calendar day would make a rule re-evaluating re-run
#          (011 / 013) report calendar drift as a change. Same-day findings keep their rows.
$null = Invoke-Step 'tests\RefreshClockRules.php' $testDb

# --- 2d. Applied state: every migration of the list re-runs on the clone of mipro_golden (= live after the last
#         applied batch) and must change NO data
#         (per-table checksum before/after, and every change counter in its summary line = 0). import_olap upserts the
#         same rows, so only the checksum applies to it.
$changeCounters = @('changed', 'inserted', 'refreshed', 'corrected', 'no-contract-item', 'deactivated', 're-coded',
    'answers_moved', 'rows_synced', 'boq_archived', 'trench_archived', 'trench_boq_recalc', 'template_archived',
    'totals_fixed', 'rules_changed', 'review_carried', 'questions_updated', 'questions_added', 'rule_registered',
    'v38_flagged', 'orders_reevaluated', 'skipped', 'inherited', 'backfilled', 'recalculated')
$firstReports = @{}
# The signature left by the last step on a DB: nothing runs between two steps of a loop, so it IS the next step's
# «before» (same meaning, one CHECKSUM of every table less per step - plan cycle-time item 3).
$script:lastSigDb = ''
$script:lastSig = $null
function Get-CurrentSignature([string]$db) {
    if ($script:lastSigDb -eq $db -and $null -ne $script:lastSig) { return $script:lastSig }
    return Get-DataSignature $db
}
# One step on one DB: (when $firstApply) --dry-run must change no data, then the first real run; then the re-run must
# change no data (per-table checksum before / after, change counters 0).
function Test-StepIdempotent([string]$step, [string]$db, [bool]$firstApply) {
    if ($firstApply) {
        $dry0 = Get-CurrentSignature $db
        $script:lastSig = $null
        $null = Invoke-Step "$step --dry-run" $db
        $dry1 = Get-DataSignature $db
        $dryDiff = @(@($dry0.Keys) + @($dry1.Keys) | Sort-Object -Unique | Where-Object { $dry0[$_] -ne $dry1[$_] })
        if ($dryDiff.Count -gt 0) { Write-Log "DRY-RUN CHANGED DATA on ${db}: $step ($($dryDiff -join ', '))"; throw "Phase 1 step $step --dry-run changed data." }
        $firstLines = Invoke-Step $step $db
        Write-Log "FIRST APPLY on ${db}: $step (not on live yet; its --dry-run changed no data)"
        # the idempotency re-run below writes the same report file: keep the first-apply report (the real counters)
        foreach ($rl in @($firstLines | Where-Object { $_ -match '^report:\s*(.+)$' })) {
            $rp = ($rl -replace '^report:\s*', '').Trim()
            if (Test-Path -LiteralPath $rp) { $firstReports[$rp] = [System.IO.File]::ReadAllBytes($rp) }
        }
    }
    $before = if ($firstApply) { Get-DataSignature $db } else { Get-CurrentSignature $db }
    $script:lastSig = $null
    $lines = Invoke-Step $step $db
    $after = Get-DataSignature $db
    $script:lastSigDb = $db; $script:lastSig = $after
    foreach ($rp in @($firstReports.Keys)) {
        [System.IO.File]::WriteAllBytes($rp, $firstReports[$rp])
        Write-Log "KEPT first-apply report $rp (the idempotency re-run's report is in this log only)"
    }
    $firstReports.Clear()
    $diff = New-Object System.Collections.Generic.List[string]
    foreach ($t in (@($before.Keys) + @($after.Keys) | Sort-Object -Unique)) {
        if ($before[$t] -ne $after[$t]) { $diff.Add("${t}: $($before[$t]) -> $($after[$t])") }
    }
    # summary lines only (005 also prints order-172 totals as JSON, which are not change counters)
    foreach ($l in @($lines | Where-Object { $_ -match '^(APPLIED|IMPORTED|question codes)' })) {
        foreach ($m in [regex]::Matches($l, '(?<![A-Za-z0-9_\-])([A-Za-z][A-Za-z0-9_\-]*)=(\d+)')) {
            if ($changeCounters -contains $m.Groups[1].Value -and [long]$m.Groups[2].Value -ne 0) { $diff.Add("summary $($m.Value)") }
        }
        if ($l -match '^APPLIED') {
            foreach ($m in [regex]::Matches($l, '"([A-Za-z0-9_]+)":(\d+)')) {   # 008: {"already":N} is the only allowed key
                if ($m.Groups[1].Value -ne 'already' -and [long]$m.Groups[2].Value -ne 0) { $diff.Add("summary $($m.Value)") }
            }
        }
    }
    if (@($lines | Where-Object { $_ -match '^(APPLIED|IMPORTED)' }).Count -eq 0) { $diff.Add('no APPLIED / IMPORTED summary line') }
    if ($diff.Count -gt 0) {
        Write-Log "NOT IDEMPOTENT on ${db}: $step would change data: $($diff -join '; ')"
        throw "Phase 1 step $step is not idempotent on the applied state."
    }
    Write-Log "IDEMPOTENT on ${db}: $step changed no data ($($after.Count) tables checksummed, change counters 0)"
}
$runSteps = @($pendingSteps | Where-Object { $_ -notmatch '^tests[\\/]' -and $_ -notmatch '--dry-run' })
# Default: every step re-runs (FULL chain). -NewStepsOnly (plan cycle-time item 3, opt-in) re-runs only the steps that are
# not on live ($firstApplyOnClone, $notYetLive), recalc_all_step.php (the money check of today's engine) and the steps
# whose reports a suite reads; it falls back to the full chain unless a full chain passed within the last 7 days on the
# same golden dump with the same files of every skipped step (storage\logs\full_chain.json, written by such a run).
$chainRecord = Join-Path $root 'storage\logs\full_chain.json'
$goldenSha = [string](Get-Content -LiteralPath (Join-Path $root 'tests\golden\golden.json') -Raw -Encoding UTF8 | ConvertFrom-Json).golden_dump.sha256
function Get-StepSha([string]$step) { return (Get-FileHash -Algorithm SHA256 -LiteralPath (Join-Path $root (($step -split ' ')[0]))).Hash.ToLower() }
$skipOld = @()
if ($NewStepsOnly) {
    $suiteText = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'EngineeringTestSuite.php') -Raw -Encoding UTF8
    $asserted = @([regex]::Matches($suiteText, 'migration(\d{3})_mipro_(test|preapply)') | ForEach-Object { $_.Groups[1].Value } | Sort-Object -Unique)
    $old = @($runSteps | Where-Object {
        $firstApplyOnClone -notcontains $_ -and $notYetLive -notcontains $_ -and $_ -notmatch 'recalc_all_step\.php' -and
        -not ($_ -match 'migrations\\(\d{3})_' -and $asserted -contains $Matches[1])
    })
    $why = ''
    if (-not (Test-Path -LiteralPath $chainRecord)) { $why = 'no full chain recorded on this checkout' }
    else {
        $rec = Get-Content -LiteralPath $chainRecord -Raw -Encoding UTF8 | ConvertFrom-Json
        $age = ((Get-Date) - [datetime]$rec.passed_at).TotalDays
        if ($age -gt 7) { $why = "the last full chain passed $([int]$age) days ago" }
        elseif ("$($rec.golden_sha256)" -ne $goldenSha) { $why = 'the golden snapshot changed since the last full chain' }
        else {
            $moved = @($old | Where-Object { "$($rec.steps.$_)" -ne (Get-StepSha $_) })
            if ($moved.Count -gt 0) { $why = "changed or unrecorded since the last full chain: $($moved -join ', ')" }
        }
    }
    if ($why -eq '') { $skipOld = $old; Write-Log "CHAIN: new steps only - $($old.Count) step(s) already on live not re-run (full chain passed $($rec.passed_at))" }
    else { Write-Log "CHAIN: -NewStepsOnly refused, FULL chain: $why" }
}
foreach ($step in $runSteps) {
    if ($skipOld -contains $step) { continue }
    if ($notYetLive -contains $step) { Write-Log "SKIPPED on ${testDb}: $step (written for the live state after the snapshot - checked in 2e on the fixed live-state dump)"; continue }
    Test-StepIdempotent $step $testDb ($firstApplyOnClone -contains $step)
}

# --- 2e. Steps written for a live change made AFTER the snapshot ($notYetLive, e.g. 033 = the 22:04:53 save on 172):
#         --dry-run (no data change), first apply, re-run (no data change) on `mipro_livestate` restored from a FIXED dump
#         of live (scripts\golden_snapshot.ps1 -Mode capture; SHA-256 recorded here and in tests\golden\GOLDEN.md) - the
#         state they were written for, which later clicks on live cannot move. Dropped afterwards. With $notYetLive
#         empty (after the batch is applied and the snapshot refreshed) this part does nothing.
$liveStateDb     = 'mipro_livestate'   # own schema: never apply_batch's mipro_preapply (batch 9 review LOW-8)
$liveStateDump   = Join-Path $root 'storage\backups\golden\mi_pro_livestate_20261208_234301.sql'
$liveStateSha256 = '6b6c6bc9e1938bb9ca14a5fe5992a9b8117e15cbd675a46413f96404c7cfe625'
$liveStateSteps  = @($runSteps | Where-Object { $notYetLive -contains $_ })
if ($liveStateSteps.Count -gt 0) {
    if ($liveStateDb -eq $liveDb -or $liveStateDb -eq $testDb) { throw 'The live-state DB must be its own schema.' }
    if (-not (Test-Path $liveStateDump)) { throw "Live-state dump missing: $liveStateDump (scripts\golden_snapshot.ps1 -Mode capture)" }
    if ((Get-FileHash -Algorithm SHA256 $liveStateDump).Hash.ToLower() -ne $liveStateSha256) { throw "Live-state dump SHA-256 differs from the recorded one: $liveStateDump" }
    try {
        & "$mysqlBin\mysql.exe" @auth -e "DROP DATABASE IF EXISTS ``$liveStateDb``; CREATE DATABASE ``$liveStateDb`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
        if ($LASTEXITCODE -ne 0) { throw 'Could not create the live-state database.' }
        cmd /c "`"$mysqlBin\mysql.exe`" $authStr --default-character-set=utf8mb4 $liveStateDb < `"$liveStateDump`""
        if ($LASTEXITCODE -ne 0) { throw 'Restoring the live-state dump failed.' }
        Write-Log "Restored $liveStateDump (SHA-256 $liveStateSha256) -> $liveStateDb"
        $env:MIPRO_DB_NAME = $liveStateDb
        foreach ($step in $liveStateSteps) { Test-StepIdempotent $step $liveStateDb $true }
        Write-Log "LIVE-STATE checks on ${liveStateDb}: $($liveStateSteps.Count) step(s) of `$notYetLive passed (dry-run, first apply, re-run)."
    } finally {
        $env:MIPRO_DB_NAME = $testDb
        & "$mysqlBin\mysql.exe" @auth -e "DROP DATABASE IF EXISTS ``$liveStateDb``;"
    }
}
New-Item -ItemType Directory -Force $env:MIPRO_BACKUP_DIR | Out-Null
# Known failures waiting on a business decision (reported as KNOWN-FAIL, exit code 3, never hidden):
#  - Lightning 2021 pillar/transformer codes: pending P0-2 contract code review (ROADMAP).
$env:MIPRO_TEST_XFAIL = 'Lightning pipeline inferred crossing pipes'

# A server left on the port by an earlier run would answer instead of this one (other code, other uploads folder):
# 2026-12-09 a leftover 8086 from the main checkout made the worktree's HTTP tests read the old code. Refuse, never reuse.
if (@(Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue).Count -gt 0) {
    Write-Host "ABORT: port $Port is already in use (a test server from another run / checkout?). Stop it, then run again."
    exit 2
}
# --- 3a. G-2 BEFORE the suites, on its OWN private clone (scripts\g2_compare.ps1 -Db mipro_test_g2_<pid> -InRunTests:
#         a fresh mipro_golden + the $firstApplyOnClone steps, its own TMP under this run's TMP, dropped afterwards; never
#         $testDb, so no suite leftover and no parallel worktree run can touch it): the engine on the 23 approved HORUS
#         packages vs the baseline (scripts\exam_golden.php --compare, default baseline in scripts\lib\golden_compare.php).
#         Fails ONLY when a certificate line that matched in the baseline no longer matches (exit 5); totals / new matches
#         are report only. Exit 9 = SKIP (golden folder or held-out list missing: printed with the reason, counted neither
#         as a pass nor as a failure). Each order runs in a rolled-back transaction (checksum of every table before /
#         after). The suites still run after a failure. Protected: the development orders of the baseline (16 orders / 61
#         matched lines on 2026-12-10), not the 7 held-out ones. In a worktree the held-out list (docs\reviewer\team, not
#         tracked) is missing -> SKIP. About 65 s (measured 2026-12-10: clone + 13 steps, 079 OCR ~31 s, + exam).
#         Runs after the busy-port check (a leftover server must stop the run first) and before the test server starts.
#         -InRunTests: this run already holds the Global\mipro_run_tests mutex.
Write-Log "=== G-2 golden compare (scripts\g2_compare.ps1 on mipro_test_g2_$PID) ==="
$g2 = Invoke-Logged 'powershell' @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', (Join-Path $root 'scripts\g2_compare.ps1'), '-Db', "mipro_test_g2_$PID", '-InRunTests', '-UploadsDir', (Join-Path $root 'storage\test_uploads'))
$g2Failed = $false
if ($g2 -eq 9) { Write-Log '=== G-2 SKIP (inputs missing - see the reason above; not a pass) ===' }
elseif ($g2 -eq 0) { Write-Log '=== G-2 EXIT 0 ===' }
else { Write-Log "=== G-2 EXIT $g2 (FAILED) ==="; $g2Failed = $true }
$server = Start-Process -FilePath $php -ArgumentList '-S', "127.0.0.1:$Port", '-t', (Join-Path $root 'public'), (Join-Path $root 'public\index.php') `
    -WorkingDirectory $root -WindowStyle Hidden -PassThru
for ($i = 0; $i -lt 50; $i++) { try { $c = New-Object Net.Sockets.TcpClient('127.0.0.1', $Port); $c.Close(); break } catch { Start-Sleep -Milliseconds 200 } }

$failed = 0
$failLinesTotal = 0
try {
    $suites = switch ($Suite) {
        'engineering' { @('EngineeringTestSuite.php') }
        'acceptance'  { @('AcceptanceTestSuite.php') }
        default       { @('EngineeringTestSuite.php', 'AcceptanceTestSuite.php') }
    }
    foreach ($s in $suites) {
        Write-Log "=== $s ==="
        $suiteLines = New-Object System.Collections.Generic.List[string]
        $code = Invoke-Logged $php @((Join-Path $PSScriptRoot $s)) $suiteLines
        # batch 33 d: any «FAIL:» / «FAIL [id]:» line fails the suite, even when it exited 0 / 3 (MIPRO_TEST_CONTINUE=1)
        $verdict = Get-SuiteVerdict $code $suiteLines.ToArray()
        $failLinesTotal += $verdict.FailLines
        Write-Log "=== $s EXIT $code (FAIL lines: $($verdict.FailLines)) ==="
        if ($verdict.KnownOnly) { Write-Log 'NOTE: known failure(s) pending a decision - see ROADMAP.md' }
        elseif ($verdict.Failed) {
            $failed++
            if ($code -eq 0 -or $code -eq 3) { Write-Log "FAILED: $s exited $code but printed $($verdict.FailLines) FAIL line(s) - counted as a failure" }
        }
    }
} finally {
    Stop-Process -Id $server.Id -Force -ErrorAction SilentlyContinue
    Remove-Item Env:MIPRO_DB_NAME, Env:MIPRO_TEST_BASE_URL, Env:MIPRO_BACKUP_DIR, Env:MIPRO_TEST_XFAIL, Env:MIPRO_ENV, Env:MIPRO_UPLOADS_DIR -ErrorAction SilentlyContinue
}
if ($g2Failed) { $failed++ }
if ($failed -eq 0 -and $Suite -eq 'all' -and $skipOld.Count -eq 0) {   # the record -NewStepsOnly is allowed by
    $sha = [ordered]@{}
    foreach ($step in $runSteps) { $sha[$step] = Get-StepSha $step }
    $recordOut = [ordered]@{ passed_at = (Get-Date -Format s); golden_sha256 = $goldenSha; steps = $sha }
    [System.IO.File]::WriteAllText($chainRecord, ($recordOut | ConvertTo-Json -Depth 4), (New-Object System.Text.UTF8Encoding($false)))
}
Write-Log "=== RUN EXIT $failed (FAIL lines: $failLinesTotal) ==="
# merge review (MEDIUM): a -NewStepsOnly run is not a deploy run - its log must not END with the line Deploy-Live accepts
if ($skipOld.Count -gt 0) { Write-Log "=== NEW STEPS ONLY: $($skipOld.Count) step(s) not re-run - not a deploy run ===" }
$logWriter.Dispose()
exit $failed
