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
    ];

    public const NUMERIC_FIELDS = ['labor_cost', 'materials_issued_cost', 'materials_unissued_cost', 'certificate_amount', 'total_cost', 'indirect_cost', 'penalty_amount', 'penalty_pct', 'delay_days'];
    public const DATE_FIELDS = ['extract_date', 'delivered_to_contractor_at', 'received_from_contractor_at', 'cert_date', 'cert_approved_at', 'contractor_cert_approved_at', 'finance_approved_at', 'last_action_at'];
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
            delivered_to_contractor_at DATE NULL, received_from_contractor_at DATE NULL, cert_date DATE NULL,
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

    /** Creates the OLAP staging tables (migration 007 / test DB only). */
    public function ensureSchema(): void
    {
        foreach (self::SCHEMA_SQL as $sql) {
            $this->pdo->exec($sql);
        }
    }

    /**
     * Upserts OLAP records into the staging table (does NOT touch work_orders).
     *
     * @param array<string, array<string, mixed>> $records
     */
    public function importToStaging(array $records, string $sourceFiles, bool $dryRun = false): int
    {
        $cols = array_values(array_unique(array_merge(['wo_number'], array_values(self::HEADER_FIELDS))));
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
