<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/**
 * The ONE upload component (owner §6.2 «one upload component», 2026-12-10): the intake dropzone that was on /orders, now
 * shared by /orders (?intake=1 opens it) and the /today upload dialog. Pick files or a folder, or drop them: it posts to
 * /orders/intake at once. Reads $intakeNeedsNumber (1.11: the number field shows only when the last intake could not read it).
 */
?>
<form id="intake-form" class="dropzone" method="post" action="<?= Security::e(Helpers::url('/orders/intake')) ?>" enctype="multipart/form-data">
    <?= Security::csrfField() ?>
    <h2>ارفع ملفات أمر العمل هنا</h2>
    <p>اسحب فولدر أمر العمل أو اختر الملفات؛ يتعرّف MI PRO تلقائياً على رقم الأمر ونوعه ويقرأ الكروكي وصرفية SAP ونموذج حساب الكميات ويجهّز المقايسة.</p>

    <div style="display:flex; justify-content:center; gap:0.6rem; flex-wrap:wrap;">
        <label class="btn btn-primary" style="cursor:pointer;">
            اختر ملفات
            <input id="intake-files" type="file" name="intake_files[]" multiple accept=".pdf,.png,.jpg,.jpeg,.webp,.xlsx,.xls,.csv" style="display:none;">
        </label>
        <label class="btn btn-secondary" style="cursor:pointer;">
            اختر فولدر
            <input id="intake-folder" type="file" name="intake_files[]" webkitdirectory directory multiple style="display:none;">
        </label>
        <button id="intake-submit" type="submit" class="btn btn-secondary" style="display:none;">بدء المعالجة</button>
    </div>

    <?php if (!empty($intakeNeedsNumber)): // 1.11: only when the last intake could not read the number from the files ?>
        <div class="form-group" style="max-width:280px; margin:0.65rem auto 0;">
            <label class="form-label" for="intake-wo-no">رقم أمر العمل (لم يُلتقط من الملفات السابقة)</label>
            <input id="intake-wo-no" type="text" inputmode="numeric" name="manual_wo_number" class="input num" placeholder="مثال: 252065378" dir="ltr">
        </div>
    <?php endif; ?>
    <div id="intake-status" class="form-hint" style="margin-top:0.65rem;"></div>

    <div class="format-pills">
        <span class="format-pill">PDF كروكي / أزبلت</span>
        <span class="format-pill">صور ممسوحة</span>
        <span class="format-pill">Excel صرفية SAP</span>
        <span class="format-pill">Excel حساب كميات</span>
    </div>
</form>

<script>
(function () {
    var dz = document.getElementById('intake-form');
    var fFiles = document.getElementById('intake-files');
    var fFolder = document.getElementById('intake-folder');
    var statusEl = document.getElementById('intake-status');
    if (!dz || !fFiles || !fFolder) return;

    function autoSubmit(input) {
        if (input.files && input.files.length > 0) {
            statusEl.textContent = 'جاري رفع وتحليل ' + input.files.length + ' ملف...';
            dz.submit();
        }
    }
    fFiles.addEventListener('change', function () { autoSubmit(fFiles); });
    fFolder.addEventListener('change', function () { autoSubmit(fFolder); });

    ['dragenter', 'dragover'].forEach(function (ev) {
        dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.add('is-over'); });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
        dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.remove('is-over'); });
    });
    dz.addEventListener('drop', function (e) {
        if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
            fFiles.files = e.dataTransfer.files;
            autoSubmit(fFiles);
        }
    });
})();
</script>
