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
    public const OWNER_SOURCE = 'ملف المالك v3 mi_pro_2021_2026_3.html';
    public const OWNER_REFERENCE_FILE = 'docs/data/owner_catalog_reference_2026-12-10.json';
    /** v3 registers (regions, ops, stations, engineStages) — read-only references, never fed to blockers / OLAP / /today */
    public const OWNER_REGISTERS_FILE = 'docs/data/owner_catalog_v3_registers_2026-12-10.json';
    /** migration 083: the 20-region prices (display / comparison only — pricing stays جدة = region 1) */
    public const REGION_TABLE = 'ref_region_prices';
    public const PER_PAGE = 50;

    /** tab key => [label, url] in the owner's v3 order (11 tabs) + صرفيات SAP; schedule / links / sap stay on their old URLs */
    public const TABS = [
        'schedule'   => ['الأسعار والمناطق (Schedule C)', '/catalog'],
        'assemblies' => ['البنود التجميعية (BOM)', '/contracts?tab=assemblies'],
        'materials'  => ['المواد والمجموعات', '/contracts?tab=materials'],
        'links'      => ['ربط المواد بالبنود', '/material-links'],
        'codes'      => ['رموز المقاول ↔ الاستشاري', '/contracts?tab=codes'],
        'lists'      => ['القوائم الرسمية', '/contracts?tab=lists'],
        'qty'        => ['قاعدة الكميات والصيغ', '/contracts?tab=qty'],
        'calc'       => ['الحاسبات ومحرك الإغلاق', '/contracts?tab=calc'],
        'ops'        => ['العمليات والطوارئ', '/contracts?tab=ops'],
        'stations'   => ['سجل المحطات', '/contracts?tab=stations'],
        'cancelled'  => ['الملغية (2026)', '/contracts?tab=cancelled'],
        'sap'        => ['صرفيات SAP', '/sap'],
    ];

    /** the contract of each price year used by the excavation calculator (CatalogRepository::CONTRACT_PRICE_YEARS) */
    private const YEAR_CONTRACT = [2026 => '4400023690', 2021 => '4400014765'];

    /** @var array<string, mixed>|null */
    private static ?array $ownerRef = null;

    /** @var array<string, mixed>|null */
    private static ?array $ownerRegisters = null;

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

    /** @return array<string, mixed> the v3 registers file (regions / ops / stations / engineStages) */
    public static function ownerRegisters(): array
    {
        if (self::$ownerRegisters === null) {
            $path = self::root() . '/' . self::OWNER_REGISTERS_FILE;
            $data = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
            self::$ownerRegisters = is_array($data) ? $data : ['regions' => [], 'ops' => [], 'stations' => [], 'engineStages' => []];
        }
        return self::$ownerRegisters;
    }

    // ---- 20-region prices (migration 083, ref_region_prices): display / comparison only ----

    public function regionTableExists(): bool
    {
        static $exists = [];
        $key = spl_object_id($this->pdo);
        return $exists[$key] ??= (bool)$this->pdo->query("SHOW TABLES LIKE '" . self::REGION_TABLE . "'")->fetchColumn();
    }

    /** @return array<int, string> region_no => region (1 = جدة) */
    public function regions(): array
    {
        if ($this->regionTableExists()) {
            $out = [];
            foreach ($this->pdo->query('SELECT DISTINCT region_no, region FROM ' . self::REGION_TABLE . ' ORDER BY region_no')->fetchAll() as $r) {
                $out[(int)$r['region_no']] = (string)$r['region'];
            }
            if ($out !== []) {
                return $out;
            }
        }
        $out = [];
        foreach (self::ownerRegisters()['regions'] ?? [] as $i => $name) {
            $out[$i + 1] = (string)$name;
        }
        return $out;
    }

    /**
     * Region prices of catalog rows: the 2026 contractor price by item_code and the 2021 consultant price by code_2021.
     *
     * @param list<array<string, mixed>> $items contract_items rows
     * @return array<string, array{contractor_2026:?float, consultant_2021:?float}> by item_code
     */
    public function regionPricesFor(array $items, int $regionNo): array
    {
        if (!$this->regionTableExists() || $items === []) {
            return [];
        }
        $codes26 = array_values(array_unique(array_map(static fn(array $i): string => (string)$i['item_code'], $items)));
        $codes21 = array_values(array_unique(array_filter(array_map(static fn(array $i): string => trim((string)($i['code_2021'] ?? '')), $items))));
        $fetch = function (string $kind, array $codes) use ($regionNo): array {
            if ($codes === []) {
                return [];
            }
            $in = implode(',', array_fill(0, count($codes), '?'));
            $st = $this->pdo->prepare('SELECT code, price FROM ' . self::REGION_TABLE . " WHERE price_kind = ? AND region_no = ? AND code IN ({$in})");
            $st->execute(array_merge([$kind, $regionNo], $codes));
            $m = [];
            foreach ($st->fetchAll() as $r) {
                $m[(string)$r['code']] = (float)$r['price'];
            }
            return $m;
        };
        $p26 = $fetch('contractor_2026', $codes26);
        $p21 = $fetch('consultant_2021', $codes21);
        $out = [];
        foreach ($items as $i) {
            $c21 = trim((string)($i['code_2021'] ?? ''));
            $out[(string)$i['item_code']] = ['contractor_2026' => $p26[(string)$i['item_code']] ?? null, 'consultant_2021' => $c21 !== '' ? ($p21[$c21] ?? null) : null];
        }
        return $out;
    }

    /**
     * The 20-region table of one catalog item (2026 contractor by item_code, 2021 consultant by its code_2021), with the
     * catalog (جدة) price for comparison. null = no such active item.
     *
     * @return array{item: array<string, mixed>, rows: list<array{no:int, region:string, contractor_2026:?float, consultant_2021:?float}>}|null
     */
    public function regionTable(string $itemCode): ?array
    {
        $st = $this->pdo->prepare('SELECT item_code, code_2021, description, unit, contractor_price, consultant_price_2021 FROM contract_items WHERE item_code = :c AND is_active = 1 LIMIT 1');
        $st->execute([':c' => $itemCode]);
        $item = $st->fetch();
        if (!is_array($item)) {
            return null;
        }
        $rows = [];
        foreach ($this->regions() as $no => $name) {
            $p = $this->regionPricesFor([$item], $no)[(string)$item['item_code']] ?? ['contractor_2026' => null, 'consultant_2021' => null];
            $rows[] = ['no' => $no, 'region' => $name, 'contractor_2026' => $p['contractor_2026'], 'consultant_2021' => $p['consultant_2021']];
        }
        return ['item' => $item, 'rows' => $rows];
    }

    // ---- v3 registers: read-only references with their source ----

    /** @return list<array<string, mixed>> the owner's operations / emergency register (EST / PDC), filtered */
    public function ops(string $q = '', string $src = '', string $volt = '', string $arch = ''): array
    {
        return array_values(array_filter(self::ownerRegisters()['ops'] ?? [], static fn(array $o): bool =>
            ($src === '' || (string)($o['src'] ?? '') === $src) && ($volt === '' || (string)($o['volt'] ?? '') === $volt)
            && ($arch === '' || (string)($o['arch'] ?? '') === $arch)
            && self::matches($q, (string)($o['wo'] ?? ''), (string)($o['mc'] ?? ''), (string)($o['cat'] ?? ''), (string)($o['st'] ?? ''))));
    }

    /** @return array<string, array<string, int>> counts by source / voltage / archive state (for the filters) */
    public function opsFacets(): array
    {
        $f = ['src' => [], 'volt' => [], 'arch' => []];
        foreach (self::ownerRegisters()['ops'] ?? [] as $o) {
            foreach ($f as $k => $_) {
                $v = (string)($o[$k] ?? '');
                $f[$k][$v] = ($f[$k][$v] ?? 0) + 1;
            }
        }
        foreach ($f as $k => $_) {
            arsort($f[$k]);
        }
        return $f;
    }

    /** @return array<string, true> the ops order numbers that are also in olap_work_orders (shown, never linked into any counter) */
    public function opsInOlap(): array
    {
        $nums = array_values(array_unique(array_filter(array_map(static fn(array $o): string => trim((string)($o['wo'] ?? '')), self::ownerRegisters()['ops'] ?? []))));
        if ($nums === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($nums, 1000) as $chunk) {
            $st = $this->pdo->prepare('SELECT DISTINCT wo_number FROM olap_work_orders WHERE wo_number IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $n) {
                $out[(string)$n] = true;
            }
        }
        return $out;
    }

    /** @return list<array<string, mixed>> the owner's stations register */
    public function stations(string $q = ''): array
    {
        return array_values(array_filter(self::ownerRegisters()['stations'] ?? [], static fn(array $s): bool =>
            self::matches($q, (string)($s['station'] ?? ''), (string)($s['notif'] ?? ''), (string)($s['work'] ?? ''), (string)($s['status'] ?? ''), (string)($s['cons'] ?? ''))));
    }

    /** @return list<array{engine:string, leader:string, count:int}> HORUS follow-up / closing stages (leader × engine) */
    public function engineStages(): array
    {
        return self::cachedEngineStages();
    }

    /** batch 35 review: where the parsed 23 stages are kept between requests (generated, git-ignored, never committed) */
    public const ENGINE_STAGES_CACHE_DIR = 'storage/cache';

    /**
     * The 23 stages without decoding the 471 KB v3 file on every dashboard load (batch 35 review): the parsed list is kept
     * in ENGINE_STAGES_CACHE_DIR/engine_stages_<mtime>_<size>.json — keyed by the source file's mtime + size, so a new file
     * is read again; the cache holds only what engineStages() returns (no second copy of the owner's data). A cache that
     * cannot be read or written = parse the file as before (best effort, never an error).
     *
     * @return list<array{engine:string, leader:string, count:int}>
     */
    public static function cachedEngineStages(?string $cacheDir = null): array
    {
        $src = self::root() . '/' . self::OWNER_REGISTERS_FILE;
        $stat = is_file($src) ? @stat($src) : false;
        $dir = $cacheDir ?? self::root() . '/' . self::ENGINE_STAGES_CACHE_DIR;
        $file = $stat !== false ? $dir . '/engine_stages_' . (int)$stat['mtime'] . '_' . (int)$stat['size'] . '.json' : '';
        if ($file !== '' && is_file($file)) {
            $cached = json_decode((string)file_get_contents($file), true);
            if (is_array($cached)) {
                return $cached;
            }
        }
        $stages = array_map(static fn(array $e): array => ['engine' => (string)($e['engine'] ?? ''), 'leader' => (string)($e['leader'] ?? ''), 'count' => (int)($e['count'] ?? 0)],
            self::ownerRegisters()['engineStages'] ?? []);
        $json = json_encode($stages, JSON_UNESCAPED_UNICODE);
        // a half-written file read by another request fails json_decode above and that request parses the source instead
        if ($file !== '' && $json !== false && (is_dir($dir) || @mkdir($dir, 0775, true) || is_dir($dir))) {
            @file_put_contents($file, $json, LOCK_EX);
        }
        return $stages;
    }

    /** header tiles @return list<array{key:string, status?:string, label:string, value:int, source:string}> */
    public function stats(): array
    {
        $one = fn(string $sql): int => (int)$this->pdo->query($sql)->fetchColumn();
        $ref = self::ownerReference();
        $linksLive = (new MaterialLinkRepository($this->pdo))->tableExists();
        $counts = (new CatalogRepository($this->pdo))->catalogStatusCounts();
        return [
            // the catalog statuses of main (CatalogRepository::CATALOG_STATUSES / catalogStatusCounts — one source for the
            // /catalog filter and these tiles); each tile opens /catalog on that status
            ['key' => 'schedule', 'status' => 'both', 'label' => CatalogRepository::CATALOG_STATUSES['both'], 'value' => $counts['both'] ?? 0, 'source' => 'contract_items'],
            ['key' => 'schedule', 'status' => 'new2026', 'label' => CatalogRepository::CATALOG_STATUSES['new2026'], 'value' => $counts['new2026'] ?? 0, 'source' => 'contract_items'],
            ['key' => 'schedule', 'status' => 'only2021', 'label' => CatalogRepository::CATALOG_STATUSES['only2021'], 'value' => $counts['only2021'] ?? 0, 'source' => 'contract_items'],
            ['key' => 'cancelled', 'label' => CatalogRepository::CATALOG_STATUSES['cancelled'], 'value' => $counts['cancelled'] ?? 0, 'source' => 'contract_items.cancelled_in_2026'],
            ['key' => 'assemblies', 'label' => 'البنود التجميعية', 'value' => count($ref['assemblies'] ?? []), 'source' => self::OWNER_SOURCE],
            ['key' => 'materials', 'label' => 'كتالوج المواد', 'value' => count($this->materialRows()), 'source' => 'references/materials_catalog.csv'],
            // a DB without migration 023's table: the tile shows 0 with the seed-file source, never a 500 (review LOW 2)
            ['key' => 'links', 'label' => 'روابط المواد بالبنود', 'value' => $linksLive ? $one('SELECT COUNT(*) FROM material_item_links') : 0,
                'source' => $linksLive ? 'material_item_links' : 'الجدول غير موجود — database/migrations/data/023_material_links_seed.csv'],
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
        if (!(new MaterialLinkRepository($this->pdo))->tableExists()) {
            return []; // no material_item_links on this DB (review LOW 2): an empty export, not a 500
        }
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

    /** «النوع م → القسم» (owner's integration spec CLAUDE_INTEGRATION_PROMPT.md §2, docs/data/owner_integration_pack_2026-12-11.json) */
    public const DIVISION_SETS = [
        'توصيلات' => ['1', '2', '3', '7', '16', '17', '401', '402', '404', '405', '407', '408', '409', '801', '802', '803', '804', '805', '806', '810', '901'],
        'مشاريع'  => ['20', '21', '22', '23', '24', '25', '26', '29', '56', '69', '73', '74', '80', '81', '85', '86', '90', '91', '95', '111', '140', '152',
            '334', '341', '342', '344', '350', '360', '403', '410', '430', '432', '434', '440', '441', '442', '443', '444', '450', '460', '465', '466',
            '470', '501', '502', '503'],
    ];
    /** «النوع إ = X»: no consultant, SEC supervises directly (spec §2) — by these type codes or by the consultant name «SEC» */
    public const SEC_DIRECT_CODES = ['1', '2', '3', '7', '17', '20', '24', '26', '56', '69', '73', '80', '152', '503'];
    public const SEC_DIRECT_LABEL = 'بدون استشاري — إشراف SEC مباشر';
    /** «النوع م → النوع إ» (spec §2) */
    public const CONSULTANT_SETS = [
        '912' => ['401', '801', '901'],
        '913' => ['402', '403', '404', '405', '407', '408', '410', '802', '803', '804', '805', '806', '810'],
        '914' => ['360', '460', '466'],
        '915' => ['341', '342', '344', '441', '442', '444'],
        '916' => ['350', '450'],
        '917' => ['409'],
        '919' => ['334', '432', '434'],
        '920' => ['430'],
    ];
    public const NEEDS_REVIEW = 'يحتاج مراجعة';

    /**
     * classifyWorkOrder(contractorCode, consultantName) of the owner's spec §2 — pure and deterministic (no DB): the division
     * and the consultant code «النوع إ» come only from the spec's sets (DIVISION_SETS / SEC_DIRECT_CODES / CONSULTANT_SETS);
     * scope / excavation / the consultant description from the owner's orderTypes (OWNER_REFERENCE_FILE). Display only: it
     * never writes an order nor changes a price.
     *  - consultant: trim + upper-case name = «SEC», or a code of SEC_DIRECT_CODES → «X» (SEC_DIRECT_LABEL); else the set
     *    holding the code (912..920); else «يحتاج مراجعة».
     *  - division: the set holding the code, else «يحتاج مراجعة».
     *
     * @return array{code:string, division:string, consultant_code:string, consultant_label:string, scope:string, excavation:string, basis:string}
     */
    public static function classifyWorkOrder(string $contractorCode, string $consultantName = ''): array
    {
        $code = trim($contractorCode);
        $division = self::NEEDS_REVIEW;
        foreach (self::DIVISION_SETS as $div => $codes) {
            if (in_array($code, $codes, true)) {
                $division = $div;
                break;
            }
        }
        $ref = [];
        foreach (self::ownerReference()['orderTypes'] ?? [] as $t) {
            if ((string)($t['code'] ?? '') === $code) {
                $ref = $t;
                break;
            }
        }
        $cons = self::NEEDS_REVIEW;
        $label = self::NEEDS_REVIEW;
        $basis = 'none';
        if (mb_strtoupper(trim($consultantName)) === 'SEC' || in_array($code, self::SEC_DIRECT_CODES, true)) {
            $cons = 'X';
            $label = self::SEC_DIRECT_LABEL;
            $basis = in_array($code, self::SEC_DIRECT_CODES, true) ? 'sec_code' : 'sec_name';
        } else {
            foreach (self::CONSULTANT_SETS as $cc => $codes) {
                if (in_array($code, $codes, true)) {
                    $cons = (string)$cc;
                    $label = (string)($ref['consDesc'] ?? '') !== '' && (string)($ref['cons'] ?? '') === $cons ? (string)$ref['consDesc'] : $cons;
                    $basis = 'set';
                    break;
                }
            }
        }
        $dash = static fn(string $v): string => $v === '—' ? '' : $v;
        return ['code' => $code, 'division' => $division, 'consultant_code' => $cons, 'consultant_label' => $label,
            'scope' => $dash((string)($ref['scope'] ?? '')), 'excavation' => $dash((string)($ref['excavation'] ?? '')), 'basis' => $basis];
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
        $priceRegions = $this->regions();
        return [
            ['title' => 'حالة الأمر في OLAP', 'source' => 'olap_work_orders.wo_status', 'items' => array_values($olapStatus)],
            ['title' => 'مراحل التشغيل', 'source' => 'LifecycleRepository::OPERATIONAL_STAGES', 'items' => array_values($stages)],
            ['title' => 'حالة المقايسة في MI PRO', 'source' => 'Helpers::statusMeta', 'items' => $boqStatus],
            ['title' => 'أسباب رفض الاقتراح', 'source' => 'SmartSuggestionEngine::REJECTION_REASONS', 'items' => array_values(SmartSuggestionEngine::REJECTION_REASONS)],
            ['title' => 'طبقة الشارع', 'source' => 'TrenchCalcEngine::STREET_LAYERS', 'items' => array_values(TrenchCalcEngine::STREET_LAYERS)],
            ['title' => 'نوع التربة', 'source' => 'TrenchCalcEngine::SOIL_TYPES', 'items' => array_values(TrenchCalcEngine::SOIL_TYPES)],
            ['title' => 'البلاط', 'source' => 'TrenchCalcEngine::TILE_TYPES', 'items' => $tiles],
            ['title' => 'صناديق الوصلات', 'source' => 'TrenchCalcEngine::BOX_TYPES', 'items' => array_values(TrenchCalcEngine::BOX_TYPES)],
            // two different region lists (review LOW 3): the engine's 16 and the owner's v3 price list (20). The engine is not
            // changed; the mapping column links a name only when it is spelled exactly the same in both, nothing guessed.
            ['title' => 'مناطق محرك الحفر (' . count(TrenchCalcEngine::SEC_REGIONS) . ')', 'source' => 'TrenchCalcEngine::SEC_REGIONS',
                'items' => array_values(TrenchCalcEngine::SEC_REGIONS), 'map' => $this->engineRegionMap(),
                'map_label' => 'نفس الاسم في قائمة الأسعار'],
            ['title' => 'مناطق قائمة الأسعار — ملف المالك v3 (' . count($priceRegions) . ')',
                'source' => $this->regionTableExists() ? self::REGION_TABLE : self::OWNER_REGISTERS_FILE,
                'items' => array_map(static fn(int $no, string $n): string => $no . '. ' . $n, array_keys($priceRegions), array_values($priceRegions))],
            ['title' => 'أنواع الأوامر الشائعة', 'source' => 'Helpers::commonWoTypes', 'items' => array_values(Helpers::commonWoTypes())],
        ];
    }

    /**
     * Engine region (TrenchCalcEngine::SEC_REGIONS) => «no. name» in the price list when the name is identical letter for
     * letter, else '' (e.g. «مدينة الرياض» / «الرياض» and «الأحساء» / «الاحساء» stay unlinked: a spelling match is not proof).
     *
     * @return list<string>
     */
    public function engineRegionMap(): array
    {
        $byName = array_flip($this->regions());
        return array_map(static fn(string $n): string => isset($byName[$n]) ? $byName[$n] . '. ' . $n : '',
            array_values(TrenchCalcEngine::SEC_REGIONS));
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
     * CSV of a tab (header row first). null = the tab has no export here (Schedule C exports on /catalog/export with its
     * own filters, SAP on its page).
     *
     * @return array{name:string, rows:list<list<scalar|null>>}|null
     */
    /**
     * @param string $code exact item_code for the one-item 20-region export (review LOW 4): «201040003» must not pull in
     *                     «21/201040003» the way the free-text $q (mb_stripos) does
     * @param array{src?:string, volt?:string, arch?:string} $filters the ops tab's filters (batch 35: the CSV = the screen)
     */
    public function export(string $tab, string $q = '', string $code = '', array $filters = []): ?array
    {
        switch ($tab) {
            case 'regions':
                $regions = $this->regions();
                $rows = [array_merge(['البند 2026', 'كود 2021', 'الوصف', 'النوع'], array_values($regions))];
                if ($this->regionTableExists()) {
                    $items = $this->pdo->query('SELECT item_code, code_2021, description FROM contract_items WHERE is_active = 1 ORDER BY item_code')->fetchAll();
                    $byKind = [];
                    foreach ($this->pdo->query('SELECT price_kind, code, region_no, price FROM ' . self::REGION_TABLE)->fetchAll() as $r) {
                        $byKind[(string)$r['price_kind']][(string)$r['code']][(int)$r['region_no']] = (float)$r['price'];
                    }
                    foreach ($items as $i) {
                        if ($code !== '' && (string)$i['item_code'] !== $code) {
                            continue; // one item: exact code only
                        }
                        $c21 = trim((string)($i['code_2021'] ?? ''));
                        foreach (['contractor_2026' => [(string)$i['item_code'], 'مقاول 2026'], 'consultant_2021' => [$c21, 'استشاري 2021 (بكود 2021)']] as $kind => [$rc, $label]) {
                            if ($rc === '' || !isset($byKind[$kind][$rc]) || !self::matches($q, (string)$i['item_code'], $c21, (string)$i['description'])) {
                                continue;
                            }
                            $line = [$i['item_code'], $c21, $i['description'], $label];
                            foreach (array_keys($regions) as $no) {
                                $line[] = $byKind[$kind][$rc][$no] ?? null;
                            }
                            $rows[] = $line;
                        }
                    }
                }
                return ['name' => 'region_prices_v3', 'rows' => $rows];
            case 'ops':
                $rows = [['م', 'المصدر', 'التصنيف', 'الحالة', 'الجهد', 'رقم الإشعار', 'رقم الأمر', 'الأرشفة', 'المبلغ', 'المصدر']];
                foreach ($this->ops($q, (string)($filters['src'] ?? ''), (string)($filters['volt'] ?? ''), (string)($filters['arch'] ?? '')) as $o) {
                    $rows[] = [$o['sn'] ?? '', $o['src'] ?? '', $o['cat'] ?? '', $o['st'] ?? '', $o['volt'] ?? '', $o['mc'] ?? '', $o['wo'] ?? '', $o['arch'] ?? '', $o['amt'] ?? '', self::OWNER_SOURCE];
                }
                return ['name' => 'ops_register_v3', 'rows' => $rows];
            case 'stations':
                $rows = [['م', 'المحطة', 'الإشعار', 'SAP', 'UDS', 'الاستشاري', 'الحالة', 'التاريخ', 'المقايسة', 'العمل', 'المصدر']];
                foreach ($this->stations($q) as $st) {
                    $rows[] = [$st['sn'] ?? '', $st['station'] ?? '', $st['notif'] ?? '', $st['sap'] ?? '', $st['uds'] ?? '', $st['cons'] ?? '', $st['status'] ?? '', $st['date'] ?? '', $st['boq'] ?? '', $st['work'] ?? '', self::OWNER_SOURCE];
                }
                return ['name' => 'stations_v3', 'rows' => $rows];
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
                $rows = [['القائمة', 'المصدر', 'القيمة', 'الربط']];
                foreach ($this->officialLists() as $l) {
                    foreach ($l['items'] as $k => $it) {
                        $rows[] = [$l['title'], $l['source'], $it, $l['map'][$k] ?? ''];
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
