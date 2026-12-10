<?php
declare(strict_types=1);

use MiPro\Security;
use MiPro\TrenchCalcEngine;

/**
 * Shared RN-061 Frame 3 (نموذج أعمال الحفريات — حساب الكميات) table body.
 * Matches owner's official Excel template cell-for-cell on both screen and print:
 *   1) Depths (0.65 LV, 0.80 MV) always shown; cable counts left blank when 0.
 *   2) Merged rows sorted Excel-style: single-voltage first by cable count asc (LV before MV),
 *      then mixed (LV+MV) sorted by LV asc then MV asc.
 *   3) Tile cells follow TrenchCalcEngine::formRows(), as on the screen.
 *   4) "مدمج من N مقطع" and "فك الدمج" toggle appear on screen ONLY (never in print).
 *
 * @var array<string, mixed> $order
 * @var array<int, array<string, mixed>> $trenchRows
 * @var array<int, array<string, mixed>> $boqItems the order's BOQ — read only, for the micro-trench lengths (301020001/2)
 * @var bool $rn061PrintMode
 * @var list<array<string, mixed>> $trenchBoxes b21: the order's joint boxes (wo_trench_boxes), printed under the trench rows
 * @var array{boxes: list<array<string, mixed>>, items: array<string, array{rows:float, boxes:float, total:float}>}|null $boxBreakdown
 *      b21: TrenchCalcEngine::boxBreakdown — the box cells (depth, K × M) and «rows + boxes = total» per item
 */
$trenchRows     = $trenchRows ?? [];
$rn061PrintMode = (bool)($rn061PrintMode ?? false);

// one grouping and one rule for the screen and the print: TrenchCalcEngine::formRows() (owner 2026-12-07)
$asRow = static fn(array $g): array => [
    // M-C: a segment whose street class has no source prints «معلّق», never main / sub as if chosen
    'street_layer'    => !empty($g['class_pending']) ? TrenchCalcEngine::STREET_CLASS_PENDING_LABEL : $g['street_layer'],
    'soil_type'       => $g['soil_type'],
    'lv_cables'       => $g['lv'],
    'mv_cables'       => $g['mv'],
    'length_m'        => $g['length_m'],
    'tile_width'      => (float)($g['tile_width'] ?? 0),
    'tile_type'       => $g['tile_type'],
    // بردورات الأرصفة: a stored quantity, else «نعم» on a tile row whose curbs flag is set (migration 045)
    'curb_qty'        => $g['curb_qty'] !== '' ? $g['curb_qty'] : ($g['curbs'] === true ? 'نعم' : ''),
    'use_paver'       => $g['use_paver'] ? 1 : 0,
    'protected_width' => $g['protected_width'],
    'seg_count'       => $g['segments'],
];
$excavGroups = TrenchCalcEngine::formRows($trenchRows);
$excavMergedList = array_map($asRow, $excavGroups);
$excavRawList = [];
foreach ($trenchRows as $tr) {
    foreach (TrenchCalcEngine::formRows([$tr]) as $g) {
        $excavRawList[] = $asRow($g);
    }
}
$excavRawCount = count($excavRawList);
$excavSumLen = TrenchCalcEngine::formTotals($excavGroups)['length_m']; // review of batch 2: the engine sums
$excavRowShown = count($excavMergedList);
$excavMicro = TrenchCalcEngine::microTrenchLengths($boqItems ?? []);
$excavBoxes = $boxBreakdown['boxes'] ?? array_values($trenchBoxes ?? []);
$excavBoxItems = $boxBreakdown['items'] ?? [];
$excavN = static fn(mixed $v): string => rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
// spec §2.3 point 2 (review M3): on the screen the segments left out of the calculation stay visible in the read-only frame —
// «مش داخل في الحساب» + the reason on the row itself, their count and length in the frame footer, and «ضمّه للحساب» opening
// the edit mode at that segment. The engine decides (TrenchCalcEngine::excludedSummary), nothing is summed here; never printed.
$excavById = [];
foreach ($trenchRows as $tr) {
    if (isset($tr['id'])) {
        $excavById[(int)$tr['id']] = $tr;
    }
}
$excavOut = !$rn061PrintMode ? TrenchCalcEngine::excludedSummary($excavById) : ['ids' => [], 'length_m' => 0.0, 'reasons' => []];
$excavOutEdit = !$rn061PrintMode && !($isLocked ?? true) && \MiPro\Auth::can('orders.edit');
?>
<?php if (!$rn061PrintMode && $excavRawCount > $excavRowShown): ?>
    <div class="no-print" style="display:flex; justify-content:space-between; align-items:center; gap:0.6rem; padding:0.45rem 0.7rem; background:#F8FAFC; border:1px solid #CBD5E1; border-bottom:0; font-size:0.8rem;">
        <span class="form-hint" style="margin:0;">
            <strong id="rn061-excav-mode-label">مدمج من <?= Security::e((string)$excavRawCount) ?> مقطع</strong>
            (<?= Security::e((string)$excavRowShown) ?> صف مدمج مرتّبة حسب نموذج الإكسل)
        </span>
        <button type="button" class="btn btn-secondary btn-sm" id="rn061-excav-unmerge-btn" data-merged="1">فك الدمج</button>
    </div>
<?php endif; ?>

<div class="table-wrap">
    <table class="rn061-excav-table" id="rn061-excavation-table">
        <thead>
            <tr>
                <th colspan="2">رقم أمر العمل: <span class="num"><?= Security::e((string)($order['wo_number'] ?? '—')) ?></span><br>تاريخ التسليم: <span class="num"><?= Security::e((string)($order['delivery_date'] ?? '—')) ?></span></th>
                <th colspan="4">النوع: <span class="num"><?= Security::e((string)($order['wo_type'] ?? '—')) ?></span><br>الحي / الموقع: <?= Security::e((string)($order['location'] ?? '—')) ?></th>
                <th colspan="6">المقاول: مؤسسة السهلي للمقاولات<br>العقد: <span class="num"><?= Security::e((string)($order['contract_no'] ?? '—')) ?></span><br>الاستشاري: <?= Security::e(\MiPro\WorkOrderRepository::consultantName($order) ?: '—') ?></th>
            </tr>
            <tr>
                <th rowspan="3" style="width:10%;">طبقة الشارع</th>
                <th rowspan="3" style="width:13%;">نوع التربة</th>
                <th colspan="5">طول الحفرية وعدد الكابلات</th>
                <th colspan="2">البلاط والإعادات الأخرى</th>
                <th rowspan="3" style="width:6%;">بردورات<br>الأرصفة</th>
                <th rowspan="3" style="width:6%;">استخدام<br>الفرادة</th>
                <th rowspan="3" style="width:7%;">عرض الشارع<br>المصان</th>
            </tr>
            <tr>
                <th colspan="2">جهد منخفض</th>
                <th colspan="2">جهد متوسط</th>
                <th rowspan="2" style="width:8%;">الطول (م)</th>
                <th rowspan="2" style="width:6%;">العرض</th>
                <th rowspan="2" style="width:12%;">النوع</th>
            </tr>
            <tr>
                <th style="width:6%;">العمق</th>
                <th style="width:6%;">عدد الكابلات</th>
                <th style="width:6%;">العمق</th>
                <th style="width:6%;">عدد الكابلات</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($excavMergedList as $mr): ?>
                <?php
                $lvCnt  = (int)$mr['lv_cables'];
                $mvCnt  = (int)$mr['mv_cables'];
                $pWidth = (float)$mr['protected_width'];
                $tWidth = (float)$mr['tile_width'];
                ?>
                <tr class="rn061-excav-merged-row"<?= !$rn061PrintMode ? ' title="' . Security::e($mr['seg_count'] . ' مقطع') . '"' : '' ?>>
                    <td><?= $mr['street_layer'] !== '' ? Security::e($mr['street_layer']) : '' ?></td>
                    <td><?= $mr['soil_type'] !== '' ? Security::e($mr['soil_type']) : '' ?></td>
                    <td class="num">0.65</td>
                    <td class="num"><?= $lvCnt > 0 ? Security::e((string)$lvCnt) : '' ?></td>
                    <td class="num">0.80</td>
                    <td class="num"><?= $mvCnt > 0 ? Security::e((string)$mvCnt) : '' ?></td>
                    <td class="num"><strong><?= Security::e(number_format((float)$mr['length_m'], 1)) ?></strong></td>
                    <td class="num"><?= $tWidth > 0 ? Security::e(number_format($tWidth, 2)) : '' ?></td>
                    <td><?= $mr['tile_type'] !== '' ? Security::e($mr['tile_type']) : '' ?></td>
                    <td><?= $mr['curb_qty'] !== '' ? Security::e($mr['curb_qty']) : '' ?></td>
                    <td><?= $mr['use_paver'] === 1 ? 'نعم' : '' ?></td>
                    <td class="num"><?= $pWidth > 0 ? Security::e(number_format($pWidth, 1)) : '' ?></td>
                </tr>
            <?php endforeach; ?>

            <?php if (!$rn061PrintMode && $excavRawCount > $excavRowShown): ?>
                <?php foreach ($excavRawList as $rr): ?>
                    <?php
                    $lvCnt  = (int)$rr['lv_cables'];
                    $mvCnt  = (int)$rr['mv_cables'];
                    $pWidth = (float)$rr['protected_width'];
                    $tWidth = (float)$rr['tile_width'];
                    ?>
                    <tr class="rn061-excav-raw-row no-print" style="display:none;">
                        <td><?= $rr['street_layer'] !== '' ? Security::e($rr['street_layer']) : '' ?></td>
                        <td><?= $rr['soil_type'] !== '' ? Security::e($rr['soil_type']) : '' ?></td>
                        <td class="num">0.65</td>
                        <td class="num"><?= $lvCnt > 0 ? Security::e((string)$lvCnt) : '' ?></td>
                        <td class="num">0.80</td>
                        <td class="num"><?= $mvCnt > 0 ? Security::e((string)$mvCnt) : '' ?></td>
                        <td class="num"><strong><?= Security::e(number_format((float)$rr['length_m'], 1)) ?></strong></td>
                        <td class="num"><?= $tWidth > 0 ? Security::e(number_format($tWidth, 2)) : '' ?></td>
                        <td><?= $rr['tile_type'] !== '' ? Security::e($rr['tile_type']) : '' ?></td>
                        <td><?= $rr['curb_qty'] !== '' ? Security::e($rr['curb_qty']) : '' ?></td>
                        <td><?= $rr['use_paver'] === 1 ? 'نعم' : '' ?></td>
                        <td class="num"><?= $pWidth > 0 ? Security::e(number_format($pWidth, 1)) : '' ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>

            <?php if ($excavRowShown === 0): ?>
                <tr>
                    <td colspan="12" style="padding:1rem; color:#64748B;">لا توجد صفوف حفر مسجّلة لهذا الأمر بعد.</td>
                </tr>
            <?php else: ?>
                <tr class="rn061-excav-subhead">
                    <td colspan="6">إجمالي أطوال الحفرية</td>
                    <td class="num"><strong><?= Security::e(number_format($excavSumLen, 1)) ?></strong></td>
                    <td colspan="5"></td>
                </tr>
            <?php endif; ?>

            <?php if ($excavOut['ids'] !== []): ?>
                <tr class="rn061-excav-out-head no-print" id="rn061-excav-out">
                    <td colspan="12"><strong><span class="num"><?= Security::e((string)count($excavOut['ids'])) ?></span> مقطع مش داخلين في الحساب
                        (<span class="num" dir="ltr"><?= Security::e(number_format((float)$excavOut['length_m'], 1)) ?></span> م)</strong>:
                        <?= Security::e(implode('، ', array_map(static fn(string $k, int $v): string => $v . ' ' . $k, array_keys($excavOut['reasons']), $excavOut['reasons']))) ?></td>
                </tr>
                <?php foreach ($excavOut['ids'] as $exId): ?>
                    <?php $exR = $excavById[$exId]; ?>
                    <tr class="rn061-excav-out-row no-print" data-out-seg="<?= Security::e((string)$exId) ?>">
                        <td><?= Security::e(TrenchCalcEngine::streetLayerLabel($exR)) ?></td>
                        <td><?= Security::e((string)($exR['soil_type'] ?? '')) ?></td>
                        <td class="num">0.65</td>
                        <td class="num"><?= (int)($exR['lv_cables'] ?? 0) > 0 ? Security::e((string)(int)$exR['lv_cables']) : '' ?></td>
                        <td class="num">0.80</td>
                        <td class="num"><?= (int)($exR['mv_cables'] ?? 0) > 0 ? Security::e((string)(int)$exR['mv_cables']) : '' ?></td>
                        <td class="num"><s><?= Security::e(number_format((float)($exR['length_m'] ?? 0), 1)) ?></s></td>
                        <td colspan="5"><span class="excav-out-mark">مش داخل في الحساب</span>
                            <span class="form-hint">(<?= Security::e(\MiPro\HorusReviewImporter::excludedReason($exR)) ?>)</span>
                            <?php if ($excavOutEdit): ?>
                                <a class="action-link" href="<?= Security::e(\MiPro\Helpers::url('/orders/' . (int)($order['id'] ?? 0)) . '?tab=quantities&edit=1#seg-' . $exId) ?>">ضمّه للحساب ←</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>

            <!-- حفريات دقيقة (Micro-trenching section — RN-061 §3): both lines of the official form; the length is the
                 order's BOQ line (TrenchCalcEngine::microTrenchLengths, the same figure as the screen), «—» when none -->
            <?php $excavMicroFirst = true; ?>
            <?php foreach ($excavMicro as $exCode => $exM): ?>
                <tr class="rn061-excav-subhead">
                    <td>إسفلتي رئيسي</td>
                    <td colspan="2"><?= Security::e($exM['label']) ?></td>
                    <?php if ($excavMicroFirst): ?><td rowspan="<?= count($excavMicro) ?>">الطول</td><?php endif; ?>
                    <td colspan="2"><?= Security::e($exM['col']) ?></td>
                    <td class="num"><?= Security::e((string)$exCode) ?></td>
                    <td colspan="5" class="num"><?= $exM['len'] !== null ? Security::e(number_format((float)$exM['len'], 2)) : '—' ?></td>
                </tr>
                <?php $excavMicroFirst = false; ?>
            <?php endforeach; ?>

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
            <?php foreach ($excavBoxes as $bx): ?>
                <?php
                $bxK = (float)($bx['paved_width'] ?? 0);
                $bxM = (float)($bx['paved_length'] ?? 0);
                ?>
                <tr class="rn061-excav-box-row">
                    <td><?= Security::e((string)$bx['street_layer']) ?></td>
                    <td><?= Security::e((string)$bx['soil_type']) ?></td>
                    <td class="num"><?= Security::e((string)$bx['box_type']) ?></td>
                    <td class="num"><?= Security::e(number_format((float)($bx['depth'] ?? TrenchCalcEngine::boxDepth((string)$bx['box_type'])), 2)) ?></td>
                    <td class="num"><?= Security::e($excavN($bx['width_m'])) ?></td>
                    <td class="num"><?= Security::e($excavN($bx['length_m'])) ?></td>
                    <td colspan="2" class="num" dir="ltr"><?= Security::e($excavN($bx['width_m']) . ' × ' . $excavN($bx['length_m'])) ?></td>
                    <td colspan="2" class="num" dir="ltr"><?= $bxK > 0 || $bxM > 0 ? Security::e($excavN($bxK) . ' × ' . $excavN($bxM)) : '' ?></td>
                    <td colspan="2" class="num"><?= isset($bx['paved_total']) && (float)$bx['paved_total'] > 0 ? Security::e(number_format((float)$bx['paved_total'], 2)) : '' ?></td>
                </tr>
                <?php if (trim((string)($bx['source_ref'] ?? '')) !== ''): ?>
                    <tr class="rn061-excav-box-src"><td colspan="12" class="form-hint">المصدر: <?= Security::e((string)$bx['source_ref']) ?></td></tr>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($excavBoxes === []): ?>
                <tr>
                    <td colspan="12" class="form-hint" style="padding:0.55rem;">— لا توجد بيانات مربع لحام مسجّلة —</td>
                </tr>
            <?php endif; ?>
            <?php if ($excavBoxItems !== []): ?>
                <!-- b21: the items the boxes add to — the quantity of the order = the trench rows + the boxes (engine figures) -->
                <tr class="rn061-excav-subhead">
                    <td colspan="3">البند (من صفوف الحفر + مربع اللحام)</td>
                    <td colspan="3">من صفوف الحفر</td>
                    <td colspan="3">من مربع اللحام</td>
                    <td colspan="3">الإجمالي</td>
                </tr>
                <?php foreach ($excavBoxItems as $exCode => $exQ): ?>
                    <tr class="rn061-excav-box-item">
                        <td colspan="3" class="num"><?= Security::e((string)$exCode) ?></td>
                        <td colspan="3" class="num"><?= Security::e(number_format((float)$exQ['rows'], 2)) ?></td>
                        <td colspan="3" class="num"><?= Security::e(number_format((float)$exQ['boxes'], 2)) ?></td>
                        <td colspan="3" class="num"><strong><?= Security::e(number_format((float)$exQ['total'], 2)) ?></strong></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<?php if (!$rn061PrintMode && $excavRawCount > $excavRowShown): ?>
<script>
(function () {
    var btn = document.getElementById('rn061-excav-unmerge-btn');
    var lbl = document.getElementById('rn061-excav-mode-label');
    if (!btn) return;
    var rawCount = <?= (int)$excavRawCount ?>;
    btn.addEventListener('click', function () {
        var merged = btn.getAttribute('data-merged') === '1';
        var showRaw = merged;
        document.querySelectorAll('.rn061-excav-merged-row').forEach(function (tr) {
            tr.style.display = showRaw ? 'none' : '';
        });
        document.querySelectorAll('.rn061-excav-raw-row').forEach(function (tr) {
            tr.style.display = showRaw ? '' : 'none';
        });
        btn.setAttribute('data-merged', showRaw ? '0' : '1');
        btn.textContent = showRaw ? 'دمج الصفوف' : 'فك الدمج';
        if (lbl) {
            lbl.textContent = showRaw ? ('عرض مفكوك (' + rawCount + ' مقطع)') : ('مدمج من ' + rawCount + ' مقطع');
        }
    });
})();
</script>
<?php endif; ?>
