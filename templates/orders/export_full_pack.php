<?php
declare(strict_types=1);

use MiPro\CalculationEngine;
use MiPro\Helpers;
use MiPro\Security;

/** @var array<string, mixed> $order */
/** @var array<int, array<string, mixed>> $boqItems */
/** @var array<int, array<string, mixed>> $materials */
/** @var array<int, array<string, mixed>> $trenchRows */
/** @var array<int, array<string, mixed>> $pre155Audit */

$fin = CalculationEngine::summarizeBoq(
    $boqItems,
    (float)($order['vat_rate'] ?? CalculationEngine::DEFAULT_VAT_RATE),
    (float)($order['deduction_amount'] ?? 0.0)
);
$totalTrench = 0.0;
foreach ($trenchRows as $tr) {
    $totalTrench = round($totalTrench + (float)($tr['length_m'] ?? 0), 2);
}
$woType = (string)$order['wo_type'];
$isMeter = in_array($woType, ['402', '404', '804'], true);
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>حزمة التسليم الرسمية الكاملة (HORUS / السهلي) — أمر عمل <?= Security::e((string)$order['wo_number']) ?></title>
    <style>
        @page { size: A4 portrait; margin: 12mm; }
        body { font-family: 'Segoe UI', Tahoma, Arial, sans-serif; color: #1a1917; background: #f3f2ee; margin: 0; padding: 1.2rem; }
        .toolbar { max-width: 960px; margin: 0 auto 1rem; display: flex; justify-content: space-between; align-items: center; gap: 0.75rem; flex-wrap: wrap; }
        .btn { background: #14533e; color: #fff; border: 0; padding: 0.55rem 1.05rem; border-radius: 8px; cursor: pointer; font-weight: 700; text-decoration: none; font-size: 0.88rem; }
        .btn-sec { background: #fff; color: #1a1917; border: 1px solid #d5d2ca; }
        .sheet { max-width: 960px; margin: 0 auto 1.4rem; background: #fff; border: 2px solid #1a1917; padding: 1.35rem 1.6rem; page-break-after: always; }
        .sheet:last-child { page-break-after: auto; }
        .sec-hdr { display: grid; grid-template-columns: 1fr auto 1fr; align-items: center; border-bottom: 2px solid #14533e; padding-bottom: 0.65rem; margin-bottom: 0.9rem; gap: 0.75rem; }
        .sec-hdr .ar { font-size: 0.84rem; line-height: 1.5; font-weight: 700; }
        .sec-hdr .mid { text-align: center; }
        .sec-hdr .mid h1 { margin: 0; font-size: 1.15rem; color: #14533e; }
        .sec-hdr .mid .sub { font-size: 0.8rem; color: #5b5954; margin-top: 0.15rem; }
        .sec-hdr .en { text-align: left; direction: ltr; font-size: 0.78rem; line-height: 1.45; font-weight: 600; color: #3a3834; }
        .meta-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 0.4rem; margin-bottom: 0.85rem; font-size: 0.8rem; }
        .meta-cell { border: 1px solid #c9c5bc; padding: 0.35rem 0.55rem; background: #faf9f6; }
        .meta-cell strong { display: block; font-size: 0.72rem; color: #5b5954; }
        table { width: 100%; border-collapse: collapse; font-size: 0.78rem; margin-bottom: 0.85rem; }
        th, td { border: 1px solid #8a867e; padding: 0.35rem 0.45rem; text-align: right; vertical-align: middle; }
        th { background: #e8efe9; color: #14533e; font-weight: 700; }
        .num { direction: ltr; unicode-bidi: embed; text-align: left; font-variant-numeric: tabular-nums; }
        .ctr { text-align: center; }
        .tot-row td { background: #f2f5f3; font-weight: 700; font-size: 0.84rem; }
        .sigs { display: grid; grid-template-columns: repeat(3, 1fr); gap: 0.8rem; margin-top: 1.1rem; }
        .sig { border: 1px solid #8a867e; padding: 0.65rem; min-height: 68px; font-size: 0.78rem; text-align: center; }
        .sig-line { margin-top: 1.9rem; color: #74726b; font-size: 0.74rem; }
        @media print {
            body { background: #fff; padding: 0; }
            .toolbar { display: none; }
            .sheet { border: 1.5px solid #000; margin: 0; max-width: 100%; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <div>
            <strong>حزمة التسليم الرسمية الكاملة (7 نماذج — قالب HORUS / السهلي)</strong>
            <span style="color:#5b5954; font-size:0.85rem;"> · أمر عمل <span class="num"><?= Security::e((string)$order['wo_number']) ?></span> · عقد <span class="num"><?= Security::e((string)($order['contract_no'] ?: '—')) ?></span></span>
        </div>
        <div style="display:flex; gap:0.5rem;">
            <a class="btn btn-sec" href="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'])) ?>">← العودة لأمر العمل</a>
            <button type="button" class="btn" onclick="window.print()">طباعة / حفظ الحزمة الكاملة PDF</button>
        </div>
    </div>

    <!-- PAGE 1: بيان بالأعمال المنفذة (Exact HORUS بنود الأستشاري Frame) -->
    <section class="sheet">
        <div class="sec-hdr">
            <div class="ar">القطاع: الغربي<br>الإدارة: <?= Security::e((string)($order['region'] ?: 'جدة')) ?><br>دائرة المشاريع والإنشاءات</div>
            <div class="mid">
                <h1>بيان بالأعمال المنفذة</h1>
                <div class="sub">Statement of Executed Works — العقد الموحد <?= Security::e((string)($order['price_year'] ?? 2026)) ?></div>
            </div>
            <div class="en">Western Operation Area<br>Jeddah Electricity Administration<br>Projects Department</div>
        </div>
        <div class="meta-grid">
            <div class="meta-cell"><strong>رقم أمر العمل / Work Order No</strong><span class="num"><?= Security::e((string)$order['wo_number']) ?></span></div>
            <div class="meta-cell"><strong>نوع الأمر / WO Type</strong><span class="num"><?= Security::e($woType) ?></span></div>
            <div class="meta-cell"><strong>رقم العقد / Contract No</strong><span class="num"><?= Security::e((string)($order['contract_no'] ?: '—')) ?></span></div>
            <div class="meta-cell"><strong>الموقع / Location</strong><?= Security::e((string)($order['location'] ?: '—')) ?></div>
            <div class="meta-cell"><strong>المقاول / Contractor</strong>مؤسسة السهلي للمقاولات</div>
            <div class="meta-cell"><strong>المحطة / المغذي</strong><span class="num"><?= Security::e((string)($order['station_no'] ?: '—')) ?></span></div>
            <div class="meta-cell"><strong>تاريخ الإسناد / التسليم</strong><span class="num"><?= Security::e((string)($order['delivery_date'] ?: '—')) ?></span></div>
            <div class="meta-cell"><strong>اسم المشروع / Project</strong><?= Security::e((string)($order['project_name'] ?: '—')) ?></div>
        </div>
        <table>
            <thead>
                <tr>
                    <th class="ctr" style="width:30px;">م</th>
                    <th style="width:88px;">رقم البند<br>ITEM NO.</th>
                    <th>الوصف / DESCRIPTION</th>
                    <th class="ctr" style="width:62px;">الكمية<br>QTY</th>
                    <th class="ctr" style="width:45px;">الوحدة<br>UNIT</th>
                    <th class="ctr" style="width:68px;">سعر الوحدة<br>UNIT COST</th>
                    <th class="ctr" style="width:68px;">سعر الاستشاري</th>
                    <th class="ctr" style="width:86px;">سعر المقاول</th>
                    <th class="ctr" style="width:80px;">إجمالي الاستشاري</th>
                </tr>
            </thead>
            <tbody>
                <?php $i = 1; foreach ($boqItems as $bi): ?>
                    <tr>
                        <td class="ctr"><?= $i++ ?></td>
                        <td class="num"><?= Security::e((string)$bi['item_code']) ?></td>
                        <td><?= Security::e((string)$bi['description']) ?></td>
                        <td class="num"><?= Security::e(number_format((float)$bi['quantity'], 2)) ?></td>
                        <td class="ctr"><?= Security::e((string)$bi['unit']) ?></td>
                        <td class="num"><?= $bi['contractor_unit_price'] !== null ? Security::e(number_format((float)$bi['contractor_unit_price'], 2)) : '—' ?></td>
                        <td class="num"><?= $bi['consultant_unit_price'] !== null ? Security::e(number_format((float)$bi['consultant_unit_price'], 2)) : '0.00' ?></td>
                        <td class="num"><?= Security::e(number_format((float)$bi['contractor_line_total'], 2)) ?></td>
                        <td class="num"><?= Security::e(number_format((float)$bi['consultant_line_total'], 2)) ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="tot-row">
                    <td colspan="7">الإجمالي الكلي (قبل الضريبة) — TOTAL BEFORE VAT</td>
                    <td class="num"><?= Security::e(number_format($fin['contractor_subtotal'], 2)) ?></td>
                    <td class="num"><?= Security::e(number_format($fin['consultant_subtotal'], 2)) ?></td>
                </tr>
                <tr class="tot-row">
                    <td colspan="7">ضريبة القيمة المضافة (<?= Security::e((string)$fin['vat_rate']) ?>%) — الإجمالي شامل الضريبة: <?= Security::e(number_format($fin['contractor_grand_total'], 2)) ?> ر.س</td>
                    <td class="num"><?= Security::e(number_format($fin['vat_amount'], 2)) ?></td>
                    <td class="num">—</td>
                </tr>
            </tbody>
        </table>
        <div class="sigs">
            <div class="sig"><strong>اسم المقاول وتوقيعه وختمه</strong><div class="sig-line">مؤسسة السهلي للمقاولات</div></div>
            <div class="sig"><strong>اسم الاستشاري وتوقيعه وختمه</strong><div class="sig-line">التوقيع والختم الرسمي</div></div>
            <div class="sig"><strong>اعتماد الشركة السعودية للكهرباء</strong><div class="sig-line">المهندس المشرف / المدير</div></div>
        </div>
    </section>

    <!-- PAGE 2: قائمة المواد (Exact HORUS المواد Frame) -->
    <section class="sheet">
        <div class="sec-hdr">
            <div class="ar">القطاع: الغربي<br>الإدارة: <?= Security::e((string)($order['region'] ?: 'جدة')) ?></div>
            <div class="mid">
                <h1>قائمة المواد (Material List)</h1>
                <div class="sub">موازنة المواد المصروفة والمنفذة — أمر عمل <?= Security::e((string)$order['wo_number']) ?></div>
            </div>
            <div class="en">Western Operation Area<br>Jeddah Electricity Administration</div>
        </div>
        <table>
            <thead>
                <tr>
                    <th class="ctr" style="width:36px;">م<br>S/N</th>
                    <th style="width:105px;">كود المادة<br>ITEM NO.</th>
                    <th>الوصف / DESCRIPTION</th>
                    <th class="ctr" style="width:55px;">الوحدة<br>UNIT</th>
                    <th class="ctr" style="width:90px;">المخطط / المصروف<br>Planned</th>
                    <th class="ctr" style="width:90px;">المرتجع<br>Returned</th>
                    <th class="ctr" style="width:90px;">الصافي<br>Net / Balance</th>
                    <th>ملاحظات الموازنة</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($materials === []): ?>
                    <tr><td colspan="8" class="ctr" style="padding:1.2rem; color:#74726b;">لا توجد مواد مسجلة — أضف صرفية SAP من تبويب «المواد».</td></tr>
                <?php else: $mi = 1; foreach ($materials as $m): ?>
                    <tr>
                        <td class="ctr"><?= $mi++ ?></td>
                        <td class="num"><?= Security::e((string)$m['material_code']) ?></td>
                        <td><?= Security::e((string)$m['description']) ?></td>
                        <td class="ctr"><?= Security::e((string)$m['unit']) ?></td>
                        <td class="num"><?= Security::e(number_format((float)$m['disbursed_qty'], 2)) ?></td>
                        <td class="num"><?= Security::e(number_format((float)$m['returned_qty'], 2)) ?></td>
                        <td class="num"><strong><?= Security::e(number_format((float)$m['net_qty'], 2)) ?></strong></td>
                        <td><?= Security::e((string)($m['notes'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
        <div class="sigs">
            <div class="sig"><strong>ممثل المقاول</strong><div class="sig-line">الاسم والتوقيع والختم</div></div>
            <div class="sig"><strong>ممثل الاستشاري</strong><div class="sig-line">الاسم والتوقيع والختم</div></div>
            <div class="sig"><strong>أمين المستودع / SEC</strong><div class="sig-line">مطابقة شاشة UDS والمستودع</div></div>
        </div>
    </section>

    <!-- PAGE 3: نموذج انتهاء المقاول (إجراء 155) + قائمة التدقيق 23 بنداً -->
    <section class="sheet">
        <div class="sec-hdr">
            <div class="ar">القطاع: الغربي<br>الإدارة: <?= Security::e((string)($order['region'] ?: 'جدة')) ?></div>
            <div class="mid">
                <h1>نموذج انتهاء المقاول (إجراء 155)</h1>
                <div class="sub">التاريخ: ____ / ____ / ________ م · أمر عمل <?= Security::e((string)$order['wo_number']) ?></div>
            </div>
            <div class="en">Contractor Completion Form<br>Procedure 155</div>
        </div>
        <div class="meta-grid">
            <div class="meta-cell"><strong>رقم أمر العمل</strong><span class="num"><?= Security::e((string)$order['wo_number']) ?></span></div>
            <div class="meta-cell"><strong>نوع أمر العمل</strong><span class="num"><?= Security::e($woType) ?></span></div>
            <div class="meta-cell"><strong>تاريخ إسناد الأمر</strong><span class="num"><?= Security::e((string)($order['delivery_date'] ?: '—')) ?></span></div>
            <div class="meta-cell"><strong>رقم المحطة</strong><span class="num"><?= Security::e((string)($order['station_no'] ?: '—')) ?></span></div>
            <div class="meta-cell"><strong>190 / انتهاء تركيبات وإيصال</strong><?= $isMeter ? 'ينطبق' : 'لا ينطبق' ?></div>
            <div class="meta-cell"><strong>200 / إدخال بيانات العدادات</strong><?= $isMeter ? 'ينطبق' : 'لا ينطبق' ?></div>
            <div class="meta-cell"><strong>المقاول</strong>مؤسسة السهلي للمقاولات</div>
            <div class="meta-cell"><strong>إجمالي الحفر المسجل</strong><span class="num"><?= Security::e(number_format($totalTrench, 2)) ?> م</span></div>
        </div>
        <table>
            <thead><tr><th class="ctr" style="width:70px;">رقم الإجراء</th><th>الإجراء</th><th class="ctr" style="width:55px;">نعم</th><th class="ctr" style="width:55px;">لا</th><th>ملاحظة</th></tr></thead>
            <tbody>
                <?php foreach ([['205','الانتهاء من تركيب المحطة / المحول'],['211','فحص المعدات بالموقع'],['213','ربط كابلات المشترك'],['203','تمتير حفرية'],['200','إدخال بيانات العدادات'],['206','الانتهاء من تشغيل المعدات'],['—','إطلاق التيار']] as [$c,$lbl]): ?>
                    <tr><td class="ctr num"><strong><?= $c ?></strong></td><td><?= $lbl ?></td><td class="ctr">☐</td><td class="ctr">☐</td><td></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <h3 style="font-size:0.9rem; margin:0.6rem 0 0.4rem; color:#14533e;">قائمة تدقيق حزمة ما قبل إجراء 155 (23 مستنداً — 222 GIS ← SAP Assets ← 211 ← 155)</h3>
        <table>
            <thead><tr><th class="ctr" style="width:28px;">م</th><th>المستند / النموذج</th><th class="ctr" style="width:45px;">ينطبق</th><th class="ctr" style="width:55px;">لا ينطبق</th><th>توجيه التدقيق التلقائي</th></tr></thead>
            <tbody>
                <?php foreach ($pre155Audit as $p): ?>
                    <tr>
                        <td class="ctr"><?= Security::e($p['num']) ?></td>
                        <td><?= Security::e($p['label']) ?></td>
                        <td class="ctr"><?= !empty($p['applicable']) ? '☑' : '☐' ?></td>
                        <td class="ctr"><?= empty($p['applicable']) ? '☑' : '☐' ?></td>
                        <td style="font-size:0.72rem;"><?= Security::e($p['note']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <!-- PAGE 4: بطاقة تسليم الموقع + برنامج العمل اليومي + فريق العمل -->
    <section class="sheet">
        <div class="sec-hdr">
            <div class="ar">دائرة: الإنشاءات<br>إدارة كهرباء: <?= Security::e((string)($order['region'] ?: 'جدة')) ?></div>
            <div class="mid">
                <h1>بطاقة تسليم الموقع للمقاول</h1>
                <div class="sub">SITE INSPECTION CARD</div>
            </div>
            <div class="en">Construction Div.<br>Jeddah Electricity</div>
        </div>
        <div class="meta-grid">
            <div class="meta-cell"><strong>المقاول / Contractor</strong>مؤسسة السهلي للمقاولات</div>
            <div class="meta-cell"><strong>أمر العمل / Work Order</strong><span class="num"><?= Security::e((string)$order['wo_number']) ?></span></div>
            <div class="meta-cell"><strong>الموقع / Location</strong><?= Security::e((string)($order['location'] ?: '—')) ?></div>
            <div class="meta-cell"><strong>رقم المغذي / Feeder No</strong><span class="num"><?= Security::e((string)($order['station_no'] ?: '—')) ?></span></div>
            <div class="meta-cell"><strong>تاريخ البدء / Starting Date</strong><span class="num"><?= Security::e((string)($order['delivery_date'] ?: '____ / ____ / ____')) ?></span></div>
            <div class="meta-cell"><strong>المتوقع للانتهاء / Target</strong>____ / ____ / ____</div>
            <div class="meta-cell"><strong>الانتهاء الفعلي / Actual</strong>____ / ____ / ____</div>
            <div class="meta-cell"><strong>رقم العقد / Contract</strong><span class="num"><?= Security::e((string)($order['contract_no'] ?: '—')) ?></span></div>
        </div>
        <h3 style="font-size:0.9rem; margin:0.75rem 0 0.4rem; color:#14533e;">برنامج العمل اليومي للمقاول (DAILY REPORT FOR CONTRACTOR)</h3>
        <table>
            <thead><tr><th class="ctr">م</th><th>رقم أمر العمل</th><th>الموقع</th><th>رقم المحطة</th><th>طول الحفر (م)</th><th>اسم المفتش</th><th>الوقت</th><th>رمز العمل</th><th>وصف العمل</th></tr></thead>
            <tbody>
                <tr>
                    <td class="ctr">1</td>
                    <td class="num"><?= Security::e((string)$order['wo_number']) ?></td>
                    <td><?= Security::e((string)($order['location'] ?: '—')) ?></td>
                    <td class="num"><?= Security::e((string)($order['station_no'] ?: '—')) ?></td>
                    <td class="num"><?= Security::e(number_format($totalTrench, 2)) ?></td>
                    <td></td><td>08:00</td>
                    <td class="num"><?= Security::e($woType) ?></td>
                    <td>حفر وتمديد كابلات</td>
                </tr>
                <?php for ($r = 2; $r <= 4; $r++): ?>
                    <tr><td class="ctr"><?= $r ?></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>
                <?php endfor; ?>
            </tbody>
        </table>
        <h3 style="font-size:0.9rem; margin:0.75rem 0 0.4rem; color:#14533e;">نموذج فريق العمل المنفذ للمقاول (Contractor Work Team)</h3>
        <table>
            <thead><tr><th class="ctr" style="width:30px;">م</th><th>الاسم</th><th>رقم الإقامة</th><th>فئة التأهيل</th><th>نوع التأهيل</th><th>انتهاء بطاقة التأهيل</th><th class="ctr">نعم</th><th class="ctr">لا</th></tr></thead>
            <tbody>
                <?php foreach (['المستلم / رئيس الفريق','عامل مشارك','عامل مشارك','عامل مشارك'] as $ti => $roleLbl): ?>
                    <tr><td class="ctr"><?= $ti + 1 ?></td><td></td><td></td><td><?= $roleLbl ?></td><td><?= $ti === 0 ? 'مراقب' : 'فني / عامل' ?></td><td></td><td class="ctr">☐</td><td class="ctr">☐</td></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <div class="sigs">
            <div class="sig"><strong>ممثل المقاول / مهندس الموقع</strong><div class="sig-line">الاسم والتوقيع</div></div>
            <div class="sig"><strong>ممثل الاستشاري / مفتش المواقع</strong><div class="sig-line">الاسم والتوقيع</div></div>
            <div class="sig"><strong>ختم الاستشاري الرسمي</strong><div class="sig-line">الختم والتاريخ</div></div>
        </div>
    </section>

    <!-- PAGE 5: SEC 26 (مخالفات الموقع) + SEC-08 (تأريض المحطات) -->
    <section class="sheet">
        <div class="sec-hdr">
            <div class="ar">إدارة كهرباء: <?= Security::e((string)($order['region'] ?: 'جدة')) ?><br>دائرة: الإنشاءات</div>
            <div class="mid">
                <h1>نموذج متابعة مخالفات الموقع (SEC 26) وتأريض المحطات (SEC-08)</h1>
                <div class="sub">Site Infraction &amp; Substation Earthing Forms — أمر عمل <?= Security::e((string)$order['wo_number']) ?></div>
            </div>
            <div class="en">Jeddah Electricity<br>Construction Div.</div>
        </div>
        <h3 style="font-size:0.88rem; margin:0 0 0.35rem; color:#14533e;">أولاً: نموذج متابعة مخالفات الموقع — SEC 26 (Site Infraction Form)</h3>
        <table>
            <thead><tr><th class="ctr" style="width:28px;">م</th><th>الوصف</th><th class="ctr" style="width:42px;">نعم</th><th class="ctr" style="width:42px;">لا</th><th style="direction:ltr; text-align:left;">Description</th></tr></thead>
            <tbody>
                <?php
                $sec26 = [
                    ['تمت الحفريات وفق المواصفات الفنية.', 'EXCAVATION DONE AS PER SPECIFICATIONS'],
                    ['تم تسوير الموقع بحواجز الحماية حسب مواصفات الشركة.', 'WORKSITE SECURED PROPERLY'],
                    ['توجد لوحة معدنية عليها شعار الشركة واسم المقاول.', 'CONTRACTOR SIGNBOARD WITH SEC LOGO'],
                    ['توجد مواد الدفان المطلوبة في الموقع.', 'BACKFILL MATERIAL AVAILABLE AT SITE'],
                    ['تم إزالة مخلفات الحفر من الموقع.', 'HAUL AND DISPOSE EXCAVATED MATERIAL'],
                    ['جاهزية حفرية الوصلات مع وجود الخيمة.', 'JOINTBAY READY WITH TENT PROVIDED'],
                    ['التزام عمالة المقاول بأدوات السلامة الشخصية.', 'LABORS EQUIPPED WITH SAFETY TOOLS'],
                    ['التزام عمال المقاول بارتداء الزي الموحد.', 'CONTRACTORS STAFF WITH SIMILAR UNIFORM'],
                    ['إحاطة الحفريات الطويلة بالإنارة المطلوبة.', 'LONG EXCAVATIONS PROPERLY ILLUMINATED'],
                    ['وجود لوحات التحذير في المكان المطلوب.', 'DANGER SIGNS POSTED AT REQUIRED PLACES'],
                    ['تم إغلاق باب المحطة وقفله بعد الانتهاء.', 'SUBSTATION DOOR AT WORKSITE LOCKED'],
                    ['الالتزام بمواعيد برنامج العمل.', 'WORK SCHEDULE FOLLOWED'],
                    ['بطاقات التعميد (اللحام) سارية المفعول.', 'JOINTER CERTIFICATES VALID'],
                ];
                foreach ($sec26 as $idx26 => [$ar26, $en26]):
                ?>
                    <tr><td class="ctr"><?= $idx26 + 1 ?></td><td><?= $ar26 ?></td><td class="ctr">☐</td><td class="ctr">☐</td><td style="direction:ltr; text-align:left; font-size:0.72rem;"><?= $en26 ?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <h3 style="font-size:0.88rem; margin:0.65rem 0 0.35rem; color:#14533e;">ثانياً: نموذج تأريض المحطات — SEC-08 (Substation Earthing)</h3>
        <table>
            <thead><tr><th class="ctr" style="width:28px;">م</th><th>البيان</th><th class="ctr" style="width:42px;">نعم</th><th class="ctr" style="width:42px;">لا</th><th style="direction:ltr; text-align:left;">Description</th></tr></thead>
            <tbody>
                <?php
                $sec08 = [
                    ['هل رأس قضيب التأريض على عمق 50 سم من سطح الأرض؟', 'Is Earthing Rod depth 50 cm from ground level?'],
                    ['هل تم غرس قضيب التأريض بشكل جيد؟', 'Is Earth Rod properly driven?'],
                    ['هل تم توصيل قضبان التأريض بسلك التأريض الرئيسي؟', 'Is Earth Rods interconnected properly?'],
                    ['هل تم غرس العدد الكافي من قضبان التأريض والدك حولها؟', 'Is Compaction around earth plate done properly?'],
                    ['هل قياس مقاومة الأرضي أقل من (5) أوم (دون غمر بالماء)؟', 'Is Earthing value less than 5 OHM (no water)?'],
                    ['هل سلك التأريض الرئيسي سليم بدون جروح أو وصلات؟', 'Is Main Earthing Cable free of damage/joints?'],
                    ['هل تم توصيل جميع المعدات والأبواب بالتوازي مع التأريض؟', 'Are all equipment and doors interconnected?'],
                ];
                foreach ($sec08 as $idx08 => [$ar08, $en08]):
                ?>
                    <tr><td class="ctr"><?= $idx08 + 1 ?></td><td><?= $ar08 ?></td><td class="ctr">☐</td><td class="ctr">☐</td><td style="direction:ltr; text-align:left; font-size:0.72rem;"><?= $en08 ?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <div class="sigs">
            <div class="sig"><strong>توقيع المقاول</strong><div class="sig-line">الاسم والتوقيع</div></div>
            <div class="sig"><strong>اسم وتوقيع الاستشاري</strong><div class="sig-line">التوقيع والتاريخ</div></div>
            <div class="sig"><strong>ختم الاستشاري</strong><div class="sig-line">الختم الرسمي</div></div>
        </div>
    </section>
</body>
</html>
