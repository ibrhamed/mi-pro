<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\DocumentRepository;
use MiPro\Helpers;
use MiPro\HorusReviewImporter;
use MiPro\LifecycleRepository;
use MiPro\Security;
use MiPro\SmartSuggestionEngine;
use MiPro\TrenchCalcEngine;

require __DIR__ . '/quantities_context.php';
?>
<!-- «المطابقة الثلاثية» (order wizard 2026-12-10, step 2): the drawing ↔ reader ↔ BOQ panels, moved verbatim from
     the «الحفريات» tab (they were under the excavation frame). Read only / proposals, never BOQ quantities. -->

            <!-- ========================================================= -->
            <!-- TAB 3: حساب الكميات (Trench Excavation Rules R-04..R-11)  -->
            <!-- ========================================================= -->
            <?php
            // rows with nothing on either side say nothing: left out of the screen
            $dcShown = array_values(array_filter($drawingCompareRows, static fn(array $r): bool => $r['drawing'] !== null || $r['boq'] !== null || str_contains((string)$r['note'], 'مش واضح')));
            $dcSource = $readerCacheData['mipro'] ?? null;
            $dcHasDrawing = array_filter($documents, static fn(array $d): bool => ($d['doc_type'] ?? '') === 'sketch') !== [];
            ?>
            <?php if ($dcShown !== [] || ($dcHasDrawing && Auth::can('orders.edit'))): ?>
                <div class="sub-card" id="drawing-compare" style="margin-bottom:1rem;">
                    <div class="section-toolbar" style="margin-bottom:0.5rem;">
                        <div>
                            <h2 class="card-title">المخطط مقابل المقايسة</h2>
                            <span class="form-hint">للمراجعة بس — ما بيغيرش المقايسة.<?php if (is_array($dcSource)): ?> آخر قراءة <span class="num"><?= Security::e((string)($dcSource['read_at'] ?? '')) ?></span> من «<?= Security::e((string)($dcSource['original_name'] ?? '')) ?>».<?php endif; ?></span>
                        </div>
                        <?php if ($dcHasDrawing && Auth::can('orders.edit')): ?>
                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'] . '/drawing/read')) ?>" onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').textContent = 'بيقرا…';">
                                <?= Security::csrfField() ?>
                                <button type="submit" class="btn btn-secondary"><?= $dcShown === [] ? 'اقرا المخطط' : 'اقرا المخطط تاني' ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <?php if ($dcShown !== []): ?>
                        <div class="table-wrap">
                            <table class="table rn040-compact-table" id="drawing-compare-table">
                                <thead>
                                    <tr><th>البند</th><th>المخطط (الدليل)</th><th>المقايسة (الكود)</th><th>الحالة</th></tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($dcShown as $dcRow): ?>
                                        <?php
                                        $dcKey = (string)($dcRow['key'] ?? '');
                                        $dcStatus = (string)($dcRow['status'] ?? 'not_read');
                                        $dcNote = (string)($dcRow['note'] ?? '');
                                        if ($dcKey === 'excavation_table' && $dcNote !== '') {
                                            $dcNote = str_replace(['جدول «تمديد»', 'جدول تمديد'], 'جدول الحفر', $dcNote);
                                        }
                                        ?>
                                        <tr data-compare-key="<?= Security::e($dcKey) ?>">
                                            <td><strong><?= Security::e((string)($dcRow['label'] ?? '')) ?></strong></td>
                                            <td>
                                                <strong class="num"><?= Security::e($dcRow['drawing'] === null ? '—' : (string)$dcRow['drawing']) ?></strong>
                                                <?php if ((string)($dcRow['drawing_evidence'] ?? '') !== ''): ?>
                                                    <span class="form-hint" style="display:block;"><?= Security::e(\MiPro\Helpers::canSeeTech() ? (string)$dcRow['drawing_evidence'] : (\MiPro\Helpers::stripCodes((string)$dcRow['drawing_evidence']) ?: (string)$dcRow['drawing_evidence'])) ?><?php // batch 28b review LOW-4: drawing data as read — only the rule citation (RN-038) is dropped for the employee ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <strong class="num"><?= Security::e($dcRow['boq'] === null ? '—' : (string)$dcRow['boq']) ?></strong>
                                                <span class="form-hint num" style="display:block;"><?= Security::e((string)($dcRow['boq_code'] ?? '')) ?></span>
                                            </td>
                                            <td>
                                                <span class="badge <?= Security::e(\MiPro\DrawingCompare::statusBadge($dcStatus)) ?>"><?= Security::e(\MiPro\DrawingCompare::statusLabel($dcStatus)) ?></span>
                                                <?php if ($dcNote !== ''): ?>
                                                    <span class="form-hint" style="display:block;"><?= Security::e(\MiPro\Helpers::plain($dcNote)) ?></span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                    <?php if (is_array($networkEndsInfo) && ($networkEndsInfo['lines'] ?? []) !== []): ?>
                        <div class="alert alert-info" id="network-ends-v43" style="margin-top:0.75rem;">
                            <strong>نهايات الجهد المنخفض من شبكة المخطط (الأطراف الموصّلة بس)</strong>
                            <?= \MiPro\Helpers::techDetails(['القاعدة' => (string)$networkEndsInfo['rule_id'], 'السطور الأصلية' => array_map('strval', (array)$networkEndsInfo['lines'])]) ?>
                            <span class="form-hint" style="display:block;">معلومة للمراجعة بس — ما بتمنعش الاعتماد وما بتغيّرش المقايسة.</span>
                            <ul style="margin:0.35rem 0 0;">
                                <?php foreach ((array)$networkEndsInfo['lines'] as $neLine): ?>
                                    <li><?= Security::e(\MiPro\Helpers::plain((string)$neLine)) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                    <?php if ($horusReaderRows !== []): ?>
                        <details class="qty-fold" data-fold="reader-compare" style="margin-top:0.75rem;">
                            <summary>القارئ الحالي مقابل القارئ الجديد (عرض بس، مقترحات)</summary>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="reader-compare-table">
                                    <thead>
                                        <tr><th>العدّ</th><th>القارئ الحالي</th><th>القارئ الجديد</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($horusReaderRows as $hrRow): ?>
                                            <tr data-reader-key="<?= Security::e((string)($hrRow['key'] ?? '')) ?>">
                                                <td><strong><?= Security::e((string)($hrRow['label'] ?? '')) ?></strong></td>
                                                <?php foreach (['current', 'horus'] as $hrSide): ?>
                                                    <td>
                                                        <strong class="num"><?= Security::e($hrRow[$hrSide] === null ? '—' : (string)$hrRow[$hrSide]) ?></strong>
                                                        <?php if ((string)($hrRow[$hrSide . '_note'] ?? '') !== ''): ?>
                                                            <span class="form-hint" style="display:block;"><?= Security::e((string)$hrRow[$hrSide . '_note']) ?></span>
                                                        <?php endif; ?>
                                                    </td>
                                                <?php endforeach; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    <?php endif; ?>
                    <?php if ($networkFeeders !== null): ?>
                        <?php
                        $nfTot = (array)$networkFeeders['totals'];
                        $nfLinksBy = [];
                        foreach ((array)$networkFeeders['links'] as $nfL) {
                            $nfLinksBy[(int)$nfL['route_id']][(string)$nfL['observation_id']] = (int)$nfL['count'];
                        }
                        $nfRouteBy = array_column((array)$networkFeeders['routes'], null, 'id');
                        $nfCan = Auth::can('orders.edit');
                        ?>
                        <details class="qty-fold" data-fold="network-feeders" id="network-feeders" style="margin-top:0.75rem;">
                            <summary>المغذيات وربط المقاطع: <?= (int)$nfTot['linked'] ?> من <?= (int)$nfTot['feeders'] ?> مسار محفوظ مربوط، و<?= count((array)$networkFeeders['proposed']) ?> مسار مقترح لسه ما اتحفظش (مراجعة بس، مش بيدخل الكميات)</summary>
                            <p class="form-hint"><?= Security::e(\MiPro\FeederLinks::NOTE) ?> احفظ المسار المقترح من القارئ، وبعدين «اربط مقاطع» يفتح عارض المخطط: اضغط على مقاطع المسار، وبعدين «احفظ الربط».</p>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="network-feeders-table">
                                    <thead><tr><th>صفحة</th><th>المسار</th><th>المقاس</th><th>الحالة</th><th>طول المسار</th><th>طول الكابل</th><th>لوحده / مشترك</th><th></th></tr></thead>
                                    <tbody>
                                        <?php foreach ((array)$networkFeeders['feeders'] as $nf): ?>
                                            <?php $nfR = $nfRouteBy[(int)$nf['id']] ?? []; ?>
                                            <tr data-feeder="<?= (int)$nf['id'] ?>">
                                                <td class="num"><?= (int)($nfR['page'] ?? 1) ?></td>
                                                <td><strong><?= Security::e((string)$nf['name']) ?></strong></td>
                                                <td><?= Security::e((string)$nf['size'] . ' ' . (string)$nf['voltage']) ?><?= $nf['cable_count'] !== null ? ' × ' . (int)$nf['cable_count'] : '' ?></td>
                                                <td>
                                                    <?php if ($nf['status'] === 'linked'): ?>
                                                        <span class="badge badge-approved">مربوط (<?= count((array)$nf['segments']) ?> مقطع)</span>
                                                    <?php else: ?>
                                                        <span class="badge badge-review"><?= Security::e(\MiPro\FeederLinks::UNRESOLVED) ?></span>
                                                    <?php endif; ?>
                                                    <?php if ((string)($nf['reason'] ?? '') !== ''): ?><span class="form-hint"><?= Security::e((string)$nf['reason']) ?></span><?php endif; ?>
                                                    <?php if (!empty($nfR['older_reading'])): ?><span class="form-hint">اتحفظ من قراءة أقدم للمخطط، وأطرافه بتتقري دلوقتي بشكل تاني</span><?php endif; ?>
                                                    <?php if (!empty($nfR['carried_from'])): ?><span class="form-hint">منقول من النسخة السابقة للمخطط</span><?php endif; ?>
                                                </td>
                                                <td class="num"><?= Security::e((string)($nf['length'] ?? '—')) ?></td>
                                                <td class="num"><?= Security::e((string)($nf['cable_length'] ?? '—')) ?></td>
                                                <td class="num"><?= Security::e((string)($nf['alone_length'] ?? '—') . ' / ' . (string)($nf['shared_length'] ?? '—')) ?></td>
                                                <td>
                                                    <?php if ($nfCan): ?>
                                                        <button type="button" class="btn btn-secondary btn-sm" data-link-route="<?= (int)$nf['id'] ?>" data-link-version="<?= (int)($nfR['version'] ?? 0) ?>"
                                                            data-link-page="<?= (int)($nfR['page'] ?? 1) ?>" data-link-name="<?= Security::e((string)$nf['name']) ?>"
                                                            data-link-url="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'] . '/network/routes/' . (int)$nf['id'] . '/links')) ?>"
                                                            data-link-current="<?= Security::e((string)json_encode((object)($nfLinksBy[(int)$nf['id']] ?? []))) ?>">اربط مقاطع</button>
                                                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'] . '/network/routes/' . (int)$nf['id'] . '/archive')) ?>" style="display:inline;margin:0;"
                                                            onsubmit="return confirm('تشيل المسار ده وربطه؟ (بيتأرشف، ومش بيتمسح)');">
                                                            <?= Security::csrfField() ?>
                                                            <input type="hidden" name="version" value="<?= (int)($nfR['version'] ?? 0) ?>">
                                                            <button type="submit" class="btn btn-secondary btn-sm">شيل</button>
                                                        </form>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <?php foreach ((array)$networkFeeders['proposed'] as $nfP): ?>
                                            <tr data-proposed-run="<?= Security::e((string)($nfP['id'] ?? '')) ?>">
                                                <td class="num"><?= (int)($nfP['page'] ?? 1) ?></td>
                                                <td><?= Security::e(trim((string)($nfP['from'] ?? '')) . ' ← ' . trim((string)($nfP['to'] ?? ''))) ?> <span class="form-hint">(مقترح من القارئ، <?= count((array)($nfP['labels'] ?? [])) ?> وسم)</span></td>
                                                <td><?= Security::e((string)($nfP['size'] ?? '') . ' ' . (string)($nfP['voltage'] ?? '')) ?></td>
                                                <td><span class="badge">مقترح</span></td>
                                                <td colspan="3" class="form-hint">ما اتحفظش</td>
                                                <td>
                                                    <?php if ($nfCan): ?>
                                                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'] . '/network/routes')) ?>" style="display:flex;gap:.25rem;margin:0;">
                                                            <?= Security::csrfField() ?>
                                                            <input type="hidden" name="route_key" value="<?= Security::e((string)($nfP['route_key'] ?? '')) ?>">
                                                            <input type="text" inputmode="numeric" pattern="[0-9]{1,3}" maxlength="3" dir="ltr" name="cable_count" required placeholder="عدد" title="عدد كابلات المسار (من 1 لـ 100)" style="width:4.5rem;" class="form-control">
                                                            <button type="submit" class="btn btn-secondary btn-sm">احفظ كمسار</button>
                                                        </form>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <p class="form-hint">كابل المغذيات المربوطة: <?= Security::e((string)$nfTot['feeder_cable_m']) ?> م · الحفرية تحت المقاطع المربوطة (مرة واحدة): <?= Security::e((string)$nfTot['trench_m']) ?> م · مقاطع من غير مغذي: <?= (int)$nfTot['unlinked_segments'] ?> (<?= Security::e((string)$nfTot['unlinked_length_m']) ?> م، «<?= Security::e(\MiPro\FeederLinks::UNRESOLVED) ?>»).</p>
                        </details>
                    <?php endif; ?>
                    <?php if ($feederCarry !== null): ?>
                        <?php $fcStates = ['carry' => 'هيتنقل', 'exists' => 'موجود على النسخة الحالية', 'none' => 'مفيش مقطع مطابق', 'blocked' => 'ما ينفعش يتنقل (شوف السؤال)']; ?>
                        <details class="qty-fold" data-fold="network-carry" id="network-carry" style="margin-top:0.75rem;">
                            <summary>نقل المسارات من النسخة السابقة للمخطط: <?= count(array_filter((array)$feederCarry['feeders'], static fn(array $f): bool => $f['state'] === 'carry')) ?> مسار ممكن يتنقل، و<?= count((array)$feederCarry['questions']) ?> مقطع سؤال للمراجع (مش بيدخل الكميات)</summary>
                            <p class="form-hint"><?= Security::e((string)$feederCarry['note']) ?></p>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="network-carry-table">
                                    <thead><tr><th>صفحة</th><th>المسار في النسخة السابقة</th><th>الحالة</th><th>مقاطع مطابقة</th><th>أسئلة</th></tr></thead>
                                    <tbody>
                                        <?php foreach ((array)$feederCarry['feeders'] as $fc): ?>
                                            <tr data-carry-feeder="<?= (int)$fc['id'] ?>" data-carry-state="<?= Security::e((string)$fc['state']) ?>">
                                                <td class="num"><?= (int)$fc['page'] ?></td>
                                                <td><?= Security::e((string)$fc['name']) ?></td>
                                                <td><?= Security::e($fcStates[$fc['state']] ?? (string)$fc['state']) ?></td>
                                                <td dir="ltr"><?= Security::e(implode('، ', array_map(static fn(array $c): string => (string)$c['text'], (array)$fc['carried']))) ?: '—' ?></td>
                                                <td class="num"><?= (int)$fc['questions'] ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php if ((array)$feederCarry['questions'] !== []): ?>
                                <ul class="form-hint" id="network-carry-questions">
                                    <?php foreach ((array)$feederCarry['questions'] as $fq): ?>
                                        <li><strong><?= Security::e((string)$fq['feeder']) ?>:</strong> <span dir="ltr"><?= Security::e((string)$fq['text']) ?></span> — <?= Security::e((string)$fq['reason']) ?>. <?= Security::e((string)$fq['question']) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <?php if (Auth::can('orders.edit') && array_filter((array)$feederCarry['feeders'], static fn(array $f): bool => $f['state'] === 'carry') !== []): ?>
                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'] . '/network/carry-over')) ?>" style="margin:.25rem 0;"
                                    onsubmit="return confirm('تنقل المسارات دي على المقاطع المطابقة في النسخة الحالية؟ (الباقي يفضل سؤال)');">
                                    <?= Security::csrfField() ?>
                                    <input type="hidden" name="fingerprint" value="<?= Security::e((string)$feederCarry['fingerprint']) ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm">انقل المسارات المطابقة</button>
                                </form>
                            <?php endif; ?>
                        </details>
                    <?php endif; ?>
                    <?php if ($networkDevices !== null && $networkFeeders !== null): ?>
                        <?php
                        $ndKinds = \MiPro\EquipmentTopology::KINDS;
                        $ndTypes = \MiPro\EquipmentTopology::PORT_TYPES;
                        $ndCan = Auth::can('orders.edit');
                        $ndConnBy = [];
                        foreach ((array)$networkDevices['connections'] as $ndC) {
                            $ndConnBy[(int)$ndC['route_id']] = $ndC;
                        }
                        $ndFree = [];   // ports that carry no cable yet, for the connect form
                        foreach ((array)$networkDevices['devices'] as $ndD) {
                            foreach ((array)$ndD['ports'] as $ndP) {
                                if ($ndP['route_id'] === null) {
                                    $ndFree[] = ['id' => (int)$ndP['id'], 'label' => $ndD['name'] . ' / ' . $ndP['code'] . ' (' . ($ndTypes[$ndP['type']] ?? $ndP['type']) . ')'];
                                }
                            }
                        }
                        $ndUrl = static fn(string $p): string => Helpers::url('/orders/' . (int)$order['id'] . '/network/' . $p);
                        $ndPortRows = static function (array $ports) use ($ndTypes): string {
                            $rows = array_merge($ports, array_fill(0, max(2, 4 - count($ports)), ['code' => '', 'type' => '']));
                            $h = '';
                            foreach ($rows as $p) {
                                $h .= '<span style="display:inline-flex;gap:.2rem;margin:.1rem .3rem .1rem 0;"><input type="text" name="port_code[]" maxlength="32" dir="ltr" placeholder="منفذ" class="form-control" style="width:5rem;" value="' . Security::e((string)$p['code']) . '">'
                                    . '<select name="port_type[]" class="form-control" style="width:auto;"><option value="">—</option>';
                                foreach ($ndTypes as $tk => $tl) {
                                    $h .= '<option value="' . Security::e($tk) . '"' . ((string)$p['type'] === $tk ? ' selected' : '') . '>' . Security::e($tl) . '</option>';
                                }
                                $h .= '</select></span>';
                            }
                            return $h;
                        };
                        ?>
                        <details class="qty-fold" data-fold="network-devices" id="network-devices" style="margin-top:0.75rem;">
                            <summary>المعدات والمنافذ: <?= count((array)$networkDevices['devices']) ?> معدة مؤكدة، و<?= count((array)$networkDevices['connections']) ?> من <?= count((array)$networkFeeders['routes']) ?> مسار موصّل بمنافذ، و<?= count((array)$networkDevices['findings']) ?> ملاحظة (مراجعة بس، مش بيدخل الكميات)</summary>
                            <p class="form-hint"><?= Security::e((string)$networkDevices['note']) ?></p>
                            <?php if ((array)$networkDevices['proposals'] !== []): ?>
                                <h4 style="margin:.5rem 0 .25rem;">أطراف مسارات موجودة في قراءة المخطط ولسه ما اتسجلتش معدات</h4>
                                <div class="table-wrap">
                                    <table class="table rn040-compact-table" id="network-device-proposals">
                                        <thead><tr><th>الاسم</th><th>النوع المقترح</th><th>مسارات</th><th></th></tr></thead>
                                        <tbody>
                                            <?php foreach ((array)$networkDevices['proposals'] as $ndPr): ?>
                                                <tr data-device-proposal="<?= Security::e((string)$ndPr['name']) ?>">
                                                    <td dir="ltr"><?= Security::e((string)$ndPr['name']) ?></td>
                                                    <td><?= Security::e($ndKinds[$ndPr['suggested_kind']] ?? (string)$ndPr['suggested_kind']) ?> <span class="badge">مقترح</span></td>
                                                    <td class="num"><?= (int)$ndPr['route_count'] ?></td>
                                                    <td>
                                                        <?php if ($ndCan): ?>
                                                            <form method="post" action="<?= Security::e($ndUrl('devices')) ?>" style="margin:0;">
                                                                <?= Security::csrfField() ?>
                                                                <input type="hidden" name="name" value="<?= Security::e((string)$ndPr['name']) ?>">
                                                                <select name="kind" class="form-control" style="width:auto;display:inline-block;">
                                                                    <?php foreach ($ndKinds as $kk => $kl): ?><option value="<?= Security::e($kk) ?>"<?= $kk === $ndPr['suggested_kind'] ? ' selected' : '' ?>><?= Security::e($kl) ?></option><?php endforeach; ?>
                                                                </select>
                                                                <?= $ndPortRows([]) ?>
                                                                <button type="submit" class="btn btn-secondary btn-sm">أكّد كمعدة</button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                            <h4 style="margin:.5rem 0 .25rem;">المعدات المؤكدة</h4>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="network-devices-table">
                                    <thead><tr><th>المعدة</th><th>النوع</th><th>الأساس</th><th>المنافذ</th><th></th></tr></thead>
                                    <tbody>
                                        <?php foreach ((array)$networkDevices['devices'] as $ndD): ?>
                                            <tr data-device="<?= (int)$ndD['id'] ?>">
                                                <td dir="ltr"><strong><?= Security::e((string)$ndD['name']) ?></strong></td>
                                                <td><?= Security::e((string)$ndD['kind_label']) ?></td>
                                                <td><?= $ndD['basis'] === 'reading_confirmed' ? 'موجودة في قراءة المخطط' : 'مدخلة من المستخدم' ?></td>
                                                <td>
                                                    <?php foreach ((array)$ndD['ports'] as $ndP): ?>
                                                        <span class="badge<?= $ndP['route_id'] !== null ? ' badge-approved' : '' ?>" dir="ltr"><?= Security::e((string)$ndP['code']) ?> · <?= Security::e($ndTypes[$ndP['type']] ?? (string)$ndP['type']) ?><?= $ndP['route_id'] !== null ? ' · عليه كابل' : '' ?></span>
                                                    <?php endforeach; ?>
                                                </td>
                                                <td>
                                                    <?php if ($ndCan): ?>
                                                        <details><summary class="btn btn-secondary btn-sm">عدّل</summary>
                                                            <form method="post" action="<?= Security::e($ndUrl('devices')) ?>" style="margin:.25rem 0;">
                                                                <?= Security::csrfField() ?>
                                                                <input type="hidden" name="id" value="<?= (int)$ndD['id'] ?>">
                                                                <input type="hidden" name="version" value="<?= (int)$ndD['version'] ?>">
                                                                <input type="text" name="name" maxlength="191" dir="ltr" class="form-control" style="width:9rem;display:inline-block;" value="<?= Security::e((string)$ndD['name']) ?>">
                                                                <select name="kind" class="form-control" style="width:auto;display:inline-block;">
                                                                    <?php foreach ($ndKinds as $kk => $kl): ?><option value="<?= Security::e($kk) ?>"<?= $kk === $ndD['kind'] ? ' selected' : '' ?>><?= Security::e($kl) ?></option><?php endforeach; ?>
                                                                </select>
                                                                <?= $ndPortRows((array)$ndD['ports']) ?>
                                                                <button type="submit" class="btn btn-secondary btn-sm">احفظ</button>
                                                            </form>
                                                        </details>
                                                        <form method="post" action="<?= Security::e($ndUrl('devices/' . (int)$ndD['id'] . '/archive')) ?>" style="display:inline;margin:0;" onsubmit="return confirm('تشيل المعدة دي ومنافذها؟ (بتتأرشف، ومش بتتمسح)');">
                                                            <?= Security::csrfField() ?>
                                                            <input type="hidden" name="version" value="<?= (int)$ndD['version'] ?>">
                                                            <button type="submit" class="btn btn-secondary btn-sm">شيل</button>
                                                        </form>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php if ($ndCan): ?>
                                <details style="margin:.25rem 0;"><summary class="btn btn-secondary btn-sm">معدة جديدة مش من المقترحات</summary>
                                    <form method="post" action="<?= Security::e($ndUrl('devices')) ?>" style="margin:.25rem 0;">
                                        <?= Security::csrfField() ?>
                                        <input type="text" name="name" maxlength="191" dir="ltr" required placeholder="اسم المعدة" class="form-control" style="width:9rem;display:inline-block;">
                                        <select name="kind" class="form-control" style="width:auto;display:inline-block;">
                                            <?php foreach ($ndKinds as $kk => $kl): ?><option value="<?= Security::e($kk) ?>"><?= Security::e($kl) ?></option><?php endforeach; ?>
                                        </select>
                                        <?= $ndPortRows([]) ?>
                                        <button type="submit" class="btn btn-secondary btn-sm">سجّل</button>
                                    </form>
                                </details>
                            <?php endif; ?>
                            <h4 style="margin:.5rem 0 .25rem;">توصيل المسارات بالمنافذ</h4>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="network-connections-table">
                                    <thead><tr><th>المسار</th><th>المقاس</th><th>من</th><th>إلى</th><th></th></tr></thead>
                                    <tbody>
                                        <?php foreach ((array)$networkFeeders['routes'] as $ndR): ?>
                                            <?php $ndC = $ndConnBy[(int)$ndR['id']] ?? null; ?>
                                            <tr data-connection-route="<?= (int)$ndR['id'] ?>">
                                                <td><?= Security::e(\MiPro\FeederLinks::name($ndR)) ?></td>
                                                <td dir="ltr"><?= Security::e((string)$ndR['size'] . ' ' . (string)$ndR['voltage']) ?></td>
                                                <?php if ($ndC !== null): ?>
                                                    <td dir="ltr"><?= Security::e($ndC['from']['device'] . ' / ' . $ndC['from']['port']) ?></td>
                                                    <td dir="ltr"><?= Security::e($ndC['to']['device'] . ' / ' . $ndC['to']['port']) ?></td>
                                                    <td>
                                                        <?php if ($ndCan): ?>
                                                            <form method="post" action="<?= Security::e($ndUrl('connections/' . (int)$ndC['id'] . '/archive')) ?>" style="margin:0;">
                                                                <?= Security::csrfField() ?>
                                                                <button type="submit" class="btn btn-secondary btn-sm">افصل</button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </td>
                                                <?php elseif ($ndCan && count($ndFree) >= 2): ?>
                                                    <td colspan="3">
                                                        <form method="post" action="<?= Security::e($ndUrl('connections')) ?>" style="margin:0;display:flex;gap:.25rem;flex-wrap:wrap;">
                                                            <?= Security::csrfField() ?>
                                                            <input type="hidden" name="route_id" value="<?= (int)$ndR['id'] ?>">
                                                            <?php foreach (['from_port' => 'من', 'to_port' => 'إلى'] as $ndF => $ndL): ?>
                                                                <select name="<?= $ndF ?>" required class="form-control" style="width:auto;" title="<?= $ndL ?>">
                                                                    <option value=""><?= $ndL ?>…</option>
                                                                    <?php foreach ($ndFree as $ndO): ?><option value="<?= (int)$ndO['id'] ?>"><?= Security::e($ndO['label']) ?></option><?php endforeach; ?>
                                                                </select>
                                                            <?php endforeach; ?>
                                                            <button type="submit" class="btn btn-secondary btn-sm">وصّل</button>
                                                        </form>
                                                    </td>
                                                <?php else: ?>
                                                    <td colspan="3" class="form-hint">مش موصّل<?= count($ndFree) < 2 ? ' (سجّل المعدات ومنافذها الأول)' : '' ?></td>
                                                <?php endif; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php if ((array)$networkDevices['findings'] !== []): ?>
                                <ul class="form-hint" id="network-device-findings">
                                    <?php foreach ((array)$networkDevices['findings'] as $ndFi): ?>
                                        <li data-finding="<?= Security::e((string)$ndFi['kind']) ?>"><strong><?= Security::e((string)$ndFi['title']) ?>:</strong> <?= Security::e((string)$ndFi['detail']) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <?php if ((array)$networkDevices['terminations']['summary'] !== []): ?>
                                <p class="form-hint" id="network-terminations">النهايات المؤكدة من التوصيلات (للمقارنة بس، ومش بتتكتب في المقايسة):
                                    <?php foreach ((array)$networkDevices['terminations']['summary'] as $ndT): ?>
                                        <span class="badge" dir="ltr"><?= Security::e(($ndKinds[$ndT['kind']] ?? (string)$ndT['kind']) . ' ' . (string)$ndT['voltage'] . ' ' . (string)$ndT['size'] . ' × ' . (int)$ndT['count']) ?></span>
                                    <?php endforeach; ?>
                                </p>
                            <?php endif; ?>
                        </details>
                    <?php endif; ?>
                    <?php if ($drawingRevision !== null): ?>
                        <?php
                        $drKind = static fn(string $k): string => ['segment' => 'مقطع', 'pipe' => 'ماسورة', 'joint' => 'وصلة', 'termination' => 'نهاية', 'milling_zone' => 'منطقة كشط', 'milling_width' => 'عرض كشط', 'hdd_mark' => 'حفر أفقي'][$k] ?? $k;
                        ?>
                        <details class="qty-fold" data-fold="drawing-revision" style="margin-top:0.75rem;">
                            <summary>المخطط اللي اتقرا قبل كده («<?= Security::e((string)($drawingRevision['name'] ?? '')) ?>»، مستند #<?= (int)$drawingRevision['document_id'] ?>) مقابل الحالي: <?= (int)$drawingRevision['unchanged'] ?> زي ما هي، <?= count((array)$drawingRevision['changed']) ?> اتغيرت، <?= count((array)$drawingRevision['moved']) ?> اتنقلت، <?= count((array)$drawingRevision['added']) ?> جديدة، <?= count((array)$drawingRevision['removed']) ?> اتشالت (مراجعة بس)</summary>
                            <p class="form-hint">
                                المخططين اتطابقوا على العلامات المكتوبة مرة واحدة في الاتنين (تكبير ودوران وإزاحة) في صفحة <?= Security::e(implode('، ', array_map('strval', (array)($drawingRevision['fitted_pages'] ?? [])))) ?>،
                                فالقراءة اللي في نفس المكان بنص تاني تبقى «اتغيرت». وأي صفحة تانية بتتقارن بمكانها زي ما هو.
                                اتقرا <?= Security::e((string)($drawingRevision['read_at'] ?? '')) ?>، واترفع <?= Security::e((string)($drawingRevision['uploaded_at'] ?? '')) ?>. ومفيش حاجة بتتنقل من مخطط للتاني لوحدها: المسارات المحفوظة بتتنقل بزرار من «نقل المسارات من النسخة السابقة» بس.
                            </p>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="drawing-revision">
                                    <thead><tr><th>صفحة</th><th>النوع</th><th>التغيير</th><th>قبل</th><th>بعد</th></tr></thead>
                                    <tbody>
                                        <?php foreach ((array)$drawingRevision['changed'] as $drRow): ?>
                                            <tr data-revision="changed">
                                                <td class="num"><?= (int)$drRow['page'] ?></td><td><?= Security::e($drKind((string)$drRow['kind'])) ?></td>
                                                <td><span class="badge badge-review"><?= !empty($drRow['length_changed']) ? 'الطول اتغير' : 'النص اتغير' ?></span></td>
                                                <td><?= Security::e((string)$drRow['from']) ?></td><td><?= Security::e((string)$drRow['to']) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <?php foreach (['added' => 'جديدة', 'removed' => 'اتشالت'] as $drSide => $drLabel): ?>
                                            <?php foreach ((array)$drawingRevision[$drSide] as $drRow): ?>
                                                <tr data-revision="<?= $drSide ?>">
                                                    <td class="num"><?= (int)$drRow['page'] ?></td><td><?= Security::e($drKind((string)$drRow['kind'])) ?></td>
                                                    <td><span class="badge badge-review"><?= $drLabel ?></span></td>
                                                    <td><?= $drSide === 'removed' ? Security::e((string)$drRow['text']) : '—' ?></td>
                                                    <td><?= $drSide === 'added' ? Security::e((string)$drRow['text']) : '—' ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endforeach; ?>
                                        <?php foreach ((array)$drawingRevision['moved'] as $drRow): ?>
                                            <tr data-revision="moved">
                                                <td class="num"><?= (int)$drRow['page'] ?></td><td><?= Security::e($drKind((string)$drRow['kind'])) ?></td>
                                                <td><span class="badge">اتنقلت <?= Security::e((string)$drRow['distance']) ?> نقطة</span></td>
                                                <td colspan="2"><?= Security::e((string)$drRow['text']) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    <?php endif; ?>
                    <?php if ((int)($asphaltRuns['segments'] ?? 0) > 0): ?>
                        <?php
                        $arState = ['invalid' => 'أقل من عرض الحفرية', 'not_applicable' => 'حفر أفقي، مفيش كشط', 'missing_trench' => 'عدد الكابلات مش محسوم', 'no_milling' => 'مفيش كشط'];
                        $arOne = static function (array $d) use ($arState): string {
                            return ($d['total'] ?? null) !== null ? $d['total'] . ' م' : ($arState[(string)($d['status'] ?? '')] ?? '—');
                        };
                        $arMill = static function (?array $m) use ($arOne): string {
                            if ($m === null || isset($m['error'])) {
                                return 'عرض الكشط مش مقروء';
                            }
                            if (($m['written_width'] ?? null) === null) {
                                return (int)($m['candidates'] ?? 0) > 1 ? 'عرض الكشط ملتبس (أكتر من منطقة كشط)' : 'عرض الكشط مش مقروء';
                            }
                            return 'مكتوب ' . $m['written_width'] . ' م: لو إضافي = ' . $arOne((array)($m['as_extra'] ?? [])) . '، ولو كامل = ' . $arOne((array)($m['as_total'] ?? []));
                        };
                        $arRow = static function (string $id) use ($asphaltRuns, $arMill): string {
                            $s = $asphaltRuns['by_id'][$id] ?? null;
                            return $s === null ? $id : ($s['text'] . ' (' . $arMill($s['milling']) . ')');
                        };
                        ?>
                        <details class="qty-fold" data-fold="asphalt-runs" style="margin-top:0.75rem;">
                            <summary>دفعات الأسفلت: <?= (int)$asphaltRuns['segments'] ?> مقطع أسفلت في <?= (int)$asphaltRuns['clicks'] ?> تصنيف بدل <?= (int)$asphaltRuns['segments'] ?> (مقترح، مش بيدخل الكميات)</summary>
                            <p class="form-hint">المقاطع اللي على نفس امتداد الكابل (من غير انحناء أكتر من 10° ولا تفريعة) بتتجمّع في دفعة واحدة، فنوع الشارع (رئيسي/فرعي، مصان، ممشى) ممكن يتراجع مرة واحدة للدفعة. والمقطع اللي بعيد أو قريب من امتدادين بيفضل لوحده. وعرض الكشط ما بيتحددش إضافي ولا كامل من غير مراجعة، وعرض الحفرية في «لو إضافي» محسوب من عدد الكابلات المقترح من القارئ (مش متأكد).</p>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="asphalt-runs">
                                    <thead><tr><th>صفحة</th><th>الدفعة</th><th>المقاطع</th></tr></thead>
                                    <tbody>
                                        <?php foreach ((array)$asphaltRuns['pages'] as $arPage): ?>
                                            <?php foreach ((array)($arPage['runs'] ?? []) as $arI => $arIds): ?>
                                                <tr data-asphalt-run="<?= (int)$arPage['page'] . ':' . (int)$arI ?>">
                                                    <td class="num"><?= (int)$arPage['page'] ?></td>
                                                    <td><span class="badge badge-approved">دفعة <?= (int)$arI + 1 ?></span> <?= count($arIds) ?> مقطع</td>
                                                    <td><?= Security::e(implode(' · ', array_map($arRow, array_map('strval', $arIds)))) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            <?php if (($arPage['alone'] ?? []) !== []): ?>
                                                <tr data-asphalt-run="<?= (int)$arPage['page'] ?>:alone">
                                                    <td class="num"><?= (int)$arPage['page'] ?></td>
                                                    <td><span class="badge badge-review">لوحده</span> <?= count($arPage['alone']) ?> مقطع</td>
                                                    <td><?= Security::e(implode(' · ', array_map($arRow, array_map('strval', $arPage['alone'])))) ?></td>
                                                </tr>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    <?php endif; ?>
                    <?php if ($summaryTableCheck !== []): ?>
                        <details class="qty-fold" data-fold="summary-table-check" style="margin-top:0.75rem;">
                            <summary>جدول المخطط مقابل عدّ المخطط (مراجعة بس، مش بيدخل الكميات)</summary>
                            <p class="form-hint"><?= Security::e(\MiPro\DrawingSummaryCheck::NOTE) ?> الحفرية الترابية من أطوال مقاطع NG برا البرواز، والوصلات من وسوم «SP» برا البرواز (واحدة لكل مكان).</p>
                            <div class="table-wrap">
                                <table class="table rn040-compact-table" id="summary-table-check">
                                    <thead>
                                        <tr><th>صفحة</th><th>البند</th><th>جدول المخطط</th><th>عدّ المخطط</th><th>الفرق</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($summaryTableCheck as $stPage): ?>
                                            <?php foreach ((array)($stPage['compared'] ?? []) as $stRow): ?>
                                                <?php $stDiff = $stRow['difference'] ?? null; ?>
                                                <tr data-summary-key="<?= Security::e((string)($stRow['kind'] ?? '') . ':' . (string)($stRow['size'] ?? '')) ?>">
                                                    <td class="num"><?= (int)($stPage['page'] ?? 0) ?></td>
                                                    <td><strong><?= Security::e((string)($stRow['label'] ?? '')) ?></strong> <span class="form-hint"><?= Security::e((string)($stRow['unit'] ?? '')) ?></span></td>
                                                    <td class="num"><?= Security::e(($stRow['table_value'] ?? null) === null ? '—' : (string)$stRow['table_value']) ?></td>
                                                    <td class="num"><?= Security::e(($stRow['drawing_value'] ?? null) === null ? '—' : (string)$stRow['drawing_value']) ?></td>
                                                    <td>
                                                        <?php if ($stDiff === null): ?>
                                                            <span class="form-hint"><?= Security::e((string)($stRow['coverage'] ?? '')) ?></span>
                                                        <?php elseif (abs((float)$stDiff) <= 0.005): ?>
                                                            <span class="badge badge-approved">مطابق</span>
                                                        <?php else: ?>
                                                            <span class="badge badge-review">فرق <?= Security::e((string)$stDiff) ?></span>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
