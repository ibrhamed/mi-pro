<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\CalculationEngine;
use MiPro\DocumentRepository;
use MiPro\Helpers;
use MiPro\LifecycleRepository;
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

$smartSuggestions      = $smartSuggestions ?? [];
$reverseMatSuggestions = $reverseMatSuggestions ?? [];
$returnMatSuggestions  = $returnMatSuggestions ?? [];
$siteQuestionsCatalog  = $siteQuestionsCatalog ?? [];
$pendingProposals      = $pendingProposals ?? [];
$cableAllowances       = $cableAllowances ?? ['lv_ends_m' => 0, 'mv_ends_m' => 0, 'sp_m' => 0, 'total_allowance_m' => 0, 'sp_count' => 0, 'mv_500_ends' => 0, 'lv_joints' => 0];
$approvalAuthority     = $approvalAuthority ?? null;
$unverifiedBoqItems = array_values(array_filter($boqItems, static fn(array $bi): bool => (string)($bi['verification_state'] ?? '') === 'auto_extracted'));
$previewDocUrl = '';
$previewDocName = '';
foreach ($documents as $d) {
    $dExt = strtolower(pathinfo((string)$d['original_name'], PATHINFO_EXTENSION));
    if (in_array($dExt, ['pdf', 'png', 'jpg', 'jpeg', 'webp'], true)) {
        $previewDocUrl = Helpers::url('/orders/' . (int)$order['id'] . '/documents/' . (int)$d['id'] . '/view');
        $previewDocName = (string)$d['original_name'];
        break;
    }
}

$orderId = (int)$order['id'];
$currentStatus = (string)$order['status'];
$isLocked = ($currentStatus === 'approved');
$versionNo = (int)($order['version_no'] ?? 1);
$statusMeta = Helpers::statusMeta($currentStatus);
$readinessScore = (int)($order['readiness_score'] ?? 0);
$contractorTotal = (float)($order['contractor_total'] ?? 0);
$consultantTotal = (float)($order['consultant_total'] ?? 0);
$diffAmount = round($contractorTotal - $consultantTotal, 2);

$errorCount = 0;
$warnCount = 0;
foreach ($warnings as $w) {
    if ($w['severity'] === 'error') {
        $errorCount++;
    } elseif ($w['severity'] === 'warning') {
        $warnCount++;
    }
}

$scoreClass = $readinessScore >= 85 ? 'score-high' : ($readinessScore >= 55 ? 'score-mid' : 'score-low');
$donutCircumference = 2 * M_PI * 30; // r=30 -> 188.495
$donutDash = round(($readinessScore / 100) * $donutCircumference, 1);

$siteQuestions = TrenchCalcEngine::siteQuestions();
$answeredSiteCount = count($siteAnswers);
$totalSiteCount = count($siteQuestions);

$tabs = [
    'review'     => ['title' => 'المراجعة', 'count' => count($warnings)],
    'documents'  => ['title' => 'المستندات', 'count' => count($documents)],
    'quantities' => ['title' => 'حساب الكميات', 'count' => count($trenchRows) + count($qtyRows)],
    'boq'        => ['title' => 'بيان الأعمال', 'count' => count($boqItems)],
    'materials'  => ['title' => 'المواد', 'count' => count($materials) + count($sapMatched)],
    'log'        => ['title' => 'التسليم والسجل', 'count' => count($logs)],
];
$unansweredSiteCount = count(array_filter($siteQuestionsCatalog, static fn(array $q): bool => empty($q['answered']) && ($q['blocking'] ?? true)));
$approveBlockers = $errorCount + count($unverifiedBoqItems) + $unansweredSiteCount;
$packageOrder = $packageOrder ?? [];
$prePrintChecks = $prePrintChecks ?? [];
?>

<div class="page-header">
    <div>
        <div style="margin-bottom:0.3rem; font-size:0.84rem;">
            <a href="<?= Security::e(Helpers::url('/today')) ?>">عملي اليوم</a>
            <span style="color:var(--faint);"> / </span>
            <a href="<?= Security::e(Helpers::url('/orders')) ?>">أوامر العمل</a>
            <span style="color:var(--faint);"> / </span>
            <span class="num"><?= Security::e((string)$order['wo_number']) ?></span>
        </div>
        <h1 class="page-title" style="display:flex; align-items:center; gap:0.5rem; flex-wrap:wrap;">
            <span>أمر العمل <span class="num"><?= Security::e((string)$order['wo_number']) ?></span></span>
            <span class="badge <?= Security::e($statusMeta['class']) ?>"><?= Security::e($statusMeta['label']) ?></span>
            <span class="code">النوع <?= Security::e((string)$order['wo_type']) ?></span>
            <?php if (!empty($order['contract_no'])): ?>
                <span class="badge badge-neutral num">عقد <?= Security::e((string)$order['contract_no']) ?></span>
            <?php endif; ?>
            <span class="badge badge-neutral num">v<?= Security::e($versionNo) ?></span>
        </h1>
        <p class="page-desc">
            <?= Security::e((string)($order['location'] ?: 'الموقع غير محدد')) ?>
            · أُنشئ بواسطة <?= Security::e((string)($order['creator_name'] ?: '—')) ?>
            · آخر تعديل: <span class="num"><?= Security::e(Helpers::formatDateTime((string)$order['updated_at'])) ?></span>
        </p>
    </div>

    <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
        <?php if (!$isLocked && Auth::can('orders.edit')): ?>
            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/auto-prepare')) ?>" style="margin:0;">
                <?= Security::csrfField() ?>
                <button type="submit" class="btn btn-primary">تجهيز وحساب المقايسة تلقائياً ⚡</button>
            </form>
        <?php endif; ?>
        <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/xlsx')) ?>">حزمة Excel الكاملة (12 ورقة)</a>
        <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/full-pack')) ?>" target="_blank" rel="noopener">حزمة النماذج الرسمية PDF (7 نماذج)</a>
        <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/print')) ?>" target="_blank" rel="noopener">طباعة المقايسة</a>
        <?php if (!$isLocked && Auth::can('orders.approve')): ?>
            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/status')) ?>" style="margin:0;">
                <?= Security::csrfField() ?>
                <input type="hidden" name="to_status" value="approved">
                <input type="hidden" name="note" value="اعتماد وإصدار نسخة v<?= Security::e($versionNo) ?>">
                <button type="submit"
                        class="btn <?= $approveBlockers === 0 ? 'btn-primary' : 'btn-secondary' ?>"
                        <?= $approveBlockers > 0 ? 'disabled style="opacity:0.65; cursor:not-allowed;" title="أغلق الموانع المتبقية قبل الاعتماد"' : '' ?>>
                    <?= $approveBlockers === 0
                        ? 'اعتمد وجهّز الحزمة ✓'
                        : ('اعتمد وجهّز الحزمة (بقي ' . Security::e($approveBlockers) . ' مانع)') ?>
                </button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($isLocked): ?>
    <!-- Approved Handoff State ("تم الاعتماد — الحزمة جاهزة للاستشاري") -->
    <section class="card" style="border-right:5px solid var(--sem-teal, #14B8A6); background:var(--approved-bg); margin-bottom:1.15rem;">
        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:1rem; flex-wrap:wrap;">
            <div>
                <div style="display:inline-flex; align-items:center; gap:0.45rem; font-weight:800; color:var(--approved-text); font-size:1.05rem;">
                    <?= Helpers::icon('approve') ?> <span>تم الاعتماد — الحزمة جاهزة للاستشاري (الإصدار v<?= Security::e($versionNo) ?>)</span>
                </div>
                <p class="form-hint" style="margin:0.25rem 0 0.65rem;">
                    ملاحظة الحوكمة: MI PRO يُجهّز ويوثّق ويتابع الحالة فقط — الاعتماد النهائي للتخطيط بالشركة السعودية للكهرباء (SEC).
                </p>
                <?php if ($packageOrder !== []): ?>
                    <details>
                        <summary style="cursor:pointer; font-weight:700; font-size:0.86rem; color:var(--approved-text);">ترتيب ملفات الحزمة للطباعة والتسليم (نوع <?= Security::e((string)$order['wo_type']) ?>)</summary>
                        <ol style="margin:0.45rem 0 0; padding-right:1.25rem; font-size:0.84rem; color:var(--text-muted);">
                            <?php foreach ($packageOrder as $poLine): ?>
                                <li><?= Security::e($poLine) ?></li>
                            <?php endforeach; ?>
                        </ol>
                    </details>
                <?php endif; ?>
            </div>
            <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
                <a class="btn btn-primary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/xlsx')) ?>"><?= Helpers::icon('export') ?> <span>تنزيل Excel (12 ورقة)</span></a>
                <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/full-pack')) ?>" target="_blank" rel="noopener">طباعة حزمة النماذج (7 نماذج)</a>
                <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=log')) ?>">متابعة مراحل ما بعد التسليم →</a>
            </div>
        </div>
    </section>
<?php endif; ?>

<!-- 7-Step Visual BOQ Preparation Workflow Stepper -->
<nav class="boq-stepper" aria-label="مسار إعداد المقايسة">
    <?php foreach ($workflowSteps as $ws): ?>
        <a class="boq-step is-<?= Security::e($ws['state']) ?>" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=' . $ws['tab'])) ?>">
            <span class="boq-step-dot num"><?= $ws['state'] === 'done' ? '✓' : Security::e($ws['num']) ?></span>
            <span><?= Security::e($ws['label']) ?></span>
        </a>
    <?php endforeach; ?>
</nav>

<!-- Smart Next-Step Recommendation Bar (Principles 1 & 13) -->
<?php
$nsClass = match ($nextStep['tone']) {
    'success' => 'alert-success',
    'error'   => 'alert-error',
    default   => 'alert-info',
};
?>
<section class="alert <?= $nsClass ?>" style="display:flex; align-items:center; justify-content:space-between; gap:1rem; flex-wrap:wrap; margin-bottom:1.15rem;">
    <div>
        <div style="font-size:0.78rem; opacity:0.85; font-weight:700;">الخطوة التالية المقترحة · <?= Security::e($nextStep['stage']) ?></div>
        <div style="font-size:0.98rem; font-weight:700;"><?= Security::e($nextStep['title']) ?></div>
        <div style="font-size:0.84rem; font-weight:500; opacity:0.9;"><?= Security::e($nextStep['description']) ?></div>
    </div>
    <a class="btn btn-primary btn-sm" href="<?= Security::e($nextStep['action_url']) ?>"><?= Security::e($nextStep['action_label']) ?> ←</a>
</section>

<!-- 3 KPI Cards -->
<section class="kpi-3">
    <div class="stat-card">
        <span class="stat-label">إجمالي سعر المقاول (ر.س)</span>
        <span class="stat-value num"><?= Security::e(number_format($contractorTotal, 2)) ?></span>
    </div>
    <div class="stat-card">
        <span class="stat-label">إجمالي سعر الاستشاري (ر.س)</span>
        <span class="stat-value num"><?= Security::e(number_format($consultantTotal, 2)) ?></span>
    </div>
    <div class="stat-card">
        <span class="stat-label">بند في بيان الأعمال</span>
        <span class="stat-value num"><?= Security::e(count($boqItems)) ?></span>
    </div>
</section>

<section class="card">
    <nav class="tabs-nav" aria-label="أقسام أمر العمل">
        <?php foreach ($tabs as $key => $tab): ?>
            <a
                class="tab-link <?= $activeTab === $key ? 'is-active' : '' ?>"
                href="<?= Security::e(Helpers::url('/orders/' . $orderId) . '?tab=' . $key) ?>"
            >
                <?= Security::e($tab['title']) ?>
                <span class="tab-count num"><?= Security::e($tab['count']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="tab-panel">
        <?php if ($activeTab === 'review'): ?>
            <?php require __DIR__ . '/tabs/review.php'; ?>
        <?php elseif ($activeTab === 'documents'): ?>
            <?php require __DIR__ . '/tabs/documents.php'; ?>
        <?php elseif ($activeTab === 'quantities'): ?>
            <?php require __DIR__ . '/tabs/quantities.php'; ?>
        <?php elseif ($activeTab === 'boq'): ?>
            <?php require __DIR__ . '/tabs/boq.php'; ?>
        <?php elseif ($activeTab === 'materials'): ?>
            <?php require __DIR__ . '/tabs/materials.php'; ?>
        <?php else: ?>
            <?php require __DIR__ . '/tabs/log.php'; ?>
        <?php endif; ?>
    </div>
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
                        <input class="input num" id="gr-qty" type="number" step="0.001" min="0.001" dir="ltr" style="font-size:1.1rem; font-weight:700;">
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
    ], $unverifiedBoqItems), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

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

    function confirmCurrent() {
        var it = items[idx];
        if (!it) return;
        btnConfirm.disabled = true;
        elStatus.textContent = 'جاري الحفظ والتأكيد...';
        var body = new URLSearchParams();
        body.append('_csrf_token', csrfToken);
        body.append('quantity', elQty.value);
        body.append('notes', it.notes);

        fetch(baseUrl + it.id + '/quick-review', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            btnConfirm.disabled = false;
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
    btnConfirm.addEventListener('click', confirmCurrent);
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
