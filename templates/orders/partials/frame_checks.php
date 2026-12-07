<?php
declare(strict_types=1);

/**
 * RN-061 §5 — Display fallback for Auto-Review Markers when Ultra's src/ service
 * has not yet supplied $rn061Markers. Once Ultra passes $rn061Markers from src/,
 * this template file does ZERO checks and simply preserves the service result (H2).
 */
if (isset($rn061Markers) && is_array($rn061Markers)) {
    return;
}

$rn061Markers = [
    'banners'   => [],
    'boq_cells' => [],
    'mat_cells' => [],
    'has_red'   => false,
    'has_amber' => false,
];

$boqByCode = [];
$boqLvExcav   = 0.0;
$boqMvExcav   = 0.0;
$boqMvAsphLen = 0.0;
foreach ($boqItems as $bi) {
    $c = trim((string)($bi['item_code'] ?? ''));
    $q = (float)($bi['quantity'] ?? 0);
    $t = (float)($bi['contractor_line_total'] ?? 0);
    if (!isset($boqByCode[$c])) {
        $boqByCode[$c] = ['qty' => 0.0, 'total' => 0.0];
    }
    $boqByCode[$c]['qty']   += $q;
    $boqByCode[$c]['total'] += $t;
    if (str_starts_with($c, '3010101')) {
        $boqLvExcav += $q;
    } elseif (str_starts_with($c, '3010102')) {
        $boqMvExcav += $q;
    }
    if (in_array($c, ['301010213', '301010214', '301010215', '301010216', '301010107', '301010108'], true)) {
        $boqMvAsphLen += $q;
    }
}
$boqExcavLinear = $boqLvExcav + $boqMvExcav;

$trenchLvLen = 0.0;
$trenchMvLen = 0.0;
$allEarthNoPaver = ($trenchRows !== []);
foreach ($trenchRows as $tr) {
    if ((int)($tr['calc_excluded'] ?? 0) === 1) {
        continue;
    }
    $len = (float)($tr['length_m'] ?? 0);
    if ((int)($tr['lv_cables'] ?? 0) > 0) {
        $trenchLvLen += $len;
    }
    if ((int)($tr['mv_cables'] ?? 0) > 0) {
        $trenchMvLen += $len;
    }
    $layer = trim((string)($tr['street_layer'] ?? ''));
    if ($layer !== '' && $layer !== 'ترابي') {
        $allEarthNoPaver = false;
    }
    if (!empty($tr['use_paver'])) {
        $allEarthNoPaver = false;
    }
}

// Check 1 (Blue): Compare LV and MV trench lengths SEPARATELY (§9-2 mixed trench = 2 items); fire only if either differs > 2%
$c1Parts = [];
$lvDiffBad = ($trenchLvLen > 0.0 && $boqLvExcav > 0.0 && (abs($trenchLvLen - $boqLvExcav) / max($trenchLvLen, $boqLvExcav)) > 0.02);
$mvDiffBad = ($trenchMvLen > 0.0 && $boqMvExcav > 0.0 && (abs($trenchMvLen - $boqMvExcav) / max($trenchMvLen, $boqMvExcav)) > 0.02);
if ($lvDiffBad) {
    $pct = round(100.0 * abs($trenchLvLen - $boqLvExcav) / max($trenchLvLen, $boqLvExcav), 1);
    $c1Parts[] = 'LV: الحفريات ' . number_format($trenchLvLen, 1) . ' م ≠ المقايسة ' . number_format($boqLvExcav, 1) . ' م (' . $pct . '%)';
    foreach (array_keys($boqByCode) as $bc) {
        $bcStr = (string)$bc;
        if (str_starts_with($bcStr, '3010101')) {
            $rn061Markers['boq_cells'][$bcStr] = ['tone' => 'blue', 'text' => 'فرق حفر LV (' . number_format($trenchLvLen, 1) . ' ≠ ' . number_format($boqLvExcav, 1) . ' م)'];
        }
    }
}
if ($mvDiffBad) {
    $pct = round(100.0 * abs($trenchMvLen - $boqMvExcav) / max($trenchMvLen, $boqMvExcav), 1);
    $c1Parts[] = 'MV: الحفريات ' . number_format($trenchMvLen, 1) . ' م ≠ المقايسة ' . number_format($boqMvExcav, 1) . ' م (' . $pct . '%)';
    foreach (array_keys($boqByCode) as $bc) {
        $bcStr = (string)$bc;
        if (str_starts_with($bcStr, '3010102')) {
            $rn061Markers['boq_cells'][$bcStr] = ['tone' => 'blue', 'text' => 'فرق حفر MV (' . number_format($trenchMvLen, 1) . ' ≠ ' . number_format($boqMvExcav, 1) . ' م)'];
        }
    }
}
if ($c1Parts !== []) {
    $rn061Markers['banners'][] = ['tone' => 'blue', 'code' => 'RN061-1', 'text' => 'فحص 1: فرق أطوال الحفريات مقابل المقايسة — ' . implode(' · ', $c1Parts)];
}

// Check 2 (Blue — H3): compare ONLY real executed cable from reader (reader_exec_qty / exec_qty), NEVER SAP net_qty/issued_qty
$mat8114004Exec = 0.0;
foreach ($materials as $m) {
    $mc = trim((string)($m['material_code'] ?? $m['item_no'] ?? ''));
    if ($mc === '8114004') {
        $ev = $m['reader_exec_qty'] ?? $m['exec_qty'] ?? null;
        if ($ev !== null && $ev !== '') {
            $mat8114004Exec += (float)$ev;
        }
    }
}
$boq304202 = (float)($boqByCode['304010202']['qty'] ?? 0);
if ($mat8114004Exec > 0.0 && $boq304202 > 0.0 && (abs($mat8114004Exec - $boq304202) / max($mat8114004Exec, $boq304202)) > 0.02) {
    $msg2 = 'فحص 2: المنفذ الفعلي لكابل 500 (8114004 = ' . number_format($mat8114004Exec, 1) . ' م) ≠ بند التمديد 304010202 (' . number_format($boq304202, 1) . ' م)';
    $rn061Markers['banners'][] = ['tone' => 'blue', 'code' => 'RN061-2', 'text' => $msg2];
    $rn061Markers['boq_cells']['304010202'] = ['tone' => 'blue', 'text' => 'المنفذ 8114004 = ' . number_format($mat8114004Exec, 1) . ' م مقابل ' . number_format($boq304202, 1) . ' م'];
    $rn061Markers['mat_cells']['8114004']   = ['tone' => 'blue', 'text' => 'بند 304010202 = ' . number_format($boq304202, 1) . ' م'];
}

// Check 3 (Amber — RN-061 §5): 306010004 / 306010001 with all-earth excavation OR implied width > 3.0 m
$hasMill30604 = isset($boqByCode['306010004']);
$hasAsph30601 = isset($boqByCode['306010001']);
if ($hasMill30604 || $hasAsph30601) {
    $millQty   = $hasMill30604 ? (float)$boqByCode['306010004']['qty'] : 0.0;
    $millTotal = $hasMill30604 ? (float)$boqByCode['306010004']['total'] : 0.0;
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
        if ($hasMill30604) {
            $rn061Markers['boq_cells']['306010004'] = ['tone' => 'amber', 'text' => 'عرض ضمني ' . number_format($impliedW, 1) . ' م — يحتاج قرار وسند فئة أ/مصان'];
        }
        if ($allEarthNoPaver && $hasAsph30601) {
            $rn061Markers['boq_cells']['306010001'] = ['tone' => 'amber', 'text' => 'لا توجد صفوف أسفلت في جدول الحفريات'];
        }
    }
}

// Check 4 (Red): Order marked ready_for_approval with zero BOQ lines
if (in_array((string)($order['status'] ?? ''), ['ready_for_approval', 'ready'], true) && count($boqItems) === 0) {
    $rn061Markers['banners'][] = ['tone' => 'red', 'code' => 'RN061-4', 'text' => 'فحص 4 (مانع): الأمر موسوم «جاهز للاعتماد» بدون أي بند في المقايسة!'];
    $rn061Markers['has_red'] = true;
}
