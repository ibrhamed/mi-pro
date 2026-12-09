<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\Helpers;
use MiPro\Security;

/** @var array<int, array<string, mixed>> $users */
$selfId = (int)(Auth::user()['id'] ?? 0);
$boxStyle = 'margin-top:0.45rem;padding:0.6rem;background:var(--surface-2,#f8fafc);border:1px solid var(--border);border-radius:8px;min-width:150px;';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">المستخدمون والصلاحيات (RBAC)</h1>
        <p class="page-desc">إدارة مسارات الاعتماد والصلاحيات حسب المسؤوليات (مهندس، مراجع، معتمد، مالية، مدير نظام)</p>
    </div>
    <a class="btn btn-secondary" href="<?= Security::e(Helpers::url('/orders')) ?>">← أوامر العمل</a>
</div>

<section class="card">
    <div class="card-header">
        <h2 class="card-title">إضافة مستخدم جديد</h2>
    </div>
    <div class="card-body">
        <form method="post" action="<?= Security::e(Helpers::url('/admin/users/create')) ?>">
            <?= Security::csrfField() ?>
            <div class="form-grid-4">
                <div class="form-group">
                    <label class="form-label">الاسم الكامل <span class="required">*</span></label>
                    <input class="input" type="text" name="name" placeholder="مثال: م. أحمد السهلي" required>
                </div>
                <div class="form-group">
                    <label class="form-label">اسم المستخدم <span class="required">*</span></label>
                    <input class="input" type="text" name="username" dir="ltr" placeholder="engineer1" required>
                </div>
                <div class="form-group">
                    <label class="form-label">كلمة المرور <span class="required">*</span></label>
                    <input class="input" type="password" name="password" dir="ltr" minlength="6" required>
                </div>
                <div class="form-group">
                    <label class="form-label">الدور والصلاحية</label>
                    <select class="select" name="role">
                        <?php foreach (Auth::ROLES as $rKey => $rLabel): ?>
                            <option value="<?= Security::e($rKey) ?>"><?= Security::e($rLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary">+ إنشاء المستخدم</button>
            </div>
        </form>
    </div>
</section>

<section class="card">
    <div class="card-header">
        <h2 class="card-title">المستخدمون المسجلون (<?= Security::e(count($users)) ?>)</h2>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>الاسم</th>
                    <th>اسم المستخدم</th>
                    <th>الدور الحالي</th>
                    <th>تغيير الصلاحية</th>
                    <th>تاريخ الإنشاء</th>
                    <th>الحالة</th>
                    <th>كلمة المرور</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($users as $u): ?>
                    <tr>
                        <td class="num"><?= Security::e((int)$u['id']) ?></td>
                        <td>
                            <strong><?= Security::e((string)$u['name']) ?></strong>
                            <details>
                                <summary class="btn btn-secondary btn-sm" style="cursor:pointer;list-style:none;margin-top:0.3rem;white-space:nowrap;">تعديل الاسم</summary>
                                <form method="post" action="<?= Security::e(Helpers::url('/admin/users/' . (int)$u['id'] . '/name')) ?>" style="<?= $boxStyle ?>">
                                    <?= Security::csrfField() ?>
                                    <input class="input" type="text" name="name" value="<?= Security::e((string)$u['name']) ?>" maxlength="<?= Auth::NAME_MAX ?>" required style="margin-bottom:0.4rem;">
                                    <button type="submit" class="btn btn-primary btn-sm">حفظ</button>
                                </form>
                            </details>
                        </td>
                        <td><span class="code"><?= Security::e((string)$u['username']) ?></span></td>
                        <td><span class="badge badge-approved"><?= Security::e(Auth::roleLabel((string)$u['role'])) ?></span></td>
                        <td>
                            <form method="post" action="<?= Security::e(Helpers::url('/admin/users/' . (int)$u['id'] . '/role')) ?>" style="display:flex; gap:0.4rem; margin:0;">
                                <?= Security::csrfField() ?>
                                <select class="select" name="role" style="width:190px; padding:0.35rem 0.5rem;">
                                    <?php foreach (Auth::ROLES as $rKey => $rLabel): ?>
                                        <option value="<?= Security::e($rKey) ?>" <?= $u['role'] === $rKey ? 'selected' : '' ?>><?= Security::e($rLabel) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn btn-secondary btn-sm">حفظ</button>
                            </form>
                        </td>
                        <td class="num"><?= Security::e(Helpers::formatDateTime((string)$u['created_at'])) ?></td>
                        <td>
                            <?php $off = !empty($u['disabled_at']); ?>
                            <form method="post" action="<?= Security::e(Helpers::url('/admin/users/' . (int)$u['id'] . '/disabled')) ?>" style="display:flex; gap:0.4rem; margin:0; align-items:center;">
                                <?= Security::csrfField() ?>
                                <span><?= $off ? 'مقفول' : 'شغال' ?></span>
                                <?php if ((int)$u['id'] !== $selfId): ?>
                                    <input type="hidden" name="disabled" value="<?= $off ? '0' : '1' ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm"><?= $off ? 'فتح' : 'قفل' ?></button>
                                <?php endif; ?>
                            </form>
                        </td>
                        <td>
                            <?php if ((int)$u['id'] !== $selfId): ?>
                                <details>
                                    <summary class="btn btn-secondary btn-sm" style="cursor:pointer;list-style:none;white-space:nowrap;">تعيين كلمة مرور</summary>
                                    <form method="post" action="<?= Security::e(Helpers::url('/admin/users/' . (int)$u['id'] . '/password')) ?>" style="<?= $boxStyle ?>" autocomplete="off">
                                        <?= Security::csrfField() ?>
                                        <label class="form-label">كلمة المرور الجديدة</label>
                                        <input class="input" type="password" name="new_password" dir="ltr" minlength="8" autocomplete="new-password" required style="margin-bottom:0.4rem;">
                                        <label class="form-label">تأكيد كلمة المرور</label>
                                        <input class="input" type="password" name="confirm_password" dir="ltr" minlength="8" autocomplete="new-password" required style="margin-bottom:0.4rem;">
                                        <p class="form-hint">8 أحرف على الأقل، وهيُطلب من المستخدم يغيّرها أول ما يدخل.</p>
                                        <button type="submit" class="btn btn-primary btn-sm">حفظ</button>
                                    </form>
                                </details>
                            <?php else: ?>
                                <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/account/password')) ?>" style="white-space:nowrap;">تغيير كلمة مرورك</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="form-hint" style="padding:0.6rem 1rem;">الحذف النهائي مش متاح عشان سجل التعديلات يفضل محفوظ — استخدم «قفل» لإيقاف الحساب.</p>
</section>
