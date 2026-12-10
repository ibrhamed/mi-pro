<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/** @var array<int, array<string, mixed>> $materials */
/** @var array<string, int> $counts */
/** @var string $seedPathRel */
/** @var string $q */
/** @var string $statusFilter */
/** @var string $yearFilter */
/** @var bool $dbLive */
$dbLive = (bool)($dbLive ?? false);
$canManageLinks = \MiPro\Auth::can('rules.manage');

$statusMeta = [
    'active'   => ['label' => 'مؤكد',   'badge' => 'badge-approved', 'color' => '#166534', 'bg' => '#DCFCE7'],
    'proposed' => ['label' => 'مقترح',  'badge' => 'badge-ready',    'color' => '#1D4ED8', 'bg' => '#DBEAFE'],
    'conflict' => ['label' => 'تعارض',  'badge' => 'badge-review',   'color' => '#B45309', 'bg' => '#FEF3C7'],
    'unlinked' => ['label' => 'بدون',   'badge' => 'badge-neutral',  'color' => '#475569', 'bg' => '#F1F5F9'],
    'retired'  => ['label' => 'مستبعد', 'badge' => 'badge-neutral',  'color' => '#991B1B', 'bg' => '#FEE2E2'],
];
?>
<div class="page-head" style="margin-bottom:1rem;">
    <div>
        <h1 class="page-title" style="margin:0;">ربط المواد ببنود العقد الموحد</h1>
        <p class="form-hint" style="margin:0.25rem 0 0;">
            المصدر الحالي: <code><?= Security::e($seedPathRel) ?></code>
            <?php if ($dbLive): ?>
                <span class="badge badge-approved" style="margin-right:0.35rem;">متصل بقاعدة البيانات (DB-1)</span>
            <?php else: ?>
                <span class="badge badge-review" style="margin-right:0.35rem;">معاينة تصميم AG-3 · الحفظ الفعلي بعد DB-1</span>
            <?php endif; ?>
        </p>
    </div>
</div>

<?php $contractsTab = 'links'; require __DIR__ . '/../partials/contracts_tabs.php'; ?>
<div class="alert alert-info" role="note" style="margin-bottom:0.85rem;">
    للمراجعة بس: «تأكيد» بيتسجل باسمك، والجدول لسه <strong>مش مستخدم</strong> في اقتراحات المقايسة ولا في أي حساب.
</div>

<!-- KPI Filter Cards -->
<div class="stats-grid" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(150px, 1fr)); gap:0.7rem; margin-bottom:1rem;">
    <?php
    $cards = [
        ['key' => 'all',      'label' => 'إجمالي المواد', 'val' => $counts['materials_total'] ?? 0, 'sub' => ($counts['rows_total'] ?? 0) . ' ربط', 'border' => '#1F3864'],
        ['key' => 'active',   'label' => 'مؤكد',          'val' => $counts['active'] ?? 0,          'sub' => 'من ملف الربط أو بتأكيدك', 'border' => '#16A34A'],
        ['key' => 'proposed', 'label' => 'مقترح',         'val' => $counts['proposed'] ?? 0,        'sub' => 'بانتظار التأكيد', 'border' => '#2563EB'],
        ['key' => 'conflict', 'label' => 'تعارض',         'val' => $counts['conflict'] ?? 0,        'sub' => 'يحتاج قرار المالك', 'border' => '#D97706'],
        ['key' => 'unlinked', 'label' => 'بدون ربط',      'val' => $counts['unlinked'] ?? 0,        'sub' => 'مواد بلا بند أو NONE', 'border' => '#64748B'],
    ];
    foreach ($cards as $c):
        $isAct = ($statusFilter === $c['key']);
        $href = '/material-links?status=' . urlencode($c['key'])
            . ($yearFilter !== 'all' ? '&year=' . urlencode($yearFilter) : '')
            . ($onlyUsed ? '&used=1' : '')
            . ($q !== '' ? '&q=' . urlencode($q) : '');
    ?>
        <a href="<?= Security::e(\MiPro\Helpers::url($href)) ?>"
           class="sub-card"
           style="text-decoration:none; color:inherit; border-top:3px solid <?= Security::e($c['border']) ?>; <?= $isAct ? 'box-shadow:0 0 0 2px ' . Security::e($c['border']) . '; background:#F8FAFC;' : '' ?> padding:0.75rem 0.9rem;">
            <div style="font-size:0.78rem; color:var(--text-muted); font-weight:700;"><?= Security::e($c['label']) ?></div>
            <div class="num" style="font-size:1.55rem; font-weight:800; color:var(--navy); margin:0.15rem 0;"><?= Security::e((string)$c['val']) ?></div>
            <div style="font-size:0.72rem; color:var(--text-muted);"><?= Security::e($c['sub']) ?></div>
        </a>
    <?php endforeach; ?>
</div>

<!-- Search & Filters -->
<form method="get" action="<?= Security::e(\MiPro\Helpers::url('/material-links')) ?>" class="sub-card" style="display:flex; flex-wrap:wrap; gap:0.65rem; align-items:flex-end; margin-bottom:1rem; padding:0.75rem 0.9rem;">
    <div style="flex:1 1 240px;">
        <label class="form-label" style="font-size:0.78rem;">بحث (كود المادة، الوصف، رقم البند، أو المصدر)</label>
        <input class="input" type="text" name="q" value="<?= Security::e($q) ?>" placeholder="مثال: 8114004 أو 305020405 أو CABLE...">
    </div>
    <div style="min-width:130px;">
        <label class="form-label" style="font-size:0.78rem;">الحالة</label>
        <select class="select" name="status">
            <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>الكل</option>
            <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>مؤكد</option>
            <option value="proposed" <?= $statusFilter === 'proposed' ? 'selected' : '' ?>>مقترح</option>
            <option value="conflict" <?= $statusFilter === 'conflict' ? 'selected' : '' ?>>تعارض</option>
            <option value="unlinked" <?= $statusFilter === 'unlinked' ? 'selected' : '' ?>>بدون ربط</option>
            <option value="retired" <?= $statusFilter === 'retired' ? 'selected' : '' ?>>مستبعد</option>
        </select>
    </div>
    <div style="min-width:110px;">
        <label class="form-label" style="font-size:0.78rem;">سنة العقد</label>
        <select class="select" name="year">
            <option value="all" <?= $yearFilter === 'all' ? 'selected' : '' ?>>الكل</option>
            <option value="2026" <?= $yearFilter === '2026' ? 'selected' : '' ?>>2026</option>
            <option value="2021" <?= $yearFilter === '2021' ? 'selected' : '' ?>>2021</option>
        </select>
    </div>
    <label style="display:flex; align-items:center; gap:0.4rem; font-size:0.82rem; padding-bottom:0.45rem; cursor:pointer;">
        <input type="checkbox" name="used" value="1" <?= $onlyUsed ? 'checked' : '' ?>>
        <span>مواد الأوامر الحالية فقط</span>
    </label>
    <div style="display:flex; gap:0.4rem;">
        <button type="submit" class="btn btn-primary btn-sm">تصفية</button>
        <a href="<?= Security::e(\MiPro\Helpers::url('/material-links')) ?>" class="btn btn-secondary btn-sm">مسح</a>
    </div>
</form>

<!-- Toast banner for preview confirm clicks -->
<div id="ag3-confirm-toast" class="alert alert-info" style="display:none; margin-bottom:0.85rem;"></div>

<style>
    /* material-links rows (redesign 2026-12-10: classes instead of the same inline style on every link line — the page was 330 KB) */
    #ag3-material-links-table td { vertical-align: top; }
    .ml-code { font-weight: 800; }
    .ml-used { font-size: 0.7rem; color: #0F766E; font-weight: 600; margin-top: 0.2rem; }
    .ml-desc { direction: ltr; text-align: left; font-size: 0.8rem; }
    .ml-links { font-size: 0.8rem; }
    .ml-link { display: flex; flex-wrap: wrap; align-items: center; gap: 0.35rem; padding: 0.28rem 0; border-bottom: 1px dashed var(--border); }
    .ml-b { font-weight: 700; }
    .ml-none { color: var(--text-soft); font-style: italic; }
    .ml-sm { font-size: 0.7rem; }
    .ml-price { font-size: 0.74rem; color: var(--text-muted); font-weight: 700; }
    .ml-st { font-size: 0.68rem; padding: 0.08rem 0.4rem; border-radius: 999px; font-weight: 700; }
    .ml-src { font-size: 0.76rem; color: var(--text-muted); line-height: 1.5; }
</style>
<?php
// view-level paging (redesign 2026-12-10, page < 250 KB): 25 materials per page over the list the controller already filtered;
// ?p= keeps the other filters. Counts above stay over the whole list.
$mlPer = 25;
$mlTotal = count($materials);
$mlPages = max(1, (int)ceil($mlTotal / $mlPer));
$mlPage = min($mlPages, max(1, (int)($_GET['p'] ?? 1)));
$materials = array_slice($materials, ($mlPage - 1) * $mlPer, $mlPer);
$mlUrl = static function (int $p): string {
    $qs = $_GET;
    $qs['p'] = $p;
    return \MiPro\Helpers::url('/material-links') . '?' . http_build_query($qs);
};
?>
<!-- Material Links Table -->
<div class="sub-card" style="padding:0; overflow:hidden;">
    <div class="table-wrap">
        <table class="table" id="ag3-material-links-table">
            <thead>
                <tr>
                    <th style="width:95px;">كود المادة</th>
                    <th style="min-width:210px;">وصف المادة (SAP)</th>
                    <th style="min-width:260px;">البنود المرتبطة (السنة · العلاقة · السعر)</th>
                    <th style="min-width:210px;">المصدر</th>
                    <th style="width:92px; text-align:center;">الحالة</th>
                    <th style="width:110px; text-align:center;">تأكيد</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($materials === []): ?>
                    <tr>
                        <td colspan="6" style="text-align:center; padding:1.5rem; color:var(--text-muted);">لا توجد مواد مطابقة للتصفية الحالية.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($materials as $m): ?>
                        <?php
                        $stKey = (string)$m['overall_status'];
                        $sm = $statusMeta[$stKey] ?? $statusMeta['unlinked'];
                        $rowBg = $stKey === 'conflict' ? 'background:#FFFBEB;' : ($stKey === 'proposed' ? 'background:#EFF6FF;' : '');
                        ?>
                        <tr style="<?= $rowBg ?>" data-mat-code="<?= Security::e((string)$m['material_code']) ?>" data-status="<?= Security::e($stKey) ?>">
                            <td class="num ml-code">
                                <?= Security::e(Helpers::formatMaterialCode((string)$m['material_code'])) ?>
                                <?php if ((int)$m['orders_using'] > 0): ?>
                                    <div class="ml-used"><?= Security::e((string)$m['orders_using']) ?> أوامر</div>
                                <?php endif; ?>
                            </td>
                            <td class="ml-desc">
                                <strong><?= Security::e((string)$m['material_desc']) ?></strong>
                            </td>
                            <td class="ml-links">
                                <?php foreach ($m['links'] as $lk): ?>
                                    <?php
                                    $lkSt = (string)$lk['ui_status'];
                                    $lkSm = $statusMeta[$lkSt] ?? $statusMeta['unlinked'];
                                    $ic = trim((string)$lk['item_code']);
                                    ?>
                                    <div class="ml-link">
                                        <?php if ($ic !== '' && $ic !== 'NONE'): ?>
                                            <span class="code num ml-b"><?= Security::e($ic) ?></span>
                                            <span><?= Security::e((string)$lk['item_desc']) ?></span>
                                        <?php else: ?>
                                            <span class="ml-none">— بدون بند مقايسة —</span>
                                        <?php endif; ?>
                                        <span class="badge badge-neutral num ml-sm"><?= Security::e((string)$lk['price_year']) ?></span>
                                        <?php if (trim((string)$lk['relation']) !== ''): ?>
                                            <span class="badge badge-neutral ml-sm"><?= Security::e((string)$lk['relation']) ?></span>
                                        <?php endif; ?>
                                        <?php if (trim((string)$lk['price']) !== ''): ?>
                                            <span class="num ml-price"><?= Security::e((string)$lk['price']) ?> ر.س / <?= Security::e((string)$lk['unit']) ?></span>
                                        <?php endif; ?>
                                        <?php if ($lkSt !== $stKey): ?>
                                            <span class="ml-st" style="background:<?= Security::e($lkSm['bg']) ?>; color:<?= Security::e($lkSm['color']) ?>;"><?= Security::e($lkSm['label']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </td>
                            <td class="ml-src">
                                <?= Security::e(implode(' · ', $m['sources'])) ?>
                            </td>
                            <td style="text-align:center; vertical-align:top;">
                                <span class="ag3-status-pill" style="display:inline-block; padding:0.22rem 0.6rem; border-radius:999px; font-size:0.76rem; font-weight:800; background:<?= Security::e($sm['bg']) ?>; color:<?= Security::e($sm['color']) ?>;">
                                    <?= Security::e($sm['label']) ?>
                                </span>
                            </td>
                            <td style="text-align:center; vertical-align:top;">
                                <?php if ($stKey === 'active'): ?>
                                    <span style="font-size:0.76rem; color:#166534; font-weight:700;">مؤكد ✓</span>
                                <?php elseif ($dbLive && $canManageLinks): ?>
                                    <?php
                                    $firstPending = null;
                                    foreach ($m['links'] as $lk) {
                                        if (!in_array((string)$lk['ui_status'], ['active', 'retired'], true) && (int)($lk['id'] ?? 0) > 0 && !in_array(strtoupper(trim((string)$lk['item_code'])), ['', 'NONE'], true)) {
                                            $firstPending = $lk;
                                            break;
                                        }
                                    }
                                    ?>
                                    <?php if ($firstPending !== null): ?>
                                        <form method="post" action="<?= Security::e(\MiPro\Helpers::url('/material-links/' . (int)$firstPending['id'] . '/confirm')) ?>" style="margin:0;">
                                            <?= Security::csrfField() ?>
                                            <button type="submit" class="btn btn-primary btn-sm">تأكيد <span class="num"><?= Security::e((string)$firstPending['item_code']) ?></span> (<?= Security::e((string)$firstPending['price_year']) ?>)</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="form-hint">—</span>
                                    <?php endif; ?>
                                <?php elseif ($dbLive): ?>
                                    <span class="form-hint" title="التأكيد لمن له صلاحية إدارة القواعد">—</span>
                                <?php else: ?>
                                    <button type="button"
                                            class="btn btn-primary btn-sm ag3-confirm-btn"
                                            data-code="<?= Security::e((string)$m['material_code']) ?>"
                                            data-label="<?= Security::e($sm['label']) ?>">
                                        تأكيد
                                    </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($mlPages > 1): ?>
        <div class="card-body" style="display:flex; gap:0.5rem; justify-content:center; align-items:center; border-top:1px solid var(--border);">
            <?php if ($mlPage > 1): ?><a class="btn btn-secondary btn-sm" href="<?= Security::e($mlUrl($mlPage - 1)) ?>">السابق</a><?php endif; ?>
            <span class="form-hint">مواد <span class="num"><?= Security::e((($mlPage - 1) * $mlPer) + 1) ?>–<?= Security::e(min($mlTotal, $mlPage * $mlPer)) ?></span> من <span class="num"><?= Security::e($mlTotal) ?></span></span>
            <?php if ($mlPage < $mlPages): ?><a class="btn btn-secondary btn-sm" href="<?= Security::e($mlUrl($mlPage + 1)) ?>">التالي</a><?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<script>
(function () {
    var toast = document.getElementById('ag3-confirm-toast');
    document.querySelectorAll('.ag3-confirm-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var code = btn.getAttribute('data-code') || '';
            var tr = btn.closest('tr');
            if (tr) {
                var pill = tr.querySelector('.ag3-status-pill');
                if (pill) {
                    pill.textContent = 'مؤكد (معاينة)';
                    pill.style.background = '#DCFCE7';
                    pill.style.color = '#166534';
                }
                tr.style.background = '#F0FDF4';
            }
            btn.disabled = true;
            btn.textContent = 'تم (معاينة)';
            if (toast) {
                toast.style.display = 'block';
                toast.textContent = 'معاينة تصميم AG-3: تم تعليم المادة ' + code + ' كـ «مؤكد» على الشاشة فقط — الحفظ الفعلي في قاعدة البيانات يُفعَّل بعد ترقية جدول material_item_links (DB-1).';
            }
        });
    });
})();
</script>
