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
     * Batch 29 re-review M2: the ONE numbering of an order's excavation segments — «مقطع N» = the place of the row among
     * ALL its rows in id order (an excluded row keeps its number). The frame (trench_frame_edit.php) and D-18's text
     * (RulesEngine::d18SegmentText) both use it, so the number on the screen is the number in the message.
     *
     * @param list<array<string, mixed>> $allRows
     * @return array<int, int> row id => segment number
     */
    public static function segmentPositions(array $allRows): array
    {
        $ids = array_map(static fn(array $r): int => (int)($r['id'] ?? 0), $allRows);
        sort($ids);
        $pos = [];
        foreach ($ids as $i => $id) {
            $pos[$id] = $i + 1;
        }
        return $pos;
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
     * The order's joint boxes («مربع اللحام», table wo_trench_boxes, migration 074), [] when the table is not there yet
     * (a database before 074 computes as before). A TEMPORARY table of the same name (074 --dry-run) is seen too.
     *
     * @return list<array<string, mixed>>
     */
    public function listTrenchBoxes(int $workOrderId): array
    {
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM wo_trench_boxes WHERE work_order_id = :id ORDER BY id ASC');
            $stmt->execute([':id' => $workOrderId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1146) { // table does not exist
                return [];
            }
            throw $e;
        }
    }

    /**
     * Joint box depth by type, the official 2021 model «2021_نموذج حساب الكميات نسخة 2025.xlsx» Sheet1!E35:E37
     * =IF(C="(LT)مربع",0.65,IF(C="(HT)مربع",0.8,"")).
     */
    public static function boxDepth(string $boxType): float
    {
        return match (strtoupper(trim($boxType))) {
            'HT' => 0.80,
            'LT' => 0.65,
            default => 0.0,
        };
    }

    /**
     * The quantities of the joint boxes («ابعاد مربع اللحام», the official 2021 model Sheet1 rows 33–37, the same section on
     * the order's own «حساب كميات العقد الموحد» p1): per box (street A, soil B, type C → depth E, width G, length I, paved
     * width K, paved length M) —
     *  - cubic excavation (O48 / O49 / O50) E × G × I: 301010304 on «إسفلتي رئيسي / فرعي» + «عاديه» and on «إسفلتي مصان» +
     *    «عاديه» with K × M > 0; 301010301 on «ترابي» + «باستخدام نواتج الحفريه»; 301010302 on «إسفلتي ممرات» + backfill;
     *  - re-asphalt 306010001 (F48 / BG35) G × I on main / sub + «عاديه» and on «مصان» + «عاديه» with K, M > 0;
     *  - milling of a «مصان» box (F49 / BJ35) max(0, K × M − G × I) — 306010004 (2021) / 306010005 (2026), as R-07 rows;
     *  - alley re-asphalt 306020008 (F51) G × I on an alley box + backfill (2021 only, as the trench rows).
     * Contributors are keyed −box id (never a trench row id).
     *
     * @param list<array<string, mixed>> $boxes
     * @param array<string, array{qty:float, rules:list<string>, formulas:list<string>, contributors:array<int, float>}> $acc
     * @return array<string, array{qty:float, rules:list<string>, formulas:list<string>, contributors:array<int, float>}>
     */
    public static function accumulateBoxes(array $boxes, int $priceYear, array $acc = []): array
    {
        foreach ($boxes as $n => $b) {
            $bid = -1 * (int)($b['id'] ?? ($n + 1));
            $layer = (string)($b['street_layer'] ?? '');
            $soil = (string)($b['soil_type'] ?? '');
            $e = self::boxDepth((string)($b['box_type'] ?? ''));
            $g = (float)($b['width_m'] ?? 0);
            $i = (float)($b['length_m'] ?? 0);
            $k = (float)($b['paved_width'] ?? 0);
            $m = (float)($b['paved_length'] ?? 0);
            if ($e <= 0 || $g <= 0 || $i <= 0) {
                continue;
            }
            $tag = 'مربع لحام ' . ($n + 1);
            $push = static function (string $code, float $qty, string $rule, string $formula) use (&$acc, $bid): void {
                if ($qty <= 0) {
                    return;
                }
                if (!isset($acc[$code])) {
                    $acc[$code] = ['qty' => 0.0, 'rules' => [], 'formulas' => [], 'contributors' => []];
                }
                $acc[$code]['qty'] = round($acc[$code]['qty'] + $qty, 3);
                if (!in_array($rule, $acc[$code]['rules'], true)) {
                    $acc[$code]['rules'][] = $rule;
                }
                $acc[$code]['formulas'][] = $formula;
                $acc[$code]['contributors'][$bid] = round(($acc[$code]['contributors'][$bid] ?? 0.0) + $qty, 3);
            };
            $vol = round($e * $g * $i, 3);
            $area = round($g * $i, 2);
            // b21 (review LOW): the model's text compares (A / B) through arabicKey, so «عادية» or a stray space is the same
            $normal = self::sameArabic($soil, 'عاديه');
            $backfill = self::isBackfillSoil($soil);
            if (self::sameArabic($layer, 'إسفلتي رئيسي / فرعي') && $normal) {
                $push('301010304', $vol, 'R-05', "R-05 · {$tag}: حفر تكعيبي {$e} × {$g} × {$i} = {$vol} م3");
                $push('306010001', $area, 'R-06', "R-06 · {$tag}: إعادة سفلتة {$g} × {$i} = {$area} م2");
            } elseif (self::sameArabic($layer, 'إسفلتي مصان') && $normal && $k > 0 && $m > 0) {
                $push('301010304', $vol, 'R-05', "R-05 · {$tag}: حفر تكعيبي {$e} × {$g} × {$i} = {$vol} م3");
                $push('306010001', $area, 'R-06', "R-06 · {$tag}: إعادة سفلتة {$g} × {$i} = {$area} م2");
                $mill = round(max(0.0, $k * $m - $g * $i), 2);
                $push($priceYear === 2021 ? '306010004' : '306010005', $mill, 'R-07', "R-07 · {$tag}: كشط مصان ({$k} × {$m}) − ({$g} × {$i}) = {$mill} م2");
            } elseif (self::sameArabic($layer, 'ترابي') && $backfill) {
                $push('301010301', $vol, 'R-05', "R-05 · {$tag}: حفر تكعيبي {$e} × {$g} × {$i} = {$vol} م3");
            } elseif (self::sameArabic($layer, 'إسفلتي ممرات') && $backfill) {
                $push('301010302', $vol, 'R-05', "R-05 · {$tag}: حفر تكعيبي {$e} × {$g} × {$i} = {$vol} م3");
                if ($priceYear === 2021) {
                    $push('306020008', $area, 'R-06', "R-06 · {$tag}: إعادة إسفلت ممرات {$g} × {$i} = {$area} م2");
                }
            }
        }
        return $acc;
    }

    /** b21: joint box types of the official 2021 model (C35:C37 «(HT)مربع» / «(LT)مربع», boxDepth). */
    public const BOX_TYPES = ['HT' => 'HT — جهد متوسط (عمق 0.80)', 'LT' => 'LT — جهد منخفض (عمق 0.65)'];

    /** b21: the fields of a joint box the frame edits (wo_trench_boxes, migration 074) => label. */
    public const BOX_FIELDS = [
        'street_layer' => 'نوع الشارع',
        'soil_type'    => 'نوع التربة',
        'box_type'     => 'النوع',
        'width_m'      => 'عرض المربع',
        'length_m'     => 'طول المربع',
        'paved_width'  => 'عرض الشارع المصان',
        'paved_length' => 'طول الشارع المصان',
        'source_ref'   => 'المصدر',
    ];

    /** b21: audit event of a joint box added / edited / archived from the excavation frame. */
    public const BOX_AUDIT_EVENT = 'data.trench_box_saved';

    /**
     * b21: one joint box as typed in the frame, checked and normalised (never a default box, never a guessed value):
     * the street layer / soil from the official lists (compared through arabicKey, stored as the list writes them), type
     * HT / LT, width and length > 0, paved width / length ≥ 0 (a «مصان» box needs both: AT35 / BG35 need K, M > 0), and
     * the source (source_ref) — REQUIRED (CLAUDE.md «لا تخمين في البيانات»). Throws InvalidArgumentException (Arabic).
     *
     * @param array<string, mixed> $data
     * @return array{street_layer:string, soil_type:string, box_type:string, width_m:float, length_m:float, paved_width:float, paved_length:float, source_ref:string, notes:?string}
     */
    public static function normalizeBox(array $data): array
    {
        $pick = static function (string $v, array $list, string $label): string {
            foreach ($list as $item) {
                if (self::sameArabic($v, (string)$item)) {
                    return (string)$item;
                }
            }
            throw new \InvalidArgumentException("{$label} «{$v}» مش من القايمة الرسمية");
        };
        $num = static function (string $f, bool $positive) use ($data): float {
            $label = self::BOX_FIELDS[$f];
            $raw = trim((string)($data[$f] ?? ''));
            if ($raw === '' && !$positive) {
                return 0.0;
            }
            $v = Helpers::parseUserNumber($raw, $label);
            $v = $v === null ? null : round($v, 2); // b21 L-4: checked as it is stored (DECIMAL(8,2)): 0.004 is 0
            if ($v === null || ($positive && $v <= 0)) {
                throw new \InvalidArgumentException("{$label} لازم يكون رقم أكبر من صفر");
            }
            if ($v > 999999.99) { // b21 L-5: the column's limit, said clearly instead of a database error
                throw new \InvalidArgumentException("{$label} لازم يكون 999,999.99 أو أقل");
            }
            return $v;
        };
        $source = trim((string)($data['source_ref'] ?? ''));
        if ($source === '') {
            throw new \InvalidArgumentException('مربع اللحام محتاج مصدر (الملف + الصفحة أو الصف) — مفيش مربع من غير مصدر');
        }
        $type = strtoupper(trim((string)($data['box_type'] ?? '')));
        if (!isset(self::BOX_TYPES[$type])) {
            throw new \InvalidArgumentException('نوع مربع اللحام لازم يكون HT أو LT');
        }
        $box = [
            'street_layer' => $pick(trim((string)($data['street_layer'] ?? '')), self::STREET_LAYERS, 'نوع الشارع'),
            'soil_type'    => $pick(trim((string)($data['soil_type'] ?? '')), self::SOIL_TYPES, 'نوع التربة'),
            'box_type'     => $type,
            'width_m'      => $num('width_m', true),
            'length_m'     => $num('length_m', true),
            'paved_width'  => $num('paved_width', false),
            'paved_length' => $num('paved_length', false),
            'source_ref'   => Helpers::strSub($source, 0, 500),
            'notes'        => trim((string)($data['notes'] ?? '')) !== '' ? Helpers::strSub(trim((string)$data['notes']), 0, 300) : null,
        ];
        if (self::sameArabic($box['street_layer'], 'إسفلتي مصان') && ($box['paved_width'] <= 0 || $box['paved_length'] <= 0)) {
            throw new \InvalidArgumentException('مربع على شارع مصان محتاج عرض وطول الشارع المصان (من المصدر)');
        }
        return $box;
    }

    /** b21: a new joint box on the order (normalizeBox first); returns its id. */
    public function addTrenchBox(int $workOrderId, array $data): int
    {
        $b = self::normalizeBox($data);
        $this->pdo->prepare('INSERT INTO wo_trench_boxes (work_order_id, street_layer, soil_type, box_type, width_m, length_m, paved_width, paved_length, source_ref, notes)
            VALUES (:wo, :layer, :soil, :type, :w, :l, :pw, :pl, :ref, :notes)')
            ->execute([':wo' => $workOrderId, ':layer' => $b['street_layer'], ':soil' => $b['soil_type'], ':type' => $b['box_type'], ':w' => $b['width_m'],
                ':l' => $b['length_m'], ':pw' => $b['paved_width'], ':pl' => $b['paved_length'], ':ref' => $b['source_ref'], ':notes' => $b['notes']]);
        return (int)$this->pdo->lastInsertId();
    }

    /**
     * b21: edits one joint box of the order (normalizeBox; the notes are kept unless posted). Returns the fields that
     * changed, before / after ([] = nothing changed); InvalidArgumentException when the box is not on the order.
     *
     * @return array{before: array<string, mixed>, after: array<string, mixed>}
     */
    public function updateTrenchBox(int $workOrderId, int $boxId, array $data): array
    {
        $cur = null;
        foreach ($this->listTrenchBoxes($workOrderId) as $bx) {
            if ((int)$bx['id'] === $boxId) {
                $cur = $bx;
            }
        }
        if ($cur === null) {
            throw new \InvalidArgumentException('مربع اللحام مش موجود على الأمر ده (ممكن يكون اتأرشف)');
        }
        $b = self::normalizeBox($data + ['notes' => (string)($cur['notes'] ?? '')]);
        $before = [];
        $after = [];
        foreach ($b as $f => $v) {
            $old = $cur[$f] ?? null;
            $same = is_float($v) ? abs((float)$old - $v) < 0.005 : (string)($old ?? '') === (string)($v ?? '');
            if (!$same) {
                $before[$f] = $old;
                $after[$f] = $v;
            }
        }
        if ($after !== []) {
            $this->pdo->prepare('UPDATE wo_trench_boxes SET street_layer = :layer, soil_type = :soil, box_type = :type, width_m = :w, length_m = :l,
                    paved_width = :pw, paved_length = :pl, source_ref = :ref, notes = :notes WHERE id = :id AND work_order_id = :wo')
                ->execute([':layer' => $b['street_layer'], ':soil' => $b['soil_type'], ':type' => $b['box_type'], ':w' => $b['width_m'], ':l' => $b['length_m'],
                    ':pw' => $b['paved_width'], ':pl' => $b['paved_length'], ':ref' => $b['source_ref'], ':notes' => $b['notes'], ':id' => $boxId, ':wo' => $workOrderId]);
        }
        return ['before' => $before, 'after' => $after];
    }

    /**
     * b21: a joint box removed from the order = ARCHIVED (RowArchive → wo_trench_boxes_archive, migration 076), never a
     * raw delete; no archive table → nothing removed. Returns the archived box, null when it is not on the order.
     *
     * @return array<string, mixed>|null
     */
    public function archiveTrenchBox(int $workOrderId, int $boxId, string $reason, ?int $userId = null, ?string $migration = null): ?array
    {
        $archiver = new RowArchive($this->pdo);
        $archiver->requireReady('wo_trench_boxes');
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $row = $archiver->archive('wo_trench_boxes', $boxId, $workOrderId, $reason, $userId, $migration);
            if ($row !== null) {
                $del = $this->pdo->prepare('DELETE FROM wo_trench_boxes WHERE id = :id AND work_order_id = :wo');
                $del->execute([':id' => $boxId, ':wo' => $workOrderId]);
                if ($del->rowCount() !== 1) {
                    throw new \RuntimeException("مربع اللحام #{$boxId} ما اتشالش بعد أرشفته: العملية اترجعت.");
                }
            }
            if ($ownTx) {
                $this->pdo->commit();
            }
            return $row;
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * b21 (display only, nothing written): per joint box its model cells — depth E, paved total K × M («الإجمالي للشارع
     * المصان») — and, for every item a box adds to, the order's quantity split into «from the trench rows» + «from the
     * boxes» = the total calculateAndSyncBoq writes (the rows as it reads them: dedupeAutoRows, the order's price year).
     * So the print shows 21,773.35 as 21,752.10 (rows) + 21.25 (box).
     *
     * @param list<array<string, mixed>> $trenchRows
     * @param list<array<string, mixed>> $boxes
     * @return array{boxes: list<array<string, mixed>>, items: array<string, array{rows:float, boxes:float, total:float}>}
     */
    public static function boxBreakdown(array $trenchRows, array $boxes, int $priceYear): array
    {
        $out = [];
        foreach (array_values($boxes) as $b) {
            $out[] = $b + [
                'depth'       => self::boxDepth((string)($b['box_type'] ?? '')),
                'paved_total' => round((float)($b['paved_width'] ?? 0) * (float)($b['paved_length'] ?? 0), 2),
            ];
        }
        $rowsAcc = self::accumulate(self::dedupeAutoRows($trenchRows)['rows'], $priceYear);
        $boxAcc = self::accumulateBoxes($boxes, $priceYear);
        $items = [];
        foreach ($boxAcc as $code => $info) {
            $r = round((float)($rowsAcc[$code]['qty'] ?? 0.0), 3);
            $items[(string)$code] = ['rows' => $r, 'boxes' => round((float)$info['qty'], 3), 'total' => round($r + (float)$info['qty'], 3)];
        }
        ksort($items);
        return ['boxes' => $out, 'items' => $items];
    }

    /**
     * The order's trench rows that count in the quantities: every row except those excluded from the calculation
     * (calc_excluded = 1, migration 015 — e.g. an imported segment of a duplicate group until the user includes it).
     * Keys = position in the full trench table (calcRows), so «صف N» in the formulas still matches the table.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listCalcTrenchRows(int $workOrderId): array
    {
        return self::calcRows($this->listTrenchRows($workOrderId));
    }

    /**
     * Source columns of a trench row (migration 015): where the row came from, its tier, whether it is counted, and the
     * segment endpoints as the source file names them (from_ref / to_ref, RN-038: kept verbatim for the network of ends).
     */
    public const SOURCE_COLUMNS = ['source_ref', 'confidence_tier', 'ext_key', 'mv_size', 'lv_size', 'calc_excluded', 'from_ref', 'to_ref', 'from_kind', 'to_kind'];

    /** Allowed endpoint types (from_kind / to_kind, RN-041 §4); NULL = nothing known. */
    public const END_KINDS = ['cabinet', 'substation', 'rmu', 'joint', 'subscriber_connected', 'subscriber_unconnected', 'source', 'unknown'];

    /** Source columns stored verbatim (an empty text stays '', only a missing value is NULL). */
    private const VERBATIM_COLUMNS = ['from_ref', 'to_ref'];

    /**
     * RN-059 §1: trench rows created before the first git commit (4eb3f22, 2026-12-06 09:05:41 +03:00, the DB stores
     * local time) were written by code older than git (an OCR surface map since replaced: CP → «صبات», T → «بلاط /
     * عاديه»). An order with such a row is NOT recalculated by scripts/recalc_all.php (numbers kept as they are) and is
     * flagged V-46 «يحتاج إعادة استخراج من المخطط» until its rows are re-extracted from the drawing.
     */
    public const PRE_GIT_TRENCH_ROWS_BEFORE = '2026-12-06 09:05:41';

    /**
     * RN-059 §1 carve-out: «باقي الأوامر (172، و74، و173 ومعاهم السبب المثبت): تكمل الدفعة 1» — the specific text wins
     * over the general date rule. These wo_numbers are never excluded by PRE_GIT_TRENCH_ROWS_BEFORE: recalc_all
     * recalculates them (gates still apply; 173 carries its proven reason) and V-46 is not raised on them.
     * 252065378 = order #74, 252107706 = order #173. Every other pre-git order stays excluded (RN-059 §2, RN-060 §2).
     */
    public const PRE_GIT_CUTOFF_CARVE_OUT = ['252065378', '252107706'];

    /** True when the order (by wo_number) is carved out of the RN-059 §1 pre-git exclusion. */
    public static function isPreGitCarveOut(?string $woNumber): bool
    {
        return in_array(trim((string)$woNumber), self::PRE_GIT_CUTOFF_CARVE_OUT, true);
    }

    /**
     * The trench rows created before PRE_GIT_TRENCH_ROWS_BEFORE (RN-059 §1) — pure; a row without created_at never counts.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function preGitRows(array $rows): array
    {
        return array_values(array_filter($rows, static function (array $r): bool {
            $c = trim((string)($r['created_at'] ?? ''));
            return $c !== '' && strcmp($c, self::PRE_GIT_TRENCH_ROWS_BEFORE) < 0;
        }));
    }

    /** True when the row is excluded from every quantity (calc_excluded = 1, migration 015). */
    public static function isCalcExcluded(array $row): bool
    {
        return (int)($row['calc_excluded'] ?? 0) === 1;
    }

    /**
     * Rows that count in the quantities (calc_excluded rows dropped), keeping the original keys (positions).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function calcRows(array $rows): array
    {
        return array_filter($rows, static fn(array $r): bool => !self::isCalcExcluded($r));
    }

    /**
     * Totals of the excavation form rows (formRows()): summed length and the number of segments behind them. Display
     * only (review of batch 2: no calculation in the frame templates).
     *
     * @param array<int, array<string, mixed>> $groups formRows() output
     * @return array{length_m:float, segments:int, rows:int}
     */
    public static function formTotals(array $groups): array
    {
        return ['length_m' => (float)array_sum(array_column($groups, 'length_m')), 'segments' => (int)array_sum(array_column($groups, 'segments')), 'rows' => count($groups)];
    }

    /**
     * The segments left out of the quantities (isCalcExcluded) and why, for the frame's «N مقطع مش داخلين في الحساب»
     * button (owner 2026-12-09 «ليه بقي؟»): their ids, total length, and the count per reason
     * (HorusReviewImporter::excludedReason; a duplicate copy is named «نسخة مكررة من مقطع محسوب»). Display only.
     *
     * @param array<int, array<string, mixed>> $rowsById trench rows keyed by id
     * @return array{ids:list<int>, length_m:float, reasons:array<string, int>}
     */
    public static function excludedSummary(array $rowsById): array
    {
        $ids = [];
        $len = 0.0;
        $why = [];
        foreach ($rowsById as $id => $r) {
            if (!self::isCalcExcluded($r)) {
                continue;
            }
            $ids[] = (int)$id;
            $len += (float)($r['length_m'] ?? 0);
            $reason = HorusReviewImporter::excludedReason($r);
            $reason = str_starts_with($reason, 'مقطع مكرر') ? 'نسخة مكررة من مقطع محسوب' : $reason;
            $why[$reason] = ($why[$reason] ?? 0) + 1;
        }
        return ['ids' => $ids, 'length_m' => $len, 'reasons' => $why];
    }

    /** The micro-trench lines of the excavation form (RN-061 §3): BOQ code => the form's two labels. */
    public const MICRO_TRENCH_ITEMS = [
        '301020001' => ['label' => 'حفريات دقيقة جهد منخفض', 'col' => 'بنود الحفر للحفريات الدقيقة'],
        '301020002' => ['label' => 'حفريات دقيقة جهد متوسط', 'col' => 'طول الحفرية الدقيقة (HT)'],
    ];

    /**
     * Micro-trench lengths of the excavation form, read from the order's BOQ (they are entered once, in «إضافات يدوية»
     * extra_301020001 / extra_301020002 → بيان الأعمال). Display only — the screen frame and the printout read the same
     * figure (review of batch 2: the printout showed «—» always). A code with no BOQ line has length null.
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @return array<string, array{label:string, col:string, len:?float}>
     */
    public static function microTrenchLengths(array $boqItems): array
    {
        $out = [];
        foreach (self::MICRO_TRENCH_ITEMS as $code => $m) {
            $out[$code] = $m + ['len' => null];
        }
        foreach ($boqItems as $bi) {
            $code = trim((string)($bi['item_code'] ?? ''));
            if (isset($out[$code])) {
                $out[$code]['len'] = (float)($out[$code]['len'] ?? 0.0) + (float)($bi['quantity'] ?? 0);
            }
        }
        return $out;
    }

    /**
     * Rows of the on-screen excavation form «نموذج أعمال الحفريات» (owner 2026-12-07): one per (طبقة الشارع، نوع التربة،
     * عدد كابلات المنخفض، عدد كابلات المتوسط) with the summed length. Display only: nothing is written and no BOQ figure
     * comes from it; excluded rows are left out.
     *
     * Tile cells: a «ترابي» surface has no tile width / type, and 306020003 is shown on «بلاط» rows only. Whatever else
     * the form prints (tile width / type, curb, paver, protected width) is part of the grouping key, so two rows that
     * differ there stay apart instead of one value standing for both.
     *
     * Order: single-voltage rows by cable count (LV before MV at the same count), then mixed rows by LV then MV count.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return list<array{street_layer:string, soil_type:string, lv:int, mv:int, length_m:float, tile_width:?float,
     *                    tile_type:string, curb_qty:string, curbs:?bool, use_paver:bool, protected_width:float, segments:int, ids:list<int>}>
     */
    public static function formRows(array $rows, bool $effective = false): array
    {
        $groups = [];
        foreach (self::calcRows($rows) as $r) {
            $layer = (string)($r['street_layer'] ?? '');
            $earth = $layer === 'ترابي';
            $tileType = trim((string)($r['tile_type'] ?? ''));
            $tileWidth = (float)($r['tile_width'] ?? 0);
            if ($effective) { // the editable screen: exactly what the quantities compute, nothing hidden
                $tileType = self::tileComputes($r) ? $tileType : '';
                $earth = false;
            } elseif ($earth || ($tileType === '306020003' && $layer !== 'بلاط')) {
                $tileType = '';
            }
            $cells = [
                'street_layer'    => $layer,
                'soil_type'       => (string)($r['soil_type'] ?? ''),
                'lv'              => max(0, (int)($r['lv_cables'] ?? 0)),
                'mv'              => max(0, (int)($r['mv_cables'] ?? 0)),
                'tile_width'      => $earth || $tileWidth <= 0 ? null : $tileWidth,
                'tile_type'       => $tileType,
                'curb_qty'        => (string)($r['curb_qty'] ?? ''),
                // migration 045 curbs flag (null = no column): the editable screen keeps flagged and unflagged rows apart
                // (one grouped row edits all its segments); the printout shows it on tile rows only
                'curbs'           => !array_key_exists('curbs', $r) || $r['curbs'] === null || (!$effective && $tileType === '')
                    ? null : (int)$r['curbs'] === 1,
                'use_paver'       => !empty($r['use_paver']),
                'protected_width' => (float)($r['protected_width'] ?? 0),
                // M-C: a segment whose street class has no source is its own row, shown «معلّق» (never as main / sub)
                'class_pending'   => self::streetClassPending($r),
            ];
            $key = (string)json_encode(array_values($cells), JSON_UNESCAPED_UNICODE);
            $groups[$key] ??= $cells + ['length_m' => 0.0, 'segments' => 0, 'ids' => []];
            $groups[$key]['ids'][] = (int)($r['id'] ?? 0);
            $groups[$key]['length_m'] = round($groups[$key]['length_m'] + (float)($r['length_m'] ?? 0), 3);
            $groups[$key]['segments']++;
        }

        $layers = array_flip(self::STREET_LAYERS);
        $soils = array_flip(self::SOIL_TYPES);
        $rank = static function (array $g) use ($layers, $soils): array {
            $lv = $g['lv'];
            $mv = $g['mv'];
            $cables = match (true) {
                $lv > 0 && $mv > 0 => [1, $lv, $mv],
                $lv > 0 || $mv > 0 => [0, max($lv, $mv), $lv > 0 ? 0 : 1],
                default            => [2, 0, 0],
            };
            return [...$cables, $layers[$g['street_layer']] ?? 99, $soils[$g['soil_type']] ?? 99];
        };
        $out = array_values($groups);
        usort($out, static fn(array $a, array $b): int => $rank($a) <=> $rank($b));
        return $out;
    }

    /** A row's tile type produces a tile quantity: a type, and a width or a «بلاط» surface (see accumulate()). */
    public static function tileComputes(array $row): bool
    {
        return trim((string)($row['tile_type'] ?? '')) !== ''
            && ((float)($row['tile_width'] ?? 0) > 0 || (string)($row['street_layer'] ?? '') === 'بلاط');
    }

    /** R-11 item codes: the tile reinstatement types (TILE_TYPES) and the curbs 306020012 (ق-ط). */
    public static function r11Codes(): array
    {
        return array_merge(array_values(array_filter(array_map('strval', array_keys(self::TILE_TYPES)), static fn(string $c): bool => $c !== '')), ['306020012']);
    }

    /**
     * ق-ط (docs/owner_questions_from_refs_2026-12-09.md, execution step 5): the order's R-11 lines (tile reinstatement /
     * curbs) that this engine generated (source_ref TRENCH_ROWS_SOURCE_REF) and that the current R-11 rule no longer
     * produces from the order's trench rows (accumulate(): tile layer + soil «باستخدام نواتج الحفريه» — T21 / T26 J9 / BO9 /
     * BQ9). Read-only. A line a person changed by hand or decided (manualEditedRowIds / isHumanDecidedBoqRow) is never
     * listed (V-47 «اليدوي يحكم»). An R-11 line the engine still produces with another quantity is in `differs` (left to
     * the order's recalculation / re-extraction, RN-059 §1) — only the R-11 family is looked at, never the order's other
     * lines, so a pre-git order (RN-059 §1) keeps every other number as it is.
     *
     * @return array{stale:list<array<string, mixed>>, differs:list<array{row:array<string, mixed>, engine_qty:float}>}
     */
    public function r11StaleLines(int $workOrderId): array
    {
        $out = ['stale' => [], 'differs' => []];
        $orderStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
        $orderStmt->execute([':id' => $workOrderId]);
        $order = $orderStmt->fetch();
        if (!is_array($order)) {
            return $out;
        }
        $priceYear = CatalogRepository::detectPriceYear($order);
        $rows = $this->listTrenchRows($workOrderId);
        $acc = $rows === [] ? [] : self::accumulate(self::dedupeAutoRows($rows)['rows'], $priceYear);
        $pricing = new PricingService($this->catalogRepo);
        $engineQty = []; // target code => quantity the engine produces now
        $targets = [];
        foreach (self::r11Codes() as $code) {
            $t = (string)$pricing->resolveItemForOrder($code, $order, "بند عقد موحد {$code}", 'M')['target_code'];
            $targets[$t] = true;
            if (isset($acc[$code])) {
                $engineQty[$t] = round(($engineQty[$t] ?? 0.0) + (float)$acc[$code]['qty'], 3);
            }
        }
        $manualIds = array_flip($this->boqRepo->manualEditedRowIds($workOrderId));
        $st = $this->pdo->prepare("SELECT * FROM wo_boq_items WHERE work_order_id = :wo AND source = 'rules' AND source_ref LIKE :pfx ORDER BY id");
        $st->execute([':wo' => $workOrderId, ':pfx' => self::TRENCH_ROWS_SOURCE_REF . '%']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $line) {
            $code = (string)$line['item_code'];
            if (!isset($targets[$code]) || isset($manualIds[(int)$line['id']]) || self::isHumanDecidedBoqRow($line)) {
                continue;
            }
            if (!isset($engineQty[$code])) {
                $out['stale'][] = $line;
            } elseif (abs($engineQty[$code] - round((float)$line['quantity'], 3)) > 0.0005) {
                $out['differs'][] = ['row' => $line, 'engine_qty' => $engineQty[$code]];
            }
        }
        return $out;
    }

    /**
     * ق-ط: a tile row whose tile type computes (tileComputes) but whose soil is not «باستخدام نواتج الحفريه» — R-11 bills
     * neither its tile reinstatement nor its curbs (official models T21 / T26 J9 / BO9 / BQ9, see accumulate()). Pure; the
     * visible note of RulesEngine (T-06) lists these rows.
     *
     * @param array<string, mixed> $row
     */
    public static function tileSkippedBySoil(array $row): bool
    {
        return trim((string)($row['tile_type'] ?? '')) !== '' && self::isTileLayer((string)($row['street_layer'] ?? ''))
            && !self::isBackfillSoil((string)($row['soil_type'] ?? '')) && !self::isCalcExcluded($row);
    }

    /**
     * ق-ط: the text the official model compares (T21 / T26 J9 / BQ9: A9 = "بلاط", B9 = "باستخدام نواتج الحفريه") —
     * trimmed, inner spaces collapsed, ة read as ه, so «نواتج الحفرية» or a stray space is the same soil.
     */
    private static function arabicKey(string $v): string
    {
        return str_replace('ة', 'ه', (string)preg_replace('/\s+/u', ' ', trim($v)));
    }

    /**
     * b21: the reference citation of a generated BOQ row — « [المرجع: …]» (written by migrations 073 / 074: the signed
     * statement's S/N and the source rows), the first one in the notes, with its leading space; null when there is none.
     */
    public static function referenceMarker(string $notes): ?string
    {
        return preg_match('/\[المرجع: [^\[\]]*\]/u', $notes, $m) === 1 ? ' ' . $m[0] : null;
    }

    /**
     * b21: the engine's notes with the reference citation appended (notes are VARCHAR(500): the calculation text is
     * shortened, never the citation — the same cut as 073 / 074 made). No citation, or one already there = unchanged.
     */
    public static function withReferenceMarker(string $notes, ?string $marker): string
    {
        if ($marker === null || $marker === '' || str_contains($notes, trim($marker))) {
            return $notes;
        }
        return mb_substr($notes, 0, max(0, 500 - mb_strlen($marker))) . $marker;
    }

    /**
     * b21 review M-1: what a regenerated row says about the citation of the row it replaces — the citation itself when the
     * quantity (3 dp) and both unit prices (2 dp) are the cited ones (the carryReview condition), else « (الكمية اتغيرت بعد
     * المرجع: كانت X)» (or the rate) and no citation: a line never claims a source that contradicts its quantity.
     *
     * @param array{marker:string, quantity:float, contractor:mixed, consultant:mixed}|null $ref
     */
    public static function referenceNote(?array $ref, float $qty, ?float $contractor, ?float $consultant): ?string
    {
        if ($ref === null) {
            return null;
        }
        $p = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
        $n = static fn(float $v): string => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
        if (abs($ref['quantity'] - round($qty, 3)) >= 0.0005) {
            return ' (الكمية اتغيرت بعد المرجع: كانت ' . $n($ref['quantity']) . ')';
        }
        if ($p($ref['contractor']) !== $p($contractor) || $p($ref['consultant']) !== $p($consultant)) {
            return ' (السعر اتغير بعد المرجع: كان ' . $n((float)$ref['contractor']) . ' / ' . $n((float)$ref['consultant']) . ')';
        }
        return $ref['marker'];
    }

    /**
     * b21 (review LOW of b173 + L-1): two Arabic labels are the same after arabicKey (ة = ه, spaces) with the tashkeel
     * removed — «عادية» = «عاديّه» = «عاديه». Only here (arabicKey's own callers keep their behaviour).
     */
    public static function sameArabic(string $a, string $b): bool
    {
        $strip = static fn(string $v): string => (string)preg_replace('/[\x{064B}-\x{0652}\x{0670}\x{0640}]/u', '', $v);
        return self::arabicKey($strip($a)) === self::arabicKey($strip($b));
    }

    /** ق-ط: the row's layer is tile (A9 = "بلاط"). */
    public static function isTileLayer(string $layer): bool
    {
        return self::arabicKey($layer) === 'بلاط';
    }

    /** ق-ط: the row's soil is «باستخدام نواتج الحفريه» (B9). */
    public static function isBackfillSoil(string $soil): bool
    {
        return self::arabicKey($soil) === 'باستخدام نواتج الحفريه';
    }

    /** @return array<int, array<string, true>> row id => the fields a user corrected on the frame (audit trail) */
    public function userEditedFields(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare('SELECT after_json FROM audit_events WHERE work_order_id = :wo AND event_type = :ev');
        $stmt->execute([':wo' => $workOrderId, ':ev' => self::EDIT_AUDIT_EVENT]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
            foreach ((array)(json_decode((string)$json, true)['rows'] ?? []) as $id => $cells) {
                foreach (array_keys((array)$cells) as $field) {
                    $out[(int)$id][(string)$field] = true;
                }
            }
        }
        return $out;
    }

    /** Batch 35 review: the one plain line on a segment whose paver mark came along with a layer change (paverLayerCheckIds). */
    public const PAVER_LAYER_NOTE = 'الفرادة متعلّمة "نعم" على المقطع ده — اتأكد إنها اتعملت فعلاً';

    /**
     * Batch 35 review: paver bills on any asphalt (L-41), so a «فرادة = نعم» set while the segment was «مصان» stays when the
     * layer becomes «رئيسي / فرعي» — kept, never hidden, but flagged for the employee to confirm (PAVER_LAYER_NOTE).
     * Display only: nothing is changed or blocked. Reads the frame's edit trail (EDIT_AUDIT_EVENT, in order).
     *
     * @return array<int, true> row id => flagged
     */
    public function paverLayerChecks(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare('SELECT before_json, after_json FROM audit_events WHERE work_order_id = :wo AND event_type = :ev ORDER BY id');
        $stmt->execute([':wo' => $workOrderId, ':ev' => self::EDIT_AUDIT_EVENT]);
        $events = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $e) {
            $events[] = ['before' => (array)(json_decode((string)$e['before_json'], true)['rows'] ?? []),
                'after' => (array)(json_decode((string)$e['after_json'], true)['rows'] ?? [])];
        }
        return self::paverLayerCheckIds($events, $this->listTrenchRows($workOrderId));
    }

    /**
     * Pure part of paverLayerChecks. A row is flagged when an edit moved its layer «إسفلتي مصان» → «إسفلتي رئيسي / فرعي»
     * without setting use_paver in that same edit; a later edit that sets use_paver clears it; and it stays flagged only
     * while the row is still «رئيسي / فرعي» with use_paver = 1.
     *
     * @param list<array{before: array<int|string, array<string, mixed>>, after: array<int|string, array<string, mixed>>}> $events oldest first
     * @param array<int, array<string, mixed>> $rows the current rows
     * @return array<int, true>
     */
    public static function paverLayerCheckIds(array $events, array $rows): array
    {
        $flag = [];
        foreach ($events as $ev) {
            foreach ((array)($ev['after'] ?? []) as $id => $cells) {
                $cells = (array)$cells;
                if (array_key_exists('use_paver', $cells)) {
                    unset($flag[(int)$id]);
                    continue;
                }
                $was = (array)($ev['before'][$id] ?? []);
                if ((string)($cells['street_layer'] ?? '') === 'إسفلتي رئيسي / فرعي' && (string)($was['street_layer'] ?? '') === 'إسفلتي مصان') {
                    $flag[(int)$id] = true;
                }
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $id = (int)($r['id'] ?? 0);
            if (isset($flag[$id]) && (string)($r['street_layer'] ?? '') === 'إسفلتي رئيسي / فرعي' && !empty($r['use_paver'])) {
                $out[$id] = true;
            }
        }
        return $out;
    }

    /** Whether wo_trench_rows has the source columns (migration 015); cached per engine. */
    public function hasSourceColumns(): bool
    {
        if ($this->sourceColumnsReady === null) {
            $cols = array_column($this->pdo->query('SHOW COLUMNS FROM wo_trench_rows')->fetchAll(PDO::FETCH_ASSOC), 'Field');
            $this->sourceColumnsReady = array_diff(self::SOURCE_COLUMNS, $cols) === [];
        }
        return $this->sourceColumnsReady;
    }

    private ?bool $sourceColumnsReady = null;

    /** Whether wo_trench_rows has the curbs flag (migration 045); cached per engine. */
    public function hasCurbsColumn(): bool
    {
        if ($this->curbsColumnReady === null) {
            $this->curbsColumnReady = (bool)$this->pdo->query("SHOW COLUMNS FROM wo_trench_rows LIKE 'curbs'")->fetch();
        }
        return $this->curbsColumnReady;
    }

    private ?bool $curbsColumnReady = null;

    /** Whether wo_trench_rows has the paver provenance columns (migration 090); cached per engine. */
    public function hasPaverSourceColumns(): bool
    {
        if ($this->paverSourceReady === null) {
            $this->paverSourceReady = (bool)$this->pdo->query("SHOW COLUMNS FROM wo_trench_rows LIKE 'paver_confirmed_at'")->fetch();
        }
        return $this->paverSourceReady;
    }

    private ?bool $paverSourceReady = null;

    /**
     * The paver provenance values as stored (migration 090), from code only — never from a posted form: source ∈
     * PAVER_SOURCES or null, by = user id or null, at = 'Y-m-d H:i:s' or null. [] when the columns are not there yet.
     *
     * @param array{source?: ?string, by?: ?int, at?: ?string} $paver
     * @return array<string, mixed>
     */
    private function paverValues(array $paver): array
    {
        if (!array_key_exists('source', $paver) || !$this->hasPaverSourceColumns()) {
            return [];
        }
        $src = $paver['source'] === null ? null : (string)$paver['source'];
        if ($src !== null && !in_array($src, self::PAVER_SOURCES, true)) {
            throw new \InvalidArgumentException("مصدر فرادة مش معروف: {$src}");
        }
        return ['paver_source' => $src, 'paver_confirmed_by' => isset($paver['by']) ? (int)$paver['by'] : null,
            'paver_confirmed_at' => isset($paver['at']) ? (string)$paver['at'] : null];
    }

    /**
     * A curbs flag as a source gives it (owner projects, mq-cert-verify engine/rules.py:189 — `curbs in (True, "نعم")`):
     * true / 1 / «1» / «نعم» / «yes» / «on» = 1, anything else (absent, false, «لا», '') = 0.
     */
    public static function curbsFlag(mixed $v): int
    {
        if (is_bool($v)) {
            return $v ? 1 : 0;
        }
        return in_array(strtolower(trim((string)$v)), ['1', 'نعم', 'yes', 'on', 'true'], true) ? 1 : 0;
    }

    /**
     * R-11 bills curbs 306020012 on a tile row only when the row says so (golden exam 2026-12-09: the 23 approved 2021
     * certificates bill curbs only on rows whose curbs flag «K / N = نعم» is set — mq-cert-verify engine/rules.py:188-190).
     * A row read without the column (a database before migration 045) keeps the behaviour it had: curbs on every tile row;
     * migration 045 sets the flag on every existing tile row, so the open orders keep their curbs until a person or a
     * source says otherwise.
     *
     * @param array<string, mixed> $row
     */
    public static function curbsBilled(array $row): bool
    {
        return !array_key_exists('curbs', $row) || $row['curbs'] === null || (int)$row['curbs'] === 1;
    }

    /**
     * Source fields of an imported row, given separately from the typed data (never taken from a posted form).
     *
     * @param array<string, mixed> $source
     * @return array<string, mixed> column => value, only the SOURCE_COLUMNS
     */
    private function sourceValues(array $source): array
    {
        if (array_intersect_key($source, array_flip(self::SOURCE_COLUMNS)) === []) {
            return [];
        }
        if (!$this->hasSourceColumns()) {
            throw new \RuntimeException('أعمدة مصدر صف الحفر مش موجودة: طبّق migration 015 الأول.');
        }
        return self::normalizeSourceValues($source);
    }

    /**
     * The source values exactly as they are stored (pure, no database): only the SOURCE_COLUMNS, an endpoint type checked
     * against END_KINDS (lower-cased, '' → NULL; anything else refused), from_ref / to_ref verbatim cut at 64 chars,
     * calc_excluded 0 / 1, the other columns trimmed and cut at their column size ('' → NULL). An importer compares its
     * planned values with a stored row through this, so a long endpoint text never reads as a change (review 6530b48 L5).
     *
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    public static function normalizeSourceValues(array $source): array
    {
        $vals = array_intersect_key($source, array_flip(self::SOURCE_COLUMNS));
        foreach ($vals as $k => $v) {
            if ($k === 'from_kind' || $k === 'to_kind') {
                $kind = $v === null ? '' : strtolower(trim((string)$v));
                if ($kind !== '' && !in_array($kind, self::END_KINDS, true)) {
                    throw new \RuntimeException("نوع طرف المقطع «{$kind}» مش من الأنواع المسموحة (" . implode(' / ', self::END_KINDS) . ').');
                }
                $vals[$k] = $kind === '' ? null : $kind;
                continue;
            }
            if (in_array($k, self::VERBATIM_COLUMNS, true)) {
                $vals[$k] = is_scalar($v) ? Helpers::strSub((string)$v, 0, 64) : null;
                continue;
            }
            $vals[$k] = $k === 'calc_excluded' ? ((int)$v === 1 ? 1 : 0) : ($v === null || trim((string)$v) === '' ? null : Helpers::strSub(trim((string)$v), 0, match ($k) {
                'source_ref' => 190, 'confidence_tier' => 1, 'ext_key' => 64, default => 20,
            }));
        }
        return $vals;
    }

    /**
     * @param array<string, mixed> $data typed values (a posted form passes only this)
     * @param array<string, mixed> $source source fields of an imported row (SOURCE_COLUMNS, migration 015) — set by code only
     * @param array{source?: ?string, by?: ?int, at?: ?string} $paver where use_paver came from (migration 090, paverValues) — code only
     */
    public function addTrenchRow(int $workOrderId, array $data, array $source = [], array $paver = []): int
    {
        // Typed values: the one server-side number check (Helpers::parseUserNumber) — a bad value is refused with a
        // clear message (InvalidArgumentException) before anything is written, never cast to a wrong number.
        $lv  = (int)(Helpers::parseUserNumber($data['lv_cables'] ?? null, 'عدد كابلات الجهد المنخفض', false, true) ?? 0);
        $mv  = (int)(Helpers::parseUserNumber($data['mv_cables'] ?? null, 'عدد كابلات الجهد المتوسط', false, true) ?? 0);
        $len = Helpers::parseUserNumber($data['length_m'] ?? null, 'الطول (م)') ?? 0.0;
        $pw  = Helpers::parseUserNumber($data['protected_width'] ?? null, 'عرض الشارع المصان (م)') ?? 0.0;
        $tw  = Helpers::parseUserNumber($data['tile_width'] ?? null, 'عرض البلاط (م)') ?? 0.0;
        $src = $this->sourceValues($source);
        // migration 045: the curbs flag of the row (absent from the data = no curbs; R-11 bills them on flagged rows only)
        if ($this->hasCurbsColumn()) {
            $src['curbs'] = self::curbsFlag($data['curbs'] ?? null);
        }
        $src += $this->paverValues($paver); // migration 090
        $srcCols = $src === [] ? '' : ', ' . implode(', ', array_keys($src));
        $srcVals = $src === [] ? '' : ', :s_' . implode(', :s_', array_keys($src));
        $stmt = $this->pdo->prepare("
            INSERT INTO wo_trench_rows (
                work_order_id, street_layer, soil_type, lv_cables, mv_cables,
                length_m, protected_width, use_paver, tile_width, tile_type, notes{$srcCols}
            ) VALUES (
                :wo_id, :layer, :soil, :lv, :mv,
                :len, :pwidth, :paver, :twidth, :ttype, :notes{$srcVals}
            )
        ");
        $params = [
            ':wo_id'  => $workOrderId,
            ':layer'  => (string)($data['street_layer'] ?? 'إسفلتي رئيسي / فرعي'),
            ':soil'   => (string)($data['soil_type'] ?? 'عاديه'),
            ':lv'     => max(0, $lv),
            ':mv'     => max(0, $mv),
            ':len'    => max(0.0, round($len, 2)),
            ':pwidth' => max(0.0, round($pw, 2)),
            ':paver'  => !empty($data['use_paver']) ? 1 : 0,
            ':twidth' => max(0.0, round($tw, 2)),
            ':ttype'  => (string)($data['tile_type'] ?? ''),
            ':notes'  => trim((string)($data['notes'] ?? '')) ?: null,
        ];
        foreach ($src as $k => $v) {
            $params[':s_' . $k] = $v;
        }
        $stmt->execute($params);
        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Rewrites an imported row in place (same id) with new typed values and source fields — a new revision of the same
     * source segment (ext_key). Same number checks as addTrenchRow. Returns true when a column changed.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $source
     * @param array{source?: ?string, by?: ?int, at?: ?string} $paver migration 090: given = the provenance is set (null = cleared); absent = kept
     */
    public function updateTrenchRow(int $workOrderId, int $rowId, array $data, array $source = [], array $paver = []): bool
    {
        $lv  = (int)(Helpers::parseUserNumber($data['lv_cables'] ?? null, 'عدد كابلات الجهد المنخفض', false, true) ?? 0);
        $mv  = (int)(Helpers::parseUserNumber($data['mv_cables'] ?? null, 'عدد كابلات الجهد المتوسط', false, true) ?? 0);
        $len = Helpers::parseUserNumber($data['length_m'] ?? null, 'الطول (م)') ?? 0.0;
        $pw  = Helpers::parseUserNumber($data['protected_width'] ?? null, 'عرض الشارع المصان (م)') ?? 0.0;
        $tw  = Helpers::parseUserNumber($data['tile_width'] ?? null, 'عرض البلاط (م)') ?? 0.0;
        $set = 'street_layer = :layer, soil_type = :soil, lv_cables = :lv, mv_cables = :mv, length_m = :len, protected_width = :pwidth,
                use_paver = :paver, tile_width = :twidth, tile_type = :ttype, notes = :notes';
        $params = [
            ':layer'  => (string)($data['street_layer'] ?? 'إسفلتي رئيسي / فرعي'),
            ':soil'   => (string)($data['soil_type'] ?? 'عاديه'),
            ':lv'     => max(0, $lv),
            ':mv'     => max(0, $mv),
            ':len'    => max(0.0, round($len, 2)),
            ':pwidth' => max(0.0, round($pw, 2)),
            ':paver'  => !empty($data['use_paver']) ? 1 : 0,
            ':twidth' => max(0.0, round($tw, 2)),
            ':ttype'  => (string)($data['tile_type'] ?? ''),
            ':notes'  => trim((string)($data['notes'] ?? '')) ?: null,
            ':id'     => $rowId,
            ':wo'     => $workOrderId,
        ];
        foreach ($this->sourceValues($source) as $k => $v) {
            $set .= ", {$k} = :s_{$k}";
            $params[':s_' . $k] = $v;
        }
        // migration 045: the curbs flag changes only when the new data gives it (a re-import without it keeps the row's flag)
        if (array_key_exists('curbs', $data) && $this->hasCurbsColumn()) {
            $set .= ', curbs = :curbs';
            $params[':curbs'] = self::curbsFlag($data['curbs']);
        }
        foreach ($this->paverValues($paver) as $k => $v) {
            $set .= ", {$k} = :p_{$k}";
            $params[':p_' . $k] = $v;
        }
        $stmt = $this->pdo->prepare("UPDATE wo_trench_rows SET {$set} WHERE id = :id AND work_order_id = :wo");
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    /** Audit event of a manual edit on the screen frame; the source importer never overwrites a row listed in it. */
    public const EDIT_AUDIT_EVENT = 'data.trench_rows_edited';

    /** The columns the excavation frame can change (RN-061 §1), with their on-screen names. */
    public const EDITABLE_FIELDS = [
        'street_layer'    => 'طبقة الشارع',
        'soil_type'       => 'نوع التربة',
        'lv_cables'       => 'عدد كابلات المنخفض',
        'mv_cables'       => 'عدد كابلات المتوسط',
        'length_m'        => 'الطول (م)',
        'tile_width'      => 'عرض البلاط (م)',
        'tile_type'       => 'نوع البلاط',
        'curbs'           => 'بردورات', // migration 045: only on a database that has the column (editTrenchRows drops it otherwise)
        'use_paver'       => 'استخدام الفرادة',
        'protected_width' => 'عرض الشارع المصان (م)',
    ];

    /**
     * Applies the changed cells of the excavation frame to one row, or to every segment of a grouped row. Only the given
     * fields change, every other column keeps its stored value. A list value must be one of the official form's lists
     * (or the row's own stored value); a grouped row cannot set a length. Nothing is written unless every value is good.
     * The caller holds the transaction, locks the order, recalculates and logs the audit event.
     *
     * @param array<int, int> $rowIds
     * @param array<string, mixed> $changes field => typed value (EDITABLE_FIELDS)
     * @param int|null $userId who chose «فرادة = نعم» (paver_confirmed_by, migration 090)
     * @return array{before: array<int, array<string, string>>, after: array<int, array<string, string>>} changed cells only
     */
    public function editTrenchRows(int $workOrderId, array $rowIds, array $changes, ?int $userId = null): array
    {
        $changes = array_intersect_key($changes, self::EDITABLE_FIELDS);
        if (!$this->hasCurbsColumn()) {
            unset($changes['curbs']); // a database before migration 045 has no curbs flag to change
        }
        $rowIds = array_values(array_unique(array_map('intval', $rowIds)));
        $out = ['before' => [], 'after' => []];
        if ($changes === [] || $rowIds === []) {
            return $out;
        }
        if (count($rowIds) > 1 && array_key_exists('length_m', $changes)) {
            throw new \InvalidArgumentException('الطول بيتعدّل لكل مقطع لوحده، مش للصف المجمّع.');
        }
        foreach (['lv_cables', 'mv_cables'] as $f) {
            if (array_key_exists($f, $changes)) {
                $changes[$f] = (string)(int)(Helpers::parseUserNumber($changes[$f], self::EDITABLE_FIELDS[$f], false, true) ?? 0);
            }
        }
        foreach (['length_m', 'tile_width', 'protected_width'] as $f) {
            if (array_key_exists($f, $changes)) {
                $changes[$f] = number_format((float)(Helpers::parseUserNumber($changes[$f], self::EDITABLE_FIELDS[$f]) ?? 0), 2, '.', '');
            }
        }
        if (array_key_exists('length_m', $changes) && (float)$changes['length_m'] <= 0) {
            throw new \InvalidArgumentException('الطول (م) لازم يكون أكبر من صفر. لو المقطع مش موجود أرشِفه.');
        }

        $rows = [];
        foreach ($this->listTrenchRows($workOrderId) as $r) {
            $rows[(int)$r['id']] = $r;
        }
        $lists = ['street_layer' => self::STREET_LAYERS, 'soil_type' => self::SOIL_TYPES,
            'tile_type' => array_map('strval', array_keys(self::TILE_TYPES)), 'use_paver' => ['0', '1'], 'curbs' => ['0', '1']];
        $plan = [];
        $paverPlan = [];
        foreach ($rowIds as $id) {
            if (!isset($rows[$id])) {
                throw new \InvalidArgumentException("صف الحفرية #{$id} مش موجود على الأمر ده.");
            }
            $row = $rows[$id];
            $diff = [];
            foreach ($changes as $f => $v) {
                $v = (string)$v;
                $old = (string)($row[$f] ?? '');
                if (isset($lists[$f]) && $v !== $old && !in_array($v, $lists[$f], true)) {
                    throw new \InvalidArgumentException('قيمة مش من قائمة «' . self::EDITABLE_FIELDS[$f] . "»: {$v}");
                }
                $numeric = !in_array($f, ['street_layer', 'soil_type', 'tile_type'], true);
                if ($numeric ? abs((float)$old - (float)$v) > 0.0001 : $old !== $v) {
                    $diff[$f] = $v;
                }
            }
            // M-C: a street layer the user sets on a segment of unknown class IS the class choice — the pending mark goes
            if (array_key_exists('street_layer', $changes) && self::streetClassPending($row)) {
                $diff['street_layer'] = (string)$changes['street_layer']; // chosen, even when it equals the stored value
                $diff['notes'] = trim(str_replace(self::STREET_CLASS_PENDING, '', (string)$row['notes'])) . ' [نوع الشارع: اختيار المستخدم]';
            }
            // batch 35 (migration 090): «فرادة = نعم» chosen by the employee IS the paver's source — paver_source = 'user',
            // who and when, even when use_paver is already 1 (the reader's mark becomes his choice); «—» clears them.
            // The notes are never touched.
            if (array_key_exists('use_paver', $changes) && $this->hasPaverSourceColumns()) {
                $yes = (string)$changes['use_paver'] === '1';
                if ($yes || (string)($row['paver_source'] ?? '') !== '' || (string)$row['use_paver'] !== '0') {
                    $diff['use_paver'] = $yes ? '1' : '0';
                    $paverPlan[$id] = $yes ? ['source' => 'user', 'by' => $userId, 'at' => date('Y-m-d H:i:s')] : ['source' => null, 'by' => null, 'at' => null];
                }
            }
            // batch 34 (G5): a cable count typed on a row that asked «كام كابل …؟» IS the employee's answer (source = user)
            if ((array_key_exists('lv_cables', $changes) || array_key_exists('mv_cables', $changes)) && self::cableQuestionOpen($row)) {
                $answered = array_merge($row, $diff);
                if ((int)($answered['lv_cables'] ?? 0) + (int)($answered['mv_cables'] ?? 0) > 0) {
                    $diff['notes'] = self::cableAnsweredNote((string)($diff['notes'] ?? $row['notes'] ?? ''));
                }
            }
            // M-C: «مصان» is a class with its paved width — none from the drawing / the user = asked for, never a default
            $final = array_merge($row, $diff);
            if (isset($diff['street_layer']) && (string)$final['street_layer'] === 'إسفلتي مصان' && (float)($final['protected_width'] ?? 0) <= 0) {
                throw new \InvalidArgumentException('اختيار «إسفلتي مصان» محتاج عرض الشارع المصان (م) من الرسم أو الموقع — اكتبه في خانة «عرض الشارع المصان» واحفظ تاني. ما اتحفظش عرض افتراضي.');
            }
            // a stored type that computes nothing was shown as «بدون بلاط»: another cell must not switch it on
            if ($diff !== [] && !array_key_exists('tile_type', $changes) && trim((string)($row['tile_type'] ?? '')) !== ''
                && !self::tileComputes($row) && self::tileComputes(array_merge($row, $diff))) {
                $diff['tile_type'] = '';
            }
            if ($diff !== []) {
                $plan[$id] = $diff;
            }
        }
        foreach ($plan as $id => $diff) {
            $this->updateTrenchRow($workOrderId, $id, array_merge($rows[$id], $diff), [], $paverPlan[$id] ?? []);
            $out['before'][$id] = array_map('strval', array_intersect_key($rows[$id], $diff));
            $out['after'][$id] = $diff;
        }
        return $out;
    }

    /** Batch 34 (G5): the mark of a row whose cable count the employee gave as the answer to the row's question (source = user). */
    public const CABLE_ANSWER_MARK = '[عدد الكابلات: إجابة الموظف]';

    /** Batch 34 (G5): the row still asks its cable count (OcrService::unmarkedRowCables' question, no count yet). */
    public static function cableQuestionOpen(array $row): bool
    {
        $notes = (string)($row['notes'] ?? '');
        return (int)($row['lv_cables'] ?? 0) + (int)($row['mv_cables'] ?? 0) === 0
            && (str_contains($notes, OcrService::CABLE_QUESTION_MARK . OcrService::CABLE_QUESTION) || str_contains($notes, OcrService::CABLE_QUESTION_MARK . OcrService::CABLE_QUESTION_MV)
                || str_contains($notes, OcrService::CABLE_QUESTION_MARK . OcrService::CABLE_QUESTION_PULL));
    }

    /** Batch 34: a pull row (OcrService::PULL_LAYER — cable pulled in an existing duct): no excavation, never in a quantity. */
    public static function isPullRow(array $row): bool
    {
        return trim((string)($row['street_layer'] ?? '')) === OcrService::PULL_LAYER;
    }

    /** Batch 34 (G5): a row's note once its question is answered — the question out, CABLE_ANSWER_MARK in. */
    public static function cableAnsweredNote(string $notes): string
    {
        $q = '/\s*—\s*' . preg_quote(OcrService::CABLE_QUESTION_MARK, '/') . '(?:' . preg_quote(OcrService::CABLE_QUESTION, '/') . '|' . preg_quote(OcrService::CABLE_QUESTION_MV, '/')
            . '|' . preg_quote(OcrService::CABLE_QUESTION_PULL, '/') . ')/u';
        $notes = trim((string)preg_replace($q, '', $notes));
        return str_contains($notes, self::CABLE_ANSWER_MARK) ? $notes : trim($notes . ' ' . self::CABLE_ANSWER_MARK);
    }

    /**
     * Batch 34 (G5): where a row's cable count comes from — user (the employee answered the row's question), rule (the
     * extension table: OcrService::CABLE_RULE_NOTE), mark (the segment's own mark «3-300LT»), question (still asked), or ''.
     */
    public static function cableCountSource(array $row): string
    {
        $notes = (string)($row['notes'] ?? '');
        return match (true) {
            str_contains($notes, self::CABLE_ANSWER_MARK) => 'user',
            self::cableQuestionOpen($row) => 'question',
            str_contains($notes, OcrService::CABLE_RULE_NOTE) => 'rule',
            str_contains($notes, 'من علامة المقطع') => 'mark',
            default => '',
        };
    }

    /**
     * Includes / excludes one row from the quantities (calc_excluded, migration 015). Returns true when it changed.
     * The caller recalculates (calculateAndSyncBoq) and logs the audit event.
     */
    public function setCalcExcluded(int $workOrderId, int $rowId, bool $excluded): bool
    {
        if (!$this->hasSourceColumns()) {
            throw new \RuntimeException('أعمدة مصدر صف الحفر مش موجودة: طبّق migration 015 الأول.');
        }
        $stmt = $this->pdo->prepare('UPDATE wo_trench_rows SET calc_excluded = :x WHERE id = :id AND work_order_id = :wo');
        $stmt->execute([':x' => $excluded ? 1 : 0, ':id' => $rowId, ':wo' => $workOrderId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Archive-before-remove of one trench row (RowArchive, migration 011): the full row goes to wo_trench_rows_archive
     * with the reason, then the row is removed — one transaction (or the caller's). `$migration` set = system run
     * (no user as archiver). Returns the archived row, or null when it no longer exists on that order.
     *
     * @return array<string, mixed>|null
     */
    public function archiveTrenchRow(int $workOrderId, int $rowId, string $reason, ?int $userId = null, ?string $migration = null): ?array
    {
        $archiver = new RowArchive($this->pdo);
        $archiver->requireReady('wo_trench_rows'); // RN-043 §3: no archive table → nothing removed (no raw-delete fallback)
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $row = $archiver->archive('wo_trench_rows', $rowId, $workOrderId, $reason, $userId, $migration);
            if ($row !== null) {
                $this->removeRowUnarchived($workOrderId, $rowId);
            }
            if ($ownTx) {
                $this->pdo->commit();
            }
            return $row;
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** source_ref prefix of the BOQ rows generated by calculateAndSyncBoq (the only rows it may replace). */
    public const TRENCH_ROWS_SOURCE_REF = 'توليد آلي بقواعد الحفريات';

    /**
     * Item families the trench rules R-04..R-11 write (accumulate(): excavation / backfill / manual / cubic / «%» = 301…,
     * reinstatement asphalt / milling / tiles / curbs = 306…). Source precedence (owner RN-027 §1 / RN-028: «نموذج حساب
     * الكميات = جدول مقاطع الحفر … مخرج النظام، والنموذج المرفوع مصدر مقارنة بس»): when the order's BOQ has lines these
     * rules generated, an uploaded quantity sheet (wo_qty_calc_rows) writes NO line of these families — its numbers stay
     * a comparison (RulesEngine D-05 shows both). By family, not by code: the two sources split the same trench over
     * different codes (262021044: rules 301010201 587 m + 301010213 511 m; sheet 301010101 / 301010202 / 301010214), so a
     * per-code choice would still bill the excavation twice. The sheet's other lines (302 pipes, 304 cables, 305 joints …)
     * are written as before.
     */
    public const TRENCH_RULE_FAMILIES = ['301', '306'];

    /** True for an item code of a family the trench rules write (TRENCH_RULE_FAMILIES). */
    public static function isTrenchRuleFamily(string $code): bool
    {
        return in_array(substr(trim($code), 0, 3), self::TRENCH_RULE_FAMILIES, true);
    }

    /** True when the order's BOQ has lines the trench rules generated (source_ref «توليد آلي بقواعد الحفريات …»). */
    public static function orderHasTrenchRuleLines(PDO $pdo, int $workOrderId): bool
    {
        $stmt = $pdo->prepare("SELECT 1 FROM wo_boq_items WHERE work_order_id = :wo AND source = 'rules' AND source_ref LIKE :pfx LIMIT 1");
        $stmt->execute([':wo' => $workOrderId, ':pfx' => self::TRENCH_ROWS_SOURCE_REF . '%']);
        return $stmt->fetchColumn() !== false;
    }

    /** Notes prefix written on every trench row auto-extracted from a sketch (OcrService::suggestTrenchRows). */
    public const AUTO_NOTE_PREFIX = 'مستخرج آلياً من الكروكي';

    /** P0-1: an extracted length is accepted only if length × cables ≤ cable pull × (1 + this tolerance). */
    public const EXTRACTED_LENGTH_TOLERANCE = 0.20;

    /**
     * Review M-C (coordinator 2026-12-10; HORUS runtime/boq/alameen/reader/asbuilt_calc.py:1-7 + segments_table.py): the
     * class of an asphalt segment (مصان vs رئيسي/فرعي) comes ONLY from the drawing (a «N M» paved-width mark = مصان, an
     * explicit class note = رئيسي/فرعي) or from the user's choice. No mark ≠ main / sub — that would be a default. The
     * sketch reader writes this mark on an AS row with neither; the row keeps its excavation and re-asphalt (R-04 / R-06 are
     * class-independent) but gives NO milling line (R-07 306010004 / 306010005) until the class is chosen
     * (editTrenchRows with a street layer removes the mark), and RulesEngine D-18 blocks the order.
     */
    public const STREET_CLASS_PENDING = '[نوع الشارع معلّق]';
    /** The milling width the owner decided for a «مصان» segment with no width mark (HORUS DEFAULT_WIDTH, OR-32) — report only. */
    public const OWNER_DEFAULT_PROTECTED_WIDTH = 2.0;

    /**
     * Review M-C: an owner's document that names the class per segment (a «طبقة الشارع» column with «إسفلتي مصان» + its
     * paved width, or «إسفلتي رئيسي / فرعي») is a known class, the same as the user's choice. A row loaded from such a
     * document carries this prefix in its source_ref («owner_doc:<document>:<page>:<row>»), so a later step can load the
     * class per segment and the engine reads it back; nothing is loaded by this change (74 is its own step after 17b).
     */
    public const STREET_CLASS_SOURCE_OWNER_DOC = 'owner_doc:';

    /** What a screen / print / export shows for a pending street class (M-C): never the stored main / sub as if chosen. */
    public const STREET_CLASS_PENDING_LABEL = 'معلّق: نوع الشارع بدون مصدر';

    /** The street layer as shown on the frame, the printed form and the export: «معلّق …» on a pending segment (M-C). */
    public static function streetLayerLabel(array $row): string
    {
        return self::streetClassPending($row) ? self::STREET_CLASS_PENDING_LABEL : (string)($row['street_layer'] ?? '');
    }

    /** True when the row is an asphalt segment whose street class has no source yet (M-C). */
    public static function streetClassPending(array $row): bool
    {
        return (string)($row['street_layer'] ?? '') === 'إسفلتي رئيسي / فرعي' && str_contains((string)($row['notes'] ?? ''), self::STREET_CLASS_PENDING)
            && self::streetClassSource($row) === 'pending';
    }

    /**
     * Where an asphalt segment's class comes from (M-C): owner_doc (source_ref «owner_doc:…»), user (chosen in the
     * frame), drawing_note (an explicit class note on the drawing), drawing_width (a «N M» paved-width mark = مصان),
     * pending (none of these — no milling, D-18), or '' for a row that is not asphalt main / sub / مصان.
     */
    public static function streetClassSource(array $row): string
    {
        $layer = (string)($row['street_layer'] ?? '');
        if (!in_array($layer, ['إسفلتي مصان', 'إسفلتي رئيسي / فرعي'], true)) {
            return '';
        }
        $notes = (string)($row['notes'] ?? '');
        return match (true) {
            str_starts_with((string)($row['source_ref'] ?? ''), self::STREET_CLASS_SOURCE_OWNER_DOC) => 'owner_doc',
            str_contains($notes, '[نوع الشارع: اختيار المستخدم]') => 'user',
            str_contains($notes, self::STREET_CLASS_PENDING) => 'pending',
            str_contains($notes, 'رئيسي/فرعي من ملاحظة على الرسم') => 'drawing_note',
            $layer === 'إسفلتي مصان' && (float)($row['protected_width'] ?? 0) > 0 => 'drawing_width',
            default => 'row',
        };
    }

    /**
     * R-07 milling of a «مصان» segment = max(0, paved width − trench width) × length (coordinator 2026-12-10, from order 74's
     * final submitted file, p1 table): a trench wider than the paved width (e.g. 7 MV cables = 2.1 m or 8 = 2.4 m against
     * 2 m) mills 0 — never a negative quantity.
     */
    public static function protectedMilling(float $pavedWidth, float $trenchWidth, float $length): float
    {
        return round(max(0.0, $pavedWidth - $trenchWidth) * $length, 2);
    }

    public static function isAutoExtracted(array $row): bool
    {
        return str_starts_with(trim((string)($row['notes'] ?? '')), self::AUTO_NOTE_PREFIX);
    }

    /**
     * Batch 35 (coordinator after L-41; migration 090): where a row's use_paver came from — wo_trench_rows.paver_source:
     * 'reader' (the sketch readers' automatic mark, OcrService::surfaceTrenchFields: asphalt width ≥ 2), 'drawing' / 'template'
     * (a «فرادة = نعم» cell of a drawing / the official quantity model), 'user' (the employee chose it — paver_confirmed_by /
     * paver_confirmed_at). NULL = not known.
     */
    public const PAVER_SOURCES = ['reader', 'drawing', 'template', 'user'];

    /** the paver sources that bill 306010003 on a «رئيسي / فرعي» row (paverSourced) */
    public const PAVER_SOURCED = ['drawing', 'template', 'user'];

    /**
     * The note text a wip build (c6c5e05e) wrote for the employee's choice. Never written nor read by the engine: migration
     * 090 turns it into paver_source = 'user' (the notes stay as they are) and the readers strip it from what they read
     * (stripPaverMark), so a drawing can't carry it.
     */
    public const LEGACY_PAVER_NOTE_MARK = '[الفرادة: اختيار المستخدم]';

    /** Reader / importer text without LEGACY_PAVER_NOTE_MARK (a drawing can't pose as the employee's choice). */
    public static function stripPaverMark(string $text): string
    {
        return str_contains($text, self::LEGACY_PAVER_NOTE_MARK) ? trim((string)preg_replace('/\s{2,}/u', ' ', str_replace(self::LEGACY_PAVER_NOTE_MARK, '', $text))) : $text;
    }

    /**
     * Batch 35 (coordinator after L-41: L-41 says WHICH streets allow paver, it adds none by itself): a row's use_paver has a
     * source when paver_source is 'drawing' / 'template' / 'user' (the column only). 'reader' or NULL = no source: on a
     * «رئيسي / فرعي» row no 306010003; «مصان» keeps its behaviour from before batch 35 (it does not read this).
     * A database without migration 090 (the row has no paver_source key at all) keeps the rule 090's backfill encodes:
     * a readers' row (isReaderRow) has no source, any other row has — so code deployed before the migration moves no
     * order (#4's quantity-model rows stay billed). The notes are never read for it.
     */
    public static function paverSourced(array $row): bool
    {
        if (!array_key_exists('paver_source', $row)) {
            return !self::isReaderRow($row);
        }
        return in_array((string)$row['paver_source'], self::PAVER_SOURCED, true);
    }

    /** A row the sketch readers made: OcrService (AUTO_NOTE_PREFIX, isAutoExtracted) or HorusReviewImporter (source_ref «horus:»). */
    public static function isReaderRow(array $row): bool
    {
        return self::isAutoExtracted($row) || str_starts_with((string)($row['source_ref'] ?? ''), HorusReviewImporter::SOURCE_PREFIX . ':');
    }

    /** Batch 35: what the frame says under a «رئيسي / فرعي» row whose «فرادة = نعم» is the reader's mark only (not billed). */
    public const PAVER_UNSOURCED_NOTE = 'مش محسوبة في المقايسة لحد ما تأكدها.';

    /** A «رئيسي / فرعي» row marked «فرادة = نعم» by the reader only: kept and shown, not billed (paverSourced). */
    public static function paverUnsourced(array $row): bool
    {
        return (string)($row['street_layer'] ?? '') === 'إسفلتي رئيسي / فرعي' && !empty($row['use_paver']) && !self::paverSourced($row);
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
     * Manually entered rows are never touched. Rows excluded from the calculation (calc_excluded, migration 015) are
     * dropped too (listed in excluded_ids, not as duplicates).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{rows: array<int, array<string, mixed>>, duplicate_ids: array<int, int>, excluded_ids: array<int, int>}
     */
    public static function dedupeAutoRows(array $rows): array
    {
        $seen = [];
        $kept = [];
        $dups = [];
        $excluded = [];
        foreach ($rows as $idx => $r) {
            if (self::isCalcExcluded($r)) {
                $excluded[] = (int)($r['id'] ?? 0);
                continue;
            }
            if (self::isAutoExtracted($r)) {
                // Tagged rows: same source tag = same segment (different tags are always kept).
                // Untagged legacy rows: same geometry as an earlier auto row. Safe only for the rows written before
                // the source tag: such a push aggregated per surface (at most ONE row per layer/soil/tile type), so two
                // identical untagged auto rows came from a repeated push. Batch 34 (review LOW 4): a NEW reading may give
                // one row per segment (OcrService::segmentQuestionRows, the pull rows) — two segments of the same length
                // are the same geometry, so those rows REQUIRE their tag (addExtractedRows writes sourceTag per row).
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
        return ['rows' => $kept, 'duplicate_ids' => $dups, 'excluded_ids' => $excluded];
    }

    /**
     * P0-1 sanity check: a trench length read from a sketch cannot exceed the cable actually pulled
     * (per cable) plus a tolerance. Unknown pull (0) → cannot judge → accepted, V-25 checks later.
     * A row whose cables the sketch does not state (0 / 0 — decision D2, 2026-12-10: never a default «1 MV cable») is
     * judged as one cable against the larger pull: a trench longer than all the cable of either voltage is not real.
     *
     * @param array{lv: float, mv: float} $pull
     */
    public static function isPlausibleExtractedLength(array $row, array $pull, float $tolerance = self::EXTRACTED_LENGTH_TOLERANCE): bool
    {
        $len = (float)($row['length_m'] ?? 0);
        if ((int)($row['lv_cables'] ?? 0) === 0 && (int)($row['mv_cables'] ?? 0) === 0) {
            $maxPull = max((float)($pull['lv'] ?? 0.0), (float)($pull['mv'] ?? 0.0));
            return !($maxPull > 0 && $len > $maxPull * (1 + $tolerance));
        }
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
        $stmt = $this->pdo->prepare('SELECT * FROM wo_materials WHERE work_order_id = :id');
        $stmt->execute([':id' => $workOrderId]);
        $byCode = [];
        foreach (ExcelParserService::withPlannedEstimate($stmt->fetchAll()) as $r) { // م-5: a UDS estimate counts planned
            $code = (string)$r['material_code'];
            $byCode[$code] = ($byCode[$code] ?? 0.0) + (float)$r['net_qty'];
        }
        foreach ($byCode as $code => $q) {
            $mc = ltrim(strtoupper(trim((string)$code)), '0');
            $boq = SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP[$mc]['boq_code'] ?? '';
            if (str_starts_with($boq, '3040101')) {
                $lv += max(0.0, $q);
            } elseif (str_starts_with($boq, '3040102')) {
                $mv += max(0.0, $q);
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

    /** The user's choice when a drawing is moved onto an order that already has trench rows (coordinator 2026-12-10). */
    public const MOVE_REPLACE = 'replace';
    public const MOVE_ADD_ROUTE = 'add_route';

    /**
     * Batch 32 (G1): the system's own replacement after a sketch section was read again from its file — ONLY the auto rows
     * the caller names ($replaceIds, autoRowsToReplace) are archived, every other row of the order stays as it is.
     */
    public const MOVE_REPLACE_AUTO = 'replace_auto';

    /** Batch 32 (G1): the line a kept row gets in the preview / the summary (edited, excluded or typed by the employee). */
    public const KEPT_EDITED_LABEL = 'اتعدّل يدوي، ما اتغيرش';

    /** The refusal of a move on an approved / delivered order (plain Arabic, employee-facing). */
    public const MOVE_LOCKED_MESSAGE = 'الأمر معتمد أو اتسلّم، فما ينفعش نغيّر جدول الحفر. افتح إصدار جديد الأول.';

    /** The refusal of «إضافة مسار جديد» without the route's name. */
    public const MOVE_NOTE_REQUIRED = 'اكتب اسم المسار الجديد (مثلاً: من المحطة لغرفة التفتيش) عشان نعرف إنه مسار تاني مش نفس المسار.';

    /** The refusal of «إضافة مسار جديد» when this very drawing is on the order already (review L4b of 0f3f2b89). */
    public const MOVE_SAME_DOC_ROUTE = 'المخطط ده متنقل على الأمر قبل كده، فما ينفعش يتضاف كمسار جديد. استخدم «استبدال» لو ده تعديل أو نفس الملف اترفع تاني.';

    /** The refusal of «استبدال» when the drawing's lengths do not pass the cable check (review M2 of 0f3f2b89). */
    public const MOVE_REPLACE_REJECTED = 'الاستبدال اتلغى وما اتأرشفش أي حاجة: أطوال المخطط ده مش مقبولة كلها (أطول من الكابل المسحوب أو مفيش أطوال). راجع المخطط الأول.';

    /** The longest route name kept (review L3 of 0f3f2b89). */
    public const ROUTE_NOTE_MAX = 120;

    /**
     * The existing trench rows and the length a move would bring (the choice screen «الموجود: X م · المخطط الجديد: Y م»).
     * Every row of the order counts, the ones excluded from the calculation too (re-including them later would add
     * them); `manual_rows` = typed by hand (not from a drawing), `excluded_rows` = left out of the calculation — both get
     * archived by «استبدال» (review M3 of 0f3f2b89); `manual_or_excluded_rows` = the rows that are either (counted once,
     * the screen's number — re-review LOW 4 of f452d0a6); `same_doc_rows` = rows from this very document ($docId).
     *
     * @param array<int, array<string, mixed>> $newRows rows from OcrService::suggestTrenchRows()
     * @return array{existing_rows: int, existing_m: float, new_m: float, manual_rows: int, excluded_rows: int, same_doc_rows: int, manual_or_excluded_rows: int}
     */
    public function moveSummary(int $workOrderId, array $newRows, ?int $docId = null): array
    {
        $st = $this->pdo->prepare('SELECT COUNT(*), COALESCE(SUM(length_m), 0),
                COALESCE(SUM(CASE WHEN COALESCE(notes, \'\') NOT LIKE :auto THEN 1 ELSE 0 END), 0),
                COALESCE(SUM(CASE WHEN calc_excluded = 1 THEN 1 ELSE 0 END), 0),
                COALESCE(SUM(CASE WHEN notes LIKE :doc THEN 1 ELSE 0 END), 0),
                COALESCE(SUM(CASE WHEN COALESCE(notes, \'\') NOT LIKE :auto2 OR calc_excluded = 1 THEN 1 ELSE 0 END), 0)
            FROM wo_trench_rows WHERE work_order_id = :wo');
        $st->execute([':wo' => $workOrderId, ':auto' => self::AUTO_NOTE_PREFIX . '%', ':auto2' => self::AUTO_NOTE_PREFIX . '%',
            ':doc' => $docId !== null ? '%[sketch:doc' . $docId . '#%' : '%[sketch:doc-none#%']);
        [$n, $len, $manual, $excluded, $same, $either] = $st->fetch(PDO::FETCH_NUM) ?: [0, 0, 0, 0, 0, 0];
        return ['existing_rows' => (int)$n, 'existing_m' => round((float)$len, 2),
            'new_m' => round(array_sum(array_map(static fn(array $r): float => (float)($r['length_m'] ?? 0), $newRows)), 2),
            'manual_rows' => (int)$manual, 'excluded_rows' => (int)$excluded, 'same_doc_rows' => (int)$same, 'manual_or_excluded_rows' => (int)$either];
    }

    /** Approved / delivered order: the shared test (WorkOrderRepository::lockedOrder, review L4a of 0f3f2b89 / f452d0a6). */
    public function isApprovedOrDelivered(int $workOrderId): bool
    {
        return WorkOrderRepository::lockedOrder($this->pdo, $workOrderId);
    }

    /**
     * The note of a row moved as «إضافة مسار جديد»: AUTO_NOTE_PREFIX stays FIRST (isAutoExtracted, HorusReviewImporter,
     * dedupeAutoRows and moveSummary's manual count read it), then the route's name, then the rest —
     * «مستخرج آلياً من الكروكي — مسار: <X> — (AS) …» (re-review M-A of f452d0a6; L3 of 0f3f2b89: the name near the start).
     */
    public static function routeNoted(string $note, string $routeNote): string
    {
        $note = trim($note);
        $rest = str_starts_with($note, self::AUTO_NOTE_PREFIX) ? trim(substr($note, strlen(self::AUTO_NOTE_PREFIX))) : $note;
        return self::AUTO_NOTE_PREFIX . self::ROUTE_NOTE_MARK . self::cleanRouteNote($routeNote) . ($rest !== '' ? ' — ' . $rest : '');
    }

    /**
     * The route's name as kept: one line, at most ROUTE_NOTE_MAX characters (review L3 of 0f3f2b89), with no square
     * brackets — a typed «[sketch:doc…]» can never pass for a source tag (autoRowKey / same_doc_rows; re-review LOW 4 of
     * ea02f058).
     */
    public static function cleanRouteNote(string $note): string
    {
        $note = str_replace(['[', ']'], '', $note);
        return trim(Helpers::strSub(trim((string)preg_replace('/\s+/u', ' ', $note)), 0, self::ROUTE_NOTE_MAX));
    }

    /**
     * P0-1: the single entry point for pushing sketch-extracted rows into the trench table. Implausible lengths (longer
     * than the cable pulled) are NOT inserted; they are returned for human review.
     *
     * Refused (nothing written, `refused` = the Arabic message) when the order already has detailed trench segments from
     * a drawing (detailedSegmentCount): the sketch totals are the same lengths again (order 172, 2026-12-08 19:22 —
     * owner: «Not intended — archive», migration 031).
     *
     * The user decides (coordinator 2026-12-10, replacing every guess of «same drawing?» from names or document ids —
     * batch 27b review of 5458ceec): an order with NO trench rows takes the move as it is. An order WITH trench rows (the
     * ones excluded from the calculation too) never gets rows on its own: with no $choice nothing is written and
     * `needs_choice` = moveSummary (the choice screen). MOVE_REPLACE archives ALL its trench rows (the user-archive path
     * like the UI delete: archived_by + reason «استُبدل بمخطط <المستند> بقرار <المستخدم>») then inserts the new rows — a
     * revision or a re-upload of the same drawing; it is refused, with nothing archived, when a length is rejected or no
     * row would be added (review M2 of 0f3f2b89). MOVE_ADD_ROUTE needs the route's name ($routeNote, refused when empty;
     * it leads the note, capped at ROUTE_NOTE_MAX) and is refused when rows of this very document are on the order
     * already (L4b: exact, by the source tag). Both refused on an approved / delivered order. One transaction that first
     * locks the order row (SELECT … FOR UPDATE, as trench/save) and reads the rows after the lock, so two moves at once
     * cannot both add (review M1 of 0f3f2b89). The audit row (X, Y, the choice, the note, the document) is written by
     * the caller.
     *
     * @param array<int, array<string, mixed>> $rows rows from OcrService::suggestTrenchRows()
     * @return array{added: int, duplicates: int, implausible: array<int, string>, refused: ?string, needs_choice: ?array, archived: int, choice: ?string, existing_m: float, new_m: float}
     */
    public function addExtractedRows(int $workOrderId, array $rows, ?int $docId, ?string $choice = null, string $routeNote = '', ?int $userId = null,
        string $docName = '', string $userName = '', array $replaceIds = []): array
    {
        $replaceIds = array_values(array_unique(array_map('intval', $replaceIds)));
        $out = ['added' => 0, 'duplicates' => 0, 'implausible' => [], 'refused' => null, 'needs_choice' => null, 'archived' => 0, 'choice' => null,
            'existing_m' => 0.0, 'new_m' => 0.0];
        $routeNote = self::cleanRouteNote($routeNote);
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        $stop = function (array $res) use ($ownTx): array {   // a refusal / the choice: nothing written, the lock let go
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            return $res;
        };
        try {
            $this->pdo->prepare('SELECT status FROM work_orders WHERE id = :id FOR UPDATE')->execute([':id' => $workOrderId]);
            $sum = $this->moveSummary($workOrderId, $rows, $docId);   // read AFTER the lock
            $out['existing_m'] = $sum['existing_m'];
            $out['new_m'] = $sum['new_m'];
            $detailed = $this->detailedSegmentCount($workOrderId);
            if ($detailed > 0) {
                return $stop(['refused' => self::detailedSegmentsRefusal($detailed, $this->ownerDocSegmentCount($workOrderId))] + $out);
            }
            if ($this->isApprovedOrDelivered($workOrderId)) {
                return $stop(['refused' => self::MOVE_LOCKED_MESSAGE] + $out);
            }
            if ($sum['existing_rows'] > 0) {
                if ($choice === null || $choice === '') {
                    return $stop(['needs_choice' => $sum] + $out);
                }
                if ($choice === self::MOVE_REPLACE_AUTO && $replaceIds === []) {
                    return $stop(['refused' => 'مفيش صفوف آلية قديمة تتبدل.'] + $out);
                }
                if ($choice !== self::MOVE_REPLACE && $choice !== self::MOVE_ADD_ROUTE && $choice !== self::MOVE_REPLACE_AUTO) {
                    return $stop(['refused' => 'اختار «استبدال» أو «إضافة مسار جديد».'] + $out);
                }
                if ($choice === self::MOVE_ADD_ROUTE && $routeNote === '') {
                    return $stop(['refused' => self::MOVE_NOTE_REQUIRED] + $out);
                }
                if ($choice === self::MOVE_ADD_ROUTE && $sum['same_doc_rows'] > 0) {
                    return $stop(['refused' => self::MOVE_SAME_DOC_ROUTE] + $out);
                }
            } else {
                $choice = null;   // nothing on the order: a normal move
            }
            $out['choice'] = $choice;

            // the plan first (tags, the cable check) — nothing is archived before the new lengths pass (M2)
            $existingKeys = [];
            if ($choice !== self::MOVE_REPLACE) {   // after a replace nothing is left; a new route never matches another route's row
                foreach ($this->listTrenchRows($workOrderId) as $ex) {
                    if (in_array((int)($ex['id'] ?? 0), $replaceIds, true)) {
                        continue;   // G1: a row being replaced never blocks its new copy
                    }
                    if (self::isAutoExtracted($ex) && preg_match('/\[sketch:[^\]]+\]/u', (string)($ex['notes'] ?? ''), $tm) === 1) {
                        $existingKeys[$tm[0]] = true;
                    }
                }
            }
            $pull = $this->cablePullTotals($workOrderId);
            $plan = [];
            foreach (array_values($rows) as $i => $row) {
                // review LOW-9: CP too — the same surface set as autoRowsToReplace / keptRowLine (a CP row was tagged «:X»)
                $surface = preg_match('/\((AS|NG|T|I|CER|CONC|CP)\)/', (string)($row['notes'] ?? ''), $sm) ? $sm[1] : 'X';
                $tag = self::sourceTag($docId, $i + 1, $surface);
                if (isset($existingKeys[$tag])) {
                    $out['duplicates']++;
                    continue;
                }
                if (!self::isPlausibleExtractedLength($row, $pull)) {
                    $out['implausible'][] = sprintf('%s %sم (الكابل %s: منخفض %.0fم / متوسط %.0fم)', $surface, self::fmtLength((float)$row['length_m']), $pull['source'] === 'sap' ? 'المصروف في SAP' : 'المسحوب في المقايسة', $pull['lv'], $pull['mv']);
                    continue;
                }
                $existingKeys[$tag] = true;
                $plan[] = [$row, $tag];
            }
            if (($choice === self::MOVE_REPLACE || $choice === self::MOVE_REPLACE_AUTO) && ($plan === [] || $out['implausible'] !== [])) {
                return $stop(['refused' => self::MOVE_REPLACE_REJECTED, 'choice' => null] + $out);
            }

            if ($choice === self::MOVE_REPLACE) {
                $reason = Helpers::strSub('استُبدل بمخطط ' . ($docName !== '' ? '«' . $docName . '»' : 'جديد') . ' بقرار ' . ($userName !== '' ? $userName : 'المستخدم'), 0, 500);
                $ids = $this->pdo->prepare('SELECT id FROM wo_trench_rows WHERE work_order_id = :wo ORDER BY id');
                $ids->execute([':wo' => $workOrderId]);
                foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $rid) {
                    if ($this->archiveTrenchRow($workOrderId, (int)$rid, $reason, $userId) !== null) {   // the user path (L2)
                        $out['archived']++;
                    }
                }
            }
            if ($choice === self::MOVE_REPLACE_AUTO) {   // G1: only the named auto rows, each archived (never a raw delete)
                $reason = Helpers::strSub('صف آلي من قراءة قديمة للكروكي — اتبدل بقراءة ' . ($docName !== '' ? '«' . $docName . '»' : 'القسم') . ' من ملفه (الدفعة 32)', 0, 500);
                foreach ($replaceIds as $rid) {
                    if ($this->archiveTrenchRow($workOrderId, $rid, $reason, $userId) !== null) {
                        $out['archived']++;
                    }
                }
            }
            foreach ($plan as [$row, $tag]) {
                $note = trim((string)($row['notes'] ?? ''));
                if ($choice === self::MOVE_ADD_ROUTE) {
                    $note = self::routeNoted($note, $routeNote);
                }
                $note = self::stripPaverMark($note); // batch 35: text read from a drawing can't carry the legacy paver mark
                $row['notes'] = Helpers::strSub($note, 0, 299 - mb_strlen($tag)) . ' ' . $tag;   // notes = varchar(300), the tag kept whole
                // batch 34: a pull row is written out of every quantity (calc_excluded = 1)
                $this->addTrenchRow($workOrderId, $row, !empty($row['calc_excluded']) ? ['calc_excluded' => 1] : [], ['source' => 'reader']); // migration 090: the reader's own paver mark
                $out['added']++;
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
        return $out;
    }

    /**
     * Batch 32 (G1, exit test round 2 on 262003121): the order's trench rows a NEW reading of sketch section $sectionDocId
     * (read again from its own file at $readingAt) replaces on its own — ONLY the auto rows (isAutoExtracted) of THIS
     * drawing that the employee never touched: tagged with the section's parent bundle (the old reading of the bundle, before
     * it was split) or with the section itself but written before its new reading. Everything else is the coordinator's
     * decision of 2026-12-10 (docs/reports/batch27_guide_v2.md:151 — a drawing on an order that has rows = the employee
     * picks «استبدال» or «إضافة مسار جديد», no guessing), so `blocked` (nothing replaced, the choice screen of «انقل للحفر»):
     * a row typed by hand (manual_row), an auto row with no source tag (untagged), of another package / document or a deleted
     * one (other_drawing), a «— مسار:» route row (route_row), rows of the new reading already there (already_new).
     * `kept` = the employee's rows of this drawing, never touched: edited on the frame (userEditedFields — listed «اتعدّل
     * يدوي، ما اتغيرش», its surface gets no new row: never the same length twice) or left out of the calculation (listed
     * «مستبعد من الحساب»; it does NOT hold its surface back — review M-2a). `archived_surfaces` = the surfaces of this
     * drawing whose auto row the employee archived by hand (data.row_archived, as HorusReviewImporter::userArchivedSegments):
     * they never come back (review M-2b). `kept_surfaces` = the surfaces the new reading must not add (edited + archived).
     *
     * `already_moved` (re-review M-1): a row of this section written at / after its new reading is on the order — the reading
     * was moved already (by the employee's choice or the automatic replace): no replace, no «choose» line.
     *
     * @return array{replace: list<int>, kept: list<array<string, mixed>>, kept_surfaces: list<string>, archived_surfaces: list<string>, blocked: ?string, already_moved: bool}
     */
    public function autoRowsToReplace(int $workOrderId, int $sectionDocId, string $readingAt): array
    {
        $out = ['replace' => [], 'kept' => [], 'kept_surfaces' => [], 'archived_surfaces' => [], 'blocked' => null, 'already_moved' => false];
        $st = $this->pdo->prepare('SELECT parent_doc_id FROM wo_documents WHERE id = :id AND work_order_id = :wo');
        $st->execute([':id' => $sectionDocId, ':wo' => $workOrderId]);
        $parent = $st->fetchColumn();
        $parentId = $parent !== false && $parent !== null ? (int)$parent : null;
        $ours = static fn(?int $doc): bool => $doc !== null && ($doc === $sectionDocId || ($parentId !== null && $doc === $parentId));
        $surfOf = static fn(string $notes): string => preg_match('/\((AS|NG|T|I|CER|CONC|CP)\)/', $notes, $sm) === 1 ? $sm[1] : '';
        $tagOf = static fn(string $notes): ?int => preg_match('/\[sketch:doc(\d+)#/u', $notes, $tm) === 1 ? (int)$tm[1] : null;
        foreach ($this->userArchivedRows($workOrderId) as $a) {
            $notes = (string)($a['notes'] ?? '');
            if ($ours($tagOf($notes)) && ($surf = $surfOf($notes)) !== '') {
                $out['archived_surfaces'][$surf] = $surf;
                $out['kept_surfaces'][$surf] = $surf;
            }
        }
        $edited = $this->userEditedFields($workOrderId);
        foreach ($this->listTrenchRows($workOrderId) as $r) {
            $id = (int)$r['id'];
            $notes = (string)($r['notes'] ?? '');
            $surf = $surfOf($notes);
            // re-review M-1: an active row of THIS section written at / after its new reading = the reading was moved
            // already (the employee's «استبدال» / «إضافة مسار جديد», or the automatic replace) — nothing left to ask
            if ($tagOf($notes) === $sectionDocId && (string)($r['created_at'] ?? '') !== '' && (string)$r['created_at'] >= $readingAt) {
                $out['already_moved'] = true;
            }
            if (!self::isAutoExtracted($r)) {
                $out['kept'][] = $r;
                $out['blocked'] ??= 'manual_row';
                continue;
            }
            if (str_contains($notes, self::ROUTE_NOTE_MARK)) {
                $out['blocked'] ??= 'route_row';
                continue;
            }
            $tagDoc = $tagOf($notes);
            if ($tagDoc === null) {
                $out['blocked'] ??= 'untagged';
                continue;
            }
            if (!$ours($tagDoc)) {
                $out['blocked'] ??= 'other_drawing';
                continue;
            }
            if (self::isCalcExcluded($r)) {
                $out['kept'][] = $r;   // listed «مستبعد من الحساب»; its surface still gets the new row (M-2a)
                continue;
            }
            if (isset($edited[$id])) {
                $out['kept'][] = $r;
                if ($surf !== '') {
                    $out['kept_surfaces'][$surf] = $surf;
                }
                continue;
            }
            if ($tagDoc === $sectionDocId && !((string)($r['created_at'] ?? '') !== '' && (string)$r['created_at'] < $readingAt)) {
                $out['blocked'] ??= 'already_new';
                continue;
            }
            $out['replace'][] = $id;
        }
        $out['kept_surfaces'] = array_values($out['kept_surfaces']);
        $out['archived_surfaces'] = array_values($out['archived_surfaces']);
        return $out;
    }

    /** The marker routeNoted() writes in a «إضافة مسار جديد» row's note (batch 27b M-A). */
    public const ROUTE_NOTE_MARK = ' — مسار: ';

    /** Batch 32 review M-2a: the title of a kept row the employee left out of the calculation. */
    public const KEPT_EXCLUDED_LABEL = 'مستبعد من الحساب';

    /** Batch 32 re-review LOW-2: the title of a surface whose auto row the employee archived — the re-read never brings it back. */
    public const ARCHIVED_SURFACE_LABEL = 'اتشال بإيدك قبل كده، ما رجعش';

    /**
     * Batch 32 review M-2b: the trench rows the employee archived by hand (the row's «أرشف» — audit data.row_archived on
     * wo_trench_rows, as HorusReviewImporter::userArchivedSegments reads its own), each as it was (row_json).
     *
     * @return list<array<string, mixed>>
     */
    private function userArchivedRows(int $workOrderId): array
    {
        $st = $this->pdo->prepare("SELECT after_json FROM audit_events WHERE work_order_id = :wo AND event_type = 'data.row_archived'");
        $st->execute([':wo' => $workOrderId]);
        $ids = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $a = json_decode((string)$json, true);
            if (is_array($a) && (string)($a['table'] ?? '') === 'wo_trench_rows' && (int)($a['original_id'] ?? 0) > 0) {
                $ids[(int)$a['original_id']] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $q = $this->pdo->prepare('SELECT row_json FROM wo_trench_rows_archive WHERE work_order_id = :wo AND original_id IN (' . implode(',', array_keys($ids)) . ')');
        $q->execute([':wo' => $workOrderId]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $r = json_decode((string)$json, true);
            if (is_array($r)) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /** Batch 32 (G1): one kept row as the preview lists it — «AS 12.5 م: اتعدّل يدوي، ما اتغيرش». */
    public static function keptRowLine(array $row): string
    {
        $surf = preg_match('/\((AS|NG|T|I|CER|CONC|CP)\)/', (string)($row['notes'] ?? ''), $sm) === 1 ? $sm[1] . ' ' : '';
        $layer = trim((string)($row['street_layer'] ?? ''));
        return trim($surf . ($layer !== '' ? $layer . ' ' : '') . self::fmtLength((float)($row['length_m'] ?? 0)) . ' م') . ': '
            . (self::isCalcExcluded($row) ? self::KEPT_EXCLUDED_LABEL : self::KEPT_EDITED_LABEL);
    }

    /** Batch 32 re-review LOW-2: one held-back archived surface as the preview lists it — «AS: اتشال بإيدك قبل كده، ما رجعش». */
    public static function archivedSurfaceLine(string $surface): string
    {
        return $surface . ': ' . self::ARCHIVED_SURFACE_LABEL;
    }

    private static function fmtLength(float $v): string
    {
        return Helpers::formatMeters($v);
    }

    /**
     * Trench rows of the order that are detailed segments of a drawing: a source key / source reference / segment start
     * is set (the segment-review import, HorusReviewImporter — migration 015 columns). Excluded segments count too: they
     * are still the drawing's segments. 0 before migration 015.
     */
    public function detailedSegmentCount(int $workOrderId): int
    {
        if (!$this->hasSourceColumns()) {
            return 0;
        }
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM wo_trench_rows WHERE work_order_id = :wo
            AND (COALESCE(ext_key, '') <> '' OR COALESCE(source_ref, '') <> '' OR COALESCE(from_ref, '') <> '')");
        $stmt->execute([':wo' => $workOrderId]);
        return (int)$stmt->fetchColumn();
    }

    /** Rows of the order taken from the owner's own document (source_ref «owner_doc:…», e.g. migration 073 on #74). */
    public function ownerDocSegmentCount(int $workOrderId): int
    {
        if (!$this->hasSourceColumns()) {
            return 0;
        }
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM wo_trench_rows WHERE work_order_id = :wo AND source_ref LIKE 'owner_doc:%'");
        $stmt->execute([':wo' => $workOrderId]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * The message of a refused sketch push (addExtractedRows): informational, it names the reason. Rows from the owner's
     * table (coordinator 2026-12-10, after batch 18: «جدول المالك هو المرجع», shown as info, not as an error) get their own
     * wording; the drawing's detailed segments (172) keep theirs. Batch 25 (LOW b of a800971d): a mixed order — owner_doc rows
     * AND drawing segments — gets the owner wording whenever owner_doc rows are present (the owner's table is the reference),
     * naming both counts.
     */
    public static function detailedSegmentsRefusal(int $detailed, int $ownerDoc = 0): string
    {
        if ($ownerDoc > 0) {
            $drawing = max(0, $detailed - $ownerDoc);
            return "الأمر عليه {$ownerDoc} صف حفر من جدول المالك" . ($drawing > 0 ? " (و{$drawing} مقطع تاني من المخطط)" : '')
                . '، وجدول المالك هو المرجع لأطوال الحفر، فأطوال الكروكي المجمّعة ما بتتنقلش عليه عشان ما تتكررش. ما اتضافش أي صف. '
                . 'لو فيه طول ناقص أو غلط، عدّله أو ضيفه يدوي في جدول الحفريات.';
        }
        return "الأمر عليه {$detailed} مقطع حفر مفصّل من المخطط، فنقل أطوال الكروكي المجمّعة هيكرر نفس الأطوال. ما اتضافش أي صف. "
            . 'لو فيه طول ناقص أو غلط، عدّله أو ضيفه يدوي في جدول الحفريات.';
    }

    /**
     * Raw removal of one trench row WITHOUT an archive copy — private on purpose (RN-043 §3: row 237 on live was removed
     * from the UI with no archive and no audit). The only caller is archiveTrenchRow, after RowArchive copied the row.
     */
    private function removeRowUnarchived(int $workOrderId, int $rowId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM wo_trench_rows WHERE id = :id AND work_order_id = :wo_id');
        $stmt->execute([':id' => $rowId, ':wo_id' => $workOrderId]);
        if ($stmt->rowCount() !== 1) {
            throw new \RuntimeException("صف الحفر #{$rowId} ما اتشالش بعد أرشفته (مش موجود على الأمر): العملية اترجعت.");
        }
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
     * Human review of the replaced row (RN-016 item 3, reviewer rule):
     *  - same item, quantity and prices → kept (BoqRepository::carryReview, noted «المراجعة منقولة …»);
     *  - otherwise inherited only when the new row comes from the SAME source and the SAME rule (reviewInheritance):
     *    note «مؤكد بالمرجع: موروث من صف #<old id>» — e.g. the quantity dropped only because duplicate / wrong trench
     *    rows were archived, or the SAR base changed only because the order's contract year was corrected from the
     *    official OLAP header;
     *  - anything else (a new or changed trench row, another rule, a changed rule result) stays auto_extracted for the user.
     * R-04 rule (owner decision 1 on plan B2, 2026-12-08 «اعتمد السبعة», docs/B2_ENGINE_FIXES_SPEC_2026-12-08.md §8): a
     * generated row a person decided (isHumanDecidedBoqRow: user_reviewed / approved_locked / owner_decision) is never
     * archived or rewritten by the recalculation — like a hand-edited row (M3) it stays, the engine adds no row of that
     * item, and a different engine value is listed in manual_kept (`kept_by` = reviewed) and warned by rule V-47. So the
     * carry / inheritance above now only meets rows nobody decided.
     * Contract-year change (owner, ق-و / P14 in docs/owner_requests_register_2026-12-09.md): on a kept row (hand-edited or
     * decided) the order's contract year governs the item code and the prices, the person governs the quantity only — a
     * kept row whose code / prices are of the other contract year is re-coded and re-priced to the engine's item of the
     * order's year (keptYearRealign / realignKeptRow), its quantity and review stay, and it is listed (`year_realigned`,
     * V-47). The same as BoqRepository::repriceForOrderContract does for every row when the contract is changed.
     * Every generated row records the trench rows it was computed from (wo_boq_items.derived_from, migration 013) — the
     * notes are truncated, so they are never the source of truth.
     *
     * @return array{generated:int, duplicates_skipped?: array<int, int>, excluded?: array<int, int>, archived?: list<array<string, mixed>>, review_carried?: list<array{old_id:int, new_id:int, item_code:string, inherited:bool, reason:string}>, review_not_carried?: list<array{old_id:int, new_id:int, item_code:string, reason:string}>}
     */
    public function calculateAndSyncBoq(int $workOrderId, int $userId, ?string $migration = null): array
    {
        $rows = $this->listTrenchRows($workOrderId);
        if ($rows === []) {
            return ['generated' => 0];
        }
        $rowsById = [];
        foreach ($rows as $r) {
            $rowsById[(int)$r['id']] = $r;
        }
        // P0-1: the same sketch extraction pushed twice must not be summed twice into R-04 quantities.
        $dedup = self::dedupeAutoRows($rows);
        $rows = $dedup['rows'];
        $duplicateRowIds = $dedup['duplicate_ids'];
        $excludedRowIds = $dedup['excluded_ids']; // migration 015: rows not included in the calculation

        $orderStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
        $orderStmt->execute([':id' => $workOrderId]);
        $order = $orderStmt->fetch() ?: ['contract_no' => '', 'price_year' => 2026];
        $priceYear = CatalogRepository::detectPriceYear($order);

        // Quantities per SEC item code with exact formula lines and the trench rows each one comes from
        $acc = self::accumulateBoxes($this->listTrenchBoxes($workOrderId), $priceYear, self::accumulate($this->withMillingByOther($workOrderId, $rows), $priceYear));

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
            // M3 «اليدوي يحكم» (RN-050): a generated row whose quantity / price the user changed by hand
            // (BoqRepository::manualEditedRowIds) is never archived or rewritten — the engine adds no row of that item;
            // a different engine value is listed in manual_kept (and rule V-47 warns). R-04 (owner decision 1, B2): a row a
            // person decided (reviewed / approved / owner decision) is kept the same way.
            $manualIds = array_flip($this->boqRepo->manualEditedRowIds($workOrderId));
            $keptRows = [];
            foreach ($oldRows as $k => $old) {
                if (isset($manualIds[(int)$old['id']]) || self::isHumanDecidedBoqRow($old)) {
                    $keptRows[(int)$old['id']] = $old + ['kept_by' => isset($manualIds[(int)$old['id']]) ? 'manual' : 'reviewed'];
                    unset($oldRows[$k]);
                }
            }
            $oldRows = array_values($oldRows);
            $manualKept = [];
            // where each replaced row came from (stored derived_from, else rebuilt for a legacy row) — read before archiving
            $oldSources = [];
            foreach ($oldRows as $old) {
                $oldSources[(int)$old['id']] = $this->rowSource($workOrderId, $old, $order);
            }
            // b21: the reference citation «[المرجع: …]» a migration wrote at the end of a generated row's notes (074 on #173:
            // the signed statement's S/N + the p5 rows / joint box) is not the engine's to drop — the regenerated row of the
            // same item carries it again ONLY when its quantity and both rates are the cited ones (the carryReview condition,
            // referenceNote); otherwise the citation is dropped and the note says what the cited quantity was. A row
            // without one: nothing changes.
            $refMarkers = [];
            foreach ($oldRows as $old) {
                $mk = self::referenceMarker((string)($old['notes'] ?? ''));
                if ($mk !== null && !isset($refMarkers[(string)$old['item_code']])) {
                    $refMarkers[(string)$old['item_code']] = ['marker' => $mk, 'quantity' => (float)$old['quantity'],
                        'contractor' => $old['contractor_unit_price'], 'consultant' => $old['consultant_unit_price']];
                }
            }
            $carried = [];
            $notCarried = [];
            // RN-043 §3: every replaced row archived (archiveItems → archiveItem) + one data.row_archived event with the
            // ids when run by the app (a migration logs its own events). No raw-delete fallback: without the archive table
            // (before migration 011) archiveItems throws and the transaction is rolled back, so nothing is removed.
            $replaced = $this->boqRepo->archiveItems($workOrderId, array_map(static fn(array $r): int => (int)$r['id'], $oldRows),
                'R-04..R-11: إعادة حساب المقايسة من صفوف الحفر — الصف القديم اتأرشف' . ($migration !== null ? " (migration {$migration})" : ''),
                $migration === null ? $userId : null, $migration);

            $pricing = new PricingService($this->catalogRepo);
            $generated = 0;
            $anyRealigned = false;
            $ownerRemoved = $this->ownerRemovedItems($workOrderId, $rowsById); // decision D-173
            $ownerSkipped = [];
            $price = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
            foreach ($acc as $code => $info) {
                $codeStr = (string)$code;
                $resolved = $pricing->resolveItemForOrder($codeStr, $order, "بند عقد موحد {$codeStr}", 'M');
                $keptProbe = $keptRows; // a kept (decided / hand-edited) row of the item wins over the removal
                if (isset($ownerRemoved[(string)$resolved['target_code']]) && self::keptRowFor($keptProbe, (string)$resolved['target_code'], $codeStr, null) === null) {
                    $ownerSkipped[] = ['item_code' => (string)$resolved['target_code'], 'archive_id' => $ownerRemoved[(string)$resolved['target_code']], 'engine_quantity' => round((float)$info['qty'], 3)];
                    continue;
                }
                $formulaSummary = implode(' | ', $info['formulas']);
                $ruleTag = implode(',', $info['rules']);
                $kept = self::keptRowFor($keptRows, (string)$resolved['target_code'], $codeStr, $resolved['catalog_id'] === null ? null : (int)$resolved['catalog_id']);
                if ($kept !== null) {
                    // ق-و: a contract-year change re-codes / re-prices the kept row; its quantity (the person's) stays
                    $realigned = null;
                    // an approved_locked row is never re-coded / re-priced (same as repriceOrderForCatalogChanges)
                    if (($kept['verification_state'] ?? '') !== 'approved_locked' && self::keptYearRealign($kept, $priceYear, $resolved)) {
                        [$kept, $realigned] = $this->realignKeptRow($workOrderId, $kept, $resolved, $priceYear, $userId, $migration);
                        $anyRealigned = true;
                    }
                    $manualKept[] = self::manualKeptLine($kept, (float)$info['qty'], $price($resolved['contractor_price']), $price($resolved['consultant_price']), $realigned);
                    continue;
                }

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
                    'notes'                 => self::withReferenceMarker("[{$ruleTag}] " . Helpers::strSub($formulaSummary, 0, 460),
                        self::referenceNote($refMarkers[(string)$resolved['target_code']] ?? null, (float)$info['qty'], $price($resolved['contractor_price']), $price($resolved['consultant_price']))),
                ], $userId);
                $this->boqRepo->setDerivedFrom($workOrderId, $newId, self::derivedFromJson($info, $rowsById, $priceYear));
                $generated++;
                // the replaced row of the same item: unchanged → its review is kept; changed → inherited only from the same
                // source and rule (reviewInheritance), else the new row stays unreviewed
                foreach ($oldRows as $k => $old) {
                    if ((string)$old['item_code'] !== (string)$resolved['target_code']) {
                        continue;
                    }
                    unset($oldRows[$k]);
                    $oldId = (int)$old['id'];
                    $item = (string)$old['item_code'];
                    if (abs((float)$old['quantity'] - round($info['qty'], 3)) < 0.0005
                        && $price($old['contractor_unit_price']) === $price($resolved['contractor_price']) && $price($old['consultant_unit_price']) === $price($resolved['consultant_price'])) {
                        if ($this->boqRepo->carryReview($workOrderId, $newId, $old)) {
                            $carried[] = ['old_id' => $oldId, 'new_id' => $newId, 'item_code' => $item, 'inherited' => false, 'reason' => 'نفس البند والكمية والسعر'];
                        }
                        break;
                    }
                    $d = $this->reviewInheritance($workOrderId, $old, $oldSources[$oldId] ?? null, $codeStr, $info, $priceYear, $order, $rowsById,
                        $price($resolved['contractor_price']), $price($resolved['consultant_price']));
                    if ($d['inherit'] && $this->boqRepo->inheritReview($workOrderId, $newId, $old, $d['marker'])) {
                        $carried[] = ['old_id' => $oldId, 'new_id' => $newId, 'item_code' => $item, 'inherited' => true, 'reason' => $d['reason']];
                        // RN-016: every inherited review is traceable (old row → new row, why) — same event as migration 013
                        if ($migration === null) {
                            $roleStmt = $this->pdo->prepare('SELECT role FROM users WHERE id = :id');
                            $roleStmt->execute([':id' => $userId]);
                            $actorRole = (string)($roleStmt->fetchColumn() ?: 'system');
                        } else {
                            $actorRole = 'system';
                        }
                        (new AuditLogger($this->pdo))->log($workOrderId, 'data.boq_review_inherited', $migration === null ? $userId : null, $actorRole,
                            ['row_id' => $newId, 'item_code' => $item, 'quantity' => round($info['qty'], 3), 'verification_state' => 'auto_extracted'],
                            ['verification_state' => 'user_reviewed', 'verified_by' => $old['verified_by'] ?? null, 'verified_at' => $old['verified_at'] ?? null,
                             'inherited_from' => $oldId, 'old_id' => $oldId, 'new_id' => $newId, 'dropped_trench_rows' => $d['dropped']],
                            'RN-016' . ($migration !== null ? " / migration {$migration}" : '') . ' — إعادة حساب المقايسة: ' . $d['marker']);
                    } else {
                        $notCarried[] = ['old_id' => $oldId, 'new_id' => $newId, 'item_code' => $item, 'reason' => $d['reason']];
                    }
                    break;
                }
            }
            // a kept hand-edited row whose item the engine no longer produces: listed with engine quantity 0
            $reported = array_flip(array_column($manualKept, 'row_id'));
            foreach ($keptRows as $kept) {
                if (!isset($reported[(int)$kept['id']])) {
                    $manualKept[] = self::manualKeptLine($kept, 0.0, null, null);
                }
            }
            if ($anyRealigned) {
                $this->boqRepo->recalculateTotals($workOrderId); // ق-و: a re-priced kept row moves the order totals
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

        return ['generated' => $generated, 'duplicates_skipped' => $duplicateRowIds, 'excluded' => $excludedRowIds, 'archived' => $replaced, 'review_carried' => $carried, 'review_not_carried' => $notCarried, 'manual_kept' => $manualKept, 'owner_removed' => $ownerSkipped];
    }

    /**
     * The kept hand-edited row (M3) that stands for one engine result: same item code (the order's target code or the
     * engine's code — a contract-year change maps 2021 ↔ 2026 codes) or the same catalog row. First match by id; the
     * matched row is taken out of `$keptRows`, so what is left there has no engine result.
     *
     * @param array<int, array<string, mixed>> $keptRows by row id
     * @return array<string, mixed>|null
     */
    private static function keptRowFor(array &$keptRows, string $targetCode, string $engineCode, ?int $catalogId): ?array
    {
        foreach ($keptRows as $id => $kept) {
            $code = (string)$kept['item_code'];
            if ($code === $targetCode || $code === $engineCode
                || ($catalogId !== null && (int)($kept['contract_item_id'] ?? 0) === $catalogId)) {
                unset($keptRows[$id]); // one engine result per kept row; the rest are listed with engine quantity 0
                return $kept;
            }
        }
        return null;
    }

    /**
     * One kept row against the engine's value — hand-edited (M3) or, R-04 (owner decision 1, B2), decided by a person
     * (`kept_by` = manual / reviewed): row id, item, the kept quantity / prices, the engine's, and whether they differ
     * (quantity 3 dp, prices 2 dp). `year_realigned` = what a contract-year change re-coded / re-priced on the row (ق-و):
     * {from_code, from_contractor, from_consultant}, else null.
     *
     * @param array<string, mixed> $kept
     * @param array{from_code:string, from_contractor:?float, from_consultant:?float}|null $realigned
     * @return array{row_id:int, item_code:string, kept_by:string, quantity:float, engine_quantity:float, contractor:?float, engine_contractor:?float, consultant:?float, engine_consultant:?float, differs:bool, year_realigned:?array}
     */
    private static function manualKeptLine(array $kept, float $engineQty, ?float $engineC, ?float $engineS, ?array $realigned = null): array
    {
        $p = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
        $q = round((float)$kept['quantity'], 3);
        $eq = round($engineQty, 3);
        return [
            'row_id' => (int)$kept['id'], 'item_code' => (string)$kept['item_code'], 'kept_by' => (string)($kept['kept_by'] ?? 'manual'),
            'quantity' => $q, 'engine_quantity' => $eq,
            'contractor' => $p($kept['contractor_unit_price']), 'engine_contractor' => $engineC,
            'consultant' => $p($kept['consultant_unit_price']), 'engine_consultant' => $engineS,
            'differs' => abs($q - $eq) > 0.0005 || $p($kept['contractor_unit_price']) !== $engineC || $p($kept['consultant_unit_price']) !== $engineS,
            'year_realigned' => $realigned,
        ];
    }

    /**
     * ق-و (owner: «سنة العقد بتحدد الكود والسعر، والتعديل اليدوي بيحدد الكمية بس»): a kept row (hand-edited or decided)
     * whose code / prices belong to the other contract year — the year it was generated for (derived_from `year`) is not
     * the order's year now, or (a legacy row without derived_from) its code is not the code of the order's year — and whose
     * code or prices differ from the engine's item of the order's year. Pure.
     *
     * @param array<string, mixed> $kept
     * @param array<string, mixed> $resolved PricingService::resolveItemForOrder result
     */
    public static function keptYearRealign(array $kept, int $priceYear, array $resolved): bool
    {
        $p = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
        $df = json_decode((string)($kept['derived_from'] ?? ''), true);
        $rowYear = is_array($df) && isset($df['year']) ? (int)$df['year'] : null;
        $target = (string)($resolved['target_code'] ?? '');
        if ($target === '') {
            return false;
        }
        $otherYear = $rowYear !== null ? $rowYear !== $priceYear : (string)$kept['item_code'] !== $target;
        return $otherYear && ((string)$kept['item_code'] !== $target
            || $p($kept['contractor_unit_price'] ?? null) !== $p($resolved['contractor_price'] ?? null)
            || $p($kept['consultant_unit_price'] ?? null) !== $p($resolved['consultant_price'] ?? null));
    }

    /**
     * ق-و: re-codes / re-prices one kept row to the engine's item of the order's contract year (catalog link, code,
     * description, unit, both unit prices + line totals, derived_from year); the quantity and the review stay. One audit
     * event data.boq_year_realigned (before / after). Runs inside the caller's transaction (calculateAndSyncBoq).
     *
     * @param array<string, mixed> $kept
     * @param array<string, mixed> $resolved
     * @return array{0: array<string, mixed>, 1: array{from_code:string, from_contractor:?float, from_consultant:?float}}
     */
    private function realignKeptRow(int $workOrderId, array $kept, array $resolved, int $priceYear, int $userId, ?string $migration): array
    {
        $p2 = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
        $from = ['from_code' => (string)$kept['item_code'], 'from_contractor' => $p2($kept['contractor_unit_price']), 'from_consultant' => $p2($kept['consultant_unit_price'])];
        $qty = (float)$kept['quantity'];
        $cP = $resolved['contractor_price'] === null ? null : (float)$resolved['contractor_price'];
        $sP = $resolved['consultant_price'] === null ? null : (float)$resolved['consultant_price'];
        $this->pdo->prepare('UPDATE wo_boq_items SET contract_item_id = :ci, item_code = :code, description = :d, unit = :u,
                contractor_unit_price = :cp, consultant_unit_price = :sp, contractor_line_total = :ct, consultant_line_total = :st
            WHERE id = :id AND work_order_id = :wo')
            ->execute([
                ':ci'   => $resolved['catalog_id'] === null ? null : (int)$resolved['catalog_id'],
                ':code' => (string)$resolved['target_code'],
                ':d'    => (string)($resolved['description'] ?? $kept['description'] ?? ''),
                ':u'    => (string)($resolved['unit'] ?? $kept['unit'] ?? 'M'),
                ':cp'   => $cP,
                ':sp'   => $sP,
                ':ct'   => CalculationEngine::computeLineTotal($qty, $cP) ?? 0.0,
                ':st'   => CalculationEngine::computeLineTotal($qty, $sP) ?? 0.0,
                ':id'   => (int)$kept['id'],
                ':wo'   => $workOrderId,
            ]);
        $df = json_decode((string)($kept['derived_from'] ?? ''), true);
        if (is_array($df)) {
            $df['year'] = $priceYear;
            $this->boqRepo->setDerivedFrom($workOrderId, (int)$kept['id'], (string)json_encode($df, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        }
        $keptBy = ($kept['kept_by'] ?? 'manual') === 'reviewed' ? 'متراجع' : 'يدوي';
        (new AuditLogger($this->pdo))->log($workOrderId, 'data.boq_year_realigned', $migration === null ? $userId : null, 'system',
            ['row_id' => (int)$kept['id'], 'item_code' => $from['from_code'], 'contractor_unit_price' => $from['from_contractor'], 'consultant_unit_price' => $from['from_consultant'], 'quantity' => round($qty, 3)],
            ['row_id' => (int)$kept['id'], 'item_code' => (string)$resolved['target_code'], 'contractor_unit_price' => $p2($cP), 'consultant_unit_price' => $p2($sP), 'quantity' => round($qty, 3), 'price_year' => $priceYear],
            'ق-و' . ($migration !== null ? " / migration {$migration}" : '') . " — سنة العقد ({$priceYear}) بتحدد الكود والسعر، والكمية ({$keptBy}) بتفضل");
        $kept['item_code'] = (string)$resolved['target_code'];
        $kept['contract_item_id'] = $resolved['catalog_id'];
        $kept['contractor_unit_price'] = $cP;
        $kept['consultant_unit_price'] = $sP;
        return [$kept, $from];
    }

    /**
     * RN-050 (scripts/recalc_all.php): what calculateAndSyncBoq WOULD generate for the order, compared with the generated
     * rows it has now — read only (nothing written). Rows compared by item code, quantity (3 dp), contractor / consultant
     * unit price (2 dp) and source_ref (rule tags). `differs` = a sync would change the order's generated BOQ rows; when it
     * is false a sync would only replace the rows by identical ones (new ids), so a recalculation skips it.
     *
     * Hand-edited generated rows (M3, BoqRepository::manualEditedRowIds) and, R-04 (owner decision 1 on plan B2), the
     * generated rows a person decided (isHumanDecidedBoqRow) are left out of both lists and returned in `manual` against
     * the engine's value (never rewritten; `kept_by` = manual / reviewed). A kept row a contract-year change would re-code
     * / re-price (ق-و, keptYearRealign) makes `differs` true, so a recalculation runs the sync that realigns it.
     *
     * @return array{differs: bool, planned: list<array{item_code:string, quantity:float, contractor:?float, consultant:?float, source_ref:string}>, current: list<array{item_code:string, quantity:float, contractor:?float, consultant:?float, source_ref:string}>, manual: list<array<string, mixed>>}
     */
    public function boqSyncPlan(int $workOrderId): array
    {
        $rows = $this->listTrenchRows($workOrderId);
        $orderStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
        $orderStmt->execute([':id' => $workOrderId]);
        $order = $orderStmt->fetch() ?: ['contract_no' => '', 'price_year' => 2026];
        $price = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
        // the consultant unit price has 4 decimals (migration 038: 12 % / 8 % of a % item, 0.0084): compared at 4 dp, as written
        $price4 = static fn($v): ?float => $v === null ? null : round((float)$v, 4);
        // M3: hand-edited generated rows stay as they are — out of the comparison, listed against the engine in `manual`;
        // R-04 (owner decision 1, B2): so do the rows a person decided (isHumanDecidedBoqRow)
        $manualIds = array_flip($this->boqRepo->manualEditedRowIds($workOrderId));
        $planned = [];
        $priceYear = CatalogRepository::detectPriceYear($order);
        if ($rows !== []) {
            $pricing = new PricingService($this->catalogRepo);
            $rowsById = [];
            foreach ($rows as $r) {
                $rowsById[(int)$r['id']] = $r;
            }
            $ownerRemoved = $this->ownerRemovedItems($workOrderId, $rowsById); // decision D-173: not planned again
            foreach (self::accumulateBoxes($this->listTrenchBoxes($workOrderId), $priceYear, self::accumulate($this->withMillingByOther($workOrderId, self::dedupeAutoRows($rows)['rows']), $priceYear)) as $code => $info) {
                $resolved = $pricing->resolveItemForOrder((string)$code, $order, "بند عقد موحد {$code}", 'M');
                if (isset($ownerRemoved[(string)$resolved['target_code']])) {
                    continue;
                }
                $planned[] = [
                    'item_code'  => (string)$resolved['target_code'],
                    'quantity'   => round((float)$info['qty'], 3),
                    'contractor' => $price($resolved['contractor_price']),
                    'consultant' => $price4($resolved['consultant_price']),
                    'source_ref' => self::TRENCH_ROWS_SOURCE_REF . ' ' . implode(',', $info['rules']),
                    'engine_code' => (string)$code,
                    'catalog_id' => $resolved['catalog_id'] === null ? null : (int)$resolved['catalog_id'],
                    'resolved' => $resolved,
                ];
            }
        }
        $curStmt = $this->pdo->prepare("SELECT * FROM wo_boq_items WHERE work_order_id = :wo_id AND source = 'rules' AND source_ref LIKE :pfx ORDER BY id");
        $curStmt->execute([':wo_id' => $workOrderId, ':pfx' => self::TRENCH_ROWS_SOURCE_REF . '%']);
        $current = [];
        $keptRows = [];
        foreach ($curStmt->fetchAll() as $c) {
            if (isset($manualIds[(int)$c['id']]) || self::isHumanDecidedBoqRow($c)) {
                $keptRows[(int)$c['id']] = $c + ['kept_by' => isset($manualIds[(int)$c['id']]) ? 'manual' : 'reviewed'];
                continue;
            }
            $current[] = [
                'item_code'  => (string)$c['item_code'],
                'quantity'   => round((float)$c['quantity'], 3),
                'contractor' => $price($c['contractor_unit_price']),
                'consultant' => $price4($c['consultant_unit_price']),
                'source_ref' => (string)$c['source_ref'],
            ];
        }
        $sig = static function (array $list): array {
            $s = array_map(static fn(array $r): string => json_encode([$r['item_code'], sprintf('%.3f', $r['quantity']),
                $r['contractor'] === null ? null : sprintf('%.2f', $r['contractor']), $r['consultant'] === null ? null : sprintf('%.4f', $r['consultant']), $r['source_ref']], JSON_UNESCAPED_UNICODE), $list);
            sort($s);
            return $s;
        };
        $manual = [];
        $realignPending = false;
        // ق-و: the kept rows a contract-year change already re-coded / re-priced (audit data.boq_year_realigned, the latest
        // one per row) stay listed with what they were, so V-47 keeps warning after the sync
        $realignedBefore = [];
        if ($keptRows !== []) {
            $evStmt = $this->pdo->prepare("SELECT before_json FROM audit_events WHERE work_order_id = :wo AND event_type = 'data.boq_year_realigned' ORDER BY id");
            $evStmt->execute([':wo' => $workOrderId]);
            foreach ($evStmt->fetchAll(PDO::FETCH_COLUMN) as $bj) {
                $b = json_decode((string)$bj, true);
                if (is_array($b) && isset($b['row_id'], $keptRows[(int)$b['row_id']])) {
                    $realignedBefore[(int)$b['row_id']] = ['from_code' => (string)($b['item_code'] ?? ''),
                        'from_contractor' => $b['contractor_unit_price'] ?? null, 'from_consultant' => $b['consultant_unit_price'] ?? null];
                }
            }
        }
        foreach ($planned as $k => $pl) {
            $kept = self::keptRowFor($keptRows, $pl['item_code'], $pl['engine_code'], $pl['catalog_id']);
            if ($kept !== null) {
                $manual[] = self::manualKeptLine($kept, $pl['quantity'], $pl['contractor'], $pl['consultant'], $realignedBefore[(int)$kept['id']] ?? null);
                $realignPending = $realignPending || self::keptYearRealign($kept, $priceYear, $pl['resolved']);
                unset($planned[$k]);
            }
        }
        $planned = array_values(array_map(static function (array $pl): array {
            unset($pl['resolved']);
            return $pl;
        }, $planned));
        $reported = array_flip(array_column($manual, 'row_id'));
        foreach ($keptRows as $kept) {
            if (!isset($reported[(int)$kept['id']])) {
                $manual[] = self::manualKeptLine($kept, 0.0, null, null);
            }
        }
        // no trench rows → calculateAndSyncBoq does nothing (never removes rows), so there is nothing to differ
        return ['differs' => $rows !== [] && ($sig($planned) !== $sig($current) || $realignPending), 'planned' => $planned, 'current' => $current, 'manual' => $manual];
    }

    /**
     * The trench rows a generated row was computed from, as stored in wo_boq_items.derived_from (JSON): price year, rule
     * tags, and per trench row id its contributed quantity + content fingerprint (fpHash).
     *
     * @param array{qty:float, rules:list<string>, formulas:list<string>, contributors:array<int, float>} $info one accumulate() entry
     * @param array<int, array<string, mixed>> $rowsById the order's trench rows by id
     */
    public static function derivedFromJson(array $info, array $rowsById, int $priceYear): string
    {
        $rows = [];
        foreach ($info['contributors'] as $tid => $q) {
            $rows[(string)$tid] = ['q' => (float)$q, 'fp' => isset($rowsById[(int)$tid]) ? self::fpHash($rowsById[(int)$tid]) : ''];
        }
        return (string)json_encode(['v' => 1, 'year' => $priceYear, 'rules' => array_values($info['rules']), 'rows' => $rows], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** Short content hash of a trench row (rowFingerprint): a changed row (layer, soil, cables, length, widths, tile) differs. */
    public static function fpHash(array $r): string
    {
        return substr(md5(self::rowFingerprint($r)), 0, 12);
    }

    /** Rule tags of a generated row, from its source_ref («توليد آلي بقواعد الحفريات R-04,R-05»), sorted. */
    public static function ruleTagsOf(array $row): array
    {
        $tags = array_values(array_filter(array_map('trim', explode(',', trim(substr((string)($row['source_ref'] ?? ''), strlen(self::TRENCH_ROWS_SOURCE_REF)))))));
        sort($tags);
        return $tags;
    }

    /**
     * Where a generated row (live row or archived row_json) came from: its stored derived_from (migration 013 onward),
     * else — legacy row, notes only — rebuilt from the trench rows as they stood when the row was created (rows created
     * by then that are still there + rows archived after it, by id, with and without the P0-1 dedupe the engine may not
     * have had then, «صف N» = position).
     * The rebuild is accepted only when the CURRENT rules reproduce the row exactly from those rows (same item, rule tags
     * and quantity, under the order's price year or else the other contract year) and every «صف N» of its notes is one
     * of the contributing rows (all of them when the notes are not truncated). null = unknown → no inheritance.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $order
     * @return array{year:int, rules:list<string>, rows:array<int, array{q:float, fp:string}>, via:string, positions?:list<int>}|null
     */
    public function rowSource(int $workOrderId, array $row, array $order): ?array
    {
        $stored = trim((string)($row['derived_from'] ?? ''));
        if ($stored !== '') {
            $d = json_decode($stored, true);
            if (is_array($d) && isset($d['year'], $d['rules'], $d['rows']) && is_array($d['rows']) && $d['rows'] !== []) {
                $rows = [];
                foreach ($d['rows'] as $tid => $v) {
                    $rows[(int)$tid] = ['q' => (float)($v['q'] ?? 0), 'fp' => (string)($v['fp'] ?? '')];
                }
                $rules = array_values(array_map('strval', (array)$d['rules']));
                sort($rules);
                return ['year' => (int)$d['year'], 'rules' => $rules, 'rows' => $rows, 'via' => 'derived_from'];
            }
            return null;
        }
        $at = (string)($row['created_at'] ?? '');
        $item = (string)($row['item_code'] ?? '');
        if ($at === '' || $item === '') {
            return null;
        }
        $hist = [];
        $cur = $this->pdo->prepare('SELECT * FROM wo_trench_rows WHERE work_order_id = :wo AND created_at <= :t');
        $cur->execute([':wo' => $workOrderId, ':t' => $at]);
        foreach ($cur->fetchAll() as $r) {
            $hist[(int)$r['id']] = $r;
        }
        if ((new RowArchive($this->pdo))->isReady('wo_trench_rows')) {
            $arc = $this->pdo->prepare('SELECT row_json FROM wo_trench_rows_archive WHERE work_order_id = :wo AND archived_at > :t ORDER BY id');
            $arc->execute([':wo' => $workOrderId, ':t' => $at]);
            foreach ($arc->fetchAll(PDO::FETCH_COLUMN) as $json) {
                $r = json_decode((string)$json, true);
                if (is_array($r) && isset($r['id']) && (string)($r['created_at'] ?? '9999') <= $at && !isset($hist[(int)$r['id']])) {
                    $hist[(int)$r['id']] = $r;
                }
            }
        }
        if ($hist === []) {
            return null;
        }
        ksort($hist);
        $hist = array_values($hist);
        $positionOf = [];
        foreach ($hist as $i => $r) {
            $positionOf[(int)$r['id']] = $i + 1;
        }
        // as the engine runs now (P0-1 dedupe) and as it ran before P0-1 (repeated sketch rows summed — e.g. order 172's
        // rows generated 10:20 counted the duplicate rows 349–351); the quantity + «صف N» check picks the one that matches
        $histById = [];
        foreach ($hist as $h) {
            $histById[(int)$h['id']] = $h;
        }
        $notes = (string)($row['notes'] ?? '');
        preg_match_all('/صف (\d+)/u', $notes, $m);
        $noted = array_values(array_unique(array_map('intval', $m[1])));
        sort($noted);
        // notes = "[tags] " + the formula summary cut at 460 chars (calculateAndSyncBoq; an inherited row also has the
        // «مؤكد بالمرجع …» marker before it) — measure the summary only
        $prefix = preg_match('/^.*?\[[^\]]*\] /u', $notes, $pm) === 1 ? $pm[0] : '';
        $truncated = mb_strlen($notes) - mb_strlen($prefix) >= 460;
        $tags = self::ruleTagsOf($row);
        $year = CatalogRepository::detectPriceYear($order);
        $tries = [];
        foreach ([self::dedupeAutoRows($hist)['rows'], $hist] as $set) {
            foreach ([$year, $year === 2021 ? 2026 : 2021] as $y) {
                $tries[] = [$set, $y];
            }
        }
        foreach ($tries as [$set, $y]) {
            foreach (self::accumulate($set, $y) as $ecode => $info) {
                $rules = $info['rules'];
                sort($rules);
                if (abs((float)$info['qty'] - (float)($row['quantity'] ?? 0)) >= 0.0005 || $rules !== $tags
                    || ((string)$ecode !== $item && $this->targetCodeFor((string)$ecode, $order) !== $item)) {
                    continue;
                }
                $positions = array_map(static fn($tid) => $positionOf[(int)$tid] ?? 0, array_keys($info['contributors']));
                sort($positions);
                if ($noted === [] || array_diff($noted, $positions) !== [] || (!$truncated && $noted !== $positions)) {
                    continue;
                }
                $rows = [];
                foreach ($info['contributors'] as $tid => $q) {
                    $rows[(int)$tid] = ['q' => (float)$q, 'fp' => isset($histById[(int)$tid]) ? self::fpHash($histById[(int)$tid]) : ''];
                }
                return ['year' => $y, 'rules' => $rules, 'rows' => $rows, 'via' => 'notes', 'positions' => $positions];
            }
        }
        return null;
    }

    /** Item code a SEC engine code takes in the order's contract year (PricingService), cached per contract. */
    private function targetCodeFor(string $code, array $order): string
    {
        $key = $code . '|' . trim((string)($order['contract_no'] ?? '')) . '|' . (string)($order['price_year'] ?? '');
        if (!isset($this->targetCodeCache[$key])) {
            $this->targetCodeCache[$key] = (string)(new PricingService($this->catalogRepo))->resolveItemForOrder($code, $order)['target_code'];
        }
        return $this->targetCodeCache[$key];
    }

    /** @var array<string, string> */
    private array $targetCodeCache = [];

    /**
     * RN-016 item 3 (reviewer rule, binding): a row regenerated from the SAME source and the SAME rule inherits the human
     * review of the row it replaces — note «مؤكد بالمرجع: موروث من صف #<old id>». User confirmation is needed only when
     * the source or the rule changed. Inherits when ALL hold:
     *  - the old row is user_reviewed, same item (caller pairs by item code) and the same rule tags;
     *  - its source is known (rowSource: stored derived_from, or a legacy row rebuilt and reproduced exactly);
     *  - the new row's trench rows ⊆ the old row's, and every dropped one is archived (wo_trench_rows_archive) and gone —
     *    i.e. the quantity changed only because duplicate / wrong trench rows were removed;
     *  - every kept trench row is unchanged (fingerprint) and the current rule still gives it the old quantity under the
     *    old price year (a different result = the rule changed → no inheritance);
     *  - the old row was not edited by hand: its quantity = the sum of its trench rows' quantities;
     *  - prices: same year → the same unit prices; a different year only when the order header is the official OLAP one
     *    (work_orders.header_source = 'olap') and the old prices are catalog prices (old year, or the new year when the
     *    year correction already repriced the row) — the price / SAR-base change then comes from the corrected contract
     *    year, recorded in the note «(أساس الأسعار بسنة عقد الأمر <year>)».
     *
     * @param array<string, mixed> $old the replaced row
     * @param array{year:int, rules:list<string>, rows:array<int, array{q:float, fp:string}>, via:string}|null $oldSrc rowSource($old)
     * @param array{qty:float, rules:list<string>, formulas:list<string>, contributors:array<int, float>} $new accumulate() entry of the new row
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $currentById the order's current trench rows by id
     * @return array{inherit:bool, reason:string, marker:string, dropped:list<int>}
     */
    public function reviewInheritance(int $workOrderId, array $old, ?array $oldSrc, string $engineCode, array $new, int $newYear, array $order, array $currentById, ?float $newContractorPrice, ?float $newConsultantPrice): array
    {
        $no = static fn(string $why): array => ['inherit' => false, 'reason' => $why, 'marker' => '', 'dropped' => []];
        $oldId = (int)($old['id'] ?? 0);
        if ((string)($old['verification_state'] ?? '') !== 'user_reviewed') {
            return $no('الصف القديم مش مراجع من المستخدم');
        }
        $oldTags = self::ruleTagsOf($old);
        $newTags = array_values($new['rules']);
        sort($newTags);
        if ($oldTags !== $newTags) {
            return $no('القاعدة اتغيرت (' . implode(',', $oldTags) . ' ← ' . implode(',', $newTags) . ')');
        }
        if ($oldSrc === null) {
            return $no('مصدر الصف القديم مش معروف: صفوف الحفر وقت توليده ما بتطلعش نفس الكمية بالقواعد الحالية');
        }
        // a stored derived_from survives a manual edit (updateItem): the old row must still carry the quantity its trench
        // rows gave it, else the user changed it by hand and that decision is not the engine's to inherit
        $srcSum = round(array_sum(array_map(static fn(array $r): float => (float)$r['q'], $oldSrc['rows'])), 3);
        if (abs((float)($old['quantity'] ?? 0) - $srcSum) >= 0.0005) {
            return $no('الصف القديم اتعدل يدوياً: كميته (' . round((float)($old['quantity'] ?? 0), 3) . ") ≠ مجموع صفوف الحفر ({$srcSum})");
        }
        $oldIds = array_map('intval', array_keys($oldSrc['rows']));
        $newIds = array_map('intval', array_keys($new['contributors']));
        $added = array_values(array_diff($newIds, $oldIds));
        if ($added !== []) {
            return $no('صف حفر جديد بيساهم في الكمية: #' . implode('، #', $added));
        }
        $dropped = array_values(array_diff($oldIds, $newIds));
        sort($dropped);
        $archiver = new RowArchive($this->pdo);
        foreach ($dropped as $tid) {
            if (isset($currentById[$tid])) {
                return $no("صف الحفر #{$tid} لسه موجود لكن ما بقاش بيساهم في البند (القاعدة أو السنة غيّرت نتيجته)");
            }
            $arch = $archiver->lastArchive('wo_trench_rows', $tid, $workOrderId);
            if ($arch === null) {
                return $no("صف الحفر #{$tid} اتشال من غير أرشفة");
            }
            // RN-043 §3 (conservative, no guessing): a row a USER archived (UI delete: archived_by set, no migration) is a
            // human decision on the quantity — the review is not inherited. Only system archives (a migration / import
            // run, or an automatically confirmed duplicate) keep it.
            if ($arch['archived_by'] !== null && $arch['migration'] === null) {
                return $no("صف الحفر #{$tid} اتأرشف بإيد المستخدم — راجع الكمية الجديدة");
            }
        }
        $oldYear = (int)$oldSrc['year'];
        foreach ($newIds as $tid) {
            $cur = $currentById[$tid] ?? null;
            $was = $oldSrc['rows'][$tid];
            if ($cur === null || self::fpHash($cur) !== (string)$was['fp']) {
                return $no("صف الحفر #{$tid} اتغير بعد توليد الصف القديم");
            }
            $again = (float)(self::accumulate([$cur], $oldYear)[$engineCode]['contributors'][$tid] ?? 0.0);
            if (abs($again - (float)$was['q']) >= 0.0005) {
                return $no("نتيجة القاعدة لصف الحفر #{$tid} اتغيرت (" . $was['q'] . ' ← ' . $again . " بسنة {$oldYear})");
            }
        }
        $yearNote = '';
        if ($oldYear !== $newYear) {
            if ((string)($order['header_source'] ?? '') !== 'olap') {
                return $no("سنة الأسعار اتغيرت ({$oldYear} ← {$newYear}) من غير رأس أمر رسمي من أولاب");
            }
            // the old row's prices must be catalog prices — of its own (old) year, or of the corrected contract year when
            // the year correction (migration 010) already repriced it — never a hand-entered price
            $p = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
            $oldC = $p($old['contractor_unit_price'] ?? null);
            $oldS = $p($old['consultant_unit_price'] ?? null);
            $was = (new PricingService($this->catalogRepo))->resolveItemForOrder($engineCode, ['contract_no' => '', 'price_year' => $oldYear]);
            $isCatalog = ($was['found'] && $oldC === $p($was['contractor_price']) && $oldS === $p($was['consultant_price']))
                || ($oldC === $newContractorPrice && $oldS === $newConsultantPrice);
            if (!$isCatalog) {
                return $no("سعر الصف القديم اتعدل يدوياً: ({$oldC} / {$oldS}) مش سعر الكتالوج لسنة {$oldYear} ولا لسنة {$newYear}");
            }
            $yearNote = " (أساس الأسعار بسنة عقد الأمر {$newYear})";
        } else {
            $p = static fn($v): ?float => $v === null ? null : round((float)$v, 2);
            if ($p($old['contractor_unit_price'] ?? null) !== $newContractorPrice || $p($old['consultant_unit_price'] ?? null) !== $newConsultantPrice) {
                return $no('سعر البند اتغير في نفس سنة الأسعار');
            }
        }
        $why = $dropped === [] ? 'نفس صفوف الحفر' : 'اتشالت صفوف حفر مؤرشفة #' . implode('، #', $dropped);
        return [
            'inherit' => true,
            'reason'  => $why . $yearNote,
            'marker'  => "مؤكد بالمرجع: موروث من صف #{$oldId} — نفس المصدر (صفوف الحفر) ونفس القاعدة " . implode(',', $newTags) . '؛ ' . $why . $yearNote,
            'dropped' => $dropped,
        ];
    }

    /**
     * R-04..R-11 quantities per SEC item code from trench rows, with the exact formula lines and, per code, the quantity
     * each trench row (by id) contributes. Row numbers in the formulas («صف N») = array key + 1, so pass the rows keyed
     * by their position in the trench table (dedupeAutoRows keeps the keys). Pure (no database): used by
     * calculateAndSyncBoq, by the review-inheritance check and by migration 013.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array{qty:float, rules:list<string>, formulas:list<string>, contributors:array<int, float>}>
     */
    public static function accumulate(array $rows, int $priceYear): array
    {
        $acc = [];
        $push = static function (int $tid, string $code, float $qty, string $rule, string $formula) use (&$acc): void {
            if ($qty <= 0) {
                return;
            }
            if (!isset($acc[$code])) {
                $acc[$code] = ['qty' => 0.0, 'rules' => [], 'formulas' => [], 'contributors' => []];
            }
            $acc[$code]['qty'] = round($acc[$code]['qty'] + $qty, 3);
            if (!in_array($rule, $acc[$code]['rules'], true)) {
                $acc[$code]['rules'][] = $rule;
            }
            $acc[$code]['formulas'][] = $formula;
            $acc[$code]['contributors'][$tid] = round(($acc[$code]['contributors'][$tid] ?? 0.0) + $qty, 3);
        };

        foreach ($rows as $idx => $r) {
            if (self::isCalcExcluded($r) || self::isPullRow($r)) { // migration 015: a row the user has not included yet never counts;
                continue;                                          // batch 34: a pull row never (no excavation, no BOQ item)
            }
            $rowNum = $idx + 1;
            $tid    = (int)($r['id'] ?? 0);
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
            $isMain       = ($layer === 'إسفلتي رئيسي / فرعي') && !self::streetClassPending($r); // M-C: no class, no milling
            $isAlley      = ($layer === 'إسفلتي ممرات');
            $isTile       = self::isTileLayer($layer);
            // batch 25 (L-01 closed, قرار المنسّق 2026-12-10): a segment whose milling another agency did (a manual 306010006
            // line naming it, with its evidence document — millingByOtherRowIds) gets no 306010004 / 306010005 of its own
            $millByOther  = !empty($r['milling_by_other']);
            $isConcrete   = ($layer === 'صبات' || $soil === 'صبة خرسانية');
            $useBackfill  = self::isBackfillSoil($soil);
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
                $push($tid, '301030001', $handVol, 'R-09', "R-09 · صف {$rowNum}: حفر يدوي (0.65×{$wLv} + 0.80×{$wMv}) × {$len} = {$handVol} م3");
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
                    $push($tid, $lvCode, $len, 'R-04', "R-04 · صف {$rowNum}: {$layer} / {$soil} — منخفض ({$lv} كابل) × {$len} م");

                    // §9-4: Extra cubic meters for LV >= 5 cables: 0.065 × (lv - 4) × len
                    if ($lv >= 5) {
                        $extraLvM3 = round(0.065 * ($lv - 4) * $len, 3);
                        $extraM3Total = round($extraM3Total + $extraLvM3, 3);
                        $cubCode = $surfaceGroup === 'asphalt' ? '301010304' : ($surfaceGroup === 'alley' ? '301010302' : '301010301');
                        $push($tid, $cubCode, $extraLvM3, 'R-05', "R-05 · صف {$rowNum}: حفر تكعيبي LV ({$lv}-4) × 0.065 × {$len} = {$extraLvM3} م3");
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
                    $push($tid, $mvCode, $len, 'R-04', "R-04 · صف {$rowNum}: {$layer} / {$soil} — متوسط ({$mvCapped} كابل) × {$len} م");

                    // §9-4: Extra cubic meters for MV >= 5 cables: 0.24 × (mv - 4) × len
                    if ($mv >= 5) {
                        $extraMvM3 = round(0.24 * ($mv - 4) * $len, 3);
                        $extraM3Total = round($extraM3Total + $extraMvM3, 3);
                        $cubCode = $surfaceGroup === 'asphalt' ? '301010304' : ($surfaceGroup === 'alley' ? '301010302' : '301010301');
                        $push($tid, $cubCode, $extraMvM3, 'R-05', "R-05 · صف {$rowNum}: حفر تكعيبي MV ({$mv}-4) × 0.24 × {$len} = {$extraMvM3} م3");
                    }
                }
            }

            // §9-3: Asphalt Reinstatement, Main/Protected Milling & Paver Surcharge
            if ($isMainOrProt && !$isConcrete) {
                $asphaltArea = round($trenchWidth * $len, 2);
                $push($tid, '306010001', $asphaltArea, 'R-06', "R-06 · صف {$rowNum}: إعادة سفلتة عرض {$trenchWidth} × طول {$len} = {$asphaltArea} م2");

                if ($millByOther) {
                    // no milling line: 306010006 (manual, evidence document) bills this segment's milling — never twice
                } elseif ($isMain && $trenchWidth < 1.0) {
                    $mainMill = round((1.0 - $trenchWidth) * $len, 2);
                    $push($tid, '306010004', $mainMill, 'R-07', "R-07 · صف {$rowNum}: كشط رئيسي/فرعي (1 − {$trenchWidth}) × {$len} = {$mainMill} م2");
                } elseif ($isProtected && $pWidth > 1.0 && self::protectedMilling($pWidth, $trenchWidth, $len) > 0) {
                    $protMill = self::protectedMilling($pWidth, $trenchWidth, $len);
                    $millCode = $priceYear === 2021 ? '306010004' : '306010005';
                    $push($tid, $millCode, $protMill, 'R-07', "R-07 · صف {$rowNum}: كشط مصان ({$pWidth} − {$trenchWidth}) × {$len} = {$protMill} م2");
                }

                // Paver (الفرادة 306010003) on «إسفلتي رئيسي / فرعي» AND «إسفلتي مصان» when use_paver = 1 and width > 1 m,
                // area (w − 1) × L — owner decision 2026-12-11 («Yes, follow the template», ultra's session; CONFLICTS_LEDGER
                // L-41): the 2026 template row 50, spec CLAUDE_INTEGRATION_PROMPT.md §3, docs/drawing_symbols_guide_v2_2026-12-10.md:71.
                // It replaces OR-32's «protected only» (owner 2026-11-23, HORUS alameen/engine.py:159-165). A concrete-slab
                // soil is already excluded above; the milling lines above are unchanged. Owner's clarification 2026-12-11 (coordinator's
                // session): «الفرادة بيتم استخدامها لاي نوع as» — every asphalt (AS) type, main / secondary and protected alike. The
                // reader (OcrService::surfaceTrenchFields) infers use_paver only from a protected-street width (that width makes the
                // row «مصان»), so a main / secondary row gets paver only from a source (a «فرادة = نعم» cell in the package) or
                // from the employee — no default. Batch 35 review: a segment whose street class is still pending (D-18,
                // streetClassPending) gets no paver, the same as its milling — $isMain is false for it. Batch 35 (coordinator
                // after L-41, migration 090): on «رئيسي / فرعي» only a sourced paver bills — paverSourced (paver_source =
                // drawing / template / user); the reader's automatic mark or no known source bills nothing; «مصان» unchanged
                // (golden #74 306010003 = 896.25).
                if ($paver && $trenchWidth > 1.0 && ($isProtected || ($isMain && self::paverSourced($r)))) {
                    $paverArea = round(($trenchWidth - 1.0) * $len, 2);
                    $push($tid, '306010003', $paverArea, 'R-07', "R-07 · صف {$rowNum}: فرادة عرض>1م ({$trenchWidth} − 1) × {$len} = {$paverArea} م2");
                }
            } elseif ($isAlley && $priceYear === 2021) {
                $alleyArea = round($trenchWidth * $len, 2);
                $push($tid, '306020008', $alleyArea, 'R-06', "R-06 · صف {$rowNum}: إعادة إسفلت ممرات (عقد 2021) {$trenchWidth} × {$len} = {$alleyArea} م2");
            } elseif ($isConcrete) {
                $concArea = round($trenchWidth * $len, 2);
                $push($tid, '306020009', $concArea, 'R-06', "R-06 · صف {$rowNum}: إعادة صبة خرسانية {$trenchWidth} × {$len} = {$concArea} م2");
            }

            // §9-5: Percentage Surcharge Items (quantity = SAR base amount, NOT meters!)
            if (!$isManual) {
                $baseSar = round(($lvLinearRate + $mvLinearRate) * $len + ($extraM3Total * $rates['m3']), 2);
                if ($isRocky && $baseSar > 0) {
                    $push($tid, '301010307', $baseSar, 'R-09', "R-09 · صف {$rowNum}: أساس النسبة الصخرية = ({$lvLinearRate}+{$mvLinearRate})×{$len} + {$extraM3Total}×{$rates['m3']} = {$baseSar} ر.س");
                } elseif (($isTile && $useBackfill) || $isConcrete) {
                    $earthRates = self::surchargeRates($priceYear, 'earth');
                    $eLvRate = $lv > 0 ? ($lv >= 4 ? $earthRates['lv4p'] : $earthRates['lv13']) : 0.0;
                    $eMvRate = $mv > 0 ? match (min(4, $mv)) { 1 => $earthRates['mv1'], 2 => $earthRates['mv2'], 3 => $earthRates['mv3'], default => $earthRates['mv4p'] } : 0.0;
                    $tileBaseSar = round(($eLvRate + $eMvRate) * $len + ($extraM3Total * $earthRates['m3']), 2);
                    if ($tileBaseSar > 0) {
                        $push($tid, '301010308', $tileBaseSar, 'R-09', "R-09 · صف {$rowNum}: أساس نسبة البلاط/الصبة (أسعار ترابي {$priceYear}) = {$tileBaseSar} ر.س");
                    }
                }
            }

            // §9-6: Tile Reinstatement + Curbs (306020012 = trenchWidth per official model) — curbs only on a row whose
            // curbs flag is set (curbsBilled, migration 045; the approved certificates bill nothing on the others).
            // ق-ط (docs/owner_questions_from_refs_2026-12-09.md, type A): both only on a row whose soil is «باستخدام نواتج
            // الحفريه» ($useBackfill) — the official quantity models of both contracts: T21 «2021_نموذج حساب الكميات نسخة
            // 2025.xlsx» Sheet1 and T26 «2026_حساب كميات عقد 2026 النهائي.xlsx» «حساب الكميات»: J9 (tile width) =
            // IF(AND(A9="بلاط", B9="باستخدام نواتج الحفريه", H9>0), V9, ""), BO9 (306020003, K59) = J9×H9 (0 when J9 is
            // blank), BQ9 (306020012, K61 = BQ30 = Σ BQ9:BQ29) = IF(AND(A9="بلاط", B9="باستخدام نواتج الحفريه",
            // NOT(ISBLANK(K9)), N9="نعم"), J9, 0) — the trench width, never the length. A tile row on any other soil
            // bills neither (the visible note: RulesEngine T-06, HORUS ADR-059 §4 «لا يتغير رقم بصمت»).
            if ($tType !== '' && $isTile && $useBackfill) {
                $effTileW = $tWidth > 0 ? $tWidth : $trenchWidth;
                $tileArea = round($effTileW * $len, 2);
                $push($tid, $tType, $tileArea, 'R-11', "R-11 · صف {$rowNum}: إعادة بلاط عرض {$effTileW} × {$len} = {$tileArea} م2");
                if (self::curbsBilled($r)) {
                    $push($tid, '306020012', $trenchWidth, 'R-11', "R-11 · صف {$rowNum}: بردورات أرصفة (عرض الخندق {$trenchWidth} م حسب النموذج الرسمي)");
                }
            }
        }
        return $acc;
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
        // Rows the trench rules generated (R-04..R-11, calculateAndSyncBoq) belong to the trench engine: never adopted by an
        // answer nor archived as its duplicate — the next trench recalculation would regenerate them (mutual duplication).
        $trenchGenerated = static fn(array $r): bool => (string)($r['source'] ?? '') === 'rules'
            && str_starts_with((string)($r['source_ref'] ?? ''), self::TRENCH_ROWS_SOURCE_REF);
        $same = array_values(array_filter($rows, static fn(array $r): bool => (string)$r['item_code'] === $target
            && (string)($r['source_ref'] ?? '') !== $ref && !$otherQuestion($r) && !$trenchGenerated($r)));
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
            // review of #4 (batch 26): the engine's own trench line of the item (never adopted, above) already carries the
            // answer's quantity → the answer adds nothing (a second line = the same work billed twice, e.g. Q-05 «yes 57,336»
            // on 306010004). The same no-op as migration 011's re-run guard. A different quantity keeps the behaviour below.
            $trenchSame = array_values(array_filter($rows, static fn(array $r): bool => (string)$r['item_code'] === $target
                && $trenchGenerated($r) && !CalculationEngine::isExcludedFromTotal($r)));
            if ($trenchSame !== []) {
                $tSum = array_sum(array_map(static fn(array $r): float => (float)$r['quantity'], $trenchSame));
                $tOne = array_values(array_filter($trenchSame, static fn(array $r): bool => abs((float)$r['quantity'] - round($quantity, 3)) < 0.0005));
                if ($tOne !== [] || abs($tSum - round($quantity, 3)) < 0.0005) {
                    $tKeep = $tOne[0] ?? $trenchSame[0];
                    return $out('unchanged', "اتسجلت إجابة {$questionKey}؛ البند {$target} موجود في المقايسة من صفوف الحفر بنفس الكمية " . round($quantity, 3) . ' — ما اتضافش سطر تاني (من غير ازدواج).',
                        $target, (int)$tKeep['id'], $snap($tKeep), $snap($tKeep), true);
                }
            }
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

    /** Batch 36: the wo_decisions code of the employee's choice on a «راجع» surface — «V62:<doc>:<page>:<surface>:<M|T>». */
    public const SURFACE_CHOICE_PREFIX = 'V62:';

    public static function surfaceChoiceCode(int $docId, int $page, string $surface, string $choice): string
    {
        return self::SURFACE_CHOICE_PREFIX . $docId . ':' . $page . ':' . $surface . ':' . $choice;
    }

    /**
     * Batch 36 (coordinator 2026-12-11, option b): the employee's choices on the order's «راجع» surfaces — document id =>
     * «page:SURF» => M (the marks' sum) / T (the table); the latest choice of a surface holds. Read by RulesEngine (V-62),
     * the transfer of a drawing to the trench rows and the frame's choice line (OcrService::surfaceChoiceList).
     *
     * @return array<int, array<string, string>>
     */
    public function surfaceChoices(int $workOrderId): array
    {
        $st = $this->pdo->prepare('SELECT rule_code, decision_note FROM wo_decisions WHERE work_order_id = :wo AND rule_code LIKE :p ORDER BY id ASC');
        $st->execute([':wo' => $workOrderId, ':p' => self::SURFACE_CHOICE_PREFIX . '%']);
        return self::surfaceChoicesFromRows($st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Batch 36 (review M4): the two numbers the employee saw, at the end of the decision note. */
    public static function surfaceChoiceValues(float $marks, float $table): string
    {
        return ' · العلامات ' . round($marks, 3) . ' م · الجدول ' . round($table, 3) . ' م';
    }

    /**
     * Batch 36: surfaceChoicesFromCodes, each choice bound to the numbers of its note («M@70@72.5»): a later reading with
     * other numbers does not take the old click (OcrService::applySurfaceChoices) — the surface is «راجع» again.
     *
     * @param list<array<string, mixed>> $rows rule_code + decision_note, oldest first
     * @return array<int, array<string, string>>
     */
    public static function surfaceChoicesFromRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $bound = preg_match('/العلامات ([0-9.]+) م · الجدول ([0-9.]+) م$/u', (string)($r['decision_note'] ?? ''), $v) === 1
                ? '@' . $v[1] . '@' . $v[2] : '';
            foreach (self::surfaceChoicesFromCodes([(string)($r['rule_code'] ?? '')]) as $doc => $surfaces) {
                foreach ($surfaces as $key => $choice) {
                    $out[$doc][$key] = $choice . $bound;
                }
            }
        }
        return $out;
    }

    /**
     * Batch 36: the choices of a list of wo_decisions codes, oldest first (the latest of a surface holds) — document id =>
     * «page:SURF» => M / T; other codes are skipped.
     *
     * @param list<string> $codes
     * @return array<int, array<string, string>>
     */
    public static function surfaceChoicesFromCodes(array $codes): array
    {
        $out = [];
        foreach ($codes as $code) {
            if (preg_match('/^V62:(\d+):(\d+):(AS|NG|T):(M|T)$/', (string)$code, $m) === 1) {
                $out[(int)$m[1]][(int)$m[2] . ':' . $m[3]] = $m[4];
            }
        }
        return $out;
    }

    /**
     * Batch 36 (coordinator 2026-12-11, option b — the guide v2 p3 stays: the table governs, above 2 % «راجع», V-62 as it
     * is): the employee answers one «راجع» surface of a scanned sketch (OcrService::surfaceChoiceList, read again here: a
     * choice no longer open is refused). M = the marks' sum (offered only when every segment of the surface has its written
     * length): the surface's auto rows of that drawing are archived (with the reason) and the reading's rows of the surface
     * written instead — one per segment, each asking its cable count — with «الموظف اختار مجموع علامات الرسم (70) بدل الجدول
     * (72.5)»; a single old row's street class / soil / paved width (the employee's) carry over. T = the table: its rows
     * stay, the «راجع» on their note becomes «الموظف اختار الجدول (72.5) بدل مجموع علامات الرسم (70)». Both = a wo_decisions
     * row (who / when, surfaceChoiceCode) that V-62 reads. No row of another drawing / surface, no typed row, is touched.
     * The caller holds the transaction, the order lock and the approved check (the frame-edit route).
     *
     * @return array{choice: string, note: string, archived: list<int>, added: int, noted: int, decision_id: int, rows_before: list<array<string, mixed>>}
     */
    public function applySurfaceChoice(int $workOrderId, int $docId, int $page, string $surface, string $choice, int $userId, string $woType,
        ?array $readerResult = null): array
    {
        if (!in_array($choice, [OcrService::SURFACE_CHOICE_MARKS, OcrService::SURFACE_CHOICE_TABLE], true)) {
            throw new \InvalidArgumentException('الاختيار لازم يكون «مجموع علامات الرسم» أو «الجدول».');
        }
        if ($this->isApprovedOrDelivered($workOrderId)) {
            throw new \RuntimeException(self::MOVE_LOCKED_MESSAGE);
        }
        $detailed = $this->detailedSegmentCount($workOrderId);
        if ($detailed > 0) {
            throw new \RuntimeException(self::detailedSegmentsRefusal($detailed, $this->ownerDocSegmentCount($workOrderId)));
        }
        $ocr = (new OcrService($this->pdo))->listByOrder($workOrderId);
        $current = $this->surfaceChoices($workOrderId);
        $open = array_values(array_filter(OcrService::surfaceChoiceList($ocr, $current, $readerResult), static fn(array $c): bool
            => $c['doc_id'] === $docId && $c['page'] === $page && $c['surface'] === $surface));
        if ($open === []) {
            throw new \RuntimeException('السطح ده مش «راجع» دلوقتي على الرسم ده (أو اتاختار قبل كده) — ما اتغيرش حاجة.');
        }
        $c = $open[0];
        if ($choice === OcrService::SURFACE_CHOICE_MARKS && !$c['complete']) {
            throw new \RuntimeException('فيه مقطع ' . $c['label'] . ' على الرسم من غير طول مكتوب — مجموع العلامات مش كامل، الجدول بس.');
        }
        $note = OcrService::surfaceChoiceNote($choice, (float)$c['marks'], (float)$c['table'], (bool)$c['complete']);
        $codes = $surface === 'T' ? ['T', 'I'] : [$surface];
        $mine = array_values(array_filter($this->listTrenchRows($workOrderId), static function (array $r) use ($docId, $codes): bool {
            $n = (string)($r['notes'] ?? '');
            return self::isAutoExtracted($r) && preg_match('/\[sketch:doc' . $docId . '#/u', $n) === 1
                && preg_match('/\((AS|NG|T|I|CER|CONC|CP)\)/', $n, $sm) === 1 && in_array($sm[1], $codes, true);
        }));
        $out = ['choice' => $choice, 'note' => $note, 'archived' => [], 'added' => 0, 'noted' => 0, 'decision_id' => 0, 'rows_before' => $mine];
        $code = self::surfaceChoiceCode($docId, $page, $surface, $choice);
        if (strlen($code) > 20) { // wo_decisions.rule_code = varchar(20): a cut code would be read as another choice
            throw new \RuntimeException('رقم المستند كبير على كود القرار — ما اتغيرش حاجة.');
        }
        $bound = $note . self::surfaceChoiceValues((float)$c['marks'], (float)$c['table']);
        $record = function () use (&$out, $workOrderId, $code, $bound, $userId): void {
            $out['decision_id'] = $this->recordDecision($workOrderId, $code, $bound, $userId);
        };
        // review M1: with no auto row of this surface there is nothing a preview can show or the choice can change
        if ($mine === []) {
            throw new \RuntimeException('صفوف ' . $c['label'] . ' من الرسم ده مش في جدول الحفر (لسه ما اتنقلتش، أو مكتوبة يدوي) — انقل أطوال الرسم الأول. ما اتغيرش حاجة.');
        }
        $latest = null;
        foreach ($ocr as $o) {
            if ((int)$o['document_id'] === $docId && ($latest === null || (int)$o['id'] > (int)$latest['id'])) {
                $latest = $o;
            }
        }
        $choices = $current;
        $choices[$docId][$page . ':' . $surface] = $choice;
        $read = OcrService::trenchRowsFromOcr(((array)$latest) + ['surface_choices' => $choices[$docId]], $woType, 0, null, true)['rows'];
        // the key of each new row = its place in the whole reading (as a move of this drawing writes it — addExtractedRows)
        $new = array_filter(array_values($read), static fn(array $r): bool
            => preg_match('/\((AS|NG|T|I|CER|CONC|CP)\)/', (string)($r['notes'] ?? ''), $sm) === 1 && in_array($sm[1], $codes, true));
        if ($choice === OcrService::SURFACE_CHOICE_TABLE) {
            // review M2 / H2: «الجدول» is noted only on rows that carry what the reading gives this surface (every page)
            $total = static fn(array $list): float => round(array_sum(array_map(static fn(array $r): float => (float)($r['length_m'] ?? 0), $list)), 3);
            if (abs($total($mine) - $total($new)) > 0.05) {
                throw new \RuntimeException('صفوف ' . $c['label'] . ' من الرسم ده مجموعها ' . $total($mine) . ' م، وقراءة الجدول بتديها ' . $total($new) . ' م — راجع أطوال الصفوف في الفريم الأول. ما اتغيرش حاجة.');
            }
            $record();
            $upd = $this->pdo->prepare('UPDATE wo_trench_rows SET notes = :n WHERE id = :id AND work_order_id = :wo');
            foreach ($mine as $r) {
                $n = (string)$r['notes'];
                $tag = preg_match('/\s*\[sketch:[^\]]+\]\s*$/u', $n, $tm) === 1 ? $tm[0] : '';
                $body = trim(substr($n, 0, strlen($n) - strlen($tag)));
                $body = (string)preg_replace('/\s*·\s*' . preg_quote(OcrService::TABLE_REVIEW_MARK, '/') . '\s*\([^)]*\)/u', '', $body);
                $body = Helpers::strSub(trim($body) . ' · ' . $note, 0, 299 - mb_strlen(trim($tag)));
                $upd->execute([':n' => trim($body . ' ' . trim($tag)), ':id' => (int)$r['id'], ':wo' => $workOrderId]);
                $out['noted']++;
            }
            return $out;
        }
        if ($new === []) {
            throw new \RuntimeException('القراءة ما طلّعتش مقاطع ' . $c['label'] . ' من علامات الرسم — ما اتغيرش حاجة.');
        }
        // a row of this surface the employee changed on the frame beyond its street class / soil / paved width, or left out
        // of the calculation, is the employee's: never archived by a choice (the frame first)
        $edited = $this->userEditedFields($workOrderId);
        foreach ($mine as $r) {
            $own = array_diff(array_keys((array)($edited[(int)$r['id']] ?? [])), ['street_layer', 'soil_type', 'protected_width']);
            if ($own !== [] || self::isCalcExcluded($r) || (isset($edited[(int)$r['id']]) && count($mine) > 1)) {
                throw new \RuntimeException('صف ' . $c['label'] . ' من الرسم ده اتعدّل يدوي في الفريم — ما اتغيرش حاجة. رجّعه أو عدّله من الفريم الأول.');
            }
        }
        // one old row = the employee's street class / soil / paved width carry over to every segment of it
        $carry = [];
        if (count($mine) === 1) {
            $fields = self::streetClassPending($mine[0])
                ? array_keys(array_intersect_key((array)($edited[(int)$mine[0]['id']] ?? []), ['soil_type' => 1, 'protected_width' => 1]))
                : ['street_layer', 'soil_type', 'protected_width'];
            $carry = array_intersect_key($mine[0], array_flip($fields));
        }
        $record();
        $reason = Helpers::strSub($note . ' — اتقسم لمقاطع الرسم', 0, 500);
        foreach ($mine as $r) {
            if ($this->archiveTrenchRow($workOrderId, (int)$r['id'], $reason, $userId) !== null) {
                $out['archived'][] = (int)$r['id'];
            }
        }
        foreach ($new as $i => $row) {
            preg_match('/\((AS|NG|T|I|CER|CONC|CP)\)/', (string)$row['notes'], $sm);
            $tag = self::sourceTag($docId, $i + 1, $sm[1]);
            $row = $carry + $row;
            if (isset($carry['street_layer'])) {
                $row['notes'] = trim(str_replace(self::STREET_CLASS_PENDING, '', (string)$row['notes']));
            }
            $row['notes'] = Helpers::strSub(trim((string)$row['notes']), 0, 299 - mb_strlen($tag)) . ' ' . $tag;
            $this->addTrenchRow($workOrderId, $row, [], ['source' => 'reader']); // migration 090: as a move of the drawing
            $out['added']++;
        }
        return $out;
    }

    /** @return int the wo_decisions id (frame decisions bind their audit event to it — OrderFrameChecks, review H-1) */
    public function recordDecision(int $workOrderId, string $ruleCode, string $note, int $userId): int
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
        return (int)$this->pdo->lastInsertId();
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

    /** Audit event of a drawing-counts row filled from the drawing reader (fillDrawingCountsFromReader). */
    public const DRAWING_COUNTS_FROM_READER_EVENT = 'data.drawing_counts_from_reader';

    /**
     * ق-س (2) (docs/owner_questions_from_refs_2026-12-09.md, type A — SR:33 / system_rules_from_owner_2026-12-08.md §4.1
     * «ربط القارئ بالرفع: يملا wo_drawing_counts … في وضع مقارنة», task_reader_compare_mode.md): the order's drawing counts
     * filled from the drawing reader's result (DrawingCompare::readerCounts) in COMPARE mode — wo_drawing_counts only: no
     * BOQ line is written (never saveAndApplyDrawingCounts / D-02..D-07), the rules (V-22 / V-24 / D-10 / S1) then read
     * the counts. Only when the order has no counts yet: no row, or a row of zeros (zeros are not data — the all-zero save
     * of 172 on 2026-12-08 22:04:53, migration 033 found no earlier values). A count the person saved is never
     * overwritten, and nothing is typed by hand (ممنوع إدخال يدوي): a count the reader did not read stays 0 (= not counted
     * for the rules). One audit event (DRAWING_COUNTS_FROM_READER_EVENT) with the reader's document / read time.
     *
     * @param array{points:int, read_at:string, document:string, counts:array<string, float|null>}|null $reader DrawingCompare::readerCounts
     * @return array{written:bool, reason:string, before:array<string, int>, after:array<string, int>}
     */
    public function fillDrawingCountsFromReader(int $workOrderId, ?array $reader, ?string $migration = null, ?int $userId = null): array
    {
        $before = $this->getDrawingCounts($workOrderId);
        $out = ['written' => false, 'reason' => '', 'before' => $before, 'after' => $before];
        if ($reader === null) {
            $out['reason'] = 'المخطط ما اتقراش';
            return $out;
        }
        if (array_sum($before) > 0) {
            $out['reason'] = 'الأمر عليه أعداد محفوظة — ما بتتكتبش فوقها';
            return $out;
        }
        $after = [];
        foreach (self::DRAWING_COUNT_FIELDS as $f) {
            $v = $reader['counts'][$f] ?? null;
            $after[$f] = $v === null ? 0 : max(0, (int)round((float)$v));
        }
        if (array_sum($after) === 0) {
            $out['reason'] = 'القارئ ما قراش أي عدد';
            return $out;
        }
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $cols = implode(', ', self::DRAWING_COUNT_FIELDS);
            $ph = implode(', ', array_map(static fn(string $f): string => ':' . $f, self::DRAWING_COUNT_FIELDS));
            $upd = implode(', ', array_map(static fn(string $f): string => "{$f} = VALUES({$f})", self::DRAWING_COUNT_FIELDS));
            $params = [':wo' => $workOrderId];
            foreach ($after as $f => $v) {
                $params[':' . $f] = $v;
            }
            $this->pdo->prepare("INSERT INTO wo_drawing_counts (work_order_id, {$cols}) VALUES (:wo, {$ph}) ON DUPLICATE KEY UPDATE {$upd}")->execute($params);
            $actor = $migration === null && $userId !== null && $userId > 0 ? $userId : null;
            (new AuditLogger($this->pdo))->log($workOrderId, self::DRAWING_COUNTS_FROM_READER_EVENT, $actor, $actor === null ? 'system' : 'engineer',
                $before, $after + ['reader_points' => (int)($reader['points'] ?? 0), 'reader_document' => (string)($reader['document'] ?? ''),
                    'reader_read_at' => (string)($reader['read_at'] ?? ''), 'not_read' => array_keys(array_filter($reader['counts'] ?? [], static fn($v): bool => $v === null))],
                'ق-س: أعداد المخطط من قارئ المخطط (وضع المقارنة) — مفيش كتابة في المقايسة' . ($migration !== null ? " (migration {$migration})" : ''));
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $out['written'] = true;
        $out['after'] = $after;
        return $out;
    }

    /**
     * Rule R2 / K-02 (owner decision 2026-12-08, docs/reviewer/team/task_reader_compare_mode.md): an LV termination is
     * counted at a CONNECTED end only.
     *   305010302 = LV 300 feeders × 2 (substation ↔ new cabinet: both ends connected). The new cabinets are the far end
     *               of those feeders (number of new cabinets = number of feeders), so the cabinets stand in for the
     *               feeders only when no feeder count was entered — never both (the old (feeders + cabinets) × 2
     *               counted every feeder twice).
     *   305010301 = small LV cables (70 / 185) × 1: the cabinet end only; the subscriber end belongs to the meters
     *               order (RN-038).
     * The ONE formula used by D-02 (saveAndApplyDrawingCounts), V-24 (RulesEngine) and DrawingCompare.
     *
     * @return array{305010301:int, 305010302:int}
     */
    public static function lvTerminationsExpected(int $lv70, int $lv185, int $lv300, int $pillars): array
    {
        $feeders300 = $lv300 > 0 ? $lv300 : max(0, $pillars);
        return [
            '305010301' => max(0, $lv70) + max(0, $lv185),
            '305010302' => $feeders300 * 2,
        ];
    }

    /** RN-038: the reader's LV service cable sizes (cabinet → subscriber: the cabinet end only) and its LV feeder size. */
    public const NETWORK_SERVICE_SIZES = ['4x70', '4x185'];
    public const NETWORK_FEEDER_SIZE = '4x300';

    /**
     * Rule R2 / K-02 (D-02) on the drawing's network of ends (RN-038; MASTER_PROMPT §4-أ step 5): a termination is counted
     * at a CONNECTED end only — an end the drawing reader found on equipment (substation / RMU / cabinet / joint). Input:
     * the reader's network_summary.lv_ends_by_size (tools/drawing_reader/read_drawing.py, which carries the cabinet / station
     * symbol detector of the prototype tools/network_extract/prototype_172 — RN-047; no other extractor).
     *   305010301 = the connected ends of the 70 / 185 service cables (the cabinet end). Their open end is the subscriber's:
     *               excluded — it is billed on the meters order (RN-038), never on this one (`subscriber_ends`).
     *   305010302 = the connected ends of the 300 feeders (substation ↔ cabinet). A 300 end on no equipment is NOT a
     *               subscriber end but a reading the drawing does not settle (class B): neither counted nor dropped, listed
     *               for review (`unresolved_300`) — the expectation is the range connected .. connected + unresolved.
     * A size the reader did not read stays null (never 0); null when no LV size was read at all. Pure: writes nothing —
     * the BOQ line keeps coming from the drawing counts (self::lvTerminationsExpected, compare mode 2026-12-08).
     *
     * @param array<string, mixed> $lvEndsBySize network_summary.lv_ends_by_size
     * @return array{305010301:?int, 305010302:?int, subscriber_ends:int, unresolved_300:int,
     *   sizes:array<string, array{runs:?int, connected:int, open:int, substation:?int, cabinet:?int}>}|null
     */
    public static function lvTerminationsFromNetwork(array $lvEndsBySize): ?array
    {
        $int = static fn(mixed $v): ?int => (is_int($v) || (is_string($v) && ctype_digit($v)) || (is_float($v) && floor($v) === $v)) && (int)$v >= 0 ? (int)$v : null;
        $sizes = [];
        foreach (array_merge(self::NETWORK_SERVICE_SIZES, [self::NETWORK_FEEDER_SIZE]) as $size) {
            $b = $lvEndsBySize[$size] ?? null;
            if (!is_array($b)) {
                continue;
            }
            $connected = $int($b['connected_equipment_ends'] ?? $b['terminations_rn038'] ?? null);
            if ($connected === null) {
                continue;   // a bucket without a readable connected count is not read
            }
            $sizes[$size] = ['runs' => $int($b['runs'] ?? null), 'connected' => $connected, 'open' => $int($b['unconnected_customer_ends'] ?? null) ?? 0,
                'substation' => $int($b['substation_ends'] ?? null), 'cabinet' => $int($b['cabinet_ends'] ?? null)];
        }
        if ($sizes === []) {
            return null;
        }
        $service = array_intersect_key($sizes, array_flip(self::NETWORK_SERVICE_SIZES));
        $feeder = $sizes[self::NETWORK_FEEDER_SIZE] ?? null;
        return [
            '305010301'       => $service === [] ? null : array_sum(array_column($service, 'connected')),
            '305010302'       => $feeder === null ? null : $feeder['connected'],
            'subscriber_ends' => array_sum(array_column($service, 'open')),
            'unresolved_300'  => $feeder === null ? 0 : $feeder['open'],
            'sizes'           => $sizes,
        ];
    }

    /** L1: the longest asphalt trench of the 19 approved certificates (262006330) — the proven range of the small-order formula. */
    public const LAB_SMALL_ASPHALT_MAX_M = 100.4;
    /** L1: the longest non-asphalt trench of the 19 approved certificates (262005849, 116 m ترابي → one theoretical test). */
    public const LAB_SOIL_PROVEN_MAX_M = 116.0;

    /**
     * Batch 25 — L-01 / T-14 closed (قرار المنسّق 2026-12-10, docs/CONFLICTS_LEDGER.md; decided_by = official: the 2026
     * contract text + the approved packages): milling = 306010004 on a 2021 order and, on a 2026 order, 306010004 up to
     * 1 m (main / secondary) and 306010005 for a maintained street wider than 1 m (rows and boxes, R-07). 306010006 (2021:
     * 306010005) «عن طريق مقاولي الأمانة أو الهيئة الملكية أو الجهات الأخرى» (consultant 0) is NEVER generated: a person
     * enters it by hand with the document that proves the other agency milled, naming the segments (trench row ids) —
     * BoqRepository::addItem refuses it otherwise. Those segments then get no 306010004 / 306010005 (no double billing:
     * the HORUS defect 8,267 → 11,480 on 262027502).
     */
    public const MILLING_OTHER_AGENCY_CODE = '306010006';
    public const MILLING_OTHER_AGENCY_REF = 'كشط جهة أخرى 306010006';

    /**
     * The source_ref of a manual 306010006 line: the evidence document and the segments it covers (parsed back by
     * millingByOtherRowIds).
     *
     * @param list<int> $rowIds
     */
    public static function millingOtherAgencyRef(int $docId, array $rowIds): string
    {
        return self::MILLING_OTHER_AGENCY_REF . ' — مستند #' . $docId . ' — مقاطع ' . implode(',', array_map('intval', $rowIds));
    }

    /**
     * Trench row ids whose milling another agency did: the segments named by the order's manual 306010006 lines
     * (millingOtherAgencyRef). Lines out of the totals (excluded_from_total) count too — the segment is still not milled
     * by the contractor.
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @return array<int, true>
     */
    public static function millingByOtherRowIds(array $boqItems): array
    {
        $out = [];
        foreach ($boqItems as $b) {
            foreach (self::millingRefRowIds((string)($b['source_ref'] ?? '')) as $id) {
                $out[$id] = true;
            }
        }
        return $out;
    }

    /**
     * The trench row ids a manual 306010006 line's source_ref names (millingOtherAgencyRef); [] for any other line.
     *
     * @return list<int>
     */
    public static function millingRefRowIds(string $sourceRef): array
    {
        if (!str_starts_with($sourceRef, self::MILLING_OTHER_AGENCY_REF) || preg_match('/مقاطع ([0-9,]+)/u', $sourceRef, $m) !== 1) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map('intval', explode(',', $m[1])), static fn(int $i): bool => $i > 0)));
    }

    /**
     * Batch 25 review M-3: the segments named by the order's manual 306010006 lines that are no live trench row of the
     * order any more (the rows were re-imported / re-extracted: archived and inserted again under new ids). Those lines
     * then no longer cover the new rows, so 306010004 / 306010005 come back next to 306010006 — RulesEngine shows it
     * (D-17M warning); nothing is remapped by guess.
     *
     * @param array<int, array<string, mixed>> $boqItems all the order's lines (excluded ones too)
     * @param array<int, array<string, mixed>> $trenchRows all the order's live trench rows
     * @return list<int>
     */
    public static function millingByOtherStaleRowIds(array $boqItems, array $trenchRows): array
    {
        $live = [];
        foreach ($trenchRows as $r) {
            $live[(int)($r['id'] ?? 0)] = true;
        }
        $stale = [];
        foreach (array_keys(self::millingByOtherRowIds($boqItems)) as $id) {
            if (!isset($live[$id])) {
                $stale[] = $id;
            }
        }
        sort($stale);
        return $stale;
    }

    /**
     * Batch 25 review M-2: a manual 306010006 line (with its evidence, millingOtherAgencyRef) added or archived → the
     * order's 306010004 / 306010005 follow at once — calculateAndSyncBoq, the same recalculation as the trench screens —
     * never a window where the same segments are billed twice. `$line` = the added / archived row. Null = not such a line
     * (nothing recalculated). Runs inside the caller's transaction (the preview guard).
     *
     * @param array<string, mixed>|null $line
     * @return array<string, mixed>|null
     */
    public function resyncMillingByOther(int $workOrderId, ?array $line, int $userId): ?array
    {
        if ($line === null || self::millingRefRowIds((string)($line['source_ref'] ?? '')) === []) {
            return null;
        }
        return $this->calculateAndSyncBoq($workOrderId, $userId);
    }

    /**
     * Review M-2: the boq/add line (BoqRepository::addItem, the manual path with `milling_evidence`) and, when it is a
     * 306010006 line with its segments, the recalculation of the order's milling in the same run (resyncMillingByOther).
     *
     * @param array<string, mixed> $data
     */
    public function addLineAndResyncMilling(int $workOrderId, array $data, int $userId): int
    {
        $id = $this->boqRepo->addItem($workOrderId, $data, $userId);
        $st = $this->pdo->prepare('SELECT * FROM wo_boq_items WHERE id = :id AND work_order_id = :wo');
        $st->execute([':id' => $id, ':wo' => $workOrderId]);
        $this->resyncMillingByOther($workOrderId, $st->fetch(PDO::FETCH_ASSOC) ?: null, $userId);
        return $id;
    }

    /**
     * The order's trench rows with `milling_by_other` set on the segments of its manual 306010006 lines (accumulate()
     * then gives them no 306010004 / 306010005).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function withMillingByOther(int $workOrderId, array $rows): array
    {
        $ids = self::millingByOtherRowIds($this->boqRepo->listByOrder($workOrderId));
        if ($ids === []) {
            return $rows;
        }
        foreach ($rows as $k => $r) {
            if (isset($ids[(int)($r['id'] ?? 0)])) {
                $rows[$k]['milling_by_other'] = true;
            }
        }
        return $rows;
    }

    /**
     * Batch 25 B2 (docs/order4_exam_vs_submitted_p3_2026-12-10.md:83, قرار المنسّق 2026-12-10): the work 307020002
     * («تقييم بلاط الأرصفة والبردورات») evaluates — a tile supply (concrete 306020003 / ceramic 306020005) or curbs
     * 306020012 on the order's BOQ, or a calc trench row on the «بلاط» surface (any tile but the remove-and-reinstall
     * 306020001: 262008615, 6.4 m خلع, approved without 307020002 — spec §3).
     */
    public const LAB_TILE_EVAL_CODES = ['306020003', '306020005', '306020012'];
    public const LAB_TILE_EVAL_NOT_TILE = '306020001';

    /**
     * Batch 25 B1 (قرار المنسّق 2026-12-10): source_ref of a lab line entered from the lab certificate (addLabTestItems).
     * Such a line — or a lab line of the owner's own document («owner_doc:…», e.g. #74 = the certificate «نتائج المختبر
     * 252065378» 62 / 14 / 14 / 9 / 9 / 4) — means the order HAS its certificate: every lab number comes from it.
     */
    public const LAB_CERT_SOURCE_REF = 'شهادة اختبارات التربة والإسفلت والدك';

    /**
     * Batch 25 B1: the order's lab lines that come from its certificate (LAB_CERT_SOURCE_REF or an «owner_doc:» line of a
     * 307… lab code), code => summed quantity. Non-empty = the certificate is on the order, so the guidance rules
     * (labTestsExpected) give no quantity at all: what the certificate leaves blank is 0.
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @return array<string, float>
     */
    public static function labCertificateLines(array $boqItems): array
    {
        $out = [];
        foreach ($boqItems as $b) {
            $code = strtoupper(trim((string)($b['item_code'] ?? '')));
            $sr = (string)($b['source_ref'] ?? '');
            if (!in_array($code, CatalogRepository::CANCELLED_2021_CODES, true) || !str_starts_with($code, '3070')) {
                continue;
            }
            if ($sr === self::LAB_CERT_SOURCE_REF || str_starts_with($sr, 'owner_doc:')) {
                $out[$code] = ($out[$code] ?? 0.0) + (float)($b['quantity'] ?? 0);
            }
        }
        return $out;
    }

    /**
     * Rules L1 / L2 / L3 (docs/supplementary_rules_derivation_2026-12-09.md §3, 19 approved certificates): the lab tests
     * (307xxxxx) an order needs, from its calc trench rows (the asphalt / other surface lengths) and its BOQ codes (the
     * ceramic tile supply 306020005). The ONE formula used by the suggestion S-05 and the scenario bundle
     * (SmartSuggestionEngine) — no caller keeps its own ratios. GUIDANCE ONLY (batch 25 B1, قرار المنسّق 2026-12-10): with
     * a lab certificate on the order (LAB_CERT: read from the documents, or labCertificateLines) the lab numbers come
     * from the certificate and these rules give no quantity at all (the suggestion engine shows them next to the
     * certificate card only); a certificate's blank = 0.
     *   - no trench: nothing;
     *   - trench without asphalt (ترابي / بلاط / صبات): 307020003 = 1 (L1, «مقترحة» up to 116 m — the proven range);
     *   - asphalt ≤ 100.4 m (L1, «مقترحة», 18/19): 307010005 = 2 (one site × two sub-base layers), 307020001 = 1,
     *     307040001 = 1, and 307020002 = 1 only with a ceramic / mosaic tile supply (306020005);
     *   - asphalt > 100.4 m (outside the proven range, «استرشادية»): 307010005 = 2 × ceil(asphalt / 200) (L3, 9/10);
     *     307020001 / 307040001 keep the former ratio 1 / 400 m (L4: no rule fits the approved large orders — the lab
     *     certificate decides);
     *   - L2 («استرشادية», 4/8 small asphalt orders): 307040002 = 307040003 = 307040001 — a one-click line the lab confirms;
     *   - L5 (batch 25 B2, «استرشادية»): tile / curb work (LAB_TILE_EVAL_CODES, a «بلاط» trench row) and no L1 307020002
     *     → 307020002 in `blank`: a card WITHOUT a quantity — the count is the certificate's (#4 = 3 with concrete tile +
     *     curbs, 252112714 = 1 with concrete tile; 252087748 / 262003121 concrete tile and 262005318 ceramic on earth = 0).
     *     Large asphalt (L3 / S-05) never invents one either (#4's certificate: 8,360 m → 70 / 10 / 10 / 10 / 10 against
     *     the rule's 80 / 20 / 20 / 20 / 20 — the rule stays a suggestion, the certificate decides).
     *
     * @param array<int, array<string, mixed>> $calcRows calc trench rows (self::calcRows): street_layer, length_m, tile_type
     * @param array<string, float|int> $boqCodes the order's BOQ quantities by item code
     * @return array{asphalt_m:float, other_m:float, ceramic:bool, tiles:bool, branch:string,
     *   items:array<string, array{qty:float, rule:string, status:string, formula:string}>,
     *   blank:array<string, array{rule:string, status:string, formula:string}>}
     */
    public static function labTestsExpected(array $calcRows, array $boqCodes): array
    {
        $asphaltM = 0.0;
        $otherM = 0.0;
        $ceramic = (float)($boqCodes['306020005'] ?? 0) > 0;
        $tiles = false;
        foreach (self::LAB_TILE_EVAL_CODES as $tc) {
            $tiles = $tiles || (float)($boqCodes[$tc] ?? 0) > 0;
        }
        foreach ($calcRows as $r) {
            $len = max(0.0, (float)($r['length_m'] ?? 0));
            if (str_contains((string)($r['street_layer'] ?? ''), 'إسفلت')) {
                $asphaltM += $len;
            } else {
                $otherM += $len;
            }
            if (trim((string)($r['tile_type'] ?? '')) === '306020005') {
                $ceramic = true;
            }
            if ((string)($r['street_layer'] ?? '') === 'بلاط' && $len > 0 && trim((string)($r['tile_type'] ?? '')) !== self::LAB_TILE_EVAL_NOT_TILE) {
                $tiles = true;
            }
        }
        $tiles = $tiles || $ceramic;
        $asphaltM = round($asphaltM, 2);
        $otherM = round($otherM, 2);
        $items = [];
        $add = static function (string $code, float $qty, string $rule, string $status, string $formula) use (&$items): void {
            $items[$code] = ['qty' => $qty, 'rule' => $rule, 'status' => $status, 'formula' => $formula];
        };
        $sug = 'مقترحة';
        $ind = 'استرشادية';
        // L5 (batch 25 B2): tile / curb work with no proven L1 count → 307020002 without a quantity (the certificate's)
        $blank = static function () use (&$items, $tiles, $ind): array {
            if (!$tiles || isset($items['307020002'])) {
                return [];
            }
            return ['307020002' => ['rule' => 'L5', 'status' => $ind,
                'formula' => 'أمر فيه بلاط أرصفة / بردورات (306020003 / 306020005 / 306020012 أو صف حفر «بلاط») ← تقييم البلاط والبردورات 307020002: العدد من شهادة المختبر بس (من غير كمية مقترحة)']];
        };
        if ($asphaltM <= 0.0) {
            if ($otherM <= 0.0) {
                return ['asphalt_m' => 0.0, 'other_m' => 0.0, 'ceramic' => $ceramic, 'tiles' => $tiles, 'branch' => 'none', 'items' => [], 'blank' => $blank()];
            }
            $inRange = $otherM <= self::LAB_SOIL_PROVEN_MAX_M;
            $add('307020003', 1.0, 'L1', $inRange ? $sug : $ind, 'حفر من غير إسفلت (' . $otherM . ' م) ← 307020003 = 1 (الاختبار النظري للمواقع الترابية)'
                . ($inRange ? '' : ' — أطول من المدى المثبت ' . self::LAB_SOIL_PROVEN_MAX_M . ' م'));
            return ['asphalt_m' => 0.0, 'other_m' => $otherM, 'ceramic' => $ceramic, 'tiles' => $tiles, 'branch' => 'soil', 'items' => $items, 'blank' => $blank()];
        }
        if ($asphaltM <= self::LAB_SMALL_ASPHALT_MAX_M) {
            $branch = 'small_asphalt';
            $add('307010005', 2.0, 'L1', $sug, 'حفر إسفلت ' . $asphaltM . ' م (≤ ' . self::LAB_SMALL_ASPHALT_MAX_M . ' م) ← دك تربة = موقع واحد × طبقتين = 2');
            $add('307020001', 1.0, 'L1', $sug, 'حفر إسفلت ' . $asphaltM . ' م ← تقييم الرش = 1');
            $add('307040001', 1.0, 'L1', $sug, 'حفر إسفلت ' . $asphaltM . ' م ← دك الإسفلت = 1');
            if ($ceramic) {
                $add('307020002', 1.0, 'L1', $sug, 'أمر فيه إسفلت + توريد بلاط سيراميك/موزايكو 306020005 ← تقييم البلاط = 1');
            }
        } else {
            $branch = 'large_asphalt';
            $compaction = 2.0 * (float)ceil($asphaltM / 200.0);
            $add('307010005', $compaction, 'L3', $ind, 'حفر إسفلت ' . $asphaltM . ' م (أكبر من المدى المثبت ' . self::LAB_SMALL_ASPHALT_MAX_M . ' م) ← 2 × ceil(' . $asphaltM . ' / 200) = ' . $compaction
                . ' — استرشادي: شهادة المختبر بتحسم (252042997: 8,360 م = 70)');
            $old = (float)max(1, (int)ceil($asphaltM / 400.0));
            foreach (['307020001' => 'تقييم الرش', '307040001' => 'دك الإسفلت'] as $c => $lbl) {
                $add((string)$c, $old, 'S-05', $ind, $lbl . ' بالنسبة القديمة 1 / 400 م × ' . $asphaltM . ' م = ' . $old . ' — L4: مفيش قاعدة مثبتة للأوامر الكبيرة، وشهادة المختبر بتحسم');
            }
        }
        $asphTests = $items['307040001']['qty'];
        foreach (['307040002' => 'نسبة الإسفلت', '307040003' => 'مارشال'] as $c => $lbl) {
            $add((string)$c, $asphTests, 'L2', $ind, $lbl . ' = 307040001 (' . $asphTests . ') — بضغطة، والمختبر يأكد');
        }
        return ['asphalt_m' => $asphaltM, 'other_m' => $otherM, 'ceramic' => $ceramic, 'tiles' => $tiles, 'branch' => $branch, 'items' => $items, 'blank' => $blank()];
    }

    /** The explicit confirmation of the drawing-counts form (incident 2026-12-08 22:04:53, order 172, migration 033). */
    public const CONFIRM_ZERO_FIELD = 'confirm_zero_counts';
    public const CONFIRM_ZERO_LABEL = 'أيوه، صفّر الأعداد وأرشف البنود المرتبطة';

    /** G-1: the source_ref mark of the BOQ lines the drawing-count rules make (the only lines their save replaces). */
    public const DRAWING_RULES_SOURCE_REF = 'أعداد الكروكي K-01..K-07 (D-01..D-07)';

    /** The drawing-count fields of wo_drawing_counts (D-01..D-07), in form order. */
    public const DRAWING_COUNT_FIELDS = ['lv_70_feeders', 'lv_185_feeders', 'lv_300_feeders', 'pillars_count', 'mv_500_joints', 'mv_500_terms', 'mv_tests_count'];

    /**
     * A BOQ row a person decided (owner decision 2026-12-08 «رجّعه + صلّح القاعدة», docs/RECON_172_2026-12-08.md):
     * reviewed / approved by a user, or carrying an owner decision (source_ref «owner_decision…»). An automatic
     * regeneration never archives such a row and never adds a second row of the same code on top of it.
     *
     * @param array<string, mixed> $row
     */
    public static function isHumanDecidedBoqRow(array $row): bool
    {
        $ref = trim((string)($row['source_ref'] ?? ''));
        return in_array((string)($row['verification_state'] ?? ''), ['user_reviewed', 'approved_locked'], true)
            || str_starts_with($ref, 'owner_decision') || str_contains($ref, self::OWNER_DECISION_MARK);
    }

    /**
     * Mark of an owner decision on a trench-generated line (decision D-16, migration 072): its source_ref keeps the engine
     * prefix («توليد آلي بقواعد الحفريات R-07 [owner_decision D-16]») so the sync finds it, and the mark makes it decided
     * (isHumanDecidedBoqRow): kept, never rewritten, the engine's own value listed against it (V-47).
     */
    public const OWNER_DECISION_MARK = '[owner_decision';

    /** Archive reason prefix of an engine line the owner removed (decision D-173, migration 072). */
    public const OWNER_REMOVED_PREFIX = 'owner_decision';

    /**
     * Decision D-173 (2026-12-10, migration 072): an engine-generated line archived with an owner decision (archive reason
     * «owner_decision …») is the owner's «this result has no source» — the engine does not write that item again while
     * every trench row the line was computed from (its derived_from) is still there unchanged (fpHash). Trench rows
     * re-derived later (archived / changed) lift it, so the engine result of the new rows is written. Item code => the
     * archive id.
     *
     * @param array<int, array<string, mixed>> $rowsById the order's trench rows by id
     * @return array<string, int>
     */
    public function ownerRemovedItems(int $workOrderId, array $rowsById): array
    {
        if ($this->pdo->query("SHOW TABLES LIKE 'wo_boq_items_archive'")->fetchColumn() === false) {
            return [];
        }
        $st = $this->pdo->prepare('SELECT id, item_code, row_json FROM wo_boq_items_archive WHERE work_order_id = :wo AND reason LIKE :p ORDER BY id');
        $st->execute([':wo' => $workOrderId, ':p' => self::OWNER_REMOVED_PREFIX . '%']);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $row = json_decode((string)$a['row_json'], true);
            if (!is_array($row) || !str_starts_with(trim((string)($row['source_ref'] ?? '')), self::TRENCH_ROWS_SOURCE_REF)) {
                continue;
            }
            $from = json_decode((string)($row['derived_from'] ?? ''), true);
            $srcRows = is_array($from) && is_array($from['rows'] ?? null) ? $from['rows'] : [];
            if ($srcRows === []) {
                continue; // no recorded source rows: nothing to hold it to
            }
            foreach ($srcRows as $tid => $was) {
                $cur = $rowsById[(int)$tid] ?? null;
                if ($cur === null || self::fpHash($cur) !== (string)($was['fp'] ?? '')) {
                    continue 2;
                }
            }
            $out[(string)$a['item_code']] = (int)$a['id'];
        }
        return $out;
    }

    /**
     * Saves drawing counts and applies rules D-02, D-03, D-04, D-07 into BOQ items. `unchanged` = the rule rows were
     * already exactly these (nothing archived / added).
     *
     * Rule (owner 2026-12-08, after the zero save of 22:04:53 on 172 archived the reviewed 305020102 ×19 line):
     *   (G-1) the save replaces only the lines this rule made (source_ref = DRAWING_RULES_SOURCE_REF), never every
     *       'ocr' line: a suggestion line (S-xx, also 'ocr') is never touched;
     *   (a) a rule line a person decided (isHumanDecidedBoqRow) is never archived by the regeneration, and no rule row
     *       is added for a code that already has a human-decided row on the order (any source), or an active 'ocr'
     *       line of that code the rule did not make (a suggestion; batch 9 review HIGH-1) — `kept` lists them;
     *   (b) without the explicit confirmation CONFIRM_ZERO_FIELD the save is refused (RuntimeException, Arabic message,
     *       wo_drawing_counts and the BOQ untouched) when every count is 0 and the order already had counts or rule
     *       lines (marked, or 'ocr' of a rule code), or when the counts change and a human-decided rule line would lose
     *       its count (0). With the confirmation the linked human-decided lines the rule made (marked) are archived;
     *       a human-decided line from elsewhere (e.g. 1157 on 172, a suggestion the owner decided) stays (G-1).
     *
     * @param array<string, mixed> $post
     * @return array{applied:int, unchanged:bool, kept:list<array{item_code:string, derived_qty:?float, rows:list<array{id:int, quantity:float, source:string}>}>}
     */
    public function saveAndApplyDrawingCounts(int $workOrderId, array $post, int $userId): array
    {
        // Typed counts: whole, non-negative numbers (Helpers::parseUserNumber) — a bad value refuses the whole save.
        $cnt = static fn(string $k, string $label): int => (int)(Helpers::parseUserNumber($post[$k] ?? null, $label, false, true) ?? 0);
        $lv70   = $cnt('lv_70_feeders', 'مغذيات LV 70');
        $lv185  = $cnt('lv_185_feeders', 'مغذيات LV 185');
        $lv300  = $cnt('lv_300_feeders', 'مغذيات LV 300');
        $pil    = $cnt('pillars_count', 'عدد الكبائن');
        $mvSp   = $cnt('mv_500_joints', 'لحامات MV 500 SP');
        $mvTerm = $cnt('mv_500_terms', 'نهايات MV 500');
        $mvTest = $cnt('mv_tests_count', 'اختبارات مسارات MV');
        $confirmZero = in_array(strtolower(trim((string)($post[self::CONFIRM_ZERO_FIELD] ?? ''))), ['1', 'on', 'yes', 'true'], true);
        $newCounts = array_combine(self::DRAWING_COUNT_FIELDS, [$lv70, $lv185, $lv300, $pil, $mvSp, $mvTerm, $mvTest]);

        // M4 (RN-043 §3 review): the counts, the archive of the old rows and the new rows = ONE transaction (or the
        // caller's) — all saved together or nothing
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $orderStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
            $orderStmt->execute([':id' => $workOrderId]);
            $order = $orderStmt->fetch() ?: ['contract_no' => '', 'price_year' => 2026];
            $pricing = new PricingService($this->catalogRepo);
            $mvTestCode = PricingService::resolveMvTestCodeForOrder($order, false);

            // what the order holds before this save: the stored counts and the 'ocr' rows the save replaces
            $prevStmt = $this->pdo->prepare('SELECT * FROM wo_drawing_counts WHERE work_order_id = :wo LIMIT 1 FOR UPDATE');
            $prevStmt->execute([':wo' => $workOrderId]);
            $prevRow = $prevStmt->fetch(PDO::FETCH_ASSOC);
            $prevCounts = [];
            foreach (self::DRAWING_COUNT_FIELDS as $f) {
                $prevCounts[$f] = is_array($prevRow) ? (int)($prevRow[$f] ?? 0) : 0;
            }
            // G-1 (docs/B2_ENGINE_FIXES_SPEC_2026-12-08.md §8): the regeneration replaces only the lines this rule made —
            // known by their source_ref mark (DRAWING_RULES_SOURCE_REF), never by source = 'ocr' alone (the suggestion
            // engine writes 'ocr' too: S-01 / S-05 / S-07 / S-10, e.g. 302010002 on 252107706). 'ocr' lines are read as
            // well, only to tell a human-decided line of a rule code (like 1157 on 172) — never to archive them.
            $ocrStmt = $this->pdo->prepare("SELECT id, item_code, quantity, source, verification_state, source_ref FROM wo_boq_items
                WHERE work_order_id = :wo AND (source_ref = :mark OR source = 'ocr') ORDER BY id FOR UPDATE");
            $ocrStmt->execute([':wo' => $workOrderId, ':mark' => self::DRAWING_RULES_SOURCE_REF]);
            $ocrRows = $ocrStmt->fetchAll(PDO::FETCH_ASSOC);
            $humStmt = $this->pdo->prepare("SELECT id, item_code, quantity, source, verification_state, source_ref FROM wo_boq_items WHERE work_order_id = :wo
                AND (verification_state IN ('user_reviewed', 'approved_locked') OR source_ref LIKE 'owner\\_decision%') ORDER BY id");
            $humStmt->execute([':wo' => $workOrderId]);
            $humanRows = $humStmt->fetchAll(PDO::FETCH_ASSOC);
            // rule code (D-02 / D-03 / D-04 / D-07) of a stored item code: the code itself or the order's contract-year code
            $ruleOf = [];
            foreach (['305010301', '305010302', '305020102', '305020402', $mvTestCode] as $rc) {
                $ruleOf[$rc] = $rc;
                $ruleOf[(string)$pricing->resolveItemForOrder($rc, $order)['target_code']] = $rc;
            }

            $derived = [];
            // D-02 / K-02 (rule R2, owner decision 2026-12-08 «النهاية للطرف الموصّل بس»): a termination counts at a
            // connected end only — one formula for D-02, V-24 and DrawingCompare (self::lvTerminationsExpected)
            $lvTerms = self::lvTerminationsExpected($lv70, $lv185, $lv300, $pil);
            if ($lvTerms['305010301'] > 0) {
                $q = $lvTerms['305010301'];
                $derived['305010301'] = [$q, "[D-02] نهايات جهد منخفض (70/185): " . ($lv70 + $lv185) . " كابل × طرف واحد موصّل (طرف المشترك على أمر العدادات، RN-038) = {$q}"];
            }
            if ($lvTerms['305010302'] > 0) {
                $q = $lvTerms['305010302'];
                $f300 = $lv300 > 0 ? $lv300 : $pil;
                $f300Src = $lv300 > 0 ? 'مغذي 300' : 'مغذي 300 (عدد الكبائن الجديدة — مغذيات 300 مش مدخلة)';
                $derived['305010302'] = [$q, "[D-02] نهايات جهد منخفض (300): {$f300} {$f300Src} محطة↔كبينة × طرفين = {$q}"];
            }
            // D-03: MV 13.8kV 500 joints
            if ($mvSp > 0) {
                $derived['305020102'] = [$mvSp, "[D-03] لحامات جهد متوسط 13.8 ك.ف (500) من خانة SP بالرسم = {$mvSp}"];
            }
            // D-04: MV 13.8kV 500 terminations
            if ($mvTerm > 0) {
                $derived['305020402'] = [$mvTerm, "[D-04] نهايات جهد متوسط 13.8 ك.ف (500) من أطقم النهايات = {$mvTerm}"];
            }
            // D-07 / K-07: MV cable testing (VLF / PD) — contract-year official code (310000020/2026 or 311000016/2021)
            if ($mvTest > 0) {
                $derived[$mvTestCode] = [$mvTest, "[K-07/D-07] اختبارات مسارات كابلات الجهد المتوسط المتصلة على الرسم = {$mvTest}"];
            }

            // the rule lines of the order: the lines the rule made (G-1 mark) + 'ocr' lines of a rule code. Only the
            // marked, not human-decided ones are replaced; (a) the human-decided ones stay; (b) a human-decided rule line
            // whose count is now 0 needs the explicit confirmation — and even then only a marked one is archived (G-1)
            $replaceIds = [];
            $ruleLines = [];
            $zeroedDecided = [];
            foreach ($ocrRows as $r) {
                $marked = (string)($r['source_ref'] ?? '') === self::DRAWING_RULES_SOURCE_REF;
                $rule = $ruleOf[(string)$r['item_code']] ?? null;
                if (!$marked && $rule === null) {
                    continue;   // an 'ocr' line of another engine (suggestion S-xx): not this rule's line, never touched
                }
                $ruleLines[] = $r;
                if (!self::isHumanDecidedBoqRow($r)) {
                    if ($marked) {
                        $replaceIds[] = (int)$r['id'];
                    }
                    continue;
                }
                if ($rule !== null && !isset($derived[$rule])) {
                    $zeroedDecided[] = $r + ['marked' => $marked];
                }
            }
            $fmtRow = static fn(array $r): string => (string)$r['item_code'] . ' ×' . rtrim(rtrim(number_format((float)$r['quantity'], 3, '.', ''), '0'), '.');
            $allZero = array_sum($newCounts) === 0;
            $hadSomething = array_sum($prevCounts) > 0 || $ruleLines !== [];
            $countsChanged = $newCounts !== $prevCounts;
            if (!$confirmZero && (($allZero && $hadSomething) || ($zeroedDecided !== [] && $countsChanged))) {
                $what = [];
                if (array_sum($prevCounts) > 0) {
                    $what[] = 'أعداد محفوظة قبل كده (' . implode('، ', array_map(static fn(string $f, int $v): string => "{$f}={$v}", array_keys(array_filter($prevCounts)), array_filter($prevCounts))) . ')';
                }
                if ($ruleLines !== []) {
                    $what[] = 'بنود من قواعد الكروكي: ' . implode('، ', array_map(static fn(array $r): string => $fmtRow($r)
                        . ((string)($r['source_ref'] ?? '') !== self::DRAWING_RULES_SOURCE_REF
                            ? ' (' . (self::isHumanDecidedBoqRow($r) ? 'متراجع من إنسان، ' : '') . 'من مصدر تاني: هيفضل زي ما هو حتى مع التأكيد)'
                            : (self::isHumanDecidedBoqRow($r) ? ' (متراجع من إنسان)' : '')), $ruleLines));
                }
                $head = $allZero
                    ? 'أعداد الكروكي كلها صفر، والأمر عليه ' . implode('، و', $what)
                    : 'العدد اللي بيولّد بند متراجع من إنسان بقى صفر: ' . implode('، ', array_map($fmtRow, $zeroedDecided));
                throw new \RuntimeException($head . '. الحفظ اترفض علشان ما تتصفّرش الأعداد وبنودها من غير قصد. لو ده مقصود، علّم «'
                    . self::CONFIRM_ZERO_LABEL . '» واحفظ تاني');
            }
            if ($confirmZero) {
                foreach ($zeroedDecided as $r) {
                    if ($r['marked']) {
                        $replaceIds[] = (int)$r['id'];
                    }
                }
                sort($replaceIds);
            }

            // (a) no second row on top of a human-decided row of the same code (any source) that stays on the order —
            //     nor on top of an active 'ocr' line of a rule code this rule did not make (a suggestion S-01 K-03
            //     305020102, auto_extracted): G-1 never archives it, so adding the rule line too would count it twice
            $keepRows = $humanRows;
            foreach ($ruleLines as $r) {
                if ((string)($r['source_ref'] ?? '') !== self::DRAWING_RULES_SOURCE_REF && !self::isHumanDecidedBoqRow($r)) {
                    $keepRows[] = $r;
                }
            }
            $kept = [];
            foreach ($keepRows as $r) {
                $rule = $ruleOf[(string)$r['item_code']] ?? null;
                if ($rule === null || in_array((int)$r['id'], $replaceIds, true) || !isset($derived[$rule])) {
                    continue;
                }
                $kept[$rule] ??= ['item_code' => $rule, 'derived_qty' => (float)$derived[$rule][0], 'rows' => []];
                $kept[$rule]['rows'][] = ['id' => (int)$r['id'], 'quantity' => (float)$r['quantity'], 'source' => (string)$r['source']];
            }
            $toAdd = array_diff_key($derived, $kept);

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

            // Replace previous drawing-rule ('ocr') BOQ items — RN-043 §3: each one archived first (never a raw delete), one
            // audit event data.row_archived with the ids; the same set again = nothing archived / added (replaceRows).
            // Only the marked lines of this rule (G-1); a human-decided one (rule (a)) only when the zero save was confirmed.
            $reason = 'D-01..D-07: حفظ أعداد الكروكي — بنود قواعد الكروكي (ocr) القديمة اتأرشفت قبل التوليد من جديد';
            $zeroedMarked = array_values(array_filter($zeroedDecided, static fn(array $r): bool => $r['marked']));
            if ($confirmZero && $zeroedMarked !== []) {
                $reason .= ' (بتأكيد صريح «' . self::CONFIRM_ZERO_LABEL . '»: ' . implode('، ', array_map($fmtRow, $zeroedMarked)) . ')';
            }
            $rep = $this->boqRepo->replaceRows($workOrderId, $replaceIds, function () use ($toAdd, $pricing, $order, $workOrderId, $userId): array {
                $ids = [];
                foreach ($toAdd as $code => [$qty, $note]) {
                    $codeStr = (string)$code;
                    $resolved = $pricing->resolveItemForOrder($codeStr, $order, "بند قاعدة كروكي {$codeStr}", 'EA');
                    $ids[] = $this->boqRepo->addItem($workOrderId, [
                        'contract_item_id'      => $resolved['catalog_id'],
                        'item_code'             => $resolved['target_code'],
                        'description'           => $resolved['description'] ?? "بند قاعدة كروكي {$codeStr}",
                        'unit'                  => $resolved['unit'] ?? 'EA',
                        'quantity'              => (float)$qty,
                        'contractor_unit_price' => $resolved['contractor_price'],
                        'consultant_unit_price' => $resolved['consultant_price'],
                        'source'                => 'ocr',
                        'source_ref'            => self::DRAWING_RULES_SOURCE_REF,
                        'notes'                 => $note,
                    ], $userId);
                }
                return $ids;
            }, $reason, $userId);
            $applied = $rep['unchanged'] ? count($toAdd) : count($rep['added_ids']);

            if ($ownTx) {
                $this->pdo->commit();
            }
            return ['applied' => $applied, 'unchanged' => $rep['unchanged'], 'kept' => array_values($kept)];
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Quick-entry for cables, HDD horizontal drilling, micro-trenching, joints & terminations (Tab 3).
     *
     * @param array<string, mixed> $post
     * @return array{added:int, existing:array<int, array{id:int, item_code:string, quantity:float, message:string}>}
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
            '304010101' => 'تمديد كابل جهد منخفض حتى 185 مم2',
            '304010102' => 'تمديد كابل جهد منخفض أكبر من 185 مم2',
            '304010201' => 'تمديد كابل جهد متوسط حتى 185 مم2',
            '304010202' => 'تمديد كابل جهد متوسط أكبر من 185 مم2',
            '305020102' => 'لحامات جهد متوسط 500 مم2 (13.8 ك.ف)',
            '305020402' => 'نهايات جهد متوسط 500 مم2 (13.8 ك.ف)',
        ];

        $orderStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
        $orderStmt->execute([':id' => $workOrderId]);
        $order = $orderStmt->fetch() ?: ['contract_no' => '', 'price_year' => 2026];

        // All typed quantities are checked first (Helpers::parseUserNumber): one bad value adds nothing at all.
        $qtys = [];
        foreach ($map as $code => $label) {
            $qtys[$code] = Helpers::parseUserNumber($post['extra_' . $code] ?? null, $label);
        }
        $pricing = new PricingService($this->catalogRepo);
        $added = 0;
        $existing = [];
        foreach ($map as $code => $label) {
            $qty = $qtys[$code];
            if ($qty === null || $qty <= 0) {
                continue;
            }
            $codeStr = (string)$code;
            $resolved = $pricing->resolveItemForOrder($codeStr, $order, $label, 'M');
            // ق-ط (2): one line per item — an item already on the order is skipped and reported, its line untouched
            $found = $this->existingLineFor($workOrderId, $resolved);
            if ($found !== null) {
                $existing[] = $found;
                continue;
            }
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

        return ['added' => $added, 'existing' => $existing];
    }

    /**
     * Quick-entry for SEC Soil, Asphalt & Compaction Lab Tests Certificate (شهادة اختبارات التربة والإسفلت).
     * ق-ط (2): an item already on the order is not added a second time nor summed — skipped and reported (existingLineFor).
     *
     * @param array<string, mixed> $post
     * @return array{added:int, existing:array<int, array{id:int, item_code:string, quantity:float, message:string}>}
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

        // All typed counts are checked first (Helpers::parseUserNumber): one bad value adds nothing at all.
        $qtys = [];
        foreach ($labMap as $code => $label) {
            $qtys[$code] = Helpers::parseUserNumber($post['lab_' . $code] ?? null, $label);
        }
        // decision ق1: the lab items are 2021 items cancelled from the 2026 contract — never added on a 2026 order
        // (nothing is added at all, like a bad value; the route shows the message)
        $year = PricingService::detectPriceYear($order);
        foreach ($labMap as $code => $label) {
            if (($qtys[$code] ?? 0) > 0 && CatalogRepository::isCancelledCodeForYear((string)$code, $year)) {
                throw new \InvalidArgumentException('بنود المختبر (307…) ملغية من عقد 2026 ومالهاش سعر فيه — ما بتتضافش على أمر عقد ' . $year
                    . ' (قرار الأسعار ق1). شهادة المختبر بتتسعّر على أمر عقد 2021 بس');
            }
        }
        $pricing = new PricingService($this->catalogRepo);
        $added = 0;
        $existing = [];
        foreach ($labMap as $code => $label) {
            $qty = $qtys[$code];
            if ($qty === null || $qty <= 0) {
                continue;
            }
            $codeStr = (string)$code;
            $resolved = $pricing->resolveItemForOrder($codeStr, $order, $label, 'EA');
            $found = $this->existingLineFor($workOrderId, $resolved);
            if ($found !== null) {
                $existing[] = $found;
                continue;
            }

            $this->boqRepo->addItem($workOrderId, [
                'contract_item_id'      => $resolved['catalog_id'],
                'item_code'             => $resolved['target_code'],
                'description'           => $resolved['description'] ?? $label,
                'unit'                  => $resolved['unit'] ?? 'EA',
                'quantity'              => $qty,
                'contractor_unit_price' => $resolved['contractor_price'],
                'consultant_unit_price' => $resolved['consultant_price'],
                'source'                => 'manual',
                'source_ref'            => self::LAB_CERT_SOURCE_REF,
                'notes'                 => "بند شهادة مختبر ({$label})",
            ], $userId);
            $added++;
        }

        return ['added' => $added, 'existing' => $existing];
    }

    /**
     * ق-ط (2) (docs/owner_questions_from_refs_2026-12-09.md, type A — «سطر واحد لكل بند»; RN-008 / RN-020, V-27 stays the
     * guard): a quick-add / lab entry whose item is already on the order is never a second line, and never summed onto the
     * existing one — the same piece of work keeps the stronger source, whatever that line's source is (manual, owner
     * decision, user_reviewed, engine / rules, lab). The entry is skipped and reported, the line is not touched (no
     * updateItem); the person changes the line from the BOQ if needed. A second submit of the same form changes nothing.
     * The drawing reader's proposal (POST /orders/{id}/drawing/propose) uses the same check: a symbol count whose item is
     * already on the order is not a second line (#172 2026-12-10: SP count=19 doubled 305020102 to 38).
     *
     * @param array<string, mixed> $resolved PricingService::resolveItemForOrder result
     * @return array{id:int, item_code:string, quantity:float, message:string}|null null = no line of that item on the order
     */
    public function existingLineFor(int $workOrderId, array $resolved): ?array
    {
        $st = $this->pdo->prepare('SELECT id, item_code, quantity FROM wo_boq_items WHERE work_order_id = :wo
            AND (item_code = :c OR (:cid IS NOT NULL AND contract_item_id = :cid2)) ORDER BY id LIMIT 1');
        $cid = $resolved['catalog_id'] === null ? null : (int)$resolved['catalog_id'];
        $st->execute([':wo' => $workOrderId, ':c' => (string)$resolved['target_code'], ':cid' => $cid, ':cid2' => $cid]);
        $line = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($line)) {
            return null;
        }
        $q = rtrim(rtrim(number_format((float)$line['quantity'], 3, '.', ''), '0'), '.');
        return ['id' => (int)$line['id'], 'item_code' => (string)$line['item_code'], 'quantity' => (float)$line['quantity'],
            'message' => "البند {$line['item_code']} موجود في المقايسة (سطر #{$line['id']}، الكمية {$q}) — عدّله من المقايسة لو محتاج"];
    }

    /**
     * The approved snapshot: totals in wo_versions + every BOQ line as approved in wo_version_items (migration 029), so
     * the approved lines stay readable after a new revision changes them. Called by WorkOrderRepository::changeStatus
     * inside the approval transaction.
     */
    public function recordApprovedVersion(array $order, int $userId, string $note = ''): void
    {
        // decision D4 (review H2): the version holds the counted lines only — a line excluded from the totals (panel 13a)
        // is not copied — and its totals / line count are those lines' own sum (CalculationEngine::summarizeBoq)
        $counted = $this->boqRepo->hasExcludedColumn() ? ' AND ' . CalculationEngine::countedSql() : '';
        $sumStmt = $this->pdo->prepare("SELECT quantity, contractor_unit_price, consultant_unit_price FROM wo_boq_items WHERE work_order_id = :wo_id{$counted}");
        $sumStmt->execute([':wo_id' => (int)$order['id']]);
        $sum = CalculationEngine::summarizeBoq($sumStmt->fetchAll());
        $order['contractor_total'] = $sum['contractor_subtotal'];
        $order['consultant_total'] = $sum['consultant_subtotal'];
        $order['items_count'] = $sum['items_count'];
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
        $items = $this->pdo->prepare('
            INSERT INTO wo_version_items (
                version_id, boq_item_id, contract_item_id, item_code, description, unit, quantity, contractor_unit_price,
                consultant_unit_price, contractor_line_total, consultant_line_total, source, source_ref, rule_version
            )
            SELECT :vid, id, contract_item_id, item_code, description, unit, quantity, contractor_unit_price,
                   consultant_unit_price, contractor_line_total, consultant_line_total, source, source_ref, rule_version
            FROM wo_boq_items WHERE work_order_id = :wo_id' . $counted . ' ORDER BY id
        ');
        $items->execute([':vid' => (int)$this->pdo->lastInsertId(), ':wo_id' => (int)$order['id']]);
    }
}
