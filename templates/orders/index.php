<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/** @var array{all:int,review:int,ready:int,approved:int} $counts */
/** @var array<int, array<string, mixed>> $orders */
/** @var int $total */
/** @var int $page */
/** @var int $pages */
/** @var string $search */
/** @var string $status */
/** @var string $priceYear */
/** @var array<string, string> $woTypes */
/** @var array<int, array<string, mixed>> $contracts */

$total     = $total ?? count($orders);
$page      = $page ?? 1;
$pages     = $pages ?? 1;
$priceYear    = $priceYear ?? '';
$stage        = $stage ?? '';
$onlyStarred  = !empty($onlyStarred);
$starredCount = (int)($starredCount ?? 0);
$pipeline     = $pipeline ?? null;
$woTypes   = $woTypes ?? Helpers::commonWoTypes();
$contracts = $contracts ?? [];

$fmtCompactSar = static function (float $val): string {
    if ($val >= 1_000_000.0) {
        return number_format($val / 1_000_000.0, 1) . ' م';
    }
    if ($val >= 1_000.0) {
        return number_format($val / 1_000.0, 0) . ' ألف';
    }
    return number_format($val, 0);
};

$buildPageUrl = static function (int $p) use ($search, $status, $priceYear, $stage): string {
    $params = ['page' => $p];
    if ($search !== '') {
        $params['q'] = $search;
    }
    if ($status !== '') {
        $params['status'] = $status;
    }
    if ($priceYear !== '') {
        $params['price_year'] = $priceYear;
    }
    if ($stage !== '') {
        $params['stage'] = $stage;
    }
    return Helpers::url('/orders') . '?' . http_build_query($params);
};

$buildFilterUrl = static function (string $targetStatus) use ($search, $priceYear): string {
    $params = [];
    if ($search !== '') {
        $params['q'] = $search;
    }
    if ($targetStatus !== '') {
        $params['status'] = $targetStatus;
    }
    if ($priceYear !== '') {
        $params['price_year'] = $priceYear;
    }
    $qs = $params !== [] ? '?' . http_build_query($params) : '';
    return Helpers::url('/orders') . $qs;
};
?>

<?php
// /orders = «سجل الأوامر» (owner §6.2, 2026-12-10): ?intake=1 is the same page with the upload drawer open; each count once.
$intakeOpen = (string)($_GET['intake'] ?? '') === '1' || !empty($intakeNeedsNumber);
?>
<details class="card intake-drawer" id="intake"<?= $intakeOpen ? ' open' : '' ?>>
    <summary class="intake-summary"><?= Helpers::icon('intake') ?> <span>+ ارفع ملفات أمر عمل</span> <span class="form-hint">(فولدر الأمر أو ملفاته)</span>
        <button type="button" id="open-quick-create" class="btn btn-secondary btn-sm" style="margin-inline-start:auto;" onclick="event.preventDefault();">+ أمر عمل يدوي</button></summary>
    <?php require __DIR__ . '/../partials/intake_dropzone.php'; ?>
</details>

<?php if (is_array($pipeline)): ?>
    <?php
    $pTotalOrd = (int)$pipeline['total_orders'];
    $pAlerts   = (int)$pipeline['alert_orders'];
    $pOnTrack  = (int)$pipeline['on_track_pct'];
    $pTotalVal = (float)$pipeline['total_value'];
    $pCertVal  = (float)$pipeline['certified_value'];
    $pCertPct  = (int)$pipeline['certified_pct'];
    $pStages   = (array)$pipeline['stages'];
    $pBriefs   = (array)$pipeline['brief_priorities'];
    ?>
    <section id="exec-pipeline" class="exec-pipeline" aria-label="مراحل الأوامر (فلاتر)">
        <nav class="stage-row" aria-label="المراحل">
            <?php foreach ($pStages as $sKey => $sData): ?>
                <?php
                $isActiveStage = ($stage === $sKey) || ($sKey === 'ready' && $status === 'ready') || ($sKey === 'approved' && $status === 'approved') || ($sKey === 'all' && $stage === '' && $status === '');
                $cnt = (int)$sData['count'];
                $sLabel = ['ready' => 'حالتها: جاهزة للاعتماد', 'alerts' => 'مانع أو متأخر +60 يوم'][$sKey] ?? (string)$sData['label'];
                ?>
                <a class="<?= $isActiveStage ? 'is-active' : '' ?><?= $cnt === 0 ? ' is-zero' : '' ?>" href="<?= Security::e(Helpers::url((string)$sData['url'])) ?>"
                   title="القيمة: <?= Security::e($fmtCompactSar((float)$sData['value'])) ?>">
                    <span><?= Security::e($sLabel) ?></span> <span class="num"><?= Security::e($cnt) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="ep-meta">
            <span>قيمة الأعمال المسجلة <strong class="num"><?= Security::e(number_format($pTotalVal / 1_000_000.0, 2)) ?> م ر.س</strong><?php if ($pCertVal > 0): ?> · منها معتمد <strong class="num"><?= Security::e(number_format($pCertVal / 1_000_000.0, 2)) ?> م (<?= Security::e($pCertPct) ?>%)</strong><?php endif; ?></span>
            <details class="ep-brief" id="ep-brief-drawer">
                <summary>✨ موجز MI PRO الذكي — أعلى <span class="num"><?= Security::e(count($pBriefs)) ?></span> أولويات بالأثر المالي</summary>
                <?php if ($pBriefs === []): ?>
                    <p class="form-hint">ممتاز! لا توجد أوامر مسعّرة متعثرة بأخطاء حرجة حالياً.</p>
                <?php else: ?>
                    <table class="blk-table">
                        <tbody>
                        <?php foreach ($pBriefs as $bf): ?>
                            <tr>
                                <td><strong class="num"><?= Security::e($bf['wo_number']) ?></strong> <span class="form-hint">نوع <?= Security::e($bf['wo_type']) ?> · <?= Security::e($bf['location']) ?></span></td>
                                <td><?= Security::e(Helpers::plain($bf['reason'])) ?></td>
                                <td class="num"><?= Security::e(number_format((float)$bf['total'], 2)) ?> ر.س</td>
                                <td><a href="<?= Security::e(Helpers::url('/orders/' . (int)$bf['id'] . '?tab=review')) ?>">افتح ←</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </details>
        </div>
    </section>

    <script>
    (function () {
        document.addEventListener('keydown', function (e) {
            if ((e.ctrlKey || e.metaKey) && !e.shiftKey && e.key.toLowerCase() === 'k') {
                var q = document.querySelector('.filter-bar input[name="q"]');
                if (q) { e.preventDefault(); q.focus(); q.select(); }
            }
        });
    })();
    </script>
<?php endif; ?>


<section class="card">
    <div class="card-body">
        <form class="filter-bar" method="get" action="<?= Security::e(Helpers::url('/orders')) ?>">
            <div class="filter-search">
                <input
                    class="input"
                    type="search"
                    name="q"
                    value="<?= Security::e($search) ?>"
                    placeholder="ابحث برقم الأمر أو النوع أو الموقع أو رقم العقد... (Ctrl+K)"
                    aria-label="بحث في أوامر العمل"
                >
            </div>

            <div class="filter-status">
                <select class="select" name="status" aria-label="تصفية حسب الحالة">
                    <option value="">كل الحالات</option>
                    <option value="review" <?= $status === 'review' ? 'selected' : '' ?>>تحتاج مراجعة (<?= Security::e((int)($counts['review'] ?? 0)) ?>)</option>
                    <option value="ready" <?= $status === 'ready' ? 'selected' : '' ?>>جاهزة للاعتماد (<?= Security::e((int)($counts['ready'] ?? 0)) ?>)</option>
                    <option value="approved" <?= $status === 'approved' ? 'selected' : '' ?>>معتمدة (<?= Security::e((int)($counts['approved'] ?? 0)) ?>)</option>
                </select>
            </div>

            <div class="filter-status">
                <select class="select" name="price_year" aria-label="تصفية حسب سنة العقد">
                    <option value="">كل العقود (2026 / 2021)</option>
                    <option value="2026" <?= $priceYear === '2026' ? 'selected' : '' ?>>عقد 2026 (4400023690)</option>
                    <option value="2021" <?= $priceYear === '2021' ? 'selected' : '' ?>>عقود 2021 / العدادات</option>
                </select>
            </div>

            <button type="submit" class="btn btn-primary">بحث وتصفية</button>

            <?php if ($search !== '' || $status !== '' || $priceYear !== ''): ?>
                <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/orders')) ?>">إعادة ضبط</a>
            <?php endif; ?>
        </form>
    </div>
</section>

<section class="card">
    <div class="card-header" style="flex-wrap:wrap; gap:0.5rem;">
        <div style="display:flex; align-items:center; gap:0.65rem; flex-wrap:wrap;">
            <h2 class="card-title">سجل أوامر العمل (<?= Security::e($total) ?> — صفحة <?= Security::e($page) ?> من <?= Security::e($pages) ?>)</h2>
            <?php if ((int)($counts['olap_header'] ?? 0) > 0 && $stage === '' && $status === ''): ?>
                <span class="form-hint">منها <?= Security::e(number_format((int)$counts['olap_header'])) ?> رأس من أولاب بلا مقايسة بعد</span>
            <?php endif; ?>
            <?php if (isset(\MiPro\WorkOrderRepository::DECISION_STAGES[$stage])): ?>
                <span class="badge badge-review">من «عملي اليوم»: <?= Security::e(\MiPro\WorkOrderRepository::DECISION_STAGES[$stage]['label']) ?></span>
                <a class="action-link" href="<?= Security::e(Helpers::url('/orders')) ?>">إلغاء الفلتر</a>
            <?php endif; ?>
            <a class="btn btn-sm <?= $onlyStarred ? 'btn-primary' : 'btn-secondary' ?>" href="<?= Security::e(Helpers::url($onlyStarred ? '/orders' : '/orders?starred=1')) ?>">
                ★ المفضلة (<span id="starred-total-badge" class="num"><?= Security::e($starredCount) ?></span>)
            </a>
        </div>
        <div style="display:flex; align-items:center; gap:0.4rem; flex-wrap:wrap;">
            <button type="button" id="view-table-btn" class="btn btn-secondary btn-sm">≡ جدول</button>
            <button type="button" id="view-cards-btn" class="btn btn-secondary btn-sm">⊞ بطاقات</button>
            <button type="button" id="density-toggle-btn" class="btn btn-secondary btn-sm">↕ عرض: مضغوط</button>
            <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/export.csv') . (!empty($_SERVER['QUERY_STRING']) ? ('?' . $_SERVER['QUERY_STRING']) : '')) ?>">تصدير CSV</a>
            <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/dashboard/export.xlsx')) ?>">تصدير Excel</a>
        </div>
    </div>

    <style>
        .orders-compact .table td, .orders-compact .table th { padding: 0.4rem 0.55rem; font-size: 0.84rem; }
        .orders-cards-grid { display: none; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 0.85rem; padding: 1rem; }
        .orders-view-cards .table-wrap { display: none; }
        .orders-view-cards .orders-cards-grid { display: grid; }
        .wo-card { border: 1px solid var(--border); border-radius: 12px; padding: 0.9rem 1rem; background: var(--surface); display: flex; flex-direction: column; gap: 0.45rem; }
        .wo-card:hover { border-color: var(--brand); }
        .star-btn { background: none; border: 0; cursor: pointer; font-size: 1.05rem; padding: 0 0.25rem; color: #cbd5e1; line-height: 1; }
        .star-btn.is-starred { color: #eab308; }
        .star-mark { color: #b45309; font-size: 0.95rem; line-height: 1; }
    </style>

    <?php if ($orders === []): ?>
        <div class="empty-state">
            <?php if ($search !== '' || $status !== '' || $priceYear !== ''): ?>
                <h3>لا توجد أوامر عمل مطابقة</h3>
                <p>جرّب تعديل كلمات البحث أو إزالة فلاتر الحالة/العقد لعرض جميع أوامر العمل المسجلة.</p>
                <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/orders')) ?>">عرض كل الأوامر</a>
            <?php else: ?>
                <h3>لا توجد أوامر عمل بعد</h3>
                <p>ارفع ملفات أمر العمل من المربع اللي فوق، أو ضيف أمر عمل يدوي عشان تبدأ.</p>
                <a class="btn btn-primary" href="<?= Security::e(Helpers::url('/orders/create')) ?>">+ أمر عمل يدوي</a>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>أمر العمل</th>
                        <th>النوع</th>
                        <th>مستندات</th>
                        <th>بنود</th>
                        <th>إجمالي المقاول (ر.س)</th>
                        <th>الجاهزية</th>
                        <th>الحالة</th>
                        <th>آخر تعديل</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($orders as $order): ?>
                        <?php
                        $meta = Helpers::statusMeta((string)$order['status']);
                        $sc = (int)($order['readiness_score'] ?? 0);
                        ?>
                        <tr>
                            <td>
                                <div style="display:flex; align-items:flex-start; gap:0.25rem;">
                                    <?php if (!empty($order['is_starred'])): ?><span class="star-mark" title="في المفضلة (التثبيت من صفحة الأمر)">★</span><?php endif; ?>
                                    <div>
                                        <a class="wo-link num" href="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'])) ?>">
                                            <?= Security::e((string)$order['wo_number']) ?>
                                        </a>
                                        <?php if (!empty($order['location']) || !empty($order['contract_no'])): ?>
                                            <span class="wo-sub">
                                                <?= Security::e((string)($order['location'] ?: '—')) ?>
                                                <?php if (!empty($order['contract_no'])): ?>
                                                    · <span class="num"><?= Security::e((string)$order['contract_no']) ?></span>
                                                <?php endif; ?>
                                            </span>
                                        <?php endif; ?>
                                        <span class="wo-sub">الاستشاري: <?= Security::e(\MiPro\WorkOrderRepository::consultantName($order) ?: '—') ?></span>
                                    </div>
                                </div>
                            </td>
                            <td><span class="code"><?= Security::e((string)$order['wo_type']) ?></span></td>
                            <td class="num"><?= Security::e((int)($order['docs_count'] ?? 0)) ?></td>
                            <td class="num"><?= Security::e((int)($order['items_count'] ?? 0)) ?></td>
                            <td class="num"><strong><?= Security::e(number_format((float)($order['contractor_total'] ?? 0), 2)) ?></strong></td>
                            <td class="num">
                                <span class="score-pill <?= $sc >= 85 ? 'score-high' : ($sc >= 55 ? 'score-mid' : 'score-low') ?>">
                                    <?= Security::e($sc) ?>%
                                </span>
                            </td>
                            <td>
                                <span class="badge <?= Security::e($meta['class']) ?>">
                                    <?= Security::e($meta['label']) ?>
                                </span>
                                <?php if (!empty($order['last_approved_version'])): ?>
                                    <span class="badge badge-approved" style="font-size:0.72rem;margin-right:0.25rem;" title="آخر إصدار معتمد محفوظ في السجل">
                                        آخر إصدار معتمد v<?= (int)$order['last_approved_version'] ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="num"><?= Security::e(Helpers::formatDateTime((string)$order['updated_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="orders-cards-grid" id="orders-cards-grid" hidden>
            <?php foreach ($orders as $order): ?>
                <?php $meta = Helpers::statusMeta((string)$order['status']); ?>
                <article class="wo-card">
                    <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem;">
                        <div style="display:flex; align-items:center; gap:0.3rem;">
                            <?php if (!empty($order['is_starred'])): ?><span class="star-mark" title="في المفضلة (التثبيت من صفحة الأمر)">★</span><?php endif; ?>
                            <a class="wo-link num" href="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'])) ?>"><?= Security::e((string)$order['wo_number']) ?></a>
                        </div>
                        <span class="badge <?= Security::e($meta['class']) ?>"><?= Security::e($meta['label']) ?></span>
                    </div>
                    <div class="form-hint"><?= Security::e((string)($order['location'] ?: '—')) ?> · نوع <strong class="num"><?= Security::e((string)$order['wo_type']) ?></strong></div>
                    <div class="form-hint">الاستشاري: <?= Security::e(\MiPro\WorkOrderRepository::consultantName($order) ?: '—') ?></div>
                    <div style="display:flex; justify-content:space-between; align-items:center; padding-top:0.35rem; border-top:1px solid var(--border);">
                        <strong class="num" style="color:var(--brand);"><?= Security::e(number_format((float)$order['contractor_total'], 2)) ?> ر.س</strong>
                        <span class="form-hint num"><?= Security::e((int)($order['items_count'] ?? 0)) ?> بند · <?= Security::e((int)($order['readiness_score'] ?? 0)) ?>%</span>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <script>
        (function () {
            var cardSec = document.getElementById('orders-cards-grid') ? document.getElementById('orders-cards-grid').closest('section.card') : null;
            var btnTable = document.getElementById('view-table-btn');
            var btnCards = document.getElementById('view-cards-btn');
            var btnDens  = document.getElementById('density-toggle-btn');
            var csrfToken = <?= json_encode(Security::csrfToken()) ?>;
            var starUrlBase = <?= json_encode(Helpers::url('/orders/')) ?>;
            if (cardSec) {
                var grid = document.getElementById('orders-cards-grid');
                var setView = function (cards) { cardSec.classList.toggle('orders-view-cards', cards); if (grid) grid.hidden = !cards; };
                if (localStorage.getItem('mipro_orders_view') === 'cards') setView(true);
                if (localStorage.getItem('mipro_orders_compact') === '1') cardSec.classList.add('orders-compact');
                if (btnTable) btnTable.addEventListener('click', function () { setView(false); localStorage.setItem('mipro_orders_view', 'table'); });
                if (btnCards) btnCards.addEventListener('click', function () { setView(true); localStorage.setItem('mipro_orders_view', 'cards'); });
                if (btnDens) btnDens.addEventListener('click', function () {
                    var on = cardSec.classList.toggle('orders-compact');
                    localStorage.setItem('mipro_orders_compact', on ? '1' : '0');
                });
            }
            document.querySelectorAll('[data-star-wo]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var woId = btn.getAttribute('data-star-wo');
                    var fd = new FormData();
                    fd.append('_csrf_token', csrfToken);
                    fetch(starUrlBase + woId + '/star', { method: 'POST', body: fd, credentials: 'same-origin' })
                        .then(function (r) { return r.json(); })
                        .then(function (j) {
                            if (!j || !j.ok) return;
                            document.querySelectorAll('[data-star-wo="' + woId + '"]').forEach(function (b) {
                                b.classList.toggle('is-starred', j.is_starred === 1);
                            });
                            var badge = document.getElementById('starred-total-badge');
                            if (badge && typeof j.starred_count === 'number') badge.textContent = String(j.starred_count);
                        }).catch(function () {});
                });
            });
        })();
        </script>
        <?php if ($pages > 1): ?>
            <div class="card-body" style="display:flex; gap:0.5rem; justify-content:center; align-items:center; flex-wrap:wrap; border-top:1px solid var(--border);">
                <?php if ($page > 1): ?>
                    <a class="btn btn-secondary btn-sm" href="<?= Security::e($buildPageUrl($page - 1)) ?>">السابق</a>
                <?php endif; ?>
                <span class="form-hint">صفحة <?= Security::e($page) ?> من <?= Security::e($pages) ?></span>
                <?php if ($page < $pages): ?>
                    <a class="btn btn-secondary btn-sm" href="<?= Security::e($buildPageUrl($page + 1)) ?>">التالي</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>

<dialog id="quick-create-modal" style="border:1px solid var(--border); border-radius:12px; padding:0; max-width:540px; width:92%; background:var(--surface); color:var(--text); box-shadow:0 18px 50px rgba(0,0,0,0.22);">
    <form method="post" action="<?= Security::e(Helpers::url('/orders/create')) ?>" style="padding:1.35rem;">
        <?= Security::csrfField() ?>
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem; border-bottom:1px solid var(--border); padding-bottom:0.75rem;">
            <div>
                <h2 style="margin:0; font-size:1.1rem; color:var(--brand);">إنشاء أمر عمل جديد</h2>
                <span class="form-hint">رقم الأمر فقط — النوع والعقد وقائمة الأسعار من أولاب تلقائياً (لو الرقم مش في أولاب يُطلب النوع)</span>
            </div>
            <button type="button" id="close-quick-create" class="btn btn-secondary btn-sm">✕</button>
        </div>
        <div class="form-grid" style="margin-bottom:1rem;">
            <div class="form-group">
                <label class="form-label" for="qc_wo_number">رقم أمر العمل <span class="required">*</span></label>
                <input class="input" id="qc_wo_number" name="wo_number" type="text" inputmode="numeric" pattern="[0-9]+" dir="ltr" placeholder="مثال: 252065378" required>
            </div>
            <div class="form-group full">
                <label class="form-label" for="qc_location">الموقع / الحي</label>
                <input class="input" id="qc_location" name="location" type="text" placeholder="مثال: جدة — حي النزلة">
            </div>
        </div>
        <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem;">
            <a class="form-hint" href="<?= Security::e(Helpers::url('/orders/create')) ?>">فتح النموذج الكامل ↗</a>
            <div style="display:flex; gap:0.5rem;">
                <button type="button" id="cancel-quick-create" class="btn btn-secondary">إلغاء</button>
                <button type="submit" class="btn btn-primary">حفظ وإنشاء الأمر</button>
            </div>
        </div>
    </form>
</dialog>

<script>
(function () {
    var modal = document.getElementById('quick-create-modal');
    var openBtn = document.getElementById('open-quick-create');
    var closeBtn = document.getElementById('close-quick-create');
    var cancelBtn = document.getElementById('cancel-quick-create');
    if (modal && openBtn) {
        openBtn.addEventListener('click', function () {
            if (typeof modal.showModal === 'function') {
                modal.showModal();
                var inp = document.getElementById('qc_wo_number');
                if (inp) inp.focus();
            } else {
                window.location.href = <?= json_encode(Helpers::url('/orders/create'), JSON_UNESCAPED_SLASHES) ?>;
            }
        });
        if (closeBtn) closeBtn.addEventListener('click', function () { modal.close(); });
        if (cancelBtn) cancelBtn.addEventListener('click', function () { modal.close(); });
        modal.addEventListener('click', function (e) { if (e.target === modal) modal.close(); });
    }

})();
</script>
