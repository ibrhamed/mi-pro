<?php
declare(strict_types=1);

namespace MiPro;

/**
 * HORUS port P6a (docs/horus_asbuilt_port_spec_2026-12-09.md §2.4, §4 P6): feeders and the segments they pass through
 * (owner, 2026-11-24: «المغذيات تكون مربوطة بالقياسات اللي عليها أثناء مرور المسار»). Translated from HORUS
 * app/Services/FeederRoutes.php fromAggregate() and SourceRouteLinks::allocationsFitMix(); the routes and links are the ones
 * a person saved (wo_cable_routes / wo_route_links, migration 040), the segments the new reader's readings of the same drawing.
 *
 * - A segment one feeder runs through alone is its own length; a segment shared by several feeders in one trench counts its
 *   length for each of them (cable length = length × the feeder's cable count there), and the trench once.
 * - A saved feeder with no linked segment, and a measured segment no feeder is linked to, are «غير محسوم»: never assigned by guess.
 * Proposals only: nothing here reaches the BOQ.
 */
final class FeederLinks
{
    public const UNRESOLVED = 'غير محسوم';

    public const NOTE = 'طول المغذي من مقاطع المخطط المربوطة بيه: المقطع المشترك بيتحسب لكل مغذي بيعدّي فيه، والحفرية مرة واحدة. واللي مالوش ربط مؤكد «غير محسوم».';

    /**
     * The key a reader run is saved under (review H1 / M1): its page and run id (the id restarts on every page) and a short
     * signature of its ends, size and voltage, so a run renumbered by a later reading of the same drawing never takes the
     * place of another run's saved route.
     *
     * @param array<string, mixed> $run network_summary.runs[]
     */
    public static function routeKey(array $run): string
    {
        $sig = [trim((string)($run['from'] ?? '')), trim((string)($run['to'] ?? '')), trim((string)($run['size'] ?? '')), strtoupper(trim((string)($run['voltage'] ?? '')))];
        return max(1, (int)($run['page'] ?? 1)) . ':' . trim((string)($run['id'] ?? '')) . ':' . substr(sha1(json_encode($sig, JSON_UNESCAPED_UNICODE)), 0, 10);
    }

    /**
     * The run's place on the drawing, «page:run id:» (the start of its routeKey). One saved route per place (re-review M2):
     * a later reading of the same drawing that names an end differently changes the signature, not the place, so the run
     * is never offered again beside the route saved from the older reading.
     */
    public static function routeSlot(string $routeKey): string
    {
        $p = explode(':', $routeKey);
        return count($p) >= 3 ? $p[0] . ':' . $p[1] . ':' : $routeKey;
    }

    /** A run end's equipment name to keep: none for the reader's «no equipment» placeholder (review L6). */
    public static function endName(array $run, string $side): string
    {
        $v = trim((string)($run[$side] ?? ''));
        return $v === HorusReviewImporter::NO_EQUIPMENT ? '' : $v;
    }

    /** A route's display name: «from ← to» (HORUS endLabel without the hash placeholders MI PRO never writes). */
    public static function name(array $route): string
    {
        $end = static fn($v): string => trim((string)$v) === '' ? '؟' : trim((string)$v);
        return $end($route['from_equipment'] ?? null) . ' ← ' . $end($route['to_equipment'] ?? null);
    }

    /**
     * @param list<array<string, mixed>> $routes saved routes: id, from_equipment, to_equipment, voltage, size, cable_count, route_key
     * @param list<array{route_id: int|string, observation_id: string, count: int}> $links the saved links
     * @param list<array<string, mixed>> $observations the new reader's readings (segments by source_id)
     * @return array<string, mixed>
     */
    public static function feeders(array $routes, array $links, array $observations): array
    {
        $segments = [];
        foreach ($observations as $o) {
            if (is_array($o) && ($o['kind'] ?? '') === 'segment' && ($o['state'] ?? '') !== 'excluded' && isset($o['source_id'])) {
                $segments[(string)$o['source_id']] = $o;
            }
        }
        $byId = [];
        foreach ($routes as $r) {
            $byId[(string)$r['id']] = $r;
        }
        // which feeders run through each segment (links to a segment of this reading only)
        $through = [];
        $stale = [];
        foreach ($links as $l) {
            $rid = (string)$l['route_id'];
            $oid = (string)$l['observation_id'];
            if (!isset($byId[$rid])) {
                continue;
            }
            if (!isset($segments[$oid])) {
                $stale[$rid][] = $oid;
                continue;
            }
            $through[$oid][$rid] = max(1, (int)$l['count']);
        }
        $feeders = [];
        foreach ($routes as $route) {
            $rid = (string)$route['id'];
            $rows = [];
            foreach ($through as $oid => $owners) {
                if (!isset($owners[$rid])) {
                    continue;
                }
                $s = $segments[$oid];
                $length = self::num($s['length'] ?? null);
                $count = $owners[$rid];
                $others = array_values(array_diff(array_map('strval', array_keys($owners)), [$rid]));
                $rows[] = ['observation_id' => $oid, 'text' => (string)($s['raw_text'] ?? ''), 'page' => (int)($s['page'] ?? 0),
                    'bbox' => $s['bbox'] ?? null, 'length' => $length, 'count' => $count,
                    'cable_length' => $length === null ? null : self::fmt($length * $count),
                    'shared' => $others !== [], 'cables_in_trench' => array_sum($owners),
                    'trench_cables' => self::cableCount($s),
                    'shared_with' => array_map(static fn(string $id): array => ['id' => $id, 'name' => self::name($byId[$id] ?? [])], $others)];
            }
            $base = ['id' => $route['id'], 'name' => self::name($route), 'from' => (string)($route['from_equipment'] ?? ''), 'to' => (string)($route['to_equipment'] ?? ''),
                'voltage' => $route['voltage'] ?? null, 'size' => $route['size'] ?? null, 'cable_count' => $route['cable_count'] ?? null,
                'route_key' => $route['route_key'] ?? null, 'stale_links' => $stale[$rid] ?? []];
            if ($rows === []) {
                $feeders[] = $base + ['status' => self::UNRESOLVED, 'length' => null, 'cable_length' => null, 'alone_length' => null,
                    'shared_length' => null, 'segments' => [], 'reason' => ($stale[$rid] ?? []) !== []
                        ? 'المقاطع اللي اتربطت قبل كده مش في قراءة المخطط الحالية' : 'لا مقطع مؤكد مرتبط به'];
                continue;
            }
            $unknown = array_filter($rows, static fn(array $s): bool => $s['length'] === null);
            $sum = static fn(array $list, string $f): string => self::fmt(array_sum(array_map(static fn(array $s): float => (float)($s[$f] ?? 0), $list)));
            $feeders[] = $base + ['status' => 'linked', 'length' => $sum($rows, 'length'), 'cable_length' => $sum($rows, 'cable_length'),
                'alone_length' => $sum(array_filter($rows, static fn(array $s): bool => !$s['shared']), 'length'),
                'shared_length' => $sum(array_filter($rows, static fn(array $s): bool => $s['shared']), 'length'),
                'segments' => $rows, 'reason' => $unknown === [] ? '' : 'فيه مقطع طوله ملتبس، ومش داخل في الطول'];
        }
        $unlinked = [];
        $trench = 0.0;
        foreach ($segments as $oid => $s) {
            $length = self::num($s['length'] ?? null);
            if (isset($through[$oid])) {
                $trench += $length ?? 0.0;   // a linked segment's trench, once however many feeders share it
                continue;
            }
            $unlinked[] = ['observation_id' => $oid, 'text' => (string)($s['raw_text'] ?? ''), 'page' => (int)($s['page'] ?? 0), 'bbox' => $s['bbox'] ?? null,
                'length' => $length, 'cable_count' => self::cableCount($s), 'status' => self::UNRESOLVED, 'reason' => 'لا مغذي مؤكد مرتبط بالمقطع'];
        }
        $linked = array_values(array_filter($feeders, static fn(array $f): bool => $f['status'] === 'linked'));
        return ['feeders' => $feeders, 'unlinked_segments' => $unlinked,
            'totals' => ['feeders' => count($feeders), 'linked' => count($linked),
                'feeder_cable_m' => self::fmt(array_sum(array_map(static fn(array $f): float => (float)$f['cable_length'], $linked))),
                'trench_m' => self::fmt($trench), 'unlinked_segments' => count($unlinked),
                'unlinked_length_m' => self::fmt(array_sum(array_map(static fn(array $u): float => (float)($u['length'] ?? 0), $unlinked)))],
            'note' => self::NOTE];
    }

    /**
     * Whether the links asked on one segment fit its cable count (HORUS save(): «توزيع المسارات يتجاوز عدد كابلات الحفرية»):
     * every count 1..100, and their sum at most the segment's cable count when the reading has one. Null = fits; else the reason.
     *
     * @param array<string, mixed> $segment the reading
     * @param list<int> $counts this route's count and every other route's count on the segment
     */
    public static function fitsSegment(array $segment, array $counts): ?string
    {
        foreach ($counts as $c) {
            if (!is_int($c) || $c < 1 || $c > 100) {
                return 'عدد الكابلات في الربط لازم يكون من 1 لـ 100';
            }
        }
        $cables = self::cableCount($segment);
        if ($cables !== null && array_sum($counts) > $cables) {
            return 'توزيع المسارات (' . array_sum($counts) . ') أكتر من عدد كابلات الحفرية (' . $cables . ') في ' . (string)($segment['raw_text'] ?? '');
        }
        return null;
    }

    /** The segment's cable count as the reader proposed it, or null (never a sample-majority guess, HORUS model_preview). */
    public static function cableCount(array $segment): ?int
    {
        $p = is_array($segment['proposal'] ?? null) ? $segment['proposal'] : [];
        $n = $segment['cable_count'] ?? null;
        if ($n === null && ($p['count_basis'] ?? null) !== 'sample_majority') {
            $n = $p['cable_count'] ?? null;
        }
        return is_int($n) && $n > 0 ? $n : null;
    }

    private static function num($v): ?float
    {
        return is_numeric($v) ? (float)$v : null;
    }

    private static function fmt(float $v): string
    {
        $s = rtrim(rtrim(number_format(round($v, 3), 3, '.', ''), '0'), '.');
        return $s === '-0' ? '0' : $s;
    }
}
