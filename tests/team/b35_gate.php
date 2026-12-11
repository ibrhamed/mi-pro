<?php
declare(strict_types=1);

/**
 * MI PRO — batch 35 wiring of scripts\apply_batch.ps1 (static + the real scriptblocks through PowerShell; no DB unless G4):
 *  G1 -Batch 35 = migration 090 (--apply + the confirm, ApplyGuard) then recalc_all; money gates #4 / #16 / #46 / #74 /
 *     #172 / #173 / #21772 at the live values after batch 33 (the same as 33's, none expected to move); readiness recorded;
 *     the steps line names 090 and the measurement report
 *  G2 the readiness gate ($checkReady, the real scriptblock on fake readings): batch 35 = any move fails, #21772's named
 *     batch 33 exception included; batch 33 / 32 rules unchanged
 *  G3 the batch 33 checks (b33_gate.php) and the older batches' wiring still hold with '35' added
 *  G4 the scope gate of 35 = 33's (#172 in for its status, its totals «money-gate») — on the real $readOthers when
 *     MIPRO_DB_NAME names a mipro_test_* copy, else static only
 * Usage: php tests/team/b35_gate.php   [MIPRO_DB_NAME=mipro_test_<x> for G4 on a copy]
 */

$root = dirname(__DIR__, 2);
$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$abFile = $root . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'apply_batch.ps1';
$ab = str_replace("\r\n", "\n", (string)file_get_contents($abFile));
$gatesOf = static function (string $batch, string $next) use ($ab): array {
    $txt = (string)preg_replace('/^.*?elseif \(\$Batch -eq \'' . $batch . '\'\) \{ @\((.*?)\) \}\s*#[^\n]*\n\s*elseif \(\$Batch -eq \'' . $next . '\'\).*$/s', '$1', $ab);
    preg_match_all('/id = (\d+); wo = \'(\d+)\'; totals = \'([\d.]+ \/ [\d.]+)\'; changedBy = \'([^\']*)\'/', $txt, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $g) {
        $out[(int)$g[1]] = $g[3] . ($g[4] !== '' ? ' changedBy ' . $g[4] : '');
    }
    return $out;
};

// ---- G1
$steps35 = (string)preg_replace('/^.*?\} elseif \(\$Batch -eq \'35\'\) \{(.*?)\} elseif \(\$Batch -eq \'33\'\).*$/s', '$1', $ab);
$gates35 = $gatesOf('35', '33');
$live = [4 => '6173404.77 / 739076.25', 16 => '710224.40 / 84753.28', 46 => '5603.45 / 371.29', 74 => '2505189.26 / 298943.31',
    172 => '1151528.74 / 77084.86', 173 => '3347334.05 / 401680.08', 21772 => '2586.00 / 310.32'];
$check(preg_match("/\\[ValidateSet\\([^\\]]*'33', '35'[,)]/", $ab) === 1 && substr_count($steps35, "file = '") === 2
    && str_contains($steps35, "@{ name = 'migration 090'; file = 'database\\migrations\\090_trench_paver_source.php'; args = @('--apply', \"--confirm=\$confirmText\") }")
    && strpos($steps35, '090_trench_paver_source.php') < strpos($steps35, "scripts\\recalc_all.php")
    && $gates35 === $live && $gates35 === array_replace($gatesOf('33', '32'), [16 => '710224.40 / 84753.28'])
    && str_contains($ab, "if (\$Batch -eq '35') { \$state.steps_source = ") && str_contains($ab, 'docs/reports/batch35_measure.md')
    && preg_match('/if \(\$Batch -eq \'32\' -or \$Batch -eq \'33\' -or \$Batch -eq \'35\'\) \{/', $ab) === 1
    && is_file($root . '/database/migrations/090_trench_paver_source.php'),
    'G1 apply_batch -Batch 35 = 090 (--apply + confirm) then recalc_all; money gates = the live values after batch 33 (7 orders, = batch 33\'s except #16 = 710,224.40 / 84,753.28: the owner re-counted 7 lines from the UI on 2026-12-12), readiness recorded (' . json_encode($gates35) . ')');

// ---- G2 the readiness gate, the scriptblock of apply_batch.ps1 itself (AST) on fake readings
$ps = <<<'PS'
$t = $null; $e = $null
$ast = [System.Management.Automation.Language.Parser]::ParseFile($env:B35_AB, [ref]$t, [ref]$e)
$a = $ast.Find({ param($n) $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq '$checkReady' }, $true)
$checkReady = [scriptblock]::Create($a.Right.Extent.Text.Trim().TrimStart('{').TrimEnd('}'))
$readyBefore = @{ [long]1 = @{ score = 50; d02b = $true; sapOnly = $false; d18 = $false; wo = '1' }; [long]2 = @{ score = 40; d02b = $false; sapOnly = $false; d18 = $false; wo = '2' };
    [long]21772 = @{ score = 64; d02b = $true; sapOnly = $false; d18 = $false; wo = '262003121' }; [long]16 = @{ score = 75; d02b = $false; sapOnly = $false; d18 = $false; wo = '252113059' } }
function After([int]$s1, [int]$s21772, [bool]$d18, [int]$s16 = 75) { return @{ [long]1 = @{ score = $s1; d18 = $false }; [long]2 = @{ score = 40; d18 = $false }; [long]21772 = @{ score = $s21772; d18 = $d18 }; [long]16 = @{ score = $s16; d18 = $false } } }
$res = @()
$Batch = '35'
foreach ($c in @(@(50, 64, $false), @(60, 64, $false), @(50, 54, $true), @(40, 64, $false))) {
    $r = & $checkReady (After $c[0] $c[1] $c[2]); $res += "$($r.bad.Count)/$(@($r.named).Count)"
}
$Batch = '33'; $r = & $checkReady (After 50 54 $true); $res += "$($r.bad.Count)/$(@($r.named).Count)"
$Batch = '32'; $r = & $checkReady (After 60 64 $false); $res += "$($r.bad.Count)/$($r.plus10)"
# batch 35's ONE named exception: #16 75->72 = OK (named); 75->70 and 75->76 = FAIL; #16 72 with another order moving = FAIL
$Batch = '35'
foreach ($c in @(@(50, 64, $false, 72), @(50, 64, $false, 70), @(50, 64, $false, 76), @(60, 64, $false, 72))) {
    $r = & $checkReady (After $c[0] $c[1] $c[2] $c[3]); $res += "$($r.bad.Count)/$(@($r.named).Count)"
}
Write-Output ($res -join '|')
PS;
$psFile = tempnam(sys_get_temp_dir(), 'mipro_b35_gate_') . '.ps1';
file_put_contents($psFile, $ps);
putenv('B35_AB=' . $abFile);
$out = [];
exec('powershell -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($psFile) . ' 2>&1', $out);
@unlink($psFile);
// 35: unchanged = OK; #1 +10 = FAIL; #21772 64→54 with D-18 = FAIL (33's exception is 33's only); #1 −10 = FAIL;
// 33 keeps its named exception; 32 keeps +10 on D-02B
$check(trim(implode('', $out)) === '0/0|1/0|1/0|1/0|0/1|0/1|0/1|1/0|1/0|1/1',
    'G2 readiness gate (the real $checkReady): batch 35 unchanged = OK, any move = FAIL (#21772 64→54 too) except the ONE named #16 75→72; batch 33 exception and batch 32 rule unchanged (' . json_encode($out, JSON_UNESCAPED_UNICODE) . ')');

// ---- G3 the batch 33 gate test still holds
$o3 = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/team/b33_gate.php') . ' 2>&1', $o3, $rc3);
$check($rc3 === 0 && preg_grep('/^FAIL/', $o3) === [], 'G3 tests/team/b33_gate.php passes with \'35\' added (' . (end($o3) ?: '') . ')');

// ---- G4 scope gate
$g4Static = str_contains($ab, "elseif (\$Batch -eq '35') { '172' }") && str_contains($ab, "if (\$Batch -eq '35') { \$scopeIds = '1 = 1' }");
$g4Db = (string)getenv('MIPRO_DB_NAME');
$g4Out = ['(static only: no MIPRO_DB_NAME mipro_test_*)'];
$g4Live = true;
if (preg_match('/^mipro_test_[a-z0-9_]+$/', $g4Db) === 1) {
    $ps4 = <<<'PS'
$t = $null; $e = $null
$ast = [System.Management.Automation.Language.Parser]::ParseFile($env:B35_AB, [ref]$t, [ref]$e)
$a = $ast.Find({ param($n) $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq '$readOthers' }, $true)
$readOthers = [scriptblock]::Create($a.Right.Extent.Text.Trim().TrimStart('{').TrimEnd('}'))
$mysqlBin = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin'; $auth = @('-u', 'root'); $targetDb = $env:MIPRO_DB_NAME; $gateMaxId = 0
$Batch = '35'; $v35 = & $readOthers
$Batch = '33'; $v33 = & $readOthers
Write-Output ("{0}|{1}" -f ($v35.Count - $v33.Count), [int](($v35 -join "`n") -ceq ($v33 -join "`n")))
PS;
    $psFile4 = tempnam(sys_get_temp_dir(), 'mipro_b35_g4_') . '.ps1';
    file_put_contents($psFile4, $ps4);
    $g4Out = [];
    exec('powershell -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($psFile4) . ' 2>&1', $g4Out);
    @unlink($psFile4);
    $g4Live = trim(implode('', $g4Out)) === '0|1';
}
$check($g4Static && $g4Live, 'G4 batch 35 scope gate = batch 33\'s (#172 in for its status, totals on the money gate) (' . json_encode($g4Out, JSON_UNESCAPED_UNICODE) . ')');

echo $fails === 0 ? "ALL B35 GATE CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
