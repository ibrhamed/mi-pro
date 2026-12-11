<?php
declare(strict_types=1);

/**
 * MI PRO — batch 35 review item 2: «فرادة = نعم» after a layer change. Paver bills on any asphalt (L-41), so the mark set
 * while a segment was «مصان» stays when the layer becomes «رئيسي / فرعي» — never hidden, flagged with one plain line.
 *  P1 مصان → رئيسي / فرعي without use_paver in that edit, row still main + paver = 1 → flagged
 *  P2 use_paver set in the same edit → not flagged; a later edit that sets use_paver → cleared
 *  P3 not flagged when the row is now paver 0, back on «مصان», or the old layer was not «مصان» (ممرات → رئيسي)
 *  P4 the note text is the plain line asked for
 *  P5 the «استخدام الفرادة» cell is drawn on every row (edit frame + printout), and the order page passes
 *     trenchPaverChecks to the frame, which draws the note row
 *  P6 (review LOW) the column title says any asphalt above 1 m (L-41), not «المصان بس»
 * Pure + static, no DB.
 * Usage: php tests/team/b35_paver_layer.php
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\TrenchCalcEngine as T;

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$P = 'إسفلتي مصان';
$M = 'إسفلتي رئيسي / فرعي';
$move = ['before' => [5 => ['street_layer' => $P]], 'after' => [5 => ['street_layer' => $M]]];
$row = static fn(string $layer, int $paver): array => [['id' => 5, 'street_layer' => $layer, 'use_paver' => $paver]];

$check(T::paverLayerCheckIds([$move], $row($M, 1)) === [5 => true], 'P1 مصان → رئيسي / فرعي, paver kept from before → flagged');

$same = ['before' => [5 => ['street_layer' => $P, 'use_paver' => '0']], 'after' => [5 => ['street_layer' => $M, 'use_paver' => '1']]];
$later = ['before' => [5 => ['protected_width' => '6.00']], 'after' => [5 => ['use_paver' => '1']]];
$check(T::paverLayerCheckIds([$same], $row($M, 1)) === [] && T::paverLayerCheckIds([$move, $later], $row($M, 1)) === [],
    'P2 use_paver set in that edit, or confirmed in a later one → no note');

$alley = ['before' => [5 => ['street_layer' => 'إسفلتي ممرات']], 'after' => [5 => ['street_layer' => $M]]];
$check(T::paverLayerCheckIds([$move], $row($M, 0)) === [] && T::paverLayerCheckIds([$move], $row($P, 1)) === []
    && T::paverLayerCheckIds([$alley], $row($M, 1)) === [] && T::paverLayerCheckIds([], $row($M, 1)) === [],
    'P3 paver 0 / back on مصان / from ممرات / no edit → no note');

$check(T::PAVER_LAYER_NOTE === 'الفرادة متعلّمة "نعم" على المقطع ده — اتأكد إنها اتعملت فعلاً', 'P4 the plain one-line note');

$tpl = (string)file_get_contents($root . '/templates/orders/partials/trench_frame_edit.php');
$prn = (string)file_get_contents($root . '/templates/orders/partials/frame_excavation_table.php');
$idx = (string)file_get_contents($root . '/public/index.php');
$check(str_contains($tpl, "'<td>' . \$tfCell(\$key, 'use_paver', \$v['use_paver'], \$tfListPaver) . '</td>'")
    && substr_count($prn, "\$rr['use_paver'] === 1 ? 'نعم' : ''") === 1 && substr_count($prn, "\$mr['use_paver'] === 1 ? 'نعم' : ''") === 1
    && str_contains($tpl, 'T' . 'renchCalcEngine::PAVER_LAYER_NOTE') && str_contains($tpl, 'data-paver-check=')
    && str_contains($idx, "'trenchPaverChecks'     => \$trenchCalc->paverLayerChecks(\$orderId)"),
    'P5 the paver cell is on every row (frame + printout), the note row is wired');

$check(str_contains($tpl, 'title="فرادة 306010003 — على أي أسفلت (رئيسي / فرعي ومصان) لما عرض الخندق أكتر من 1 م"')
    && !str_contains($tpl, 'على الأسفلت المصان بس'), 'P6 the «استخدام الفرادة» title = any asphalt (main / secondary and protected), trench > 1 m');

echo $fails === 0 ? "ALL B35 PAVER LAYER CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
