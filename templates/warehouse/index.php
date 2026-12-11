<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;
use MiPro\WarehouseReconciliation;

/**
 * موازنة المستودع لكل الأوامر (board item 5, 2026-12-11) — one row per (order × material), read-only.
 *
 * @var list<array<string, mixed>> $rows    WarehouseReconciliation::portfolio() after the filters
 * @var array<string, int>         $counts  per status
 * @var list<string>               $types   order types present
 * @var int                        $orders  orders with materials or a warehouse statement
 * @var array{q:string,type:string,status:string} $filters
 */
$badge = ['issue' => 'badge-review', 'return' => 'badge-approved', 'balanced' => 'badge-neutral', 'pending' => 'badge-error'];
$fmt = static fn(?float $v): string => $v === null ? '—' : number_format($v, 2);
$query = array_filter($filters, static fn($v) => $v !== '');
sort($types);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">موازنة المستودع</h1>
        <p class="page-desc">المطلوب صرفه والمطلوب إرجاعه لكل أمر ومادة: الصافي = المصروف (بيان المستودع) − المنفّذ (الحصر) − المرتجع (بيان المستودع). كشف طلبات للمستودع، مش حركة صرف.</p>
    </div>
    <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/warehouse/export') . ($query !== [] ? '?' . http_build_query($query) : '')) ?>">تصدير CSV</a>
</div>

<section class="stats-grid" aria-label="ملخص موازنة المستودع">
    <div class="stat-card">
        <span class="stat-label">أوامر عليها مواد أو بيان مستودع</span>
        <span class="stat-value num"><?= Security::e((string)$orders) ?></span>
    </div>
    <?php foreach (WarehouseReconciliation::STATUS_LABELS as $k => $lbl): ?>
        <div class="stat-card">
            <span class="stat-label"><?= Security::e($lbl) ?></span>
            <span class="stat-value num"><?= Security::e((string)($counts[$k] ?? 0)) ?></span>
        </div>
    <?php endforeach; ?>
</section>

<section class="card">
    <div class="card-body">
        <form class="filter-bar" method="get" action="<?= Security::e(Helpers::url('/warehouse')) ?>">
            <div class="filter-search">
                <input class="input" type="search" name="q" value="<?= Security::e($filters['q']) ?>" placeholder="رقم الأمر أو كود المادة أو المجموعة أو الوصف...">
            </div>
            <div class="filter-status">
                <select class="select" name="type" aria-label="نوع الأمر">
                    <option value="">كل الأنواع</option>
                    <?php foreach ($types as $t): ?>
                        <option value="<?= Security::e($t) ?>" <?= $filters['type'] === $t ? 'selected' : '' ?>><?= Security::e($t) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-status">
                <select class="select" name="status" aria-label="الإجراء">
                    <option value="">كل الإجراءات</option>
                    <?php foreach (WarehouseReconciliation::STATUS_LABELS as $k => $lbl): ?>
                        <option value="<?= Security::e($k) ?>" <?= $filters['status'] === $k ? 'selected' : '' ?>><?= Security::e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">تصفية</button>
            <?php if ($query !== []): ?>
                <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/warehouse')) ?>">إعادة ضبط</a>
            <?php endif; ?>
        </form>
    </div>
</section>

<section class="card">
    <?php if ($rows === []): ?>
        <div class="empty-state">
            <h3>مفيش صفوف</h3>
            <p>مفيش أوامر عليها مواد أو بيان مستودع مطابقة للتصفية.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>أمر العمل</th>
                        <th>النوع</th>
                        <th>كود المادة</th>
                        <th>المجموعة</th>
                        <th>الوصف</th>
                        <th>الوحدة</th>
                        <th>المصروف</th>
                        <th>المنفّذ</th>
                        <th>المرتجع</th>
                        <th>الصافي</th>
                        <th>الإجراء</th>
                        <th title="«المستخدم بالموقع» من بيان المستودع — للمقارنة بس">المستخدم بالموقع</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td class="num"><a href="<?= Security::e(Helpers::url('/orders/' . (int)$r['order_id'] . '?tab=materials#warehouse-recon')) ?>"><?= Security::e((string)$r['wo_number']) ?></a></td>
                            <td class="num"><?= Security::e((string)$r['wo_type']) ?></td>
                            <td class="num"><strong><?= Security::e(Helpers::formatMaterialCode((string)$r['code'])) ?></strong></td>
                            <td class="num"><?= Security::e($r['group'] !== '' ? (string)$r['group'] : '—') ?></td>
                            <td style="direction:ltr; text-align:left;"><?= Security::e((string)$r['description']) ?></td>
                            <td><?= Security::e((string)$r['unit']) ?></td>
                            <td class="num"><?= Security::e($fmt($r['issued'])) ?></td>
                            <td class="num"><?= Security::e($fmt($r['exec'])) ?></td>
                            <td class="num"><?= Security::e($fmt($r['returned'])) ?></td>
                            <td class="num"><?= Security::e($fmt($r['net'])) ?></td>
                            <td>
                                <span class="badge <?= Security::e($badge[$r['status']]) ?>"><?= Security::e(WarehouseReconciliation::STATUS_LABELS[$r['status']]) ?><?= $r['quantity'] !== null && $r['status'] !== 'balanced' ? ' ' . Security::e($fmt($r['quantity'])) : '' ?></span>
                                <?php if ($r['reasons'] !== []): ?>
                                    <div class="form-hint" style="margin-top:0.2rem;"><?= Security::e(implode(' · ', $r['reasons'])) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="num" style="color:#64748B;"><?= Security::e($fmt($r['used_site'])) ?><?php if ($r['notes'] !== []): ?><div class="form-hint"><?= Security::e(implode(' · ', $r['notes'])) ?></div><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
