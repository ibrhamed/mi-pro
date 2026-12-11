<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\LifecycleRepository;
use MiPro\Security;

/** @var array<string, mixed> $summary */
/** @var array<int, array<string, mixed>> $exceptions */
/** @var array<int, array<string, mixed>> $pipeline */
/** @var list<array{engine:string, leader:string, count:int}> $engineStages ContractsHubRepository::engineStages() (batch 35) */
?>

<div class="page-header">
    <div>
        <h1 class="page-title">لوحة التحكم التنفيذية والمدفوعات</h1>
        <p class="page-desc">متابعة المحفظة الكاملة: المقايسات، الاستثناءات الحرجة، الشهادات، المستخلصات، والتحصيل في شاشة واحدة</p>
    </div>
    <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
        <a class="btn btn-primary" href="<?= Security::e(Helpers::url('/reports/daily-brief')) ?>">التقرير اليومي التنفيذي ⚡</a>
        <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/dashboard/export.xlsx')) ?>">تصدير تقرير المحفظة (Excel)</a>
        <?php // «سجل أوامر العمل» moved to the sidebar ?>
    </div>
</div>

<!-- Portfolio Operational KPIs -->
<section class="stats-grid">
    <div class="stat-card">
        <span class="stat-label">إجمالي أوامر العمل</span>
        <span class="stat-value num"><?= Security::e($summary['total_orders']) ?></span>
        <span class="form-hint">مراجعة: <?= Security::e($summary['review_count']) ?> · جاهزة: <?= Security::e($summary['ready_count']) ?> · معتمدة: <?= Security::e($summary['approved_count']) ?></span>
    </div>
    <div class="stat-card">
        <span class="stat-label">إجمالي المقايسات — مقاول (ر.س)</span>
        <span class="stat-value num"><?= Security::e(number_format((float)$summary['contractor_subtotal'], 2)) ?></span>
        <span class="form-hint">شامل الضريبة (بنسبة كل أمر): <strong class="num"><?= Security::e(number_format((float)$summary['contractor_grand_vat'], 2)) ?></strong></span>
    </div>
    <div class="stat-card">
        <span class="stat-label">إجمالي المحصّل فعلياً (ر.س)</span>
        <span class="stat-value num" style="color:var(--brand);"><?= Security::e(number_format((float)$summary['collected_total'], 2)) ?></span>
        <span class="form-hint">المتبقي قيد التحصيل: <strong class="num"><?= Security::e(number_format((float)$summary['outstanding_total'], 2)) ?></strong></span>
    </div>
    <div class="stat-card">
        <span class="stat-label">الأخطاء الحرجة</span>
        <span class="stat-value num" style="color:<?= ($summary['blocking_errors'] > 0) ? 'var(--danger-text)' : 'var(--brand)' ?>;">
            <?= Security::e($summary['blocking_errors']) ?>
        </span>
        <span class="form-hint">متوسط الجاهزية: <strong class="num"><?= Security::e($summary['avg_readiness']) ?>%</strong> · مرفقات: <?= Security::e($summary['total_docs']) ?></span>
    </div>
</section>

<!-- Financial Pipeline: Certificates -> Extracts -> Collection -->
<section class="card">
    <div class="card-header" style="flex-wrap:wrap; gap:0.65rem;">
        <div>
            <h2 class="card-title">متابعة الشهادات والمستخلصات والتحصيل (<?= Security::e(count($pipeline)) ?>)</h2>
            <span class="form-hint">إجمالي الشهادات: <strong class="num"><?= Security::e(Helpers::formatMoney($summary['certified_total'])) ?></strong> · إجمالي الاستشاري: <strong class="num"><?= Security::e(Helpers::formatMoney($summary['consultant_subtotal'])) ?></strong></span>
        </div>
        <?php if (\MiPro\Auth::can('lifecycle.edit')): ?>
            <details>
                <summary class="btn btn-secondary btn-sm" style="cursor:pointer; list-style:none;"><?= Helpers::icon('intake') ?> <span>استيراد ملف التحصيل (SEC Excel/CSV)</span></summary>
                <form method="post" action="<?= Security::e(Helpers::url('/collections/import')) ?>" enctype="multipart/form-data" style="margin-top:0.55rem; padding:0.7rem; border:1px solid var(--border); border-radius:10px; background:var(--surface-muted); display:flex; gap:0.5rem; align-items:center; flex-wrap:wrap;">
                    <?= Security::csrfField() ?>
                    <input type="file" name="collections_file" accept=".xlsx,.csv" required>
                    <button type="submit" class="btn btn-primary btn-sm">استيراد ومطابقة الأوامر</button>
                    <span class="form-hint" style="width:100%;">يكشف تعارضات المبالغ قبل الاستبدال، ويشترط وجود عمود مرجع سند الدفع الرسمي من SEC لتسجيل التحصيل.</span>
                </form>
            </details>
        <?php endif; ?>
    </div>

    <?php if ($pipeline === []): ?>
        <div class="empty-state">
            <h3>لا توجد مقايسات مسعّرة أو شهادات بعد</h3>
            <p>افتح أي أمر عمل وأضف بنود المقايسة أو سجّل الشهادة والمستخلص لتظهر هنا فوراً.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>رقم الأمر</th>
                        <th>العقد / السنة</th>
                        <th>حالة الأمر</th>
                        <th>إجمالي المقاول</th>
                        <th>الشهادة</th>
                        <th>المستخلص</th>
                        <th>الصافي شامل الضريبة</th>
                        <th>المحصّل</th>
                        <th>حالة التحصيل</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pipeline as $row): ?>
                        <?php $sMeta = Helpers::statusMeta((string)$row['status']); ?>
                        <tr>
                            <td>
                                <a class="wo-link num" href="<?= Security::e(Helpers::url('/orders/' . (int)$row['id'] . '?tab=log')) ?>">
                                    <?= Security::e((string)$row['wo_number']) ?>
                                </a>
                            </td>
                            <td class="num"><?= Security::e((string)($row['contract_no'] ?: '—')) ?> · <span class="code"><?= Security::e($row['price_year'] !== null ? (string)(int)$row['price_year'] : 'غير محددة') ?></span></td>
                            <td><span class="badge <?= Security::e($sMeta['class']) ?>"><?= Security::e($sMeta['label']) ?></span></td>
                            <td class="num"><strong><?= Security::e(number_format((float)$row['contractor_total'], 2)) ?></strong></td>
                            <td class="num"><?= Security::e((string)($row['certificate_no'] ?: '—')) ?></td>
                            <td class="num"><?= Security::e((string)($row['extract_no'] ?: '—')) ?></td>
                            <td class="num"><?= $row['net_payable'] !== null ? Security::e(number_format((float)$row['net_payable'], 2)) : '—' ?></td>
                            <td class="num"><?= $row['collected_amount'] !== null ? Security::e(number_format((float)$row['collected_amount'], 2)) : '—' ?></td>
                            <td><span class="badge badge-neutral"><?= Security::e(LifecycleRepository::statusLabel((string)$row['collection_status'])) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php // batch 35 (spec §5.4): the 23-stage closure matrix — the same card as /contracts?tab=calc, read only, in no counter
require __DIR__ . '/../partials/engine_stages_card.php'; ?>

<!-- Open Blocking Exceptions & Unverified Items Queue -->
<details class="card" id="dash-exceptions">
    <summary class="card-header" style="cursor:pointer;">
        <h2 class="card-title" style="display:inline;">الاستثناءات الحرجة والأوامر التي تتطلب تدخلاً (<?= Security::e(count($exceptions)) ?>)</h2>
        <span class="form-hint">— نفس موانع <a href="<?= Security::e(Helpers::url('/today')) ?>">«عملي اليوم»</a> لكن لكل أمر (أخطاء · غير مؤكد · أبرز تنبيه)</span>
    </summary>

    <?php if ($exceptions === []): ?>
        <div class="empty-state">
            <h3>لا توجد استثناءات حرجة مفتوحة</h3>
            <p>جميع الأوامر خالية من الأخطاء المانعة للاعتماد.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>رقم الأمر</th>
                        <th>النوع</th>
                        <th>الموقع</th>
                        <th>الجاهزية</th>
                        <th>أخطاء حرجة</th>
                        <th>بنود غير مؤكدة</th>
                        <th>أبرز تنبيه</th>
                        <th>إجراء</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($exceptions as $ex): ?>
                        <tr>
                            <td><a class="wo-link num" href="<?= Security::e(Helpers::url('/orders/' . (int)$ex['id'] . '?tab=review')) ?>"><?= Security::e((string)$ex['wo_number']) ?></a></td>
                            <td><span class="code"><?= Security::e((string)$ex['wo_type']) ?></span></td>
                            <td><?= Security::e((string)($ex['location'] ?: '—')) ?></td>
                            <td class="num"><?= Security::e((int)$ex['readiness_score']) ?>%</td>
                            <td class="num"><span class="badge badge-error"><?= Security::e((int)$ex['err_count']) ?></span></td>
                            <td class="num"><?= Security::e((int)$ex['unverified_count']) ?></td>
                            <td><?= Security::e((string)($ex['top_warning'] ?: '—')) ?></td>
                            <td><a class="action-link" href="<?= Security::e(Helpers::url('/orders/' . (int)$ex['id'] . '?tab=review')) ?>">افتح ←</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</details>
