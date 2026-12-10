<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/** @var array<int, array<string, mixed>> $rules */
/** @var string $filterPrefix */
/** @var array<int, array<string, mixed>> $recentVersions */
/** @var array{id:int,name:string,username:string,role:string} $currentUser */

$prefixTabs = [
    'all' => 'كل القواعد',
    'K'   => 'K · الكروكي',
    'T'   => 'T · الحفريات والإعادة',
    'V'   => 'V · التحقق والتعارض',
    'S'   => 'S · الاقتراحات',
    'G'   => 'G · بوابات الحوكمة',
];
$sevLabels = [
    'block_approve' => ['يمنع الاعتماد', 'badge-error'],
    'block_155'     => ['يمنع التسليم 155', 'badge-review'],
    'warning'       => ['تنبيه', 'badge-review'],
    'info'          => ['معلومة / اشتقاق', 'badge-neutral'],
];
?>
<div class="page-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.75rem;margin-bottom:1rem;">
    <div>
        <h1 style="margin:0;font-size:1.35rem;">سجل القواعد الموحد (Rule Registry)</h1>
        <p style="margin:0.25rem 0 0;color:var(--muted);font-size:0.88rem;">
            مصدر واحد مُصدَّر بالإصدارات لقواعد K / T / V / S / Q / G · أي تحديث ينشئ إصداراً جديداً و«اقتراحات إعادة حساب» للأوامر المفتوحة فقط دون المساس بالمعتمدة.
        </p>
    </div>
</div>

<nav class="tabs-nav section-tabs" aria-label="فئات القواعد">
    <?php foreach ($prefixTabs as $pKey => $pLbl): ?>
        <a class="tab-link<?= $filterPrefix === $pKey ? ' is-active' : '' ?>" href="<?= Security::e(Helpers::url('/admin/rules' . ($pKey !== 'all' ? ('?prefix=' . $pKey) : ''))) ?>"><?= Security::e($pLbl) ?></a>
    <?php endforeach; ?>
</nav>
<?php
// owner §6.2 (2026-12-10): a READ list; one rule is edited at a time (?edit=RULE_ID shows its form above the list).
// The form and the POST /admin/rules/{id}/update route are unchanged (was: a closed form inside every row — 433 KB, 81 buttons).
$editId = strtoupper(trim((string)($_GET['edit'] ?? '')));
$editRule = null;
foreach ($rules as $r) {
    if ($editId !== '' && strtoupper((string)$r['rule_id']) === $editId) { $editRule = $r; break; }
}
$editUrl = static function (string $rid) use ($filterPrefix): string {
    $qs = ['edit' => $rid];
    if ($filterPrefix !== 'all' && $filterPrefix !== '') { $qs['prefix'] = $filterPrefix; }
    return Helpers::url('/admin/rules') . '?' . http_build_query($qs) . '#rule-edit';
};
?>
<?php if ($editRule !== null): $r = $editRule; $rid = (string)$r['rule_id']; ?>
<section class="card" id="rule-edit" style="margin-bottom:1rem;">
    <div class="card-header" style="display:flex;justify-content:space-between;align-items:center;gap:0.5rem;">
        <h2 class="card-title" style="margin:0;">تعديل <span class="num"><?= Security::e($rid) ?></span> — <?= Security::e((string)$r['title']) ?> <span class="form-hint num">(الحالي v<?= (int)$r['current_version'] ?>)</span></h2>
        <a href="<?= Security::e(Helpers::url('/admin/rules' . ($filterPrefix !== 'all' && $filterPrefix !== '' ? '?prefix=' . rawurlencode($filterPrefix) : ''))) ?>">إلغاء</a>
    </div>
    <div class="card-body">
                                <form method="post" action="<?= Security::e(Helpers::url('/admin/rules/' . rawurlencode($rid) . '/update')) ?>">
                                    <?= Security::csrfField() ?>
                                    <div style="margin-bottom:0.45rem;">
                                        <label style="font-size:0.76rem;font-weight:700;display:block;">المعادلة</label>
                                        <textarea name="formula" rows="2" class="form-control" style="font-size:0.8rem;"><?= Security::e((string)$r['formula']) ?></textarea>
                                    </div>
                                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.4rem;margin-bottom:0.45rem;">
                                        <div>
                                            <label style="font-size:0.76rem;font-weight:700;display:block;">الشدة</label>
                                            <select name="severity" class="form-control" style="font-size:0.8rem;">
                                                <?php foreach ($sevLabels as $sk => [$sl]): ?>
                                                    <option value="<?= Security::e($sk) ?>" <?= $r['severity'] === $sk ? 'selected' : '' ?>><?= Security::e($sl) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div>
                                            <label style="font-size:0.76rem;font-weight:700;display:block;">السماح (مثلاً 0.03)</label>
                                            <input type="text" name="tolerance" class="form-control num" style="font-size:0.8rem;" value="<?= $r['tolerance'] !== null ? Security::e((string)$r['tolerance']) : '' ?>">
                                        </div>
                                    </div>
                                    <div style="margin-bottom:0.45rem;">
                                        <label style="font-size:0.76rem;font-weight:700;display:block;">المرجع (مستند + صفحة + بند)</label>
                                        <input type="text" name="source_ref" class="form-control" style="font-size:0.8rem;" value="<?= Security::e((string)$r['source_ref']) ?>">
                                    </div>
                                    <div style="margin-bottom:0.45rem;">
                                        <label style="font-size:0.76rem;font-weight:700;display:block;">سبب الإصدار الجديد</label>
                                        <input type="text" name="change_note" class="form-control" style="font-size:0.8rem;" required placeholder="مثال: تعديل هامش السماح حسب تعميم SEC">
                                    </div>
                                    <div style="display:flex;justify-content:space-between;align-items:center;">
                                        <label style="font-size:0.78rem;"><input type="checkbox" name="is_active" value="1" <?= (int)$r['is_active'] === 1 ? 'checked' : '' ?>> مفعّلة</label>
                                        <button type="submit" class="btn btn-primary btn-sm">نشر إصدار v<?= (int)$r['current_version'] + 1 ?></button>
                                    </div>
                                </form>
    </div>
</section>
<?php elseif ($editId !== ''): ?>
<div class="alert alert-error">القاعدة <span class="num"><?= Security::e($editId) ?></span> مش في القائمة دي.</div>
<?php endif; ?>

<div class="card" style="margin-bottom:1.25rem;">
    <div class="card-body" style="padding:0;overflow-x:auto;">
        <table class="table" style="width:100%;font-size:0.86rem;">
            <thead>
                <tr>
                    <th style="width:76px;">المعرّف</th>
                    <th style="width:92px;">البدائل</th>
                    <th>القاعدة والمعادلة</th>
                    <th style="width:72px;">الفئة</th>
                    <th style="width:110px;">الشدة</th>
                    <th style="width:76px;">السماح</th>
                    <th style="width:185px;">المرجع الرسمي</th>
                    <th style="width:65px;">الإصدار</th>
                    <th style="width:110px;">إجراء</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rules as $r): ?>
                    <?php
                    $rid = (string)$r['rule_id'];
                    [$sevLbl, $sevCls] = $sevLabels[(string)$r['severity']] ?? [(string)$r['severity'], 'badge-neutral'];
                    $hasRef = trim((string)$r['source_ref']) !== '' && !str_contains((string)$r['source_ref'], 'بلا مرجع');
                    ?>
                    <tr style="<?= (int)$r['is_active'] === 0 ? 'opacity:0.55;' : '' ?>">
                        <td><strong class="num"><?= Security::e($rid) ?></strong></td>
                        <td class="num" style="color:var(--muted);"><?= Security::e((string)($r['aliases'] ?: '—')) ?></td>
                        <td>
                            <div style="font-weight:700;"><?= Security::e((string)$r['title']) ?></div>
                            <div style="color:var(--muted);font-size:0.79rem;margin-top:0.2rem;"><?= Security::e((string)$r['formula']) ?></div>
                        </td>
                        <td><span class="badge <?= $r['confidence_tier'] === 'A' ? 'badge-approved' : ($r['confidence_tier'] === 'B' ? 'badge-info' : 'badge-review') ?>"><?= Security::e((string)$r['confidence_tier']) ?></span></td>
                        <td><span class="badge <?= $sevCls ?>"><?= Security::e($sevLbl) ?></span></td>
                        <td class="num"><?= $r['tolerance'] !== null ? Security::e((string)((float)$r['tolerance'] * 100) . '%') : '—' ?></td>
                        <td style="font-size:0.78rem;<?= !$hasRef ? 'color:#b45309;font-weight:600;' : '' ?>">
                            <?= Security::e((string)($r['source_ref'] ?: 'بلا مرجع (فئة C)')) ?>
                        </td>
                        <td class="num"><strong>v<?= (int)$r['current_version'] ?></strong></td>
                        <td>
                            <a href="<?= Security::e($editUrl($rid)) ?>"<?= $editId === strtoupper($rid) ? ' aria-current="true"' : '' ?>>تعديل / إصدار</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($recentVersions !== []): ?>
<div class="card">
    <div class="card-header"><h2 class="card-title" style="font-size:1rem;">أحدث إصدارات سجل القواعد</h2></div>
    <div class="card-body" style="padding:0;overflow-x:auto;">
        <table class="table" style="width:100%;font-size:0.82rem;">
            <thead>
                <tr><th>القاعدة</th><th>الإصدار</th><th>ملاحظة التغيير</th><th>المرجع</th><th>التاريخ</th></tr>
            </thead>
            <tbody>
                <?php foreach ($recentVersions as $rv): ?>
                    <tr>
                        <td class="num"><strong><?= Security::e((string)$rv['rule_id']) ?></strong></td>
                        <td class="num">v<?= (int)$rv['version_no'] ?></td>
                        <td><?= Security::e((string)($rv['change_note'] ?? '')) ?></td>
                        <td><?= Security::e((string)$rv['source_ref']) ?></td>
                        <td class="num"><?= Security::e((string)$rv['created_at']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
