<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use Throwable;

final class WorkOrderRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Returns counter card totals. When a search query is active, counts
     * reflect matching work orders so the cards always match the table.
     *
     * @return array{all:int,review:int,ready:int,approved:int}
     */
    public function getCounts(string $search = ''): array
    {
        $search = trim($search);

        if ($search === '') {
            $sql = "
                SELECT
                    COUNT(*) AS all_count,
                    COALESCE(SUM(CASE WHEN status = 'review' THEN 1 ELSE 0 END), 0) AS review_count,
                    COALESCE(SUM(CASE WHEN status = 'ready' THEN 1 ELSE 0 END), 0) AS ready_count,
                    COALESCE(SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END), 0) AS approved_count
                FROM work_orders
                WHERE deleted_at IS NULL
            ";
            $stmt = $this->pdo->query($sql);
            $row = $stmt->fetch();
        } else {
            $like = '%' . $search . '%';
            $sql = "
                SELECT
                    COUNT(*) AS all_count,
                    COALESCE(SUM(CASE WHEN status = 'review' THEN 1 ELSE 0 END), 0) AS review_count,
                    COALESCE(SUM(CASE WHEN status = 'ready' THEN 1 ELSE 0 END), 0) AS ready_count,
                    COALESCE(SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END), 0) AS approved_count
                FROM work_orders
                WHERE deleted_at IS NULL
                  AND (wo_number LIKE :q1
                   OR wo_type LIKE :q2
                   OR location LIKE :q3
                   OR contract_no LIKE :q4)
            ";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':q1' => $like,
                ':q2' => $like,
                ':q3' => $like,
                ':q4' => $like,
            ]);
            $row = $stmt->fetch();
        }

        return [
            'all'      => (int)($row['all_count'] ?? 0),
            'review'   => (int)($row['review_count'] ?? 0),
            'ready'    => (int)($row['ready_count'] ?? 0),
            'approved' => (int)($row['approved_count'] ?? 0),
        ];
    }

    /**
     * Paginated list of work orders for fast rendering with hundreds/thousands of orders.
     *
     * @return array{items:array<int,array<string,mixed>>,total:int,page:int,pages:int,per_page:int}
     */
    public function listPaginated(string $search = '', string $status = '', int $page = 1, int $perPage = 50, string $priceYear = '', string $stage = '', bool $onlyStarred = false): array
    {
        $search = trim($search);
        $hasSearch = $search !== '';
        $hasStatus = in_array($status, Helpers::allowedStatuses(), true);
        $hasPriceYear = in_array($priceYear, ['2026', '2021'], true);
        $page = max(1, $page);
        $perPage = max(10, min(200, $perPage));

        $clauses = ['wo.deleted_at IS NULL'];
        $params = [];
        if ($onlyStarred) {
            $clauses[] = 'wo.is_starred = 1';
        }
        if ($hasSearch) {
            $like = '%' . $search . '%';
            $clauses[] = '(wo.wo_number LIKE :q1 OR wo.wo_type LIKE :q2 OR wo.location LIKE :q3 OR wo.contract_no LIKE :q4 OR wo.project_name LIKE :q5)';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
        }
        if ($hasStatus) {
            $clauses[] = 'wo.status = :status';
            $params[':status'] = $status;
        }
        if ($hasPriceYear) {
            if ($priceYear === '2021') {
                $clauses[] = "(wo.price_year = 2021 OR wo.contract_no IN ('4400014765', '4400008652'))";
            } else {
                $clauses[] = "(COALESCE(wo.price_year, 2026) = 2026 AND wo.contract_no NOT IN ('4400014765', '4400008652'))";
            }
        }
        if ($stage !== '') {
            if ($stage === 'no_docs') {
                $clauses[] = '(SELECT COUNT(*) FROM wo_documents d WHERE d.work_order_id = wo.id AND d.deleted_at IS NULL) = 0';
            } elseif ($stage === 'prep') {
                $clauses[] = '(SELECT COUNT(*) FROM wo_documents d WHERE d.work_order_id = wo.id AND d.deleted_at IS NULL) > 0 AND (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id) = 0';
            } elseif ($stage === 'review_boq') {
                $clauses[] = "wo.status = 'review' AND (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id) > 0";
            } elseif ($stage === 'certified') {
                $clauses[] = "EXISTS (SELECT 1 FROM wo_financial_lifecycle lc WHERE lc.work_order_id = wo.id AND lc.collection_status IN ('certified','invoiced','partially_collected'))";
            } elseif ($stage === 'collected') {
                $clauses[] = "EXISTS (SELECT 1 FROM wo_financial_lifecycle lc WHERE lc.work_order_id = wo.id AND lc.collection_status = 'collected')";
            } elseif ($stage === 'alerts') {
                $clauses[] = "(EXISTS (SELECT 1 FROM wo_warnings w WHERE w.work_order_id = wo.id AND w.severity = 'error') OR (wo.delivery_date IS NOT NULL AND wo.status <> 'approved' AND DATEDIFF(CURDATE(), wo.delivery_date) > 60))";
            }
        }
        $where = $clauses !== [] ? (' WHERE ' . implode(' AND ', $clauses)) : '';

        $cStmt = $this->pdo->prepare('SELECT COUNT(*) FROM work_orders wo' . $where);
        $cStmt->execute($params);
        $total = (int)$cStmt->fetchColumn();
        $pages = max(1, (int)ceil($total / $perPage));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * $perPage;

        $sql = "
            SELECT wo.*,
                   (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id) AS items_count,
                   (SELECT COUNT(*) FROM wo_documents d WHERE d.work_order_id = wo.id AND d.deleted_at IS NULL) AS docs_count,
                   (SELECT MAX(v.version_no) FROM wo_versions v WHERE v.work_order_id = wo.id) AS last_approved_version
            FROM work_orders wo
            {$where}
            ORDER BY wo.updated_at DESC, wo.id DESC
            LIMIT {$perPage} OFFSET {$offset}
        ";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return [
            'items'    => $stmt->fetchAll(),
            'total'    => $total,
            'page'     => $page,
            'pages'    => $pages,
            'per_page' => $perPage,
        ];
    }

    /**
     * Lists work orders filtered by optional search term and status.
     *
     * @return array<int, array<string, mixed>>
     */
    public function list(string $search = '', string $status = ''): array
    {
        $search = trim($search);
        $hasSearch = $search !== '';
        $hasStatus = in_array($status, Helpers::allowedStatuses(), true);

        $like = '%' . $search . '%';

        if ($hasSearch && $hasStatus) {
            $stmt = $this->pdo->prepare("
                SELECT wo.*,
                       (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id) AS items_count
                FROM work_orders wo
                WHERE (
                    wo.wo_number LIKE :q1
                    OR wo.wo_type LIKE :q2
                    OR wo.location LIKE :q3
                    OR wo.contract_no LIKE :q4
                )
                  AND wo.status = :status
                ORDER BY wo.updated_at DESC, wo.id DESC
            ");
            $stmt->execute([
                ':q1'     => $like,
                ':q2'     => $like,
                ':q3'     => $like,
                ':q4'     => $like,
                ':status' => $status,
            ]);
        } elseif ($hasSearch) {
            $stmt = $this->pdo->prepare("
                SELECT wo.*,
                       (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id) AS items_count
                FROM work_orders wo
                WHERE wo.wo_number LIKE :q1
                   OR wo.wo_type LIKE :q2
                   OR wo.location LIKE :q3
                   OR wo.contract_no LIKE :q4
                ORDER BY wo.updated_at DESC, wo.id DESC
            ");
            $stmt->execute([
                ':q1' => $like,
                ':q2' => $like,
                ':q3' => $like,
                ':q4' => $like,
            ]);
        } elseif ($hasStatus) {
            $stmt = $this->pdo->prepare("
                SELECT wo.*,
                       (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id) AS items_count
                FROM work_orders wo
                WHERE wo.status = :status
                ORDER BY wo.updated_at DESC, wo.id DESC
            ");
            $stmt->execute([':status' => $status]);
        } else {
            $stmt = $this->pdo->query("
                SELECT wo.*,
                       (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id) AS items_count
                FROM work_orders wo
                ORDER BY wo.updated_at DESC, wo.id DESC
            ");
        }

        return $stmt->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT wo.*,
                   u.name AS creator_name,
                   (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id) AS items_count
            FROM work_orders wo
            LEFT JOIN users u ON u.id = wo.created_by
            WHERE wo.id = :id AND wo.deleted_at IS NULL
            LIMIT 1
        ");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    public function existsByWoNumber(string $woNumber): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM work_orders WHERE wo_number = :wo_number AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([':wo_number' => $woNumber]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Phase 1: a work order is identified by (wo_number, wo_type, contract_no) — one number can carry several
     * OLAP jobs (e.g. 801 meter + 802 network). Exact match on every part given; when type/contract are not
     * known, the number alone identifies the order ONLY if exactly one live order carries it (else NULL = ambiguous,
     * never a guess).
     */
    public function findIdByKey(string $woNumber, string $woType = '', string $contractNo = ''): ?int
    {
        $sql = 'SELECT id FROM work_orders WHERE wo_number = :n AND deleted_at IS NULL';
        $params = [':n' => trim($woNumber)];
        if (trim($woType) !== '') {
            $sql .= ' AND wo_type = :t';
            $params[':t'] = trim($woType);
        }
        if (trim($contractNo) !== '') {
            $sql .= ' AND contract_no = :c';
            $params[':c'] = trim($contractNo);
        }
        $stmt = $this->pdo->prepare($sql . ' LIMIT 2');
        $stmt->execute($params);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return count($ids) === 1 ? (int)$ids[0] : null;
    }

    /** The single live order with this number whose type is not set yet ('' / «غير محدد»), else NULL. */
    public function findUntypedIdByNumber(string $woNumber): ?int
    {
        $stmt = $this->pdo->prepare("SELECT id FROM work_orders WHERE wo_number = :n AND deleted_at IS NULL AND (wo_type = '' OR wo_type = 'غير محدد') LIMIT 2");
        $stmt->execute([':n' => trim($woNumber)]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return count($ids) === 1 ? (int)$ids[0] : null;
    }

    public function existsByKey(string $woNumber, string $woType, string $contractNo): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM work_orders WHERE wo_number = :n AND wo_type = :t AND contract_no = :c AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([':n' => trim($woNumber), ':t' => trim($woType), ':c' => trim($contractNo)]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param array{wo_number:string,wo_type:string,contract_no:string,location:string} $data
     */
    public function create(array $data, int $userId): int
    {
        $this->pdo->beginTransaction();

        try {
            $priceYear = CatalogRepository::detectPriceYear($data);
            $stmt = $this->pdo->prepare("
                INSERT INTO work_orders (
                    wo_number,
                    wo_type,
                    contract_no,
                    price_year,
                    location,
                    status,
                    contractor_total,
                    consultant_total,
                    created_by
                ) VALUES (
                    :wo_number,
                    :wo_type,
                    :contract_no,
                    :price_year,
                    :location,
                    'review',
                    0.00,
                    0.00,
                    :created_by
                )
            ");

            $stmt->execute([
                ':wo_number'   => $data['wo_number'],
                ':wo_type'     => $data['wo_type'],
                ':contract_no' => $data['contract_no'],
                ':price_year'  => $priceYear,
                ':location'    => $data['location'],
                ':created_by'  => $userId,
            ]);

            $workOrderId = (int)$this->pdo->lastInsertId();

            $logStmt = $this->pdo->prepare("
                INSERT INTO wo_status_log (
                    work_order_id,
                    from_status,
                    to_status,
                    user_id,
                    note
                ) VALUES (
                    :work_order_id,
                    NULL,
                    'review',
                    :user_id,
                    :note
                )
            ");

            $logStmt->execute([
                ':work_order_id' => $workOrderId,
                ':user_id'       => $userId,
                ':note'          => 'إنشاء أمر العمل يدويًا',
            ]);

            $this->pdo->commit();

            return $workOrderId;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function changeStatus(
        int $workOrderId,
        string $fromStatus,
        string $toStatus,
        int $userId,
        string $note = ''
    ): void {
        $this->pdo->beginTransaction();

        try {
            $update = $this->pdo->prepare("
                UPDATE work_orders
                SET status = :to_status,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = :id
            ");
            $update->execute([
                ':to_status' => $toStatus,
                ':id'        => $workOrderId,
            ]);

            $log = $this->pdo->prepare("
                INSERT INTO wo_status_log (
                    work_order_id,
                    from_status,
                    to_status,
                    user_id,
                    note
                ) VALUES (
                    :work_order_id,
                    :from_status,
                    :to_status,
                    :user_id,
                    :note
                )
            ");
            $log->execute([
                ':work_order_id' => $workOrderId,
                ':from_status'   => $fromStatus,
                ':to_status'     => $toStatus,
                ':user_id'       => $userId,
                ':note'          => $note !== '' ? $note : null,
            ]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function createNewVersion(int $workOrderId, int $userId, string $reason = ''): int
    {
        $this->pdo->beginTransaction();
        try {
            $curStmt = $this->pdo->prepare('SELECT status, version_no FROM work_orders WHERE id = :id LIMIT 1 FOR UPDATE');
            $curStmt->execute([':id' => $workOrderId]);
            $cur = $curStmt->fetch();
            if (!is_array($cur)) {
                $this->pdo->rollBack();
                return 1;
            }

            $fromStatus = (string)$cur['status'];
            $newVersion = (int)($cur['version_no'] ?? 1) + 1;

            $upd = $this->pdo->prepare("
                UPDATE work_orders
                SET status = 'review',
                    version_no = :ver,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = :id
            ");
            $upd->execute([':ver' => $newVersion, ':id' => $workOrderId]);

            $noteText = "فتح الإصدار الجديد رقم v{$newVersion} للتعديل" . ($reason !== '' ? " — السبب: {$reason}" : '');
            $log = $this->pdo->prepare("
                INSERT INTO wo_status_log (work_order_id, from_status, to_status, user_id, note)
                VALUES (:wo_id, :from_status, 'review', :user_id, :note)
            ");
            $log->execute([
                ':wo_id'       => $workOrderId,
                ':from_status' => $fromStatus,
                ':user_id'     => $userId,
                ':note'        => $noteText,
            ]);

            $this->pdo->commit();
            return $newVersion;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Updates order metadata from the Quantity Calc tab.
     *
     * @param array<string, string> $data
     */
    public function updateMetadata(int $workOrderId, array $data): void
    {
        $cno = trim((string)($data['contract_no'] ?? ''));
        // سنة قائمة الأسعار تُشتق تلقائياً من رقم عقد الأمر (لا اختيار يدوي): 4400014765 / 4400008652 ← 2021، وغيرها ← 2026
        $priceYear = CatalogRepository::detectPriceYear(['contract_no' => $cno, 'price_year' => 2026]);
        $priceRef = $priceYear === 2021 ? 'العقد الموحد 2021' : 'العقد الموحد 2026';

        $stmt = $this->pdo->prepare("
            UPDATE work_orders
            SET wo_type = :wo_type,
                contract_no = :contract_no,
                price_year = :price_year,
                price_list_ref = :price_ref,
                location = :location,
                project_name = :project_name,
                station_no = :station_no,
                region = :region,
                delivery_date = :delivery_date,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id
        ");
        $deliv = trim((string)($data['delivery_date'] ?? ''));
        $stmt->execute([
            ':wo_type'       => Helpers::strSub(trim((string)($data['wo_type'] ?? '')), 0, 20),
            ':contract_no'   => Helpers::strSub($cno, 0, 60),
            ':price_year'    => $priceYear,
            ':price_ref'     => $priceRef,
            ':location'      => Helpers::strSub(trim((string)($data['location'] ?? '')), 0, 255),
            ':project_name'  => Helpers::strSub(trim((string)($data['project_name'] ?? '')), 0, 200),
            ':station_no'    => Helpers::strSub(trim((string)($data['station_no'] ?? '')), 0, 60),
            ':region'        => Helpers::strSub(trim((string)($data['region'] ?? 'جدة')), 0, 80),
            ':delivery_date' => ($deliv !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $deliv)) ? $deliv : null,
            ':id'            => $workOrderId,
        ]);
    }

    /**
     * Soft-deletes a work order (Spec §8 & G-03):
     * Strictly blocked if the order is approved or has ANY historical approved version in wo_versions.
     * Never permanently destroys database rows or files.
     */
    public function deleteOrder(int $workOrderId, string $rootDir, ?int $actorId = null, string $reason = ''): void
    {
        $chk = $this->pdo->prepare("
            SELECT status,
                   (SELECT COUNT(*) FROM wo_versions v WHERE v.work_order_id = work_orders.id) AS approved_versions
            FROM work_orders
            WHERE id = :id AND deleted_at IS NULL
            LIMIT 1
        ");
        $chk->execute([':id' => $workOrderId]);
        $row = $chk->fetch();
        if (!is_array($row)) {
            return;
        }
        if ((string)$row['status'] === 'approved' || (int)$row['approved_versions'] > 0) {
            throw new \RuntimeException('يُمنع حذف أمر عمل معتمد أو له إصدار معتمد سابقاً (بوابة الحوكمة G-03).');
        }

        $stmt = $this->pdo->prepare("
            UPDATE work_orders
            SET deleted_at = NOW(),
                deleted_by = :uid,
                delete_reason = :reason
            WHERE id = :id AND deleted_at IS NULL
        ");
        $stmt->execute([
            ':uid'    => $actorId,
            ':reason' => $reason !== '' ? Helpers::strSub($reason, 0, 500) : 'حذف ناعم بواسطة مدير النظام',
            ':id'     => $workOrderId,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listContracts(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM sec_contracts ORDER BY contractor_name ASC');
        return $stmt->fetchAll();
    }

    public function toggleStar(int $workOrderId): int
    {
        $this->pdo->prepare('UPDATE work_orders SET is_starred = IF(is_starred = 1, 0, 1) WHERE id = :id')
            ->execute([':id' => $workOrderId]);
        $stmt = $this->pdo->prepare('SELECT is_starred FROM work_orders WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $workOrderId]);
        return (int)$stmt->fetchColumn();
    }

    public function countStarred(): int
    {
        return (int)$this->pdo->query('SELECT COUNT(*) FROM work_orders WHERE is_starred = 1')->fetchColumn();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getStatusLog(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT l.*, u.name AS user_name, u.username AS user_username
            FROM wo_status_log l
            LEFT JOIN users u ON u.id = l.user_id
            WHERE l.work_order_id = :work_order_id
            ORDER BY l.created_at DESC, l.id DESC
        ");
        $stmt->execute([':work_order_id' => $workOrderId]);

        return $stmt->fetchAll();
    }

    /**
     * Computes the live Executive Pipeline Strip metrics (8-stage radial ring bar)
     * + Smart Executive Brief ("موجز MI PRO") ranking the top 5 highest-impact orders needing action.
     *
     * @return array<string, mixed>
     */
    public function getExecutivePipelineSummary(): array
    {
        $rows = $this->pdo->query("
            SELECT
                wo.id, wo.wo_number, wo.wo_type, wo.contract_no, wo.location, wo.status,
                wo.contractor_total, wo.readiness_score, wo.delivery_date,
                (SELECT COUNT(*) FROM wo_documents d WHERE d.work_order_id = wo.id AND d.deleted_at IS NULL) AS docs_cnt,
                (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id) AS boq_cnt,
                (SELECT COUNT(*) FROM wo_warnings w WHERE w.work_order_id = wo.id AND w.severity = 'error') AS err_cnt,
                (SELECT COUNT(*) FROM wo_warnings w WHERE w.work_order_id = wo.id AND w.severity = 'warning') AS warn_cnt,
                (SELECT lc.collection_status FROM wo_financial_lifecycle lc WHERE lc.work_order_id = wo.id LIMIT 1) AS coll_status
            FROM work_orders wo
            WHERE wo.deleted_at IS NULL
            ORDER BY wo.contractor_total DESC, wo.id DESC
        ")->fetchAll();

        $totalOrders = count($rows);
        $totalValue = 0.0;
        $certifiedValue = 0.0;
        $alertOrders = 0;
        $onTrackOrders = 0;

        $buckets = [
            'all'        => ['label' => 'الإسناد (الكل)',      'count' => 0, 'value' => 0.0, 'color' => '#94a3b8', 'url' => '/orders'],
            'no_docs'    => ['label' => 'بانتظار المرفقات',    'count' => 0, 'value' => 0.0, 'color' => '#38bdf8', 'url' => '/orders?stage=no_docs'],
            'prep'       => ['label' => 'تجهيز المقايسة',      'count' => 0, 'value' => 0.0, 'color' => '#f97316', 'url' => '/orders?stage=prep'],
            'review_boq' => ['label' => 'المراجعة والتأكيد',   'count' => 0, 'value' => 0.0, 'color' => '#fb7185', 'url' => '/orders?stage=review_boq'],
            'ready'      => ['label' => 'جاهزة للاعتماد',      'count' => 0, 'value' => 0.0, 'color' => '#a78bfa', 'url' => '/orders?status=ready'],
            'approved'   => ['label' => 'معتمدة ومقفلة',       'count' => 0, 'value' => 0.0, 'color' => '#34d399', 'url' => '/orders?status=approved'],
            'certified'  => ['label' => 'بشهادة ومستخلص',      'count' => 0, 'value' => 0.0, 'color' => '#facc15', 'url' => '/orders?stage=certified'],
            'collected'  => ['label' => 'التحصيل والإغلاق',    'count' => 0, 'value' => 0.0, 'color' => '#22c55e', 'url' => '/orders?stage=collected'],
            'alerts'     => ['label' => 'حرجة / متأخرة',       'count' => 0, 'value' => 0.0, 'color' => '#ef4444', 'url' => '/orders?stage=alerts'],
        ];

        $briefPriorities = [];
        $todayTs = time();

        foreach ($rows as $r) {
            $val = (float)$r['contractor_total'];
            $st  = (string)$r['status'];
            $docs = (int)$r['docs_cnt'];
            $boq  = (int)$r['boq_cnt'];
            $errs = (int)$r['err_cnt'];
            $warns = (int)$r['warn_cnt'];
            $coll = (string)($r['coll_status'] ?? '');
            $isOverdue = false;
            if (!empty($r['delivery_date']) && $st !== 'approved') {
                $dTs = strtotime((string)$r['delivery_date']);
                if ($dTs !== false && floor(($todayTs - $dTs) / 86400) > 60) {
                    $isOverdue = true;
                }
            }

            $totalValue += $val;
            $buckets['all']['count']++;
            $buckets['all']['value'] += $val;

            if ($docs === 0) {
                $buckets['no_docs']['count']++;
                $buckets['no_docs']['value'] += $val;
            } elseif ($boq === 0) {
                $buckets['prep']['count']++;
                $buckets['prep']['value'] += $val;
            } elseif ($st === 'review') {
                $buckets['review_boq']['count']++;
                $buckets['review_boq']['value'] += $val;
            }

            if ($st === 'ready') {
                $buckets['ready']['count']++;
                $buckets['ready']['value'] += $val;
            }
            if ($st === 'approved') {
                $buckets['approved']['count']++;
                $buckets['approved']['value'] += $val;
                $certifiedValue += $val;
            }
            if (in_array($coll, ['certified', 'invoiced', 'partially_collected'], true)) {
                $buckets['certified']['count']++;
                $buckets['certified']['value'] += $val;
            }
            if ($coll === 'collected') {
                $buckets['collected']['count']++;
                $buckets['collected']['value'] += $val;
            }

            $isAlert = ($errs > 0 || $isOverdue);
            if ($isAlert) {
                $alertOrders++;
                $buckets['alerts']['count']++;
                $buckets['alerts']['value'] += $val;
            } else {
                $onTrackOrders++;
            }

            // Build top-impact Smart Brief recommendations (prioritized by SAR value + critical alerts)
            if (($errs > 0 || $warns > 0 || $isOverdue) && $val > 0 && count($briefPriorities) < 5) {
                $reason = $errs > 0
                    ? "{$errs} خطأ حرج (D-09/أسعار) يمنع الاعتماد"
                    : ($isOverdue ? 'تجاوز مهلة 60 يوماً — مخاطرة غرامة تأخير' : "{$warns} تنبيه تدقيق قبل التسليم");
                $briefPriorities[] = [
                    'id'         => (int)$r['id'],
                    'wo_number'  => (string)$r['wo_number'],
                    'wo_type'    => (string)$r['wo_type'],
                    'location'   => (string)($r['location'] ?: '—'),
                    'total'      => $val,
                    'errors'     => $errs,
                    'warnings'   => $warns,
                    'reason'     => $reason,
                ];
            }
        }

        $onTrackPct = $totalOrders > 0 ? (int)round(($onTrackOrders / $totalOrders) * 100) : 100;
        $certPct = $totalValue > 0 ? (int)round(($certifiedValue / $totalValue) * 100) : 0;

        return [
            'total_orders'     => $totalOrders,
            'alert_orders'     => $alertOrders,
            'on_track_pct'     => $onTrackPct,
            'total_value'      => round($totalValue, 2),
            'certified_value'  => round($certifiedValue, 2),
            'certified_pct'    => $certPct,
            'stages'           => $buckets,
            'brief_priorities' => $briefPriorities,
        ];
    }
}
