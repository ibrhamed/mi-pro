<?php
declare(strict_types=1);

/**
 * MI PRO — batch 35, paver 306010003 (owner decision 2026-12-11 «Yes, follow the template», ultra's session;
 * docs/CONFLICTS_LEDGER.md L-41; the 2026 template row 50, spec CLAUDE_INTEGRATION_PROMPT.md §3,
 * docs/drawing_symbols_guide_v2_2026-12-10.md:71). It replaces OR-32's «protected only» (owner 2026-11-23).
 *  P1 main / secondary, use_paver = 1 from the quantity model (paver_source = template, migration 090), width 1.2 (MV 4),
 *     10 m → 306010003 = (1.2 − 1) × 10 = 2.0
 *  P2 main / secondary, width 0.9 (MV 3) → no 306010003
 *  P3 main / secondary, use_paver = 0, width 1.2 → no 306010003
 *  P4 protected, use_paver = 1, width 1.2 → 306010003 = 2.0 (as before)
 *  P5 the milling of P1 is unchanged: main / sub w ≥ 1 → no 306010004; a concrete soil → no paver
 *  P7 (review LOW) a segment whose street class is still pending (D-18, streetClassPending) → no paver, like its milling;
 *     the same row once the class is chosen → 2.0
 * Pure (TrenchCalcEngine::accumulate), no DB.
 * Usage: php tests/team/b35_paver.php
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\TrenchCalcEngine;

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$row = static fn(string $layer, int $mv, int $paver, string $soil = 'عاديه'): array => ['id' => 1, 'street_layer' => $layer, 'soil_type' => $soil,
    'lv_cables' => 0, 'mv_cables' => $mv, 'length_m' => 10.0, 'protected_width' => 0.0, 'use_paver' => $paver, 'tile_width' => 0.0, 'tile_type' => '',
    'paver_source' => 'template']; // migration 090: a paver from a «فرادة = نعم» cell (main / sub needs a source — b35_paver_guard)
$main = 'إسفلتي رئيسي / فرعي';
$q = static fn(array $acc, string $code): ?float => isset($acc[$code]) ? round((float)$acc[$code]['qty'], 3) : null;

$p1 = TrenchCalcEngine::accumulate([$row($main, 4, 1)], 2026);
$check(TrenchCalcEngine::mvWidth(4) === 1.2 && $q($p1, '306010003') === 2.0, 'P1 main / sub, paver, w 1.2 × 10 m → 306010003 = 2.0 (got ' . json_encode($q($p1, '306010003')) . ')');
$p2 = TrenchCalcEngine::accumulate([$row($main, 3, 1)], 2026);
$check(TrenchCalcEngine::mvWidth(3) === 0.9 && $q($p2, '306010003') === null, 'P2 main / sub, paver, w 0.9 → no 306010003');
$p3 = TrenchCalcEngine::accumulate([$row($main, 4, 0)], 2026);
$check($q($p3, '306010003') === null, 'P3 main / sub, no paver, w 1.2 → no 306010003');
$p4 = TrenchCalcEngine::accumulate([$row('إسفلتي مصان', 4, 1)], 2026);
$check($q($p4, '306010003') === 2.0, 'P4 protected, paver, w 1.2 → 306010003 = 2.0 (unchanged)');
$p5c = TrenchCalcEngine::accumulate([$row($main, 4, 1, 'صبة خرسانية')], 2026);
$check($q($p1, '306010001') === 12.0 && $q($p1, '306010004') === null && $q($p5c, '306010003') === null && $q($p2, '306010004') === 1.0,
    'P5 milling unchanged: main w 1.2 → re-asphalt 12, no 306010004; main w 0.9 → 306010004 = (1 − 0.9) × 10 = 1.0; a concrete soil → no paver');
foreach ([2021] as $y) {
    $check($q(TrenchCalcEngine::accumulate([$row($main, 4, 1)], $y), '306010003') === 2.0, "P6 the same on a {$y} order (same code)");
}

$pend = $row($main, 4, 1) + ['notes' => TrenchCalcEngine::STREET_CLASS_PENDING];
$chosen = $row($main, 4, 1) + ['notes' => '[نوع الشارع: اختيار المستخدم]'];
$p7 = TrenchCalcEngine::accumulate([$pend], 2026);
$check(TrenchCalcEngine::streetClassPending($pend) && $q($p7, '306010003') === null && $q($p7, '306010004') === null && $q($p7, '306010001') === 12.0
    && !TrenchCalcEngine::streetClassPending($chosen) && $q(TrenchCalcEngine::accumulate([$chosen], 2026), '306010003') === 2.0,
    'P7 pending street class → no paver (and no milling), re-asphalt stays; class chosen → 306010003 = 2.0');

echo $fails === 0 ? "ALL B35 PAVER CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
