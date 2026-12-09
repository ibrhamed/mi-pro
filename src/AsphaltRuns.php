<?php
declare(strict_types=1);

namespace MiPro;

/**
 * HORUS port P7 (docs/horus_asbuilt_port_spec_2026-12-09.md §2.7 layer 4, §4 P7): asphalt segments that still need their
 * street class (main/secondary, maintained, walkway), gathered so the reviewer classifies a whole run with one click.
 * Translated from HORUS app/Services/AsphaltRuns.php (runs() unchanged in logic; forPage() over MI PRO's saved reading).
 * No street names: the drawings' Arabic text layer is broken (HORUS, 252042997).
 *   geometric continuity of the drawn cable paths: pieces whose ends meet within 3 pt on the same direction (±10°), broken at
 *   every bend over 10° and every junction of three or more; each segment label joins its nearest piece (within 15 pt)
 *   unless another run is about as near (within 30%), then it stays on its own.
 * HORUS measured on 252042997 «ALL»: 33 asphalt segments -> 21 in 4 runs, 7 ambiguous, 5 alone (16 clicks instead of 33).
 * Read only. (HORUS's other grouping, «the same feeder route», needs the confirmed feeder links of P6.)
 */
final class AsphaltRuns
{
    private const SNAP = 3.0;
    private const TURN = 10.0;
    private const NEAR = 15.0;
    private const TIE = 1.3;

    /**
     * The groups of one page: the AS segments of the new reader (source_id => label centre) over the page's colored paths.
     *
     * @param list<array<string, mixed>> $observations the new reader's observations (DrawingReader::latestHorus data)
     * @param list<array{0: float, 1: float, 2: float, 3: float}> $paths  the page's cable edges [x1, y1, x2, y2, ...]
     * @param array<string, string> $classified source_id => class already decided (left out)
     * @return array{runs: list<list<string>>, alone: list<string>, segments: int}
     */
    public static function forPage(array $observations, int $page, array $paths, array $classified = []): array
    {
        $labels = [];
        foreach ($observations as $o) {
            if (!is_array($o) || ($o['kind'] ?? '') !== 'segment' || ($o['surface'] ?? '') !== 'AS' || (int)($o['page'] ?? 0) !== $page
                || ($o['state'] ?? '') === 'excluded') {
                continue;
            }
            $id = (string)($o['source_id'] ?? '');
            $b = $o['bbox'] ?? null;
            if ($id === '' || isset($classified[$id]) || !is_array($b) || count($b) < 4) {
                continue;
            }
            $labels[$id] = [((float)$b[0] + (float)$b[2]) / 2, ((float)$b[1] + (float)$b[3]) / 2];
        }
        if ($labels === []) {
            return ['runs' => [], 'alone' => [], 'segments' => 0];
        }
        $polylines = array_map(static fn(array $p): array => [[(float)$p[0], (float)$p[1]], [(float)$p[2], (float)$p[3]]], $paths);
        return self::runs($polylines, $labels) + ['segments' => count($labels)];
    }

    /**
     * Every page of the new reader's saved result (DrawingReader::latestHorus data): the runs, and each AS segment's text,
     * length and milling width (horus_extract 'milling').
     *
     * @param array<string, mixed>|null $horus
     * @return array{segments: int, clicks: int, pages: list<array<string, mixed>>, by_id: array<string, array<string, mixed>>}
     */
    public static function forResult(?array $horus): array
    {
        $out = ['segments' => 0, 'clicks' => 0, 'pages' => [], 'by_id' => []];
        $obs = is_array($horus['extraction']['observations'] ?? null) ? $horus['extraction']['observations'] : [];
        $milling = [];
        foreach ((array)($horus['milling'] ?? []) as $m) {
            if (is_array($m) && isset($m['source_id'])) {
                $milling[(string)$m['source_id']] = $m;
            }
        }
        foreach ($obs as $o) {
            if (is_array($o) && ($o['kind'] ?? '') === 'segment' && ($o['surface'] ?? '') === 'AS' && isset($o['source_id'])) {
                $id = (string)$o['source_id'];
                $out['by_id'][$id] = ['text' => (string)($o['raw_text'] ?? ''), 'length' => $o['length'] ?? null,
                    'page' => (int)($o['page'] ?? 0), 'milling' => $milling[$id] ?? null];
            }
        }
        foreach ((array)($horus['cable_paths'] ?? []) as $pg) {
            if (!is_array($pg) || !is_array($pg['paths'] ?? null)) {
                continue;
            }
            $r = self::forPage($obs, (int)($pg['page'] ?? 0), $pg['paths']);
            if ($r['segments'] === 0) {
                continue;
            }
            $out['segments'] += $r['segments'];
            $out['clicks'] += count($r['runs']) + count($r['alone']);
            $out['pages'][] = ['page' => (int)$pg['page']] + $r;
        }
        return $out;
    }

    /**
     * The continuity rule on plain geometry (HORUS AsphaltRuns::runs).
     *
     * @param list<list<array{0: float, 1: float}>> $polylines drawn cable paths
     * @param array<string, array{0: float, 1: float}> $labels segment id => label centre
     * @return array{runs: list<list<string>>, alone: list<string>} runs of two or more segments; the rest alone
     */
    public static function runs(array $polylines, array $labels): array
    {
        $pieces = [];
        foreach ($polylines as $points) {
            for ($i = 1; $i < count($points); $i++) {
                $pieces[] = [$points[$i - 1], $points[$i]];
            }
        }
        $nodes = [];
        $node = static function (array $point) use (&$nodes): int {
            foreach ($nodes as $i => $n) {
                if (hypot($n[0] - $point[0], $n[1] - $point[1]) <= self::SNAP) {
                    return $i;
                }
            }
            $nodes[] = $point;
            return count($nodes) - 1;
        };
        $byNode = [];
        $direction = [];
        foreach ($pieces as $k => [$a, $b]) {
            $byNode[$node($a)][] = $k;
            $byNode[$node($b)][] = $k;
            $direction[$k] = atan2($b[1] - $a[1], $b[0] - $a[0]);
        }
        $turn = static fn(float $x, float $y): float => min(fmod(abs($x - $y), M_PI), M_PI - fmod(abs($x - $y), M_PI)) * 180 / M_PI;
        $parent = array_keys($pieces);
        $find = static function (int $x) use (&$parent, &$find): int {
            return $parent[$x] === $x ? $x : ($parent[$x] = $find($parent[$x]));
        };
        foreach ($byNode as $ends) {
            // A joint of exactly two pieces in line continues the run; a bend or a junction of three or more breaks it.
            if (count($ends) === 2 && $turn($direction[$ends[0]], $direction[$ends[1]]) <= self::TURN) {
                $parent[$find($ends[0])] = $find($ends[1]);
            }
        }
        $distance = static function (array $c, array $a, array $b): float {
            [$dx, $dy] = [$b[0] - $a[0], $b[1] - $a[1]];
            $t = ($dx * $dx + $dy * $dy) > 0 ? max(0.0, min(1.0, (($c[0] - $a[0]) * $dx + ($c[1] - $a[1]) * $dy) / ($dx * $dx + $dy * $dy))) : 0.0;
            return hypot($a[0] + $t * $dx - $c[0], $a[1] + $t * $dy - $c[1]);
        };
        $members = [];
        $alone = [];
        foreach ($labels as $id => $centre) {
            // The nearest distance to each run, so two pieces of the same run never make a label ambiguous.
            $byRun = [];
            foreach ($pieces as $k => [$a, $b]) {
                $run = $find($k);
                $byRun[$run] = min($byRun[$run] ?? INF, $distance($centre, $a, $b));
            }
            asort($byRun);
            $near = array_slice($byRun, 0, 2, true);
            $first = array_key_first($near);
            $distances = array_values($near);
            if ($first === null || $distances[0] > self::NEAR || (isset($distances[1]) && $distances[1] <= $distances[0] * self::TIE)) {
                $alone[] = (string)$id;
                continue;
            }
            $members[$first][] = (string)$id;
        }
        $runs = [];
        foreach ($members as $ids) {
            if (count($ids) >= 2) {
                $runs[] = $ids;
            } else {
                $alone[] = $ids[0];
            }
        }
        return ['runs' => $runs, 'alone' => $alone];
    }
}
