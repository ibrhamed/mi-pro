<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\Helpers;
use MiPro\Security;
use MiPro\SmartSuggestionEngine;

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
/** @var array<int, array<string, mixed>> $readinessGate */
/** @var array<int, array<string, mixed>> $pre155Audit */

$siteQuestionsCatalog = $siteQuestionsCatalog ?? [];
$pendingProposals     = $pendingProposals ?? [];

$blockingWarnings = array_values(array_filter($warnings, static fn(array $w): bool => ($w['severity'] ?? '') === 'error'));
$advisoryWarnings = array_values(array_filter($warnings, static fn(array $w): bool => ($w['severity'] ?? '') !== 'error'));

$unansweredQs = array_values(array_filter($siteQuestionsCatalog, static fn(array $q): bool => empty($q['answered'])));
$answeredQs   = array_values(array_filter($siteQuestionsCatalog, static fn(array $q): bool => !empty($q['answered'])));
// RN-013: optional questions (no item / evidence-gated Q-03B, Q-08B without evidence) are shown but never counted as «المطلوب منك»
$blockingUnansweredQs = array_values(array_filter($unansweredQs, static fn(array $q): bool => ($q['blocking'] ?? true) !== false));
$suggestedABCount = count(array_filter($unansweredQs, static fn(array $q): bool => in_array($q['suggested_tier'] ?? '', ['A', 'B'], true) && (float)($q['suggested_qty'] ?? 0) > 0));

$remainingItemsCount = count($blockingWarnings) + count($blockingUnansweredQs) + count($unverifiedBoqItems);
$topSuggestions = array_slice($smartSuggestions, 0, 12);
$extraSuggestions = array_slice($smartSuggestions, 12);

// Build Unified 1-of-N Focused Decision Queue (Blockers -> Site Questions -> B/C Suggestions -> Bulk D-09)
$decisionQueue = [];
foreach ($blockingWarnings as $bw) {
    $decisionQueue[] = [
        'kind'    => 'blocker',
        'tone'    => 'red',
        'badge'   => 'مانع اعتماد · ' . (string)$bw['rule_code'],
        'title'   => (string)$bw['title'],
        'now'     => 'حرج (يمنع الاعتماد)',
        'target'  => 'معالجة أو قرار مهندس موثق',
        'impact'  => 'بوابة الاعتماد',
        'why'     => (string)($bw['message'] ?? ''),
        'jump'    => '#box-a-warnings',
        'cta'     => 'اذهب لمعالجة المانع ↓',
    ];
}
foreach ($blockingUnansweredQs as $uq) {
    $qSug = (float)($uq['suggested_qty'] ?? 0);
    $decisionQueue[] = [
        'kind'    => 'question',
        'tone'    => 'blue',
        'badge'   => 'سؤال موقع · ' . (string)$uq['q_id'],
        'title'   => (string)$uq['question_text'],
        'now'     => 'بلا إجابة',
        'target'  => $qSug > 0 ? ('مقترح: ' . $qSug . ' ' . (string)($uq['unit'] ?? '')) : 'نعم / لا (بناءً على الواقع)',
        'impact'  => (string)($uq['item_code'] ?: 'تدقيق موقع'),
        'why'     => (string)(($uq['suggested_basis'] ?? '') ?: (($uq['source_hint'] ?? '') ?: 'سؤال ميداني إلزامي قبل الاعتماد للتأكد من عدم نسيان بنود منفذة.')),
        'jump'    => '#box-b-questions',
        'cta'     => 'أجب على السؤال ↓',
    ];
}
foreach (array_slice($smartSuggestions, 0, 8) as $sq) {
    $decisionQueue[] = [
        'kind'    => 'suggestion',
        'tone'    => 'amber',
        'badge'   => 'اقتراح ذكي · فئة ' . (string)($sq['confidence_tier'] ?? 'B') . ' (' . (string)($sq['source_id'] ?? 'S-01') . ')',
        'title'   => (string)$sq['item_code'] . ' — ' . (string)$sq['description'],
        'now'     => 'غير مضاف',
        'target'  => (string)$sq['quantity'] . ' ' . (string)$sq['unit'],
        'impact'  => number_format((float)$sq['estimated_total'], 2) . ' ر.س',
        'why'     => (string)$sq['reason'],
        'jump'    => '#box-c-suggestions',
        'cta'     => 'طبّق أو ارفض ↓',
    ];
}
if ($unverifiedBoqItems !== []) {
    $decisionQueue[] = [
        'kind'    => 'verify',
        'tone'    => 'amber',
        'badge'   => 'بوابة D-09 · فئة A',
        'title'   => count($unverifiedBoqItems) . ' بند مستخرج آلياً بانتظار تأكيدك البشري',
        'now'     => count($unverifiedBoqItems) . ' غير مؤكد',
        'target'  => 'تأكيد بشري بالجملة أو بجانب المصدر',
        'impact'  => 'فتح بوابة الاعتماد',
        'why'     => 'بوابة D-09 ثابتة: لا يدخل أي بند الإصدار المعتمد بدون تأكيدك.',
        'jump'    => '#box-d-verify',
        'cta'     => 'انتقل للتأكيد الآن ↓',
    ];
}
?>
<div class="review-layout">
    <div>
        <?php if (!$isLocked && $decisionQueue !== []): ?>
            <!-- Focused 1-of-N Decision Card (OrderDecide) -->
            <section class="sub-card" id="focused-decision-card" style="border-right:5px solid var(--sem-red); background:var(--surface); margin-bottom:1rem; box-shadow:var(--shadow-sm);">
                <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem; flex-wrap:wrap; margin-bottom:0.55rem;">
                    <div style="display:flex; align-items:center; gap:0.45rem; flex-wrap:wrap;">
                        <span class="badge badge-neutral num" id="dq-counter">1 من <?= Security::e(count($decisionQueue)) ?></span>
                        <span class="badge badge-error" id="dq-badge"><?= Security::e($decisionQueue[0]['badge']) ?></span>
                    </div>
                    <div style="display:flex; gap:0.35rem;">
                        <button type="button" class="btn btn-secondary btn-sm" id="dq-prev" title="السابق">→ السابق</button>
                        <button type="button" class="btn btn-secondary btn-sm" id="dq-next" title="التالي">التالي ←</button>
                    </div>
                </div>

                <h2 class="card-title" id="dq-title" style="font-size:1.05rem; margin-bottom:0.65rem;"><?= Security::e($decisionQueue[0]['title']) ?></h2>

                <div style="display:grid; grid-template-columns:repeat(3, minmax(0, 1fr)); gap:0.55rem; margin-bottom:0.65rem;">
                    <div style="padding:0.5rem 0.65rem; border-radius:9px; background:var(--surface-muted); border:1px solid var(--border);">
                        <div class="form-hint">الآن</div>
                        <strong id="dq-now" style="font-size:0.88rem;"><?= Security::e($decisionQueue[0]['now']) ?></strong>
                    </div>
                    <div style="padding:0.5rem 0.65rem; border-radius:9px; background:var(--surface-muted); border:1px solid var(--border);">
                        <div class="form-hint">المقترح / المطلوب</div>
                        <strong id="dq-target" style="font-size:0.88rem; color:var(--brand);"><?= Security::e($decisionQueue[0]['target']) ?></strong>
                    </div>
                    <div style="padding:0.5rem 0.65rem; border-radius:9px; background:var(--surface-muted); border:1px solid var(--border);">
                        <div class="form-hint">الأثر المالي / البوابة</div>
                        <strong id="dq-impact" class="num" style="font-size:0.88rem;"><?= Security::e($decisionQueue[0]['impact']) ?></strong>
                    </div>
                </div>

                <div id="dq-why-panel" style="display:none; padding:0.6rem 0.75rem; border-radius:9px; background:var(--surface-muted); border:1px dashed var(--border-strong); margin-bottom:0.65rem; font-size:0.86rem; color:var(--text-muted);">
                    <strong style="color:var(--text);">لماذا والمرجع:</strong> <span id="dq-why"><?= Security::e($decisionQueue[0]['why']) ?></span>
                </div>

                <div style="display:flex; gap:0.5rem; flex-wrap:wrap; align-items:center;">
                    <a id="dq-cta" class="btn btn-primary btn-sm" href="<?= Security::e($decisionQueue[0]['jump']) ?>"><?= Security::e($decisionQueue[0]['cta']) ?></a>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="var p=document.getElementById('dq-why-panel'); p.style.display=(p.style.display==='none'?'block':'none');">ليه؟ والمرجع</button>
                </div>
            </section>
            <script>
            (function(){
                var q = <?= json_encode($decisionQueue, JSON_UNESCAPED_UNICODE) ?>;
                if (!q || !q.length) return;
                var idx = 0;
                var card = document.getElementById('focused-decision-card');
                var colors = {red:'var(--sem-red)', amber:'var(--sem-amber)', blue:'var(--sem-blue)', teal:'var(--sem-teal)'};
                var badgeCls = {red:'badge badge-error', amber:'badge badge-review', blue:'badge badge-ready', teal:'badge badge-approved'};
                function render(){
                    var it = q[idx];
                    card.style.borderRightColor = colors[it.tone] || 'var(--brand)';
                    document.getElementById('dq-counter').textContent = (idx + 1) + ' من ' + q.length;
                    var b = document.getElementById('dq-badge');
                    b.textContent = it.badge;
                    b.className = badgeCls[it.tone] || 'badge badge-neutral';
                    document.getElementById('dq-title').textContent = it.title;
                    document.getElementById('dq-now').textContent = it.now;
                    document.getElementById('dq-target').textContent = it.target;
                    document.getElementById('dq-impact').textContent = it.impact;
                    document.getElementById('dq-why').textContent = it.why;
                    var cta = document.getElementById('dq-cta');
                    cta.href = it.jump;
                    cta.textContent = it.cta;
                }
                document.getElementById('dq-next').addEventListener('click', function(){ idx = (idx + 1) % q.length; render(); });
                document.getElementById('dq-prev').addEventListener('click', function(){ idx = (idx - 1 + q.length) % q.length; render(); });
            })();
            </script>
        <?php endif; ?>

        <!-- Rule Version Recalculation Proposals Banner (قديم ← جديد — Spec §8 / AC-08) -->
        <?php if (!$isLocked && $pendingProposals !== [] && Auth::can('orders.edit')): ?>
            <div class="sub-card" style="border-right:4px solid #d97706; background:#fffbeb; margin-bottom:1rem;">
                <h2 class="card-title" style="color:#92400e; margin-bottom:0.4rem;">
                    اقتراحات إعادة حساب بعد تحديث سجل القواعد (<?= Security::e(count($pendingProposals)) ?>)
                </h2>
                <p class="form-hint" style="margin:0 0 0.6rem;">لا يُعاد الحساب بصمت أبداً — راجع الفارق (قديم ← جديد) ثم اقبل أو ارفض التحديث.</p>
                <?php foreach ($pendingProposals as $pp): ?>
                    <?php $df = (array)($pp['diff'] ?? []); ?>
                    <div style="border:1px solid #fde68a; background:#fff; border-radius:8px; padding:0.65rem; margin-bottom:0.5rem;">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
                            <div>
                                <span class="badge badge-review num"><?= Security::e((string)$pp['rule_id']) ?> · v<?= (int)$pp['from_version'] ?> ← v<?= (int)$pp['to_version'] ?></span>
                                <strong style="margin-right:0.35rem;"><?= Security::e((string)($df['title'] ?? '')) ?></strong>
                            </div>
                            <div style="display:flex; gap:0.35rem;">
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
                        <div class="form-hint" style="margin-top:0.35rem;">
                            <strong>قديم:</strong> <?= Security::e((string)($df['old_formula'] ?? '—')) ?>
                            · <strong>جديد:</strong> <?= Security::e((string)($df['new_formula'] ?? '—')) ?>
                            <?php if (!empty($df['change_note'])): ?>
                                · <em>(<?= Security::e((string)$df['change_note']) ?>)</em>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- ================================================================= -->
        <!-- الصندوق (أ): تنبيهات تمنع الاعتماد (V / D-09 / V-20..V-34)        -->
        <!-- ================================================================= -->
        <div id="box-a-warnings" class="sub-card" style="border-right:4px solid <?= $blockingWarnings !== [] ? 'var(--danger-text,#b91c1c)' : 'var(--brand)' ?>; margin-bottom:1rem;">
            <div class="section-toolbar" style="margin-bottom:0.65rem;">
                <div>
                    <h2 class="card-title">
                        (أ) تنبيهات تمنع الاعتماد (<?= Security::e(count($blockingWarnings)) ?> حرج · <?= Security::e(count($advisoryWarnings)) ?> تنبيه)
                    </h2>
                    <span class="form-hint">عالج الأخطاء الحرجة أو سجّل قراراً هندسياً موثقاً — يُمنع الاعتماد حتى تصبح الأخطاء الحرجة صفراً.</span>
                </div>
                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/review/run')) ?>" style="margin:0;">
                    <?= Security::csrfField() ?>
                    <button type="submit" class="btn btn-secondary btn-sm">إعادة فحص القواعد</button>
                </form>
            </div>

            <?php if ($warnings === []): ?>
                <div class="alert alert-success" style="margin:0;">ممتاز! لا توجد أي أخطاء أو تنبيهات مفتوحة على أمر العمل.</div>
            <?php else: ?>
                <div class="warning-list">
                    <?php foreach (array_merge($blockingWarnings, $advisoryWarnings) as $w): ?>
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
                                        <?php elseif ($wCode === 'D-03B' || $wCode === 'V-26'): ?>
                                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/reprice')) ?>" style="margin:0;">
                                                <?= Security::csrfField() ?>
                                                <button type="submit" class="btn btn-secondary btn-sm">🔄 إعادة تسعير</button>
                                            </form>
                                        <?php elseif ($wCode === 'D-09' && Auth::can('orders.verify')): ?>
                                            <a class="btn btn-primary btn-sm" href="#box-d-verify">تأكيد بالجملة ↓</a>
                                        <?php elseif (in_array($wCode, ['D-10', 'D-10B', 'V-20', 'V-24', 'V-27', 'V-28', 'V-30'], true)): ?>
                                            <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=boq')) ?>">فتح بيان الأعمال ←</a>
                                        <?php elseif (in_array($wCode, ['D-11', 'D-11B', 'D-13', 'D-02A', 'D-02B', 'V-33'], true)): ?>
                                            <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=documents')) ?>">فتح المرفقات ←</a>
                                        <?php elseif (in_array($wCode, ['D-12A', 'D-12B', 'V-21', 'V-31'], true)): ?>
                                            <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '?tab=materials')) ?>">فتح موازنة المواد ←</a>
                                        <?php elseif ($wCode === 'V-38'): ?>
                                            <a class="btn btn-secondary btn-sm" href="#box-b-questions">أسئلة الموقع ↓</a>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <p class="warning-msg"><?= Security::e((string)$w['message']) ?></p>

                            <details style="margin-top:0.4rem;">
                                <summary class="form-hint" style="cursor:pointer; font-weight:600; color:var(--brand);">سجّل قرارًا موثّقًا للقاعدة <?= Security::e($wCode) ?></summary>
                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/decisions/add')) ?>" style="display:flex; gap:0.45rem; margin-top:0.45rem; flex-wrap:wrap;">
                                    <?= Security::csrfField() ?>
                                    <input type="hidden" name="rule_code" value="<?= Security::e($wCode) ?>">
                                    <input class="input" type="text" name="decision_note" placeholder="اكتب قرار المراجع وسببه (يُسجّل باسمك وتاريخه)..." style="flex:1 1 240px;" required>
                                    <button type="submit" class="btn btn-primary btn-sm">تأكيد القرار</button>
                                </form>
                            </details>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- ================================================================= -->
        <!-- الصندوق (ب): أسئلة الموقع بلا إجابة (Q-01..Q-15 — لا يمر بند بالسكوت) -->
        <!-- ================================================================= -->
        <div id="box-b-questions" class="sub-card" style="border-right:4px solid <?= $unansweredQs !== [] ? '#2563eb' : 'var(--brand)' ?>; margin-bottom:1rem;">
            <div class="section-toolbar" style="margin-bottom:0.7rem; flex-wrap:wrap; gap:0.5rem;">
                <div>
                    <h2 class="card-title">
                        (ب) أسئلة الموقع (بقي <?= Security::e(count($unansweredQs)) ?> بلا إجابة · حُسم <?= Security::e(count($answeredQs)) ?>)
                    </h2>
                    <span class="form-hint">بوابة إلزامية قبل الاعتماد (AC-09): كل سؤال يُحسم بكمية أو «لا» مع تسجيل المجيب والوقت.</span>
                </div>
                <?php if ($unansweredQs !== [] && !$isLocked && Auth::can('orders.edit')): ?>
                    <div style="display:flex; gap:0.4rem; flex-wrap:wrap;">
                        <?php if ($suggestedABCount > 0): ?>
                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/site-questions/accept-suggested')) ?>" style="margin:0;">
                                <?= Security::csrfField() ?>
                                <button type="submit" class="btn btn-primary btn-sm">✓ اقبل كل الإجابات المقترحة A/B (<?= Security::e($suggestedABCount) ?>)</button>
                            </form>
                        <?php endif; ?>
                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/site-questions/bulk-no')) ?>" style="margin:0;">
                            <?= Security::csrfField() ?>
                            <button type="submit" class="btn btn-secondary btn-sm">كل ما ليس له كمية مقترحة: لا</button>
                        </form>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($unansweredQs === []): ?>
                <div class="alert alert-success" style="margin-bottom:0.6rem;">✓ تم حسم جميع أسئلة الموقع المنطبقة على هذا الأمر.</div>
            <?php else: ?>
                <?php foreach ($unansweredQs as $sq): ?>
                    <div class="site-q-item">
                        <div class="site-q-row">
                            <div style="flex:1 1 280px;">
                                <div style="display:flex; align-items:center; gap:0.4rem; flex-wrap:wrap;">
                                    <span class="badge badge-neutral num"><?= Security::e((string)$sq['q_id']) ?></span>
                                    <span class="code"><?= Security::e((string)$sq['item_code']) ?></span>
                                    <?php if (!empty($sq['suggested_tier'])): ?>
                                        <span class="badge <?= $sq['suggested_tier'] === 'A' ? 'badge-approved' : ($sq['suggested_tier'] === 'B' ? 'badge-ready' : 'badge-review') ?>">
                                            مقترح فئة <?= Security::e((string)$sq['suggested_tier']) ?>: <?= Security::e((string)$sq['suggested_qty']) ?>
                                        </span>
                                    <?php endif; ?>
                                    <strong><?= Security::e((string)$sq['question_text']) ?></strong>
                                    <?php if (empty($sq['blocking'])): ?>
                                        <span class="badge badge-neutral">اختياري</span>
                                    <?php endif; ?>
                                </div>
                                <span class="form-hint">
                                    <?= Security::e((string)$sq['source_hint']) ?>
                                    <?php if (!empty($sq['evidence'])): ?>
                                        · <strong><?= Security::e((string)$sq['evidence']) ?></strong>
                                    <?php endif; ?>
                                    <?php if (!empty($sq['suggested_basis'])): ?>
                                        · <strong><?= Security::e((string)$sq['suggested_basis']) ?></strong>
                                    <?php endif; ?>
                                </span>
                            </div>

                            <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/site-questions/answer')) ?>" style="display:flex; gap:0.4rem; align-items:center; margin:0; flex-wrap:wrap;">
                                    <?= Security::csrfField() ?>
                                    <input type="hidden" name="question_key" value="<?= Security::e((string)$sq['q_id']) ?>">
                                    <input type="hidden" name="item_code" value="<?= Security::e((string)$sq['item_code']) ?>">
                                    <input class="input input-compact" type="number" step="0.01" min="0" name="quantity" value="<?= $sq['suggested_qty'] !== null ? Security::e((string)$sq['suggested_qty']) : '' ?>" placeholder="الكمية" dir="ltr" style="width:76px;">
                                    <span class="form-hint"><?= Security::e((string)$sq['unit']) ?></span>
                                    <button type="submit" name="answer" value="yes" class="btn btn-primary btn-sm">تطبيق</button>
                                    <?php if (!empty($sq['allows_no'])): ?>
                                        <button type="submit" name="answer" value="no" class="btn btn-secondary btn-sm">لا</button>
                                    <?php endif; ?>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <?php if ($answeredQs !== []): ?>
                <details style="margin-top:0.65rem;">
                    <summary class="form-hint" style="cursor:pointer; font-weight:700; color:var(--brand);">
                        ما تم حسمه (<?= Security::e(count($answeredQs)) ?> سؤال) — اضغط للعرض أو التغيير
                    </summary>
                    <div style="margin-top:0.5rem;">
                        <?php foreach ($answeredQs as $aq): ?>
                            <div class="site-q-item" style="opacity:0.9;">
                                <div class="site-q-row">
                                    <div style="flex:1 1 240px;">
                                        <span class="badge badge-neutral num"><?= Security::e((string)$aq['q_id']) ?></span>
                                        <strong><?= Security::e((string)$aq['question_text']) ?></strong>
                                        <span class="form-hint" style="display:block;">
                                            المجيب: <?= Security::e((string)($aq['answered_by'] ?? '—')) ?>
                                            <?= !empty($aq['answered_at']) ? (' · ' . Security::e((string)$aq['answered_at'])) : '' ?>
                                        </span>
                                    </div>
                                    <div style="display:flex; align-items:center; gap:0.4rem;">
                                        <span class="badge <?= $aq['answer'] === 'yes' ? 'badge-approved' : 'badge-neutral' ?>">
                                            <?= $aq['answer'] === 'yes' ? ('نعم · ' . Security::e((string)$aq['quantity']) . ' ' . Security::e((string)$aq['unit'])) : 'لا' ?>
                                        </span>
                                        <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                                            <details>
                                                <summary class="btn btn-secondary btn-sm" style="cursor:pointer;list-style:none;">تغيير</summary>
                                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/site-questions/answer')) ?>" style="display:flex; gap:0.35rem; margin-top:0.35rem; align-items:center;">
                                                    <?= Security::csrfField() ?>
                                                    <input type="hidden" name="question_key" value="<?= Security::e((string)$aq['q_id']) ?>">
                                                    <input type="hidden" name="item_code" value="<?= Security::e((string)$aq['item_code']) ?>">
                                                    <input class="input input-compact" type="number" step="0.01" min="0" name="quantity" value="<?= Security::e((string)($aq['quantity'] ?? 0)) ?>" dir="ltr" style="width:68px;">
                                                    <button type="submit" name="answer" value="yes" class="btn btn-primary btn-sm">نعم</button>
                                                    <button type="submit" name="answer" value="no" class="btn btn-secondary btn-sm">لا</button>
                                                </form>
                                            </details>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endif; ?>
        </div>

        <!-- ================================================================= -->
        <!-- الصندوق (ج): اقتراحات الفئة B / C ببطاقة الاقتراح الموحدة (§4.2)  -->
        <!-- ================================================================= -->
        <?php if (!$isLocked && $smartSuggestions !== [] && Auth::can('orders.edit')): ?>
            <?php
            $suggTotalValue = 0.0;
            foreach ($smartSuggestions as $sg) {
                $suggTotalValue += (float)($sg['estimated_total'] ?? 0);
            }
            $renderSuggRow = static function (array $sg) use ($orderId): void {
                $tier = (string)($sg['confidence_tier'] ?? 'B');
                $tierCls = $tier === 'A' ? 'badge-approved' : ($tier === 'B' ? 'badge-ready' : 'badge-review');
                $srcLink = (string)($sg['source_ref_link'] ?? '?tab=review');
                ?>
                <tr>
                    <td>
                        <span class="code"><?= Security::e((string)$sg['item_code']) ?></span>
                        <div style="margin-top:0.2rem; display:flex; gap:0.25rem; flex-wrap:wrap;">
                            <span class="badge <?= $tierCls ?>">فئة <?= Security::e($tier) ?></span>
                            <span class="badge badge-neutral num"><?= Security::e((string)($sg['source_id'] ?? 'S-01')) ?></span>
                            <?php if (!empty($sg['small_sample_badge'])): ?>
                                <span class="badge badge-review">عينة صغيرة</span>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td>
                        <strong><?= Security::e((string)$sg['description']) ?></strong>
                        <span class="wo-sub">
                            <?= Security::e((string)$sg['reason']) ?>
                            · <a href="<?= Security::e(Helpers::url('/orders/' . $orderId . $srcLink)) ?>">عرض المصدر ↗</a>
                        </span>
                    </td>
                    <td class="num"><strong><?= Security::e((string)$sg['quantity']) ?></strong> <span class="form-hint"><?= Security::e((string)$sg['unit']) ?></span></td>
                    <td class="num"><strong><?= Security::e(number_format((float)$sg['estimated_total'], 2)) ?></strong></td>
                    <td>
                        <div style="display:flex; flex-direction:column; gap:0.35rem;">
                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/suggestions/apply')) ?>" style="margin:0; display:flex; gap:0.3rem; align-items:center;">
                                <?= Security::csrfField() ?>
                                <input type="hidden" name="item_code" value="<?= Security::e((string)$sg['item_code']) ?>">
                                <input class="input input-compact" type="number" step="0.01" min="0.01" name="custom_qty" value="<?= Security::e((string)$sg['quantity']) ?>" style="width:70px;" dir="ltr" title="عدّل الكمية قبل التطبيق">
                                <button type="submit" class="btn btn-primary btn-sm">تطبيق</button>
                            </form>
                            <details>
                                <summary class="form-hint" style="cursor:pointer; color:var(--danger-text,#b91c1c); font-weight:600;">رفض (مع السبب)</summary>
                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/suggestions/reject')) ?>" style="margin:0.3rem 0 0; display:flex; gap:0.25rem; flex-wrap:wrap;">
                                    <?= Security::csrfField() ?>
                                    <input type="hidden" name="item_code" value="<?= Security::e((string)$sg['item_code']) ?>">
                                    <input type="hidden" name="source_id" value="<?= Security::e((string)($sg['source_id'] ?? 'S-01')) ?>">
                                    <input type="hidden" name="confidence_tier" value="<?= Security::e($tier) ?>">
                                    <input type="hidden" name="suggested_qty" value="<?= Security::e((string)$sg['quantity']) ?>">
                                    <input type="hidden" name="source_hash" value="<?= Security::e((string)($sg['source_hash'] ?? '')) ?>">
                                    <select name="rejection_reason" class="select" style="font-size:0.78rem; padding:0.2rem 0.4rem;" required>
                                        <option value="">اختر السبب...</option>
                                        <?php foreach (SmartSuggestionEngine::REJECTION_REASONS as $rr): ?>
                                            <option value="<?= Security::e($rr) ?>"><?= Security::e($rr) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn btn-secondary btn-sm">رفض</button>
                                </form>
                            </details>
                        </div>
                    </td>
                </tr>
                <?php
            };
            ?>
            <div id="box-c-suggestions" class="sub-card" style="border-right:4px solid var(--brand); margin-bottom:1rem;">
                <div class="section-toolbar" style="margin-bottom:0.7rem;">
                    <div>
                        <h2 class="card-title">(ج) اقتراحات ذكية مرتّبة بالأولوية (<?= Security::e(count($smartSuggestions)) ?> بند · <?= Security::e(number_format($suggTotalValue, 2)) ?> ر.س)</h2>
                        <span class="form-hint">مرتّبة حسب الأثر المالي × (1 − الثقة) · كل رفض مع سبب يُغذّي محرك التعلم المستمر ولا يتكرر.</span>
                    </div>
                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/suggestions/apply')) ?>" style="margin:0;">
                        <?= Security::csrfField() ?>
                        <button type="submit" class="btn btn-primary btn-sm">⚡ تطبيق الكل (<?= Security::e(count($smartSuggestions)) ?>)</button>
                    </form>
                </div>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>البند والفئة</th>
                                <th>الوصف وسبب الاقتراح والمصدر</th>
                                <th>الكمية</th>
                                <th>الأثر المالي (ر.س)</th>
                                <th>تطبيق / رفض</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($topSuggestions as $sg) { $renderSuggRow($sg); } ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($extraSuggestions !== []): ?>
                    <details style="margin-top:0.65rem;">
                        <summary class="btn btn-secondary btn-sm" style="cursor:pointer;list-style:none;">عرض الكل (+<?= Security::e(count($extraSuggestions)) ?> اقتراح إضافي)</summary>
                        <div class="table-wrap" style="margin-top:0.55rem;">
                            <table class="table">
                                <tbody>
                                    <?php foreach ($extraSuggestions as $sg) { $renderSuggRow($sg); } ?>
                                </tbody>
                            </table>
                        </div>
                    </details>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- ================================================================= -->
        <!-- الصندوق (د): بنود الفئة A المستخرجة آلياً للتأكيد بالجملة (D-09)  -->
        <!-- ================================================================= -->
        <div id="box-d-verify" class="sub-card" style="border-right:4px solid var(--brand); background:<?= $unverifiedBoqItems !== [] ? 'var(--brand-soft, #e4f2ee)' : 'var(--surface)' ?>; margin-bottom:1rem;">
            <div class="section-toolbar" style="margin-bottom:0.45rem;">
                <div>
                    <h2 class="card-title" style="color:var(--brand);">(د) التأكيد بالجملة للبنود المستخرجة آلياً (<?= Security::e(count($unverifiedBoqItems)) ?> بانتظار التأكيد — D-09)</h2>
                    <span class="form-hint">بوابة D-09 ثابتة: لا يدخل أي بند الإصدار المعتمد بدون تأكيد بشري — اضغط Enter في المراجعة السريعة أو أكّد الكل بضغطة واحدة.</span>
                </div>
                <?php if (!$isLocked && $unverifiedBoqItems !== [] && Auth::can('orders.verify')): ?>
                    <div style="display:flex; gap:0.45rem; flex-wrap:wrap;">
                        <button type="button" id="open-guided-review" class="btn btn-primary btn-sm">⚡ مراجعة بجانب المصدر (<?= Security::e(count($unverifiedBoqItems)) ?>)</button>
                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/boq/verify-all')) ?>" style="margin:0;">
                            <?= Security::csrfField() ?>
                            <button type="submit" class="btn btn-secondary btn-sm">تأكيد الكل بالجملة ✓</button>
                        </form>
                    </div>
                <?php elseif ($unverifiedBoqItems === []): ?>
                    <span class="badge badge-approved">✓ جميع البنود مؤكدة بشرياً</span>
                <?php endif; ?>
            </div>
        </div>

        <!-- Discrepancies + Drawing Counts (K-01..K-07) + Readiness Gate + Pre-155 Checklist -->
        <?php if ($discrepancies !== []): ?>
            <div class="sub-card" style="border-right:4px solid var(--review-text); margin-bottom:1rem;">
                <h2 class="card-title" style="margin-bottom:0.5rem;">اختلافات الكميات بين «حصر الكميات» و«بيان الأعمال» (<?= Security::e(count($discrepancies)) ?>)</h2>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>البند</th><th>الوصف</th><th>كمية الحصر</th><th>كمية المقايسة</th><th>الفرق</th><th>قرار الحسم</th></tr></thead>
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

        <details class="sub-card" style="margin-bottom:1rem;">
            <summary style="cursor:pointer; font-weight:700;">أعداد الكروكي المشتقة بقواعد العقد (K-01..K-07 / D-01..D-07)</summary>
            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/drawing-counts/save')) ?>" style="margin-top:0.75rem;">
                <?= Security::csrfField() ?>
                <div class="form-grid-4">
                    <div class="form-group"><label class="form-label">مغذيات LV 70</label><input class="input" type="number" min="0" name="lv_70_feeders" value="<?= Security::e($drawingCounts['lv_70_feeders'] ?? 0) ?>" dir="ltr"></div>
                    <div class="form-group"><label class="form-label">مغذيات LV 185</label><input class="input" type="number" min="0" name="lv_185_feeders" value="<?= Security::e($drawingCounts['lv_185_feeders'] ?? 0) ?>" dir="ltr"></div>
                    <div class="form-group"><label class="form-label">مغذيات LV 300</label><input class="input" type="number" min="0" name="lv_300_feeders" value="<?= Security::e($drawingCounts['lv_300_feeders'] ?? 0) ?>" dir="ltr"></div>
                    <div class="form-group"><label class="form-label">عدد الكبائن</label><input class="input" type="number" min="0" name="pillars_count" value="<?= Security::e($drawingCounts['pillars_count'] ?? 0) ?>" dir="ltr"></div>
                    <div class="form-group"><label class="form-label">لحامات MV 500 SP</label><input class="input" type="number" min="0" name="mv_500_joints" value="<?= Security::e($drawingCounts['mv_500_joints'] ?? 0) ?>" dir="ltr"></div>
                    <div class="form-group"><label class="form-label">نهايات MV 500</label><input class="input" type="number" min="0" name="mv_500_terms" value="<?= Security::e($drawingCounts['mv_500_terms'] ?? 0) ?>" dir="ltr"></div>
                    <div class="form-group"><label class="form-label">اختبارات مسارات MV (K-07)</label><input class="input" type="number" min="0" name="mv_tests_count" value="<?= Security::e($drawingCounts['mv_tests_count'] ?? 0) ?>" dir="ltr"></div>
                    <div class="form-group" style="justify-content:flex-end;">
                        <?php if (!$isLocked): ?><button type="submit" class="btn btn-primary btn-sm">احسب وطبّق (K-02..K-07)</button><?php endif; ?>
                    </div>
                </div>
            </form>
        </details>

        <!-- Readiness Gate & Pre-155 23-Item Checklist -->
        <?php
        $pre155Audit = $pre155Audit ?? [];
        if ($pre155Audit !== []):
            $appTotal = 0; $appReady = 0;
            foreach ($pre155Audit as $p155) {
                if (!empty($p155['applicable'])) {
                    $appTotal++;
                    if (!empty($p155['ready'])) { $appReady++; }
                }
            }
        ?>
            <details class="sub-card">
                <summary style="cursor:pointer; display:flex; align-items:center; justify-content:space-between; gap:0.75rem; font-weight:700;">
                    <span>قائمة تدقيق حزمة ما قبل إجراء 155 (23 مستنداً رسمياً — <?= Security::e($appReady) ?>/<?= Security::e($appTotal) ?> منطبق ومكتمل)</span>
                    <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/form155')) ?>" target="_blank" rel="noopener">طباعة نموذج 155 ↗</a>
                </summary>
                <div class="table-wrap" style="margin-top:0.75rem;">
                    <table class="table">
                        <thead><tr><th style="width:45px;">م</th><th>المستند / النموذج</th><th>الحالة التلقائية</th><th>توجيه التدقيق</th></tr></thead>
                        <tbody>
                            <?php foreach ($pre155Audit as $p155): ?>
                                <?php $pBadge = empty($p155['applicable']) ? 'badge-neutral' : (!empty($p155['ready']) ? 'badge-approved' : 'badge-review'); ?>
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

        <!-- K-08: كشف النهايات والسماحات القابل للتعديل (حسب تعليمات المهندس — بلا رقم بند) -->
        <?php
        $lvAllowRate = (float)($cableAllowances['rates']['lv_feeder_m'] ?? ($order['lv_allowance_m'] ?? 5.0));
        ?>
        <details class="sub-card" style="margin-bottom:1rem; border-right:4px solid var(--sem-blue, #3B82F6);" <?= ($cableAllowances['total_allowance_m'] ?? 0) > 0 ? 'open' : '' ?>>
            <summary style="cursor:pointer; font-weight:700; display:flex; justify-content:space-between; align-items:center; gap:0.5rem;">
                <span><?= Helpers::icon('reel') ?> كشف النهايات والسماحات (K-08) — <span class="num"><?= Security::e(number_format((float)($cableAllowances['total_allowance_m'] ?? 0), 2)) ?> م</span></span>
                <span class="badge badge-neutral">حسب تعليمات المهندس — بلا رقم بند</span>
            </summary>
            <div style="margin-top:0.75rem;">
                <p class="form-hint" style="margin:0 0 0.65rem;">
                    <?= Security::e((string)($cableAllowances['billing_note'] ?? 'حسب تعليمات المهندس — بلا رقم بند (خارج البنود المفوترة)')) ?> ·
                    لحام SP = <strong class="num">2م</strong> · لحام MV = <strong class="num">3م</strong> · نهاية 500 = <strong class="num">3م</strong> · مغذي LV = <strong class="num"><?= Security::e($lvAllowRate) ?>م</strong> (حتى 6م للأمر).
                </p>
                <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(140px,1fr)); gap:0.55rem; margin-bottom:0.75rem;">
                    <div class="stat-mini" style="padding:0.55rem; border:1px solid var(--border); border-radius:var(--radius-sm);">
                        <div class="form-hint">نهايات LV (= وصلات×2)</div>
                        <strong class="num"><?= Security::e((int)($cableAllowances['lv_ends_count'] ?? 0)) ?> نهاية</strong>
                        <div class="form-hint num"><?= Security::e(number_format((float)($cableAllowances['lv_ends_m'] ?? 0), 2)) ?> م</div>
                    </div>
                    <div class="stat-mini" style="padding:0.55rem; border:1px solid var(--border); border-radius:var(--radius-sm);">
                        <div class="form-hint">نهايات 500 (×3م)</div>
                        <strong class="num"><?= Security::e((float)($cableAllowances['mv_500_ends'] ?? 0)) ?></strong>
                        <div class="form-hint num"><?= Security::e(number_format((float)($cableAllowances['mv_ends_m'] ?? 0), 2)) ?> م</div>
                    </div>
                    <div class="stat-mini" style="padding:0.55rem; border:1px solid var(--border); border-radius:var(--radius-sm);">
                        <div class="form-hint">نقاط لحام SP (×2م)</div>
                        <strong class="num"><?= Security::e((int)($cableAllowances['sp_count'] ?? 0)) ?></strong>
                        <div class="form-hint num"><?= Security::e(number_format((float)($cableAllowances['sp_m'] ?? 0), 2)) ?> م</div>
                    </div>
                    <div class="stat-mini" style="padding:0.55rem; border:1px solid var(--brand-line); background:var(--brand-soft); border-radius:var(--radius-sm);">
                        <div class="form-hint">إجمالي السماحات</div>
                        <strong class="num" style="color:var(--brand); font-size:1.05rem;"><?= Security::e(number_format((float)($cableAllowances['total_allowance_m'] ?? 0), 2)) ?> م</strong>
                    </div>
                </div>
                <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/allowances/rate')) ?>" style="display:flex; gap:0.5rem; align-items:center; flex-wrap:wrap; margin:0;">
                        <?= Security::csrfField() ?>
                        <label class="form-hint" for="lv-allow-rate">سماح مغذي LV لهذا الأمر (5م – 6م):</label>
                        <select id="lv-allow-rate" name="lv_allowance_m" class="select" style="width:auto; min-height:38px;">
                            <option value="5.00" <?= abs($lvAllowRate - 5.0) < 0.05 ? 'selected' : '' ?>>5.00 م (الافتراضي)</option>
                            <option value="5.50" <?= abs($lvAllowRate - 5.5) < 0.05 ? 'selected' : '' ?>>5.50 م</option>
                            <option value="6.00" <?= abs($lvAllowRate - 6.0) < 0.05 ? 'selected' : '' ?>>6.00 م (الحد الأعلى)</option>
                        </select>
                        <button type="submit" class="btn btn-secondary btn-sm">تحديث السماح</button>
                    </form>
                <?php endif; ?>
            </div>
        </details>

        <!-- مراجعة ما قبل الطباعة (6 بنود — §13) -->
        <?php if (!empty($prePrintChecks)): ?>
            <?php $ppPassed = count(array_filter($prePrintChecks, static fn(array $c): bool => !empty($c['ok']))); ?>
            <details class="sub-card" style="margin-bottom:1rem;">
                <summary style="cursor:pointer; font-weight:700; display:flex; justify-content:space-between; align-items:center;">
                    <span><?= Helpers::icon('audit') ?> مراجعة ما قبل الطباعة (6 بنود إلزامية — §13)</span>
                    <span class="badge <?= $ppPassed === 6 ? 'badge-approved' : 'badge-review' ?> num"><?= Security::e($ppPassed) ?> / 6</span>
                </summary>
                <div style="margin-top:0.65rem; display:flex; flex-direction:column; gap:0.4rem;">
                    <?php foreach ($prePrintChecks as $pp): ?>
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:0.6rem; padding:0.45rem 0.6rem; border-radius:8px; border:1px solid var(--border); background:var(--surface-muted);">
                            <div>
                                <strong><?= Security::e($pp['num']) ?>. <?= Security::e($pp['title']) ?></strong>
                                <div class="form-hint"><?= Security::e($pp['detail']) ?></div>
                            </div>
                            <span class="badge <?= !empty($pp['ok']) ? 'badge-approved' : 'badge-error' ?>"><?= !empty($pp['ok']) ? '✓ سليم' : 'يحتاج مراجعة' ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </details>
        <?php endif; ?>
    </div>

    <!-- Sticky Side Card: Live «متبقٍّ N عناصر» Readiness Counter + Exports -->
    <aside class="readiness-aside">
        <h3 class="card-title" style="margin-bottom:0.85rem;">جاهزية المقايسة</h3>

        <div class="donut-wrap">
            <svg class="donut-svg" viewBox="0 0 76 76" aria-hidden="true">
                <circle class="donut-bg" cx="38" cy="38" r="30"></circle>
                <circle class="donut-fg <?= Security::e($scoreClass) ?>" cx="38" cy="38" r="30"
                        stroke-dasharray="<?= Security::e($donutDash) ?> <?= Security::e(round($donutCircumference, 1)) ?>"></circle>
                <text x="38" y="42" text-anchor="middle" fill="currentColor" font-size="16" font-weight="700"><?= Security::e($readinessScore) ?>%</text>
            </svg>
            <div>
                <strong style="display:block; font-size:1rem; color:<?= $remainingItemsCount === 0 ? 'var(--brand)' : 'var(--danger-text,#b91c1c)' ?>;">
                    <?= $remainingItemsCount === 0 ? '✓ جاهز للاعتماد الفوري' : ('متبقٍّ ' . Security::e($remainingItemsCount) . ' عناصر') ?>
                </strong>
                <span class="form-hint"><?= Security::e($statusMeta['label']) ?> · v<?= Security::e($versionNo) ?></span>
            </div>
        </div>

        <div class="check-list">
            <div class="check-row"><span>(أ) أخطاء حرجة</span><strong style="color:<?= count($blockingWarnings) > 0 ? 'var(--danger-text)' : 'var(--brand)' ?>;"><?= count($blockingWarnings) ?></strong></div>
            <div class="check-row"><span>(ب) أسئلة بلا إجابة</span><strong class="num"><?= count($unansweredQs) ?> / <?= count($siteQuestionsCatalog) ?></strong></div>
            <div class="check-row"><span>(ج) اقتراحات B/C</span><strong class="num"><?= count($smartSuggestions) ?></strong></div>
            <div class="check-row"><span>(د) بنود بلا تأكيد (D-09)</span><strong class="num"><?= count($unverifiedBoqItems) ?></strong></div>
            <div class="check-row"><span>المواد (SAP)</span><strong><?= count($materials) + count($sapMatched) ?></strong></div>
        </div>

        <div style="display:flex; flex-direction:column; gap:0.5rem;">
            <a class="btn btn-primary btn-block" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/xlsx')) ?>">حساب كميات 2026 (12 ورقة)</a>
            <a class="btn btn-secondary btn-block" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/full-pack')) ?>" target="_blank" rel="noopener">حزمة التسليم الكاملة (7 نماذج)</a>
            <a class="btn btn-secondary btn-block" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/print')) ?>" target="_blank" rel="noopener">بيان الأعمال PDF / طباعة</a>
        </div>
    </aside>
</div>
