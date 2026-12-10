<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;
?>

<div class="page-header">
    <div>
        <h1 class="page-title">طريقة العمل في MI PRO</h1>
        <p class="page-desc">دورة تجهيز ومراجعة واعتماد مقايسات أوامر عمل التوزيع تحت العقد الموحد</p>
    </div>
    <?php // «الانتقال إلى أوامر العمل» moved to the sidebar («سجل الأوامر») ?>
</div>

<?php
// «مكتبة الأدلة» (owner §6.2, 2026-12-10): the new-employee guide (docs/new_employee_guide_outline_2026-12-10.md, owner's
// 7 stages, names verbatim) next to where each stage is done in the order wizard.
$guideStages = [
    [1, 'تفعيل أمر العمل وربط الهوية الثلاثية', 'رأس صفحة الأمر + الخطوة 1 «المستندات»'],
    [2, 'رفع الحزمة وفرز الجاهزية', 'الخطوة 1 «المستندات» (جدول فحص الحزمة)'],
    [3, 'موازنة المواد وربطها بالبنود', 'الخطوة 2 «موازنة المواد»'],
    [4, 'قراءة المخطط (As-Built) والحصر الهندسي', 'الخطوة 2 «قراءة المخطط وجدول الحصر» و«المطابقة الثلاثية»'],
    [5, 'التسعير الآلي والمراجعة الرباعية', 'الخطوة 3 «المقايسة»'],
    [6, 'بوابة التدقيق (155) وتصدير حزمة التسليم', 'الخطوة 4 «المراجعة» و«نموذج 155» و«التسليم والسجل»'],
    [7, 'مسار ما بعد "مرفق" حتى الصرف', '«ما بعد مرفق والتحصيل» (/dashboard)، وخطوات أولاب في شارة SEC برأس الأمر، وتنبيه مهلة الـ 60 يوم = القاعدة D-14'],
];
?>
<section class="card" id="employee-guide" style="margin-bottom:1rem;">
    <div class="card-header"><h2 class="card-title">دليل الموظف الجديد — المراحل السبع وفين تتعمل</h2></div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>#</th><th>المرحلة (من الدليل)</th><th>مكانها في النظام</th></tr></thead>
            <tbody>
            <?php foreach ($guideStages as [$gn, $gName, $gWhere]): ?>
                <tr><td class="num"><?= Security::e($gn) ?></td><td><strong><?= Security::e($gName) ?></strong></td><td><?= Security::e($gWhere) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="form-hint" style="padding:0.5rem 1rem;">القواعد الذهبية: عدم التخمين، الخانة الفارغة = «غير معروف»، التزام معادلات القالب حرفياً، استقلالية التواريخ، وتأكيد مقترحات النظام.</p>
</section>

<section class="steps-4">
    <article class="step-card">
        <div class="step-num num">1</div>
        <h2 class="card-title" style="margin-bottom:0.4rem;">ارفع ملفات أمر العمل</h2>
        <p class="form-hint" style="font-size:0.88rem; margin:0;">
            اسحب فولدر أمر العمل أو الملفات (الكروكي PDF، صرفية SAP، نموذج حساب الكميات) في منطقة الإدخال الموحّدة؛ يتعرّف النظام تلقائياً على رقم الأمر ونوعه ويبدأ التحليل.
        </p>
    </article>

    <article class="step-card">
        <div class="step-num num">2</div>
        <h2 class="card-title" style="margin-bottom:0.4rem;">أجب أسئلة الموقع والحفريات</h2>
        <p class="form-hint" style="font-size:0.88rem; margin:0;">
            أدخل مقاطع الحفر في «حساب الكميات» واضغط «احسب المقايسة بقواعد العقد» لتوليد بنود العقد الموحد (R-04 إلى R-11) مسعّرة تلقائياً للمقاول والاستشاري، وأجب أسئلة الموقع.
        </p>
    </article>

    <article class="step-card">
        <div class="step-num num">3</div>
        <h2 class="card-title" style="margin-bottom:0.4rem;">راجِع التنبيهات والجاهزية</h2>
        <p class="form-hint" style="font-size:0.88rem; margin:0;">
            تابع دائرة الجاهزية وبوابة اكتمال المستندات وتنبيهات القواعد (D-01 إلى D-08)، وسجّل قراراتك الموثّقة على أي فارق ليُحفظ باسمك في سجل التدقيق.
        </p>
    </article>

    <article class="step-card">
        <div class="step-num num">4</div>
        <h2 class="card-title" style="margin-bottom:0.4rem;">اعتمد وسلّم</h2>
        <p class="form-hint" style="font-size:0.88rem; margin:0;">
            اعتمد النسخة لقفلها ضد التعديل المباشر وتسجيلها في «الإصدارات المعتمدة»، ثم صدّر ملف «حساب كميات 2026» الرسمي (7 أوراق Excel) أو نسخة الطباعة PDF.
        </p>
    </article>
</section>

<div class="two-col-grid">
    <section class="card">
        <div class="card-header">
            <h2 class="card-title">نصيحتان تزيدان دقة القراءة والحساب</h2>
        </div>
        <div class="card-body">
            <ul style="margin:0; padding-right:1.25rem; display:flex; flex-direction:column; gap:0.65rem; color:var(--text-muted);">
                <li><strong>صدّر الكروكي PDF مباشرة من AutoCAD:</strong> قراءة النص الرقمي من ملف PDF الأصلي أسرع وأدق من الصور الممسوحة، وتلتقط أرقام الأوامر والأكواد التساعية تلقائياً.</li>
                <li><strong>حدّد نوع أمر العمل دائماً (402 / 430 / 441 / 450 / 460):</strong> قواعد الفحص وأسئلة الموقع وتوافق البنود تعتمد مباشرة على نوع أمر العمل ورقم العقد.</li>
            </ul>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="card-title">مرجع القواعد المطبّقة في MI PRO</h2>
        </div>
        <div class="card-body">
            <div style="display:flex; flex-wrap:wrap; gap:0.45rem;">
                <span class="badge badge-neutral">R-04 حفر طولي حسب الشارع والكابلات</span>
                <span class="badge badge-neutral">R-05 حفر تكعيبي فوق 4 كابلات</span>
                <span class="badge badge-neutral">R-06 إعادة الإسفلت والممرات</span>
                <span class="badge badge-neutral">R-07 كشط الشارع المصان والفرادة</span>
                <span class="badge badge-neutral">R-09 الحفر الصخري واليدوي</span>
                <span class="badge badge-neutral">R-11 إعادة البلاط والبردورات</span>
                <span class="badge badge-approved">D-01..D-08 قواعد المراجعة والجاهزية</span>
            </div>
        </div>
    </section>
</div>
