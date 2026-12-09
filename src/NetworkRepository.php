<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use RuntimeException;

/**
 * HORUS port P6a: the feeder routes a person saved on an order's drawing and the segments each runs through (migration 040:
 * wo_cable_routes, wo_route_links). The HORUS rules of SourceCableRoutes / SourceRouteLinks::save() kept: a route is saved
 * from the reader's proposed run with its ends, size and voltage; links are to segments of the new reader's reading of the
 * SAME drawing (sha) and page; the cables linked on a segment never exceed its cable count (FeederLinks::fitsSegment); every
 * change bumps the route's version, and a stale version is refused (another person changed it). Nothing is deleted: a
 * withdrawn route or link is archived. Audited (audit_events network.*). Nothing here reaches the BOQ.
 */
final class NetworkRepository
{
    private ?bool $hasTables = null;

    public function __construct(private PDO $pdo)
    {
    }

    /** Migration 040 applied here (review M4: the order page must not fail on a database without it). */
    public function tableExists(): bool
    {
        if ($this->hasTables === null) {
            try {
                $this->hasTables = $this->pdo->query("SHOW TABLES LIKE 'wo_route_links'")->fetchColumn() !== false
                    && $this->pdo->query("SHOW TABLES LIKE 'wo_cable_routes'")->fetchColumn() !== false;
            } catch (\Throwable) {
                $this->hasTables = false;
            }
        }
        return $this->hasTables;
    }

    /** @return list<array<string, mixed>> the order's active routes on the drawing */
    public function routes(int $woId, string $sha): array
    {
        $st = $this->pdo->prepare('SELECT * FROM wo_cable_routes WHERE work_order_id = ? AND document_sha = ? AND archived_at IS NULL ORDER BY page, id');
        $st->execute([$woId, $sha]);
        return array_map(static function (array $r): array {
            $r['id'] = (int)$r['id'];
            $r['page'] = (int)$r['page'];
            $r['version'] = (int)$r['version'];
            $r['cable_count'] = $r['cable_count'] === null ? null : (int)$r['cable_count'];
            return $r;
        }, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<array{route_id: int, observation_id: string, count: int, segment_text: string}> the active links of those routes */
    public function links(array $routeIds): array
    {
        $routeIds = array_values(array_filter(array_map('intval', $routeIds)));
        if ($routeIds === []) {
            return [];
        }
        $st = $this->pdo->prepare('SELECT route_id, observation_id, cable_count, segment_text FROM wo_route_links WHERE archived_at IS NULL AND route_id IN ('
            . implode(',', array_fill(0, count($routeIds), '?')) . ') ORDER BY id');
        $st->execute($routeIds);
        return array_map(static fn(array $r): array => ['route_id' => (int)$r['route_id'], 'observation_id' => (string)$r['observation_id'],
            'count' => (int)$r['cable_count'], 'segment_text' => (string)$r['segment_text']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Save a proposed run as a route (or bring an archived one with the same key back; the archived row as it was goes into
     * the audit, review M2). The ends, size and voltage must be set (HORUS: «ثبت نوع ومقاس وجهد المسار أولًا»), and the
     * route's cable count 1..100 (HORUS SourceRouteLinks: «ثبت عدد كابلات المسار قبل ربط مقاطع الحصر», review M3).
     *
     * @param array<string, mixed> $run the reader's run (network_summary.runs[]): id, page, from, to, size, voltage, labels...
     * @return array<string, mixed> the saved route
     */
    public function saveRoute(int $woId, string $sha, array $run, ?int $cableCount, ?int $userId): array
    {
        $key = trim((string)($run['id'] ?? '')) === '' ? '' : FeederLinks::routeKey($run);
        $from = FeederLinks::endName($run, 'from');
        $to = FeederLinks::endName($run, 'to');
        $size = trim((string)($run['size'] ?? ''));
        $voltage = strtoupper(trim((string)($run['voltage'] ?? '')));
        if ($key === '' || !preg_match('/^[0-9a-f]{64}$/', $sha)) {
            throw new RuntimeException('مسار من غير مفتاح أو مخطط');
        }
        if ($size === '' || !in_array($voltage, ['LV', 'MV'], true)) {
            throw new RuntimeException('ثبّت مقاس وجهد المسار الأول');
        }
        if ($cableCount === null || $cableCount < 1 || $cableCount > 100) {
            throw new RuntimeException('اكتب عدد كابلات المسار (من 1 لـ 100) قبل الحفظ');
        }
        $own = $this->begin();
        try {
            $st = $this->pdo->prepare('SELECT * FROM wo_cable_routes WHERE work_order_id = ? AND document_sha = ? AND route_key = ? FOR UPDATE');
            $st->execute([$woId, $sha, $key]);
            $old = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($old !== null && $old['archived_at'] === null) {
                throw new NetworkConflict('المسار ده محفوظ من قبل');
            }
            // re-review M2: one active route per place on the drawing (page + run id), whatever reading named its ends
            $st = $this->pdo->prepare('SELECT id FROM wo_cable_routes WHERE work_order_id = ? AND document_sha = ? AND route_key LIKE ? AND archived_at IS NULL FOR UPDATE');
            $st->execute([$woId, $sha, addcslashes(FeederLinks::routeSlot($key), '%_' . chr(92)) . '%']);
            if ($st->fetchColumn() !== false) {
                throw new NetworkConflict('المسار ده محفوظ من قبل من قراءة أقدم للمخطط؛ شيله الأول لو عايز تحفظه من جديد');
            }
            $proposal = json_encode($run, JSON_UNESCAPED_UNICODE);
            if ($old === null) {
                $this->pdo->prepare('INSERT INTO wo_cable_routes (work_order_id, document_sha, page, route_key, from_equipment, to_equipment, voltage, size,
                    cable_count, proposal_json, version, confirmed_by, confirmed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, NOW())')
                    ->execute([$woId, $sha, max(1, (int)($run['page'] ?? 1)), $key, mb_substr($from, 0, 191), mb_substr($to, 0, 191), $voltage,
                        mb_substr($size, 0, 32), $cableCount, $proposal, $userId]);
                $id = (int)$this->pdo->lastInsertId();
            } else {
                $id = (int)$old['id'];
                $this->pdo->prepare('UPDATE wo_cable_routes SET from_equipment = ?, to_equipment = ?, voltage = ?, size = ?, cable_count = ?, proposal_json = ?,
                    version = version + 1, confirmed_by = ?, confirmed_at = NOW(), archived_at = NULL, archived_by = NULL, archive_reason = \'\' WHERE id = ?')
                    ->execute([mb_substr($from, 0, 191), mb_substr($to, 0, 191), $voltage, mb_substr($size, 0, 32), $cableCount, $proposal, $userId, $id]);
            }
            (new AuditLogger($this->pdo))->log($woId, 'network.route_saved', $userId, Auth::role(), $old === null ? null : ['archived_route' => $old],
                ['route_id' => $id, 'route_key' => $key, 'sha' => $sha, 'from' => $from, 'to' => $to, 'size' => $size, 'voltage' => $voltage, 'cable_count' => $cableCount],
                isset($run['carried_from']) ? 'مسار مغذي اتنقل من النسخة السابقة للمخطط (مش بيدخل المقايسة)' : 'مسار مغذي اتحفظ من مقترح قارئ المخطط (مقترح، مش بيدخل المقايسة)');
            if ($own) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return $this->route($id) ?? [];
    }

    /** Archive a route and its links (never deleted). */
    public function archiveRoute(int $woId, int $routeId, int $version, ?int $userId, string $reason): void
    {
        $reason = trim($reason) === '' ? 'اتشال من الواجهة' : mb_substr(trim($reason), 0, 255);
        $this->pdo->beginTransaction();
        try {
            $route = $this->lockRoute($woId, $routeId, $version);
            $this->pdo->prepare('UPDATE wo_route_links SET archived_at = NOW(), archived_by = ?, archive_reason = ? WHERE route_id = ? AND archived_at IS NULL')
                ->execute([$userId, $reason, $routeId]);
            // P6b review M1: a withdrawn route frees its ports — its connection is archived with it (never revived by a re-save)
            $connections = [];
            if ($this->pdo->query("SHOW TABLES LIKE 'wo_cable_connections'")->fetchColumn() !== false) {
                $st = $this->pdo->prepare('SELECT id, from_port_id, to_port_id FROM wo_cable_connections WHERE route_id = ? AND archived_at IS NULL FOR UPDATE');
                $st->execute([$routeId]);
                $connections = $st->fetchAll(PDO::FETCH_ASSOC);
                $this->pdo->prepare('UPDATE wo_cable_connections SET archived_at = NOW(), archived_by = ?, archive_reason = ? WHERE route_id = ? AND archived_at IS NULL')
                    ->execute([$userId, 'المسار اتشال: ' . $reason, $routeId]);
            }
            $this->pdo->prepare('UPDATE wo_cable_routes SET archived_at = NOW(), archived_by = ?, archive_reason = ?, version = version + 1 WHERE id = ?')
                ->execute([$userId, $reason, $routeId]);
            (new AuditLogger($this->pdo))->log($woId, 'network.route_archived', $userId, Auth::role(),
                ['route_id' => $routeId, 'route_key' => $route['route_key'], 'version' => $version, 'connections' => $connections], null, $reason);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Replace a route's links (HORUS PUT …/route-links): $wanted = source_id => cable count, every one a segment of $segments
     * (the new reader's reading of the route's drawing) on the route's page; the cables of all routes on a segment fit its
     * count. Links taken away or recounted are archived; new ones inserted. Returns the new version.
     *
     * @param array<string, int> $wanted
     * @param array<string, array<string, mixed>> $segments source_id => reading
     */
    public function setLinks(int $woId, int $routeId, int $version, array $wanted, array $segments, string $sha, ?int $userId): int
    {
        $own = $this->begin();
        try {
            $route = $this->lockRoute($woId, $routeId, $version);
            if ($route['document_sha'] !== $sha) {
                throw new RuntimeException('المسار محفوظ على نسخة تانية من المخطط');
            }
            $cap = $route['cable_count'] === null ? null : (int)$route['cable_count'];
            if ($cap === null) {
                throw new RuntimeException('ثبّت عدد كابلات المسار قبل ربط المقاطع');
            }
            foreach ($wanted as $oid => $count) {
                $seg = $segments[(string)$oid] ?? null;
                if ($seg === null || ($seg['kind'] ?? '') !== 'segment' || ($seg['state'] ?? '') === 'excluded') {
                    throw new RuntimeException('اربط مقطع من قراءة المخطط الحالية بس');
                }
                if (FeederLinks::cableCount($seg) === null) {
                    // HORUS SourceRouteLinks: a segment whose cable count is not read is never linked (review M3)
                    throw new RuntimeException('عدد كابلات الحفرية في المقطع ' . (string)($seg['raw_text'] ?? '') . ' مش مقروء، فما ينفعش يتربط');
                }
                if ((int)($seg['page'] ?? 0) !== (int)$route['page']) {
                    throw new RuntimeException('المقطع ' . (string)($seg['raw_text'] ?? '') . ' في صفحة تانية غير صفحة المسار');
                }
                if ($count > $cap) {
                    throw new RuntimeException('عدد الكابلات الموزّعة أكتر من عدد كابلات المسار');
                }
                // the other routes' cables on this segment (same order and drawing)
                $st = $this->pdo->prepare('SELECT l.cable_count FROM wo_route_links l JOIN wo_cable_routes r ON r.id = l.route_id
                    WHERE l.archived_at IS NULL AND r.archived_at IS NULL AND r.work_order_id = ? AND r.document_sha = ? AND l.observation_id = ? AND l.route_id <> ? FOR UPDATE');
                $st->execute([$woId, $sha, (string)$oid, $routeId]);
                $why = FeederLinks::fitsSegment($seg, array_merge([$count], array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))));
                if ($why !== null) {
                    throw new RuntimeException($why);
                }
            }
            $st = $this->pdo->prepare('SELECT id, observation_id, cable_count FROM wo_route_links WHERE route_id = ? AND archived_at IS NULL');
            $st->execute([$routeId]);
            $before = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
                $before[(string)$l['observation_id']] = ['id' => (int)$l['id'], 'count' => (int)$l['cable_count']];
            }
            $archive = $this->pdo->prepare('UPDATE wo_route_links SET archived_at = NOW(), archived_by = ?, archive_reason = ? WHERE id = ?');
            $insert = $this->pdo->prepare('INSERT INTO wo_route_links (route_id, observation_id, segment_text, cable_count, confirmed_by, confirmed_at) VALUES (?, ?, ?, ?, ?, NOW())');
            foreach ($before as $oid => $l) {
                if (!array_key_exists($oid, $wanted) || $wanted[$oid] !== $l['count']) {
                    $archive->execute([$userId, array_key_exists($oid, $wanted) ? 'عدد الكابلات اتغير' : 'الربط اتشال', $l['id']]);
                }
            }
            foreach ($wanted as $oid => $count) {
                if (!isset($before[$oid]) || $before[$oid]['count'] !== $count) {
                    $insert->execute([$routeId, (string)$oid, mb_substr((string)($segments[$oid]['raw_text'] ?? ''), 0, 191), $count, $userId]);
                }
            }
            $this->pdo->prepare('UPDATE wo_cable_routes SET version = version + 1 WHERE id = ?')->execute([$routeId]);
            (new AuditLogger($this->pdo))->log($woId, 'network.route_links', $userId, Auth::role(),
                ['route_id' => $routeId, 'version' => $version, 'links' => array_map(static fn(array $l): int => $l['count'], $before)],
                ['route_id' => $routeId, 'version' => $version + 1, 'links' => $wanted], 'ربط مقاطع المخطط بمسار مغذي (مقترح، مش بيدخل المقايسة)');
            if ($own) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return $version + 1;
    }

    /** Open a transaction unless the caller already has one (FeederCarryOver::apply carries many routes in one). */
    private function begin(): bool
    {
        if ($this->pdo->inTransaction()) {
            return false;
        }
        $this->pdo->beginTransaction();
        return true;
    }

    /** @return array<string, mixed>|null */
    public function route(int $routeId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM wo_cable_routes WHERE id = ?');
        $st->execute([$routeId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    }

    /** @return array<string, mixed> the route, locked, when it is the order's, active and at that version */
    private function lockRoute(int $woId, int $routeId, int $version): array
    {
        $st = $this->pdo->prepare('SELECT * FROM wo_cable_routes WHERE id = ? AND work_order_id = ? AND archived_at IS NULL FOR UPDATE');
        $st->execute([$routeId, $woId]);
        $route = $st->fetch(PDO::FETCH_ASSOC);
        if ($route === false) {
            throw new RuntimeException('المسار مش موجود على الأمر ده');
        }
        if ((int)$route['version'] !== $version) {
            throw new NetworkConflict('المسار اتغير من شخص تاني؛ حدّث الصفحة');
        }
        return $route;
    }
}
