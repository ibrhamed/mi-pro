<?php
declare(strict_types=1);

/**
 * MI PRO — the snapshot gate scripts\lib\gates.ps1 (plan cycle-time item 2) on a private database copy, with real SQL moves.
 * Needs MIPRO_DB_NAME = mipro_test_* (never mipro_test itself); every change it makes is put back.
 * Usage: MIPRO_DB_NAME=mipro_test_fast php tests/team/q_gates.php   (tests\run_fast.ps1 -Team q_gates)
 */

$root = dirname(__DIR__, 2);
$db = (string)getenv('MIPRO_DB_NAME');
if (preg_match('/\Amipro_test_[a-z0-9_]+\z/', $db) !== 1) {
    echo "SKIP: q_gates needs MIPRO_DB_NAME=mipro_test_<copy> (got «{$db}»)\n";
    exit(0);
}
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=' . $db . ';charset=utf8mb4', getenv('MIPRO_DB_USER') ?: 'root', (string)getenv('MIPRO_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$fails = 0;
$check = static function (bool $ok, string $msg, string $detail = '') use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}" . (!$ok && $detail !== '' ? " [{$detail}]" : '') . "\n";
    if (!$ok) {
        $fails++;
    }
};
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mipro_q_gates_' . getmypid();
mkdir($tmp, 0775, true);
$harness = <<<'PS'
param([string]$db, [string]$moves, [string]$sqlFile = '', [string]$batch = '99', [string]$observed = '', [string]$committed = '0', [string]$oldFailed = '0', [string]$stopped = '0')
$ErrorActionPreference = 'Stop'
$mysqlBin = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin'
$auth = @('-u', $(if ($env:MIPRO_DB_USER) { $env:MIPRO_DB_USER } else { 'root' }))
if ($env:MIPRO_DB_PASS) { $auth += "-p$($env:MIPRO_DB_PASS)" }
function Write-Log([string]$line) { [Console]::Out.WriteLine($line) }
. (Join-Path $env:Q_ROOT 'scripts\lib\gates.ps1')
try {
    $g = Start-LiveGates $db $batch $moves ($committed -eq '1') $observed
    if ($sqlFile -ne '') { Get-Content -LiteralPath $sqlFile -Raw | & "$mysqlBin\mysql.exe" @auth $db; if ($LASTEXITCODE -ne 0) { throw 'sql failed' } }
    $p = Test-LiveGates $g $db 'step'
    Write-Log "STEPBAD $($p.Count)"
    $r = Complete-LiveGates $g $db ($oldFailed -eq '1') $observed ($stopped -eq '1')
    Write-Log "RESULT $(if ($r.failure) { 'FAIL ' + $r.failure } else { 'PASS' })"
} catch {
    Write-Log "REFUSED $($_.Exception.Message)"
}
PS;
$script = $tmp . DIRECTORY_SEPARATOR . 'h.ps1';
file_put_contents($script, $harness);
putenv('Q_ROOT=' . $root);
$run = static function (?array $moves, string $sql = '', array $args = [], string $file = '') use ($tmp, $script, $db): string {
    $mf = $tmp . DIRECTORY_SEPARATOR . 'moves.json';
    if ($moves === null) {
        $mf = $tmp . DIRECTORY_SEPARATOR . 'none.json';
    } else {
        file_put_contents($mf, json_encode($moves + ['batch' => '99'], JSON_UNESCAPED_UNICODE));
    }
    if ($file !== '') {
        $mf = $file;
    }
    $sf = '';
    if ($sql !== '') {
        $sf = $tmp . DIRECTORY_SEPARATOR . 'change.sql';
        file_put_contents($sf, $sql);
    }
    $cmd = 'powershell -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($script) . ' -db ' . escapeshellarg($db) . ' -moves ' . escapeshellarg($mf)
        . ($sf !== '' ? ' -sqlFile ' . escapeshellarg($sf) : '');
    foreach ($args as $k => $v) {
        $cmd .= " -{$k} " . escapeshellarg((string)$v);
    }
    $out = [];
    exec($cmd . ' 2>&1', $out);
    return implode("\n", $out);
};
$has = static fn(string $out, string ...$needles): bool => array_reduce($needles, static fn(bool $c, string $n): bool => $c && str_contains($out, $n), true);

$o = $pdo->query('SELECT id, wo_number, status, contractor_total, consultant_total, readiness_score, price_year, vat_rate FROM work_orders WHERE deleted_at IS NULL AND contractor_total > 1000 ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_ASSOC);
[$a, $b] = $o;
$restore = static function () use ($pdo, $o): void {
    $st = $pdo->prepare('UPDATE work_orders SET status = ?, contractor_total = ?, consultant_total = ?, readiness_score = ?, price_year = ?, vat_rate = ?, deleted_at = NULL WHERE id = ?');
    foreach ($o as $r) {
        $st->execute([$r['status'], $r['contractor_total'], $r['consultant_total'], $r['readiness_score'], $r['price_year'], $r['vat_rate'], $r['id']]);
    }
};
$up = static fn(array $r, string $set): string => "UPDATE work_orders SET {$set} WHERE id = {$r['id']};";
$mv = static fn(array $r, array $extra): array => ['id' => (int)$r['id'], 'wo' => $r['wo_number'], 'reason' => 'q test'] + $extra;
$ready = (int)($a['readiness_score'] ?? -1);
$newStatus = $a['status'] === 'review' ? 'ready' : 'review';

try {
    $out = $run(null);
    $check($has($out, 'STEPBAD 0', 'RESULT PASS', 'they agree'), 'G1 nothing moved = pass', $out);
    $out = $run(null, $up($a, 'contractor_total = contractor_total + 0.01'));
    $check($has($out, 'STEPBAD 1', 'RESULT FAIL', 'moved, not named', 'THEY DISAGREE'), 'G2 an unnamed 0.01 move fails after the step and at the end', $out);
    $restore();

    $moves = ['moves' => [$mv($a, ['contractor_delta' => '-12.50', 'consultant_delta' => '-1.00'])]];
    $change = $up($a, 'contractor_total = contractor_total - 12.50, consultant_total = consultant_total - 1.00');
    $check($has($run($moves, $change), 'STEPBAD 0', 'RESULT PASS'), 'G3 a named delta, exactly = pass');
    $restore();
    $pdo->exec($up($a, 'contractor_total = contractor_total + 777.77'));   // the owner's edit on live before the apply
    $check($has($run($moves, $change), 'RESULT PASS'), 'G4 the same file passes after an edit of that order before the apply (no fixed figure)');
    $restore();
    $out = $run($moves, $up($a, 'contractor_total = contractor_total - 12.51, consultant_total = consultant_total - 1.00'));
    $check($has($out, 'RESULT FAIL', 'named -12.50'), 'G5 one halala more than named = fail', $out);
    $restore();
    $out = $run($moves);
    $check($has($out, 'STEPBAD 0', 'RESULT FAIL', 'named -12.50'), 'G6 a named move that did not happen = fail at the end only', $out);
    $out = $run($moves, $change . $up($b, 'consultant_total = consultant_total + 5'));
    $check($has($out, 'RESULT FAIL', "#{$b['id']}"), 'G7 a second, unnamed order beside the named one = fail', $out);
    $restore();

    $out = $run(null, $up($a, "status = '{$newStatus}', readiness_score = readiness_score - 1"));
    $check($has($out, 'RESULT FAIL', 'status', 'readiness'), 'G8 an unnamed status / readiness move = fail', $out);
    $restore();
    $sm = ['moves' => [$mv($a, ['status' => [$a['status'], $newStatus], 'readiness' => [$ready, $ready - 1]])]];
    $out = $run($sm, $up($a, "status = '{$newStatus}', readiness_score = readiness_score - 1"));
    $check($has($out, 'RESULT PASS'), 'G9 named status / readiness [from, to] = pass', $out);
    $restore();
    $out = $run(['moves' => [$mv($a, ['readiness' => [$ready + 3, $ready]])]]);
    $check($has($out, 'REFUSED', 'the measurement starts at'), 'G10 a from-value that is not the live one = refused before any step', $out);
    $out = $run($moves, $up($a, 'contractor_total = contractor_total - 12.50, consultant_total = consultant_total - 1.00, deleted_at = NOW()'));
    $check($has($out, 'RESULT FAIL', 'deleted'), 'G11 an unnamed soft delete = fail even with the right money', $out);
    $restore();

    $row = $pdo->query('SELECT * FROM work_orders WHERE id = ' . (int)$a['id'])->fetch(PDO::FETCH_ASSOC);
    unset($row['id']);
    $row['wo_number'] = '999000111';
    $cols = implode(', ', array_map(static fn(string $c): string => "`{$c}`", array_keys($row)));
    $vals = implode(', ', array_map(static fn($v): string => $v === null ? 'NULL' : $pdo->quote((string)$v), array_values($row)));
    $out = $run(null, "INSERT INTO work_orders ({$cols}) VALUES ({$vals});");
    $check($has($out, 'RESULT FAIL', 'new order'), 'G12 an unnamed new order = fail', $out);
    $pdo->exec("DELETE FROM work_orders WHERE wo_number = '999000111'");
    $ins = "INSERT INTO work_orders ({$cols}) VALUES ({$vals});";
    $new = ['wo' => '999000111', 'added' => true, 'reason' => 'q test', 'contractor_delta' => $row['contractor_total'], 'consultant_delta' => $row['consultant_total'],
        'status' => $row['status'], 'readiness' => (int)($row['readiness_score'] ?? -1)];
    $out = $run(['moves' => [$new]], $ins);
    $check($has($out, 'STEPBAD 0', 'RESULT PASS'), 'G20 a named new order with its money, status and readiness = pass', $out);
    $pdo->exec("DELETE FROM work_orders WHERE wo_number = '999000111'");
    $out = $run(['moves' => [['readiness' => $new['readiness'] + 1] + $new]], $ins);
    $check($has($out, 'RESULT FAIL', 'new order not as named'), 'G21 a named new order with another readiness = fail', $out);
    $pdo->exec("DELETE FROM work_orders WHERE wo_number = '999000111'");
    $bare = $new;
    unset($bare['status']);
    $check($has($run(['moves' => [$bare]]), 'REFUSED', 'must state its status'), 'G22 a new order without its status = refused');

    $del = ['moves' => [$mv($a, ['deleted' => true])]];
    $out = $run($del, $up($a, 'deleted_at = NOW()'));
    $check($has($out, 'STEPBAD 0', 'RESULT PASS'), 'G23 a named soft delete = pass', $out);
    $out = $run($del);   // the order is still deleted from G23
    $check($has($out, 'REFUSED', 'already deleted'), 'G24 naming the delete of an already deleted order = refused', $out);
    $restore();
    $check($has($run(['moves' => [$mv($a, ['deleted' => 'false'])]]), 'REFUSED', 'true or false'), 'G25 a boolean written as text = refused');
    $check($has($run(['moves' => [$mv($a, ['contractor_delta' => '-12,50'])]]), 'REFUSED', 'is not a number'), 'G26 a comma in a delta = refused');
    $out = $run(null, $up($a, 'vat_rate = vat_rate + 1'));
    $check($has($out, 'STEPBAD 1', 'RESULT FAIL', 'vat_rate'), 'G27 an unnamed vat_rate move = fail', $out);
    $restore();
    $py = (int)$a['price_year'];
    $out = $run(['moves' => [$mv($a, ['price_year' => [(string)$py, (string)($py + 1)]])]], $up($a, 'price_year = price_year + 1'));
    $check($has($out, 'STEPBAD 0', 'RESULT PASS'), 'G28 a named price_year [from, to] = pass', $out);
    $restore();

    $obsStop = $tmp . DIRECTORY_SEPARATOR . 'stopped.json';
    $run(null, $change, ['observed' => $obsStop, 'stopped' => '1']);
    $half = json_decode((string)file_get_contents($obsStop), true);
    $half['moves'][0]['reason'] = 'x';
    $restore();
    $out = $run($half + ['batch' => '99'], $change);
    $check($half['complete'] === false && $has($out, 'REFUSED', 'did not finish'), 'G29 the observed file of a stopped run is refused as a measurement', $out);
    $restore();
    $out = $run(null, '', ['committed' => '1'], $root . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'golden' . DIRECTORY_SEPARATOR . 'golden.json');
    $check($has($out, 'REFUSED', 'is of batch'), 'G30 apply mode: a committed, clean file passes the trust check (refused later, on its batch)', $out);

    $src = (string)file_get_contents($root . '/scripts/apply_batch.ps1');
    $check(substr_count($src, '$oldGateFailed = $true') === 3 && str_contains($src, 'Complete-LiveGates $gates $targetDb $oldGateFailed $observed')
        && strpos($src, '[void](Read-GateMoves $gateMoves') < strpos($src, '=== stop the live server'),
        'G31 apply_batch: the three older gates feed the agreement line, and the file is read before live is stopped');

    $obs = $tmp . DIRECTORY_SEPARATOR . 'observed.json';
    $run(null, $change, ['observed' => $obs]);
    $seen = json_decode((string)@file_get_contents($obs), true);
    $check(is_array($seen) && count($seen['moves']) === 1 && $seen['moves'][0]['wo'] === $a['wo_number'] && $seen['moves'][0]['contractor_delta'] === '-12.50'
        && $seen['moves'][0]['consultant_delta'] === '-1.00' && $seen['moves'][0]['reason'] === '', 'G13 a dry run writes what moved, deltas as the file format, reason left empty', (string)json_encode($seen));
    $restore();
    $seen['batch'] = '99';
    $out = $run($seen, $change);
    $check($has($out, 'REFUSED', 'needs wo and reason'), 'G14 the observed file is not a measurement until someone writes the reasons', $out);
    $restore();

    $check($has($run(['moves' => [$mv($a, ['contracter_delta' => '1'])]]), 'REFUSED', 'unknown key'), 'G15 a mistyped key = refused');
    $check($has($run(['moves' => [$mv($a, [])]]), 'REFUSED', 'moves nothing'), 'G16 a move that moves nothing = refused');
    $check($has($run($moves, '', ['batch' => '98']), 'REFUSED', 'is of batch'), 'G17 another batch\'s file = refused');
    $check($has($run($moves, '', ['committed' => '1']), 'REFUSED', 'not committed'), 'G18 apply mode takes only a committed file');
    $out = $run($moves, $change, ['oldFailed' => '1']);
    $check($has($out, 'old gates FAILED, snapshot gate passed', 'THEY DISAGREE'), 'G19 a disagreement with the older gates is said', $out);
} finally {
    $restore();
    $pdo->exec("DELETE FROM work_orders WHERE wo_number = '999000111'");
    foreach (glob($tmp . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmp);
}
echo $fails === 0 ? "ALL q_gates PASS\n" : "q_gates: {$fails} FAIL\n";
exit($fails === 0 ? 0 : 1);
