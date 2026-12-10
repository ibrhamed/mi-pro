<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\CatalogRepository;
use MiPro\Helpers;
use MiPro\Security;

/** @var array<int, array<string, mixed>> $items */
/** @var int $total */
/** @var int $page */
/** @var int $pages */
/** @var array<int, string> $categories */
/** @var string $search */
/** @var string $category */
/** @var string $catStatus */
/** @var array<string, int> $statusCounts */

$catStatus = $catStatus ?? '';
$statusCounts = $statusCounts ?? [];
$statusBadge = ['both' => 'badge-neutral', 'new2026' => 'badge-approved', 'only2021' => 'badge-review', 'cancelled' => 'badge-error']; // existing app.css classes only
$filterQuery = array_filter(['q' => $search, 'category' => $category, 'status' => $catStatus], static fn($v) => $v !== '');

$pageUrl = static function (int $p) use ($search, $category, $catStatus): string {
    $params = ['page' => $p];
    if ($search !== '') {
        $params['q'] = $search;
    }
    if ($category !== '') {
        $params['category'] = $category;
    }
    if ($catStatus !== '') {
        $params['status'] = $catStatus;
    }
    return Helpers::url('/catalog') . '?' . http_build_query($params);
};
?>

<div class="page-header">
    <div>
        <h1 class="page-title">كتالوج بنود العقد الموحد</h1>
        <p class="page-desc">إدارة بنود وأسعار المقاول والاستشاري واستيرادها من ملفات Excel / CSV</p>
    </div>
    <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
        <?php // «← أوامر العمل» moved to the sidebar («سجل الأوامر»); «تحميل قالب Excel» moved into the tools drawer below ?>
    </div>
</div>
<?php $contractsTab = 'catalog'; require __DIR__ . '/../partials/contracts_tabs.php'; ?>

<details class="wz-drawer" id="catalog-tools">
    <summary class="wz-drawer-sum">أدوات الكتالوج: قالب Excel<?= Auth::can('catalog.edit') ? ' · استيراد · إضافة / تعديل بند' : '' ?></summary>
    <p style="margin:0.6rem 0.9rem;"><a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/catalog/template')) ?>">تحميل قالب Excel</a></p>
<?php if (Auth::can('catalog.edit')): // catalog writes need catalog.edit (same check as the routes) ?>
<div class="two-col-grid">
    <section class="card">
        <div class="card-header">
            <h2 class="card-title">استيراد بنود من Excel (.xlsx / .csv)</h2>
        </div>
        <div class="card-body">
            <form method="post" action="<?= Security::e(Helpers::url('/catalog/import')) ?>" enctype="multipart/form-data">
                <?= Security::csrfField() ?>
                <div class="form-group">
                    <label class="form-label" for="catalog_file">ملف الكتالوج (XLSX أو CSV)</label>
                    <input class="input" type="file" id="catalog_file" name="catalog_file" accept=".xlsx,.csv" required>
                    <span class="form-hint">الأعمدة المدعومة: رقم البند، الوصف، الوحدة، التصنيف، سعر المقاول، سعر الاستشاري، أنواع الأوامر.</span>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">استيراد وتحديث الكتالوج</button>
                </div>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="card-title">إضافة أو تعديل بند يدوياً</h2>
        </div>
        <div class="card-body">
            <form method="post" action="<?= Security::e(Helpers::url('/catalog/save')) ?>">
                <?= Security::csrfField() ?>
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="item_code">رقم البند <span class="required">*</span></label>
                        <input class="input" type="text" id="item_code" name="item_code" dir="ltr" placeholder="مثال: D-16" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="unit">الوحدة</label>
                        <input class="input" type="text" id="unit" name="unit" placeholder="م.ط / عدد / م2" value="م.ط">
                    </div>
                    <div class="form-group full">
                        <label class="form-label" for="description">وصف البند <span class="required">*</span></label>
                        <input class="input" type="text" id="description" name="description" placeholder="وصف البند حسب العقد الموحد..." required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="category">التصنيف</label>
                        <input class="input" type="text" id="category" name="category" placeholder="حفر وردم / كابلات..." value="عام">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="wo_types">أنواع الأوامر</label>
                        <input class="input" type="text" id="wo_types" name="wo_types" dir="ltr" placeholder="402,430 أو *" value="*">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="contractor_price">سعر المقاول (ر.س)</label>
                        <input class="input" type="text" inputmode="decimal" step="0.01" min="0" id="contractor_price" name="contractor_price" dir="ltr" value="0">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="consultant_price">سعر الاستشاري (ر.س)</label>
                        <input class="input" type="text" inputmode="decimal" step="0.01" min="0" id="consultant_price" name="consultant_price" dir="ltr" placeholder="فارغ: بند جديد = سعر المقاول، وبند موجود يفضل على سعره">
                    </div>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">حفظ البند</button>
                </div>
            </form>
        </div>
    </section>
</div>
<?php endif; ?>
</details>

<section class="card">
    <div class="card-body">
        <form class="filter-bar" method="get" action="<?= Security::e(Helpers::url('/catalog')) ?>">
            <div class="filter-search">
                <input class="input" type="search" name="q" value="<?= Security::e($search) ?>" placeholder="ابحث برقم البند أو الوصف أو التصنيف...">
            </div>
            <div class="filter-status">
                <select class="select" name="category">
                    <option value="">كل التصنيفات</option>
                    <?php foreach ($categories as $catOption): ?>
                        <option value="<?= Security::e($catOption) ?>" <?= $category === $catOption ? 'selected' : '' ?>>
                            <?= Security::e($catOption) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-status">
                <select class="select" name="status" aria-label="الحالة بين عقد 2021 وعقد 2026">
                    <option value="">كل الحالات</option>
                    <?php foreach (CatalogRepository::CATALOG_STATUSES as $stKey => $stLabel): ?>
                        <option value="<?= Security::e($stKey) ?>" <?= $catStatus === $stKey ? 'selected' : '' ?>>
                            <?= Security::e($stLabel) ?><?= isset($statusCounts[$stKey]) ? ' (' . Security::e((string)$statusCounts[$stKey]) . ')' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">تصفية</button>
            <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/catalog/export') . ($filterQuery !== [] ? '?' . http_build_query($filterQuery) : '')) ?>">تصدير CSV</a>
            <?php if ($search !== '' || $category !== '' || $catStatus !== ''): ?>
                <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/catalog')) ?>">إعادة ضبط</a>
            <?php endif; ?>
        </form>
    </div>
</section>

<section class="card">
    <div class="card-header">
        <h2 class="card-title">البنود المسجلة (<?= Security::e($total) ?> بند — صفحة <?= Security::e($page) ?> من <?= Security::e($pages) ?>)</h2>
    </div>

    <?php if ($items === []): ?>
        <div class="empty-state">
            <h3>لا توجد بنود مطابقة</h3>
            <p>أضف بنداً جديداً أو استورد ملف Excel لكتالوج العقد الموحد.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>الكود</th>
                        <th>كود 2021</th>
                        <th>الحالة</th>
                        <th>الوصف</th>
                        <th>التصنيف</th>
                        <th>الوحدة</th>
                        <th>سعر المقاول 2026</th>
                        <th>سعر الاستشاري 2026</th>
                        <th title="سعر 2021 بتاع كود 2021 المربوط بالبند (code_2021)، مش سعر نفس الرقم في 2021">سعر 2021</th>
                        <th>استشاري 2021</th>
                        <th>الأنواع</th>
                        <th>إجراء</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $item): ?>
                        <tr data-item-code="<?= Security::e((string)$item['item_code']) ?>">
                            <td class="num"><strong dir="ltr"><?= Security::e((string)$item['item_code']) ?></strong></td>
                            <?php $c21 = trim((string)($item['code_2021'] ?? '')); $st = CatalogRepository::catalogStatus($item); ?>
                            <td class="num" dir="ltr" data-code-2021><?= $c21 !== '' ? Security::e($c21) : '—' ?></td>
                            <td><span class="badge <?= Security::e($statusBadge[$st] ?? 'badge-neutral') ?>"<?= $st === 'cancelled' && (string)($item['cancelled_2026_ref'] ?? '') !== '' ? ' title="' . Security::e((string)$item['cancelled_2026_ref']) . '"' : '' ?>><?= Security::e(CatalogRepository::CATALOG_STATUSES[$st]) ?></span></td>
                            <td><?= Security::e((string)$item['description']) ?></td>
                            <td><span class="badge badge-neutral"><?= Security::e((string)$item['category']) ?></span></td>
                            <td><?= Security::e((string)$item['unit']) ?></td>
                            <?php $no2026 = $st === 'cancelled' || $st === 'only2021'; // a 2021 code has no 2026 price: «—», not 0.00 ?>
                            <td class="num"><?= $no2026 ? '—' : Security::e(Helpers::formatMoney($item['contractor_price'])) ?></td>
                            <td class="num"><?= $no2026 ? '—' : Security::e(Helpers::formatMoney($item['consultant_price'])) ?></td>
                            <?php // a 2021 price is the price of the row's code_2021 (renumbered codes: docs/prices2021_shift_audit_2026-12-10.md) ?>
                            <td class="num" data-price-2021><?= isset($item['price_2021']) && $item['price_2021'] !== null ? Security::e(Helpers::formatMoney($item['price_2021'])) : '—' ?></td>
                            <td class="num"><?= isset($item['consultant_price_2021']) && $item['consultant_price_2021'] !== null ? Security::e(Helpers::formatMoney($item['consultant_price_2021'])) : '—' ?></td>
                            <td class="num" dir="ltr"><?= Security::e((string)$item['wo_types']) ?></td>
                            <td>
                                <?php if (Auth::can('catalog.edit')): ?>
                                <details class="row-more"><summary title="إجراءات البند" aria-label="إجراءات البند">⋯</summary><div class="row-more-menu">
                                <form method="post" action="<?= Security::e(Helpers::url('/catalog/' . (int)$item['id'] . '/delete')) ?>" style="margin:0;" onsubmit="return confirm('حذف هذا البند من الكتالوج؟');">
                                    <?= Security::csrfField() ?>
                                    <button type="submit" class="btn btn-danger-outline btn-sm">حذف</button>
                                </form>
                                </div></details>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pages > 1): ?>
            <div class="card-body" style="display:flex; gap:0.5rem; justify-content:center; align-items:center; flex-wrap:wrap; border-top:1px solid var(--border);">
                <?php if ($page > 1): ?>
                    <a class="btn btn-secondary btn-sm" href="<?= Security::e($pageUrl($page - 1)) ?>">السابق</a>
                <?php endif; ?>
                <span class="form-hint">صفحة <?= Security::e($page) ?> من <?= Security::e($pages) ?></span>
                <?php if ($page < $pages): ?>
                    <a class="btn btn-secondary btn-sm" href="<?= Security::e($pageUrl($page + 1)) ?>">التالي</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>
