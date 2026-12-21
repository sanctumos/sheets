/* Sanctum Sheets - admin shell behaviour (vanilla JS, no build step, no inline scripts). VISUAL-SPEC §2, §3.2, §15, §17.
 * - body[data-sheet-overlay]: an OPEN-COUNT over Bootstrap show/hidden modal + offcanvas events (§2.2), never a boolean;
 * - #cmdk-modal (§15): ⌘/Ctrl+K anywhere (including inputs), the `Search ⌘K` button and the mobile ⌕. Workbook-title hits
 *   from GET /api/search.php (debounced 120ms, trashed excluded server-side), then the three actions
 *   `New workbook "{query}"` · `Import CSV` · `Go to Proposals`. ↑/↓ move, Enter opens, ⌘/Ctrl+Enter creates.
 *   listbox/option ARIA with aria-activedescendant. Row hits (`{workbook} / {table}`, first-column value, snippet)
 *   open the workbook with that row's matching cell selected (in place when it is the current workbook, via
 *   window.SheetsGrid.jumpToRow). On the workbook page a `This workbook | All sheets` chip scopes the search;
 * - the Proposals badge + Menu dot, polled every 60s (§2.4): hidden at 0, never "0";
 * - single-key shortcuts (§17), ignored while typing, while an overlay is open and while the grid has focus: `N` new
 *   workbook (Home), `G` then `S` Sheets, `G` then `P` Proposals, `/` the companion (only while companion.js has
 *   registered window.SheetsCompanion, i.e. SHEETS_COMPANION_ENABLED);
 * - confirm modals for form[data-confirm], Copy link, autosubmit switches, the 8s toast, and the bottom bar hiding while
 *   the on-screen keyboard is up (§3.2). */
(function () {
  'use strict';
  var body = document.body;
  var openCount = 0;
  function bs() { return window.bootstrap; }
  function setOverlay() { body.setAttribute('data-sheet-overlay', openCount > 0 ? 'open' : 'closed'); }
  ['show.bs.offcanvas', 'show.bs.modal'].forEach(function (ev) {
    document.addEventListener(ev, function (e) {
      if (e.target && !e.target.__sheetCounted) { e.target.__sheetCounted = true; openCount++; setOverlay(); }
    });
  });
  ['hidden.bs.offcanvas', 'hidden.bs.modal'].forEach(function (ev) {
    document.addEventListener(ev, function (e) {
      if (e.target && e.target.__sheetCounted) { e.target.__sheetCounted = false; openCount = Math.max(0, openCount - 1); setOverlay(); }
    });
  });

  function main() { return document.getElementById('sheet-main'); }
  window.SheetsShell = {
    overlayCount: function () { return openCount; },
    context: function () {
      var m = main();
      try { return JSON.parse(m ? m.getAttribute('data-companion-context') : '{}') || {}; } catch (e) { return {}; }
    },
    setContext: function (patch) {
      var m = main();
      if (m) { m.setAttribute('data-companion-context', JSON.stringify(Object.assign(window.SheetsShell.context(), patch || {}))); }
    }
  };

  function typing(el) { return !!el && (/^(TEXTAREA|INPUT|SELECT)$/.test(el.tagName) || el.isContentEditable); }
  /** The grid owns printable keys (they type into cells, §17): no single-key shortcut while it has focus. */
  function inGrid(el) { return !!el && !!el.closest && !!el.closest('#sheet-grid-scroll, #sheet-grid'); }
  function csrf() { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.getAttribute('content') : ''; }
  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
  }
  function ago(iso) {
    var t = Date.parse(iso);
    if (isNaN(t)) { return ''; }
    var d = Math.max(0, (Date.now() - t) / 1000);
    if (d < 60) { return 'just now'; }
    if (d < 3600) { return Math.floor(d / 60) + ' min ago'; }
    if (d < 86400) { return Math.floor(d / 3600) + ' h ago'; }
    if (d < 7 * 86400) { return Math.floor(d / 86400) + ' d ago'; }
    return new Date(t).toISOString().slice(0, 10);
  }

  /** `+ New workbook` (§4.2) as a CSRF-protected POST; an optional title comes from the search query. */
  function newWorkbook(title) {
    var f = document.createElement('form');
    f.method = 'post';
    f.action = '/admin/index.php';
    f.hidden = true;
    [['csrf_token', csrf()], ['action', 'new_workbook'], ['title', title || '']].forEach(function (p) {
      var i = document.createElement('input');
      i.type = 'hidden';
      i.name = p[0];
      i.value = p[1];
      f.appendChild(i);
    });
    document.body.appendChild(f);
    f.submit();
  }

  // ------------------------------------------------------------------ search (§15)
  var cmdk = document.getElementById('cmdk-modal');
  var input = document.getElementById('cmdk-input');
  var list = document.getElementById('cmdk-results');
  var timer = null;
  var seq = 0;
  var options = [];
  var active = -1;

  function group(label) {
    var g = document.createElement('div');
    g.className = 'cmdk-group';
    g.setAttribute('role', 'presentation');
    g.textContent = label;
    list.appendChild(g);
  }

  function option(html, attrs) {
    var o = document.createElement('div');
    o.className = 'cmdk-option';
    o.setAttribute('role', 'option');
    o.id = 'cmdk-opt-' + options.length;
    o.setAttribute('aria-selected', 'false');
    Object.keys(attrs).forEach(function (k) { o.setAttribute(k, attrs[k]); });
    o.innerHTML = html;
    list.appendChild(o);
    options.push(o);
    return o;
  }

  function setActive(i) {
    if (!options.length) { active = -1; input.removeAttribute('aria-activedescendant'); return; }
    active = (i + options.length) % options.length;
    options.forEach(function (o, k) { o.setAttribute('aria-selected', k === active ? 'true' : 'false'); });
    input.setAttribute('aria-activedescendant', options[active].id);
    if (options[active].scrollIntoView) { options[active].scrollIntoView({ block: 'nearest' }); }
  }

  // `This workbook | All sheets` (§15): only on the workbook page, default `This workbook`.
  var scope = 'workbook';
  function hereWorkbook() { var c = window.SheetsShell.context(); return c && c.workbook_id ? c.workbook_id : null; }
  function scopeChip() {
    if (!cmdk || !hereWorkbook() || document.getElementById('cmdk-scope')) { return; }
    var chip = document.createElement('div');
    chip.id = 'cmdk-scope';
    chip.className = 'btn-group btn-group-sm cmdk-scope';
    chip.setAttribute('role', 'group');
    chip.setAttribute('aria-label', 'Search scope');
    [['workbook', 'This workbook'], ['all', 'All sheets']].forEach(function (s) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'btn btn-outline-secondary';
      b.setAttribute('data-scope', s[0]);
      b.setAttribute('aria-pressed', s[0] === scope ? 'true' : 'false');
      b.textContent = s[1];
      b.addEventListener('click', function () {
        scope = s[0];
        chip.querySelectorAll('button').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
        input.focus();
        run();
      });
      chip.appendChild(b);
    });
    var hint = document.getElementById('cmdk-hint');
    if (hint && hint.parentNode) { hint.parentNode.insertBefore(chip, list); } else { list.parentNode.insertBefore(chip, list); }
  }

  function render(q, workbooks, rows) {
    list.textContent = '';
    options = [];
    rows = rows || [];
    if (q && workbooks.length) {
      group('Workbooks');
      workbooks.forEach(function (w) {
        var n = parseInt(w.table_count, 10) || 0;
        // title_html is server-escaped with <mark> only (sheetsRenderMarked).
        option('<span class="cmdk-option__title">' + w.title_html + '</span>'
          + '<span class="cmdk-option__meta">' + n + (n === 1 ? ' table' : ' tables') + ' · updated ' + escapeHtml(ago(w.updated_at)) + '</span>',
          { 'data-workbook-id': String(w.workbook_id), 'data-href': '/admin/workbook.php?id=' + w.workbook_id });
      });
    }
    if (q && rows.length) {
      group('Rows');
      rows.forEach(function (r) {
        var name = String(r.first_column_value || '').replace(/\s+/g, ' ');
        // snippet is server-escaped with <mark> only (snippet_format html).
        option('<span class="cmdk-option__meta">' + escapeHtml(r.workbook_title) + ' / ' + escapeHtml(r.table_name) + '</span>'
          + '<span class="cmdk-option__title">' + (name === '' ? '<span class="sheet-muted">(blank)</span>' : escapeHtml(name)) + '</span>'
          + '<span class="cmdk-option__snippet">' + (r.snippet_format === 'html' ? r.snippet : escapeHtml(r.snippet || '')) + '</span>',
          { 'data-row-id': String(r.row_id), 'data-table-id': String(r.table_id), 'data-workbook-id': String(r.workbook_id), 'data-column-id': r.column ? String(r.column.id) : '',
            'data-href': '/admin/workbook.php?id=' + r.workbook_id + '&row=' + r.row_id + (r.column ? '&col=' + r.column.id : '') });
      });
    }
    if (q && !workbooks.length && !rows.length) {
      var p = document.createElement('p');
      p.className = 'sheet-muted cmdk-empty';
      p.textContent = 'Nothing matches.';
      list.appendChild(p);
    }
    group('Actions');
    option(q ? 'New workbook “' + escapeHtml(q) + '”' : 'New workbook', { 'data-action': 'new', 'aria-keyshortcuts': 'Control+Enter Meta+Enter' });
    option('Import CSV', { 'data-action': 'import', 'data-href': '/admin/import.php?mode=workbook' });
    option('Go to Proposals', { 'data-action': 'proposals', 'data-href': '/admin/proposals.php' });
    input.setAttribute('aria-expanded', 'true');
    setActive(0);
  }

  function run() {
    var q = input.value.trim();
    var my = ++seq;
    if (!q || !window.fetch) { render(q, [], []); return; }
    var params = { q: q, limit: '8' };
    if (hereWorkbook() && scope === 'workbook') { params.workbook_id = String(hereWorkbook()); }
    fetch('/api/search.php?' + new URLSearchParams(params).toString(), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; })
      .then(function (j) {
        if (my !== seq) { return; }
        render(q, j && j.data && j.data.workbooks ? j.data.workbooks : [], j && j.data && j.data.rows ? j.data.rows : []);
      });
  }

  function activate(o) {
    if (!o) { return; }
    if (o.getAttribute('data-action') === 'new') { newWorkbook(input.value.trim()); return; }
    var rowId = o.getAttribute('data-row-id');
    var ctx = window.SheetsShell.context();
    if (rowId && window.SheetsGrid && String(ctx.workbook_id) === o.getAttribute('data-workbook-id') && String(ctx.table_id) === o.getAttribute('data-table-id')) {
      var colId = o.getAttribute('data-column-id');
      cmdk.addEventListener('hidden.bs.modal', function once() {
        cmdk.removeEventListener('hidden.bs.modal', once);
        window.SheetsGrid.jumpToRow(parseInt(rowId, 10), colId ? parseInt(colId, 10) : null);
      });
      bs().Modal.getOrCreateInstance(cmdk).hide();
      return;
    }
    var href = o.getAttribute('data-href');
    if (href) { window.location.href = href; }
  }

  if (cmdk && input && list) {
    cmdk.addEventListener('shown.bs.modal', function () { scopeChip(); input.focus(); input.select(); run(); });
    input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 120); });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') { e.preventDefault(); setActive(active + 1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); setActive(active - 1); }
      else if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) { e.preventDefault(); newWorkbook(input.value.trim()); }
      else if (e.key === 'Enter') { e.preventDefault(); activate(options[active] || options[0]); }
    });
    list.addEventListener('click', function (e) { var o = e.target.closest('[role="option"]'); if (o) { activate(o); } });
    list.addEventListener('mousemove', function (e) {
      var o = e.target.closest('[role="option"]');
      if (o && options.indexOf(o) !== active) { setActive(options.indexOf(o)); }
    });
  }

  // ------------------------------------------------------------------ keyboard (§17)
  var gPending = 0;
  document.addEventListener('keydown', function (e) {
    if ((e.metaKey || e.ctrlKey) && !e.altKey && (e.key === 'k' || e.key === 'K')) {
      if (cmdk && bs()) { e.preventDefault(); bs().Modal.getOrCreateInstance(cmdk).show(); }
      return;
    }
    if (e.metaKey || e.ctrlKey || e.altKey || e.defaultPrevented || typing(document.activeElement) || openCount > 0) { return; }
    var k = e.key;
    if (k === '/' && !inGrid(document.activeElement) && window.SheetsCompanion && typeof window.SheetsCompanion.open === 'function') {
      e.preventDefault();
      gPending = 0;
      window.SheetsCompanion.open();
      return;
    }
    if (gPending && Date.now() - gPending < 1200) {
      gPending = 0;
      if (k === 's' || k === 'S') { e.preventDefault(); window.location.href = '/admin/index.php'; return; }
      if (k === 'p' || k === 'P') { e.preventDefault(); window.location.href = '/admin/proposals.php'; return; }
    }
    if (k === 'g' || k === 'G') { gPending = Date.now(); return; }
    if ((k === 'n' || k === 'N') && body.getAttribute('data-sheet-page') === 'sheets') {
      var form = document.getElementById('sheet-new-form');
      if (form) { e.preventDefault(); form.submit(); }
    }
  });

  // ------------------------------------------------------------------ confirm modals
  var pendingForm = null;
  var confirmModal = document.getElementById('sheet-confirm-modal');
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form.hasAttribute('data-confirm') || form.dataset.confirmed === '1' || !confirmModal || !bs()) { return; }
    e.preventDefault();
    pendingForm = form;
    document.getElementById('sheet-confirm-text').textContent = form.getAttribute('data-confirm');
    document.getElementById('sheet-confirm-go').textContent = form.getAttribute('data-confirm-label') || 'Confirm';
    bs().Modal.getOrCreateInstance(confirmModal).show();
  });
  var go = document.getElementById('sheet-confirm-go');
  if (go) { go.addEventListener('click', function () { if (pendingForm) { pendingForm.dataset.confirmed = '1'; pendingForm.submit(); } }); }

  document.querySelectorAll('[data-autosubmit]').forEach(function (el) {
    el.addEventListener('change', function () { el.form.submit(); });
  });
  document.querySelectorAll('[data-copy-link]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var url = btn.getAttribute('data-copy-link');
      if (url && url.charAt(0) === '/') { url = window.location.origin + url; }
      var label = btn.textContent;
      var done = function () { btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = label; }, 1500); };
      if (navigator.clipboard) { navigator.clipboard.writeText(url).then(done, function () { window.prompt('Copy link', url); }); }
      else { window.prompt('Copy link', url); }
    });
  });

  // ------------------------------------------------------------------ toast: one at a time, 8s
  document.querySelectorAll('[data-toast]').forEach(function (t) {
    var close = function () { if (t.parentNode) { t.parentNode.removeChild(t); } };
    var tm = setTimeout(close, 8000);
    t.addEventListener('focusin', function () { clearTimeout(tm); });
    var x = t.querySelector('[data-toast-close]');
    if (x) { x.addEventListener('click', close); }
  });

  // ------------------------------------------------------------------ Proposals badge + Menu dot (§2.4), every 60s
  function applyCount(n) {
    n = Math.max(0, parseInt(n, 10) || 0);
    document.querySelectorAll('[data-proposals-badge]').forEach(function (b) {
      b.textContent = n > 0 ? String(n) : '';
      b.hidden = n === 0;
      if (n > 0) { b.setAttribute('aria-label', n + ' pending'); } else { b.removeAttribute('aria-label'); }
    });
    document.querySelectorAll('[data-bb="menu"]').forEach(function (m) { m.setAttribute('data-pending-dot', n > 0 ? '1' : '0'); });
  }
  function poll() {
    if (!document.querySelector('[data-proposals-badge]') || !window.fetch) { return; }
    fetch('/api/list-proposals.php?status=pending&limit=200', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) { if (j && j.meta && typeof j.meta.count !== 'undefined') { applyCount(j.meta.count); } })
      .catch(function () {});
  }
  window.SheetsShell.applyProposalCount = applyCount;
  window.SheetsShell.pollProposals = poll;
  setInterval(poll, 60000);

  // ------------------------------------------------------------------ bottom bar hides while the keyboard is up (§3.2)
  var bar = document.getElementById('sheet-bottom-bar');
  if (bar && window.visualViewport) {
    window.visualViewport.addEventListener('resize', function () {
      bar.setAttribute('data-keyboard', typing(document.activeElement) && window.visualViewport.height < window.innerHeight * 0.75 ? '1' : '0');
    });
  }
})();
