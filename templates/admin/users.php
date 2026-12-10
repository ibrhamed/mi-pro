<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\Helpers;
use MiPro\Security;

/** @var array<int, array<string, mixed>> $users */
$selfId = (int)(Auth::user()['id'] ?? 0);
?>

<div class="page-header">
    <div>
        <h1 class="page-title">المستخدمون والصلاحيات (RBAC)</h1>
        <p class="page-desc">إدارة مسارات الاعتماد والصلاحيات حسب المسؤوليات (مهندس، مراجع، معتمد، مالية، مدير نظام)</p>
    </div>
    <?php // «← أوامر العمل» moved to the sidebar («سجل الأوامر») ?>
</div>
<?php $settingsTab = 'users'; require __DIR__ . '/../partials/settings_tabs.php'; ?>

<details class="wz-drawer" id="user-create" style="margin-bottom:1rem;">
    <summary class="wz-drawer-sum">+ إضافة مستخدم جديد</summary>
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
</details>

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
                    <th>تاريخ الإنشاء</th>
                    <th>الحالة</th>
                    <th>إدارة</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($users as $u): ?>
                    <tr>
                        <td class="num"><?= Security::e((int)$u['id']) ?></td>
                        <td>
                            <strong><?= Security::e((string)$u['name']) ?></strong>
                        </td>
                        <td><span class="code"><?= Security::e((string)$u['username']) ?></span></td>
                        <td><span class="badge badge-approved"><?= Security::e(Auth::roleLabel((string)$u['role'])) ?></span></td>
                        <td class="num"><?= Security::e(Helpers::formatDateTime((string)$u['created_at'])) ?></td>
                        <td><?php $off = !empty($u['disabled_at']); ?><?= $off ? 'مقفول' : 'شغال' ?></td>
                        <td>
                            <!-- one menu per user (owner §6.2: ≤ 20 visible buttons): name, role, lock, password — the same forms and routes -->
                            <details class="row-more"><summary title="إدارة المستخدم" aria-label="إدارة المستخدم">⋯</summary><div class="row-more-menu user-menu">
                                <div class="form-label">الاسم</div>
                                <form method="post" action="<?= Security::e(Helpers::url('/admin/users/' . (int)$u['id'] . '/name')) ?>">
                                    <?= Security::csrfField() ?>
                                    <input class="input" type="text" name="name" value="<?= Security::e((string)$u['name']) ?>" maxlength="<?= Auth::NAME_MAX ?>" required style="margin-bottom:0.4rem;">
                                    <button type="submit" class="btn btn-primary btn-sm">حفظ</button>
                                </form>
                                <div class="form-label">الصلاحية</div>
                                <form method="post" action="<?= Security::e(Helpers::url('/admin/users/' . (int)$u['id'] . '/role')) ?>" style="display:flex; gap:0.4rem; margin:0;">
                                <?= Security::csrfField() ?>
                                <select class="select" name="role" style="width:190px; padding:0.35rem 0.5rem;">
                                    <?php foreach (Auth::ROLES as $rKey => $rLabel): ?>
                                        <option value="<?= Security::e($rKey) ?>" <?= $u['role'] === $rKey ? 'selected' : '' ?>><?= Security::e($rLabel) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn btn-secondary btn-sm">حفظ</button>
                            </form>
                                <?php if ((int)$u['id'] !== $selfId): ?>
                                <div class="form-label">الحساب</div>
                                <form method="post" action="<?= Security::e(Helpers::url('/admin/users/' . (int)$u['id'] . '/disabled')) ?>" style="display:flex; gap:0.4rem; margin:0; align-items:center;">
                                <?= Security::csrfField() ?>
                                    <input type="hidden" name="disabled" value="<?= $off ? '0' : '1' ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm"><?= $off ? 'فتح' : 'قفل' ?></button>
                            </form>
                                <div class="form-label">تعيين كلمة مرور</div>
                                <form method="post" action="<?= Security::e(Helpers::url('/admin/users/' . (int)$u['id'] . '/password')) ?>" autocomplete="off">
                                        <?= Security::csrfField() ?>
                                        <label class="form-label">كلمة المرور الجديدة</label>
                                        <input class="input" type="password" name="new_password" dir="ltr" minlength="8" autocomplete="new-password" required style="margin-bottom:0.4rem;">
                                        <label class="form-label">تأكيد كلمة المرور</label>
                                        <input class="input" type="password" name="confirm_password" dir="ltr" minlength="8" autocomplete="new-password" required style="margin-bottom:0.4rem;">
                                        <p class="form-hint">8 أحرف على الأقل، وهيُطلب من المستخدم يغيّرها أول ما يدخل.</p>
                                        <button type="submit" class="btn btn-primary btn-sm">حفظ</button>
                                    </form>
                                <?php else: ?>
                                <a href="<?= Security::e(Helpers::url('/account/password')) ?>">تغيير كلمة مرورك</a>
                                <?php endif; ?>
                            </div></details>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="form-hint" style="padding:0.6rem 1rem;">الحذف النهائي مش متاح عشان سجل التعديلات يفضل محفوظ — استخدم «قفل» لإيقاف الحساب.</p>
</section>
