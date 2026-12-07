<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\Helpers;
use MiPro\Security;

/** @var array<int, array<string, mixed>> $users */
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
                </tr>
            </thead>
            <tbody>
                <?php foreach ($users as $u): ?>
                    <tr>
                        <td class="num"><?= Security::e((int)$u['id']) ?></td>
                        <td><strong><?= Security::e((string)$u['name']) ?></strong></td>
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
                                <?php if ((int)$u['id'] !== (int)(Auth::user()['id'] ?? 0)): ?>
                                    <input type="hidden" name="disabled" value="<?= $off ? '0' : '1' ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm"><?= $off ? 'فتح' : 'قفل' ?></button>
                                <?php endif; ?>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
