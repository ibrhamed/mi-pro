<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\CalculationEngine;
use MiPro\DocumentRepository;
use MiPro\Helpers;
use MiPro\LifecycleRepository;
use MiPro\RulesEngine;
use MiPro\Security;
use MiPro\TrenchCalcEngine;

/** @var array<string, mixed> $order */
/** @var array<int, array<string, mixed>> $boqItems */
/** @var array<int, array<string, mixed>> $documents */
/** @var array<int, array<string, mixed>> $materials */
/** @var array<int, array<string, mixed>> $sapMatched */
/** @var array<int, array<string, mixed>> $qtyRows */
/** @var array<int, array<string, mixed>> $trenchRows */
/** @var array<string, array<string, mixed>> $siteAnswers */
/** @var array<int, array<string, mixed>> $warnings */
/** @var array<int, array<string, mixed>> $decisions */
/** @var array<int, array<string, mixed>> $ocrResults */
/** @var array<int, array<string, mixed>> $versions */
/** @var array<string, int> $drawingCounts */
/** @var array<int, array<string, mixed>> $contracts */
/** @var array<int, array<string, mixed>> $logs */
/** @var array<int, array<string, mixed>> $auditEvents */
/** @var array<string, mixed>|null $lifecycle */
/** @var array{stage:string,title:string,description:string,action_label:string,action_url:string,tone:string} $nextStep */
/** @var array<int, array{num:int,label:string,tab:string,state:string}> $workflowSteps */
/** @var array<int, array{item_code:string,description:string,unit:string,calc_qty:float,boq_qty:float,diff:float,boq_item_id:?int}> $discrepancies */
/** @var array<int, array<string, mixed>> $smartSuggestions */
/** @var array<string, mixed> $finSummary */
/** @var array<int, array<string, mixed>> $catalog */
/** @var array<int, array{name:string,requirement:string,status:string,class:string}> $readinessGate */
/** @var string $activeTab */

require __DIR__ . '/partials/order_context.php'; // the shared view data (also used by the lazy parts)
?>

<?php
// order header (owner 2026-12-10, spec §6.1): two lines, every fact once — the number only in the title, the contractor /
// consultant totals once (the BOQ line count stays on its step), MI PRO + SEC status side by side, empty OLAP fields hidden
$hdrConsultant = \MiPro\WorkOrderRepository::consultantName($order);
$hdrPriced = $contractorTotal > 0 || $consultantTotal > 0;
?>
<?php $shellCrumbs = [['سجل الأوامر', '/orders'], ['معالج إعداد المقايسة', '']]; $shellOrderId = (int)$order['id']; // top bar: the number is only in the title below ?>
<header class="order-head" data-order-head>
    <div class="oh-row">
        <h1 class="oh-title"><span class="oh-pill num" title="رقم أمر العمل"><?= Security::e((string)$order['wo_number']) ?></span><span class="oh-kind">أمر العمل</span><?php if (\MiPro\Auth::can('orders.edit')): ?><button type="button" class="oh-star<?= !empty($order['is_starred']) ? ' is-starred' : '' ?>" data-star-wo="<?= Security::e((int)$order['id']) ?>" title="تثبيت في المفضلة (★ في سجل الأوامر)" aria-label="تثبيت في المفضلة">★</button><?php elseif (!empty($order['is_starred'])): ?><span class="oh-star is-starred" title="مثبّت في المفضلة">★</span><?php endif; ?></h1>
        <script>
        (function () {
            var b = document.currentScript.previousElementSibling.querySelector('[data-star-wo]');
            if (!b) return;
            b.addEventListener('click', function () {
                var fd = new FormData();
                fd.append('_csrf_token', <?= json_encode(Security::csrfToken()) ?>);
                fetch(<?= json_encode(Helpers::url('/orders/' . (int)$order['id'] . '/star')) ?>, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (j) { if (j && j.ok) b.classList.toggle('is-starred', j.is_starred === 1); })
                    .catch(function () {});
            });
        })();
        </script>
        <span class="oh-meta">
            النوع <span class="code"><?= Security::e((string)$order['wo_type']) ?></span>
            <?php if (!empty($order['location'])): ?> — <?= Security::e((string)$order['location']) ?><?php endif; ?>
            <?php if (!empty($order['contract_no'])): ?> · عقد <span class="num"><?= Security::e((string)$order['contract_no']) ?></span><?php endif; ?>
            <?php if ($versionNo > 1): ?> · <span class="num" title="نسخة المقايسة">v<?= Security::e($versionNo) ?></span><?php endif; ?>
        </span>
        <div class="oh-totals">
            <?php if ($hdrPriced): ?>
                <span class="oh-total">المقاول <strong class="num" data-hdr-num="contractor"><?= Security::e(number_format($contractorTotal, 2)) ?></strong> <span class="oh-unit">ر.س</span></span>
            <?php endif; ?>
            <span class="oh-total">الاستشاري: <strong data-consultant><?= Security::e($hdrConsultant ?: '—') ?></strong><?php if ($hdrPriced): ?> <strong class="num" data-hdr-num="consultant"><?= Security::e(number_format($consultantTotal, 2)) ?></strong> <span class="oh-unit">ر.س</span><?php endif; ?></span>
            <?php if (!$hdrPriced): ?><span class="oh-unit">المقايسة لسه ما اتسعّرتش</span><?php endif; ?>
        </div>
    </div>
    <div class="oh-row oh-row-2">
        <?php
        // the actual «تم إعداد المقايسة» date (wo_status_log, RulesEngine::buildPreExportChecks) — never typed, never invented
        $hdrReady = null;
        foreach ($preExportChecks ?? [] as $pxc) {
            if ($pxc['key'] === 'ready_date' && !empty($pxc['meta']['ready']['at'])) { $hdrReady = $pxc['meta']['ready']; }
        }
        ?>
        <span class="oh-chip <?= Security::e($statusMeta['class']) ?>" data-hdr-status>MI PRO: <?= Security::e($statusMeta['label']) ?><?php if ($hdrReady !== null): ?>
            <span class="oh-ready" data-hdr-ready="<?= $hdrReady['actual'] ? 'actual' : 'bulk' ?>" title="<?= Security::e('تم إعداد المقايسة: ' . $hdrReady['at'] . ($hdrReady['by'] !== null ? ' — ' . $hdrReady['by'] : '')) ?>">· <?= $hdrReady['actual']
                ? 'تم إعداد المقايسة <span class="num">' . Security::e(substr((string)$hdrReady['at'], 0, 10)) . '</span> — ' . Security::e((string)$hdrReady['by'])
                : 'تاريخ غير فعلي — ترحيل جماعي' ?></span><?php endif; ?></span>
        <?php require __DIR__ . '/partials/olap_official_card.php'; // SEC / أولاب (OlapRepository), display only ?>
    </div>
</header>

<?php
// the order page as a 4-step wizard (owner design 2026-12-10, spec §5): free navigation — no step is ever disabled; the
// only lock stays «اعتمد» (step 4, existing rules). Every old ?tab= value is a sub-tab of one step (one place per item).
$wzSub = [
    'documents'  => 'المستندات',
    'materials'  => 'موازنة المواد',
    'quantities' => 'قراءة المخطط وجدول الحصر',
    'compare'    => 'المطابقة الثلاثية',
    'boq'        => 'المقايسة',
    'review'     => 'المراجعة',
    'form155'    => 'نموذج 155',
    'log'        => 'التسليم والسجل',
];
$wzCount = [
    'documents'  => $tabs['documents']['count'],
    'materials'  => $tabs['materials']['count'],
    'quantities' => $tabs['quantities']['count'],
    'compare'    => null,
    'boq'        => $tabs['boq']['count'],
    'review'     => $tabs['review']['count'],
    'form155'    => $tabs['form155']['count'],
    'log'        => null,
];
$wfDone = [];
foreach ($workflowSteps ?? [] as $wf) {
    $wfDone[(int)$wf['num']] = ($wf['state'] ?? '') === 'done';
}
$wzSteps = [
    1 => ['title' => 'الهوية والحزمة', 'hint' => 'المستندات وبيانات الأمر', 'tabs' => ['documents'], 'done' => !empty($wfDone[1])],
    2 => ['title' => 'المواد والرسم', 'hint' => 'المواد · المخطط والحصر · المطابقة', 'tabs' => ['materials', 'quantities', 'compare'], 'done' => !empty($wfDone[3])],
    3 => ['title' => 'المقايسة والكميات', 'hint' => 'بيان الأعمال والأسعار', 'tabs' => ['boq'], 'done' => !empty($wfDone[4])],
    4 => ['title' => 'بوابة 155 والتصدير', 'hint' => 'المراجعة · 155 · التسليم', 'tabs' => ['review', 'form155', 'log'], 'done' => $isLocked],
];
// a step is ✓ only with 0 open blockers of its own (owner 2026-12-10): the parts of RulesEngine::approvalBlockers
// (already counted above — nothing recomputed) + the required documents the package check marks missing
$wzReqMissing = count(array_filter(is_array($readinessGate ?? null) ? $readinessGate : [], static fn(array $r): bool => ($r['requirement'] ?? '') === 'إلزامي' && ($r['class'] ?? '') !== 'badge-approved'));
$wzBlock = [
    1 => ['مستند إلزامي ناقص' => $wzReqMissing],
    2 => ['أسئلة موقع' => (int)$blockerCount['questions']],
    3 => ['أخطاء قواعد' => (int)$blockerCount['rule_errors'], 'بنود غير مؤكدة' => (int)$blockerCount['unverified'], 'علامات الفريمات' => (int)$blockerCount['frame']],
    4 => $isLocked ? [] : ['موانع الاعتماد' => (int)$blockerCount['total']],
];
foreach ($wzBlock as $n => $parts) {
    $wzBlock[$n] = array_filter($parts);
}
$wzOrder = array_merge(...array_map(static fn(array $st): array => $st['tabs'], array_values($wzSteps)));
$wzCur = 1;
foreach ($wzSteps as $n => $st) {
    if (in_array($activeTab, $st['tabs'], true)) {
        $wzCur = $n;
    }
}
$wzUrl = static fn(string $tab): string => Helpers::url('/orders/' . $orderId) . '?tab=' . $tab;
$wzPos = (int)array_search($activeTab, $wzOrder, true);
$wzPrev = $wzPos > 0 ? $wzOrder[$wzPos - 1] : null;
$wzNext = $wzPos < count($wzOrder) - 1 ? $wzOrder[$wzPos + 1] : null;
?>
<nav class="wz-stepper no-print" aria-label="خطوات إعداد المقايسة">
    <?php foreach ($wzSteps as $n => $st): ?>
        <?php
        $wzOpen = $wzBlock[$n];
        $wzOk = $st['done'] && $wzOpen === [];
        $wzState = ($n === $wzCur ? 'is-current' : 'is-other') . ($wzOk ? ' has-done' : ($wzOpen !== [] ? ' has-open' : ' is-pending'));
        $wzTip = $wzOpen === [] ? ($wzOk ? 'مكتملة — مفيش موانع في الخطوة دي' : 'لسه ما اتعملتش') : implode(' · ', array_map(static fn(string $k, int $v): string => $k . ' ' . $v, array_keys($wzOpen), $wzOpen));
        ?>
        <a class="wz-step <?= $wzState ?>" href="<?= Security::e($wzUrl($st['tabs'][0])) ?>" title="<?= Security::e($wzTip) ?>"<?= $n === $wzCur ? ' aria-current="step"' : '' ?>>
            <span class="wz-dot num"><?= $wzOk ? '✓' : $n ?></span>
            <span class="wz-txt"><strong><?= Security::e($st['title']) ?></strong><span class="wz-hint"><?= Security::e($st['hint']) ?></span></span>
            <?php if ($wzOpen !== []): ?><span class="wz-open num" data-step-open="<?= $n ?>"><?= Security::e(implode(' · ', $wzOpen)) ?></span><?php endif; ?>
        </a>
    <?php endforeach; ?>
</nav>

<section class="card wz-card">
    <?php if (count($wzSteps[$wzCur]['tabs']) > 1): ?>
        <nav class="tabs-nav wz-subtabs" aria-label="أقسام الخطوة <?= $wzCur ?>">
            <?php foreach ($wzSteps[$wzCur]['tabs'] as $key): ?>
                <a class="tab-link <?= $activeTab === $key ? 'is-active' : '' ?>" href="<?= Security::e($wzUrl($key)) ?>">
                    <?= Security::e($wzSub[$key]) ?>
                    <?php if ($wzCount[$key] !== null): ?><span class="tab-count num"><?= Security::e($wzCount[$key]) ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>

    <div class="tab-panel">
        <?php if ($activeTab === 'review'): ?>
            <?php require __DIR__ . '/tabs/review.php'; ?>
        <?php elseif ($activeTab === 'documents'): ?>
            <?php require __DIR__ . '/tabs/documents.php'; ?>
        <?php elseif ($activeTab === 'quantities'): ?>
            <?php require __DIR__ . '/tabs/quantities.php'; ?>
        <?php elseif ($activeTab === 'compare'): ?>
            <?php require __DIR__ . '/tabs/compare.php'; ?>
        <?php elseif ($activeTab === 'boq'): ?>
            <?php require __DIR__ . '/tabs/boq.php'; ?>
        <?php elseif ($activeTab === 'materials'): ?>
            <?php require __DIR__ . '/tabs/materials.php'; ?>
        <?php elseif ($activeTab === 'form155'): ?>
            <?php require __DIR__ . '/tabs/form155.php'; ?>
        <?php else: ?>
            <?php require __DIR__ . '/tabs/log.php'; ?>
        <?php endif; ?>
    </div>

    <nav class="wz-footer no-print" aria-label="التنقل بين الأقسام">
        <?php if ($wzPrev !== null): ?>
            <a class="wz-nav" href="<?= Security::e($wzUrl($wzPrev)) ?>">→ <?= Security::e($wzSub[$wzPrev]) ?></a>
        <?php else: ?><span></span><?php endif; ?>
        <?php if ($wzNext !== null): ?>
            <a class="wz-nav wz-nav-next" href="<?= Security::e($wzUrl($wzNext)) ?>"><?= Security::e($wzSub[$wzNext]) ?> ←</a>
        <?php endif; ?>
    </nav>
</section>

<?php if (!$isLocked && $unverifiedBoqItems !== [] && Auth::can('orders.verify')): ?>
<dialog id="guided-review-modal" style="border:1px solid var(--border); border-radius:14px; padding:0; width:94vw; max-width:1180px; max-height:90vh; background:var(--surface); color:var(--text); box-shadow:0 24px 64px rgba(0,0,0,0.28); overflow:hidden;">
    <div style="display:flex; justify-content:space-between; align-items:center; padding:0.9rem 1.2rem; border-bottom:1px solid var(--border); background:var(--surface-2, #fafaf8);">
        <div style="display:flex; align-items:center; gap:0.65rem; flex-wrap:wrap;">
            <strong style="font-size:1.05rem; color:var(--brand);">مراجعة سريعة خطوة بخطوة</strong>
            <span id="gr-progress" class="badge badge-ready num">1 من <?= Security::e(count($unverifiedBoqItems)) ?></span>
            <span class="form-hint">Enter: صحيح والانتقال للتالي · الأسهم: تنقّل · Esc: خروج</span>
        </div>
        <div style="display:flex; gap:0.45rem; align-items:center;">
            <span id="gr-status-msg" class="form-hint"></span>
            <button type="button" id="gr-close" class="btn btn-secondary btn-sm">خروج وتحديث ✕</button>
        </div>
    </div>

    <div style="display:grid; grid-template-columns:minmax(340px, 440px) 1fr; min-height:520px; max-height:calc(90vh - 64px);">
        <!-- Right Panel (RTL): Current Item Review Controls -->
        <div style="padding:1.2rem; border-left:1px solid var(--border); display:flex; flex-direction:column; justify-content:space-between; overflow-y:auto;">
            <div>
                <div style="display:flex; gap:0.45rem; align-items:center; margin-bottom:0.65rem;">
                    <span id="gr-code" class="code" style="font-size:0.92rem;">—</span>
                    <span id="gr-unit" class="badge badge-neutral">—</span>
                    <span id="gr-state" class="badge badge-review">مستخرج آلياً</span>
                </div>
                <h3 id="gr-desc" style="margin:0 0 0.7rem; font-size:1.02rem; line-height:1.5;">—</h3>
                <div style="background:var(--surface-2, #fafaf8); border:1px solid var(--border); border-radius:9px; padding:0.75rem; margin-bottom:1rem; font-size:0.86rem;">
                    <div style="color:var(--text-muted); font-size:0.78rem; margin-bottom:0.2rem;">مصدر ومعادلة الاستخراج:</div>
                    <div id="gr-notes">—</div>
                </div>

                <div class="form-grid" style="margin-bottom:1rem;">
                    <div class="form-group">
                        <label class="form-label" for="gr-qty">الكمية (يمكن تعديلها مباشرة)</label>
                        <input class="input num" id="gr-qty" type="text" inputmode="decimal" step="0.001" min="0.001" dir="ltr" style="font-size:1.1rem; font-weight:700;">
                    </div>
                    <div class="form-group">
                        <label class="form-label">سعر المقاول / الإجمالي (ر.س)</label>
                        <div class="input num" id="gr-price-preview" style="background:var(--surface-2, #fafaf8); display:flex; align-items:center; font-weight:700;">—</div>
                    </div>
                </div>
            </div>

            <div>
                <div style="display:flex; gap:0.5rem; margin-bottom:0.6rem;">
                    <button type="button" id="gr-confirm" class="btn btn-primary" style="flex:1;">✓ صحيح / حفظ والانتقال للتالي (Enter)</button>
                </div>
                <div style="display:flex; gap:0.5rem; justify-content:space-between;">
                    <button type="button" id="gr-prev" class="btn btn-secondary btn-sm">→ السابق</button>
                    <button type="button" id="gr-skip" class="btn btn-secondary btn-sm">تخطّ ←</button>
                </div>
            </div>
        </div>

        <!-- Left Panel (RTL): Live Document / Sketch Preview -->
        <div style="background:#1c1e1d; display:flex; flex-direction:column; overflow:hidden;">
            <?php if ($previewDocUrl !== ''): ?>
                <div style="padding:0.45rem 0.85rem; background:#262927; color:#e7e5df; font-size:0.82rem; display:flex; justify-content:space-between; align-items:center;">
                    <span>المستند المرجعي: <strong><?= Security::e($previewDocName) ?></strong></span>
                    <a href="<?= Security::e($previewDocUrl) ?>" target="_blank" rel="noopener" style="color:#3ecfae; text-decoration:none;">فتح في نافذة كاملة ↗</a>
                </div>
                <iframe src="<?= Security::e($previewDocUrl) ?>" title="معاينة المستند" style="width:100%; height:100%; border:none; flex:1; background:#fff;"></iframe>
            <?php else: ?>
                <div style="color:#c4c8c6; padding:2rem; text-align:center; margin:auto;">
                    <p style="margin:0 0 0.5rem; font-weight:600;">لا يوجد كروكي PDF مرفق للمعاينة الجانبية</p>
                    <p style="margin:0; font-size:0.86rem; opacity:0.8;">يمكنك مراجعة وتأكيد الكميات أدناه مباشرة أو رفع الكروكي في تبويب «المستندات».</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</dialog>

<script>
(function () {
    var modal = document.getElementById('guided-review-modal');
    var openBtn = document.getElementById('open-guided-review');
    if (!modal || !openBtn) return;

    var items = <?= json_encode(array_map(static fn(array $bi): array => [
        'id'    => (int)$bi['id'],
        'code'  => (string)$bi['item_code'],
        'desc'  => (string)$bi['description'],
        'unit'  => (string)$bi['unit'],
        'qty'   => (float)$bi['quantity'],
        'price' => $bi['contractor_unit_price'] !== null ? (float)$bi['contractor_unit_price'] : null,
        'notes' => (string)($bi['notes'] ?: ($bi['source_ref'] ?? 'بند مستخرج آلياً')),
        'done'  => false,
    ], $unverifiedBoqItems), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    var csrfToken = <?= json_encode(Security::csrfToken()) ?>;
    var orderId = <?= (int)$orderId ?>;
    var baseUrl = <?= json_encode(Helpers::url('/orders/' . $orderId . '/boq/'), JSON_UNESCAPED_SLASHES) ?>;
    var idx = 0;
    var changedAny = false;

    var elProg = document.getElementById('gr-progress');
    var elCode = document.getElementById('gr-code');
    var elUnit = document.getElementById('gr-unit');
    var elState = document.getElementById('gr-state');
    var elDesc = document.getElementById('gr-desc');
    var elNotes = document.getElementById('gr-notes');
    var elQty = document.getElementById('gr-qty');
    var elPrice = document.getElementById('gr-price-preview');
    var elStatus = document.getElementById('gr-status-msg');
    var btnConfirm = document.getElementById('gr-confirm');
    var btnPrev = document.getElementById('gr-prev');
    var btnSkip = document.getElementById('gr-skip');
    var btnClose = document.getElementById('gr-close');

    function updatePreview() {
        var it = items[idx];
        if (!it) return;
        var q = parseFloat(elQty.value) || 0;
        if (it.price === null) {
            elPrice.textContent = 'سعر غير محدد (NULL)';
        } else {
            elPrice.textContent = it.price.toFixed(2) + ' × ' + q + ' = ' + (it.price * q).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
    }

    function render() {
        var it = items[idx];
        if (!it) return;
        var remaining = items.filter(function (x) { return !x.done; }).length;
        elProg.textContent = (idx + 1) + ' من ' + items.length + ' (متبقٍ ' + remaining + ')';
        elCode.textContent = it.code;
        elUnit.textContent = it.unit;
        elDesc.textContent = it.desc;
        elNotes.textContent = it.notes;
        elQty.value = String(it.qty);
        elState.textContent = it.done ? 'تم التأكيد ✓' : 'مستخرج آلياً';
        elState.className = it.done ? 'badge badge-ready' : 'badge badge-review';
        updatePreview();
        elQty.focus();
        elQty.select();
    }

    // spec «preview before dangerous buttons» B4: a new quantity comes back first as a preview (needs_confirm + token);
    // the change is shown and only an explicit OK sends it again with the one-time token
    function confirmCurrent(confirmToken, acks) {
        var it = items[idx];
        if (!it) return;
        btnConfirm.disabled = true;
        elStatus.textContent = confirmToken ? 'جاري التأكيد بعد المعاينة...' : 'جاري الحفظ والتأكيد...';
        var body = new URLSearchParams();
        body.append('_csrf_token', csrfToken);
        body.append('quantity', elQty.value);
        body.append('notes', it.notes);
        if (confirmToken) {
            body.append('_confirm_token', confirmToken);
            if (acks && acks.big) body.append('_ack_big', '1');
            if (acks && acks.human) body.append('_ack_human', '1');
        }

        fetch(baseUrl + it.id + '/quick-review', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            btnConfirm.disabled = false;
            if (data && data.needs_confirm && data.token && !confirmToken) {
                var p = data.preview || {};
                var lines = (p.by_code || []).map(function (c) {
                    return c.item_code + ': ' + c.qty_before + ' ← ' + c.qty_after;
                }).join('\n');
                var msg = 'معاينة قبل التنفيذ:\n' + (p.summary || '') + (lines ? '\n' + lines : '')
                    + (p.big ? '\n⚠ تغيير كبير في الإجمالي.' : '') + (p.human ? '\n⚠ سطر متراجع من إنسان هيتغير.' : '')
                    + '\n\nأكّد التنفيذ؟';
                if (window.confirm(msg)) {
                    confirmCurrent(data.token, { big: !!p.big, human: !!p.human });
                } else {
                    elStatus.textContent = 'اتلغى — ما اتغيرش حاجة.';
                }
                return;
            }
            if (!data || !data.ok) {
                elStatus.textContent = (data && data.error) ? data.error : 'تعذر التأكيد';
                return;
            }
            it.done = true;
            it.qty = parseFloat(elQty.value) || it.qty;
            changedAny = true;
            elStatus.textContent = '✓ تم التأكيد · الجاهزية الآن ' + data.readiness_score + '%';
            var nextIdx = items.findIndex(function (x, i) { return i > idx && !x.done; });
            if (nextIdx === -1) nextIdx = items.findIndex(function (x) { return !x.done; });
            if (nextIdx === -1) {
                modal.close();
                window.location.reload();
                return;
            }
            idx = nextIdx;
            render();
        })
        .catch(function () {
            btnConfirm.disabled = false;
            elStatus.textContent = 'خطأ اتصال أثناء التأكيد';
        });
    }

    openBtn.addEventListener('click', function () {
        if (typeof modal.showModal === 'function') {
            modal.showModal();
            render();
        }
    });
    elQty.addEventListener('input', updatePreview);
    btnConfirm.addEventListener('click', function () { confirmCurrent(); });
    btnPrev.addEventListener('click', function () { idx = (idx - 1 + items.length) % items.length; render(); });
    btnSkip.addEventListener('click', function () { idx = (idx + 1) % items.length; render(); });
    btnClose.addEventListener('click', function () { modal.close(); if (changedAny) window.location.reload(); });
    modal.addEventListener('close', function () { if (changedAny) window.location.reload(); });
    modal.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !btnConfirm.disabled) {
            e.preventDefault();
            confirmCurrent();
        } else if (e.key === 'ArrowLeft') {
            e.preventDefault();
            idx = (idx + 1) % items.length;
            render();
        } else if (e.key === 'ArrowRight') {
            e.preventDefault();
            idx = (idx - 1 + items.length) % items.length;
            render();
        }
    });
})();
</script>
<?php endif; ?>
