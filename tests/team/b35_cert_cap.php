<?php
declare(strict_types=1);

/**
 * MI PRO — batch 35 item 2: the official form «بيان بالأعمال المنفذة» (/orders/{id}/export/full-pack) holds 46 item lines
 * (owner's xcutor app/official_excel.py:103 «شهادة الأعمال تتسع46بندًا…» + spec CLAUDE_INTEGRATION_PROMPT.md §3).
 *  Q1 46 distinct codes → not over; 47 → over with the plain Arabic message
 *  Q2 a line excluded from the totals (CalculationEngine::EXCLUDED_COLUMN) is not printed, so not counted
 *  Q5 (review) the form prints one row per counted line: 46 codes on 47 lines → over; lines = max(printed, codes)
 *  Q3 only the full-pack export stops (flash + back to the order); xlsx / print / form155 / certificate do not read the cap
 *  Q4 the auto / manual duplicate code is the existing V-27 (error, block_approve) — no second check
 * Pure + static, no DB.
 * Usage: php tests/team/b35_cert_cap.php
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\CalculationEngine;
use MiPro\SubmissionPackDataBuilder as Pack;

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$lines = static fn(int $n, int $from = 0): array => array_map(static fn(int $k): array => ['item_code' => (string)(301010101 + $k)], range($from, $from + $n - 1));

$c46 = Pack::certificateCapacity($lines(46));
$c47 = Pack::certificateCapacity($lines(47));
$check($c46['codes'] === 46 && !$c46['over'] && $c46['message'] === '' && $c47['codes'] === 47 && $c47['over']
    && $c47['message'] === 'شهادة الأعمال تتسع 46 بندًا؛ يجب تجهيز صفحات تابع قبل هذا التصدير.', 'Q1 46 = fits, 47 = over with the plain message');
$dup = array_merge($lines(46), [['item_code' => '301010101']]);
$excl = array_merge($lines(46), [['item_code' => '999999999', CalculationEngine::EXCLUDED_COLUMN => 'بند فني']]);
$cx = Pack::certificateCapacity($excl);
$check(!$cx['over'] && $cx['lines'] === 46 && $cx['printed'] === 46, 'Q2 a line excluded from the totals is not on the form');
$ctl = (string)file_get_contents($root . '/src/Http/OrderExportController.php');
$fp = strpos($ctl, "if (\$kind === 'full-pack')");
$cap = strpos($ctl, 'SubmissionPackDataBuilder::certificateCapacity(');
$check(substr_count($ctl, 'certificateCapacity(') === 1 && $fp !== false && $cap > $fp && $cap < strpos($ctl, "if (\$kind === 'print')"),
    'Q3 the cap is read in the full-pack branch only (the other exports unchanged)');
$cd = Pack::certificateCapacity($dup);
$c45 = Pack::certificateCapacity(array_merge($lines(45), [['item_code' => '301010101']]));
$check($cd['codes'] === 46 && $cd['printed'] === 47 && $cd['lines'] === 47 && $cd['over'] && $cd['message'] === Pack::CERTIFICATE_OVER_CAPACITY
    && $c45['codes'] === 45 && $c45['lines'] === 46 && !$c45['over'],
    'Q5 46 codes on 47 printed lines = over (blocked); 45 codes on 46 lines = fits');
$rules = (string)file_get_contents($root . '/src/RulesEngine.php');
$reg = (string)file_get_contents($root . '/src/RuleRegistry.php');
$check(str_contains($rules, "\$addFinding('V-27', 'error'") && preg_match("/'rule_id' => 'V-27'.*'severity' => 'block_approve'/u", $reg) === 1,
    'Q4 the same code twice (auto + manual) is V-27 (error, blocks approval) — the existing check');

echo $fails === 0 ? "ALL B35 CERTIFICATE CAPACITY CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
