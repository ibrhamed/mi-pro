<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Helpers;
use MiPro\Security;

// P1-8: price-list year of this order (from its contract), shown next to every unit price
$boqYearInfo = CatalogRepository::priceYearInfo($order);
// ق-هـ: an order whose contract is not priced shows «عقد خارج التسعير» (its lines have no price), never a year
$boqYearLabel = match (true) {
    $boqYearInfo['source'] === 'contract' => 'أسعار ' . $boqYearInfo['year'],
    !$boqYearInfo['priced'] && trim((string)($order['contract_no'] ?? '')) !== '' => CatalogRepository::OUT_OF_PRICING_LABEL . ' — من غير سعر',
    !$boqYearInfo['priced'] => 'سنة الأسعار غير معروفة — حدّد عقد الأمر',
    default => 'أسعار ' . $boqYearInfo['year'],
};
?>
<!-- ========================================================= -->
<!-- TAB 4: بيان الأعمال (RN-040: تعديل بالضغط + قائمة ⋯ + ≤10 أزرار) -->
<!-- ========================================================= -->
<div class="section-toolbar">
    <div>
        <h2 class="card-title">بيان بالأعمال المنفذة <span class="badge badge-neutral num">v<?= Security::e($versionNo) ?></span></h2>
        <span class="form-hint">
            <?= $isLocked
                ? 'النسخة معتمدة ومقفلة ضد التعديل المباشر.'
                : 'اضغط على أي سطر لتعديل الكمية (Enter حفظ · Esc إلغاء) · الأرشفة/الحذف مقفول حالياً (قريباً).' ?>
        </span>
    </div>
    <div style="display:flex; gap:0.45rem; flex-wrap:wrap;">
        <?php if (!$isLocked && $boqItems !== [] && Auth::can('orders.edit')): ?>
            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/reprice')) ?>" style="margin:0;">
                <?= Security::csrfField() ?>
                <button type="submit" class="btn btn-secondary btn-sm">إعادة تسعير (<?= Security::e(CatalogRepository::detectPriceYear($order)) ?>)</button>
            </form>
        <?php endif; ?>
        <?php $bySource = BoqRepository::unverifiedBySource($boqItems); // batch 29 / M5: only lines with a real source are confirmed ?>
        <?php if (!$isLocked && $bySource['with'] !== [] && Auth::can('orders.verify')): ?>
            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/verify-all')) ?>" style="margin:0;">
                <?= Security::csrfField() ?>
                <button type="submit" class="btn btn-primary btn-sm">أكّد <?= Security::e(count($bySource['with'])) ?> سطر بمصدر</button>
            </form>
        <?php endif; ?>
        <?php foreach (['rules' => BoqRepository::RULES_REVIEW_NOTE, 'infer' => BoqRepository::AUTO_INFER_NOTE, 'without' => BoqRepository::NEEDS_SOURCE_NOTE] as $bsKey => $bsNote): // review M5 ?>
            <?php if (!$isLocked && $bySource[$bsKey] !== []): ?>
                <span class="badge badge-review" title="<?= Security::e(implode('، ', array_map(static fn(array $b): string => (string)$b['item_code'], $bySource[$bsKey]))) ?>"><?= Security::e(count($bySource[$bsKey])) ?> سطر <?= Security::e($bsNote) ?></span>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if (!$isLocked && ($autoSourceIds ?? []) !== [] && Auth::can('orders.verify')): // review M3: undo the engine's own confirmations ?>
            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/auto-source-revert')) ?>" style="margin:0;">
                <?= Security::csrfField() ?>
                <button type="submit" class="btn btn-secondary btn-sm" title="السطور اللي النظام أكّدها لوحده من مستندها ترجع تستنى مراجعتك">رجّع غير مؤكد (<?= Security::e(count($autoSourceIds)) ?>)</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($isLocked): ?>
    <div class="alert alert-info" style="display:flex; justify-content:space-between; align-items:center; gap:0.75rem; flex-wrap:wrap;">
        <span>هذه النسخة (v<?= Security::e($versionNo) ?>) <strong>معتمدة ومقفلة</strong>. لفتح إصدار جديد:</span>
        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/new-version')) ?>" style="display:flex; gap:0.4rem; margin:0; flex-wrap:wrap;">
            <?= Security::csrfField() ?>
            <input class="input" type="text" name="reason" placeholder="سبب فتح الإصدار الجديد..." style="width:220px; padding:0.38rem 0.65rem;">
            <button type="submit" class="btn btn-primary btn-sm">إنشاء إصدار v<?= Security::e($versionNo + 1) ?></button>
        </form>
    </div>
<?php elseif (Auth::can('orders.edit')): ?>
    <details class="sub-card rn040-add-fold" style="margin-bottom:0.85rem;">
        <summary style="cursor:pointer; font-weight:700; color:var(--brand);">+ إضافة بند جديد من الكتالوج</summary>
        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/add')) ?>" style="margin-top:0.75rem;">
            <?= Security::csrfField() ?>
            <div class="form-grid">
                <div class="form-group full">
                    <label class="form-label" for="catalog_search_box">بحث سريع في كتالوج العقد الموحد</label>
                    <input class="input" type="search" id="catalog_search_box" placeholder="اكتب كود البند مثل 301010213 أو كلمة مثل حفر / كابل / بلاط..." autocomplete="off">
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
                    <input class="input" type="text" inputmode="decimal" id="boq_qty" name="quantity" dir="ltr" value="1" required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="boq_notes">ملاحظات البند</label>
                    <input class="input" type="text" id="boq_notes" name="notes" placeholder="اختياري...">
                </div>
                <div class="form-group">
                    <label class="form-label">سعر المقاول (اختياري)</label>
                    <input class="input" type="text" inputmode="decimal" name="contractor_unit_price" dir="ltr" placeholder="تلقائي من الكتالوج">
                </div>
                <div class="form-group">
                    <label class="form-label">سعر الاستشاري (اختياري)</label>
                    <input class="input" type="text" inputmode="decimal" name="consultant_unit_price" dir="ltr" placeholder="تلقائي من الكتالوج">
                </div>
                <div class="form-group full" data-milling-evidence>
                    <label class="form-label" for="milling_doc_id">للبند 306010006 بس (كشط مقاولي الأمانة / الهيئة الملكية / جهة أخرى): مستند الإثبات + المقاطع</label>
                    <div style="display:flex; gap:0.5rem;">
                        <select class="select" id="milling_doc_id" name="milling_doc_id" style="flex:1;">
                            <option value="0">— المستند اللي يثبت إن الجهة دي نفّذت الكشط —</option>
                            <?php foreach (($documents ?? []) as $md): ?>
                                <option value="<?= Security::e((int)$md['id']) ?>">#<?= Security::e((int)$md['id']) ?> — <?= Security::e((string)($md['original_name'] ?? '')) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input class="input" type="text" name="milling_row_ids" dir="ltr" placeholder="أرقام صفوف الحفر: 12,13" style="width:180px;">
                    </div>
                    <div class="form-hint">الحساب الآلي ما بيطلعش 306010006 أبداً؛ المقاطع دي ما بيتحسبلهاش 306010004 / 306010005 (من غير ازدواج).</div>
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
                <button type="submit" class="btn btn-primary btn-sm">+ إضافة بند</button>
            </div>
        </form>
    </details>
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
    <?php require dirname(__DIR__) . '/partials/frame_markers.php'; // RN061-4 lives exactly here (no frame header on an empty BOQ) ?>
    <div class="empty-state" style="padding:1.75rem;">
        <h3>لا توجد بنود في بيان الأعمال بعد</h3>
        <p>أضف البنود من «+ إضافة بند جديد» أعلاه أو جهّز المقايسة من تبويب «المراجعة».</p>
    </div>
<?php else: ?>
    <div id="boq-archive-notice" class="alert alert-info" role="status" style="display:none; margin-bottom:0.6rem;"></div>
    <div class="no-print" style="display:flex; gap:0.5rem; align-items:center; flex-wrap:wrap; margin-bottom:0.55rem;">
        <input class="input" type="search" id="boq-live-filter" placeholder="تصفية فورية للمقايسة (رقم البند أو الوصف)..." style="flex:1 1 260px;">
        <?php
        // decision D4 (panel 13a): the lines out of the totals are listed apart (below the table), the table and its totals
        // are the counted lines only; the unreviewed lines (auto_extracted) are counted with their value
        $boqCounted = CalculationEngine::countedItems($boqItems);
        $boqExcluded = array_values(array_filter($boqItems, static fn(array $i): bool => CalculationEngine::isExcludedFromTotal($i)));
        ?>
        <?php if ((int)($finSummary['unverified_count'] ?? 0) > 0): ?>
            <span class="badge badge-review" data-unreviewed-summary>غير مراجَع: <span class="num"><?= Security::e((int)$finSummary['unverified_count']) ?></span> سطر بقيمة <span class="num"><?= Security::e(number_format((float)($finSummary['unverified_contractor'] ?? 0), 2)) ?></span> ر.س</span>
        <?php endif; ?>
        <span class="form-hint" id="boq-filter-count">إجمالي البنود: <strong class="num"><?= Security::e(count($boqCounted)) ?></strong> · <span class="badge badge-neutral"><?= Security::e($boqYearLabel) ?></span></span>
    </div>

    <?php
    $frameTitle = 'المقايسة الفعلية — موازنة الاعمال';
    $frameTypeLabel = 'موازنة الأعمال';
    require dirname(__DIR__) . '/partials/frame_header.php';
    ?>

    <div class="table-wrap">
        <table class="rn061-frame-table" id="boq-main-table">
            <thead>
                <tr>
                    <th style="width:42px;">م<br>S/N</th>
                    <th style="width:96px;">البند</th>
                    <th>الوصف<br>DESCRIPTION</th>
                    <th style="width:108px;">الكمية المنفذة<br>QUANTITY</th>
                    <th style="width:56px;">الوحدة<br>UNIT</th>
                    <th style="width:86px;">سعر الوحدة<br>UNIT COST</th>
                    <th style="width:92px;">سعر الوحدة<br>للاستشاري</th>
                    <th style="width:116px;">سعر مقاول العقد<br>الموحد</th>
                    <th style="width:104px;">سعر الاستشاري</th>
                    <?php if (!$isLocked): ?><th class="no-print" style="width:34px;"></th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($boqCounted as $bIdx => $bi): ?>
                    <?php
                    $bid = (int)$bi['id'];
                    $itemCode = trim((string)$bi['item_code']);
                    $provId = 'prov-' . $bid;
                    $matchMeta = Helpers::boqMatchMeta($bi);
                    $srcTag = match ((string)$bi['source']) {
                        'rules'      => 'قاعدة',
                        'calc_excel' => 'حصر',
                        'sap'        => 'SAP',
                        'ocr'        => 'مستند مرفق', // batch 28b: a plain name, not «OCR» (the row names no document: never «كروكي» by guess)
                        default      => 'يدوي',
                    };
                    $vState = (string)($bi['verification_state'] ?? 'user_reviewed');
                    $provText = (string)($bi['notes'] ?: ($bi['source_ref'] ?? ('المصدر: ' . $srcTag)));
                    // batch 28b: the employee reads the plain source / formula; the raw note + source_ref for the owner only
                    $provPlain = Helpers::plain($provText);
                    $cellMark = $rn061Markers['boq_cells'][$itemCode] ?? null;
                    $markCls = $cellMark ? ('rn061-cell-' . $cellMark['tone']) : '';
                    ?>
                    <tr class="boq-editable-row <?= $vState === 'auto_extracted' ? 'is-unverified' : '' ?>"
                        tabindex="0"
                        data-id="<?= Security::e($bid) ?>"
                        data-code="<?= Security::e($itemCode) ?>"
                        data-qty="<?= Security::e((string)$bi['quantity']) ?>"
                        data-cprice="<?= Security::e((string)($bi['contractor_unit_price'] ?? '')) ?>"
                        data-sprice="<?= Security::e((string)($bi['consultant_unit_price'] ?? '')) ?>"
                        data-notes="<?= Security::e((string)($bi['notes'] ?? '')) ?>"
                        data-vstate="<?= Security::e($vState) ?>"
                        data-prov-id="<?= Security::e($provId) ?>">
                        <td class="num" style="text-align:center;"><?= Security::e($bIdx + 1) ?></td>
                        <td class="num" style="text-align:center; font-weight:700;">
                            <?= Security::e($itemCode) ?>
                            <?php if (($bi['price_source'] ?? 'contract') === 'external_supplier'): ?>
                                <span class="badge badge-review no-print" style="font-size:0.64rem; display:block; margin-top:2px;">مورد خارجي</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= Security::e((string)$bi['description']) ?>
                            <span class="boq-src-tag no-print" data-toggle-prov="<?= Security::e($provId) ?>" title="<?= Security::e($provPlain) ?>" style="margin-right:0.35rem; font-size:0.68rem;">
                                <?= Security::e($srcTag) ?>
                            </span>
                            <?php if ($vState === 'auto_extracted'): ?>
                                <span class="badge badge-review no-print" style="font-size:0.66rem;" title="بانتظار التأكيد البشري" data-unreviewed>غير مراجَع</span>
                            <?php endif; ?>
                            <?php if ($matchMeta['label'] !== 'تطابق كامل'): ?>
                                <span class="badge <?= Security::e($matchMeta['class']) ?> no-print" style="font-size:0.66rem;"><?= Security::e($matchMeta['label']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="boq-qty-cell num <?= Security::e($markCls) ?>" style="text-align:center;" title="<?= $isLocked ? '' : 'اضغط لتعديل الكمية المنفذة (Enter حفظ · Esc إلغاء)' ?>">
                            <span class="boq-qty-display"><strong><?= Security::e(number_format((float)$bi['quantity'], 2)) ?></strong></span>
                            <?php if ($cellMark !== null): ?>
                                <span class="rn061-cell-note"><?= Security::e($cellMark['text']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:center;"><?= Security::e((string)$bi['unit']) ?></td>
                        <td class="num" style="text-align:center;">
                            <?= $bi['contractor_unit_price'] !== null ? Security::e(number_format((float)$bi['contractor_unit_price'], 2)) : '<span class="badge badge-error">NULL</span>' ?>
                        </td>
                        <td class="num" style="text-align:center;">
                            <?= $bi['consultant_unit_price'] !== null ? Security::e(number_format((float)$bi['consultant_unit_price'], 2)) : '—' ?>
                        </td>
                        <td class="num <?= Security::e($markCls) ?>" style="text-align:center;"><strong><?= Security::e(number_format((float)$bi['contractor_line_total'], 2)) ?></strong></td>
                        <td class="num" style="text-align:center;"><strong><?= Security::e(number_format((float)$bi['consultant_line_total'], 2)) ?></strong></td>
                        <?php if (!$isLocked): ?>
                            <td class="no-print" style="text-align:center;">
                                <a href="javascript:void(0)" class="boq-row-menu" data-row-menu="<?= Security::e($bid) ?>" title="إجراءات السطر" aria-label="إجراءات السطر">⋯</a>
                            </td>
                        <?php endif; ?>
                    </tr>
                    <tr id="<?= Security::e($provId) ?>" class="provenance-row no-print" style="display:none;">
                        <td colspan="<?= $isLocked ? '9' : '10' ?>" class="form-hint" style="background:#F8FAFC;">
                            <strong>المصدر والمعادلة (<?= Security::e($srcTag) ?>):</strong> <?= Security::e($provPlain) ?>
                            <?= Helpers::techDetails(['الملاحظة الأصلية' => (string)($bi['notes'] ?? ''), 'مرجع المصدر' => (string)($bi['source_ref'] ?? ''), 'المصدر' => (string)$bi['source']]) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="7" style="text-align:center;">الاجمالي (قبل الضريبة)</td>
                    <td class="num" style="text-align:center;"><strong><?= Security::e(number_format($contractorTotal, 2)) ?></strong></td>
                    <td class="num" style="text-align:center;"><strong><?= Security::e(number_format($consultantTotal, 2)) ?></strong></td>
                    <?php if (!$isLocked): ?><td class="no-print"></td><?php endif; ?>
                </tr>
                <tr>
                    <td colspan="7" style="text-align:center; font-size:0.8rem; font-weight:600;">
                        الخصم: <?= Security::e(Helpers::formatMoney($finSummary['deduction_amount'] ?? 0)) ?>
                        · ضريبة القيمة المضافة (<?= Security::e((string)($finSummary['vat_rate'] ?? 15)) ?>%): <?= Security::e(Helpers::formatMoney($finSummary['vat_amount'] ?? 0)) ?>
                    </td>
                    <td colspan="<?= $isLocked ? '2' : '3' ?>" class="num" style="text-align:center;">
                        <strong>الإجمالي الشامل: <?= Security::e(number_format((float)($finSummary['contractor_grand_total'] ?? 0), 2)) ?> ر.س</strong>
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>

    <?php if ($boqExcluded !== []): ?>
        <div class="sub-card no-print" id="boq-excluded-panel" style="margin:0.6rem 0;">
            <strong>سطور برّه الإجمالي (<?= Security::e(count($boqExcluded)) ?>) — بقيمة <span class="num"><?= Security::e(number_format((float)($finSummary['excluded_contractor'] ?? 0), 2)) ?></span> ر.س مقاول</strong>
            <div class="form-hint">مش داخلة في الإجمالي ولا في الطباعة. «+» يرجّع السطر للإجمالي.</div>
            <table class="rn061-frame-table" style="margin-top:0.4rem;">
                <tbody>
                <?php foreach ($boqExcluded as $bx): ?>
                    <tr data-excluded-id="<?= Security::e((int)$bx['id']) ?>">
                        <td class="num" style="text-align:center;"><?= Security::e((string)$bx['item_code']) ?></td>
                        <td><?= Security::e((string)$bx['description']) ?> <span class="badge badge-review" style="font-size:0.66rem;"><?= Security::e((string)$bx[CalculationEngine::EXCLUDED_COLUMN]) ?></span></td>
                        <td class="num" style="text-align:center;"><?= Security::e(number_format((float)$bx['quantity'], 2)) ?> <?= Security::e((string)$bx['unit']) ?></td>
                        <td class="num" style="text-align:center;"><?= Security::e(number_format((float)$bx['contractor_line_total'], 2)) ?></td>
                        <td style="text-align:center;">
                            <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/' . (int)$bx['id'] . '/count-again')) ?>" style="margin:0;">
                                    <?= Security::csrfField() ?>
                                    <button type="submit" class="btn btn-secondary btn-sm" title="رجّع السطر للإجمالي">+</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <?php require dirname(__DIR__) . '/partials/frame_footer.php'; ?>

    <!-- Single Shared Hidden Forms + Tiny Row Popover (ZERO per-row buttons!) -->
    <?php if (!$isLocked): ?>
        <form id="boq-shared-update-form" method="post" action="" style="display:none;">
            <?= Security::csrfField() ?>
            <input type="hidden" name="quantity" id="bsu-qty">
            <input type="hidden" name="contractor_unit_price" id="bsu-cprice">
            <input type="hidden" name="consultant_unit_price" id="bsu-sprice">
            <input type="hidden" name="notes" id="bsu-notes">
        </form>
        <form id="boq-shared-archive-form" method="post" action="" data-archive-ready="<?= Auth::can('orders.edit') ? '1' : '0' ?>" style="display:none;">
            <?= Security::csrfField() ?>
            <input type="hidden" name="reason" id="bsa-reason">
        </form>
        <form id="boq-shared-verify-form" method="post" action="" style="display:none;">
            <?= Security::csrfField() ?>
        </form>

        <div id="boq-row-popover" class="boq-popover" role="menu" style="display:none;">
            <a href="javascript:void(0)" class="boq-pop-item" id="bpop-edit">تعديل الكمية (Enter)</a>
            <?php if (Auth::can('orders.verify')): ?>
                <a href="javascript:void(0)" class="boq-pop-item" id="bpop-verify" style="display:none; color:var(--brand); font-weight:700;">تأكيد البند ✓</a>
            <?php endif; ?>
            <a href="javascript:void(0)" class="boq-pop-item" id="bpop-prov">عرض المصدر والمعادلة</a>
            <a href="javascript:void(0)" class="boq-pop-item" id="bpop-del" aria-disabled="true" style="color:var(--text-muted); opacity:0.8;" title="الحذف مقفول لحين تفعيل مسار الأرشفة مع السبب">حذف / أرشفة البند <span class="badge badge-neutral" style="font-size:0.66rem; margin-right:0.25rem;">قريباً</span></a>
        </div>
    <?php endif; ?>

    <script>
    (function () {
        var inp = document.getElementById('boq-live-filter');
        var tbl = document.getElementById('boq-main-table');
        var cnt = document.getElementById('boq-filter-count');
        var isLocked = <?= $isLocked ? 'true' : 'false' ?>;
        var baseBoqUrl = <?= json_encode(Helpers::url('/orders/' . $orderId . '/boq/'), JSON_UNESCAPED_SLASHES) ?>;

        if (inp && tbl) {
            inp.addEventListener('input', function () {
                var q = inp.value.trim().toLowerCase();
                var rows = tbl.querySelectorAll('tbody tr.boq-editable-row');
                var visible = 0;
                rows.forEach(function (tr) {
                    var txt = (tr.textContent || '').toLowerCase();
                    var show = (q === '' || txt.indexOf(q) !== -1);
                    tr.style.display = show ? '' : 'none';
                    var pid = tr.getAttribute('data-prov-id');
                    var pr = pid ? document.getElementById(pid) : null;
                    if (pr && !show) pr.style.display = 'none';
                    if (show) visible++;
                });
                if (cnt) cnt.innerHTML = 'البنود الظاهرة: <strong class="num">' + visible + '</strong>';
            });
        }

        // Toggle provenance line when clicking the quiet source tag
        document.querySelectorAll('[data-toggle-prov]').forEach(function (tag) {
            tag.addEventListener('click', function (e) {
                e.stopPropagation();
                var pr = document.getElementById(tag.getAttribute('data-toggle-prov'));
                if (pr) pr.style.display = (pr.style.display === 'none' ? 'table-row' : 'none');
            });
        });

        if (isLocked || !tbl) return;

        var updForm = document.getElementById('boq-shared-update-form');
        var arcForm = document.getElementById('boq-shared-archive-form');
        var verForm = document.getElementById('boq-shared-verify-form');
        var arcNotice = document.getElementById('boq-archive-notice');
        var archiveEndpointReady = (arcForm && arcForm.getAttribute('data-archive-ready') === '1');
        var pop     = document.getElementById('boq-row-popover');
        var activeEditRow = null;
        var activeMenuRow = null;

        function cancelInlineEdit() {
            if (!activeEditRow) return;
            var cell = activeEditRow.querySelector('.boq-qty-cell');
            if (cell) {
                cell.innerHTML = '<span class="boq-qty-display"><strong>' + activeEditRow.getAttribute('data-qty') + '</strong></span>';
            }
            activeEditRow.classList.remove('is-editing');
            activeEditRow = null;
        }

        function startInlineEdit(tr) {
            if (!tr || tr === activeEditRow) return;
            cancelInlineEdit();
            closePopover();
            activeEditRow = tr;
            tr.classList.add('is-editing');
            var cell = tr.querySelector('.boq-qty-cell');
            if (!cell) return;
            var curQty = tr.getAttribute('data-qty') || '1';
            var ed = document.createElement('input');
            ed.type = 'text';
            ed.inputMode = 'decimal';
            ed.dir = 'ltr';
            ed.className = 'input input-compact num';
            ed.style.width = '82px';
            ed.value = curQty;
            ed.addEventListener('click', function (e) { e.stopPropagation(); });
            ed.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    cancelInlineEdit();
                } else if (e.key === 'Enter') {
                    e.preventDefault();
                    var val = ed.value.trim();
                    if (!val || parseFloat(val) <= 0) {
                        cancelInlineEdit();
                        return;
                    }
                    updForm.action = baseBoqUrl + tr.getAttribute('data-id') + '/update';
                    document.getElementById('bsu-qty').value = val;
                    document.getElementById('bsu-cprice').value = tr.getAttribute('data-cprice') || '0';
                    document.getElementById('bsu-sprice').value = tr.getAttribute('data-sprice') || '0';
                    document.getElementById('bsu-notes').value  = tr.getAttribute('data-notes') || '';
                    updForm.submit();
                }
            });
            cell.innerHTML = '';
            cell.appendChild(ed);
            ed.focus();
            ed.select();
        }

        function archiveRow(tr) {
            if (!tr) return;
            var code = tr.getAttribute('data-code') || '';
            if (!archiveEndpointReady) {
                if (arcNotice) {
                    arcNotice.textContent = 'قريباً — أرشفة/حذف البند (' + code + ') مقفولة حالياً لحين تفعيل مسار الأرشفة مع سطر السبب.';
                    arcNotice.style.display = 'block';
                    arcNotice.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }
                return;
            }
            // RN-043 §3: archive with mandatory reason (never hard-delete)
            var reason = prompt('أرشفة البند ' + code + ' من بيان الأعمال — اكتب سبب الأرشفة (إلزامي):', '');
            if (reason === null) return;
            reason = reason.trim();
            if (!reason) {
                if (arcNotice) {
                    arcNotice.textContent = 'يجب كتابة سبب الأرشفة قبل المتابعة.';
                    arcNotice.style.display = 'block';
                }
                return;
            }
            arcForm.action = baseBoqUrl + tr.getAttribute('data-id') + '/delete'; // RN-043 §3: the delete route archives (RowArchive + audit data.row_archived)
            document.getElementById('bsa-reason').value = reason;
            arcForm.submit();
        }

        function closePopover() {
            if (pop) pop.style.display = 'none';
            activeMenuRow = null;
        }

        tbl.querySelectorAll('tbody tr.boq-editable-row').forEach(function (tr) {
            tr.addEventListener('click', function (e) {
                if (e.target.closest('.boq-row-menu') || e.target.closest('[data-toggle-prov]')) return;
                startInlineEdit(tr);
            });
            tr.addEventListener('keydown', function (e) {
                if (activeEditRow === tr) return;
                if (e.key === 'Enter') {
                    e.preventDefault();
                    startInlineEdit(tr);
                } else if (e.key === 'Delete') {
                    e.preventDefault();
                    archiveRow(tr);
                }
            });
        });

        tbl.querySelectorAll('.boq-row-menu').forEach(function (trigger) {
            trigger.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var tr = trigger.closest('tr.boq-editable-row');
                if (!tr || !pop) return;
                if (activeMenuRow === tr && pop.style.display === 'block') {
                    closePopover();
                    return;
                }
                activeMenuRow = tr;
                var bVer = document.getElementById('bpop-verify');
                if (bVer) {
                    bVer.style.display = (tr.getAttribute('data-vstate') === 'auto_extracted') ? 'block' : 'none';
                }
                var rect = trigger.getBoundingClientRect();
                pop.style.top  = (window.scrollY + rect.bottom + 4) + 'px';
                pop.style.left = Math.max(12, window.scrollX + rect.left) + 'px';
                pop.style.display = 'block';
            });
        });

        if (pop) {
            document.getElementById('bpop-edit').addEventListener('click', function () {
                var r = activeMenuRow; closePopover(); startInlineEdit(r);
            });
            var bVer = document.getElementById('bpop-verify');
            if (bVer) {
                bVer.addEventListener('click', function () {
                    if (!activeMenuRow) return;
                    verForm.action = baseBoqUrl + activeMenuRow.getAttribute('data-id') + '/verify';
                    verForm.submit();
                });
            }
            document.getElementById('bpop-prov').addEventListener('click', function () {
                if (!activeMenuRow) return;
                var pr = document.getElementById(activeMenuRow.getAttribute('data-prov-id'));
                if (pr) pr.style.display = (pr.style.display === 'none' ? 'table-row' : 'none');
                closePopover();
            });
            document.getElementById('bpop-del').addEventListener('click', function () {
                var r = activeMenuRow; closePopover(); archiveRow(r);
            });
            document.addEventListener('click', function (e) {
                if (!e.target.closest('#boq-row-popover') && !e.target.closest('.boq-row-menu')) {
                    closePopover();
                }
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') { closePopover(); cancelInlineEdit(); }
            });
        }
    })();
    </script>
<?php endif; ?>

    <?php
    // owner 2026-12-08: «شهادة المقايسة» merged here — only what the totals above do not already show: the OLAP row
    // (shown with an empty BOQ too, outside the items branch; status, assignment date, labour estimate; a missing field shows «—», never guessed) + the one certificate print
    $boqOlap = is_array($olapJob ?? null) ? $olapJob : null;
    $boqOlapStatus = $boqOlap !== null && trim((string)($boqOlap['wo_status'] ?? '')) !== '' ? (string)$boqOlap['wo_status'] : '—';
    $boqOlapAssign = $boqOlap !== null && !empty($boqOlap['delivered_to_contractor_at']) ? substr((string)$boqOlap['delivered_to_contractor_at'], 0, 10) : '—';
    $boqOlapLabor  = $boqOlap !== null && isset($boqOlap['labor_cost']) && $boqOlap['labor_cost'] !== null
        ? number_format((float)$boqOlap['labor_cost'], 2) . ' ر.س' : '—';
    ?>
    <div class="boq-olap-strip form-hint no-print" style="display:flex; gap:0.4rem 1.1rem; flex-wrap:wrap; align-items:center; margin:0.45rem 0;">
        <span>حالة الأمر في الموقف (أولاب): <strong><?= Security::e($boqOlapStatus) ?></strong></span>
        <span>تاريخ الإسناد (أولاب): <strong class="num"><?= Security::e($boqOlapAssign) ?></strong></span>
        <span>تقدير العمالة (أولاب): <strong class="num"><?= Security::e($boqOlapLabor) ?></strong></span>
        <?php
        // Phase 1: the gap to the OLAP labour estimate — a report only (never a quantity or a line)
        $boqOlapGap = $boqOlap !== null && isset($boqOlap['labor_cost']) && (float)$boqOlap['labor_cost'] > 0
            ? round((float)$boqOlap['labor_cost'] - (float)($order['contractor_total'] ?? 0), 2) : null;
        ?>
        <?php if ($boqOlapGap !== null): ?>
            <span data-olap-gap title="تقرير بس: تقدير أولاب − إجمالي المقاول"><?= $boqOlapGap >= 0 ? 'ناقص عن تقدير أولاب' : 'فوق تقدير أولاب' ?>: <strong class="num"><?= Security::e(number_format(abs($boqOlapGap), 2)) ?> ر.س</strong> (تقرير بس)</span>
        <?php endif; ?>
        <a class="action-link" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/certificate')) ?>" target="_blank" rel="noopener">طباعة الشهادة ↗</a>
    </div>
