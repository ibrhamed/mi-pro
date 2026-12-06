<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/** @var array<string, string> $errors */
/** @var array{wo_number:string,wo_type:string,contract_no:string,location:string} $old */
/** @var array<string, string> $woTypes */
/** @var array<int, array<string, mixed>> $contracts */
/** @var array<int, array<string, mixed>> $olapChoices OLAP jobs of the number when it has several (user picks one) */
/** @var bool $manualHeader the number is not in أولاب: type / contract typed by hand (exception) */
$olapChoices = $olapChoices ?? [];
$manualHeader = $manualHeader ?? false;
?>

<div class="page-header">
    <div>
        <h1 class="page-title">إضافة أمر عمل جديد</h1>
        <p class="page-desc">أدخل رقم الأمر فقط — النوع والعقد وقائمة الأسعار تُؤخذ من أولاب تلقائياً</p>
    </div>
    <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/orders')) ?>">← العودة للقائمة</a>
</div>

<section class="card form-card">
    <div class="card-header">
        <h2 class="card-title">بيانات أمر العمل الأساسية</h2>
    </div>

    <div class="card-body">
        <?php if (!empty($errors['form'])): ?>
            <div class="alert alert-error" role="alert">
                <?= Security::e($errors['form']) ?>
            </div>
        <?php endif; ?>

        <form method="post" action="<?= Security::e(Helpers::url('/orders/create')) ?>" novalidate>
            <?= Security::csrfField() ?>

            <div class="form-grid">
                <div class="form-group">
                    <label class="form-label" for="wo_number">
                        رقم أمر العمل <span class="required">*</span>
                    </label>
                    <input
                        class="input <?= !empty($errors['wo_number']) ? 'is-invalid' : '' ?>"
                        type="text"
                        id="wo_number"
                        name="wo_number"
                        value="<?= Security::e($old['wo_number']) ?>"
                        inputmode="numeric"
                        pattern="[0-9]+"
                        dir="ltr"
                        placeholder="مثال: 2026040215"
                        maxlength="32"
                        required
                        autofocus
                    >
                    <?php if (!empty($errors['wo_number'])): ?>
                        <span class="field-error"><?= Security::e($errors['wo_number']) ?></span>
                    <?php else: ?>
                        <span class="form-hint">النوع والعقد وقائمة الأسعار من أولاب (OLAP) — لا تُدخل يدوياً.</span>
                    <?php endif; ?>
                </div>

                <?php if ($olapChoices !== []): ?>
                <div class="form-group">
                    <label class="form-label" for="olap_job">الأمر في أولاب (نوع / عقد) <span class="required">*</span></label>
                    <select class="select <?= !empty($errors['olap_job']) ? 'is-invalid' : '' ?>" id="olap_job" name="olap_job" required>
                        <option value="">— اختر —</option>
                        <?php foreach ($olapChoices as $oj): ?>
                            <option value="<?= Security::e($oj['wo_type_code'] . '|' . $oj['contract_no']) ?>"><?= Security::e($oj['wo_type_code'] . ' — ' . ($oj['wo_type_name'] ?? '') . ' / عقد ' . $oj['contract_no']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="<?= !empty($errors['olap_job']) ? 'field-error' : 'form-hint' ?>"><?= Security::e($errors['olap_job'] ?? 'المصدر: أولاب (موقف أوامر عمل مقاول).') ?></span>
                </div>
                <?php endif; ?>

                <?php if ($manualHeader): ?>
                <div class="form-group">
                    <label class="form-label" for="wo_type">
                        نوع أمر العمل <span class="required">*</span>
                    </label>
                    <input
                        class="input <?= !empty($errors['wo_type']) ? 'is-invalid' : '' ?>"
                        type="text"
                        id="wo_type"
                        name="wo_type"
                        list="wo-types-list"
                        value="<?= Security::e($old['wo_type']) ?>"
                        placeholder="مثال: 402 أو 430 أو 450"
                        maxlength="20"
                        required
                    >
                    <datalist id="wo-types-list">
                        <?php foreach ($woTypes as $code => $label): ?>
                            <option value="<?= Security::e($code) ?>"><?= Security::e($label) ?></option>
                        <?php endforeach; ?>
                    </datalist>
                    <?php if (!empty($errors['wo_type'])): ?>
                        <span class="field-error"><?= Security::e($errors['wo_type']) ?></span>
                    <?php else: ?>
                        <span class="form-hint">اختر من الأنواع الشائعة (402، 430، 450...) أو أدخل النوع مباشرة.</span>
                    <?php endif; ?>
                </div>

                <div class="form-group">
                    <label class="form-label" for="contract_no">رقم العقد</label>
                    <input
                        class="input <?= !empty($errors['contract_no']) ? 'is-invalid' : '' ?>"
                        type="text"
                        id="contract_no"
                        name="contract_no"
                        list="sec-contracts-list"
                        value="<?= Security::e($old['contract_no']) ?>"
                        dir="ltr"
                        placeholder="مثال: 4400023690"
                        maxlength="60"
                    >
                    <datalist id="sec-contracts-list">
                        <?php foreach ($contracts as $con): ?>
                            <option value="<?= Security::e((string)$con['contract_no']) ?>"><?= Security::e((string)$con['contractor_name']) ?></option>
                        <?php endforeach; ?>
                    </datalist>
                    <?php if (!empty($errors['contract_no'])): ?>
                        <span class="field-error"><?= Security::e($errors['contract_no']) ?></span>
                    <?php else: ?>
                        <span class="form-hint">إدخال يدوي — الرقم غير موجود في أولاب.</span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <div class="form-group">
                    <label class="form-label" for="location">الموقع / الحي / المنطقة</label>
                    <input
                        class="input <?= !empty($errors['location']) ? 'is-invalid' : '' ?>"
                        type="text"
                        id="location"
                        name="location"
                        value="<?= Security::e($old['location']) ?>"
                        placeholder="مثال: الرياض — حي الياسمين"
                        maxlength="255"
                    >
                    <?php if (!empty($errors['location'])): ?>
                        <span class="field-error"><?= Security::e($errors['location']) ?></span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary">حفظ وإنشاء أمر العمل</button>
                <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/orders')) ?>">إلغاء</a>
            </div>
        </form>
    </div>
</section>
