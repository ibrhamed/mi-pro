<?php
declare(strict_types=1);

/**
 * MI PRO — batch 34 wiring of scripts\apply_batch.ps1 (docs/design_G5_G6_cable_count_2026-12-11_ultra-side.md):
 *  J1 -Batch 34 = recalc_all only (no migration), its steps line, the money gates #4 / #16 / #46 / #74 / #172 / #173 / #21772
 *     at the live values after batch 33 (none expected to move), the readiness gate recorded for 34, the BATCH-34 markers
 *  J2 the older checks still hold with '34': B31-R-M3 (ValidateSet prefix «'29', '30', '31'», 31's steps / gates), batch 33's
 *     steps and gates unchanged
 *  J3 the readiness gate ($checkReady of apply_batch.ps1 itself, through PowerShell, on fake readings): batch 34 = no move
 *     OK; a move = allowed and LISTED only as $readyExpected34 names it (id, exact before -> after — review MEDIUM 6; the
 *     file's own list is an empty placeholder: any move fails, a scanned table alone allows nothing); another value, any
 *     other order, or an expected move that did not happen = FAIL; batch 33's rule unchanged
 *  J4 (DB copy) the real $readReady / $readOthers on a mipro_test_* copy: 7 columns (the scanned-table flag last), batch 34's
 *     scope includes #172 with its status, totals «money-gate»
 * Usage: php tests/team/b34_gate.php   [MIPRO_DB_NAME=mipro_test_<x> for J4]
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
$live = [4 => '6173404.77 / 739076.25', 16 => '719749.40 / 85966.00', 46 => '5603.45 / 371.29', 74 => '2505189.26 / 298943.31',
    172 => '1151528.74 / 77084.86', 173 => '3347334.05 / 401680.08', 21772 => '2586.00 / 310.32'];

// J1
$steps34 = (string)preg_replace('/^.*?\} elseif \(\$Batch -eq \'34\'\) \{(.*?)\} elseif \(\$Batch -eq \'33\'\).*$/s', '$1', $ab);
$check(str_contains($ab, "'31', '32', '33', '34', '35', '36')]") && substr_count($steps34, "file = '") === 1 && str_contains($steps34, "scripts\\recalc_all.php")
    && !str_contains($steps34, 'migrations') && str_contains($ab, "if (\$Batch -eq '34') { \$state.steps_source = ")
    && $gatesOf('34', '33') === $live && str_contains($ab, "if (\$Batch -eq '32' -or \$Batch -eq '33' -or \$Batch -eq '34' -or \$Batch -eq '35' -or \$Batch -eq '36') {")
    && substr_count($ab, '@@BATCH-34-BEGIN') === 3 && substr_count($ab, '@@BATCH-34-END') === 3 && str_contains($ab, 'batch34_measure_golden.md')
    && preg_match('/[^\x00-\x7F]/', implode('', array_filter(explode("\n", $ab), static fn(string $l): bool => str_contains($l, "'34'") || str_contains($l, 'BATCH-34')))) !== 1,
    'J1 apply_batch -Batch 34 = recalc_all only; money gates at the live values after batch 33, none expected to move; readiness recorded; its lines ASCII (PowerShell 5.1 reads the file as ANSI) (' . json_encode($gatesOf('34', '33')) . ')');

// J2
$b31Steps = (string)preg_replace('/^.*?\} elseif \(\$Batch -eq \'31\'\) \{(.*?)\} elseif \(\$Batch -eq \'30\'\).*$/s', '$1', $ab);
$steps33 = (string)preg_replace('/^.*?\} elseif \(\$Batch -eq \'33\'\) \{(.*?)\} elseif \(\$Batch -eq \'32\'\).*$/s', '$1', $ab);
$check(str_contains($ab, "'29', '30', '31'") && substr_count($b31Steps, "file = '") === 1 && $gatesOf('31', '30')[21772] === '0.00 / 0.00'
    && substr_count($steps33, "file = '") === 1 && str_contains($steps33, "scripts\\recalc_all.php") && $gatesOf('33', '32') === array_replace($live, [16 => '700208.40 / 84025.00']),
    'J2 B31-R-M3 (prefix, 31\'s steps / gates) and batch 33 (recalc_all, gates) unchanged with \'34\'');

// J3 the readiness gate
$ps = <<<'PS'
$t = $null; $e = $null
$ast = [System.Management.Automation.Language.Parser]::ParseFile($env:B34_AB, [ref]$t, [ref]$e)
$a = $ast.Find({ param($n) $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq '$checkReady' }, $true)
$checkReady = [scriptblock]::Create($a.Right.Extent.Text.Trim().TrimStart('{').TrimEnd('}'))
$readyBefore = @{ [long]1 = @{ score = 50; d02b = $true; sapOnly = $false; d18 = $false; wo = '1'; scan = $false }; [long]2 = @{ score = 40; d02b = $false; sapOnly = $false; d18 = $false; wo = '2'; scan = $false };
    [long]21772 = @{ score = 64; d02b = $true; sapOnly = $false; d18 = $false; wo = '262003121'; scan = $true } }
function After([int]$s1, [int]$s21772) { return @{ [long]1 = @{ score = $s1; d18 = $false }; [long]2 = @{ score = 40; d18 = $false }; [long]21772 = @{ score = $s21772; d18 = $false } } }
$res = @()
$Batch = '34'
$fileList = $ast.Find({ param($n) $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq '$readyExpected34' }, $true)
$readyExpected34 = & ([scriptblock]::Create($fileList.Right.Extent.Text))
$res += "file:$($readyExpected34.Count)"
foreach ($c in @(@(50, 64), @(50, 59), @(60, 64))) {   # the file's (empty) list: unchanged OK; #21772 (scanned table) 64->59 FAIL; #1 +10 FAIL
    $r = & $checkReady (After $c[0] $c[1]); $res += "$($r.bad.Count)/$(@($r.named).Count)"
}
$readyExpected34 = @{ [long]21772 = @(64, 59) }   # a filled list: exactly 64->59 listed; 64->60 / no move / #1 moving = FAIL
foreach ($c in @(@(50, 59), @(50, 60), @(50, 64), @(60, 59))) {
    $r = & $checkReady (After $c[0] $c[1]); $res += "$($r.bad.Count)/$(@($r.named).Count)"
}
$r = & $checkReady (After 50 59); $res += (@($r.named) -join '')
$Batch = '33'; $r = & $checkReady (After 50 59); $res += "$($r.bad.Count)/$(@($r.named).Count)"
Write-Output ($res -join '|')
PS;
$psFile = tempnam(sys_get_temp_dir(), 'mipro_b34_gate_') . '.ps1';
file_put_contents($psFile, $ps);
putenv('B34_AB=' . $abFile);
$out = [];
exec('powershell -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($psFile) . ' 2>&1', $out);
@unlink($psFile);
$got = trim(implode('', $out));
// the file's list empty: unchanged OK, any move FAIL (the scanned table allows nothing); filled 21772 64->59: exact = listed,
// 64->60 FAIL twice (not that value + the expected one not made), no move FAIL (expected), #1 +10 FAIL + #21772 listed; batch 33 = FAIL
$check($got === 'file:0|0/0|1/0|1/0|0/1|2/0|1/0|1/1|#21772 262003121 64->59 (expected, measured)|1/0',
    'J3 readiness gate (the real $checkReady, review MEDIUM 6): the file\'s expected list is an empty placeholder → batch 34 unchanged = OK, any move FAIL (a scanned table alone allows nothing); a filled list: only the exact before → after listed, another value / an expected move not made / any other order = FAIL; batch 33 unchanged (' . json_encode($out, JSON_UNESCAPED_UNICODE) . ')');

// J4
$db = (string)getenv('MIPRO_DB_NAME');
$j4 = ['(no MIPRO_DB_NAME mipro_test_*: J4 not run)'];
$j4Ok = false;
if (preg_match('/^mipro_test_[a-z0-9_]+$/', $db) === 1) {
    $ps4 = <<<'PS'
$t = $null; $e = $null
$ast = [System.Management.Automation.Language.Parser]::ParseFile($env:B34_AB, [ref]$t, [ref]$e)
$mysqlBin = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin'; $auth = @('-u', 'root'); $targetDb = $env:MIPRO_DB_NAME; $gateMaxId = 0
foreach ($n in @('$readReady', '$readOthers')) {
    $a = $ast.Find({ param($x) $x -is [System.Management.Automation.Language.AssignmentStatementAst] -and $x.Left.Extent.Text -eq $n }, $true)
    Set-Variable -Name $n.TrimStart('$') -Value ([scriptblock]::Create($a.Right.Extent.Text.Trim().TrimStart('{').TrimEnd('}')))
}
$Batch = '34'
$rr = & $readReady
$scan = @($rr.Values | Where-Object { $_.scan }).Count
$o = & $readOthers
$r172 = @($o | Where-Object { $_ -like "172`t*" })
Write-Output ("{0}|{1}|{2}|{3}" -f $rr.Count, $scan, $r172.Count, ($r172 -join '').Replace("`t", ' '))
PS;
    $psFile4 = tempnam(sys_get_temp_dir(), 'mipro_b34_j4_') . '.ps1';
    file_put_contents($psFile4, $ps4);
    $j4 = [];
    exec('powershell -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($psFile4) . ' 2>&1', $j4);
    @unlink($psFile4);
    $j4Ok = preg_match('/^\d{3,}\|\d+\|1\|172 \w+ money-gate money-gate$/', trim(implode('', $j4))) === 1;
}
$check($j4Ok || $db === '', 'J4 (DB copy ' . ($db !== '' ? $db : '—') . ') the readiness query reads the scanned-table flag; batch 34 scope has #172 with its status, totals «money-gate» (' . json_encode($j4, JSON_UNESCAPED_UNICODE) . ')');

echo $fails === 0 ? "ALL B34 GATE CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
