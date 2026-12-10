<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/**
 * «الموقف الرسمي (SEC / أولاب)» of the order (owner 2026-12-09), shown as the SEC part of the order header (owner
 * 2026-12-10, spec §6.1: one place per fact, empty «—» / 0 fields hidden, ~2 lines). Display only: every value comes
 * from OlapRepository::forOrder (public/index.php → $olapOfficial); nothing here is stored or computed — the certificate ↔
 * MI PRO difference is OlapRepository::compareWithEngine ($olapOfficial['engine_compare'], review LOW 6), «—» when there is
 * no certificate.
 * The MI PRO contractor total itself is NOT repeated here: it is the header total (data-hdr-num="contractor").
 *
 * @var array<string, mixed>|null $olapOfficial
 */
$oo = is_array($olapOfficial ?? null) ? $olapOfficial : null;
if ($oo === null) {
    return;
}
$ooText = static fn(?string $v): string => $v === null || trim($v) === '' ? '' : trim($v);
$ooHasCert = $oo['found'] && $oo['certificate_amount'] !== null && $oo['certificate_amount'] > 0;
$ooOthers = array_map(static fn(array $j): string => $j['wo_type'] . ($j['status'] !== null ? ' (' . $j['status'] . ')' : ''), $oo['other_jobs'] ?? []);
// OLAP amount next to the MI PRO total: the certificate (labour cost, profile §2) when issued, else OLAP's ESTIMATE
$ooAmount = $oo['found'] ? ($ooHasCert ? (float)$oo['certificate_amount'] : ($oo['labor_cost'] !== null && $oo['labor_cost'] > 0 ? (float)$oo['labor_cost'] : null)) : null;
$ooCmp = is_array($oo['engine_compare'] ?? null) ? $oo['engine_compare'] : null; // OlapRepository::compareWithEngine (certificate only)
$ooStage = is_array($oo['stage'] ?? null) ? $oo['stage'] : ['label' => null, 'date' => null];
$ooSrcTip = trim($ooText($oo['amount_source'] ?? null) . ($ooText($oo['imported_at'] ?? null) !== '' ? ' · مستورد ' . $oo['imported_at'] : '')
    . ($ooOthers !== [] ? ' · أنواع تانية بنفس الرقم: ' . implode('، ', $ooOthers) : ''));
// batch 28b (owner 2026-12-10): the employee sees «من تقرير أولاب الرسمي»; the file names, sha256 and import stamp go to
// «تفاصيل فنية» (owner / developer). The OLAP comparison is ONE line «أجور أولاب … · الفرق …%»: with no certificate the
// difference is the MI PRO total against OLAP's labour estimate (display only — the certificate difference stays
// OlapRepository::compareWithEngine, data-olap-diff).
$ooEngineTotal = isset($oo['engine_total']) && $oo['engine_total'] !== null ? (float)$oo['engine_total'] : null;
$ooEstPct = (!$ooHasCert && $ooAmount !== null && $ooAmount > 0 && $ooEngineTotal !== null && $ooEngineTotal > 0)
    ? ($ooEngineTotal - $ooAmount) / $ooAmount * 100 : null;
?>
<div class="oh-sec no-print" data-olap-official role="group" aria-label="الموقف الرسمي (SEC / أولاب)">
    <?php if (!$oo['found']): ?>
        <span class="oh-chip oh-chip-muted" data-olap-missing title="الموقف الرسمي (SEC / أولاب)">SEC: لا يوجد في أولاب أمر بنفس الرقم <span class="num"><?= Security::e($oo['wo_number']) ?></span> والنوع <span class="num"><?= Security::e($oo['wo_type']) ?></span><?php if ($ooOthers !== []): ?> · أنواع الرقم ده في أولاب: <span class="num"><?= Security::e(implode('، ', $ooOthers)) ?></span><?php endif; ?></span>
    <?php else: ?>
        <details class="oh-pop-wrap">
            <summary class="oh-chip <?= $oo['certified'] ? 'oh-chip-ok' : 'oh-chip-info' ?>" title="الموقف الرسمي (SEC / أولاب) — اضغط للتفاصيل">
                SEC: <span data-olap-status><?= Security::e($ooText($oo['status']) !== '' ? $oo['status'] : 'بدون موقف') ?></span><?php if ($ooStage['date'] !== null): ?> · <span class="num" title="<?= Security::e((string)$ooStage['label']) ?>"><?= Security::e($ooStage['date']) ?></span><?php endif; ?>
                <?php if ($oo['certified']): ?> · <span>معتمد بشهادة — خارج طابور المقايسات</span><?php endif; ?>
            </summary>
            <div class="oh-pop" role="dialog" aria-label="تفاصيل الموقف الرسمي">
                <?php if ($ooText($oo['last_action']) !== ''): ?>
                    <p class="oh-pop-line">آخر إجراء: <strong data-olap-last><?= Security::e($oo['last_action']) ?></strong><?php if ($oo['last_action_at'] !== null): ?> <span class="num">(<?= Security::e($oo['last_action_at']) ?>)</span><?php endif; ?><?php if ($ooText($oo['current_party'] ?? null) !== ''): ?> · عند: <?= Security::e($oo['current_party']) ?><?php endif; ?></p>
                <?php endif; ?>
                <?php if (($oo['steps'] ?? []) !== []): ?>
                    <ol class="olap-timeline" aria-label="تواريخ الإجراءات">
                        <?php foreach ($oo['steps'] as $st): ?>
                            <?php if ($st['days_from_prev'] !== null): ?>
                                <li class="olap-gap<?= $st['in_order'] ? '' : ' is-out-of-order' ?>" aria-hidden="true"><span class="num" dir="ltr"><?= Security::e(($st['days_from_prev'] > 0 ? '+' : '') . $st['days_from_prev']) ?></span> يوم</li>
                            <?php endif; ?>
                            <li class="olap-step" data-olap-step="<?= Security::e($st['key']) ?>" title="<?= Security::e('«' . $st['header'] . '» — ' . Helpers::sourceName((string)$st['source'])) ?>">
                                <span class="olap-step-label"><?= Security::e($st['label']) ?></span>
                                <span class="olap-step-date num"><?= Security::e($st['date']) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endif; ?>
                <p class="oh-pop-line form-hint">المصدر: تقرير أولاب الرسمي<?php if ($ooOthers !== []): ?> · أنواع تانية بنفس الرقم: <span class="num"><?= Security::e(implode('، ', $ooOthers)) ?></span><?php endif; ?></p>
                <?= Helpers::techDetails(['المصدر' => $ooSrcTip, 'مصادر التواريخ' => array_values(array_unique(array_map(static fn(array $st): string => (string)$st['source'], $oo['steps'] ?? [])))]) ?>
            </div>
        </details>

        <?php if ($ooAmount !== null): ?>
            <span class="oh-fact">
                <?php if ($ooHasCert): ?>
                    أجور الشهادة (أولاب) <strong class="num" data-olap-cert><?= Security::e(number_format($ooAmount, 2)) ?></strong>
                <?php else: ?>
                    <span title="تكلفة الأجور التقديرية في أولاب — مش شهادة">أجور أولاب</span> <strong class="num" data-olap-estimate><?= Security::e(number_format($ooAmount, 2)) ?></strong>
                <?php endif; ?>
                <?php if ($ooCmp !== null): ?>
                    · <span title="إجمالي المقاول ناقص أجور الشهادة (أولاب)، والنسبة من الشهادة">الفرق</span>
                    <strong class="num oh-diff<?= abs((float)$ooCmp['pct']) > 30 ? ' is-amber' : '' ?>" dir="ltr" data-olap-diff><?= Security::e(number_format((float)$ooCmp['diff'], 2)) ?> (<?= Security::e(number_format((float)$ooCmp['pct'], 2)) ?>%)</strong>
                <?php elseif ($ooEstPct !== null): ?>
                    · <span title="إجمالي المقاول مقارنة بأجور أولاب التقديرية (مش شهادة)">الفرق</span>
                    <strong class="num oh-diff<?= abs($ooEstPct) > 30 ? ' is-amber' : '' ?>" dir="ltr" data-olap-diff-estimate><?= Security::e(number_format($ooEstPct, 0)) ?>%</strong>
                <?php else: ?>
                    · الفرق <strong data-olap-diff>—</strong>
                <?php endif; ?>
            </span>
        <?php endif; ?>
        <?php if ($ooText($oo['extract_no']) !== '' || $oo['extract_date'] !== null): ?>
            <span class="oh-fact">المستخلص <strong data-olap-extract><?= Security::e(trim(($ooText($oo['extract_no']) !== '' ? 'رقم ' . $oo['extract_no'] : '') . ($oo['extract_date'] !== null ? ' بتاريخ ' . $oo['extract_date'] : ''))) ?></strong></span>
        <?php endif; ?>
        <?php if ($oo['penalty_amount'] !== null && $oo['penalty_amount'] > 0): ?>
            <span class="oh-fact oh-warn">الغرامة <strong class="num" data-olap-penalty><?= Security::e(number_format((float)$oo['penalty_amount'], 2)) ?><?php if ($oo['penalty_pct'] !== null): ?> · <?= Security::e(rtrim(rtrim(number_format($oo['penalty_pct'], 3), '0'), '.')) ?>%<?php endif; ?></strong></span>
        <?php endif; ?>
        <?php if ($oo['delay_days'] !== null && $oo['delay_days'] > 0): ?>
            <span class="oh-fact oh-warn">تأخير <strong class="num" data-olap-delay><?= Security::e((string)$oo['delay_days']) ?></strong> يوم</span>
        <?php endif; ?>
    <?php endif; ?>
</div>
