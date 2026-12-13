<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\BoqRepository;
use MiPro\Helpers;
use MiPro\RulesEngine;
use MiPro\Security;
use MiPro\SmartSuggestionEngine;
use MiPro\TrenchCalcEngine;

/** @var int $orderId */
/** @var array<string, mixed> $order */
/** @var bool $isLocked */
/** @var int $versionNo */
/** @var array<string, mixed> $statusMeta */
/** @var int $readinessScore */
/** @var string $scoreClass */
/** @var float $donutDash */
/** @var float $donutCircumference */
/** @var int $errorCount */
/** @var array<int, array<string, mixed>> $warnings */
/** @var array<int, array<string, mixed>> $boqItems */
/** @var array<int, array<string, mixed>> $unverifiedBoqItems */
/** @var array<int, array<string, mixed>> $smartSuggestions */
/** @var array<int, array<string, mixed>> $discrepancies */
/** @var array<int, array<string, mixed>> $materials */
/** @var array<int, array<string, mixed>> $sapMatched */
/** @var array<string, int> $drawingCounts */
/** @var array<int, array<string, mixed>> $siteQuestionsCatalog */
/** @var array<int, array<string, mixed>> $pendingProposals */
/** @var array<int, array<string, mixed>> $pre155Audit */
/** @var array<string, mixed> $cableAllowances */
/** @var array<string, mixed>|null $olapJob */
/** @var array<int, array<string, mixed>> $prePrintChecks */
/** @var list<string> $packageOrder */
/** @var array<string, mixed>|null $frameChecks OrderFrameChecks::evaluate() of this order (RN-061 §5) */

$siteQuestionsCatalog = $siteQuestionsCatalog ?? [];
$pendingProposals     = $pendingProposals ?? [];
$pre155Audit          = $pre155Audit ?? [];
$preExportChecks      = $preExportChecks ?? []; // RulesEngine::buildPreExportChecks — warnings only, never a blocker
$olapJob              = $olapJob ?? null;
$returnMatSuggestions = $returnMatSuggestions ?? [];
$prePrintChecks       = $prePrintChecks ?? [];
$packageOrder         = $packageOrder ?? [];

$blockingWarnings = array_values(array_filter($warnings, static fn(array $w): bool => ($w['severity'] ?? '') === 'error'));
$advisoryWarnings = array_values(array_filter($warnings, static fn(array $w): bool => ($w['severity'] ?? '') === 'warning'));
// RN-027 بند 2 / RN-045: the material balance (D-12A / D-12B / V-31) as information (before the settlement stage) lives
// under «المواد» only — not in this exceptions list; any other information line is listed last, marked «معلومة»
$infoWarnings = array_values(array_filter($warnings, static fn(array $w): bool => ($w['severity'] ?? '') === 'info'
    && !in_array((string)($w['rule_code'] ?? ''), RulesEngine::MATERIAL_INFO_CODES, true)));

$unansweredQs         = array_values(array_filter($siteQuestionsCatalog, static fn(array $q): bool => empty($q['answered'])));
$answeredQs           = array_values(array_filter($siteQuestionsCatalog, static fn(array $q): bool => !empty($q['answered'])));
// AG-5: the same questions the approval gate counts (SiteQuestionService::gateOpenQuestions — one definition)
$blockingUnansweredQs = \MiPro\SiteQuestionService::gateOpenQuestions($siteQuestionsCatalog);

// RN-040 §2.2: أسئلة الموقع اللي النظام قدر يجاوبها من المخطط/SAP (فئة A/B بكمية) لا تُزحم القائمة؛ المتبقي يظهر كتنبيه بخيارين بضغطة
$autoSuggestedQs = array_values(array_filter($blockingUnansweredQs, static fn(array $q): bool => in_array($q['suggested_tier'] ?? '', ['A', 'B'], true) && (float)($q['suggested_qty'] ?? 0) > 0));
$openManualQs    = array_values(array_filter($blockingUnansweredQs, static fn(array $q): bool => !in_array($q['suggested_tier'] ?? '', ['A', 'B'], true) || (float)($q['suggested_qty'] ?? 0) <= 0));
$visibleOpenQs   = array_slice($openManualQs, 0, 3);
$extraOpenQs     = array_slice($openManualQs, 3);

// RN-061 §5 (review of batch 2, M-3): the frame markers that block (red + amber without a holding decision) come from the
// same service as the server gate (OrderFrameChecks::evaluate) — so «اعتمد» shows locked exactly when the server refuses
$frameChecks     = is_array($frameChecks ?? null) ? $frameChecks : ['markers' => [], 'blockers' => 0];
$frameMarkers    = array_values(array_filter($frameChecks['markers'] ?? [], static fn(array $m): bool => in_array($m['tone'] ?? '', ['red', 'amber'], true)));
$frameBlockers   = (int)($frameChecks['blockers'] ?? 0);
// AG-5: $approveBlockers / $blockerCount come from show.php (RulesEngine::approvalBlockers) — the same number as the tab
// badge, the frame footer and the status label; nothing is counted again here
$blockerCount    = $blockerCount ?? RulesEngine::approvalBlockers($warnings, $boqItems, $siteQuestionsCatalog, $frameChecks, count($documents ?? []));
// batch 29 (b-1 / M6): «مستني المستندات» = an empty statement on an order with no document (order_context.php) — its site
// questions are not asked yet and its D-03 points to the documents tab
$reviewAwaitingDocs = !empty($statusAwaitingDocs);
$approveBlockers = $blockerCount['total'];
$blockerParts    = array_filter([
    'أخطاء قواعد'      => $blockerCount['rule_errors'],
    'أسئلة موقع'       => $blockerCount['questions'],
    'بنود غير مؤكدة'   => $blockerCount['unverified'],
    'علامات الفريمات' => $blockerCount['frame'],
]);

// RN-040 v2: القالب لا يحسب أي معادلة ولا يعرض 0 بثقة A — أي عدد بلا مصدر فعلي يظهر «—» + «لم يُستورد المخطط بعد» بثقة C
$hasDrawingRow = static function (string $key) use ($drawingCounts): bool {
    return isset($drawingCounts[$key]) && (int)$drawingCounts[$key] > 0;
};
// AG-5: the same drawing read the excavation tab shows (DrawingReader::latest → DrawingCompare::readerCounts). The reader
// is compare-only (owner 2026-12-08): its number is shown as the source, the input stays empty — nothing is saved from it
$readerDrawing = \MiPro\DrawingCompare::readerCounts($order, $readerCacheData ?? null);
// batch 32 (G3): a sketch on the order (an upload or a section of a bundle) IS the drawing the counts are typed from
$orderHasSketch = (bool)array_filter($documents ?? [], static fn(array $d): bool => (string)($d['doc_type'] ?? '') === 'sketch');
$drawingRowMeta = static function (string $key, string $label, string $rule, string $activeSrc, string $activeTier) use ($drawingCounts, $hasDrawingRow, $readerDrawing, $orderHasSketch): array {
    $hasVal = $hasDrawingRow($key);
    $src = $hasVal ? $activeSrc : 'لم يُستورد المخطط بعد';
    $tier = $hasVal ? $activeTier : 'C';
    // batch 28b: the employee sees a plain source («من الكروكي» / «من المخطط: 11 — للمقارنة بس» / «ناقص: ارفع المخطط»)
    $plainSrc = $hasVal ? Helpers::sourceName($activeSrc) : ($orderHasSketch ? 'ناقص: أدخله من الكروكي (المخطط المتجهي اختياري)' : 'ناقص: ارفع المخطط');
    if (!$hasVal && $readerDrawing !== null) {
        $rv = $readerDrawing['counts'][$key] ?? null;
        $readTxt = 'المخطط اتقرا (' . $readerDrawing['points'] . ' نقطة' . ($readerDrawing['read_at'] !== '' ? ' · ' . $readerDrawing['read_at'] : '') . ')';
        $rvTxt = $rv !== null ? rtrim(rtrim(number_format((float)$rv, 2, '.', ''), '0'), '.') : null;
        $src = $rv !== null
            ? $readTxt . ': ' . $rvTxt . ' — للمقارنة (تبويب الحفريات)، ما اتنقلش للمقايسة'
            : $readTxt . ' — العدد ده ما اتقراش منه';
        $plainSrc = $rv !== null ? 'من المخطط: ' . $rvTxt . ' — للمقارنة بس، راجعه في تبويب الحفريات' : 'المخطط ما فيهوش العدد ده — أدخله من الكروكي';
        $tier = $rv !== null ? 'B' : 'C';
    }
    return [
        'name'  => $key,
        'label' => $label,
        'val'   => $hasVal ? (string)(int)$drawingCounts[$key] : '',
        'has'   => $hasVal,
        'src'   => $src,
        'plain' => $plainSrc,
        'tier'  => $tier,
        'rule'  => $rule,
    ];
};

$drawingRows = [
    $drawingRowMeta('lv_70_feeders',  'مغذيات LV 70 مم²',     'K-02 / RN-038', 'الكروكي / SAP',     'A'),
    $drawingRowMeta('lv_185_feeders', 'مغذيات LV 185 مم²',    'K-02 / RN-038', 'الكروكي / SAP',     'A'),
    $drawingRowMeta('lv_300_feeders', 'مغذيات LV 300 مم²',    'K-02 / RN-038', 'الكروكي / SAP',     'A'),
    $drawingRowMeta('pillars_count',  'كبائن التوزيع الفرعية', 'K-01',          'الكروكي / SAP',     'A'),
    $drawingRowMeta('mv_500_joints',  'لحامات MV 500 (SP)',    'K-03',          'رموز SP بالكروكي',  'A'),
    $drawingRowMeta('mv_500_terms',   'نهايات MV 500',         'K-04',          'الكروكي / SAP',     'A'),
    $drawingRowMeta('mv_tests_count', 'اختبارات مسارات MV',    'K-07',          'المسارات / VLF+PD', 'B'),
];

// Map EVERY warning rule_code to its exact fix destination (RN-040 Acceptance: «كل تنبيه فيه زر يودي لمكان الحل»)
$warningFixTarget = static function (string $code) use ($orderId): array {
    if ($code === RulesEngine::AWAITING_DOCS_RULE) { // batch 29: an empty statement starts from the order's documents
        return ['label' => 'افتح المستندات', 'url' => Helpers::url('/orders/' . $orderId . '?tab=documents')];
    }
    if (in_array($code, ['D-03B', 'D-09', 'D-10', 'D-10B', 'V-20', 'V-24', 'V-26', 'V-27', 'V-28', 'V-30', 'V-35', 'V-36', 'V-37'], true)) {
        return ['label' => 'افتح بيان الأعمال', 'url' => Helpers::url('/orders/' . $orderId . '?tab=boq')];
    }
    if (in_array($code, ['D-12A', 'D-12B', 'V-21', 'V-22', 'V-31'], true)) {
        return ['label' => 'افتح المواد', 'url' => Helpers::url('/orders/' . $orderId . '?tab=materials')];
    }
    if (in_array($code, ['D-02A', 'D-02B', 'D-11', 'D-11B', 'D-13', 'D-19A', 'V-33', 'S1-DRAWING'], true)) {
        return ['label' => 'افتح المستندات', 'url' => Helpers::url('/orders/' . $orderId . '?tab=documents')];
    }
    if (in_array($code, ['D-01', 'D-06', 'D-10', 'K-06', 'V-23', 'V-25', 'V-46'], true)) {
        return ['label' => 'افتح حساب الكميات', 'url' => Helpers::url('/orders/' . $orderId . '?tab=quantities')];
    }
    if ($code === 'V-38') {
        return ['label' => 'أسئلة الموقع ↓', 'url' => '#rn040-open-questions'];
    }
    return ['label' => 'افتح بيان الأعمال', 'url' => Helpers::url('/orders/' . $orderId . '?tab=boq')];
};

$olapLabor = is_array($olapJob) && isset($olapJob['labor_cost']) && $olapJob['labor_cost'] !== null ? (float)$olapJob['labor_cost'] : null;
$contractorTot = (float)($order['contractor_total'] ?? 0);
$allowTotalM = (float)($cableAllowances['total_allowance_m'] ?? 0);
?>

<div class="review-layout rn040-review">
    <div class="rn040-main-col">

        <!-- =============================================================== -->
        <!-- بطاقة «راجعت الأمر» (المراجع الآلي — RN-044 / RN-055 / RN-056)  -->
        <!-- =============================================================== -->
        <?php
        $autoAudit = $autoAudit ?? null; // Contract for Ultra OrderAuditor::reconcile()
        $auFixed   = is_array($autoAudit) ? ($autoAudit['fixed_count'] ?? '—') : '—';
        $auDecide  = is_array($autoAudit) ? ($autoAudit['need_decision_count'] ?? '—') : '—';
        $auNoSrc   = is_array($autoAudit) ? ($autoAudit['no_source_count'] ?? '—') : '—';
        $auItems   = is_array($autoAudit) && is_array($autoAudit['items'] ?? null) ? $autoAudit['items'] : [];
        // owner 2026-12-10 (§6): a chip with no value («—» / 0) is hidden; with no chip and no item the card is not shown
        $auHas = static fn(mixed $v): bool => $v !== '—' && $v !== null && (string)$v !== '' && (string)$v !== '0';
        $auShow = $auHas($auFixed) || $auHas($auDecide) || $auHas($auNoSrc) || $auItems !== [];
        ?>
        <?php if ($auShow): ?>
        <section class="sub-card rn040-card" style="border-right:4px solid var(--sem-teal); margin-bottom:0.85rem;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
                <div>
                    <h2 class="card-title" style="margin:0; font-size:1rem;">
                        راجعت الأمر:
                        <?php if ($auHas($auFixed)): ?><span class="badge badge-approved num" style="margin-right:0.35rem;">صحّحت <?= Security::e((string)$auFixed) ?></span><?php endif; ?>
                        <?php if ($auHas($auDecide)): ?><span class="badge badge-review num">محتاج قرارك <?= Security::e((string)$auDecide) ?></span><?php endif; ?>
                        <?php if ($auHas($auNoSrc)): ?><span class="badge badge-ready num">بدون مصدر <?= Security::e((string)$auNoSrc) ?></span><?php endif; ?>
                    </h2>
                    <span class="form-hint">
                        <?= $autoAudit === null
                            ? 'المراجع الآلي: يعرض التصحيحات التلقائية الموثّقة مع خيار التراجع عند تفعيل المراجعة التلقائية.'
                            : 'كل تصحيح تلقائي قابل للتراجع وموثّق بمصدره ومعادلته.' ?>
                    </span>
                </div>
            </div>
            <?php if ($auItems !== []): ?>
                <div style="margin-top:0.6rem; display:flex; flex-direction:column; gap:0.4rem;">
                    <?php foreach ($auItems as $ai): ?>
                        <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem; padding:0.45rem 0.65rem; background:var(--surface-muted); border-radius:10px; font-size:0.83rem;">
                            <span>
                                <strong><?= Security::e(Helpers::plain((string)($ai['summary'] ?? ''))) ?></strong>
                                <?php if (!empty($ai['source'])): ?>
                                    <span class="form-hint">· <?= Security::e(Helpers::sourceName((string)$ai['source'])) ?></span>
                                <?php endif; ?>
                                <?= Helpers::techDetails(['الثقة' => (string)($ai['tier'] ?? 'B'), 'المصدر' => (string)($ai['source'] ?? ''), 'النص' => (string)($ai['summary'] ?? '')]) ?>
                            </span>
                            <?php if (!empty($ai['undo_url'])): ?>
                                <a class="btn btn-secondary btn-sm" href="<?= Security::e((string)$ai['undo_url']) ?>">تراجع</a>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <!-- =============================================================== -->
        <!-- البطاقة (ب): التنبيهات والقرارات (مانع أولاً ثم تنبيه + أسئلة)  -->
        <!-- =============================================================== -->
        <section class="sub-card rn040-card">
            <div class="section-toolbar" style="margin-bottom:0.65rem;">
                <div>
                    <h2 class="card-title">
                        التنبيهات والقرارات
                        <?php if ($reviewAwaitingDocs): ?><span class="badge badge-neutral" style="margin-right:0.35rem;"><?= Security::e(RulesEngine::AWAITING_DOCS_LABEL) ?></span><?php endif; ?>
                        <span class="badge <?= $approveBlockers > 0 ? 'badge-error' : 'badge-approved' ?> num" style="margin-right:0.35rem;">
                            <?= Security::e($approveBlockers) ?> مانع<?php if ($advisoryWarnings !== []): ?> · <?= Security::e(count($advisoryWarnings)) ?> تنبيه (مش مانع)<?php endif; ?>
                        </span>
                        <?php if ($blockerParts !== []): ?>
                            <span class="form-hint num" style="font-weight:400;">(<?= Security::e(implode(' · ', array_map(static fn(string $k, int $v): string => $k . ' ' . $v, array_keys($blockerParts), $blockerParts))) ?>)</span>
                        <?php endif; ?>
                    </h2>
                    <span class="form-hint">كل تنبيه مرتبط بمكان الحل مباشرة مع إمكانية تسجيل قرار موثّق.</span>
                </div>
                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/review/run')) ?>" style="margin:0;">
                    <?= Security::csrfField() ?>
                    <button type="submit" class="btn btn-secondary btn-sm">إعادة فحص</button>
                </form>
            </div>

            <?php if ($blockingWarnings === [] && $advisoryWarnings === [] && $infoWarnings === [] && $blockingUnansweredQs === []): ?>
                <div class="alert alert-success" style="margin:0;">✓ لا توجد موانع أو تنبيهات مفتوحة على هذا الأمر.</div>
            <?php else: ?>
                <div class="rn040-alert-list">
                    <?php foreach (array_merge($blockingWarnings, $advisoryWarnings, $infoWarnings) as $w): ?>
                        <?php
                        $wCode = (string)$w['rule_code'];
                        $isErr = ($w['severity'] ?? '') === 'error';
                        $isInfo = ($w['severity'] ?? '') === 'info';
                        $fix = $warningFixTarget($wCode);
                        ?>
                        <article class="rn040-alert-row <?= $isErr ? 'is-blocker' : 'is-advisory' ?>">
                            <div class="rn040-alert-body">
                                <div class="rn040-alert-head">
                                    <span class="badge <?= $isErr ? 'badge-error' : ($isInfo ? 'badge-neutral' : 'badge-review') ?>"><?= $isErr ? 'مانع' : ($isInfo ? 'معلومة' : 'تنبيه') ?></span>
                                    <strong><?= Security::e(Helpers::ruleTitle($wCode, (string)$w['title'])) ?></strong>
                                </div>
                                <?php $wMsg = Helpers::ruleMessage($wCode, (string)$w['message'], (string)$w['title']); ?>
                                <?php if ($wMsg !== ''): ?><div class="form-hint rn040-alert-msg"><?= Security::e($wMsg) ?></div><?php endif; ?>
                                <?= Helpers::techDetails(['القاعدة' => $wCode, 'العنوان الأصلي' => (string)$w['title'], 'الرسالة الأصلية' => (string)$w['message']]) ?>
                            </div>
                            <div class="rn040-alert-actions">
                                <a class="action-link" href="<?= Security::e($fix['url']) ?>"><?= Security::e($fix['label']) ?> ↗</a>
                                <?php if (!$isLocked && ($wCode !== RulesEngine::V25_DECISION_CODE || Auth::can(RulesEngine::V25_DECISION_PERMISSION))): // batch 29 M8: a V-25 decision needs approval rights ?>
                                    <a class="action-link action-link-muted" href="#decision-modal" data-open-decision="<?= Security::e($wCode) ?>" data-decision-label="<?= Helpers::canSeeTech() ? Security::e($wCode) : '' ?>" data-decision-title="<?= Security::e(Helpers::ruleTitle($wCode, (string)$w['title'])) ?>">سجّل قرارًا</a>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- الأسئلة المتبقية فقط (النظام يخفي ما استطاع الإجابة عنه تلقائياً من المخطط/SAP) -->
            <?php if (!$isLocked && !$reviewAwaitingDocs && ($autoSuggestedQs !== [] || $openManualQs !== [])): // batch 29: no questions while «مستني المستندات» ?>
                <div id="rn040-open-questions" class="rn040-q-section">
                    <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem; flex-wrap:wrap; margin-bottom:0.5rem;">
                        <strong style="font-size:0.9rem;">أسئلة موقع تحتاج تأكيدك (<span class="num"><?= Security::e(count($blockingUnansweredQs)) ?></span>)</strong>
                        <div style="display:flex; gap:0.4rem; flex-wrap:wrap;">
                            <?php if ($autoSuggestedQs !== [] && Auth::can('orders.edit')): ?>
                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/site-questions/accept-suggested')) ?>" style="margin:0;">
                                    <?= Security::csrfField() ?>
                                    <button type="submit" class="btn btn-primary btn-sm">اقبل <?= Security::e(count($autoSuggestedQs)) ?> إجابة من المخطط/SAP</button>
                                </form>
                            <?php endif; ?>
                            <?php if (count(\MiPro\SiteQuestionService::bulkNoTargets($blockingUnansweredQs)) >= \MiPro\SiteQuestionService::BULK_NO_MIN && Auth::can('orders.edit')): // board 1c ?>
                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/site-questions/bulk-no')) ?>" style="margin:0;">
                                    <?= Security::csrfField() ?>
                                    <button type="submit" class="btn btn-secondary btn-sm">الباقي: لا</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php foreach ($visibleOpenQs as $sq): ?>
                        <div class="rn040-alert-row is-question">
                            <div class="rn040-alert-body">
                                <div class="rn040-alert-head">
                                    <?php if (!empty($sq['item_code'])): ?>
                                        <span class="code"><?= Security::e((string)$sq['item_code']) ?></span>
                                    <?php endif; ?>
                                    <strong><?= Security::e(Helpers::plain((string)$sq['question_text'])) ?></strong>
                                </div>
                                <div class="form-hint"><?= Security::e(Helpers::plain((string)($sq['source_hint'] ?? ''))) ?></div>
                                <?php if (!empty($sq['package_evidence'])): ?>
                                    <div class="form-hint" data-package-evidence><?= Security::e((string)$sq['package_evidence']) ?></div>
                                <?php endif; ?>
                                <?= Helpers::techDetails(['السؤال' => (string)$sq['q_id'], 'المصدر' => (string)($sq['source_hint'] ?? '')]) ?>
                            </div>
                            <?php if (Auth::can('orders.edit')): ?>
                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/site-questions/answer')) ?>" class="rn040-q-form">
                                    <?= Security::csrfField() ?>
                                    <input type="hidden" name="question_key" value="<?= Security::e((string)$sq['q_id']) ?>">
                                    <input type="hidden" name="item_code" value="<?= Security::e((string)($sq['item_code'] ?? '')) ?>">
                                    <?php // a package-list question: no number is filled in, the engineer types it ?>
                                    <input class="input input-compact num" type="text" inputmode="decimal" name="quantity" value="<?= $sq['suggested_qty'] !== null ? Security::e((string)$sq['suggested_qty']) : (empty($sq['package_evidence']) ? '1' : '') ?>"<?= empty($sq['package_evidence']) ? '' : ' required' ?> style="width:58px;" dir="ltr" aria-label="الكمية">
                                    <button type="submit" name="answer" value="yes" class="btn btn-primary btn-sm">نعم</button>
                                    <?php if (!empty($sq['allows_no'])): ?>
                                        <button type="submit" name="answer" value="no" class="btn btn-secondary btn-sm" formnovalidate>لا</button>
                                    <?php endif; ?>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>

                    <?php if ($extraOpenQs !== []): ?>
                        <details style="margin-top:0.45rem;">
                            <summary class="form-hint" style="cursor:pointer; font-weight:700;">عرض <?= Security::e(count($extraOpenQs)) ?> أسئلة أخرى متبقية</summary>
                            <div style="margin-top:0.4rem; display:flex; flex-direction:column; gap:0.35rem;">
                                <?php foreach ($extraOpenQs as $sq): ?>
                                    <div class="rn040-alert-row is-question">
                                        <div class="rn040-alert-body">
                                            <strong><?= Security::e(Helpers::plain((string)$sq['question_text'])) ?></strong>
                                            <?php if (!empty($sq['package_evidence'])): ?>
                                                <div class="form-hint" data-package-evidence><?= Security::e((string)$sq['package_evidence']) ?></div>
                                            <?php endif; ?>
                                            <?= Helpers::techDetails(['السؤال' => (string)$sq['q_id']]) ?>
                                        </div>
                                        <?php if (Auth::can('orders.edit')): ?>
                                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/site-questions/answer')) ?>" class="rn040-q-form">
                                                <?= Security::csrfField() ?>
                                                <input type="hidden" name="question_key" value="<?= Security::e((string)$sq['q_id']) ?>">
                                                <input type="hidden" name="item_code" value="<?= Security::e((string)($sq['item_code'] ?? '')) ?>">
                                                <?php if (empty($sq['package_evidence'])): ?>
                                                    <input type="hidden" name="quantity" value="<?= $sq['suggested_qty'] !== null ? Security::e((string)$sq['suggested_qty']) : '1' ?>">
                                                <?php else: // a package-list question: an empty box the engineer fills ?>
                                                    <input class="input input-compact num" type="text" inputmode="decimal" name="quantity" value="" required style="width:58px;" dir="ltr" aria-label="الكمية">
                                                <?php endif; ?>
                                                <button type="submit" name="answer" value="yes" class="btn btn-primary btn-sm">نعم</button>
                                                <button type="submit" name="answer" value="no" class="btn btn-secondary btn-sm" formnovalidate>لا</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </details>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <!-- Spec §8 / AC-08: اقتراحات إعادة الحساب بعد تحديث قاعدة (قديم ← جديد) — قبول / رفض (POST proposals/{id}/decide)، مطوية -->
            <?php if (!$isLocked && $pendingProposals !== [] && Auth::can('orders.edit')): ?>
                <details class="rn040-fold" id="rn040-rule-proposals">
                    <summary>اقتراحات إعادة حساب بعد تحديث سجل القواعد (<span class="num"><?= Security::e(count($pendingProposals)) ?></span>) — راجع قديم ← جديد ثم اقبل أو ارفض</summary>
                    <p class="form-hint" style="margin:0.4rem 0 0.45rem;">لا يُعاد الحساب بصمت أبداً — راجع الفارق (قديم ← جديد) ثم اقبل أو ارفض التحديث.</p>
                    <div style="display:flex; flex-direction:column; gap:0.35rem;">
                        <?php foreach ($pendingProposals as $pp): ?>
                            <?php $df = (array)($pp['diff'] ?? []); ?>
                            <div class="rn040-alert-row is-advisory">
                                <div class="rn040-alert-body">
                                    <div class="rn040-alert-head">
                                        <span class="badge badge-review">تحديث قاعدة</span>
                                        <strong><?= Security::e(Helpers::plain((string)($df['title'] ?? ''))) ?></strong>
                                        <?= Helpers::techDetails(['القاعدة' => (string)$pp['rule_id'] . ' · v' . (int)$pp['from_version'] . ' ← v' . (int)$pp['to_version']]) ?>
                                    </div>
                                    <div class="form-hint rn040-alert-msg">
                                        <strong>قديم:</strong> <?= Security::e((string)($df['old_formula'] ?? '—')) ?>
                                        · <strong>جديد:</strong> <?= Security::e((string)($df['new_formula'] ?? '—')) ?>
                                        <?php if (!empty($df['change_note'])): ?>
                                            · <em>(<?= Security::e((string)$df['change_note']) ?>)</em>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="rn040-alert-actions">
                                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/proposals/' . (int)$pp['id'] . '/decide')) ?>" style="margin:0;">
                                        <?= Security::csrfField() ?>
                                        <input type="hidden" name="decision" value="accepted">
                                        <button type="submit" class="btn btn-primary btn-sm">قبول وإعادة التقييم</button>
                                    </form>
                                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/proposals/' . (int)$pp['id'] . '/decide')) ?>" style="margin:0;">
                                        <?= Security::csrfField() ?>
                                        <input type="hidden" name="decision" value="rejected">
                                        <button type="submit" class="btn btn-secondary btn-sm">رفض</button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endif; ?>

            <!-- RN-015 / RN-007: الأسئلة اللي اتحسمت (ومنها الاختيارية Q-03B / Q-08B) تفضل ظاهرة ومطوية للعرض أو التغيير — 0 أزرار ظاهرة -->
            <?php if ($answeredQs !== []): ?>
                <details class="rn040-fold" id="rn040-answered-questions">
                    <summary>ما تم حسمه من أسئلة الموقع (<span class="num"><?= Security::e(count($answeredQs)) ?></span>) — اضغط للعرض أو التغيير</summary>
                    <div style="margin-top:0.45rem; display:flex; flex-direction:column; gap:0.35rem;">
                        <?php foreach ($answeredQs as $aq): ?>
                            <div class="rn040-alert-row is-question">
                                <div class="rn040-alert-body">
                                    <div class="rn040-alert-head">
                                        <?php if (!empty($aq['item_code'])): ?>
                                            <span class="code"><?= Security::e((string)$aq['item_code']) ?></span>
                                        <?php endif; ?>
                                        <strong><?= Security::e(Helpers::plain((string)$aq['question_text'])) ?></strong>
                                        <span class="badge <?= ($aq['answer'] ?? '') === 'yes' ? 'badge-approved' : 'badge-neutral' ?>">
                                            <?= ($aq['answer'] ?? '') === 'yes' ? ('نعم · ' . Security::e((string)($aq['quantity'] ?? '')) . ' ' . Security::e((string)($aq['unit'] ?? ''))) : 'لا' ?>
                                        </span>
                                    </div>
                                    <div class="form-hint">
                                        المجيب: <?= Security::e((string)($aq['answered_by'] ?? '—')) ?><?= !empty($aq['answered_at']) ? (' · ' . Security::e((string)$aq['answered_at'])) : '' ?>
                                    </div>
                                    <?= Helpers::techDetails(['السؤال' => (string)$aq['q_id']]) ?>
                                </div>
                                <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/site-questions/answer')) ?>" class="rn040-q-form">
                                        <?= Security::csrfField() ?>
                                        <input type="hidden" name="question_key" value="<?= Security::e((string)$aq['q_id']) ?>">
                                        <input type="hidden" name="item_code" value="<?= Security::e((string)($aq['item_code'] ?? '')) ?>">
                                        <input class="input input-compact num" type="text" inputmode="decimal" name="quantity" value="<?= Security::e((string)($aq['quantity'] ?? 0)) ?>" style="width:58px;" dir="ltr" aria-label="الكمية">
                                        <button type="submit" name="answer" value="yes" class="btn btn-primary btn-sm">نعم</button>
                                        <button type="submit" name="answer" value="no" class="btn btn-secondary btn-sm">لا</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endif; ?>

            <!-- تفاصيل متقدمة مطوية بهدوء (اقتراحات إضافية + قائمة 155) — 0 أزرار ظاهرة -->
            <?php if (!$isLocked && $smartSuggestions !== []): ?>
                <details class="rn040-fold">
                    <summary>اقتراحات إضافية من المواد والأرشيف (<span class="num"><?= Security::e(count($smartSuggestions)) ?></span>)</summary>
                    <?php foreach ([array_slice($smartSuggestions, 0, 10), array_slice($smartSuggestions, 10)] as $sgChunkNo => $sgChunk): ?>
                    <?php if ($sgChunk === []) { continue; } ?>
                    <?php if ($sgChunkNo === 1): ?>
                    <!-- الاقتراحات بعد العاشر: نفس التطبيق / الرفض الفردي، مطوية -->
                    <details style="margin-top:0.5rem;" data-suggestions-rest>
                        <summary class="form-hint" style="cursor:pointer; font-weight:600;">عرض الباقي (<span class="num"><?= Security::e(count($sgChunk)) ?></span>)</summary>
                    <?php endif; ?>
                    <div class="table-wrap" style="margin-top:0.55rem;">
                        <table class="table rn040-compact-table">
                            <thead><tr><th>البند</th><th>الوصف والسبب</th><th>الكمية</th><th>الأثر (ر.س)</th><?php if (Auth::can('orders.edit')): ?><th>اقتراح واحد</th><?php endif; ?></tr></thead>
                            <tbody>
                                <?php foreach ($sgChunk as $sg): ?>
                                    <?php $sgTier = (string)($sg['confidence_tier'] ?? 'B'); ?>
                                    <?php $sgSrcLink = (string)($sg['source_ref_link'] ?? '?tab=review'); ?>
                                    <tr>
                                        <?php $sgBlank = !empty($sg['quantity_blank']); ?>
                                        <td><span class="code"><?= Security::e((string)$sg['item_code']) ?></span><?= Helpers::techDetails(['الثقة' => $sgTier, 'القاعدة' => !empty($sg['rule_id']) ? (string)$sg['rule_id'] . ' · ' . (string)($sg['rule_status'] ?? '') : '', 'مصدر القاعدة' => (string)($sg['rule_source'] ?? '')]) ?></td>
                                        <td><strong><?= Security::e((string)$sg['description']) ?></strong><div class="form-hint"><?= Security::e(Helpers::plain((string)$sg['reason'])) ?> · <a href="<?= Security::e(Helpers::url('/orders/' . $orderId . $sgSrcLink)) ?>">عرض المصدر ↗</a></div></td>
                                        <td class="num"><?= $sgBlank ? '—' : Security::e((string)$sg['quantity']) ?> <?= Security::e((string)$sg['unit']) ?></td>
                                        <td class="num"><?= Security::e(number_format((float)$sg['estimated_total'], 2)) ?></td>
                                        <?php if (Auth::can('orders.edit')): ?>
                                            <td>
                                                <!-- تطبيق اقتراح واحد بكمية معدّلة (POST suggestions/apply + item_code + custom_qty) -->
                                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/suggestions/apply')) ?>" class="rn040-q-form" data-suggestion-apply-one>
                                                    <?= Security::csrfField() ?>
                                                    <input type="hidden" name="item_code" value="<?= Security::e((string)$sg['item_code']) ?>">
                                                    <input class="input input-compact num" type="text" inputmode="decimal" name="custom_qty" value="<?= $sgBlank ? '' : Security::e((string)$sg['quantity']) ?>"<?= $sgBlank ? ' placeholder="العدد"' : '' ?> style="width:64px;" dir="ltr" aria-label="الكمية قبل التطبيق" title="عدّل الكمية قبل التطبيق">
                                                    <button type="submit" class="btn btn-secondary btn-sm">طبّق</button>
                                                </form>
                                                <!-- رفض الاقتراح بسبب (POST suggestions/reject — السبب يغذّي محرك التعلم) -->
                                                <details style="margin-top:0.3rem;">
                                                    <summary class="form-hint" style="cursor:pointer; font-weight:600;">رفض بسبب</summary>
                                                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/suggestions/reject')) ?>" class="rn040-q-form" style="margin-top:0.3rem;">
                                                        <?= Security::csrfField() ?>
                                                        <input type="hidden" name="item_code" value="<?= Security::e((string)$sg['item_code']) ?>">
                                                        <input type="hidden" name="source_id" value="<?= Security::e((string)($sg['source_id'] ?? 'S-01')) ?>">
                                                        <input type="hidden" name="confidence_tier" value="<?= Security::e($sgTier) ?>">
                                                        <input type="hidden" name="suggested_qty" value="<?= Security::e((string)$sg['quantity']) ?>">
                                                        <input type="hidden" name="source_hash" value="<?= Security::e((string)($sg['source_hash'] ?? '')) ?>">
                                                        <select name="rejection_reason" class="select" style="font-size:0.78rem; padding:0.2rem 0.4rem;" required aria-label="سبب الرفض">
                                                            <option value="">اختر السبب...</option>
                                                            <?php foreach (SmartSuggestionEngine::REJECTION_REASONS as $rr): ?>
                                                                <option value="<?= Security::e($rr) ?>"><?= Security::e($rr) ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                        <button type="submit" class="btn btn-secondary btn-sm">رفض</button>
                                                    </form>
                                                </details>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($sgChunkNo === 1): ?>
                    </details>
                    <?php endif; ?>
                    <?php endforeach; ?>
                    <?php if (Auth::can('orders.edit')): ?>
                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/suggestions/apply')) ?>" style="margin-top:0.5rem;">
                            <?= Security::csrfField() ?>
                            <?php // «طبّق الكل» leaves the cards of an unconfirmed material link and the cards without a quantity: they are not counted here ?>
                            <button type="submit" class="btn btn-secondary btn-sm">تطبيق الاقتراحات (<?= Security::e(count(array_filter($smartSuggestions, static fn(array $c): bool => empty($c['link_unconfirmed']) && (float)($c['quantity'] ?? 0) > 0))) ?>)</button>
                        </form>
                    <?php endif; ?>
                </details>
            <?php endif; ?>

            <?php if ($pre155Audit !== []): ?>
                <?php
                $appTotal = 0; $appReady = 0;
                foreach ($pre155Audit as $p155) {
                    if (!empty($p155['applicable'])) {
                        $appTotal++;
                        if (!empty($p155['ready'])) { $appReady++; }
                    }
                }
                ?>
                <p class="form-hint" style="margin:0.5rem 0 0;">
                    قائمة تدقيق حزمة ما قبل إجراء 155: <span class="num"><?= Security::e($appReady) ?>/<?= Security::e($appTotal) ?></span> مكتمل —
                    <a class="action-link" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=form155')) ?>">افتح نموذج 155</a>
                </p>
            <?php endif; ?>
        </section>

        <?php if ($preExportChecks !== []): ?>
        <?php $pxWarn = count(array_filter($preExportChecks, static fn(array $c): bool => $c['status'] === 'warning')); ?>
        <!-- «فحوص قبل التصدير» (new-employee guide, coordinator 2026-12-10): warnings, not blockers; values from RulesEngine::buildPreExportChecks -->
        <section class="card" id="pre-export-checks" data-pre-export-warnings="<?= Security::e($pxWarn) ?>">
            <div class="card-header">
                <h2 class="card-title">فحوص قبل التصدير (دليل الموظف)</h2>
                <?php if ($pxWarn > 0): ?><span class="badge badge-review"><span class="num"><?= Security::e($pxWarn) ?></span> تنبيه (مش مانع)</span><?php else: ?><span class="badge badge-approved">سليمة</span><?php endif; ?>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                    <?php foreach ($preExportChecks as $px): ?>
                        <tr data-pre-export="<?= Security::e($px['key']) ?>" data-status="<?= Security::e($px['status']) ?>">
                            <td style="width:2rem;"><?= $px['status'] === 'ok' ? '✓' : ($px['status'] === 'warning' ? '⚠' : '—') ?></td>
                            <td><strong><?= Security::e(Helpers::plain($px['label'])) ?></strong>
                                <div class="form-hint"><?= Security::e(Helpers::plain($px['note'])) ?></div>
                                <?php if ($px['lines'] !== []): ?>
                                    <ul class="form-hint" style="margin:0.3rem 0 0; padding-inline-start:1.2rem;">
                                        <?php foreach ($px['lines'] as $pxLine): ?><li><?= Security::e(Helpers::plain($pxLine)) ?></li><?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </td>
                            <td style="width:9rem;">
                                <?php if ($px['key'] === 'header_review' && $px['status'] === 'warning' && !$isLocked && \MiPro\Auth::can('orders.edit')): ?>
                                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/header-review')) ?>" style="margin:0;">
                                        <?= Security::csrfField() ?>
                                        <button type="submit" class="btn btn-secondary btn-sm">اتراجع ✓</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>

        <!-- «أدوات المخطط والكميات» (order wizard 2026-12-10, step 4 frame-first): the drawing-count inputs + «صحّح وأعد الحساب»,
             the engine outputs and the حصر ↔ بيان الأعمال differences — closed; content unchanged -->
        <details class="wz-drawer no-print" id="review-tools" data-fold="review-tools">
            <summary class="wz-drawer-sum">أدوات المخطط والكميات <span class="form-hint">(أعداد المخطط وتصحيحها، المقارنات، اختلافات الحصر)</span></summary>
            <div class="wz-drawer-body">
        <!-- =============================================================== -->
        <!-- البطاقة (أ): أعداد من المخطط والكميات الناتجة (RN-040 §2.3-أ)   -->
        <!-- =============================================================== -->
        <section class="sub-card rn040-card">
            <div class="section-toolbar" style="margin-bottom:0.65rem;">
                <div>
                    <h2 class="card-title">أعداد من المخطط والكميات الناتجة</h2>
                    <span class="form-hint">الأعداد ومصدرها — عدّل أي رقم واضغط «صحّح وأعد الحساب».</span>
                </div>
            </div>

            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/drawing-counts/save')) ?>">
                <?= Security::csrfField() ?>
                <div class="table-wrap">
                    <table class="table rn040-compact-table">
                        <thead>
                            <tr>
                                <th>العنصر</th>
                                <th style="width:96px;">العدد</th>
                                <th>المصدر</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($drawingRows as $dr): ?>
                                <tr>
                                    <td><strong><?= Security::e($dr['label']) ?></strong></td>
                                    <td>
                                        <input class="input input-compact num"
                                               type="text"
                                               inputmode="decimal"
                                               name="<?= Security::e($dr['name']) ?>"
                                               value="<?= Security::e($dr['val']) ?>"
                                               placeholder="—"
                                               dir="ltr"
                                               style="width:76px;"
                                               <?= $isLocked ? 'readonly' : '' ?>>
                                    </td>
                                    <td>
                                        <span class="form-hint"><?= Security::e($dr['plain']) ?></span>
                                        <?= Helpers::techDetails(['الثقة' => $dr['tier'], 'المصدر' => $dr['src'], 'القاعدة' => $dr['rule']]) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                    <div style="display:flex; justify-content:flex-end; align-items:center; gap:0.75rem; flex-wrap:wrap; margin-top:0.65rem;">
                        <!-- قاعدة 2026-12-08 (أمر 172): حفظ أصفار فوق أعداد أو بنود موجودة بيترفض من غير التأكيد ده -->
                        <label class="form-hint" style="display:inline-flex; align-items:center; gap:0.35rem; cursor:pointer;">
                            <input type="checkbox" name="<?= Security::e(TrenchCalcEngine::CONFIRM_ZERO_FIELD) ?>" value="1">
                            <?= Security::e(TrenchCalcEngine::CONFIRM_ZERO_LABEL) ?>
                        </label>
                        <button type="submit" class="btn btn-primary btn-sm">صحّح وأعد الحساب</button>
                    </div>
                <?php endif; ?>
            </form>

            <!-- قيم المحرك فقط (بلا أي حساب داخل القالب — RN-040 v2) -->
            <?php
            // batch 28b: the technical lines below render only inside «تفاصيل فنية» (owner / developer); the employee sees the
            // settlement links only, and the OLAP comparison once (order header «أجور أولاب … · الفرق …»)
            $rvSettle = $returnMatSuggestions !== [] || $discrepancies !== [];
            ?>
            <?php if (Helpers::canSeeTech() || $rvSettle): ?>
            <div class="rn040-derived">
                <div class="rn040-derived-title">المقارنات والتسوية</div>
                <ul class="rn040-eq-list">
                    <?php if (Helpers::canSeeTech()): ?>
                    <li><details class="tech-details" data-tech-details><summary>تفاصيل فنية</summary><ul class="rn040-eq-list">
                    <?php if ($allowTotalM > 0): ?>
                        <li>
                            <span class="conf-pill conf-b">B</span>
                            <strong>كشف السماحات من المحرك (K-08 — بلا رقم بند):</strong>
                            وصلات LV: <span class="num"><?= Security::e((string)($cableAllowances['lv_joints'] ?? '—')) ?></span> (<span class="num"><?= Security::e(number_format((float)($cableAllowances['lv_ends_m'] ?? 0), 1)) ?>م</span>)
                            · لحامات SP: <span class="num"><?= Security::e((string)($cableAllowances['sp_count'] ?? '—')) ?></span> (<span class="num"><?= Security::e(number_format((float)($cableAllowances['sp_m'] ?? 0), 1)) ?>م</span>)
                            · نهايات 500: <span class="num"><?= Security::e((string)($cableAllowances['mv_500_ends'] ?? '—')) ?></span> (<span class="num"><?= Security::e(number_format((float)($cableAllowances['mv_ends_m'] ?? 0), 1)) ?>م</span>)
                            ← الإجمالي: <strong class="num"><?= Security::e(number_format($allowTotalM, 1)) ?>م</strong>
                        </li>
                    <?php else: ?>
                        <li>
                            <span class="conf-pill conf-c">C</span>
                            <span class="form-hint">لم تُحسب سماحات كابلات بعد (بانتظار استيراد المخطط أو بنود الوصلات).</span>
                        </li>
                    <?php endif; ?>
                    <!-- RN-020 / 1.11 #17: سماح مغذي LV ثابت بقاعدة المالك — عرض بس، من غير خانة إدخال لكل أمر -->
                    <li>
                        <span class="conf-pill conf-a">A</span>
                        <span class="form-hint">
                            سماح مغذي LV = <strong class="num"><?= Security::e(number_format((float)($cableAllowances['rates']['lv_feeder_m'] ?? \MiPro\SmartSuggestionEngine::LV_ALLOWANCE_PER_JOINT_M), 2)) ?> م</strong> لكل وصلة (2.5 م لكل طرف) — بقاعدة العقد المعتمدة، تلقائي ولا يُدخل لكل أمر.
                        </span>
                    </li>
                    <?php if ($olapLabor !== null): ?>
                        <li>
                            <span class="conf-pill conf-a">A</span>
                            <strong>مقارنة أولاب (OLAP):</strong>
                            أجور أولاب المسجّلة: <span class="num"><?= Security::e(number_format($olapLabor, 2)) ?> ر.س</span>
                            · إجمالي المقايسة الحالي: <span class="num"><?= Security::e(number_format($contractorTot, 2)) ?> ر.س</span>
                        </li>
                    <?php endif; ?>
                    </ul></details></li>
                    <?php endif; ?>
                    <?php if ($returnMatSuggestions !== [] || $discrepancies !== []): ?>
                        <li>
                            <strong>تسوية المواد والكميات بعد UDS:</strong>
                            <?php if ($returnMatSuggestions !== []): ?>
                                <a class="action-link" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=materials')) ?>"><?= Security::e(count($returnMatSuggestions)) ?> مرتجع مستودع مقترح ↗</a>
                            <?php endif; ?>
                            <?php if ($discrepancies !== []): ?>
                                · <a class="action-link" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=quantities')) ?>"><?= Security::e(count($discrepancies)) ?> اختلاف حصر مقابل المقايسة ↗</a>
                            <?php endif; ?>
                        </li>
                    <?php endif; ?>
                </ul>
            </div>
            <?php endif; ?>

            <!-- اختلافات الحصر مقابل المقايسة + «اعتماد كمية الحصر» (POST discrepancies/apply-calc) — مطوية، 0 أزرار ظاهرة -->
            <?php if ($discrepancies !== []): ?>
                <details class="rn040-fold" id="rn040-discrepancies">
                    <summary>اختلافات «حصر الكميات» مقابل «بيان الأعمال» (<span class="num"><?= Security::e(count($discrepancies)) ?></span>) — اضغط لاعتماد كمية الحصر</summary>
                    <div class="table-wrap" style="margin-top:0.55rem;">
                        <table class="table rn040-compact-table">
                            <thead><tr><th>البند</th><th>الوصف</th><th>كمية الحصر</th><th>كمية المقايسة</th><th>الفرق</th><th>قرار الحسم</th></tr></thead>
                            <tbody>
                                <?php foreach ($discrepancies as $dc): ?>
                                    <tr>
                                        <td><span class="code"><?= Security::e((string)$dc['item_code']) ?></span></td>
                                        <td><?= Security::e((string)$dc['description']) ?></td>
                                        <td class="num"><strong><?= Security::e((string)$dc['calc_qty']) ?></strong></td>
                                        <td class="num"><?= Security::e((string)$dc['boq_qty']) ?></td>
                                        <td class="num"><span class="badge badge-review"><?= Security::e((string)$dc['diff']) ?></span></td>
                                        <td>
                                            <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/discrepancies/apply-calc')) ?>" style="margin:0;">
                                                    <?= Security::csrfField() ?>
                                                    <input type="hidden" name="item_code" value="<?= Security::e((string)$dc['item_code']) ?>">
                                                    <input type="hidden" name="target_qty" value="<?= Security::e((string)$dc['calc_qty']) ?>">
                                                    <?php if (count($dc['boq_rows'] ?? []) > 1): ?>
                                                        <select name="boq_item_id" required class="form-control" style="max-width:220px;margin-bottom:4px;" aria-label="الصف اللي هتتعدّل كميته">
                                                            <option value="">اختار الصف (البند في <?= count($dc['boq_rows']) ?> صفوف)</option>
                                                            <?php foreach ($dc['boq_rows'] as $br): ?>
                                                                <option value="<?= (int)$br['id'] ?>">#<?= (int)$br['id'] ?> — كمية <?= Security::e((string)$br['quantity']) ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                    <?php else: ?>
                                                        <input type="hidden" name="boq_item_id" value="<?= Security::e((string)($dc['boq_item_id'] ?? '')) ?>">
                                                    <?php endif; ?>
                                                    <button type="submit" class="btn btn-secondary btn-sm">اعتماد كمية الحصر</button>
                                                </form>
                                            <?php else: ?>
                                                <span class="form-hint">—</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </details>
            <?php endif; ?>
        </section>

            </div>
        </details>
    </div>

    <!-- =================================================================== -->
    <!-- البطاقة (ج): جانبي — دائرة الجاهزية % + قائمة ✓ + D-09 + زر واحد   -->
    <!-- =================================================================== -->
    <aside class="readiness-aside rn040-aside">
        <h3 class="card-title" style="margin-bottom:0.75rem;">جاهزية المقايسة</h3>

        <div class="donut-wrap">
            <svg class="donut-svg" viewBox="0 0 76 76" aria-hidden="true">
                <circle class="donut-bg" cx="38" cy="38" r="30"></circle>
                <circle class="donut-fg <?= Security::e($scoreClass) ?>" cx="38" cy="38" r="30"
                        stroke-dasharray="<?= Security::e($donutDash) ?> <?= Security::e(round($donutCircumference, 1)) ?>"></circle>
                <text x="38" y="42" text-anchor="middle" fill="currentColor" font-size="16" font-weight="700"><?= Security::e($readinessScore) ?>%</text>
            </svg>
            <div>
                <strong style="display:block; font-size:0.96rem; color:<?= $approveBlockers === 0 ? 'var(--brand)' : 'var(--danger-text)' ?>;">
                    <?= $isLocked ? '✓ معتمدة' : ($reviewAwaitingDocs ? Security::e(RulesEngine::AWAITING_DOCS_LABEL) . ' — ارفع مستندات الأمر' : ($approveBlockers === 0 ? '✓ جاهز للاعتماد' : ('بقي ' . Security::e($approveBlockers) . ' مانع'))) ?>
                </strong>
                <span class="form-hint">الإصدار <span class="num">v<?= Security::e($versionNo) ?></span></span>
            </div>
        </div>

        <div class="check-list">
            <div class="check-row">
                <span>بيان الأعمال</span>
                <strong class="num" style="color:<?= $boqItems !== [] ? 'var(--brand)' : 'var(--danger-text)' ?>;"><?= $boqItems !== [] ? ('✓ ' . count($boqItems)) : 'فارغ' ?></strong>
            </div>
            <?php // owner 2026-12-10 (one name per count): «موانع الاعتماد» = the number above (RulesEngine::approvalBlockers
                  // total) and its parts, each under its own name; the «تنبيه» count (warnings) is NOT a blocker ?>
            <?php foreach (['أخطاء قواعد' => $blockerCount['rule_errors'], 'أسئلة موقع' => $blockerCount['questions'], 'بنود غير مؤكدة' => $blockerCount['unverified'], 'علامات الفريمات' => $blockerCount['frame']] as $bpName => $bpN): ?>
                <?php if ($bpN > 0): ?>
                    <div class="check-row">
                        <span>مانع: <?= Security::e($bpName) ?></span>
                        <strong class="num" style="color:var(--danger-text);"><?= Security::e($bpN) ?></strong>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($advisoryWarnings !== []): ?>
                <div class="check-row">
                    <span>تنبيهات (مش مانعة)</span>
                    <strong class="num" style="color:var(--review-text);"><?= Security::e(count($advisoryWarnings)) ?></strong>
                </div>
            <?php endif; ?>
            <div class="check-row">
                <span>المواد (SAP)</span>
                <strong class="num"><?= count($materials) + count($sapMatched) ?></strong>
            </div>
            <div class="check-row">
                <span>الاعتماد</span>
                <strong style="color:<?= $isLocked ? 'var(--brand)' : 'var(--text-soft)' ?>;"><?= $isLocked ? '✓ معتمد' : 'مسودة' ?></strong>
            </div>
        </div>

        <!-- علامات المراجعة على الفريمات (RN-061 §5) — مطوية بشكل RN-040؛ القيم والنصوص من OrderFrameChecks (نفس بوابة السيرفر).
             العنبري من غير قرار: فورم قرار (نص القرار + السبب إجباري) جوه الطي بس -->
        <?php if ($frameMarkers !== []): ?>
            <details class="rn040-fold" id="rn040-frame-checks">
                <summary>علامات المراجعة على الفريمات — <span class="num"><?= Security::e($frameBlockers) ?></span> مانع</summary>
                <div style="margin-top:0.45rem; display:flex; flex-direction:column; gap:0.45rem;">
                    <?php foreach ($frameMarkers as $fm): ?>
                        <?php $fmOpen = ($fm['tone'] ?? '') === 'red' || (($fm['tone'] ?? '') === 'amber' && ($fm['decision'] ?? null) === null); ?>
                        <div class="check-row" style="align-items:flex-start; flex-direction:column; gap:0.3rem;" data-frame-marker="<?= Security::e((string)$fm['code']) ?>" data-frame-key="<?= Security::e((string)$fm['key']) ?>" data-frame-open="<?= $fmOpen ? '1' : '0' ?>">
                            <span>
                                <span class="badge <?= ($fm['tone'] ?? '') === 'red' ? 'badge-error' : ($fmOpen ? 'badge-review' : 'badge-approved') ?>"><?= ($fm['tone'] ?? '') === 'red' ? 'مانع' : ($fmOpen ? 'محتاج قرار' : 'متحسم') ?></span>
                                <?= Security::e(Helpers::plain((string)$fm['text'])) ?>
                            </span>
                            <?php if (($fm['tone'] ?? '') === 'amber' && ($fm['decision'] ?? null) !== null): ?>
                                <span class="form-hint">✓ <?= Security::e((string)($fm['decision']['decision_note'] ?? '')) ?> — <?= Security::e((string)($fm['decision']['user_name'] ?? '')) ?></span>
                            <?php elseif (($fm['stale_decision'] ?? null) !== null): ?>
                                <span class="form-hint">القرار السابق اتاخد على قيمة <?= Security::e((string)($fm['stale_decision']['bound_value'] ?? '—')) ?> والقيمة دلوقتي <?= Security::e((string)($fm['value'] ?? '—')) ?><?php if (($fm['amount'] ?? null) !== null): ?> (مبلغ البند كان <?= Security::e((string)($fm['stale_decision']['bound_amount'] ?? '—')) ?> وبقى <?= Security::e((string)$fm['amount']) ?>)<?php endif; ?> — محتاج قرار جديد.</span>
                            <?php endif; ?>
                            <?php if (!$isLocked && ($fm['tone'] ?? '') === 'amber' && ($fm['decision'] ?? null) === null && Auth::can('orders.edit')): ?>
                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/frame-decisions')) ?>" style="margin:0; width:100%; display:flex; flex-direction:column; gap:0.3rem;" data-frame-decision-form>
                                    <?= Security::csrfField() ?>
                                    <input type="hidden" name="code" value="<?= Security::e((string)$fm['code']) ?>">
                                    <input type="hidden" name="key" value="<?= Security::e((string)$fm['key']) ?>">
                                    <input class="input" type="text" name="decision" required maxlength="400" placeholder="القرار (مثلاً: الكشط صحيح / يتعدّل)">
                                    <input class="input" type="text" name="reason" required maxlength="500" placeholder="السبب والمرجع (إجباري)">
                                    <button type="submit" class="btn btn-secondary btn-block">سجّل القرار</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </details>
            <?php // batch 28b: the marker codes for the owner, after the fold (one box, not one per marker) ?>
            <?= Helpers::techDetails(array_map(static fn(array $fm): string => (string)$fm['code'] . ': ' . (string)$fm['text'], $frameMarkers)) ?>
        <?php endif; ?>

        <!-- مراجعة ما قبل الطباعة (6 بنود إلزامية — §13): عرض بس، مطوية — القيم من SubmissionPackDataBuilder::prePrintChecklist -->
        <?php if ($prePrintChecks !== []): ?>
            <?php $ppPassed = count(array_filter($prePrintChecks, static fn(array $c): bool => !empty($c['ok']))); ?>
            <details class="rn040-fold" id="rn040-preprint">
                <summary>مراجعة ما قبل الطباعة<?= Helpers::canSeeTech() ? ' (§13)' : '' ?> — <span class="num"><?= Security::e($ppPassed) ?> / <?= Security::e(count($prePrintChecks)) ?></span></summary>
                <div style="margin-top:0.45rem; display:flex; flex-direction:column; gap:0.35rem;">
                    <?php foreach ($prePrintChecks as $ppc): ?>
                        <div class="check-row" style="align-items:flex-start;">
                            <span><strong><?= Security::e((string)$ppc['num']) ?>. <?= Security::e(Helpers::plain((string)$ppc['title'])) ?></strong><span class="form-hint" style="display:block;"><?= Security::e(Helpers::plain((string)$ppc['detail'])) ?></span><?= Helpers::techDetails(['البند' => (string)$ppc['title'], 'التفاصيل' => (string)$ppc['detail']]) ?></span>
                            <span class="badge <?= !empty($ppc['ok']) ? 'badge-approved' : 'badge-error' ?>"><?= !empty($ppc['ok']) ? '✓ سليم' : 'يحتاج مراجعة' ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </details>
        <?php endif; ?>

        <!-- ترتيب ملفات الحزمة للطباعة والتسليم حسب نوع الأمر — عرض بس، مطوية (SubmissionPackDataBuilder::packageOrderForType) -->
        <?php if ($packageOrder !== []): ?>
            <details class="rn040-fold" id="rn040-package-order">
                <summary>ترتيب ملفات الحزمة (نوع <?= Security::e((string)($order['wo_type'] ?? '')) ?>)</summary>
                <ol style="margin:0.45rem 0 0.35rem; padding-right:1.25rem; font-size:0.84rem; color:var(--text-muted);">
                    <?php foreach ($packageOrder as $poLine): ?>
                        <li><?= Security::e((string)$poLine) ?></li>
                    <?php endforeach; ?>
                </ol>
                <!-- owner 2026-12-08 (قاعدة البساطة): the print / full-pack links live once, in tab «التسليم والسجل» -->
                <span class="form-hint">الطباعة وتنزيل الحزمة من تبويب «التسليم والسجل».</span>
            </details>
        <?php endif; ?>

        <!-- D-09: زر واحد داخل بطاقة الجاهزية لتأكيد البنود الآلية (RN-040 §2.3) -->
        <?php $rvBySource = BoqRepository::unverifiedBySource($boqItems); // batch 29 / M5: the button confirms lines with a real source only ?>
        <?php if (!$isLocked && $unverifiedBoqItems !== [] && Auth::can('orders.verify')): ?>
            <div style="margin-bottom:0.65rem; padding-top:0.55rem; border-top:1px solid var(--border);">
                <?php if ($rvBySource['with'] !== []): ?>
                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/verify-all')) ?>" style="margin:0;">
                    <?= Security::csrfField() ?>
                    <button type="submit" class="btn btn-secondary btn-block">أكّد <?= Security::e(count($rvBySource['with'])) ?> سطر بمصدر</button>
                </form>
                <?php endif; ?>
                <?php foreach (['rules' => BoqRepository::RULES_REVIEW_NOTE, 'infer' => BoqRepository::AUTO_INFER_NOTE, 'without' => BoqRepository::NEEDS_SOURCE_NOTE] as $rvKey => $rvNote): ?>
                    <?php if ($rvBySource[$rvKey] !== []): ?>
                        <div class="form-hint" style="text-align:center; margin-top:0.35rem;"><span class="num"><?= Security::e(count($rvBySource[$rvKey])) ?></span> سطر <?= Security::e($rvNote) ?></div>
                    <?php endif; ?>
                <?php endforeach; ?>
                <div style="text-align:center; margin-top:0.35rem;">
                    <a href="javascript:void(0)" id="open-guided-review" class="action-link" style="font-size:0.8rem;">أو راجعها بجانب المصدر ↗</a>
                </div>
            </div>
        <?php endif; ?>

        <!-- الزر الأساسي الواحد (يتغير حسب الحالة: جهّز المقايسة ← اعتمد ← نزّل ملفات التسليم) -->
        <div style="margin-top:0.5rem;">
            <?php if ($isLocked): ?>
                <a class="btn btn-primary btn-block" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=log#delivery-files')) ?>">نزّل ملفات التسليم</a>
            <?php elseif ($boqItems === [] && Auth::can('orders.edit')): ?>
                <!-- ق-ز: زرار البناء الواحد «جهّز المقايسة» (بالمرفقات منها، ومن غير مرفقات بالسيناريو) -->
                <?php $buildBoqWide = false; require dirname(__DIR__) . '/partials/build_boq_form.php'; ?>
            <?php elseif (Auth::can('orders.approve')): ?>
                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/status')) ?>" style="margin:0;">
                    <?= Security::csrfField() ?>
                    <input type="hidden" name="to_status" value="approved">
                    <input type="hidden" name="note" value="اعتماد وإصدار نسخة v<?= Security::e($versionNo) ?>">
                    <button type="submit"
                            class="btn btn-primary btn-block"
                            <?= $approveBlockers > 0 ? 'disabled style="opacity:0.55; cursor:not-allowed;" title="أغلق الموانع المتبقية قبل الاعتماد"' : '' ?>>
                        اعتمد
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </aside>
</div>

<!-- Shared single Decision Modal (avoids repeating a form/button per warning!) -->
<?php if (!$isLocked): ?>
<dialog id="decision-modal" style="border:1px solid var(--border); border-radius:14px; padding:1.2rem; width:min(92vw, 480px); background:var(--surface); color:var(--text); box-shadow:0 20px 48px rgba(0,0,0,0.25);">
    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/decisions/add')) ?>" style="margin:0;">
        <?= Security::csrfField() ?>
        <input type="hidden" name="rule_code" id="dm-rule-code" value="">
        <h3 style="margin:0 0 0.35rem; font-size:1rem;">تسجيل قرار موثّق <span id="dm-rule-label" class="code"></span></h3>
        <p id="dm-rule-title" class="form-hint" style="margin:0 0 0.75rem;"></p>
        <div class="form-group" style="margin-bottom:0.85rem;">
            <label class="form-label" for="dm-note">سبب القرار (يُسجّل باسمك وتاريخه)</label>
            <input class="input" id="dm-note" type="text" name="decision_note" required placeholder="اكتب مبرر القرار الهندسي...">
        </div>
        <div style="display:flex; gap:0.5rem; justify-content:flex-end;">
            <button type="button" class="btn btn-secondary btn-sm" onclick="document.getElementById('decision-modal').close()">إلغاء</button>
            <button type="submit" class="btn btn-primary btn-sm">حفظ القرار</button>
        </div>
    </form>
</dialog>
<script>
(function(){
    var dlg = document.getElementById('decision-modal');
    if (!dlg) return;
    document.querySelectorAll('[data-open-decision]').forEach(function(el){
        el.addEventListener('click', function(e){
            e.preventDefault();
            var code = el.getAttribute('data-open-decision') || '';
            var title = el.getAttribute('data-decision-title') || '';
            document.getElementById('dm-rule-code').value = code;
            document.getElementById('dm-rule-label').textContent = el.getAttribute('data-decision-label') || ''; // batch 28b: the rule code for the owner only
            document.getElementById('dm-rule-title').textContent = title;
            document.getElementById('dm-note').value = '';
            if (typeof dlg.showModal === 'function') dlg.showModal();
            document.getElementById('dm-note').focus();
        });
    });
})();
</script>
<?php endif; ?>
