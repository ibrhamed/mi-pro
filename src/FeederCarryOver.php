<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use RuntimeException;

/**
 * HORUS port P8 carry-over (docs/horus_asbuilt_port_spec_2026-12-09.md §2.10, §4 P8): the feeder routes a person saved and
 * linked on the previous version of an order's drawing, carried onto the current version. Translated from HORUS
 * app/Services/FeederCarryOver.php: a route's segment moves only to the reading DrawingRevisions pairs as «same» (same kind,
 * page and printed text, so the same printed length, in the same spot after the two versions are registered on the labels
 * both print once); without a registration nothing is carried. A segment with no certain counterpart is a question for the
 * reviewer, never assigned. A route already saved on the current version is left as it is. plan() reads only; apply()
 * writes the routes and their links on the current version only for the plan the person was shown (its fingerprint), in one
 * transaction, through NetworkRepository (the same checks as a hand-made save: cable counts that fit each segment), audited.
 *
 * HORUS DrawingReviewCarryOver (a reading's reviewed values offered on the new version) has nothing to carry here: MI PRO
 * keeps no per-reading review on the drawing; the drawing's confirmations are the network ones (P6a / P6b). Devices are not
 * carried (as in HORUS): the carried routes' ends come back as device proposals on the current version. Nothing reaches the BOQ.
 */
final class FeederCarryOver
{
    public const NOTE = 'المسار بيتنقل بس لمقطع «مطابق» في النسخة الحالية: نفس النص والطول في نفس المكان بعد مطابقة النسختين على الوسوم المشتركة. وأي مقطع ما يتطابقش بيفضل سؤال للمراجع، ومش بيتربط لوحده. والنقل بزرار منك، ومش بيدخل المقايسة.';

    public function __construct(private PDO $pdo, private NetworkRepository $net)
    {
    }

    /**
     * @param array<string, mixed> $old the previous version's saved reading (DrawingReader::previousHorus()['data'])
     * @param array<string, mixed> $new the current version's saved reading (DrawingReader::latestHorus()['data'])
     * @param array<string, mixed>|null $compare DrawingRevisions::compare($old, $new) when the caller has it already
     * @return array<string, mixed>
     */
    public function plan(int $woId, array $old, array $new, ?array $compare = null): array
    {
        $from = (string)($old['source_sha'] ?? '');
        $to = (string)($new['source_sha'] ?? '');
        $out = ['from' => $from, 'to' => $to, 'registration' => null, 'feeders' => [], 'questions' => [], 'note' => self::NOTE];
        if (!preg_match('/^[0-9a-f]{64}$/', $from) || !preg_match('/^[0-9a-f]{64}$/', $to) || $from === $to) {
            return $out;
        }
        $old_routes = $this->net->routes($woId, $from);
        if ($old_routes === []) {
            return $out;
        }
        $compare ??= DrawingRevisions::compare($old, $new);
        $registered = ($compare['registration'] ?? null) === 'fitted';
        $out['registration'] = $registered ? 'fitted' : null;
        $oldReadings = array_column(DrawingRevisions::readings($old), null, 'id');
        $fittedPages = array_flip(array_map('intval', (array)($compare['fitted_pages'] ?? [])));
        $same = [];
        foreach ($registered ? (array)($compare['same'] ?? []) : [] as [$before, $now]) {
            if (isset($fittedPages[(int)($oldReadings[$before]['page'] ?? -1)])) {
                $same[(string)$before] = (string)$now;   // only on a page whose two versions were registered
            }
        }
        $segments = self::segments($new);
        $existing = $this->net->routes($woId, $to);
        $taken = [];
        $carriedFrom = [];
        foreach ($existing as $r) {
            $taken[trim((string)$r['from_equipment']) . '|' . trim((string)$r['to_equipment'])] = true;
            $p = json_decode((string)($r['proposal_json'] ?? ''), true);
            if (is_array($p['carried_from'] ?? null) && ($p['carried_from']['sha'] ?? '') === $from) {
                $carriedFrom[(int)($p['carried_from']['route_id'] ?? 0)] = true;
            }
        }
        $links = [];
        foreach ($this->net->links(array_column($old_routes, 'id')) as $l) {
            $links[$l['route_id']][] = $l;
        }
        // cables already linked on each segment of the current version (its own routes), to keep every carried link within
        // the segment's cable count (the check setLinks makes at the button, review M1)
        $usedOnNew = [];
        foreach ($this->net->links(array_column($existing, 'id')) as $l) {
            $usedOnNew[$l['observation_id']][] = $l['count'];
        }
        foreach ($old_routes as $route) {
            $name = FeederLinks::name($route);
            $carried = [];
            $questions = [];
            $exists = isset($carriedFrom[$route['id']]) || isset($taken[trim((string)$route['from_equipment']) . '|' . trim((string)$route['to_equipment'])]);
            $count = $route['cable_count'];
            if (!$exists && ($count === null || $count < 1 || $count > 100)) {
                // a route saved before the cable count was required cannot be saved again as it is (review M1)
                $out['questions'][] = ['feeder' => $name, 'route' => $route['id'], 'previous_id' => '', 'text' => $name, 'length' => null,
                    'reason' => 'عدد كابلات المسار مش متسجل في النسخة السابقة', 'question' => 'احفظ المسار يدوي على النسخة الحالية بعدد كابلاته'];
                $out['feeders'][] = ['id' => $route['id'], 'name' => $name, 'state' => 'blocked', 'carried' => [], 'questions' => 1, 'page' => (int)$route['page']];
                continue;
            }
            foreach ($links[$route['id']] ?? [] as $l) {
                $was = $oldReadings[$l['observation_id']] ?? null;
                $nowId = $same[$l['observation_id']] ?? null;
                $seg = $nowId === null ? null : ($segments[$nowId] ?? null);
                $fit = $exists || $seg === null || FeederLinks::cableCount($seg) === null ? null   // a route already here holds its own cables
                    : FeederLinks::fitsSegment($seg, array_merge([$l['count']], $usedOnNew[$nowId] ?? []));
                if ($seg !== null && FeederLinks::cableCount($seg) !== null && (int)($seg['page'] ?? 0) === (int)$route['page'] && $fit === null) {
                    $carried[] = ['observation_id' => $nowId, 'count' => $l['count'], 'text' => (string)($seg['raw_text'] ?? ''), 'previous_id' => $l['observation_id']];
                    if (!$exists) {
                        $usedOnNew[$nowId][] = $l['count'];   // the next carried route sees this one's cables too
                    }
                    continue;
                }
                $questions[] = ['feeder' => $name, 'route' => $route['id'], 'previous_id' => $l['observation_id'],
                    'text' => $was['raw_text'] ?? $l['segment_text'], 'length' => $was['length'] ?? null,
                    'reason' => !$registered ? 'النسختين ما اتطابقوش على وسوم مشتركة؛ مفيش ربط بيتنقل من غير مطابقة مكانية'
                        : ($nowId === null ? 'مفيش مقطع بنفس النص والطول في نفس المكان في النسخة الحالية'
                            : ($seg === null ? 'مقابله في النسخة الحالية مستبعد أو مش مقطع'
                                : ($fit !== null ? $fit : 'عدد كابلات مقابله في النسخة الحالية مش مقروء'))),
                    'question' => 'أنهي مقطع في النسخة الحالية بيقابل المقطع ده من المغذي؟'];
            }
            if ($exists && !isset($carriedFrom[$route['id']])) {
                $questions = [];   // saved by hand on the current version: its links are that person's, nothing to ask
            }
            $out['questions'] = array_merge($out['questions'], $questions);
            $out['feeders'][] = ['id' => $route['id'], 'name' => $name, 'state' => $exists ? 'exists' : ($carried !== [] ? 'carry' : 'none'),
                'carried' => $carried, 'questions' => count($questions), 'page' => (int)$route['page']];
        }
        return $out;
    }

    /** What the person saw: the carried segments and the questions; any change between showing and carrying is refused. */
    public static function fingerprint(array $plan): string
    {
        return hash('sha256', json_encode([$plan['from'], $plan['to'], array_map(static fn(array $f): array => [$f['id'], $f['state'], $f['carried']], $plan['feeders']),
            $plan['questions']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * Carry the plan's «carry» feeders onto the current version: each route saved there (marked carried_from) with the links
     * of its certain counterparts, all in one transaction; a plan other than the one shown is refused.
     *
     * @return array<string, mixed> the plan with «written»
     */
    public function apply(int $woId, array $old, array $new, string $fingerprint, ?int $userId): array
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM work_orders WHERE id = ? FOR UPDATE')->execute([$woId]);   // one carry per order at a time
            $plan = $this->plan($woId, $old, $new);
            if ($plan['registration'] !== 'fitted' || !hash_equals(self::fingerprint($plan), $fingerprint)) {
                throw new NetworkConflict('خطة النقل اتغيرت من ساعة ما اتعرضت؛ حدّث الصفحة وراجعها تاني');
            }
            $segments = self::segments($new);
            $byId = array_column($this->net->routes($woId, $plan['from']), null, 'id');
            $written = 0;
            foreach ($plan['feeders'] as $f) {
                $route = $byId[$f['id']] ?? null;
                if ($f['state'] !== 'carry' || $route === null) {
                    continue;
                }
                // the previous version's run ids, path and labels do not exist on this one (HORUS: route_ids => []): only the
                // route's own fields, at a place of its own, «carried-<route>»
                $run = ['id' => 'carried-' . $route['id'], 'page' => $route['page'], 'from' => (string)$route['from_equipment'],
                    'to' => (string)$route['to_equipment'], 'size' => (string)$route['size'], 'voltage' => (string)$route['voltage'],
                    'carried_from' => ['sha' => $plan['from'], 'route_id' => $route['id'], 'registration' => $plan['registration']]];
                $saved = $this->net->saveRoute($woId, $plan['to'], $run, $route['cable_count'], $userId);
                $wanted = [];
                foreach ($f['carried'] as $c) {
                    $wanted[$c['observation_id']] = $c['count'];
                }
                $this->net->setLinks($woId, (int)$saved['id'], (int)$saved['version'], $wanted, $segments, $plan['to'], $userId);
                $written++;
            }
            if ($written === 0) {
                throw new RuntimeException('مفيش مسار يتنقل');
            }
            (new AuditLogger($this->pdo))->log($woId, 'network.feeders_carried', $userId, Auth::role(), null,
                ['from' => $plan['from'], 'to' => $plan['to'], 'registration' => $plan['registration'], 'feeders' => $written,
                    'segments' => array_sum(array_map(static fn(array $f): int => $f['state'] === 'carry' ? count($f['carried']) : 0, $plan['feeders'])),
                    'questions' => $plan['questions']],
                'مسارات اتنقلت من النسخة السابقة للمخطط على المقاطع المطابقة بس (مش بيدخل المقايسة)');
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $plan + ['written' => $written];
    }

    /** @return array<string, array<string, mixed>> the current version's segment readings that are not excluded, by source_id */
    private static function segments(array $result): array
    {
        $out = [];
        foreach ((array)($result['extraction']['observations'] ?? []) as $o) {
            if (is_array($o) && isset($o['source_id']) && ($o['kind'] ?? '') === 'segment' && ($o['state'] ?? '') !== 'excluded') {
                $out[(string)$o['source_id']] = $o;
            }
        }
        return $out;
    }
}
