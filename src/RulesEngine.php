<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use Throwable;

/**
 * Task 6: Unified Contract Rules Engine (D-01 .. D-08), Warnings & Readiness Score.
 */
final class RulesEngine
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Evaluates all rules for a work order, saves warnings to wo_warnings,
     * updates work_orders.readiness_score, and returns the evaluation report.
     *
     * @return array{
     *   score:int,
     *   errors:int,
     *   warnings:int,
     *   infos:int,
     *   items:array<int, array{rule_code:string,severity:string,title:string,message:string}>
     * }
     */
    public function evaluate(int $workOrderId): array
    {
        $woStmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
        $woStmt->execute([':id' => $workOrderId]);
        $order = $woStmt->fetch();
        if (!is_array($order)) {
            return ['score' => 0, 'errors' => 0, 'warnings' => 0, 'infos' => 0, 'items' => []];
        }

        $boqStmt = $this->pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :id');
        $boqStmt->execute([':id' => $workOrderId]);
        $boqItems = $boqStmt->fetchAll();

        $docStmt = $this->pdo->prepare('SELECT * FROM wo_documents WHERE work_order_id = :id');
        $docStmt->execute([':id' => $workOrderId]);
        $docs = $docStmt->fetchAll();

        $matStmt = $this->pdo->prepare('SELECT * FROM wo_materials WHERE work_order_id = :id');
        $matStmt->execute([':id' => $workOrderId]);
        $materials = $matStmt->fetchAll();

        $qtyStmt = $this->pdo->prepare('SELECT * FROM wo_qty_calc_rows WHERE work_order_id = :id');
        $qtyStmt->execute([':id' => $workOrderId]);
        $qtyRows = $qtyStmt->fetchAll();

        $ocrStmt = $this->pdo->prepare('SELECT * FROM wo_ocr_results WHERE work_order_id = :id ORDER BY id DESC');
        $ocrStmt->execute([':id' => $workOrderId]);
        $ocrResults = $ocrStmt->fetchAll();

        $trenchStmt = $this->pdo->prepare('SELECT * FROM wo_trench_rows WHERE work_order_id = :id ORDER BY id ASC');
        $trenchStmt->execute([':id' => $workOrderId]);
        $trenchRows = $trenchStmt->fetchAll();

        $findings = [];
        $score = 100;

        $addFinding = static function (string $code, string $severity, string $title, string $message, int $penalty) use (&$findings, &$score): void {
            $findings[] = [
                'rule_code' => $code,
                'severity'  => $severity,
                'title'     => $title,
                'message'   => $message,
            ];
            $score -= $penalty;
        };

        // -----------------------------------------------------------------
        // D-01: اكتمال البيانات الأساسية لأمر العمل
        // -----------------------------------------------------------------
        $missingMeta = [];
        if (trim((string)$order['contract_no']) === '') {
            $missingMeta[] = 'رقم العقد';
        }
        if (trim((string)$order['location']) === '') {
            $missingMeta[] = 'الموقع';
        }
        if ($missingMeta !== []) {
            $addFinding(
                'D-01',
                'warning',
                'بيانات أمر العمل غير مكتملة',
                'الحقول التالية غير مدخلة: ' . implode('، ', $missingMeta) . '.',
                8
            );
        }

        // -----------------------------------------------------------------
        // D-02: اكتمال مستندات المعاملة الأساسية
        // -----------------------------------------------------------------
        $docTypes = array_column($docs, 'doc_type');
        $hasSketch = in_array('sketch', $docTypes, true);
        $hasSap = in_array('sap_excel', $docTypes, true);
        $hasQtyCalc = in_array('qty_calc_excel', $docTypes, true);

        if (!$hasSketch) {
            $addFinding('D-02A', 'warning', 'الكروكي غير مرفق', 'لم يتم رفع ملف الكروكي (PDF أو صورة) ضمن مستندات أمر العمل.', 12);
        }
        if (!$hasSap) {
            $addFinding('D-02B', 'warning', 'صرفية SAP غير مرفقة', 'لم يتم رفع ملف صرفية SAP (Excel/CSV) للتحقق من المواد المصروفة.', 10);
        }
        if (!$hasQtyCalc) {
            $addFinding('D-02C', 'info', 'نموذج حساب الكميات غير مرفق', 'يمكن رفع نموذج حساب الكميات (Excel/CSV) أو إدخال البنود يدوياً في بيان الأعمال.', 5);
        }

        // -----------------------------------------------------------------
        // D-03: وجود بنود في بيان الأعمال (BOQ) وصلاحية الكميات
        // -----------------------------------------------------------------
        if ($boqItems === []) {
            $addFinding(
                'D-03',
                'error',
                'بيان الأعمال (BOQ) فارغ',
                'لا توجد أي بنود مسعّرة في بيان الأعمال. أضف البنود من تبويب «بيان الأعمال» أو رحّلها من «حساب الكميات».',
                35
            );
        } else {
            $zeroQtyCount = 0;
            $missingPriceCount = 0;
            $unlinkedCount = 0;
            $unverifiedAutoCount = 0;
            foreach ($boqItems as $item) {
                if ((float)$item['quantity'] <= 0) {
                    $zeroQtyCount++;
                }
                if ($item['contractor_unit_price'] === null || (float)$item['contractor_unit_price'] <= 0) {
                    $missingPriceCount++;
                }
                if ($item['contract_item_id'] === null) {
                    $unlinkedCount++;
                }
                if (($item['verification_state'] ?? '') === 'auto_extracted') {
                    $unverifiedAutoCount++;
                }
            }

            if ($zeroQtyCount > 0) {
                $addFinding('D-03A', 'error', 'بنود بكميات صفرية', "يوجد {$zeroQtyCount} بند في بيان الأعمال بكمية صفرية أو غير صالحة.", 12);
            }
            if ($missingPriceCount > 0) {
                $addFinding('D-03B', 'error', 'بنود ناقصة السعر التعاقدي', "يوجد {$missingPriceCount} بند بدون سعر تعاقدي (ناقص/غير مسعّر). يمنع النظام تحويل السعر الناقص إلى صفر افتراضي.", 15);
            }
            if ($unverifiedAutoCount > 0) {
                $addFinding('D-09', 'error', 'بنود مستخرجة آلياً لم تُراجع وتُؤكّد بشرياً', "يوجد {$unverifiedAutoCount} بند مستخرج آلياً (قواعد/Excel/OCR) بانتظار تأكيد المهندس في تبويب «بيان الأعمال». لا تتحول قراءة آلية غير مؤكدة إلى كمية معتمدة.", 15);
            }
            if ($unlinkedCount > 0) {
                $addFinding('D-03C', 'info', 'بنود خارج كتالوج العقد الموحد', "يوجد {$unlinkedCount} بند مخصص غير مرتبط مباشرة ببند مسجل في كتالوج العقد الموحد.", 3);
            }
        }

        // -----------------------------------------------------------------
        // D-04: مقارنة إجمالي المقاول مع إجمالي إشراف الاستشاري (العقد الموحد)
        // -----------------------------------------------------------------
        $cTotal = (float)$order['contractor_total'];
        $sTotal = (float)$order['consultant_total'];
        if ($cTotal > 0 && $sTotal > 0) {
            if ($sTotal > $cTotal) {
                $addFinding(
                    'D-04',
                    'error',
                    'إجمالي الاستشاري أكبر من إجمالي المقاول',
                    'قيمة إشراف الاستشاري تتجاوز إجمالي قيمة المقاول. يرجى مراجعة أسعار البنود في بيان الأعمال.',
                    15
                );
            } else {
                $ratio = ($sTotal / max($cTotal, 0.01)) * 100;
                if ($ratio > 25.0 && $ratio < 95.0) {
                    $addFinding(
                        'D-04',
                        'warning',
                        'نسبة الاستشاري إلى المقاول مرتفعة',
                        sprintf('نسبة إجمالي الاستشاري إلى إجمالي المقاول هي %.1f%%. تحقق من تسعير بنود الإشراف.', $ratio),
                        6
                    );
                }
            }
        } elseif ($cTotal > 0 && $sTotal <= 0) {
            $addFinding('D-04', 'warning', 'إجمالي الاستشاري غير مسعّر', 'تم تسعير إجمالي المقاول بينما إجمالي الاستشاري لا يزال صفراً.', 6);
        }

        // -----------------------------------------------------------------
        // D-05: مطابقة كميات «حساب الكميات» مع «بيان الأعمال»
        // -----------------------------------------------------------------
        if ($qtyRows !== [] && $boqItems !== []) {
            $boqByCode = [];
            foreach ($boqItems as $b) {
                $code = strtoupper(trim((string)$b['item_code']));
                $boqByCode[$code] = ($boqByCode[$code] ?? 0.0) + (float)$b['quantity'];
            }

            $mismatchCodes = [];
            foreach ($qtyRows as $q) {
                $code = strtoupper(trim((string)$q['item_code']));
                $calcQty = (float)$q['calc_qty'];
                $boqQty = $boqByCode[$code] ?? 0.0;
                if (abs($calcQty - $boqQty) > 0.01) {
                    $mismatchCodes[] = $code . " (محسوب: {$calcQty} / بيان الأعمال: {$boqQty})";
                }
            }

            if ($mismatchCodes !== []) {
                $addFinding(
                    'D-05',
                    'warning',
                    'فروقات بين حساب الكميات وبيان الأعمال',
                    'توجد فروقات كميات في البنود: ' . implode('، ', array_slice($mismatchCodes, 0, 5)) . (count($mismatchCodes) > 5 ? '...' : '.'),
                    10
                );
            }
        }

        // -----------------------------------------------------------------
        // D-06: قواعد صرفية المواد (SAP)
        // -----------------------------------------------------------------
        if ($materials !== []) {
            $negativeNet = 0;
            foreach ($materials as $m) {
                if ((float)$m['net_qty'] < 0) {
                    $negativeNet++;
                }
            }
            if ($negativeNet > 0) {
                $addFinding(
                    'D-06',
                    'error',
                    'مرتجع SAP أكبر من المصروف',
                    "يوجد {$negativeNet} مادة في صرفية SAP كميتها المرتجعة أكبر من الكمية المصروفة (صافي سالب).",
                    12
                );
            }
            if ($boqItems === []) {
                $addFinding(
                    'D-06A',
                    'warning',
                    'مواد SAP مسجلة بدون بنود أعمال',
                    'تم استيراد مواد من SAP ولكن لم يتم ربطها ببنود في بيان الأعمال بعد.',
                    5
                );
            }
        }

        // -----------------------------------------------------------------
        // D-07: قاعدة التوافق مع نوع أمر العمل (مثال: 402 / 430 / 450)
        // -----------------------------------------------------------------
        $woType = trim((string)$order['wo_type']);
        if ($woType === '402' && $boqItems !== []) {
            $codes = array_map(static fn($i): string => strtoupper((string)$i['item_code']), $boqItems);
            if (!in_array('D-15', $codes, true) && !in_array('D-01', $codes, true) && !in_array('D-06', $codes, true)) {
                $addFinding(
                    'D-07',
                    'info',
                    'ملاحظة نوع أمر العمل 402',
                    'أمر العمل من النوع 402 (إيصال خدمة) ولا يحتوي على بنود إيصال الخدمة المعتادة (D-01 / D-06 / D-15). تأكد من شمول البنود.',
                    2
                );
            }
        }

        // -----------------------------------------------------------------
        // D-08: مطابقة رقم أمر العمل المستخرج بالـ OCR من الكروكي
        // -----------------------------------------------------------------
        if ($ocrResults !== []) {
            $latestOcr = $ocrResults[0];
            $detectedWo = trim((string)($latestOcr['detected_wo_number'] ?? ''));
            if ($detectedWo !== '' && $detectedWo !== (string)$order['wo_number']) {
                $addFinding(
                    'D-08',
                    'error',
                    'تعارض رقم أمر العمل في الكروكي (OCR)',
                    "رقم أمر العمل المستخرج من الكروكي ({$detectedWo}) لا يطابق رقم أمر العمل المسجل ({$order['wo_number']}). يرجى التحقق من المرفق.",
                    15
                );
            }
        } elseif ($hasSketch) {
            $addFinding(
                'D-08',
                'info',
                'الكروكي لم يُقرأ بعد بالـ OCR',
                'تم رفع ملف الكروكي. يمكنك تشغيل «استخراج النص / OCR» من تبويب المستندات لمطابقة رقم أمر العمل تلقائياً.',
                3
            );
        }

        // Index BOQ quantities by code once for D-10 .. D-14 real-world submission audits
        $boqQtyByCode = [];
        foreach ($boqItems as $b) {
            $bc = strtoupper(trim((string)$b['item_code']));
            $boqQtyByCode[$bc] = round(($boqQtyByCode[$bc] ?? 0.0) + (float)$b['quantity'], 3);
        }

        // Aggregate Balady permit & contract metadata across all OCR results
        $permitUnique = 0;
        $permitTotalM = 0.0;
        $permitMaxMill = null;
        $permitDups = [];
        $detectedContracts = [];
        foreach ($ocrResults as $o) {
            $oItems = json_decode((string)($o['extracted_items_json'] ?? '[]'), true);
            if (!is_array($oItems)) {
                continue;
            }
            foreach ($oItems as $oi) {
                $ctx = (string)($oi['context'] ?? '');
                if (preg_match('/^PERMITS:\s*unique=(\d+),\s*total_m=([\d.]+),\s*max_mill=([^,]+),\s*dups=(.*)$/', $ctx, $pm)) {
                    $permitUnique += (int)$pm[1];
                    $permitTotalM = round($permitTotalM + (float)$pm[2], 2);
                    if ($pm[3] !== 'none' && is_numeric($pm[3])) {
                        $mv = (float)$pm[3];
                        $permitMaxMill = $permitMaxMill === null ? $mv : max($permitMaxMill, $mv);
                    }
                    if (trim($pm[4]) !== '') {
                        foreach (explode('|', trim($pm[4])) as $dp) {
                            if (trim($dp) !== '') {
                                $permitDups[] = trim($dp);
                            }
                        }
                    }
                } elseif (preg_match('/^CONTRACT:\s*(4400\d{6})$/', $ctx, $cm)) {
                    $detectedContracts[$cm[1]] = true;
                }
            }
        }

        // Contract mismatch check against attached Balady permits / documents
        $boundContract = trim((string)($order['contract_no'] ?? ''));
        if ($boundContract !== '' && $detectedContracts !== [] && !isset($detectedContracts[$boundContract])) {
            $foundList = implode('، ', array_keys($detectedContracts));
            $addFinding(
                'D-08B',
                'warning',
                'تعارض رقم العقد المسجل مع التصاريح المرفقة',
                "رقم العقد المسجل بأمر العمل ({$boundContract}) يختلف عن رقم العقد الوارد في التصاريح/المرفقات ({$foundList}). تحقق من سنة التسعير (2021 مقابل 2026) قبل التسليم.",
                10
            );
        }

        // -----------------------------------------------------------------
        // D-10: تدقيق عدد اختبارات الجهد المتوسط (VLF / PD) مقابل عدد النهايات
        // -----------------------------------------------------------------
        $mvTermsQty = ($boqQtyByCode['305020401'] ?? 0.0)
            + ($boqQtyByCode['305020402'] ?? 0.0)
            + ($boqQtyByCode['305020405'] ?? 0.0);
        $vlfQty = ($boqQtyByCode['311000016'] ?? 0.0) + ($boqQtyByCode['310000020'] ?? 0.0);
        $pdQty  = ($boqQtyByCode['311000018'] ?? 0.0) + ($boqQtyByCode['310000023'] ?? 0.0);
        $maxMvTests = max($vlfQty, $pdQty);

        if ($mvTermsQty > 0 && $maxMvTests > 0) {
            $maxPhysicalRuns = (int)floor($mvTermsQty / 2);
            if ($maxPhysicalRuns > 0 && $maxMvTests > $maxPhysicalRuns) {
                $excess = (int)round($maxMvTests - $maxPhysicalRuns);
                $addFinding(
                    'D-10',
                    'warning',
                    'عدد اختبارات كوابل الجهد المتوسط يتجاوز عدد المسارات الفيزيائية',
                    "تمت فوترة {$maxMvTests} اختبار VLF/PD بينما إجمالي نهايات الجهد المتوسط هو {$mvTermsQty} نهاية (بحد أقصى {$maxPhysicalRuns} مسار مستقل — زيادة +{$excess} اختبار). يلزم إرفاق كامل شهادات VLF وتقارير PD المطبوعة وتوثيق أي اختبارات مرحلية قبل اللحام.",
                    8
                );
            }
            if ($vlfQty > 0 && $pdQty > 0 && abs($vlfQty - $pdQty) > 0.01) {
                $addFinding(
                    'D-10B',
                    'warning',
                    'تفاوت عدد اختبارات VLF مقابل التفريغ الجزئي PD',
                    "عدد اختبارات الموجة VLF ({$vlfQty}) لا يطابق عدد اختبارات التفريغ الجزئي PD ({$pdQty}). راجع تقارير اختبارات كوابل H.T.",
                    5
                );
            }
        }

        // -----------------------------------------------------------------
        // D-11: بوابة إثبات كشط الشوارع المصانة وتطابق أطوال تصاريح بلدي
        // -----------------------------------------------------------------
        $maxProtWidth = 0.0;
        $asphaltTrenchM = 0.0;
        foreach ($trenchRows as $tr) {
            $layer = (string)($tr['street_layer'] ?? '');
            $pw = (float)($tr['protected_width'] ?? 0);
            $ln = (float)($tr['length_m'] ?? 0);
            if ($layer === 'إسفلتي مصان' && $pw > $maxProtWidth) {
                $maxProtWidth = $pw;
            }
            if (in_array($layer, ['إسفلتي مصان', 'إسفلتي رئيسي / فرعي'], true)) {
                $asphaltTrenchM = round($asphaltTrenchM + $ln, 2);
            }
        }
        $millQty = ($boqQtyByCode['306010004'] ?? 0.0) + ($boqQtyByCode['306010005'] ?? 0.0);

        $hasMillingApprovalDoc = false;
        foreach ($docs as $d) {
            $dn = mb_strtolower((string)($d['original_name'] ?? ''), 'UTF-8');
            if (str_contains($dn, 'كشط') || str_contains($dn, 'milling') || str_contains($dn, 'أمانة') || str_contains($dn, 'بلدية')) {
                $hasMillingApprovalDoc = true;
                break;
            }
        }

        if ($maxProtWidth > 1.0 && $millQty > 0) {
            if ($permitMaxMill !== null && $permitMaxMill < $maxProtWidth) {
                $addFinding(
                    'D-11',
                    'warning',
                    'تعارض عرض كشط الشوارع المصانة مع تصاريح بلدي (بند التدقيق 22 و23)',
                    sprintf(
                        'تمت فوترة كشط شوارع مصانة بعرض حتى %.1fم (إجمالي %.2f م²)، بينما تصاريح الحفر المرفقة تنص على كشط %.1fم فقط. يلزم إرفاق «نموذج وإثبات طلب الجهة الخدمية للكشط والزفلتة» قبل التسليم لإجراء 155.',
                        $maxProtWidth,
                        $millQty,
                        $permitMaxMill
                    ),
                    10
                );
            } elseif (!$hasMillingApprovalDoc) {
                $addFinding(
                    'D-11',
                    'warning',
                    'كشط شوارع مصانة بدون مرفق طلب الجهة الخدمية (بندا 22 و23)',
                    sprintf(
                        'يوجد كشط شوارع مصانة بعرض حتى %.1fم (%.2f م²) ولم يُرصد مرفق «نموذج وإثبات طلب الجهة الخدمية للكشط والزفلتة» ضمن المستندات.',
                        $maxProtWidth,
                        $millQty
                    ),
                    8
                );
            }
        }

        if ($permitTotalM > 0 && $asphaltTrenchM > ($permitTotalM + 10.0)) {
            $shortfall = round($asphaltTrenchM - $permitTotalM, 2);
            $addFinding(
                'D-11B',
                'warning',
                'طول الحفر الإسفلتي يتجاوز مجموع أطوال تصاريح بلدي',
                sprintf(
                    'إجمالي الحفر الإسفلتي (%.2f م) يتجاوز مجموع أطوال التصاريح الفريدة المرفقة (%.2f م) بفارق %.2f م غير مغطى بتصريح حفر.',
                    $asphaltTrenchM,
                    $permitTotalM,
                    $shortfall
                ),
                6
            );
        }

        // -----------------------------------------------------------------
        // D-12: موازنة المواد مقابل بنود التنفيذ (فحص نسبة 0.5–1.5 + سماحية الكابل)
        // -----------------------------------------------------------------
        if ($materials !== [] && $boqItems !== []) {
            $matNetByNorm = [];
            $ratioAlerts = [];
            foreach ($materials as $m) {
                $normMc = ltrim(strtoupper(trim((string)($m['material_code'] ?? ''))), '0');
                if ($normMc === '') {
                    continue;
                }
                $netVal = (float)($m['net_qty'] ?? 0);
                $matNetByNorm[$normMc] = ($matNetByNorm[$normMc] ?? 0.0) + $netVal;

                // Support explicit executed/actual annotation in material notes (e.g. "منفذ=7" or "actual=7")
                $mNotes = (string)($m['notes'] ?? '');
                if ($netVal > 0 && preg_match('/(?:منفذ|actual|executed)\s*[:=]\s*(\d+(?:\.\d+)?)/iu', $mNotes, $em)) {
                    $execVal = (float)$em[1];
                    $ratio = $execVal / $netVal;
                    if ($ratio < 0.5 || $ratio > 1.5) {
                        $ratioAlerts[] = sprintf('%s (منفذ %.1f / مخطط %.1f = نسبة %.2f)', $normMc, $execVal, $netVal, $ratio);
                    }
                }
            }

            $overExecuted = [];
            foreach (SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP as $mcKey => $mapInfo) {
                $mcStr = (string)$mcKey;
                $boqCode = $mapInfo['boq_code'];
                if (!isset($matNetByNorm[$mcStr]) || !isset($boqQtyByCode[$boqCode])) {
                    continue;
                }
                $sapNet = $matNetByNorm[$mcStr];
                $boqQ = $boqQtyByCode[$boqCode];
                if ($sapNet <= 0 || $boqQ <= 0) {
                    continue;
                }
                // For shared BOQ codes like 305020402, sum all mapped SAP materials targeting the same BOQ code
                $combinedSapNet = 0.0;
                foreach (SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP as $mc2 => $info2) {
                    if ($info2['boq_code'] === $boqCode && isset($matNetByNorm[(string)$mc2])) {
                        $combinedSapNet += $matNetByNorm[(string)$mc2];
                    }
                }
                if ($combinedSapNet <= 0) {
                    continue;
                }
                if ($boqQ > ($combinedSapNet * 1.01) && !isset($overExecuted[$boqCode])) {
                    $diff = round($boqQ - $combinedSapNet, 2);
                    $overExecuted[$boqCode] = "{$boqCode} (منفذ {$boqQ} > مصروف {$combinedSapNet}، عجز +{$diff})";
                }
                $ratio = $boqQ / $combinedSapNet;
                if (($ratio < 0.5 || $ratio > 1.5) && !isset($ratioAlerts[$boqCode])) {
                    $ratioAlerts[$boqCode] = sprintf('%s (منفذ %.1f / مصروف %.1f = نسبة %.2f)', $boqCode, $boqQ, $combinedSapNet, $ratio);
                }
            }

            if ($overExecuted !== []) {
                $addFinding(
                    'D-12A',
                    'warning',
                    'كمية منفذة تتجاوز المصروف بالمستودع (يلزم سند صرف أو مراجعة السماحية)',
                    'تتجاوز بنود بيان الأعمال كميات المواد المصروفة في: ' . implode('، ', array_values($overExecuted)) . '. راجع مستند صرف المستودع وتأكد من عدم إدراج السماحية داخل بند تمديد الكابل (الدليل الإرشادي §6).',
                    6
                );
            }
            if ($ratioAlerts !== []) {
                $addFinding(
                    'D-12B',
                    'warning',
                    'نسبة المنفذ إلى المخطط/المصروف خارج النطاق النظامي (0.5–1.5)',
                    'مواد/بنود خارج نطاق الموازنة المقبول (0.5–1.5): ' . implode('، ', array_values($ratioAlerts)) . '. يلزم مبرر خطي أو مستند إرجاع للمستودع قبل التسليم.',
                    6
                );
            }
        }

        // -----------------------------------------------------------------
        // D-13: كشف المرفقات المكررة وتصاريح الحفر المكررة داخل الحزمة
        // -----------------------------------------------------------------
        $dupFiles = [];
        $seenNames = [];
        $seenSig = [];
        foreach ($docs as $d) {
            $nameLow = mb_strtolower(trim((string)($d['original_name'] ?? '')), 'UTF-8');
            $sz = (int)($d['file_size'] ?? 0);
            $dt = (string)($d['doc_type'] ?? '');
            if ($nameLow !== '' && isset($seenNames[$nameLow])) {
                $dupFiles[] = (string)$d['original_name'];
            } else {
                $seenNames[$nameLow] = true;
            }
            if ($sz > 1024) {
                $sig = $dt . ':' . $sz;
                if (isset($seenSig[$sig]) && !in_array((string)$d['original_name'], $dupFiles, true)) {
                    $dupFiles[] = (string)$d['original_name'] . ' (مطابق بالحجم لـ ' . $seenSig[$sig] . ')';
                } else {
                    $seenSig[$sig] = (string)$d['original_name'];
                }
            }
        }
        if ($dupFiles !== [] || $permitDups !== []) {
            $parts = [];
            if ($dupFiles !== []) {
                $parts[] = 'ملفات مكررة: ' . implode('، ', array_unique($dupFiles));
            }
            if ($permitDups !== []) {
                $parts[] = 'تصاريح بلدي مكررة داخل الحزمة: ' . implode('، ', array_unique($permitDups));
            }
            $addFinding(
                'D-13',
                'warning',
                'تم رصد مرفقات أو تصاريح مكررة داخل الحزمة',
                implode(' · ', $parts) . '. يُنصح بحذف النسخ المكررة قبل رفع المعاملة للشركة.',
                5
            );
        }

        // -----------------------------------------------------------------
        // D-14: تنبيه مهلة التنفيذ وغرامة التأخير (> 60 يوماً دون اعتماد/155)
        // -----------------------------------------------------------------
        $delivDate = trim((string)($order['delivery_date'] ?? ''));
        if ($delivDate !== '' && (string)($order['status'] ?? '') !== 'approved') {
            $ts = strtotime($delivDate);
            if ($ts !== false) {
                $daysElapsed = (int)floor((time() - $ts) / 86400);
                if ($daysElapsed > 60) {
                    $addFinding(
                        'D-14',
                        'warning',
                        'تنبيه مهلة التنفيذ (تجاوز 60 يوماً — احتمالية غرامة تأخير)',
                        "مرّ {$daysElapsed} يوماً منذ تاريخ التسليم/الإسناد المسجل ({$delivDate}) دون اعتماد نهائي ونموذج 155. راجع أسباب التوقف وتوثيق التمديد تجنباً لغرامة التأخير (الدليل الإرشادي §17).",
                        4
                    );
                }
            }
        }

        // -----------------------------------------------------------------
        // D-16: مقارنة المنفذ مقابل مقايسة UDS التقديرية (بنود منسية + تجاوز 30% إجراء 3-2-2)
        // -----------------------------------------------------------------
        $udsMissing = [];
        $udsTotalEst = 0.0;
        $hasUdsBaseline = false;
        foreach ($qtyRows as $qr) {
            $qNote = (string)($qr['notes'] ?? '');
            if (!str_starts_with($qNote, '[UDS]')) {
                continue;
            }
            $hasUdsBaseline = true;
            $qCode = strtoupper(trim((string)$qr['item_code']));
            if (preg_match('/إجمالي=([\d.]+)/u', $qNote, $tm)) {
                $udsTotalEst = round($udsTotalEst + (float)$tm[1], 2);
            }
            if (!isset($boqQtyByCode[$qCode]) || $boqQtyByCode[$qCode] <= 0) {
                $udsMissing[] = $qCode . ' (' . Helpers::strSub((string)$qr['description'], 0, 36) . ' · ' . (float)$qr['calc_qty'] . ' ' . (string)$qr['unit'] . ')';
            }
        }
        if ($hasUdsBaseline) {
            if ($udsMissing !== []) {
                $addFinding(
                    'D-16',
                    'warning',
                    'بنود موجودة في مقايسة UDS التقديرية وغير مدرجة في بيان الأعمال',
                    'تحقق مما إذا كانت هذه البنود التقديرية قد نُفذت فعلياً (حتى لا تضيع قيمتها): ' . implode('، ', array_slice($udsMissing, 0, 4)) . '.',
                    5
                );
            }
            if ($udsTotalEst > 0 && $cTotal > 0) {
                $varPct = (($cTotal - $udsTotalEst) / $udsTotalEst) * 100.0;
                if (abs($varPct) > 30.0) {
                    $authInfo = SmartSuggestionEngine::approvalAuthority($udsTotalEst, $varPct);
                    $addFinding(
                        'D-16B',
                        'warning',
                        sprintf('تعديل المقايسة يتجاوز 30%% عن UDS (%+.1f%%) — يلزم تقرير فني', $varPct),
                        sprintf(
                            'قيمة المنفذ (%.2f ر.س) تختلف بنسبة %+.1f%% عن تقديري UDS (%.2f ر.س). وفق إجراء (3-2-2): يلزم إعداد «تقرير فني» وصلاحية الاعتماد: %s.',
                            $cTotal,
                            $varPct,
                            $udsTotalEst,
                            $authInfo['level']
                        ),
                        6
                    );
                }
            }
        }

        $score = max(0, min(100, $score));

        // Persist warnings and score
        $this->pdo->beginTransaction();
        try {
            $del = $this->pdo->prepare('DELETE FROM wo_warnings WHERE work_order_id = :id');
            $del->execute([':id' => $workOrderId]);

            if ($findings !== []) {
                $ins = $this->pdo->prepare("
                    INSERT INTO wo_warnings (work_order_id, rule_code, severity, title, message)
                    VALUES (:wo_id, :code, :severity, :title, :message)
                ");
                foreach ($findings as $f) {
                    $ins->execute([
                        ':wo_id'    => $workOrderId,
                        ':code'     => $f['rule_code'],
                        ':severity' => $f['severity'],
                        ':title'    => $f['title'],
                        ':message'  => $f['message'],
                    ]);
                }
            }

            $upd = $this->pdo->prepare('UPDATE work_orders SET readiness_score = :score WHERE id = :id');
            $upd->execute([
                ':score' => $score,
                ':id'    => $workOrderId,
            ]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $errors = 0;
        $warnings = 0;
        $infos = 0;
        foreach ($findings as $f) {
            if ($f['severity'] === 'error') {
                $errors++;
            } elseif ($f['severity'] === 'warning') {
                $warnings++;
            } else {
                $infos++;
            }
        }

        return [
            'score'    => $score,
            'errors'   => $errors,
            'warnings' => $warnings,
            'infos'    => $infos,
            'items'    => $findings,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listWarnings(int $workOrderId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT * FROM wo_warnings
            WHERE work_order_id = :id
            ORDER BY FIELD(severity, 'error', 'warning', 'info'), id ASC
        ");
        $stmt->execute([':id' => $workOrderId]);
        return $stmt->fetchAll();
    }

    /**
     * Builds the Readiness Gate checklist (Executive Spec §3: بوابة جاهزية المقايسة).
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $docs
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $qtyRows
     * @param array<int, array<string, mixed>> $materials
     * @return array<int, array{name:string,requirement:string,status:string,class:string}>
     */
    public static function buildReadinessGate(
        array $order,
        array $docs,
        array $boqItems,
        array $qtyRows,
        array $materials
    ): array {
        $docTypes = array_column($docs, 'doc_type');
        $hasContract = trim((string)($order['contract_no'] ?? '')) !== '';
        $hasLocation = trim((string)($order['location'] ?? '')) !== '';
        $hasSketch   = in_array('sketch', $docTypes, true);
        $hasSap      = in_array('sap_excel', $docTypes, true) || $materials !== [];
        $hasQty      = in_array('qty_calc_excel', $docTypes, true) || $qtyRows !== [];
        $hasBoq      = $boqItems !== [];

        return [
            [
                'name'        => 'المستندات التعاقدية وبيانات أمر العمل',
                'requirement' => 'إلزامي',
                'status'      => ($hasContract && $hasLocation) ? 'مكتملة' : 'تحتاج مراجعة',
                'class'       => ($hasContract && $hasLocation) ? 'badge-approved' : 'badge-review',
            ],
            [
                'name'        => 'الأزبلت / الكروكي (Sketch)',
                'requirement' => 'مشروط',
                'status'      => $hasSketch ? 'مكتملة' : 'ناقص',
                'class'       => $hasSketch ? 'badge-approved' : 'badge-error',
            ],
            [
                'name'        => 'صرفية المواد (SAP)',
                'requirement' => 'مشروط',
                'status'      => $hasSap ? 'مكتملة' : 'بانتظار الإرفاق',
                'class'       => $hasSap ? 'badge-approved' : 'badge-review',
            ],
            [
                'name'        => 'جداول حصر الكميات',
                'requirement' => 'اختياري / مساعد',
                'status'      => $hasQty ? 'مكتملة' : 'غير مرفق',
                'class'       => $hasQty ? 'badge-approved' : 'badge-neutral',
            ],
            [
                'name'        => 'بيان الأعمال المسعّر (BOQ)',
                'requirement' => 'إلزامي',
                'status'      => $hasBoq ? 'مكتملة (' . count($boqItems) . ' بند)' : 'ناقص',
                'class'       => $hasBoq ? 'badge-approved' : 'badge-error',
            ],
        ];
    }

    /**
     * D-15: Auto-evaluates all 23 Official SEC Pre-155 Submission Package Checklist Items
     * directly from live work order data, BOQ items, trench rows, materials, and attached docs.
     *
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $docs
     * @param array<int, array<string, mixed>> $boqItems
     * @param array<int, array<string, mixed>> $trenchRows
     * @param array<int, array<string, mixed>> $materials
     * @return array<int, array{num:int,label:string,applicable:bool,ready:bool,status:string,note:string}>
     */
    public static function buildPre155Checklist(
        array $order,
        array $docs,
        array $boqItems,
        array $trenchRows,
        array $materials
    ): array {
        $woType = trim((string)($order['wo_type'] ?? ''));
        $docTypes = array_column($docs, 'doc_type');
        $allDocNames = mb_strtolower(implode(' | ', array_column($docs, 'original_name')), 'UTF-8');

        $codes = [];
        $hasMvCable = false;
        $hasMvTests = false;
        $hasJointsOrTerms = false;
        $hasLabTests = false;
        $hasProtectedMill = false;
        $hasPillar = false;
        $hasStation = false;
        $hasMeter = in_array($woType, ['401', '402', '801', '804'], true);

        foreach ($boqItems as $bi) {
            $c = strtoupper(trim((string)$bi['item_code']));
            $codes[$c] = true;
            if (str_starts_with($c, '3040102')) {
                $hasMvCable = true;
            }
            if (in_array($c, ['311000016', '311000018', '310000020', '310000023'], true)) {
                $hasMvTests = true;
            }
            if (str_starts_with($c, '30501') || str_starts_with($c, '30502')) {
                $hasJointsOrTerms = true;
            }
            if (str_starts_with($c, '3070')) {
                $hasLabTests = true;
            }
            if ($c === '306010004' || $c === '306010005') {
                $hasProtectedMill = true;
            }
            if (str_starts_with($c, '30301') || str_starts_with($c, '30302')) {
                $hasPillar = true;
            }
            if (str_starts_with($c, '30303') || str_starts_with($c, '30304')) {
                $hasStation = true;
            }
        }
        foreach ($trenchRows as $tr) {
            if ((string)($tr['street_layer'] ?? '') === 'إسفلتي مصان' && (float)($tr['protected_width'] ?? 0) > 1.0) {
                $hasProtectedMill = true;
            }
        }

        $hasSketch  = in_array('sketch', $docTypes, true);
        $hasQty     = $trenchRows !== [] || in_array('qty_calc_excel', $docTypes, true);
        $hasMats    = $materials !== [] || in_array('sap_excel', $docTypes, true);
        $hasBoq     = $boqItems !== [];
        $hasTrench  = $trenchRows !== [];
        $isApproved = ((string)($order['status'] ?? '') === 'approved');
        $hasDocKw   = static fn(array $kws): bool => (bool)array_filter($kws, static fn(string $k): bool => str_contains($allDocNames, $k));

        $rows = [
            [1,  'نموذج 155 (نموذج انتهاء المقاول)', true, $isApproved, $isApproved ? 'جاهز للطباعة والاعتماد' : 'جاهز من تبويب التسليم بعد معالجة الملاحظات'],
            [2,  'نموذج استلام موقع العمل', true, $hasDocKw(['استلام', 'موقع', 'handover', 'site']), 'تأكد من تعبئة تاريخ البدء والانتهاء الفعلي وختم الاستشاري'],
            [3,  'حساب الكميات (نموذج العقد الموحد)', true, $hasQty, $hasQty ? count($trenchRows) . ' صف حفريات محفوظ بالنظام' : 'أدخل صفوف الحفريات في تبويب حساب الكميات'],
            [4,  'بيان المواد (قائمة المواد وموازنتها)', true, $hasMats, $hasMats ? count($materials) . ' مادة مسجلة — أرفق بيان المستودع وشاشة UDS' : 'ارفع صرفية SAP أو أدخل المواد'],
            [5,  'بيان الأعمال المنفذة (المقايسة المسعّرة)', true, $hasBoq, $hasBoq ? count($boqItems) . ' بند مسعّر' : 'بيان الأعمال فارغ'],
            [6,  'الرسم المنفذ (الأزبلت As-Built)', true, $hasSketch, $hasSketch ? 'مرفق ومربوط بالكروكي' : 'ارفع ملف الأزبلت PDF'],
            [7,  'رسم العدادات', $hasMeter, !$hasMeter || $hasDocKw(['عداد', 'meter']), $hasMeter ? 'إلزامي لأوامر العدادات والإيصال' : 'لا ينطبق على نوع الأمر'],
            [8,  'نموذج التخريد', str_contains($woType, '460') || str_contains($woType, '450'), $hasDocKw(['تخريد', 'scrap']), 'ينطبق عند وجود إزالة/تخريد معدات أو كابلات'],
            [9,  'نموذج تركيب العدادات', $hasMeter, !$hasMeter || $hasDocKw(['عداد', 'meter']), $hasMeter ? 'إلزامي لإيصال الخدمة' : 'لا ينطبق'],
            [10, 'نموذج 190 و200', $hasMeter, !$hasMeter || $hasDocKw(['190', '200']), $hasMeter ? 'مطلوب لأوامر العدادات' : 'لا ينطبق'],
            [11, 'نموذج الحفر وتمديد الكيبل', $hasTrench || $hasMvCable, $hasDocKw(['حفر', 'تمديد', 'cable', 'daily']), 'تأكد من تغطية كامل طول المسار وتوقيع الاستشاري'],
            [12, 'نموذج تركيب الكباين', $hasPillar, !$hasPillar || $hasDocKw(['كبين', 'pillar']), $hasPillar ? 'إلزامي لوجود بند كباين' : 'لا ينطبق'],
            [13, 'نموذج تركيب المحطات', $hasStation, !$hasStation || $hasDocKw(['محط', 'station', 'rmu']), $hasStation ? 'إلزامي لوجود بند محطات' : 'لا ينطبق'],
            [14, 'نموذج تركيب النهايات واللحامات', $hasJointsOrTerms, !$hasJointsOrTerms || $hasDocKw(['نهايات', 'لحام', 'joint', 'term']), $hasJointsOrTerms ? 'إلزامي مع صور التاج لكل لحام ونهاية' : 'لا ينطبق'],
            [15, 'نموذج الأصول (SAP Assets)', true, $hasDocKw(['أصول', 'اصول', 'asset']), 'إجراء إلزامي قبل 155 (زرع الأصول + 222 GIS)'],
            [16, 'نموذج التفتيش والسلامة (SEC-FORM-21)', true, $hasDocKw(['سلام', 'safety', 'تفتيش', 'inspection']), 'تأكد من عدم وجود بنود «لا» مفتوحة وإكمال التواريخ والأختام'],
            [17, 'برنامج العمل اليومي للاستشاري', true, $hasDocKw(['يومي', 'daily', 'استشاري']), 'مطلوب طوال مدة المشروع وليس يوماً واحداً فقط'],
            [18, 'برنامج العمل اليومي للمقاول', true, $hasDocKw(['يومي', 'daily', 'مقاول']), 'تأكد من تطابق التواريخ والأطوال مع الإنجاز الفعلي'],
            [19, 'صور كل المراحل والبنود، واللحامات مع التاج', true, $hasDocKw(['صور', 'photo', 'img']), 'أرفق صور الحفر، الدك، اللحامات بالتاج، وإعادة السفلتة'],
            [20, 'تقارير اختبارات كوابل H.T (VLF + PD)', $hasMvCable || $hasMvTests, !($hasMvCable || $hasMvTests) || $hasDocKw(['اختبار', 'vlf', 'pd', 'ht', 'test']), ($hasMvCable || $hasMvTests) ? 'يجب تطابق عدد الشهادات وتقارير PD المطبوعة مع العدد المفوتر' : 'لا ينطبق'],
            [21, 'شهادة الإنجاز للجودة والمختبر', $hasTrench || $hasLabTests, !($hasTrench || $hasLabTests) || ($hasLabTests && $hasDocKw(['مختبر', 'جود', 'lab', 'quality'])), 'طابق الطول والعمق (0.80م للمتوسط) مع الأزبلت وتوقيع مراقب الجودة'],
            [22, 'نموذج الكشط والزفلتة حسب طلب الجهة الخدمية', $hasProtectedMill, !$hasProtectedMill || $hasDocKw(['كشط', 'milling']), $hasProtectedMill ? 'إلزامي لتبرير كشط الشوارع المصانة (2م/4م)!' : 'لا ينطبق'],
            [23, 'إثبات طلب الجهة الخدمية للكشط والزفلتة', $hasProtectedMill, !$hasProtectedMill || $hasDocKw(['أمانة', 'بلدية', 'كشط', 'milling']), $hasProtectedMill ? 'إلزامي عند تعارض عرض الكشط مع تصريح بلدي (1م)!' : 'لا ينطبق'],
        ];

        $out = [];
        foreach ($rows as [$num, $label, $app, $ready, $note]) {
            $status = !$app ? 'لا ينطبق' : ($ready ? 'مكتمل' : 'مطلوب مراجعة/إرفاق');
            $out[] = [
                'num'        => $num,
                'label'      => $label,
                'applicable' => $app,
                'ready'      => $ready,
                'status'     => $status,
                'note'       => $note,
            ];
        }
        return $out;
    }
}
