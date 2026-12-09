<?php
declare(strict_types=1);

use MiPro\Security;

/**
 * «الموقف الرسمي (SEC / أولاب)» card of the order page (owner 2026-12-09). Display only: every value comes from
 * OlapRepository::forOrder (public/index.php → $olapOfficial); nothing here is computed or stored. A missing value
 * shows «—», never a guess.
 *
 * @var array<string, mixed>|null $olapOfficial
 */
$oo = is_array($olapOfficial ?? null) ? $olapOfficial : null;
if ($oo === null) {
    return;
}
$ooMoney = static fn(?float $v): string => $v === null ? '—' : number_format($v, 2) . ' ر.س';
$ooText = static fn(?string $v): string => $v === null || trim($v) === '' ? '—' : $v;
$ooHasCert = $oo['found'] && $oo['certificate_amount'] !== null && $oo['certificate_amount'] > 0;
$ooOthers = array_map(static fn(array $j): string => $j['wo_type'] . ($j['status'] !== null ? ' (' . $j['status'] . ')' : ''), $oo['other_jobs'] ?? []);
?>
<section class="card olap-official no-print" data-olap-official aria-label="الموقف الرسمي (SEC / أولاب)">
    <div class="olap-official-head">
        <strong>الموقف الرسمي (SEC / أولاب)</strong>
        <?php if ($oo['found']): ?>
            <span class="badge <?= $oo['certified'] ? 'badge-approved' : 'badge-neutral' ?>" data-olap-status><?= Security::e($ooText($oo['status'])) ?></span>
            <?php if ($oo['certified']): ?><span class="badge badge-approved">معتمد بشهادة — خارج طابور المقايسات</span><?php endif; ?>
        <?php endif; ?>
    </div>

    <?php if (!$oo['found']): ?>
        <p class="form-hint" data-olap-missing>لا يوجد في أولاب أمر بنفس الرقم <span class="num"><?= Security::e($oo['wo_number']) ?></span> والنوع <span class="num"><?= Security::e($oo['wo_type']) ?></span>.<?php if ($ooOthers !== []): ?> أنواع الرقم ده في أولاب: <span class="num"><?= Security::e(implode('، ', $ooOthers)) ?></span>.<?php endif; ?></p>
    <?php else: ?>
        <div class="olap-official-facts">
            <?php if ($ooHasCert): // the certificate amount IS the labour cost (أجور) of the job (profile §2) ?>
                <div><span class="form-hint">أجور الشهادة (أولاب) — مبلغ شهادة الإنجاز</span><strong class="num" data-olap-cert><?= Security::e($ooMoney($oo['certificate_amount'])) ?></strong></div>
            <?php else: // no certificate yet: OLAP's labour cost is an ESTIMATE, never shown as a certificate ?>
                <div><span class="form-hint">تكلفة الأجور التقديرية (أولاب) — مش شهادة</span><strong class="num" data-olap-estimate><?= Security::e($ooMoney($oo['labor_cost'])) ?></strong></div>
            <?php endif; ?>
            <div><span class="form-hint">إجمالي المقاول في MI PRO</span><strong class="num" data-olap-engine><?= Security::e($ooMoney($oo['engine_total'])) ?></strong></div>
            <div><span class="form-hint">أجور الشهادة (أولاب) ↔ إجمالي المقاول في MI PRO (الفرق والنسبة)</span>
                <?php if ($oo['engine_compare'] !== null): ?>
                    <strong class="num" dir="ltr" data-olap-diff><?= Security::e(number_format($oo['engine_compare']['diff'], 2)) ?> (<?= Security::e(number_format($oo['engine_compare']['pct'], 2)) ?>%)</strong>
                <?php else: ?>
                    <strong data-olap-diff>—</strong>
                <?php endif; ?>
            </div>
            <div><span class="form-hint">المستخلص</span><strong class="num" data-olap-extract><?= Security::e($ooText($oo['extract_no'])) ?> · <?= Security::e($ooText($oo['extract_date'])) ?></strong></div>
            <div><span class="form-hint">الغرامة</span><strong class="num" data-olap-penalty><?= Security::e($ooMoney($oo['penalty_amount'])) ?><?php if ($oo['penalty_pct'] !== null): ?> · <?= Security::e(rtrim(rtrim(number_format($oo['penalty_pct'], 3), '0'), '.')) ?>%<?php endif; ?></strong></div>
            <div><span class="form-hint">أيام التأخير</span><strong class="num" data-olap-delay><?= Security::e($oo['delay_days'] !== null ? (string)$oo['delay_days'] : '—') ?></strong></div>
            <div><span class="form-hint">آخر إجراء</span><strong data-olap-last><?= Security::e($ooText($oo['last_action'])) ?><?php if ($oo['last_action_at'] !== null): ?> <span class="num">(<?= Security::e($oo['last_action_at']) ?>)</span><?php endif; ?></strong></div>
        </div>

        <?php if ($oo['steps'] === []): ?>
            <p class="form-hint">مفيش تواريخ إجراءات في أولاب.</p>
        <?php else: ?>
            <ol class="olap-timeline" aria-label="تواريخ الإجراءات">
                <?php foreach ($oo['steps'] as $st): ?>
                    <?php if ($st['days_from_prev'] !== null): ?>
                        <li class="olap-gap<?= $st['in_order'] ? '' : ' is-out-of-order' ?>" aria-hidden="true"><span class="num" dir="ltr"><?= Security::e(($st['days_from_prev'] > 0 ? '+' : '') . $st['days_from_prev']) ?></span> يوم</li>
                    <?php endif; ?>
                    <li class="olap-step" data-olap-step="<?= Security::e($st['key']) ?>" title="<?= Security::e('«' . $st['header'] . '» — المصدر: ' . $st['source']) ?>">
                        <span class="olap-step-label"><?= Security::e($st['label']) ?></span>
                        <span class="olap-step-date num"><?= Security::e($st['date']) ?></span>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>

        <p class="form-hint olap-official-src">المصدر: <?= Security::e($oo['amount_source']) ?> · مستورد <span class="num"><?= Security::e($ooText($oo['imported_at'])) ?></span><?php if ($ooOthers !== []): ?> · أنواع تانية بنفس الرقم: <span class="num"><?= Security::e(implode('، ', $ooOthers)) ?></span><?php endif; ?></p>
    <?php endif; ?>
</section>
