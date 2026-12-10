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

$smartSuggestions      = $smartSuggestions ?? [];
$reverseMatSuggestions = $reverseMatSuggestions ?? [];
$returnMatSuggestions  = $returnMatSuggestions ?? [];
$siteQuestionsCatalog  = $siteQuestionsCatalog ?? [];
$pendingProposals      = $pendingProposals ?? [];
$cableAllowances       = $cableAllowances ?? ['lv_ends_m' => 0, 'mv_ends_m' => 0, 'sp_m' => 0, 'total_allowance_m' => 0, 'sp_count' => 0, 'mv_500_ends' => 0, 'lv_joints' => 0];
$approvalAuthority     = $approvalAuthority ?? null;
// decision D4 (review M4): a line out of the totals (panel 13a) is not in the review queue
$unverifiedBoqItems = array_values(array_filter($boqItems, static fn(array $bi): bool => (string)($bi['verification_state'] ?? '') === 'auto_extracted'
    && !CalculationEngine::isExcludedFromTotal($bi)));
$previewDocUrl = '';
$previewDocName = '';
foreach ($documents as $d) {
    if (DocumentRepository::previewMime((string)$d['original_name']) !== null) {
        $previewDocUrl = Helpers::url('/orders/' . (int)$order['id'] . '/documents/' . (int)$d['id'] . '/view');
        $previewDocName = (string)$d['original_name'];
        break;
    }
}

$orderId = (int)$order['id'];
$currentStatus = (string)$order['status'];
$isLocked = ($currentStatus === 'approved');
$versionNo = (int)($order['version_no'] ?? 1);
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

// RN-061 §5 (review H2 / M1): $rn061Markers comes from OrderFrameChecks (public/index.php); this partial only gives the
// empty default — no check is computed in a template
require __DIR__ . '/partials/frame_checks.php';

// tabs follow the work order (owner 2026-12-08): sources → quantities → statements → exceptions → the output forms
$missing155 = count(array_filter($pre155Audit ?? [], static fn(array $c): bool => !empty($c['applicable']) && empty($c['ready'])));
// AG-5: ONE blocker count for every screen of the order (tab badge, alerts card, readiness box, frame footer, status label)
$blockerCount    = RulesEngine::approvalBlockers($warnings, $boqItems, $siteQuestionsCatalog, is_array($frameChecks ?? null) ? $frameChecks : null);
$approveBlockers = $blockerCount['total'];
$statusBlockers  = $isLocked ? null : $approveBlockers; // read by the frame header too
$statusMeta      = Helpers::statusMeta($currentStatus, $statusBlockers);
$tabs = [
    'documents'   => ['title' => 'المستندات', 'count' => count($documents)],
    'quantities'  => ['title' => 'الحفريات', 'count' => count($trenchRows) + count($qtyRows)],
    'boq'         => ['title' => 'المقايسة', 'count' => count($boqItems)],
    'materials'   => ['title' => 'موازنة المواد', 'count' => count($materials) + count($sapMatched)],
    'review'      => ['title' => 'المراجعة', 'count' => $approveBlockers], // AG-5: the same blocker count as the readiness box / «اعتمد»
    // owner 2026-12-08: «شهادة المقايسة» merged into «المقايسة» (its OLAP row + «طباعة الشهادة» live in tabs/boq.php)
    'form155'     => ['title' => 'نموذج 155', 'count' => $missing155 > 0 ? $missing155 : null], // missing documents only
    'log'         => ['title' => 'التسليم والسجل', 'count' => null],
];
$unansweredSiteCount = $blockerCount['questions'];
$packageOrder = $packageOrder ?? [];
$prePrintChecks = $prePrintChecks ?? [];
?>

<div class="page-header rn040-header">
    <div>
        <div class="rn040-crumb">
            <a href="<?= Security::e(Helpers::url('/today')) ?>">عملي اليوم</a>
            <span>/</span>
            <a href="<?= Security::e(Helpers::url('/orders')) ?>">أوامر العمل</a>
            <span>/</span>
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
        <p class="page-desc" style="margin-top:0.2rem;">
            <?php if (!empty($order['location'])): ?><?= Security::e((string)$order['location']) ?> · <?php endif; ?>
            الاستشاري: <strong data-consultant><?= Security::e(\MiPro\WorkOrderRepository::consultantName($order) ?: '—') ?></strong>
        </p>
    </div>
</div>

<!-- 3 KPI Cards (المقاول، الاستشاري، عدد البنود) -->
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

<?php require __DIR__ . '/partials/olap_official_card.php'; // «الموقف الرسمي (SEC / أولاب)» (OlapRepository) ?>

<?php require __DIR__ . '/partials/os_order_bar.php'; ?>
<section class="card">
    <nav class="tabs-nav" aria-label="أقسام أمر العمل">
        <?php foreach ($tabs as $key => $tab): ?>
            <a
                class="tab-link <?= $activeTab === $key ? 'is-active' : '' ?>"
                href="<?= Security::e(Helpers::url('/orders/' . $orderId) . '?tab=' . $key) ?>"
            >
                <?= Security::e($tab['title']) ?>
                <?php if ($tab['count'] !== null): ?><span class="tab-count num"><?= Security::e($tab['count']) ?></span><?php endif; ?>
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
        <?php elseif ($activeTab === 'form155'): ?>
            <?php require __DIR__ . '/tabs/form155.php'; ?>
        <?php else: ?>
            <?php require __DIR__ . '/tabs/log.php'; ?>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/partials/os_studio_panel.php'; ?>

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
