<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/** @var array{total_movements:int,distinct_orders:int,min_date:?string,max_date:?string} $stats */
/** @var array<int, array<string, mixed>> $movements */
/** @var string $search */
?>

<div class="page-header">
    <div>
        <h1 class="page-title">صرفيات SAP المركزية</h1>
        <p class="page-desc">استيراد تقارير صرف المواد المجمّعة من SAP وتوزيعها تلقائياً على أوامر العمل برقم الأمر</p>
    </div>
    <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/templates/sap')) ?>">تحميل قالب Excel</a>
</div>

<?php $contractsTab = 'sap'; require __DIR__ . '/../partials/contracts_tabs.php'; ?>
<section class="stats-grid" aria-label="إحصائيات صرفيات SAP">
    <div class="stat-card">
        <span class="stat-label">حركة صرف مخزّنة</span>
        <span class="stat-value num"><?= Security::e(number_format($stats['total_movements'])) ?></span>
    </div>
    <div class="stat-card">
        <span class="stat-label">أمر عمل مغطّى</span>
        <span class="stat-value num"><?= Security::e(number_format($stats['distinct_orders'])) ?></span>
    </div>
    <div class="stat-card">
        <span class="stat-label">من تاريخ</span>
        <span class="stat-value num" style="font-size:1.3rem;"><?= Security::e($stats['min_date'] ?: '—') ?></span>
    </div>
    <div class="stat-card">
        <span class="stat-label">إلى تاريخ</span>
        <span class="stat-value num" style="font-size:1.3rem;"><?= Security::e($stats['max_date'] ?: '—') ?></span>
    </div>
</section>

<section class="card">
    <div class="card-header">
        <h2 class="card-title">استيراد تقرير صرف SAP (.xlsx / .csv)</h2>
    </div>
    <div class="card-body">
        <form method="post" action="<?= Security::e(Helpers::url('/sap/import')) ?>" enctype="multipart/form-data">
            <?= Security::csrfField() ?>
            <div class="filter-bar">
                <div class="filter-search">
                    <input class="input" type="file" name="sap_file" accept=".xlsx,.csv" required>
                </div>
                <button type="submit" class="btn btn-primary">استيراد تقرير صرف</button>
            </div>
            <p class="form-hint" style="margin:0.5rem 0 0;">
                الأعمدة المدعومة: رقم أمر العمل، رقم المادة، الوصف، الوحدة، المصروف، المرتجع، التكلفة، التاريخ. تُربط الحركات تلقائياً بتبويب «المواد» داخل كل أمر عمل.
            </p>
        </form>
    </div>
</section>

<section class="card">
    <div class="card-header">
        <h2 class="card-title">سجل حركات الصرف (<?= Security::e(count($movements)) ?>)</h2>
        <form method="get" action="<?= Security::e(Helpers::url('/sap')) ?>" style="display:flex; gap:0.5rem; margin:0;">
            <input class="input" type="search" name="q" value="<?= Security::e($search) ?>" placeholder="ابحث برقم الأمر أو كود المادة..." style="width:240px;">
            <button type="submit" class="btn btn-secondary btn-sm">بحث</button>
        </form>
    </div>

    <?php if ($movements === []): ?>
        <div class="empty-state">
            <h3>لا توجد حركات صرف SAP مخزّنة بعد</h3>
            <p>ارفع ملف تقرير صرف SAP أعلاه لربطه تلقائياً بجميع أوامر العمل المسجلة في MI PRO.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>رقم أمر العمل</th>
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
                    <?php foreach ($movements as $mv): ?>
                        <tr>
                            <td><span class="code"><?= Security::e((string)$mv['wo_number']) ?></span></td>
                            <td><span class="code"><?= Security::e(Helpers::formatMaterialCode((string)$mv['material_code'])) ?></span></td>
                            <td><?= Security::e((string)$mv['description']) ?></td>
                            <td><?= Security::e(\MiPro\MaterialCatalog::unitOf($mv)) ?></td>
                            <td class="num"><?= Security::e((string)$mv['disbursed_qty']) ?></td>
                            <td class="num"><?= Security::e((string)$mv['returned_qty']) ?></td>
                            <td class="num"><strong><?= Security::e((string)$mv['net_qty']) ?></strong></td>
                            <td class="num"><?= Security::e((string)($mv['movement_date'] ?: '—')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
