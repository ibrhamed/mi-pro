<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * Continuous Learning Engine (Stage 8 — Spec §7 & AC-07).
 *  1. Seeds & maintains per-WO-type item frequency, average qty, and consultant ratio in `type_stats`.
 *  2. Updates `type_stats` automatically on every approved work order.
 *  3. Tracks suggestion rejections with reason: 3 consecutive rejections with the same reason
 *     automatically downgrade that suggestion from Class B -> Class C (`downgraded_to_c = 1`)
 *     and log a governance notification for `rule_owner` in `audit_events` (AC-07).
 *  4. Tracks repeated same-direction quantity edits -> flags `needs_formula_review = 1`
 *     for `rule_owner` (NEVER auto-edits any formula!).
 *  5. Strictly forbidden: NEVER auto-upgrades any suggestion to Class A and NEVER modifies V or G rules.
 */
final class LearningService
{
    public const DOWNGRADE_THRESHOLD = 3;
    public const SMALL_SAMPLE_LIMIT  = 5;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?AuditLogger $auditLogger = null
    ) {
    }

    public function ensureSeeded(): void
    {
        $cnt = (int)$this->pdo->query('SELECT COUNT(*) FROM type_stats')->fetchColumn();
        if ($cnt > 0) {
            return;
        }
        $this->seedFromHistoricalArchive();
    }

    /**
     * Seeds `type_stats` from storage/historical_wo_rules.json (60 real executed SEC certificates).
     */
    public function seedFromHistoricalArchive(?string $jsonPath = null): int
    {
        $path = $jsonPath ?? (dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'historical_wo_rules.json');
        if (!is_file($path)) {
            return 0;
        }
        $data = json_decode((string)file_get_contents($path), true);
        if (!is_array($data)) {
            return 0;
        }

        $ins = $this->pdo->prepare("
            INSERT IGNORE INTO type_stats (
                wo_type, item_code, sample_orders, occurrences, frequency_pct, avg_qty
            ) VALUES (
                :wt, :code, :samples, :occ, :pct, 1.000
            )
        ");
        $inserted = 0;
        foreach ($data as $woType => $info) {
            if (!is_array($info)) {
                continue;
            }
            $wt = trim((string)$woType);
            $samples = (int)($info['sample_orders'] ?? 0);
            foreach ((array)($info['recommended_items'] ?? []) as $it) {
                $code = strtoupper(trim((string)($it['item_code'] ?? '')));
                if ($wt === '' || $code === '') {
                    continue;
                }
                $ins->execute([
                    ':wt'      => $wt,
                    ':code'    => $code,
                    ':samples' => max(1, (int)($it['sample_orders'] ?? $samples)),
                    ':occ'     => max(1, (int)($it['occurrences'] ?? 1)),
                    ':pct'     => round((float)($it['frequency_pct'] ?? 0), 2),
                ]);
                if ($ins->rowCount() > 0) {
                    $inserted++;
                }
            }
        }
        return $inserted;
    }

    /**
     * Called when an order transitions to 'approved': updates type_stats for its wo_type
     * (sample_orders, occurrences, frequency_pct, avg_qty, consultant_ratio_avg).
     */
    public function onOrderApproved(int $workOrderId): void
    {
        $this->ensureSeeded();
        $woStmt = $this->pdo->prepare('SELECT wo_type, contractor_total, consultant_total FROM work_orders WHERE id = :id LIMIT 1');
        $woStmt->execute([':id' => $workOrderId]);
        $wo = $woStmt->fetch();
        if (!is_array($wo)) {
            return;
        }
        $woType = trim((string)($wo['wo_type'] ?? ''));
        if ($woType === '' || $woType === 'غير محدد') {
            return;
        }

        $cTot = (float)($wo['contractor_total'] ?? 0);
        $sTot = (float)($wo['consultant_total'] ?? 0);
        $cRatio = ($cTot > 0 && $sTot > 0) ? round($sTot / $cTot, 4) : null;

        // review M-B: a line out of the totals (decision D4) teaches nothing
        $boqStmt = $this->pdo->prepare('SELECT item_code, SUM(quantity) AS qty FROM wo_boq_items WHERE work_order_id = :id'
            . ((new BoqRepository($this->pdo))->hasExcludedColumn() ? ' AND ' . CalculationEngine::countedSql() : '') . ' GROUP BY item_code');
        $boqStmt->execute([':id' => $workOrderId]);
        $items = $boqStmt->fetchAll();
        if ($items === []) {
            return;
        }

        // Increment sample_orders for existing rows of this wo_type and recompute frequency_pct
        $this->pdo->prepare('UPDATE type_stats SET sample_orders = sample_orders + 1 WHERE wo_type = :wt')
            ->execute([':wt' => $woType]);

        $maxSampleStmt = $this->pdo->prepare('SELECT COALESCE(MAX(sample_orders), 1) FROM type_stats WHERE wo_type = :wt');
        $maxSampleStmt->execute([':wt' => $woType]);
        $typeSamples = max(1, (int)$maxSampleStmt->fetchColumn());

        $upsert = $this->pdo->prepare("
            INSERT INTO type_stats (wo_type, item_code, sample_orders, occurrences, frequency_pct, avg_qty, consultant_ratio_avg)
            VALUES (:wt, :code, :samples, 1, :pct, :qty, :cratio)
            ON DUPLICATE KEY UPDATE
                occurrences = occurrences + 1,
                avg_qty = ROUND(((avg_qty * occurrences) + VALUES(avg_qty)) / (occurrences + 1), 3),
                frequency_pct = ROUND(LEAST(100.0, ((occurrences + 1) / GREATEST(sample_orders, 1)) * 100.0), 2),
                consultant_ratio_avg = IF(VALUES(consultant_ratio_avg) IS NULL, consultant_ratio_avg,
                    IF(consultant_ratio_avg IS NULL, VALUES(consultant_ratio_avg), ROUND((consultant_ratio_avg + VALUES(consultant_ratio_avg)) / 2, 4)))
        ");

        foreach ($items as $it) {
            $code = strtoupper(trim((string)$it['item_code']));
            $qty = round((float)$it['qty'], 3);
            if ($code === '' || $qty <= 0) {
                continue;
            }
            $upsert->execute([
                ':wt'      => $woType,
                ':code'    => $code,
                ':samples' => $typeSamples,
                ':pct'     => round(min(100.0, (1.0 / $typeSamples) * 100.0), 2),
                ':qty'     => $qty,
                ':cratio'  => $cRatio,
            ]);
        }

        // Recompute frequency_pct cleanly for all rows of this wo_type
        $this->pdo->prepare('UPDATE type_stats SET frequency_pct = ROUND(LEAST(100.0, (occurrences / GREATEST(sample_orders, 1)) * 100.0), 2) WHERE wo_type = :wt')
            ->execute([':wt' => $woType]);
    }

    /**
     * Called when an engineer rejects a suggestion with a short reason (§7 #2 & AC-07).
     * 3 consecutive rejections with the same reason -> auto-downgrade B -> C (`downgraded_to_c = 1`)
     * + governance notification in `audit_events` for `rule_owner`.
     *
     * @return array{consecutive_rejects:int,downgraded_to_c:bool}
     */
    public function onSuggestionRejected(
        string $woType,
        string $itemCode,
        string $reason,
        int $actorId,
        string $actorRole
    ): array {
        $wt = trim($woType) !== '' ? trim($woType) : 'ALL';
        $code = strtoupper(trim($itemCode));
        $cleanReason = trim($reason);

        $stmt = $this->pdo->prepare('SELECT * FROM type_stats WHERE wo_type = :wt AND item_code = :code LIMIT 1');
        $stmt->execute([':wt' => $wt, ':code' => $code]);
        $row = $stmt->fetch();

        if (!is_array($row)) {
            $consec = 1;
            $downgraded = false;
            $this->pdo->prepare("
                INSERT INTO type_stats (wo_type, item_code, sample_orders, occurrences, frequency_pct, avg_qty, consecutive_rejects, last_reject_reason, downgraded_to_c)
                VALUES (:wt, :code, 1, 0, 0.00, 1.000, 1, :reason, 0)
            ")->execute([':wt' => $wt, ':code' => $code, ':reason' => $cleanReason]);
        } else {
            $prevReason = trim((string)($row['last_reject_reason'] ?? ''));
            $consec = ($prevReason === $cleanReason) ? ((int)$row['consecutive_rejects'] + 1) : 1;
            $wasDowngraded = (int)$row['downgraded_to_c'] === 1;
            $downgraded = $wasDowngraded || ($consec >= self::DOWNGRADE_THRESHOLD);

            $this->pdo->prepare("
                UPDATE type_stats
                SET consecutive_rejects = :consec,
                    last_reject_reason = :reason,
                    downgraded_to_c = :dg
                WHERE id = :id
            ")->execute([
                ':consec' => $consec,
                ':reason' => Helpers::strSub($cleanReason, 0, 120),
                ':dg'     => $downgraded ? 1 : 0,
                ':id'     => (int)$row['id'],
            ]);

            if ($downgraded && !$wasDowngraded) {
                $this->auditLogger?->log(
                    null,
                    'learning.rule_owner_downgrade_b_to_c',
                    $actorId,
                    $actorRole,
                    ['wo_type' => $wt, 'item_code' => $code, 'tier' => 'B'],
                    ['wo_type' => $wt, 'item_code' => $code, 'tier' => 'C', 'consecutive_rejects' => $consec, 'reason' => $cleanReason, 'notify_role' => 'rule_owner'],
                    "إشعار لمالك القواعد: تم خفض المقترح {$code} لنوع الأمر {$wt} تلقائياً من الفئة B إلى الفئة C بعد {$consec} رفضات متتالية بنفس السبب ({$cleanReason})."
                );
            }
        }

        return ['consecutive_rejects' => $consec, 'downgraded_to_c' => $downgraded];
    }

    /**
     * Called when an engineer edits a suggested quantity before applying (§7 #3).
     * Flags `needs_formula_review = 1` for `rule_owner` after 3 same-direction edits.
     * NEVER auto-edits any formula!
     */
    public function onSuggestionEdited(
        string $woType,
        string $itemCode,
        float $suggestedQty,
        float $finalQty,
        int $actorId,
        string $actorRole
    ): void {
        if (abs($finalQty - $suggestedQty) < 0.001) {
            return;
        }
        $wt = trim($woType) !== '' ? trim($woType) : 'ALL';
        $code = strtoupper(trim($itemCode));

        // Check last 3 edits for same wo_type + item_code
        $stmt = $this->pdo->prepare("
            SELECT suggested_qty, final_qty FROM wo_suggestion_feedback
            WHERE wo_type = :wt AND item_code = :code AND action = 'edited' AND final_qty IS NOT NULL
            ORDER BY id DESC LIMIT 3
        ");
        $stmt->execute([':wt' => $wt, ':code' => $code]);
        $edits = $stmt->fetchAll();
        if (count($edits) < 3) {
            return;
        }
        $allUp = true;
        $allDown = true;
        foreach ($edits as $e) {
            if ((float)$e['final_qty'] <= (float)$e['suggested_qty']) {
                $allUp = false;
            }
            if ((float)$e['final_qty'] >= (float)$e['suggested_qty']) {
                $allDown = false;
            }
        }
        if ($allUp || $allDown) {
            $this->pdo->prepare("
                INSERT INTO type_stats (wo_type, item_code, sample_orders, occurrences, frequency_pct, avg_qty, needs_formula_review)
                VALUES (:wt, :code, 1, 1, 100.00, :qty, 1)
                ON DUPLICATE KEY UPDATE needs_formula_review = 1
            ")->execute([':wt' => $wt, ':code' => $code, ':qty' => round($finalQty, 3)]);

            $dir = $allUp ? 'زيادة متكررة' : 'نقصان متكرر';
            $this->auditLogger?->log(
                null,
                'learning.rule_owner_formula_review',
                $actorId,
                $actorRole,
                ['wo_type' => $wt, 'item_code' => $code],
                ['needs_formula_review' => true, 'direction' => $dir, 'notify_role' => 'rule_owner'],
                "إشعار لمالك القواعد: لوحظ تعديل متكرر بنفس الاتجاه ({$dir}) لكمية البند {$code} في أوامر النوع {$wt} — يُوصى بمراجعة المعادلة (دون تعديل تلقائي)."
            );
        }
    }

    /**
     * Returns governance notifications flagged by the learning engine for `rule_owner` (/admin/rules).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listRuleOwnerAlerts(): array
    {
        return $this->pdo->query("
            SELECT * FROM type_stats
            WHERE downgraded_to_c = 1 OR needs_formula_review = 1
            ORDER BY updated_at DESC
            LIMIT 30
        ")->fetchAll();
    }
}
