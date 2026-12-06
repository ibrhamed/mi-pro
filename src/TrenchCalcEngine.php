<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use Throwable;

/**
 * Unified Contract Trench & Reinstatement Rules Engine (R-04 .. R-11) + Site Questions.
 * Converts trench rows from "طول الحفرية وعدد الكابلات" into priced 9-digit SEC BOQ items
 * with explicit rule codes and calculation provenance formulas.
 */
final class TrenchCalcEngine
{
    public const STREET_LAYERS = [
        'إسفلتي مصان',
        'إسفلتي رئيسي / فرعي',
        'إسفلتي ممرات',
        'ترابي',
        'بلاط',
        'صبات',
    ];

    public const SOIL_TYPES = [
        'عاديه',
        'صخرية',
        'يدوية',
        'باستخدام نواتج الحفريه',
        'صبة خرسانية',
    ];

    public const TILE_TYPES = [
        '' => '— بدون بلاط —',
        '306020003' => 'توريد وتركيب بلاط أرصفة خرساني (306020003)',
        '306020005' => 'توريد وتركيب بلاط أرصفة سيراميك أو ميزايكو (306020005)',
        '306020001' => 'خلع وإعادة تركيب بلاط انترلوك (306020001)',
        '306020002' => 'توريد وتركيب بلاط انترلوك (306020002)',
        '306020006' => 'توريد وتركيب بلاط رخام أو نوعية خاصة (306020006)',
        '306020007' => 'بلاط المناطق التاريخية والمركزية (306020007)',
    ];

    public const SEC_REGIONS = [
        'جدة', 'مكة المكرمة', 'المدينة المنورة', 'الطائف',
        'مدينة الرياض', 'منطقة الرياض', 'القصيم', 'الخرج',
        'حائل', 'الدوادمي', 'تبوك', 'الدمام', 'الأحساء',
        'الشمالية', 'الجوف', 'الحدود الشمالية',
    ];

    /**
     * Site Questions definitions (أسئلة الموقع) mapped to real SEC item codes.
     *
     * @return array<int, array{key:string,item_code:string,title:string,unit:string,hint:string}>
     */
    public static function siteQuestions(): array
    {
        return [
            [
                'key'       => 'gis_meter_survey',
                'item_code' => '102000003',
                'title'     => 'هل تم الرفع المساحي (GIS) للعدادات؟',
                'unit'      => 'EA',
                'hint'      => 'يُستخدم عادة في معاملات الإيصال والعدادات (402 / 804)',
            ],
            [
                'key'       => 'gis_ug_equip',
                'item_code' => '102000002',
                'title'     => 'هل تم الرفع المساحي للمعدات الأرضية (كبائن / محولات / RMU)؟',
                'unit'      => 'EA',
                'hint'      => 'مطلوب عند تركيب أو تعديل معدات أرضية',
            ],
            [
                'key'       => 'crossing_pipe_4',
                'item_code' => '302010001',
                'title'     => 'هل توجد مواسير تقاطعات جهد منخفض (4 بوصة)؟',
                'unit'      => 'M',
                'hint'      => 'أدخل الطول الإجمالي بالمتر الطولي إن وجدت تقاطعات',
            ],
            [
                'key'       => 'crossing_pipe_6',
                'item_code' => '302010002',
                'title'     => 'هل توجد مواسير تقاطعات جهد متوسط (6 بوصة)؟',
                'unit'      => 'M',
                'hint'      => 'أدخل الطول الإجمالي بالمتر الطولي لتقاطعات الجهد المتوسط',
            ],
            [
                'key'       => 'reinforced_concrete',
                'item_code' => '306020010',
                'title'     => 'هل تم تنفيذ صبة خرسانية مسلحة لحماية المسار؟',
                'unit'      => 'M2',
                'hint'      => 'المساحة بالمتر المربع عند الحاجة لحماية خرسانية',
            ],
        ];
    }

    public function __construct(
        private readonly PDO $pdo,
        private readonly CatalogRepository $catalogRepo,
        private readonly BoqRepository $boqRepo
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTrenchRows(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM wo_trench_rows WHERE work_order_id = :id ORDER BY id ASC');
        $stmt->execute([':id' => $workOrderId]);
        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function addTrenchRow(int $workOrderId, array $data): int
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO wo_trench_rows (
                work_order_id, street_layer, soil_type, lv_cables, mv_cables,
                length_m, protected_width, use_paver, tile_width, tile_type, notes
            ) VALUES (
                :wo_id, :layer, :soil, :lv, :mv,
                :len, :pwidth, :paver, :twidth, :ttype, :notes
            )
        ");
        $stmt->execute([
            ':wo_id'  => $workOrderId,
            ':layer'  => (string)($data['street_layer'] ?? 'إسفلتي رئيسي / فرعي'),
            ':soil'   => (string)($data['soil_type'] ?? 'عاديه'),
            ':lv'     => max(0, (int)($data['lv_cables'] ?? 0)),
            ':mv'     => max(0, (int)($data['mv_cables'] ?? 0)),
            ':len'    => max(0.0, round((float)($data['length_m'] ?? 0), 2)),
            ':pwidth' => max(0.0, round((float)($data['protected_width'] ?? 0), 2)),
            ':paver'  => !empty($data['use_paver']) ? 1 : 0,
            ':twidth' => max(0.0, round((float)($data['tile_width'] ?? 0), 2)),
            ':ttype'  => (string)($data['tile_type'] ?? ''),
            ':notes'  => trim((string)($data['notes'] ?? '')) ?: null,
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    /** source_ref prefix of the BOQ rows generated by calculateAndSyncBoq (the only rows it may replace). */
    public const TRENCH_ROWS_SOURCE_REF = 'توليد آلي بقواعد الحفريات';

    /** Notes prefix written on every trench row auto-extracted from a sketch (OcrService::suggestTrenchRows). */
    public const AUTO_NOTE_PREFIX = 'مستخرج آلياً من الكروكي';

    /** P0-1: an extracted length is accepted only if length × cables ≤ cable pull × (1 + this tolerance). */
    public const EXTRACTED_LENGTH_TOLERANCE = 0.20;

    public static function isAutoExtracted(array $row): bool
    {
        return str_starts_with(trim((string)($row['notes'] ?? '')), self::AUTO_NOTE_PREFIX);
    }

    /** Stable source key of one sketch segment row: document + segment position (P0-1 unique key). */
    public static function sourceTag(?int $docId, int $segmentIndex, string $surface): string
    {
        return '[sketch:doc' . ($docId ?? 0) . '#' . $segmentIndex . ':' . $surface . ']';
    }

    /** Geometry/cable fingerprint of a trench row (used for legacy auto rows that carry no source tag). */
    public static function rowFingerprint(array $r): string
    {
        return implode('|', [
            trim((string)($r['street_layer'] ?? '')),
            trim((string)($r['soil_type'] ?? '')),
            (int)($r['lv_cables'] ?? 0),
            (int)($r['mv_cables'] ?? 0),
            number_format((float)($r['length_m'] ?? 0), 2, '.', ''),
            number_format((float)($r['protected_width'] ?? 0), 2, '.', ''),
            (int)!empty($r['use_paver']),
            number_format((float)($r['tile_width'] ?? 0), 2, '.', ''),
            trim((string)($r['tile_type'] ?? '')),
        ]);
    }

    /** Dedup key: the source tag when present, else the fingerprint. Only meaningful for auto-extracted rows. */
    public static function autoRowKey(array $r): string
    {
        if (preg_match('/\[sketch:[^\]]+\]/u', (string)($r['notes'] ?? ''), $m)) {
            return $m[0];
        }
        return 'fp:' . self::rowFingerprint($r);
    }

    /**
     * P0-1: drop repeated copies of the same auto-extracted sketch row (the same extraction pushed twice).
     * Manually entered rows are never touched.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{rows: array<int, array<string, mixed>>, duplicate_ids: array<int, int>}
     */
    public static function dedupeAutoRows(array $rows): array
    {
        $seen = [];
        $kept = [];
        $dups = [];
        foreach ($rows as $idx => $r) {
            if (self::isAutoExtracted($r)) {
                // Tagged rows: same source tag = same segment (different tags are always kept).
                // Untagged legacy rows: same geometry as an earlier auto row. Safe because one sketch push
                // (OcrService::suggestTrenchRows) aggregates per surface and yields at most ONE row per
                // layer/soil/tile type, so two identical untagged auto rows can only come from a repeated push.
                $key = self::autoRowKey($r);
                $fp = 'fp:' . self::rowFingerprint($r);
                if (isset($seen[$key]) || (str_starts_with($key, 'fp:') && isset($seen[$fp]))) {
                    $dups[] = (int)($r['id'] ?? 0);
                    continue;
                }
                $seen[$key] = true;
                $seen[$fp] = true;
            }
            $kept[$idx] = $r; // keep original position so formula row numbers match the trench table
        }
        return ['rows' => $kept, 'duplicate_ids' => $dups];
    }

    /**
     * P0-1 sanity check: a trench length read from a sketch cannot exceed the cable actually pulled
     * (per cable) plus a tolerance. Unknown pull (0) → cannot judge → accepted, V-25 checks later.
     *
     * @param array{lv: float, mv: float} $pull
     */
    public static function isPlausibleExtractedLength(array $row, array $pull, float $tolerance = self::EXTRACTED_LENGTH_TOLERANCE): bool
    {
        $len = (float)($row['length_m'] ?? 0);
        foreach (['lv' => 'lv_cables', 'mv' => 'mv_cables'] as $k => $col) {
            $cables = (int)($row[$col] ?? 0);
            if ($cables > 0 && ($pull[$k] ?? 0.0) > 0 && $len * $cables > $pull[$k] * (1 + $tolerance)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Cable lengths an extracted trench length is judged against (P0-1, master plan Phase 1):
     * the SAP disbursement (net issued cable per voltage, via SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP) is the
     * reference; only when the order has no SAP cable rows does it fall back to the BOQ pull lines
     * (LV 304010101/102, MV 304010201/202/203). Never a template route length.
     *
     * @return array{lv: float, mv: float, source: string}
     */
    public function cablePullTotals(int $workOrderId): array
    {
        $lv = 0.0;
        $mv = 0.0;
        $stmt = $this->pdo->prepare('SELECT material_code, SUM(net_qty) q FROM wo_materials WHERE work_order_id = :id GROUP BY material_code');
        $stmt->execute([':id' => $workOrderId]);
        foreach ($stmt->fetchAll() as $r) {
            $mc = ltrim(strtoupper(trim((string)$r['material_code'])), '0');
            $boq = SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP[$mc]['boq_code'] ?? '';
            if (str_starts_with($boq, '3040101')) {
                $lv += max(0.0, (float)$r['q']);
            } elseif (str_starts_with($boq, '3040102')) {
                $mv += max(0.0, (float)$r['q']);
            }
        }
        if ($lv > 0 || $mv > 0) {
            return ['lv' => $lv, 'mv' => $mv, 'source' => 'sap'];
        }
        $stmt = $this->pdo->prepare("SELECT item_code, SUM(quantity) q FROM wo_boq_items WHERE work_order_id = :id AND item_code IN ('304010101','304010102','304010201','304010202','304010203') GROUP BY item_code");
        $stmt->execute([':id' => $workOrderId]);
        foreach ($stmt->fetchAll() as $r) {
            if (str_starts_with((string)$r['item_code'], '3040101')) {
                $lv += (float)$r['q'];
            } else {
                $mv += (float)$r['q'];
            }
        }
        return ['lv' => $lv, 'mv' => $mv, 'source' => 'boq'];
    }

    /**
     * P0-1: the single entry point for pushing sketch-extracted rows into the trench table.
     * Idempotent: a segment already present (same source tag, or an identical legacy auto row) is skipped.
     * Implausible lengths (longer than the cable pulled) are NOT inserted; they are returned for human review.
     *
     * @param array<int, array<string, mixed>> $rows rows from OcrService::suggestTrenchRows()
     * @return array{added: int, duplicates: int, implausible: array<int, string>}
     */
    public function addExtractedRows(int $workOrderId, array $rows, ?int $docId): array
    {
        // Tags of already-inserted segments, plus (only) the fingerprints of untagged legacy auto rows,
        // so a sketch pushed before P0-1 is not pushed a second time. Rows of this batch are matched by tag only.
        $existingKeys = [];
        foreach ($this->listTrenchRows($workOrderId) as $ex) {
            if (self::isAutoExtracted($ex)) {
                $existingKeys[self::autoRowKey($ex)] = true;
            }
        }
        $pull = $this->cablePullTotals($workOrderId);
        $added = 0;
        $dups = 0;
        $implausible = [];
        foreach (array_values($rows) as $i => $row) {
            $surface = preg_match('/\((AS|NG|T|I|CONC)\)/', (string)($row['notes'] ?? ''), $sm) ? $sm[1] : 'X';
            $tag = self::sourceTag($docId, $i + 1, $surface);
            if (isset($existingKeys[$tag]) || isset($existingKeys['fp:' . self::rowFingerprint($row)])) {
                $dups++;
                continue;
            }
            if (!self::isPlausibleExtractedLength($row, $pull)) {
                $implausible[] = sprintf('%s %sم (الكابل %s: منخفض %.0fم / متوسط %.0fم)', $surface, rtrim(rtrim(number_format((float)$row['length_m'], 2, '.', ''), '0'), '.'), $pull['source'] === 'sap' ? 'المصروف في SAP' : 'المسحوب في المقايسة', $pull['lv'], $pull['mv']);
                continue;
            }
            $row['notes'] = trim((string)($row['notes'] ?? '')) . ' ' . $tag;
            $this->addTrenchRow($workOrderId, $row);
            $existingKeys[$tag] = true;
            $added++;
        }
        return ['added' => $added, 'duplicates' => $dups, 'implausible' => $implausible];
    }

    public function deleteTrenchRow(int $workOrderId, int $rowId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM wo_trench_rows WHERE id = :id AND work_order_id = :wo_id');
        $stmt->execute([':id' => $rowId, ':wo_id' => $workOrderId]);
    }

    /**
     * Official SEC Handbook §9-1 trench width from cable count (meters).
     */
    public static function lvWidth(int $lv): float
    {
        if ($lv <= 0) {
            return 0.0;
        }
        return match ($lv) {
            1, 2, 3 => 0.40,
            4       => 0.50,
            5       => 0.60,
            6       => 0.70,
            default => round(0.70 + 0.10 * ($lv - 6), 2),
        };
    }

    public static function mvWidth(int $mv): float
    {
        if ($mv <= 0) {
            return 0.0;
        }
        return match ($mv) {
            1       => 0.40,
            2       => 0.60,
            3       => 0.90,
            4       => 1.20,
            5       => 1.50,
            6       => 1.80,
            default => round(0.30 * $mv, 2),
        };
    }

    /**
     * Official SEC Handbook §9-5 percentage-surcharge base rates (Jeddah 2026 & 2021).
     *
     * @return array{lv13:float,lv4p:float,mv1:float,mv2:float,mv3:float,mv4p:float,m3:float}
     */
    private static function surchargeRates(int $year, string $surfaceGroup): array
    {
        $table = [
            2021 => [
                'asphalt' => ['lv13' => 72.0,  'lv4p' => 87.0,  'mv1' => 69.0, 'mv2' => 86.0,  'mv3' => 110.0, 'mv4p' => 133.0, 'm3' => 158.0],
                'earth'   => ['lv13' => 45.0,  'lv4p' => 58.0,  'mv1' => 46.0, 'mv2' => 59.0,  'mv3' => 75.0,  'mv4p' => 93.0,  'm3' => 114.0],
                'alley'   => ['lv13' => 51.0,  'lv4p' => 65.0,  'mv1' => 52.0, 'mv2' => 69.0,  'mv3' => 85.0,  'mv4p' => 103.0, 'm3' => 126.0],
            ],
            2026 => [
                'asphalt' => ['lv13' => 103.0, 'lv4p' => 125.0, 'mv1' => 99.0, 'mv2' => 123.0, 'mv3' => 158.0, 'mv4p' => 191.0, 'm3' => 227.0],
                'earth'   => ['lv13' => 65.0,  'lv4p' => 83.0,  'mv1' => 66.0, 'mv2' => 85.0,  'mv3' => 108.0, 'mv4p' => 134.0, 'm3' => 164.0],
                'alley'   => ['lv13' => 73.0,  'lv4p' => 93.0,  'mv1' => 75.0, 'mv2' => 99.0,  'mv3' => 122.0, 'mv4p' => 148.0, 'm3' => 181.0],
            ],
        ];
        $y = $year === 2021 ? 2021 : 2026;
        return $table[$y][$surfaceGroup] ?? $table[$y]['asphalt'];
    }

    /**
     * Applies Official SEC Unified Contract Rules (§9-1..§9-6 / R-04..R-11) on all trench rows,
     * replacing previous rule-generated ('rules') BOQ items and recalculating totals.
     * Verified against the Official SEC Handbook Page 8 Solved Example (74,302.00 / 5,131.20 SAR).
     *
     * Previously generated trench rows are archived (wo_boq_items_archive) before they are replaced; `$migration` set =
     * system run (archive rows carry the migration id, no user as archiver).
     *
     * A regenerated row with the same item, quantity and prices as the reviewed row it replaces keeps that review
     * (BoqRepository::carryReview, noted); a changed row stays unreviewed.
     *
     * @return array{generated:int, duplicates_skipped?: array<int, int>, archived?: list<array<string, mixed>>, review_carried?: list<array{old_id:int, new_id:int, item_code:string}>}
     */
    public function calculateAndSyncBoq(int $workOrderId, int $userId, ?string $migration = null): array
    {
        $rows = $this->listTrenchRows($workOrderId);
        if ($rows === []) {
            return ['generated' => 0];
        }
        // P0-1: the same sketch extraction pushed twice must not be summed twice into R-04 quantities.
        $dedup = self::dedupeAutoRows($rows);
        $rows = $dedup['rows'];
        $duplicateRowIds = $dedup['duplicate_ids'];

        $orderStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
        $orderStmt->execute([':id' => $workOrderId]);
        $order = $orderStmt->fetch() ?: ['contract_no' => '', 'price_year' => 2026];
        $priceYear = CatalogRepository::detectPriceYear($order);

        // Accumulate quantities per SEC item code with exact formula lines
        /** @var array<string, array{qty:float,rules:array<int,string>,formulas:array<int,string>}> $acc */
        $acc = [];
        $push = static function (string $code, float $qty, string $rule, string $formula) use (&$acc): void {
            if ($qty <= 0) {
                return;
            }
            if (!isset($acc[$code])) {
                $acc[$code] = ['qty' => 0.0, 'rules' => [], 'formulas' => []];
            }
            $acc[$code]['qty'] = round($acc[$code]['qty'] + $qty, 3);
            if (!in_array($rule, $acc[$code]['rules'], true)) {
                $acc[$code]['rules'][] = $rule;
            }
            $acc[$code]['formulas'][] = $formula;
        };

        foreach ($rows as $idx => $r) {
            $rowNum = $idx + 1;
            $layer  = (string)$r['street_layer'];
            $soil   = (string)$r['soil_type'];
            $lv     = max(0, (int)$r['lv_cables']);
            $mv     = max(0, (int)$r['mv_cables']);
            $len    = (float)$r['length_m'];
            $pWidth = (float)$r['protected_width'];
            $paver  = ((int)$r['use_paver']) === 1;
            $tWidth = (float)$r['tile_width'];
            $tType  = (string)$r['tile_type'];

            if ($len <= 0 || ($lv === 0 && $mv === 0)) {
                continue;
            }

            $isMainOrProt = in_array($layer, ['إسفلتي مصان', 'إسفلتي رئيسي / فرعي'], true);
            $isProtected  = ($layer === 'إسفلتي مصان');
            $isMain       = ($layer === 'إسفلتي رئيسي / فرعي');
            $isAlley      = ($layer === 'إسفلتي ممرات');
            $isTile       = ($layer === 'بلاط');
            $isConcrete   = ($layer === 'صبات' || $soil === 'صبة خرسانية');
            $useBackfill  = ($soil === 'باستخدام نواتج الحفريه');
            $isManual     = ($soil === 'يدوية');
            $isRocky      = ($soil === 'صخرية');

            // §9-1: Exact trench width = LV width + MV width (supports combined LV+MV trenches!)
            $wLv = self::lvWidth($lv);
            $wMv = self::mvWidth($mv);
            $trenchWidth = round($wLv + $wMv, 2);

            // Surface group for linear trenching & surcharge rates
            $surfaceGroup = ($isMainOrProt && !$useBackfill && !$isConcrete)
                ? 'asphalt'
                : ($isAlley ? 'alley' : 'earth');
            $rates = self::surchargeRates($priceYear, $surfaceGroup);
            $lvLinearRate = 0.0;
            $mvLinearRate = 0.0;
            $extraM3Total = 0.0;

            if ($isManual) {
                // §9-4: Manual excavation (301030001) = 0.65 × wLv × len + 0.80 × wMv × len
                $handVol = round((0.65 * $wLv + 0.80 * $wMv) * $len, 3);
                $push('301030001', $handVol, 'R-09', "R-09 · صف {$rowNum}: حفر يدوي (0.65×{$wLv} + 0.80×{$wMv}) × {$len} = {$handVol} م3");
            } else {
                // §9-2: Linear trenching — BOTH LV and MV are billed when present in the same trench!
                if ($lv > 0) {
                    $lvIs4 = ($lv >= 4);
                    $lvLinearRate = $lvIs4 ? $rates['lv4p'] : $rates['lv13'];
                    if ($surfaceGroup === 'asphalt') {
                        $lvCode = $lvIs4 ? '301010108' : '301010107';
                    } elseif ($surfaceGroup === 'alley') {
                        $lvCode = $lvIs4 ? '301010104' : '301010103';
                    } else {
                        $lvCode = $lvIs4 ? '301010102' : '301010101';
                    }
                    $push($lvCode, $len, 'R-04', "R-04 · صف {$rowNum}: {$layer} / {$soil} — منخفض ({$lv} كابل) × {$len} م");

                    // §9-4: Extra cubic meters for LV >= 5 cables: 0.065 × (lv - 4) × len
                    if ($lv >= 5) {
                        $extraLvM3 = round(0.065 * ($lv - 4) * $len, 3);
                        $extraM3Total = round($extraM3Total + $extraLvM3, 3);
                        $cubCode = $surfaceGroup === 'asphalt' ? '301010304' : ($surfaceGroup === 'alley' ? '301010302' : '301010301');
                        $push($cubCode, $extraLvM3, 'R-05', "R-05 · صف {$rowNum}: حفر تكعيبي LV ({$lv}-4) × 0.065 × {$len} = {$extraLvM3} م3");
                    }
                }

                if ($mv > 0) {
                    $mvCapped = min(4, $mv);
                    $mvLinearRate = match ($mvCapped) {
                        1 => $rates['mv1'], 2 => $rates['mv2'], 3 => $rates['mv3'], default => $rates['mv4p']
                    };
                    if ($surfaceGroup === 'asphalt') {
                        $mvCode = match ($mvCapped) {
                            1 => '301010213', 2 => '301010214', 3 => '301010215', default => '301010216'
                        };
                    } elseif ($surfaceGroup === 'alley') {
                        $mvCode = match ($mvCapped) {
                            1 => '301010205', 2 => '301010206', 3 => '301010207', default => '301010208'
                        };
                    } else {
                        $mvCode = match ($mvCapped) {
                            1 => '301010201', 2 => '301010202', 3 => '301010203', default => '301010204'
                        };
                    }
                    $push($mvCode, $len, 'R-04', "R-04 · صف {$rowNum}: {$layer} / {$soil} — متوسط ({$mvCapped} كابل) × {$len} م");

                    // §9-4: Extra cubic meters for MV >= 5 cables: 0.24 × (mv - 4) × len
                    if ($mv >= 5) {
                        $extraMvM3 = round(0.24 * ($mv - 4) * $len, 3);
                        $extraM3Total = round($extraM3Total + $extraMvM3, 3);
                        $cubCode = $surfaceGroup === 'asphalt' ? '301010304' : ($surfaceGroup === 'alley' ? '301010302' : '301010301');
                        $push($cubCode, $extraMvM3, 'R-05', "R-05 · صف {$rowNum}: حفر تكعيبي MV ({$mv}-4) × 0.24 × {$len} = {$extraMvM3} م3");
                    }
                }
            }

            // §9-3: Asphalt Reinstatement, Main/Protected Milling & Paver Surcharge
            if ($isMainOrProt && !$isConcrete) {
                $asphaltArea = round($trenchWidth * $len, 2);
                $push('306010001', $asphaltArea, 'R-06', "R-06 · صف {$rowNum}: إعادة سفلتة عرض {$trenchWidth} × طول {$len} = {$asphaltArea} م2");

                if ($isMain && $trenchWidth < 1.0) {
                    $mainMill = round((1.0 - $trenchWidth) * $len, 2);
                    $push('306010004', $mainMill, 'R-07', "R-07 · صف {$rowNum}: كشط رئيسي/فرعي (1 − {$trenchWidth}) × {$len} = {$mainMill} م2");
                } elseif ($isProtected && $pWidth > 1.0 && $pWidth > $trenchWidth) {
                    $protMill = round(($pWidth - $trenchWidth) * $len, 2);
                    $millCode = $priceYear === 2021 ? '306010004' : '306010005';
                    $push($millCode, $protMill, 'R-07', "R-07 · صف {$rowNum}: كشط مصان ({$pWidth} − {$trenchWidth}) × {$len} = {$protMill} م2");
                }

                if ($paver && $trenchWidth > 1.0) {
                    $paverArea = round(($trenchWidth - 1.0) * $len, 2);
                    $push('306010003', $paverArea, 'R-07', "R-07 · صف {$rowNum}: فرادة عرض>1م ({$trenchWidth} − 1) × {$len} = {$paverArea} م2");
                }
            } elseif ($isAlley && $priceYear === 2021) {
                $alleyArea = round($trenchWidth * $len, 2);
                $push('306020008', $alleyArea, 'R-06', "R-06 · صف {$rowNum}: إعادة إسفلت ممرات (عقد 2021) {$trenchWidth} × {$len} = {$alleyArea} م2");
            } elseif ($isConcrete) {
                $concArea = round($trenchWidth * $len, 2);
                $push('306020009', $concArea, 'R-06', "R-06 · صف {$rowNum}: إعادة صبة خرسانية {$trenchWidth} × {$len} = {$concArea} م2");
            }

            // §9-5: Percentage Surcharge Items (quantity = SAR base amount, NOT meters!)
            if (!$isManual) {
                $baseSar = round(($lvLinearRate + $mvLinearRate) * $len + ($extraM3Total * $rates['m3']), 2);
                if ($isRocky && $baseSar > 0) {
                    $push('301010307', $baseSar, 'R-09', "R-09 · صف {$rowNum}: أساس النسبة الصخرية = ({$lvLinearRate}+{$mvLinearRate})×{$len} + {$extraM3Total}×{$rates['m3']} = {$baseSar} ر.س");
                } elseif (($isTile && $useBackfill) || $isConcrete) {
                    $earthRates = self::surchargeRates($priceYear, 'earth');
                    $eLvRate = $lv > 0 ? ($lv >= 4 ? $earthRates['lv4p'] : $earthRates['lv13']) : 0.0;
                    $eMvRate = $mv > 0 ? match (min(4, $mv)) { 1 => $earthRates['mv1'], 2 => $earthRates['mv2'], 3 => $earthRates['mv3'], default => $earthRates['mv4p'] } : 0.0;
                    $tileBaseSar = round(($eLvRate + $eMvRate) * $len + ($extraM3Total * $earthRates['m3']), 2);
                    if ($tileBaseSar > 0) {
                        $push('301010308', $tileBaseSar, 'R-09', "R-09 · صف {$rowNum}: أساس نسبة البلاط/الصبة (أسعار ترابي {$priceYear}) = {$tileBaseSar} ر.س");
                    }
                }
            }

            // §9-6: Tile Reinstatement + Curbs (306020012 = trenchWidth per official model)
            if ($tType !== '' && ($tWidth > 0 || $isTile)) {
                $effTileW = $tWidth > 0 ? $tWidth : $trenchWidth;
                $tileArea = round($effTileW * $len, 2);
                $push($tType, $tileArea, 'R-11', "R-11 · صف {$rowNum}: إعادة بلاط عرض {$effTileW} × {$len} = {$tileArea} م2");
                $push('306020012', $trenchWidth, 'R-11', "R-11 · صف {$rowNum}: بردورات أرصفة (عرض الخندق {$trenchWidth} م حسب النموذج الرسمي)");
            }
        }

        // Replace ONLY the rows this engine generated (source_ref «توليد آلي بقواعد الحفريات …»), each archived first.
        // Other source='rules' rows — human-confirmed smart suggestions («مقترح ذكي مؤكد بشرياً …»), scenario templates —
        // are never touched here. Archive + replace = one transaction (or the caller's), the order row locked so two
        // runs cannot interleave.
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->prepare('SELECT id FROM work_orders WHERE id = :id FOR UPDATE')->execute([':id' => $workOrderId]);
            $oldStmt = $this->pdo->prepare("SELECT * FROM wo_boq_items WHERE work_order_id = :wo_id AND source = 'rules' AND source_ref LIKE :pfx ORDER BY id");
            $oldStmt->execute([':wo_id' => $workOrderId, ':pfx' => self::TRENCH_ROWS_SOURCE_REF . '%']);
            $oldRows = $oldStmt->fetchAll();
            $replaced = [];
            $carried = [];
            $canArchive = (new RowArchive($this->pdo))->isReady('wo_boq_items');
            foreach (array_map(static fn(array $r): int => (int)$r['id'], $oldRows) as $oldId) {
                if ($canArchive) {
                    $row = $this->boqRepo->archiveItem($workOrderId, $oldId, 'R-04..R-11: إعادة حساب المقايسة من صفوف الحفر — الصف القديم اتأرشف' . ($migration !== null ? " (migration {$migration})" : ''), $migration === null ? $userId : null, $migration);
                    if ($row !== null) {
                        $replaced[] = $row;
                    }
                } else {
                    // before migration 011 (no archive table): generated rows only, as before
                    $this->boqRepo->deleteItem($workOrderId, $oldId);
                }
            }

            $pricing = new PricingService($this->catalogRepo);
            $generated = 0;
            foreach ($acc as $code => $info) {
                $codeStr = (string)$code;
                $resolved = $pricing->resolveItemForOrder($codeStr, $order, "بند عقد موحد {$codeStr}", 'M');
                $formulaSummary = implode(' | ', $info['formulas']);
                $ruleTag = implode(',', $info['rules']);

                $newId = $this->boqRepo->addItem($workOrderId, [
                    'contract_item_id'      => $resolved['catalog_id'],
                    'item_code'             => $resolved['target_code'],
                    'description'           => $resolved['description'] ?? "بند عقد موحد {$codeStr}",
                    'unit'                  => $resolved['unit'] ?? 'M',
                    'quantity'              => $info['qty'],
                    'contractor_unit_price' => $resolved['contractor_price'],
                    'consultant_unit_price' => $resolved['consultant_price'],
                    'source'                => 'rules',
                    'source_ref'            => self::TRENCH_ROWS_SOURCE_REF . ' ' . $ruleTag,
                    'notes'                 => "[{$ruleTag}] " . Helpers::strSub($formulaSummary, 0, 460),
                ], $userId);
                $generated++;
                // a reviewed row regenerated unchanged (same item, quantity, prices) keeps its human review; any change
                // (e.g. a corrected quantity) leaves the new row unreviewed
                $price = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
                foreach ($oldRows as $k => $old) {
                    if ((string)$old['item_code'] === (string)$resolved['target_code'] && abs((float)$old['quantity'] - round($info['qty'], 3)) < 0.0005
                        && $price($old['contractor_unit_price']) === $price($resolved['contractor_price']) && $price($old['consultant_unit_price']) === $price($resolved['consultant_price'])) {
                        if ($this->boqRepo->carryReview($workOrderId, $newId, $old)) {
                            $carried[] = ['old_id' => (int)$old['id'], 'new_id' => $newId, 'item_code' => (string)$old['item_code']];
                        }
                        unset($oldRows[$k]);
                        break;
                    }
                }
            }
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return ['generated' => $generated, 'duplicates_skipped' => $duplicateRowIds, 'archived' => $replaced, 'review_carried' => $carried];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getSiteAnswers(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT a.*, u.name AS user_name
            FROM wo_site_answers a
            LEFT JOIN users u ON u.id = a.answered_by
            WHERE a.work_order_id = :wo_id
        ");
        $stmt->execute([':wo_id' => $workOrderId]);
        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $map[(string)$row['question_key']] = $row;
        }
        return $map;
    }

    /** source_ref of the BOQ row a site-question answer owns (one row per answered question, RN-008). */
    public static function siteAnswerSourceRef(string $questionKey): string
    {
        return 'أسئلة الموقع (' . $questionKey . ')';
    }

    /** Message shown when an approved (locked) order is changed — same text as the other BOQ routes. */
    public const APPROVED_LOCK_MESSAGE = 'النسخة معتمدة ومقفلة. افتح إصداراً جديداً أولاً.';

    /**
     * Item code of a site question for an order, resolved server-side from site_questions for the order's contract
     * year (SiteQuestionService::codeForYear). The year comes ONLY from the contract (CatalogRepository::contractPriceYear):
     * unknown contract → year NULL and code '' (never a 2026 guess). Questions not in site_questions (dynamic Q-15 UDS)
     * keep the given code.
     *
     * @param array<string, mixed> $order
     * @return array{code:string, known:bool, year:?int}
     */
    public function siteQuestionCodeForOrder(string $questionKey, array $order, string $givenCode): array
    {
        $year = CatalogRepository::contractPriceYear($order);
        $stmt = $this->pdo->prepare('SELECT * FROM site_questions WHERE q_id = :q LIMIT 1');
        $stmt->execute([':q' => $questionKey]);
        $q = $stmt->fetch();
        if (!is_array($q)) {
            return ['code' => trim($givenCode), 'known' => false, 'year' => $year];
        }
        if ($year === null) {
            return ['code' => '', 'known' => true, 'year' => null];
        }
        return ['code' => SiteQuestionService::codeForYear($q, $year), 'known' => true, 'year' => $year];
    }

    /**
     * Records a site-question answer and keeps exactly ONE BOQ row for it (RN-007 / RN-008):
     *  - refused (RuntimeException, nothing saved) on an approved order;
     *  - the item code comes from site_questions for the order's contract year — a different posted code is ignored
     *    (logged); unknown contract year → the answer is recorded, no BOQ row (never a guessed year);
     *  - «yes» + qty > 0: the question's existing row (or an existing row of the same item) is updated to the answer's
     *    quantity instead of adding a new one; duplicates of that item are archived (wo_boq_items_archive) then removed;
     *  - «no» / qty 0: the question's own row is archived then removed.
     * One transaction (or the caller's), order row locked FOR UPDATE so a double submit cannot add two rows.
     *
     * @return array{item_code:string, code_mismatch:bool, action:string, message:string, kept_id:?int, archived:list<array<string, mixed>>, found:bool, before:?array<string, mixed>, after:?array<string, mixed>}
     */
    public function saveSiteAnswer(
        int $workOrderId,
        string $questionKey,
        string $itemCode,
        string $answer,
        float $quantity,
        int $userId
    ): array {
        $isYes = $answer === 'yes';
        $qty = $isYes ? max(0.0, round($quantity, 3)) : 0.0;

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $order = $this->lockOrder($workOrderId);
            $q = $this->siteQuestionCodeForOrder($questionKey, $order, $itemCode);
            $mismatch = $q['known'] && $q['year'] !== null && trim($itemCode) !== '' && $q['code'] !== trim($itemCode);
            if ($mismatch) {
                error_log("MI PRO saveSiteAnswer: order {$workOrderId} {$questionKey} posted code " . trim($itemCode) . " ignored; site_questions code for the contract year = {$q['code']}");
            }
            // P0-2: questions without a contract item («بدون بند تعاقدي») record the answer only, never a BOQ line
            $sync = $this->syncSiteAnswerBoqRow($workOrderId, $questionKey, $q['code'], $isYes, $qty, $userId);
            $stmt = $this->pdo->prepare("
                INSERT INTO wo_site_answers (work_order_id, question_key, item_code, answer, quantity, answered_by)
                VALUES (:wo_id, :qkey, :code, :ans, :qty, :uid)
                ON DUPLICATE KEY UPDATE
                    item_code = VALUES(item_code),
                    answer = VALUES(answer),
                    quantity = VALUES(quantity),
                    answered_by = VALUES(answered_by)
            ");
            $stmt->execute([
                ':wo_id' => $workOrderId,
                ':qkey'  => $questionKey,
                ':code'  => $sync['item_code'] !== '' ? $sync['item_code'] : trim($itemCode),
                ':ans'   => $isYes ? 'yes' : 'no',
                ':qty'   => $qty,
                ':uid'   => $userId,
            ]);
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $sync + ['code_mismatch' => $mismatch];
    }

    /**
     * Locks the work-order row (SELECT … FOR UPDATE; the caller holds the transaction) and refuses approved orders.
     *
     * @return array<string, mixed>
     */
    private function lockOrder(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1 FOR UPDATE');
        $stmt->execute([':id' => $workOrderId]);
        $order = $stmt->fetch();
        if (!is_array($order)) {
            throw new \RuntimeException("أمر العمل #{$workOrderId} غير موجود.");
        }
        if ((string)$order['status'] === 'approved') {
            throw new \RuntimeException(self::APPROVED_LOCK_MESSAGE);
        }
        return $order;
    }

    /**
     * RN-007 / RN-008 core, shared by saveSiteAnswer and migration 011: makes the BOQ hold exactly ONE row for an
     * answered site question. `$code` = the question's code for the order's contract year (resolved by the caller).
     * Kept row = the question's own row (source_ref «أسئلة الموقع (Q-xx)», newest), else the oldest row of the same
     * item (adopted: a copy is archived first); it is re-linked to the catalog item of the order's contract
     * (code / description / unit / prices) and gets quantity = the answer. Every other row of the question or of that
     * item is archived then removed. Rows owned by ANOTHER question are never touched here (re-coded by their own
     * answer). No BOQ change — only a message — when the contract year is unknown or the code is not in that contract's
     * catalog (an existing row stays as it is). Idempotent. Removal needs the archive table (migration 011): before it
     * exists, rows are left in place. Locks the order row; refuses approved orders. `$migration` set = system change:
     * no human-review marks (verification_state kept, a note marker instead), archive rows carry the migration id.
     *
     * @return array{item_code:string, action:string, message:string, kept_id:?int, archived:list<array<string, mixed>>, found:bool, before:?array<string, mixed>, after:?array<string, mixed>}
     */
    public function syncSiteAnswerBoqRow(
        int $workOrderId,
        string $questionKey,
        string $code,
        bool $yes,
        float $quantity,
        int $userId,
        ?string $migration = null
    ): array {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $res = $this->syncSiteAnswerBoqRowLocked($workOrderId, $questionKey, trim($code), $yes, $quantity, $userId, $migration);
            if ($ownTx) {
                $this->pdo->commit();
            }
            return $res;
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array{item_code:string, action:string, message:string, kept_id:?int, archived:list<array<string, mixed>>, found:bool, before:?array<string, mixed>, after:?array<string, mixed>}
     */
    private function syncSiteAnswerBoqRowLocked(int $workOrderId, string $questionKey, string $code, bool $yes, float $quantity, int $userId, ?string $migration): array
    {
        $order = $this->lockOrder($workOrderId);
        $year = CatalogRepository::contractPriceYear($order);
        $ref = self::siteAnswerSourceRef($questionKey);
        $rowsStmt = $this->pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :wo ORDER BY id ASC');
        $rowsStmt->execute([':wo' => $workOrderId]);
        $rows = $rowsStmt->fetchAll();
        $own = array_values(array_filter($rows, static fn(array $r): bool => (string)($r['source_ref'] ?? '') === $ref));
        $archiver = new RowArchive($this->pdo);
        $canArchive = $archiver->isReady('wo_boq_items');
        $actor = $migration === null ? $userId : null;
        $tag = $migration !== null ? " (migration {$migration})" : '';
        $archived = [];
        $archive = function (array $r, string $reason) use ($workOrderId, $actor, $migration, &$archived): void {
            $row = $this->boqRepo->archiveItem($workOrderId, (int)$r['id'], $reason, $actor, $migration);
            if ($row !== null) {
                $archived[] = $row;
            }
        };
        $snap = static fn(?array $r): ?array => $r === null ? null : [
            'id' => (int)$r['id'], 'item_code' => (string)$r['item_code'], 'quantity' => (float)$r['quantity'],
            'contractor_unit_price' => $r['contractor_unit_price'], 'consultant_unit_price' => $r['consultant_unit_price'],
            'source' => (string)$r['source'], 'source_ref' => $r['source_ref'], 'verification_state' => (string)$r['verification_state'],
        ];
        $out = static function (string $action, string $message, string $itemCode, ?int $keptId = null, ?array $before = null, ?array $after = null, bool $found = false) use (&$archived): array {
            return ['item_code' => $itemCode, 'action' => $action, 'message' => $message, 'kept_id' => $keptId, 'archived' => $archived,
                'found' => $found, 'before' => $before, 'after' => $after];
        };

        if ($yes && $quantity > 0 && $year === null) {
            return $out('unknown_year', "سنة أسعار عقد الأمر (" . ($order['contract_no'] ?: 'بدون عقد') . ") غير معروفة — اتسجلت الإجابة بس، من غير بند في المقايسة (من غير تخمين سنة). صحّح عقد الأمر الأول.", $code, null, $own !== [] ? $snap($own[0]) : null);
        }
        if ($yes && $quantity > 0 && $code === '') {
            // «yes» on a question with no item in the contract's year (Q-13, Q-03B on a 2021 order): the answer is
            // recorded, the BOQ is not touched (never the «no» / archive path)
            return $out('no_item', "السؤال {$questionKey} ما لوش بند تعاقدي في عقد الأمر ({$year}) — اتسجلت الإجابة بس، والمقايسة ما اتغيرتش.", $code, null, $own !== [] ? $snap($own[0]) : null);
        }
        if (!$yes || $quantity <= 0) {
            if ($own === []) {
                return $out('none', "اتسجلت الإجابة «لا» للسؤال {$questionKey}.", $code);
            }
            if (!$canArchive) {
                return $out('kept_no_archive', "اتسجلت الإجابة «لا» للسؤال {$questionKey}؛ صف المقايسة فضل مكانه (جدول الأرشيف لسه مش موجود — migration 011).", $code, null, $snap($own[0]));
            }
            foreach ($own as $r) {
                $archive($r, "RN-008: إجابة {$questionKey} بقت «لا» / صفر — صف السؤال اتأرشف{$tag}");
            }
            return $out('archived', "اتسجلت الإجابة «لا» للسؤال {$questionKey} وصف البند اتشال من المقايسة (محفوظ في الأرشيف).", $code, null, $snap($own[0]));
        }

        $resolved = (new PricingService($this->catalogRepo))->resolveItemForOrder($code, $order, "بند سؤال الموقع {$code}", 'EA');
        if (!$resolved['found']) {
            error_log("MI PRO syncSiteAnswerBoqRow: order {$workOrderId} {$questionKey} code {$code} not in the catalog of contract {$order['contract_no']} ({$year}) — answer recorded, BOQ untouched");
            return $out('unresolved', "الكود {$code} مش في كتالوج عقد الأمر ({$year}) — اتسجلت الإجابة بس، والمقايسة ما اتغيرتش.", $code, null, $own !== [] ? $snap($own[0]) : null);
        }
        $target = (string)$resolved['target_code'];
        $otherQuestion = static fn(array $r): bool => str_starts_with((string)($r['source_ref'] ?? ''), 'أسئلة الموقع (') && (string)$r['source_ref'] !== $ref;
        $same = array_values(array_filter($rows, static fn(array $r): bool => (string)$r['item_code'] === $target
            && (string)($r['source_ref'] ?? '') !== $ref && !$otherQuestion($r)));
        $keep = $own !== [] ? $own[count($own) - 1] : ($same[0] ?? null);
        $adopted = $own === [] && $keep !== null;
        $before = $snap($keep);

        if ($canArchive && $keep !== null) {
            foreach (array_merge($own, $same) as $r) {
                if ((int)$r['id'] !== (int)$keep['id']) {
                    $archive($r, "RN-008: مكرر لبند إجابة {$questionKey} ({$target}) — المحتفظ به الصف #{$keep['id']}{$tag}");
                }
            }
        }
        if ($adopted && $canArchive) {
            // a copy of the adopted row as it was (source / quantity / prices) before the answer takes it over
            $archiver->archive('wo_boq_items', (int)$keep['id'], $workOrderId, "RN-008: نسخة الصف قبل ما إجابة {$questionKey} تتبناه (الصف فضل في المقايسة){$tag}", $actor, $migration);
        }

        if ($keep === null) {
            $data = [
                'contract_item_id'      => $resolved['catalog_id'],
                'item_code'             => $target,
                'description'           => (string)$resolved['description'],
                'unit'                  => (string)$resolved['unit'],
                'quantity'              => $quantity,
                'contractor_unit_price' => $resolved['contractor_price'],
                'consultant_unit_price' => $resolved['consultant_price'],
                'source'                => 'manual',
                'source_ref'            => $ref,
                'notes'                 => 'مضاف من أسئلة الموقع (' . $questionKey . ')' . ($migration !== null ? " [migration {$migration}]" : ''),
            ];
            if ($migration !== null) {
                $data['verification_state'] = 'auto_extracted'; // system-added: a human still has to review it
            }
            $id = $this->boqRepo->addItem($workOrderId, $data, $userId);
            $added = $this->pdo->prepare('SELECT * FROM wo_boq_items WHERE id = :id');
            $added->execute([':id' => $id]);
            return $out('added', "اتسجلت إجابة {$questionKey} واتضاف البند {$target} للمقايسة بكمية " . round($quantity, 3) . '.', $target, $id, null, $snap($added->fetch() ?: null), true);
        }

        $changed = false;
        $kId = (int)$keep['id'];
        $cid = $resolved['catalog_id'];
        $kDesc = (string)$resolved['description'];
        $kUnit = (string)$resolved['unit'];
        if ((int)($keep['contract_item_id'] ?? 0) !== (int)($cid ?? 0) || (string)$keep['item_code'] !== $target
            || (string)$keep['description'] !== $kDesc || (string)$keep['unit'] !== $kUnit
            || (string)($keep['source_ref'] ?? '') !== $ref || (string)$keep['source'] !== 'manual') {
            $this->boqRepo->relinkItem($workOrderId, $kId, $cid, $target, $kDesc, $kUnit, $ref, 'manual');
            $changed = true;
        }
        $price = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
        $cP = $price($resolved['contractor_price']);
        $sP = $price($resolved['consultant_price']);
        $notes = (string)($keep['notes'] ?? '');
        if (abs((float)$keep['quantity'] - round($quantity, 3)) > 0.0005
            || $price($keep['contractor_unit_price']) !== $cP || $price($keep['consultant_unit_price']) !== $sP) {
            $this->boqRepo->updateItem($workOrderId, $kId, $quantity, $cP, $sP, $notes, $actor, $migration === null);
            $changed = true;
        } elseif ($changed || $archived !== []) {
            $this->boqRepo->recalculateTotals($workOrderId);
        }
        if ($changed && $migration !== null) {
            $this->boqRepo->appendNote($workOrderId, $kId, " [migration {$migration}: {$questionKey} → {$target} × " . round($quantity, 3) . ']');
        }
        $after = $this->pdo->prepare('SELECT * FROM wo_boq_items WHERE id = :id');
        $after->execute([':id' => $kId]);
        $action = $adopted ? 'adopted' : ($changed ? 'updated' : 'unchanged');
        $msg = match ($action) {
            'adopted' => "اتسجلت إجابة {$questionKey}: صف البند {$target} الموجود في المقايسة بقى صف الإجابة بكمية " . round($quantity, 3) . ' (من غير تكرار).',
            'updated' => "اتسجلت إجابة {$questionKey} واتحدثت كمية البند {$target} في المقايسة إلى " . round($quantity, 3) . ' (صف واحد).',
            default   => "اتسجلت إجابة {$questionKey}؛ البند {$target} موجود بنفس الكمية.",
        };
        return $out($action, $msg . ($archived !== [] ? ' اتأرشف ' . count($archived) . ' صف مكرر.' : ''), $target, $kId, $before, $snap($after->fetch() ?: null), true);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listDecisions(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT d.*, u.name AS user_name
            FROM wo_decisions d
            LEFT JOIN users u ON u.id = d.user_id
            WHERE d.work_order_id = :wo_id
            ORDER BY d.created_at DESC
        ");
        $stmt->execute([':wo_id' => $workOrderId]);
        return $stmt->fetchAll();
    }

    public function recordDecision(int $workOrderId, string $ruleCode, string $note, int $userId): void
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO wo_decisions (work_order_id, rule_code, decision_note, user_id)
            VALUES (:wo_id, :code, :note, :uid)
        ");
        $stmt->execute([
            ':wo_id' => $workOrderId,
            ':code'  => Helpers::strSub($ruleCode, 0, 20),
            ':note'  => Helpers::strSub($note, 0, 1000),
            ':uid'   => $userId,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listVersions(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT v.*, u.name AS approver_name
            FROM wo_versions v
            LEFT JOIN users u ON u.id = v.approved_by
            WHERE v.work_order_id = :wo_id
            ORDER BY v.version_no DESC, v.id DESC
        ");
        $stmt->execute([':wo_id' => $workOrderId]);
        return $stmt->fetchAll();
    }

    /**
     * Gets saved drawing counts (D-01..D-07) for a work order.
     *
     * @return array<string, int>
     */
    public function getDrawingCounts(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM wo_drawing_counts WHERE work_order_id = :id LIMIT 1');
        $stmt->execute([':id' => $workOrderId]);
        $row = $stmt->fetch();
        return [
            'lv_70_feeders'  => (int)($row['lv_70_feeders'] ?? 0),
            'lv_185_feeders' => (int)($row['lv_185_feeders'] ?? 0),
            'lv_300_feeders' => (int)($row['lv_300_feeders'] ?? 0),
            'pillars_count'  => (int)($row['pillars_count'] ?? 0),
            'mv_500_joints'  => (int)($row['mv_500_joints'] ?? 0),
            'mv_500_terms'   => (int)($row['mv_500_terms'] ?? 0),
            'mv_tests_count' => (int)($row['mv_tests_count'] ?? 0),
        ];
    }

    /**
     * Saves drawing counts and applies rules D-02, D-03, D-04, D-07 into BOQ items.
     *
     * @param array<string, mixed> $post
     * @return array{applied:int}
     */
    public function saveAndApplyDrawingCounts(int $workOrderId, array $post, int $userId): array
    {
        $lv70   = max(0, (int)($post['lv_70_feeders'] ?? 0));
        $lv185  = max(0, (int)($post['lv_185_feeders'] ?? 0));
        $lv300  = max(0, (int)($post['lv_300_feeders'] ?? 0));
        $pil    = max(0, (int)($post['pillars_count'] ?? 0));
        $mvSp   = max(0, (int)($post['mv_500_joints'] ?? 0));
        $mvTerm = max(0, (int)($post['mv_500_terms'] ?? 0));
        $mvTest = max(0, (int)($post['mv_tests_count'] ?? 0));

        $stmt = $this->pdo->prepare("
            INSERT INTO wo_drawing_counts (
                work_order_id, lv_70_feeders, lv_185_feeders, lv_300_feeders,
                pillars_count, mv_500_joints, mv_500_terms, mv_tests_count
            ) VALUES (
                :wo, :l70, :l185, :l300, :pil, :sp, :tm, :tst
            )
            ON DUPLICATE KEY UPDATE
                lv_70_feeders = VALUES(lv_70_feeders),
                lv_185_feeders = VALUES(lv_185_feeders),
                lv_300_feeders = VALUES(lv_300_feeders),
                pillars_count = VALUES(pillars_count),
                mv_500_joints = VALUES(mv_500_joints),
                mv_500_terms = VALUES(mv_500_terms),
                mv_tests_count = VALUES(mv_tests_count)
        ");
        $stmt->execute([
            ':wo'   => $workOrderId,
            ':l70'  => $lv70,
            ':l185' => $lv185,
            ':l300' => $lv300,
            ':pil'  => $pil,
            ':sp'   => $mvSp,
            ':tm'   => $mvTerm,
            ':tst'  => $mvTest,
        ]);

        // Replace previous drawing-rule ('ocr') BOQ items cleanly
        $this->pdo->prepare("DELETE FROM wo_boq_items WHERE work_order_id = :wo AND source = 'ocr'")
            ->execute([':wo' => $workOrderId]);

        $derived = [];
        // D-02: LV terminations = count × 2
        if ($lv70 + $lv185 > 0) {
            $q = ($lv70 + $lv185) * 2;
            $derived['305010301'] = [$q, "[D-02] نهايات جهد منخفض (70/185): (" . ($lv70 + $lv185) . ") × 2 نهاية = {$q}"];
        }
        if ($lv300 + $pil > 0) {
            $q = ($lv300 + $pil) * 2;
            $derived['305010302'] = [$q, "[D-02] نهايات جهد منخفض (300/كبائن): (" . ($lv300 + $pil) . ") × 2 نهاية = {$q}"];
        }
        // D-03: MV 13.8kV 500 joints
        if ($mvSp > 0) {
            $derived['305020102'] = [$mvSp, "[D-03] لحامات جهد متوسط 13.8 ك.ف (500) من خانة SP بالرسم = {$mvSp}"];
        }
        // D-04: MV 13.8kV 500 terminations
        if ($mvTerm > 0) {
            $derived['305020402'] = [$mvTerm, "[D-04] نهايات جهد متوسط 13.8 ك.ف (500) من أطقم النهايات = {$mvTerm}"];
        }
        $orderStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
        $orderStmt->execute([':id' => $workOrderId]);
        $order = $orderStmt->fetch() ?: ['contract_no' => '', 'price_year' => 2026];

        // D-07 / K-07: MV cable testing (VLF / PD) — contract-year official code (310000020/2026 or 311000016/2021)
        if ($mvTest > 0) {
            $mvTestCode = PricingService::resolveMvTestCodeForOrder($order, false);
            $derived[$mvTestCode] = [$mvTest, "[K-07/D-07] اختبارات مسارات كابلات الجهد المتوسط المتصلة على الرسم = {$mvTest}"];
        }

        $pricing = new PricingService($this->catalogRepo);
        $applied = 0;
        foreach ($derived as $code => [$qty, $note]) {
            $codeStr = (string)$code;
            $resolved = $pricing->resolveItemForOrder($codeStr, $order, "بند قاعدة كروكي {$codeStr}", 'EA');
            $this->boqRepo->addItem($workOrderId, [
                'contract_item_id'      => $resolved['catalog_id'],
                'item_code'             => $resolved['target_code'],
                'description'           => $resolved['description'] ?? "بند قاعدة كروكي {$codeStr}",
                'unit'                  => $resolved['unit'] ?? 'EA',
                'quantity'              => (float)$qty,
                'contractor_unit_price' => $resolved['contractor_price'],
                'consultant_unit_price' => $resolved['consultant_price'],
                'source'                => 'ocr',
                'source_ref'            => 'أعداد الكروكي K-01..K-07 (D-01..D-07)',
                'notes'                 => $note,
            ], $userId);
            $applied++;
        }

        return ['applied' => $applied];
    }

    /**
     * Quick-entry for cables, HDD horizontal drilling, micro-trenching, joints & terminations (Tab 3).
     *
     * @param array<string, mixed> $post
     * @return array{added:int}
     */
    public function addQuickSecExtras(int $workOrderId, array $post, int $userId): array
    {
        $map = [
            '301020001' => 'حفرية دقيقة جهد منخفض (م)',
            '301020002' => 'حفرية دقيقة جهد متوسط (م)',
            '302020001' => 'حفر أفقي HDD — 1 ماسورة',
            '302020002' => 'حفر أفقي HDD — 2 ماسورة',
            '302020003' => 'حفر أفقي HDD — 4 ماسورة',
            '302020004' => 'حفر أفقي HDD — 6 ماسورة',
            '304010101' => 'تمديد كابل جهد منخفض 185 مم2',
            '304010102' => 'تمديد كابل جهد منخفض 300 مم2',
            '304010201' => 'تمديد كابل جهد متوسط 185/300 مم2',
            '304010202' => 'تمديد كابل جهد متوسط 500 مم2',
            '305020102' => 'لحامات جهد متوسط 500 مم2 (13.8 ك.ف)',
            '305020402' => 'نهايات جهد متوسط 500 مم2 (13.8 ك.ف)',
        ];

        $orderStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
        $orderStmt->execute([':id' => $workOrderId]);
        $order = $orderStmt->fetch() ?: ['contract_no' => '', 'price_year' => 2026];

        $pricing = new PricingService($this->catalogRepo);
        $added = 0;
        foreach ($map as $code => $label) {
            $raw = $post['extra_' . $code] ?? '';
            $qty = CalculationEngine::parseNullableNumber((string)$raw);
            if ($qty === null || $qty <= 0) {
                continue;
            }
            $codeStr = (string)$code;
            $resolved = $pricing->resolveItemForOrder($codeStr, $order, $label, 'M');
            $this->boqRepo->addItem($workOrderId, [
                'contract_item_id'      => $resolved['catalog_id'],
                'item_code'             => $resolved['target_code'],
                'description'           => $resolved['description'] ?? $label,
                'unit'                  => $resolved['unit'] ?? 'M',
                'quantity'              => $qty,
                'contractor_unit_price' => $resolved['contractor_price'],
                'consultant_unit_price' => $resolved['consultant_price'],
                'source'                => 'calc_excel',
                'source_ref'            => 'إدخال مباشر من حساب الكميات',
                'notes'                 => "[R-14] إدخال مباشر من نموذج حساب الكميات ({$label})",
            ], $userId);
            $added++;
        }

        return ['added' => $added];
    }

    /**
     * Quick-entry for SEC Soil, Asphalt & Compaction Lab Tests Certificate (شهادة اختبارات التربة والإسفلت).
     *
     * @param array<string, mixed> $post
     * @return array{added:int}
     */
    public function addLabTestItems(int $workOrderId, array $post, int $userId): array
    {
        $labMap = [
            '307010005' => 'اختبار دك التربة للكثافة الحقلية',
            '307010001' => 'تصنيف التربة (التدريج الحبيبي - حدود أتربرج)',
            '307010002' => 'الكثافة القصوى للتربة (بروكتر Proctor)',
            '307020001' => 'تقييم الرش لمادتي MC1 / RC2',
            '307040001' => 'اختبار دك الإسفلت بأخذ قوالب إسفلتية / الجهاز النووي',
            '307040002' => 'تعيين نسبة الإسفلت والتدرج الحبيبي',
            '307040003' => 'اختبار مارشال (الثبات - الانسياب - الكثافة القصوى Gmm)',
            '307030001' => 'اختبار هبوط الخرسانة مع قياس درجة الحرارة',
            '307030002' => 'إعداد القوالب الخرسانية وصبها مع الكسر',
        ];

        $orderStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
        $orderStmt->execute([':id' => $workOrderId]);
        $order = $orderStmt->fetch() ?: ['contract_no' => '', 'price_year' => 2026];

        $pricing = new PricingService($this->catalogRepo);
        $added = 0;
        foreach ($labMap as $code => $label) {
            $raw = $post['lab_' . $code] ?? '';
            $qty = CalculationEngine::parseNullableNumber((string)$raw);
            if ($qty === null || $qty <= 0) {
                continue;
            }
            $codeStr = (string)$code;
            $resolved = $pricing->resolveItemForOrder($codeStr, $order, $label, 'EA');

            $this->boqRepo->addItem($workOrderId, [
                'contract_item_id'      => $resolved['catalog_id'],
                'item_code'             => $resolved['target_code'],
                'description'           => $resolved['description'] ?? $label,
                'unit'                  => $resolved['unit'] ?? 'EA',
                'quantity'              => $qty,
                'contractor_unit_price' => $resolved['contractor_price'],
                'consultant_unit_price' => $resolved['consultant_price'],
                'source'                => 'manual',
                'source_ref'            => 'شهادة اختبارات التربة والإسفلت والدك',
                'notes'                 => "بند شهادة مختبر ({$label})",
            ], $userId);
            $added++;
        }

        return ['added' => $added];
    }

    public function recordApprovedVersion(array $order, int $userId, string $note = ''): void
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO wo_versions (
                work_order_id, version_no, contractor_total, consultant_total,
                items_count, approved_by, note
            ) VALUES (
                :wo_id, :ver, :c_tot, :s_tot, :cnt, :uid, :note
            )
        ");
        $stmt->execute([
            ':wo_id' => (int)$order['id'],
            ':ver'   => (int)($order['version_no'] ?? 1),
            ':c_tot' => (float)($order['contractor_total'] ?? 0),
            ':s_tot' => (float)($order['consultant_total'] ?? 0),
            ':cnt'   => (int)($order['items_count'] ?? 0),
            ':uid'   => $userId,
            ':note'  => $note !== '' ? $note : null,
        ]);
    }
}
