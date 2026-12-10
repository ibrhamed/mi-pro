<?php
declare(strict_types=1);

use MiPro\DocumentRepository;
use MiPro\Helpers;
use MiPro\Security;

/** @var array<int, array<string, mixed>> $runs */
?>

<div class="page-header">
    <div>
        <h1 class="page-title">النسخ الاحتياطي واختبار الاستعادة الفعلي</h1>
        <p class="page-desc">إنشاء نسخ احتياطية كاملة لقاعدة البيانات `mi_pro` مع بصمة SHA-256 واختبار استعادة فعلي على قاعدة تحقق مؤقتة</p>
    </div>
    <form method="post" action="<?= Security::e(Helpers::url('/admin/backup/create')) ?>" style="margin:0;">
        <?= Security::csrfField() ?>
        <button type="submit" class="btn btn-primary">+ إنشاء نسخة احتياطية الآن</button>
    </form>
</div>

<?php $settingsTab = 'backup'; require __DIR__ . '/../partials/settings_tabs.php'; ?>
<section class="card">
    <div class="card-header">
        <h2 class="card-title">سجل النسخ الاحتياطية ونتائج الاستعادة (<?= Security::e(count($runs)) ?>)</h2>
    </div>

    <?php if ($runs === []): ?>
        <div class="empty-state">
            <h3>لا توجد نسخ احتياطية بعد</h3>
            <p>اضغط «إنشاء نسخة احتياطية الآن» ثم نفّذ «اختبار استعادة فعلي» للتحقق من سلامة الاسترجاع.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>الملف</th>
                        <th>الحجم</th>
                        <th>الجداول</th>
                        <th>بصمة SHA-256</th>
                        <th>اختبار الاستعادة الفعلي</th>
                        <th>التاريخ</th>
                        <th>إجراء</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($runs as $run): ?>
                        <tr>
                            <td><span class="code"><?= Security::e((string)$run['filename']) ?></span></td>
                            <td class="num"><?= Security::e(DocumentRepository::formatBytes((int)$run['file_size'])) ?></td>
                            <td class="num"><?= Security::e((int)$run['tables_count']) ?></td>
                            <td><span class="code" title="<?= Security::e((string)$run['sha256']) ?>"><?= Security::e(substr((string)$run['sha256'], 0, 12)) ?>…</span></td>
                            <td>
                                <span class="badge <?= ((int)$run['restore_verified']) === 1 ? 'badge-approved' : 'badge-review' ?>">
                                    <?= ((int)$run['restore_verified']) === 1 ? 'تم التحقق بالاستعادة ✓' : 'لم يُختبر بعد' ?>
                                </span>
                                <?php if (!empty($run['restore_report'])): ?>
                                    <span class="wo-sub"><?= Security::e((string)$run['restore_report']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="num"><?= Security::e(Helpers::formatDateTime((string)$run['created_at'])) ?></td>
                            <td>
                                <details class="row-more"><summary title="إجراءات النسخة" aria-label="إجراءات النسخة">⋯</summary><div class="row-more-menu">
                                <form method="post" action="<?= Security::e(Helpers::url('/admin/backup/' . (int)$run['id'] . '/verify')) ?>" style="margin:0;">
                                    <?= Security::csrfField() ?>
                                    <button type="submit" class="btn btn-secondary btn-sm">اختبار استعادة فعلي</button>
                                </form>
                                </div></details>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
