<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;
use MiPro\WarehouseReconciliation;

/**
 * «موازنة المستودع» of one order (board item 5, 2026-12-11): الصافي = المصروف (بيان المستودع) − المنفّذ (الحصر) − المرتجع
 * (بيان المستودع) ← مطلوب صرفه / مطلوب إرجاعه / متوازن / معلّق + السبب. Read-only (WarehouseReconciliation::forOrder).
 *
 * @var array<int, array<string, mixed>> $materials  withMaterialExec rows
 * @var array<int, array<string, mixed>> $ocrResults the order's OCR rows
 */
$whRows = WarehouseReconciliation::forOrder($materials ?? [], $ocrResults ?? []);
$whCounts = WarehouseReconciliation::counts($whRows);
$whEstimates = WarehouseReconciliation::returnEstimates($returnMatSuggestions ?? [], $ocrResults ?? []); // S-12, only with no statement
$whBadge = ['issue' => 'badge-review', 'return' => 'badge-approved', 'balanced' => 'badge-neutral', 'pending' => 'badge-error'];
$whFmt = static fn(?float $v): string => $v === null ? '—' : number_format($v, 2);
?>
<details class="sub-card no-print" id="warehouse-recon" style="margin-top:0.85rem;"<?= $whCounts['issue'] + $whCounts['return'] > 0 || $whEstimates !== [] ? ' open' : '' ?>>
    <summary style="cursor:pointer; font-weight:700; color:var(--brand);">
        موازنة المستودع —
        <?php foreach (WarehouseReconciliation::STATUS_LABELS as $k => $lbl): ?>
            <span class="badge <?= Security::e($whBadge[$k]) ?>"><?= Security::e($lbl) ?> <?= Security::e((string)$whCounts[$k]) ?></span>
        <?php endforeach; ?>
        <?php if ($whEstimates !== []): ?><span class="badge badge-review">تقدير مبدئي <?= Security::e((string)count($whEstimates)) ?></span><?php endif; ?>
    </summary>
    <?php if ($whRows === []): ?>
        <p class="form-hint" style="margin:0.6rem 0 0;">مفيش مواد على الأمر ولا بيان مستودع.</p>
    <?php else: ?>
        <div class="table-wrap" style="margin-top:0.6rem;">
            <table class="table">
                <thead>
                    <tr>
                        <th>كود المادة</th>
                        <th>المجموعة</th>
                        <th>الوصف</th>
                        <th>الوحدة</th>
                        <th title="«المصروف من الكهرباء» من بيان المستودع">المصروف</th>
                        <th title="الكمية المنفّذة من الحصر">المنفّذ</th>
                        <th title="«الرجيع» من بيان المستودع">المرتجع</th>
                        <th title="الصافي = المصروف − المنفّذ − المرتجع">الصافي</th>
                        <th>الإجراء</th>
                        <th title="«المستخدم بالموقع» من بيان المستودع — للمقارنة بس">المستخدم بالموقع</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($whRows as $r): ?>
                        <tr>
                            <td class="num"><strong><?= Security::e(Helpers::formatMaterialCode($r['code'])) ?></strong></td>
                            <td class="num"><?= Security::e($r['group'] !== '' ? $r['group'] : '—') ?></td>
                            <td style="direction:ltr; text-align:left;"><?= Security::e($r['description']) ?></td>
                            <td><?= Security::e($r['unit']) ?></td>
                            <td class="num"><?= Security::e($whFmt($r['issued'])) ?></td>
                            <td class="num"><?= Security::e($whFmt($r['exec'])) ?></td>
                            <td class="num"><?= Security::e($whFmt($r['returned'])) ?></td>
                            <td class="num"><?= Security::e($whFmt($r['net'])) ?></td>
                            <td>
                                <span class="badge <?= Security::e($whBadge[$r['status']]) ?>"><?= Security::e(WarehouseReconciliation::STATUS_LABELS[$r['status']]) ?><?= $r['quantity'] !== null && $r['status'] !== 'balanced' ? ' ' . Security::e($whFmt($r['quantity'])) : '' ?></span>
                                <?php if ($r['reasons'] !== []): ?>
                                    <div class="form-hint" style="margin-top:0.2rem;"><?= Security::e(implode(' · ', $r['reasons'])) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="num" style="color:#64748B;"><?= Security::e($whFmt($r['used_site'])) ?><?php if ($r['notes'] !== []): ?><div class="form-hint"><?= Security::e(implode(' · ', $r['notes'])) ?></div><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="form-hint" style="margin:0.3rem 0 0; font-size:0.72rem;">
            الصافي = المصروف (بيان المستودع) − المنفّذ (الحصر) − المرتجع (بيان المستودع). سالب = مطلوب صرفه، موجب = مطلوب إرجاعه. كشف طلبات للمستودع، مش حركة صرف. «المستخدم بالموقع» للمقارنة بس.
            · <a href="<?= Security::e(Helpers::url('/warehouse')) ?>">موازنة كل الأوامر</a>
        </p>
    <?php endif; ?>
    <?php if ($whEstimates !== []): ?>
        <div style="margin-top:0.75rem; border-right:4px solid #d97706; padding-right:0.6rem;">
            <h3 class="card-title" style="margin-bottom:0.35rem; color:#92400e;">تقدير مبدئي (مفيش بيان مستودع) — مرتجع مقترح (<?= Security::e((string)count($whEstimates)) ?>)</h3>
            <p class="form-hint" style="margin:0 0 0.5rem;">المصروف أو المخطط أكبر من المنفّذ في بيان الأعمال ومفيش مرتجع متسجّل. ده تقدير لحد ما بيان المستودع يترفق؛ ساعتها الموازنة فوق هي اللي بتحدد المرتجع والتقدير ده بيختفي.</p>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>كود المادة</th><th>الوصف</th><th>المصروف</th><th>المنفذ</th><th>المرتجع المقترح</th><th>السبب</th></tr></thead>
                    <tbody>
                        <?php foreach ($whEstimates as $retS): ?>
                            <tr>
                                <td><span class="code"><?= Security::e(Helpers::formatMaterialCode((string)$retS['material_code'])) ?></span></td>
                                <td><?= Security::e(\MiPro\MaterialCatalog::descriptionOf($retS)) ?></td>
                                <td class="num"><?= Security::e((string)$retS['disbursed_qty']) ?></td>
                                <td class="num"><?= Security::e((string)$retS['executed_qty']) ?></td>
                                <td class="num"><strong><?= Security::e((string)$retS['suggested_return_qty']) ?></strong></td>
                                <td class="form-hint"><?= Security::e((string)$retS['reason']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</details>
