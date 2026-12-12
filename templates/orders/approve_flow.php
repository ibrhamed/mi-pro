<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\Helpers;
use MiPro\RadarService;
use MiPro\Security;

/**
 * «الاعتماد» (GET /orders/{id}/approve-flow): the 7 steps of one order. Display only — every value comes from
 * ApproveFlowService::build() (the same services as the order tabs); every form posts to an EXISTING route (upload,
 * decisions, approve, stage log). No arithmetic here (tests: Suite BH static scan).
 *
 * @var array<string, mixed> $flow
 */
$activeTab = 'flow';
require __DIR__ . '/../radar/partials/shell_open.php';
$val = static fn(?string $text): string => RadarService::valueHtml($text);
$txt = static fn(?string $text): string => RadarService::valueHtml($text, false);
$order = $flow['order'];
$orderId = (int)$flow['order_id'];
$steps = $flow['steps'];
$stateTag = ['done' => ['تم', 'green'], 'current' => ['الخطوة الحالية', 'teal'], 'todo' => ['لسه', 'muted']];
?>
<header>
    <div class="mp-crumb">
        <span class="mp-logo"><?= Security::e(Helpers::appName()) ?> · مسار الاعتماد</span>
        <span>
            <a href="<?= Security::e(Helpers::url('/radar?pick=' . $orderId)) ?>">الرادار</a> ·
            <a href="<?= Security::e(Helpers::url('/orders/' . $orderId)) ?>">صفحة الأمر</a>
        </span>
    </div>
    <div class="mp-steps" aria-hidden="true">
        <?php foreach ($steps as $s): ?><i class="is-<?= Security::e($s['state']) ?>"></i><?php endforeach; ?>
    </div>
    <div class="mp-crumb">
        <?php if ($flow['current'] !== null): ?>
            <span>الخطوة <?= $val($flow['current_text']) ?> من <?= $val($flow['steps_total_text']) ?>: <?= Security::e($steps[$flow['current']]['title']) ?></span>
        <?php else: ?>
            <span>كل الخطوات اتقفلت</span>
        <?php endif; ?>
        <span class="mp-tag mp-tag--<?= $flow['approved'] ? 'green' : 'amber' ?>"><?= $flow['approved'] ? 'معتمد' : Security::e(\MiPro\ApproveFlowService::DRAFT_LABEL) ?></span>
    </div>
    <h1 class="mp-h1">مسار اعتماد أمر <?= $val((string)$order['wo_number']) ?></h1>
    <p class="mp-sub">سبع خطوات على صفحة واحدة. كل رقم هنا من نفس محرك تبويبات الأمر، والصفحة دي بتعرض وبتسجّل بس.</p>
    <div class="mp-hdr">
        <?php foreach ($flow['header'] as $h): ?>
            <div><span class="mp-lbl"><?= Security::e($h['label']) ?></span><span class="mp-val"><?= RadarService::valueHtml($h['text'], (bool)$h['num']) ?></span></div>
        <?php endforeach; ?>
    </div>
</header>

<div class="mp-flow">
    <?php foreach ($steps as $n => $s): ?>
        <?php [$tagText, $tagTone] = $stateTag[$s['state']]; ?>
        <section class="mp-card mp-step is-<?= Security::e($s['state']) ?><?= in_array($n, [3, 5], true) ? ' mp-step--wide' : '' ?>" id="step-<?= Security::e($n) ?>" data-step="<?= Security::e($n) ?>">
            <div class="mp-step-h">
                <span class="mp-num"><?= $val($s['num_text']) ?></span>
                <h2><?= Security::e($s['title']) ?></h2>
                <span class="mp-tag mp-tag--<?= Security::e($tagTone) ?>"><?= Security::e($tagText) ?></span>
            </div>
            <p class="mp-sub"><?= Security::e($s['sub']) ?></p>

            <?php if ($n === 1): ?>
                <?php foreach ($s['slots'] as $slot): ?>
                    <div class="mp-slot" data-slot="<?= Security::e($slot['key']) ?>">
                        <div class="mp-slot-ic" aria-hidden="true">▤</div>
                        <div style="flex:1;min-width:0;">
                            <div class="mp-row"><span class="mp-val"><?= Security::e($slot['title']) ?></span><span class="mp-tag mp-tag--<?= Security::e($slot['tone']) ?>"><?= Security::e($slot['tag']) ?></span></div>
                            <div class="mp-lbl"><?= Security::e($slot['hint']) ?></div>
                            <?php if ($slot['docs'] !== []): ?>
                                <ul class="mp-files">
                                    <?php foreach ($slot['docs'] as $doc): ?>
                                        <li><a href="<?= Security::e($doc['url']) ?>"><bdi><?= Security::e($doc['name']) ?></bdi></a> · <?= $val($doc['date']) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <?php if ($s['can_upload']): ?>
                                <form method="post" action="<?= Security::e($s['upload_url']) ?>" enctype="multipart/form-data">
                                    <?= Security::csrfField() ?>
                                    <input type="hidden" name="doc_type" value="<?= Security::e($slot['doc_type']) ?>">
                                    <input class="mp-file" type="file" name="document_file" accept="<?= Security::e($slot['accept']) ?>" required aria-label="<?= Security::e($slot['title']) ?>">
                                    <button type="submit" class="mp-btn mp-btn--ghost">ارفع</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
                <div class="mp-blank"><?= Security::e($s['tip']) ?></div>

            <?php elseif ($n === 2): ?>
                <div class="mp-card">
                    <div class="mp-row"><span class="mp-lbl">قارئ المخطط</span><?= $s['reader']['present'] ? '<span class="mp-tag mp-tag--teal">مقروء</span>' : $txt(null) ?></div>
                    <?php if ($s['reader']['present']): ?>
                        <div class="mp-2" style="margin-top:8px;">
                            <div><span class="mp-lbl">مقاطع</span><div class="mp-val"><?= $val($s['reader']['segments']) ?></div></div>
                            <div><span class="mp-lbl">مقاطع فيها شك</span><div class="mp-val"><?= $val($s['reader']['doubt']) ?></div></div>
                            <div><span class="mp-lbl">إجمالي الطول (م)</span><div class="mp-val"><?= $val($s['reader']['length']) ?></div></div>
                        </div>
                        <div class="mp-src"><?= Helpers::canSeeTech() ? 'المصدر: ' . Security::e((string)$s['reader']['source']) : Security::e(Helpers::sourceName((string)$s['reader']['source'])) ?></div>
                    <?php endif; ?>
                </div>
                <div class="mp-scroll" style="margin-top:10px;">
                    <table class="mp-table">
                        <?php $afTech = Helpers::canSeeTech(); // batch 28b: the reader name and its confidence % for the owner / developer only ?>
                        <thead><tr><th>المستند</th><?php if ($afTech): ?><th>القارئ</th><?php endif; ?><th>رقم الأمر المقروء</th><?php if ($afTech): ?><th>الثقة</th><?php endif; ?><th>التاريخ</th></tr></thead>
                        <tbody>
                            <?php if ($s['ocr'] === []): ?><tr><td colspan="<?= $afTech ? 5 : 3 ?>"><?= $txt(null) ?></td></tr><?php endif; ?>
                            <?php foreach ($s['ocr'] as $o): ?>
                                <tr><td><bdi><?= Security::e($o['doc']) ?></bdi></td><?php if ($afTech): ?><td><?= $txt($o['engine']) ?></td><?php endif; ?><td><?= $val($o['wo']) ?></td><?php if ($afTech): ?><td><?= $val($o['conf']) ?></td><?php endif; ?><td><?= $val($o['date']) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

            <?php elseif ($n === 3): ?>
                <div class="mp-2" style="margin-top:8px;">
                    <div class="mp-card" style="margin:0;"><span class="mp-lbl">صفوف الحفريات المحسوبة</span><div class="mp-big"><?= $val($s['trench_count']) ?></div></div>
                    <div class="mp-card" style="margin:0;"><span class="mp-lbl">فروق المخطط · فروق الحصر</span><div class="mp-big"><?= $val($s['diff_count']) ?> · <?= $val($s['qty_diff_count']) ?></div></div>
                </div>
                <div class="mp-scroll" style="margin-top:10px;">
                    <table class="mp-table">
                        <thead><tr><th>البند</th><th>الكود</th><th>المخطط</th><th>المقايسة</th><th>الحالة</th><th>ملاحظة</th></tr></thead>
                        <tbody>
                            <?php if ($s['rows'] === []): ?><tr><td colspan="6"><?= $txt(null) ?> — المخطط ما اتقراش لسه</td></tr><?php endif; ?>
                            <?php foreach ($s['rows'] as $r): ?>
                                <tr>
                                    <td><?= Security::e($r['label']) ?></td><td><?= $val($r['code']) ?></td>
                                    <td><?= $val($r['drawing']) ?></td><td><?= $val($r['boq']) ?></td>
                                    <td><span class="mp-tag mp-tag--<?= Security::e($r['tone']) ?>"><?= Security::e($r['status']) ?></span></td>
                                    <td class="mp-src"><?= Security::e($r['note']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="mp-src">المصدر: قارئ المخطط + بنود المقايسة (DrawingCompare)، وحصر الكميات (detectDiscrepancies).</div>

            <?php elseif ($n === 4): ?>
                <div class="mp-row" style="margin-top:6px;"><span class="mp-lbl">واضح <?= $val($s['clear_count']) ?> · ملتبس <?= $val($s['ambiguous_count']) ?></span></div>
                <?php foreach ($s['clear'] as $c): ?>
                    <div class="mp-card mp-dec mp-dec--clear">
                        <div class="mp-row"><span class="mp-val"><?= Security::e(Helpers::plain($c['title'])) ?></span><span class="mp-tag mp-tag--teal">واضح</span></div>
                        <div class="mp-src"><?= Security::e(Helpers::plain($c['detail'])) ?></div>
                        <?php if (!$s['locked'] && Auth::can($c['perm'])): ?>
                            <form method="post" action="<?= Security::e($c['action']) ?>">
                                <?= Security::csrfField() ?>
                                <?php foreach ($c['fields'] as $fk => $fv): ?><input type="hidden" name="<?= Security::e($fk) ?>" value="<?= Security::e($fv) ?>"><?php endforeach; ?>
                                <button type="submit" class="mp-btn"><?= Security::e($c['button']) ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <?php foreach ($s['ambiguous'] as $a): ?>
                    <div class="mp-card mp-dec">
                        <div class="mp-row"><span class="mp-val"><?= Security::e(Helpers::plain($a['title'])) ?></span><span class="mp-tag mp-tag--amber">قرار</span></div>
                        <div class="mp-src"><?= Security::e(Helpers::plain($a['detail'])) ?></div>
                        <?php if (!empty($a['package_evidence'])): ?>
                            <div class="mp-src" data-package-evidence><?= Security::e((string)$a['package_evidence']) ?></div>
                        <?php endif; ?>
                        <?php if ($a['kind'] === 'link'): ?>
                            <div class="mp-cycle"><a class="mp-btn mp-btn--ghost" href="<?= Security::e($a['link']) ?>">افتح المراجعة</a></div>
                        <?php elseif (!$s['locked'] && Auth::can($a['perm'])): ?>
                            <form method="post" action="<?= Security::e($a['action']) ?>">
                                <?= Security::csrfField() ?>
                                <?php foreach ($a['fields'] as $fk => $fv): ?><input type="hidden" name="<?= Security::e($fk) ?>" value="<?= Security::e($fv) ?>"><?php endforeach; ?>
                                <?php if (!empty($a['qty_field'])): ?>
                                    <input class="mp-input" type="text" inputmode="decimal" dir="ltr" name="quantity" value="<?= Security::e($a['qty_value']) ?>" placeholder="الكمية" aria-label="الكمية"<?= empty($a['package_evidence']) ? '' : ' required' ?>>
                                <?php endif; ?>
                                <?php if (!empty($a['reason_field'])): ?>
                                    <input class="mp-input" type="text" name="reason" required placeholder="السبب والمرجع (إجباري)" aria-label="السبب">
                                <?php endif; ?>
                                <div class="mp-cycle" style="width:100%;">
                                    <?php foreach ($a['choices'] as $i => $ch): ?>
                                        <button type="submit" class="mp-btn <?= $i === 0 ? 'mp-btn--choice' : 'mp-btn--choice2' ?>" name="<?= Security::e($ch['name']) ?>" value="<?= Security::e($ch['value']) ?>"<?= !empty($a['package_evidence']) && $ch['value'] === 'no' ? ' formnovalidate' : '' ?>><?= Security::e($ch['label']) ?></button>
                                    <?php endforeach; ?>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <?php if ($s['clear'] === [] && $s['ambiguous'] === []): ?>
                    <div class="mp-card"><span class="mp-tag mp-tag--green">مفيش قرار مفتوح</span></div>
                <?php endif; ?>
                <?php if ($s['log'] !== []): ?>
                    <div class="mp-card">
                        <div class="mp-lbl">آخر القرارات المسجّلة</div>
                        <?php foreach ($s['log'] as $lg): ?>
                            <div class="mp-chk"><span class="mp-dotk mp-dotk--ok">✓</span><span><b><?= Security::e($lg['code']) ?></b> — <?= Security::e($lg['note']) ?><span class="mp-src" style="display:block;"><?= $txt($lg['by']) ?> · <?= $val($lg['date']) ?></span></span></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

            <?php elseif ($n === 5): ?>
                <div class="mp-2" style="margin-top:8px;">
                    <div class="mp-card" style="margin:0;" data-total="contractor">
                        <div class="mp-lbl">إجمالي بيان الأعمال — المقاول (<?= Security::e(\MiPro\ApproveFlowService::DRAFT_LABEL) ?>)</div>
                        <div class="mp-big"><?= $val($s['contractor_total']['text']) ?> <span class="mp-lbl">ريال</span></div>
                        <div class="mp-src">المصدر: <?= Security::e($s['contractor_total']['source']) ?> · مجموع البنود <?= $val($s['lines_contractor']['text']) ?> · حتى <?= $val($s['updated_at']) ?></div>
                    </div>
                    <div class="mp-card" style="margin:0;" data-total="consultant">
                        <div class="mp-lbl">إجمالي الاستشاري</div>
                        <div class="mp-big" style="color:var(--tx);"><?= $val($s['consultant_total']['text']) ?> <span class="mp-lbl">ريال</span></div>
                        <div class="mp-src">المصدر: <?= Security::e($s['consultant_total']['source']) ?> · مجموع البنود <?= $val($s['lines_consultant']['text']) ?></div>
                    </div>
                </div>
                <div class="mp-row" style="margin-top:10px;">
                    <span class="mp-lbl">عدد البنود <?= $val($s['lines_count']) ?> · قائمة أسعار سنة <?= $val($s['price_year']) ?> · الضريبة <?= $val($s['vat_text']) ?> · شامل الضريبة <?= $val($s['grand_text']) ?></span>
                    <span class="mp-tag mp-tag--<?= $s['totals_match'] ? 'green' : 'red' ?>"><?= $s['totals_match'] ? 'الإجمالي = مجموع البنود' : 'الإجمالي مختلف عن مجموع البنود' ?></span>
                </div>
                <div class="mp-scroll" style="margin-top:10px;">
                    <table class="mp-table">
                        <thead><tr><th>البند</th><th>الوصف</th><th>الكمية</th><th>سعر الوحدة</th><th>سعر قائمة العقد</th><th>القيمة</th></tr></thead>
                        <tbody>
                            <?php if ($s['lines'] === []): ?><tr><td colspan="6"><?= $txt(null) ?> — مفيش بنود مقايسة لسه</td></tr><?php endif; ?>
                            <?php foreach ($s['lines'] as $ln): ?>
                                <tr>
                                    <td><?= $val($ln['code']) ?></td>
                                    <td><?= Security::e($ln['desc']) ?></td>
                                    <td><?= $val($ln['qty']) ?> <?= Security::e($ln['unit']) ?></td>
                                    <td><?= $val($ln['price']) ?></td>
                                    <td><?= $val($ln['cat_price']) ?><?php if ($ln['cat_price'] !== null && !$ln['price_ok']): ?> <span class="mp-tag mp-tag--amber">مختلف</span><?php endif; ?></td>
                                    <td><?= $val($ln['total']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

            <?php elseif ($n === 6): ?>
                <div class="mp-card" style="padding:4px 16px;">
                    <?php foreach ($s['checks'] as $ck): ?>
                        <div class="mp-chk"><span class="mp-dotk <?= $ck['ok'] ? 'mp-dotk--ok' : 'mp-dotk--lk' ?>"><?= $ck['ok'] ? '✓' : '×' ?></span>
                            <span><?= $val($ck['num']) ?>. <?= Security::e(Helpers::plain($ck['title'])) ?><span class="mp-src" style="display:block;"><?= Security::e(Helpers::plain($ck['detail'])) ?></span></span></div>
                    <?php endforeach; ?>
                    <?php if ($s['checks'] === []): ?><div class="mp-chk"><?= $txt(null) ?></div><?php endif; ?>
                </div>
                <div class="mp-card">
                    <div class="mp-row"><span class="mp-lbl">موانع الاعتماد (نفس بوابات زرار «اعتمد»)</span><span class="mp-val"><?= $val($s['gate_total']) ?></span></div>
                    <?php foreach ($s['gate'] as $g): ?>
                        <div class="mp-row" style="margin-top:6px;"><span class="mp-lbl"><?= Security::e(Helpers::plain($g['label'])) ?></span><?= $val($g['text'] === null ? null : Helpers::userText((string)$g['text'])) ?></div>
                    <?php endforeach; ?>
                </div>
                <?php if (Auth::can('orders.approve') && !$flow['approved']): ?>
                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/status')) ?>" style="margin-top:14px;">
                        <?= Security::csrfField() ?>
                        <input type="hidden" name="to_status" value="approved">
                        <input type="hidden" name="note" value="اعتماد من شاشة مسار الاعتماد">
                        <button type="submit" class="mp-btn mp-cta" <?= $s['can_approve'] ? '' : 'disabled' ?>><?= $s['can_approve'] ? 'اعتمد المقايسة' : 'الاعتماد مقفول' ?></button>
                    </form>
                <?php endif; ?>
                <?php if ($s['approve_reason'] !== ''): ?><div class="mp-src"><?= Security::e($s['approve_reason']) ?></div><?php endif; ?>

            <?php elseif ($n === 7): ?>
                <div class="mp-card" style="padding:4px 16px;">
                    <?php foreach ($s['exports'] as $ex): ?>
                        <div class="mp-out"><a href="<?= Security::e($ex['url']) ?>"><?= Security::e($ex['label']) ?></a><span class="mp-tag mp-tag--<?= $flow['approved'] ? 'green' : 'amber' ?>"><?= Security::e($ex['tag']) ?></span></div>
                    <?php endforeach; ?>
                </div>
                <div class="mp-card">
                    <div class="mp-lbl">الدورة بعد كده (تسجيل يدوي — النظام مش بيبعت حاجة)</div>
                    <div class="mp-row" style="margin-top:6px;"><span>المرحلة الحالية</span><span><?= $txt($s['stage_label']) ?> · <?= $val($s['stage_at']) ?></span></div>
                    <?php if ($s['can_log']): ?>
                        <div class="mp-cycle">
                            <?php foreach ($s['manual'] as $mn): ?>
                                <form method="post" action="<?= Security::e($s['manual_url']) ?>">
                                    <?= Security::csrfField() ?>
                                    <input type="hidden" name="operational_stage" value="<?= Security::e($mn['stage']) ?>">
                                    <input type="hidden" name="stage_owner" value="<?= Security::e($s['stage_owner']) ?>">
                                    <button type="submit" class="mp-btn <?= $mn['current'] ? '' : 'mp-btn--ghost' ?>" <?= $mn['current'] ? 'disabled' : '' ?>>سجّل: <?= Security::e($mn['label']) ?></button>
                                </form>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <div class="mp-src">التسجيل بيروح لسجل مراحل الأمر الموجود (تبويب «التسليم والسجل»)، بتاريخه واسم اللي سجّل.</div>
                </div>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</div>
<?php require __DIR__ . '/../radar/partials/shell_close.php'; ?>
