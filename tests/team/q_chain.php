<?php
declare(strict_types=1);

/**
 * MI PRO — tests\run_tests.ps1 step 2d (plan cycle-time item 3): the loop is cut from the runner itself and run with a fake
 * DB (no MySQL, no migration): «a step that changes data fails» still holds with the reused signature, the default re-runs
 * every step, and -NewStepsOnly skips steps only when a full chain record allows it.
 * Usage: php tests/team/q_chain.php
 */

$repo = dirname(__DIR__, 2);
$runner = str_replace("\r\n", "\n", (string)file_get_contents($repo . '/tests/run_tests.ps1'));
$from = strpos($runner, '$changeCounters = @(');
$to = strpos($runner, '# --- 2e.');
$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
if ($from === false || $to === false) {
    echo "FAIL: step 2d not found in run_tests.ps1\n";
    exit(1);
}
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mipro_q_chain_' . getmypid();
mkdir($tmp, 0775, true);
$record = $tmp . DIRECTORY_SEPARATOR . 'full_chain.json';
$block = substr($runner, $from, $to - $from);
$block = str_replace(['$PSScriptRoot', "Join-Path \$root 'storage\\logs\\full_chain.json'"], ['$testsDir', '$env:Q_RECORD'], $block);

$harness = <<<'PS'
param([string]$mode = 'full', [string]$bad = '', [switch]$NewStepsOnly)
$ErrorActionPreference = 'Stop'
$root = $env:Q_ROOT
$testsDir = Join-Path $root 'tests'
$tokens = $null; $errs = $null
$ast = [System.Management.Automation.Language.Parser]::ParseFile((Join-Path $testsDir 'run_tests.ps1'), [ref]$tokens, [ref]$errs)
function Get-Arr([string]$name) {
    $a = $ast.Find({ param($n) $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq $name }.GetNewClosure(), $true)
    return , @($a.Right.FindAll({ param($n) $n -is [System.Management.Automation.Language.StringConstantExpressionAst] }, $true) | ForEach-Object { $_.Value })
}
$pendingSteps = Get-Arr '$pendingSteps'
$firstApplyOnClone = Get-Arr '$firstApplyOnClone'
$notYetLive = @()
$testDb = 'fake'
$script:state = 0; $script:sigCalls = 0; $script:applied = @{}
function Write-Log([string]$line) { [Console]::Out.WriteLine("LOG $line") }
function Get-DataSignature([string]$db) { $script:sigCalls++; return @{ t = "$($script:state)" } }
function Invoke-Step([string]$step, [string]$db) {
    [Console]::Out.WriteLine("STEP $step")
    if ($step -notmatch '--dry-run( |$)' -or $step -match '--apply --dry-run') {
        if ($step -notmatch '--dry-run$') {
            if ($firstApplyOnClone -contains $step -and -not $script:applied[$step]) { $script:applied[$step] = 1; $script:state++ }
            if ($bad -ne '' -and $step -like "*$bad*") { $script:state++ }
        }
    }
    return , @('APPLIED x changed=0')
}
__BLOCK__
[Console]::Out.WriteLine("SIGCALLS $($script:sigCalls) STEPS $($runSteps.Count) FIRST $(@($runSteps | Where-Object { $firstApplyOnClone -contains $_ }).Count) SKIPPED $($skipOld.Count)")
if ($mode -eq 'record') {
    $sha = [ordered]@{}; foreach ($s in $runSteps) { $sha[$s] = Get-StepSha $s }
    [IO.File]::WriteAllText($env:Q_RECORD, (([ordered]@{ passed_at = (Get-Date -Format s); golden_sha256 = $goldenSha; steps = $sha }) | ConvertTo-Json -Depth 4))
}
PS;
$script = $tmp . DIRECTORY_SEPARATOR . 'h.ps1';
file_put_contents($script, "\xEF\xBB\xBF" . str_replace('__BLOCK__', $block, $harness));
putenv('Q_ROOT=' . $repo);
putenv('Q_RECORD=' . $record);
$run = static function (string $args) use ($script): array {
    $out = [];
    $rc = -1;
    exec('powershell -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($script) . ' ' . $args . ' 2>&1', $out, $rc);
    $text = implode("\n", $out);
    preg_match('/SIGCALLS (\d+) STEPS (\d+) FIRST (\d+) SKIPPED (\d+)/', $text, $m);
    preg_match_all('/^STEP (.*)$/m', $text, $s);
    return ['rc' => $rc, 'text' => $text, 'sig' => (int)($m[1] ?? -1), 'n' => (int)($m[2] ?? -1), 'first' => (int)($m[3] ?? -1), 'skip' => (int)($m[4] ?? -1), 'steps' => $s[1]];
};

$full = $run('-mode full');
$check($full['rc'] === 0 && $full['skip'] === 0 && count($full['steps']) === $full['n'] + 2 * $full['first'],
    "Q1 default: every step re-runs, first-apply steps also dry-run + apply ({$full['n']} steps, {$full['first']} first-apply, " . count($full['steps']) . ' calls)');
$expect = 1 + ($full['n'] - $full['first']) + 3 * $full['first'];
$check($full['sig'] === $expect, "Q2 signatures: {$full['sig']} = {$expect} (before, the runner took " . (2 * $full['n'] + 2 * $full['first']) . ')');
foreach (['021_archive_unwanted' => 'an old step', '090_trench_paver' => 'a first-apply step', 'recalc_all_step' => 'the money check'] as $bad => $what) {
    $r = $run('-mode full -bad ' . $bad);
    $check($r['rc'] !== 0 && str_contains($r['text'], 'NOT IDEMPOTENT') && str_contains($r['text'], $bad), "Q3 {$what} that changes data still fails the run ({$bad})");
}
$r = $run('-mode full -NewStepsOnly');
$check($r['rc'] === 0 && $r['skip'] === 0 && str_contains($r['text'], 'FULL chain: no full chain recorded'), 'Q4 -NewStepsOnly without a record = full chain');
$run('-mode record');
$r = $run('-mode full -NewStepsOnly');
$ran = implode("\n", $r['steps']);
$check($r['rc'] === 0 && $r['skip'] > 30 && str_contains($r['text'], 'CHAIN: new steps only'), "Q5 with a fresh record: {$r['skip']} old steps skipped");
$check(str_contains($ran, 'recalc_all_step') && str_contains($ran, '011_site_answer_rows') && str_contains($ran, '090_trench_paver_source.php --apply') && !str_contains($ran, '021_archive_unwanted'),
    'Q6 recalc_all, the steps whose reports a suite reads and the first-apply steps still run');
$j = json_decode((string)file_get_contents($record), true);
$j['steps']['database\\migrations\\021_archive_unwanted_rows_order74.php'] = str_repeat('0', 64);
file_put_contents($record, json_encode($j));
$r = $run('-mode full -NewStepsOnly');
$check($r['rc'] === 0 && $r['skip'] === 0 && str_contains($r['text'], 'changed or unrecorded since the last full chain'), 'Q7 a skipped step file that changed = full chain');
$j['passed_at'] = date('Y-m-d\TH:i:s', time() - 9 * 86400);
file_put_contents($record, json_encode($j));
$r = $run('-mode full -NewStepsOnly');
$check($r['rc'] === 0 && $r['skip'] === 0 && str_contains($r['text'], 'days ago'), 'Q8 a record older than 7 days = full chain');
$check(str_contains($runner, "if (\$failed -eq 0 -and \$Suite -eq 'all' -and \$skipOld.Count -eq 0) {"), 'Q9 the record is written only by a green full run of both suites with the full chain');

foreach ([$record, $script] as $f) {
    @unlink($f);
}
@rmdir($tmp);
echo $fails === 0 ? "ALL q_chain PASS\n" : "q_chain: {$fails} FAIL\n";
exit($fails === 0 ? 0 : 1);
