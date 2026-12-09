<?php
declare(strict_types=1);

namespace MiPro;

/**
 * HORUS port P8 (docs/horus_asbuilt_port_spec_2026-12-09.md §2.10, §4 P8), show only: two versions of an order's drawing
 * compared reading by reading — added, removed, changed in place (a segment's length), moved, unchanged — per kind and page.
 * Translated from HORUS app/Services/DrawingRevisions.php (diff(), diffText(), fitAnchors(), apply() unchanged in logic);
 * the readings come from the new reader's saved results (<time>.horus.json, one per drawing document read) instead of
 * xc_observations. Old positions go through a similarity transform fitted on the labels both versions print once (HORUS
 * points(): «fitted»); without enough agreeing anchors, readings are compared by kind and text only (counts), and nothing
 * is reported as moved or changed in place. Nothing is stored, carried over or confirmed (the carry-over of reviews,
 * HORUS DrawingReviewCarryOver, needs the saved confirmations of P6).
 */
final class DrawingRevisions
{
    /** Same spot: centres within this many points (after the fit). */
    private const SAME_SPOT = 2.5;

    /** A reading with the same text this far at most counts as moved, not removed and added. */
    public const MOVE_RADIUS = 120.0;

    /** Minimum anchors, inlier share and residual (points) for a fitted transform to be used. */
    private const FIT_ANCHORS = 8;
    private const FIT_SHARE = .6;
    private const FIT_RESIDUAL = 3.0;

    /**
     * The readings of one saved result in HORUS DrawingRevisions::readings() shape.
     *
     * @param array<string, mixed> $horus
     * @return list<array{id: string, kind: string, text: string, raw_text: string, length: ?string, page: int, centre: ?array{0: float, 1: float}}>
     */
    public static function readings(array $horus): array
    {
        $out = [];
        foreach ((array)($horus['extraction']['observations'] ?? []) as $i => $o) {
            if (!is_array($o) || ($o['state'] ?? '') === 'excluded') {
                continue;
            }
            $box = $o['bbox'] ?? null;
            $out[] = ['id' => (string)($o['source_id'] ?? $i), 'kind' => (string)($o['kind'] ?? ''),
                'text' => mb_strtoupper((string)preg_replace('/\s+/u', '', (string)($o['raw_text'] ?? ''))), 'raw_text' => (string)($o['raw_text'] ?? ''),
                'length' => ($o['length'] ?? null) === null ? null : (string)$o['length'], 'page' => (int)($o['page'] ?? 0),
                'centre' => is_array($box) && count($box) >= 4 ? [((float)$box[0] + (float)$box[2]) / 2, ((float)$box[1] + (float)$box[3]) / 2] : null];
        }
        return $out;
    }

    /**
     * Two saved results of different drawing documents: the old one's readings fitted onto the new one's pages where enough
     * labels agree (HORUS points()), then diff(); else diffText().
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @return array<string, mixed>
     */
    public static function compare(array $old, array $new): array
    {
        $a = self::readings($old);
        $b = self::readings($new);
        $matrices = [];
        foreach (array_unique(array_column($a, 'page')) as $page) {
            $matrices[$page] = self::fitAnchors(array_values(array_filter($a, static fn(array $r): bool => $r['page'] === $page)),
                array_values(array_filter($b, static fn(array $r): bool => $r['page'] === $page)));
        }
        $fitted = array_filter($matrices) !== [];
        if ($fitted) {
            foreach ($a as &$reading) {
                $matrix = $matrices[$reading['page']] ?? null;
                if ($matrix !== null && $reading['centre'] !== null) {
                    $reading['centre'] = self::apply($matrix, $reading['centre']);
                }
            }
            unset($reading);
        }
        $out = $fitted ? self::diff($a, $b) : self::diffText($a, $b);
        $kinds = [];
        foreach (['old' => $a, 'new' => $b] as $side => $rows) {
            foreach ($rows as $r) {
                $kinds[$r['kind']][$side] = ($kinds[$r['kind']][$side] ?? 0) + 1;
            }
        }
        ksort($kinds);
        return $out + ['registration' => $fitted ? 'fitted' : null, 'fitted_pages' => array_keys(array_filter($matrices)),
            'counts' => array_map(static fn(array $k): array => ['old' => $k['old'] ?? 0, 'new' => $k['new'] ?? 0], $kinds),
            'old_sha' => (string)($old['source_sha'] ?? ''), 'new_sha' => (string)($new['source_sha'] ?? '')];
    }

    /**
     * A similarity transform (scale, rotation, shift) from one version's page onto the other's, fitted by least squares on the
     * readings whose kind and text occur exactly once on each page, outliers dropped and refitted (HORUS fitAnchors).
     *
     * @param list<array<string, mixed>> $old
     * @param list<array<string, mixed>> $new
     * @return list<list<float>>|null [[a, -b, tx], [b, a, ty]]
     */
    public static function fitAnchors(array $old, array $new): ?array
    {
        $key = static fn(array $r): string => $r['kind'] . '|' . $r['text'];
        $once = static function (array $list) use ($key): array {
            $groups = [];
            foreach ($list as $r) {
                if ($r['centre'] !== null && $r['text'] !== '') {
                    $groups[$key($r)][] = $r['centre'];
                }
            }
            return array_map(static fn(array $g): array => $g[0], array_filter($groups, static fn(array $g): bool => count($g) === 1));
        };
        [$a, $b] = [$once($old), $once($new)];
        $pairs = array_values(array_map(static fn($k): array => [$a[$k], $b[$k]], array_keys(array_intersect_key($a, $b))));
        if (count($pairs) < self::FIT_ANCHORS) {
            return null;
        }
        $solve = static function (array $pairs): ?array {
            $n = count($pairs);
            [$sx, $sy, $su, $sv] = [0.0, 0.0, 0.0, 0.0];
            foreach ($pairs as [[$x, $y], [$u, $v]]) {
                $sx += $x;
                $sy += $y;
                $su += $u;
                $sv += $v;
            }
            [$mx, $my, $mu, $mv] = [$sx / $n, $sy / $n, $su / $n, $sv / $n];
            [$num1, $num2, $den] = [0.0, 0.0, 0.0];
            foreach ($pairs as [[$x, $y], [$u, $v]]) {
                [$dx, $dy, $du, $dv] = [$x - $mx, $y - $my, $u - $mu, $v - $mv];
                $num1 += $dx * $du + $dy * $dv;
                $num2 += $dx * $dv - $dy * $du;
                $den += $dx * $dx + $dy * $dy;
            }
            if ($den <= 0) {
                return null;
            }
            [$ca, $cb] = [$num1 / $den, $num2 / $den];
            return [[$ca, -$cb, $mu - $ca * $mx + $cb * $my], [$cb, $ca, $mv - $cb * $mx - $ca * $my]];
        };
        $residual = static fn(array $m, array $p): float => hypot(self::apply($m, $p[0])[0] - $p[1][0], self::apply($m, $p[0])[1] - $p[1][1]);
        // Trim: refit without the worst anchor until every remaining one is within FIT_RESIDUAL (a few moved labels never steer the fit).
        $inliers = $pairs;
        while (true) {
            $matrix = $solve($inliers);
            if ($matrix === null || count($inliers) < self::FIT_ANCHORS || count($inliers) < self::FIT_SHARE * count($pairs)) {
                return null;
            }
            $errors = array_map(static fn(array $p): float => $residual($matrix, $p), $inliers);
            $worst = array_keys($errors, max($errors))[0];
            if ($errors[$worst] <= self::FIT_RESIDUAL) {
                return $matrix;
            }
            array_splice($inliers, $worst, 1);
        }
    }

    /** @param list<list<float>> $matrix @param array{0: float, 1: float} $point @return array{0: float, 1: float} */
    private static function apply(array $matrix, array $point): array
    {
        return [$matrix[0][0] * $point[0] + $matrix[0][1] * $point[1] + $matrix[0][2], $matrix[1][0] * $point[0] + $matrix[1][1] * $point[1] + $matrix[1][2]];
    }

    /**
     * Three passes per kind and page: same text in the same spot (unchanged), same spot with other text (changed), same text
     * elsewhere within MOVE_RADIUS (moved); the rest of the old readings were removed and the rest of the new ones added.
     *
     * @return array<string, mixed>
     */
    public static function diff(array $old, array $new): array
    {
        $out = ['added' => [], 'removed' => [], 'changed' => [], 'moved' => [], 'unchanged' => 0, 'same' => []];
        $distance = static fn(?array $a, ?array $b): float => $a === null || $b === null ? INF : hypot($a[0] - $b[0], $a[1] - $b[1]);
        $usedNew = [];
        $pending = [];
        foreach ($old as $o) {
            $best = null;
            foreach ($new as $j => $n) {
                if (!isset($usedNew[$j]) && $n['kind'] === $o['kind'] && $n['page'] === $o['page'] && $n['text'] === $o['text'] && $distance($o['centre'], $n['centre']) <= self::SAME_SPOT) {
                    $best = $j;
                    break;
                }
            }
            if ($best !== null) {
                $usedNew[$best] = true;
                $out['unchanged']++;
                $out['same'][] = [$o['id'], $new[$best]['id']];
            } else {
                $pending[] = $o;
            }
        }
        $left = [];
        foreach ($pending as $o) {
            $spot = null;
            foreach ($new as $j => $n) {
                if (!isset($usedNew[$j]) && $n['kind'] === $o['kind'] && $n['page'] === $o['page'] && $distance($o['centre'], $n['centre']) <= self::SAME_SPOT) {
                    $spot = $j;
                    break;
                }
            }
            if ($spot !== null) {
                $usedNew[$spot] = true;
                $out['changed'][] = ['kind' => $o['kind'], 'from' => $o['raw_text'], 'to' => $new[$spot]['raw_text'], 'from_length' => $o['length'], 'to_length' => $new[$spot]['length'],
                    'length_changed' => $o['length'] !== $new[$spot]['length'], 'old_id' => $o['id'], 'new_id' => $new[$spot]['id'], 'page' => $o['page']];
                continue;
            }
            $left[] = $o;
        }
        foreach ($left as $o) {
            $moved = null;
            $nearest = self::MOVE_RADIUS;
            foreach ($new as $j => $n) {
                $d = $distance($o['centre'], $n['centre']);
                if (!isset($usedNew[$j]) && $n['kind'] === $o['kind'] && $n['page'] === $o['page'] && $n['text'] === $o['text'] && $d <= $nearest) {
                    [$moved, $nearest] = [$j, $d];
                }
            }
            if ($moved !== null) {
                $usedNew[$moved] = true;
                $out['moved'][] = ['kind' => $o['kind'], 'text' => $o['raw_text'], 'distance' => round($nearest, 1), 'old_id' => $o['id'], 'new_id' => $new[$moved]['id'], 'page' => $o['page']];
            } else {
                $out['removed'][] = ['kind' => $o['kind'], 'text' => $o['raw_text'], 'length' => $o['length'], 'id' => $o['id'], 'page' => $o['page']];
            }
        }
        foreach ($new as $j => $n) {
            if (!isset($usedNew[$j])) {
                $out['added'][] = ['kind' => $n['kind'], 'text' => $n['raw_text'], 'length' => $n['length'], 'id' => $n['id'], 'page' => $n['page']];
            }
        }
        return $out;
    }

    /**
     * Without a fit the two layouts' coordinates are not comparable: readings are compared by kind and text only (counts),
     * so nothing is reported as moved or changed in place.
     *
     * @return array<string, mixed>
     */
    public static function diffText(array $old, array $new): array
    {
        $out = ['added' => [], 'removed' => [], 'changed' => [], 'moved' => [], 'unchanged' => 0, 'same' => []];
        $pool = [];
        foreach ($new as $n) {
            $pool[$n['kind'] . '|' . $n['text']][] = $n;
        }
        foreach ($old as $o) {
            $key = $o['kind'] . '|' . $o['text'];
            if (!empty($pool[$key])) {
                $out['same'][] = [$o['id'], array_shift($pool[$key])['id']];
                $out['unchanged']++;
            } else {
                $out['removed'][] = ['kind' => $o['kind'], 'text' => $o['raw_text'], 'length' => $o['length'], 'id' => $o['id'], 'page' => $o['page']];
            }
        }
        foreach ($pool as $left) {
            foreach ($left as $n) {
                $out['added'][] = ['kind' => $n['kind'], 'text' => $n['raw_text'], 'length' => $n['length'], 'id' => $n['id'], 'page' => $n['page']];
            }
        }
        return $out;
    }
}
