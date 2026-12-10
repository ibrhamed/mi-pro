/* MI PRO Unified OS — Complete Phases 1, 2 & 3 JS Controller */
(function () {
  'use strict';

  if (document.documentElement.getAttribute('data-ui') !== 'os') return;

  var savedTheme = 'obsidian';
  try { savedTheme = localStorage.getItem('mipro_os_theme') || 'obsidian'; } catch (e) {}
  document.documentElement.setAttribute('data-os-theme', savedTheme);

  // cookie path = the app's base path (os_hook.php puts Helpers::url('/') in data-os-base), not a hard-coded «/»
  var osBase = document.documentElement.getAttribute('data-os-base') || '/';
  function isRemembered() { return /(?:^|;\s*)mipro_ui=os(?:;|$)/.test(document.cookie); }
  function setUiCookie(on) {
    document.cookie = on
      ? 'mipro_ui=os; path=' + osBase + '; max-age=31536000; SameSite=Lax'
      : 'mipro_ui=; path=' + osBase + '; max-age=0; SameSite=Lax';
  }

  function buildNavRoutes() {
    var routes = [];
    document.querySelectorAll('#mipro-sidebar .side-link').forEach(function (a) {
      var href = a.getAttribute('href');
      var label = (a.textContent || '').replace(/\s+/g, ' ').trim();
      if (href && label) routes.push({ label: label, href: href });
    });
    return routes;
  }

  function injectTopBar() {
    var mainContainer = document.querySelector('.main-area .container');
    if (!mainContainer || document.getElementById('mipro-os-topbar')) return;

    var bar = document.createElement('div');
    bar.id = 'mipro-os-topbar';
    bar.className = 'mipro-os-topbar';
    bar.innerHTML =
      '<button type="button" id="mipro-os-cmd-trigger" class="mipro-os-cmd-btn">' +
      '<span>Ctrl+Shift+K</span><span>أمر سريع — تنقل ذكي بين شاشات MI PRO...</span>' +
      '</button>' +
      '<div class="mipro-os-controls">' +
      '<select id="mipro-os-theme-select" class="mipro-os-select" aria-label="ثيم الواجهة">' +
      '<option value="obsidian">Obsidian الداكن</option>' +
      '<option value="horus">HORUS البحري</option>' +
      '<option value="light">Executive الفاتح</option>' +
      '</select>' +
      '<button type="button" id="mipro-os-remember-btn" class="mipro-os-btn" aria-pressed="false"></button>' +
      '<button type="button" id="mipro-os-classic-btn" class="mipro-os-btn mipro-os-btn--accent">الواجهة الكلاسيكية</button>' +
      '</div>';

    mainContainer.insertBefore(bar, mainContainer.firstChild);

    // The ONLY place that sets the cookie mipro_ui=os (coordinator's condition): this toggle, on the user's click.
    // ?ui=os alone shows the OS look for one page and saves nothing.
    var remember = document.getElementById('mipro-os-remember-btn');
    function paintRemember() {
      var on = isRemembered();
      remember.textContent = on ? 'الواجهة الجديدة مثبّتة ✓ (إلغاء التثبيت)' : 'ثبّت الواجهة الجديدة لكل الصفحات';
      remember.setAttribute('aria-pressed', on ? 'true' : 'false');
    }
    paintRemember();
    remember.addEventListener('click', function () {
      setUiCookie(!isRemembered());
      paintRemember();
    });

    var sel = document.getElementById('mipro-os-theme-select');
    sel.value = savedTheme;
    sel.addEventListener('change', function () {
      document.documentElement.setAttribute('data-os-theme', sel.value);
      try { localStorage.setItem('mipro_os_theme', sel.value); } catch (e) {}
    });

    document.getElementById('mipro-os-classic-btn').addEventListener('click', function () {
      setUiCookie(false); // os_hook.php also clears it on ?ui=classic
      var url = new URL(window.location.href);
      url.searchParams.set('ui', 'classic');
      window.location.href = url.toString();
    });
  }

  function injectCmdModal() {
    if (document.getElementById('mipro-os-cmd-modal')) return;
    var routes = buildNavRoutes();

    var modal = document.createElement('div');
    modal.id = 'mipro-os-cmd-modal';
    modal.className = 'mipro-os-modal';
    modal.innerHTML =
      '<div class="mipro-os-modal-box">' +
      '<div class="mipro-os-modal-head">' +
      '<input id="mipro-os-cmd-input" class="mipro-os-modal-input" type="text" placeholder="ابحث عن شاشة (عملي اليوم، أوامر العمل، SAP، الكتالوج...)" />' +
      '<button type="button" id="mipro-os-cmd-close" class="mipro-os-btn">ESC</button>' +
      '</div>' +
      '<div id="mipro-os-cmd-list" class="mipro-os-modal-list"></div>' +
      '</div>';
    document.body.appendChild(modal);

    var input = document.getElementById('mipro-os-cmd-input');
    var list = document.getElementById('mipro-os-cmd-list');

    function render(q) {
      list.innerHTML = '';
      var term = (q || '').trim().toLowerCase();
      routes.filter(function (r) {
        return !term || r.label.toLowerCase().indexOf(term) !== -1;
      }).forEach(function (r) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'mipro-os-modal-item';
        var lbl = document.createElement('span');
        lbl.textContent = r.label; // sidebar text, never parsed as HTML
        var ret = document.createElement('span');
        ret.textContent = '↵';
        btn.appendChild(lbl);
        btn.appendChild(ret);
        btn.addEventListener('click', function () { window.location.href = r.href; });
        list.appendChild(btn);
      });
    }

    function openModal() { render(''); modal.classList.add('is-open'); setTimeout(function () { input.focus(); }, 30); }
    function closeModal() { modal.classList.remove('is-open'); }

    var trig = document.getElementById('mipro-os-cmd-trigger');
    if (trig) trig.addEventListener('click', openModal);
    document.getElementById('mipro-os-cmd-close').addEventListener('click', closeModal);
    modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
    input.addEventListener('input', function () { render(input.value); });

    document.addEventListener('keydown', function (e) {
      // Ctrl+Shift+K: plain Ctrl+K stays with the pages' own search box (orders/index.php, today/index.php)
      if ((e.metaKey || e.ctrlKey) && e.shiftKey && e.key.toLowerCase() === 'k') { e.preventDefault(); openModal(); }
      else if (e.key === 'Escape') closeModal();
    });
  }

  function initPhase2Tabs() {
    var groupBtns = document.querySelectorAll('.mipro-os-4tab[data-group]');
    var legacyLinks = document.querySelectorAll('.tabs-nav .tab-link');
    if (!groupBtns.length || !legacyLinks.length) return;

    var groups = {
      exceptions: ['review'],
      transaction: ['boq', 'quantities', 'materials'],
      sources: ['documents'],
      bundle: ['form155', 'log'] // the certificate lives in tab «المقايسة» (boq), not a tab of its own
    };

    function filterTabs(groupKey) {
      var allowed = groups[groupKey] || [];
      groupBtns.forEach(function (b) { b.classList.toggle('is-active', b.dataset.group === groupKey); });
      legacyLinks.forEach(function (a) {
        var href = a.getAttribute('href') || '';
        var match = allowed.some(function (t) { return href.indexOf('tab=' + t) !== -1; });
        a.style.display = match ? '' : 'none';
      });
    }

    // Auto-select group matching current active tab
    var activeHref = '';
    legacyLinks.forEach(function (a) { if (a.classList.contains('is-active')) activeHref = a.getAttribute('href') || ''; });
    var initialGroup = 'transaction';
    Object.keys(groups).forEach(function (g) {
      if (groups[g].some(function (t) { return activeHref.indexOf('tab=' + t) !== -1; })) initialGroup = g;
    });
    filterTabs(initialGroup);

    groupBtns.forEach(function (b) {
      b.addEventListener('click', function () {
        var g = b.dataset.group;
        filterTabs(g);
        var firstAllowed = groups[g][0];
        legacyLinks.forEach(function (a) {
          if ((a.getAttribute('href') || '').indexOf('tab=' + firstAllowed) !== -1 && !a.classList.contains('is-active')) {
            window.location.href = a.getAttribute('href');
          }
        });
      });
    });
  }

  function initPhase3StudioToggle() {
    var btn = document.getElementById('mipro-os-toggle-studio');
    var panel = document.getElementById('mipro-os-studio-panel');
    if (btn && panel) {
      btn.addEventListener('click', function () {
        var opening = panel.style.display === 'none';
        panel.style.display = opening ? 'grid' : 'none';
        // the drawing preview loads only when the studio is opened (a hidden iframe would still fetch the PDF)
        var frame = panel.querySelector('iframe[data-src]');
        if (opening && frame && !frame.getAttribute('src')) frame.setAttribute('src', frame.getAttribute('data-src'));
      });
    }
  }

  // Shown through ?ui=os without the cookie: the order page's own links (tabs, OS bar, studio) keep ui=os so the
  // user stays in the OS look; the cookie is still set only by the toggle button.
  function carryUiParam() {
    if (isRemembered() || new URL(window.location.href).searchParams.get('ui') !== 'os') return;
    document.querySelectorAll('.tabs-nav .tab-link, .mipro-os-guard-bar a, #mipro-os-studio-panel a').forEach(function (a) {
      var href = a.getAttribute('href');
      if (!href || href.indexOf('/documents/') !== -1) return; // document previews are not pages of the look
      var u = new URL(href, window.location.href);
      if (u.origin !== window.location.origin) return;
      u.searchParams.set('ui', 'os');
      a.setAttribute('href', u.pathname + u.search + u.hash);
    });
  }

  function initOs() {
    carryUiParam();
    injectTopBar();
    injectCmdModal();
    initPhase2Tabs();
    initPhase3StudioToggle();
  }

  // os_hook.php loads this file with defer; if it is ever loaded late (after DOMContentLoaded), start at once.
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initOs);
  } else {
    initOs();
  }
})();
