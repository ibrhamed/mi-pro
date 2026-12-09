<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\DocumentRepository;
use MiPro\Helpers;
use MiPro\HorusReviewImporter;
use MiPro\LifecycleRepository;
use MiPro\Security;
use MiPro\SmartSuggestionEngine;
use MiPro\TrenchCalcEngine;

/** @var array<string, mixed>|null $olapJob staged أولاب job of this order (WorkOrderRepository::findOlapJob) */
/** @var array{scenario:string, status:string, notes:string}|null $typeScenario scenario of the type in the dictionary */
$olapJob = $olapJob ?? null;
$typeScenario = $typeScenario ?? null;

// RN-056 §3: cached drawing_reader JSON (horus-asbuilt-review/1) — read by the controller (DrawingCompare::loadReaderCache),
// data-only, ZERO template math. The drawing vs BOQ comparison rows come from DrawingCompare::compare (read only).
/** @var array<string, mixed>|null $readerCacheData */
/** @var array<int, array<string, mixed>> $drawingCompareRows */
$readerCacheData = $readerCacheData ?? null;
$drawingCompareRows = $drawingCompareRows ?? [];
// HORUS port P1: DrawingCompare::readersSideBySide — the current reader's counts next to the HORUS reader's (show only)
/** @var array<int, array<string, mixed>> $horusReaderRows */
$horusReaderRows = $horusReaderRows ?? [];
// HORUS port P3: DrawingSummaryCheck::check — the drawing's summary table against its own readings (cross-check only)
/** @var array<int, array<string, mixed>> $summaryTableCheck */
$summaryTableCheck = $summaryTableCheck ?? [];
// HORUS port P4: the drawing page viewer (public/assets/js/drawing-scene.js) once the new reader is done
$drawingSceneReady = (bool)($drawingSceneReady ?? false);
// HORUS port P6a: feeder routes a person saved and the segments linked to them — proposals, never BOQ quantities
/** @var array<string, mixed>|null $networkFeeders */
$networkFeeders = is_array($networkFeeders ?? null) ? $networkFeeders : null;
// HORUS port P6b: the drawing's devices, ports and connections a person confirmed — review only, never BOQ quantities
// HORUS port P8 carry-over: the previous version's saved routes that can move onto this one — a plan; a button carries it
/** @var array<string, mixed>|null $feederCarry */
$feederCarry = is_array($feederCarry ?? null) ? $feederCarry : null;
/** @var array<string, mixed>|null $networkDevices */
$networkDevices = is_array($networkDevices ?? null) ? $networkDevices : null;
// HORUS port P8: what changed from the drawing read before (another document) to the one read last — show only
/** @var array<string, mixed>|null $drawingRevision */
$drawingRevision = is_array($drawingRevision ?? null) ? $drawingRevision : null;
// HORUS port P7: asphalt segments gathered into runs for one-click street classing (src/AsphaltRuns.php) — proposals only
/** @var array<string, mixed> $asphaltRuns */
$asphaltRuns = is_array($asphaltRuns ?? null) ? $asphaltRuns : ['segments' => 0, 'clicks' => 0, 'pages' => [], 'by_id' => []];
?>
            <!-- ========================================================= -->
            <!-- FRAME 3 (RN-061): نموذج أعمال الحفريات / حساب الكميات     -->
            <!-- ========================================================= -->
            <?php
            $frameTitle = 'نموذج أعمال الحفريات — حساب الكميات';
            $frameTypeLabel = 'نموذج أعمال الحفريات';
            require dirname(__DIR__) . '/partials/frame_header.php';
            ?>

            <!-- Order Metadata Editor (بيانات أمر العمل) — owner 2026-12-09 (one header): the form header above shows the
                 order data; this is only its edit action, closed by default (same form, fields, route) -->
            <details class="qty-fold qty-meta-edit no-print" data-fold="meta">
                <summary>✎ تعديل بيانات الأمر</summary>
                <div class="section-toolbar" style="margin-bottom:0.75rem;">
                    <div style="display:flex; gap:0.45rem; flex-wrap:wrap;">
                        <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/meta/autofill')) ?>" style="margin:0;">
                                <?= Security::csrfField() ?>
                                <button type="submit" class="btn btn-secondary btn-sm">✨ إكمال تلقائي للناقص</button>
                            </form>
                        <?php endif; ?>
                        <button type="submit" form="meta-update-form" class="btn btn-secondary btn-sm">حفظ البيانات</button>
                    </div>
                </div>
                <form id="meta-update-form" method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/meta/update')) ?>">
                <?= Security::csrfField() ?>
                <?php
                $olapHeader = ($order['header_source'] ?? 'manual') === 'olap'; // header from أولاب (OLAP): not entered by hand
                $olapSrc = ' title="المصدر: أولاب (OLAP) — موقف أوامر عمل مقاول' . ($olapJob !== null && !empty($olapJob['source_files']) ? ' · ' . Security::e((string)$olapJob['source_files']) : '') . ' — لا يُعدل يدوياً"';
                // 1.11: the delivery date is OLAP's «تاريخ التسليم للمقاول» when OLAP has it; otherwise typed (marked)
                $olapDelivery = $olapHeader && $olapJob !== null && !empty($olapJob['delivered_to_contractor_at']) && (string)($order['delivery_date'] ?? '') !== '';
                ?>
                <div class="form-grid-4">
                    <div class="form-group">
                        <label class="form-label">النوع<?= $olapHeader ? ' (من أولاب)' : '' ?></label>
                        <?php if ($olapHeader): // shown, never posted: the header is OLAP's ?>
                            <input class="input" type="text" value="<?= Security::e((string)$order['wo_type']) ?>" dir="ltr" readonly<?= $olapSrc ?>>
                        <?php else: ?>
                            <input class="input" type="text" name="wo_type" value="<?= Security::e((string)$order['wo_type']) ?>" dir="ltr">
                        <?php endif; ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label">العقد وقائمة الأسعار<?= $olapHeader ? ' (من أولاب)' : '' ?></label>
                        <?php if ($olapHeader): ?>
                            <input class="input" type="text" value="<?= Security::e((string)($order['contract_no'] ?? '')) ?>" dir="ltr" readonly<?= $olapSrc ?>>
                        <?php else: ?>
                            <input class="input" type="text" name="contract_no" list="meta-contracts" value="<?= Security::e((string)($order['contract_no'] ?? '')) ?>" dir="ltr">
                            <datalist id="meta-contracts">
                                <?php foreach ($contracts as $con): ?>
                                    <option value="<?= Security::e((string)$con['contract_no']) ?>"><?= Security::e((string)$con['contractor_name']) ?></option>
                                <?php endforeach; ?>
                            </datalist>
                        <?php endif; ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label">إدارة الكهرباء (المنطقة)</label>
                        <select class="select" name="region">
                            <?php $curReg = (string)($order['region'] ?? 'جدة'); ?>
                            <?php foreach (TrenchCalcEngine::SEC_REGIONS as $reg): ?>
                                <option value="<?= Security::e($reg) ?>" <?= $curReg === $reg ? 'selected' : '' ?>><?= Security::e($reg) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">رقم المحطة</label>
                        <input class="input" type="text" name="station_no" value="<?= Security::e((string)($order['station_no'] ?? '')) ?>" dir="ltr" placeholder="مثال: 45133">
                    </div>
                    <div class="form-group">
                        <label class="form-label">اسم المشروع <span class="form-hint">(= وصف رمز أمر العمل من أولاب لو سبتها فاضية)</span></label>
                        <input class="input" type="text" name="project_name" value="<?= Security::e(\MiPro\WorkOrderRepository::effectiveProjectName($order)) ?>" placeholder="وصف رمز أمر العمل">
                    </div>
                    <div class="form-group">
                        <label class="form-label">الاستشاري <span class="form-hint">(من «سجل الإنشاءات» — عدّله لو غلط)</span></label>
                        <input class="input" type="text" name="consultant_name" maxlength="<?= \MiPro\WorkOrderRepository::CONSULTANT_NAME_MAX ?>" value="<?= Security::e(\MiPro\WorkOrderRepository::consultantName($order)) ?>" placeholder="مثال: ابا الخيل - PDC">
                    </div>
                    <div class="form-group">
                        <label class="form-label">الحي / الموقع</label>
                        <input class="input" type="text" name="location" value="<?= Security::e((string)($order['location'] ?? '')) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">قائمة الأسعار (تلقائي من عقد الأمر)</label>
                        <?php $curYr = CatalogRepository::detectPriceYear($order); ?>
                        <?php $yrUnknown = $olapHeader && ($order['price_year'] ?? null) === null; // contract outside the known price lists ?>
                        <input class="input" type="text" value="<?= $yrUnknown ? 'غير محددة — العقد خارج قوائم الأسعار المعروفة' : 'العقد الموحد ' . Security::e((string)$curYr) . ($curYr === 2021 ? ' / العدادات' : '') ?>" readonly title="تُشتق القائمة تلقائياً من رقم العقد — غيّر رقم العقد لتغييرها">
                        <input type="hidden" name="price_year" value="<?= Security::e((string)$curYr) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">تاريخ التسليم<?= $olapDelivery ? ' (من أولاب)' : ($olapHeader ? ' (لا يوجد في أولاب — يدوي)' : '') ?></label>
                        <?php if ($olapDelivery): ?>
                            <input class="input" type="text" value="<?= Security::e((string)$order['delivery_date']) ?>" dir="ltr" readonly<?= $olapSrc ?>>
                        <?php else: ?>
                            <input class="input" type="text" inputmode="numeric" pattern="[0-9]{4}-[0-9]{2}-[0-9]{2}" placeholder="YYYY-MM-DD" maxlength="10" name="delivery_date" value="<?= Security::e((string)($order['delivery_date'] ?? '')) ?>" dir="ltr">
                        <?php endif; ?>
                    </div>
                </div>
                </form>
            </details>

            <?php require dirname(__DIR__) . '/partials/trench_frame_edit.php'; ?>

            <?php require dirname(__DIR__) . '/partials/frame_footer.php'; ?>

            <!-- Creative One-Click Smart Scenario BOQ Builder (بناء مقايسة كاملة بضغطة واحدة) -->
            <!-- 1.11 (USER_INPUT_AUDIT #8): only for an order WITHOUT attachments (with attachments the BOQ comes from them);
                 scenario preselected from the type dictionary, no guessed length / cables -->
            <?php if (!$isLocked && Auth::can('orders.edit') && $documents === []): ?>
                <div class="sub-card" style="border-right:4px solid var(--brand); background:var(--brand-soft, #e4f2ee);">
                    <div class="section-toolbar" style="margin-bottom:0.65rem;">
                        <div>
                            <h2 class="card-title" style="color:var(--brand);">⚡ المولّد السريع للمقايسة بضغطة واحدة (قوالب السيناريوهات المتكررة)</h2>
                            <span class="form-hint">اختر سيناريو أمر العمل وأدخل الطول وعدد الكابلات فقط — يبني النظام الحفريات والإعادات وتمديد الكابلات والوصلات والنهايات واختبارات VLF/PD والمختبر بسعر العقد المربوط تلقائياً.</span>
                        </div>
                    </div>
                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/scenario/apply')) ?>">
                        <?= Security::csrfField() ?>
                        <div class="form-grid-4">
                            <div class="form-group">
                                <?php $scPick = (string)($typeScenario['scenario'] ?? ''); ?>
                                <label class="form-label">سيناريو أمر العمل<?= $scPick !== '' ? ' (من قاموس الأنواع)' : '' ?></label>
                                <select class="select" name="scenario" required>
                                    <option value="">— اختر السيناريو —</option>
                                    <?php foreach (SmartSuggestionEngine::SCENARIO_PRESETS as $scKey => $scLabel): ?>
                                        <option value="<?= Security::e($scKey) ?>" <?= $scPick === $scKey ? 'selected' : '' ?>><?= Security::e($scLabel) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="form-hint"><?= $scPick !== ''
                                    ? 'المصدر: قاموس أنواع أوامر أولاب للنوع ' . Security::e((string)$order['wo_type']) . ' (' . Security::e($typeScenario['status'] === 'confirmed' ? 'معتمد' : 'مقترح — راجعه') . ')'
                                    : 'لا يوجد سيناريو للنوع ' . Security::e((string)$order['wo_type']) . ' في القاموس — اختيار يدوي' ?></span>
                            </div>
                            <div class="form-group">
                                <label class="form-label">طبقة الشارع</label>
                                <select class="select" name="street_layer">
                                    <?php foreach (TrenchCalcEngine::STREET_LAYERS as $sl): ?>
                                        <option value="<?= Security::e($sl) ?>"><?= Security::e($sl) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">طول المسار (م) / عدد الكابلات</label>
                                <div style="display:flex; gap:0.4rem;">
                                    <input class="input" type="text" inputmode="decimal" step="0.5" min="1" name="length_m" value="" placeholder="الطول (م)" dir="ltr" required>
                                    <input class="input" type="text" inputmode="decimal" min="1" max="16" name="cables" value="" placeholder="الكابلات" dir="ltr" style="max-width:85px;" required>
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="form-label">عرض الشارع المصان (إن وُجد)</label>
                                <div style="display:flex; gap:0.4rem; align-items:center;">
                                    <input class="input" type="text" inputmode="decimal" step="0.5" min="0" name="protected_width" value="" placeholder="2م" dir="ltr" style="max-width:80px;">
                                    <button type="submit" class="btn <?= $trenchRows === [] ? 'btn-primary' : 'btn-secondary' ?> btn-sm" style="flex:1;">⚡ ابنِ المقايسة فوراً</button>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            <?php endif; ?>

            <!-- ========================================================= -->
            <!-- TAB 3: حساب الكميات (Trench Excavation Rules R-04..R-11)  -->
            <!-- ========================================================= -->
            <?php
            // rows with nothing on either side say nothing: left out of the screen
            $dcShown = array_values(array_filter($drawingCompareRows, static fn(array $r): bool => $r['drawing'] !== null || $r['boq'] !== null || str_contains((string)$r['note'], 'مش واضح')));
            $dcSource = $readerCacheData['mipro'] ?? null;
            $dcHasDrawing = array_filter($documents, static fn(array $d): bool => ($d['doc_type'] ?? '') === 'sketch') !== [];
            ?>
            <?php if ($dcShown !== [] || ($dcHasDrawing && Auth::can('orders.edit'))): ?>
                <div class="sub-card" id="drawing-compare" style="margin-bottom:1rem;">
                    <div class="section-toolbar" style="margin-bottom:0.5rem;">
                        <div>
                            <h2 class="card-title">المخطط مقابل المقايسة</h2>
                            <span class="form-hint">للمراجعة بس — ما بيغيرش المقايسة.<?php if (is_array($dcSource)): ?> آخر قراءة <span class="num"><?= Security::e((string)($dcSource['read_at'] ?? '')) ?></span> من «<?= Security::e((string)($dcSource['original_name'] ?? '')) ?>».<?php endif; ?></span>
                        </div>
                        <?php if ($dcHasDrawing && Auth::can('orders.edit')): ?>
                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'] . '/drawing/read')) ?>" onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').textContent = 'بيقرا…';">
                                <?= Security::csrfField() ?>
                                <button type="submit" class="btn btn-secondary"><?= $dcShown === [] ? 'اقرا المخطط' : 'اقرا المخطط تاني' ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <?php if ($dcShown !== []): ?>
                        <div class="table-wrap">
                            <table class="table rn040-compact-table" id="drawing-compare-table">
                                <thead>
                                    <tr><th>البند</th><th>المخطط (الدليل)</th><th>المقايسة (الكود)</th><th>الحالة</th></tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($dcShown as $dcRow): ?>
                                        <?php
                                        $dcKey = (string)($dcRow['key'] ?? '');
                                        $dcStatus = (string)($dcRow['status'] ?? 'not_read');
                                        $dcNote = (string)($dcRow['note'] ?? '');
                                        if ($dcKey === 'excavation_table' && $dcNote !== '') {
                                            $dcNote = str_replace(['جدول «تمديد»', 'جدول تمديد'], 'جدول الحفر', $dcNote);
                                        }
                                        ?>
                                        <tr data-compare-key="<?= Security::e($dcKey) ?>">
                                            <td><strong><?= Security::e((string)($dcRow['label'] ?? '')) ?></strong></td>
                                            <td>
                                                <strong class="num"><?= Security::e($dcRow['drawing'] === null ? '—' : (string)$dcRow['drawing']) ?></strong>
                                                <?php if ((string)($dcRow['drawing_evidence'] ?? '') !== ''): ?>
                                                    <span class="form-hint" style="display:block;"><?= Security::e((string)$dcRow['drawing_evidence']) ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <strong class="num"><?= Security::e($dcRow['boq'] === null ? '—' : (string)$dcRow['boq']) ?></strong>
                                                <span class="form-hint num" style="display:block;"><?= Security::e((string)($dcRow['boq_code'] ?? '')) ?></span>
                                            </td>
                                            <td>
                                                <span class="badge <?= Security::e(\MiPro\DrawingCompare::statusBadge($dcStatus)) ?>"><?= Security::e(\MiPro\DrawingCompare::statusLabel($dcStatus)) ?></span>
                                                <?php if ($dcNote !== ''): ?>
                                                    <span class="form-hint" style="display:block;"><?= Security::e($dcNote) ?></span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                    <?php if ($horusReaderRows !== []): ?>
                        <details class="qty-fold" data-fold="reader-compare" style="margin-top:0.75rem;">
                            <summary>القارئ الحالي مقابل القارئ الجديد (عرض بس، مقترحات)</summary>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="reader-compare-table">
                                    <thead>
                                        <tr><th>العدّ</th><th>القارئ الحالي</th><th>القارئ الجديد</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($horusReaderRows as $hrRow): ?>
                                            <tr data-reader-key="<?= Security::e((string)($hrRow['key'] ?? '')) ?>">
                                                <td><strong><?= Security::e((string)($hrRow['label'] ?? '')) ?></strong></td>
                                                <?php foreach (['current', 'horus'] as $hrSide): ?>
                                                    <td>
                                                        <strong class="num"><?= Security::e($hrRow[$hrSide] === null ? '—' : (string)$hrRow[$hrSide]) ?></strong>
                                                        <?php if ((string)($hrRow[$hrSide . '_note'] ?? '') !== ''): ?>
                                                            <span class="form-hint" style="display:block;"><?= Security::e((string)$hrRow[$hrSide . '_note']) ?></span>
                                                        <?php endif; ?>
                                                    </td>
                                                <?php endforeach; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    <?php endif; ?>
                    <?php if ($networkFeeders !== null): ?>
                        <?php
                        $nfTot = (array)$networkFeeders['totals'];
                        $nfLinksBy = [];
                        foreach ((array)$networkFeeders['links'] as $nfL) {
                            $nfLinksBy[(int)$nfL['route_id']][(string)$nfL['observation_id']] = (int)$nfL['count'];
                        }
                        $nfRouteBy = array_column((array)$networkFeeders['routes'], null, 'id');
                        $nfCan = Auth::can('orders.edit');
                        ?>
                        <details class="qty-fold" data-fold="network-feeders" id="network-feeders" style="margin-top:0.75rem;">
                            <summary>المغذيات وربط المقاطع: <?= (int)$nfTot['linked'] ?> من <?= (int)$nfTot['feeders'] ?> مسار محفوظ مربوط، و<?= count((array)$networkFeeders['proposed']) ?> مسار مقترح لسه ما اتحفظش (مراجعة بس، مش بيدخل الكميات)</summary>
                            <p class="form-hint"><?= Security::e(\MiPro\FeederLinks::NOTE) ?> احفظ المسار المقترح من القارئ، وبعدين «اربط مقاطع» يفتح عارض المخطط: اضغط على مقاطع المسار، وبعدين «احفظ الربط».</p>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="network-feeders-table">
                                    <thead><tr><th>صفحة</th><th>المسار</th><th>المقاس</th><th>الحالة</th><th>طول المسار</th><th>طول الكابل</th><th>لوحده / مشترك</th><th></th></tr></thead>
                                    <tbody>
                                        <?php foreach ((array)$networkFeeders['feeders'] as $nf): ?>
                                            <?php $nfR = $nfRouteBy[(int)$nf['id']] ?? []; ?>
                                            <tr data-feeder="<?= (int)$nf['id'] ?>">
                                                <td class="num"><?= (int)($nfR['page'] ?? 1) ?></td>
                                                <td><strong><?= Security::e((string)$nf['name']) ?></strong></td>
                                                <td><?= Security::e((string)$nf['size'] . ' ' . (string)$nf['voltage']) ?><?= $nf['cable_count'] !== null ? ' × ' . (int)$nf['cable_count'] : '' ?></td>
                                                <td>
                                                    <?php if ($nf['status'] === 'linked'): ?>
                                                        <span class="badge badge-approved">مربوط (<?= count((array)$nf['segments']) ?> مقطع)</span>
                                                    <?php else: ?>
                                                        <span class="badge badge-review"><?= Security::e(\MiPro\FeederLinks::UNRESOLVED) ?></span>
                                                    <?php endif; ?>
                                                    <?php if ((string)($nf['reason'] ?? '') !== ''): ?><span class="form-hint"><?= Security::e((string)$nf['reason']) ?></span><?php endif; ?>
                                                    <?php if (!empty($nfR['older_reading'])): ?><span class="form-hint">اتحفظ من قراءة أقدم للمخطط، وأطرافه بتتقري دلوقتي بشكل تاني</span><?php endif; ?>
                                                    <?php if (!empty($nfR['carried_from'])): ?><span class="form-hint">منقول من النسخة السابقة للمخطط</span><?php endif; ?>
                                                </td>
                                                <td class="num"><?= Security::e((string)($nf['length'] ?? '—')) ?></td>
                                                <td class="num"><?= Security::e((string)($nf['cable_length'] ?? '—')) ?></td>
                                                <td class="num"><?= Security::e((string)($nf['alone_length'] ?? '—') . ' / ' . (string)($nf['shared_length'] ?? '—')) ?></td>
                                                <td>
                                                    <?php if ($nfCan): ?>
                                                        <button type="button" class="btn btn-secondary btn-sm" data-link-route="<?= (int)$nf['id'] ?>" data-link-version="<?= (int)($nfR['version'] ?? 0) ?>"
                                                            data-link-page="<?= (int)($nfR['page'] ?? 1) ?>" data-link-name="<?= Security::e((string)$nf['name']) ?>"
                                                            data-link-url="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'] . '/network/routes/' . (int)$nf['id'] . '/links')) ?>"
                                                            data-link-current="<?= Security::e((string)json_encode((object)($nfLinksBy[(int)$nf['id']] ?? []))) ?>">اربط مقاطع</button>
                                                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'] . '/network/routes/' . (int)$nf['id'] . '/archive')) ?>" style="display:inline;margin:0;"
                                                            onsubmit="return confirm('تشيل المسار ده وربطه؟ (بيتأرشف، ومش بيتمسح)');">
                                                            <?= Security::csrfField() ?>
                                                            <input type="hidden" name="version" value="<?= (int)($nfR['version'] ?? 0) ?>">
                                                            <button type="submit" class="btn btn-secondary btn-sm">شيل</button>
                                                        </form>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <?php foreach ((array)$networkFeeders['proposed'] as $nfP): ?>
                                            <tr data-proposed-run="<?= Security::e((string)($nfP['id'] ?? '')) ?>">
                                                <td class="num"><?= (int)($nfP['page'] ?? 1) ?></td>
                                                <td><?= Security::e(trim((string)($nfP['from'] ?? '')) . ' ← ' . trim((string)($nfP['to'] ?? ''))) ?> <span class="form-hint">(مقترح من القارئ، <?= count((array)($nfP['labels'] ?? [])) ?> وسم)</span></td>
                                                <td><?= Security::e((string)($nfP['size'] ?? '') . ' ' . (string)($nfP['voltage'] ?? '')) ?></td>
                                                <td><span class="badge">مقترح</span></td>
                                                <td colspan="3" class="form-hint">ما اتحفظش</td>
                                                <td>
                                                    <?php if ($nfCan): ?>
                                                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'] . '/network/routes')) ?>" style="display:flex;gap:.25rem;margin:0;">
                                                            <?= Security::csrfField() ?>
                                                            <input type="hidden" name="route_key" value="<?= Security::e((string)($nfP['route_key'] ?? '')) ?>">
                                                            <input type="text" inputmode="numeric" pattern="[0-9]{1,3}" maxlength="3" dir="ltr" name="cable_count" required placeholder="عدد" title="عدد كابلات المسار (من 1 لـ 100)" style="width:4.5rem;" class="form-control">
                                                            <button type="submit" class="btn btn-secondary btn-sm">احفظ كمسار</button>
                                                        </form>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <p class="form-hint">كابل المغذيات المربوطة: <?= Security::e((string)$nfTot['feeder_cable_m']) ?> م · الحفرية تحت المقاطع المربوطة (مرة واحدة): <?= Security::e((string)$nfTot['trench_m']) ?> م · مقاطع من غير مغذي: <?= (int)$nfTot['unlinked_segments'] ?> (<?= Security::e((string)$nfTot['unlinked_length_m']) ?> م، «<?= Security::e(\MiPro\FeederLinks::UNRESOLVED) ?>»).</p>
                        </details>
                    <?php endif; ?>
                    <?php if ($feederCarry !== null): ?>
                        <?php $fcStates = ['carry' => 'هيتنقل', 'exists' => 'موجود على النسخة الحالية', 'none' => 'مفيش مقطع مطابق', 'blocked' => 'ما ينفعش يتنقل (شوف السؤال)']; ?>
                        <details class="qty-fold" data-fold="network-carry" id="network-carry" style="margin-top:0.75rem;">
                            <summary>نقل المسارات من النسخة السابقة للمخطط: <?= count(array_filter((array)$feederCarry['feeders'], static fn(array $f): bool => $f['state'] === 'carry')) ?> مسار ممكن يتنقل، و<?= count((array)$feederCarry['questions']) ?> مقطع سؤال للمراجع (مش بيدخل الكميات)</summary>
                            <p class="form-hint"><?= Security::e((string)$feederCarry['note']) ?></p>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="network-carry-table">
                                    <thead><tr><th>صفحة</th><th>المسار في النسخة السابقة</th><th>الحالة</th><th>مقاطع مطابقة</th><th>أسئلة</th></tr></thead>
                                    <tbody>
                                        <?php foreach ((array)$feederCarry['feeders'] as $fc): ?>
                                            <tr data-carry-feeder="<?= (int)$fc['id'] ?>" data-carry-state="<?= Security::e((string)$fc['state']) ?>">
                                                <td class="num"><?= (int)$fc['page'] ?></td>
                                                <td><?= Security::e((string)$fc['name']) ?></td>
                                                <td><?= Security::e($fcStates[$fc['state']] ?? (string)$fc['state']) ?></td>
                                                <td dir="ltr"><?= Security::e(implode('، ', array_map(static fn(array $c): string => (string)$c['text'], (array)$fc['carried']))) ?: '—' ?></td>
                                                <td class="num"><?= (int)$fc['questions'] ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php if ((array)$feederCarry['questions'] !== []): ?>
                                <ul class="form-hint" id="network-carry-questions">
                                    <?php foreach ((array)$feederCarry['questions'] as $fq): ?>
                                        <li><strong><?= Security::e((string)$fq['feeder']) ?>:</strong> <span dir="ltr"><?= Security::e((string)$fq['text']) ?></span> — <?= Security::e((string)$fq['reason']) ?>. <?= Security::e((string)$fq['question']) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <?php if (Auth::can('orders.edit') && array_filter((array)$feederCarry['feeders'], static fn(array $f): bool => $f['state'] === 'carry') !== []): ?>
                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'] . '/network/carry-over')) ?>" style="margin:.25rem 0;"
                                    onsubmit="return confirm('تنقل المسارات دي على المقاطع المطابقة في النسخة الحالية؟ (الباقي يفضل سؤال)');">
                                    <?= Security::csrfField() ?>
                                    <input type="hidden" name="fingerprint" value="<?= Security::e((string)$feederCarry['fingerprint']) ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm">انقل المسارات المطابقة</button>
                                </form>
                            <?php endif; ?>
                        </details>
                    <?php endif; ?>
                    <?php if ($networkDevices !== null && $networkFeeders !== null): ?>
                        <?php
                        $ndKinds = \MiPro\EquipmentTopology::KINDS;
                        $ndTypes = \MiPro\EquipmentTopology::PORT_TYPES;
                        $ndCan = Auth::can('orders.edit');
                        $ndConnBy = [];
                        foreach ((array)$networkDevices['connections'] as $ndC) {
                            $ndConnBy[(int)$ndC['route_id']] = $ndC;
                        }
                        $ndFree = [];   // ports that carry no cable yet, for the connect form
                        foreach ((array)$networkDevices['devices'] as $ndD) {
                            foreach ((array)$ndD['ports'] as $ndP) {
                                if ($ndP['route_id'] === null) {
                                    $ndFree[] = ['id' => (int)$ndP['id'], 'label' => $ndD['name'] . ' / ' . $ndP['code'] . ' (' . ($ndTypes[$ndP['type']] ?? $ndP['type']) . ')'];
                                }
                            }
                        }
                        $ndUrl = static fn(string $p): string => Helpers::url('/orders/' . (int)$order['id'] . '/network/' . $p);
                        $ndPortRows = static function (array $ports) use ($ndTypes): string {
                            $rows = array_merge($ports, array_fill(0, max(2, 4 - count($ports)), ['code' => '', 'type' => '']));
                            $h = '';
                            foreach ($rows as $p) {
                                $h .= '<span style="display:inline-flex;gap:.2rem;margin:.1rem .3rem .1rem 0;"><input type="text" name="port_code[]" maxlength="32" dir="ltr" placeholder="منفذ" class="form-control" style="width:5rem;" value="' . Security::e((string)$p['code']) . '">'
                                    . '<select name="port_type[]" class="form-control" style="width:auto;"><option value="">—</option>';
                                foreach ($ndTypes as $tk => $tl) {
                                    $h .= '<option value="' . Security::e($tk) . '"' . ((string)$p['type'] === $tk ? ' selected' : '') . '>' . Security::e($tl) . '</option>';
                                }
                                $h .= '</select></span>';
                            }
                            return $h;
                        };
                        ?>
                        <details class="qty-fold" data-fold="network-devices" id="network-devices" style="margin-top:0.75rem;">
                            <summary>المعدات والمنافذ: <?= count((array)$networkDevices['devices']) ?> معدة مؤكدة، و<?= count((array)$networkDevices['connections']) ?> من <?= count((array)$networkFeeders['routes']) ?> مسار موصّل بمنافذ، و<?= count((array)$networkDevices['findings']) ?> ملاحظة (مراجعة بس، مش بيدخل الكميات)</summary>
                            <p class="form-hint"><?= Security::e((string)$networkDevices['note']) ?></p>
                            <?php if ((array)$networkDevices['proposals'] !== []): ?>
                                <h4 style="margin:.5rem 0 .25rem;">أطراف مسارات موجودة في قراءة المخطط ولسه ما اتسجلتش معدات</h4>
                                <div class="table-wrap">
                                    <table class="table rn040-compact-table" id="network-device-proposals">
                                        <thead><tr><th>الاسم</th><th>النوع المقترح</th><th>مسارات</th><th></th></tr></thead>
                                        <tbody>
                                            <?php foreach ((array)$networkDevices['proposals'] as $ndPr): ?>
                                                <tr data-device-proposal="<?= Security::e((string)$ndPr['name']) ?>">
                                                    <td dir="ltr"><?= Security::e((string)$ndPr['name']) ?></td>
                                                    <td><?= Security::e($ndKinds[$ndPr['suggested_kind']] ?? (string)$ndPr['suggested_kind']) ?> <span class="badge">مقترح</span></td>
                                                    <td class="num"><?= (int)$ndPr['route_count'] ?></td>
                                                    <td>
                                                        <?php if ($ndCan): ?>
                                                            <form method="post" action="<?= Security::e($ndUrl('devices')) ?>" style="margin:0;">
                                                                <?= Security::csrfField() ?>
                                                                <input type="hidden" name="name" value="<?= Security::e((string)$ndPr['name']) ?>">
                                                                <select name="kind" class="form-control" style="width:auto;display:inline-block;">
                                                                    <?php foreach ($ndKinds as $kk => $kl): ?><option value="<?= Security::e($kk) ?>"<?= $kk === $ndPr['suggested_kind'] ? ' selected' : '' ?>><?= Security::e($kl) ?></option><?php endforeach; ?>
                                                                </select>
                                                                <?= $ndPortRows([]) ?>
                                                                <button type="submit" class="btn btn-secondary btn-sm">أكّد كمعدة</button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                            <h4 style="margin:.5rem 0 .25rem;">المعدات المؤكدة</h4>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="network-devices-table">
                                    <thead><tr><th>المعدة</th><th>النوع</th><th>الأساس</th><th>المنافذ</th><th></th></tr></thead>
                                    <tbody>
                                        <?php foreach ((array)$networkDevices['devices'] as $ndD): ?>
                                            <tr data-device="<?= (int)$ndD['id'] ?>">
                                                <td dir="ltr"><strong><?= Security::e((string)$ndD['name']) ?></strong></td>
                                                <td><?= Security::e((string)$ndD['kind_label']) ?></td>
                                                <td><?= $ndD['basis'] === 'reading_confirmed' ? 'موجودة في قراءة المخطط' : 'مدخلة من المستخدم' ?></td>
                                                <td>
                                                    <?php foreach ((array)$ndD['ports'] as $ndP): ?>
                                                        <span class="badge<?= $ndP['route_id'] !== null ? ' badge-approved' : '' ?>" dir="ltr"><?= Security::e((string)$ndP['code']) ?> · <?= Security::e($ndTypes[$ndP['type']] ?? (string)$ndP['type']) ?><?= $ndP['route_id'] !== null ? ' · عليه كابل' : '' ?></span>
                                                    <?php endforeach; ?>
                                                </td>
                                                <td>
                                                    <?php if ($ndCan): ?>
                                                        <details><summary class="btn btn-secondary btn-sm">عدّل</summary>
                                                            <form method="post" action="<?= Security::e($ndUrl('devices')) ?>" style="margin:.25rem 0;">
                                                                <?= Security::csrfField() ?>
                                                                <input type="hidden" name="id" value="<?= (int)$ndD['id'] ?>">
                                                                <input type="hidden" name="version" value="<?= (int)$ndD['version'] ?>">
                                                                <input type="text" name="name" maxlength="191" dir="ltr" class="form-control" style="width:9rem;display:inline-block;" value="<?= Security::e((string)$ndD['name']) ?>">
                                                                <select name="kind" class="form-control" style="width:auto;display:inline-block;">
                                                                    <?php foreach ($ndKinds as $kk => $kl): ?><option value="<?= Security::e($kk) ?>"<?= $kk === $ndD['kind'] ? ' selected' : '' ?>><?= Security::e($kl) ?></option><?php endforeach; ?>
                                                                </select>
                                                                <?= $ndPortRows((array)$ndD['ports']) ?>
                                                                <button type="submit" class="btn btn-secondary btn-sm">احفظ</button>
                                                            </form>
                                                        </details>
                                                        <form method="post" action="<?= Security::e($ndUrl('devices/' . (int)$ndD['id'] . '/archive')) ?>" style="display:inline;margin:0;" onsubmit="return confirm('تشيل المعدة دي ومنافذها؟ (بتتأرشف، ومش بتتمسح)');">
                                                            <?= Security::csrfField() ?>
                                                            <input type="hidden" name="version" value="<?= (int)$ndD['version'] ?>">
                                                            <button type="submit" class="btn btn-secondary btn-sm">شيل</button>
                                                        </form>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php if ($ndCan): ?>
                                <details style="margin:.25rem 0;"><summary class="btn btn-secondary btn-sm">معدة جديدة مش من المقترحات</summary>
                                    <form method="post" action="<?= Security::e($ndUrl('devices')) ?>" style="margin:.25rem 0;">
                                        <?= Security::csrfField() ?>
                                        <input type="text" name="name" maxlength="191" dir="ltr" required placeholder="اسم المعدة" class="form-control" style="width:9rem;display:inline-block;">
                                        <select name="kind" class="form-control" style="width:auto;display:inline-block;">
                                            <?php foreach ($ndKinds as $kk => $kl): ?><option value="<?= Security::e($kk) ?>"><?= Security::e($kl) ?></option><?php endforeach; ?>
                                        </select>
                                        <?= $ndPortRows([]) ?>
                                        <button type="submit" class="btn btn-secondary btn-sm">سجّل</button>
                                    </form>
                                </details>
                            <?php endif; ?>
                            <h4 style="margin:.5rem 0 .25rem;">توصيل المسارات بالمنافذ</h4>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="network-connections-table">
                                    <thead><tr><th>المسار</th><th>المقاس</th><th>من</th><th>إلى</th><th></th></tr></thead>
                                    <tbody>
                                        <?php foreach ((array)$networkFeeders['routes'] as $ndR): ?>
                                            <?php $ndC = $ndConnBy[(int)$ndR['id']] ?? null; ?>
                                            <tr data-connection-route="<?= (int)$ndR['id'] ?>">
                                                <td><?= Security::e(\MiPro\FeederLinks::name($ndR)) ?></td>
                                                <td dir="ltr"><?= Security::e((string)$ndR['size'] . ' ' . (string)$ndR['voltage']) ?></td>
                                                <?php if ($ndC !== null): ?>
                                                    <td dir="ltr"><?= Security::e($ndC['from']['device'] . ' / ' . $ndC['from']['port']) ?></td>
                                                    <td dir="ltr"><?= Security::e($ndC['to']['device'] . ' / ' . $ndC['to']['port']) ?></td>
                                                    <td>
                                                        <?php if ($ndCan): ?>
                                                            <form method="post" action="<?= Security::e($ndUrl('connections/' . (int)$ndC['id'] . '/archive')) ?>" style="margin:0;">
                                                                <?= Security::csrfField() ?>
                                                                <button type="submit" class="btn btn-secondary btn-sm">افصل</button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </td>
                                                <?php elseif ($ndCan && count($ndFree) >= 2): ?>
                                                    <td colspan="3">
                                                        <form method="post" action="<?= Security::e($ndUrl('connections')) ?>" style="margin:0;display:flex;gap:.25rem;flex-wrap:wrap;">
                                                            <?= Security::csrfField() ?>
                                                            <input type="hidden" name="route_id" value="<?= (int)$ndR['id'] ?>">
                                                            <?php foreach (['from_port' => 'من', 'to_port' => 'إلى'] as $ndF => $ndL): ?>
                                                                <select name="<?= $ndF ?>" required class="form-control" style="width:auto;" title="<?= $ndL ?>">
                                                                    <option value=""><?= $ndL ?>…</option>
                                                                    <?php foreach ($ndFree as $ndO): ?><option value="<?= (int)$ndO['id'] ?>"><?= Security::e($ndO['label']) ?></option><?php endforeach; ?>
                                                                </select>
                                                            <?php endforeach; ?>
                                                            <button type="submit" class="btn btn-secondary btn-sm">وصّل</button>
                                                        </form>
                                                    </td>
                                                <?php else: ?>
                                                    <td colspan="3" class="form-hint">مش موصّل<?= count($ndFree) < 2 ? ' (سجّل المعدات ومنافذها الأول)' : '' ?></td>
                                                <?php endif; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php if ((array)$networkDevices['findings'] !== []): ?>
                                <ul class="form-hint" id="network-device-findings">
                                    <?php foreach ((array)$networkDevices['findings'] as $ndFi): ?>
                                        <li data-finding="<?= Security::e((string)$ndFi['kind']) ?>"><strong><?= Security::e((string)$ndFi['title']) ?>:</strong> <?= Security::e((string)$ndFi['detail']) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <?php if ((array)$networkDevices['terminations']['summary'] !== []): ?>
                                <p class="form-hint" id="network-terminations">النهايات المؤكدة من التوصيلات (للمقارنة بس، ومش بتتكتب في المقايسة):
                                    <?php foreach ((array)$networkDevices['terminations']['summary'] as $ndT): ?>
                                        <span class="badge" dir="ltr"><?= Security::e(($ndKinds[$ndT['kind']] ?? (string)$ndT['kind']) . ' ' . (string)$ndT['voltage'] . ' ' . (string)$ndT['size'] . ' × ' . (int)$ndT['count']) ?></span>
                                    <?php endforeach; ?>
                                </p>
                            <?php endif; ?>
                        </details>
                    <?php endif; ?>
                    <?php if ($drawingRevision !== null): ?>
                        <?php
                        $drKind = static fn(string $k): string => ['segment' => 'مقطع', 'pipe' => 'ماسورة', 'joint' => 'وصلة', 'termination' => 'نهاية', 'milling_zone' => 'منطقة كشط', 'milling_width' => 'عرض كشط', 'hdd_mark' => 'حفر أفقي'][$k] ?? $k;
                        ?>
                        <details class="qty-fold" data-fold="drawing-revision" style="margin-top:0.75rem;">
                            <summary>المخطط اللي اتقرا قبل كده («<?= Security::e((string)($drawingRevision['name'] ?? '')) ?>»، مستند #<?= (int)$drawingRevision['document_id'] ?>) مقابل الحالي: <?= (int)$drawingRevision['unchanged'] ?> زي ما هي، <?= count((array)$drawingRevision['changed']) ?> اتغيرت، <?= count((array)$drawingRevision['moved']) ?> اتنقلت، <?= count((array)$drawingRevision['added']) ?> جديدة، <?= count((array)$drawingRevision['removed']) ?> اتشالت (مراجعة بس)</summary>
                            <p class="form-hint">
                                المخططين اتطابقوا على العلامات المكتوبة مرة واحدة في الاتنين (تكبير ودوران وإزاحة) في صفحة <?= Security::e(implode('، ', array_map('strval', (array)($drawingRevision['fitted_pages'] ?? [])))) ?>،
                                فالقراءة اللي في نفس المكان بنص تاني تبقى «اتغيرت». وأي صفحة تانية بتتقارن بمكانها زي ما هو.
                                اتقرا <?= Security::e((string)($drawingRevision['read_at'] ?? '')) ?>، واترفع <?= Security::e((string)($drawingRevision['uploaded_at'] ?? '')) ?>. ومفيش حاجة بتتنقل من مخطط للتاني لوحدها: المسارات المحفوظة بتتنقل بزرار من «نقل المسارات من النسخة السابقة» بس.
                            </p>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="drawing-revision">
                                    <thead><tr><th>صفحة</th><th>النوع</th><th>التغيير</th><th>قبل</th><th>بعد</th></tr></thead>
                                    <tbody>
                                        <?php foreach ((array)$drawingRevision['changed'] as $drRow): ?>
                                            <tr data-revision="changed">
                                                <td class="num"><?= (int)$drRow['page'] ?></td><td><?= Security::e($drKind((string)$drRow['kind'])) ?></td>
                                                <td><span class="badge badge-review"><?= !empty($drRow['length_changed']) ? 'الطول اتغير' : 'النص اتغير' ?></span></td>
                                                <td><?= Security::e((string)$drRow['from']) ?></td><td><?= Security::e((string)$drRow['to']) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <?php foreach (['added' => 'جديدة', 'removed' => 'اتشالت'] as $drSide => $drLabel): ?>
                                            <?php foreach ((array)$drawingRevision[$drSide] as $drRow): ?>
                                                <tr data-revision="<?= $drSide ?>">
                                                    <td class="num"><?= (int)$drRow['page'] ?></td><td><?= Security::e($drKind((string)$drRow['kind'])) ?></td>
                                                    <td><span class="badge badge-review"><?= $drLabel ?></span></td>
                                                    <td><?= $drSide === 'removed' ? Security::e((string)$drRow['text']) : '—' ?></td>
                                                    <td><?= $drSide === 'added' ? Security::e((string)$drRow['text']) : '—' ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endforeach; ?>
                                        <?php foreach ((array)$drawingRevision['moved'] as $drRow): ?>
                                            <tr data-revision="moved">
                                                <td class="num"><?= (int)$drRow['page'] ?></td><td><?= Security::e($drKind((string)$drRow['kind'])) ?></td>
                                                <td><span class="badge">اتنقلت <?= Security::e((string)$drRow['distance']) ?> نقطة</span></td>
                                                <td colspan="2"><?= Security::e((string)$drRow['text']) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    <?php endif; ?>
                    <?php if ((int)($asphaltRuns['segments'] ?? 0) > 0): ?>
                        <?php
                        $arState = ['invalid' => 'أقل من عرض الحفرية', 'not_applicable' => 'حفر أفقي، مفيش كشط', 'missing_trench' => 'عدد الكابلات مش محسوم', 'no_milling' => 'مفيش كشط'];
                        $arOne = static function (array $d) use ($arState): string {
                            return ($d['total'] ?? null) !== null ? $d['total'] . ' م' : ($arState[(string)($d['status'] ?? '')] ?? '—');
                        };
                        $arMill = static function (?array $m) use ($arOne): string {
                            if ($m === null || isset($m['error'])) {
                                return 'عرض الكشط مش مقروء';
                            }
                            if (($m['written_width'] ?? null) === null) {
                                return (int)($m['candidates'] ?? 0) > 1 ? 'عرض الكشط ملتبس (أكتر من منطقة كشط)' : 'عرض الكشط مش مقروء';
                            }
                            return 'مكتوب ' . $m['written_width'] . ' م: لو إضافي = ' . $arOne((array)($m['as_extra'] ?? [])) . '، ولو كامل = ' . $arOne((array)($m['as_total'] ?? []));
                        };
                        $arRow = static function (string $id) use ($asphaltRuns, $arMill): string {
                            $s = $asphaltRuns['by_id'][$id] ?? null;
                            return $s === null ? $id : ($s['text'] . ' (' . $arMill($s['milling']) . ')');
                        };
                        ?>
                        <details class="qty-fold" data-fold="asphalt-runs" style="margin-top:0.75rem;">
                            <summary>دفعات الأسفلت: <?= (int)$asphaltRuns['segments'] ?> مقطع أسفلت في <?= (int)$asphaltRuns['clicks'] ?> تصنيف بدل <?= (int)$asphaltRuns['segments'] ?> (مقترح، مش بيدخل الكميات)</summary>
                            <p class="form-hint">المقاطع اللي على نفس امتداد الكابل (من غير انحناء أكتر من 10° ولا تفريعة) بتتجمّع في دفعة واحدة، فنوع الشارع (رئيسي/فرعي، مصان، ممشى) ممكن يتراجع مرة واحدة للدفعة. والمقطع اللي بعيد أو قريب من امتدادين بيفضل لوحده. وعرض الكشط ما بيتحددش إضافي ولا كامل من غير مراجعة، وعرض الحفرية في «لو إضافي» محسوب من عدد الكابلات المقترح من القارئ (مش متأكد).</p>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="asphalt-runs">
                                    <thead><tr><th>صفحة</th><th>الدفعة</th><th>المقاطع</th></tr></thead>
                                    <tbody>
                                        <?php foreach ((array)$asphaltRuns['pages'] as $arPage): ?>
                                            <?php foreach ((array)($arPage['runs'] ?? []) as $arI => $arIds): ?>
                                                <tr data-asphalt-run="<?= (int)$arPage['page'] . ':' . (int)$arI ?>">
                                                    <td class="num"><?= (int)$arPage['page'] ?></td>
                                                    <td><span class="badge badge-approved">دفعة <?= (int)$arI + 1 ?></span> <?= count($arIds) ?> مقطع</td>
                                                    <td><?= Security::e(implode(' · ', array_map($arRow, array_map('strval', $arIds)))) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            <?php if (($arPage['alone'] ?? []) !== []): ?>
                                                <tr data-asphalt-run="<?= (int)$arPage['page'] ?>:alone">
                                                    <td class="num"><?= (int)$arPage['page'] ?></td>
                                                    <td><span class="badge badge-review">لوحده</span> <?= count($arPage['alone']) ?> مقطع</td>
                                                    <td><?= Security::e(implode(' · ', array_map($arRow, array_map('strval', $arPage['alone'])))) ?></td>
                                                </tr>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    <?php endif; ?>
                    <?php if ($summaryTableCheck !== []): ?>
                        <details class="qty-fold" data-fold="summary-table-check" style="margin-top:0.75rem;">
                            <summary>جدول المخطط مقابل عدّ المخطط (مراجعة بس، مش بيدخل الكميات)</summary>
                            <p class="form-hint"><?= Security::e(\MiPro\DrawingSummaryCheck::NOTE) ?> الحفرية الترابية من أطوال مقاطع NG برا البرواز، والوصلات من وسوم «SP» برا البرواز (واحدة لكل مكان).</p>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="summary-table-check">
                                    <thead>
                                        <tr><th>صفحة</th><th>البند</th><th>جدول المخطط</th><th>عدّ المخطط</th><th>الفرق</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($summaryTableCheck as $stPage): ?>
                                            <?php foreach ((array)($stPage['compared'] ?? []) as $stRow): ?>
                                                <?php $stDiff = $stRow['difference'] ?? null; ?>
                                                <tr data-summary-key="<?= Security::e((string)($stRow['kind'] ?? '') . ':' . (string)($stRow['size'] ?? '')) ?>">
                                                    <td class="num"><?= (int)($stPage['page'] ?? 0) ?></td>
                                                    <td><strong><?= Security::e((string)($stRow['label'] ?? '')) ?></strong> <span class="form-hint"><?= Security::e((string)($stRow['unit'] ?? '')) ?></span></td>
                                                    <td class="num"><?= Security::e(($stRow['table_value'] ?? null) === null ? '—' : (string)$stRow['table_value']) ?></td>
                                                    <td class="num"><?= Security::e(($stRow['drawing_value'] ?? null) === null ? '—' : (string)$stRow['drawing_value']) ?></td>
                                                    <td>
                                                        <?php if ($stDiff === null): ?>
                                                            <span class="form-hint"><?= Security::e((string)($stRow['coverage'] ?? '')) ?></span>
                                                        <?php elseif (abs((float)$stDiff) <= 0.005): ?>
                                                            <span class="badge badge-approved">مطابق</span>
                                                        <?php else: ?>
                                                            <span class="badge badge-review">فرق <?= Security::e((string)$stDiff) ?></span>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php
            // Extract clickable As-Built drawing symbol pills from OCR JSON results
            $drawingPills = [];
            foreach ($ocrResults as $ocrRow) {
                $extItems = json_decode((string)($ocrRow['extracted_items_json'] ?? '[]'), true) ?: [];
                foreach ($extItems as $ei) {
                    $ctx = trim((string)($ei['context'] ?? ''));
                    $eCode = strtoupper(trim((string)($ei['item_code'] ?? '')));
                    $eQty = (float)($ei['qty'] ?? 0);
                    if ($eQty <= 0) {
                        continue;
                    }
                    if ($eCode === '' && str_starts_with($ctx, 'SP:')) {
                        $eCode = '305020102';
                    } elseif ($eCode === '' && (str_contains($ctx, '9X5P') || str_contains($ctx, '9X6P'))) {
                        $eCode = '302010002';
                    }
                    if ($eCode !== '') {
                        $drawingPills[] = [
                            'code'  => $eCode,
                            'qty'   => $eQty,
                            'label' => $ctx !== '' ? $ctx : $eCode,
                            'doc'   => (string)($ocrRow['original_name'] ?? 'الكروكي'),
                        ];
                    }
                }
            }
            $drawingPills = array_slice($drawingPills, 0, 12);
            $qtyPillsShown = $previewDocUrl !== '' || $ocrResults !== [];
            ?>
            <!-- owner 2026-12-09: the drawing reader's map and the as-built sketch with its symbols are one fold, closed by default -->
            <?php if ($readerCacheData !== null || $qtyPillsShown): ?>
            <details class="sub-card qty-fold" data-fold="reader">
            <summary>قارئ المخطط والكروكي</summary>
            <?php if ($readerCacheData !== null): ?>
                <?php
                $rcSum   = $readerCacheData['network_summary'] ?? [];
                $rcNodes = $rcSum['nodes'] ?? [];
                $rcLv    = $rcSum['lv_ends_by_size'] ?? [];
                $rcEnts  = $readerCacheData['entities'] ?? [];
                ?>
                <?php if ($drawingSceneReady): ?>
                    <h3 class="qty-sub-title">صفحة المخطط نفسها (القارئ الجديد)</h3>
                    <div class="sub-card" id="drawing-scene-card" style="margin-bottom:1rem;">
                        <p class="form-hint" style="margin-top:0;">الرسم الأصلي، وفوقه خطوط الكابلات اللي القارئ لقاها، ومربع على كل وسم قراه (مقطع، ماسورة، وصلة، معدة). عرض بس، والمربعات مقترحات للمراجعة ومش كميات.</p>
                        <div data-drawing-scene data-csrf="<?= Security::e(Security::csrfToken()) ?>" data-base="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'] . '/drawing/page/')) ?>" data-page="1"></div>
                        <script src="<?= Security::e(Helpers::asset('js/drawing-scene.js')) ?>" defer></script>
                    </div>
                <?php endif; ?>
                <h3 class="qty-sub-title">خريطة مقاطع المخطط (قراءة قارئ المخطط)</h3>
                <div class="sub-card" id="rn056-takeoff-viewer" style="border-right:4px solid var(--sem-teal); margin-bottom:1rem;">
                    <div class="section-toolbar" style="margin-bottom:0.65rem;">
                        <div>
                            <h2 class="card-title" style="color:var(--navy);">عارض مخطط الأزبلت التفاعلي <span class="badge badge-approved num"><?= Security::e((string)($rcSum['total_segments'] ?? 0)) ?> نقطة</span></h2>
                            <span class="form-hint">المصدر: قارئ المخطط · اضغط على أي نقطة لعرض القراءة والدليل</span>
                        </div>
                        <div style="display:flex; gap:0.45rem; flex-wrap:wrap; align-items:center; font-size:0.78rem;">
                            <span class="badge badge-neutral num">الإجمالي: <strong><?= Security::e((string)($rcSum['total_length_m'] ?? '—')) ?> م</strong></span>
                            <span class="badge badge-ready num">محطات: <strong><?= Security::e((string)($rcNodes['substations_count'] ?? '—')) ?></strong></span>
                            <span class="badge badge-approved num">كبائن: <strong><?= Security::e((string)($rcNodes['cabinets_count'] ?? '—')) ?></strong></span>
                            <span class="badge badge-review num">مشكوك (B): <strong><?= Security::e((string)($rcSum['doubt_segments'] ?? '—')) ?></strong></span>
                            <span class="badge badge-neutral num">70: <strong><?= Security::e((string)($rcLv['4x70']['terminations_rn038'] ?? '—')) ?></strong> · 185: <strong><?= Security::e((string)($rcLv['4x185']['terminations_rn038'] ?? '—')) ?></strong> · 300: <strong><?= Security::e((string)($rcLv['4x300']['terminations_rn038'] ?? '—')) ?></strong> · SP: <strong><?= Security::e((string)($rcNodes['joints_500'] ?? '—')) ?></strong></span>
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns:minmax(0,2fr) minmax(260px,1fr); gap:0.85rem; align-items:start;">
                        <div style="background:#0B1F3A; border-radius:14px; padding:0.6rem; position:relative; overflow:hidden;">
                            <svg id="rn056-map-svg" viewBox="0 0 1000 620" style="width:100%; height:360px; display:block; background:radial-gradient(circle at 50% 50%, #12305A 0%, #0B1F3A 100%); border-radius:10px;" role="img" aria-label="خريطة مقاطع مخطط الأزبلت"></svg>
                            <div style="display:flex; gap:0.85rem; flex-wrap:wrap; margin-top:0.5rem; font-size:0.74rem; color:#CBD5E1;">
                                <?php /* نفس مفتاح ألوان المخطط: أحمر 500، أزرق 300، وردي 185، أسود 70 (مفاتيح_ورموز_المخطط §4) */ ?>
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#E5484D;margin-left:4px;"></i>متوسط 3x500</span>
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#3B82F6;margin-left:4px;"></i>منخفض 4x300</span>
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#EC4899;margin-left:4px;"></i>منخفض 4x185</span>
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#0F172A;border:1px solid #FFFFFF;margin-left:4px;"></i>منخفض 4x70</span>
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#94A3B8;margin-left:4px;"></i>مقاس غير مقروء</span>
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#14B8A6;margin-left:4px;"></i>مؤكد</span>
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;border:2px solid #F5A623;margin-left:4px;"></i>إطار عنبري = يحتاج مراجعة (doubt)</span>
                            </div>
                        </div>
                        <div id="rn056-inspector" style="background:var(--surface-muted); border:1px solid var(--border); border-radius:14px; padding:0.85rem; min-height:220px;">
                            <div style="font-weight:800; font-size:0.95rem; color:var(--navy); margin-bottom:0.4rem;">تفاصيل النقطة المحددة</div>
                            <p id="rn056-ins-empty" class="form-hint" style="margin:0;">اضغط على أي نقطة في المخطط لعرض الطول، والسطح، وعدد الكابلات، والأطراف، والدليل الحرفي.</p>
                            <div id="rn056-ins-body" style="display:none; font-size:0.84rem; line-height:1.7;">
                                <div style="display:flex; justify-content:space-between; align-items:center; gap:0.4rem; margin-bottom:0.35rem;">
                                    <strong id="rn056-ins-label" class="num" style="font-size:1.05rem;"></strong>
                                    <span id="rn056-ins-badge" class="badge badge-neutral"></span>
                                </div>
                                <div>الطول والسطح: <strong id="rn056-ins-len" class="num"></strong> · الجهد/المقاس: <strong id="rn056-ins-volt" class="num"></strong></div>
                                <div>الكابلات: <strong id="rn056-ins-cables" class="num"></strong></div>
                                <div>الأطراف: <span id="rn056-ins-ends"></span></div>
                                <div style="margin-top:0.4rem; padding:0.45rem 0.6rem; background:var(--surface); border-radius:8px; border:1px solid var(--border); font-size:0.78rem; color:var(--text-muted);" id="rn056-ins-ev"></div>
                                <div class="form-hint" style="margin-top:0.45rem;">معاينة قراءة بس — لا تغيّر المقايسة.</div>
                            </div>
                        </div>
                    </div>
                    <script>
                    (function () {
                        var ents = <?= json_encode($rcEnts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                        var svg = document.getElementById('rn056-map-svg');
                        if (!svg || !Array.isArray(ents)) return;
                        var NS = 'http://www.w3.org/2000/svg';
                        var activeIdx = -1;
                        var circles = [];
                        ents.forEach(function (ent, idx) {
                            var p = ent.payload || {};
                            var pt = (p.points && p.points[0]) ? p.points[0] : [0.5, 0.5];
                            var cx = Math.max(14, Math.min(986, pt[0] * 1000));
                            var cy = Math.max(14, Math.min(606, pt[1] * 620));
                            var len = Number(p.length || 1);
                            var r = Math.max(4, Math.min(13, 3.5 + Math.sqrt(len) * 0.7));
                            var SIZE_FILL = {'3x500': '#E5484D', '4x300': '#3B82F6', '4x185': '#EC4899', '4x70': '#0F172A'};
                            var fill = SIZE_FILL[p.size] || ((p.voltage === 'MV') ? '#E5484D' : '#94A3B8');
                            var c = document.createElementNS(NS, 'circle');
                            c.setAttribute('cx', cx.toFixed(1));
                            c.setAttribute('cy', cy.toFixed(1));
                            c.setAttribute('r', r.toFixed(1));
                            c.setAttribute('fill', fill);
                            c.setAttribute('fill-opacity', '0.85');
                            if (p.doubt) {
                                c.setAttribute('stroke', '#F5A623');
                                c.setAttribute('stroke-width', '2.4');
                            } else {
                                c.setAttribute('stroke', '#FFFFFF');
                                c.setAttribute('stroke-width', '0.8');
                            }
                            c.style.cursor = 'pointer';
                            c.addEventListener('click', function () { selectPoint(idx); });
                            svg.appendChild(c);
                            circles.push(c);
                        });

                        function selectPoint(idx) {
                            activeIdx = idx;
                            var ent = ents[idx];
                            var p = ent.payload || {};
                            document.getElementById('rn056-ins-empty').style.display = 'none';
                            document.getElementById('rn056-ins-body').style.display = 'block';
                            document.getElementById('rn056-ins-label').textContent = p.label || '—';
                            var b = document.getElementById('rn056-ins-badge');
                            b.textContent = p.doubt ? 'مشكوك (B)' : 'مؤكد من المخطط';
                            b.className = 'badge ' + (p.doubt ? 'badge-review' : 'badge-approved');
                            document.getElementById('rn056-ins-len').textContent = (p.length ?? '—') + ' م (' + (p.surface || '—') + ')';
                            document.getElementById('rn056-ins-volt').textContent = (p.voltage || '—') + (p.size ? ' · ' + p.size : '');
                            var cabTxt = String(p.cables ?? '—');
                            if (p.lv_cables) cabTxt += ' + ' + p.lv_cables + ' (' + (p.lv_size || 'LV') + ')';
                            document.getElementById('rn056-ins-cables').textContent = cabTxt;
                            document.getElementById('rn056-ins-ends').textContent = (p.from || '—') + ' ← ' + (p.to || '—');
                            document.getElementById('rn056-ins-ev').textContent = p.evidence || '—';
                        }
                        if (ents.length > 0) selectPoint(0);
                    })();
                    </script>
                </div>
            <?php endif; ?>
            <!-- Interactive As-Built Drawing Viewer (proposal_only -> D-09) -->
            <?php if ($qtyPillsShown): ?>
                <h3 class="qty-sub-title">
                    <span><?= Helpers::icon('scan') ?> الكروكي المنفذ والرموز المقروءة منه (اقتراح بس)</span>
                    <span class="badge badge-neutral num"><?= Security::e(count($drawingPills)) ?> رمز مستخرج</span>
                </h3>
                    <div style="margin-top:0.85rem; display:grid; grid-template-columns:repeat(auto-fit, minmax(300px, 1fr)); gap:0.9rem;">
                        <div>
                            <div class="form-hint" style="margin-bottom:0.5rem;">
                                اضغط «+ كمقترح» لإضافة الرمز للمقايسة كمقترح ينتظر تأكيدك. لا يدخل شيء لوحده.
                            </div>
                            <?php if ($drawingPills === []): ?>
                                <div class="alert alert-info" style="margin:0;">لم تُستخرج رموز قابلة للربط بعد — ارفع الكروكي وشغّل «قراءة/استخراج» في تبويب المستندات.</div>
                            <?php else: ?>
                                <div style="display:flex; flex-direction:column; gap:0.45rem;">
                                    <?php foreach ($drawingPills as $dp): ?>
                                        <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem; padding:0.45rem 0.65rem; border:1px solid var(--border); border-radius:9px; background:var(--surface-muted); flex-wrap:wrap;">
                                            <div style="font-size:0.84rem;">
                                                <span class="code num"><?= Security::e($dp['code']) ?></span>
                                                <strong style="margin-right:0.35rem;"><?= Security::e(Helpers::strSub($dp['label'], 0, 48)) ?></strong>
                                                <span class="form-hint num">(× <?= Security::e($dp['qty']) ?>)</span>
                                            </div>
                                            <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/drawing/propose')) ?>" style="margin:0;">
                                                    <?= Security::csrfField() ?>
                                                    <input type="hidden" name="item_code" value="<?= Security::e($dp['code']) ?>">
                                                    <input type="hidden" name="quantity" value="<?= Security::e((string)$dp['qty']) ?>">
                                                    <input type="hidden" name="entity_tag" value="<?= Security::e($dp['label']) ?>">
                                                    <button type="submit" class="btn btn-secondary btn-sm">+ كمقترح</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                        <?php if ($previewDocUrl !== ''): ?>
                            <div style="border:1px solid var(--border); border-radius:10px; overflow:hidden; min-height:340px; display:flex; flex-direction:column; background:#0B1F3A;">
                                <div style="padding:0.45rem 0.75rem; color:#F8FAFC; font-size:0.8rem; display:flex; justify-content:space-between; align-items:center;">
                                    <span><?= Security::e($previewDocName) ?></span>
                                    <a href="<?= Security::e($previewDocUrl) ?>" target="_blank" rel="noopener" style="color:#14B8A6;">فتح كامل ↗</a>
                                </div>
                                <iframe src="<?= Security::e($previewDocUrl) ?>" title="معاينة الكروكي المنفذ" style="width:100%; flex:1; min-height:300px; border:0; background:#fff;"></iframe>
                            </div>
                        <?php endif; ?>
                    </div>
            <?php endif; ?>
            </details>
            <?php endif; ?>

            <?php
            // the one «add a quantities line» form (POST /orders/{id}/quantities/add): under «سطور حصر إضافية» when the order has
            // lines, else behind «+ سطر حصر إضافي» in «إضافات يدوية» (owner 2026-12-09: no empty fold of its own)
            $qtyCanAdd = !$isLocked && Auth::can('orders.edit');
            $qtyAddForm = static function () use ($orderId): void { ?>
                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/quantities/add')) ?>">
                    <?= Security::csrfField() ?>
                    <div class="form-grid-4">
                        <div class="form-group">
                            <label class="form-label">رقم البند <span class="required">*</span></label>
                            <input class="input" type="text" name="item_code" dir="ltr" placeholder="301010213" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">الوصف (تلقائي من الكتالوج)</label>
                            <input class="input" type="text" name="description" placeholder="اختياري...">
                        </div>
                        <div class="form-group">
                            <label class="form-label">كمية الكروكي</label>
                            <input class="input" type="text" inputmode="decimal" step="0.001" min="0" name="sketch_qty" dir="ltr" value="0">
                        </div>
                        <div class="form-group">
                            <label class="form-label">الكمية المحسوبة</label>
                            <input class="input" type="text" inputmode="decimal" step="0.001" min="0" name="calc_qty" dir="ltr" value="0" required>
                        </div>
                    </div>
                    <div class="form-actions" style="margin-top:0.7rem;">
                        <button type="submit" class="btn btn-secondary btn-sm">+ إضافة سطر كميات</button>
                    </div>
                </form>
            <?php };
            ?>

            <!-- Quick Entry: Micro-Trenching, HDD, Cables, Joints & Terminations -->
            <?php if (!$isLocked): ?>
                <details class="sub-card qty-fold" data-fold="extras">
                <summary>إضافات يدوية: حفر دقيق وثقب أفقي وتمديد ولحامات ونهايات</summary>
                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/extras/save')) ?>">
                    <?= Security::csrfField() ?>
                    <div class="section-toolbar" style="margin-bottom:0.7rem;">
                        <div>
                            <span class="form-hint">أدخل الكميات المنفذة فقط واضغط «أضف البنود اليدوية إلى بيان الأعمال» ليتم تسعيرها تلقائياً من كتالوج العقد.</span>
                        </div>
                        <button type="submit" class="btn btn-secondary btn-sm">أضف البنود اليدوية إلى بيان الأعمال</button>
                    </div>
                    <div class="form-grid-4">
                        <div class="form-group"><label class="form-label">حفرية دقيقة LV (301020001)</label><input class="input" type="text" inputmode="decimal" step="0.01" min="0" name="extra_301020001" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">حفرية دقيقة MV (301020002)</label><input class="input" type="text" inputmode="decimal" step="0.01" min="0" name="extra_301020002" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">حفر أفقي 1 ماسورة (302020001)</label><input class="input" type="text" inputmode="decimal" step="0.01" min="0" name="extra_302020001" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">حفر أفقي 2 ماسورة (302020002)</label><input class="input" type="text" inputmode="decimal" step="0.01" min="0" name="extra_302020002" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">حفر أفقي 4 ماسورة (302020003)</label><input class="input" type="text" inputmode="decimal" step="0.01" min="0" name="extra_302020003" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">حفر أفقي 6 ماسورة (302020004)</label><input class="input" type="text" inputmode="decimal" step="0.01" min="0" name="extra_302020004" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">تمديد منخفض حتى 185 (304010101)</label><input class="input" type="text" inputmode="decimal" step="0.01" min="0" name="extra_304010101" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">تمديد منخفض أكبر من 185 (304010102)</label><input class="input" type="text" inputmode="decimal" step="0.01" min="0" name="extra_304010102" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">تمديد متوسط حتى 185 (304010201)</label><input class="input" type="text" inputmode="decimal" step="0.01" min="0" name="extra_304010201" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">تمديد متوسط أكبر من 185 (304010202)</label><input class="input" type="text" inputmode="decimal" step="0.01" min="0" name="extra_304010202" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">لحامات متوسط أكبر من 185 (305020102)</label><input class="input" type="text" inputmode="decimal" step="1" min="0" name="extra_305020102" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">نهايات متوسط أكبر من 185 (305020402)</label><input class="input" type="text" inputmode="decimal" step="1" min="0" name="extra_305020402" placeholder="عدد" dir="ltr"></div>
                    </div>
                </form>
                <?php if ($qtyRows === [] && $qtyCanAdd): ?>
                    <details class="qty-sub-toggle">
                        <summary>+ سطر حصر إضافي</summary>
                        <span class="form-hint">سطر من ملف Excel «حساب الكميات» أو إدخال مباشر.</span>
                        <?php $qtyAddForm(); ?>
                    </details>
                <?php endif; ?>

                <!-- Quick Entry: SEC Soil, Asphalt & Compaction Lab Tests Certificate -->
                </details>

                <details class="sub-card qty-fold" data-fold="lab">
                <summary>اختبارات المختبر (التربة والإسفلت والدك)</summary>
                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/lab-tests/save')) ?>">
                    <?= Security::csrfField() ?>
                    <div class="section-toolbar" style="margin-bottom:0.7rem;">
                        <div>
                            <span class="form-hint">أدخل أعداد العينات من شهادة المختبر المعتمدة لتسعيرها تلقائياً وفق قائمة أسعار العقد (<?= Security::e(\MiPro\CatalogRepository::detectPriceYear($order)) ?>).</span>
                        </div>
                        <button type="submit" class="btn btn-secondary btn-sm">إضافة بنود المختبر</button>
                    </div>
                    <div class="form-grid-4">
                        <div class="form-group"><label class="form-label">دك التربة الحقلية (307010005)</label><input class="input" type="text" inputmode="decimal" step="1" min="0" name="lab_307010005" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">تصنيف التربة (307010001)</label><input class="input" type="text" inputmode="decimal" step="1" min="0" name="lab_307010001" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">بروكتر Proctor (307010002)</label><input class="input" type="text" inputmode="decimal" step="1" min="0" name="lab_307010002" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">تقييم رش MC1/RC2 (307020001)</label><input class="input" type="text" inputmode="decimal" step="1" min="0" name="lab_307020001" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">دك الإسفلت قوالب (307040001)</label><input class="input" type="text" inputmode="decimal" step="1" min="0" name="lab_307040001" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">نسبة الإسفلت (307040002)</label><input class="input" type="text" inputmode="decimal" step="1" min="0" name="lab_307040002" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">اختبار مارشال (307040003)</label><input class="input" type="text" inputmode="decimal" step="1" min="0" name="lab_307040003" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">هبوط الخرسانة (307030001)</label><input class="input" type="text" inputmode="decimal" step="1" min="0" name="lab_307030001" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">قوالب وكسر الخرسانة (307030002)</label><input class="input" type="text" inputmode="decimal" step="1" min="0" name="lab_307030002" placeholder="عدد" dir="ltr"></div>
                    </div>
                </form>
                </details>
            <?php endif; ?>

            <?php if ($qtyRows !== []): ?>
            <details class="sub-card qty-fold" data-fold="qty-lines" open>
            <summary>سطور حصر إضافية / مستوردة (<span class="num"><?= Security::e((string)count($qtyRows)) ?></span>)</summary>
            <div class="section-toolbar">
                <div>
                    <span class="form-hint">السطور المستخرجة من ملف Excel «حساب الكميات» أو المدخلة مباشرة.</span>
                </div>
                <?php if ($qtyRows !== [] && !$isLocked): ?>
                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/quantities/sync-boq')) ?>" style="margin:0;">
                        <?= Security::csrfField() ?>
                        <button type="submit" class="btn btn-secondary btn-sm">رحّل سطور الحصر إلى بيان الأعمال</button>
                    </form>
                <?php endif; ?>
            </div>

            <?php if ($qtyCanAdd) { $qtyAddForm(); } ?>

            <?php if ($qtyRows !== []): ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>رقم البند</th>
                                <th>الوصف</th>
                                <th>الوحدة</th>
                                <th>كمية الكروكي</th>
                                <th>الكمية المحسوبة</th>
                                <th>الفرق</th>
                                <th>إجراء</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($qtyRows as $qr): ?>
                                <?php $qDiff = round((float)$qr['calc_qty'] - (float)$qr['sketch_qty'], 3); ?>
                                <tr>
                                    <td><span class="code"><?= Security::e((string)$qr['item_code']) ?></span></td>
                                    <td><?= Security::e((string)$qr['description']) ?></td>
                                    <td><?= Security::e((string)$qr['unit']) ?></td>
                                    <td class="num"><?= Security::e((string)$qr['sketch_qty']) ?></td>
                                    <td class="num"><strong><?= Security::e((string)$qr['calc_qty']) ?></strong></td>
                                    <td class="num"><?= Security::e((string)$qDiff) ?></td>
                                    <td>
                                        <?php if (!$isLocked): ?>
                                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/quantities/' . (int)$qr['id'] . '/delete')) ?>" style="margin:0;" onsubmit="return confirm('السطر هيتأرشف (مش هيتمسح نهائياً). تكمل؟');">
                                                <?= Security::csrfField() ?>
                                                <button type="submit" class="btn btn-danger-outline btn-sm">حذف</button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            </details>
            <?php endif; ?>


            <script>
            // keep the folds as the user left them across form posts (per order, this browser tab only)
            (function () {
                var prefix = 'qtyfold:<?= (int)$orderId ?>:';
                document.querySelectorAll('details[data-fold]').forEach(function (d) {
                    try {
                        var saved = sessionStorage.getItem(prefix + d.dataset.fold);
                        if (saved !== null) d.open = saved === '1';
                        d.addEventListener('toggle', function () { sessionStorage.setItem(prefix + d.dataset.fold, d.open ? '1' : '0'); });
                    } catch (e) {}
                });
                window.addEventListener('beforeprint', function () {
                    document.querySelectorAll('details.qty-fold').forEach(function (d) { d.open = true; });
                });
            })();
            </script>
