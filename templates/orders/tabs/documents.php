<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\DocumentRepository;
use MiPro\Helpers;
use MiPro\LifecycleRepository;
use MiPro\PackageMaterialList;
use MiPro\Security;
use MiPro\TrenchCalcEngine;
?>
            <!-- ========================================================= -->
            <!-- TAB 2: المستندات + OCR                                     -->
            <!-- ========================================================= -->
            <div class="section-toolbar">
                <div>
                    <h2 class="card-title">مستندات أمر العمل والقراءة التلقائية (Excel / OCR)</h2>
                    <p class="form-hint" style="margin:0.2rem 0 0;">ارفع الكروكي وموازنة مواد UDS وبيان المستودع (صرفية SAP اختيارية لما تيجي)؛ يقوم النظام بالقراءة والتحليل تلقائياً. نموذج حساب الكميات بيطلّعه النظام، ولو رفعت نسخة معمولة قبل كده بتتقارن بحساب النظام بس.</p>
                </div>
            </div>

            <?php // step 1 «الهوية والحزمة» (owner 2026-12-10): first what the system read — the package check of RulesEngine::buildReadinessGate
                  // (إلزامي / مشروط / مخرج النظام and its state), the exceptions on top; no input here ?>
            <?php $rgRows = is_array($readinessGate ?? null) ? $readinessGate : []; ?>
            <?php if ($rgRows !== []): ?>
                <?php usort($rgRows, static fn(array $x, array $y): int => (($x['class'] ?? '') === 'badge-approved') <=> (($y['class'] ?? '') === 'badge-approved')); ?>
                <div class="table-wrap pkg-check" id="package-check">
                    <table class="table rn040-compact-table">
                        <thead><tr><th>مستند / بيان الحزمة</th><th style="width:110px;">النوع</th><th style="width:220px;">الحالة</th></tr></thead>
                        <tbody>
                            <?php foreach ($rgRows as $rg): ?>
                                <tr>
                                    <td><?= Security::e((string)$rg['name']) ?></td>
                                    <td class="form-hint"><?= Security::e((string)$rg['requirement']) ?></td>
                                    <td><span class="badge <?= Security::e((string)$rg['class']) ?>"><?= Security::e((string)$rg['status']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <!-- Inline Multi-File Drag-Drop Zone Directly Inside Order -->
            <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                <form id="order-dropzone" class="dropzone" method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/upload-batch')) ?>" enctype="multipart/form-data" style="margin-bottom:1rem; padding:1.25rem;">
                    <?= Security::csrfField() ?>
                    <h3 style="margin:0 0 0.35rem; font-size:1rem;">اسحب ملفات إضافية لهذا الأمر هنا أو اخترها</h3>
                    <p style="margin:0 0 0.7rem; font-size:0.86rem; color:var(--text-muted);">يتعرّف النظام تلقائياً على الكروكي وصرفية SAP وحساب الكميات، يقرأها، يكمل بيانات الأمر الناقصة، ويجهّز المقترحات فوراً.</p>
                    <label class="btn btn-primary btn-sm" style="cursor:pointer;">
                        + اختر ملفات (رفع وتحليل فوري)
                        <input id="order-batch-input" type="file" name="batch_files[]" multiple accept=".pdf,.png,.jpg,.jpeg,.webp,.xlsx,.csv" style="display:none;">
                    </label>
                    <div id="order-batch-status" class="form-hint" style="margin-top:0.45rem;"></div>
                </form>
                <script>
                (function () {
                    var dz = document.getElementById('order-dropzone');
                    var inp = document.getElementById('order-batch-input');
                    var st = document.getElementById('order-batch-status');
                    if (!dz || !inp) return;
                    function go() {
                        if (inp.files && inp.files.length > 0) {
                            st.textContent = 'جاري رفع وقراءة ' + inp.files.length + ' ملف وتحديث المقايسة تلقائياً...';
                            dz.submit();
                        }
                    }
                    inp.addEventListener('change', go);
                    ['dragenter', 'dragover'].forEach(function (ev) {
                        dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.add('is-over'); });
                    });
                    ['dragleave', 'drop'].forEach(function (ev) {
                        dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.remove('is-over'); });
                    });
                    dz.addEventListener('drop', function (e) {
                        if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
                            inp.files = e.dataTransfer.files;
                            go();
                        }
                    });
                })();
                </script>
            <?php endif; ?>


            <?php if ($documents === []): ?>
                <div class="empty-state" style="padding:1.75rem;">
                    <h3>لا توجد مستندات مرفوعة بعد</h3>
                    <p>ارفع ملف الكروكي (PDF/صورة) أو موازنة مواد UDS أو بيان المستودع (صرفية SAP اختيارية).</p>
                </div>
            <?php else: ?>
                <div class="table-wrap" style="margin-top:1rem;">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>اسم الملف وتقسيم الصفحات</th>
                                <th>النوع</th>
                                <th>الحجم</th>
                                <th>حالة القراءة</th>
                                <th>المطلوب منك</th>
                                <th>إجراءات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            // batch 30: the sections of a split bundle are listed under it (by page), kind names in Arabic only
                            $docIdsShown = array_flip(array_map(static fn(array $d): int => (int)$d['id'], $documents));
                            $docChildren = [];
                            foreach ($documents as $d) {
                                $pid = (int)($d['parent_doc_id'] ?? 0);
                                if ($pid > 0 && isset($docIdsShown[$pid])) {
                                    $docChildren[$pid][] = $d;
                                }
                            }
                            $docRows = [];
                            foreach ($documents as $d) {
                                $pid = (int)($d['parent_doc_id'] ?? 0);
                                if ($pid > 0 && isset($docIdsShown[$pid])) {
                                    continue;
                                }
                                $docRows[] = [$d, false];
                                $kids = $docChildren[(int)$d['id']] ?? [];
                                usort($kids, static fn(array $x, array $y): int => [(int)$x['page_from'], (int)$x['id']] <=> [(int)$y['page_from'], (int)$y['id']]);
                                foreach ($kids as $kid) {
                                    $docRows[] = [$kid, true];
                                }
                            }
                            $resplitIds = array_flip($resplitDocIds ?? []);
                            // the office material list is stored as «الكروكي» (a lone PDF): this table names it by its newest
                            // reading (ocrResults come newest first) — the name only, doc_type and what depends on it unchanged
                            $officeListDocs = [];
                            foreach ($ocrResults ?? [] as $ocr) {
                                $officeListDocs[(int)($ocr['document_id'] ?? 0)] ??= PackageMaterialList::isOfficeListOnly((string)($ocr['extracted_text'] ?? ''));
                            }
                            $canEditDocs = !$isLocked && Auth::can('orders.edit');
                            ?>
                            <?php foreach ($docRows as [$doc, $isSection]): ?>
                                <tr<?= $isSection ? ' class="doc-section" data-doc-section' : '' ?>>
                                    <td<?= $isSection ? ' style="padding-inline-start:2rem;"' : '' ?>>
                                        <?php if ($isSection): ?><span aria-hidden="true">↳ </span><?php endif; ?>
                                        <strong><?= Security::e((string)$doc['original_name']) ?></strong>
                                        <?php if (!empty($doc['page_range'])): ?>
                                            <span class="wo-sub"><?= Security::e((string)$doc['page_range']) ?></span>
                                        <?php endif; ?>
                                        <?php if ($isSection): ?>
                                            <?= Helpers::techDetails(['ثقة ترتيب الصفحات' => $doc['kind_confidence'] !== null ? number_format((float)$doc['kind_confidence'], 2) : '',
                                                'السبب' => (string)($doc['kind_why'] ?? ''), 'الصفحات في الحزمة' => (int)$doc['page_from'] . '-' . (int)$doc['page_to']]) ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php
                                        // a section, or a whole document the system typed / questioned (kind_why): its kind can be picked
                                        $wholeKind = !$isSection && ($doc['parent_doc_id'] ?? null) === null && ($doc['kind_why'] ?? null) !== null && $doc['parse_status'] !== 'split';
                                        $looksLab = $wholeKind && $doc['kind_why'] === DocumentRepository::KIND_LOOKS_LAB;
                                        $kindUnset = $isSection && DocumentRepository::kindUnset($doc);
                                        $kindOpen = $kindUnset || $looksLab;
                                        ?>
                                        <?php if ($isSection): ?>
                                            <span class="badge <?= $kindUnset ? 'badge-review' : 'badge-neutral' ?>"><?= Security::e(DocumentRepository::sectionKindLabel($doc)) ?></span>
                                        <?php else: ?>
                                            <?php // only a whole «الكروكي» the system typed: not a bundle, not a type questioned or picked (kind_why)
                                            $isOfficeList = $doc['doc_type'] === 'sketch' && ($doc['parent_doc_id'] ?? null) === null && $doc['parse_status'] !== 'split'
                                                && ($doc['kind_why'] ?? null) === null && !empty($officeListDocs[(int)$doc['id']]); ?>
                                            <?= Security::e(DocumentRepository::docTypeLabel($isOfficeList ? 'materials_list' : (string)$doc['doc_type'])) ?>
                                            <?php if ($looksLab): ?><span class="badge badge-review"><?= Security::e(DocumentRepository::KIND_LOOKS_LAB) ?></span><?php endif; ?>
                                        <?php endif; ?>
                                        <?php if ($canEditDocs && ($isSection || $wholeKind)): ?>
                                            <?php $kindPick = $kindUnset ? (DocumentRepository::suggestedKind($doc) ?? 'other') : ($looksLab ? 'lab_cert' : (string)$doc['doc_type']); ?>
                                            <<?= $kindOpen ? 'div' : 'details' ?>>
                                                <?php if (!$kindOpen): ?><summary class="form-hint" style="cursor:pointer;">غيّر النوع</summary><?php endif; ?>
                                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/' . (int)$doc['id'] . '/kind')) ?>" style="margin:0.3rem 0 0; display:flex; gap:0.3rem; flex-wrap:wrap;" data-doc-kind-form>
                                                    <?= Security::csrfField() ?>
                                                    <select class="select" name="doc_type" aria-label="<?= $isSection ? 'نوع القسم' : 'نوع المستند' ?>">
                                                        <?php foreach (DocumentRepository::SECTION_KINDS as $sk): ?>
                                                            <option value="<?= Security::e($sk) ?>"<?= $sk === $kindPick ? ' selected' : '' ?>><?= Security::e(DocumentRepository::SECTION_KIND_LABELS[$sk]) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <button type="submit" class="btn btn-secondary btn-sm"><?= $kindOpen ? 'حدّد النوع' : 'احفظ النوع' ?></button>
                                                </form>
                                            </<?= $kindOpen ? 'div' : 'details' ?>>
                                        <?php endif; ?>
                                        <?php if (!$isSection): ?>
                                            <?php if ($canEditDocs && isset($resplitIds[(int)$doc['id']])): ?>
                                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/' . (int)$doc['id'] . '/resplit')) ?>" style="margin:0.3rem 0 0;" data-doc-resplit>
                                                    <?= Security::csrfField() ?>
                                                    <button type="submit" class="btn btn-secondary btn-sm" title="قسّم الملف لأقسام بنوعها من القراءة الموجودة">أعد التقسيم</button>
                                                </form>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="num"><?= Security::e(DocumentRepository::formatBytes((int)$doc['file_size'])) ?></td>
                                    <td>
                                        <span class="badge <?= $doc['parse_status'] === 'failed' ? 'badge-error' : ($doc['parse_status'] === 'pending' ? 'badge-neutral' : 'badge-approved') ?>">
                                            <?= Security::e($doc['parse_status'] === 'split' ? 'حزمة مقسّمة' : (string)$doc['parse_status']) ?>
                                        </span>
                                        <?php if (!empty($doc['parse_summary'])): ?>
                                            <span class="wo-sub"><?= Security::e((string)$doc['parse_summary']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="form-hint"><?= Security::e(\MiPro\Helpers::plain((string)($doc['action_required'] ?: \MiPro\IntakeService::computeActionRequired($doc)))) ?></td>
                                    <td>
                                        <div style="display:flex; gap:0.35rem; flex-wrap:wrap;">
                                            <?php
                                            $docExt = strtolower(pathinfo((string)$doc['original_name'], PATHINFO_EXTENSION));
                                            if (in_array($docExt, ['pdf', 'png', 'jpg', 'jpeg', 'webp'], true)):
                                            ?>
                                                <a class="btn btn-primary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/' . (int)$doc['id'] . '/view')) ?>" target="_blank" rel="noopener">معاينة</a>
                                            <?php endif; ?>
                                            <details class="row-more">
                                                <summary title="باقي إجراءات المستند" aria-label="باقي إجراءات المستند">⋯</summary>
                                                <div class="row-more-menu">
                                            <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/' . (int)$doc['id'] . '/download')) ?>">تنزيل</a>
                                            <?php if (Auth::can('orders.edit')): // review M3: parse / delete need orders.edit ?>
                                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/' . (int)$doc['id'] . '/parse')) ?>" style="margin:0;">
                                                <?= Security::csrfField() ?>
                                                <button type="submit" class="btn btn-secondary btn-sm">قراءة / OCR</button>
                                            </form>
                                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/' . (int)$doc['id'] . '/delete')) ?>" style="margin:0;" onsubmit="return confirm('حذف هذا المستند؟');">
                                                <?= Security::csrfField() ?>
                                                <button type="submit" class="btn btn-danger-outline btn-sm">حذف</button>
                                            </form>
                                            <?php endif; ?>
                                                </div>
                                            </details>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <?php foreach (DocumentRepository::hiddenCopyLines($hiddenDocCopies ?? []) as $hiddenLine): ?>
                <p class="form-hint doc-hidden-copy" style="margin:0.4rem 0 0;"><?= Security::e($hiddenLine) ?></p>
            <?php endforeach; ?>

            <!-- «أدوات المستندات والقراءة» (order wizard 2026-12-10): the input tools of step 1, closed — content unchanged -->
            <details class="wz-drawer no-print" id="doc-tools" data-fold="doc-tools">
                <summary class="wz-drawer-sum">أدوات المستندات والقراءة <span class="form-hint">(رفع مستند بنوعه، القوالب، نتائج القراءة OCR)</span></summary>
                <div class="wz-drawer-body">
                <div style="display:flex; gap:0.45rem; flex-wrap:wrap;">
                    <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/templates/sap')) ?>">قالب صرفية SAP</a>
                    <a class="btn btn-secondary btn-sm" href="<?= Security::e(Helpers::url('/templates/qty-calc')) ?>">قالب حساب الكميات</a>
                </div>
                </div>
            <?php if (!$isLocked && Auth::can('orders.edit')): // review M3: editors only (the route asks orders.edit) ?>
            <form class="sub-card" method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/upload')) ?>" enctype="multipart/form-data">
                <?= Security::csrfField() ?>
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="doc_type">نوع المستند</label>
                        <select class="select" id="doc_type" name="doc_type">
                            <?php foreach (DocumentRepository::DOC_TYPES as $tKey => $tLabel): ?>
                                <option value="<?= Security::e($tKey) ?>"><?= Security::e($tLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="document_file">اختر الملف (PDF, PNG, JPG, XLSX, CSV)</label>
                        <input class="input" type="file" id="document_file" name="document_file" accept=".pdf,.png,.jpg,.jpeg,.webp,.xlsx,.csv" required>
                    </div>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">رفع المستند وتحليله</button>
                </div>
            </form>
            <?php endif; ?>
            <?php if ($ocrResults !== []): ?>
                <?php
                // owner 2026-12-08: the order already has the detailed drawing segments (imported rows carry ext_key / source_ref / from_ref) —
                // pushing the sketch lengths too would double the trench table (order 172), so the push button is hidden
                // same rule as the server-side refusal (TrenchCalcEngine::detailedSegmentCount: ext_key / source_ref / from_ref)
                $hasDrawingSegments = (int)($detailedSegments ?? 0) > 0;
                ?>
                <div style="margin-top:1.5rem;">
                    <h3 class="card-title" style="margin-bottom:0.85rem;">نتائج قراءة الكروكي والمستندات (OCR)</h3>
                    <?php foreach ($ocrResults as $ocr): ?>
                        <?php
                        $detectedItems = json_decode((string)($ocr['extracted_items_json'] ?? '[]'), true);
                        if (!is_array($detectedItems)) {
                            $detectedItems = [];
                        }
                        ?>
                        <div class="sub-card" style="margin-bottom:1rem;">
                            <div class="log-top">
                                <strong><?= Security::e((string)$ocr['original_name']) ?></strong>
                                <div class="log-meta">
                                    <?php // batch 28b: the reader name and its confidence % for the owner only (in «تفاصيل فنية» below) ?>
                                    <?php if (!empty($ocr['detected_wo_number'])): ?>
                                        رقم الأمر: <span class="code"><?= Security::e((string)$ocr['detected_wo_number']) ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($ocr['detected_wo_type'])): ?>
                                        · النوع: <span class="code"><?= Security::e((string)$ocr['detected_wo_type']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?= \MiPro\Helpers::techDetails(['القارئ' => (string)$ocr['engine'], 'الثقة' => (int)$ocr['confidence'] . '%']) ?>

                            <?php if ($detectedItems !== []): ?>
                                <div style="margin:0.5rem 0 0.75rem; display:flex; gap:0.4rem; flex-wrap:wrap; align-items:center;">
                                    <?php foreach ($detectedItems as $di): ?>
                                        <span class="badge badge-ready">
                                            <?= Security::e((string)($di['code'] ?? '')) ?>
                                            <?= !empty($di['qty']) ? ': ' . Security::e((string)$di['qty']) : '' ?>
                                        </span>
                                    <?php endforeach; ?>
                                    <?php if (!$isLocked && Auth::can('orders.edit') && $hasDrawingSegments): ?>
                                        <span class="form-hint" data-kroki-push-hidden>جدول الحفريات فيه مقاطع الرسم التفصيلية بالفعل — نقل أطوال الكروكي مقفول عشان ما تتكررش.</span>
                                    <?php elseif (!$isLocked && Auth::can('orders.edit')): ?>
                                        <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/' . (int)$ocr['document_id'] . '/ocr-to-trench')) ?>" style="margin:0;">
                                            <?= Security::csrfField() ?>
                                            <button type="submit" class="btn btn-primary btn-sm">نقل أطوال الكروكي إلى جدول الحفريات ←</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/documents/' . (int)$ocr['document_id'] . '/ocr-manual')) ?>">
                                <?= Security::csrfField() ?>
                                <div class="form-group">
                                    <label class="form-label">النص المستخرج (قابل للمراجعة والتصحيح وإعادة التحليل)</label>
                                    <textarea class="textarea" name="ocr_text" rows="4"><?= Security::e((string)($ocr['extracted_text'] ?? '')) ?></textarea>
                                </div>
                                <div class="form-actions" style="margin-top:0.65rem;">
                                    <button type="submit" class="btn btn-secondary btn-sm">حفظ النص وإعادة استخراج البيانات</button>
                                </div>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

                </div>
            </details>
