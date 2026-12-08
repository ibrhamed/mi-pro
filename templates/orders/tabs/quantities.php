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

// RN-056 §3: Load cached drawing_reader JSON (horus-asbuilt-review/1) when present — data-only, ZERO template math
$readerCacheData = null;
$woNoForCache = preg_replace('/[^0-9A-Za-z_-]/', '', (string)($order['wo_number'] ?? ''));
if ($woNoForCache !== '') {
    $cachePath = dirname(__DIR__, 3) . '/storage/reader_cache/' . $woNoForCache . '.json';
    if (is_file($cachePath)) {
        $rawCache = (string)file_get_contents($cachePath);
        $rawCache = preg_replace('/^\xEF\xBB\xBF/', '', $rawCache) ?? $rawCache;
        $decodedCache = json_decode($rawCache, true);
        if (is_array($decodedCache) && ($decodedCache['schema'] ?? '') === 'horus-asbuilt-review/1') {
            $readerCacheData = $decodedCache;
        }
    }
}
?>
            <!-- ========================================================= -->
            <!-- FRAME 3 (RN-061): نموذج أعمال الحفريات / حساب الكميات     -->
            <!-- ========================================================= -->
            <?php
            $frameTitle = 'نموذج أعمال الحفريات — حساب الكميات';
            $frameTypeLabel = 'نموذج أعمال الحفريات';
            require dirname(__DIR__) . '/partials/frame_header.php';
            ?>

            <div class="table-wrap">
                <table class="rn061-excav-table" id="rn061-excavation-table">
                    <thead>
                        <tr>
                            <th colspan="2">رقم أمر العمل: <span class="num"><?= Security::e((string)($order['wo_number'] ?? '—')) ?></span><br>تاريخ التسليم: <span class="num"><?= Security::e((string)($order['delivery_date'] ?? '—')) ?></span></th>
                            <th colspan="4">النوع: <span class="num"><?= Security::e((string)($order['wo_type'] ?? '—')) ?></span><br>الحي / الموقع: <?= Security::e((string)($order['location'] ?? '—')) ?></th>
                            <th colspan="6">المقاول: مؤسسة السهلي للمقاولات<br>العقد: <span class="num"><?= Security::e((string)($order['contract_no'] ?? '—')) ?></span></th>
                        </tr>
                        <tr>
                            <th rowspan="3" style="width:10%;">طبقة الشارع</th>
                            <th rowspan="3" style="width:13%;">نوع التربة</th>
                            <th colspan="5">طول الحفرية وعدد الكابلات</th>
                            <th colspan="2">البلاط والإعدادات الأخرى</th>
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
                        <?php
                        // grouped for the form (TrenchCalcEngine::formRows); the per-segment table below keeps every row
                        $excavSumLen = 0.0;
                        $excavSegments = 0;
                        $excavFormRows = TrenchCalcEngine::formRows($trenchRows);
                        foreach ($excavFormRows as $fr):
                            $excavSumLen += $fr['length_m'];
                            $excavSegments += $fr['segments'];
                            $earthRow = $fr['street_layer'] === 'ترابي';
                        ?>
                            <tr class="rn061-excav-row">
                                <td><?= Security::e($fr['street_layer'] !== '' ? $fr['street_layer'] : '—') ?></td>
                                <td><?= Security::e($fr['soil_type'] !== '' ? $fr['soil_type'] : '—') ?></td>
                                <td class="num">0.65</td>
                                <td class="num"><?= $fr['lv'] > 0 ? Security::e((string)$fr['lv']) : '' ?></td>
                                <td class="num">0.80</td>
                                <td class="num"><?= $fr['mv'] > 0 ? Security::e((string)$fr['mv']) : '' ?></td>
                                <td class="num"><strong><?= Security::e(number_format($fr['length_m'], 1)) ?></strong></td>
                                <td class="num"><?= $fr['tile_width'] !== null ? Security::e(number_format($fr['tile_width'], 2)) : ($earthRow ? '' : '—') ?></td>
                                <td><?= $fr['tile_type'] !== '' ? Security::e($fr['tile_type']) : ($earthRow ? '' : '—') ?></td>
                                <td><?= $fr['curb_qty'] !== '' ? Security::e($fr['curb_qty']) : '—' ?></td>
                                <td><?= $fr['use_paver'] ? 'نعم' : '—' ?></td>
                                <td class="num"><?= $fr['protected_width'] > 0 ? Security::e(number_format($fr['protected_width'], 1)) : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($excavFormRows === []): ?>
                            <tr>
                                <td colspan="12" style="padding:1rem; color:#64748B;">لا توجد صفوف حفر مسجّلة لهذا الأمر بعد.</td>
                            </tr>
                        <?php else: ?>
                            <tr class="rn061-excav-subhead">
                                <td colspan="6">إجمالي أطوال الحفرية (<?= Security::e((string)count($excavFormRows)) ?> صف مجمّع من <?= Security::e((string)$excavSegments) ?> مقطع)</td>
                                <td class="num"><strong><?= Security::e(number_format($excavSumLen, 1)) ?></strong></td>
                                <td colspan="5"></td>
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
            <div class="section-toolbar">
                <div>
                    <h2 class="card-title">مقاطع الحفر المنفذة</h2>
                    <p class="form-hint" style="margin:0.2rem 0 0;">راجع المقاطع، وبعدين اضغط «احسب المقايسة بقواعد العقد» لتحديث بنود الحفر والإعادة.</p>
                </div>
                <?php if ($trenchRows !== [] && !$isLocked && Auth::can('orders.edit')): ?>
                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/trench/calculate')) ?>" style="margin:0;">
                        <?= Security::csrfField() ?>
                        <button type="submit" class="btn btn-primary">احسب المقايسة بقواعد العقد</button>
                    </form>
                <?php endif; ?>
            </div>

            <?php if ($trenchRows !== []): ?>
                <?php $trExcludedCount = count(array_filter($trenchRows, static fn(array $r): bool => TrenchCalcEngine::isCalcExcluded($r))); ?>
                <details class="qty-fold" data-fold="trench-rows" <?= count($trenchRows) <= 15 ? 'open' : '' ?>>
                <summary>عرض وتعديل المقاطع (<span class="num"><?= Security::e((string)count($trenchRows)) ?></span>)<?= $trExcludedCount > 0 ? ' — ' . Security::e((string)$trExcludedCount) . ' مش داخلين في الحساب' : '' ?></summary>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>م</th>
                                <th>طبقة الشارع</th>
                                <th>نوع التربة</th>
                                <th>منخفض</th>
                                <th>متوسط</th>
                                <th>الطول (م)</th>
                                <th>عرض المصان</th>
                                <th>الفرادة</th>
                                <th>البلاط</th>
                                <th>المصدر</th>
                                <th>إجراء</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($trenchRows as $ti => $tr): ?>
                                <?php
                                $trTier = (string)($tr['confidence_tier'] ?? '');
                                $trExcluded = TrenchCalcEngine::isCalcExcluded($tr);
                                $trSizes = array_filter([
                                    trim((string)($tr['mv_size'] ?? '')) !== '' ? 'متوسط ' . $tr['mv_size'] : '',
                                    trim((string)($tr['lv_size'] ?? '')) !== '' ? 'منخفض ' . $tr['lv_size'] : '',
                                ]);
                                ?>
                                <tr<?= $trExcluded ? ' style="opacity:0.6;"' : '' ?>>
                                    <td class="num"><?= Security::e($ti + 1) ?></td>
                                    <td><strong><?= Security::e((string)$tr['street_layer']) ?></strong></td>
                                    <td><?= Security::e((string)$tr['soil_type']) ?></td>
                                    <td class="num"><?= Security::e((int)$tr['lv_cables']) ?></td>
                                    <td class="num"><?= Security::e((int)$tr['mv_cables']) ?></td>
                                    <td class="num"><strong><?= Security::e((string)$tr['length_m']) ?></strong></td>
                                    <td class="num"><?= Security::e((string)$tr['protected_width']) ?></td>
                                    <td><?= ((int)$tr['use_paver']) === 1 ? 'نعم' : '—' ?></td>
                                    <td class="num"><?= (float)$tr['tile_width'] > 0 ? Security::e($tr['tile_width'] . 'م (' . $tr['tile_type'] . ')') : '—' ?></td>
                                    <td>
                                        <?php if ($trTier === 'A'): ?>
                                            <span class="badge badge-approved">A «جاهز»</span>
                                        <?php elseif ($trTier === 'B'): ?>
                                            <span class="badge badge-review">B «بضغطة»</span>
                                        <?php endif; ?>
                                        <span class="form-hint"><?= Security::e(HorusReviewImporter::sourceLabel($tr)) ?><?= $trSizes !== [] ? Security::e(' · ' . implode(' / ', $trSizes)) : '' ?></span>
                                        <?php if ($trExcluded): ?>
                                            <div class="form-hint"><strong>مش داخل في الحساب</strong> (<?= Security::e(HorusReviewImporter::excludedReason($tr)) ?> — لحد ما تختاره)</div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!$isLocked && $trTier === 'B'): ?>
                                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/trench/' . (int)$tr['id'] . '/include')) ?>" style="margin:0 0 0.3rem;">
                                                <?= Security::csrfField() ?>
                                                <input type="hidden" name="include" value="<?= $trExcluded ? '1' : '0' ?>">
                                                <button type="submit" class="btn btn-secondary btn-sm"><?= $trExcluded ? 'دخّله في الحساب' : 'شيله من الحساب' ?></button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/trench/' . (int)$tr['id'] . '/delete')) ?>" style="margin:0;">
                                                <?= Security::csrfField() ?>
                                                <details class="row-del"><summary class="btn btn-danger-outline btn-sm">حذف…</summary>
                                                <input type="text" name="reason" maxlength="500" class="input input-compact" style="margin-bottom:0.2rem;" placeholder="سبب الحذف (اختياري)" aria-label="سبب الحذف (اختياري)">
                                                <button type="submit" class="btn btn-danger-outline btn-sm">أرشِف الصف</button>
                                                </details>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                </details>
            <?php endif; ?>

            <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                <details class="sub-card qty-fold" data-fold="trench-add" <?= $trenchRows === [] ? 'open' : '' ?>>
                <summary>+ إضافة مقطع حفر</summary>
                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/trench/add')) ?>">
                    <?= Security::csrfField() ?>
                    <div class="form-grid-4">
                        <div class="form-group">
                            <label class="form-label">طبقة الشارع</label>
                            <select class="select" name="street_layer">
                                <?php foreach (TrenchCalcEngine::STREET_LAYERS as $layer): ?>
                                    <option value="<?= Security::e($layer) ?>"><?= Security::e($layer) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">نوع التربة</label>
                            <select class="select" name="soil_type">
                                <?php foreach (TrenchCalcEngine::SOIL_TYPES as $soil): ?>
                                    <option value="<?= Security::e($soil) ?>"><?= Security::e($soil) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">كابلات منخفض / متوسط (اكتب 0 لو مفيش)</label>
                            <div style="display:flex; gap:0.4rem;">
                                <input class="input" type="text" inputmode="decimal" min="0" name="lv_cables" placeholder="منخفض" value="" dir="ltr" required>
                                <input class="input" type="text" inputmode="decimal" min="0" name="mv_cables" placeholder="متوسط" value="" dir="ltr" required>
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label">الطول (م) <span class="required">*</span></label>
                            <input class="input" type="text" inputmode="decimal" step="0.01" min="0.01" name="length_m" placeholder="مثال: 120" dir="ltr" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">عرض الشارع المصان (م)</label>
                            <input class="input" type="text" inputmode="decimal" step="0.01" min="0" name="protected_width" value="0" dir="ltr">
                        </div>
                        <div class="form-group">
                            <label class="form-label">استخدام الفرادة</label>
                            <select class="select" name="use_paver">
                                <option value="0">لا</option>
                                <option value="1">نعم (فرادة 306010003 — على الأسفلت المصان بس)</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">عرض البلاط (م)</label>
                            <input class="input" type="text" inputmode="decimal" step="0.01" min="0" name="tile_width" value="0" dir="ltr">
                        </div>
                        <div class="form-group">
                            <label class="form-label">نوع البلاط</label>
                            <select class="select" name="tile_type">
                                <?php foreach (TrenchCalcEngine::TILE_TYPES as $tCode => $tName): ?>
                                    <option value="<?= Security::e($tCode) ?>"><?= Security::e($tName) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-actions" style="margin-top:0.75rem;">
                        <button type="submit" class="btn btn-secondary btn-sm">+ صف حفرية</button>
                    </div>
                </form>
                </details>
            <?php endif; ?>

            <?php if ($readerCacheData !== null): ?>
                <?php
                $rcSum   = $readerCacheData['network_summary'] ?? [];
                $rcNodes = $rcSum['nodes'] ?? [];
                $rcLv    = $rcSum['lv_ends_by_size'] ?? [];
                $rcEnts  = $readerCacheData['entities'] ?? [];
                ?>
                <details class="qty-fold" data-fold="reader">
                <summary>خريطة مقاطع المخطط (قراءة قارئ المخطط)</summary>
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
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#E5484D;margin-left:4px;"></i>متوسط MV (500)</span>
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#3B82F6;margin-left:4px;"></i>منخفض LV (300/185)</span>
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
                            var fill = (p.voltage === 'MV') ? '#E5484D' : '#3B82F6';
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
                </details>
            <?php endif; ?>
            <!-- Interactive As-Built Drawing Viewer (proposal_only -> D-09) -->
            <?php if ($previewDocUrl !== '' || $ocrResults !== []): ?>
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
                ?>
                <details class="sub-card qty-fold" data-fold="pills">
                    <summary style="cursor:pointer; font-weight:700; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
                        <span><?= Helpers::icon('scan') ?> الكروكي المنفذ والرموز المقروءة منه (اقتراح بس)</span>
                        <span class="badge badge-neutral num"><?= Security::e(count($drawingPills)) ?> رمز مستخرج</span>
                    </summary>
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
                </details>
            <?php endif; ?>

            <!-- Quick Entry: Micro-Trenching, HDD, Cables, Joints & Terminations -->
            <?php if (!$isLocked): ?>
                <details class="sub-card qty-fold" data-fold="extras">
                <summary>إضافات يدوية: حفر دقيق وثقب أفقي وتمديد ولحامات ونهايات</summary>
                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/extras/save')) ?>">
                    <?= Security::csrfField() ?>
                    <div class="section-toolbar" style="margin-bottom:0.7rem;">
                        <div>
                            <span class="form-hint">أدخل الكميات المنفذة فقط واضغط «إضافة إلى بيان الأعمال» ليتم تسعيرها تلقائياً من كتالوج العقد.</span>
                        </div>
                        <button type="submit" class="btn btn-secondary btn-sm">إضافة إلى بيان الأعمال</button>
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

            <details class="sub-card qty-fold" data-fold="qty-lines" <?= $qtyRows !== [] ? 'open' : '' ?>>
            <summary>سطور حصر إضافية / مستوردة (<span class="num"><?= Security::e((string)count($qtyRows)) ?></span>)</summary>
            <div class="section-toolbar">
                <div>
                    <span class="form-hint">السطور المستخرجة من ملف Excel «حساب الكميات» أو المدخلة مباشرة.</span>
                </div>
                <?php if ($qtyRows !== [] && !$isLocked): ?>
                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/quantities/sync-boq')) ?>" style="margin:0;">
                        <?= Security::csrfField() ?>
                        <button type="submit" class="btn btn-secondary btn-sm">ترحيل إلى بيان الأعمال</button>
                    </form>
                <?php endif; ?>
            </div>

            <?php if (!$isLocked && Auth::can('orders.edit')): ?>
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
            <?php endif; ?>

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
            <!-- Order Metadata Editor (بيانات أمر العمل) -->
            <details class="sub-card qty-fold" data-fold="meta">
                <summary>بيانات أمر العمل والمنطقة والعقد</summary>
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
                        <label class="form-label">اسم المشروع</label>
                        <input class="input" type="text" name="project_name" value="<?= Security::e((string)($order['project_name'] ?? '')) ?>" placeholder="اسم المشروع...">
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
