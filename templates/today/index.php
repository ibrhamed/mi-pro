<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\Helpers;
use MiPro\Security;

/** @var array<int, array<string, mixed>> $cards */
/** @var array<int, array<string, mixed>> $recentAuto */
/** @var array<string, mixed> $pipeline */

/** @var array{total:int, red:int, amber:int, blue:int, teal:int} $decision */

// B6: one definition (DashboardRepository::needDecisionWhereSql) for the headline, the KPIs and the sidebar badge —
// counted over ALL orders needing a decision; the cards below are only the top ones by priority.
$decision = $decision ?? ['total' => count($cards), 'red' => 0, 'amber' => 0, 'blue' => 0, 'teal' => 0];
$needDecisionCount = (int)$decision['total'];
$blockerCount = (int)$decision['red'];
$readyCount   = (int)$decision['teal'];
$totalOrders  = (int)($pipeline['total_orders'] ?? 0);
$onTrackPct   = (int)($pipeline['on_track_pct'] ?? 0);
?>
<style>
.today-hero {
    background: linear-gradient(135deg, #0B1F3A 0%, #122C50 65%, #0D3B46 100%);
    color: #F8FAFC;
    border-radius: 18px;
    padding: 1.35rem 1.5rem;
    margin-bottom: 1.25rem;
    box-shadow: 0 12px 30px rgba(11, 31, 58, 0.18);
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 1rem;
}
.today-hero h1 { margin: 0; font-size: 1.45rem; font-weight: 800; color: #fff; }
.today-hero p { margin: 0.25rem 0 0; font-size: 0.9rem; color: #CBD5E1; }
.today-kpis { display: flex; gap: 0.65rem; flex-wrap: wrap; align-items: center; }
.today-kpi {
    background: rgba(255,255,255,0.08);
    border: 1px solid rgba(255,255,255,0.14);
    border-radius: 12px;
    padding: 0.55rem 0.9rem;
    min-width: 108px;
}
.today-kpi span { display: block; font-size: 0.74rem; color: #94A3B8; }
.today-kpi strong { font-size: 1.2rem; font-weight: 800; color: #fff; }
.today-search-bar {
    display: flex;
    gap: 0.6rem;
    flex-wrap: wrap;
    align-items: center;
    margin-bottom: 1.15rem;
}
.today-search-bar .input { flex: 1; min-width: 220px; min-height: 44px; font-size: 0.95rem; }
.today-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
    gap: 0.95rem;
    margin-bottom: 1.4rem;
}
.decision-card {
    background: var(--surface);
    border: 1px solid var(--border);
    border-right: 5px solid var(--border-strong);
    border-radius: 14px;
    padding: 1rem 1.05rem;
    box-shadow: var(--shadow-sm);
    display: flex;
    flex-direction: column;
    gap: 0.65rem;
    transition: transform 0.15s ease, box-shadow 0.15s ease;
}
.decision-card:hover { transform: translateY(-2px); box-shadow: var(--shadow); }
.decision-card.tone-red   { border-right-color: var(--sem-red); }
.decision-card.tone-amber { border-right-color: var(--sem-amber); }
.decision-card.tone-blue  { border-right-color: var(--sem-blue); }
.decision-card.tone-teal  { border-right-color: var(--sem-teal); }

.dc-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 0.5rem; }
.dc-pill {
    display: inline-flex; align-items: center; gap: 0.3rem;
    font-size: 0.75rem; font-weight: 700; padding: 0.2rem 0.58rem; border-radius: 999px;
}
.tone-red   .dc-pill { background: var(--danger-bg); color: var(--danger-text); border: 1px solid var(--danger-border); }
.tone-amber .dc-pill { background: var(--review-bg); color: var(--review-text); border: 1px solid var(--review-border); }
.tone-blue  .dc-pill { background: var(--ready-bg);  color: var(--ready-text);  border: 1px solid var(--ready-border); }
.tone-teal  .dc-pill { background: var(--approved-bg); color: var(--approved-text); border: 1px solid var(--approved-border); }

.dc-why {
    background: var(--surface-muted);
    border: 1px dashed var(--border-strong);
    border-radius: 10px;
    padding: 0.6rem 0.75rem;
    font-size: 0.84rem;
    color: var(--text-muted);
    display: none;
}
.dc-why.is-open { display: block; }
.dc-actions { display: flex; gap: 0.5rem; align-items: center; margin-top: auto; padding-top: 0.2rem; }
.dc-actions .btn { min-height: 40px; }

.fab-drop {
    position: fixed;
    bottom: 1.4rem;
    left: 1.4rem;
    z-index: 60;
    background: var(--navy);
    color: #fff;
    border: 2px solid var(--sem-teal);
    border-radius: 999px;
    padding: 0.75rem 1.25rem;
    font-weight: 800;
    font-size: 0.94rem;
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    cursor: pointer;
    box-shadow: 0 10px 26px rgba(11, 31, 58, 0.32);
    font-family: inherit;
}
.fab-drop:hover { background: var(--navy-soft); }
.drop-modal-backdrop {
    position: fixed; inset: 0; background: rgba(11, 31, 58, 0.62); z-index: 90;
    display: none; align-items: center; justify-content: center; padding: 1rem;
}
.drop-modal-backdrop.is-open { display: flex; }
.drop-modal {
    background: var(--surface); color: var(--text); border-radius: 18px;
    max-width: 520px; width: 100%; padding: 1.35rem; box-shadow: 0 20px 50px rgba(0,0,0,0.3);
}
.drop-zone-box {
    border: 2px dashed var(--sem-teal);
    background: var(--brand-soft);
    border-radius: 14px;
    padding: 1.5rem 1rem;
    text-align: center;
    margin: 0.85rem 0;
}
</style>

<section class="today-hero" aria-label="ملخص اليوم">
    <div style="display:flex; align-items:center; gap:0.9rem;">
        <img src="<?= Security::e(Helpers::asset('svg/logo-mark.svg')) ?>" alt="MI PRO" width="46" height="46" style="flex-shrink:0;">
        <div>
            <h1><a href="<?= Security::e(Helpers::url('/orders?stage=decide')) ?>" class="num" style="color:#14B8A6; text-decoration:none;"><?= Security::e($needDecisionCount) ?></a> أوامر تحتاج قرارك اليوم</h1>
            <p><?= Security::e(Helpers::contractorName()) ?> · النظام يجهّز ويقترح ويشرح كل رقم — وأنت تؤكد وتعتمد.</p>
        </div>
    </div>
    <div class="today-kpis">
        <a class="today-kpi" href="<?= Security::e(Helpers::url('/orders?stage=decide_red')) ?>" style="text-decoration:none; color:inherit;">
            <span>موانع حرجة</span>
            <strong class="num" style="color:#F87171;"><?= Security::e($blockerCount) ?></strong>
        </a>
        <a class="today-kpi" href="<?= Security::e(Helpers::url('/orders?stage=decide_ready')) ?>" style="text-decoration:none; color:inherit;">
            <span>جاهز للاعتماد</span>
            <strong class="num" style="color:#2DD4BF;"><?= Security::e($readyCount) ?></strong>
        </a>
        <div class="today-kpi">
            <span>إجمالي الأوامر</span>
            <strong class="num"><?= Security::e($totalOrders) ?></strong>
        </div>
        <div class="today-kpi">
            <span>الانتظام</span>
            <strong class="num" style="color:#F5A623;"><?= Security::e($onTrackPct) ?>%</strong>
        </div>
    </div>
</section>

<?php
// RN-057 (05:20 addition): Lifecycle pipeline strip above «عملي» (displays engine stages if provided, or real pipeline totals — ZERO invented numbers)
$pipelineStages = is_array($pipeline['stages'] ?? null) ? $pipeline['stages'] : [];
?>
<section class="card" style="padding:0.7rem 0.9rem; margin-bottom:1rem; overflow-x:auto;" aria-label="شريط دورة حياة الأوامر">
    <div style="display:flex; gap:0.5rem; align-items:stretch; min-width:max-content;">
        <?php if ($pipelineStages !== []): ?>
            <?php foreach ($pipelineStages as $st): ?>
                <a href="<?= Security::e(Helpers::url('/orders?status=' . urlencode((string)($st['key'] ?? '')))) ?>"
                   style="text-decoration:none; color:inherit; background:var(--surface-muted); border:1px solid var(--border); border-radius:11px; padding:0.45rem 0.75rem; min-width:118px;">
                    <div style="font-size:0.74rem; color:var(--text-soft); font-weight:700;"><?= Security::e((string)($st['label'] ?? '—')) ?></div>
                    <div class="num" style="font-size:1.05rem; font-weight:800; color:var(--navy);"><?= Security::e((string)($st['count'] ?? '—')) ?></div>
                    <?php if (isset($st['overdue']) || isset($st['value_m'])): ?>
                        <div class="num" style="font-size:0.7rem; color:var(--text-muted);">
                            <?php if (isset($st['overdue'])): ?><span style="color:var(--sem-red);">متأخر <?= Security::e((string)$st['overdue']) ?></span><?php endif; ?>
                            <?php if (isset($st['value_m'])): ?> · <?= Security::e((string)$st['value_m']) ?>م<?php endif; ?>
                        </div>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        <?php else: ?>
            <a href="<?= Security::e(Helpers::url('/orders')) ?>" style="text-decoration:none; color:inherit; background:var(--surface-muted); border:1px solid var(--border); border-radius:11px; padding:0.45rem 0.8rem;">
                <div style="font-size:0.74rem; color:var(--text-soft); font-weight:700;">إجمالي الأوامر</div>
                <div class="num" style="font-size:1.05rem; font-weight:800; color:var(--navy);"><?= Security::e($totalOrders) ?></div>
            </a>
            <a href="<?= Security::e(Helpers::url('/orders?stage=decide_red')) ?>" style="text-decoration:none; color:inherit; background:var(--danger-bg); border:1px solid var(--danger-border); border-radius:11px; padding:0.45rem 0.8rem;">
                <div style="font-size:0.74rem; color:var(--danger-text); font-weight:700;">موانع حرجة</div>
                <div class="num" style="font-size:1.05rem; font-weight:800; color:var(--danger-text);"><?= Security::e($blockerCount) ?></div>
            </a>
            <a href="<?= Security::e(Helpers::url('/orders?stage=decide')) ?>" style="text-decoration:none; color:inherit; background:var(--review-bg); border:1px solid var(--review-border); border-radius:11px; padding:0.45rem 0.8rem;">
                <div style="font-size:0.74rem; color:var(--review-text); font-weight:700;">محتاج قرارك</div>
                <div class="num" style="font-size:1.05rem; font-weight:800; color:var(--review-text);"><?= Security::e($needDecisionCount) ?></div>
            </a>
            <a href="<?= Security::e(Helpers::url('/orders?stage=decide_ready')) ?>" style="text-decoration:none; color:inherit; background:var(--approved-bg); border:1px solid var(--approved-border); border-radius:11px; padding:0.45rem 0.8rem;">
                <div style="font-size:0.74rem; color:var(--approved-text); font-weight:700;">جاهز للاعتماد</div>
                <div class="num" style="font-size:1.05rem; font-weight:800; color:var(--approved-text);"><?= Security::e($readyCount) ?></div>
            </a>
            <div style="background:var(--surface-muted); border:1px dashed var(--border-strong); border-radius:11px; padding:0.45rem 0.8rem; display:flex; align-items:center;">
                <span class="form-hint" style="margin:0;">تفصيل المراحل الـ 12 (العدد · المتأخر · القيمة بالملايين) يظهر تلقائياً فور توفر بيانات مراحل أولاب.</span>
            </div>
        <?php endif; ?>
    </div>
</section>

<div class="today-search-bar">
    <input type="search" id="today-filter-input" class="input" placeholder="ابحث فوراً برقم أمر العمل أو الموقع أو القاعدة... (Ctrl+K)" autocomplete="off">
    <button type="button" class="btn btn-primary" style="min-height:44px;" onclick="document.getElementById('today-drop-modal').classList.add('is-open')">
        <?= Helpers::icon('intake') ?> <span>+ ارفع ملفات أمر عمل</span>
    </button>
    <a class="btn btn-secondary" style="min-height:44px;" href="<?= Security::e(Helpers::url('/orders')) ?>">كل الأوامر (<?= Security::e($totalOrders) ?>)</a>
</div>

<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.65rem; flex-wrap:wrap; gap:0.5rem;">
    <h2 class="card-title" style="margin:0;">محتاج قرارك — مرتّب بالأولوية والأثر المالي<?php if (count($cards) < $needDecisionCount): ?> <span class="form-hint">(أعلى <span class="num"><?= Security::e(count($cards)) ?></span> من <span class="num"><?= Security::e($needDecisionCount) ?></span>)</span><?php endif; ?></h2>
    <div style="display:flex; gap:0.4rem; flex-wrap:wrap; font-size:0.78rem;">
        <span class="badge badge-error">أحمر: مانع</span>
        <span class="badge badge-review">عنبر: تأكيد / اقتراح</span>
        <span class="badge badge-ready">أزرق: مراجعة / ملفات</span>
        <span class="badge badge-approved">أخضر: جاهز للاعتماد</span>
    </div>
</div>

<?php if ($cards === []): ?>
    <div class="card" style="text-align:center; padding:2.5rem 1.25rem;">
        <h3 style="margin:0 0 0.4rem; color:var(--brand);">✓ كل الأوامر النشطة مكتملة ومعتمدة!</h3>
        <p class="form-hint" style="margin:0 0 1rem;">ارفع ملفات أمر عمل جديد (كروكي، صرفية SAP، ميزانية مواد) والنظام يبدأ على طول.</p>
        <button type="button" class="btn btn-primary" onclick="document.getElementById('today-drop-modal').classList.add('is-open')">+ ارفع ملفات أمر عمل</button>
    </div>
<?php else: ?>
    <div class="today-grid" id="today-cards-grid">
        <?php foreach ($cards as $idx => $c): ?>
            <?php
            $cid = (int)$c['id'];
            $tone = (string)$c['tone'];
            $searchBlob = strtolower((string)$c['wo_number'] . ' ' . (string)$c['wo_type'] . ' ' . (string)($c['location'] ?? '') . ' ' . (string)($c['top_rule'] ?? '') . ' ' . (string)$c['headline']);
            ?>
            <article class="decision-card tone-<?= Security::e($tone) ?>" data-search="<?= Security::e($searchBlob) ?>">
                <div class="dc-head">
                    <div>
                        <a href="<?= Security::e(Helpers::url('/orders/' . $cid . '?tab=' . $c['target_tab'])) ?>" style="font-size:1.08rem; font-weight:800; color:var(--text);">
                            أمر <span class="num"><?= Security::e((string)$c['wo_number']) ?></span>
                        </a>
                        <div class="form-hint">
                            نوع <span class="num"><?= Security::e((string)$c['wo_type']) ?></span>
                            · <?= Security::e((string)($c['location'] ?: 'الموقع غير محدد')) ?>
                        </div>
                    </div>
                    <span class="dc-pill"><?= Security::e((string)$c['tone_label']) ?></span>
                </div>

                <div style="font-weight:700; font-size:0.94rem; color:var(--text);">
                    <?= Security::e((string)$c['headline']) ?>
                </div>

                <div style="display:flex; justify-content:space-between; align-items:center; font-size:0.84rem; color:var(--text-soft);">
                    <span>القيمة: <strong class="num" style="color:var(--text);"><?= Security::e(number_format((float)$c['contractor_total'], 2)) ?> ر.س</strong></span>
                    <span>الجاهزية: <strong class="num"><?= Security::e((int)$c['readiness_score']) ?>%</strong></span>
                </div>

                <div id="why-box-<?= $idx ?>" class="dc-why">
                    <strong style="display:block; margin-bottom:0.2rem; color:var(--text);">
                        الدليل والقاعدة<?= !empty($c['top_rule']) ? ' (' . Security::e((string)$c['top_rule']) . ')' : '' ?>:
                    </strong>
                    <?= Security::e((string)$c['why_text']) ?>
                </div>

                <div class="dc-actions">
                    <a class="btn btn-primary btn-sm" style="flex:1; justify-content:center;" href="<?= Security::e(Helpers::url('/orders/' . $cid . '?tab=' . $c['target_tab'])) ?>">
                        <?= Security::e((string)$c['cta_label']) ?> ←
                    </a>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="document.getElementById('why-box-<?= $idx ?>').classList.toggle('is-open')">
                        ليه؟
                    </button>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<!-- اتعمل تلقائي (Collapsible Recent Automated Activity) -->
<details class="card" style="margin-bottom:3.5rem;">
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
                        <span style="margin-right:0.35rem;"><?= Security::e((string)($ev['note'] ?: $ev['event_type'])) ?></span>
                    </div>
                    <span class="form-hint num"><?= Security::e(Helpers::formatDateTime((string)$ev['created_at'])) ?></span>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</details>

<!-- Floating Quick Intake CTA -->
<?php if (Auth::can('orders.edit')): ?>
    <button type="button" class="fab-drop" onclick="document.getElementById('today-drop-modal').classList.add('is-open')">
        <?= Helpers::icon('intake') ?> <span>+ ارفع ملفات أمر عمل</span>
    </button>

    <div id="today-drop-modal" class="drop-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="drop-modal-title">
        <div class="drop-modal">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.5rem;">
                <h2 id="drop-modal-title" style="margin:0; font-size:1.15rem;">ارفع ملفات أمر العمل هنا</h2>
                <button type="button" class="btn btn-secondary btn-sm" onclick="document.getElementById('today-drop-modal').classList.remove('is-open')">إغلاق</button>
            </div>
            <p class="form-hint" style="margin:0;">
                ارفع ملفات أمر العمل دفعة واحدة (الأزبلت PDF · صرفية SAP · ميزانية المواد · تصاريح بلدي · شهادة المختبر) — يلتقط النظام رقم الأمر ويجهّز المسودة تلقائياً.
            </p>
            <form method="post" action="<?= Security::e(Helpers::url('/orders/intake')) ?>" enctype="multipart/form-data">
                <?= Security::csrfField() ?>
                <div class="drop-zone-box">
                    <input type="file" name="intake_files[]" multiple required accept=".pdf,.xlsx,.xls,.csv,.png,.jpg,.jpeg,.webp" style="max-width:100%;">
                    <div class="form-hint" style="margin-top:0.5rem;">يدعم PDF / Excel / CSV / صور المستودع</div>
                </div>
                <?php if (!empty($intakeNeedsNumber)): // 1.11: only when the last intake could not read the number ?>
                <div class="form-group" style="margin-bottom:0.85rem;">
                    <label class="form-label" for="modal-wo-no">رقم أمر العمل (لم يُلتقط من الملفات السابقة)</label>
                    <input id="modal-wo-no" type="text" inputmode="numeric" name="manual_wo_number" class="input num" placeholder="مثال: 252065378" dir="ltr">
                </div>
                <?php endif; ?>
                <button type="submit" class="btn btn-primary btn-block" style="min-height:44px;">ابدأ الاستخراج وتجهيز المسودة ⚡</button>
            </form>
        </div>
    </div>
<?php endif; ?>

<script>
(function () {
    var inp = document.getElementById('today-filter-input');
    if (inp) {
        inp.addEventListener('input', function () {
            var q = inp.value.trim().toLowerCase();
            var items = document.querySelectorAll('#today-cards-grid .decision-card');
            items.forEach(function (el) {
                var hay = el.getAttribute('data-search') || '';
                el.style.display = (q === '' || hay.indexOf(q) !== -1) ? '' : 'none';
            });
        });
        document.addEventListener('keydown', function (e) {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                inp.focus();
                inp.select();
            }
            if (e.key === 'Escape') {
                var m = document.getElementById('today-drop-modal');
                if (m) m.classList.remove('is-open');
            }
        });
    }
})();
</script>
