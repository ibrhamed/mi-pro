<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\DocumentRepository;
use MiPro\Helpers;
use MiPro\LifecycleRepository;
use MiPro\MaterialCatalog;
use MiPro\Security;
use MiPro\TrenchCalcEngine;
?>
            <!-- ========================================================= -->
            <!-- FRAME 2 (RN-061): قائمة المواد (Material List) - موازنة المواد -->
            <!-- ========================================================= -->
            <?php
            $frameMatRows = $materials !== [] ? $materials : $sapMatched;
            $frameTitle = 'قائمة المواد (Material List) - موازنة المواد';
            $frameTypeLabel = 'موازنة المواد';
            require dirname(__DIR__) . '/partials/frame_header.php';
            ?>

            <?php
            // owner 2026-12-09: «كمية المستودع» is shown / hidden by its own button (hidden by default, remembered per user in
            // this browser); when hidden it is not printed either — the final copy has «الفعلية (UDS)» + «المنفذة» + الفارق
            $matIssuedKey = 'mipro.materials.showIssued.u' . (int)(Auth::user()['id'] ?? 0);
            ?>
            <style>
                #rn061-materials-table:not(.rn061-show-issued) .rn061-col-issued { display: none; }
            </style>
            <?php $matMissingSrc = \MiPro\MaterialScreenFill::missingSource($materials); // D-02D: a missing input, not a number ?>
            <?php $matStatement = \MiPro\MaterialScreenFill::statementCodes($ocrResults ?? []); // why an ISSUED cell is empty (tooltip only) ?>
            <?php if ($matMissingSrc !== []): ?>
                <div class="alert alert-error" id="mat-missing-doc" style="margin:0 0 0.5rem;">
                    <strong><?= Security::e(\MiPro\MaterialScreenFill::MISSING_DOC_TITLE) ?></strong> — المواد <?= Security::e(implode('، ', $matMissingSrc)) ?>
                    من غير «الكمية الفعلية» ولا «المستخدم بالموقع».
                </div>
            <?php endif; ?>
            <div class="no-print" style="margin:0 0 0.4rem;">
                <button type="button" class="btn btn-secondary btn-sm" id="rn061-issued-toggle" data-key="<?= Security::e($matIssuedKey) ?>"
                    data-show-label="+ كمية المستودع" data-hide-label="إخفاء كمية المستودع" aria-controls="rn061-materials-table">+ كمية المستودع</button>
            </div>
            <div class="table-wrap">
                <table class="rn061-frame-table" id="rn061-materials-table">
                    <thead>
                        <tr>
                            <th style="width:42px;">م<br>S/N</th>
                            <th style="width:96px;">كود المادة<br>ITEM NO.</th>
                            <th style="width:104px;">كود المجموعة<br>GROUP CODE</th>
                            <th>الوصف<br>DESCRIPTION</th>
                            <th style="width:68px;">الوحدة<br>UNIT</th>
                            <th style="width:92px;">الكمية المخططة<br>PLANNED</th>
                            <th style="width:92px;" class="rn061-col-issued">كمية المستودع<br>ISSUED</th>
                            <th style="width:96px;">الكمية المنفذة<br>EXEC.</th>
                            <th style="width:110px;" title="<?= Security::e(\MiPro\SmartSuggestionEngine::VAR_TOOLTIP) ?>">الفارق<br>VAR.</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($frameMatRows === []): ?>
                            <tr>
                                <td colspan="9" style="text-align:center; padding:1.4rem; color:#64748B;">لا توجد مواد مسجّلة لهذا الأمر بعد.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($frameMatRows as $mIdx => $mat): ?>
                                <?php
                                $mCode   = trim((string)($mat['material_code'] ?? ''));
                                // group code from the owner's materials catalog by material code (never from the description);
                                // AG-5: the unit from the ONE resolver (the SAP document's unit, else the catalog) — same as the tables below
                                $cat      = MaterialCatalog::lookup($mCode);
                                $dispUnit = MaterialCatalog::unitOf($mat);
                                $grpCode  = $cat['group_code'] ?? '—';
                                // owner 2026-12-09: PLANNED = the UDS «الكمية الفعلية»; ISSUED = the warehouse «المستخدم بالموقع»;
                                // EXEC = the surveyed BOQ quantity through the material keys (SmartSuggestionEngine::withMaterialExec —
                                // never SAP net_qty, never a guess: no / ambiguous key = «—» with the reason); VAR = EXEC − PLANNED
                                $planned = isset($mat['planned_qty']) && $mat['planned_qty'] !== null && $mat['planned_qty'] !== '' ? (float)$mat['planned_qty'] : null;
                                // ISSUED = the warehouse «المستخدم بالموقع» only — no statement = empty «—» (never the UDS «المصروفة»)
                                $issuedEmpty = \MiPro\MaterialScreenFill::issuedEmpty($mat);
                                $issued  = !$issuedEmpty && isset($mat['disbursed_qty']) && $mat['disbursed_qty'] !== null && $mat['disbursed_qty'] !== '' ? (float)$mat['disbursed_qty'] : null;
                                $execVal = isset($mat['exec_qty']) && $mat['exec_qty'] !== null && $mat['exec_qty'] !== '' ? (float)$mat['exec_qty'] : null;
                                $execHint = (string)($mat['exec_hint'] ?? '');
                                $varRes  = \MiPro\SmartSuggestionEngine::materialVariance($execVal, $planned, $dispUnit);
                                $varVal  = $varRes['value'] ?? null;
                                $varCls  = $varVal === null ? 'rn061-var-zero' : ($varVal > 0 ? 'rn061-var-pos' : ($varVal < 0 ? 'rn061-var-neg' : 'rn061-var-zero'));
                                $mMark   = $rn061Markers['mat_cells'][$mCode] ?? null;
                                $mMarkCls = $mMark ? ('rn061-cell-' . $mMark['tone']) : '';
                                ?>
                                <?php
                                // owner 2026-12-09 («رجع النموذج زي الاول وفيه الكميات فقط»): every quantity cell holds a number or
                                // «—» only; why a cell is empty / where it comes from is the cell's tooltip (title), never text in it
                                $issuedTip = $issued !== null ? 'من بيان المستودع (المستخدم بالموقع) — للقراءة فقط'
                                    : \MiPro\MaterialScreenFill::issuedEmptyReason($mCode, $matStatement);
                                $execTip = trim($execHint . ($mMark !== null ? ($execHint !== '' ? ' · ' : '') . $mMark['text'] : ''));
                                ?>
                                <tr>
                                    <td class="num" style="text-align:center;"><?= Security::e($mIdx + 1) ?></td>
                                    <td class="num" style="text-align:center; font-weight:700;"><?= Security::e(Helpers::formatMaterialCode($mCode)) ?></td>
                                    <td class="num<?= $cat === null ? ' rn061-cell-blue' : '' ?>" style="text-align:center; color:#475569;"<?= $cat === null ? ' title="' . Security::e(MaterialCatalog::NOT_FOUND_NOTE) . '"' : '' ?>><?= Security::e($grpCode) ?></td>
                                    <td style="text-align:left; direction:ltr;"><?= Security::e(MaterialCatalog::descriptionOf($mat)) ?></td>
                                    <td class="<?= $cat === null ? 'rn061-cell-blue' : '' ?>" style="text-align:center;"><?= Security::e($dispUnit) ?></td>
                                    <td class="num" style="text-align:center;"<?= $planned === null ? ' title="مفيش «الكمية الفعلية» مقروءة من موازنة مواد UDS"' : '' ?>><?= $planned !== null ? Security::e(number_format($planned, 2)) : '—' ?></td>
                                    <td class="num rn061-col-issued" style="text-align:center; background:#F8FAFC;" title="<?= Security::e($issuedTip) ?>"><?= $issued !== null ? Security::e(number_format($issued, 2)) : '—' ?></td>
                                    <td class="num <?= Security::e($mMarkCls) ?>" style="text-align:center;" title="<?= Security::e($execTip) ?>"><?php if ($execVal !== null): ?><strong><?= Security::e(number_format($execVal, 2)) ?></strong><?php else: ?>—<?php endif; ?></td>
                                    <td class="num <?= Security::e($varCls) ?>">
                                        <?= $varRes !== null ? Security::e($varRes['text']) : '—' ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <p class="form-hint" id="rn061-materials-sources" style="margin:0.3rem 0 0; font-size:0.72rem;">
                المخططة = «الكمية الفعلية» (موازنة مواد UDS) · كمية المستودع = «المستخدم بالموقع» (بيان المستودع) · المنفذة = الحصر · الفارق = المنفذة − المخططة. «—» = مفيش قيمة في المصدر (مرّر الماوس على الخانة لمعرفة السبب).
            </p>

            <script>
            (function () {
                var btn = document.getElementById('rn061-issued-toggle');
                var tbl = document.getElementById('rn061-materials-table');
                if (!btn || !tbl) return;
                var key = btn.getAttribute('data-key');
                function show(on) {
                    tbl.classList.toggle('rn061-show-issued', on);
                    btn.textContent = on ? btn.getAttribute('data-hide-label') : btn.getAttribute('data-show-label');
                    btn.setAttribute('aria-pressed', on ? 'true' : 'false');
                    // the print / Excel links carry the choice: «كمية المستودع» is printed only when it is shown here
                    document.querySelectorAll('a[data-issued-aware]').forEach(function (a) {
                        var u = new URL(a.href, location.href);
                        if (on) { u.searchParams.set('issued', '1'); } else { u.searchParams.delete('issued'); }
                        a.href = u.pathname + u.search;
                    });
                }
                var on = false;
                try { on = localStorage.getItem(key) === '1'; } catch (e) {}
                show(on);
                btn.addEventListener('click', function () {
                    on = !tbl.classList.contains('rn061-show-issued');
                    try { localStorage.setItem(key, on ? '1' : '0'); } catch (e) {}
                    show(on);
                });
            })();
            </script>

            <?php require dirname(__DIR__) . '/partials/frame_footer.php'; ?>

            <details class="sub-card no-print" style="margin-top:0.85rem;">
                <summary style="cursor:pointer; font-weight:700; color:var(--brand);">إضافة مادة أو مراجعة المقترحات العكسية (<?= Security::e(count($reverseMatSuggestions) + count($returnMatSuggestions)) ?>)</summary>
                <div style="margin-top:0.75rem;">

            <?php
            // RN-027 بند 2: before the materials-settlement stage the material balance is information here only
            $materialInfo = array_values(array_filter($warnings ?? [], static fn(array $w): bool => ($w['severity'] ?? '') === 'info'
                && in_array((string)($w['rule_code'] ?? ''), \MiPro\RulesEngine::MATERIAL_INFO_CODES, true)));
            ?>
            <?php if ($materialInfo !== []): ?>
                <div class="sub-card materials-info" style="border-right:4px solid var(--border); margin-bottom:1rem;">
                    <h3 class="card-title" style="margin-bottom:0.35rem;">معلومة — تسوية المواد بعد اعتماد تعديل المقايسة</h3>
                    <?php foreach ($materialInfo as $mi): ?>
                        <p class="form-hint" style="margin:0.2rem 0;"><span class="badge badge-neutral"><?= Security::e((string)$mi['rule_code']) ?> · معلومة</span> <?= Security::e((string)$mi['message']) ?></p>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($reverseMatSuggestions !== []): ?>
                <div class="sub-card" style="border-right:4px solid var(--brand); margin-bottom:1rem;">
                    <h3 class="card-title" style="margin-bottom:0.35rem;">مواد SAP مقترحة عكسياً من بنود بيان الأعمال (<?= Security::e(count($reverseMatSuggestions)) ?>)</h3>
                    <p class="form-hint" style="margin:0 0 0.65rem;">رصد النظام بنود أعمال في المقايسة دون مواد SAP مطابقة لها في كشف المواد — اضغط «+ إضافة للمواد» لتسجيلها ومراجعة الصافي مع المستودع. الدرجة: «جاهز» = ربط مؤكد والكمية = كمية البند · «بضغطة» = مرشح واحد محتاج تأكيدك · «سؤال» = أكتر من مادة، اسأل المهندس (من غير تخمين).</p>
                    <div class="table-wrap">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>الدرجة</th>
                                    <th>كود المادة (SAP)</th>
                                    <th>البند المقابل</th>
                                    <th>الوصف</th>
                                    <th>الكمية المتوقعة</th>
                                    <th>إجراء</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($reverseMatSuggestions as $rm): ?>
                                    <?php $rmLevel = (string)($rm['level'] ?? 'click'); ?>
                                    <tr>
                                        <td><span class="badge <?= $rmLevel === 'ready' ? 'badge-approved' : ($rmLevel === 'question' ? 'badge-review' : 'badge-neutral') ?>"><?= Security::e((string)($rm['level_label'] ?? $rmLevel)) ?></span></td>
                                        <td><span class="code"><?= Security::e($rm['material_code'] !== '' ? Helpers::formatMaterialCode((string)$rm['material_code']) : implode(' / ', array_map(static fn($c): string => Helpers::formatMaterialCode((string)$c), $rm['candidates'] ?? []))) ?></span></td>
                                        <td><span class="code"><?= Security::e((string)$rm['boq_code']) ?></span></td>
                                        <td><?= Security::e((string)$rm['label']) ?>
                                            <?php if (($rm['reason'] ?? '') !== '' || ($rm['source'] ?? '') !== ''): ?>
                                                <div class="form-hint" style="margin:0.2rem 0 0;"><?= Security::e((string)($rm['reason'] ?? '')) ?><?= ($rm['source'] ?? '') !== '' ? ' — المصدر: ' . Security::e((string)$rm['source']) : '' ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="num"><strong><?= Security::e((string)$rm['expected_qty']) ?></strong></td>
                                        <td>
                                            <?php if ($rmLevel === 'question'): ?>
                                            <span class="form-hint">سؤال للمهندس: أي مادة اتصرفت؟</span>
                                            <?php else: ?>
                                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/materials/add')) ?>" style="margin:0;">
                                                <?= Security::csrfField() ?>
                                                <input type="hidden" name="material_code" value="<?= Security::e((string)$rm['material_code']) ?>">
                                                <input type="hidden" name="description" value="<?= Security::e((string)$rm['label']) ?>">
                                                <input type="hidden" name="unit" value="<?= Security::e(MaterialCatalog::unitOf(['material_code' => (string)$rm['material_code'], 'unit' => str_starts_with((string)$rm['boq_code'], '304') ? 'M' : 'KIT'])) ?>">
                                                <input type="hidden" name="disbursed_qty" value="<?= Security::e((string)$rm['expected_qty']) ?>">
                                                <input type="hidden" name="returned_qty" value="0">
                                                <input type="hidden" name="unit_cost" value="0">
                                                <input type="hidden" name="notes" value="مقترح عكسي من بند <?= Security::e((string)$rm['boq_code']) ?> — راجع صافي المستودع">
                                                <button type="submit" class="btn btn-secondary btn-sm">+ إضافة للمواد</button>
                                            </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($returnMatSuggestions !== []): ?>
                <div class="sub-card" style="border-right:4px solid #d97706; margin-bottom:1rem;">
                    <h3 class="card-title" style="margin-bottom:0.35rem; color:#92400e;">مرتجعات مستودع مقترحة (S-12 / V-31 — <?= Security::e(count($returnMatSuggestions)) ?>)</h3>
                    <p class="form-hint" style="margin:0 0 0.65rem;">الكمية المصروفة تفوق المنفذ في بيان الأعمال دون تسجيل مرتجع — راجع سند الإرجاع للمستودع قبل تسليم نموذج 155.</p>
                    <div class="table-wrap">
                        <table class="table">
                            <thead><tr><th>كود المادة</th><th>الوصف</th><th>المصروف</th><th>المنفذ</th><th>المرتجع المقترح</th><th>السبب</th></tr></thead>
                            <tbody>
                                <?php foreach ($returnMatSuggestions as $retS): ?>
                                    <tr>
                                        <td><span class="code"><?= Security::e(Helpers::formatMaterialCode((string)$retS['material_code'])) ?></span></td>
                                        <td><?= Security::e(MaterialCatalog::descriptionOf($retS)) ?></td>
                                        <td class="num"><?= Security::e((string)$retS['disbursed_qty']) ?></td>
                                        <td class="num"><?= Security::e((string)$retS['executed_qty']) ?></td>
                                        <td class="num"><strong><?= Security::e((string)$retS['suggested_return_qty']) ?></strong></td>
                                        <td class="form-hint"><?= Security::e((string)$retS['reason']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>

            <form class="sub-card" method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/materials/add')) ?>">
                <?= Security::csrfField() ?>
                <div class="form-group" style="margin-bottom:0.75rem;">
                    <label class="form-label" for="mat_search_box">بحث سريع في كتالوج مواد SEC (161 مادة مرجعية)</label>
                    <input class="input" type="search" id="mat_search_box" placeholder="ابحث بكود المادة مثل 908121003 أو الوصف مثل JOINT / ARRESTER / BASE..." autocomplete="off">
                    <select class="select" id="mat_picker" style="margin-top:0.4rem;">
                        <option value="">— اختر مادة لتعبئة الكود والوصف والوحدة والتكلفة تلقائياً —</option>
                    </select>
                </div>
                <div class="form-grid-4">
                    <div class="form-group">
                        <label class="form-label">رقم المادة (SAP) <span class="required">*</span></label>
                        <input class="input" type="text" id="mat_code_in" name="material_code" dir="ltr" placeholder="908121003" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">وصف المادة <span class="required">*</span></label>
                        <input class="input" type="text" id="mat_desc_in" name="description" placeholder="JOINT KIT / CABLE..." required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">الوحدة / المصروف</label>
                        <div style="display:flex; gap:0.4rem;">
                            <input class="input" type="text" id="mat_unit_in" name="unit" value="EA" style="width:80px;">
                            <input class="input" type="text" inputmode="decimal" step="0.001" min="0" name="disbursed_qty" dir="ltr" value="0" style="flex:1;">
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">المرتجع / التكلفة</label>
                        <div style="display:flex; gap:0.4rem;">
                            <input class="input" type="text" inputmode="decimal" step="0.001" min="0" name="returned_qty" dir="ltr" value="0" style="flex:1;">
                            <input class="input" type="text" inputmode="decimal" step="0.01" min="0" id="mat_cost_in" name="unit_cost" dir="ltr" value="0" style="flex:1;">
                        </div>
                    </div>
                </div>
                <div class="form-actions" style="margin-top:0.75rem;">
                    <button type="submit" class="btn btn-primary btn-sm">+ إضافة مادة</button>
                    <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/sap')) ?>">استيراد تقرير SAP مركزي</a>
                </div>
            </form>
            <script>
            (function () {
                var sBox = document.getElementById('mat_search_box');
                var pick = document.getElementById('mat_picker');
                if (!sBox || !pick) return;
                var api = <?= json_encode(Helpers::url('/api/materials/search'), JSON_UNESCAPED_SLASHES) ?>;
                var cache = [];
                var t = null;
                function load(q) {
                    fetch(api + '?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                        .then(function (r) { return r.json(); })
                        .then(function (rows) {
                            if (!Array.isArray(rows)) return;
                            cache = rows;
                            pick.innerHTML = '<option value="">— اختر من النتائج (' + rows.length + ') —</option>';
                            rows.forEach(function (m, idx) {
                                var o = document.createElement('option');
                                o.value = String(idx);
                                var dispCode = /^\d{7}$/.test(String(m.material_code || '').trim()) ? '0' + String(m.material_code).trim() : String(m.material_code || '');
                                o.textContent = dispCode + ' — ' + m.description + ' (' + m.unit + ' | ' + m.unit_price + ' ر.س)';
                                pick.appendChild(o);
                            });
                        }).catch(function () {});
                }
                sBox.addEventListener('input', function () {
                    clearTimeout(t);
                    t = setTimeout(function () { load(sBox.value.trim()); }, 180);
                });
                pick.addEventListener('change', function () {
                    var m = cache[Number(pick.value)];
                    if (!m) return;
                    document.getElementById('mat_code_in').value = m.material_code;
                    document.getElementById('mat_desc_in').value = m.description;
                    document.getElementById('mat_unit_in').value = m.unit;
                    document.getElementById('mat_cost_in').value = m.unit_price;
                });
            })();
            </script>

            <?php if ($materials !== []): ?>
                <div class="table-wrap" style="margin-bottom:1.25rem;">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>كود المادة</th>
                                <th>الوصف</th>
                                <th>الوحدة</th>
                                <th>كمية المستودع</th>
                                <th>المرتجع</th>
                                <th>الصافي المنفذ</th>
                                <th>التكلفة</th>
                                <th>إجراء</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($materials as $mat): ?>
                                <tr>
                                    <td><span class="code"><?= Security::e(Helpers::formatMaterialCode((string)$mat['material_code'])) ?></span></td>
                                    <td><?= Security::e(MaterialCatalog::descriptionOf($mat)) ?></td>
                                    <td><?= Security::e(MaterialCatalog::unitOf($mat)) ?></td>
                                    <td class="num"><?= Security::e((string)$mat['disbursed_qty']) ?></td>
                                    <td class="num"><?= Security::e((string)$mat['returned_qty']) ?></td>
                                    <td class="num"><strong><?= Security::e((string)$mat['net_qty']) ?></strong></td>
                                    <td class="num"><?php if ($mat['unit_cost'] === null): ?><span class="badge badge-review" title="لا توجد تكلفة في ملف المصدر">ناقصة</span><?php else: ?><?= Security::e(Helpers::formatMoney($mat['unit_cost'])) ?><?php endif; ?></td>
                                    <td>
                                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/materials/' . (int)$mat['id'] . '/delete')) ?>" style="margin:0;">
                                            <?= Security::csrfField() ?>
                                            <button type="submit" class="btn btn-danger-outline btn-sm">حذف</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <div class="sub-card">
                <h3 class="card-title" style="margin-bottom:0.65rem;">حركات صرف SAP المركزية المطابقة لهذا الأمر (<?= Security::e(count($sapMatched)) ?>)</h3>
                <?php if ($sapMatched === []): ?>
                    <p class="form-hint" style="margin:0;">لا توجد حركات مطابقة في سجل «صرفيات SAP» المركزي لرقم الأمر <?= Security::e((string)$order['wo_number']) ?>.</p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>كود المادة</th>
                                    <th>الوصف</th>
                                    <th>الوحدة</th>
                                    <th>المصروف</th>
                                    <th>المرتجع</th>
                                    <th>الصافي</th>
                                    <th>التاريخ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($sapMatched as $sm): ?>
                                    <tr>
                                        <td><span class="code"><?= Security::e(Helpers::formatMaterialCode((string)$sm['material_code'])) ?></span></td>
                                        <td><?= Security::e(MaterialCatalog::descriptionOf($sm)) ?></td>
                                        <td><?= Security::e(MaterialCatalog::unitOf($sm)) ?></td>
                                        <td class="num"><?= Security::e((string)$sm['disbursed_qty']) ?></td>
                                        <td class="num"><?= Security::e((string)$sm['returned_qty']) ?></td>
                                        <td class="num"><strong><?= Security::e((string)$sm['net_qty']) ?></strong></td>
                                        <td class="num"><?= Security::e((string)($sm['movement_date'] ?: '—')) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
                </div>
            </details>

