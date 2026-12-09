/*
 * MI PRO drawing viewer — HORUS port P4 (docs/horus_asbuilt_port_spec_2026-12-09.md §2.9). Adapted from HORUS
 * resources/js/legacy-workbench/drawing-scene.js + svg-navigation.js, without review, saving, linking or React: an SVG holding
 * the page image (GET <base><n>.png) at the page's own width x height, the colored cable paths and a box for each reading of
 * the new reader (GET <base><n>.json), all in the same display coordinates. Wheel to zoom, drag to move, click a box to see
 * the reading. Show only, except the «ربط مقاطع» mode of P6a (spec §2.4, HORUS route-workbench.js «feeder-segment-click»):
 * a [data-link-route] button on the page starts it for one saved route; a click on a segment box then toggles it, and
 * «احفظ الربط» POSTs the route's links (source_id => cable count) with the page's CSRF token. Nothing reaches the BOQ.
 * Markup: <div data-drawing-scene data-csrf="…" data-base="/orders/172/drawing/page/" data-page="1"></div>
 */
(function () {
    'use strict';
    var NS = 'http://www.w3.org/2000/svg';
    var COLORS = {red: '#E5484D', blue: '#2563EB', magenta: '#D946EF', purple: '#8B5CF6', black: '#111827'};
    var KINDS = {
        segment: ['#16A34A', 'مقطع'], pipe: ['#F97316', 'ماسورة'], joint: ['#DB2777', 'وصلة'],
        termination: ['#7C3AED', 'نهاية'], hdd_mark: ['#F59E0B', 'حفر أفقي HDD'], equipment: ['#0891B2', 'معدة']
    };

    function make(tag, attrs) {
        var n = document.createElementNS(NS, tag);
        Object.keys(attrs || {}).forEach(function (k) { n.setAttribute(k, attrs[k]); });
        return n;
    }

    function el(tag, text, cls) {
        var n = document.createElement(tag);
        if (text !== undefined) { n.textContent = text; }
        if (cls) { n.className = cls; }
        return n;
    }

    function scene(host) {
        var base = host.getAttribute('data-base');
        var bar = el('div', undefined, 'scene-toolbar');
        bar.style.cssText = 'display:flex;gap:.4rem;flex-wrap:wrap;align-items:center;margin-bottom:.4rem;font-size:.8rem;';
        var pagesBox = el('span');
        var btn = function (label, title) { var b = el('button', label, 'btn btn-secondary btn-sm'); b.type = 'button'; b.title = title || label; bar.appendChild(b); return b; };
        bar.appendChild(pagesBox);
        var full = btn('الصفحة كاملة'), zin = btn('+', 'تكبير'), zout = btn('−', 'تصغير');
        var layers = {};
        [['image', 'الرسم'], ['paths', 'خطوط الكابلات'], ['readings', 'القراءات']].forEach(function (l) {
            var lab = el('label'); var cb = document.createElement('input'); cb.type = 'checkbox'; cb.checked = true;
            lab.appendChild(cb); lab.appendChild(document.createTextNode(' ' + l[1])); bar.appendChild(lab); layers[l[0]] = cb;
        });
        var status = el('span', '', 'form-hint');
        bar.appendChild(status);
        // P6a link mode: one saved route at a time; linked = {source_id: cable count}
        var link = null, linkBar = el('div', undefined, 'scene-linkbar');
        linkBar.style.cssText = 'display:none;gap:.4rem;align-items:center;margin-bottom:.4rem;padding:.35rem .5rem;border:1px solid #F97316;border-radius:8px;font-size:.8rem;';
        var linkText = el('span'), linkSave = el('button', 'احفظ الربط', 'btn btn-primary btn-sm'), linkStop = el('button', 'إلغاء', 'btn btn-secondary btn-sm');
        linkSave.type = 'button'; linkStop.type = 'button';
        linkBar.append(linkText, linkSave, linkStop);
        var svg = make('svg', {role: 'img', 'aria-label': 'صفحة المخطط', tabindex: '0'});
        svg.style.cssText = 'width:100%;height:520px;display:block;background:#fff;border:1px solid var(--border);border-radius:10px;touch-action:none;cursor:grab;';
        var caption = el('div', 'اضغط على أي مربع لعرض القراءة · العجلة للتكبير · اسحب للتحريك', 'form-hint');
        caption.style.marginTop = '.35rem';
        host.replaceChildren(bar, linkBar, svg, caption);

        var image = make('image', {preserveAspectRatio: 'none'}), gPaths = make('g'), gMarks = make('g');
        svg.append(image, gPaths, gMarks);
        var dims = {w: 1000, h: 700}, view = [0, 0, 1000, 700], drag = null, moved = false;

        function setView(v) { view = v; svg.setAttribute('viewBox', v.join(' ')); }
        function point(e) {
            var m = svg.getScreenCTM();
            if (!m) { return {x: view[0], y: view[1]}; }
            var p = svg.createSVGPoint(); p.x = e.clientX; p.y = e.clientY;
            return p.matrixTransform(m.inverse());
        }
        function zoom(f, c) {
            c = c || {x: view[0] + view[2] / 2, y: view[1] + view[3] / 2};
            var w = Math.max(20, Math.min(dims.w * 4, view[2] * f)), h = view[3] * (w / view[2]);
            setView([c.x - (c.x - view[0]) * (w / view[2]), c.y - (c.y - view[1]) * (h / view[3]), w, h]);
        }
        svg.addEventListener('wheel', function (e) { e.preventDefault(); zoom(e.deltaY < 0 ? 0.8 : 1.25, point(e)); }, {passive: false});
        svg.addEventListener('pointerdown', function (e) {
            if (e.button !== 0) { return; }
            drag = {x: e.clientX, y: e.clientY, p: point(e), v: view.slice()}; moved = false;
        });
        svg.addEventListener('pointermove', function (e) {
            if (!drag) { return; }
            if (!moved && Math.hypot(e.clientX - drag.x, e.clientY - drag.y) < 5) { return; }
            if (!moved) { moved = true; svg.setPointerCapture(e.pointerId); svg.style.cursor = 'grabbing'; }
            var m = svg.getScreenCTM(); if (!m) { return; }
            var box = svg.getBoundingClientRect();
            var k = Math.max(drag.v[2] / box.width, drag.v[3] / box.height);   // preserveAspectRatio meet: the larger ratio
            setView([drag.v[0] - (e.clientX - drag.x) * k, drag.v[1] - (e.clientY - drag.y) * k, drag.v[2], drag.v[3]]);
        });
        var end = function () { drag = null; svg.style.cursor = 'grab'; };
        svg.addEventListener('pointerup', end); svg.addEventListener('pointercancel', end);
        svg.addEventListener('click', function (e) { if (moved) { e.stopPropagation(); e.preventDefault(); moved = false; } }, true);
        svg.addEventListener('keydown', function (e) {
            if (e.key === '+' || e.key === '=') { zoom(0.8); } else if (e.key === '-') { zoom(1.25); } else if (e.key === 'Home') { setView([0, 0, dims.w, dims.h]); }
        });
        full.onclick = function () { setView([0, 0, dims.w, dims.h]); };
        zin.onclick = function () { zoom(0.8); };
        zout.onclick = function () { zoom(1.25); };
        layers.image.onchange = function () { image.style.display = layers.image.checked ? '' : 'none'; };
        layers.paths.onchange = function () { gPaths.style.display = layers.paths.checked ? '' : 'none'; };
        layers.readings.onchange = function () { gMarks.style.display = layers.readings.checked ? '' : 'none'; };

        function show(r) {
            var k = KINDS[r.kind] || ['#64748B', r.kind];
            var parts = [k[1] + ': ' + (r.text || '—')];
            if (r.length !== null && r.length !== undefined) { parts.push('الطول ' + r.length + ' م' + (r.surface ? ' (' + r.surface + ')' : '')); }
            if (r.boring) { parts.push('حفر أفقي HDD (مقترح)'); }
            (r.warnings || []).forEach(function (w) { parts.push(w); });
            parts.push('مقترح للمراجعة بس — مش كمية معتمدة');
            caption.textContent = parts.join(' · ');
        }

        function paintLinks() {
            gMarks.querySelectorAll('rect[data-id]').forEach(function (rect) {
                var on = link && Object.prototype.hasOwnProperty.call(link.linked, rect.getAttribute('data-id'));
                rect.setAttribute('fill', on ? '#F97316' : rect.getAttribute('data-color'));
                rect.setAttribute('fill-opacity', on ? 0.45 : 0.12);
            });
            if (link) { linkText.textContent = 'ربط مقاطع: ' + link.name + ' — ' + Object.keys(link.linked).length + ' مقطع مختار · اضغط على مقطع لإضافته أو شيله'; }
        }
        function toggle(r) {
            if (!link || r.kind !== 'segment' || !r.id) { return false; }
            if (Object.prototype.hasOwnProperty.call(link.linked, r.id)) { delete link.linked[r.id]; } else { link.linked[r.id] = 1; }
            paintLinks();
            return true;
        }
        linkStop.onclick = function () { link = null; linkBar.style.display = 'none'; paintLinks(); };
        linkSave.onclick = function () {
            if (!link) { return; }
            var body = new URLSearchParams();
            body.set('_csrf_token', host.getAttribute('data-csrf') || '');
            body.set('version', String(link.version));
            body.set('links', JSON.stringify(link.linked));
            linkSave.disabled = true;
            fetch(link.url, {method: 'POST', credentials: 'same-origin', body: body}).then(function (r) { return r.json(); }).then(function (d) {
                linkSave.disabled = false;
                if (d && d.ok) { linkText.textContent = d.message + ' — بيحدّث الصفحة…'; window.location.reload(); return; }
                linkText.textContent = (d && d.message) || 'الربط ما اتحفظش';
            }).catch(function () { linkSave.disabled = false; linkText.textContent = 'الربط ما اتحفظش'; });
        };
        host.addEventListener('mipro:link-route', function (e) {
            var d = e.detail || {};
            link = {route: d.route, version: d.version, name: d.name || '', url: d.url, linked: d.linked || {}};
            linkBar.style.display = 'flex';
            load(Number(d.page) || 1);
        });

        function load(page) {
            status.textContent = 'بيحمّل صفحة ' + page + '…';
            fetch(base + page + '.json', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (d) {
                if (!d || !d.ok) { status.textContent = (d && d.message) || 'الصفحة ما اتحمّلتش'; return; }
                dims = {w: Number(d.width) || 1000, h: Number(d.height) || 700};
                image.setAttribute('width', dims.w); image.setAttribute('height', dims.h);
                image.onerror = function () { status.textContent = 'صورة الصفحة ما اتحمّلتش؛ الخطوط والقراءات ظاهرة لوحدها'; };
                image.setAttribute('href', base + page + '.png?v=' + encodeURIComponent(d.v || ''));
                gPaths.replaceChildren(); gMarks.replaceChildren();
                (d.paths || []).forEach(function (p) {
                    gPaths.appendChild(make('line', {x1: p[0], y1: p[1], x2: p[2], y2: p[3], stroke: COLORS[p[4]] || '#64748B',
                        'stroke-width': 2.2, 'stroke-opacity': 0.75, 'stroke-linecap': 'round', 'pointer-events': 'none'}));
                });
                (d.readings || []).forEach(function (r) {
                    var b = r.bbox, k = KINDS[r.kind] || ['#64748B', r.kind];
                    var rect = make('rect', {x: b[0] - 1, y: b[1] - 1, width: Math.max(3, b[2] - b[0] + 2), height: Math.max(3, b[3] - b[1] + 2),
                        fill: k[0], 'fill-opacity': 0.12, stroke: k[0], 'stroke-width': 1.2, rx: 1.5, tabindex: '0', role: 'button',
                        'data-id': r.id || '', 'data-color': k[0]});
                    if (r.boring || (r.warnings || []).length) { rect.setAttribute('stroke-dasharray', '3 2'); }
                    rect.style.cursor = 'pointer';
                    var t = make('title'); t.textContent = k[1] + ': ' + (r.text || ''); rect.appendChild(t);
                    rect.addEventListener('click', function () { if (!toggle(r)) { show(r); } });
                    rect.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !toggle(r)) { show(r); } });
                    gMarks.appendChild(rect);
                });
                pagesBox.replaceChildren();
                (d.pages || []).forEach(function (n) {
                    var b = el('button', 'ص' + n, 'btn btn-sm ' + (n === page ? 'btn-primary' : 'btn-secondary'));
                    b.type = 'button'; b.onclick = function () { load(n); }; pagesBox.appendChild(b);
                });
                setView([0, 0, dims.w, dims.h]);
                paintLinks();
                status.textContent = 'صفحة ' + page + ' · ' + (d.paths || []).length + ' خط كابل · ' + (d.readings || []).length + ' قراءة';
            }).catch(function () { status.textContent = 'الصفحة ما اتحمّلتش'; });
        }
        // inside a closed fold the page is loaded when the fold is first opened, not on every visit to the tab
        var fold = host.closest('details');
        var started = false;
        var start = function () { if (!started) { started = true; load(Number(host.getAttribute('data-page')) || 1); } };
        host.addEventListener('mipro:link-route', function () { started = true; if (fold) { fold.open = true; } host.scrollIntoView({behavior: 'smooth', block: 'start'}); });
        if (fold && !fold.open) {
            fold.addEventListener('toggle', function once() { if (fold.open) { fold.removeEventListener('toggle', once); start(); } });
        } else {
            start();
        }
    }

    function init() {
        document.querySelectorAll('[data-drawing-scene]').forEach(scene);
        // the feeders table's «اربط مقاطع» buttons start the link mode of the (first) viewer on the page
        document.querySelectorAll('[data-link-route]').forEach(function (b) {
            b.addEventListener('click', function () {
                var host = document.querySelector('[data-drawing-scene]');
                if (!host) { return; }
                var current = {};
                try { current = JSON.parse(b.getAttribute('data-link-current') || '{}') || {}; } catch (err) { current = {}; }
                host.dispatchEvent(new CustomEvent('mipro:link-route', {detail: {route: Number(b.getAttribute('data-link-route')),
                    version: Number(b.getAttribute('data-link-version')), page: Number(b.getAttribute('data-link-page')),
                    name: b.getAttribute('data-link-name'), url: b.getAttribute('data-link-url'), linked: current}}));
            });
        });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
}());
