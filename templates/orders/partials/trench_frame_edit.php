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
 */
$tfEdit = !$isLocked && Auth::can('orders.edit');

$tfNum = static function (mixed $v): string {
    $n = (float)$v;
    return $n == 0.0 ? '' : rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
};
$tfListLayer = array_combine(TrenchCalcEngine::STREET_LAYERS, TrenchCalcEngine::STREET_LAYERS);
$tfListSoil = array_combine(TrenchCalcEngine::SOIL_TYPES, TrenchCalcEngine::SOIL_TYPES);
$tfListPaver = ['0' => '—', '1' => 'نعم'];

// one cell: a dropdown / box when editable (with the value it started from, so only real changes are saved), else text
$tfCell = static function (string $key, string $field, string $value, ?array $list = null) use ($tfEdit): string {
    $label = Security::e(TrenchCalcEngine::EDITABLE_FIELDS[$field]);
    if (!$tfEdit) {
        return Security::e($list !== null ? ($value === '' || ($field === 'use_paver' && $value === '0') ? '' : (string)($list[$value] ?? $value)) : $value);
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
$tfCells = static function (string $key, array $ids, array $v, string $lengthCell) use ($tfCell, $tfIds, $tfListLayer, $tfListSoil, $tfListPaver): string {
    return '<td>' . $tfIds($key, $ids) . $tfCell($key, 'street_layer', $v['street_layer'], $tfListLayer) . '</td>'
        . '<td>' . $tfCell($key, 'soil_type', $v['soil_type'], $tfListSoil) . '</td>'
        . '<td class="num">0.65</td><td class="num">' . $tfCell($key, 'lv_cables', $v['lv_cables']) . '</td>'
        . '<td class="num">0.80</td><td class="num">' . $tfCell($key, 'mv_cables', $v['mv_cables']) . '</td>'
        . '<td class="num tf-len">' . $lengthCell . '</td>'
        . '<td class="num">' . $tfCell($key, 'tile_width', $v['tile_width']) . '</td>'
        . '<td>' . $tfCell($key, 'tile_type', $v['tile_type'], TrenchCalcEngine::TILE_TYPES) . '</td>'
        . '<td></td>' // بردورات الأرصفة: the system stores no value for it yet
        . '<td>' . $tfCell($key, 'use_paver', $v['use_paver'], $tfListPaver) . '</td>'
        . '<td class="num">' . $tfCell($key, 'protected_width', $v['protected_width']) . '</td>';
};

$tfById = [];
$tfPos = [];
foreach (array_values($trenchRows) as $i => $r) {
    $tfById[(int)$r['id']] = $r;
    $tfPos[(int)$r['id']] = $i + 1;
}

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
    'use_paver'       => !empty($r['use_paver']) ? '1' : '0',
    'protected_width' => $tfNum($r['protected_width'] ?? 0),
];
$tfSegmentRows = static function (array $ids, string $parent) use ($tfById, $tfCells, $tfCell, $tfRaw, $tfNum, $tfMeta): string {
    $html = '';
    foreach ($ids as $id) {
        $r = $tfById[$id];
        $key = 's' . $id;
        $html .= '<tr class="tf-seg no-print" data-parent="' . $parent . '" data-row="' . $key . '" hidden>'
            . $tfCells($key, [$id], $tfRaw($r), $tfCell($key, 'length_m', $tfNum($r['length_m']))) . '</tr>'
            . '<tr class="tf-meta no-print" data-parent="' . $parent . '" hidden><td colspan="12">' . $tfMeta($r) . '</td></tr>';
    }
    return $html;
};

$tfGroups = TrenchCalcEngine::formRows($trenchRows, true);
$tfExcluded = array_keys(array_filter($tfById, static fn(array $r): bool => TrenchCalcEngine::isCalcExcluded($r)));
$tfSumLen = array_sum(array_column($tfGroups, 'length_m'));
?>
<?php if ($tfEdit): ?>
    <form method="post" id="trench-add-form" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/trench/add')) ?>"><?= Security::csrfField() ?></form>
    <form method="post" id="trench-edit" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/trench/save')) ?>"><?= Security::csrfField() ?></form>
<?php endif; ?>
<div class="table-wrap">
    <table class="rn061-excav-table tf-table" id="rn061-excavation-table">
        <thead>
            <tr>
                <th colspan="2">رقم أمر العمل: <span class="num"><?= Security::e((string)($order['wo_number'] ?? '—')) ?></span><br>تاريخ التسليم: <span class="num"><?= Security::e((string)($order['delivery_date'] ?? '—')) ?></span></th>
                <th colspan="4">النوع: <span class="num"><?= Security::e((string)($order['wo_type'] ?? '—')) ?></span><br>الحي / الموقع: <?= Security::e((string)($order['location'] ?? '—')) ?></th>
                <th colspan="6">المقاول: مؤسسة السهلي للمقاولات<br>العقد: <span class="num"><?= Security::e((string)($order['contract_no'] ?? '—')) ?></span><br>الاستشاري: <?= Security::e(\MiPro\WorkOrderRepository::consultantName($order) ?: '—') ?></th>
            </tr>
            <tr>
                <th rowspan="3" style="width:11%;">طبقة الشارع</th>
                <th rowspan="3" style="width:13%;">نوع التربة</th>
                <th colspan="5">طول الحفرية وعدد الكابلات</th>
                <th colspan="2">البلاط والإعادات الأخرى</th>
                <th rowspan="3" style="width:5%;">بردورات<br>الأرصفة</th>
                <th rowspan="3" style="width:6%;" title="فرادة 306010003 — على الأسفلت المصان بس">استخدام<br>الفرادة</th>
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
                    'use_paver'       => $g['use_paver'] ? '1' : '0',
                    'protected_width' => $tfNum($g['protected_width']),
                ];
                $one = $g['segments'] === 1;
                $lenCell = ($one ? $tfCell($gKey, 'length_m', $tfNum($g['length_m'])) : '<strong>' . Security::e(number_format($g['length_m'], 1)) . '</strong>')
                    . '<button type="button" class="tf-toggle no-print" data-target="' . $gKey . '" aria-expanded="false">'
                    . ($one ? 'المصدر' : $g['segments'] . ' مقطع') . ' ▾</button>';
                ?>
                <tr class="rn061-excav-row" data-row="<?= $gKey ?>"><?= $tfCells($gKey, $g['ids'], $gVals, $lenCell) ?></tr>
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
                    <td colspan="6">إجمالي أطوال الحفرية (<?= Security::e((string)count($tfGroups)) ?> صف مجمّع من <?= Security::e((string)array_sum(array_column($tfGroups, 'segments'))) ?> مقطع)</td>
                    <td class="num"><strong><?= Security::e(number_format($tfSumLen, 1)) ?></strong></td>
                    <td colspan="5"></td>
                </tr>
            <?php endif; ?>

            <?php if ($tfExcluded !== []): ?>
                <tr class="no-print">
                    <td colspan="12" class="tf-section">
                        <button type="button" class="tf-toggle" data-target="out" aria-expanded="false"><?php
                            // owner 2026-12-09 «ليه بقي؟»: the button says why (duplicate copy / not Confirmed / reader doubt) and how long
                            $tfWhy = [];
                            $tfOutM = 0.0;
                            foreach ($tfExcluded as $tfXid) {
                                $tfOutM += (float)($tfById[$tfXid]['length_m'] ?? 0);
                                $tfR = HorusReviewImporter::excludedReason($tfById[$tfXid]);
                                $tfR = str_starts_with($tfR, 'مقطع مكرر') ? 'نسخة مكررة من مقطع محسوب' : $tfR;
                                $tfWhy[$tfR] = ($tfWhy[$tfR] ?? 0) + 1;
                            }
                            $tfWhyText = implode('، ', array_map(static fn(string $k, int $v): string => $v . ' ' . $k, array_keys($tfWhy), $tfWhy));
                            ?><?= Security::e((string)count($tfExcluded)) ?> مقطع مش داخلين في الحساب (<span dir="ltr"><?= Security::e(number_format($tfOutM, 1)) ?></span> م): <?= Security::e($tfWhyText) ?> ▾</button>
                    </td>
                </tr>
                <?= $tfSegmentRows($tfExcluded, 'out') ?>
            <?php endif; ?>

            <?php if ($tfEdit): ?>
                <tr class="tf-add no-print">
                    <td colspan="12" class="tf-section"><strong>+ مقطع جديد</strong> (اكتب 0 لو مفيش كابلات)</td>
                </tr>
                <tr class="tf-add no-print">
                    <td><select class="tf-in" form="trench-add-form" name="street_layer" aria-label="طبقة الشارع"><?php foreach ($tfListLayer as $v): ?><option value="<?= Security::e($v) ?>"><?= Security::e($v) ?></option><?php endforeach; ?></select></td>
                    <td><select class="tf-in" form="trench-add-form" name="soil_type" aria-label="نوع التربة"><?php foreach ($tfListSoil as $v): ?><option value="<?= Security::e($v) ?>"><?= Security::e($v) ?></option><?php endforeach; ?></select></td>
                    <td class="num">0.65</td>
                    <td><input class="tf-in" form="trench-add-form" type="text" inputmode="decimal" dir="ltr" name="lv_cables" placeholder="منخفض" value="" required></td>
                    <td class="num">0.80</td>
                    <td><input class="tf-in" form="trench-add-form" type="text" inputmode="decimal" dir="ltr" name="mv_cables" placeholder="متوسط" value="" required></td>
                    <td><input class="tf-in" form="trench-add-form" type="text" inputmode="decimal" dir="ltr" name="length_m" placeholder="الطول" aria-label="الطول (م)" required></td>
                    <td><input class="tf-in" form="trench-add-form" type="text" inputmode="decimal" dir="ltr" name="tile_width" value="" aria-label="عرض البلاط (م)"></td>
                    <td><select class="tf-in" form="trench-add-form" name="tile_type" aria-label="نوع البلاط"><?php foreach (TrenchCalcEngine::TILE_TYPES as $v => $text): ?><option value="<?= Security::e((string)$v) ?>"><?= Security::e($text) ?></option><?php endforeach; ?></select></td>
                    <td></td>
                    <td><select class="tf-in" form="trench-add-form" name="use_paver" aria-label="استخدام الفرادة"><option value="0">—</option><option value="1">نعم</option></select></td>
                    <td><input class="tf-in" form="trench-add-form" type="text" inputmode="decimal" dir="ltr" name="protected_width" value="" aria-label="عرض الشارع المصان (م)"></td>
                </tr>
                <tr class="tf-add no-print">
                    <td colspan="12" class="tf-section"><button type="submit" form="trench-add-form" class="btn btn-secondary btn-sm">+ أضف المقطع</button></td>
                </tr>
            <?php endif; ?>

            <!-- حفريات دقيقة (Micro-trenching section — RN-061 §3) -->
            <tr class="rn061-excav-subhead">
                <td>إسفلتي رئيسي</td>
                <td colspan="2">حفريات دقيقة جهد منخفض</td>
                <td rowspan="2">الطول</td>
                <td colspan="2">بنود الحفر للحفريات الدقيقة</td>
                <td class="num">301020001</td>
                <td colspan="5" class="num">—</td>
            </tr>
            <tr class="rn061-excav-subhead">
                <td>إسفلتي رئيسي</td>
                <td colspan="2">حفريات دقيقة جهد متوسط</td>
                <td colspan="2">طول الحفرية الدقيقة (HT)</td>
                <td class="num">301020002</td>
                <td colspan="5" class="num">—</td>
            </tr>

            <!-- أبعاد مربع اللحام وأبعاد الشارع المصان (RN-061 §3 / M4: بدون بيانات ثابتة) -->
            <tr class="rn061-excav-subhead">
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
            <tr>
                <td colspan="12" class="form-hint" style="padding:0.55rem;">— لا توجد بيانات مربع لحام مسجّلة —</td>
            </tr>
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
