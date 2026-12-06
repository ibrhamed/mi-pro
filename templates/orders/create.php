<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/** @var array<string, string> $errors */
/** @var array{wo_number:string,wo_type:string,contract_no:string,location:string} $old */
/** @var array<string, string> $woTypes */
/** @var array<int, array<string, mixed>> $contracts */
?>

<div class="page-header">
    <div>
        <h1 class="page-title">إضافة أمر عمل جديد</h1>
        <p class="page-desc">إدخال بيانات أمر العمل يدوياً في سجل MI PRO</p>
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
                        <span class="form-hint">أرقام إنجليزية فقط (0-9) وغير مكرر في النظام.</span>
                    <?php endif; ?>
                </div>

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
                    <?php endif; ?>
                </div>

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
