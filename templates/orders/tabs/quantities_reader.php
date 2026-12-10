<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\DocumentRepository;
use MiPro\Helpers;
use MiPro\HorusReviewImporter;
use MiPro\LifecycleRepository;
use MiPro\Security;
use MiPro\SmartSuggestionEngine;
use MiPro\TrenchCalcEngine;

require __DIR__ . '/quantities_context.php';
?>
<!-- the drawing reader fold of «قراءة المخطط وجدول الحصر», served lazily (GET /orders/{id}?tab=quantities&part=reader)
     when the drawer «أدوات المخطط والإضافات» opens — content unchanged (order wizard 2026-12-10) -->
            <details class="sub-card qty-fold" data-fold="reader">
            <summary>قارئ المخطط والكروكي</summary>
            <?php if ($readerCacheData !== null): ?>
                <?php
                $rcSum   = $readerCacheData['network_summary'] ?? [];
                $rcNodes = $rcSum['nodes'] ?? [];
                $rcLv    = $rcSum['lv_ends_by_size'] ?? [];
                $rcEnts  = $readerCacheData['entities'] ?? [];
                ?>
                <?php if ($drawingSceneReady): ?>
                    <h3 class="qty-sub-title">صفحة المخطط نفسها (القارئ الجديد)</h3>
                    <div class="sub-card" id="drawing-scene-card" style="margin-bottom:1rem;">
                        <p class="form-hint" style="margin-top:0;">الرسم الأصلي، وفوقه خطوط الكابلات اللي القارئ لقاها، ومربع على كل وسم قراه (مقطع، ماسورة، وصلة، معدة). عرض بس، والمربعات مقترحات للمراجعة ومش كميات.</p>
                        <div data-drawing-scene data-csrf="<?= Security::e(Security::csrfToken()) ?>" data-base="<?= Security::e(Helpers::url('/orders/' . (int)$order['id'] . '/drawing/page/')) ?>" data-page="1"></div>
                        <script src="<?= Security::e(Helpers::asset('js/drawing-scene.js')) ?>" defer></script>
                    </div>
                <?php endif; ?>
                <h3 class="qty-sub-title">خريطة مقاطع المخطط (قراءة قارئ المخطط)</h3>
                <div class="sub-card" id="rn056-takeoff-viewer" style="border-right:4px solid var(--sem-teal); margin-bottom:1rem;">
                    <div class="section-toolbar" style="margin-bottom:0.65rem;">
                        <div>
                            <h2 class="card-title" style="color:var(--navy);">عارض مخطط الأزبلت التفاعلي <span class="badge badge-approved num"><?= Security::e((string)($rcSum['total_segments'] ?? 0)) ?> نقطة</span></h2>
                            <span class="form-hint">المصدر: قارئ المخطط · اضغط على أي نقطة لعرض القراءة والدليل</span>
                        </div>
                        <div style="display:flex; gap:0.45rem; flex-wrap:wrap; align-items:center; font-size:0.78rem;">
                            <span class="badge badge-neutral num">الإجمالي: <strong><?= Security::e((string)($rcSum['total_length_m'] ?? '—')) ?> م</strong></span>
                            <span class="badge badge-ready num">محطات: <strong><?= Security::e((string)($rcNodes['substations_count'] ?? '—')) ?></strong></span>
                            <span class="badge badge-approved num">كبائن: <strong><?= Security::e((string)($rcNodes['cabinets_count'] ?? '—')) ?></strong></span>
                            <span class="badge badge-review num">مشكوك (B): <strong><?= Security::e((string)($rcSum['doubt_segments'] ?? '—')) ?></strong></span>
                            <span class="badge badge-neutral num">70: <strong><?= Security::e((string)($rcLv['4x70']['terminations_rn038'] ?? '—')) ?></strong> · 185: <strong><?= Security::e((string)($rcLv['4x185']['terminations_rn038'] ?? '—')) ?></strong> · 300: <strong><?= Security::e((string)($rcLv['4x300']['terminations_rn038'] ?? '—')) ?></strong> · SP: <strong><?= Security::e((string)($rcNodes['joints_500'] ?? '—')) ?></strong></span>
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns:minmax(0,2fr) minmax(260px,1fr); gap:0.85rem; align-items:start;">
                        <div style="background:#0B1F3A; border-radius:14px; padding:0.6rem; position:relative; overflow:hidden;">
                            <svg id="rn056-map-svg" viewBox="0 0 1000 620" style="width:100%; height:360px; display:block; background:radial-gradient(circle at 50% 50%, #12305A 0%, #0B1F3A 100%); border-radius:10px;" role="img" aria-label="خريطة مقاطع مخطط الأزبلت"></svg>
                            <div style="display:flex; gap:0.85rem; flex-wrap:wrap; margin-top:0.5rem; font-size:0.74rem; color:#CBD5E1;">
                                <?php /* نفس مفتاح ألوان المخطط: أحمر 500، أزرق 300، وردي 185، أسود 70 (مفاتيح_ورموز_المخطط §4) */ ?>
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#E5484D;margin-left:4px;"></i>متوسط 3x500</span>
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#3B82F6;margin-left:4px;"></i>منخفض 4x300</span>
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#EC4899;margin-left:4px;"></i>منخفض 4x185</span>
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#0F172A;border:1px solid #FFFFFF;margin-left:4px;"></i>منخفض 4x70</span>
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#94A3B8;margin-left:4px;"></i>مقاس غير مقروء</span>
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#14B8A6;margin-left:4px;"></i>مؤكد</span>
                                <span><i style="display:inline-block;width:9px;height:9px;border-radius:50%;border:2px solid #F5A623;margin-left:4px;"></i>إطار عنبري = يحتاج مراجعة (doubt)</span>
                            </div>
                        </div>
                        <div id="rn056-inspector" style="background:var(--surface-muted); border:1px solid var(--border); border-radius:14px; padding:0.85rem; min-height:220px;">
                            <div style="font-weight:800; font-size:0.95rem; color:var(--navy); margin-bottom:0.4rem;">تفاصيل النقطة المحددة</div>
                            <p id="rn056-ins-empty" class="form-hint" style="margin:0;">اضغط على أي نقطة في المخطط لعرض الطول، والسطح، وعدد الكابلات، والأطراف، والدليل الحرفي.</p>
                            <div id="rn056-ins-body" style="display:none; font-size:0.84rem; line-height:1.7;">
                                <div style="display:flex; justify-content:space-between; align-items:center; gap:0.4rem; margin-bottom:0.35rem;">
                                    <strong id="rn056-ins-label" class="num" style="font-size:1.05rem;"></strong>
                                    <span id="rn056-ins-badge" class="badge badge-neutral"></span>
                                </div>
                                <div>الطول والسطح: <strong id="rn056-ins-len" class="num"></strong> · الجهد/المقاس: <strong id="rn056-ins-volt" class="num"></strong></div>
                                <div>الكابلات: <strong id="rn056-ins-cables" class="num"></strong></div>
                                <div>الأطراف: <span id="rn056-ins-ends"></span></div>
                                <div style="margin-top:0.4rem; padding:0.45rem 0.6rem; background:var(--surface); border-radius:8px; border:1px solid var(--border); font-size:0.78rem; color:var(--text-muted);" id="rn056-ins-ev"></div>
                                <div class="form-hint" style="margin-top:0.45rem;">معاينة قراءة بس — لا تغيّر المقايسة.</div>
                            </div>
                        </div>
                    </div>
                    <script>
                    (function () {
                        var ents = <?= json_encode($rcEnts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                        var svg = document.getElementById('rn056-map-svg');
                        if (!svg || !Array.isArray(ents)) return;
                        var NS = 'http://www.w3.org/2000/svg';
                        var activeIdx = -1;
                        var circles = [];
                        ents.forEach(function (ent, idx) {
                            var p = ent.payload || {};
                            var pt = (p.points && p.points[0]) ? p.points[0] : [0.5, 0.5];
                            var cx = Math.max(14, Math.min(986, pt[0] * 1000));
                            var cy = Math.max(14, Math.min(606, pt[1] * 620));
                            var len = Number(p.length || 1);
                            var r = Math.max(4, Math.min(13, 3.5 + Math.sqrt(len) * 0.7));
                            var SIZE_FILL = {'3x500': '#E5484D', '4x300': '#3B82F6', '4x185': '#EC4899', '4x70': '#0F172A'};
                            var fill = SIZE_FILL[p.size] || ((p.voltage === 'MV') ? '#E5484D' : '#94A3B8');
                            var c = document.createElementNS(NS, 'circle');
                            c.setAttribute('cx', cx.toFixed(1));
                            c.setAttribute('cy', cy.toFixed(1));
                            c.setAttribute('r', r.toFixed(1));
                            c.setAttribute('fill', fill);
                            c.setAttribute('fill-opacity', '0.85');
                            if (p.doubt) {
                                c.setAttribute('stroke', '#F5A623');
                                c.setAttribute('stroke-width', '2.4');
                            } else {
                                c.setAttribute('stroke', '#FFFFFF');
                                c.setAttribute('stroke-width', '0.8');
                            }
                            c.style.cursor = 'pointer';
                            c.addEventListener('click', function () { selectPoint(idx); });
                            svg.appendChild(c);
                            circles.push(c);
                        });

                        function selectPoint(idx) {
                            activeIdx = idx;
                            var ent = ents[idx];
                            var p = ent.payload || {};
                            document.getElementById('rn056-ins-empty').style.display = 'none';
                            document.getElementById('rn056-ins-body').style.display = 'block';
                            document.getElementById('rn056-ins-label').textContent = p.label || '—';
                            var b = document.getElementById('rn056-ins-badge');
                            b.textContent = p.doubt ? 'مشكوك (B)' : 'مؤكد من المخطط';
                            b.className = 'badge ' + (p.doubt ? 'badge-review' : 'badge-approved');
                            document.getElementById('rn056-ins-len').textContent = (p.length ?? '—') + ' م (' + (p.surface || '—') + ')';
                            document.getElementById('rn056-ins-volt').textContent = (p.voltage || '—') + (p.size ? ' · ' + p.size : '');
                            var cabTxt = String(p.cables ?? '—');
                            if (p.lv_cables) cabTxt += ' + ' + p.lv_cables + ' (' + (p.lv_size || 'LV') + ')';
                            document.getElementById('rn056-ins-cables').textContent = cabTxt;
                            document.getElementById('rn056-ins-ends').textContent = (p.from || '—') + ' ← ' + (p.to || '—');
                            document.getElementById('rn056-ins-ev').textContent = p.evidence || '—';
                        }
                        if (ents.length > 0) selectPoint(0);
                    })();
                    </script>
                </div>
            <?php endif; ?>
            <!-- Interactive As-Built Drawing Viewer (proposal_only -> D-09) -->
            <?php if ($qtyPillsShown): ?>
                <h3 class="qty-sub-title">
                    <span><?= Helpers::icon('scan') ?> الكروكي المنفذ والرموز المقروءة منه (اقتراح بس)</span>
                    <span class="badge badge-neutral num"><?= Security::e(count($drawingPills)) ?> رمز مستخرج</span>
                </h3>
                    <div style="margin-top:0.85rem; display:grid; grid-template-columns:repeat(auto-fit, minmax(300px, 1fr)); gap:0.9rem;">
                        <div>
                            <div class="form-hint" style="margin-bottom:0.5rem;">
                                اضغط «+ كمقترح» لإضافة الرمز للمقايسة كمقترح ينتظر تأكيدك. لا يدخل شيء لوحده.
                            </div>
                            <?php if ($drawingPills === []): ?>
                                <div class="alert alert-info" style="margin:0;">لم تُستخرج رموز قابلة للربط بعد — ارفع الكروكي وشغّل «قراءة/استخراج» في تبويب المستندات.</div>
                            <?php else: ?>
                                <div style="display:flex; flex-direction:column; gap:0.45rem;">
                                    <?php foreach ($drawingPills as $dp): ?>
                                        <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem; padding:0.45rem 0.65rem; border:1px solid var(--border); border-radius:9px; background:var(--surface-muted); flex-wrap:wrap;">
                                            <div style="font-size:0.84rem;">
                                                <span class="code num"><?= Security::e($dp['code']) ?></span>
                                                <strong style="margin-right:0.35rem;"><?= Security::e(Helpers::strSub($dp['label'], 0, 48)) ?></strong>
                                                <span class="form-hint num">(× <?= Security::e($dp['qty']) ?>)</span>
                                            </div>
                                            <?php if (!$isLocked && Auth::can('orders.edit')): ?>
                                                <form method="post" action="<?= Security::e(Helpers::url('/orders/' . $orderId . '/drawing/propose')) ?>" style="margin:0;">
                                                    <?= Security::csrfField() ?>
                                                    <input type="hidden" name="item_code" value="<?= Security::e($dp['code']) ?>">
                                                    <input type="hidden" name="quantity" value="<?= Security::e((string)$dp['qty']) ?>">
                                                    <input type="hidden" name="entity_tag" value="<?= Security::e($dp['label']) ?>">
                                                    <button type="submit" class="btn btn-secondary btn-sm">+ كمقترح</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                        <?php if ($previewDocUrl !== ''): ?>
                            <div style="border:1px solid var(--border); border-radius:10px; overflow:hidden; min-height:340px; display:flex; flex-direction:column; background:#0B1F3A;">
                                <div style="padding:0.45rem 0.75rem; color:#F8FAFC; font-size:0.8rem; display:flex; justify-content:space-between; align-items:center;">
                                    <span><?= Security::e($previewDocName) ?></span>
                                    <a href="<?= Security::e($previewDocUrl) ?>" target="_blank" rel="noopener" style="color:#14B8A6;">فتح كامل ↗</a>
                                </div>
                                <iframe src="<?= Security::e($previewDocUrl) ?>" title="معاينة الكروكي المنفذ" style="width:100%; flex:1; min-height:300px; border:0; background:#fff;"></iframe>
                            </div>
                        <?php endif; ?>
                    </div>
            <?php endif; ?>
            </details>
