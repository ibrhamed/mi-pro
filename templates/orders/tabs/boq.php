<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\DocumentRepository;
use MiPro\Helpers;
use MiPro\LifecycleRepository;
use MiPro\Security;
use MiPro\TrenchCalcEngine;

// P1-8: price-list year of this order (from its contract), shown next to every unit price
$boqYearInfo = CatalogRepository::priceYearInfo($order);
$boqYearLabel = match ($boqYearInfo['source']) {
    'contract' => 'أسعار ' . $boqYearInfo['year'],
    'unknown'  => 'سنة الأسعار غير معروفة (العقد مش معروف) — الأسعار المعروضة مؤقتة على 2026، حدّد عقد الأمر',
    default    => 'أسعار ' . $boqYearInfo['year'] . ' (من حقل الأمر — أكّد العقد)',
};
?>
            <!-- ========================================================= -->
            <!-- TAB 4: بيان الأعمال (Interactive Provenance + 935 Catalog) -->
            <!-- ========================================================= -->
            <div class="section-toolbar">
                <div>
                    <h2 class="card-title">بيان بالأعمال المنفذة (الإصدار v<?= Security::e($versionNo) ?> · محرك <?= Security::e(CalculationEngine::ENGINE_VERSION) ?>)</h2>
                    <span class="form-hint">البنود المستخرجة آلياً تحتاج تأكيداً بشرياً قبل الاعتماد (قاعدة D-09). اضغط «المصدر» لعرض المعادلة.</span>
                </div>
                <div style="display:flex; gap:0.45rem; flex-wrap:wrap;">
                    <?php if (!$isLocked && $boqItems !== [] && Auth::can('orders.edit')): ?>
                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/reprice')) ?>" style="margin:0;">
                            <?= Security::csrfField() ?>
                            <button type="submit" class="btn btn-secondary btn-sm">إعادة تسعير حسب قائمة <?= Security::e(\MiPro\CatalogRepository::detectPriceYear($order)) ?></button>
                        </form>
                    <?php endif; ?>
                    <?php if (!$isLocked && ($finSummary['unverified_count'] ?? 0) > 0 && Auth::can('orders.verify')): ?>
                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/verify-all')) ?>" style="margin:0;">
                            <?= Security::csrfField() ?>
                            <button type="submit" class="btn btn-primary btn-sm">تأكيد جميع البنود المستخرجة آلياً (<?= Security::e((int)$finSummary['unverified_count']) ?>)</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($isLocked): ?>
                <div class="alert alert-info" style="display:flex; justify-content:space-between; align-items:center; gap:0.75rem; flex-wrap:wrap;">
                    <span>هذه النسخة (v<?= Security::e($versionNo) ?>) <strong>معتمدة ومقفلة ضد التعديل المباشر</strong>. لإجراء تعديلات، افتح إصداراً جديداً مع توثيق السبب.</span>
                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/new-version')) ?>" style="display:flex; gap:0.4rem; margin:0; flex-wrap:wrap;">
                        <?= Security::csrfField() ?>
                        <input class="input" type="text" name="reason" placeholder="سبب فتح الإصدار الجديد..." style="width:220px; padding:0.38rem 0.65rem;">
                        <button type="submit" class="btn btn-primary btn-sm">إنشاء إصدار جديد v<?= Security::e($versionNo + 1) ?></button>
                    </form>
                </div>
            <?php else: ?>
                <form class="sub-card" method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/add')) ?>">
                    <?= Security::csrfField() ?>
                    <div class="form-grid">
                        <div class="form-group full">
                            <label class="form-label" for="catalog_search_box">بحث سريع في كتالوج العقد الموحد (935 بند) ثم اختيار البند</label>
                            <input class="input" type="search" id="catalog_search_box" placeholder="اكتب كود البند مثل 301010213 أو كلمة مثل حفر / كابل / بلاط / عداد..." autocomplete="off">
                            <select class="select" id="contract_item_id" name="contract_item_id" style="margin-top:0.45rem;">
                                <option value="0">— أو أدخل بنداً مخصصاً بالأسفل —</option>
                                <?php foreach ($catalog as $ci): ?>
                                    <option value="<?= Security::e((int)$ci['id']) ?>">
                                        <?= Security::e((string)$ci['item_code']) ?> — <?= Security::e((string)$ci['description']) ?>
                                        (<?= Security::e((string)$ci['unit']) ?> | مقاول: <?= Security::e((string)$ci['contractor_price']) ?> / استشاري: <?= Security::e((string)$ci['consultant_price']) ?> ر.س)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label class="form-label" for="boq_qty">الكمية <span class="required">*</span></label>
                            <input class="input" type="text" inputmode="decimal" step="0.001" min="0.001" id="boq_qty" name="quantity" dir="ltr" value="1" required>
                        </div>

                        <div class="form-group">
                            <label class="form-label" for="boq_notes">ملاحظات البند</label>
                            <input class="input" type="text" id="boq_notes" name="notes" placeholder="اختياري...">
                        </div>

                        <div class="form-group">
                            <label class="form-label">سعر المقاول (اختياري للتعديل)</label>
                            <input class="input" type="text" inputmode="decimal" step="0.01" min="0" name="contractor_unit_price" dir="ltr" placeholder="تلقائي من الكتالوج">
                        </div>

                        <div class="form-group">
                            <label class="form-label">سعر الاستشاري (اختياري للتعديل)</label>
                            <input class="input" type="text" inputmode="decimal" step="0.01" min="0" name="consultant_unit_price" dir="ltr" placeholder="تلقائي من الكتالوج">
                        </div>

                        <div class="form-group">
                            <label class="form-label">كود بند مخصص</label>
                            <input class="input" type="text" name="custom_code" dir="ltr" placeholder="مثال: SP-01">
                        </div>

                        <div class="form-group">
                            <label class="form-label">وصف البند المخصص + الوحدة</label>
                            <div style="display:flex; gap:0.5rem;">
                                <input class="input" type="text" name="custom_description" placeholder="وصف البند المخصص..." style="flex:1;">
                                <input class="input" type="text" name="custom_unit" placeholder="الوحدة" value="EA" style="width:95px;">
                            </div>
                        </div>
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="btn btn-primary">+ إضافة بند</button>
                    </div>
                </form>
                <script>
                (function () {
                    var box = document.getElementById('catalog_search_box');
                    var sel = document.getElementById('contract_item_id');
                    if (!box || !sel) return;
                    var timer = null;
                    var apiBase = <?= json_encode(Helpers::url('/api/catalog/search'), JSON_UNESCAPED_SLASHES) ?>;
                    box.addEventListener('input', function () {
                        clearTimeout(timer);
                        var q = box.value.trim();
                        timer = setTimeout(function () {
                            fetch(apiBase + '?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                                .then(function (r) { return r.json(); })
                                .then(function (rows) {
                                    if (!Array.isArray(rows)) return;
                                    sel.innerHTML = '';
                                    var def = document.createElement('option');
                                    def.value = '0';
                                    def.textContent = rows.length ? '— اختر من النتائج (' + rows.length + ') —' : '— لا توجد نتائج مطابقة —';
                                    sel.appendChild(def);
                                    rows.forEach(function (ci) {
                                        var opt = document.createElement('option');
                                        opt.value = String(ci.id);
                                        opt.textContent = ci.item_code + ' — ' + ci.description + ' (' + ci.unit + ' | مقاول: ' + ci.contractor_price + ' / استشاري: ' + ci.consultant_price + ' ر.س)';
                                        sel.appendChild(opt);
                                    });
                                    if (rows.length === 1) sel.selectedIndex = 1;
                                })
                                .catch(function () {});
                        }, 180);
                    });
                })();
                </script>
            <?php endif; ?>

            <?php if ($boqItems === []): ?>
                <div class="empty-state" style="padding:1.75rem;">
                    <h3>لا توجد بنود في بيان الأعمال بعد</h3>
                    <p>أضف البنود من الكتالوج أعلاه أو احسبها تلقائياً من تبويب «حساب الكميات».</p>
                </div>
            <?php else: ?>
                <div style="display:flex; gap:0.5rem; align-items:center; flex-wrap:wrap; margin-top:1rem; margin-bottom:0.55rem;">
                    <input class="input" type="search" id="boq-live-filter" placeholder="🔍 تصفية فورية لجدول بيان الأعمال (كود البند، الوصف، أو غير مؤكد)..." style="flex:1 1 260px;">
                    <span class="form-hint" id="boq-filter-count">إجمالي البنود: <strong class="num"><?= Security::e(count($boqItems)) ?></strong></span>
                </div>
                <div class="table-wrap">
                    <table class="table" id="boq-main-table">
                        <thead>
                            <tr>
                                <th>م</th>
                                <th>رقم البند</th>
                                <th>الوصف</th>
                                <th>الوحدة</th>
                                <th>الكمية</th>
                                <th>سعر المقاول</th>
                                <th>إجمالي المقاول</th>
                                <th>سعر الاستشاري</th>
                                <th>إجمالي الاستشاري</th>
                                <th>المصدر / المطابقة</th>
                                <th>إجراءات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($boqItems as $bIdx => $bi): ?>
                                <?php
                                $formId = 'boq-upd-' . (int)$bi['id'];
                                $provId = 'prov-' . (int)$bi['id'];
                                $matchMeta = Helpers::boqMatchMeta($bi);
                                $srcLabel = match ((string)$bi['source']) {
                                    'rules'      => 'حساب القواعد',
                                    'calc_excel' => 'حساب الكميات',
                                    'sap'        => 'SAP',
                                    'ocr'        => 'OCR',
                                    default      => 'يدوي',
                                };
                                ?>
                                <tr>
                                    <td class="num"><?= Security::e($bIdx + 1) ?></td>
                                    <td><span class="code"><?= Security::e((string)$bi['item_code']) ?></span></td>
                                    <td><?= Security::e((string)$bi['description']) ?></td>
                                    <td><?= Security::e((string)$bi['unit']) ?></td>
                                    <td>
                                        <?php if ($isLocked): ?>
                                            <span class="num"><?= Security::e((string)$bi['quantity']) ?></span>
                                        <?php else: ?>
                                            <form id="<?= Security::e($formId) ?>" method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/' . (int)$bi['id'] . '/update')) ?>" style="margin:0;">
                                                <?= Security::csrfField() ?>
                                                <input type="hidden" name="notes" value="<?= Security::e((string)($bi['notes'] ?? '')) ?>">
                                            </form>
                                            <input class="input input-compact" form="<?= Security::e($formId) ?>" type="text" inputmode="decimal" step="0.001" min="0.001" name="quantity" value="<?= Security::e((string)$bi['quantity']) ?>" dir="ltr">
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($isLocked): ?>
                                            <span class="num"><?= Security::e(number_format((float)$bi['contractor_unit_price'], 2)) ?></span>
                                        <?php else: ?>
                                            <input class="input input-compact" form="<?= Security::e($formId) ?>" type="text" inputmode="decimal" step="0.01" min="0" name="contractor_unit_price" value="<?= Security::e((string)$bi['contractor_unit_price']) ?>" dir="ltr">
                                        <?php endif; ?>
                                        <div class="muted" style="font-size:11px;" title="سنة قائمة الأسعار حسب عقد الأمر"><?= Security::e($boqYearLabel) ?></div>
                                    </td>
                                    <td class="num"><strong><?= Security::e(number_format((float)$bi['contractor_line_total'], 2)) ?></strong></td>
                                    <td>
                                        <?php if ($isLocked): ?>
                                            <span class="num"><?= Security::e(number_format((float)$bi['consultant_unit_price'], 2)) ?></span>
                                        <?php else: ?>
                                            <input class="input input-compact" form="<?= Security::e($formId) ?>" type="text" inputmode="decimal" step="0.01" min="0" name="consultant_unit_price" value="<?= Security::e((string)$bi['consultant_unit_price']) ?>" dir="ltr">
                                        <?php endif; ?>
                                    </td>
                                    <td class="num"><strong><?= Security::e(number_format((float)$bi['consultant_line_total'], 2)) ?></strong></td>
                                    <td>
                                        <?php
                                        $vState = (string)($bi['verification_state'] ?? 'user_reviewed');
                                        $vLabel = match ($vState) {
                                            'auto_extracted'  => 'مستخرج آلياً',
                                            'approved_locked' => 'مقفل بالاعتماد',
                                            default           => 'مؤكّد بشرياً ✓',
                                        };
                                        $vClass = match ($vState) {
                                            'auto_extracted'  => 'badge-review',
                                            'approved_locked' => 'badge-approved',
                                            default           => 'badge-ready',
                                        };
                                        ?>
                                        <div style="display:flex; flex-direction:column; gap:0.25rem; align-items:flex-start;">
                                            <span class="badge <?= Security::e($matchMeta['class']) ?>"><?= Security::e($matchMeta['label']) ?></span>
                                            <span class="badge <?= Security::e($vClass) ?>"><?= Security::e($vLabel) ?></span>
                                            <button type="button" class="btn btn-secondary btn-sm" style="font-size:0.75rem; padding:0.18rem 0.45rem; white-space:nowrap;" onclick="var el=document.getElementById('<?= Security::e($provId) ?>'); el.style.display=el.style.display==='none'?'table-row':'none';">
                                                <?= Security::e($srcLabel) ?> ▾
                                            </button>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if ($isLocked): ?>
                                            <span class="form-hint">مقفل</span>
                                        <?php else: ?>
                                            <div style="display:flex; gap:0.3rem; flex-wrap:wrap;">
                                                <?php if ($vState === 'auto_extracted' && Auth::can('orders.verify')): ?>
                                                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/' . (int)$bi['id'] . '/verify')) ?>" style="margin:0;">
                                                        <?= Security::csrfField() ?>
                                                        <button type="submit" class="btn btn-primary btn-sm">تأكيد</button>
                                                    </form>
                                                <?php endif; ?>
                                                <button type="submit" form="<?= Security::e($formId) ?>" class="btn btn-secondary btn-sm">حفظ</button>
                                                <?php if (Auth::can('orders.edit')): ?>
                                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/' . (int)$bi['id'] . '/delete')) ?>" style="margin:0;" onsubmit="return confirm('البند هيتأرشف (مش هيتمسح نهائياً). تكمل؟');">
                                                    <?= Security::csrfField() ?>
                                                    <input type="text" name="reason" maxlength="500" class="input input-compact" style="margin-bottom:0.2rem;" placeholder="سبب الحذف (اختياري)" aria-label="سبب الحذف (اختياري)">
                                                    <button type="submit" class="btn btn-danger-outline btn-sm">حذف</button>
                                                </form>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <tr id="<?= Security::e($provId) ?>" class="provenance-row" style="display:none;">
                                    <td colspan="11">
                                        <strong>مصدر ومعادلة الكمية:</strong>
                                        <?= Security::e((string)($bi['notes'] ?: ('إدخال (' . $srcLabel . ') — الكمية ' . $bi['quantity'] . ' × سعر المقاول ' . $bi['contractor_unit_price']))) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr class="totals-row">
                                <td colspan="6"><strong>إجمالي المقاول قبل الضريبة (الخصم: <?= Security::e(Helpers::formatMoney($finSummary['deduction_amount'] ?? 0)) ?> · ضريبة <?= Security::e($finSummary['vat_rate'] ?? 15) ?>%: <?= Security::e(Helpers::formatMoney($finSummary['vat_amount'] ?? 0)) ?>)</strong></td>
                                <td class="num"><strong><?= Security::e(number_format($contractorTotal, 2)) ?></strong></td>
                                <td></td>
                                <td class="num"><strong><?= Security::e(number_format($consultantTotal, 2)) ?></strong></td>
                                <td colspan="2" class="num"><strong>الشامل: <?= Security::e(number_format((float)($finSummary['contractor_grand_total'] ?? 0), 2)) ?></strong></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <script>
                (function () {
                    var inp = document.getElementById('boq-live-filter');
                    var tbl = document.getElementById('boq-main-table');
                    var cnt = document.getElementById('boq-filter-count');
                    if (!inp || !tbl) return;
                    inp.addEventListener('input', function () {
                        var q = inp.value.trim().toLowerCase();
                        var rows = tbl.querySelectorAll('tbody tr');
                        var visible = 0;
                        rows.forEach(function (tr) {
                            if (tr.classList.contains('provenance-row')) return;
                            var txt = (tr.textContent || '').toLowerCase();
                            var show = (q === '' || txt.indexOf(q) !== -1);
                            tr.style.display = show ? '' : 'none';
                            if (show) visible++;
                        });
                        if (cnt) cnt.innerHTML = 'البنود الظاهرة: <strong class="num">' + visible + '</strong>';
                    });
                })();
                </script>

                <?php if (($cableAllowances['total_allowance_m'] ?? 0) > 0): ?>
                    <div class="sub-card" style="margin-top:1rem; border-right:4px solid var(--info, #1f4fb8);">
                        <h3 class="card-title" style="margin-bottom:0.35rem;">كشف سماحات الكابلات والنهايات (حسب تعليمات المهندس — بلا رقم بند)</h3>
                        <p class="form-hint" style="margin:0 0 0.6rem;">تنبيه الدليل: كمية تمديد الكابل المفوترة = المنفذ تماماً بلا سماحية؛ وتُعرض هذه السماحات للمراجعة الميدانية ومقارنة المستودع فقط.</p>
                        <div style="display:flex; gap:1rem; flex-wrap:wrap; font-size:0.88rem;">
                            <?php if (($cableAllowances['lv_ends_m'] ?? 0) > 0): ?>
                                <span>سماح توصيلات LV (5م/وصلة): <strong class="num"><?= Security::e($cableAllowances['lv_ends_m']) ?> م</strong></span>
                            <?php endif; ?>
                            <?php if (($cableAllowances['mv_ends_m'] ?? 0) > 0): ?>
                                <span>سماح نهايات MV 500 (3م/نهاية): <strong class="num"><?= Security::e($cableAllowances['mv_ends_m']) ?> م</strong></span>
                            <?php endif; ?>
                            <?php if (($cableAllowances['sp_m'] ?? 0) > 0): ?>
                                <span>سماح لحامات SP (2م/نقطة × <?= Security::e($cableAllowances['sp_count']) ?>): <strong class="num"><?= Security::e($cableAllowances['sp_m']) ?> م</strong></span>
                            <?php endif; ?>
                            <span>الإجمالي المرجعي للسماحات: <strong class="num"><?= Security::e($cableAllowances['total_allowance_m']) ?> م</strong></span>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

