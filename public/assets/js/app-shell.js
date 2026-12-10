/*
 * MI PRO app shell (owner design 2026-12-10). Local, no CDN.
 * 1) Lazy drawer parts: an element .js-lazy[data-lazy-src] inside a closed <details> is fetched (same-origin GET, read
 *    only) the first time its drawer opens; the returned HTML is inserted and its scripts run in order. A link to an
 *    #anchor that is not on the page yet opens the drawer holding a lazy part.
 */
(function () {
    'use strict';

    function runScripts(root) {
        var scripts = Array.prototype.slice.call(root.querySelectorAll('script'));
        var chain = Promise.resolve();
        scripts.forEach(function (old) {
            chain = chain.then(function () {
                return new Promise(function (resolve) {
                    var s = document.createElement('script');
                    Array.prototype.forEach.call(old.attributes, function (a) { if (a.name !== 'defer' && a.name !== 'async') s.setAttribute(a.name, a.value); });
                    if (old.src) {
                        s.onload = s.onerror = function () { resolve(); };
                        old.parentNode.replaceChild(s, old);
                    } else {
                        s.text = old.textContent;
                        old.parentNode.replaceChild(s, old);
                        resolve();
                    }
                });
            });
        });
        return chain;
    }

    function loadLazy(el) {
        if (el.dataset.lazyState) return Promise.resolve();
        el.dataset.lazyState = 'loading';
        el.textContent = 'جاري تحميل ' + (el.dataset.lazyLabel || 'القسم') + '…';
        return fetch(el.dataset.lazySrc, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
            .then(function (html) {
                el.innerHTML = html;
                el.classList.remove('js-lazy');
                el.dataset.lazyState = 'done';
                return runScripts(el);
            })
            .catch(function (e) {
                el.dataset.lazyState = '';
                el.textContent = 'تعذّر تحميل ' + (el.dataset.lazyLabel || 'القسم') + ' (' + e.message + ') — افتح الدرج تاني.';
            });
    }

    function loadIn(details) {
        var list = details.querySelectorAll('.js-lazy[data-lazy-src]');
        return Promise.all(Array.prototype.map.call(list, loadLazy));
    }

    document.addEventListener('toggle', function (ev) {
        var d = ev.target;
        if (d && d.tagName === 'DETAILS' && d.open) loadIn(d);
    }, true);

    function openForHash() {
        var id = '';
        try { id = decodeURIComponent((location.hash || '').slice(1)); } catch (e) { return; } // review LOW 12: a malformed hash («#%E0») is ignored
        if (!id || !/^[A-Za-z][\w:.-]*$/.test(id)) return;
        var here = null;
        try { here = document.getElementById(id); } catch (e) { return; }
        if (here) { // a target inside closed drawers / folds: open them so the link lands on it
            for (var p = here.parentElement; p; p = p.parentElement) { if (p.tagName === 'DETAILS' && !p.open) p.open = true; }
            if (here.tagName === 'DETAILS') here.open = true;
            here.scrollIntoView();
            return;
        }
        // fetch a lazy part only when the hash names an element that part is known to hold (data-lazy-ids), never for any hash
        var lazy = null;
        document.querySelectorAll('.js-lazy[data-lazy-src][data-lazy-ids]').forEach(function (el) {
            if (!lazy && (' ' + el.getAttribute('data-lazy-ids') + ' ').indexOf(' ' + id + ' ') !== -1) lazy = el;
        });
        if (!lazy) return;
        var d = lazy.closest('details');
        if (d) d.open = true;
        loadIn(d || document).then(function () {
            var t = document.getElementById(id);
            if (t) t.scrollIntoView();
        });
    }
    window.addEventListener('hashchange', openForHash);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', openForHash); else openForHash();
    // a drawer left open by the fold memory (sessionStorage) loads its part at once
    function openNow() { document.querySelectorAll('details[open]').forEach(loadIn); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { setTimeout(openNow, 0); }); else setTimeout(openNow, 0);
})();

/* 2) a success flash (welcome after login, «اتحفظ») fades after 3 s — errors stay (owner 2026-12-10, §6 «no noise») */
(function () {
    'use strict';
    function hide() {
        document.querySelectorAll('.alert-autohide').forEach(function (el) {
            setTimeout(function () {
                el.classList.add('is-hiding');
                setTimeout(function () { el.style.display = 'none'; el.remove(); }, 350);
            }, 2500);
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', hide); else hide();
})();

/* 3) command palette Ctrl+Shift+K (moved from the OS look, mi-pro-os.js): jump to any sidebar page or wizard step by name */
(function () {
    'use strict';
    var dlg = null, input = null, list = null, items = [];
    function collect() {
        var seen = {};
        items = [];
        document.querySelectorAll('.side-nav a, .wz-stepper a, .wz-subtabs a').forEach(function (a) {
            var label = (a.textContent || '').replace(/\s+/g, ' ').trim();
            if (!label || seen[a.href + label]) return;
            seen[a.href + label] = 1;
            items.push({ label: label, href: a.href });
        });
    }
    function render(q) {
        q = (q || '').trim();
        list.innerHTML = '';
        items.filter(function (it) { return q === '' || it.label.indexOf(q) >= 0; }).slice(0, 12).forEach(function (it, i) {
            var li = document.createElement('li');
            var a = document.createElement('a');
            a.href = it.href; a.textContent = it.label;
            if (i === 0) a.className = 'is-first';
            li.appendChild(a); list.appendChild(li);
        });
    }
    function open() {
        if (!dlg) {
            dlg = document.createElement('dialog');
            dlg.className = 'cmd-palette';
            dlg.setAttribute('aria-label', 'انتقال سريع');
            dlg.innerHTML = '<input type="search" class="input" placeholder="اكتب اسم الصفحة أو الخطوة… (Esc للخروج)" aria-label="بحث"><ul></ul>';
            document.body.appendChild(dlg);
            input = dlg.querySelector('input'); list = dlg.querySelector('ul');
            input.addEventListener('input', function () { render(input.value); });
            input.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { var f = list.querySelector('a'); if (f) { e.preventDefault(); location.href = f.href; } }
            });
            dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });
        }
        collect(); render(''); input.value = '';
        dlg.showModal(); input.focus();
    }
    document.addEventListener('keydown', function (e) {
        if (e.ctrlKey && e.shiftKey && (e.key === 'K' || e.key === 'k')) { e.preventDefault(); open(); }
    });
})();
