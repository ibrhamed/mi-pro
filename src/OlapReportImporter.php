<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use RuntimeException;

/**
 * أولاب (OLAP) — نظام التوزيع (Oracle) work-order reports → the source of truth for the work-order HEADER
 * (type, contract, price year, office, dates, status, labor cost, materials cost).
 *
 * Two reports are supported, both mapped by HEADER NAME (never by column position):
 *  - «موقف أوامر عمل مقاول»   (header on the first non-empty row; ~22k orders)
 *  - «مراجعة مقايسات التوزيع» (title rows, then the header row; adds penalty / cost center / current party …)
 *
 * Text cells are right-padded and may carry zero-width characters → normalizeText().
 * Contract numbers stay TEXT (leading zeros kept, e.g. 0020841015). Dates 'YYYY/MM/DD' → 'YYYY-MM-DD', '' → NULL.
 * Missing amounts stay NULL (never a fake 0).
 *
 * KEY: one work-order NUMBER can carry several OLAP jobs (e.g. meter 801 + network 802, sometimes on different
 * contracts). A row is unique by (wo_number, wo_type_code, contract_no) — verified on the 22,335-row report —
 * so records are keyed by recordKey() and NEVER collapsed per number (no silent last-row-wins).
 */
final class OlapReportImporter
{
    /** normalized header => field. Shared by both reports; report-2-only headers simply never occur in report 1. */
    public const HEADER_FIELDS = [
        'رقم أمر العمل'                      => 'wo_number',
        'رمز نوع أمر العمل'                  => 'wo_type_code',
        'نوع امر العمل'                      => 'wo_type_name',
        'نوع أمر العمل'                      => 'wo_type_name',
        'رقم العقد'                          => 'contract_no',
        'رقم المقاول'                        => 'contractor_no',
        'المقاول'                            => 'contractor_name',
        'رمز المكتب'                         => 'office_code',
        'المكتب'                             => 'office_name',
        'موقف أمر العمل'                     => 'wo_status',
        'حالة أمر العمل'                     => 'wo_state',
        'حالة الصرف'                         => 'disbursement_status',
        'تكلفة العمالة'                      => 'labor_cost',
        'تكلفة المواد المصروفه'              => 'materials_issued_cost',
        'تكلفة المواد المصروفة'              => 'materials_issued_cost',
        'تكلفة المواد الغير مصروفه'          => 'materials_unissued_cost',
        'تكلفة المواد الغير مصروفة'          => 'materials_unissued_cost',
        'مبلغ شهادة الإنجاز'                 => 'certificate_amount',
        'إجمالي التكلفة'                     => 'total_cost',
        'التكلفة الغير مباشرة'               => 'indirect_cost',
        'مقدار الغرامة'                      => 'penalty_amount',
        'نسبة الغرامة'                       => 'penalty_pct',
        'مدة التأخير'                        => 'delay_days',
        'مركز التكلفة'                       => 'cost_center',
        'اسم مركز التكلفة'                   => 'cost_center_name',
        'الجهة الحالية'                      => 'current_party',
        'جهة التنفيذ'                        => 'executing_party',
        'مسمى آخر إجراء'                     => 'last_action',
        'رمز آخر إجراء'                      => 'last_action_code',
        'تاريخ آخر إجراء'                    => 'last_action_at',
        'نوع المشترك'                        => 'subscriber_type',
        'رقم المستخلص'                       => 'extract_no',
        'تاريخ المستخلص'                     => 'extract_date',
        'تاريخ التسليم للمقاول'              => 'delivered_to_contractor_at',
        'تاريخ الاستلام من المقاول'          => 'received_from_contractor_at',
        'تاريخ شهادة الانجاز'                => 'cert_date',
        'تاريخ اعتماد شهادة الانجاز'         => 'cert_approved_at',
        'تاريخ اعتماد المقاول لشهادة الانجاز' => 'contractor_cert_approved_at',
        'تاريخ اعتماد المالية'               => 'finance_approved_at',
        // review report only (2026-12-09 profile, docs/olap_certificates_profile_2026-12-09.md): the date of OLAP action
        // 203 «الانتهاء من تنفيذ الشبكة الكهربائية» — the dated «executed» step between delivery and receipt
        'تاريخ اجراء 203'                    => 'network_done_at',
    ];

    public const NUMERIC_FIELDS = ['labor_cost', 'materials_issued_cost', 'materials_unissued_cost', 'certificate_amount', 'total_cost', 'indirect_cost', 'penalty_amount', 'penalty_pct', 'delay_days'];
    public const DATE_FIELDS = ['extract_date', 'delivered_to_contractor_at', 'network_done_at', 'received_from_contractor_at', 'cert_date', 'cert_approved_at', 'contractor_cert_approved_at', 'finance_approved_at', 'last_action_at'];
    /**
     * Staging columns added after migration 007 created olap_work_orders (column => DDL after which column). ensureSchema()
     * adds the missing ones (idempotent); importToStaging() writes only the columns the table has, so an import on a DB
     * without them still works (the new field is simply not stored until ensureSchema() ran).
     */
    public const LATER_COLUMNS = [
        'network_done_at' => 'DATE NULL AFTER delivered_to_contractor_at',
    ];
    /** The header fields the OLAP owns in MI PRO (compared and, after approval, written to work_orders). */
    public const REQUIRED_FIELDS = ['wo_number', 'wo_type_code', 'contract_no'];

    public const SCHEMA_SQL = [
        "CREATE TABLE IF NOT EXISTS olap_work_orders (
            wo_number VARCHAR(32) NOT NULL,
            wo_type_code VARCHAR(10) NOT NULL, wo_type_name VARCHAR(200) NULL,
            contract_no VARCHAR(20) NOT NULL, contractor_no VARCHAR(20) NULL, contractor_name VARCHAR(200) NULL,
            office_code VARCHAR(20) NULL, office_name VARCHAR(200) NULL,
            wo_status VARCHAR(120) NULL, wo_state VARCHAR(20) NULL, disbursement_status VARCHAR(60) NULL,
            labor_cost DECIMAL(14,2) NULL, materials_issued_cost DECIMAL(16,4) NULL, materials_unissued_cost DECIMAL(16,4) NULL,
            certificate_amount DECIMAL(14,2) NULL, total_cost DECIMAL(16,2) NULL, indirect_cost DECIMAL(16,2) NULL,
            penalty_amount DECIMAL(14,2) NULL, penalty_pct DECIMAL(7,3) NULL, delay_days INT NULL,
            cost_center VARCHAR(30) NULL, cost_center_name VARCHAR(200) NULL, current_party VARCHAR(200) NULL,
            executing_party VARCHAR(200) NULL, last_action VARCHAR(200) NULL, last_action_code VARCHAR(20) NULL, last_action_at DATE NULL,
            subscriber_type VARCHAR(100) NULL, extract_no VARCHAR(30) NULL, extract_date DATE NULL,
            delivered_to_contractor_at DATE NULL, network_done_at DATE NULL, received_from_contractor_at DATE NULL, cert_date DATE NULL,
            cert_approved_at DATE NULL, contractor_cert_approved_at DATE NULL, finance_approved_at DATE NULL,
            source_files VARCHAR(255) NULL,
            imported_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (wo_number, wo_type_code, contract_no),
            KEY idx_olap_type (wo_type_code), KEY idx_olap_contract (contract_no)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS olap_wo_types (
            type_code VARCHAR(10) NOT NULL PRIMARY KEY,
            type_name VARCHAR(200) NOT NULL,
            olap_count INT NOT NULL DEFAULT 0,
            boq_scenario VARCHAR(40) NULL,
            mapping_status ENUM('confirmed','proposed','conflict','unmapped') NOT NULL DEFAULT 'unmapped',
            notes VARCHAR(500) NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    public static function normalizeText(?string $v): string
    {
        $v = str_replace(["\u{200B}", "\u{200C}", "\u{200D}", "\u{200E}", "\u{200F}", "\u{FEFF}", "\u{00A0}"], ['', '', '', '', '', '', ' '], (string)$v);
        return trim((string)preg_replace('/\s+/u', ' ', $v));
    }

    public static function parseNumber(?string $v): ?float
    {
        $s = str_replace(',', '', self::normalizeText($v));
        return ($s !== '' && is_numeric($s)) ? (float)$s : null;
    }

    public static function parseDate(?string $v): ?string
    {
        $s = self::normalizeText($v);
        if (preg_match('#^(\d{4})[/-](\d{1,2})[/-](\d{1,2})$#', $s, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
        }
        return null;
    }

    /** Unique OLAP job key: wo_number|wo_type_code|contract_no. */
    public static function recordKey(array $rec): string
    {
        return ($rec['wo_number'] ?? '') . '|' . ($rec['wo_type_code'] ?? '') . '|' . ($rec['contract_no'] ?? '');
    }

    /**
     * Groups records by work-order number (an order may have several OLAP jobs).
     *
     * @param array<string, array<string, mixed>> $records
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function groupByWoNumber(array $records): array
    {
        $out = [];
        foreach ($records as $rec) {
            $out[(string)$rec['wo_number']][] = $rec;
        }
        return $out;
    }

    /**
     * @param array<int, array<int, string|null>> $rows raw sheet rows
     * @return array{header_row:int, mapping:array<int,string>, missing:array<int,string>, records:array<string,array<string,mixed>>, rejected:int, duplicates:array<int,string>}
     */
    public static function mapRows(array $rows): array
    {
        $headerRow = -1;
        $mapping = [];
        foreach (array_slice($rows, 0, 30, true) as $i => $row) {
            $cand = [];
            foreach ($row as $col => $cell) {
                $h = self::normalizeText((string)$cell);
                if (isset(self::HEADER_FIELDS[$h])) {
                    $cand[(int)$col] = self::HEADER_FIELDS[$h];
                }
            }
            if (in_array('wo_number', $cand, true) && count($cand) >= 3) {
                $headerRow = (int)$i;
                $mapping = $cand;
                break;
            }
        }
        $missing = array_values(array_diff(self::REQUIRED_FIELDS, $mapping));
        $result = ['header_row' => $headerRow, 'mapping' => $mapping, 'missing' => $missing, 'records' => [], 'rejected' => 0, 'duplicates' => []];
        if ($headerRow < 0) {
            return $result;
        }
        foreach (array_slice($rows, $headerRow + 1) as $row) {
            $rec = [];
            foreach ($mapping as $col => $field) {
                $raw = $row[$col] ?? '';
                if (in_array($field, self::NUMERIC_FIELDS, true)) {
                    $rec[$field] = self::parseNumber((string)$raw);
                } elseif (in_array($field, self::DATE_FIELDS, true)) {
                    $rec[$field] = self::parseDate((string)$raw);
                } else {
                    $t = self::normalizeText((string)$raw);
                    $rec[$field] = $t === '' ? null : $t;
                }
            }
            $wo = (string)($rec['wo_number'] ?? '');
            if (!preg_match('/^\d{5,14}$/', $wo) || ($rec['wo_type_code'] ?? null) === null || ($rec['contract_no'] ?? null) === null) {
                $result['rejected']++;
                continue;
            }
            $key = self::recordKey($rec);
            if (isset($result['records'][$key])) {
                $result['duplicates'][] = $key; // a true duplicate (same number, type AND contract): first row kept
                continue;
            }
            $result['records'][$key] = $rec;
        }
        return $result;
    }

    /** @return array{header_row:int, mapping:array<int,string>, missing:array<int,string>, records:array<string,array<string,mixed>>, rejected:int, duplicates:array<int,string>} */
    public static function readFile(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException('ملف تقرير أولاب (OLAP) غير موجود: ' . $path);
        }
        return self::mapRows(SimpleXlsx::readFile($path, strtolower(pathinfo($path, PATHINFO_EXTENSION))));
    }

    /**
     * Merges the status report (primary) with the review report (adds its extra fields; fills blanks).
     * A header field that DIFFERS between the two reports is kept from the primary and listed in conflicts.
     *
     * @param array<string, array<string, mixed>> $primary
     * @param array<string, array<string, mixed>> $secondary
     * @return array{records: array<string, array<string, mixed>>, conflicts: array<int, string>}
     */
    public static function merge(array $primary, array $secondary): array
    {
        $out = $primary;
        $conflicts = [];
        foreach ($secondary as $wo => $rec) {
            if (!isset($out[$wo])) {
                $out[$wo] = $rec;
                continue;
            }
            foreach ($rec as $f => $v) {
                $cur = $out[$wo][$f] ?? null;
                if ($cur === null || $cur === '') {
                    $out[$wo][$f] = $v;
                } elseif ($v !== null && $v !== '' && $f === 'labor_cost' && (string)$v !== (string)$cur) {
                    $conflicts[] = "{$wo}.{$f}: {$cur} ≠ {$v}";
                }
            }
        }
        return ['records' => $out, 'conflicts' => $conflicts];
    }

    /**
     * The work-order header MI PRO must take from OLAP.
     *
     * @param array<string, mixed> $olap
     * @return array{wo_type:?string, wo_type_name:?string, contract_no:?string, price_year:?int, delivery_date:?string, office:?string, status:?string, labor_cost:?float, materials_issued_cost:?float}
     */
    public static function headerFromOlap(array $olap): array
    {
        $contract = $olap['contract_no'] ?? null;
        return [
            'wo_type'               => $olap['wo_type_code'] ?? null,
            'wo_type_name'          => $olap['wo_type_name'] ?? null,
            'contract_no'           => $contract,
            'price_year'            => $contract !== null ? (CatalogRepository::CONTRACT_PRICE_YEARS[$contract] ?? null) : null,
            'delivery_date'         => $olap['delivered_to_contractor_at'] ?? null,
            'office'                => $olap['office_name'] ?? null,
            'status'                => $olap['wo_status'] ?? null,
            'labor_cost'            => $olap['labor_cost'] ?? null,
            'materials_issued_cost' => $olap['materials_issued_cost'] ?? null,
        ];
    }

    /**
     * Picks the OLAP job that corresponds to a MI PRO order among the jobs carrying its number.
     * One job → it. Several → the one with the order's type (and contract, if still several); otherwise NULL
     * (ambiguous: a human must choose — never guessed).
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $jobs
     * @return array<string, mixed>|null
     */
    public static function pickJob(array $order, array $jobs): ?array
    {
        if (count($jobs) === 1) {
            return $jobs[0];
        }
        $byType = array_values(array_filter($jobs, static fn($j) => (string)$j['wo_type_code'] === (string)($order['wo_type'] ?? '')));
        if (count($byType) > 1) {
            $byType = array_values(array_filter($byType, static fn($j) => (string)$j['contract_no'] === (string)($order['contract_no'] ?? '')));
        }
        return count($byType) === 1 ? $byType[0] : null;
    }

    /**
     * Meter work-order types: they never carry LV network laying — rule V-30 (RulesEngine: «البند 304010101 (تمديد جهد
     * منخفض) لا يُفوتر في أوامر العدادات حسب الدليل الإرشادي §6»; docs/MI-PRO-Rules-Spec.md:79).
     */
    public const METER_ONLY_TYPES = ['401', '801'];

    /**
     * ق-هـ (2) (docs/owner_questions_from_refs_2026-12-09.md, type A — MP:51-54 «الصف اللي بيطابق المرفقات», RS:79 V-30):
     * an ambiguous order (several OLAP jobs on its number, none identifiable by type / document) is resolved by the work
     * it carries: when the order has network line work (trench rows, or trench excavation 301… / cable laying 304… lines)
     * a meter-only job (METER_ONLY_TYPES) cannot be its job (V-30). The job left is the order's only when EXACTLY one job
     * is left AND it is on the order's own contract — a contract is never changed by inference (242170431: its two jobs are
     * on two contracts = C, needs UDS / SAP). Pure; NULL = still ambiguous (an exception, never a default).
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $jobs the OLAP jobs of the order's number
     * @return array<string, mixed>|null
     */
    public static function pickJobByScope(array $order, array $jobs, bool $hasLineWork): ?array
    {
        if (!$hasLineWork || count($jobs) < 2) {
            return null;
        }
        $left = array_values(array_filter($jobs, static fn(array $j): bool => !in_array((string)$j['wo_type_code'], self::METER_ONLY_TYPES, true)));
        if (count($left) !== 1 || count($left) === count($jobs)) {
            return null;
        }
        return (string)$left[0]['contract_no'] === trim((string)($order['contract_no'] ?? '')) ? $left[0] : null;
    }

    /**
     * Compares one MI PRO order header with the OLAP job(s) carrying its number.
     * status: match | diff | ambiguous (several jobs, none identifiable) | not_in_olap.
     *
     * @param array<string, mixed> $order work_orders row
     * @param array<int, array<string, mixed>> $jobs OLAP records with the same wo_number (may be empty)
     * @return array{status:string, diffs:array<string, array{0:mixed,1:mixed}>, olap_header:?array<string,mixed>, labor_ratio:?float, candidates:array<int,string>}
     */
    public static function diffOrder(array $order, array $jobs): array
    {
        $candidates = array_map(static fn($j) => $j['wo_type_code'] . '/' . $j['contract_no'] . ' (' . ($j['wo_type_name'] ?? '') . ')', $jobs);
        if ($jobs === []) {
            return ['status' => 'not_in_olap', 'diffs' => [], 'olap_header' => null, 'labor_ratio' => null, 'candidates' => []];
        }
        $olap = self::pickJob($order, $jobs);
        if ($olap === null) {
            return ['status' => 'ambiguous', 'diffs' => [], 'olap_header' => null, 'labor_ratio' => null, 'candidates' => $candidates];
        }
        $h = self::headerFromOlap($olap);
        $diffs = [];
        if ((string)($order['wo_type'] ?? '') !== (string)($h['wo_type'] ?? '')) {
            $diffs['wo_type'] = [$order['wo_type'] ?? null, $h['wo_type']];
        }
        if ((string)($order['contract_no'] ?? '') !== (string)($h['contract_no'] ?? '')) {
            $diffs['contract_no'] = [$order['contract_no'] ?? null, $h['contract_no']];
        }
        $sysYear = (int)($order['price_year'] ?? 0);
        if ($h['price_year'] === null || $sysYear !== $h['price_year']) {
            $diffs['price_year'] = [$sysYear ?: null, $h['price_year'] ?? 'عقد خارج قائمة الأسعار المعروفة'];
        }
        $sysDelivery = (string)($order['delivery_date'] ?? '');
        if ($h['delivery_date'] !== null && $sysDelivery !== '' && $sysDelivery !== $h['delivery_date']) {
            $diffs['delivery_date'] = [$sysDelivery, $h['delivery_date']];
        }
        $labor = $h['labor_cost'];
        $total = isset($order['contractor_total']) ? (float)$order['contractor_total'] : null;
        $ratio = ($labor !== null && $labor > 0 && $total !== null) ? round($total / $labor, 3) : null;
        return ['status' => $diffs === [] ? 'match' : 'diff', 'diffs' => $diffs, 'olap_header' => $h, 'labor_ratio' => $ratio, 'candidates' => count($jobs) > 1 ? $candidates : []];
    }

    /**
     * Distinct OLAP work-order types (the official dictionary) with order counts.
     *
     * @param array<string, array<string, mixed>> $records
     * @return array<string, array{type_code:string, type_name:string, olap_count:int}>
     */
    public static function typeDictionary(array $records): array
    {
        $types = [];
        foreach ($records as $r) {
            $code = (string)($r['wo_type_code'] ?? '');
            if ($code === '') {
                continue;
            }
            if (!isset($types[$code])) {
                $types[$code] = ['type_code' => $code, 'type_name' => (string)($r['wo_type_name'] ?? ''), 'olap_count' => 0];
            }
            $types[$code]['olap_count']++;
        }
        uksort($types, static fn($a, $b) => (int)$a <=> (int)$b);
        return $types;
    }

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Creates the OLAP staging tables and (unless $withLaterColumns is false) adds the LATER_COLUMNS still missing.
     * Migration 007 passes false: the later columns belong to scripts/import_olap.php, so a re-run of 007 on a DB that
     * predates them changes nothing (run_tests 2d idempotency).
     */
    public function ensureSchema(bool $withLaterColumns = true): void
    {
        foreach (self::SCHEMA_SQL as $sql) {
            $this->pdo->exec($sql);
        }
        if (!$withLaterColumns) {
            return;
        }
        foreach ($this->stagingSchemaPlan() as $sql) {
            $this->pdo->exec($sql);
        }
    }

    /**
     * DDL still needed on an existing olap_work_orders for LATER_COLUMNS. Empty = the staging table is up to date
     * (or does not exist yet: SCHEMA_SQL creates it with every column).
     *
     * @return list<string>
     */
    public function stagingSchemaPlan(): array
    {
        $have = $this->stagingColumns();
        if ($have === []) {
            return [];
        }
        $add = [];
        foreach (self::LATER_COLUMNS as $col => $ddl) {
            if (!isset($have[$col])) {
                $add[] = "ADD COLUMN {$col} {$ddl}";
            }
        }
        return $add === [] ? [] : ['ALTER TABLE olap_work_orders ' . implode(', ', $add)];
    }

    /** @return array<string, true> the columns of olap_work_orders (empty when the table does not exist) */
    private function stagingColumns(): array
    {
        try {
            $cols = $this->pdo->query('SHOW COLUMNS FROM olap_work_orders')->fetchAll(PDO::FETCH_COLUMN);
        } catch (\PDOException) {
            return [];
        }
        return array_fill_keys(array_map('strval', $cols), true);
    }

    /**
     * Upserts OLAP records into the staging table (does NOT touch work_orders). Only the columns the table has are
     * written (a LATER_COLUMNS field waits for ensureSchema()). Idempotent: a re-run with the same records changes no row.
     *
     * @param array<string, array<string, mixed>> $records
     */
    public function importToStaging(array $records, string $sourceFiles, bool $dryRun = false): int
    {
        $have = $this->stagingColumns();
        $cols = array_values(array_filter(
            array_unique(array_merge(['wo_number'], array_values(self::HEADER_FIELDS))),
            static fn(string $c): bool => $have === [] || isset($have[$c])
        ));
        $place = implode(',', array_map(static fn($c) => ':' . $c, $cols));
        $upd = implode(',', array_map(static fn($c) => "{$c} = VALUES({$c})", array_merge(array_diff($cols, ['wo_number']), ['source_files'])));
        $stmt = $this->pdo->prepare('INSERT INTO olap_work_orders (' . implode(',', $cols) . ', source_files) VALUES (' . $place . ', :source_files) ON DUPLICATE KEY UPDATE ' . $upd);
        $n = 0;
        $this->pdo->beginTransaction();
        try {
            foreach ($records as $rec) {
                $params = [':source_files' => $sourceFiles];
                foreach ($cols as $c) {
                    $params[':' . $c] = $rec[$c] ?? null;
                }
                $stmt->execute($params);
                $n++;
            }
            $dryRun ? $this->pdo->rollBack() : $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $n;
    }

    /**
     * Upserts the type dictionary names and counts. The BOQ-scenario mapping (boq_scenario / mapping_status / notes)
     * is NEVER overwritten here — it is set only by the reviewed dictionary (see olap_wo_types seed).
     *
     * @param array<string, array{type_code:string, type_name:string, olap_count:int}> $types
     */
    public function syncTypeCounts(array $types, bool $dryRun = false): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO olap_wo_types (type_code, type_name, olap_count) VALUES (:c, :n, :k) ON DUPLICATE KEY UPDATE type_name = VALUES(type_name), olap_count = VALUES(olap_count)');
        $this->pdo->beginTransaction();
        try {
            foreach ($types as $t) {
                $stmt->execute([':c' => $t['type_code'], ':n' => $t['type_name'], ':k' => $t['olap_count']]);
            }
            $dryRun ? $this->pdo->rollBack() : $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return count($types);
    }

    /**
     * DDL still needed on work_orders for OLAP-sourced headers (migration 010). Empty = schema ready.
     * header_source / office_name / olap_synced_at are added; price_year becomes NULL-able (NULL = the contract is not
     * in CatalogRepository::CONTRACT_PRICE_YEARS → year unknown, never guessed); index idx_work_orders_scope.
     *
     * @return array<int, string>
     */
    public function workOrderHeaderSchemaPlan(): array
    {
        $cols = [];
        foreach ($this->pdo->query('SHOW COLUMNS FROM work_orders')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[(string)$c['Field']] = $c;
        }
        $alter = [];
        if (!isset($cols['header_source'])) {
            $alter[] = "ADD COLUMN header_source ENUM('manual','olap') NOT NULL DEFAULT 'manual' AFTER price_list_ref";
        }
        if (!isset($cols['olap_synced_at'])) {
            $alter[] = 'ADD COLUMN olap_synced_at DATETIME NULL AFTER header_source';
        }
        if (!isset($cols['office_name'])) {
            $alter[] = 'ADD COLUMN office_name VARCHAR(200) NULL AFTER region';
        }
        // NULL-able with NO default: unknown year = NULL, never a silent 2026 (both INSERTs set price_year explicitly).
        if (isset($cols['price_year']) && (strtoupper((string)$cols['price_year']['Null']) !== 'YES' || $cols['price_year']['Default'] !== null)) {
            $alter[] = 'MODIFY COLUMN price_year SMALLINT UNSIGNED NULL DEFAULT NULL';
        }
        // ~22k header-only rows: BOQ counts / queues filter on operational_stage (WorkOrderRepository::boqScopeSql)
        // and the list pages the header-only rows by date — both served by this index instead of a table scan.
        $idx = array_column($this->pdo->query('SHOW INDEX FROM work_orders')->fetchAll(PDO::FETCH_ASSOC), 'Key_name');
        if (!in_array('idx_work_orders_scope', $idx, true)) {
            $alter[] = 'ADD KEY idx_work_orders_scope (operational_stage, deleted_at, updated_at)';
        }
        return $alter === [] ? [] : ['ALTER TABLE work_orders ' . implode(', ', $alter)];
    }

    /**
     * Phase 1 step 2 (migration 010; re-usable for every later OLAP refresh): the header of EVERY contractor work
     * order comes from أولاب (OLAP) — the staged olap_work_orders, key (number + type + contract).
     *
     *  1. Existing BOQ orders: diffOrder/pickJob against the jobs of their number. match/diff → type, contract,
     *     price year (CONTRACT_PRICE_YEARS, NULL if unknown), price_list_ref, delivery date (only if OLAP has one),
     *     office, header_source='olap', olap_synced_at. Ambiguous → resolved ONLY by a document named
     *     «<number>-<type>» (e.g. materials-review-262089911-430.csv) or — with $resolveByScope (migration 065, ق-هـ) —
     *     by the order's line work (pickJobByScope, V-30) on a non-locked order; otherwise an exception. not_in_olap and key
     *     collisions → unchanged, exception. Year changed on a non-approved order → BOQ repriced to the new year.
     *     One audit event per changed order (old and new header).
     *  2. Header-only rows refreshed from OLAP (office / date / year) when they differ.
     *  3. Every other OLAP job → a header-only row (operational_stage 'olap_header', status 'review'), batch-inserted,
     *     one summary audit event. Jobs of a number whose existing order is unresolved are held back (exception).
     * Status / labor / materials / certificate stay in olap_work_orders (read by the key when needed).
     *
     * Everything runs in ONE transaction; $dryRun rolls it back after measuring. If the schema of migration 010 is
     * missing (dry-run before the DDL), the run is plan-only for what needs the new columns: header rows are updated
     * without them, unknown-year updates and the inserts are counted, not executed. Idempotent: a second run changes 0 rows.
     *
     * $onlyOrderIds (migration 065, ق-هـ — review M3): only those existing orders are looked at in step 1, and steps 2 / 3
     * (header-only rows) are skipped — the targeted run touches nothing else — unless $headerRowNumbers is given: then
     * steps 2 / 3 run on the OLAP jobs of those work-order numbers only (065: the other job of each number it settled gets
     * its header-only row in the same run, as the full sync of 010 would insert it; a number still held back stays held).
     * $headerRowNumbers = null keeps the full steps 2 / 3 of a full run. $beforeCommit(array $report) runs inside
     * the same transaction just before the commit / dry-run rollback (money and rules are measured there, in a dry-run
     * too); throwing from it rolls everything back.
     *
     * @param list<int>|null $onlyOrderIds
     * @param list<string>|null $headerRowNumbers
     * @return array<string, mixed> report (see migration 010 for the markdown rendering)
     */
    public function syncWorkOrderHeaders(bool $dryRun = false, bool $resolveByScope = false, ?array $onlyOrderIds = null, ?callable $beforeCommit = null, ?array $headerRowNumbers = null): array
    {
        $t0 = microtime(true);
        $schemaReady = $this->workOrderHeaderSchemaPlan() === [];
        $adminId = $this->pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($adminId === false) {
            throw new RuntimeException('لا يوجد مستخدم بدور admin لتسجيل رؤوس أوامر أولاب (created_by).');
        }
        $adminId = (int)$adminId;
        $now = date('Y-m-d H:i:s');
        $headerStage = WorkOrderRepository::STAGE_OLAP_HEADER;
        $keyOf = static fn(string $n, string $t, string $c): string => mb_strtolower(trim($n) . '|' . trim($t) . '|' . trim($c));

        // OLAP jobs (staged), grouped by number
        $jobs = $this->pdo->query('SELECT wo_number, wo_type_code, wo_type_name, contract_no, office_name, delivered_to_contractor_at, wo_status, labor_cost, materials_issued_cost FROM olap_work_orders ORDER BY wo_number, wo_type_code, contract_no')->fetchAll(PDO::FETCH_ASSOC);
        $byNumber = self::groupByWoNumber($jobs);

        $report = [
            'db' => (string)$this->pdo->query('SELECT DATABASE()')->fetchColumn(), 'dry_run' => $dryRun, 'schema_ready' => $schemaReady,
            'olap_jobs' => count($jobs), 'olap_numbers' => count($byNumber),
            'existing' => ['match' => 0, 'diff' => 0, 'ambiguous' => 0, 'not_in_olap' => 0, 'resolved_by_document' => 0] + ($resolveByScope ? ['resolved_by_scope' => 0] : []),
            'changed' => [], 'unchanged_synced' => 0, 'exceptions' => [], 'held_back_jobs' => 0,
            'header_only_refreshed' => 0, 'header_only_orphans' => 0,
            'inserted' => 0, 'inserted_by_contract' => [], 'unknown_year_contracts' => [], 'reprice' => [],
        ];

        $sel = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id');
        $keyOwner = $this->pdo->prepare('SELECT id FROM work_orders WHERE wo_number = :n AND wo_type = :t AND contract_no = :c AND id <> :id LIMIT 1');
        $docs = $this->pdo->prepare('SELECT original_name FROM wo_documents WHERE work_order_id = :id AND deleted_at IS NULL ORDER BY id');
        $updSql = 'UPDATE work_orders SET wo_type = :t, contract_no = :c, price_year = :y, price_list_ref = :ref, delivery_date = :d'
            . ($schemaReady ? ', office_name = :o, header_source = \'olap\', olap_synced_at = :at' : '') . ' WHERE id = :id';
        $upd = $this->pdo->prepare($updSql);
        $audit = new AuditLogger($this->pdo);
        $boqRepo = new BoqRepository($this->pdo);
        $heldNumbers = [];

        $this->pdo->beginTransaction();
        try {
            // ---- 1. existing BOQ orders (header-only rows are refreshed in step 2)
            $orders = $this->pdo->query("SELECT * FROM work_orders WHERE deleted_at IS NULL AND operational_stage <> '{$headerStage}' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
            if ($onlyOrderIds !== null) {
                $only = array_flip(array_map('intval', $onlyOrderIds));
                $orders = array_values(array_filter($orders, static fn(array $o): bool => isset($only[(int)$o['id']])));
            }
            foreach ($orders as $o) {
                $num = (string)$o['wo_number'];
                $numJobs = $byNumber[$num] ?? [];
                $d = self::diffOrder($o, $numJobs);
                $report['existing'][$d['status']]++;
                if ($d['status'] === 'not_in_olap') {
                    $report['exceptions'][] = ['kind' => 'not_in_olap', 'id' => (int)$o['id'], 'wo_number' => $num, 'header' => $o['wo_type'] . ' / ' . $o['contract_no'], 'detail' => 'رقم الأمر غير موجود في أولاب'];
                    continue;
                }
                $job = null;
                $evidence = '';
                if ($d['status'] === 'ambiguous') {
                    // resolved only by the order's own documents: «<number>-<type>» in a file name
                    $docs->execute([':id' => (int)$o['id']]);
                    $types = [];
                    foreach ($docs->fetchAll(PDO::FETCH_COLUMN) as $fn) {
                        if (preg_match_all('/(?<!\d)' . preg_quote($num, '/') . '-(\d{3})(?!\d)/u', (string)$fn, $mm)) {
                            foreach ($mm[1] as $t) {
                                $types[$t][] = (string)$fn;
                            }
                        }
                    }
                    $jobTypes = array_map(static fn($j) => (string)$j['wo_type_code'], $numJobs);
                    $types = array_intersect_key($types, array_flip($jobTypes));
                    if (count($types) === 1) {
                        $t = (string)array_key_first($types);
                        $job = self::pickJob(['wo_type' => $t, 'contract_no' => $o['contract_no']], $numJobs);
                        $evidence = 'نوع ' . $t . ' من اسم المستند «' . $types[$t][0] . '»';
                    }
                    $byScope = false;
                    if ($job === null && $resolveByScope && $types === [] && !$this->isLockedOrder($o)) {
                        $job = self::pickJobByScope($o, $numJobs, $this->hasLineWork((int)$o['id']));
                        if ($job !== null) {
                            $byScope = true;
                            $evidence = 'نوع ' . $job['wo_type_code'] . ' بقاعدة V-30: أوامر العدادات (' . implode('/', self::METER_ONLY_TYPES)
                                . ') ما فيهاش تمديد شبكة، والأمر عليه حفر / تمديد — ق-هـ (docs/owner_questions_from_refs_2026-12-09.md)';
                        }
                    }
                    if ($job === null) {
                        $report['exceptions'][] = ['kind' => 'ambiguous', 'id' => (int)$o['id'], 'wo_number' => $num, 'header' => $o['wo_type'] . ' / ' . $o['contract_no'],
                            'detail' => 'المرشحون: ' . implode('، ', $d['candidates']) . ($types === [] ? ' — لا يوجد مستند باسم «' . $num . '-<النوع>»' : ' — أنواع المستندات: ' . implode('، ', array_keys($types)))];
                        $heldNumbers[$num] = true;
                        continue;
                    }
                    $report['existing'][$byScope ? 'resolved_by_scope' : 'resolved_by_document']++;
                } else {
                    $job = self::pickJob($o, $numJobs);
                }

                $h = self::headerFromOlap($job);
                $newYear = $h['price_year'];
                $new = [
                    'wo_type' => (string)$h['wo_type'], 'contract_no' => (string)$h['contract_no'], 'price_year' => $newYear,
                    'price_list_ref' => CatalogRepository::priceListRef($newYear),
                    'delivery_date' => $h['delivery_date'] ?? ($o['delivery_date'] !== null ? (string)$o['delivery_date'] : null),
                    'office_name' => $h['office'],
                ];
                $old = [
                    'wo_type' => (string)$o['wo_type'], 'contract_no' => (string)$o['contract_no'], 'price_year' => $o['price_year'] !== null ? (int)$o['price_year'] : null,
                    'price_list_ref' => (string)$o['price_list_ref'], 'delivery_date' => $o['delivery_date'] !== null ? (string)$o['delivery_date'] : null,
                    'office_name' => $o['office_name'] ?? null,
                ];
                $same = $new === $old && ($o['header_source'] ?? 'manual') === 'olap';
                if ($same) {
                    $report['unchanged_synced']++;
                    continue;
                }
                $keyChanged = $keyOf($num, $old['wo_type'], $old['contract_no']) !== $keyOf($num, $new['wo_type'], $new['contract_no']);
                if ($keyChanged) {
                    $keyOwner->execute([':n' => $num, ':t' => $new['wo_type'], ':c' => $new['contract_no'], ':id' => (int)$o['id']]);
                    $owner = $keyOwner->fetchColumn();
                    if ($owner !== false) {
                        $report['exceptions'][] = ['kind' => 'collision', 'id' => (int)$o['id'], 'wo_number' => $num, 'header' => $old['wo_type'] . ' / ' . $old['contract_no'],
                            'detail' => 'المفتاح الجديد ' . $new['wo_type'] . ' / ' . $new['contract_no'] . ' مستخدم في أمر آخر (id ' . (int)$owner . ')'];
                        $heldNumbers[$num] = true;
                        continue;
                    }
                }
                if (!$schemaReady && $newYear === null) {
                    $report['exceptions'][] = ['kind' => 'plan_only', 'id' => (int)$o['id'], 'wo_number' => $num, 'header' => $old['wo_type'] . ' / ' . $old['contract_no'],
                        'detail' => 'سيُضبط إلى ' . $new['wo_type'] . ' / ' . $new['contract_no'] . ' بسنة غير معروفة (NULL) بعد تطبيق مخطط 010'];
                    continue;
                }
                $params = [':t' => $new['wo_type'], ':c' => $new['contract_no'], ':y' => $newYear, ':ref' => $new['price_list_ref'], ':d' => $new['delivery_date'], ':id' => (int)$o['id']];
                if ($schemaReady) {
                    $params[':o'] = $new['office_name'];
                    $params[':at'] = $now;
                }
                $upd->execute($params);

                // reprice when the price-list year changed (known new year only; approved orders are never repriced)
                $oldYear = CatalogRepository::detectPriceYear($o);
                $repriced = null;
                $repriceNote = '';
                if ($newYear !== null && $newYear !== $oldYear) {
                    if ((string)$o['status'] === 'approved') {
                        $repriceNote = 'معتمد — لم يُعد تسعيره';
                    } else {
                        $sel->execute([':id' => (int)$o['id']]);
                        $repriced = $boqRepo->repriceForOrderContract((int)$o['id'], (array)$sel->fetch(PDO::FETCH_ASSOC));
                        $repriceNote = "أُعيد تسعير {$repriced['updated']} بند بأسعار {$repriced['year']}" . ($repriced['missing_price'] > 0 ? " ({$repriced['missing_price']} بلا سعر)" : '');
                    }
                } elseif ($newYear === null) {
                    $repriceNote = 'سنة العقد غير معروفة — لم يُعد التسعير';
                }
                $sel->execute([':id' => (int)$o['id']]);
                $after = (array)$sel->fetch(PDO::FETCH_ASSOC);
                $audit->log((int)$o['id'], 'data.wo_header_from_olap', null, 'system',
                    $old + ['header_source' => $o['header_source'] ?? 'manual', 'contractor_total' => $o['contractor_total'], 'consultant_total' => $o['consultant_total']],
                    $new + ['header_source' => 'olap', 'contractor_total' => $after['contractor_total'] ?? null, 'consultant_total' => $after['consultant_total'] ?? null, 'reprice' => $repriced],
                    'المرحلة 1 الخطوة 2 (migration ' . ($resolveByScope ? '065' : '010') . '): رأس أمر العمل من أولاب (OLAP) — نظام التوزيع، المفتاح رقم + نوع + عقد' . ($evidence !== '' ? ' — ' . $evidence : ''));
                $report['changed'][] = [
                    'id' => (int)$o['id'], 'wo_number' => $num, 'status' => (string)$o['status'], 'olap_status' => $d['status'], 'evidence' => $evidence,
                    'old' => $old, 'new' => $new, 'key_changed' => $keyChanged,
                    'totals_before' => [(float)$o['contractor_total'], (float)$o['consultant_total']],
                    'totals_after' => [(float)($after['contractor_total'] ?? 0), (float)($after['consultant_total'] ?? 0)],
                    'reprice' => $repriceNote,
                ];
            }

            // steps 2 / 3 (header-only rows) in a full run; a targeted run ($onlyOrderIds) touches its orders only, plus the
            // header-only rows of $headerRowNumbers when given (065: the other OLAP jobs of the numbers it settled)
            $rowJobs = $jobs;
            if ($headerRowNumbers !== null) {
                $rowNumbers = array_flip(array_map(static fn($n): string => trim((string)$n), $headerRowNumbers));
                $rowJobs = array_values(array_filter($jobs, static fn(array $j): bool => isset($rowNumbers[trim((string)$j['wo_number'])])));
            }
            if ($onlyOrderIds === null || $headerRowNumbers !== null) {
                // keys present after step 1 (every row, deleted included — the unique key covers them all)
                $present = [];
                $headerOnly = [];
                foreach ($this->pdo->query('SELECT id, wo_number, wo_type, contract_no, price_year, price_list_ref, delivery_date, operational_stage, deleted_at'
                    . ($schemaReady ? ', office_name' : '') . ' FROM work_orders')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $k = $keyOf((string)$r['wo_number'], (string)$r['wo_type'], (string)$r['contract_no']);
                    $present[$k] = true;
                    if ((string)$r['operational_stage'] === $headerStage && $r['deleted_at'] === null
                        && ($headerRowNumbers === null || isset($rowNumbers[trim((string)$r['wo_number'])]))) {
                        $headerOnly[$k] = $r;
                    }
                }

                // ---- 2. refresh header-only rows from OLAP (later OLAP refreshes)
                $olapKeys = [];
                if ($schemaReady) {
                    $ref = $this->pdo->prepare('UPDATE work_orders SET price_year = :y, price_list_ref = :ref, delivery_date = :d, office_name = :o, olap_synced_at = :at WHERE id = :id');
                    foreach ($rowJobs as $j) {
                        $k = $keyOf((string)$j['wo_number'], (string)$j['wo_type_code'], (string)$j['contract_no']);
                        $olapKeys[$k] = true;
                        if (!isset($headerOnly[$k])) {
                            continue;
                        }
                        $r = $headerOnly[$k];
                        $h = self::headerFromOlap($j);
                        $y = $h['price_year'];
                        $cur = [$r['price_year'] !== null ? (int)$r['price_year'] : null, (string)$r['price_list_ref'], $r['delivery_date'], $r['office_name']];
                        $tgt = [$y, CatalogRepository::priceListRef($y), $h['delivery_date'], $h['office']];
                        if ($cur !== $tgt) {
                            $ref->execute([':y' => $y, ':ref' => $tgt[1], ':d' => $h['delivery_date'], ':o' => $h['office'], ':at' => $now, ':id' => (int)$r['id']]);
                            $report['header_only_refreshed']++;
                        }
                    }
                    $report['header_only_orphans'] = count(array_diff_key($headerOnly, $olapKeys));
                }

                // ---- 3. header-only rows for every other OLAP job (batch insert)
                $rows = [];
                foreach ($rowJobs as $j) {
                    $num = (string)$j['wo_number'];
                    $k = $keyOf($num, (string)$j['wo_type_code'], (string)$j['contract_no']);
                    if (isset($present[$k])) {
                        continue;
                    }
                    if (isset($heldNumbers[$num])) {
                        $report['held_back_jobs']++;
                        continue;
                    }
                    $present[$k] = true;
                    $h = self::headerFromOlap($j);
                    $rows[] = [$num, (string)$h['wo_type'], (string)$h['contract_no'], $h['price_year'], CatalogRepository::priceListRef($h['price_year']), $h['delivery_date'], $h['office']];
                    $c = (string)$h['contract_no'];
                    $report['inserted_by_contract'][$c] ??= ['year' => $h['price_year'], 'jobs' => 0];
                    $report['inserted_by_contract'][$c]['jobs']++;
                }
                if ($schemaReady) {
                    foreach (array_chunk($rows, 500) as $chunk) {
                        $ph = [];
                        $vals = [];
                        foreach ($chunk as $r) {
                            $ph[] = "(?, ?, ?, ?, ?, ?, ?, 'olap', ?, 'review', '{$headerStage}', ?)";
                            array_push($vals, ...$r);
                            $vals[] = $now;
                            $vals[] = $adminId;
                        }
                        $this->pdo->prepare('INSERT INTO work_orders (wo_number, wo_type, contract_no, price_year, price_list_ref, delivery_date, office_name, header_source, olap_synced_at, status, operational_stage, created_by) VALUES ' . implode(', ', $ph))
                            ->execute($vals);
                    }
                }
                $report['inserted'] = count($rows);
                uasort($report['inserted_by_contract'], static fn($a, $b) => $b['jobs'] <=> $a['jobs']);
                foreach ($report['inserted_by_contract'] as $c => $info) {
                    if ($info['year'] === null) {
                        $report['unknown_year_contracts'][$c] = $info['jobs'];
                    }
                }
                if ($rows !== [] && $schemaReady) {
                    $audit->log(null, 'data.wo_headers_inserted_from_olap', null, 'system', null,
                        ['inserted' => count($rows), 'by_contract' => $report['inserted_by_contract'], 'operational_stage' => $headerStage, 'held_back_jobs' => $report['held_back_jobs']]
                            + ($headerRowNumbers !== null ? ['wo_numbers' => array_values(array_unique(array_column($rows, 0)))] : []),
                        $headerRowNumbers === null ? 'المرحلة 1 الخطوة 2 (migration 010): رؤوس كل أوامر المقاول من أولاب (OLAP) — صفوف رأس فقط بدون مقايسة'
                            : 'migration 065 (ق-هـ): رؤوس شغلات أولاب التانية لأرقام الأوامر اللي اتحسمت بالشغل — صفوف رأس فقط بدون مقايسة، زي ما المزامنة الكاملة (010) بتضيفها');
                }
                if ($report['header_only_refreshed'] > 0) {
                    $audit->log(null, 'data.wo_headers_refreshed_from_olap', null, 'system', null, ['refreshed' => $report['header_only_refreshed']],
                        'تحديث رؤوس أوامر أولاب (صفوف رأس فقط): المكتب / التاريخ / سنة الأسعار');
                }
            }
            if ($beforeCommit !== null) {
                $beforeCommit($report);
            }

            $dryRun ? $this->pdo->rollBack() : $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $report['seconds'] = round(microtime(true) - $t0, 2);
        return $report;
    }

    /**
     * Approved / delivered order (same test as scripts/recalc_all.php): status approved, an approved version, or a
     * certificate / invoice / collection on its financial lifecycle — the scope rule never touches it.
     *
     * @param array<string, mixed> $order
     */
    private function isLockedOrder(array $order): bool
    {
        return self::lockedOrder($this->pdo, (int)$order['id'], (string)($order['status'] ?? ''));
    }

    /**
     * The one approved / delivered test, shared (batch 27b review L4a of 0f3f2b89: TrenchCalcEngine uses it too):
     * status approved, a version, or a certificate / invoice / collection on its financial lifecycle. $status = the
     * order's status when the caller has it (null = read it).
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

    /**
     * Whether the order carries network line work (pickJobByScope): an active trench row, or an active BOQ line of trench
     * excavation (301…) or cable laying (304…).
     */
    private function hasLineWork(int $workOrderId): bool
    {
        $st = $this->pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_trench_rows WHERE work_order_id = :a)
            + (SELECT COUNT(*) FROM wo_boq_items WHERE work_order_id = :b AND (item_code LIKE '301%' OR item_code LIKE '304%') AND quantity > 0)");
        $st->execute([':a' => $workOrderId, ':b' => $workOrderId]);
        return (int)$st->fetchColumn() > 0;
    }

    /**
     * All staged OLAP jobs carrying this work-order number (empty if none, or if migration 007 is not applied).
     *
     * @return array<int, array<string, mixed>>
     */
    public function findStaged(string $woNumber): array
    {
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM olap_work_orders WHERE wo_number = :w ORDER BY wo_type_code, contract_no');
            $stmt->execute([':w' => trim($woNumber)]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return []; // staging table not created yet (migration 007 not applied)
        }
    }
}
