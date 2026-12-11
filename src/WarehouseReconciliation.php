<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * موازنة المستودع (board item 5, coordinator 2026-12-11; owner 2026-12-11 «المطلوب صرف والمطلوب إرجاع… في جدول واحد»).
 * Ported from the owner's xcutor warehouse request (D:\HORUS ACOS\apps\xcutor\app\warehouse_request.py::calculate):
 *
 *   الصافي = المصروف − المنفّذ − المرتجع
 *     المصروف  = «المصروف من الكهرباء» of the order's warehouse statement (بيان المستودع) — that document only
 *     المنفّذ   = EXEC, the surveyed quantity (SmartSuggestionEngine::withMaterialExec, the materials tab's «المنفذة»)
 *     المرتجع  = «الرجيع» of the same warehouse statement
 *   سالب ← «مطلوب صرفه» (|الصافي|) · موجب ← «مطلوب إرجاعه» · صفر ← «متوازن» · any missing value ← «معلّق» + the reason.
 *
 * Each column comes from one document, never a fallback between sources (owner rule 2026-12-09); a value that was not
 * read stays empty with its reason — never 0. «المستخدم بالموقع» of the statement is a comparison column only.
 * Display and reading only: nothing is written, no price, no blocker, no readiness point.
 */
final class WarehouseReconciliation
{
    public const STATUS_LABELS = [
        'issue'    => 'مطلوب صرفه',
        'return'   => 'مطلوب إرجاعه',
        'balanced' => 'متوازن',
        'pending'  => 'معلّق',
    ];

    public const NO_STATEMENT = 'مفيش بيان مستودع مرفق';
    public const NOT_IN_STATEMENT = 'المادة مش في بيان المستودع';
    public const NOT_IN_MATERIALS = 'في بيان المستودع ومش في مواد الأمر';

    private const EPS = 0.0005;

    /**
     * One row per material of the order (its materials, then the statement's codes that are not on the order).
     *
     * @param array<int, array<string, mixed>> $materials wo_materials rows through SmartSuggestionEngine::withMaterialExec
     * @param array<int, array<string, mixed>> $ocrRows   wo_ocr_results rows of the order (OcrService::listByOrder)
     * @return list<array{code:string,description:string,unit:string,group:string,issued:?float,exec:?float,returned:?float,used_site:?float,net:?float,quantity:?float,status:string,reasons:list<string>}>
     */
    public static function forOrder(array $materials, array $ocrRows): array
    {
        $statement = self::statementByCode($ocrRows);
        $rows = [];
        $seen = [];
        foreach ($materials as $m) {
            $code = trim((string)($m['material_code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $n = self::norm($code);
            if (isset($seen[$n])) {
                continue;
            }
            $seen[$n] = true;
            $exec = isset($m['exec_qty']) && $m['exec_qty'] !== null && $m['exec_qty'] !== '' ? (float)$m['exec_qty'] : null;
            $execWhy = $exec === null ? 'الكمية المنفّذة (الحصر) مش متاحة' . (trim((string)($m['exec_hint'] ?? '')) !== '' ? ': ' . trim((string)$m['exec_hint']) : '') : null;
            $rows[] = self::row($code, MaterialCatalog::descriptionOf($m), MaterialCatalog::unitOf($m), $exec, $execWhy, $statement, $n);
        }
        if ($statement !== null) {
            foreach ($statement as $n => $s) {
                if (isset($seen[$n])) {
                    continue;
                }
                $cat = MaterialCatalog::lookup($s['code']);
                $rows[] = self::row($s['code'], (string)($cat['description'] ?? ''), (string)($cat['unit'] ?? ''), null, self::NOT_IN_MATERIALS, $statement, (string)$n); // a numeric code key is an int in PHP
            }
        }
        return $rows;
    }

    /**
     * @param array<string, array<string, mixed>>|null $statement statementByCode()
     */
    private static function row(string $code, string $desc, string $unit, ?float $exec, ?string $execWhy, ?array $statement, string $n): array
    {
        $cat = MaterialCatalog::lookup($code);
        $out = ['code' => $code, 'description' => $desc, 'unit' => $unit, 'group' => (string)($cat['group_code'] ?? ''),
            'issued' => null, 'exec' => $exec, 'returned' => null, 'used_site' => null, 'net' => null, 'quantity' => null,
            'status' => 'pending', 'reasons' => [], 'notes' => []];
        if ($statement === null) {
            $out['reasons'][] = self::NO_STATEMENT;
        } elseif (!isset($statement[$n])) {
            $out['reasons'][] = self::NOT_IN_STATEMENT;
        } else {
            $s = $statement[$n];
            $out['issued'] = $s['issued'];
            $out['returned'] = $s['returned'];
            $out['used_site'] = $s['used'];
            $out['notes'] = $s['notes']; // «المستخدم بالموقع» = comparison only: a disagreement is a note, never «معلّق»
            foreach ($s['reasons'] as $r) {
                $out['reasons'][] = $r;
            }
            if ($s['issued'] === null && $s['reasons'] === []) {
                $out['reasons'][] = 'المصروف ما اتقراش من بيان المستودع';
            }
            if ($s['returned'] === null && $s['reasons'] === []) {
                $out['reasons'][] = 'الرجيع ما اتقراش من بيان المستودع';
            }
        }
        if ($execWhy !== null) {
            $out['reasons'][] = $execWhy;
        }
        if ($out['reasons'] !== [] || $out['issued'] === null || $out['returned'] === null || $exec === null) {
            $out['reasons'] = array_values(array_unique($out['reasons']));
            return $out;
        }
        $net = round($out['issued'] - $exec - $out['returned'], 4);
        $out['net'] = $net;
        $out['quantity'] = abs($net);
        $out['status'] = abs($net) < self::EPS ? 'balanced' : ($net < 0 ? 'issue' : 'return');
        return $out;
    }

    /**
     * The order's warehouse statements per material code: «المصروف» / «الرجيع» / «المستخدم بالموقع» as printed. A row that
     * does not add up (OcrService::warehouseIdentity fault) or two readings that disagree give no value and a reason.
     * A cell that was not read stays null. null = no warehouse statement read on the order.
     *
     * @param array<int, array<string, mixed>> $ocrRows
     * @return array<string, array{code:string,issued:?float,returned:?float,used:?float,reasons:list<string>}>|null
     */
    public static function statementByCode(array $ocrRows): ?array
    {
        $screens = MaterialScreenFill::screensFromOcr($ocrRows);
        if ($screens['warehouse'] === []) {
            return null;
        }
        // review LOW-6: the employee reads the statement's file name, never «مستند #id» (OcrService::listByOrder carries it)
        $names = [];
        foreach ($ocrRows as $o) {
            $nm = trim((string)($o['original_name'] ?? ''));
            if ($nm !== '' && (int)($o['document_id'] ?? 0) > 0) {
                $names[(int)$o['document_id']] = $nm;
            }
        }
        $vals = [];
        foreach ($screens['warehouse'] as $w) {
            $n = self::norm((string)$w['code']);
            $vals[$n] ??= ['code' => (string)$w['code'], 'issued' => [], 'returned' => [], 'used' => [], 'reasons' => []];
            $num = static fn($v): ?float => $v === null || $v === '' ? null : (float)$v;
            $issued = $num($w['issued'] ?? null);
            $used = $num($w['used'] ?? null);
            $ret = $num($w['returned'] ?? null);
            $check = (string)($w['check'] ?? '');
            if ($check === '') {
                $check = OcrService::warehouseIdentity($issued, $used, $ret, $num($w['balance'] ?? null));
            }
            if ($check === 'fault') {
                $vals[$n]['reasons'][] = 'صف بيان المستودع مش متسق (المصروف − المستخدم − الرجيع ≠ المتبقي) — '
                    . (isset($names[(int)($w['doc'] ?? 0)]) ? '«' . $names[(int)$w['doc']] . '»' : 'مستند #' . (int)($w['doc'] ?? 0));
                continue;
            }
            $vals[$n]['issued'][] = $issued;
            $vals[$n]['returned'][] = $ret;
            $vals[$n]['used'][] = $used;
        }
        $out = [];
        foreach ($vals as $n => $v) {
            $one = static function (array $xs, string $what, array &$reasons): ?float {
                $xs = array_values(array_filter($xs, static fn($x): bool => $x !== null));
                if ($xs === []) {
                    return null;
                }
                foreach ($xs as $x) {
                    if (abs($x - $xs[0]) >= self::EPS) {
                        $reasons[] = "{$what}: قراءتين مختلفتين في بيان المستودع (" . implode(' / ', array_map(static fn(float $y): string => (string)$y, $xs)) . ')';
                        return null;
                    }
                }
                return $xs[0];
            };
            $reasons = $v['reasons'];
            $issued = $one($v['issued'], 'المصروف', $reasons);
            $returned = $one($v['returned'], 'الرجيع', $reasons);
            $notes = [];
            $used = $one($v['used'], 'المستخدم بالموقع', $notes);
            $out[$n] = ['code' => $v['code'], 'issued' => $issued, 'returned' => $returned, 'used' => $used, 'reasons' => array_values(array_unique($reasons)), 'notes' => $notes];
        }
        return $out;
    }

    /**
     * S-12 «مرتجع مقترح» (SmartSuggestionEngine::buildReturnMaterialSuggestions) merged here (coordinator 2026-12-11,
     * «التوحيد بدل التكديس»): with a warehouse statement on the order the reconciliation is the only source of a return,
     * so the estimate is dropped; without one it is shown inside the same section as «تقدير مبدئي (مفيش بيان مستودع)».
     *
     * @param list<array<string, mixed>> $s12    buildReturnMaterialSuggestions() rows
     * @param list<array<string, mixed>> $ocrRows the order's OCR rows
     * @return list<array<string, mixed>>
     */
    public static function returnEstimates(array $s12, array $ocrRows): array
    {
        return self::statementByCode($ocrRows) === null ? array_values($s12) : [];
    }

    /**
     * @param list<array<string, mixed>> $rows forOrder()
     * @return array<string, int> count per status (STATUS_LABELS keys)
     */
    public static function counts(array $rows): array
    {
        $c = array_fill_keys(array_keys(self::STATUS_LABELS), 0);
        foreach ($rows as $r) {
            $c[$r['status']]++;
        }
        return $c;
    }

    /**
     * The CSV of /warehouse/export (design §5; review LOW-7): the header then one row per portfolio row, every cell through
     * Helpers::csvSafeRow (a text cell starting = + - @ / tab / CR gets a leading «'» — a material description, a code or a
     * reason read from a document never runs as a formula); a missing value stays blank, never 0.
     *
     * @param list<array<string, mixed>> $rows portfolio() rows
     * @return list<list<string>>
     */
    public static function exportCsvRows(array $rows): array
    {
        $n = static fn(?float $v): string => $v === null ? '' : number_format($v, 2, '.', '');
        $out = [Helpers::csvSafeRow(['أمر العمل', 'النوع', 'العقد', 'كود المادة', 'كود المجموعة', 'الوصف', 'الوحدة', 'المصروف', 'المنفّذ', 'المرتجع', 'الصافي', 'الإجراء', 'الكمية المطلوبة', 'المستخدم بالموقع', 'السبب'])];
        foreach ($rows as $r) {
            $out[] = Helpers::csvSafeRow([(string)$r['wo_number'], (string)$r['wo_type'], (string)$r['contract_no'], (string)$r['code'], (string)$r['group'],
                (string)$r['description'], (string)$r['unit'], $n($r['issued']), $n($r['exec']), $n($r['returned']), $n($r['net']),
                self::STATUS_LABELS[$r['status']], $r['status'] === 'balanced' ? '' : $n($r['quantity']),
                $n($r['used_site']), implode(' · ', array_merge($r['reasons'], $r['notes']))]);
        }
        return $out;
    }

    /**
     * Every order (not archived) that has materials or a warehouse statement, one row per (order × material), in
     * work-order order. Read-only.
     *
     * @return list<array<string, mixed>> forOrder() rows + order_id / wo_number / wo_type / contract_no
     */
    public static function portfolio(PDO $pdo): array
    {
        $ids = $pdo->query("
            SELECT o.id FROM work_orders o
            WHERE o.deleted_at IS NULL AND (
                EXISTS (SELECT 1 FROM wo_materials m WHERE m.work_order_id = o.id)
                OR EXISTS (SELECT 1 FROM wo_ocr_results r WHERE r.work_order_id = o.id AND (r.extracted_text LIKE '%المستخدم بالموقع%' OR r.extracted_items_json LIKE '%WAREHOUSE:%'))
            )
            ORDER BY o.wo_number, o.id
        ")->fetchAll(PDO::FETCH_COLUMN);
        if ($ids === []) {
            return [];
        }
        $catalog = new CatalogRepository($pdo);
        $boqRepo = new BoqRepository($pdo);
        $excel = new ExcelParserService($pdo, $catalog, $boqRepo);
        $ocr = new OcrService($pdo);
        $links = new MaterialLinkRepository($pdo);
        $orderStmt = $pdo->prepare('SELECT id, wo_number, wo_type, contract_no, price_year FROM work_orders WHERE id = :id');
        $out = [];
        foreach ($ids as $id) {
            $id = (int)$id;
            $orderStmt->execute([':id' => $id]);
            $o = $orderStmt->fetch();
            if ($o === false) {
                continue;
            }
            $mats = SmartSuggestionEngine::withMaterialExec($excel->listMaterials($id), $boqRepo->listByOrder($id), (string)($o['wo_type'] ?? ''), $links, (int)($o['price_year'] ?? 2026));
            foreach (self::forOrder($mats, $ocr->listByOrder($id)) as $r) {
                $out[] = $r + ['order_id' => $id, 'wo_number' => (string)$o['wo_number'], 'wo_type' => (string)$o['wo_type'], 'contract_no' => (string)$o['contract_no']];
            }
        }
        return $out;
    }

    /** One code key with the materials tab (MaterialScreenFill::norm). */
    private static function norm(string $code): string
    {
        return MaterialScreenFill::norm($code);
    }
}
