<?php
declare(strict_types=1);

/**
 * MI PRO — batch 33 wiring of scripts\apply_batch.ps1 (static, no DB; docs/design_b33_2026-12-11.md):
 *  G1 -Batch 33 = recalc_all only (no migration), the money gates #4 / #16 / #46 / #74 / #172 / #173 / #21772 at the live
 *     values after batch 32, the readiness gate recorded for 33
 *  G2 the batch 31 check of EngineeringTestSuite (B31-R-M3: its ValidateSet prefix, its steps / gates regexes) still holds
 *     with '33' added
 *  G3 the readiness gate ($checkReady, run through PowerShell on fake readings): batch 33 = any move fails; batch 32's rule
 *     (+10 on an order that carried D-02B) unchanged
 * Usage: php tests/team/b33_gate.php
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
$check(str_contains($ab, "'30', '31', '32', '33')]") && substr_count($steps33, "file = '") === 1 && str_contains($steps33, "scripts\\recalc_all.php")
    && !str_contains($steps33, 'migrations') && str_contains($ab, "if (\$Batch -eq '33') { \$state.steps_source = ")
    && $gates33 === [4 => '6173404.77 / 739076.25', 16 => '700208.40 / 84025.00', 46 => '5603.45 / 371.29', 74 => '2505189.26 / 298943.31',
        172 => '1151528.74 / 77084.86', 173 => '3347334.05 / 401680.08', 21772 => '2586.00 / 310.32']
    && str_contains($ab, "if (\$Batch -eq '32' -or \$Batch -eq '33') {"),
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
$readyBefore = @{ [long]1 = @{ score = 50; d02b = $true; sapOnly = $false }; [long]2 = @{ score = 40; d02b = $false; sapOnly = $false } }
$same = @{ [long]1 = @{ score = 50 }; [long]2 = @{ score = 40 } }
$plus10 = @{ [long]1 = @{ score = 60 }; [long]2 = @{ score = 40 } }
$Batch = '33'; $r1 = & $checkReady $same; $r2 = & $checkReady $plus10
$Batch = '32'; $r3 = & $checkReady $plus10
Write-Output ("{0}|{1}|{2}|{3}" -f $r1.bad.Count, $r2.bad.Count, $r3.bad.Count, $r3.plus10)
PS;
$psFile = tempnam(sys_get_temp_dir(), 'mipro_b33_gate_') . '.ps1';
file_put_contents($psFile, $ps);
putenv('B33_AB=' . $abFile);
$out = [];
exec('powershell -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($psFile) . ' 2>&1', $out);
@unlink($psFile);
$check(trim(implode('', $out)) === '0|1|0|1',
    'G3 readiness gate: batch 33 unchanged = OK, any move (+10 even with D-02B) = FAIL; batch 32 keeps its +10 D-02B rule (' . json_encode($out, JSON_UNESCAPED_UNICODE) . ')');

echo $fails === 0 ? "ALL B33 GATE CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
