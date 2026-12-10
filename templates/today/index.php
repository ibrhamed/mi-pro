<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\Helpers;
use MiPro\RulesEngine;
use MiPro\Security;

/** @var list<array<string, mixed>> $toneGroups DashboardRepository::getDecisionGroupsByTone — counted orders without a blocking error */
/** @var array<int, array<string, mixed>> $recentAuto */
/** @var array<string, mixed> $pipeline */

/** @var array{total:int, red:int, amber:int, blue:int, teal:int} $decision */

// B6: one definition (DashboardRepository::needDecisionWhereSql) for the headline, the KPIs and the sidebar badge —
// counted over ALL orders needing a decision; the cards below are only the top ones by priority.
$decision = $decision ?? ['total' => 0, 'red' => 0, 'amber' => 0, 'blue' => 0, 'teal' => 0];
$toneGroups = $toneGroups ?? [];
$needDecisionCount = (int)$decision['total'];
$blockerCount = (int)$decision['red'];
$readyCount   = (int)$decision['teal'];
$totalOrders  = (int)($pipeline['total_orders'] ?? 0);
$onTrackPct   = (int)($pipeline['on_track_pct'] ?? 0);
?>
<style>
/* /today (owner §6.2, 2026-12-10): one title line, one stage row (filter links), blockers grouped by type */
.today-title { display: flex; flex-wrap: wrap; align-items: baseline; gap: 0.35rem 0.9rem; margin: 0 0 0.9rem; }
.today-title h1 { margin: 0; font-size: 1.35rem; font-weight: 800; color: var(--text); }
.today-title h1 a { color: var(--brand); text-decoration: none; }
.today-title .tt-part { font-size: 0.95rem; font-weight: 700; color: var(--text-muted); }
.today-title .tt-part a { color: inherit; }
.today-title .tt-part strong { color: var(--text); }
.today-title .tt-red strong { color: var(--danger-text); }
.today-title .tt-ok strong { color: var(--approved-text); }
.today-title .tt-sub { flex-basis: 100%; font-size: 0.84rem; color: var(--text-soft); }
.today-search-bar { display: flex; gap: 0.6rem; flex-wrap: wrap; align-items: center; margin-bottom: 0.9rem; }
.today-search-bar .input { flex: 1; min-width: 220px; min-height: 42px; font-size: 0.95rem; }
.blk-group { background: var(--surface); border: 1px solid var(--border); border-right: 5px solid var(--border-strong); border-radius: 12px; margin-bottom: 0.55rem; }
.blk-group.tone-red { border-right-color: var(--danger-text); }
.blk-group.tone-amber { border-right-color: var(--review-text); }
.blk-group.tone-blue { border-right-color: var(--ready-text); }
.blk-group.tone-teal { border-right-color: var(--approved-text); }
.blk-group > summary { list-style: none; cursor: pointer; display: flex; flex-wrap: wrap; align-items: baseline; gap: 0.3rem 0.8rem; padding: 0.7rem 0.95rem; }
.blk-group > summary::-webkit-details-marker { display: none; }
.blk-group > summary::before { content: '◂'; color: var(--text-soft); }
.blk-group[open] > summary::before { content: '▾'; }
.blk-code { font-family: var(--font-mono); font-weight: 800; font-size: 0.82rem; padding: 0.1rem 0.5rem; border-radius: 999px; background: var(--surface-muted); border: 1px solid var(--border); color: var(--text-muted); }
.tone-red .blk-code { background: var(--danger-bg); color: var(--danger-text); border-color: var(--danger-border); }
.tone-amber .blk-code { background: var(--review-bg); color: var(--review-text); border-color: var(--review-border); }
.tone-blue .blk-code { background: var(--ready-bg); color: var(--ready-text); border-color: var(--ready-border); }
.tone-teal .blk-code { background: var(--approved-bg); color: var(--approved-text); border-color: var(--approved-border); }
.blk-title { font-weight: 800; color: var(--text); }
.blk-meta { font-size: 0.85rem; color: var(--text-soft); }
.blk-meta strong { color: var(--text); }
.blk-body { padding: 0 0.95rem 0.8rem; }
.blk-more > summary { cursor: pointer; font-weight: 700; color: var(--brand-ink); margin-top: 0.4rem; }
.blk-more-list { display: flex; flex-wrap: wrap; gap: 0.3rem 0.7rem; margin: 0.4rem 0 0; font-size: 0.86rem; }
.blk-section { margin-top: 1rem; }
.blk-section > summary { cursor: pointer; margin-bottom: 0.55rem; }
dialog.drop-modal { border: 1px solid var(--border); border-radius: 16px; padding: 1.25rem; width: min(520px, 94vw); background: var(--surface); color: var(--text); box-shadow: var(--shadow); }
dialog.drop-modal::backdrop { background: rgba(15, 23, 42, 0.45); }
</style>
<?php
// §6 «one name, one number per count» (coordinator 2026-12-10):
//  - $needDecisionCount (DashboardRepository::needDecisionWhereSql = every non-approved BOQ order) appears ONCE, in the title.
//  - «فيها مانع حرج» = $decision['red'] (orders with at least one rule warning of severity error) — tooltip says so.
//  - «بلا موانع» = $decision['teal'] (no error, no unconfirmed D-09 line, BOQ present: computed live) — a different thing from the
//    stage «حالتها: جاهزة للاعتماد» (work_orders.status = 'ready', set by the workflow), hence two names.
//  - the hero's «إجمالي الأوامر» / «الانتظام» tiles are gone: the first repeated the title, the second is 100% minus the stage
//    «مانع أو متأخر +60 يوم» (WorkOrderRepository pipeline: on_track = total − alerts) — the stage row already shows it.
$pipelineStages = is_array($pipeline['stages'] ?? null) ? $pipeline['stages'] : [];
$stageNames = ['ready' => 'حالتها: جاهزة للاعتماد', 'alerts' => 'مانع أو متأخر +60 يوم'];
// grouped by finding code over ALL orders of the title (DashboardRepository::getDecisionGroupsByCode, read-only): error groups =
// the «فيها مانع حرج» orders (same severity filter, so the distinct orders reconcile); warning groups shown apart.
$decisionGroups = $decisionGroups ?? ['error' => [], 'warning' => []];
$blkRowCap = 10; // the expand table shows the 10 largest-money orders (5 for advisories); the rest are compact links under «+N كمان»
$fmtM = static fn(float $v): string => $v >= 1000000 ? number_format($v / 1000000, 2) . ' م' : number_format($v, 0);
?>

<div class="today-title">
    <h1><a href="<?= Security::e(Helpers::url('/orders?stage=decide')) ?>" class="num"><?= Security::e($needDecisionCount) ?></a> أمر محتاج قرارك</h1>
    <span class="tt-part tt-red" title="أوامر عليها خطأ قاعدة واحد على الأقل بدرجة «خطأ» (مانع اعتماد) — من تنبيهات القواعد">· <a href="<?= Security::e(Helpers::url('/orders?stage=decide_red')) ?>"><strong class="num"><?= Security::e($blockerCount) ?></strong> فيها مانع حرج</a></span>
    <span class="tt-part tt-ok" title="أوامر من غير أي خطأ قاعدة ولا بند مستخرج آلياً غير مؤكد، وعليها مقايسة — محسوبة لحظياً (غير «حالتها: جاهزة للاعتماد» اللي بتحطها خطوات الاعتماد)">· <a href="<?= Security::e(Helpers::url('/orders?stage=decide_ready')) ?>"><strong class="num"><?= Security::e($readyCount) ?></strong> بلا موانع</a></span>
    <span class="tt-sub"><?= Security::e(Helpers::contractorName()) ?> · النظام يجهّز ويقترح ويشرح كل رقم — وأنت تؤكد وتعتمد.</span>
</div>

<nav class="stage-row" aria-label="مراحل الأوامر (فلاتر)">
    <?php foreach ($pipelineStages as $sk => $st): ?>
        <?php if ($sk === 'all') { continue; } // its count = the title; the «كل الأوامر» link is below ?>
        <?php $cnt = (int)($st['count'] ?? 0); ?>
        <a class="<?= $cnt === 0 ? 'is-zero' : '' ?>" href="<?= Security::e(Helpers::url((string)($st['url'] ?? '/orders?status=' . urlencode((string)$sk)))) ?>"
           <?php if (!empty($st['value'])): ?>title="القيمة: <?= Security::e(number_format((float)$st['value'], 2)) ?> ر.س"<?php endif; ?>>
            <span><?= Security::e($stageNames[$sk] ?? (string)($st['label'] ?? $sk)) ?></span>
            <span class="num"><?= Security::e($cnt) ?></span>
        </a>
    <?php endforeach; ?>
    <a href="<?= Security::e(Helpers::url('/orders')) ?>">كل الأوامر ←</a>
</nav>

<div class="today-search-bar">
    <input type="search" id="today-filter-input" class="input" placeholder="ابحث برقم أمر العمل أو الموقع أو نوع المانع... (Ctrl+K)" autocomplete="off">
    <?php if (Auth::can('orders.edit')): ?>
        <button type="button" class="btn btn-primary" style="min-height:42px;" onclick="document.getElementById('today-drop-modal').showModal()">
            <?= Helpers::icon('intake') ?> <span>+ ارفع ملفات أمر عمل</span>
        </button>
    <?php endif; ?>
</div>

<?php
$renderGroups = static function (array $groups, string $tone, int $blkRowCap) use ($fmtM): void {
    foreach ($groups as $g):
        $top = $g['orders'][0];
        // batch 28b: the employee reads the plain title (Helpers::RULE_PLAIN / plain()); the code for the owner only
        $gTitle = Helpers::ruleTitle((string)$g['code'], (string)$g['title']);
        $head = mb_strtolower((Helpers::canSeeTech() ? $g['code'] . ' ' : '') . $gTitle);
        ?>
        <details class="blk-group tone-<?= Security::e($tone) ?>" data-head="<?= Security::e($head) ?>">
            <summary>
                <span class="blk-title"><?= Security::e($gTitle) ?></span>
                <span class="blk-meta">· <strong class="num"><?= Security::e(count($g['orders'])) ?></strong> أمر
                    <?php if ($top['contractor_total'] > 0): ?>· أكبر أثر مالي: <span class="num"><?= Security::e($top['wo_number']) ?></span> (<span class="num"><?= Security::e($fmtM($top['contractor_total'])) ?></span>)<?php endif; ?></span>
            </summary>
            <div class="blk-body">
                <?= Helpers::techDetails(['القاعدة' => $g['code'] !== '' ? (string)$g['code'] : 'بدون كود', 'العنوان الأصلي' => (string)$g['title']]) ?>
                <table class="blk-table">
                    <thead><tr><th>الأمر</th><th>القيمة (ر.س)</th><th>الجاهزية</th><th>التفصيل في الأمر ده</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($g['orders'], 0, $blkRowCap) as $o): ?>
                        <tr data-search="<?= Security::e(strtolower($o['wo_number'] . ' ' . $o['wo_type'] . ' ' . $o['location'])) ?>">
                            <td><span class="num"><?= Security::e($o['wo_number']) ?></span> <span class="form-hint">نوع <span class="num"><?= Security::e($o['wo_type']) ?></span><?= $o['location'] !== '' ? ' · ' . Security::e($o['location']) : '' ?></span></td>
                            <td class="num"><?= Security::e(number_format($o['contractor_total'], 2)) ?></td>
                            <td class="num"><?= Security::e($o['readiness_score']) ?>%</td>
                            <td class="form-hint"><?= Security::e(Helpers::ruleMessage((string)$g['code'], (string)$o['message'], (string)$g['title']) ?: '—') ?></td>
                            <td><a href="<?= Security::e(Helpers::url('/orders/' . $o['id'] . '?tab=' . ($o['target_tab'] ?? 'review'))) ?>"><?= Security::e(($o['cta'] ?? '') !== '' ? $o['cta'] . ' ←' : 'افتح ←') ?></a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if (count($g['orders']) > $blkRowCap): ?>
                    <details class="blk-more">
                        <summary>+<span class="num"><?= Security::e(count($g['orders']) - $blkRowCap) ?></span> كمان</summary>
                        <p class="blk-more-list">
                            <?php foreach (array_slice($g['orders'], $blkRowCap) as $o): ?>
                                <a class="num" data-search="<?= Security::e(strtolower($o['wo_number'] . ' ' . $o['location'])) ?>" href="<?= Security::e(Helpers::url('/orders/' . $o['id'] . '?tab=' . ($o['target_tab'] ?? 'review'))) ?>" title="<?= Security::e(number_format($o['contractor_total'], 2)) ?> ر.س · <?= Security::e($o['readiness_score']) ?>%"><?= Security::e($o['wo_number']) ?></a>
                            <?php endforeach; ?>
                        </p>
                    </details>
                <?php endif; ?>
            </div>
        </details>
    <?php endforeach;
};
?>
<?php if ($needDecisionCount === 0): ?>
    <div class="card" style="text-align:center; padding:2.5rem 1.25rem;">
        <h3 style="margin:0 0 0.4rem; color:var(--brand);">✓ كل الأوامر النشطة مكتملة ومعتمدة!</h3>
        <p class="form-hint" style="margin:0;">ارفع ملفات أمر عمل جديد (كروكي، صرفية SAP، ميزانية مواد) من الزرار فوق والنظام يبدأ على طول.</p>
    </div>
<?php else: ?>
    <div id="today-cards-grid">
        <h2 class="card-title" style="margin:0 0 0.55rem;">الموانع — حسب النوع <span class="form-hint">(الأمر بيظهر تحت كل مانع عليه؛ أكبر قيمة الأول)</span></h2>
        <?php $renderGroups($decisionGroups['error'], 'red', $blkRowCap); ?>
        <?php if (($decisionGroups['awaiting'] ?? []) !== []): // batch 29 b-1 / M6: no document on the order = its own queue ?>
            <h2 class="card-title" id="today-awaiting-docs" style="margin:1rem 0 0.55rem;"><?= Security::e(RulesEngine::AWAITING_DOCS_LABEL) ?> <span class="form-hint">(مفيش مستندات على الأمر — ارفعها؛ برّه عدّ الموانع)</span></h2>
            <?php $renderGroups($decisionGroups['awaiting'], 'blue', $blkRowCap); ?>
        <?php endif; ?>
        <?php if ($toneGroups !== []): ?>
            <!-- review M4: the orders of the title without a blocking error — each under the reason that waits on you -->
            <h2 class="card-title" id="today-no-blocker" style="margin:1rem 0 0.55rem;">مش مانع حرج، بس مستني خطوة منك <span class="form-hint">(كل أمر بيفتح على المكان اللي بيتحل فيه)</span></h2>
            <?php foreach ($toneGroups as $tg) { $renderGroups([$tg], (string)$tg['tone'], $blkRowCap); } ?>
        <?php endif; ?>
        <?php if ($decisionGroups['warning'] !== []): ?>
            <details class="blk-section" id="today-advisories">
                <summary class="card-title">تنبيهات (مش مانعة) — <span class="num"><?= Security::e(count($decisionGroups['warning'])) ?></span> كود</summary>
                <?php $renderGroups($decisionGroups['warning'], 'amber', 5); ?>
            </details>
        <?php endif; ?>
    </div>
<?php endif; ?>

<!-- اتعمل تلقائي (Collapsible Recent Automated Activity) -->
<details class="card" style="margin-bottom:1.5rem;">
    <summary style="cursor:pointer; font-weight:700; display:flex; justify-content:space-between; align-items:center;">
        <span><?= Helpers::icon('audit') ?> اتعمل تلقائي وسجل آخر التحديثات (<span class="num"><?= Security::e(count($recentAuto)) ?></span>)</span>
        <span class="form-hint">اضغط للعرض / الإخفاء</span>
    </summary>
    <div style="margin-top:0.8rem; display:flex; flex-direction:column; gap:0.45rem;">
        <?php if ($recentAuto === []): ?>
            <p class="form-hint" style="margin:0;">لا توجد أحداث مسجلة بعد.</p>
        <?php else: ?>
            <?php foreach ($recentAuto as $ev): ?>
                <div style="display:flex; justify-content:space-between; align-items:center; gap:0.6rem; padding:0.45rem 0.65rem; border-radius:8px; background:var(--surface-muted); border:1px solid var(--border); font-size:0.86rem; flex-wrap:wrap;">
                    <div>
                        <?php if (!empty($ev['wo_number'])): ?>
                            <a href="<?= Security::e(Helpers::url('/orders/' . (int)$ev['work_order_id'])) ?>" class="code num"><?= Security::e((string)$ev['wo_number']) ?></a>
                        <?php endif; ?>
                        <span style="margin-right:0.35rem;"><?= Security::e(Helpers::plain((string)($ev['note'] ?: $ev['event_type']))) ?></span>
                    </div>
                    <span class="form-hint num"><?= Security::e(Helpers::formatDateTime((string)$ev['created_at'])) ?></span>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</details>

<?php if (Auth::can('orders.edit')): ?>
    <dialog id="today-drop-modal" class="drop-modal" aria-label="ارفع ملفات أمر العمل">
            <div style="display:flex; justify-content:flex-end; margin-bottom:0.25rem;">
                <button type="button" class="btn btn-secondary btn-sm" onclick="document.getElementById('today-drop-modal').close()">إغلاق</button>
            </div>
            <?php require __DIR__ . '/../partials/intake_dropzone.php'; ?>
    </dialog>
<?php endif; ?>

<script>
(function () {
    var inp = document.getElementById('today-filter-input');
    if (inp) {
        inp.addEventListener('input', function () {
            var q = inp.value.trim().toLowerCase();
            document.querySelectorAll('#today-cards-grid .blk-group').forEach(function (g) {
                var headHit = q === '' || (g.getAttribute('data-head') || '').indexOf(q) !== -1;
                var any = false, inMore = false;
                g.querySelectorAll('tbody tr, .blk-more-list a').forEach(function (el) {
                    var ok = headHit || (el.getAttribute('data-search') || '').indexOf(q) !== -1;
                    el.style.display = ok ? '' : 'none';
                    if (ok) { any = true; if (el.tagName === 'A') inMore = true; }
                });
                g.style.display = (headHit || any) ? '' : 'none';
                if (q !== '' && (headHit || any)) {
                    g.open = true;
                    var sec = g.closest('details.blk-section'); if (sec) sec.open = true;
                    var more = g.querySelector('.blk-more'); if (more && inMore && !headHit) more.open = true;
                }
            });
        });
        document.addEventListener('keydown', function (e) {
            if ((e.ctrlKey || e.metaKey) && !e.shiftKey && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                inp.focus();
                inp.select();
            }
        });
    }
})();
</script>
