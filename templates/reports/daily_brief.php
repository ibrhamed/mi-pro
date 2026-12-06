<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/** @var array<string, mixed> $brief */

$pipeline = (array)($brief['pipeline'] ?? []);
$overdue  = (array)($brief['overdue_orders'] ?? []);
$critical = (array)($brief['critical_orders'] ?? []);
$watched  = (array)($brief['watched_folders'] ?? []);
?>

<div class="page-header">
    <div>
        <h1 class="page-title">التقرير اليومي التنفيذي — موجز MI PRO</h1>
        <p class="page-desc">توليد لحظي لأعلى الأولويات المالية، الأوامر المتأخرة (> 60 يوماً)، والتنبيهات الحرجة قبل التسليم · آخر تحديث: <span class="num"><?= Security::e((string)($brief['generated_at'] ?? date('Y-m-d H:i'))) ?></span></p>
    </div>
    <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
        <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/orders')) ?>">← سجل الأوامر</a>
        <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/dashboard/export.xlsx')) ?>">تصدير Excel</a>
        <button type="button" class="btn btn-primary" onclick="window.print()">طباعة / حفظ PDF</button>
    </div>
</div>

<section class="stats-grid" aria-label="ملخص اليوم التنفيذي">
    <div class="stat-card">
        <span class="stat-label">إجمالي أوامر العمل</span>
        <span class="stat-value num"><?= Security::e((int)($pipeline['total_orders'] ?? 0)) ?></span>
    </div>
    <div class="stat-card">
        <span class="stat-label">قيمة محفظة الأعمال (ر.س)</span>
        <span class="stat-value num"><?= Security::e(number_format((float)($pipeline['total_value'] ?? 0), 2)) ?></span>
    </div>
    <div class="stat-card">
        <span class="stat-label">أوامر حرجة / متأخرة</span>
        <span class="stat-value num" style="color:var(--danger-text);"><?= Security::e((int)($pipeline['alert_orders'] ?? 0)) ?></span>
    </div>
    <div class="stat-card">
        <span class="stat-label">نسبة الانتظام</span>
        <span class="stat-value num" style="color:var(--brand);"><?= Security::e((int)($pipeline['on_track_pct'] ?? 100)) ?>%</span>
    </div>
</section>

<section class="card" style="margin-bottom:1.15rem;">
    <div class="card-header">
        <h2 class="card-title">أعلى الأوامر المسعّرة ذات التنبيهات المفتوحة (<?= Security::e(count($critical)) ?>)</h2>
        <span class="form-hint">مرتبة بالأخطاء الحرجة والأثر المالي لمعالجتها قبل التسليم لإجراء 155</span>
    </div>
    <?php if ($critical === []): ?>
        <div class="card-body"><div class="alert alert-success">لا توجد أوامر مسعّرة متعثرة بأخطاء حالياً.</div></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>أمر العمل</th>
                        <th>النوع</th>
                        <th>الموقع</th>
                        <th>قيمة المقاول (ر.س)</th>
                        <th>أخطاء / تنبيهات</th>
                        <th>القواعد المفتوحة</th>
                        <th>الجاهزية</th>
                        <th>إجراء</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($critical as $c): ?>
                        <tr>
                            <td><a class="wo-link num" href="<?= Security::e(Helpers::url('/orders/' . (int)$c['id'] . '?tab=review')) ?>"><?= Security::e((string)$c['wo_number']) ?></a></td>
                            <td><span class="code"><?= Security::e((string)$c['wo_type']) ?></span></td>
                            <td><?= Security::e((string)($c['location'] ?: '—')) ?></td>
                            <td class="num"><strong><?= Security::e(number_format((float)$c['contractor_total'], 2)) ?></strong></td>
                            <td>
                                <span class="badge <?= (int)$c['err_cnt'] > 0 ? 'badge-error' : 'badge-review' ?> num">
                                    <?= Security::e((int)$c['err_cnt']) ?> خطأ · <?= Security::e((int)$c['warn_cnt']) ?> تنبيه
                                </span>
                            </td>
                            <td><span class="form-hint num"><?= Security::e((string)$c['rules_list']) ?></span></td>
                            <td class="num"><?= Security::e((int)$c['readiness_score']) ?>%</td>
                            <td><a class="btn btn-primary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . (int)$c['id'] . '?tab=review')) ?>">معالجة ←</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="card" style="margin-bottom:1.15rem;">
    <div class="card-header">
        <h2 class="card-title">أوامر تجاوزت مهلة الـ 60 يوماً دون اعتماد نهائي (<?= Security::e(count($overdue)) ?>)</h2>
        <span class="form-hint">تنبيه غرامة التأخير وفق الدليل الإرشادي §17</span>
    </div>
    <?php if ($overdue === []): ?>
        <div class="card-body"><div class="alert alert-success">لا توجد أوامر متأخرة تتجاوز 60 يوماً حالياً.</div></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>أمر العمل</th>
                        <th>النوع</th>
                        <th>تاريخ الإسناد</th>
                        <th>الأيام المنقضية</th>
                        <th>القيمة (ر.س)</th>
                        <th>إجراء</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($overdue as $ov): ?>
                        <tr>
                            <td><a class="wo-link num" href="<?= Security::e(Helpers::url('/orders/' . (int)$ov['id'] . '?tab=review')) ?>"><?= Security::e((string)$ov['wo_number']) ?></a></td>
                            <td><span class="code"><?= Security::e((string)$ov['wo_type']) ?></span></td>
                            <td class="num"><?= Security::e((string)$ov['delivery_date']) ?></td>
                            <td><span class="badge badge-error num"><?= Security::e((int)$ov['days_elapsed']) ?> يوماً</span></td>
                            <td class="num"><strong><?= Security::e(number_format((float)$ov['contractor_total'], 2)) ?></strong></td>
                            <td><a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . (int)$ov['id'] . '/export/form155')) ?>" target="_blank" rel="noopener">نموذج 155 ↗</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="card">
    <div class="card-body" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.75rem;">
        <div>
            <strong>مجلدات المعاملات المراقبة محلياً (`لتجهيز المعاملات`):</strong>
            <span class="form-hint num"><?= $watched !== [] ? Security::e(implode(' · ', $watched)) : '—' ?></span>
        </div>
        <span class="badge badge-approved">مهمة التقرير اليومي المجدولة: 07:30 صباحاً (MI-PRO-DailyBrief)</span>
    </div>
</section>
