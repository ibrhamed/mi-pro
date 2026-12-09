<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;
use MiPro\SubmissionPackDataBuilder;

/** @var string $pageTitle */
/** @var array<string, mixed> $order */
/** @var array<int, array<string, mixed>> $boqItems */
/** @var array<int, array<string, mixed>> $documents */

// AG-5: the label reads the same blocker count as «اعتمد» (OrderExportController → RulesEngine::approvalBlockersForOrder)
$statusMeta = Helpers::statusMeta((string)$order['status'], isset($statusBlockers) ? (int)$statusBlockers : null);
$isDraft = ((string)$order['status'] !== 'approved');
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= Security::e($pageTitle) ?> — <?= Security::e(Helpers::appName()) ?></title>
    <style>
        body { font-family: "IBM Plex Sans Arabic", "Segoe UI", Tahoma, Arial, sans-serif; color: #171716; margin: 0; padding: 1.5rem; background: #f6f6f3; }
        .no-print { max-width: 960px; margin: 0 auto 1rem; display: flex; gap: 0.5rem; justify-content: flex-end; }
        .btn { padding: 0.5rem 1rem; border-radius: 7px; border: 1px solid #d9d6cf; background: #fff; color: #171716; font-family: inherit; font-weight: 600; cursor: pointer; text-decoration: none; font-size: 0.9rem; }
        .btn-primary { background: #0c6b58; color: #fff; border-color: #0c6b58; }
        .sheet { max-width: 960px; margin: 0 auto 1.5rem; background: #fff; border: 1px solid #d9d6cf; border-radius: 10px; padding: 1.75rem; position: relative; }
        .draft-wm { position: fixed; top: 45%; left: 50%; transform: translate(-50%, -50%) rotate(-30deg); font-size: 3.8rem; font-weight: 800; color: rgba(179,38,30,0.1); pointer-events: none; white-space: nowrap; }
        h1 { margin: 0 0 0.25rem; font-size: 1.3rem; color: #0c6b58; }
        h2 { margin: 1.1rem 0 0.5rem; font-size: 1.02rem; color: #0c6b58; border-right: 4px solid #0c6b58; padding-right: 0.5rem; }
        .grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 0.6rem; margin: 0.9rem 0 1.2rem; }
        .cell { border: 1px solid #e7e5df; padding: 0.5rem 0.7rem; border-radius: 6px; font-size: 0.88rem; }
        .cell span { display: block; font-size: 0.76rem; color: #74726b; }
        table { width: 100%; border-collapse: collapse; font-size: 0.88rem; margin-bottom: 1.1rem; }
        th, td { border: 1px solid #d9d6cf; padding: 0.55rem 0.65rem; text-align: right; }
        th { background: #0c6b58; color: #fff; }
        .sigs { display: grid; grid-template-columns: repeat(3, 1fr); gap: 1rem; margin-top: 1.5rem; text-align: center; }
        .sig { border: 1px dashed #a3a199; border-radius: 8px; padding: 0.9rem; min-height: 85px; font-size: 0.86rem; }
        .page-break { page-break-before: always; }
        @media print { body { background: #fff; padding: 0; } .sheet { border: none; padding: 0.5rem; max-width: 100%; } .no-print { display: none; } }
    </style>
</head>
<body>
    <?php if ($isDraft): ?>
        <div class="draft-wm">نسخة مسودة — غير معتمدة</div>
    <?php endif; ?>

    <div class="no-print">
        <a class="btn" href="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'] . '?tab=log')) ?>">← العودة لأمر العمل</a>
        <button class="btn btn-primary" onclick="window.print()">طباعة / حفظ PDF</button>
    </div>

    <!-- Page 1: نموذج انتهاء المقاول (إجراء 155) -->
    <div class="sheet">
        <h1>نموذج انتهاء المقاول (إجراء 155) — <?= Security::e(Helpers::appName()) ?></h1>
        <p style="margin:0; color:#74726b; font-size:0.86rem;">الشركة السعودية للكهرباء — العقد الموحد لأعمال التوزيع (<?= Security::e($statusMeta['label']) ?> · v<?= Security::e((int)($order['version_no'] ?? 1)) ?>)</p>

        <div class="grid">
            <div class="cell"><span>رقم أمر العمل</span><strong dir="ltr"><?= Security::e((string)$order['wo_number']) ?></strong></div>
            <div class="cell"><span>نوع أمر العمل</span><strong><?= Security::e((string)$order['wo_type']) ?></strong></div>
            <div class="cell"><span>رقم العقد</span><strong dir="ltr"><?= Security::e((string)($order['contract_no'] ?: '—')) ?></strong></div>
            <div class="cell"><span>الإدارة / المنطقة</span><strong><?= Security::e((string)($order['region'] ?: 'جدة')) ?></strong></div>
            <div class="cell"><span>الموقع / الحي</span><strong><?= Security::e((string)($order['location'] ?: '—')) ?></strong></div>
            <div class="cell"><span>رقم المحطة</span><strong dir="ltr"><?= Security::e((string)($order['station_no'] ?: '—')) ?></strong></div>
            <div class="cell" style="grid-column: 1 / -1;"><span>الاستشاري</span><strong><?= Security::e(\MiPro\WorkOrderRepository::consultantName($order) ?: '—') ?></strong></div>
        </div>

        <h2>بنود التحقق الميداني (إجراء 155)</h2>
        <table>
            <thead>
                <tr>
                    <th style="width:90px;">رقم الإجراء</th>
                    <th>الإجراء الفني</th>
                    <th style="width:70px;">نعم</th>
                    <th style="width:70px;">لا</th>
                    <th>ملاحظات</th>
                </tr>
            </thead>
            <tbody>
                <?php
                foreach (SubmissionPackDataBuilder::form155Steps() as $step):
                ?>
                    <tr>
                        <td style="text-align:center;"><strong><?= Security::e($step['code']) ?></strong></td>
                        <td><?= Security::e($step['label']) ?></td>
                        <td style="text-align:center;">☐</td>
                        <td style="text-align:center;">☐</td>
                        <td><?= Security::e($step['note']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div class="sigs">
            <div class="sig"><strong>ممثل المقاول (<?= Security::e(Helpers::contractorName()) ?>)</strong><div style="margin-top:2rem; color:#74726b;">الاسم والتوقيع والتاريخ</div></div>
            <div class="sig"><strong>مراقب / مهندس الاستشاري</strong><div style="margin-top:2rem; color:#74726b;">الاسم والتوقيع والتاريخ</div></div>
            <div class="sig"><strong>ممثل الشركة السعودية للكهرباء</strong><div style="margin-top:2rem; color:#74726b;">الاعتماد والختم</div></div>
        </div>
    </div>

    <!-- Page 2: قائمة تدقيق ما قبل إجراء 155 (23 مستنداً رسمياً) -->
    <div class="sheet page-break">
        <h1>قائمة تدقيق ما قبل إجراء 155 (23 مستنداً) — <?= Security::e(Helpers::appName()) ?></h1>
        <p style="margin:0 0 0.75rem; color:#74726b; font-size:0.86rem;">
            إجراءات إلزامية قبل 155: <strong>222 (GIS)</strong> ← <strong>زرع الأصول على SAP</strong> ← <strong>211</strong> ← <strong>155</strong> · أمر العمل <span dir="ltr"><strong><?= Security::e((string)$order['wo_number']) ?></strong></span>
        </p>
        <table>
            <thead>
                <tr>
                    <th style="width:45px;">م</th>
                    <th>المستند / النموذج المطلوب في الحزمة</th>
                    <th style="width:75px;">ينطبق</th>
                    <th style="width:85px;">لا ينطبق</th>
                    <th style="width:160px;">ملاحظات / مرجع</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $pre155Rows = ($pre155Audit ?? []) !== []
                    ? $pre155Audit
                    : SubmissionPackDataBuilder::build($order, $boqItems, [], $documents, [])['pre155_audit'];
                foreach ($pre155Rows as $row):
                ?>
                    <tr>
                        <td style="text-align:center;"><?= Security::e($row['num']) ?></td>
                        <td><?= Security::e($row['label']) ?></td>
                        <td style="text-align:center; font-size:1.05rem;"><?= !empty($row['applicable']) ? '☑' : '☐' ?></td>
                        <td style="text-align:center; font-size:1.05rem;"><?= empty($row['applicable']) ? '☑' : '☐' ?></td>
                        <td style="font-size:0.78rem; color:#4b4944;"><?= Security::e((string)($row['note'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <!-- Page 3: بطاقة تسليم الموقع (Site Inspection Card) -->
    <div class="sheet page-break">
        <h1>بطاقة تسليم الموقع للمقاول (SITE INSPECTION CARD)</h1>
        <p style="margin:0; color:#74726b; font-size:0.86rem;">إدارة كهرباء <?= Security::e((string)($order['region'] ?: 'جدة')) ?> — دائرة الإنشاءات والتوزيع</p>

        <div class="grid">
            <div class="cell"><span>رقم أمر العمل (Work Order No.)</span><strong dir="ltr"><?= Security::e((string)$order['wo_number']) ?></strong></div>
            <div class="cell"><span>رقم العقد (Contract No.)</span><strong dir="ltr"><?= Security::e((string)($order['contract_no'] ?: '—')) ?></strong></div>
            <div class="cell"><span>الموقع (Location)</span><strong><?= Security::e((string)($order['location'] ?: '—')) ?></strong></div>
            <div class="cell"><span>تاريخ التسليم</span><strong dir="ltr"><?= Security::e((string)($order['delivery_date'] ?: date('Y-m-d'))) ?></strong></div>
            <div class="cell"><span>عدد البنود المنفذة</span><strong><?= Security::e(count($boqItems)) ?> بند</strong></div>
            <div class="cell"><span>المستندات المرفقة</span><strong><?= Security::e(count($documents)) ?> مستند</strong></div>
        </div>
        <?php foreach (\MiPro\DocumentRepository::hiddenCopyLines($hiddenDocCopies ?? []) as $hiddenLine): ?>
            <p class="doc-hidden-copy" style="margin:0.3rem 0; font-size:0.8rem;"><?= Security::e($hiddenLine) ?></p>
        <?php endforeach; ?>

        <h2>سجل الزيارات وملاحظات تفتيش الموقع</h2>
        <table>
            <thead>
                <tr>
                    <th style="width:120px;">التاريخ</th>
                    <th style="width:90px;">الوقت</th>
                    <th>ملاحظات التفتيش والموقع</th>
                    <th style="width:180px;">مفتش الموقع / الاستشاري</th>
                </tr>
            </thead>
            <tbody>
                <tr><td style="height:42px;"></td><td></td><td></td><td></td></tr>
                <tr><td style="height:42px;"></td><td></td><td></td><td></td></tr>
                <tr><td style="height:42px;"></td><td></td><td></td><td></td></tr>
            </tbody>
        </table>

        <p style="font-size:0.82rem; color:#45443f;">ملاحظة: حسب شروط العقد الموحد، الكشف على الموقع وإعادة الوضع لما كان عليه مسؤولية المقاول وفق مواصفات الشركة السعودية للكهرباء والجهات المختصة.</p>
    </div>
</body>
</html>
