<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use Throwable;

final class WorkOrderRepository
{
    /**
     * operational_stage of a header-only order taken from أولاب (OLAP) by migration 010 (no BOQ work yet).
     * Such rows exist so every OLAP job has its header in MI PRO; they are excluded from every BOQ count/queue
     * (boqScopeSql) until work starts on them (create() / an attached document → back to 'prep_boq').
     */
    public const STAGE_OLAP_HEADER = 'olap_header';

    /**
     * /orders?stage= values of the «عملي اليوم» count cards (review of batch 2): stage => [label, tone of
     * DashboardRepository::toneWhereSql() or null = every order that needs a decision].
     */
    public const DECISION_STAGES = [
        'decide'       => ['label' => 'محتاج قرارك', 'tone' => null],
        'decide_red'   => ['label' => 'موانع حرجة', 'tone' => 'red'],
        'decide_ready' => ['label' => 'جاهز للاعتماد', 'tone' => 'teal'],
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Decision D4 (review M5): « AND CalculationEngine::countedSql('b.')» (NULL or blank = counted) once the column exists
     * (migration 072) — the order's items_count is its counted lines (a line out of the totals, panel 13a, is not one of them).
     * Review L4: the SHOW COLUMNS answer is cached for the process (one per connection).
     */
    private function countedBoqSql(): string
    {
        static $has = [];
        $key = spl_object_id($this->pdo);
        $has[$key] ??= (new BoqRepository($this->pdo))->hasExcludedColumn();
        return $has[$key] ? ' AND ' . CalculationEngine::countedSql('b.') : '';
    }

    /**
     * The one approved / delivered test (batch 27b re-review L4a of f452d0a6 — OlapReportImporter, TrenchCalcEngine and
     * CatalogRepository call it; scripts/recalc_all.php keeps the same rule in SQL, $lockedSql): status approved, a
     * version (wo_versions), or a certificate / invoice / collection on its financial lifecycle. $status = the order's
     * status when the caller has it (null = read it).
     */
    public static function lockedOrder(PDO $pdo, int $workOrderId, ?string $status = null): bool
    {
        if ($status === null) {
            $s = $pdo->prepare('SELECT status FROM work_orders WHERE id = :id');
            $s->execute([':id' => $workOrderId]);
            $status = (string)$s->fetchColumn();
        }
        if ($status === 'approved') {
            return true;
        }
        $st = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
            + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");
        $st->execute([':a' => $workOrderId, ':b' => $workOrderId]);
        return (int)$st->fetchColumn() > 0;
    }

    /** SQL predicate «this order is BOQ work» (not a header-only OLAP row). $alias = table alias, '' for none. */
    public static function boqScopeSql(string $alias = ''): string
    {
        return ($alias !== '' ? $alias . '.' : '') . "operational_stage <> '" . self::STAGE_OLAP_HEADER . "'";
    }

    /**
     * Returns counter card totals. When a search query is active, counts
     * reflect matching work orders so the cards always match the table.
     * review/ready/approved count BOQ work only; header-only OLAP rows are in `all` and counted apart in `olap_header`.
     *
     * @return array{all:int,review:int,ready:int,approved:int,olap_header:int}
     */
    public function getCounts(string $search = ''): array
    {
        $search = trim($search);
        $boq = self::boqScopeSql();

        if ($search === '') {
            // served by idx_work_orders_scope: the BOQ buckets over the BOQ rows only, the header-only rows counted apart
            $row = $this->pdo->query("
                SELECT
                    COUNT(*) AS boq_count,
                    COALESCE(SUM(CASE WHEN status = 'review' THEN 1 ELSE 0 END), 0) AS review_count,
                    COALESCE(SUM(CASE WHEN status = 'ready' THEN 1 ELSE 0 END), 0) AS ready_count,
                    COALESCE(SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END), 0) AS approved_count
                FROM work_orders
                WHERE deleted_at IS NULL AND {$boq}
            ")->fetch();
            $row['olap_header_count'] = (int)$this->pdo->query("SELECT COUNT(*) FROM work_orders WHERE deleted_at IS NULL AND operational_stage = '" . self::STAGE_OLAP_HEADER . "'")->fetchColumn();
            $row['all_count'] = (int)$row['boq_count'] + $row['olap_header_count'];
        } else {
            $like = '%' . $search . '%';
            $sql = "
                SELECT
                    COUNT(*) AS all_count,
                    COALESCE(SUM(CASE WHEN status = 'review' AND {$boq} THEN 1 ELSE 0 END), 0) AS review_count,
                    COALESCE(SUM(CASE WHEN status = 'ready' AND {$boq} THEN 1 ELSE 0 END), 0) AS ready_count,
                    COALESCE(SUM(CASE WHEN status = 'approved' AND {$boq} THEN 1 ELSE 0 END), 0) AS approved_count,
                    COALESCE(SUM(CASE WHEN {$boq} THEN 0 ELSE 1 END), 0) AS olap_header_count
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
            'olap_header' => (int)($row['olap_header_count'] ?? 0),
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
            // status cards count BOQ work only (header-only OLAP rows carry the default 'review')
            $clauses[] = 'wo.status = :status AND ' . self::boqScopeSql('wo');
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
            // every pipeline stage (incl. the late «alerts») is BOQ work: header-only OLAP rows never flood it
            $clauses[] = self::boqScopeSql('wo');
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
                $clauses[] = "(EXISTS (SELECT 1 FROM wo_warnings w WHERE w.work_order_id = wo.id AND w.severity = 'error'" . DashboardRepository::linesRulesSql('w') . ") OR (wo.delivery_date IS NOT NULL AND wo.status <> 'approved' AND DATEDIFF(CURDATE(), wo.delivery_date) > 60))";
            } elseif (isset(self::DECISION_STAGES[$stage])) {
                // the same orders the «عملي اليوم» cards count (DashboardRepository::getTodayDecisionSummary)
                $clauses[] = DashboardRepository::needDecisionWhereSql('wo');
                if (self::DECISION_STAGES[$stage]['tone'] !== null) {
                    $clauses[] = DashboardRepository::toneWhereSql(self::DECISION_STAGES[$stage]['tone'], 'wo', (new BoqRepository($this->pdo))->hasExcludedColumn());
                }
            }
        }
        $where = $clauses !== [] ? (' WHERE ' . implode(' AND ', $clauses)) : '';

        // BOQ work first, then the header-only OLAP rows (migration 010, ~22k) — each part paged on its own so the
        // per-row subqueries run on the page rows only and the header-only part is read in index order
        // (idx_work_orders_scope), never sorted in full.
        $boqWhere = $where . ' AND ' . self::boqScopeSql('wo');
        $hdrWhere = $where . " AND wo.operational_stage = '" . self::STAGE_OLAP_HEADER . "'";
        $cStmt = $this->pdo->prepare('SELECT COUNT(*) FROM work_orders wo' . $boqWhere);
        $cStmt->execute($params);
        $boqTotal = (int)$cStmt->fetchColumn();
        $cStmt = $this->pdo->prepare('SELECT COUNT(*) FROM work_orders wo' . $hdrWhere);
        $cStmt->execute($params);
        $total = $boqTotal + (int)$cStmt->fetchColumn();
        $pages = max(1, (int)ceil($total / $perPage));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * $perPage;

        $select = "
            SELECT wo.*,
                   (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id{$this->countedBoqSql()}) AS items_count,
                   (SELECT COUNT(*) FROM wo_documents d WHERE d.work_order_id = wo.id AND d.deleted_at IS NULL) AS docs_count,
                   (SELECT MAX(v.version_no) FROM wo_versions v WHERE v.work_order_id = wo.id) AS last_approved_version
            FROM work_orders wo
        ";
        $items = [];
        if ($offset < $boqTotal) {
            $stmt = $this->pdo->prepare($select . $boqWhere . " ORDER BY wo.updated_at DESC, wo.id DESC LIMIT {$perPage} OFFSET {$offset}");
            $stmt->execute($params);
            $items = $stmt->fetchAll();
        }
        $rest = $perPage - count($items);
        if ($rest > 0 && $total > $boqTotal) {
            $hdrOffset = max(0, $offset - $boqTotal);
            $stmt = $this->pdo->prepare($select . $hdrWhere . " ORDER BY wo.updated_at DESC, wo.id DESC LIMIT {$rest} OFFSET {$hdrOffset}");
            $stmt->execute($params);
            $items = array_merge($items, $stmt->fetchAll());
        }

        return [
            'items'    => $items,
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
                       (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id{$this->countedBoqSql()}) AS items_count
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
                       (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id{$this->countedBoqSql()}) AS items_count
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
                       (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id{$this->countedBoqSql()}) AS items_count
                FROM work_orders wo
                WHERE wo.status = :status
                ORDER BY wo.updated_at DESC, wo.id DESC
            ");
            $stmt->execute([':status' => $status]);
        } else {
            $stmt = $this->pdo->query("
                SELECT wo.*,
                       (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id{$this->countedBoqSql()}) AS items_count
                FROM work_orders wo
                ORDER BY wo.updated_at DESC, wo.id DESC
            ");
        }

        return $stmt->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    /** Old auto-wording of SmartSuggestionEngine (before 2026-12-09) — never a project name (owner). */
    public const AUTO_PROJECT_NAME_RE = '/^(تمديد كابلات بطول|حفريات بطول|[\d,]+ وصلة\/نهاية)/u';

    /**
     * «اسم المشروع» of the excavation form and every export (owner 2026-12-09: «دا بيبقي وصف رمز امر العمل»):
     * the description of the order's type code (olap_wo_types.type_name, from the OLAP report). A name typed by a
     * user stays; the old auto-wording («حفريات بطول …» / «تمديد كابلات بطول …») counts as empty. '' when neither.
     *
     * @param array<string, mixed> $order a findById() row (carries wo_type_name)
     */
    public static function effectiveProjectName(array $order): string
    {
        $stored = trim((string)($order['project_name'] ?? ''));
        if ($stored !== '' && preg_match(self::AUTO_PROJECT_NAME_RE, $stored) !== 1) {
            return $stored;
        }
        return trim((string)($order['wo_type_name'] ?? ''));
    }

    /** work_orders.consultant_name width (migration 034). */
    public const CONSULTANT_NAME_MAX = 120;

    /**
     * «الاستشاري» of an order (owner 2026-12-09: «ليه مش بتكتب اسم الاستشاري في كل البيانات») — the ONE reader of
     * work_orders.consultant_name for every screen and export (filled by migration 034 from the owner's sheet «HORUS
     * MASTER - أوامر السهلي» › «سجل الإنشاءات», editable next to «اسم المشروع»). '' when unknown: each place shows its
     * own empty mark («—» on the forms / exports, «غير موجود» on the radar / approve-flow through RadarService::valueHtml).
     *
     * @param array<string, mixed> $order
     */
    public static function consultantName(array $order): string
    {
        return trim((string)($order['consultant_name'] ?? ''));
    }

    /** The committed copy of the owner's sheet «HORUS MASTER - أوامر السهلي» › «سجل الإنشاءات» (migrations 034 / 065). */
    public const CONSULTANT_SHEET_CSV = 'database/data/consultants_horus_sheet_2026-12-09.csv';

    /** Its columns: key in the rows readConsultantSheet() returns => header in the CSV. */
    public const CONSULTANT_SHEET_COLS = ['sheet_row' => 'sheet_row', 'wo_number' => 'أمر العمل', 'wo_type' => 'النوع م', 'consultant' => 'اسم الاستشاري'];

    /**
     * The rows of the consultant sheet CSV (migration 034, and 065 for the orders whose type it settles), in the shape
     * matchConsultantSheet() reads. Throws when the file or a column is missing (the caller writes nothing then).
     *
     * @return list<array{sheet_row:string, wo_number:string, wo_type:string, consultant:string}>
     */
    public static function readConsultantSheet(string $csvPath): array
    {
        $fh = is_file($csvPath) ? fopen($csvPath, 'r') : false;
        if ($fh === false) {
            throw new \RuntimeException(self::CONSULTANT_SHEET_CSV . ' not found');
        }
        try {
            $head = fgetcsv($fh, null, ',', '"', '') ?: [];
            $head[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)($head[0] ?? '')) ?? '';
            $ix = array_flip(array_map('trim', $head));
            foreach (self::CONSULTANT_SHEET_COLS as $col) {
                if (!isset($ix[$col])) {
                    throw new \RuntimeException('column «' . $col . '» missing in ' . self::CONSULTANT_SHEET_CSV);
                }
            }
            $sheet = [];
            while (($c = fgetcsv($fh, null, ',', '"', '')) !== false) {
                if ($c === [null]) {
                    continue;
                }
                $row = [];
                foreach (self::CONSULTANT_SHEET_COLS as $k => $col) {
                    $row[$k] = trim((string)($c[$ix[$col]] ?? ''));
                }
                $sheet[] = $row;
            }
            return $sheet;
        } finally {
            fclose($fh);
        }
    }

    /**
     * The consultant of each order from the sheet rows (migration 034; Suite BJ feeds it planted rows too). Match key:
     * wo_number + type («النوع م») when both carry a type; a sheet row without a type, or an order without one, matches
     * on wo_number alone. Two different names on the key = «conflict»: nothing is set (never a guess).
     *
     * @param list<array{sheet_row:int|string, wo_number:string, wo_type:string, consultant:string}> $sheetRows
     * @param list<array{id:int|string, wo_number:string, wo_type:string}> $orders
     * @return array<int, array{status:string, name:?string, rows:list<int>, names:list<string>}> by order id; status =
     *         matched | conflict | empty_in_sheet | type_mismatch | not_found
     */
    public static function matchConsultantSheet(array $sheetRows, array $orders): array
    {
        $untyped = static fn(string $t): bool => $t === '' || $t === 'غير محدد';
        $byNumber = [];
        foreach ($sheetRows as $r) {
            $wo = trim((string)$r['wo_number']);
            if ($wo !== '') {
                $byNumber[$wo][] = ['row' => (int)$r['sheet_row'], 'type' => trim((string)$r['wo_type']),
                    'name' => preg_replace('/\s+/u', ' ', trim((string)$r['consultant'])) ?? ''];
            }
        }
        $out = [];
        foreach ($orders as $o) {
            $rows = $byNumber[trim((string)$o['wo_number'])] ?? [];
            $type = trim((string)$o['wo_type']);
            $cand = $untyped($type) ? $rows
                : array_values(array_filter($rows, static fn(array $x): bool => $x['type'] === $type || $untyped($x['type'])));
            $names = array_values(array_unique(array_filter(array_column($cand, 'name'), static fn(string $n): bool => $n !== '')));
            $status = $rows === [] ? 'not_found' : ($cand === [] ? 'type_mismatch'
                : (count($names) > 1 ? 'conflict' : ($names === [] ? 'empty_in_sheet' : 'matched')));
            $shown = $cand !== [] ? $cand : $rows; // a type mismatch still lists the sheet rows / names of that number
            $out[(int)$o['id']] = ['status' => $status, 'name' => $status === 'matched' ? $names[0] : null, 'rows' => array_column($shown, 'row'),
                'names' => $cand !== [] ? $names : array_values(array_unique(array_filter(array_column($rows, 'name'), static fn(string $n): bool => $n !== '')))];
        }
        return $out;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT wo.*,
                   u.name AS creator_name,
                   (SELECT COUNT(*) FROM wo_boq_items b WHERE b.work_order_id = wo.id{$this->countedBoqSql()}) AS items_count,
                   (SELECT t.type_name FROM olap_wo_types t WHERE t.type_code = wo.wo_type LIMIT 1) AS wo_type_name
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

    /**
     * Picks THE order among live rows sharing one number (each row needs id + operational_stage): the single order with
     * BOQ / operational data (operational_stage <> 'olap_header') wins over its OLAP header-only twins (migration 010);
     * with no such order, the single header-only row. NULL = really ambiguous (two operational orders, or several
     * header-only rows) — never a guess.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, mixed>|null
     */
    public static function pickByNumber(array $rows): ?array
    {
        $ops = array_values(array_filter($rows, static fn(array $r): bool => (string)($r['operational_stage'] ?? '') !== self::STAGE_OLAP_HEADER));
        if (count($ops) === 1) {
            return $ops[0];
        }
        if ($ops === [] && count($rows) === 1) {
            return $rows[0];
        }
        return null;
    }

    /**
     * Number (+ optional detected type) lookup for intake / uploads (Phase 1 regression fix: ~22k OLAP header rows made
     * number-only lookups ambiguous). With a detected type: the order of that type, else the untyped order — NEVER an
     * order of another type (thousands of numbers carry several jobs, e.g. 801 + 802): none → the caller creates the
     * typed order. Without a type: any order of that number. Each tier is narrowed with pickByNumber().
     * `candidates` = live orders in the tiers looked at: when > 0 and `id` is NULL the caller must NOT create a new
     * order (ambiguous → ask the user). `other_types` = live orders of the number with another type (informational).
     * A chosen header-only row is returned as is; the caller activates it (activateHeaderOnly) when it starts BOQ work.
     *
     * @return array{id:?int, candidates:int, header_only:bool, other_types:int}
     */
    public function resolveByNumber(string $woNumber, string $woType = ''): array
    {
        $stmt = $this->pdo->prepare('SELECT id, wo_type, operational_stage FROM work_orders WHERE wo_number = :n AND deleted_at IS NULL ORDER BY id');
        $stmt->execute([':n' => trim($woNumber)]);
        $rows = $stmt->fetchAll();
        $type = trim($woType);
        $tiers = [];
        $otherTypes = 0;
        if ($type !== '' && $type !== 'غير محدد') {
            $exact = array_values(array_filter($rows, static fn(array $r): bool => (string)$r['wo_type'] === $type));
            $untyped = array_values(array_filter($rows, static fn(array $r): bool => in_array((string)$r['wo_type'], ['', 'غير محدد'], true)));
            $tiers = [$exact, $untyped];
            $otherTypes = count($rows) - count($exact) - count($untyped);
        } else {
            $tiers = [$rows];
        }
        foreach ($tiers as $set) {
            if ($set === []) {
                continue;
            }
            $pick = self::pickByNumber($set);
            if ($pick !== null) {
                return ['id' => (int)$pick['id'], 'candidates' => count($set), 'header_only' => (string)$pick['operational_stage'] === self::STAGE_OLAP_HEADER, 'other_types' => $otherTypes];
            }
            // a non-empty but ambiguous tier is never widened to a looser one
            return ['id' => null, 'candidates' => count($set), 'header_only' => false, 'other_types' => $otherTypes];
        }
        return ['id' => null, 'candidates' => 0, 'header_only' => false, 'other_types' => $otherTypes];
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

    /** Id of the live header-only OLAP row (migration 010) with exactly this key, else NULL. */
    public function findHeaderOnlyIdByKey(string $woNumber, string $woType, string $contractNo): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM work_orders WHERE wo_number = :n AND wo_type = :t AND contract_no = :c AND deleted_at IS NULL AND operational_stage = :st LIMIT 1');
        $stmt->execute([':n' => trim($woNumber), ':t' => trim($woType), ':c' => trim($contractNo), ':st' => self::STAGE_OLAP_HEADER]);
        $id = $stmt->fetchColumn();
        return $id !== false ? (int)$id : null;
    }

    /**
     * Work starts on a header-only OLAP row: it becomes ordinary BOQ work ('prep_boq'), keeping its OLAP header.
     * No-op (false) for any other order.
     */
    public function activateHeaderOnly(int $workOrderId): bool
    {
        $stmt = $this->pdo->prepare("UPDATE work_orders SET operational_stage = 'prep_boq', stage_updated_at = CURRENT_TIMESTAMP WHERE id = :id AND operational_stage = :st");
        $stmt->execute([':id' => $workOrderId, ':st' => self::STAGE_OLAP_HEADER]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Step 1.11 (USER_INPUT_AUDIT, items «أ»): the staged أولاب (OLAP) job behind an order whose header was taken from
     * OLAP (header_source = 'olap', key number + type + contract) — the source of every field the user no longer types
     * (certificate / extract / stage owner / delivery date). NULL for a manual-header order (not in OLAP, ambiguous).
     *
     * @param array<string, mixed> $order work_orders row
     * @return array<string, mixed>|null olap_work_orders row
     */
    public function findOlapJob(array $order): ?array
    {
        if (($order['header_source'] ?? 'manual') !== 'olap') {
            return null;
        }
        $jobs = array_values(array_filter(
            (new OlapReportImporter($this->pdo))->findStaged((string)($order['wo_number'] ?? '')),
            static fn(array $j): bool => (string)$j['wo_type_code'] === (string)($order['wo_type'] ?? '') && (string)$j['contract_no'] === (string)($order['contract_no'] ?? '')
        ));
        return count($jobs) === 1 ? $jobs[0] : null;
    }

    /**
     * Step 1.11 (USER_INPUT_AUDIT #8): the BOQ scenario of a work-order type from the reviewed type dictionary
     * (olap_wo_types). NULL when the type has no scenario there (unmapped / conflict) — the user then picks it.
     *
     * @return array{scenario:string, status:string, notes:string}|null
     */
    public function hasEnteredBuildInputs(int $orderId): bool
    {
        // ق-ز review M1: «جهّز المقايسة» with no attachment falls back to the scenario ONLY when nothing was entered by
        // hand either; trench rows (archived ones live in wo_trench_rows_archive), SAP / warehouse materials and the
        // drawing counts are the inputs BoqPreparationService::buildBoq reads, so with any of them the build uses them.
        foreach (['wo_trench_rows', 'wo_materials', 'wo_drawing_counts'] as $t) {
            $stmt = $this->pdo->prepare("SELECT 1 FROM {$t} WHERE work_order_id = :id LIMIT 1");
            $stmt->execute([':id' => $orderId]);
            if ($stmt->fetchColumn() !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{scenario:string, status:string, notes:string}|null
     */
    public function typeScenario(string $woType): ?array
    {
        try {
            $stmt = $this->pdo->prepare('SELECT boq_scenario, mapping_status, notes FROM olap_wo_types WHERE type_code = :t AND boq_scenario IS NOT NULL AND boq_scenario <> \'\' LIMIT 1');
            $stmt->execute([':t' => trim($woType)]);
            $r = $stmt->fetch();
        } catch (\PDOException) {
            return null; // dictionary not created yet (migration 007 not applied)
        }
        return is_array($r) ? ['scenario' => (string)$r['boq_scenario'], 'status' => (string)$r['mapping_status'], 'notes' => (string)($r['notes'] ?? '')] : null;
    }

    /**
     * The contract of a work order from أولاب (OLAP) only — the staged jobs of this number (and type, when the type is
     * known): their one contract when exactly one distinct contract is listed, else null (none / ambiguous). The ONE
     * lookup of create() and SmartSuggestionEngine::autoFillOrderMetadata (batch 25 M3: never from permits / attachment
     * text, never a 2026 default).
     */
    public static function olapContractFor(PDO $pdo, string $woNumber, string $type = ''): ?string
    {
        $type = trim($type);
        $jobs = (new OlapReportImporter($pdo))->findStaged($woNumber);
        if ($type !== '' && $type !== 'غير محدد') {
            $jobs = array_filter($jobs, static fn(array $j): bool => (string)$j['wo_type_code'] === $type);
        }
        $contracts = array_values(array_unique(array_filter(array_map(static fn(array $j): string => trim((string)($j['contract_no'] ?? '')), $jobs))));
        return count($contracts) === 1 ? $contracts[0] : null;
    }

    /**
     * Creates a work order. If the key (number + type + contract) already exists as a header-only OLAP row
     * (migration 010), that row is reused: it becomes BOQ work and keeps its OLAP header (type, contract, price
     * year, office, dates) — never a second row, never a manual header over the OLAP one.
     * No contract given (intake / upload): the contract of the staged OLAP job with this number AND type when exactly
     * one exists, else none. price_year = the contract's year (CatalogRepository::contractPriceYear) — NULL when the
     * contract is unknown, never a 2026 guess.
     *
     * @param array{wo_number:string,wo_type:string,contract_no:string,location:string} $data
     */
    public function create(array $data, int $userId): int
    {
        $type = trim((string)($data['wo_type'] ?? ''));
        if (trim((string)($data['contract_no'] ?? '')) === '' && $type !== '' && $type !== 'غير محدد') {
            $data['contract_no'] = self::olapContractFor($this->pdo, (string)$data['wo_number'], $type) ?? '';
        }
        $headerOnlyId = $this->findHeaderOnlyIdByKey((string)$data['wo_number'], (string)$data['wo_type'], (string)$data['contract_no']);
        $this->pdo->beginTransaction();

        try {
            if ($headerOnlyId !== null) {
                $this->activateHeaderOnly($headerOnlyId);
                if (trim((string)($data['location'] ?? '')) !== '') {
                    $this->pdo->prepare("UPDATE work_orders SET location = :loc WHERE id = :id AND location = ''")
                        ->execute([':loc' => Helpers::strSub(trim((string)$data['location']), 0, 255), ':id' => $headerOnlyId]);
                }
                $this->pdo->prepare("INSERT INTO wo_status_log (work_order_id, from_status, to_status, user_id, note) VALUES (:wo, NULL, 'review', :uid, :note)")
                    ->execute([':wo' => $headerOnlyId, ':uid' => $userId, ':note' => 'بدء إعداد المقايسة لأمر عمل رأسه من أولاب (OLAP)']);
                $this->pdo->commit();
                return $headerOnlyId;
            }

            $priceYear = CatalogRepository::contractPriceYear($data);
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

    /** Batch 29: the refusal of «ready» on an order with no counted BOQ line (changeStatus). */
    public const READY_EMPTY_MESSAGE = 'الأمر ما ينفعش يبقى «جاهز للاعتماد» وبيان الأعمال فاضي (0 سطر محسوب) — جهّز المقايسة الأول.';

    /**
     * Batch 29: the counted BOQ lines of an order (a line out of the totals — decision D4 — does not count), the test of
     * «ready» in changeStatus and of migration 085 (orders stored «ready» with an empty statement).
     */
    public function countedBoqLines(int $workOrderId): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM wo_boq_items WHERE work_order_id = :id'
            . ((new BoqRepository($this->pdo))->hasExcludedColumn() ? ' AND ' . CalculationEngine::countedSql() : ''));
        $st->execute([':id' => $workOrderId]);
        return (int)$st->fetchColumn();
    }

    /**
     * The ONE status write. Review of track-ui H2 (RN-061 §6): a move to «approved» is refused here too — on every path
     * (route, script) — while a red frame marker or an amber one without a recorded decision remains
     * (OrderFrameChecks::approvalGate, checked inside the transaction with the order row locked).
     * DB audit 2026-12-08 (م-1 / م-2): the approval is ONE transaction — status + status log, the line lock
     * (BoqRepository::lockAllForApproval) and the version snapshot with its lines (TrenchCalcEngine::recordApprovedVersion,
     * wo_versions + wo_version_items). Any failure rolls all of it back. An approved snapshot is never overwritten: when
     * this version_no already has one (status moved back without «إصدار جديد»), the order takes the next number.
     *
     * Batch 29 (RN061-4, foundation closeout §5): a move to «ready» is refused while the order has no counted BOQ line
     * (countedBoqLines() = 0) — «جاهزة للاعتماد» never stands on an empty statement.
     *
     * @throws \DomainException when the approval is blocked by the frame markers, the order is already approved, or a
     *         move to «ready» finds no counted BOQ line (nothing written)
     */
    public function changeStatus(
        int $workOrderId,
        string $fromStatus,
        string $toStatus,
        int $userId,
        string $note = ''
    ): void {
        $this->pdo->beginTransaction();
        $blockedGate = null;

        try {
            if ($toStatus === 'ready' && $this->countedBoqLines($workOrderId) === 0) {
                throw new \DomainException(self::READY_EMPTY_MESSAGE);
            }
            if ($toStatus === 'approved') {
                $lockStmt = $this->pdo->prepare('SELECT status FROM work_orders WHERE id = :id FOR UPDATE');
                $lockStmt->execute([':id' => $workOrderId]);
                if ((string)$lockStmt->fetchColumn() === 'approved') { // a second «اعتمد» of the same moment
                    throw new \DomainException('الأمر معتمد بالفعل.');
                }
                $gate = (new OrderFrameChecks($this->pdo))->approvalGate($workOrderId);
                if ($gate['blocked']) {
                    $blockedGate = $gate;
                    throw new \DomainException($gate['message']);
                }
            }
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

            if ($toStatus === 'approved') {
                $this->snapshotApproval($workOrderId, $userId, $note);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($blockedGate !== null) {
                // review of batch 2 (LOW): the refusal itself is on record (after the rollback, so it is kept) — on every
                // path that reaches changeStatus (the /status route refuses earlier with the same event)
                $roleStmt = $this->pdo->prepare('SELECT role FROM users WHERE id = :id');
                $roleStmt->execute([':id' => $userId]);
                (new AuditLogger($this->pdo))->log($workOrderId, 'approval.blocked_frame_checks', $userId, (string)($roleStmt->fetchColumn() ?: 'system'),
                    ['status' => $fromStatus], ['status' => $fromStatus, 'blocked_codes' => array_values(array_unique(array_column($blockedGate['markers'], 'code'))), 'path' => 'changeStatus'],
                    $blockedGate['message']);
            }
            throw $e;
        }
    }

    /** Line lock + version snapshot of an approval; runs inside changeStatus's transaction only. */
    private function snapshotApproval(int $workOrderId, int $userId, string $note): void
    {
        $order = $this->findById($workOrderId);
        if ($order === null) {
            throw new \RuntimeException('أمر العمل غير موجود: الاعتماد ما اتسجلش.');
        }
        $taken = $this->pdo->prepare('SELECT MAX(version_no), SUM(version_no = :v) FROM wo_versions WHERE work_order_id = :wo');
        $taken->execute([':v' => (int)($order['version_no'] ?? 1), ':wo' => $workOrderId]);
        [$lastNo, $sameNo] = $taken->fetch(\PDO::FETCH_NUM);
        if ((int)$sameNo > 0) {
            $order['version_no'] = (int)$lastNo + 1;
            $this->pdo->prepare('UPDATE work_orders SET version_no = :v WHERE id = :id')
                ->execute([':v' => $order['version_no'], ':id' => $workOrderId]);
        }
        $boqRepo = new BoqRepository($this->pdo);
        $boqRepo->lockAllForApproval($workOrderId);
        (new TrenchCalcEngine($this->pdo, new CatalogRepository($this->pdo), $boqRepo))->recordApprovedVersion($order, $userId, $note);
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
        // سنة قائمة الأسعار تُشتق تلقائياً من رقم عقد الأمر (لا اختيار يدوي): 4400014765 / 4400008652 ← 2021، و4400023690 ← 2026.
        // ق-هـ (docs/owner_questions_from_refs_2026-12-09.md، دليل الموظف :14): أي عقد غير دول = «عقد خارج التسعير» ← NULL،
        // مش 2026 افتراضي (زي create()).
        $priceYear = CatalogRepository::contractPriceYear(['contract_no' => $cno]);
        $priceRef = CatalogRepository::priceListRef($priceYear);
        // Phase 1: a header taken from أولاب (OLAP) is not entered by hand — type, contract, price year and the OLAP
        // delivery date stay as synced (migration 010 / OlapReportImporter::syncWorkOrderHeaders).
        $curStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
        $curStmt->execute([':id' => $workOrderId]);
        $cur = $curStmt->fetch();
        if (is_array($cur) && ($cur['header_source'] ?? 'manual') === 'olap') {
            $data['wo_type'] = (string)$cur['wo_type'];
            $cno = (string)$cur['contract_no'];
            $priceYear = $cur['price_year'] !== null ? (int)$cur['price_year'] : null;
            $priceRef = (string)$cur['price_list_ref'];
            if ($cur['delivery_date'] !== null) {
                $data['delivery_date'] = (string)$cur['delivery_date'];
            }
        }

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
        // A typed delivery date must be a real YYYY-MM-DD date (Helpers::parseUserDate → InvalidArgumentException); blank = NULL.
        $deliv = (string)Helpers::parseUserDate($data['delivery_date'] ?? null, 'تاريخ التسليم');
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
        // «الاستشاري» (migration 034): written only when the form sent it, so a caller without the field keeps it; '' = NULL
        if (array_key_exists('consultant_name', $data)) {
            $cons = Helpers::strSub(trim((string)$data['consultant_name']), 0, self::CONSULTANT_NAME_MAX);
            $this->pdo->prepare('UPDATE work_orders SET consultant_name = :c WHERE id = :id')
                ->execute([':c' => $cons !== '' ? $cons : null, ':id' => $workOrderId]);
        }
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
                (SELECT COUNT(*) FROM wo_warnings w WHERE w.work_order_id = wo.id AND w.severity = 'error'" . DashboardRepository::linesRulesSql('w') . ") AS err_cnt,
                (SELECT COUNT(*) FROM wo_warnings w WHERE w.work_order_id = wo.id AND w.severity = 'warning') AS warn_cnt,
                (SELECT lc.collection_status FROM wo_financial_lifecycle lc WHERE lc.work_order_id = wo.id LIMIT 1) AS coll_status
            FROM work_orders wo
            WHERE wo.deleted_at IS NULL AND " . self::boqScopeSql('wo') . "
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
                    ? "{$errs} خطأ حرج يمنع الاعتماد"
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
