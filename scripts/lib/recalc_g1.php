<?php
declare(strict_types=1);

/**
 * G-1 (scripts/recalc_all.php, REPORT ONLY — owner 2026-12-10: «لو أصلحنا خطأ فطبيعي المبلغ يزيد أو ينقص، المهم الإصلاح
 * يغير النتايج إلى الصح»): which lines of one changed item code moved, and their source. Pure functions (no DB):
 * tests/EngineeringTestSuite.php (Suite G12) calls them on crafted rows.
 */

use MiPro\TrenchCalcEngine;

/**
 * The source of a changed line. Empty / NULL = no source; the engine's own mark with no rule tag after it
 * («توليد آلي بقواعد الحفريات» alone) = no source either (the rule tag R-xx IS the engine line's source).
 */
function recalcHasSource(?string $ref): bool
{
    return $ref !== null && trim($ref) !== '' && trim($ref) !== TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF;
}

/**
 * The lines behind one changed item code — added (a row id only after), removed (only before) or changed (same id,
 * other quantity / amount / code); each with the source_ref after (a removed line: before). Rows of the code that did
 * not move are not listed (an untouched hand line without a source is not this batch's change).
 * $beforeRows / $afterRows: row id => ['code', 'qty', 'amt', 'ref'].
 * @return list<array{row:int, kind:string, ref:?string, sourced:bool}>
 */
function recalcChangedLines(array $beforeRows, array $afterRows, string $code): array
{
    $out = [];
    foreach ($beforeRows + $afterRows as $rid => $_) {
        $b = $beforeRows[$rid] ?? null;
        $a = $afterRows[$rid] ?? null;
        if (($b['code'] ?? $a['code']) !== $code && ($a['code'] ?? $b['code']) !== $code) {
            continue;
        }
        if ($b !== null && $a !== null && abs($a['qty'] - $b['qty']) < 0.0005 && abs($a['amt'] - $b['amt']) < 0.005 && $a['code'] === $b['code']) {
            continue;
        }
        $kind = $b === null ? 'added' : ($a === null ? 'removed' : 'changed');
        $ref = $kind === 'removed' ? $b['ref'] : $a['ref'];
        $out[] = ['row' => (int)$rid, 'kind' => $kind, 'ref' => $ref, 'sourced' => recalcHasSource($ref)];
    }
    return $out;
}
