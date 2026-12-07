<?php
declare(strict_types=1);

/**
 * RN-061 §5 — Mandatory Auto-Review Markers on the Official Output Frames (RN-044).
 * Pure read-only check evaluator over the order's loaded arrays ($order, $boqItems, $trenchRows, $materials, $sapMatched, $discrepancies).
 * Produces:
 *   $rn061Markers = [
 *     'banners'    => [ ['tone' => 'red'|'amber'|'blue', 'code' => string, 'text' => string] ],
 *     'boq_cells'  => [ item_code => ['tone' => 'amber'|'blue'|'red', 'text' => string] ],
 *     'mat_cells'  => [ item_no   => ['tone' => 'amber'|'blue'|'red', 'text' => string] ],
 *     'has_red'    => bool,
 *     'has_amber'  => bool,
 *   ]
 */
$rn061Markers = [
    'banners'   => [],
    'boq_cells' => [],
    'mat_cells' => [],
    'has_red'   => false,
    'has_amber' => false,
];

$boqByCode = [];
$boqExcavLinear = 0.0;
$boqMvAsphLen   = 0.0;
foreach ($boqItems as $bi) {
    $c = trim((string)($bi['item_code'] ?? ''));
    $q = (float)($bi['quantity'] ?? 0);
    $t = (float)($bi['contractor_line_total'] ?? 0);
    if (!isset($boqByCode[$c])) {
        $boqByCode[$c] = ['qty' => 0.0, 'total' => 0.0];
    }
    $boqByCode[$c]['qty']   += $q;
    $boqByCode[$c]['total'] += $t;
    if (str_starts_with($c, '3010101') || str_starts_with($c, '3010102')) {
        $boqExcavLinear += $q;
    }
    if (in_array($c, ['301010213', '301010214', '301010215', '301010216', '301010107', '301010108'], true)) {
        $boqMvAsphLen += $q;
    }
}

$trenchTotalLen = 0.0;
$allEarthNoPaver = ($trenchRows !== []);
foreach ($trenchRows as $tr) {
    if ((int)($tr['calc_excluded'] ?? 0) === 1) {
        continue;
    }
    $trenchTotalLen += (float)($tr['length_m'] ?? 0);
    $layer = trim((string)($tr['street_layer'] ?? ''));
    if ($layer !== '' && $layer !== 'ترابي') {
        $allEarthNoPaver = false;
    }
    if (!empty($tr['use_paver'])) {
        $allEarthNoPaver = false;
    }
}

// Check 1 (Blue): Σ excavation length in الحفريات vs Σ excavation lines in المقايسة (>2% diff)
if ($trenchTotalLen > 0.0 && $boqExcavLinear > 0.0) {
    $diffPct = abs($trenchTotalLen - $boqExcavLinear) / max($trenchTotalLen, $boqExcavLinear);
    if ($diffPct > 0.02) {
        $msg = 'فحص 1: مجموع أطوال الحفريات (' . number_format($trenchTotalLen, 1) . ' م) ≠ بنود الحفر بالمقايسة (' . number_format($boqExcavLinear, 1) . ' م) — فرق ' . number_format($diffPct * 100, 1) . '%';
        $rn061Markers['banners'][] = ['tone' => 'blue', 'code' => 'RN061-1', 'text' => $msg];
        foreach (array_keys($boqByCode) as $bc) {
            $bcStr = (string)$bc;
            if (str_starts_with($bcStr, '3010101') || str_starts_with($bcStr, '3010102')) {
                $rn061Markers['boq_cells'][$bcStr] = ['tone' => 'blue', 'text' => 'فرق طول الحفريات مقابل المقايسة (' . number_format($trenchTotalLen, 1) . ' ≠ ' . number_format($boqExcavLinear, 1) . ' م)'];
            }
        }
    }
}

// Check 2 (Blue): Executed/Issued cable 8114004 in المواد vs BOQ 304010202
$mat8114004 = 0.0;
foreach ($materials as $m) {
    $mc = trim((string)($m['material_code'] ?? $m['item_no'] ?? ''));
    if ($mc === '8114004') {
        $mat8114004 += (float)($m['actual_qty'] ?? $m['executed_qty'] ?? $m['net_qty'] ?? $m['issued_qty'] ?? 0);
    }
}
if ($mat8114004 <= 0.0) {
    foreach ($sapMatched as $sm) {
        $mc = trim((string)($sm['material_code'] ?? ''));
        if ($mc === '8114004') {
            $mat8114004 += (float)($sm['net_qty'] ?? $sm['issued_qty'] ?? 0);
        }
    }
}
$boq304202 = (float)($boqByCode['304010202']['qty'] ?? 0);
if ($mat8114004 > 0.0 && $boq304202 > 0.0 && (abs($mat8114004 - $boq304202) / max($mat8114004, $boq304202)) > 0.02) {
    $msg2 = 'فحص 2: كابل 500 (8114004) في المواد (' . number_format($mat8114004, 1) . ' م) ≠ بند التمديد 304010202 (' . number_format($boq304202, 1) . ' م)';
    $rn061Markers['banners'][] = ['tone' => 'blue', 'code' => 'RN061-2', 'text' => $msg2];
    $rn061Markers['boq_cells']['304010202'] = ['tone' => 'blue', 'text' => 'المواد 8114004 = ' . number_format($mat8114004, 1) . ' م مقابل ' . number_format($boq304202, 1) . ' م'];
    $rn061Markers['mat_cells']['8114004']   = ['tone' => 'blue', 'text' => 'بند 304010202 = ' . number_format($boq304202, 1) . ' م'];
}

// Check 3 (Amber): Milling/asphalt (306010004/306010001) with all-earth excavation OR implied width > 3.0 m
$millCode = isset($boqByCode['306010004']) ? '306010004' : (isset($boqByCode['306010005']) ? '306010005' : (isset($boqByCode['306010006']) ? '306010006' : ''));
$hasAsphOrMill = ($millCode !== '' || isset($boqByCode['306010001']));
if ($hasAsphOrMill) {
    $millQty   = $millCode !== '' ? (float)$boqByCode[$millCode]['qty'] : 0.0;
    $millTotal = $millCode !== '' ? (float)$boqByCode[$millCode]['total'] : 0.0;
    $baseLen   = $boqMvAsphLen > 0.0 ? $boqMvAsphLen : $boqExcavLinear;
    $impliedW  = ($millQty > 0.0 && $baseLen > 0.0) ? round($millQty / $baseLen, 1) : 0.0;

    if ($impliedW > 3.0 || $allEarthNoPaver) {
        $parts = [];
        if ($impliedW > 3.0) {
            $parts[] = 'العرض الضمني ' . number_format($impliedW, 1) . ' م (' . number_format($millQty, 1) . ' م² ÷ ' . number_format($baseLen, 1) . ' م) بقيمة ' . number_format($millTotal, 2) . ' ر.س';
        }
        if ($allEarthNoPaver) {
            $parts[] = 'كل صفوف الحفريات «ترابي» وبدون فرادة';
        }
        $msg3 = 'فحص 3 (قرار مطلوب): كشط/أسفلت بلا سند كافٍ في الحفريات — ' . implode(' · ', $parts);
        $rn061Markers['banners'][] = ['tone' => 'amber', 'code' => 'RN061-3', 'text' => $msg3];
        $rn061Markers['has_amber'] = true;
        if ($millCode !== '') {
            $rn061Markers['boq_cells'][$millCode] = ['tone' => 'amber', 'text' => 'عرض ضمني ' . number_format($impliedW, 1) . ' م — يحتاج قرار وسند فئة أ/مصان'];
        }
        if ($allEarthNoPaver && isset($boqByCode['306010001'])) {
            $rn061Markers['boq_cells']['306010001'] = ['tone' => 'amber', 'text' => 'لا توجد صفوف أسفلت في جدول الحفريات'];
        }
    }
}

// Check 4 (Red): Order marked ready_for_approval with zero BOQ lines
if (in_array((string)($order['status'] ?? ''), ['ready_for_approval', 'ready'], true) && count($boqItems) === 0) {
    $rn061Markers['banners'][] = ['tone' => 'red', 'code' => 'RN061-4', 'text' => 'فحص 4 (مانع): الأمر موسوم «جاهز للاعتماد» بدون أي بند في المقايسة!'];
    $rn061Markers['has_red'] = true;
}

// Check 5 (Blue): Discrepancies between calculation engine and BOQ lines
foreach ($discrepancies ?? [] as $disc) {
    $dc = trim((string)($disc['item_code'] ?? ''));
    if ($dc !== '' && !isset($rn061Markers['boq_cells'][$dc])) {
        $rn061Markers['boq_cells'][$dc] = ['tone' => 'blue', 'text' => 'فرق حصر المحرك: ' . number_format((float)($disc['calc_qty'] ?? 0), 2) . ' مقابل المقايسة ' . number_format((float)($disc['boq_qty'] ?? 0), 2)];
    }
}
