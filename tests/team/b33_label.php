<?php
declare(strict_types=1);

/**
 * MI PRO — batch 33 (c), static (no DB): the dashboard card of blocking_errors is titled «الأخطاء الحرجة» — the number is
 * DashboardRepository::blockingErrorSql (errors only: not D-09, counted as its lines, not D-03 «مستني المستندات»; board
 * item 2 (c), merged 41b40bc0), so «/ غير المؤكد» (the unverified lines, a different number) is not in its title.
 * Usage: php tests/team/b33_label.php
 */

$root = dirname(__DIR__, 2);
$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};

$tpl = (string)file_get_contents($root . '/templates/dashboard/index.php');
$card = preg_match('#<span class="stat-label">([^<]*)</span>\s*<span class="stat-value num" style="[^"]*">\s*<\?= Security::e\(\$summary\[\'blocking_errors\'\]\) \?>#u', $tpl, $m) === 1 ? $m[1] : null;
$check($card === 'الأخطاء الحرجة', 'L1 the blocking_errors card is titled «الأخطاء الحرجة» (got ' . json_encode($card, JSON_UNESCAPED_UNICODE) . ')');
$check(!str_contains($tpl, 'الأخطاء الحرجة / غير المؤكد'), 'L2 «الأخطاء الحرجة / غير المؤكد» is gone from the dashboard');
$repo = (string)file_get_contents($root . '/src/DashboardRepository.php');
$check(preg_match('/\$blockingErrors\s*=.*self::blockingErrorSql\(/u', $repo) === 1, 'L3 the card\'s number is the one blocking-error definition (blockingErrorSql)');

echo $fails === 0 ? "ALL B33 LABEL CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
