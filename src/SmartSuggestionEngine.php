<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * MI PRO — Proactive Intelligence & Smart Auto-Completion Engine
 * Surpasses Maayar by automatically inferring missing works, quantities, and order metadata
 * from SAP materials, AutoCAD sketch symbols (AS/NG/T/I/CP + 9X/6X + 2M/4M + SP),
 * trench lengths, and SEC engineering standards — while strictly honoring Principles 3, 4 & 5:
 *  - Every suggestion carries an explicit engineering formula & source provenance.
 *  - Never silently fabricates 0s or overwrites human-entered fields.
 *  - One-click acceptance logs to audit_events and respects D-09 verification governance.
 */
final class SmartSuggestionEngine
{
    /**
     * Official SEC Handbook §6 (Page 4) Exact Material Code <-> Work Item Mapping.
     * Supports both 7-digit (8114004) and leading-zero 8-digit (08114004) SAP codes.
     *
     * @var array<string, array{boq_code:string,label:string,exclude_wo_types?:array<int,string>}>
     */
    public const MATERIAL_TO_BOQ_MAP = [
        '8114004' => ['boq_code' => '304010202', 'label' => 'تمديد كابل ج.متوسط 3×500 (الكمية = المنفذ بلا سماحية)'],
        '8113005' => ['boq_code' => '304010203', 'label' => 'تمديد كابل ج.متوسط مفرد'],
        '8111005' => ['boq_code' => '304010101', 'label' => 'تمديد كابل ج.منخفض 70/185', 'exclude_wo_types' => ['401', '801']],
        '8111006' => ['boq_code' => '304010101', 'label' => 'تمديد كابل ج.منخفض 70/185', 'exclude_wo_types' => ['401', '801']],
        '8111007' => ['boq_code' => '304010102', 'label' => 'تمديد كابل ج.منخفض 300'],
        '8121150' => ['boq_code' => '305020102', 'label' => 'وصلة مستقيمة 15 ك.ف'],
        '8121156' => ['boq_code' => '305020201', 'label' => 'وصلة انتقالية 15 ك.ف'],
        '8121037' => ['boq_code' => '305020405', 'label' => 'نهاية Elbow'],
        '8121144' => ['boq_code' => '305020402', 'label' => 'نهاية طرفية 15 ك.ف أكبر من 185'],
        '8121151' => ['boq_code' => '305020402', 'label' => 'نهاية طرفية 15 ك.ف أكبر من 185'],
        '8121152' => ['boq_code' => '305020402', 'label' => 'نهاية طرفية 15 ك.ف أكبر من 185'],
        '8121008' => ['boq_code' => '305010301', 'label' => 'نهاية ج.منخفض حتى 185'],
        '8121009' => ['boq_code' => '305010301', 'label' => 'نهاية ج.منخفض حتى 185'],
        '8121010' => ['boq_code' => '305010302', 'label' => 'نهاية ج.منخفض أكبر من 185'],
        '8121002' => ['boq_code' => '305010101', 'label' => 'وصلة ج.منخفض حتى 185'],
        '8121003' => ['boq_code' => '305010102', 'label' => 'وصلة ج.منخفض أكبر من 185'],
    ];

    /**
     * SEC YSMS0H9 MAT GROUP (كود المجموعة) -> Default Execution BOQ Code Fallback Map.
     * Enables mapping even previously unseen SAP material codes via their SEC MAT GROUP prefix!
     *
     * @var array<string, array{boq_code:string,label:string}>
     */
    public const MAT_GROUP_TO_BOQ_MAP = [
        '1010102' => ['boq_code' => '304010202', 'label' => 'كابل جهد متوسط (مجموعة 1010102)'],
        '1010202' => ['boq_code' => '305020102', 'label' => 'وصلة جهد متوسط (مجموعة 1010202)'],
        '1010302' => ['boq_code' => '305020402', 'label' => 'نهاية طرفية جهد متوسط (مجموعة 1010302)'],
        '1010101' => ['boq_code' => '304010101', 'label' => 'كابل جهد منخفض (مجموعة 1010101)'],
        '1010201' => ['boq_code' => '305010101', 'label' => 'وصلة جهد منخفض (مجموعة 1010201)'],
        '1010301' => ['boq_code' => '305010301', 'label' => 'نهاية جهد منخفض (مجموعة 1010301)'],
    ];

    /**
     * Official SEC Handbook §13 (Page 9, Procedure 3-2-2) Approval Authority Matrix.
     *
     * @return array{level:string,tier:int,tech_report_required:bool,note:string}
     */
    public static function approvalAuthority(float $originalAmount, ?float $variancePct = null): array
    {
        $tier = 1;
        if ($originalAmount > 50_000_000.0) {
            $tier = 4;
        } elseif ($originalAmount > 10_000_000.0) {
            $tier = 3;
        } elseif ($originalAmount > 1_000_000.0) {
            $tier = 2;
        }
        $needsTechReport = ($variancePct !== null && abs($variancePct) > 30.0);
        if ($needsTechReport && $tier < 4) {
            $tier++;
        }
        $labels = [
            1 => 'مدير إدارة كهرباء رئيسية (حتى 1 مليون ر.س)',
            2 => 'رئيس القطاع — نائب الرئيس للتوزيع وخدمات المشتركين (حتى 10 مليون ر.س)',
            3 => 'نائب الرئيس التنفيذي للتوزيع (حتى 50 مليون ر.س)',
            4 => 'الرئيس التنفيذي (أكثر من 50 مليون ر.س)',
        ];
        return [
            'level'                => $labels[$tier],
            'tier'                 => $tier,
            'tech_report_required' => $needsTechReport,
            'note'                 => $needsTechReport
                ? 'التعديل يتجاوز 30%: يلزم إعداد «تقرير فني» وترتفع صلاحية الاعتماد درجة.'
                : 'صلاحية الاعتماد وفق إجراء (3-2-2) لقيمة المقايسة.',
        ];
    }

    /**
     * Engineer-instruction Cable Allowances Calculator (كشف النهايات والسماحات v4).
     * Clearly separated from billed cable pulling (which equals As-Built net without allowance).
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $ocrResults
     * @return array{lv_ends_m:float,mv_ends_m:float,sp_m:float,total_allowance_m:float,sp_count:int,mv_500_ends:float,lv_joints:float}
     */
    public static function computeCableAllowances(array $boqItems, array $ocrResults): array
    {
        $lvJoints = 0.0;
        $mv500Ends = 0.0;
        $spFromBoq = 0.0;
        foreach ($boqItems as $bi) {
            $c = strtoupper(trim((string)$bi['item_code']));
            $q = (float)$bi['quantity'];
            if ($c === '305010101' || $c === '305010102') {
                $lvJoints += $q;
            } elseif ($c === '305020402') {
                $mv500Ends += $q;
            } elseif ($c === '305020102') {
                $spFromBoq += $q;
            }
        }
        $spFromOcr = 0;
        foreach ($ocrResults as $o) {
            $items = json_decode((string)($o['extracted_items_json'] ?? '[]'), true) ?: [];
            foreach ($items as $it) {
                if (preg_match('/^SP:\s*count=(\d+)/', (string)($it['context'] ?? ''), $m)) {
                    $spFromOcr = max($spFromOcr, (int)$m[1]);
                }
            }
        }
        $spCount = max((int)round($spFromBoq), $spFromOcr);
        $lvEndsM = round($lvJoints * 5.0, 2);      // 2.5m per side = 5m per LV feeder joint
        $mvEndsM = round($mv500Ends * 3.0, 2);     // 3m per MV 500 termination
        $spM     = round($spCount * 2.0, 2);       // 1m per side = 2m per SP splice point
        return [
            'lv_ends_m'         => $lvEndsM,
            'mv_ends_m'         => $mvEndsM,
            'sp_m'              => $spM,
            'total_allowance_m' => round($lvEndsM + $mvEndsM + $spM, 2),
            'sp_count'          => $spCount,
            'mv_500_ends'       => $mv500Ends,
            'lv_joints'         => $lvJoints,
        ];
    }

    /**
     * Loads empirically mined WO Type -> BOQ / Material frequency rules from real historical SEC certificates.
     *
     * @return array<string, mixed>|null
     */
    public static function historicalRulesForType(string $woType): ?array
    {
        static $cache = null;
        if ($cache === null) {
            $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'historical_wo_rules.json';
            $cache = is_file($path) ? (json_decode((string)file_get_contents($path), true) ?: []) : [];
        }
        $key = trim($woType);
        return ($key !== '' && isset($cache[$key]) && is_array($cache[$key])) ? $cache[$key] : null;
    }

    /**
     * Reverse Suggestion Engine (العكس: اقتراح مواد SAP المتوقعة من بنود بيان الأعمال).
     *
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $materials
     * @return array<int, array{material_code:string,boq_code:string,expected_qty:float,label:string}>
     */
    public static function buildReverseMaterialSuggestions(array $boqItems, array $materials): array
    {
        $presentMats = [];
        foreach ($materials as $m) {
            $norm = ltrim(strtoupper(trim((string)($m['material_code'] ?? ''))), '0');
            if ($norm !== '') {
                $presentMats[$norm] = true;
            }
        }
        $boqToMat = [];
        foreach (self::MATERIAL_TO_BOQ_MAP as $matCode => $info) {
            $matCodeStr = (string)$matCode;
            if (!isset($boqToMat[$info['boq_code']])) {
                $boqToMat[$info['boq_code']] = ['material_code' => $matCodeStr, 'label' => $info['label']];
            }
        }
        $out = [];
        foreach ($boqItems as $bi) {
            $bc = strtoupper(trim((string)$bi['item_code']));
            if (!isset($boqToMat[$bc])) {
                continue;
            }
            $mc = $boqToMat[$bc]['material_code'];
            if (isset($presentMats[$mc])) {
                continue;
            }
            $out[] = [
                'material_code' => $mc,
                'boq_code'      => $bc,
                'expected_qty'  => round((float)$bi['quantity'], 3),
                'label'         => $boqToMat[$bc]['label'],
            ];
            $presentMats[$mc] = true;
        }
        return $out;
    }

    public function __construct(
        private readonly PDO $pdo,
        private readonly CatalogRepository $catalogRepo,
        private readonly BoqRepository $boqRepo,
        private readonly AuditLogger $auditLogger
    ) {
    }

    /**
     * Auto-fills ONLY empty metadata fields on a work order using OCR text, SAP materials, and BOQ items.
     * Never overwrites existing non-empty user values (Principle 4 & 5).
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $ocrResults
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array<string, mixed>> $trenchRows
     * @return array{updated_fields:array<string,string>}
     */
    public function autoFillOrderMetadata(
        array $order,
        array $ocrResults,
        array $materials,
        array $trenchRows
    ): array {
        $orderId = (int)$order['id'];
        $updates = [];

        $combinedText = '';
        $detectedType = null;
        foreach ($ocrResults as $o) {
            $combinedText .= "\n" . (string)($o['extracted_text'] ?? '');
            if ($detectedType === null && !empty($o['detected_wo_type'])) {
                $detectedType = (string)$o['detected_wo_type'];
            }
        }

        // 1. WO Type (if missing or 'غير محدد')
        $curType = trim((string)($order['wo_type'] ?? ''));
        if (($curType === '' || $curType === 'غير محدد') && $detectedType !== null) {
            $updates['wo_type'] = $detectedType;
        }

        // 2. Contract No + Price Year (auto-binds 2021 for 4400014765/4400008652 from Balady permits / OCR)
        $curContract = trim((string)($order['contract_no'] ?? ''));
        if ($curContract === '') {
            if (preg_match('/\b(4400014765|4400008652|4400023690)\b/', $combinedText, $cm)) {
                $updates['contract_no'] = $cm[1];
            } else {
                $updates['contract_no'] = '4400023690';
            }
            if (in_array($updates['contract_no'], ['4400014765', '4400008652'], true)) {
                $updates['price_year'] = '2021';
                $updates['price_list_ref'] = 'العقد الموحد 2021';
            }
        }

        // 3. Station No (detect S-7489, S/13635, محطة 45133, etc.)
        $curStation = trim((string)($order['station_no'] ?? ''));
        if ($curStation === '' && $combinedText !== '') {
            if (preg_match('/\bS[-\/](\d{3,6})\b/i', $combinedText, $sm)) {
                $updates['station_no'] = 'S-' . $sm[1];
            } elseif (preg_match('/محط[ةه]\s*[:#\-]?\s*([A-Z0-9\-\/]{3,16})/iu', $combinedText, $sm)) {
                $cand = trim($sm[1]);
                if ($cand !== '0000' && $cand !== '0') {
                    $updates['station_no'] = $cand;
                }
            }
        }

        // 4. Location / District (detect common Jeddah/KSA neighborhoods if blank)
        $curLoc = trim((string)($order['location'] ?? ''));
        if ($curLoc === '' && $combinedText !== '') {
            $districts = ['النزلة', 'الحمدانية', 'أبحر', 'الصفا', 'المروة', 'الروضة', 'السلامة', 'النعيم', 'الفيصلية', 'العزيزية', 'الجامعة', 'النسيم', 'السامر', 'الأجاويد', 'السنابل', 'بريمان', 'ذهبان', 'رابغ', 'مكة', 'الطائف', 'الرياض'];
            foreach ($districts as $d) {
                if (mb_stripos($combinedText, $d, 0, 'UTF-8') !== false) {
                    $updates['location'] = 'جدة — حي ' . $d;
                    break;
                }
            }
        }

        // 5. Auto-synthesized Engineering Project Name (if blank and we have trenches or materials)
        $curProj = trim((string)($order['project_name'] ?? ''));
        if ($curProj === '') {
            $parts = [];
            $totalCableM = 0.0;
            $totalKits = 0.0;
            foreach ($materials as $m) {
                $descUp = strtoupper((string)($m['description'] ?? ''));
                $net = (float)($m['net_qty'] ?? 0);
                if ($net <= 0) {
                    continue;
                }
                if (str_contains($descUp, 'CABLE') || str_contains($descUp, 'كابل') || str_contains($descUp, 'كيبل')) {
                    $totalCableM += $net;
                } elseif (str_contains($descUp, 'JOINT') || str_contains($descUp, 'SPLICE') || str_contains($descUp, 'TERM')) {
                    $totalKits += $net;
                }
            }
            $totalTrenchM = 0.0;
            foreach ($trenchRows as $tr) {
                $totalTrenchM += (float)($tr['length_m'] ?? 0);
            }
            if ($totalCableM > 0) {
                $parts[] = 'تمديد كابلات بطول ' . number_format($totalCableM, 0) . 'م';
            }
            if ($totalTrenchM > 0) {
                $parts[] = 'حفريات بطول ' . number_format($totalTrenchM, 0) . 'م';
            }
            if ($totalKits > 0) {
                $parts[] = number_format($totalKits, 0) . ' وصلة/نهاية';
            }
            if ($parts !== []) {
                $updates['project_name'] = Helpers::strSub(implode(' · ', $parts), 0, 200);
            }
        }

        if ($updates !== []) {
            $sets = [];
            $params = [':id' => $orderId];
            foreach ($updates as $col => $val) {
                $sets[] = "{$col} = :{$col}";
                $params[":{$col}"] = $val;
            }
            $sql = 'UPDATE work_orders SET ' . implode(', ', $sets) . ' WHERE id = :id';
            $this->pdo->prepare($sql)->execute($params);
        }

        return ['updated_fields' => $updates];
    }

    /**
     * Generates concrete, priced, provenance-backed BOQ suggestions from ALL order data:
     *  - SAP / Order Materials -> Cable pulling, straight joints, terminations, ducts, pillars, transformers
     *  - AutoCAD Sketch OCR -> SP joints, CP crossing PVC ducts
     *  - MV Terminations / Cables -> SEC Mandatory MV Wave & Partial Discharge Tests (311000016, 311000018)
     *  - Asphalt Trench Length -> SEC Soil/Asphalt Lab Tests (307010005, 307040001, 307040003)
     * Excludes any item code already present in the order's BOQ so suggestions stay clean & actionable.
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $materials
     * @param array<int, array<string, mixed>> $sapMatched
     * @param array<int, array<string, mixed>> $trenchRows
     * @param array<int, array<string, mixed>> $ocrResults
     * @return array<int, array{
     *   key:string,
     *   category:string,
     *   item_code:string,
     *   description:string,
     *   unit:string,
     *   quantity:float,
     *   contractor_unit_price:?float,
     *   consultant_unit_price:?float,
     *   estimated_total:float,
     *   reason:string,
     *   source_tag:string
     * }>
     */
    public function buildSuggestions(
        array $order,
        array $boqItems,
        array $materials,
        array $sapMatched,
        array $trenchRows,
        array $ocrResults
    ): array {
        $existingCodes = [];
        foreach ($boqItems as $b) {
            $existingCodes[strtoupper(trim((string)$b['item_code']))] = (float)$b['quantity'];
        }

        $candidates = []; // keyed by item_code to merge duplicates cleanly
        $addCandidate = static function (string $code, float $qty, string $category, string $reason, string $sourceTag) use (&$candidates, $existingCodes): void {
            $code = strtoupper(trim($code));
            if ($qty <= 0 || isset($existingCodes[$code])) {
                return;
            }
            if (!isset($candidates[$code])) {
                $candidates[$code] = [
                    'code'       => $code,
                    'qty'        => round($qty, 3),
                    'category'   => $category,
                    'reason'     => $reason,
                    'source_tag' => $sourceTag,
                ];
            } else {
                // Keep the higher-confidence or summed quantity cleanly without double-counting identical sources
                if ($candidates[$code]['source_tag'] === $sourceTag) {
                    $candidates[$code]['qty'] = round($candidates[$code]['qty'] + $qty, 3);
                    $candidates[$code]['reason'] .= ' + ' . $reason;
                }
            }
        };

        // Merge order materials + central SAP matched movements (avoid duplicate material codes)
        $allMats = [];
        foreach ($materials as $m) {
            $mc = strtoupper(trim((string)($m['material_code'] ?? '')));
            if ($mc !== '') {
                $allMats[$mc] = $m;
            }
        }
        foreach ($sapMatched as $sm) {
            $mc = strtoupper(trim((string)($sm['material_code'] ?? '')));
            if ($mc !== '' && !isset($allMats[$mc])) {
                $allMats[$mc] = $sm;
            }
        }

        // -----------------------------------------------------------------
        // 1. SAP Materials -> Direct SEC Execution Works (§6 Exact Table + Semantic Fallback)
        // -----------------------------------------------------------------
        $woType = trim((string)($order['wo_type'] ?? ''));
        $priceYear = CatalogRepository::detectPriceYear($order);
        $mvTermCountFromSap = 0.0;
        $hasMvCable = false;

        foreach ($allMats as $mc => $m) {
            $mcStr = (string)$mc;
            $desc = strtoupper((string)($m['description'] ?? ''));
            $normCode = ltrim($mcStr, '0');
            $net = (float)($m['net_qty'] ?? ((float)($m['disbursed_qty'] ?? 0) - (float)($m['returned_qty'] ?? 0)));
            if ($net <= 0) {
                continue;
            }

            // 1A. Official SEC Handbook §6 Exact Material-Code Mapping
            if (isset(self::MATERIAL_TO_BOQ_MAP[$normCode])) {
                $mapEntry = self::MATERIAL_TO_BOQ_MAP[$normCode];
                $excludedTypes = $mapEntry['exclude_wo_types'] ?? [];
                if (in_array($woType, $excludedTypes, true)) {
                    // Per SEC Handbook §6: Meter orders 401 & 801 do NOT bill LV cable pulling!
                    continue;
                }
                $boqCode = $mapEntry['boq_code'];
                if ($boqCode === '304010202' || $boqCode === '304010203') {
                    $hasMvCable = true;
                }
                if ($boqCode === '305020402' || $boqCode === '305020405') {
                    $mvTermCountFromSap += $net;
                }
                $addCandidate($boqCode, $net, 'ربط رسمي من كشف المواد (SAP)', "مادة {$mc} ← {$mapEntry['label']} (صافي {$net})", 'sap');
                continue;
            }

            // 1A-2. SEC YSMS0H9 MAT GROUP Fallback (maps unseen material codes via 7-digit MAT GROUP prefix)
            $matNoteStr = (string)($m['notes'] ?? '') . ' ' . $desc;
            if (preg_match('/(1010[1-3]0[12])\d{3}/', $matNoteStr, $mgm) && isset(self::MAT_GROUP_TO_BOQ_MAP[$mgm[1]])) {
                $mgEntry = self::MAT_GROUP_TO_BOQ_MAP[$mgm[1]];
                $addCandidate($mgEntry['boq_code'], $net, 'ربط تلقائي عبر كود المجموعة (MAT GROUP)', "مادة {$mc} · مجموعة {$mgm[0]} ← {$mgEntry['label']} (صافي {$net})", 'sap');
                continue;
            }

            // 1B. Semantic Description Fallback (for unlisted SAP material codes)
            if (str_contains($desc, 'CABLE') && (str_contains($desc, '15KV') || str_contains($desc, '13.8') || str_contains($desc, '33KV'))) {
                $hasMvCable = true;
                $cCode = (str_contains($desc, '500') || str_contains($desc, '300')) ? '304010202' : '304010201';
                $addCandidate($cCode, $net, 'مقترح بالوصف من المواد (يحتاج تأكيد)', "مادة SAP ({$mc}): كابل ج.متوسط بصافي {$net}م", 'sap');
            } elseif (str_contains($desc, 'CABLE') && (str_contains($desc, '1KV') || str_contains($desc, '600V') || str_contains($desc, '4X') || str_contains($desc, '4C'))) {
                if (!in_array($woType, ['401', '801'], true)) {
                    $cCode = str_contains($desc, '300') ? '304010102' : '304010101';
                    $addCandidate($cCode, $net, 'مقترح بالوصف من المواد (يحتاج تأكيد)', "مادة SAP ({$mc}): كابل ج.منخفض بصافي {$net}م", 'sap');
                }
            } elseif ((str_contains($desc, 'JOINT') || str_contains($desc, 'SPLICE')) && (str_contains($desc, '15KV') || str_contains($desc, '500') || str_contains($desc, '300'))) {
                $addCandidate('305020102', $net, 'مقترح بالوصف من المواد (يحتاج تأكيد)', "مادة SAP ({$mc}): وصلة ج.متوسط بصافي {$net}", 'sap');
            } elseif (str_contains($desc, 'TERM KIT') || (str_contains($desc, 'TERMINATION') && str_contains($desc, '15KV'))) {
                $mvTermCountFromSap += $net;
                $addCandidate('305020402', $net, 'مقترح بالوصف من المواد (يحتاج تأكيد)', "مادة SAP ({$mc}): نهاية ج.متوسط بصافي {$net}", 'sap');
            } elseif ((str_contains($desc, 'DUCT') || str_contains($desc, 'PVC') || str_contains($desc, 'CONDUIT')) && str_contains($desc, '6')) {
                $addCandidate('302010002', $net, 'بنود من المواد (SAP)', "مادة SAP ({$mc}): مواسير 6 بوصة بصافي {$net}", 'sap');
            } elseif (str_contains($desc, 'PILLAR') || str_contains($desc, 'كابين')) {
                $pillarCode = $priceYear === 2021 ? '309010515' : '308010515';
                $addCandidate($pillarCode, $net, "بنود من المواد (SAP — {$priceYear})", "مادة SAP ({$mc}): تركيب كابينة توزيع ({$net})", 'sap');
                $addCandidate('102000002', $net, 'بند فني إضافي ملازم (GIS)', "رفع مساحي GIS لـ {$net} كابينة توزيع أرضية", 'rules');
            } elseif (str_contains($desc, 'TRANSFORMER') || str_contains($desc, 'PACKAGE SUB') || str_contains($desc, 'محول')) {
                $txCode  = $priceYear === 2021 ? '308020101' : '307020101';
                $grdCode = $priceYear === 2021 ? '310020001' : '309020001';
                $addCandidate($txCode, $net, "بنود من المواد (SAP — {$priceYear})", "مادة SAP ({$mc}): تركيب محول/محطة ({$net})", 'sap');
                $addCandidate($grdCode, $net, 'بند فني إضافي ملازم (تأريض SEC-08)', "تأريض {$net} محطة/محول وفق نموذج SEC-08", 'rules');
                $addCandidate('102000002', $net, 'بند فني إضافي ملازم (GIS)', "رفع مساحي GIS لـ {$net} محطة/محول أرضي", 'rules');
            } elseif (str_contains($desc, 'RMU') || str_contains($desc, 'RING MAIN')) {
                $rmuCode = $priceYear === 2021 ? '309020101' : '308020101';
                $baseCode = $priceYear === 2021 ? '308020101' : '307020101';
                $grdCode = $priceYear === 2021 ? '310020001' : '309020001';
                $addCandidate($rmuCode, $net, 'بنود من المواد (SAP)', "مادة SAP ({$mc}): تركيب RMU ({$net}) — قائمة {$priceYear}", 'sap');
                $addCandidate($baseCode, $net, 'مقترح مرتبط بمعدة (يحتاج تأكيد)', "قاعدة خرسانية لـ {$net} وحدة RMU (قائمة {$priceYear})", 'rules');
                $addCandidate($grdCode, $net, 'مقترح مرتبط بمعدة (يحتاج تأكيد)', "تأريض {$net} وحدة RMU (قائمة {$priceYear})", 'rules');
                $addCandidate('102000002', $net, 'بند فني إضافي ملازم (GIS)', "رفع مساحي GIS لـ {$net} وحدة RMU", 'rules');
            } elseif (str_contains($desc, 'METER BOX') || str_contains($desc, 'صندوق عداد')) {
                if ($priceYear === 2026) {
                    $addCandidate('507000001', $net, 'قاعدة العدادات (4400023690)', "تأريض صناديق العدادات = عدد الصناديق ({$net}) — راجع إذا كانت التربة صخرية", 'rules');
                }
                $addCandidate('102000003', $net, 'بند فني إضافي ملازم (GIS)', "رفع مساحي GIS لـ {$net} عداد", 'rules');
            }
        }

        // Meter WO Type GIS auto-suggestion
        if (in_array($woType, ['401', '402', '801', '804'], true) && !isset($candidates['102000003'])) {
            $addCandidate('102000003', 1.0, 'بند فني إضافي ملازم (أمر عداد)', "رفع مساحي GIS للعداد لأمر النوع {$woType} (أكّد عدد العدادات)", 'rules');
        }

        // -----------------------------------------------------------------
        // 2. AutoCAD Sketch OCR -> SP Joints, 9X5P Crossing Ducts & Scanned Lab Certificate PDFs
        // -----------------------------------------------------------------
        $spFromOcr = 0;
        $crossingPipeM = 0.0;
        $labCertItems = [];
        foreach ($ocrResults as $o) {
            $items = json_decode((string)($o['extracted_items_json'] ?? '[]'), true) ?: [];
            foreach ($items as $it) {
                $ctx = (string)($it['context'] ?? '');
                if (preg_match('/^SP:\s*count=(\d+)/', $ctx, $m)) {
                    $spFromOcr = max($spFromOcr, (int)$m[1]);
                } elseif (preg_match('/^CROSSING:\s*total_pipe_m=(\d+(?:\.\d+)?)/', $ctx, $m)) {
                    $crossingPipeM += (float)$m[1];
                } elseif (preg_match('/^LAB_CERT:\s*(3070\d{5})=(\d+)/', $ctx, $m)) {
                    $labCertItems[$m[1]] = (float)$m[2];
                }
            }
        }
        if ($spFromOcr > 0 && !isset($candidates['305020102'])) {
            $addCandidate('305020102', (float)$spFromOcr, 'مشتق من الكروكي (يحتاج تأكيد)', "رُصدت {$spFromOcr} نقطة لحام (SP) على الكروكي", 'ocr');
        }
        if ($crossingPipeM > 0) {
            $addCandidate('302010002', round($crossingPipeM, 2), 'مشتق من رموز العبور (9X*P)', "مجموع أطوال مواسير العبور بالكروكي = {$crossingPipeM}م — راجع المقاس 6\"/4\"", 'ocr');
        }
        // Highest-priority exact lab test items extracted directly from a scanned Lab Certificate PDF!
        foreach ($labCertItems as $lcCode => $lcQty) {
            $addCandidate((string)$lcCode, $lcQty, 'مستخرج مباشرة من شهادة المختبر PDF', "قراءة دقيقة من شهادة المختبر المرفقة: {$lcQty} عينة/اختبار", 'ocr');
        }

        // -----------------------------------------------------------------
        // 3. Contract-Year Specific MV Cable Tests (§9-9: 2026=310000020/23 vs 2021=311000016/18)
        // -----------------------------------------------------------------
        $mvTermsInBoq = $existingCodes['305020402'] ?? ($existingCodes['305020401'] ?? 0.0);
        $effectiveTerms = $mvTermsInBoq > 0 ? $mvTermsInBoq : $mvTermCountFromSap;
        $mvTestQty = $effectiveTerms >= 2 ? (float)max(1, (int)floor($effectiveTerms / 2)) : ($hasMvCable ? 1.0 : 0.0);
        if ($mvTestQty > 0) {
            $vlfCode = $priceYear === 2021 ? '311000016' : '310000020';
            $pdCode  = $priceYear === 2021 ? '311000018' : '310000023';
            $addCandidate($vlfCode, $mvTestQty, "اختبارات تشغيلية ({$priceYear} — يحتاج تأكيد)", "اختبار كابل ضغط متوسط VLF/موجات: {$mvTestQty} مسار (بلا مستند اختبار — أكّد العدد أو ألغِ)", 'rules');
            $addCandidate($pdCode, $mvTestQty, "اختبارات تشغيلية ({$priceYear} — يحتاج تأكيد)", "اختبار التفريغ الجزئي PD لكابل الجهد المتوسط: {$mvTestQty} مسار (يحتاج تأكيد من تقرير الاختبار)", 'rules');
        }

        // -----------------------------------------------------------------
        // 4. Soil & Asphalt Lab Tests (suggested with explicit review tag — never silent!)
        // -----------------------------------------------------------------
        $asphaltM = 0.0;
        $tileM = 0.0;
        $totalTrenchM = 0.0;
        foreach ($trenchRows as $tr) {
            $len = (float)($tr['length_m'] ?? 0);
            $totalTrenchM += $len;
            $ly = (string)($tr['street_layer'] ?? '');
            if (str_contains($ly, 'إسفلت')) {
                $asphaltM += $len;
            } elseif ($ly === 'بلاط' || $ly === 'صبات') {
                $tileM += $len;
            }
        }
        if ($totalTrenchM >= 50.0) {
            $soilTests = (float)max(1, (int)ceil($totalTrenchM / 100.0));
            $addCandidate('307010005', $soilTests, 'مختبر مقترح (يُؤكّد من شهادة المختبر)', "تقدير أولي دك تربة (1/100م × " . round($totalTrenchM, 1) . "م = {$soilTests}) — طابق مع شهادة المختبر", 'rules');
        }
        if ($asphaltM >= 50.0) {
            $asphaltTests = (float)max(1, (int)ceil($asphaltM / 400.0));
            $addCandidate('307040001', $asphaltTests, 'مختبر مقترح (يُؤكّد من شهادة المختبر)', "تقدير أولي قوالب إسفلت (1/400م × " . round($asphaltM, 1) . "م = {$asphaltTests}) — طابق مع شهادة المختبر", 'rules');
            $addCandidate('307020001', $asphaltTests, 'مختبر مقترح (يُؤكّد من شهادة المختبر)', "تقييم رش MC1/RC2 ({$asphaltTests} موقع) — طابق مع شهادة المختبر", 'rules');
            if ($asphaltM >= 200.0) {
                $marshallQty = (float)max(1, (int)ceil($asphaltM / 650.0));
                $addCandidate('307040002', $marshallQty, 'مختبر فني إضافي (يُؤكّد من شهادة المختبر)', "تعيين نسبة الإسفلت والتدرج الحبيبي ({$marshallQty} عينة)", 'rules');
                $addCandidate('307040003', $marshallQty, 'مختبر فني إضافي (يُؤكّد من شهادة المختبر)', "اختبار مارشال للخلطة الإسفلتية ({$marshallQty} عينة)", 'rules');
            }
        }
        if ($tileM >= 10.0) {
            $addCandidate('307020002', 1.0, 'مختبر فني إضافي (بلاط وبردورات)', 'تقييم بلاط الأرصفة والبردورات (طابق مع شهادة المختبر)', 'rules');
            $addCandidate('307030001', 1.0, 'مختبر فني إضافي (خرسانة)', 'اختبار هبوط الخرسانة لأعمال البلاط/الصبات', 'rules');
        }

        // -----------------------------------------------------------------
        // 4B. Empirical Historical Co-Occurrence Rules (mined from 60 real SEC completion certificates!)
        //     Boosts accuracy for 401, 402, 441, 442, 467, 801, 802 orders cleanly!
        // -----------------------------------------------------------------
        $histRule = self::historicalRulesForType($woType);
        if ($histRule !== null) {
            $sampleCnt = (int)($histRule['sample_orders'] ?? 0);
            $histAdded = 0;
            foreach ((array)($histRule['recommended_items'] ?? []) as $hi) {
                $hCode = (string)($hi['item_code'] ?? '');
                $hPct  = (float)($hi['frequency_pct'] ?? 0);
                if ($hCode === '' || $hPct < 70.0) {
                    continue;
                }
                // Respect SEC Handbook §6: NEVER suggest LV cable pulling 304010101 on Meter WO 401/801
                if (in_array($woType, ['401', '801'], true) && $hCode === '304010101') {
                    continue;
                }
                if (isset($existingCodes[$hCode]) || isset($candidates[$hCode])) {
                    continue;
                }
                $addCandidate(
                    $hCode,
                    1.0,
                    "تعلم تاريخي ({$sampleCnt} معاملة نوع {$woType})",
                    "بند متكرر بنسبة {$hPct}% في {$sampleCnt} معاملة مكتملة سابقة للنوع {$woType} — أكّد الكمية أو تجاهل",
                    'rules'
                );
                $histAdded++;
                if ($histAdded >= 4) {
                    break;
                }
            }
        }

        // -----------------------------------------------------------------
        // 5. Enrich with real SEC catalog prices (bound to order's contract year 2026 vs 2021)
        // -----------------------------------------------------------------
        $results = [];
        foreach ($candidates as $code => $cand) {
            $codeStr = (string)$code;
            $ci = $this->catalogRepo->findByCodeAnyYear($codeStr);
            $cPrice = $ci !== null ? CatalogRepository::resolvePriceForOrder($ci, $order) : null;
            $sPrice = $ci !== null ? CatalogRepository::resolveConsultantPriceForOrder($ci, $order) : null;
            $estTot = $cPrice !== null ? round($cand['qty'] * $cPrice, 2) : 0.0;

            $results[] = [
                'key'                   => $codeStr,
                'category'              => $cand['category'],
                'item_code'             => $codeStr,
                'description'           => $ci !== null ? (string)$ci['description'] : "بند مقترح {$codeStr}",
                'unit'                  => $ci !== null ? (string)$ci['unit'] : 'EA',
                'quantity'              => $cand['qty'],
                'contractor_unit_price' => $cPrice,
                'consultant_unit_price' => $sPrice,
                'estimated_total'       => $estTot,
                'reason'                => $cand['reason'],
                'source_tag'            => $cand['source_tag'],
            ];
        }

        return $results;
    }

    /**
     * Applies one or all smart suggestions to wo_boq_items (marked user_reviewed because the engineer clicked Apply).
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $suggestions
     * @return array{applied:int,total_value:float}
     */
    public function applySuggestions(
        array $order,
        array $suggestions,
        ?string $onlyCode,
        int $userId,
        string $actorRole,
        ?float $customQty = null,
        string $verificationState = 'user_reviewed'
    ): array {
        $orderId = (int)$order['id'];
        $applied = 0;
        $totalVal = 0.0;

        foreach ($suggestions as $s) {
            if ($onlyCode !== null && strtoupper($onlyCode) !== strtoupper((string)$s['item_code'])) {
                continue;
            }
            $code = (string)$s['item_code'];
            $qty = ($onlyCode !== null && $customQty !== null && $customQty > 0) ? round($customQty, 3) : (float)$s['quantity'];
            $ci = $this->catalogRepo->findByCodeAnyYear($code);
            $cPrice = $ci !== null ? CatalogRepository::resolvePriceForOrder($ci, $order) : null;
            $sPrice = $ci !== null ? CatalogRepository::resolveConsultantPriceForOrder($ci, $order) : null;

            $this->boqRepo->addItem($orderId, [
                'contract_item_id'      => $ci !== null ? (int)$ci['id'] : null,
                'item_code'             => $code,
                'description'           => (string)$s['description'],
                'unit'                  => (string)$s['unit'],
                'quantity'              => $qty,
                'contractor_unit_price' => $cPrice,
                'consultant_unit_price' => $sPrice,
                'source'                => in_array((string)$s['source_tag'], ['sap', 'ocr', 'rules'], true) ? (string)$s['source_tag'] : 'rules',
                'verification_state'    => $verificationState === 'auto_extracted' ? 'auto_extracted' : 'user_reviewed',
                'source_ref'            => $verificationState === 'auto_extracted'
                    ? 'استنتاج تلقائي من المرفقات (' . (string)$s['category'] . ')'
                    : 'مقترح ذكي مؤكد بشرياً (' . (string)$s['category'] . ')',
                'notes'                 => (string)$s['reason'],
            ], $userId);

            $applied++;
            $totalVal = round($totalVal + ($cPrice !== null ? $qty * $cPrice : 0.0), 2);
        }

        if ($applied > 0) {
            $this->auditLogger->log(
                $orderId,
                'boq.smart_suggestions_applied',
                $userId,
                $actorRole,
                null,
                ['applied' => $applied, 'only_code' => $onlyCode, 'estimated_value' => $totalVal],
                $onlyCode !== null ? "تطبيق المقترح الذكي للبند {$onlyCode}" : "تطبيق {$applied} مقترحاً ذكياً على المقايسة"
            );
        }

        return ['applied' => $applied, 'total_value' => $totalVal];
    }

    /**
     * Creative One-Click SEC Scenario Builder:
     * Generates trench row + full excavation/reinstatement BOQ + cable pulling + joints + terminations
     * + exact contract-year VLF/PD tests + GIS + scaled lab tests in ONE click!
     * Strictly honors D-09: generated items enter as 'auto_extracted' for fast guided human confirmation.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $input
     * @return array{scenario:string,trench_items:int,work_items:int,total_added:int}
     */
    public function applyScenarioPreset(
        array $order,
        string $scenario,
        array $input,
        TrenchCalcEngine $trenchCalc,
        int $userId,
        string $actorRole
    ): array {
        $orderId = (int)$order['id'];
        $priceYear = CatalogRepository::detectPriceYear($order);
        $woType = trim((string)($order['wo_type'] ?? ''));

        $lengthM = max(1.0, round((float)($input['length_m'] ?? 50.0), 2));
        $cables  = max(1, min(16, (int)($input['cables'] ?? 1)));
        $layer   = trim((string)($input['street_layer'] ?? 'إسفلتي رئيسي / فرعي'));
        if (!in_array($layer, TrenchCalcEngine::STREET_LAYERS, true)) {
            $layer = 'إسفلتي رئيسي / فرعي';
        }
        $soil    = ($layer === 'ترابي' || $layer === 'بلاط') ? 'باستخدام نواتج الحفريه' : 'عاديه';
        $pWidth  = ($layer === 'إسفلتي مصان') ? max(2.0, round((float)($input['protected_width'] ?? 2.0), 2)) : 0.0;
        $paver   = ($layer === 'إسفلتي مصان' && $pWidth >= 2.0) ? 1 : 0;

        $isMvScenario = in_array($scenario, ['mv_network_460', 'substation_450', 'fault_repair_mv'], true);
        $lvCount = $scenario === 'substation_450' ? 1 : ($isMvScenario ? 0 : $cables);
        $mvCount = $isMvScenario ? $cables : 0;

        // 1. Add Trench Row & compute all excavation/reinstatement/milling/paver items via TrenchCalcEngine
        $trenchCalc->addTrenchRow($orderId, [
            'street_layer'    => $layer,
            'soil_type'       => $soil,
            'lv_cables'       => $lvCount,
            'mv_cables'       => $mvCount,
            'length_m'        => $lengthM,
            'protected_width' => $pWidth,
            'use_paver'       => $paver,
            'tile_width'      => $layer === 'بلاط' ? 0.6 : 0.0,
            'tile_type'       => $layer === 'بلاط' ? '306020003' : '',
            'notes'           => "قالب سيناريو ذكي ({$scenario}) — {$lengthM} م",
        ]);
        $trenchRes = $trenchCalc->calculateAndSyncBoq($orderId, $userId);

        // 2. Build scenario-specific electrical, test, GIS & lab items (contract-year aware!)
        $vlfCode = $priceYear === 2021 ? '311000016' : '310000020';
        $pdCode  = $priceYear === 2021 ? '311000018' : '310000023';
        $soilLabQty = max(1.0, (float)ceil($lengthM / 100.0));
        $asphLabQty = in_array($layer, ['إسفلتي مصان', 'إسفلتي رئيسي / فرعي'], true) ? max(1.0, (float)ceil($lengthM / 250.0)) : 0.0;

        /** @var array<int, array{0:string,1:float,2:string}> $itemsToAdd */
        $itemsToAdd = [];

        if ($scenario === 'mv_network_460') {
            $cableLen = round($lengthM * $mvCount, 2);
            $terms = (float)(2 * $mvCount);
            $joints = $lengthM >= 250.0 ? (float)(floor($lengthM / 250.0) * $mvCount) : 0.0;
            $itemsToAdd[] = ['304010202', $cableLen, "تمديد كابل ج.متوسط 3×500 ({$mvCount} كابل × {$lengthM}م — بلا سماحية)"];
            $itemsToAdd[] = ['305020402', $terms, "نهايات طرفية ج.متوسط ({$mvCount} مسار × 2 طرف)"];
            if ($joints > 0) {
                $itemsToAdd[] = ['305020102', $joints, "وصلات مستقيمة ج.متوسط (وصلة لكل 250م)"];
            }
            $itemsToAdd[] = [$vlfCode, (float)$mvCount, "اختبار موجة VLF مطابق لعدد المسارات ({$mvCount} — عقد {$priceYear})"];
            $itemsToAdd[] = [$pdCode, (float)$mvCount, "اختبار تفريغ جزئي PD مطابق لعدد المسارات ({$mvCount} — عقد {$priceYear})"];
        } elseif ($scenario === 'lv_service_402') {
            if (!in_array($woType, ['401', '801'], true)) {
                $itemsToAdd[] = ['304010101', round($lengthM * $lvCount, 2), "تمديد كابل ج.منخفض ({$lvCount} × {$lengthM}م)"];
            }
            $itemsToAdd[] = ['305010301', (float)(2 * $lvCount), 'نهايات كابل ج.منخفض'];
            $itemsToAdd[] = ['102000003', 1.0, 'الرفع المساحي (GIS) للعداد'];
        } elseif ($scenario === 'lv_feeder_430') {
            $itemsToAdd[] = ['304010102', round($lengthM * $lvCount, 2), "تمديد كابل ج.منخفض 300مم² ({$lvCount} × {$lengthM}م)"];
            $itemsToAdd[] = ['305010302', (float)(2 * $lvCount), 'نهايات كابل ج.منخفض أكبر من 185'];
            if ($lengthM >= 150.0) {
                $itemsToAdd[] = ['305010102', (float)$lvCount, 'وصلة كابل ج.منخفض أكبر من 185'];
            }
        } elseif ($scenario === 'substation_450') {
            $itemsToAdd[] = ['304010202', round($lengthM * $mvCount, 2), 'تمديد كابل ج.متوسط لتغذية المحطة'];
            $itemsToAdd[] = ['305020402', (float)(2 * $mvCount), 'نهايات ج.متوسط للمحطة'];
            $itemsToAdd[] = ['302010002', (float)(9 * $mvCount), 'مواسير عبور 6 بوصة (9م × عدد المسارات)'];
            $itemsToAdd[] = ['102000002', 1.0, 'الرفع المساحي (GIS) للمعدات الأرضية'];
            $itemsToAdd[] = [$vlfCode, (float)$mvCount, "اختبار VLF لكوابل المحطة (عقد {$priceYear})"];
            $itemsToAdd[] = [$pdCode, (float)$mvCount, "اختبار PD لكوابل المحطة (عقد {$priceYear})"];
        } elseif ($scenario === 'fault_repair_mv') {
            $itemsToAdd[] = ['305020102', (float)$mvCount, 'وصلة مستقيمة لإصلاح عطل كابل ج.متوسط'];
            $itemsToAdd[] = [$vlfCode, (float)$mvCount, "اختبار VLF بعد إصلاح العطل (عقد {$priceYear})"];
        } else {
            $itemsToAdd[] = ['305010101', (float)$lvCount, 'وصلة مستقيمة لإصلاح عطل ج.منخفض'];
        }

        // Scaled Lab tests
        $itemsToAdd[] = ['307010005', $soilLabQty, "اختبار دك تربة مقترح (1 اختبار / 100م من {$lengthM}م)"];
        if ($asphLabQty > 0) {
            $itemsToAdd[] = ['307040001', $asphLabQty, "اختبار دك إسفلت مقترح (1 اختبار / 250م)"];
        }

        $existingCodes = [];
        foreach ($this->boqRepo->listByOrder($orderId) as $bi) {
            $existingCodes[strtoupper((string)$bi['item_code'])] = true;
        }

        $workAdded = 0;
        foreach ($itemsToAdd as [$code, $qty, $reason]) {
            if ($qty <= 0 || isset($existingCodes[strtoupper($code)])) {
                continue;
            }
            $ci = $this->catalogRepo->findByCodeAnyYear($code);
            $cPrice = $ci !== null ? CatalogRepository::resolvePriceForOrder($ci, $order) : null;
            $sPrice = $ci !== null ? CatalogRepository::resolveConsultantPriceForOrder($ci, $order) : null;

            $this->boqRepo->addItem($orderId, [
                'contract_item_id'      => $ci !== null ? (int)$ci['id'] : null,
                'item_code'             => $code,
                'description'           => $ci !== null ? (string)$ci['description'] : "بند عقد موحد {$code}",
                'unit'                  => $ci !== null ? (string)$ci['unit'] : 'EA',
                'quantity'              => $qty,
                'contractor_unit_price' => $cPrice,
                'consultant_unit_price' => $sPrice,
                'source'                => 'rules',
                'verification_state'    => 'auto_extracted',
                'source_ref'            => 'توليد ذكي بضغطة واحدة — قالب سيناريو ' . $scenario,
                'notes'                 => $reason,
            ], $userId);
            $existingCodes[strtoupper($code)] = true;
            $workAdded++;
        }

        $this->auditLogger->log(
            $orderId,
            'boq.scenario_preset_applied',
            $userId,
            $actorRole,
            null,
            ['scenario' => $scenario, 'length_m' => $lengthM, 'cables' => $cables, 'layer' => $layer, 'trench_items' => $trenchRes['generated'], 'work_items' => $workAdded],
            "توليد مقايسة فوري بقالب السيناريو ({$scenario}) بطول {$lengthM}م"
        );

        return [
            'scenario'     => $scenario,
            'trench_items' => (int)$trenchRes['generated'],
            'work_items'   => $workAdded,
            'total_added'  => (int)$trenchRes['generated'] + $workAdded,
        ];
    }
}
