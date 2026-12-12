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

require __DIR__ . '/quantities_context.php';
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
                $olapSrc = Helpers::canSeeTech() // batch 28b: file names / sha256 for the owner only; the employee reads «من تقرير أولاب الرسمي»
                    ? ' title="المصدر: أولاب (OLAP) — موقف أوامر عمل مقاول' . ($olapJob !== null && !empty($olapJob['source_files']) ? ' · ' . Security::e((string)$olapJob['source_files']) : '') . ' — لا يُعدل يدوياً"'
                    : ' title="من تقرير أولاب الرسمي — لا يُعدل يدوياً"';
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

            <?php require dirname(__DIR__) . '/partials/surface_choice.php'; // batch 36: «راجع» surfaces — the employee's one click ?>
            <?php if (!empty($trenchEditMode)): // «✎ تعديل الجدول»: the editable grid (cells, segments, boxes, include / delete) ?>
                <?php require dirname(__DIR__) . '/partials/trench_frame_edit.php'; ?>
            <?php else: // the official frame as it prints — no input until «✎ تعديل الجدول» (order wizard 2026-12-10, spec §3) ?>
                <?php $rn061PrintMode = false; require dirname(__DIR__) . '/partials/frame_excavation_table.php'; ?>
                <?php if (!$isLocked && Auth::can('orders.edit')): // review LOW 8: the edit link only where the grid can be saved (= $tfEdit) ?>
                <div class="tf-ro-bar no-print">
                    <span class="form-hint">ده الفريم الرسمي زي ما بيتطبع. أي تعديل في المقاطع أو الصناديق أو «داخل / مش داخل في الحساب» من هنا:</span>
                    <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . (int)$orderId) . '?tab=quantities&edit=1#rn061-excavation-table') ?>">✎ تعديل الجدول</a>
                </div>
                <?php endif; ?>
            <?php endif; ?>

            <?php require dirname(__DIR__) . '/partials/frame_footer.php'; ?>

            <!-- «أدوات المخطط والإضافات» (order wizard 2026-12-10): every tool of this sub-tab that is input, not the official
                 frame — closed by default; the content is unchanged (scenario builder, drawing reader, add a line, extras, lab, lines) -->
            <details class="wz-drawer no-print" id="qty-tools" data-fold="tools">
                <summary class="wz-drawer-sum">أدوات المخطط والإضافات <span class="form-hint">(قراءة المخطط، إضافة بند، الإضافات، الاختبارات، سطور الحساب)</span></summary>
                <div class="wz-drawer-body">
            <!-- Creative One-Click Smart Scenario BOQ Builder (بناء مقايسة كاملة بضغطة واحدة) -->
            <!-- 1.11 (USER_INPUT_AUDIT #8): only for an order WITHOUT attachments (with attachments the BOQ comes from them);
                 scenario preselected from the type dictionary, no guessed length / cables.
                 ق-ز (owner register 2026-12-09): the same ONE button «جهّز المقايسة» (partials/build_boq_form.php →
                 /auto-prepare, which falls back to the scenario with no attachment). On an empty BOQ it lives in the review
                 tab (the one primary button), so here it is shown only once the BOQ has lines — never two copies. -->
            <?php if (!$isLocked && Auth::can('orders.edit') && $documents === [] && $boqItems !== []): ?>
                <div class="sub-card" style="border-right:4px solid var(--brand); background:var(--brand-soft, #e4f2ee);">
                    <div class="section-toolbar" style="margin-bottom:0.65rem;">
                        <div>
                            <h2 class="card-title" style="color:var(--brand);">⚡ المولّد السريع للمقايسة بضغطة واحدة (قوالب السيناريوهات المتكررة)</h2>
                            <span class="form-hint">اختر سيناريو أمر العمل وأدخل الطول وعدد الكابلات فقط — يبني النظام الحفريات والإعادات وتمديد الكابلات والوصلات والنهايات واختبارات VLF/PD والمختبر بسعر العقد المربوط تلقائياً.</span>
                        </div>
                    </div>
                    <?php $buildBoqWide = true; require dirname(__DIR__) . '/partials/build_boq_form.php'; ?>
                </div>
            <?php endif; ?>

            <!-- owner 2026-12-09: the drawing reader's map and the as-built sketch with its symbols are one fold, closed by default -->
            <?php if ($readerCacheData !== null || $qtyPillsShown): ?>
            <?php if (!empty($orderPartReader)): // the lazy part itself never nests ?>
            <?php else: ?>
            <div class="js-lazy" data-lazy-src="<?= Security::e(Helpers::url('/orders/' . (int)$orderId) . '?tab=quantities&part=reader') ?>" data-lazy-label="قارئ المخطط" data-lazy-ids="drawing-scene-card rn056-takeoff-viewer rn056-map-svg rn056-inspector"></div>
            <?php endif; ?>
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
                </div>
            </details>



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
