<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\Helpers;
use MiPro\HorusReviewImporter;
use MiPro\Security;
use MiPro\TrenchCalcEngine;

/**
 * RN-061 §1 — the on-screen excavation frame «نموذج أعمال الحفريات» is the place of review AND editing: one row per
 * (طبقة، تربة، كابلات) as on the official form, its dropdowns on the cells, its segments (source, include, archive) one
 * click under it, and one «add segment» line. No calculation here: grouping = TrenchCalcEngine::formRows(), saving =
 * POST /orders/{id}/trench/save, adding = POST /orders/{id}/trench/add. The printout keeps frame_excavation_table.php.
 *
 * @var array<string, mixed> $order
 * @var int $orderId
 * @var array<int, array<string, mixed>> $trenchRows
 * @var bool $isLocked
 * @var array<int, array<string, true>> $trenchEdited cells a user corrected, per row id
 * @var array<int, array<string, mixed>> $boqItems the order's BOQ — read only, for the micro-trench lengths (301020001/2)
 * @var bool $trenchCurbs wo_trench_rows has the curbs flag (migration 045) — else the «بردورات» cells stay empty
 * @var list<array<string, mixed>> $trenchBoxes b21: the order's joint boxes «مربع اللحام» (wo_trench_boxes, migration 074) —
 *      shown under the totals, added / edited / archived through POST /orders/{id}/trench/box (op = add / edit / archive)
 * @var array<int, true> $trenchPaverChecks batch 35 review: segments whose «فرادة = نعم» came along with a layer change «مصان» →
 *      «رئيسي / فرعي» (TrenchCalcEngine::paverLayerChecks) — one plain line under the row, display only
 */
$tfEdit = !$isLocked && Auth::can('orders.edit');
$tfCurbs = (bool)($trenchCurbs ?? false);
$tfPaverChecks = $trenchPaverChecks ?? [];

$tfNum = static function (mixed $v): string {
    $n = (float)$v;
    return $n == 0.0 ? '' : rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
};
$tfListLayer = array_combine(TrenchCalcEngine::STREET_LAYERS, TrenchCalcEngine::STREET_LAYERS);
$tfListSoil = array_combine(TrenchCalcEngine::SOIL_TYPES, TrenchCalcEngine::SOIL_TYPES);
$tfListPaver = ['0' => '—', '1' => 'نعم'];
$tfListCurbs = ['0' => 'لا', '1' => 'نعم'];

// one cell: a dropdown / box when editable (with the value it started from, so only real changes are saved), else text
$tfCell = static function (string $key, string $field, string $value, ?array $list = null) use ($tfEdit): string {
    $label = Security::e(TrenchCalcEngine::EDITABLE_FIELDS[$field]);
    if (!$tfEdit) {
        return Security::e($list !== null ? ($value === '' || (($field === 'use_paver' || $field === 'curbs') && $value === '0') ? '' : (string)($list[$value] ?? $value)) : $value);
    }
    $name = 'rows[' . $key . ']';
    $html = '<input type="hidden" form="trench-edit" data-k="' . $key . '" name="' . $name . '[was_' . $field . ']" value="' . Security::e($value) . '">';
    $attrs = ' class="tf-in" form="trench-edit" data-k="' . $key . '" name="' . $name . '[' . $field . ']" aria-label="' . $label . '"';
    if ($list === null) {
        return $html . '<input type="text" inputmode="decimal" dir="ltr"' . $attrs . ' value="' . Security::e($value) . '">';
    }
    if (!array_key_exists($value, $list)) {
        $list = [$value => $value === '' ? '—' : $value] + $list; // a stored value outside the official list stays selectable
    }
    $html .= '<select' . $attrs . '>';
    foreach ($list as $v => $text) {
        $html .= '<option value="' . Security::e((string)$v) . '"' . ((string)$v === $value ? ' selected' : '') . '>' . Security::e((string)$text) . '</option>';
    }
    return $html . '</select>';
};
$tfIds = static fn(string $key, array $ids): string => $tfEdit
    ? '<input type="hidden" form="trench-edit" data-k="' . $key . '" name="rows[' . $key . '][ids]" value="' . Security::e(implode(',', $ids)) . '">'
    : '';

// the cells of one row of the official form (a grouped row or one segment)
// M-C: a segment whose street class has no source (TrenchCalcEngine::streetClassPending) is shown «— اختار نوع الشارع —»
// with an empty value and an empty «was_», so choosing ANY class (main / sub included) is posted and saved as the choice
$tfLayerCell = static function (string $key, array $v) use ($tfCell, $tfEdit, $tfListLayer): string {
    if (empty($v['class_pending'])) {
        return $tfCell($key, 'street_layer', $v['street_layer'], $tfListLayer);
    }
    $badge = '<span class="badge badge-review tf-class-pending">' . Security::e(TrenchCalcEngine::STREET_CLASS_PENDING_LABEL) . '</span>';
    if (!$tfEdit) {
        return $badge;
    }
    return $tfCell($key, 'street_layer', '', ['' => '— اختار نوع الشارع —'] + $tfListLayer) . ' ' . $badge;
};
$tfCells = static function (string $key, array $ids, array $v, string $lengthCell) use ($tfLayerCell, $tfCell, $tfIds, $tfListSoil, $tfListPaver, $tfListCurbs, $tfCurbs): string {
    return '<td>' . $tfIds($key, $ids) . $tfLayerCell($key, $v) . '</td>'
        . '<td>' . $tfCell($key, 'soil_type', $v['soil_type'], $tfListSoil) . '</td>'
        . '<td class="num">0.65</td><td class="num">' . $tfCell($key, 'lv_cables', $v['lv_cables']) . '</td>'
        . '<td class="num">0.80</td><td class="num">' . $tfCell($key, 'mv_cables', $v['mv_cables']) . '</td>'
        . '<td class="num tf-len">' . $lengthCell . '</td>'
        . '<td class="num">' . $tfCell($key, 'tile_width', $v['tile_width']) . '</td>'
        . '<td>' . $tfCell($key, 'tile_type', $v['tile_type'], TrenchCalcEngine::TILE_TYPES) . '</td>'
        . '<td>' . ($tfCurbs ? $tfCell($key, 'curbs', $v['curbs'], $tfListCurbs) : '') . '</td>' // بردورات الأرصفة (migration 045)
        . '<td>' . $tfCell($key, 'use_paver', $v['use_paver'], $tfListPaver) . '</td>'
        . '<td class="num">' . $tfCell($key, 'protected_width', $v['protected_width']) . '</td>';
};

$tfById = [];
foreach ($trenchRows as $r) {
    $tfById[(int)$r['id']] = $r;
}
// batch 29 re-review M2: the same «مقطع N» as D-18's message (TrenchCalcEngine::segmentPositions, all rows in id order)
$tfPos = TrenchCalcEngine::segmentPositions(array_values($trenchRows));

// one segment: its source line, include / exclude (tier B) and the archive button
$tfEdited = $trenchEdited ?? [];
$tfMeta = static function (array $tr) use ($orderId, $isLocked, $tfEdit, $tfPos, $tfEdited): string {
    $tier = (string)($tr['confidence_tier'] ?? '');
    $excluded = TrenchCalcEngine::isCalcExcluded($tr);
    $sizes = array_filter([
        trim((string)($tr['mv_size'] ?? '')) !== '' ? 'متوسط ' . $tr['mv_size'] : '',
        trim((string)($tr['lv_size'] ?? '')) !== '' ? 'منخفض ' . $tr['lv_size'] : '',
    ]);
    $base = Helpers::url('/orders/' . $orderId . '/trench/' . (int)$tr['id']);
    $html = '<div class="tf-meta-line"><span class="num">مقطع ' . $tfPos[(int)$tr['id']] . '</span>';
    if ($tier === 'A') {
        $html .= ' <span class="badge badge-approved">A «جاهز»</span>';
    } elseif ($tier === 'B') {
        $html .= ' <span class="badge badge-review">B «بضغطة»</span>';
    }
    $html .= ' <span class="form-hint">' . Security::e(HorusReviewImporter::sourceLabel($tr)) . ($sizes !== [] ? Security::e(' · ' . implode(' / ', $sizes)) : '') . '</span>';
    if (isset($tfEdited[(int)$tr['id']])) {
        $cells = array_intersect_key(TrenchCalcEngine::EDITABLE_FIELDS, $tfEdited[(int)$tr['id']]);
        $html .= ' <span class="badge badge-review">معدّل يدوي: ' . Security::e(implode('، ', $cells)) . '</span>';
    }
    if ($excluded) {
        $html .= ' <span class="form-hint"><strong>مش داخل في الحساب</strong> (' . Security::e(HorusReviewImporter::excludedReason($tr)) . ' — لحد ما تختاره)</span>';
    }
    if (!$isLocked && $tier === 'B') {
        $html .= '<form method="post" action="' . Security::e($base . '/include') . '">' . Security::csrfField()
            . '<input type="hidden" name="include" value="' . ($excluded ? '1' : '0') . '">'
            . '<button type="submit" class="btn btn-secondary btn-sm">' . ($excluded ? 'دخّله في الحساب' : 'شيله من الحساب') . '</button></form>';
    }
    if ($tfEdit) {
        $html .= '<form method="post" action="' . Security::e($base . '/delete') . '">' . Security::csrfField()
            . '<details class="row-del"><summary class="btn btn-danger-outline btn-sm">حذف…</summary>'
            . '<input type="text" name="reason" maxlength="500" class="input input-compact" placeholder="سبب الحذف (اختياري)" aria-label="سبب الحذف (اختياري)">'
            . '<button type="submit" class="btn btn-danger-outline btn-sm">أرشِف الصف</button></details></form>';
    }
    return $html . '</div>';
};

$tfRaw = static fn(array $r): array => [
    'street_layer'    => (string)($r['street_layer'] ?? ''),
    'soil_type'       => (string)($r['soil_type'] ?? ''),
    'lv_cables'       => (int)($r['lv_cables'] ?? 0) > 0 ? (string)(int)$r['lv_cables'] : '',
    'mv_cables'       => (int)($r['mv_cables'] ?? 0) > 0 ? (string)(int)$r['mv_cables'] : '',
    'tile_width'      => $tfNum($r['tile_width'] ?? 0),
    'tile_type'       => TrenchCalcEngine::tileComputes($r) ? (string)$r['tile_type'] : '',
    'curbs'           => (int)($r['curbs'] ?? 0) === 1 ? '1' : '0',
    'use_paver'       => !empty($r['use_paver']) ? '1' : '0',
    'protected_width' => $tfNum($r['protected_width'] ?? 0),
    'class_pending'   => TrenchCalcEngine::streetClassPending($r),
];
$tfSegmentRows = static function (array $ids, string $parent) use ($tfById, $tfCells, $tfCell, $tfRaw, $tfNum, $tfMeta): string {
    $html = '';
    foreach ($ids as $id) {
        $r = $tfById[$id];
        $key = 's' . $id;
        $html .= '<tr class="tf-seg no-print" id="seg-' . (int)$id . '" data-parent="' . $parent . '" data-row="' . $key . '" hidden>'
            . $tfCells($key, [$id], $tfRaw($r), $tfCell($key, 'length_m', $tfNum($r['length_m']))) . '</tr>'
            . '<tr class="tf-meta no-print" data-parent="' . $parent . '" hidden><td colspan="12">' . $tfMeta($r) . '</td></tr>';
    }
    return $html;
};

$tfGroups = TrenchCalcEngine::formRows($trenchRows, true);
// review of batch 2: the totals and the excluded segments come from the engine (display only, nothing summed here)
$tfTotals = TrenchCalcEngine::formTotals($tfGroups);
$tfOut = TrenchCalcEngine::excludedSummary($tfById);
$tfExcluded = $tfOut['ids'];
$tfSumLen = $tfTotals['length_m'];

// b21: the joint boxes — the cells of the official model rows 33–37 (depth from the type, TrenchCalcEngine::boxDepth; the
// paved total K × M), and one form per box (edit) + the archive form + the add form. Nothing is computed here but K × M.
$tfBoxes = array_values($trenchBoxes ?? []);
$tfBoxForm = static function (string $op, ?array $bx) use ($orderId, $tfListLayer, $tfListSoil, $tfNum): string {
    $v = static fn(string $f): string => (string)($bx[$f] ?? '');
    $sel = static function (string $name, array $list, string $cur, string $label): string {
        $h = '<label class="tf-box-f"><span>' . Security::e($label) . '</span><select name="' . $name . '" class="input input-compact" required>';
        if ($cur === '') {
            $h .= '<option value="" selected>—</option>';
        }
        foreach ($list as $val => $text) {
            $h .= '<option value="' . Security::e((string)$val) . '"' . ((string)$val === $cur ? ' selected' : '') . '>' . Security::e((string)$text) . '</option>';
        }
        return $h . '</select></label>';
    };
    $inp = static fn(string $name, string $cur, string $label, bool $req, string $dir = 'ltr', string $size = ''): string =>
        '<label class="tf-box-f"><span>' . Security::e($label) . '</span><input type="text" name="' . $name . '" class="input input-compact" dir="' . $dir . '"'
        . ($dir === 'ltr' ? ' inputmode="decimal"' : '') . ($size !== '' ? ' size="' . $size . '"' : '') . ' value="' . Security::e($cur) . '"' . ($req ? ' required' : '') . '></label>';
    return '<form method="post" class="tf-box-form" action="' . Security::e(Helpers::url('/orders/' . $orderId . '/trench/box')) . '">' . Security::csrfField()
        . '<input type="hidden" name="op" value="' . $op . '">' . ($bx !== null ? '<input type="hidden" name="box_id" value="' . (int)$bx['id'] . '">' : '')
        . $sel('street_layer', $tfListLayer, $v('street_layer'), TrenchCalcEngine::BOX_FIELDS['street_layer'])
        . $sel('soil_type', $tfListSoil, $v('soil_type'), TrenchCalcEngine::BOX_FIELDS['soil_type'])
        . $sel('box_type', TrenchCalcEngine::BOX_TYPES, $v('box_type'), TrenchCalcEngine::BOX_FIELDS['box_type'])
        . $inp('width_m', $bx !== null ? $tfNum($bx['width_m']) : '', TrenchCalcEngine::BOX_FIELDS['width_m'], true)
        . $inp('length_m', $bx !== null ? $tfNum($bx['length_m']) : '', TrenchCalcEngine::BOX_FIELDS['length_m'], true)
        . $inp('paved_width', $bx !== null ? $tfNum($bx['paved_width']) : '', TrenchCalcEngine::BOX_FIELDS['paved_width'], false)
        . $inp('paved_length', $bx !== null ? $tfNum($bx['paved_length']) : '', TrenchCalcEngine::BOX_FIELDS['paved_length'], false)
        . $inp('source_ref', $v('source_ref'), TrenchCalcEngine::BOX_FIELDS['source_ref'] . ' (إجباري: الملف + الصفحة)', true, 'auto', '40')
        . '<button type="submit" class="btn btn-secondary btn-sm">' . ($op === 'add' ? '+ أضف المربع' : 'احفظ المربع') . '</button></form>';
};
?>
<?php if ($tfEdit): ?>
    <form method="post" id="trench-add-form" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/trench/add')) ?>"><?= Security::csrfField() ?></form>
    <form method="post" id="trench-edit" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/trench/save')) ?>"><?= Security::csrfField() ?></form>
<?php endif; ?>
<div class="table-wrap">
    <table class="rn061-excav-table tf-table" id="rn061-excavation-table">
        <thead>
            <!-- owner 2026-12-09 (one header): the order data (رقم الأمر، التسليم، النوع، الموقع، المقاول، العقد) is the form
                 header above (frame_header.php) — not repeated here. The printout (frame_excavation_table.php) is unchanged. -->
            <tr>
                <th rowspan="3" style="width:11%;">طبقة الشارع</th>
                <th rowspan="3" style="width:13%;">نوع التربة</th>
                <th colspan="5">طول الحفرية وعدد الكابلات</th>
                <th colspan="2">البلاط والإعادات الأخرى</th>
                <th rowspan="3" style="width:5%;"<?= $tfCurbs ? ' title="بردورات 306020012 — على صفوف البلاط بس"' : '' ?>>بردورات<br>الأرصفة</th>
                <th rowspan="3" style="width:6%;" title="فرادة 306010003 — على أي أسفلت (رئيسي / فرعي ومصان) لما عرض الخندق أكتر من 1 م">استخدام<br>الفرادة</th>
                <th rowspan="3" style="width:7%;">عرض الشارع<br>المصان</th>
            </tr>
            <tr>
                <th colspan="2">جهد منخفض</th>
                <th colspan="2">جهد متوسط</th>
                <th rowspan="2" style="width:11%;">الطول (م)</th>
                <th rowspan="2" style="width:6%;">العرض</th>
                <th rowspan="2" style="width:12%;">النوع</th>
            </tr>
            <tr>
                <th style="width:5%;">العمق</th>
                <th style="width:6%;">عدد الكابلات</th>
                <th style="width:5%;">العمق</th>
                <th style="width:6%;">عدد الكابلات</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($tfGroups as $gi => $g): ?>
                <?php
                $gKey = 'g' . $gi;
                $gVals = [
                    'street_layer'    => $g['street_layer'],
                    'soil_type'       => $g['soil_type'],
                    'lv_cables'       => $g['lv'] > 0 ? (string)$g['lv'] : '',
                    'mv_cables'       => $g['mv'] > 0 ? (string)$g['mv'] : '',
                    'tile_width'      => $tfNum($g['tile_width'] ?? 0),
                    'tile_type'       => $g['tile_type'],
                    'curbs'           => !empty($g['curbs']) ? '1' : '0',
                    'use_paver'       => $g['use_paver'] ? '1' : '0',
                    'protected_width' => $tfNum($g['protected_width']),
                    'class_pending'   => !empty($g['class_pending']),
                ];
                $one = $g['segments'] === 1;
                $lenCell = ($one ? $tfCell($gKey, 'length_m', $tfNum($g['length_m'])) : '<strong>' . Security::e(number_format($g['length_m'], 1)) . '</strong>')
                    . '<button type="button" class="tf-toggle no-print" data-target="' . $gKey . '" aria-expanded="false">'
                    . ($one ? 'المصدر' : $g['segments'] . ' مقطع') . ' ▾</button>';
                ?>
                <tr class="rn061-excav-row" data-row="<?= $gKey ?>"><?= $tfCells($gKey, $g['ids'], $gVals, $lenCell) ?></tr>
                <?php
                // batch 35: a paver kept after «مصان» → «رئيسي / فرعي» (paverLayerChecks), or the reader's mark alone on a
                // «رئيسي / فرعي» row (paverUnsourced: not billed) — never hidden; the employee confirms it (POST /trench/save,
                // use_paver = 1 → paver_source = 'user', migration 090, through the same preview)
                $tfPaverIds = array_values(array_filter($g['ids'], static fn($id): bool => isset($tfPaverChecks[(int)$id]) || TrenchCalcEngine::paverUnsourced($tfById[(int)$id])));
                $tfPaverOpen = array_values(array_filter($tfPaverIds, static fn($id): bool => TrenchCalcEngine::paverUnsourced($tfById[(int)$id])));
                ?>
                <?php if ($tfPaverIds !== []): ?>
                    <tr class="tf-paver-note no-print" data-paver-check="<?= Security::e(implode(',', $tfPaverIds)) ?>" data-paver-unsourced="<?= Security::e(implode(',', $tfPaverOpen)) ?>"><td colspan="12" class="form-hint"><?= $one ? '' : Security::e(implode('، ', array_map(static fn($id): string => 'مقطع ' . $tfPos[(int)$id], $tfPaverIds)) . ': ') ?><?= Security::e(TrenchCalcEngine::PAVER_LAYER_NOTE) ?><?= $tfPaverOpen !== [] ? ' ' . Security::e(TrenchCalcEngine::PAVER_UNSOURCED_NOTE) : '' ?>
                        <?php if ($tfEdit && $tfPaverOpen !== []): ?>
                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/trench/save')) ?>" style="display:inline;"><?= Security::csrfField() ?><input type="hidden" name="complete" value="1">
                                <?php foreach ($tfPaverOpen as $tfPid): ?><input type="hidden" name="rows[p<?= (int)$tfPid ?>][ids]" value="<?= (int)$tfPid ?>"><input type="hidden" name="rows[p<?= (int)$tfPid ?>][use_paver]" value="1"><input type="hidden" name="rows[p<?= (int)$tfPid ?>][was_use_paver]" value="0"><?php endforeach; ?>
                                <button type="submit" class="btn btn-secondary btn-sm">الفرادة اتعملت — احسبها</button></form>
                        <?php endif; ?></td></tr>
                <?php endif; ?>
                <?php if ($one): ?>
                    <tr class="tf-meta no-print" data-parent="<?= $gKey ?>" hidden><td colspan="12"><?= $tfMeta($tfById[$g['ids'][0]]) ?></td></tr>
                <?php else: ?>
                    <?= $tfSegmentRows($g['ids'], $gKey) ?>
                <?php endif; ?>
            <?php endforeach; ?>

            <?php if ($trenchRows === []): ?>
                <tr><td colspan="12" style="padding:1rem; color:#64748B;">لا توجد صفوف حفر مسجّلة لهذا الأمر بعد.</td></tr>
            <?php else: ?>
                <tr class="rn061-excav-subhead">
                    <td colspan="6">إجمالي أطوال الحفرية (<?= Security::e((string)count($tfGroups)) ?> صف مجمّع من <?= Security::e((string)$tfTotals['segments']) ?> مقطع)</td>
                    <td class="num"><strong><?= Security::e(number_format($tfSumLen, 1)) ?></strong></td>
                    <td colspan="5"></td>
                </tr>
            <?php endif; ?>

            <!-- owner 2026-12-09: under the totals only one line: the excluded segments (closed), the add-segment line and the
                 welding box each open on click -->
            <tr class="no-print">
                <td colspan="12" class="tf-section tf-links">
                    <?php if ($tfEdit): ?>
                        <button type="button" class="tf-toggle" data-target="add" aria-expanded="false">+ مقطع جديد</button>
                    <?php endif; ?>
                    <button type="button" class="tf-toggle" data-target="weld" aria-expanded="false">+ مربع لحام</button>
                    <?php if ($tfExcluded !== []): ?>
                        <button type="button" class="tf-toggle" data-target="out" aria-expanded="false"><?php
                            // owner 2026-12-09 «ليه بقي؟»: the button says why (duplicate copy / not Confirmed / reader doubt) and how long
                            $tfWhyText = implode('، ', array_map(static fn(string $k, int $v): string => $v . ' ' . $k, array_keys($tfOut['reasons']), $tfOut['reasons']));
                            ?><?= Security::e((string)count($tfExcluded)) ?> مقطع مش داخلين في الحساب (<span dir="ltr"><?= Security::e(number_format($tfOut['length_m'], 1)) ?></span> م): <?= Security::e($tfWhyText) ?> ▾</button>
                    <?php endif; ?>
                </td>
            </tr>
            <?php if ($tfExcluded !== []): ?>
                <?= $tfSegmentRows($tfExcluded, 'out') ?>
            <?php endif; ?>

            <?php if ($tfEdit): ?>
                <tr class="tf-add no-print" data-parent="add" hidden>
                    <td><select class="tf-in" form="trench-add-form" name="street_layer" aria-label="طبقة الشارع"><?php foreach ($tfListLayer as $v): ?><option value="<?= Security::e($v) ?>"><?= Security::e($v) ?></option><?php endforeach; ?></select></td>
                    <td><select class="tf-in" form="trench-add-form" name="soil_type" aria-label="نوع التربة"><?php foreach ($tfListSoil as $v): ?><option value="<?= Security::e($v) ?>"><?= Security::e($v) ?></option><?php endforeach; ?></select></td>
                    <td class="num">0.65</td>
                    <td><input class="tf-in" form="trench-add-form" type="text" inputmode="decimal" dir="ltr" name="lv_cables" placeholder="منخفض" value="" required></td>
                    <td class="num">0.80</td>
                    <td><input class="tf-in" form="trench-add-form" type="text" inputmode="decimal" dir="ltr" name="mv_cables" placeholder="متوسط" value="" required></td>
                    <td><input class="tf-in" form="trench-add-form" type="text" inputmode="decimal" dir="ltr" name="length_m" placeholder="الطول" aria-label="الطول (م)" required></td>
                    <td><input class="tf-in" form="trench-add-form" type="text" inputmode="decimal" dir="ltr" name="tile_width" value="" aria-label="عرض البلاط (م)"></td>
                    <td><select class="tf-in" form="trench-add-form" name="tile_type" aria-label="نوع البلاط"><?php foreach (TrenchCalcEngine::TILE_TYPES as $v => $text): ?><option value="<?= Security::e((string)$v) ?>"><?= Security::e($text) ?></option><?php endforeach; ?></select></td>
                    <td><?php if ($tfCurbs): ?><select class="tf-in" form="trench-add-form" name="curbs" aria-label="بردورات"><?php foreach ($tfListCurbs as $v => $text): ?><option value="<?= Security::e((string)$v) ?>"><?= Security::e($text) ?></option><?php endforeach; ?></select><?php endif; ?></td>
                    <td><select class="tf-in" form="trench-add-form" name="use_paver" aria-label="استخدام الفرادة"><option value="0">—</option><option value="1">نعم</option></select></td>
                    <td><input class="tf-in" form="trench-add-form" type="text" inputmode="decimal" dir="ltr" name="protected_width" value="" aria-label="عرض الشارع المصان (م)"></td>
                </tr>
                <tr class="tf-add no-print" data-parent="add" hidden>
                    <td colspan="12" class="tf-section"><button type="submit" form="trench-add-form" class="btn btn-secondary btn-sm">+ أضف المقطع</button> <span class="form-hint">(اكتب 0 لو مفيش كابلات)</span></td>
                </tr>
            <?php endif; ?>

            <!-- حفريات دقيقة (Micro-trenching section — RN-061 §3): a row shows only when the order has that length; it is
                 entered once, in «إضافات يدوية» (extra_301020001 / extra_301020002 → بيان الأعمال), and read back from there -->
            <?php
            $tfMicro = array_filter(TrenchCalcEngine::microTrenchLengths($boqItems ?? []), static fn(array $m): bool => (float)$m['len'] > 0);
            $tfMicroFirst = true;
            ?>
            <?php foreach ($tfMicro as $tfCode => $tfM): ?>
                <tr class="rn061-excav-subhead">
                    <td>إسفلتي رئيسي</td>
                    <td colspan="2"><?= Security::e($tfM['label']) ?></td>
                    <?php if ($tfMicroFirst): ?><td rowspan="<?= count($tfMicro) ?>">الطول</td><?php endif; ?>
                    <td colspan="2"><?= Security::e($tfM['col']) ?></td>
                    <td class="num"><?= Security::e($tfCode) ?></td>
                    <td colspan="5" class="num"><?= Security::e(number_format($tfM['len'], 2)) ?></td>
                </tr>
                <?php $tfMicroFirst = false; ?>
            <?php endforeach; ?>

            <!-- أبعاد مربع اللحام وأبعاد الشارع المصان (RN-061 §3 / M4: بدون بيانات ثابتة) — b21: the order's boxes from
                 wo_trench_boxes (each with its source), shown when there are any; the add form opens on «+ مربع لحام» -->
            <tr class="rn061-excav-subhead" id="tf-boxes"<?= $tfBoxes === [] ? ' data-parent="weld" hidden' : '' ?>>
                <td>نوع الشارع</td>
                <td>نوع التربة</td>
                <td>النوع</td>
                <td>العمق</td>
                <td>العرض</td>
                <td>الطول</td>
                <td colspan="2">أبعاد مربع اللحام</td>
                <td colspan="2">أبعاد الشارع المصان</td>
                <td colspan="2">الإجمالي للشارع المصان</td>
            </tr>
            <?php foreach ($tfBoxes as $bi => $bx): ?>
                <?php
                $bxW = (float)$bx['width_m'];
                $bxL = (float)$bx['length_m'];
                $bxK = (float)$bx['paved_width'];
                $bxM = (float)$bx['paved_length'];
                ?>
                <tr class="tf-box-row" data-box="<?= (int)$bx['id'] ?>">
                    <td><?= Security::e((string)$bx['street_layer']) ?></td>
                    <td><?= Security::e((string)$bx['soil_type']) ?></td>
                    <td class="num"><?= Security::e((string)$bx['box_type']) ?></td>
                    <td class="num"><?= Security::e(number_format(TrenchCalcEngine::boxDepth((string)$bx['box_type']), 2)) ?></td>
                    <td class="num"><?= Security::e($tfNum($bxW)) ?></td>
                    <td class="num"><?= Security::e($tfNum($bxL)) ?></td>
                    <td colspan="2" class="num" dir="ltr"><?= Security::e($tfNum($bxW) . ' × ' . $tfNum($bxL)) ?></td>
                    <td colspan="2" class="num" dir="ltr"><?= $bxK > 0 || $bxM > 0 ? Security::e($tfNum($bxK) . ' × ' . $tfNum($bxM)) : '' ?></td>
                    <td colspan="2" class="num"><?= $bxK > 0 && $bxM > 0 ? Security::e(number_format(round($bxK * $bxM, 2), 2)) : '' ?></td>
                </tr>
                <tr class="tf-meta no-print">
                    <td colspan="12">
                        <div class="tf-meta-line"><span class="num">مربع <?= (int)$bi + 1 ?></span>
                            <span class="form-hint">المصدر: <?= Security::e((string)($bx['source_ref'] ?? '')) ?><?= trim((string)($bx['notes'] ?? '')) !== '' ? Security::e(' · ' . $bx['notes']) : '' ?></span>
                            <?php if ($tfEdit): ?>
                                <details class="row-del"><summary class="btn btn-secondary btn-sm">تعديل…</summary><?= $tfBoxForm('edit', $bx) ?></details>
                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/trench/box')) ?>"><?= Security::csrfField() ?>
                                    <input type="hidden" name="op" value="archive"><input type="hidden" name="box_id" value="<?= (int)$bx['id'] ?>">
                                    <details class="row-del"><summary class="btn btn-danger-outline btn-sm">حذف…</summary>
                                        <input type="text" name="reason" maxlength="500" class="input input-compact" placeholder="سبب الحذف (اختياري)" aria-label="سبب الحذف (اختياري)">
                                        <button type="submit" class="btn btn-danger-outline btn-sm">أرشِف المربع</button></details></form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($tfBoxes === []): ?>
                <tr data-parent="weld" hidden>
                    <td colspan="12" class="form-hint" style="padding:0.55rem;">— لا توجد بيانات مربع لحام مسجّلة —</td>
                </tr>
            <?php endif; ?>
            <?php if ($tfEdit): ?>
                <tr class="tf-add no-print" data-parent="weld" hidden>
                    <td colspan="12" class="tf-section"><strong>مربع لحام جديد</strong> <span class="form-hint">(من مصدر بس — العمق من النوع: HT 0.80 / LT 0.65؛ مربع على شارع مصان محتاج عرض وطول الشارع المصان)</span><?= $tfBoxForm('add', null) ?></td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<?php if ($tfEdit): ?>
    <input type="hidden" form="trench-edit" name="complete" value="1">
<?php endif; ?>

<div class="tf-actions no-print">
    <span class="form-hint"><?= $tfEdit ? 'عدّل أي خانة واضغط «احفظ التعديلات». الصف المجمّع بيغيّر كل مقاطعه، والطول بيتعدّل من المقطع نفسه.' : 'للعرض فقط.' ?></span>
    <?php if ($tfEdit): ?>
        <button type="submit" form="trench-edit" class="btn btn-primary" id="tf-save" hidden>احفظ التعديلات</button>
    <?php endif; ?>
    <?php if ($trenchRows !== [] && $tfEdit): ?>
        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/trench/calculate')) ?>" style="margin:0;">
            <?= Security::csrfField() ?>
            <button type="submit" class="btn btn-primary" id="tf-calc">احسب المقايسة بقواعد العقد</button>
        </form>
    <?php endif; ?>
</div>

<script>
(function () {
    var table = document.getElementById('rn061-excavation-table');
    if (!table) return;
    table.querySelectorAll('.tf-toggle').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var open = btn.getAttribute('aria-expanded') !== 'true';
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            table.querySelectorAll('tr[data-parent="' + btn.getAttribute('data-target') + '"]').forEach(function (tr) { tr.hidden = !open; });
        });
    });
    // «ضمّه للحساب» from the read-only frame (#seg-ID): open that segment's group and bring it into view
    var segHash = /^#seg-(\d+)$/.exec(location.hash || '');
    var seg = segHash ? document.getElementById('seg-' + segHash[1]) : null;
    if (seg) {
        var grp = seg.getAttribute('data-parent');
        var gBtn = grp ? table.querySelector('.tf-toggle[data-target="' + grp + '"]') : null;
        if (gBtn && gBtn.getAttribute('aria-expanded') !== 'true') { gBtn.click(); }
        seg.hidden = false;
        if (seg.nextElementSibling && seg.nextElementSibling.classList.contains('tf-meta')) { seg.nextElementSibling.hidden = false; }
        seg.classList.add('is-target');
        seg.scrollIntoView({ block: 'center' });
    }

    var form = document.getElementById('trench-edit');
    if (!form) return;
    var save = document.getElementById('tf-save');
    var calc = document.getElementById('tf-calc');
    var saving = false;
    var changed = function (el) {
        if (el.tagName === 'SELECT') return !el.options[el.selectedIndex].defaultSelected;
        return el.value !== el.defaultValue;
    };
    var dirtyRows = function () { return table.querySelectorAll('tr.is-dirty[data-row]'); };
    var refresh = function (el) {
        var tr = el.closest('tr[data-row]');
        if (!tr) return;
        var dirty = Array.prototype.some.call(tr.querySelectorAll('.tf-in'), changed);
        tr.classList.toggle('is-dirty', dirty);
        var n = dirtyRows().length;
        save.hidden = n === 0;
        save.textContent = 'احفظ التعديلات (' + n + ' صف)';
        if (calc) calc.disabled = n > 0; // calculating now would drop what is typed and not saved
    };
    table.addEventListener('input', function (e) { if (e.target.getAttribute('form') === 'trench-edit') refresh(e.target); });
    table.addEventListener('change', function (e) { if (e.target.getAttribute('form') === 'trench-edit') refresh(e.target); });
    // only the changed rows are sent
    form.addEventListener('submit', function () {
        saving = true;
        var keys = {};
        dirtyRows().forEach(function (tr) { keys[tr.getAttribute('data-row')] = true; });
        document.querySelectorAll('[form="trench-edit"][data-k]').forEach(function (el) { el.disabled = !keys[el.getAttribute('data-k')]; });
    });
    window.addEventListener('pageshow', function () {
        document.querySelectorAll('[form="trench-edit"][data-k]').forEach(function (el) { el.disabled = false; });
    });
    window.addEventListener('beforeunload', function (e) {
        if (!saving && dirtyRows().length) { e.preventDefault(); e.returnValue = ''; }
    });
})();
</script>
