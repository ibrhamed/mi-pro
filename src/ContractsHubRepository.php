<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * «الكتالوج الهندسي الشامل» = section «العقود والأسعار والتحويل» (owner's page mi_pro_2021_2026_2.html, 2026-12-10).
 * READ-ONLY view data for the hub tabs: nothing here writes, and nothing here is used by any calculation.
 *  - prices / codes / cancelled lines: contract_items (a 2021 price is the row's own price_2021, i.e. the price of its
 *    code_2021 — never the 2021 price of the same number, docs/prices2021_shift_audit_2026-12-10.md);
 *  - materials: references/materials_catalog.csv (MaterialCatalog::file(), the owner's «المواد المجمعة»);
 *  - type codes: olap_wo_types (+ Helpers::commonWoTypes); the consultant code / division / scope per type come only
 *    from the owner's file (no official table of ours holds them) and are labelled with that source;
 *  - quantities rule and excavation calculator: TrenchCalcEngine::accumulate / lvWidth / mvWidth and
 *    PricingService::resolveItemForOrder — the same functions the order pricing runs, so they can never disagree;
 *  - assemblies + BOM: the static reference docs/data/owner_catalog_reference_2026-12-10.json (source = the owner's
 *    file), display only until matched against the official SEC assembly tables.
 */
final class ContractsHubRepository
{
    public const OWNER_SOURCE = 'ملف المالك mi_pro_2021_2026_2.html';
    public const OWNER_REFERENCE_FILE = 'docs/data/owner_catalog_reference_2026-12-10.json';
    public const PER_PAGE = 50;

    /** tab key => [label, url] in the owner's order; schedule / links / sap stay on their own (old) URLs */
    public const TABS = [
        'schedule'  => ['بنود المقايسات (Schedule C)', '/catalog'],
        'assemblies' => ['البنود التجميعية + BOM', '/contracts?tab=assemblies'],
        'materials' => ['كتالوج المواد', '/contracts?tab=materials'],
        'links'     => ['ربط المواد بالبنود', '/material-links'],
        'codes'     => ['رموز المقاول ↔ الاستشاري', '/contracts?tab=codes'],
        'lists'     => ['القوائم الرسمية', '/contracts?tab=lists'],
        'qty'       => ['قاعدة الكميات (1–50 كابل)', '/contracts?tab=qty'],
        'calc'      => ['الحاسبات والإحصائيات', '/contracts?tab=calc'],
        'cancelled' => ['بنود ملغية 2026', '/contracts?tab=cancelled'],
        'sap'       => ['صرفيات SAP', '/sap'],
    ];

    /** the contract of each price year used by the excavation calculator (CatalogRepository::CONTRACT_PRICE_YEARS) */
    private const YEAR_CONTRACT = [2026 => '4400023690', 2021 => '4400014765'];

    /** @var array<string, mixed>|null */
    private static ?array $ownerRef = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function root(): string
    {
        return dirname(__DIR__);
    }

    /** @return array<string, mixed> */
    public static function ownerReference(): array
    {
        if (self::$ownerRef === null) {
            $path = self::root() . '/' . self::OWNER_REFERENCE_FILE;
            $data = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
            self::$ownerRef = is_array($data) ? $data : ['assemblies' => [], 'asmDetails' => [], 'orderTypes' => []];
        }
        return self::$ownerRef;
    }

    /** header tiles @return list<array{key:string, label:string, value:int, source:string}> */
    public function stats(): array
    {
        $one = fn(string $sql): int => (int)$this->pdo->query($sql)->fetchColumn();
        $ref = self::ownerReference();
        return [
            ['key' => 'schedule', 'label' => 'بنود عقد 2026 السارية', 'value' => $one("SELECT COUNT(*) FROM contract_items WHERE is_active = 1 AND cancelled_in_2026 = 0 AND item_code NOT LIKE '21/%'"), 'source' => 'contract_items'],
            ['key' => 'schedule', 'label' => 'بنود عقد 2021 فقط', 'value' => $one("SELECT COUNT(*) FROM contract_items WHERE is_active = 1 AND item_code LIKE '21/%'"), 'source' => 'contract_items (21/…)'],
            ['key' => 'cancelled', 'label' => 'بنود ملغية في 2026', 'value' => $one('SELECT COUNT(*) FROM contract_items WHERE is_active = 1 AND cancelled_in_2026 = 1'), 'source' => 'contract_items.cancelled_in_2026'],
            ['key' => 'assemblies', 'label' => 'البنود التجميعية', 'value' => count($ref['assemblies'] ?? []), 'source' => self::OWNER_SOURCE],
            ['key' => 'materials', 'label' => 'كتالوج المواد', 'value' => count($this->materialRows()), 'source' => 'references/materials_catalog.csv'],
            ['key' => 'links', 'label' => 'روابط المواد بالبنود', 'value' => $one('SELECT COUNT(*) FROM material_item_links'), 'source' => 'material_item_links'],
            ['key' => 'codes', 'label' => 'أنواع الأوامر', 'value' => $one('SELECT COUNT(*) FROM olap_wo_types'), 'source' => 'olap_wo_types'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{rows: list<array<string, mixed>>, total:int, page:int, pages:int}
     */
    public static function paginate(array $rows, int $page, int $perPage = self::PER_PAGE): array
    {
        $total = count($rows);
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        return ['rows' => array_slice($rows, ($page - 1) * $perPage, $perPage), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    private static function matches(string $q, string ...$fields): bool
    {
        if ($q === '') {
            return true;
        }
        foreach ($fields as $f) {
            if (mb_stripos($f, $q) !== false) {
                return true;
            }
        }
        return false;
    }

    /** contract_items for the Schedule C export (all active rows; 2021 price = the row's price_2021 = its code_2021's) */
    public function scheduleRows(string $q = ''): array
    {
        $rows = $this->pdo->query('SELECT item_code, code_2021, description, unit, category, contractor_price, consultant_price,
                price_2021, consultant_price_2021, wo_types, cancelled_in_2026 FROM contract_items WHERE is_active = 1 ORDER BY item_code')->fetchAll();
        return array_values(array_filter($rows, static fn(array $r): bool => self::matches($q, (string)$r['item_code'], (string)($r['code_2021'] ?? ''), (string)$r['description'], (string)$r['category'])));
    }

    /** owner's assemblies (+ BOM line count), filtered by code / description / a BOM material code */
    public function assemblyRows(string $q = ''): array
    {
        $ref = self::ownerReference();
        $details = $ref['asmDetails'] ?? [];
        $out = [];
        foreach ($ref['assemblies'] ?? [] as $a) {
            $code = (string)($a['code'] ?? '');
            $bom = $details[$code] ?? [];
            $hit = self::matches($q, $code, (string)($a['desc'] ?? ''), (string)($a['note'] ?? ''));
            if (!$hit && $q !== '') {
                foreach ($bom as $b) {
                    if (self::matches($q, (string)($b['item'] ?? ''), (string)($b['desc'] ?? ''))) {
                        $hit = true;
                        break;
                    }
                }
            }
            if ($hit) {
                $out[] = ['code' => $code, 'desc' => (string)($a['desc'] ?? ''), 'note' => (string)($a['note'] ?? ''), 'bom_count' => count($bom)];
            }
        }
        return $out;
    }

    /** @return list<array{item:string, desc:string, kind:string, qty:string}>|null null = no such assembly */
    public function assemblyBom(string $code): ?array
    {
        $ref = self::ownerReference();
        foreach ($ref['assemblies'] ?? [] as $a) {
            if ((string)($a['code'] ?? '') === $code) {
                return array_map(static fn(array $b): array => [
                    'item' => (string)($b['item'] ?? ''), 'desc' => (string)($b['desc'] ?? ''),
                    'kind' => (string)($b['kind'] ?? ''), 'qty' => (string)($b['qty'] ?? ''),
                ], $ref['asmDetails'][$code] ?? []);
            }
        }
        return null;
    }

    public function assemblyTitle(string $code): string
    {
        foreach (self::ownerReference()['assemblies'] ?? [] as $a) {
            if ((string)($a['code'] ?? '') === $code) {
                return (string)($a['desc'] ?? '');
            }
        }
        return '';
    }

    /** @return list<array<string, string>> the owner's grouped materials catalog (references/materials_catalog.csv) */
    private function materialRows(): array
    {
        static $rows = null;
        if ($rows !== null) {
            return $rows;
        }
        $rows = [];
        $fh = is_file(MaterialCatalog::file()) ? fopen(MaterialCatalog::file(), 'r') : false;
        if ($fh === false) {
            return $rows;
        }
        $header = fgetcsv($fh);
        if (is_array($header) && isset($header[0])) {
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]) ?? (string)$header[0];
        }
        while (is_array($header) && ($cols = fgetcsv($fh)) !== false) {
            $r = [];
            foreach ($header as $i => $h) {
                $r[(string)$h] = trim((string)($cols[$i] ?? ''));
            }
            if (($r['material_code'] ?? '') !== '') {
                $rows[] = $r;
            }
        }
        fclose($fh);
        return $rows;
    }

    /** the owner's grouped materials catalog, filtered by code / group / description */
    public function materials(string $q = ''): array
    {
        return array_values(array_filter($this->materialRows(), static fn(array $r): bool =>
            self::matches($q, $r['material_code'] ?? '', $r['group_code'] ?? '', $r['material_desc'] ?? '', $r['group_desc'] ?? '')));
    }

    /** material_item_links for the export (the /material-links page keeps its own view) */
    public function linkRows(): array
    {
        return $this->pdo->query('SELECT material_code, material_desc, price_year, relation, item_code, item_desc, unit, price, qty_basis,
                qty_multiplier, exclude_wo_types, status, orders_using, source FROM material_item_links ORDER BY material_code, price_year, item_code')->fetchAll();
    }

    /** order types (olap_wo_types) + the owner's consultant code / division / scope (owner's file only) */
    public function typeCodes(string $q = ''): array
    {
        $owner = [];
        foreach (self::ownerReference()['orderTypes'] ?? [] as $t) {
            $owner[(string)$t['code']] = $t;
        }
        $common = Helpers::commonWoTypes();
        $out = [];
        foreach ($this->pdo->query('SELECT type_code, type_name, olap_count, boq_scenario, mapping_status FROM olap_wo_types ORDER BY type_code + 0')->fetchAll() as $t) {
            $code = (string)$t['type_code'];
            $o = $owner[$code] ?? [];
            $row = [
                'code' => $code, 'name' => (string)$t['type_name'], 'olap_count' => (int)$t['olap_count'],
                'scenario' => (string)($t['boq_scenario'] ?? ''), 'mapping' => (string)$t['mapping_status'], 'common' => isset($common[$code]),
                'cons' => (string)($o['cons'] ?? ''), 'cons_desc' => (string)($o['consDesc'] ?? ''), 'cons_group' => (string)($o['consGroup'] ?? ''),
                'division' => (string)($o['division'] ?? ''), 'scope' => (string)($o['scope'] ?? ''), 'excavation' => (string)($o['excavation'] ?? ''),
            ];
            if (self::matches($q, $code, $row['name'], $row['cons'], $row['cons_desc'], $row['division'], $row['scope'])) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** classification calculator: a contractor type code (or the consultant code) → its row, null = unknown */
    public function classify(string $code): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }
        foreach ($this->typeCodes() as $t) {
            if ($t['code'] === $code || ($t['cons'] !== '' && $t['cons'] === $code)) {
                return $t;
            }
        }
        return null;
    }

    /** the official lists the app already keeps, each with the place it is kept @return list<array{title:string, source:string, items:list<string>}> */
    public function officialLists(): array
    {
        $olapStatus = array_map(static fn(array $r): string => $r['wo_status'] . ' (' . number_format((int)$r['n']) . ')',
            $this->pdo->query("SELECT wo_status, COUNT(*) n FROM olap_work_orders WHERE wo_status <> '' GROUP BY wo_status ORDER BY n DESC")->fetchAll());
        $stages = array_map(static fn(array $s): string => $s['num'] . '. ' . $s['label'], LifecycleRepository::OPERATIONAL_STAGES);
        $boqStatus = array_map(static fn(string $s): string => Helpers::statusMeta($s)['label'], ['review', 'ready', 'approved']);
        $tiles = [];
        foreach (TrenchCalcEngine::TILE_TYPES as $k => $v) {
            if ($k !== '') {
                $tiles[] = $v;
            }
        }
        return [
            ['title' => 'حالة الأمر في OLAP', 'source' => 'olap_work_orders.wo_status', 'items' => array_values($olapStatus)],
            ['title' => 'مراحل التشغيل', 'source' => 'LifecycleRepository::OPERATIONAL_STAGES', 'items' => array_values($stages)],
            ['title' => 'حالة المقايسة في MI PRO', 'source' => 'Helpers::statusMeta', 'items' => $boqStatus],
            ['title' => 'أسباب رفض الاقتراح', 'source' => 'SmartSuggestionEngine::REJECTION_REASONS', 'items' => array_values(SmartSuggestionEngine::REJECTION_REASONS)],
            ['title' => 'طبقة الشارع', 'source' => 'TrenchCalcEngine::STREET_LAYERS', 'items' => array_values(TrenchCalcEngine::STREET_LAYERS)],
            ['title' => 'نوع التربة', 'source' => 'TrenchCalcEngine::SOIL_TYPES', 'items' => array_values(TrenchCalcEngine::SOIL_TYPES)],
            ['title' => 'البلاط', 'source' => 'TrenchCalcEngine::TILE_TYPES', 'items' => $tiles],
            ['title' => 'صناديق الوصلات', 'source' => 'TrenchCalcEngine::BOX_TYPES', 'items' => array_values(TrenchCalcEngine::BOX_TYPES)],
            ['title' => 'مناطق SEC', 'source' => 'TrenchCalcEngine::SEC_REGIONS', 'items' => array_values(TrenchCalcEngine::SEC_REGIONS)],
            ['title' => 'أنواع الأوامر الشائعة', 'source' => 'Helpers::commonWoTypes', 'items' => array_values(Helpers::commonWoTypes())],
        ];
    }

    /** one engine trench row (1 street layer / soil, no tiles) */
    private static function engineRow(int $lv, int $mv, float $length, string $layer, string $soil): array
    {
        return ['id' => 1, 'street_layer' => $layer, 'soil_type' => $soil, 'lv_cables' => $lv, 'mv_cables' => $mv, 'length_m' => $length,
            'tile_width' => 0, 'tile_type' => '', 'use_paver' => 0, 'protected_width' => 0, 'milling_by_other' => 0];
    }

    /**
     * Quantities rule for 1..50 cables per metre of trench, straight from the engine: the width (lvWidth / mvWidth), the
     * excavation item and the extra volume item it raises on ordinary soil, and the manual-excavation volume (soil «يدوية»).
     *
     * @return list<array<string, mixed>>
     */
    public function qtyRule(int $year = 2026): array
    {
        $layer = TrenchCalcEngine::STREET_LAYERS[1];
        $items = static function (array $acc, array $skip): string {
            $parts = [];
            foreach ($acc as $code => $i) {
                if (!in_array((string)$code, $skip, true)) {
                    $parts[] = $code . ' = ' . rtrim(rtrim(number_format((float)$i['qty'], 3, '.', ''), '0'), '.');
                }
            }
            return implode(' · ', $parts);
        };
        $skip = ['306010001', '306010004']; // milling / asphalt lines (they depend on the street, not on the cable count rule)
        $out = [];
        for ($n = 1; $n <= 50; $n++) {
            $lvMan = TrenchCalcEngine::accumulate([0 => self::engineRow($n, 0, 1.0, $layer, 'يدوية')], $year);
            $mvMan = TrenchCalcEngine::accumulate([0 => self::engineRow(0, $n, 1.0, $layer, 'يدوية')], $year);
            $out[] = [
                'cables' => $n,
                'lv_width' => TrenchCalcEngine::lvWidth($n),
                'lv_items' => $items(TrenchCalcEngine::accumulate([0 => self::engineRow($n, 0, 1.0, $layer, 'عاديه')], $year), $skip),
                'lv_manual' => (float)($lvMan['301030001']['qty'] ?? 0),
                'mv_width' => TrenchCalcEngine::mvWidth($n),
                'mv_items' => $items(TrenchCalcEngine::accumulate([0 => self::engineRow(0, $n, 1.0, $layer, 'عاديه')], $year), $skip),
                'mv_manual' => (float)($mvMan['301030001']['qty'] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * Excavation calculator (read-only): the engine's own accumulate() on one trench row, priced with the engine's own
     * PricingService::resolveItemForOrder for the contract of that year. Writes nothing.
     *
     * @return array{year:int, contract:string, lines: list<array<string, mixed>>, contractor_total:float, consultant_total:float}
     */
    public function excavationCalc(int $lv, int $mv, float $length, string $layer, string $soil, int $year): array
    {
        $year = $year === 2021 ? 2021 : 2026;
        $order = ['contract_no' => self::YEAR_CONTRACT[$year], 'price_year' => $year];
        $pricing = new PricingService(new CatalogRepository($this->pdo));
        $acc = TrenchCalcEngine::accumulate([0 => self::engineRow(max(0, $lv), max(0, $mv), max(0.0, $length), $layer, $soil)], $year);
        $lines = [];
        $ct = 0.0;
        $cs = 0.0;
        foreach ($acc as $code => $info) {
            $r = $pricing->resolveItemForOrder((string)$code, $order, 'بند عقد موحد ' . $code, 'M');
            $qty = round((float)$info['qty'], 3);
            $cp = $r['contractor_price'] === null ? null : (float)$r['contractor_price'];
            $sp = $r['consultant_price'] === null ? null : (float)$r['consultant_price'];
            $lineCt = $cp === null ? null : round($qty * $cp, 2);
            $lineCs = $sp === null ? null : round($qty * $sp, 2);
            $ct += (float)$lineCt;
            $cs += (float)$lineCs;
            $lines[] = ['code' => (string)$r['target_code'], 'desc' => (string)($r['description'] ?? ''), 'unit' => (string)($r['unit'] ?? ''),
                'qty' => $qty, 'contractor_price' => $cp, 'contractor_total' => $lineCt, 'consultant_price' => $sp, 'consultant_total' => $lineCs,
                'rules' => implode(',', $info['rules']), 'formula' => implode(' | ', $info['formulas']), 'found' => (bool)$r['found']];
        }
        return ['year' => $year, 'contract' => self::YEAR_CONTRACT[$year], 'lines' => $lines, 'contractor_total' => round($ct, 2), 'consultant_total' => round($cs, 2)];
    }

    /** order register distribution (olap_work_orders) @return array<string, list<array{label:string, n:int}>> */
    public function registerStats(): array
    {
        $rows = fn(string $sql): array => array_map(static fn(array $r): array => ['label' => (string)$r['label'], 'n' => (int)$r['n']], $this->pdo->query($sql)->fetchAll());
        return [
            'total' => [['label' => 'كل أوامر سجل OLAP', 'n' => (int)$this->pdo->query('SELECT COUNT(*) FROM olap_work_orders')->fetchColumn()]],
            'status' => $rows("SELECT wo_status label, COUNT(*) n FROM olap_work_orders GROUP BY wo_status ORDER BY n DESC"),
            'contract' => $rows("SELECT CONCAT(contract_no, ' — ', MAX(contractor_name)) label, COUNT(*) n FROM olap_work_orders GROUP BY contract_no ORDER BY n DESC LIMIT 12"),
            'type' => $rows("SELECT CONCAT(o.wo_type_code, ' — ', COALESCE(t.type_name, MAX(o.wo_type_name))) label, COUNT(*) n FROM olap_work_orders o
                LEFT JOIN olap_wo_types t ON t.type_code = o.wo_type_code GROUP BY o.wo_type_code, t.type_name ORDER BY n DESC LIMIT 12"),
        ];
    }

    /** lines cancelled in the 2026 contract, with their official reference */
    public function cancelledRows(string $q = ''): array
    {
        $rows = $this->pdo->query('SELECT item_code, code_2021, description, unit, category, price_2021, consultant_price_2021, cancelled_2026_ref
                FROM contract_items WHERE is_active = 1 AND cancelled_in_2026 = 1 ORDER BY item_code')->fetchAll();
        return array_values(array_filter($rows, static fn(array $r): bool => self::matches($q, (string)$r['item_code'], (string)($r['code_2021'] ?? ''), (string)$r['description'])));
    }

    /**
     * CSV of a tab (header row first). null = the tab has no export.
     *
     * @return array{name:string, rows:list<list<scalar|null>>}|null
     */
    public function export(string $tab, string $q = ''): ?array
    {
        switch ($tab) {
            case 'schedule':
                $rows = [['رقم البند 2026', 'كود 2021', 'الوصف', 'الوحدة', 'التصنيف', 'سعر المقاول 2026', 'سعر الاستشاري 2026', 'سعر المقاول 2021 (بكود 2021)', 'سعر الاستشاري 2021', 'الأنواع', 'ملغي في 2026']];
                foreach ($this->scheduleRows($q) as $r) {
                    $rows[] = [$r['item_code'], $r['code_2021'], $r['description'], $r['unit'], $r['category'], $r['contractor_price'], $r['consultant_price'], $r['price_2021'], $r['consultant_price_2021'], $r['wo_types'], (int)$r['cancelled_in_2026'] === 1 ? 'نعم' : ''];
                }
                return ['name' => 'schedule_c', 'rows' => $rows];
            case 'assemblies':
                $rows = [['رقم التجميعة', 'الوصف', 'ملاحظة', 'عدد سطور BOM', 'المصدر']];
                foreach ($this->assemblyRows($q) as $r) {
                    $rows[] = [$r['code'], $r['desc'], $r['note'], $r['bom_count'], self::OWNER_SOURCE];
                }
                return ['name' => 'assemblies', 'rows' => $rows];
            case 'materials':
                $rows = [['كود المادة', 'كود المجموعة', 'وصف المادة', 'وصف المجموعة', 'الوحدة']];
                foreach ($this->materials($q) as $r) {
                    $rows[] = [$r['material_code'] ?? '', $r['group_code'] ?? '', $r['material_desc'] ?? '', $r['group_desc'] ?? '', $r['unit'] ?? ''];
                }
                return ['name' => 'materials', 'rows' => $rows];
            case 'links':
                $rows = [['كود المادة', 'وصف المادة', 'السنة', 'العلاقة', 'البند', 'وصف البند', 'الوحدة', 'السعر', 'أساس الكمية', 'المعامل', 'أنواع مستثناة', 'الحالة', 'أوامر', 'المصدر']];
                foreach ($this->linkRows() as $r) {
                    $rows[] = array_values($r);
                }
                return ['name' => 'material_links', 'rows' => $rows];
            case 'codes':
                $rows = [['نوع الأمر', 'الاسم', 'أوامر OLAP', 'سيناريو المقايسة', 'حالة الربط', 'رمز الاستشاري', 'وصف الاستشاري', 'مجموعة الاستشاري', 'القسم', 'النطاق', 'حفرية', 'مصدر أعمدة الاستشاري']];
                foreach ($this->typeCodes($q) as $r) {
                    $rows[] = [$r['code'], $r['name'], $r['olap_count'], $r['scenario'], $r['mapping'], $r['cons'], $r['cons_desc'], $r['cons_group'], $r['division'], $r['scope'], $r['excavation'], self::OWNER_SOURCE];
                }
                return ['name' => 'type_codes', 'rows' => $rows];
            case 'lists':
                $rows = [['القائمة', 'المصدر', 'القيمة']];
                foreach ($this->officialLists() as $l) {
                    foreach ($l['items'] as $it) {
                        $rows[] = [$l['title'], $l['source'], $it];
                    }
                }
                return ['name' => 'official_lists', 'rows' => $rows];
            case 'qty':
                $rows = [['عدد الكابلات', 'عرض ج.منخفض', 'بنود ج.منخفض للمتر', 'حفر يدوي ج.منخفض م3/م', 'عرض ج.متوسط', 'بنود ج.متوسط للمتر', 'حفر يدوي ج.متوسط م3/م']];
                foreach ($this->qtyRule() as $r) {
                    $rows[] = [$r['cables'], $r['lv_width'], $r['lv_items'], $r['lv_manual'], $r['mv_width'], $r['mv_items'], $r['mv_manual']];
                }
                return ['name' => 'qty_rule_1_50', 'rows' => $rows];
            case 'cancelled':
                $rows = [['البند', 'كود 2021', 'الوصف', 'الوحدة', 'التصنيف', 'سعر 2021', 'استشاري 2021', 'المرجع']];
                foreach ($this->cancelledRows($q) as $r) {
                    $rows[] = [$r['item_code'], $r['code_2021'], $r['description'], $r['unit'], $r['category'], $r['price_2021'], $r['consultant_price_2021'], $r['cancelled_2026_ref']];
                }
                return ['name' => 'cancelled_2026', 'rows' => $rows];
        }
        return null;
    }
}
