<?php
declare(strict_types=1);

/**
 * G-2: the approved HORUS packages as the referee of an engine change (scripts/exam_golden.php --compare).
 *
 * WHAT IS PROTECTED: the baseline CSV carries the DEVELOPMENT orders only (held-out lines are never written, so they stay
 * unseen): with docs/exam/golden_exam_2026-12-10.csv that is 16 development orders / 61 matched certificate lines. The 7
 * held-out orders of the 23 are NOT protected line by line (only their totals are printed, report only).
 *
 * Owner 2026-12-10: «لو أصلحنا خطأ فطبيعي المبلغ يزيد أو ينقص، المهم الإصلاح يغير النتايج إلى الصح». So the compare
 * STOPS on one thing only: a certificate line that MATCHED in the baseline and no longer matches (right → wrong) —
 * its status is not `match` now, its order failed to run, or its order was not run at all. Everything else is
 * report only: a line that newly matches (improvement), a line that was already wrong and moved, order totals.
 *
 * An order the exam could not start because it already has rows in the DB (a copy of mipro_golden: the exam needs an
 * empty order) prints «SKIP for this order» — not a regression, not a pass. Exit (goldenCompareExit, review MEDIUM-1 /
 * MEDIUM-2 of the gates, coordinator 2026-12-10):
 *   5 = a baseline match lost (right → wrong), OR a HELD-OUT order skipped (the blind measurement is lost) — wins over 9;
 *   9 = not measured: a DEVELOPMENT order skipped (line «G2 SKIP dev orders not measured: …»), or a baseline order whose
 *       golden JSON file is missing (line «G2 SKIP golden JSON missing: …») — shown, never a pass, never a regression;
 *   0 = everything measured, no match lost.
 *
 * REFRESHING THE BASELINE (only the executor holding docs/AGENT_LOCK.md, only after an engine change whose compare shows
 * improvements and no regression has been accepted / applied — never to make a regression go away):
 *   $env:MIPRO_DB_NAME='mipro_test'; php scripts/exam_golden.php --out=docs/exam/golden_exam_<YYYY-MM-DD>.md
 *   (on a fresh clone of mipro_golden + the pending steps, e.g. right after tests/run_tests.ps1 step 2; a NEW file name:
 *   the script refuses to write over GOLDEN_BASELINE_DEFAULT), then set GOLDEN_BASELINE_DEFAULT below to the new .csv and
 *   commit both with the compare output in the commit message.
 * Worktrees: docs/reviewer/team/held_out_proposed.csv is not tracked, so a worktree run is SKIP (exit 9) unless
 * --heldout=PATH is given.
 *
 * Pure functions, no DB: tests/EngineeringTestSuite.php (Suite G12) calls them on crafted rows.
 */

/** The default baseline (engine level, no --texts): the first measured exam, 2026-12-10 (commit ef21a74d / d815415f). */
const GOLDEN_BASELINE_DEFAULT = 'docs/exam/golden_exam_2026-12-10.csv';

/**
 * Reads an exam CSV: rows keyed «wo|type|code» → [wo, type, partition, code, status, exp_value, got_value].
 * @return array<string, array{wo:string, type:string, partition:string, code:string, status:string, exp_value:float, got_value:float}>
 */
function goldenBaselineRead(string $csvPath): array
{
    $fh = @fopen($csvPath, 'r');
    if ($fh === false) {
        throw new RuntimeException("baseline not readable: {$csvPath}");
    }
    $hdr = array_map(static fn($h) => trim((string)$h, "\xEF\xBB\xBF \t"), (array)fgetcsv($fh));
    foreach (['wo', 'type', 'partition', 'code', 'status'] as $need) {
        if (!in_array($need, $hdr, true)) {
            fclose($fh);
            throw new RuntimeException("baseline {$csvPath} has no column «{$need}»");
        }
    }
    $out = [];
    while (($row = fgetcsv($fh)) !== false) {
        if ($row === [null]) {
            continue;
        }
        $r = array_combine($hdr, array_slice(array_pad($row, count($hdr), ''), 0, count($hdr)));
        $k = trim((string)$r['wo']) . '|' . trim((string)$r['type']) . '|' . trim((string)$r['code']);
        $out[$k] = ['wo' => trim((string)$r['wo']), 'type' => trim((string)$r['type']), 'partition' => trim((string)$r['partition']),
            'code' => trim((string)$r['code']), 'status' => trim((string)$r['status']),
            'exp_value' => (float)($r['exp_value'] ?? 0), 'got_value' => (float)($r['got_value'] ?? 0)];
    }
    fclose($fh);
    return $out;
}

/**
 * Compares the exam results now ($results = exam_golden.php's per-order list: wo, type, partition, error, lines[code,
 * status, got_v, exp_v], engine_total, exp_total) with the baseline rows.
 * $onlyRan = true when the run was limited (--only): baseline orders that did not run are left out, not regressions.
 * An order with 'skipped' set (rows already in the DB) is listed in 'skipped' and its lines are not compared.
 * $goldenWos = the order numbers that have a golden JSON file (null = not checked): a baseline order that did not run
 * and has no JSON is listed in 'missing_golden' (SKIP, exit 9), not as a regression «order not run».
 * @return array{regressions: list<array{wo:string, type:string, code:string, partition:string, now:string}>,
 *               improvements: list<array{wo:string, type:string, code:string, partition:string, was:string}>,
 *               moved_wrong: list<array{wo:string, type:string, code:string, was:string, now:string}>,
 *               totals: list<array{wo:string, type:string, base_err:float, now_err:?float}>, baseline_matched:int}
 */
function goldenCompare(array $baseline, array $results, bool $onlyRan = false, ?array $goldenWos = null): array
{
    $now = [];
    $orders = [];
    foreach ($results as $r) {
        $ok = $r['wo'] . '|' . $r['type'];
        $orders[$ok] = $r;
        foreach ($r['lines'] ?? [] as $l) {
            $now[$ok . '|' . $l['code']] = $l;
        }
    }
    $out = ['regressions' => [], 'improvements' => [], 'moved_wrong' => [], 'totals' => [], 'skipped' => [], 'missing_golden' => [], 'baseline_matched' => 0];
    foreach ($orders as $ok => $r) {
        if (($r['skipped'] ?? null) !== null) {
            $out['skipped'][] = ['wo' => (string)$r['wo'], 'type' => (string)$r['type'], 'partition' => (string)$r['partition'], 'why' => (string)$r['skipped']];
        }
    }
    $baseOrders = [];
    foreach ($baseline as $k => $b) {
        $ok = $b['wo'] . '|' . $b['type'];
        $baseOrders[$ok] ??= ['wo' => $b['wo'], 'type' => $b['type'], 'exp' => 0.0, 'got' => 0.0];
        $baseOrders[$ok]['exp'] += $b['status'] === 'not_fed' ? 0.0 : $b['exp_value'];
        $baseOrders[$ok]['got'] += $b['got_value'];
        if ($onlyRan && !isset($orders[$ok])) {
            continue;
        }
        $order = $orders[$ok] ?? null;
        if (($order['skipped'] ?? null) !== null) {
            if ($b['status'] === 'match') {
                $out['baseline_matched']++;
            }
            continue; // listed in 'skipped': not a regression, not a pass
        }
        if ($order === null && $goldenWos !== null && !in_array($b['wo'], $goldenWos, true)) {
            if ($b['status'] === 'match') {
                $out['baseline_matched']++;
            }
            $out['missing_golden'][$ok] ??= ['wo' => $b['wo'], 'type' => $b['type'], 'partition' => $b['partition'], 'why' => 'golden JSON missing (' . $b['wo'] . '.json)'];
            continue; // SKIP (exit 9): not measured, not a regression
        }
        $l = $now[$k] ?? null;
        $nowStatus = $order === null ? 'order not run' : ($order['error'] !== null ? 'order failed: ' . $order['error'] : ($l['status'] ?? 'line gone'));
        $part = (string)($order['partition'] ?? $b['partition']);
        if ($b['status'] === 'match') {
            $out['baseline_matched']++;
            if ($nowStatus !== 'match') {
                $out['regressions'][] = ['wo' => $b['wo'], 'type' => $b['type'], 'code' => $b['code'], 'partition' => $part, 'now' => $nowStatus];
            }
        } elseif ($nowStatus === 'match') {
            $out['improvements'][] = ['wo' => $b['wo'], 'type' => $b['type'], 'code' => $b['code'], 'partition' => $part, 'was' => $b['status']];
        } elseif ($l !== null && ($l['status'] !== $b['status'] || abs((float)$l['got_v'] - $b['got_value']) > 0.005)) {
            $out['moved_wrong'][] = ['wo' => $b['wo'], 'type' => $b['type'], 'code' => $b['code'], 'partition' => $part, 'was' => $b['status'], 'now' => (string)$l['status']];
        }
    }
    // lines matching now that the baseline did not list at all (an order in the baseline: a new certificate line match)
    foreach ($now as $k => $l) {
        [$wo, $type] = explode('|', $k);
        if (!isset($baseline[$k]) && isset($baseOrders[$wo . '|' . $type]) && $l['status'] === 'match' && ($orders[$wo . '|' . $type]['skipped'] ?? null) === null) {
            $out['improvements'][] = ['wo' => $wo, 'type' => $type, 'code' => (string)$l['code'], 'partition' => (string)$orders[$wo . '|' . $type]['partition'], 'was' => 'not in baseline'];
        }
    }
    // order totals (development orders of the baseline): report only
    foreach ($baseOrders as $ok => $bo) {
        $o = $orders[$ok] ?? null;
        if ($onlyRan && $o === null) {
            continue;
        }
        $out['totals'][] = ['wo' => $bo['wo'], 'type' => $bo['type'], 'base_err' => round($bo['got'] - $bo['exp'], 2),
            'now_err' => $o === null || $o['error'] !== null ? null : round((float)$o['engine_total'] - (float)$o['exp_total'], 2)];
    }
    $out['missing_golden'] = array_values($out['missing_golden']);
    return $out;
}

/** G-2 exit: 5 = a match lost or a held-out order skipped (wins); 9 = a development order skipped / a golden JSON missing; 0 = OK. */
function goldenCompareExit(array $cmp): int
{
    $heldOutSkipped = array_filter($cmp['skipped'] ?? [], static fn(array $x): bool => $x['partition'] === 'held_out');
    if (($cmp['regressions'] ?? []) !== [] || $heldOutSkipped !== []) {
        return 5;
    }
    return (($cmp['skipped'] ?? []) !== [] || ($cmp['missing_golden'] ?? []) !== []) ? 9 : 0;
}

/** The compare as text lines (held-out orders: counts only, never a code). */
function goldenCompareLines(array $cmp, string $baselinePath): array
{
    $L = [];
    $L[] = 'G-2 compare vs baseline ' . $baselinePath . ': baseline matched lines=' . $cmp['baseline_matched']
        . ' regressions(matched->not)=' . count($cmp['regressions']) . ' improvements=' . count($cmp['improvements'])
        . ' wrong_lines_moved=' . count($cmp['moved_wrong']) . ' skipped_orders=' . count($cmp['skipped'] ?? [])
        . ' missing_golden=' . count($cmp['missing_golden'] ?? []);
    foreach ($cmp['skipped'] ?? [] as $x) {
        $L[] = '  SKIP ' . $x['wo'] . '/' . $x['type'] . ($x['partition'] === 'held_out' ? ' (held_out)' : '') . ': ' . $x['why'];
    }
    $devSkipped = array_values(array_filter($cmp['skipped'] ?? [], static fn(array $x): bool => $x['partition'] !== 'held_out'));
    $heldSkipped = array_values(array_filter($cmp['skipped'] ?? [], static fn(array $x): bool => $x['partition'] === 'held_out'));
    if ($devSkipped !== []) {
        $L[] = 'G2 SKIP dev orders not measured: ' . implode(', ', array_map(static fn(array $x): string => $x['wo'], $devSkipped));
    }
    if (($cmp['missing_golden'] ?? []) !== []) {
        $L[] = 'G2 SKIP golden JSON missing: ' . implode(', ', array_map(static fn(array $x): string => $x['wo'] . '/' . $x['type'] . ' (' . $x['why'] . ')', $cmp['missing_golden']));
    }
    if ($heldSkipped !== []) {
        $L[] = 'G2 STOP held-out orders not measured (the blind measurement is lost): ' . implode(', ', array_map(static fn(array $x): string => $x['wo'], $heldSkipped));
    }
    $held = [];
    foreach ($cmp['regressions'] as $x) {
        if ($x['partition'] === 'held_out') {
            $held[$x['wo'] . '/' . $x['type']] = ($held[$x['wo'] . '/' . $x['type']] ?? 0) + 1;
            continue;
        }
        $L[] = '  REGRESSION ' . $x['wo'] . '/' . $x['type'] . ' ' . $x['code'] . ': match -> ' . $x['now'];
    }
    foreach ($held as $o => $n) {
        $L[] = '  REGRESSION ' . $o . ' (held_out): ' . $n . ' line(s) match -> not';
    }
    foreach ($cmp['improvements'] as $x) {
        $L[] = '  improved ' . $x['wo'] . '/' . $x['type'] . ($x['partition'] === 'held_out' ? ' (held_out)' : ' ' . $x['code']) . ': ' . $x['was'] . ' -> match';
    }
    foreach ($cmp['moved_wrong'] as $x) {
        $L[] = '  (report) still not matching ' . $x['wo'] . '/' . $x['type']
            . (($x['partition'] ?? '') === 'held_out' ? ' (held_out): a line moved' : ' ' . $x['code'] . ': ' . $x['was'] . ' -> ' . $x['now']);
    }
    foreach ($cmp['totals'] as $t) {
        if ($t['now_err'] === null || abs($t['now_err'] - $t['base_err']) > 0.005) {
            $L[] = '  (report) order total ' . $t['wo'] . '/' . $t['type'] . ': engine - certificate ' . number_format($t['base_err'], 2)
                . ' -> ' . ($t['now_err'] === null ? 'not run' : number_format($t['now_err'], 2));
        }
    }
    return $L;
}
