<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use RuntimeException;

/**
 * HORUS port P6b (docs/horus_asbuilt_port_spec_2026-12-09.md §2.4, §4 P6): the equipment device and port model of one order's
 * drawing, translated from HORUS app/Services/EquipmentTopology.php (B055–B057) onto migration 040 (wo_network_nodes,
 * wo_network_ports, wo_cable_connections). A device is an RMU, transformer, feeder pillar or substation with typed ports
 * (feeder in / out); each saved feeder route (wo_cable_routes, P6a) is connected from a port of one device to a port of another.
 *
 * Nothing is guessed: a named end of a saved route that also appears in the drawing's readings is offered as a proposal (its
 * kind suggested from the name); ports are never proposed (the number of ways is not read from the drawing); only what a person
 * saves counts. The port findings appear once at least one device exists; the confirmed terminations (one per connected port)
 * are shown beside the takeoff for comparison only. Unlike HORUS nothing is deleted: a removed port, device or connection is
 * archived (archived_at / archived_by / archive_reason). Every change is audited (audit_events network.*). Nothing reaches the BOQ.
 */
final class EquipmentTopology
{
    public const KINDS = ['rmu' => 'وحدة حلقية RMU', 'transformer' => 'محول', 'feeder_pillar' => 'كابينة / لوحة تغذية', 'substation' => 'محطة', 'other' => 'معدة تانية'];

    public const PORT_TYPES = ['in' => 'تغذية داخلة', 'out' => 'تغذية خارجة'];

    public const NOTE = 'المعدات والمنافذ والتوصيلات بتتسجل بتأكيد المستخدم بس. المقترحات من أطراف المسارات المحفوظة اللي موجودة في قراءات المخطط، والمنافذ ما بتتقترحش. عرض ومراجعة بس، ومش بيدخل المقايسة.';

    /** EquipmentTopology kind => the UDS equipment kind (a package / unit substation reads as a pillar in UDS; «other» has none). */
    private const UDS_KIND = ['rmu' => 'rmu', 'transformer' => 'transformer', 'feeder_pillar' => 'pillar', 'substation' => 'pillar'];

    private const UDS_LABEL = ['rmu' => 'RMU', 'transformer' => 'محول', 'pillar' => 'كشك / بلر'];

    private ?bool $hasTables = null;

    public function __construct(private PDO $pdo)
    {
    }

    /** The same normalisation as HORUS: upper case without spaces. */
    public static function key(string $text): string
    {
        return mb_strtoupper((string)preg_replace('/\s+/u', '', $text));
    }

    public static function suggestKind(string $name): string
    {
        $key = self::key($name);
        return match (true) {
            (bool)preg_match('/^RMU/u', $key) => 'rmu',
            (bool)preg_match('/^(PMT|TR|محول)/u', $key) => 'transformer',
            (bool)preg_match('/^(S\/|SS|SUB|محطة)/u', $key) => 'substation',
            (bool)preg_match('/^(FP|PANEL|CAB|MDB|لوحة|عمود)/u', $key) => 'feeder_pillar',
            default => 'other',
        };
    }

    /**
     * The drawing's non-excluded readings (the new reader's observations), normalised like device names.
     *
     * @param list<array<string, mixed>> $observations
     * @return list<string>
     */
    public static function readings(array $observations): array
    {
        $out = [];
        foreach ($observations as $o) {
            if (is_array($o) && ($o['state'] ?? '') !== 'excluded' && trim((string)($o['raw_text'] ?? '')) !== '') {
                $out[] = self::key((string)$o['raw_text']);
            }
        }
        return $out;
    }

    /**
     * Named route ends found in the readings that are not devices yet: the only proposals, with a kind suggested from the name.
     *
     * @param list<array<string, mixed>> $routes saved routes (id, from_equipment, to_equipment)
     * @param list<array<string, mixed>> $devices
     * @param list<string> $readings
     * @return list<array<string, mixed>>
     */
    public static function proposals(array $routes, array $devices, array $readings): array
    {
        $known = array_flip(array_map(static fn(array $d): string => self::key((string)$d['name']), $devices));
        $ends = [];
        foreach ($routes as $route) {
            foreach (['from_equipment', 'to_equipment'] as $field) {
                $name = trim((string)($route[$field] ?? ''));
                if ($name === '' || $name === HorusReviewImporter::NO_EQUIPMENT || preg_match('/\[[0-9a-f]{6}\]|\s[0-9a-f]{6}$|^(طرف|نقطة)/u', $name)
                    || isset($known[self::key($name)])) {
                    continue;
                }
                $ends[self::key($name)] ??= ['name' => $name, 'routes' => []];
                $ends[self::key($name)]['routes'][] = (int)$route['id'];
            }
        }
        $out = [];
        foreach ($ends as $k => $end) {
            if (array_filter($readings, static fn(string $t): bool => str_contains($t, $k)) === []) {
                continue;
            }
            $out[] = $end + ['route_count' => count($end['routes']), 'suggested_kind' => self::suggestKind($end['name']),
                'basis' => 'route_end_in_drawing_readings', 'confirmed' => false];
        }
        return $out;
    }

    /** Migration 040's device tables present (the page must not fail without them). */
    public function tableExists(): bool
    {
        if ($this->hasTables === null) {
            try {
                $this->hasTables = $this->pdo->query("SHOW TABLES LIKE 'wo_cable_connections'")->fetchColumn() !== false
                    && $this->pdo->query("SHOW TABLES LIKE 'wo_network_ports'")->fetchColumn() !== false;
            } catch (\Throwable) {
                $this->hasTables = false;
            }
        }
        return $this->hasTables;
    }

    /**
     * Devices of the drawing with their active ports and the route each port carries.
     *
     * @return list<array<string, mixed>>
     */
    public function devices(int $woId, string $sha, ?array $connections = null): array
    {
        $st = $this->pdo->prepare('SELECT * FROM wo_network_nodes WHERE work_order_id = ? AND document_sha = ? AND archived_at IS NULL ORDER BY name, id');
        $st->execute([$woId, $sha]);
        $devices = $st->fetchAll(PDO::FETCH_ASSOC);
        if ($devices === []) {
            return [];
        }
        $ids = array_map(static fn(array $d): int => (int)$d['id'], $devices);
        $st = $this->pdo->prepare('SELECT * FROM wo_network_ports WHERE archived_at IS NULL AND node_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY code');
        $st->execute($ids);
        $ports = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $ports[(int)$p['node_id']][] = $p;
        }
        $routeOf = [];
        foreach ($connections ?? $this->connections($woId, $sha) as $c) {
            $routeOf[$c['from']['port_id']] = $c['route_id'];
            $routeOf[$c['to']['port_id']] = $c['route_id'];
        }
        return array_map(static fn(array $d): array => ['id' => (int)$d['id'], 'name' => (string)$d['name'], 'kind' => (string)$d['kind'],
            'kind_label' => self::KINDS[$d['kind']] ?? (string)$d['kind'], 'basis' => (string)$d['basis'], 'version' => (int)$d['version'],
            'confirmed_at' => (string)($d['confirmed_at'] ?? ''),
            'ports' => array_map(static fn(array $p): array => ['id' => (int)$p['id'], 'code' => (string)$p['code'], 'type' => (string)$p['type'],
                'label' => (string)$p['label'], 'route_id' => $routeOf[(int)$p['id']] ?? null], $ports[(int)$d['id']] ?? [])], $devices);
    }

    /**
     * The active connections of the drawing's active routes, each end with its port and device.
     *
     * @return list<array{id: int, route_id: int, from: array<string, mixed>, to: array<string, mixed>}>
     */
    public function connections(int $woId, string $sha): array
    {
        $st = $this->pdo->prepare('SELECT c.id, c.route_id,
                pf.id f_id, pf.code f_code, pf.type f_type, df.name f_dev, df.kind f_kind,
                pt.id t_id, pt.code t_code, pt.type t_type, dt.name t_dev, dt.kind t_kind
            FROM wo_cable_connections c
            JOIN wo_cable_routes r ON r.id = c.route_id
            JOIN wo_network_ports pf ON pf.id = c.from_port_id JOIN wo_network_nodes df ON df.id = pf.node_id
            JOIN wo_network_ports pt ON pt.id = c.to_port_id JOIN wo_network_nodes dt ON dt.id = pt.node_id
            WHERE c.archived_at IS NULL AND r.archived_at IS NULL AND pf.archived_at IS NULL AND pt.archived_at IS NULL AND df.archived_at IS NULL AND dt.archived_at IS NULL
                AND r.work_order_id = ? AND r.document_sha = ? ORDER BY c.route_id');
        $st->execute([$woId, $sha]);
        $end = static fn(array $r, string $p): array => ['port_id' => (int)$r[$p . '_id'], 'port' => (string)$r[$p . '_code'], 'type' => (string)$r[$p . '_type'],
            'device' => (string)$r[$p . '_dev'], 'kind' => (string)$r[$p . '_kind']];
        return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'route_id' => (int)$r['route_id'], 'from' => $end($r, 'f'), 'to' => $end($r, 't')],
            $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Everything the order page shows: devices, connections, proposals, the port findings and the confirmed terminations.
     *
     * @param list<array<string, mixed>> $routes the drawing's active saved routes (NetworkRepository::routes)
     * @param list<string> $readings self::readings() of the drawing
     * @return array<string, mixed>
     */
    public function model(int $woId, string $sha, array $routes, array $readings): array
    {
        $connections = $this->connections($woId, $sha);
        $devices = $this->devices($woId, $sha, $connections);
        return ['devices' => $devices, 'connections' => $connections, 'proposals' => self::proposals($routes, $devices, $readings),
            'findings' => self::auditFindings($routes, $devices, $connections), 'terminations' => self::terminations($routes, $connections),
            'kinds' => self::KINDS, 'port_types' => self::PORT_TYPES, 'note' => self::NOTE];
    }

    /**
     * Save (confirm) one device and replace its port list. A port that carries a cable cannot be removed or retyped; a port taken
     * away is archived. One device per name on the drawing; a stale version is refused.
     *
     * @param array{id?: int|null, version?: int|null, name: string, kind: string, ports: list<array{code: string, type: string, label?: string|null}>} $input
     * @param list<string> $readings
     * @return int the device id
     */
    public function saveDevice(int $woId, string $sha, array $input, array $readings, ?int $userId): int
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $sha)) {
            throw new RuntimeException('اقرا المخطط الأول');
        }
        $kind = (string)($input['kind'] ?? '');
        if (!isset(self::KINDS[$kind])) {
            throw new RuntimeException('نوع المعدة مش معروف');
        }
        $name = trim((string)($input['name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException('اسم المعدة مطلوب');
        }
        if (mb_strlen($name) > 191) {
            throw new RuntimeException('اسم المعدة أطول من 191 حرف');
        }
        $ports = [];
        foreach ((array)($input['ports'] ?? []) as $port) {
            $code = mb_strtoupper(trim((string)($port['code'] ?? '')));
            if ($code === '' && trim((string)($port['type'] ?? '')) === '') {
                continue;   // an empty row of the form
            }
            if ($code === '' || mb_strlen($code) > 32 || isset($ports[$code])) {
                throw new RuntimeException('رمز المنفذ فاضي أو متكرر: ' . $code);
            }
            if (!isset(self::PORT_TYPES[(string)($port['type'] ?? '')])) {
                throw new RuntimeException('نوع المنفذ مش معروف: ' . $code);
            }
            $ports[$code] = ['code' => $code, 'type' => (string)$port['type'], 'label' => array_key_exists('label', $port) ? mb_substr(trim((string)$port['label']), 0, 191) : null];
        }
        if ($ports === []) {
            throw new RuntimeException('ضيف منفذ واحد على الأقل');
        }
        if (count($ports) > 24) {
            throw new RuntimeException('أقصى عدد منافذ للمعدة 24');
        }
        $key = self::key($name);
        $basis = array_filter($readings, static fn(string $t): bool => str_contains($t, $key)) !== [] ? 'reading_confirmed' : 'user_entered';
        $id = (int)($input['id'] ?? 0);
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT id FROM wo_network_nodes WHERE work_order_id = ? AND document_sha = ? AND name_key = ? AND archived_at IS NULL AND id <> ? FOR UPDATE');
            $st->execute([$woId, $sha, $key, $id]);
            if ($st->fetchColumn() !== false) {
                throw new NetworkConflict('فيه معدة بنفس الاسم على المخطط ده');
            }
            $before = null;
            if ($id > 0) {
                $st = $this->pdo->prepare('SELECT * FROM wo_network_nodes WHERE id = ? AND work_order_id = ? AND document_sha = ? AND archived_at IS NULL FOR UPDATE');
                $st->execute([$id, $woId, $sha]);
                $before = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($before === null) {
                    throw new RuntimeException('المعدة مش موجودة على المخطط ده');
                }
                if ((int)$before['version'] !== (int)($input['version'] ?? 0)) {
                    throw new NetworkConflict('المعدة اتغيرت من شخص تاني؛ حدّث الصفحة');
                }
                $this->pdo->prepare('UPDATE wo_network_nodes SET name = ?, name_key = ?, kind = ?, basis = ?, version = version + 1, confirmed_by = ?, confirmed_at = NOW() WHERE id = ?')
                    ->execute([$name, $key, $kind, $basis, $userId, $id]);
            } else {
                $this->pdo->prepare('INSERT INTO wo_network_nodes (work_order_id, document_sha, name, name_key, kind, basis, version, confirmed_by, confirmed_at)
                    VALUES (?, ?, ?, ?, ?, ?, 1, ?, NOW())')->execute([$woId, $sha, $name, $key, $kind, $basis, $userId]);
                $id = (int)$this->pdo->lastInsertId();
            }
            $st = $this->pdo->prepare('SELECT * FROM wo_network_ports WHERE node_id = ? AND archived_at IS NULL FOR UPDATE');
            $st->execute([$id]);
            $existing = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $existing[(string)$p['code']] = $p;
            }
            $used = $this->usedPorts(array_map(static fn(array $p): int => (int)$p['id'], array_values($existing)));
            foreach ($existing as $code => $p) {
                if (in_array((int)$p['id'], $used, true) && (!isset($ports[$code]) || $ports[$code]['type'] !== $p['type'])) {
                    throw new NetworkConflict('المنفذ ' . $code . ' عليه كابل؛ افصل التوصيل قبل ما تشيله أو تغيّر نوعه');
                }
                if (isset($ports[$code])) {
                    $this->pdo->prepare('UPDATE wo_network_ports SET type = ?, label = ? WHERE id = ?')
                        ->execute([$ports[$code]['type'], $ports[$code]['label'] ?? (string)$p['label'], (int)$p['id']]);
                } else {
                    $this->pdo->prepare('UPDATE wo_network_ports SET archived_at = NOW(), archived_by = ?, archive_reason = ? WHERE id = ?')
                        ->execute([$userId, 'المنفذ اتشال من المعدة', (int)$p['id']]);
                }
            }
            $insert = $this->pdo->prepare('INSERT INTO wo_network_ports (node_id, code, type, label, confirmed_by, confirmed_at) VALUES (?, ?, ?, ?, ?, NOW())');
            foreach (array_diff_key($ports, $existing) as $p) {
                $insert->execute([$id, $p['code'], $p['type'], $p['label'] ?? '', $userId]);
            }
            (new AuditLogger($this->pdo))->log($woId, 'network.device_saved', $userId, Auth::role(),
                $before === null ? null : ['device' => $before, 'ports' => array_keys($existing)],
                ['device' => $id, 'name' => $name, 'kind' => $kind, 'basis' => $basis, 'ports' => array_keys($ports)],
                'معدة اتأكدت على مخطط الأمر (عرض ومراجعة، مش بيدخل المقايسة)');
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $id;
    }

    /** Withdraw a device and its ports (archived, never deleted); refused while a port carries a cable. */
    public function archiveDevice(int $woId, string $sha, int $id, int $version, ?int $userId, string $reason): void
    {
        $reason = trim($reason) === '' ? 'اتشالت من الواجهة' : mb_substr(trim($reason), 0, 255);
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT * FROM wo_network_nodes WHERE id = ? AND work_order_id = ? AND document_sha = ? AND archived_at IS NULL FOR UPDATE');
            $st->execute([$id, $woId, $sha]);
            $device = $st->fetch(PDO::FETCH_ASSOC);
            if ($device === false) {
                throw new RuntimeException('المعدة مش موجودة على المخطط ده');
            }
            if ((int)$device['version'] !== $version) {
                throw new NetworkConflict('المعدة اتغيرت من شخص تاني؛ حدّث الصفحة');
            }
            $st = $this->pdo->prepare('SELECT id FROM wo_network_ports WHERE node_id = ? AND archived_at IS NULL FOR UPDATE');
            $st->execute([$id]);
            $portIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            if ($this->usedPorts($portIds) !== []) {
                throw new NetworkConflict('منافذ المعدة عليها كابلات؛ افصلها الأول');
            }
            $this->pdo->prepare('UPDATE wo_network_ports SET archived_at = NOW(), archived_by = ?, archive_reason = ? WHERE node_id = ? AND archived_at IS NULL')
                ->execute([$userId, $reason, $id]);
            $this->pdo->prepare('UPDATE wo_network_nodes SET archived_at = NOW(), archived_by = ?, archive_reason = ?, version = version + 1 WHERE id = ?')
                ->execute([$userId, $reason, $id]);
            (new AuditLogger($this->pdo))->log($woId, 'network.device_archived', $userId, Auth::role(), ['device' => $device, 'ports' => $portIds], null, $reason);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Connect one saved route of the drawing from a port of one device to a free port of another. */
    public function connect(int $woId, string $sha, int $routeId, int $fromPort, int $toPort, ?int $userId): int
    {
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT id FROM wo_cable_routes WHERE id = ? AND work_order_id = ? AND document_sha = ? AND archived_at IS NULL FOR UPDATE');
            $st->execute([$routeId, $woId, $sha]);
            if ($st->fetchColumn() === false) {
                throw new RuntimeException('المسار مش موجود على المخطط ده');
            }
            $st = $this->pdo->prepare('SELECT p.id, p.node_id FROM wo_network_ports p JOIN wo_network_nodes d ON d.id = p.node_id
                WHERE p.id IN (?, ?) AND p.archived_at IS NULL AND d.archived_at IS NULL AND d.work_order_id = ? AND d.document_sha = ? FOR UPDATE');
            $st->execute([$fromPort, $toPort, $woId, $sha]);
            $ports = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $ports[(int)$p['id']] = (int)$p['node_id'];
            }
            if (!isset($ports[$fromPort], $ports[$toPort])) {
                throw new RuntimeException('المنفذ مش لمعدة على المخطط ده');
            }
            if ($ports[$fromPort] === $ports[$toPort]) {
                throw new RuntimeException('طرفين الكابل على نفس المعدة');
            }
            $st = $this->pdo->prepare('SELECT id FROM wo_cable_connections WHERE route_id = ? AND archived_at IS NULL FOR UPDATE');
            $st->execute([$routeId]);
            if ($st->fetchColumn() !== false) {
                throw new NetworkConflict('المسار موصّل خلاص؛ افصله الأول علشان تغيّر منافذه');
            }
            if ($this->usedPorts([$fromPort, $toPort]) !== []) {
                throw new NetworkConflict('واحد من المنفذين عليه كابل تاني');
            }
            $this->pdo->prepare('INSERT INTO wo_cable_connections (route_id, from_port_id, to_port_id, confirmed_by, confirmed_at) VALUES (?, ?, ?, ?, NOW())')
                ->execute([$routeId, $fromPort, $toPort, $userId]);
            $id = (int)$this->pdo->lastInsertId();
            (new AuditLogger($this->pdo))->log($woId, 'network.connection_saved', $userId, Auth::role(), null,
                ['connection' => $id, 'route_id' => $routeId, 'from_port' => $fromPort, 'to_port' => $toPort], 'توصيل مسار بمنافذ المعدات (عرض ومراجعة، مش بيدخل المقايسة)');
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $id;
    }

    /** Disconnect a route (the connection archived, never deleted). */
    public function disconnect(int $woId, string $sha, int $connectionId, ?int $userId): void
    {
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT c.* FROM wo_cable_connections c JOIN wo_cable_routes r ON r.id = c.route_id
                WHERE c.id = ? AND r.work_order_id = ? AND r.document_sha = ? AND c.archived_at IS NULL FOR UPDATE');
            $st->execute([$connectionId, $woId, $sha]);
            $c = $st->fetch(PDO::FETCH_ASSOC);
            if ($c === false) {
                throw new RuntimeException('التوصيل مش موجود');
            }
            $this->pdo->prepare('UPDATE wo_cable_connections SET archived_at = NOW(), archived_by = ?, archive_reason = ? WHERE id = ?')
                ->execute([$userId, 'التوصيل اتفصل من الواجهة', $connectionId]);
            (new AuditLogger($this->pdo))->log($woId, 'network.connection_archived', $userId, Auth::role(), $c, null, 'التوصيل اتفصل (اتأرشف، ومش اتمسح)');
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * The port findings (HORUS auditFindings): a saved route not on ports, a cable joining two ports of the same feed direction, a
     * route whose read ends differ from the devices it is connected to, a device with no cable. Empty while no device is confirmed,
     * so an order that does not use the model gets no new findings.
     *
     * @param list<array<string, mixed>> $routes
     * @param list<array<string, mixed>> $devices
     * @param list<array<string, mixed>> $connections
     * @return list<array{key: string, kind: string, title: string, detail: string, route_id: ?int}>
     */
    public static function auditFindings(array $routes, array $devices, array $connections): array
    {
        if ($devices === []) {
            return [];
        }
        $byRoute = [];
        foreach ($connections as $c) {
            $byRoute[(int)$c['route_id']] = $c;
        }
        $findings = [];
        foreach ($routes as $route) {
            $rid = (int)$route['id'];
            $name = FeederLinks::name($route);
            $c = $byRoute[$rid] ?? null;
            if ($c === null) {
                $findings[] = ['key' => 'port:unconnected:' . $rid, 'kind' => 'route_not_on_ports', 'title' => 'مسار مش موصّل بمنافذ المعدات',
                    'detail' => 'المسار ' . $name . ' ما اتحددلوش منفذين.', 'route_id' => $rid];
                continue;
            }
            if ($c['from']['type'] === $c['to']['type']) {
                $findings[] = ['key' => 'port:direction:' . $rid, 'kind' => 'feed_direction', 'title' => 'اتجاه التغذية متعارض على كابل',
                    'detail' => 'الكابل بيوصل منفذين من نفس النوع (' . self::PORT_TYPES[$c['from']['type']] . '): ' . $c['from']['device'] . '/' . $c['from']['port']
                        . ' و' . $c['to']['device'] . '/' . $c['to']['port'] . '.', 'route_id' => $rid];
            }
            $read = [self::key((string)($route['from_equipment'] ?? '')), self::key((string)($route['to_equipment'] ?? ''))];
            $confirmed = [self::key($c['from']['device']), self::key($c['to']['device'])];
            sort($read);
            sort($confirmed);
            if ($read !== $confirmed) {
                $findings[] = ['key' => 'port:mismatch:' . $rid, 'kind' => 'end_device_mismatch', 'title' => 'طرفين المسار مختلفين عن المعدات الموصّلة',
                    'detail' => 'المسار متقري بين «' . ((string)($route['from_equipment'] ?? '') ?: '—') . '» و«' . ((string)($route['to_equipment'] ?? '') ?: '—')
                        . '»، لكنه موصّل بين «' . $c['from']['device'] . '» و«' . $c['to']['device'] . '».', 'route_id' => $rid];
            }
        }
        foreach ($devices as $d) {
            if (array_filter((array)$d['ports'], static fn(array $p): bool => $p['route_id'] !== null) === []) {
                $findings[] = ['key' => 'port:isolated:' . $d['id'], 'kind' => 'device_isolated', 'title' => 'معدة مفيش عليها أي كابل',
                    'detail' => '«' . $d['name'] . '» (' . (self::KINDS[$d['kind']] ?? $d['kind']) . ') مفيش كابل واصل ليها على المخطط ده.', 'route_id' => null];
            }
        }
        return $findings;
    }

    /**
     * The confirmed terminations: one per connected port, with the cable's voltage and size from its route (display beside the
     * takeoff, never written to it).
     *
     * @return array{rows: list<array<string, mixed>>, summary: list<array{kind: string, voltage: mixed, size: mixed, count: int}>}
     */
    public static function terminations(array $routes, array $connections): array
    {
        $byId = [];
        foreach ($routes as $r) {
            $byId[(int)$r['id']] = $r;
        }
        $rows = [];
        foreach ($connections as $c) {
            $route = $byId[(int)$c['route_id']] ?? [];
            foreach (['from', 'to'] as $end) {
                $rows[] = ['route_id' => (int)$c['route_id'], 'device' => $c[$end]['device'], 'kind' => $c[$end]['kind'], 'port' => $c[$end]['port'],
                    'port_type' => $c[$end]['type'], 'voltage' => $route['voltage'] ?? null, 'size' => $route['size'] ?? null];
            }
        }
        $summary = [];
        foreach ($rows as $row) {
            $g = json_encode([$row['kind'], $row['voltage'], $row['size']], JSON_UNESCAPED_UNICODE);
            $summary[$g] ??= ['kind' => $row['kind'], 'voltage' => $row['voltage'], 'size' => $row['size'], 'count' => 0];
            $summary[$g]['count']++;
        }
        return ['rows' => $rows, 'summary' => array_values($summary)];
    }

    /**
     * Physical identity across two sources, read only (HORUS udsMatch, GAPS 1.12): per equipment kind, the devices confirmed on the
     * drawing against the equipment UDS shows issued on the order (status «new»). A kind on one side only, or with different
     * counts, is flagged; nothing is merged or changed. UDS items in conflict are listed apart and never counted.
     *
     * @param list<array<string, mixed>> $devices
     * @param list<array{code: string, description: string, kind: string, issued: string|int|float, status: string}> $udsEquipment
     * @return array{kinds: list<array<string, mixed>>, conflicts: list<string>, mismatches: int, note: string}
     */
    public static function udsMatch(array $devices, array $udsEquipment): array
    {
        $kinds = [];
        foreach (array_unique(array_values(self::UDS_KIND)) as $k) {
            $kinds[$k] = ['kind' => $k, 'label' => self::UDS_LABEL[$k], 'drawing' => [], 'uds_issued' => '0', 'uds_items' => []];
        }
        foreach ($devices as $d) {
            if (isset(self::UDS_KIND[$d['kind']])) {
                $kinds[self::UDS_KIND[$d['kind']]]['drawing'][] = $d['name'];
            }
        }
        $conflicts = [];
        foreach ($udsEquipment as $item) {
            if (!isset($kinds[$item['kind'] ?? ''])) {
                continue;
            }
            if (($item['status'] ?? '') === 'conflict') {
                $conflicts[] = $item['code'] . ' ' . $item['description'];
                continue;
            }
            if (($item['status'] ?? '') !== 'new') {
                continue;
            }
            $issued = trim((string)($item['issued'] ?? ''));
            if (!preg_match('/^[0-9]+(\.[0-9]+)?$/', $issued)) {
                $conflicts[] = $item['code'] . ' ' . $item['description'] . ' (كمية مش مقروءة: ' . $issued . ')';
                continue;
            }
            $sum = number_format((float)$kinds[$item['kind']]['uds_issued'] + round((float)$issued, 3), 3, '.', '');
            $kinds[$item['kind']]['uds_issued'] = rtrim(rtrim($sum, '0'), '.') ?: '0';
            $kinds[$item['kind']]['uds_items'][] = $item['code'] . ' ' . $item['description'];
        }
        $rows = [];
        foreach ($kinds as $row) {
            $drawn = count($row['drawing']);
            if ($drawn === 0 && $row['uds_issued'] === '0') {
                continue;
            }
            $row['status'] = match (true) {
                $drawn === 0 => 'uds_only',
                $row['uds_issued'] === '0' => 'drawing_only',
                abs((float)$row['uds_issued'] - $drawn) < 0.0005 => 'match',
                default => 'count_differs',
            };
            $rows[] = $row;
        }
        return ['kinds' => $rows, 'conflicts' => $conflicts, 'mismatches' => count(array_filter($rows, static fn(array $r): bool => $r['status'] !== 'match')),
            'note' => 'مقارنة للعرض بس بين المعدات المؤكدة على المخطط والمعدات المصروفة على الأمر في UDS، لكل نوع. الفرق تنبيه للمراجع، ومفيش دمج ولا تعديل. وقراءات UDS المتعارضة ما بتتحسبش.'];
    }

    /** @return list<int> which of these ports already carry a cable (an active connection of an active route) */
    private function usedPorts(array $portIds): array
    {
        $portIds = array_values(array_filter(array_map('intval', $portIds)));
        if ($portIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($portIds), '?'));
        $st = $this->pdo->prepare("SELECT c.from_port_id, c.to_port_id FROM wo_cable_connections c JOIN wo_cable_routes r ON r.id = c.route_id
            WHERE c.archived_at IS NULL AND r.archived_at IS NULL AND (c.from_port_id IN ($in) OR c.to_port_id IN ($in))");
        $st->execute(array_merge($portIds, $portIds));
        $used = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $used[] = (int)$r['from_port_id'];
            $used[] = (int)$r['to_port_id'];
        }
        return array_values(array_intersect($portIds, $used));
    }
}
