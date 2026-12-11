<?php
declare(strict_types=1);

use MiPro\ContractsHubRepository;
use MiPro\Helpers;
use MiPro\Security;
use MiPro\TrenchCalcEngine;

/**
 * «الكتالوج الهندسي الشامل» (owner's page mi_pro_2021_2026_2.html, 2026-12-10) — the read-only tabs of section
 * «العقود والأسعار والتحويل». Data from our tables / engine (ContractsHubRepository); nothing here writes.
 *
 * @var string $hubTab
 * @var string $q
 */
$q = (string)($q ?? '');
$hubUrl = static function (array $params): string {
    $params = array_filter($params, static fn($v): bool => $v !== '' && $v !== null && $v !== 1);
    return Helpers::url('/contracts') . '?' . http_build_query($params);
};
$fmtQty = static fn($v): string => rtrim(rtrim(number_format((float)$v, 3, '.', ','), '0'), '.');
$money = static fn($v): string => $v === null ? '—' : Helpers::formatMoney($v);
$searchForm = static function (string $tab, string $q, string $placeholder): void { ?>
    <form method="get" action="<?= Security::e(Helpers::url('/contracts')) ?>" class="hub-search" role="search">
        <input type="hidden" name="tab" value="<?= Security::e($tab) ?>">
        <input class="input" type="search" name="q" value="<?= Security::e($q) ?>" placeholder="<?= Security::e($placeholder) ?>" aria-label="بحث">
        <button type="submit" class="btn btn-primary btn-sm">بحث</button>
        <?php if ($q !== ''): ?><a class="hub-clear" href="<?= Security::e(Helpers::url('/contracts') . '?tab=' . rawurlencode($tab)) ?>">مسح البحث</a><?php endif; ?>
    </form>
<?php };
$pager = static function (array $paged, callable $url): void {
    if ($paged['pages'] <= 1) {
        return;
    } ?>
    <div class="hub-pager">
        <?php if ($paged['page'] > 1): ?><a class="btn btn-secondary btn-sm" href="<?= Security::e($url($paged['page'] - 1)) ?>">السابق</a><?php endif; ?>
        <span class="form-hint">صفحة <?= (int)$paged['page'] ?> من <?= (int)$paged['pages'] ?> · <?= number_format((int)$paged['total']) ?> سطر</span>
        <?php if ($paged['page'] < $paged['pages']): ?><a class="btn btn-secondary btn-sm" href="<?= Security::e($url($paged['page'] + 1)) ?>">التالي</a><?php endif; ?>
    </div>
<?php };
// batch 35: $wc = ContractsHubRepository::classifyWorkOrder (the spec's sets) — division and «النوع إ», with the optional
// consultant name («SEC» = X); display only
$classifyCard = static function (string $tab, string $code, ?array $t, string $consName = '', ?array $wc = null) { ?>
    <section class="card hub-card" id="hub-classify" data-hub-classify="<?= $t === null ? '' : Security::e($t['code']) ?>">
        <div class="card-header"><h2 class="card-title">حاسبة التصنيف: نوع الأمر ← رمز الاستشاري والقسم والنطاق</h2></div>
        <div class="card-body">
            <form method="get" action="<?= Security::e(Helpers::url('/contracts')) ?>#hub-classify" class="hub-search">
                <input type="hidden" name="tab" value="<?= Security::e($tab) ?>">
                <input class="input num" type="text" name="code" value="<?= Security::e($code) ?>" placeholder="نوع الأمر (مثلاً 801) أو رمز الاستشاري (912)" aria-label="الرمز" dir="ltr" inputmode="numeric">
                <input class="input" type="text" name="cons_name" value="<?= Security::e($consName) ?>" placeholder="اسم الاستشاري (اختياري، مثلاً SEC)" aria-label="اسم الاستشاري" maxlength="80">
                <button type="submit" class="btn btn-primary btn-sm">صنّف</button>
            </form>
            <?php if ($code !== '' && $t === null): ?>
                <p class="hub-note hub-note-warn">الرمز <strong dir="ltr"><?= Security::e($code) ?></strong> مش موجود في <?= Helpers::canSeeTech() ? 'olap_wo_types' : 'أنواع أوامر أولاب' ?> ولا في رموز الاستشاري.</p>
                <?php if ($wc !== null): ?><p class="hub-note" data-hub-work-class="<?= Security::e($wc['consultant_code']) ?>">القسم: <?= Security::e($wc['division']) ?> · رمز الاستشاري: <?= Security::e($wc['consultant_code'] === 'X' ? 'X — ' . $wc['consultant_label'] : $wc['consultant_label']) ?></p><?php endif; ?>
            <?php elseif ($t !== null): ?>
                <dl class="hub-dl">
                    <div><dt>نوع الأمر</dt><dd><strong class="num" dir="ltr"><?= Security::e($t['code']) ?></strong> — <?= Security::e($t['name']) ?></dd></div>
                    <?php if ($wc !== null): // the spec's sets; the owner file's columns stay below for comparison ?>
                    <div data-hub-work-class="<?= Security::e($wc['consultant_code']) ?>"><dt>رمز الاستشاري (النوع إ)</dt><dd><strong class="num" dir="ltr"><?= Security::e($wc['consultant_code']) ?></strong> <?= Security::e($wc['consultant_label'] !== $wc['consultant_code'] ? $wc['consultant_label'] : '') ?><?= $wc['basis'] === 'sec_name' ? ' <span class="form-hint">(لأن اسم الاستشاري SEC)</span>' : '' ?></dd></div>
                    <div><dt>القسم / النطاق</dt><dd><?= Security::e($wc['division'] . ' / ' . ($wc['scope'] ?: '—')) ?></dd></div>
                    <?php else: ?>
                    <div><dt>رمز الاستشاري</dt><dd><strong class="num" dir="ltr"><?= Security::e($t['cons'] ?: '—') ?></strong> <?= Security::e($t['cons_desc']) ?></dd></div>
                    <div><dt>القسم / النطاق</dt><dd><?= Security::e(($t['division'] ?: '—') . ' / ' . ($t['scope'] ?: '—')) ?></dd></div>
                    <?php endif; ?>
                    <div><dt>مجموعة الاستشاري</dt><dd><?= Security::e($t['cons_group'] ?: '—') ?></dd></div>
                    <div><dt>فيه حفرية؟</dt><dd><?= Security::e($t['excavation'] ?: '—') ?></dd></div>
                    <div><dt>أوامر في أولاب</dt><dd class="num"><?= number_format($t['olap_count']) ?></dd></div>
                    <div><dt>سيناريو المقايسة</dt><dd><?= Security::e($t['scenario'] !== '' ? $t['scenario'] . ' (' . $t['mapping'] . ')' : '— (' . $t['mapping'] . ')') ?></dd></div>
                </dl>
                <?php if (Helpers::canSeeTech()): ?>
                <p class="form-hint">نوع الأمر وعدد أوامره من olap_wo_types؛ القسم ورمز الاستشاري بقواعد ContractsHubRepository::classifyWorkOrder (مواصفة التكامل §2)؛ النطاق والحفرية ومجموعة الاستشاري من <?= Security::e(ContractsHubRepository::OWNER_SOURCE) ?> (مفيش جدول رسمي عندنا بيحفظهم).</p>
                <?php else: ?>
                <p class="form-hint">نوع الأمر وعدد أوامره من تقارير أولاب؛ القسم ورمز الاستشاري بقواعد المالك للتصنيف؛ النطاق والحفرية من ملف المالك. ده عرض بس، ومش بيغيّر أي أمر ولا سعر.</p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
<?php };
?>

<div class="page-header">
    <div>
        <h1 class="page-title">الكتالوج الهندسي الشامل للعقد الموحد</h1>
        <p class="page-desc">العقود والأسعار والتحويل: رمز المقاول ↔ الاستشاري، والتقسيمات، والقوائم الرسمية، وقاعدة الكميات، والحاسبات — كله من جداولنا ومحرّكنا، عرض بس</p>
    </div>
</div>
<?php require __DIR__ . '/../partials/contracts_tabs.php'; ?>

<section class="card hub-panel" data-hub-panel="<?= Security::e($hubTab) ?>">
<?php switch ($hubTab):
case 'assemblies':
    $paged = $paged ?? ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1]; ?>
    <div class="card-header hub-panel-head">
        <h2 class="card-title">البنود التجميعية (Assemblies) + مكوّناتها (BOM)</h2>
        <?php $searchForm('assemblies', $q, 'رقم التجميعة أو وصفها أو كود مادة في الـ BOM'); ?>
    </div>
    <p class="hub-note hub-note-warn" data-hub-reference-only>مرجع عرض بس، من <?= Security::e(ContractsHubRepository::OWNER_SOURCE) ?>: <strong>مش داخل في أي حساب ولا اقتراح</strong> لحد ما يتطابق مع جداول التجميعات الرسمية لـ SEC.</p>
    <?php if (($asmCode ?? '') !== ''): ?>
        <div class="hub-bom" id="asm-bom" data-hub-bom="<?= Security::e($asmCode) ?>">
            <h3 class="hub-bom-title">BOM التجميعة <span class="num" dir="ltr"><?= Security::e($asmCode) ?></span> — <?= Security::e($asmTitle ?? '') ?></h3>
            <?php if ($asmBom === null): ?>
                <p class="hub-note">التجميعة دي مش موجودة في الملف.</p>
            <?php elseif ($asmBom === []): ?>
                <p class="hub-note">مفيش سطور BOM للتجميعة دي في الملف (عنوان مجموعة).</p>
            <?php else: ?>
                <div class="table-wrap"><table class="table table-compact">
                    <thead><tr><th>الكود</th><th>الوصف</th><th>النوع</th><th>الكمية</th></tr></thead>
                    <tbody>
                    <?php foreach ($asmBom as $b): ?>
                        <tr><td class="num" dir="ltr"><?= Security::e($b['item']) ?></td><td dir="ltr" class="hub-ltr"><?= Security::e($b['desc']) ?></td><td><?= Security::e($b['kind']) ?></td><td class="num"><?= Security::e($b['qty']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php endif; ?>
            <p><a href="<?= Security::e($hubUrl(['tab' => 'assemblies', 'q' => $q, 'page' => $paged['page']])) ?>">إقفال الـ BOM</a></p>
        </div>
    <?php endif; ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>رقم التجميعة</th><th>الوصف</th><th>ملاحظة</th><th>سطور BOM</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($paged['rows'] as $a): ?>
            <tr<?= ($asmCode ?? '') === $a['code'] ? ' class="is-target"' : '' ?>>
                <td class="num" dir="ltr"><strong><?= Security::e($a['code']) ?></strong></td>
                <td><?= Security::e($a['desc']) ?></td>
                <td><?= Security::e($a['note']) ?></td>
                <td class="num"><?= (int)$a['bom_count'] ?></td>
                <td><?php if ($a['bom_count'] > 0): ?><a href="<?= Security::e($hubUrl(['tab' => 'assemblies', 'q' => $q, 'page' => $paged['page'], 'asm' => $a['code']])) ?>#asm-bom">BOM ←</a><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php $pager($paged, static fn(int $p): string => $hubUrl(['tab' => 'assemblies', 'q' => $q, 'page' => $p]));
    break;

case 'materials':
    $paged = $paged ?? ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1]; ?>
    <div class="card-header hub-panel-head">
        <h2 class="card-title">كتالوج المواد والمجموعات</h2>
        <?php $searchForm('materials', $q, 'كود المادة أو المجموعة أو الوصف'); ?>
    </div>
    <p class="hub-note">المصدر: <code>references/materials_catalog.csv</code> (ورقة «المواد المجمعة» بتاعة المالك) — نفس الملف اللي MI PRO بيقرا منه وصف المادة ووحدتها في كل الشاشات.</p>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>كود المادة</th><th>كود المجموعة</th><th>وصف المادة</th><th>وصف المجموعة</th><th>الوحدة</th></tr></thead>
        <tbody>
        <?php foreach ($paged['rows'] as $m): ?>
            <tr>
                <td class="num" dir="ltr"><strong><?= Security::e($m['material_code'] ?? '') ?></strong></td>
                <td class="num" dir="ltr"><?= Security::e($m['group_code'] ?? '') ?></td>
                <td dir="ltr" class="hub-ltr"><?= Security::e($m['material_desc'] ?? '') ?></td>
                <td dir="ltr" class="hub-ltr"><?= Security::e($m['group_desc'] ?? '') ?></td>
                <td><?= Security::e($m['unit'] ?? '') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php $pager($paged, static fn(int $p): string => $hubUrl(['tab' => 'materials', 'q' => $q, 'page' => $p]));
    break;

case 'codes':
    $rows = $rows ?? []; ?>
    <div class="card-header hub-panel-head">
        <h2 class="card-title">رموز المقاول (نوع الأمر) ↔ رموز الاستشاري</h2>
        <?php $searchForm('codes', $q, 'نوع الأمر أو الاسم أو رمز الاستشاري أو القسم'); ?>
    </div>
    <div class="card-body"><?php $classifyCard('codes', (string)($classifyCode ?? ''), $classified ?? null, (string)($classifyName ?? ''), $workClass ?? null); ?></div>
    <?php if (Helpers::canSeeTech()): ?>
    <p class="hub-note">نوع الأمر واسمه وعدد أوامره من <code>olap_wo_types</code>؛ «شائع» = في <code>Helpers::commonWoTypes</code>. أعمدة الاستشاري والقسم والنطاق والحفرية من <?= Security::e(ContractsHubRepository::OWNER_SOURCE) ?>.</p>
    <?php else: ?>
    <p class="hub-note">نوع الأمر واسمه وعدد أوامره من تقارير أولاب؛ «شائع» = من الأنواع الأكثر استخداماً. أعمدة الاستشاري والقسم والنطاق والحفرية من ملف المالك.</p>
    <?php endif; ?>
    <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>نوع الأمر</th><th>الاسم</th><th>أوامر أولاب</th><th>شائع</th><th>سيناريو المقايسة</th><th>رمز الاستشاري</th><th>وصف الاستشاري</th><th>القسم</th><th>النطاق</th><th>حفرية</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $t): ?>
            <tr data-type-code="<?= Security::e($t['code']) ?>">
                <td class="num" dir="ltr"><strong><?= Security::e($t['code']) ?></strong></td>
                <td><?= Security::e($t['name']) ?></td>
                <td class="num"><?= number_format($t['olap_count']) ?></td>
                <td><?= $t['common'] ? '✓' : '' ?></td>
                <td><?= Security::e($t['scenario'] !== '' ? $t['scenario'] : '—') ?> <span class="form-hint">(<?= Security::e($t['mapping']) ?>)</span></td>
                <td class="num" dir="ltr"><?= Security::e($t['cons'] ?: '—') ?></td>
                <td><?= Security::e($t['cons_desc']) ?></td>
                <td><?= Security::e($t['division']) ?></td>
                <td><?= Security::e($t['scope']) ?></td>
                <td><?= Security::e($t['excavation']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php break;

case 'lists': ?>
    <div class="card-header"><h2 class="card-title">القوائم الرسمية اللي البرنامج شغال بيها</h2></div>
    <p class="hub-note">كل قائمة معاها مكانها في البرنامج — نفس القيم اللي الشاشات والمحرّك بيستخدموها.</p>
    <div class="hub-lists">
        <?php foreach (($lists ?? []) as $l): ?>
            <div class="hub-list" data-hub-list="<?= Security::e($l['source']) ?>">
                <h3 class="hub-list-title"><?= Security::e($l['title']) ?> <span class="hub-count num"><?= count($l['items']) ?></span></h3>
                <p class="form-hint"><code><?= Security::e($l['source']) ?></code></p>
                <?php if (isset($l['map'])): // the engine's regions next to the price list's, exact names only ?>
                <table class="table table-compact" data-hub-region-map>
                    <thead><tr><th>المحرك</th><th><?= Security::e($l['map_label']) ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($l['items'] as $k => $it): $mapped = $l['map'][$k] ?? ''; ?>
                        <tr><td><?= Security::e($it) ?></td><td<?= $mapped === '' ? ' class="form-hint"' : '' ?>><?= $mapped === '' ? 'مفيش اسم مطابق حرفياً' : Security::e($mapped) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php else: ?>
                <ul>
                    <?php foreach ($l['items'] as $it): ?><li><?= Security::e($it) ?></li><?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
    <?php break;

case 'qty': ?>
    <div class="card-header"><h2 class="card-title">قاعدة الكميات من 1 لـ 50 كابل (لكل متر طولي)</h2></div>
    <p class="hub-note">محسوبة بدوال المحرّك نفسها: <code>TrenchCalcEngine::lvWidth</code> و<code>mvWidth</code> (دليل SEC §9-1) و<code>accumulate</code> على متر واحد في شارع «<?= Security::e(TrenchCalcEngine::STREET_LAYERS[1]) ?>»، تربة «عاديه»؛ والحفر اليدوي = نفس المتر بتربة «يدوية» (البند 301030001). سطور السفلتة والكشط مش هنا لأنها بتتبع الشارع مش عدد الكابلات.</p>
    <div class="table-wrap"><table class="table table-compact hub-qty">
        <thead>
            <tr><th rowspan="2">عدد الكابلات</th><th colspan="3">جهد منخفض</th><th colspan="3">جهد متوسط</th></tr>
            <tr><th>العرض (م)</th><th>البنود للمتر</th><th>حفر يدوي م3/م</th><th>العرض (م)</th><th>البنود للمتر</th><th>حفر يدوي م3/م</th></tr>
        </thead>
        <tbody>
        <?php foreach (($rows ?? []) as $r): ?>
            <tr data-cables="<?= (int)$r['cables'] ?>">
                <td class="num"><strong><?= (int)$r['cables'] ?></strong></td>
                <td class="num" data-lv-width><?= Security::e($fmtQty($r['lv_width'])) ?></td>
                <td class="num" dir="ltr"><?= Security::e($r['lv_items']) ?></td>
                <td class="num"><?= Security::e($fmtQty($r['lv_manual'])) ?></td>
                <td class="num" data-mv-width><?= Security::e($fmtQty($r['mv_width'])) ?></td>
                <td class="num" dir="ltr"><?= Security::e($r['mv_items']) ?></td>
                <td class="num"><?= Security::e($fmtQty($r['mv_manual'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php break;

case 'calc':
    $calcIn = $calcIn ?? ['lv' => 2, 'mv' => 0, 'len' => 100, 'layer' => TrenchCalcEngine::STREET_LAYERS[1], 'soil' => TrenchCalcEngine::SOIL_TYPES[0], 'year' => 2026];
    $register = $register ?? []; ?>
    <div class="card-header"><h2 class="card-title">الحاسبات والإحصائيات</h2></div>
    <div class="card-body hub-calc-grid">
        <section class="card hub-card" id="hub-excavation" data-hub-calc-total="<?= Security::e(number_format((float)($calc['contractor_total'] ?? 0), 2, '.', '')) ?>">
            <div class="card-header"><h2 class="card-title">حاسبة الحفريات (1–50 كابل) بأسعار <?= (int)$calcIn['year'] === 2021 ? 'عقد 2021' : 'جدة 2026' ?></h2></div>
            <div class="card-body">
                <form method="get" action="<?= Security::e(Helpers::url('/contracts')) ?>#hub-excavation" class="hub-calc-form">
                    <input type="hidden" name="tab" value="calc">
                    <label>كابلات منخفض<input class="input num" type="text" inputmode="numeric" dir="ltr" name="lv" min="0" max="50" value="<?= (int)$calcIn['lv'] ?>"></label>
                    <label>كابلات متوسط<input class="input num" type="text" inputmode="numeric" dir="ltr" name="mv" min="0" max="50" value="<?= (int)$calcIn['mv'] ?>"></label>
                    <label>الطول (م)<input class="input num" type="text" inputmode="decimal" dir="ltr" name="len" min="0" step="0.01" value="<?= Security::e($fmtQty($calcIn['len'])) ?>"></label>
                    <label>طبقة الشارع<select class="input" name="layer"><?php foreach (TrenchCalcEngine::STREET_LAYERS as $sl): ?><option<?= $sl === $calcIn['layer'] ? ' selected' : '' ?>><?= Security::e($sl) ?></option><?php endforeach; ?></select></label>
                    <label>التربة<select class="input" name="soil"><?php foreach (TrenchCalcEngine::SOIL_TYPES as $st): ?><option<?= $st === $calcIn['soil'] ? ' selected' : '' ?>><?= Security::e($st) ?></option><?php endforeach; ?></select></label>
                    <label>سنة الأسعار<select class="input" name="year"><option value="2026"<?= (int)$calcIn['year'] === 2026 ? ' selected' : '' ?>>2026 (جدة)</option><option value="2021"<?= (int)$calcIn['year'] === 2021 ? ' selected' : '' ?>>2021</option></select></label>
                    <button type="submit" class="btn btn-primary btn-sm">احسب</button>
                </form>
                <p class="hub-note">نفس دوال تسعير الأوامر: <code>TrenchCalcEngine::accumulate</code> + <code>PricingService::resolveItemForOrder</code> على عقد <span class="num" dir="ltr"><?= Security::e($calc['contract'] ?? '') ?></span> — فمستحيل تختلف عن تسعير أمر بنفس المقطع. الحاسبة مش بتكتب أي حاجة. (حاسبة صفحة المالك v3 ما اتنقلتش لأنها بتسقط الكشط 306010004 في الشارع الرئيسي/الفرعي — المحرك بيحسبه (1 − العرض) × الطول.)</p>
                <?php if (($calc['lines'] ?? []) === []): ?>
                    <p class="hub-note">مفيش بنود (حط عدد كابلات وطول أكبر من صفر).</p>
                <?php else: ?>
                <div class="table-wrap"><table class="table table-compact">
                    <thead><tr><th>البند</th><th>الوصف</th><th>الوحدة</th><th>الكمية</th><th>سعر المقاول</th><th>إجمالي المقاول</th><th>سعر الاستشاري</th><th>إجمالي الاستشاري</th><th>القاعدة</th></tr></thead>
                    <tbody>
                    <?php foreach ($calc['lines'] as $cl): ?>
                        <tr data-calc-code="<?= Security::e($cl['code']) ?>">
                            <td class="num" dir="ltr"><strong><?= Security::e($cl['code']) ?></strong></td>
                            <td><?= Security::e($cl['desc']) ?></td>
                            <td><?= Security::e($cl['unit']) ?></td>
                            <td class="num"><?= Security::e($fmtQty($cl['qty'])) ?></td>
                            <td class="num"><?= Security::e($money($cl['contractor_price'])) ?></td>
                            <td class="num"><?= Security::e($money($cl['contractor_total'])) ?></td>
                            <td class="num"><?= Security::e($money($cl['consultant_price'])) ?></td>
                            <td class="num"><?= Security::e($money($cl['consultant_total'])) ?></td>
                            <td title="<?= Security::e($cl['formula']) ?>"><?= Security::e($cl['rules']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><th colspan="5">الإجمالي</th><th class="num"><?= Security::e($money($calc['contractor_total'])) ?></th><th></th><th class="num"><?= Security::e($money($calc['consultant_total'])) ?></th><th></th></tr></tfoot>
                </table></div>
                <?php endif; ?>
            </div>
        </section>
        <?php $classifyCard('calc', (string)($classifyCode ?? ''), $classified ?? null, (string)($classifyName ?? ''), $workClass ?? null); ?>
        <section class="card hub-card" id="hub-register">
            <div class="card-header"><h2 class="card-title">توزيع سجل الأوامر (أولاب): <span class="num"><?= number_format((int)($register['total'][0]['n'] ?? 0)) ?></span> أمر</h2></div>
            <div class="card-body hub-dist-grid">
                <?php foreach (['status' => 'حسب الحالة', 'contract' => 'حسب العقد (أكبر 12)', 'type' => 'حسب نوع الأمر (أكبر 12)'] as $rk => $rt):
                    $rmax = max(1, ...array_map(static fn(array $x): int => $x['n'], $register[$rk] ?? [['n' => 1]])); ?>
                    <div class="hub-dist">
                        <h3 class="hub-list-title"><?= Security::e($rt) ?></h3>
                        <?php foreach (($register[$rk] ?? []) as $rr): ?>
                            <div class="hub-dist-row"><span class="hub-dist-label"><?= Security::e($rr['label'] !== '' ? $rr['label'] : '(فاضي)') ?></span><span class="hub-dist-bar" style="width:<?= round(100 * $rr['n'] / $rmax, 1) ?>%"></span><span class="num"><?= number_format($rr['n']) ?></span></div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
                <p class="form-hint">المصدر: كل تقارير أولاب المستوردة.</p><?= Helpers::techDetails(['الجداول' => ['olap_work_orders', 'olap_wo_types']]) ?>
            </div>
        </section>
        <section class="card hub-card" id="hub-engine-stages" data-hub-engine-stages="<?= count($engineStages ?? []) ?>">
            <div class="card-header"><h2 class="card-title">محرك الإغلاق: مراحل المتابعة والإغلاق (القائد × المحرك)</h2></div>
            <p class="hub-note hub-note-warn">مرجع للقراءة بس من <?= Security::e(ContractsHubRepository::OWNER_SOURCE) ?> (سجل HORUS). <strong>مش متربط</strong> بحالات أولاب ولا بموانع الاعتماد ولا بعدّادات «عملي اليوم» — مفيش جدول ربط رسمي بين المجموعتين لسه.</p>
            <div class="table-wrap"><table class="table table-compact">
                <thead><tr><th>#</th><th>مرحلة المحرك</th><th>القائد</th><th>أوامر في ملف المالك</th></tr></thead>
                <tbody>
                <?php foreach (($engineStages ?? []) as $esI => $es): ?>
                    <tr><td class="num"><?= $esI + 1 ?></td><td><?= Security::e($es['engine']) ?></td><td><?= Security::e($es['leader']) ?></td><td class="num"><?= number_format($es['count']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </section>
    </div>
    <?php break;

case 'ops':
    $paged = $paged ?? ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
    $opsFilter = $opsFilter ?? ['src' => '', 'volt' => '', 'arch' => ''];
    $opsInOlap = $opsInOlap ?? [];
    $opsUrl = static fn(int $p): string => $hubUrl(['tab' => 'ops', 'q' => $q, 'src' => $opsFilter['src'], 'volt' => $opsFilter['volt'], 'arch' => $opsFilter['arch'], 'page' => $p]); ?>
    <div class="card-header hub-panel-head">
        <h2 class="card-title">العمليات والطوارئ (EST / PDC): <span class="num"><?= number_format((int)$paged['total']) ?></span> سجل</h2>
        <form method="get" action="<?= Security::e(Helpers::url('/contracts')) ?>" class="hub-search" role="search">
            <input type="hidden" name="tab" value="ops">
            <input class="input" type="search" name="q" value="<?= Security::e($q) ?>" placeholder="رقم الأمر أو الإشعار أو التصنيف" aria-label="بحث">
            <?php foreach (['src' => 'المصدر', 'volt' => 'الجهد', 'arch' => 'الأرشفة'] as $ofKey => $ofLabel): ?>
                <select class="input" name="<?= $ofKey ?>" aria-label="<?= Security::e($ofLabel) ?>">
                    <option value="">كل <?= Security::e($ofLabel) ?></option>
                    <?php foreach (($opsFacets[$ofKey] ?? []) as $ofVal => $ofN): ?>
                        <option value="<?= Security::e((string)$ofVal) ?>"<?= $opsFilter[$ofKey] === (string)$ofVal ? ' selected' : '' ?>><?= Security::e((string)$ofVal) ?> (<?= number_format($ofN) ?>)</option>
                    <?php endforeach; ?>
                </select>
            <?php endforeach; ?>
            <button type="submit" class="btn btn-primary btn-sm">بحث</button>
        </form>
    </div>
    <p class="hub-note hub-note-warn" data-hub-reference-only>مرجع للقراءة بس من <?= Security::e(ContractsHubRepository::OWNER_SOURCE) ?>: سجل بلاغات وإشعارات صيانة (EST / PDC)، <strong>مش</strong> من أوامر الإنشاءات اللي في النظام — منه <span class="num" data-ops-in-olap><?= count($opsInOlap) ?></span> رقم أمر بس موجود في تقارير أولاب (متعلّم ✓). مش داخل في الموانع ولا في حالات أولاب ولا في عدّادات «عملي اليوم».</p>
    <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>م</th><th>المصدر</th><th>التصنيف</th><th>الحالة</th><th>الجهد</th><th>رقم الإشعار</th><th>رقم الأمر</th><th>الأرشفة</th><th>المبلغ</th></tr></thead>
        <tbody>
        <?php foreach ($paged['rows'] as $o): $oWo = (string)($o['wo'] ?? ''); ?>
            <tr>
                <td class="num"><?= Security::e((string)($o['sn'] ?? '')) ?></td>
                <td><?= Security::e((string)($o['src'] ?? '')) ?></td>
                <td><?= Security::e((string)($o['cat'] ?? '')) ?></td>
                <td><?= Security::e((string)($o['st'] ?? '')) ?></td>
                <td><?= Security::e((string)($o['volt'] ?? '')) ?></td>
                <td class="num" dir="ltr"><?= Security::e((string)($o['mc'] ?? '')) ?></td>
                <td class="num" dir="ltr"><?= Security::e($oWo) ?><?= isset($opsInOlap[$oWo]) ? ' <span class="badge badge-neutral" title="الرقم موجود في تقارير أولاب">✓ أولاب</span>' : '' ?></td>
                <td><?= Security::e((string)($o['arch'] ?? '')) ?></td>
                <td class="num"><?= (float)($o['amt'] ?? 0) > 0 ? Security::e(Helpers::formatMoney($o['amt'])) : '—' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php $pager($paged, $opsUrl);
    break;

case 'stations':
    $rows = $rows ?? []; ?>
    <div class="card-header hub-panel-head">
        <h2 class="card-title">سجل المحطات: <span class="num"><?= count($rows) ?></span> محطة</h2>
        <?php $searchForm('stations', $q, 'رقم المحطة أو الإشعار أو نوع العمل'); ?>
    </div>
    <p class="hub-note hub-note-warn" data-hub-reference-only>مرجع للقراءة بس من <?= Security::e(ContractsHubRepository::OWNER_SOURCE) ?> — مفيش مقابل ليه في النظام، ومش داخل في أي حساب ولا مانع ولا عدّاد.</p>
    <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>م</th><th>المحطة</th><th>الإشعار</th><th>SAP</th><th>UDS</th><th>الاستشاري</th><th>الحالة</th><th>التاريخ</th><th>المقايسة</th><th>العمل</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $st): ?>
            <tr>
                <td class="num"><?= Security::e((string)($st['sn'] ?? '')) ?></td>
                <td class="num" dir="ltr"><strong><?= Security::e((string)($st['station'] ?? '')) ?></strong></td>
                <td class="num" dir="ltr"><?= Security::e((string)($st['notif'] ?? '')) ?></td>
                <td class="num" dir="ltr"><?= Security::e((string)($st['sap'] ?? '')) ?></td>
                <td class="num" dir="ltr"><?= Security::e((string)($st['uds'] ?? '')) ?></td>
                <td><?= Security::e((string)($st['cons'] ?? '')) ?></td>
                <td><?= Security::e((string)($st['status'] ?? '')) ?></td>
                <td class="num" dir="ltr"><?= Security::e((string)($st['date'] ?? '')) ?></td>
                <td><?= Security::e((string)($st['boq'] ?? '')) ?></td>
                <td><?= Security::e((string)($st['work'] ?? '')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php break;

case 'cancelled':
    $rows = $rows ?? []; ?>
    <div class="card-header hub-panel-head">
        <h2 class="card-title">بنود ملغية في عقد 2026: <span class="num"><?= count($rows) ?></span></h2>
        <?php $searchForm('cancelled', $q, 'رقم البند أو كود 2021 أو الوصف'); ?>
    </div>
    <p class="hub-note">من <code>contract_items.cancelled_in_2026</code>، وكل سطر معاه مرجعه الرسمي. البند ده ما بيتسعّرش على أمر 2026.</p>
    <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>البند</th><th>كود 2021</th><th>الوصف</th><th>الوحدة</th><th>سعر 2021</th><th>استشاري 2021</th><th>المرجع</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $c): ?>
            <tr>
                <td class="num" dir="ltr"><strong><?= Security::e((string)$c['item_code']) ?></strong></td>
                <td class="num" dir="ltr"><?= Security::e((string)($c['code_2021'] ?? '—')) ?></td>
                <td><?= Security::e((string)$c['description']) ?></td>
                <td><?= Security::e((string)$c['unit']) ?></td>
                <td class="num"><?= Security::e($money($c['price_2021'])) ?></td>
                <td class="num"><?= Security::e($money($c['consultant_price_2021'])) ?></td>
                <td class="hub-ref"><?= Security::e((string)($c['cancelled_2026_ref'] ?? '')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php break;
endswitch; ?>
</section>
