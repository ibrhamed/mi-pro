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
?>

<div class="page-header">
    <div>
        <div style="margin-bottom:0.3rem; font-size:0.84rem;">
            <a href="<?= Security::e(Helpers::url('/orders')) ?>">كل الأوامر</a>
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
                <button type="submit" class="btn btn-secondary" <?= $errorCount > 0 ? 'title="يجب معالجة الأخطاء الحرجة أولاً"' : '' ?>>اعتماد</button>
            </form>
        <?php endif; ?>
    </div>
</div>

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
            <!-- ========================================================= -->
            <!-- TAB 1: المراجعة (2-Column Layout + SVG Donut + Site Qs)   -->
            <!-- ========================================================= -->
            <div class="review-layout">
                <div>
                    <!-- Guided Step-by-Step Interactive Review Banner (مراجعة سريعة خطوة بخطوة بجانب المستند) -->
                    <?php if (!$isLocked && $unverifiedBoqItems !== [] && Auth::can('orders.verify')): ?>
                        <div class="sub-card" style="border-right:4px solid var(--brand); background:var(--brand-soft, #e4f2ee);">
                            <div class="section-toolbar" style="margin-bottom:0.45rem;">
                                <div>
                                    <h2 class="card-title" style="color:var(--brand);">مراجعة سريعة خطوة بخطوة (<?= Security::e(count($unverifiedBoqItems)) ?> بند مستخرج آلياً)</h2>
                                    <span class="form-hint">نعرض كل بند مستخرج آلياً بجانب الكروكي/المستند مباشرة — اضغط <strong>Enter</strong> للتأكيد والانتقال الفوري للبند التالي، أو عدّل الكمية واحفظ.</span>
                                </div>
                                <div style="display:flex; gap:0.45rem; flex-wrap:wrap;">
                                    <button type="button" id="open-guided-review" class="btn btn-primary btn-sm">⚡ ابدأ المراجعة خطوة بخطوة (<?= Security::e(count($unverifiedBoqItems)) ?>)</button>
                                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/verify-all')) ?>" style="margin:0;">
                                        <?= Security::csrfField() ?>
                                        <button type="submit" class="btn btn-secondary btn-sm">تأكيد كل المتبقي ✓</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Proactive Smart Suggestions Engine (بنود وكميات مقترحة تلقائياً من SAP والكروكي وقواعد SEC) -->
                    <?php if (!$isLocked && $smartSuggestions !== [] && Auth::can('orders.edit')): ?>
                        <?php
                        $suggTotalValue = 0.0;
                        foreach ($smartSuggestions as $sg) {
                            $suggTotalValue += (float)($sg['estimated_total'] ?? 0);
                        }
                        ?>
                        <div class="sub-card" style="border-right:4px solid var(--brand);">
                            <div class="section-toolbar" style="margin-bottom:0.7rem;">
                                <div>
                                    <h2 class="card-title">مقترحات ذكية مكتشفة تلقائياً (<?= Security::e(count($smartSuggestions)) ?> بند · <?= Security::e(number_format($suggTotalValue, 2)) ?> ر.س)</h2>
                                    <span class="form-hint">استنتج النظام هذه البنود والكميات من صرفية SAP والكروكي وأطوال الحفر — اضغط «تطبيق» لإضافتها فوراً إلى بيان الأعمال.</span>
                                </div>
                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/suggestions/apply')) ?>" style="margin:0;">
                                    <?= Security::csrfField() ?>
                                    <button type="submit" class="btn btn-primary btn-sm">⚡ تطبيق كل المقترحات (<?= Security::e(count($smartSuggestions)) ?>)</button>
                                </form>
                            </div>
                            <div class="table-wrap">
                                <table class="table">
                                    <thead>
                                        <tr>
                                            <th>البند</th>
                                            <th>الوصف والمصدر الهندسي</th>
                                            <th>التصنيف</th>
                                            <th>الكمية المقترحة</th>
                                            <th>القيمة التقديرية (ر.س)</th>
                                            <th>إجراء</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($smartSuggestions as $sg): ?>
                                            <tr>
                                                <td><span class="code"><?= Security::e((string)$sg['item_code']) ?></span></td>
                                                <td>
                                                    <strong><?= Security::e((string)$sg['description']) ?></strong>
                                                    <span class="wo-sub"><?= Security::e((string)$sg['reason']) ?></span>
                                                </td>
                                                <td><span class="badge badge-ready"><?= Security::e((string)$sg['category']) ?></span></td>
                                                <td class="num"><strong><?= Security::e((string)$sg['quantity']) ?></strong> <span class="form-hint"><?= Security::e((string)$sg['unit']) ?></span></td>
                                                <td class="num"><strong><?= Security::e(number_format((float)$sg['estimated_total'], 2)) ?></strong></td>
                                                <td>
                                                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/suggestions/apply')) ?>" style="margin:0; display:flex; gap:0.35rem; align-items:center;">
                                                        <?= Security::csrfField() ?>
                                                        <input type="hidden" name="item_code" value="<?= Security::e((string)$sg['item_code']) ?>">
                                                        <input class="input input-compact" type="number" step="0.01" min="0.01" name="custom_qty" value="<?= Security::e((string)$sg['quantity']) ?>" style="width:72px;" dir="ltr" title="عدّل الكمية قبل التطبيق إن لزم">
                                                        <button type="submit" class="btn btn-secondary btn-sm">+ تطبيق</button>
                                                    </form>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Discrepancy Resolution Engine (Executive Spec §7: حل الاختلافات بين الحصر وبيان الأعمال) -->
                    <?php if ($discrepancies !== []): ?>
                        <div class="sub-card" style="border-right:4px solid var(--review-text);">
                            <div class="section-toolbar" style="margin-bottom:0.65rem;">
                                <div>
                                    <h2 class="card-title">اختلافات الكميات بين «حصر الكميات» و«بيان الأعمال» (<?= Security::e(count($discrepancies)) ?>)</h2>
                                    <span class="form-hint">اختر حسم كل فارق باعتماد كمية الحصر أو توثيق سبب الإبقاء في سجل التدقيق.</span>
                                </div>
                            </div>
                            <div class="table-wrap">
                                <table class="table">
                                    <thead>
                                        <tr>
                                            <th>البند</th>
                                            <th>الوصف</th>
                                            <th>كمية الحصر</th>
                                            <th>كمية المقايسة</th>
                                            <th>الفرق</th>
                                            <th>قرار الحسم</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($discrepancies as $dc): ?>
                                            <tr>
                                                <td><span class="code"><?= Security::e($dc['item_code']) ?></span></td>
                                                <td><?= Security::e($dc['description']) ?></td>
                                                <td class="num"><strong><?= Security::e((string)$dc['calc_qty']) ?></strong></td>
                                                <td class="num"><?= Security::e((string)$dc['boq_qty']) ?></td>
                                                <td class="num"><span class="badge badge-review"><?= Security::e((string)$dc['diff']) ?></span></td>
                                                <td>
                                                    <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                                                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/discrepancies/apply-calc')) ?>" style="margin:0;">
                                                            <?= Security::csrfField() ?>
                                                            <input type="hidden" name="item_code" value="<?= Security::e($dc['item_code']) ?>">
                                                            <input type="hidden" name="target_qty" value="<?= Security::e((string)$dc['calc_qty']) ?>">
                                                            <button type="submit" class="btn btn-primary btn-sm">اعتماد كمية الحصر</button>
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

                    <!-- Rule-Derived Drawing Quantities (D-01 .. D-07) -->
                    <div class="sub-card">
                        <div class="section-toolbar" style="margin-bottom:0.7rem;">
                            <div>
                                <h2 class="card-title">كميات محسوبة من الكروكي بقواعد العقد (D-01..D-07)</h2>
                                <span class="form-hint">عدِّل الأعداد المقروءة من الكروكي ليحسب النظام النهايات واللحامات والاختبارات تلقائياً (D-02 / D-03 / D-04 / D-07).</span>
                            </div>
                        </div>
                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/drawing-counts/save')) ?>">
                            <?= Security::csrfField() ?>
                            <div class="form-grid-4">
                                <div class="form-group">
                                    <label class="form-label">مغذيات LV 70 (D-01)</label>
                                    <input class="input" type="number" min="0" name="lv_70_feeders" value="<?= Security::e($drawingCounts['lv_70_feeders'] ?? 0) ?>" dir="ltr">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">مغذيات LV 185 (D-01)</label>
                                    <input class="input" type="number" min="0" name="lv_185_feeders" value="<?= Security::e($drawingCounts['lv_185_feeders'] ?? 0) ?>" dir="ltr">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">مغذيات LV 300 (D-01)</label>
                                    <input class="input" type="number" min="0" name="lv_300_feeders" value="<?= Security::e($drawingCounts['lv_300_feeders'] ?? 0) ?>" dir="ltr">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">عدد الكبائن (D-01)</label>
                                    <input class="input" type="number" min="0" name="pillars_count" value="<?= Security::e($drawingCounts['pillars_count'] ?? 0) ?>" dir="ltr">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">لحامات MV 500 SP (D-03)</label>
                                    <input class="input" type="number" min="0" name="mv_500_joints" value="<?= Security::e($drawingCounts['mv_500_joints'] ?? 0) ?>" dir="ltr">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">نهايات MV 500 (D-04)</label>
                                    <input class="input" type="number" min="0" name="mv_500_terms" value="<?= Security::e($drawingCounts['mv_500_terms'] ?? 0) ?>" dir="ltr">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">اختبارات مسارات MV (D-07)</label>
                                    <input class="input" type="number" min="0" name="mv_tests_count" value="<?= Security::e($drawingCounts['mv_tests_count'] ?? 0) ?>" dir="ltr">
                                </div>
                                <div class="form-group" style="justify-content:flex-end;">
                                    <?php if (!$isLocked): ?>
                                        <button type="submit" class="btn btn-primary btn-sm">احسب وطبّق (D-02..D-07)</button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </form>
                    </div>

                    <!-- Site Questions (أسئلة الموقع) -->
                    <div class="sub-card">
                        <div class="section-toolbar" style="margin-bottom:0.75rem;">
                            <div>
                                <h2 class="card-title">أسئلة الموقع (<?= Security::e($answeredSiteCount) ?>/<?= Security::e($totalSiteCount) ?>)</h2>
                                <span class="form-hint">أجب الأسئلة الميدانية لإضافة بنودها المسعّرة تلقائياً أو استبعادها.</span>
                            </div>
                            <?php if ($answeredSiteCount < $totalSiteCount && !$isLocked): ?>
                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/site-questions/bulk-no')) ?>" style="margin:0;">
                                    <?= Security::csrfField() ?>
                                    <button type="submit" class="btn btn-secondary btn-sm">كل ما تبقّى «لا»</button>
                                </form>
                            <?php endif; ?>
                        </div>

                        <?php foreach ($siteQuestions as $sq): ?>
                            <?php $ans = $siteAnswers[$sq['key']] ?? null; ?>
                            <div class="site-q-item">
                                <div class="site-q-row">
                                    <div style="flex:1 1 260px;">
                                        <div>
                                            <span class="code"><?= Security::e($sq['item_code']) ?></span>
                                            <strong style="margin-right:0.35rem;"><?= Security::e($sq['title']) ?></strong>
                                        </div>
                                        <span class="form-hint"><?= Security::e($sq['hint']) ?></span>
                                    </div>

                                    <?php if ($ans !== null): ?>
                                        <div style="display:flex; align-items:center; gap:0.5rem;">
                                            <span class="badge <?= $ans['answer'] === 'yes' ? 'badge-approved' : 'badge-neutral' ?>">
                                                <?= $ans['answer'] === 'yes' ? ('نعم · ' . Security::e((string)$ans['quantity']) . ' ' . Security::e($sq['unit'])) : 'لا' ?>
                                            </span>
                                            <span class="form-hint"><?= Security::e((string)($ans['user_name'] ?? '')) ?></span>
                                        </div>
                                    <?php elseif (!$isLocked): ?>
                                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/site-questions/answer')) ?>" style="display:flex; gap:0.4rem; align-items:center; margin:0; flex-wrap:wrap;">
                                            <?= Security::csrfField() ?>
                                            <input type="hidden" name="question_key" value="<?= Security::e($sq['key']) ?>">
                                            <input type="hidden" name="item_code" value="<?= Security::e($sq['item_code']) ?>">
                                            <input class="input input-compact" type="number" step="0.01" min="0" name="quantity" placeholder="الكمية" dir="ltr">
                                            <span class="form-hint"><?= Security::e($sq['unit']) ?></span>
                                            <button type="submit" name="answer" value="yes" class="btn btn-primary btn-sm">أضِف</button>
                                            <button type="submit" name="answer" value="no" class="btn btn-secondary btn-sm">لا</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <!-- Warnings & Blocking Errors with One-Click Action Fix & Record Decision -->
                    <div class="section-toolbar" style="margin-top:1.25rem;">
                        <div>
                            <h2 class="card-title">الأخطاء والتنبيهات الهندسية (قواعد D-01 حتى D-15)</h2>
                            <span class="form-hint">فحص تلقائي شامل للمستندات، التصاريح، الاختبارات، الكشط، الموازنة، والمهلة — مع أزرار معالجة سريعة وقرارات موثّقة.</span>
                        </div>
                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/review/run')) ?>" style="margin:0;">
                            <?= Security::csrfField() ?>
                            <button type="submit" class="btn btn-secondary btn-sm">إعادة فحص القواعد</button>
                        </form>
                    </div>

                    <?php if ($warnings === []): ?>
                        <div class="alert alert-success">
                            ممتاز! جميع فحوصات العقد الموحد مكتملة دون أي تنبيهات مفتوحة.
                        </div>
                    <?php else: ?>
                        <div class="warning-list">
                            <?php foreach ($warnings as $w): ?>
                                <?php
                                $wCode = (string)$w['rule_code'];
                                $sevClass = match ($w['severity']) {
                                    'error'   => 'warn-error',
                                    'warning' => 'warn-warning',
                                    default   => 'warn-info',
                                };
                                $sevLabel = match ($w['severity']) {
                                    'error'   => 'يمنع الاعتماد',
                                    'warning' => 'تنبيه للمراجعة',
                                    default   => 'ملاحظة',
                                };
                                ?>
                                <article class="warning-item <?= $sevClass ?>">
                                    <div class="warning-head" style="justify-content:space-between; flex-wrap:wrap; gap:0.5rem;">
                                        <div style="display:flex; align-items:center; gap:0.5rem; flex-wrap:wrap;">
                                            <span class="badge <?= $w['severity'] === 'error' ? 'badge-error' : ($w['severity'] === 'warning' ? 'badge-review' : 'badge-ready') ?>">
                                                <?= Security::e($wCode) ?> · <?= Security::e($sevLabel) ?>
                                            </span>
                                            <strong><?= Security::e((string)$w['title']) ?></strong>
                                        </div>
                                        <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                                            <div style="display:flex; gap:0.35rem;">
                                                <?php if ($wCode === 'D-01'): ?>
                                                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/meta/autofill')) ?>" style="margin:0;">
                                                        <?= Security::csrfField() ?>
                                                        <button type="submit" class="btn btn-secondary btn-sm">✨ إكمال تلقائي</button>
                                                    </form>
                                                <?php elseif ($wCode === 'D-03B'): ?>
                                                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/reprice')) ?>" style="margin:0;">
                                                        <?= Security::csrfField() ?>
                                                        <button type="submit" class="btn btn-secondary btn-sm">🔄 إعادة تسعير</button>
                                                    </form>
                                                <?php elseif ($wCode === 'D-09' && Auth::can('orders.verify')): ?>
                                                    <a class="btn btn-primary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=boq')) ?>">مراجعة وتأكيد البنود ←</a>
                                                <?php elseif (in_array($wCode, ['D-10', 'D-10B'], true)): ?>
                                                    <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=boq')) ?>">مراجعة عدد الاختبارات ←</a>
                                                <?php elseif (in_array($wCode, ['D-11', 'D-11B', 'D-13', 'D-02A', 'D-02B'], true)): ?>
                                                    <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=documents')) ?>">فتح المرفقات ←</a>
                                                <?php elseif (in_array($wCode, ['D-12A', 'D-12B'], true)): ?>
                                                    <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=materials')) ?>">فتح موازنة المواد ←</a>
                                                <?php elseif ($wCode === 'D-08B'): ?>
                                                    <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=quantities')) ?>">تعديل العقد وسنة السعر ←</a>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <p class="warning-msg"><?= Security::e((string)$w['message']) ?></p>

                                    <details style="margin-top:0.5rem;">
                                        <summary class="form-hint" style="cursor:pointer; font-weight:600; color:var(--brand);">سجّل قرارًا موثّقًا في سجل التدقيق</summary>
                                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/decisions/add')) ?>" style="display:flex; gap:0.45rem; margin-top:0.5rem; flex-wrap:wrap;">
                                            <?= Security::csrfField() ?>
                                            <input type="hidden" name="rule_code" value="<?= Security::e((string)$w['rule_code']) ?>">
                                            <input class="input" type="text" name="decision_note" placeholder="اكتب قرار المراجع وسببه (يُسجّل باسمك وتاريخه)..." style="flex:1 1 240px;" required>
                                            <button type="submit" class="btn btn-primary btn-sm">تأكيد القرار</button>
                                        </form>
                                    </details>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <!-- Readiness Gate Table -->
                    <div class="sub-card" style="margin-top:1.25rem;">
                        <div class="section-toolbar" style="margin-bottom:0.6rem;">
                            <h3 class="card-title" style="font-size:0.95rem;">بوابة جاهزية المقايسة</h3>
                            <span class="badge <?= $errorCount === 0 ? 'badge-approved' : 'badge-error' ?>">
                                <?= $errorCount === 0 ? 'جاهز للاعتماد' : 'غير جاهز للاعتماد النهائي' ?>
                            </span>
                        </div>
                        <div class="table-wrap">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>المتطلب</th>
                                        <th>الإلزام</th>
                                        <th>الحالة</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($readinessGate as $g): ?>
                                        <tr>
                                            <td><strong><?= Security::e($g['name']) ?></strong></td>
                                            <td><span class="form-hint"><?= Security::e($g['requirement']) ?></span></td>
                                            <td><span class="badge <?= Security::e($g['class']) ?>"><?= Security::e($g['status']) ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <?php
                    $pre155Audit = $pre155Audit ?? [];
                    if ($pre155Audit !== []):
                        $appTotal = 0;
                        $appReady = 0;
                        foreach ($pre155Audit as $p155) {
                            if (!empty($p155['applicable'])) {
                                $appTotal++;
                                if (!empty($p155['ready'])) {
                                    $appReady++;
                                }
                            }
                        }
                    ?>
                        <details class="sub-card" style="margin-top:1rem;">
                            <summary style="cursor:pointer; display:flex; align-items:center; justify-content:space-between; gap:0.75rem; font-weight:700;">
                                <span>قائمة تدقيق حزمة ما قبل إجراء 155 (23 مستنداً رسمياً — <?= Security::e($appReady) ?>/<?= Security::e($appTotal) ?> منطبق ومكتمل)</span>
                                <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/form155')) ?>" target="_blank" rel="noopener">طباعة نموذج 155 والقائمة ↗</a>
                            </summary>
                            <div class="table-wrap" style="margin-top:0.75rem;">
                                <table class="table">
                                    <thead>
                                        <tr>
                                            <th style="width:45px;">م</th>
                                            <th>المستند / النموذج</th>
                                            <th>الحالة التلقائية</th>
                                            <th>توجيه التدقيق</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($pre155Audit as $p155): ?>
                                            <?php
                                            $pBadge = empty($p155['applicable'])
                                                ? 'badge-neutral'
                                                : (!empty($p155['ready']) ? 'badge-approved' : 'badge-review');
                                            ?>
                                            <tr>
                                                <td class="num"><?= Security::e($p155['num']) ?></td>
                                                <td><strong><?= Security::e($p155['label']) ?></strong></td>
                                                <td><span class="badge <?= $pBadge ?>"><?= Security::e($p155['status']) ?></span></td>
                                                <td class="form-hint"><?= Security::e($p155['note']) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    <?php endif; ?>
                </div>

                <!-- Sticky Side Card: جاهزية المقايسة (SVG Donut) -->
                <aside class="readiness-aside">
                    <h3 class="card-title" style="margin-bottom:0.85rem;">جاهزية المقايسة</h3>

                    <div class="donut-wrap">
                        <svg class="donut-svg" viewBox="0 0 76 76" aria-hidden="true">
                            <circle class="donut-bg" cx="38" cy="38" r="30"></circle>
                            <circle
                                class="donut-fg <?= Security::e($scoreClass) ?>"
                                cx="38" cy="38" r="30"
                                stroke-dasharray="<?= Security::e($donutDash) ?> <?= Security::e(round($donutCircumference, 1)) ?>"
                            ></circle>
                            <text x="38" y="42" text-anchor="middle" fill="currentColor" font-size="16" font-weight="700"><?= Security::e($readinessScore) ?>%</text>
                        </svg>
                        <div>
                            <strong style="display:block; font-size:0.98rem;">
                                <?= $readinessScore >= 90 ? 'مكتملة وجاهزة' : ('باقي ' . Security::e(count($warnings)) . ' ملاحظات') ?>
                            </strong>
                            <span class="form-hint"><?= Security::e($statusMeta['label']) ?> · v<?= Security::e($versionNo) ?></span>
                        </div>
                    </div>

                    <div class="check-list">
                        <div class="check-row">
                            <span>بيان الأعمال</span>
                            <strong><?= Security::e(count($boqItems)) ?> بند</strong>
                        </div>
                        <div class="check-row">
                            <span>أسئلة الموقع</span>
                            <strong class="num"><?= Security::e($answeredSiteCount) ?>/<?= Security::e($totalSiteCount) ?></strong>
                        </div>
                        <div class="check-row">
                            <span>المواد (SAP)</span>
                            <strong><?= count($materials) + count($sapMatched) > 0 ? 'تمام (' . (count($materials) + count($sapMatched)) . ')' : '—' ?></strong>
                        </div>
                        <div class="check-row">
                            <span>الأخطاء الحرجة</span>
                            <strong style="color:<?= $errorCount > 0 ? 'var(--danger-text)' : 'var(--brand)' ?>;"><?= $errorCount > 0 ? ($errorCount . ' مفتوح') : 'لا يوجد' ?></strong>
                        </div>
                        <div class="check-row">
                            <span>الاعتماد</span>
                            <strong><?= $isLocked ? ('إصدار ' . $versionNo) : '—' ?></strong>
                        </div>
                    </div>

                    <div style="display:flex; flex-direction:column; gap:0.5rem;">
                        <a class="btn btn-primary btn-block" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/xlsx')) ?>">ملف «حساب كميات 2026» الرسمي</a>
                        <a class="btn btn-secondary btn-block" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/print')) ?>" target="_blank" rel="noopener">بيان الأعمال PDF / طباعة</a>
                        <a class="btn btn-secondary btn-block" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=boq')) ?>">عرض بيان الأعمال</a>
                    </div>

                    <?php if (!$isLocked): ?>
                        <p class="form-hint" style="margin:0.7rem 0 0; text-align:center;">ملفات المسودة تحمل علامة «غير معتمدة» حتى الاعتماد.</p>
                    <?php endif; ?>
                </aside>
            </div>

        <?php elseif ($activeTab === 'documents'): ?>
            <!-- ========================================================= -->
            <!-- TAB 2: المستندات + OCR                                     -->
            <!-- ========================================================= -->
            <div class="section-toolbar">
                <div>
                    <h2 class="card-title">مستندات أمر العمل والقراءة التلقائية (Excel / OCR)</h2>
                    <p class="form-hint" style="margin:0.2rem 0 0;">ارفع الكروكي، صرفية SAP، ونموذج حساب الكميات؛ يقوم النظام بالقراءة والتحليل تلقائياً.</p>
                </div>
                <div style="display:flex; gap:0.45rem; flex-wrap:wrap;">
                    <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/templates/sap')) ?>">قالب صرفية SAP</a>
                    <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/templates/qty-calc')) ?>">قالب حساب الكميات</a>
                </div>
            </div>

            <!-- Inline Multi-File Drag-Drop Zone Directly Inside Order -->
            <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                <form id="order-dropzone" class="dropzone" method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/upload-batch')) ?>" enctype="multipart/form-data" style="margin-bottom:1rem; padding:1.25rem;">
                    <?= Security::csrfField() ?>
                    <h3 style="margin:0 0 0.35rem; font-size:1rem;">اسحب ملفات إضافية لهذا الأمر هنا أو اخترها</h3>
                    <p style="margin:0 0 0.7rem; font-size:0.86rem; color:var(--text-muted);">يتعرّف النظام تلقائياً على الكروكي وصرفية SAP وحساب الكميات، يقرأها، يكمل بيانات الأمر الناقصة، ويجهّز المقترحات فوراً.</p>
                    <label class="btn btn-primary btn-sm" style="cursor:pointer;">
                        + اختر ملفات (رفع وتحليل فوري)
                        <input id="order-batch-input" type="file" name="batch_files[]" multiple accept=".pdf,.png,.jpg,.jpeg,.webp,.xlsx,.csv" style="display:none;">
                    </label>
                    <div id="order-batch-status" class="form-hint" style="margin-top:0.45rem;"></div>
                </form>
                <script>
                (function () {
                    var dz = document.getElementById('order-dropzone');
                    var inp = document.getElementById('order-batch-input');
                    var st = document.getElementById('order-batch-status');
                    if (!dz || !inp) return;
                    function go() {
                        if (inp.files && inp.files.length > 0) {
                            st.textContent = 'جاري رفع وقراءة ' + inp.files.length + ' ملف وتحديث المقايسة تلقائياً...';
                            dz.submit();
                        }
                    }
                    inp.addEventListener('change', go);
                    ['dragenter', 'dragover'].forEach(function (ev) {
                        dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.add('is-over'); });
                    });
                    ['dragleave', 'drop'].forEach(function (ev) {
                        dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.remove('is-over'); });
                    });
                    dz.addEventListener('drop', function (e) {
                        if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
                            inp.files = e.dataTransfer.files;
                            go();
                        }
                    });
                })();
                </script>
            <?php endif; ?>

            <form class="sub-card" method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/upload')) ?>" enctype="multipart/form-data">
                <?= Security::csrfField() ?>
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="doc_type">نوع المستند</label>
                        <select class="select" id="doc_type" name="doc_type">
                            <?php foreach (DocumentRepository::DOC_TYPES as $tKey => $tLabel): ?>
                                <option value="<?= Security::e($tKey) ?>"><?= Security::e($tLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="document_file">اختر الملف (PDF, PNG, JPG, XLSX, CSV)</label>
                        <input class="input" type="file" id="document_file" name="document_file" accept=".pdf,.png,.jpg,.jpeg,.webp,.xlsx,.csv" required>
                    </div>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">رفع المستند وتحليله</button>
                </div>
            </form>

            <?php if ($documents === []): ?>
                <div class="empty-state" style="padding:1.75rem;">
                    <h3>لا توجد مستندات مرفوعة بعد</h3>
                    <p>ارفع ملف الكروكي (PDF/صورة) أو ملف صرفية SAP أو نموذج حساب الكميات (Excel/CSV).</p>
                </div>
            <?php else: ?>
                <div class="table-wrap" style="margin-top:1rem;">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>اسم الملف</th>
                                <th>النوع</th>
                                <th>الحجم</th>
                                <th>حالة القراءة</th>
                                <th>تاريخ الرفع</th>
                                <th>إجراءات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($documents as $doc): ?>
                                <tr>
                                    <td><strong><?= Security::e((string)$doc['original_name']) ?></strong></td>
                                    <td><?= Security::e(DocumentRepository::docTypeLabel((string)$doc['doc_type'])) ?></td>
                                    <td class="num"><?= Security::e(DocumentRepository::formatBytes((int)$doc['file_size'])) ?></td>
                                    <td>
                                        <span class="badge <?= $doc['parse_status'] === 'failed' ? 'badge-error' : ($doc['parse_status'] === 'pending' ? 'badge-neutral' : 'badge-approved') ?>">
                                            <?= Security::e((string)$doc['parse_status']) ?>
                                        </span>
                                        <?php if (!empty($doc['parse_summary'])): ?>
                                            <span class="wo-sub"><?= Security::e((string)$doc['parse_summary']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="num"><?= Security::e(Helpers::formatDateTime((string)$doc['created_at'])) ?></td>
                                    <td>
                                        <div style="display:flex; gap:0.35rem; flex-wrap:wrap;">
                                            <?php
                                            $docExt = strtolower(pathinfo((string)$doc['original_name'], PATHINFO_EXTENSION));
                                            if (in_array($docExt, ['pdf', 'png', 'jpg', 'jpeg', 'webp'], true)):
                                            ?>
                                                <a class="btn btn-primary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/' . (int)$doc['id'] . '/view')) ?>" target="_blank" rel="noopener">معاينة</a>
                                            <?php endif; ?>
                                            <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/' . (int)$doc['id'] . '/download')) ?>">تنزيل</a>
                                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/' . (int)$doc['id'] . '/parse')) ?>" style="margin:0;">
                                                <?= Security::csrfField() ?>
                                                <button type="submit" class="btn btn-secondary btn-sm">قراءة / OCR</button>
                                            </form>
                                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/' . (int)$doc['id'] . '/delete')) ?>" style="margin:0;" onsubmit="return confirm('حذف هذا المستند؟');">
                                                <?= Security::csrfField() ?>
                                                <button type="submit" class="btn btn-danger-outline btn-sm">حذف</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if ($ocrResults !== []): ?>
                <div style="margin-top:1.5rem;">
                    <h3 class="card-title" style="margin-bottom:0.85rem;">نتائج قراءة الكروكي والمستندات (OCR)</h3>
                    <?php foreach ($ocrResults as $ocr): ?>
                        <?php
                        $detectedItems = json_decode((string)($ocr['extracted_items_json'] ?? '[]'), true);
                        if (!is_array($detectedItems)) {
                            $detectedItems = [];
                        }
                        ?>
                        <div class="sub-card" style="margin-bottom:1rem;">
                            <div class="log-top">
                                <strong><?= Security::e((string)$ocr['original_name']) ?></strong>
                                <div class="log-meta">
                                    المحرك: <span class="code"><?= Security::e((string)$ocr['engine']) ?></span>
                                    · الثقة: <strong><?= Security::e((int)$ocr['confidence']) ?>%</strong>
                                    <?php if (!empty($ocr['detected_wo_number'])): ?>
                                        · رقم الأمر: <span class="code"><?= Security::e((string)$ocr['detected_wo_number']) ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($ocr['detected_wo_type'])): ?>
                                        · النوع: <span class="code"><?= Security::e((string)$ocr['detected_wo_type']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <?php if ($detectedItems !== []): ?>
                                <div style="margin:0.5rem 0 0.75rem; display:flex; gap:0.4rem; flex-wrap:wrap; align-items:center;">
                                    <?php foreach ($detectedItems as $di): ?>
                                        <span class="badge badge-ready">
                                            <?= Security::e((string)($di['code'] ?? '')) ?>
                                            <?= !empty($di['qty']) ? ': ' . Security::e((string)$di['qty']) : '' ?>
                                        </span>
                                    <?php endforeach; ?>
                                    <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/' . (int)$ocr['document_id'] . '/ocr-to-trench')) ?>" style="margin:0;">
                                            <?= Security::csrfField() ?>
                                            <button type="submit" class="btn btn-primary btn-sm">نقل أطوال الكروكي إلى جدول الحفريات ←</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/' . (int)$ocr['document_id'] . '/ocr-manual')) ?>">
                                <?= Security::csrfField() ?>
                                <div class="form-group">
                                    <label class="form-label">النص المستخرج (قابل للمراجعة والتصحيح وإعادة التحليل)</label>
                                    <textarea class="textarea" name="ocr_text" rows="4"><?= Security::e((string)($ocr['extracted_text'] ?? '')) ?></textarea>
                                </div>
                                <div class="form-actions" style="margin-top:0.65rem;">
                                    <button type="submit" class="btn btn-secondary btn-sm">حفظ النص وإعادة استخراج البيانات</button>
                                </div>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

        <?php elseif ($activeTab === 'quantities'): ?>
            <!-- Creative One-Click Smart Scenario BOQ Builder (بناء مقايسة كاملة بضغطة واحدة) -->
            <?php if (!$isLocked && Auth::can('orders.edit')): ?>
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
                                <label class="form-label">سيناريو أمر العمل</label>
                                <select class="select" name="scenario">
                                    <option value="mv_network_460">استبدال / تمديد شبكة جهد متوسط (460 / 441)</option>
                                    <option value="lv_service_402">إيصال خدمة / عدادات جهد منخفض (402 / 804)</option>
                                    <option value="lv_feeder_430">تعزيز مغذي جهد منخفض 300مم² (430)</option>
                                    <option value="substation_450">ربط محطة / محول + مواسير عبور (450)</option>
                                    <option value="fault_repair_mv">طوارئ / إصلاح عطل كابل ج.متوسط (490 / 434)</option>
                                    <option value="fault_repair_lv">طوارئ / إصلاح عطل كابل ج.منخفض (490)</option>
                                </select>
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
                                    <input class="input" type="number" step="0.5" min="1" name="length_m" value="120" placeholder="الطول (م)" dir="ltr">
                                    <input class="input" type="number" min="1" max="16" name="cables" value="2" placeholder="الكابلات" dir="ltr" style="max-width:85px;">
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="form-label">عرض الشارع المصان (إن وُجد)</label>
                                <div style="display:flex; gap:0.4rem; align-items:center;">
                                    <input class="input" type="number" step="0.5" min="0" name="protected_width" value="2" placeholder="2م" dir="ltr" style="max-width:80px;">
                                    <button type="submit" class="btn btn-primary btn-sm" style="flex:1;">⚡ ابنِ المقايسة فوراً</button>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            <?php endif; ?>

            <!-- Order Metadata Editor (بيانات أمر العمل) -->
            <div class="sub-card">
                <div class="section-toolbar" style="margin-bottom:0.75rem;">
                    <h2 class="card-title">بيانات أمر العمل والمنطقة والعقد</h2>
                    <div style="display:flex; gap:0.45rem; flex-wrap:wrap;">
                        <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/meta/autofill')) ?>" style="margin:0;">
                                <?= Security::csrfField() ?>
                                <button type="submit" class="btn btn-secondary btn-sm">✨ إكمال تلقائي للناقص</button>
                            </form>
                        <?php endif; ?>
                        <button type="submit" form="meta-update-form" class="btn btn-primary btn-sm">حفظ البيانات</button>
                    </div>
                </div>
                <form id="meta-update-form" method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/meta/update')) ?>">
                <?= Security::csrfField() ?>
                <div class="form-grid-4">
                    <div class="form-group">
                        <label class="form-label">النوع</label>
                        <input class="input" type="text" name="wo_type" value="<?= Security::e((string)$order['wo_type']) ?>" dir="ltr">
                    </div>
                    <div class="form-group">
                        <label class="form-label">العقد وقائمة الأسعار</label>
                        <input class="input" type="text" name="contract_no" list="meta-contracts" value="<?= Security::e((string)($order['contract_no'] ?? '')) ?>" dir="ltr">
                        <datalist id="meta-contracts">
                            <?php foreach ($contracts as $con): ?>
                                <option value="<?= Security::e((string)$con['contract_no']) ?>"><?= Security::e((string)$con['contractor_name']) ?></option>
                            <?php endforeach; ?>
                        </datalist>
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
                        <label class="form-label">سنة قائمة الأسعار</label>
                        <select class="select" name="price_year">
                            <?php $curYr = \MiPro\CatalogRepository::detectPriceYear($order); ?>
                            <option value="2026" <?= $curYr === 2026 ? 'selected' : '' ?>>العقد الموحد 2026</option>
                            <option value="2021" <?= $curYr === 2021 ? 'selected' : '' ?>>العقد الموحد 2021 / العدادات</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">تاريخ التسليم</label>
                        <input class="input" type="date" name="delivery_date" value="<?= Security::e((string)($order['delivery_date'] ?? '')) ?>" dir="ltr">
                    </div>
                </div>
                </form>
            </div>

            <!-- ========================================================= -->
            <!-- TAB 3: حساب الكميات (Trench Excavation Rules R-04..R-11)  -->
            <!-- ========================================================= -->
            <div class="section-toolbar">
                <div>
                    <h2 class="card-title">طول الحفرية وعدد الكابلات (نموذج حساب الكميات 2026)</h2>
                    <p class="form-hint" style="margin:0.2rem 0 0;">أدخل مقاطع الحفر ثم اضغط «احسب المقايسة بقواعد العقد» لتوليد بنود الحفر والإعادة (R-04 إلى R-11) تلقائياً.</p>
                </div>
                <?php if ($trenchRows !== [] && !$isLocked): ?>
                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/trench/calculate')) ?>" style="margin:0;">
                        <?= Security::csrfField() ?>
                        <button type="submit" class="btn btn-primary">احسب المقايسة بقواعد العقد (R-04..R-11)</button>
                    </form>
                <?php endif; ?>
            </div>

            <?php if (!$isLocked): ?>
                <form class="sub-card" method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/trench/add')) ?>">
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
                            <label class="form-label">كابلات منخفض / متوسط</label>
                            <div style="display:flex; gap:0.4rem;">
                                <input class="input" type="number" min="0" name="lv_cables" placeholder="منخفض" value="0" dir="ltr">
                                <input class="input" type="number" min="0" name="mv_cables" placeholder="متوسط" value="1" dir="ltr">
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label">الطول (م) <span class="required">*</span></label>
                            <input class="input" type="number" step="0.01" min="0.01" name="length_m" placeholder="مثال: 120" dir="ltr" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">عرض الشارع المصان (م)</label>
                            <input class="input" type="number" step="0.01" min="0" name="protected_width" value="0" dir="ltr">
                        </div>
                        <div class="form-group">
                            <label class="form-label">استخدام الفرادة</label>
                            <select class="select" name="use_paver">
                                <option value="0">لا</option>
                                <option value="1">نعم (فرادة 306010004)</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">عرض البلاط (م)</label>
                            <input class="input" type="number" step="0.01" min="0" name="tile_width" value="0" dir="ltr">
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
                        <button type="submit" class="btn btn-primary btn-sm">+ صف حفرية</button>
                    </div>
                </form>
            <?php endif; ?>

            <?php if ($trenchRows !== []): ?>
                <div class="table-wrap" style="margin-bottom:1.5rem;">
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
                                <th>إجراء</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($trenchRows as $ti => $tr): ?>
                                <tr>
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
                                        <?php if (!$isLocked): ?>
                                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/trench/' . (int)$tr['id'] . '/delete')) ?>" style="margin:0;">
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

            <hr style="border:none; border-top:1px solid var(--border); margin:1.25rem 0;">

            <!-- Quick Entry: Micro-Trenching, HDD, Cables, Joints & Terminations -->
            <?php if (!$isLocked): ?>
                <form class="sub-card" method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/extras/save')) ?>">
                    <?= Security::csrfField() ?>
                    <div class="section-toolbar" style="margin-bottom:0.7rem;">
                        <div>
                            <h3 class="card-title">الحفريات الدقيقة · الحفر الأفقي (HDD) · التمديد واللحامات والنهايات</h3>
                            <span class="form-hint">أدخل الكميات المنفذة فقط واضغط «إضافة إلى بيان الأعمال» ليتم تسعيرها تلقائياً من كتالوج العقد.</span>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm">إضافة إلى بيان الأعمال</button>
                    </div>
                    <div class="form-grid-4">
                        <div class="form-group"><label class="form-label">حفرية دقيقة LV (301020001)</label><input class="input" type="number" step="0.01" min="0" name="extra_301020001" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">حفرية دقيقة MV (301020002)</label><input class="input" type="number" step="0.01" min="0" name="extra_301020002" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">حفر أفقي 1 ماسورة (302020001)</label><input class="input" type="number" step="0.01" min="0" name="extra_302020001" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">حفر أفقي 2 ماسورة (302020002)</label><input class="input" type="number" step="0.01" min="0" name="extra_302020002" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">حفر أفقي 4 ماسورة (302020003)</label><input class="input" type="number" step="0.01" min="0" name="extra_302020003" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">حفر أفقي 6 ماسورة (302020004)</label><input class="input" type="number" step="0.01" min="0" name="extra_302020004" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">تمديد LV 185 (304010101)</label><input class="input" type="number" step="0.01" min="0" name="extra_304010101" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">تمديد LV 300 (304010102)</label><input class="input" type="number" step="0.01" min="0" name="extra_304010102" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">تمديد MV 300 (304010201)</label><input class="input" type="number" step="0.01" min="0" name="extra_304010201" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">تمديد MV 500 (304010202)</label><input class="input" type="number" step="0.01" min="0" name="extra_304010202" placeholder="متر" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">لحامات MV 500 (305020102)</label><input class="input" type="number" step="1" min="0" name="extra_305020102" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">نهايات MV 500 (305020402)</label><input class="input" type="number" step="1" min="0" name="extra_305020402" placeholder="عدد" dir="ltr"></div>
                    </div>
                </form>

                <!-- Quick Entry: SEC Soil, Asphalt & Compaction Lab Tests Certificate -->
                <form class="sub-card" method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/lab-tests/save')) ?>">
                    <?= Security::csrfField() ?>
                    <div class="section-toolbar" style="margin-bottom:0.7rem;">
                        <div>
                            <h3 class="card-title">شهادة اختبارات التربة والإسفلت والدك (المختبر)</h3>
                            <span class="form-hint">أدخل أعداد العينات من شهادة المختبر المعتمدة لتسعيرها تلقائياً وفق قائمة أسعار العقد (<?= Security::e(\MiPro\CatalogRepository::detectPriceYear($order)) ?>).</span>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm">إضافة بنود المختبر</button>
                    </div>
                    <div class="form-grid-4">
                        <div class="form-group"><label class="form-label">دك التربة الحقلية (307010005)</label><input class="input" type="number" step="1" min="0" name="lab_307010005" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">تصنيف التربة (307010001)</label><input class="input" type="number" step="1" min="0" name="lab_307010001" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">بروكتر Proctor (307010002)</label><input class="input" type="number" step="1" min="0" name="lab_307010002" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">تقييم رش MC1/RC2 (307020001)</label><input class="input" type="number" step="1" min="0" name="lab_307020001" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">دك الإسفلت قوالب (307040001)</label><input class="input" type="number" step="1" min="0" name="lab_307040001" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">نسبة الإسفلت (307040002)</label><input class="input" type="number" step="1" min="0" name="lab_307040002" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">اختبار مارشال (307040003)</label><input class="input" type="number" step="1" min="0" name="lab_307040003" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">هبوط الخرسانة (307030001)</label><input class="input" type="number" step="1" min="0" name="lab_307030001" placeholder="عدد" dir="ltr"></div>
                        <div class="form-group"><label class="form-label">قوالب وكسر الخرسانة (307030002)</label><input class="input" type="number" step="1" min="0" name="lab_307030002" placeholder="عدد" dir="ltr"></div>
                    </div>
                </form>
            <?php endif; ?>

            <div class="section-toolbar">
                <div>
                    <h3 class="card-title">بنود حصر الكميات المستوردة / الإضافية</h3>
                    <span class="form-hint">السطور المستخرجة من ملف Excel «حساب الكميات» أو المدخلة مباشرة.</span>
                </div>
                <?php if ($qtyRows !== [] && !$isLocked): ?>
                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/quantities/sync-boq')) ?>" style="margin:0;">
                        <?= Security::csrfField() ?>
                        <button type="submit" class="btn btn-secondary btn-sm">ترحيل إلى بيان الأعمال</button>
                    </form>
                <?php endif; ?>
            </div>

            <?php if (!$isLocked): ?>
                <form class="sub-card" method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/quantities/add')) ?>">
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
                            <input class="input" type="number" step="0.001" min="0" name="sketch_qty" dir="ltr" value="0">
                        </div>
                        <div class="form-group">
                            <label class="form-label">الكمية المحسوبة</label>
                            <input class="input" type="number" step="0.001" min="0" name="calc_qty" dir="ltr" value="0" required>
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
                                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/quantities/' . (int)$qr['id'] . '/delete')) ?>" style="margin:0;">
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

        <?php elseif ($activeTab === 'boq'): ?>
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
                            <input class="input" type="number" step="0.001" min="0.001" id="boq_qty" name="quantity" dir="ltr" value="1" required>
                        </div>

                        <div class="form-group">
                            <label class="form-label" for="boq_notes">ملاحظات البند</label>
                            <input class="input" type="text" id="boq_notes" name="notes" placeholder="اختياري...">
                        </div>

                        <div class="form-group">
                            <label class="form-label">سعر المقاول (اختياري للتعديل)</label>
                            <input class="input" type="number" step="0.01" min="0" name="contractor_unit_price" dir="ltr" placeholder="تلقائي من الكتالوج">
                        </div>

                        <div class="form-group">
                            <label class="form-label">سعر الاستشاري (اختياري للتعديل)</label>
                            <input class="input" type="number" step="0.01" min="0" name="consultant_unit_price" dir="ltr" placeholder="تلقائي من الكتالوج">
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
                                            <input class="input input-compact" form="<?= Security::e($formId) ?>" type="number" step="0.001" min="0.001" name="quantity" value="<?= Security::e((string)$bi['quantity']) ?>" dir="ltr">
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($isLocked): ?>
                                            <span class="num"><?= Security::e(number_format((float)$bi['contractor_unit_price'], 2)) ?></span>
                                        <?php else: ?>
                                            <input class="input input-compact" form="<?= Security::e($formId) ?>" type="number" step="0.01" min="0" name="contractor_unit_price" value="<?= Security::e((string)$bi['contractor_unit_price']) ?>" dir="ltr">
                                        <?php endif; ?>
                                    </td>
                                    <td class="num"><strong><?= Security::e(number_format((float)$bi['contractor_line_total'], 2)) ?></strong></td>
                                    <td>
                                        <?php if ($isLocked): ?>
                                            <span class="num"><?= Security::e(number_format((float)$bi['consultant_unit_price'], 2)) ?></span>
                                        <?php else: ?>
                                            <input class="input input-compact" form="<?= Security::e($formId) ?>" type="number" step="0.01" min="0" name="consultant_unit_price" value="<?= Security::e((string)$bi['consultant_unit_price']) ?>" dir="ltr">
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
                                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/' . (int)$bi['id'] . '/delete')) ?>" style="margin:0;" onsubmit="return confirm('حذف هذا البند؟');">
                                                    <?= Security::csrfField() ?>
                                                    <button type="submit" class="btn btn-danger-outline btn-sm">حذف</button>
                                                </form>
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

        <?php elseif ($activeTab === 'materials'): ?>
            <!-- ========================================================= -->
            <!-- TAB 5: المواد (Order Material Balance + Central SAP)      -->
            <!-- ========================================================= -->
            <h2 class="card-title" style="margin-bottom:0.85rem;">موازنة المواد وصرفية SAP لأمر العمل</h2>

            <?php if ($reverseMatSuggestions !== []): ?>
                <div class="sub-card" style="border-right:4px solid var(--brand); margin-bottom:1rem;">
                    <h3 class="card-title" style="margin-bottom:0.35rem;">مواد SAP مقترحة عكسياً من بنود بيان الأعمال (<?= Security::e(count($reverseMatSuggestions)) ?>)</h3>
                    <p class="form-hint" style="margin:0 0 0.65rem;">رصد النظام بنود أعمال في المقايسة دون مواد SAP مطابقة لها في كشف المواد — اضغط «+ إضافة للمواد» لتسجيلها ومراجعة الصافي مع المستودع.</p>
                    <div class="table-wrap">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>كود المادة (SAP)</th>
                                    <th>البند المقابل</th>
                                    <th>الوصف</th>
                                    <th>الكمية المتوقعة</th>
                                    <th>إجراء</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($reverseMatSuggestions as $rm): ?>
                                    <tr>
                                        <td><span class="code"><?= Security::e((string)$rm['material_code']) ?></span></td>
                                        <td><span class="code"><?= Security::e((string)$rm['boq_code']) ?></span></td>
                                        <td><?= Security::e((string)$rm['label']) ?></td>
                                        <td class="num"><strong><?= Security::e((string)$rm['expected_qty']) ?></strong></td>
                                        <td>
                                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/materials/add')) ?>" style="margin:0;">
                                                <?= Security::csrfField() ?>
                                                <input type="hidden" name="material_code" value="<?= Security::e((string)$rm['material_code']) ?>">
                                                <input type="hidden" name="description" value="<?= Security::e((string)$rm['label']) ?>">
                                                <input type="hidden" name="unit" value="<?= str_starts_with((string)$rm['boq_code'], '304') ? 'M' : 'KIT' ?>">
                                                <input type="hidden" name="disbursed_qty" value="<?= Security::e((string)$rm['expected_qty']) ?>">
                                                <input type="hidden" name="returned_qty" value="0">
                                                <input type="hidden" name="unit_cost" value="0">
                                                <input type="hidden" name="notes" value="مقترح عكسي من بند <?= Security::e((string)$rm['boq_code']) ?> — راجع صافي المستودع">
                                                <button type="submit" class="btn btn-secondary btn-sm">+ إضافة للمواد</button>
                                            </form>
                                        </td>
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
                            <input class="input" type="number" step="0.001" min="0" name="disbursed_qty" dir="ltr" value="0" style="flex:1;">
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">المرتجع / التكلفة</label>
                        <div style="display:flex; gap:0.4rem;">
                            <input class="input" type="number" step="0.001" min="0" name="returned_qty" dir="ltr" value="0" style="flex:1;">
                            <input class="input" type="number" step="0.01" min="0" id="mat_cost_in" name="unit_cost" dir="ltr" value="0" style="flex:1;">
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
                                o.textContent = m.material_code + ' — ' + m.description + ' (' + m.unit + ' | ' + m.unit_price + ' ر.س)';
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
                                    <td><span class="code"><?= Security::e((string)$mat['material_code']) ?></span></td>
                                    <td><?= Security::e((string)$mat['description']) ?></td>
                                    <td><?= Security::e((string)$mat['unit']) ?></td>
                                    <td class="num"><?= Security::e((string)$mat['disbursed_qty']) ?></td>
                                    <td class="num"><?= Security::e((string)$mat['returned_qty']) ?></td>
                                    <td class="num"><strong><?= Security::e((string)$mat['net_qty']) ?></strong></td>
                                    <td class="num"><?= Security::e(Helpers::formatMoney($mat['unit_cost'])) ?></td>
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
                                        <td><span class="code"><?= Security::e((string)$sm['material_code']) ?></span></td>
                                        <td><?= Security::e((string)$sm['description']) ?></td>
                                        <td><?= Security::e((string)$sm['unit']) ?></td>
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

        <?php else: ?>
            <!-- ========================================================= -->
            <!-- TAB 6: التسليم والسجل (Delivery + Versions + Decisions + Log) -->
            <!-- ========================================================= -->
            <div class="sub-card">
                <div class="section-toolbar" style="margin-bottom:0.75rem;">
                    <div>
                        <h2 class="card-title">
                            <?= $isLocked ? 'ملفات التسليم — النسخة المعتمدة (v' . $versionNo . ')' : 'ملفات التسليم — مسودة (عليها علامة «غير معتمدة»)' ?>
                        </h2>
                        <span class="form-hint">تصدير مباشر من البيانات المعتمدة بدون حسابات منفصلة.</span>
                    </div>
                </div>
                <div style="display:flex; gap:0.6rem; flex-wrap:wrap;">
                    <a class="btn btn-primary" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/xlsx')) ?>">ملف «حساب كميات عقد 2026» الرسمي (7 أوراق)</a>
                    <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/print')) ?>" target="_blank" rel="noopener">بيان الأعمال PDF / للطباعة</a>
                    <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/form155')) ?>" target="_blank" rel="noopener">نموذج 155 + قائمة التدقيق (23) + بطاقة الموقع</a>
                    <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/certificate')) ?>" target="_blank" rel="noopener">شهادة المقايسة والمستخلص (PDF)</a>
                </div>
                <?php if (is_array($approvalAuthority)): ?>
                    <div style="margin-top:0.85rem; padding:0.65rem 0.85rem; border-radius:8px; background:var(--surface-2, #fafaf8); border:1px solid var(--border); font-size:0.86rem;">
                        <strong>صلاحية الاعتماد (إجراء 3-2-2):</strong> <?= Security::e((string)$approvalAuthority['level']) ?>
                        <span class="form-hint"> — <?= Security::e((string)$approvalAuthority['note']) ?></span>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Status Transition Form (Zero-Compromise: RBAC-Gated, No Unsafe Force Bypass) -->
            <form class="status-bar" method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/status')) ?>" style="margin-bottom:1.25rem;">
                <?= Security::csrfField() ?>
                <div class="form-group">
                    <label class="form-label" for="to_status">تغيير الحالة</label>
                    <select class="select" id="to_status" name="to_status">
                        <option value="review" <?= $currentStatus === 'review' ? 'selected' : '' ?>>تحتاج مراجعة</option>
                        <option value="ready" <?= $currentStatus === 'ready' ? 'selected' : '' ?>>جاهزة للاعتماد</option>
                        <?php if (Auth::can('orders.approve')): ?>
                            <option value="approved" <?= $currentStatus === 'approved' ? 'selected' : '' ?>>معتمدة (يُشترط 0 أخطاء حرجة)</option>
                        <?php endif; ?>
                    </select>
                </div>
                <div class="form-group note-group">
                    <label class="form-label" for="note">ملاحظة التغيير / الاعتماد</label>
                    <input class="input" type="text" id="note" name="note" maxlength="1000" placeholder="وثّق سبب التغيير أو الاعتماد...">
                </div>
                <button type="submit" class="btn btn-primary">تحديث الحالة</button>
            </form>

            <!-- End-to-End Financial Lifecycle: Certificate -> Extract -> Collection -->
            <div class="sub-card" style="margin-bottom:1.25rem;">
                <div class="section-toolbar" style="margin-bottom:0.75rem;">
                    <div>
                        <h3 class="card-title">دورة الشهادة والمستخلص والتحصيل</h3>
                        <span class="form-hint">كل حدث يحتفظ بتاريخه المستقل؛ الحقول الفارغة تبقى فارغة دون تحويلها لأصفار.</span>
                    </div>
                    <span class="badge badge-approved">
                        <?= Security::e(LifecycleRepository::statusLabel((string)($lifecycle['collection_status'] ?? 'pending'))) ?>
                    </span>
                </div>

                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/lifecycle/save')) ?>">
                    <?= Security::csrfField() ?>
                    <div class="form-grid-4">
                        <div class="form-group">
                            <label class="form-label">رقم الشهادة (Certificate)</label>
                            <input class="input" type="text" name="certificate_no" value="<?= Security::e((string)($lifecycle['certificate_no'] ?? '')) ?>" dir="ltr">
                        </div>
                        <div class="form-group">
                            <label class="form-label">تاريخ الشهادة</label>
                            <input class="input" type="date" name="certificate_date" value="<?= Security::e((string)($lifecycle['certificate_date'] ?? '')) ?>" dir="ltr">
                        </div>
                        <div class="form-group">
                            <label class="form-label">قيمة الشهادة (ر.س)</label>
                            <input class="input" type="number" step="0.01" min="0" name="certificate_amount" value="<?= Security::e($lifecycle['certificate_amount'] !== null ? (string)$lifecycle['certificate_amount'] : '') ?>" placeholder="<?= Security::e((string)$contractorTotal) ?>" dir="ltr">
                        </div>
                        <div class="form-group">
                            <label class="form-label">رقم المستخلص (Extract)</label>
                            <input class="input" type="text" name="extract_no" value="<?= Security::e((string)($lifecycle['extract_no'] ?? '')) ?>" dir="ltr">
                        </div>

                        <div class="form-group">
                            <label class="form-label">تاريخ المستخلص</label>
                            <input class="input" type="date" name="extract_date" value="<?= Security::e((string)($lifecycle['extract_date'] ?? '')) ?>" dir="ltr">
                        </div>
                        <div class="form-group">
                            <label class="form-label">قيمة المستخلص قبل الضريبة</label>
                            <input class="input" type="number" step="0.01" min="0" name="extract_amount" value="<?= Security::e($lifecycle['extract_amount'] !== null ? (string)$lifecycle['extract_amount'] : '') ?>" dir="ltr">
                        </div>
                        <div class="form-group">
                            <label class="form-label">الضريبة % / الخصم (ر.س)</label>
                            <div style="display:flex; gap:0.4rem;">
                                <input class="input" type="number" step="0.01" min="0" max="100" name="vat_rate" value="<?= Security::e((string)($lifecycle['vat_rate'] ?? ($order['vat_rate'] ?? 15))) ?>" dir="ltr" style="width:85px;">
                                <input class="input" type="number" step="0.01" min="0" name="deduction_amount" value="<?= Security::e((string)($lifecycle['deduction_amount'] ?? ($order['deduction_amount'] ?? 0))) ?>" dir="ltr" style="flex:1;">
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label">صافي المستحق شامل الضريبة</label>
                            <input class="input" type="text" value="<?= $lifecycle && $lifecycle['net_payable'] !== null ? Security::e(Helpers::formatMoney($lifecycle['net_payable'])) : '—' ?>" dir="ltr" readonly>
                        </div>

                        <div class="form-group">
                            <label class="form-label">المبلغ المحصّل (ر.س)</label>
                            <input class="input" type="number" step="0.01" min="0" name="collected_amount" value="<?= Security::e($lifecycle['collected_amount'] !== null ? (string)$lifecycle['collected_amount'] : '') ?>" dir="ltr">
                        </div>
                        <div class="form-group">
                            <label class="form-label">تاريخ التحصيل</label>
                            <input class="input" type="date" name="collection_date" value="<?= Security::e((string)($lifecycle['collection_date'] ?? '')) ?>" dir="ltr">
                        </div>
                        <div class="form-group" style="grid-column: span 2;">
                            <label class="form-label">ملاحظات مالية / التحصيل</label>
                            <input class="input" type="text" name="notes" value="<?= Security::e((string)($lifecycle['notes'] ?? '')) ?>" placeholder="مرجع الحوالة أو ملاحظات المستخلص...">
                        </div>
                    </div>
                    <?php if (Auth::can('lifecycle.edit')): ?>
                        <div class="form-actions" style="margin-top:0.75rem; display:flex; gap:0.5rem; flex-wrap:wrap;">
                            <button type="submit" class="btn btn-primary btn-sm">حفظ بيانات الشهادة والمستخلص والتحصيل</button>
                            <button type="button" id="autofill-lifecycle-btn" class="btn btn-secondary btn-sm">✨ تعبئة ذكية من إجمالي المقايسة (<?= Security::e(number_format($contractorTotal, 2)) ?> ر.س)</button>
                        </div>
                    <?php endif; ?>
                </form>
                <script>
                (function () {
                    var btn = document.getElementById('autofill-lifecycle-btn');
                    if (!btn) return;
                    btn.addEventListener('click', function () {
                        var form = btn.closest('form');
                        if (!form) return;
                        var today = new Date().toISOString().slice(0, 10);
                        var wo = <?= json_encode((string)$order['wo_number']) ?>;
                        var tot = <?= json_encode(number_format($contractorTotal, 2, '.', '')) ?>;
                        var setIfEmpty = function (name, val) {
                            var el = form.querySelector('[name="' + name + '"]');
                            if (el && String(el.value || '').trim() === '') el.value = val;
                        };
                        setIfEmpty('certificate_no', 'CERT-' + today.slice(0, 4) + '-' + wo);
                        setIfEmpty('certificate_date', today);
                        setIfEmpty('certificate_amount', tot);
                        setIfEmpty('extract_no', 'EXT-' + today.slice(0, 4) + '-' + wo);
                        setIfEmpty('extract_date', today);
                        setIfEmpty('extract_amount', tot);
                        btn.textContent = '✓ تمت التعبئة الذكية — راجع القيم واضغط «حفظ»';
                    });
                })();
                </script>
            </div>

            <?php if ($versions !== []): ?>
                <div class="sub-card">
                    <h3 class="card-title" style="margin-bottom:0.7rem;">الإصدارات المعتمدة (<?= Security::e(count($versions)) ?>)</h3>
                    <div class="table-wrap">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>الإصدار</th>
                                    <th>اعتمده</th>
                                    <th>إجمالي المقاول</th>
                                    <th>إجمالي الاستشاري</th>
                                    <th>البنود</th>
                                    <th>التاريخ</th>
                                    <th>تنزيل</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($versions as $ver): ?>
                                    <tr>
                                        <td><span class="code">v<?= Security::e((int)$ver['version_no']) ?></span></td>
                                        <td><?= Security::e((string)($ver['approver_name'] ?: '—')) ?></td>
                                        <td class="num"><?= Security::e(Helpers::formatMoney($ver['contractor_total'])) ?></td>
                                        <td class="num"><?= Security::e(Helpers::formatMoney($ver['consultant_total'])) ?></td>
                                        <td class="num"><?= Security::e((int)$ver['items_count']) ?></td>
                                        <td class="num"><?= Security::e(Helpers::formatDateTime((string)$ver['approved_at'])) ?></td>
                                        <td>
                                            <a href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/xlsx')) ?>">Excel</a>
                                            ·
                                            <a href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/print')) ?>" target="_blank" rel="noopener">PDF</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($decisions !== []): ?>
                <div class="sub-card">
                    <h3 class="card-title" style="margin-bottom:0.7rem;">القرارات المسجّلة على التنبيهات (<?= Security::e(count($decisions)) ?>)</h3>
                    <div class="log-list">
                        <?php foreach ($decisions as $dec): ?>
                            <div class="log-item">
                                <div class="log-top">
                                    <span class="code"><?= Security::e((string)$dec['rule_code']) ?></span>
                                    <span class="log-meta">بواسطة <strong><?= Security::e((string)($dec['user_name'] ?: '—')) ?></strong> · <span class="num"><?= Security::e(Helpers::formatDateTime((string)$dec['created_at'])) ?></span></span>
                                </div>
                                <p class="log-note"><?= Security::e((string)$dec['decision_note']) ?></p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <h3 class="card-title" style="margin:1.25rem 0 0.85rem;">سجل التدقيق والحالات</h3>
            <?php if ($logs === []): ?>
                <div class="empty-state" style="padding:1.5rem;">
                    <h3>لا توجد سجلات بعد</h3>
                </div>
            <?php else: ?>
                <div class="log-list">
                    <?php foreach ($logs as $entry): ?>
                        <?php
                        $fromMeta = $entry['from_status'] !== null ? Helpers::statusMeta((string)$entry['from_status']) : null;
                        $toMeta = Helpers::statusMeta((string)$entry['to_status']);
                        ?>
                        <article class="log-item">
                            <div class="log-top">
                                <div class="log-transition">
                                    <?php if ($fromMeta !== null): ?>
                                        <span class="badge <?= Security::e($fromMeta['class']) ?>"><?= Security::e($fromMeta['label']) ?></span>
                                        <span>←</span>
                                    <?php else: ?>
                                        <span class="badge badge-neutral">إنشاء الأمر</span>
                                        <span>←</span>
                                    <?php endif; ?>
                                    <span class="badge <?= Security::e($toMeta['class']) ?>"><?= Security::e($toMeta['label']) ?></span>
                                </div>
                                <div class="log-meta">
                                    بواسطة <strong><?= Security::e((string)($entry['user_name'] ?: 'مستخدم')) ?></strong>
                                    · <span class="num"><?= Security::e(Helpers::formatDateTime((string)$entry['created_at'])) ?></span>
                                </div>
                            </div>
                            <?php if (!empty($entry['note'])): ?>
                                <p class="log-note"><?= Security::e((string)$entry['note']) ?></p>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($auditEvents !== []): ?>
                <h3 class="card-title" style="margin:1.25rem 0 0.85rem;">سجل التدقيق غير القابل للمحو (<?= Security::e(count($auditEvents)) ?>)</h3>
                <div class="table-wrap" style="margin-bottom:1.25rem;">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>الوقت</th>
                                <th>المستخدم / الدور</th>
                                <th>الحدث</th>
                                <th>المحرك</th>
                                <th>السبب / التفاصيل</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($auditEvents as $ae): ?>
                                <tr>
                                    <td class="num"><?= Security::e(Helpers::formatDateTime((string)$ae['created_at'])) ?></td>
                                    <td><?= Security::e((string)($ae['actor_name'] ?: 'النظام')) ?> <span class="form-hint">(<?= Security::e(Auth::roleLabel((string)$ae['actor_role'])) ?>)</span></td>
                                    <td><span class="code"><?= Security::e((string)$ae['event_type']) ?></span></td>
                                    <td><span class="form-hint num"><?= Security::e((string)$ae['engine_version']) ?></span></td>
                                    <td><?= Security::e((string)($ae['reason'] ?: '—')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if (Auth::can('orders.delete')): ?>
                <div style="margin-top:1.75rem; padding-top:1rem; border-top:1px solid var(--border); display:flex; justify-content:flex-end;">
                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/delete')) ?>" onsubmit="return confirm('هل أنت متأكد من حذف أمر العمل رقم <?= Security::e((string)$order['wo_number']) ?> نهائياً مع كافة مرفقاته؟');" style="margin:0;">
                        <?= Security::csrfField() ?>
                        <button type="submit" class="btn btn-danger-outline btn-sm">حذف أمر العمل نهائياً</button>
                    </form>
                </div>
            <?php endif; ?>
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
