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

<div class="page-header">
    <div>
        <h1 class="page-title">أوامر العمل</h1>
        <p class="page-desc">ارفع مرفقات أمر العمل ← النظام يحسب المقايسة بقواعد العقد الموحد ← راجِع التنبيهات واعتمد</p>
    </div>
    <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
        <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/dashboard/export.xlsx')) ?>">تصدير Excel</a>
        <button type="button" id="open-quick-create" class="btn btn-primary">+ أمر عمل يدوي</button>
    </div>
</div>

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
    <style>
        .exec-pipeline { background: linear-gradient(135deg, #0b261f 0%, #0e352b 55%, #0a1f1a 100%); color: #eef7f3; border-radius: 14px; padding: 1.15rem 1.35rem; margin-bottom: 1rem; border: 1px solid rgba(52, 211, 153, 0.22); box-shadow: 0 8px 24px rgba(8, 30, 24, 0.16); }
        .exec-pipeline.is-compact .ep-top-meta { display: none; }
        .exec-pipeline.is-compact { padding: 0.75rem 1.15rem; }
        .ep-top-meta { display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap; margin-bottom: 1rem; padding-bottom: 0.75rem; border-bottom: 1px solid rgba(255,255,255,0.09); }
        .ep-headline { display: flex; align-items: baseline; gap: 0.5rem; flex-wrap: wrap; }
        .ep-alert-num { font-size: 1.55rem; font-weight: 800; color: #fb7185; }
        .ep-sub { font-size: 0.82rem; color: #a7c4ba; }
        .ep-val-box { display: flex; align-items: center; gap: 1rem; flex-wrap: wrap; }
        .ep-val-main { font-size: 1.35rem; font-weight: 800; color: #ffffff; }
        .ep-pill { display: inline-flex; align-items: center; gap: 0.35rem; font-size: 0.76rem; padding: 0.22rem 0.65rem; border-radius: 999px; background: rgba(52,211,153,0.16); color: #6ee7b7; border: 1px solid rgba(52,211,153,0.3); font-weight: 700; }
        .ep-track { display: flex; align-items: flex-start; justify-content: space-between; gap: 0.5rem; overflow-x: auto; padding: 0.35rem 0.15rem; position: relative; }
        .ep-node { flex: 1 0 88px; text-align: center; text-decoration: none; color: inherit; display: flex; flex-direction: column; align-items: center; gap: 0.35rem; padding: 0.35rem 0.2rem; border-radius: 10px; transition: background 0.15s ease, transform 0.15s ease; }
        .ep-node:hover { background: rgba(255,255,255,0.07); transform: translateY(-2px); }
        .ep-node.is-active { background: rgba(52,211,153,0.16); outline: 1px solid rgba(52,211,153,0.45); }
        .ep-ring { width: 46px; height: 46px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 0.95rem; background: rgba(6, 22, 18, 0.85); border: 3px solid var(--ring-c, #34d399); box-shadow: 0 0 12px rgba(0,0,0,0.28); color: #fff; }
        .ep-label { font-size: 0.76rem; font-weight: 700; color: #e2f1eb; line-height: 1.25; }
        .ep-metric { font-size: 0.7rem; color: #9ab9ae; }
        .ep-footer { display: flex; justify-content: space-between; align-items: center; gap: 0.6rem; flex-wrap: wrap; margin-top: 0.65rem; }
        .ep-toggle { background: rgba(255,255,255,0.08); color: #e2f1eb; border: 1px solid rgba(255,255,255,0.18); border-radius: 999px; padding: 0.25rem 0.8rem; font-size: 0.78rem; font-weight: 700; cursor: pointer; }
        .ep-toggle:hover { background: rgba(255,255,255,0.15); }
        .ep-brief-btn { background: #14533e; color: #fff; border: 1px solid #34d399; border-radius: 999px; padding: 0.28rem 0.9rem; font-size: 0.8rem; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 0.4rem; }
        .ep-brief-drawer { margin-top: 0.8rem; background: rgba(6, 22, 18, 0.78); border: 1px solid rgba(52,211,153,0.28); border-radius: 10px; padding: 0.8rem 1rem; display: none; }
        .ep-brief-drawer.is-open { display: block; }
        .ep-brief-row { display: flex; justify-content: space-between; align-items: center; gap: 0.75rem; padding: 0.45rem 0; border-bottom: 1px solid rgba(255,255,255,0.08); flex-wrap: wrap; font-size: 0.83rem; }
        .ep-brief-row:last-child { border-bottom: 0; }
    </style>

    <section id="exec-pipeline" class="exec-pipeline" aria-label="لوحة المسار التنفيذية">
        <div class="ep-top-meta">
            <div>
                <div class="ep-headline">
                    <span class="ep-alert-num num"><?= Security::e($pAlerts) ?></span>
                    <strong>أمر يحتاج متابعة / حرج من <span class="num"><?= Security::e($pTotalOrd) ?></span></strong>
                    <span class="ep-pill">● بيانات حية — MI PRO</span>
                </div>
                <div class="ep-sub">
                    المراجعة والتأكيد (D-09..D-16B) هي البوابة الحاسمة قبل الاعتماد — افتح <strong>«✨ موجز MI PRO»</strong> لأعلى 5 أولويات مالية فورية.
                </div>
            </div>
            <div class="ep-val-box">
                <div style="text-align:left;">
                    <div class="ep-sub">إجمالي قيمة الأعمال المسجلة</div>
                    <div class="ep-val-main num"><?= Security::e(number_format($pTotalVal / 1_000_000.0, 2)) ?> مليون ر.س</div>
                    <div class="ep-sub">منها معتمد: <strong class="num" style="color:#6ee7b7;"><?= Security::e(number_format($pCertVal / 1_000_000.0, 2)) ?> م (<?= Security::e($pCertPct) ?>%)</strong></div>
                </div>
                <div class="ep-ring" style="--ring-c:#22c55e; width:54px; height:54px; font-size:0.86rem; flex-direction:column; line-height:1.1;">
                    <span class="num"><?= Security::e($pOnTrack) ?>%</span>
                    <span style="font-size:0.56rem; color:#86efac;">منتظم</span>
                </div>
            </div>
        </div>

        <div class="ep-track">
            <?php foreach ($pStages as $sKey => $sData): ?>
                <?php
                $isActiveStage = ($stage === $sKey) || ($sKey === 'ready' && $status === 'ready') || ($sKey === 'approved' && $status === 'approved') || ($sKey === 'all' && $stage === '' && $status === '');
                ?>
                <a class="ep-node <?= $isActiveStage ? 'is-active' : '' ?>" href="<?= Security::e(Helpers::url((string)$sData['url'])) ?>">
                    <span class="ep-ring num" style="--ring-c:<?= Security::e((string)$sData['color']) ?>;"><?= Security::e((int)$sData['count']) ?></span>
                    <span class="ep-label"><?= Security::e((string)$sData['label']) ?></span>
                    <span class="ep-metric num"><?= Security::e($fmtCompactSar((float)$sData['value'])) ?></span>
                </a>
            <?php endforeach; ?>
        </div>

        <div class="ep-footer">
            <div style="display:flex; gap:0.45rem; flex-wrap:wrap; align-items:center;">
                <button type="button" id="toggle-brief-drawer" class="ep-brief-btn">
                    ✨ موجز MI PRO الذكي
                    <span class="num" style="background:#ef4444; color:#fff; border-radius:999px; padding:0.05rem 0.45rem; font-size:0.72rem;"><?= Security::e(count($pBriefs)) ?></span>
                </button>
                <a class="ep-toggle" style="text-decoration:none;" href="<?= Security::e(Helpers::url('/orders?stage=alerts')) ?>">المتأخر والحرج (<?= Security::e($pAlerts) ?>)</a>
                <a class="ep-toggle" style="text-decoration:none;" href="<?= Security::e(Helpers::url('/orders?stage=review_boq')) ?>">المطلوب مراجعته (<?= Security::e((int)($pStages['review_boq']['count'] ?? 0)) ?>)</a>
            </div>
            <button type="button" id="toggle-pipeline-mode" class="ep-toggle">▲ اطوِ اللوحة</button>
        </div>

        <div id="ep-brief-drawer" class="ep-brief-drawer">
            <div style="font-weight:700; color:#6ee7b7; margin-bottom:0.45rem; font-size:0.86rem;">أعلى 5 أولويات فورية مرتّبة حسب الأثر المالي والتنبيهات الحرجة:</div>
            <?php if ($pBriefs === []): ?>
                <div class="ep-sub">ممتاز! لا توجد أوامر مسعّرة متعثرة بأخطاء حرجة حالياً.</div>
            <?php else: ?>
                <?php foreach ($pBriefs as $bf): ?>
                    <div class="ep-brief-row">
                        <div>
                            <strong class="num" style="color:#fff;"><?= Security::e($bf['wo_number']) ?></strong>
                            <span style="color:#9ab9ae;">(نوع <?= Security::e($bf['wo_type']) ?> · <?= Security::e($bf['location']) ?>)</span>
                            — <span style="color:#fda4af;"><?= Security::e($bf['reason']) ?></span>
                        </div>
                        <div style="display:flex; align-items:center; gap:0.6rem;">
                            <strong class="num" style="color:#fde68a;"><?= Security::e(number_format((float)$bf['total'], 2)) ?> ر.س</strong>
                            <a class="ep-brief-btn" style="padding:0.18rem 0.65rem; font-size:0.74rem; text-decoration:none;" href="<?= Security::e(Helpers::url('/orders/' . (int)$bf['id'] . '?tab=review')) ?>">معالجة فورية ←</a>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>

    <script>
    (function () {
        var panel = document.getElementById('exec-pipeline');
        var btnMode = document.getElementById('toggle-pipeline-mode');
        var btnBrief = document.getElementById('toggle-brief-drawer');
        var drawer = document.getElementById('ep-brief-drawer');
        if (panel && btnMode) {
            if (localStorage.getItem('mipro_pipeline_compact') === '1') {
                panel.classList.add('is-compact');
                btnMode.textContent = '▼ اللوحة الكاملة';
            }
            btnMode.addEventListener('click', function () {
                var c = panel.classList.toggle('is-compact');
                localStorage.setItem('mipro_pipeline_compact', c ? '1' : '0');
                btnMode.textContent = c ? '▼ اللوحة الكاملة' : '▲ اطوِ اللوحة';
            });
        }
        if (btnBrief && drawer) {
            btnBrief.addEventListener('click', function () {
                drawer.classList.toggle('is-open');
            });
        }
        document.addEventListener('keydown', function (e) {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                var q = document.querySelector('input[name="q"]');
                if (q) { e.preventDefault(); q.focus(); q.select(); }
            }
        });
    })();
    </script>
<?php endif; ?>

<!-- Unified Folder / Multi-File Intake Dropzone -->
<form id="intake-form" class="dropzone" method="post" action="<?= Security::e(Helpers::url('/orders/intake')) ?>" enctype="multipart/form-data">
    <?= Security::csrfField() ?>
    <h2>ارمِ ملفات المعاملة هنا</h2>
    <p>اسحب فولدر أمر العمل أو اختر الملفات؛ يتعرّف MI PRO تلقائياً على رقم الأمر ونوعه ويقرأ الكروكي وصرفية SAP ونموذج حساب الكميات ويجهّز المقايسة.</p>

    <div style="display:flex; justify-content:center; gap:0.6rem; flex-wrap:wrap;">
        <label class="btn btn-primary" style="cursor:pointer;">
            اختر ملفات
            <input id="intake-files" type="file" name="intake_files[]" multiple accept=".pdf,.png,.jpg,.jpeg,.webp,.xlsx,.csv" style="display:none;">
        </label>
        <label class="btn btn-secondary" style="cursor:pointer;">
            اختر فولدر
            <input id="intake-folder" type="file" name="intake_files[]" webkitdirectory directory multiple style="display:none;">
        </label>
        <button id="intake-submit" type="submit" class="btn btn-secondary" style="display:none;">بدء المعالجة</button>
    </div>

    <div id="intake-status" class="form-hint" style="margin-top:0.65rem;"></div>

    <div class="format-pills">
        <span class="format-pill">PDF كروكي / أزبلت</span>
        <span class="format-pill">صور ممسوحة</span>
        <span class="format-pill">Excel صرفية SAP</span>
        <span class="format-pill">Excel حساب كميات</span>
    </div>
</form>

<section class="stats-grid" aria-label="إحصائيات أوامر العمل">
    <a href="<?= Security::e($buildFilterUrl('')) ?>" class="stat-card <?= $status === '' ? 'is-active' : '' ?>">
        <span class="stat-label">كل الأوامر</span>
        <span class="stat-value num"><?= Security::e($counts['all']) ?></span>
        <?php if ((int)($counts['olap_header'] ?? 0) > 0): ?>
            <span class="form-hint">منها <?= Security::e(number_format((int)$counts['olap_header'])) ?> رأس من أولاب (OLAP) بلا مقايسة بعد</span>
        <?php endif; ?>
    </a>

    <a href="<?= Security::e($buildFilterUrl('review')) ?>" class="stat-card <?= $status === 'review' ? 'is-active' : '' ?>">
        <span class="stat-label">تحتاج مراجعة</span>
        <span class="stat-value num"><?= Security::e($counts['review']) ?></span>
    </a>

    <a href="<?= Security::e($buildFilterUrl('ready')) ?>" class="stat-card <?= $status === 'ready' ? 'is-active' : '' ?>">
        <span class="stat-label">جاهزة للاعتماد</span>
        <span class="stat-value num"><?= Security::e($counts['ready']) ?></span>
    </a>

    <a href="<?= Security::e($buildFilterUrl('approved')) ?>" class="stat-card <?= $status === 'approved' ? 'is-active' : '' ?>">
        <span class="stat-label">معتمدة</span>
        <span class="stat-value num"><?= Security::e($counts['approved']) ?></span>
    </a>
</section>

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
                    <option value="review" <?= $status === 'review' ? 'selected' : '' ?>>تحتاج مراجعة</option>
                    <option value="ready" <?= $status === 'ready' ? 'selected' : '' ?>>جاهزة للاعتماد</option>
                    <option value="approved" <?= $status === 'approved' ? 'selected' : '' ?>>معتمدة</option>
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
            <a class="btn btn-sm <?= $onlyStarred ? 'btn-primary' : 'btn-secondary' ?>" href="<?= Security::e(Helpers::url($onlyStarred ? '/orders' : '/orders?starred=1')) ?>">
                ★ المفضلة (<span id="starred-total-badge" class="num"><?= Security::e($starredCount) ?></span>)
            </a>
        </div>
        <div style="display:flex; align-items:center; gap:0.4rem; flex-wrap:wrap;">
            <button type="button" id="view-table-btn" class="btn btn-secondary btn-sm">≡ جدول</button>
            <button type="button" id="view-cards-btn" class="btn btn-secondary btn-sm">⊞ بطاقات</button>
            <button type="button" id="density-toggle-btn" class="btn btn-secondary btn-sm">↕ عرض: مضغوط</button>
            <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/export.csv') . (!empty($_SERVER['QUERY_STRING']) ? ('?' . $_SERVER['QUERY_STRING']) : '')) ?>">تصدير CSV</a>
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
    </style>

    <?php if ($orders === []): ?>
        <div class="empty-state">
            <?php if ($search !== '' || $status !== '' || $priceYear !== ''): ?>
                <h3>لا توجد أوامر عمل مطابقة</h3>
                <p>جرّب تعديل كلمات البحث أو إزالة فلاتر الحالة/العقد لعرض جميع أوامر العمل المسجلة.</p>
                <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/orders')) ?>">عرض كل الأوامر</a>
            <?php else: ?>
                <h3>لا توجد أوامر عمل بعد</h3>
                <p>ارمِ ملفات المعاملة أعلاه أو أضف أمر عمل يدوياً للبدء.</p>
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
                                    <button type="button" class="star-btn <?= !empty($order['is_starred']) ? 'is-starred' : '' ?>" data-star-wo="<?= Security::e((int)$order['id']) ?>" title="تثبيت في المفضلة">★</button>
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
        <div class="orders-cards-grid" id="orders-cards-grid">
            <?php foreach ($orders as $order): ?>
                <?php $meta = Helpers::statusMeta((string)$order['status']); ?>
                <article class="wo-card">
                    <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem;">
                        <div style="display:flex; align-items:center; gap:0.3rem;">
                            <button type="button" class="star-btn <?= !empty($order['is_starred']) ? 'is-starred' : '' ?>" data-star-wo="<?= Security::e((int)$order['id']) ?>" title="تثبيت في المفضلة">★</button>
                            <a class="wo-link num" href="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'])) ?>"><?= Security::e((string)$order['wo_number']) ?></a>
                        </div>
                        <span class="badge <?= Security::e($meta['class']) ?>"><?= Security::e($meta['label']) ?></span>
                    </div>
                    <div class="form-hint"><?= Security::e((string)($order['location'] ?: '—')) ?> · نوع <strong class="num"><?= Security::e((string)$order['wo_type']) ?></strong></div>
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
                if (localStorage.getItem('mipro_orders_view') === 'cards') cardSec.classList.add('orders-view-cards');
                if (localStorage.getItem('mipro_orders_compact') === '1') cardSec.classList.add('orders-compact');
                if (btnTable) btnTable.addEventListener('click', function () { cardSec.classList.remove('orders-view-cards'); localStorage.setItem('mipro_orders_view', 'table'); });
                if (btnCards) btnCards.addEventListener('click', function () { cardSec.classList.add('orders-view-cards'); localStorage.setItem('mipro_orders_view', 'cards'); });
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
                <span class="form-hint">اختر العقد ليتم ربط قائمة الأسعار (2026 أو 2021) تلقائياً</span>
            </div>
            <button type="button" id="close-quick-create" class="btn btn-secondary btn-sm">✕</button>
        </div>
        <div class="form-grid" style="margin-bottom:1rem;">
            <div class="form-group">
                <label class="form-label" for="qc_wo_number">رقم أمر العمل <span class="required">*</span></label>
                <input class="input" id="qc_wo_number" name="wo_number" type="text" inputmode="numeric" pattern="[0-9]+" dir="ltr" placeholder="مثال: 252065378" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="qc_wo_type">نوع أمر العمل <span class="required">*</span></label>
                <input class="input" id="qc_wo_type" name="wo_type" type="text" list="qc-wo-types" dir="ltr" placeholder="402 / 460 / 430" required>
                <datalist id="qc-wo-types">
                    <?php foreach ($woTypes as $wtCode => $wtName): ?>
                        <option value="<?= Security::e((string)$wtCode) ?>"><?= Security::e((string)$wtName) ?></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div class="form-group full">
                <label class="form-label" for="qc_contract_no">رقم العقد الموحد</label>
                <input class="input" id="qc_contract_no" name="contract_no" type="text" list="qc-contracts" dir="ltr" value="4400023690" placeholder="4400023690 (2026) أو 4400014765 (2021)">
                <datalist id="qc-contracts">
                    <option value="4400023690">العقد الموحد 2026 — قائمة أسعار 2026</option>
                    <option value="4400014765">العقد الموحد 2021 — قائمة أسعار 2021</option>
                    <option value="4400008652">عقد العدادات 2021 — قائمة أسعار 2021</option>
                    <?php foreach ($contracts as $con): ?>
                        <option value="<?= Security::e((string)$con['contract_no']) ?>"><?= Security::e((string)$con['contractor_name']) ?></option>
                    <?php endforeach; ?>
                </datalist>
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

    var dz = document.getElementById('intake-form');
    var fFiles = document.getElementById('intake-files');
    var fFolder = document.getElementById('intake-folder');
    var statusEl = document.getElementById('intake-status');
    if (!dz || !fFiles || !fFolder) return;

    function autoSubmit(input) {
        if (input.files && input.files.length > 0) {
            statusEl.textContent = 'جاري رفع وتحليل ' + input.files.length + ' ملف...';
            dz.submit();
        }
    }
    fFiles.addEventListener('change', function () { autoSubmit(fFiles); });
    fFolder.addEventListener('change', function () { autoSubmit(fFolder); });

    ['dragenter', 'dragover'].forEach(function (ev) {
        dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.add('is-over'); });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
        dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.remove('is-over'); });
    });
    dz.addEventListener('drop', function (e) {
        if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
            fFiles.files = e.dataTransfer.files;
            autoSubmit(fFiles);
        }
    });
})();
</script>
