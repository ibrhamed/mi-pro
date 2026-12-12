<?php
declare(strict_types=1);

/**
 * MI PRO — batch 35 item 1: ContractsHubRepository::classifyWorkOrder(contractorCode, consultantName), the owner's spec §2
 * (CLAUDE_INTEGRATION_PROMPT.md, docs/data/owner_integration_pack_2026-12-11.json). Pure, no DB.
 *  C1 all 67 order_types of the pack: division and «النوع إ» = the pack's (X / 912..920 / «يحتاج مراجعة»)
 *  C2 the consultant name «SEC» (trim, any case) → X «بدون استشاري — إشراف SEC مباشر» even on a 912 type; «SEC - PDC» is not SEC
 *  C3 an unknown code → «يحتاج مراجعة» for the division and the consultant
 *  C4 the classify card has the optional consultant-name input and shows the classifier; the controller passes it (display only)
 * Usage: php tests/team/b35_classify.php
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\ContractsHubRepository as Hub;

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};

$pack = json_decode((string)file_get_contents($root . '/docs/data/owner_integration_pack_2026-12-11.json'), true);
$bad = [];
$n = 0;
foreach ($pack['order_types'] as $t) {
    $n++;
    $c = Hub::classifyWorkOrder((string)$t['code']);
    if ($c['division'] !== (string)$t['division'] || $c['consultant_code'] !== (string)$t['cons']) {
        $bad[] = [$t['code'], $t['division'], $t['cons'], $c['division'], $c['consultant_code']];
    }
}
$check($n === 67 && $bad === [], "C1 all {$n} order types: division + «النوع إ» = the pack (" . json_encode($bad, JSON_UNESCAPED_UNICODE) . ')');
$x = Hub::classifyWorkOrder('801', ' sec ');
$x2 = Hub::classifyWorkOrder('802', 'Sec');
$notSec = Hub::classifyWorkOrder('801', 'SEC - PDC');
$code1 = Hub::classifyWorkOrder('1', 'سعود كونسلت - PDC');
$check($x['consultant_code'] === 'X' && $x['consultant_label'] === Hub::SEC_DIRECT_LABEL && $x['basis'] === 'sec_name' && $x['division'] === 'توصيلات'
    && $x2['consultant_code'] === 'X' && $notSec['consultant_code'] === '912' && $code1['consultant_code'] === 'X' && $code1['basis'] === 'sec_code',
    'C2 «SEC» by name (trim / any case) → X on 801 / 802; «SEC - PDC» stays 912; type 1 is X by its code whatever the name');
$u = Hub::classifyWorkOrder('9999', '');
$e = Hub::classifyWorkOrder('', '');
$check($u['division'] === Hub::NEEDS_REVIEW && $u['consultant_code'] === Hub::NEEDS_REVIEW && $u['scope'] === '' && $e['division'] === Hub::NEEDS_REVIEW,
    'C3 an unknown code → «يحتاج مراجعة» (division and consultant), nothing guessed');
$s801 = Hub::classifyWorkOrder('801');
$check($s801['scope'] === 'عدادات' && $s801['excavation'] === 'لا' && $s801['consultant_label'] === 'الإشراف على تركيب عداد إيصال سريع',
    'C3b scope / excavation / consultant description of 801 from the owner orderTypes');
$tpl = (string)file_get_contents($root . '/templates/contracts/index.php');
$idx = (string)file_get_contents($root . '/public/index.php');
$check(str_contains($tpl, 'name="cons_name"') && substr_count($tpl, "\$workClass ?? null") === 2 && str_contains($tpl, 'data-hub-work-class')
    && substr_count($idx, "ContractsHubRepository::classifyWorkOrder(") === 2 && !preg_match('/classifyWorkOrder[^;]*(INSERT|UPDATE)/', $idx),
    'C4 the classify card (codes + calc tabs) has the consultant-name input and shows classifyWorkOrder; display only');

echo $fails === 0 ? "ALL B35 CLASSIFY CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
