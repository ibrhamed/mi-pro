<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * Append-only immutable audit trail (Principle 10).
 * Records before/after snapshots, actor, role, reason, and engine version.
 */
final class AuditLogger
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function log(
        ?int $workOrderId,
        string $eventType,
        ?int $actorId,
        string $actorRole,
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null
    ): void {
        $stmt = $this->pdo->prepare("
            INSERT INTO audit_events (
                work_order_id, event_type, actor_id, actor_role,
                before_json, after_json, reason, engine_version
            ) VALUES (
                :wo_id, :etype, :actor_id, :actor_role,
                :before_json, :after_json, :reason, :eng_ver
            )
        ");
        $stmt->execute([
            ':wo_id'       => $workOrderId,
            ':etype'       => Helpers::strSub($eventType, 0, 60),
            ':actor_id'    => $actorId,
            ':actor_role'  => Helpers::strSub($actorRole, 0, 30),
            ':before_json' => $before !== null ? json_encode($before, JSON_UNESCAPED_UNICODE) : null,
            ':after_json'  => $after !== null ? json_encode($after, JSON_UNESCAPED_UNICODE) : null,
            ':reason'      => $reason !== null && trim($reason) !== '' ? Helpers::strSub(trim($reason), 0, 1000) : null,
            ':eng_ver'     => CalculationEngine::ENGINE_VERSION,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listByOrder(int $workOrderId, int $limit = 60): array
    {
        $limit = max(10, min(200, $limit));
        $stmt = $this->pdo->prepare("
            SELECT e.*, u.name AS actor_name, u.username AS actor_username
            FROM audit_events e
            LEFT JOIN users u ON u.id = e.actor_id
            WHERE e.work_order_id = :wo_id
            ORDER BY e.id DESC
            LIMIT {$limit}
        ");
        $stmt->execute([':wo_id' => $workOrderId]);
        return $stmt->fetchAll();
    }
}
