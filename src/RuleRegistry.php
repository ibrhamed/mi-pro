<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use Throwable;

/**
 * Unified Rule Registry (Stage 3 — Spec §3 & §8).
 * Single DB-backed registry for K/T/V/S/Q/G rules with backward-compatible aliases,
 * mandatory source_ref enforcement (unreferenced rules -> Class C), immutable version history
 * (rule_versions), and non-silent recalculation proposals for open orders only.
 */
final class RuleRegistry
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Ensures the rules table is populated with the full canonical SEC + MI PRO rule set.
     * Idempotent: never overwrites user-edited versions of existing rules.
     */
    public function ensureSeeded(): void
    {
        $cnt = (int)$this->pdo->query('SELECT COUNT(*) FROM rules')->fetchColumn();
        if ($cnt > 0) {
            return;
        }
        $this->seedDefaultRules();
    }

    /**
     * Seeds all canonical rules (K-01..K-07, T-01..T-06, V-01..V-34, S-01..S-12, Q-01..Q-15, G-01..G-03)
     * plus initial v1 entries in rule_versions.
     */
    public function seedDefaultRules(): int
    {
        $defs = self::canonicalDefinitions();
        $insRule = $this->pdo->prepare("
            INSERT IGNORE INTO rules (
                rule_id, aliases, kind, title, inputs_json, formula, scope_json,
                severity, confidence_tier, tolerance, source_ref, current_version,
                effective_from, fix_actions_json, is_active
            ) VALUES (
                :rule_id, :aliases, :kind, :title, :inputs_json, :formula, :scope_json,
                :severity, :tier, :tolerance, :source_ref, 1,
                CURDATE(), :fix_actions_json, :is_active
            )
        ");
        $insVer = $this->pdo->prepare("
            INSERT IGNORE INTO rule_versions (
                rule_id, version_no, formula, tolerance, severity, source_ref, change_note
            ) VALUES (
                :rule_id, 1, :formula, :tolerance, :severity, :source_ref, 'الإصدار التأسيسي الموحد v1'
            )
        ");

        $inserted = 0;
        foreach ($defs as $d) {
            $sourceRef = trim((string)($d['source_ref'] ?? ''));
            $tier = (string)($d['tier'] ?? 'A');
            // Spec §3 mandatory governance: any rule without an official reference is capped at Class C
            if ($sourceRef === '' || str_contains($sourceRef, 'بلا مرجع')) {
                $tier = 'C';
            }

            $insRule->execute([
                ':rule_id'          => $d['rule_id'],
                ':aliases'          => $d['aliases'] ?? '',
                ':kind'             => $d['kind'],
                ':title'            => $d['title'],
                ':inputs_json'      => json_encode($d['inputs'] ?? [], JSON_UNESCAPED_UNICODE),
                ':formula'          => $d['formula'] ?? '',
                ':scope_json'       => json_encode($d['scope'] ?? ['contracts' => ['2021', '2026'], 'wo_types' => ['*']], JSON_UNESCAPED_UNICODE),
                ':severity'         => $d['severity'] ?? 'warning',
                ':tier'             => $tier,
                ':tolerance'        => $d['tolerance'] ?? null,
                ':source_ref'       => $sourceRef,
                ':fix_actions_json' => json_encode($d['fix_actions'] ?? [], JSON_UNESCAPED_UNICODE),
                ':is_active'        => isset($d['is_active']) ? (int)$d['is_active'] : 1,
            ]);
            if ($insRule->rowCount() > 0) {
                $inserted++;
            }
            $insVer->execute([
                ':rule_id'    => $d['rule_id'],
                ':formula'    => $d['formula'] ?? '',
                ':tolerance'  => $d['tolerance'] ?? null,
                ':severity'   => $d['severity'] ?? 'warning',
                ':source_ref' => $sourceRef,
            ]);
        }

        $this->syncDecidedBy();

        return $inserted;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listAll(?string $prefixOrKind = null): array
    {
        $this->ensureSeeded();
        if ($prefixOrKind !== null && $prefixOrKind !== '' && $prefixOrKind !== 'all') {
            if (in_array($prefixOrKind, ['derivation', 'validation', 'suggestion', 'question', 'gate'], true)) {
                $stmt = $this->pdo->prepare('SELECT * FROM rules WHERE kind = :k ORDER BY rule_id ASC');
                $stmt->execute([':k' => $prefixOrKind]);
                return $stmt->fetchAll();
            }
            $stmt = $this->pdo->prepare('SELECT * FROM rules WHERE rule_id LIKE :p ORDER BY rule_id ASC');
            $stmt->execute([':p' => strtoupper($prefixOrKind) . '-%']);
            return $stmt->fetchAll();
        }
        return $this->pdo->query('SELECT * FROM rules ORDER BY FIELD(LEFT(rule_id,1), "K","T","V","S","Q","G"), rule_id ASC')->fetchAll();
    }

    /**
     * Finds a rule by either its canonical rule_id (e.g. K-06, V-10) OR any legacy alias (e.g. D-06, D-10, R-07).
     *
     * @return array<string, mixed>|null
     */
    public function findByIdOrAlias(string $code): ?array
    {
        $this->ensureSeeded();
        $norm = strtoupper(trim($code));
        if ($norm === '') {
            return null;
        }
        $stmt = $this->pdo->prepare("
            SELECT * FROM rules
            WHERE UPPER(rule_id) = :c1
               OR FIND_IN_SET(:c2, REPLACE(UPPER(aliases), ' ', '')) > 0
            LIMIT 1
        ");
        $stmt->execute([':c1' => $norm, ':c2' => $norm]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function getTolerance(string $ruleId, float $default = 0.03): float
    {
        $rule = $this->findByIdOrAlias($ruleId);
        if ($rule !== null && $rule['tolerance'] !== null && is_numeric($rule['tolerance'])) {
            return (float)$rule['tolerance'];
        }
        return $default;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listVersions(string $ruleId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT rv.*, u.name AS actor_name
            FROM rule_versions rv
            LEFT JOIN users u ON u.id = rv.changed_by
            WHERE rv.rule_id = :rid
            ORDER BY rv.version_no DESC
        ");
        $stmt->execute([':rid' => strtoupper(trim($ruleId))]);
        return $stmt->fetchAll();
    }

    /**
     * Publishes a new immutable version of a rule (admin / rule_owner only)
     * and generates non-silent recalculation proposals (قديم ← جديد) for ALL OPEN orders only.
     * Approved orders are NEVER modified or proposed for recalc (AC-08).
     *
     * @param array<string, mixed> $changes
     * @return array{rule_id:string,from_version:int,to_version:int,proposals_created:int,skipped_approved:int}
     */
    public function publishNewVersion(
        string $ruleId,
        array $changes,
        int $actorId,
        string $actorName,
        ?AuditLogger $audit = null
    ): array {
        $this->ensureSeeded();
        $rule = $this->findByIdOrAlias($ruleId);
        if ($rule === null) {
            throw new \RuntimeException("القاعدة غير موجودة في السجل: {$ruleId}");
        }

        $canonicalId = (string)$rule['rule_id'];
        $fromVer = (int)$rule['current_version'];
        $toVer = $fromVer + 1;

        $newFormula   = isset($changes['formula']) ? trim((string)$changes['formula']) : (string)$rule['formula'];
        $newSeverity  = isset($changes['severity']) && in_array((string)$changes['severity'], ['block_approve', 'block_155', 'warning', 'info'], true)
            ? (string)$changes['severity']
            : (string)$rule['severity'];
        $newSourceRef = isset($changes['source_ref']) ? trim((string)$changes['source_ref']) : (string)$rule['source_ref'];
        $newTolerance = array_key_exists('tolerance', $changes)
            ? ($changes['tolerance'] === '' || $changes['tolerance'] === null ? null : round((float)$changes['tolerance'], 4))
            : ($rule['tolerance'] !== null ? (float)$rule['tolerance'] : null);
        $newActive    = array_key_exists('is_active', $changes) ? (int)((bool)$changes['is_active']) : (int)$rule['is_active'];
        $changeNote   = trim((string)($changes['change_note'] ?? 'تحديث القاعدة من لوحة سجل القواعد'));

        // Enforce mandatory reference governance: missing source_ref forces Class C
        $newTier = isset($changes['confidence_tier']) && in_array((string)$changes['confidence_tier'], ['A', 'B', 'C', 'D'], true)
            ? (string)$changes['confidence_tier']
            : (string)$rule['confidence_tier'];
        if ($newSourceRef === '' || str_contains($newSourceRef, 'بلا مرجع')) {
            $newTier = 'C';
        }

        $diffPayload = [
            'rule_id'     => $canonicalId,
            'title'       => (string)$rule['title'],
            'from_ver'    => $fromVer,
            'to_ver'      => $toVer,
            'old_formula' => (string)$rule['formula'],
            'new_formula' => $newFormula,
            'old_tol'     => $rule['tolerance'],
            'new_tol'     => $newTolerance,
            'old_sev'     => (string)$rule['severity'],
            'new_sev'     => $newSeverity,
            'change_note' => $changeNote,
        ];

        $proposalsCreated = 0;
        $skippedApproved = (int)$this->pdo->query("SELECT COUNT(*) FROM work_orders WHERE status = 'approved' AND deleted_at IS NULL")->fetchColumn();

        $this->pdo->beginTransaction();
        try {
            $upd = $this->pdo->prepare("
                UPDATE rules
                SET formula = :formula,
                    tolerance = :tol,
                    severity = :sev,
                    confidence_tier = :tier,
                    source_ref = :sref,
                    is_active = :active,
                    current_version = :ver,
                    updated_by = :uid
                WHERE rule_id = :rid
            ");
            $upd->execute([
                ':formula' => $newFormula,
                ':tol'     => $newTolerance,
                ':sev'     => $newSeverity,
                ':tier'    => $newTier,
                ':sref'    => $newSourceRef,
                ':active'  => $newActive,
                ':ver'     => $toVer,
                ':uid'     => $actorId,
                ':rid'     => $canonicalId,
            ]);

            $insV = $this->pdo->prepare("
                INSERT INTO rule_versions (rule_id, version_no, formula, tolerance, severity, source_ref, change_note, changed_by)
                VALUES (:rid, :ver, :formula, :tol, :sev, :sref, :note, :uid)
            ");
            $insV->execute([
                ':rid'     => $canonicalId,
                ':ver'     => $toVer,
                ':formula' => $newFormula,
                ':tol'     => $newTolerance,
                ':sev'     => $newSeverity,
                ':sref'    => $newSourceRef,
                ':note'    => Helpers::strSub($changeNote, 0, 500),
                ':uid'     => $actorId,
            ]);

            // Generate recalculation proposals for OPEN orders only (never silent recalculation, never touch approved orders!)
            // (BOQ work only: header-only OLAP rows have no BOQ to recalculate)
            $openOrders = $this->pdo->query("
                SELECT id FROM work_orders
                WHERE status <> 'approved' AND deleted_at IS NULL AND " . WorkOrderRepository::boqScopeSql() . "
                ORDER BY id DESC
            ")->fetchAll(PDO::FETCH_COLUMN);

            $insProp = $this->pdo->prepare("
                INSERT INTO wo_rule_recalc_proposals (
                    work_order_id, rule_id, from_version, to_version, diff_json, status
                ) VALUES (
                    :wo, :rid, :fv, :tv, :diff, 'pending'
                )
            ");
            $diffJson = json_encode($diffPayload, JSON_UNESCAPED_UNICODE);
            foreach ($openOrders as $woId) {
                $insProp->execute([
                    ':wo'   => (int)$woId,
                    ':rid'  => $canonicalId,
                    ':fv'   => $fromVer,
                    ':tv'   => $toVer,
                    ':diff' => $diffJson,
                ]);
                $proposalsCreated++;
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $audit?->log(null, 'rule.version_published', $actorId, $actorName, [
            'rule_id' => $canonicalId,
            'version' => $fromVer,
            'formula' => (string)$rule['formula'],
            'tol'     => $rule['tolerance'],
        ], [
            'rule_id'           => $canonicalId,
            'version'           => $toVer,
            'formula'           => $newFormula,
            'tol'               => $newTolerance,
            'proposals_created' => $proposalsCreated,
            'skipped_approved'  => $skippedApproved,
        ], $changeNote);

        return [
            'rule_id'           => $canonicalId,
            'from_version'      => $fromVer,
            'to_version'        => $toVer,
            'proposals_created' => $proposalsCreated,
            'skipped_approved'  => $skippedApproved,
        ];
    }

    /**
     * Lists pending recalculation proposals for a specific work order.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listPendingProposalsForOrder(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT * FROM wo_rule_recalc_proposals
            WHERE work_order_id = :wo AND status = 'pending'
            ORDER BY created_at DESC, id DESC
        ");
        $stmt->execute([':wo' => $workOrderId]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['diff'] = json_decode((string)$r['diff_json'], true) ?: [];
        }
        return $rows;
    }

    /**
     * Accepts or rejects a pending rule recalculation proposal on an open order.
     */
    public function decideProposal(
        int $proposalId,
        int $workOrderId,
        string $decision,
        int $actorId,
        string $actorName,
        string $note = '',
        ?AuditLogger $audit = null
    ): bool {
        if (!in_array($decision, ['accepted', 'rejected'], true)) {
            return false;
        }
        $stmt = $this->pdo->prepare("
            UPDATE wo_rule_recalc_proposals
            SET status = :st, decided_by = :uid, decision_note = :note, decided_at = NOW()
            WHERE id = :id AND work_order_id = :wo AND status = 'pending'
        ");
        $stmt->execute([
            ':st'   => $decision,
            ':uid'  => $actorId,
            ':note' => $note !== '' ? Helpers::strSub($note, 0, 500) : null,
            ':id'   => $proposalId,
            ':wo'   => $workOrderId,
        ]);
        if ($stmt->rowCount() <= 0) {
            return false;
        }
        if ($decision === 'accepted') {
            // Update order's rules_version marker & trigger re-evaluation
            $this->pdo->prepare("UPDATE work_orders SET rules_version = CONCAT('v2.', :pid) WHERE id = :wo")
                ->execute([':pid' => $proposalId, ':wo' => $workOrderId]);
            (new RulesEngine($this->pdo))->evaluate($workOrderId);
        }
        $audit?->log($workOrderId, 'rule.recalc_' . $decision, $actorId, $actorName, [
            'proposal_id' => $proposalId,
        ], [
            'decision' => $decision,
        ], $note !== '' ? $note : "قرار مهندس على اقتراح إعادة حساب #{$proposalId}");
        return true;
    }

    /**
     * One canonical rule definition by id (used by migrations that register a new rule on an existing DB).
     *
     * @return array<string, mixed>|null
     */
    /**
     * Batch 20 (owner 2026-12-10, docs/xpro_sec_adoption_2026-12-10.md P2): who decided each rule — 'owner' (a dated owner
     * quote / decision in the docs), 'official' (a contract / catalog / SEC form document, no owner decision on it) or 'ai'
     * (derived; no owner / official citation). [decided_by, date (YYYY-MM-DD, '' = not dated in the source), citation].
     * The citations name the file:line read on 2026-12-10; «source_ref «…»» = the rule's own official reference. 'owner' only
     * for a specific dated owner decision on THAT rule: S-01 / S-02 / S-03 / S-11 / K-08 / V-42 / V-54 / V-56 rest on a general
     * owner approval, not a per-rule decision — 'ai', «محتاج تأكيد المالك» (coordinator, batch 20; CONFLICTS_LEDGER).
     * Batch 22 (coordinator 2026-12-10, CONFLICTS_LEDGER L-37): V-12D / V-38 / T-04 / V-47 the same; S-07 = 'ai' with the
     * split citation (P2 removed by the owner 2026-12-10, L-10; P1 by surface = a general approval). Ledger citations by the
     * L-xx id with its current line (K-02 = :69 L-34, S-13 = :68 L-33).
     *
     * @var array<string, array{0:string, 1:string, 2:string}>
     */
    public const DECIDED_BY = [
        'G-01' => ['ai', '', 'no owner/official citation found (source_ref «مبدأ الحوكمة الأساسي — بوابة D-09», internal governance)'],
        'G-02' => ['official', '', 'source_ref «إجراء صلاحيات الاعتماد SEC (3-2-2)»; docs/FEATURE_INVENTORY.md:93 «الدليل الإرشادي §13 ص9»'],
        'G-03' => ['engineering', '2026-12-10', 'MI PRO engineering — حماية النظام: قفل الإصدار المعتمد والحذف الناعم (§8)؛ بيفضل مانع — الدفعة 29 b-5'],
        'G-154' => ['ai', '', 'no owner/official citation found (RuleRegistry.php:499 «ضوابط النزاهة والشفافية G-154»; docs/handover/02_SRS.md:499)'],
        'K-01' => ['official', '', 'source_ref «الدليل الإرشادي للعقد الموحد — §5 الكروكي المنفذ (As-Built)»'],
        'K-02' => ['owner', '2026-12-08', 'docs/CONFLICTS_LEDGER.md:69 L-34 «اتحسم 2026-12-08، المالك: 32*2=64 لان المغذي متصل من الطرفين»'],
        'K-03' => ['official', '', 'source_ref «الدليل الإرشادي — §5-3 وصلات الجهد المتوسط 13.8 ك.ف»'],
        'K-04' => ['official', '', 'source_ref «الدليل الإرشادي — §5-4 نهايات الجهد المتوسط»'],
        'K-05' => ['ai', '', 'no owner/official citation found (reserved; docs/PHASE0_DECISIONS.md:3 «قرارات هندسية»)'],
        'K-06' => ['official', '2026-12-10', 'docs/drawing_symbols_guide_v2_2026-12-10.md:55 (ص3 ضابط 1) «الكابل: لحد 3% الجدول يتعتمد، وفوقها الاعتماد يتمنع» — الدفعة 29 b-5'],
        'K-07' => ['ai', '', 'no owner/official citation found (PHASE0_DECISIONS.md:8 #1: count from معيار, order 262089911 = 15 paths)'],
        'K-08' => ['ai', '', 'موافقة عامة، مش قرار لكل قاعدة — محتاج تأكيد المالك'], // الدفعة 20: كان owner (2026-12-06) — docs/SMART_LINKS_REQUEST.md:53-54 «قواعد المالك العامة… سماحية كابل الجهد المنخفض 2.5 م لكل طرف… 3 م… تغذية 500»
        'S-01' => ['ai', '', 'موافقة عامة، مش قرار لكل قاعدة — محتاج تأكيد المالك'], // الدفعة 20: كان owner (2026-12-04) — docs/xpro_sec_adoption_2026-12-10.md:92 «اقتراحات ملحق اللوحات… (المالك 2026-12-04)… S-01»
        'S-02' => ['ai', '', 'موافقة عامة، مش قرار لكل قاعدة — محتاج تأكيد المالك'], // الدفعة 20: كان owner (2026-12-06) — docs/SMART_LINKS_REQUEST.md:44-49 owner request «الاقتراح العكسي بثلاث درجات… (توسيع S-02)»
        'S-03' => ['ai', '', 'موافقة عامة، مش قرار لكل قاعدة — محتاج تأكيد المالك'], // الدفعة 20: كان owner (2026-12-05) — docs/xpro_sec_adoption_2026-12-10.md:92 «النهايات والوصلات والاختبارات تتقترح… (المالك 2026-12-05)»
        'S-04' => ['ai', '', 'no owner/official citation found (source_ref «أرشيف الشهادات المنفذة type_stats»)'],
        'S-05' => ['ai', '', 'no owner/official citation found (source_ref «بلا مرجع موثق — اقتراح فئة C»)'],
        'S-06' => ['official', '', 'source_ref «متطلبات إجراء 222 GIS قبل 155 (S-06)»'],
        'S-07' => ['ai', '', 'المالك 2026-12-10 (L-10): شيل عدّ تصاريح بلدي (P2)؛ الباقي (P1 بالسطح): ai / موافقة عامة — محتاج تأكيد المالك'], // الدفعة 22: كان owner (2026-12-10) — docs/REVIEW_NOTES.md:627 RN-030 تصحيح 02:08 (المالك 2026-12-07): الكمية = عمليات العزل وإطلاق التيار؛ docs/CONFLICTS_LEDGER.md L-09: تصاريح بلدي برّه الحساب
        'S-08' => ['official', '', 'source_ref «مقايسة UDS التقديرية (D-16 / S-08)»'],
        'S-09' => ['official', '', 'source_ref «الدليل الإرشادي — §9-3 و§9-6 (S-09)»'],
        'S-10' => ['official', '', 'source_ref «دليل رموز الأزبلت SEC (S-10)»'],
        'S-11' => ['ai', '', 'موافقة عامة، مش قرار لكل قاعدة — محتاج تأكيد المالك'], // الدفعة 20: كان owner (2026-12-05) — docs/xpro_sec_adoption_2026-12-10.md:92 «والوصلات… تتقترح والمستخدم يأكد (المالك 2026-12-05)… S-11»
        'S-12' => ['ai', '', 'no owner/official citation found (source_ref «موازنة المواد وإجراءات المستودع SEC», no concrete doc)'],
        'S-13' => ['owner', '2026-12-07', 'docs/CONFLICTS_LEDGER.md:68 L-33 «اتحسم 2026-12-06 23:34 و2026-12-07 00:20، المالك (MI PRO)»'],
        'T-01' => ['official', '', 'source_ref «الدليل الإرشادي للعقد الموحد — §9-1 و§9-2 ص8»'],
        'T-02' => ['official', '', 'source_ref «الدليل الإرشادي — §9-4 جدول الحفر التكعيبي»'],
        'T-03' => ['official', '', 'source_ref «الدليل الإرشادي — §9-3 إعادة الأوضاع»'],
        'T-04' => ['ai', '', 'موافقة عامة، مش قرار لكل قاعدة — محتاج تأكيد المالك'], // الدفعة 22: كان owner (2026-12-06) — docs/REVIEW_NOTES.md:121 RN-017 «الطبقة النهائية للأسفلت: على AS بس (قرار المالك…)»; register E17 الفرادة
        'T-05' => ['official', '', 'source_ref «الدليل الإرشادي — §9-4 و§9-5 ص8»'],
        'T-06' => ['official', '', 'source_ref «الدليل الإرشادي — §9-6 البلاط والبردورات»'],
        'V-08B' => ['ai', '', 'no owner/official citation found (source_ref «ضوابط العقود الموحدة 2021/2026», no concrete doc)'],
        'V-10' => ['ai', '', 'no owner/official citation found (PHASE0_DECISIONS.md:8 #1 engineering decision from معيار)'],
        'V-11' => ['owner', '2026-12-10', 'docs/CONFLICTS_LEDGER.md:39 L-10 «(مالك) 2026-12-10: ممنوع تصاريح بلدي في أي حساب أو مقارنة أو تنبيه»'],
        'V-12' => ['owner', '2026-12-09', 'src/RulesEngine.php:586 «D-12A / D-12B… اتشالت بقرار المالك 2026-12-09 («يكفي، في مقارنة…»)»'],
        'V-12D' => ['ai', '', 'موافقة عامة، مش قرار لكل قاعدة — محتاج تأكيد المالك'], // الدفعة 22: كان owner (2026-12-08) — docs/B2_ENGINE_FIXES_SPEC_2026-12-08.md:248 «قرار المالك 2026-12-08… «اعتمد السبعة (Recommended)»»
        'V-13' => ['ai', '', 'no owner/official citation found (source_ref «ضوابط تدقيق حزمة التسليم», no concrete doc)'],
        'V-14' => ['official', '', 'source_ref «الدليل الإرشادي — §17 مدد التنفيذ والغرامات»'],
        'V-15' => ['official', '', 'source_ref «إجراء SEC-155 — قائمة التسليم الرسمية (23 مستنداً)»'],
        'V-16' => ['official', '', 'source_ref «إجراء تعديل المقايسات (3-2-2) — الدليل الإرشادي»'],
        'V-20' => ['official', '', 'source_ref «ملحق شرح بنود العقد الموحد — بنود تمديد الكابلات 3040xxxxx»'],
        'V-21' => ['official', '', 'source_ref «الدليل الإرشادي — ربط صرفية المواد ببنود التمديد §6»'],
        'V-22' => ['ai', '', 'no owner/official citation found (source_ref «مواصفات MI PRO §3.1 — V-22») — الدفعة 29 b-5: تنبيه، يرجع منع لو ظهر مصدر أو طلب المالك'],
        'V-23' => ['official', '', 'مصدر الجدول (v2، الدفعة 27b): docs/drawing_symbols_guide_v2_2026-12-10.md:55 «الكابل: لحد 3% الجدول يتعتمد، وفوقها الاعتماد يتمنع»؛ سطور الحساب (v1): مواصفات MI PRO §3.1 وقرار المرحلة 0 رقم 6 (docs/PHASE0_DECISIONS.md:13)'],
        'V-24' => ['owner', '2026-12-08', 'src/RulesEngine.php:1424 «V-24: نهايات LV = الأطراف الموصّلة بس (K-02 / قاعدة R2، قرار المالك 2026-12-08)»'],
        'V-25' => ['official', '', 'source_ref «الدليل الإرشادي — §6 و§9 اتساق الحفر والتمديد»'],
        'V-26' => ['official', '', 'source_ref «قوائم أسعار العقد الموحد 2021 و2026 (V-26)»'],
        'V-27' => ['official', '', 'source_ref «جدول المطابقة الرسمي 2021↔2026 (V-27)»'],
        'V-28' => ['official', '', 'source_ref «مواصفات وحدات القياس في العقد الموحد (V-28)»'],
        'V-29' => ['official', '', 'source_ref «الدليل الإرشادي — حزم التركيبات المتكاملة (V-29 + S-03)»'],
        'V-30' => ['official', '', 'source_ref «الدليل الإرشادي للعقد الموحد + استثناء أوامر العدادات 401/801»'],
        'V-31' => ['owner', '2026-12-09', 'src/RulesEngine.php:1665 «V-31… اتشالت بقرار المالك 2026-12-09»; REVIEW_NOTES.md:525 RN-027 (المالك 07-12)'],
        'V-32' => ['ai', '', 'no owner/official citation found (source_ref «إحصاءات الشهادات التاريخية type_stats»)'],
        'V-33' => ['official', '', 'source_ref «قائمة تدقيق ما قبل 155 (V-33 → D-15)»'],
        'V-34' => ['ai', '', 'no owner/official citation found (source_ref «حوكمة الحذف الناعم وسجل الأرشيف»)'],
        'V-36' => ['ai', '', 'no owner/official citation found (OLAP data; thresholds 0.5×/3.0× RulesEngine.php:1702-1703 from MASTER_PROMPT.md:43)'],
        'V-37' => ['ai', '', 'no owner/official citation found (OLAP data; thresholds 0.5×/3.0× RulesEngine.php:1702-1703 from MASTER_PROMPT.md:43)'],
        'V-38' => ['ai', '', 'موافقة عامة، مش قرار لكل قاعدة — محتاج تأكيد المالك'], // الدفعة 22: كان owner (2026-12-06) — docs/REVIEW_NOTES.md:108 RN-015 «مبدأ دائم من المالك… النظام بيمسك أخطاء المستخدم»
        'V-39' => ['ai', '', 'no owner/official citation found (reviewer RN-020 under delegation, REVIEW_NOTES.md:303; review note on migration 013)'],
        // batch 29 (coordinator 2026-12-10): the owner's B-007 approval wins — V-42 back to owner (batch 20 had made it ai, L-37)
        'V-42' => ['owner', '2026-12-08', 'B-007 2026-12-08 — docs/CONFLICTS_LEDGER.md L-37 (موافقة المالك على B-007 «أيوه طبّق الاتنين») + rule_versions V-42 v1 «RN-039 F-10 + قرار المالك B-007 (2026-12-08)»'],
        'V-43' => ['owner', '2026-12-07', 'docs/reviewer/RN-038_LV_ENDS_RULE.md:1-2 «قرار المالك: نهايات الجهد المنخفض… 2026-12-07 03:06 قرار مالك نصي»'],
        'V-44' => ['ai', '', 'no owner/official citation found (source_ref «مراجعة commit 6530b48 MEDIUM 2»)'],
        'V-45' => ['official', '', 'source_ref «PriceList212.csv = قائمة 2021 الوحيدة» (reviewer RN-041 §3, no owner quote)'],
        'V-46' => ['ai', '', 'no owner/official citation found (docs/reviewer/RN-059_BATCH1_GATE_AND_252113059.md:7 reviewer (C) decision)'],
        'V-47' => ['ai', '', 'موافقة عامة، مش قرار لكل قاعدة — محتاج تأكيد المالك'], // الدفعة 22: كان owner (2026-12-08) — docs/B2_ENGINE_FIXES_SPEC_2026-12-08.md:249 «R-04: السطر اللي راجعه إنسان ما يتغيرش… والفرق يطلع تحذير»
        'V-48' => ['owner', '2026-11-26', 'D:/Deskt/mq-whsource/docs/DECISION_LOG.md:1150 ADR-154 «· 2026-11-26 · [CONFIRMED — المالك: «لو حللت الملفات…»]»'],
        'V-49' => ['owner', '2026-11-25', 'D:/Deskt/mq-whsource/docs/DECISION_LOG.md:98,103 ADR-020 «[CONFIRMED — قرار المستخدم]… تعديل (قرار المستخدم 2026-11-25)»'],
        'V-53' => ['ai', '', 'no owner/official citation found (DECISION_LOG.md:1293 B-004 bug fix, no owner quote on the rule)'],
        'V-54' => ['ai', '', 'موافقة عامة، مش قرار لكل قاعدة — محتاج تأكيد المالك'], // الدفعة 20: كان owner (2026-11-25) — D:/Deskt/mq-whsource/docs/DECISION_LOG.md:306 ADR-052 «SP قصاد الوصلات… [CONFIRMED — طلب المالك «ابدأ نقل الأربعة»]»
        'V-55' => ['owner', '2026-11-25', 'D:/Deskt/mq-whsource/docs/DECISION_LOG.md:84,143 ADR-017/025 «جدول مخطط الأز بلت هو المعتمد… قرار المستخدم»'],
        'V-56' => ['ai', '', 'موافقة عامة، مش قرار لكل قاعدة — محتاج تأكيد المالك'], // الدفعة 20: كان owner (2026-11-25) — D:/Deskt/mq-whsource/docs/DECISION_LOG.md:254-256 ADR-042 «Yes, build it»… «(متطابق بين 0.9 و1.15)»
        'V-57' => ['ai', '', 'no owner/official citation found (OCR token normalisation, source_ref)'],
        'V-58' => ['official', '', 'source_ref «UDSMtrlMnl2026D.xlsx «بنود عمل ملغية من العقد» (82 صف)» + «المقارنة» 2026'],
        'V-59' => ['official', '', 'source_ref «2021_الملحق التفصيلي لشرح بنود العقد الموحد.xlsx «الملف الشامل» العمود H»'],
        // batch 27: the owner's guide v2 (an official reference document, not a dated decision on the rule — never 'owner')
        'V-60' => ['official', '', 'docs/drawing_symbols_guide_v2_2026-12-10.md:29 «CP … يطلع تنبيه مراجعة لما يوصل ≥ 100 m»'],
        'V-61' => ['official', '', 'docs/drawing_symbols_guide_v2_2026-12-10.md:74 «مربعات اللحام (حد أقصى 3)»'],
        'S-14' => ['official', '', 'docs/drawing_symbols_guide_v2_2026-12-10.md:50 «أكواد صناديق S.L.D … أربع خانات ← 501010005»'],
        // batch 31 (review M4): the scanned sketch's table — the owner's guide v2 + the coordinator's design note 2026-12-11
        'V-62' => ['official', '2026-12-11', 'docs/drawing_symbols_guide_v2_2026-12-10.md p1 «جدول الحفرية والتمديد المطبوع أسفل المخطط هو الأساس» + p3 lines 93–95 (±0.5 m، الجدول لحد 2%، الكابل 3%، فوقها الاعتماد يتمنع) — docs/design_A2_C_D_exit_test_2026-12-11.md §D (coordinator 2026-12-11)'],
        'V-63' => ['official', '2026-12-11', 'docs/design_A2_C_D_exit_test_2026-12-11.md §D (coordinator 2026-12-11) «A cell that is not sure stays empty, with a warning» + docs/drawing_symbols_guide_v2_2026-12-10.md p3 check 2 (المخططات المصوّرة: راجع كل رقم)'],
        // batch 34 (G5): the cable count against the scanned extension table — the design note + the coordinator's decision 7-أ-1
        'V-64' => ['official', '2026-12-11', 'docs/design_G5_G6_cable_count_2026-12-11_ultra-side.md §2 (R-G5 on the 12 golden drawings: 28 of 28) + §7-أ-1 (coordinator 2026-12-11: «سحب» داخل في التحقق، تحذير بس، مش مانع)'],
    ];

    /**
     * The decided_by values (rules.decided_by ENUM, migration 075; 'engineering' = batch 29 b-5, migration 086: a system
     * protection decided by MI PRO engineering, G-03).
     */
    public const DECIDED_BY_VALUES = ['owner', 'official', 'ai', 'engineering'];

    /**
     * decided_by of a rule (DECIDED_BY); a rule not in the map = 'ai' with no citation (never guessed as owner / official).
     *
     * @return array{decided_by:string, date:string, citation:string}
     */
    public static function decidedBy(string $ruleId): array
    {
        $d = self::DECIDED_BY[strtoupper(trim($ruleId))] ?? null;
        return $d === null ? ['decided_by' => 'ai', 'date' => '', 'citation' => '']
            : ['decided_by' => $d[0], 'date' => $d[1], 'citation' => $d[2]];
    }

    /**
     * Writes DECIDED_BY into rules.decided_by / decided_ref (migration 075's columns; nothing when they are missing).
     * Returns the number of rows changed. Idempotent.
     */
    public function syncDecidedBy(): int
    {
        if (!(bool)$this->pdo->query("SHOW COLUMNS FROM rules LIKE 'decided_by'")->fetchColumn()) {
            return 0;
        }
        // batch 29: a value the column's ENUM does not hold yet ('engineering' before migration 086) is skipped — that rule
        // keeps its row until 086 widens the column (a re-run of 075 / 077 before 086 must not fail)
        $colType = (string)($this->pdo->query("SHOW COLUMNS FROM rules LIKE 'decided_by'")->fetch(PDO::FETCH_ASSOC)['Type'] ?? '');
        $allowed = preg_match_all("/'([^']*)'/", $colType, $em) > 0 ? $em[1] : self::DECIDED_BY_VALUES;
        $upd = $this->pdo->prepare('UPDATE rules SET decided_by = :by, decided_ref = :ref WHERE rule_id = :rid AND NOT (decided_by <=> :by2 AND decided_ref <=> :ref2)');
        $n = 0;
        foreach ($this->pdo->query('SELECT rule_id FROM rules')->fetchAll(PDO::FETCH_COLUMN) as $rid) {
            $d = self::decidedBy((string)$rid);
            if (!in_array($d['decided_by'], $allowed, true)) {
                continue;
            }
            $ref = trim(($d['date'] !== '' ? $d['date'] . ' — ' : '') . $d['citation']);
            $ref = $ref === '' ? null : Helpers::strSub($ref, 0, 255);
            $upd->execute([':by' => $d['decided_by'], ':by2' => $d['decided_by'], ':ref' => $ref, ':ref2' => $ref, ':rid' => $rid]);
            $n += $upd->rowCount();
        }
        return $n;
    }

    /** Refusal of a step that needs batch 20 (migration 075) on the DB first (batch 22 review M1). */
    public const BATCH20_REFUSAL = 'الدفعة 20 (075) لازم تتطبق الأول';

    /**
     * Batch 22 review M1: migration 077 (and apply_batch -Batch 22) write the registry text of S-07 and the decided_by
     * map. Before 075 they would write S-07's full definition first and swallow batch 20's own rule_versions line, so
     * they refuse unless BOTH 075's column rules.decided_by AND an audit event «data.migration_075*» are there.
     * Pure decision (unit-tested in Suite B22): null = batch 20 is applied, else the refusal text.
     */
    public static function batch20RefusalFor(bool $hasDecidedByColumn, bool $has075Event): ?string
    {
        if ($hasDecidedByColumn && $has075Event) {
            return null;
        }
        $missing = [];
        if (!$hasDecidedByColumn) {
            $missing[] = 'rules.decided_by missing';
        }
        if (!$has075Event) {
            $missing[] = 'no audit event data.migration_075*';
        }
        return self::BATCH20_REFUSAL . ' (' . implode(', ', $missing) . ')';
    }

    /** batch20RefusalFor() on this DB (read-only). */
    public function batch20Refusal(): ?string
    {
        $col = (bool)$this->pdo->query("SHOW COLUMNS FROM rules LIKE 'decided_by'")->fetchColumn();
        $ev = (int)$this->pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type LIKE 'data.migration\\_075%'")->fetchColumn() > 0;
        return self::batch20RefusalFor($col, $ev);
    }

    /**
     * Every rule id and alias of the canonical set (K-01 … V-61, D-01 … D-16B, R-04 …, RN-038): read only, the exact list
     * Helpers::plain() takes out of employee-facing text (batch 28b L3).
     *
     * @return list<string>
     */
    public static function knownCodes(): array
    {
        $codes = array_keys(self::DECIDED_BY);
        foreach (self::canonicalDefinitions() as $d) {
            $codes[] = (string)$d['rule_id'];
            foreach (explode(',', (string)($d['aliases'] ?? '')) as $alias) {
                $codes[] = trim($alias);
            }
        }
        return array_values(array_unique(array_filter($codes, static fn(string $c): bool => $c !== '')));
    }

    public static function canonicalDefinition(string $ruleId): ?array
    {
        foreach (self::canonicalDefinitions() as $d) {
            if ($d['rule_id'] === $ruleId) {
                return $d;
            }
        }
        return null;
    }

    /**
     * Canonical MI PRO + SEC Unified Contract Rule Definitions (K/T/V/S/Q/G).
     *
     * @return array<int, array<string, mixed>>
     */
    private static function canonicalDefinitions(): array
    {
        return [
            // --- K: اشتقاق كميات من الكروكي (D-01..D-07) ---
            ['rule_id' => 'K-01', 'aliases' => 'D-01', 'kind' => 'derivation', 'title' => 'قراءة أعداد المغذيات والكبائن والوصلات من الكروكي', 'formula' => 'استخراج LV 70/185/300، الكبائن، SP، النهايات، ورموز 9X5P/2M/4M من الرسم المتجه', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي للعقد الموحد — §5 الكروكي المنفذ (As-Built)'],
            ['rule_id' => 'K-02', 'aliases' => 'D-02', 'kind' => 'derivation', 'title' => 'نهايات الجهد المنخفض = الأطراف الموصّلة بس', 'formula' => '305010302 = مغذيات 300 (أو الكبائن الجديدة لو المغذيات مش مدخلة) × 2 طرف (محطة↔كبينة) · 305010301 = كابلات 70/185 × طرف واحد (طرف المشترك على أمر العدادات، RN-038)', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي — جدول النهايات والوصلات §5-2 + قرار المالك 2026-12-08 (docs/reviewer/team/task_reader_compare_mode.md)'],
            ['rule_id' => 'K-03', 'aliases' => 'D-03', 'kind' => 'derivation', 'title' => 'لحامات الجهد المتوسط من رمز SP بالرسم', 'formula' => '305020102 = عدد نقاط SP على المسار المتوسط (مع تدقيق V-22 مقابل أطقم SAP)', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي — §5-3 وصلات الجهد المتوسط 13.8 ك.ف'],
            ['rule_id' => 'K-04', 'aliases' => 'D-04', 'kind' => 'derivation', 'title' => 'نهايات الجهد المتوسط من أطقم النهايات والكروكي', 'formula' => '305020402 / 305020405 = عدد نهايات الجهد المتوسط بما فيها الكوعية على RMU', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي — §5-4 نهايات الجهد المتوسط'],
            ['rule_id' => 'K-05', 'aliases' => 'D-05', 'kind' => 'derivation', 'title' => 'محجوز — غير مُفعَّل (قرار المرحلة 0 رقم 3)', 'formula' => 'محجوز للاستخدام المستقبلي (لا توجد قاعدة D-05 في دليل العقد)', 'severity' => 'info', 'tier' => 'C', 'source_ref' => 'قرار المرحلة 0 (PHASE0_DECISIONS.md #3)', 'is_active' => 0],
            ['rule_id' => 'K-06', 'aliases' => 'D-06', 'kind' => 'derivation', 'title' => 'مطابقة أطوال تمديد الكابلات مقابل جدول الكروكي (هامش 3%)', 'formula' => '|الطول_المحسوب - طول_الجدول| / طول_الجدول ≤ tolerance (3%) ⇒ ضمن السماح والمعتمد الجدول؛ >3% ⇒ خارج السماح', 'severity' => 'block_approve', 'tier' => 'A', 'tolerance' => 0.0300, 'source_ref' => 'الدليل الإرشادي — §6 سماحيات الكابلات (قرار المرحلة 0 رقم 6)'],
            ['rule_id' => 'K-07', 'aliases' => 'D-07', 'kind' => 'derivation', 'title' => 'عدد اختبارات كابلات الجهد المتوسط (VLF / PD) وفق سنة العقد', 'formula' => 'بيتحاسب بس مع كابل متوسط ثلاثي القلب (304010201/304010202) · VLF = PD = عدد المسارات المختبرة = mv_tests_count من الكروكي، وإلا سؤال الموقع «عدد مسارات الكابل المتوسط المختبرة؟» (Q-02/Q-04) — مش من الطول (M1) ولا floor(النهايات/2) (0/4) · كود 2026: 310000020/23 · كود 2021: 311000016/18', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي — اختبارات VLF/PD (قرار المرحلة 0 رقم 1 و5) + M2 (docs/supplementary_rules_derivation_2026-12-09.md §5)'],
            ['rule_id' => 'K-08', 'aliases' => 'ALLOW-V4', 'kind' => 'derivation', 'title' => 'كشف النهايات والسماحات (حسب تعليمات المهندس — بلا رقم بند)', 'formula' => 'نهايات LV = الأطراف الموصّلة (K-02) · سماح مغذي LV = 5م ثابت (2.5م لكل طرف) · لحام SP = 2م · لحام MV = 3م · نهاية 500 = 3م — خارج البنود المفوترة', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'القواعد العامة للنهايات والسماحات (4–5 ديسمبر 2026) + MASTER_PROMPT 4A.5 (2.5م لكل طرف = 5م للوصلة، ثابت بقرار المالك 2026-12-07)'],

            // --- T: الحفريات والإعادة (R-04..R-11) ---
            ['rule_id' => 'T-01', 'aliases' => 'R-04', 'kind' => 'derivation', 'title' => 'الحفر الطولي (ترابي / ممرات / إسفلتي) مع احتساب LV+MV معاً', 'formula' => 'عرض الخندق = عرض_LV + عرض_MV · يُسعَّر بند الحفر الطولي لكل من LV وMV في الخندق المشترك', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي للعقد الموحد — §9-1 و§9-2 ص8'],
            ['rule_id' => 'T-02', 'aliases' => 'R-05', 'kind' => 'derivation', 'title' => 'الحفر التكعيبي الإضافي لأكثر من 4 كابلات', 'formula' => 'LV≥5: 0.065×(lv-4)×الطول · MV≥5: 0.24×(mv-4)×الطول (301010301/302/304)', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي — §9-4 جدول الحفر التكعيبي'],
            ['rule_id' => 'T-03', 'aliases' => 'R-06', 'kind' => 'derivation', 'title' => 'إعادة السفلتة والممرات والصبات الخرسانية', 'formula' => 'المساحة = عرض_الخندق × الطول · رئيسي/مصان: 306010001 · ممرات(2021 فقط): 306020008 · صبات: 306020009', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي — §9-3 إعادة الأوضاع'],
            ['rule_id' => 'T-04', 'aliases' => 'R-07', 'kind' => 'derivation', 'title' => 'الكشط الإسفلتي الرئيسي والمصان وبند الفرادة', 'formula' => 'رئيسي(عرض<1): (1-عرض)×طول→306010004 · مصان: (عرض_مصان-عرض)×طول→306010005(2026)/306010004(2021) · فرادة(عرض>1): (عرض-1)×طول→306010003', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي — §9-3 الكشط والفرادة'],
            ['rule_id' => 'T-05', 'aliases' => 'R-09', 'kind' => 'derivation', 'title' => 'الحفر اليدوي ونسب التربة الصخرية والبلاط/الصبة', 'formula' => 'يدوي 301030001=(0.65×عرض_LV+0.80×عرض_MV)×طول · صخري 301010307=أساس_قيمة_الحفر · بلاط/صبة 301010308=أساس_الترابي', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي — §9-4 و§9-5 ص8'],
            ['rule_id' => 'T-06', 'aliases' => 'R-11', 'kind' => 'derivation', 'title' => 'إعادة البلاط والبردورات', 'formula' => 'مساحة البلاط = عرض_البلاط × الطول · البردورات 306020012 = عرض الخندق', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي — §9-6 البلاط والبردورات'],

            // --- V: التحقق والتعارضات القائمة + الجديدة (V-01..V-16, V-20..V-34) ---
            ['rule_id' => 'V-08B', 'aliases' => 'D-08B', 'kind' => 'validation', 'title' => 'تطابق رقم العقد المسجل مع التصاريح والمرفقات — المقارنة بالتصاريح متوقفة (الدفعة 22، المالك 2026-12-10)', 'formula' => 'عقد_الأمر == عقد_التصاريح المرفقة — صامت: RulesEngine::PERMIT_CHECKS_SILENCED (L-10)، والكود محفوظ للمرحلة 3؛ D-08B نفسه ما بيحددش العقد ولا سنة التسعير (CatalogRepository بيقرا work_orders.contract_no). متابعة M3 (مش في الدفعة 22): SmartSuggestionEngine::autoFillOrderMetadata بيملا العقد الفاضي من نص المرفقات أو بيخمّن 4400023690', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'ضوابط العقود الموحدة 2021/2026'],
            ['rule_id' => 'V-10',  'aliases' => 'D-10,D-10B', 'kind' => 'validation', 'title' => 'تدقيق عدد اختبارات VLF/PD مقابل المسارات', 'formula' => 'عدد_الاختبارات ≤ مسارات_الكروكي (K-07) لو مدخلة؛ من غير عدد مسارات = معلومة «ما اتفحصش» (floor(النهايات/2) مرفوضة 0/4)، وتكافؤ VLF مع PD', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي — اختبارات H.T (قرار المرحلة 0 رقم 1) + M2 (docs/supplementary_rules_derivation_2026-12-09.md §5)'],
            ['rule_id' => 'V-11',  'aliases' => 'D-11,D-11B', 'kind' => 'validation', 'title' => 'مطابقة كشط الشوارع المصانة وأطوال الحفر مع تصاريح بلدي — المقارنة بالتصاريح متوقفة (الدفعة 20، المالك 2026-12-10)', 'formula' => 'عرض_الكشط ≤ عرض_التصريح أو إرفاق طلب الجهة الخدمية (بندا 22 و23) + طول_الإسفلتي ≤ طول_التصاريح — جزء التصاريح (D-11 بالتصريح، D-11B) صامت: RulesEngine::PERMIT_CHECKS_SILENCED، والكود محفوظ للمرحلة 3', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'قائمة تدقيق ما قبل 155 — البندان 22 و23'],
            ['rule_id' => 'V-12',  'aliases' => 'D-12,D-12A,D-12B', 'kind' => 'validation', 'title' => 'موازنة المواد المصروفة مقابل المنفذ (نطاق 0.5–1.5)', 'formula' => 'منفذ ≤ مصروف + 1%، ونسبة منفذ/مصروف ضمن [0.5، 1.5]', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي — §6 موازنة المواد وسماحية الكابلات'],
            ['rule_id' => 'V-13',  'aliases' => 'D-13', 'kind' => 'validation', 'title' => 'كشف المرفقات المكررة — جزء تصاريح بلدي متوقف (الدفعة 22، المالك 2026-12-10)', 'formula' => 'عدم تكرار اسم الملف أو توقيع الحجم داخل الحزمة — جزء رقم تصريح بلدي المكرر صامت: RulesEngine::PERMIT_CHECKS_SILENCED (L-10)، والكود محفوظ للمرحلة 3', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'ضوابط تدقيق حزمة التسليم'],
            ['rule_id' => 'V-14',  'aliases' => 'D-14', 'kind' => 'validation', 'title' => 'تنبيه مهلة التنفيذ وغرامة التأخير (>60 يوماً)', 'formula' => 'أيام_التنفيذ = اليوم - تاريخ_التسليم ≤ 60 يوماً للأوامر المفتوحة', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي — §17 مدد التنفيذ والغرامات'],
            ['rule_id' => 'V-15',  'aliases' => 'D-15', 'kind' => 'validation', 'title' => 'قائمة تدقيق ما قبل إجراء 155 (23 مستنداً)', 'formula' => 'التحقق التلقائي من اكتمال المستندات المنطبقة من قائمة الـ 23 مستنداً', 'severity' => 'block_155', 'tier' => 'A', 'source_ref' => 'إجراء SEC-155 — قائمة التسليم الرسمية (23 مستنداً)'],
            ['rule_id' => 'V-16',  'aliases' => 'D-16,D-16B', 'kind' => 'validation', 'title' => 'مقارنة المنفذ مع UDS وتقرير 30% (إجراء 3-2-2)', 'formula' => 'بنود UDS المفقودة → سؤال Q-15 · وفارق القيمة >30% → تقرير فني وصلاحية 3-2-2', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'إجراء تعديل المقايسات (3-2-2) — الدليل الإرشادي'],

            // --- V-20..V-34: قواعد التحقق الجديدة المعتمدة (§3.1) ---
            ['rule_id' => 'V-20', 'aliases' => '', 'kind' => 'validation', 'title' => 'تصنيف مقاس الكابل 185 مم² (≤185 لا >185)', 'formula' => 'كابل 185 مم² يُصنَّف دائماً في بند «حتى ويشمل 185 مم²» (304010101 / 304010201) لا «أكبر من 185»', 'severity' => 'block_approve', 'tier' => 'A', 'source_ref' => 'ملحق شرح بنود العقد الموحد — بنود تمديد الكابلات 3040xxxxx'],
            ['rule_id' => 'V-21', 'aliases' => '', 'kind' => 'validation', 'title' => 'تطابق مقاس وجهد بند التمديد مع مادة الكابل في مواد الأمر (UDS + بيان المستودع)', 'formula' => 'كل بند تمديد 3040xxxxx يجب أن تقابله مادة كابل في صرفية SAP بنفس الجهد (LV/MV) والمقاس', 'severity' => 'block_approve', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي — ربط صرفية المواد ببنود التمديد §6'],
            ['rule_id' => 'V-22', 'aliases' => '', 'kind' => 'validation', 'title' => 'تطابق عدد نقاط اللحام (SP) بالرسم مع أطقم اللحام في مواد الأمر', 'formula' => 'إذا اختلف عدد SP في الكروكي عن عدد أطقم اللحام المصروفة ⇒ تنبيه للموظف يراجع (نقطة فيها أكتر من كابل؟ أطقم رجعت؟)؛ يرجع منع لو ظهر مصدر أو طلب المالك (الدفعة 29 b-5)', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'مواصفات MI PRO §3.1 — V-22'],
            ['rule_id' => 'V-23', 'aliases' => '', 'kind' => 'validation', 'title' => 'فارق أطوال الكابلات عن جدول الرسم خارج السماح (K-06)', 'formula' => '≤0.5م: «متطابق» · ≤tolerance(3%): «ضمن السماح، المعتمد: الجدول» (تنبيه) · >3%: «خارج السماح، يحتاج قرارًا» (يمنع الاعتماد). v2: مصدر تاني = جدول «تمديد» تحت الرسم (300 ← 304010102، 185 + 70 ← 304010101، 500 ← 304010202) قدام سطر الكابل المفوتر؛ بيمنع بس لو القراءة من المخطط الوحيد النشط للأمر، وإلا تنبيه؛ قرار V-23 قبل v2 ما بيسكّتش مصدر الجدول', 'severity' => 'block_approve', 'tier' => 'A', 'tolerance' => 0.0300, 'source_ref' => 'drawing_symbols_guide_v2:55 + مواصفات MI PRO §3.1 — V-23 وقرار المرحلة 0 رقم 6'],
            ['rule_id' => 'V-24', 'aliases' => '', 'kind' => 'validation', 'title' => 'تكافؤ نهايات الجهد المنخفض والمتوسط مع المغذيات والمسارات', 'formula' => 'نهايات LV = الأطراف الموصّلة بس (K-02) · نهايات MV متسقة مع المسارات والاختبارات (قرار المرحلة 0 رقم 1)', 'severity' => 'block_approve', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي — §5-2 و§5-4 (V-24)'],
            ['rule_id' => 'V-25', 'aliases' => '', 'kind' => 'validation', 'title' => 'اتساق أطوال الخنادق × عدد الكابلات مع إجمالي التمديد', 'formula' => 'Σ(طول_المقطع × عدد_الكابلات) في صفوف الحفرية ≈ مجموع التمديد ناقص السماحات', 'severity' => 'warning', 'tier' => 'B', 'tolerance' => 0.1500, 'source_ref' => 'الدليل الإرشادي — §6 و§9 اتساق الحفر والتمديد'],
            ['rule_id' => 'V-26', 'aliases' => '', 'kind' => 'validation', 'title' => 'مصدر السعر التعاقدي وعدم خلط سنوات العقود', 'formula' => 'كل بند يجب أن يُسعَّر من قائمة سنة عقد الأمر (2021 أو 2026)؛ أي سعر يدوي مخالف أو كود من سنة أخرى يُعلَّم ويمنع الاعتماد', 'severity' => 'block_approve', 'tier' => 'A', 'source_ref' => 'قوائم أسعار العقد الموحد 2021 و2026 (V-26)'],
            ['rule_id' => 'V-27', 'aliases' => '', 'kind' => 'validation', 'title' => 'منع تكرار البند أو ازدواج كود 2021 و2026 معاً', 'formula' => 'لا يجوز وجود نفس الكود مرتين أو وجود كود 2021 ومقابله في 2026 داخل نفس المقايسة', 'severity' => 'block_approve', 'tier' => 'A', 'source_ref' => 'جدول المطابقة الرسمي 2021↔2026 (V-27)'],
            ['rule_id' => 'V-28', 'aliases' => '', 'kind' => 'validation', 'title' => 'صلاحية الوحدات (EA/KIT أعداد صحيحة، وM/M2/M3 موجبة)', 'formula' => 'الوحدات العددية (EA/KIT/NO/SET/عدد) أعداد صحيحة موجبة، والأطوال والمساحات والحجوم > 0', 'severity' => 'block_approve', 'tier' => 'A', 'source_ref' => 'مواصفات وحدات القياس في العقد الموحد (V-28)'],
            ['rule_id' => 'V-29', 'aliases' => '', 'kind' => 'validation', 'title' => 'اكتمال حزم البنود المتلازمة (معدة ← قاعدة + تأريض + اختبارات)', 'formula' => 'محطة/RMU ← قاعدة خرسانية + تأريض · نهاية MV ← اختبارات VLF/PD · حفر إسفلتي ← إعادة سفلتة + تصريح', 'severity' => 'warning', 'tier' => 'B', 'source_ref' => 'الدليل الإرشادي — حزم التركيبات المتكاملة (V-29 + S-03)'],
            ['rule_id' => 'V-30', 'aliases' => '', 'kind' => 'validation', 'title' => 'منع البنود المتنافية حسب العقد ونوع الأمر', 'formula' => '306010005 لعقد 2026 فقط مقابل 306010004 لعقد 2021 · 306020008 لعقد 2021 فقط · لا تمديد LV (304010101) في أوامر 401/801', 'severity' => 'block_approve', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي للعقد الموحد + استثناء أوامر العدادات 401/801 (V-30)'],
            ['rule_id' => 'V-31', 'aliases' => '', 'kind' => 'validation', 'title' => 'المرتجع المتوقع غير المسجل (المخطط − المنفذ > 0)', 'formula' => 'إذا تجاوزت الكمية المصروفة/المخططة المنفذ الفعلي دون تسجيل مرتجع في SAP يُمنع التسليم 155', 'severity' => 'block_155', 'tier' => 'B', 'source_ref' => 'ضوابط إغلاق المواد وموازنة المستودع (V-31)'],
            ['rule_id' => 'V-32', 'aliases' => '', 'kind' => 'validation', 'title' => 'نسبة الاستشاري إلى المقاول مقابل المتوسط التاريخي لنوع الأمر', 'formula' => 'مقارنة (إجمالي_الاستشاري / إجمالي_المقاول) بمتوسط type_stats لنوع الأمر', 'severity' => 'warning', 'tier' => 'C', 'tolerance' => 0.3500, 'source_ref' => 'إحصاءات الشهادات التاريخية type_stats (V-32)'],
            ['rule_id' => 'V-33', 'aliases' => '', 'kind' => 'validation', 'title' => 'اكتمال المستندات الأساسية الإلزامية قبل التسليم 155', 'formula' => 'وجود أزبلت — صرفية SAP مش مستند ناقص قبل 155 (الدفعة 32 G2، البند 5: اختيارية لما تيجي، ونقصها معلومة D-02B بس) — جزء «تصاريح الحفر (بلدي) مع وجود حفر إسفلتي» صامت: RulesEngine::PERMIT_CHECKS_SILENCED (الدفعة 22، المالك 2026-12-10، L-10)، والكود محفوظ للمرحلة 3', 'severity' => 'block_155', 'tier' => 'A', 'source_ref' => 'قائمة تدقيق ما قبل 155 (V-33 → D-15)'],
            ['rule_id' => 'V-34', 'aliases' => '', 'kind' => 'validation', 'title' => 'اتساق عداد المستندات النشطة مع الحذف الناعم', 'formula' => 'المستند المحذوف يُحفظ في الأرشيف (deleted_at) والعدادات تحتسب المستندات النشطة فقط', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'حوكمة الحذف الناعم وسجل الأرشيف (V-34)'],
            ['rule_id' => 'V-35', 'aliases' => '', 'kind' => 'validation', 'title' => 'حماية شذوذ الكميات (منع تسرّب كود بند/مادة ككمية)', 'formula' => 'رفض تلقائي لأي كمية ≥ 1,000,000 أو تطابق نمط كود 7–9 أرقام (مثل 305010953 / 8121008) أو تتجاوز الحدود الهندسية', 'severity' => 'block_approve', 'tier' => 'A', 'source_ref' => 'مواصفات MI PRO — قاعدة حماية الكميات V-35 (AC-12)'],
            ['rule_id' => 'V-38', 'aliases' => '', 'kind' => 'validation', 'title' => 'إجابة سؤال موقع على بند غير بند السؤال لسنة العقد', 'formula' => 'لكل إجابة «نعم» ولكل صف مقايسة مملوك لسؤال: الكود = كود السؤال في site_questions لسنة عقد الأمر، وإلا تنبيه ومعاه الكود الصحيح', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'جدول أسئلة الموقع (site_questions) + سنة عقد الأمر — قرار المالك RN-015 (النظام يمسك أخطاء المستخدم)'],
            ['rule_id' => 'V-39', 'aliases' => '', 'kind' => 'validation', 'title' => 'إجابة سؤال موقع وصف حفر آلي على نفس البند (الكميتين بيتجمعوا)', 'formula' => 'لكل بند في الأمر عليه صف مملوك لإجابة سؤال موقع (أسئلة الموقع (Q-xx)) وصف مولّد من قواعد الحفريات (توليد آلي بقواعد الحفريات …): الكميتين بيتجمعوا في المقايسة ⇒ تنبيه مراجعة (احتمال فوترة مزدوجة)، مش منع', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'صفوف مقايسة الأمر نفسه (source_ref) — إجابة السؤال ما بتتبناش ولا بتأرشف صف الحفر الآلي (TrenchCalcEngine::syncSiteAnswerBoqRow، ملاحظة المراجعة 1 على migration 013)'],
            // V-40 / V-41 proposed (RN-029/030, RN-032) — the next free numbers
            // V-43 (RN-038 §التطبيق 2, migration 042): info on the drawing's network of ends, shown beside the drawing comparison
            // (DrawingCompare::networkEnds) — never blocks, never changes a quantity
            ['rule_id' => 'V-43', 'aliases' => 'RN-038', 'kind' => 'validation', 'title' => 'نهايات الجهد المنخفض من شبكة المخطط: الأطراف الموصّلة بس', 'formula' => 'من شبكة أطراف المخطط (قارئ المخطط، lv_ends_by_size): 305010301 = أطراف كابلات 70 / 185 الموصّلة بمعدة (طرف الكبينة)، وطرف المشترك مستبعد «نهاية طرف المشترك مستبعدة — تُصرف على أمر تركيب العدادات» · 305010302 = أطراف مغذيات 300 الموصّلة بمعدة، والطرف اللي من غير معدة على الرسم B (ما بيتحسبش وما بيتشالش) ⇒ المتوقع من الموصّل للموصّل + غير المحسوم · مقابل بنود المقايسة: معلومة بس، ما بتمنعش وما بتغيّرش كمية', 'severity' => 'info', 'tier' => 'B', 'source_ref' => 'RN-038 (قرار المالك 2026-12-07 03:06) + MASTER_PROMPT §4-أ خطوة 5 (قرار المالك 2026-12-08) + RN-047 (كاشف الكبائن في القارئ)'],
            ['rule_id' => 'V-42', 'aliases' => '', 'kind' => 'validation', 'title' => 'مادة مصروفة من غير بند تنفيذها', 'formula' => 'معدة أرضية صافي صرفها > 0 ← قاعدة وتركيب بعدد المصروف (بنود الاستبدال تغطي) + تأريض + رفع مساحي · كابل مصروف ← بند تمديده ⇒ منع، ويقفله قرار مسجل لكل بند «V-42:<البند>»', 'severity' => 'block_approve', 'tier' => 'A', 'source_ref' => 'RN-039 F-10 + قرار المالك B-007 (2026-12-08) — أوصاف دليل المواد وأكواد قائمة أسعار العقد'],
            ['rule_id' => 'V-44', 'aliases' => '', 'kind' => 'validation', 'title' => 'صفوف حفر من ملف مراجعة مش معتمد للمراجعة الهندسية أو مقاطع B برّه الحساب', 'formula' => 'صفوف الحفر اللي source_ref بتاعها آخره «#not-ready» (العدد والطول) + الصفوف اللي calc_excluded = 1 (مقاطع B: مكرر / مش Confirmed / القارئ شاكك فيه، العدد والطول) ⇒ تنبيه، مش منع', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'ملف مراجعة مقاطع الكروكي (ready_for_engineering_review / duplicates / status / doubt) — مراجعة commit 6530b48 MEDIUM 2'],
            ['rule_id' => 'V-45', 'aliases' => '', 'kind' => 'validation', 'title' => 'البند مش في قائمة 2021 — اختار بند 2021 المقابل يدوياً', 'formula' => 'أمر سنة أسعاره 2021 وفيه بند، وبند الكتالوج بتاعه (contract_item_id، أو الكود حسب سنة 2021) price_2021 IS NULL ⇒ منع (ممنوع سعر 2026 تلقائي على أمر 2021)', 'severity' => 'block_approve', 'tier' => 'A', 'source_ref' => 'قرار المراجع RN-041 §3 (الـ 3 مرشحين لسعر 2021) + PriceList212.csv = قائمة 2021 الوحيدة (docs/reports/missing_price2021.md)'],
            ['rule_id' => 'V-46', 'aliases' => '', 'kind' => 'validation', 'title' => 'يحتاج إعادة استخراج من المخطط', 'formula' => 'الأمر فيه صف حفر created_at < 2026-12-06 09:05:41 (أول commit 4eb3f22 — كود أقدم من git) ⇒ تنبيه، والأمر ما بيتعادش حسابه في scripts/recalc_all.php (أرقامه تفضل زي ما هي) لحد إعادة الاستخراج من المخطط الأحدث · ماعدا الأوامر المستثناة بالنص (TrenchCalcEngine::PRE_GIT_CUTOFF_CARVE_OUT: 252065378 / 252107706) — دول بيتحسبوا ومفيش عليهم V-46', 'severity' => 'warning', 'tier' => 'B', 'source_ref' => 'قرار المراجع RN-059 §1 («(B) في عملي») (docs/reviewer/RN-059_BATCH1_GATE_AND_252113059.md) + docs/reports/recalc_batch1_audit.md §2'],
            // v2 (migration 039): R-04 (owner decision 1 on plan B2) — a reviewed / approved / owner-decision line is kept the same
            // way as a hand edit; ق-و — a contract-year change re-codes / re-prices a kept line, its quantity stays
            ['rule_id' => 'V-47', 'aliases' => '', 'kind' => 'validation', 'title' => 'بند معدّل يدوياً أو متراجع والمحرك بيحسبه بقيمة تانية (اليدوي / المراجعة تحكم)', 'formula' => 'صف مقايسة مولّد من صفوف الحفر عدّل المستخدم كميته أو سعره (audit boq.item_edited) أو راجعه / اعتمده (user_reviewed / approved_locked / owner_decision — R-04) ⇒ إعادة الحساب ما بتغيروش؛ ولو قيمة المحرك (الكمية 3 منازل / السعر 2) مختلفة ⇒ تنبيه، مش منع · تغيير سنة العقد (ق-و): الكود والسعر بيتبعوا سنة عقد الأمر والكمية (اليدوية / المتراجعة) بتفضل ⇒ تنبيه بالتغيير', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'قرار المالك RN-050 (جدول «مين بيتحدّث تلقائياً»: تعديل يدوي — اليدوي يحكم) + مراجعة بوابة الدفعة 1 (M3) + قرار المالك 1 على خطة ب2 R-04 (docs/B2_ENGINE_FIXES_SPEC_2026-12-08.md) + ق-و (docs/owner_requests_register_2026-12-09.md P14)'],
            // B2 item 7 rule B (owner 2026-12-08 «اعتمد السبعة»), migration 039
            ['rule_id' => 'V-48', 'aliases' => 'asbuilt_source', 'kind' => 'validation', 'title' => 'مصدر المنفذ لبنود الكابل والأطقم (قائمة مواد الحزمة)', 'formula' => 'بند تمديد كابل 304* أو طقم 305* = «الكمية المنفذة / Actual Quantity» لمادته في «قائمة المواد (Material List)» بالحزمة × معامل الربط، من غير سماحية (PackageMaterialList من نص الـ OCR المخزن) ⇒ مفيش قائمة مقروءة: البند محسوب مؤقتاً من صافي المواد (المصروف / المخطط) + تنبيه · القائمة موجودة والمادة مش فيها أو فيها برقمين مختلفين: البند ما بيتحسبش + تنبيه · تنبيه، مش منع', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'محرك المالك المرجعي ADR-154 (D:\\Deskt\\mq-whsource docs/DECISION_LOG.md:1150-1153، app/asbuilt_rules.py:372-379) + الحزم المعتمدة الـ 23 (docs/references/material-item-evidence.md «No allowance») + docs/knowledge_harvest_other_projects_2026-12-09.md #1'],
            ['rule_id' => 'V-49', 'aliases' => 'ADR-020', 'kind' => 'validation', 'title' => 'كابل غير مخطط: بند تمديده ما بيتحسبش', 'formula' => 'مادة كابل كميتها المخططة 0 (قائمة مواد الحزمة، أو PLANNED المخزن لو مفيش قائمة) ⇒ بند التمديد 304* ما بيتحسبش حتى لو اتنفذ · الوصلات والنهايات 305* غير المخططة بتتحسب · تنبيه، مش منع', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'محرك المالك المرجعي ADR-020 بتعديل 2026-11-25 (D:\\Deskt\\mq-whsource engine/rules.py:244-249، docs/DECISION_LOG.md:98-103): 252062016 (كابل 70/185 منفذ 25 مخطط 0 مش في البيان المعتمد) و252017451 (8121150 مخطط 0 منفذ 7 ⇒ 305020102 = 7)'],
            // team prices task 1 (migration 061, renumbered from the team branch's V-48: V-48 / V-49 are the as-built rules of 055)
            ['rule_id' => 'V-58', 'aliases' => '', 'kind' => 'validation', 'title' => 'بند من عقد 2021 ملغي في عقد 2026', 'formula' => 'أمر سنة أسعاره 2026 وفيه سطر بنده (contract_item_id، أو الكود حسب سنة 2026) بند 2021 ملغي من عقد 2026 (contract_items.cancelled_in_2026 = 1 / CatalogRepository::isCancelledIn2026)، أو كوده من الـ 77 كود الملغية ⇒ تنبيه (البند ملهوش سعر 2026)، مش منع · رقم معاد استخدامه في 2026 لبند تاني (201040003 / 206000003 / 707000001 / 707000002 / 707000007) بند 2026 سليم', 'severity' => 'warning', 'tier' => 'B', 'source_ref' => '«المقارنة» في 2026_حساب كميات عقد 2026 النهائي.xlsx (العمود A: ولا كود من الـ 82) + UDSMtrlMnl2026D.xlsx «بنود عمل ملغية من العقد» (82 صف: 77 ملغي + 5 رقمهم مستخدم لبند تاني) + HORUS ADR-125 (uds_cancelled_items.json) — migration 061'],
            // team prices task 2 (renumbered from the team branch's V-49): the 20 «do not use with» pairs of the official 2021 annex (ADR-223), per edition
            ['rule_id' => 'V-59', 'aliases' => '', 'kind' => 'validation', 'title' => 'بنود الملحق التفصيلي بيقول ما تتستخدمش مع بعض', 'formula' => 'بند وبند تاني على نفس الأمر من أزواج الملحق التفصيلي 2021 (20 زوج: 305010401/402 و506000003/004 و305010501/502 و305020503 مع التركيب الجديد 501، و401000008/009 مع 501 لـ 2021 بس، و504020001 مع إزالة الصناديق 50401، و306020001/002/004 مع 301010308، و601000003/004/010 مع 601000001، و601000007/008/009 مع 601000001/002، و401000004 مع 401000001/002 لـ 2021 بس) حسب سنة عقد الأمر (CatalogRepository::ANNEX_EXCLUSION_PAIRS) ⇒ تنبيه «خطر خصم — راجع»، مش منع ولا تغيير رقم · الزوجين 306020001 و306020002 مع 301010308: نموذج حساب الكميات الرسمي (O53) و4 بيانات معتمدة بيجمعوهم (L-21، 2026-12-11) ⇒ معلومة «اتأكد إن مساحة البلاط مش في أساس النسبة» بس', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => '2021_الملحق التفصيلي لشرح بنود العقد الموحد.xlsx «الملف الشامل» العمود H + «المقارنة» في 2026_حساب كميات عقد 2026 النهائي.xlsx + HORUS ADR-223 (database/data/annex_exclusion_pairs_2026-12-09.json)'],
            // batch 27: the owner's guide v2 (docs/drawing_symbols_guide_v2_2026-12-10.md) — review warnings, never blockers, no money
            ['rule_id' => 'V-60', 'aliases' => '', 'kind' => 'validation', 'title' => 'سحب CP ≥ 100 م: راجع (سحب بماسورة قائمة ولا ثقب أفقي؟)', 'formula' => 'أكبر مجموع علامات CP (سحب كابل في ماسورة قائمة، من غير حفر) في مستند واحد من مستندات الأمر النشطة (أحدث قراءة لكل مستند، OcrService::sketchItems) ≥ 100 م ⇒ تنبيه مراجعة، مش منع، ومفيش فلوس · CP مش حفر وما بيتحسبش حفر', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'دليل رموز المخطط v2 (مرجع المالك 2026-12-10) ص1 §1 صف CP — docs/drawing_symbols_guide_v2_2026-12-10.md:29'],
            ['rule_id' => 'V-61', 'aliases' => '', 'kind' => 'validation', 'title' => 'مربعات لحام أكتر من 3 على الأمر', 'formula' => 'عدد مربعات اللحام على الأمر (wo_trench_boxes، migration 074) > 3 ⇒ تنبيه، مش منع، ومفيش فلوس', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'دليل رموز المخطط v2 (مرجع المالك 2026-12-10) ص3 §4 «مربعات اللحام (حد أقصى 3)» — docs/drawing_symbols_guide_v2_2026-12-10.md:74'],
            // batch 31 (review M4): the table printed under a SCANNED sketch (OcrService::scannedTableBase / scannedTableReview) —
            // its own codes, not V-55 (SketchChecks' labels-vs-table warning, migration 046); no rules row is written (no migration)
            ['rule_id' => 'V-62', 'aliases' => '', 'kind' => 'validation', 'title' => 'جدول الحفر تحت الكروكي الممسوح وعلامات الرسم مختلفين: راجع', 'formula' => 'جدول الحفر المطبوع تحت الكروكي الممسوح هو الأساس (صفحة بصفحة): مجموع علامات الصفحة قصاد جدولها — لحد 0.5 م متطابق، لحد 2% المعتمد الجدول، وفوق كده «راجع» ⇒ مانع لحد قرار · لوحة فيها علامات من غير جدول، أو جدول فاضي والعلامات فيها أطوال ⇒ العلامات هي الأساس و«راجع» ⇒ مانع', 'severity' => 'block_approve', 'tier' => 'A', 'source_ref' => 'دليل رموز المخطط v2 (مرجع المالك 2026-12-10) ص1 «الجدول هو الأساس» + ص3 س93–95 السماحات — مذكرة تصميم المنسّق docs/design_A2_C_D_exit_test_2026-12-11.md §D (2026-12-11)'],
            ['rule_id' => 'V-64', 'aliases' => '', 'kind' => 'validation', 'title' => 'عدد الكابلات في صفوف الحفر قصاد جدول التمديد تحت الكروكي', 'formula' => 'Σ «داخل الحفر» (كابلات الجهد المنخفض) = Σ «حفرية» بالسحب ±0.5 م ⇒ كل مقطع فيه كابل واحد (صف من غير علامة = 1) · غير كده سؤال لكل صف «كام كابل جهد منخفض في المقطع ده؟» (مفيش رقم افتراضي) · بعد الإجابات Σ(الطول × العدد) + السحب × عدده = داخل الحفر ±0.5 م، وإلا تحذير بالفرق بالمتر، مش منع، ومفيش بند للسحب', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'مذكرة تصميم G5 / G6 docs/design_G5_G6_cable_count_2026-12-11_ultra-side.md §2 + قرار المنسّق §7-أ-1 (2026-12-11)'],
            ['rule_id' => 'V-63', 'aliases' => '', 'kind' => 'validation', 'title' => 'خانات في جدول الحفر / التمديد تحت الكروكي ما اتقراتش: أدخلها', 'formula' => 'خانة حفر مش متأكد منها (القارئين مختلفين) أو عمود عنوانه ما اتقراش أو مقاس تمديد الإضافي + داخل الحفر ≠ الإجمالي ⇒ الخانة فاضية (من غير رقم) وتنبيه، مش منع', 'severity' => 'warning', 'tier' => 'A', 'source_ref' => 'مذكرة تصميم المنسّق docs/design_A2_C_D_exit_test_2026-12-11.md §D (2026-12-11) + دليل رموز المخطط v2 ص3 ضابط 2'],
            ['rule_id' => 'V-12D', 'aliases' => 'D-12D', 'kind' => 'validation', 'title' => 'بند بديل لنفس الطقم على الأمر بكمية تانية', 'formula' => 'مادة مصروفة بندها (جدول ربط المواد ثم خريطة الأكواد) له بديل لنفس الطقم على الأمر (SmartSuggestionEngine::REPLACEMENT_SETS: 305020405 ↔ 305020407 — مش عائلة أكواد) والبند نفسه مش على الأمر ⇒ البند ما بيتقترحش فوق البديل، ولو كمية المادة ≠ كمية البديل ⇒ تنبيه بالفرق، مش منع', 'severity' => 'warning', 'tier' => 'B', 'source_ref' => 'قرار المالك 2026-12-08 «اعتمد السبعة» — خطة ب2 البند 7 القاعدة B (docs/B2_ENGINE_FIXES_SPEC_2026-12-08.md)'],

            // --- S-01..S-12: مصادر محرك الاقتراحات الذكية (§4.3) ---
            ['rule_id' => 'S-01', 'aliases' => '', 'kind' => 'suggestion', 'title' => 'اقتراح بنود الأعمال من مواد الأمر (الجدول الرسمي + MAT_GROUP)', 'formula' => 'ربط أكواد مواد SAP ومجموعات MAT_GROUP ببنود العقد الموحد المقابلة', 'severity' => 'info', 'tier' => 'B', 'source_ref' => 'جدول ربط مواد SAP ببنود العقد الموحد (S-01)'],
            ['rule_id' => 'S-02', 'aliases' => '', 'kind' => 'suggestion', 'title' => 'الاقتراح العكسي للمواد الناقصة من بنود بيان الأعمال', 'formula' => 'لكل بند منفذ في BOQ بدون مادة مقابلة في SAP → اقتراح فحص صرف المادة', 'severity' => 'info', 'tier' => 'B', 'source_ref' => 'موازنة المواد العكسية BOQ→SAP (S-02)'],
            ['rule_id' => 'S-03', 'aliases' => '', 'kind' => 'suggestion', 'title' => 'اقتراح حزم البنود المتلازمة (V-29)', 'formula' => 'معدة (محطة/RMU/كبينة) ← قاعدة + تأريض + اختبار + رفع مساحي GIS · VLF/PD (M2، استرشادية): بس مع كابل متوسط ثلاثي القلب، وPD = VLF = عدد المسارات المختبرة، وإلا الكمية فاضية وسؤال الموقع', 'severity' => 'info', 'tier' => 'B', 'source_ref' => 'الدليل الإرشادي — حزم التركيبات (S-03) + M2 (docs/supplementary_rules_derivation_2026-12-09.md §5)'],
            ['rule_id' => 'S-04', 'aliases' => '', 'kind' => 'suggestion', 'title' => 'قالب نوع الأمر من الأرشيف التاريخي (تكرار ≥70%)', 'formula' => 'البنود المتكررة بنسبة ≥70% في type_stats لنفس نوع الأمر (عينة <5 تحمل شارة «عينة صغيرة»)', 'severity' => 'info', 'tier' => 'C', 'source_ref' => 'أرشيف الشهادات المنفذة type_stats (S-04)'],
            ['rule_id' => 'S-05', 'aliases' => '', 'kind' => 'suggestion', 'title' => 'اختبارات المختبر من سطح الحفر (L1 / L2 / L3)', 'formula' => 'TrenchCalcEngine::labTestsExpected · L1 (مقترحة، 18/19): ترابي/بلاط من غير إسفلت ← 307020003 = 1؛ إسفلت ≤ 100.4 م ← 307010005 = 2، و307020001 = 1، و307040001 = 1، و307020002 = 1 مع بلاط سيراميك 306020005 · L3 (استرشادية): إسفلت أكبر ← 307010005 = 2 × ceil(إسفلت/200) · L2 (استرشادية): 307040002 = 307040003 = 307040001 · شهادة المختبر PDF (LAB_CERT) فئة B بتغلب', 'severity' => 'info', 'tier' => 'B', 'source_ref' => '19 شهادة معتمدة — docs/supplementary_rules_derivation_2026-12-09.md §3'],
            ['rule_id' => 'S-06', 'aliases' => '', 'kind' => 'suggestion', 'title' => 'الرفع المساحي GIS حسب طول المسار والمعدات', 'formula' => 'تقدير بند الرفع المساحي GIS (310000010 / مقابل 2021) عند وجود حفريات أو محطات', 'severity' => 'info', 'tier' => 'B', 'source_ref' => 'متطلبات إجراء 222 GIS قبل 155 (S-06)'],
            ['rule_id' => 'S-07', 'aliases' => '', 'kind' => 'suggestion', 'title' => 'تصاريح العمل 309010515 (2026: 308010515): حسب النوع وسطح الحفر (اقتراح استرشادي)', 'formula' => 'P1 (اقتراح استرشادي، المستخدم بيعدّله؛ الكمية = عمليات العزل وإطلاق التيار، RN-030 تصحيح 02:08): أنواع جهد متوسط بس 0؛ ج.منخفض من غير حفر 1؛ ترابي/بلاط 2؛ إسفلت 4 (402 + إسفلت = 5، استرشادية) · 430 والباقي سؤال Q-01 · P2 (عدد تصاريح بلدي المقروءة) اتشال من الحساب (المالك 2026-12-10، L-09) · السطر اليدوي ما بيتلمسش', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'P1 حسب نوع الأمر وسطح الحفر (S-07) — 19 شهادة معتمدة، docs/supplementary_rules_derivation_2026-12-09.md §4 (من غير تصاريح بلدي، L-10)'],
            ['rule_id' => 'S-08', 'aliases' => '', 'kind' => 'suggestion', 'title' => 'تحويل بنود UDS غير المنفذة (D-16) إلى سؤال موقع Q-15', 'formula' => 'لكل بند في مقايسة UDS غير موجود بالمنفذ → سؤال «هل نُفِّذ بند UDS؟» (فئة D)', 'severity' => 'info', 'tier' => 'D', 'source_ref' => 'مقايسة UDS التقديرية (D-16 / S-08)'],
            ['rule_id' => 'S-09', 'aliases' => '', 'kind' => 'suggestion', 'title' => 'بنود إعادة الأوضاع من طبقة الشارع بصفوف الحفرية', 'formula' => 'اشتقاق 306010001 / 306010004 / 306010005 / 306020003 تلقائياً من طبقة الشارع', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'الدليل الإرشادي — §9-3 و§9-6 (S-09)'],
            ['rule_id' => 'S-10', 'aliases' => '', 'kind' => 'suggestion', 'title' => 'مواسير العبور والاحتياط من رموز 9X5P / 9X6P بالكروكي', 'formula' => 'استخراج كميات مواسير 9X5P/9X6P من نص الكروكي المتجه', 'severity' => 'info', 'tier' => 'A', 'source_ref' => 'دليل رموز الأزبلت SEC (S-10)'],
            ['rule_id' => 'S-11', 'aliases' => '', 'kind' => 'suggestion', 'title' => 'الوصلة الانتقالية عند وجود مادة 8121156 أو مقاسين على نفس المسار', 'formula' => 'كود 8121156 أو وجود مقاسي كابل مختلفين (مثل 300 و500 مم²) ⇒ اقتراح بند وصلة انتقالية 305020201', 'severity' => 'info', 'tier' => 'B', 'source_ref' => 'سجل المواد SEC + حالة أمر 252065378 (S-11)'],
            ['rule_id' => 'S-12', 'aliases' => '', 'kind' => 'suggestion', 'title' => 'اقتراح سطر مرتجع مستودع عند (المخطط − المنفذ > 0)', 'formula' => 'مقارنة الكمية المصروفة بالمنفذ واقتراح الكمية المطلوب إرجاعها في تبويب المواد', 'severity' => 'info', 'tier' => 'B', 'source_ref' => 'موازنة المواد وإجراءات المستودع SEC (S-12)'],
            ['rule_id' => 'S-13', 'aliases' => 'D1,RN-019', 'kind' => 'suggestion', 'title' => 'ماسورة حماية الكابل على الجدار 505020002 لصناديق العدادات (D1)', 'formula' => '505020002 (م) = صناديق جديدة (501010001..005) + صناديق إزاحة (503010001/503010003) + اللوبات · مقترحة (فرع الإزاحة استرشادي) · Q-06 بيتجاوب منها', 'severity' => 'info', 'tier' => 'B', 'source_ref' => 'RN-019 + 19 شهادة معتمدة (5/7 بالظبط، 7/7 جوه السماحية) — docs/supplementary_rules_derivation_2026-12-09.md §6'],
            ['rule_id' => 'S-14', 'aliases' => '', 'kind' => 'suggestion', 'title' => 'بند صندوق العداد من خانات صندوق الـ S.L.D (اقتراح بس)', 'formula' => 'صندوق على الـ S.L.D بعلامة × (جديد): أربع خانات ← 501010005؛ أربع خانات فيها 3 عدادات ← 501010004؛ عداد CT ← 501010002 · السهم (قائم) أو خانات تانية ⇒ مفيش اقتراح · الكمية = عدد الصناديق في المستند (أحدث قراءة لكل مستند، ومستندين ما بيتجمعوش) · فئة C، اقتراح بس بضغطة، والتجهيز الآلي ما بيضيفوش · المصدر = خانة الصندوق على الرسم (عنصر «SLD_BOX:»)', 'severity' => 'info', 'tier' => 'C', 'source_ref' => 'دليل رموز المخطط v2 (مرجع المالك 2026-12-10) ص2 §2 «أكواد صناديق S.L.D» — docs/drawing_symbols_guide_v2_2026-12-10.md:50'],

            // --- G-01..G-03: بوابات الحوكمة ---
            ['rule_id' => 'G-01', 'aliases' => 'D-09', 'kind' => 'gate', 'title' => 'بوابة التأكيد البشري الإلزامية (D-09)', 'formula' => 'يُمنع انتقال أي أمر للاعتماد أو الإصدار المعتمد ما دام به أي بند بحالة auto_extracted غير مؤكد بشرياً', 'severity' => 'block_approve', 'tier' => 'A', 'source_ref' => 'مبدأ الحوكمة الأساسي — بوابة D-09'],
            ['rule_id' => 'G-02', 'aliases' => '3-2-2', 'kind' => 'gate', 'title' => 'صلاحيات الاعتماد وتعديل المقايسات (3-2-2 + RBAC)', 'formula' => 'المهندس يُجهّز ويؤكد · المراجع يحسم V · المعتمد يعتمد ضمن 3-2-2 · مالك القواعد وحده يعدّل سجل القواعد', 'severity' => 'block_approve', 'tier' => 'A', 'source_ref' => 'إجراء صلاحيات الاعتماد SEC (3-2-2) ومصفوفة RBAC'],
            ['rule_id' => 'G-03', 'aliases' => 'LOCK', 'kind' => 'gate', 'title' => 'قفل الإصدار المعتمد والحذف الناعم المحمي', 'formula' => 'لا تعديل أو حذف لأمر له إصدار معتمد؛ أي تعديل يتطلب فتح إصدار جديد مع بقاء السابق محفوظاً', 'severity' => 'block_approve', 'tier' => 'A', 'source_ref' => 'حوكمة الإصدارات والحذف الناعم (§8)'],
            ['rule_id' => 'G-154', 'aliases' => '', 'kind' => 'gate', 'title' => 'قدسية كميات الأزبلت والمستودع ووسم «مورد خارجي» للأسعار غير التعاقدية', 'formula' => 'لا تُقترح أو تُختلق كميات مواد منفذة آلياً؛ الأسعار من ملفات عقد المستخدم فقط وغير التعاقدي يُوسم «مورد خارجي» ولا تحصيل بلا سند SEC', 'severity' => 'block_approve', 'tier' => 'A', 'source_ref' => 'ضوابط النزاهة والشفافية G-154'],
        ];
    }
}
