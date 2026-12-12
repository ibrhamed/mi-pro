<?php
declare(strict_types=1);

/**
 * MI PRO — batch 33 wiring of scripts\apply_batch.ps1 (static, no DB; docs/design_b33_2026-12-11.md):
 *  G1 -Batch 33 = recalc_all only (no migration), the money gates #4 / #16 / #46 / #74 / #172 / #173 / #21772 at the live
 *     values after batch 32, the readiness gate recorded for 33
 *  G2 the batch 31 check of EngineeringTestSuite (B31-R-M3: its ValidateSet prefix, its steps / gates regexes) still holds
 *     with '33' added
 *  G3 the readiness gate ($checkReady, run through PowerShell on fake readings): batch 33 = any move fails, except the named
 *     #21772 262003121 64 → 54 with a new D-18 (coordinator decision 2026-12-11, option 1; docs/reports/batch33_measure_mi_pro.md);
 *     batch 32's rule (+10 on an order that carried D-02B) unchanged
 *  G4 the readiness query matches D-18 by HEX (ASCII-safe) and the exception names its reason
 *  G5 (review LOW) the scope gate of batch 33 includes #172's STATUS (its totals stay on the money gate); older batches keep
 *     «id <> 172» — run on the real $readOthers when MIPRO_DB_NAME names a mipro_test_* copy (else the static part only)
 * Usage: php tests/team/b33_gate.php   [MIPRO_DB_NAME=mipro_test_<x> for G5 on a copy]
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
$steps33 = (string)preg_replace('/^.*?\} elseif \(\$Batch -eq \'33\'\) \{(.*?)\} elseif \(\$Batch -eq \'32\'\).*$/s', '$1', $ab);
$gates33 = $gatesOf('33', '32');
// a prefix, not the closing «')]»: batch 35 appended '35' (the batch 35 wiring) — as B31-R-M3 after batch 32
$check(str_contains($ab, "'30', '31', '32', '33'") && substr_count($steps33, "file = '") === 1 && str_contains($steps33, "scripts\\recalc_all.php")
    && !str_contains($steps33, 'migrations') && str_contains($ab, "if (\$Batch -eq '33') { \$state.steps_source = ")
    && $gates33 === [4 => '6173404.77 / 739076.25', 16 => '700208.40 / 84025.00', 46 => '5603.45 / 371.29', 74 => '2505189.26 / 298943.31',
        172 => '1151528.74 / 77084.86', 173 => '3347334.05 / 401680.08', 21772 => '2586.00 / 310.32']
    && preg_match('/if \(\$Batch -eq \'32\' -or \$Batch -eq \'33\'(?: -or \$Batch -eq \'\d+\')*\) \{/', $ab) === 1,
    'G1 apply_batch -Batch 33 = recalc_all only; money gates #4 / #16 / #46 / #74 / #172 / #173 / #21772 at the live values, none expected to move; readiness recorded (' . json_encode($gates33) . ')');

// ---- G2 the B31-R-M3 regexes of EngineeringTestSuite, as they are there
$b31Steps = (string)preg_replace('/^.*?\} elseif \(\$Batch -eq \'31\'\) \{(.*?)\} elseif \(\$Batch -eq \'30\'\).*$/s', '$1', $ab);
$b31Gates = $gatesOf('31', '30');
$check(str_contains($ab, "'29', '30', '31'") && substr_count($b31Steps, "file = '") === 1 && str_contains($b31Steps, "scripts\\recalc_all.php") && !str_contains($b31Steps, 'migrations')
    && $b31Gates === [4 => '6173404.77 / 739076.25', 16 => '700208.40 / 84025.00', 46 => '5603.45 / 371.29', 74 => '2505189.26 / 298943.31',
        172 => '1151528.74 / 77084.86', 173 => '3347334.05 / 401680.08', 21772 => '0.00 / 0.00'],
    'G2 B31-R-M3 still holds with \'33\' (steps / gates of 31 unchanged: ' . json_encode($b31Gates) . ')');
$b32Steps = (string)preg_replace('/^.*?\} elseif \(\$Batch -eq \'32\'\) \{(.*?)\} elseif \(\$Batch -eq \'31\'\).*$/s', '$1', $ab);
$check(substr_count($b32Steps, "file = '") === 3 && str_contains($b32Steps, '088_warehouse_recon_rule_titles.php') && str_contains($b32Steps, '089_rule_rows_v59_v33.php')
    && $gatesOf('32', '31')[21772] === '2586.00 / 310.32', 'G2b batch 32 wiring unchanged (088, 089, recalc_all; #21772 2586.00 / 310.32)');

// ---- G3 the readiness gate, the scriptblock of apply_batch.ps1 itself (AST) on fake readings
$ps = <<<'PS'
$t = $null; $e = $null
$ast = [System.Management.Automation.Language.Parser]::ParseFile($env:B33_AB, [ref]$t, [ref]$e)
$a = $ast.Find({ param($n) $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq '$checkReady' }, $true)
$checkReady = [scriptblock]::Create($a.Right.Extent.Text.Trim().TrimStart('{').TrimEnd('}'))
$readyBefore = @{ [long]1 = @{ score = 50; d02b = $true; sapOnly = $false; d18 = $false; wo = '1' }; [long]2 = @{ score = 40; d02b = $false; sapOnly = $false; d18 = $false; wo = '2' };
    [long]21772 = @{ score = 64; d02b = $true; sapOnly = $false; d18 = $false; wo = '262003121' } }
function After([int]$s1, [int]$s21772, [bool]$d18) { return @{ [long]1 = @{ score = $s1; d18 = $false }; [long]2 = @{ score = 40; d18 = $false }; [long]21772 = @{ score = $s21772; d18 = $d18 } } }
$res = @()
$Batch = '33'
foreach ($c in @(@(50, 64, $false), @(60, 64, $false), @(50, 54, $true), @(50, 50, $true), @(50, 54, $false), @(60, 54, $true))) {
    $r = & $checkReady (After $c[0] $c[1] $c[2]); $res += "$($r.bad.Count)/$(@($r.named).Count)"
}
$Batch = '32'; $r = & $checkReady (After 60 64 $false); $res += "$($r.bad.Count)/$($r.plus10)"
Write-Output ($res -join '|')
PS;
$psFile = tempnam(sys_get_temp_dir(), 'mipro_b33_gate_') . '.ps1';
file_put_contents($psFile, $ps);
putenv('B33_AB=' . $abFile);
$out = [];
exec('powershell -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($psFile) . ' 2>&1', $out);
@unlink($psFile);
// unchanged = OK; #1 +10 = FAIL; #21772 64→54 with a new D-18 = OK (named, coordinator decision 2026-12-11 option 1);
// 64→50 with D-18 = FAIL; 64→54 without D-18 = FAIL; the named move + any other move = FAIL (that one); batch 32 rule unchanged
$check(trim(implode('', $out)) === '0/0|1/0|0/1|1/0|1/0|1/1|0/1',
    'G3 readiness gate (the real $checkReady): batch 33 unchanged = OK, any move = FAIL; #21772 only 64→54 with a new D-18 passes (named), 64→50 / no D-18 / any other order = FAIL; batch 32 keeps its +10 D-02B rule (' . json_encode($out, JSON_UNESCAPED_UNICODE) . ')');
$rqAst = str_replace("\r\n", "\n", $ab);
$check(str_contains($rqAst, "w.rule_code = 'D-18' AND HEX(LEFT(w.message, 14)) = '" . strtoupper(bin2hex('حدد نوع الشارع')) . "'") && str_contains($rqAst, 'audit 2322 / 2323')
    && str_contains($rqAst, 'batch33_measure_mi_pro.md') && str_contains($rqAst, 'mipro_test_b33m_base'),
    'G4 the readiness query reads D-18 «حدد نوع الشارع…» by the HEX of its UTF-8 (PowerShell 5.1 reads the BOM-less file as ANSI); the exception names its reason (trench rows 680-682, audit 2322 / 2323, the measurement report)');

// ---- G5 #172's status in the batch 33 scope gate
// batch 34 (apply_batch '34' joins 33's scope / money-gated #172): the literals accept «-or $Batch -eq '34'»
$g5Static = str_contains($ab, "elseif (\$Batch -eq '33') { '172' } else { '0' })") && str_contains($ab, "\$scopeIds = \$(if (\$Batch -eq '33') { '1 = 1' } else { 'id <> 172' })")
    && str_contains($ab, 'FROM work_orders WHERE $scopeIds$newHeaderRows ORDER BY id');
$g5Db = (string)getenv('MIPRO_DB_NAME');
$g5Out = ['(static only: no MIPRO_DB_NAME mipro_test_*)'];
$g5Live = true;
if (preg_match('/^mipro_test_[a-z0-9_]+$/', $g5Db) === 1) {
    $ps5 = <<<'PS'
$t = $null; $e = $null
$ast = [System.Management.Automation.Language.Parser]::ParseFile($env:B33_AB, [ref]$t, [ref]$e)
$a = $ast.Find({ param($n) $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -eq '$readOthers' }, $true)
$readOthers = [scriptblock]::Create($a.Right.Extent.Text.Trim().TrimStart('{').TrimEnd('}'))
$mysqlBin = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin'; $auth = @('-u', 'root'); $targetDb = $env:MIPRO_DB_NAME; $gateMaxId = 0
$Batch = '33'; $v33 = & $readOthers
$Batch = '32'; $v32 = & $readOthers
$r33 = @($v33 | Where-Object { $_ -like "172`t*" }); $r32 = @($v32 | Where-Object { $_ -like "172`t*" })
Write-Output ("{0}|{1}|{2}|{3}" -f $r33.Count, ($r33 -join '').Replace("`t", ' '), $r32.Count, ($v33.Count - $v32.Count))
PS;
    $psFile5 = tempnam(sys_get_temp_dir(), 'mipro_b33_g5_') . '.ps1';
    file_put_contents($psFile5, $ps5);
    $g5Out = [];
    exec('powershell -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($psFile5) . ' 2>&1', $g5Out);
    @unlink($psFile5);
    $g5Live = preg_match('/^1\|172 \w+ money-gate money-gate\|0\|1$/', trim(implode('', $g5Out))) === 1;
}
$check($g5Static && $g5Live, 'G5 (review LOW) batch 33 scope gate: #172 in with its status, its totals «money-gate»; batch 32 still «id <> 172» (' . json_encode($g5Out, JSON_UNESCAPED_UNICODE) . ')');

echo $fails === 0 ? "ALL B33 GATE CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
