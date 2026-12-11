<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\DocumentRepository;
use MiPro\Helpers;
use MiPro\LifecycleRepository;
use MiPro\Security;
use MiPro\TrenchCalcEngine;

/** @var array<string, mixed>|null $olapJob staged أولاب job of this order (WorkOrderRepository::findOlapJob) */
$olapJob = $olapJob ?? null;
// 1.11 (USER_INPUT_AUDIT #21/#22): fields OLAP has are shown read-only (never posted) with their source; the rest stay
// typed and say «لا يوجد في أولاب».
$lcOlap = LifecycleRepository::olapValues($olapJob);
$lcSrc = Helpers::canSeeTech() // batch 28b: file names / sha256 for the owner only; the employee reads «من تقرير أولاب الرسمي»
    ? ' title="المصدر: أولاب (OLAP) — موقف أوامر عمل مقاول' . ($olapJob !== null && !empty($olapJob['source_files']) ? ' · ' . Security::e((string)$olapJob['source_files']) : '') . ' — لا يُعدل يدوياً"'
    : ' title="من تقرير أولاب الرسمي — لا يُعدل يدوياً"';
$lcNoOlap = $olapJob !== null ? ' (لا يوجد في أولاب — يدوي)' : '';
$lcField = static function (string $name, string $label, string $current, string $attrs = '') use ($lcOlap, $lcSrc, $lcNoOlap): string {
    if (isset($lcOlap[$name])) {
        return '<label class="form-label">' . Security::e($label) . ' (من أولاب)</label>'
            . '<input class="input" type="text" value="' . Security::e($lcOlap[$name]) . '" dir="ltr" readonly' . $lcSrc . '>';
    }
    return '<label class="form-label">' . Security::e($label) . Security::e($lcNoOlap) . '</label>'
        . '<input class="input" type="text" name="' . Security::e($name) . '" value="' . Security::e($current) . '" dir="ltr"' . $attrs . '>';
};
$lcDate = ' inputmode="numeric" pattern="[0-9]{4}-[0-9]{2}-[0-9]{2}" placeholder="YYYY-MM-DD" maxlength="10"';
$lcNum = ' inputmode="decimal"';
$cleanLogText = static function (?string $raw): string {
    $text = trim((string)($raw ?? ''));
    if ($text === '') {
        return '';
    }
    $text = (string)preg_replace('/docs\/[A-Za-z0-9_.\-\/]+\.md(?:\s*§[0-9A-Za-z.\-]+)?/u', 'المرجع المعتمد', $text);
    $text = (string)preg_replace('/\bdata\.migration[_0-9A-Za-z-]*\b/i', 'تحديث بيانات', $text);
    $text = (string)preg_replace('/\bmigration[_\s-]*\d+\b/i', 'تحديث بيانات', $text);
    $text = (string)preg_replace('/\bmigrations?\b/i', 'تحديث بيانات', $text);
    $text = (string)preg_replace('/(?:على|on)\s+live\b/iu', 'على النظام', $text);
    $text = (string)preg_replace('/\blive\b/i', 'النظام', $text);
    $text = (string)preg_replace('/\s{2,}/u', ' ', $text);
    return Helpers::plain($text); // batch 28b: rule / question codes, OLAP, «المحرك» out of what the employee reads
};
$cleanEventLabel = static function (string $eventType): string {
    if (stripos($eventType, 'migration') !== false) {
        return 'تحديث بيانات معتمد';
    }
    return $eventType;
};
?>
            <!-- ========================================================= -->
            <!-- TAB 6: التسليم والسجل (RN-040 §2.4: جدول الإصدارات + مسودة) -->
            <!-- ========================================================= -->
            <div class="sub-card" style="margin-bottom:1.1rem;">
                <div class="section-toolbar" style="margin-bottom:0.75rem;">
                    <div>
                        <h2 class="card-title" style="display:flex; align-items:center; gap:0.5rem; flex-wrap:wrap;">
                            <span>إصدارات وملفات التسليم</span>
                            <?php if ($isLocked): ?>
                                <span class="badge badge-approved">معتمد v<?= Security::e($versionNo) ?></span>
                            <?php else: ?>
                                <span class="badge badge-review">مسودة غير معتمدة (v<?= Security::e($versionNo) ?>)</span>
                            <?php endif; ?>
                        </h2>
                        <span class="form-hint">كل إصدار معتمد يحتفظ بإجمالياته؛ غير المعتمد يحمل علامة «مسودة».</span>
                    </div>
                </div>

                <!-- owner 2026-12-08 (قاعدة البساطة): every export has ONE place — here, once (not per version row: the
                     links always export the order's current state). «طباعة الشهادة» lives in tab «المقايسة». -->
                <div class="form-hint" id="delivery-files" style="margin-bottom:0.65rem;">
                    <strong>ملفات التسليم (v<?= Security::e($versionNo) ?><?= $isLocked ? '' : ' — مسودة' ?>):</strong>
                    <a class="action-link" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/full-pack')) ?>" target="_blank" rel="noopener">النموذج الرسمي</a>
                    · <a class="action-link" data-issued-aware href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/xlsx')) ?>">Excel</a>
                    · <a class="action-link" data-issued-aware href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/print')) ?>" target="_blank" rel="noopener">PDF</a>
                    · <a class="action-link" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/export/form155')) ?>" target="_blank" rel="noopener">معاينة 155</a>
                </div>
                <script>
                // owner 2026-12-09: Excel / PDF print «كمية المستودع» only when the materials tab's toggle is on (same key as tabs/materials.php)
                (function () {
                    var on = false;
                    try { on = localStorage.getItem(<?= json_encode('mipro.materials.showIssued.u' . (int)(\MiPro\Auth::user()['id'] ?? 0)) ?>) === '1'; } catch (e) {}
                    if (!on) return;
                    document.querySelectorAll('a[data-issued-aware]').forEach(function (a) {
                        var u = new URL(a.href, location.href);
                        u.searchParams.set('issued', '1');
                        a.href = u.pathname + u.search;
                    });
                })();
                </script>

                <div class="table-wrap">
                    <table class="table rn040-compact-table">
                        <thead>
                            <tr>
                                <th>الإصدار</th>
                                <th>المعتمِد</th>
                                <th>التاريخ</th>
                                <th>إجمالي المقاول</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$isLocked): ?>
                                <tr>
                                    <td><span class="code">v<?= Security::e($versionNo) ?></span> <span class="badge badge-review">مسودة</span></td>
                                    <td>—</td>
                                    <td class="num"><?= Security::e(Helpers::formatDateTime((string)$order['updated_at'])) ?></td>
                                    <td class="num"><?= Security::e(Helpers::formatMoney($contractorTotal)) ?></td>
                                </tr>
                            <?php endif; ?>
                            <?php foreach ($versions as $ver): ?>
                                <tr>
                                    <td><span class="code">v<?= Security::e((int)$ver['version_no']) ?></span> <span class="badge badge-approved">معتمد</span></td>
                                    <td><?= Security::e((string)($ver['approver_name'] ?: '—')) ?></td>
                                    <td class="num"><?= Security::e(Helpers::formatDateTime((string)$ver['approved_at'])) ?></td>
                                    <td class="num"><?= Security::e(Helpers::formatMoney($ver['contractor_total'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if (is_array($approvalAuthority)): ?>
                    <div class="form-hint" style="margin-top:0.65rem;">
                        <strong>صلاحية الاعتماد (3-2-2):</strong> <?= Security::e((string)$approvalAuthority['level']) ?> — <?= Security::e((string)$approvalAuthority['note']) ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Status Transition Form (Zero-Compromise: RBAC-Gated, No Unsafe Force Bypass) -->
            <form class="status-bar" method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/status')) ?>" style="margin-bottom:1.25rem;">
                <?= Security::csrfField() ?>
                <div class="form-group">
                    <label class="form-label" for="to_status">تغيير الحالة</label>
                    <select class="select" id="to_status" name="to_status">
                        <option value="review" <?= $currentStatus === 'review' ? 'selected' : '' ?>>تحتاج مراجعة</option>
                        <option value="ready" <?= $currentStatus === 'ready' ? 'selected' : '' ?>>جاهزة للاعتماد</option>
                        <?php if (Auth::can('orders.approve')): ?>
                            <option value="approved" <?= $currentStatus === 'approved' ? 'selected' : '' ?>>معتمدة (يُشترط 0 أخطاء حرجة)</option>
                        <?php endif; ?>
                    </select>
                </div>
                <div class="form-group note-group">
                    <label class="form-label" for="note">ملاحظة التغيير / الاعتماد</label>
                    <input class="input" type="text" id="note" name="note" maxlength="1000" placeholder="وثّق سبب التغيير أو الاعتماد...">
                </div>
                <button type="submit" class="btn btn-primary">تحديث الحالة</button>
            </form>

            <!-- End-to-End Financial Lifecycle: Certificate -> Extract -> Collection -->
            <div class="sub-card" style="margin-bottom:1.25rem;">
                <div class="section-toolbar" style="margin-bottom:0.75rem;">
                    <div>
                        <h3 class="card-title">دورة الشهادة والمستخلص والتحصيل</h3>
                        <span class="form-hint">كل حدث يحتفظ بتاريخه المستقل؛ الحقول الفارغة تبقى فارغة دون تحويلها لأصفار.</span>
                    </div>
                    <span class="badge badge-approved">
                        <?= Security::e(LifecycleRepository::statusLabel((string)($lifecycle['collection_status'] ?? 'pending'))) ?>
                    </span>
                </div>

                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/lifecycle/save')) ?>">
                    <?= Security::csrfField() ?>
                    <div class="form-grid-4">
                        <div class="form-group">
                            <?= $lcField('certificate_no', 'رقم الشهادة (Certificate)', (string)($lifecycle['certificate_no'] ?? '')) ?>
                        </div>
                        <div class="form-group">
                            <?= $lcField('certificate_date', 'تاريخ الشهادة', (string)($lifecycle['certificate_date'] ?? ''), $lcDate) ?>
                        </div>
                        <div class="form-group">
                            <?= $lcField('certificate_amount', 'قيمة الشهادة (ر.س)', ($lifecycle['certificate_amount'] ?? null) !== null ? (string)$lifecycle['certificate_amount'] : '', $lcNum) ?>
                        </div>
                        <div class="form-group">
                            <?= $lcField('extract_no', 'رقم المستخلص (Extract)', (string)($lifecycle['extract_no'] ?? '')) ?>
                        </div>

                        <div class="form-group">
                            <?= $lcField('extract_date', 'تاريخ المستخلص', (string)($lifecycle['extract_date'] ?? ''), $lcDate) ?>
                        </div>
                        <div class="form-group">
                            <?= $lcField('extract_amount', 'قيمة المستخلص قبل الضريبة', ($lifecycle['extract_amount'] ?? null) !== null ? (string)$lifecycle['extract_amount'] : '', $lcNum) ?>
                        </div>
                        <div class="form-group">
                            <label class="form-label">الضريبة % (فارغ = <?= Security::e(number_format(CalculationEngine::DEFAULT_VAT_RATE, 0)) ?>) / الخصم (ر.س)</label>
                            <div style="display:flex; gap:0.4rem;">
                                <?php
                                // L3: no lifecycle row yet → the order's stored rate (work_orders.vat_rate), not an empty box.
                                // M1: an approved order's rate is locked (read-only here; the server ignores a posted value).
                                $lcVatShown = $lifecycle['vat_rate'] ?? ($order['vat_rate'] ?? null);
                                $lcVatLocked = (string)($order['status'] ?? '') === 'approved';
                                ?>
                                <input class="input" type="text" inputmode="decimal" name="vat_rate" value="<?= $lcVatShown !== null ? Security::e((string)$lcVatShown) : '' ?>" placeholder="<?= Security::e(number_format(CalculationEngine::DEFAULT_VAT_RATE, 0)) ?>" dir="ltr" style="width:85px;"<?= $lcVatLocked ? ' readonly title="الأمر معتمد — نسبة الضريبة مقفلة (إجماليات النسخة المعتمدة ما بتتغيرش)"' : ' title="ضريبة القيمة المضافة %: اختياري — فارغ = ' . Security::e(number_format(CalculationEngine::DEFAULT_VAT_RATE, 0)) . '% بالقاعدة، و0 مسموح (معفى)، من 0 لـ 100 — أي تعديل بيتسجل في سجل التدقيق"' ?>>
                                <input class="input" type="text" inputmode="decimal" name="deduction_amount" value="<?= Security::e((string)($lifecycle['deduction_amount'] ?? ($order['deduction_amount'] ?? 0))) ?>" dir="ltr" style="flex:1;" title="الخصم: لا يوجد مصدر رسمي له في أولاب — إدخال يدوي">
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label">صافي المستحق شامل الضريبة</label>
                            <input class="input" type="text" value="<?= ($lifecycle['net_payable'] ?? null) !== null ? Security::e(Helpers::formatMoney($lifecycle['net_payable'])) : '—' ?>" dir="ltr" readonly>
                        </div>

                        <div class="form-group">
                            <label class="form-label">المبلغ المحصّل (ر.س)</label>
                            <input class="input" type="text" inputmode="decimal" step="0.01" min="0" name="collected_amount" value="<?= Security::e(($lifecycle['collected_amount'] ?? null) !== null ? (string)$lifecycle['collected_amount'] : '') ?>" dir="ltr">
                        </div>
                        <div class="form-group">
                            <label class="form-label">تاريخ التحصيل</label>
                            <input class="input" type="text" inputmode="numeric" pattern="[0-9]{4}-[0-9]{2}-[0-9]{2}" placeholder="YYYY-MM-DD" maxlength="10" name="collection_date" value="<?= Security::e((string)($lifecycle['collection_date'] ?? '')) ?>" dir="ltr">
                        </div>
                        <div class="form-group">
                            <label class="form-label">مرجع سند/حوالة SEC <span style="color:var(--danger-text);">*</span></label>
                            <input class="input" type="text" name="payment_evidence_ref" value="<?= Security::e((string)($lifecycle['payment_evidence_ref'] ?? '')) ?>" placeholder="إلزامي لتسجيل التحصيل (رقم سند الدفع SEC)" dir="ltr">
                        </div>
                        <div class="form-group">
                            <label class="form-label">ملاحظات مالية / التحصيل</label>
                            <input class="input" type="text" name="notes" value="<?= Security::e((string)($lifecycle['notes'] ?? '')) ?>" placeholder="ملاحظات المستخلص أو التحصيل...">
                        </div>
                    </div>
                    <?php if (Auth::can('lifecycle.edit')): ?>
                        <div class="form-actions" style="margin-top:0.75rem; display:flex; gap:0.5rem; flex-wrap:wrap;">
                            <button type="submit" class="btn btn-primary btn-sm">حفظ بيانات الشهادة والمستخلص والتحصيل</button>
                        </div>
                    <?php endif; ?>
                </form>
            </div>

            <!-- 12-Stage Operational Lifecycle Tracker (Tracking & Recording Only — SEC Planning Approves) -->
            <?php
            $curOpStage = (string)($order['operational_stage'] ?? 'prep_boq');
            $curOpNum   = LifecycleRepository::OPERATIONAL_STAGES[$curOpStage]['num'] ?? 4;
            ?>
            <div class="sub-card" style="border-right:4px solid var(--navy, #0B1F3A);">
                <div class="section-toolbar" style="margin-bottom:0.65rem;">
                    <div>
                        <h3 class="card-title"><?= Helpers::icon('gauge') ?> مسار المتابعة التشغيلي (12 مرحلة — من الإسناد حتى التحصيل)</h3>
                        <span class="form-hint">MI PRO يوثّق ويتابع الحالة فقط · اعتماد التخطيط يتم لدى الشركة السعودية للكهرباء (SEC) · ولا يُغلق التحصيل دون مرجع سند SEC.</span>
                    </div>
                    <span class="badge badge-ready"><?= Security::e(LifecycleRepository::operationalStageLabel($curOpStage)) ?> (<?= Security::e($curOpNum) ?>/12)</span>
                </div>

                <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(150px, 1fr)); gap:0.45rem; margin-bottom:0.9rem;">
                    <?php foreach (LifecycleRepository::OPERATIONAL_STAGES as $stKey => $stMeta): ?>
                        <?php
                        $stDone = $stMeta['num'] < $curOpNum;
                        $stNow  = $stKey === $curOpStage;
                        $bg = $stNow ? 'var(--navy)' : ($stDone ? 'var(--approved-bg)' : 'var(--surface-muted)');
                        $fg = $stNow ? '#fff' : ($stDone ? 'var(--approved-text)' : 'var(--text-soft)');
                        $bd = $stNow ? 'var(--sem-teal)' : ($stDone ? 'var(--approved-border)' : 'var(--border)');
                        ?>
                        <div style="padding:0.45rem 0.6rem; border-radius:9px; border:1px solid <?= $bd ?>; background:<?= $bg ?>; color:<?= $fg ?>; font-size:0.78rem; font-weight:<?= ($stNow || $stDone) ? '700' : '500' ?>;">
                            <span class="num"><?= $stDone ? '✓' : Security::e($stMeta['num']) ?>.</span>
                            <?= Security::e($stMeta['label']) ?>
                        </div>
                    <?php endforeach; ?>
                </div>

                <p class="form-hint" style="margin:0 0 0.65rem;">
                    <?php if ($olapJob !== null && trim((string)($olapJob['wo_status'] ?? '')) !== ''): ?>
                        موقف أمر العمل في أولاب: <strong><?= Security::e((string)$olapJob['wo_status']) ?></strong>
                        <?php if (!empty($olapJob['last_action'])): ?> · آخر إجراء: <?= Security::e((string)$olapJob['last_action']) ?><?php if (!empty($olapJob['last_action_at'])): ?> (<span class="num"><?= Security::e((string)$olapJob['last_action_at']) ?></span>)<?php endif; ?><?php endif; ?> ·
                    <?php endif; ?>
                    مرجع سند الدفع SEC (شرط «التحصيل والإغلاق») يُسجَّل في «دورة الشهادة والمستخلص والتحصيل» أعلاه.
                </p>
                <?php
                // batch 35 (owner's spec §4): the closure engine's 4 alerts — read only, never a status / readiness / blocker.
                // Only the fields MI PRO has with a source are filled (LifecycleRepository::closureRecord); an alert that
                // needs a HORUS-register field is not computed and says so in one plain line.
                $closureRec = LifecycleRepository::closureRecord($order, $olapJob);
                $closureAlerts = LifecycleRepository::closureAlerts($closureRec, date('Y-m-d'));
                $closureOn = array_filter($closureAlerts, static fn(array $a): bool => $a['state'] === 'on');
                $closureHorus = array_filter($closureAlerts, static fn(array $a): bool => array_intersect($a['missing'], LifecycleRepository::CLOSURE_HORUS_FIELDS) !== []);
                $closureOther = array_filter($closureAlerts, static fn(array $a): bool => $a['state'] === 'unknown' && array_intersect($a['missing'], LifecycleRepository::CLOSURE_HORUS_FIELDS) === []);
                // batch 35 review: the «needs the HORUS register» line is for the owner only (canSeeTech); an employee sees
                // nothing when no alert can be computed, and the internal name never reaches him
                $closureTech = Helpers::canSeeTech();
                $closureComputed = count(array_filter($closureAlerts, static fn(array $a): bool => $a['state'] !== 'unknown'));
                ?>
                <?php if ($closureTech || $closureComputed > 0): ?>
                <div class="form-hint" style="margin:0 0 0.65rem;" data-closure-alerts="<?= count($closureOn) ?>">
                    <strong>تنبيهات الإغلاق (عرض بس):</strong>
                    <?php foreach ($closureOn as $ca): ?><span class="badge badge-review" data-closure-alert-on><?= Security::e($ca['label']) ?></span> <?php endforeach; ?>
                    <?php if ($closureOn === [] && count($closureHorus) + count($closureOther) < count($closureAlerts)): ?>مفيش تنبيه.<?php endif; ?>
                    <?php if ($closureTech && $closureHorus !== []): ?>
                        <span data-closure-horus="<?= count($closureHorus) ?>"><?= Security::e(implode('، ', array_column($closureHorus, 'label'))) ?>: التنبيهات دي محتاجة حالة سجل HORUS، ومش موجودة في النظام.</span>
                    <?php endif; ?>
                    <?php if ($closureOther !== []): ?>
                        <span><?= Security::e(implode('، ', array_column($closureOther, 'label'))) ?>: ناقص تاريخ الإسناد أو قيمة الشهادة من أولاب.</span>
                    <?php endif; ?>
                    <?= Helpers::techDetails([
                        'المصدر' => 'CLAUDE_INTEGRATION_PROMPT.md §4 · LifecycleRepository::closureAlerts',
                        'الربط' => ['certificate_amount = olap_work_orders.certificate_amount', 'estimated_amount = work_orders.contractor_total (' . LifecycleRepository::CLOSURE_ESTIMATED_PROVISIONAL . ')', 'assigned_date = olap_work_orders.delivered_to_contractor_at'],
                        'من سجل HORUS (مش موجود)' => LifecycleRepository::CLOSURE_HORUS_FIELDS,
                        'القيم' => json_encode(array_filter($closureRec, static fn($v): bool => $v !== null), JSON_UNESCAPED_UNICODE),
                    ]) ?>
                </div>
                <?php endif; ?>
                <?php if (Auth::can('lifecycle.edit')): ?>
                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/stage/update')) ?>" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:0.6rem; align-items:end; margin:0;">
                        <?= Security::csrfField() ?>
                        <div class="form-group" style="margin:0;">
                            <label class="form-label">المرحلة الحالية</label>
                            <select name="operational_stage" class="select">
                                <?php foreach (LifecycleRepository::OPERATIONAL_STAGES as $stKey => $stMeta): ?>
                                    <option value="<?= Security::e($stKey) ?>" <?= $curOpStage === $stKey ? 'selected' : '' ?>>
                                        <?= Security::e($stMeta['num']) ?>. <?= Security::e($stMeta['label']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group" style="margin:0;">
                            <?php $olapParty = trim((string)($olapJob['current_party'] ?? '')); ?>
                            <?php if ($olapParty !== ''): ?>
                                <label class="form-label">المسؤول / الجهة الحالية (من أولاب)</label>
                                <input class="input" type="text" value="<?= Security::e($olapParty) ?>" readonly<?= $lcSrc ?>>
                            <?php else: ?>
                                <label class="form-label">المسؤول / الجهة الحالية<?= Security::e($lcNoOlap) ?></label>
                                <input class="input" type="text" name="stage_owner" value="<?= Security::e((string)($order['stage_owner'] ?? '')) ?>" placeholder="مثال: استشاري جدة / التخطيط SEC">
                            <?php endif; ?>
                        </div>
                        <div>
                            <button type="submit" class="btn btn-primary btn-sm" style="min-height:40px; width:100%;">تحديث المرحلة</button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>

            <?php if ($decisions !== []): ?>
                <div class="sub-card">
                    <h3 class="card-title" style="margin-bottom:0.7rem;">القرارات المسجّلة على التنبيهات (<?= Security::e(count($decisions)) ?>)</h3>
                    <div class="log-list">
                        <?php foreach ($decisions as $dec): ?>
                            <div class="log-item">
                                <div class="log-top">
                                    <span class="badge badge-neutral">قرار</span>
                                    <span class="log-meta">بواسطة <strong><?= Security::e((string)($dec['user_name'] ?: '—')) ?></strong> · <span class="num"><?= Security::e(Helpers::formatDateTime((string)$dec['created_at'])) ?></span></span>
                                </div>
                                <p class="log-note"><?= Security::e($cleanLogText((string)$dec['decision_note'])) ?></p>
                                <?= Helpers::techDetails(['القاعدة' => (string)$dec['rule_code'], 'النص الأصلي' => (string)$dec['decision_note']]) ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <h3 class="card-title" style="margin:1.25rem 0 0.85rem;">سجل التدقيق والحالات</h3>
            <?php if ($logs === []): ?>
                <div class="empty-state" style="padding:1.5rem;">
                    <h3>لا توجد سجلات بعد</h3>
                </div>
            <?php else: ?>
                <div class="log-list">
                    <?php foreach ($logs as $entry): ?>
                        <?php
                        $fromMeta = $entry['from_status'] !== null ? Helpers::statusMeta((string)$entry['from_status']) : null;
                        $toMeta = Helpers::statusMeta((string)$entry['to_status']);
                        ?>
                        <article class="log-item">
                            <div class="log-top">
                                <div class="log-transition">
                                    <?php if ($fromMeta !== null): ?>
                                        <span class="badge <?= Security::e($fromMeta['class']) ?>"><?= Security::e($fromMeta['label']) ?></span>
                                        <span>←</span>
                                    <?php else: ?>
                                        <span class="badge badge-neutral">إنشاء الأمر</span>
                                        <span>←</span>
                                    <?php endif; ?>
                                    <span class="badge <?= Security::e($toMeta['class']) ?>"><?= Security::e($toMeta['label']) ?></span>
                                </div>
                                <div class="log-meta">
                                    بواسطة <strong><?= Security::e((string)($entry['user_name'] ?: 'مستخدم')) ?></strong>
                                    · <span class="num"><?= Security::e(Helpers::formatDateTime((string)$entry['created_at'])) ?></span>
                                </div>
                            </div>
                            <?php if (!empty($entry['note'])): ?>
                                <p class="log-note"><?= Security::e($cleanLogText((string)$entry['note'])) ?></p>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($auditEvents !== []): ?>
                <h3 class="card-title" style="margin:1.25rem 0 0.85rem;">سجل التدقيق غير القابل للمحو (<?= Security::e(count($auditEvents)) ?>)</h3>
                <div class="table-wrap" style="margin-bottom:1.25rem;">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>الوقت</th>
                                <th>المستخدم / الدور</th>
                                <th>الحدث</th>
                                <th>السبب / التفاصيل</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($auditEvents as $ae): ?>
                                <tr>
                                    <td class="num"><?= Security::e(Helpers::formatDateTime((string)$ae['created_at'])) ?></td>
                                    <td><?= Security::e((string)($ae['actor_name'] ?: 'النظام')) ?> <span class="form-hint">(<?= Security::e(Auth::roleLabel((string)$ae['actor_role'])) ?>)</span></td>
                                    <td><span class="code"><?= Security::e($cleanEventLabel((string)$ae['event_type'])) ?></span></td>
                                    <td><?= Security::e($cleanLogText((string)($ae['reason'] ?? '')) ?: '—') ?><?= Helpers::techDetails(['إصدار الحساب' => (string)$ae['engine_version'], 'النص الأصلي' => (string)($ae['reason'] ?? '')]) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if (Auth::can('orders.delete')): ?>
                <div style="margin-top:1.75rem; padding-top:1rem; border-top:1px solid var(--border); display:flex; justify-content:flex-end;">
                    <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/delete')) ?>" onsubmit="return confirm('هل أنت متأكد من حذف أمر العمل رقم <?= Security::e((string)$order['wo_number']) ?> نهائياً مع كافة مرفقاته؟');" style="margin:0;">
                        <?= Security::csrfField() ?>
                        <button type="submit" class="btn btn-danger-outline btn-sm">حذف أمر العمل نهائياً</button>
                    </form>
                </div>
            <?php endif; ?>
