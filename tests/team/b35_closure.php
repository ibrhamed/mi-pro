<?php
declare(strict_types=1);

/**
 * MI PRO — batch 35 item 3: the closure engine's 4 alerts (owner's spec CLAUDE_INTEGRATION_PROMPT.md §4) —
 * LifecycleRepository::closureAlerts (pure) + closureRecord (only the fields MI PRO has with a source).
 *  A1 «قيمة أقل»: مرفق + certificate < estimated → on; equal → off; not «مرفق» → off
 *  A2 «متأخر»: engine not done + no 155 + 61 days → on; 60 days → off; engine done → off; 155 complete → off
 *  A3 «شهادة ناقصة»: مرفق + 155 + certificate not ok → on; certificate ok → off
 *  A4 «إجراء 300»: مرفق + engine «مطلوب استكمال إجراء 300» + certificate DONE + no 300 → on; 300 complete → off
 *  A5 a missing field = not computed (unknown + the missing fields), never guessed
 *  A6 closureRecord maps only certificate_amount (OLAP), estimated_amount (contractor_total), assigned_date (OLAP
 *     delivered_to_contractor_at); every HORUS field is null → all 4 alerts unknown on a MI PRO order today
 *  A7 the order tab shows it read only (no form / write) with the plain HORUS line
 *  A8 (review LOW) yes / no fields: «لا» / «no» / «0» → false (closureRecord + closureAlerts); '' (an empty cell) and unknown
 *     text → unknown (follow-up review: an empty cell is «مش معروف», not «لا»)
 *  A9 (review LOW) an invalid date (assigned_date / today) → «late» unknown, never an exception; closureRecord → null
 *  A10 (review LOW) estimated_amount = contractor_total is marked «مؤقت — محتاج تأكيد» (technical details + design note)
 *  A11 (review LOW) the «needs the HORUS register» line is for canSeeTech only; an employee sees no block when no alert
 *      can be computed; outside comments and «تفاصيل فنية» the word HORUS is only on that owner-only line
 * Pure + static, no DB.
 * Usage: php tests/team/b35_closure.php
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\LifecycleRepository as L;

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$base = ['status' => 'مرفق', 'certificate_amount' => 900.0, 'estimated_amount' => 1000.0, 'engine' => 'بانتظار اعتماد المستخلص',
    'complete_155' => false, 'assigned_date' => '2026-10-01', 'certificate_ok' => false, 'certificate' => 'DONE', 'complete_300' => false];
$st = static fn(array $over, string $key, string $today = '2026-12-11'): string => L::closureAlerts(array_replace($base, $over), $today)[$key]['state'];

$check($st([], 'lower_value') === 'on' && $st(['certificate_amount' => 1000.0], 'lower_value') === 'off'
    && $st(['certificate_amount' => 1000.01], 'lower_value') === 'off' && $st(['status' => 'منفذ'], 'lower_value') === 'off',
    'A1 «قيمة أقل»: 900 < 1000 on «مرفق» → on; equal / higher → off; another status → off');
// 2026-10-11 → 2026-12-10 = 60 days, → 2026-12-11 = 61 days
$check($st(['assigned_date' => '2026-10-11'], 'late', '2026-12-11') === 'on' && $st(['assigned_date' => '2026-10-11'], 'late', '2026-12-10') === 'off'
    && $st(['engine' => L::CLOSURE_ENGINE_DONE], 'late') === 'off' && $st(['complete_155' => true], 'late') === 'off'
    && $st(['assigned_date' => '2026-12-01'], 'late') === 'off',
    'A2 «متأخر»: 61 days → on, 60 days → off (boundary); closure engine done → off; 155 complete → off');
$check($st(['complete_155' => true], 'certificate_short') === 'on' && $st(['complete_155' => true, 'certificate_ok' => true], 'certificate_short') === 'off'
    && $st(['complete_155' => false], 'certificate_short') === 'off' && $st(['complete_155' => true, 'status' => 'منفذ'], 'certificate_short') === 'off',
    'A3 «شهادة ناقصة»: مرفق + 155 + certificate not ok → on; ok / no 155 / not مرفق → off');
$e300 = ['engine' => L::CLOSURE_ENGINE_NEEDS_300];
$check($st($e300, 'action_300') === 'on' && $st($e300 + ['complete_300' => true], 'action_300') === 'off'
    && $st($e300 + ['certificate' => 'PENDING'], 'action_300') === 'off' && $st([], 'action_300') === 'off',
    'A4 «إجراء 300»: مرفق + «مطلوب استكمال إجراء 300» + DONE + no 300 → on; 300 complete / certificate not DONE / other engine → off');
$miss = L::closureAlerts(array_replace($base, ['status' => null, 'assigned_date' => '']), '2026-12-11');
$check($miss['lower_value']['state'] === 'unknown' && $miss['lower_value']['missing'] === ['status'] && $miss['late']['missing'] === ['assigned_date']
    && $miss['certificate_short']['state'] === 'unknown' && $miss['action_300']['state'] === 'unknown',
    'A5 a missing field → «unknown» with the missing fields (never guessed)');
$rec = L::closureRecord(['contractor_total' => '1151528.74'], ['certificate_amount' => '77084.86', 'delivered_to_contractor_at' => '2026-03-04']);
$recNoOlap = L::closureRecord(['contractor_total' => '2586.00'], null);
$live = L::closureAlerts($rec, '2026-12-11');
$check($rec['certificate_amount'] === 77084.86 && $rec['estimated_amount'] === 1151528.74 && $rec['assigned_date'] === '2026-03-04'
    && array_filter(array_intersect_key($rec, array_flip(L::CLOSURE_HORUS_FIELDS)), static fn($v): bool => $v !== null) === []
    && $recNoOlap['certificate_amount'] === null && $recNoOlap['assigned_date'] === null
    && array_column($live, 'state') === ['unknown', 'unknown', 'unknown', 'unknown'] && in_array('status', $live['lower_value']['missing'], true),
    'A6 closureRecord: OLAP certificate / assignment date + contractor_total only, HORUS fields null → all 4 alerts not computed today');
$tpl = (string)file_get_contents($root . '/templates/orders/tabs/log.php');
$blkFrom = (int)strpos($tpl, 'batch 35 (owner\'s spec §4)');
$blk = substr($tpl, $blkFrom, (int)strpos($tpl, "Auth::can('lifecycle.edit')", $blkFrom) - $blkFrom);
$check(str_contains($blk, 'التنبيهات دي محتاجة حالة سجل HORUS، ومش موجودة في النظام') && !str_contains($blk, '<form') && str_contains($blk, 'Helpers::techDetails('),
    'A7 the follow-up tab shows the alerts read only, the plain HORUS line, the mapping behind «تفاصيل فنية»');

$b = static fn($v): ?bool => L::closureBool($v);
$check($b('لا') === false && $b('no') === false && $b('0') === false && $b('') === null && $b('  ') === null && $b(0) === false && $b(false) === false
    && $b('نعم') === true && $b('Yes') === true && $b('1') === true && $b(1) === true && $b(null) === null && $b('ربما') === null
    && $st(['complete_155' => 'لا', 'certificate_ok' => 'no'], 'certificate_short') === 'off'
    && $st(['complete_155' => 'نعم', 'certificate_ok' => '0'], 'certificate_short') === 'on'
    && $st(['engine' => L::CLOSURE_ENGINE_NEEDS_300, 'complete_300' => 'لا'], 'action_300') === 'on'
    && $st(['engine' => L::CLOSURE_ENGINE_NEEDS_300, 'complete_300' => ''], 'action_300') === 'unknown'
    && $st(['engine' => L::CLOSURE_ENGINE_NEEDS_300, 'complete_300' => 'نعم'], 'action_300') === 'off'
    && $st(['complete_155' => 'ربما'], 'late') === 'unknown',
    'A8 yes / no: «لا» / «no» / «0» = false, «نعم» / «yes» / «1» = true, \'\' (empty) and anything else = unknown');
$h = L::closureRecord(['contractor_total' => 1000], ['certificate_amount' => 900, 'delivered_to_contractor_at' => '2026-10-01 08:00:00'],
    ['status' => 'مرفق', 'complete_155' => 'لا', 'certificate_ok' => '', 'complete_300' => 'no']);
$check($h['complete_155'] === false && $h['certificate_ok'] === null && $h['complete_300'] === false && $h['status'] === 'مرفق' && $h['engine'] === null
    && $h['assigned_date'] === '2026-10-01', 'A8b closureRecord normalises the register yes / no values it is given');
$bad = null;
try {
    $bad = [$st(['assigned_date' => 'not a date'], 'late'), $st(['assigned_date' => '2026-02-30'], 'late'), $st([], 'late', 'xx'),
        L::closureRecord([], ['delivered_to_contractor_at' => '31/12/2026'])['assigned_date'], $st([], 'late')];
} catch (\Throwable $e) {
    $bad = $e->getMessage();
}
$check($bad === ['unknown', 'unknown', 'unknown', null, 'on'], 'A9 an invalid date → «late» unknown / record null, no exception (got ' . json_encode($bad, JSON_UNESCAPED_UNICODE) . ')');
$note = (string)file_get_contents($root . '/docs/design_b35_integration_spec_2026-12-11.md');
$check(L::CLOSURE_ESTIMATED_PROVISIONAL === 'مؤقت — محتاج تأكيد' && str_contains($blk, 'LifecycleRepository::CLOSURE_ESTIMATED_PROVISIONAL')
    && str_contains($note, '`work_orders.contractor_total` (**مؤقت — محتاج تأكيد**)'), 'A10 estimated_amount mapping marked «مؤقت — محتاج تأكيد» (tech details + design note)');

$code = implode("\n", array_filter(preg_split('/\R/u', $blk), static fn(string $l): bool => !str_starts_with(ltrim($l), '//')));
$tdFrom = (int)strpos($code, 'Helpers::techDetails([');
$visible = substr($code, 0, $tdFrom) . substr($code, (int)strpos($code, ']) ?>', $tdFrom));
$horusLines = array_values(array_filter(preg_split('/\R/u', $visible), static fn(string $l): bool => preg_match('/(?<![_A-Za-z])HORUS(?![_A-Za-z])/', $l) === 1)); // the word, not CLOSURE_HORUS_FIELDS
$check(str_contains($blk, '$closureTech = Helpers::canSeeTech();') && str_contains($blk, '<?php if ($closureTech || $closureComputed > 0): ?>')
    && str_contains($blk, '<?php if ($closureTech && $closureHorus !== []): ?>')
    && count($horusLines) === 1 && str_contains($horusLines[0], 'data-closure-horus'),
    'A11 the HORUS line is owner-only; no block for an employee when nothing is computed (HORUS lines outside tech: ' . count($horusLines) . ')');

echo $fails === 0 ? "ALL B35 CLOSURE CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
